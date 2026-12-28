<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

abstract class TestCase extends \WP_UnitTestCase {

	protected int $admin_id = 0;

	/**
	 * WordPress deletes all posts after each class, Elementor's site style
	 * among them, and without one its hook on the site title throws.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		if ( class_exists( '\\Elementor\\Core\\Kits\\Manager' ) ) {
			delete_option( \Elementor\Core\Kits\Manager::OPTION_ACTIVE );
			\Elementor\Core\Kits\Manager::create_default_kit();
		}
	}

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'changes', 'approvals', 'audit', 'profiles', 'grants', 'counters' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		delete_option( Settings::OPTION );
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		Context::set( new Context( 'test-session', 'app-password', $this->admin_id ) );
	}

	protected function grant_network_power(): void {
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
			wp_set_current_user( 0 );
			wp_set_current_user( $this->admin_id );
		}
	}

	/**
	 * For a test of the per-minute limit, which starts again with each clock
	 * minute, or of an expiry. tear_down() lets the clock run again.
	 */
	protected function hold_clock( ?int $now = null ): void {
		Clock::$now = $now ?? \time();
	}

	public function tear_down(): void {
		Clock::$now = null;
		Context::set( null );
		\RebelCode\SiteSwitchboard\Auth\AppPasswordAuth::reset();
		\RebelCode\SiteSwitchboard\Auth\RoleCeiling::deactivate();
		\RebelCode\SiteSwitchboard\Profiles\Profiles::deactivate();
		parent::tear_down();
	}

	/**
	 * Lets destructive calls through the way production does: a trusted
	 * profile with an unattended run an administrator started.
	 */
	protected function trust_all(): void {
		$id = \RebelCode\SiteSwitchboard\Profiles\Repository::create(
			array(
				'name'          => 'Test trusted',
				'preset'        => \RebelCode\SiteSwitchboard\Profiles\Presets::FULL,
				'approval_mode' => 'trusted-session',
				'user_id'       => $this->admin_id,
			)
		);
		$profile = \RebelCode\SiteSwitchboard\Profiles\Repository::get( $id );
		\RebelCode\SiteSwitchboard\Safety\Grants::start_run( $id, HOUR_IN_SECONDS, array(), $this->admin_id );
		\RebelCode\SiteSwitchboard\Profiles\Profiles::activate( $profile );
	}

	protected function require_approval(): void {
		\RebelCode\SiteSwitchboard\Safety\Grants::end_all_runs( $this->admin_id, 'test' );
		\RebelCode\SiteSwitchboard\Profiles\Profiles::deactivate();
	}

	/**
	 * The plugin whose adapter copy this run loads, as the bootstrap arranged.
	 */
	protected function expected_adapter(): string {
		if ( getenv( 'SITE_SWITCHBOARD_ELEMENTOR_FIRST' ) ) {
			return 'elementor';
		}
		return getenv( 'SITE_SWITCHBOARD_LEGACY_ADAPTER' ) && class_exists( 'WooCommerce' ) ? 'woocommerce' : 'site-switchboard';
	}

	/**
	 * The adapter initialises once per process behind a static flag, while the
	 * test framework removes hooks added during each test. A later test would
	 * see the flag set and no route hooks, so reset both and build a new REST
	 * server, the way a fresh request starts.
	 */
	protected function fresh_rest_server(): \WP_REST_Server {
		$class   = \WP\MCP\Core\McpAdapter::class;
		$adapter = $class::instance();
		$ref     = new \ReflectionClass( $class );
		foreach ( array( 'initialized' => false ) as $name => $value ) {
			$prop = $ref->getProperty( $name );
			$prop->setAccessible( true );
			$prop->setValue( null, $value );
		}
		$servers = $ref->getProperty( 'servers' );
		$servers->setAccessible( true );
		$servers->setValue( $adapter, array() );
		if ( false === has_action( 'rest_api_init', array( $adapter, 'init' ) ) ) {
			add_action( 'rest_api_init', array( $adapter, 'init' ), 15 );
		}
		// Each server's transport hooks its routes on rest_api_init; leftovers from an earlier server would register stale routes ahead of the new ones.
		$hooks = $GLOBALS['wp_filter']['rest_api_init'] ?? null;
		if ( $hooks instanceof \WP_Hook ) {
			foreach ( $hooks->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof \WP\MCP\Transport\HttpTransport ) {
						remove_action( 'rest_api_init', $function, $priority );
					}
				}
			}
		}
		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();
		// The first start in a process notes that the adapter is bundled, not installed as a plugin.
		unset( $this->caught_deprecated[ $class ] );
		return $server;
	}

	protected function with_default_abilities_registered( bool $registered ): void {
		global $wp_current_filter;
		$names = array( 'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info', 'mcp-adapter/execute-ability' );
		foreach ( $names as $name ) {
			if ( ! $registered && wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		if ( $registered && ! wp_has_ability( $names[0] ) ) {
			$wp_current_filter[] = 'wp_abilities_api_init';
			$wp_current_filter[] = 'wp_abilities_api_categories_init';
			try {
				$adapter = \WP\MCP\Core\McpAdapter::instance();
				if ( ! wp_has_ability_category( 'mcp-adapter' ) ) {
					$adapter->register_default_category();
				}
				$adapter->register_default_abilities();
			} finally {
				array_pop( $wp_current_filter );
				array_pop( $wp_current_filter );
			}
		}
	}

	/**
	 * @return array{status:int,data:array<string,mixed>,headers:array<string,string>}
	 */
	protected function mcp_rpc( \WP_REST_Server $server, string $method, array $params = array(), string $session = '' ): array {
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		if ( '' !== $session ) {
			$request->set_header( 'Mcp-Session-Id', $session );
		}
		$body = array(
			'jsonrpc' => '2.0',
			'id'      => wp_rand( 1, 99999 ),
			'method'  => $method,
		);
		if ( $params ) {
			$body['params'] = $params;
		}
		$request->set_body( wp_json_encode( $body ) );
		$response = apply_filters( 'rest_post_dispatch', $server->dispatch( $request ), $server, $request );
		return array(
			'status'  => $response->get_status(),
			'headers' => $response->get_headers(),
			'data'    => json_decode( (string) wp_json_encode( $response->get_data() ), true ),
		);
	}

	protected function mcp_session( \WP_REST_Server $server ): string {
		$init = $this->mcp_rpc( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		return (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
	}

	protected function count_rows( string $table, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Schema::table( $table ) . '` WHERE ' . $where );
	}

	/**
	 * Registers a pack the way the plugin's own registration does, without the bundled-only restriction, so the pack validation can be tested.
	 *
	 * @param array<string,mixed> $args
	 * @return true|\WP_Error
	 */
	protected function register_test_pack( string $id, array $args ) {
		$method = new \ReflectionMethod( \RebelCode\SiteSwitchboard\Packs\Packs::class, 'add' );
		$method->setAccessible( true );
		return $method->invoke( null, $id, $args );
	}

	/**
	 * The person approving reads contact details as they are; the agent and
	 * the email get them masked, and that email has no buttons.
	 *
	 * @param array<int,string> $details
	 */
	protected function assertOnlyTheCardShows( array $details, \WP_Error $asked ): void {
		$row  = \RebelCode\SiteSwitchboard\Safety\Guard::get_approval( (int) $asked->get_error_data()['approval_id'] );
		$card = (array) \RebelCode\SiteSwitchboard\Safety\Preview::decode( (string) $row['preview'] );
		unset( $card['masked'] );
		$card  = (string) wp_json_encode( $card, JSON_UNESCAPED_SLASHES );
		$agent = (string) wp_json_encode( array( $asked->get_error_messages(), $asked->get_error_data() ), JSON_UNESCAPED_SLASHES );
		$email = \RebelCode\SiteSwitchboard\Approvals\Mailer::email_preview( $row );
		foreach ( $details as $detail ) {
			$this->assertStringContainsString( $detail, $card );
			$this->assertStringNotContainsString( $detail, $agent );
			$this->assertStringNotContainsString( $detail, $email['text'] );
		}
		$this->assertStringContainsString( 'What it will do', $agent );
		$this->assertTrue( $email['hidden'] );
		$this->assertFalse( $email['complete'], 'no buttons' );
	}

	/**
	 * Treat every third-party ability registered right now as already allowed
	 * by the owner, so a test of what a tool does is not stopped by the Schema
	 * Gate hold that write abilities start with.
	 */
	protected function trust_third_party_abilities(): void {
		$names = array_values( array_filter( array_keys( wp_get_abilities() ), array( \RebelCode\SiteSwitchboard\ToolGate\Gate::class, 'is_third_party' ) ) );
		\RebelCode\SiteSwitchboard\Settings::update(
			array(
				'abilities_baselined' => true,
				'known_abilities'     => $names,
				'held_abilities'      => array(),
			)
		);
		\RebelCode\SiteSwitchboard\ToolGate\Gate::reset();
	}
}
