<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Nested_Limits extends AddonTestCase {

	private const TOOL = 'site-switchboard/shop-outer';

	private const INNER = 'site-switchboard/shop-inner';

	/** @var callable What the tool does between reserving its change and making it. */
	private $nested;

	/** @var array<string,mixed> */
	private array $seen = array();

	public function set_up(): void {
		parent::set_up();
		$this->seen = array();
		Settings::update( array( 'writes_per_session' => 5 ) );
		$this->register_tool(
			self::TOOL,
			array(
				'execute_callback' => function ( $input = null ) {
					if ( ! empty( $input['inner'] ) ) {
						return array( 'ok' => true );
					}
					Guard::check( self::TOOL, array( 'n' => 1 ), false );
					$this->seen['nested']   = ( $this->nested )();
					$this->seen['reserved'] = $this->used();
					// Stands for the journal entry of the change the tool then makes.
					Guard::writes_done();
					return array( 'ok' => true );
				},
			)
		);
		$this->register_tool(
			self::INNER,
			array( 'execute_callback' => static fn( $input = null ) => empty( $input['fail'] ) ? array( 'ok' => true ) : new \WP_Error( 'nope', 'Nope.' ) )
		);
	}

	/** Changes counted against the session limit. */
	private function used(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT SUM(used) FROM `' . Schema::table( 'counters' ) . "` WHERE bucket LIKE 's:%'" );
	}

	private function call_tool(): void {
		$this->assertSame( array( 'ok' => true ), wp_get_ability( self::TOOL )->execute( array() ) );
	}

	private function mcp( \WP_REST_Server $server, string $method, array $params, string $session = '' ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		if ( '' !== $session ) {
			$request->set_header( 'Mcp-Session-Id', $session );
		}
		$request->set_body(
			wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => $method,
					'params'  => $params,
				)
			)
		);
		return apply_filters( 'rest_post_dispatch', $server->dispatch( $request ), $server, $request );
	}

	public function test_an_mcp_tool_call_made_inside_a_call_leaves_its_reservation(): void {
		$server  = $this->fresh_rest_server();
		$init    = $this->mcp(
			$server,
			'initialize',
			array(
				'protocolVersion' => '2025-06-18',
				'capabilities'    => new \stdClass(),
				'clientInfo'      => array(
					'name'    => 't',
					'version' => '1',
				),
			)
		);
		$session = (string) ( $init->get_headers()['Mcp-Session-Id'] ?? '' );
		$this->assertNotSame( '', $session );
		$this->nested = fn() => (string) wp_json_encode(
			$this->mcp(
				$server,
				'tools/call',
				array(
					'name'      => 'site-switchboard-get-site-info',
					'arguments' => new \stdClass(),
				),
				$session
			)->get_data()
		);

		$this->call_tool();

		$this->assertStringContainsString( '"result"', $this->seen['nested'] );
		$this->assertStringNotContainsString( '"isError":true', $this->seen['nested'] );
		$this->assertSame( 1, $this->seen['reserved'] );
		$this->assertSame( 1, $this->used() );
	}

	public function nested_calls(): array {
		return array(
			'another tool'        => array( self::INNER, array() ),
			'another tool, fails' => array( self::INNER, array( 'fail' => true ) ),
			'the same tool'       => array( self::TOOL, array( 'inner' => true ) ),
		);
	}

	/** @dataProvider nested_calls */
	public function test_an_ability_run_inside_a_call_leaves_its_reservation( string $ability, array $input ): void {
		$this->nested = static fn() => wp_get_ability( $ability )->execute( $input );

		$this->call_tool();

		$this->assertSame( 1, $this->seen['reserved'] );
		$this->assertSame( 1, $this->used() );
	}

	public function test_the_tool_is_not_counted_again_after_an_ability_it_ran(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 2 ) );
		$this->nested = static function () {
			wp_get_ability( self::INNER )->execute( array() );
			// The tool call and the one it ran are the two allowed.
			Guard::check( self::TOOL, array( 'n' => 2 ), false );
		};

		$this->call_tool();
	}

	public function test_a_reservation_that_led_to_no_change_is_still_given_back(): void {
		$this->register_tool(
			'site-switchboard/shop-idle',
			array(
				'execute_callback' => function () {
					Guard::check( 'site-switchboard/shop-idle', array(), false );
					wp_get_ability( self::INNER )->execute( array() );
					return array( 'ok' => true );
				},
			)
		);

		wp_get_ability( 'site-switchboard/shop-idle' )->execute( array() );

		$this->assertSame( 0, $this->used() );
	}
}
