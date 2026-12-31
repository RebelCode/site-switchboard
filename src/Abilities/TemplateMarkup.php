<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * What a connection without raw HTML access may do to template markup. What it
 * adds is cleaned. Markup already there that it could not have written has to
 * stay as it is and where it is, and where that can't be shown the change is
 * refused.
 */
final class TemplateMarkup {

	private const DELIMITER = '/(<!--\s+\/?wp:[a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?(?:\s+\{.*?\})?\s+\/?-->)/s';

	/** Elements whose content is not markup, so anything put inside one changes meaning. */
	private const RAW_TEXT = 'script|style|textarea|title|iframe|noscript|noembed|noframes|template|xmp|plaintext';

	/**
	 * @return string|\WP_Error What may be saved.
	 */
	public static function allowed( string $old, string $new ) {
		if ( ( current_user_can( 'unfiltered_html' ) && current_user_can( 'edit_css' ) ) || $new === $old || self::clean( $new ) === $new ) {
			return $new;
		}
		if ( self::clean( $old ) === $old ) {
			return self::clean( $new );
		}
		$before = self::tree( $old );
		$after  = self::tree( $new );
		if ( null === $before || null === $after || ! self::is_self_contained( $before ) || ! self::is_self_contained( $after ) || ! self::keeps( $before, $after ) ) {
			return Support::error( 'unsafe_markup', __( 'This template holds markup that this connection cannot write, such as scripts, SVG or block CSS. The change would add, alter, copy or move such markup, or it can\'t be told apart from that, so nothing was changed. Leave those blocks exactly as they are and where they are, and keep scripts and other unsafe markup out of what you add.', 'site-switchboard' ), 403 );
		}
		return $new;
	}

	/**
	 * What WordPress would store for this user.
	 */
	private static function clean( string $markup ): string {
		if ( ! current_user_can( 'edit_css' ) && function_exists( 'wp_strip_custom_css_from_blocks' ) ) {
			$markup = wp_unslash( wp_strip_custom_css_from_blocks( wp_slash( $markup ) ) );
		}
		return current_user_can( 'unfiltered_html' ) ? $markup : wp_kses_post( $markup );
	}

	/**
	 * The content as a list of text pieces and blocks, byte for byte. Null
	 * when the block comments don't balance.
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function tree( string $content ): ?array {
		$parts = preg_split( self::DELIMITER, $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return null;
		}
		$stack = array(
			array(
				'name'     => '',
				'open'     => '',
				'children' => array(),
			),
		);
		$end   = 0;
		foreach ( $parts as $i => $part ) {
			$from = $end;
			$end += strlen( $part );
			if ( 0 === $i % 2 ) {
				if ( '' !== trim( $part ) ) {
					$stack[ count( $stack ) - 1 ]['children'][] = array(
						'name' => null,
						'raw'  => $part,
					);
				}
				continue;
			}
			preg_match( '/^<!--\s+(\/)?wp:(\S+)/', $part, $m );
			$name = $m[2];
			if ( ! BlockMarkup::reads_one_way( $part ) || ( '/' === $m[1] && 1 !== preg_match( '#^<!--[ \t\f\r\n]+/wp:[a-z0-9_/-]+[ \t\f\r\n]+-->$#', $part ) ) ) {
				return null;
			}
			if ( '/' === $m[1] ) {
				$node = array_pop( $stack );
				if ( ! $stack || $node['name'] !== $name ) {
					return null;
				}
				$node['close'] = $part;
				$node['raw']   = substr( $content, $node['from'], $end - $node['from'] );

				$stack[ count( $stack ) - 1 ]['children'][] = $node;
			} elseif ( '/-->' === substr( $part, -4 ) ) {
				$stack[ count( $stack ) - 1 ]['children'][] = array(
					'name' => $name,
					'raw'  => $part,
				);
			} else {
				$stack[] = array(
					'name'     => $name,
					'open'     => $part,
					'from'     => $from,
					'children' => array(),
				);
			}
		}
		if ( 1 !== count( $stack ) ) {
			return null;
		}
		$tree = $stack[0]['children'];
		return self::shape( $tree ) === self::parsed_shape( parse_blocks( $content ) ) ? $tree : null;
	}

	/**
	 * Block names, nesting and the text between them.
	 *
	 * @param array<int,array<string,mixed>> $nodes
	 * @return array<int,mixed>
	 */
	private static function shape( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			if ( null === $node['name'] ) {
				$out[] = $node['raw'];
				continue;
			}
			$name  = false === strpos( $node['name'], '/' ) ? 'core/' . $node['name'] : $node['name'];
			$out[] = array( $name, self::shape( $node['children'] ?? array() ) );
		}
		return $out;
	}

	/**
	 * The same, as WordPress parses it.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<int,mixed>
	 */
	private static function parsed_shape( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				if ( '' !== trim( $block['innerHTML'] ) ) {
					$out[] = $block['innerHTML'];
				}
				continue;
			}
			$children = array();
			$next     = 0;
			foreach ( $block['innerContent'] as $piece ) {
				if ( null === $piece ) {
					$children = array_merge( $children, self::parsed_shape( array( $block['innerBlocks'][ $next++ ] ) ) );
				} elseif ( '' !== trim( $piece ) ) {
					$children[] = $piece;
				}
			}
			$out[] = array( $block['blockName'], $children );
		}
		return $out;
	}

	/**
	 * Whether every piece of HTML closes what it opens of tags, comments and
	 * the elements in RAW_TEXT, so that no other piece can end up inside one.
	 *
	 * @param array<int,array<string,mixed>> $nodes
	 */
	private static function is_self_contained( array $nodes ): bool {
		foreach ( $nodes as $node ) {
			if ( isset( $node['children'] ) ) {
				if ( ! self::is_self_contained( $node['children'] ) ) {
					return false;
				}
				continue;
			}
			if ( null !== $node['name'] ) {
				continue;
			}
			$rest = preg_replace( array( '/<!--.*?-->/s', '#<(' . self::RAW_TEXT . ')\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?</\1\s*>#is' ), '', (string) $node['raw'] );
			if ( null === $rest || 1 === preg_match( '#<!--|<(?:' . self::RAW_TEXT . ')\b#i', $rest ) ) {
				return false;
			}
			// Whatever is left after the complete tags must not start another.
			$rest = preg_replace( '#<[a-z/!?](?:[^<>"\']|"[^"]*"|\'[^\']*\')*>#i', '', $rest );
			if ( null === $rest || 1 === preg_match( '#<[a-z/!?]#i', $rest ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether everything in the new list is either untouched and in the same
	 * order, clean, or a block changed only on the inside.
	 *
	 * @param array<int,array<string,mixed>> $old
	 * @param array<int,array<string,mixed>> $new
	 */
	private static function keeps( array $old, array $new ): bool {
		$matches = self::matches( $old, $new );
		if ( null === $matches ) {
			return false;
		}
		$matches[ count( $new ) ] = count( $old );

		$from_new = 0;
		$from_old = 0;
		foreach ( $matches as $at_new => $at_old ) {
			$next = $from_old;
			for ( $i = $from_new; $i < $at_new; $i++ ) {
				$node = $new[ $i ];
				if ( self::clean( (string) $node['raw'] ) === $node['raw'] ) {
					continue;
				}
				// Not clean, so it has to be an old block at this spot with changes inside it.
				while ( $next < $at_old && ( $old[ $next ]['name'] !== $node['name'] || ! isset( $old[ $next ]['children'] ) ) ) {
					++$next;
				}
				if ( $next >= $at_old || ! isset( $node['children'] ) ) {
					return false;
				}
				$was = $old[ $next++ ];
				if ( ( $was['open'] !== $node['open'] || $was['close'] !== $node['close'] ) && ( self::clean( $was['open'] . $was['close'] ) !== $was['open'] . $was['close'] || self::clean( $node['open'] . $node['close'] ) !== $node['open'] . $node['close'] ) ) {
					return false;
				}
				if ( ! self::keeps( $was['children'], $node['children'] ) ) {
					return false;
				}
			}
			$from_new = $at_new + 1;
			$from_old = $at_old + 1;
		}
		return true;
	}

	/**
	 * The pieces that did not change, as the longest common sequence. Where
	 * either could be the one that moved, the piece this user could not write
	 * is taken as moved. Null when the lists are too long to compare.
	 *
	 * @param array<int,array<string,mixed>> $old
	 * @param array<int,array<string,mixed>> $new
	 * @return array<int,int>|null New index to old index, in order.
	 */
	private static function matches( array $old, array $new ): ?array {
		$n = count( $old );
		$m = count( $new );
		if ( $n * $m > 250000 ) {
			return null;
		}
		$weight = array();
		foreach ( $old as $i => $node ) {
			$weight[ $i ] = self::clean( (string) $node['raw'] ) === $node['raw'] ? 1001 : 1000;
		}
		$best = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$best[ $i ][ $j ] = max( $best[ $i + 1 ][ $j ], $best[ $i ][ $j + 1 ] );
				if ( $old[ $i ]['raw'] === $new[ $j ]['raw'] ) {
					$best[ $i ][ $j ] = max( $best[ $i ][ $j ], $weight[ $i ] + $best[ $i + 1 ][ $j + 1 ] );
				}
			}
		}
		$out = array();
		$i   = 0;
		$j   = 0;
		while ( $i < $n && $j < $m ) {
			if ( $old[ $i ]['raw'] === $new[ $j ]['raw'] && $best[ $i ][ $j ] === $weight[ $i ] + $best[ $i + 1 ][ $j + 1 ] ) {
				$out[ $j++ ] = $i++;
			} elseif ( $best[ $i ][ $j ] === $best[ $i + 1 ][ $j ] ) {
				++$i;
			} else {
				++$j;
			}
		}
		return $out;
	}
}
