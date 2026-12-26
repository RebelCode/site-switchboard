<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Support {

	/** @var array<string,callable> */
	private static array $permissions = array();

	/** @var array<string,callable> Listing checks supplied for tools registered elsewhere. */
	private static array $listing = array();

	/** @var array<string,true> Abilities this plugin registered itself. */
	private static array $owned = array();

	/**
	 * Whether the current user passes the ability's permission check when no
	 * input is given. Used to keep tools the connection can't run out of its list.
	 */
	public static function listable( string $ability ): bool {
		$check = self::$permissions[ $ability ] ?? self::$listing[ $ability ] ?? null;
		if ( null === $check ) {
			return true;
		}
		try {
			return true === call_user_func( $check, null );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Supplies the check that decides whether a tool registered elsewhere is
	 * listed for a connection with a role ceiling. It receives null, as this
	 * plugin's own permission callbacks do, and anything but true leaves the
	 * tool out. A tool left out is also refused when called, so return true
	 * unless no input would be allowed. It can't replace the check of a tool
	 * this plugin registered itself.
	 */
	public static function list_permission( string $ability, callable $permission ): void {
		self::$listing[ $ability ] = $permission;
	}

	public static function is_registered( string $ability ): bool {
		return isset( self::$permissions[ $ability ] );
	}

	/**
	 * Whether this plugin registered the ability. A name under the plugin's
	 * prefix that another plugin registered first doesn't count.
	 */
	public static function owns( string $ability ): bool {
		return isset( self::$owned[ $ability ] );
	}

	/**
	 * Whether the connection may use a tool: a search must not open what the
	 * owner turned off for the tool that reads it.
	 */
	public static function offered( string $name ): bool {
		$ability = Registry::PREFIX . $name;
		return Profiles::allows( $ability ) && ! in_array( $ability, (array) Settings::get( 'disabled_abilities' ), true );
	}

	/**
	 * Registers one ability with the plugin's defaults. Anything that is not
	 * read-only goes through Write: unknown arguments are refused, and
	 * versioned abilities accept `expected`.
	 *
	 * @param array<string,mixed> $def label, description, category, properties, required, exec, perm, ro, destructive, idempotent, versioned, output.
	 */
	public static function register( string $name, array $def ): void {
		self::$permissions[ Registry::PREFIX . $name ] = $def['perm'];
		$properties = $def['properties'] ?? array();
		$exec       = $def['exec'];
		if ( empty( $def['ro'] ) ) {
			if ( ! empty( $def['versioned'] ) ) {
				$properties['expected'] = Write::expected_schema();
			}
			Write::track( Registry::PREFIX . $name, array_keys( $properties ) );
			$exec = Write::wrap( Registry::PREFIX . $name, $exec );
		}
		$registered = wp_register_ability(
			Registry::PREFIX . $name,
			array(
				'label'               => $def['label'],
				'description'         => $def['description'],
				'category'            => $def['category'],
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $def['required'] ?? array(),
					'additionalProperties' => false,
				),
				'output_schema'       => $def['output'] ?? array( 'type' => 'object' ),
				'execute_callback'    => $exec,
				'permission_callback' => $def['perm'],
				'meta'                => array(
					'annotations'  => Registry::annotations( ! empty( $def['ro'] ), ! empty( $def['destructive'] ), ! empty( $def['idempotent'] ) ),
					'show_in_rest' => false,
					'mcp'          => array(
						'public' => false,
						'type'   => 'tool',
					),
				),
			)
		);
		self::claim( $registered );
	}

	/**
	 * Marks an ability this plugin just registered as its own.
	 *
	 * @param \WP_Ability|null $ability What wp_register_ability() returned.
	 */
	public static function claim( $ability ): void {
		if ( $ability instanceof \WP_Ability ) {
			self::$owned[ $ability->get_name() ] = true;
		}
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function list_props(): array {
		return array(
			'fields' => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Fields to return. Leave out for the compact default.', 'site-switchboard' ),
			),
			'limit'  => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100,
				'description' => __( 'Items per page. Default 20.', 'site-switchboard' ),
			),
			'page'   => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array<string,array<string,mixed>>
	 */
	public static function with_list_props( array $extra ): array {
		return array_merge( self::list_props(), $extra );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function arr( $input ): array {
		return is_array( $input ) ? $input : array();
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{0:int,1:int}
	 */
	public static function paging( array $input ): array {
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 20;
		$page  = isset( $input['page'] ) ? (int) $input['page'] : 1;
		return array( max( 1, min( 100, $limit ) ), max( 1, $page ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<int,string>|null
	 */
	public static function fields( array $input ): ?array {
		if ( empty( $input['fields'] ) || ! is_array( $input['fields'] ) ) {
			return null;
		}
		return array_values( array_filter( array_map( 'sanitize_key', $input['fields'] ) ) );
	}

	/**
	 * @param array<int,mixed> $items
	 * @return array<string,mixed>
	 */
	public static function page_result( array $items, int $total, int $limit, int $page ): array {
		return array(
			'items' => $items,
			'total' => $total,
			'page'  => $page,
			'pages' => (int) ceil( $total / max( 1, $limit ) ),
		);
	}

	public static function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'site_switchboard_' . $code, $message, array( 'status' => $status ) );
	}

	public static function not_found( string $what ): \WP_Error {
		/* translators: %s: kind of object, e.g. post */
		return self::error( 'not_found', sprintf( __( 'No %s with that ID.', 'site-switchboard' ), $what ), 404 );
	}

	public static function text( string $value ): string {
		return wp_strip_all_tags( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
	}
}
