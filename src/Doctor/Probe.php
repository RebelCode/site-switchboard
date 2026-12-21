<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Doctor;

use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

/**
 * A public route that reports whether an Authorization header reached PHP,
 * plus no-cache handling for our own routes.
 */
final class Probe {

	public const ROUTE      = 'probe';

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'mark_uncacheable' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_store_header' ), 10, 3 );
		add_filter( 'rocket_cache_reject_uri', array( __CLASS__, 'reject_uris' ) );
	}

	public static function register(): void {
		// The connection doctor calls this with a test Authorization header and no credential;
		// respond() answers only requests carrying the doctor's hash and changes nothing.
		register_rest_route(
			Server::NAMESPACE,
			'/' . self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'respond' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function url(): string {
		return rest_url( Server::NAMESPACE . '/' . self::ROUTE );
	}

	public static function test_value( string $seed ): string {
		return 'Bearer site-switchboard-' . $seed;
	}

	/**
	 * @param array<string,mixed> $server
	 * @param string              $hash   sha256 of the header value the doctor sent.
	 * @return array{state:string,via:string}
	 */
	public static function inspect( array $server, string $hash ): array {
		foreach ( array( 'HTTP_AUTHORIZATION' => 'direct', 'REDIRECT_HTTP_AUTHORIZATION' => 'redirect' ) as $key => $via ) {
			if ( isset( $server[ $key ] ) && is_string( $server[ $key ] ) && '' !== $server[ $key ] ) {
				return array(
					'state' => hash_equals( $hash, hash( 'sha256', $server[ $key ] ) ) ? 'received' : 'altered',
					'via'   => $via,
				);
			}
		}
		return array(
			'state' => 'missing',
			'via'   => '',
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function respond( \WP_REST_Request $request ) {
		$hash = sanitize_key( (string) $request->get_param( 'h' ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return new \WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'site-switchboard' ), array( 'status' => 404 ) );
		}
		$found = self::inspect( Checks::server_vars( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) ), $hash );
		return new \WP_REST_Response(
			array(
				'plugin'        => 'site-switchboard',
				'authorization' => $found['state'],
				'via'           => $found['via'],
			)
		);
	}

	public static function is_our_route( string $route ): bool {
		return 0 === strpos( $route, '/' . Server::NAMESPACE . '/' );
	}

	/**
	 * @param mixed            $result
	 * @param \WP_REST_Server  $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function mark_uncacheable( $result, $server, $request ) {
		if ( $request instanceof \WP_REST_Request && self::is_our_route( $request->get_route() ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the cache-bypass constant that page-cache plugins read; a prefixed name would do nothing.
			}
			do_action( 'litespeed_control_set_nocache', 'site-switchboard' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook; only that name makes it skip caching.
		}
		return $result;
	}

	/**
	 * @param \WP_HTTP_Response $result
	 * @param \WP_REST_Server   $server
	 * @param \WP_REST_Request  $request
	 * @return \WP_HTTP_Response
	 */
	public static function no_store_header( $result, $server, $request ) {
		if ( $result instanceof \WP_HTTP_Response && $request instanceof \WP_REST_Request && self::is_our_route( $request->get_route() ) ) {
			$result->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		}
		return $result;
	}

	/**
	 * @param mixed $uris
	 * @return array<int,string>
	 */
	public static function reject_uris( $uris ): array {
		$uris   = is_array( $uris ) ? $uris : array();
		$uris[] = '/wp-json/' . Server::NAMESPACE . '/(.*)';
		$uris[] = '/.well-known/oauth-(.*)';
		return $uris;
	}
}
