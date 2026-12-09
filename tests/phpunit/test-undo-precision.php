<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

class Test_Undo_Precision extends AbilitiesTestCase {

	private const LINKED = '<!-- wp:paragraph --><p>Our solid pick is <a href="https://example.com/review">this one</a>.</p><!-- /wp:paragraph -->';

	private const GO_OLD = 'https://wpmayor.example/go/';

	private const GO_NEW = 'https://partner.example/go/';

	public function set_up(): void {
		parent::set_up();
		$this->grant_network_power();
		Screens::boot();
		get_role( 'administrator' )->add_cap( 'wpseo_manage_options' );
		wp_get_current_user()->get_role_caps();
	}

	public function tear_down(): void {
		$_POST = $_GET = $_REQUEST = array();
		parent::tear_down();
	}

	private function article( int $n ): int {
		$id = self::factory()->post->create(
			array(
				'post_title'   => 'Article ' . $n,
				'post_content' => self::LINKED,
				'post_status'  => 'publish',
			)
		);
		update_post_meta( $id, 'affiliate_url', self::GO_OLD . $n );
		update_post_meta( $id, 'verdict', 'Verdict ' . $n );
		update_post_meta( $id, '_yoast_wpseo_metadesc', 'Description ' . $n );
		return $id;
	}

	/**
	 * What WordPress does in the background after a post with links is saved:
	 * the enclosure cron clears `_encloseme`, pings clear `_pingme`, and the
	 * editor leaves `_edit_lock` behind.
	 */
	private function core_churn( int $post_id ): void {
		delete_post_meta( $post_id, '_encloseme' );
		delete_post_meta( $post_id, '_pingme' );
		update_post_meta( $post_id, '_edit_lock', time() . ':1' );
		update_post_meta( $post_id, '_wp_old_date', '2020-01-01' );
	}

	private function run_search_replace( array $input ): array {
		$first = $this->run_ability( 'search-replace-run', $input );
		$this->assertWPError( $first );
		$this->assertSame( 'site_switchboard_approval_required', $first->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		return $this->assertOk( $this->run_ability( 'search-replace-run', $input ) );
	}

	private function meta( int $post_id, string $key ): string {
		wp_cache_delete( $post_id, 'post_meta' );
		return (string) get_post_meta( $post_id, $key, true );
	}

	public function test_content_edit_on_a_post_with_links_undoes_after_core_clears_encloseme(): void {
		$id = $this->article( 1 );
		$this->assertSame( '1', get_post_meta( $id, '_encloseme', true ), 'saving a published post with a link queues an enclosure check' );

		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'solid pick', 'replace' => 'top pick' ) ) );
		$this->assertNotContains( 'meta._encloseme', $result['changed_fields'] );
		$row = Journal::get_change( $result['change_id'] );
		$this->assertStringNotContainsString( '_encloseme', $row['after'] );
		$this->assertSame( array( 'post_content' ), array_keys( json_decode( $row['after'], true )['fields'] ), 'only the touched field is recorded' );
		$this->assertSame( array(), json_decode( $row['after'], true )['meta'] );

		$this->core_churn( $id );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ), 'core housekeeping is not a conflict' );
		$this->assertSame( self::LINKED, get_post( $id )->post_content );
		$this->assertSame( self::GO_OLD . '1', $this->meta( $id, 'affiliate_url' ) );
	}

	public function test_a_change_recorded_with_whole_snapshots_is_still_compared_one_field_at_a_time(): void {
		$id     = $this->article( 2 );
		$before = Journal::snapshot_post( $id );
		wp_update_post( array( 'ID' => $id, 'post_content' => str_replace( 'solid', 'top', self::LINKED ) ) );
		$after                       = Journal::snapshot_post( $id );
		$after['meta']['_encloseme'] = array( '1' );
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'session_id'  => 'test-session',
				'client_id'   => 'x',
				'ability'     => 'site-switchboard/replace-in-post',
				'object_type' => 'post',
				'object_id'   => (string) $id,
				'before'      => wp_json_encode( $before ),
				'after'       => wp_json_encode( $after ),
				'created_at'  => current_time( 'mysql', true ),
			)
		);
		$change = (int) $wpdb->insert_id;

		$this->core_churn( $id );
		update_post_meta( $id, 'verdict', 'Edited by a person' );

		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertSame( self::LINKED, get_post( $id )->post_content );
		$this->assertSame( 'Edited by a person', $this->meta( $id, 'verdict' ), 'the old whole snapshot does not roll back unrelated meta' );
	}

	public function test_seo_change_undoes_when_unrelated_meta_changed_since(): void {
		$id     = $this->article( 3 );
		$result = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'SEO title', 'description' => 'New description', 'focus_keyword' => 'caching' ) ) );
		$this->assertEqualsCanonicalizing(
			array( 'meta._yoast_wpseo_title', 'meta._yoast_wpseo_metadesc', 'meta._yoast_wpseo_focuskw' ),
			array_values( array_filter( $result['changed_fields'], static function ( $field ) {
				return 0 === strpos( $field, 'meta._yoast_wpseo_' ) && false === strpos( $field, 'linkdex' ) && false === strpos( $field, 'content_score' );
			} ) )
		);

		update_post_meta( $id, 'affiliate_url', self::GO_NEW . '3' );
		$this->core_churn( $id );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'Description 3', $this->meta( $id, '_yoast_wpseo_metadesc' ) );
		$this->assertSame( '', $this->meta( $id, '_yoast_wpseo_title' ) );
		$this->assertSame( self::GO_NEW . '3', $this->meta( $id, 'affiliate_url' ), 'the later edit stays' );
	}

	public function test_undo_still_refuses_when_a_touched_field_changed(): void {
		$id     = $this->article( 4 );
		$result = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'verdict' => 'Agent verdict' ) ) ) );
		update_post_meta( $id, 'verdict', 'Person verdict' );

		$this->assertFalse( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Person verdict', $this->meta( $id, 'verdict' ) );

		$added = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'tagline' => 'Agent tagline' ) ) ) );
		delete_post_meta( $id, 'tagline' );
		$this->assertFalse( Journal::undo_change( $added['change_id'] ), 'a person removing a key the agent added is a change too' );
	}

	public function test_force_undo_restores_only_the_touched_fields(): void {
		$id     = $this->article( 5 );
		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'solid pick', 'replace' => 'top pick' ) ) );

		wp_update_post( array( 'ID' => $id, 'post_content' => '<p>A person rewrote it.</p>', 'post_title' => 'Retitled by a person' ) );
		update_post_meta( $id, 'affiliate_url', self::GO_NEW . '5' );
		update_post_meta( $id, 'verdict', 'Person verdict' );
		add_post_meta( $id, 'added_later', 'kept' );

		$this->assertFalse( Journal::undo_change( $result['change_id'] ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'], true ) );

		$this->assertSame( self::LINKED, get_post( $id )->post_content );
		$this->assertSame( 'Retitled by a person', get_post( $id )->post_title );
		$this->assertSame( self::GO_NEW . '5', $this->meta( $id, 'affiliate_url' ) );
		$this->assertSame( 'Person verdict', $this->meta( $id, 'verdict' ) );
		$this->assertSame( 'kept', $this->meta( $id, 'added_later' ) );
	}

	public function test_an_approved_block_write_runs_against_the_version_read_before_the_wait(): void {
		$id = $this->article( 8 );
		add_post_meta( $id, '_encloseme', '1' );
		add_post_meta( $id, '_pingme', '1' );
		$read    = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id ) ) );
		$version = $read['version'];
		$this->require_approval();
		$input = array(
			'post_id'  => $id,
			'path'     => array( 0 ),
			'block'    => array(
				'blockName' => 'core/paragraph',
				'attrs'     => array(),
				'innerHTML' => '<p>Our top pick is <a href="https://example.com/review">this one</a>.</p>',
			),
			'expected' => $version,
		);

		$held = $this->run_ability( 'update-post-blocks', $input );
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->core_churn( $id );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );

		$this->assertOk( $this->run_ability( 'update-post-blocks', $input ), 'cron clearing _encloseme during the wait is not a conflict' );
		$this->assertStringContainsString( 'top pick', get_post( $id )->post_content );
	}

	public function test_an_approved_block_write_still_conflicts_after_a_human_content_edit(): void {
		$id = $this->article( 9 );
		add_post_meta( $id, '_encloseme', '1' );
		$read  = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id ) ) );
		$input = array(
			'post_id'  => $id,
			'path'     => array( 0 ),
			'block'    => array(
				'blockName' => 'core/paragraph',
				'attrs'     => array(),
				'innerHTML' => '<p>Agent text</p>',
			),
			'expected' => $read['version'],
		);
		$this->require_approval();

		$held = $this->run_ability( 'update-post-blocks', $input );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		wp_update_post( array( 'ID' => $id, 'post_content' => '<!-- wp:paragraph --><p>A person rewrote it.</p><!-- /wp:paragraph -->' ) );
		$this->core_churn( $id );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );

		$conflict = $this->run_ability( 'update-post-blocks', $input );
		$this->assertWPError( $conflict );
		$this->assertSame( 'site_switchboard_conflict', $conflict->get_error_code() );
		$this->assertStringContainsString( 'A person rewrote it.', get_post( $id )->post_content );
	}

	public function test_ignored_meta_is_filterable(): void {
		$id = $this->article( 6 );
		update_post_meta( $id, 'view_count', '10' );
		$this->assertArrayHasKey( 'view_count', Journal::snapshot_post( $id )['meta'] );
		$this->assertArrayNotHasKey( '_encloseme', Journal::snapshot_post( $id )['meta'] );

		add_filter(
			'site_switchboard_journal_ignored_meta',
			static function ( array $keys ): array {
				$keys[] = 'view_count';
				return $keys;
			}
		);
		$this->assertArrayNotHasKey( 'view_count', Journal::snapshot_post( $id )['meta'] );
		$this->assertContains( '_wp_old_date', Journal::ignored_meta() );
	}

	public function test_preview_and_run_cover_the_same_tables_and_say_which(): void {
		global $wpdb;
		$id = $this->article( 7 );
		wp_update_post( array( 'ID' => $id, 'post_content' => '<p>Buy at ' . self::GO_OLD . '7</p>' ) );
		$input = array( 'search' => self::GO_OLD, 'replace' => self::GO_NEW );

		$preview = $this->assertOk( $this->run_ability( 'search-replace-preview', $input ) );
		$this->assertContains( $wpdb->posts, $preview['searched_tables'] );
		$this->assertNotContains( $wpdb->postmeta, $preview['searched_tables'] );
		$this->assertNotContains( $wpdb->options, $preview['searched_tables'] );

		$run = $this->run_search_replace( $input );
		$this->assertSame( $preview['searched_tables'], $run['searched_tables'] );
		$this->assertSame( $preview['rows'], $run['rows'] );
		$this->assertSame( array_keys( (array) $preview['tables'] ), array_keys( (array) $run['tables'] ) );
		$this->assertStringContainsString( self::GO_NEW . '7', get_post( $id )->post_content );
		$this->assertSame( self::GO_OLD . '7', $this->meta( $id, 'affiliate_url' ), 'the run stays out of tables the preview did not search' );

		$named = array_merge( $input, array( 'tables' => array( $wpdb->postmeta ) ) );
		$held  = $this->run_ability( 'search-replace-preview', $named );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), 'other tables have to be named and approved' );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$named_preview = $this->assertOk( $this->run_ability( 'search-replace-preview', $named ) );
		$this->assertSame( array( $wpdb->postmeta ), $named_preview['searched_tables'] );
		$named_run = $this->run_search_replace( $named );
		$this->assertSame( $named_preview['rows'], $named_run['rows'] );
		$this->assertSame( self::GO_NEW . '7', $this->meta( $id, 'affiliate_url' ) );
	}

	/**
	 * The WP Mayor rehearsal: a session of 13 mixed changes with a search
	 * and replace in the middle, a person editing afterwards, then Undo
	 * whole session.
	 */
	public function test_session_undo_keeps_later_human_edits_and_reports_what_it_skips(): void {
		global $wpdb;
		$posts = array();
		for ( $n = 1; $n <= 5; $n++ ) {
			$posts[ $n ] = $this->article( $n );
		}
		$original = array();
		foreach ( $posts as $n => $id ) {
			$original[ $n ] = Journal::snapshot_post( $id );
		}

		$ids   = array();
		$ids[] = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $posts[1], 'find' => 'solid pick', 'replace' => 'top pick' ) ) )['change_id'];
		$ids[] = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $posts[1], 'focus_keyword' => 'caching' ) ) )['change_id'];
		$ids[] = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $posts[2], 'title' => 'T2', 'description' => 'D2' ) ) )['change_id'];
		$ids[] = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $posts[3], 'meta' => array( 'verdict' => 'Agent verdict 3' ) ) ) )['change_id'];
		$ids[] = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $posts[4], 'title' => 'Agent title 4' ) ) )['change_id'];
		$ids[] = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $posts[5], 'find' => 'solid pick', 'replace' => 'best pick' ) ) )['change_id'];
		$seo5  = $this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $posts[5], 'description' => 'Agent description 5' ) ) )['change_id'];
		$ids[] = $seo5;

		$run = $this->run_search_replace( array( 'search' => self::GO_OLD, 'replace' => self::GO_NEW, 'tables' => array( $wpdb->postmeta ) ) );
		$this->assertNotEmpty( $run['matches_hidden'], 'the meta table shows no count while contact details are hidden' );
		$ids[]  = $run['change_id'];
		$record = json_decode( Journal::get_change( $run['change_id'] )['before'], true );
		$this->assertCount( 5, $record['cells'], 'the run keeps the exact cells it changed' );

		$ids[]   = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $posts[5], 'find' => 'best pick', 'replace' => 'favourite' ) ) )['change_id'];
		$ids[]   = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $posts[2], 'meta' => array( 'tagline' => 'Agent tagline' ) ) ) )['change_id'];
		$created = $this->assertOk( $this->run_ability( 'create-post', array( 'title' => 'Agent draft', 'status' => 'draft' ) ) );
		$ids[]   = $created['change_id'];
		$ids[]   = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $created['id'], 'title' => 'Agent draft, renamed' ) ) )['change_id'];
		$ids[]   = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $posts[4], 'meta' => array( 'verdict' => 'Agent verdict 4' ) ) ) )['change_id'];
		$this->assertCount( 13, $ids );

		foreach ( $posts as $id ) {
			$this->core_churn( $id );
		}
		update_post_meta( $posts[5], 'verdict', 'Person verdict 5' );
		update_post_meta( $posts[5], '_yoast_wpseo_metadesc', 'Person description 5' );

		$undone = Journal::undo_session( 'test-session' );
		$this->assertCount( 12, $undone );
		$this->assertSame( array( $seo5 ), array_column( Journal::last_skipped(), 'change_id' ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_skipped()[0]['reason'] );
		$this->assertSame( 'site-switchboard/update-post-seo', Journal::last_skipped()[0]['ability'] );

		$this->assertSame( 'Person verdict 5', $this->meta( $posts[5], 'verdict' ), 'the search-replace undo left the human edit alone' );
		$this->assertSame( 'Person description 5', $this->meta( $posts[5], '_yoast_wpseo_metadesc' ) );
		foreach ( $posts as $n => $id ) {
			clean_post_cache( $id );
			$this->assertSame( self::LINKED, get_post( $id )->post_content, 'content of post ' . $n );
			$this->assertSame( 'Article ' . $n, get_post( $id )->post_title );
			$this->assertSame( self::GO_OLD . $n, $this->meta( $id, 'affiliate_url' ), 'affiliate_url of post ' . $n );
			if ( 5 !== $n ) {
				$now = Journal::snapshot_post( $id )['meta'];
				$was = $original[ $n ]['meta'];
				ksort( $now );
				ksort( $was );
				$this->assertSame( $was, $now, 'meta of post ' . $n );
			}
		}
		$this->assertSame( 'trash', get_post_status( $created['id'] ) );
	}

	public function test_search_replace_undo_skips_when_a_cell_it_changed_was_edited_and_force_overrides(): void {
		global $wpdb;
		$a = $this->article( 1 );
		$b = $this->article( 2 );

		$run = $this->run_search_replace( array( 'search' => self::GO_OLD, 'replace' => self::GO_NEW, 'tables' => array( $wpdb->postmeta ) ) );
		update_post_meta( $b, 'affiliate_url', 'https://person.example/2' );

		$this->assertSame( array(), Journal::undo_session( 'test-session' ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( array( $run['change_id'] ), array_column( Journal::last_skipped(), 'change_id' ) );
		$this->assertSame( self::GO_NEW . '1', $this->meta( $a, 'affiliate_url' ), 'skipped as a whole' );
		$this->assertSame( 'https://person.example/2', $this->meta( $b, 'affiliate_url' ) );

		$this->assertTrue( Journal::undo_change( $run['change_id'], true ) );
		$this->assertSame( self::GO_OLD . '1', $this->meta( $a, 'affiliate_url' ) );
		$this->assertSame( self::GO_OLD . '2', $this->meta( $b, 'affiliate_url' ) );
	}

	public function test_search_replace_without_cells_falls_back_to_table_checksums(): void {
		global $wpdb;
		$a = $this->article( 1 );
		add_filter( 'site_switchboard_search_replace_row_undo_bytes', '__return_zero' );

		$run    = $this->run_search_replace( array( 'search' => self::GO_OLD, 'replace' => self::GO_NEW, 'tables' => array( $wpdb->postmeta ) ) );
		$change = Journal::get_change( $run['change_id'] );
		$after  = json_decode( $change['after'], true );
		$this->assertArrayNotHasKey( 'cells', $after );
		$this->assertArrayHasKey( $wpdb->postmeta, $after['checksums'] );
		$this->assertFalse( Journal::changed_since( $change, $after ) );

		update_post_meta( $a, 'verdict', 'Person verdict' );
		$this->assertTrue( Journal::changed_since( $change, $after ), 'a whole-table restore would revert this edit, so it is a conflict' );
		$this->assertFalse( Journal::undo_change( $run['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Person verdict', $this->meta( $a, 'verdict' ) );

		$legacy          = $change;
		$legacy['after'] = wp_json_encode( array( 'run' => 'x', 'rows' => 1, 'replacements' => 1, 'tables' => array( $wpdb->postmeta ) ) );
		$this->assertTrue( Journal::changed_since( $legacy, json_decode( $legacy['after'], true ) ), 'a record that cannot be checked needs a forced undo' );
	}

	/**
	 * A draft without a set date floats: WordPress re-stamps post_date with
	 * the current time on every save. Created in an earlier second than the
	 * undo runs, the draft's undo must not see that as a later edit.
	 */
	public function test_session_undo_of_a_created_draft_ignores_the_floating_date(): void {
		$earlier = static function ( array $data ): array {
			if ( 'draft' === $data['post_status'] && '0000-00-00 00:00:00' === $data['post_date_gmt'] ) {
				$data['post_date'] = '2020-01-01 10:00:00';
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $earlier );
		$created = $this->assertOk( $this->run_ability( 'create-post', array( 'title' => 'Agent draft', 'status' => 'draft' ) ) );
		remove_filter( 'wp_insert_post_data', $earlier );
		$this->assertSame( '2020-01-01 10:00:00', get_post( $created['id'] )->post_date, 'the draft was saved in an earlier second' );

		$renamed = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $created['id'], 'title' => 'Agent draft, renamed' ) ) );
		$this->assertSame( array( 'fields.post_title' ), $renamed['changed_fields'] );

		$this->assertSame( array( $renamed['change_id'], $created['change_id'] ), Journal::undo_session( 'test-session' ) );
		$this->assertSame( array(), Journal::last_skipped() );
		$this->assertSame( 'trash', get_post_status( $created['id'] ) );
	}

	public function test_undo_puts_back_a_set_draft_date(): void {
		$id     = self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => 'Dated', 'post_date' => '2021-05-05 09:00:00', 'post_date_gmt' => '2021-05-05 09:00:00' ) );
		$this->assertNotSame( '0000-00-00 00:00:00', get_post( $id )->post_date_gmt );
		$change = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) ) );
		$this->assertTrue( Journal::undo_change( $change['change_id'] ) );
		$this->assertSame( '2021-05-05 09:00:00', get_post( $id )->post_date );
		$this->assertSame( 'Dated', get_post( $id )->post_title );
	}

	public function test_activity_screen_lists_what_the_session_undo_skipped(): void {
		$id     = $this->article( 1 );
		$kept   = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'verdict' => 'Agent verdict' ) ) ) );
		$undone = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Agent title' ) ) );
		update_post_meta( $id, 'verdict', 'Person verdict' );

		$location = $this->run_action( Actions::UNDO_SESSION, array( 'session_id' => 'test-session' ) );
		$this->assertStringContainsString( 'site_switchboard_notice=session_partial', $location );
		$this->assertSame( 'Article 1', get_post( $id )->post_title );
		$this->assertNotNull( Journal::get_change( $undone['change_id'] )['undone_at'] );
		$this->assertSame( 'Person verdict', $this->meta( $id, 'verdict' ) );

		$_GET['site_switchboard_notice'] = 'session_partial';
		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Left alone by the session undo', $html );
		$this->assertStringContainsString( '(#' . $kept['change_id'] . ')', $html );
		$this->assertStringContainsString( 'changed again after the agent', $html );
		$this->assertStringContainsString( 'name="force" value="1"', $html, 'the skipped change offers Force undo' );
		$this->assertFalse( get_transient( ActivityScreen::REPORT_TRANSIENT . $this->admin_id ), 'the report shows once' );
	}

	/**
	 * @param array<string,string> $post
	 */
	private function run_action( string $action, array $post ): string {
		$_POST    = $post + array( '_wpnonce' => wp_create_nonce( $action ) );
		$_REQUEST = $_POST;
		$location = '';
		$redirect = static function ( $to ) use ( &$location ) {
			$location = (string) $to;
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $redirect );
		$_POST    = array();
		$_REQUEST = array();
		return $location;
	}
}
