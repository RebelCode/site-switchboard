<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Posts {

	public const PUBLISHING = array( 'publish', 'private', 'future' );

	private const DEFAULT_FIELDS = array( 'id', 'title', 'status', 'date', 'link' );

	public static function register(): void {
		$type = array(
			'type'        => 'string',
			'description' => __( 'Post type slug. Default "post"; use "page" for pages or any custom post type that shows in the dashboard.', 'site-switchboard' ),
		);

		Support::register(
			'list-posts',
			array(
				'label'       => __( 'List posts', 'site-switchboard' ),
				'description' => __( 'List posts, pages or any public post type. Returns id, title, status, date and link by default; pass fields for more (slug, excerpt, content, author, modified, version, parent, meta, terms).', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => Support::with_list_props(
					array(
						'post_type' => $type,
						'status'    => array(
							'type' => 'string',
							'enum' => array( 'any', 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
						),
						'search'    => array( 'type' => 'string' ),
						'author'    => array( 'type' => 'integer' ),
						'orderby'   => array(
							'type' => 'string',
							'enum' => array( 'date', 'modified', 'title', 'id' ),
						),
						'order'     => array(
							'type' => 'string',
							'enum' => array( 'asc', 'desc' ),
						),
					)
				),
				'exec'        => array( __CLASS__, 'list_posts' ),
				'perm'        => array( __CLASS__, 'can_list' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'get-post',
			array(
				'label'       => __( 'Get post', 'site-switchboard' ),
				'description' => __( 'Get one post or page by ID. Returns the compact fields plus content and version unless you pass fields. Pass the version back as expected when you update the post.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'fields'  => Support::list_props()['fields'],
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'get_post' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'create-post',
			array(
				'label'       => __( 'Create post', 'site-switchboard' ),
				'description' => __( 'Create a post or page. It is saved as a draft unless you pass status explicitly. Publishing is a destructive action and may wait for the site owner\'s approval.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_type' => $type,
					'title'     => array( 'type' => 'string' ),
					'content'   => array( 'type' => 'string' ),
					'excerpt'   => array( 'type' => 'string' ),
					'slug'      => array( 'type' => 'string' ),
					'parent'    => array( 'type' => 'integer' ),
					'status'    => array(
						'type'        => 'string',
						'enum'        => array( 'draft', 'pending', 'private', 'publish' ),
						'description' => __( 'Defaults to draft.', 'site-switchboard' ),
					),
					'meta'      => array( 'type' => 'object' ),
					'terms'     => array(
						'type'        => 'object',
						'description' => __( 'Taxonomy slug mapped to a list of term IDs.', 'site-switchboard' ),
					),
				),
				'exec'        => array( __CLASS__, 'create_post' ),
				'perm'        => array( __CLASS__, 'can_create' ),
				'destructive' => true,
			)
		);

		Support::register(
			'trash-post',
			array(
				'label'       => __( 'Trash post', 'site-switchboard' ),
				'description' => __( 'Move a post or page to the trash. It can be brought back with restore-post.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'post_type' => $type,
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'trash_post' ),
				'perm'        => array( __CLASS__, 'can_delete' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);

		Support::register(
			'restore-post',
			array(
				'label'       => __( 'Restore post', 'site-switchboard' ),
				'description' => __( 'Bring a trashed post or page back. WordPress restores it as a draft.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'post_type' => $type,
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'restore_post' ),
				'perm'        => array( __CLASS__, 'can_delete' ),
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return string|\WP_Error
	 */
	public static function post_type( array $input ) {
		$slug = isset( $input['post_type'] ) ? sanitize_key( (string) $input['post_type'] ) : 'post';
		if ( ! post_type_exists( $slug ) || ! self::type_allowed( $slug ) ) {
			return Support::error( 'bad_post_type', __( 'That post type is not available.', 'site-switchboard' ) );
		}
		return $slug;
	}

	/**
	 * Agents only reach post types an admin can see in the dashboard. Types
	 * without a UI hold internal records, such as privacy requests, and types
	 * that are neither public nor in the REST API often hold form entries or
	 * other private records, so they need the site owner's opt-in.
	 */
	public static function type_allowed( string $type ): bool {
		if ( in_array( $type, array( 'attachment', 'user_request' ), true ) ) {
			return false;
		}
		if ( self::is_order_type( $type ) ) {
			return false;
		}
		$object = get_post_type_object( $type );
		if ( ! $object instanceof \WP_Post_Type || ! $object->show_ui ) {
			return false;
		}
		if ( $object->public || $object->show_in_rest || PostMeta::katina_type( $type ) ) {
			return true;
		}
		/**
		 * Post types that are neither public nor shown in the REST API which
		 * agents may still read and edit.
		 *
		 * @param array<int,string> $types
		 */
		return in_array( $type, (array) apply_filters( 'site_switchboard_private_post_types', array() ), true );
	}

	/**
	 * Orders can live in their own tables, so they are only reachable through
	 * the WooCommerce pack, which uses the order CRUD layer.
	 */
	public static function is_order_type( string $type ): bool {
		$types = array( 'shop_order', 'shop_order_refund', 'shop_order_placehold' );
		if ( function_exists( 'wc_get_order_types' ) ) {
			$types = array_merge( $types, wc_get_order_types() );
		}
		return in_array( $type, $types, true );
	}

	/**
	 * The post with this ID, when agents may work on its type.
	 */
	public static function allowed_post( int $post_id ): ?\WP_Post {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post && self::type_allowed( $post->post_type ) ? $post : null;
	}

	/**
	 * @param mixed $input
	 */
	public static function can_list( $input = null ): bool {
		$type = self::post_type( Support::arr( $input ) );
		return is_string( $type ) && current_user_can( get_post_type_object( $type )->cap->edit_posts );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['post_id'] ?? 0 );
		if ( $id > 0 && get_post( $id ) ) {
			return null !== self::allowed_post( $id ) && current_user_can( 'edit_post', $id );
		}
		return current_user_can( 'edit_posts' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_delete( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['post_id'] ?? 0 );
		if ( $id > 0 && get_post( $id ) ) {
			return null !== self::allowed_post( $id ) && current_user_can( 'delete_post', $id );
		}
		return current_user_can( 'delete_posts' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_create( $input = null ): bool {
		$input = Support::arr( $input );
		$type  = self::post_type( $input );
		if ( ! is_string( $type ) ) {
			return false;
		}
		$caps = get_post_type_object( $type )->cap;
		if ( ! current_user_can( $caps->create_posts ) ) {
			return false;
		}
		return ! in_array( $input['status'] ?? 'draft', self::PUBLISHING, true ) || current_user_can( $caps->publish_posts );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_Post $post, ?array $fields ): array {
		$fields = $fields ?: self::DEFAULT_FIELDS;
		$row    = array();
		foreach ( $fields as $field ) {
			switch ( $field ) {
				case 'id':
					$row['id'] = $post->ID;
					break;
				case 'title':
					$row['title'] = $post->post_title;
					break;
				case 'status':
					$row['status'] = $post->post_status;
					break;
				case 'date':
					$row['date'] = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;
					break;
				case 'link':
					$row['link'] = (string) get_permalink( $post );
					break;
				case 'type':
					$row['type'] = $post->post_type;
					break;
				case 'slug':
					$row['slug'] = $post->post_name;
					break;
				case 'excerpt':
					$row['excerpt'] = $post->post_excerpt;
					break;
				case 'content':
					$row['content'] = Redact::personal( $post->post_content, array(), true );
					break;
				case 'author':
					$row['author'] = (int) $post->post_author;
					break;
				case 'modified':
					$row['modified'] = $post->post_modified_gmt;
					break;
				case 'version':
					$row['version'] = Write::post_version( $post->ID );
					break;
				case 'parent':
					$row['parent'] = (int) $post->post_parent;
					break;
				case 'menu_order':
					$row['menu_order'] = (int) $post->menu_order;
					break;
				case 'meta':
					$row['meta'] = (object) Redact::personal( self::public_meta( $post->ID ), array(), true );
					break;
				case 'terms':
					$terms = array();
					foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy => $tax ) {
						if ( ! Terms::taxonomy_allowed( $tax ) ) {
							continue;
						}
						$ids = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
						if ( ! is_wp_error( $ids ) && $ids ) {
							$terms[ $taxonomy ] = array_map( 'intval', $ids );
						}
					}
					$row['terms'] = (object) $terms;
					break;
			}
		}
		return $row;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function public_meta( int $post_id ): array {
		$out = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( ! is_protected_meta( $key, 'post' ) && ! PostMeta::looks_secret( (string) $key ) ) {
				$value       = count( $values ) > 1 ? array_map( 'maybe_unserialize', $values ) : maybe_unserialize( $values[0] );
				$out[ $key ] = PostMeta::withhold_secrets( $value, (string) $key );
			}
		}
		return $out;
	}

	/**
	 * Limits a post query to the posts the current user can edit, so totals
	 * never count posts the user can't see. Mirrors map_meta_cap for
	 * edit_post: others' posts need edit_others_posts, published and
	 * scheduled ones edit_published_posts, private ones edit_private_posts.
	 *
	 * @param array<int,string> $types
	 */
	public static function editable_where( array $types ): string {
		global $wpdb;
		$user    = get_current_user_id();
		$clauses = array();
		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			// Without map_meta_cap a type has no per-post capabilities, so nobody's right to edit one can be checked. Elementor's floating buttons are one.
			if ( ! $object instanceof \WP_Post_Type || ! isset( $object->cap->edit_published_posts ) || ! current_user_can( $object->cap->edit_posts ) ) {
				continue;
			}
			$hidden = current_user_can( $object->cap->edit_published_posts ) ? array() : array( 'publish', 'future' );
			$own    = $wpdb->prepare( "{$wpdb->posts}.post_author = %d", $user );
			if ( current_user_can( $object->cap->edit_others_posts ) ) {
				$others = current_user_can( $object->cap->edit_private_posts ) ? $hidden : array_merge( $hidden, array( 'private' ) );
				$own    = $wpdb->prepare( "{$wpdb->posts}.post_author <> %d", $user ) . self::status_clause( $others ) . ' OR (' . $own . ')';
			}
			$clauses[] = $wpdb->prepare( "({$wpdb->posts}.post_type = %s", $type ) . self::status_clause( $hidden ) . ' AND (' . $own . '))';
		}
		return $clauses ? ' AND (' . implode( ' OR ', $clauses ) . ')' : ' AND 1 = 0';
	}

	/**
	 * @param array<int,string> $statuses
	 */
	private static function status_clause( array $statuses ): string {
		global $wpdb;
		if ( ! $statuses ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->prepare( " AND {$wpdb->posts}.post_status NOT IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')', $statuses );
	}

	/**
	 * Runs a WP_Query limited to the posts the current user can edit.
	 *
	 * @param array<string,mixed> $args
	 */
	public static function editable_query( array $args ): \WP_Query {
		$where = self::editable_where( array_values( (array) $args['post_type'] ) );
		$limit = static function ( $sql ) use ( $where ) {
			return $sql . $where;
		};
		add_filter( 'posts_where', $limit );
		try {
			return new \WP_Query( array_merge( $args, array( 'suppress_filters' => false ) ) );
		} finally {
			remove_filter( 'posts_where', $limit );
		}
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_posts( $input = null ) {
		$input = Support::arr( $input );
		$type  = self::post_type( $input );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		list( $limit, $page ) = Support::paging( $input );
		$orderby              = sanitize_key( (string) ( $input['orderby'] ?? 'date' ) );
		$args                 = array(
			'post_type'      => $type,
			'post_status'    => $input['status'] ?? 'any',
			'posts_per_page' => $limit,
			'paged'          => $page,
			'orderby'        => 'id' === $orderby ? 'ID' : $orderby,
			'order'          => strtoupper( sanitize_key( (string) ( $input['order'] ?? 'desc' ) ) ),
		);
		if ( ! empty( $input['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $input['search'] );
		}
		if ( ! empty( $input['author'] ) ) {
			$args['author'] = (int) $input['author'];
		}
		$query  = self::editable_query( $args );
		$fields = Support::fields( $input );
		$items  = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = self::row( $post, $fields );
			}
		}
		return Support::page_result( $items, (int) $query->found_posts, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_post( $input = null ) {
		$input = Support::arr( $input );
		$post  = self::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		return self::row( $post, Support::fields( $input ) ?: array_merge( self::DEFAULT_FIELDS, array( 'type', 'content', 'version' ) ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_post( $input = null ) {
		$input  = Support::arr( $input );
		$type   = self::post_type( $input );
		$status = (string) ( $input['status'] ?? 'draft' );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$denied = Write::guard( Registry::PREFIX . 'create-post', $input, in_array( $status, self::PUBLISHING, true ) );
		if ( $denied ) {
			return $denied;
		}

		$postarr = array(
			'post_type'    => $type,
			'post_status'  => $status,
			'post_title'   => (string) ( $input['title'] ?? '' ),
			'post_content' => (string) ( $input['content'] ?? '' ),
			'post_excerpt' => (string) ( $input['excerpt'] ?? '' ),
			'post_name'    => (string) ( $input['slug'] ?? '' ),
			'post_parent'  => (int) ( $input['parent'] ?? 0 ),
			'post_author'  => get_current_user_id(),
		);
		$made    = Write::create(
			Registry::PREFIX . 'create-post',
			'post',
			$type,
			array( Journal::class, 'snapshot_post' ),
			static function () use ( $postarr, $input ) {
				$id = wp_insert_post( wp_slash( $postarr ), true );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$plan  = Write::prepare_extras( get_post( $id ), $input );
				$extra = is_wp_error( $plan ) ? $plan : Write::apply_extras( $id, $plan );
				if ( $extra ) {
					wp_delete_post( $id, true );
					return $extra;
				}
				return $id;
			}
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		return array_merge( self::row( get_post( $made['id'] ), null ), array( 'change_id' => $made['change_id'] ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return \WP_Post|\WP_Error
	 */
	private static function target( array $input ) {
		$post = self::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		if ( isset( $input['post_type'] ) && sanitize_key( (string) $input['post_type'] ) !== $post->post_type ) {
			return Support::error( 'wrong_post_type', __( 'That post is a different post type.', 'site-switchboard' ) );
		}
		return $post;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function trash_post( $input = null ) {
		$input = Support::arr( $input );
		$post  = self::target( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return Support::error( 'already_trashed', __( 'That post is already in the trash.', 'site-switchboard' ), 409 );
		}
		if ( ! EMPTY_TRASH_DAYS ) {
			return Support::error( 'trash_off', __( 'The Trash is turned off on this site, so this would delete the post for good. Nothing was changed.', 'site-switchboard' ), 409 );
		}
		return self::move( $post, 'trash-post', $input, true, 'wp_trash_post', 'trash_failed', __( 'The post could not be trashed.', 'site-switchboard' ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function restore_post( $input = null ) {
		$input = Support::arr( $input );
		$post  = self::target( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' !== $post->post_status ) {
			return Support::error( 'not_trashed', __( 'That post is not in the trash.', 'site-switchboard' ), 409 );
		}
		// WooCommerce, for one, gives a post the status it had before the trash, which would publish it unasked.
		$restore = static function ( int $id ) {
			$draft = static function ( $status, $restored ) use ( $id ) {
				return (int) $restored === $id && 'attachment' !== get_post_type( $id ) ? 'draft' : $status;
			};
			add_filter( 'wp_untrash_post_status', $draft, PHP_INT_MAX, 2 );
			try {
				return wp_untrash_post( $id );
			} finally {
				remove_filter( 'wp_untrash_post_status', $draft, PHP_INT_MAX );
			}
		};
		return self::move( $post, 'restore-post', $input, false, $restore, 'restore_failed', __( 'The post could not be restored.', 'site-switchboard' ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function move( \WP_Post $post, string $ability, array $input, bool $destructive, callable $action, string $code, string $message ) {
		$id = $post->ID;
		return Write::run(
			array(
				'ability'     => $ability,
				'type'        => 'post',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => $destructive,
				'snapshot'    => static function () use ( $id ) {
					return Journal::snapshot_post( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::post_version( $id );
				},
				'mutate'      => static function () use ( $action, $id, $code, $message ) {
					return $action( $id ) ? self::row( get_post( $id ), null ) : Support::error( $code, $message, 500 );
				},
			)
		);
	}
}
