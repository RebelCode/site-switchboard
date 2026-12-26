<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

final class Context {

	private static ?Context $current = null;

	/**
	 * The MCP requests being handled, each with the context it replaced.
	 *
	 * @var array<int,array{0:\WP_REST_Request,1:?Context}>
	 */
	private static array $replaced = array();

	private string $session_id;
	private string $client_id;
	private int $user_id;
	private string $binding;

	public function __construct( string $session_id, string $client_id, int $user_id, string $binding = '' ) {
		$this->binding    = $binding;
		$this->session_id = $session_id;
		$this->client_id  = $client_id;
		$this->user_id    = $user_id;
	}

	public static function boot(): void {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'on_rest_request' ), 1, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'on_rest_response' ), 999, 3 );
	}

	public static function current(): ?Context {
		return self::$current;
	}

	/**
	 * Set or clear the current agent context. The REST hooks do this for MCP
	 * requests; other entry points (approved re-runs, tests) set it themselves.
	 */
	public static function set( ?Context $context ): void {
		self::$current = $context;
	}

	public static function from_request( \WP_REST_Request $request ): Context {
		$user_id = get_current_user_id();

		/**
		 * Filters the client id recorded for an MCP request. The OAuth module
		 * returns the token's client id here.
		 *
		 * @param string           $client_id
		 * @param \WP_REST_Request $request
		 */
		$client_id = (string) apply_filters( 'site_switchboard_context_client_id', 'app-password', $request );
		$uuid      = function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '';
		if ( 'app-password' === $client_id && '' !== $uuid ) {
			$client_id = 'app-password:' . $uuid;
		}

		$credential = self::credential();
		$session_id = sanitize_text_field( (string) $request->get_header( 'Mcp-Session-Id' ) );
		if ( '' === $session_id ) {
			$session_id = 'tok-' . substr( self::credential_hash( $user_id, $client_id, $credential ), 0, 32 );
		}

		return new Context( substr( $session_id, 0, 191 ), substr( sanitize_text_field( $client_id ), 0, 191 ), $user_id, self::credential_hash( $user_id, $client_id, $credential ) );
	}

	/**
	 * @param mixed            $response
	 * @param array<mixed>     $handler
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function on_rest_request( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && Server::is_server_route( $request->get_route() ) ) {
			self::$replaced[] = array( $request, self::$current );
			self::$current    = self::from_request( $request );
		}
		return $response;
	}

	/**
	 * @param mixed            $response
	 * @param array<mixed>     $handler
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function on_rest_response( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && Server::is_server_route( $request->get_route() ) ) {
			// Anything above this request on the stack belongs to a nested one that never finished.
			for ( $i = count( self::$replaced ) - 1; $i >= 0; $i-- ) {
				if ( self::$replaced[ $i ][0] === $request ) {
					self::$current = self::$replaced[ $i ][1];
					array_splice( self::$replaced, $i );
					break;
				}
			}
		}
		return $response;
	}

	public function session_id(): string {
		return $this->session_id;
	}

	public function client_id(): string {
		return $this->client_id;
	}

	/**
	 * The session id the client sent is only a label. Grants key on it
	 * together with a server-side hash of the credential, so another
	 * connection that knows the session id cannot reuse the grant.
	 */
	public function grant_key(): string {
		if ( '' === $this->session_id || '' === $this->binding ) {
			return '';
		}
		return hash_hmac( 'sha256', $this->session_id . '|' . $this->binding, wp_salt( 'auth' ) );
	}

	public function user_id(): int {
		return $this->user_id;
	}

	private static function credential_hash( int $user_id, string $client_id, string $credential ): string {
		return hash_hmac( 'sha256', $user_id . '|' . $client_id . '|' . $credential, wp_salt( 'auth' ) );
	}

	/**
	 * The connection behind the request: the Application Password's uuid, the
	 * OAuth refresh-token family (which survives access-token refreshes), or
	 * the login session. A request with none of these gets a one-off value, so
	 * nothing it is approved for can be used by another connection.
	 */
	private static function credential(): string {
		if ( function_exists( 'rest_get_authenticated_app_password' ) ) {
			$uuid = (string) rest_get_authenticated_app_password();
			if ( '' !== $uuid ) {
				return 'app:' . $uuid;
			}
		}
		$family = BearerAuth::grant_id();
		if ( '' !== $family ) {
			return 'oauth:' . $family;
		}
		$session = wp_get_session_token();
		if ( '' !== $session ) {
			return 'cookie:' . hash_hmac( 'sha256', $session, wp_salt( 'auth' ) );
		}
		return 'none:' . wp_generate_password( 32, false );
	}
}
