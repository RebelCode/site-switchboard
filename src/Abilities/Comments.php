<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;

defined( 'ABSPATH' ) || exit;

final class Comments {

	private const DEFAULT_FIELDS = array( 'id', 'post_id', 'author', 'status', 'date', 'excerpt' );

	public static function register(): void {
		Support::register(
			'list-comments',
			array(
				'label'       => __( 'List comments', 'site-switchboard' ),
				'description' => __( 'List comments. Returns id, post_id, author, status, date and an excerpt by default; pass fields for content, parent, author_url (author_email needs the list_users capability).', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => Support::with_list_props(
					array(
						'status'  => array(
							'type' => 'string',
							'enum' => array( 'all', 'approve', 'hold', 'spam', 'trash' ),
						),
						'post_id' => array( 'type' => 'integer' ),
						'search'  => array( 'type' => 'string' ),
					)
				),
				'exec'        => array( __CLASS__, 'list_comments' ),
				'perm'        => static function (): bool {
					return current_user_can( 'moderate_comments' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'moderate-comment',
			array(
				'label'       => __( 'Moderate comment', 'site-switchboard' ),
				'description' => __( 'Approve a comment, put it on hold, or mark it as spam or trash. Spam and trash are destructive and may wait for the site owner\'s approval. Pass expected (the version from list-comments with fields including version) to refuse the action if the comment changed since you read it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'comment_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'action'     => array(
						'type' => 'string',
						'enum' => array( 'approve', 'hold', 'spam', 'trash' ),
					),
				),
				'required'    => array( 'comment_id', 'action' ),
				'exec'        => array( __CLASS__, 'moderate' ),
				'perm'        => array( __CLASS__, 'can_moderate' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);

		Support::register(
			'update-comment',
			array(
				'label'       => __( 'Update comment', 'site-switchboard' ),
				'description' => __( 'Edit a comment\'s text, author name or author URL, and optionally its status (approve, hold, spam, trash). Only the fields you pass change. Spam and trash are destructive and may wait for the site owner\'s approval. Pass expected (the version from list-comments with fields including version) to refuse the edit if the comment changed since you read it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'comment_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'content'    => array( 'type' => 'string' ),
					'author'     => array( 'type' => 'string' ),
					'author_url' => array( 'type' => 'string' ),
					'status'     => array(
						'type' => 'string',
						'enum' => array( 'approve', 'hold', 'spam', 'trash' ),
					),
				),
				'required'    => array( 'comment_id' ),
				'exec'        => array( __CLASS__, 'update' ),
				'perm'        => array( __CLASS__, 'can_moderate' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * Order notes belong to the WooCommerce pack, which adds and undoes them
	 * through the order API.
	 *
	 * @param \WP_Comment|array|null $comment
	 */
	private static function reachable( $comment ): ?\WP_Comment {
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}
		$parent = get_post_type( (int) $comment->comment_post_ID );
		if ( 'order_note' === $comment->comment_type || ( is_string( $parent ) && Posts::is_order_type( $parent ) ) ) {
			return null;
		}
		return $comment;
	}

	/**
	 * @param mixed $input
	 */
	public static function can_moderate( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['comment_id'] ?? 0 );
		return $id > 0 && get_comment( $id ) ? null !== self::reachable( get_comment( $id ) ) && current_user_can( 'edit_comment', $id ) : current_user_can( 'moderate_comments' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_Comment $comment, ?array $fields ): array {
		$status = array(
			'1'     => 'approve',
			'0'     => 'hold',
			'spam'  => 'spam',
			'trash' => 'trash',
		);
		$all    = array(
			'id'         => (int) $comment->comment_ID,
			'post_id'    => (int) $comment->comment_post_ID,
			'author'     => $comment->comment_author,
			'status'     => $status[ $comment->comment_approved ] ?? $comment->comment_approved,
			'date'       => $comment->comment_date_gmt,
			'excerpt'    => wp_trim_words( Support::text( $comment->comment_content ), 30 ),
			'content'    => $comment->comment_content,
			'parent'     => (int) $comment->comment_parent,
			'author_url' => $comment->comment_author_url,
			'version'    => self::version( (int) $comment->comment_ID ),
		);
		if ( current_user_can( 'list_users' ) ) {
			$all['author_email'] = $comment->comment_author_email;
		}
		return Redact::personal( array_intersect_key( $all, array_flip( $fields ?: self::DEFAULT_FIELDS ) ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_comments( $input = null ): array {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'status' => $input['status'] ?? 'all',
			'number' => $limit,
			'offset' => ( $page - 1 ) * $limit,
		);
		if ( ! empty( $input['post_id'] ) ) {
			$args['post_id'] = (int) $input['post_id'];
		}
		$content_only = null;
		$search       = sanitize_text_field( (string) ( $input['search'] ?? '' ) );
		if ( '' !== $search ) {
			if ( Redact::shares_contact_details() ) {
				$args['search'] = $search;
			} else {
				$args['cache_domain'] = 'site_switchboard_content_' . md5( $search );
				$content_only                 = static function ( array $clauses ) use ( $search ): array {
					global $wpdb;
					$like               = $wpdb->prepare( 'comment_content LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
					$clauses['where'] = '' === trim( (string) $clauses['where'] ) ? $like : $clauses['where'] . ' AND ' . $like;
					return $clauses;
				};
				add_filter( 'comments_clauses', $content_only );
			}
		}
		$total  = (int) get_comments(
			array_merge(
				$args,
				array(
					'count'  => true,
					'number' => 0,
					'offset' => 0,
				)
			)
		);
		$fields = Support::fields( $input );
		$items  = array();
		$comments = get_comments( $args );
		if ( null !== $content_only ) {
			remove_filter( 'comments_clauses', $content_only );
		}
		foreach ( $comments as $comment ) {
			$items[] = self::row( $comment, $fields );
		}
		return Support::page_result( $items, $total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function moderate( $input = null ) {
		$input   = Support::arr( $input );
		$id      = (int) ( $input['comment_id'] ?? 0 );
		$comment = self::reachable( get_comment( $id ) );
		if ( null === $comment ) {
			return Support::not_found( 'comment' );
		}
		$action = (string) $input['action'];
		if ( self::row( $comment, array( 'status' ) )['status'] === $action ) {
			return array_merge( self::row( $comment, null ), array( 'change_id' => null ) );
		}
		return Write::run(
			array(
				'ability'     => 'moderate-comment',
				'type'        => 'comment',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => in_array( $action, array( 'spam', 'trash' ), true ) || self::publishes( $comment, $action ),
				'snapshot'    => static function () use ( $id ) {
					return self::snapshot( $id );
				},
				'version'     => static function () use ( $id ) {
					return self::version( $id );
				},
				'mutate'      => static function () use ( $id, $action ) {
					return wp_set_comment_status( $id, $action ) ? self::row( get_comment( $id ), null ) : Support::error( 'moderate_failed', __( 'The comment status could not be changed.', 'site-switchboard' ), 500 );
				},
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input   = Support::arr( $input );
		$id      = (int) ( $input['comment_id'] ?? 0 );
		$comment = self::reachable( get_comment( $id ) );
		if ( null === $comment ) {
			return Support::not_found( 'comment' );
		}

		$fields = array();
		foreach ( array(
			'content'    => 'comment_content',
			'author'     => 'comment_author',
			'author_url' => 'comment_author_url',
		) as $key => $column ) {
			if ( array_key_exists( $key, $input ) ) {
				$fields[ $column ] = 'author_url' === $key ? esc_url_raw( (string) $input[ $key ] ) : (string) $input[ $key ];
			}
		}
		if ( isset( $fields['comment_author'] ) && $fields['comment_author'] !== $comment->comment_author && Redact::personal( array( 'author' => $comment->comment_author ) )['author'] === $fields['comment_author'] ) {
			unset( $fields['comment_author'] );
		}
		$status = isset( $input['status'] ) ? (string) $input['status'] : '';
		if ( ! $fields && '' === $status ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one of content, author, author_url or status.', 'site-switchboard' ) );
		}
		if ( isset( $fields['comment_content'] ) && '' === trim( $fields['comment_content'] ) ) {
			return Support::error( 'empty_content', __( 'A comment cannot be empty.', 'site-switchboard' ) );
		}

		return Write::run(
			array(
				'ability'     => 'update-comment',
				'type'        => 'comment',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => ( in_array( $status, array( 'spam', 'trash' ), true ) && self::row( $comment, array( 'status' ) )['status'] !== $status ) || self::publishes( $comment, $status ),
				'snapshot'    => static function () use ( $id ) {
					return self::snapshot( $id );
				},
				'version'     => static function () use ( $id ) {
					return self::version( $id );
				},
				'mutate'      => static function () use ( $id, $fields, $status ) {
					if ( $fields ) {
						$updated = wp_update_comment( wp_slash( array_merge( array( 'comment_ID' => $id ), $fields ) ), true );
						if ( is_wp_error( $updated ) ) {
							return $updated;
						}
					}
					if ( '' !== $status && self::row( get_comment( $id ), array( 'status' ) )['status'] !== $status && ! wp_set_comment_status( $id, $status ) ) {
						return Support::error( 'moderate_failed', __( 'The comment status could not be changed.', 'site-switchboard' ), 500 );
					}
					return self::row( get_comment( $id ), null );
				},
			)
		);
	}

	private static function publishes( \WP_Comment $comment, string $status ): bool {
		return 'approve' === $status && '1' !== (string) $comment->comment_approved && ApprovalMode::published_edits_need_approval();
	}

	public static function version( int $id ): string {
		$comment = get_comment( $id );
		return $comment instanceof \WP_Comment ? Write::hash( array_values( (array) self::snapshot( $id ) + array( $comment->comment_date_gmt ) ) ) : '';
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function snapshot( int $id ): ?array {
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}
		return array(
			'comment_approved'   => $comment->comment_approved,
			'comment_content'    => $comment->comment_content,
			'comment_author'     => $comment->comment_author,
			'comment_author_url' => $comment->comment_author_url,
		);
	}
}
