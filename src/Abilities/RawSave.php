<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class RawSave {

	/**
	 * Runs a save with WordPress's HTML filters off, for content that was
	 * already checked or that was stored on this site before. With them on, a
	 * user without raw HTML access would rewrite parts the change never touched.
	 *
	 * @return mixed
	 */
	public static function run( callable $save ) {
		$filtering = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$stripping = false !== has_filter( 'content_save_pre', 'wp_strip_custom_css_from_blocks' );
		if ( $filtering ) {
			kses_remove_filters();
		}
		if ( $stripping ) {
			wp_custom_css_remove_filters();
		}
		try {
			return $save();
		} finally {
			if ( $filtering ) {
				kses_init_filters();
			}
			if ( $stripping ) {
				wp_custom_css_kses_init_filters();
			}
		}
	}
}
