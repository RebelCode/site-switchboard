<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\CallGuard;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

class Test_Bridging_Safety extends TestCase {

	private const WRITE       = 'bridge-test/tag-item';
	private const DESTRUCTIVE = 'bridge-test/purge';
	private const UNMARKED    = 'bridge-test/unmarked';
	private const READ        = 'bridge-test/list';
	private const FAILS       = 'bridge-test/fails';
	private const THROWS      = 'bridge-test/throws';
	private const READ_FAILS  = 'bridge-test/read-fails';

	/** @var array<int,mixed> */
	private array $ran = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		delete_option( Gate::CONNECTIONS_OPTION );
		Gate::reset();
		Guard::end_call();
		$this->ran = array();
		$this->register();
	}

	public function tear_down(): void {
		foreach ( array( self::WRITE, self::DESTRUCTIVE, self::UNMARKED, self::READ, self::FAILS, self::THROWS, self::READ_FAILS ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		Gate::reset();
		Guard::end_call();
		kses_remove_filters();
		parent::tear_down();
	}

	private function register(): void {
		$abilities = array(
			self::WRITE       => array( 'readonly' => false, 'destructive' => false ),
			self::DESTRUCTIVE => array( 'readonly' => false, 'destructive' => true ),
			self::UNMARKED    => null,
			self::READ        => array( 'readonly' => true ),
		);
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'bridge-test' ) ) {
				wp_register_ability_category( 'bridge-test', array( 'label' => 'Bridge tests', 'description' => 'Test' ) );
			}
			foreach ( $abilities as $name => $annotations ) {
				$meta = array( 'mcp' => array( 'public' => true, 'type' => 'tool' ) );
				if ( null !== $annotations ) {
					$meta['annotations'] = $annotations;
				}
				wp_register_ability(
					$name,
					array(
						'label'               => 'Bridge ' . $name,
						'description'         => 'Bridge test ability',
						'category'            => 'bridge-test',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array( 'item' => array( 'type' => 'string' ) ),
						),
						'execute_callback'    => function ( $input = null ) use ( $name ) {
							$this->ran[] = $name;
							return array(
								'done' => $name,
								'item' => is_array( $input ) ? ( $input['item'] ?? '' ) : '',
							);
						},
						'permission_callback' => '__return_true',
						'meta'                => $meta,
					)
				);
			}
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	private function register_failing(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		try {
			$behaviour = array(
				self::FAILS      => array( false, 'fails' ),
				self::THROWS     => array( false, 'throws' ),
				self::READ_FAILS => array( true, 'fails' ),
			);
			foreach ( $behaviour as $name => list( $readonly, $how ) ) {
				wp_register_ability(
					$name,
					array(
						'label'               => 'Bridge ' . $name,
						'description'         => 'Bridge test ability',
						'category'            => 'bridge-test',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array( 'item' => array( 'type' => 'string' ) ),
						),
						'execute_callback'    => function () use ( $how ) {
							if ( 'throws' === $how ) {
								throw new \RuntimeException( 'Upstream refused sk_live_' . str_repeat( 'Q', 24 ) );
							}
							return new \WP_Error( 'bridge_failed', 'Could not tag the item.' );
						},
						'permission_callback' => '__return_true',
						'meta'                => array(
							'annotations' => array( 'readonly' => $readonly, 'destructive' => false ),
							'mcp'         => array( 'public' => true, 'type' => 'tool' ),
						),
					)
				);
			}
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	public function test_a_bridged_write_that_returns_an_error_is_journaled_as_failed(): void {
		$this->register_failing();
		$this->serve_bridged();
		$result = wp_get_ability( self::FAILS )->execute( array( 'item' => 'card sk_live_' . str_repeat( 'Z', 24 ) ) );
		$this->assertWPError( $result );

		$rows = $this->changes( Journal::BRIDGED );
		$this->assertCount( 1, $rows );
		$this->assertSame( self::FAILS, $rows[0]['ability'] );
		$this->assertSame( 'test-session', $rows[0]['session_id'] );
		$after = json_decode( $rows[0]['after'], true );
		$this->assertTrue( $after['failed'] );
		$this->assertSame( 'bridge_failed', $after['error']['code'] );
		$this->assertSame( 'Could not tag the item.', $after['error']['message'] );
		$this->assertSame( 'card [redacted]', $after['input']['item'] );
		$this->assertNull( $after['result'] );
		$this->assertStringNotContainsString( 'sk_live_', $rows[0]['after'] );
	}

	public function test_a_bridged_write_that_throws_is_journaled_as_failed(): void {
		$this->register_failing();
		$this->serve_bridged();
		try {
			$result = wp_get_ability( self::THROWS )->execute( array( 'item' => 'a' ) );
			$this->assertWPError( $result, 'WordPress 7.1 turns the exception into an error' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'Upstream refused', $e->getMessage() );
		}

		$rows = $this->changes( Journal::BRIDGED );
		$this->assertCount( 1, $rows );
		$after = json_decode( $rows[0]['after'], true );
		$this->assertTrue( $after['failed'] );
		$this->assertStringContainsString( 'Upstream refused', $after['error']['message'] );
		$this->assertStringNotContainsString( 'sk_live_', $rows[0]['after'] );
	}

	public function test_failed_reads_and_failures_outside_mcp_are_not_journaled(): void {
		$this->register_failing();
		$this->serve_bridged();
		$this->assertWPError( wp_get_ability( self::READ_FAILS )->execute( array( 'item' => 'a' ) ) );
		Context::set( null );
		$this->assertWPError( wp_get_ability( self::FAILS )->execute( array( 'item' => 'b' ) ) );
		$this->assertCount( 0, $this->changes( Journal::BRIDGED ) );
	}

	public function test_a_successful_bridged_write_is_still_journaled_once(): void {
		$this->serve_bridged();
		wp_get_ability( self::WRITE )->execute( array( 'item' => 'shoes' ) );
		$rows = $this->changes( Journal::BRIDGED );
		$this->assertCount( 1, $rows );
		$this->assertArrayNotHasKey( 'failed', json_decode( $rows[0]['after'], true ) );
	}

	public function test_the_activity_screen_marks_a_failed_bridged_call(): void {
		Context::set( new Context( 'failed-only', 'app-password', $this->admin_id ) );
		Journal::record_bridged( self::WRITE, array( 'item' => 'socks' ), new \WP_Error( 'bridge_failed', 'Out of stock.' ) );
		wp_set_current_user( $this->admin_id );
		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Failed', $html );
		$this->assertStringContainsString( 'Out of stock.', $html );
	}

	private function serve_bridged(): void {
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->trust_third_party_abilities();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function use_mode( string $mode ): array {
		$profile = Repository::get(
			Repository::create(
				array(
					'name'          => 'Bridge ' . $mode,
					'preset'        => Presets::FULL,
					'approval_mode' => $mode,
					'user_id'       => $this->admin_id,
				)
			)
		);
		Profiles::activate( $profile );
		return $profile;
	}

	private function guard_code( string $ability ): string {
		Guard::end_call();
		$error = CallGuard::guard_ability( $ability, array( 'item' => 'x' . wp_rand() ) );
		return null === $error ? '' : $error->get_error_code();
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function changes( string $object_type ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s ORDER BY id ASC', Schema::table( 'changes' ), $object_type ), ARRAY_A );
	}

	public function test_bridging_is_off_by_default(): void {
		$this->assertFalse( Settings::defaults()['bridge_public_abilities'] );
		$this->assertFalse( Settings::get( 'bridge_public_abilities' ) );
		$this->assertNotContains( self::WRITE, Server::candidate_tools() );
		$this->assertNotContains( self::READ, Server::candidate_tools() );

		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->assertContains( self::READ, Server::candidate_tools() );
	}

	public function test_an_upgrade_with_connections_keeps_bridging_on_when_it_was_never_saved(): void {
		update_option( Settings::OPTION, array( 'calls_per_minute' => 30 ) );
		update_option( Gate::CONNECTIONS_OPTION, array( 's1' => array( 'fingerprint' => 'abc', 'at' => time(), 'client_id' => 'c', 'user_id' => $this->admin_id ) ) );
		update_option( Schema::VERSION_OPTION, 5 );

		Schema::maybe_upgrade();

		$this->assertTrue( Settings::get( 'bridge_public_abilities' ) );
		$this->assertSame( 30, Settings::get( 'calls_per_minute' ) );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::VERSION_OPTION ) );
	}

	public function test_an_upgrade_with_an_application_password_connection_keeps_bridging_on(): void {
		if ( is_multisite() ) {
			// Site-activated, the upgrade sweep revokes every plugin password first, so there is no connection to keep.
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( SITE_SWITCHBOARD_FILE ) => time() ) );
		}
		delete_option( Settings::OPTION );
		update_user_meta( $this->admin_id, AppPasswordAuth::META, array( 'uuid-1' ) );
		update_option( Schema::VERSION_OPTION, 5 );

		Schema::maybe_upgrade();
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', array() );
		}

		$this->assertTrue( Settings::get( 'bridge_public_abilities' ) );
	}

	public function test_an_upgrade_keeps_a_saved_choice_and_ignores_sites_without_connections(): void {
		update_option( Settings::OPTION, array( 'bridge_public_abilities' => false ) );
		update_option( Gate::CONNECTIONS_OPTION, array( 's1' => array( 'fingerprint' => 'abc', 'at' => time(), 'client_id' => 'c', 'user_id' => $this->admin_id ) ) );
		update_option( Schema::VERSION_OPTION, 5 );
		Schema::maybe_upgrade();
		$this->assertFalse( Settings::get( 'bridge_public_abilities' ), 'a saved choice stands' );

		delete_option( Settings::OPTION );
		delete_option( Gate::CONNECTIONS_OPTION );
		update_option( Schema::VERSION_OPTION, 5 );
		Schema::maybe_upgrade();
		$this->assertFalse( Settings::get( 'bridge_public_abilities' ), 'no agent was connected, so nothing is lost' );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_a_fresh_install_starts_with_bridging_off_even_with_leftover_connections(): void {
		delete_option( Settings::OPTION );
		update_option( Gate::CONNECTIONS_OPTION, array( 's1' => array( 'fingerprint' => 'abc', 'at' => time(), 'client_id' => 'c', 'user_id' => $this->admin_id ) ) );
		delete_option( Schema::VERSION_OPTION );

		Schema::install();

		$this->assertFalse( Settings::get( 'bridge_public_abilities' ) );
	}

	public function test_default_mode_asks_for_destructive_and_unannotated_bridged_writes_only(): void {
		$this->assertSame( '', $this->guard_code( self::READ ) );
		$this->assertSame( '', $this->guard_code( self::WRITE ) );
		$this->assertSame( 'site_switchboard_approval_required', $this->guard_code( self::DESTRUCTIVE ) );
		$this->assertSame( 'site_switchboard_approval_required', $this->guard_code( self::UNMARKED ), 'no annotation counts as a destructive write' );
	}

	public function test_ask_all_writes_asks_for_every_bridged_write(): void {
		$this->use_mode( 'ask-all-writes' );
		$this->assertSame( 'site_switchboard_approval_required', $this->guard_code( self::WRITE ) );
		$this->assertSame( 'site_switchboard_approval_required', $this->guard_code( self::DESTRUCTIVE ) );
		$this->assertSame( '', $this->guard_code( self::READ ) );
		$this->assertSame( 1, $this->count_rows( 'approvals', "ability = '" . self::WRITE . "' AND mode = 'ask-all-writes'" ) );
	}

	public function test_a_trusted_run_does_not_cover_a_destructive_bridged_write(): void {
		$this->trust_all();
		$this->assertSame( '', $this->guard_code( self::WRITE ) );
		$this->assertSame( 'site_switchboard_approval_required', $this->guard_code( self::DESTRUCTIVE ) );
		$this->assertSame( 'site_switchboard_approval_required', $this->guard_code( self::UNMARKED ) );
		$this->assertSame( 1, $this->count_rows( 'approvals', "ability = '" . self::DESTRUCTIVE . "' AND forced = 1" ) );
	}

	public function test_an_approved_destructive_bridged_write_runs_once(): void {
		$input = array( 'item' => 'all' );
		$error = CallGuard::guard_ability( self::DESTRUCTIVE, $input );
		$this->assertSame( 'site_switchboard_approval_required', $error->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $error->get_error_data()['approval_id'], Guard::STATUS_APPROVED, $this->admin_id ) );

		Guard::end_call();
		$this->assertNull( CallGuard::guard_ability( self::DESTRUCTIVE, $input ) );
		Guard::end_call();
		$this->assertSame( 'site_switchboard_approval_required', CallGuard::guard_ability( self::DESTRUCTIVE, $input )->get_error_code() );
	}

	public function test_a_bridged_write_is_journaled_with_input_and_result(): void {
		$this->serve_bridged();
		$result = wp_get_ability( self::WRITE )->execute( array( 'item' => 'shoes' ) );
		$this->assertSame( array( 'done' => self::WRITE, 'item' => 'shoes' ), $result );

		$rows = $this->changes( Journal::BRIDGED );
		$this->assertCount( 1, $rows );
		$this->assertSame( self::WRITE, $rows[0]['ability'] );
		$this->assertSame( 'bridge-test', $rows[0]['object_id'] );
		$this->assertSame( 'test-session', $rows[0]['session_id'] );
		$after = json_decode( $rows[0]['after'], true );
		$this->assertSame( array( 'item' => 'shoes' ), $after['input'] );
		$this->assertSame( $result, $after['result'] );
		$this->assertNull( json_decode( $rows[0]['before'], true ) );
	}

	public function test_reads_our_own_writes_and_calls_outside_mcp_are_not_journaled_as_bridged(): void {
		$this->serve_bridged();
		wp_get_ability( self::READ )->execute( array( 'item' => 'a' ) );
		$this->assertContains( self::READ, $this->ran );

		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertIsArray( wp_get_ability( UpdatePost::NAME )->execute( array( 'post_id' => $post_id, 'title' => 'Ours' ) ) );

		Context::set( null );
		wp_get_ability( self::WRITE )->execute( array( 'item' => 'b' ) );
		$this->assertContains( self::WRITE, $this->ran );

		$this->assertCount( 0, $this->changes( Journal::BRIDGED ) );
		$this->assertCount( 1, $this->changes( 'post' ) );
	}

	public function test_bridged_input_and_result_are_scrubbed_before_they_are_stored(): void {
		$long = str_repeat( 'lorem ipsum ', 400 );
		$id   = Journal::record_bridged(
			self::WRITE,
			array(
				'item'     => 'shoes',
				'settings' => array(
					'account' => array(
						'apiKey'        => 'abc123',
						'client_secret' => 'cs-1',
						'Password'      => 'hunter2',
						'card_number'   => '4242424242424242',
					),
					'note'    => 'charged with sk_live_' . str_repeat( 'Z', 24 ) . ' today',
				),
			),
			array(
				'ok'    => true,
				'log'   => $long,
				'count' => 3,
				'token' => array( 'value' => 'tok-1' ),
			)
		);
		$stored = Journal::get_change( $id )['after'];
		foreach ( array( 'abc123', 'cs-1', 'hunter2', '4242424242424242', 'sk_live_', 'tok-1' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $stored );
		}

		$after = json_decode( $stored, true );
		$this->assertTrue( $after['truncated'] );
		$this->assertSame( 'shoes', $after['input']['item'] );
		$this->assertSame( '[redacted]', $after['input']['settings']['account']['apiKey'] );
		$this->assertSame( '[redacted]', $after['input']['settings']['account']['Password'] );
		$this->assertSame( '[redacted]', $after['result']['token'] );
		$this->assertSame( 'charged with [redacted] today', $after['input']['settings']['note'] );
		$this->assertSame( 2049, mb_strlen( $after['result']['log'] ) );
		$this->assertStringStartsWith( 'lorem ipsum', $after['result']['log'] );
		$this->assertTrue( $after['result']['ok'] );
		$this->assertSame( 3, $after['result']['count'] );

		$plain = json_decode( Journal::get_change( Journal::record_bridged( self::WRITE, array( 'item' => 'a' ), array( 'ok' => true ) ) )['after'], true );
		$this->assertArrayNotHasKey( 'truncated', $plain, 'a small, clean call is stored as it was' );
		$this->assertSame( array( 'item' => 'a' ), $plain['input'] );
	}

	public function test_a_large_bridged_result_is_stored_as_a_preview(): void {
		$rows  = array_fill( 0, 40, str_repeat( 'lorem ipsum ', 200 ) );
		$after = json_decode( Journal::get_change( Journal::record_bridged( self::WRITE, array( 'item' => 'x' ), $rows ) )['after'], true );
		$this->assertTrue( $after['truncated'] );
		$this->assertGreaterThan( 65536, $after['result']['bytes'] );
		$this->assertSame( 2048, mb_strlen( $after['result']['preview'] ) );
	}

	public function test_a_bridged_change_cannot_be_undone_and_a_session_undo_skips_it_saying_so(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Before', 'post_status' => 'draft' ) );
		$ours    = UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'After' ) );
		$bridged = Journal::record_bridged( self::WRITE, array( 'item' => 'x' ), array( 'ok' => true ) );

		$this->assertFalse( Journal::undo_change( $bridged ) );
		$this->assertSame( Journal::ERROR_NOT_REVERSIBLE, Journal::last_error() );

		$undone = Journal::undo_session( 'test-session' );
		$this->assertSame( array( (int) $ours['change_id'] ), $undone );
		$this->assertSame( 'Before', get_post( $post_id )->post_title );
		$skipped = Journal::last_skipped();
		$this->assertCount( 1, $skipped );
		$this->assertSame( $bridged, $skipped[0]['change_id'] );
		$this->assertSame( Journal::ERROR_NOT_REVERSIBLE, $skipped[0]['reason'] );
		$this->assertNull( Journal::get_change( $bridged )['undone_at'] );

		set_transient( ActivityScreen::REPORT_TRANSIENT . $this->admin_id, $skipped, MINUTE_IN_SECONDS );
		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Left alone by the session undo', $html );
		$this->assertStringContainsString( 'record but not reverse', $html );
	}

	public function test_activity_screen_shows_bridged_calls_without_an_undo_button(): void {
		Context::set( new Context( 'bridged-only', 'app-password', $this->admin_id ) );
		Journal::record_bridged( self::WRITE, array( 'item' => 'socks' ), array( 'tagged' => 'socks' ) );

		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( self::WRITE, $html );
		$this->assertStringContainsString( 'through bridge-test', $html );
		$this->assertStringContainsString( 'not undoable', $html );
		$this->assertStringContainsString( 'socks', $html );
		$this->assertStringNotContainsString( 'Undo this change', $html );
		$this->assertStringNotContainsString( 'Undo whole session', $html, 'nothing in the session can be undone' );
	}

	public function test_bridged_writes_count_toward_the_session_write_limit(): void {
		$this->serve_bridged();
		Settings::update( array( 'writes_per_session' => 1 ) );
		wp_get_ability( self::WRITE )->execute( array( 'item' => 'one' ) );
		$this->assertCount( 1, $this->changes( Journal::BRIDGED ) );

		$this->assertSame( 'site_switchboard_rate_limited', $this->guard_code( self::WRITE ) );
	}

	private function as_site_owner(): void {
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
		}
	}

	public function test_the_ceiling_withholds_unfiltered_html_by_default(): void {
		$this->as_site_owner();
		$this->assertTrue( user_can( $this->admin_id, 'unfiltered_html' ), 'the user has it without a ceiling' );
		$this->assertArrayHasKey( 'unfiltered_html', RoleCeiling::role_caps( 'editor' ) );

		foreach ( array( 'editor', 'administrator' ) as $role ) {
			RoleCeiling::activate( $this->admin_id, $role );
			kses_init();
			$this->assertFalse( current_user_can( 'unfiltered_html' ), $role . ' ceiling' );
			$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'kses filters content saved under the ceiling' );
			$this->assertTrue( current_user_can( 'edit_others_posts' ) );
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => 'Scripted',
				'post_content' => '<p>Hi</p><script>alert(1)</script>',
				'post_status'  => 'draft',
			)
		);
		$this->assertStringNotContainsString( '<script>', get_post( $post_id )->post_content );

		RoleCeiling::deactivate();
		wp_set_current_user( $this->admin_id );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
	}

	public function test_the_owner_can_let_the_ceiling_keep_unfiltered_html(): void {
		$this->as_site_owner();
		Settings::update( array( 'ceiling_unfiltered_html' => true ) );
		RoleCeiling::activate( $this->admin_id, 'editor' );
		wp_set_current_user( $this->admin_id );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );

		RoleCeiling::activate( $this->admin_id, 'author' );
		wp_set_current_user( $this->admin_id );
		$this->assertFalse( current_user_can( 'unfiltered_html' ), 'a role without it still lacks it' );
	}

	public function test_the_super_admin_map_withholds_unfiltered_html(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		grant_super_admin( $this->admin_id );
		RoleCeiling::activate( $this->admin_id, 'administrator' );
		$this->assertSame( array( 'do_not_allow' ), RoleCeiling::filter_map_meta_cap( array( 'unfiltered_html' ), 'unfiltered_html', $this->admin_id, array() ) );
		$this->assertSame( array( 'edit_posts' ), RoleCeiling::filter_map_meta_cap( array( 'edit_posts' ), 'edit_posts', $this->admin_id, array() ) );
	}

	public function test_the_super_admin_map_keeps_site_health_for_a_ceiling_that_can_install_plugins(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		grant_super_admin( $this->admin_id );
		RoleCeiling::activate( $this->admin_id, 'administrator' );
		$this->assertSame( array( 'view_site_health_checks' ), RoleCeiling::filter_map_meta_cap( array( 'view_site_health_checks' ), 'view_site_health_checks', $this->admin_id, array() ) );
		RoleCeiling::activate( $this->admin_id, 'editor' );
		$this->assertSame( array( 'do_not_allow' ), RoleCeiling::filter_map_meta_cap( array( 'view_site_health_checks' ), 'view_site_health_checks', $this->admin_id, array() ) );
	}
}
