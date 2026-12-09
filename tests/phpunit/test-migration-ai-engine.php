<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\MigrateScreen;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Sources\AiEngine;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Migration_Ai_Engine extends TestCase {

	private const TABLES     = array( 'changes', 'oauth_clients', 'oauth_tokens' );
	private const FAKE_KEY   = 's' . 'k-FAKEPROVIDERKEY-9f3a1c77d2e84b';
	private const FAKE_ENV   = 'ENVSECRET-zz81-aa44';
	private const FAKE_TOKEN = 'FAKEBEARER-77aa-3311';

	private AiEngine $source;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'mwai_mcp_';

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}changes (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				time datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client varchar(100) NOT NULL DEFAULT '',
				tool varchar(100) NOT NULL DEFAULT '',
				object_type varchar(32) NOT NULL DEFAULT '',
				object_id varchar(191) NOT NULL DEFAULT '',
				title varchar(191) NOT NULL DEFAULT '',
				undoable tinyint(1) NOT NULL DEFAULT 0,
				note varchar(191) NOT NULL DEFAULT '',
				before_state longtext NULL,
				after_hash varchar(32) NOT NULL DEFAULT '',
				undo_of bigint(20) unsigned NULL,
				undone_at datetime NULL,
				undone_by bigint(20) unsigned NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_clients (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(64) NOT NULL,
				client_secret_hash varchar(64) NULL,
				client_name varchar(255) NULL,
				redirect_uris longtext NOT NULL,
				grant_types varchar(255) NOT NULL DEFAULT 'authorization_code,refresh_token',
				token_endpoint_auth_method varchar(32) NOT NULL DEFAULT 'none',
				scope varchar(255) NULL,
				created datetime NOT NULL,
				PRIMARY KEY (id)
			) {$charset}"
		);
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$p}oauth_tokens (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				access_token_hash varchar(64) NOT NULL,
				refresh_token_hash varchar(64) NULL,
				access_expires datetime NOT NULL,
				refresh_expires datetime NULL,
				scope varchar(255) NULL,
				created datetime NOT NULL,
				last_used datetime NULL,
				revoked tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY (id)
			) {$charset}"
		);
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'mwai_mcp_' . $table );
		}
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'mwai_mcp_' . $table );
		}
		delete_option( State::OPTION );
		delete_option( 'mwai_options' );
		delete_option( 'mwai_mcp_usage' );
		$this->source = new AiEngine();
	}

	public function tear_down(): void {
		delete_option( 'mwai_options' );
		delete_option( 'mwai_mcp_usage' );
		delete_option( 'active_plugins' );
		parent::tear_down();
	}

	private function tbl( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'mwai_mcp_' . $name;
	}

	/**
	 * Chatbot options as AI Engine stores them, with fake provider keys beside the MCP keys.
	 *
	 * @param array<string,mixed> $mcp
	 */
	private function options( array $mcp ): void {
		update_option(
			'mwai_options',
			array_merge(
				array(
					'ai_envs'          => array(
						array(
							'id'     => 'openai',
							'type'   => 'openai',
							'apikey' => self::FAKE_KEY,
						),
					),
					'mcp_envs'         => array(
						array(
							'name'   => 'outbound',
							'apikey' => self::FAKE_ENV,
						),
					),
					'mcp_bearer_token' => self::FAKE_TOKEN,
					'chatbot_defaults' => array( 'model' => 'gpt-test' ),
				),
				$mcp
			)
		);
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function change( array $row = array() ): int {
		global $wpdb;
		$wpdb->insert(
			$this->tbl( 'changes' ),
			array_merge(
				array(
					'time'         => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
					'user_id'      => $this->admin_id,
					'client'       => 'Claude',
					'tool'         => 'wp_update_post',
					'object_type'  => 'post',
					'object_id'    => '7',
					'title'        => 'Hello',
					'undoable'     => 1,
					'before_state' => '[{"target":{"kind":"post","id":7},"state":{"post_title":"Old"}}]',
					'after_hash'   => 'abc123',
				),
				$row
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function source_snapshot(): string {
		global $wpdb;
		$out = array();
		foreach ( self::TABLES as $table ) {
			$out[ $table ] = $wpdb->get_results( 'SELECT * FROM ' . $this->tbl( $table ) . ' ORDER BY id', ARRAY_A );
		}
		$out['options'] = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'mwai\\_%' ORDER BY option_name", ARRAY_A );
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

	private function our_dump(): string {
		global $wpdb;
		return wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ) )
			. wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A ) )
			. wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'approvals' ), ARRAY_A ) )
			. wp_json_encode( get_option( Settings::OPTION ) )
			. wp_json_encode( get_option( State::OPTION ) );
	}

	public function test_registered_and_detected_from_the_history_table(): void {
		$this->assertArrayHasKey( 'ai-engine', Registry::sources() );
		$this->options( array( 'module_mcp' => false ) );
		$this->assertTrue( $this->source->detect(), 'the change history table is enough' );
	}

	public function test_settings_are_mapped(): void {
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->options(
			array(
				'module_mcp'        => true,
				'mcp_abilities'     => false,
				'mcp_role'          => 'readonly',
				'mcp_approvals'     => 'site',
				'mcp_oauth_editors' => false,
			)
		);
		$plan = $this->source->plan();
		$this->assertSame( 3, $plan->sections['settings']['counts']['to_change'], 'approvals are always on here, so only three settings change' );
		$report = $this->source->run( $plan );
		$this->assertSame( 3, $report->sections['settings']['imported'] );

		$this->assertFalse( Settings::get( 'bridge_public_abilities' ) );
		$this->assertTrue( Settings::get( 'read_only_mode' ) );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
		$this->assertSame( 'administrator', Settings::get( 'role_ceiling_default' ) );
	}

	public function test_the_readwrite_role_stands_in_for_approvals_when_none_are_stored(): void {
		$this->options(
			array(
				'module_mcp' => true,
				'mcp_role'   => 'readwrite',
			)
		);
		Settings::update( array( 'destructive_requires_approval' => false ) );
		$this->source->run( $this->source->plan() );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
		$this->assertFalse( Settings::get( 'read_only_mode' ) );
	}

	public function test_approvals_off_never_weakens_this_site(): void {
		$this->options(
			array(
				'module_mcp'      => true,
				'mcp_approvals'   => 'off',
				'mcp_drafts_only' => true,
			)
		);
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->source->run( $plan );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
		$notes = implode( ' ', $plan->sections['settings']['notes'] );
		$this->assertStringContainsString( 'Approvals stay on here', $notes );
		$this->assertStringContainsString( 'Not carried over', $notes );
		$this->assertStringContainsString( 'drafts only', $notes );
	}

	public function test_nothing_is_carried_when_mcp_was_switched_off(): void {
		$this->options(
			array(
				'module_mcp' => false,
				'mcp_role'   => 'readonly',
				'mcp_core'   => false,
			)
		);
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['settings']['counts']['to_change'] );
		$this->assertSame( 0, $plan->sections['tools']['counts']['to_switch_off'] );
		$this->source->run( $plan );
		$this->assertFalse( Settings::get( 'read_only_mode' ) );
		$this->assertSame( array(), Settings::get( 'disabled_abilities' ) );
	}

	public function test_tool_groups_switched_off_become_tool_switches(): void {
		$this->options(
			array(
				'module_mcp'       => true,
				'mcp_dynamic_rest' => false,
			)
		);
		$this->source->run( $this->source->plan() );
		$off = Settings::get( 'disabled_abilities' );
		$this->assertContains( 'site-switchboard/rest-read', $off );
		$this->assertContains( 'site-switchboard/list-rest-routes', $off );
		$this->assertNotContains( 'site-switchboard/update-post', $off );

		Settings::update( array( 'disabled_abilities' => array() ) );
		$this->options(
			array(
				'module_mcp' => true,
				'mcp_core'   => false,
			)
		);
		$this->source->run( $this->source->plan() );
		$off = Settings::get( 'disabled_abilities' );
		$this->assertContains( 'site-switchboard/update-post', $off );
		$this->assertContains( 'site-switchboard/list-posts', $off );
	}

	public function test_dry_run_writes_nothing_and_source_is_untouched(): void {
		$this->options(
			array(
				'module_mcp' => true,
				'mcp_role'   => 'readonly',
				'mcp_core'   => false,
			)
		);
		$this->change();
		$this->change( array( 'tool' => 'wp_alter_post' ) );

		$source_before = $this->source_snapshot();
		$ours_before   = $this->our_state();

		$report = $this->source->run( $this->source->plan(), array( 'dry_run' => true ) );

		$this->assertTrue( $report->dry_run );
		$this->assertSame( $ours_before, $this->our_state(), 'a dry run writes nothing' );
		$this->assertSame( $source_before, $this->source_snapshot() );
		$this->assertSame( 2, $report->sections['history']['imported'], 'the report still says what would be imported' );
	}

	public function test_a_real_run_leaves_the_source_data_untouched(): void {
		global $wpdb;
		$this->options(
			array(
				'module_mcp' => true,
				'mcp_role'   => 'readonly',
			)
		);
		update_option(
			'mwai_mcp_usage',
			array(
				gmdate( 'Y-m-d' ) => array(
					'c' => 4,
					't' => array( 'wp_get_posts' => 4 ),
				),
			)
		);
		$this->change();
		$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => 'c1', 'client_name' => 'Claude Desktop', 'client_secret_hash' => 'CLIENTSECRETHASH', 'redirect_uris' => '[]', 'created' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_tokens' ), array( 'client_id' => 'c1', 'user_id' => 1, 'access_token_hash' => 'ACCESSTOKENHASH', 'refresh_token_hash' => 'REFRESHTOKENHASH', 'access_expires' => '2030-01-01 00:00:00', 'created' => '2026-01-01 00:00:00' ) );

		$before = $this->source_snapshot();
		$this->source->run( $this->source->plan() );
		$this->assertSame( $before, $this->source_snapshot() );
	}

	public function test_secrets_are_never_read_into_our_storage_or_the_report(): void {
		global $wpdb;
		$this->options(
			array(
				'module_mcp'    => true,
				'mcp_role'      => 'readonly',
				'mcp_approvals' => 'deletes',
			)
		);
		$this->change(
			array(
				'before_state' => wp_json_encode(
					array(
						array(
							'target' => array(
								'kind' => 'option',
								'name' => 'blogname',
							),
							'state'  => array(
								'value'   => 'Fine',
								'api_key' => 'plainkey-1234',
								'note'    => 'use Bearer abcdefghijklmnop1234 now',
							),
						),
					)
				),
			)
		);
		$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => 'c1', 'client_name' => 'Claude Desktop', 'client_secret_hash' => 'CLIENTSECRETHASH', 'redirect_uris' => '[]', 'created' => '2026-01-01 00:00:00' ) );
		$wpdb->insert( $this->tbl( 'oauth_tokens' ), array( 'client_id' => 'c1', 'user_id' => 1, 'access_token_hash' => 'ACCESSTOKENHASH', 'refresh_token_hash' => 'REFRESHTOKENHASH', 'access_expires' => '2030-01-01 00:00:00', 'created' => '2026-01-01 00:00:00' ) );

		$plan   = $this->source->plan();
		$report = $this->source->run( $plan );

		$everything = $this->our_dump() . wp_json_encode( $report->to_array() ) . wp_json_encode( $plan->to_array() ) . wp_json_encode( $plan->data );
		foreach ( array( self::FAKE_KEY, 'FAKEPROVIDERKEY', self::FAKE_ENV, self::FAKE_TOKEN, 'plainkey-1234', 'abcdefghijklmnop1234', 'CLIENTSECRETHASH', 'ACCESSTOKENHASH', 'REFRESHTOKENHASH', 'gpt-test' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $everything, $secret . ' must not be copied' );
		}
		$this->assertStringContainsString( 'Fine', $everything, 'harmless state is kept' );
		$this->assertSame( array( 'Claude Desktop' ), $report->reconnect['clients'] );
		$this->assertSame( array( 'AI Engine bearer token' ), $report->reconnect['keys'], 'the bearer token is listed by label only' );
	}

	public function test_history_is_imported_as_read_only_changes_with_original_time(): void {
		$this->change( array( 'time' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ) );
		$this->source->run( $this->source->plan() );

		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'changes' ), ARRAY_A );
		$this->assertNotNull( $row );
		$this->assertSame( Importer::READ_ONLY, $row['object_type'] );
		$this->assertSame( 'post:7', $row['object_id'] );
		$this->assertSame( 'update_post', $row['ability'] );
		$this->assertSame( 'imported:ai-engine', $row['client_id'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', time() - 86400 ), $row['created_at'] );
		$this->assertStringContainsString( 'Old', $row['before'] );
		$this->assertStringContainsString( 'abc123', $row['after'] );
		$this->assertFalse( Journal::undo_change( (int) $row['id'] ), 'imported history cannot be undone' );
	}

	public function test_rerunning_imports_nothing_twice_and_resumes(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->change( array( 'object_id' => (string) $i ) );
		}
		$first = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 25, $first->sections['history']['imported'] );
		$this->assertSame( 25, $this->count_rows( 'changes' ) );

		$second = $this->source->run( $this->source->plan(), array( 'batch_size' => 10 ) );
		$this->assertSame( 0, $second->sections['history']['imported'] );

		State::update( 'ai-engine', array( 'changes_last_id' => 0 ) );
		$third = $this->source->run( $this->source->plan() );
		$this->assertSame( 0, $third->sections['history']['imported'], 'rows are recognised even when the progress marker is lost' );
		$this->assertSame( 25, $this->count_rows( 'changes' ) );

		$this->change( array( 'object_id' => 'late' ) );
		$fourth = $this->source->run( $this->source->plan() );
		$this->assertSame( 1, $fourth->sections['history']['imported'] );
		$this->assertTrue( State::is_finished( 'ai-engine' ) );
	}

	public function test_a_run_can_be_limited_to_one_section(): void {
		$this->options(
			array(
				'module_mcp' => true,
				'mcp_role'   => 'readonly',
			)
		);
		$this->change();
		$this->source->run( $this->source->plan(), array( 'only' => array( 'settings' ) ) );
		$this->assertTrue( Settings::get( 'read_only_mode' ) );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_unmapped_tools_are_listed_with_their_calls(): void {
		update_option(
			'mwai_mcp_usage',
			array(
				gmdate( 'Y-m-d' ) => array(
					'c' => 9,
					't' => array(
						'wp_get_posts'        => 4,
						'wp_get_widgets'      => 3,
						'wp_site_maintenance' => 2,
					),
				),
			)
		);
		$this->change( array( 'tool' => 'wp_edit_widgets' ) );
		$plan = $this->source->plan();
		$this->assertSame(
			array(
				'get_widgets'      => 3,
				'site_maintenance' => 2,
				'edit_widgets'     => 1,
			),
			$plan->unmapped
		);
	}

	public function test_reconnect_lists_clients_with_a_live_token_only(): void {
		global $wpdb;
		foreach ( array(
			'live'    => 'ChatGPT',
			'revoked' => 'Revoked one',
			'expired' => 'Expired one',
		) as $id => $name ) {
			$wpdb->insert( $this->tbl( 'oauth_clients' ), array( 'client_id' => $id, 'client_name' => $name, 'redirect_uris' => '[]', 'created' => '2026-01-01 00:00:00' ) );
		}
		$token = array( 'user_id' => 1, 'access_token_hash' => 'x', 'access_expires' => '2030-01-01 00:00:00', 'created' => '2026-01-01 00:00:00' );
		$wpdb->insert( $this->tbl( 'oauth_tokens' ), array_merge( $token, array( 'client_id' => 'live' ) ) );
		$wpdb->insert( $this->tbl( 'oauth_tokens' ), array_merge( $token, array( 'client_id' => 'revoked', 'revoked' => 1 ) ) );
		$wpdb->insert( $this->tbl( 'oauth_tokens' ), array_merge( $token, array( 'client_id' => 'expired', 'access_expires' => '2020-01-01 00:00:00' ) ) );

		$this->assertSame( array( 'ChatGPT' ), $this->source->plan()->reconnect['clients'] );
	}

	public function test_the_name_map_only_points_at_our_abilities_or_provisional_ones(): void {
		foreach ( AiEngine::tool_map() as $tool => $entry ) {
			$this->assertStringStartsWith( 'site-switchboard/', $entry['ability'] );
			if ( ! $entry['provisional'] ) {
				$this->assertTrue( wp_has_ability( $entry['ability'] ), $tool . ' -> ' . $entry['ability'] . ' must be registered' );
			}
		}
		$this->assertSame( 'site-switchboard/replace-in-post', AiEngine::tool_map()['alter_post']['ability'] );
	}

	public function test_the_screen_warns_that_deactivating_also_turns_off_the_chatbot(): void {
		$this->grant_network_power();
		$this->options( array( 'module_mcp' => true ) );
		update_option( 'active_plugins', array( 'ai-engine/ai-engine.php' ) );
		$this->assertSame( 'ai-engine/ai-engine.php', $this->source->plugin_file() );

		ob_start();
		MigrateScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Deactivate AI Engine', $html );
		$this->assertSame( 2, substr_count( $html, 'also a chatbot' ), 'shown beside the button and in its confirmation' );
		$this->assertStringContainsString( 'data-site-switchboard-confirm="AI Engine is also a chatbot', $html );
	}

	public function test_the_pro_plugin_folder_counts_as_active_too(): void {
		update_option( 'active_plugins', array( 'ai-engine-pro/ai-engine-pro.php' ) );
		$this->assertTrue( $this->source->is_active() );
		$this->assertSame( 'ai-engine-pro/ai-engine-pro.php', $this->source->plugin_file() );
	}
}

class Test_Migration_Ai_Engine_Detect extends TestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( 'mwai_options' );
		delete_option( 'mwai_mcp_usage' );
	}

	public function test_a_chatbot_only_site_has_nothing_to_migrate(): void {
		update_option( 'mwai_options', array( 'module_mcp' => false, 'ai_envs' => array( array( 'apikey' => 's' . 'k-FAKEPROVIDERKEY-9f3a1c77d2e84b' ) ) ) );
		$this->assertFalse( ( new AiEngine() )->detect() );
		$this->assertArrayNotHasKey( 'ai-engine', Registry::detected() );
	}

	public function test_the_mcp_switch_or_leftover_call_counters_are_enough(): void {
		update_option( 'mwai_options', array( 'module_mcp' => true ) );
		$this->assertTrue( ( new AiEngine() )->detect() );

		update_option( 'mwai_options', array( 'module_mcp' => false ) );
		update_option( 'mwai_mcp_usage', array( gmdate( 'Y-m-d' ) => array( 'c' => 3 ) ) );
		$this->assertTrue( ( new AiEngine() )->detect() );
	}
}
