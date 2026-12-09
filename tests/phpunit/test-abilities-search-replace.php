<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\SearchReplace;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Abilities_Search_Replace extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->grant_network_power();
	}

	private const OLD = 'https://old.example.com';
	private const NEW = 'https://new.example.com';

	private function seed(): array {
		$post = self::factory()->post->create( array( 'post_content' => '<p>See ' . self::OLD . '/page</p>', 'post_status' => 'draft' ) );
		$data = array( 'url' => self::OLD . '/x', 'nested' => array( 'a' => self::OLD ) );
		update_option( 'site_switchboard_test_serialized', $data );
		return array( $post, $data );
	}

	private function stored(): array {
		return (array) get_option( 'site_switchboard_test_serialized' );
	}

	private function run_approved( array $input ) {
		$first = $this->run_ability( 'search-replace-run', $input );
		$this->assertWPError( $first );
		$this->assertSame( 'site_switchboard_approval_required', $first->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		return $this->run_ability( 'search-replace-run', $input );
	}

	public function test_annotations(): void {
		$this->assertTrue( wp_get_ability( 'site-switchboard/search-replace-preview' )->get_meta()['annotations']['readonly'] );
		$this->assertTrue( wp_get_ability( 'site-switchboard/search-replace-run' )->get_meta()['annotations']['destructive'] );
	}

	public function test_preview_reports_matches_and_changes_nothing(): void {
		list( $post, $data ) = $this->seed();
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'ability'    => 'x',
				'before'     => self::OLD,
				'after'      => self::OLD,
				'created_at' => current_time( 'mysql', true ),
			)
		);

		$result = $this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => self::OLD, 'replace' => self::NEW, 'samples' => 3 ) ) );
		$this->assertGreaterThanOrEqual( 1, $result['rows'] );
		$this->assertGreaterThanOrEqual( 1, $result['replacements'] );
		$this->assertTrue( isset( $result['tables']->{ $wpdb->posts } ) );
		$this->assertFalse( isset( $result['tables']->{ $wpdb->options } ), 'an unapproved preview reads content tables only' );
		foreach ( array_keys( (array) $result['tables'] ) as $table ) {
			$this->assertStringNotContainsString( 'site_switchboard_', $table, 'the plugin\'s own tables are never searched' );
		}
		$this->assertNotEmpty( $result['samples'] );
		$this->assertLessThanOrEqual( 3, count( $result['samples'] ) );
		$this->assertArrayHasKey( 'after', $result['samples'][0] );

		$with_options = array( 'search' => self::OLD, 'replace' => self::NEW, 'tables' => array( $wpdb->posts, $wpdb->options ) );
		$held         = $this->run_ability( 'search-replace-preview', $with_options );
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$approved = $this->assertOk( $this->run_ability( 'search-replace-preview', $with_options ) );
		$this->assertTrue( isset( $approved['tables']->{ $wpdb->options } ) );

		$this->assertStringContainsString( self::OLD, get_post( $post )->post_content );
		$this->assertSame( $data, $this->stored() );
		$this->assertSame( 1, $this->count_rows( 'changes' ), 'only the row seeded above' );

		$this->assertWPError( $this->run_ability( 'search-replace-preview', array( 'search' => '', 'replace' => 'x' ) ) );
		$this->assertWPError( $this->run_ability( 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b', 'tables' => array( 'not_a_table' ) ) ) );
		$this->assertDeniedFor( 'editor', 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b' ) );
	}

	public function test_preview_does_not_leak_credentials(): void {
		global $wpdb;
		$user = self::factory()->user->create();
		update_user_meta( $user, 'billing_note', 'sk_live_USERMETASECRET0123456789' );
		update_option( 'stripe_secret_key', 'sk_live_OPTIONSECRETAAAAAAAAAA' );
		update_option( 'harmless_setting', 'prefix sk_live_HARMLESSVALUEBBBBBBBBBB suffix' );
		update_option( 'site_switchboard_own_setting', 'sk_live_OWNSETTINGCCCCCCCCCCCC' );

		update_option( 'padded_setting', 'start prefix2 ' . str_repeat( 'z', 40 ) . ' sk_live_STRADDLEEEEEEEEEEEEE tail' );

		$input  = array( 'search' => 'prefix', 'replace' => 'x', 'samples' => 20, 'tables' => array( $wpdb->options, $wpdb->usermeta, $wpdb->users ) );
		$held   = $this->run_ability( 'search-replace-preview', $input );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$result = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
		$text   = wp_json_encode( $result );
		$this->assertStringNotContainsString( 'STRADDLE', $text, 'a credential cut by the sample window is still masked' );
		foreach ( array( 'USERMETASECRET', 'OPTIONSECRET', 'HARMLESSVALUE', 'OWNSETTING' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text, $secret );
		}
		$this->assertNotEmpty( $result['samples'], 'samples still show' );
		foreach ( $result['samples'] as $sample ) {
			$this->assertLessThanOrEqual( 160, mb_strlen( $sample['before'] ) );
			$this->assertStringContainsString( '[redacted]', $sample['before'] );
			$this->assertStringContainsString( 'hidden', $sample['after'] );
		}
		$this->assertNotEmpty( array_filter( $result['samples'], static function ( $sample ) {
			return false !== strpos( $sample['before'], 'prefix' );
		} ), 'harmless options are sampled, with the credential masked' );
	}

	public function test_a_session_that_keeps_previewing_needs_approval(): void {
		$input = array( 'search' => 'zzz-not-there', 'replace' => 'x' );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
		}
		$blocked = $this->run_ability( 'search-replace-preview', $input );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
	}

	public function test_a_new_session_does_not_reset_the_preview_count(): void {
		$input = array( 'search' => 'zzz-not-there', 'replace' => 'x' );
		for ( $i = 0; $i < 20; $i++ ) {
			\RebelCode\SiteSwitchboard\Safety\Context::set( new \RebelCode\SiteSwitchboard\Safety\Context( 'session-' . $i, 'client-a', get_current_user_id() ) );
			$this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
		}
		\RebelCode\SiteSwitchboard\Safety\Context::set( new \RebelCode\SiteSwitchboard\Safety\Context( 'session-fresh', 'client-a', get_current_user_id() ) );
		$blocked = $this->run_ability( 'search-replace-preview', $input );
		\RebelCode\SiteSwitchboard\Safety\Context::set( null );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
	}

	public function test_preview_with_named_tables_or_regex_needs_approval(): void {
		global $wpdb;
		update_user_meta( self::factory()->user->create(), 'note', 'sk_live_USERMETASECRET0123456789' );
		foreach ( array(
			array( 'tables' => array( $wpdb->usermeta ) ),
			array( 'regex' => true ),
		) as $extra ) {
			$input   = array_merge( array( 'search' => 'USERMETA[A-Z]+', 'replace' => 'x' ), $extra );
			Settings::update( array( 'share_customer_contact' => ! empty( $extra['regex'] ) ) );
			$blocked = $this->run_ability( 'search-replace-preview', $input );
			$this->assertWPError( $blocked );
			$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
			$this->assertTrue( Guard::decide( (int) $blocked->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
			$result = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
			$this->assertStringNotContainsString( 'USERMETASECRET', wp_json_encode( $result ) );
		}
		$this->assertDeniedFor( 'author', 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b' ) );
	}

	public function test_credential_probes_are_refused_even_with_approval(): void {
		foreach ( array( 'sk_live', 'SK_TEST_a', 'ghp_', 'xoxb', 'AKIA', 'AIzaSy', 'eyJhbGci', '-----BEGIN PRIVATE', 'sk_live_[a-z]', 'gh' . 'p_0123456789abcdef0123456789abcdef0123' ) as $search ) {
			$result = $this->run_ability( 'search-replace-preview', array( 'search' => $search, 'replace' => 'x' ) );
			$this->assertWPError( $result, $search );
			$this->assertSame( 'site_switchboard_credential_search', $result->get_error_code(), $search );
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ), 'refused before any approval is asked for' );
	}

	public function test_sensitive_table_detection_covers_every_blog_prefix(): void {
		global $wpdb;
		$method = new \ReflectionMethod( SearchReplace::class, 'sample_is_sensitive' );
		$method->setAccessible( true );
		$p = $wpdb->base_prefix;
		foreach ( array( 'options', 'postmeta', 'termmeta', 'commentmeta', 'usermeta', 'sitemeta', 'users' ) as $kind ) {
			foreach ( array( $p . $kind, $p . '7_' . $kind ) as $table ) {
				$this->assertTrue( $method->invoke( null, array( 'table' => $table, 'row' => array() ) ), $table );
			}
		}
		$this->assertFalse( $method->invoke( null, array( 'table' => $p . '7_posts', 'row' => array( 'ID' => '1' ) ) ) );

		$post = self::factory()->post->create();
		$mid  = add_post_meta( $post, '_stripe_api_secret', 'x' );
		$ok   = add_post_meta( $post, 'subtitle', 'x' );
		$this->assertTrue( $method->invoke( null, array( 'table' => $wpdb->postmeta, 'row' => array( 'meta_id' => (string) $mid ) ) ), 'secret-named post meta is not sampled' );
		$this->assertFalse( $method->invoke( null, array( 'table' => $wpdb->postmeta, 'row' => array( 'meta_id' => (string) $ok ) ) ) );
	}

	public function test_every_plugin_table_is_excluded(): void {
		global $wpdb;
		\RebelCode\SiteSwitchboard\Schema::install();
		$own = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'site_switchboard_' ) . '%' ) );
		$this->assertGreaterThanOrEqual( 7, count( $own ), 'changes, approvals, audit and the OAuth tables exist' );
		$excluded = SearchReplace::exclude_own_tables( array() );
		foreach ( $own as $table ) {
			$this->assertContains( $table, $excluded, $table );
		}
		$this->assertContains( $wpdb->prefix . 'site_switchboard_oauth_tokens', $excluded );
		$this->assertNotContains( $wpdb->posts, $excluded );
		$preview = $this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b' ) ) );
		foreach ( array_keys( (array) $preview['tables'] ) as $table ) {
			$this->assertStringNotContainsString( 'site_switchboard_', $table );
		}
	}

	public function test_run_always_needs_approval_then_backs_up_and_replaces(): void {
		list( $post ) = $this->seed();
		$this->assertTrue( (bool) Settings::get( 'destructive_requires_approval' ) );

		global $wpdb;
		$result = $this->assertOk( $this->run_approved( array( 'search' => self::OLD, 'replace' => self::NEW, 'tables' => array( $wpdb->posts, $wpdb->options ) ) ) );
		$this->assertGreaterThanOrEqual( 2, $result['rows'] );
		$this->assertStringContainsString( self::NEW . '/page', get_post( $post )->post_content );
		$changed = $this->stored();
		$this->assertSame( self::NEW . '/x', $changed['url'] );
		$this->assertSame( self::NEW, $changed['nested']['a'] );

		$row  = $this->assertJournaled( $result, 'search_replace', 'search-replace-run' );
		$name = $row['object_id'];
		$this->assertMatchesRegularExpression( '/^backup-.*\.sql\.gz$/', $name );
		$this->assertContains( $name, array_column( \Swapline\Backup\Storage::backups(), 'name' ), 'a Swapline backup was made' );
		$this->assertSame( $name, json_decode( $row['before'], true )['backup'] );

		// Restoring swaps whole tables with RENAME TABLE, which the test framework's temporary tables cannot take; the undo is exercised against a real site instead.
		$this->assertNotFalse( has_filter( 'site_switchboard_journal_restore_search_replace' ) );
		$this->assertFalse( SearchReplace::restore( false, $name, array( 'backup' => 'other.sql.gz' ) ), 'the journal entry must name this backup' );
		$this->assertFalse( SearchReplace::restore( false, 'backup-19700101-000000-aaaaaaaaaaaa.sql.gz', array( 'backup' => 'backup-19700101-000000-aaaaaaaaaaaa.sql.gz' ) ), 'a missing backup is refused' );
		$this->assertNull( Journal::get_change( $result['change_id'] )['undone_at'] );
		$this->assertSame( $changed, $this->stored() );
	}

	public function test_run_with_no_matches_makes_no_backup_or_journal_entry(): void {
		$before = count( \Swapline\Backup\Storage::backups() );
		$result = $this->assertOk( $this->run_approved( array( 'search' => 'zz-no-such-string-' . wp_generate_password( 12, false ), 'replace' => 'x' ) ) );
		$this->assertSame( 0, $result['rows'] );
		$this->assertCount( $before, \Swapline\Backup\Storage::backups() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_run_refuses_when_no_backup_can_be_made(): void {
		list( $post ) = $this->seed();
		add_filter(
			'upload_dir',
			static function ( $dirs ) {
				$dirs['error'] = 'not writable';
				return $dirs;
			}
		);
		$result = $this->run_approved( array( 'search' => self::OLD, 'replace' => self::NEW ) );
		$this->assertWPError( $result );
		$this->assertStringContainsString( self::OLD, get_post( $post )->post_content, 'nothing is replaced without a backup' );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_a_widened_swapline_capability_does_not_open_the_abilities(): void {
		add_filter(
			'swapline_capability',
			static function () {
				return 'edit_posts';
			}
		);
		$this->assertTrue( \Swapline\Plugin::capability() === 'edit_posts' );
		$this->assertDeniedFor( 'editor', 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b' ) );
		$this->assertDeniedFor( 'editor', 'search-replace-run', array( 'search' => 'a', 'replace' => 'b' ) );
		$this->assertDeniedFor( 'author', 'search-replace-preview', array( 'search' => 'a', 'replace' => 'b' ) );
		wp_set_current_user( $this->admin_id );
		$this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => 'zz-nothing-here', 'replace' => 'b' ) ) );

		remove_all_filters( 'swapline_capability' );
		add_filter(
			'swapline_capability',
			static function () {
				return 'do_not_allow';
			}
		);
		$this->assertWPError( $this->run_ability( 'search-replace-preview', array( 'search' => 'zz-nothing-here', 'replace' => 'b' ) ), 'a narrower Swapline capability also applies' );
	}

	public function test_run_is_denied_without_rights(): void {
		$this->assertDeniedFor( 'editor', 'search-replace-run', array( 'search' => 'a', 'replace' => 'b' ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_preview_hides_contact_details_unless_shared(): void {
		$post = self::factory()->post->create( array( 'post_content' => 'Ping carol@example.com from 203.0.113.77 about zebrafish-marker', 'post_status' => 'draft' ) );
		self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_author_email' => 'carol@example.com',
				'comment_author_IP'    => '203.0.113.77',
				'comment_content'      => 'zebrafish-marker from carol@example.com',
			)
		);

		$refused = $this->run_ability( 'search-replace-preview', array( 'search' => 'carol@example.com', 'replace' => 'x' ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'site_switchboard_search_refused', $refused->get_error_code() );

		$preview = $this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => 'zebrafish-marker', 'replace' => 'x', 'samples' => 20 ) ) );
		$this->assertNotEmpty( $preview['samples'] );
		$text = (string) wp_json_encode( $preview );
		$this->assertStringNotContainsString( 'carol@example.com', $text );
		$this->assertStringNotContainsString( '203.0.113.77', $text );
		$this->assertStringContainsString( 'c***@e***.com', $text );

		$by_ip = $this->run_ability( 'search-replace-preview', array( 'search' => '203.0.113.77', 'replace' => 'x', 'samples' => 20 ) );
		$this->assertWPError( $by_ip, 'an IP search would tell which rows hold the address' );
		$this->assertSame( 'site_switchboard_search_refused', $by_ip->get_error_code() );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => '203.0.113.77', 'replace' => 'x', 'samples' => 20 ) ) );
		$this->assertContains( 'comment_author_IP', array_column( $shared['samples'], 'column' ), 'control: with sharing on the IP column is sampled' );
		$this->assertOk( $this->run_ability( 'search-replace-preview', array( 'search' => 'carol@example.com', 'replace' => 'x' ) ) );
	}

	public function test_ip_and_ipv6_shaped_terms_are_refused_unless_contact_details_are_shared(): void {
		foreach ( array( '203.0.113.', '203.0.113.77', '2001:db8::1', '::1', 'fe80:12ab', '10.0' ) as $term ) {
			$refused = $this->run_ability( 'search-replace-preview', array( 'search' => $term, 'replace' => 'x' ) );
			$this->assertWPError( $refused, $term );
			$this->assertSame( 'site_switchboard_search_refused', $refused->get_error_code(), $term );
		}
		foreach ( array( 'zebrafish', 'version 3', 'ratio 4' ) as $term ) {
			$this->assertNotWPError( $this->run_ability( 'search-replace-preview', array( 'search' => $term, 'replace' => 'x' ) ), 'control: ' . $term );
		}
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertNotWPError( $this->run_ability( 'search-replace-preview', array( 'search' => '203.0.113.', 'replace' => 'x' ) ), 'control: allowed when shared' );
	}

	public function test_regex_searches_are_refused_while_contact_details_are_hidden(): void {
		foreach ( array( '\d+\.\d+', '[@]', '\x40', '@', '2001:[0-9a-f]+' ) as $pattern ) {
			foreach ( array( 'search-replace-preview', 'search-replace-run' ) as $name ) {
				$result = $this->run_ability( $name, array( 'search' => $pattern, 'replace' => 'x', 'regex' => true ) );
				$this->assertWPError( $result, $name . ' ' . $pattern );
				$this->assertContains( $result->get_error_code(), array( 'site_switchboard_regex_refused', 'site_switchboard_search_refused' ), $name . ' ' . $pattern );
			}
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ), 'refused before any approval is asked for' );
		Settings::update( array( 'share_customer_contact' => true ) );
		$input = array( 'search' => '\d+\.\d+', 'replace' => 'x', 'regex' => true );
		$held  = $this->run_ability( 'search-replace-preview', $input );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), 'control: with sharing on it is a normal approval-gated search' );
	}

	public function test_hidden_tables_show_no_counts_or_samples_while_contact_details_are_hidden(): void {
		global $wpdb;
		$post = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'okapi-hidden in the post' ) );
		self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_author_email' => 'okapi-hidden', 'comment_content' => 'ok' ) );
		self::factory()->user->create( array( 'user_email' => 'okapi-hidden@example.net' ) );
		update_post_meta( $post, 'billing_phone', 'okapi-hidden' );
		update_post_meta( $post, '_billing_phone', 'okapi-hidden' );
		update_post_meta( $post, 'billing_address_1', 'okapi-hidden' );
		update_post_meta( $post, 'color', 'okapi-hidden' );

		$input = array( 'search' => 'okapi-hidden', 'replace' => 'x', 'samples' => 20, 'tables' => array( $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->users ) );
		$held  = $this->run_ability( 'search-replace-preview', $input );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$hidden = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
		$this->assertSame( array( $wpdb->posts ), array_keys( (array) $hidden['tables'] ), 'only the posts table shows a count' );
		$this->assertSame( 1, $hidden['rows'] );
		$this->assertSame( 1, $hidden['replacements'] );
		$this->assertArrayNotHasKey( 'matches_hidden_in', $hidden );
		$this->assertNotEmpty( $hidden['matches_hidden'] );
		foreach ( $hidden['samples'] as $sample ) {
			$this->assertSame( $wpdb->posts, $sample['table'] );
		}
		$this->assertNotEmpty( $hidden['samples'], 'control: the posts sample still shows' );

		Settings::update( array( 'share_customer_contact' => true ) );
		$held = $this->run_ability( 'search-replace-preview', $input );
		if ( is_wp_error( $held ) ) {
			$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		}
		$shown = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
		$this->assertGreaterThanOrEqual( 6, $shown['rows'], 'control: with sharing on every table counts' );
		$this->assertArrayNotHasKey( 'matches_hidden', $shown );
	}

	public function test_run_reports_hidden_tables_without_numbers(): void {
		global $wpdb;
		$post = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'quokka-hidden here' ) );
		self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_author_email' => 'quokka-hidden', 'comment_content' => 'ok' ) );
		$input = array( 'search' => 'quokka-hidden', 'replace' => 'x', 'tables' => array( $wpdb->posts, $wpdb->comments ) );
		$held  = $this->run_ability( 'search-replace-run', $input );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$run = $this->assertOk( $this->run_ability( 'search-replace-run', $input ) );
		$this->assertSame( array( $wpdb->posts ), array_keys( (array) $run['tables'] ) );
		$this->assertSame( 1, $run['rows'] );
		$this->assertNotEmpty( $run['matches_hidden'] );
		$this->assertArrayNotHasKey( 'matches_hidden_in', $run );
	}

	public function test_output_is_identical_whether_a_hidden_table_has_no_matches_or_several(): void {
		global $wpdb;
		$post  = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'lemur-token in the post' ) );
		$input = array( 'search' => 'lemur-token', 'replace' => 'x', 'samples' => 20, 'tables' => array( $wpdb->posts, $wpdb->comments, $wpdb->users, $wpdb->postmeta ) );
		$held  = $this->run_ability( 'search-replace-preview', $input );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$none = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );

		for ( $n = 0; $n < 5; $n++ ) {
			self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_author_email' => 'lemur-token', 'comment_content' => 'lemur-token ' . $n ) );
		}
		update_post_meta( $post, 'billing_phone', 'lemur-token' );
		$held = $this->run_ability( 'search-replace-preview', $input );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$many = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );

		$this->assertSame( wp_json_encode( $none ), wp_json_encode( $many ) );
		$this->assertSame( 1, $many['rows'] );
	}
}
