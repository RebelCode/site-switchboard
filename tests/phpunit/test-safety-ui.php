<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\AuditQuery;
use RebelCode\SiteSwitchboard\Admin\Screens\AuditScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Admin\Screens\SettingsScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\ToolsScreen;
use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\CallGuard;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Retention;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

class Redirected extends \RuntimeException {}

class Test_Safety_Ui extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Screens::boot();
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new Redirected( (string) $location );
			}
		);
		Guard::end_call();
	}

	public function tear_down(): void {
		$_POST = $_GET = $_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function run_action( string $action, array $data = array(), bool $with_nonce = true ): string {
		$_POST = $_REQUEST = $data;
		if ( $with_nonce ) {
			$_POST['_wpnonce'] = $_REQUEST['_wpnonce'] = wp_create_nonce( $action );
		}
		try {
			do_action( 'admin_post_' . $action );
		} catch ( Redirected $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Action did not redirect.' );
	}

	private function make_change(): array {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original title', 'post_content' => 'Original body', 'post_status' => 'draft' ) );
		$result  = UpdatePost::execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Changed title',
				'content' => 'Changed body',
			)
		);
		return array( $post_id, (int) $result['change_id'] );
	}

	public function actions_provider(): array {
		return array_map(
			static fn( $action ) => array( $action ),
			array( Actions::UNDO_CHANGE, Actions::UNDO_SESSION, Actions::DECIDE, Actions::SAVE_TOOLS, Actions::READ_ONLY, Actions::SAVE_SETTINGS, Actions::KILL_SWITCH, Actions::EXPORT_AUDIT )
		);
	}

	/**
	 * @dataProvider actions_provider
	 */
	public function test_every_action_rejects_a_bad_nonce( string $action ): void {
		$_POST = $_REQUEST = array( '_wpnonce' => 'bogus' );
		$this->expectException( \WPDieException::class );
		do_action( 'admin_post_' . $action );
	}

	/**
	 * @dataProvider actions_provider
	 */
	public function test_every_action_rejects_a_missing_nonce( string $action ): void {
		$_POST = $_REQUEST = array();
		$this->expectException( \WPDieException::class );
		do_action( 'admin_post_' . $action );
	}

	/**
	 * @dataProvider actions_provider
	 */
	public function test_every_action_rejects_a_user_without_manage_options( string $action ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST = $_REQUEST = array( '_wpnonce' => wp_create_nonce( $action ) );
		try {
			do_action( 'admin_post_' . $action );
			$this->fail( 'Expected the action to be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertSame( 0, $this->count_rows( 'audit', "event IN ('settings_changed','kill_switch_on','tools_changed')" ) );
	}

	public function test_all_actions_are_registered_on_admin_post(): void {
		foreach ( Actions::all() as $action ) {
			$this->assertNotFalse( has_action( 'admin_post_' . $action ), $action );
		}
	}

	public function test_undo_change_via_ui_handler_restores_the_post(): void {
		list( $post_id, $change_id ) = $this->make_change();
		$this->assertSame( 'Changed title', get_post( $post_id )->post_title );

		$location = $this->run_action( Actions::UNDO_CHANGE, array( 'change_id' => $change_id ) );

		$this->assertStringContainsString( 'site_switchboard_notice=undone', $location );
		$this->assertSame( 'Original title', get_post( $post_id )->post_title );
		$this->assertNotNull( Journal::get_change( $change_id )['undone_at'] );
	}

	public function test_undoing_an_already_undone_change_reports_failure(): void {
		list( , $change_id ) = $this->make_change();
		$this->run_action( Actions::UNDO_CHANGE, array( 'change_id' => $change_id ) );
		$location = $this->run_action( Actions::UNDO_CHANGE, array( 'change_id' => $change_id ) );
		$this->assertStringContainsString( 'site_switchboard_notice=undo_failed', $location );
	}

	public function test_undo_session_via_ui_handler_restores_everything(): void {
		list( $first ) = $this->make_change();
		list( $second ) = $this->make_change();

		$location = $this->run_action( Actions::UNDO_SESSION, array( 'session_id' => 'test-session' ) );

		$this->assertStringContainsString( 'site_switchboard_notice=session_undone', $location );
		$this->assertSame( 'Original title', get_post( $first )->post_title );
		$this->assertSame( 'Original title', get_post( $second )->post_title );
		$this->assertSame( 0, $this->count_rows( 'changes', 'undone_at IS NULL' ) );
	}

	private function pending_approval(): int {
		try {
			Guard::check( 'other/delete-thing', array( 'id' => 5 ), true );
		} catch ( GuardException $e ) {
			return (int) $e->approval_id();
		}
		$this->fail( 'Expected an approval request.' );
	}

	public function test_approve_handler_approves_and_the_agent_call_then_runs(): void {
		$id = $this->pending_approval();

		$location = $this->run_action( Actions::DECIDE, array( 'approval_id' => $id, 'decision' => 'approve' ) );

		$this->assertStringContainsString( 'site_switchboard_notice=approved', $location );
		$row = Guard::get_approval( $id );
		$this->assertSame( 'approved', $row['status'] );
		$this->assertSame( $this->admin_id, (int) $row['decided_by'] );
		Guard::check( 'other/delete-thing', array( 'id' => 5 ), true );
		$this->assertSame( 'executed', Guard::get_approval( $id )['status'] );
	}

	public function test_reject_handler_rejects(): void {
		$id       = $this->pending_approval();
		$location = $this->run_action( Actions::DECIDE, array( 'approval_id' => $id, 'decision' => 'reject' ) );

		$this->assertStringContainsString( 'site_switchboard_notice=rejected', $location );
		$this->assertSame( 'rejected', Guard::get_approval( $id )['status'] );
		$this->expectException( GuardException::class );
		Guard::check( 'other/delete-thing', array( 'id' => 5 ), true );
	}

	public function test_deciding_twice_or_with_a_bad_decision_fails(): void {
		$id = $this->pending_approval();
		$this->run_action( Actions::DECIDE, array( 'approval_id' => $id, 'decision' => 'reject' ) );

		$again = $this->run_action( Actions::DECIDE, array( 'approval_id' => $id, 'decision' => 'approve' ) );
		$this->assertStringContainsString( 'site_switchboard_notice=decide_failed', $again );
		$this->assertSame( 'rejected', Guard::get_approval( $id )['status'] );

		$id2 = $this->pending_approval();
		$bad = $this->run_action( Actions::DECIDE, array( 'approval_id' => $id2, 'decision' => 'maybe' ) );
		$this->assertStringContainsString( 'site_switchboard_notice=decide_failed', $bad );
		$this->assertSame( 'pending', Guard::get_approval( $id2 )['status'] );
	}

	public function test_toggling_a_tool_off_removes_it_from_the_server_tool_list(): void {
		$this->assertContains( UpdatePost::NAME, Server::tools() );

		$this->run_action( Actions::SAVE_TOOLS, array( 'enabled' => array( 'site-switchboard/get-site-info' ) ) );

		$this->assertNotContains( UpdatePost::NAME, Server::tools() );
		$this->assertContains( 'site-switchboard/get-site-info', Server::tools() );
		$this->assertContains( UpdatePost::NAME, Server::candidate_tools() );

		$this->run_action( Actions::SAVE_TOOLS, array( 'enabled' => array( 'site-switchboard/get-site-info', UpdatePost::NAME ) ) );
		$this->assertContains( UpdatePost::NAME, Server::tools() );
	}

	public function test_server_registration_receives_the_filtered_tool_list(): void {
		$spy = new class() {
			public array $tools = array();

			public function create_server( ...$args ): void {
				$this->tools = $args[9];
			}
		};

		Server::register_server( $spy );
		$this->assertContains( UpdatePost::NAME, $spy->tools );

		$this->run_action( Actions::SAVE_TOOLS, array( 'enabled' => array( 'site-switchboard/get-site-info' ) ) );
		Server::register_server( $spy );
		$this->assertSame( array( 'site-switchboard/get-site-info' ), $spy->tools );
	}

	public function test_tools_list_over_rest_serves_the_registered_tools(): void {
		$names = $this->tools_list_names();
		$this->assertContains( 'site-switchboard-get-site-info', $names );
	}

	/**
	 * @return array<int,string>
	 */
	private function tools_list_names(): array {
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );
		$list    = $this->mcp_rpc( $server, 'tools/list', array(), $session );
		$tools   = $list['data']['result']['tools'] ?? array();
		return array_map( static fn( $tool ) => $tool['name'], $tools );
	}

	public function test_read_only_mode_drops_every_non_readonly_tool_and_blocks_guard(): void {
		$this->run_action( Actions::READ_ONLY, array( 'read_only' => '1' ) );

		$tools = Server::tools();
		$this->assertContains( 'site-switchboard/get-site-info', $tools );
		$this->assertNotContains( UpdatePost::NAME, $tools );

		$post_id = self::factory()->post->create( array( 'post_title' => 'Keep' ) );
		$result  = UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'Nope' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'Keep', get_post( $post_id )->post_title );

		$this->run_action( Actions::READ_ONLY, array( 'read_only' => '0' ) );
		$this->assertContains( UpdatePost::NAME, Server::tools() );
	}

	public function test_kill_switch_handler_toggles_the_setting_and_audits(): void {
		$this->run_action( Actions::KILL_SWITCH, array( 'kill_switch' => '1' ) );
		$this->assertTrue( Settings::get( 'kill_switch' ) );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'kill_switch_on'" ) );
		$this->run_action( Actions::KILL_SWITCH, array( 'kill_switch' => '0' ) );
		$this->assertFalse( Settings::get( 'kill_switch' ) );
	}

	public function test_settings_handler_saves_and_clamps(): void {
		$this->run_action(
			Actions::SAVE_SETTINGS,
			array(
				'role_ceiling_default' => 'author',
				'calls_per_minute'     => '15',
				'writes_per_session'   => '-4',
				'media_upload_max_mb'  => '0',
				'audit_retention_days' => '30',
				'approval_ttl_hours'   => '2',
			)
		);
		$s = Settings::all();
		$this->assertSame( 'author', $s['role_ceiling_default'] );
		$this->assertSame( 15, $s['calls_per_minute'] );
		$this->assertSame( 4, $s['writes_per_session'] );
		$this->assertSame( 1, $s['media_upload_max_mb'] );
		$this->assertSame( 30, $s['audit_retention_days'] );
		$this->assertSame( 2 * HOUR_IN_SECONDS, $s['approval_ttl'] );
		$this->assertTrue( $s['destructive_requires_approval'], 'the saved form cannot switch approvals off' );
		$this->assertFalse( $s['ceiling_unfiltered_html'] );

		$this->run_action( Actions::SAVE_SETTINGS, array( 'role_ceiling_default' => 'not-a-role', 'destructive_requires_approval' => '1' ) );
		$this->assertSame( 'editor', Settings::get( 'role_ceiling_default' ) );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
	}

	public function test_settings_screen_offers_unfiltered_html_for_agents_off_by_default(): void {
		ob_start();
		SettingsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<input type="checkbox" name="ceiling_unfiltered_html" value="1">/', $html );

		$this->run_action( Actions::SAVE_SETTINGS, array( 'ceiling_unfiltered_html' => '1' ) );
		$this->assertTrue( Settings::get( 'ceiling_unfiltered_html' ) );

		ob_start();
		SettingsScreen::render();
		$this->assertMatchesRegularExpression( '/name="ceiling_unfiltered_html" value="1" checked=.checked./', (string) ob_get_clean() );

		$this->run_action( Actions::SAVE_SETTINGS, array() );
		$this->assertFalse( Settings::get( 'ceiling_unfiltered_html' ) );
	}

	public function test_csv_export_has_filtered_rows_and_neutralises_formulas(): void {
		Audit::log( 'alpha', array( 'note' => 'first' ) );
		Audit::log( 'beta', array( 'note' => '=HYPERLINK("http://example.com")' ) );
		Audit::log( 'beta', array( 'note' => 'second' ) );

		$all = AuditQuery::csv( AuditQuery::filters( array() ) );
		$this->assertSame( 4, count( array_filter( explode( "\n", trim( $all ) ) ) ), 'header plus three rows' );

		$beta = AuditQuery::csv( AuditQuery::filters( array( 'event' => 'beta' ) ) );
		$this->assertStringContainsString( 'beta', $beta );
		$this->assertStringNotContainsString( 'alpha', $beta );
		$this->assertSame( 3, count( array_filter( explode( "\n", trim( $beta ) ) ) ) );

		$this->assertSame( "'=1+1", AuditQuery::safe_cell( '=1+1' ) );
		$this->assertSame( "'@cmd", AuditQuery::safe_cell( '@cmd' ) );
		$this->assertSame( 'plain', AuditQuery::safe_cell( 'plain' ) );

		$none = AuditQuery::csv( AuditQuery::filters( array( 'event' => 'nothing-like-this' ) ) );
		$this->assertSame( 1, count( array_filter( explode( "\n", trim( $none ) ) ) ), 'header only' );
	}

	public function test_audit_filters_by_user_client_and_dates(): void {
		Audit::log( 'one' );
		global $wpdb;
		$wpdb->update( Schema::table( 'audit' ), array( 'created_at' => '2020-01-15 10:00:00' ), array( 'event' => 'one' ) );
		Audit::log( 'two' );

		$old = AuditQuery::filters( array( 'from' => '2020-01-01', 'to' => '2020-01-31' ) );
		$this->assertSame( 1, AuditQuery::count( $old ) );
		$this->assertSame( 'one', AuditQuery::rows( $old, 10 )[0]['event'] );

		$this->assertSame( 2, AuditQuery::count( AuditQuery::filters( array( 'user' => (string) $this->admin_id ) ) ) );
		$this->assertSame( 0, AuditQuery::count( AuditQuery::filters( array( 'client' => 'nobody' ) ) ) );
		$this->assertSame( '', AuditQuery::filters( array( 'from' => 'garbage' ) )['from'] );
	}

	public function test_retention_prunes_old_rows_and_honours_the_setting(): void {
		global $wpdb;
		Audit::log( 'old-entry' );
		Audit::log( 'new-entry' );
		$wpdb->update( Schema::table( 'audit' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ), array( 'event' => 'old-entry' ) );

		Settings::update( array( 'audit_retention_days' => 0 ) );
		$this->assertSame( 0, Retention::prune() );
		$this->assertSame( 2, $this->count_rows( 'audit' ) );

		Settings::update( array( 'audit_retention_days' => 90 ) );
		$this->assertSame( 0, Retention::prune() );

		Settings::update( array( 'audit_retention_days' => 30 ) );
		$this->assertSame( 1, Retention::prune() );
		$this->assertSame( 0, $this->count_rows( 'audit', "event = 'old-entry'" ) );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'new-entry'" ) );
	}

	public function test_retention_is_scheduled_and_runs_on_its_cron_hook(): void {
		Retention::schedule();
		$this->assertNotFalse( wp_next_scheduled( Retention::HOOK ) );
		$this->assertNotFalse( has_action( Retention::HOOK, array( Retention::class, 'prune' ) ) );
	}

	public function test_every_tool_call_counts_toward_the_minute_limit(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 2 ) );
		$tool = new class() {
			public function get_observability_context(): array {
				return array( 'ability_name' => 'site-switchboard/get-site-info' );
			}
		};

		$this->assertSame( array(), CallGuard::before_call( array(), 'x', $tool ) );
		CallGuard::after_call( null );
		$this->assertSame( array(), CallGuard::before_call( array(), 'x', $tool ) );
		CallGuard::after_call( null );
		$third = CallGuard::before_call( array(), 'x', $tool );
		$this->assertWPError( $third );
		$this->assertSame( 'site_switchboard_rate_limited', $third->get_error_code() );
	}

	/**
	 * @return object The tool of update-post, as the adapter passes it.
	 */
	private function write_tool() {
		return new class() {
			public function get_observability_context(): array {
				return array( 'ability_name' => 'site-switchboard/update-post' );
			}
		};
	}

	/**
	 * @return array<int,int> Calls counted, by minute.
	 */
	private function minute_counts(): array {
		global $wpdb;
		$counts = array();
		foreach ( $wpdb->get_results( 'SELECT bucket, used FROM `' . Schema::table( 'counters' ) . "` WHERE bucket LIKE 'm:%'" ) as $row ) {
			$counts[ (int) substr( strrchr( $row->bucket, ':' ), 1 ) ] = (int) $row->used;
		}
		ksort( $counts );
		return $counts;
	}

	public function test_a_write_that_runs_past_the_minute_counts_once_in_the_minute_it_started(): void {
		Settings::update( array( 'calls_per_minute' => 2 ) );
		$tool    = $this->write_tool();
		$post_id = self::factory()->post->create( array( 'post_title' => 'T', 'post_status' => 'draft' ) );
		$minute  = 29000000;

		$this->hold_clock( $minute * 60 + 59 );
		$args = CallGuard::before_call( array( 'post_id' => $post_id, 'title' => 'T1' ), 'x', $tool );
		$this->assertIsArray( $args );
		$this->hold_clock( ( $minute + 1 ) * 60 );
		$result = UpdatePost::execute( $args );
		$this->assertIsArray( $result );
		CallGuard::after_call( $result );

		$this->assertSame( array( $minute => 1 ), $this->minute_counts() );
	}

	public function test_the_call_limit_starts_again_with_each_clock_minute(): void {
		Settings::update( array( 'calls_per_minute' => 2 ) );
		$tool    = $this->write_tool();
		$post_id = self::factory()->post->create( array( 'post_title' => 'T', 'post_status' => 'draft' ) );
		$minute  = 29000000;
		$n       = 0;

		foreach ( array( $minute * 60 + 59, ( $minute + 1 ) * 60 ) as $now ) {
			$this->hold_clock( $now );
			for ( $i = 1; $i <= 2; $i++ ) {
				$args = CallGuard::before_call( array( 'post_id' => $post_id, 'title' => 'T' . ( ++$n ) ), 'x', $tool );
				$this->assertIsArray( $args, "call $n runs" );
				CallGuard::after_call( UpdatePost::execute( $args ) );
			}
			$over = CallGuard::before_call( array( 'post_id' => $post_id, 'title' => 'over' ), 'x', $tool );
			$this->assertWPError( $over );
			$this->assertSame( 'site_switchboard_rate_limited', $over->get_error_code() );
			CallGuard::after_call( $over );
		}
		$this->assertSame( array( $minute => 2, $minute + 1 => 2 ), $this->minute_counts(), 'a refused call is not counted' );
	}

	public function test_a_write_counts_once_not_twice(): void {
		Settings::update( array( 'calls_per_minute' => 2 ) );
		$this->hold_clock();
		$tool    = $this->write_tool();
		$post_id = self::factory()->post->create( array( 'post_title' => 'T', 'post_status' => 'draft' ) );

		for ( $i = 1; $i <= 2; $i++ ) {
			$args = CallGuard::before_call( array( 'post_id' => $post_id, 'title' => 'T' . $i ), 'x', $tool );
			$this->assertIsArray( $args, "call $i passes the pre-call hook" );
			$result = UpdatePost::execute( $args );
			$this->assertIsArray( $result, "call $i runs" );
			CallGuard::after_call( $result );
		}
		$this->assertWPError( CallGuard::before_call( array( 'post_id' => $post_id, 'title' => 'T3' ), 'x', $tool ) );
	}

	public function test_bridged_non_readonly_abilities_go_through_guard(): void {
		$this->register_bridged();
		$tool = new class() {
			public function get_observability_context(): array {
				return array( 'ability_name' => 'other-plugin/wipe-cache' );
			}
		};

		$result = CallGuard::before_call( array( 'scope' => 'all' ), 'x', $tool );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( 1, $this->count_rows( 'approvals', "status = 'pending'" ) );

		Settings::update( array( 'kill_switch' => true ) );
		$killed = CallGuard::before_call( array( 'scope' => 'x' ), 'x', $tool );
		$this->assertSame( 'site_switchboard_kill_switch', $killed->get_error_code() );

		$read_tool = new class() {
			public function get_observability_context(): array {
				return array( 'ability_name' => 'other-plugin/list-things' );
			}
		};
		$this->assertSame( array(), CallGuard::before_call( array(), 'x', $read_tool ), 'bridged reads are not gated by the kill switch' );
	}

	public function test_calls_outside_an_mcp_request_are_ignored(): void {
		Context::set( null );
		Settings::update( array( 'calls_per_minute' => 1 ) );
		$this->assertSame( array( 'a' => 1 ), CallGuard::before_call( array( 'a' => 1 ), 'x', null ) );
		$this->assertSame( array( 'a' => 1 ), CallGuard::before_call( array( 'a' => 1 ), 'x', null ) );
	}

	private function register_bridged(): void {
		$register = static function () {
			if ( ! wp_has_ability_category( 'other-cat' ) ) {
				wp_register_ability_category( 'other-cat', array( 'label' => 'Other plugin', 'description' => 'Test' ) );
			}
			foreach ( array( 'other-plugin/wipe-cache' => false, 'other-plugin/list-things' => true ) as $name => $readonly ) {
				if ( wp_has_ability( $name ) ) {
					continue;
				}
				wp_register_ability(
					$name,
					array(
						'label'               => $readonly ? 'List things' : 'Wipe cache',
						'description'         => 'Bridged test ability',
						'category'            => 'other-cat',
						'input_schema'        => array( 'type' => 'object' ),
						'execute_callback'    => static fn() => array( 'ok' => true ),
						'permission_callback' => '__return_true',
						'meta'                => array(
							'annotations' => array( 'readonly' => $readonly, 'destructive' => ! $readonly ),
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

	public function test_activity_screen_groups_sessions_shows_diff_and_undone_state(): void {
		list( $post_id, $change_id ) = $this->make_change();
		Context::set( new Context( 'second-session', 'claude-desktop', $this->admin_id ) );
		UpdatePost::execute( array( 'post_id' => $post_id, 'status' => 'draft' ) );
		Journal::undo_change( $change_id );

		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();

		$this->assertSame( 2, preg_match_all( '/<details class="site-switchboard-session"/', $html ) );
		$this->assertStringContainsString( 'claude-desktop', $html );
		$this->assertStringContainsString( 'Changed title', $html );
		$this->assertStringContainsString( 'Original title', $html );
		$this->assertStringContainsString( 'Undo this change', $html );
		$this->assertStringContainsString( 'Undo whole session', $html );
		$this->assertStringContainsString( 'Undone', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
	}

	public function test_activity_screen_escapes_hostile_values(): void {
		Journal::record( 'x/y', 'option', 'evil', array( 'exists' => true, 'value' => '<script>alert(1)</script>' ), array( 'exists' => true, 'value' => 'safe' ) );
		global $wpdb;
		$wpdb->update( Schema::table( 'changes' ), array( 'client_id' => '<img src=x onerror=alert(2)>' ), array( 'object_type' => 'option' ) );

		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_activity_screen_empty_state(): void {
		ob_start();
		ActivityScreen::render();
		$this->assertStringContainsString( 'No changes yet', (string) ob_get_clean() );
	}

	public function test_approvals_screen_pending_history_expiry_and_badge_count(): void {
		$id = $this->pending_approval();
		$this->assertSame( 1, ApprovalsScreen::pending_count() );

		ob_start();
		ApprovalsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'other/delete-thing', $html );
		$this->assertStringContainsString( 'Expires in', $html );
		$this->assertStringContainsString( 'Approve', $html );
		$this->assertStringContainsString( 'Reject', $html );
		$this->assertStringContainsString( 'data-site-switchboard-confirm', $html );

		Guard::decide( $id, 'rejected', $this->admin_id );
		$this->assertSame( 0, ApprovalsScreen::pending_count() );
		$_GET['tab'] = 'history';
		ob_start();
		ApprovalsScreen::render();
		$history = (string) ob_get_clean();
		$this->assertStringContainsString( 'Rejected', $history );

		global $wpdb;
		$wpdb->update( Schema::table( 'approvals' ), array( 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ), array( 'id' => $id ) );
		$this->assertSame( 0, ApprovalsScreen::pending_count(), 'expired requests are not counted' );
	}

	public function test_menu_badge_shows_pending_count(): void {
		$this->pending_approval();
		global $menu, $submenu;
		$menu    = array( array( 'Site Switchboard', 'manage_options', 'site-switchboard' ) );
		$submenu = array( 'site-switchboard' => array( array( 'Approvals', 'manage_options', 'site-switchboard-approvals' ), array( 'Tools', 'manage_options', 'site-switchboard-tools' ) ) );
		Screens::add_pending_badge();
		$this->assertStringContainsString( 'awaiting-mod">1<', $menu[0][0] );
		$this->assertStringContainsString( 'awaiting-mod">1<', $submenu['site-switchboard'][0][0] );
		$this->assertStringNotContainsString( 'awaiting-mod', $submenu['site-switchboard'][1][0] );
	}

	public function test_audit_and_settings_screens_render(): void {
		Audit::log( 'sample_event', array( 'ability' => 'x/y' ) );
		ob_start();
		AuditScreen::render();
		$audit = (string) ob_get_clean();
		$this->assertStringContainsString( 'sample_event', $audit );
		$this->assertStringContainsString( 'Export CSV', $audit );
		$this->assertStringContainsString( 'action=site_switchboard_export_audit', $audit );

		ob_start();
		SettingsScreen::render();
		$settings = (string) ob_get_clean();
		$this->assertStringContainsString( 'Pause all AI changes', $settings );
		$this->assertStringContainsString( 'name="calls_per_minute"', $settings );
		$this->assertStringContainsString( 'name="role_ceiling_default"', $settings );
	}

	public function test_pages_hook_into_the_menu_actions(): void {
		foreach ( Screens::PAGES as $page ) {
			$this->assertNotFalse( has_action( 'site_switchboard_admin_page_site-switchboard-' . $page ), $page );
		}
		$this->assertFalse( has_action( 'site_switchboard_admin_page_site-switchboard' ) );
		$this->assertFalse( has_action( 'site_switchboard_admin_page_site-switchboard-connections' ) );
	}
}
