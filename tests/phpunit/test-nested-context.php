<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Context;

class Test_Nested_Context extends TestCase {

	private function request(): \WP_REST_Request {
		return new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
	}

	public function test_a_nested_request_gives_the_outer_context_back(): void {
		Context::set( null );
		$outer = $this->request();
		$inner = $this->request();

		Context::on_rest_request( null, array(), $outer );
		$context = Context::current();
		Context::on_rest_request( null, array(), $inner );
		$this->assertNotSame( $context, Context::current() );
		Context::on_rest_response( null, array(), $inner );
		$this->assertSame( $context, Context::current() );

		Context::on_rest_response( null, array(), $outer );
		$this->assertNull( Context::current() );
	}

	public function test_a_nested_request_that_never_finishes_is_dropped_with_the_outer_one(): void {
		Context::set( null );
		$outer = $this->request();

		Context::on_rest_request( null, array(), $outer );
		Context::on_rest_request( null, array(), $this->request() );
		Context::on_rest_response( null, array(), $outer );

		$this->assertNull( Context::current() );
	}

	public function test_dispatching_the_mcp_route_from_inside_a_call_keeps_its_context(): void {
		$server  = $this->fresh_rest_server();
		$context = Context::current();
		$this->assertNotNull( $context );

		$response = $server->dispatch( $this->request() );

		$this->assertNotSame( 404, $response->get_status(), 'the request reached the MCP route' );
		$this->assertSame( $context, Context::current() );
	}
}
