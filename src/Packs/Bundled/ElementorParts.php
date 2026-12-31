<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use Elementor\Utils;
use RebelCode\SiteSwitchboard\Abilities\Support;

defined( 'ABSPATH' ) || exit;

/**
 * What Elementor stores next to settings: the styles, interactions and
 * editor details of an element, and the fields of a page or template. Newer
 * elements keep their CSS there, with custom CSS in base64.
 */
final class ElementorParts {

	/** Compared as the element itself, or on its own. */
	private const OWN = array( 'id', 'elType', 'widgetType', 'settings', 'elements' );
	/** An element's id, when it holds more than a name. */
	private const ID = 'element_id';

	/**
	 * The parts of an element that are neither settings nor children. Empty
	 * ones are left out, because Elementor adds and drops them on a save. Its
	 * id is one when it would break out of the selectors it is printed in.
	 *
	 * @param array<string,mixed> $element
	 * @return array<string,mixed>
	 */
	public static function of( array $element ): array {
		$id = $element['id'] ?? null;
		return array_filter(
			array_diff_key( $element, array_flip( self::OWN ) ) + ( ElementorSettings::is_plain_name( $id ) ? array() : array( self::ID => $id ) ),
			static function ( $value ): bool {
				return ! in_array( $value, array( null, false, '', array() ), true );
			}
		);
	}

	/**
	 * What differs between the parts of an element, in words.
	 *
	 * @param array<string,mixed> $was
	 * @param array<string,mixed> $now
	 * @return array<int,string>
	 */
	public static function compare( array $was, array $now, bool &$masked ): array {
		$controls = array(
			'version'      => array( 'label' => __( 'Element version', 'site-switchboard' ) ),
			'isInner'      => array( 'label' => __( 'Inner element', 'site-switchboard' ) ),
			'isLocked'     => array( 'label' => __( 'Locked in the editor', 'site-switchboard' ) ),
			'editor_title' => array( 'label' => __( 'Name in the editor', 'site-switchboard' ) ),
			self::ID       => array( 'label' => __( 'Its name in the stylesheet', 'site-switchboard' ) ),
		);
		$styles   = array( self::styles( $was['styles'] ?? null, $controls ), self::styles( $now['styles'] ?? null, $controls ) );
		$sides    = array();
		foreach ( array( $was, $now ) as $side ) {
			$editor = Support::arr( $side['editor_settings'] ?? null );
			if ( isset( $editor['title'] ) ) {
				$side['editor_title'] = $editor['title'];
				unset( $editor['title'] );
			}
			$side['editor_settings'] = $editor;
			unset( $side['styles'] );
			$sides[] = array_map( array( __CLASS__, 'readable' ), self::of( $side ) );
		}
		$lines = array_merge( self::lines( $controls, $sides[0], $sides[1], $masked ), self::lines( $controls, $styles[0], $styles[1], $masked ) );
		if ( ! $lines && $was != $now ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- the order of the parts does not matter.
			$lines[] = __( 'Details of its styles or its place in the editor', 'site-switchboard' );
		}
		return $lines;
	}

	/**
	 * @param array<string,array<string,mixed>> $controls Labels by key.
	 * @param array<string,mixed>               $was      Readable values.
	 * @param array<string,mixed>               $now
	 * @return array<int,string>
	 */
	public static function lines( array $controls, array $was, array $now, bool &$masked ): array {
		foreach ( array( $was, $now ) as $side ) {
			foreach ( $side as $key => $value ) {
				if ( self::code_in( $value, (string) $key ) ) {
					$controls[ $key ]['type'] = 'code';
				}
			}
		}
		return ElementorSettings::compare( '', $controls, $was, $now, $masked );
	}

	/**
	 * Every style property and piece of custom CSS on its own, named after
	 * where it applies.
	 *
	 * @param mixed                             $styles
	 * @param array<string,array<string,mixed>> $controls Gets a label for each.
	 * @return array<string,mixed>
	 */
	private static function styles( $styles, array &$controls ): array {
		$flat = array();
		foreach ( Support::arr( $styles ) as $id => $style ) {
			$style = Support::arr( $style );
			foreach ( array_diff( self::printed( 'styles' ), array( 'state' ) ) as $name ) {
				if ( ! ElementorSettings::is_plain_name( $style[ $name ] ?? null ) ) {
					$key              = $id . ' ' . $name;
					$flat[ $key ]     = $style[ $name ];
					$controls[ $key ] = array(
						'label' => __( 'Its name in the stylesheet', 'site-switchboard' ),
						'type'  => 'code',
					);
				}
			}
			foreach ( Support::arr( $style['variants'] ?? null ) as $variant ) {
				$variant = Support::arr( $variant );
				$meta    = Support::arr( $variant['meta'] ?? null );
				$where   = array_filter( array( 'desktop' === ( $meta['breakpoint'] ?? '' ) ? '' : (string) ( $meta['breakpoint'] ?? '' ), (string) ( $meta['state'] ?? '' ) ), 'strlen' );
				$values  = Support::arr( $variant['props'] ?? null );
				if ( ! empty( $variant['custom_css'] ) ) {
					$values['custom_css'] = self::css( $variant['custom_css'] ) ?? $variant['custom_css'];
				}
				foreach ( $values as $name => $value ) {
					$key = implode( ' ', array_merge( array( (string) $id ), $where, array( (string) $name ) ) );
					while ( isset( $flat[ $key ] ) ) {
						$key .= ' ';
					}
					$label            = 'custom_css' === $name ? __( 'Custom CSS', 'site-switchboard' ) : ucfirst( str_replace( array( '-', '_' ), ' ', (string) $name ) );
					$flat[ $key ]     = self::readable( $value );
					$controls[ $key ] = array(
						'label' => $where ? $label . ' (' . implode( ', ', $where ) . ')' : $label,
						'type'  => self::code_in( $value, (string) $name, true ) || ! ElementorSettings::is_plain_name( $meta['state'] ?? null ) ? 'code' : '',
					);
				}
			}
		}
		return $flat;
	}

	/**
	 * A stored value without Elementor's type names, with custom CSS as text.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function readable( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? __( 'yes', 'site-switchboard' ) : '';
		}
		$value = self::unpack( $value );
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( isset( $value['$$type'] ) && array_key_exists( 'value', $value ) ) {
			return self::readable( $value['value'] );
		}
		foreach ( $value as $key => $item ) {
			$css           = 'custom_css' === $key ? self::css( $item ) : null;
			$value[ $key ] = null === $css ? self::readable( $item ) : $css;
		}
		return $value;
	}

	/**
	 * The names Elementor prints in a selector from a field that ends up in
	 * the stylesheet. Null for a field that doesn't.
	 *
	 * @return array<int,string>|null
	 */
	private static function printed( string $field ): ?array {
		$field = str_replace( '_elementor_', '', $field );
		if ( 'global_variables' === $field ) {
			return array();
		}
		if ( 1 === preg_match( '/^(?:global_class|default_style)/', $field ) ) {
			return array( 'id', 'cssName', 'state', 'label' );
		}
		return array(
			'styles' => array( 'id', 'cssName', 'state' ),
			self::ID => array( self::ID ),
			'props'  => array(),
		)[ $field ] ?? null;
	}

	/**
	 * Each piece of code in the fields of a page. Elementor loses a layer of
	 * backslashes when it copies a field, so what one turns into counts too.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<int,string>
	 */
	public static function code_in_fields( array $fields ): array {
		$found = array();
		foreach ( $fields as $key => $value ) {
			$code    = self::code_in( $value, (string) $key );
			$found[] = $code;
			$found[] = is_string( $value ) ? array_diff( self::code_in( wp_unslash( $value ), (string) $key ), $code ) : array();
		}
		return array_merge( array(), ...$found );
	}

	/**
	 * Each piece of code in a stored value: custom CSS, scripts, and a value
	 * or name that breaks out of its place in the stylesheet.
	 *
	 * @param mixed             $value
	 * @param bool              $style Whether the value ends up in the stylesheet.
	 * @param array<int,string> $names The keys whose values are printed in a selector.
	 * @return array<int,string>
	 */
	public static function code_in( $value, string $key = '', bool $style = false, array $names = array() ): array {
		$css = 'custom_css' === $key ? self::css( $value ) ?? $value : null;
		if ( is_string( $css ) ) {
			return '' === trim( $css ) ? array() : array( 'custom_css:' . $css );
		}
		// In a stylesheet, JSON is printed as it is.
		$value   = $style ? $value : self::unpack( $value );
		$printed = self::printed( $key );
		if ( ! $style && ! is_array( $value ) && self::ID !== $key ) {
			$printed = null; // Elementor prints nothing from a field it can't read.
		}
		$style = $style || null !== $printed;
		$names = $printed ?? $names;
		if ( ! is_array( $value ) ) {
			return self::is_unsafe( $value, $key, $style ) || ( in_array( $key, $names, true ) && ! ElementorSettings::is_plain_name( $value ) ) ? array( $key . ':' . $value ) : array();
		}
		$is_map = 0 === strpos( str_replace( '_elementor_', '', $key ), 'global_classes_labels' );
		$found  = array();
		foreach ( $value as $name => $item ) {
			if ( is_string( $name ) && self::is_unsafe( $name, '', $style ) ) {
				$found[] = array( 'name:' . $name );
			}
			$inner   = is_string( $name ) && 'value' !== $name ? $name : $key;
			$found[] = self::code_in( $item, $is_map ? 'label' : $inner, $style, $names );
		}
		return $found ? array_merge( ...$found ) : array();
	}

	/**
	 * Elementor cleans a variable before it prints it, and dropping a part can
	 * join what was around it, so both forms are checked.
	 *
	 * @param mixed $value
	 */
	private static function is_unsafe( $value, string $key, bool $style ): bool {
		return ElementorSettings::is_unsafe( $value, $key, $style )
			|| ( $style && is_string( $value ) && ElementorSettings::is_unsafe( sanitize_text_field( $value ), $key, true ) );
	}

	/**
	 * @param mixed $value
	 * @return string|null Null when this is not how Elementor stores custom CSS.
	 */
	private static function css( $value ): ?string {
		if ( ! is_array( $value ) || ! is_string( $value['raw'] ?? null ) ) {
			return null;
		}
		$css = (string) Utils::decode_string( $value['raw'] );
		return '' === $css ? $value['raw'] : $css;
	}

	/**
	 * Some fields hold their values as JSON.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function unpack( $value ) {
		$decoded = is_string( $value ) && 0 !== preg_match( '/^\s*[\[{]/', $value ) ? json_decode( $value, true ) : null;
		return is_array( $decoded ) ? $decoded : $value;
	}
}
