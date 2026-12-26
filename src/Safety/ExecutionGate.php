<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces the per-call rules where an ability actually executes, so they hold
 * whichever MCP adapter (or other caller) routed the call and however the
 * request body was parsed. Only calls made during an MCP request are covered.
 *
 * WordPress 7.1 added a filter that can refuse a call before it runs; on 6.9
 * and 7.0 the only hook inside `execute()` is an action, so the check throws
 * from there and the adapter reports the call as failed.
 */
final class ExecutionGate {

	private static string $passed = '';

	private static ?\WP_Error $refusal = null;

	public static function boot(): void {
		add_filter( 'wp_pre_execute_ability', array( __CLASS__, 'pre_execute' ), 1, 3 );
		add_action( 'wp_before_execute_ability', array( __CLASS__, 'before_execute' ), 1, 2 );
		add_action( 'wp_after_execute_ability', array( __CLASS__, 'after_execute' ), 99, 0 );
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'watch_failures' ), PHP_INT_MAX, 2 );
		add_filter( 'mcp_adapter_tool_call_result', array( __CLASS__, 'restore_refusal' ), 1 );
	}

	/**
	 * From 0.7.4 the adapter replaces the text of anything thrown during a call,
	 * which would hide from the client why `before_execute()` refused it.
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public static function restore_refusal( $result ) {
		$refusal       = self::$refusal;
		self::$refusal = null;
		if ( null === $refusal || ! is_wp_error( $result ) ) {
			return $result;
		}
		$data   = $result->get_error_data();
		$hidden = is_array( $data ) && GuardException::class === ( $data['error_type'] ?? '' ) ? (string) ( $data['exception_message'] ?? '' ) : '';
		return $refusal->get_error_message() === $hidden ? $refusal : $result;
	}

	/**
	 * WordPress fires `wp_after_execute_ability` only when a callback succeeds,
	 * so a write that returns an error or throws would leave no record and
	 * keep the limit allowance it reserved. Each of this plugin's ability
	 * callbacks is wrapped: a failure gives back what the call reserved unless
	 * it recorded a change. Other plugins' abilities are left as registered.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function watch_failures( $args, $name = '' ) {
		if ( ! is_array( $args ) || 0 !== strpos( (string) $name, Registry::PREFIX ) || ! isset( $args['execute_callback'] ) || ! is_callable( $args['execute_callback'] ) ) {
			return $args;
		}
		$callback                 = $args['execute_callback'];
		$args['execute_callback'] = static function ( ...$call ) use ( $callback ) {
			try {
				$result = $callback( ...$call );
			} catch ( \Throwable $e ) {
				Guard::release_writes();
				throw $e;
			}
			if ( is_wp_error( $result ) ) {
				Guard::release_writes();
			}
			return $result;
		};
		return $args;
	}

	/**
	 * @param mixed $pre
	 * @param mixed $input
	 * @return mixed
	 */
	public static function pre_execute( $pre, $name = '', $input = null ) {
		$error = self::check( (string) $name, $input );
		if ( null !== $error ) {
			Guard::end_call();
			self::$passed = '';
			return $error;
		}
		self::$passed = (string) $name;
		return $pre;
	}

	/**
	 * @param mixed $input
	 * @throws GuardException When the call must not run.
	 */
	public static function before_execute( $name = '', $input = null ): void {
		if ( self::$passed === (string) $name ) {
			self::$passed = '';
			return;
		}
		$error = self::check( (string) $name, $input );
		if ( null !== $error ) {
			Guard::end_call();
			self::$refusal = $error;
			$data          = $error->get_error_data();
			throw new GuardException( substr( $error->get_error_code(), strlen( 'site_switchboard_' ) ), $error->get_error_message(), isset( $data['approval_id'] ) ? (int) $data['approval_id'] : null ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- reported to the MCP client as a JSON error, never printed as HTML.
		}
	}

	public static function after_execute(): void {
		Guard::end_call();
		self::$passed = '';
	}

	/**
	 * @param mixed $input
	 */
	public static function check( string $ability, $input ): ?\WP_Error {
		if ( null === Context::current() || '' === $ability ) {
			return null;
		}

		$args = is_array( $input ) ? $input : array();
		try {
			Guard::count_call( $ability );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}

		if ( ! Profiles::allows( $ability ) ) {
			return ( new GuardException( GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'site-switchboard' ) ) )->to_wp_error();
		}

		if ( ! in_array( $ability, Server::tools(), true ) ) {
			return ( new GuardException( GuardException::FORBIDDEN, __( 'This tool is turned off on this site.', 'site-switchboard' ) ) )->to_wp_error();
		}

		return CallGuard::guard_ability( $ability, $args, false );
	}
}
