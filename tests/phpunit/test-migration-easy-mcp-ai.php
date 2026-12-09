<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\MigrateScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Sources\EasyMcpAi;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Migrate_Redirected extends \RuntimeException {}

class Test_Migration_Easy_Mcp_Ai extends TestCase {

	private const TABLES = array( 'audit_log', 'change_log', 'tokens', 'oauth_clients', 'oauth_access_tokens' );

	private EasyMcpAi $source;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'easy_mcp_ai_';

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}audit_log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_id bigint(20) unsigned NOT NULL,
				tool_name varchar(255) NOT NULL,
				arguments longtext DEFAULT NULL,
				result_status varchar(20) NOT NULL DEFAULT 'success',
				ip_address varchar(45) DEFAULT NULL,
				auth_source varchar(16) DEFAULT NULL,
				wp_user_id bigint(20) unsigned DEFAULT NULL,
				oauth_client_id varchar(191) DEFAULT NULL,
				duration_ms int(10) unsigned DEFAULT NULL,
				approval_id varchar(36) DEFAULT NULL,
				approved_by bigint(20) unsigned DEFAULT NULL,
				approved_via varchar(16) DEFAULT NULL,
				approved_at datetime DEFAULT NULL,
				error_message text DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}change_log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				audit_id bigint(20) unsigned DEFAULT NULL,
				auth_source varchar(16) NOT NULL DEFAULT 'legacy',
				token_id bigint(20) unsigned NOT NULL DEFAULT 0,
				oauth_client_id varchar(191) DEFAULT NULL,
				wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				tool_name varchar(255) NOT NULL,
				action varchar(16) NOT NULL,
				object_type varchar(64) NOT NULL,
				object_id varchar(191) NOT NULL,
				object_subtype varchar(64) DEFAULT NULL,
				before_value longtext DEFAULT NULL,
				after_value longtext DEFAULT NULL,
				changed_fields text DEFAULT NULL,
				revision_id bigint(20) unsigned DEFAULT NULL,
				truncated tinyint(1) NOT NULL DEFAULT 0,
				capture_mode varchar(16) DEFAULT NULL,
				ip_address varchar(45) DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}tokens (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				name varchar(255) NOT NULL,
				token_hash varchar(64) NOT NULL,
				token_prefix varchar(14) NOT NULL,
				allowed_tools longtext NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				site_host_hash varchar(64) DEFAULT NULL,
				last_used_at datetime DEFAULT NULL,
				expires_at datetime DEFAULT NULL,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				unattended tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_clients (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(64) NOT NULL,
				client_name varchar(255) NOT NULL,
				redirect_uris longtext NOT NULL,
				grant_types varchar(255) NOT NULL,
				response_types varchar(255) NOT NULL,
				scope varchar(255) NOT NULL DEFAULT '',
				client_secret_hash char(64) DEFAULT NULL,
				token_endpoint_auth_method varchar(32) NOT NULL DEFAULT 'none',
				created_at datetime NOT NULL,
				created_by_ip varchar(45) NOT NULL DEFAULT '',
				is_active tinyint(1) NOT NULL DEFAULT 1,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_access_tokens (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_hash char(64) NOT NULL,
				refresh_hash char(64) DEFAULT NULL,
				client_id varchar(64) NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				resource text NOT NULL,
				scope text NOT NULL,
				expires_at datetime NOT NULL,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'easy_mcp_ai_' . $table );
		}
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'easy_mcp_ai_' . $table );
		}
		delete_option( State::OPTION );
		$this->source = new EasyMcpAi();
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new Migrate_Redirected( (string) $location );
			}
		);
	}

	public function tear_down(): void {
		$_POST = $_GET = $_REQUEST = array();
		parent::tear_down();
	}

	private function tbl( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'easy_mcp_ai_' . $name;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function audit( array $row = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'audit_log' ),
			array_merge(
				array(
					'token_id'      => 1,
					'tool_name'     => 'wp_get_post',
					'arguments'     => '{"post_id":5}',
					'result_status' => 'success',
					'ip_address'    => '203.0.113.9',
					'auth_source'   => 'oauth',
					'wp_user_id'    => $this->admin_id,
					'duration_ms'   => 12,
					'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
				),
				$row
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function change( array $row = array() ): int {
		global $wpdb;
		$data = array_merge(
				array(
					'wp_user_id'     => $this->admin_id,
					'tool_name'      => 'wp_update_post',
					'action'         => 'update',
					'object_type'    => 'post',
					'object_id'      => '7',
					'object_subtype' => 'post',
					'before_value'   => '{"post_title":"Old","post_status":"draft"}',
					'after_value'    => '{"post_title":"New","post_status":"draft"}',
					'capture_mode'   => 'hooked',
					'ip_address'     => '203.0.113.9',
					'created_at'     => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
				),
				$row
			);
		$wpdb->insert( $this->tbl( 'change_log' ), $data, array_fill( 0, count( $data ), '%s' ) );
		return (int) $wpdb->insert_id;
	}

	private function option_change( string $name, $before, $after, array $extra = array() ): int {
		return $this->change(
			array_merge(
				array(
					'tool_name'      => 'wp_update_site_settings',
					'object_type'    => 'option',
					'object_id'      => $name,
					'object_subtype' => $name,
					'before_value'   => wp_json_encode( array( 'name' => $name, 'value' => $before ) ),
					'after_value'    => wp_json_encode( array( 'name' => $name, 'value' => $after ) ),
					'changed_fields' => '["value"]',
				),
				$extra
			)
		);
	}

	private function source_snapshot(): string {
		global $wpdb;
		$out = array();
		foreach ( self::TABLES as $table ) {
			$out[ $table ] = $wpdb->get_results( 'SELECT * FROM ' . $this->tbl( $table ) . ' ORDER BY id', ARRAY_A );
		}
		$out['options'] = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'easy\\_mcp\\_ai\\_%' ORDER BY option_name", ARRAY_A );
		return md5( serialize( $out ) );
	}

	private function our_state(): string {
		global $wpdb;
		return md5(
			serialize(
				array(
					get_option( Settings::OPTION ),
					get_option( State::OPTION ),
					$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ) . ' ORDER BY id', ARRAY_A ),
					$wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ) . ' ORDER BY id', ARRAY_A ),
				)
			)
		);
	}

	private function run_action( string $action, array $data = array() ): string {
		$_POST = $_REQUEST = array_merge( $data, array( '_wpnonce' => wp_create_nonce( $action ) ) );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( Migrate_Redirected $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Action did not redirect.' );
	}

	public function test_registered_and_detected_from_tables_alone(): void {
		$this->assertArrayHasKey( 'easy-mcp-ai', Registry::sources() );
		$this->assertFalse( $this->source->is_active() );
		$this->assertTrue( $this->source->detect(), 'tables left behind are enough' );
		$this->assertArrayHasKey( 'easy-mcp-ai', Registry::detected() );
	}

	public function test_settings_are_mapped(): void {
		update_option( 'easy_mcp_ai_paused', '1' );
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		update_option( 'easy_mcp_ai_audit_log_retention', 30 );
		update_option( 'easy_mcp_ai_oauth_min_capability', 'manage_options' );

		$plan = $this->source->plan();
		$this->assertSame( 4, $plan->sections['settings']['counts']['to_change'] );

		$report = $this->source->run( $plan );
		$this->assertSame( 4, $report->sections['settings']['imported'] );

		$this->assertTrue( Settings::get( 'kill_switch' ) );
		$this->assertSame( 120, Settings::get( 'calls_per_minute' ) );
		$this->assertSame( 30, Settings::get( 'audit_retention_days' ) );
		$this->assertSame( 'administrator', Settings::get( 'role_ceiling_default' ) );
	}

	private function migrated_profile(): ?array {
		foreach ( \RebelCode\SiteSwitchboard\Profiles\Repository::all() as $profile ) {
			if ( 'migrated-easy-mcp-ai' === $profile['origin'] ) {
				return $profile;
			}
		}
		return null;
	}

	public function test_the_migrated_profile_carries_the_sources_lack_of_edit_holds(): void {
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		$plan  = $this->source->plan();
		$items = wp_list_pluck( $plan->sections['settings']['items'], 'to', 'label' );
		$this->assertSame( 'off', $items['Edits to published content need approval'] ?? null );

		$this->source->run( $plan );
		$profile = $this->migrated_profile();
		$this->assertNotNull( $profile );
		$this->assertFalse( $profile['approve_published_edits'] );
		$this->assertSame( 120, $profile['calls_per_minute'] );
	}

	public function test_a_source_that_held_edits_leaves_the_migrated_profile_asking(): void {
		update_option( 'easy_mcp_ai_approval_required', true );
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		$plan = $this->source->plan();
		$this->assertArrayNotHasKey( 'Edits to published content need approval', wp_list_pluck( $plan->sections['settings']['items'], 'to', 'label' ) );
		$this->source->run( $plan );
		$this->assertTrue( $this->migrated_profile()['approve_published_edits'] );
	}

	public function test_a_dry_run_creates_no_profile(): void {
		$this->source->run( $this->source->plan(), array( 'dry_run' => true ) );
		$this->assertNull( $this->migrated_profile() );
	}

	public function test_settings_that_are_not_stored_or_are_off_change_nothing(): void {
		update_option( 'easy_mcp_ai_paused', '0' );
		Settings::update( array( 'kill_switch' => true ) );
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->source->run( $plan );
		$this->assertTrue( Settings::get( 'kill_switch' ), 'a paused source never turns our kill switch off' );
		$this->assertSame( 60, Settings::get( 'calls_per_minute' ) );
	}

	public function test_dry_run_writes_nothing_and_source_is_untouched(): void {
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		update_option( 'easy_mcp_ai_disabled_tools', array( 'wp_update_post' ) );
		update_option( 'easy_mcp_ai_enabled_abilities', array() );
		$this->audit();
		$this->change();
		$this->option_change( 'blogname', 'A', 'B' );

		$source_before = $this->source_snapshot();
		$ours_before   = $this->our_state();

		$report = $this->source->run( $this->source->plan(), array( 'dry_run' => true ) );

		$this->assertTrue( $report->dry_run );
		$this->assertSame( $ours_before, $this->our_state(), 'a dry run writes nothing' );
		$this->assertSame( $source_before, $this->source_snapshot() );
		$this->assertSame( 3, $report->sections['history']['imported'], 'the report still says what would be imported' );
	}

	public function test_a_real_run_leaves_the_source_data_untouched(): void {
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		update_option( 'easy_mcp_ai_disabled_tools', array( 'wp_update_post' ) );
		$this->audit();
		$this->change();
		$this->option_change( 'blogname', 'A', 'B' );
		global $wpdb;
		$wpdb->insert( $this->tbl( 'tokens' ), array( 'name' => 'Desk', 'token_hash' => str_repeat( 'a', 64 ), 'token_prefix' => 'wpmcp_abc', 'allowed_tools' => '[]', 'wp_user_id' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ) );

		$before = $this->source_snapshot();
		$this->source->run( $this->source->plan() );
		$this->assertSame( $before, $this->source_snapshot() );
	}

	public function test_tool_switches_map_through_the_name_map(): void {
		update_option(
			'easy_mcp_ai_disabled_tools',
			array( 'wp_update_post', 'update_page', 'update_cpt_item', 'wp_create_post', 'wp_create_page', 'create_cpt_item', 'wp_trash_comment', 'wp_create_user', 'wp_get_post', 'wp_update_user' )
		);
		update_option( 'easy_mcp_ai_disabled_plugin_tools', array( 'wp_acf_update_fields' ) );
		update_option( 'easy_mcp_ai_enabled_plugin_groups', array( 'woocommerce' ) );

		$plan = $this->source->plan();
		$this->source->run( $plan );
		$off = Settings::get( 'disabled_abilities' );

		$this->assertContains( 'site-switchboard/update-post', $off );
		$this->assertContains( 'site-switchboard/create-post', $off );
		$this->assertContains( 'site-switchboard/update-acf-fields', $off );
		$this->assertContains( 'site-switchboard/get-acf-fields', $off, 'the acf group is not enabled in Easy MCP AI' );
		$this->assertContains( 'site-switchboard/update-post-seo', $off, 'the yoast group is not enabled either' );
		$this->assertNotContains( 'site-switchboard/moderate-comment', $off, 'only one of six comment tools was off' );
		$this->assertNotContains( 'site-switchboard/get-post', $off, 'get_post is off but get_post_full and get_page are not' );
		$this->assertNotContains( 'site-switchboard/list-posts', $off );

		$this->assertArrayHasKey( 'create_user', $plan->unmapped );
		$this->assertArrayHasKey( 'update_user', $plan->unmapped );
	}

	public function test_an_ability_is_off_only_when_every_tool_behind_it_is_off(): void {
		update_option( 'easy_mcp_ai_disabled_tools', array( 'get_post', 'wp_get_post_full', 'get_page', 'get_cpt_item' ) );
		$this->source->run( $this->source->plan() );
		$this->assertContains( 'site-switchboard/get-post', Settings::get( 'disabled_abilities' ) );
	}

	public function test_policy_choices_and_held_tools(): void {
		update_option(
			'easy_mcp_ai_tool_policy',
			array(
				'known'      => array(
					'wp_list_users'  => array( 'held' => true ),
					'wp_get_user'    => array( 'held' => true ),
					'wp_list_themes' => array( 'held' => false ),
				),
				'choices'    => array(
					'wp_get_user'   => array( 'enabled' => true ),
					'wp_list_media' => array( 'enabled' => false ),
				),
				'holdPolicy' => 'write_destructive',
			)
		);
		$this->source->run( $this->source->plan() );
		$off = Settings::get( 'disabled_abilities' );
		$this->assertContains( 'site-switchboard/list-users', $off, 'held and never switched on' );
		$this->assertNotContains( 'site-switchboard/get-user', $off, 'held but switched on by choice' );
		$this->assertContains( 'site-switchboard/list-media', $off );
		$this->assertNotContains( 'site-switchboard/list-themes', $off );
	}

	public function test_allowed_tool_patterns_switch_off_everything_outside_them(): void {
		update_option( 'easy_mcp_ai_allowed_tool_patterns', array( 'get_*', 'list_*' ) );
		$this->source->run( $this->source->plan() );
		$off = Settings::get( 'disabled_abilities' );
		$this->assertContains( 'site-switchboard/update-post', $off );
		$this->assertContains( 'site-switchboard/create-term', $off );
		$this->assertNotContains( 'site-switchboard/get-media', $off );
		$this->assertNotContains( 'site-switchboard/list-posts', $off );
	}

	public function test_tool_switches_merge_with_what_is_already_off(): void {
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/trash-post' ) ) );
		update_option( 'easy_mcp_ai_disabled_tools', array( 'wp_update_post', 'wp_update_page', 'wp_update_cpt_item' ) );
		$this->source->run( $this->source->plan() );
		$off = Settings::get( 'disabled_abilities' );
		$this->assertContains( 'site-switchboard/trash-post', $off );
		$this->assertContains( 'site-switchboard/update-post', $off );
	}

	private function register_bridged(): void {
		$register = static function () {
			if ( ! wp_has_ability_category( 'other-cat' ) ) {
				wp_register_ability_category( 'other-cat', array( 'label' => 'Other plugin', 'description' => 'Test' ) );
			}
			foreach ( array( 'other-plugin/allowed-one', 'other-plugin/not-allowed' ) as $name ) {
				if ( wp_has_ability( $name ) ) {
					continue;
				}
				wp_register_ability(
					$name,
					array(
						'label'               => $name,
						'description'         => 'Bridged test ability',
						'category'            => 'other-cat',
						'input_schema'        => array( 'type' => 'object' ),
						'execute_callback'    => static fn() => array( 'ok' => true ),
						'permission_callback' => '__return_true',
						'meta'                => array(
							'annotations' => array( 'readonly' => true ),
							'mcp'         => array( 'public' => true, 'type' => 'tool' ),
						),
					)
				);
			}
		};
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			$register();
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	public function test_bridged_ability_allowlist_becomes_bridge_settings(): void {
		$this->register_bridged();
		update_option( 'easy_mcp_ai_enabled_abilities', array( 'other-plugin/allowed-one', 'gone/not-registered' ) );

		$plan = $this->source->plan();
		$this->assertContains( 'other-plugin/not-allowed', $plan->data['disable'] );
		$this->source->run( $plan );

		$this->assertTrue( Settings::get( 'bridge_public_abilities' ) );
		$this->assertContains( 'other-plugin/not-allowed', Settings::get( 'disabled_abilities' ) );
		$this->assertNotContains( 'other-plugin/allowed-one', Settings::get( 'disabled_abilities' ) );
		$this->assertContains( 'other-plugin/allowed-one', \RebelCode\SiteSwitchboard\Server::candidate_tools() );
		$this->assertNotContains( 'other-plugin/not-allowed', array_diff( \RebelCode\SiteSwitchboard\Server::candidate_tools(), Settings::get( 'disabled_abilities' ) ) );
	}

	public function test_allowlisted_abilities_are_released_from_the_schema_gate(): void {
		Settings::update( array( 'abilities_baselined' => true, 'known_abilities' => array(), 'held_abilities' => array() ) );
		\RebelCode\SiteSwitchboard\ToolGate\Gate::reset();
		$this->register_bridged();
		\RebelCode\SiteSwitchboard\Server::tools();
		$this->assertContains( 'other-plugin/allowed-one', \RebelCode\SiteSwitchboard\ToolGate\Gate::held(), 'arrived after the baseline, so held' );

		update_option( 'easy_mcp_ai_enabled_abilities', array( 'other-plugin/allowed-one' ) );
		$report = $this->source->run( $this->source->plan() );

		$held = \RebelCode\SiteSwitchboard\ToolGate\Gate::held();
		$this->assertNotContains( 'other-plugin/allowed-one', $held );
		$this->assertContains( 'other-plugin/not-allowed', $held, 'not on the allowlist, stays held' );
		\RebelCode\SiteSwitchboard\Server::tools();
		$this->assertNotContains( 'other-plugin/allowed-one', \RebelCode\SiteSwitchboard\ToolGate\Gate::held(), 'a later sync does not hold it again' );
		$notes = $report->sections[ Plan::SECTION_TOOLS ]['notes'];
		$this->assertStringContainsString( 'other-plugin/allowed-one', implode( ' ', $notes ) );
	}

	public function test_an_empty_allowlist_turns_bridging_off(): void {
		update_option( 'easy_mcp_ai_enabled_abilities', array() );
		$this->source->run( $this->source->plan() );
		$this->assertFalse( Settings::get( 'bridge_public_abilities' ) );
	}

	public function test_activity_history_is_imported_with_original_time_and_no_ip(): void {
		$id = $this->audit( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'tool_name' => 'wp_replace_in_post', 'result_status' => 'error', 'error_message' => 'Not found' ) );

		$this->source->run( $this->source->plan() );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'audit' ) . " WHERE event = 'imported_tool_call'", ARRAY_A );
		$this->assertNotNull( $row );
		$this->assertSame( 'imported:easy-mcp-ai', $row['client_id'] );
		$this->assertSame( (int) $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', time() - 86400 ), $row['created_at'] );
		$data = json_decode( $row['data'], true );
		$this->assertSame( 'replace_in_post', $data['tool'] );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( $id, $data['source_id'] );
		$this->assertStringNotContainsString( '203.0.113.9', $row['data'] );
		$this->assertStringNotContainsString( 'ip', implode( ',', array_keys( $data ) ) );
	}

	public function test_secrets_in_arguments_and_errors_are_never_copied(): void {
		$this->audit(
			array(
				'arguments'     => wp_json_encode(
					array(
						'title'    => 'Hello',
						'api_key'  => 'plainkey-1234',
						'password' => 'hunter2hunter2',
						'note'     => 'use Bearer abcdefghijklmnop1234 now',
						'nested'   => array( 'client_secret' => 'zzz-secret-zzz', 'ok' => 'fine' ),
						'stripe'   => 'sk_live_abcdefghijklmnopqrstuvwx',
					)
				),
				'error_message' => 'failed with gh' . 'p_abcdefghijklmnopqrstuvwxyz0123456789',
			)
		);
		global $wpdb;
		$wpdb->insert( $this->tbl( 'tokens' ), array( 'name' => 'Desk key', 'token_hash' => 'HASHSECRET' . str_repeat( 'a', 54 ), 'token_prefix' => 'wpmcp_PREFIXSE', 'allowed_tools' => '[]', 'wp_user_id' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => 'cid1', 'client_name' => 'Claude Desktop', 'redirect_uris' => '[]', 'grant_types' => 'x', 'response_types' => 'code', 'client_secret_hash' => 'CLIENTSECRETHASH', 'created_at' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_access_tokens' ), array( 'token_hash' => 'ACCESSTOKENHASH', 'client_id' => 'cid1', 'wp_user_id' => 1, 'resource' => 'x', 'scope' => 'x', 'expires_at' => '2030-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00' ) );

		$report = $this->source->run( $this->source->plan() );

		$dump = wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ) )
			. wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A ) )
			. wp_json_encode( get_option( Settings::OPTION ) )
			. wp_json_encode( get_option( State::OPTION ) );
		foreach ( array( 'plainkey-1234', 'hunter2', 'abcdefghijklmnop1234', 'zzz-secret-zzz', 'sk_live_abcdefghijkl', 'ghp_abcdefghij', 'HASHSECRET', 'PREFIXSE', 'CLIENTSECRETHASH', 'ACCESSTOKENHASH' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump, $secret . ' must not be copied' );
		}
		$this->assertStringContainsString( 'Hello', $dump, 'harmless arguments are kept' );
		$this->assertStringContainsString( 'fine', $dump );

		$this->assertSame( array( 'Claude Desktop' ), $report->reconnect['clients'] );
		$this->assertSame( array( 'Desk key' ), $report->reconnect['keys'] );
	}

	public function test_rerunning_imports_nothing_twice(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->audit();
		}
		$this->change();
		$this->option_change( 'blogname', 'A', 'B' );

		$first = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 27, $first->sections['history']['imported'] );
		$this->assertSame( 25, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );
		$this->assertSame( 2, $this->count_rows( 'changes' ) );

		$second = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 0, $second->sections['history']['imported'] );
		$this->assertSame( 25, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );
		$this->assertSame( 2, $this->count_rows( 'changes' ) );

		State::update( 'easy-mcp-ai', array( 'activity_last_id' => 0, 'changes_last_id' => 0 ) );
		$third = $this->source->run( $this->source->plan() );
		$this->assertSame( 0, $third->sections['history']['imported'], 'rows are recognised even when the progress marker is lost' );
		$this->assertSame( 25, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );
		$this->assertSame( 2, $this->count_rows( 'changes' ) );
	}

	public function test_a_run_resumes_from_where_it_stopped(): void {
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->audit();
		}
		State::update( 'easy-mcp-ai', array( 'activity_last_id' => $ids[19] ) );
		$plan = $this->source->plan();
		$this->assertSame( 10, $plan->sections['history']['counts']['activity_to_import'] );

		$report = $this->source->run( $plan, array( 'batch_size' => 10 ) );
		$this->assertSame( 10, $report->sections['history']['imported'] );
		$this->assertSame( $ids[29], State::value( 'easy-mcp-ai', 'activity_last_id' ) );
	}

	public function test_the_time_limit_stops_a_run_and_a_later_run_finishes_it(): void {
		for ( $i = 0; $i < 40; $i++ ) {
			$this->audit();
		}
		$slept = false;
		$slow  = static function ( $query ) use ( &$slept ) {
			if ( ! $slept && false !== strpos( $query, 'INSERT INTO' ) && false !== strpos( $query, 'site_switchboard_audit' ) ) {
				$slept = true;
				sleep( 1 );
			}
			return $query;
		};
		add_filter( 'query', $slow );
		$partial = $this->source->run( $this->source->plan(), array( 'batch_size' => 10, 'time_limit' => 1 ) );
		remove_filter( 'query', $slow );

		$this->assertFalse( $partial->sections['history']['complete'] );
		$this->assertFalse( $partial->complete() );
		$this->assertSame( 10, $partial->sections['history']['imported'] );
		$this->assertFalse( State::is_finished( 'easy-mcp-ai' ), 'an unfinished run is not recorded as finished' );

		$rest = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 30, $rest->sections['history']['imported'] );
		$this->assertSame( 40, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );
		$this->assertTrue( State::is_finished( 'easy-mcp-ai' ) );
	}

	public function test_audit_rows_older_than_retention_are_skipped(): void {
		update_option( 'easy_mcp_ai_audit_log_retention', 30 );
		$this->audit( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ) );
		$this->audit( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) );

		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_too_old'] );
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_to_import'] );

		$this->source->run( $plan );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );
		\RebelCode\SiteSwitchboard\Safety\Retention::prune();
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'imported_tool_call'" ), 'the next prune does not delete what was just imported' );
	}

	public function test_post_changes_are_history_only(): void {
		$this->change( array( 'audit_id' => 55 ) );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A );
		$this->assertSame( Importer::READ_ONLY, $row['object_type'] );
		$this->assertSame( 'post:7', $row['object_id'] );
		$this->assertSame( 'update_post', $row['ability'] );
		$this->assertSame( 'imported:easy-mcp-ai:a55', $row['session_id'] );
		$this->assertSame( 'imported:easy-mcp-ai', $row['client_id'] );
		$this->assertStringContainsString( 'Old', $row['before'] );
		$this->assertStringNotContainsString( '203.0.113.9', wp_json_encode( $row ) );

		$this->assertFalse( Journal::undo_change( (int) $row['id'] ), 'imported post history cannot be undone' );
		$this->assertFalse( Journal::undo_change( (int) $row['id'], true ) );
		$this->assertSame( array(), Journal::undo_session( $row['session_id'] ) );
	}

	public function test_a_complete_option_change_can_be_undone(): void {
		update_option( 'blogname', 'After name' );
		$this->option_change( 'blogname', 'Before name', 'After name' );
		$report = $this->source->run( $this->source->plan() );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A );
		$this->assertSame( 'option', $row['object_type'] );
		$this->assertSame( 'blogname', $row['object_id'] );
		$this->assertStringContainsString( '1 imported change can be undone', implode( ' ', $report->sections['history']['notes'] ) );

		$this->assertTrue( Journal::undo_change( (int) $row['id'] ) );
		$this->assertSame( 'Before name', get_option( 'blogname' ) );
	}

	public function test_undoing_an_imported_option_change_refuses_when_the_option_moved_on(): void {
		update_option( 'blogname', 'Edited since' );
		$this->option_change( 'blogname', 'Before name', 'After name' );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$id = (int) $wpdb->get_var( 'SELECT id FROM ' . Schema::table( 'changes' ) );
		$this->assertFalse( Journal::undo_change( $id ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Edited since', get_option( 'blogname' ) );
	}

	public function test_option_changes_that_are_not_safe_to_restore_stay_read_only(): void {
		$this->option_change( 'admin_email', 'a@example.com', 'b@example.com' );
		$this->option_change( 'blogname', 'A', 'B', array( 'truncated' => 1 ) );
		$this->option_change( 'blogdescription', 'A', '[REDACTED]' );
		$this->option_change( 'posts_per_page', 5, 10, array( 'object_subtype' => 'posts_per_page:items' ) );
		$this->option_change( 'timezone_string', 'A', 'B', array( 'action' => 'create' ) );
		$this->source->run( $this->source->plan() );

		$this->assertSame( 5, $this->count_rows( 'changes', "object_type = 'imported'" ) );
		$this->assertSame( 0, $this->count_rows( 'changes', "object_type = 'option'" ) );
	}

	public function test_imported_rows_show_in_activity_without_an_undo_button(): void {
		$this->change( array( 'audit_id' => 9 ) );
		$this->source->run( $this->source->plan() );

		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Imported from Easy MCP AI', $html );
		$this->assertStringContainsString( 'Imported, not undoable', $html );
		$this->assertStringNotContainsString( 'Undo this change', $html );
		$this->assertStringNotContainsString( 'Undo whole session', $html );
		$this->assertStringContainsString( 'New', $html );
	}

	public function test_reconnect_lists_names_of_clients_that_were_in_use_only(): void {
		global $wpdb;
		$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => 'used', 'client_name' => 'Claude Desktop', 'redirect_uris' => '[]', 'grant_types' => 'x', 'response_types' => 'code', 'created_at' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => 'live', 'client_name' => 'ChatGPT', 'redirect_uris' => '[]', 'grant_types' => 'x', 'response_types' => 'code', 'created_at' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => 'idle', 'client_name' => 'Never used', 'redirect_uris' => '[]', 'grant_types' => 'x', 'response_types' => 'code', 'created_at' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_access_tokens' ), array( 'token_hash' => 't', 'client_id' => 'live', 'wp_user_id' => 1, 'resource' => 'x', 'scope' => 'x', 'expires_at' => '2030-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00' ) );
		$this->audit( array( 'oauth_client_id' => 'used' ) );

		$this->assertSame( array( 'ChatGPT', 'Claude Desktop' ), $this->source->plan()->reconnect['clients'] );
	}

	public function test_unmapped_tools_in_the_history_are_listed_with_their_calls(): void {
		$this->audit( array( 'tool_name' => 'wp_get_post_full' ) );
		$this->audit( array( 'tool_name' => 'wp_get_revision' ) );
		$this->audit( array( 'tool_name' => 'get_revision' ) );
		$this->audit( array( 'tool_name' => 'wp_get_error_log' ) );
		$plan = $this->source->plan();
		$this->assertSame( array( 'get_revision' => 2 ), $plan->unmapped );
	}

	public function test_history_tools_for_registered_bridged_abilities_are_carried_over_not_unmapped(): void {
		$this->register_bridged();
		$this->audit( array( 'tool_name' => 'ability_other_plugin_allowed_one' ) );
		$this->audit( array( 'tool_name' => 'ability_other_plugin_allowed_one' ) );
		$this->audit( array( 'tool_name' => 'ability_other_plugin_never_registered' ) );
		$this->audit( array( 'tool_name' => 'get_revision' ) );
		$plan = $this->source->plan();

		$this->assertSame( array( 'ability_other_plugin_never_registered' => 1, 'get_revision' => 1 ), $plan->unmapped );
		$this->assertSame( array( 'ability_other_plugin_allowed_one' => 'other-plugin/allowed-one' ), $plan->data['carried'] );
		$tools = $plan->sections[ Plan::SECTION_TOOLS ];
		$this->assertSame( 1, $tools['counts']['carried_over'] );
		$this->assertStringContainsString( 'other-plugin/allowed-one', implode( ' ', $tools['notes'] ) );
	}

	public function test_the_name_map_only_points_at_our_abilities_or_provisional_ones(): void {
		foreach ( EasyMcpAi::tool_map() as $tool => $entry ) {
			$this->assertStringStartsWith( 'site-switchboard/', $entry['ability'] );
			if ( ! $entry['provisional'] ) {
				$this->assertTrue( wp_has_ability( $entry['ability'] ), $tool . ' -> ' . $entry['ability'] . ' must be registered' );
			}
		}
		$this->assertSame( 'site-switchboard/replace-in-post', EasyMcpAi::tool_map()['replace_in_post']['ability'] );
	}

	public function test_the_migrate_screen_and_notice(): void {
		set_current_screen( 'site_switchboard_page_site-switchboard-activity' );
		ob_start();
		MigrateScreen::maybe_notice();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'Easy MCP AI was found', $notice );

		set_current_screen( 'dashboard' );
		ob_start();
		MigrateScreen::maybe_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'only our own screens show it' );

		set_current_screen( 'site_switchboard_page_site-switchboard-migrate' );
		ob_start();
		MigrateScreen::maybe_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'not on the Migrate screen itself' );

		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		ob_start();
		MigrateScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Calls per minute', $html );
		$this->assertStringContainsString( 'Import from Easy MCP AI', $html );
		$this->assertStringContainsString( 'Reconnect your AI clients', $html );
	}

	public function test_the_notice_can_be_dismissed_and_hides_once_finished(): void {
		Screens::boot();
		$this->run_action( Actions::DISMISS_MIGRATE );
		$this->assertTrue( State::is_dismissed( $this->admin_id ) );
		set_current_screen( 'site_switchboard_page_site-switchboard-activity' );
		ob_start();
		MigrateScreen::maybe_notice();
		$this->assertSame( '', (string) ob_get_clean() );

		delete_user_meta( $this->admin_id, 'site_switchboard_migrate_dismissed' );
		$this->source->run( $this->source->plan() );
		ob_start();
		MigrateScreen::maybe_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'a finished migration stops nagging' );
	}

	public function test_the_run_action_needs_nonce_and_capability(): void {
		Screens::boot();
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );

		$_POST = $_REQUEST = array( 'source' => 'easy-mcp-ai', 'sections' => array( 'settings' ) );
		try {
			do_action( 'admin_post_' . Actions::RUN_MIGRATION );
			$this->fail( 'A missing nonce must stop the action.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 60, Settings::get( 'calls_per_minute' ) );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			$this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'easy-mcp-ai', 'sections' => array( 'settings' ) ) );
			$this->fail( 'An editor must not run it.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 60, Settings::get( 'calls_per_minute' ) );
		}
	}

	public function test_the_run_action_imports_the_chosen_sections_only(): void {
		Screens::boot();
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		update_option( 'easy_mcp_ai_disabled_tools', array( 'wp_update_post' ) );
		$this->audit();

		$location = $this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'easy-mcp-ai', 'sections' => array( 'settings' ), 'plan' => $this->source->plan()->digest() ) );
		$this->assertStringContainsString( 'site_switchboard_notice=migrated', $location );
		$this->assertSame( 120, Settings::get( 'calls_per_minute' ) );
		$this->assertSame( array(), Settings::get( 'disabled_abilities' ) );
		$this->assertSame( 0, $this->count_rows( 'audit', "event = 'imported_tool_call'" ) );

		$location = $this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'easy-mcp-ai', 'sections' => array(), 'plan' => $this->source->plan()->digest() ) );
		$this->assertStringContainsString( 'site_switchboard_notice=migrate_nothing', $location );

		$location = $this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'nope', 'sections' => array( 'settings' ) ) );
		$this->assertStringContainsString( 'site_switchboard_notice=migrate_failed', $location );
	}

	public function test_deactivating_the_source_deactivates_only(): void {
		$this->grant_network_power();
		Screens::boot();
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		$this->assertTrue( $this->source->is_active() );
		$this->assertSame( 'easy-mcp-ai/easy-mcp-ai.php', $this->source->plugin_file() );
		$this->audit();
		$before = $this->source_snapshot();

		$location = $this->run_action( Actions::DEACTIVATE_SRC, array( 'source' => 'easy-mcp-ai' ) );

		$this->assertStringContainsString( 'site_switchboard_notice=source_off', $location );
		$this->assertNotContains( 'easy-mcp-ai/easy-mcp-ai.php', (array) get_option( 'active_plugins' ) );
		$this->assertSame( $before, $this->source_snapshot(), 'deactivating deletes nothing' );
		$this->assertSame( 1, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . $this->tbl( 'audit_log' ) ) );
	}

	public function test_deactivating_needs_the_plugin_capability(): void {
		Screens::boot();
		update_option( 'active_plugins', array( 'easy-mcp-ai/easy-mcp-ai.php' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			$this->run_action( Actions::DEACTIVATE_SRC, array( 'source' => 'easy-mcp-ai' ) );
			$this->fail( 'An editor must not deactivate plugins.' );
		} catch ( \WPDieException $e ) {
			$this->assertContains( 'easy-mcp-ai/easy-mcp-ai.php', (array) get_option( 'active_plugins' ) );
		}
	}

	public function test_the_plan_names_each_ability_it_releases_from_the_hold(): void {
		Settings::update( array( 'abilities_baselined' => true, 'known_abilities' => array(), 'held_abilities' => array() ) );
		\RebelCode\SiteSwitchboard\ToolGate\Gate::reset();
		$this->register_bridged();
		\RebelCode\SiteSwitchboard\Server::tools();
		update_option( 'easy_mcp_ai_enabled_abilities', array( 'other-plugin/allowed-one' ) );

		$plan  = $this->source->plan();
		$items = array_column( $plan->sections[ Plan::SECTION_TOOLS ]['items'], null, 'label' );

		$this->assertSame( array( 'other-plugin/allowed-one' ), $plan->data['release'] );
		$this->assertSame( 'released', $items['other-plugin/allowed-one']['to'] ?? null );
		$this->assertSame( 'held for review', $items['other-plugin/allowed-one']['from'] );
		$this->assertStringContainsString( 'Released from hold: other-plugin/allowed-one.', implode( ' ', $plan->sections[ Plan::SECTION_TOOLS ]['notes'] ) );
		$this->assertContains( 'other-plugin/allowed-one', \RebelCode\SiteSwitchboard\ToolGate\Gate::held(), 'planning releases nothing' );

		Screens::boot();
		ob_start();
		MigrateScreen::render();
		$this->assertStringContainsString( 'Released from hold: other-plugin/allowed-one.', (string) ob_get_clean() );
	}

	public function test_nothing_held_means_nothing_listed_as_released(): void {
		$this->register_bridged();
		Settings::update( array( 'abilities_baselined' => true, 'known_abilities' => array( 'other-plugin/allowed-one', 'other-plugin/not-allowed' ), 'held_abilities' => array() ) );
		update_option( 'easy_mcp_ai_enabled_abilities', array( 'other-plugin/allowed-one' ) );
		$plan = $this->source->plan();
		$this->assertSame( array(), $plan->data['release'] );
		$this->assertStringNotContainsString( 'Released from hold', implode( ' ', $plan->sections[ Plan::SECTION_TOOLS ]['notes'] ) );
	}

	public function test_the_run_is_refused_when_the_plan_changed_after_review(): void {
		Screens::boot();
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		ob_start();
		MigrateScreen::render();
		$html = (string) ob_get_clean();
		$this->assertSame( 1, preg_match( '/name="plan" value="([a-f0-9]{64})"/', $html, $match ), 'the form carries the reviewed plan' );
		$reviewed = $match[1];
		$this->assertSame( $this->source->plan()->digest(), $reviewed );

		update_option( 'easy_mcp_ai_rate_limit_per_minute', 900 );
		$location = $this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'easy-mcp-ai', 'sections' => array( 'settings' ), 'plan' => $reviewed ) );
		$this->assertStringContainsString( 'site_switchboard_notice=migrate_changed', $location );
		$this->assertSame( 60, Settings::get( 'calls_per_minute' ), 'nothing was imported' );

		$location = $this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'easy-mcp-ai', 'sections' => array( 'settings' ) ) );
		$this->assertStringContainsString( 'site_switchboard_notice=migrate_changed', $location, 'a form without the plan is refused' );
		$this->assertSame( 60, Settings::get( 'calls_per_minute' ) );

		$location = $this->run_action( Actions::RUN_MIGRATION, array( 'source' => 'easy-mcp-ai', 'sections' => array( 'settings' ), 'plan' => $this->source->plan()->digest() ) );
		$this->assertStringContainsString( 'site_switchboard_notice=migrated', $location );
		$this->assertSame( 900, Settings::get( 'calls_per_minute' ) );
	}

	public function test_a_newly_held_ability_changes_the_plan(): void {
		$this->register_bridged();
		Settings::update( array( 'abilities_baselined' => true, 'known_abilities' => array( 'other-plugin/allowed-one', 'other-plugin/not-allowed' ), 'held_abilities' => array() ) );
		update_option( 'easy_mcp_ai_enabled_abilities', array( 'other-plugin/allowed-one' ) );
		$reviewed = $this->source->plan()->digest();
		$this->assertSame( $reviewed, $this->source->plan()->digest(), 'the same state plans the same' );

		Settings::update( array( 'held_abilities' => array( 'other-plugin/allowed-one' ) ) );
		$this->assertNotSame( $reviewed, $this->source->plan()->digest(), 'releasing an ability the owner was not shown needs a new review' );
	}

	public function test_turning_published_edit_approvals_off_is_a_warning_on_the_form(): void {
		update_option( 'easy_mcp_ai_rate_limit_per_minute', 120 );
		$plan = $this->source->plan();
		$this->assertCount( 1, $plan->warnings );
		$this->assertStringContainsString( 'turns off approval for edits to published content', $plan->warnings[0] );
		$this->assertSame( $plan->warnings, $plan->to_array()['warnings'] );

		Screens::boot();
		ob_start();
		MigrateScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<p class="description site-switchboard-migrate-warning"><strong>Importing Settings turns off approval for edits to published content', str_replace( '&quot;', '"', $html ) );

		update_option( 'easy_mcp_ai_approval_required', true );
		$this->assertSame( array(), $this->source->plan()->warnings, 'no warning when the source held edits' );
	}
}
