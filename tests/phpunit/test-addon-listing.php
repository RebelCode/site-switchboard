<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Server;

class Test_Addon_Listing extends AddonTestCase {

	private const TOOL = 'site-switchboard/shop-export';

	public function set_up(): void {
		parent::set_up();
		$this->grant_network_power();
		$this->register_tool( self::TOOL );
		Support::list_permission( self::TOOL, static fn( $input ) => current_user_can( 'manage_options' ) );
	}

	public function test_a_tool_the_role_ceiling_cannot_run_is_not_listed(): void {
		RoleCeiling::activate( $this->admin_id, 'administrator' );
		$this->assertContains( self::TOOL, Server::tools() );

		RoleCeiling::activate( $this->admin_id, 'editor' );
		$this->assertNotContains( self::TOOL, Server::tools() );
	}

	public function test_a_check_that_throws_leaves_the_tool_out(): void {
		Support::list_permission(
			self::TOOL,
			static function () {
				throw new \RuntimeException( 'broken' );
			}
		);
		RoleCeiling::activate( $this->admin_id, 'administrator' );
		$this->assertNotContains( self::TOOL, Server::tools() );
	}

	public function test_the_check_of_a_built_in_tool_cannot_be_replaced(): void {
		Support::list_permission( 'site-switchboard/update-post', '__return_false' );
		$this->assertTrue( Support::listable( 'site-switchboard/update-post' ) );
	}
}
