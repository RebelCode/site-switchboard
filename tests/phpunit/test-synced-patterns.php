<?php

namespace RebelCode\SiteSwitchboard\Tests;

class Test_Synced_Patterns extends SiteBuildingTestCase {

	private function pattern( string $status = 'publish' ): int {
		return self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_status' => $status, 'post_title' => 'Offer', 'post_content' => '<!-- wp:paragraph --><p>Old offer</p><!-- /wp:paragraph -->' ) );
	}

	private function insert( int $pattern, int $times ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . $pattern . '} /-->' ) );
		}
	}

	public function test_the_post_tools_list_read_and_create_patterns(): void {
		$id   = $this->pattern();
		$list = $this->assertOk( $this->run_ability( 'list-posts', array( 'post_type' => 'wp_block' ) ) );
		$this->assertContains( $id, array_column( $list['items'], 'id' ) );
		$this->assertStringContainsString( 'Old offer', $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) )['content'] );
		$made = $this->assertOk( $this->run_ability( 'create-post', array( 'post_type' => 'wp_block', 'title' => 'New', 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) ) );
		$this->assertSame( 'wp_block', get_post_type( $made['id'] ) );
		$this->undo( $made );
	}

	public function test_editing_a_used_pattern_waits_says_how_many_use_it_and_undoes(): void {
		$id = $this->pattern();
		$this->insert( $id, 3 );
		// A longer ID that starts with the same digits is another pattern.
		self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . $id . '1} /-->' ) );
		$this->require_approval();
		$input = array( 'post_id' => $id, 'content' => '<!-- wp:paragraph --><p>New offer</p><!-- /wp:paragraph -->' );
		$asked = $this->preview_of( $this->run_ability( 'update-post', $input ) );
		$this->assertStringContainsString( '3 posts, pages or templates', $asked );
		$result = $this->assertOk( $this->approved_again( 'update-post', $input ) );
		$this->assertStringContainsString( 'New offer', get_post( $id )->post_content );
		$this->undo( $result );
		$this->assertStringContainsString( 'Old offer', get_post( $id )->post_content );
	}

	/**
	 * The preview stored on the approval, which is what the Approvals screen shows.
	 */
	private function card( $refused ): array {
		$this->preview_of( $refused );
		return $this->stored_preview( $refused );
	}

	public function test_the_card_shows_what_each_tool_changes(): void {
		$id = $this->pattern();
		$this->insert( $id, 2 );
		$this->require_approval();
		$before = "=== content\n--- before\n  <!-- wp:paragraph --><p>Old offer</p><!-- /wp:paragraph -->\n+++ after\n  ";

		$card = $this->card( $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => "<!-- wp:paragraph -->\n<p>New offer</p>\n<!-- /wp:paragraph -->", 'title' => 'Deal' ) ) );
		$this->assertStringContainsString( "=== title\n--- before\n  Offer\n+++ after\n  Deal\n", $card['code'] );
		$this->assertStringContainsString( $before . "<!-- wp:paragraph -->\n  <p>New offer</p>\n  <!-- /wp:paragraph -->\n", $card['code'] );

		$card = $this->card( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'Old', 'replace' => 'Big' ) ) );
		$this->assertStringContainsString( $before . '<!-- wp:paragraph --><p>Big offer</p>', $card['code'] );

		$card = $this->card( $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'path' => array( 0 ), 'block' => array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>Block offer</p>' ) ) ) );
		$this->assertStringContainsString( '<p>Block offer</p>', $card['code'] );

		$card = $this->card( $this->run_ability( 'trash-post', array( 'post_id' => $id ) ) );
		$this->assertSame( 'Move the synced pattern "Offer" to the Trash', $card['title'] );
		$this->assertSame( '', $card['code'] );
		$this->assertStringContainsString( '2 posts, pages or templates', $card['facts'][0]['value'] );
	}

	private function approved_again( string $name, array $input ) {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ) . " SET status = 'approved' WHERE status = 'pending'" );
		return $this->run_ability( $name, $input );
	}

	/**
	 * A connection that may edit live content without asking.
	 */
	private function connect_without_published_edit_approval(): void {
		\RebelCode\SiteSwitchboard\Profiles\Profiles::activate( array_merge( \RebelCode\SiteSwitchboard\Profiles\Profiles::legacy( 'administrator' ), array( 'approve_published_edits' => false ) ) );
		\RebelCode\SiteSwitchboard\Safety\Context::set( new \RebelCode\SiteSwitchboard\Safety\Context( 'agent-session', 'app-password', $this->admin_id, 'cred-a' ) );
	}

	public function test_a_reference_is_counted_however_its_block_comment_is_written(): void {
		$id = $this->pattern();
		foreach ( array( '{"overrides":{},"ref":' . $id . '}', ' { "ref" : ' . $id . ' }', '{"metadata":{"name":"x"}, "ref":' . $id . '}' ) as $attrs ) {
			self::factory()->post->create( array( 'post_content' => '<!-- wp:group --><div class="wp-block-group"><!--  wp:block ' . $attrs . ' /--></div><!-- /wp:group -->' ) );
		}
		self::factory()->post->create( array( 'post_content' => '<!-- wp:navigation {"ref":' . $id . '} /-->' ) );
		self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . $id . '1} /-->' ) );
		$this->connect_without_published_edit_approval();
		$this->assertStringContainsString( 'References found: 3 posts, pages or templates', $this->preview_of( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) ) ) );
	}

	public function test_a_published_pattern_with_no_references_found_still_waits(): void {
		$id = $this->pattern();
		$this->connect_without_published_edit_approval();
		$asked = $this->preview_of( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) ) );
		$this->assertStringContainsString( 'none in posts, pages or templates', strtolower( $asked ) );
		$this->assertStringContainsString( 'Widgets and theme files are not checked', $asked );
		$this->assertSame( 'Offer', get_post( $id )->post_title );
		$this->preview_of( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'Old', 'replace' => 'Big' ) ) );
		$this->preview_of( $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'path' => array( 0 ), 'block' => array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>b</p>' ) ) ) );
	}

	public function test_other_edit_tools_wait_too_and_a_draft_does_not(): void {
		$used = $this->pattern();
		$this->insert( $used, 1 );
		$draft = $this->pattern( 'draft' );
		$this->connect_without_published_edit_approval();
		$this->assertStringContainsString( '1 post, page or template', $this->preview_of( $this->run_ability( 'replace-in-post', array( 'post_id' => $used, 'find' => 'Old', 'replace' => 'Big' ) ) ) );
		$this->preview_of( $this->run_ability( 'update-post-blocks', array( 'post_id' => $used, 'path' => array( 0 ), 'block' => array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>b</p>' ) ) ) );
		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $draft, 'title' => 'Renamed' ) ) );
	}

	public function test_every_published_pattern_waits_however_it_is_referenced(): void {
		$alone = $this->pattern();
		$long  = $this->pattern();
		$key   = $this->pattern();
		$draft = $this->pattern( 'draft' );
		foreach ( array( $alone, $long, $key, $draft ) as $id ) {
			update_post_meta( $id, 'wp_pattern_sync_status', 'unsynced' );
		}
		self::factory()->post->create( array( 'post_content' => '<!-- wp:core/block {"ref":' . $long . '} /-->' ) );
		// "ref" with its middle letter written as a JSON escape.
		self::factory()->post->create( array( 'post_content' => wp_slash( '<!-- wp:block {"r' . chr( 92 ) . 'u0065f":' . $key . '} /-->' ) ) );
		$this->connect_without_published_edit_approval();
		foreach ( array( $alone => 'None in posts', $long => '1 post, page or template', $key => '1 post, page or template' ) as $id => $found ) {
			$card = $this->card( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) ) );
			$this->assertStringStartsWith( $found, $card['facts'][0]['value'] );
		}
		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $draft, 'title' => 'Renamed' ) ) );
	}

	public function test_the_card_does_not_say_unused_when_content_could_not_be_read(): void {
		$id = $this->pattern();
		$this->insert( $id, 1 );
		$this->connect_without_published_edit_approval();
		// A parser that gives up the way the core one does, leaving the pattern engine's error behind.
		$parser = static function () {
			return get_class(
				new class() extends \WP_Block_Parser {
					public function parse( $document ) {
						preg_match( '/./u', chr( 255 ) );
						return array();
					}
				}
			);
		};
		add_filter( 'block_parser_class', $parser );
		$refused = $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) );
		remove_filter( 'block_parser_class', $parser );
		$this->assertStringStartsWith( 'Not known', $this->card( $refused )['facts'][0]['value'] );
	}

	public function test_an_unsynced_pattern_that_is_referenced_waits(): void {
		$in_post = $this->pattern();
		$this->insert( $in_post, 1 );
		$in_widget = $this->pattern();
		update_option( 'widget_block', array( 2 => array( 'content' => '<!-- wp:block {"ref":' . $in_widget . '} /-->' ) ) );
		foreach ( array( $in_post, $in_widget ) as $id ) {
			update_post_meta( $id, 'wp_pattern_sync_status', 'unsynced' );
		}
		$this->connect_without_published_edit_approval();
		foreach ( array( $in_post, $in_widget ) as $id ) {
			$card = $this->card( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) ) );
			$this->assertSame( 'Change the pattern "Offer"', $card['title'] );
			$this->assertSame( 'Every place that references it, as soon as the change is made.', $card['facts'][1]['value'] );
			$this->assertSame( 'Offer', get_post( $id )->post_title );
		}
	}
}
