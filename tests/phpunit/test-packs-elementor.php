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
use RebelCode\SiteSwitchboard\Packs\Bundled\ElementorMedia;
use RebelCode\SiteSwitchboard\Packs\Bundled\ElementorParts;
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

	/**
	 * Blocks writes of post meta, as another plugin's filter can.
	 *
	 * @param array<string,int> $allowed Meta key => writes that still work.
	 */
	private static function block_meta( array $allowed ): callable {
		$block = static function ( $check, $post_id, $key ) use ( &$allowed ) {
			return array_key_exists( $key, $allowed ) && --$allowed[ $key ] < 0 ? true : $check;
		};
		foreach ( array( 'add', 'update', 'delete' ) as $what ) {
			add_filter( $what . '_post_metadata', $block, 10, 3 );
		}
		return static function () use ( $block ): void {
			foreach ( array( 'add', 'update', 'delete' ) as $what ) {
				remove_filter( $what . '_post_metadata', $block, 10 );
			}
		};
	}

	public function test_a_page_that_cannot_be_put_back_is_reported_as_changed(): void {
		$this->grant_network_power();
		$id   = $this->classic();
		$tree = $this->tree( $id );
		$drop = static function ( $data ) {
			unset( $data['elements'][0]['elements'][1] );
			return $data;
		};
		add_filter( 'elementor/document/save/data', $drop );
		$unblock = self::block_meta( array( '_elementor_data' => 1 ) );
		$result  = $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'B' ) ) ) );
		$unblock();
		remove_filter( 'elementor/document/save/data', $drop );

		$this->assertWPError( $result );
		$this->assertNotSame( $tree, $this->tree( $id ), 'control: the page is not as it was' );
		$this->assertStringNotContainsString( 'othing was changed', $result->get_error_message() );
		$this->assertStringContainsString( 'left partly changed', $result->get_error_message() );
		$change = (int) $result->get_error_data()['change_id'];
		$this->assertStringContainsString( '#' . $change, $result->get_error_message() );
		$this->assertTrue( Journal::undo_change( $change ), Journal::last_error() );
		$this->assertSame( $tree, $this->tree( $id ) );
	}

	public function test_page_settings_that_were_not_stored_are_not_reported_as_saved(): void {
		$id      = $this->classic();
		$state   = $this->state( $id );
		$unblock = self::block_meta( array( '_elementor_page_settings' => 0 ) );
		$result  = $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'hide_title' => true ) );
		$unblock();
		$this->assertRefused( 'elementor_save_failed', $result, $id, $state );
		$this->assertStringContainsString( 'Nothing was changed', $result->get_error_message() );
	}

	public function test_page_settings_that_were_stored_differently_are_put_back(): void {
		$id    = $this->classic();
		$state = $this->state( $id );
		$alter = static function ( $value ) {
			return is_array( $value ) ? array( 'hide_title' => 'maybe' ) : $value;
		};
		add_filter( 'sanitize_post_meta__elementor_page_settings', $alter );
		$result = $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'hide_title' => true ) );
		remove_filter( 'sanitize_post_meta__elementor_page_settings', $alter );
		$this->assertRefused( 'elementor_save_failed', $result, $id, $state );
	}

	public function test_a_site_style_that_was_not_stored_is_not_reported_as_saved(): void {
		$id     = (int) Plugin::$instance->kits_manager->get_active_id();
		$before = get_post_meta( $id, '_elementor_page_settings', true );
		$input  = array( 'colors' => array( array( 'id' => 'primary', 'color' => '#123456' ) ) );
		$this->approve( $this->run_ability( 'update-elementor-kit', $input ) );
		$unblock = self::block_meta( array( '_elementor_page_settings' => 0 ) );
		$result  = $this->run_ability( 'update-elementor-kit', $input );
		$unblock();
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_elementor_save_failed', $result->get_error_code(), $result->get_error_message() );
		$this->assertSame( $before, get_post_meta( $id, '_elementor_page_settings', true ) );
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
		$this->assertStringContainsString( 'use "Show hidden values" below', $facts['Partly hidden'] );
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

	/* Files ------------------------------------------------------------------ */

	private function upload( string $name, string $type = 'image/jpeg' ): int {
		$id = (int) self::factory()->attachment->create_object( '2026/12/' . $name, 0, array( 'post_mime_type' => $type, 'post_title' => $name ) );
		wp_update_attachment_metadata(
			$id,
			array(
				'width'          => 1200,
				'height'         => 800,
				'file'           => '2026/12/' . $name,
				'original_image' => 'original-' . $name,
				'sizes'          => array( 'medium' => array( 'file' => 'medium-' . $name, 'width' => 300, 'height' => 200, 'mime-type' => $type ) ),
			)
		);
		return $id;
	}

	private function gallery_of_everything( array $args = array() ): int {
		return $this->build(
			array(
				self::box( 'sec0001', 'section', array( self::box( 'col0001', 'column', array(), array( '_column_size' => 100, '_inline_size' => null ) ) ), array( 'structure' => '10' ) ),
				self::box(
					'box0001',
					'container',
					array(
						self::widget( 'imag001', 'image', array() ),
						self::widget( 'ibox001', 'image-box', array() ),
						self::widget( 'test001', 'testimonial', array() ),
						self::widget( 'caro001', 'image-carousel', array() ),
						self::widget( 'gall001', 'image-gallery', array() ),
						self::widget( 'icon001', 'icon', array() ),
						self::widget( 'list001', 'icon-list', array( 'icon_list' => array( array( '_id' => 'aaa', 'text' => 'One' ), array( '_id' => 'bbb', 'text' => 'Two' ) ) ) ),
						self::widget( 'vide001', 'video', array( 'video_type' => 'hosted' ) ),
						self::widget( 'path001', 'text-path', array( 'path' => 'custom' ) ),
						self::widget( 'wpim001', 'wp-widget-media_image', array() ),
					)
				),
			),
			$args
		);
	}

	/**
	 * Every kind of place a file can be set: element, and settings around the file.
	 */
	private static function places(): array {
		$plain = static function ( string $key ): callable {
			return static function ( array $file ) use ( $key ): array {
				return array( $key => $file );
			};
		};
		$list  = static function ( string $key ): callable {
			return static function ( array $file ) use ( $key ): array {
				return array( $key => array( $file ) );
			};
		};
		return array(
			'widget'                => array( 'imag001', $plain( 'image' ) ),
			'image box'             => array( 'ibox001', $plain( 'image' ) ),
			'testimonial'           => array( 'test001', $plain( 'testimonial_image' ) ),
			'widget background'     => array( 'imag001', $plain( '_background_image' ) ),
			'widget mask'           => array( 'imag001', $plain( '_mask_image' ) ),
			'section background'    => array( 'sec0001', $plain( 'background_image' ) ),
			'column overlay'        => array( 'col0001', $plain( 'background_overlay_image' ) ),
			'container background'  => array( 'box0001', $plain( 'background_image' ) ),
			'tablet background'     => array( 'box0001', $plain( 'background_image_tablet' ) ),
			'mobile background'     => array( 'sec0001', $plain( 'background_image_mobile' ) ),
			'hover background'      => array( 'box0001', $plain( 'background_hover_image' ) ),
			'background video'      => array( 'box0001', $plain( 'background_video_fallback' ) ),
			'background slideshow'  => array( 'box0001', $list( 'background_slideshow_gallery' ) ),
			'carousel'              => array( 'caro001', $list( 'carousel' ) ),
			'gallery'               => array( 'gall001', $list( 'wp_gallery' ) ),
			'video poster'          => array( 'vide001', $plain( 'poster' ) ),
			'video overlay'         => array( 'vide001', $plain( 'image_overlay' ) ),
			'video file'            => array( 'vide001', $plain( 'hosted_url' ) ),
			'text path'             => array( 'path001', $plain( 'custom_path' ) ),
			'svg icon'              => array(
				'icon001',
				static function ( array $file ): array {
					return array( 'selected_icon' => array( 'value' => $file, 'library' => 'svg' ) );
				},
			),
			'icon in a list item'   => array(
				'list001',
				static function ( array $file ): array {
					return array( 'icon_list' => array( 'bbb' => array( 'selected_icon' => array( 'value' => $file, 'library' => 'svg' ) ) ) );
				},
			),
			'icon in a new list'    => array(
				'list001',
				static function ( array $file ): array {
					return array( 'icon_list' => array( array( 'text' => 'New', 'selected_icon' => array( 'value' => $file, 'library' => 'svg' ) ) ) );
				},
			),
			'WordPress image'       => array(
				'wpim001',
				static function ( array $file ): array {
					return array( 'wp' => array_filter( array( 'attachment_id' => $file['id'] ?? null, 'url' => $file['url'] ?? null ) ) );
				},
			),
		);
	}

	private function set_file( array $place, array $file ): array {
		return array( array( 'op' => 'update', 'id' => $place[0], 'settings' => $place[1]( $file ) ) );
	}

	/**
	 * Each place on its own, so one that lets a file through doesn't hide the others.
	 *
	 * @dataProvider place_names
	 */
	public function test_a_file_is_refused_when_its_id_and_address_differ( string $name ): void {
		$place = self::places()[ $name ];
		$shown = $this->upload( 'harmless.jpg' );
		$other = $this->upload( 'other.jpg' );
		$url   = wp_get_attachment_url( $shown );
		$id    = $this->gallery_of_everything();
		$state = $this->state( $id );
		foreach ( array( $other, (string) $other, 99999999, $shown . 'abc', -5, 1.5, true ) as $wrong ) {
			$this->assertRefused( 'bad_media', $this->change( $id, $this->set_file( $place, array( 'id' => $wrong, 'url' => $url ) ) ), $id, $state );
		}
		wp_delete_post( $other, true );
		$this->assertRefused( 'bad_media', $this->change( $id, $this->set_file( $place, array( 'id' => $other ) ) ), $id, $state );
	}

	/**
	 * @dataProvider place_names
	 */
	public function test_a_file_from_the_media_library_goes_through_and_is_named_on_the_card( string $name ): void {
		$place = self::places()[ $name ];
		$file  = $this->upload( 'team.jpg' );
		$url   = wp_get_attachment_url( $file );
		$id    = $this->gallery_of_everything();
		$whole = $this->set_file( $place, array( 'id' => $file, 'url' => $url ) );
		$short = $this->set_file( $place, array( 'id' => $file ) );
		foreach ( array( $whole, $short ) as $operations ) {
			list( $lines ) = $this->preview( $id, $operations );
			$this->assertLine( $url, $lines );
		}
		$this->assertOk( $this->change( $id, $short ) );
		$stored = wp_json_encode( $this->find( $id, $place[0] )['settings'], JSON_UNESCAPED_SLASHES );
		$this->assertStringContainsString( '"' . $url . '"', $stored, 'an id on its own gets its address' );
		$this->assertStringContainsString( ':' . $file, $stored );
	}

	public function place_names(): array {
		$names = array_keys( self::places() );
		return array_combine( $names, array_map( static fn( $name ) => array( $name ), $names ) );
	}

	public function test_a_file_in_an_added_widget_follows_the_same_rule(): void {
		$file  = $this->upload( 'one.jpg' );
		$other = $this->upload( 'two.jpg' );
		$id    = $this->boxes();
		$state = $this->state( $id );
		$add   = static function ( array $image ): array {
			return array( array( 'op' => 'add', 'type' => 'image', 'parent' => 'box0001', 'settings' => array( 'image' => $image ) ) );
		};
		$this->assertRefused( 'bad_media', $this->change( $id, $add( array( 'id' => $other, 'url' => wp_get_attachment_url( $file ) ) ) ), $id, $state );
		$done = $this->assertOk( $this->change( $id, $add( array( 'id' => $other ) ) ) );
		$this->assertSame( wp_get_attachment_url( $other ), $this->find( $id, $done['created'][0]['id'] )['settings']['image']['url'] );
	}

	public function test_changing_one_half_of_a_stored_file_cannot_split_it(): void {
		$old   = $this->upload( 'old.jpg' );
		$new   = $this->upload( 'new.jpg' );
		$image = array( 'id' => $old, 'url' => wp_get_attachment_url( $old ) );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => $image ) ) ) ) ) );
		$state = $this->state( $id );
		$set   = static function ( array $image ): array {
			return array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => $image ) ) );
		};
		$this->assertRefused( 'bad_media', $this->change( $id, $set( array( 'url' => wp_get_attachment_url( $new ) ) ) ), $id, $state );
		$this->assertRefused( 'bad_media', $this->change( $id, $set( array( 'id' => $new, 'url' => $image['url'] ) ) ), $id, $state );

		list( $lines ) = $this->preview( $id, $set( array( 'id' => $new ) ) );
		$this->assertLine( '"' . $image['url'] . '" to "' . wp_get_attachment_url( $new ) . '"', $lines );
		$this->assertOk( $this->change( $id, $set( array( 'id' => $new ) ) ) );
		$this->assertSame( wp_get_attachment_url( $new ), $this->find( $id, 'imag001' )['settings']['image']['url'] );
	}

	public function test_an_address_on_its_own_is_fine_where_elementor_shows_it(): void {
		$id   = $this->gallery_of_everything();
		$file = array( 'id' => '', 'url' => 'https://images.example.com/a.jpg' );
		$all  = self::places();
		foreach ( array( 'widget', 'container background', 'carousel', 'video poster', 'WordPress image' ) as $name ) {
			$this->assertOk( $this->change( $id, $this->set_file( $all[ $name ], $file ) ) );
			$this->assertStringContainsString( $file['url'], wp_json_encode( $this->find( $id, $all[ $name ][0] )['settings'], JSON_UNESCAPED_SLASHES ) );
		}
		$state = $this->state( $id );
		foreach ( array( 'gallery', 'text path', 'svg icon', 'icon in a list item' ) as $name ) {
			$this->assertRefused( 'bad_media', $this->change( $id, $this->set_file( $all[ $name ], $file ) ), $id, $state );
		}
		$this->assertRefused( 'bad_media', $this->change( $id, $this->set_file( $all['gallery'], array( 'id' => '' ) ) ), $id, $state );
		$this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'icon001', 'settings' => array( 'selected_icon' => array( 'value' => 'fas fa-heart', 'library' => 'fa-solid' ) ) ) ) ) );
	}

	public function test_every_address_of_the_same_file_is_accepted_and_no_other(): void {
		$file  = $this->upload( 'boat.jpg' );
		$other = $this->upload( 'boat.jpg.jpg' );
		$url   = wp_get_attachment_url( $file );
		$dir   = dirname( $url );
		$cdn   = static function ( $address, $id ) use ( $file ) {
			return $id === $file ? 'https://cdn.example.net/media/boat.jpg?sig=abc' : $address;
		};
		$good  = array( $url, set_url_scheme( $url, 'https' ), set_url_scheme( $url, 'http' ), $dir . '/medium-boat.jpg', $dir . '/original-boat.jpg', $url . '?ver=2' );
		$bad   = array(
			wp_get_attachment_url( $other ),
			'https://elsewhere.example.net/wp-content/uploads/2026/12/boat.jpg',
			'https://cdn.example.net/media/boat.jpg',
			$dir . '/../12/boat.jpg',
			$dir . '/boat.jpg%3F/../../01/secret.jpg',
			$dir . '/boat.jpg%2F..%2Fother.jpg',
			$dir . '/large-boat.jpg',
			'ftp:' . substr( $url, strpos( $url, '//' ) ),
			' ' . $url,
		);
		$id    = $this->gallery_of_everything();
		$place = self::places()['widget'];
		$state = $this->state( $id );
		foreach ( $bad as $address ) {
			$this->assertRefused( 'bad_media', $this->change( $id, $this->set_file( $place, array( 'id' => $file, 'url' => $address ) ) ), $id, $state );
		}
		foreach ( $good as $address ) {
			$this->assertIsArray( Elementor::preview_page( array( 'post_id' => $id, 'operations' => $this->set_file( $place, array( 'id' => $file, 'url' => $address ) ) ) ), $address );
		}
		add_filter( 'wp_get_attachment_url', $cdn, 10, 2 );
		foreach ( array_merge( $good, array( 'https://cdn.example.net/media/boat.jpg?sig=abc', 'http://CDN.example.net/media/boat.jpg?sig=later', 'https://cdn.example.net/media/medium-boat.jpg' ) ) as $address ) {
			$this->assertIsArray( Elementor::preview_page( array( 'post_id' => $id, 'operations' => $this->set_file( $place, array( 'id' => $file, 'url' => $address ) ) ) ), $address );
		}
		remove_filter( 'wp_get_attachment_url', $cdn, 10 );
	}

	public function test_a_copy_of_a_split_file_is_refused_and_a_move_names_the_file(): void {
		$shown  = $this->upload( 'shown.jpg' );
		$other  = $this->upload( 'other.jpg' );
		$split  = array( 'id' => $other, 'url' => wp_get_attachment_url( $shown ) );
		$whole  = array( 'id' => $shown, 'url' => wp_get_attachment_url( $shown ) );
		$icons  = array( array( '_id' => 'aaa', 'text' => 'One', 'selected_icon' => array( 'value' => $split, 'library' => 'svg' ) ), array( '_id' => 'bbb', 'text' => 'Two' ) );
		$id     = $this->build(
			array(
				self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => $split ) ), self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ) ),
				self::box( 'box0002', 'container', array( self::widget( 'list001', 'icon-list', array( 'icon_list' => $icons ) ) ) ),
				self::box( 'box0003', 'container', array( self::widget( 'imag003', 'image', array( 'image' => $whole ) ) ), array( 'background_background' => 'classic', 'background_image' => $whole ) ),
			)
		);
		$state  = $this->state( $id );
		foreach ( array( 'imag001', 'box0001', 'list001', 'box0002' ) as $element ) {
			$this->assertRefused( 'bad_media', $this->change( $id, array( array( 'op' => 'duplicate', 'id' => $element ) ) ), $id, $state );
		}
		$new_item = array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( array_merge( $icons[0], array( '_id' => 'ccc' ) ) ) ) ) );
		$this->assertRefused( 'bad_media', $this->change( $id, $new_item ), $id, $state );

		list( $lines ) = $this->preview( $id, array( array( 'op' => 'move', 'id' => 'box0001', 'position' => 2 ), array( 'op' => 'move', 'id' => 'list001', 'parent' => 'box0003' ) ) );
		$this->assertLine( 'In the moved Image. Choose Image: ' . wp_get_attachment_url( $other ) . ' (media library item #' . $other . ', but stored with the address of another file: ' . $split['url'] . ')', $lines );
		$this->assertLine( 'In the moved Icon List "One, Two". Icon: ' . wp_get_attachment_url( $other ), $lines );

		$this->assertOk( $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'box0003' ) ) ) );
		$text = array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( 'bbb' => array( 'text' => 'Three' ) ) ) );
		$this->assertOk( $this->change( $id, array( $text, array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'align' => 'center' ) ) ) ) );
		$this->assertSame( $split, $this->find( $id, 'imag001' )['settings']['image'], 'what a call does not touch stays as it is' );
		$this->assertSame( $icons[0], $this->find( $id, 'list001' )['settings']['icon_list'][0] );
	}

	public function test_a_change_of_the_id_alone_is_named(): void {
		$one   = $this->upload( 'shared.jpg' );
		$two   = $this->upload( 'shared.jpg' );
		$url   = wp_get_attachment_url( $one );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => array( 'id' => $one, 'url' => $url ) ) ) ) ) ) );
		$edit  = array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => array( 'id' => $two ) ) ) );
		$words = sprintf( 'Choose Image: "%s" stays the address, but the media library item changes from #%d to #%d', $url, $one, $two );

		list( $lines ) = $this->preview( $id, $edit );
		$this->assertLine( $words, $lines );
		$done = $this->assertOk( $this->change( $id, $edit ) );
		$this->assertStringContainsString( $words, wp_specialchars_decode( Diff::render( Journal::get_change( $done['change_id'] ) ), ENT_QUOTES ) );
	}

	public function test_the_activity_screen_names_the_file_behind_the_id(): void {
		$shown = $this->upload( 'shown.jpg' );
		$other = $this->upload( 'other.jpg' );
		$split = array( 'id' => $other, 'url' => wp_get_attachment_url( $shown ) );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => $split ) ) ) ) ) );
		$done  = $this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => array( 'id' => $shown ) ) ) ) ) );
		$html  = wp_specialchars_decode( Diff::render( Journal::get_change( $done['change_id'] ) ), ENT_QUOTES );
		$this->assertStringContainsString( '"' . wp_get_attachment_url( $other ) . ' (media library item #' . $other, $html );
		$this->assertStringContainsString( 'to "' . $split['url'] . '"', $html );
	}

	public function test_what_the_owner_approves_is_the_image_on_the_page(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-image', 'app-password', $this->admin_id, 'cred' ) );
		$old  = $this->upload( 'old.jpg' );
		$new  = $this->upload( 'new.jpg' );
		$id   = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => array( 'id' => $old, 'url' => wp_get_attachment_url( $old ) ) ) ) ) ) ), array( 'post_status' => 'publish' ) );
		$edit = array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => array( 'id' => $new ) ) ) );
		$held = $this->change( $id, $edit );
		$this->approve( $held );
		$this->assertStringContainsString( '2026/12/new.jpg', $held->get_error_message() );

		update_post_meta( $new, '_wp_attached_file', '2026/12/swapped.jpg' );
		$again = $this->change( $id, $edit );
		$this->approve( $again );
		$this->assertStringContainsString( '2026/12/swapped.jpg', $again->get_error_message(), 'the approval was for another file' );
		$this->assertOk( $this->change( $id, $edit ) );

		$html = Plugin::$instance->frontend->get_builder_content( $id );
		$this->assertStringContainsString( 'swapped.jpg', $html );
		$this->assertStringNotContainsString( 'old.jpg', $html );
	}

	public function test_a_long_file_name_that_gets_masked_is_named_by_its_number(): void {
		$name = 'the_whole_team_at_the_autumn_gathering_by_the_lake.jpg';
		$file = $this->upload( $name );
		$id   = $this->gallery_of_everything();
		$all  = self::places();
		foreach ( array( 'widget', 'carousel', 'icon in a list item', 'WordPress image' ) as $place ) {
			list( $lines, $facts ) = $this->preview( $id, $this->set_file( $all[ $place ], array( 'id' => $file ) ) );
			$this->assertLine( 'media library item #' . $file . ': http', $lines );
			$this->assertStringNotContainsString( $name, implode( "\n", $lines ), $place );
			$this->assertArrayHasKey( 'Partly hidden', $facts, $place );
		}
		$short = $this->upload( 'team.jpg' );
		list( $lines, $facts ) = $this->preview( $id, $this->set_file( $all['widget'], array( 'id' => $short ) ) );
		$this->assertStringNotContainsString( 'media library item', implode( "\n", $lines ) );
		$this->assertArrayNotHasKey( 'Partly hidden', $facts );
	}


	/**
	 * Asks for a change, approves it, points a library item to another file
	 * and repeats the call: it has to ask again and change nothing.
	 *
	 * @param callable():mixed $call
	 */
	private function assert_asks_again_for_another_file( callable $call, int $file, int $id, string $case ): void {
		$held = $call();
		$this->approve( $held );
		update_post_meta( $file, '_wp_attached_file', '2026/12/swapped-' . $file . '.jpg' );
		$state = $this->state( $id );
		$again = $call();
		$this->assertRefused( 'approval_required', $again, $id, $state );
		$this->assertNotSame( $held->get_error_data()['approval_id'], $again->get_error_data()['approval_id'], $case );
		$this->approve( $again );
		$this->assertOk( $call() );
	}

	public function test_an_approval_holds_on_to_a_file_in_an_item_with_any_id(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-items', 'app-password', $this->admin_id, 'cred' ) );
		foreach ( array( 'id', 'ids', 'attachment_id', 'aaa' ) as $item ) {
			$file = $this->upload( 'icon.svg', 'image/svg+xml' );
			$id   = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'list001', 'icon-list', array( 'icon_list' => array( array( '_id' => $item, 'text' => 'One' ) ) ) ) ) ) ), array( 'post_status' => 'publish' ) );
			$edit = array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( $item => array( 'selected_icon' => array( 'value' => array( 'id' => $file ), 'library' => 'svg' ) ) ) ) ) );
			$call = function () use ( $id, $edit ) {
				return $this->change( $id, $edit );
			};
			$this->assert_asks_again_for_another_file( $call, $file, $id, $item );
			$this->assertSame( $file, $this->find( $id, 'list001' )['settings']['icon_list'][0]['selected_icon']['value']['id'] );
		}
	}

	public function test_an_approval_to_move_or_copy_holds_on_to_the_files_inside(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-copies', 'app-password', $this->admin_id, 'cred' ) );
		foreach ( array( 'move', 'duplicate' ) as $op ) {
			$file  = $this->upload( 'inside.jpg' );
			$image = self::widget( 'imag001', 'image', array( 'image' => array( 'id' => $file, 'url' => '' ) ) );
			$id    = $this->build( array( self::box( 'box0001', 'container', array( $image ) ), self::box( 'box0002', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ) ) ), array( 'post_status' => 'publish' ) );
			$call  = function () use ( $id, $op ) {
				return $this->change( $id, array( array( 'op' => $op, 'id' => 'box0001', 'position' => 1 ) ) );
			};
			$this->assert_asks_again_for_another_file( $call, $file, $id, $op );
		}
	}

	public function test_an_approval_to_restore_a_revision_holds_on_to_the_files_in_its_design(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-revision', 'app-password', $this->admin_id, 'cred' ) );
		$file = $this->upload( 'before.jpg' );
		$now  = $this->upload( 'now.jpg' );
		$page = static function ( int $image ): array {
			return array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => array( 'id' => $image, 'url' => wp_get_attachment_url( $image ) ) ) ) ) ) );
		};
		$id       = $this->build( $page( $file ), array( 'post_status' => 'publish' ) );
		$revision = (int) _wp_put_post_revision( $id );
		Plugin::$instance->db->copy_elementor_meta( $id, $revision );
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $page( $now ) ) ) );
		$call = function () use ( $id, $revision ) {
			return $this->run_ability(
				'restore-revision',
				array(
					'post_id'     => $id,
					'revision_id' => $revision,
				)
			);
		};
		$this->assert_asks_again_for_another_file( $call, $file, $id, 'revision' );
		$this->assertSame( $file, $this->find( $id, 'imag001' )['settings']['image']['id'] );
	}

	private function heading( string $title, array $settings = array() ): array {
		return array( self::box( 'box0001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => $title ) + $settings ) ) ) );
	}

	/** A revision of the page as it is now, the way Elementor saves one. */
	private function revision( int $id ): int {
		$revision = (int) _wp_put_post_revision( $id );
		if ( get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			Plugin::$instance->db->copy_elementor_meta( $id, $revision );
		}
		return $revision;
	}

	private function design( int $id, array $elements ): void {
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) );
	}

	private function put_back( int $id, int $revision ) {
		return $this->run_ability( 'restore-revision', array( 'post_id' => $id, 'revision_id' => $revision ) );
	}

	private function whole_state( int $id ): array {
		return array_merge( $this->state( $id ), array( get_post_meta( $id, '_elementor_edit_mode' ), get_post_meta( $id, '_thumbnail_id' ) ) );
	}

	public function test_an_approval_to_restore_a_revision_covers_the_design_on_both_sides(): void {
		$this->require_approval();
		Context::set( new Context( 'elementor-both-sides', 'app-password', $this->admin_id, 'cred' ) );
		$file  = $this->upload( 'on-the-page.jpg' );
		$image = array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => array( 'id' => $file, 'url' => wp_get_attachment_url( $file ) ) ) ) ) ) );
		$edits = array(
			'the page\'s design'          => function ( int $id ): void {
				$this->design( $id, $this->heading( 'By a person' ) );
			},
			'the page\'s settings'        => static function ( int $id ): void {
				update_post_meta( $id, '_elementor_page_settings', array( 'hide_title' => 'yes' ) );
			},
			'a file on the page'          => static function () use ( $file ): void {
				update_post_meta( $file, '_wp_attached_file', '2026/12/swapped.jpg' );
			},
			'Elementor turned off'        => static function ( int $id ): void {
				delete_post_meta( $id, '_elementor_edit_mode' );
				update_post_meta( $id, '_elementor_page_settings', array() );
			},
			'the revision\'s design'      => static function ( int $id, int $revision ): void {
				update_metadata( 'post', $revision, '_elementor_edit_mode', 'builder' );
				update_metadata( 'post', $revision, '_elementor_data', '[]' );
			},
		);
		foreach ( $edits as $what => $edit ) {
			$id = $this->build( $image, array( 'post_status' => 'publish' ) );
			delete_post_meta( $id, '_elementor_edit_mode' );
			$revision = $this->revision( $id );
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			$held = $this->put_back( $id, $revision );
			$this->approve( $held );
			$edit( $id, $revision );
			$state = $this->state( $id );
			$again = $this->put_back( $id, $revision );
			if ( 'Elementor turned off' === $what ) {
				$this->assertWPError( $again, $what );
			}
			$this->assertRefused( 'approval_required', $again, $id, $state );
			$this->assertNotSame( $held->get_error_data()['approval_id'], $again->get_error_data()['approval_id'], $what );
		}
	}

	public function test_a_revision_brings_no_code_back_for_someone_who_may_not_place_it(): void {
		$this->grant_network_power();
		$plain = $this->heading( 'Plain' );
		$cases = array(
			'a script widget'     => function () use ( $plain ): array {
				$id       = $this->classic();
				$revision = $this->revision( $id );
				$this->design( $id, $plain );
				return array( $id, $revision );
			},
			'page settings'       => function () use ( $plain ): array {
				$id = $this->build( $plain );
				update_post_meta( $id, '_elementor_page_settings', array( 'custom_css' => 'body{background:url(https://example.com/x)}' ) );
				$revision = $this->revision( $id );
				delete_post_meta( $id, '_elementor_page_settings' );
				return array( $id, $revision );
			},
			'a design turned off' => function (): array {
				$id       = $this->classic();
				$revision = $this->revision( $id );
				delete_post_meta( $id, '_elementor_edit_mode' );
				return array( $id, $revision );
			},
		);
		foreach ( $cases as $what => $case ) {
			list( $id, $revision ) = $case();
			$state                 = $this->whole_state( $id );
			$changes               = $this->count_rows( 'changes' );
			add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
			$result = $this->put_back( $id, $revision );
			remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ) );
			$this->assertWPError( $result, $what );
			$this->assertSame( 'site_switchboard_code_not_allowed', $result->get_error_code(), $what );
			$this->assertSame( $state, $this->whole_state( $id ), $what );
			$this->assertSame( $changes, $this->count_rows( 'changes' ), $what );
			$this->assertOk( $this->put_back( $id, $revision ) );
		}

		$id       = $this->classic();
		$revision = $this->revision( $id );
		$this->assertOk( $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'text' => 'Book' ) ) ) ) );
		add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
		$result = $this->put_back( $id, $revision );
		remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ) );
		$this->assertOk( $result );
		$this->assertSame( 'Buy now', $this->find( $id, 'butt001' )['settings']['text'], 'code that is still on the page does not stand in the way' );
	}

	public function test_elementors_own_limits_cover_restoring_a_revision(): void {
		$id       = $this->build( $this->heading( 'Before', array( 'title_color' => '#FF0000' ) ) );
		$styled   = $this->revision( $id );
		$this->design( $id, $this->heading( 'Between' ) );
		$words = $this->revision( $id );
		$this->design( $id, $this->heading( 'Now' ) );
		$state = $this->whole_state( $id );

		update_option( 'elementor_exclude_user_roles', array( 'editor' ) );
		RoleCeiling::activate( $this->admin_id, 'editor' );
		$excluded = $this->put_back( $id, $words );
		update_option( 'elementor_exclude_user_roles', array() );
		add_filter(
			'elementor/editor/user/restrictions',
			static function (): array {
				return array( 'editor' => array( 'design' ) );
			}
		);
		$design = $this->put_back( $id, $styled );
		$this->assertRefused( 'elementor_denied', $excluded, $id, array_slice( $state, 0, 6 ) );
		$this->assertRefused( 'design_locked', $design, $id, array_slice( $state, 0, 6 ) );
		$allowed = $this->put_back( $id, $words );
		RoleCeiling::deactivate();
		$this->assertOk( $allowed );
		$this->assertSame( 'Between', $this->find( $id, 'head001' )['settings']['title'] );
	}

	private function card( \WP_Error $held ): array {
		global $wpdb;
		$row  = $wpdb->get_var( $wpdb->prepare( 'SELECT preview FROM %i WHERE id = %d', \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ), $held->get_error_data()['approval_id'] ) );
		$card = Preview::decode( (string) $row );
		$this->assertNotNull( $card, 'the approval says what a restore does' );
		return array( $card['title'], $card['lists'][0]['items'], array_column( $card['facts'], 'value', 'label' ) );
	}

	public function test_the_card_for_a_restore_lists_the_design_that_goes_back(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-restore-card', 'app-password', $this->admin_id, 'cred' ) );
		$id = $this->classic( array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_wp_page_template', 'elementor_canvas' );
		$revision = $this->revision( $id );
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Renamed' ) );
		$this->design( $id, array( self::box( 'sec0001', 'section', array( self::box( 'col0001', 'column', array( self::widget( 'head001', 'heading', array( 'title' => 'Write to ann@example.org' ) ) ) ) ) ) ) );
		update_post_meta( $id, '_wp_page_template', 'default' );

		list( $title, $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertStringContainsString( 'with its design', $title );
		$this->assertStringContainsString( '#' . $revision, $facts['Revision'] );
		$this->assertStringContainsString( 'puts code on the page', $facts['Contains code'] );
		$this->assertArrayNotHasKey( 'Partly hidden', $facts );
		$this->assertLine( 'Title: "Renamed" to "Landing"', $lines );
		$this->assertLine( 'Page layout: "Default" to "Elementor Canvas"', $lines );
		$this->assertLine( 'Added Button "Buy now"', $lines );
		$this->assertLine( 'window.tracker', $lines );
		$this->assertLine( 'contains code', $lines );
		$this->assertLine( 'ann@example.org', $lines );
		$this->assertOnlyTheCardShows( array( 'ann@example.org' ), $this->put_back( $id, $revision ) );

		$same = $this->revision( $id );
		$this->assertOk( $this->restore_with_approval( $id, $revision ) );
		$again = $this->revision( $id );
		$this->design( $id, json_decode( str_replace( 'Buy now', 'Book', get_post_meta( $id, '_elementor_data', true ) ), true ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $id, $again ) );
		$this->assertSame( array( 'Button "Buy now". Text: "Book" to "Buy now"' ), $lines );
		$this->assertStringContainsString( 'already has', $facts['Contains code'] );
		$this->assertArrayNotHasKey( 'Partly hidden', $facts );

		delete_metadata( 'post', $same, '_elementor_edit_mode' );
		list( , $lines ) = $this->card( $this->put_back( $id, $same ) );
		$this->assertLine( 'Elementor is turned off for this page', $lines );
		$this->assertLine( 'Removed Button "Book"', $lines );
	}

	private function restore_with_approval( int $id, int $revision ) {
		$held = $this->put_back( $id, $revision );
		if ( is_wp_error( $held ) ) {
			$this->approve( $held );
			$held = $this->put_back( $id, $revision );
		}
		return $held;
	}

	public function test_undoing_a_restore_puts_the_design_back(): void {
		$this->grant_network_power();
		$image = $this->upload( 'featured.jpg' );
		$cases = array(
			'both with Elementor'  => array( true, true ),
			'turned on by it'      => array( false, true ),
			'turned off by it'     => array( true, false ),
		);
		foreach ( $cases as $what => list( $now, $then ) ) {
			$id = $this->build( $this->heading( 'Then', array( 'title_color' => '#00FF00' ) ), array( 'post_status' => 'publish', 'post_content' => 'Then' ) );
			update_post_meta( $id, '_wp_page_template', 'elementor_canvas' );
			update_post_meta( $id, '_thumbnail_id', $image );
			if ( ! $then ) {
				delete_post_meta( $id, '_elementor_edit_mode' );
			}
			$revision = $this->revision( $id );
			wp_update_post( array( 'ID' => $id, 'post_title' => 'Now', 'post_content' => 'Now' ) );
			delete_post_meta( $id, '_thumbnail_id' );
			update_post_meta( $id, '_wp_page_template', 'elementor_header_footer' );
			$this->design( $id, $this->heading( 'Now', array( 'title_color' => '#FF0000' ) ) );
			if ( $now ) {
				update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			} else {
				delete_post_meta( $id, '_elementor_edit_mode' );
				delete_post_meta( $id, '_elementor_data' );
				delete_post_meta( $id, '_wp_page_template' );
			}
			clean_post_cache( $id );
			$state = $this->whole_state( $id );

			$done = $this->assertOk( $this->restore_with_approval( $id, $revision ) );
			$this->assertSame( $then ? 'builder' : '', get_post_meta( $id, '_elementor_edit_mode', true ), $what );
			$this->assertSame( 'Then', get_post( $id )->post_content, $what );
			if ( $then ) {
				$this->assertSame( 'Then', $this->find( $id, 'head001' )['settings']['title'], $what );
				$this->assertSame( 'elementor_canvas', get_post_meta( $id, '_wp_page_template', true ), $what );
				$css = PostCss::create( $id );
				$css->update();
				$this->assertStringContainsStringIgnoringCase( '#00FF00', $css->get_content(), $what );
			}
			$said = Diff::render( Journal::get_change( $done['change_id'] ) );
			$this->assertSame( $now !== $then, false !== strpos( $said, 'Elementor is turned ' . ( $then ? 'on' : 'off' ) ), $what );

			$this->assertTrue( Journal::undo_change( $done['change_id'] ), $what . (string) Journal::last_error() );
			$this->assertSame( $state, $this->whole_state( $id ), $what );
			$this->assertSame( '', get_post_meta( $id, '_elementor_css', true ), $what . ': its styles are built again' );
			if ( $now ) {
				$this->assertStringContainsStringIgnoringCase( '#FF0000', ( new PostCss( $id ) )->get_content(), $what );
			}
		}
	}

	public function test_undoing_a_restore_brings_no_code_back_for_someone_who_may_not_place_it(): void {
		$this->grant_network_power();
		foreach ( array( 'design', 'mode' ) as $case ) {
			$id = $this->build( $this->heading( 'Then' ) );
			if ( 'mode' === $case ) {
				delete_post_meta( $id, '_elementor_edit_mode' );
			}
			$revision = $this->revision( $id );
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			$this->design( $id, array( self::box( 'box0001', 'container', array( self::widget( 'html001', 'html', array( 'html' => self::SCRIPT ) ) ) ) ) );
			$done  = $this->assertOk( $this->put_back( $id, $revision ) );
			$state = $this->whole_state( $id );
			add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
			$undone = Journal::undo_change( $done['change_id'] );
			$reason = Journal::last_error();
			remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ) );
			$this->assertFalse( $undone, $case );
			$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, $reason, $case );
			$this->assertSame( $state, $this->whole_state( $id ), $case );
			$this->assertTrue( Journal::undo_change( $done['change_id'] ), $case );
		}
	}

	public function test_restoring_a_revision_of_the_site_style_always_asks(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-kit-revision', 'app-password', $this->admin_id, 'cred' ) );
		wp_update_post( array( 'ID' => $this->kit, 'post_status' => 'draft' ) );
		$colour = static function ( string $color ): array {
			return array( 'system_colors' => array( array( '_id' => 'primary', 'title' => 'Primary', 'color' => $color ) ) );
		};
		update_post_meta( $this->kit, '_elementor_page_settings', $colour( '#111111' ) );
		$revision = $this->revision( $this->kit );
		update_post_meta( $this->kit, '_elementor_page_settings', $colour( '#222222' ) );
		$state = $this->state( $this->kit );

		$held = $this->put_back( $this->kit, $revision );
		$this->assertRefused( 'approval_required', $held, $this->kit, $state );
		list( $title, $lines, $facts ) = $this->card( $held );
		$this->assertStringContainsString( 'Elementor style', $title );
		$this->assertArrayHasKey( 'Affects', $facts );
		$this->assertSame( array( 'Colour "Primary": #222222 to #111111' ), $lines );
		$this->approve( $held );
		$done = $this->assertOk( $this->put_back( $this->kit, $revision ) );
		$this->assertJournaled( $done, 'elementor_kit', 'restore-revision' );
		$this->assertSame( '#111111', get_post_meta( $this->kit, '_elementor_page_settings', true )['system_colors'][0]['color'] );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( $state, $this->state( $this->kit ) );
	}

	private function typed( string $css, string $color = 'red', array $more = array() ): array {
		$variant = array(
			'meta'       => array( 'breakpoint' => 'desktop', 'state' => null ),
			'props'      => array( 'color' => array( '$$type' => 'color', 'value' => $color ) ),
			'custom_css' => '' === $css ? null : array( 'raw' => base64_encode( $css ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
		$element = self::widget( 'typed01', 'e-heading', array( 'title' => array( '$$type' => 'escaped-html', 'value' => 'Typed' ) ) );
		return array( self::box( 'box0001', 'container', array( array_merge( $element, array( 'styles' => array( 'e-typed01-1' => array( 'id' => 'e-typed01-1', 'label' => 'local', 'type' => 'class', 'variants' => array( $variant ) ) ) ), $more ) ) ) );
	}

	private function twins( string $first, string $second, string $kind = 'html' ): array {
		$field = 'html' === $kind ? 'html' : 'title';
		return array( self::box( 'box0001', 'container', array( self::widget( 'twin001', $kind, array( $field => $first ) ), self::widget( 'twin001', $kind, array( $field => $second ) ), self::widget( 'other01', 'heading', array( 'title' => 'Other' ) ) ) ) );
	}

	/** A published page that shows one design, with a revision of another. */
	private function page_and_revision( array $now, array $then, array $args = array() ): array {
		$id       = $this->build( $then, $args + array( 'post_status' => 'publish' ) );
		$revision = $this->revision( $id );
		$this->design( $id, $now );
		return array( $id, $revision );
	}

	private function limit_to_content(): void {
		add_filter(
			'elementor/editor/user/restrictions',
			static function (): array {
				return array( 'editor' => array( 'design' ) );
			}
		);
		RoleCeiling::activate( $this->admin_id, 'editor' );
	}

	private function without_code_rights( callable $call ) {
		add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
		$result = $call();
		remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ) );
		return $result;
	}

	public function test_elements_that_share_an_id_are_each_on_the_card_of_a_restore(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-twins', 'app-password', $this->admin_id, 'cred' ) );
		list( $id, $revision )   = $this->page_and_revision( $this->twins( '<b>One</b>', '<b>Two</b>' ), $this->twins( self::SCRIPT, '<b>Two</b>' ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertLine( 'window.tracker', $lines );
		$this->assertStringContainsString( 'puts code on the page', $facts['Contains code'] );

		list( $id, $revision )   = $this->page_and_revision( $this->twins( self::SCRIPT, '<b>Two</b>' ), $this->twins( self::SCRIPT, self::SCRIPT ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertStringContainsString( 'puts code on the page', $facts['Contains code'], 'a second copy of the same script is new' );
		$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $id, $revision ) ), $id, $this->state( $id ) );

		list( $id, $revision )   = $this->page_and_revision( $this->twins( self::SCRIPT, '<b>Two</b>' ), $this->twins( '<b>Two</b>', self::SCRIPT ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertStringContainsString( 'already has', $facts['Contains code'], 'the same script in the other one of the two' );
		$this->assertLine( 'window.tracker', $lines );

		list( $id, $revision ) = $this->page_and_revision( $this->twins( 'One', 'Two', 'heading' ), $this->twins( 'One', 'Two', 'heading' ) );
		$design                = json_decode( get_post_meta( $revision, '_elementor_data', true ), true );
		$design[0]['elements'][0]['settings']['title_color'] = '#FF0000';
		update_metadata( 'post', $revision, '_elementor_data', wp_slash( wp_json_encode( $design ) ) );
		$state = $this->state( $id );
		$this->limit_to_content();
		$result = $this->put_back( $id, $revision );
		RoleCeiling::deactivate();
		$this->assertRefused( 'design_locked', $result, $id, $state );
	}

	public function test_an_edit_next_to_elements_that_share_an_id_leaves_each_as_it_was(): void {
		$id   = $this->build( $this->twins( 'One', 'Two', 'heading' ) );
		$edit = array( array( 'op' => 'update', 'id' => 'other01', 'settings' => array( 'title' => 'Changed' ) ), array( 'op' => 'move', 'id' => 'other01', 'position' => 0 ) );
		$done = $this->assertOk( $this->change( $id, $edit ) );
		$this->assertSame( array( 'Changed', 'One', 'Two' ), array_column( array_column( json_decode( get_post_meta( $id, '_elementor_data', true ), true )[0]['elements'], 'settings' ), 'title' ) );

		$twins = json_decode( get_post_meta( $id, '_elementor_data', true ), true );
		$twins[0]['elements'][1]['settings']['title'] = 'First of two';
		$row  = Journal::get_change( $done['change_id'] );
		$said = Elementor::history( json_decode( $row['after'], true ), array( 'meta' => array( '_elementor_data' => array( wp_json_encode( $twins ) ) ) ) );
		$this->assertLine( '"One" to "First of two"', $said['lines'] );
	}

	public function test_a_restore_shows_and_checks_what_newer_elements_keep_outside_their_settings(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-typed', 'app-password', $this->admin_id, 'cred' ) );
		$css                     = 'color:red;background:url(https://example.com/x.png)';
		list( $id, $revision )   = $this->page_and_revision( $this->typed( '', 'blue' ), $this->typed( $css ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertLine( 'Custom CSS (contains code)', $lines );
		$this->assertLine( $css, $lines );
		$this->assertLine( 'Color: "blue" to "red"', $lines );
		$this->assertStringContainsString( 'puts code on the page', $facts['Contains code'] );
		$state = $this->state( $id );
		$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $id, $revision ) ), $id, $state );

		$done = $this->assertOk( $this->restore_with_approval( $id, $revision ) );
		$said = Diff::render( Journal::get_change( $done['change_id'] ) );
		$this->assertStringContainsString( 'Custom CSS', $said );
		$this->assertStringContainsString( '&quot;blue&quot; to &quot;red&quot;', $said );
		$plain = $this->revision( $id );
		update_metadata( 'post', $plain, '_elementor_data', wp_slash( wp_json_encode( $this->typed( '' ) ) ) );
		$removed = $this->assertOk( $this->restore_with_approval( $id, $plain ) );
		$this->assertFalse( $this->without_code_rights( fn() => Journal::undo_change( $removed['change_id'] ) ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
		$this->assertTrue( Journal::undo_change( $removed['change_id'] ), (string) Journal::last_error() );

		$others = array(
			'styles'          => array( $this->typed( '', 'green' ), 'Color: "red" to "green"' ),
			'breaks out'      => array( $this->typed( '', 'red}body{color:red' ), '(contains code)' ),
			'interactions'    => array( $this->typed( '', 'red', array( 'interactions' => array( 'version' => 1, 'items' => array( array( 'id' => 'fade' ) ) ) ) ), 'Interactions: set to' ),
			'editor_settings' => array( $this->typed( '', 'red', array( 'editor_settings' => array( 'title' => 'Hero' ) ) ), 'Name in the editor: set to "Hero"' ),
			'version'         => array( $this->typed( '', 'red', array( 'version' => '0.1' ) ), 'Element version: set to "0.1"' ),
			'isInner'         => array( $this->typed( '', 'red', array( 'isInner' => true ) ), 'Inner element: set to "yes"' ),
			'something new'   => array( $this->typed( '', 'red', array( 'hideFrom' => 'phones' ) ), 'HideFrom: set to "phones"' ),
		);
		foreach ( $others as $what => list( $then, $line ) ) {
			list( $id, $revision ) = $this->page_and_revision( $this->typed( '' ), $then );
			list( , $lines )       = $this->card( $this->put_back( $id, $revision ) );
			$this->assertLine( $line, $lines );
			$state = $this->state( $id );
			$this->limit_to_content();
			$result = $this->put_back( $id, $revision );
			RoleCeiling::deactivate();
			remove_all_filters( 'elementor/editor/user/restrictions' );
			$this->assertRefused( 'design_locked', $result, $id, $state );
			Guard::end_call();
		}
	}

	public function test_an_element_of_another_type_with_the_same_id_is_a_new_one(): void {
		$then = $this->heading( 'Then' );
		$then[0]['elements'][0]['widgetType'] = 'html';
		$then[0]['elements'][0]['settings']   = array();
		$said = Elementor::history( array( 'meta' => array( '_elementor_data' => array( wp_json_encode( $this->heading( 'Now' ) ) ) ) ), array( 'meta' => array( '_elementor_data' => array( wp_json_encode( $then ) ) ) ) );
		$this->assertSame( array( 'Removed Heading "Now"', 'Added HTML' ), $said['lines'] );
	}

	public function test_a_restore_covers_every_field_elementor_copies(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-fields', 'app-password', $this->admin_id, 'cred' ) );
		$make = function (): array {
			$id = $this->build( $this->heading( 'Footer' ), array( 'post_type' => 'elementor_library', 'post_status' => 'publish' ) );
			update_post_meta( $id, '_elementor_template_type', 'section' );
			update_post_meta( $id, '_elementor_conditions', array( 'include/general', 'exclude/singular/page/12' ) );
			update_post_meta( $id, '_elementor_popup_display_settings', array( 'triggers' => array( 'page_load' => 'yes' ) ) );
			update_post_meta( $id, '_elementor_controls_usage', array( 'heading' => array( 'count' => 7 ) ) );
			$revision = $this->revision( $id );
			update_post_meta( $id, '_elementor_conditions', array( 'include/singular/page/7' ) );
			update_post_meta( $id, '_elementor_popup_display_settings', array( 'triggers' => array( 'page_load' => '' ) ) );
			update_post_meta( $id, '_elementor_controls_usage', array( 'heading' => array( 'count' => 1 ) ) );
			return array( $id, $revision );
		};
		$edits = array(
			array( 0, '_elementor_conditions', array( 'include/archive' ) ),
			array( 1, '_elementor_conditions', array( 'include/archive' ) ),
			array( 0, '_elementor_popup_display_settings', array() ),
			array( 1, '_elementor_something_new', 'x' ),
		);
		foreach ( $edits as list( $side, $key, $value ) ) {
			$pair = $make();
			$held = $this->put_back( ...$pair );
			$this->approve( $held );
			update_metadata( 'post', $pair[ $side ], $key, $value );
			$again = $this->put_back( ...$pair );
			$this->assertWPError( $again, $key );
			$this->assertNotSame( $held->get_error_data()['approval_id'], $again->get_error_data()['approval_id'], $key );
		}

		list( $id, $revision ) = $make();
		$held                  = $this->put_back( $id, $revision );
		list( , $lines )       = $this->card( $held );
		$this->assertLine( 'Where it shows: "on page 7" to "on the whole site, not on page 12"', $lines );
		$this->assertLine( 'Popup display settings', $lines );
		$this->assertLine( 'count of the settings in use', $lines );
		$this->assertStringNotContainsString( '_elementor', implode( "\n", $lines ) );

		$this->approve( $held );
		update_post_meta( $id, '_elementor_click_tracking', 41 );
		update_post_meta( $id, '_elementor_css', array( 'time' => 1 ) );
		$done = $this->assertOk( $this->put_back( $id, $revision ) );
		$said = Diff::render( Journal::get_change( $done['change_id'] ) );
		$this->assertStringContainsString( 'Where it shows', $said );
		$this->assertStringNotContainsString( 'count of the settings', $said );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( array( 'include/singular/page/7' ), get_post_meta( $id, '_elementor_conditions', true ) );

		$state = $this->state( $id );
		$this->limit_to_content();
		$result = $this->put_back( $id, $revision );
		RoleCeiling::deactivate();
		$this->assertRefused( 'design_locked', $result, $id, $state );
	}

	private function kept_as( string $key, string $value, int $id ): string {
		$this->assertIsArray( json_decode( $value, true ), 'control: it can be read' );
		update_post_meta( $id, $key, wp_slash( $value ) );
		return $value;
	}

	private function font( string $family ): string {
		return $this->variables( $family, 'heading-font', 'e-gv-1', array( 'type' => 'global-font-variable' ) )['_elementor_global_variables'];
	}

	public function test_a_restore_that_would_lose_what_is_on_the_page_is_refused(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-lost', 'app-password', $this->admin_id, 'cred' ) );
		$page    = $this->build( $this->heading( 'Now' ), array( 'post_status' => 'publish' ) );
		$classes = static fn( string $font ) => (string) wp_json_encode( array( 'items' => array( 'g-1' => array( 'id' => 'g-1', 'label' => 'title', 'variants' => array( array( 'props' => array( 'font-family' => array( '$$type' => 'string', 'value' => $font ) ) ) ) ) ) ) );
		$quoted  = '"Open Sans", sans-serif';
		$cases   = array(
			'variables'                => array( $this->kit, '_elementor_global_variables', $this->font( $quoted ), $this->font( 'Lora' ), 'the site\'s variables' ),
			'classes'                  => array( $this->kit, '_elementor_global_classes', $classes( $quoted ), $classes( 'Lora' ), 'the site\'s classes' ),
			'another field, on a page' => array( $page, '_elementor_component_variants', '{"name":"\"Wide\""}', '{"name":"Wide"}', 'Component variants' ),
		);
		foreach ( $cases as $what => list( $id, $key, $then, $now, $said ) ) {
			$this->kept_as( $key, $then, $id );
			$revision = $this->revision( $id );
			$this->assertNull( json_decode( (string) get_metadata( 'post', $revision, $key, true ), true ), 'control: Elementor breaks its own copy of the ' . $what );
			$this->kept_as( $key, $now, $id );
			$state  = $this->state( $id );
			$counts = array( $this->count_rows( 'approvals' ), $this->count_rows( 'changes' ), count( wp_get_post_revisions( $id ) ) );

			$refused = $this->put_back( $id, $revision );
			$this->assertRefused( 'unreadable_revision', $refused, $id, $state );
			$this->assertStringContainsString( $said, $refused->get_error_message() );
			$this->assertStringContainsString( 'Nothing was changed', $refused->get_error_message() );
			$this->assertSame( $now, get_post_meta( $id, $key, true ), $what );
			$this->assertSame( $counts, array( $this->count_rows( 'approvals' ), $this->count_rows( 'changes' ), count( wp_get_post_revisions( $id ) ) ), $what );

			update_metadata( 'post', $revision, $key, wp_slash( $then ) );
			$this->assertSame( $then, get_metadata( 'post', $revision, $key, true ), 'control: the revision can be read' );
			$this->assertRefused( 'unreadable_revision', $this->put_back( $id, $revision ), $id, $state );
			$this->assertSame( $now, get_post_meta( $id, $key, true ), $what . ': restoring would break it' );
			delete_post_meta( $id, $key );
		}

		$revision = $this->revision( $page );
		update_metadata( 'post', $revision, '_elementor_data', '[{"id":"box0001","settings":{"title":"A "quote""}}]' );
		$refused = $this->put_back( $page, $revision );
		$this->assertRefused( 'unreadable_revision', $refused, $page, $this->state( $page ) );
		$this->assertStringContainsString( 'the design of the page', $refused->get_error_message() );
	}

	public function test_a_restore_that_loses_nothing_goes_through(): void {
		$this->grant_network_power();
		$key = '_elementor_global_variables';

		$then     = $this->kept_as( $key, $this->font( 'Open Sans, sans-serif' ), $this->kit );
		$revision = $this->revision( $this->kit );
		$this->kept_as( $key, $this->font( 'Lora' ), $this->kit );
		$this->assertOk( $this->restore_with_approval( $this->kit, $revision ) );
		$this->assertSame( $then, get_post_meta( $this->kit, $key, true ) );
		$this->assertStringContainsString( '--heading-font:Open Sans, sans-serif', $this->stylesheet( $this->kit ) );

		foreach ( array( 'nothing there now' => '', 'not readable there either' => '{"data":{"e-gv-1":{"value":""Lora""}}}' ) as $what => $now ) {
			$this->kept_as( $key, $this->font( '"Open Sans"' ), $this->kit );
			$revision = $this->revision( $this->kit );
			delete_post_meta( $this->kit, $key );
			if ( '' !== $now ) {
				update_post_meta( $this->kit, $key, $now );
			}
			$this->assertOk( $this->restore_with_approval( $this->kit, $revision ), $what );
		}

		$id = $this->build( $this->heading( 'She said "hello" \\ and left' ), array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_elementor_oembed_cache', wp_slash( '{"title":"A \"quoted\" video"}' ) );
		$then     = get_post_meta( $id, '_elementor_data', true );
		$revision = $this->revision( $id );
		$this->design( $id, $this->heading( 'Later' ) );
		$this->assertOk( $this->restore_with_approval( $id, $revision ) );
		$this->assertSame( $then, get_post_meta( $id, '_elementor_data', true ), 'quotes in the design are safe, and what Elementor derives does not count' );

		$revision = $this->revision( $id );
		delete_metadata( 'post', $revision, '_elementor_edit_mode' );
		$this->kept_as( '_elementor_component_variants', '{"name":"\"Wide\""}', $id );
		$this->assertOk( $this->restore_with_approval( $id, $revision ) );
		$this->assertSame( '{"name":"\"Wide\""}', get_post_meta( $id, '_elementor_component_variants', true ), 'Elementor copies nothing from a revision made without it' );
	}

	public function test_undo_brings_quoted_variables_back_exactly(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-quotes', 'app-password', $this->admin_id, 'cred' ) );
		$key = '_elementor_global_variables';
		$this->kept_as( $key, $this->font( 'Lora' ), $this->kit );
		$revision = $this->revision( $this->kit );
		$quoted   = $this->kept_as( $key, $this->font( '"Open Sans", "Über \\ Sans", sans-serif' ), $this->kit );

		$done = $this->assertOk( $this->restore_with_approval( $this->kit, $revision ) );
		$this->assertSame( $this->font( 'Lora' ), get_post_meta( $this->kit, $key, true ), 'control: the restore changes them' );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( $quoted, get_post_meta( $this->kit, $key, true ) );
		$this->assertStringContainsString( '--heading-font:"Open Sans"', $this->stylesheet( $this->kit ) );

		$input = array( 'colors' => array( array( 'id' => 'primary', 'color' => '#112233' ) ) );
		$this->approve( $this->run_ability( 'update-elementor-kit', $input ) );
		$done = $this->assertOk( $this->run_ability( 'update-elementor-kit', $input ) );
		$this->assertSame( $quoted, get_post_meta( $this->kit, $key, true ), 'a change of the colours leaves them alone' );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ), (string) Journal::last_error() );
		$this->assertSame( $quoted, get_post_meta( $this->kit, $key, true ) );
	}

	public function test_a_restore_leaves_no_old_video_details_behind(): void {
		$this->grant_network_power();
		$id    = $this->build( $this->heading( 'Now' ), array( 'post_status' => 'publish' ) );
		$video = wp_json_encode( array( 'https://example.com/video' => array( 'title' => 'An old title' ) ), JSON_UNESCAPED_SLASHES );
		update_post_meta( $id, '_elementor_oembed_cache', $video );
		$revision = $this->revision( $id );
		$this->assertSame( $video, get_metadata( 'post', $revision, '_elementor_oembed_cache', true ), 'control: Elementor copies it' );
		delete_post_meta( $id, '_elementor_oembed_cache' );
		$this->design( $id, $this->heading( 'Later' ) );

		$this->assertOk( $this->restore_with_approval( $id, $revision ) );
		$this->assertSame( '', get_post_meta( $id, '_elementor_oembed_cache', true ) );
	}

	public function test_custom_css_in_a_field_of_the_site_style_counts_as_code(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-classes', 'app-password', $this->admin_id, 'cred' ) );
		$css     = 'outline:3px solid red';
		$classes = static function ( ?array $custom ): string {
			return (string) wp_json_encode( array( 'items' => array( 'g-1' => array( 'variants' => array( array( 'custom_css' => $custom ) ) ) ) ) );
		};
		update_post_meta( $this->kit, '_elementor_global_classes', wp_slash( $classes( array( 'raw' => base64_encode( $css ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$revision = $this->revision( $this->kit );
		update_post_meta( $this->kit, '_elementor_global_classes', wp_slash( $classes( null ) ) );
		$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $this->kit, $revision ) ), $this->kit, $this->state( $this->kit ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $this->kit, $revision ) );
		$this->assertLine( 'Global classes (contains code)', $lines );
		$this->assertLine( $css, $lines );
		$this->assertStringContainsString( 'puts code', $facts['Contains code'] );
	}

	/**
	 * @param array<string,mixed> $fields
	 */
	private function site_style( array $fields ): void {
		foreach ( $fields as $key => $value ) {
			update_post_meta( $this->kit, $key, wp_slash( $value ) );
		}
		Plugin::$instance->documents->get( $this->kit, false );
	}

	private function variables( string $value, string $label = 'brand', string $id = 'e-gv-1', array $more = array() ): array {
		$variable = $more + array(
			'type'  => 'global-color-variable',
			'label' => $label,
			'value' => $value,
			'order' => 1,
		);
		return array(
			'_elementor_global_variables' => (string) wp_json_encode(
				array(
					'data'      => array( $id => $variable ),
					'watermark' => 1,
					'version'   => 1,
				)
			),
		);
	}

	private function global_class( array $class, string $label = 'button-large' ): array {
		$variant = array(
			'meta'  => array( 'breakpoint' => 'desktop', 'state' => $class['state'] ?? null ),
			'props' => array( 'color' => array( '$$type' => 'color', 'value' => $class['color'] ?? 'red' ) ),
		);
		$item    = array( 'id' => 'g-1', 'type' => 'class', 'label' => $label, 'variants' => array( $variant ) );
		return array(
			'_elementor_global_classes'        => (string) wp_json_encode( array( 'items' => array( 'g-1' => $item ), 'order' => array( 'g-1' ) ) ),
			'_elementor_global_classes_labels' => array( 'g-1' => $label ),
			'_elementor_global_classes_order'  => array( 'order' => array( 'g-1' ) ),
		);
	}

	private function colors( string $color, string $id = 'brand1' ): array {
		return array( '_elementor_page_settings' => array( 'custom_colors' => array( array( '_id' => $id, 'title' => 'Brand', 'color' => $color ) ) ) );
	}

	public function test_a_site_style_that_breaks_out_of_the_stylesheet_counts_as_code(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-sheet', 'app-password', $this->admin_id, 'cred' ) );
		$out   = 'red;} body{display:none';
		$cases = array(
			'variable value'        => array( $this->variables( $out ), $this->variables( 'red' ) ),
			'variable JSON value'   => array( $this->variables( '{}' ), $this->variables( 'red' ) ),
			'variable octets'       => array( $this->variables( 'red/%aa*' ), $this->variables( 'red' ) ),
			'variable once copied'  => array( array( '_elementor_global_variables' => addslashes( addslashes( $this->variables( $out )['_elementor_global_variables'] ) ) ), $this->variables( 'red' ) ),
			'variable label'        => array( $this->variables( 'red', 'a:red;} body{color' ), $this->variables( 'red' ) ),
			'deleted variable id'   => array( $this->variables( 'red', 'brand', 'a:red;} body{color', array( 'deleted_at' => '2026-01-01 00:00:00' ) ), $this->variables( 'red' ) ),
			'class property'        => array( $this->global_class( array( 'color' => $out ) ), $this->global_class( array() ) ),
			'class state'           => array( $this->global_class( array( 'state' => ', body' ) ), $this->global_class( array() ) ),
			'class label'           => array( $this->global_class( array(), 'button-large, body' ), $this->global_class( array() ) ),
			'class label on its own' => array( array( '_elementor_global_classes_labels' => array( 'g-1' => 'a, body' ) ), array( '_elementor_global_classes_labels' => array( 'g-1' => 'a' ) ) ),
			'colour'                => array( $this->colors( $out ), $this->colors( '#112233' ) ),
			'colour id'             => array( $this->colors( '#112233', 'a:red;} body{color' ), $this->colors( '#112233' ) ),
		);
		foreach ( $cases as $what => list( $then, $now ) ) {
			$this->site_style( $then );
			$revision = $this->revision( $this->kit );
			$this->site_style( $now );
			$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $this->kit, $revision ) ), $this->kit, $this->state( $this->kit ) );
			list( , $lines, $facts ) = $this->card( $this->put_back( $this->kit, $revision ) );
			$this->assertLine( '(contains code)', $lines );
			$this->assertStringContainsString( 'puts code', $facts['Contains code'] ?? '', $what );
		}
	}

	public function test_a_site_style_change_that_masks_to_the_same_is_still_listed(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-masked-style', 'app-password', $this->admin_id, 'cred' ) );
		$title = static function ( string $title ): array {
			return array( '_elementor_page_settings' => array( 'custom_colors' => array( array( '_id' => 'brand1', 'title' => $title, 'color' => '#112233' ) ) ) );
		};
		$this->site_style( $title( 'info@mysite.com' ) );
		$revision = $this->revision( $this->kit );
		$this->site_style( $title( 'ivan@mallory.com' ) );
		$held = $this->put_back( $this->kit, $revision );
		list( , $lines ) = $this->card( $held );
		$this->assertLine( 'title ivan@mallory.com to title info@mysite.com', $lines );
		$this->assertOnlyTheCardShows( array( 'info@mysite.com', 'ivan@mallory.com' ), $held );
		$this->assertStringContainsString( '"i***@m***.com": changes in a part that is hidden here', $held->get_error_message() );
	}

	public function test_a_page_edit_shows_contact_details_on_the_card_only(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-page-address', 'app-password', $this->admin_id, 'cred' ) );
		$id   = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'Write to info@mysite.com' ) ) ) ) ), array( 'post_status' => 'publish' ) );
		$held = $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => 'Write to ivan@mallory.com' ) ) ) );
		list( , $lines ) = $this->card( $held );
		$this->assertLine( '"Write to info@mysite.com" to "Write to ivan@mallory.com"', $lines );
		$this->assertOnlyTheCardShows( array( 'info@mysite.com', 'ivan@mallory.com' ), $held );
	}

	public function test_a_variable_or_class_that_stays_open_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-open', 'app-password', $this->admin_id, 'cred' ) );
		$next = '--next:blue';
		$both = function ( array $first ) use ( $next ): array {
			$style                    = json_decode( $first['_elementor_global_variables'], true );
			$style['data']['e-gv-9'] = array( 'type' => 'global-color-variable', 'label' => 'next', 'value' => 'blue', 'order' => 2 );
			return array( '_elementor_global_variables' => (string) wp_json_encode( $style ) );
		};
		$plain = $both( $this->variables( 'red' ) );
		$cases = array(
			'value'               => array( $both( $this->variables( 'red(' ) ), $plain, '--brand:red(; ' . $next, 'red(' ),
			'value with a quote'  => array( $both( $this->variables( "Rock'n" ) ), $plain, "--brand:Rock'n; " . $next, "Rock'n" ),
			'value cleaned'       => array( $both( $this->variables( "url(%aa'x)" ) ), $plain, "--brand:url('x); " . $next, "url(%aa'x)" ),
			'name'                => array( $both( $this->variables( 'red', 'brand[' ) ), $plain, '--brand[:red; ' . $next, 'brand[' ),
			'deleted id'          => array( $both( $this->variables( 'red', 'brand', 'e-gv(', array( 'deleted_at' => '2026-01-01 00:00:00' ) ) ), $plain, '--e-gv(:red; ' . $next, 'e-gv(' ),
			'a variable added'    => array( $both( $this->variables( 'url(x', 'extra' ) ), $plain, '--extra:url(x; ' . $next, 'url(x' ),
			'property of a class' => array( $this->global_class( array( 'color' => 'red(' ) ), $this->global_class( array() ), '', 'red(' ),
		);
		foreach ( $cases as $what => list( $then, $now, $printed, $shown ) ) {
			$this->site_style( $then );
			if ( '' !== $printed ) {
				$this->assertStringContainsString( $printed, $this->stylesheet( $this->kit ), 'control: Elementor prints the ' . $what );
			}
			$revision = $this->revision( $this->kit );
			$this->site_style( $now );
			$this->assertRestoreIsCode( $this->kit, $revision, $shown, $what );
		}

		$this->site_style( $both( $this->variables( 'red(' ) ) );
		$this->site_style( $plain );
		$back = $this->revision( $this->kit );
		$this->site_style( $both( $this->variables( 'red(' ) ) );
		$done = $this->assertOk( $this->restore_with_approval( $this->kit, $back ) );
		$this->assertFalse( $this->without_code_rights( fn() => Journal::undo_change( $done['change_id'] ) ) );
		$this->assertSame( $plain['_elementor_global_variables'], get_post_meta( $this->kit, '_elementor_global_variables', true ), 'an undo that brings it back is refused' );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ), (string) Journal::last_error() );
	}

	public function test_ordinary_values_in_the_site_style_are_not_code(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-ordinary', 'app-password', $this->admin_id, 'cred' ) );
		$cases = array(
			array( $this->variables( '#112233' ), $this->variables( 'rgba(10, 20, 30, 0.5)', 'brand-2' ) ),
			array( $this->variables( 'clamp(1rem, 2vw + 1rem, 3rem)', 'größe_1' ), $this->variables( '100%' ) ),
			array( $this->variables( "'Open Sans', sans-serif" ), $this->variables( '"Open Sans"' ) ),
			array( $this->variables( 'Open Sans, sans-serif' ), $this->variables( 'Lora', 'brand', 'e-gv-1', array( 'deleted_at' => '2026-01-01 00:00:00' ) ) ),
			array( $this->global_class( array( 'state' => 'focus-visible', 'color' => 'hsl(120deg 75% 25%)' ), 'DUP_card1' ), $this->global_class( array( 'state' => 'e--selected' ), 'card' ) ),
			array( $this->colors( '#11223344' ), $this->colors( 'rgb(1, 2, 3)', 'a1b2c3d' ) ),
			array( $this->variables( 'linear-gradient(90deg, var(--a, #fff) 0%, rgb(0 0 0 / 50%))' ), $this->variables( 'url("https://example.com/a.png")' ) ),
			array( $this->variables( '1 / 2' ), $this->variables( '"Rock \'n\' Roll", serif' ) ),
		);
		foreach ( $cases as $what => list( $then, $now ) ) {
			$this->site_style( $then );
			$revision = $this->revision( $this->kit );
			$this->site_style( $now );
			$held = $this->without_code_rights( fn() => $this->put_back( $this->kit, $revision ) );
			$this->assertWPError( $held );
			$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $what . ': ' . $held->get_error_message() );
			list( , $lines, $facts ) = $this->card( $held );
			$this->assertNotSame( array(), $lines );
			$this->assertStringNotContainsString( 'contains code', implode( "\n", $lines ) );
			$this->assertArrayNotHasKey( 'Contains code', $facts );
		}
	}

	private function stylesheet( int $id ): string {
		Plugin::$instance->documents->get( $id, false );
		return (string) ( new \Elementor\Core\Files\CSS\Post( $id ) )->get_content();
	}

	public function test_a_design_that_breaks_out_of_the_stylesheet_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-design-sheet', 'app-password', $this->admin_id, 'cred' ) );
		$out      = 'red;} body{display:none';
		$button   = static function ( string $color, string $id = 'butt001' ): array {
			return array( self::box( 'box0001', 'container', array( self::widget( $id, 'button', array( 'text' => 'Go', 'background_background' => 'gradient', 'background_color' => 'blue', 'background_color_b' => $color ) ) ) ) );
		};
		$icons    = static function ( string $id ): array {
			return array( self::box( 'box0001', 'container', array( self::widget( 'soci001', 'social-icons', array( 'social_icon_list' => array( array( '_id' => $id, 'item_icon_color' => 'custom', 'item_icon_primary_color' => 'red', 'social_icon' => array( 'value' => 'fab fa-x', 'library' => 'fa-brands' ) ) ) ) ) ) ) );
		};
		$state    = $this->typed( '' );
		$css_name = $this->typed( '' );
		$state[0]['elements'][0]['styles']['e-typed01-1']['variants'][0]['meta']['state'] = ', body';
		$css_name[0]['elements'][0]['styles']['e-typed01-1']['cssName']                   = 'a, body';

		$cases = array(
			'second gradient colour' => array( $button( $out ), $button( 'red' ), 'body{display:none' ),
			'element id'             => array( $button( 'red', 'a{color:red} body' ), $button( 'red' ), 'a{color:red} body' ),
			'list item id'           => array( $icons( 'a{color:red} body' ), $icons( 'item001' ), 'a{color:red} body' ),
			'state'                  => array( $state, $this->typed( '' ), '' ),
			'class name'             => array( $css_name, $this->typed( '' ), '' ),
		);
		foreach ( $cases as $what => list( $then, $now, $printed ) ) {
			list( $id, $revision ) = $this->page_and_revision( $now, $then );
			if ( '' !== $printed ) {
				$this->design( $id, $then );
				$this->assertStringContainsString( $printed, $this->stylesheet( $id ), 'control: Elementor prints the ' . $what );
				$this->design( $id, $now );
			}
			$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $id, $revision ) ), $id, $this->state( $id ) );
			list( , $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
			$this->assertLine( '(contains code)', $lines );
			$this->assertStringContainsString( 'puts code', $facts['Contains code'] ?? '', $what );
		}
	}

	public function test_an_edit_cannot_break_out_of_the_stylesheet_through_a_gradient(): void {
		$this->grant_network_power();
		$id    = $this->build( $this->heading( 'Now' ) );
		$state = $this->state( $id );
		$edit  = function ( string $color ) use ( $id ) {
			return $this->change( $id, array( array( 'op' => 'update', 'id' => 'box0001', 'settings' => array( 'background_background' => 'gradient', 'background_color' => 'blue', 'background_color_b' => $color ) ) ) );
		};
		$this->assertRefused( 'unsafe_value', $this->without_code_rights( fn() => $edit( 'red;} body{display:none' ) ), $id, $state );
		$this->assertOk( $this->without_code_rights( fn() => $edit( 'rgba(1, 2, 3, 0.5)' ) ) );
	}

	private function assertRestoreIsCode( int $id, int $revision, string $shown, string $what ): void {
		$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $id, $revision ) ), $id, $this->state( $id ) );
		list( , $lines, $facts ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertLine( '(contains code)', $lines );
		$this->assertLine( $shown, $lines );
		$this->assertStringContainsString( 'puts code', $facts['Contains code'] ?? '', $what );
	}

	private function assertRestoreIsOrdinary( int $id, int $revision, string $what ): void {
		$held = $this->without_code_rights( fn() => $this->put_back( $id, $revision ) );
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $what . ': ' . $held->get_error_message() );
		list( , $lines, $facts ) = $this->card( $held );
		$this->assertStringNotContainsString( 'contains code', implode( "\n", $lines ), $what );
		$this->assertArrayNotHasKey( 'Contains code', $facts, $what );
	}

	public function test_a_variable_is_checked_as_elementor_cleans_it(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-cleaned', 'app-password', $this->admin_id, 'cred' ) );
		$hidden = 'red/%a%aaa*';
		$this->assertSame( 'red/*', sanitize_text_field( $hidden ), 'control: WordPress strips it more than once' );
		$cases = array(
			'value'      => $this->variables( $hidden ),
			'label'      => $this->variables( 'red', $hidden ),
			'deleted id' => $this->variables( 'red', 'brand', $hidden, array( 'deleted_at' => '2026-01-01 00:00:00' ) ),
		);
		foreach ( $cases as $what => $then ) {
			$this->site_style( $then );
			$revision = $this->revision( $this->kit );
			$this->site_style( $this->variables( 'blue' ) );
			$this->assertRestoreIsCode( $this->kit, $revision, '%a%aaa*', $what );
		}
		foreach ( array( 'calc(100% / 3)', 'calc(2 * 1rem)', '50%' ) as $value ) {
			$this->site_style( $this->variables( $value ) );
			$revision = $this->revision( $this->kit );
			$this->site_style( $this->variables( 'blue' ) );
			$this->assertRestoreIsOrdinary( $this->kit, $revision, $value );
		}
	}

	public function test_an_encoded_character_that_ends_a_style_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-encoded', 'app-password', $this->admin_id, 'cred' ) );
		$button = static function ( string $color ): array {
			return array( self::box( 'box0001', 'container', array( self::widget( 'butt001', 'button', array( 'text' => 'Go', 'button_text_color' => $color ) ) ) ) );
		};
		$hidden = 'red&amp;position:fixed';

		list( $id, $revision ) = $this->page_and_revision( $button( 'blue' ), $button( $hidden ) );
		$this->design( $id, $button( $hidden ) );
		$this->assertStringContainsString( 'position:fixed', $this->stylesheet( $id ), 'control: Elementor prints it as a rule of its own' );
		$this->design( $id, $button( 'blue' ) );
		$this->assertRestoreIsCode( $id, $revision, $hidden, 'restore' );
		$edit = fn( string $color ) => $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'button_text_color' => $color ) ) ) );
		$this->assertRefused( 'unsafe_value', $this->without_code_rights( fn() => $edit( $hidden ) ), $id, $this->state( $id ) );

		list( $id, $revision ) = $this->page_and_revision( $button( 'blue' ), $button( 'rgba(1, 2, 3, 0.5)' ) );
		$this->assertRestoreIsOrdinary( $id, $revision, 'an ordinary colour' );
		$held = $this->without_code_rights( fn() => $edit( 'rgba(1, 2, 3, 0.5)' ) );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
	}

	public function test_a_link_to_the_site_style_that_is_more_than_an_id_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-links', 'app-password', $this->admin_id, 'cred' ) );
		$button = static function ( string $link ): array {
			return array( self::box( 'box0001', 'container', array( self::widget( 'butt001', 'button', array( 'text' => 'Go', '__globals__' => array( 'button_text_color' => $link ) ) ) ) ) );
		};
		$icons  = static function ( string $link ): array {
			return array( self::box( 'box0001', 'container', array( self::widget( 'soci001', 'social-icons', array( 'social_icon_list' => array( array( '_id' => 'item001', 'item_icon_color' => 'custom', '__globals__' => array( 'item_icon_primary_color' => $link ), 'social_icon' => array( 'value' => 'fab fa-x', 'library' => 'fa-brands' ) ) ) ) ) ) ) );
		};
		$plain  = 'globals/colors?id=primary';
		$hidden = $plain . '&x=);} body{display:none';

		foreach ( array( 'button' => $button, 'list item' => $icons ) as $what => $make ) {
			list( $id, $revision ) = $this->page_and_revision( $make( '' ), $make( $hidden ) );
			$this->design( $id, $make( $hidden ) );
			$this->assertStringContainsString( 'body{display:none', $this->stylesheet( $id ), 'control: Elementor prints the link of the ' . $what );
			$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'box0001' ) ) ) );
			$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
			$this->design( $id, $make( '' ) );
			$this->assertRestoreIsCode( $id, $revision, $hidden, $what );

			list( $id, $revision ) = $this->page_and_revision( $make( '' ), $make( $plain . "\n" ) );
			$this->assertRestoreIsCode( $id, $revision, $plain, $what . ', line break' );

			list( $id, $revision ) = $this->page_and_revision( $make( '' ), $make( $plain ) );
			$this->assertRestoreIsOrdinary( $id, $revision, $what );
		}
	}

	/** A widget of another plugin, which prints its images in a style attribute. */
	private function add_widget(): string {
		$widget = new class() extends \Elementor\Widget_Base {
			public function get_name() {
				return 'flip-card-of-another-plugin';
			}

			public function get_title() {
				return 'Flip card';
			}

			protected function register_controls() {
				$fields = new \Elementor\Repeater();
				$fields->add_control( 'any_name', array( 'type' => 'media' ) );
				$fields->add_control( 'url', array( 'type' => 'url' ) );
				$this->start_controls_section( 'all', array( 'label' => 'All' ) );
				$this->add_control( 'cards', array( 'type' => 'repeater', 'fields' => $fields->get_controls() ) );
				$words = new \Elementor\Repeater();
				$words->add_control( 'word', array( 'type' => 'text' ) );
				$this->add_control( 'words', array( 'type' => 'repeater', 'fields' => $words->get_controls(), 'frontend_available' => true ) );
				$this->end_controls_section();
			}

			protected function render() {
				echo '<p>Card</p>';
				foreach ( (array) $this->get_settings_for_display( 'cards' ) as $index => $card ) {
					$this->add_render_attribute( 'card' . $index, 'style', 'background-image:url(' . implode( ',', (array) $card['any_name']['url'] ) . ')' );
					echo '<div ' . $this->get_render_attribute_string( 'card' . $index ) . '></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
			}
		};
		Plugin::$instance->widgets_manager->register( $widget );
		return $widget->get_name();
	}

	/** What a browser reads from the markup Elementor prints for a page. */
	private function markup( int $id ): string {
		Plugin::$instance->documents->get( $id, false );
		return html_entity_decode( (string) Plugin::$instance->frontend->get_builder_content( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	public function test_an_address_that_breaks_out_of_a_style_attribute_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-inline', 'app-password', $this->admin_id, 'cred' ) );
		$added  = $this->add_widget();
		$root   = 'https://example.org/';
		$cards  = static fn( string $name, string $url ) => self::widget( 'item001', $name, array( 'cards' => array( array( '_id' => 'card001', 'any_name' => array( 'id' => '', 'url' => $url ) ) ) ) );
		$src    = static fn( string $url ) => array( '$$type' => 'image-src', 'value' => array( 'id' => null, 'url' => array( '$$type' => 'url', 'value' => $url ), 'alt' => array( '$$type' => 'string', 'value' => 'A (b); c' ) ) );
		$poster = static fn( string $url ) => array( 'poster_enabled' => array( '$$type' => 'boolean', 'value' => true ), 'poster' => array( '$$type' => 'image', 'value' => array( 'src' => $src( $url ), 'size' => array( '$$type' => 'string', 'value' => 'full' ) ) ) );
		$in_box = static fn( array $widget ) => array( self::box( 'box0001', 'container', array( $widget ) ) );
		$places = array(
			'video overlay' => static fn( string $url ) => $in_box( self::widget( 'item001', 'video', array( 'youtube_url' => 'https://www.youtube.com/watch?v=XHOmBV4js_E', 'show_image_overlay' => 'yes', 'image_overlay' => array( 'id' => '', 'url' => $url ) ) ) ),
			'slideshow'     => static fn( string $url ) => array( array_merge( self::box( 'item001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ) ), array( 'settings' => array( 'background_background' => 'slideshow', 'background_slideshow_gallery' => array( array( 'id' => '', 'url' => $url ) ) ) ) ) ),
			'video poster'  => static fn( string $url ) => $in_box( self::widget( 'item001', 'e-self-hosted-video', $poster( $url ) ) ),
			'other widget'  => static fn( string $url ) => $in_box( $cards( $added, $url ) ),
			'missing one'   => static fn( string $url ) => $in_box( $cards( 'a-widget-that-is-off', $url ) ),
			'image'         => static fn( string $url ) => $in_box( self::widget( 'item001', 'image', array( 'image' => array( 'id' => '', 'url' => $url ) ) ) ),
			'gallery'       => static fn( string $url ) => $in_box( self::widget( 'item001', 'image-carousel', array( 'carousel' => array( array( 'id' => '', 'url' => $url ) ) ) ) ),
			'icon'          => static fn( string $url ) => $in_box( self::widget( 'item001', 'icon', array( 'selected_icon' => array( 'library' => 'svg', 'value' => array( 'id' => '', 'url' => $url ) ) ) ) ),
		);
		$coded  = 'a.jpg&#92;u0022&#92;u0029&#92;u003bposition:fixed';
		$cases  = array(
			array( 'video overlay', 'a.jpg);position:fixed;inset:0', 'url(' . $root . 'a.jpg);position:fixed' ),
			array( 'video overlay', 'a.jpg&#41;&#59;position:fixed', 'url(' . $root . 'a.jpg);position:fixed' ),
			array( 'video overlay', 'a.jpg)&rpar;position:fixed', 'url(' . $root . 'a.jpg)&rpar;position:fixed' ),
			array( 'video overlay', "a.jpg)\n;position:fixed", "a.jpg)\n;position:fixed" ),
			array( 'slideshow', 'a.jpg");position:fixed;inset:0', 'a.jpg\");position:fixed' ),
			array( 'slideshow', "a.jpg\n);position:fixed", 'a.jpg\n);position:fixed' ),
			array( 'slideshow', $coded, html_entity_decode( $coded ) ),
			array( 'video poster', 'a.jpg);position:fixed;inset:0', 'url(' . $root . 'a.jpg);position:fixed' ),
			array( 'other widget', 'a.jpg);position:fixed;inset:0', 'url(' . $root . 'a.jpg);position:fixed' ),
			array( 'other widget', "a.jpg');position:fixed;inset:0", 'url(' . $root . "a.jpg');position:fixed" ),
			array( 'missing one', 'a.jpg);position:fixed;inset:0', '' ),
			array( 'image', 'a.jpg);position:fixed;inset:0', '' ),
			array( 'gallery', 'a.jpg);position:fixed;inset:0', '' ),
			array( 'icon', 'a.svg);position:fixed;inset:0', '' ),
		);
		foreach ( $cases as $case => list( $place, $file, $printed ) ) {
			Context::set( new Context( 'elementor-inline', 'client-' . $case, $this->admin_id, 'cred-' . $case ) );
			$make = $places[ $place ];
			$what = $place . ': ' . $file;
			list( $id, $revision ) = $this->page_and_revision( $make( $root . 'plain.jpg' ), $make( $root . $file ) );
			$this->design( $id, $make( $root . $file ) );
			if ( '' !== $printed ) {
				$this->assertStringContainsString( $printed, str_replace( '\/', '/', $this->markup( $id ) ), 'control: Elementor prints it, ' . $what );
			}
			$item = $make( $root . $file )[0];
			$item = 'item001' === $item['id'] ? $item : $item['elements'][0];
			$this->design( $id, $make( $root . 'plain.jpg' ) );
			$this->assertRestoreIsCode( $id, $revision, 'position:fixed', $what );
			$this->design( $id, $make( $root . $file ) );
			if ( 'video poster' !== $place ) {
				$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'item001' ) ) ) );
				$this->assertRefused( 'missing one' === $place ? 'missing_widgets' : 'code_not_allowed', $copy, $id, $this->state( $id ) );
			}
			$this->design( $id, $make( $root . 'plain.jpg' ) );
			if ( 'icon' !== $place && ElementorSettings::controls( $item['widgetType'] ?? 'container' ) ) {
				$patch = array_intersect_key( $item['settings'], array_flip( array( 'image_overlay', 'background_slideshow_gallery', 'image', 'carousel', 'cards' ) ) );
				$edit  = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'item001', 'settings' => $patch ) ) );
				$this->assertRefused( 'unsafe_value', $this->without_code_rights( $edit ), $id, $this->state( $id ) );
				list( , $lines ) = $this->card( $edit() );
				$this->assertLine( '(contains code)', $lines );
			}
		}

		$long = str_repeat( 'a', 2 * MB_IN_BYTES );
		$this->assertTrue( ElementorMedia::ends_style( array(), array( 'url' => $root . 'a.jpg);position:fixed;--b:' . $long ) ), 'a long address' );
		$this->assertTrue( ElementorMedia::ends_style( array(), array( array( 'url' => $root . 'a.jpg");position:fixed;--b:' . $long ) ) ), 'a long address in a slideshow' );
		$held = static fn( string $url ) => array( '$$type' => 'component-instance', 'value' => array( 'overrides' => array( array( 'override_value' => $poster( $url )['poster'] ) ) ) );
		$this->assertTrue( ElementorMedia::ends_style( array(), $held( $root . 'a.jpg);position:fixed' ) ), 'an image handed to a component' );
		$this->assertFalse( ElementorMedia::ends_style( array(), $held( $root . 'photo(1).jpg' ) ) );

		foreach ( $places as $place => $make ) {
			Context::set( new Context( 'elementor-inline', 'client-' . $place, $this->admin_id, 'cred-' . $place ) );
			foreach ( array( 'photo(1).jpg', 'photo (1) (2).jpg?a=1&b=2', 'photo(1).jpg?a=1&amp;b=2', 'a;b.jpg' ) as $file ) {
				list( $id, $revision ) = $this->page_and_revision( $make( $root . 'plain.jpg' ), $make( $root . $file ) );
				$this->assertRestoreIsOrdinary( $id, $revision, $place . ': ' . $file );
			}
		}
		$link = static fn( string $url ) => $in_box( self::widget( 'item001', 'button', array( 'text' => 'Go', 'link' => array( 'url' => $url, 'is_external' => 'on' ) ) ) );
		list( $id, $revision ) = $this->page_and_revision( $link( $root ), $link( $root . 'Page_(one);v=2' ) );
		$this->assertRestoreIsOrdinary( $id, $revision, 'a link is no image' );
		Plugin::$instance->widgets_manager->unregister( $added );
	}

	public function test_an_image_address_that_is_not_text_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-address-list', 'app-password', $this->admin_id, 'cred' ) );
		$added  = $this->add_widget();
		$slides = static fn( $url ) => array( array_merge( self::box( 'item001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ) ), array( 'settings' => array( 'background_background' => 'slideshow', 'background_slideshow_gallery' => array( array( 'id' => '', 'url' => $url ) ) ) ) ) );
		$other  = static fn( $url ) => array( self::box( 'box0001', 'container', array( self::widget( 'item001', $added, array( 'cards' => array( array( '_id' => 'card001', 'any_name' => array( 'id' => '', 'url' => $url ) ) ) ) ) ) ) );
		$plain  = 'https://example.org/plain.jpg';
		$cases  = array(
			array( $slides, array( 'https://example.org/a.jpg")', ';position:fixed' ) ),
			array( $slides, array( array( array( 'https://example.org/a.jpg");position:fixed' ) ) ) ),
			array( $slides, array( '$$type' => 'url', 'value' => array( 'https://example.org/a.jpg' ) ) ),
			array( $slides, array( 'https://example.org/a.jpg' ) ),
			array( $other, array( 'https://example.org/a.jpg)', ';position:fixed' ) ),
		);
		foreach ( $cases as $case => list( $make, $url ) ) {
			list( $id, $revision ) = $this->page_and_revision( $make( $plain ), $make( $url ) );
			$this->design( $id, $make( $url ) );
			if ( $slides === $make ) {
				$this->assertStringContainsString( (string) wp_json_encode( $url ), $this->markup( $id ), 'control: Elementor hands it to the browser as it is' );
			}
			$this->design( $id, $make( $plain ) );
			$this->assertRestoreIsCode( $id, $revision, 'https://example.org/a.jpg', 'case ' . $case );
			$this->design( $id, $make( $url ) );
			$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'item001' ) ) ) );
			$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
		}

		list( $id, $revision ) = $this->page_and_revision( $slides( $plain ), $slides( '' ) );
		$this->assertRestoreIsOrdinary( $id, $revision, 'no address' );
		$links = static fn( string $url, string $name ) => array( self::box( 'box0001', 'container', array( self::widget( 'item001', $name, array( 'cards' => array( array( '_id' => 'card001', 'url' => array( 'url' => $url, 'is_external' => true, 'nofollow' => '' ) ) ) ) ) ) ) );
		foreach ( array( $added, 'a-widget-that-is-off' ) as $name ) {
			list( $id, $revision ) = $this->page_and_revision( $links( $plain, $name ), $links( 'https://example.org/other(1)', $name ) );
			$this->assertRestoreIsOrdinary( $id, $revision, 'a link under the name url: ' . $name );
		}
		Plugin::$instance->widgets_manager->unregister( $added );
	}

	public function test_code_in_a_tag_is_found_however_the_tag_is_written(): void {
		$this->grant_network_power();
		$this->require_approval();
		$cases = array(
			"<img src=x\nonerror=alert(1)>",
			"<img src=x\tonerror=alert(1)>",
			"<img src=x\fonerror=alert(1)>",
			'<img src=x&#10;onerror=alert(1)>',
			'&lt;img src=x&#10;onerror=alert(1)&gt;',
			'<b data-caption="&lt;img src=x&#13;onerror=alert(1)&gt;">Hi</b>',
			'<img alt=">" src=x onerror=alert(1)>',
			"<p title='a&quot; b=' onclick=alert(1) c='>'>Hi</p>",
			'<!-- <img alt=">" src=x onerror=alert(1)> -->',
			'<b data-caption="<img alt=\'>\' src=x onerror=alert(1)>">Hi</b>',
			'<noscript><p title="</noscript><img src=x>">Hi</p></noscript>',
			'<p title="Hi" onclick="alert(1)"',
			'<p 1 onclick="alert(1)">Hi</p>',
		);
		$links = array(
			"<a\nhref=\"javascript:alert(1)\">Go</a>",
			'<a/href="javascript:alert(1)">Go</a>',
			'<a title=">" href="javascript:alert(1)">Go</a>',
			"<a href=\"java\nscript:alert(1)\">Go</a>",
			'<a href="&#1;javascript:alert(1)">Go</a>',
			'<a href="javascript:alert(1)"',
		);
		foreach ( array_merge( $cases, $links ) as $case => $title ) {
			Context::set( new Context( 'elementor-tags', 'client-' . $case, $this->admin_id, 'cred-' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $this->heading( 'Now' ), $this->heading( $title ) );
			$this->assertRestoreIsCode( $id, $revision, false === strpos( $title, 'alert(1)' ) ? 'noscript' : 'alert(1)', $title );
			$edit = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => $title ) ) ) );
			$this->assertRefused( 'unsafe_value', $this->without_code_rights( $edit ), $id, $this->state( $id ) );
			if ( in_array( $title, $links, true ) ) {
				$this->assertRefused( 'unsafe_value', $edit(), $id, $this->state( $id ) );
			}
			$this->design( $id, $this->heading( $title ) );
			$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'head001' ) ) ) );
			$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
		}

		$ordinary = array(
			"<a\nhref=\"https://example.com/?a=1&amp;b=2\"\ntitle=\"1 > 0\">Go</a>",
			'I <3 you, 5 < 6 and 7 > 6',
			"<p class=\"on\">One<br/>Two &amp; three</p>\n<!-- more -->",
			'<img src="x.jpg" alt="the switch is on = lit">',
			'<p class="on" 1>Hi</p>',
			'<a href="https://example.com/data=javascript-guide">Go</a>',
			'<b data-caption="&lt;em&gt;Hi&lt;/em&gt;">Hi</b>',
		);
		foreach ( $ordinary as $case => $title ) {
			Context::set( new Context( 'elementor-tags', 'plain-' . $case, $this->admin_id, 'cred-p' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $this->heading( 'Now' ), $this->heading( $title ) );
			$this->assertRestoreIsOrdinary( $id, $revision, $title );
			$held = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => $title ) ) ) ) );
			$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $title );
		}
	}

	public function test_code_that_a_shortcode_puts_together_is_found(): void {
		$this->grant_network_power();
		$this->require_approval();
		add_shortcode( 'x', '__return_empty_string' );
		add_shortcode( 'keep', static fn( $atts, $content = '' ) => $content );
		add_shortcode( 'say', static fn( $atts ) => $atts['text'] );
		$live = array(
			'<[x]img src=x onerror=alert(1)>',
			'<[x]script>alert(1)</script>',
			'<[keep]img src=x onerror=alert(1)>[/keep]',
			'<[say text="img src=x onerror=alert(1)"]>',
			'<a [say text="onclick=alert(1)"]>Go</a>',
			// To WordPress a tag ends at the first ">", also inside quotes.
			'<a title=">[x]">Go</a><b title=\'>[/x]" on[keep]click[/keep]=alert(1) c="\'>Hi</b> "Hi">',
		);
		foreach ( $live as $title ) {
			$tags  = new \WP_HTML_Tag_Processor( do_shortcode( $title ) );
			$found = false;
			while ( $tags->next_tag() ) {
				$found = $found || 'SCRIPT' === $tags->get_tag() || $tags->get_attribute_names_with_prefix( 'on' );
			}
			$this->assertTrue( $found, 'control: it runs on the page: ' . $title );
		}
		$cases = array(
			'<a [x]onclick=alert(1)>Go</a>',
			'<img src=x on[x]error=alert(1)>',
			'<img src=x on[x]zz[/x]error=alert(1)>',
			'<i[x]mg src=x on[[x]]error=alert(1)>',
			'&lt;[x]img src=x onerror=alert(1)&gt;',
			'&amp;lt;[x]script&amp;gt;alert(1)&amp;lt;/script&amp;gt;',
			'<b data-caption="&lt;[x]img src=x onerror=alert(1)&gt;">Hi</b>',
			'<b>alert(1)</[x]b>',
			'<<a title=">[x]">Go</a>[/x]" on[keep]click[/keep]=alert(1) c="\'>Hi</b> "Hi">',
		);
		$links = array(
			'<a href="java[x]script:alert(1)">Go</a>',
			'<a href[x]="javascript:alert(1)">Go</a>',
			'<a href="java[x]zz[/x]script:alert(1)">Go</a>',
			'<a href="java[keep]script[/keep]:alert(1)">Go</a>',
			'&lt;a href="java[x]script:alert(1)"&gt;Go&lt;/a&gt;',
			'<[x]a href="javascript:alert(1)">Go</a>',
			'java[x]script:alert(1)',
		);
		foreach ( array_merge( $live, $cases, $links ) as $case => $title ) {
			Context::set( new Context( 'elementor-shortcodes', 'client-' . $case, $this->admin_id, 'cred-' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $this->heading( 'Now' ), $this->heading( $title ) );
			$this->assertRestoreIsCode( $id, $revision, 'alert(1)', $title );
			$edit = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => $title ) ) ) );
			$this->assertRefused( 'unsafe_value', $this->without_code_rights( $edit ), $id, $this->state( $id ) );
			$result = $edit();
			$this->assertSame( in_array( $title, $links, true ) ? 'site_switchboard_unsafe_value' : 'site_switchboard_approval_required', $result->get_error_code(), $title );
			$this->design( $id, $this->heading( $title ) );
			$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'head001' ) ) ) );
			$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
		}
		$link = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'link' => array( 'url' => 'java[x]script:alert(1)' ) ) ) ) );
		$this->assertRefused( 'unsafe_value', $link(), $id, $this->state( $id ) );

		$ordinary = array(
			'[gallery ids="1,2"]',
			'<p>[gallery]</p>',
			'<a href="[my_url]">x</a>',
			'See [1] and 5 < 6',
			'<a href="/?ref=[my_url id="5"]" title="[1]">x</a> [note]<b>on</b> time[/note]',
			'<img src="x.jpg" alt="1 > 0">',
			'<img src="x.jpg" alt="1 &gt; 0"> [gallery]',
			'<b data-ids="[1,2]" data-list=\'["a","b"]\'>[[gallery]] is a shortcode</b>',
			'<textarea>[my_text]</textarea><!-- [gallery] -->',
			'[tabs][tab title="One"]<p>1</p>[/tab][tab title="Two"]<p>2</p>[/tab][/tabs]',
			'[javascript] and [script]: read more',
		);
		foreach ( $ordinary as $case => $title ) {
			Context::set( new Context( 'elementor-shortcodes', 'plain-' . $case, $this->admin_id, 'cred-p' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $this->heading( 'Now' ), $this->heading( $title ) );
			$this->assertRestoreIsOrdinary( $id, $revision, $title );
			$held = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'head001', 'settings' => array( 'title' => $title ) ) ) ) );
			$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $title );
		}
		array_map( 'remove_shortcode', array( 'x', 'keep', 'say' ) );
	}

	public function test_a_text_the_pattern_engine_gives_up_on_counts_as_code(): void {
		ElementorSettings::controls( 'heading' );
		$code  = static fn( string $title ) => ElementorSettings::code_in( 'heading', array( 'title' => $title ) )['title'] ?? array();
		$cases = array(
			'<script>alert(1)</script>',
			'<img src=x onerror=alert(1)>',
			'<a href="javascript:alert(1)">Go</a>',
			'<a title="Hi" href="javascript:alert(1)',
			'javascript:alert(1)',
			'<[x]script>alert(1)</script>',
			'<a [say text="onclick=alert(1)"]>Go</a>',
			'<i[x]mg src=x on[x]zz[/x]error=alert(1)>',
			'<a title=">[x]">Go</a>[/x]" on[keep]click[/keep]=alert(1) c="\'>Hi</b> "Hi">',
		);
		$style = $this->variables( 'red(' );
		$limit = ini_get( 'pcre.backtrack_limit' );
		$gave  = 0;
		$past  = array();
		try {
			foreach ( array( 0, 1, 2, 3, 4, 5, 7, 10, 15, 20, 30, 50, 100, 1000 ) as $low ) {
				ini_set( 'pcre.backtrack_limit', (string) $low ); // phpcs:ignore WordPress.PHP.IniSet.Risky
				$gave += false === preg_match( '/^(?:a|b)*c/', str_repeat( 'ab', 20 ) . 'dc' ) ? 1 : 0;
				foreach ( $cases as $title ) {
					$past[] = $code( $title ) ? '' : $low . ': ' . $title;
				}
				$past[] = ElementorParts::code_in_fields( $style ) ? '' : $low . ': a site variable';
			}
		} finally {
			ini_set( 'pcre.backtrack_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
		$this->assertGreaterThan( 2, $gave, 'control: the engine does give up' );
		$this->assertCount( 140, $past );
		$this->assertSame( array(), array_values( array_filter( $past ) ) );

		$this->assertNotSame( array(), $code( '<' . str_repeat( ' ', 1900000 ) . $cases[0] ), 'with the limits of PHP itself' );
		foreach ( array( '<p>Hi</p>', '<p>' . str_repeat( 'Some words [note] ', 100000 ) . '</p>', str_repeat( '5 < 6, ', 100000 ) ) as $title ) {
			$this->assertSame( array(), $code( $title ), 'ordinary: ' . substr( $title, 0, 40 ) );
		}
	}

	public function test_a_list_item_takes_only_a_plain_name_as_its_id(): void {
		$this->grant_network_power();
		$icon  = array( 'social_icon' => array( 'value' => 'fab fa-facebook', 'library' => 'fa-brands' ), 'item_icon_color' => 'custom', 'item_icon_primary_color' => 'red' );
		$page  = static fn( string $name ) => array( self::box( 'box0001', 'container', array( self::widget( 'soci001', 'social-icons', array( 'social_icon_list' => array( array( '_id' => $name ) + $icon ) ) ) ) ) );
		$out   = 'x{} body{display:none} .y';
		$id    = $this->build( $page( $out ) );
		$this->assertStringContainsString( 'body{display:none}', $this->stylesheet( $id ), 'control: Elementor prints it' );
		$this->design( $id, $page( 'item001' ) );
		$state = $this->state( $id );
		$edit  = fn( array $items ) => $this->change( $id, array( array( 'op' => 'update', 'id' => 'soci001', 'settings' => array( 'social_icon_list' => $items ) ) ) );
		foreach ( array( $out, "item001\n", 'a b', '.y', array( 'item001' ) ) as $name ) {
			foreach ( array( array( array( '_id' => $name ) + $icon ), array( 'item001' => array( '_id' => $name ) ) ) as $items ) {
				$this->assertRefused( 'bad_value', $this->without_code_rights( fn() => $edit( $items ) ), $id, $state );
				$this->assertRefused( 'bad_value', $edit( $items ), $id, $state );
			}
		}
		foreach ( array( 'item-2_B', 'größe', 7, str_repeat( 'a', 60 ) ) as $name ) {
			$this->assertOk( $this->without_code_rights( fn() => $edit( array( array( '_id' => $name ) + $icon ) ) ) );
			$this->assertSame( $name, $this->find( $id, 'soci001' )['settings']['social_icon_list'][0]['_id'] );
		}
		foreach ( array( '', null ) as $name ) {
			$this->assertOk( $edit( array( array( '_id' => $name ) + $icon ) ) );
			$this->assertMatchesRegularExpression( '/^[a-z0-9]+$/D', $this->find( $id, 'soci001' )['settings']['social_icon_list'][0]['_id'], 'an item without a name gets one' );
		}
	}

	public function test_an_encoded_quote_in_a_setting_the_browser_gets_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		$added  = $this->add_widget();
		$places = array(
			'text'         => static fn( string $text ) => array( self::box( 'item001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ), array( 'background_background' => 'video', 'background_video_link' => 'https://example.org/' . $text ) ) ),
			'gallery'      => static fn( string $text ) => array( self::box( 'item001', 'container', array( self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ), array( 'background_background' => 'slideshow', 'background_slideshow_gallery' => array( array( 'id' => '', 'url' => 'https://example.org/' . $text ) ) ) ) ),
			'list item'    => static fn( string $text ) => array( self::box( 'box0001', 'container', array( self::widget( 'item001', $added, array( 'words' => array( array( '_id' => 'word001', 'word' => $text ) ) ) ) ) ) ),
			'unknown part' => static fn( string $text ) => array( self::box( 'box0001', 'container', array( self::widget( 'item001', $added, array( 'words' => array( array( '_id' => 'word001', 'word' => 'Hi', 'other' => $text ) ) ) ) ) ) ),
		);
		$data   = function ( int $id ): array {
			Plugin::$instance->documents->get( $id, false );
			$tags = new \WP_HTML_Tag_Processor( (string) Plugin::$instance->frontend->get_builder_content( $id ) );
			while ( $tags->next_tag() ) {
				if ( 'item001' === $tags->get_attribute( 'data-id' ) ) {
					return (array) json_decode( (string) $tags->get_attribute( 'data-settings' ), true );
				}
			}
			return array();
		};
		foreach ( $places as $place => $make ) {
			foreach ( array( '&quot;', '&#34;', '&#x22;', '&#0034;' ) as $case => $quote ) {
				Context::set( new Context( 'elementor-front', 'client-' . $place . $case, $this->admin_id, 'cred-' . $place . $case ) );
				$text = 'x' . $quote . ',' . $quote . 'added' . $quote . ':' . $quote . 'y';
				list( $id, $revision ) = $this->page_and_revision( $make( 'plain' ), $make( $text ) );
				$this->design( $id, $make( $text ) );
				$this->assertStringContainsString( '"added":"y"', (string) wp_json_encode( $data( $id ) ), 'control: the browser reads one setting more, ' . $place );
				$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'item001' ) ) ) );
				$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
				$this->design( $id, $make( 'plain' ) );
				$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $id, $revision ) ), $id, $this->state( $id ) );
				list( , , $facts ) = $this->card( $this->put_back( $id, $revision ) );
				$this->assertStringContainsString( 'puts code', $facts['Contains code'] ?? '', $place );
				if ( 'unknown part' !== $place ) {
					$item  = $make( $text )[0];
					$item  = 'item001' === $item['id'] ? $item : $item['elements'][0];
					$patch = array_intersect_key( $item['settings'], array_flip( array( 'background_video_link', 'background_slideshow_gallery', 'words' ) ) );
					$edit  = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'item001', 'settings' => $patch ) ) );
					$this->assertRefused( 'unsafe_value', $this->without_code_rights( $edit ), $id, $this->state( $id ) );
					list( , $lines ) = $this->card( $edit() );
					$this->assertLine( '(contains code)', $lines );
				}
			}
			foreach ( array( '&#92;', '&#x5c;' ) as $slash ) {
				list( $id, $revision ) = $this->page_and_revision( $make( 'plain' ), $make( 'x' . $slash ) );
				$this->assertRefused( 'code_not_allowed', $this->without_code_rights( fn() => $this->put_back( $id, $revision ) ), $id, $this->state( $id ) );
			}
			foreach ( array( 'a.jpg?a=1&amp;b=2', 'a "b" \\ c', "it's &eacute; &lt; &amp;quot;" ) as $case => $text ) {
				Context::set( new Context( 'elementor-front', 'plain-' . $place . $case, $this->admin_id, 'cred-p' . $place . $case ) );
				list( $id, $revision ) = $this->page_and_revision( $make( 'plain' ), $make( $text ) );
				$this->assertRestoreIsOrdinary( $id, $revision, $place . ': ' . $text );
			}
		}
		Context::set( new Context( 'elementor-front', 'title', $this->admin_id, 'cred-title' ) );
		list( $id, $revision ) = $this->page_and_revision( $this->heading( 'Now' ), $this->heading( 'Say &quot;hi&quot;' ) );
		$this->assertRestoreIsOrdinary( $id, $revision, 'a title stays on the server' );
		Plugin::$instance->widgets_manager->unregister( $added );
	}

	public function test_a_change_in_a_masked_part_of_a_list_item_or_a_dynamic_tag_is_on_the_card(): void {
		$this->grant_network_power();
		$list = static fn( string $text ) => array( self::box( 'box0001', 'container', array( self::widget( 'list001', 'icon-list', array( 'icon_list' => array( array( '_id' => 'aaa', 'text' => 'One' ), array( '_id' => 'bbb', 'text' => $text ) ) ) ) ) ) );
		$id   = $this->build( $list( 'Write anna@example.com' ) );
		$edit = static fn( string $text ) => array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( 'bbb' => array( 'text' => $text ) ) ) ) );
		list( $lines, $facts ) = $this->preview( $id, $edit( 'Write alan@evil.com' ) );
		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( ', item 2. Text: changes in a part that is hidden here', $lines[0] );
		$this->assertStringNotContainsString( 'evil.com', $lines[0] );
		$this->assertArrayHasKey( 'Partly hidden', $facts );
		list( $lines ) = $this->preview( $id, $edit( 'Call us' ) );
		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( 'Call us', $lines[0] );

		$this->require_approval();
		Context::set( new Context( 'elementor-masked', 'app-password', $this->admin_id, 'cred' ) );
		$tag = fn( string $mail, string $tag ) => $this->heading( 'Hi', array( '__dynamic__' => array( 'title' => '[elementor-tag id="' . $tag . '" name="contact" settings="' . rawurlencode( (string) wp_json_encode( array( 'before' => $mail ) ) ) . '"]' ) ) );
		list( $id, $revision ) = $this->page_and_revision( $tag( 'anna@example.com', 'aaaaaaa' ), $tag( 'alan@evil.com', 'aaaaaaa' ) );
		$lines                 = $this->restore_lines( $id, $revision );
		$this->assertLine( '(dynamic): changes in a part that is hidden here', $lines );
		$this->assertStringNotContainsString( 'evil.com', implode( "\n", $lines ) );
		list( $id, $revision ) = $this->page_and_revision( $tag( 'Hi', 'aaaaaaa' ), $tag( 'Hi', 'bbbbbbb' ) );
		$this->assertStringNotContainsString( 'hidden here', implode( "\n", $this->restore_lines( $id, $revision ) ), 'a tag that only gets another id looks the same' );
	}

	public function test_a_comment_across_the_parts_of_a_style_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		$button = static fn( array $settings ) => array( self::box( 'box0001', 'container', array( self::widget( 'butt001', 'button', array( 'text' => 'Go' ) + $settings ) ) ) );
		$size   = static fn( $size, string $unit ) => array( 'typography_typography' => 'custom', 'typography_font_size' => array( 'size' => $size, 'unit' => $unit ) );
		$sides  = static fn( string $top, string $unit ) => array( 'text_padding' => array( 'top' => $top, 'right' => '2', 'bottom' => '3', 'left' => '4', 'unit' => $unit, 'isLinked' => '' ) );
		$shadow = static fn( string $blur, string $color ) => array( 'button_box_shadow_box_shadow_type' => 'yes', 'button_box_shadow_box_shadow' => array( 'horizontal' => 0, 'vertical' => 0, 'blur' => $blur, 'spread' => 0, 'color' => $color ) );
		$cases  = array(
			array( $button, $size( '1/', '*' ), 'font-size:1/*' ),
			array( $button, $size( 'calc(1px)/', '* 2' ), 'font-size:calc(1px)/* 2' ),
			array( $button, $sides( '1/', '*' ), 'padding:1/* 2*' ),
			array( $button, $shadow( '1/', '*' ), '' ),
			array( static fn( array $settings ) => array( self::box( 'butt001', 'container', array(), $settings ) ), array( 'flex_gap' => array( 'column' => '1/', 'row' => '2', 'unit' => '*', 'isLinked' => '' ) ), '1/*' ),
		);
		foreach ( $cases as $case => list( $make, $settings, $printed ) ) {
			Context::set( new Context( 'elementor-parts', 'client-' . $case, $this->admin_id, 'cred-' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $make( array() ), $make( $settings ) );
			if ( '' !== $printed ) {
				$this->design( $id, $make( $settings ) );
				$this->assertStringContainsString( $printed, $this->stylesheet( $id ), 'control: Elementor prints the parts next to each other' );
			}
			$this->design( $id, $make( $settings ) );
			$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'butt001' ) ) ) );
			$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
			$this->design( $id, $make( array() ) );
			$this->assertRestoreIsCode( $id, $revision, '1', 'case ' . $case );
			$edit = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => $settings ) ) );
			$this->assertRefused( 'unsafe_value', $this->without_code_rights( $edit ), $id, $this->state( $id ) );
		}

		$id   = $this->build( $button( $size( '1/', 'px' ) ) );
		$edit = fn( array $part ) => $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'typography_font_size' => $part ) ) ) );
		$this->assertRefused( 'unsafe_value', $this->without_code_rights( fn() => $edit( array( 'unit' => '*' ) ) ), $id, $this->state( $id ) );
		$this->assertOk( $this->without_code_rights( fn() => $edit( array( 'size' => 20, 'unit' => 'px' ) ) ) );

		$file     = array( 'id' => '', 'url' => 'https://example.org/image/', 'alt' => '*New', 'source' => 'url' );
		$ordinary = array(
			$size( 1.5, 'rem' ),
			$size( 'calc(100% / 3 * 2)', 'custom' ),
			$size( 'clamp(1rem, 2vw + 1rem, 3rem)', 'custom' ),
			$sides( '-1', '%' ),
			$sides( '', 'px' ),
			$shadow( '10', 'rgba(0,0,0,0.5)' ),
			array( 'background_background' => 'classic', 'background_image' => $file ),
		);
		foreach ( $ordinary as $case => $settings ) {
			Context::set( new Context( 'elementor-parts', 'plain-' . $case, $this->admin_id, 'cred-p' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $button( array() ), $button( $settings ) );
			$this->assertRestoreIsOrdinary( $id, $revision, (string) wp_json_encode( $settings ) );
		}
	}

	public function test_a_quote_or_bracket_that_stays_open_in_a_style_counts_as_code(): void {
		$this->grant_network_power();
		$this->require_approval();
		$button = static fn( array $settings ) => array( self::box( 'box0001', 'container', array( self::widget( 'butt001', 'button', array( 'text' => 'Go' ) + $settings ) ) ) );
		$size   = static fn( string $size, string $unit ) => array( 'typography_typography' => 'custom', 'typography_font_size' => array( 'size' => $size, 'unit' => $unit ) );
		$font   = static fn( string $font ) => array( 'typography_typography' => 'custom', 'typography_font_family' => $font );
		$image  = static fn( string $url, string $alt = '' ) => array( '_background_background' => 'classic', '_background_image' => array( 'id' => '', 'url' => $url, 'alt' => $alt ) );
		$mask   = static fn( string $url ) => array( '_mask_switch' => 'yes', '_mask_shape' => 'custom', '_mask_image' => array( 'id' => '', 'url' => $url ) );
		$cases  = array(
			array( array( 'button_text_color' => 'red(' ), 'color:red(;' ),
			array( array( 'button_text_color' => '"red' ), 'color:"red;' ),
			array( array( 'button_text_color' => "'red" ), "color:'red;" ),
			array( array( 'button_text_color' => 'rgb(1,2,3) (")"' ), 'color:rgb(1,2,3) (")";' ),
			array( array( '_grid_column' => 'custom', '_grid_column_custom' => '[a' ), 'grid-column:[a;' ),
			array( $font( '"("' ), 'font-family:""(""' ),
			array( $font( 'x"' ), 'font-family:"x""' ),
			array( $font( "a\nb" ), "font-family:\"a\nb\"" ),
			array( $size( '1', 'px(' ), 'font-size:1px(;' ),
			array( $size( 'calc(1px', ')' ), 'font-size:calc(1px);' ),
			array( $size( 'url', "(x'y) ( ')" ), "font-size:url(x'y) ( ');" ),
			array( $image( 'https://example.org/a.jpg"' ), 'url("https://example.org/a.jpg"")' ),
			array( $mask( "'https://example.org/a.jpg" ), "'https://example.org/a.jpg )" ),
		);
		foreach ( $cases as $case => list( $settings, $printed ) ) {
			Context::set( new Context( 'elementor-open', 'client-' . $case, $this->admin_id, 'cred-' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $button( array() ), $button( $settings ) );
			$this->design( $id, $button( $settings ) );
			$this->assertStringContainsString( $printed, $this->stylesheet( $id ), 'control: Elementor prints it as it is' );
			$copy = $this->without_code_rights( fn() => $this->change( $id, array( array( 'op' => 'duplicate', 'id' => 'butt001' ) ) ) );
			$this->assertRefused( 'code_not_allowed', $copy, $id, $this->state( $id ) );
			$this->design( $id, $button( array() ) );
			$this->assertRestoreIsCode( $id, $revision, 'contains code', $printed );
			$edit = fn() => $this->change( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => $settings ) ) );
			$this->assertRefused( 'unsafe_value', $this->without_code_rights( $edit ), $id, $this->state( $id ) );
		}

		$ordinary = array(
			array( 'button_text_color' => 'rgba(0,0,0,.5)' ),
			array( 'button_text_color' => 'color-mix(in srgb, var(--a, rgb(1 2 3)) 50%, white)' ),
			array( 'button_text_color' => 'linear-gradient(90deg, #fff 0%, rgba(0, 0, 0, 0.5) 100%)' ),
			array( '_grid_column' => 'custom', '_grid_column_custom' => '[full-start] / span 2' ),
			$font( '"Open Sans"' ),
			$font( "'Open Sans', sans-serif" ),
			$font( 'Open Sans' ),
			$size( 'calc(100% - 20px)', 'custom' ),
			$size( '(1rem + 2px) * (3 / 2)', 'custom' ),
			$image( "https://example.org/it's (1) (2.jpg", "It's 5\" wide (new" ),
			$mask( "https://example.org/it's (1).svg" ),
		);
		foreach ( $ordinary as $case => $settings ) {
			Context::set( new Context( 'elementor-open', 'plain-' . $case, $this->admin_id, 'cred-p' . $case ) );
			list( $id, $revision ) = $this->page_and_revision( $button( array() ), $button( $settings ) );
			$this->assertRestoreIsOrdinary( $id, $revision, (string) wp_json_encode( $settings ) );
		}
	}

	public function test_nothing_elementor_offers_itself_counts_as_code(): void {
		$sets = array( ElementorSettings::controls_of( Plugin::$instance->documents->get( $this->kit, false ) ) );
		foreach ( array_merge( array( 'container', 'section', 'column' ), array_keys( Plugin::$instance->widgets_manager->get_widget_types() ) ) as $name ) {
			$sets[] = ElementorSettings::controls( $name );
		}
		$checked = 0;
		$code    = array();
		foreach ( $sets as $controls ) {
			foreach ( $controls as $key => $control ) {
				$values = array( $control['default'] ?? null );
				if ( in_array( $control['type'] ?? '', array( 'select', 'choose', 'font' ), true ) ) {
					$values = array_merge( $values, array_map( 'strval', array_keys( 'font' === $control['type'] ? \Elementor\Fonts::get_fonts() : (array) ( $control['options'] ?? array() ) ) ) );
				}
				foreach ( $values as $value ) {
					++$checked;
					$code += ElementorSettings::code_in( '', array( $key => $value ), array( $key => $control ) );
				}
			}
		}
		$this->assertGreaterThan( 10000, $checked );
		$this->assertSame( array(), $code );
	}

	/** The lines of a restore as an agent or an email gets them. */
	private function restore_lines( int $id, int $revision ): array {
		return Preview::normalize( Elementor::preview_revision( get_post( $id ), get_post( $revision ) ) )['lists'][0]['items'];
	}

	public function test_a_site_style_change_in_a_masked_part_is_named(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-masked-title', 'app-password', $this->admin_id, 'cred' ) );
		$title = static fn( string $title, string $color = '#112233' ) => array( '_elementor_page_settings' => array( 'custom_colors' => array( array( '_id' => 'brand1', 'title' => $title, 'color' => $color ) ) ) );
		$this->site_style( $title( 'Write anna@example.com' ) );
		$revision = $this->revision( $this->kit );
		$this->site_style( $title( 'Write alan@evil.com' ) );
		$this->assertSame( array( '"Write a***@e***.com": changes in a part that is hidden here' ), $this->restore_lines( $this->kit, $revision ) );
		$done = $this->assertOk( $this->restore_with_approval( $this->kit, $revision ) );
		$html = wp_specialchars_decode( Diff::render( Journal::get_change( $done['change_id'] ) ), ENT_QUOTES );
		$this->assertStringContainsString( '"Write a***@e***.com": changes in a part that is hidden here', $html );
		$this->assertStringNotContainsString( 'evil.com', $html );
		$this->assertStringNotContainsString( 'example.com', $html );

		$this->site_style( $title( 'Write alan@evil.com', '#445566' ) );
		$this->assertSame( array( 'Colour "Write a***@e***.com": title Write a***@e***.com, #445566 to title Write a***@e***.com, #112233' ), $this->restore_lines( $this->kit, $revision ) );
		$this->site_style( $title( 'Sand' ) );
		$this->assertSame( array( 'Colour "Sand": title Sand to title Write a***@e***.com' ), $this->restore_lines( $this->kit, $revision ) );
		$this->site_style( $title( 'Write anna@example.com' ) );
		$this->assertStringNotContainsString( 'hidden here', implode( "\n", $this->restore_lines( $this->kit, $revision ) ), 'nothing changed' );
	}

	public function test_a_list_item_that_only_changes_its_name_in_the_stylesheet_is_on_the_card(): void {
		$this->grant_network_power();
		$this->require_approval();
		Context::set( new Context( 'elementor-item-names', 'app-password', $this->admin_id, 'cred' ) );
		$icons = static function ( string $first ): array {
			$items = array();
			foreach ( array( $first, 'same', 'same' ) as $name ) {
				$items[] = array( '_id' => $name, 'social_icon' => array( 'value' => 'fab fa-x', 'library' => 'fa-brands' ) );
			}
			return array( self::box( 'box0001', 'container', array( self::widget( 'soci001', 'social-icons', array( 'social_icon_list' => $items ) ) ) ) );
		};

		list( $id, $revision ) = $this->page_and_revision( $icons( 'item001' ), $icons( 'a{color:red} body' ) );
		$this->assertRestoreIsCode( $id, $revision, 'item 1. Its name in the stylesheet (contains code)', 'name' );
		list( , $lines ) = $this->card( $this->put_back( $id, $revision ) );
		$this->assertLine( 'item001', $lines );
		$this->assertLine( 'a{color:red} body', $lines );

		list( $id, $revision ) = $this->page_and_revision( $icons( 'item001' ), $icons( 'item002' ) );
		$this->assertRestoreIsOrdinary( $id, $revision, 'an ordinary name' );
	}

	public function test_fallback_fonts_and_colours_that_share_an_id_are_checked_and_shown(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-fallback', 'app-password', $this->admin_id, 'cred' ) );
		$fonts  = static function ( string $fonts ): array {
			return array( '_elementor_page_settings' => array( 'default_generic_fonts' => $fonts ) );
		};
		$colors = static function ( string $first ): array {
			return array( '_elementor_page_settings' => array( 'custom_colors' => array( array( '_id' => 'brand1', 'title' => 'Brand', 'color' => $first ), array( '_id' => 'brand1', 'title' => 'Other', 'color' => '#445566' ) ) ) );
		};
		$out    = 'serif;} body{display:none';
		foreach ( array( 'fonts' => $fonts, 'colours' => $colors ) as $what => $make ) {
			$this->site_style( $make( $out ) );
			$revision = $this->revision( $this->kit );
			$this->site_style( $make( 'fonts' === $what ? 'Sans-serif' : '#112233' ) );
			$this->assertRestoreIsCode( $this->kit, $revision, $out, $what );

			$this->site_style( $make( 'fonts' === $what ? 'Georgia, serif' : '#778899' ) );
			$revision = $this->revision( $this->kit );
			$this->site_style( $make( 'fonts' === $what ? 'Sans-serif' : '#112233' ) );
			$this->assertRestoreIsOrdinary( $this->kit, $revision, $what );
		}
	}

	/**
	 * @return array{0:mixed,1:string,2:mixed} The error, without the id in it.
	 */
	private function refusal( int $page, array $operations, int $file ): array {
		$result = Elementor::plan_page( array( 'post_id' => $page, 'operations' => $operations ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_bad_media', $result->get_error_code() );
		$this->assertStringContainsString( '#' . $file . ', which does not exist', $result->get_error_message() );
		return array( $result->get_error_code(), str_replace( '#' . $file, '#N', $result->get_error_message() ), $result->get_error_data() );
	}

	public function test_a_file_the_agent_may_not_see_looks_like_one_that_does_not_exist(): void {
		$hidden = $this->upload( 'board-minutes.jpg' );
		$url    = wp_get_attachment_url( $hidden );
		$shown  = $this->upload( 'shown.jpg' );
		$id     = $this->gallery_of_everything();
		$state  = $this->state( $id );
		$rules  = array(
			'user_has_cap' => static function ( array $caps ): array {
				return array_merge( $caps, array( 'upload_files' => false ) );
			},
			'map_meta_cap' => static function ( array $caps, string $cap, int $user, array $args ) use ( $hidden ): array {
				return 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $hidden ? array( 'do_not_allow' ) : $caps;
			},
		);
		$gallery = static function ( int $file ): array {
			return array( array( 'op' => 'update', 'id' => 'wpim001', 'settings' => array( 'wp' => array( 'ids' => array( $file ) ) ) ) );
		};
		foreach ( $rules as $hook => $rule ) {
			add_filter( $hook, $rule, 99, 4 );
			foreach ( self::places() as $name => $place ) {
				foreach ( array( array(), array( 'url' => $url ), array( 'url' => wp_get_attachment_url( $shown ) ) ) as $more ) {
					$missing = $this->refusal( $id, $this->set_file( $place, array( 'id' => 99999999 ) + $more ), 99999999 );
					$answer  = $this->refusal( $id, $this->set_file( $place, array( 'id' => $hidden ) + $more ), $hidden );
					$this->assertSame( $missing, $answer, $hook . ', ' . $name );
					$this->assertStringNotContainsString( 'board-minutes', (string) wp_json_encode( $answer ) );
				}
			}
			$this->assertSame( $this->refusal( $id, $gallery( 99999999 ), 99999999 ), $this->refusal( $id, $gallery( $hidden ), $hidden ), $hook . ', list of ids' );
			remove_filter( $hook, $rule, 99 );
		}
		add_filter( 'map_meta_cap', $rules['map_meta_cap'], 99, 4 );
		$this->assertRefused( 'bad_media', $this->change( $id, $this->set_file( self::places()['widget'], array( 'id' => $hidden ) ) ), $id, $state );
		$link = array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( 'bbb' => array( 'link' => array( 'url' => 'https://example.com/', 'id' => $hidden ) ) ) ) ) );
		$this->assertOk( $this->change( $id, $link ) );
		$this->refusal( $id, $this->set_file( self::places()['icon in a list item'], array( 'id' => $hidden ) ), $hidden );

		$image = array( 'id' => $hidden, 'url' => $url );
		$icon  = array( 'value' => $image, 'library' => 'svg' );
		$held  = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => $image ) ), self::widget( 'list001', 'icon-list', array( 'icon_list' => array( array( '_id' => 'aaa', 'selected_icon' => $icon ) ) ) ) ) ) ) );
		$this->assertOk( $this->change( $held, array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => array( 'id' => $hidden, 'alt' => 'Us' ) ) ) ) ) );
		$this->assertOk( $this->change( $held, array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( array( 'text' => 'New', 'selected_icon' => $icon ) ) ) ) ) ) );
		$this->assertOk( $this->change( $held, array( array( 'op' => 'duplicate', 'id' => 'box0001' ) ) ) );
		$this->refusal( $held, array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( '_background_image' => array( 'id' => $hidden ) ) ) ), $hidden );
		remove_filter( 'map_meta_cap', $rules['map_meta_cap'], 99 );
	}

	public function test_a_query_this_site_does_not_use_is_not_stored(): void {
		$file = $this->upload( 'boat.jpg' );
		$url  = wp_get_attachment_url( $file );
		$id   = $this->gallery_of_everything();
		foreach ( self::places() as $name => $place ) {
			$edit = $this->set_file( $place, array( 'id' => $file, 'url' => $url . '?next=//elsewhere.example.net' ) );
			list( $lines ) = $this->preview( $id, $edit );
			$this->assertLine( $url . '"', $lines );
			$this->assertStringNotContainsString( '?', implode( "\n", $lines ), $name );
			$this->assertOk( $this->change( $id, $edit ) );
			$this->assertStringNotContainsString( 'elsewhere', (string) wp_json_encode( $this->tree( $id ) ), $name );
		}

		$signed = static function ( $address ) {
			return $address . '?v=7';
		};
		$place  = self::places()['widget'];
		add_filter( 'wp_get_attachment_url', $signed );
		$this->assertOk( $this->change( $id, $this->set_file( $place, array( 'id' => $file, 'url' => $url . '?v=7' ) ) ) );
		$this->assertSame( $url . '?v=7', $this->find( $id, 'imag001' )['settings']['image']['url'] );
		remove_filter( 'wp_get_attachment_url', $signed );
		$this->assertOk( $this->change( $id, $this->set_file( $place, array( 'alt' => 'A boat' ) ) ) );
		$this->assertSame( $url . '?v=7', $this->find( $id, 'imag001' )['settings']['image']['url'], 'what the page had stays' );
	}

	public function test_code_next_to_a_file_is_found_in_what_is_stored(): void {
		$file  = $this->upload( 'real.jpg' );
		$image = array( 'id' => $file, 'url' => 'javascript:alert(1)' );
		$icon  = array( 'value' => $image, 'library' => 'svg' );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => $image ) ), self::widget( 'list001', 'icon-list', array( 'icon_list' => array( array( '_id' => 'aaa', 'text' => 'One', 'selected_icon' => $icon ) ) ) ) ) ) ) );
		$new   = array( 'id' => $this->upload( 'new.jpg' ) );
		list( $lines ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => $new ) ) ) );
		$this->assertLine( 'Choose Image (contains code', $lines );
		list( $lines ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'list001', 'settings' => array( 'icon_list' => array( 'aaa' => array( 'selected_icon' => array( 'value' => $new, 'library' => 'svg' ) ) ) ) ) ) );
		$this->assertLine( 'Icon (contains code', $lines );
	}

	public function test_contact_details_next_to_a_moved_file_are_masked(): void {
		$file  = $this->upload( 'real.jpg' );
		$image = array( 'id' => $file, 'url' => 'https://example.com/a.jpg?for=someone@example.com' );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => $image ) ), self::widget( 'head001', 'heading', array( 'title' => 'Hi' ) ) ) ) ) );
		$move  = array( array( 'op' => 'move', 'id' => 'imag001', 'position' => 1 ) );
		list( $lines, $facts ) = $this->preview( $id, $move );
		$this->assertLine( wp_get_attachment_url( $file ), $lines );
		$this->assertStringNotContainsString( 'someone@example.com', implode( "\n", $lines ) );
		$this->assertArrayHasKey( 'Partly hidden', $facts );
		$this->assertStringNotContainsString( 'someone@example.com', (string) wp_json_encode( $this->assertOk( $this->change( $id, $move ) ) ) );
	}

	public function test_the_card_says_so_when_only_the_words_about_a_file_are_masked(): void {
		$long  = $this->upload( 'the_whole_team_at_the_autumn_gathering_by_the_lake.jpg' );
		$short = $this->upload( 'short.jpg' );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'imag001', 'image', array( 'image' => array( 'id' => $long, 'url' => wp_get_attachment_url( $short ) ) ) ) ) ) ) );
		list( $lines, $facts ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'imag001', 'settings' => array( 'image' => array( 'id' => $short ) ) ) ) );
		$this->assertLine( '[redacted]', $lines );
		$this->assertArrayHasKey( 'Partly hidden', $facts );
	}

	public function test_a_wordpress_gallery_names_its_files(): void {
		$one   = $this->upload( 'one.jpg' );
		$two   = $this->upload( 'two.jpg' );
		$id    = $this->build( array( self::box( 'box0001', 'container', array( self::widget( 'wpga001', 'wp-widget-media_gallery', array() ) ) ) ) );
		$state = $this->state( $id );
		$set   = static function ( array $ids ): array {
			return array( array( 'op' => 'update', 'id' => 'wpga001', 'settings' => array( 'wp' => array( 'ids' => $ids ) ) ) );
		};
		$this->assertRefused( 'bad_media', $this->change( $id, $set( array( $one, 99999999 ) ) ), $id, $state );
		list( $lines ) = $this->preview( $id, $set( array( $one, $two ) ) );
		$this->assertLine( '#' . $two . ' ' . wp_get_attachment_url( $two ), $lines );
		$this->assertOk( $this->change( $id, $set( array( $one, $two ) ) ) );
	}

	public function test_an_id_next_to_a_link_is_shown_as_it_is(): void {
		$file = $this->upload( 'file.jpg' );
		$id   = $this->classic();
		list( $lines ) = $this->preview( $id, array( array( 'op' => 'update', 'id' => 'butt001', 'settings' => array( 'link' => array( 'url' => 'https://example.com/new', 'id' => $file ) ) ) ) );
		$this->assertLine( '"url":"https://example.com/new"', $lines );
		$this->assertLine( '"id":' . $file, $lines );
	}

	public function test_page_settings_and_the_site_style_take_no_files(): void {
		$this->grant_network_power();
		$file  = $this->upload( 'file.jpg' );
		$image = array( 'id' => $file, 'url' => wp_get_attachment_url( $file ) );
		$id    = $this->classic();
		$state = $this->state( $id );
		$kit   = get_post_meta( $this->kit, '_elementor_page_settings', true );
		foreach ( array( 'background_image', 'post_featured_image' ) as $key ) {
			$this->assertWPError( $this->run_ability( 'update-elementor-page-settings', array( 'post_id' => $id, 'hide_title' => true, $key => $image ) ) );
		}
		foreach ( array( 'site_logo', 'site_favicon', 'body_background_image' ) as $key ) {
			$this->assertWPError( $this->update_style( array( 'colors' => array( array( 'id' => 'primary', 'color' => '#112233' ) ), $key => $image ) ) );
		}
		$this->assertSame( $state, $this->state( $id ) );
		$this->assertSame( $kit, get_post_meta( $this->kit, '_elementor_page_settings', true ) );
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

	public function test_activity_lists_only_what_a_site_style_change_did(): void {
		$this->grant_network_power();
		Context::set( new Context( 'elementor-kit-lines', 'app-password', $this->admin_id, 'cred' ) );
		// A site that never saved its own colours and fonts: Elementor fills in every field the first time.
		$settings = (array) get_post_meta( $this->kit, '_elementor_page_settings', true );
		update_post_meta( $this->kit, '_elementor_page_settings', array_diff_key( $settings, array_flip( array( 'system_typography', 'custom_typography', 'system_colors', 'custom_colors' ) ) ) );
		Plugin::$instance->documents->get( $this->kit, false );

		$lines = function ( array $input ): array {
			$done = $this->assertOk( $this->update_style( $input ) );
			$row  = Journal::get_change( $done['change_id'] );
			$said = Elementor::history( json_decode( $row['before'], true ), json_decode( $row['after'], true ) );
			$this->assertSame( array( array(), array() ), array( $said['before'], $said['after'] ) );
			return $said['lines'];
		};
		$this->assertSame( array( 'Colour "Primary": #6EC1E4 to #112233' ), $lines( array( 'colors' => array( array( 'id' => 'primary', 'color' => '#112233' ) ) ) ) );
		$this->assertSame( array( 'Font "Text": font size not set to font size 18px' ), $lines( array( 'fonts' => array( array( 'id' => 'text', 'font_size' => array( 'size' => 18, 'unit' => 'px' ) ) ) ) ) );
		$this->assertSame( array( 'New font "Quote": title Quote, font family Georgia' ), $lines( array( 'fonts' => array( array( 'title' => 'Quote', 'font_family' => 'Georgia' ) ) ) ) );
		$this->assertArrayHasKey( 'typography_letter_spacing', get_post_meta( $this->kit, '_elementor_page_settings', true )['system_typography'][3], 'Elementor did fill in the font nobody touched' );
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
