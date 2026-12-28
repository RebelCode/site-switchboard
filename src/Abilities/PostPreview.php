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
		$tool = substr( $ability, strlen( Registry::PREFIX ) );
		if ( 'restore-revision' === $tool ) {
			return self::revision( $input );
		}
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
	 * Whether someone who isn't logged in can read it now.
	 */
	public static function visible( ?\WP_Post $post ): string {
		if ( null === $post || ! is_post_publicly_viewable( $post ) ) {
			return __( 'No', 'site-switchboard' );
		}
		return '' === $post->post_password ? __( 'Yes', 'site-switchboard' ) : __( 'Yes, with the password', 'site-switchboard' );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function revision( array $input ): ?array {
		$post     = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		$revision = get_post( (int) ( $input['revision_id'] ?? 0 ) );
		if ( null === $post || ! $revision instanceof \WP_Post || 'revision' !== $revision->post_type || $revision->post_parent !== $post->ID ) {
			return null;
		}
		$sections = array();
		foreach ( array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
		) as $name => $field ) {
			if ( $post->$field !== $revision->$field ) {
				$sections[] = ChangeText::section( $name, $post->$field, $revision->$field );
			}
		}
		foreach ( wp_post_revision_meta_keys( $post->post_type ) as $key ) {
			$now  = self::one_or_all( (array) get_post_meta( $post->ID, $key, false ) );
			$then = self::one_or_all( (array) get_metadata( 'post', $revision->ID, $key, false ) );
			if ( Write::exact( $now ) !== Write::exact( $then ) ) {
				$sections[] = self::field( $key, $now, $then );
			}
		}
		$author = get_userdata( (int) $revision->post_author );
		$author = (array) Redact::personal( array( 'author_name' => $author ? $author->display_name : __( 'Unknown', 'site-switchboard' ) ) );
		$facts  = array(
			array( __( 'Title', 'site-switchboard' ), $post->post_title . ' (#' . $post->ID . ')' ),
			array( __( 'Type', 'site-switchboard' ), get_post_type_object( $post->post_type )->labels->singular_name ),
			array( __( 'Status', 'site-switchboard' ), self::status_name( $post->post_status ) ),
			array( __( 'Visible to visitors now', 'site-switchboard' ), self::visible( $post ) ),
			/* translators: 1: revision id, 2: date and time */
			array( __( 'Revision', 'site-switchboard' ), sprintf( __( '#%1$d, saved %2$s', 'site-switchboard' ), $revision->ID, $revision->post_modified ) ),
			array( __( 'Saved by', 'site-switchboard' ), $author['author_name'] ),
		);
		if ( ! $sections ) {
			$facts[] = array( __( 'Text', 'site-switchboard' ), __( 'The same as the post has now.', 'site-switchboard' ) );
		}
		return array(
			'kind'  => 'post',
			'title' => __( 'Restore an earlier version of a post', 'site-switchboard' ),
			'facts' => $facts,
			'code'  => ChangeText::join( $sections ),
		);
	}

	/**
	 * @param array<int,mixed> $rows
	 * @return mixed
	 */
	public static function one_or_all( array $rows ) {
		return count( $rows ) > 1 ? $rows : ( $rows[0] ?? null );
	}

	/**
	 * A field before and after, saying so when a secret in it differs.
	 *
	 * @param mixed $now
	 * @param mixed $then
	 */
	public static function field( string $key, $now, $then, ?string $label = null, array $aliases = array() ): string {
		$seen  = array( PostMeta::withhold_secrets( $now, $key, $aliases ), PostMeta::withhold_secrets( $then, $key, $aliases ) );
		$texts = array_map( array( GlobalStyles::class, 'whole' ), $seen );
		if ( ! in_array( null, $texts, true ) && Write::exact( self::hidden_parts( $now, $seen[0] ) ) !== Write::exact( self::hidden_parts( $then, $seen[1] ) ) ) {
			$texts[1] .= "\n" . __( 'Changes in a part that is hidden here', 'site-switchboard' );
		}
		return ChangeText::section( $label ?? $key, $texts[0], $texts[1] );
	}

	/**
	 * What withhold_secrets() took out of a value, each part in its place.
	 *
	 * @param mixed $value
	 * @param mixed $seen The value after withhold_secrets().
	 * @return array<int|string,mixed>
	 */
	private static function hidden_parts( $value, $seen ): array {
		$value = $value instanceof \JsonSerializable ? $value->jsonSerialize() : $value;
		$seen  = $seen instanceof \JsonSerializable ? $seen->jsonSerialize() : $seen;
		$value = is_object( $value ) ? get_object_vars( $value ) : $value;
		$seen  = is_object( $seen ) ? get_object_vars( $seen ) : $seen;
		if ( ! is_array( $value ) || ! is_array( $seen ) ) {
			return $value === $seen ? array() : array( $value );
		}
		$parts = array();
		foreach ( $value as $key => $item ) {
			$parts[ $key ] = self::hidden_parts( $item, $seen[ $key ] ?? null );
		}
		return array_filter( $parts );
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
			$sections[] = self::field( $key, self::one_or_all( (array) get_post_meta( $post->ID, $key, false ) ), $value );
		}
		return $sections;
	}

	public static function status_name( string $status ): string {
		$object = get_post_status_object( $status );
		return $object ? (string) $object->label : $status;
	}
}
