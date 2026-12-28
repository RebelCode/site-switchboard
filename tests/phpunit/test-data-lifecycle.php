<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Lifecycle;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Privacy;
use RebelCode\SiteSwitchboard\Safety\Retention;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Data_Lifecycle extends TestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'oauth_clients', 'oauth_codes', 'oauth_grants', 'oauth_tokens' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
	}

	private function age( string $table, int $id, int $days ): void {
		global $wpdb;
		$wpdb->update( Schema::table( $table ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ), array( 'id' => $id ) );
	}

	/**
	 * @return array<int,string>
	 */
	private function uuids( int $user_id ): array {
		return array_column( \WP_Application_Passwords::get_user_application_passwords( $user_id ), 'uuid' );
	}

	private function issue_for( int $user_id ): string {
		$created = AppPassword::issue( get_userdata( $user_id ), 0 );
		$this->assertIsArray( $created );
		$recorded = AppPasswordAuth::recorded( $user_id );
		return (string) end( $recorded );
	}

	public function test_deactivation_hook_is_registered(): void {
		$this->assertNotFalse( has_action( 'deactivate_' . plugin_basename( SITE_SWITCHBOARD_FILE ), array( Lifecycle::class, 'deactivate' ) ) );
	}

	public function test_deactivation_deletes_every_password_the_plugin_issued_and_keeps_the_rest(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$ours   = array( $this->issue_for( $this->admin_id ), $this->issue_for( $this->admin_id ), $this->issue_for( $editor ) );
		AppPasswordAuth::assign_profile( $this->admin_id, $ours[0], 7 );
		list( , $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'Made by the user' ) );

		$this->assertCount( 3, $this->uuids( $this->admin_id ) );
		$this->assertCount( 1, $this->uuids( $editor ) );

		Lifecycle::deactivate( false );

		$this->assertSame( array( $own['uuid'] ), $this->uuids( $this->admin_id ) );
		$this->assertSame( array(), $this->uuids( $editor ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, AppPasswordAuth::META, true ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, AppPasswordAuth::META_PROFILES, true ) );
		$this->assertSame( array(), AppPasswordAuth::recorded( $editor ) );
	}

	public function test_a_password_known_only_from_the_profile_map_is_revoked_too(): void {
		list( , $item ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'Site Switchboard' ) );
		AppPasswordAuth::assign_profile( $this->admin_id, $item['uuid'], 3 );

		$this->assertSame( 1, Lifecycle::revoke_app_passwords() );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );
	}

	public function test_deactivation_revokes_every_oauth_grant_and_token(): void {
		$client  = Store::create_client( 'Agent', array( 'http://127.0.0.1/cb' ), array() );
		$family  = Store::create_grant(
			array(
				'client_id'    => $client,
				'user_id'      => $this->admin_id,
				'ceiling_role' => 'editor',
				'resource'     => 'https://example.com',
				'scope'        => 'mcp',
			)
		);
		$access  = Store::create_token( Store::TYPE_ACCESS, $family, HOUR_IN_SECONDS );
		$refresh = Store::create_token( Store::TYPE_REFRESH, $family, 30 * DAY_IN_SECONDS );
		Store::create_code(
			array(
				'client_id'      => $client,
				'user_id'        => $this->admin_id,
				'redirect_uri'   => 'http://127.0.0.1/cb',
				'code_challenge' => 'x',
				'resource'       => 'https://example.com',
				'scope'          => 'mcp',
				'ceiling_role'   => 'editor',
				'ttl'            => 600,
			)
		);
		$this->assertCount( 1, Store::list_grants() );

		Lifecycle::deactivate( false );

		$this->assertSame( array(), Store::list_grants() );
		$this->assertNotNull( Store::find_token( $access, Store::TYPE_ACCESS )['revoked_at'] );
		$this->assertNotNull( Store::find_token( $refresh, Store::TYPE_REFRESH )['grant_revoked_at'] );
		$this->assertSame( 'plugin_deactivated', Store::get_grant( $family )['revoked_reason'] );
		$this->assertSame( 0, $this->count_rows( 'oauth_codes' ) );
	}

	public function test_network_deactivation_covers_every_site_and_its_users(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_MULTISITE=1).' );
		}
		$site  = self::factory()->blog->create();
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_user_to_blog( $site, $other, 'editor' );

		switch_to_blog( $site );
		Schema::install();
		Store::install_tables();
		$family = Store::create_grant(
			array(
				'client_id'    => Store::create_client( 'Agent', array( 'http://127.0.0.1/cb' ), array() ),
				'user_id'      => $other,
				'ceiling_role' => 'editor',
				'resource'     => 'https://example.com',
				'scope'        => 'mcp',
			)
		);
		restore_current_blog();
		$this->issue_for( $other );

		Lifecycle::deactivate( true );

		$this->assertSame( array(), $this->uuids( $other ) );
		switch_to_blog( $site );
		$this->assertSame( 'plugin_deactivated', Store::get_grant( $family )['revoked_reason'] );
		restore_current_blog();
	}

	public function test_site_deactivation_revokes_this_sites_passwords_even_while_another_site_runs_the_plugin(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_MULTISITE=1).' );
		}
		$site = self::factory()->blog->create();
		update_blog_option( $site, 'active_plugins', array( plugin_basename( SITE_SWITCHBOARD_FILE ) ) );
		$here    = $this->issue_for( $this->admin_id );
		$unknown = $this->issue_for( $this->admin_id );
		$there   = $this->issue_for( $this->admin_id );
		AppPasswordAuth::assign_profile( $this->admin_id, $here, 3 );
		AppPasswordAuth::assign_profile( $this->admin_id, $there, 4, $site );
		list( , $own ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'Made by the user' ) );

		Lifecycle::deactivate( false );
		$left = $this->uuids( $this->admin_id );
		$this->assertNotContains( $here, $left, 'made on this site' );
		$this->assertNotContains( $unknown, $left, 'site unknown' );
		$this->assertContains( $there, $left, 'made on the other site, which still runs the plugin' );
		$this->assertContains( $own['uuid'], $left );
		$this->assertSame( array( $there ), array_keys( AppPasswordAuth::entries( $this->admin_id ) ) );

		update_blog_option( $site, 'active_plugins', array() );
		Lifecycle::deactivate( false );
		$this->assertSame( array( $own['uuid'] ), $this->uuids( $this->admin_id ), 'with no other site running it, all go' );
	}

	public function test_uninstall_revokes_passwords_before_the_records_are_deleted(): void {
		global $wpdb;
		$uuid = $this->issue_for( $this->admin_id );
		$this->assertContains( $uuid, $this->uuids( $this->admin_id ) );

		$seen = array();
		// Keep the tables and the test's own options; record what remained when the usermeta delete ran.
		$guard = function ( $query ) use ( &$seen, $wpdb ) {
			if ( 0 === stripos( $query, 'DROP TABLE' ) || false !== strpos( $query, "DELETE FROM {$wpdb->options} WHERE option_name LIKE" ) ) {
				return 'SELECT 1';
			}
			if ( false !== strpos( $query, "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE" ) ) {
				$seen[] = $this->uuids( $this->admin_id );
				return 'SELECT 1';
			}
			return $query;
		};
		add_filter( 'query', $guard );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SITE_SWITCHBOARD_FILE ) );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		remove_filter( 'query', $guard );

		$this->assertCount( 1, $seen, 'The usermeta delete ran once' );
		$this->assertNotContains( $uuid, $seen[0], 'Revoked before the records went' );
		$this->assertSame( array(), $this->uuids( $this->admin_id ) );
	}

	public function test_uninstall_clears_only_its_own_cache_entries_and_the_doctor_htaccess(): void {
		$htaccess = wp_tempnam( 'htaccess' );
		file_put_contents( $htaccess, "# BEGIN Site Switchboard\nRewriteEngine On\n# END Site Switchboard\n# BEGIN WordPress\nRewriteBase /\n# END WordPress\n" );
		$path = static function () use ( $htaccess ) {
			return $htaccess;
		};
		add_filter( 'site_switchboard_htaccess_path', $path );

		update_option( 'site_switchboard_cache_probe', 'autoloaded' );
		update_option( 'site_switchboard_cache_probe_lazy', 'lazy', false );
		\RebelCode\SiteSwitchboard\Abilities\SiteGuide::save( array( 'guide' => 'Built on blocks' ) );
		update_user_meta( $this->admin_id, 'site_switchboard_cache_probe', 'meta' );
		$menu = wp_create_nav_menu( 'Made by an agent' );
		add_term_meta( $menu, '_site_switchboard_created', time(), true );
		$this->assertSame( 'lazy', get_option( 'site_switchboard_cache_probe_lazy' ) );
		$this->assertSame( 'meta', get_user_meta( $this->admin_id, 'site_switchboard_cache_probe', true ) );
		wp_cache_set( 'keep', 'kept', 'site_switchboard_test_other' );

		// Tables stay for the rest of the suite; everything else is rolled back with the test.
		$guard = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'DROP TABLE' ) ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $guard );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SITE_SWITCHBOARD_FILE ) );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		remove_filter( 'query', $guard );
		remove_filter( 'site_switchboard_htaccess_path', $path );

		$ours  = array_filter( extract_from_markers( $htaccess, 'Site Switchboard' ) );
		$theirs = extract_from_markers( $htaccess, 'WordPress' );
		unlink( $htaccess );

		$this->assertFalse( get_option( 'site_switchboard_cache_probe' ) );
		$this->assertFalse( get_option( 'site_switchboard_cache_probe_lazy' ) );
		$this->assertFalse( get_option( \RebelCode\SiteSwitchboard\Abilities\SiteGuide::OPTION ), 'the site guide is gone' );
		$this->assertSame( '', get_user_meta( $this->admin_id, 'site_switchboard_cache_probe', true ) );
		$this->assertSame( '', get_term_meta( $menu, '_site_switchboard_created', true ) );
		$this->assertSame( 'kept', wp_cache_get( 'keep', 'site_switchboard_test_other' ), 'other cache entries survive' );
		$this->assertSame( array(), $ours, 'our block is gone from the file the doctor writes' );
		$this->assertSame( array( 'RewriteBase /' ), $theirs );
	}

	public function test_uninstall_cleans_every_site_of_a_network(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_MULTISITE=1).' );
		}
		global $wpdb;
		$site = (int) self::factory()->blog->create();
		$main = get_current_blog_id();

		switch_to_blog( $site );
		Schema::install();
		Store::install_tables();
		$family = Store::create_grant(
			array(
				'client_id'    => Store::create_client( 'Agent', array( 'http://127.0.0.1/cb' ), array() ),
				'user_id'      => $this->admin_id,
				'ceiling_role' => 'editor',
				'resource'     => 'https://example.com',
				'scope'        => 'mcp',
			)
		);
		update_option( 'site_switchboard_uninstall_marker', 'site b' );
		\RebelCode\SiteSwitchboard\Abilities\SiteGuide::save( array( 'guide' => 'Site B notes' ) );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'site_switchboard_prune_audit' );
		$site_prefix = $wpdb->prefix;
		restore_current_blog();
		update_option( 'site_switchboard_uninstall_marker', 'site a' );
		$main_prefix = $wpdb->prefix;
		$this->assertNotSame( $main_prefix, $site_prefix );

		$log   = array();
		$guard = static function ( $query ) use ( &$log, $main_prefix ) {
			if ( false !== stripos( $query, 'switchboard' ) && 1 === preg_match( '/^\s*(DROP|DELETE|UPDATE)\b/i', $query ) ) {
				$log[] = $query;
			}
			// The main site's tables and options stay for the rest of the suite; the other site's go for real.
			if ( 1 === preg_match( '/^\s*DROP\b/i', $query ) && false !== strpos( $query, '`' . $main_prefix . 'site_switchboard_' ) ) {
				return 'SELECT 1';
			}
			if ( false !== strpos( $query, "DELETE FROM {$main_prefix}options WHERE option_name LIKE" ) ) {
				return 'SELECT 1';
			}
			return $query;
		};
		add_filter( 'query', $guard );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SITE_SWITCHBOARD_FILE ) );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		remove_filter( 'query', $guard );

		$this->assertSame( $main, get_current_blog_id(), 'back on the site it started on' );
		$joined = implode( "\n", $log );
		foreach ( array( $main_prefix, $site_prefix ) as $prefix ) {
			$this->assertStringContainsString( '`' . $prefix . 'site_switchboard_changes`', $joined, 'tables dropped for ' . $prefix );
			$this->assertStringContainsString( "DELETE FROM {$prefix}options WHERE option_name LIKE", $joined, 'options deleted for ' . $prefix );
		}

		$revoked = null;
		$dropped = null;
		foreach ( $log as $index => $query ) {
			if ( null === $revoked && 0 === stripos( ltrim( $query ), 'UPDATE `' . $site_prefix . 'site_switchboard_oauth_grants`' ) && false !== strpos( $query, 'revoked_at' ) ) {
				$revoked = $index;
			}
			if ( null === $dropped && 1 === preg_match( '/^\s*DROP\b/i', $query ) && false !== strpos( $query, '`' . $site_prefix . 'site_switchboard_oauth_grants`' ) ) {
				$dropped = $index;
			}
		}
		$this->assertNotNull( $revoked, 'OAuth grants were revoked on the other site' );
		$this->assertNotNull( $dropped );
		$this->assertLessThan( $dropped, $revoked, 'revoked before the table went' );
		$this->assertGreaterThan( 0, $family );

		switch_to_blog( $site );
		wp_cache_flush();
		$left   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $site_prefix . 'site_switchboard_' ) . '%' ) );
		$marker = get_option( 'site_switchboard_uninstall_marker' );
		$cron   = wp_next_scheduled( 'site_switchboard_prune_audit' );
		$guide  = get_option( \RebelCode\SiteSwitchboard\Abilities\SiteGuide::OPTION );
		restore_current_blog();
		$this->assertFalse( $guide, 'the other site\'s guide is gone' );
		$this->assertSame( array(), $left, 'no table left on the other site' );
		$this->assertFalse( $marker, 'the other site\'s options are gone' );
		$this->assertFalse( $cron, 'the other site\'s events are gone' );
		$this->assertSame( 'site a', get_option( 'site_switchboard_uninstall_marker' ), 'the guard kept the main site for the suite' );
	}

	public function test_privacy_exporter_and_eraser_are_registered(): void {
		$this->assertArrayHasKey( Privacy::ID, apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( Privacy::ID, apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	/**
	 * @return array{0:int,1:string}
	 */
	private function subject(): array {
		$email = 'subject+mcp@example.com';
		$id    = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => $email,
			)
		);
		return array( $id, $email );
	}

	private function approval( int $user_id, string $input, string $status = Guard::STATUS_REJECTED, int $decided_by = 0 ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'approvals' ),
			array(
				'user_id'    => $user_id,
				'ability'    => 'site-switchboard/update-user',
				'input'      => $input,
				'status'     => $status,
				'decided_by' => $decided_by,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_export_finds_rows_by_user_and_by_email_in_payloads(): void {
		list( $subject, $email ) = $this->subject();

		Journal::record( 'site-switchboard/update-user', 'user', '5', array( 'user_email' => 'old@example.com' ), array( 'user_email' => $email ) );
		Journal::record( 'site-switchboard/update-post', 'post', '9', array( 'title' => 'a' ), array( 'title' => 'b' ) );
		$this->approval( $subject, wp_json_encode( array( 'note' => 'hello' ) ) );
		$this->approval( $this->admin_id, wp_json_encode( array( 'other' => 'unrelated' ) ), Guard::STATUS_REJECTED, $subject );
		$this->approval( $this->admin_id, wp_json_encode( array( 'other' => 'nobody' ) ) );
		Audit::log( 'note', array( 'to' => $email ) );

		$export = Privacy::export( $email, 1 );
		$this->assertTrue( $export['done'] );
		$ids = wp_list_pluck( $export['data'], 'item_id' );

		$this->assertCount( 1, preg_grep( '/^site-switchboard-changes-/', $ids ), 'Only the change holding the address' );
		$this->assertCount( 2, preg_grep( '/^site-switchboard-approvals-/', $ids ), 'Requested by and decided by the subject' );
		$this->assertCount( 1, preg_grep( '/^site-switchboard-audit-/', $ids ) );

		$change = array_values( array_filter( $export['data'], static fn( $item ) => 0 === strpos( $item['item_id'], 'site-switchboard-changes-' ) ) )[0];
		$this->assertStringContainsString( $email, wp_json_encode( wp_list_pluck( $change['data'], 'value' ) ) );

		$decided = array_values( array_filter( $export['data'], static fn( $item ) => false !== strpos( wp_json_encode( $item ), 'unrelated' ) ) );
		$this->assertSame( array(), $decided, 'Payloads without the address stay out of the export' );

		$this->assertSame( array(), Privacy::export( 'nobody@example.com', 1 )['data'] );
	}

	public function test_an_export_masks_other_people_in_previews_and_snapshots(): void {
		global $wpdb;
		list( $subject, $email ) = $this->subject();
		Settings::update( array( 'share_customer_contact' => true ) );

		$approval = $this->approval( $subject, wp_json_encode( array( 'note' => 'hello' ) ) );
		$wpdb->update(
			Schema::table( 'approvals' ),
			array(
				'preview' => wp_json_encode(
					array(
						'title'  => 'Card',
						'facts'  => array( array( 'label' => 'Emailed to', 'value' => 'buyer@example.org' ) ),
						'code'   => "mail {$email} and buyer@example.org",
						'masked' => array( 'title' => 'Card', 'facts' => array( array( 'label' => 'Emailed to', 'value' => 'b***@e***.org' ) ), 'code' => '' ),
					)
				),
			),
			array( 'id' => $approval )
		);
		Journal::record( 'site-switchboard/update-user', 'user', '5', array( 'user_email' => 'buyer@example.org' ), array( 'user_email' => $email ) );

		$values = wp_json_encode( Privacy::export( $email, 1 )['data'] );
		$this->assertStringNotContainsString( 'buyer@example.org', $values );
		$this->assertStringContainsString( $email, $values );
		$this->assertStringContainsString( 'b***@e***', $values );
	}

	public function test_an_export_masks_other_people_in_every_payload_column(): void {
		global $wpdb;
		list( $subject, $email ) = $this->subject();
		Settings::update( array( 'share_customer_contact' => true ) );
		$prefixed = 'joint.' . $email;
		$longer   = $email . '.au';

		$id = $this->approval( $subject, wp_json_encode( array( 'own' => $email, 'cc' => 'carol@example.org', 'a' => $prefixed, 'b' => $longer ) ) );
		$wpdb->update(
			Schema::table( 'approvals' ),
			array( 'preview' => wp_json_encode( array( 'title' => 'Card', 'facts' => array(), 'code' => 'Ring Dan Vella on +356 2123 4567' ) ) ),
			array( 'id' => $id )
		);
		Audit::log(
			'note',
			array(
				'to'     => $email,
				'also'   => 'erin@example.org',
				'before' => $prefixed,
				'after'  => $longer,
			)
		);
		$this->approval( $subject, 'not JSON: ' . $email . ' and frank@example.org' );
		$this->approval( $subject, 'plain words for ' . $email );

		$items  = Privacy::export( $email, 1 )['data'];
		$values = array();
		foreach ( $items as $item ) {
			foreach ( $item['data'] as $pair ) {
				$values[] = (string) $pair['value'];
			}
		}
		$all = implode( "\n", $values );
		foreach ( array( $prefixed, $longer, 'carol@example.org', 'erin@example.org', 'frank@example.org', 'Dan Vella', '2123 4567' ) as $other ) {
			$this->assertStringNotContainsString( $other, $all );
		}
		$this->assertStringContainsString( '"own":"' . $email . '"', $all );
		$this->assertStringContainsString( '"to":"' . $email . '"', $all );
		$this->assertContains( 'plain words for ' . $email, $values );
		$this->assertStringContainsString( 'not JSON: ', $all );
	}

	public function test_lookalike_addresses_are_neither_exported_nor_erased(): void {
		list( , $email ) = $this->subject();

		$prefixed = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => 'x' . $email ) ) );
		$longer   = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email . '.au' ) ) );
		$exact    = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email ) ) );
		$quoted   = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => 'mail ' . $email . '. thanks' ) ) );
		$irish    = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => "o'" . $email ) ) );
		$marked   = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => "mail '" . $email . "' today" ) ) );

		$ids = wp_list_pluck( Privacy::export( $email, 1 )['data'], 'item_id' );
		$this->assertContains( 'site-switchboard-approvals-' . $exact, $ids );
		$this->assertContains( 'site-switchboard-approvals-' . $quoted, $ids );
		$this->assertNotContains( 'site-switchboard-approvals-' . $prefixed, $ids );
		$this->assertNotContains( 'site-switchboard-approvals-' . $longer, $ids );
		$this->assertNotContains( 'site-switchboard-approvals-' . $irish, $ids );
		$this->assertContains( 'site-switchboard-approvals-' . $marked, $ids );

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['done'] );
		$this->assertNull( Guard::get_approval( $exact ) );
		$this->assertNull( Guard::get_approval( $quoted ) );
		$this->assertNotNull( Guard::get_approval( $prefixed ) );
		$this->assertNotNull( Guard::get_approval( $longer ) );
		$this->assertNotNull( Guard::get_approval( $irish ) );
		$this->assertNull( Guard::get_approval( $marked ) );
	}

	public function test_a_full_page_of_lookalikes_does_not_keep_the_eraser_looping(): void {
		list( , $email ) = $this->subject();
		for ( $i = 0; $i < 100; $i++ ) {
			$this->approval( $this->admin_id, wp_json_encode( array( 'email' => 'x' . $email ) ) );
		}
		$this->assertTrue( Privacy::erase( $email )['done'] );
	}

	public function test_real_matches_behind_a_full_page_of_lookalikes_are_still_erased(): void {
		list( , $email ) = $this->subject();
		for ( $i = 0; $i < 150; $i++ ) {
			$this->approval( $this->admin_id, wp_json_encode( array( 'email' => 'x' . $email ) ) );
		}
		$real = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email ) ) );

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['done'] );
		$this->assertTrue( $result['items_removed'] );
		$this->assertNull( Guard::get_approval( $real ) );
	}

	public function test_an_address_after_a_json_escape_is_found(): void {
		list( , $email ) = $this->subject();
		$escaped = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => "line one\n" . $email . "\tdone" ) ) );
		$unicode = $this->approval( $this->admin_id, wp_json_encode( array( 'note' => 'é' . $email ) ) );

		$ids = wp_list_pluck( Privacy::export( $email, 1 )['data'], 'item_id' );
		$this->assertContains( 'site-switchboard-approvals-' . $escaped, $ids );
		$this->assertContains( 'site-switchboard-approvals-' . $unicode, $ids );

		Privacy::erase( $email );
		$this->assertNull( Guard::get_approval( $escaped ) );
		$this->assertNull( Guard::get_approval( $unicode ) );
	}

	public function test_export_pages_through_large_result_sets(): void {
		list( $subject, $email ) = $this->subject();
		for ( $i = 0; $i < 101; $i++ ) {
			$this->approval( $subject, '{}' );
		}
		$first = Privacy::export( $email, 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 100, $first['data'] );
		$second = Privacy::export( $email, 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, $second['data'] );
	}

	public function test_erase_deletes_rows_holding_the_address_and_anonymises_the_rest(): void {
		global $wpdb;
		list( $subject, $email ) = $this->subject();

		$with_email = Journal::record( 'site-switchboard/update-user', 'user', '5', array( 'user_email' => 'old@example.com' ), array( 'user_email' => strtoupper( $email ) ) );
		$unrelated  = Journal::record( 'site-switchboard/update-post', 'post', '9', array( 'title' => 'a' ), array( 'title' => 'b' ) );
		$by_subject = $this->approval( $subject, wp_json_encode( array( 'note' => 'hello' ) ) );
		$decided    = $this->approval( $this->admin_id, '{}', Guard::STATUS_REJECTED, $subject );
		$mentions   = $this->approval( $this->admin_id, wp_json_encode( array( 'email' => $email ) ) );
		Audit::log( 'note', array( 'to' => $email ) );
		$wpdb->insert(
			Schema::table( 'audit' ),
			array(
				'event'      => 'by_subject',
				'user_id'    => $subject,
				'data'       => '{}',
				'created_at' => current_time( 'mysql', true ),
			)
		);

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );

		$this->assertNull( Journal::get_change( $with_email ) );
		$this->assertNotNull( Journal::get_change( $unrelated ) );
		$this->assertNull( Guard::get_approval( $mentions ) );
		$this->assertSame( 0, (int) Guard::get_approval( $by_subject )['user_id'] );
		$this->assertSame( 0, (int) Guard::get_approval( $decided )['decided_by'] );
		$this->assertSame( $this->admin_id, (int) Guard::get_approval( $decided )['user_id'] );
		$this->assertSame( 0, $this->count_rows( 'audit', "data LIKE '%" . esc_sql( $wpdb->esc_like( $email ) ) . "%'" ) );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'by_subject' AND user_id = 0" ) );

		$this->assertSame( array(), Privacy::export( $email, 1 )['data'] );
		$this->assertFalse( Privacy::erase( $email )['items_removed'] );
	}

	/**
	 * @return array<string,int|string>
	 */
	private function connect( int $user_id ): array {
		$family  = Store::create_grant(
			array(
				'client_id'    => 'client-' . $user_id,
				'user_id'      => $user_id,
				'ceiling_role' => 'editor',
				'resource'     => 'https://example.com/mcp',
				'scope'        => 'mcp',
			)
		);
		$access  = Store::create_token( Store::TYPE_ACCESS, $family, HOUR_IN_SECONDS );
		$refresh = Store::create_token( Store::TYPE_REFRESH, $family, DAY_IN_SECONDS );
		$code    = Store::create_code(
			array(
				'client_id'      => 'client-' . $user_id,
				'user_id'        => $user_id,
				'redirect_uri'   => 'https://example.com/cb',
				'code_challenge' => 'x',
				'resource'       => 'https://example.com/mcp',
				'scope'          => 'mcp',
				'ceiling_role'   => 'editor',
				'ttl'            => 600,
			)
		);
		return compact( 'family', 'access', 'refresh', 'code' );
	}

	private function grant_row( int $user_id, int $created_by, string $kind = Grants::SESSION ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'grants' ),
			array(
				'kind'       => $kind,
				'profile_id' => 1,
				'session_id' => 'k',
				'user_id'    => $user_id,
				'client_id'  => 'c',
				'ability'    => 'site-switchboard/update-post',
				'created_by' => $created_by,
				'created_at' => current_time( 'mysql', true ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_export_includes_grants_and_app_connections_tied_to_the_user(): void {
		list( $subject, $email ) = $this->subject();
		$other                   = $this->connect( $this->admin_id );
		$mine                    = $this->connect( $subject );
		$session                 = $this->grant_row( $subject, $this->admin_id );
		$issued                  = $this->grant_row( $this->admin_id, $subject, Grants::RUN );
		$unrelated               = $this->grant_row( $this->admin_id, $this->admin_id );

		$export = Privacy::export( $email, 1 );
		$this->assertTrue( $export['done'] );
		$ids = wp_list_pluck( $export['data'], 'item_id' );

		$this->assertContains( 'site-switchboard-grants-' . $session, $ids );
		$this->assertContains( 'site-switchboard-grants-' . $issued, $ids, 'a grant the person created' );
		$this->assertNotContains( 'site-switchboard-grants-' . $unrelated, $ids );
		$this->assertCount( 1, preg_grep( '/^site-switchboard-oauth_grants-/', $ids ) );
		$this->assertCount( 1, preg_grep( '/^site-switchboard-oauth_codes-/', $ids ) );

		$connection = array_values( array_filter( $export['data'], static fn( $item ) => 0 === strpos( $item['item_id'], 'site-switchboard-oauth_grants-' ) ) )[0];
		$this->assertStringContainsString( 'client-' . $subject, wp_json_encode( $connection ) );
		$this->assertStringNotContainsString( $mine['access'], wp_json_encode( $export ), 'no token material' );
		$this->assertStringNotContainsString( 'client-' . $this->admin_id, wp_json_encode( $export ) );
		$this->assertNotEmpty( $other['family'] );
	}

	public function test_erase_revokes_and_removes_the_users_app_connections_and_anonymises_grants(): void {
		global $wpdb;
		list( $subject, $email ) = $this->subject();
		$mine                    = $this->connect( $subject );
		$kept                    = $this->connect( $this->admin_id );
		$session                 = $this->grant_row( $subject, $this->admin_id );
		$issued                  = $this->grant_row( $this->admin_id, $subject, Grants::RUN );
		$unrelated               = $this->grant_row( $this->admin_id, $this->admin_id );

		$this->assertNotNull( Store::find_token( $mine['access'], Store::TYPE_ACCESS ) );

		$result = Privacy::erase( $email );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );

		$this->assertNull( Store::get_grant( (string) $mine['family'] ) );
		$this->assertNull( Store::find_token( $mine['access'], Store::TYPE_ACCESS ) );
		$this->assertNull( Store::find_token( $mine['refresh'], Store::TYPE_REFRESH ) );
		$this->assertNull( Store::find_code( $mine['code'] ) );
		$this->assertSame( 0, $this->count_rows( 'oauth_tokens', $wpdb->prepare( 'family_id = %s', $mine['family'] ) ) );

		$this->assertNotNull( Store::get_grant( (string) $kept['family'] ) );
		$this->assertNotNull( Store::find_token( $kept['access'], Store::TYPE_ACCESS ) );
		$this->assertNotNull( Store::find_code( $kept['code'] ) );

		$this->assertSame( 1, $this->count_rows( 'grants', 'id = ' . $session . ' AND user_id = 0 AND created_by = ' . $this->admin_id ) );
		$this->assertSame( 1, $this->count_rows( 'grants', 'id = ' . $issued . ' AND user_id = ' . $this->admin_id . ' AND created_by = 0' ) );
		$this->assertSame( 1, $this->count_rows( 'grants', 'id = ' . $unrelated . ' AND created_by = ' . $this->admin_id ) );

		$this->assertSame( array(), Privacy::export( $email, 1 )['data'] );
		$this->assertFalse( Privacy::erase( $email )['items_removed'] );
	}

	public function test_a_person_with_no_account_has_no_grant_or_connection_rows_exported_or_erased(): void {
		$this->connect( $this->admin_id );
		$this->grant_row( $this->admin_id, $this->admin_id );
		$this->assertSame( array(), Privacy::export( 'nobody@example.com', 1 )['data'] );
		$this->assertFalse( Privacy::erase( 'nobody@example.com' )['items_removed'] );
		$this->assertSame( 1, $this->count_rows( 'oauth_grants', 'user_id = ' . $this->admin_id ) );
	}

	public function test_retention_prunes_old_changes_and_settled_approvals_and_keeps_undo_inside_the_window(): void {
		Settings::update( array( 'audit_retention_days' => 30 ) );
		$post = self::factory()->post->create( array( 'post_title' => 'Before' ) );

		$old_change = Journal::record( 'site-switchboard/update-post', 'post', (string) $post, array( 'title' => 'x' ), array( 'title' => 'y' ) );
		$this->age( 'changes', $old_change, 40 );

		$before = Journal::snapshot_post( $post );
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'After',
			)
		);
		$new_change = Journal::record( 'site-switchboard/update-post', 'post', (string) $post, $before, Journal::snapshot_post( $post ) );

		$old_rejected = $this->approval( $this->admin_id, '{"a":1}' );
		$this->age( 'approvals', $old_rejected, 40 );
		$old_executed = $this->approval( $this->admin_id, '{"a":2}', Guard::STATUS_EXECUTED );
		$this->age( 'approvals', $old_executed, 40 );
		$new_rejected = $this->approval( $this->admin_id, '{"a":3}' );

		Settings::update( array( 'approval_ttl' => 0 ) );
		$old_pending = $this->approval( $this->admin_id, '{"a":4}', Guard::STATUS_PENDING );
		$this->age( 'approvals', $old_pending, 40 );

		$this->assertGreaterThanOrEqual( 3, Retention::prune() );

		$this->assertNull( Journal::get_change( $old_change ) );
		$this->assertNull( Guard::get_approval( $old_rejected ) );
		$this->assertNull( Guard::get_approval( $old_executed ) );
		$this->assertNotNull( Guard::get_approval( $new_rejected ) );
		$this->assertNotNull( Guard::get_approval( $old_pending ), 'A request that never expires is still live' );

		$this->assertTrue( Journal::undo_change( $new_change ) );
		$this->assertSame( 'Before', get_post( $post )->post_title );
	}

	public function test_retention_prunes_expired_approvals_once_they_age_out(): void {
		Settings::update(
			array(
				'audit_retention_days' => 30,
				'approval_ttl'         => DAY_IN_SECONDS,
			)
		);
		$pending = $this->approval( $this->admin_id, '{"a":5}', Guard::STATUS_PENDING );
		$this->age( 'approvals', $pending, 40 );

		Retention::prune();
		$this->assertNull( Guard::get_approval( $pending ) );
	}

	public function test_retention_zero_keeps_change_history(): void {
		Settings::update( array( 'audit_retention_days' => 0 ) );
		$change = Journal::record( 'site-switchboard/update-post', 'post', '1', array( 'title' => 'x' ), array( 'title' => 'y' ) );
		$this->age( 'changes', $change, 4000 );

		$this->assertSame( 0, Retention::prune() );
		$this->assertNotNull( Journal::get_change( $change ) );
	}

	public function test_retention_defaults_to_ninety_days(): void {
		$this->assertSame( 90, Settings::get( 'audit_retention_days' ) );
	}
}
