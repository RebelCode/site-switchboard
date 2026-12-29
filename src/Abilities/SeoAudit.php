<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Posts with SEO fields left empty. Where the plugin keeps them as post meta,
 * one query counts the whole site. All in One SEO is read through its model,
 * a batch of posts per call.
 */
final class SeoAudit {

	public const FIELDS = array( 'title', 'description', 'focus_keyword' );

	private const BATCH = 500;

	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * @return array<string,mixed>
	 */
	public static function definition(): array {
		return array(
			'label'       => __( 'Audit SEO', 'site-switchboard' ),
			'description' => __( 'Find posts of a type with no meta description or focus keyword, and count how many take their title from the SEO plugin\'s template. Returns totals and a page of the posts with gaps. With All in One SEO each call checks one batch: repeat with after_id until complete is true and add the counts up.', 'site-switchboard' ),
			'input'       => array(
				'post_type' => array(
					'type'        => 'string',
					'description' => __( 'Default "post".', 'site-switchboard' ),
				),
				'status'    => array(
					'type'        => 'string',
					'enum'        => array_merge( array( 'any' ), self::STATUSES ),
					'description' => __( 'Default "publish".', 'site-switchboard' ),
				),
				'check'     => array(
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => self::FIELDS,
					),
					'description' => __( 'Fields to check. All three by default. Ask for title alone to list the posts without a title of their own.', 'site-switchboard' ),
				),
				'limit'     => Support::list_props()['limit'],
				'page'      => Support::list_props()['page'],
				'after_id'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
			'execute'     => array( __CLASS__, 'run' ),
			'permission'  => array( Posts::class, 'can_list' ),
			'risk'        => 'read',
			'idempotent'  => true,
		);
	}

	/**
	 * The plugin's template for a post type, where it can be read.
	 *
	 * @return array<string,string>
	 */
	private static function templates( string $type ): array {
		if ( 'yoast' !== Seo::plugin() ) {
			return array();
		}
		return array(
			'title'       => (string) \WPSEO_Options::get( 'title-' . $type, '' ),
			'description' => (string) \WPSEO_Options::get( 'metadesc-' . $type, '' ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run( $input = null ) {
		$input = Support::arr( $input );
		$type  = Posts::post_type( $input );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$check = array_values( array_intersect( self::FIELDS, (array) ( $input['check'] ?? self::FIELDS ) ) );
		$check = $check ? $check : self::FIELDS;

		$templates = self::templates( $type );
		// An empty title is never missing: every supported plugin builds one from a template.
		$templated = array( 'title' );
		if ( '' !== ( $templates['description'] ?? '' ) ) {
			$templated[] = 'description';
		}
		$notes = array( __( 'A post with no SEO title of its own gets one from the SEO plugin\'s template, so it is counted as from_template, not as missing.', 'site-switchboard' ) );
		if ( in_array( 'description', $check, true ) && ! in_array( 'description', $templated, true ) && 'yoast' !== Seo::plugin() ) {
			$notes[] = __( 'Missing means nothing is stored on the post. The SEO plugin may still build a description from a template of its own.', 'site-switchboard' );
		}
		$status = (string) ( $input['status'] ?? 'publish' );
		$head   = array(
			'plugin'    => Seo::label(),
			'post_type' => $type,
			'status'    => $status,
			'templates' => (object) array_intersect_key( $templates, array_flip( array_intersect( $check, $templated ) ) ),
			'notes'     => $notes,
		);
		$keys   = Seo::audit_keys();
		return $head + ( null === $keys
			? self::scan( $type, $status, $check, $templated, $input )
			: self::query( $type, $status, $check, $templated, $keys, $input ) );
	}

	private static function where( string $type, string $status ): string {
		global $wpdb;
		$statuses = 'any' === $status ? self::STATUSES : array( $status );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare( "{$wpdb->posts}.post_type = %s AND {$wpdb->posts}.post_status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')', array_merge( array( $type ), $statuses ) );
		return $sql . Posts::editable_where( array( $type ) );
	}

	/**
	 * @param array<int,string>    $check
	 * @param array<int,string>    $templated
	 * @param array<string,string> $keys
	 * @param array<string,mixed>  $input
	 * @return array<string,mixed>
	 */
	private static function query( string $type, string $status, array $check, array $templated, array $keys, array $input ): array {
		global $wpdb;
		list( $limit, $page ) = Support::paging( $input );
		$empty                = array();
		foreach ( $check as $field ) {
			$empty[ $field ] = $wpdb->prepare( "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = {$wpdb->posts}.ID AND m.meta_key = %s AND m.meta_value <> '')", $keys[ $field ] );
		}
		$gap_fields = array_diff( $check, $templated );
		$listed     = $gap_fields ? $gap_fields : $check;
		$any        = '(' . implode( ' OR ', array_intersect_key( $empty, array_flip( $listed ) ) ) . ')';
		$where      = self::where( $type, $status );
		$sums       = '';
		foreach ( $empty as $field => $sql ) {
			$sums .= ", SUM({$sql}) AS {$field}";
		}
		$sums .= ", SUM({$any}) AS listed";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every value was prepared above; only column and table names are interpolated.
		$counts = (array) $wpdb->get_row( "SELECT COUNT(*) AS total{$sums} FROM {$wpdb->posts} WHERE {$where}", ARRAY_A );
		$rows   = (array) $wpdb->get_results(
			'SELECT ID, post_title' . implode(
				'',
				array_map(
					static function ( $field ) use ( $empty ) {
						return ", {$empty[ $field ]} AS {$field}";
					},
					$check
				)
			) . " FROM {$wpdb->posts} WHERE {$where} AND {$any} ORDER BY ID ASC LIMIT " . (int) $limit . ' OFFSET ' . (int) ( ( $page - 1 ) * $limit ),
			ARRAY_A
		);
		// phpcs:enable

		$fields = array();
		foreach ( $check as $field ) {
			$fields[ $field ] = array( in_array( $field, $templated, true ) ? 'from_template' : 'missing' => (int) ( $counts[ $field ] ?? 0 ) );
		}
		$items = array();
		foreach ( $rows as $row ) {
			$blank = array();
			foreach ( $check as $field ) {
				if ( (int) $row[ $field ] ) {
					$blank[] = $field;
				}
			}
			$items[] = self::item( (int) $row['ID'], (string) $row['post_title'], $blank, $templated );
		}
		$listed_total = (int) ( $counts['listed'] ?? 0 );
		return array(
			'complete'  => true,
			'total'     => (int) ( $counts['total'] ?? 0 ),
			'fields'    => $fields,
			'with_gaps' => $gap_fields ? $listed_total : 0,
			'items'     => $items,
			'page'      => $page,
			'pages'     => (int) ceil( $listed_total / $limit ),
		);
	}

	/**
	 * @param array<int,string> $blank
	 * @param array<int,string> $templated
	 * @return array<string,mixed>
	 */
	private static function item( int $id, string $title, array $blank, array $templated ): array {
		return array(
			'id'            => $id,
			'title'         => (string) Redact::personal( $title, array(), true ),
			'missing'       => array_values( array_diff( $blank, $templated ) ),
			'from_template' => array_values( array_intersect( $blank, $templated ) ),
		);
	}

	/**
	 * @param array<int,string>   $check
	 * @param array<int,string>   $templated
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function scan( string $type, string $status, array $check, array $templated, array $input ): array {
		global $wpdb;
		list( $limit ) = Support::paging( $input );
		$after         = max( 0, (int) ( $input['after_id'] ?? 0 ) );
		$where         = self::where( $type, $status );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is prepared.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}" );
		$rest  = $wpdb->prepare( 'ID > %d ORDER BY ID ASC LIMIT %d', $after, self::BATCH + 1 );
		$ids   = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE {$where} AND {$rest}" ) );
		// phpcs:enable
		$more = count( $ids ) > self::BATCH;
		$ids  = array_slice( $ids, 0, self::BATCH );
		_prime_post_caches( $ids, false, false );

		$fields     = array_fill_keys( $check, 0 );
		$gap_fields = array_diff( $check, $templated );
		$items      = array();
		$scanned    = 0;
		$last       = $after;
		foreach ( $ids as $id ) {
			if ( count( $items ) >= $limit ) {
				$more = true;
				break;
			}
			++$scanned;
			$last   = $id;
			$values = Seo::audit_values( $id );
			$blank  = array();
			foreach ( $check as $field ) {
				if ( '' === $values[ $field ] ) {
					$blank[] = $field;
					++$fields[ $field ];
				}
			}
			if ( array_intersect( $blank, $gap_fields ? $gap_fields : $check ) ) {
				$items[] = self::item( $id, (string) get_post_field( 'post_title', $id ), $blank, $templated );
			}
		}
		foreach ( $fields as $field => $count ) {
			$fields[ $field ] = array( in_array( $field, $templated, true ) ? 'from_template' : 'missing' => $count );
		}
		return array(
			'complete'      => ! $more,
			'total'         => $total,
			'scanned'       => $scanned,
			'next_after_id' => $more ? $last : 0,
			'fields'        => $fields,
			'with_gaps'     => $gap_fields ? count( $items ) : 0,
			'items'         => $items,
		);
	}
}
