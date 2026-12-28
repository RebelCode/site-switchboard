<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

class Test_Server extends TestCase {

	public function test_tools_lists_our_abilities_and_respects_disabled(): void {
		$tools = Server::tools();
		$this->assertContains( 'site-switchboard/get-site-info', $tools );
		$this->assertContains( 'site-switchboard/update-post', $tools );

		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/update-post' ) ) );
		$this->assertNotContains( 'site-switchboard/update-post', Server::tools() );
	}

	public function test_route_registered_and_default_server_suppressed_when_we_boot(): void {
		$routes = $this->fresh_rest_server()->get_routes();

		$this->assertArrayHasKey( '/site-switchboard/mcp', $routes );
		if ( 'elementor' === $this->expected_adapter() ) {
			$this->assertFalse( Server::we_booted_adapter() );
			$this->assertArrayHasKey( '/mcp/mcp-adapter-default-server', $routes, 'another plugin started the adapter, so its default server stays' );
		} else {
			$this->assertTrue( Server::we_booted_adapter() );
			$this->assertArrayNotHasKey( '/mcp/mcp-adapter-default-server', $routes );
		}
	}

	public function test_a_served_request_sends_the_session_header(): void {
		add_filter( 'wp_rest_server_class', static fn() => \Spy_REST_Server::class );
		$server   = $this->fresh_rest_server();
		$previous = $_SERVER;
		$_SERVER['REQUEST_METHOD']            = 'POST';
		$_SERVER['CONTENT_TYPE']              = 'application/json';
		$_SERVER['HTTP_MCP_PROTOCOL_VERSION'] = '2025-06-18';
		$GLOBALS['HTTP_RAW_POST_DATA']        = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}';
		try {
			$server->serve_request( '/site-switchboard/mcp' );
		} finally {
			$_SERVER = $previous;
			unset( $GLOBALS['HTTP_RAW_POST_DATA'] );
		}

		$this->assertStringContainsString( '"serverInfo"', $server->sent_body );
		$this->assertNotEmpty( $server->sent_headers['Mcp-Session-Id'] ?? '', (string) wp_json_encode( $server->sent_headers ) );
	}

	public function test_transport_requires_manage_options(): void {
		$this->assertTrue( Server::transport_permission_check() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Server::transport_permission_check() );
	}

	public function test_is_server_route(): void {
		$this->assertTrue( Server::is_server_route( '/site-switchboard/mcp' ) );
		$this->assertTrue( Server::is_server_route( '/site-switchboard/mcp/' ) );
		$this->assertFalse( Server::is_server_route( '/wp/v2/posts' ) );
	}

	public function test_context_from_request_prefers_session_header(): void {
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Mcp-Session-Id', 'abc-123' );
		$context = Context::from_request( $request );

		$this->assertSame( 'abc-123', $context->session_id() );
		$this->assertSame( 'app-password', $context->client_id() );
		$this->assertSame( $this->admin_id, $context->user_id() );
	}

	public function test_context_falls_back_to_stable_token_session(): void {
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Authorization', 'Basic xyz' );
		$GLOBALS['wp_rest_application_password_uuid'] = 'uuid-one';

		try {
			$a = Context::from_request( $request )->session_id();
			$b = Context::from_request( $request )->session_id();
			$this->assertSame( $a, $b );
			$this->assertStringStartsWith( 'tok-', $a );
			$this->assertStringNotContainsString( 'uuid-one', $a );

			$request->set_header( 'Authorization', 'Basic other' );
			$this->assertSame( $a, Context::from_request( $request )->session_id(), 'the raw header plays no part' );

			$GLOBALS['wp_rest_application_password_uuid'] = 'uuid-two';
			$this->assertNotSame( $a, Context::from_request( $request )->session_id() );
		} finally {
			$GLOBALS['wp_rest_application_password_uuid'] = null;
		}
	}

	public function test_client_id_filter(): void {
		add_filter( 'site_switchboard_context_client_id', static fn() => 'oauth-client-1' );
		$context = Context::from_request( new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) );
		$this->assertSame( 'oauth-client-1', $context->client_id() );
	}

	public function test_context_is_only_set_for_our_route(): void {
		Context::set( null );
		Context::on_rest_request( null, array(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertNull( Context::current() );

		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		Context::on_rest_request( null, array(), $request );
		$this->assertNotNull( Context::current() );

		Context::on_rest_response( null, array(), $request );
		$this->assertNull( Context::current() );
	}
}
