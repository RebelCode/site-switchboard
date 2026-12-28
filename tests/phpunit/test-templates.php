<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Templates extends SiteBuildingTestCase {

	private function id( string $slug = 'single' ): string {
		return $this->theme . '//' . $slug;
	}

	private function read( string $slug = 'single', string $kind = 'template' ): array {
		return $this->assertOk( $this->run_ability( 'get-templates', array( 'id' => $this->id( $slug ), 'kind' => $kind ) ) );
	}

	private function copies( string $type = 'wp_template' ): int {
		return count( get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'numberposts' => -1 ) ) );
	}

	public function test_listing_and_reading_templates_and_parts(): void {
		$list = $this->assertOk( $this->run_ability( 'get-templates' ) );
		$this->assertContains( $this->id(), array_column( $list['items'], 'id' ) );
		$this->assertArrayNotHasKey( 'content', $list['items'][0] );
		$parts = $this->assertOk( $this->run_ability( 'get-templates', array( 'kind' => 'template_part' ) ) );
		$this->assertContains( $this->id( 'header' ), array_column( $parts['items'], 'id' ) );
		$one = $this->read();
		$this->assertSame( 'theme', $one['source'] );
		$this->assertStringContainsString( '<!-- wp:', $one['content'] );
		$this->assertCode( 'site_switchboard_not_found', $this->run_ability( 'get-templates', array( 'id' => 'othertheme//single' ) ) );
	}

	public function test_updating_a_theme_file_saves_a_copy_after_approval_and_undo_removes_it(): void {
		$before = $this->read();
		$input  = array(
			'id'       => $this->id(),
			'content'  => '<!-- wp:paragraph --><p>New layout</p><!-- /wp:paragraph -->',
			'expected' => $before['version'],
		);
		$asked  = $this->preview_of( $this->run_ability( 'update-template', $input ) );
		$this->assertStringContainsString( 'Every page that uses this template', $asked );
		$this->assertStringContainsString( 'customised copy is created', $asked );
		$this->assertSame( 0, $this->copies() );

		$result = $this->assertOk( $this->approved( 'update-template', $input ) );
		$this->assertTrue( $result['copy_created'] );
		$this->assertJournaled( $result, 'template', 'update-template' );
		$this->assertSame( 1, $this->copies() );
		$after = $this->read();
		$this->assertSame( 'custom', $after['source'] );
		$this->assertStringContainsString( 'New layout', $after['content'] );
		$this->assertSame( $result['version'], $after['version'] );

		$this->undo( $result );
		$this->assertSame( 0, $this->copies() );
		$this->assertSame( $before['content'], $this->read()['content'] );
		$this->assertSame( 'theme', $this->read()['source'] );
	}

	public function test_a_saved_copy_is_changed_and_undo_restores_it_exactly(): void {
		$first  = $this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id( 'header' ), 'kind' => 'template_part', 'content' => '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' ) ) );
		$copy   = get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'any' ) )[0];
		$second = $this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id( 'header' ), 'kind' => 'template_part', 'content' => '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->', 'title' => 'Renamed' ) ) );
		$this->assertFalse( $second['copy_created'] );
		$this->assertSame( 'header', $this->read( 'header', 'template_part' )['area'] );

		$this->undo( $second );
		$this->assertSame( $copy->post_content, get_post( $copy->ID )->post_content );
		$this->assertSame( $copy->post_title, get_post( $copy->ID )->post_title );
		$this->undo( $first );
		$this->assertSame( 0, $this->copies( 'wp_template_part' ) );
	}

	public function test_undo_refuses_after_a_person_edited_the_copy(): void {
		$result = $this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id(), 'content' => '<!-- wp:paragraph --><p>Agent</p><!-- /wp:paragraph -->' ) ) );
		$copy   = get_posts( array( 'post_type' => 'wp_template', 'post_status' => 'any' ) )[0];
		wp_update_post( array( 'ID' => $copy->ID, 'post_content' => '<!-- wp:paragraph --><p>Person</p><!-- /wp:paragraph -->' ) );

		$this->assertFalse( Journal::undo_change( (int) $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertStringContainsString( 'Person', get_post( $copy->ID )->post_content );
	}

	public function test_a_stale_version_is_refused_and_an_approval_is_bound_to_the_template_seen(): void {
		$seen  = $this->read();
		$input = array( 'id' => $this->id(), 'content' => '<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->' );
		$this->preview_of( $this->run_ability( 'update-template', $input ) );
		$other = $this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id(), 'content' => '<!-- wp:paragraph --><p>Theirs</p><!-- /wp:paragraph -->' ) ) );
		$this->assertNotSame( $seen['version'], $other['version'] );
		$this->assertCode( 'site_switchboard_conflict', $this->run_ability( 'update-template', $input + array( 'expected' => $seen['version'] ) ) );

		global $wpdb;
		$wpdb->query( 'UPDATE ' . \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ) . " SET status = 'approved' WHERE status = 'pending'" );
		$again = $this->run_ability( 'update-template', $input );
		$this->assertCode( 'site_switchboard_approval_required', $again );
	}

	public function test_creating_a_template_and_a_part_waits_for_approval_and_undo_removes_it(): void {
		$input  = array( 'slug' => 'page-about', 'title' => 'About', 'content' => '<!-- wp:paragraph --><p>About us</p><!-- /wp:paragraph -->' );
		$result = $this->assertOk( $this->approved( 'create-template', $input ) );
		$this->assertSame( $this->id( 'page-about' ), $result['id'] );
		$this->assertStringContainsString( 'About us', $this->read( 'page-about' )['content'] );
		$this->assertCode( 'site_switchboard_template_exists', $this->run_ability( 'create-template', $input ) );
		$this->undo( $result );
		$this->assertSame( 0, $this->copies() );

		$part = $this->assertOk( $this->approved( 'create-template', array( 'kind' => 'template_part', 'slug' => 'promo', 'area' => 'footer', 'content' => '<!-- wp:paragraph --><p>Promo</p><!-- /wp:paragraph -->' ) ) );
		$this->assertSame( 'footer', $this->read( 'promo', 'template_part' )['area'] );
		$this->undo( $part );
		$this->assertSame( 0, $this->copies( 'wp_template_part' ) );
		$this->assertCode( 'site_switchboard_bad_value', $this->run_ability( 'create-template', array( 'kind' => 'template_part', 'slug' => 'x', 'area' => 'nowhere', 'content' => '' ) ) );
		$this->assertCode( 'site_switchboard_bad_slug', $this->run_ability( 'create-template', array( 'slug' => 'Not OK', 'content' => '' ) ) );
	}

	public function test_nothing_changed_is_said_so_without_asking(): void {
		$this->assertCode( 'site_switchboard_nothing_to_change', $this->run_ability( 'update-template', array( 'id' => $this->id(), 'title' => $this->read()['title'] ) ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_a_role_without_theme_options_is_refused(): void {
		$this->assertDeniedFor( 'editor', 'get-templates' );
		$this->assertDeniedFor( 'editor', 'update-template', array( 'id' => $this->id(), 'content' => 'x' ) );
		$this->assertDeniedFor( 'editor', 'create-template', array( 'slug' => 'x', 'content' => 'x' ) );
		$this->assertSame( 0, $this->copies() );
	}

	public function test_scripts_cannot_be_added_without_raw_html(): void {
		$this->limit_to_role();
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$content = '<!-- wp:html --><script>alert(1)</script><img src="x" onerror="alert(2)"><!-- /wp:html --><!-- wp:paragraph {"x":"<script>alert(3)</script>"} --><p>Kept</p><!-- /wp:paragraph -->';
		$input   = array( 'id' => $this->id(), 'content' => $content );
		$this->assertStringContainsString( 'cannot save raw HTML', $this->preview_of( $this->run_ability( 'update-template', $input ) ) );
		$result = $this->assertOk( $this->approved( 'update-template', $input + array( 'description' => 'd' ) ) );
		$this->assertTrue( $result['markup_removed'] );
		$stored = get_posts( array( 'post_type' => 'wp_template', 'post_status' => 'any' ) )[0]->post_content;
		$this->assertStringNotContainsString( '<script', $stored );
		$this->assertStringNotContainsString( 'onerror', $stored );
		$this->assertStringContainsString( 'Kept', $stored );

		$styled  = $this->assertOk( $this->approved( 'create-template', array( 'slug' => 'page-css', 'content' => '<!-- wp:paragraph {"style":{"css":"color:red"}} --><p>Styled</p><!-- /wp:paragraph -->' ) ) );
		$this->assertTrue( $styled['markup_removed'] );
		$this->assertStringNotContainsString( 'color:red', $this->read( 'page-css' )['content'] );

		$created = $this->assertOk( $this->approved( 'create-template', array( 'slug' => 'page-x', 'content' => '<!-- wp:html --><script>alert(4)</script><!-- /wp:html -->' ) ) );
		$this->assertTrue( $created['markup_removed'] );
		$this->assertStringNotContainsString( '<script', $this->read( 'page-x' )['content'] );
	}

	public function test_the_post_tools_do_not_reach_templates(): void {
		$this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id(), 'content' => '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->' ) ) );
		$copy = get_posts( array( 'post_type' => 'wp_template', 'post_status' => 'any' ) )[0];
		$this->assertWPError( $this->run_ability( 'update-post', array( 'post_id' => $copy->ID, 'content' => 'x' ) ) );
		$this->assertWPError( $this->run_ability( 'get-post', array( 'post_id' => $copy->ID ) ) );
		$this->assertStringContainsString( '<p>A</p>', get_post( $copy->ID )->post_content );
	}

	public function test_a_classic_theme_offers_no_template_tools(): void {
		switch_theme( 'default' );
		$this->assertNotSame( Packs::STATE_ACTIVE, Packs::status( Packs::get( 'block-templates' ) )['state'] );
		$this->assertWPError( $this->run_ability( 'get-templates' ) );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Abilities\Support::listable( 'site-switchboard/get-templates' ) );
		switch_theme( $this->theme );
		$this->assertSame( Packs::STATE_ACTIVE, Packs::status( Packs::get( 'block-templates' ) )['state'] );
	}
}
