<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

class Test_App_Passwords extends TestCase {

	/** @var array<string,mixed> */
	private array $server_backup = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		BearerAuth::reset();
		$this->server_backup = $_SERVER;
		if ( is_multisite() ) {
			// On a network the plugin only issues Application Passwords while network-active.
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( SITE_SWITCHBOARD_FILE ) => time() ) );
		}
	}

	public function tear_down(): void {
		$_SERVER = $this->server_backup;
		$_GET    = array();
		$_POST   = array();
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$GLOBALS['wp_rest_application_password_status'] = null;
		BearerAuth::reset();
		parent::tear_down();
	}

	/**
	 * Authenticate the way WordPress does for an Application Password request
	 * to $path, and set the current user from the result.
	 */
	private function sign_in_with_app_password( string $password, string $path ): int {
		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $this->admin_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = $path;
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$user_id = (int) apply_filters( 'determine_current_user', false );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function connect_page_password(): array {
		$created = AppPassword::create( wp_create_nonce( AppPassword::NONCE ) );
		$this->assertIsArray( $created );
		return $created;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function mcp( \WP_REST_Server $server, string $method, array $params = array(), string $session = '' ): array {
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
			'headers' => $response->get_headers(),
			'data'    => json_decode( (string) wp_json_encode( $response->get_data() ), true ),
		);
	}

	public function test_our_abilities_are_not_reachable_through_the_abilities_rest_api(): void {
		$server = rest_get_server();
		$this->assertSame( 404, $server->dispatch( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/site-switchboard/get-site-info' ) )->get_status() );

		$run = new \WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/site-switchboard/update-post/run' );
		$run->set_header( 'Content-Type', 'application/json' );
		$run->set_body( wp_json_encode( array( 'input' => array( 'post_id' => 1, 'title' => 'x' ) ) ) );
		$this->assertSame( 404, $server->dispatch( $run )->get_status() );

		$names = wp_list_pluck( (array) $server->dispatch( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) )->get_data(), 'name' );
		$this->assertEmpty( preg_grep( '#^site-switchboard/#', $names ) );
	}

	public function test_tools_list_and_call_still_work_over_mcp(): void {
		update_option( 'blogname', 'Hidden From REST' );
		$server  = $this->fresh_rest_server();
		$init    = $this->mcp( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$session = (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
		$this->assertNotSame( '', $session );

		$list  = $this->mcp( $server, 'tools/list', array(), $session );
		$names = array_column( $list['data']['result']['tools'] ?? array(), 'name' );
		$this->assertContains( 'site-switchboard-get-site-info', $names );
		$this->assertContains( 'site-switchboard-update-post', $names );

		$post_id = self::factory()->post->create( array( 'post_title' => 'Draft', 'post_status' => 'draft' ) );
		$info    = $this->mcp( $server, 'tools/call', array( 'name' => 'site-switchboard-get-site-info', 'arguments' => new \stdClass() ), $session );
		$this->assertArrayNotHasKey( 'error', $info['data'] );
		$this->assertStringContainsString( 'Hidden From REST', (string) wp_json_encode( $info['data']['result'] ) );

		$write = $this->mcp( $server, 'tools/call', array( 'name' => 'site-switchboard-update-post', 'arguments' => array( 'post_id' => $post_id, 'title' => 'Via MCP' ) ), $session );
		$this->assertEmpty( $write['data']['result']['isError'] ?? false, (string) wp_json_encode( $write['data'] ) );
		$this->assertSame( 'Via MCP', get_post( $post_id )->post_title );
		$this->assertSame( 1, $this->count_rows( 'changes' ) );
	}

	public function test_connect_page_password_only_works_on_the_mcp_route(): void {
		$created = $this->connect_page_password();
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' ), 'control: it signs in on the MCP route' );
		$this->assertSame( array( rest_get_authenticated_app_password() ), AppPasswordAuth::recorded( $this->admin_id ) );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/users/me' ) );
		$this->assertSame( 403, $response->get_status(), 'a request signed in on the MCP route still cannot dispatch elsewhere' );
		$this->assertSame( 'site_switchboard_app_password_scope', $response->get_data()['code'] );
		$this->assertSame( 403, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) )->get_status() );
		$this->assertNull( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) ) );

		$this->assertSame( 0, $this->sign_in_with_app_password( $created['password'], '/wp-json/wp/v2/users/me' ), 'it does not sign in anywhere else' );
		$this->assertWPError( $GLOBALS['wp_rest_application_password_status'] );
		$this->assertSame( 'site_switchboard_app_password_scope', $GLOBALS['wp_rest_application_password_status']->get_error_code() );
	}

	public function test_our_password_signs_in_nowhere_else_that_accepts_application_passwords(): void {
		$created = $this->connect_page_password();
		$login   = get_userdata( $this->admin_id )->user_login;
		foreach ( array( '/wp-admin/admin-ajax.php', '/xmlrpc.php', '/wp-login.php', '/?feed=rss2', '/wp-json/wp/v2/posts' ) as $path ) {
			$_SERVER['REQUEST_URI'] = $path;
			$result                 = wp_authenticate_application_password( null, $login, $created['password'] );
			$this->assertWPError( $result, $path );
			$this->assertSame( 'site_switchboard_app_password_scope', $result->get_error_code(), $path );
		}
		$_SERVER['REQUEST_URI'] = '/wp-json/site-switchboard/mcp';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate_application_password( null, $login, $created['password'] ), 'control: the MCP route' );

		list( $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
		$this->assertInstanceOf( \WP_User::class, wp_authenticate_application_password( null, $login, $own ), 'a password the user made is left alone' );
	}

	public function test_our_password_is_refused_on_a_case_variant_of_the_route(): void {
		$created = $this->connect_page_password();
		foreach ( array( '/wp-json/SITE-SWITCHBOARD/mcp', '/wp-json/site-switchboard/MCP' ) as $path ) {
			$this->assertSame( 0, $this->sign_in_with_app_password( $created['password'], $path ), $path );
			$this->assertFalse( AppPasswordAuth::ceiling_active(), $path );
		}
		// WordPress decodes the path before routing, so this is the route itself, under its profile.
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/%6Dcp' ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
	}

	public function test_a_users_own_password_on_an_encoded_route_gets_the_ceiling(): void {
		list( $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $own, '/wp-json/site-switchboard/%6Dcp' ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
	}

	public function test_an_application_password_that_reaches_the_mcp_route_without_the_ceiling_is_refused(): void {
		list( $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		// A path this plugin does not recognise as the MCP route, while WordPress still dispatches there.
		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $own, '/wp-json/some/other/route' ) );
		$this->assertFalse( AppPasswordAuth::ceiling_active(), 'precondition: no ceiling' );

		$blocked = AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 401, $blocked->get_error_data()['status'] );
		$this->assertWPError( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/Site-Switchboard/MCP' ) ) );

		$this->sign_in_with_app_password( $own, '/wp-json/site-switchboard/mcp' );
		$this->assertNull( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) ), 'control: with the ceiling on it passes' );
	}

	public function test_rest_read_dispatches_internally_under_our_password_but_external_requests_stay_refused(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Readable' ) );
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );

		$result = \RebelCode\SiteSwitchboard\Abilities\RestRead::read( array( 'route' => '/wp/v2/posts/' . $post_id, 'params' => array( '_fields' => 'id,title' ) ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 200, $result['status'] );
		$this->assertSame( $post_id, $result['data']['id'] );

		$external = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( 403, $external->get_status() );
		$this->assertSame( 'site_switchboard_app_password_scope', $external->get_data()['code'] );
	}

	public function test_a_request_dispatched_from_inside_a_rest_read_route_is_still_refused(): void {
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Untouched' ) );
		$nested  = array();
		$probe   = static function ( $response, $handler, $request ) use ( &$nested, $post_id ) {
			if ( '/wp/v2/types' === $request->get_route() && empty( $nested ) ) {
				$write = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
				$write->set_param( 'title', 'Changed' );
				$nested['post'] = rest_do_request( $write )->get_status();
				$nested['get']  = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_status();
			}
			return $response;
		};
		add_filter( 'rest_request_before_callbacks', $probe, 10, 3 );
		$result = \RebelCode\SiteSwitchboard\Abilities\RestRead::read( array( 'route' => '/wp/v2/types' ) );
		remove_filter( 'rest_request_before_callbacks', $probe, 10 );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'post' => 403, 'get' => 403 ), $nested );
		$this->assertSame( 'Untouched', get_post( $post_id )->post_title );
	}

	public function test_the_rest_read_exemption_ends_with_the_call_even_when_it_throws(): void {
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' );
		$throw = static function () {
			throw new \RuntimeException( 'boom' );
		};
		add_filter( 'rest_request_before_callbacks', $throw );
		try {
			\RebelCode\SiteSwitchboard\Abilities\RestRead::read( array( 'route' => '/wp/v2/types' ) );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		remove_filter( 'rest_request_before_callbacks', $throw );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Abilities\RestRead::is_own_dispatch( new \WP_REST_Request( 'GET', '/wp/v2/types' ) ) );
		$this->assertSame( 403, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_status() );
	}

	public function test_tools_list_under_an_editor_ceiling_leaves_out_tools_the_ceiling_refuses(): void {
		$created = $this->connect_page_password();
		$this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' );
		$this->assertSame( 'editor', \RebelCode\SiteSwitchboard\Auth\RoleCeiling::active_role() );

		$server  = $this->fresh_rest_server();
		$init    = $this->mcp( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$session = (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
		$names   = array_column( $this->mcp( $server, 'tools/list', array(), $session )['data']['result']['tools'] ?? array(), 'name' );
		$this->assertContains( 'site-switchboard-get-site-info', $names );
		$this->assertContains( 'site-switchboard-update-post', $names );
		$this->assertNotContains( 'site-switchboard-get-site-health', $names );
		$this->assertNotContains( 'site-switchboard-list-menus', $names );
	}

	public function test_a_password_the_user_made_elsewhere_keeps_working_on_other_routes(): void {
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->sign_in_with_app_password( $password, '/wp-json/wp/v2/users/me' );
		$this->assertSame( 200, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status() );
	}

	public function test_app_password_on_the_mcp_route_gets_the_default_role_ceiling(): void {
		$created = $this->connect_page_password();
		$this->assertTrue( current_user_can( 'manage_options' ) );

		$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertFalse( current_user_can( 'unfiltered_upload' ) );
		$this->assertTrue( current_user_can( 'edit_others_posts' ) );
		$this->assertTrue( Server::transport_permission_check(), 'the transport was checked against the real role' );

		Settings::update( array( 'role_ceiling_default' => 'author' ) );
		$this->sign_in_with_app_password( $created['password'], '/wp-json/site-switchboard/mcp' );
		$this->assertTrue( current_user_can( 'edit_others_posts' ), 'the password keeps the ceiling of its own profile, not the later site default' );

		AppPasswordAuth::reset();
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	/**
	 * @return array<string,array{0:string,1:array<string,string>,2:bool}>
	 */
	public static function url_forms_reaching_the_mcp_route(): array {
		return array(
			'wp-json with rest_route'   => array( '/wp-json/?rest_route=/site-switchboard/mcp', array( 'rest_route' => '/site-switchboard/mcp' ), true ),
			'index.php with rest_route' => array( '/index.php?rest_route=/site-switchboard/mcp', array( 'rest_route' => '/site-switchboard/mcp' ), true ),
			'upper case path'           => array( '/wp-json/SITE-SWITCHBOARD/mcp', array(), false ),
			'mixed case path'           => array( '/wp-json/Site-Switchboard/MCP/', array(), false ),
			'upper case prefix'         => array( '/WP-JSON/site-switchboard/mcp', array(), false ),
			'case variant rest_route'   => array( '/index.php?rest_route=/SITE-switchboard/mcp', array( 'rest_route' => '/SITE-switchboard/mcp' ), false ),
		);
	}

	/**
	 * A plugin-issued password signs in on the MCP route as published and gets
	 * its profile and ceiling there; on any other form of the route it doesn't
	 * sign in at all, and a password the site owner made gets the ceiling.
	 *
	 * @dataProvider url_forms_reaching_the_mcp_route
	 * @param array<string,string> $get
	 */
	public function test_every_url_form_that_reaches_the_mcp_route_gets_the_profile_and_ceiling( string $uri, array $get, bool $exact ): void {
		$created = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'preset:read-only' );
		$this->assertIsArray( $created );
		$route = isset( $get['rest_route'] ) ? $get['rest_route'] : (string) preg_replace( '#^/wp-json#i', '', (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$_GET  = $get;
		$user  = $this->sign_in_with_app_password( $created['password'], $uri );

		if ( ! $exact ) {
			$this->assertSame( 0, $user, 'the plugin\'s password is refused on ' . $uri );
			$this->assertFalse( current_user_can( 'manage_options' ) );

			list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
			$this->assertSame( $this->admin_id, $this->sign_in_with_app_password( $password, $uri ) );
			$this->assertTrue( AppPasswordAuth::ceiling_active(), 'another password gets the ceiling on ' . $uri );
			$this->assertFalse( current_user_can( 'manage_options' ) );
			$_GET = array();
			return;
		}

		$request = new \WP_REST_Request( 'POST', $route );
		$gate    = AppPasswordAuth::restrict_routes( null, rest_get_server(), $request );

		$this->assertNull( $gate, 'the request reaches the MCP server' );
		$this->assertTrue( AppPasswordAuth::ceiling_active(), 'the ceiling is on for ' . $uri );
		$this->assertGreaterThan( 0, \RebelCode\SiteSwitchboard\Profiles\Profiles::active_id(), 'the read-only profile is active for ' . $uri );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Profiles\Profiles::allows( 'site-switchboard/create-post' ) );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$_GET = array();
	}

	/**
	 * @return array<string,array{0:string,1:array<string,string>,2:array<string,string>,3:bool}>
	 */
	public static function rest_route_forms(): array {
		return array(
			'query string'        => array( '/wp-json/?rest_route=/site-switchboard/mcp', array( 'rest_route' => '/site-switchboard/mcp' ), array(), true ),
			'query string, slash' => array( '/index.php?rest_route=%2Fsite-switchboard%2Fmcp%2F', array( 'rest_route' => '/site-switchboard/mcp/' ), array(), true ),
			'query string, case'  => array( '/index.php?rest_route=/SITE-switchboard/mcp', array( 'rest_route' => '/SITE-switchboard/mcp' ), array(), false ),
			'post body'           => array( '/wp-json/wp/v2/posts', array(), array( 'rest_route' => '/site-switchboard/mcp' ), true ),
			'post body, encoded'  => array( '/', array(), array( 'rest_route' => '%2Fsite-switchboard%2Fmcp' ), false ),
			'path'                => array( '/wp-json/site-switchboard/mcp/', array(), array(), true ),
		);
	}

	/**
	 * @dataProvider rest_route_forms
	 * @param array<string,string> $get
	 * @param array<string,string> $post
	 */
	public function test_the_ceiling_is_on_before_kses_starts_on_every_rest_route_form( string $uri, array $get, array $post, bool $exact ): void {
		$created = $this->connect_page_password();
		$_GET    = $get;
		$_POST   = $post;
		$user    = $this->sign_in_with_app_password( $created['password'], $uri );

		if ( ! $exact ) {
			$this->assertSame( 0, $user, 'the plugin\'s password is refused on ' . $uri );
			list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
			$this->sign_in_with_app_password( $password, $uri );
		}
		$this->assertTrue( AppPasswordAuth::ceiling_active(), 'the ceiling is on when the user is set for ' . $uri );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		kses_init();
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'content is filtered for ' . $uri );
	}

	public function test_a_late_ceiling_is_refused_rather_than_run_unfiltered(): void {
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
		}
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->sign_in_with_app_password( $password, '/wp-json/wp/v2/users/me' );
		$this->assertFalse( AppPasswordAuth::ceiling_active() );
		kses_init();
		$this->assertFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'a full administrator is unfiltered before the ceiling' );

		$gate = AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) );
		$this->assertWPError( $gate, 'the MCP route never runs with the full role' );
		$this->assertSame( 'site_switchboard_app_password_scope', $gate->get_error_code() );
		$this->assertSame( 401, $gate->get_error_data()['status'] );
		if ( is_multisite() ) {
			revoke_super_admin( $this->admin_id );
		}
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function routes_with_trailing_junk(): array {
		return array(
			'line feed'       => array( "/site-switchboard/mcp\n" ),
			'crlf'            => array( "/site-switchboard/mcp\r\n" ),
			'tab'             => array( "/site-switchboard/mcp\t" ),
			'space'           => array( '/site-switchboard/mcp ' ),
			'slash, line feed' => array( "/site-switchboard/mcp/\n" ),
		);
	}

	/**
	 * @dataProvider routes_with_trailing_junk
	 */
	public function test_a_route_with_trailing_whitespace_is_classified_as_the_mcp_route_and_refused( string $route ): void {
		$this->assertTrue( Server::is_server_route( $route ) );
		$this->assertInstanceOf( \WP_Error::class, Server::reject_odd_route( null, rest_get_server(), new \WP_REST_Request( 'POST', $route ) ) );
		$this->assertNull( Server::reject_odd_route( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp/' ) ) );
	}

	/**
	 * @dataProvider routes_with_trailing_junk
	 */
	public function test_a_core_password_on_a_route_with_trailing_whitespace_gets_the_ceiling( string $route ): void {
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$_GET             = array( 'rest_route' => $route );
		$this->sign_in_with_app_password( $password, '/wp-json/?rest_route=' . rawurlencode( $route ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertFalse( current_user_can( 'manage_options' ) );
	}

	public function test_each_application_password_is_its_own_client(): void {
		$one = $this->connect_page_password();
		$two = $this->connect_page_password();
		$this->sign_in_with_app_password( $one['password'], '/wp-json/site-switchboard/mcp' );
		$first = \RebelCode\SiteSwitchboard\Safety\Context::from_request( new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) );
		$this->sign_in_with_app_password( $two['password'], '/wp-json/site-switchboard/mcp' );
		$second = \RebelCode\SiteSwitchboard\Safety\Context::from_request( new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) );

		$this->assertStringStartsWith( 'app-password:', $first->client_id() );
		$this->assertNotSame( $first->client_id(), $second->client_id() );
		$this->assertStringStartsWith( 'Application Password: ', \RebelCode\SiteSwitchboard\Admin\Screens\Screens::client_label( $first->client_id(), $this->admin_id ) );
	}

	public function test_a_case_variant_of_the_mcp_route_is_the_mcp_route(): void {
		$this->assertTrue( Server::is_server_route( '/SITE-SWITCHBOARD/mcp' ) );
		$this->assertTrue( Server::is_server_route( '/site-switchboard/MCP/' ) );
		$this->assertFalse( Server::is_server_route( '/site-switchboard/mcp-other' ) );
		$this->assertFalse( Server::is_server_route( '/site-switchboard/probe' ) );

		$request = new \WP_REST_Request( 'POST', '/SITE-SWITCHBOARD/mcp' );
		\RebelCode\SiteSwitchboard\Safety\Context::set( null );
		\RebelCode\SiteSwitchboard\Safety\Context::on_rest_request( null, array(), $request );
		$this->assertNotNull( \RebelCode\SiteSwitchboard\Safety\Context::current(), 'limits and the bridged-write gate see the call' );
		\RebelCode\SiteSwitchboard\Safety\Context::on_rest_response( null, array(), $request );
		$this->assertNull( \RebelCode\SiteSwitchboard\Safety\Context::current() );
	}

	public function test_a_core_password_on_a_case_variant_route_gets_the_default_ceiling(): void {
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->sign_in_with_app_password( $password, '/wp-json/SITE-SWITCHBOARD/mcp' );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertFalse( current_user_can( 'manage_options' ) );
	}

	public function test_the_backstop_leaves_other_routes_and_cookie_sessions_alone(): void {
		$_GET['rest_route'] = '/wp/v2/users/me';
		list( $password )   = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );
		$this->sign_in_with_app_password( $password, '/index.php?rest_route=/wp/v2/users/me' );
		$this->assertNull( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'GET', '/wp/v2/users/me' ) ) );
		$this->assertFalse( AppPasswordAuth::ceiling_active() );
		$_GET = array();

		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		wp_set_current_user( $this->admin_id );
		$this->assertNull( AppPasswordAuth::restrict_routes( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) ) );
		$this->assertFalse( AppPasswordAuth::ceiling_active(), 'no Application Password, no ceiling' );
	}

	public function test_a_plugin_that_reads_the_current_user_inside_map_meta_cap_does_not_loop(): void {
		$created = $this->connect_page_password();
		$depth   = 0;
		$max     = 0;
		// Yoast SEO's seo-manager filter does this on every capability check.
		$filter = static function ( $caps ) use ( &$depth, &$max ) {
			++$depth;
			$max = max( $max, $depth );
			if ( $depth > 5 ) {
				throw new \RuntimeException( 'determine_current_user re-entered without end' );
			}
			wp_get_current_user();
			--$depth;
			return $caps;
		};
		add_filter( 'map_meta_cap', $filter );

		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $this->admin_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $created['password'];
		$_SERVER['REQUEST_URI']   = '/wp-json/site-switchboard/mcp';
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$GLOBALS['current_user'] = null;

		$user = wp_get_current_user();
		remove_filter( 'map_meta_cap', $filter );

		$this->assertSame( $this->admin_id, $user->ID );
		$this->assertTrue( AppPasswordAuth::ceiling_active(), 'the ceiling still goes on' );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertGreaterThan( 0, $max, 'control: the filter really ran during sign-in' );
	}

	public function test_ceiling_never_exceeds_the_users_own_role(): void {
		add_filter( 'site_switchboard_transport_capability', static fn() => 'edit_posts' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'agent' ) );
		Settings::update( array( 'role_ceiling_default' => 'administrator' ) );

		AppPasswordAuth::reset();
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $editor )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = '/wp-json/site-switchboard/mcp';
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertSame( $editor, apply_filters( 'determine_current_user', false ) );

		$this->assertSame( 'editor', \RebelCode\SiteSwitchboard\Auth\RoleCeiling::active_role() );
	}

	public function test_a_user_without_the_transport_capability_gets_no_ceiling_and_no_transport(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'agent' ) );
		AppPasswordAuth::reset();
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $editor )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = '/wp-json/site-switchboard/mcp';
		wp_set_current_user( (int) apply_filters( 'determine_current_user', false ) );

		$this->assertFalse( AppPasswordAuth::ceiling_active() );
		$this->assertFalse( Server::transport_permission_check() );
	}
}
