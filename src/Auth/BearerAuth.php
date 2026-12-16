<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Abilities\RestRead;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticates MCP requests that carry an OAuth access token. Tokens are
 * bound to the MCP endpoint (their audience), so a bearer token on any other
 * route is ignored. Application Passwords and cookies are left alone.
 */
final class BearerAuth {

	/** @var array<string,mixed>|null */
	private static ?array $token = null;
	private static string $error = '';
	private static string $checked = '';
	private static int $checked_user = 0;

	public static function boot(): void {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 30 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'authentication_errors' ), 90 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'restrict_to_mcp_route' ), 1, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'add_challenge' ), 10, 3 );
		add_filter( 'rest_exposed_cors_headers', array( __CLASS__, 'expose_headers' ) );
		add_filter( 'site_switchboard_context_client_id', array( __CLASS__, 'context_client_id' ), 10, 1 );
		add_filter( 'site_switchboard_transport_capability', array( __CLASS__, 'transport_capability' ), 999 );
	}

	/**
	 * @param int|false $user_id
	 * @return int|false
	 */
	public static function determine_current_user( $user_id ) {
		$bearer = self::bearer_from_request();
		if ( '' === $bearer || ! self::is_mcp_request() ) {
			return $user_id;
		}
		$authenticated = self::authenticate( $bearer );
		return $authenticated > 0 ? $authenticated : $user_id;
	}

	/**
	 * Validate an access token for the MCP endpoint and, if valid, switch on
	 * its role ceiling. Returns the user id, or 0 with an error recorded.
	 */
	public static function authenticate( string $bearer ): int {
		$hash = Store::hash( $bearer );
		if ( hash_equals( self::$checked, $hash ) ) {
			return self::$checked_user;
		}
		self::reset();
		self::$checked = $hash;

		$row = Store::find_token( $bearer, Store::TYPE_ACCESS );
		if ( null === $row || null !== $row['revoked_at'] || null !== $row['grant_revoked_at'] ) {
			return self::fail( 'The access token is invalid or was revoked.' );
		}
		if ( (int) $row['expires_at'] < time() ) {
			return self::fail( 'The access token has expired.' );
		}
		if ( ! AuthorizationServer::is_our_resource( (string) $row['resource'] ) ) {
			return self::fail( 'The access token was issued for a different resource.' );
		}
		$user = get_userdata( (int) $row['user_id'] );
		if ( ! $user instanceof \WP_User ) {
			return self::fail( 'The user who authorized this token no longer exists.' );
		}

		$profile_id = (int) $row['profile_id'];
		$profile    = $profile_id > 0 ? Profiles::resolve( $profile_id, $user->ID ) : Profiles::legacy( (string) $row['ceiling_role'] );
		if ( null === $profile ) {
			return self::fail( 'The connection this token belongs to was revoked.' );
		}
		$capability = 'legacy' === $profile['origin'] ? (string) apply_filters( 'site_switchboard_transport_capability', 'manage_options' ) : 'read';
		if ( ! user_can( $user, $capability ) ) {
			return self::fail( 'The user who authorized this token can no longer connect agents.' );
		}

		self::$token        = $row;
		self::$checked_user = $user->ID;
		RoleCeiling::activate( $user->ID, (string) $profile['ceiling_role'] );
		Profiles::activate( $profile );
		Store::touch_grant( (string) $row['family_id'] );
		return $user->ID;
	}

	public static function reset(): void {
		self::$token        = null;
		self::$error        = '';
		self::$checked      = '';
		self::$checked_user = 0;
		RoleCeiling::deactivate();
		Profiles::deactivate();
	}

	public static function is_authenticated(): bool {
		return null !== self::$token;
	}

	public static function client_id(): string {
		return null === self::$token ? '' : (string) self::$token['client_id'];
	}

	public static function grant_id(): string {
		return null === self::$token ? '' : (string) self::$token['family_id'];
	}

	public static function error(): string {
		return self::$error;
	}

	/**
	 * @param \WP_Error|null|true $result
	 * @return \WP_Error|null|true
	 */
	public static function authentication_errors( $result ) {
		if ( ! empty( $result ) ) {
			return $result;
		}
		if ( null !== self::$token ) {
			return true;
		}
		if ( '' !== self::$error ) {
			return new \WP_Error( 'site_switchboard_invalid_token', self::$error, array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * Every 401 from the MCP route tells the client where to find the
	 * protected resource metadata (RFC 9728 section 5.1).
	 *
	 * @param \WP_REST_Response $response
	 * @param \WP_REST_Server   $server
	 * @param \WP_REST_Request  $request
	 * @return \WP_REST_Response
	 */
	public static function add_challenge( $response, $server, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		if ( 401 === $response->get_status() && Server::is_server_route( $request->get_route() ) ) {
			$response->header( 'WWW-Authenticate', self::challenge() );
		}
		return $response;
	}

	public static function challenge(): string {
		$parts = array(
			'resource_metadata="' . Endpoints::announced_resource_metadata_url() . '"',
			'scope="' . Endpoints::SCOPE . '"',
		);
		if ( '' !== self::$error ) {
			$parts[] = 'error="invalid_token"';
			$parts[] = 'error_description="' . str_replace( '"', '\'', self::$error ) . '"';
		}
		return 'Bearer ' . implode( ', ', $parts );
	}

	/**
	 * @param array<int,string> $headers
	 * @return array<int,string>
	 */
	public static function expose_headers( $headers ) {
		$headers   = (array) $headers;
		$headers[] = 'WWW-Authenticate';
		return array_values( array_unique( $headers ) );
	}

	/**
	 * @param string $client_id
	 */
	public static function context_client_id( $client_id ): string {
		return null === self::$token ? (string) $client_id : (string) self::$token['client_id'];
	}

	/**
	 * The transport capability was checked against the user's own role when
	 * the token was validated. With the ceiling on, the transport only needs
	 * the user to be signed in; the ceiling limits what each tool can do.
	 *
	 * @param string $capability
	 */
	public static function transport_capability( $capability ): string {
		return null === self::$token ? (string) $capability : 'read';
	}

	/**
	 * The REST route WordPress will dispatch this request to, worked out the
	 * way WP::parse_request() does so it also works before the request is
	 * parsed: a POSTed rest_route, then one in the query string, then the
	 * pretty /wp-json/ path. Empty when the request won't reach the REST API.
	 */
	public static function request_route(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only parsed to match the route, never stored or output.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( ! self::is_front_controller( $path ) ) {
			return '';
		}
		// Control characters are encoded rather than dropped, so a route carrying one still never equals ours.
		// phpcs:disable WordPress.Security.NonceVerification -- only matched against our route, nothing is changed.
		$post = isset( $_POST['rest_route'] ) ? filter_var( wp_unslash( $_POST['rest_route'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_ENCODE_LOW ) : null;
		$get  = isset( $_GET['rest_route'] ) ? filter_var( wp_unslash( $_GET['rest_route'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_ENCODE_LOW ) : null;
		// phpcs:enable WordPress.Security.NonceVerification
		if ( null !== $post && null !== $get && $post !== $get ) {
			return '';
		}
		if ( null !== $post || null !== $get ) {
			$route = $post ?? $get;
			return is_string( $route ) ? untrailingslashit( $route ) : '';
		}

		$home = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$base = empty( $GLOBALS['wp_rewrite'] )
			? (string) wp_parse_url( home_url( '/' . rest_get_url_prefix() . '/' ), PHP_URL_PATH )
			: (string) wp_parse_url( rest_url(), PHP_URL_PATH );
		// The home path is matched without regard to case and the rest of the prefix exactly, as the rewrite rules do.
		if ( '' === $base || 0 !== stripos( $path, $home ) || 0 !== stripos( $base, $home ) || 0 !== strpos( substr( $path, strlen( $home ) ), substr( $base, strlen( $home ) ) ) ) {
			return '';
		}
		return '/' . trim( urldecode( substr( $path, strlen( $base ) ) ), '/' );
	}

	/**
	 * Only the site's front controller parses rest_route and dispatches the
	 * REST API; on admin-ajax.php, wp-login.php, xmlrpc.php and the like it's
	 * just a query string.
	 */
	private static function is_front_controller( string $path ): bool {
		if ( is_admin() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || 'index.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return false;
		}
		return 1 !== preg_match( '#([^/]+\.php)(/.*)?$#i', $path, $matches ) || 'index.php' === strtolower( $matches[1] );
	}

	/**
	 * Backstop on the route WordPress actually dispatches: a request that
	 * signed in with an MCP token can only reach the MCP route.
	 *
	 * @param mixed            $result
	 * @param \WP_REST_Server  $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function restrict_to_mcp_route( $result, $server, $request ) {
		if ( null === self::$token || Server::is_server_route( (string) $request->get_route() ) || RestRead::is_own_dispatch( $request ) ) {
			return $result;
		}
		return new \WP_Error( 'site_switchboard_wrong_audience', __( 'This access token only works on the MCP endpoint.', 'site-switchboard' ), array( 'status' => 401 ) );
	}

	public static function is_mcp_request(): bool {
		return Server::is_server_route( self::request_route() );
	}

	/**
	 * The MCP route exactly as this plugin publishes it. Credentials the
	 * plugin issued are only honoured here, not on a case variant of it.
	 */
	public static function is_exact_mcp_request(): bool {
		return Server::is_exact_server_route( self::request_route() );
	}

	private static function fail( string $message ): int {
		self::$error = $message;
		return 0;
	}

	private static function bearer_from_request(): string {
		$header = '';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$header = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
				break;
			}
		}
		if ( '' === $header && function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) && is_string( $value ) ) {
					$header = sanitize_text_field( $value );
				}
			}
		}
		if ( 1 !== preg_match( '/^Bearer\s+([A-Za-z0-9._~+\/-]+=*)$/i', $header, $matches ) ) {
			return '';
		}
		return $matches[1];
	}
}
