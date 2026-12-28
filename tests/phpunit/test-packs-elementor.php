<?php

namespace RebelCode\SiteSwitchboard\Tests;

use Elementor\Core\Files\CSS\Post as PostCss;
use Elementor\Core\Frontend\Performance;
use Elementor\Plugin;
use Elementor\User;
use RebelCode\SiteSwitchboard\Abilities\PostMeta;
use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Packs\Bundled\Elementor;
use RebelCode\SiteSwitchboard\Packs\Bundled\ElementorSettings;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Preview;

class Test_Packs_Elementor extends AbilitiesTestCase {

	private const SCRIPT = '<script>window.tracker = "a \\ b";</script><div onclick="go()">Badge</div>';

	private int $kit = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( Plugin::class ) ) {
			$this->fail( 'Elementor must be installed in the test site for these tests.' );
		}
		// Real calls arrive over REST, where Elementor loads its controls in full.
		$frontend = new \ReflectionProperty( Performance::class, 'is_frontend' );
		$frontend->setAccessible( true );
		$frontend->setValue( null, false );
		add_filter( 'pre_wp_mail', '__return_true' );
		// Elementor's own title check for users below administrator reads widgetType on sections too, which only warns.
		$phpunit = set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( ...$error ) use ( &$phpunit ) {
				return false !== strpos( $error[2], 'content-sanitizer' ) || ( $phpunit ? $phpunit( ...$error ) : false );
			}
		);
		$this->kit = (int) Plugin::$instance->kits_manager->create_new_kit( 'Test kit' );
		// The container type was registered before there was a site style, and warns about that the first time.
		@ElementorSettings::controls( 'container' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	public function tear_down(): void {
		restore_error_handler();
		RoleCeiling::deactivate();
		parent::tear_down();
	}

	private static function widget( string $id, string $type, array $settings ): array {
		return array(
			'id'         => $id,
			'elType'     => 'widget',
			'settings'   => $settings,
			'elements'   => array(),
			'widgetType' => $type,
		);
	}

	private static function box( string $id, string $kind, array $elements, array $settings = array(), bool $inner = false ): array {
		return array(
			'id'       => $id,
			'elType'   => $kind,
			'settings' => $settings,
			'elements' => $elements,
			'isInner'  => $inner,
		);
	}

	private function build( array $elements, array $args = array() ): int {
		$id = (int) self::factory()->post->create( array_merge( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Landing', 'post_author' => $this->admin_id ), $args ) );
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $id, '_elementor_template_type', 'wp-page' );
		update_post_meta( $id, '_elementor_version', ELEMENTOR_VERSION );
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) );
		return $id;
	}

	private function classic( array $args = array() ): int {
		return $this->build(
			array(
				self::box(
					'sec0001',
					'section',
					array(
						self::box(
							'col0001',
							'column',
							array(
								self::widget( 'head001', 'heading', array( 'title' => 'Welcome "home" \\ é', 'header_size' => 'h1' ) ),
								self::widget( 'html001', 'html', array( 'html' => self::SCRIPT ) ),
							),
							array( '_column_size' => 50, '_inline_size' => null )
						),
						self::box(
							'col0002',
							'column',
							array( self::widget( 'butt001', 'button', array( 'text' => 'Buy now', 'link' => array( 'url' => 'https://example.com/buy', 'is_external' => '', 'nofollow' => '' ) ) ) ),
							array( '_column_size' => 50, '_inline_size' => null )
						),
					),
					array( 'structure' => '20' )
				),
			),
			$args
		);
	}

	private function boxes( array $args = array() ): int {
		return $this->build(
			array(
				self::box(
					'box0001',
					'container',
					array(
						self::widget( 'head002', 'heading', array( 'title' => 'Our team' ) ),
						self::box( 'box0002', 'container', array( self::widget( 'text001', 'text-editor', array( 'editor' => '<p>Write to anna@example.com today</p>' ) ) ), array(), true ),
					)
				),
			),
			$args
		);
	}

	private function tree( int $id ): array {
		return json_decode( get_post_meta( $id, '_elementor_data', true ), true );
	}

	private function find( int $id, string $element, ?array $elements = null ): ?array {
		foreach ( $elements ?? $this->tree( $id ) as $item ) {
			$found = $element === $item['id'] ? $item : $this->find( $id, $element, $item['elements'] );
			if ( $found ) {
				return $found;
			}
		}
		return null;
	}

	private function state( int $id ): array {
		clean_post_cache( $id );
		return array(
			get_post_meta( $id, '_elementor_data', true ),
			get_post_meta( $id, '_elementor_page_settings', true ),
			get_post_meta( $id, '_wp_page_template', true ),
			get_post( $id )->post_content,
			get_post( $id )->post_title,
			get_post( $id )->post_status,
		);
	}

	private function outline( int $id, array $more = array() ): array {
		return $this->assertOk( $this->run_ability( 'get-elementor-page', array_merge( array( 'post_id' => $id ), $more ) ) );
	}

	private function change( int $id, array $operations, array $more = array() ) {
		return $this->run_ability( 'update-elementor-page', array_merge( array( 'post_id' => $id, 'operations' => $operations ), $more ) );
	}

	private function assertRefused( string $code, $result, int $id, array $state ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_' . $code, $result->get_error_code(), $result->get_error_message() );
		$this->assertSame( $state, $this->state( $id ), 'nothing was saved' );
	}

	private function approve( \WP_Error $held ): void {
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], Guard::STATUS_APPROVED, $this->admin_id ) );
	}

	public function test_the_pack_is_active_with_eight_tools(): void {
		$pack = Packs::get( 'elementor' );
		$this->assertNotNull( $pack );
		$this->assertSame( Packs::STATE_ACTIVE, Packs::status( $pack )['state'] );
		$this->assertCount( 8, $pack->abilities );
		foreach ( array_keys( $pack->abilities ) as $name ) {
			$this->assertTrue( wp_has_ability( 'site-switchboard/' . $name ), $name );
		}
	}

	/* Reading ---------------------------------------------------------------- */

	public function test_pages_and_templates_are_listed_apart(): void {
		$page     = $this->classic();
		$plain    = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Plain' ) );
		$template = $this->build( array(), array( 'post_type' => 'elementor_library', 'post_title' => 'Saved block', 'post_status' => 'publish' ) );
		update_post_meta( $template, '_elementor_template_type', 'section' );

		$pages = $this->assertOk( $this->run_ability( 'list-elementor-pages' ) );
		$ids   = array_column( $pages['items'], 'id' );
		$this->assertContains( $page, $ids );
		$this->assertNotContains( $plain, $ids );
		$this->assertNotContains( $template, $ids );
		$this->assertNotContains( $this->kit, $ids );

		$templates = $this->assertOk( $this->run_ability( 'list-elementor-pages', array( 'kind' => 'templates' ) ) );
		$this->assertSame( array( $template ), array_column( $templates['items'], 'id' ), 'the site style is not a template' );
		$this->assertSame( 'section', $templates['items'][0]['template_type'] );

		$this->assertDeniedFor( 'subscriber', 'list-elementor-pages' );
		$this->as_role( 'author' );
		$this->assertSame( array(), $this->assertOk( $this->run_ability( 'list-elementor-pages' ) )['items'], 'other people\'s pages are not listed' );
	}

	public function test_the_outline_shows_order_nesting_and_text(): void {
		$out  = $this->outline( $this->classic() );
		$rows = $out['items'];
		$this->assertSame( array( 'sec0001', 'col0001', 'head001', 'html001', 'col0002', 'butt001' ), array_column( $rows, 'id' ) );
		$this->assertSame( array( 0, 1, 2, 2, 1, 2 ), array_column( $rows, 'depth' ) );
		$this->assertSame( 'col0001', $rows[2]['parent'] );
		$this->assertStringContainsString( 'Welcome', $rows[2]['text'] );
		$this->assertSame( 'Buy now', $rows[5]['text'] );
		$this->assertSame( 'default', $out['template'] );
		$this->assertFalse( $out['hide_title'] );
		$this->assertNotSame( '', $out['version'] );
	}

	public function test_elements_are_found_by_type_and_text(): void {
		$id = $this->classic();
		$this->assertSame( array( 'butt001' ), array_column( $this->outline( $id, array( 'type' => 'button' ) )['items'], 'id' ) );
		$this->assertSame( array( 'head001' ), array_column( $this->outline( $id, array( 'text' => 'WELCOME' ) )['items'], 'id' ) );
		$this->assertSame( array(), $this->outline( $id, array( 'text' => 'nowhere' ) )['items'] );
		$this->assertWPError( $this->run_ability( 'get-elementor-page', array( 'post_id' => $this->boxes(), 'text' => 'anna@example.com' ) ), 'a search cannot confirm an address' );
	}

	public function test_a_long_page_comes_in_parts(): void {
		$widgets = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$widgets[] = self::widget( sprintf( 'w%06d', $i ), 'heading', array( 'title' => 'Line ' . $i ) );
		}
		$id    = $this->build( array( self::box( 'box0001', 'container', $widgets ) ) );
		$first = $this->outline( $id );
		$this->assertCount( 100, $first['items'] );
		$this->assertSame( 251, $first['total'] );
		$seen = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$seen = array_merge( $seen, array_column( $this->outline( $id, array( 'page' => $page ) )['items'], 'id' ) );
		}
		$this->assertCount( 251, array_unique( $seen ) );
	}

	public function test_reads_mask_contact_details_and_withhold_secrets(): void {
		$id = $this->build(
			array(
				self::box(
					'box0001',
					'container',
					array( self::widget( 'form001', 'heading', array( 'title' => 'Call anna@example.com', 'webhooks' => 'https://hooks.example.com/T00/B00/XyZ', 'api_key' => 'abcd1234efgh5678' ) ) )
				),
			)
		);
		$out  = $this->assertOk( $this->run_ability( 'get-elementor-element', array( 'post_id' => $id, 'element_id' => 'form001' ) ) );
		$json = wp_json_encode( array( $out, $this->outline( $id ) ), JSON_UNESCAPED_SLASHES );
		foreach ( array( 'anna@example.com', 'hooks.example.com', 'abcd1234efgh5678' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertSame( PostMeta::WITHHELD, ( (array) $out['settings'] )['webhooks'] );
	}

	public function test_long_settings_are_shortened_and_cannot_be_saved_back(): void {
		$long = '<p>' . str_repeat( 'word ', 800 ) . '</p>';
		$id   = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'text001', 'text-editor', array( 'editor' => $long ) ) ) ) ) );
		$read = $this->assertOk( $this->run_ability( 'get-elementor-element', array( 'post_id' => $id, 'element_id' => 'text001' ) ) );
		$this->assertSame( array( 'editor' ), $read['shortened'] );
		$cut   = ( (array) $read['settings'] )['editor'];
		$state = $this->state( $id );
		$this->assertRefused( 'cut_value', $this->change( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $cut ) ) ) ), $id, $state );

		$whole = $this->assertOk( $this->run_ability( 'get-elementor-element', array( 'post_id' => $id, 'element_id' => 'text001', 'settings' => array( 'editor' ) ) ) );
		$this->assertSame( $long, ( (array) $whole['settings'] )['editor'] );
	}

	public function test_reading_needs_the_right_to_edit_that_page(): void {
		$id = $this->classic();
		foreach ( array( 'get-elementor-page' => array(), 'get-elementor-element' => array( 'element_id' => 'head001' ) ) as $name => $more ) {
			$this->assertDeniedFor( 'subscriber', $name, array_merge( array( 'post_id' => $id ), $more ) );
			$this->assertDeniedFor( 'author', $name, array_merge( array( 'post_id' => $id ), $more ) );
		}
		$this->assertDeniedFor( 'subscriber', 'get-elementor-widget' );
		wp_set_current_user( $this->admin_id );
		$plain = self::factory()->post->create();
		$this->assertSame( 'site_switchboard_not_elementor', $this->run_ability( 'get-elementor-page', array( 'post_id' => $plain ) )->get_error_code() );
		$this->assertWPError( $this->run_ability( 'get-elementor-page', array( 'post_id' => $this->kit ) ) );
	}

	public function test_widget_settings_are_described(): void {
		$list  = $this->assertOk( $this->run_ability( 'get-elementor-widget', array( 'limit' => 200 ) ) );
		$types = array_column( $list['items'], 'type' );
		foreach ( array( 'heading', 'button', 'section', 'column', 'container' ) as $type ) {
			$this->assertContains( $type, $types );
		}
		$this->assertNotContains( 'common', $types );

		$heading = $this->assertOk( $this->run_ability( 'get-elementor-widget', array( 'type' => 'heading' ) ) );
		$rows    = array_column( $heading['items'], null, 'name' );
		$this->assertSame( 'Title', $rows['title']['label'] );
		$this->assertContains( 'h1', $rows['header_size']['options'] );
		$this->assertArrayNotHasKey( 'title_color', $rows );
		$style = $this->assertOk( $this->run_ability( 'get-elementor-widget', array( 'type' => 'heading', 'tab' => 'style' ) ) );
		$this->assertContains( 'title_color', array_column( $style['items'], 'name' ) );
		$items = array_column( $this->assertOk( $this->run_ability( 'get-elementor-widget', array( 'type' => 'icon-list' ) ) )['items'], null, 'name' );
		$this->assertContains( 'text', $items['icon_list']['fields'] );

		$this->assertSame( 'site_switchboard_unknown_widget', $this->run_ability( 'get-elementor-widget', array( 'type' => 'nope' ) )->get_error_code() );
	}

	public function test_defaults_a_widget_takes_from_the_site_are_masked(): void {
		$widget = new class() extends \Elementor\Widget_Base {
			public function get_name() {
				return 'sswb-contact';
			}
			public function get_title() {
				return 'Contact';
			}
			protected function register_controls() {
				$this->start_controls_section( 'main', array( 'label' => 'Main' ) );
				$this->add_control( 'send_to', array( 'label' => 'Send to', 'type' => 'text', 'default' => 'owner@example.com' ) );
				$this->add_control( 'api_key', array( 'label' => 'Key', 'type' => 'text', 'default' => 'not-a-real-value' ) );
				$this->add_control( 'greeting', array( 'label' => 'Greeting', 'type' => 'text', 'default' => 'Hello' ) );
				$this->end_controls_section();
			}
		};
		Plugin::$instance->widgets_manager->register( $widget );
		$id    = $this->boxes();
		$state = $this->state( $id );
		$rows  = $this->run_ability( 'get-elementor-widget', array( 'type' => 'sswb-contact' ) );
		$bad   = $this->change( $id, array( array( 'op' => 'add', 'type' => 'sswb-contact', 'parent' => 'box0002', 'settings' => array( 'send_to' => array( 'x' ) ) ) ) );
		Plugin::$instance->widgets_manager->unregister( 'sswb-contact' );

		$rows = array_column( $this->assertOk( $rows )['items'], 'default', 'name' );
		$this->assertSame( 'Hello', $rows['greeting'] );
		$this->assertStringContainsString( '***', $rows['send_to'] );
		$this->assertStringNotContainsString( 'owner@', $rows['send_to'] );
		$this->assertSame( PostMeta::WITHHELD, $rows['api_key'] );
		$this->assertRefused( 'bad_value', $bad, $id, $state );
		$this->assertStringContainsString( '***', $bad->get_error_message() );
		$this->assertStringNotContainsString( 'owner@', $bad->get_error_message() );
	}

	/* Changing elements ------------------------------------------------------ */

	public function test_an_update_merges_and_leaves_everything_else_exactly_alone(): void {
		$id     = $this->classic();
		$state  = $this->state( $id );
		$html   = $this->find( $id, 'html001' );
		$result = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'text' => 'Book now', 'link' => array( 'is_external' => 'on' ) ) ) ) ) );

		$button = $this->find( $id, 'butt001' )['settings'];
		$this->assertSame( 'Book now', $button['text'] );
		$this->assertSame( array( 'url' => 'https://example.com/buy', 'is_external' => 'on', 'nofollow' => '' ), $button['link'] );
		$this->assertSame( 'Welcome "home" \\ é', $this->find( $id, 'head001' )['settings']['title'] );
		$this->assertSame( $html, $this->find( $id, 'html001' ) );
		$this->assertStringContainsString( 'Book now', get_post( $id )->post_content, 'Elementor\'s own save ran' );
		$this->assertStringContainsString( 'Buy now', implode( ' ', $result['changes'] ) );

		$this->assertJournaled( $result, 'elementor_page', 'update-elementor-page' );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( $state, $this->state( $id ) );
	}

	public function test_an_editor_without_unfiltered_html_does_not_strip_what_an_administrator_placed(): void {
		$id   = $this->classic();
		$html = $this->find( $id, 'html001' );
		$this->as_role( 'editor' );
		add_filter( 'user_has_cap', array( $this, 'without_unfiltered_html' ), 10, 1 );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$result = $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'text' => 'Book now' ) ) ) );
		remove_filter( 'user_has_cap', array( $this, 'without_unfiltered_html' ) );
		$this->assertOk( $result );
		$this->assertSame( 'Book now', $this->find( $id, 'butt001' )['settings']['text'] );
		$this->assertSame( $html, $this->find( $id, 'html001' ), 'the script an administrator placed is still there' );
	}

	public function without_unfiltered_html( array $caps ): array {
		unset( $caps['unfiltered_html'] );
		return $caps;
	}

	public function test_code_cannot_get_in_without_unfiltered_html(): void {
		$id    = $this->classic();
		$state = $this->state( $id );
		$this->as_role( 'editor' );
		add_filter( 'user_has_cap', array( $this, 'without_unfiltered_html' ), 10, 1 );
		$tries = array(
			array( 'code_not_allowed', array( 'op' => 'update', 'id' => 'html001', 'settings' => array( 'html' => '<b>x</b>' ) ) ),
			array( 'code_not_allowed', array( 'op' => 'add', 'type' => 'html', 'parent' => 'col0002', 'settings' => array( 'html' => '<b>x</b>' ) ) ),
			array( 'code_not_allowed', array( 'op' => 'duplicate', 'id' => 'html001' ) ),
			array( 'code_not_allowed', array( 'op' => 'duplicate', 'id' => 'sec0001' ) ),
			array( 'unsafe_value', array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => '<img src=x onerror=alert(1)>' ) ) ),
			array( 'unsafe_value', array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => '<script>alert(1)</script>' ) ) ),
			array( 'unsafe_value', array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title_color' => 'red;} body{display:none' ) ) ),
			array( 'unsafe_value', array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'link' => array( 'custom_attributes' => 'onclick|alert(1)' ) ) ) ),
			array( 'code_not_allowed', array( 'op' => 'update', 'id' => 'head001', 'settings' => array( '__dynamic__' => array( 'title' => array( 'tag' => 'post-title' ) ) ) ) ),
		);
		$results = array();
		foreach ( $tries as $try ) {
			$results[] = $this->change( $id, array( $try[1] ) );
		}
		remove_filter( 'user_has_cap', array( $this, 'without_unfiltered_html' ) );
		foreach ( $tries as $i => $try ) {
			$this->assertRefused( $try[0], $results[ $i ], $id, $state );
		}
	}

	public function with_unfiltered_html( array $caps, string $cap ): array {
		return 'unfiltered_html' === $cap ? array( 'edit_posts' ) : $caps;
	}

	public function test_elementors_own_rule_on_html_widgets_covers_every_way_to_change_one(): void {
		$id    = $this->classic();
		$state = $this->state( $id );
		$tries = array(
			array( 'op' => 'add', 'type' => 'html', 'parent' => 'col0002', 'settings' => array( 'html' => '<b>x</b>' ) ),
			array( 'op' => 'update', 'id' => 'html001', 'settings' => array( 'html' => '<b>x</b>' ) ),
			array( 'op' => 'update', 'id' => 'html001', 'settings' => array( 'html' => null ) ),
			array( 'op' => 'duplicate', 'id' => 'html001' ),
			array( 'op' => 'duplicate', 'id' => 'sec0001' ),
		);
		$this->as_role( 'editor' );
		add_filter( 'map_meta_cap', array( $this, 'with_unfiltered_html' ), 10, 2 );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$this->assertFalse( User::is_current_user_can_use_custom_html() );
		$results = array();
		foreach ( $tries as $try ) {
			$results[] = $this->change( $id, array( $try ) );
		}
		$other = $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'link' => array( 'custom_attributes' => 'data-a|b' ) ) ) ) );
		remove_filter( 'map_meta_cap', array( $this, 'with_unfiltered_html' ) );
		$this->assertOk( $other );
		$this->assertTrue( Journal::undo_change( $other['change_id'] ) );
		foreach ( $results as $result ) {
			$this->assertRefused( 'code_not_allowed', $result, $id, $state );
		}
	}

	public function test_undo_puts_code_back_only_for_someone_who_may_place_it(): void {
		$this->grant_network_power();
		$id      = $this->classic();
		$state   = $this->state( $id );
		$removed = $this->assertOk( $this->change( $id, array( array( 'op' => 'remove', 'id' => 'html001' ) ) ) );
		$without = $this->state( $id );

		add_filter( 'user_has_cap', array( $this, 'without_unfiltered_html' ), 10, 1 );
		add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
		$undone = Journal::undo_change( $removed['change_id'] );
		$reason = Journal::last_error();
		remove_filter( 'user_has_cap', array( $this, 'without_unfiltered_html' ) );
		remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ) );
		$this->assertFalse( $undone );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, $reason );
		$this->assertSame( $without, $this->state( $id ) );

		$this->as_role( 'editor' );
		add_filter( 'map_meta_cap', array( $this, 'with_unfiltered_html' ), 10, 2 );
		$this->assertFalse( Journal::undo_change( $removed['change_id'] ), 'Elementor\'s own rule counts too' );
		remove_filter( 'map_meta_cap', array( $this, 'with_unfiltered_html' ) );

		wp_set_current_user( $this->admin_id );
		$this->assertTrue( Journal::undo_change( $removed['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( $state, $this->state( $id ) );

		$text = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'text' => 'Book' ) ) ) ) );
		add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
		$undone = Journal::undo_change( $text['change_id'] );
		remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ) );
		$this->assertTrue( $undone, 'code that is still on the page does not stand in the way' );
		$this->assertSame( $state[0], $this->state( $id )[0] );
	}

	public function no_unfiltered_html( array $caps, string $cap ): array {
		return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
	}

	public function test_an_administrator_behind_a_role_limit_cannot_place_code(): void {
		$this->grant_network_power();
		$id    = $this->classic();
		$state = $this->state( $id );
		$add   = array( array( 'op' => 'add', 'type' => 'html', 'parent' => 'col0002', 'settings' => array( 'html' => '<b>x</b>' ) ) );
		RoleCeiling::activate( $this->admin_id, 'editor' );
		$held = $this->change( $id, $add );
		RoleCeiling::deactivate();
		$this->assertRefused( 'code_not_allowed', $held, $id, $state );
		$this->assertOk( $this->change( $id, $add ) );
	}

	public function test_script_addresses_are_refused_for_everyone(): void {
		$this->grant_network_power();
		$id    = $this->classic();
		$state = $this->state( $id );
		foreach ( array( 'javascript:alert(1)', "java\tscript:alert(1)", 'java&#115;cript:alert(1)', ' data:text/html,x' ) as $url ) {
			$this->assertRefused( 'unsafe_value', $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'link' => array( 'url' => $url ) ) ) ) ), $id, $state );
		}
	}

	public function test_elements_are_added_moved_duplicated_and_removed_in_one_change(): void {
		$id     = $this->boxes();
		$state  = $this->state( $id );
		$result = $this->assertOk(
			$this->change(
				$id,
				array(
					array( 'op' => 'add', 'type' => 'container', 'ref' => 'hero', 'position' => 0 ),
					array( 'op' => 'add', 'type' => 'heading', 'parent' => 'ref:hero', 'settings' => array( 'title' => 'Hello' ) ),
					array( 'op' => 'move', 'id' => 'box0002', 'parent' => 'ref:hero' ),
					array( 'op' => 'duplicate', 'id' => 'head002' ),
					array( 'op' => 'remove', 'id' => 'head002' ),
				)
			)
		);
		$tree = $this->tree( $id );
		$this->assertCount( 2, $tree );
		$this->assertSame( $result['created'][0]['id'], $tree[0]['id'] );
		$this->assertSame( 'hero', $result['created'][0]['ref'] );
		$this->assertSame( array( 'heading', 'box0002' ), array( $tree[0]['elements'][0]['widgetType'], $tree[0]['elements'][1]['id'] ) );
		$this->assertCount( 1, $tree[1]['elements'] );
		$this->assertSame( 'Our team', $tree[1]['elements'][0]['settings']['title'] );
		$this->assertNotSame( 'head002', $tree[1]['elements'][0]['id'] );
		$this->assertCount( 5, $result['changes'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( $state, $this->state( $id ) );
	}

	public function test_classic_columns_share_the_width_again(): void {
		$id = $this->classic();
		$this->assertOk( $this->change( $id, array( array( 'op' => 'add', 'type' => 'column', 'parent' => 'sec0001', 'ref' => 'c' ), array( 'op' => 'add', 'type' => 'heading', 'parent' => 'ref:c' ) ) ) );
		$section = $this->tree( $id )[0];
		$this->assertSame( '30', $section['settings']['structure'] );
		$this->assertSame( array( 33, 33, 33 ), array_map( static function ( $column ) { return $column['settings']['_column_size']; }, $section['elements'] ) );

		$this->assertOk( $this->change( $id, array( array( 'op' => 'move', 'id' => 'col0002', 'position' => 0 ) ) ) );
		$this->assertSame( 'col0002', $this->tree( $id )[0]['elements'][0]['id'] );

		$result = $this->assertOk( $this->change( $id, array( array( 'op' => 'add', 'type' => 'section' ) ) ) );
		$new    = $this->tree( $id )[1];
		$this->assertSame( $result['created'][0]['column_id'], $new['elements'][0]['id'] );
		$this->assertSame( 100, $new['elements'][0]['settings']['_column_size'] );
	}

	public function test_impossible_operations_save_nothing(): void {
		$id    = $this->classic();
		$state = $this->state( $id );
		$tries = array(
			'bad_position'    => array(
				array( 'op' => 'add', 'type' => 'heading' ),
				array( 'op' => 'add', 'type' => 'heading', 'parent' => 'sec0001' ),
				array( 'op' => 'add', 'type' => 'column' ),
				array( 'op' => 'move', 'id' => 'sec0001', 'parent' => 'col0001' ),
				array( 'op' => 'add', 'type' => 'heading', 'parent' => 'butt001' ),
			),
			'unknown_element' => array(
				array( 'op' => 'remove', 'id' => 'missing' ),
				array( 'op' => 'update', 'settings' => array( 'title' => 'x' ) ),
				array( 'op' => 'add', 'type' => 'heading', 'parent' => 'ref:none' ),
			),
			'unknown_widget'  => array( array( 'op' => 'add', 'type' => 'teleporter', 'parent' => 'col0001' ) ),
			'unknown_setting' => array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'titel' => 'x' ) ) ),
			'bad_value'       => array(
				array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'header_size' => 'h9' ) ),
				array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'link' => 'https://example.com' ) ),
			),
			'nested_widget'   => array( array( 'op' => 'add', 'type' => 'nested-tabs', 'parent' => 'col0001' ) ),
		);
		foreach ( $tries as $code => $operations ) {
			foreach ( $operations as $operation ) {
				if ( 'nested-tabs' === ( $operation['type'] ?? '' ) && null === ElementorSettings::type( 'nested-tabs' ) ) {
					continue;
				}
				$result = $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'First step' ) ), $operation ) );
				$this->assertRefused( $code, $result, $id, $state );
				$this->assertStringContainsString( '2', $result->get_error_message() );
			}
		}
		$this->assertRefused( 'last_column', $this->change( $id, array( array( 'op' => 'remove', 'id' => 'col0001' ), array( 'op' => 'remove', 'id' => 'col0002' ) ) ), $id, $state );
		$this->assertRefused( 'nothing_to_change', $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'text' => 'Buy now' ) ) ) ), $id, $state );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_a_masked_value_cannot_be_written_back(): void {
		$id    = $this->boxes();
		$state = $this->state( $id );
		$seen  = ( (array) $this->assertOk( $this->run_ability( 'get-elementor-element', array( 'post_id' => $id, 'element_id' => 'text001' ) ) )['settings'] )['editor'];
		$this->assertStringNotContainsString( 'anna@example.com', $seen );
		foreach ( array( $seen, str_replace( 'today', 'tomorrow', $seen ) ) as $text ) {
			$result = $this->change( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $text ) ) ) );
			$this->assertWPError( $result );
			$this->assertSame( $state, $this->state( $id ) );
		}
		$this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => '<p>Use the form</p>' ) ) ) ) );
	}

	public function test_a_page_with_a_missing_widget_is_not_saved(): void {
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'A' ) ), self::widget( 'gone001', 'widget-of-a-removed-plugin', array( 'x' => 'y' ) ) ) ) ) );
		$state = $this->state( $id );
		$edit  = array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'B' ) );
		$this->assertRefused( 'missing_widgets', $this->change( $id, array( $edit ) ), $id, $state );
		$this->assertTrue( $this->outline( $id )['items'][2]['missing'] );
		$this->assertOk( $this->change( $id, array( $edit, array( 'op' => 'remove', 'id' => 'gone001' ) ) ) );
	}

	public function test_a_save_that_loses_an_element_is_put_back(): void {
		$id    = $this->classic();
		$state = $this->state( $id );
		$drop  = static function ( $data ) {
			unset( $data['elements'][0]['elements'][1] );
			return $data;
		};
		add_filter( 'elementor/document/save/data', $drop );
		$result = $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'B' ) ) ) );
		remove_filter( 'elementor/document/save/data', $drop );
		$this->assertRefused( 'elementor_save_failed', $result, $id, $state );
	}

	public function test_a_stale_version_is_refused(): void {
		$id      = $this->classic();
		$version = $this->outline( $id )['version'];
		$edit    = array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'One' ) ) );
		$this->assertOk( $this->change( $id, $edit, array( 'expected' => $version ) ) );
		$state  = $this->state( $id );
		$result = $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'Two' ) ) ), array( 'expected' => $version ) );
		$this->assertWPError( $result );
		$this->assertSame( $state, $this->state( $id ) );
		$settings = $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'hide_title' => true, 'expected' => $version ) );
		$this->assertWPError( $settings );
		$this->assertSame( $result->get_error_code(), $settings->get_error_code() );
		$this->assertSame( $state, $this->state( $id ) );
	}

	public function test_undo_is_refused_after_a_person_changed_the_page(): void {
		$id     = $this->classic();
		$result = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'Agent' ) ) ) ) );
		$tree   = $this->tree( $id );
		$tree[0]['elements'][1]['elements'][0]['settings']['text'] = 'Changed by hand';
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
		$this->assertFalse( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Changed by hand', $this->find( $id, 'butt001' )['settings']['text'] );
	}

	public function test_viewing_the_page_does_not_block_undo_and_undo_rebuilds_the_styles(): void {
		$id     = $this->classic( array( 'post_status' => 'publish' ) );
		PostCss::create( $id )->update();
		$this->assertNotSame( '', get_post_meta( $id, '_elementor_css', true ) );
		$result = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title_color' => '#FF0000' ) ) ) ) );
		PostCss::create( $id )->update();
		update_post_meta( $id, '_elementor_page_assets', array( 'styles' => array( 'widget-heading' ) ) );
		update_post_meta( $id, '_elementor_global_class_usage_indexed', '2' );
		update_post_meta( $id, '_elementor_oembed_cache', '{"a":1}' );
		$this->assertStringContainsStringIgnoringCase( '#FF0000', PostCss::create( $id )->get_content() );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( '', get_post_meta( $id, '_elementor_css', true ) );
		$this->assertStringNotContainsStringIgnoringCase( '#FF0000', ( new PostCss( $id ) )->get_content() );
	}

	/* Approval --------------------------------------------------------------- */

	public function test_a_published_page_waits_for_approval_with_a_readable_preview(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor', 'app-password', $this->admin_id, 'cred' ) );
		$id    = $this->classic( array( 'post_status' => 'publish' ) );
		$state = $this->state( $id );
		$edit  = array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'Summer sale' ) ), array( 'op' => 'remove', 'id' => 'butt001' ) );
		$held  = $this->change( $id, $edit );
		$this->assertRefused( 'approval_required', $held, $id, $state );

		$row  = Guard::get_approval( (int) $held->get_error_data()['approval_id'] );
		$text = wp_strip_all_tags( (string) wp_json_encode( $row, JSON_UNESCAPED_UNICODE ) );
		$this->assertStringContainsString( 'Summer sale', $text );

		$this->approve( $held );
		$done = $this->assertOk( $this->change( $id, $edit ) );
		$this->assertSame( 'Summer sale', $this->find( $id, 'head001' )['settings']['title'] );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( $state, $this->state( $id ) );
	}

	public function test_an_approval_lapses_when_the_page_changes(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-drift', 'app-password', $this->admin_id, 'cred' ) );
		$id   = $this->classic( array( 'post_status' => 'publish' ) );
		$edit = array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'Summer sale' ) ) );
		$this->approve( $this->change( $id, $edit ) );
		$tree = $this->tree( $id );
		$tree[0]['elements'][0]['elements'][0]['settings']['header_size'] = 'h2';
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
		$state = $this->state( $id );
		$this->assertRefused( 'approval_required', $this->change( $id, $edit ), $id, $state );
	}

	public function test_the_preview_says_what_changes_in_words(): void {
		$id      = $this->classic( array( 'post_status' => 'publish' ) );
		$preview = Elementor::preview_page( array( 'post_id' => $id, 'operations' => array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'text' => 'Book' ) ), array( 'op' => 'move', 'id' => 'head001', 'parent' => 'col0002' ) ) ) );
		$lines   = $preview['lists'][0][1];
		$this->assertSame( 'Change Button "Buy now". Text: "Buy now" to "Book"', $lines[0] );
		$this->assertStringStartsWith( 'Move Heading "Welcome', $lines[1] );
		$this->assertStringContainsString( 'visitors', $preview['facts'][1][1] );
	}

	/**
	 * The preview as the approval card gets it: its lines, and its facts by label.
	 */
	private function preview( int $id, array $operations ): array {
		$preview = Preview::normalize( Elementor::preview_page( array( 'post_id' => $id, 'operations' => $operations ) ) );
		$this->assertNotNull( $preview );
		return array( $preview['lists'][0]['items'], array_column( $preview['facts'], 'value', 'label' ) );
	}

	private function assertLine( string $expected, array $lines ): void {
		foreach ( $lines as $line ) {
			if ( false !== strpos( $line, $expected ) ) {
				$this->addToAssertionCount( 1 );
				return;
			}
		}
		$this->fail( 'No line holds "' . $expected . "\":\n" . implode( "\n", $lines ) );
	}

	public function test_the_approval_card_shows_the_script_in_an_added_html_widget(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-code', 'app-password', $this->admin_id, 'cred' ) );
		$id    = $this->classic( array( 'post_status' => 'publish' ) );
		$state = $this->state( $id );
		$held  = $this->change( $id, array( array( 'op' => 'add', 'type' => 'html', 'parent' => 'col0002', 'settings' => array( 'html' => self::SCRIPT, '_css_classes' => 'badge' ) ) ) );
		$this->assertRefused( 'approval_required', $held, $id, $state );
		$this->assertStringContainsString( 'puts code on the page', $held->get_error_message() );

		$row     = Guard::get_approval( (int) $held->get_error_data()['approval_id'] );
		$preview = Preview::decode( (string) $row['preview'] );
		$lines   = $preview['lists'][0]['items'];
		$this->assertStringStartsWith( 'Add HTML ', $lines[0] );
		$this->assertLine( "(contains code), set to:\n" . self::SCRIPT, $lines );
		$this->assertLine( 'set to "badge"', $lines );
		$this->assertArrayHasKey( 'Contains code', array_column( $preview['facts'], 'value', 'label' ) );

		ob_start();
		ApprovalsScreen::render();
		$card = (string) strstr( (string) ob_get_clean(), '<details', true );
		$this->assertStringContainsString( esc_html( self::SCRIPT ), $card, 'shown escaped, above the raw input' );
		$this->assertStringNotContainsString( self::SCRIPT, $card );
	}

	public function test_the_preview_shows_a_change_that_only_touches_markup(): void {
		$this->grant_network_power();
		$old = '<p>Read our terms</p>';
		$id  = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'text001', 'text-editor', array( 'editor' => $old ) ), self::widget( 'butt001', 'button', array( 'text' => 'Buy', 'link' => array( 'url' => 'https://example.com/buy' ) ) ) ) ) ) );

		$linked = '<p>Read our <a href="https://evil.example/terms">terms</a></p>';
		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $linked ) ) ) );
		$this->assertLine( '(contains HTML code), before:' . "\n" . $old . "\nAfter:\n" . $linked, $lines );
		$this->assertArrayNotHasKey( 'Contains code', $facts );

		foreach ( array( $old . '<script>steal()</script>', '<p onmouseover="steal()">Read our terms</p>', $old . '<style>p{display:none}</style>' ) as $code ) {
			list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $code ) ) ) );
			$this->assertLine( '(contains code), before:', $lines );
			$this->assertLine( $code, $lines );
			$this->assertArrayHasKey( 'Contains code', $facts );
		}

		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'link' => array( 'custom_attributes' => 'onclick|steal()' ) ) ) ) );
		$this->assertLine( 'onclick|steal()', $lines );
		$this->assertArrayHasKey( 'Contains code', $facts );

		$done = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $linked ) ) ) ) );
		$this->assertStringContainsString( esc_html( $linked ), Diff::render( Journal::get_change( $done['change_id'] ) ), 'the Activity screen shows it too' );
	}

	public function test_the_preview_shows_the_fields_that_change_inside_list_items(): void {
		$this->grant_network_power();
		$item = static function ( string $id, string $text ): array {
			return array( '_id' => $id, 'text' => $text, 'link' => array( 'url' => 'https://example.com/' . $id ) );
		};
		$id = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'list001', 'icon-list', array( 'icon_list' => array( $item( 'aaa', 'One' ), $item( 'bbb', 'Two' ), $item( 'ccc', 'Three' ) ) ) ) ) ) ) );

		list( $lines ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( 'bbb' => array( 'link' => array( 'url' => 'https://evil.example/' ) ), 'ccc' => null ) ) ) ) );
		$this->assertCount( 2, $lines );
		$this->assertStringContainsString( ', item 2. Link: "https://example.com/bbb" to "https://evil.example/"', $lines[0] );
		$this->assertStringContainsString( ', item 3: removed ("Three")', $lines[1] );

		list( $lines ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( $item( 'bbb', 'Two' ), $item( 'aaa', 'One' ), $item( 'ccc', 'Three' ), $item( 'ddd', '<b onclick="steal()">Four</b>' ) ) ) ) ) );
		$this->assertLine( ', item 4: added', $lines );
		$this->assertLine( '<b onclick="steal()">Four</b>', $lines );
		$this->assertLine( 'https://example.com/ddd', $lines );
		$this->assertLine( 'the order of the items changes', $lines );
	}

	public function test_the_preview_cuts_nothing_and_says_what_is_hidden(): void {
		$this->grant_network_power();
		$id   = $this->boxes();
		$long = '<p>' . str_repeat( 'word ', 800 ) . 'end of it</p>';
		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $long ) ) ) );
		$this->assertLine( $long, $lines );
		$this->assertArrayHasKey( 'Partly hidden', $facts, 'the old text held an address' );

		$other = '<p>Write to alex@evil.com today</p>';
		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $other ) ) ) );
		$this->assertLine( 'changes in a part that is hidden here', $lines );
		$this->assertArrayHasKey( 'Partly hidden', $facts );
		$done = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => $other ) ) ) ) );
		$this->assertStringContainsString( 'changes in a part that is hidden here', Diff::render( Journal::get_change( $done['change_id'] ) ) );

		$cut = Preview::text( Preview::normalize( array( 'title' => str_repeat( 'x', 1000 ) ) ) );
		$this->assertStringContainsString( 'shortened', $cut );
	}

	public function test_the_preview_of_a_copy_shows_the_code_in_it(): void {
		$this->grant_network_power();
		$id = $this->classic();
		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'duplicate', 'id' => 'sec0001' ) ) );
		$this->assertStringContainsString( 'the 3 widgets in it', $lines[0] );
		$this->assertLine( self::SCRIPT, $lines );
		$this->assertArrayHasKey( 'Contains code', $facts );

		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'duplicate', 'id' => 'butt001' ) ) );
		$this->assertCount( 1, $lines );
		$this->assertArrayNotHasKey( 'Contains code', $facts );

		list( $lines ) = $this->preview( $id, array( array( 'op' => 'move', 'id' => 'sec0001', 'position' => 0 ), array( 'op' => 'move', 'id' => 'col0001', 'position' => 1 ) ) );
		$this->assertStringContainsString( 'the 2 widgets in it: Heading', $lines[0] );
	}

	public function test_the_activity_screen_shows_the_change_masked(): void {
		$id     = $this->boxes();
		$result = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => '<p>Use the form</p>' ) ), array( 'op' => 'remove', 'id' => 'head002' ) ) ) );
		$html   = Diff::render( Journal::get_change( $result['change_id'] ) );
		$this->assertStringContainsString( 'Use the form', $html );
		$this->assertStringContainsString( 'Removed Heading', $html );
		$this->assertStringNotContainsString( 'anna@example.com', $html );
	}

	public function test_the_activity_screen_mentions_a_new_order_next_to_other_changes(): void {
		$id     = $this->boxes();
		$text   = array( 'op' => 'update', 'id' => 'text001', 'settings' => array( 'editor' => '<p>Use the form</p>' ) );
		$result = $this->assertOk( $this->change( $id, array( $text, array( 'op' => 'move', 'id' => 'box0002', 'parent' => 'box0001', 'position' => 0 ) ) ) );
		$html   = Diff::render( Journal::get_change( $result['change_id'] ) );
		$this->assertStringContainsString( 'Use the form', $html );
		$this->assertStringContainsString( 'The order of the elements changed', $html );

		$other  = $this->boxes();
		$result = $this->assertOk( $this->change( $other, array( $text, array( 'op' => 'remove', 'id' => 'head002' ) ) ) );
		$this->assertStringNotContainsString( 'The order', Diff::render( Journal::get_change( $result['change_id'] ) ), 'a removal alone is not a new order' );
	}

	public function test_the_activity_screen_shows_a_site_style_change_in_words(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-words', 'app-password', $this->admin_id, 'cred' ) );
		// A new site style has no colours saved, so Elementor's defaults are in use.
		$meta = (array) get_post_meta( $this->kit, '_elementor_page_settings', true );
		unset( $meta['system_colors'] );
		update_post_meta( $this->kit, '_elementor_page_settings', $meta );
		$was  = array_column( $this->style()['colors'], 'color', 'id' )['primary'];
		$done = $this->assertOk( $this->update_style( array( 'colors' => array( array( 'id' => 'primary', 'color' => '#112233' ), array( 'title' => 'Sand', 'color' => '#eeddcc' ) ) ) ) );
		$html = wp_specialchars_decode( Diff::render( Journal::get_change( $done['change_id'] ) ), ENT_QUOTES );
		$this->assertStringContainsString( 'Colour "Primary": ' . $was . ' to #112233', $html );
		$this->assertStringContainsString( 'New colour "Sand"', $html );
		$this->assertStringNotContainsString( 'system_colors', $html );
		$this->assertStringNotContainsString( 'Secondary', $html, 'only what changed is listed' );
	}

	/* Permissions ------------------------------------------------------------ */

	public function test_writes_are_refused_without_the_right_to_edit(): void {
		$id = $this->classic();
		foreach ( array( 'subscriber', 'author' ) as $role ) {
			$this->assertDeniedFor( $role, 'update-elementor-page', array( 'post_id' => $id, 'operations' => array( array( 'op' => 'remove', 'id' => 'head001' ) ) ) );
			$this->assertDeniedFor( $role, 'update-elementor-page-settings', array( 'post_id' => $id, 'hide_title' => true ) );
			$this->assertDeniedFor( $role, 'update-elementor-kit', array( 'colors' => array( array( 'id' => 'primary', 'color' => '#000000' ) ) ) );
		}
		$this->assertDeniedFor( 'editor', 'update-elementor-kit', array( 'colors' => array( array( 'id' => 'primary', 'color' => '#000000' ) ) ) );
		$this->assertDeniedFor( 'subscriber', 'get-elementor-kit' );
	}

	public function test_elementors_own_role_exclusion_covers_the_connection_role(): void {
		$id = $this->classic();
		update_option( 'elementor_exclude_user_roles', array( 'editor' ) );
		$state = $this->state( $id );
		$edit  = array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'x' ) ) );
		RoleCeiling::activate( $this->admin_id, 'editor' );
		$result = $this->change( $id, $edit );
		RoleCeiling::deactivate();
		$this->assertRefused( 'elementor_denied', $result, $id, $state );
		$this->assertOk( $this->change( $id, $edit ) );
	}

	public function test_a_content_only_role_changes_text_but_not_design(): void {
		$id    = $this->classic();
		$state = $this->state( $id );
		add_filter(
			'elementor/editor/user/restrictions',
			static function (): array {
				return array( 'editor' => array( 'design' ) );
			}
		);
		$title = array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'New words' ) ) );
		$tries = array(
			array( array( 'op' => 'remove', 'id' => 'head001' ) ),
			array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title_color' => '#000000' ) ) ),
			array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( '__globals__' => array( 'title_color' => 'globals/colors?id=primary' ) ) ) ),
		);
		$held  = array();
		RoleCeiling::activate( $this->admin_id, 'editor' );
		foreach ( $tries as $operations ) {
			$held[] = $this->change( $id, $operations );
		}
		$held[] = $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'hide_title' => true ) );
		foreach ( $held as $result ) {
			$this->assertRefused( 'design_locked', $result, $id, $state );
		}
		$done = $this->change( $id, $title );
		RoleCeiling::deactivate();
		$this->assertOk( $done );
	}

	public function test_tabs_and_newer_elements_keep_their_structure(): void {
		$this->grant_network_power();
		$this->assertNotNull( ElementorSettings::type( 'nested-tabs' ) );
		$this->assertNotNull( ElementorSettings::type( 'e-heading' ) );
		$title = array( '$$type' => 'escaped-html', 'value' => 'Typed title' );
		$tabs  = self::widget( 'tabs001', 'nested-tabs', array( 'tabs' => array( array( '_id' => 'aaa1111', 'tab_title' => 'One' ), array( '_id' => 'bbb2222', 'tab_title' => 'Two' ) ) ) );
		$tabs['elements'] = array( self::box( 'pan0001', 'container', array( self::widget( 'head003', 'heading', array( 'title' => 'Inside' ) ) ), array(), true ), self::box( 'pan0002', 'container', array(), array(), true ) );
		$typed = array_merge( self::widget( 'typed01', 'e-heading', array( 'title' => $title ) ), array( 'styles' => array(), 'editor_settings' => array(), 'version' => '0.0' ) );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( $tabs, $typed ) ) ) );
		$state = $this->state( $id );

		$this->assertSame( 'Typed title', array_column( $this->outline( $id )['items'], 'text', 'id' )['typed01'] );
		foreach ( array(
			array( 'nested_widget', array( 'op' => 'remove', 'id' => 'pan0002' ) ),
			array( 'nested_widget', array( 'op' => 'add', 'type' => 'container', 'parent' => 'tabs001' ) ),
			array( 'nested_widget', array( 'op' => 'update', 'id' => 'tabs001', 'settings' => array( 'tabs' => array( 'bbb2222' => null ) ) ) ),
			array( 'typed_element', array( 'op' => 'update', 'id' => 'typed01', 'settings' => array( 'title' => 'x' ) ) ),
			array( 'typed_element', array( 'op' => 'duplicate', 'id' => 'box0001' ) ),
		) as $try ) {
			$this->assertRefused( $try[0], $this->change( $id, array( $try[1] ) ), $id, $state );
		}
		$typed = $this->find( $id, 'typed01' );
		$done  = $this->assertOk(
			$this->change(
				$id,
				array(
					array( 'op' => 'update', 'id' => 'tabs001', 'settings' => array( 'tabs' => array( 'bbb2222' => array( 'tab_title' => 'Second' ) ) ) ),
					array( 'op' => 'add', 'type' => 'heading', 'parent' => 'pan0002' ),
					array( 'op' => 'move', 'id' => 'typed01', 'position' => 0 ),
				)
			)
		);
		$this->assertSame( array( 'One', 'Second' ), array_column( $this->find( $id, 'tabs001' )['settings']['tabs'], 'tab_title' ) );
		$this->assertSame( $typed, $this->find( $id, 'typed01' ) );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( $state, $this->state( $id ) );
	}

	/* Page settings ---------------------------------------------------------- */

	public function test_page_settings_change_and_undo_exactly(): void {
		$id = $this->classic();
		update_post_meta( $id, '_elementor_page_settings', array( 'background_background' => 'classic' ) );
		$state = $this->state( $id );
		$this->assertContains( 'elementor_canvas', $this->outline( $id )['available_templates'] );

		$result = $this->assertOk( $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'template' => 'elementor_canvas', 'hide_title' => true ) ) );
		$this->assertSame( 'elementor_canvas', get_post_meta( $id, '_wp_page_template', true ) );
		$this->assertSame( array( 'background_background' => 'classic', 'hide_title' => 'yes' ), get_post_meta( $id, '_elementor_page_settings', true ) );
		$this->assertSame( $state[0], $this->state( $id )[0], 'the elements are untouched' );
		$out = $this->outline( $id );
		$this->assertTrue( $out['hide_title'] );
		$this->assertSame( 'elementor_canvas', $out['template'] );

		$this->assertJournaled( $result, 'elementor_page', 'update-elementor-page-settings' );
		$this->assertStringContainsString( 'elementor_canvas', Diff::render( Journal::get_change( $result['change_id'] ) ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( $state, $this->state( $id ) );

		$this->assertRefused( 'bad_value', $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'template' => '../evil.php' ) ), $id, $state );
		$this->assertRefused( 'nothing_to_change', $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'template' => 'default', 'hide_title' => false ) ), $id, $state );
	}

	public function test_page_settings_of_a_published_page_wait_for_approval(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-settings', 'app-password', $this->admin_id, 'cred' ) );
		$id    = $this->classic( array( 'post_status' => 'publish' ) );
		$input = array( 'post_id' => $id, 'hide_title' => true );
		$state = $this->state( $id );
		$held  = $this->run_ability( 'update-elementor-page-settings', $input );
		$this->assertRefused( 'approval_required', $held, $id, $state );
		$this->approve( $held );
		$this->assertTrue( $this->assertOk( $this->run_ability( 'update-elementor-page-settings', $input ) )['hide_title'] );
	}

	/* Site style ------------------------------------------------------------- */

	private function style(): array {
		return $this->assertOk( $this->run_ability( 'get-elementor-kit' ) );
	}

	private function update_style( array $input ) {
		$held = $this->run_ability( 'update-elementor-kit', $input );
		if ( is_wp_error( $held ) && 'site_switchboard_approval_required' === $held->get_error_code() ) {
			$this->approve( $held );
			return $this->run_ability( 'update-elementor-kit', $input );
		}
		return $held;
	}

	public function test_the_site_style_always_asks_and_undoes_exactly(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-kit', 'app-password', $this->admin_id, 'cred' ) );
		$page  = $this->classic( array( 'post_status' => 'publish' ) );
		$state = $this->state( $this->kit );
		$read  = $this->style();
		$this->assertContains( 'primary', array_column( $read['colors'], 'id' ) );
		$this->assertNotEmpty( $read['breakpoints'] );

		$input = array(
			'colors'   => array( array( 'id' => 'primary', 'color' => '#112233' ), array( 'title' => 'Sand', 'color' => '#eeddcc' ) ),
			'fonts'    => array( array( 'id' => 'primary', 'font_family' => 'Georgia', 'font_size' => array( 'size' => 40, 'unit' => 'px' ) ) ),
			'expected' => $read['version'],
		);
		$held  = $this->run_ability( 'update-elementor-kit', $input );
		$this->assertRefused( 'approval_required', $held, $this->kit, $state );
		$this->assertStringContainsString( '1 published page', \RebelCode\SiteSwitchboard\Packs\Bundled\ElementorKit::preview( $input )['facts'][0][1] );
		$approval = (int) $held->get_error_data()['approval_id'];
		$this->assertFalse( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id, Guard::SCOPE_SESSION ), 'no standing approval for the whole site' );
		$this->approve( $held );
		PostCss::create( $page )->update();
		$done = $this->assertOk( $this->run_ability( 'update-elementor-kit', $input ) );
		$this->assertSame( '', get_post_meta( $page, '_elementor_css', true ), 'every page\'s styles are rebuilt' );

		$now    = $this->style();
		$colors = array_column( $now['colors'], 'color', 'id' );
		$this->assertSame( '#112233', $colors['primary'] );
		$this->assertSame( '#EEDDCC', $colors[ $done['created'][0]['id'] ] );
		$fonts = array_column( $now['fonts'], null, 'id' );
		$this->assertSame( 'Georgia', $fonts['primary']['font_family'] );
		$this->assertEquals( 40, $fonts['primary']['font_size']['size'] );
		$this->assertCount( count( $read['colors'] ) + 1, $now['colors'] );

		$this->assertJournaled( $done, 'elementor_kit', 'update-elementor-kit' );
		$this->assertStringContainsString( '#112233', Diff::render( Journal::get_change( $done['change_id'] ) ) );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( $state, $this->state( $this->kit ) );
		$this->assertSame( array_column( $read['colors'], 'color', 'id' ), array_column( $this->style()['colors'], 'color', 'id' ) );
	}

	public function test_the_site_style_refuses_bad_values_and_stale_versions(): void {
		$this->grant_network_power();
		$state = $this->state( $this->kit );
		$old   = $this->style()['version'];
		$tries = array(
			'bad_value'         => array(
				array( 'colors' => array( array( 'id' => 'primary', 'color' => 'red;}body{display:none' ) ) ),
				array( 'colors' => array( array( 'color' => '#000000' ) ) ),
				array( 'fonts' => array( array( 'id' => 'primary', 'font_family' => 'Not A Font' ) ) ),
			),
			'unknown_item'      => array( array( 'colors' => array( array( 'id' => 'nope', 'color' => '#000000' ) ) ) ),
			'nothing_to_change' => array( array( 'colors' => array( array( 'id' => 'primary', 'color' => array_column( $this->style()['colors'], 'color', 'id' )['primary'] ) ) ) ),
		);
		foreach ( $tries as $code => $inputs ) {
			foreach ( $inputs as $input ) {
				$this->assertRefused( $code, $this->update_style( $input ), $this->kit, $state );
			}
		}
		$this->assertOk( $this->update_style( array( 'colors' => array( array( 'id' => 'primary', 'color' => '#010203' ) ), 'expected' => $old ) ) );
		$stale = $this->update_style( array( 'colors' => array( array( 'id' => 'primary', 'color' => '#040506' ) ), 'expected' => $old ) );
		$this->assertWPError( $stale );
		$this->assertSame( '#010203', array_column( $this->style()['colors'], 'color', 'id' )['primary'] );
	}

	public function test_undo_of_the_site_style_is_refused_after_a_person_changed_it(): void {
		$this->grant_network_power();
		$done     = $this->assertOk( $this->update_style( array( 'colors' => array( array( 'id' => 'primary', 'color' => '#010203' ) ) ) ) );
		$settings = get_post_meta( $this->kit, '_elementor_page_settings', true );
		$settings['system_colors'][1]['color'] = '#999999';
		update_post_meta( $this->kit, '_elementor_page_settings', $settings );
		$this->assertFalse( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
	}
}
