<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Patterns are wp_block posts, so the post tools read and edit them. A change
 * shows wherever a published one is referenced.
 */
final class Patterns {

	private const ABILITIES = array( 'update-post', 'replace-in-post', 'update-post-blocks', 'restore-revision', 'trash-post' );

	public static function is_synced( \WP_Post $post ): bool {
		return 'wp_block' === $post->post_type && 'unsynced' !== get_post_meta( $post->ID, 'wp_pattern_sync_status', true );
	}

	/**
	 * How many posts, pages and templates hold this pattern, or null when some
	 * content could not be read. Widgets and theme files are not searched.
	 */
	public static function uses( int $pattern_id ): ?int {
		global $wpdb;
		// The query only narrows the candidates, by both names of the block; the parser decides.
		// The reference itself can be written too many ways to search for.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND post_type <> 'revision' AND ID <> %d AND (post_content LIKE %s OR post_content LIKE %s)",
				$pattern_id,
				'%' . $wpdb->esc_like( 'wp:block' ) . '%',
				'%' . $wpdb->esc_like( 'wp:core/block' ) . '%'
			)
		);
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		$count = 0;
		foreach ( $ids as $id ) {
			$blocks = parse_blocks( (string) get_post_field( 'post_content', (int) $id, 'raw' ) );
			// The parser stops quietly when the pattern engine gives up.
			if ( PREG_NO_ERROR !== preg_last_error() ) {
				return null;
			}
			if ( self::holds( $blocks, $pattern_id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 */
	private static function holds( array $blocks, int $pattern_id ): bool {
		foreach ( $blocks as $block ) {
			if ( 'core/block' === $block['blockName'] && (int) ( $block['attrs']['ref'] ?? 0 ) === $pattern_id ) {
				return true;
			}
			if ( self::holds( $block['innerBlocks'], $pattern_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a change to this post can show on other pages right away. Every
	 * published pattern counts: a reference can sit where no search finds it,
	 * and one marked unsynced still renders wherever it is referenced.
	 */
	public static function is_live( \WP_Post $post ): bool {
		return 'wp_block' === $post->post_type && 'publish' === $post->post_status;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( string $ability, array $input ): ?array {
		$tool = substr( $ability, strlen( Registry::PREFIX ) );
		if ( ! in_array( $tool, self::ABILITIES, true ) ) {
			return null;
		}
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post || ! ( self::is_synced( $post ) || self::is_live( $post ) ) ) {
			return null;
		}
		$synced = self::is_synced( $post );
		$uses   = self::uses( $post->ID );
		$trash  = 'trash-post' === $tool;
		if ( null === $uses ) {
			$found = __( 'Not known: some content could not be read. The pattern can be in use.', 'site-switchboard' );
		} elseif ( $uses ) {
			/* translators: %d: number of posts */
			$found = sprintf( _n( '%d post, page or template. Widgets and theme files are not counted.', '%d posts, pages or templates. Widgets and theme files are not counted.', $uses, 'site-switchboard' ), $uses );
		} else {
			$found = __( 'None in posts, pages or templates. Widgets and theme files are not checked, so it can still be shown.', 'site-switchboard' );
		}
		$facts = array(
			array(
				__( 'References found', 'site-switchboard' ),
				$found,
			),
		);
		if ( 'publish' !== $post->post_status ) {
			$where = __( 'The pattern is not published, so visitors do not see it now.', 'site-switchboard' );
		} elseif ( $trash ) {
			$where = __( 'Every place that inserts the pattern shows nothing in its place, as soon as it is trashed. Restoring the pattern brings it back.', 'site-switchboard' );
		} elseif ( $synced ) {
			$where = __( 'Everywhere the pattern is inserted, as soon as the change is made.', 'site-switchboard' );
		} else {
			$where = __( 'Every place that references it, as soon as the change is made.', 'site-switchboard' );
		}
		$facts[] = array( __( 'Where visitors see it', 'site-switchboard' ), $where );

		$sections = array();
		foreach ( self::proposed( $tool, $post, $input ) as $field => $value ) {
			$name = (string) array_search( $field, UpdatePost::FIELD_MAP, true );
			if ( (string) $post->$field !== $value ) {
				$sections[] = ChangeText::section( $name, (string) $post->$field, $value );
			}
		}
		$other = array_diff_key( $input, UpdatePost::FIELD_MAP, array_flip( array( 'post_id', 'expected', 'confirm_replace' ) ) );
		if ( 'update-post' === $tool && $other ) {
			$facts[] = array( __( 'Also sets', 'site-switchboard' ), (string) wp_json_encode( $other, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		}
		/* translators: %s: pattern name */
		$title = $trash ? __( 'Move the synced pattern "%s" to the Trash', 'site-switchboard' ) : __( 'Change the synced pattern "%s"', 'site-switchboard' );
		if ( ! $synced ) {
			/* translators: %s: pattern name */
			$title = $trash ? __( 'Move the pattern "%s" to the Trash', 'site-switchboard' ) : __( 'Change the pattern "%s"', 'site-switchboard' );
		}
		return array(
			'kind'  => 'pattern',
			'title' => sprintf( $title, $post->post_title ),
			'facts' => $facts,
			'code'  => ChangeText::join( $sections ),
		);
	}

	/**
	 * What the call would store, column by column.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,string>
	 */
	private static function proposed( string $tool, \WP_Post $post, array $input ): array {
		$out = array();
		switch ( $tool ) {
			case 'update-post':
				foreach ( UpdatePost::FIELD_MAP as $key => $field ) {
					if ( array_key_exists( $key, $input ) ) {
						$out[ $field ] = (string) $input[ $key ];
					}
				}
				break;
			case 'replace-in-post':
				return ReplaceInPost::proposed( $post, $input );
			case 'update-post-blocks':
				$blocks = Blocks::proposed( $post, $input );
				if ( ! is_wp_error( $blocks ) ) {
					$out['post_content'] = serialize_blocks( $blocks );
				}
				break;
			case 'restore-revision':
				$revision = get_post( (int) ( $input['revision_id'] ?? 0 ) );
				if ( $revision instanceof \WP_Post && 'revision' === $revision->post_type && $revision->post_parent === $post->ID ) {
					foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
						$out[ $field ] = (string) $revision->$field;
					}
				}
				break;
		}
		return $out;
	}
}
