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
		Settings::update( array( 'bridge_public_abilities' => true ) );
		delete_option( Gate::CONNECTIONS_OPTION );
		Gate::reset();
	}

	public function tear_down(): void {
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

		if ( getenv( 'SITE_SWITCHBOARD_LEGACY_ADAPTER' ) && class_exists( 'WooCommerce' ) ) {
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
			$this->assertSame( '0.7.1', $info['version'] );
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

	private function first_run(): void {
		Settings::update( array( 'abilities_baselined' => false, 'known_abilities' => array(), 'held_abilities' => array() ) );
		Gate::reset();
	}

	public function test_first_run_holds_third_party_abilities_that_are_not_read_only(): void {
		$this->register_third_party( 'compat-first/reader', array( 'type' => 'object' ), true );
		$this->register_third_party( 'compat-first/deleter', array( 'type' => 'object' ), false );
		$this->register_third_party( 'compat-first/writer', array( 'type' => 'object' ), false );
		$this->first_run();

		$tools = Server::tools();
		$this->assertContains( 'compat-first/reader', $tools, 'read-only starts enabled' );
		$this->assertNotContains( 'compat-first/deleter', $tools );
		$this->assertNotContains( 'compat-first/writer', $tools );
		$held = Gate::held();
		$this->assertContains( 'compat-first/deleter', $held );
		$this->assertContains( 'compat-first/writer', $held );
		$this->assertNotContains( 'compat-first/reader', $held );
		$this->assertTrue( Settings::get( 'abilities_baselined' ) );

		Gate::reset();
		Server::tools();
		$this->assertContains( 'compat-first/deleter', Gate::held(), 'a second sync keeps them held' );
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

	public function test_a_migration_allowlist_releases_what_the_source_had_enabled_at_first_run(): void {
		$this->register_third_party( 'compat-first/deleter', array( 'type' => 'object' ), false );
		$this->register_third_party( 'compat-first/other', array( 'type' => 'object' ), false );
		$this->first_run();
		update_option( 'easy_mcp_ai_enabled_abilities', array( 'compat-first/deleter' ) );

		$source = new \RebelCode\SiteSwitchboard\Migration\Sources\EasyMcpAi();
		$source->run( $source->plan() );
		Gate::reset();

		$tools = Server::tools();
		$this->assertContains( 'compat-first/deleter', $tools );
		$this->assertNotContains( 'compat-first/other', $tools );
		$this->assertContains( 'compat-first/other', Gate::held() );
		delete_option( 'easy_mcp_ai_enabled_abilities' );
	}

	public function test_core_abilities_are_offered_and_callable(): void {
		$this->register_core_variant( 'core/get-site-info', array( 'public' => true, 'show_in_rest' => true ) );
		$this->register_core_variant( 'core/get-environment-info', array( 'public' => true, 'show_in_rest' => true ) );
		list( $server, $session ) = $this->connect();
		$names                    = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertContains( 'core-get-site-info', $names );
		$this->assertContains( 'core-get-environment-info', $names );

		$response = $this->call( $server, $session, 'core-get-site-info' );
		$this->assertFalse( $this->refused( $response ), wp_json_encode( $response ) );
	}

	public function test_core_abilities_follow_profiles_and_the_gate(): void {
		$this->register_core_variant( 'core/get-site-info', array( 'public' => true, 'show_in_rest' => true ) );
		$this->register_core_variant( 'core/get-environment-info', array( 'public' => true, 'show_in_rest' => true ) );
		list( $server, $session ) = $this->connect();
		$this->assertContains( 'core-get-site-info', array_column( $this->listed( $server, $session ), 'name' ), 'control: both are listed' );

		Settings::update( array( 'disabled_abilities' => array( 'core/get-site-info' ) ) );
		list( $server, $session ) = $this->connect();
		$names                    = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertNotContains( 'core-get-site-info', $names, 'the Tools switch applies' );
		$this->assertContains( 'core-get-environment-info', $names );

		Settings::update( array( 'disabled_abilities' => array(), 'held_abilities' => array( 'core/get-environment-info' ) ) );
		list( $server, $session ) = $this->connect();
		$names                    = array_column( $this->listed( $server, $session ), 'name' );
		$this->assertNotContains( 'core-get-environment-info', $names, 'the Schema Gate hold applies' );
		$this->assertContains( 'core-get-site-info', $names );
	}

	public function test_core_abilities_without_a_public_flag_are_offered_when_core_exposes_them_over_rest(): void {
		$cases = array(
			'core/rest-only'  => array( array( 'show_in_rest' => true ), true ),
			'core/private'    => array( array( 'show_in_rest' => false ), false ),
			'core/opted-out'  => array( array( 'show_in_rest' => true, 'mcp' => array( 'public' => false ) ), false ),
			'core/not-public' => array( array( 'show_in_rest' => true, 'public' => false ), false ),
			'core/not-a-tool' => array( array( 'show_in_rest' => true, 'mcp' => array( 'type' => 'resource' ) ), false ),
			'other/rest-only' => array( array( 'show_in_rest' => true ), false ),
		);
		foreach ( $cases as $name => $case ) {
			$ability = new Meta_Stub_Ability( $name, $case[0] );
			$this->assertSame( $case[1], Server::is_bridgeable( $ability ), $name );
		}
	}

	public function test_a_top_level_public_flag_counts_whichever_adapter_copy_is_loaded(): void {
		$this->register_core_variant( 'other/probe-public-flag', array( 'public' => true ) );
		$this->assertContains( 'other/probe-public-flag', Server::candidate_tools() );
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

	public function test_gate_normalises_schemas_and_sets_aside_in_the_list(): void {
		$this->register_third_party( 'compat-gate/normalised', array( 'type' => 'object', 'properties' => array( 'title' => array( 'type' => 'string', 'required' => true ) ) ), true );
		$this->register_third_party( 'compat-gate/broken', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ), true );
		list( $server, $session ) = $this->connect();

		$tools = $this->listed( $server, $session );
		$names = array_column( $tools, 'name' );
		$this->assertNotContains( 'compat-gate-broken', $names );
		$this->assertContains( 'site-switchboard-get-site-info', $names );
		$this->assertContains( 'compat-gate-normalised', $names );

		$schema = $tools[ array_search( 'compat-gate-normalised', $names, true ) ]['inputSchema'];
		$this->assertSame( array( 'title' ), $schema['required'] );
		$this->assertArrayNotHasKey( 'required', $schema['properties']['title'] );
	}

	public function test_a_held_tool_is_absent_from_the_list(): void {
		Server::tools();
		$this->register_third_party( 'compat-gate/late', array( 'type' => 'object' ), true );
		Gate::reset();
		list( $server, $session ) = $this->connect();

		$this->assertContains( 'compat-gate/late', Gate::held() );
		$this->assertNotContains( 'compat-gate-late', array_column( $this->listed( $server, $session ), 'name' ) );
	}

	public function test_an_enabled_tool_is_in_the_list(): void {
		Server::tools();
		$this->register_third_party( 'compat-gate/late', array( 'type' => 'object' ), true );
		Gate::reset();
		Server::tools();
		Settings::update( array( 'held_abilities' => array() ) );
		Gate::reset();
		list( $server, $session ) = $this->connect();

		$this->assertContains( 'compat-gate-late', array_column( $this->listed( $server, $session ), 'name' ) );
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
		Settings::update( array( 'calls_per_minute' => 2 ) );
		list( $server, $session ) = $this->connect();

		$this->assertFalse( $this->refused( $this->call( $server, $session, 'site-switchboard-get-site-info' ) ) );
		$this->assertFalse( $this->refused( $this->call( $server, $session, 'site-switchboard-get-site-info' ) ) );
		$third = $this->call( $server, $session, 'site-switchboard-get-site-info' );
		$this->assertTrue( $this->refused( $third ), wp_json_encode( $third ) );
		$this->assertStringContainsString( 'Too many calls', $this->refusal_text( $third ) );
	}

	public function test_a_third_party_write_waits_for_approval_instead_of_running(): void {
		$ran = false;
		$this->register_third_party(
			'compat-gate/wipe',
			array( 'type' => 'object' ),
			false,
			static function () use ( &$ran ) {
				$ran = true;
				return array( 'ok' => true );
			}
		);
		list( $server, $session ) = $this->connect();

		$response = $this->call( $server, $session, 'compat-gate-wipe' );
		$this->assertTrue( $this->refused( $response ), wp_json_encode( $response ) );
		$this->assertFalse( $ran, 'the bridged write did not run' );
		$this->assertSame( 1, $this->count_rows( 'approvals', "ability = 'compat-gate/wipe'" ) );
		Context::set( null );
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

	public function test_the_forbidden_write_does_run_when_nothing_forbids_it(): void {
		$this->register_third_party(
			'compat-gate/shape-wipe',
			array( 'type' => 'object' ),
			false,
			function () {
				$this->wipe_ran = true;
				return array( 'ok' => true );
			}
		);
		$this->trust_all();
		// Both calls come over the same connection, as an MCP client's would: an approval binds to the credential.
		$expires                     = time() + HOUR_IN_SECONDS;
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->admin_id, $expires, 'logged_in', \WP_Session_Tokens::get_instance( $this->admin_id )->create( $expires ) );
		try {
			list( $server, $session ) = $this->connect();
			$this->raw_post( $server, $session, $this->write_call() );
			$this->assertFalse( $this->wipe_ran, 'a destructive bridged write asks even in a trusted run' );

			global $wpdb;
			$approval = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ability = %s AND status = %s', \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ), 'compat-gate/shape-wipe', 'pending' ) );
			$this->assertTrue( \RebelCode\SiteSwitchboard\Safety\Guard::decide( $approval, 'approved', $this->admin_id ) );
			$response = $this->raw_post( $server, $session, $this->write_call() );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}

		$this->assertTrue( $this->wipe_ran, wp_json_encode( $response ) . ' control: the same call succeeds without a profile once approved' );
	}

	public function test_a_disabled_ability_is_refused_on_the_abilities_api_path(): void {
		Server::tools();
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-site-info' ) ) );
		Gate::reset();

		$result = wp_get_ability( 'site-switchboard/get-site-info' )->execute( array() );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_forbidden', $result->get_error_code() );
	}

	public function test_a_held_ability_is_refused_on_the_abilities_api_path(): void {
		Server::tools();
		$ran = false;
		$this->register_third_party( 'compat-gate/held', array( 'type' => 'object' ), true, static function () use ( &$ran ) {
			$ran = true;
			return array( 'ok' => true );
		} );
		Gate::reset();
		Server::tools();
		$this->assertContains( 'compat-gate/held', Gate::held() );

		$result = wp_get_ability( 'compat-gate/held' )->execute( array() );
		$this->assertWPError( $result );
		$this->assertFalse( $ran );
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
