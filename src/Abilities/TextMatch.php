<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Literal matching and snippets shared by the find tools.
 */
final class TextMatch {

	/** Stands in for the bytes of a hidden address; queries may not contain it. */
	private const HIDDEN = "\x1e";
	private const DELIM  = "\x1f";

	/**
	 * The queries of a find call, or why they can't be searched for.
	 *
	 * @param mixed $raw
	 * @return array<int,string>|\WP_Error
	 */
	public static function queries( $raw ) {
		$queries = is_array( $raw ) ? array_values( $raw ) : array();
		if ( ! $queries || count( $queries ) > 10 ) {
			return Support::error( 'bad_queries', __( 'Pass 1 to 10 queries.', 'site-switchboard' ) );
		}
		foreach ( $queries as $query ) {
			if ( ! is_string( $query ) || '' === $query || strlen( $query ) > 500 || false !== strpos( $query, self::HIDDEN ) || false !== strpos( $query, self::DELIM ) || 1 !== preg_match( '//u', $query ) ) {
				return Support::error( 'bad_queries', __( 'Each query must be 1 to 500 bytes of text without control characters.', 'site-switchboard' ) );
			}
			if ( Redact::refuses_search( $query ) ) {
				return Redact::search_refused_error();
			}
		}
		return $queries;
	}

	/**
	 * The ways a literal query can be stored: as typed, inside JSON, inside
	 * block attributes and with HTML's ampersand entity.
	 *
	 * @return array<int,string> Longest first.
	 */
	public static function forms( string $query ): array {
		$json  = substr( (string) wp_json_encode( $query ), 1, -1 );
		$plain = str_replace( '\\/', '/', $json );
		$forms = array(
			$query,
			$json,
			$plain,
			str_replace( '/', '\\/', $query ),
			substr( serialize_block_attributes( array( $query ) ), 2, -2 ),
			str_replace( '&', '&amp;', $query ),
		);
		$slash = '\\';
		foreach ( array( $query, $json, $plain ) as $form ) {
			$forms[] = str_replace( array( '<', '>', '&' ), array( $slash . 'u003c', $slash . 'u003e', $slash . 'u0026' ), $form );
		}
		$forms = array_values( array_unique( array_filter( $forms, 'strlen' ) ) );
		usort(
			$forms,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return $forms;
	}

	/**
	 * The longest stretch of a query that every stored form keeps as it is, so
	 * the database can rule most rows out with one comparison.
	 */
	public static function unchanged_run( string $query ): string {
		preg_match_all( '/[A-Za-z0-9 _.,:;()]{3,}/', $query, $found );
		$longest = '';
		foreach ( $found[0] as $run ) {
			if ( strlen( $run ) > strlen( $longest ) ) {
				$longest = $run;
			}
		}
		return $longest;
	}

	public static function pattern( string $query, bool $case_sensitive ): string {
		$parts = array();
		foreach ( self::forms( $query ) as $form ) {
			$parts[] = preg_quote( $form, self::DELIM );
		}
		return self::DELIM . implode( '|', $parts ) . self::DELIM . 'u' . ( $case_sensitive ? '' : 'i' );
	}

	/**
	 * The email and IP addresses to keep out of matches and snippets, sorted.
	 * Empty when contact details are shared, null when the text can't be scanned.
	 *
	 * @return array<int,array{0:int,1:int}>|null
	 */
	public static function spans( string $text ): ?array {
		if ( Redact::shares_contact_details() ) {
			return array();
		}
		$spans = Redact::contact_spans( $text );
		if ( null !== $spans ) {
			sort( $spans );
		}
		return $spans;
	}

	/**
	 * @param array<int,array{0:int,1:int}> $spans
	 */
	public static function hide( string $text, array $spans ): string {
		foreach ( $spans as $span ) {
			$text = substr_replace( $text, str_repeat( self::HIDDEN, $span[1] - $span[0] ), $span[0], $span[1] - $span[0] );
		}
		return $text;
	}

	/**
	 * @return array<int,array{0:string,1:int}>|null Null when the match could not run.
	 */
	public static function hits( string $pattern, string $text ): ?array {
		if ( false === preg_match_all( $pattern, $text, $found, PREG_OFFSET_CAPTURE ) || PREG_NO_ERROR !== preg_last_error() ) {
			return null;
		}
		return $found[0];
	}

	/**
	 * The text around a match, widened so it never cuts an address in two,
	 * with every address in it replaced.
	 *
	 * @param array<int,array{0:int,1:int}> $spans
	 */
	public static function snippet( string $text, int $offset, int $length, int $context, array $spans ): string {
		$reach  = 4 * $context;
		$from   = max( 0, $offset - $reach );
		$before = $context > 0 ? mb_substr( mb_strcut( $text, $from, $offset - $from ), -$context ) : '';
		$after  = $context > 0 ? mb_substr( mb_strcut( $text, $offset + $length, $reach ), 0, $context ) : '';
		$start  = $offset - strlen( $before );
		$end    = $offset + $length + strlen( $after );
		foreach ( $spans as $span ) {
			if ( $span[0] < $end && $span[1] > $start ) {
				$start = min( $start, $span[0] );
				$end   = max( $end, $span[1] );
			}
		}
		$piece = '';
		$at    = $start;
		foreach ( $spans as $span ) {
			if ( $span[0] >= $start && $span[1] <= $end && $span[1] > $at ) {
				$piece .= substr( $text, $at, max( 0, $span[0] - $at ) ) . '[redacted]';
				$at     = $span[1];
			}
		}
		$piece .= substr( $text, $at, $end - $at );
		return ( $start > 0 ? '...' : '' ) . preg_replace( '/\s+/', ' ', $piece ) . ( $end < strlen( $text ) ? '...' : '' );
	}
}
