<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Digest;

use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Digest {

	public const HOOK = 'site_switchboard_weekly_digest';

	public static function boot(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'reschedule' ) );
		add_action( 'add_option_' . Settings::OPTION, array( __CLASS__, 'reschedule' ) );
	}

	public static function enabled(): bool {
		$mode = (string) Settings::get( 'digest_enabled' );
		if ( 'on' === $mode || 'off' === $mode ) {
			return 'on' === $mode;
		}
		return Schema::has_connections();
	}

	/**
	 * @return array<int,string>
	 */
	public static function recipients(): array {
		$list = Settings::valid_emails( Settings::get( 'digest_recipients' ) );
		if ( $list ) {
			return $list;
		}
		$admin = sanitize_email( (string) get_bloginfo( 'admin_email' ) );
		return is_email( $admin ) ? array( $admin ) : array();
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && self::enabled() ) {
			wp_schedule_single_event( self::next_run(), self::HOOK );
		}
	}

	public static function reschedule(): void {
		self::clear();
		if ( self::enabled() ) {
			wp_schedule_single_event( self::next_run(), self::HOOK );
		}
	}

	public static function clear(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function next_run( ?int $now = null ): int {
		$now  = $now ?? time();
		$zone = wp_timezone();
		$days = array_flip( Settings::DIGEST_DAYS );
		$want = (int) ( $days[ (string) Settings::get( 'digest_day' ) ] ?? 0 );
		$hour = (int) Settings::get( 'digest_hour' );

		$local = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		$ahead = ( $want - ( (int) $local->format( 'N' ) - 1 ) + 7 ) % 7;
		$run   = $local->modify( '+' . $ahead . ' days' )->setTime( $hour, 0, 0 );
		if ( $run->getTimestamp() <= $now ) {
			$run = $local->modify( '+' . ( $ahead + 7 ) . ' days' )->setTime( $hour, 0, 0 );
		}
		return $run->getTimestamp();
	}

	/**
	 * Cron callback. Queues next week's digest first, so a failure while
	 * building or sending this one doesn't end the schedule.
	 */
	public static function run(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && self::enabled() ) {
			wp_schedule_single_event( self::next_run(), self::HOOK );
		}
		if ( self::enabled() ) {
			self::send( self::recipients() );
		}
	}

	/**
	 * @param array<int,string> $to
	 * @return bool Whether an email went out. False when there was nothing to report, unless $force is set.
	 */
	public static function send( array $to, bool $force = false ): bool {
		if ( ! $to ) {
			return false;
		}
		$report = Report::build( time() );
		if ( $report['empty'] && ! $force ) {
			return false;
		}

		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = Renderer::subject( $report, $site );
		$text    = Renderer::text( $report, $site );
		$alt     = static function ( $mailer ) use ( $text ): void {
			$mailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};

		add_action( 'phpmailer_init', $alt );
		try {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- one weekly email to the site's admins, opt-in.
			return wp_mail( $to, $subject, Renderer::html( $report, $site ), array( 'Content-Type: text/html; charset=UTF-8' ) );
		} finally {
			remove_action( 'phpmailer_init', $alt );
		}
	}
}
