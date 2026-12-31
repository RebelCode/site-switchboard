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
			foreach ( array( 'content_save_pre', 'content_filtered_save_pre' ) as $hook ) {
				remove_filter( $hook, 'wp_strip_custom_css_from_blocks', 8 );
			}
		}
		try {
			return $save();
		} finally {
			if ( $filtering ) {
				kses_init_filters();
			}
			if ( $stripping ) {
				foreach ( array( 'content_save_pre', 'content_filtered_save_pre' ) as $hook ) {
					add_filter( $hook, 'wp_strip_custom_css_from_blocks', 8 );
				}
			}
		}
	}

	/**
	 * Runs a change of a post's status and keeps its texts byte for byte,
	 * whatever the filters of WordPress and other plugins make of them.
	 *
	 * @return mixed
	 */
	public static function keeping_texts( int $post_id, callable $change ) {
		$texts = wp_slash( array_intersect_key( (array) get_post( $post_id, ARRAY_A ), array_flip( array( 'post_title', 'post_excerpt', 'post_content', 'post_content_filtered' ) ) ) );
		$keep  = static function ( $data, $post ) use ( $post_id, $texts ) {
			return (int) ( $post['ID'] ?? 0 ) === $post_id ? array_merge( $data, $texts ) : $data;
		};
		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );
		try {
			return $change();
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
		}
	}
}
