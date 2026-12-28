<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Activity_Views extends SiteBuildingTestCase {

	private const EVIL = '<img src=x onerror=alert(1)>';

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private function view( string $type, string $id, $before, $after, string $ability = 'x' ): string {
		return wp_kses(
			Diff::render(
				array(
					'object_type' => $type,
					'object_id'   => $id,
					'ability'     => 'site-switchboard/' . $ability,
					'before'      => wp_json_encode( $before ),
					'after'       => wp_json_encode( $after ),
				)
			),
			Diff::allowed_html()
		);
	}

	private function template( array $fields = array() ): array {
		return array_merge(
			array(
				'post_id'     => 7,
				'title'       => 'Single',
				'content'     => "<!-- wp:paragraph -->\n<p>Old</p>\n<!-- /wp:paragraph -->",
				'description' => 'For posts',
				'status'      => 'publish',
			),
			$fields
		);
	}

	private function styles( array $data ): array {
		return array(
			'post_id' => 9,
			'content' => (string) wp_json_encode( $data + array( 'version' => 3, 'isGlobalStylesUserThemeJSON' => true ) ),
		);
	}

	/**
	 * @return array<int,string>
	 */
	private function labels( string $html ): array {
		preg_match_all( '#site-switchboard-field-label">(.*?)</div>#', $html, $found );
		return array_map( 'html_entity_decode', $found[1] );
	}

	private function text( string $html ): string {
		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES );
	}

	public function test_a_template_change_shows_only_the_changed_fields_in_full(): void {
		$long = implode( "\n", array_map( static fn( $i ) => "<p>New line $i</p>", range( 1, 200 ) ) );
		$html = $this->view( 'template', 'wp_template|x//single', $this->template(), $this->template( array( 'content' => $long, 'title' => 'One post' ) ) );
		$this->assertSame( array( 'Title', 'Content' ), $this->labels( $html ) );
		$this->assertStringContainsString( '<del>Single</del>', $html );
		$this->assertStringContainsString( '<p>New line 200</p>', $this->text( $html ) );
		$this->assertStringContainsString( 'diff-deletedline', $html );
		$this->assertStringNotContainsString( '…', $html );
		$this->assertStringNotContainsString( 'post_id', $html );
	}

	public function test_created_and_removed_templates(): void {
		$made = $this->view( 'template', 'wp_template|x//page-new', null, $this->template( array( 'description' => '' ) ), 'create-template' );
		$this->assertStringContainsString( 'Created', $made );
		$this->assertSame( array( 'Title', 'Status', 'Content' ), $this->labels( $made ) );
		$this->assertStringContainsString( 'Not set before.', $made );
		$this->assertStringNotContainsString( 'diff-deletedline', $made );

		$gone = $this->view( 'template', 'wp_template|x//page-new', $this->template(), null );
		$this->assertStringContainsString( 'Removed', $gone );
		$this->assertStringContainsString( 'Not set after.', $gone );
		$this->assertStringContainsString( '<p>Old</p>', $this->text( $gone ) );
	}

	public function test_a_first_change_to_a_theme_file_is_compared_with_the_file(): void {
		$id      = $this->theme . '//single';
		$content = $this->assertOk( $this->run_ability( 'get-templates', array( 'id' => $id ) ) )['content'];
		$done    = $this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'content' => $content . "\n\n<!-- wp:paragraph -->\n<p>Footer note</p>\n<!-- /wp:paragraph -->" ) ) );
		$change  = Journal::get_change( (int) $done['change_id'] );
		$this->assertSame( 'null', $change['before'] );
		$html = Diff::render( $change );
		$this->assertStringContainsString( 'A customised copy of the theme file was saved.', $html );
		$this->assertSame( array( 'Content' ), $this->labels( $html ) );
		$this->assertSame( 4, substr_count( $html, "class='diff-addedline'" ), 'only the added lines' );
		$this->assertStringNotContainsString( 'diff-deletedline', $html );
	}

	public function test_global_styles_name_each_changed_path(): void {
		$css  = implode( "\n", array_map( static fn( $i ) => ".a$i { color: red }", range( 1, 100 ) ) );
		$old  = array( 'styles' => array( 'css' => $css, 'color' => array( 'text' => '#000000', 'background' => '#ffffff' ), 'color.text' => '#333333' ) );
		$new  = array( 'styles' => array( 'css' => str_replace( '.a50 {', '.b50 {', $css ), 'color' => array( 'text' => '#111111', 'background' => '#ffffff' ), 'color.text' => '#444444' ) );
		$html = $this->view( 'global_styles', $this->theme, $this->styles( $old ), $this->styles( $new ) );
		$this->assertSame( array( 'Additional CSS', 'styles.color.text', 'styles["color.text"]' ), $this->labels( $html ) );
		$this->assertStringContainsString( '<del>#000000</del>', $html );
		$this->assertStringContainsString( '<ins>#444444</ins>', $html );
		$this->assertStringContainsString( 'From line 48', $html );
		$this->assertStringNotContainsString( 'isGlobalStylesUserThemeJSON', $html );
		$this->assertStringNotContainsString( '#ffffff', $html );

		$this->assertStringContainsString( 'Created', $this->view( 'global_styles', $this->theme, null, $this->styles( $new ) ) );
		$gone = $this->view( 'global_styles', $this->theme, $this->styles( $old ), null );
		$this->assertStringContainsString( 'Removed', $gone );
		$this->assertStringContainsString( 'Not set after.', $gone );
		$this->assertStringContainsString( '.a100 { color: red }', $gone );
	}

	public function test_personal_data_in_styles_is_masked_and_a_hidden_change_is_counted(): void {
		$packs  = new \ReflectionProperty( Packs::class, 'pii_keys' );
		$packs->setAccessible( true );
		$before = $packs->getValue();
		$packs->setValue( null, array( 'ssn' => true ) );
		$html = $this->view(
			'global_styles',
			$this->theme,
			$this->styles( array( 'settings' => array( 'custom' => array( 'ssn' => 'one', 'gap' => '1px' ) ) ) ),
			$this->styles( array( 'settings' => array( 'custom' => array( 'ssn' => 'two', 'gap' => '2px' ) ) ) )
		);
		$packs->setValue( null, $before );
		$this->assertSame( array( 'settings.custom.gap' ), $this->labels( $html ) );
		$this->assertStringContainsString( '1 more changed value is hidden here.', $html );
		$this->assertStringNotContainsString( 'two', $html );
	}

	public function test_a_menu_location_shows_menu_names(): void {
		register_nav_menus( array( 'primary' => 'Main navigation' ) );
		$menu = wp_create_nav_menu( 'Spring menu' );
		$id   = get_stylesheet() . '|primary';
		$html = $this->view( 'menu_location', $id, array( 'set' => false, 'menu_id' => 0 ), array( 'set' => true, 'menu_id' => $menu ) );
		$this->assertSame( array( 'Menu' ), $this->labels( $html ) );
		$this->assertStringContainsString( '<del>(no menu)</del>', $html );
		$this->assertStringContainsString( '<ins>Spring menu</ins>', $html );
		$this->assertStringContainsString( '(menu 999999, which no longer exists)', $this->view( 'menu_location', $id, array( 'set' => true, 'menu_id' => 999999 ), array( 'set' => true, 'menu_id' => $menu ) ) );
		$this->assertStringContainsString( '<del>Spring menu</del>', $this->view( 'menu_location', $id, array( 'set' => true, 'menu_id' => $menu ), null ) );
	}

	public function test_term_seo_shows_named_fields(): void {
		$old  = array( 'entry' => array( 'wpseo_title' => 'Old title', 'wpseo_desc' => 'Same', 'wpseo_noindex' => 'default' ) );
		$new  = array( 'entry' => array( 'wpseo_title' => 'New title', 'wpseo_desc' => 'Same', 'wpseo_focuskw' => 'garden', 'wpseo_noindex' => 'index' ) );
		$html = $this->view( 'term_seo', 'category:1', $old, $new );
		$this->assertSame( array( 'SEO title', 'Focus keyword', 'wpseo_noindex' ), $this->labels( $html ) );
		$this->assertStringContainsString( '<del>Old title</del>', $html );
		$this->assertStringContainsString( 'Not set before.', $html );
		$long = str_repeat( 'gardens and more ', 60 ) . 'LAST';
		$html = $this->view( 'term_seo', 'category:1', array( 'entry' => null ), array( 'entry' => array( 'wpseo_desc' => $long ) ) );
		$this->assertSame( array( 'Meta description' ), $this->labels( $html ) );
		$this->assertStringContainsString( 'LAST', $html );
		$this->assertStringContainsString( '<del>Old title</del>', $this->view( 'term_seo', 'category:1', $old, array( 'entry' => null ) ) );
	}

	public function test_empty_and_missing_sides_and_line_endings(): void {
		$this->assertStringContainsString( 'Empty after.', $this->view( 'template', 'wp_template|x//single', $this->template(), $this->template( array( 'description' => '' ) ) ) );
		$this->assertStringContainsString( 'Empty before.', $this->view( 'template', 'wp_template|x//single', $this->template( array( 'description' => '' ) ), $this->template() ) );
		$html = $this->view( 'template', 'wp_template|x//single', $this->template( array( 'content' => "a\r\nb" ) ), $this->template( array( 'content' => "a\nb" ) ) );
		$this->assertStringContainsString( 'Only the line endings differ.', $html );
		$html = $this->view( 'template', 'wp_template|x//single', $this->template( array( 'content' => "a\r\nb\r\nc" ) ), $this->template( array( 'content' => "a\nX\nc" ) ) );
		$this->assertSame( 1, substr_count( $html, "diff-addedline" ), 'unchanged lines are not listed' );
		$this->assertStringContainsString( 'No visible difference.', $this->view( 'template', 'wp_template|x//single', $this->template(), $this->template() ) );
	}

	public function test_markup_in_any_value_or_key_is_escaped(): void {
		$menu = wp_create_nav_menu( 'x' );
		wp_update_term( $menu, 'nav_menu', array( 'name' => 'A & B' ) );
		$long = self::EVIL . "\nsecond line";
		$html = $this->view( 'template', 'wp_template|x//single', $this->template(), $this->template( array( 'title' => self::EVIL, 'content' => $long ) ) )
			. $this->view( 'global_styles', $this->theme, null, $this->styles( array( 'settings' => array( 'custom' => array( self::EVIL => self::EVIL, 'b' => $long ) ) ) ) )
			. $this->view( 'term_seo', 'category:1', array( 'entry' => null ), array( 'entry' => array( self::EVIL => self::EVIL, 'wpseo_desc' => $long ) ) )
			. $this->view( 'menu_location', 'x|primary', null, array( 'set' => true, 'menu_id' => $menu ) );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertSame( 8, substr_count( $html, '&lt;img src=x' ) );
		$this->assertStringContainsString( '<ins>A &amp; B</ins>', $html );
	}

	public function test_the_activity_screen_names_what_was_changed(): void {
		register_nav_menus( array( 'primary' => 'Main navigation' ) );
		$term = self::factory()->category->create( array( 'name' => 'Gardening' ) );
		foreach ( array(
			array( 'template', 'wp_template_part|x//header' ),
			array( 'global_styles', 'x' ),
			array( 'menu_location', get_stylesheet() . '|primary' ),
			array( 'term_seo', 'category:' . $term ),
		) as list( $type, $id ) ) {
			Journal::record( 'site-switchboard/x', $type, $id, null, array() );
		}
		ob_start();
		ActivityScreen::render();
		$page = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
		$this->assertStringContainsString( 'on template part "x//header"', $page );
		$this->assertStringContainsString( 'on the styles of the theme "x"', $page );
		$this->assertStringContainsString( 'on menu location "Main navigation"', $page );
		$this->assertStringContainsString( 'on the SEO fields of "Gardening"', $page );
	}
}
