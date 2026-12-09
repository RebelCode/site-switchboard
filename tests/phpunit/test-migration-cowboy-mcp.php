<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Sources\CowboyMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-legacy-source-testcase.php';

class Test_Migration_Cowboy_Mcp extends Legacy_Source_TestCase {

	private const TABLES = array( 'cowboy_mcp_audit_log', 'cowboy_mcp_undo_journal' );

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}cowboy_mcp_audit_log (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				key_id VARCHAR(12) DEFAULT NULL,
				key_label VARCHAR(255) DEFAULT NULL,
				event VARCHAR(50) NOT NULL,
				tool VARCHAR(100) DEFAULT NULL,
				args TEXT DEFAULT NULL,
				result_status VARCHAR(20) DEFAULT NULL,
				ip VARCHAR(45) DEFAULT NULL,
				session_id VARCHAR(64) DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY idx_timestamp (timestamp),
				KEY idx_key_id (key_id),
				KEY idx_event (event),
				KEY idx_tool (tool)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}cowboy_mcp_undo_journal (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				key_id VARCHAR(64) DEFAULT NULL,
				key_label VARCHAR(255) DEFAULT NULL,
				session_id VARCHAR(64) DEFAULT NULL,
				batch_id VARCHAR(36) DEFAULT NULL,
				tool VARCHAR(100) NOT NULL,
				action VARCHAR(20) NOT NULL,
				object_type VARCHAR(32) NOT NULL,
				object_id VARCHAR(191) NOT NULL DEFAULT '',
				object_label VARCHAR(255) DEFAULT NULL,
				before_state LONGBLOB DEFAULT NULL,
				after_hash CHAR(64) DEFAULT NULL,
				status VARCHAR(12) NOT NULL DEFAULT 'active',
				not_undoable_reason VARCHAR(255) DEFAULT NULL,
				undo_of BIGINT UNSIGNED DEFAULT NULL,
				undone_at DATETIME DEFAULT NULL,
				undone_by VARCHAR(64) DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY idx_timestamp (timestamp),
				KEY idx_object (object_type, object_id(64)),
				KEY idx_batch (batch_id),
				KEY idx_status (status),
				KEY idx_session (session_id)
			) {$charset}"
		);
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $table );
		}
		parent::tear_down_after_class();
	}

	protected function make_source(): LegacySource {
		return new CowboyMcp();
	}

	protected function source_tables(): array {
		global $wpdb;
		return array( $wpdb->prefix . 'cowboy_mcp_audit_log', $wpdb->prefix . 'cowboy_mcp_undo_journal' );
	}

	protected function source_options_like(): string {
		return 'cowboy\\_mcp\\_%';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function audit( array $row = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'cowboy_mcp_audit_log',
			array_merge(
				array(
					'timestamp'     => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
					'key_id'        => 'abc123def456',
					'key_label'     => 'Desk key',
					'event'         => 'tool_call',
					'tool'          => 'wp_get_post',
					'args'          => '{"post_id":5}',
					'result_status' => 'success',
					'ip'            => '203.0.113.9',
					'session_id'    => 'sess-1',
				),
				$row
			)
		);
		return (int) $wpdb->insert_id;
	}

	protected function seed_call( int $age = 3600, string $tool = '' ): int {
		return $this->audit(
			array(
				'timestamp' => gmdate( 'Y-m-d H:i:s', time() - $age ),
				'tool'      => '' !== $tool ? $tool : 'wp_get_post',
			)
		);
	}

	/**
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $row
	 */
	private function journal( ?array $state, array $row = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'cowboy_mcp_undo_journal',
			array_merge(
				array(
					'timestamp'    => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
					'key_id'       => 'abc123def456',
					'key_label'    => 'Desk key',
					'session_id'   => 'sess-1',
					'tool'         => 'wp_update_post',
					'action'       => 'update',
					'object_type'  => 'post',
					'object_id'    => '7',
					'object_label' => 'Hello world',
					'before_state' => null === $state ? null : gzcompress( (string) wp_json_encode( $state ), 6 ),
					'after_hash'   => str_repeat( 'a', 64 ),
					'status'       => 'active',
				),
				$row
			)
		);
		return (int) $wpdb->insert_id;
	}

	protected function seed_everything(): int {
		update_option(
			'cowboy_mcp_settings',
			array(
				'enabled'     => true,
				'safe_mode'   => true,
				'rate_limit'  => 90,
				'power_mode'  => false,
			)
		);
		update_option( 'cowboy_mcp_api_keys', array( array( 'id' => 'k1', 'hash' => 'KEYHASHSECRET', 'label' => 'Desk key', 'prefix' => 'abcd1234' ) ) );
		$this->seed_call();
		$this->seed_call( 7200, 'wp_search_replace' );
		$this->journal( array( 'post' => array( 'post_title' => 'Old' ) ) );
		return 3;
	}

	public function test_settings_are_mapped(): void {
		update_option(
			'cowboy_mcp_settings',
			array(
				'enabled'           => true,
				'safe_mode'         => true,
				'rate_limit'        => 120,
				'abilities_consume' => false,
			)
		);

		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['settings']['counts']['to_change'] );
		$this->assertSame( 0, $plan->sections['tools']['counts']['to_switch_off'] );

		$report = $this->source->run( $plan );
		$this->assertSame( 1, $report->sections['settings']['imported'] );
		$this->assertSame( 120, Settings::get( 'calls_per_minute' ) );
		$this->assertFalse( Settings::get( 'bridge_public_abilities' ), 'abilities from other plugins are not used in Cowboy MCP' );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
	}

	public function test_safe_mode_off_never_lowers_the_approvals_here(): void {
		update_option( 'cowboy_mcp_settings', array( 'safe_mode' => false, 'power_mode' => true, 'enabled' => false ) );

		$plan  = $this->source->plan();
		$notes = implode( ' ', $plan->sections['settings']['notes'] );
		$this->assertStringContainsString( 'safe_mode', $notes );
		$this->assertStringContainsString( 'power_mode', $notes );
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );

		$this->source->run( $plan );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
		$this->assertFalse( Settings::get( 'kill_switch' ), 'a switched off Cowboy MCP does not switch this plugin off' );
	}

	public function test_the_allowed_tools_list_switches_off_what_is_outside_it(): void {
		update_option( 'cowboy_mcp_settings', array( 'allowed_tools' => array( 'wp_list_posts', 'wp_get_post', 'wp_list_comments', 'wp_update_comment' ) ) );
		$this->source->run( $this->source->plan() );
		$off = Settings::get( 'disabled_abilities' );

		$this->assertContains( 'site-switchboard/update-post', $off );
		$this->assertContains( 'site-switchboard/trash-post', $off );
		$this->assertContains( 'site-switchboard/replace-in-post', $off );
		$this->assertNotContains( 'site-switchboard/list-posts', $off );
		$this->assertNotContains( 'site-switchboard/get-post', $off );
		$this->assertNotContains( 'site-switchboard/list-comments', $off );
		$this->assertNotContains( 'site-switchboard/moderate-comment', $off, 'wp_update_comment is allowed even though wp_delete_comment is not' );
	}

	public function test_all_and_an_empty_list_switch_nothing_off(): void {
		update_option( 'cowboy_mcp_settings', array( 'allowed_tools' => 'all' ) );
		$this->source->run( $this->source->plan() );
		$this->assertSame( array(), Settings::get( 'disabled_abilities' ) );

		update_option( 'cowboy_mcp_settings', array( 'allowed_tools' => array() ) );
		$this->source->run( $this->source->plan() );
		$this->assertSame( array(), Settings::get( 'disabled_abilities' ), 'an empty list would switch everything off, which is not carried' );
	}

	public function test_only_tool_calls_are_imported_with_original_time_and_no_ip_or_key(): void {
		$id = $this->audit(
			array(
				'timestamp'     => $this->a_day_ago,
				'tool'          => 'wp_search_replace',
				'result_status' => 'error',
			)
		);
		$this->audit( array( 'event' => 'auth_invalid_key', 'tool' => null ) );
		$this->audit( array( 'event' => 'tool_scope_denied' ) );

		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_total'] );
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_to_import'] );

		$this->source->run( $plan );

		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ) . " WHERE event = 'imported_tool_call'", ARRAY_A );
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( 'imported:cowboy-mcp', $row['client_id'] );
		$this->assertSame( $this->a_day_ago, $row['created_at'] );
		$data = json_decode( $row['data'], true );
		$this->assertSame( 'wp_search_replace', $data['tool'] );
		$this->assertSame( 'site-switchboard/replace-in-post', $data['ability'] );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( $id, $data['source_id'] );
		foreach ( array( '203.0.113.9', 'abc123def456', 'Desk key', 'sess-1' ) as $left_behind ) {
			$this->assertStringNotContainsString( $left_behind, $row['data'] );
		}
	}

	public function test_secrets_in_arguments_and_credentials_are_never_copied(): void {
		$this->audit(
			array(
				'args' => wp_json_encode(
					array(
						'title'    => 'Hello',
						'api_key'  => 'plainkey-1234',
						'nested'   => array( 'client_secret' => 'zzz-secret-zzz', 'ok' => 'fine' ),
						'note'     => 'use Bearer abcdefghijklmnop1234 now',
						'stripe'   => 'sk_live_abcdefghijklmnopqrstuvwx',
					)
				),
			)
		);
		update_option(
			'cowboy_mcp_api_keys',
			array(
				array( 'id' => 'k1', 'hash' => 'KEYHASHSECRET', 'label' => 'Desk key', 'prefix' => 'PREFIXSE' ),
			)
		);
		update_option(
			'cowboy_mcp_oauth_clients',
			array(
				'c1' => array( 'client_id' => 'c1', 'client_name' => 'Claude Desktop', 'redirect_uris' => array( 'https://example.com/cb' ) ),
			)
		);
		update_option( 'cowboy_mcp_oauth_tokens', array( 'TOKENHASHSECRET' => array( 'client_id' => 'c1' ) ) );

		$report = $this->source->run( $this->source->plan() );

		global $wpdb;
		$dump = wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ) )
			. wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A ) )
			. wp_json_encode( get_option( Settings::OPTION ) )
			. wp_json_encode( get_option( State::OPTION ) );
		foreach ( array( 'plainkey-1234', 'zzz-secret-zzz', 'abcdefghijklmnop1234', 'sk_live_abcdefghijkl', 'KEYHASHSECRET', 'PREFIXSE', 'TOKENHASHSECRET' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump, $secret . ' must not be copied' );
		}
		$this->assertStringContainsString( 'Hello', $dump, 'harmless arguments are kept' );
		$this->assertStringContainsString( 'fine', $dump );
		$this->assertSame( array( 'Claude Desktop' ), $report->reconnect['clients'] );
		$this->assertSame( array( 'Desk key' ), $report->reconnect['keys'] );
	}

	public function test_undo_journal_entries_become_read_only_history(): void {
		$id = $this->journal(
			array(
				'post' => array( 'ID' => 7, 'post_title' => 'Old title', 'post_status' => 'draft', 'user_pass' => 'hunter2hunter2' ),
				'meta' => array( 'k' => array( 'v' ) ),
			),
			array( 'timestamp' => $this->a_day_ago )
		);
		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['changes_to_import'] );

		$this->source->run( $plan );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A );
		$this->assertNotNull( $row );
		$this->assertSame( 'imported:cowboy-mcp', $row['client_id'] );
		$this->assertSame( 'wp_update_post', $row['ability'] );
		$this->assertSame( Importer::READ_ONLY, $row['object_type'], 'history only, no undo' );
		$this->assertSame( 'post:7', $row['object_id'] );
		$this->assertSame( $this->a_day_ago, $row['created_at'] );
		$this->assertNull( $row['undone_at'] );
		$before = json_decode( $row['before'], true );
		$this->assertSame( 'Old title', $before['post']['post_title'] );
		$this->assertStringNotContainsString( 'hunter2', $row['before'] );
		$after = json_decode( $row['after'], true );
		$this->assertSame( str_repeat( 'a', 64 ), $after['after_hash'] );
		$this->assertGreaterThan( 0, $id );
	}

	public function test_created_objects_with_no_before_copy_and_damaged_blobs_still_import(): void {
		global $wpdb;
		$this->journal( null, array( 'action' => 'create', 'tool' => 'wp_create_post', 'object_id' => '8' ) );
		$this->journal( null, array( 'object_id' => '9', 'before_state' => 'not a gzip stream' ) );

		$report = $this->source->run( $this->source->plan() );
		$this->assertSame( 2, $report->sections['history']['imported'] );
		$rows = $wpdb->get_results( 'SELECT `before` FROM ' . Schema::table( 'changes' ) . ' ORDER BY id', ARRAY_A );
		$this->assertSame( 'null', $rows[0]['before'] );
		$this->assertSame( 'null', $rows[1]['before'] );
	}

	public function test_a_huge_before_copy_is_summarised_instead_of_loaded(): void {
		$this->journal( array( 'post' => array( 'post_content' => bin2hex( random_bytes( 2000000 ) ) ) ) );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$before = json_decode( (string) $wpdb->get_var( 'SELECT `before` FROM ' . Schema::table( 'changes' ) ), true );
		$this->assertTrue( $before['truncated'] );
		$this->assertGreaterThan( 1048576, $before['size'] );
	}

	public function test_rerunning_imports_no_change_twice(): void {
		$this->journal( array( 'post' => array( 'post_title' => 'A' ) ) );
		$this->journal( array( 'post' => array( 'post_title' => 'B' ) ), array( 'object_id' => '8' ) );
		$this->source->run( $this->source->plan() );
		$this->assertSame( 2, $this->count_rows( 'changes' ) );

		State::update( 'cowboy-mcp', array( 'changes_last_id' => 0 ) );
		$again = $this->source->run( $this->source->plan() );
		$this->assertSame( 0, $again->sections['history']['imported'] );
		$this->assertSame( 2, $this->count_rows( 'changes' ) );
	}

	public function test_unmapped_tools_in_the_history_are_listed_with_their_calls(): void {
		$this->seed_call( 3600, 'wp_get_post' );
		$this->seed_call( 3600, 'wp_woo_get_orders' );
		$this->seed_call( 3600, 'wp_woo_get_orders' );
		$this->seed_call( 3600, 'wp_cli' );
		$this->audit( array( 'event' => 'tool_error', 'tool' => 'wp_http_request' ) );
		$this->assertSame(
			array(
				'wp_woo_get_orders' => 2,
				'wp_cli'            => 1,
			),
			$this->source->plan()->unmapped
		);
	}

	public function test_the_names_in_the_map_are_the_plugins_own_tools(): void {
		$map = CowboyMcp::tool_map();
		$this->assertSame( 'site-switchboard/replace-in-post', $map['wp_search_replace']['ability'] );
		$this->assertSame( 'site-switchboard/update-acf-fields', $map['wp_acf_update_field']['ability'] );
		$this->assertSame( 'site-switchboard/list-rest-routes', $map['wp_get_rest_routes']['ability'] );
		foreach ( array_keys( $map ) as $name ) {
			$this->assertMatchesRegularExpression( '/^wp_[a-z_]+$/', $name );
		}
	}
}
