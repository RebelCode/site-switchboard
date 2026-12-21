<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\McpErrorHandler;

defined( 'ABSPATH' ) || exit;

final class ErrorLog {

	private const TAIL_BYTES = 262144;
	private const LINE_MAX   = 1000;

	public static function register(): void {
		Support::register(
			'get-error-log',
			array(
				'label'       => __( 'Get error log', 'site-switchboard' ),
				'description' => __( 'Read the last lines of the WordPress debug log when debug logging is on. Passwords, tokens and keys are masked. Administrators only.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => array(
					'lines'  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 200,
						'description' => __( 'How many lines from the end. Default 50.', 'site-switchboard' ),
					),
					'search' => array(
						'type'        => 'string',
						'description' => __( 'Only lines containing this text.', 'site-switchboard' ),
					),
				),
				'exec'        => array( __CLASS__, 'read' ),
				'perm'        => array( __CLASS__, 'can_read' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read( $input = null ): bool {
		return current_user_can( 'manage_options' );
	}

	private static function path(): string {
		$path = '';
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$path = is_string( WP_DEBUG_LOG ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
		}
		/**
		 * The debug log file this tool reads. Empty means debug logging is off.
		 *
		 * @param string $path
		 */
		return (string) apply_filters( 'site_switchboard_error_log_path', $path );
	}

	private static function is_reportable( string $line ): bool {
		return '' !== $line && ! McpErrorHandler::is_logged_refusal( $line );
	}

	public static function redact( string $line ): string {
		$line = (string) Redact::personal( Redact::mask( $line ), array(), true );
		$line = str_replace( ABSPATH, '{ABSPATH}/', $line );
		return mb_strlen( $line ) > self::LINE_MAX ? mb_substr( $line, 0, self::LINE_MAX ) . '...' : $line;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function read( $input = null ) {
		$input = Support::arr( $input );
		$path  = self::path();
		if ( '' === $path ) {
			return Support::error( 'log_off', __( 'Debug logging is turned off on this site (WP_DEBUG_LOG).', 'site-switchboard' ), 404 );
		}
		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) || '.log' !== substr( $real, -4 ) ) {
			return Support::error( 'log_missing', __( 'There is no readable debug log yet.', 'site-switchboard' ), 404 );
		}

		$size = (int) filesize( $real );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $real, 'rb' );
		if ( false === $handle ) {
			return Support::error( 'log_unreadable', __( 'The debug log could not be read.', 'site-switchboard' ), 500 );
		}
		fseek( $handle, max( 0, $size - self::TAIL_BYTES ) );
		$chunk = (string) stream_get_contents( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$lines = preg_split( '/\R/', rtrim( $chunk ) );
		if ( $size > self::TAIL_BYTES && is_array( $lines ) ) {
			array_shift( $lines );
		}
		$lines = is_array( $lines ) ? array_values( array_filter( $lines, array( __CLASS__, 'is_reportable' ) ) ) : array();
		// Masked as one text first, so a var_dump value on the line after its key is caught.
		$lines = $lines ? array_map( array( __CLASS__, 'redact' ), explode( "\n", Redact::mask( implode( "\n", $lines ) ) ) ) : array();
		if ( ! empty( $input['search'] ) ) {
			$needle = sanitize_text_field( (string) $input['search'] );
			$lines  = array_values(
				array_filter(
					$lines,
					static function ( $line ) use ( $needle ) {
						return false !== stripos( $line, $needle );
					}
				)
			);
		}
		$count = min( 200, max( 1, (int) ( $input['lines'] ?? 50 ) ) );
		$lines = array_slice( $lines, -$count );

		return array(
			'lines'      => $lines,
			'size_bytes' => $size,
		);
	}
}
