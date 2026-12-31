<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;

defined( 'ABSPATH' ) || exit;

final class Terms {

	private const DEFAULT_FIELDS = array( 'id', 'name', 'slug', 'taxonomy', 'count' );

	public static function register(): void {
		$tax  = array(
			'type'        => 'string',
			'description' => __( 'Taxonomy slug, for example category or post_tag.', 'site-switchboard' ),
		);
		$edit = array(
			'name'        => array( 'type' => 'string' ),
			'slug'        => array( 'type' => 'string' ),
			'description' => array( 'type' => 'string' ),
			'parent'      => array( 'type' => 'integer' ),
		);

		Support::register(
			'list-terms',
			array(
				'label'       => __( 'List terms', 'site-switchboard' ),
				'description' => __( 'List categories, tags or terms of any public taxonomy. Returns id, name, slug, taxonomy and count by default; pass fields for description and parent.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => Support::with_list_props(
					array(
						'taxonomy'   => $tax,
						'search'     => array( 'type' => 'string' ),
						'hide_empty' => array( 'type' => 'boolean' ),
						'parent'     => array( 'type' => 'integer' ),
					)
				),
				'exec'        => array( __CLASS__, 'list_terms' ),
				'perm'        => array( __CLASS__, 'can_list' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'create-term',
			array(
				'label'       => __( 'Create term', 'site-switchboard' ),
				'description' => __( 'Create a category, tag or other term.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge( array( 'taxonomy' => $tax ), $edit ),
				'required'    => array( 'taxonomy', 'name' ),
				'exec'        => array( __CLASS__, 'create_term' ),
				'perm'        => array( __CLASS__, 'can_manage' ),
			)
		);

		Support::register(
			'update-term',
			array(
				'label'       => __( 'Update term', 'site-switchboard' ),
				'description' => __( 'Change the name, slug, description or parent of a term; fields you leave out stay as they are. Pass expected (the version from list-terms with fields including version) to refuse the change if the term was edited since you read it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge(
					array(
						'term_id'  => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'taxonomy' => $tax,
					),
					$edit
				),
				'required'    => array( 'term_id', 'taxonomy' ),
				'exec'        => array( __CLASS__, 'update_term' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	private static function taxonomy( $input, string $default = 'category' ): ?\WP_Taxonomy {
		$slug = sanitize_key( (string) ( Support::arr( $input )['taxonomy'] ?? $default ) );
		$tax  = get_taxonomy( $slug );
		return $tax && self::taxonomy_allowed( $tax ) ? $tax : null;
	}

	/**
	 * Agents reach public taxonomies and the ones the dashboard and the REST
	 * API both show. The rest hold internal records, such as menus.
	 */
	public static function taxonomy_allowed( \WP_Taxonomy $tax ): bool {
		return $tax->public || ( $tax->show_ui && $tax->show_in_rest );
	}

	private static function term_allowed( int $id ): ?\WP_Term {
		$term = $id > 0 ? get_term( $id ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$tax = get_taxonomy( $term->taxonomy );
		return $tax && self::taxonomy_allowed( $tax ) ? $term : null;
	}

	/**
	 * @param mixed $input
	 */
	public static function can_list( $input = null ): bool {
		$tax = self::taxonomy( $input );
		return $tax && current_user_can( $tax->cap->assign_terms );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_manage( $input = null ): bool {
		$tax = self::taxonomy( $input );
		return $tax && current_user_can( $tax->cap->manage_terms );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		$input = Support::arr( $input );
		$id    = (int) ( $input['term_id'] ?? 0 );
		if ( $id > 0 && get_term( $id ) instanceof \WP_Term ) {
			return null !== self::term_allowed( $id ) && current_user_can( 'edit_term', $id );
		}
		return self::can_manage( $input );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_Term $term, ?array $fields ): array {
		$all = array(
			'id'          => $term->term_id,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'taxonomy'    => $term->taxonomy,
			'count'       => (int) $term->count,
			'description' => $term->description,
			'parent'      => (int) $term->parent,
			'version'     => Write::hash( self::snapshot( $term->term_id ) ),
		);
		return array_intersect_key( $all, array_flip( $fields ?: self::DEFAULT_FIELDS ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function snapshot( int $term_id ): ?array {
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		return array(
			'term_id'     => $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => (int) $term->parent,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_terms( $input = null ) {
		$input = Support::arr( $input );
		$tax   = self::taxonomy( $input );
		if ( ! $tax ) {
			return Support::error( 'bad_taxonomy', __( 'That taxonomy is not available.', 'site-switchboard' ) );
		}
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'taxonomy'   => $tax->name,
			'hide_empty' => ! empty( $input['hide_empty'] ),
			'number'     => $limit,
			'offset'     => ( $page - 1 ) * $limit,
		);
		if ( ! empty( $input['search'] ) ) {
			$args['search'] = sanitize_text_field( (string) $input['search'] );
		}
		if ( isset( $input['parent'] ) ) {
			$args['parent'] = (int) $input['parent'];
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$total  = wp_count_terms(
			array(
				'taxonomy'   => $tax->name,
				'hide_empty' => $args['hide_empty'],
			) + array_intersect_key( $args, array_flip( array( 'search', 'parent' ) ) )
		);
		$fields = Support::fields( $input );
		$items  = array();
		foreach ( $terms as $term ) {
			$items[] = self::row( $term, $fields );
		}
		return Support::page_result( $items, is_wp_error( $total ) ? count( $items ) : (int) $total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_term( $input = null ) {
		$input = Support::arr( $input );
		$tax   = self::taxonomy( $input );
		if ( ! $tax ) {
			return Support::error( 'bad_taxonomy', __( 'That taxonomy is not available.', 'site-switchboard' ) );
		}
		$denied = Write::guard( Registry::PREFIX . 'create-term', $input, ApprovalMode::published_edits_need_approval() );
		if ( $denied ) {
			return $denied;
		}
		$args = array();
		foreach ( array( 'slug', 'description', 'parent' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$args[ $key ] = 'parent' === $key ? (int) $input[ $key ] : (string) $input[ $key ];
			}
		}
		$made = Write::create(
			Registry::PREFIX . 'create-term',
			'term',
			$tax->name,
			array( __CLASS__, 'snapshot' ),
			static function () use ( $input, $tax, $args ) {
				$created = wp_insert_term( (string) $input['name'], $tax->name, $args );
				return is_wp_error( $created ) ? $created : (int) $created['term_id'];
			}
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		return array_merge( self::row( get_term( $made['id'] ), null ), array( 'change_id' => $made['change_id'] ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update_term( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['term_id'] ?? 0 );
		$term  = self::term_allowed( $id );
		if ( null === $term || sanitize_key( (string) ( $input['taxonomy'] ?? '' ) ) !== $term->taxonomy ) {
			return Support::not_found( 'term' );
		}
		$args = array();
		foreach ( array( 'name', 'slug', 'description', 'parent' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$args[ $key ] = 'parent' === $key ? (int) $input[ $key ] : (string) $input[ $key ];
			}
		}
		if ( ! $args ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}
		return Write::run(
			array(
				'ability'     => 'update-term',
				'type'        => 'term',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => ApprovalMode::published_edits_need_approval(),
				'snapshot'    => static function () use ( $id ) {
					return self::snapshot( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::hash( self::snapshot( $id ) );
				},
				'mutate'      => static function () use ( $id, $term, $args ) {
					$updated = wp_update_term( $id, $term->taxonomy, $args );
					return is_wp_error( $updated ) ? $updated : self::row( get_term( $id ), null );
				},
			)
		);
	}
}
