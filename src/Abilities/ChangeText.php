<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * The complete text on both sides of a change, for the code field of an
 * approval preview. Each part is
 *
 *     === name
 *     --- before
 *       the old text
 *     +++ after
 *       the new text
 *
 * Every line of text is indented by two spaces and no other line is, so text
 * can't pass itself off as a marker. A side that doesn't exist has " (none)"
 * after its marker. A text that is shown though the call leaves it as it is has
 * the one marker "=== kept" instead of the two sides. Parts are separated by
 * nothing but the line break.
 */
final class ChangeText {

	public static function section( string $name, ?string $before, ?string $after ): string {
		return '=== ' . str_replace( array( "\r", "\n" ), ' ', $name ) . "\n"
			. self::side( '--- before', $before )
			. self::side( '+++ after', $after );
	}

	public static function kept( string $name, string $text ): string {
		return '=== ' . str_replace( array( "\r", "\n" ), ' ', $name ) . "\n" . self::side( '=== kept', $text );
	}

	/**
	 * @param array<int,string> $sections
	 */
	public static function join( array $sections ): string {
		return implode( '', $sections );
	}

	/**
	 * The parts of a code field, a side that doesn't exist as null. Anything
	 * that joining them again would not give back exactly is null as a whole.
	 *
	 * @return array<int,array{name:string,before:?string,after:?string,kept?:bool}>|null
	 */
	public static function parse( string $code ): ?array {
		$lines    = explode( "\n", $code );
		$count    = count( $lines ) - 1;
		$sections = array();
		$at       = 0;
		while ( $at < $count ) {
			if ( 0 !== strpos( $lines[ $at ], '=== ' ) ) {
				return null;
			}
			$section = array( 'name' => substr( $lines[ $at++ ], 4 ) );
			$kept    = '=== kept' === ( $lines[ $at ] ?? '' );
			foreach ( $kept ? array( 'after' => '=== kept' ) : array(
				'before' => '--- before',
				'after'  => '+++ after',
			) as $side => $marker ) {
				$line = $lines[ $at++ ] ?? '';
				if ( $marker . ' (none)' === $line ) {
					$section[ $side ] = null;
					continue;
				}
				if ( $marker !== $line ) {
					return null;
				}
				$text = array();
				while ( $at < $count && 0 === strpos( $lines[ $at ], '  ' ) ) {
					$text[] = substr( $lines[ $at++ ], 2 );
				}
				$section[ $side ] = implode( "\n", $text );
			}
			if ( $kept ) {
				$section['before'] = $section['after'];
				$section['kept']   = true;
			}
			$sections[] = $section;
		}
		$again = '';
		foreach ( $sections as $section ) {
			$again .= isset( $section['kept'] ) ? self::kept( $section['name'], (string) $section['after'] ) : self::section( $section['name'], $section['before'], $section['after'] );
		}
		return $sections && $again === $code ? $sections : null;
	}

	/**
	 * The text with every line ending written as a line feed.
	 */
	public static function lines( string $text ): string {
		return str_replace( array( "\r\n", "\r" ), "\n", $text );
	}

	private static function side( string $marker, ?string $text ): string {
		if ( null === $text ) {
			return $marker . " (none)\n";
		}
		return $marker . "\n" . ( '' === $text ? '' : '  ' . str_replace( "\n", "\n  ", self::lines( $text ) ) . "\n" );
	}
}
