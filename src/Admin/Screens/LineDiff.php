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
		if ( count( $orig ) * count( $final ) > self::PAIR_LIMIT ) {
			return $this->_deleted( $orig ) . $this->_added( $final );
		}
		return parent::_changed( $orig, $final );
	}
}
