<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Sources\AgentAbilitiesForMcp;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-migration-source-testcase.php';

class Test_Migration_Agent_Abilities extends Migration_Source_Testcase {

	protected function source_class(): string {
		return AgentAbilitiesForMcp::class;
	}

	protected function source_tables(): array {
		return array( 'aafm_activity_log', 'aafm_oauth_clients', 'aafm_oauth_access_tokens' );
	}

	protected static function create_tables_list(): array {
		return array( 'aafm_activity_log', 'aafm_oauth_clients', 'aafm_oauth_access_tokens' );
	}

	protected function option_prefix(): string {
		return 'aafm_';
	}

	protected function history_table(): string {
		return 'audit';
	}

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'aafm_';

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}activity_log (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				ability VARCHAR(191) NOT NULL DEFAULT '',
				principal_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				principal_login VARCHAR(191) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT '',
				arg_keys TEXT NULL,
				source_ip VARCHAR(45) NOT NULL DEFAULT '',
				client_id VARCHAR(191) NOT NULL DEFAULT '',
				result_count BIGINT UNSIGNED NULL,
				event_type VARCHAR(32) NOT NULL DEFAULT 'ability_call',
				detail TEXT NULL,
				duration_ms INT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_clients (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id VARCHAR(191) NOT NULL DEFAULT '',
				client_name VARCHAR(191) NOT NULL DEFAULT '',
				redirect_uris LONGTEXT NULL,
				grant_types LONGTEXT NULL,
				response_types LONGTEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				created_by_ip VARCHAR(45) NOT NULL DEFAULT '',
				is_active TINYINT(1) NOT NULL DEFAULT 1,
				is_agent_identity TINYINT(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id (client_id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_access_tokens (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				token_hash VARCHAR(191) NOT NULL DEFAULT '',
				refresh_hash VARCHAR(191) NOT NULL DEFAULT '',
				refresh_parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				client_id VARCHAR(191) NOT NULL DEFAULT '',
				wp_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				resource VARCHAR(2048) NOT NULL DEFAULT '',
				scope VARCHAR(191) NOT NULL DEFAULT '',
				expires_at DATETIME NULL,
				refresh_expires_at DATETIME NULL,
				is_active TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash)
			) {$charset}"
		);
	}

	protected function seed_history_row( int $n ): void {
		$this->log_row(
			array(
				'detail'     => 'Touched post 7 with ' . static::secret(),
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 + $n ),
			)
		);
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function log_row( array $row = array() ): void {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'aafm_activity_log' ),
			array_merge(
				array(
					'ability'           => 'aafm/update-post',
					'principal_user_id' => $this->admin_id,
					'principal_login'   => self::LOGIN,
					'status'            => 'success',
					'arg_keys'          => 'id,title',
					'source_ip'         => self::IP,
					'client_id'         => 'cl-1',
					'result_count'      => 1,
					'event_type'        => 'ability_call',
					'duration_ms'       => 22,
					'created_at'        => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
				),
				$row
			)
		);
	}

	protected function seed_configuration(): void {
		global $wpdb;
		update_option( 'aafm_rate_limit_per_min', 45 );
		update_option( 'aafm_read_only_mode', '1' );
		$wpdb->insert(
			$this->tbl( 'aafm_oauth_clients' ),
			array(
				'client_id'     => self::HASH,
				'client_name'   => 'Claude Desktop',
				'created_by_ip' => self::IP,
			)
		);
		$wpdb->insert(
			$this->tbl( 'aafm_oauth_access_tokens' ),
			array(
				'token_hash' => self::HASH . 'a',
				'client_id'  => self::HASH,
			)
		);
	}

	public function test_the_safety_settings_are_mapped(): void {
		update_option( 'aafm_pause_all', '1' );
		update_option( 'aafm_read_only_mode', '1' );
		update_option( 'aafm_rate_limit_per_min', 90 );
		update_option( 'aafm_log_retention_days', 14 );

		$plan = $this->source->plan();
		$this->assertSame( 4, $plan->sections['settings']['counts']['to_change'] );

		$this->source->run( $plan );
		$this->assertTrue( Settings::get( 'kill_switch' ) );
		$this->assertTrue( Settings::get( 'read_only_mode' ) );
		$this->assertSame( 90, Settings::get( 'calls_per_minute' ) );
		$this->assertSame( 14, Settings::get( 'audit_retention_days' ) );
	}

	public function test_off_values_and_unlimited_never_loosen_our_settings(): void {
		Settings::update(
			array(
				'kill_switch'    => true,
				'read_only_mode' => true,
			)
		);
		update_option( 'aafm_pause_all', '0' );
		update_option( 'aafm_read_only_mode', '' );
		update_option( 'aafm_rate_limit_per_min', 0 );
		update_option( 'aafm_log_retention_days', 0 );

		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->source->run( $plan );

		$this->assertTrue( Settings::get( 'kill_switch' ) );
		$this->assertTrue( Settings::get( 'read_only_mode' ) );
		$this->assertSame( 60, Settings::get( 'calls_per_minute' ) );
		$this->assertSame( 90, Settings::get( 'audit_retention_days' ), '0 means keep forever there, so ours stays' );
	}

	public function test_settings_with_no_equivalent_are_listed_as_not_carried_over(): void {
		update_option( 'aafm_ip_allowlist', array( '10.0.0.0/8' ) );
		update_option( 'aafm_force_draft', '1' );
		update_option( 'aafm_allowed_post_types', array( 'product' ) );
		update_option( 'aafm_denied_meta_keys', array() );

		$notes = implode( ' ', $this->source->plan()->sections['settings']['notes'] );
		$this->assertStringContainsString( 'ip_allowlist', $notes );
		$this->assertStringContainsString( 'force_draft', $notes );
		$this->assertStringContainsString( 'allowed_post_types', $notes );
		$this->assertStringNotContainsString( 'denied_meta_keys', $notes, 'an empty list is not a setting in use' );
		$this->assertStringNotContainsString( '10.0.0.0', $notes, 'values are never shown' );
	}

	public function test_abilities_missing_from_the_enabled_list_are_switched_off(): void {
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-post', 'aafm/update-post', 'aafm/get-posts' ) );

		$plan = $this->source->plan();
		$off  = $plan->data['disable'];

		$this->assertContains( 'site-switchboard/trash-post', $off );
		$this->assertContains( 'site-switchboard/create-post', $off );
		$this->assertNotContains( 'site-switchboard/get-post', $off );
		$this->assertNotContains( 'site-switchboard/update-post', $off );
		$this->assertNotContains( 'site-switchboard/list-posts', $off );

		$this->source->run( $plan );
		$this->assertContains( 'site-switchboard/trash-post', Settings::get( 'disabled_abilities' ) );
	}

	public function test_an_ability_with_any_enabled_source_behind_it_stays_on(): void {
		update_option( 'aafm_enabled_abilities', array( 'aafm/delete-page' ) );
		$this->assertNotContains( 'site-switchboard/trash-post', $this->source->plan()->data['disable'] );
	}

	public function test_omitted_abilities_are_switched_off_even_when_nothing_else_is_known(): void {
		update_option( 'aafm_omitted_abilities', array( 'aafm/get-user', 'aafm/get-user-meta' ) );
		$plan = $this->source->plan();
		$this->assertSame( array( 'site-switchboard/get-user' ), $plan->data['disable'] );
	}

	public function test_an_empty_enabled_list_switches_nothing_off(): void {
		update_option( 'aafm_enabled_abilities', array() );
		$plan = $this->source->plan();
		$this->assertSame( array(), $plan->data['disable'] );
		$this->assertNotEmpty( $plan->sections['tools']['notes'] );
	}

	public function test_no_allowed_bridged_abilities_turns_bridging_off(): void {
		update_option( 'aafm_enabled_bridged_abilities', array() );
		$plan = $this->source->plan();
		$this->assertFalse( $plan->data['bridge'] );

		$this->source->run( $plan );
		$this->assertFalse( Settings::get( 'bridge_public_abilities' ) );
	}

	public function test_allowlisted_bridged_abilities_are_released_from_the_schema_gate(): void {
		Settings::update( array( 'abilities_baselined' => true, 'known_abilities' => array(), 'held_abilities' => array() ) );
		\RebelCode\SiteSwitchboard\ToolGate\Gate::reset();
		$this->register_other_plugin_abilities( array( 'other-plugin/allowed-one', 'other-plugin/not-allowed' ) );
		\RebelCode\SiteSwitchboard\Server::tools();
		$this->assertContains( 'other-plugin/allowed-one', \RebelCode\SiteSwitchboard\ToolGate\Gate::held() );

		update_option( 'aafm_enabled_bridged_abilities', array( 'other-plugin/allowed-one' ) );
		$plan = $this->source->plan();
		$this->assertSame( array( 'other-plugin/allowed-one' ), $plan->data['release'] );
		$this->assertSame( 'released', array_column( $plan->sections['tools']['items'], 'to', 'label' )['other-plugin/allowed-one'] ?? null );
		$this->assertStringContainsString( 'Released from hold: other-plugin/allowed-one.', implode( ' ', $plan->sections['tools']['notes'] ) );
		$this->source->run( $plan );

		$held = \RebelCode\SiteSwitchboard\ToolGate\Gate::held();
		$this->assertNotContains( 'other-plugin/allowed-one', $held );
		$this->assertContains( 'other-plugin/not-allowed', $held );
	}

	public function test_bridging_is_untouched_when_the_plugin_stored_nothing_about_it(): void {
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->assertNull( $this->source->plan()->data['bridge'] );
		$this->source->run( $this->source->plan() );
		$this->assertTrue( Settings::get( 'bridge_public_abilities' ) );
	}

	public function test_only_ability_calls_are_imported_and_fields_are_mapped(): void {
		$this->log_row(
			array(
				'detail'     => 'Created a draft',
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - 7200 ),
			)
		);
		$this->log_row(
			array(
				'ability'    => 'aafm/get-post',
				'event_type' => 'setting_changed',
			)
		);
		$this->log_row( array( 'ability' => 'oauth:authorize' ) );
		$this->log_row( array( 'ability' => 'aafm/search-content' ) );
		$this->log_row( array( 'ability' => 'aafm/wc-list-orders' ) );

		$plan = $this->source->plan();
		$this->assertSame( 3, $plan->sections['history']['counts']['activity_to_import'] );
		$this->assertSame( 1, $plan->unmapped['wc-list-orders'] ?? 0, 'mapped names are left out, unmapped ones are not' );
		$this->assertArrayNotHasKey( 'oauth:authorize', $plan->unmapped );

		$report = $this->source->run( $plan );
		$this->assertSame( 3, $report->sections['history']['imported'] );

		global $wpdb;
		$row  = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'audit' ) . ' ORDER BY id ASC', ARRAY_A );
		$data = json_decode( $row['data'], true );
		$this->assertSame( 'imported:agent-abilities-for-mcp', $row['client_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( 'update-post', $data['tool'] );
		$this->assertSame( 'success', $data['status'] );
		$this->assertSame( 22, $data['duration_ms'] );
		$this->assertSame( 1, $data['result_count'] );
		$this->assertSame( 'id,title', $data['argument_keys'] );
		$this->assertSame( 'Created a draft', $data['detail'] );
		$this->assertSame( gmdate( 'Y-m-d H:i', time() - 7200 ), substr( $row['created_at'], 0, 16 ) );
	}

	public function test_clients_with_a_live_token_are_listed_by_name(): void {
		$this->seed_configuration();
		$plan = $this->source->plan();
		$this->assertSame( array( 'Claude Desktop' ), $plan->reconnect['clients'] );

		global $wpdb;
		$wpdb->update( $this->tbl( 'aafm_oauth_access_tokens' ), array( 'is_active' => 0 ), array( 'client_id' => self::HASH ) );
		$this->assertSame( array(), $this->source->plan()->reconnect['clients'] );
	}
}
