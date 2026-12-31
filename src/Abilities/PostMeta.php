<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class PostMeta {

	private const MAX_VALUE = 2000;

	/** Stands in for what is filed under a secret name inside a value, so its shape stays visible. */
	public const WITHHELD = '[withheld: secret field]';

	private const KATINA_TYPES = array( 'katina_link', 'katina_coupon' );

	private const SECRET_ANYWHERE = '/password|passwd|passphrase|secret|token|api[_\-.]?key|apikey|private[_\-.]?key|access[_\-.]?key|credential|bearer|license[_\-.]?key|signature/i';
	private const SECRET_WORD     = '/(^|[_\-.])(pass|pwd|auth|nonce|cvv|salt)([_\-.]|$)/i';

	public static function register(): void {
		$post_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		Support::register(
			'get-post-meta',
			array(
				'label'       => __( 'Get post meta', 'site-switchboard' ),
				'description' => __( 'Read custom fields of a post or page. Pass keys for specific fields, or leave it out to list the readable ones. Long values are cut short. Internal fields that start with an underscore are only readable when the plugin that owns them exposes them.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => $post_id,
					'keys'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'limit'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 100,
						'description' => __( 'Most fields to return when keys is left out. Default 50.', 'site-switchboard' ),
					),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'get' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'update-post-meta',
			array(
				'label'       => __( 'Update post meta', 'site-switchboard' ),
				'description' => __( 'Set custom fields on a post or page. Pass meta as an object of key to value; a null value deletes the field, and fields you leave out are not touched. For a field that holds a list, pass meta_changes with add and remove to change items without replacing the rest. Pass expected (the version from get-post-meta) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'         => $post_id,
					'meta'            => array(
						'type'        => 'object',
						'description' => __( 'Field name mapped to its new value; null deletes the field.', 'site-switchboard' ),
					),
					'meta_changes'    => Write::list_patch_schema( __( 'Field name mapped to {add, remove} or {set}, for fields that hold a list.', 'site-switchboard' ) ),
					'confirm_replace' => Write::confirm_replace_schema(),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'update' ),
				'perm'        => array( __CLASS__, 'can_update' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	public static function looks_secret( string $key ): bool {
		// ACF numbers the rows in between, as in api_0_key.
		$key .= ' ' . preg_replace( '/_\d+(?=_)/', '', $key );
		return 1 === preg_match( self::SECRET_ANYWHERE, $key ) || 1 === preg_match( self::SECRET_WORD, $key );
	}

	/**
	 * Whether a name is secret by itself or together with the one above it,
	 * as "key" is under "api".
	 */
	public static function secret_under( string $parent, string $name ): bool {
		return self::looks_secret( $name ) || ( '' !== $parent && self::looks_secret( $parent . '_' . $name ) );
	}

	/**
	 * The value with whatever is filed under a secret name, at any depth,
	 * replaced by the WITHHELD marker.
	 *
	 * @param mixed                $value
	 * @param string               $name    The name the value is filed under.
	 * @param array<string,string> $aliases Names of keys that don't spell them out, such as ACF field keys.
	 * @return mixed The value itself when nothing was withheld.
	 */
	public static function withhold_secrets( $value, string $name = '', array $aliases = array() ) {
		$data    = $value instanceof \JsonSerializable ? $value->jsonSerialize() : $value;
		$entries = is_object( $data ) ? get_object_vars( $data ) : $data;
		if ( ! is_array( $entries ) ) {
			return $value;
		}
		$changed = false;
		foreach ( $entries as $key => $item ) {
			$child = is_int( $key ) ? $name : (string) ( $aliases[ $key ] ?? $key );
			if ( ! is_int( $key ) && self::secret_under( $name, $child ) ) {
				// An empty value or a switch holds nothing to keep back.
				$new = null === $item || is_bool( $item ) || '' === $item || array() === $item ? $item : self::WITHHELD;
			} else {
				$new = self::withhold_secrets( $item, $child, $aliases );
			}
			if ( $new !== $item ) {
				$entries[ $key ] = $new;
				$changed         = true;
			}
		}
		if ( ! $changed ) {
			return $value;
		}
		return is_object( $data ) ? (object) $entries : $entries;
	}

	/**
	 * @param mixed                $value
	 * @param array<string,string> $aliases
	 */
	public static function holds_secrets( $value, string $name, array $aliases = array() ): bool {
		return self::withhold_secrets( $value, $name, $aliases ) !== $value;
	}

	/**
	 * Whether a value being written carries the marker, which would be stored
	 * in place of what it stands for.
	 *
	 * @param mixed $value
	 */
	public static function has_marker( $value ): bool {
		if ( is_string( $value ) ) {
			return false !== strpos( $value, self::WITHHELD );
		}
		foreach ( is_array( $value ) || is_object( $value ) ? (array) $value : array() as $item ) {
			if ( self::has_marker( $item ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an add, remove or set could store the marker, or drop, replace
	 * or confirm a guess at a withheld part of the list it changes.
	 *
	 * @param mixed                $current What is stored now.
	 * @param mixed                $spec
	 * @param array<string,string> $aliases
	 */
	public static function patch_hits_withheld( $current, $spec, string $name, array $aliases = array() ): bool {
		if ( self::has_marker( $spec ) ) {
			return true;
		}
		if ( ! self::holds_secrets( $current, $name, $aliases ) ) {
			return false;
		}
		// A list change numbers the items afresh, which would take the names off a map.
		return ! is_array( $spec ) || isset( $spec['set'] ) || array_values( (array) $current ) !== $current
			|| self::holds_secrets( $spec['add'] ?? array(), $name, $aliases )
			|| self::holds_secrets( $spec['remove'] ?? array(), $name, $aliases );
	}

	public static function withheld_error( string $key ): \WP_Error {
		/* translators: 1: field name, 2: the marker shown in place of a withheld value */
		return Support::error( 'withheld_value', sprintf( __( '"%1$s" has a part that is withheld from you and shown as %2$s, and this change would overwrite, remove or copy it. Nothing was changed. To change other items of a list, use add and remove; otherwise ask the site owner to make the change.', 'site-switchboard' ), $key, self::WITHHELD ), 409 );
	}

	/**
	 * Why a key can't be used on this post, or null when it can.
	 */
	public static function key_problem( string $key, \WP_Post $post ): ?string {
		if ( '' === $key || strlen( $key ) > 255 || 1 === preg_match( '/[\x00-\x1f]/', $key ) ) {
			return __( 'not a valid meta key', 'site-switchboard' );
		}
		if ( self::looks_secret( $key ) ) {
			return __( 'looks like it holds a secret', 'site-switchboard' );
		}
		if ( ! is_protected_meta( $key, 'post' ) ) {
			return null;
		}
		if ( self::filter_allows( $key, $post ) ) {
			return null;
		}
		if ( self::is_elementor( $key ) ) {
			return __( 'is internal to Elementor', 'site-switchboard' );
		}
		$registered = array_merge(
			get_registered_meta_keys( 'post' ),
			get_registered_meta_keys( 'post', $post->post_type )
		);
		if ( ! empty( $registered[ $key ]['show_in_rest'] ) ) {
			return null;
		}
		return __( 'is internal to WordPress or another plugin', 'site-switchboard' );
	}

	/**
	 * Elementor offers its raw design to REST. It can hold API keys, and code
	 * that no approval would show as code.
	 */
	public static function is_elementor( string $key ): bool {
		return 0 === stripos( $key, '_elementor' );
	}

	public static function katina_type( string $type ): bool {
		return in_array( $type, self::KATINA_TYPES, true );
	}

	public static function katina_allows( string $key, \WP_Post $post ): bool {
		return self::katina_type( $post->post_type ) && post_type_exists( $post->post_type ) && 0 === strpos( $key, '_katina_' );
	}

	public static function is_url_key( string $key, \WP_Post $post ): bool {
		return self::katina_allows( $key, $post ) && '_url' === substr( $key, -4 );
	}

	public static function filter_allows( string $key, \WP_Post $post ): bool {
		if ( self::katina_allows( $key, $post ) ) {
			return true;
		}
		/**
		 * Internal (underscore) meta keys agents may read and write.
		 *
		 * @param array<int,string> $keys
		 * @param \WP_Post          $post
		 */
		return in_array( $key, (array) apply_filters( 'site_switchboard_post_meta_allowed_keys', array(), $post ), true );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_update( $input = null ): bool {
		$input = Support::arr( $input );
		if ( ! Posts::can_edit( $input ) ) {
			return false;
		}
		$id = (int) ( $input['post_id'] ?? 0 );
		if ( $id <= 0 || ! get_post( $id ) ) {
			return true;
		}
		$post = get_post( $id );
		$keys = array_merge(
			array_keys( is_array( $input['meta'] ?? null ) ? $input['meta'] : array() ),
			array_keys( is_array( $input['meta_changes'] ?? null ) ? $input['meta_changes'] : array() )
		);
		foreach ( $keys as $key ) {
			if ( ! self::filter_allows( (string) $key, $post ) && ! current_user_can( 'edit_post_meta', $id, (string) $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}

		$all = (array) get_post_meta( $post->ID );
		if ( ! empty( $input['keys'] ) && is_array( $input['keys'] ) ) {
			$wanted = array_values( array_unique( array_map( 'strval', $input['keys'] ) ) );
			foreach ( $wanted as $key ) {
				$problem = self::key_problem( $key, $post );
				if ( null !== $problem ) {
					/* translators: 1: meta key, 2: reason */
					return Support::error( 'meta_forbidden', sprintf( __( 'The meta key "%1$s" cannot be read: %2$s.', 'site-switchboard' ), $key, $problem ), 403 );
				}
			}
			$limit = count( $wanted );
		} else {
			$wanted = array();
			foreach ( array_keys( $all ) as $key ) {
				if ( null === self::key_problem( (string) $key, $post ) ) {
					$wanted[] = (string) $key;
				}
			}
			$limit = min( 100, max( 1, (int) ( $input['limit'] ?? 50 ) ) );
		}

		$meta      = array();
		$truncated = array();
		foreach ( array_slice( $wanted, 0, $limit ) as $key ) {
			if ( ! isset( $all[ $key ] ) ) {
				$meta[ $key ] = null;
				continue;
			}
			$values = array_map( 'maybe_unserialize', (array) $all[ $key ] );
			$value  = count( $values ) > 1 ? $values : $values[0];
			$value  = self::withhold_secrets( $value, $key );
			if ( strlen( (string) wp_json_encode( $value ) ) > self::MAX_VALUE ) {
				$truncated[] = $key;
				$value       = is_string( $value ) ? mb_substr( $value, 0, self::MAX_VALUE ) : mb_substr( (string) wp_json_encode( $value ), 0, self::MAX_VALUE );
			}
			$meta[ $key ] = $value;
		}

		$result = array(
			'id'      => $post->ID,
			'meta'    => (object) Redact::personal( $meta, array(), true ),
			'total'   => count( $wanted ),
			'version' => Write::post_version( $post->ID ),
		);
		if ( $truncated ) {
			$result['truncated'] = $truncated;
		}
		return $result;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = Support::arr( $input );
		if ( empty( $input['meta'] ) && empty( $input['meta_changes'] ) ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one meta key to change.', 'site-switchboard' ) );
		}
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$plan = Write::prepare_extras( $post, array_intersect_key( $input, array_flip( array( 'meta', 'meta_changes', 'confirm_replace' ) ) ) );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		return Write::post(
			'update-post-meta',
			$input,
			UpdatePost::is_destructive( $post, array(), $plan ),
			static function ( \WP_Post $post ) use ( $plan ) {
				$error = Write::apply_extras( $post->ID, $plan );
				return $error ?? array( 'changed' => array_merge( array_keys( $plan['meta'] ), $plan['delete'] ) );
			}
		);
	}
}
