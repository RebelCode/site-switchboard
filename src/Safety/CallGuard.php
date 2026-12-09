<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Compat;
use RebelCode\SiteSwitchboard\Profiles\Profiles;

defined( 'ABSPATH' ) || exit;

final class CallGuard {

	/**
	 * Every tool call counts toward the per-minute limit, and bridged
	 * abilities that change things pass through Guard like our own. One
	 * without annotations counts as a destructive write.
	 *
	 * @param mixed  $args
	 * @param string $tool_name
	 * @param mixed  $tool
	 * @return mixed
	 */
	public static function before_call( $args, $tool_name = '', $tool = null ) {
		if ( null === Context::current() || ! is_array( $args ) ) {
			return $args;
		}

		$error = self::guard_ability( Compat::ability_of( $tool ), $args );
		return $error ?? $args;
	}

	/**
	 * The limit, profile and approval checks for one call. Runs from the
	 * ability execution hooks, so it applies whichever adapter routed the call.
	 *
	 * @param array<mixed> $args
	 */
	public static function guard_ability( string $ability, array $args, bool $count = true ): ?\WP_Error {
		try {
			if ( $count ) {
				Guard::count_call( $ability );
			}
			if ( '' !== $ability && ! Profiles::allows( $ability ) ) {
				throw new GuardException( GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'site-switchboard' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the MCP client as a JSON error, never printed as HTML.
			}
			if ( '' !== $ability && ! Catalog::is_ours( $ability ) ) {
				$object = Catalog::ability( $ability );
				if ( $object && ! Catalog::ability_is_readonly( $object ) ) {
					// Nothing can undo another plugin's write, so a destructive one asks every time, even in a trusted run.
					$destructive = Catalog::ability_is_destructive( $object );
					Guard::check( $ability, $args, $destructive, $destructive );
				}
			}
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}

		return null;
	}

	/**
	 * @param mixed $result
	 * @return mixed
	 */
	public static function after_call( $result ) {
		Guard::end_call();
		return $result;
	}
}
