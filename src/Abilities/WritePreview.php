<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The card for the writes whose input alone doesn't tell the person approving
 * what the site holds now or what visitors would get. An approval is bound to
 * what this returns (see StateVersion), so it must only read, and must give
 * the same answer for as long as nothing it shows has changed.
 */
final class WritePreview {

	private const TOOLS = array(
		'update-post'           => 'post',
		'replace-in-post'       => 'post',
		'create-post'           => 'new_post',
		'restore-post'          => 'untrash',
		'update-post-seo'       => 'seo',
		'update-acf-fields'     => 'acf',
		'moderate-comment'      => 'comment',
		'update-comment'        => 'comment',
		'add-menu-item'         => 'menu_item',
		'update-menu-item'      => 'menu_item',
		'delete-menu-item'      => 'menu_item',
		'create-menu'           => 'new_menu',
		'create-term'           => 'new_term',
		'update-term'           => 'term',
		'update-settings'       => 'settings',
		'update-media'          => 'media',
		'upload-media'          => 'upload',
		'upload-media-from-url' => 'upload',
		'create-upload-url'     => 'upload',
		'add-woo-order-note'    => 'order_note',
		'create-woo-product'    => 'new_product',
	);

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function build( string $ability, array $input ): ?array {
		$tool   = substr( $ability, strlen( Registry::PREFIX ) );
		$method = self::TOOLS[ $tool ] ?? null;
		return null === $method ? null : self::$method( $input, $tool );
	}

	/**
	 * @param array<int,array{0:string,1:string}> $facts
	 * @param array<int,string>                   $sections
	 * @return array<string,mixed>
	 */
	private static function card( string $kind, string $title, array $facts, array $sections = array() ): array {
		return array(
			'kind'  => $kind,
			'title' => $title,
			'facts' => $facts,
			'code'  => ChangeText::join( $sections ),
		);
	}

	/**
	 * A section for a value the call leaves as it is.
	 */
	private static function unchanged( string $name, string $text ): string {
		/* translators: %s: name of a field, such as Title */
		return ChangeText::kept( sprintf( __( '%s, unchanged', 'site-switchboard' ), $name ), $text );
	}

	private static function yes_no( bool $yes ): string {
		return $yes ? __( 'Yes', 'site-switchboard' ) : __( 'No', 'site-switchboard' );
	}

	private static function titled( string $title, int $id ): string {
		return ( '' === $title ? __( '(no title)', 'site-switchboard' ) : $title ) . ' (#' . $id . ')';
	}

	/**
	 * A post named by an id in the call, by title only when the connection could read it.
	 */
	private static function named_post( int $id ): string {
		$post = Posts::allowed_post( $id );
		return $post && current_user_can( 'read_post', $id ) ? self::titled( $post->post_title, $id ) : '#' . $id;
	}

	private static function type_name( string $type ): string {
		$object = get_post_type_object( $type );
		return $object ? (string) $object->labels->singular_name : $type;
	}

	/**
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function post_facts( \WP_Post $post ): array {
		return array(
			array( __( 'Title', 'site-switchboard' ), self::titled( $post->post_title, $post->ID ) ),
			array( __( 'Type', 'site-switchboard' ), self::type_name( $post->post_type ) ),
			array( __( 'Status', 'site-switchboard' ), PostPreview::status_name( $post->post_status ) ),
			array( __( 'Visible to visitors now', 'site-switchboard' ), PostPreview::visible( $post ) ),
		);
	}

	/**
	 * The whole text, for a change that shows it to visitors.
	 *
	 * @param array<string,string> $columns As they will be stored.
	 * @return array<int,string>
	 */
	private static function goes_live( array $columns ): array {
		$sections = array();
		foreach ( array(
			'post_title'   => __( 'Title that goes live', 'site-switchboard' ),
			'post_content' => __( 'Content that goes live', 'site-switchboard' ),
			'post_excerpt' => __( 'Excerpt that goes live', 'site-switchboard' ),
		) as $column => $name ) {
			if ( '' !== $columns[ $column ] ) {
				$sections[] = ChangeText::kept( $name, $columns[ $column ] );
			}
		}
		return $sections;
	}

	/**
	 * @param array<int,int> $ids
	 */
	private static function term_names( array $ids, string $taxonomy ): string {
		$names = array();
		foreach ( $ids as $id ) {
			$term    = get_term( (int) $id, $taxonomy );
			$names[] = $term instanceof \WP_Term ? $term->name : '#' . (int) $id;
		}
		sort( $names );
		return implode( "\n", $names );
	}

	private static function taxonomy_name( string $taxonomy ): string {
		$object = get_taxonomy( $taxonomy );
		return $object ? (string) $object->labels->name : $taxonomy;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function post( array $input, string $tool ): ?array {
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return null;
		}
		$after = array();
		if ( 'replace-in-post' === $tool ) {
			$after = ReplaceInPost::proposed( $post, $input );
		} else {
			foreach ( UpdatePost::FIELD_MAP as $key => $column ) {
				if ( array_key_exists( $key, $input ) ) {
					$after[ $column ] = (string) $input[ $key ];
				}
			}
		}
		$sections = array();
		foreach ( UpdatePost::FIELD_MAP as $name => $column ) {
			if ( ! isset( $after[ $column ] ) || $after[ $column ] === $post->$column ) {
				continue;
			}
			$sections[] = 'status' === $name
				? ChangeText::section( $name, PostPreview::status_name( $post->post_status ), PostPreview::status_name( $after[ $column ] ) )
				: ChangeText::section( $name, $post->$column, $after[ $column ] );
		}

		if ( 'update-post' === $tool ) {
			$plan = Write::prepare_extras( $post, $input );
			if ( is_wp_error( $plan ) ) {
				return null;
			}
			foreach ( $plan['meta'] + array_fill_keys( $plan['delete'], null ) as $key => $value ) {
				$key        = (string) $key;
				$sections[] = PostPreview::field( $key, PostPreview::one_or_all( (array) get_post_meta( $post->ID, $key, false ) ), $value, self::field_name( $key ) );
			}
			foreach ( $plan['terms'] as $taxonomy => $ids ) {
				$now        = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
				$sections[] = ChangeText::section( self::taxonomy_name( $taxonomy ), self::term_names( is_wp_error( $now ) ? array() : $now, $taxonomy ), self::term_names( $ids, $taxonomy ) );
			}
		}

		$title  = 'replace-in-post' === $tool ? __( 'Replace text in a post', 'site-switchboard' ) : __( 'Change a post', 'site-switchboard' );
		$facts  = self::post_facts( $post );
		$status = $after['post_status'] ?? $post->post_status;
		if ( in_array( $status, array( 'publish', 'future' ), true ) && 'publish' !== $post->post_status && is_post_type_viewable( $post->post_type ) ) {
			// wp_insert_post() holds back a date that is at least a minute ahead, and publishes the rest.
			$date     = (int) strtotime( $post->post_date_gmt . ' UTC' );
			$later    = $date - time() >= MINUTE_IN_SECONDS;
			if ( ! $later ) {
				$title = __( 'Publish a post, so visitors see it', 'site-switchboard' );
			} elseif ( 'future' !== $post->post_status ) {
				$title = __( 'Schedule a post, so visitors see it later', 'site-switchboard' );
			}
			$facts[]  = array(
				__( 'Goes live', 'site-switchboard' ),
				$later
					/* translators: %s: date and time */
					? sprintf( __( 'Yes, visitors can see it from %s.', 'site-switchboard' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $date ) )
					: __( 'Yes, visitors can see it as soon as the change is made.', 'site-switchboard' ),
			);
			$sections = array_merge(
				$sections,
				self::goes_live(
					$after + array(
						'post_title'   => $post->post_title,
						'post_content' => $post->post_content,
						'post_excerpt' => $post->post_excerpt,
					)
				)
			);
		}
		return self::card( 'write_post', $title, $facts, $sections );
	}

	private static function field_name( string $key ): string {
		/* translators: %s: name of a custom field */
		return sprintf( __( 'Custom field %s', 'site-switchboard' ), $key );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function new_post( array $input ): ?array {
		$type = Posts::post_type( $input );
		if ( is_wp_error( $type ) ) {
			return null;
		}
		if ( ! Write::takes_new( $input, new \WP_Post( (object) array( 'ID' => 0, 'post_type' => $type ) ) ) ) {
			return null;
		}
		$status   = (string) ( $input['status'] ?? 'draft' );
		$sections = array();
		foreach ( array( 'title', 'content', 'excerpt', 'slug' ) as $name ) {
			if ( '' !== (string) ( $input[ $name ] ?? '' ) ) {
				$sections[] = ChangeText::section( $name, null, (string) $input[ $name ] );
			}
		}
		foreach ( Support::arr( $input['meta'] ?? null ) as $key => $value ) {
			$sections[] = PostPreview::field( (string) $key, null, $value, self::field_name( (string) $key ) );
		}
		foreach ( Support::arr( $input['terms'] ?? null ) as $taxonomy => $ids ) {
			$sections[] = ChangeText::section( self::taxonomy_name( (string) $taxonomy ), null, self::term_names( (array) $ids, (string) $taxonomy ) );
		}
		$facts = array(
			array( __( 'Title', 'site-switchboard' ), '' === (string) ( $input['title'] ?? '' ) ? __( '(no title)', 'site-switchboard' ) : (string) $input['title'] ),
			array( __( 'Type', 'site-switchboard' ), self::type_name( $type ) ),
			array( __( 'Status', 'site-switchboard' ), PostPreview::status_name( $status ) ),
			array( __( 'Visible to visitors', 'site-switchboard' ), self::yes_no( 'publish' === $status && is_post_type_viewable( $type ) ) ),
		);
		if ( ! empty( $input['parent'] ) ) {
			$facts[] = array( __( 'Parent', 'site-switchboard' ), self::named_post( (int) $input['parent'] ) );
		}
		return self::card( 'write_post', __( 'Create a post', 'site-switchboard' ), $facts, $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function untrash( array $input ): ?array {
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return null;
		}
		return self::card(
			'post',
			__( 'Bring a post back from the Trash', 'site-switchboard' ),
			self::post_facts( $post ),
			array( ChangeText::section( 'status', PostPreview::status_name( $post->post_status ), PostPreview::status_name( 'draft' ) ) )
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function seo( array $input ): ?array {
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post || ! Seo::active() ) {
			return null;
		}
		$now   = Seo::get( array( 'post_id' => $post->ID ) );
		$names = array(
			'title'               => __( 'SEO title', 'site-switchboard' ),
			'description'         => __( 'Meta description', 'site-switchboard' ),
			'focus_keyword'       => __( 'Focus keyword', 'site-switchboard' ),
			'canonical'           => __( 'Canonical address', 'site-switchboard' ),
			'noindex'             => __( 'Hide from search engines', 'site-switchboard' ),
			'nofollow'            => __( 'Tell search engines not to follow links', 'site-switchboard' ),
			'og_title'            => __( 'Social title', 'site-switchboard' ),
			'og_description'      => __( 'Social description', 'site-switchboard' ),
			'twitter_title'       => __( 'X title', 'site-switchboard' ),
			'twitter_description' => __( 'X description', 'site-switchboard' ),
		);
		$sections = array();
		foreach ( array_intersect_key( $input, $now ) as $key => $value ) {
			if ( 'post_id' !== $key && is_scalar( $value ) ) {
				$sections[] = ChangeText::section(
					$names[ $key ] ?? $key,
					is_bool( $now[ $key ] ) ? self::yes_no( $now[ $key ] ) : (string) $now[ $key ],
					is_bool( $value ) ? self::yes_no( $value ) : (string) $value
				);
			}
		}
		if ( isset( $input['primary_term']['taxonomy'] ) ) {
			$taxonomy   = sanitize_key( (string) $input['primary_term']['taxonomy'] );
			$was        = (array) $now['primary_terms'];
			$sections[] = ChangeText::section(
				/* translators: %s: taxonomy name, such as Categories */
				sprintf( __( 'Primary one of %s', 'site-switchboard' ), self::taxonomy_name( $taxonomy ) ),
				self::term_names( array_filter( array( $was[ $taxonomy ] ?? 0 ) ), $taxonomy ),
				self::term_names( array_filter( array( (int) ( $input['primary_term']['term_id'] ?? 0 ) ) ), $taxonomy )
			);
		}
		return self::card( 'write_post', __( 'Change the search and social settings of a post', 'site-switchboard' ), self::post_facts( $post ), $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function acf( array $input ): ?array {
		$change = CustomFieldGroups::active() ? CustomFieldGroups::proposed( $input ) : null;
		if ( null === $change ) {
			return null;
		}
		list( $kind, $id, $fields ) = $change;
		if ( 'post' === $kind ) {
			$post = get_post( $id );
			if ( null === $post ) {
				return null;
			}
			$facts = self::post_facts( $post );
		} else {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return null;
			}
			$facts = self::term_facts( $term );
		}
		$sections = array();
		foreach ( $fields as $name => $values ) {
			$sections[] = PostPreview::field( (string) $name, $values[0], $values[1], self::field_name( (string) $name ), $values[2] );
		}
		return self::card( 'write_post', __( 'Change custom fields', 'site-switchboard' ), $facts, $sections );
	}

	private static function comment_status( string $status ): string {
		$names = array(
			'approve' => __( 'Approved', 'site-switchboard' ),
			'1'       => __( 'Approved', 'site-switchboard' ),
			'hold'    => __( 'Pending', 'site-switchboard' ),
			'0'       => __( 'Pending', 'site-switchboard' ),
			'spam'    => __( 'Spam', 'site-switchboard' ),
			'trash'   => __( 'Trash', 'site-switchboard' ),
		);
		return $names[ $status ] ?? $status;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function comment( array $input, string $tool ): ?array {
		$comment = get_comment( (int) ( $input['comment_id'] ?? 0 ) );
		if ( ! $comment instanceof \WP_Comment ) {
			return null;
		}
		$now    = self::comment_status( (string) $comment->comment_approved );
		$asked  = (string) ( $input[ 'moderate-comment' === $tool ? 'action' : 'status' ] ?? '' );
		$after  = '' === $asked ? $now : self::comment_status( $asked );
		$public = 'approve' === $asked && '1' !== (string) $comment->comment_approved;
		$post   = get_post( (int) $comment->comment_post_ID );
		$author = (array) Redact::personal( array( 'author' => $comment->comment_author ) );
		$facts  = array(
			array( __( 'Author', 'site-switchboard' ), (string) $author['author'] ),
			array( __( 'On', 'site-switchboard' ), $post ? self::named_post( $post->ID ) : __( '(no post)', 'site-switchboard' ) ),
			array( __( 'Status', 'site-switchboard' ), $now ),
			array( __( 'Status after', 'site-switchboard' ), $after ),
			array( __( 'Visible to visitors now', 'site-switchboard' ), self::yes_no( '1' === (string) $comment->comment_approved && null !== $post && is_post_publicly_viewable( $post ) ) ),
		);

		$sections = array();
		$text     = $comment->comment_content;
		foreach ( 'update-comment' === $tool ? array(
			'content'    => array( __( 'Comment text', 'site-switchboard' ), $comment->comment_content ),
			'author'     => array( __( 'Author name', 'site-switchboard' ), $comment->comment_author ),
			'author_url' => array( __( 'Author website', 'site-switchboard' ), $comment->comment_author_url ),
		) : array() as $key => $field ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$value = 'author_url' === $key ? esc_url_raw( (string) $input[ $key ] ) : (string) $input[ $key ];
			if ( $value !== $field[1] ) {
				$sections[] = ChangeText::section( $field[0], $field[1], $value );
				$text       = 'content' === $key ? $value : $text;
			}
		}
		if ( $public ) {
			$sections[] = ChangeText::kept( __( 'Text that goes live', 'site-switchboard' ), $text );
		} elseif ( $text === $comment->comment_content ) {
			$sections[] = self::unchanged( __( 'Comment text', 'site-switchboard' ), $text );
		}
		$title = $public ? __( 'Approve a comment, so visitors see it', 'site-switchboard' ) : __( 'Change a comment', 'site-switchboard' );
		return self::card( 'write_comment', $title, $facts, $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function menu_item( array $input, string $tool ): ?array {
		$item = null;
		if ( 'add-menu-item' === $tool ) {
			$menu_id = (int) ( $input['menu_id'] ?? 0 );
		} else {
			$id = (int) ( $input['menu_item_id'] ?? 0 );
			if ( ! is_nav_menu_item( $id ) ) {
				return null;
			}
			$ids     = wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) );
			$menu_id = is_wp_error( $ids ) || ! $ids ? 0 : (int) $ids[0];
			$item    = wp_setup_nav_menu_item( get_post( $id ) );
		}
		$menu = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
		if ( ! $menu ) {
			return null;
		}
		$labels = get_registered_nav_menus();
		$shown  = array();
		foreach ( get_nav_menu_locations() as $location => $shows ) {
			if ( (int) $shows === $menu_id && isset( $labels[ $location ] ) ) {
				$shown[] = $labels[ $location ];
			}
		}
		$facts = array(
			array( __( 'Menu', 'site-switchboard' ), $menu->name ),
			array( __( 'Where it is shown', 'site-switchboard' ), $shown ? implode( ', ', $shown ) : __( 'In none of the theme\'s menu locations. A block or widget can still show it.', 'site-switchboard' ) ),
		);

		$title = __( 'Title', 'site-switchboard' );
		$link  = __( 'Link', 'site-switchboard' );
		if ( 'delete-menu-item' === $tool ) {
			return self::card(
				'write_menu',
				__( 'Remove a link from a menu', 'site-switchboard' ),
				$facts,
				array(
					ChangeText::section( $title, (string) $item->title, null ),
					ChangeText::section( $link, (string) $item->url, null ),
				)
			);
		}

		$sections = array();
		if ( null === $item ) {
			list( $new_title, $new_url ) = self::new_link( $input );
			$sections[]                  = ChangeText::section( $title, null, $new_title );
			$sections[]                  = ChangeText::section( $link, null, $new_url );
		} else {
			$new_title  = (string) ( $input['title'] ?? $item->title );
			$new_url    = 'custom' === $item->type && isset( $input['url'] ) ? esc_url_raw( (string) $input['url'] ) : (string) $item->url;
			$sections[] = $new_title === (string) $item->title ? self::unchanged( $title, $new_title ) : ChangeText::section( $title, (string) $item->title, $new_title );
			$sections[] = $new_url === (string) $item->url ? self::unchanged( $link, $new_url ) : ChangeText::section( $link, (string) $item->url, $new_url );
		}
		$parent = static function ( int $id ): string {
			return $id > 0 && is_nav_menu_item( $id ) ? (string) wp_setup_nav_menu_item( get_post( $id ) )->title : __( '(top level)', 'site-switchboard' );
		};
		$tab    = static function ( string $target ): string {
			return '_blank' === $target ? __( 'A new tab', 'site-switchboard' ) : __( 'The same tab', 'site-switchboard' );
		};
		foreach ( array(
			'parent'      => array( __( 'Under', 'site-switchboard' ), $item ? $parent( (int) $item->menu_item_parent ) : null, $parent( (int) ( $input['parent'] ?? 0 ) ) ),
			'position'    => array( __( 'Position', 'site-switchboard' ), $item ? (string) $item->menu_order : null, (string) (int) ( $input['position'] ?? 0 ) ),
			'target'      => array( __( 'Opens in', 'site-switchboard' ), $item ? $tab( (string) $item->target ) : null, $tab( (string) ( $input['target'] ?? '' ) ) ),
			'description' => array( __( 'Description', 'site-switchboard' ), $item ? (string) $item->description : null, (string) ( $input['description'] ?? '' ) ),
		) as $key => $field ) {
			if ( isset( $input[ $key ] ) && $field[1] !== $field[2] ) {
				$sections[] = ChangeText::section( $field[0], $field[1], $field[2] );
			}
		}
		return self::card( 'write_menu', $item ? __( 'Change a link in a menu', 'site-switchboard' ) : __( 'Add a link to a menu', 'site-switchboard' ), $facts, $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{0:string,1:string} Title and address of a link to be added.
	 */
	private static function new_link( array $input ): array {
		$title = (string) ( $input['title'] ?? '' );
		$url   = esc_url_raw( (string) ( $input['url'] ?? '' ) );
		if ( ! empty( $input['object'] ) && ! empty( $input['object_id'] ) ) {
			$object = sanitize_key( (string) $input['object'] );
			$id     = (int) $input['object_id'];
			if ( taxonomy_exists( $object ) ) {
				$term  = get_term( $id, $object );
				$found = $term instanceof \WP_Term && Terms::taxonomy_allowed( get_taxonomy( $object ) );
				$name  = $found ? $term->name : '';
				$url   = $found ? (string) get_term_link( $term ) : '';
			} else {
				$post = current_user_can( 'read_post', $id ) ? Posts::allowed_post( $id ) : null;
				$name = $post ? $post->post_title : '';
				$url  = $post ? (string) get_permalink( $post ) : '';
			}
			$title = '' === $title ? $name : $title;
		}
		return array( $title, $url );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function new_menu( array $input ): array {
		return self::card( 'write_menu', __( 'Create an empty menu', 'site-switchboard' ), array( array( __( 'Name', 'site-switchboard' ), (string) ( $input['name'] ?? '' ) ) ) );
	}

	/**
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function term_facts( \WP_Term $term ): array {
		return array(
			array( __( 'Name', 'site-switchboard' ), self::titled( $term->name, $term->term_id ) ),
			array( __( 'Type', 'site-switchboard' ), self::taxonomy_name( $term->taxonomy ) ),
		);
	}

	private static function parent_term( int $id, string $taxonomy ): string {
		return $id > 0 ? self::term_names( array( $id ), $taxonomy ) : __( '(top level)', 'site-switchboard' );
	}

	/**
	 * @return array<string,string>
	 */
	private static function term_fields(): array {
		return array(
			'name'        => __( 'Name', 'site-switchboard' ),
			'slug'        => __( 'Slug', 'site-switchboard' ),
			'description' => __( 'Description', 'site-switchboard' ),
			'parent'      => __( 'Parent', 'site-switchboard' ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function new_term( array $input ): array {
		$taxonomy = sanitize_key( (string) ( $input['taxonomy'] ?? '' ) );
		$sections = array();
		foreach ( self::term_fields() as $key => $name ) {
			if ( ! empty( $input[ $key ] ) ) {
				$sections[] = ChangeText::section( $name, null, 'parent' === $key ? self::parent_term( (int) $input[ $key ], $taxonomy ) : (string) $input[ $key ] );
			}
		}
		return self::card( 'write_term', __( 'Add a category, tag or other term', 'site-switchboard' ), array( array( __( 'Type', 'site-switchboard' ), self::taxonomy_name( $taxonomy ) ) ), $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function term( array $input ): ?array {
		$term = get_term( (int) ( $input['term_id'] ?? 0 ) );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$sections = array();
		foreach ( self::term_fields() as $key => $name ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$sections[] = 'parent' === $key
				? ChangeText::section( $name, self::parent_term( $term->parent, $term->taxonomy ), self::parent_term( (int) $input[ $key ], $term->taxonomy ) )
				: ChangeText::section( $name, (string) $term->$key, (string) $input[ $key ] );
		}
		return self::card( 'write_term', __( 'Change a category, tag or other term', 'site-switchboard' ), self::term_facts( $term ), $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function settings( array $input ): array {
		$now      = SiteSettings::values();
		$sections = array();
		foreach ( array(
			'blogname'               => __( 'Site title', 'site-switchboard' ),
			'blogdescription'        => __( 'Tagline', 'site-switchboard' ),
			'timezone_string'        => __( 'Timezone', 'site-switchboard' ),
			'date_format'            => __( 'Date format', 'site-switchboard' ),
			'posts_per_page'         => __( 'Posts per page', 'site-switchboard' ),
			'default_comment_status' => __( 'Comments on new posts', 'site-switchboard' ),
		) as $key => $name ) {
			if ( isset( $input[ $key ] ) ) {
				$sections[] = ChangeText::section( $name, (string) $now[ $key ], (string) $input[ $key ] );
			}
		}
		return self::card( 'write_settings', __( 'Change site settings', 'site-switchboard' ), array(), $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function media( array $input ): ?array {
		$id = (int) ( $input['media_id'] ?? 0 );
		if ( 'attachment' !== get_post_type( $id ) ) {
			return null;
		}
		$now      = Media::snapshot( $id );
		$sections = array();
		foreach ( array(
			'title'   => __( 'Title', 'site-switchboard' ),
			'alt'     => __( 'Alternative text', 'site-switchboard' ),
			'caption' => __( 'Caption', 'site-switchboard' ),
		) as $key => $name ) {
			if ( isset( $input[ $key ] ) ) {
				$sections[] = ChangeText::section( $name, $now[ $key ], (string) $input[ $key ] );
			}
		}
		return self::card( 'write_media', __( 'Change the details of a file', 'site-switchboard' ), array( array( __( 'File', 'site-switchboard' ), self::titled( wp_basename( (string) get_attached_file( $id ) ), $id ) ) ), $sections );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function upload( array $input ): array {
		$facts = array();
		foreach ( array(
			'filename' => __( 'File', 'site-switchboard' ),
			'url'      => __( 'Downloaded from', 'site-switchboard' ),
			'title'    => __( 'Title', 'site-switchboard' ),
			'alt'      => __( 'Alternative text', 'site-switchboard' ),
			'caption'  => __( 'Caption', 'site-switchboard' ),
		) as $key => $name ) {
			if ( ! empty( $input[ $key ] ) ) {
				$facts[] = array( $name, (string) $input[ $key ] );
			}
		}
		if ( ! empty( $input['post_id'] ) ) {
			$facts[] = array( __( 'Attached to', 'site-switchboard' ), self::named_post( (int) $input['post_id'] ) );
		}
		return self::card( 'write_media', __( 'Add a file to the media library', 'site-switchboard' ), $facts );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function order_note( array $input ): ?array {
		$order = WooCommerce::order( (int) ( $input['order_id'] ?? 0 ) );
		if ( null === $order ) {
			return null;
		}
		$customer = ! empty( $input['customer_note'] );
		$facts    = array(
			array( __( 'Order', 'site-switchboard' ), '#' . $order->get_order_number() ),
			array( __( 'Order status', 'site-switchboard' ), wc_get_order_status_name( $order->get_status( 'edit' ) ) ),
			array( __( 'Emailed to', 'site-switchboard' ), $customer ? (string) $order->get_billing_email( 'edit' ) : __( 'Nobody, the note is private', 'site-switchboard' ) ),
		);
		$title    = $customer ? __( 'Email a note to the customer', 'site-switchboard' ) : __( 'Add a private note to an order', 'site-switchboard' );
		return self::card( 'write_order_note', $title, $facts, array( ChangeText::section( __( 'Note', 'site-switchboard' ), null, trim( wp_kses_post( (string) ( $input['note'] ?? '' ) ) ) ) ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function new_product( array $input ): array {
		$status = (string) ( $input['status'] ?? 'draft' );
		$facts  = array(
			array( __( 'Name', 'site-switchboard' ), (string) ( $input['name'] ?? '' ) ),
			array( __( 'Status', 'site-switchboard' ), PostPreview::status_name( $status ) ),
			array( __( 'Visible to visitors', 'site-switchboard' ), self::yes_no( 'publish' === $status ) ),
		);
		foreach ( array(
			'regular_price' => __( 'Regular price', 'site-switchboard' ),
			'sale_price'    => __( 'Sale price', 'site-switchboard' ),
			'sku'           => __( 'SKU', 'site-switchboard' ),
		) as $key => $name ) {
			if ( '' !== (string) ( $input[ $key ] ?? '' ) ) {
				$facts[] = array( $name, (string) $input[ $key ] );
			}
		}
		if ( ! empty( $input['image_id'] ) ) {
			$image   = (int) $input['image_id'];
			$facts[] = array( __( 'Image', 'site-switchboard' ), current_user_can( 'read_post', $image ) ? self::titled( wp_basename( (string) get_attached_file( $image ) ), $image ) : '#' . $image );
		}
		$sections = array();
		foreach ( array(
			'description'       => __( 'Description', 'site-switchboard' ),
			'short_description' => __( 'Short description', 'site-switchboard' ),
		) as $key => $name ) {
			if ( '' !== (string) ( $input[ $key ] ?? '' ) ) {
				$sections[] = ChangeText::section( $name, null, (string) $input[ $key ] );
			}
		}
		foreach ( array(
			'category_ids' => 'product_cat',
			'tag_ids'      => 'product_tag',
		) as $key => $taxonomy ) {
			if ( ! empty( $input[ $key ] ) ) {
				$sections[] = ChangeText::section( self::taxonomy_name( $taxonomy ), null, self::term_names( (array) $input[ $key ], $taxonomy ) );
			}
		}
		return self::card( 'write_product', __( 'Create a product', 'site-switchboard' ), $facts, $sections );
	}
}
