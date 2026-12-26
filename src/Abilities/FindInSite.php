<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class FindInSite {

	private const SOURCES      = array( 'posts', 'post_meta', 'terms' );
	private const MAX_SNIPPETS = 3;
	private const CONTEXT      = 60;

	private const CHUNK           = 200;
	private const SMALLEST_WINDOW = 200;
	private const STEP_SECONDS    = 0.5;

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
			if ( ! Support::offered( $reader ) ) {
				$off[] = $source;
			}
		}
		if ( $request['revisions'] && ! Support::offered( 'list-revisions' ) ) {
			$request['revisions'] = false;
		}

		return self::scan( $request, $at, $hash, $off );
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
		 * @param array{seconds:int|float,bytes:int,window:int,max_window?:int} $limits Time, reply size, rows in the first step and in the largest one.
		 */
		$limits   = (array) apply_filters(
			'site_switchboard_find_limits',
			array(
				'seconds'    => 5,
				'bytes'      => 30000,
				'window'     => 1000,
				'max_window' => 20000,
			)
		);
		$patterns = array();
		foreach ( $request['queries'] as $query ) {
			$patterns[] = TextMatch::pattern( $query, $request['case'] );
		}
		$deadline  = microtime( true ) + (float) $limits['seconds'];
		$window    = max( 1, (int) $limits['window'] );
		$largest   = max( $window, (int) ( $limits['max_window'] ?? $window ) );
		$smallest  = min( $window, self::SMALLEST_WINDOW );
		$locations = array();
		$bytes     = 0;
		$next      = null;

		list( $source, $after ) = $at;

		for ( $total = count( $request['sources'] ); $source < $total; ++$source, $after = 0 ) {
			$name = $request['sources'][ $source ];
			if ( in_array( $name, $off, true ) ) {
				continue;
			}
			$upto = self::window_end( $name, $after, $window );
			while ( $upto > $after ) {
				$started = microtime( true );
				foreach ( array_chunk( self::matching_ids( $name, $after, $upto, $request ), self::CHUNK ) as $ids ) {
					foreach ( self::locate( $name, $ids, $patterns, $request ) as $id => $found ) {
						$size = strlen( (string) wp_json_encode( $found ) );
						if ( $locations && $bytes + $size > (int) $limits['bytes'] ) {
							$next = array( $source, $id - 1 );
							break 4;
						}
						$bytes    += $size;
						$locations = array_merge( $locations, $found );
					}
				}
				$after = $upto;
				$now   = microtime( true );
				if ( $now >= $deadline ) {
					$next = array( $source, $after );
					break 2;
				}
				// Aim for steps short enough that the last one can't overrun the deadline by much.
				$scale  = min( 4, max( 0.25, self::STEP_SECONDS / max( 0.001, $now - $started ) ) );
				$window = (int) min( $largest, max( $smallest, $window * $scale ) );
				$upto   = self::window_end( $name, $after, $window );
			}
		}

		$skipped = array(
			__( 'options, widgets, users, comments, term meta, media and other tables', 'site-switchboard' ),
			__( 'secret-named and internal custom fields', 'site-switchboard' ),
			__( 'anything you cannot edit', 'site-switchboard' ),
		);
		if ( ! Redact::shares_contact_details() ) {
			$skipped[] = __( 'email and IP addresses and contact fields', 'site-switchboard' );
			$skipped[] = __( 'fields that could not be read as text', 'site-switchboard' );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column are fixed $wpdb names, every value is a placeholder.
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
		} elseif ( 'post_meta' === $source ) {
			$types = $request['types'];
			if ( $request['revisions'] ) {
				$types[] = 'revision';
			}
			if ( ! $types ) {
				return array();
			}
			$from  .= " INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id";
			$only   = ' AND p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$values = array_merge( $values, $types );
			$keys   = self::possible_keys( $request['types'] );
			if ( $keys ) {
				$only  .= ' AND (' . $keys[0] . ')';
				$values = array_merge( $values, $keys[1] );
			}
		} elseif ( 'terms' === $source ) {
			$from    = "{$table} r INNER JOIN {$wpdb->terms} t ON t.term_id = r.term_id";
			$columns = array( 't.name', 'r.description' );
		}
		$like = $request['case'] ? ' LIKE BINARY %s' : ' LIKE %s';
		$ors  = array();
		foreach ( $request['queries'] as $query ) {
			$forms  = TextMatch::forms( $query );
			$common = count( $forms ) > 1 ? TextMatch::unchanged_run( $query ) : '';
			foreach ( $columns as $name ) {
				$any = array();
				if ( '' !== $common ) {
					$values[] = '%' . $wpdb->esc_like( $common ) . '%';
				}
				foreach ( $forms as $form ) {
					$any[]    = $name . $like;
					$values[] = '%' . $wpdb->esc_like( $form ) . '%';
				}
				$any   = '(' . implode( ' OR ', $any ) . ')';
				$ors[] = '' === $common ? $any : '(' . $name . $like . ' AND ' . $any . ')';
			}
		}
		$sql = "SELECT r.{$column} FROM {$from} WHERE r.{$column} > %d AND r.{$column} <= %d{$only} AND (" . implode( ' OR ', $ors ) . ") ORDER BY r.{$column}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names come from $wpdb, every value is a placeholder.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $values ) ) );
	}

	/**
	 * A condition that leaves out custom fields PostMeta::key_problem() can
	 * never allow, so their rows aren't read at all. It only narrows: every
	 * row that gets through is still checked there.
	 *
	 * @param array<int,string> $types
	 * @return array{0:string,1:array<int,string>}|null Null when another plugin decides which keys are internal.
	 */
	private static function possible_keys( array $types ): ?array {
		global $wpdb;
		if ( has_filter( 'is_protected_meta' ) || has_filter( 'site_switchboard_post_meta_allowed_keys' ) ) {
			return null;
		}
		$registered = get_registered_meta_keys( 'post' );
		foreach ( $types as $type ) {
			$registered = array_merge( $registered, get_registered_meta_keys( 'post', $type ) );
		}
		$sql    = 'r.meta_key NOT LIKE %s OR r.meta_key LIKE %s';
		$values = array( $wpdb->esc_like( '_' ) . '%', $wpdb->esc_like( '_katina_' ) . '%' );
		$shown  = array();
		foreach ( $registered as $key => $args ) {
			if ( ! empty( $args['show_in_rest'] ) ) {
				$shown[] = (string) $key;
			}
		}
		if ( $shown ) {
			$sql   .= ' OR r.meta_key IN (' . implode( ',', array_fill( 0, count( $shown ), '%s' ) ) . ')';
			$values = array_merge( $values, $shown );
		}
		return array( $sql, $values );
	}

	/**
	 * Locations for a batch of rows, keyed by row ID and in ID order.
	 *
	 * @param array<int,int>      $ids
	 * @param array<int,string>   $patterns
	 * @param array<string,mixed> $request
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private static function locate( string $source, array $ids, array $patterns, array $request ): array {
		global $wpdb;
		$out = array();
		if ( 'terms' === $source ) {
			foreach ( $ids as $id ) {
				$out[ $id ] = self::locate_term( $id, $patterns, $request );
			}
			return array_filter( $out );
		}
		$rows  = array_fill_keys( $ids, null );
		$posts = $ids;
		if ( 'post_meta' === $source ) {
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_id IN ({$in})", $ids ) );
			foreach ( $found as $meta ) {
				$rows[ (int) $meta->meta_id ] = $meta;
			}
			$posts = array_values( array_unique( array_map( 'intval', wp_list_pluck( $found, 'post_id' ) ) ) );
		}
		_prime_post_caches( $posts, false, false );
		if ( $request['revisions'] ) {
			_prime_post_caches( array_values( array_filter( array_map( 'wp_get_post_parent_id', $posts ) ) ), false, false );
		}
		foreach ( $rows as $id => $meta ) {
			$out[ $id ] = self::locate_row( $source, $id, $meta, $patterns, $request );
		}
		// A large site would otherwise hold every post it looked at.
		wp_cache_delete_multiple( $posts, 'posts' );
		return array_filter( $out );
	}

	/**
	 * @param object|null         $meta     The custom field row, for the post_meta source.
	 * @param array<int,string>   $patterns
	 * @param array<string,mixed> $request
	 * @return array<int,array<string,mixed>>
	 */
	private static function locate_row( string $source, int $id, $meta, array $patterns, array $request ): array {
		if ( 'post_meta' === $source && null === $meta ) {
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
		if ( ! Redact::shares_contact_details() && Redact::withholds_key( $key ) ) {
			return array();
		}
		return self::entry( $where + array( 'meta_key' => $key ), self::strings( maybe_unserialize( $meta->meta_value ), $key ), $patterns, $request ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- an output row, not a query.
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
	private static function strings( $value, string $name = '' ): array {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) ? array( (string) $value ) : array();
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && ( PostMeta::secret_under( $name, $key ) || ( ! Redact::shares_contact_details() && Redact::withholds_key( $key ) ) ) ) {
				continue;
			}
			$out = array_merge( $out, self::strings( $item, is_int( $key ) ? $name : $key ) );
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
		// The row is only here because its stored text matched, so naming a field
		// that can't be checked for hidden addresses could confirm one.
		if ( $failed ? ! Redact::shares_contact_details() : 0 === array_sum( $counts ) ) {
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
