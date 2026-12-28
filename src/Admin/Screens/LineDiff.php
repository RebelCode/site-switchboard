<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . WPINC . '/wp-diff.php';

/**
 * Core's diff table as one column, showing only the changed parts of a long
 * text, each under the line number where it starts. Unlike wp_text_diff() it
 * keeps spacing and blank lines, so a change to those shows.
 */
final class LineDiff extends \WP_Text_Diff_Renderer_Table {

	/** Past this many line pairs, matching changed words would stall the page. */
	private const PAIR_LIMIT = 2500;

	/** Core's word diff leaves out words more than a few hundred away from a change. */
	private const LINE_WORDS = 400;

	/** Words matched in one table, for the same reason as PAIR_LIMIT. */
	private const TABLE_WORDS = 4000;

	private int $words = 0;

	public static function table( string $before, string $after ): string {
		$renderer = new self(
			array(
				'show_split_view'        => false,
				'leading_context_lines'  => 2,
				'trailing_context_lines' => 2,
			)
		);
		$rows     = $renderer->render(
			new \Text_Diff(
				'' === $before ? array() : explode( "\n", $before ),
				'' === $after ? array() : explode( "\n", $after )
			)
		);
		return '' === $rows ? '' : '<table class="diff site-switchboard-lines"><tbody>' . $rows . '</tbody></table>';
	}

	public function _blockHeader( $xbeg, $xlen, $ybeg, $ylen ) {
		/* translators: %d: line number */
		return sprintf( __( 'From line %d', 'site-switchboard' ), max( 1, $ylen ? $ybeg : $xbeg ) );
	}

	public function _startBlock( $header ) {
		return '<tr class="site-switchboard-hunk"><td>' . esc_html( $header ) . '</td></tr>';
	}

	public function _changed( $orig, $final ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.finalFound
		$words        = array_map(
			static function ( string $line ): int {
				return substr_count( $line, ' ' ) + 1;
			},
			array_merge( $orig, $final )
		);
		$this->words += array_sum( $words );
		if ( count( $orig ) * count( $final ) <= self::PAIR_LIMIT && max( $words ) <= self::LINE_WORDS && $this->words <= self::TABLE_WORDS ) {
			return parent::_changed( $orig, $final );
		}
		return 1 === count( $orig ) && 1 === count( $final ) ? $this->long_line( reset( $orig ), reset( $final ) ) : $this->_deleted( $orig ) . $this->_added( $final );
	}

	/**
	 * One line in full on both sides, marked from the first character that
	 * differs to the last.
	 */
	private function long_line( string $orig, string $final ): string { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.finalFound
		$length  = strlen( $orig );
		$shorter = min( $length, strlen( $final ) );
		$start   = strspn( $orig ^ $final, "\0" );
		$same    = min( $shorter - $start, strspn( strrev( $orig ) ^ strrev( $final ), "\0" ) );
		// Back to where a character begins, so none is cut in half.
		while ( $start > 0 && 0x80 === ( ord( $orig[ $start ] ?? $final[ $start ] ?? '' ) & 0xC0 ) ) {
			--$start;
		}
		while ( $same > 0 && 0x80 === ( ord( $orig[ $length - $same ] ) & 0xC0 ) ) {
			--$same;
		}
		$mark = static function ( string $line, string $tag ) use ( $start, $same ): string {
			$end = strlen( $line ) - $same;
			return htmlspecialchars( substr( $line, 0, $start ) ) . "<$tag>" . htmlspecialchars( substr( $line, $start, $end - $start ) ) . "</$tag>" . htmlspecialchars( substr( $line, $end ) );
		};
		return $this->_deleted( array( $mark( $orig, 'del' ) ), false ) . $this->_added( array( $mark( $final, 'ins' ) ), false );
	}
}
