<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Global_Styles extends SiteBuildingTestCase {

	private function read(): array {
		return $this->assertOk( $this->run_ability( 'get-global-styles' ) );
	}

	private function saved(): array {
		return get_posts( array( 'post_type' => 'wp_global_styles', 'post_status' => 'any', 'numberposts' => -1 ) );
	}

	private function stored(): array {
		return json_decode( $this->saved()[0]->post_content, true );
	}

	public function test_reading_returns_the_saved_layer_and_the_merged_result_without_creating_anything(): void {
		$read = $this->read();
		$this->assertSame( array(), $read['user'] );
		$this->assertArrayHasKey( 'styles', $read['merged'] );
		$this->assertCount( 0, $this->saved() );
		$part = $this->assertOk( $this->run_ability( 'get-global-styles', array( 'path' => array( 'styles', 'typography' ) ) ) );
		$this->assertArrayHasKey( 'fontSize', $part['merged'] );
	}

	public function test_an_update_merges_after_approval_and_undo_restores_the_exact_state(): void {
		$input  = array(
			'styles'   => array( 'color' => array( 'background' => '#111111', 'text' => '#eeeeee' ) ),
			'settings' => array( 'color' => array( 'palette' => array( 'custom' => array( array( 'slug' => 'brand', 'name' => 'Brand', 'color' => '#ff0000' ) ) ) ) ),
			'expected' => $this->read()['version'],
		);
		$asked  = $this->preview_of( $this->run_ability( 'update-global-styles', $input ) );
		$this->assertStringContainsString( 'Every page of the site', $asked );
		$this->assertStringContainsString( 'styles.color.background: not set becomes #111111', $asked );
		$this->assertCount( 0, $this->saved() );

		$first = $this->assertOk( $this->approved( 'update-global-styles', $input ) );
		$this->assertJournaled( $first, 'global_styles', 'update-global-styles' );
		$this->assertSame( '#111111', $this->read()['merged']['styles']['color']['background'] );
		$content = $this->saved()[0]->post_content;

		$second = $this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => null ), 'typography' => array( 'lineHeight' => '2' ) ) ) ) );
		$this->assertSame( array( 'background' => '#111111' ), $this->stored()['styles']['color'] );
		$this->assertCount( 1, $this->stored()['settings']['color']['palette']['custom'] );

		$this->undo( $second );
		$this->assertSame( $content, $this->saved()[0]->post_content );
		$this->undo( $first );
		$this->assertCount( 0, $this->saved() );
	}

	public function test_undo_refuses_after_a_person_changed_the_styles(): void {
		$result = $this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#000000' ) ) ) ) );
		wp_update_post( array( 'ID' => $this->saved()[0]->ID, 'post_content' => wp_slash( '{"version":3,"isGlobalStylesUserThemeJSON":true}' ) ) );
		$this->assertFalse( Journal::undo_change( (int) $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
	}

	public function test_stale_version_nothing_to_change_and_permission(): void {
		$version = $this->read()['version'];
		$this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#000000' ) ) ) ) );
		$this->assertCode( 'site_switchboard_conflict', $this->run_ability( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#222222' ) ), 'expected' => $version ) ) );
		$this->assertCode( 'site_switchboard_nothing_to_change', $this->run_ability( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#000000' ) ) ) ) );
		$this->assertCode( 'site_switchboard_nothing_to_change', $this->run_ability( 'update-global-styles', array() ) );
		$this->assertDeniedFor( 'editor', 'get-global-styles' );
		$this->assertDeniedFor( 'editor', 'update-global-styles', array( 'css' => 'body{color:red}' ) );
	}

	public function test_css_needs_edit_css_and_unsafe_values_need_raw_html(): void {
		$this->limit_to_role();
		$this->assertFalse( current_user_can( 'edit_css' ) );
		foreach ( array(
			array( 'css' => 'body{color:red}' ),
			array( 'styles' => array( 'css' => 'body{color:red}' ) ),
			array( 'styles' => array( 'blocks' => array( 'core/paragraph' => array( 'css' => 'color:red' ) ) ) ),
		) as $input ) {
			$this->assertCode( 'site_switchboard_css_forbidden', $this->run_ability( 'update-global-styles', $input ) );
		}
		foreach ( array(
			array( 'styles' => array( 'color' => array( 'text' => 'red;}</style><script>alert(1)</script>' ) ) ),
			array( 'settings' => array( 'color' => array( 'palette' => array( 'custom' => array( array( 'slug' => 'a', 'name' => '<script>x</script>', 'color' => '#000' ) ) ) ) ) ),
			array( 'settings' => array( 'custom' => array( 'x' => '</style><script>' ) ) ),
		) as $input ) {
			$this->assertCode( 'site_switchboard_unsafe_styles', $this->run_ability( 'update-global-styles', $input ) );
		}
		$this->assertCount( 0, $this->saved() );
		$this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#123456' ) ) ) ) );
		$this->assertSame( '#123456', $this->stored()['styles']['color']['text'] );
	}

	public function test_the_card_holds_every_change_in_full(): void {
		$css    = implode( "\n", array_map( static fn( $i ) => ".promo-$i { margin: {$i}px; color: #111111 }", range( 1, 60 ) ) );
		$custom = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$custom[ "value$i" ] = str_repeat( "part $i, ", 20 );
		}
		$refused = $this->run_ability( 'update-global-styles', array( 'css' => $css, 'settings' => array( 'custom' => $custom ) ) );
		$this->assertStringContainsString( 'characters in all', $this->preview_of( $refused ) );
		$card = $this->stored_preview( $refused );
		$this->assertCount( 41, $card['lists'][0]['items'] );
		$this->assertStringContainsString( sprintf( '(cut here, %d characters in all)', mb_strlen( $css ) ), implode( "\n", $card['lists'][0]['items'] ) );
		$this->assertStringContainsString( "=== styles.css\n--- before (none)\n+++ after\n  " . str_replace( "\n", "\n  ", $css ) . "\n", $card['code'] );
		foreach ( $custom as $key => $value ) {
			$this->assertStringContainsString( "=== settings.custom.$key\n--- before (none)\n+++ after\n  $value\n", $card['code'] );
		}

		$this->assertOk( $this->approved( 'update-global-styles', array( 'css' => 'a { color: red }' ) ) );
		$card = $this->stored_preview( $this->run_ability( 'update-global-styles', array( 'css' => "+++ after\n=== fake" ) ) );
		$this->assertSame( "=== styles.css\n--- before\n  a { color: red }\n+++ after\n  +++ after\n  === fake\n", $card['code'] );
	}

	public function test_the_list_of_changes_shows_contact_details_to_people_only(): void {
		$styles = static function ( string $email ): array {
			return array( 'settings' => array( 'custom' => array( 'support' => $email ) ) );
		};
		$this->assertOk( $this->approved( 'update-global-styles', $styles( 'info@mysite.com' ) ) );
		$asked = $this->run_ability( 'update-global-styles', $styles( 'ivan@mallory.com' ) );
		$this->preview_of( $asked );
		$this->assertOnlyTheCardShows( array( 'info@mysite.com', 'ivan@mallory.com' ), $asked );
		$this->assertStringContainsString( 'info@mysite.com becomes ivan@mallory.com', $this->stored_preview( $asked )['lists'][0]['items'][0] );
	}

	public function hostile_custom_settings(): array {
		$script = '</style><script>alert(1)</script>';
		return array(
			'a custom value called css'     => array( array( 'css' => $script ) ),
			'a custom key ending in css'    => array( array( 'xcss' => $script ) ),
			'a hostile key'                 => array( array( $script . 'css' => 'y' ) ),
			'a hostile key, nested'         => array( array( 'a' => array( $script => array( 'css' => 'y' ) ) ) ),
			'a custom value in a list'      => array( array( 'xcss' => array( $script ) ) ),
		);
	}

	/**
	 * @dataProvider hostile_custom_settings
	 */
	public function test_custom_settings_cannot_carry_markup_without_raw_html( array $custom ): void {
		$this->limit_to_role();
		$this->assertCode( 'site_switchboard_unsafe_styles', $this->run_ability( 'update-global-styles', array( 'settings' => array( 'custom' => $custom ) ) ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		$this->assertCount( 0, $this->saved() );
	}

	public function dotted_and_nested_keys(): array {
		$script = '</style><script>alert(1)</script>';
		return array(
			'safe dotted key, then hostile nested' => array( array( 'color.text' => '#000000', 'color' => array( 'text' => $script ) ) ),
			'hostile nested, then safe dotted key' => array( array( 'color' => array( 'text' => $script ), 'color.text' => '#000000' ) ),
			'safe nested, then hostile dotted key' => array( array( 'color' => array( 'text' => '#000000' ), 'color.text' => $script ) ),
			'hostile dotted key, then safe nested' => array( array( 'color.text' => $script, 'color' => array( 'text' => '#000000' ) ) ),
		);
	}

	/**
	 * @dataProvider dotted_and_nested_keys
	 */
	public function test_a_dotted_key_does_not_hide_a_nested_one_from_the_check( array $styles ): void {
		$this->limit_to_role();
		$this->assertCode( 'site_switchboard_unsafe_styles', $this->run_ability( 'update-global-styles', array( 'styles' => $styles ) ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_a_hostile_key_above_additional_css_is_refused(): void {
		$this->limit_to_role();
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
		}
		add_filter( 'map_meta_cap', array( $this, 'allow_edit_css' ), 100, 2 );
		$result = $this->run_ability( 'update-global-styles', array( 'styles' => array( '</style><script>alert(1)</script>' => array( 'css' => 'a{}' ) ) ) );
		remove_filter( 'map_meta_cap', array( $this, 'allow_edit_css' ), 100 );
		$this->assertCode( 'site_switchboard_unsafe_styles', $result );
	}

	public function allow_edit_css( array $caps, string $cap ): array {
		return 'edit_css' === $cap ? array( 'edit_theme_options' ) : $caps;
	}

	/**
	 * @dataProvider dotted_and_nested_keys
	 */
	public function test_the_card_shows_both_the_dotted_and_the_nested_value( array $styles ): void {
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$this->markTestSkipped( 'No role here may save raw values.' );
		}
		$asked = $this->run_ability( 'update-global-styles', array( 'styles' => $styles ) );
		$this->preview_of( $asked );
		$code = $this->stored_preview( $asked )['code'];
		$this->assertStringContainsString( '=== styles["color.text"]', $code );
		$this->assertStringContainsString( '=== styles.color.text', $code );
		$this->assertStringContainsString( '<script>alert(1)</script>', $code );
		$this->assertStringContainsString( '  #000000', $code );
	}

	public function test_the_card_lists_a_dotted_key_and_a_nested_one_apart(): void {
		$asked = $this->run_ability( 'update-global-styles', array( 'settings' => array( 'custom' => array( 'a.b' => '1px', 'a' => array( 'b' => '2px' ), "x\n=== fake" => '3px' ) ) ) );
		$this->preview_of( $asked );
		$card = $this->stored_preview( $asked );
		$this->assertSame( '3', $card['facts'][2]['value'] );
		$this->assertStringContainsString( "=== settings.custom[\"a.b\"]\n--- before (none)\n+++ after\n  1px\n", $card['code'] );
		$this->assertStringContainsString( "=== settings.custom.a.b\n--- before (none)\n+++ after\n  2px\n", $card['code'] );
		$this->assertStringNotContainsString( "\n=== fake", $card['code'] );
	}

	public function test_an_owners_css_survives_a_change_and_undo_by_a_role_that_cannot_edit_css(): void {
		$first = $this->assertOk( $this->approved( 'update-global-styles', array( 'css' => 'body > p { color: red; }' ) ) );
		$this->assertOk( $first );
		$content = $this->saved()[0]->post_content;
		$this->limit_to_role();
		kses_init();
		$second = $this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#123456' ) ) ) ) );
		$this->assertSame( 'body > p { color: red; }', $this->stored()['styles']['css'] );
		$this->assertCode( 'site_switchboard_css_forbidden', $this->run_ability( 'update-global-styles', array( 'styles' => array( 'css' => null ) ) ) );
		$this->undo( $second );
		$this->assertSame( $content, $this->saved()[0]->post_content );
		kses_remove_filters();
	}

	public function test_closing_tags_are_refused_in_css(): void {
		if ( ! current_user_can( 'edit_css' ) ) {
			$this->markTestSkipped( 'No role here may edit CSS.' );
		}
		$this->assertCode( 'site_switchboard_bad_value', $this->run_ability( 'update-global-styles', array( 'css' => 'a{}</style><script>alert(1)</script>' ) ) );
	}

	public function test_undo_will_not_put_back_what_the_person_cannot_save(): void {
		$set = function ( array $input ) {
			return $this->assertOk( $this->approved( 'update-global-styles', $input ) );
		};
		$set( array( 'styles' => array( 'color' => array( 'text' => 'expression(alert(1))' ) ) ) );
		$stripped = $set( array( 'styles' => array( 'color' => array( 'text' => '#000000' ) ) ) );
		$this->limit_to_role();

		$this->assertFalse( Journal::undo_change( (int) $stripped['change_id'] ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
		$this->assertSame( '#000000', $this->stored()['styles']['color']['text'] );
	}

	public function test_undo_needs_edit_css_to_bring_css_back_and_not_to_take_it_out(): void {
		$set = function ( array $input ) {
			return $this->assertOk( $this->approved( 'update-global-styles', $input ) );
		};
		$set( array( 'styles' => array( 'color' => array( 'text' => '#000000' ) ) ) );
		$added   = $set( array( 'css' => 'body{color:red}' ) );
		$changed = $set( array( 'css' => 'body{color:blue}' ) );
		$deny    = static function ( $caps, $cap ) {
			return 'edit_css' === $cap ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$this->assertFalse( Journal::undo_change( (int) $changed['change_id'] ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
		$this->assertSame( 'body{color:blue}', $this->stored()['styles']['css'] );
		remove_filter( 'map_meta_cap', $deny );
		$this->undo( $changed );

		$this->limit_to_role();
		$this->undo( $added );
		$this->assertArrayNotHasKey( 'css', $this->stored()['styles'] );
	}

	public function test_undo_will_not_put_back_a_script_the_person_cannot_add(): void {
		$this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#000000' ) ) ) ) );
		$this->assertOk( $this->approved( 'update-global-styles', array( 'settings' => array( 'custom' => array( 'x' => '</style><script>alert(1)</script>' ) ) ) ) );
		$removed = $this->assertOk( $this->approved( 'update-global-styles', array( 'settings' => array( 'custom' => array( 'x' => 'plain' ) ) ) ) );
		$colour  = $this->assertOk( $this->approved( 'update-global-styles', array( 'styles' => array( 'color' => array( 'text' => '#111111' ) ) ) ) );
		$this->limit_to_role();

		$this->undo( $colour );
		$this->assertSame( '#000000', $this->stored()['styles']['color']['text'] );
		$this->assertFalse( Journal::undo_change( (int) $removed['change_id'] ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
		$this->assertSame( 'plain', $this->stored()['settings']['custom']['x'] );

		\RebelCode\SiteSwitchboard\Auth\RoleCeiling::deactivate();
		$this->undo( $removed );
		$this->assertStringContainsString( '<script>', $this->stored()['settings']['custom']['x'] );
	}
}
