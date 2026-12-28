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

defined( 'ABSPATH' ) || exit;

/**
 * The settings of one Elementor element: what may be read, what may be
 * written, and what a change does in words.
 */
final class ElementorSettings {

	/** Ends a string that was shortened for reading, so it can't be saved back over the full one. */
	public const CUT = '[cut: ask for this setting by name]';

	private const DYNAMIC    = '__dynamic__';
	private const GLOBALS    = '__globals__';
	private const DEVICES    = '/_(?:widescreen|laptop|tablet_extra|tablet|mobile_extra|mobile)$/';
	private const NO_VALUE   = array( 'section', 'tab', 'tabs', 'raw_html', 'heading', 'divider', 'button', 'alert', 'notice', 'deprecated_notice' );
	private const ONE_VALUE  = array( 'text', 'textarea', 'wysiwyg', 'code', 'number', 'color', 'select', 'choose', 'switcher', 'font', 'date_time' );
	private const TYPOGRAPHY = '/^(.*)_(?:font_family|font_size|font_weight|text_transform|font_style|text_decoration|line_height|letter_spacing|word_spacing)(?:_[a-z_]+)?$/';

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
		if ( null === $type || self::is_typed( $type ) ) {
			return array();
		}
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
		return (array) $stack['controls'] + (array) ( $stack['style_controls'] ?? array() );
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
	 * @return array{settings:array<string,mixed>,keys:array<int,string>,lines:array<int,string>}|\WP_Error
	 */
	public static function change( string $name, array $settings, array $patch ) {
		$type = self::type( $name );
		if ( null === $type ) {
			return self::unknown_type( $name );
		}
		if ( self::is_typed( $type ) ) {
			return self::typed_error( $name );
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
			$merged = self::merge( $settings[ $key ] ?? null, $value, $control, $key );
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

		$keys = array();
		foreach ( array_unique( array_merge( array_keys( $settings ), array_keys( $new ) ) ) as $key ) {
			if ( ( $settings[ $key ] ?? null ) !== ( $new[ $key ] ?? null ) ) {
				$keys[] = (string) $key;
			}
		}
		$was = self::mask( $settings );
		$old = self::spell_out_dynamic( $settings );
		$now = self::spell_out_dynamic( $new );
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
			'lines'    => self::describe( $controls, $keys, $was, self::mask( $new ) ),
		);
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
	private static function by_id( array $items ): array {
		$ids = array_column( $items, '_id' );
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
			if ( null === self::control( $controls, $key ) || ! is_string( $value ) || 1 !== preg_match( '#^globals/(?:colors|typography)\?id=[A-Za-z0-9_-]+$#', $value ) ) {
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
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				return self::code_error( $key );
			}
			$tag  = is_array( $value ) ? (string) ( $value['tag'] ?? '' ) : '';
			$args = is_array( $value ) ? Support::arr( $value['settings'] ?? array() ) : array();
			if ( null === self::control( $controls, $key ) || ! Plugin::$instance->dynamic_tags->get_tag_info( $tag ) ) {
				/* translators: 1: setting name, 2: dynamic tag name */
				return Support::error( 'bad_dynamic', sprintf( __( '"%1$s" cannot be filled by the dynamic tag "%2$s": the setting or the tag does not exist here. Nothing was changed.', 'site-switchboard' ), $key, $tag ) );
			}
			$reason = self::unsafe( $args, $key, false );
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
			return Support::error( 'bad_value', sprintf( __( 'That value does not fit "%1$s" (%2$s). Its default looks like this: %3$s. Nothing was changed.', 'site-switchboard' ), $key, $kind, (string) wp_json_encode( $control['default'] ?? '' ) ) );
		}
		$options = $control['options'] ?? null;
		if ( in_array( $kind, array( 'select', 'choose' ), true ) && is_array( $options ) && $options && empty( $control['groups'] ) && '' !== $value && ! isset( $options[ is_scalar( $value ) ? (string) $value : '' ] ) ) {
			/* translators: 1: setting name, 2: accepted values */
			return Support::error( 'bad_value', sprintf( __( '"%1$s" accepts: %2$s. Nothing was changed.', 'site-switchboard' ), $key, implode( ', ', array_filter( array_map( 'strval', array_keys( $options ) ), 'strlen' ) ) ) );
		}
		$empty = '' === $value || array() === $value;
		if ( ! $empty && self::is_code( $name, $key, $kind ) && ! current_user_can( 'unfiltered_html' ) ) {
			return self::code_error( $key );
		}
		$reason = self::unsafe( $value, $key, ! empty( $control['selectors'] ) );
		return null === $reason ? null : self::unsafe_error( $key, $reason );
	}

	/**
	 * @param array<mixed> $fields
	 * @param mixed        $value
	 */
	private static function check_items( string $name, string $key, array $fields, $value ): ?\WP_Error {
		$controls = array();
		foreach ( $fields as $id => $field ) {
			$controls[ (string) ( $field['name'] ?? $id ) ] = (array) $field;
		}
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			if ( null === $item ) {
				continue;
			}
			if ( ! is_array( $item ) ) {
				/* translators: %s: setting name */
				return Support::error( 'bad_value', sprintf( __( '"%s" takes a list of objects, or an object of item _id to the fields to change. Nothing was changed.', 'site-switchboard' ), $key ) );
			}
			foreach ( $item as $field => $field_value ) {
				if ( '_id' === $field && is_scalar( $field_value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,40}$/', (string) $field_value ) ) {
					continue;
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
	 * Settings that put code or raw attributes on the page.
	 */
	private static function is_code( string $name, string $key, string $kind ): bool {
		return 'code' === $kind || in_array( $name, array( 'html', 'wp-widget-custom_html' ), true ) || in_array( $key, array( 'custom_css', '_attributes' ), true ) || 'custom_attributes' === $key;
	}

	/**
	 * Why a value can't be stored, or null. Script addresses are never
	 * accepted; markup and styles that can run or restyle the page need
	 * unfiltered_html, which a connection's role limit holds back.
	 *
	 * @param mixed $value
	 * @param bool  $style Whether the value ends up in the page's stylesheet.
	 */
	private static function unsafe( $value, string $key, bool $style ): ?string {
		$trusted = current_user_can( 'unfiltered_html' );
		if ( is_array( $value ) ) {
			foreach ( $value as $name => $item ) {
				$name = is_string( $name ) ? $name : $key;
				if ( ! $trusted && 'custom_attributes' === $name && '' !== $item && null !== $item ) {
					return __( 'custom attributes need an administrator who may post unfiltered HTML', 'site-switchboard' );
				}
				$reason = self::unsafe( $item, $name, $style );
				if ( null !== $reason ) {
					return $reason;
				}
			}
			return null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$text   = (string) preg_replace( '/[\x00-\x1f\x7f]+/', '', html_entity_decode( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$is_url = 1 === preg_match( '/(?:^|_)(?:url|href|src|link)$/i', $key );
		$script = $is_url
			? 1 === preg_match( '/^(?:javascript|vbscript|data):/i', (string) preg_replace( '/\s+/', '', $text ) )
			: 1 === preg_match( '/^\s*(?:javascript|vbscript):\S/i', $text );
		if ( $script || 1 === preg_match( '/<[^>]*\s(?:[a-z-]+:)?(?:href|src|action|formaction|data|poster)\s*=\s*["\']?\s*(?:javascript|vbscript|data:text)/i', $text ) ) {
			return __( 'it holds a script address', 'site-switchboard' );
		}
		if ( $trusted ) {
			return null;
		}
		if ( 1 === preg_match( '#<\s*/?\s*(?:script|style|iframe|object|embed|form|link|meta|base|svg|math)\b#i', $text ) || 1 === preg_match( '#<[^>]*[\s/"\']on[a-z]+\s*=#i', $text ) ) {
			return __( 'scripts, embeds and event handlers need an administrator who may post unfiltered HTML', 'site-switchboard' );
		}
		if ( $style && 1 === preg_match( '#[{}<>;\\\\]|/\*|@import|expression\s*\(#i', $text ) ) {
			return __( 'custom CSS needs an administrator who may post unfiltered HTML', 'site-switchboard' );
		}
		return null;
	}

	/**
	 * Whether copying these settings would place code the current user may not add.
	 *
	 * @param array<string,mixed> $settings
	 */
	public static function holds_code( string $name, array $settings ): bool {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return false;
		}
		if ( ! empty( $settings[ self::DYNAMIC ] ) || null !== self::unsafe( $settings, '', false ) ) {
			return true;
		}
		$controls = self::controls( $name );
		foreach ( $settings as $key => $value ) {
			if ( empty( $value ) ) {
				continue;
			}
			$control = $controls[ $key ] ?? array();
			if ( self::is_code( $name, (string) $key, (string) ( $control['type'] ?? '' ) ) || null !== self::unsafe( $value, (string) $key, ! empty( $control['selectors'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function may_add( string $name ): ?\WP_Error {
		$custom = array( 'html', 'wp-widget-custom_html' );
		if ( in_array( $name, $custom, true ) && ( ! current_user_can( 'unfiltered_html' ) || ( is_callable( array( User::class, 'is_current_user_can_use_custom_html' ) ) && ! User::is_current_user_can_use_custom_html() ) ) ) {
			return self::code_error( $name );
		}
		return null;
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
	 * @param array<string,array<string,mixed>> $controls
	 * @param array<int,string>                 $keys
	 * @param array<string,mixed>               $was Masked.
	 * @param array<string,mixed>               $now Masked.
	 * @return array<int,string>
	 */
	public static function describe( array $controls, array $keys, array $was, array $now ): array {
		$lines = array();
		foreach ( $keys as $key ) {
			if ( in_array( $key, array( self::GLOBALS, self::DYNAMIC ), true ) ) {
				$old = (array) ( $was[ $key ] ?? array() );
				$new = (array) ( $now[ $key ] ?? array() );
				foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $name ) {
					if ( ( $old[ $name ] ?? null ) !== ( $new[ $name ] ?? null ) ) {
						$label = self::label( $controls, (string) $name );
						/* translators: %s: setting name */
						$label   = self::GLOBALS === $key ? sprintf( __( '%s (site style)', 'site-switchboard' ), $label ) : sprintf( __( '%s (dynamic)', 'site-switchboard' ), $label );
						$lines[] = self::line( $label, $old[ $name ] ?? null, $new[ $name ] ?? null );
					}
				}
				continue;
			}
			$lines[] = self::line( self::label( $controls, $key ), $was[ $key ] ?? null, $now[ $key ] ?? null );
		}
		return $lines;
	}

	/**
	 * @param mixed $was
	 * @param mixed $now
	 */
	private static function line( string $label, $was, $now ): string {
		$was = self::shorten( $was );
		$now = self::shorten( $now );
		if ( $was === $now ) {
			/* translators: %s: setting name */
			return sprintf( __( '%s: formatting or details', 'site-switchboard' ), $label );
		}
		if ( '' === $was ) {
			/* translators: 1: setting name, 2: new value */
			return sprintf( __( '%1$s: set to "%2$s"', 'site-switchboard' ), $label, $now );
		}
		if ( '' === $now ) {
			/* translators: 1: setting name, 2: previous value */
			return sprintf( __( '%1$s: "%2$s" cleared', 'site-switchboard' ), $label, $was );
		}
		/* translators: 1: setting name, 2: previous value, 3: new value */
		return sprintf( __( '%1$s: "%2$s" to "%3$s"', 'site-switchboard' ), $label, $was, $now );
	}

	/**
	 * @param array<string,array<string,mixed>> $controls
	 */
	public static function label( array $controls, string $key ): string {
		$control = $controls[ $key ] ?? $controls[ (string) preg_replace( self::DEVICES, '', $key ) ] ?? array();
		$label   = is_string( $control['label'] ?? null ) ? trim( wp_strip_all_tags( $control['label'] ) ) : '';
		$label   = '' !== $label ? $label : ucfirst( trim( str_replace( '_', ' ', $key ) ) );
		return 1 === preg_match( self::DEVICES, $key, $device ) ? $label . ' (' . str_replace( '_', ' ', trim( $device[0], '_' ) ) . ')' : $label;
	}

	/**
	 * @param mixed $value
	 */
	private static function shorten( $value ): string {
		if ( is_array( $value ) ) {
			if ( isset( $value['size'] ) && is_scalar( $value['size'] ) ) {
				$value = '' === $value['size'] ? '' : $value['size'] . ( is_scalar( $value['unit'] ?? '' ) ? (string) ( $value['unit'] ?? '' ) : '' );
			} elseif ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
				$value = $value['url'];
			} elseif ( isset( $value['tag'] ) && is_string( $value['tag'] ) ) {
				$value = $value['tag'];
			} elseif ( isset( $value[0] ) && is_array( $value[0] ) ) {
				/* translators: %d: number of items */
				$value = sprintf( _n( '%d item', '%d items', count( $value ), 'site-switchboard' ), count( $value ) );
			} else {
				$value = array() === $value ? '' : (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			}
		}
		return self::text( is_scalar( $value ) ? (string) $value : '', 100 );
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
