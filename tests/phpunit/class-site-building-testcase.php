<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;

abstract class SiteBuildingTestCase extends AbilitiesTestCase {

	protected string $theme = 'twentytwentyfive';

	public function set_up(): void {
		parent::set_up();
		switch_theme( $this->theme );
		wp_clean_theme_json_cache();
		$this->grant_network_power();
		$this->register_packs();
	}

	/**
	 * Abilities register once per process, under whatever theme was active then.
	 */
	protected function register_packs(): void {
		global $wp_current_filter;
		wp_get_ability( 'site-switchboard/list-menus' );
		$wp_current_filter[] = 'wp_abilities_api_init';
		Packs::register_abilities();
		array_pop( $wp_current_filter );
	}

	/**
	 * Runs a call that has to wait for approval: the first try is refused, then it is approved and repeated.
	 *
	 * @return mixed
	 */
	protected function approved( string $name, array $input ) {
		$before = $this->count_rows( 'changes' );
		$first  = $this->run_ability( $name, $input );
		$this->assertWPError( $first, $name . ' waits for approval' );
		$this->assertSame( 'site_switchboard_approval_required', $first->get_error_code(), $first->get_error_message() );
		$this->assertSame( $before, $this->count_rows( 'changes' ), 'nothing is written while it waits' );
		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		return $this->run_ability( $name, $input );
	}

	protected function preview_of( $error ): string {
		$this->assertWPError( $error );
		$this->assertSame( 'site_switchboard_approval_required', $error->get_error_code(), $error->get_error_message() );
		return $error->get_error_message();
	}

	protected function stored_preview( \WP_Error $refused ): array {
		global $wpdb;
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT preview FROM %i WHERE id = %d', \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ), (int) $refused->get_error_data()['approval_id'] ) );
		return (array) \RebelCode\SiteSwitchboard\Safety\Preview::decode( (string) $stored );
	}

	protected function assertCode( string $code, $result ): void {
		$this->assertWPError( $result, $code );
		$this->assertSame( $code, $result->get_error_code(), $result->get_error_message() );
	}

	protected function undo( array $result ): void {
		$this->assertTrue( Journal::undo_change( (int) $result['change_id'] ), Journal::last_error() );
	}

	/**
	 * A connection whose role ceiling leaves out raw HTML, as the default settings do.
	 */
	protected function limit_to_role( string $role = 'administrator' ): void {
		\RebelCode\SiteSwitchboard\Auth\RoleCeiling::activate( $this->admin_id, $role );
	}
}
