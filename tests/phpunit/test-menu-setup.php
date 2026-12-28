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

	private function link( int $menu, array $args = array() ): int {
		return (int) wp_update_nav_menu_item( $menu, 0, $args + array( 'menu-item-title' => 'Shop', 'menu-item-url' => 'https://example.com/shop', 'menu-item-status' => 'publish' ) );
	}

	public function changes_to_a_link(): array {
		return array(
			'url'    => array( '_menu_item_url', 'https://example.net/elsewhere' ),
			'title'  => array( 'post_title', 'Free money' ),
			'target' => array( '_menu_item_target', '_blank' ),
			'parent' => array( '_menu_item_menu_item_parent', 'sibling' ),
			'order'  => array( 'menu_order', 9 ),
			'object' => array( '_menu_item_object', 'page' ),
			'target object' => array( '_menu_item_object_id', 999 ),
			'type'   => array( '_menu_item_type', 'post_type' ),
		);
	}

	/**
	 * @dataProvider changes_to_a_link
	 *
	 * @param mixed $value
	 */
	public function test_an_approval_expires_when_a_link_in_the_menu_changes( string $field, $value ): void {
		$menu    = wp_create_nav_menu( 'New' );
		$item    = $this->link( $menu );
		$sibling = $this->link( $menu );
		$input   = array( 'location' => 'primary', 'menu_id' => $menu );
		$first   = $this->run_ability( 'set-menu-location', $input );
		$this->preview_of( $first );
		$this->assertTrue( \RebelCode\SiteSwitchboard\Safety\Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );

		if ( 0 === strpos( $field, '_' ) ) {
			update_post_meta( $item, $field, 'sibling' === $value ? (string) $sibling : $value );
		} else {
			wp_update_post( array( 'ID' => $item, $field => $value ) );
		}

		$this->preview_of( $this->run_ability( 'set-menu-location', $input ) );
		$this->assertArrayNotHasKey( 'primary', get_nav_menu_locations() );
	}

	public function test_an_approval_survives_when_the_menu_is_left_alone(): void {
		$menu = wp_create_nav_menu( 'New' );
		$this->link( $menu );
		$this->assertOk( $this->approved( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => $menu ) ) );
	}

	public function test_the_card_lists_every_link_and_where_it_goes(): void {
		$menu = wp_create_nav_menu( 'Long' );
		for ( $i = 1; $i <= 45; $i++ ) {
			$this->link( $menu, array( 'menu-item-title' => "Link $i", 'menu-item-url' => "https://example.com/$i", 'menu-item-position' => $i ) );
		}
		$asked = $this->run_ability( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => $menu ) );
		$this->preview_of( $asked );
		$items = $this->stored_preview( $asked )['lists'][0]['items'];
		$this->assertSame( 'Link 1 (https://example.com/1)', $items[0] );
		$this->assertCount( 45, $items );
		$this->assertSame( 'Link 45 (https://example.com/45)', $items[44] );
	}

	public function test_the_card_shows_the_address_a_link_writes_to(): void {
		$menu = wp_create_nav_menu( 'New' );
		$this->link( $menu, array( 'menu-item-title' => 'Contact', 'menu-item-url' => 'mailto:ivan@mallory.com' ) );
		$asked = $this->run_ability( 'set-menu-location', array( 'location' => 'primary', 'menu_id' => $menu ) );
		$this->preview_of( $asked );
		$this->assertOnlyTheCardShows( array( 'mailto:ivan@mallory.com' ), $asked );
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

	public function test_a_menu_no_location_uses_waits_unless_create_menu_just_made_it(): void {
		$this->require_approval();
		$add = array( 'title' => 'Shop', 'url' => 'https://example.com/shop' );
		$this->preview_of( $this->run_ability( 'add-menu-item', array( 'menu_id' => wp_create_nav_menu( 'In a block' ) ) + $add ) );

		$made = $this->assertOk( $this->run_ability( 'create-menu', array( 'name' => 'Fresh' ) ) );
		$item = $this->assertOk( $this->run_ability( 'add-menu-item', array( 'menu_id' => $made['id'] ) + $add ) )['id'];
		$this->assertOk( $this->run_ability( 'update-menu-item', array( 'menu_item_id' => $item, 'title' => 'Store' ) ) );

		update_term_meta( $made['id'], '_site_switchboard_created', time() - HOUR_IN_SECONDS - 1 );
		$this->preview_of( $this->run_ability( 'add-menu-item', array( 'menu_id' => $made['id'] ) + $add ) );
		$this->preview_of( $this->run_ability( 'update-menu-item', array( 'menu_item_id' => $item, 'title' => 'Sale' ) ) );
	}

	public function test_undoing_create_menu_removes_the_time_it_was_made(): void {
		global $wpdb;
		$made  = $this->assertOk( $this->run_ability( 'create-menu', array( 'name' => 'Fresh' ) ) );
		$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE meta_key = '_site_switchboard_created' AND term_id = %d", $made['id'] );
		$this->assertSame( '1', $wpdb->get_var( $count ) );
		$this->undo( $made );
		$this->assertSame( '0', $wpdb->get_var( $count ) );
	}
}
