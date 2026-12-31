<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\AuthorizationServer;
use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Auth\ConsentScreen;
use RebelCode\SiteSwitchboard\Auth\DiscoveryProbe;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Auth\OAuthError;
use RebelCode\SiteSwitchboard\Auth\Pkce;
use RebelCode\SiteSwitchboard\Auth\RedirectableError;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Auth\WellKnown;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Server;

class Test_OAuth extends TestCase {

	private const REDIRECT = 'http://127.0.0.1:33418/callback';

	/** @var array<string,mixed> */
	private array $server_backup = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'oauth_clients', 'oauth_codes', 'oauth_grants', 'oauth_tokens' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		delete_option( Endpoints::MODE_OPTION );
		$this->set_permalink_structure( '/%postname%/' );
		BearerAuth::reset();
		$this->server_backup = $_SERVER;
	}

	public function tear_down(): void {
		$_SERVER = $this->server_backup;
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$GLOBALS['wp_rest_application_password_status'] = null;
		BearerAuth::reset();
		// The consent screen keeps the request it handled until the page ends.
		foreach ( array( 'request' => null, 'error' => '', 'return_url' => '' ) as $name => $value ) {
			$prop = new \ReflectionProperty( ConsentScreen::class, $name );
			$prop->setAccessible( true );
			$prop->setValue( null, $value );
		}
		parent::tear_down();
	}

	public function test_metadata_documents_describe_the_flow_clients_need(): void {
		DiscoveryProbe::record( array( 'error' => '', 'code' => 200, 'json' => array( 'resource' => Endpoints::resource() ) ) );
		$prm = Endpoints::protected_resource_metadata();
		$asm = Endpoints::authorization_server_metadata();

		$this->assertSame( untrailingslashit( Server::endpoint_url() ), $prm['resource'] );
		$this->assertSame( array( Endpoints::issuer() ), $prm['authorization_servers'] );
		$this->assertSame( Endpoints::issuer(), $asm['issuer'] );
		$this->assertSame( array( 'S256' ), $asm['code_challenge_methods_supported'] );
		$this->assertSame( Endpoints::registration_url(), $asm['registration_endpoint'] );
		$this->assertSame( array( 'none' ), $asm['token_endpoint_auth_methods_supported'] );
		$this->assertStringContainsString( '/.well-known/oauth-protected-resource/', Endpoints::resource_metadata_url() );
		$this->assertStringContainsString( 'resource_metadata="' . Endpoints::resource_metadata_url() . '"', BearerAuth::challenge() );
	}

	public function test_rest_mode_moves_issuer_and_pointer_off_well_known(): void {
		Endpoints::set_mode( Endpoints::MODE_REST );

		$this->assertSame( untrailingslashit( rest_url( 'site-switchboard/v1/oauth' ) ), Endpoints::issuer() );
		$this->assertSame( Endpoints::issuer() . '/.well-known/openid-configuration', Endpoints::authorization_server_metadata_url() );
		$this->assertStringContainsString( 'resource_metadata="' . Endpoints::fallback_resource_metadata_url() . '"', BearerAuth::challenge() );

		$oidc = Endpoints::authorization_server_metadata( true );
		$this->assertSame( Endpoints::issuer(), $oidc['issuer'] );
		$this->assertArrayHasKey( 'jwks_uri', $oidc );
		$this->assertArrayHasKey( 'subject_types_supported', $oidc );
		$this->assertSame( array( 'S256' ), $oidc['code_challenge_methods_supported'] );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/site-switchboard/v1/oauth/.well-known/openid-configuration' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Endpoints::issuer(), $response->get_data()['issuer'] );
	}

	public function test_full_flow_issues_tokens_that_authenticate_the_mcp_route(): void {
		$client   = $this->register();
		$verifier = $this->verifier();
		$tokens   = $this->exchange( $client, $this->authorize( $client, $verifier ), $verifier );

		$this->assertSame( 'Bearer', $tokens['token_type'] );
		$this->assertStringStartsWith( 'site_switchboard_at_', $tokens['access_token'] );
		$this->assertStringStartsWith( 'site_switchboard_rt_', $tokens['refresh_token'] );

		$this->assertSame( $this->admin_id, $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$this->assertTrue( BearerAuth::is_authenticated() );
		$this->assertTrue( BearerAuth::authentication_errors( null ) );
		$this->assertSame( $client['client_id'], apply_filters( 'site_switchboard_context_client_id', 'app-password', new \WP_REST_Request() ) );
		$this->assertSame( $client['client_id'], Context::from_request( new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) )->client_id() );
	}

	public function test_tokens_are_stored_hashed(): void {
		global $wpdb;
		$client   = $this->register();
		$verifier = $this->verifier();
		$tokens   = $this->exchange( $client, $this->authorize( $client, $verifier ), $verifier );

		$table = Schema::table( 'oauth_tokens' );
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE token_hash IN (%s, %s)", $tokens['access_token'], $tokens['refresh_token'] ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE token_hash = %s", hash( 'sha256', $tokens['access_token'] ) ) ) );
	}

	public function test_bearer_token_is_ignored_outside_the_mcp_route(): void {
		$tokens = $this->connect();
		$this->assertFalse( $this->bearer_request( $tokens['access_token'], '/wp-json/wp/v2/posts' ) );
		$this->assertFalse( BearerAuth::is_authenticated() );
	}

	public function test_pkce_mismatch_is_rejected(): void {
		$client = $this->register();
		$code   = $this->authorize( $client, $this->verifier() );

		$this->assertOAuthError( 'invalid_grant', fn() => $this->exchange( $client, $code, $this->verifier() ) );
	}

	public function test_missing_pkce_is_rejected(): void {
		$client = $this->register();

		$error = $this->authorization_error( $client, array( 'code_challenge' => '' ) );
		$this->assertSame( 'invalid_request', $error->error() );
		$this->assertStringContainsString( 'error=invalid_request', $error->redirect_url() );

		$error = $this->authorization_error(
			$client,
			array(
				'code_challenge'        => $this->verifier(),
				'code_challenge_method' => 'plain',
			)
		);
		$this->assertSame( 'invalid_request', $error->error() );

		$code = $this->authorize( $client, $this->verifier() );
		$this->assertOAuthError( 'invalid_request', fn() => $this->exchange( $client, $code, '' ) );
	}

	public function test_redirect_uri_mismatch_is_rejected(): void {
		$client = $this->register();

		$this->assertOAuthError(
			'invalid_redirect_uri',
			fn() => AuthorizationServer::validate_authorization_request( $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'redirect_uri' => 'https://attacker.example/callback' ) ) )
		);
		$this->assertOAuthError(
			'invalid_redirect_uri',
			fn() => AuthorizationServer::validate_authorization_request( $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'redirect_uri' => 'http://127.0.0.1:33418/other' ) ) )
		);

		$verifier = $this->verifier();
		$code     = $this->authorize( $client, $verifier );
		$this->assertOAuthError( 'invalid_grant', fn() => $this->exchange( $client, $code, $verifier, 'http://127.0.0.1:9999/callback' ) );
	}

	public function test_loopback_redirect_matches_any_port(): void {
		$client  = $this->register();
		$request = AuthorizationServer::validate_authorization_request( $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'redirect_uri' => 'http://127.0.0.1:50123/callback' ) ) );
		$this->assertSame( 'http://127.0.0.1:50123/callback', $request['redirect_uri'] );
	}

	public function test_registration_accepts_https_loopback_and_native_app_schemes(): void {
		$this->assertNotEmpty( $this->register( array( 'https://claude.ai/api/mcp/auth_callback' ) )['client_id'] );
		$this->assertNotEmpty( $this->register( array( 'http://localhost:6274/oauth/callback' ) )['client_id'] );
		$this->assertNotEmpty( $this->register( array( 'cursor://anysphere.cursor-mcp/oauth/callback' ) )['client_id'] );
		$this->assertNotEmpty( $this->register( array( 'com.example.app:/oauth2redirect' ) )['client_id'] );

		foreach ( array( 'http://example.com/callback', 'https://example.com/cb#frag', 'javascript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', 'vbscript:x', 'https:///no-host' ) as $uri ) {
			$this->assertOAuthError( 'invalid_redirect_uri', fn() => $this->register( array( $uri ) ) );
		}
		$this->assertOAuthError( 'invalid_redirect_uri', fn() => AuthorizationServer::register_client( array( 'client_name' => 'x' ) ) );
	}

	public function test_native_schemes_must_be_reverse_domain_names_or_known_editors(): void {
		foreach ( array( 'vscode://anysphere.cursor-mcp/cb', 'vscode-insiders://x/cb', 'windsurf://x/cb', 'com.example.app:/oauth2redirect', 'io.github.someone.client://cb' ) as $uri ) {
			$this->assertNotEmpty( $this->register( array( $uri ) )['client_id'], $uri );
		}
		foreach ( array( 'myapp://callback', 'ms-settings:privacy', 'shell:startup', 'search-ms:query=x', 'x-apple.systempreferences:com.apple.preference', 'steam://run/1', 'zoommtg://zoom.us/join' ) as $uri ) {
			$this->assertOAuthError( 'invalid_redirect_uri', fn() => $this->register( array( $uri ) ) );
		}
	}

	public function test_native_app_scheme_must_match_exactly(): void {
		$client = $this->register( array( 'cursor://anysphere.cursor-mcp/oauth/callback' ) );
		$this->assertOAuthError(
			'invalid_redirect_uri',
			fn() => AuthorizationServer::validate_authorization_request( $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'redirect_uri' => 'cursor://anysphere.cursor-mcp/oauth/other' ) ) )
		);
	}

	public function test_bearer_is_ignored_when_a_posted_rest_route_overrides_the_path(): void {
		$tokens              = $this->connect();
		$_POST['rest_route'] = '/wp/v2/users';
		$user                = $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' );
		unset( $_POST['rest_route'] );
		$this->assertFalse( $user );
		$this->assertFalse( BearerAuth::is_authenticated() );
	}

	public function test_bearer_via_rest_route_query_only_works_through_the_front_controller(): void {
		$tokens             = $this->connect();
		$_GET['rest_route'] = '/site-switchboard/mcp';
		$outside            = $this->bearer_request( $tokens['access_token'], '/wp-admin/admin-ajax.php?rest_route=/site-switchboard/mcp' );
		$front              = $this->bearer_request( $tokens['access_token'], '/?rest_route=/site-switchboard/mcp' );
		unset( $_GET['rest_route'] );
		$this->assertFalse( $outside );
		$this->assertGreaterThan( 0, (int) $front );
	}

	public function test_a_token_cannot_dispatch_to_any_other_route(): void {
		$tokens = $this->connect();
		$this->assertGreaterThan( 0, (int) $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$blocked = BearerAuth::restrict_to_mcp_route( null, rest_get_server(), new \WP_REST_Request( 'GET', '/wp/v2/users' ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_wrong_audience', $blocked->get_error_code() );
		$this->assertNull( BearerAuth::restrict_to_mcp_route( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) ) );
	}

	public function test_rest_read_dispatches_internally_under_a_token_but_outside_requests_stay_blocked(): void {
		$tokens = $this->connect();
		$this->assertGreaterThan( 0, (int) $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$result = \RebelCode\SiteSwitchboard\Abilities\RestRead::read( array( 'route' => '/wp/v2/types' ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'site_switchboard_wrong_audience', BearerAuth::restrict_to_mcp_route( null, rest_get_server(), new \WP_REST_Request( 'GET', '/wp/v2/users' ) )->get_error_code() );
	}

	public function test_consent_errors_on_a_followed_link_do_not_redirect(): void {
		$client                    = $this->register();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'code_challenge_method' => 'plain' ) );
		ConsentScreen::handle();
		ob_start();
		ConsentScreen::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'Return to 127.0.0.1', $html );
		$this->assertStringContainsString( 'notice-error', $html );
	}

	public function test_consent_keeps_a_native_app_redirect_uri_intact(): void {
		$client                    = $this->register( array( 'cursor://anysphere.cursor-mcp/oauth/callback' ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'redirect_uri' => 'cursor://anysphere.cursor-mcp/oauth/callback' ) );
		ConsentScreen::handle();
		ob_start();
		ConsentScreen::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'cursor://anysphere.cursor-mcp/oauth/callback', $html );
		$this->assertStringContainsString( 'the app that opens cursor://anysphere.cursor-mcp links on your device', $html );
	}

	public function test_consent_shows_where_access_goes_and_that_the_app_is_unverified(): void {
		$client                    = $this->register( array( 'https://agent.example.org/oauth/callback' ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), array( 'redirect_uri' => 'https://agent.example.org/oauth/callback' ) );
		ConsentScreen::handle();
		ob_start();
		ConsentScreen::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertMatchesRegularExpression( '#site-switchboard-consent-destination[^>]*>[^<]*<strong>agent\.example\.org</strong>#', $html );
		$this->assertStringContainsString( 'site-switchboard-unverified', $html );
		$this->assertLessThan( strpos( $html, 'App</th>' ), strpos( $html, 'site-switchboard-consent-destination' ), 'the destination comes before the app name' );
	}

	public function test_wrong_resource_is_rejected(): void {
		$client = $this->register();
		$error  = $this->authorization_error( $client, array( 'resource' => 'https://other.example/mcp' ) );
		$this->assertSame( 'invalid_target', $error->error() );
	}

	public function test_expired_access_token_is_rejected_with_a_challenge(): void {
		global $wpdb;
		$tokens = $this->connect();
		$wpdb->update( Schema::table( 'oauth_tokens' ), array( 'expires_at' => time() - 10 ), array( 'token_hash' => hash( 'sha256', $tokens['access_token'] ) ) );

		$this->assertFalse( $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$error = BearerAuth::authentication_errors( null );
		$this->assertWPError( $error );
		$this->assertSame( 401, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'expired', $error->get_error_message() );
		$this->assertStringContainsString( 'error="invalid_token"', BearerAuth::challenge() );
	}

	public function test_revoked_tokens_stop_working(): void {
		$tokens = $this->connect();
		AuthorizationServer::revoke( array( 'token' => $tokens['refresh_token'] ) );

		$this->assertFalse( $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$this->assertOAuthError( 'invalid_grant', fn() => $this->refresh( $tokens ) );
		$this->assertSame( array(), Store::list_grants() );
	}

	public function test_revoking_with_another_clients_id_is_refused_and_logged(): void {
		$tokens = $this->connect();
		AuthorizationServer::revoke(
			array(
				'token'     => $tokens['refresh_token'],
				'client_id' => 'someone-else',
			)
		);
		$this->assertNotSame( array(), Store::list_grants(), 'the grant stays' );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'oauth_revoke_mismatch'" ) );
	}

	public function test_admin_revoke_ends_the_connection(): void {
		$tokens = $this->connect();
		$grants = Store::list_grants();
		$this->assertCount( 1, $grants );

		Store::revoke_family( (string) $grants[0]['family_id'], 'admin_revoked' );
		$this->assertFalse( $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$this->assertSame( array(), Store::list_grants() );
	}

	public function test_refresh_rotates_and_reuse_revokes_the_family(): void {
		$first  = $this->connect();
		$second = $this->refresh( $first );

		$this->assertNotSame( $first['refresh_token'], $second['refresh_token'] );
		$this->assertNotSame( $first['access_token'], $second['access_token'] );
		$this->assertSame( $this->admin_id, $this->bearer_request( $second['access_token'], '/wp-json/site-switchboard/mcp' ) );

		$this->age_refresh_token( $first['refresh_token'], AuthorizationServer::REFRESH_GRACE + 1 );
		$this->assertOAuthError( 'invalid_grant', fn() => $this->refresh( $first ) );

		$this->assertFalse( $this->bearer_request( $second['access_token'], '/wp-json/site-switchboard/mcp' ) );
		$this->assertOAuthError( 'invalid_grant', fn() => $this->refresh( $second ) );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'oauth_refresh_replay'" ) );
	}

	public function test_an_approval_survives_an_access_token_refresh_in_the_same_family(): void {
		$profile = Repository::get(
			Repository::create(
				array(
					'name'          => 'Refresh',
					'preset'        => Presets::FULL,
					'approval_mode' => 'ask-all-writes',
					'user_id'       => $this->admin_id,
				)
			)
		);
		$input = array( 'post_id' => 9, 'title' => 'after refresh' );
		$first = $this->connect();

		$held = $this->guarded_bearer_call( $first['access_token'], $profile, $input );
		$this->assertInstanceOf( GuardException::class, $held );
		$this->assertTrue( Guard::decide( (int) $held->approval_id(), Guard::STATUS_APPROVED, $this->admin_id ) );

		$other = $this->guarded_bearer_call( $this->connect()['access_token'], $profile, $input );
		$this->assertInstanceOf( GuardException::class, $other, 'control: another connection asks again' );

		$second = $this->refresh( $first );
		$this->assertNotSame( $first['access_token'], $second['access_token'] );
		$this->assertNull( $this->guarded_bearer_call( $second['access_token'], $profile, $input ), 'the refreshed token uses the approval' );
		$this->assertSame( Guard::STATUS_EXECUTED, (string) Guard::get_approval( (int) $held->approval_id() )['status'] );
	}

	/**
	 * @param array<string,mixed> $profile
	 * @param array<string,mixed> $input
	 */
	private function guarded_bearer_call( string $token, array $profile, array $input ): ?GuardException {
		$this->assertSame( $this->admin_id, $this->bearer_request( $token, '/wp-json/site-switchboard/mcp' ) );
		Profiles::activate( $profile );
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Authorization', 'Bearer ' . $token );
		Context::set( Context::from_request( $request ) );
		Guard::end_call();
		try {
			Guard::check( 'site-switchboard/update-post', $input, false );
		} catch ( GuardException $e ) {
			return $e;
		} finally {
			Guard::end_call();
		}
		return null;
	}

	public function test_a_refresh_reused_within_seconds_gets_no_token_and_keeps_the_connection(): void {
		$first  = $this->connect();
		$second = $this->refresh( $first );

		try {
			$this->refresh( $first );
			$this->fail( 'Expected OAuthError invalid_grant' );
		} catch ( OAuthError $e ) {
			$this->assertSame( 'invalid_grant', $e->error() );
			$this->assertStringContainsString( 'newest refresh token', $e->getMessage() );
		}
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'oauth_refresh_reuse'" ) );
		$this->assertSame( 0, $this->count_rows( 'audit', "event = 'oauth_refresh_replay'" ) );
		$this->assertCount( 1, Store::list_grants(), 'the connection stays' );
		$this->assertSame( $this->admin_id, $this->bearer_request( $second['access_token'], '/wp-json/site-switchboard/mcp' ) );

		$third = $this->refresh( $second );
		$this->assertNotSame( $second['refresh_token'], $third['refresh_token'], 'the newest token still refreshes' );
	}

	public function test_authorization_code_is_single_use(): void {
		$client   = $this->register();
		$verifier = $this->verifier();
		$code     = $this->authorize( $client, $verifier );
		$tokens   = $this->exchange( $client, $code, $verifier );

		$this->assertOAuthError( 'invalid_grant', fn() => $this->exchange( $client, $code, $verifier ) );
		$this->assertFalse( $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
	}

	public function test_role_ceiling_blocks_a_capability_the_user_has(): void {
		$this->assertTrue( current_user_can( 'manage_options' ) );
		$tokens = $this->connect( 'editor' );

		$this->assertSame( $this->admin_id, $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
		wp_set_current_user( $this->admin_id );

		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertFalse( current_user_can( 'activate_plugins' ) );
		$this->assertTrue( current_user_can( 'edit_others_posts' ) );
		$this->assertTrue( Server::transport_permission_check() );

		BearerAuth::reset();
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	public function test_ceiling_choices_never_exceed_the_users_role(): void {
		$editor  = get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$allowed = RoleCeiling::allowed_roles( $editor );

		$this->assertArrayNotHasKey( 'administrator', $allowed );
		$this->assertArrayHasKey( 'editor', $allowed );
		$this->assertArrayHasKey( 'author', $allowed );
		$this->assertSame( 'editor', RoleCeiling::default_role( $editor ) );
		$this->assertArrayHasKey( 'administrator', RoleCeiling::allowed_roles( get_userdata( $this->admin_id ) ) );
		$this->assertSame( 'editor', RoleCeiling::default_role( get_userdata( $this->admin_id ) ) );
	}

	public function test_a_capability_only_non_administrator_roles_hold_does_not_hide_a_role_from_a_site_administrator(): void {
		add_role( 'site_switchboard_seo_editor', 'SEO editor', array( 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'site_switchboard_editor_only' => true ) );
		get_role( 'administrator' )->add_cap( 'site_switchboard_admin_only' );
		add_role( 'site_switchboard_admin_extra', 'Admin extra', array( 'read' => true, 'site_switchboard_admin_only' => true ) );

		$editor = get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertArrayHasKey( 'site_switchboard_seo_editor', RoleCeiling::allowed_roles( $editor ), 'nothing above an administrator in it' );
		$this->assertArrayNotHasKey( 'site_switchboard_admin_extra', RoleCeiling::allowed_roles( $editor ), 'a capability administrators hold that this editor does not' );
		$this->assertArrayNotHasKey( 'administrator', RoleCeiling::allowed_roles( $editor ) );

		get_role( 'administrator' )->remove_cap( 'site_switchboard_admin_only' );
		remove_role( 'site_switchboard_seo_editor' );
		remove_role( 'site_switchboard_admin_extra' );
	}

	public function test_token_stops_working_when_user_loses_the_transport_capability(): void {
		$tokens = $this->connect();
		get_userdata( $this->admin_id )->set_role( 'editor' );

		$this->assertFalse( $this->bearer_request( $tokens['access_token'], '/wp-json/site-switchboard/mcp' ) );
	}

	public function test_application_password_still_works(): void {
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		list( $password ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'agent' ) );

		$user = get_userdata( $this->admin_id );
		$_SERVER['PHP_AUTH_USER'] = $user->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = '/wp-json/site-switchboard/mcp';
		unset( $_SERVER['HTTP_AUTHORIZATION'] );

		$this->assertSame( $this->admin_id, apply_filters( 'determine_current_user', false ) );
		$this->assertFalse( BearerAuth::is_authenticated() );
		$this->assertSame( 'app-password', apply_filters( 'site_switchboard_context_client_id', 'app-password', new \WP_REST_Request() ) );

		wp_set_current_user( $this->admin_id );
		$this->assertFalse( current_user_can( 'manage_options' ), 'the default role ceiling applies to Application Passwords too' );
		$this->assertTrue( current_user_can( 'edit_others_posts' ) );
		$this->assertTrue( Server::transport_permission_check() );
	}

	public function test_unauthenticated_mcp_request_gets_resource_metadata_challenge(): void {
		wp_set_current_user( 0 );
		$request  = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$response = rest_get_server()->dispatch( $request );
		$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );

		$this->assertSame( 401, $response->get_status() );
		$this->assertStringStartsWith( 'Bearer resource_metadata="', $response->get_headers()['WWW-Authenticate'] );

		$other = new \WP_REST_Request( 'GET', '/site-switchboard/v1/oauth/protected-resource' );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', apply_filters( 'rest_post_dispatch', rest_get_server()->dispatch( $other ), rest_get_server(), $other )->get_headers() );
	}

	public function test_rest_endpoints_speak_oauth_json(): void {
		$register = new \WP_REST_Request( 'POST', '/site-switchboard/v1/oauth/register' );
		$register->set_header( 'Content-Type', 'application/json' );
		$register->set_body( wp_json_encode( array( 'client_name' => 'REST client', 'redirect_uris' => array( self::REDIRECT ) ) ) );
		$response = rest_get_server()->dispatch( $register );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'none', $response->get_data()['token_endpoint_auth_method'] );

		$token = new \WP_REST_Request( 'POST', '/site-switchboard/v1/oauth/token' );
		$token->set_body_params( array( 'grant_type' => 'authorization_code', 'code' => 'nope', 'client_id' => $response->get_data()['client_id'], 'code_verifier' => $this->verifier(), 'redirect_uri' => self::REDIRECT ) );
		$response = rest_get_server()->dispatch( $token );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_grant', $response->get_data()['error'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	public function test_well_known_paths_are_recognised(): void {
		$wp = new \WP();

		$_SERVER['REQUEST_URI'] = '/.well-known/oauth-protected-resource/wp-json/site-switchboard/mcp';
		$this->assertSame( array( 'prm', '/wp-json/site-switchboard/mcp' ), WellKnown::match( $wp ) );

		$_SERVER['REQUEST_URI'] = '/.well-known/oauth-authorization-server';
		$this->assertSame( array( 'asm', '' ), WellKnown::match( $wp ) );

		$_SERVER['REQUEST_URI'] = '/.well-known/openid-configuration';
		$this->assertNull( WellKnown::match( $wp ) );
	}

	/*
	 * Helpers.
	 */

	/**
	 * @param array<int,string> $uris
	 * @return array<string,mixed>
	 */
	private function register( array $uris = array( self::REDIRECT ) ): array {
		return AuthorizationServer::register_client(
			array(
				'client_name'   => 'Test client',
				'redirect_uris' => $uris,
			)
		);
	}

	private function verifier(): string {
		return wp_generate_password( 64, false );
	}

	/**
	 * @param array<string,mixed> $client
	 * @param array<string,string> $overrides
	 * @return array<string,string>
	 */
	private function authorization_params( array $client, string $challenge, array $overrides = array() ): array {
		return array_merge(
			array(
				'response_type'         => 'code',
				'client_id'             => $client['client_id'],
				'redirect_uri'          => self::REDIRECT,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'state'                 => 'xyz',
				'resource'              => Endpoints::resource(),
			),
			$overrides
		);
	}

	/**
	 * @param array<string,mixed> $client
	 */
	private function authorize( array $client, string $verifier, string $role = 'editor' ): string {
		$request = AuthorizationServer::validate_authorization_request( $this->authorization_params( $client, Pkce::challenge_for( $verifier ) ) );
		$url     = AuthorizationServer::approve( $request, $this->admin_id, $role );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'xyz', $query['state'] );
		$this->assertStringStartsWith( self::REDIRECT . '?', $url );
		return (string) $query['code'];
	}

	/**
	 * @param array<string,mixed>  $client
	 * @param array<string,string> $overrides
	 */
	private function authorization_error( array $client, array $overrides ): RedirectableError {
		try {
			AuthorizationServer::validate_authorization_request( $this->authorization_params( $client, Pkce::challenge_for( $this->verifier() ), $overrides ) );
		} catch ( RedirectableError $e ) {
			return $e;
		}
		$this->fail( 'Expected the authorization request to be refused.' );
	}

	/**
	 * @param array<string,mixed> $client
	 * @return array<string,mixed>
	 */
	private function exchange( array $client, string $code, string $verifier, string $redirect_uri = self::REDIRECT ): array {
		return AuthorizationServer::token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $client['client_id'],
				'code_verifier' => $verifier,
				'redirect_uri'  => $redirect_uri,
				'resource'      => Endpoints::resource(),
			)
		) + array( 'client_id' => $client['client_id'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function connect( string $role = 'editor' ): array {
		$client   = $this->register();
		$verifier = $this->verifier();
		return $this->exchange( $client, $this->authorize( $client, $verifier, $role ), $verifier );
	}

	/**
	 * @param array<string,mixed> $tokens
	 * @return array<string,mixed>
	 */
	private function refresh( array $tokens ): array {
		return AuthorizationServer::token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $tokens['refresh_token'],
				'client_id'     => $tokens['client_id'],
			)
		) + array( 'client_id' => $tokens['client_id'] );
	}

	private function age_refresh_token( string $token, int $seconds ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = used_at - %d WHERE token_hash = %s', Schema::table( 'oauth_tokens' ), $seconds, Store::hash( $token ) ) );
	}

	/**
	 * Run `determine_current_user` the way WordPress does for a request to $path.
	 *
	 * @return int|false
	 */
	private function bearer_request( string $token, string $path ) {
		BearerAuth::reset();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$_SERVER['REQUEST_URI']        = $path;
		unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		return BearerAuth::determine_current_user( false );
	}

	private function assertOAuthError( string $expected, callable $callback ): void {
		try {
			$callback();
		} catch ( OAuthError $e ) {
			$this->assertSame( $expected, $e->error() );
			return;
		}
		$this->fail( 'Expected OAuthError ' . $expected );
	}
}
