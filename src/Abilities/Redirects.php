<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class Redirects {

	public const TYPE = 'yoast_redirect';

	/** Where Yoast SEO Premium keeps all redirects. */
	public const OPTION = 'wpseo-premium-redirects-base';

	private const CODES = array( 301, 302 );

	public static function active(): bool {
		return class_exists( 'WPSEO_Redirect_Manager' ) && class_exists( 'WPSEO_Redirect' ) && class_exists( 'WPSEO_Redirect_Formats' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		return array(
			'api_version' => 1,
			'label'       => __( 'Yoast SEO Premium redirects', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'List and add the plain 301 and 302 redirects of Yoast SEO Premium.', 'site-switchboard' ),
			'requires'    => array(
				'plugin' => array( 'wordpress-seo-premium/wp-seo-premium.php' ),
				'name'   => 'Yoast SEO Premium',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'seo', 'redirects' ),
			'skills'      => array(
				__( 'Check list-redirects before adding one, so the old URL is not already redirected. create-redirect adds a plain 301 (permanent) or 302 (temporary) from an old path to a new URL and waits for approval. Regular expression redirects are not supported.', 'site-switchboard' ),
			),
			'restore'     => array(
				self::TYPE => array(
					'restore'  => array( __CLASS__, 'restore' ),
					'snapshot' => static function ( string $id ) {
						return self::snapshot( $id );
					},
				),
			),
			'abilities'   => array(
				'list-redirects' => array(
					'label'       => __( 'List redirects', 'site-switchboard' ),
					'description' => __( 'List the redirects set up in Yoast SEO Premium with their old URL, target, type and format. Pass search to filter by old URL or target.', 'site-switchboard' ),
					'input'       => array(
						'search' => array( 'type' => 'string' ),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						),
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'execute'     => array( __CLASS__, 'list_redirects' ),
					'permission'  => array( __CLASS__, 'can_manage' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'create-redirect' => array(
					'label'       => __( 'Create redirect', 'site-switchboard' ),
					'description' => __( 'Add a plain redirect in Yoast SEO Premium from an old path to a new URL, as 301 (permanent, the default) or 302 (temporary). The old URL must not be redirected already. It waits for approval, is recorded, and the site owner can undo it.', 'site-switchboard' ),
					'input'       => array(
						'origin' => array(
							'type'        => 'string',
							'description' => __( 'The old URL or path, for example /old-page/.', 'site-switchboard' ),
						),
						'target' => array(
							'type'        => 'string',
							'description' => __( 'Where it should go: a full http(s) URL or a path starting with a slash.', 'site-switchboard' ),
						),
						'type'   => array(
							'type'    => 'integer',
							'enum'    => self::CODES,
							'default' => 301,
						),
					),
					'required'    => array( 'origin', 'target' ),
					'write'       => array( __CLASS__, 'plan' ),
					'permission'  => array( __CLASS__, 'can_manage' ),
					'risk'        => 'write',
					'object_type' => self::TYPE,
					'always_approve' => true,
					'preview'     => array( __CLASS__, 'preview' ),
				),
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_manage( $input = null ): bool {
		return current_user_can( 'wpseo_manage_redirects' ) || current_user_can( 'wpseo_manage_options' ) || current_user_can( 'manage_options' );
	}

	private static function manager(): \WPSEO_Redirect_Manager {
		return new \WPSEO_Redirect_Manager( \WPSEO_Redirect_Formats::PLAIN );
	}

	/**
	 * @return array<string,array<string,mixed>> Origin => redirect.
	 */
	private static function all(): array {
		$out = array();
		foreach ( (array) self::manager()->get_redirects() as $redirect ) {
			$row                    = array(
				'origin' => (string) $redirect->get_origin(),
				'target' => (string) $redirect->get_target(),
				'type'   => (int) $redirect->get_type(),
				'format' => (string) $redirect->get_format(),
			);
			$out[ $row['origin'] ] = $row;
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function snapshot( string $origin ): ?array {
		return self::all()[ $origin ] ?? null;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_redirects( $input = null ): array {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$rows   = array_values( self::all() );
		$search = isset( $input['search'] ) ? strtolower( (string) $input['search'] ) : '';
		if ( '' !== $search ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( array $row ) use ( $search ) {
						return false !== strpos( strtolower( $row['origin'] . ' ' . $row['target'] ), $search );
					}
				)
			);
		}
		return Support::page_result( array_slice( $rows, ( $page - 1 ) * $limit, $limit ), count( $rows ), $limit, $page );
	}

	/**
	 * Yoast keeps plain origins as a path without the leading slash.
	 */
	private static function normalise_origin( string $origin ): string {
		$origin = trim( $origin );
		$home   = untrailingslashit( home_url() );
		if ( 0 === stripos( $origin, $home . '/' ) ) {
			$origin = substr( $origin, strlen( $home ) );
		}
		return ltrim( sanitize_text_field( $origin ), '/' );
	}

	private static function normalise_target( string $target ): string {
		$target = trim( $target );
		if ( 0 === strpos( $target, '/' ) && 0 !== strpos( $target, '//' ) ) {
			return '/' . ltrim( esc_url_raw( $target ), '/' );
		}
		return esc_url_raw( $target, array( 'http', 'https' ) );
	}

	/**
	 * Login, admin, XML-RPC and REST addresses must keep working, so they
	 * can't be redirected. Login, admin and XML-RPC live under the WordPress
	 * address, which can sit in a folder below the site address.
	 */
	private static function protected_origin( string $origin ): bool {
		$path = strtolower( rawurldecode( $origin ) );
		$path = (string) preg_replace( '#^(?:\.?/)+#', '', $path );
		$core = self::core_folder();
		$core = '' === $core ? '' : '(?:' . preg_quote( $core, '#' ) . '/)?';
		return 1 === preg_match( '#^(?:' . $core . '(?:wp-login\.php|xmlrpc\.php|wp-admin)|wp-json)(?:[/?\#]|$)#', $path ) || 1 === preg_match( '#[?&]rest_route=#', $path );
	}

	/**
	 * The WordPress address's path relative to the site address, such as
	 * "wp" for a site at / with WordPress in /wp.
	 */
	private static function core_folder(): string {
		$home = '/' . trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$site = '/' . trim( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ), '/' );
		$home = '/' === $home ? '/' : $home . '/';
		if ( 0 !== strpos( $site . '/', $home ) ) {
			return '';
		}
		return strtolower( trim( substr( $site, strlen( $home ) - 1 ), '/' ) );
	}

	private static function is_external( string $target ): bool {
		if ( 0 === strpos( $target, '/' ) && 0 !== strpos( $target, '//' ) ) {
			return false;
		}
		return strtolower( (string) wp_parse_url( $target, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * What create-redirect will add, for its approval request.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function preview( $input = null ): array {
		$input    = Support::arr( $input );
		$origin   = self::normalise_origin( (string) ( $input['origin'] ?? '' ) );
		$target   = self::normalise_target( (string) ( $input['target'] ?? '' ) );
		$type     = (int) ( $input['type'] ?? 301 );
		$external = '' !== $target && self::is_external( $target );
		$facts    = array(
			array( __( 'Old URL', 'site-switchboard' ), '/' . $origin ),
			array( __( 'Goes to', 'site-switchboard' ), $target ),
			array( __( 'Type', 'site-switchboard' ), 302 === $type ? __( '302, temporary', 'site-switchboard' ) : __( '301, permanent', 'site-switchboard' ) ),
		);
		if ( $external ) {
			/* translators: %s: host name of the target */
			$facts[] = array( __( 'External site', 'site-switchboard' ), sprintf( __( 'Visitors are sent away from this site, to %s. Check that you trust it.', 'site-switchboard' ), (string) wp_parse_url( $target, PHP_URL_HOST ) ) );
		}
		return array(
			'kind'  => 'yoast_redirect',
			/* translators: 1: old path, 2: target */
			'title' => sprintf( __( 'Redirect /%1$s to %2$s', 'site-switchboard' ), $origin, $target ),
			'facts' => $facts,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( $input = null ) {
		$input  = Support::arr( $input );
		$origin = self::normalise_origin( (string) ( $input['origin'] ?? '' ) );
		$target = self::normalise_target( (string) ( $input['target'] ?? '' ) );
		$type   = (int) ( $input['type'] ?? 301 );

		if ( '' === $origin || '' === $target ) {
			return Support::error( 'bad_redirect', __( 'Give an old path and a target that is a full http(s) URL or starts with a slash.', 'site-switchboard' ) );
		}
		if ( ! in_array( $type, self::CODES, true ) ) {
			return Support::error( 'bad_redirect', __( 'type must be 301 or 302.', 'site-switchboard' ) );
		}
		if ( self::protected_origin( $origin ) ) {
			return Support::error( 'protected_origin', __( 'Login, admin, XML-RPC and REST API addresses cannot be redirected. Nothing was changed.', 'site-switchboard' ), 403 );
		}
		$existing = self::all();
		if ( isset( $existing[ $origin ] ) ) {
			/* translators: %s: old URL */
			return Support::error( 'redirect_exists', sprintf( __( '"%s" is already redirected. Nothing was changed.', 'site-switchboard' ), $origin ), 409 );
		}
		$target_path = ltrim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' );
		if ( 0 !== strpos( $target, '/' ) && 0 !== stripos( $target, home_url() ) ) {
			$target_path = null;
		}
		if ( null !== $target_path && ( $target_path === $origin || ( isset( $existing[ $target_path ] ) && ltrim( $existing[ $target_path ]['target'], '/' ) === $origin ) ) ) {
			return Support::error( 'redirect_loop', __( 'That redirect would send visitors in a circle.', 'site-switchboard' ), 409 );
		}

		return array(
			'id'       => $origin,
			'snapshot' => static function () use ( $origin ) {
				return self::snapshot( $origin );
			},
			'mutate'   => static function () use ( $origin, $target, $type ) {
				$created = self::manager()->create_redirect( new \WPSEO_Redirect( $origin, $target, $type, \WPSEO_Redirect_Formats::PLAIN ) );
				if ( ! $created ) {
					return Support::error( 'redirect_failed', __( 'Yoast SEO Premium did not accept the redirect.', 'site-switchboard' ), 500 );
				}
				return self::snapshot( $origin );
			},
		);
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function restore( string $origin, $before, $after ): bool {
		$current = self::snapshot( $origin );
		if ( null === $before ) {
			if ( null === $current ) {
				return true;
			}
			$redirect = new \WPSEO_Redirect( $current['origin'], $current['target'], $current['type'], $current['format'] );
			self::manager()->delete_redirects( array( $redirect ) );
			return null === self::snapshot( $origin );
		}
		if ( ! is_array( $before ) || ! isset( $before['target'], $before['type'] ) ) {
			return false;
		}
		if ( null !== $current ) {
			return true;
		}
		return (bool) self::manager()->create_redirect( new \WPSEO_Redirect( $origin, (string) $before['target'], (int) $before['type'], (string) ( $before['format'] ?? \WPSEO_Redirect_Formats::PLAIN ) ) );
	}
}
