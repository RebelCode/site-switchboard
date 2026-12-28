<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Connect\Clients;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

class Test_Own_Abilities_Only extends TestCase {

	/** @var array<int,string> */
	private array $registered = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		Gate::reset();
	}

	public function tear_down(): void {
		remove_all_filters( 'site_switchboard_server_tools' );
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->registered = array();
		Gate::reset();
		parent::tear_down();
	}

	private function register_public_ability( string $name, bool $readonly ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'own-only' ) ) {
				wp_register_ability_category( 'own-only', array( 'label' => 'Own only', 'description' => 'Test' ) );
			}
			wp_register_ability(
				$name,
				array(
					'label'               => 'Tool ' . $name,
					'description'         => 'Another plugin\'s public ability',
					'category'            => 'own-only',
					'input_schema'        => array( 'type' => 'object' ),
					'execute_callback'    => static fn() => array( 'ok' => true ),
					'permission_callback' => '__return_true',
					'meta'                => array(
						'annotations' => array( 'readonly' => $readonly, 'destructive' => ! $readonly ),
						'mcp'         => array( 'public' => true, 'type' => 'tool' ),
					),
				)
			);
			$this->registered[] = $name;
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	public function test_another_plugins_public_ability_is_never_offered_even_with_the_old_setting_stored(): void {
		update_option( Settings::OPTION, array( 'bridge_public_abilities' => true ) );
		$this->register_public_ability( 'other-plugin/read-things', true );
		$this->register_public_ability( 'other-plugin/wipe-things', false );

		foreach ( array( Server::candidate_tools(), Server::tools() ) as $names ) {
			$this->assertNotContains( 'other-plugin/read-things', $names );
			$this->assertNotContains( 'other-plugin/wipe-things', $names );
			$this->assertContains( 'site-switchboard/get-site-info', $names );
			foreach ( $names as $name ) {
				$this->assertSame( 0, strpos( $name, 'site-switchboard/' ), $name );
			}
		}
		$this->assertArrayNotHasKey( 'bridge_public_abilities', Settings::all() );
	}

	public function test_the_server_tools_filter_cannot_add_another_plugins_ability(): void {
		$this->register_public_ability( 'other-plugin/read-things', true );
		add_filter(
			'site_switchboard_server_tools',
			static function ( $names ) {
				$names[] = 'other-plugin/read-things';
				$names[] = 'core/get-site-info';
				$names[] = 'site-switchboard/not-registered';
				return $names;
			}
		);

		$names = Server::candidate_tools();
		$this->assertNotContains( 'other-plugin/read-things', $names );
		$this->assertNotContains( 'core/get-site-info', $names );
		$this->assertNotContains( 'site-switchboard/not-registered', $names );
		$this->assertContains( 'site-switchboard/get-site-info', $names );
	}

	public function test_an_ability_another_plugin_registers_under_this_prefix_is_not_offered(): void {
		$this->register_public_ability( 'site-switchboard/squatter', false );

		$this->assertTrue( wp_has_ability( 'site-switchboard/squatter' ) );
		$this->assertNotContains( 'site-switchboard/squatter', Server::candidate_tools() );
		$this->assertNotContains( 'site-switchboard/squatter', Server::tools() );
		$this->assertContains( 'site-switchboard/get-site-info', Server::candidate_tools() );
	}

	public function test_the_server_tools_filter_can_still_narrow_the_list(): void {
		add_filter(
			'site_switchboard_server_tools',
			static function ( $names ) {
				return array_values( array_diff( $names, array( 'site-switchboard/get-site-info' ) ) );
			}
		);
		$this->assertNotContains( 'site-switchboard/get-site-info', Server::candidate_tools() );
		$this->assertNotEmpty( Server::candidate_tools() );
	}

	public function test_there_is_no_public_way_to_register_a_pack(): void {
		$this->assertFalse( function_exists( 'site_switchboard_register_pack' ) );
		$this->assertFalse( has_action( 'site_switchboard_packs_init' ) );
		$result = \RebelCode\SiteSwitchboard\Packs\Packs::register( 'outside', array( 'label' => 'Outside' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_pack_closed', $result->get_error_code() );
		$this->assertNull( \RebelCode\SiteSwitchboard\Packs\Packs::get( 'outside' ) );
	}

	public function test_hosted_connectors_get_no_application_password_snippet(): void {
		$clients = array_column( Clients::all( 'https://example.com/wp-json/site-switchboard/mcp' ), null, 'id' );
		foreach ( array( 'claude-ai', 'claude-desktop', 'chatgpt' ) as $id ) {
			$this->assertSame( '', $clients[ $id ]['basic'], $id );
			$this->assertStringNotContainsString( 'Application Password', implode( ' ', array_merge( $clients[ $id ]['steps'], $clients[ $id ]['notes'] ) ), $id );
		}
		foreach ( array( 'claude-code', 'cursor', 'vscode', 'codex', 'opencode', 'openclaw', 'antigravity' ) as $id ) {
			$this->assertNotSame( '', $clients[ $id ]['basic'], $id );
		}

		ob_start();
		\RebelCode\SiteSwitchboard\Admin\Connect\Page::render();
		$html = (string) ob_get_clean();
		$this->assertNotSame( '', $html );
		$this->assertSame( 7, substr_count( $html, '<h4>Application Password</h4>' ), 'only the local clients show it' );
	}
}
