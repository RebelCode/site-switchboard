<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\RestRead;
use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Digest\Digest;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

defined( 'ABSPATH' ) || exit;

final class Actions {

	public const UNDO_CHANGE    = 'site_switchboard_undo_change';
	public const UNDO_SESSION   = 'site_switchboard_undo_session';
	public const DECIDE         = 'site_switchboard_decide_approval';
	public const SAVE_TOOLS     = 'site_switchboard_save_tools';
	public const READ_ONLY      = 'site_switchboard_read_only_mode';
	public const SAVE_SETTINGS  = 'site_switchboard_save_settings';
	public const KILL_SWITCH    = 'site_switchboard_kill_switch';
	public const EXPORT_AUDIT   = 'site_switchboard_export_audit';
	public const RUN_MIGRATION  = 'site_switchboard_run_migration';
	public const DEACTIVATE_SRC = 'site_switchboard_deactivate_source';
	public const DISMISS_MIGRATE = 'site_switchboard_dismiss_migration';
	public const START_RUN       = 'site_switchboard_start_run';
	public const END_RUN         = 'site_switchboard_end_run';
	public const SAVE_DIGEST     = 'site_switchboard_save_digest';
	public const TEST_DIGEST     = 'site_switchboard_test_digest';
	public const SAVE_APPROVAL_MAIL = 'site_switchboard_save_approval_mail';

	public static function boot(): void {
		foreach ( self::all() as $action ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, 'handle_' . substr( $action, strlen( 'site_switchboard_' ) ) ) );
		}
	}

	/**
	 * @return array<int,string>
	 */
	public static function all(): array {
		return array( self::UNDO_CHANGE, self::UNDO_SESSION, self::DECIDE, self::SAVE_TOOLS, self::READ_ONLY, self::SAVE_SETTINGS, self::KILL_SWITCH, self::EXPORT_AUDIT, self::RUN_MIGRATION, self::DEACTIVATE_SRC, self::DISMISS_MIGRATE, self::START_RUN, self::END_RUN, self::SAVE_DIGEST, self::TEST_DIGEST, self::SAVE_APPROVAL_MAIL );
	}

	public static function authorize( string $action ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'site-switchboard' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * @param array<string,scalar> $args
	 */
	private static function finish( string $page, array $args ): void {
		wp_safe_redirect( Screens::url( $page, $args ) );
		exit;
	}

	public static function handle_undo_change(): void {
		self::authorize( self::UNDO_CHANGE );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$change_id = isset( $_POST['change_id'] ) ? absint( wp_unslash( $_POST['change_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$force = ! empty( $_POST['force'] );
		$ok    = $change_id > 0 && Journal::undo_change( $change_id, $force );
		if ( ! $ok && Journal::ERROR_CHANGED_SINCE === Journal::last_error() ) {
			self::finish(
				'activity',
				array(
					'site_switchboard_notice'   => 'undo_conflict',
					'site_switchboard_conflict' => $change_id,
				)
			);
		}
		if ( ! $ok && Journal::ERROR_COUPON_PUBLISHED === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_coupon_published' ) );
		}
		if ( ! $ok && Journal::ERROR_COUPON_SCHEDULED === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_coupon_scheduled' ) );
		}
		if ( ! $ok && Journal::ERROR_COUPON_UNPUBLISHED === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_coupon_unpublished' ) );
		}
		if ( ! $ok && Journal::ERROR_CODE_IN_USE === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_code_in_use' ) );
		}
		if ( ! $ok && Journal::ERROR_CODE_NOT_ALLOWED === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_code_not_allowed' ) );
		}
		if ( ! $ok && Journal::ERROR_TRASH_OFF === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_trash_off' ) );
		}
		if ( ! $ok && Journal::ERROR_BUSY === Journal::last_error() ) {
			self::finish( 'activity', array( 'site_switchboard_notice' => 'undo_busy' ) );
		}
		self::finish( 'activity', array( 'site_switchboard_notice' => $ok ? 'undone' : 'undo_failed' ) );
	}

	public static function handle_undo_session(): void {
		self::authorize( self::UNDO_SESSION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$session = isset( $_POST['session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : '';
		$undone  = Journal::undo_session( $session );
		$skipped = Journal::last_skipped();
		if ( $skipped ) {
			set_transient( ActivityScreen::REPORT_TRANSIENT . get_current_user_id(), $skipped, 10 * MINUTE_IN_SECONDS );
			self::finish( 'activity', array( 'site_switchboard_notice' => $undone ? 'session_partial' : 'session_conflict' ) );
		}
		self::finish( 'activity', array( 'site_switchboard_notice' => $undone ? 'session_undone' : 'session_nothing' ) );
	}

	public static function handle_decide_approval(): void {
		self::authorize( self::DECIDE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$id       = isset( $_POST['approval_id'] ) ? absint( wp_unslash( $_POST['approval_id'] ) ) : 0;
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$approve = in_array( $decision, array( 'approve', 'approve_session' ), true );
		$status  = $approve ? Guard::STATUS_APPROVED : ( 'reject' === $decision ? Guard::STATUS_REJECTED : '' );
		$scope   = 'approve_session' === $decision ? Guard::SCOPE_SESSION : Guard::SCOPE_ONCE;
		$ok      = $id > 0 && '' !== $status && Guard::decide( $id, $status, get_current_user_id(), $scope );
		$notice  = $ok ? ( 'approve_session' === $decision ? 'approved_session' : ( $approve ? 'approved' : 'rejected' ) ) : 'decide_failed';
		self::finish( 'approvals', array( 'site_switchboard_notice' => $notice ) );
	}

	public static function handle_start_run(): void {
		self::authorize( self::START_RUN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$profile_id = isset( $_POST['profile_id'] ) ? absint( wp_unslash( $_POST['profile_id'] ) ) : 0;
		$hours      = isset( $_POST['hours'] ) ? absint( wp_unslash( $_POST['hours'] ) ) : Grants::DEFAULT_RUN_HOURS;
		$limited    = isset( $_POST['coverage'] ) && 'list' === sanitize_key( wp_unslash( $_POST['coverage'] ) );
		$abilities  = isset( $_POST['abilities'] ) && is_array( $_POST['abilities'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', wp_unslash( $_POST['abilities'] ) ), 'strlen' ) ) : array();
		$confirmed  = ! empty( $_POST['confirm_production'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $limited && ! $abilities ) {
			self::finish( 'approvals', array( 'site_switchboard_notice' => 'run_no_abilities' ) );
		}
		$result = Grants::start_run( $profile_id, max( 1, $hours ) * HOUR_IN_SECONDS, $limited ? $abilities : array(), get_current_user_id(), $confirmed );
		self::finish( 'approvals', array( 'site_switchboard_notice' => is_wp_error( $result ) ? 'run_failed' : 'run_started' ) );
	}

	public static function handle_end_run(): void {
		self::authorize( self::END_RUN );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$run_id = isset( $_POST['run_id'] ) ? absint( wp_unslash( $_POST['run_id'] ) ) : 0;
		Grants::end_run( $run_id, get_current_user_id() );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$back = isset( $_POST['_wp_http_referer'] ) ? esc_url_raw( wp_unslash( $_POST['_wp_http_referer'] ) ) : '';
		wp_safe_redirect( '' !== $back ? add_query_arg( 'site_switchboard_notice', 'run_ended', $back ) : Screens::url( 'approvals', array( 'site_switchboard_notice' => 'run_ended' ) ) );
		exit;
	}

	public static function handle_save_tools(): void {
		self::authorize( self::SAVE_TOOLS );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$enabled    = isset( $_POST['enabled'] ) && is_array( $_POST['enabled'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['enabled'] ) ) : array();
		$candidates = Server::candidate_tools();
		$held       = Gate::held();
		$released   = array_values( array_intersect( $held, $enabled ) );
		$still_held = array_values( array_diff( $held, $released ) );
		$keep       = array_diff( (array) Settings::get( 'disabled_abilities' ), $candidates );
		$off        = array_diff( $candidates, $enabled, $still_held );
		Settings::update(
			array(
				'disabled_abilities' => array_values( array_merge( $keep, $off ) ),
				'held_abilities'     => $still_held,
			)
		);
		Screens::log(
			'tools_changed',
			array(
				'disabled' => array_values( $off ),
				'enabled'  => $released,
			)
		);
		self::finish( 'tools', array( 'site_switchboard_notice' => 'tools_saved' ) );
	}

	public static function handle_read_only_mode(): void {
		self::authorize( self::READ_ONLY );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$on = ! empty( $_POST['read_only'] );
		Settings::update( array( 'read_only_mode' => $on ) );
		Screens::log( $on ? 'read_only_on' : 'read_only_off' );
		self::finish( 'tools', array( 'site_switchboard_notice' => $on ? 'readonly_on' : 'readonly_off' ) );
	}

	public static function handle_kill_switch(): void {
		self::authorize( self::KILL_SWITCH );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$on = ! empty( $_POST['kill_switch'] );
		Settings::update( array( 'kill_switch' => $on ) );
		if ( $on ) {
			Grants::end_all_runs( get_current_user_id(), 'kill_switch' );
		}
		Screens::log( $on ? 'kill_switch_on' : 'kill_switch_off' );
		self::finish( 'settings', array( 'site_switchboard_notice' => $on ? 'kill_on' : 'kill_off' ) );
	}

	public static function handle_save_settings(): void {
		self::authorize( self::SAVE_SETTINGS );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$roles = array_keys( wp_roles()->get_names() );
		$role  = isset( $_POST['role_ceiling_default'] ) ? sanitize_key( wp_unslash( $_POST['role_ceiling_default'] ) ) : 'editor';
		$int   = static function ( string $key, int $default, int $max ): int {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			return isset( $_POST[ $key ] ) ? min( $max, absint( wp_unslash( $_POST[ $key ] ) ) ) : $default;
		};
		$values = array(
			'role_ceiling_default'          => in_array( $role, $roles, true ) ? $role : 'editor',
			'ceiling_unfiltered_html'       => ! empty( $_POST['ceiling_unfiltered_html'] ),
			'share_customer_contact'        => ! empty( $_POST['share_customer_contact'] ),
			'rest_read_routes'              => self::route_lines( isset( $_POST['rest_read_routes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rest_read_routes'] ) ) : '' ),
			'calls_per_minute'              => $int( 'calls_per_minute', 60, 100000 ),
			'writes_per_session'            => $int( 'writes_per_session', 200, 100000 ),
			'media_upload_max_mb'           => max( 1, $int( 'media_upload_max_mb', 10, 2048 ) ),
			'audit_retention_days'          => $int( 'audit_retention_days', 90, 3650 ),
			'approval_ttl'                  => max( 1, $int( 'approval_ttl_hours', 24, 720 ) ) * HOUR_IN_SECONDS,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		Settings::update( $values );
		Screens::log( 'settings_changed', $values );
		self::finish( 'settings', array( 'site_switchboard_notice' => 'settings_saved' ) );
	}

	public static function handle_save_digest(): void {
		self::authorize( self::SAVE_DIGEST );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$day    = isset( $_POST['digest_day'] ) ? sanitize_key( wp_unslash( $_POST['digest_day'] ) ) : 'monday';
		$hour   = isset( $_POST['digest_hour'] ) ? min( 23, absint( wp_unslash( $_POST['digest_hour'] ) ) ) : 8;
		$typed  = isset( $_POST['digest_recipients'] ) ? sanitize_textarea_field( wp_unslash( $_POST['digest_recipients'] ) ) : '';
		$tokens = preg_split( '/[\s,;]+/', $typed, -1, PREG_SPLIT_NO_EMPTY );
		$tokens = is_array( $tokens ) ? $tokens : array();
		$values = array(
			'digest_enabled'    => ! empty( $_POST['digest_enabled'] ) ? 'on' : 'off',
			'digest_day'        => $day,
			'digest_hour'       => $hour,
			'digest_recipients' => Settings::valid_emails( $tokens ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		Settings::update( $values );
		Screens::log( 'settings_changed', $values );
		$dropped = count( $tokens ) > count( array_unique( array_map( 'strtolower', $values['digest_recipients'] ) ) );
		self::finish( 'settings', array( 'site_switchboard_notice' => $dropped ? 'digest_invalid' : 'digest_saved' ) );
	}

	public static function handle_save_approval_mail(): void {
		self::authorize( self::SAVE_APPROVAL_MAIL );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$users  = isset( $_POST['approval_email_users'] ) && is_array( $_POST['approval_email_users'] ) ? array_map( 'absint', wp_unslash( $_POST['approval_email_users'] ) ) : array();
		$typed  = isset( $_POST['approval_email_external'] ) ? sanitize_textarea_field( wp_unslash( $_POST['approval_email_external'] ) ) : '';
		$tokens = preg_split( '/[\s,;]+/', $typed, -1, PREG_SPLIT_NO_EMPTY );
		$tokens = is_array( $tokens ) ? $tokens : array();
		$users  = array_values( array_filter( $users, static fn( $id ) => $id > 0 && user_can( $id, Menu::CAPABILITY ) ) );
		$values = array(
			'approval_email'          => ! empty( $_POST['approval_email'] ),
			'approval_email_users'    => $users,
			'approval_email_external' => Settings::valid_emails( $tokens ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $values['approval_email'] && ! $values['approval_email_users'] && ! $values['approval_email_external'] ) {
			$values['approval_email_users'] = array( get_current_user_id() );
		}
		Settings::update( $values );
		Screens::log( 'settings_changed', $values );
		$dropped = count( $tokens ) > count( array_unique( array_map( 'strtolower', $values['approval_email_external'] ) ) );
		self::finish( 'settings', array( 'site_switchboard_notice' => $dropped ? 'approval_mail_invalid' : 'approval_mail_saved' ) );
	}

	public static function handle_test_digest(): void {
		self::authorize( self::TEST_DIGEST );
		$user = wp_get_current_user();
		$sent = is_email( $user->user_email ) && Digest::send( array( $user->user_email ), true );
		self::finish( 'settings', array( 'site_switchboard_notice' => $sent ? 'digest_test_sent' : 'digest_test_failed' ) );
	}

	/**
	 * @return array<int,string>
	 */
	private static function route_lines( string $text ): array {
		$routes = array();
		foreach ( preg_split( '/[\r\n]+/', $text ) ?: array() as $line ) {
			$route = RestRead::normalise( trim( $line ) );
			if ( null !== $route && '/' !== $route ) {
				$routes[] = $route;
			}
		}
		return array_values( array_unique( $routes ) );
	}

	public static function handle_run_migration(): void {
		self::authorize( self::RUN_MIGRATION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$source = isset( $_POST['source'] ) ? Registry::get( sanitize_key( wp_unslash( $_POST['source'] ) ) ) : null;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$only     = isset( $_POST['sections'] ) && is_array( $_POST['sections'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['sections'] ) ) : array();
		$reviewed = isset( $_POST['plan'] ) ? sanitize_key( wp_unslash( $_POST['plan'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( null === $source || ! $source->detect() ) {
			self::finish( 'migrate', array( 'site_switchboard_notice' => 'migrate_failed' ) );
		}
		$plan = $source->plan();
		if ( ! hash_equals( $plan->digest(), $reviewed ) ) {
			self::finish( 'migrate', array( 'site_switchboard_notice' => 'migrate_changed' ) );
		}
		$only = array_values( array_intersect( $plan->section_ids(), $only ) );
		if ( ! $only ) {
			self::finish( 'migrate', array( 'site_switchboard_notice' => 'migrate_nothing' ) );
		}
		$report = $source->run(
			$plan,
			array(
				'only'       => $only,
				'time_limit' => 20,
			)
		);
		self::finish( 'migrate', array( 'site_switchboard_notice' => $report->complete() ? 'migrated' : 'migrate_partial' ) );
	}

	public static function handle_deactivate_source(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'site-switchboard' ), '', array( 'response' => 403 ) );
		}
		self::authorize( self::DEACTIVATE_SRC );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$source = isset( $_POST['source'] ) ? Registry::get( sanitize_key( wp_unslash( $_POST['source'] ) ) ) : null;
		$file   = null !== $source ? $source->plugin_file() : '';
		if ( '' === $file ) {
			self::finish( 'migrate', array( 'site_switchboard_notice' => 'source_off_fail' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( $file );
		Screens::log( 'migration_source_deactivated', array( 'source' => $source->id() ) );
		self::finish( 'migrate', array( 'site_switchboard_notice' => is_plugin_active( $file ) ? 'source_off_fail' : 'source_off' ) );
	}

	public static function handle_dismiss_migration(): void {
		self::authorize( self::DISMISS_MIGRATE );
		State::dismiss( get_current_user_id() );
		wp_safe_redirect( wp_get_referer() ? (string) wp_get_referer() : Screens::url( 'migrate' ) );
		exit;
	}

	public static function handle_export_audit(): void {
		self::authorize( self::EXPORT_AUDIT );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- authorize() checked the nonce.
		$filters = AuditQuery::filters(
			array(
				'event'  => isset( $_GET['event'] ) ? sanitize_key( wp_unslash( $_GET['event'] ) ) : '',
				'client' => isset( $_GET['client'] ) ? sanitize_text_field( wp_unslash( $_GET['client'] ) ) : '',
				'user'   => isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0,
				'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
				'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$csv = AuditQuery::csv( $filters );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="site-switchboard-audit-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/csv download with nosniff, not HTML; AuditQuery::csv() quotes every field and neutralises leading formula characters.
		exit;
	}
}
