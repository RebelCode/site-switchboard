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
 * after its marker. Parts are separated by nothing but the line break.
 */
final class ChangeText {

	public static function section( string $name, ?string $before, ?string $after ): string {
		return '=== ' . str_replace( array( "\r", "\n" ), ' ', $name ) . "\n"
			. self::side( '--- before', $before )
			. self::side( '+++ after', $after );
	}

	/**
	 * @param array<int,string> $sections
	 */
	public static function join( array $sections ): string {
		return implode( '', $sections );
	}

	private static function side( string $marker, ?string $text ): string {
		if ( null === $text ) {
			return $marker . " (none)\n";
		}
		return $marker . "\n" . ( '' === $text ? '' : '  ' . str_replace( "\n", "\n  ", str_replace( array( "\r\n", "\r" ), "\n", $text ) ) . "\n" );
	}
}
