<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\ToolsScreen;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;
use RebelCode\SiteSwitchboard\ToolGate\SchemaNormalizer;
use RebelCode\SiteSwitchboard\ToolGate\SiteHealth;

class Test_Tool_Gate extends TestCase {

	/** @var array<int,string> */
	private array $registered = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		Settings::update( array( 'bridge_public_abilities' => true ) );
		delete_option( Gate::CONNECTIONS_OPTION );
		delete_option( Gate::LOGGED_OPTION );
		Gate::reset();
	}

	public function tear_down(): void {
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->registered = array();
		Gate::reset();
		parent::tear_down();
	}

	private function register_third_party( string $name, array $input = array( 'type' => 'object' ), ?array $output = null ): void {
		if ( wp_has_ability( $name ) ) {
			return;
		}
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'gate-cat' ) ) {
				wp_register_ability_category( 'gate-cat', array( 'label' => 'Gate tests', 'description' => 'Test' ) );
			}
			$args = array(
				'label'               => 'Tool ' . $name,
				'description'         => 'Gate test ability',
				'category'            => 'gate-cat',
				'input_schema'        => $input,
				'execute_callback'    => static fn() => array( 'ok' => true ),
				'permission_callback' => '__return_true',
				'meta'                => array(
					'annotations' => array( 'readonly' => true ),
					'mcp'         => array( 'public' => true, 'type' => 'tool' ),
				),
			);
			if ( null !== $output ) {
				$args['output_schema'] = $output;
			}
			\RebelCode\SiteSwitchboard\Abilities\Support::claim( wp_register_ability( $name, $args ) );
			$this->registered[] = $name;
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	private function baseline(): void {
		Server::tools();
		Gate::reset();
	}

	public function test_normalizer_repairs_common_schema_mistakes(): void {
		$result = SchemaNormalizer::normalize(
			array(
				'properties' => array(
					'a' => array( 'type' => 'string', 'required' => true ),
					'b' => array( 'type' => 'array', 'items' => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ) ),
					'c' => array( 'type' => 'number', 'minimum' => '3', 'exclusiveMinimum' => true ),
				),
			)
		);

		$this->assertSame( array(), $result['errors'] );
		$schema = $result['schema'];
		$this->assertSame( 'object', $schema['type'] );
		$this->assertSame( array( 'a' ), $schema['required'] );
		$this->assertArrayNotHasKey( 'required', $schema['properties']['a'] );
		$this->assertArrayNotHasKey( 'items', $schema['properties']['b'] );
		$this->assertCount( 2, $schema['properties']['b']['prefixItems'] );
		$this->assertSame( 3, $schema['properties']['c']['exclusiveMinimum'] );
		$this->assertArrayNotHasKey( 'minimum', $schema['properties']['c'] );
	}

	public function test_normalizer_empty_properties_list_encodes_as_object(): void {
		$result = SchemaNormalizer::normalize( array( 'type' => 'object', 'properties' => array() ) );
		$this->assertSame( array(), $result['errors'] );
		$this->assertStringContainsString( '"properties":{}', wp_json_encode( SchemaNormalizer::to_wire( $result['schema'] ) ) );
	}

	public function test_normalizer_flags_unfixable_schemas(): void {
		foreach (
			array(
				'bad type'     => array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ),
				'bad enum'     => array( 'type' => 'object', 'properties' => array( 'a' => array( 'enum' => 'x' ) ) ),
				'external ref' => array( 'type' => 'object', 'properties' => array( 'a' => array( '$ref' => 'http://example.com/s.json' ) ) ),
				'bad pattern'  => array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'string', 'pattern' => '(' ) ) ),
				'list schema'  => array( array( 'type' => 'string' ) ),
				'bad required' => array( 'type' => 'object', 'required' => 'title' ),
			) as $label => $schema
		) {
			$this->assertNotEmpty( SchemaNormalizer::normalize( $schema )['errors'], $label );
		}
	}

	public function test_normalizer_union_flattening_is_opt_in(): void {
		$schema = array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => array( 'string', 'null' ) ) ) );
		$this->assertSame( array( 'string', 'null' ), SchemaNormalizer::normalize( $schema )['schema']['properties']['a']['type'] );

		$flat = SchemaNormalizer::normalize( $schema, true )['schema']['properties']['a'];
		$this->assertSame( 'string', $flat['type'] );
		$this->assertTrue( $flat['nullable'] );
	}

	public function test_a_malformed_third_party_ability_is_set_aside_and_the_rest_still_list(): void {
		$this->register_third_party( 'gate-bad/broken', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ) );
		$this->register_third_party( 'gate-bad/fine', array( 'type' => 'object', 'properties' => array( 'q' => array( 'type' => 'string' ) ) ) );
		$this->baseline();

		$tools = Server::tools();
		$this->assertNotContains( 'gate-bad/broken', $tools );
		$this->assertContains( 'gate-bad/fine', $tools );
		$this->assertContains( 'site-switchboard/get-site-info', $tools );

		$set_aside = Gate::evaluate( Server::candidate_tools() )['quarantined'];
		$this->assertArrayHasKey( 'gate-bad/broken', $set_aside );
		$this->assertStringContainsString( 'type', $set_aside['gate-bad/broken'] );
	}

	public function test_a_malformed_output_schema_also_sets_the_tool_aside(): void {
		$this->register_third_party( 'gate-out/broken', array( 'type' => 'object' ), array( 'type' => 'object', 'properties' => array( 'a' => array( 'enum' => 'x' ) ) ) );
		$this->baseline();

		$this->assertNotContains( 'gate-out/broken', Server::tools() );
		$this->assertStringContainsString( 'Output schema', Gate::evaluate( array( 'gate-out/broken' ) )['quarantined']['gate-out/broken'] );
	}

	public function test_set_aside_is_audited_once_per_reason(): void {
		$this->register_third_party( 'gate-audit/broken', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ) );
		$this->baseline();

		$set_aside = Gate::evaluate( Server::candidate_tools() )['quarantined'];
		Gate::log_quarantine( $set_aside );
		Gate::log_quarantine( $set_aside );

		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'tool_set_aside'" ) );
	}

	public function test_set_aside_tools_show_on_the_tools_screen_with_a_reason(): void {
		$this->register_third_party( 'gate-ui/broken', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ) );
		$this->baseline();

		ob_start();
		ToolsScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Set aside', $html );
		$this->assertStringContainsString( 'gate-ui/broken', $html );
		$this->assertStringContainsString( 'not a valid JSON Schema type', $html );
		$this->assertStringNotContainsString( 'value="gate-ui/broken"', $html );
	}

	public function test_read_only_abilities_present_at_first_run_are_not_held(): void {
		$this->register_third_party( 'gate-old/existing' );
		Server::tools();
		Gate::reset();

		$this->assertContains( 'gate-old/existing', Server::tools() );
		$this->assertNotContains( 'gate-old/existing', Gate::held() );
		foreach ( Gate::held() as $name ) {
			$this->assertFalse( \RebelCode\SiteSwitchboard\Abilities\Catalog::is_readonly( $name ), $name . ' is held only because it is not read-only' );
		}
	}

	public function test_a_new_third_party_ability_is_held_until_enabled(): void {
		$this->baseline();
		$this->register_third_party( 'gate-new/arrival' );

		$this->assertNotContains( 'gate-new/arrival', Server::tools() );
		$this->assertContains( 'gate-new/arrival', Gate::held() );
		$this->assertContains( 'gate-new/arrival', Server::candidate_tools() );

		$_POST['enabled']      = array_merge( Server::tools(), array( 'gate-new/arrival' ) );
		$_POST['_wpnonce']     = wp_create_nonce( Actions::SAVE_TOOLS );
		$_REQUEST['_wpnonce']  = $_POST['_wpnonce'];
		add_filter( 'wp_redirect', static function () {
			throw new \RuntimeException( 'redirected' );
		} );
		try {
			Actions::handle_save_tools();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		Gate::reset();
		$this->assertNotContains( 'gate-new/arrival', Gate::held() );
		$this->assertContains( 'gate-new/arrival', Server::tools() );
	}

	public function test_our_own_abilities_are_never_held(): void {
		$this->baseline();
		$this->assertSame( array(), array_filter( Gate::held(), static fn( $n ) => 0 === strpos( $n, 'site-switchboard/' ) ) );
	}

	public function test_held_and_known_entries_for_removed_abilities_are_dropped(): void {
		$this->baseline();
		Settings::update(
			array(
				'known_abilities' => array( 'gone-plugin/thing' ),
				'held_abilities'  => array( 'gone-plugin/thing' ),
			)
		);
		Server::tools();

		$this->assertNotContains( 'gone-plugin/thing', Settings::get( 'known_abilities' ) );
		$this->assertNotContains( 'gone-plugin/thing', Settings::get( 'held_abilities' ) );
	}

	public function test_fingerprint_changes_when_a_tool_toggles(): void {
		$this->register_third_party( 'gate-fp/one' );
		$this->baseline();

		$before = Gate::current_fingerprint();
		$this->assertSame( $before, Gate::current_fingerprint() );

		Settings::update( array( 'disabled_abilities' => array( 'gate-fp/one' ) ) );
		Gate::reset();
		$off = Gate::current_fingerprint();
		$this->assertNotSame( $before, $off );

		Settings::update( array( 'disabled_abilities' => array() ) );
		Gate::reset();
		$this->assertSame( $before, Gate::current_fingerprint() );
	}

	/**
	 * Opens a connection and returns its session id and the tool names listed.
	 *
	 * @return array{0:string,1:array<int,string>}
	 */
	private function connect_and_list( string $session = '' ): array {
		$server  = $this->fresh_rest_server();
		$session = '' === $session ? $this->mcp_session( $server ) : $session;
		$this->assertNotSame( '', $session );
		$list = $this->mcp_rpc( $server, 'tools/list', array(), $session );
		return array( $session, array_column( $list['data']['result']['tools'] ?? array(), 'name' ) );
	}

	public function test_tools_list_records_the_fingerprint_each_connection_received(): void {
		$this->register_third_party( 'gate-list/one' );
		$this->baseline();

		list( $session, $names ) = $this->connect_and_list();
		$this->assertContains( 'gate-list-one', $names );
		$this->assertContains( 'site-switchboard-get-site-info', $names );

		$connections = Gate::connections();
		$this->assertArrayHasKey( $session, $connections );
		$this->assertSame( Gate::current_fingerprint(), $connections[ $session ]['fingerprint'] );
		$this->assertSame( array(), Gate::stale_connections() );

		Settings::update( array( 'disabled_abilities' => array( 'gate-list/one' ) ) );
		Gate::reset();

		$this->assertArrayHasKey( $session, Gate::stale_connections() );
		Context::set( new Context( $session, 'app-password', $this->admin_id ) );
		$this->assertTrue( Gate::session_is_stale() );
		$info = wp_get_ability( 'site-switchboard/get-site-info' )->execute( array() );
		$this->assertArrayHasKey( 'tool_list_notice', $info );
		$this->assertStringContainsString( 'refresh its tool list', $info['tool_list_notice'] );

		list( , $names ) = $this->connect_and_list( $session );
		$this->assertNotContains( 'gate-list-one', $names );
		$this->assertArrayNotHasKey( $session, Gate::stale_connections() );
	}

	public function test_a_connection_on_a_narrower_profile_is_not_reported_as_stale(): void {
		$this->register_third_party( 'gate-profile/one' );
		$this->baseline();
		$profile = Repository::get( Repository::create( array( 'preset' => 'read-only', 'name' => 'Reader' ) ) );
		Profiles::activate( $profile );
		list( $session, $names ) = $this->connect_and_list();
		Profiles::deactivate();

		$this->assertNotContains( 'site-switchboard-create-post', $names, 'control: the profile narrowed the list' );
		$this->assertNotSame( Gate::current_fingerprint(), Gate::connections()[ $session ]['fingerprint'], 'control: it differs from the list an unprofiled viewer gets' );
		$this->assertSame( array(), Gate::stale_connections() );

		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-site-info' ) ) );
		Gate::reset();
		$this->assertArrayHasKey( $session, Gate::stale_connections(), 'a real change still shows' );
	}

	public function test_stale_notice_shows_on_the_tools_screen(): void {
		$this->register_third_party( 'gate-notice/one' );
		$this->baseline();
		$this->connect_and_list();
		Settings::update( array( 'disabled_abilities' => array( 'gate-notice/one' ) ) );
		Gate::reset();

		ob_start();
		ToolsScreen::render();
		$this->assertStringContainsString( 'may still be using the old tool list', (string) ob_get_clean() );
	}

	public function test_tools_list_drops_a_tool_that_became_held_after_registration(): void {
		$this->register_third_party( 'gate-held/late' );
		$this->baseline();
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );

		$this->assertContains( 'gate-held-late', array_column( $this->mcp_rpc( $server, 'tools/list', array(), $session )['data']['result']['tools'], 'name' ) );

		// The server registered its tools earlier in the request; holding the
		// ability now must still keep it out of the answer.
		Settings::update( array( 'held_abilities' => array( 'gate-held/late' ) ) );
		Gate::reset();
		$names = array_column( $this->mcp_rpc( $server, 'tools/list', array(), $session )['data']['result']['tools'], 'name' );

		$this->assertNotContains( 'gate-held-late', $names );
		$this->assertContains( 'site-switchboard-get-site-info', $names );
	}

	public function test_budget_warns_when_the_list_is_too_large(): void {
		$this->baseline();
		$small = Gate::budget( Server::tools() );
		$this->assertFalse( $small['over'] );
		$this->assertGreaterThan( 0, $small['tokens'] );

		Settings::update( array( 'tool_token_budget' => 10 ) );
		$over = Gate::budget( Server::tools() );
		$this->assertTrue( $over['over'] );
		$this->assertNotEmpty( $over['heaviest'] );

		ob_start();
		ToolsScreen::render();
		$this->assertStringContainsString( 'over the 10 budget', (string) ob_get_clean() );

		Settings::update( array( 'tool_token_budget' => 0 ) );
		$this->assertFalse( Gate::budget( Server::tools() )['over'] );
	}

	public function test_measuring_the_budget_never_changes_the_active_profile(): void {
		$id      = Repository::create( array( 'name' => 'Reader', 'preset' => 'read-only', 'approval_mode' => 'ask', 'user_id' => $this->admin_id ) );
		$active  = Repository::get( Repository::create( array( 'name' => 'Active', 'preset' => 'seo', 'approval_mode' => 'ask', 'user_id' => $this->admin_id ) ) );
		Profiles::activate( $active );

		Gate::exposed_budget();
		$this->assertSame( $active['id'], Profiles::active_id() );

		$throw = static function () {
			throw new \RuntimeException( 'settings unavailable' );
		};
		add_filter( 'pre_option_' . Settings::OPTION, $throw );
		try {
			Gate::exposed_budget();
			$this->fail( 'the exception should reach the caller' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'settings unavailable', $e->getMessage() );
		}
		remove_filter( 'pre_option_' . Settings::OPTION, $throw );
		$this->assertSame( $active['id'], Profiles::active_id(), 'a failure mid-measurement leaves the active profile alone' );
		$this->assertNotSame( 0, $id );
	}

	public function test_site_health_reports_set_aside_and_held_tools(): void {
		$this->baseline();
		$this->trust_third_party_abilities();
		Settings::update( array( 'tool_token_budget' => 0 ) );
		$this->assertSame( 'good', SiteHealth::test()['status'] );

		$this->register_third_party( 'gate-health/broken', array( 'type' => 'object', 'properties' => array( 'a' => array( 'type' => 'strng' ) ) ) );
		$result = SiteHealth::test();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'gate-health/broken', $result['description'] );

		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		$this->assertArrayHasKey( 'site_switchboard_tool_list', $tests['direct'] );
	}
}
