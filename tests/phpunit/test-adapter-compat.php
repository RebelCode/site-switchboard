<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Compat;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;
use RebelCode\SiteSwitchboard\ToolGate\SiteHealth;

class Test_Adapter_Compat extends TestCase {

	/** @var array<int,string> */
	private array $registered = array();

	private bool $wipe_ran = false;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		delete_option( Gate::CONNECTIONS_OPTION );
		Gate::reset();
	}

	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		Profiles::deactivate();
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->registered = array();
		Gate::reset();
		parent::tear_down();
	}

	private function register_third_party( string $name, array $input, bool $readonly, ?callable $callback = null ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'compat-cat' ) ) {
				wp_register_ability_category( 'compat-cat', array( 'label' => 'Compat tests', 'description' => 'Test' ) );
			}
			wp_register_ability(
				$name,
				array(
					'label'               => 'Tool ' . $name,
					'description'         => 'Compat test ability',
					'category'            => 'compat-cat',
					'input_schema'        => $input,
					'execute_callback'    => $callback ?? static fn() => array( 'ok' => true ),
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
		if ( ! $readonly ) {
			$this->trust_third_party_abilities();
		}
	}

	/**
	 * @return array{0:\WP_REST_Server,1:string}
	 */
	private function connect(): array {
		Server::tools();
		Gate::reset();
		// A real request starts without a context, and the older copies' tool list is filtered after it has ended.
		Context::set( null );
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );
		$this->assertNotSame( '', $session );
		return array( $server, $session );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function listed( \WP_REST_Server $server, string $session ): array {
		$list = $this->mcp_rpc( $server, 'tools/list', array(), $session );
		$this->assertNotEmpty( $list['data']['result']['tools'] ?? array(), wp_json_encode( $list['data'] ) );
		return $list['data']['result']['tools'];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function call( \WP_REST_Server $server, string $session, string $tool, array $arguments = array() ): array {
		return $this->mcp_rpc( $server, 'tools/call', array( 'name' => $tool, 'arguments' => $arguments ?: new \stdClass() ), $session )['data'];
	}

	private function refused( array $response ): bool {
		return isset( $response['error'] ) || ! empty( $response['result']['isError'] );
	}

	private function refusal_text( array $response ): string {
		return (string) ( $response['error']['message'] ?? $response['result']['content'][0]['text'] ?? '' );
	}

	public function test_the_adapter_copy_in_play_is_the_one_we_expect(): void {
		$info = Compat::info();
		$file = wp_normalize_path( $info['file'] );

		if ( 'elementor' === $this->expected_adapter() ) {
			$this->assertStringContainsString( '/plugins/elementor/vendor/wordpress/mcp-adapter/', $file );
			$this->assertSame( 'elementor', $info['source'] );
			$this->assertTrue( $info['modern'] );
			$this->assertTrue( version_compare( $info['version'], '0.7.0', '<' ), 'this run is about a copy older than ours: ' . $info['version'] );
		} elseif ( 'woocommerce' === $this->expected_adapter() ) {
			$this->assertStringContainsString( '/plugins/woocommerce/vendor/wordpress/mcp-adapter/', $file, 'WooCommerce\'s bundled adapter was loaded first, as the bootstrap arranged' );
			$this->assertSame( 'woocommerce', $info['source'] );
			$this->assertFalse( $info['modern'] );
			$this->assertFalse( method_exists( '\WP\MCP\Core\McpServer', 'get_mcp_tool' ) );
			$this->assertNotSame( '', $info['version'] );
		} else {
			$this->assertStringContainsString( '/vendor/wordpress/mcp-adapter/', $file );
			$this->assertStringNotContainsString( '/woocommerce/', $file );
			$this->assertSame( 'site-switchboard', $info['source'] );
			$this->assertTrue( $info['modern'] );
			$this->assertTrue( version_compare( $info['version'], '0.7.2', '>=' ), 'WooCommerce abilities need MCP Adapter 0.7.2 or later' );
		}
	}

	public function test_site_health_names_the_active_adapter(): void {
		$info = Compat::info();
		$text = SiteHealth::test()['description'];
		$this->assertStringContainsString( $info['source'], $text );
		$this->assertStringContainsString( $info['version'], $text );
		$this->assertStringContainsString( esc_html( $info['modern'] ? 'adapter\'s own filters' : 'older copy' ), $text );
	}

	public function test_tools_list_works_and_lists_our_tools(): void {
		list( $server, $session ) = $this->connect();
		$names = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertContains( 'site-switchboard-get-site-info', $names );
		$this->assertContains( 'site-switchboard-update-post', $names );
	}

	public function test_tools_call_runs_a_read_tool(): void {
		update_option( 'blogname', 'Compat Site' );
		list( $server, $session ) = $this->connect();
		$response                 = $this->call( $server, $session, 'site-switchboard-get-site-info' );
		$this->assertFalse( $this->refused( $response ), wp_json_encode( $response ) );
		$this->assertStringContainsString( 'Compat Site', (string) wp_json_encode( $response['result'] ) );
	}

	/**
	 * @param mixed $node
	 * @return array<int,string> Paths of every empty `required` list and every empty map encoded as a list.
	 */
	private function untidy( $node, string $path = '' ): array {
		$found = array();
		foreach ( is_object( $node ) || is_array( $node ) ? (array) $node : array() as $key => $value ) {
			if ( in_array( $key, array( 'required', 'properties' ), true ) && array() === $value ) {
				$found[] = $path . '/' . $key;
			}
			$found = array_merge( $found, $this->untidy( $value, $path . '/' . $key ) );
		}
		return $found;
	}

	public function test_listed_schemas_are_normalised_whichever_copy_is_loaded(): void {
		$this->register_third_party(
			'site-switchboard/compat-old-schema',
			array(
				'type'       => 'object',
				'properties' => array(
					'title' => array( 'type' => 'string', 'required' => true ),
					'pair'  => array( 'type' => 'array', 'items' => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ) ),
					'extra' => array( 'type' => 'object', 'properties' => array() ),
				),
			),
			true
		);
		$this->register_third_party( 'site-switchboard/compat-no-input', array( 'type' => 'object', 'properties' => array(), 'required' => array() ), true );
		foreach ( $this->registered as $name ) {
			\RebelCode\SiteSwitchboard\Abilities\Support::claim( wp_get_ability( $name ) );
		}
		list( $server, $session ) = $this->connect();

		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		$request->set_header( 'Mcp-Session-Id', $session );
		$request->set_body( '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' );
		$response = apply_filters( 'rest_post_dispatch', $server->dispatch( $request ), $server, $request );
		$tools    = array_column( json_decode( (string) wp_json_encode( $response->get_data() ) )->result->tools, null, 'name' );

		$this->assertGreaterThan( 50, count( $tools ) );
		$this->assertSame( array(), $this->untidy( $tools ) );
		$input = $tools['site-switchboard-compat-old-schema']->inputSchema;
		$this->assertSame( array( 'title' ), $input->required );
		$this->assertObjectNotHasProperty( 'required', $input->properties->title );
		$this->assertSame( 'integer', $input->properties->pair->prefixItems[1]->type );
		$this->assertObjectNotHasProperty( 'items', $input->properties->pair );
		$this->assertEquals( new \stdClass(), $input->properties->extra->properties );
		$this->assertObjectNotHasProperty( 'required', $tools['site-switchboard-compat-no-input']->inputSchema );
		$this->assertStringContainsString( 'List posts', $tools['site-switchboard-list-posts']->description );
		$this->assertTrue( $tools['site-switchboard-list-posts']->annotations->readOnlyHint );
	}

	public function test_a_destructive_call_waits_for_approval_and_then_runs_once(): void {
		// An approval belongs to the credential that asked for it, here a login session.
		$expires                     = time() + HOUR_IN_SECONDS;
		$token                       = \WP_Session_Tokens::get_instance( $this->admin_id )->create( $expires );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->admin_id, $expires, 'logged_in', $token );
		list( $server, $session ) = $this->connect();
		$post_id                  = self::factory()->post->create( array( 'post_title' => 'Keep me' ) );

		$first = $this->call( $server, $session, 'site-switchboard-trash-post', array( 'post_id' => $post_id ) );
		$this->assertTrue( $this->refused( $first ), (string) wp_json_encode( $first ) );
		$this->assertStringContainsString( 'approval', $this->refusal_text( $first ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		global $wpdb;
		$approval = (int) $wpdb->get_var( 'SELECT MAX(id) FROM `' . \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ) . '`' );
		$this->assertTrue( \RebelCode\SiteSwitchboard\Safety\Guard::decide( $approval, 'approved', $this->admin_id ) );
		$again = $this->call( $server, $session, 'site-switchboard-trash-post', array( 'post_id' => $post_id ) );
		$this->assertFalse( $this->refused( $again ), (string) wp_json_encode( $again ) );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
		$this->assertSame( 1, $this->count_rows( 'changes', $wpdb->prepare( 'session_id = %s', $session ) ) );
		$this->assertGreaterThan( 1, $this->count_rows( 'audit', $wpdb->prepare( 'session_id = %s', $session ) ), 'the held call and the one that ran are both logged' );
	}

	/**
	 * @param array<int,array<string,mixed>> $calls Tool name and arguments of each call.
	 * @return array{status:int,data:mixed}
	 */
	private function batch( \WP_REST_Server $server, string $session, array $calls ): array {
		$body = array();
		foreach ( $calls as $i => $params ) {
			$body[] = array(
				'jsonrpc' => '2.0',
				'id'      => $i + 1,
				'method'  => 'tools/call',
				'params'  => $params,
			);
		}
		return $this->raw_post( $server, $session, $body );
	}

	/**
	 * @param array<int,int> $ids
	 * @return array<int,array<string,mixed>>
	 */
	private function renames( array $ids ): array {
		return array_map(
			static fn( $id ) => array(
				'name'      => 'site-switchboard-update-post',
				'arguments' => array( 'post_id' => $id, 'title' => 'Renamed' ),
			),
			$ids
		);
	}

	private function renamed( array $ids ): int {
		return count( array_filter( $ids, static fn( $id ) => 'Renamed' === get_post( $id )->post_title ) );
	}

	public function test_a_batch_counts_every_call_against_the_limit(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 2 ) );
		list( $server, $session ) = $this->connect();
		$ids                      = self::factory()->post->create_many( 4, array( 'post_status' => 'draft' ) );

		$response = $this->batch( $server, $session, $this->renames( $ids ) );
		// Only Elementor's copy runs batches; the others refuse them whole.
		$this->assertSame( 'elementor' === $this->expected_adapter() ? 2 : 0, $this->renamed( $ids ), (string) wp_json_encode( $response ) );
	}

	public function test_a_batch_cannot_get_round_the_profile(): void {
		list( $server, $session ) = $this->connect();
		$ids                      = self::factory()->post->create_many( 2, array( 'post_status' => 'draft' ) );
		Profiles::activate( Profiles::from_preset( 'read-only', wp_get_current_user(), 'author' ) );

		$response = $this->batch( $server, $session, $this->renames( $ids ) );
		$this->assertSame( 0, $this->renamed( $ids ) );
		if ( 'elementor' === $this->expected_adapter() ) {
			$this->assertCount( 2, $response['data'] );
			foreach ( $response['data'] as $answer ) {
				$this->assertTrue( $this->refused( $answer ), (string) wp_json_encode( $answer ) );
			}
		}
	}

	public function test_a_batch_cannot_get_round_approvals(): void {
		list( $server, $session ) = $this->connect();
		$ids                      = self::factory()->post->create_many( 2 );

		$response = $this->batch( $server, $session, array_map( static fn( $id ) => array( 'name' => 'site-switchboard-trash-post', 'arguments' => array( 'post_id' => $id ) ), $ids ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ), (string) wp_json_encode( $response ) );
		}
		$this->assertSame( 'elementor' === $this->expected_adapter() ? 2 : 0, $this->count_rows( 'approvals' ), (string) wp_json_encode( $response ) );
	}

	public function test_the_adapters_own_server_cannot_run_our_tools(): void {
		$this->with_default_abilities_registered( true );
		$this->register_core_variant( 'compat-meta/open', array( 'mcp' => array( 'public' => true, 'type' => 'tool' ) ) );
		remove_filter( 'mcp_adapter_create_default_server', '__return_false' );
		if ( 'elementor' !== $this->expected_adapter() ) {
			// Building the test server starts the adapter before the plugin can, so say who did.
			$booted = new \ReflectionProperty( Server::class, 'we_booted_adapter' );
			$booted->setAccessible( true );
			$booted->setValue( null, true );
		}
		$server = $this->fresh_rest_server();
		$route  = '/mcp/mcp-adapter-default-server';
		$routes = $server->get_routes();
		$this->assertArrayHasKey( '/site-switchboard/mcp', $routes );
		if ( 'elementor' !== $this->expected_adapter() ) {
			$this->assertArrayNotHasKey( $route, $routes, 'we started the adapter, so it adds no server of its own' );
			return;
		}
		$this->assertArrayHasKey( $route, $routes );

		// The server is not ours, so nothing sets an agent context for it.
		Context::set( null );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original' ) );
		$send    = static function ( string $method, array $params, string $session = '' ) use ( $server, $route ) {
			$request = new \WP_REST_Request( 'POST', $route );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_header( 'Mcp-Session-Id', $session );
			$request->set_body( (string) wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ) ) );
			return apply_filters( 'rest_post_dispatch', $server->dispatch( $request ), $server, $request );
		};
		$run     = function ( string $tool, array $arguments ) use ( $send, &$session ): array {
			return json_decode( (string) wp_json_encode( $send( 'tools/call', array( 'name' => $tool, 'arguments' => $arguments ), $session )->get_data() ), true );
		};
		$session = (string) ( $send( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) )->get_headers()['Mcp-Session-Id'] ?? '' );
		$this->assertNotSame( '', $session );

		$open = $run( 'mcp-adapter-execute-ability', array( 'ability_name' => 'compat-meta/open', 'parameters' => array() ) );
		$this->assertFalse( $this->refused( $open ), 'control: an ability made public there does run: ' . wp_json_encode( $open ) );

		$found = (string) wp_json_encode( $run( 'mcp-adapter-discover-abilities', array() ) );
		$this->assertStringContainsString( 'compat-meta', $found );
		$this->assertStringNotContainsString( 'site-switchboard', $found );

		foreach ( array( 'update-post' => array( 'post_id' => $post_id, 'title' => 'Changed' ), 'trash-post' => array( 'post_id' => $post_id ), 'get-site-info' => array() ) as $name => $parameters ) {
			$answer = $run( 'mcp-adapter-execute-ability', array( 'ability_name' => 'site-switchboard/' . $name, 'parameters' => $parameters ) );
			$this->assertTrue( $this->refused( $answer ), $name . ' ' . wp_json_encode( $answer ) );
			$this->assertStringContainsString( 'not exposed', $this->refusal_text( $answer ) );
			$direct = $run( 'site-switchboard-' . $name, $parameters );
			$this->assertTrue( $this->refused( $direct ), $name . ' ' . wp_json_encode( $direct ) );
		}
		$this->assertSame( 'Original', get_post( $post_id )->post_title );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	private function first_run(): void {
		Settings::update( array( 'abilities_baselined' => false, 'known_abilities' => array(), 'held_abilities' => array() ) );
		Gate::reset();
	}

	public function test_legacy_and_unbound_credentials_never_see_or_run_held_tools(): void {
		$ran = false;
		$this->register_third_party( 'compat-first/deleter', array( 'type' => 'object' ), false, static function () use ( &$ran ) {
			$ran = true;
			return array( 'ok' => true );
		} );
		$this->first_run();
		Server::tools();

		foreach ( array( 'legacy' => Profiles::legacy( 'administrator' ), 'none' => null ) as $label => $profile ) {
			Profiles::deactivate();
			if ( $profile ) {
				Profiles::activate( $profile );
			}
			list( $server, $session ) = $this->connect();
			$names                    = array_column( $this->listed( $server, $session ), 'name' );
			$this->assertNotContains( 'compat-first-deleter', $names, $label );
			$this->assertContains( 'site-switchboard-get-site-info', $names, $label );

			$response = $this->call( $server, $session, 'compat-first-deleter' );
			$this->assertTrue( $this->refused( $response ), $label . ' ' . wp_json_encode( $response ) );
			$this->assertFalse( $ran, $label . ': the held ability did not run' );
		}
	}

	/**
	 * @param array<string,mixed> $meta
	 */
	private function register_core_variant( string $name, array $meta ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'compat-cat' ) ) {
				wp_register_ability_category( 'compat-cat', array( 'label' => 'Compat tests', 'description' => 'Test' ) );
			}
			wp_register_ability(
				$name,
				array(
					'label'               => 'Tool ' . $name,
					'description'         => 'Core meta variant',
					'category'            => 'compat-cat',
					'input_schema'        => array( 'type' => 'object' ),
					'execute_callback'    => static fn() => array( 'ok' => true ),
					'permission_callback' => '__return_true',
					'meta'                => array_merge( array( 'annotations' => array( 'readonly' => true ) ), $meta ),
				)
			);
			$this->registered[] = $name;
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	public function test_fingerprint_is_recorded_for_the_connection_that_listed(): void {
		list( $server, $session ) = $this->connect();
		$this->listed( $server, $session );

		$connections = Gate::connections();
		$this->assertArrayHasKey( $session, $connections );
		$this->assertSame( Gate::current_fingerprint(), $connections[ $session ]['fingerprint'] );
	}

	public function test_a_profile_hides_and_refuses_tools_it_does_not_allow(): void {
		list( $server, $session ) = $this->connect();
		Profiles::activate( Profiles::from_preset( 'read-only', wp_get_current_user(), 'author' ) );

		$names = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertContains( 'site-switchboard-get-post', $names );
		$this->assertNotContains( 'site-switchboard-update-post', $names );
		$this->assertNotContains( 'site-switchboard-list-users', $names );

		$refused = $this->call( $server, $session, 'site-switchboard-list-users' );
		$this->assertTrue( $this->refused( $refused ), wp_json_encode( $refused ) );
		$this->assertStringContainsString( 'not allowed', $this->refusal_text( $refused ) );
	}

	public function test_the_per_minute_limit_applies_to_calls(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 2 ) );
		list( $server, $session ) = $this->connect();

		$this->assertFalse( $this->refused( $this->call( $server, $session, 'site-switchboard-get-site-info' ) ) );
		$this->assertFalse( $this->refused( $this->call( $server, $session, 'site-switchboard-get-site-info' ) ) );
		$third = $this->call( $server, $session, 'site-switchboard-get-site-info' );
		$this->assertTrue( $this->refused( $third ), wp_json_encode( $third ) );
		$this->assertStringContainsString( 'Too many calls', $this->refusal_text( $third ) );
	}

	/**
	 * @param array<mixed> $body
	 * @return array{status:int,data:mixed}
	 */
	private function raw_post( \WP_REST_Server $server, string $session, array $body ): array {
		// Adapter 0.7 raises an undefined-key warning on malformed batches before it refuses them.
		set_error_handler( static fn() => true, E_WARNING | E_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		try {
			return $this->post_raw( $server, $session, $body );
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * @param array<mixed> $body
	 * @return array{status:int,data:mixed}
	 */
	private function post_raw( \WP_REST_Server $server, string $session, array $body ): array {
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		$request->set_header( 'Mcp-Session-Id', $session );
		$request->set_body( wp_json_encode( $body ) );
		$response = apply_filters( 'rest_post_dispatch', $server->dispatch( $request ), $server, $request );
		return array(
			'status' => $response->get_status(),
			'data'   => json_decode( (string) wp_json_encode( $response->get_data() ), true ),
		);
	}

	private function write_call( int $unused = 0, int $id = 7 ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => 'compat-gate-shape-wipe',
				'arguments' => new \stdClass(),
			),
		);
	}

	/**
	 * @return array{0:\WP_REST_Server,1:string,2:int}
	 */
	private function read_only_connection( bool $with_bridge ): array {
		$this->register_third_party(
			'compat-gate/shape-wipe',
			array( 'type' => 'object' ),
			false,
			function () {
				$this->wipe_ran = true;
				return array( 'ok' => true );
			}
		);
		Settings::update( array( 'destructive_requires_approval' => false ) );
		list( $server, $session ) = $this->connect();
		$post_id                  = self::factory()->post->create( array( 'post_title' => 'Original' ) );
		Profiles::activate( Profiles::from_preset( 'read-only', wp_get_current_user(), 'author' ) );
		if ( ! $with_bridge ) {
			remove_filter( 'rest_dispatch_request', array( \RebelCode\SiteSwitchboard\LegacyBridge::class, 'before_dispatch' ), 5 );
			remove_filter( 'rest_post_dispatch', array( \RebelCode\SiteSwitchboard\LegacyBridge::class, 'after_dispatch' ), 5 );
		}
		return array( $server, $session, $post_id );
	}

	/**
	 * @return array<string,array<int,mixed>>
	 */
	public function shapes(): array {
		return array(
			'with the request-level checks'    => array( true ),
			'ability layer alone'              => array( false ),
		);
	}

	/**
	 * @dataProvider shapes
	 */
	public function test_a_nested_params_call_cannot_reach_a_write_the_profile_forbids( bool $with_bridge ): void {
		list( $server, $session, $post_id ) = $this->read_only_connection( $with_bridge );

		$call           = $this->write_call( $post_id );
		$call['params'] = array(
			'name'   => 'site-switchboard-get-site-info',
			'params' => $call['params'],
		);
		$response       = $this->raw_post( $server, $session, $call );

		$this->assertFalse( $this->wipe_ran, wp_json_encode( $response ) );
		if ( $with_bridge && ! Compat::is_modern() ) {
			$this->assertSame( 400, $response['status'] );
			$this->assertArrayHasKey( 'error', $response['data'] );
		}
	}

	/**
	 * @dataProvider shapes
	 */
	public function test_a_batch_with_out_of_order_keys_cannot_reach_a_forbidden_write( bool $with_bridge ): void {
		list( $server, $session, $post_id ) = $this->read_only_connection( $with_bridge );

		$response = $this->raw_post( $server, $session, array( 1 => $this->write_call( $post_id, 1 ), 0 => $this->write_call( $post_id, 2 ) ) );

		$this->assertFalse( $this->wipe_ran, wp_json_encode( $response ) );
		if ( $with_bridge && ! Compat::is_modern() ) {
			$this->assertSame( 400, $response['status'] );
		}
	}

	/**
	 * @dataProvider shapes
	 */
	public function test_a_batch_with_a_string_key_cannot_reach_a_forbidden_write( bool $with_bridge ): void {
		list( $server, $session, $post_id ) = $this->read_only_connection( $with_bridge );

		$response = $this->raw_post( $server, $session, array( 0 => $this->write_call( $post_id, 1 ), 'x' => $this->write_call( $post_id, 2 ) ) );

		$this->assertFalse( $this->wipe_ran, wp_json_encode( $response ) );
		if ( $with_bridge && ! Compat::is_modern() ) {
			$this->assertSame( 400, $response['status'] );
		}
	}

	public function test_a_disabled_ability_is_refused_on_the_abilities_api_path(): void {
		Server::tools();
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-site-info' ) ) );
		Gate::reset();

		$result = wp_get_ability( 'site-switchboard/get-site-info' )->execute( array() );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_forbidden', $result->get_error_code() );
	}

	public function test_a_set_aside_ability_is_refused_on_the_abilities_api_path(): void {
		Server::tools();
		$ran = false;
		$this->register_third_party( 'compat-gate/aside', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ), true, static function () use ( &$ran ) {
			$ran = true;
			return array( 'ok' => true );
		} );
		Gate::reset();

		$result = wp_get_ability( 'compat-gate/aside' )->execute( array() );
		$this->assertWPError( $result );
		$this->assertFalse( $ran );
	}

	public function test_calls_outside_an_mcp_request_are_not_gated(): void {
		Server::tools();
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-site-info' ) ) );
		Gate::reset();
		Context::set( null );

		$this->assertIsArray( wp_get_ability( 'site-switchboard/get-site-info' )->execute( array() ) );
	}

	public function test_where_the_pre_execute_filter_is_missing_the_before_execute_action_still_refuses(): void {
		Server::tools();
		remove_filter( 'wp_pre_execute_ability', array( \RebelCode\SiteSwitchboard\Safety\ExecutionGate::class, 'pre_execute' ), 1 );
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-site-info' ) ) );
		Gate::reset();

		$this->expectException( \RebelCode\SiteSwitchboard\Safety\GuardException::class );
		wp_get_ability( 'site-switchboard/get-site-info' )->execute( array() );
	}

	public function test_where_the_pre_execute_filter_is_missing_the_client_still_reads_why_a_call_was_refused(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 1 ) );
		list( $server, $session ) = $this->connect();
		remove_filter( 'wp_pre_execute_ability', array( \RebelCode\SiteSwitchboard\Safety\ExecutionGate::class, 'pre_execute' ), 1 );

		$first = $this->call( $server, $session, 'site-switchboard-get-site-info' );
		$this->assertFalse( $this->refused( $first ), (string) wp_json_encode( $first ) );

		$second = $this->call( $server, $session, 'site-switchboard-get-site-info' );
		$this->assertTrue( $this->refused( $second ), (string) wp_json_encode( $second ) );
		$this->assertStringContainsString( 'Too many calls', $this->refusal_text( $second ) );
	}

	public function test_an_earlier_refusal_never_replaces_the_reason_of_another_call(): void {
		Server::tools();
		remove_filter( 'wp_pre_execute_ability', array( \RebelCode\SiteSwitchboard\Safety\ExecutionGate::class, 'pre_execute' ), 1 );
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-site-info' ) ) );
		Gate::reset();
		try {
			wp_get_ability( 'site-switchboard/get-site-info' )->execute( array() );
			$this->fail( 'the call was refused outside the adapter' );
		} catch ( \RebelCode\SiteSwitchboard\Safety\GuardException $e ) {
			$this->assertStringContainsString( 'turned off', $e->getMessage() );
		}

		$other = new \WP_Error( 'site_switchboard_approval_required', 'This change needs approval.', array( 'status' => 403 ) );
		$this->assertSame( $other, apply_filters( 'mcp_adapter_tool_call_result', $other, array(), 'x', null, null ) );
	}
}

class Meta_Stub_Ability extends \WP_Ability {

	/** @var array<string,mixed> */
	private array $stub_meta;

	/**
	 * @param array<string,mixed> $meta
	 */
	public function __construct( string $name, array $meta ) {
		parent::__construct(
			$name,
			array(
				'label'               => $name,
				'description'         => 'Stub',
				'category'            => 'compat-cat',
				'execute_callback'    => static fn() => array(),
				'permission_callback' => '__return_true',
			)
		);
		$this->stub_meta = $meta;
	}

	public function get_meta(): array {
		return $this->stub_meta;
	}
}
