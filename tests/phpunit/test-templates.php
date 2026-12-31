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

	public function test_the_card_holds_the_whole_template_before_and_after(): void {
		$long   = static fn( $word ) => implode( "\n\n", array_map( static fn( $i ) => "<!-- wp:paragraph -->\n<p>$word line $i mail jane@example.com</p>\n<!-- /wp:paragraph -->", range( 1, 100 ) ) );
		$this->assertOk( $this->approved( 'create-template', array( 'slug' => 'page-long', 'content' => $long( 'first' ) ) ) );
		$refused = $this->run_ability( 'update-template', array( 'id' => $this->id( 'page-long' ), 'content' => $long( 'second' ) ) );
		$this->assertStringNotContainsString( 'line 100', $this->preview_of( $refused ), 'the agent is not sent the markup' );
		$indent  = static fn( $text ) => '  ' . str_replace( "\n", "\n  ", $text );
		$this->assertGreaterThan( 4000, strlen( $long( 'first' ) ) );
		$this->assertSame( "=== content\n--- before\n" . $indent( $long( 'first' ) ) . "\n+++ after\n" . $indent( $long( 'second' ) ) . "\n", $this->stored_preview( $refused )['code'] );
	}

	private const SVG    = "<!-- wp:html -->\n<svg viewBox=\"0 0 10 10\" onload=\"logo()\"><path d=\"M0 0h10v10z\"/></svg>\n<!-- /wp:html -->";
	private const SCRIPT = "<!-- wp:html -->\n<script>window.theme = 1;</script>\n<!-- /wp:html -->";
	private const HEAD   = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Old heading</h2>\n<!-- /wp:heading -->";
	private const STYLED = "<!-- wp:paragraph {\"style\":{\"css\":\"color:red\"}} -->\n<p>Styled</p>\n<!-- /wp:paragraph -->";

	private function branded(): string {
		return "<!-- wp:group -->\n<div class=\"wp-block-group\">" . self::SVG . "\n\n" . self::HEAD . "</div>\n<!-- /wp:group -->\n\n" . self::SCRIPT . "\n\n" . self::STYLED;
	}

	/**
	 * A template the site owner saved with markup a limited role could not write, then that role's connection.
	 */
	private function branded_template( ?string $content = null ): string {
		$this->assertOk( $this->approved( 'create-template', array( 'slug' => 'page-brand', 'content' => $content ?? $this->branded() ) ) );
		$this->assertSame( $content ?? $this->branded(), $this->stored() );
		$this->limit_to_role();
		kses_init();
		wp_custom_css_kses_init();
		return $this->id( 'page-brand' );
	}

	private function stored(): string {
		clean_post_cache( 0 );
		return get_posts( array( 'post_type' => 'wp_template', 'post_status' => 'any', 'suppress_filters' => false ) )[0]->post_content;
	}

	public function tear_down(): void {
		kses_remove_filters();
		wp_custom_css_remove_filters();
		parent::tear_down();
	}

	public function test_a_heading_edit_leaves_existing_markup_alone(): void {
		$id     = $this->branded_template();
		$new    = str_replace( 'Old heading', 'New heading', $this->branded() );
		$result = $this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'content' => $new ) ) );
		$this->assertFalse( $result['markup_removed'] );
		$this->assertSame( $new, $this->stored() );

		$more = $new . "\n\n<!-- wp:paragraph -->\n<p>Added below</p>\n<!-- /wp:paragraph -->";
		$this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'content' => $more ) ) );
		$this->assertSame( $more, $this->stored() );

		$less = str_replace( self::SCRIPT, '', $more );
		$this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'content' => $less ) ) );
		$this->assertSame( $less, $this->stored() );
	}

	public function test_a_title_or_description_edit_leaves_content_byte_identical(): void {
		$id = $this->branded_template();
		$this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'title' => 'Brand page' ) ) );
		$this->assertSame( $this->branded(), $this->stored() );
		$this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'description' => 'About it' ) ) );
		$this->assertSame( $this->branded(), $this->stored() );
	}

	public function unsafe_changes(): array {
		$inside = "<div class=\"wp-block-group\">";
		return array(
			'a new script'                     => array( 'Old heading</h2>', 'Old heading</h2><script>alert(1)</script>' ),
			'a new script block'               => array( self::HEAD, self::HEAD . "\n\n<!-- wp:html -->\n<script>alert(1)</script>\n<!-- /wp:html -->" ),
			'an altered copy of the script'    => array( self::SCRIPT, self::SCRIPT . "\n\n" . str_replace( 'theme = 1', 'theme = 2', self::SCRIPT ) ),
			'the script altered'               => array( 'theme = 1', 'theme = 2' ),
			'an event handler altered'         => array( 'logo()', 'steal()' ),
			'a second copy of the SVG'         => array( self::HEAD, self::HEAD . "\n\n" . self::SVG ),
			'the SVG moved past the heading'   => array( self::SVG . "\n\n" . self::HEAD, self::HEAD . "\n\n" . self::SVG ),
			'the SVG moved out of its group'   => array( $inside . self::SVG, self::SVG . "\n\n<!-- wp:group -->\n" . $inside ),
			'new block CSS'                    => array( self::HEAD, self::HEAD . "\n\n<!-- wp:paragraph {\"style\":{\"css\":\"color:blue\"}} -->\n<p>More</p>\n<!-- /wp:paragraph -->" ),
			'block CSS altered'                => array( 'color:red', 'color:blue' ),
			'a closer with attributes'         => array( '<!-- /wp:group -->', '<!-- /wp:group {"x":1} -->' ),
			'a script in a closer'             => array( '<!-- /wp:group -->', '<!-- /wp:group {"a":"--><script>alert(1)</script>"} -->' ),
			'a closer ending like a void one'  => array( '<!-- /wp:group -->', '<!-- /wp:group /-->' ),
			'an opener ending inside itself'   => array( '<!-- wp:group -->', '<!-- wp:group {"a":"-->"} -->' ),
			'an opener WordPress does not see' => array( '<!-- wp:group -->', "<!--\x0Bwp:group -->" ),
		);
	}

	/**
	 * @dataProvider unsafe_changes
	 */
	public function test_unsafe_markup_cannot_be_added_or_rearranged( string $find, string $replace ): void {
		$id      = $this->branded_template();
		$content = str_replace( $find, $replace, $this->branded() );
		if ( 'the SVG moved out of its group' === $this->dataName() ) {
			$content = str_replace( "<!-- wp:group -->\n" . self::SVG, self::SVG, $content );
		}
		$this->assertNotSame( $this->branded(), $content );
		$before = $this->count_rows( 'approvals' );
		$this->assertCode( 'site_switchboard_unsafe_markup', $this->run_ability( 'update-template', array( 'id' => $id, 'content' => $content ) ) );
		$this->assertSame( $before, $this->count_rows( 'approvals' ) );
		$this->assertSame( $this->branded(), $this->stored() );
	}

	public function test_a_template_wordpress_parses_differently_is_refused(): void {
		$id      = $this->branded_template();
		$content = str_replace( 'Old heading', 'New heading', $this->branded() );
		$parser  = static function () {
			return get_class(
				new class() extends \WP_Block_Parser {
					public function parse( $document ) {
						// A block only the structure check sees: it serializes to nothing.
						return array_merge( parent::parse( $document ), array( array_merge( (array) $this->freeform( 'unseen' ), array( 'innerContent' => array() ) ) ) );
					}
				}
			);
		};
		add_filter( 'block_parser_class', $parser );
		$result = $this->run_ability( 'update-template', array( 'id' => $id, 'content' => $content ) );
		remove_filter( 'block_parser_class', $parser );
		$this->assertCode( 'site_switchboard_unsafe_markup', $result );
	}

	public function closers_read_two_ways(): array {
		return array(
			'a closer ending like a void one' => array( '<!-- wp:group --><!-- /wp:group /-->' ),
			'an opener WordPress does not see' => array( "<!--\x0Bwp:group --><!-- /wp:group -->" ),
			'an opener ending inside itself'  => array( '<!-- wp:group {"a":"-->"} --><!-- /wp:group -->' ),
		);
	}

	/**
	 * @dataProvider closers_read_two_ways
	 */
	public function test_a_block_edit_cannot_change_the_structure_of_a_post_unnoticed( string $html ): void {
		$content = "<!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->";
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => wp_slash( $content ) ) );
		$this->assertCode( 'site_switchboard_breaks_blocks', $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'path' => array( 0 ), 'block' => array( 'blockName' => null, 'innerHTML' => $html ) ) ) );
		$this->assertSame( $content, get_post( $id )->post_content );
	}

	public function test_nothing_can_be_slipped_into_a_script_left_open_across_blocks(): void {
		$open    = "<!-- wp:html -->\n<script>\n<!-- /wp:html -->";
		$close   = "<!-- wp:html -->\n</script>\n<!-- /wp:html -->";
		$id      = $this->branded_template( $open . "\n\n" . $close );
		$content = $open . "\n\n<!-- wp:html -->\nalert(document.cookie)\n<!-- /wp:html -->\n\n" . $close;
		$this->assertCode( 'site_switchboard_unsafe_markup', $this->run_ability( 'update-template', array( 'id' => $id, 'content' => $content ) ) );
	}

	public function test_a_title_edit_of_a_theme_file_copies_its_content_unchanged(): void {
		$before = $this->read();
		$this->limit_to_role();
		kses_init();
		$this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id(), 'title' => 'Posts' ) ) );
		$this->assertSame( $before['content'], $this->stored() );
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

	public function test_undo_without_raw_html_holds_to_the_checks_of_an_update(): void {
		$make = function ( string $slug ): \WP_Post {
			$this->assertOk( $this->approved( 'create-template', array( 'slug' => $slug, 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) ) );
			return get_posts( array( 'post_type' => 'wp_template', 'name' => $slug ) )[0];
		};
		$changes = array();
		foreach ( array(
			'page-title'  => array( 'post_title' => '<em>Brand</em>' ),
			'page-words'  => array( 'post_excerpt' => '<em>About</em>' ),
			'page-broken' => array( 'post_content' => "<!-- wp:group -->\n<p>Open</p>" ),
			'page-plain'  => array( 'post_title' => 'Before' ),
		) as $slug => $saved ) {
			wp_update_post( wp_slash( array( 'ID' => $make( $slug )->ID ) + $saved ) );
			$changes[ $slug ] = $this->assertOk( $this->approved( 'update-template', array( 'id' => $this->id( $slug ), 'title' => 'Plain', 'description' => 'Plain', 'content' => '<!-- wp:paragraph --><p>y</p><!-- /wp:paragraph -->' ) ) );
		}
		$this->limit_to_role();
		kses_init();

		$this->undo( $changes['page-plain'] );
		foreach ( array( 'page-title', 'page-words', 'page-broken' ) as $slug ) {
			$this->assertFalse( Journal::undo_change( (int) $changes[ $slug ]['change_id'] ), $slug );
			$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error(), $slug );
		}

		\RebelCode\SiteSwitchboard\Auth\RoleCeiling::deactivate();
		kses_remove_filters();
		foreach ( array( 'page-title', 'page-words', 'page-broken' ) as $slug ) {
			$this->undo( $changes[ $slug ] );
		}
	}

	public function test_undo_will_not_put_back_a_script_the_person_cannot_add(): void {
		$id     = $this->branded_template();
		$edited = str_replace( 'Old heading', 'New heading', $this->branded() );
		$this->undo( $this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'content' => $edited ) ) ) );
		$this->assertSame( $this->branded(), $this->stored() );

		$removed = str_replace( self::SCRIPT, '', $this->branded() );
		$result  = $this->assertOk( $this->approved( 'update-template', array( 'id' => $id, 'content' => $removed ) ) );
		$this->assertFalse( Journal::undo_change( (int) $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
		$this->assertSame( $removed, $this->stored() );

		\RebelCode\SiteSwitchboard\Auth\RoleCeiling::deactivate();
		$this->undo( $result );
		$this->assertSame( $this->branded(), $this->stored() );
	}

	public function test_the_card_names_every_template_that_shows_a_part(): void {
		$paragraph = '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->';
		$promo     = '<!-- wp:template-part {"style":{"spacing":{"padding":"0"}},"slug":"promo"} /-->';
		$make      = function ( string $slug, string $content, string $kind = 'template' ) {
			$this->assertOk( $this->approved( 'create-template', array( 'slug' => $slug, 'kind' => $kind, 'title' => ucfirst( $slug ), 'content' => $content ) ) );
		};
		$make( 'promo', $paragraph, 'template_part' );
		$make( 'wrap', $promo, 'template_part' );
		register_block_pattern( 'sswb/promo', array( 'title' => 'Promo', 'content' => $promo ) );
		$synced = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_content' => $promo ) );

		$make( 'page-nested', '<!-- wp:group --><div class="wp-block-group">' . $promo . '</div><!-- /wp:group -->' );
		$make( 'page-part', '<!-- wp:template-part {"slug":"wrap"} /-->' );
		$make( 'page-pattern', '<!-- wp:pattern {"slug":"sswb/promo"} /-->' );
		$make( 'page-synced', '<!-- wp:block {"ref":' . $synced . '} /-->' );
		$make( 'page-other', '<!-- wp:template-part {"slug":"promo-two"} /-->' );

		$asked = $this->preview_of( $this->run_ability( 'update-template', array( 'kind' => 'template_part', 'id' => $this->id( 'promo' ), 'title' => 'Offer' ) ) );
		unregister_block_pattern( 'sswb/promo' );
		foreach ( array( 'Page-nested', 'Page-part', 'Page-pattern', 'Page-synced' ) as $title ) {
			$this->assertStringContainsString( $title, $asked );
		}
		$this->assertStringNotContainsString( 'Page-other', $asked );
	}

	public function test_the_card_for_a_new_part_shows_its_description_and_area(): void {
		$refused = $this->run_ability( 'create-template', array( 'kind' => 'template_part', 'slug' => 'promo', 'area' => 'footer', 'description' => 'Spring offer', 'content' => '' ) );
		$this->preview_of( $refused );
		$card = $this->stored_preview( $refused );
		$this->assertContains( 'Footer', array_column( $card['facts'], 'value', 'label' ) );
		$this->assertStringContainsString( "=== description\n--- before (none)\n", $card['code'] );
		$this->assertStringContainsString( 'Spring offer', $card['code'] );

		$plain = $this->run_ability( 'create-template', array( 'slug' => 'page-plain', 'content' => '' ) );
		$this->preview_of( $plain );
		$card = $this->stored_preview( $plain );
		$this->assertArrayNotHasKey( 'Area', array_column( $card['facts'], 'value', 'label' ) );
		$this->assertStringNotContainsString( '=== description', $card['code'] );
	}
}
