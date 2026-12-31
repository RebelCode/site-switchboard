<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Write;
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
 *
 * A tool that runs another plugin's ability on the agent's behalf has been
 * checked itself, so it runs that one call through run_inner().
 */
final class ExecutionGate {

	private static string $passed = '';

	private static ?\WP_Error $refusal = null;

	/** How many of this plugin's ability callbacks are running. */
	private static int $running = 0;

	/** @var array{name:string,inputs:array<int,mixed>}|null The inner call not yet checked. */
	private static ?array $inner = null;

	/** The inner call let through at `wp_pre_execute_ability`, still to reach `wp_before_execute_ability`. */
	private static string $inner_passed = '';

	/** The inner call whose `wp_after_execute_ability` must not end the tool call around it. */
	private static string $inner_running = '';

	private static bool $unlogged = false;

	public static function boot(): void {
		add_filter( 'wp_pre_execute_ability', array( __CLASS__, 'pre_execute' ), 1, 3 );
		add_action( 'wp_before_execute_ability', array( __CLASS__, 'before_execute' ), 1, 2 );
		add_action( 'wp_after_execute_ability', array( __CLASS__, 'after_execute' ), 99, 1 );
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
	 * Run another plugin's ability as the inner call of the current tool. The
	 * agent context stays set, but this one execution is neither checked nor
	 * logged again: the same ability with the same input, the first time it is
	 * reached. Anything else it runs is checked as usual.
	 *
	 * Outside the callback of one of this plugin's abilities, or for one of
	 * this plugin's abilities, it is a plain execute().
	 *
	 * @param mixed $input Passed to execute().
	 * @return mixed What execute() returned.
	 */
	public static function run_inner( \WP_Ability $ability, $input = null ) {
		$name = $ability->get_name();
		if ( 0 === self::$running || 0 === strpos( $name, Registry::PREFIX ) ) {
			return $ability->execute( $input );
		}

		// WordPress 6.9 and 7.0 first show the call with the schema's default in place of no input.
		$schema = $ability->get_input_schema();
		$inputs = array( $input );
		if ( null === $input && array_key_exists( 'default', $schema ) ) {
			$inputs[] = $schema['default'];
		}

		$outer               = array( self::$inner, self::$inner_passed, self::$inner_running );
		self::$inner         = array(
			'name'   => $name,
			'inputs' => $inputs,
		);
		self::$inner_passed  = '';
		self::$inner_running = '';
		try {
			return $ability->execute( $input );
		} finally {
			list( self::$inner, self::$inner_passed, self::$inner_running ) = $outer;
		}
	}

	/**
	 * Whether the execution about to be logged is the inner call of a tool.
	 */
	public static function take_unlogged(): bool {
		$unlogged       = self::$unlogged;
		self::$unlogged = false;
		return $unlogged;
	}

	/**
	 * @param mixed $input
	 */
	private static function take_inner( string $name, $input ): bool {
		if ( null === self::$inner || self::$inner['name'] !== $name || ! in_array( $input, self::$inner['inputs'], true ) ) {
			return false;
		}
		self::$inner = null;
		return true;
	}

	/**
	 * WordPress fires `wp_after_execute_ability` only when a callback succeeds,
	 * so a write that returns an error or throws would leave no record and
	 * keep the limit allowance it reserved. Each of this plugin's ability
	 * callbacks is wrapped: a failure gives back what the call reserved unless
	 * it recorded a change. A result says so when a change it saved is missing
	 * from the history. Other plugins' abilities are left as registered.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function watch_failures( $args, $name = '' ) {
		if ( ! is_array( $args ) || 0 !== strpos( (string) $name, Registry::PREFIX ) || ! isset( $args['execute_callback'] ) || ! is_callable( $args['execute_callback'] ) ) {
			return $args;
		}
		if ( is_array( $args['output_schema']['properties'] ?? null ) && false === ( $args['output_schema']['additionalProperties'] ?? true ) ) {
			// WordPress turns a result with a field the schema doesn't allow into an error.
			$args['output_schema']['properties'] += array( Write::HISTORY_NOTE => array( 'type' => 'string' ) );
		}
		$callback                 = $args['execute_callback'];
		$args['execute_callback'] = static function ( ...$call ) use ( $callback, $name ) {
			++self::$running;
			try {
				$result = Write::with_history_note(
					static function () use ( $callback, $call ) {
						return $callback( ...$call );
					}
				);
			} catch ( \Throwable $e ) {
				Guard::end_call( (string) $name );
				throw $e;
			} finally {
				--self::$running;
			}
			if ( is_wp_error( $result ) ) {
				Guard::end_call( (string) $name );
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
		if ( self::take_inner( (string) $name, $input ) ) {
			self::$inner_passed = (string) $name;
			self::$passed       = '';
			return $pre;
		}
		$error = self::check( (string) $name, $input );
		if ( null !== $error ) {
			Guard::end_call( (string) $name );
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
		if ( self::$inner_passed === (string) $name || self::take_inner( (string) $name, $input ) ) {
			self::$inner_passed  = '';
			self::$inner_running = (string) $name;
			self::$unlogged      = true;
			return;
		}
		$error = self::check( (string) $name, $input );
		if ( null !== $error ) {
			Guard::end_call( (string) $name );
			self::$refusal = $error;
			$data          = $error->get_error_data();
			throw new GuardException( substr( $error->get_error_code(), strlen( 'site_switchboard_' ) ), $error->get_error_message(), isset( $data['approval_id'] ) ? (int) $data['approval_id'] : null ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- reported to the MCP client as a JSON error, never printed as HTML.
		}
	}

	/**
	 * @param mixed $name
	 */
	public static function after_execute( $name = '' ): void {
		if ( '' !== self::$inner_running && self::$inner_running === (string) $name ) {
			self::$inner_running = '';
			return;
		}
		Guard::end_call( (string) $name );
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
		Guard::begin_call( $ability, self::$running > 0 );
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
