<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Packs\Bundled\Elementor;

defined( 'ABSPATH' ) || exit;

final class Revisions {

	public static function register(): void {
		$post_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		Support::register(
			'list-revisions',
			array(
				'label'       => __( 'List revisions', 'site-switchboard' ),
				'description' => __( 'List the saved revisions of a post or page, newest first, with each revision ID, date, author and title. Autosaves are marked. Use restore-revision to put one back.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => $post_id,
					'limit'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
					),
					'page'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'list_revisions' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'restore-revision',
			array(
				'label'       => __( 'Restore revision', 'site-switchboard' ),
				'description' => __( 'Put the title, content and excerpt of a post back to what a revision held. On a page built with Elementor, its design goes back too. Get the revision ID from list-revisions. Pass expected (the version from get-post) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'     => $post_id,
					'revision_id' => $post_id,
				),
				'required'    => array( 'post_id', 'revision_id' ),
				'exec'        => array( __CLASS__, 'restore' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_revisions( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		list( $limit, $page ) = Support::paging( $input );

		$all   = array_values( wp_get_post_revisions( $post->ID, array( 'order' => 'DESC' ) ) );
		$items = array();
		foreach ( array_slice( $all, ( $page - 1 ) * $limit, $limit ) as $revision ) {
			$author  = get_userdata( (int) $revision->post_author );
			$items[] = array(
				'id'         => $revision->ID,
				'date'       => $revision->post_modified_gmt,
				'author'     => (int) $revision->post_author,
				'author_name' => $author ? $author->display_name : '',
				'title'      => $revision->post_title,
				'autosave'   => wp_is_post_autosave( $revision ) > 0,
				'characters' => mb_strlen( $revision->post_content ),
			);
		}
		return array_merge( array( 'post_id' => $post->ID ), Support::page_result( Redact::personal( $items ), count( $all ), $limit, $page ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function restore( $input = null ) {
		$input = Support::arr( $input );
		$found = self::find( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $post, $revision ) = $found;
		if ( ! current_user_can( 'edit_post', $revision->ID ) ) {
			return Support::error( 'revision_forbidden', __( 'You cannot restore this revision.', 'site-switchboard' ), 403 );
		}

		$type = Elementor::revision_type( $post->ID, $revision->ID );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$plan = Write::post_plan(
			$input,
			static function ( \WP_Post $post ) use ( $revision, $type ) {
				$restored = wp_restore_post_revision( $revision->ID );
				if ( ! $restored || is_wp_error( $restored ) ) {
					return Support::error( 'restore_failed', __( 'The revision could not be restored.', 'site-switchboard' ), 500 );
				}
				Elementor::revision_restored( $post->ID, $type );
				return array( 'revision_id' => $revision->ID );
			}
		);
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		return Write::run(
			array_merge(
				$plan,
				array(
					'ability'        => 'restore-revision',
					'type'           => $type,
					'input'          => $input,
					'destructive'    => UpdatePost::is_destructive( $post, array() ),
					'always_approve' => Elementor::KIT_TYPE === $type,
				)
			)
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{0:\WP_Post,1:\WP_Post}|\WP_Error The post and its revision.
	 */
	private static function find( array $input ) {
		$revision = get_post( (int) ( $input['revision_id'] ?? 0 ) );
		if ( ! $revision instanceof \WP_Post || 'revision' !== $revision->post_type || (int) ( $input['post_id'] ?? 0 ) !== (int) $revision->post_parent ) {
			return Support::not_found( 'revision of that post' );
		}
		$post = Posts::allowed_post( (int) $input['post_id'] );
		return null === $post ? Support::not_found( 'post' ) : array( $post, $revision );
	}

	/**
	 * What an approval to restore a revision is bound to: everything on the
	 * post that a restore overwrites, and what the revision holds. An
	 * autosave is updated in place, so its id alone says little.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function state( array $input ): string {
		$found = self::find( $input );
		if ( is_wp_error( $found ) ) {
			return '';
		}
		list( $post, $revision ) = $found;

		$kept = array( $revision->ID, $revision->post_modified_gmt );
		// Three of them by default. Another plugin can have WordPress keep the others too.
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered', 'post_password', 'post_mime_type', 'comment_status', 'ping_status', 'menu_order' ) as $field ) {
			$kept[ $field ] = array( $post->$field, $revision->$field );
		}
		$meta = wp_post_revision_meta_keys( $post->post_type );
		foreach ( $meta as $key ) {
			$kept['meta'][ $key ] = get_post_meta( $revision->ID, $key );
		}
		$touched = array_fill_keys( array( 'title', 'content', 'excerpt' ), true ) + array( 'meta' => array_fill_keys( $meta, true ) );
		return Write::hash( array( Write::post_version( $post->ID, $touched ), $kept, Elementor::revision_state( $post->ID, $revision->ID ) ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( array $input ): ?array {
		$found = self::find( $input );
		return is_wp_error( $found ) ? null : Elementor::preview_revision( $found[0], $found[1] );
	}
}
