<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class BlockMarkup {

	private const DELIMITER = '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(\s+(\{.*?\}))?\s+(\/)?-->/s';

	/**
	 * Are the block comments balanced, with attributes that decode as JSON?
	 */
	public static function is_valid( string $content ): bool {
		if ( false === strpos( $content, '<!--' ) ) {
			return true;
		}
		$count = preg_match_all( self::DELIMITER, $content, $matches, PREG_SET_ORDER );
		if ( false === $count ) {
			return false;
		}
		$stack = array();
		foreach ( $matches as $m ) {
			$closing = '/' === $m[1];
			$self    = isset( $m[5] ) && '/' === $m[5];
			if ( '' !== ( $m[4] ?? '' ) && null === json_decode( $m[4], true ) ) {
				return false;
			}
			if ( $closing ) {
				if ( array() === $stack || array_pop( $stack ) !== $m[2] ) {
					return false;
				}
			} elseif ( ! $self ) {
				$stack[] = $m[2];
			}
		}
		return array() === $stack;
	}

	/**
	 * Where each block sits in the content, with the path get-post-blocks uses
	 * for it. Text between top-level blocks is a block of its own. Empty when
	 * the block comments don't balance.
	 *
	 * @return array<int,array{0:int,1:int,2:array<int,int>}> Start, end and path.
	 */
	public static function ranges( string $content ): array {
		if ( ! preg_match_all( self::DELIMITER, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return '' === $content ? array() : array( array( 0, strlen( $content ), array( 0 ) ) );
		}
		$ranges = array();
		$stack  = array();
		$top    = 0;
		$done   = 0;
		foreach ( $matches as $m ) {
			$start = $m[0][1];
			$end   = $start + strlen( $m[0][0] );
			if ( '/' === $m[1][0] ) {
				if ( ! $stack ) {
					return array();
				}
				$frame    = array_pop( $stack );
				$ranges[] = array( $frame[0], $end, $frame[1] );
				$done     = $stack ? $done : $end;
				continue;
			}
			if ( $stack ) {
				$parent = count( $stack ) - 1;
				$path   = array_merge( $stack[ $parent ][1], array( $stack[ $parent ][2]++ ) );
			} else {
				if ( $start > $done ) {
					$ranges[] = array( $done, $start, array( $top++ ) );
				}
				$path = array( $top++ );
			}
			if ( '/' === ( $m[5][0] ?? '' ) ) {
				$ranges[] = array( $start, $end, $path );
				$done     = $stack ? $done : $end;
			} else {
				$stack[] = array( $start, $path, 0 );
			}
		}
		if ( $stack ) {
			return array();
		}
		if ( $done < strlen( $content ) ) {
			$ranges[] = array( $done, strlen( $content ), array( $top ) );
		}
		return $ranges;
	}

	/**
	 * The path of the innermost block holding this byte, or null.
	 *
	 * @param array<int,array{0:int,1:int,2:array<int,int>}> $ranges
	 * @return array<int,int>|null
	 */
	public static function path_at( array $ranges, int $offset ): ?array {
		$path = null;
		foreach ( $ranges as $range ) {
			if ( $offset >= $range[0] && $offset < $range[1] && ( null === $path || count( $range[2] ) > count( $path ) ) ) {
				$path = $range[2];
			}
		}
		return $path;
	}

	/**
	 * A change is fine when the new content is valid, or the old was already broken.
	 */
	public static function change_ok( string $old, string $new ): bool {
		return self::is_valid( $new ) || ! self::is_valid( $old );
	}

	/**
	 * Valid content must stay valid and parse to the same blocks in the same
	 * nesting, with the same attributes when $attrs is true. Content that was
	 * already broken is judged by change_ok() alone.
	 */
	public static function keeps_structure( string $old, string $new, bool $attrs ): bool {
		if ( ! self::is_valid( $old ) ) {
			return true;
		}
		if ( ! self::is_valid( $new ) ) {
			return false;
		}
		if ( false === strpos( $old . $new, '<!--' ) ) {
			return true;
		}
		return wp_json_encode( self::shape( parse_blocks( $old ), $attrs ) ) === wp_json_encode( self::shape( parse_blocks( $new ), $attrs ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<int,array<int,mixed>>
	 */
	private static function shape( array $blocks, bool $attrs ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				continue;
			}
			$out[] = array( $block['blockName'], $attrs ? $block['attrs'] : null, self::shape( $block['innerBlocks'], $attrs ) );
		}
		return $out;
	}
}
