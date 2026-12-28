<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Synced patterns are wp_block posts, so the post tools read and edit them. A
 * change to one shows everywhere it is inserted.
 */
final class Patterns {

	private const ABILITIES = array( 'update-post', 'replace-in-post', 'update-post-blocks', 'restore-revision', 'trash-post' );

	public static function is_synced( \WP_Post $post ): bool {
		return 'wp_block' === $post->post_type && 'unsynced' !== get_post_meta( $post->ID, 'wp_pattern_sync_status', true );
	}

	/**
	 * How many posts, pages and templates hold this pattern.
	 */
	public static function uses( int $pattern_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND post_type <> 'revision' AND ID <> %d AND (post_content LIKE %s OR post_content LIKE %s)",
				$pattern_id,
				'%' . $wpdb->esc_like( '<!-- wp:block {"ref":' . $pattern_id . '}' ) . '%',
				'%' . $wpdb->esc_like( '<!-- wp:block {"ref":' . $pattern_id . ',' ) . '%'
			)
		);
	}

	/**
	 * Whether a change to this post would show on other pages right away.
	 */
	public static function is_in_use( \WP_Post $post ): bool {
		return 'publish' === $post->post_status && self::is_synced( $post ) && self::uses( $post->ID ) > 0;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( string $ability, array $input ): ?array {
		if ( ! in_array( substr( $ability, strlen( Registry::PREFIX ) ), self::ABILITIES, true ) ) {
			return null;
		}
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post || ! self::is_synced( $post ) ) {
			return null;
		}
		$uses = self::uses( $post->ID );
		return array(
			'kind'  => 'pattern',
			/* translators: %s: pattern name */
			'title' => sprintf( __( 'Change the synced pattern "%s"', 'site-switchboard' ), $post->post_title ),
			'facts' => array(
				array(
					__( 'Used by', 'site-switchboard' ),
					/* translators: %d: number of posts */
					sprintf( _n( '%d post, page or template', '%d posts, pages or templates', $uses, 'site-switchboard' ), $uses ),
				),
				array( __( 'Where visitors see it', 'site-switchboard' ), __( 'Everywhere the pattern is inserted, as soon as the change is made.', 'site-switchboard' ) ),
			),
		);
	}
}
