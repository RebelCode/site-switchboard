<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Connect\Clients;
use RebelCode\SiteSwitchboard\Admin\Connect\Page;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Doctor\Checks;
use RebelCode\SiteSwitchboard\Doctor\Doctor;
use RebelCode\SiteSwitchboard\Doctor\Fixes;
use RebelCode\SiteSwitchboard\Doctor\Htaccess;
use RebelCode\SiteSwitchboard\Doctor\Http;
use RebelCode\SiteSwitchboard\Doctor\Probe;
use RebelCode\SiteSwitchboard\Doctor\Vendors;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

class Test_Doctor extends TestCase {

	private string $htaccess = '';

	public function set_up(): void {
		parent::set_up();
		delete_option( Doctor::OPTION );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( SITE_SWITCHBOARD_FILE ) => time() ) );
		}
		$this->htaccess = wp_tempnam( 'htaccess' );
		file_put_contents( $this->htaccess, "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n" );
		add_filter( 'site_switchboard_htaccess_path', array( $this, 'htaccess_path' ) );
	}

	public function tear_down(): void {
		remove_filter( 'site_switchboard_htaccess_path', array( $this, 'htaccess_path' ) );
		if ( is_file( $this->htaccess ) ) {
			unlink( $this->htaccess );
		}
		parent::tear_down();
	}

	public function htaccess_path(): string {
		return $this->htaccess;
	}

	/**
	 * @param mixed               $json
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	private function resp( int $code, $json = null, array $headers = array(), ?string $body = null, string $error = '' ): array {
		if ( null === $body ) {
			$body = null === $json ? '' : wp_json_encode( $json );
		}
		return array(
			'error'   => $error,
			'code'    => $code,
			'headers' => $headers,
			'body'    => $body,
			'json'    => $json,
			'is_html' => (bool) preg_match( '/<html|<!doctype/i', $body ),
		);
	}

	private function html( int $code = 404 ): array {
		return $this->resp( $code, null, array(), '<!DOCTYPE html><html><body>Not found</body></html>' );
	}

	/**
	 * @param callable(string,array):(array|null) $handler Return [code, headers, body] or null for a transport error.
	 */
	private function mock_http( callable $handler ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $handler ) {
				$out = $handler( $url, $args );
				if ( null === $out ) {
					return new \WP_Error( 'http_request_failed', 'cURL error 7: connection refused' );
				}
				return array(
					'headers'  => $out[1],
					'body'     => $out[2],
					'response' => array(
						'code'    => $out[0],
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * A healthy site: every loopback answers as it should.
	 */
	private function healthy_handler(): callable {
		return function ( string $url, array $args ): array {
			$url = rawurldecode( $url );
			if ( false !== strpos( $url, 'site-switchboard/probe' ) ) {
				$received = isset( $args['headers']['Authorization'] );
				return array( 200, array( 'cache-control' => 'no-store' ), wp_json_encode( array( 'authorization' => $received ? 'received' : 'missing', 'via' => $received ? 'direct' : '' ) ) );
			}
			if ( false !== strpos( $url, 'site-switchboard/mcp' ) ) {
				return array( 200, array(), wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array( 'protocolVersion' => '2025-06-18' ) ) ) );
			}
			if ( false !== strpos( $url, '.well-known/oauth-protected-resource' ) ) {
				return array( 200, array(), wp_json_encode( array( 'resource' => \RebelCode\SiteSwitchboard\Auth\Endpoints::resource() ) ) );
			}
			if ( false !== strpos( $url, '.well-known' ) ) {
				return array( 200, array(), wp_json_encode( array( 'issuer' => \RebelCode\SiteSwitchboard\Auth\Endpoints::issuer() ) ) );
			}
			if ( false !== strpos( $url, 'wp-json' ) || false !== strpos( $url, 'rest_route' ) ) {
				return array( 200, array(), wp_json_encode( array( 'namespaces' => array( 'wp/v2' ) ) ) );
			}
			return array( 200, array(), '<html><body>home</body></html>' );
		};
	}

	private function status( array $results, string $id ): string {
		foreach ( $results as $result ) {
			if ( $result['id'] === $id ) {
				return $result['status'];
			}
		}
		return 'missing';
	}

	// Loopback.

	public function test_loopback_pass_warn_fail(): void {
		$this->assertSame( 'pass', Checks::loopback( $this->resp( 200, null, array(), 'ok' ) )['status'] );
		$this->assertSame( 'warn', Checks::loopback( $this->resp( 403, null, array(), 'no' ) )['status'] );
		$fail = Checks::loopback( $this->resp( 0, null, array(), '', 'cURL error 7' ) );
		$this->assertSame( 'fail', $fail['status'] );
		$this->assertStringContainsString( 'cURL error 7', $fail['message'] );
	}

	public function test_http_wrapper_normalises_errors_and_json(): void {
		$this->mock_http( static fn() => null );
		$bad = Http::request( 'http://example.test/' );
		$this->assertSame( 0, $bad['code'] );
		$this->assertNotSame( '', $bad['error'] );

		remove_all_filters( 'pre_http_request' );
		$this->mock_http( static fn() => array( 200, array( 'CF-Ray' => 'abc' ), '{"a":1}' ) );
		$ok = Http::request( 'http://example.test/' );
		$this->assertSame( array( 'a' => 1 ), $ok['json'] );
		$this->assertSame( 'abc', $ok['headers']['cf-ray'] );
		$this->assertFalse( $ok['is_html'] );
	}

	// Permalinks.

	public function test_permalinks(): void {
		$this->assertSame( 'pass', Checks::permalinks( '/%postname%/' )['status'] );
		$this->assertSame( 'fail', Checks::permalinks( '' )['status'] );
	}

	// HTTPS.

	public function test_https_branches(): void {
		$ssl = array( 'HTTPS' => 'on' );
		$this->assertSame( 'pass', Checks::https( 'https://a.test', 'https://a.test', $ssl, false )['status'] );

		$proxy = Checks::https( 'https://a.test', 'https://a.test', array( 'HTTP_CF_VISITOR' => '{"scheme":"https"}' ), false );
		$this->assertSame( 'fail', $proxy['status'] );
		$this->assertStringContainsString( 'HTTP_X_FORWARDED_PROTO', $proxy['snippet'] );
		$this->assertStringContainsString( 'Flexible', implode( ' ', $proxy['steps'] ) );

		$this->assertSame( 'pass', Checks::https( 'https://a.test', 'https://a.test', array( 'SERVER_PORT' => '443' ), false )['status'] );
		$this->assertSame( 'fail', Checks::https( 'http://a.test', 'http://a.test', array(), false )['status'] );
		$this->assertSame( 'warn', Checks::https( 'http://localhost', 'http://localhost', array(), true )['status'] );
		$this->assertSame( 'warn', Checks::https( 'https://a.test', 'http://a.test', $ssl, false )['status'] );
	}

	// REST.

	public function test_rest_reachable_branches(): void {
		$this->assertSame( 'pass', Checks::rest_reachable( $this->resp( 200, array( 'namespaces' => array() ) ), '/%postname%/' )['status'] );

		$stale = Checks::rest_reachable( $this->html( 404 ), '/%postname%/' );
		$this->assertSame( 'fail', $stale['status'] );
		$this->assertContains( Fixes::FLUSH, $stale['fixes'] );

		$this->assertSame( 'fail', Checks::rest_reachable( $this->html( 200 ), '/%postname%/' )['status'] );
		$this->assertSame( 'fail', Checks::rest_reachable( $this->resp( 401, array( 'code' => 'rest_cannot_access' ) ), '/%postname%/' )['status'] );
		$this->assertSame( 'warn', Checks::rest_reachable( $this->resp( 301, null, array( 'location' => 'https://a.test/wp-json/' ), '' ), '/%postname%/' )['status'] );
		$this->assertSame( 'fail', Checks::rest_reachable( $this->resp( 0, null, array(), '', 'timeout' ), '' )['status'] );
		$this->assertSame( 'fail', Checks::rest_reachable( $this->resp( 500, array( 'x' => 1 ) ), '/%postname%/' )['status'] );
	}

	// MCP initialize.

	public function test_initialize_branches(): void {
		$ok = array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array( 'protocolVersion' => '2025-06-18' ) );
		$this->assertSame( 'pass', Checks::mcp_initialize( $this->resp( 200, $ok ) )['status'] );

		$sse = $this->resp( 200, null, array(), "event: message\ndata: " . wp_json_encode( $ok ) . "\n\n" );
		$this->assertSame( 'pass', Checks::mcp_initialize( $sse )['status'] );

		$missing = Checks::mcp_initialize( $this->resp( 404, array( 'code' => 'rest_no_route' ) ) );
		$this->assertSame( 'fail', $missing['status'] );
		$this->assertContains( Fixes::FLUSH, $missing['fixes'] );

		$challenge = array( 'www-authenticate' => 'Bearer resource_metadata="https://a.test/.well-known/oauth-protected-resource"' );
		$this->assertSame( 'pass', Checks::mcp_initialize( $this->resp( 401, array( 'code' => 'rest_forbidden' ), $challenge ) )['status'] );
		$no_header = Checks::mcp_initialize( $this->resp( 401, array( 'code' => 'rest_forbidden' ) ) )['status'];
		$this->assertSame( class_exists( '\RebelCode\SiteSwitchboard\Auth\Endpoints' ) ? 'warn' : 'pass', $no_header );
		$this->assertSame( 'fail', Checks::mcp_initialize( $this->html( 403 ) )['status'] );
		$this->assertSame( 'fail', Checks::mcp_initialize( $this->resp( 0, null, array(), '', 'refused' ) )['status'] );
		$this->assertSame( 'fail', Checks::mcp_initialize( $this->resp( 500, array( 'error' => 'x' ) ) )['status'] );
	}

	// Authorization header.

	public function test_auth_header_branches(): void {
		$received = $this->resp( 200, array( 'authorization' => 'received', 'via' => 'direct' ) );
		$missing  = $this->resp( 200, array( 'authorization' => 'missing', 'via' => '' ) );

		$this->assertSame( 'pass', Checks::auth_header( $received, false, true, true )['status'] );

		$apache = Checks::auth_header( $missing, false, true, true );
		$this->assertSame( 'fail', $apache['status'] );
		$this->assertContains( Fixes::HTACCESS_ADD, $apache['fixes'] );
		$this->assertStringContainsString( 'HTTP_AUTHORIZATION', $apache['snippet'] );

		$readonly = Checks::auth_header( $missing, false, false, true );
		$this->assertNotContains( Fixes::HTACCESS_ADD, $readonly['fixes'] );
		$this->assertStringContainsString( 'not writable', implode( ' ', $readonly['steps'] ) );

		$nginx = Checks::auth_header( $missing, false, true, false );
		$this->assertSame( array(), $nginx['fixes'] );
		$this->assertStringContainsString( 'fastcgi_param HTTP_AUTHORIZATION', $nginx['snippet'] );

		$still = Checks::auth_header( $missing, true, true, true );
		$this->assertSame( 'fail', $still['status'] );
		$this->assertContains( Fixes::HTACCESS_REMOVE, $still['fixes'] );
		$this->assertStringContainsString( 'above .htaccess', implode( ' ', $still['steps'] ) );

		$redirect = Checks::auth_header( $this->resp( 200, array( 'authorization' => 'received', 'via' => 'redirect' ) ), false, true, true );
		$this->assertSame( 'warn', $redirect['status'] );

		$this->assertSame( 'fail', Checks::auth_header( $this->html( 403 ), false, true, true )['status'] );
	}

	public function test_probe_inspect_and_route(): void {
		$this->assertWPError( Probe::respond( new \WP_REST_Request( 'GET', '/site-switchboard/probe' ) ), 'no hash, no answer' );
		$with = new \WP_REST_Request( 'GET', '/site-switchboard/probe' );
		$with->set_param( 'h', hash( 'sha256', 'x' ) );
		$this->assertSame( 'site-switchboard', Probe::respond( $with )->get_data()['plugin'] );
		$value = Probe::test_value( 'abc123' );
		$hash  = hash( 'sha256', $value );
		$this->assertSame( 'missing', Probe::inspect( array(), $hash )['state'] );
		$this->assertSame( array( 'state' => 'received', 'via' => 'direct' ), Probe::inspect( array( 'HTTP_AUTHORIZATION' => $value ), $hash ) );
		$this->assertSame( 'redirect', Probe::inspect( array( 'REDIRECT_HTTP_AUTHORIZATION' => $value ), $hash )['via'] );
		$this->assertSame( 'altered', Probe::inspect( array( 'HTTP_AUTHORIZATION' => 'Basic xyz' ), $hash )['state'] );

		wp_set_current_user( 0 );
		$_SERVER['HTTP_AUTHORIZATION'] = $value;
		$request = new \WP_REST_Request( 'GET', '/site-switchboard/probe' );
		$request->set_param( 'h', $hash );
		$ok = rest_do_request( $request );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$missing = rest_do_request( $request );

		$this->assertSame( 'received', $ok->get_data()['authorization'] );
		$this->assertSame( 'missing', $missing->get_data()['authorization'] );
		$filtered = apply_filters( 'rest_post_dispatch', $missing, rest_get_server(), new \WP_REST_Request( 'GET', '/site-switchboard/probe' ) );
		$this->assertStringContainsString( 'no-store', $filtered->get_headers()['Cache-Control'] ?? '' );
		$other = apply_filters( 'rest_post_dispatch', new \WP_REST_Response( array() ), rest_get_server(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertStringNotContainsString( 'no-store', $other->get_headers()['Cache-Control'] ?? '' );
	}

	public function test_our_routes_are_marked_uncacheable(): void {
		$fired = 0;
		add_action(
			'litespeed_control_set_nocache',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		Probe::mark_uncacheable( null, rest_get_server(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( 0, $fired );
		Probe::mark_uncacheable( null, rest_get_server(), new \WP_REST_Request( 'POST', '/site-switchboard/mcp' ) );
		$this->assertSame( 1, $fired );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );

		$uris = apply_filters( 'rocket_cache_reject_uri', array( '/x' ) );
		$this->assertContains( '/wp-json/site-switchboard/(.*)', $uris );
		$this->assertContains( '/.well-known/oauth-(.*)', $uris );
	}

	// .well-known.

	public function test_wellknown_branches(): void {
		$json = $this->resp( 200, array( 'issuer' => 'x' ) );
		$this->assertSame( 'pass', Checks::wellknown( array( 'resource' => $json, 'server' => $json ), false, '/%postname%/' )['status'] );

		$broken = Checks::wellknown( array( 'resource' => $this->html( 404 ), 'server' => $json ), false, '/%postname%/' );
		$this->assertSame( 'fail', $broken['status'] );
		$this->assertStringContainsString( 'web page', $broken['message'] );
		$this->assertContains( Fixes::FALLBACK_ON, $broken['fixes'] );
		$this->assertContains( Fixes::FLUSH, $broken['fixes'] );

		$plain = Checks::wellknown( array( 'resource' => $this->html( 404 ), 'server' => $this->html( 404 ) ), false, '' );
		$this->assertNotContains( Fixes::FLUSH, $plain['fixes'] );

		$not_json = Checks::wellknown( array( 'resource' => $this->resp( 404, array( 'code' => 'rest_no_route' ) ), 'server' => $json ), false, '/x/' );
		$this->assertSame( 'fail', $not_json['status'] );
		$this->assertStringNotContainsString( 'web page', $not_json['message'] );

		$using_fallback = Checks::wellknown( array( 'resource' => $this->html( 404 ), 'server' => $this->html( 404 ) ), true, '/x/' );
		$this->assertSame( 'warn', $using_fallback['status'] );
		$this->assertContains( Fixes::FALLBACK_OFF, $using_fallback['fixes'] );

		$this->assertSame( 'fail', Checks::wellknown( array( 'resource' => $this->resp( 0, null, array(), '', 'x' ), 'server' => $json ), false, '/x/' )['status'] );
	}

	// Cache.

	public function test_cache_branches(): void {
		$clean = $this->resp( 200, array( 'a' => 1 ), array( 'cache-control' => 'no-store' ) );
		$this->assertSame( 'pass', Checks::cache( array( $clean, $clean ) )['status'] );

		$hit = $this->resp( 200, array( 'a' => 1 ), array( 'cf-cache-status' => 'HIT', 'age' => '40' ) );
		$fail = Checks::cache( array( $clean, $hit ) );
		$this->assertSame( 'fail', $fail['status'] );
		$this->assertStringContainsString( 'cf-cache-status: HIT', $fail['message'] );

		$ls = $this->resp( 200, array(), array( 'x-litespeed-cache' => 'hit' ) );
		$this->assertSame( 'fail', Checks::cache( array( $clean, $ls ) )['status'] );

		$public = $this->resp( 200, array(), array( 'cache-control' => 'public, max-age=300' ) );
		$this->assertSame( 'warn', Checks::cache( array( $clean, $public ) )['status'] );

		$err = $this->resp( 0, null, array(), '', 'boom' );
		$this->assertSame( 'warn', Checks::cache( array( $clean, $err ) )['status'] );
	}

	// Vendors.

	public function test_vendor_detection(): void {
		$cf = Vendors::detect( array( 'cf-ray' => '1-AMS', 'cf-mitigated' => 'challenge' ), '', array(), array() );
		$this->assertTrue( $cf['cloudflare']['challenge'] );

		$cf_req = Vendors::detect( array(), '', array(), array( 'HTTP_CF_RAY' => 'x' ) );
		$this->assertFalse( $cf_req['cloudflare']['challenge'] );

		$sg = Vendors::detect( array(), '<a href="/.well-known/sgcaptcha/">', array( 'sg-security/sg-security.php' ), array() );
		$this->assertTrue( $sg['siteground']['challenge'] );

		$wf = Vendors::detect( array(), '', array( 'wordfence/wordfence.php' ), array() );
		$this->assertArrayHasKey( 'wordfence', $wf );
		$this->assertArrayHasKey( 'wordfence', Vendors::detect( array(), 'Your access to this site has been limited', array(), array() ) );

		$this->assertArrayHasKey( 'litespeed', Vendors::detect( array( 'server' => 'LiteSpeed' ), '', array(), array() ) );
		$this->assertArrayHasKey( 'litespeed', Vendors::detect( array(), '', array( 'litespeed-cache/litespeed-cache.php' ), array() ) );
		$this->assertArrayHasKey( 'sucuri', Vendors::detect( array( 'x-sucuri-id' => '1' ), '', array(), array() ) );
		$this->assertArrayHasKey( 'solid', Vendors::detect( array(), '', array( 'better-wp-security/better-wp-security.php' ), array() ) );
		$this->assertSame( array(), Vendors::detect( array( 'server' => 'nginx' ), '<html>', array( 'akismet/akismet.php' ), array() ) );
	}

	public function test_vendor_results(): void {
		$none = Checks::vendors( array() );
		$this->assertSame( 'pass', $none[0]['status'] );

		$results = Checks::vendors( Vendors::detect( array( 'cf-ray' => '1', 'cf-mitigated' => 'challenge' ), '', array( 'wordfence/wordfence.php' ), array() ) );
		$by_id   = array_column( $results, null, 'id' );
		$this->assertSame( 'fail', $by_id['vendor_cloudflare']['status'] );
		$this->assertSame( 'warn', $by_id['vendor_wordfence']['status'] );
		$this->assertStringContainsString( 'starts_with(http.request.uri.path', $by_id['vendor_cloudflare']['snippet'] );
		$this->assertNotEmpty( $by_id['vendor_cloudflare']['docs'] );

		foreach ( array_keys( Vendors::labels() ) as $vendor ) {
			$this->assertNotSame( '', Vendors::guidance( $vendor )['message'], $vendor );
		}
	}

	// .htaccess.

	public function test_htaccess_add_and_remove_keep_other_rules(): void {
		$this->assertFalse( Htaccess::is_applied() );

		$this->assertTrue( Htaccess::add() );
		$content = (string) file_get_contents( $this->htaccess );
		$this->assertStringContainsString( '# BEGIN Site Switchboard', $content );
		$this->assertStringContainsString( 'SetEnvIf Authorization', $content );
		$this->assertStringContainsString( '# BEGIN WordPress', $content );
		$this->assertTrue( Htaccess::is_applied() );

		Htaccess::add();
		$this->assertSame( 1, substr_count( (string) file_get_contents( $this->htaccess ), '# BEGIN Site Switchboard' ) );

		$this->assertTrue( Htaccess::remove() );
		$content = (string) file_get_contents( $this->htaccess );
		$this->assertStringNotContainsString( 'SetEnvIf', $content );
		$this->assertStringNotContainsString( 'Site Switchboard', $content );
		$this->assertStringContainsString( "# BEGIN WordPress\nRewriteEngine On\n# END WordPress", $content );
		$this->assertFalse( Htaccess::is_applied() );
	}

	public function test_htaccess_refuses_unwritable_file(): void {
		chmod( $this->htaccess, 0444 );
		if ( is_writable( $this->htaccess ) ) {
			$this->markTestSkipped( 'Running as a user that ignores file modes.' );
		}
		$this->assertFalse( Htaccess::can_write() );
		$this->assertFalse( Htaccess::add() );
		$this->assertStringNotContainsString( 'Site Switchboard', (string) file_get_contents( $this->htaccess ) );
	}

	// Fixes: capability, nonce, behaviour.

	public function test_fix_rejects_non_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$result = Fixes::process( Fixes::HTACCESS_ADD, wp_create_nonce( Fixes::NONCE ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_forbidden', $result->get_error_code() );
		$this->assertFalse( Htaccess::is_applied() );
	}

	public function test_fix_rejects_bad_or_missing_nonce(): void {
		foreach ( array( '', 'nonsense', wp_create_nonce( 'other_action' ) ) as $nonce ) {
			$result = Fixes::process( Fixes::FALLBACK_ON, $nonce );
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_bad_nonce', $result->get_error_code() );
		}
		$this->assertFalse( Fixes::fallback_forced() );
		$this->assertFalse( Htaccess::is_applied() );
	}

	public function test_fix_rejects_unknown_action(): void {
		$result = Fixes::process( 'rm_rf', wp_create_nonce( Fixes::NONCE ) );
		$this->assertSame( 'site_switchboard_unknown_action', $result->get_error_code() );
	}

	public function test_fixes_apply(): void {
		$this->mock_http( $this->healthy_handler() );
		$nonce = wp_create_nonce( Fixes::NONCE );

		$this->assertTrue( Fixes::process( Fixes::HTACCESS_ADD, $nonce )['ok'] );
		$this->assertTrue( Htaccess::is_applied() );
		$this->assertTrue( Fixes::process( Fixes::HTACCESS_REMOVE, $nonce )['ok'] );
		$this->assertFalse( Htaccess::is_applied() );

		$this->assertTrue( Fixes::process( Fixes::FALLBACK_ON, $nonce )['ok'] );
		$this->assertTrue( Fixes::fallback_forced() );
		$this->assertTrue( Fixes::process( Fixes::FALLBACK_OFF, $nonce )['ok'] );
		$this->assertFalse( Fixes::fallback_forced() );

		$this->assertTrue( Fixes::process( Fixes::FLUSH, $nonce )['ok'] );
		$this->assertNotNull( Doctor::last() );
		$this->assertGreaterThan( 0, $this->count_rows( 'audit', "event = 'doctor_fix'" ) );
	}

	public function test_fix_reports_failure_when_htaccess_unwritable(): void {
		chmod( $this->htaccess, 0444 );
		if ( is_writable( $this->htaccess ) ) {
			$this->markTestSkipped( 'Running as a user that ignores file modes.' );
		}
		$result = Fixes::process( Fixes::HTACCESS_ADD, wp_create_nonce( Fixes::NONCE ) );
		$this->assertFalse( $result['ok'] );
	}

	public function test_applicable_hides_noop_fixes(): void {
		$this->assertTrue( Fixes::applicable( Fixes::HTACCESS_ADD ) );
		$this->assertFalse( Fixes::applicable( Fixes::HTACCESS_REMOVE ) );
		$this->assertTrue( Fixes::applicable( Fixes::FALLBACK_ON ) );
		$this->assertFalse( Fixes::applicable( Fixes::FALLBACK_OFF ) );
	}

	// Application Password.

	public function test_app_password_requires_cap_and_nonce(): void {
		$nonce = wp_create_nonce( AppPassword::NONCE );

		$bad = AppPassword::create( 'nope' );
		$this->assertSame( 'site_switchboard_bad_nonce', $bad->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$denied = AppPassword::create( wp_create_nonce( AppPassword::NONCE ) );
		$this->assertSame( 'site_switchboard_forbidden', $denied->get_error_code() );
		$this->assertSame( array(), \WP_Application_Passwords::get_user_application_passwords( get_current_user_id() ) );

		wp_set_current_user( $this->admin_id );
		$ok = AppPassword::create( $nonce );
		$this->assertIsArray( $ok );
		$this->assertSame( base64_encode( $ok['username'] . ':' . str_replace( ' ', '', $ok['password'] ) ), $ok['basic'] );
		$this->assertCount( 1, \WP_Application_Passwords::get_user_application_passwords( $this->admin_id ) );
	}

	public function test_app_password_unavailable_message(): void {
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
		$result = AppPassword::create( wp_create_nonce( AppPassword::NONCE ) );
		$this->assertSame( 'site_switchboard_unavailable', $result->get_error_code() );
		remove_filter( 'wp_is_application_passwords_available', '__return_false' );
	}

	// Whole run.

	public function test_run_all_on_healthy_site_reports_every_check(): void {
		$this->mock_http( $this->healthy_handler() );
		$results = Checks::run_all();
		$ids     = array_column( $results, 'id' );

		foreach ( array( 'loopback', 'permalinks', 'https', 'rest', 'initialize', 'auth', 'wellknown', 'cache' ) as $id ) {
			$this->assertContains( $id, $ids );
		}
		$this->assertGreaterThanOrEqual( 9, count( $results ) );
		$this->assertSame( 'pass', $this->status( $results, 'rest' ) );
		$this->assertSame( 'pass', $this->status( $results, 'initialize' ) );
		$this->assertSame( 'pass', $this->status( $results, 'auth' ) );
		$this->assertSame( 'pass', $this->status( $results, 'wellknown' ) );
		$this->assertSame( 'pass', $this->status( $results, 'cache' ) );
	}

	public function test_run_all_detects_stripped_header_and_html_wellknown(): void {
		$healthy = $this->healthy_handler();
		$this->mock_http(
			function ( string $url, array $args ) use ( $healthy ) {
				if ( false !== strpos( rawurldecode( $url ), 'site-switchboard/probe' ) && isset( $args['headers']['Authorization'] ) ) {
					return array( 200, array(), wp_json_encode( array( 'authorization' => 'missing', 'via' => '' ) ) );
				}
				if ( false !== strpos( $url, '.well-known' ) ) {
					return array( 404, array( 'content-type' => 'text/html' ), '<!DOCTYPE html><html><body>404</body></html>' );
				}
				return $healthy( $url, $args );
			}
		);

		$results = Checks::run_all();
		$this->assertSame( 'fail', $this->status( $results, 'auth' ) );
		$this->assertSame( 'fail', $this->status( $results, 'wellknown' ) );
		$this->assertSame( 'pass', $this->status( $results, 'rest' ) );
	}

	public function test_run_all_when_loopback_blocked_skips_dependent_checks(): void {
		$this->mock_http( static fn() => null );
		$results = Checks::run_all();

		$this->assertSame( 'fail', $this->status( $results, 'loopback' ) );
		foreach ( array( 'rest', 'initialize', 'auth', 'wellknown', 'cache' ) as $id ) {
			$this->assertSame( 'warn', $this->status( $results, $id ), $id );
		}
	}

	public function test_run_stores_result_and_page_does_not_run_checks(): void {
		$this->mock_http( $this->healthy_handler() );
		$run = Doctor::run();
		$this->assertSame( $run['time'], Doctor::last()['time'] );
		$this->assertSame( count( $run['results'] ), count( Doctor::last()['results'] ) );

		remove_all_filters( 'pre_http_request' );
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		ob_start();
		Page::render();
		$html = (string) ob_get_clean();

		$this->assertSame( 0, $calls );
		$this->assertStringContainsString( 'data-check="auth"', $html );
		$this->assertStringContainsString( 'Last run', $html );
	}

	public function test_doctor_never_sends_session_cookies_or_real_credentials(): void {
		$_COOKIE['wordpress_logged_in_abc'] = 'secret-session-value';
		$_COOKIE['wordpress_sec_abc']       = 'secret-session-value';
		$_SERVER['HTTP_AUTHORIZATION']      = 'Basic cmVhbDpjcmVkcw==';

		$captured = array();
		$handler  = $this->healthy_handler();
		$this->mock_http(
			static function ( string $url, array $args ) use ( &$captured, $handler ) {
				$captured[] = array( 'url' => $url, 'args' => $args );
				return $handler( $url, $args );
			}
		);

		Checks::run_all();
		unset( $_COOKIE['wordpress_logged_in_abc'], $_COOKIE['wordpress_sec_abc'], $_SERVER['HTTP_AUTHORIZATION'] );

		$this->assertGreaterThanOrEqual( 7, count( $captured ) );
		$sent_auth = 0;
		foreach ( $captured as $call ) {
			$this->assertEmpty( $call['args']['cookies'] ?? array(), $call['url'] );
			$this->assertStringNotContainsString( 'secret-session-value', wp_json_encode( $call['args'] ) );
			$this->assertStringNotContainsString( 'wordpress_', wp_json_encode( $call['args']['headers'] ?? array() ) );
			$this->assertArrayNotHasKey( 'X-WP-Nonce', $call['args']['headers'] ?? array() );
			$this->assertNotFalse( $call['args']['sslverify'] ?? true, 'TLS verification must stay on: ' . $call['url'] );
			if ( isset( $call['args']['headers']['Authorization'] ) ) {
				++$sent_auth;
				$value = $call['args']['headers']['Authorization'];
				$this->assertMatchesRegularExpression( '/^Bearer site-switchboard-[A-Za-z0-9]{24}$/', $value );
				$this->assertStringContainsString( hash( 'sha256', $value ), $call['url'] );
				$this->assertStringContainsString( '/site-switchboard/probe', rawurldecode( $call['url'] ) );
			}
		}
		$this->assertSame( 1, $sent_auth );
	}

	public function test_page_before_any_run_and_counts(): void {
		ob_start();
		Page::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'No checks have been run yet.', $html );
		$this->assertStringContainsString( 'claude mcp add --transport http site-switchboard', $html );

		$this->assertSame(
			array( 'pass' => 1, 'warn' => 1, 'fail' => 2 ),
			Doctor::counts( array( array( 'status' => 'pass' ), array( 'status' => 'warn' ), array( 'status' => 'fail' ), array( 'status' => 'fail' ) ) )
		);
	}

	public function test_page_hidden_from_non_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		Page::render();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_clients_are_all_listed_with_sources(): void {
		$clients = Clients::all( 'https://a.test/wp-json/site-switchboard/mcp' );
		$this->assertSame( array( 'claude-ai', 'claude-desktop', 'claude-code', 'chatgpt', 'cursor', 'vscode', 'codex', 'opencode', 'openclaw', 'antigravity' ), array_column( $clients, 'id' ) );
		foreach ( $clients as $client ) {
			$this->assertStringStartsWith( 'https://', $client['source'] );
			$this->assertNotEmpty( $client['steps'] );
		}
		$by_id = array_column( $clients, null, 'id' );
		$this->assertSame( 'claude mcp add --transport http site-switchboard https://a.test/wp-json/site-switchboard/mcp', $by_id['claude-code']['snippet'] );
		$this->assertStringContainsString( '"mcpServers"', $by_id['cursor']['snippet'] );
		$this->assertStringContainsString( '"servers"', $by_id['vscode']['snippet'] );
		$this->assertNotNull( json_decode( $by_id['cursor']['basic'] ) );
		$this->assertNotNull( json_decode( $by_id['vscode']['basic'] ) );
	}

	public function test_added_client_snippets_parse_and_hold_the_server_address(): void {
		// Plain permalinks put a query string in the address.
		foreach ( array( 'https://a.test/wp-json/site-switchboard/mcp', 'http://a.test/index.php?rest_route=/site-switchboard/mcp' ) as $url ) {
			$by_id = array_column( Clients::all( $url ), null, 'id' );
			$basic = 'Basic ' . Clients::BASIC_PLACEHOLDER;

			foreach ( array( 'snippet', 'basic' ) as $kind ) {
				$codex = $this->parse_toml_table( $by_id['codex'][ $kind ] );
				$this->assertSame( $url, $codex['mcp_servers.site-switchboard']['url'] );

				$opencode = json_decode( $by_id['opencode'][ $kind ], true )['mcp']['servers']['site-switchboard'];
				$this->assertSame( array( 'remote', $url ), array( $opencode['type'], $opencode['url'] ) );

				$openclaw = json_decode( $by_id['openclaw'][ $kind ], true )['mcp']['servers']['site-switchboard'];
				$this->assertSame( array( $url, 'streamable-http' ), array( $openclaw['url'], $openclaw['transport'] ) );

				$antigravity = json_decode( $by_id['antigravity'][ $kind ], true )['mcpServers']['site-switchboard'];
				$this->assertSame( $url, $antigravity['serverUrl'] );
			}

			$this->assertSame( array( 'Authorization' => $basic ), $this->parse_toml_table( $by_id['codex']['basic'] )['mcp_servers.site-switchboard']['http_headers'] );
			foreach ( array( 'opencode', 'openclaw' ) as $id ) {
				$this->assertSame( $basic, json_decode( $by_id[ $id ]['basic'], true )['mcp']['servers']['site-switchboard']['headers']['Authorization'], $id );
			}
			$this->assertSame( $basic, json_decode( $by_id['antigravity']['basic'], true )['mcpServers']['site-switchboard']['headers']['Authorization'] );
			$this->assertFalse( json_decode( $by_id['opencode']['basic'], true )['mcp']['servers']['site-switchboard']['oauth'] );
			// OpenClaw ignores a static Authorization header when "auth" is "oauth".
			$this->assertArrayNotHasKey( 'auth', json_decode( $by_id['openclaw']['basic'], true )['mcp']['servers']['site-switchboard'] );
		}
	}

	public function test_page_renders_each_added_client_with_its_snippets(): void {
		ob_start();
		Page::render();
		$html = (string) ob_get_clean();

		$by_id = array_column( Clients::all( Server::endpoint_url() ), null, 'id' );
		foreach ( array( 'codex', 'opencode', 'openclaw', 'antigravity' ) as $id ) {
			$this->assertStringContainsString( 'id="site-switchboard-client-' . $id . '"', $html );
			$this->assertStringContainsString( '<pre>' . esc_html( $by_id[ $id ]['snippet'] ) . '</pre>', $html );
			$this->assertStringContainsString( '<pre data-site-switchboard-basic>' . esc_html( $by_id[ $id ]['basic'] ) . '</pre>', $html );
		}
	}

	/**
	 * The part of TOML the snippets use: one table of strings and inline tables of strings.
	 */
	private function parse_toml_table( string $toml ): array {
		$lines = explode( "\n", $toml );
		$this->assertSame( 1, preg_match( '/^\[([A-Za-z0-9_.-]+)\]$/', (string) array_shift( $lines ), $header ), $toml );
		$table = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^([A-Za-z0-9_-]+) = \{ ("[^"]*") = ("[^"]*") \}$/', $line, $m ) ) {
				$table[ $m[1] ] = array( json_decode( $m[2] ) => json_decode( $m[3] ) );
				continue;
			}
			$this->assertSame( 1, preg_match( '/^([A-Za-z0-9_-]+) = ("(?:[^"\\\\]|\\\\.)*")$/', $line, $m ), $line );
			$table[ $m[1] ] = json_decode( $m[2] );
		}
		return array( $header[1] => $table );
	}

	public function test_server_vars_reads_only_the_named_keys_unslashed(): void {
		$saved                             = $_SERVER;
		$_SERVER['HTTP_CF_VISITOR']        = '{\"scheme\":\"https\"}';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = array( 'https' );
		$_SERVER['HTTP_UNRELATED']         = 'leave';
		$vars                              = Checks::server_vars( array( 'HTTP_CF_VISITOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_MISSING' ) );
		$_SERVER                           = $saved;

		$this->assertSame( array( 'HTTP_CF_VISITOR' => '{"scheme":"https"}' ), $vars );
		$this->assertSame( 'pass', Checks::https( 'https://a.test', 'https://a.test', array( 'HTTPS' => 'on' ), false )['status'] );
	}

	public function test_an_application_password_is_only_sent_to_a_file_in_the_home_folder(): void {
		$by_id = array_column( Clients::all( 'https://a.test/wp-json/site-switchboard/mcp' ), null, 'id' );
		foreach ( array(
			'cursor'      => array( '~/.cursor/mcp.json', 'project' ),
			'opencode'    => array( '~/.config/opencode/opencode.json', 'project' ),
			'antigravity' => array( '~/.gemini/config/mcp_config.json', 'workspace' ),
		) as $id => list( $home, $shared ) ) {
			$steps = implode( ' ', $by_id[ $id ]['steps'] );
			$this->assertStringContainsString( $home, $steps, $id );
			$this->assertStringNotContainsString( $shared, $steps, $id );
			$password = implode( ' ', preg_grep( '/Application Password/', $by_id[ $id ]['notes'] ) );
			$this->assertStringContainsString( $home, $password, $id );
			$this->assertStringNotContainsString( $shared, $password, $id );
			// Signing in with the browser leaves no password in the file.
			$this->assertStringContainsString( $shared, implode( ' ', $by_id[ $id ]['notes'] ), $id );
		}
	}
}
