<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class ReplaceInPost {

	private const FIELDS      = array(
		'content' => 'post_content',
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
	);
	private const DELIM       = "\x1f";
	private const HIDDEN      = "\x1e";
	private const MAX_SNIPPET = 5;
	private const CONTEXT     = 40;
	private const MAX_PATTERN = 100;
	private const MAX_TEXT    = 20480;
	private const MAX_REPEAT  = 5;
	private const MAX_CHOICES = 100;
	private const MAX_WIDE    = 2;
	private const WIDE_REPEAT = 10;
	private const BACKTRACKS  = '100000';
	private const MARKUP      = '/<!--.*?-->|<(script|style)\b[^>]*>.*?<\/\1\s*>|<!\[CDATA\[.*?\]\]>|<\/?[a-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<\/?[a-z][^>]*>|<![a-z][^>]*>|&(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+);/is';

	public static function register(): void {
		Support::register(
			'replace-in-post',
			array(
				'label'       => __( 'Replace text in a post', 'site-switchboard' ),
				'description' => __( 'Find and replace text in one post\'s content, and optionally its title or excerpt. The match is literal unless regex is true. A literal match only changes text: it skips block delimiter comments such as <!-- wp:paragraph --> with their attributes, HTML tags with their attribute values, and character entities, so counts reflect visible content. A find that itself contains < or a regex targets markup on purpose. Pass expected_count to refuse the change when the number of matches differs, and dry_run to preview without saving. A change that would break the block markup or change the post\'s block structure is refused; use update-post-blocks for that. Pass expected (the version from get-post) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'        => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'find'           => array( 'type' => 'string' ),
					'replace'        => array(
						'type'        => 'string',
						'description' => __( 'Replacement text. With regex, $1 style references work.', 'site-switchboard' ),
					),
					'fields'         => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => array_keys( self::FIELDS ),
						),
						'description' => __( 'Where to replace. Default: content only.', 'site-switchboard' ),
					),
					'regex'          => array(
						'type'        => 'boolean',
						'description' => __( 'Treat find as a regular expression body, without delimiters. Patterns that risk catastrophic backtracking are refused.', 'site-switchboard' ),
					),
					'case_sensitive' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'expected_count' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'Total matches you expect across the chosen fields.', 'site-switchboard' ),
					),
					'dry_run'        => array( 'type' => 'boolean' ),
				),
				'required'    => array( 'post_id', 'find' ),
				'exec'        => array( __CLASS__, 'execute' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'destructive' => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @return string|\WP_Error The full pattern including delimiters and flags.
	 */
	public static function pattern( string $find, bool $regex, bool $case_sensitive ) {
		if ( $regex ) {
			if ( strlen( $find ) > self::MAX_PATTERN || false !== strpos( $find, self::DELIM ) ) {
				return Support::error( 'unsafe_pattern', __( 'The pattern is too long or contains control characters.', 'site-switchboard' ) );
			}
			if ( 1 === preg_match( '/\((?:[^()\\\\]|\\\\.)*[+*}](?:[^()\\\\]|\\\\.)*\)\s*[+*{]/', $find ) || 1 === preg_match( '/\(\?(?:R|\d|&|P>)/', $find ) || self::repeats_alternation( $find ) ) {
				return Support::error( 'unsafe_pattern', __( 'That pattern nests repeating groups, repeats a group with alternatives or more than five times, or recurses, which can hang the server. Simplify it.', 'site-switchboard' ) );
			}
			if ( self::too_many_choices( $find ) ) {
				return Support::error( 'unsafe_pattern', __( 'That pattern has too many open-ended or wide repeats, or alternatives next to a repeat, which can hang the server. Simplify it.', 'site-switchboard' ) );
			}
			$body = $find;
		} else {
			$body = preg_quote( $find, self::DELIM );
		}
		$pattern = self::DELIM . $body . self::DELIM . 'u' . ( $case_sensitive ? '' : 'i' );
		$empty = \RebelCode\SiteSwitchboard\Quiet::call( 'preg_match', $pattern, '' );
		if ( false === $empty ) {
			return Support::error( 'bad_pattern', __( 'That is not a valid pattern.', 'site-switchboard' ) );
		}
		if ( 1 === $empty ) {
			return Support::error( 'unsafe_pattern', __( 'That pattern matches empty text, so it would insert the replacement everywhere. Make it match at least one character.', 'site-switchboard' ) );
		}
		return $pattern;
	}

	/**
	 * Whether a group that contains alternatives is repeated, or any group is
	 * repeated more than MAX_REPEAT times. Both multiply the paths the regex
	 * engine tries on text that almost matches.
	 */
	private static function repeats_alternation( string $find ): bool {
		$open = array();
		$len  = strlen( $find );
		for ( $i = 0; $i < $len; $i++ ) {
			$char = $find[ $i ];
			if ( '\\' === $char ) {
				++$i;
			} elseif ( '[' === $char ) {
				$i += ( '^' === ( $find[ $i + 1 ] ?? '' ) ? 1 : 0 );
				$i += ( ']' === ( $find[ $i + 1 ] ?? '' ) ? 1 : 0 );
				for ( ++$i; $i < $len && ']' !== $find[ $i ]; $i++ ) {
					$i += '\\' === $find[ $i ] ? 1 : 0;
				}
			} elseif ( '(' === $char ) {
				$open[] = false;
			} elseif ( '|' === $char && $open ) {
				$open[ count( $open ) - 1 ] = true;
			} elseif ( ')' === $char && $open ) {
				$alternatives = array_pop( $open );
				if ( $alternatives && $open ) {
					$open[ count( $open ) - 1 ] = true;
				}
				$after = substr( $find, $i + 1 );
				if ( $alternatives && 1 === preg_match( '/^(?:[*+?]|\{\d*,?\d*\})/', $after ) ) {
					return true;
				}
				if ( 1 === preg_match( '/^\{(\d+)(,(\d*))?\}/', $after, $count ) && ( (int) $count[1] > self::MAX_REPEAT || ( isset( $count[2] ) && ( '' === $count[3] || (int) $count[3] > self::MAX_REPEAT ) ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether the repeats in a pattern multiply into more ways to match than
	 * the engine can try on every position of a long text: the ranges and
	 * optional parts allow over MAX_CHOICES combinations, there are more than
	 * MAX_WIDE open-ended or wide repeats, or a top-level alternative sits
	 * beside a repeat, which restarts the whole search at every character.
	 */
	private static function too_many_choices( string $find ): bool {
		$choices    = 1;
		$wide       = 0;
		$repeats    = false;
		$branches   = 1;
		$depth      = 0;
		$len        = strlen( $find );
		$quantified = false;
		for ( $i = 0; $i < $len; $i++ ) {
			$char  = $find[ $i ];
			$upper = null;
			$open  = false;
			if ( '\\' === $char ) {
				$next = $find[ $i + 1 ] ?? '';
				++$i;
				if ( '' !== $next && false !== strpos( 'xpPNogk', $next ) && '{' === ( $find[ $i + 1 ] ?? '' ) ) {
					$close = strpos( $find, '}', $i + 1 );
					$i     = false === $close ? $len : $close;
				}
				$quantified = true;
				continue;
			} elseif ( '[' === $char ) {
				$i += ( '^' === ( $find[ $i + 1 ] ?? '' ) ? 1 : 0 );
				$i += ( ']' === ( $find[ $i + 1 ] ?? '' ) ? 1 : 0 );
				for ( ++$i; $i < $len && ']' !== $find[ $i ]; $i++ ) {
					$i += '\\' === $find[ $i ] ? 1 : 0;
				}
				$quantified = true;
				continue;
			} elseif ( '(' === $char ) {
				++$depth;
				$i         += '?' === ( $find[ $i + 1 ] ?? '' ) ? 1 : 0;
				$quantified = false;
				continue;
			} elseif ( ')' === $char ) {
				$depth      = max( 0, $depth - 1 );
				$quantified = true;
				continue;
			} elseif ( '|' === $char ) {
				$branches  += 0 === $depth ? 1 : 0;
				$quantified = false;
				continue;
			} elseif ( '*' === $char || '+' === $char ) {
				$open = true;
			} elseif ( '?' === $char ) {
				$upper = 2;
			} elseif ( '{' === $char && 1 === preg_match( '/\G\{(\d+)(,(\d*))?\}/', $find, $count, 0, $i ) ) {
				$i += strlen( $count[0] ) - 1;
				if ( ! isset( $count[2] ) ) {
					$upper = 1;
				} elseif ( '' === $count[3] ) {
					$open = true;
				} else {
					$upper = max( 1, (int) $count[3] );
				}
			} else {
				$quantified = true;
				continue;
			}
			if ( ! $quantified ) {
				continue;
			}
			$repeats = true;
			if ( $open ) {
				++$wide;
			} else {
				$choices *= $upper;
				$wide    += $upper > self::WIDE_REPEAT ? 1 : 0;
			}
			if ( false !== strpos( '?+', $find[ $i + 1 ] ?? '' ) ) {
				++$i;
			}
			$quantified = false;
		}
		return $choices > self::MAX_CHOICES || $wide > self::MAX_WIDE || ( $branches > 1 && $repeats );
	}

	/**
	 * The matches of a pattern from pattern(), run under the backtrack limit.
	 *
	 * @return array<int,array{0:string,1:int}>|\WP_Error
	 */
	public static function regex_hits( string $pattern, string $text ) {
		if ( strlen( $text ) > self::MAX_TEXT ) {
			return Support::error( 'text_too_large', __( 'This field is too long for a regular expression. Use a plain find instead.', 'site-switchboard' ), 413 );
		}
		$limit = ini_get( 'pcre.backtrack_limit' );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky
		ini_set( 'pcre.backtrack_limit', self::BACKTRACKS );
		try {
			$count = preg_match_all( $pattern, $text, $found, PREG_OFFSET_CAPTURE );
			if ( false === $count || PREG_NO_ERROR !== preg_last_error() ) {
				return self::run_failed();
			}
			foreach ( $found[0] as $hit ) {
				if ( '' === $hit[0] ) {
					return Support::error( 'unsafe_pattern', __( 'That pattern matches empty text, so it would insert the replacement everywhere. Make it match at least one character.', 'site-switchboard' ) );
				}
			}
			return $found[0];
		} finally {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky
			ini_set( 'pcre.backtrack_limit', (string) $limit );
		}
	}

	/**
	 * @return array{0:string,1:int,2:array<int,string>}|\WP_Error
	 */
	private static function apply( string $pattern, bool $regex, string $replace, string $text, bool $text_only = false, bool $masking = false ) {
		if ( $regex && strlen( $text ) > self::MAX_TEXT ) {
			return Support::error( 'text_too_large', __( 'This field is too long for a regular expression. Use a plain find instead.', 'site-switchboard' ), 413 );
		}
		$work = $masking ? self::hide_contacts( $text ) : $text;
		if ( null === $work ) {
			return Support::error( 'pattern_failed', __( 'The pattern could not be run on this text.', 'site-switchboard' ) );
		}
		$limit = ini_get( 'pcre.backtrack_limit' );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky
		ini_set( 'pcre.backtrack_limit', self::BACKTRACKS );
		try {
			$count = preg_match_all( $pattern, $work, $found, PREG_OFFSET_CAPTURE );
			if ( false === $count || PREG_NO_ERROR !== preg_last_error() ) {
				return self::run_failed();
			}
			$hits = $found[0];
			foreach ( $hits as $hit ) {
				if ( '' === $hit[0] ) {
					return Support::error( 'unsafe_pattern', __( 'That pattern matches empty text, so it would insert the replacement everywhere. Make it match at least one character.', 'site-switchboard' ) );
				}
			}
			if ( $text_only && $count > 0 ) {
				$hits  = self::outside_markup( $hits, $work );
				$count = count( $hits );
			}
			if ( 0 === $count ) {
				return array( $text, 0, array() );
			}
			$snippets = array();
			foreach ( array_slice( $hits, 0, self::MAX_SNIPPET ) as $hit ) {
				$start = mb_strlen( substr( $text, 0, $hit[1] ) );
				$from  = max( 0, $start - self::CONTEXT );
				$end   = $start + mb_strlen( $hit[0] ) + self::CONTEXT;
				$chars = mb_strlen( $text );
				$room  = 300;
				while ( $from > 0 && $room-- > 0 && ! preg_match( '/\s/u', mb_substr( $text, $from - 1, 2 ) ) ) {
					--$from;
				}
				$room  = 300;
				while ( $end < $chars && $room-- > 0 && ! preg_match( '/\s/u', mb_substr( $text, $end - 1, 2 ) ) ) {
					++$end;
				}
				$len   = $end - $from;
				$piece = preg_replace( '/\s+/', ' ', mb_substr( $text, $from, $len ) );

				$snippets[] = ( $from > 0 ? '...' : '' ) . $piece . ( $from + $len < $chars ? '...' : '' );
			}
			if ( $text_only || $masking ) {
				$new    = '';
				$cursor = 0;
				foreach ( $hits as $hit ) {
					$new   .= substr( $text, $cursor, $hit[1] - $cursor ) . $replace;
					$cursor = $hit[1] + strlen( $hit[0] );
				}
				$new .= substr( $text, $cursor );
			} elseif ( $regex ) {
				$new = preg_replace( $pattern, $replace, $text );
			} else {
				$new = preg_replace_callback(
					$pattern,
					static function () use ( $replace ) {
						return $replace;
					},
					$text
				);
			}
			if ( null === $new || PREG_NO_ERROR !== preg_last_error() ) {
				return self::run_failed();
			}
			return array( $new, $count, $snippets );
		} finally {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky
			ini_set( 'pcre.backtrack_limit', (string) $limit );
		}
	}

	private static function run_failed(): \WP_Error {
		if ( in_array( preg_last_error(), array( PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR ), true ) ) {
			return Support::error( 'unsafe_pattern', __( 'That pattern takes too long to run on this text, so it was stopped. Simplify it or use a plain find.', 'site-switchboard' ) );
		}
		return Support::error( 'pattern_failed', __( 'The pattern could not be run on this text.', 'site-switchboard' ) );
	}

	/**
	 * A copy of $text with each email and IP address overwritten, byte for
	 * byte, by a character a find may not contain, so no match can reach into
	 * one. Offsets in the copy are offsets in $text. Null when the text can't
	 * be scanned.
	 */
	private static function hide_contacts( string $text ): ?string {
		$spans = Redact::contact_spans( $text );
		if ( null === $spans ) {
			return null;
		}
		foreach ( $spans as $span ) {
			$text = substr_replace( $text, str_repeat( self::HIDDEN, $span[1] - $span[0] ), $span[0], $span[1] - $span[0] );
		}
		return $text;
	}

	/**
	 * The email and IP addresses in $text, in order. Null when the text can't
	 * be scanned.
	 *
	 * @return array<int,string>|null
	 */
	private static function addresses( string $text ): ?array {
		$spans = Redact::contact_spans( $text );
		if ( null === $spans ) {
			return null;
		}
		usort(
			$spans,
			static function ( array $a, array $b ): int {
				return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
			}
		);
		return array_map(
			static function ( array $span ) use ( $text ): string {
				return substr( $text, $span[0], $span[1] - $span[0] );
			},
			$spans
		);
	}

	/**
	 * Drops the hits that reach into a comment, tag or entity without
	 * covering it whole.
	 *
	 * @param array<int,array{0:string,1:int}> $hits
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function outside_markup( array $hits, string $text ): array {
		if ( ! preg_match_all( self::MARKUP, $text, $markup, PREG_OFFSET_CAPTURE ) ) {
			return $hits;
		}
		return array_values(
			array_filter(
				$hits,
				static function ( array $hit ) use ( $markup ): bool {
					$end = $hit[1] + strlen( $hit[0] );
					foreach ( $markup[0] as $region ) {
						$region_end = $region[1] + strlen( $region[0] );
						if ( $hit[1] < $region_end && $end > $region[1] && ( $hit[1] > $region[1] || $end < $region_end ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * The new value of each column the call would change, for showing it before it is approved.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,string>
	 */
	public static function proposed( \WP_Post $post, array $input ): array {
		$pattern = self::pattern( (string) ( $input['find'] ?? '' ), ! empty( $input['regex'] ), ! array_key_exists( 'case_sensitive', $input ) || ! empty( $input['case_sensitive'] ) );
		$changes = is_wp_error( $pattern ) ? $pattern : self::changes( $post, $input, $pattern );
		return is_wp_error( $changes ) ? array() : $changes[1];
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{0:int,1:array<string,string>,2:array<string,mixed>}|\WP_Error Matches, new column values and the report.
	 */
	private static function changes( \WP_Post $post, array $input, string $pattern ) {
		$regex     = ! empty( $input['regex'] );
		$replace   = (string) ( $input['replace'] ?? '' );
		$masking   = ! Redact::shares_contact_details();
		$text_only = ! $regex && false === strpos( (string) ( $input['find'] ?? '' ), '<' );
		$chosen = ! empty( $input['fields'] ) && is_array( $input['fields'] ) ? array_values( array_intersect( array_keys( self::FIELDS ), $input['fields'] ) ) : array( 'content' );

		$total   = 0;
		$updates = array();
		$report  = array();
		foreach ( $chosen as $name ) {
			$column = self::FIELDS[ $name ];
			$old    = (string) $post->$column;
			$result = self::apply( $pattern, $regex, $replace, $old, $text_only, $masking );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			list( $new, $count, $snippets ) = $result;
			if ( 0 === $count ) {
				continue;
			}
			if ( $masking ) {
				$before = self::addresses( $old );
				// A change that reshapes an address, such as text added right after it, reads as no match so it can't be used to probe one.
				if ( null === $before || self::addresses( $new ) !== $before ) {
					continue;
				}
			}
			if ( 'content' === $name && ! BlockMarkup::keeps_structure( $post->post_content, $new, $text_only ) ) {
				return Support::error( 'breaks_blocks', __( 'That replacement would break the block markup or change the post\'s block structure, so nothing was changed. Use update-post-blocks to change blocks.', 'site-switchboard' ) );
			}
			$total          += $count;
			$updates[ $column ] = $new;
			$report[ $name ]  = array(
				'count' => $count,
				'hits'  => Redact::personal( $snippets, array(), true ),
			);
		}

		return array( $total, $updates, $report );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function execute( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$find = (string) ( $input['find'] ?? '' );
		if ( '' === $find ) {
			return Support::error( 'empty_find', __( 'Pass the text to find.', 'site-switchboard' ) );
		}
		$regex   = ! empty( $input['regex'] );
		$pattern = self::pattern( $find, $regex, ! array_key_exists( 'case_sensitive', $input ) || ! empty( $input['case_sensitive'] ) );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}
		$denied = Write::pre_guard( Registry::PREFIX . 'replace-in-post' );
		if ( $denied ) {
			return $denied;
		}
		$replace = (string) ( $input['replace'] ?? '' );
		if ( false !== strpos( $find . $replace, self::HIDDEN ) ) {
			return Support::error( 'bad_value', __( 'find and replace cannot contain control characters.', 'site-switchboard' ) );
		}
		$masking = ! Redact::shares_contact_details();
		if ( Redact::refuses_search( $find ) || Redact::refuses_search( $replace ) ) {
			return Redact::search_refused_error();
		}
		if ( $regex && $masking ) {
			return Redact::regex_refused_error();
		}
		$text_only = ! $regex && false === strpos( $find, '<' );
		if ( $text_only && ( false !== strpos( $replace, '<!--' ) || false !== strpos( $replace, '-->' ) ) ) {
			return Support::error( 'breaks_blocks', __( 'A text replacement cannot add comment markers such as <!-- or -->. To change block markup, include it in find or use update-post-blocks.', 'site-switchboard' ) );
		}
		$changes = self::changes( $post, $input, $pattern );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		list( $total, $updates, $report ) = $changes;

		if ( isset( $input['expected_count'] ) && (int) $input['expected_count'] !== $total ) {
			return new \WP_Error(
				'site_switchboard_count_mismatch',
				/* translators: 1: expected number, 2: actual number */
				sprintf( __( 'Expected %1$d matches but found %2$d, so nothing was changed.', 'site-switchboard' ), (int) $input['expected_count'], $total ),
				array(
					'status' => 409,
					'found'  => $total,
				)
			);
		}

		$summary = array(
			'id'       => $post->ID,
			'replaced' => $total,
			'fields'   => (object) $report,
		);
		if ( 0 === $total || ! empty( $input['dry_run'] ) ) {
			$summary['dry_run'] = ! empty( $input['dry_run'] );
			return $summary;
		}

		return Write::post(
			'replace-in-post',
			$input,
			UpdatePost::is_destructive( $post, array() ),
			static function ( \WP_Post $post ) use ( $updates, $summary ) {
				$result = wp_update_post( wp_slash( array_merge( array( 'ID' => $post->ID ), $updates ) ), true );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return $summary;
			}
		);
	}
}
