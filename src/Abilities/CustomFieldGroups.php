<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class CustomFieldGroups {

	public static function active(): bool {
		return function_exists( 'get_field' ) && function_exists( 'update_field' ) && function_exists( 'acf_get_field_groups' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$target = array(
			'post_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'term_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);

		return array(
			'api_version' => 1,
			'label'       => __( 'Advanced Custom Fields', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'Read and change ACF field values on posts and terms.', 'site-switchboard' ),
			'requires'    => array(
				'plugin' => array( 'advanced-custom-fields/acf.php', 'advanced-custom-fields-pro/acf.php' ),
				'name'   => 'Advanced Custom Fields',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'content' ),
			'skills'      => array(
				__( 'List the field groups to learn the field names, read the current values with get-acf-fields, then change only the fields that need it with update-acf-fields, passing the version you read as expected. Use field_changes to add or remove items in repeater and relationship fields instead of replacing them.', 'site-switchboard' ),
			),
			'restore'     => array(
				'acf' => array(
					'restore'  => static function ( string $selector, $before ): bool {
						return self::restore( false, $selector, $before );
					},
					'snapshot' => static function ( string $selector, array $change ) {
						return self::current( false, $selector, $change );
					},
				),
			),
			'abilities'   => array(
				'list-acf-field-groups' => array(
					'label'       => __( 'List ACF field groups', 'site-switchboard' ),
					'description' => __( 'List the Advanced Custom Fields groups with each field\'s name, label and type.', 'site-switchboard' ),
					'input'       => array(
						'limit' => Support::list_props()['limit'],
					),
					'execute'     => array( __CLASS__, 'list_groups' ),
					'permission'  => array( __CLASS__, 'can_list' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'get-acf-fields'        => array(
					'label'       => __( 'Get ACF fields', 'site-switchboard' ),
					'description' => __( 'Read Advanced Custom Fields values for one post or term: pass exactly one of post_id, term_id. Pass fields for specific field names. Values are raw as stored unless format is true.', 'site-switchboard' ),
					'input'       => array_merge(
						$target,
						array(
							'fields' => Support::list_props()['fields'],
							'format' => array( 'type' => 'boolean' ),
						)
					),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( __CLASS__, 'can_target' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-acf-fields'     => array(
					'label'       => __( 'Update ACF fields', 'site-switchboard' ),
					'description' => __( 'Set Advanced Custom Fields values on one post or term: pass exactly one of post_id, term_id, and values as an object of field name to value. Fields you leave out are not touched. For a repeater or relationship field, pass field_changes with add and remove to change items without replacing the rest. Only fields defined in an ACF field group can be set. Pass expected (the version from get-acf-fields) to refuse the change if any of the item\'s fields changed since you read them. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
					'input'       => array_merge(
						$target,
						array(
							'values'          => array(
								'type'        => 'object',
								'description' => __( 'Field name mapped to its new value; null deletes the value.', 'site-switchboard' ),
							),
							'field_changes'   => Write::list_patch_schema( __( 'Field name mapped to {add, remove} or {set}, for repeater, relationship and other list fields.', 'site-switchboard' ) ),
							'confirm_replace' => Write::confirm_replace_schema(),
						)
					),
					'write'       => array( __CLASS__, 'plan' ),
					'state_version' => array( __CLASS__, 'state' ),
					'permission'  => array( __CLASS__, 'can_target' ),
					'risk'        => 'destructive',
					'object_type' => 'acf',
					'idempotent'  => true,
					'versioned'   => true,
				),
			),
		);
	}

	/**
	 * The ACF location string for the target in the input, or null.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function selector( array $input ): ?string {
		$given = array();
		foreach ( array(
			'post_id' => '',
			'term_id' => 'term_',
		) as $key => $prefix ) {
			if ( ! empty( $input[ $key ] ) ) {
				$given[] = $prefix . (int) $input[ $key ];
			}
		}
		return 1 === count( $given ) ? $given[0] : null;
	}

	/**
	 * What a call would change, as field name to the value now, the value after
	 * and the names of the fields nested in it.
	 *
	 * @param array<string,mixed> $input
	 * @return array{0:string,1:int,2:array<string,array{0:mixed,1:mixed,2:array<string,string>}>}|null Post or term, its ID and the fields.
	 */
	public static function proposed( array $input ): ?array {
		$selector = self::selector( $input );
		if ( null === $selector || ! self::can_access( $selector ) ) {
			return null;
		}
		$values  = Support::arr( $input['values'] ?? null );
		$changes = Support::arr( $input['field_changes'] ?? null );
		$defined = self::target_fields( $selector );
		$names   = array_map( 'strval', array_keys( $values + $changes ) );
		if ( array_diff( $names, array_keys( $defined ) ) ) {
			return null;
		}
		$fields = array();
		foreach ( self::snapshot( $selector, $names ) as $name => $now ) {
			$aliases = self::sub_names( $defined[ $name ] );
			if ( array_key_exists( $name, $values ) ) {
				$fields[ $name ] = array( $now, $values[ $name ], $aliases );
				continue;
			}
			$list = Write::list_patch( is_array( $now ) ? $now : ( null === $now || '' === $now || false === $now ? array() : array( $now ) ), $changes[ $name ], true, (string) $name );
			if ( is_wp_error( $list ) ) {
				return null;
			}
			$fields[ $name ] = array( $now, $list, $aliases );
		}
		list( $kind, $id ) = self::split( $selector );
		return array( $kind, $id, $fields );
	}

	/**
	 * @return array{0:string,1:int}
	 */
	private static function split( string $selector ): array {
		if ( 0 === strpos( $selector, 'term_' ) ) {
			return array( 'term', (int) substr( $selector, 5 ) );
		}
		return array( 'post', (int) $selector );
	}

	/**
	 * Only posts and terms are targets. Journal rows from versions that also
	 * covered users keep their selector but are no longer restored.
	 */
	private static function supported( string $selector ): bool {
		return 0 !== strpos( $selector, 'user_' );
	}

	private static function can_access( string $selector ): bool {
		list( $kind, $id ) = self::split( $selector );
		switch ( $kind ) {
			case 'term':
				return $id > 0 && (bool) get_term( $id ) && current_user_can( 'edit_term', $id );
			default:
				return null !== Posts::allowed_post( $id ) && current_user_can( 'edit_post', $id );
		}
	}

	/**
	 * @param mixed $input
	 */
	public static function can_list( $input = null ): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_target( $input = null ): bool {
		$selector = self::selector( Support::arr( $input ) );
		return null === $selector ? current_user_can( 'edit_posts' ) : self::can_access( $selector );
	}

	/**
	 * Fields from the groups that apply to this target, by name. Only these
	 * can be read or written, so arbitrary meta stays out of reach.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function target_fields( string $selector ): array {
		list( $kind, $id ) = self::split( $selector );
		switch ( $kind ) {
			case 'term':
				$term   = get_term( $id );
				$screen = array( 'taxonomy' => $term instanceof \WP_Term ? $term->taxonomy : '' );
				break;
			default:
				$screen = array( 'post_id' => $id );
		}
		$out = array();
		foreach ( acf_get_field_groups( $screen ) as $group ) {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				$name = (string) $field['name'];
				if ( '' === $name || '_' === $name[0] || PostMeta::looks_secret( $name ) ) {
					continue;
				}
				$out[ $name ] = $field;
			}
		}
		return $out;
	}

	/**
	 * Names of the fields nested in this one, by field key: stored group,
	 * repeater and flexible content values are filed under the keys.
	 *
	 * @param array<string,mixed> $field
	 * @return array<string,string>
	 */
	private static function sub_names( array $field ): array {
		$subs = (array) ( $field['sub_fields'] ?? array() );
		foreach ( (array) ( $field['layouts'] ?? array() ) as $layout ) {
			$subs = array_merge( $subs, (array) ( $layout['sub_fields'] ?? array() ) );
		}
		$out = array();
		foreach ( $subs as $sub ) {
			$out[ (string) $sub['key'] ] = (string) $sub['name'];
			$out                        += self::sub_names( $sub );
		}
		return $out;
	}

	private static function can_edit_field( string $selector, string $name ): bool {
		list( $kind, $id ) = self::split( $selector );
		if ( 'post' === $kind ) {
			// ACF denies edit_post_meta for its own fields so they are only written through its API; edit_post is already checked.
			return true;
		}
		return current_user_can( 'edit_' . $kind . '_meta', $id, $name );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_groups( $input = null ): array {
		$limit  = min( 100, max( 1, (int) ( Support::arr( $input )['limit'] ?? 20 ) ) );
		$groups = array();
		foreach ( array_slice( acf_get_field_groups(), 0, $limit ) as $group ) {
			$fields = array();
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				$fields[] = array(
					'name'  => $field['name'],
					'label' => $field['label'],
					'type'  => $field['type'],
				);
			}
			$groups[] = array(
				'key'    => $group['key'],
				'title'  => $group['title'],
				'active' => ! empty( $group['active'] ),
				'fields' => $fields,
			);
		}
		return array(
			'groups' => $groups,
			'total'  => count( acf_get_field_groups() ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input    = Support::arr( $input );
		$selector = self::selector( $input );
		if ( null === $selector ) {
			return Support::error( 'bad_target', __( 'Pass exactly one of post_id or term_id.', 'site-switchboard' ) );
		}
		if ( ! self::can_access( $selector ) ) {
			return Support::not_found( 'target' );
		}
		$format  = ! empty( $input['format'] );
		$allowed = self::target_fields( $selector );
		$values  = array();
		if ( ! empty( $input['fields'] ) && is_array( $input['fields'] ) ) {
			foreach ( $input['fields'] as $name ) {
				$name = (string) $name;
				if ( ! isset( $allowed[ $name ] ) ) {
					/* translators: %s: field name */
					return Support::error( 'unknown_field', sprintf( __( '"%s" is not an ACF field on this item.', 'site-switchboard' ), $name ), 403 );
				}
				$values[ $name ] = get_field( $allowed[ $name ]['key'], $selector, $format );
			}
		} else {
			foreach ( (array) get_field_objects( $selector, $format ) as $name => $field ) {
				if ( isset( $allowed[ $name ] ) ) {
					$values[ $name ] = $field['value'] ?? null;
				}
			}
		}
		foreach ( $values as $name => $value ) {
			$values[ $name ] = PostMeta::withhold_secrets( $value, (string) $name, self::sub_names( $allowed[ $name ] ) );
		}
		return array(
			'target'  => $selector,
			'version' => self::version( $selector ),
			'values'  => (object) Redact::personal( $values, array(), true ),
		);
	}

	private static function has_value( string $selector, string $name ): bool {
		list( $kind, $id ) = self::split( $selector );
		return metadata_exists( $kind, $id, $name );
	}

	/**
	 * What the named fields hold now, as field name to value. A field with
	 * no stored value is null, which undo turns back into a delete.
	 *
	 * @param array<int,string> $names
	 * @return array<string,mixed>
	 */
	public static function snapshot( string $selector, array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			$out[ $name ] = self::has_value( $selector, $name ) ? ( get_field( $name, $selector, false ) ?? '' ) : null;
		}
		return $out;
	}

	/**
	 * Journal rows written before the value-only shape hold
	 * `{exists, value}` per field.
	 *
	 * @param mixed $state
	 */
	private static function is_legacy_state( $state ): bool {
		return is_array( $state ) && 2 === count( $state ) && array_key_exists( 'value', $state ) && isset( $state['exists'] ) && is_bool( $state['exists'] );
	}

	/**
	 * @param mixed $state
	 * @return mixed
	 */
	private static function state_value( $state ) {
		if ( self::is_legacy_state( $state ) ) {
			return $state['exists'] ? $state['value'] : null;
		}
		return $state;
	}

	public static function version( string $selector ): string {
		return Write::hash( self::snapshot( $selector, array_map( 'strval', array_keys( self::target_fields( $selector ) ) ) ) );
	}

	/**
	 * What an approval is bound to: the fields the call changes.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function state( array $input ): string {
		$selector = self::selector( $input );
		$names    = array_keys( Support::arr( $input['values'] ?? null ) + Support::arr( $input['field_changes'] ?? null ) );
		return null === $selector ? '' : Write::exact( self::snapshot( $selector, array_map( 'strval', $names ) ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( $input = null ) {
		$input    = Support::arr( $input );
		$selector = self::selector( $input );
		$values   = $input['values'] ?? array();
		$changes  = $input['field_changes'] ?? array();
		if ( null === $selector ) {
			return Support::error( 'bad_target', __( 'Pass exactly one of post_id or term_id.', 'site-switchboard' ) );
		}
		if ( ! is_array( $values ) || ! is_array( $changes ) || ( array() === $values && array() === $changes ) ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field value.', 'site-switchboard' ) );
		}
		if ( ! self::can_access( $selector ) ) {
			return Support::not_found( 'target' );
		}

		$defined = self::target_fields( $selector );
		$unknown = array_diff( array_map( 'strval', array_merge( array_keys( $values ), array_keys( $changes ) ) ), array_keys( $defined ) );
		if ( $unknown ) {
			/* translators: %s: comma separated field names */
			return Support::error( 'unknown_field', sprintf( __( 'Not ACF fields on this item: %s.', 'site-switchboard' ), implode( ', ', $unknown ) ), 403 );
		}
		foreach ( array_merge( array_keys( $values ), array_keys( $changes ) ) as $name ) {
			if ( ! self::can_edit_field( $selector, (string) $name ) ) {
				/* translators: %s: field name */
				return Support::error( 'meta_forbidden', sprintf( __( 'You cannot change the field "%s".', 'site-switchboard' ), (string) $name ), 403 );
			}
		}

		foreach ( $values as $name => $value ) {
			$field = $defined[ $name ];
			if ( PostMeta::has_marker( $value ) || PostMeta::holds_secrets( get_field( $field['key'], $selector, false ), (string) $name, self::sub_names( $field ) ) ) {
				return PostMeta::withheld_error( (string) $name );
			}
		}

		$deleting = in_array( null, $values, true );
		foreach ( $changes as $name => $spec ) {
			if ( array_key_exists( $name, $values ) ) {
				/* translators: %s: field name */
				return Support::error( 'bad_list_change', sprintf( __( '"%s" is in both values and field_changes.', 'site-switchboard' ), (string) $name ) );
			}
			$now = get_field( $defined[ $name ]['key'], $selector, false );
			if ( PostMeta::patch_hits_withheld( $now, $spec, (string) $name, self::sub_names( $defined[ $name ] ) ) ) {
				return PostMeta::withheld_error( (string) $name );
			}
			$new = Write::list_patch( is_array( $now ) ? $now : ( null === $now || '' === $now || false === $now ? array() : array( $now ) ), $spec, ! empty( $input['confirm_replace'] ), (string) $name );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$values[ $name ] = $new;
		}

		list( $kind, $id ) = self::split( $selector );
		$names             = array_map( 'strval', array_keys( $values ) );
		return array(
			'id'          => $selector,
			'destructive' => $deleting || ( 'post' === $kind && UpdatePost::is_destructive( get_post( $id ), array() ) ),
			'snapshot'    => static function () use ( $selector, $names ) {
				return self::snapshot( $selector, $names );
			},
			'version'     => static function () use ( $selector ) {
				return self::version( $selector );
			},
			'mutate'      => static function () use ( $values, $defined, $selector, $names ) {
				foreach ( $values as $name => $value ) {
					if ( null === $value ) {
						delete_field( $defined[ $name ]['key'], $selector );
					} else {
						update_field( $defined[ $name ]['key'], $value, $selector );
					}
				}
				return array(
					'target'  => $selector,
					'changed' => $names,
				);
			},
		);
	}

	/**
	 * @param mixed $current
	 * @param array<string,mixed> $change
	 * @return mixed
	 */
	public static function current( $current, string $selector, array $change ) {
		if ( ! self::active() || ! self::supported( $selector ) ) {
			return false;
		}
		$after = json_decode( (string) ( $change['after'] ?? '' ), true );
		if ( ! is_array( $after ) ) {
			return false;
		}
		$now = self::snapshot( $selector, array_map( 'strval', array_keys( $after ) ) );
		if ( ! self::is_legacy_state( reset( $after ) ) ) {
			return $now;
		}
		return array_map(
			static function ( $value ) {
				return array(
					'exists' => null !== $value,
					'value'  => $value,
				);
			},
			$now
		);
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 */
	public static function restore( $restored, string $selector, $before ): bool {
		if ( ! self::active() || ! self::supported( $selector ) || ! is_array( $before ) ) {
			return false;
		}
		$defined = self::target_fields( $selector );
		foreach ( $before as $name => $state ) {
			$ref = $defined[ $name ]['key'] ?? (string) $name;
			$value = self::state_value( $state );
			if ( null === $value ) {
				delete_field( $ref, $selector );
			} else {
				update_field( $ref, $value, $selector );
			}
		}
		return true;
	}
}
