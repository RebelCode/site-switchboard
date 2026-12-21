<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

final class AuditQuery {

	private const EXPORT_LIMIT = 50000;

	/**
	 * Validate filter values the caller has already unslashed and sanitized.
	 *
	 * @param array<string,mixed> $source
	 * @return array{event:string,client:string,user:int,from:string,to:string}
	 */
	public static function filters( array $source ): array {
		$date = static function ( $value ): string {
			$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		};
		return array(
			'event'  => isset( $source['event'] ) ? sanitize_key( $source['event'] ) : '',
			'client' => isset( $source['client'] ) ? sanitize_text_field( $source['client'] ) : '',
			'user'   => isset( $source['user'] ) ? absint( $source['user'] ) : 0,
			'from'   => $date( $source['from'] ?? '' ),
			'to'     => $date( $source['to'] ?? '' ),
		);
	}

	/**
	 * Values for the five optional filter clauses in count() and rows(), each bound twice: once to test for "unset", once to compare.
	 *
	 * @param array{event:string,client:string,user:int,from:string,to:string} $filters
	 * @return array<int,mixed>
	 */
	private static function bound( array $filters ): array {
		$from = '' !== $filters['from'] ? self::to_gmt( $filters['from'] . ' 00:00:00' ) : '';
		$to   = '' !== $filters['to'] ? self::to_gmt( $filters['to'] . ' 23:59:59' ) : '';
		return array(
			$filters['event'],
			$filters['event'],
			$filters['client'],
			$filters['client'],
			$filters['user'],
			$filters['user'],
			$from,
			$from,
			$to,
			$to,
		);
	}

	private static function to_gmt( string $local ): string {
		$ts = strtotime( $local . ' ' . wp_timezone_string() );
		return gmdate( 'Y-m-d H:i:s', false === $ts ? (int) strtotime( $local . ' UTC' ) : $ts );
	}

	/**
	 * @param array{event:string,client:string,user:int,from:string,to:string} $filters
	 */
	public static function count( array $filters ): int {
		global $wpdb;
		$table = Schema::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.NoCaching -- the optional-clause values are spread from bound().
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %s = '' OR event = %s ) AND ( %s = '' OR client_id = %s ) AND ( %d = 0 OR user_id = %d ) AND ( %s = '' OR created_at >= %s ) AND ( %s = '' OR created_at <= %s )", $table, ...self::bound( $filters ) ) );
	}

	/**
	 * @param array{event:string,client:string,user:int,from:string,to:string} $filters
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( array $filters, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$table = Schema::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.NoCaching -- the optional-clause values are spread from bound().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( %s = '' OR event = %s ) AND ( %s = '' OR client_id = %s ) AND ( %d = 0 OR user_id = %d ) AND ( %s = '' OR created_at >= %s ) AND ( %s = '' OR created_at <= %s ) ORDER BY id DESC LIMIT %d OFFSET %d", $table, ...self::bound( $filters ), ...array( $limit, $offset ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @return array<int,string>
	 */
	public static function distinct( string $column ): array {
		global $wpdb;
		$table  = Schema::table( 'audit' );
		$column = 'event' === $column ? 'event' : ( 'user_id' === $column ? 'user_id' : 'client_id' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i ORDER BY %i ASC LIMIT 200', $column, $table, $column ) ) );
	}

	/**
	 * @param array{event:string,client:string,user:int,from:string,to:string} $filters
	 */
	public static function csv( array $filters ): string {
		$out = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream for CSV building, no file on disk.
		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- writes to the in-memory stream above.
		fputcsv( $out, array( 'id', 'created_at_utc', 'event', 'client', 'user_id', 'user', 'session', 'data' ), ',', '"', '\\' );
		foreach ( self::rows( $filters, self::EXPORT_LIMIT ) as $row ) {
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'safe_cell' ),
					array(
						$row['id'],
						$row['created_at'],
						$row['event'],
						$row['client_id'],
						$row['user_id'],
						Screens::user_label( (int) $row['user_id'] ),
						$row['session_id'],
						$row['data'],
					)
				),
				',',
				'"',
				'\\'
			);
		}
		// phpcs:enable
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the in-memory stream.
		return $csv;
	}

	/**
	 * @param mixed $value
	 */
	public static function safe_cell( $value ): string {
		$value = (string) $value;
		return '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}
}
