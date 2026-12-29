<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Finishes the record of a save that PHP stopped in the middle: a fatal error,
 * the time or memory limit, or an exit in another plugin. A process that the
 * server kills runs no shutdown functions, so nothing here can catch that.
 */
final class Unfinished {

	private const MEMORY = 64 * MB_IN_BYTES;

	/** @var array<int,callable> */
	private static array $open = array();

	private static int $last = 0;

	/**
	 * @param callable $record Runs at shutdown unless done() was called first.
	 */
	public static function watch( callable $record ): int {
		if ( 0 === self::$last ) {
			register_shutdown_function( array( __CLASS__, 'finish' ) );
		}
		self::$open[ ++self::$last ] = $record;
		return self::$last;
	}

	public static function done( int $watch ): void {
		unset( self::$open[ $watch ] );
	}

	public static function finish(): void {
		if ( ! self::$open ) {
			return;
		}
		// The limit PHP stopped at still counts here, and reading the object again takes some of both.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit > 0 ) {
			ini_set( 'memory_limit', (string) ( $limit + self::MEMORY ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed, Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		while ( self::$open ) {
			$record = array_pop( self::$open );
			try {
				$record();
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}
}
