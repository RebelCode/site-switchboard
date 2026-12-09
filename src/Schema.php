<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const VERSION        = 10;
	public const VERSION_OPTION = 'site_switchboard_db_version';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'site_switchboard_' . $name;
	}

	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		$previous = (int) get_option( self::VERSION_OPTION, 0 );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$changes = self::table( 'changes' );
		$approve = self::table( 'approvals' );
		$audit   = self::table( 'audit' );
		$grants  = self::table( 'grants' );
		$links   = self::table( 'approval_links' );
		$counter = self::table( 'counters' );

		dbDelta(
			"CREATE TABLE {$changes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ability varchar(191) NOT NULL DEFAULT '',
				object_type varchar(64) NOT NULL DEFAULT '',
				object_id varchar(191) NOT NULL DEFAULT '',
				`before` longtext NULL,
				`after` longtext NULL,
				created_at datetime NOT NULL,
				undone_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY session_id (session_id),
				KEY object_ref (object_type,object_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$approve} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				grant_key varchar(64) NOT NULL DEFAULT '',
				mode varchar(32) NOT NULL DEFAULT 'ask',
				forced tinyint(1) unsigned NOT NULL DEFAULT 0,
				scope varchar(16) NOT NULL DEFAULT 'once',
				tier varchar(16) NOT NULL DEFAULT '',
				writes int(10) unsigned NOT NULL DEFAULT 1,
				ability varchar(191) NOT NULL DEFAULT '',
				input longtext NULL,
				input_hash char(64) NOT NULL DEFAULT '',
				state_version char(64) NOT NULL DEFAULT '',
				preview longtext NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL,
				decided_by bigint(20) unsigned NULL DEFAULT NULL,
				decided_at datetime NULL DEFAULT NULL,
				decided_via varchar(16) NOT NULL DEFAULT '',
				decided_email varchar(191) NOT NULL DEFAULT '',
				notice varchar(16) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY status (status),
				KEY notice (notice),
				KEY session_id (session_id),
				KEY input_hash (input_hash)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$audit} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event varchar(64) NOT NULL DEFAULT '',
				session_id varchar(191) NOT NULL DEFAULT '',
				client_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				data longtext NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY event (event),
				KEY session_id (session_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$grants} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(16) NOT NULL DEFAULT 'session',
				profile_id bigint(20) unsigned NOT NULL DEFAULT 0,
				session_id varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client_id varchar(191) NOT NULL DEFAULT '',
				ability varchar(191) NOT NULL DEFAULT '',
				tier varchar(16) NOT NULL DEFAULT '',
				abilities longtext NULL,
				max_writes int(10) unsigned NOT NULL DEFAULT 0,
				writes int(10) unsigned NOT NULL DEFAULT 0,
				approval_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				ended_at datetime NULL DEFAULT NULL,
				ended_by bigint(20) unsigned NULL DEFAULT NULL,
				ended_reason varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY lookup (kind,profile_id,expires_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$links} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				approval_id bigint(20) unsigned NOT NULL DEFAULT 0,
				action varchar(16) NOT NULL DEFAULT '',
				recipient varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				token_hash char(64) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				used_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY approval_id (approval_id),
				KEY recipient (recipient),
				KEY expires_at (expires_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$counter} (
				bucket varchar(191) NOT NULL DEFAULT '',
				used int(10) unsigned NOT NULL DEFAULT 0,
				expires_at datetime NOT NULL,
				PRIMARY KEY  (bucket),
				KEY expires_at (expires_at)
			) {$charset};"
		);

		do_action( 'site_switchboard_schema_install', self::VERSION );

		if ( $previous > 0 && $previous < 6 ) {
			self::keep_bridging();
		}
		if ( $previous > 0 && $previous < 7 ) {
			Safety\Grants::migrate_tool_grants();
		}
		if ( $previous > 0 && $previous < 10 ) {
			Safety\Guard::backfill_input_hashes();
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Other plugins' abilities used to be served by default. A site updating
	 * from before that changed, with agents already connected and the setting
	 * never saved, keeps serving them, so its agents don't lose tools.
	 */
	private static function keep_bridging(): void {
		$stored = get_option( Settings::OPTION, array() );
		if ( is_array( $stored ) && array_key_exists( 'bridge_public_abilities', $stored ) ) {
			return;
		}
		if ( self::has_connections() ) {
			Settings::update( array( 'bridge_public_abilities' => true ) );
		}
	}

	public static function has_connections(): bool {
		global $wpdb;
		if ( ToolGate\Gate::connections() ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE revoked_at IS NULL', self::table( 'oauth_grants' ) ) ) > 0 ) {
			return true;
		}
		$users = get_users(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs once, on upgrade.
				'meta_key' => Auth\AppPasswordAuth::META,
				'fields'   => 'ID',
				'number'   => 1,
			)
		);
		return ! empty( $users );
	}
}
