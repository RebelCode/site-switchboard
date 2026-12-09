<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Migration\Sources\EnableAbilitiesForMcp;
use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

require_once __DIR__ . '/class-legacy-source-testcase.php';

class Test_Migration_Enable_Abilities extends Legacy_Source_TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}ewpa_activity_log (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ability varchar(100) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'success',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY user_id (user_id),
				KEY created_at (created_at)
			) {$charset}"
		);
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'ewpa_activity_log' );
		parent::tear_down_after_class();
	}

	public function tear_down(): void {
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	protected function make_source(): LegacySource {
		return new EnableAbilitiesForMcp();
	}

	protected function source_tables(): array {
		global $wpdb;
		return array( $wpdb->prefix . 'ewpa_activity_log' );
	}

	protected function source_options_like(): string {
		return 'ewpa\\_%';
	}

	protected function seed_call( int $age = 3600, string $tool = '' ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'ewpa_activity_log',
			array(
				'user_id'    => $this->admin_id,
				'ability'    => '' !== $tool ? $tool : 'ewpa/get-post',
				'status'     => 'success',
				'created_at' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - $age ) ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	protected function seed_everything(): int {
		update_option( 'ewpa_enabled_abilities', array( 'ewpa/get-posts', 'ewpa/get-post' ) );
		update_option( 'ewpa_api_key', 'EWPAKEYSECRET' . str_repeat( 'x', 40 ) );
		$this->seed_call();
		$this->seed_call( 7200, 'ewpa/search-replace' );
		$this->seed_call( 7300, 'ewpa/clear-cache' );
		return 3;
	}

	/**
	 * @param array<int,string> $enabled
	 */
	private function enabled( array $enabled ): void {
		update_option( 'ewpa_enabled_abilities', $enabled );
	}

	private function off(): array {
		return Settings::get( 'disabled_abilities' );
	}

	public function test_abilities_missing_from_the_enabled_list_are_switched_off(): void {
		$this->enabled( array( 'ewpa/get-posts', 'ewpa/get-post', 'ewpa/create-post', 'ewpa/get-comments', 'core/get-site-info' ) );

		$plan = $this->source->plan();
		$this->source->run( $plan );
		$off = $this->off();

		$this->assertContains( 'site-switchboard/trash-post', $off, 'ewpa/delete-post is not enabled' );
		$this->assertContains( 'site-switchboard/update-post', $off );
		$this->assertContains( 'site-switchboard/replace-in-post', $off );
		$this->assertContains( 'site-switchboard/list-plugins', $off );
		$this->assertNotContains( 'site-switchboard/get-post', $off );
		$this->assertNotContains( 'site-switchboard/list-posts', $off, 'get-posts is on even though get-pages is not' );
		$this->assertNotContains( 'site-switchboard/create-post', $off );
		$this->assertNotContains( 'site-switchboard/list-comments', $off );
		$this->assertNotContains( 'site-switchboard/get-site-info', $off, 'core/get-site-info is on although ewpa/site-stats is not' );
	}

	public function test_an_ability_is_off_only_when_every_ability_behind_it_is_off(): void {
		$this->enabled( array( 'ewpa/get-pages' ) );
		$this->source->run( $this->source->plan() );
		$this->assertNotContains( 'site-switchboard/list-posts', $this->off() );
		$this->assertContains( 'site-switchboard/get-post', $this->off(), 'neither get-post nor get-page is enabled' );

		Settings::update( array( 'disabled_abilities' => array() ) );
		$this->enabled( array( 'ewpa/get-post' ) );
		$this->source->run( $this->source->plan() );
		$this->assertContains( 'site-switchboard/list-posts', $this->off() );
		$this->assertNotContains( 'site-switchboard/get-post', $this->off() );
	}

	public function test_spanish_names_count_as_their_english_ones(): void {
		$this->enabled( array( 'ewpa/obtener-posts', 'ewpa/crear-post', 'ewpa/actualizar-post' ) );
		$this->source->run( $this->source->plan() );
		$off = $this->off();
		$this->assertNotContains( 'site-switchboard/list-posts', $off );
		$this->assertNotContains( 'site-switchboard/create-post', $off );
		$this->assertNotContains( 'site-switchboard/update-post', $off );
		$this->assertContains( 'site-switchboard/trash-post', $off );
	}

	public function test_no_saved_list_means_defaults_and_nothing_is_switched_off(): void {
		$this->seed_call();
		$plan = $this->source->plan();
		$this->assertSame( 0, $plan->sections['tools']['counts']['to_switch_off'] );
		$this->source->run( $plan );
		$this->assertSame( array(), $this->off() );
		$this->assertStringContainsString( 'no saved ability list', implode( ' ', $plan->sections['tools']['notes'] ) );
	}

	public function test_switching_off_merges_with_what_is_already_off(): void {
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/restore-post' ) ) );
		$this->enabled( array( 'ewpa/get-post', 'ewpa/get-posts' ) );
		$plan = $this->source->plan();
		$this->source->run( $plan );
		$this->assertContains( 'site-switchboard/restore-post', $this->off() );
		$this->assertContains( 'site-switchboard/trash-post', $this->off() );

		$again = $this->source->plan();
		$this->assertSame( 0, $again->sections['tools']['counts']['to_switch_off'] );
		$this->assertGreaterThan( 0, $again->sections['tools']['counts']['already_off'] );
	}

	public function test_blocked_abilities_from_other_plugins_are_switched_off_here_too(): void {
		update_option( 'ewpa_thirdparty_disabled', array( 'fluent-forms/get-forms', 'not a name', 'site-switchboard/get-post', 'cf7/list-forms' ) );
		$this->source->run( $this->source->plan() );
		$off = $this->off();
		$this->assertContains( 'fluent-forms/get-forms', $off );
		$this->assertContains( 'cf7/list-forms', $off );
		$this->assertNotContains( 'not a name', $off );
		$this->assertNotContains( 'site-switchboard/get-post', $off, 'never switches off our own abilities by a foreign name' );
	}

	public function test_history_is_imported_with_original_time_converted_to_utc(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$local = get_date_from_gmt( $this->a_day_ago );
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'ewpa_activity_log',
			array(
				'user_id'    => $this->admin_id,
				'ability'    => 'ewpa/obtener-posts',
				'status'     => 'error',
				'created_at' => $local,
			)
		);
		$id = (int) $wpdb->insert_id;

		$this->source->run( $this->source->plan() );

		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'audit' ) . " WHERE event = 'imported_tool_call'", ARRAY_A );
		$this->assertNotNull( $row );
		$this->assertSame( 'imported:enable-abilities-for-mcp', $row['client_id'] );
		$this->assertSame( $this->admin_id, (int) $row['user_id'] );
		$this->assertSame( $this->a_day_ago, $row['created_at'] );
		$data = json_decode( $row['data'], true );
		$this->assertSame( 'ewpa/get-posts', $data['tool'] );
		$this->assertSame( 'site-switchboard/list-posts', $data['ability'] );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( $id, $data['source_id'] );
	}

	public function test_old_rows_are_judged_by_utc_time_too(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$this->seed_call( 31 * DAY_IN_SECONDS );
		$this->seed_call( 29 * DAY_IN_SECONDS );
		Settings::update( array( 'audit_retention_days' => 30 ) );
		$plan = $this->source->plan();
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_too_old'] );
		$this->assertSame( 1, $plan->sections['history']['counts']['activity_to_import'] );
	}

	public function test_the_api_key_and_clients_are_never_copied_and_are_listed_by_name(): void {
		update_option( 'ewpa_api_key', 'EWPAKEYSECRET' . str_repeat( 'x', 40 ) );
		update_option(
			'ewpa_oauth_clients',
			array(
				'ewpa_1' => array(
					'client_id'          => 'ewpa_1',
					'client_name'        => 'Claude Desktop',
					'client_secret_hash' => 'OAUTHCLIENTHASH',
					'redirect_uris'      => array( 'https://example.com/cb' ),
				),
				'ewpa_2' => array(
					'client_id'   => 'ewpa_2',
					'client_name' => 'ChatGPT',
				),
			)
		);
		$this->seed_call();
		$report = $this->source->run( $this->source->plan() );

		global $wpdb;
		$dump = wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit' ), ARRAY_A ) )
			. wp_json_encode( get_option( Settings::OPTION ) )
			. wp_json_encode( get_option( State::OPTION ) );
		foreach ( array( 'EWPAKEYSECRET', 'OAUTHCLIENTHASH', 'ewpa_1' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump, $secret . ' must not be copied' );
		}
		$this->assertSame( array( 'ChatGPT', 'Claude Desktop' ), $report->reconnect['clients'] );
		$this->assertSame( array( 'API key' ), $report->reconnect['keys'] );
	}

	public function test_unmapped_abilities_in_the_history_are_listed_with_their_calls(): void {
		$this->seed_call( 3600, 'ewpa/get-post' );
		$this->seed_call( 3600, 'ewpa/clear-cache' );
		$this->seed_call( 3600, 'ewpa/clear-cache' );
		$this->seed_call( 3600, 'ewpa/wc-get-orders' );
		$this->assertSame(
			array(
				'ewpa/clear-cache'   => 2,
				'ewpa/wc-get-orders' => 1,
			),
			$this->source->plan()->unmapped
		);
	}

	public function test_every_mapped_name_is_an_ability_of_the_plugin(): void {
		foreach ( array_keys( EnableAbilitiesForMcp::tool_map() ) as $name ) {
			$this->assertMatchesRegularExpression( '#^(core|ewpa)/[a-z-]+$#', $name );
		}
	}
}
