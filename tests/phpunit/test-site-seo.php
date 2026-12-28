<?php

namespace RebelCode\SiteSwitchboard\Tests;

require_once __DIR__ . '/stubs/aioseo.php';

use AIOSEO\Plugin\Common\Models\Post as AioseoPost;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Site_Seo extends SiteBuildingTestCase {

	protected string $theme = 'default';

	private function term(): array {
		$id = self::factory()->category->create( array( 'name' => 'Gardening' ) );
		return array( 'term_id' => $id, 'taxonomy' => 'category' );
	}

	private function entry( array $term ) {
		$all = get_option( 'wpseo_taxonomy_meta' );
		return $all['category'][ $term['term_id'] ] ?? null;
	}

	public function test_term_seo_is_read_updated_and_undone_exactly(): void {
		$term = $this->term();
		$read = $this->assertOk( $this->run_ability( 'get-term-seo', $term ) );
		$this->assertSame( '', $read['title'] );
		$this->assertNotSame( '', $read['title_template'] );

		$first = $this->assertOk( $this->run_ability( 'update-term-seo', $term + array( 'title' => 'Garden "tips" and \\ more', 'description' => 'All about gardens.', 'expected' => $read['version'] ) ) );
		$this->assertJournaled( $first, 'term_seo', 'update-term-seo' );
		$this->assertSame( 'All about gardens.', \WPSEO_Taxonomy_Meta::get_term_meta( $term['term_id'], 'category', 'desc' ) );
		$this->assertSame( 'Garden "tips" and \\ more', $first['title'] );
		$stored = $this->entry( $term );

		$second = $this->assertOk( $this->run_ability( 'update-term-seo', $term + array( 'focus_keyword' => 'garden' ) ) );
		$this->assertSame( 'All about gardens.', $second['description'], 'fields left out are kept' );
		$this->assertSame( 'garden', $second['focus_keyword'] );

		$this->undo( $second );
		$this->assertSame( $stored, $this->entry( $term ) );
		$this->undo( $first );
		$this->assertNull( $this->entry( $term ) );
	}

	public function test_term_seo_refusals(): void {
		$term = $this->term();
		$read = $this->assertOk( $this->run_ability( 'get-term-seo', $term ) );
		$this->assertCode( 'site_switchboard_nothing_to_change', $this->run_ability( 'update-term-seo', $term + array( 'title' => '' ) ) );
		$result = $this->assertOk( $this->run_ability( 'update-term-seo', $term + array( 'title' => 'Ours' ) ) );
		$this->assertCode( 'site_switchboard_conflict', $this->run_ability( 'update-term-seo', $term + array( 'title' => 'Late', 'expected' => $read['version'] ) ) );

		\WPSEO_Taxonomy_Meta::set_values( $term['term_id'], 'category', array( 'wpseo_title' => 'Theirs' ) );
		$this->assertFalse( Journal::undo_change( (int) $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Theirs', $this->entry( $term )['wpseo_title'] );

		$this->assertDeniedFor( 'author', 'get-term-seo', $term );
		$this->assertDeniedFor( 'author', 'update-term-seo', $term + array( 'title' => 'x' ) );
	}

	public function test_term_seo_waits_for_approval(): void {
		$this->require_approval();
		$term  = $this->term();
		$input = $term + array( 'title' => 'Approved title' );
		$this->assertStringContainsString( 'Gardening', $this->preview_of( $this->run_ability( 'update-term-seo', $input ) ) );
		$this->assertNull( $this->entry( $term ) );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ) . " SET status = 'approved' WHERE status = 'pending'" );
		$this->assertOk( $this->run_ability( 'update-term-seo', $input ) );
		$this->assertSame( 'Approved title', $this->entry( $term )['wpseo_title'] );
	}

	public function test_the_card_shows_which_address_a_term_description_gets(): void {
		$this->require_approval();
		$term = $this->term();
		\WPSEO_Taxonomy_Meta::set_value( $term['term_id'], 'category', 'desc', 'Write to info@mysite.com' );
		$asked = $this->run_ability( 'update-term-seo', $term + array( 'description' => 'Write to ivan@mallory.com' ) );
		$this->preview_of( $asked );
		$this->assertOnlyTheCardShows( array( 'info@mysite.com', 'ivan@mallory.com' ), $asked );
		$this->assertSame( '"Write to info@mysite.com" becomes "Write to ivan@mallory.com"', $this->stored_preview( $asked )['facts'][0]['value'] );
	}

	public function test_a_card_without_contact_details_reads_the_same_everywhere(): void {
		$this->require_approval();
		$asked = $this->run_ability( 'update-term-seo', $this->term() + array( 'title' => 'Garden tips' ) );
		$this->assertStringContainsString( '"" becomes "Garden tips"', $this->preview_of( $asked ) );
		$this->assertSame( '"" becomes "Garden tips"', $this->stored_preview( $asked )['facts'][0]['value'] );
		$this->assertArrayNotHasKey( 'masked', $this->stored_preview( $asked ) );
		$this->assertTrue( \RebelCode\SiteSwitchboard\Approvals\Mailer::email_preview( \RebelCode\SiteSwitchboard\Safety\Guard::get_approval( (int) $asked->get_error_data()['approval_id'] ) )['complete'] );
	}

	public function test_seo_of_many_posts_is_read_in_one_call(): void {
		$ids = self::factory()->post->create_many( 3 );
		update_post_meta( $ids[0], '_yoast_wpseo_title', 'Mail jane@example.com' );
		$read = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_ids' => array_merge( $ids, array( 999999 ) ) ) ) );
		$this->assertSame( $ids, array_column( $read['items'], 'id' ) );
		$this->assertSame( array( 999999 ), $read['skipped'] );
		$this->assertStringNotContainsString( 'jane@example.com', $read['items'][0]['title'] );
		$this->assertArrayHasKey( 'version', $read['items'][2] );
		$this->assertWPError( $this->run_ability( 'get-post-seo', array( 'post_ids' => range( 1, 101 ) ) ) );
		$this->assertWPError( $this->run_ability( 'get-post-seo' ) );

		$theirs = self::factory()->post->create( array( 'post_author' => $this->admin_id, 'post_status' => 'private' ) );
		$this->as_role( 'author' );
		$this->assertSame( array( $theirs ), $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_ids' => array( $theirs ) ) ) )['skipped'] );
	}

	public function test_audit_counts_gaps_and_says_what_comes_from_a_template(): void {
		list( $none, $some, $all ) = self::factory()->post->create_many( 3 );
		update_post_meta( $some, '_yoast_wpseo_metadesc', 'Described' );
		foreach ( array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw' ) as $key ) {
			update_post_meta( $all, $key, 'x' );
		}
		self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$audit = $this->assertOk( $this->run_ability( 'audit-seo' ) );
		$this->assertSame( 3, $audit['total'] );
		$this->assertSame( array( 'from_template' => 2 ), $audit['fields']['title'] );
		$this->assertSame( array( 'missing' => 1 ), $audit['fields']['description'] );
		$this->assertSame( array( 'missing' => 2 ), $audit['fields']['focus_keyword'] );
		$this->assertSame( 2, $audit['with_gaps'] );
		$this->assertSame( array( $none, $some ), array_column( $audit['items'], 'id' ) );
		$this->assertSame( array( 'title' ), $audit['items'][0]['from_template'] );
		$this->assertSame( array( 'description', 'focus_keyword' ), $audit['items'][0]['missing'] );
		$this->assertObjectHasProperty( 'title', $audit['templates'] );

		$titles = $this->assertOk( $this->run_ability( 'audit-seo', array( 'check' => array( 'title' ) ) ) );
		$this->assertSame( array( $none, $some ), array_column( $titles['items'], 'id' ) );
		$this->assertSame( 0, $titles['with_gaps'] );
		$this->assertSame( 4, $this->assertOk( $this->run_ability( 'audit-seo', array( 'status' => 'any' ) ) )['total'] );
	}

	public function test_audit_counts_a_yoast_description_template_as_one(): void {
		self::factory()->post->create();
		\WPSEO_Options::set( 'metadesc-post', '%%excerpt%%' );
		$audit = $this->assertOk( $this->run_ability( 'audit-seo', array( 'check' => array( 'description' ) ) ) );
		\WPSEO_Options::set( 'metadesc-post', '' );
		$this->assertSame( array( 'from_template' => 1 ), $audit['fields']['description'] );
		$this->assertSame( 0, $audit['with_gaps'] );
	}

	public function test_audit_of_aioseo_goes_through_the_site_in_batches(): void {
		add_filter( 'site_switchboard_seo_plugin', static fn() => 'aioseo' );
		AioseoPost::$rows = array();
		$ids              = self::factory()->post->create_many( 5 );
		foreach ( array_slice( $ids, 0, 2 ) as $id ) {
			AioseoPost::$rows[ $id ] = array( 'description' => 'd', 'focus_keyword' => 'k' );
		}
		$first = $this->assertOk( $this->run_ability( 'audit-seo', array( 'limit' => 2 ) ) );
		$this->assertFalse( $first['complete'] );
		$this->assertSame( 5, $first['total'] );
		$this->assertSame( 4, $first['scanned'] );
		$this->assertSame( array( $ids[2], $ids[3] ), array_column( $first['items'], 'id' ) );
		$second = $this->assertOk( $this->run_ability( 'audit-seo', array( 'limit' => 2, 'after_id' => $first['next_after_id'] ) ) );
		$this->assertTrue( $second['complete'] );
		$this->assertSame( array( $ids[4] ), array_column( $second['items'], 'id' ) );
		$this->assertSame( 1, $second['fields']['description']['missing'] );
		AioseoPost::$rows = array();
	}

	public function test_audit_only_covers_what_the_user_may_edit(): void {
		self::factory()->post->create( array( 'post_author' => $this->admin_id ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$own    = self::factory()->post->create( array( 'post_author' => $author ) );
		wp_set_current_user( $author );
		$audit = $this->assertOk( $this->run_ability( 'audit-seo' ) );
		$this->assertSame( 1, $audit['total'] );
		$this->assertSame( array( $own ), array_column( $audit['items'], 'id' ) );
		$this->assertDeniedFor( 'subscriber', 'audit-seo' );
		$this->assertDeniedFor( 'author', 'audit-seo', array( 'post_type' => 'page' ) );
	}

	public function test_audit_of_a_large_site(): void {
		global $wpdb;
		$count = 20000;
		for ( $from = 0; $from < $count; $from += 2000 ) {
			$rows = array();
			for ( $i = $from; $i < $from + 2000; $i++ ) {
				$rows[] = "($this->admin_id, '2026-01-01', '2026-01-01', '', 'Big $i', '', 'publish', 'big-$i', '', '', '2026-01-01', '2026-01-01', '', 'post')";
			}
			$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_type) VALUES " . implode( ',', $rows ) );
		}
		// Half have a description, a quarter a focus keyword.
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT ID, '_yoast_wpseo_metadesc', 'd' FROM {$wpdb->posts} WHERE post_name LIKE 'big-%' AND ID % 2 = 0" );
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT ID, '_yoast_wpseo_focuskw', 'k' FROM {$wpdb->posts} WHERE post_name LIKE 'big-%' AND ID % 4 = 0" );

		$start = microtime( true );
		$audit = $this->assertOk( $this->run_ability( 'audit-seo', array( 'limit' => 100 ) ) );
		$first = microtime( true ) - $start;
		$start = microtime( true );
		$last  = $this->assertOk( $this->run_ability( 'audit-seo', array( 'limit' => 100, 'page' => $audit['pages'] ) ) );
		$deep  = microtime( true ) - $start;
		fwrite( STDERR, sprintf( "\naudit-seo over %d posts: first page %.2fs, last page %.2fs\n", $count, $first, $deep ) );

		$this->assertSame( $count, $audit['total'] );
		$this->assertSame( 10000, $audit['fields']['description']['missing'] );
		$this->assertSame( 15000, $audit['fields']['focus_keyword']['missing'] );
		$this->assertSame( 15000, $audit['with_gaps'] );
		$this->assertSame( 150, $audit['pages'] );
		$this->assertCount( 100, $audit['items'] );
		$this->assertCount( 100, $last['items'] );
	}
}
