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

	public function test_another_plugins_public_ability_is_offered_only_when_bridging_is_on(): void {
		$this->register_public_ability( 'other-plugin/read-things', true );
		$this->register_public_ability( 'other-plugin/wipe-things', false );

		update_option( Settings::OPTION, array( 'bridge_public_abilities' => false ) );
		foreach ( array( Server::candidate_tools(), Server::tools() ) as $names ) {
			$this->assertNotContains( 'other-plugin/read-things', $names );
			$this->assertNotContains( 'other-plugin/wipe-things', $names );
			$this->assertContains( 'site-switchboard/get-site-info', $names );
		}

		update_option( Settings::OPTION, array( 'bridge_public_abilities' => true ) );
		$this->assertContains( 'other-plugin/read-things', Server::candidate_tools() );
		$this->assertContains( 'other-plugin/wipe-things', Server::candidate_tools() );
		$this->assertContains( 'site-switchboard/get-site-info', Server::candidate_tools() );
	}

	public function test_an_ability_another_plugin_registers_under_this_prefix_is_not_offered(): void {
		update_option( Settings::OPTION, array( 'bridge_public_abilities' => true ) );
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

	public function test_only_claude_ai_and_chatgpt_get_no_application_password_snippet(): void {
		$clients = array_column( Clients::all( 'https://example.com/wp-json/site-switchboard/mcp' ), null, 'id' );
		foreach ( array( 'claude-ai', 'chatgpt' ) as $id ) {
			$this->assertSame( '', $clients[ $id ]['basic'], $id );
			$this->assertStringNotContainsString( 'Application Password', implode( ' ', array_merge( $clients[ $id ]['steps'], $clients[ $id ]['notes'] ) ), $id );
		}
		foreach ( array( 'claude-desktop', 'claude-code', 'cursor', 'vscode' ) as $id ) {
			$this->assertNotSame( '', $clients[ $id ]['basic'], $id );
		}

		ob_start();
		\RebelCode\SiteSwitchboard\Admin\Connect\Page::render();
		$html = (string) ob_get_clean();
		$this->assertNotSame( '', $html );
		$this->assertSame( 4, substr_count( $html, '<h4>Application Password</h4>' ), 'only Claude Desktop and the three local clients show it' );
	}
}
