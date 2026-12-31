<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class RestRead {

	private const MAX_BYTES = 100000;

	private static ?\WP_REST_Request $dispatching_request = null;

	public static function is_own_dispatch( $request ): bool {
		return $request instanceof \WP_REST_Request
			&& $request === self::$dispatching_request
			&& 'GET' === $request->get_method()
			&& self::route_allowed( (string) $request->get_route() );
	}

	/**
	 * Content routes agents may read unless the site owner changes the list.
	 * A plain entry covers the route and everything below it; an entry
	 * starting with # is a regular expression matched against the whole route.
	 */
	private const DEFAULT_ROUTES = array(
		'/wp/v2/posts',
		'/wp/v2/pages',
		'/wp/v2/media',
		'/wp/v2/categories',
		'/wp/v2/tags',
		'/wp/v2/taxonomies',
		'/wp/v2/types',
		'/wp/v2/statuses',
		'/wp/v2/search',
		'/wp/v2/blocks',
		'/wp/v2/block-types',
		'/wp/v2/block-patterns/patterns',
		'/wp/v2/block-patterns/categories',
		'/wp/v2/templates',
		'/wp/v2/template-parts',
		'/wp/v2/navigation',
		'/wp/v2/menus',
		'/wp/v2/menu-items',
		'/wp/v2/menu-locations',
		'#^/wc/v3/products$#',
		'#^/wc/v3/products/\d+$#',
		'#^/wc/v3/products/\d+/variations(?:/\d+)?$#',
		'#^/wc/v3/products/(?:categories|tags|attributes)(?:/\d+)?$#',
		'#^/wc/v3/products/attributes/\d+/terms(?:/\d+)?$#',
		'#^/wc/store/v1/products$#',
		'#^/wc/store/v1/products/(?!reviews$)[^/]+$#',
		'#^/wc/store/v1/products/attributes/\d+/terms$#',
	);

	/**
	 * Refused even when a filter or the settings allow them.
	 */
	private const DENIED = array(
		'#^/site-switchboard(/|$)#i',
		'#^/mcp(/|$)#i',
		'#^/wp-abilities(/|$)#i',
		'#^/batch(/|$)#i',
		'#oauth#i',
		'#application-passwords#i',
		'#^/wp/v2/users/[^/]+/(application-passwords|sessions)#i',
		'#/(license|licence|api-keys?|secrets?|tokens?)(/|$)#i',
	);

	public static function register(): void {
		Support::register(
			'rest-read',
			array(
				'label'       => __( 'Read a REST route', 'site-switchboard' ),
				'description' => __( 'Make a GET request to a content REST route on this site (posts, pages, media, terms, post types, blocks, patterns, templates, menus and, with WooCommerce, products) as the connected user, so normal REST permissions apply. Use list-rest-routes to see which routes are open. Pass params as the query string, for example per_page and _fields. Customer contact details in the response are masked. Responses over about 100 KB are refused: narrow them with _fields or per_page.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array(
					'route'  => array(
						'type'        => 'string',
						'description' => __( 'Route path such as /wp/v2/posts or /wp/v2/posts/12.', 'site-switchboard' ),
					),
					'params' => array( 'type' => 'object' ),
				),
				'required'    => array( 'route' ),
				'exec'        => array( __CLASS__, 'read' ),
				'perm'        => array( __CLASS__, 'can_read' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'list-rest-routes',
			array(
				'label'       => __( 'List REST routes', 'site-switchboard' ),
				'description' => __( 'List the REST API namespaces on this site that rest-read can reach, or the readable routes in one namespace.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array(
					'namespace' => array( 'type' => 'string' ),
					'search'    => array( 'type' => 'string' ),
					'limit'     => Support::list_props()['limit'],
				),
				'exec'        => array( __CLASS__, 'routes' ),
				'perm'        => array( __CLASS__, 'can_read' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read( $input = null ): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * The route prefixes rest-read may reach, lowercased, without trailing slashes.
	 *
	 * @return array<int,string>
	 */
	public static function allowed_routes(): array {
		$routes = self::DEFAULT_ROUTES;
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( is_post_type_viewable( $type ) && 'wp/v2' === ( $type->rest_namespace ? $type->rest_namespace : 'wp/v2' ) ) {
				$routes[] = '/wp/v2/' . ( $type->rest_base ? $type->rest_base : $type->name );
			}
		}
		foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) as $taxonomy ) {
			if ( is_taxonomy_viewable( $taxonomy ) && 'wp/v2' === ( $taxonomy->rest_namespace ? $taxonomy->rest_namespace : 'wp/v2' ) ) {
				$routes[] = '/wp/v2/' . ( $taxonomy->rest_base ? $taxonomy->rest_base : $taxonomy->name );
			}
		}
		foreach ( (array) Settings::get( 'rest_read_routes' ) as $extra ) {
			$routes[] = (string) $extra;
		}

		/**
		 * The REST route prefixes agents may read through rest-read. Each entry
		 * allows the route and every route below it. The plugin's own routes,
		 * OAuth and application passwords stay refused whatever this returns.
		 *
		 * @param array<int,string> $routes
		 */
		$routes = (array) apply_filters( 'site_switchboard_rest_read_routes', $routes );

		$clean = array();
		foreach ( $routes as $route ) {
			if ( is_string( $route ) && '#' === substr( $route, 0, 1 ) ) {
				$clean[] = $route;
				continue;
			}
			$route = is_string( $route ) ? self::normalise( $route ) : null;
			if ( null !== $route && '/' !== $route ) {
				$clean[] = strtolower( $route );
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Puts a route in the form WP_REST_Server matches against: fully decoded,
	 * one leading slash, no trailing slash. Null when it can't be read
	 * unambiguously.
	 */
	public static function normalise( string $route ): ?string {
		$route = trim( $route, ' ' );
		for ( $i = 0; $i < 5; $i++ ) {
			$decoded = rawurldecode( $route );
			if ( $decoded === $route ) {
				break;
			}
			$route = $decoded;
		}
		if ( 1 === preg_match( '/%[0-9a-f]{2}/i', $route ) || 1 === preg_match( '/[\x00-\x20\x7f\\\\?#]/', $route ) ) {
			return null;
		}
		$route = '/' . trim( $route, '/' );
		foreach ( explode( '/', substr( $route, 1 ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		if ( false !== strpos( $route, '//' ) && 1 !== preg_match( '#^/wp/v2/(?:templates|template-parts)/[^/]+//[^/]+$#i', $route ) ) {
			return null;
		}
		return $route;
	}

	private static function denied( string $route ): bool {
		foreach ( self::DENIED as $pattern ) {
			if ( 1 === preg_match( $pattern, $route ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<int,string> $allowed
	 */
	private static function in_list( string $route, array $allowed ): bool {
		$route = strtolower( $route );
		foreach ( $allowed as $prefix ) {
			if ( '#' === substr( $prefix, 0, 1 ) ) {
				if ( 1 === preg_match( $prefix, $route ) ) {
					return true;
				}
				continue;
			}
			if ( $route === $prefix || 0 === strpos( $route, $prefix . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function route_allowed( string $route ): bool {
		$route = self::normalise( $route );
		if ( null === $route || '/' === $route || self::denied( $route ) ) {
			return false;
		}
		/**
		 * Whether agents may read this REST route through rest-read. Routes the
		 * plugin always refuses (its own, OAuth, application passwords) stay refused.
		 *
		 * @param bool   $allowed Whether the route is on the allowlist.
		 * @param string $route   The normalised route.
		 */
		return (bool) apply_filters( 'site_switchboard_rest_read_route_allowed', self::in_list( $route, self::allowed_routes() ), $route );
	}

	/**
	 * Splits what an agent passed as a route into the route and its query,
	 * accepting full URLs, /wp-json/ paths and ?rest_route= forms.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	private static function split( string $raw ): array {
		$raw   = trim( $raw );
		$query = array();
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) ) {
			$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
			$qs   = (string) wp_parse_url( $raw, PHP_URL_QUERY );
			$raw  = $path . ( '' !== $qs ? '?' . $qs : '' );
		}
		$hash = strpos( $raw, '#' );
		if ( false !== $hash ) {
			$raw = substr( $raw, 0, $hash );
		}
		$route = $raw;
		$q     = strpos( $raw, '?' );
		if ( false !== $q ) {
			$route = substr( $raw, 0, $q );
			parse_str( substr( $raw, $q + 1 ), $query );
		}
		if ( array_key_exists( 'rest_route', $query ) ) {
			$route = is_string( $query['rest_route'] ) ? $query['rest_route'] : '';
			unset( $query['rest_route'] );
			$q = strpos( $route, '?' );
			if ( false !== $q ) {
				parse_str( substr( $route, $q + 1 ), $inner );
				$query = array_merge( $query, $inner );
				$route = substr( $route, 0, $q );
			}
		} else {
			$route = (string) preg_replace( '#^/*(?:index\.php/*)?(?:wp-json(?=/|$))?#i', '', $route );
		}
		return array( $route, $query );
	}

	/**
	 * @param mixed $data
	 * @return mixed
	 */
	private static function strip_links( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		unset( $data['_links'], $data['_embedded'] );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::strip_links( $value );
			}
		}
		return $data;
	}

	/**
	 * Withholds what get-post-meta withholds by name, in the meta, acf and
	 * meta_data parts of a response: such a field is left out, and such a key
	 * inside another field keeps its place with its value replaced. Keys that
	 * are internal to WordPress or a plugin are left out of meta_data too.
	 *
	 * @param mixed $data
	 * @param bool  $posts Whether the items of this response are posts, such as products or coupons.
	 * @return mixed
	 */
	private static function strip_secret_fields( $data, bool $posts = false ) {
		if ( $data instanceof \stdClass ) {
			return (object) self::strip_secret_fields( (array) $data, $posts );
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $value ) {
			if ( 'meta_data' === $key && is_array( $value ) ) {
				$post         = $posts && isset( $data['id'] ) ? get_post( (int) $data['id'] ) : null;
				$data[ $key ] = self::named_entries( $value, $post );
			} elseif ( ( 'meta' === $key || 'acf' === $key ) && ( is_array( $value ) || $value instanceof \stdClass ) ) {
				$fields = (array) $value;
				foreach ( $fields as $name => $field ) {
					if ( PostMeta::looks_secret( (string) $name ) || PostMeta::is_elementor( (string) $name ) ) {
						unset( $fields[ $name ] );
					} else {
						$fields[ $name ] = PostMeta::withhold_secrets( $field, (string) $name );
					}
				}
				$data[ $key ] = is_array( $value ) ? $fields : (object) $fields;
			} else {
				$data[ $key ] = self::strip_secret_fields( $value, $posts );
			}
		}
		return $data;
	}

	/**
	 * WooCommerce lists custom fields as key and value entries, some with a
	 * display_key and display_value that say the same again. The keys are held
	 * to what get-post-meta allows.
	 *
	 * @param array<int|string,mixed> $entries
	 * @param \WP_Post|null           $post    The post they belong to, when they belong to one.
	 * @return array<int,array<string,mixed>>
	 */
	private static function named_entries( array $entries, ?\WP_Post $post ): array {
		$out = array();
		foreach ( $entries as $entry ) {
			$entry = $entry instanceof \JsonSerializable ? $entry->jsonSerialize() : (array) $entry;
			if ( ! isset( $entry['key'] ) ) {
				continue;
			}
			$key    = (string) $entry['key'];
			$label  = is_string( $entry['display_key'] ?? null ) ? str_replace( ' ', '_', $entry['display_key'] ) : '';
			$closed = $post ? null !== PostMeta::key_problem( $key, $post ) : is_protected_meta( $key, 'post' );
			if ( $closed || PostMeta::looks_secret( $key ) || PostMeta::looks_secret( $label ) ) {
				continue;
			}
			$hidden = PostMeta::holds_secrets( $entry['value'] ?? null, $key );
			foreach ( array_diff( array_keys( $entry ), array( 'id', 'key' ) ) as $part ) {
				$entry[ $part ] = PostMeta::withhold_secrets( $entry[ $part ], $key );
			}
			// Text made from the value can spell out what was withheld from it.
			if ( $hidden && is_string( $entry['display_value'] ?? null ) ) {
				$entry['display_value'] = PostMeta::WITHHELD;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function read( $input = null ) {
		$input               = Support::arr( $input );
		list( $raw, $query ) = self::split( (string) ( $input['route'] ?? '' ) );
		$route               = self::normalise( $raw );
		if ( null === $route || ! self::route_allowed( $route ) ) {
			return Support::error( 'route_forbidden', __( 'That route cannot be read through this tool. list-rest-routes shows the routes that are open.', 'site-switchboard' ), 403 );
		}

		$request = new \WP_REST_Request( 'GET', $route );
		$params  = array_merge( $query, is_array( $input['params'] ?? null ) ? $input['params'] : array() );
		foreach ( $params as $key => $value ) {
			$key = (string) $key;
			if ( 0 === strpos( $key, '_method' ) || in_array( $key, array( 'rest_route', '_embed', '_envelope', '_jsonp' ), true ) ) {
				continue;
			}
			$request->set_param( $key, $value );
		}

		self::$dispatching_request = $request;
		try {
			$response = rest_do_request( $request );
		} finally {
			self::$dispatching_request = null;
		}
		$status  = $response->get_status();
		$users   = 1 === preg_match( '#^/wp/v2/users(?:/|$)#i', $route );
		$posts   = 1 === preg_match( '#^/wc(?:-analytics)?/(?:v\d+/)?(?:products|coupons)(?:/|$)#i', $route );
		$body    = self::strip_secret_fields( self::strip_links( rest_get_server()->response_to_data( $response, false ) ), $posts );
		$data    = Redact::personal( $body, $users ? array( 'name' ) : array(), false, $users ? array( 'slug', 'link', 'nickname' ) : array() );
		$encoded = (string) wp_json_encode( $data );

		if ( strlen( $encoded ) > self::MAX_BYTES ) {
			return new \WP_Error(
				'site_switchboard_response_too_large',
				__( 'The response is too large. Narrow it with _fields, per_page or a more specific route.', 'site-switchboard' ),
				array( 'status' => 413 )
			);
		}

		$headers = $response->get_headers();
		$result  = array(
			'status' => $status,
			'data'   => $data,
		);
		foreach ( array( 'X-WP-Total', 'X-WP-TotalPages' ) as $header ) {
			if ( isset( $headers[ $header ] ) ) {
				$result[ strtolower( str_replace( 'X-WP-', '', $header ) ) ] = (int) $headers[ $header ];
			}
		}
		return $result;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function routes( $input = null ): array {
		$input     = Support::arr( $input );
		$namespace = isset( $input['namespace'] ) ? trim( (string) $input['namespace'], '/' ) : '';
		$search    = isset( $input['search'] ) ? strtolower( (string) $input['search'] ) : '';
		$limit     = min( 100, max( 1, (int) ( $input['limit'] ?? 50 ) ) );
		$server    = rest_get_server();
		$allowed   = array_values(
			array_filter(
				self::allowed_routes(),
				static function ( string $route ): bool {
					return ! self::denied( $route );
				}
			)
		);

		if ( '' === $namespace ) {
			$list = array();
			foreach ( $server->get_namespaces() as $name ) {
				$prefix = '/' . strtolower( $name ) . '/';
				foreach ( $allowed as $route ) {
					if ( 0 === strpos( $route . '/', $prefix ) || 0 === strpos( $route, '#^' . $prefix ) ) {
						$list[] = $name;
						break;
					}
				}
			}
			return array( 'namespaces' => $list );
		}

		$routes = array();
		$total  = 0;
		foreach ( $server->get_routes( $namespace ) as $route => $handlers ) {
			$fixed  = rtrim( (string) preg_replace( '#\(.*$#', '', $route ), '/' );
			$sample = rtrim( (string) preg_replace( '#\(\?P<[^>]+>.*?\)#', '1', $route ), '/' );
			if ( self::denied( $route ) || ! ( self::in_list( $fixed, $allowed ) || self::in_list( $sample, $allowed ) ) || ( '' !== $search && false === strpos( strtolower( $route ), $search ) ) ) {
				continue;
			}
			++$total;
			if ( count( $routes ) >= $limit ) {
				continue;
			}
			$methods = array();
			foreach ( $handlers as $handler ) {
				$methods = array_merge( $methods, array_keys( (array) ( $handler['methods'] ?? array() ) ) );
			}
			$routes[] = array(
				'route'   => $route,
				'methods' => array_values( array_unique( $methods ) ),
			);
		}
		return array(
			'namespace' => $namespace,
			'routes'    => $routes,
			'total'     => $total,
		);
	}
}
