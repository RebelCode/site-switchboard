<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Connect\Page;
use RebelCode\SiteSwitchboard\Admin\Screens\MigrateScreen;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Doctor\Checks;
use RebelCode\SiteSwitchboard\Doctor\Doctor;
use RebelCode\SiteSwitchboard\Doctor\WellKnownConflicts;

class Test_WellKnown_Conflicts extends TestCase {

	private string $original_active = '';

	public function set_up(): void {
		parent::set_up();
		delete_option( WellKnownConflicts::OPTION );
		delete_option( Doctor::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->original_active = wp_json_encode( get_option( 'active_plugins', array() ) );
	}

	public function tear_down(): void {
		update_option( 'active_plugins', json_decode( $this->original_active, true ) );
		delete_option( WellKnownConflicts::OPTION );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function render( callable $screen ): string {
		ob_start();
		$screen();
		return (string) ob_get_clean();
	}

	public function test_a_route_outside_our_namespace_is_a_conflict(): void {
		$this->assertTrue( WellKnownConflicts::routes_conflict( array( '/mcp/.well-known/oauth-authorization-server' => array() ) ) );
		$this->assertTrue( WellKnownConflicts::routes_conflict( array( '/other/v1/oauth-protected-resource' => array() ) ) );
		$this->assertFalse( WellKnownConflicts::routes_conflict( array( '/' . Endpoints::REST_NAMESPACE . '/oauth/authorization-server' => array(), '/wp/v2/posts' => array() ) ) );
		$this->assertFalse( WellKnownConflicts::routes_conflict( array() ), 'control: no routes, no conflict' );
	}

	public function test_a_rewrite_rule_that_is_not_ours_is_a_conflict(): void {
		$this->assertTrue( WellKnownConflicts::rules_conflict( array( '^\.well-known/oauth-authorization-server/?$' => 'index.php?other=1' ) ) );
		$this->assertFalse( WellKnownConflicts::rules_conflict( array( '^\.well-known/oauth-authorization-server(/.*)?/?$' => 'index.php?site_switchboard_well_known=asm' ) ) );
		$this->assertFalse( WellKnownConflicts::rules_conflict( array( '^category/(.+)/?$' => 'index.php?category_name=$matches[1]' ) ) );
	}

	public function test_a_json_document_that_is_not_ours_is_foreign(): void {
		$ours = array( 'json' => array( 'issuer' => Endpoints::issuer() ) );
		$this->assertFalse( WellKnownConflicts::foreign_json( array( 'server' => $ours ) ) );
		$this->assertTrue( WellKnownConflicts::foreign_json( array( 'server' => array( 'json' => array( 'issuer' => 'https://example.test/wp-json/mcp/v1' ) ) ) ) );
		$this->assertTrue( WellKnownConflicts::foreign_json( array( 'resource' => array( 'json' => array( 'resource' => 'https://example.test/wp-json/mcp/v1/mcp' ) ) ) ) );
		$this->assertFalse( WellKnownConflicts::foreign_json( array( 'server' => array( 'json' => null ), 'resource' => array( 'json' => array( 'x' => 1 ) ) ) ) );
	}

	public function test_nothing_is_reported_on_a_clean_site(): void {
		$this->assertSame( array(), WellKnownConflicts::detected() );
		$this->assertStringNotContainsString( 'before connecting OAuth clients', $this->render( array( Page::class, 'render' ) ) );
	}

	public function test_a_hook_serving_well_known_from_another_active_plugin_is_attributed(): void {
		$dir = WP_PLUGIN_DIR . '/wk-stub-plugin';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/wk-stub-plugin.php', "<?php\n/*\nPlugin Name: Wk Stub Plugin\n*/\nclass Wk_Stub_Plugin_Server { public function handle_well_known() {} }\n" );
		require_once $dir . '/wk-stub-plugin.php';

		try {
			$this->assertSame( array(), WellKnownConflicts::detected(), 'control: not active, not reported' );

			update_option( 'active_plugins', array( 'wk-stub-plugin/wk-stub-plugin.php' ) );
			$hook = array( new \Wk_Stub_Plugin_Server(), 'handle_well_known' );
			add_action( 'init', $hook, 0 );
			$this->assertSame( array( 'wk-stub-plugin/wk-stub-plugin.php' => 'Wk Stub Plugin' ), WellKnownConflicts::detected() );

			remove_action( 'init', $hook, 0 );
			$this->assertSame( array(), WellKnownConflicts::detected(), 'control: hook gone, clear again' );
		} finally {
			unlink( $dir . '/wk-stub-plugin.php' );
			rmdir( $dir );
		}
	}

	public function test_a_rest_route_serving_well_known_is_found_and_blamed_on_the_active_source(): void {
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		$this->assertSame( array(), WellKnownConflicts::detected(), 'control' );

		$route = static function () {
			register_rest_route( 'mcp', '/.well-known/oauth-authorization-server', array( 'methods' => 'GET', 'callback' => '__return_true', 'permission_callback' => '__return_true' ) );
		};
		add_action( 'rest_api_init', $route );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		$detected = WellKnownConflicts::detected();

		// The adapter adds its routes to the first server of a process only, so a later test needs one that has them.
		remove_action( 'rest_api_init', $route );
		$this->fresh_rest_server();
		$this->assertSame( array( 'easy-mcp-ai/easy-mcp-ai.php' => 'Easy MCP AI' ), $detected );
	}

	public function test_a_loopback_that_returns_another_servers_document_is_remembered_and_warns(): void {
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		$this->mock_wellknown( 'https://example.test/wp-json/mcp/v1' );

		$wellknown = Checks::wellknown_live( false, '/%postname%/' );
		$this->assertSame( 'warn', $wellknown['status'] );
		$this->assertStringContainsString( 'Easy MCP AI', $wellknown['message'] );
		$this->assertStringContainsString( 'Application Passwords work meanwhile', $wellknown['message'] );
		$this->assertSame( 1, (int) get_option( WellKnownConflicts::OPTION ) );
	}

	public function test_our_own_documents_do_not_warn_and_clear_the_flag(): void {
		update_option( WellKnownConflicts::OPTION, 1 );
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		$this->mock_wellknown( Endpoints::issuer(), Endpoints::resource() );

		$wellknown = Checks::wellknown_live( false, '/%postname%/' );
		$this->assertSame( 'pass', $wellknown['status'] );
		$this->assertSame( 0, (int) get_option( WellKnownConflicts::OPTION ) );
		$this->assertSame( array(), WellKnownConflicts::detected() );
	}

	public function test_connect_page_warns_without_any_http_call_and_has_no_deactivate_button(): void {
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		WellKnownConflicts::remember( true );

		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$html = $this->render( array( Page::class, 'render' ) );

		$this->assertSame( 0, $calls );
		$this->assertStringContainsString( 'Deactivate Easy MCP AI before connecting OAuth clients; Application Passwords work meanwhile.', $html );
		$this->assertStringNotContainsString( 'site_switchboard_deactivate_source', $html );
	}

	public function test_migrate_screen_warns_and_offers_the_deactivate_button(): void {
		$this->grant_network_power();
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		WellKnownConflicts::remember( true );

		$html = $this->render( array( MigrateScreen::class, 'render' ) );
		$this->assertStringContainsString( 'Deactivate Easy MCP AI before connecting OAuth clients; Application Passwords work meanwhile.', $html );
		$this->assertStringContainsString( 'site-switchboard-wk-conflict', $html );
		$this->assertGreaterThanOrEqual( 2, substr_count( $html, 'site_switchboard_deactivate_source' ), 'one button beside the warning, one in the migration card' );
	}

	public function test_an_editor_never_sees_the_deactivate_button(): void {
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		WellKnownConflicts::remember( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$html = $this->render( static fn() => WellKnownConflicts::render_notice( true ) );
		$this->assertStringContainsString( 'before connecting OAuth clients', $html );
		$this->assertStringNotContainsString( 'site_switchboard_deactivate_source', $html );
	}

	private function mock_wellknown( string $issuer, string $resource = '' ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $issuer, $resource ) {
				if ( false === strpos( rawurldecode( $url ), '.well-known' ) ) {
					return $pre;
				}
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'issuer' => $issuer, 'resource' => '' !== $resource ? $resource : $issuer ) ),
					'response' => array( 'code' => 200, 'message' => '' ),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}
}
