<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use Elementor\Core\Kits\Documents\Kit;
use Elementor\Fonts;
use Elementor\Plugin;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * The site-wide Elementor colours and fonts, kept in the active kit.
 */
final class ElementorKit {

	public const LISTS      = array(
		'colors' => array( 'system_colors', 'custom_colors' ),
		'fonts'  => array( 'system_typography', 'custom_typography' ),
	);
	private const PREFIX    = 'typography_';
	private const CHOICES   = array(
		'font_weight'     => array( '', '100', '200', '300', '400', '500', '600', '700', '800', '900', 'normal', 'bold' ),
		'text_transform'  => array( '', 'uppercase', 'lowercase', 'capitalize', 'none' ),
		'font_style'      => array( '', 'normal', 'italic', 'oblique' ),
		'text_decoration' => array( '', 'underline', 'overline', 'line-through', 'none' ),
	);
	private const SIZES     = array( 'font_size', 'line_height', 'letter_spacing' );
	private const DEVICES   = array( '', '_tablet', '_mobile' );
	private const UNITS     = array( 'px', 'em', 'rem', 'vw', '%' );
	private const MAX_ITEMS = 50;

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities(): array {
		$id    = array(
			'type'        => 'string',
			'maxLength'   => 40,
			'description' => __( 'The id from get-elementor-kit. Leave out to add a new one.', 'site-switchboard' ),
		);
		$title = array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 80,
		);
		$font  = array(
			'id'          => $id,
			'title'       => $title,
			'font_family' => array( 'type' => 'string' ),
		);
		foreach ( self::CHOICES as $key => $values ) {
			$font[ $key ] = array(
				'type' => 'string',
				'enum' => $values,
			);
		}
		foreach ( self::SIZES as $key ) {
			foreach ( self::DEVICES as $device ) {
				$font[ $key . $device ] = array(
					'type'                 => 'object',
					'properties'           => array(
						'size' => array( 'type' => 'number' ),
						'unit' => array(
							'type' => 'string',
							'enum' => self::UNITS,
						),
					),
					'required'             => array( 'size', 'unit' ),
					'additionalProperties' => false,
				);
			}
		}

		return array(
			'get-elementor-kit'    => array(
				'label'       => __( 'Get Elementor site style', 'site-switchboard' ),
				'description' => __( 'The site-wide Elementor colours and fonts with their ids, the screen sizes where the layout changes, and a version to pass as expected. To use one on an element, set __globals__ to globals/colors?id=ID or globals/typography?id=ID.', 'site-switchboard' ),
				'execute'     => array( __CLASS__, 'get' ),
				'permission'  => array( Elementor::class, 'can_read' ),
				'risk'        => 'read',
				'idempotent'  => true,
			),
			'update-elementor-kit' => array(
				'label'          => __( 'Update Elementor site style', 'site-switchboard' ),
				'description'    => __( 'Change or add site-wide Elementor colours and fonts. Pass the id of an existing one and only what changes, or leave out the id to add one with a title. This restyles every page that uses them, so it always waits for the site owner\'s approval. Pass expected (the version from get-elementor-kit).', 'site-switchboard' ),
				'input'          => array(
					'colors' => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => self::MAX_ITEMS,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'id'    => $id,
								'title' => $title,
								'color' => array(
									'type'        => 'string',
									'description' => __( 'Hex colour such as #1A2B3C, with two more digits for transparency if needed.', 'site-switchboard' ),
								),
							),
							'additionalProperties' => false,
						),
					),
					'fonts'  => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => self::MAX_ITEMS,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => $font,
							'additionalProperties' => false,
						),
					),
				),
				'write'          => array( __CLASS__, 'plan' ),
				'preview'        => array( __CLASS__, 'preview' ),
				'state_version'  => array( __CLASS__, 'state' ),
				'permission'     => array( __CLASS__, 'can_update' ),
				'risk'           => 'write',
				'object_type'    => Elementor::KIT_TYPE,
				'always_approve' => true,
				'versioned'      => true,
				'category'       => \RebelCode\SiteSwitchboard\Abilities\Registry::CATEGORY_CONTENT,
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_update( $input = null ): bool {
		return current_user_can( 'edit_theme_options' );
	}

	/**
	 * @return Kit|\WP_Error
	 */
	private static function kit() {
		$kit = Plugin::$instance->kits_manager->get_active_kit();
		if ( ! $kit instanceof Kit || (int) $kit->get_main_id() <= 0 || ! get_post( (int) $kit->get_main_id() ) ) {
			return Support::error( 'no_kit', __( 'This site has no Elementor site style yet. Open Site Settings in the Elementor editor and save once.', 'site-switchboard' ), 409 );
		}
		return $kit;
	}

	/**
	 * @param mixed $input
	 */
	public static function state( $input = null ): string {
		$kit = self::kit();
		return is_wp_error( $kit ) ? '' : Elementor::version( (int) $kit->get_main_id() );
	}

	/**
	 * A list of colours or fonts: what is stored, or Elementor's defaults
	 * while nothing is.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function items( Kit $kit, string $list ): array {
		$items = Elementor::page_settings( (int) $kit->get_main_id() )[ $list ] ?? $kit->get_settings( $list );
		return array_values( array_filter( Support::arr( $items ), 'is_array' ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$kit = self::kit();
		if ( is_wp_error( $kit ) ) {
			return $kit;
		}
		$out = array( 'id' => (int) $kit->get_main_id() );
		foreach ( self::LISTS as $kind => $lists ) {
			$out[ $kind ] = array();
			foreach ( $lists as $list ) {
				foreach ( self::items( $kit, $list ) as $item ) {
					$row = array(
						'id'     => (string) ( $item['_id'] ?? '' ),
						'title'  => Support::text( (string) ( $item['title'] ?? '' ) ),
						'custom' => 0 === strpos( $list, 'custom' ),
					);
					if ( 'colors' === $kind ) {
						$row['color'] = (string) ( $item['color'] ?? '' );
					}
					foreach ( 'fonts' === $kind ? $item : array() as $key => $value ) {
						if ( 0 === strpos( (string) $key, self::PREFIX ) && self::PREFIX . 'typography' !== $key && '' !== $value && '' !== ( $value['size'] ?? null ) ) {
							$row[ substr( (string) $key, strlen( self::PREFIX ) ) ] = $value;
						}
					}
					$out[ $kind ][] = $row;
				}
			}
		}
		$out['breakpoints'] = array();
		foreach ( Plugin::$instance->breakpoints->get_active_breakpoints() as $name => $breakpoint ) {
			$out['breakpoints'][] = array(
				'name'                               => (string) $name,
				'label'                              => (string) $breakpoint->get_label(),
				$breakpoint->get_direction() . '_px' => (int) $breakpoint->get_value(),
			);
		}
		$out['version'] = Elementor::version( $out['id'] );
		return $out;
	}

	/**
	 * Works out the new lists without saving them.
	 *
	 * @param array<string,mixed> $input
	 * @return array{kit:Kit,settings:array<string,mixed>,lines:array<int,string>,created:array<int,array<string,string>>,seen:string}|\WP_Error
	 */
	private static function prepare( array $input ) {
		$kit = self::kit();
		if ( is_wp_error( $kit ) ) {
			return $kit;
		}
		$denied = Elementor::denied( $kit );
		if ( $denied || Elementor::content_only() ) {
			return $denied ?? ElementorTree::design_error();
		}
		$seen     = Elementor::version( (int) $kit->get_main_id() );
		$settings = Elementor::page_settings( (int) $kit->get_main_id() );
		$lines    = array();
		$created  = array();
		foreach ( self::LISTS as $kind => $lists ) {
			$stored = array();
			foreach ( $lists as $list ) {
				$stored[ $list ] = self::items( $kit, $list );
			}
			foreach ( Support::arr( $input[ $kind ] ?? null ) as $wanted ) {
				$wanted = Support::arr( $wanted );
				$fields = 'colors' === $kind ? self::color_fields( $wanted ) : self::font_fields( $wanted );
				if ( is_wp_error( $fields ) ) {
					return $fields;
				}
				$id = (string) ( $wanted['id'] ?? '' );
				if ( '' === $id ) {
					$needed = 'colors' === $kind ? 'color' : self::PREFIX . 'font_family';
					if ( ! isset( $fields['title'], $fields[ $needed ] ) || '' === $fields['title'] ) {
						return Support::error( 'bad_value', __( 'A new colour needs a title and a color, a new font a title and a font_family. Nothing was changed.', 'site-switchboard' ) );
					}
					$new                   = array_merge( array( '_id' => ElementorTree::new_id() ), $fields );
					$stored[ $lists[1] ][] = $new;
					$created[]             = array(
						'id'    => $new['_id'],
						'kind'  => $kind,
						'title' => $new['title'],
					);
					$lines[] = self::added_line( $kind, $fields );
					continue;
				}
				$found = false;
				foreach ( $lists as $list ) {
					foreach ( $stored[ $list ] as $index => $item ) {
						if ( ! isset( $item['_id'] ) || (string) $item['_id'] !== $id ) {
							continue;
						}
						$found = true;
						$diff  = array_filter(
							$fields,
							static function ( $value, $key ) use ( $item ): bool {
								return ( $item[ $key ] ?? null ) !== $value;
							},
							ARRAY_FILTER_USE_BOTH
						);
						if ( $diff ) {
							$stored[ $list ][ $index ] = array_merge( $item, $diff );
							$lines[] = self::changed_line( $kind, (string) ( $item['title'] ?? $id ), $item, $diff );
						}
					}
				}
				if ( ! $found ) {
					/* translators: %s: id */
					return Support::error( 'unknown_item', sprintf( __( 'The site style has no colour or font with the id "%s". Read them with get-elementor-kit. Nothing was changed.', 'site-switchboard' ), $id ), 404 );
				}
			}
			foreach ( $lists as $list ) {
				$changed = self::items( $kit, $list ) !== $stored[ $list ];
				if ( $changed ) {
					$settings[ $list ] = $stored[ $list ];
				}
			}
		}
		if ( ! $lines ) {
			return Support::error( 'nothing_to_change', __( 'The site style already looks like that. Nothing was changed.', 'site-switchboard' ) );
		}
		return array(
			'kit'      => $kit,
			'settings' => $settings,
			'lines'    => $lines,
			'created'  => $created,
			'seen'     => $seen,
		);
	}

	/**
	 * What differs between two recorded site styles, in words. A list that was
	 * never saved holds Elementor's defaults.
	 *
	 * @param array<string,mixed> $before As stored.
	 * @param array<string,mixed> $after  As stored.
	 * @return array<int,string> Not masked yet.
	 */
	public static function compare( array $before, array $after ): array {
		$lines = array();
		foreach ( self::LISTS as $kind => $lists ) {
			foreach ( $lists as $list ) {
				if ( ! isset( $before[ $list ] ) && ! isset( $after[ $list ] ) ) {
					continue;
				}
				$kit     = self::kit();
				$control = is_wp_error( $kit ) ? array() : ( ElementorSettings::controls_of( $kit )[ $list ] ?? array() );
				$default = Support::arr( $control['default'] ?? null );
				$old     = ElementorSettings::by_id( array_filter( Support::arr( $before[ $list ] ?? $default ), 'is_array' ) );
				$new     = ElementorSettings::by_id( array_filter( Support::arr( $after[ $list ] ?? $default ), 'is_array' ) );
				foreach ( array_diff_key( $old, $new ) as $id => $item ) {
					/* translators: %s: element */
					$lines[] = sprintf( __( 'Removed %s', 'site-switchboard' ), (string) ( $item['title'] ?? $id ) );
				}
				foreach ( $new as $id => $item ) {
					$code = (bool) ElementorSettings::code_in( '', array( $list => array( $old[ $id ] ?? array(), $item ) ), array( $list => $control ) );
					$from = $old[ $id ]['_id'] ?? '';
					$name = $item['_id'] ?? '';
					$name = $name === $from || ElementorSettings::is_plain_name( $name ) ? array() : array( 'id' => is_scalar( $name ) ? $name : '' );
					unset( $item['_id'] );
					if ( ! isset( $old[ $id ] ) ) {
						$lines[] = self::marked( self::added_line( $kind, $item + $name ), $code );
						continue;
					}
					$was  = array_diff_key( $old[ $id ], array( '_id' => '' ) );
					$diff = array_filter(
						array_udiff_assoc( $item + array_fill_keys( array_keys( $was ), '' ), $was, array( Elementor::class, 'differ' ) ),
						static function ( $value, $key ) use ( $was ): bool {
							// Saving fills in the fields a font never had.
							return self::PREFIX . 'typography' !== $key && ( ! self::is_unset( $value ) || ! self::is_unset( $was[ $key ] ?? '' ) );
						},
						ARRAY_FILTER_USE_BOTH
					);
					if ( $diff || $name ) {
						$title   = (string) ( $was['title'] ?? $id );
						$was    += array( 'id' => $from );
						$fields  = $diff + $name;
						$sides   = ElementorSettings::mask( array( self::summary( array_merge( array_fill_keys( array_keys( $fields ), '' ), array_intersect_key( $was, $fields ) ) ), self::summary( $fields ) ) );
						/* translators: %s: setting name */
						$line    = $sides[0] === $sides[1] ? sprintf( __( '%s: changes in a part that is hidden here', 'site-switchboard' ), '"' . $title . '"' ) : self::changed_line( $kind, $title, $was, $fields );
						$lines[] = self::marked( $line, $code );
					}
				}
			}
		}
		return $lines;
	}

	private static function marked( string $line, bool $code ): string {
		/* translators: %s: setting name */
		return $code ? sprintf( __( '%s (contains code)', 'site-switchboard' ), $line ) : $line;
	}

	/**
	 * @param array<string,mixed> $fields
	 */
	private static function added_line( string $kind, array $fields ): string {
		$fields = array_diff_key( $fields, array_filter( $fields, array( __CLASS__, 'is_unset' ) ) );
		/* translators: 1: name of the colour or font, 2: its values */
		return sprintf( 'colors' === $kind ? __( 'New colour "%1$s": %2$s', 'site-switchboard' ) : __( 'New font "%1$s": %2$s', 'site-switchboard' ), (string) ( $fields['title'] ?? '' ), self::summary( $fields ) );
	}

	/**
	 * @param array<string,mixed> $was
	 * @param array<string,mixed> $diff
	 */
	private static function changed_line( string $kind, string $title, array $was, array $diff ): string {
		/* translators: 1: name of the colour or font, 2: old values, 3: new values */
		return sprintf( 'colors' === $kind ? __( 'Colour "%1$s": %2$s to %3$s', 'site-switchboard' ) : __( 'Font "%1$s": %2$s to %3$s', 'site-switchboard' ), $title, self::summary( array_merge( array_fill_keys( array_keys( $diff ), '' ), array_intersect_key( $was, $diff ) ) ), self::summary( $diff ) );
	}

	/**
	 * @param array<string,mixed> $wanted
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function color_fields( array $wanted ) {
		$fields = self::title_field( $wanted );
		if ( isset( $wanted['color'] ) ) {
			$color = strtoupper( trim( (string) $wanted['color'] ) );
			if ( 1 !== preg_match( '/^#(?:[0-9A-F]{3,4}|[0-9A-F]{6}|[0-9A-F]{8})$/', $color ) ) {
				return Support::error( 'bad_value', __( 'color must be a hex colour such as #1A2B3C. Nothing was changed.', 'site-switchboard' ) );
			}
			$fields['color'] = $color;
		}
		return $fields;
	}

	/**
	 * @param array<string,mixed> $wanted
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function font_fields( array $wanted ) {
		$fields = array();
		if ( isset( $wanted['font_family'] ) ) {
			$family = (string) $wanted['font_family'];
			if ( ! isset( Fonts::get_fonts()[ $family ] ) ) {
				/* translators: %s: font name */
				return Support::error( 'bad_value', sprintf( __( 'Elementor does not offer the font "%s" on this site. Nothing was changed.', 'site-switchboard' ), $family ) );
			}
			$fields[ self::PREFIX . 'font_family' ] = $family;
		}
		foreach ( self::CHOICES as $key => $values ) {
			if ( isset( $wanted[ $key ] ) ) {
				if ( ! in_array( $wanted[ $key ], $values, true ) ) {
					/* translators: 1: field, 2: accepted values */
					return Support::error( 'bad_value', sprintf( __( '%1$s must be one of: %2$s. Nothing was changed.', 'site-switchboard' ), $key, implode( ', ', array_filter( $values, 'strlen' ) ) ) );
				}
				$fields[ self::PREFIX . $key ] = $wanted[ $key ];
			}
		}
		foreach ( self::SIZES as $size ) {
			foreach ( self::DEVICES as $device ) {
				$value = $wanted[ $size . $device ] ?? null;
				if ( null === $value ) {
					continue;
				}
				if ( ! is_array( $value ) || ! is_numeric( $value['size'] ?? null ) || ! in_array( $value['unit'] ?? null, self::UNITS, true ) || abs( (float) $value['size'] ) > 1000 ) {
					/* translators: %s: field */
					return Support::error( 'bad_value', sprintf( __( '%s needs a size up to 1000 and a unit: px, em, rem, vw or %%. Nothing was changed.', 'site-switchboard' ), $size . $device ) );
				}
				$fields[ self::PREFIX . $size . $device ] = array(
					'unit'  => $value['unit'],
					'size'  => $value['size'] + 0,
					'sizes' => array(),
				);
			}
		}
		if ( $fields ) {
			// Elementor ignores the other values until the font is switched to custom.
			$fields[ self::PREFIX . 'typography' ] = 'custom';
		}
		return array_merge( self::title_field( $wanted ), $fields );
	}

	/**
	 * @param array<string,mixed> $wanted
	 * @return array<string,string>
	 */
	private static function title_field( array $wanted ): array {
		return isset( $wanted['title'] ) ? array( 'title' => sanitize_text_field( (string) $wanted['title'] ) ) : array();
	}

	/**
	 * @param mixed $value
	 */
	private static function is_unset( $value ): bool {
		return '' === ( is_array( $value ) ? (string) ( $value['size'] ?? '' ) : (string) $value );
	}

	/**
	 * @param array<string,mixed> $fields
	 */
	private static function summary( array $fields ): string {
		$parts = array();
		foreach ( $fields as $key => $value ) {
			if ( self::PREFIX . 'typography' === $key ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = self::is_unset( $value ) ? '' : $value['size'] . ( $value['unit'] ?? '' );
			}
			$name    = str_replace( '_', ' ', 0 === strpos( (string) $key, self::PREFIX ) ? substr( (string) $key, strlen( self::PREFIX ) ) : (string) $key );
			$value   = '' === (string) $value ? __( 'not set', 'site-switchboard' ) : (string) $value;
			$parts[] = 'color' === $key ? $value : $name . ' ' . $value;
		}
		return implode( ', ', $parts );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( $input = null ) {
		$prepared = self::prepare( Support::arr( $input ) );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$id = (int) $prepared['kit']->get_main_id();
		return array(
			'id'       => (string) $id,
			'seen'     => $prepared['seen'],
			'snapshot' => static function () use ( $id ) {
				return Journal::snapshot_post( $id );
			},
			'version'  => static function () use ( $id ) {
				return Elementor::version( $id );
			},
			'current'  => static function () {
				return self::get();
			},
			'mutate'   => static function () use ( $id, $prepared ) {
				$before = Journal::snapshot_post( $id );
				$saved  = Elementor::save( $prepared['kit'], array( 'settings' => $prepared['settings'] ) );
				if ( ! $saved ) {
					$error = Elementor::put_back( $id, $before );
					self::rebuild( $id );
					return $error;
				}
				Elementor::keep_settings( $id, $prepared['settings'] );
				Plugin::$instance->documents->get( $id, false );
				$out = array(
					'id'      => $id,
					'changes' => $prepared['lines'],
				);
				if ( $prepared['created'] ) {
					$out['created'] = $prepared['created'];
				}
				return $out;
			},
		);
	}

	/**
	 * Puts the site style back and has every page's styles built again.
	 *
	 * @param mixed $before
	 */
	public static function restore( string $id, $before ): bool {
		if ( ! Elementor::restore( $id, $before ) ) {
			return false;
		}
		self::rebuild( (int) $id );
		return true;
	}

	public static function rebuild( int $id ): void {
		if ( Elementor::active() ) {
			Plugin::$instance->files_manager->clear_cache();
			Plugin::$instance->documents->get( $id, false );
		}
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( $input = null ): ?array {
		$prepared = self::prepare( Support::arr( $input ) );
		if ( is_wp_error( $prepared ) ) {
			return null;
		}
		return array(
			'kind'  => 'elementor',
			'title' => __( 'Changes to the site\'s Elementor colours and fonts', 'site-switchboard' ),
			'facts' => array( self::reach() ),
			'lists' => array( array( __( 'What changes', 'site-switchboard' ), $prepared['lines'] ) ),
		);
	}

	/**
	 * @return array{0:string,1:string}
	 */
	public static function reach(): array {
		$pages = new \WP_Query(
			array(
				'post_type'      => array_values( get_post_types_by_support( 'elementor' ) ),
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one count, only when an approval is created.
				'meta_query'     => Elementor::BUILT,
			)
		);
		$count = (int) $pages->found_posts;
		return array(
			__( 'Affects', 'site-switchboard' ),
			/* translators: %d: number of pages */
			sprintf( _n( 'The whole site: %d published page or template is built with Elementor, and it changes where it uses these colours or fonts', 'The whole site: %d published pages and templates are built with Elementor, and each changes where it uses these colours or fonts', $count, 'site-switchboard' ), $count ),
		);
	}
}
