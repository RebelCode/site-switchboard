<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Connect\Page;
use RebelCode\SiteSwitchboard\Admin\Screens\MigrateScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\ToolsScreen;
use RebelCode\SiteSwitchboard\Server;

class Test_Adapter_Noise extends TestCase {

	private string $previous_log = '';

	private string $log_file = '';

	public function set_up(): void {
		parent::set_up();
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		add_filter( 'woocommerce_mcp_allow_insecure_transport', '__return_true' );
		update_option( 'woocommerce_feature_mcp_integration_enabled', 'yes' );
		add_filter(
			'woocommerce_mcp_include_ability',
			static function ( $include, $ability_id ) {
				return $include || false !== strpos( (string) $ability_id, 'products' );
			},
			10,
			2
		);
		$this->log_file     = wp_tempnam( 'site-switchboard-noise-log' );
		$this->previous_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		@unlink( $this->log_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		delete_option( 'woocommerce_feature_mcp_integration_enabled' );
		parent::tear_down();
	}

	private function log(): string {
		return (string) file_get_contents( $this->log_file );
	}

	private function rpc( \WP_REST_Server $server, string $route, string $method, array $params = array(), array $headers = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body(
			wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => $method,
					'params'  => $params ?: new \stdClass(),
				)
			)
		);
		return $server->dispatch( $request );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decoded( \WP_REST_Response $response ): array {
		return json_decode( (string) wp_json_encode( $response->get_data() ), true );
	}

	private function render( callable $screen ): string {
		ob_start();
		$screen();
		return (string) ob_get_clean();
	}

	public function test_default_server_config_keeps_only_tools_that_exist(): void {
		$config = array(
			'server_id' => 'x',
			'tools'     => array( 'site-switchboard/get-site-info', 'mcp-adapter/not-registered-here', 'mcp-adapter/also-missing' ),
		);
		$kept = Server::filter_default_server_config( $config );
		$this->assertSame( array( 'site-switchboard/get-site-info' ), $kept['tools'] );
		$this->assertSame( 'x', $kept['server_id'] );
		$this->assertSame( 'junk', Server::filter_default_server_config( 'junk' ) );
		$this->assertSame( array( 'a' => 1 ), Server::filter_default_server_config( array( 'a' => 1 ) ) );
	}

	private function create_default_server(): void {
		global $wp_current_filter;
		$adapter = \WP\MCP\Core\McpAdapter::instance();
		$servers = new \ReflectionProperty( $adapter, 'servers' );
		$servers->setAccessible( true );
		$servers->setValue( $adapter, array() );
		$wp_current_filter[] = 'mcp_adapter_init';
		try {
			\WP\MCP\Servers\DefaultServerFactory::create();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	private function with_default_abilities_registered( bool $registered ): void {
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

	public function test_default_server_with_missing_abilities_logs_nothing(): void {
		$this->with_default_abilities_registered( false );
		$this->assertFalse( wp_has_ability( 'mcp-adapter/discover-abilities' ), 'control: the default abilities are missing, as when the adapter was instantiated late' );

		$adapter = \WP\MCP\Core\McpAdapter::instance();
		$this->create_default_server();
		$this->assertSame( '', $this->log(), 'the default server is created without logging missing abilities' );
		$this->assertContains( 'mcp-adapter-default-server', array_keys( $adapter->get_servers() ) );
		$this->with_default_abilities_registered( true );
	}

	public function test_without_the_config_filter_the_same_setup_does_log(): void {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->with_default_abilities_registered( false );
		remove_filter( 'mcp_adapter_default_server_config', array( Server::class, 'filter_default_server_config' ), 99 );
		$this->create_default_server();
		$this->with_default_abilities_registered( true );
		$this->assertStringContainsString( "does not exist", $this->log(), 'control: the setup reproduces the reported log lines' );
	}

	public function test_our_endpoint_woocommerce_endpoint_and_admin_screens_write_nothing(): void {
		if ( getenv( 'SITE_SWITCHBOARD_LEGACY_ADAPTER' ) ) {
			$this->markTestSkipped( 'Covers the case where our adapter copy is the one in use.' );
		}
		if ( ! class_exists( '\Automattic\WooCommerce\Internal\MCP\MCPAdapterProvider' ) ) {
			$this->markTestSkipped( 'This WooCommerce version has no MCP server of its own yet.' );
		}
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => $this->admin_id,
				'description'     => 'site-switchboard noise',
				'permissions'     => 'read_write',
				'consumer_key'    => wc_api_hash( 'ck_noise0123456789' ),
				'consumer_secret' => 'cs_noise0123456789',
				'truncated_key'   => '3456789',
			)
		);
		$woo_has_endpoint = ! class_exists( '\Automattic\WooCommerce\Internal\MCP\McpEndpointRemoval' );
		if ( $woo_has_endpoint ) {
			$provider = wc_get_container()->get( \Automattic\WooCommerce\Internal\MCP\MCPAdapterProvider::class );
			if ( $provider->is_initialized() && false === has_action( 'mcp_adapter_init', array( $provider, 'initialize_mcp_server' ) ) ) {
				add_action( 'mcp_adapter_init', array( $provider, 'initialize_mcp_server' ) );
			}
		}
		$server = $this->fresh_rest_server();

		$init = $this->rpc( $server, '/site-switchboard/mcp', 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$this->assertSame( 200, $init->get_status() );
		$session = (string) ( $init->get_headers()['Mcp-Session-Id'] ?? '' );
		$list    = $this->rpc( $server, '/site-switchboard/mcp', 'tools/list', array(), array( 'Mcp-Session-Id' => $session ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertNotEmpty( $this->decoded( $list )['result']['tools'] ?? array() );

		if ( $woo_has_endpoint ) {
			$woo_headers = array( 'X-MCP-API-Key' => 'ck_noise0123456789:cs_noise0123456789' );
			$woo_init    = $this->rpc( $server, '/woocommerce/mcp', 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ), $woo_headers );
			$this->assertSame( 200, $woo_init->get_status(), (string) wp_json_encode( $woo_init->get_data() ) );
			$woo_list = $this->rpc( $server, '/woocommerce/mcp', 'tools/list', array(), $woo_headers + array( 'Mcp-Session-Id' => (string) ( $woo_init->get_headers()['Mcp-Session-Id'] ?? '' ) ) );
			$this->assertNotEmpty( $this->decoded( $woo_list )['result']['tools'] ?? array() );
		}

		$easy = \defined( 'EASY_MCP_AI_VERSION' ) || class_exists( '\Easy_MCP_AI\MCP\Transport', false );
		if ( $easy ) {
			$routes = array_keys( $server->get_routes() );
			$match  = array_values( preg_grep( '#^/easy-mcp-ai/v1/mcp$#', $routes ) );
			$this->assertNotEmpty( $match, 'Easy MCP AI registered its route' );
			$this->assertLessThan( 500, $this->rpc( $server, $match[0], 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) )->get_status() );
		}

		$_GET['page'] = 'site-switchboard';
		$screens      = array(
			$this->render( array( Page::class, 'render' ) ),
			$this->render( array( ToolsScreen::class, 'render' ) ),
			$this->render( array( MigrateScreen::class, 'render' ) ),
		);
		unset( $_GET['page'] );
		foreach ( $screens as $html ) {
			$this->assertNotSame( '', $html );
		}

		$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'description' => 'site-switchboard noise' ) );
		$this->assertSame( '', $this->log() );
	}
}
