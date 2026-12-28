<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;

defined( 'ABSPATH' ) || exit;

final class UpdatePost {

	public const NAME = 'site-switchboard/update-post';

	private const FIELD_MAP = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'status'  => 'post_status',
		'slug'    => 'post_name',
	);

	public static function register(): void {
		Support::register(
			'update-post',
			array(
				'label'       => __( 'Update post', 'site-switchboard' ),
				'description' => __( 'Change the title, content, excerpt, status or slug of an existing post or page. Only the fields you pass are changed; everything else, including meta and terms, stays as it is. Use term_changes and meta_changes to add or remove list items without replacing the rest. Pass expected (the version from get-post) so the change is refused if someone edited the post since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'         => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'ID of the post or page.', 'site-switchboard' ),
					),
					'title'           => array( 'type' => 'string' ),
					'content'         => array(
						'type'        => 'string',
						'description' => __( 'Full post content (block markup or HTML). Replaces the existing content; for a small edit use replace-in-post.', 'site-switchboard' ),
					),
					'excerpt'         => array( 'type' => 'string' ),
					'status'          => array(
						'type' => 'string',
						'enum' => array( 'draft', 'pending', 'private', 'publish' ),
					),
					'slug'            => array( 'type' => 'string' ),
					'meta'            => array(
						'type'        => 'object',
						'description' => __( 'Custom fields to set; a null value deletes the field. Other fields are left alone.', 'site-switchboard' ),
					),
					'meta_changes'    => Write::list_patch_schema( __( 'Custom fields that hold a list: field name mapped to {add, remove} or {set}.', 'site-switchboard' ) ),
					'terms'           => array(
						'type'        => 'object',
						'description' => __( 'Taxonomy slug mapped to a list of term IDs. Replaces the post\'s terms in that taxonomy; to keep the current ones use term_changes.', 'site-switchboard' ),
					),
					'term_changes'    => Write::list_patch_schema( __( 'Taxonomy slug mapped to {add, remove} or {set}, each a list of term IDs.', 'site-switchboard' ) ),
					'confirm_replace' => Write::confirm_replace_schema(),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'execute' ),
				'perm'        => array( __CLASS__, 'permission' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
				'output'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'             => array( 'type' => 'integer' ),
						'title'          => array( 'type' => 'string' ),
						'status'         => array( 'type' => 'string' ),
						'link'           => array( 'type' => 'string' ),
						'modified'       => array( 'type' => 'string' ),
						'version'        => array( 'type' => 'string' ),
						'changed_fields' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'change_id'      => array( 'type' => 'integer' ),
					),
				),
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function permission( $input = null ): bool {
		$post_id = is_array( $input ) ? (int) ( $input['post_id'] ?? 0 ) : 0;
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return current_user_can( 'edit_posts' );
		}
		if ( null === Posts::allowed_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		if ( isset( $input['status'] ) && in_array( $input['status'], Posts::PUBLISHING, true ) ) {
			return current_user_can( 'publish_post', $post_id );
		}
		return true;
	}

	/**
	 * Any change to a live post is destructive: it overwrites what visitors
	 * see, or takes it down. Edits to drafts are not.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function is_destructive( \WP_Post $post, array $input, ?array $plan = null ): bool {
		if ( ! empty( $plan['destructive'] ) || Patterns::is_in_use( $post ) ) {
			return true;
		}
		$new  = (string) ( $input['status'] ?? $post->post_status );
		$live = Posts::PUBLISHING;
		if ( $new !== $post->post_status && ( in_array( $new, $live, true ) || in_array( $post->post_status, $live, true ) ) ) {
			return true;
		}
		return ApprovalMode::published_edits_need_approval() && ( in_array( $post->post_status, $live, true ) || in_array( $new, $live, true ) );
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

		$postarr = array( 'ID' => $post->ID );
		foreach ( self::FIELD_MAP as $key => $field ) {
			if ( array_key_exists( $key, $input ) ) {
				$postarr[ $field ] = (string) $input[ $key ];
				if ( Redact::adds_masked( $postarr[ $field ], (string) $post->$field ) ) {
					return Redact::masked_write_error();
				}
			}
		}
		if ( 1 === count( $postarr ) && ! Write::has_extras( $input ) ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}
		$plan = Write::prepare_extras( $post, $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		return Write::post(
			'update-post',
			$input,
			self::is_destructive( $post, $input, $plan ),
			static function ( \WP_Post $post ) use ( $postarr, $plan ) {
				if ( count( $postarr ) > 1 ) {
					$result = wp_update_post( wp_slash( $postarr ), true );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				$error = Write::apply_extras( $post->ID, $plan );
				if ( $error ) {
					return $error;
				}
				$fresh = get_post( $post->ID );
				return array(
					'title'    => $fresh ? $fresh->post_title : '',
					'status'   => $fresh ? $fresh->post_status : '',
					'link'     => (string) get_permalink( $post->ID ),
					'modified' => $fresh ? $fresh->post_modified_gmt : '',
				);
			}
		);
	}
}
