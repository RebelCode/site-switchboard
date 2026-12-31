<?php

namespace RebelCode\SiteSwitchboard\Tests;

class Test_Post_Preview extends SiteBuildingTestCase {

	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->require_approval();
		$this->post = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Opening hours', 'post_content' => '<!-- wp:paragraph --><p>Old hours</p><!-- /wp:paragraph -->' ) );
		update_post_meta( $this->post, 'phone_line', 'Call Ann' );
		update_post_meta( $this->post, 'old_note', 'Gone soon' );
	}

	/**
	 * What the Approvals screen gets for a call that waits.
	 */
	private function card( string $name, array $input ): array {
		$asked = $this->run_ability( $name, array( 'post_id' => $this->post ) + $input );
		$this->assertStringContainsString( 'Title: Opening hours (#' . $this->post . ')', $this->preview_of( $asked ) );
		return $this->stored_preview( $asked );
	}

	public function test_a_block_change_shows_the_content_before_and_after(): void {
		$card = $this->card( 'update-post-blocks', array( 'path' => array( 0 ), 'block' => array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>New hours</p>' ) ) );
		$this->assertSame( 'Change the blocks of a post', $card['title'] );
		$this->assertSame( array( 'Opening hours (#' . $this->post . ')', 'Page', 'Published' ), array_column( $card['facts'], 'value' ) );
		$this->assertSame( "=== content\n--- before\n  <!-- wp:paragraph --><p>Old hours</p><!-- /wp:paragraph -->\n+++ after\n  <!-- wp:paragraph --><p>New hours</p><!-- /wp:paragraph -->\n", $card['code'] );
	}

	public function test_a_field_change_shows_each_field_before_and_after(): void {
		$card = $this->card( 'update-post-meta', array( 'meta' => array( 'phone_line' => 'Call Bob', 'old_note' => null, 'new_note' => 'Fresh' ) ) );
		$this->assertSame( 'Change the custom fields of a post', $card['title'] );
		foreach ( array(
			"=== phone_line\n--- before\n  Call Ann\n+++ after\n  Call Bob\n",
			"=== old_note\n--- before\n  Gone soon\n+++ after (none)\n",
			"=== new_note\n--- before (none)\n+++ after\n  Fresh\n",
		) as $section ) {
			$this->assertStringContainsString( $section, $card['code'] );
		}
	}

	public function test_a_list_field_shows_the_list_it_becomes(): void {
		update_post_meta( $this->post, 'days', array( 'Mon', 'Tue' ) );
		$code = $this->card( 'update-post-meta', array( 'meta_changes' => array( 'days' => array( 'add' => array( 'Wed' ) ) ) ) )['code'];
		$this->assertStringContainsString( "--- before\n  [\n      \"Mon\",\n      \"Tue\"\n  ]\n+++ after\n  [\n      \"Mon\",\n      \"Tue\",\n      \"Wed\"\n  ]\n", $code );
	}

	public function test_a_secret_inside_a_field_is_not_on_the_card(): void {
		update_post_meta( $this->post, 'service', array( 'name' => 'Maps' ) );
		$code = $this->card( 'update-post-meta', array( 'meta' => array( 'service' => array( 'name' => 'Mail', 'api_key' => 'plain words' ) ) ) )['code'];
		$this->assertStringContainsString( '"name": "Mail"', $code );
		$this->assertStringNotContainsString( 'plain words', $code );
	}

	public function test_a_restore_that_changes_a_secret_says_so(): void {
		register_post_meta( 'page', 'service', array( 'type' => 'object', 'single' => true, 'revisions_enabled' => true ) );
		$service = static function ( string $key, string $name = 'Maps' ): array {
			return array( 'name' => $name, 'account' => array( 'api_key' => $key ) );
		};
		update_post_meta( $this->post, 'service', $service( 'first words' ) );
		wp_update_post( array( 'ID' => $this->post, 'post_title' => 'Opening hours', 'post_content' => 'New hours' ) );
		$revision = array_values( wp_get_post_revisions( $this->post ) )[0]->ID;
		$this->assertSame( $service( 'first words' ), get_metadata( 'post', $revision, 'service', true ), 'control: the revision holds the field' );
		$same = $this->card( 'restore-revision', array( 'revision_id' => $revision ) );
		$this->assertSame( '', $same['code'], 'control: nothing differs yet' );
		$this->assertContains( 'The same as the post has now.', array_column( $same['facts'], 'value' ) );

		update_post_meta( $this->post, 'service', $service( 'second words' ) );
		$card = $this->card( 'restore-revision', array( 'revision_id' => $revision ) );
		$this->assertStringContainsString( '=== service', $card['code'] );
		$this->assertSame( 1, substr_count( $card['code'], 'Changes in a part that is hidden here' ) );
		$this->assertStringNotContainsString( ' words', $card['code'] );
		$this->assertNotContains( 'The same as the post has now.', array_column( $card['facts'], 'value' ) );

		foreach ( array( 'second words' => 1, 'first words' => 0 ) as $key => $notes ) {
			update_post_meta( $this->post, 'service', $service( $key, 'Mail' ) );
			$code = $this->card( 'restore-revision', array( 'revision_id' => $revision ) )['code'];
			$this->assertStringContainsString( '"name": "Mail"', $code );
			$this->assertSame( $notes, substr_count( $code, 'Changes in a part that is hidden here' ), 'next to a change that shows, with ' . $key );
		}

		delete_post_meta( $this->post, 'service' );
		$code = $this->card( 'restore-revision', array( 'revision_id' => $revision ) )['code'];
		$this->assertStringContainsString( "=== service\n--- before (none)\n+++ after\n", $code );
		$this->assertStringNotContainsString( ' words', $code );
	}

	public function test_trashing_names_the_post_and_its_status(): void {
		$card = $this->card( 'trash-post', array() );
		$this->assertSame( 'Move a post to the Trash', $card['title'] );
		$this->assertSame( "=== status\n--- before\n  Published\n+++ after\n  Trash\n", $card['code'] );
	}

	public function test_the_old_text_is_for_the_person_approving_only(): void {
		wp_update_post( array( 'ID' => $this->post, 'post_title' => 'Ask ann@example.org' ) );
		$asked = $this->run_ability( 'trash-post', array( 'post_id' => $this->post ) );
		$this->preview_of( $asked );
		$this->assertOnlyTheCardShows( array( 'ann@example.org' ), $asked );
		$asked = $this->run_ability( 'update-post-meta', array( 'post_id' => $this->post, 'meta' => array( 'phone_line' => 'Call Bob' ) ) );
		$this->assertStringNotContainsString( 'Call Ann', $this->preview_of( $asked ) );
	}

	public function test_a_synced_pattern_keeps_its_own_card_and_gets_one_for_fields(): void {
		$this->post = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_title' => 'Opening hours', 'post_content' => '' ) );
		$asked      = $this->run_ability( 'trash-post', array( 'post_id' => $this->post ) );
		$this->preview_of( $asked );
		$this->assertSame( 'Move the synced pattern "Opening hours" to the Trash', $this->stored_preview( $asked )['title'], 'control' );
		$this->assertStringContainsString( 'Fresh', $this->card( 'update-post-meta', array( 'meta' => array( 'new_note' => 'Fresh' ) ) )['code'] );
	}
}
