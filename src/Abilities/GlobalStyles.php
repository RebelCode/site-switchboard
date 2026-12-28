<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class GlobalStyles {

	private const PARTS = array( 'settings', 'styles' );

	private const ITEM_MAX = 80;

	public static function supported(): bool {
		return wp_is_block_theme() || wp_theme_has_theme_json();
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		return current_user_can( 'edit_theme_options' ) && self::supported();
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		return array(
			'api_version' => 1,
			'label'       => __( 'Global styles', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'The colours, type, spacing and CSS saved for the active theme. Listed when the theme has a theme.json.', 'site-switchboard' ),
			'requires'    => array( 'detect' => array( __CLASS__, 'supported' ) ),
			'tags'        => array( 'design' ),
			'restore'     => array(
				'global_styles' => array(
					'restore'  => array( __CLASS__, 'restore' ),
					'snapshot' => array( __CLASS__, 'current' ),
				),
			),
			'abilities'   => array(
				'get-global-styles'    => array(
					'label'       => __( 'Get global styles', 'site-switchboard' ),
					'description' => __( 'Read the styles saved on this site (user), and the result after theme and WordPress defaults (merged). Pass path, such as ["styles","typography"], to read one part of both.', 'site-switchboard' ),
					'input'       => array(
						'path'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'merged' => array(
							'type'        => 'boolean',
							'description' => __( 'Set to false to leave the merged result out.', 'site-switchboard' ),
						),
					),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( __CLASS__, 'can_edit' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-global-styles' => array(
					'label'          => __( 'Update global styles', 'site-switchboard' ),
					'description'    => __( 'Merge changes into the saved styles. Keys you leave out stay as they are, a null value removes a key and a list replaces the list. Presets sit under an origin, such as settings.color.palette.custom. css replaces the additional CSS and needs a role that may edit CSS. It restyles the whole site, so it always waits for the site owner\'s approval. Pass expected (the version from get-global-styles).', 'site-switchboard' ),
					'input'          => array(
						'settings' => array( 'type' => 'object' ),
						'styles'   => array( 'type' => 'object' ),
						'css'      => array( 'type' => 'string' ),
					),
					'write'          => array( __CLASS__, 'plan' ),
					'preview'        => array( __CLASS__, 'preview' ),
					'state_version'  => array( __CLASS__, 'version' ),
					'permission'     => array( __CLASS__, 'can_edit' ),
					'risk'           => 'destructive',
					'always_approve' => true,
					'object_type'    => 'global_styles',
					'versioned'      => true,
					'idempotent'     => true,
				),
			),
		);
	}

	/**
	 * @return array<string,mixed> The saved post's fields, empty when there is none yet.
	 */
	private static function post( bool $create = false ): array {
		return \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), $create );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function data(): array {
		$data = json_decode( (string) ( self::post()['post_content'] ?? '' ), true );
		return is_array( $data ) ? $data : array();
	}

	public static function version(): string {
		return Write::hash( array( get_stylesheet(), self::data() ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function get( $input = null ): array {
		$input = Support::arr( $input );
		$path  = array_values( array_map( 'strval', (array) ( $input['path'] ?? array() ) ) );
		$user  = array_intersect_key( self::data(), array_flip( self::PARTS ) );
		$out   = array(
			'theme'   => get_stylesheet(),
			'version' => self::version(),
			'user'    => $user,
		);
		if ( ! isset( $input['merged'] ) || $input['merged'] ) {
			wp_clean_theme_json_cache();
			$out['merged'] = array_intersect_key( \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data(), array_flip( self::PARTS ) );
		}
		foreach ( array( 'user', 'merged' ) as $layer ) {
			if ( isset( $out[ $layer ] ) ) {
				$value         = $path ? _wp_array_get( $out[ $layer ], $path, null ) : $out[ $layer ];
				$out[ $layer ] = Redact::personal( $value, array(), true );
			}
		}
		return $out;
	}

	/**
	 * @param mixed $value
	 */
	private static function is_map( $value ): bool {
		return is_array( $value ) && array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	/**
	 * @param array<mixed> $base
	 * @param array<mixed> $patch
	 * @return array<mixed>
	 */
	private static function merge( array $base, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if ( null === $value ) {
				unset( $base[ $key ] );
			} elseif ( self::is_map( $value ) ) {
				$merged = self::merge( isset( $base[ $key ] ) && is_array( $base[ $key ] ) ? $base[ $key ] : array(), $value );
				if ( $merged ) {
					$base[ $key ] = $merged;
				} else {
					unset( $base[ $key ] );
				}
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	/**
	 * Leaf values with the keys leading to each. A list counts as one value.
	 *
	 * @param array<mixed>      $tree
	 * @param array<int,string> $prefix
	 * @return array<int,array{0:array<int,string>,1:mixed}>
	 */
	private static function walk( array $tree, array $prefix = array() ): array {
		$out = array();
		foreach ( $tree as $key => $value ) {
			$path = array_merge( $prefix, array( (string) $key ) );
			if ( self::is_map( $value ) ) {
				$out = array_merge( $out, self::walk( $value, $path ) );
			} else {
				$out[] = array( $path, $value );
			}
		}
		return $out;
	}

	/**
	 * @param array<mixed> $tree
	 * @return array<string,array{0:array<int,string>,1:mixed}> Leaves keyed so that no two paths collide.
	 */
	private static function leaves( array $tree ): array {
		$out = array();
		foreach ( self::walk( $tree ) as $leaf ) {
			$out[ (string) wp_json_encode( $leaf[0] ) ] = $leaf;
		}
		return $out;
	}

	/**
	 * A path for people to read. A key that would read as two, or start a new
	 * line in the preview, is shown quoted.
	 *
	 * @param array<int,string> $path
	 */
	private static function label( array $path ): string {
		$out = '';
		foreach ( $path as $key ) {
			if ( preg_match( '/[.\[\]"\s\p{C}]/u', $key ) ) {
				$out .= '[' . wp_json_encode( $key, JSON_UNESCAPED_SLASHES ) . ']';
			} else {
				$out .= ( '' === $out ? '' : '.' ) . $key;
			}
		}
		return $out;
	}

	/**
	 * The settings and styles that differ. Null is a value that isn't set.
	 *
	 * @param array<mixed> $old
	 * @param array<mixed> $new
	 * @return array<int,array{0:string,1:mixed,2:mixed}> Path to read, old value, new value.
	 */
	public static function changed( array $old, array $new ): array {
		$old = self::leaves( array_intersect_key( $old, array_flip( self::PARTS ) ) );
		$new = self::leaves( array_intersect_key( $new, array_flip( self::PARTS ) ) );
		$out = array();
		foreach ( $old + $new as $key => $leaf ) {
			$was = $old[ $key ][1] ?? null;
			$now = $new[ $key ][1] ?? null;
			if ( Write::exact( $was ) !== Write::exact( $now ) ) {
				$out[] = array( self::label( $leaf[0] ), $was, $now );
			}
		}
		return $out;
	}

	/**
	 * The one place that says what counts as additional CSS: a key named css
	 * under styles. A key called css anywhere else is an ordinary value.
	 *
	 * @param array<int,string> $path
	 */
	private static function is_css( array $path ): bool {
		return 'styles' === $path[0] && 'css' === end( $path );
	}

	/**
	 * @param array<mixed> $data Saved styles or a change to them.
	 * @return array<string,mixed> Every additional CSS value in it.
	 */
	private static function css_values( array $data ): array {
		$out = array();
		foreach ( self::walk( array_intersect_key( $data, array( 'styles' => 1 ) ) ) as list( $path, $value ) ) {
			if ( self::is_css( $path ) ) {
				$out[ (string) wp_json_encode( $path ) ] = $value;
			}
		}
		return $out;
	}

	/**
	 * @param mixed $value
	 */
	private static function contains( $value, string $needle ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( false !== strpos( (string) $key, $needle ) || self::contains( $item, $needle ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && false !== strpos( $value, $needle );
	}

	/**
	 * What a user without raw HTML access may not save: a value WordPress
	 * would strip, or markup in a value or a key. Custom settings are printed
	 * into the style block as they are, keys included.
	 *
	 * @param array<string,mixed> $patch settings and styles.
	 * @return array<int,string> Dotted paths that are refused.
	 */
	private static function unsafe_paths( array $patch ): array {
		$added = array_values(
			array_filter(
				self::walk( $patch ),
				static function ( array $leaf ): bool {
					return null !== $leaf[1];
				}
			)
		);
		$tree  = array( 'version' => \WP_Theme_JSON::LATEST_SCHEMA );
		foreach ( $added as list( $path, $value ) ) {
			_wp_array_set( $tree, $path, $value );
		}
		$safe   = \WP_Theme_JSON::remove_insecure_properties( $tree, 'custom' );
		$unsafe = array();
		foreach ( $added as list( $path, $value ) ) {
			$refused = self::contains( $path, '<' );
			// The text of additional CSS has its own capability check.
			if ( ! $refused && ! ( self::is_css( $path ) && is_string( $value ) ) ) {
				$kept    = _wp_array_get( $safe, $path, null );
				$refused = null === $kept || Write::exact( $kept ) !== Write::exact( $value ) || self::contains( $value, '<' );
			}
			if ( $refused ) {
				$unsafe[] = self::label( $path );
			}
		}
		return $unsafe;
	}

	/**
	 * Why this user may not make a change to the saved styles. An update and an
	 * undo are both held to it.
	 *
	 * @param bool                $css_changes Whether the change touches additional CSS.
	 * @param array<string,mixed> $css         The CSS values it leaves to check.
	 * @param array<string,mixed> $patch       The settings and styles it writes.
	 */
	private static function refusal( bool $css_changes, array $css, array $patch ): ?\WP_Error {
		if ( $css_changes ) {
			if ( ! current_user_can( 'edit_css' ) ) {
				return Support::error( 'css_forbidden', __( 'This connection\'s role cannot edit CSS, so nothing was changed.', 'site-switchboard' ), 403 );
			}
			if ( self::contains( array_values( $css ), '</' ) ) {
				return Support::error( 'bad_value', __( 'CSS cannot contain closing tags.', 'site-switchboard' ) );
			}
		}
		$unsafe = current_user_can( 'unfiltered_html' ) ? array() : self::unsafe_paths( $patch );
		return $unsafe ? Support::error(
			'unsafe_styles',
			/* translators: %s: setting paths */
			sprintf( __( 'WordPress does not let this role save these values, so nothing was changed: %s', 'site-switchboard' ), implode( ', ', array_slice( $unsafe, 0, 10 ) ) ),
			403
		) : null;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{old:array<string,mixed>,new:array<string,mixed>}|\WP_Error
	 */
	private static function resolve( array $input ) {
		$patch = array();
		foreach ( self::PARTS as $part ) {
			if ( isset( $input[ $part ] ) ) {
				if ( ! is_array( $input[ $part ] ) || ( $input[ $part ] && ! self::is_map( $input[ $part ] ) ) ) {
					return Support::error( 'bad_value', __( 'settings and styles must be objects.', 'site-switchboard' ) );
				}
				$patch[ $part ] = $input[ $part ];
			}
		}
		if ( array_key_exists( 'css', $input ) ) {
			$patch['styles']['css'] = '' === (string) $input['css'] ? null : (string) $input['css'];
		}
		if ( ! $patch ) {
			return Support::error( 'nothing_to_change', __( 'Pass settings, styles or css.', 'site-switchboard' ) );
		}
		$old = self::data();
		$new = self::merge( $old, $patch );

		$new_css = self::css_values( $new );
		$refusal = self::refusal( Write::exact( self::css_values( $old ) ) !== Write::exact( $new_css ), $new_css, $patch );
		if ( $refusal ) {
			return $refusal;
		}
		if ( Redact::adds_masked( (string) wp_json_encode( $new ), (string) wp_json_encode( $old ) ) ) {
			return Redact::masked_write_error();
		}
		$same = self::merge( $old, array() );
		unset( $same['version'], $same['isGlobalStylesUserThemeJSON'] );
		$compare = $new;
		unset( $compare['version'], $compare['isGlobalStylesUserThemeJSON'] );
		if ( Write::exact( $same ) === Write::exact( $compare ) ) {
			return Support::error( 'nothing_to_change', __( 'The styles already are like that, so nothing was changed.', 'site-switchboard' ) );
		}
		$new['version']                     = $new['version'] ?? \WP_Theme_JSON::LATEST_SCHEMA;
		$new['isGlobalStylesUserThemeJSON'] = true;
		return array(
			'old' => $old,
			'new' => $new,
		);
	}

	/**
	 * @return array{post_id:int,content:string}|null
	 */
	private static function snapshot(): ?array {
		$post = self::post();
		return isset( $post['ID'] ) ? array(
			'post_id' => (int) $post['ID'],
			'content' => (string) $post['post_content'],
		) : null;
	}

	/**
	 * @return array<string,mixed>|null|false
	 */
	public static function current( string $theme ) {
		return get_stylesheet() === $theme ? self::snapshot() : array( 'theme' => get_stylesheet() );
	}

	private static function save( int $post_id, string $content ) {
		$saved = RawSave::run(
			static function () use ( $post_id, $content ) {
				return wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $content,
						)
					),
					true
				);
			}
		);
		wp_clean_theme_json_cache();
		return $saved;
	}

	/**
	 * @param mixed $before
	 */
	public static function restore( string $theme, $before ): bool {
		if ( get_stylesheet() !== $theme ) {
			return false;
		}
		$now = self::snapshot();
		if ( null === $before ) {
			$done = null === $now || (bool) wp_delete_post( $now['post_id'], true );
			wp_clean_theme_json_cache();
			return $done;
		}
		if ( ! is_array( $before ) || null === $now ) {
			return false;
		}
		// Only what the undo adds or changes is checked: taking something out is always allowed.
		$parts = array_flip( self::PARTS );
		$held  = self::leaves( array_intersect_key( (array) json_decode( $now['content'], true ), $parts ) );
		$patch = array();
		foreach ( self::leaves( array_intersect_key( (array) json_decode( (string) $before['content'], true ), $parts ) ) as $key => list( $path, $value ) ) {
			if ( ! isset( $held[ $key ] ) || Write::exact( $value ) !== Write::exact( $held[ $key ][1] ) ) {
				_wp_array_set( $patch, $path, $value );
			}
		}
		$css = self::css_values( $patch );
		if ( self::refusal( (bool) $css, $css, $patch ) ) {
			return Journal::refuse( Journal::ERROR_CODE_NOT_ALLOWED );
		}
		return ! is_wp_error( self::save( $now['post_id'], (string) $before['content'] ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( array $input ) {
		$change = self::resolve( $input );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		return array(
			'id'       => get_stylesheet(),
			'snapshot' => static function () {
				return self::snapshot();
			},
			'version'  => array( __CLASS__, 'version' ),
			'current'  => static function () {
				return self::get( array( 'merged' => false ) );
			},
			'mutate'   => static function () use ( $change ) {
				$post = self::post( true );
				if ( empty( $post['ID'] ) ) {
					return Support::error( 'save_failed', __( 'The styles could not be saved.', 'site-switchboard' ), 500 );
				}
				$saved = self::save( (int) $post['ID'], (string) wp_json_encode( $change['new'], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) );
				return is_wp_error( $saved ) ? $saved : array( 'theme' => get_stylesheet() );
			},
		);
	}

	/**
	 * @param mixed $value
	 */
	public static function whole( $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		return is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * One value on one line of the list. A long one is cut and says so; the
	 * preview's code holds it whole.
	 *
	 * @param mixed $value
	 */
	private static function shown( $value ): string {
		if ( null === $value ) {
			return __( 'not set', 'site-switchboard' );
		}
		$text = is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
		if ( mb_strlen( $text ) <= self::ITEM_MAX ) {
			return $text;
		}
		/* translators: 1: the start of a value, 2: its length */
		return sprintf( __( '%1$s… (cut here, %2$d characters in all)', 'site-switchboard' ), mb_substr( $text, 0, self::ITEM_MAX ), mb_strlen( $text ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( array $input ): ?array {
		$change = self::resolve( $input );
		if ( is_wp_error( $change ) ) {
			return null;
		}
		$items    = array();
		$sections = array();
		foreach ( self::changed( $change['old'], $change['new'] ) as list( $path, $was, $now ) ) {
			/* translators: 1: setting path, 2: old value, 3: new value */
			$items[]    = (string) Redact::personal( sprintf( __( '%1$s: %2$s becomes %3$s', 'site-switchboard' ), $path, self::shown( $was ), self::shown( $now ) ), array(), true );
			$sections[] = ChangeText::section( $path, self::whole( $was ), self::whole( $now ) );
		}
		return array(
			'kind'  => 'global_styles',
			'title' => __( 'Change the site\'s styles', 'site-switchboard' ),
			'facts' => array(
				array( __( 'Where visitors see it', 'site-switchboard' ), __( 'Every page of the site, as soon as the change is made.', 'site-switchboard' ) ),
				array( __( 'Theme', 'site-switchboard' ), (string) wp_get_theme()->get( 'Name' ) ),
				array( __( 'Values changed', 'site-switchboard' ), (string) count( $items ) ),
			),
			'lists' => array( array( __( 'Changes', 'site-switchboard' ), $items ) ),
			'code'  => ChangeText::join( $sections ),
		);
	}
}
