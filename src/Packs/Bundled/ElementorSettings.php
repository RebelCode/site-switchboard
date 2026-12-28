<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use Elementor\Core\Frontend\Performance;
use Elementor\Modules\NestedElements\Base\Widget_Nested_Base;
use Elementor\Plugin;
use Elementor\User;
use RebelCode\SiteSwitchboard\Abilities\PostMeta;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;

defined( 'ABSPATH' ) || exit;

/**
 * The settings of one Elementor element: what may be read, what may be
 * written, and what a change does in words.
 */
final class ElementorSettings {

	/** Ends a string that was shortened for reading, so it can't be saved back over the full one. */
	public const CUT = '[cut: ask for this setting by name]';

	/** Elementor adds this site setting to every font family it prints. */
	private const FALLBACK = 'default_generic_fonts';

	private const DYNAMIC    = '__dynamic__';
	private const GLOBALS    = '__globals__';
	private const DEVICES    = '/_(?:widescreen|laptop|tablet_extra|tablet|mobile_extra|mobile)$/';
	private const NO_VALUE   = array( 'section', 'tab', 'tabs', 'raw_html', 'heading', 'divider', 'button', 'alert', 'notice', 'deprecated_notice' );
	private const ONE_VALUE  = array( 'text', 'textarea', 'wysiwyg', 'code', 'number', 'color', 'select', 'choose', 'switcher', 'font', 'date_time' );
	private const HTML       = array( 'html', 'wp-widget-custom_html' );
	private const GLOBAL_ID  = '#^globals/(?:colors|typography)\?id=[A-Za-z0-9_-]+$#D';
	private const TYPOGRAPHY = '/^(.*)_(?:font_family|font_size|font_weight|text_transform|font_style|text_decoration|line_height|letter_spacing|word_spacing)(?:_[a-z_]+)?$/';

	/** Anything written like a shortcode, since one can be added at any time. */
	private const SHORTCODE = '~\[?\[/?[^<>&/\[\]\x00-\x20="\']++[^\]]*+(?:\z(*COMMIT)(*F)|\]\]?)~';
	private const OPENING   = '~\[([^<>&/\[\]\x00-\x20="\']++)[^\]]*+(?:\z(*COMMIT)(*F)|(?<!/)\])~';

	/** A shortcode that prints the name of a tag or, outside quotes, something in it. */
	private const SHORTCODE_IN_TAG = '~</?(?:\[|[a-z](?:[^>"\'\[]++|"[^"]*+"|\'[^\']*+\')*+(?:\z(*COMMIT)(*F)|\[))~i';

	/** In place of a text PHP gave up on: a tag that is cut off, so it counts as code. */
	private const UNREADABLE = '<a';

	/** A style whose quotes and brackets are all closed, as a browser reads it: url() without quotes ends at the first bracket. */
	private const CLOSED = '~(?(DEFINE)(?<piece>(?<![\w\x80-\xff-])url\((?!\s*["\'])[^)]*+\)|[^"\'()\[\]u]++|u|"[^"\r\n\f]*+"|\'[^\'\r\n\f]*+\'|\((?&piece)*+\)|\[(?&piece)*+\]))^(?:(?&piece)|[)\]])*+$~iD';

	/** How a style can be printed: a font in quotes, and "url" can be the part before a bracket. */
	private const PRINTED = array( '%s', '"%s"', 'url%s' );

	/**
	 * A registered element or widget type, or null.
	 *
	 * @return \Elementor\Element_Base|null
	 */
	public static function type( string $name ) {
		$type = '' === $name ? null : ( Plugin::$instance->elements_manager->get_element_types( $name ) ?? Plugin::$instance->widgets_manager->get_widget_types( $name ) );
		return is_object( $type ) ? $type : null;
	}

	/**
	 * Elementor's newer elements keep typed values and their own styles
	 * instead of controls.
	 *
	 * @param object $type
	 */
	public static function is_typed( $type ): bool {
		return method_exists( $type, 'get_props_schema' );
	}

	/**
	 * Widgets such as tabs whose children belong one to one to the items in their settings.
	 */
	public static function is_nested( string $name ): bool {
		$type = self::type( $name );
		return $type instanceof Widget_Nested_Base;
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function controls( string $name ): array {
		$type = self::type( $name );
		return null === $type || self::is_typed( $type ) ? array() : self::controls_of( $type );
	}

	/**
	 * @param \Elementor\Controls_Stack $type An element, page or site style.
	 * @return array<string,array<string,mixed>>
	 */
	public static function controls_of( $type ): array {
		// Outside the editor Elementor keeps style controls apart and leaves them out unless asked.
		$split = is_callable( array( Performance::class, 'set_use_style_controls' ) );
		if ( $split ) {
			Performance::set_use_style_controls( true );
		}
		try {
			$stack = $type->get_stack();
		} finally {
			if ( $split ) {
				Performance::set_use_style_controls( false );
			}
		}
		$controls = self::mark_printed( (array) $stack['controls'] + (array) ( $stack['style_controls'] ?? array() ) );
		if ( isset( $controls[ self::FALLBACK ] ) ) {
			$controls[ self::FALLBACK ]['printed'] = true;
		}
		return $controls;
	}

	/**
	 * Marks the controls that have no styles of their own and still end up in
	 * the stylesheet, because another control's styles name them. The second
	 * colour of a gradient is one. The fields of a list go to the browser when
	 * the list does.
	 *
	 * @param array<string,array<string,mixed>> $controls
	 * @return array<string,array<string,mixed>>
	 */
	private static function mark_printed( array $controls ): array {
		$css = '';
		foreach ( $controls as $control ) {
			foreach ( (array) ( $control['selectors'] ?? array() ) as $selector => $rule ) {
				$css .= $selector . ' ' . ( is_string( $rule ) ? $rule : '' ) . ' ';
			}
		}
		preg_match_all( '/(?:\{\{|\|\|) *([^.{}| ]+)\./', $css, $found );
		$named = array_flip( $found[1] );
		foreach ( $controls as $key => $control ) {
			$name = (string) ( $control['name'] ?? $key );
			if ( isset( $named[ $name ] ) || isset( $named[ (string) preg_replace( self::DEVICES, '', $name ) ] ) ) {
				$controls[ $key ]['printed'] = true;
			}
			if ( isset( $control['fields'] ) ) {
				$controls[ $key ]['fields'] = self::mark_printed( (array) $control['fields'] );
				foreach ( empty( $control['frontend_available'] ) ? array() : array_keys( $controls[ $key ]['fields'] ) as $field ) {
					$controls[ $key ]['fields'][ $field ]['frontend_available'] = true;
				}
			}
		}
		return $controls;
	}

	/**
	 * @param array<string,mixed> $control
	 */
	private static function is_style( array $control ): bool {
		return ! empty( $control['selectors'] ) || ! empty( $control['printed'] );
	}

	/**
	 * Whether a name can stand in a selector without ending or widening it.
	 *
	 * @param mixed $name
	 */
	public static function is_plain_name( $name ): bool {
		return null === $name || ( is_scalar( $name ) && 1 === preg_match( '/^[\w\x80-\xff-]*$/D', (string) $name ) );
	}

	/**
	 * @param array<string,mixed> $control
	 */
	public static function takes_value( array $control ): bool {
		return ! in_array( (string) ( $control['type'] ?? '' ), self::NO_VALUE, true );
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 * @return array<string,mixed>|null
	 */
	private static function control( array $controls, string $key ): ?array {
		$control = $controls[ $key ] ?? null;
		if ( null === $control && 1 === preg_match( self::DEVICES, $key ) ) {
			$control = $controls[ (string) preg_replace( self::DEVICES, '', $key ) ] ?? null;
			$control = isset( $control['responsive'] ) ? $control : null;
		}
		return null !== $control && self::takes_value( $control ) ? $control : null;
	}

	/**
	 * Settings as an agent may see them: dynamic tags spelled out, secrets
	 * withheld and contact details masked.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	public static function mask( array $settings ): array {
		$settings = self::withhold_webhooks( (array) PostMeta::withhold_secrets( self::spell_out_dynamic( $settings ) ) );
		return (array) Redact::personal( $settings, array(), true );
	}

	/**
	 * @param array<mixed> $settings
	 * @return array<mixed>
	 */
	private static function spell_out_dynamic( array $settings ): array {
		foreach ( $settings as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( self::DYNAMIC !== $key ) {
				$settings[ $key ] = self::spell_out_dynamic( $value );
				continue;
			}
			foreach ( $value as $name => $tag ) {
				$data                      = is_string( $tag ) ? Plugin::$instance->dynamic_tags->tag_text_to_tag_data( $tag ) : null;
				$settings[ $key ][ $name ] = array(
					'tag'      => (string) ( $data['name'] ?? '' ),
					'settings' => (array) ( $data['settings'] ?? array() ),
				);
			}
		}
		return $settings;
	}

	/**
	 * A webhook address lets whoever holds it post to it, so it is a secret
	 * even though its name doesn't say so.
	 *
	 * @param array<mixed> $settings
	 * @return array<mixed>
	 */
	private static function withhold_webhooks( array $settings ): array {
		foreach ( $settings as $key => $value ) {
			if ( is_array( $value ) ) {
				$settings[ $key ] = self::withhold_webhooks( $value );
			} elseif ( is_string( $key ) && is_string( $value ) && false !== stripos( $key, 'webhook' ) && ! in_array( $value, array( '', 'yes', 'no' ), true ) ) {
				$settings[ $key ] = PostMeta::WITHHELD;
			}
		}
		return $settings;
	}

	/**
	 * Works out a settings change without saving it.
	 *
	 * @param string              $name     Element or widget type.
	 * @param array<string,mixed> $settings What is stored now.
	 * @param array<string,mixed> $patch    Settings to change. Null removes one, an object is merged, a list replaces.
	 * @return array{settings:array<string,mixed>,keys:array<int,string>,lines:array<int,string>,whole:array<int,string>,masked:bool}|\WP_Error
	 */
	public static function change( string $name, array $settings, array $patch ) {
		$type = self::type( $name );
		if ( null === $type ) {
			return self::unknown_type( $name );
		}
		if ( self::is_typed( $type ) ) {
			return self::typed_error( $name );
		}
		if ( in_array( $name, self::HTML, true ) && ! self::may_place_code( $name ) ) {
			return self::code_error( $name );
		}
		if ( self::contains( $patch, self::CUT ) ) {
			return Support::error( 'cut_value', __( 'A value was shortened when you read it, so saving it would lose the rest. Read that setting by name first. Nothing was changed.', 'site-switchboard' ), 409 );
		}
		if ( PostMeta::has_marker( $patch ) ) {
			return PostMeta::withheld_error( $name );
		}

		$controls = self::controls( $name );
		$new      = $settings;
		$special  = array_intersect_key( $patch, array_flip( array( self::DYNAMIC, self::GLOBALS ) ) );
		foreach ( array_diff_key( $patch, $special ) as $key => $value ) {
			$key     = (string) $key;
			$control = self::control( $controls, $key );
			if ( null === $control ) {
				/* translators: 1: setting name, 2: element type */
				return Support::error( 'unknown_setting', sprintf( __( '"%1$s" is not a setting of %2$s. Read its settings with get-elementor-widget. Nothing was changed.', 'site-switchboard' ), $key, $name ) );
			}
			if ( null !== $value && ! empty( $settings[ self::DYNAMIC ][ $key ] ) ) {
				/* translators: %s: setting name */
				return Support::error( 'dynamic_setting', sprintf( __( '"%s" is filled in by a dynamic tag, so a fixed value would not show. Remove the tag first by passing __dynamic__ with this setting set to null. Nothing was changed.', 'site-switchboard' ), $key ), 409 );
			}
			$error = self::check( $name, $key, $control, $value );
			if ( $error ) {
				return $error;
			}
			$merged = self::merge( $settings[ $key ] ?? null, self::fill_media( $control, $value, self::files( $control, $settings[ $key ] ?? null ) ), $control, $key );
			if ( is_wp_error( $merged ) ) {
				return $merged;
			}
			if ( null === $merged ) {
				unset( $new[ $key ] );
				continue;
			}
			$new[ $key ] = $merged;
			$new         = self::release_global( $new, $key );
		}
		foreach ( $special as $kind => $entries ) {
			$result = self::DYNAMIC === $kind ? self::change_dynamic( $new, $entries, $controls ) : self::change_globals( $new, $entries, $controls );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$new = $result;
		}

		$error = self::settle_media( $name, $controls, $settings, $new );
		if ( $error ) {
			return $error;
		}

		$keys = self::changed_keys( $settings, $new );
		$was  = self::mask( $settings );
		$old  = self::spell_out_dynamic( $settings );
		$now  = self::spell_out_dynamic( $new );
		foreach ( $keys as $key ) {
			if ( self::hits_masked( $old[ $key ] ?? null, $was[ $key ] ?? null, $now[ $key ] ?? null ) ) {
				return PostMeta::withheld_error( $key );
			}
		}
		if ( Redact::adds_masked( (string) wp_json_encode( $new ), (string) wp_json_encode( $settings ) ) ) {
			return Redact::masked_write_error();
		}
		return array(
			'settings' => $new,
			'keys'     => $keys,
			'lines'    => self::changes( $name, $controls, $keys, $settings, $new ),
			'whole'    => self::changes( $name, $controls, $keys, $settings, $new, true ),
			'masked'   => self::hides( $controls, $settings, $keys ) || self::hides( $controls, $new, $keys ),
		);
	}

	/**
	 * Gives files in a patch that name only an id their address, so it doesn't
	 * end up next to the address of the file they replace.
	 *
	 * @param array<string,mixed>                $control
	 * @param mixed                              $value
	 * @param array<int,array{id:int,url:mixed}> $known   Files the setting already held.
	 * @return mixed
	 */
	private static function fill_media( array $control, $value, array $known ) {
		if ( ! isset( $control['fields'] ) || ! is_array( $value ) ) {
			return ElementorMedia::fill( ElementorMedia::kind( $control ), $value, $known );
		}
		$fields = self::by_name( (array) $control['fields'] );
		foreach ( $value as $index => $item ) {
			foreach ( is_array( $item ) ? $item : array() as $field => $part ) {
				$value[ $index ][ $field ] = self::fill_media( self::control_of( $fields, (string) $field ), $part, $known );
			}
		}
		return $value;
	}

	/**
	 * The files a setting holds, those in its list items too.
	 *
	 * @param array<string,mixed> $control
	 * @param mixed               $value
	 * @return array<int,array{id:int,url:mixed}>
	 */
	private static function files( array $control, $value ): array {
		if ( ! isset( $control['fields'] ) || ! is_array( $value ) ) {
			return ElementorMedia::files( ElementorMedia::kind( $control ), $value );
		}
		$found = array();
		foreach ( array_filter( $value, 'is_array' ) as $item ) {
			$found = array_merge( $found, self::files_in( self::by_name( (array) $control['fields'] ), $item ) );
		}
		return $found;
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<mixed>                      $settings
	 * @return array<int,array{id:int,url:mixed}>
	 */
	public static function files_in( array $controls, array $settings ): array {
		$found = array();
		foreach ( $settings as $key => $value ) {
			$found = array_merge( $found, self::files( self::control_of( $controls, (string) $key ), $value ) );
		}
		return $found;
	}

	/**
	 * Checks that every file a change sets is one file, not the id of one and
	 * the address of another. What the page already had is left alone.
	 *
	 * @param string                            $name     Element or widget type.
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<mixed>                      $old
	 * @param array<mixed>                      $new      Files left without an address get theirs.
	 * @param array<int,array{id:int,url:mixed}> $known    Files that may stay, on top of those each setting already held.
	 */
	public static function settle_media( string $name, array $controls, array $old, array &$new, array $known = array() ): ?\WP_Error {
		foreach ( self::changed_keys( $old, $new ) as $key ) {
			$control = self::control_of( $controls, $key );
			$value   = $new[ $key ] ?? null;
			if ( ! is_array( $value ) || in_array( $key, array( self::DYNAMIC, self::GLOBALS ), true ) ) {
				continue;
			}
			$held = array_merge( $known, self::files( $control, $old[ $key ] ?? null ) );
			if ( isset( $control['fields'] ) ) {
				$fields = self::by_name( (array) $control['fields'] );
				$items  = self::by_id( Support::arr( $old[ $key ] ?? null ) );
				foreach ( $value as $index => $item ) {
					if ( is_array( $item ) ) {
						$error = self::settle_media( $name, $fields, Support::arr( $items[ $item['_id'] ?? $index ] ?? $items[ $index ] ?? null ), $item, $held );
						if ( $error ) {
							return $error;
						}
						$new[ $key ][ $index ] = $item;
					}
				}
				continue;
			}
			$kind        = ElementorMedia::kind( $control );
			$new[ $key ] = ElementorMedia::fill( $kind, $value, $held );
			$error       = ElementorMedia::error( $name, $key, $kind, $new[ $key ], $held );
			if ( $error ) {
				return $error;
			}
		}
		return null;
	}

	/**
	 * Settings for a person to read: files under the address the page shows,
	 * and secrets and contact details masked.
	 *
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<string,mixed>               $settings
	 * @return array<string,mixed>
	 */
	private static function display( array $controls, array $settings ): array {
		return self::mask( self::show_media( $controls, $settings ) );
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<mixed>                      $settings
	 * @return array<mixed>
	 */
	private static function show_media( array $controls, array $settings ): array {
		foreach ( $settings as $key => $value ) {
			if ( ! is_array( $value ) || in_array( $key, array( self::DYNAMIC, self::GLOBALS ), true ) ) {
				continue;
			}
			$control = self::control_of( $controls, (string) $key );
			if ( isset( $control['fields'] ) ) {
				$fields = self::by_name( (array) $control['fields'] );
				foreach ( $value as $index => $item ) {
					$settings[ $key ][ $index ] = is_array( $item ) ? self::show_media( $fields, $item ) : $item;
				}
				continue;
			}
			$settings[ $key ] = ElementorMedia::shown( ElementorMedia::kind( $control ), $value );
		}
		return $settings;
	}

	/**
	 * Files in stored settings whose id and address are of two files, in words.
	 *
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<mixed>                      $settings
	 * @param bool                              $masked   Set to true when part of them is masked.
	 * @return array<int,string>
	 */
	public static function mixed_up_media( array $controls, array $settings, bool &$masked ): array {
		$lines = array();
		foreach ( $settings as $key => $value ) {
			$control = self::control_of( $controls, (string) $key );
			if ( ! is_array( $value ) || self::DYNAMIC === $key ) {
				continue;
			}
			if ( isset( $control['fields'] ) ) {
				foreach ( array_filter( $value, 'is_array' ) as $item ) {
					$lines = array_merge( $lines, self::mixed_up_media( self::by_name( (array) $control['fields'] ), $item, $masked ) );
				}
				continue;
			}
			foreach ( ElementorMedia::mixed_up( ElementorMedia::kind( $control ), $value ) as $file ) {
				$text    = self::raw( self::mask( array( $key => $file ) )[ $key ] ?? null );
				$masked  = $masked || $text !== $file;
				$lines[] = self::label( $controls, (string) $key ) . ': ' . $text;
			}
		}
		return $lines;
	}

	/**
	 * @param array<mixed> $old
	 * @param array<mixed> $new
	 * @return array<int,string>
	 */
	public static function changed_keys( array $old, array $new ): array {
		$keys = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $key ) {
			if ( ( $old[ $key ] ?? null ) !== ( $new[ $key ] ?? null ) ) {
				$keys[] = (string) $key;
			}
		}
		return $keys;
	}

	/**
	 * Whether part of these settings is withheld or masked when a person reads
	 * them, as they are stored or in the words files are shown in.
	 *
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<string,mixed>               $settings
	 * @param array<int,string>                 $keys
	 */
	public static function hides( array $controls, array $settings, array $keys ): bool {
		$stored = array_intersect_key( $settings, array_flip( $keys ) );
		foreach ( array( $stored, self::show_media( $controls, $stored ) ) as $side ) {
			$side = self::spell_out_dynamic( $side );
			foreach ( self::mask( $side ) as $key => $value ) {
				if ( $value !== $side[ $key ] || self::raw( $value ) !== self::raw( $value, false ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a change would replace or drop a withheld value, or store what
	 * a masked one looked like.
	 *
	 * @param mixed $old
	 * @param mixed $seen The old value as an agent sees it.
	 * @param mixed $new
	 */
	private static function hits_masked( $old, $seen, $new ): bool {
		if ( $old === $seen ) {
			return false;
		}
		if ( ! is_array( $old ) || ! is_array( $seen ) ) {
			return PostMeta::WITHHELD === $seen ? $new !== $old : $new === $seen;
		}
		$new  = self::by_id( is_array( $new ) ? $new : array() );
		$seen = self::by_id( $seen );
		foreach ( self::by_id( $old ) as $key => $item ) {
			if ( array_key_exists( $key, $seen ) && self::hits_masked( $item, $seen[ $key ], $new[ $key ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A repeater's items keyed by their _id, so moving one doesn't look like changing it.
	 *
	 * @param array<mixed> $items
	 * @return array<mixed>
	 */
	public static function by_id( array $items ): array {
		$ids = array_filter( array_column( $items, '_id' ), 'is_scalar' );
		return $ids && count( $ids ) === count( $items ) && count( array_unique( $ids ) ) === count( $ids ) ? array_combine( $ids, $items ) : $items;
	}

	/**
	 * @param mixed               $old
	 * @param mixed               $value
	 * @param array<string,mixed> $control
	 * @return mixed|\WP_Error
	 */
	private static function merge( $old, $value, array $control, string $key ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_map = array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 );
		if ( isset( $control['fields'] ) ) {
			if ( ! $is_map ) {
				return self::with_ids( $value );
			}
			$items = self::by_id( is_array( $old ) ? $old : array() );
			foreach ( $value as $id => $fields ) {
				if ( ! isset( $items[ $id ]['_id'] ) ) {
					/* translators: 1: item id, 2: setting name */
					return Support::error( 'unknown_item', sprintf( __( 'There is no item "%1$s" in "%2$s". Use the _id of an item, or pass the whole list. Nothing was changed.', 'site-switchboard' ), $id, $key ), 404 );
				}
				if ( null === $fields ) {
					unset( $items[ $id ] );
					continue;
				}
				$items[ $id ] = self::merge_map( $items[ $id ], (array) $fields );
			}
			return array_values( $items );
		}
		return $is_map && is_array( $old ) ? self::merge_map( $old, $value ) : $value;
	}

	/**
	 * @param array<mixed> $old
	 * @param array<mixed> $patch
	 * @return array<mixed>
	 */
	private static function merge_map( array $old, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if ( null === $value ) {
				unset( $old[ $key ] );
				continue;
			}
			$deeper      = is_array( $value ) && is_string( key( $value ) ) && isset( $old[ $key ] ) && is_array( $old[ $key ] );
			$old[ $key ] = $deeper ? self::merge_map( $old[ $key ], $value ) : $value;
		}
		return $old;
	}

	/**
	 * @param array<int,mixed> $items
	 * @return array<int,mixed>
	 */
	private static function with_ids( array $items ): array {
		foreach ( $items as $index => $item ) {
			if ( is_array( $item ) && empty( $item['_id'] ) ) {
				$items[ $index ]['_id'] = ElementorTree::new_id();
			}
		}
		return $items;
	}

	/**
	 * A fixed value only shows once the site-wide style on the same setting is let go.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private static function release_global( array $settings, string $key ): array {
		$linked = array( $key );
		if ( 1 === preg_match( self::TYPOGRAPHY, $key, $match ) ) {
			$linked[] = $match[1] . '_typography';
		}
		foreach ( $linked as $name ) {
			if ( ! empty( $settings[ self::GLOBALS ][ $name ] ) ) {
				$settings[ self::GLOBALS ][ $name ] = '';
			}
		}
		return $settings;
	}

	/**
	 * @param mixed $value
	 */
	private static function is_global( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::GLOBAL_ID, $value );
	}

	/**
	 * @param array<string,mixed>               $settings
	 * @param mixed                             $entries
	 * @param array<string,array<string,mixed>> $controls
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function change_globals( array $settings, $entries, array $controls ) {
		foreach ( is_array( $entries ) ? $entries : array() as $key => $value ) {
			$key = (string) $key;
			if ( null === $value || '' === $value ) {
				unset( $settings[ self::GLOBALS ][ $key ] );
				continue;
			}
			if ( null === self::control( $controls, $key ) || ! self::is_global( $value ) ) {
				/* translators: %s: setting name */
				return Support::error( 'bad_global', sprintf( __( '"%s" can only point to a site colour or font, written as globals/colors?id=primary or globals/typography?id=primary, on a setting this element has. Nothing was changed.', 'site-switchboard' ), $key ) );
			}
			$settings[ self::GLOBALS ][ $key ] = $value;
		}
		if ( empty( $settings[ self::GLOBALS ] ) ) {
			unset( $settings[ self::GLOBALS ] );
		}
		return $settings;
	}

	/**
	 * @param array<string,mixed>               $settings
	 * @param mixed                             $entries
	 * @param array<string,array<string,mixed>> $controls
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function change_dynamic( array $settings, $entries, array $controls ) {
		foreach ( is_array( $entries ) ? $entries : array() as $key => $value ) {
			$key = (string) $key;
			if ( null === $value ) {
				unset( $settings[ self::DYNAMIC ][ $key ] );
				continue;
			}
			if ( ! self::may_place_code() ) {
				return self::code_error( $key );
			}
			$tag  = is_array( $value ) ? (string) ( $value['tag'] ?? '' ) : '';
			$args = is_array( $value ) ? Support::arr( $value['settings'] ?? array() ) : array();
			if ( null === self::control( $controls, $key ) || ! Plugin::$instance->dynamic_tags->get_tag_info( $tag ) ) {
				/* translators: 1: setting name, 2: dynamic tag name */
				return Support::error( 'bad_dynamic', sprintf( __( '"%1$s" cannot be filled by the dynamic tag "%2$s": the setting or the tag does not exist here. Nothing was changed.', 'site-switchboard' ), $key, $tag ) );
			}
			$reason = self::unsafe( $args, $key, false, true );
			if ( null !== $reason ) {
				return self::unsafe_error( $key, $reason );
			}
			$settings[ self::DYNAMIC ][ $key ] = Plugin::$instance->dynamic_tags->tag_data_to_tag_text( ElementorTree::new_id(), $tag, $args );
		}
		if ( empty( $settings[ self::DYNAMIC ] ) ) {
			unset( $settings[ self::DYNAMIC ] );
		}
		return $settings;
	}

	/**
	 * Whether a value may be stored in a setting.
	 *
	 * @param array<string,mixed> $control
	 * @param mixed               $value
	 */
	private static function check( string $name, string $key, array $control, $value ): ?\WP_Error {
		if ( null === $value ) {
			return null;
		}
		$kind = (string) ( $control['type'] ?? '' );
		if ( isset( $control['fields'] ) ) {
			return self::check_items( $name, $key, (array) $control['fields'], $value );
		}
		$is_list = is_array( $value );
		if ( ( $is_list && in_array( $kind, self::ONE_VALUE, true ) ) || ( ! $is_list && is_array( $control['default'] ?? null ) ) ) {
			/* translators: 1: setting name, 2: control type, 3: example value */
			return Support::error( 'bad_value', sprintf( __( 'That value does not fit "%1$s" (%2$s). Its default looks like this: %3$s. Nothing was changed.', 'site-switchboard' ), $key, $kind, (string) wp_json_encode( self::default_of( $key, $control ) ) ) );
		}
		$options = $control['options'] ?? null;
		if ( in_array( $kind, array( 'select', 'choose' ), true ) && is_array( $options ) && $options && empty( $control['groups'] ) && '' !== $value && ! isset( $options[ is_scalar( $value ) ? (string) $value : '' ] ) ) {
			/* translators: 1: setting name, 2: accepted values */
			return Support::error( 'bad_value', sprintf( __( '"%1$s" accepts: %2$s. Nothing was changed.', 'site-switchboard' ), $key, implode( ', ', array_filter( array_map( 'strval', array_keys( $options ) ), 'strlen' ) ) ) );
		}
		$empty = '' === $value || array() === $value;
		$may   = self::may_place_code( $name );
		if ( ! $empty && ! $may && self::is_code( $name, $key, $kind ) ) {
			return self::code_error( $key );
		}
		$reason = self::unsafe( $value, $key, self::is_style( $control ), $may );
		if ( null === $reason && ! $may && ( ElementorMedia::ends_style( $control, $value ) || self::runs_on( $control, $value ) ) ) {
			$reason = self::needs_code_rights();
		}
		if ( null === $reason && ! $may && self::adds_settings( $control, $value ) ) {
			$reason = __( 'an encoded quote or backslash can change other settings here, so it needs an administrator who may post unfiltered HTML', 'site-switchboard' );
		}
		return null === $reason ? null : self::unsafe_error( $key, $reason );
	}

	/**
	 * @param array<mixed> $fields
	 * @param mixed        $value
	 */
	private static function check_items( string $name, string $key, array $fields, $value ): ?\WP_Error {
		$controls = self::by_name( $fields );
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			if ( null === $item ) {
				continue;
			}
			if ( ! is_array( $item ) ) {
				/* translators: %s: setting name */
				return Support::error( 'bad_value', sprintf( __( '"%s" takes a list of objects, or an object of item _id to the fields to change. Nothing was changed.', 'site-switchboard' ), $key ) );
			}
			foreach ( $item as $field => $field_value ) {
				if ( '_id' === $field ) {
					if ( self::is_plain_name( $field_value ) ) {
						continue;
					}
					/* translators: %s: setting name */
					return Support::error( 'bad_value', sprintf( __( 'The _id of an item in "%s" can only hold letters, numbers, hyphens and underscores. Nothing was changed.', 'site-switchboard' ), $key ) );
				}
				$control = self::control( $controls, (string) $field );
				if ( null === $control ) {
					/* translators: 1: field name, 2: setting name, 3: accepted field names */
					return Support::error( 'unknown_setting', sprintf( __( '"%1$s" is not a field of the items in "%2$s". Fields: %3$s. Nothing was changed.', 'site-switchboard' ), $field, $key, implode( ', ', array_keys( array_filter( $controls, array( __CLASS__, 'takes_value' ) ) ) ) ) );
				}
				$error = self::check( $name, (string) $field, $control, $field_value );
				if ( $error ) {
					return $error;
				}
			}
		}
		return null;
	}

	/**
	 * The fields of a repeater's items, keyed by the name an item stores them under.
	 *
	 * @param array<mixed> $fields
	 * @return array<string,array<string,mixed>>
	 */
	private static function by_name( array $fields ): array {
		$controls = array();
		foreach ( $fields as $id => $field ) {
			$controls[ (string) ( $field['name'] ?? $id ) ] = (array) $field;
		}
		return $controls;
	}

	/**
	 * A setting's default as an agent may see it. A widget can fill one in
	 * from the site, such as the administrator's address in a form.
	 *
	 * @param array<string,mixed> $control
	 * @return mixed
	 */
	public static function default_of( string $key, array $control ) {
		return self::mask( array( $key => $control['default'] ?? '' ) )[ $key ];
	}

	/**
	 * Settings that put code or raw attributes on the page.
	 */
	private static function is_code( string $name, string $key, string $kind ): bool {
		return 'code' === $kind || in_array( $key, array( 'custom_css', '_attributes', 'custom_attributes' ), true ) || ( in_array( $name, self::HTML, true ) && in_array( $key, array( 'html', 'wp' ), true ) );
	}

	/**
	 * @param mixed $value
	 */
	public static function is_unsafe( $value, string $key, bool $style ): bool {
		return null !== self::unsafe( $value, $key, $style, false ) || ( $style && is_string( $value ) && self::stays_open( $value ) );
	}

	/**
	 * Why a value can't be stored, or null. Script addresses are never
	 * accepted; markup and styles that can run or restyle the page need
	 * unfiltered_html, which a connection's role limit holds back.
	 *
	 * @param mixed $value
	 * @param bool  $style   Whether the value ends up in the page's stylesheet.
	 * @param bool  $trusted Whether code is allowed.
	 */
	private static function unsafe( $value, string $key, bool $style, bool $trusted ): ?string {
		if ( is_array( $value ) ) {
			foreach ( $value as $name => $item ) {
				$name = is_string( $name ) ? $name : $key;
				if ( ! $trusted && 'custom_attributes' === $name && '' !== $item && null !== $item ) {
					return __( 'custom attributes need an administrator who may post unfiltered HTML', 'site-switchboard' );
				}
				$reason = self::unsafe( $item, $name, $style, $trusted );
				if ( null !== $reason ) {
					return $reason;
				}
			}
			return null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$is_url = 1 === preg_match( '/(?:^|_)(?:url|href|src|link)$/i', $key );
		$code   = self::is_cut_by_shortcode( $value );
		foreach ( self::printed_forms( $value ) as $form ) {
			$text  = self::without_controls( $form );
			$html  = self::without_controls( strtr( $form, "\t\n\f\r", '    ' ) );
			$tags  = array( self::code_in_tags( $form ), self::code_in_tags( $html ) );
			$found = array(
				$is_url
					? preg_match( '/^(?:javascript|vbscript|data):/i', str_replace( ' ', '', $text ) )
					: preg_match( '/^\s*(?:javascript|vbscript):\S/i', $text ),
				// For a tag that is cut off, whose attributes can't be read.
				preg_match( '/<[^>]*\s(?:[a-z-]+:)?(?:href|src|action|formaction|data|poster)\s*=\s*["\']?\s*(?:javascript|vbscript|data:text)/i', $html ),
			);
			if ( in_array( 1, $found, true ) || in_array( 'address', $tags, true ) ) {
				return __( 'it holds a script address', 'site-switchboard' );
			}
			// A pattern PHP gives up on gives false, and that counts as code.
			$code = $code || array_filter( $tags ) || in_array( false, $found, true ) || 0 !== preg_match( self::SHORTCODE_IN_TAG, $form )
				|| 0 !== preg_match( '#<\s*+/?+\s*+(?:script|style|iframe|noscript|object|embed|form|link|meta|base|svg|math)\b#i', $html );
		}
		if ( $trusted ) {
			return null;
		}
		if ( $code ) {
			return __( 'scripts, embeds and event handlers need an administrator who may post unfiltered HTML', 'site-switchboard' );
		}
		// Elementor prints a style as it is stored, so what decoding uses up counts too.
		foreach ( $style ? array( self::without_controls( self::decoded( self::decoded( $value ) ) ), $value ) : array() as $css ) {
			if ( 0 !== preg_match( '#[{}<>;\\\\]|/\*|@import|expression\s*\(#i', $css ) ) {
				return self::needs_code_rights();
			}
		}
		return null;
	}

	/**
	 * Whether a style can take the rules after it with it: a quote or bracket
	 * in it stays open, or a part of it opens a comment with the one printed
	 * next to it. Elementor joins a size and its unit, the sides of a padding
	 * and the like without a space, and an edit can change one part only.
	 *
	 * @param array<string,mixed> $control
	 * @param mixed               $value
	 */
	private static function runs_on( array $control, $value ): bool {
		if ( ! self::is_style( $control ) ) {
			return false;
		}
		$parts = (array) $value;
		$forms = self::PRINTED;
		// An address is printed in url(), with or without quotes.
		if ( 'url' === ( $control['type'] ?? '' ) || '' !== ElementorMedia::kind( $control ) ) {
			$parts = array( $parts['url'] ?? null );
			$forms = array( 'url("%s")', 'url(%s)' );
		} elseif ( is_array( $value ) && preg_grep( '#^\*|/$#D', array_filter( $parts, 'is_string' ) ) ) {
			return true;
		}
		foreach ( array_filter( $parts, 'is_string' ) as $part ) {
			if ( self::stays_open( $part, $forms ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a quote or bracket in a style is still open where it ends.
	 *
	 * @param array<int,string> $forms How it can be printed.
	 */
	private static function stays_open( string $css, array $forms = self::PRINTED ): bool {
		foreach ( $forms as $form ) {
			if ( 1 !== preg_match( self::CLOSED, str_replace( '%s', $css, $form ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a setting can add others next to it. Elementor hands some to the
	 * browser as JSON in an attribute, and esc_attr() keeps a quote or a
	 * backslash that is encoded already, so the browser reads it as part of
	 * the JSON.
	 *
	 * @param array<string,mixed> $control
	 * @param mixed               $value
	 */
	private static function adds_settings( array $control, $value ): bool {
		$json = empty( $control['frontend_available'] ) ? '' : (string) wp_json_encode( $value );
		$seen = html_entity_decode( esc_attr( $json ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return substr_count( $seen, '"' ) !== substr_count( $json, '"' ) || substr_count( $seen, '\\' ) !== substr_count( $json, '\\' );
	}

	/**
	 * The text as it is stored and as it can end up on the page: Elementor
	 * decodes entities, and a shortcode can print nothing or what it encloses.
	 *
	 * @return array<int,string>
	 */
	private static function printed_forms( string $value ): array {
		$forms = array( $value );
		for ( $level = 0; $level < 3; $level++ ) {
			foreach ( $forms as $form ) {
				if ( $level < 2 ) {
					$forms[] = self::decoded( $form );
				}
				if ( false !== strpos( $form, '[' ) ) {
					$forms[] = preg_replace( self::SHORTCODE, '', $form ) ?? self::UNREADABLE;
					$forms[] = preg_replace( self::SHORTCODE, '', self::without_enclosed( $form ) ) ?? self::UNREADABLE;
				}
			}
			$forms = array_unique( $forms );
		}
		return $forms;
	}

	/**
	 * The text without the shortcodes that enclose something and what is in them.
	 */
	private static function without_enclosed( string $text ): string {
		$kept   = '';
		$from   = 0;
		$at     = 0;
		$single = array();
		while ( 1 === preg_match( self::OPENING, $text, $match, PREG_OFFSET_CAPTURE, $at ) ) {
			$name  = $match[1][0];
			$at    = $match[0][1] + strlen( $match[0][0] );
			$close = isset( $single[ $name ] ) ? false : strpos( $text, "[/$name]", $at );
			if ( false === $close ) {
				$single[ $name ] = true;
				continue;
			}
			$kept .= substr( $text, $from, $match[0][1] - $from );
			$from  = $close + strlen( "[/$name]" );
			$at    = $from;
		}
		return PREG_NO_ERROR === preg_last_error() ? $kept . substr( $text, $from ) : self::UNREADABLE;
	}

	/**
	 * Whether WordPress sees a tag end before the browser does, at a ">" in
	 * quotes, in a text with shortcodes. It then takes the rest of the tag for
	 * text and prints what a shortcode in it returns as it is.
	 */
	private static function is_cut_by_shortcode( string $value ): bool {
		if ( false === strpos( $value, '[' ) ) {
			return false;
		}
		$pieces = wp_html_split( $value );
		if ( PREG_NO_ERROR !== preg_last_error() ) {
			return true;
		}
		foreach ( $pieces as $piece ) {
			// As a "b", because some tags are also open until their closing tag.
			$tag = preg_replace( '#^<(?![!?])(?:.*?<)??(/?)[a-z][^\s/>]*#is', '<$1b', $piece, 1, $count );
			if ( null === $tag || ( $count && '' !== self::code_in_tags( $tag ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function decoded( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private static function without_controls( string $text ): string {
		return str_replace( array_map( 'chr', array_merge( range( 0, 31 ), array( 127 ) ) ), '', $text );
	}

	/**
	 * What the tags in a text hold: "address" for a script address, "code"
	 * for an event handler or a tag that is cut off, since what follows on the
	 * page would end it. Comments and attributes are read as well, because a
	 * script can put them on the page.
	 */
	private static function code_in_tags( string $html ): string {
		if ( false === strpos( $html, '<' ) ) {
			return '';
		}
		$found = '';
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_token() ) {
			$inside = '#text' === $tags->get_token_type() ? array() : array( $tags->get_modifiable_text() );
			foreach ( array_map( 'strval', (array) $tags->get_attribute_names_with_prefix( '' ) ) as $name ) {
				$value    = (string) $tags->get_attribute( $name );
				$inside[] = $value;
				$is_link  = preg_match( '/^(?:[a-z-]+:)?(?:href|src|action|formaction|data|poster)$/D', $name );
				$script   = 0 === $is_link ? 0 : preg_match( '/^\s*(?:javascript|vbscript|data:text)/i', self::without_controls( $value ) );
				if ( 1 === $is_link && 1 === $script ) {
					return 'address';
				}
				if ( false === $is_link || false === $script || 0 !== preg_match( '/^on[a-z]/', $name ) ) {
					$found = 'code';
				}
			}
			foreach ( array_map( array( __CLASS__, 'code_in_tags' ), $inside ) as $deeper ) {
				if ( 'address' === $deeper ) {
					return 'address';
				}
				$found = '' === $deeper ? $found : $deeper;
			}
		}
		return $tags->paused_at_incomplete_token() ? 'code' : $found;
	}

	private static function needs_code_rights(): string {
		return __( 'custom CSS needs an administrator who may post unfiltered HTML', 'site-switchboard' );
	}

	/**
	 * Whether the current user may put code on a page. WordPress has a rule
	 * for all code, and Elementor one more for its HTML widgets.
	 *
	 * @param string $name Element or widget type the code goes in.
	 */
	public static function may_place_code( string $name = '' ): bool {
		return current_user_can( 'unfiltered_html' )
			&& ( ! in_array( $name, self::HTML, true ) || ! is_callable( array( User::class, 'is_current_user_can_use_custom_html' ) ) || User::is_current_user_can_use_custom_html() );
	}

	/**
	 * The code in an element's settings, by setting: scripts, custom
	 * attributes, custom CSS, dynamic tags and the like.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,array<int,string>>
	 */
	public static function code_in( string $name, array $settings, ?array $controls = null ): array {
		$controls = $controls ?? self::controls( $name );
		$found    = array();
		foreach ( $settings as $key => $value ) {
			$found[ (string) $key ] = self::code_parts( $name, (string) $key, self::control_of( $controls, (string) $key ), $value );
		}
		return array_filter( $found );
	}

	/**
	 * @param array<string,mixed> $control
	 * @param mixed               $value
	 * @return array<int,string>
	 */
	private static function code_parts( string $name, string $key, array $control, $value ): array {
		if ( empty( $value ) ) {
			return array();
		}
		if ( isset( $control['fields'] ) && is_array( $value ) ) {
			$fields = self::by_name( (array) $control['fields'] );
			$found  = array();
			foreach ( $value as $item ) {
				foreach ( is_array( $item ) ? $item : array() as $field => $part ) {
					if ( '_id' === $field && ! self::is_plain_name( $part ) ) {
						$found[] = '_id:' . Write::exact( $part );
						continue;
					}
					$found = array_merge( $found, self::code_parts( $name, (string) $field, $fields[ $field ] ?? array_intersect_key( $control, array( 'frontend_available' => true ) ), $part ) );
				}
			}
			return $found;
		}
		if ( self::GLOBALS === $key ) {
			$found = array();
			foreach ( array_filter( (array) $value ) as $entry => $link ) {
				if ( ! self::is_global( $link ) ) {
					$found[] = $key . ' ' . $entry . ':' . Write::exact( $link );
				}
			}
			return $found;
		}
		$is_code = self::DYNAMIC === $key || self::is_code( $name, $key, (string) ( $control['type'] ?? '' ) ) || null !== self::unsafe( $value, $key, self::is_style( $control ), false ) || ElementorMedia::ends_style( $control, $value ) || self::runs_on( $control, $value ) || self::adds_settings( $control, $value );
		return $is_code ? array( $key . ':' . Write::exact( $value ) ) : array();
	}

	public static function code_error( string $what ): \WP_Error {
		/* translators: %s: setting or element name */
		return Support::error( 'code_not_allowed', sprintf( __( '"%s" can place code on the site, which this connection or its user may not do. Ask an administrator to make this change in Elementor. Nothing was changed.', 'site-switchboard' ), $what ), 403 );
	}

	private static function unsafe_error( string $key, string $reason ): \WP_Error {
		/* translators: 1: setting name, 2: reason */
		return Support::error( 'unsafe_value', sprintf( __( 'The value for "%1$s" was refused: %2$s. Nothing was changed.', 'site-switchboard' ), $key, $reason ), 403 );
	}

	public static function unknown_type( string $name ): \WP_Error {
		/* translators: %s: element or widget type */
		return Support::error( 'unknown_widget', sprintf( __( 'This site has no Elementor widget or element called "%s". List them with get-elementor-widget. Nothing was changed.', 'site-switchboard' ), $name ), 404 );
	}

	public static function typed_error( string $name ): \WP_Error {
		/* translators: %s: element type */
		return Support::error( 'typed_element', sprintf( __( '"%s" is one of Elementor\'s newer version 4 elements. It can be read, moved and removed here; edit, add or copy it in the Elementor editor. Nothing was changed.', 'site-switchboard' ), $name ), 409 );
	}

	/**
	 * @param mixed $value
	 */
	private static function contains( $value, string $needle ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::contains( $item, $needle ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && false !== strpos( $value, $needle );
	}

	/**
	 * What changed, in the words of the Elementor panel.
	 *
	 * @param string                            $name     Element or widget type.
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<int,string>                 $keys
	 * @param array<string,mixed>               $was      As stored.
	 * @param array<string,mixed>               $now      As stored.
	 * @param bool                              $whole    Whether a value the short form can't show in full is added as it is stored.
	 * @return array<int,string>
	 */
	public static function changes( string $name, array $controls, array $keys, array $was, array $now, bool $whole = false ): array {
		return self::describe( $name, $controls, $keys, self::display( $controls, $was ), self::display( $controls, $now ), $whole, array( $was, $now ) );
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<int,string>                 $keys
	 * @param array<string,mixed>               $was
	 * @param array<string,mixed>               $now
	 * @param array{0:array<mixed>,1:array<mixed>} $stored Both sides as stored, because words around a value can hide the code in it.
	 * @return array<int,string>
	 */
	private static function describe( string $name, array $controls, array $keys, array $was, array $now, bool $whole, array $stored ): array {
		$lines = array();
		foreach ( $keys as $key ) {
			$old = $was[ $key ] ?? null;
			$new = $now[ $key ] ?? null;
			if ( in_array( $key, array( self::GLOBALS, self::DYNAMIC ), true ) ) {
				$old   = (array) $old;
				$new   = (array) $new;
				$sides = array();
				foreach ( $stored as $side ) {
					$sides[] = Support::arr( self::spell_out_dynamic( array( $key => $side[ $key ] ?? null ) )[ $key ] );
				}
				foreach ( self::changed_keys( $sides[0], $sides[1] ) as $entry ) {
					$label = self::label( $controls, $entry );
					/* translators: %s: setting name */
					$label   = self::GLOBALS === $key ? sprintf( __( '%s (site style)', 'site-switchboard' ), $label ) : sprintf( __( '%s (dynamic)', 'site-switchboard' ), $label );
					$code    = self::DYNAMIC === $key;
					foreach ( $stored as $side ) {
						$code = $code || self::code_parts( $name, $key, array(), array( $entry => Support::arr( $side[ $key ] ?? null )[ $entry ] ?? null ) );
					}
					$lines[] = self::line( $label, $old[ $entry ] ?? null, $new[ $entry ] ?? null, $code, $whole );
				}
				continue;
			}
			$control = self::control_of( $controls, $key );
			$label   = self::label( $controls, $key );
			if ( isset( $control['fields'] ) ) {
				$lines = array_merge( $lines, self::describe_items( $name, $label, self::by_name( (array) $control['fields'] ), Support::arr( $old ), Support::arr( $new ), $whole, array( Support::arr( $stored[0][ $key ] ?? null ), Support::arr( $stored[1][ $key ] ?? null ) ) ) );
				continue;
			}
			$code    = self::code_parts( $name, $key, $control, $stored[0][ $key ] ?? null ) || self::code_parts( $name, $key, $control, $stored[1][ $key ] ?? null );
			$media   = '' !== ElementorMedia::kind( $control );
			$lines[] = self::line( $label, $old, $new, $code, $whole, $media );
		}
		return $lines;
	}

	/**
	 * @param array<string,array<string,mixed>> $fields
	 * @param array<mixed>                      $was
	 * @param array<mixed>                      $now
	 * @param array{0:array<mixed>,1:array<mixed>} $stored
	 * @return array<int,string>
	 */
	private static function describe_items( string $name, string $label, array $fields, array $was, array $now, bool $whole, array $stored ): array {
		$was = self::by_id( $was );
		$now = self::by_id( $now );
		foreach ( array( $was, $now ) as $side => $items ) {
			$stored[ $side ] = count( $items ) === count( $stored[ $side ] ) ? array_combine( array_keys( $items ), $stored[ $side ] ) : $items;
		}
		$lines = array();
		foreach ( array_keys( $was + $now ) as $id ) {
			$old = Support::arr( $was[ $id ] ?? null );
			$new = Support::arr( $now[ $id ] ?? null );
			/* translators: 1: setting that holds a list, 2: position in the list, starting at 1 */
			$item = sprintf( __( '%1$s, item %2$d', 'site-switchboard' ), $label, (int) array_search( $id, array_keys( isset( $now[ $id ] ) ? $now : $was ), true ) + 1 );
			if ( ! isset( $now[ $id ] ) ) {
				$text = ElementorTree::excerpt( $old );
				/* translators: 1: list item, 2: the text in it */
				$lines[] = '' === $text ? sprintf( __( '%s: removed', 'site-switchboard' ), $item ) : sprintf( __( '%1$s: removed ("%2$s")', 'site-switchboard' ), $item, $text );
				continue;
			}
			if ( ! isset( $was[ $id ] ) ) {
				/* translators: %s: list item */
				$lines[] = sprintf( __( '%s: added', 'site-switchboard' ), $item );
			}
			$ids = array_map( static fn( $items ) => Support::arr( $items[ $id ] ?? null )['_id'] ?? null, $stored );
			if ( $ids[0] !== $ids[1] && ! self::is_plain_name( $ids[1] ) ) {
				$lines[] = $item . '. ' . self::line( __( 'Its name in the stylesheet', 'site-switchboard' ), $old['_id'] ?? null, $new['_id'] ?? null, true, $whole );
			}
			$sides = array( Support::arr( $stored[0][ $id ] ?? null ), Support::arr( $stored[1][ $id ] ?? null ) );
			foreach ( self::describe( $name, $fields, array_values( array_diff( self::changed_keys( $sides[0], $sides[1] ), array( '_id' ) ) ), $old, $new, $whole, $sides ) as $line ) {
				$lines[] = $item . '. ' . $line;
			}
		}
		if ( array_keys( array_intersect_key( $was, $now ) ) !== array_keys( array_intersect_key( $now, $was ) ) ) {
			/* translators: %s: setting that holds a list */
			$lines[] = sprintf( __( '%s: the order of the items changes', 'site-switchboard' ), $label );
		}
		return $lines;
	}

	/**
	 * @param mixed $was
	 * @param mixed $now
	 * @param bool  $code  Whether either value holds code.
	 * @param bool  $media Whether the values are files from the media library.
	 */
	private static function line( string $label, $was, $now, bool $code, bool $whole, bool $media = false ): string {
		$old = self::shorten( $was, $media );
		$new = self::shorten( $now, $media );
		if ( self::raw( $was ) === self::raw( $now ) ) {
			/* translators: %s: setting name */
			return sprintf( __( '%s: changes in a part that is hidden here', 'site-switchboard' ), $label );
		}
		if ( $whole && ( $code || ! self::says_all( $was, $old, $media ) || ! self::says_all( $now, $new, $media ) ) ) {
			return self::whole_line( $label, self::raw( $was ), self::raw( $now ), $code );
		}
		if ( $code ) {
			/* translators: %s: setting name */
			$label = sprintf( __( '%s (contains code)', 'site-switchboard' ), $label );
		}
		$ids  = array();
		$same = self::raw( self::gist( $was ) ) === self::raw( self::gist( $now ) );
		foreach ( $media && $same ? array( $was, $now ) : array() as $side ) {
			$ids[] = empty( $side['id'] ) ? __( 'none', 'site-switchboard' ) : '#' . self::raw( $side['id'] );
		}
		if ( $ids && $ids[0] !== $ids[1] ) {
			/* translators: 1: setting name, 2: address of a file, 3: old media library id, 4: new media library id */
			return sprintf( __( '%1$s: "%2$s" stays the address, but the media library item changes from %3$s to %4$s', 'site-switchboard' ), $label, $new, $ids[0], $ids[1] );
		}
		if ( $old === $new ) {
			/* translators: %s: setting name */
			return sprintf( __( '%s: formatting or details', 'site-switchboard' ), $label );
		}
		if ( '' === $old ) {
			/* translators: 1: setting name, 2: new value */
			return sprintf( __( '%1$s: set to "%2$s"', 'site-switchboard' ), $label, $new );
		}
		if ( '' === $new ) {
			/* translators: 1: setting name, 2: previous value */
			return sprintf( __( '%1$s: "%2$s" cleared', 'site-switchboard' ), $label, $old );
		}
		/* translators: 1: setting name, 2: previous value, 3: new value */
		return sprintf( __( '%1$s: "%2$s" to "%3$s"', 'site-switchboard' ), $label, $old, $new );
	}

	private static function whole_line( string $label, string $was, string $now, bool $code ): string {
		if ( $code ) {
			/* translators: %s: setting name */
			$label = sprintf( __( '%s (contains code)', 'site-switchboard' ), $label );
		} elseif ( 1 === preg_match( '#<[a-z!/?]#i', $was . $now ) ) {
			/* translators: %s: setting name */
			$label = sprintf( __( '%s (contains HTML code)', 'site-switchboard' ), $label );
		}
		if ( '' === $was ) {
			/* translators: %s: setting name; the new value follows on its own line */
			return sprintf( __( '%s, set to:', 'site-switchboard' ), $label ) . "\n" . $now;
		}
		if ( '' === $now ) {
			/* translators: %s: setting name; the previous value follows on its own line */
			return sprintf( __( '%s, cleared. It was:', 'site-switchboard' ), $label ) . "\n" . $was;
		}
		/* translators: %s: setting name; the previous value follows on its own line */
		return sprintf( __( '%s, before:', 'site-switchboard' ), $label ) . "\n" . $was . "\n" . __( 'After:', 'site-switchboard' ) . "\n" . $now;
	}

	/**
	 * A value as it is stored, on one line when it is a list or an object.
	 *
	 * @param mixed $value
	 */
	private static function raw( $value, bool $mask = true ): string {
		if ( is_array( $value ) ) {
			$value = array() === $value ? '' : (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		$text = is_scalar( $value ) ? (string) $value : '';
		return $mask ? Redact::mask( $text ) : $text;
	}

	/**
	 * Whether the short form of a value leaves nothing out.
	 *
	 * @param mixed $value
	 */
	private static function says_all( $value, string $short, bool $media ): bool {
		$left = array();
		if ( is_array( $value ) && isset( $value['size'] ) ) {
			$left = array_diff_key( $value, array_flip( array( 'size', 'unit' ) ) );
		} elseif ( is_array( $value ) && isset( $value['url'] ) ) {
			$left = array_diff_key( $value, array_flip( $media ? array( 'url', 'id' ) : array( 'url' ) ) );
		} elseif ( is_array( $value ) && isset( $value['tag'] ) ) {
			$left = array_diff_key( $value, array( 'tag' => true ) );
		}
		return ! array_filter( $left ) && self::raw( self::gist( $value ) ) === $short;
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 * @return array<string,mixed>
	 */
	private static function control_of( array $controls, string $key ): array {
		return $controls[ $key ] ?? $controls[ (string) preg_replace( self::DEVICES, '', $key ) ] ?? array();
	}

	/**
	 * What differs between two sets of settings, in words and in full.
	 *
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<string,mixed>               $was
	 * @param array<string,mixed>               $now
	 * @param bool                              $masked Set when a line hides part of a value.
	 * @return array<int,string>
	 */
	public static function compare( string $name, array $controls, array $was, array $now, bool &$masked ): array {
		$keys   = self::changed_keys( $was, $now );
		$masked = $masked || self::hides( $controls, $was, $keys ) || self::hides( $controls, $now, $keys );
		return self::changes( $name, $controls, $keys, $was, $now, true );
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 */
	public static function label( array $controls, string $key ): string {
		$control = self::control_of( $controls, $key );
		$label   = is_string( $control['label'] ?? null ) ? trim( wp_strip_all_tags( $control['label'] ) ) : '';
		$label   = '' !== $label ? $label : ucfirst( trim( str_replace( '_', ' ', $key ) ) );
		return 1 === preg_match( self::DEVICES, $key, $device ) ? $label . ' (' . str_replace( '_', ' ', trim( $device[0], '_' ) ) . ')' : $label;
	}

	/**
	 * The part of a value that tells it apart: a size with its unit, an address, a tag.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function gist( $value ) {
		if ( is_array( $value ) ) {
			if ( isset( $value['size'] ) && is_scalar( $value['size'] ) ) {
				return '' === $value['size'] ? '' : $value['size'] . ( is_scalar( $value['unit'] ?? '' ) ? (string) ( $value['unit'] ?? '' ) : '' );
			}
			foreach ( array( 'url', 'tag' ) as $key ) {
				if ( isset( $value[ $key ] ) && is_string( $value[ $key ] ) ) {
					return $value[ $key ];
				}
			}
		}
		return $value;
	}

	/**
	 * @param mixed $value
	 */
	private static function shorten( $value, bool $media ): string {
		return self::text( self::raw( self::gist( $value ) ), $media ? 300 : 100 );
	}

	public static function text( string $value, int $length ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', Support::text( Redact::mask( $value ) ) ) );
		return mb_strlen( $text ) > $length ? mb_substr( $text, 0, $length ) . '…' : $text;
	}

	/**
	 * Shortens long strings and lists where that happened.
	 *
	 * @param mixed             $value
	 * @param array<int,string> $cut
	 * @return mixed
	 */
	public static function trim_long( $value, int $length, array &$cut, string $path = '' ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::trim_long( $item, $length, $cut, '' === $path ? (string) $key : $path . '.' . $key );
			}
			return $value;
		}
		if ( is_string( $value ) && mb_strlen( $value ) > $length ) {
			$cut[] = $path;
			return mb_substr( $value, 0, $length ) . '… ' . self::CUT;
		}
		return $value;
	}

	/**
	 * The stored settings with only the changed ones taken from a save.
	 *
	 * @param array<string,mixed> $saved
	 * @param array<string,mixed> $original
	 * @param array<int,string>   $changed
	 * @return array<string,mixed>
	 */
	public static function keep( array $saved, array $original, array $changed ): array {
		foreach ( $changed as $key ) {
			if ( array_key_exists( $key, $saved ) ) {
				$original[ $key ] = $saved[ $key ];
			} else {
				unset( $original[ $key ] );
			}
		}
		return $original;
	}
}
