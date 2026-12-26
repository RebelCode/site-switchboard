<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class FindInSite {

	private const SOURCES      = array( 'posts', 'post_meta', 'terms' );
	private const MAX_SNIPPETS = 3;
	private const CONTEXT      = 60;

	public static function register(): void {
		Support::register(
			'find-in-site',
			array(
				'label'       => __( 'Find text across the site', 'site-switchboard' ),
				'description' => __( 'Find where literal text appears in posts (title, excerpt, content), custom fields and terms (name, description) you can edit, including as JSON and block settings store it. counts align with queries. When complete is false, send next_cursor back with the same arguments.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'queries'           => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'sources'           => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => self::SOURCES,
						),
					),
					'post_types'        => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'include_revisions' => array( 'type' => 'boolean' ),
					'case_sensitive'    => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'snippets'          => array( 'type' => 'boolean' ),
					'cursor'            => array( 'type' => 'string' ),
				),
				'required'    => array( 'queries' ),
				'exec'        => array( __CLASS__, 'execute' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function execute( $input = null ) {
		$input   = Support::arr( $input );
		$queries = TextMatch::queries( $input['queries'] ?? null );
		if ( is_wp_error( $queries ) ) {
			return $queries;
		}
		$types = array();
		foreach ( (array) ( $input['post_types'] ?? array() ) as $slug ) {
			$type = Posts::post_type( array( 'post_type' => $slug ) );
			if ( is_wp_error( $type ) ) {
				return $type;
			}
			$types[] = $type;
		}
		$request = array(
			'queries'   => $queries,
			'sources'   => array_values( array_intersect( self::SOURCES, ! empty( $input['sources'] ) ? (array) $input['sources'] : self::SOURCES ) ),
			'types'     => $types ? array_values( array_unique( $types ) ) : array_values( array_filter( get_post_types(), array( Posts::class, 'type_allowed' ) ) ),
			'revisions' => ! empty( $input['include_revisions'] ),
			'case'      => ! array_key_exists( 'case_sensitive', $input ) || ! empty( $input['case_sensitive'] ),
			'snippets'  => ! empty( $input['snippets'] ),
		);
		$hash    = Write::hash( array( $request, get_current_user_id(), get_current_blog_id(), Redact::shares_contact_details() ) );
		$at      = array( 0, 0 );
		if ( ! empty( $input['cursor'] ) ) {
			$at = self::read_cursor( (string) $input['cursor'], $hash );
			if ( null === $at ) {
				return Support::error( 'bad_cursor', __( 'That cursor does not belong to this search. Send it with the same arguments it came with, or leave it out to start again.', 'site-switchboard' ) );
			}
		}

		$off = array();
		foreach ( array(
			'posts'     => 'get-post',
			'post_meta' => 'get-post-meta',
			'terms'     => 'list-terms',
		) as $source => $reader ) {
			if ( ! self::offered( $reader ) ) {
				$off[] = $source;
			}
		}
		if ( $request['revisions'] && ! self::offered( 'list-revisions' ) ) {
			$request['revisions'] = false;
		}

		return self::scan( $request, $at, $hash, $off );
	}

	/**
	 * Whether the connection may use the tool that reads a source, so search
	 * doesn't open what the owner turned off.
	 */
	private static function offered( string $tool ): bool {
		$ability = Registry::PREFIX . $tool;
		return Profiles::allows( $ability ) && ! in_array( $ability, (array) Settings::get( 'disabled_abilities' ), true );
	}

	/**
	 * Walks each source in ID order, a window of rows at a time. Windows are
	 * cut by ID whether or not their rows match, and a reply that fills up
	 * resumes at a row it was allowed to show, so a cursor says nothing about
	 * rows the user can't see.
	 *
	 * @param array<string,mixed> $request
	 * @param array{0:int,1:int}  $at      Source index and last ID done.
	 * @param array<int,string>   $off     Sources whose reading tool is not offered.
	 * @return array<string,mixed>
	 */
	private static function scan( array $request, array $at, string $hash, array $off ): array {
		/**
		 * How much one find-in-site call does before it hands back a cursor.
		 *
		 * @param array{seconds:int|float,bytes:int,window:int} $limits Time, reply size and rows per step.
		 */
		$limits   = (array) apply_filters(
			'site_switchboard_find_limits',
			array(
				'seconds' => 5,
				'bytes'   => 30000,
				'window'  => 200,
			)
		);
		$patterns = array();
		foreach ( $request['queries'] as $query ) {
			$patterns[] = TextMatch::pattern( $query, $request['case'] );
		}
		$deadline  = microtime( true ) + (float) $limits['seconds'];
		$locations = array();
		$bytes     = 0;
		$next      = null;

		list( $source, $after ) = $at;

		for ( $total = count( $request['sources'] ); $source < $total; ++$source, $after = 0 ) {
			$name = $request['sources'][ $source ];
			if ( in_array( $name, $off, true ) ) {
				continue;
			}
			$upto = self::window_end( $name, $after, max( 1, (int) $limits['window'] ) );
			while ( $upto > $after ) {
				foreach ( self::matching_ids( $name, $after, $upto, $request ) as $id ) {
					$found = self::locate( $name, $id, $patterns, $request );
					if ( ! $found ) {
						continue;
					}
					$size = strlen( (string) wp_json_encode( $found ) );
					if ( $locations && $bytes + $size > (int) $limits['bytes'] ) {
						$next = array( $source, $id - 1 );
						break 3;
					}
					$bytes    += $size;
					$locations = array_merge( $locations, $found );
				}
				$after = $upto;
				if ( microtime( true ) >= $deadline ) {
					$next = array( $source, $after );
					break 2;
				}
				$upto = self::window_end( $name, $after, max( 1, (int) $limits['window'] ) );
			}
		}

		$skipped = array(
			__( 'options, widgets, users, comments, term meta, media and other tables', 'site-switchboard' ),
			__( 'secret-named and internal custom fields', 'site-switchboard' ),
			__( 'anything you cannot edit', 'site-switchboard' ),
		);
		if ( ! Redact::shares_contact_details() ) {
			$skipped[] = __( 'email and IP addresses and contact fields', 'site-switchboard' );
		}
		if ( ! $request['revisions'] ) {
			$skipped[] = __( 'revisions', 'site-switchboard' );
		}
		foreach ( array_intersect( $request['sources'], $off ) as $name ) {
			/* translators: %s: search source, e.g. post_meta */
			$skipped[] = sprintf( __( '%s: the tool that reads it is turned off', 'site-switchboard' ), $name );
		}
		$result = array(
			'locations'    => $locations,
			'complete'     => null === $next,
			'not_searched' => $skipped,
		);
		if ( null !== $next ) {
			$result['next_cursor'] = self::write_cursor( $next, $hash );
		}
		return $result;
	}

	/**
	 * @return array{0:string,1:string} Table and ID column.
	 */
	private static function table( string $source ): array {
		global $wpdb;
		if ( 'posts' === $source ) {
			return array( $wpdb->posts, 'ID' );
		}
		return 'post_meta' === $source ? array( $wpdb->postmeta, 'meta_id' ) : array( $wpdb->term_taxonomy, 'term_taxonomy_id' );
	}

	private static function window_end( string $source, int $after, int $size ): int {
		global $wpdb;
		list( $table, $column ) = self::table( $source );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(x.id) FROM ( SELECT {$column} AS id FROM {$table} WHERE {$column} > %d ORDER BY {$column} LIMIT %d ) x", $after, $size ) );
	}

	/**
	 * IDs in the window whose raw text holds any form of any query. A first
	 * filter only: what may be shown is decided row by row.
	 *
	 * @param array<string,mixed> $request
	 * @return array<int,int>
	 */
	private static function matching_ids( string $source, int $after, int $upto, array $request ): array {
		global $wpdb;
		list( $table, $column ) = self::table( $source );
		$from                   = $table . ' r';
		$columns                = array( 'r.meta_value' );
		$values                 = array( $after, $upto );
		$only                   = '';
		if ( 'posts' === $source ) {
			$columns = array( 'r.post_title', 'r.post_excerpt', 'r.post_content' );
			$types   = $request['types'];
			if ( $request['revisions'] ) {
				$types[] = 'revision';
			}
			if ( ! $types ) {
				return array();
			}
			$only   = ' AND r.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$values = array_merge( $values, $types );
		} elseif ( 'terms' === $source ) {
			$from    = "{$table} r INNER JOIN {$wpdb->terms} t ON t.term_id = r.term_id";
			$columns = array( 't.name', 'r.description' );
		}
		$like = $request['case'] ? ' LIKE BINARY %s' : ' LIKE %s';
		$ors  = array();
		foreach ( $request['queries'] as $query ) {
			foreach ( TextMatch::forms( $query ) as $form ) {
				foreach ( $columns as $name ) {
					$ors[]    = $name . $like;
					$values[] = '%' . $wpdb->esc_like( $form ) . '%';
				}
			}
		}
		$sql = "SELECT r.{$column} FROM {$from} WHERE r.{$column} > %d AND r.{$column} <= %d{$only} AND (" . implode( ' OR ', $ors ) . ") ORDER BY r.{$column}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- table and column names come from $wpdb, every value is a placeholder.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $values ) ) );
	}

	/**
	 * @param array<int,string>   $patterns
	 * @param array<string,mixed> $request
	 * @return array<int,array<string,mixed>>
	 */
	private static function locate( string $source, int $id, array $patterns, array $request ): array {
		if ( 'terms' === $source ) {
			return self::locate_term( $id, $patterns, $request );
		}
		$meta = 'post_meta' === $source ? get_metadata_by_mid( 'post', $id ) : null;
		if ( 'post_meta' === $source && ! is_object( $meta ) ) {
			return array();
		}
		$post = get_post( 'posts' === $source ? $id : (int) $meta->post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$owner = $post;
		if ( 'revision' === $post->post_type ) {
			$owner = $request['revisions'] ? get_post( $post->post_parent ) : null;
		}
		if ( ! $owner instanceof \WP_Post || ! in_array( $owner->post_type, $request['types'], true ) || ! current_user_can( 'edit_post', $owner->ID ) ) {
			return array();
		}
		$where = array(
			'source' => 'posts' === $source ? 'post' : 'post_meta',
			'id'     => $post->ID,
			'type'   => $owner->post_type,
			'status' => $owner->post_status,
		);
		if ( $owner !== $post ) {
			$where['revision'] = true;
			$where['parent']   = $owner->ID;
		}
		if ( 'posts' === $source ) {
			$found = array();
			foreach ( array( 'title', 'excerpt', 'content' ) as $field ) {
				$column = 'post_' . $field;
				$found  = array_merge( $found, self::entry( $where + array( 'field' => $field ), array( (string) $post->$column ), $patterns, $request ) );
			}
			return $found;
		}
		$key = (string) $meta->meta_key;
		if ( null !== PostMeta::key_problem( $key, $owner ) ) {
			return array();
		}
		if ( ! Redact::shares_contact_details() && Redact::is_contact_meta_key( $key ) ) {
			return array();
		}
		return self::entry( $where + array( 'meta_key' => $key ), self::strings( $meta->meta_value ), $patterns, $request ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- an output row, not a query.
	}

	/**
	 * @param array<int,string>   $patterns
	 * @param array<string,mixed> $request
	 * @return array<int,array<string,mixed>>
	 */
	private static function locate_term( int $id, array $patterns, array $request ): array {
		$term = get_term_by( 'term_taxonomy_id', $id );
		if ( ! $term instanceof \WP_Term ) {
			return array();
		}
		$taxonomy = get_taxonomy( $term->taxonomy );
		if ( ! $taxonomy || ! Terms::taxonomy_allowed( $taxonomy ) || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
			return array();
		}
		$where = array(
			'source' => 'term',
			'id'     => $term->term_id,
			'type'   => $term->taxonomy,
		);
		$found = array();
		foreach ( array( 'name', 'description' ) as $field ) {
			$found = array_merge( $found, self::entry( $where + array( 'field' => $field ), array( (string) $term->$field ), $patterns, $request ) );
		}
		return $found;
	}

	/**
	 * The text inside a stored value, leaving out what reading the field would
	 * mask and anything filed under a secret name.
	 *
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function strings( $value ): array {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) ? array( (string) $value ) : array();
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && ( PostMeta::looks_secret( $key ) || ( ! Redact::shares_contact_details() && ( Redact::is_contact_meta_key( $key ) || false !== stripos( $key, 'avatar' ) ) ) ) ) {
				continue;
			}
			$out = array_merge( $out, self::strings( $item ) );
		}
		return $out;
	}

	/**
	 * One location for a field, or none when nothing in it matches.
	 *
	 * @param array<string,mixed> $where
	 * @param array<int,string>   $texts
	 * @param array<int,string>   $patterns
	 * @param array<string,mixed> $request
	 * @return array<int,array<string,mixed>>
	 */
	private static function entry( array $where, array $texts, array $patterns, array $request ): array {
		$counts   = array_fill( 0, count( $patterns ), 0 );
		$snippets = array();
		$failed   = false;
		foreach ( $texts as $text ) {
			$spans = TextMatch::spans( $text );
			$work  = null === $spans ? '' : TextMatch::hide( $text, $spans );
			foreach ( $patterns as $i => $pattern ) {
				$hits = null === $spans ? null : TextMatch::hits( $pattern, $work );
				if ( null === $hits ) {
					$counts[ $i ] = null;
					$failed       = true;
					continue;
				}
				if ( null !== $counts[ $i ] ) {
					$counts[ $i ] += count( $hits );
				}
				if ( $hits && $request['snippets'] && count( $snippets ) < self::MAX_SNIPPETS ) {
					$snippets[] = array(
						'query'   => $i,
						'snippet' => TextMatch::snippet( $text, $hits[0][1], strlen( $hits[0][0] ), self::CONTEXT, (array) $spans ),
					);
				}
			}
		}
		if ( ! $failed && 0 === array_sum( $counts ) ) {
			return array();
		}
		$where['counts'] = $counts;
		if ( $failed ) {
			$where['reason'] = __( 'This field could not be searched.', 'site-switchboard' );
		}
		if ( $snippets ) {
			$where['snippets'] = $snippets;
		}
		return array( $where );
	}

	/**
	 * @param array{0:int,1:int} $at
	 */
	private static function write_cursor( array $at, string $hash ): string {
		$body = $at[0] . '.' . $at[1] . '.' . $hash;
		return $body . '.' . substr( wp_hash( $body ), 0, 16 );
	}

	/**
	 * @return array{0:int,1:int}|null
	 */
	private static function read_cursor( string $cursor, string $hash ): ?array {
		$parts = explode( '.', $cursor );
		if ( 4 !== count( $parts ) ) {
			return null;
		}
		$at = array( (int) $parts[0], (int) $parts[1] );
		return hash_equals( self::write_cursor( $at, $hash ), $cursor ) ? $at : null;
	}
}
