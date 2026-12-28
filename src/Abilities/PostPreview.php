<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * What a change to a post does, for the tools whose input doesn't say what
 * the post holds now.
 */
final class PostPreview {

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function build( string $ability, array $input ): ?array {
		$tool   = substr( $ability, strlen( Registry::PREFIX ) );
		$titles = array(
			'update-post-blocks' => __( 'Change the blocks of a post', 'site-switchboard' ),
			'update-post-meta'   => __( 'Change the custom fields of a post', 'site-switchboard' ),
			'trash-post'         => __( 'Move a post to the Trash', 'site-switchboard' ),
		);
		$post   = isset( $titles[ $tool ] ) ? Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) ) : null;
		if ( null === $post ) {
			return null;
		}
		$status = self::status_name( $post->post_status );
		if ( 'update-post-blocks' === $tool ) {
			$blocks   = Blocks::proposed( $post, $input );
			$sections = is_wp_error( $blocks ) ? null : array( ChangeText::section( 'content', $post->post_content, serialize_blocks( $blocks ) ) );
		} elseif ( 'update-post-meta' === $tool ) {
			$sections = self::meta( $post, $input );
		} else {
			$sections = array( ChangeText::section( 'status', $status, self::status_name( 'trash' ) ) );
		}
		if ( null === $sections ) {
			return null;
		}
		return array(
			'kind'  => 'post',
			'title' => $titles[ $tool ],
			'facts' => array(
				array( __( 'Title', 'site-switchboard' ), $post->post_title . ' (#' . $post->ID . ')' ),
				array( __( 'Type', 'site-switchboard' ), get_post_type_object( $post->post_type )->labels->singular_name ),
				array( __( 'Status', 'site-switchboard' ), $status ),
			),
			'code'  => ChangeText::join( $sections ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<int,string>|null
	 */
	private static function meta( \WP_Post $post, array $input ): ?array {
		$plan = Write::prepare_extras( $post, array_intersect_key( $input, array_flip( array( 'meta', 'meta_changes', 'confirm_replace' ) ) ) );
		if ( is_wp_error( $plan ) ) {
			return null;
		}
		$sections = array();
		foreach ( $plan['meta'] + array_fill_keys( $plan['delete'], null ) as $key => $value ) {
			$key        = (string) $key;
			$rows       = get_post_meta( $post->ID, $key, false );
			$now        = count( $rows ) > 1 ? $rows : ( $rows[0] ?? null );
			$sections[] = ChangeText::section( $key, GlobalStyles::whole( PostMeta::withhold_secrets( $now, $key ) ), GlobalStyles::whole( PostMeta::withhold_secrets( $value, $key ) ) );
		}
		return $sections;
	}

	private static function status_name( string $status ): string {
		$object = get_post_status_object( $status );
		return $object ? (string) $object->label : $status;
	}
}
