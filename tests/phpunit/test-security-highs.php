<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Profiles\Admin;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

/**
 * Adversarial checks for the HIGH findings raised against 0.3.0. Each test
 * asserts the secure behaviour, so it fails on code that has the flaw.
 */
class Test_Security_Highs extends TestCase {

	/** @var array<string,mixed> */
	private array $server_backup = array();

	/** @var array<int,string> */
	private array $registered = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		$this->set_permalink_structure( '/%postname%/' );
		BearerAuth::reset();
		$this->server_backup = $_SERVER;
		unset( $_GET['rest_route'], $_POST['rest_route'] );
	}

	public function tear_down(): void {
		$_SERVER = $this->server_backup;
		unset( $_GET['rest_route'], $_POST['rest_route'] );
		$_POST    = array();
		$_REQUEST = array();
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$GLOBALS['wp_rest_application_password_status'] = null;
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->registered = array();
		Gate::reset();
		Guard::end_call();
		BearerAuth::reset();
		parent::tear_down();
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * A read-only profile under an editor ceiling, with a plugin-issued
	 * Application Password bound to it.
	 *
	 * @return array{0:array<string,mixed>,1:string}
	 */
	private function read_only_password( int $user_id ): array {
		$profile = Repository::get(
			Repository::create(
				array(
					'name'         => 'Read only',
					'preset'       => 'read-only',
					'ceiling_role' => 'editor',
					'user_id'      => $user_id,
				)
			)
		);
		$issued = AppPassword::issue( get_userdata( $user_id ), $profile['id'] );
		$this->assertIsArray( $issued );
		return array( $profile, $issued['password'] );
	}

	/**
	 * Run the authentication filters the way a real request does, with the
	 * request shape the caller set in $_SERVER / $_GET / $_POST.
	 */
	private function authenticate( int $user_id, string $password ): int {
		AppPasswordAuth::reset();
		RoleCeiling::deactivate();
		Profiles::deactivate();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $user_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$signed_in = (int) apply_filters( 'determine_current_user', false );
		wp_set_current_user( $signed_in );
		return $signed_in;
	}

	/**
	 * @return array{status:int,data:array<string,mixed>,headers:array<string,string>}
	 */
	private function rpc( \WP_REST_Server $server, string $route, string $method, array $params = array(), string $session = '' ): array {
		// A real request starts with no Context; the base set_up leaves one behind.
		Context::set( null );
		$request = new \WP_REST_Request( 'POST', $route );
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
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
		return array(
			'status'  => $response->get_status(),
			'headers' => $response->get_headers(),
			'data'    => json_decode( (string) wp_json_encode( $response->get_data() ), true ),
		);
	}

	private function session( \WP_REST_Server $server, string $route ): string {
		$init = $this->rpc( $server, $route, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		return (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );
	}

	/**
	 * Try update-post over MCP on a draft as whatever user and limits are
	 * active now. Returns the post title afterwards.
	 */
	private function try_update_post_over_mcp( string $route ): string {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Untouched', 'post_status' => 'draft' ) );
		$server  = $this->fresh_rest_server();
		$session = $this->session( $server, $route );
		$this->rpc( $server, $route, 'tools/call', array( 'name' => 'site-switchboard-update-post', 'arguments' => array( 'post_id' => $post_id, 'title' => 'Changed by agent' ) ), $session );
		Context::set( null );
		return get_post( $post_id )->post_title;
	}

	/* ------------------------------------------------------------------ */
	/* H1: ?rest_route= on a non-root path, and a POSTed rest_route         */
	/* ------------------------------------------------------------------ */

	public function test_h1_control_the_pretty_mcp_route_gets_the_profile_and_the_ceiling(): void {
		list( $profile, $password ) = $this->read_only_password( $this->admin_id );
		$_SERVER['REQUEST_URI'] = '/wp-json/site-switchboard/mcp';
		$this->assertSame( $this->admin_id, $this->authenticate( $this->admin_id, $password ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertSame( $profile['id'], Profiles::active_id() );
		$this->assertSame( 'Untouched', $this->try_update_post_over_mcp( '/site-switchboard/mcp' ), 'control: a read-only profile cannot write' );
	}

	public function test_h1_core_dispatches_rest_route_from_a_non_root_path_and_from_post(): void {
		global $wp;
		rest_api_init(); // What core runs on init in every request.
		$this->assertContains( 'rest_route', $wp->public_query_vars );
		remove_action( 'parse_request', 'rest_api_loaded' );

		$_SERVER['REQUEST_URI'] = '/sample-page/?rest_route=/site-switchboard/mcp';
		$_GET['rest_route']     = '/site-switchboard/mcp';
		$wp->query_vars         = array();
		$wp->parse_request();
		$this->assertSame( '/site-switchboard/mcp', $wp->query_vars['rest_route'] ?? null, 'core reads rest_route from the query string on any front-end path' );

		unset( $_GET['rest_route'] );
		$_SERVER['REQUEST_URI'] = '/';
		$_POST['rest_route']    = '/site-switchboard/mcp';
		$wp->query_vars         = array();
		$wp->matched_rule       = null;
		$wp->matched_query      = null;
		$wp->parse_request();
		$this->assertSame( '/site-switchboard/mcp', $wp->query_vars['rest_route'] ?? null, 'core reads rest_route from a form body' );
		$wp->query_vars    = array();
		$wp->matched_rule  = null;
		$wp->matched_query = null;
	}

	public function test_h1_rest_route_query_on_a_non_root_path_keeps_the_profile_and_ceiling(): void {
		list( $profile, $password ) = $this->read_only_password( $this->admin_id );
		$_SERVER['REQUEST_URI'] = '/sample-page/?rest_route=/site-switchboard/mcp';
		$_GET['rest_route']     = '/site-switchboard/mcp';

		$this->assertSame( $this->admin_id, $this->authenticate( $this->admin_id, $password ) );
		$ceiling = AppPasswordAuth::ceiling_active();
		$active  = Profiles::active_id();
		$title   = $this->try_update_post_over_mcp( '/site-switchboard/mcp' );

		$this->assertSame( 'Untouched', $title, 'a read-only password must not write through /sample-page/?rest_route=' );
		$this->assertTrue( $ceiling, 'the role ceiling must be on' );
		$this->assertSame( $profile['id'], $active, 'the read-only profile must be active' );
	}

	public function test_h1_posted_rest_route_keeps_the_profile_and_ceiling(): void {
		list( $profile, $password ) = $this->read_only_password( $this->admin_id );
		// A form-encoded body that is also the JSON-RPC message: PHP fills $_POST['rest_route'] from it.
		$_SERVER['REQUEST_URI'] = '/';
		$_POST['rest_route']    = '/site-switchboard/mcp';

		$this->assertSame( $this->admin_id, $this->authenticate( $this->admin_id, $password ) );
		$ceiling = AppPasswordAuth::ceiling_active();
		$active  = Profiles::active_id();
		$title   = $this->try_update_post_over_mcp( '/site-switchboard/mcp' );

		$this->assertSame( 'Untouched', $title, 'a read-only password must not write through a POSTed rest_route' );
		$this->assertTrue( $ceiling, 'the role ceiling must be on' );
		$this->assertSame( $profile['id'], $active, 'the read-only profile must be active' );
	}

	/* ------------------------------------------------------------------ */
	/* H2: multisite, password minted on A used on B (plugin not on B)      */
	/* ------------------------------------------------------------------ */

	/**
	 * What WordPress loads on a site where this plugin is not active: none
	 * of its authentication hooks.
	 */
	private function unload_plugin_auth(): void {
		remove_filter( 'determine_current_user', array( AppPasswordAuth::class, 'determine_current_user' ), 25 );
		remove_filter( 'rest_pre_dispatch', array( AppPasswordAuth::class, 'restrict_routes' ), 1 );
		remove_filter( 'authenticate', array( AppPasswordAuth::class, 'block_xmlrpc' ), 25 );
		remove_filter( 'determine_current_user', array( BearerAuth::class, 'determine_current_user' ), 30 );
		remove_filter( 'rest_authentication_errors', array( BearerAuth::class, 'authentication_errors' ), 90 );
		remove_filter( 'rest_pre_dispatch', array( BearerAuth::class, 'restrict_to_mcp_route' ), 1 );
	}

	public function test_h2_a_password_minted_on_site_a_is_not_a_rest_key_on_site_b(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site_b = (int) self::factory()->blog->create();
		add_user_to_blog( $site_b, $this->admin_id, 'administrator' );
		$this->assertFalse( is_super_admin( $this->admin_id ), 'precondition: an ordinary site admin' );

		wp_set_current_user( $this->admin_id );
		$created = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'preset:read-only' );
		if ( is_wp_error( $created ) ) {
			$this->assertTrue( true, 'refusing to mint on a multisite where the plugin is not network-active also closes this' );
			return;
		}

		switch_to_blog( $site_b );
		$this->unload_plugin_auth();
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
		$signed_in = $this->authenticate( $this->admin_id, $created['password'] );

		$create = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$create->set_param( 'title', 'Written on site B with a read-only MCP password' );
		$create->set_param( 'status', 'publish' );
		$status = rest_get_server()->dispatch( $create )->get_status();
		restore_current_blog();

		$this->assertNotSame( 201, $status, 'the MCP password must not publish posts on site B' );
		$this->assertNotSame( $this->admin_id, $signed_in, 'the MCP password must not sign in on site B' );
	}

	/* ------------------------------------------------------------------ */
	/* H3: multisite, a site admin mints a password for a super admin       */
	/* ------------------------------------------------------------------ */

	public function test_h3_a_site_admin_cannot_issue_a_password_for_a_super_admin(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$super = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		grant_super_admin( $super );
		$this->assertFalse( is_super_admin( $this->admin_id ), 'precondition: the actor is not a super admin' );
		wp_set_current_user( $this->admin_id );
		$this->assertTrue( current_user_can( 'manage_options' ), 'precondition: the actor administers this site' );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $super ) );

		$_POST                = array(
			'action'         => 'site_switchboard_profile_save',
			'profile_id'     => '0',
			'_wpnonce'       => wp_create_nonce( 'site_switchboard_profile_save_0' ),
			'name'           => 'Escalate',
			'preset'         => Presets::FULL,
			'ceiling_role'   => 'administrator',
			'user_id'        => (string) $super,
			'issue_password' => '1',
		);
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		add_filter(
			'wp_redirect',
			static function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
		$shown = '';
		try {
			Admin::handle_save();
		} catch ( \WPDieException $e ) {
			$shown = $e->getMessage();
		} catch ( \RuntimeException $e ) {
			$shown = $e->getMessage();
		}

		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $super ), 'no Application Password may be created for a super admin by a site admin' );
		$this->assertStringNotContainsString( 'Application Password issued', $shown );
	}

	/* ------------------------------------------------------------------ */
	/* H4: live Woo price / stock / coupon edits with the flag off          */
	/* ------------------------------------------------------------------ */

	private function woo_profile( bool $approve_published_edits ): void {
		Profiles::activate(
			Repository::get(
				Repository::create(
					array(
						'name'                    => 'Woo',
						'preset'                  => Presets::FULL,
						'user_id'                 => $this->admin_id,
						'approve_published_edits' => $approve_published_edits,
					)
				)
			)
		);
	}

	private function live_product(): int {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$product = new \WC_Product_Simple();
		$product->set_name( 'Live mug' );
		$product->set_regular_price( '20.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->set_status( 'publish' );
		$product->save();
		return $product->get_id();
	}

	/**
	 * @return mixed
	 */
	private function ability( string $name, array $input ) {
		Guard::end_call();
		$ability = wp_get_ability( 'site-switchboard/' . $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	public function test_h4_control_a_live_price_change_asks_with_the_flag_on(): void {
		$id = $this->live_product();
		$this->woo_profile( true );
		$result = $this->ability( 'update-woo-product', array( 'product_id' => $id, 'regular_price' => '0.01' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( '20.00', wc_get_product( $id )->get_regular_price() );
	}

	public function test_h4_a_live_price_change_still_asks_with_the_flag_off(): void {
		$id = $this->live_product();
		$this->woo_profile( false );
		$result = $this->ability( 'update-woo-product', array( 'product_id' => $id, 'regular_price' => '0.01' ) );
		$price  = wc_get_product( $id )->get_regular_price();
		$this->assertSame( '20.00', $price, 'a live price must not change without approval' );
		$this->assertTrue( is_wp_error( $result ) && 'site_switchboard_approval_required' === $result->get_error_code() );
	}

	public function test_h4_a_live_coupon_amount_change_still_asks_with_the_flag_off(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		update_option( 'woocommerce_enable_coupons', 'yes' );
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'live-h4' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '5' );
		$coupon->save();
		wp_update_post( array( 'ID' => $coupon->get_id(), 'post_status' => 'publish' ) );
		$this->woo_profile( false );

		$result = $this->ability( 'update-woo-coupon', array( 'coupon_id' => $coupon->get_id(), 'amount' => '100' ) );
		$amount = ( new \WC_Coupon( $coupon->get_id() ) )->get_amount();
		$this->assertSame( '5', (string) $amount, 'a live coupon must not jump to 100% off without approval' );
		$this->assertTrue( is_wp_error( $result ) && 'site_switchboard_approval_required' === $result->get_error_code() );
	}

	/* ------------------------------------------------------------------ */
	/* H5: approval matching ignores case                                   */
	/* ------------------------------------------------------------------ */

	private function approval_reason( string $ability, array $input ): ?GuardException {
		Guard::end_call();
		try {
			Guard::check( $ability, $input, true );
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	private function input_collation(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', Schema::table( 'approvals' ), 'input' ) );
	}

	public function test_h5_control_an_identical_repeat_consumes_its_approval(): void {
		$ability = 'site-switchboard/create-woo-refund';
		$input   = array( 'search' => '\d{4}', 'replace' => 'YEAR', 'regex' => true );
		$first   = $this->approval_reason( $ability, $input );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $first->reason() );
		$this->assertTrue( Guard::decide( (int) $first->approval_id(), Guard::STATUS_APPROVED, $this->admin_id ) );
		$this->assertNull( $this->approval_reason( $ability, $input ) );
	}

	public function test_h5_an_approval_does_not_cover_a_case_variant_of_its_input(): void {
		$collation = $this->input_collation();
		$ability   = 'site-switchboard/create-woo-refund';
		$approved  = array( 'search' => '\d{4}', 'replace' => 'YEAR', 'regex' => true );
		$variant   = array( 'search' => '\D{4}', 'replace' => 'YEAR', 'regex' => true );

		$first = $this->approval_reason( $ability, $approved );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $first->reason() );
		$this->assertTrue( Guard::decide( (int) $first->approval_id(), Guard::STATUS_APPROVED, $this->admin_id ) );

		$second = $this->approval_reason( $ability, $variant );
		$this->assertNotNull( $second, 'approving \\d{4} must not let \\D{4} run (approvals.input collation: ' . $collation . ')' );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $second->reason() );
	}

	public function test_h5_a_pending_request_is_not_reused_for_a_case_variant(): void {
		$collation = $this->input_collation();
		$ability   = 'site-switchboard/create-woo-refund';
		$first     = $this->approval_reason( $ability, array( 'search' => 'Draft', 'replace' => 'x' ) );
		$second    = $this->approval_reason( $ability, array( 'search' => 'DRAFT', 'replace' => 'x' ) );
		$this->assertNotSame( $first->approval_id(), $second->approval_id(), 'a different input needs its own approval row (collation: ' . $collation . ')' );
	}

	/* ------------------------------------------------------------------ */
	/* H6: the MCP route matched case-insensitively                         */
	/* ------------------------------------------------------------------ */

	private function register_unannotated_write( string $name, bool &$ran ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'sec-highs' ) ) {
				wp_register_ability_category( 'sec-highs', array( 'label' => 'Security tests', 'description' => 'Test' ) );
			}
			wp_register_ability(
				$name,
				array(
					'label'               => 'Wipe',
					'description'         => 'Security test ability',
					'category'            => 'sec-highs',
					'input_schema'        => array( 'type' => 'object' ),
					'execute_callback'    => static function () use ( &$ran ) {
						$ran = true;
						return array( 'ok' => true );
					},
					'permission_callback' => '__return_true',
					'meta'                => array( 'mcp' => array( 'public' => true, 'type' => 'tool' ) ),
				)
			);
			$this->registered[] = $name;
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->trust_third_party_abilities();
	}

	public function test_h6_control_a_bridged_unannotated_write_waits_for_approval_on_the_lowercase_route(): void {
		$ran = false;
		$this->register_unannotated_write( 'sec-highs/wipe-lower', $ran );
		$server  = $this->fresh_rest_server();
		$session = $this->session( $server, '/site-switchboard/mcp' );
		$this->rpc( $server, '/site-switchboard/mcp', 'tools/call', array( 'name' => 'sec-highs-wipe-lower', 'arguments' => new \stdClass() ), $session );
		Context::set( null );
		$this->assertFalse( $ran );
		$this->assertSame( 1, $this->count_rows( 'approvals', "ability = 'sec-highs/wipe-lower'" ) );
	}

	public function test_h6_a_bridged_unannotated_write_waits_for_approval_on_an_uppercased_route(): void {
		$ran = false;
		$this->register_unannotated_write( 'sec-highs/wipe-upper', $ran );
		$server  = $this->fresh_rest_server();
		$session = $this->session( $server, '/SITE-SWITCHBOARD/mcp' );
		$this->assertNotSame( '', $session, 'precondition: WordPress serves the MCP route under the uppercased path' );
		$call = $this->rpc( $server, '/SITE-SWITCHBOARD/mcp', 'tools/call', array( 'name' => 'sec-highs-wipe-upper', 'arguments' => new \stdClass() ), $session );
		Context::set( null );
		$this->assertFalse( $ran, 'the bridged write ran with no Guard: ' . wp_json_encode( $call['data'] ) );
	}

	public function test_h6_a_plugin_issued_password_on_an_uppercased_route_is_refused(): void {
		list( , $password ) = $this->read_only_password( $this->admin_id );
		$_SERVER['REQUEST_URI'] = '/wp-json/SITE-SWITCHBOARD/mcp';
		$this->authenticate( $this->admin_id, $password );
		$this->assertFalse( AppPasswordAuth::ceiling_active(), 'no ceiling goes on for the uppercased path' );
		$title = $this->try_update_post_over_mcp( '/SITE-SWITCHBOARD/mcp' );
		$this->assertSame( 'Untouched', $title, 'restrict_routes refuses our password off the exact MCP route' );
	}

	public function test_h6_a_users_own_password_on_an_uppercased_route_gets_the_default_ceiling(): void {
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'their own' ) );

		$_SERVER['REQUEST_URI'] = '/wp-json/site-switchboard/mcp';
		$this->authenticate( $this->admin_id, $password );
		$this->assertSame( 'editor', RoleCeiling::active_role(), 'control: the lowercase route caps it at editor' );

		$_SERVER['REQUEST_URI'] = '/wp-json/SITE-SWITCHBOARD/mcp';
		$this->authenticate( $this->admin_id, $password );
		$this->assertSame( 'editor', RoleCeiling::active_role(), 'the uppercased route must get the same ceiling' );
	}
}
