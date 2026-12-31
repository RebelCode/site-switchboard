<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Compat;

class Test_WooCommerce_Adapter extends TestCase {

	private const SECRET = 'cs_testsecret0123456789';
	private const KEY    = 'ck_testkey0123456789';

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		global $wpdb;
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		add_filter( 'woocommerce_mcp_allow_insecure_transport', '__return_true' );
		update_option( 'woocommerce_feature_mcp_integration_enabled', 'yes' );
		// WooCommerce exposes no abilities on its own endpoint unless a site opts them in.
		add_filter(
			'woocommerce_mcp_include_ability',
			static function ( $include, $ability_id ) {
				return $include || false !== strpos( (string) $ability_id, 'products' );
			},
			10,
			2
		);
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => $this->admin_id,
				'description'     => 'site-switchboard test',
				'permissions'     => 'read_write',
				'consumer_key'    => wc_api_hash( self::KEY ),
				'consumer_secret' => self::SECRET,
				'truncated_key'   => substr( self::KEY, -7 ),
			)
		);
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'description' => 'site-switchboard test' ) );
		delete_option( 'woocommerce_feature_mcp_integration_enabled' );
		parent::tear_down();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function woo_rpc( \WP_REST_Server $server, string $method, array $params = array(), string $session = '' ): array {
		$request = new \WP_REST_Request( 'POST', '/woocommerce/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		$request->set_header( 'X-MCP-API-Key', self::KEY . ':' . self::SECRET );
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

	private function woo_server(): \WP_REST_Server {
		if ( class_exists( '\Automattic\WooCommerce\Internal\MCP\McpEndpointRemoval' ) ) {
			$this->markTestSkipped( 'WooCommerce 11.3 removed its own MCP endpoint.' );
		}
		if ( ! class_exists( '\Automattic\WooCommerce\Internal\MCP\MCPAdapterProvider' ) ) {
			$this->markTestSkipped( 'This WooCommerce version has no MCP server of its own yet.' );
		}
		$provider = wc_get_container()->get( \Automattic\WooCommerce\Internal\MCP\MCPAdapterProvider::class );
		if ( $provider->is_initialized() && false === has_action( 'mcp_adapter_init', array( $provider, 'initialize_mcp_server' ) ) ) {
			add_action( 'mcp_adapter_init', array( $provider, 'initialize_mcp_server' ) );
		}
		return $this->fresh_rest_server();
	}

	public function test_the_expected_adapter_copy_serves_the_site_with_woocommerce_active(): void {
		$info = Compat::info();
		$ours = 'site-switchboard' === $this->expected_adapter();
		$this->assertSame( $this->expected_adapter(), $info['source'] );
		$this->assertSame( 'woocommerce' !== $this->expected_adapter(), $info['modern'] );
		$this->assertSame( $ours, version_compare( $info['version'], '0.7.2', '>=' ), $info['version'] );
	}

	public function test_only_our_adapter_copy_is_new_enough_for_woocommerce_abilities(): void {
		$notice = '\Automattic\WooCommerce\Internal\MCP\McpAdapterVersionNotice';
		if ( ! class_exists( $notice ) ) {
			$this->markTestSkipped( 'WooCommerce before 11.4 has no adapter version requirement.' );
		}
		$this->assertSame( 'site-switchboard' === $this->expected_adapter(), version_compare( \WP\MCP\Core\McpAdapter::VERSION, $notice::MIN_VERSION, '>=' ), \WP\MCP\Core\McpAdapter::VERSION . ' against ' . $notice::MIN_VERSION );
	}

	public function test_woocommerce_own_mcp_server_still_lists_and_runs_tools_on_our_adapter(): void {
		$server = $this->woo_server();
		$this->assertArrayHasKey( '/woocommerce/mcp', $server->get_routes(), 'WooCommerce registered its MCP route' );

		$init    = $this->woo_rpc( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$session = (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
		$this->assertSame( 200, $init['status'], (string) wp_json_encode( $init['data'] ) );
		$this->assertNotSame( '', $session );

		$list  = $this->woo_rpc( $server, 'tools/list', array(), $session );
		$tools = $list['data']['result']['tools'] ?? array();
		$names = array_column( $tools, 'name' );
		$this->assertNotEmpty( $names, (string) wp_json_encode( $list['data'] ) );

		$read = array_values( preg_grep( '/products.*list|list.*products/i', $names ) );
		$this->assertNotEmpty( $read, 'a product list tool is offered: ' . implode( ', ', $names ) );

		$simple = new \WC_Product_Simple();
		$simple->set_name( 'Coexist product' );
		$simple->set_regular_price( '9.50' );
		$product = $simple->save();
		$call    = $this->woo_rpc( $server, 'tools/call', array( 'name' => $read[0], 'arguments' => new \stdClass() ), $session );
		$this->assertEmpty( $call['data']['result']['isError'] ?? false, (string) wp_json_encode( $call['data'] ) );
		$this->assertStringContainsString( 'Coexist product', (string) wp_json_encode( $call['data']['result'] ) );
		$this->assertGreaterThan( 0, $product );

		$bad = $this->woo_rpc( $server, 'tools/list', array(), $session );
		$this->assertSame( 200, $bad['status'] );
	}

	public function test_woocommerce_server_refuses_a_request_without_its_api_key(): void {
		$server  = $this->woo_server();
		$request = new \WP_REST_Request( 'POST', '/woocommerce/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		$request->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) ) ) );
		$response = $server->dispatch( $request );
		$this->assertContains( $response->get_status(), array( 401, 403 ), (string) wp_json_encode( $response->get_data() ) );
	}
}
