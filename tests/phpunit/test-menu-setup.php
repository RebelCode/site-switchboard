<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\Context;

class Test_Menu_Setup extends SiteBuildingTestCase {

	protected string $theme = 'default';

	public function set_up(): void {
		parent::set_up();
		register_nav_menus( array( 'primary' => 'Primary', 'footer' => 'Footer' ) );
		remove_theme_mod( 'nav_menu_locations' );
	}

	public function tear_down(): void {
		unregister_nav_menu( 'primary' );
		unregister_nav_menu( 'footer' );
		parent::tear_down();
	}

	private function location( string $name ): array {
		$list = $this->assertOk( $this->run_ability( 'list-menus' ) );
		return array_column( $list['locations'], null, 'location' )[ $name ];
	}

	public function test_create_menu_is_journaled_and_undo_removes_only_that_menu(): void {
		$keep   = wp_create_nav_menu( 'Existing' );
		$result = $this->assertOk( $this->run_ability( 'create-menu', array( 'name' => 'Main' ) ) );
		$this->assertJournaled( $result, 'nav_menu', 'create-menu' );
		$this->assertNotFalse( wp_get_nav_menu_object( $result['id'] ) );
		$this->assertCode( 'site_switchboard_menu_exists', $this->run_ability( 'create-menu', array( 'name' => 'Main' ) ) );
		$this->undo( $result );
		$this->assertFalse( wp_get_nav_menu_object( $result['id'] ) );
		$this->assertNotFalse( wp_get_nav_menu_object( $keep ) );
	}

	public function test_undoing_a_menu_a_person_added_to_is_refused(): void {
		$result = $this->assertOk( $this->run_ability( 'create-menu', array( 'name' => 'Main' ) ) );
		wp_update_nav_menu_item( $result['id'], 0, array( 'menu-item-title' => 'Theirs', 'menu-item-url' => 'https://example.com/', 'menu-item-status' => 'publish' ) );
		$this->assertFalse( Journal::undo_change( (int) $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertNotFalse( wp_get_nav_menu_object( $result['id'] ) );
	}

	public function test_create_menu_waits_in_ask_all_mode(): void {
		Profiles::activate( array_merge( Profiles::legacy( 'administrator' ), array( 'approval_mode' => ApprovalMode::ASK_ALL_WRITES ) ) );
		Context::set( new Context( 'agent-session', 'app-password', $this->admin_id, 'cred-a' ) );
		$result = $this->assertOk( $this->approved( 'create-menu', array( 'name' => 'Main' ) ) );
		$this->assertNotFalse( wp_get_nav_menu_object( $result['id'] ) );
	}

	public function test_assigning_and_unassigning_wait_for_approval_and_undo(): void {
		$old  = wp_create_nav_menu( 'Old' );
		$new  = wp_create_nav_menu( 'New' );
		$foot = wp_create_nav_menu( 'Foot' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $old, 'footer' => $foot ) );
		$input = array( 'location' => 'primary', 'menu_id' => $new, 'expected' => $this->location( 'primary' )['version'] );
		$asked = $this->preview_of( $this->run_ability( 'set-menu-location', $input ) );
		$this->assertStringContainsString( 'Shows now: Old', $asked );
		$this->assertStringContainsString( 'Will show: New', $asked );
		$this->assertSame( $old, get_nav_menu_locations()['primary'] );

		$set = $this->assertOk( $this->approved( 'set-menu-location', $input ) );
		$this->assertJournaled( $set, 'menu_location', 'set-menu-location' );
		$this->assertEquals( array( 'primary' => $new, 'footer' => $foot ), get_nav_menu_locations() );
		$this->assertCode( 'site_switchboard_conflict', $this->run_ability( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => $old, 'expected' => $input['expected'] ) ) );

		$clear = $this->assertOk( $this->approved( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => 0 ) ) );
		$this->assertArrayNotHasKey( 'primary', get_nav_menu_locations() );
		$this->undo( $clear );
		$this->undo( $set );
		$this->assertEquals( array( 'primary' => $old, 'footer' => $foot ), get_nav_menu_locations() );
	}

	public function test_undoing_an_assignment_a_person_changed_is_refused(): void {
		$menu   = wp_create_nav_menu( 'A' );
		$theirs = wp_create_nav_menu( 'B' );
		$set    = $this->assertOk( $this->approved( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => $menu ) ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $theirs ) );
		$this->assertFalse( Journal::undo_change( (int) $set['change_id'] ) );
		$this->assertSame( $theirs, get_nav_menu_locations()['primary'] );
	}

	public function test_bad_input_and_permission(): void {
		$menu = wp_create_nav_menu( 'A' );
		$this->assertCode( 'site_switchboard_unknown_location', $this->run_ability( 'set-menu-location', array( 'location' => 'nope', 'menu_id' => $menu ) ) );
		$this->assertCode( 'site_switchboard_not_found', $this->run_ability( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => 999999 ) ) );
		$this->assertCode( 'site_switchboard_nothing_to_change', $this->run_ability( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => 0 ) ) );
		$this->assertDeniedFor( 'editor', 'create-menu', array( 'name' => 'x' ) );
		$this->assertDeniedFor( 'editor', 'set-menu-location', array( 'location' => 'primary', 'menu_id' => $menu ) );
	}
}
