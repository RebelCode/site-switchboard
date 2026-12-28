<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Abilities_Content extends AbilitiesTestCase {

	public function test_list_posts_compact_fields_paging_and_denial(): void {
		self::factory()->post->create_many( 3, array( 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'About page' ) );

		$result = $this->assertOk( $this->run_ability( 'list-posts', array( 'limit' => 2 ) ) );
		$this->assertCount( 2, $result['items'] );
		$this->assertSame( 3, $result['total'] );
		$this->assertSame( 2, $result['pages'] );
		$this->assertSame( array( 'id', 'title', 'status', 'date', 'link' ), array_keys( $result['items'][0] ) );

		$slim = $this->assertOk( $this->run_ability( 'list-posts', array( 'fields' => array( 'id', 'slug' ), 'limit' => 1 ) ) );
		$this->assertSame( array( 'id', 'slug' ), array_keys( $slim['items'][0] ) );

		$pages = $this->assertOk( $this->run_ability( 'list-posts', array( 'post_type' => 'page' ) ) );
		$this->assertSame( 'About page', $pages['items'][0]['title'] );

		$this->assertDeniedFor( 'subscriber', 'list-posts' );
		$this->assertWPError( $this->run_ability( 'list-posts', array( 'limit' => 500 ) ) );
	}

	public function test_get_post(): void {
		$id = self::factory()->post->create( array( 'post_title' => 'Hello', 'post_content' => 'Body text' ) );
		update_post_meta( $id, 'color', 'red' );
		update_post_meta( $id, '_hidden', 'x' );

		$result = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );
		$this->assertSame( 'Body text', $result['content'] );

		$meta = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id, 'fields' => array( 'meta' ) ) ) );
		$this->assertSame( 'red', $meta['meta']->color );
		$this->assertFalse( isset( $meta['meta']->_hidden ) );

		$this->assertWPError( $this->run_ability( 'get-post', array( 'post_id' => 999999 ) ) );
		$this->assertDeniedFor( 'subscriber', 'get-post', array( 'post_id' => $id ) );
	}

	public function test_create_post_is_a_draft_by_default_and_undo_trashes_it(): void {
		$cat    = self::factory()->category->create();
		$result = $this->assertOk(
			$this->run_ability(
				'create-post',
				array(
					'title' => 'New',
					'meta'  => array( 'k' => 'v' ),
					'terms' => array( 'category' => array( $cat ) ),
				)
			)
		);
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'v', get_post_meta( $result['id'], 'k', true ) );
		$this->assertContains( $cat, wp_get_object_terms( $result['id'], 'category', array( 'fields' => 'ids' ) ) );

		$row = $this->assertJournaled( $result, 'post', 'create-post' );
		$this->assertNull( json_decode( $row['before'], true ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'trash', get_post_status( $result['id'] ) );
	}

	public function test_create_page_via_post_type(): void {
		$result = $this->assertOk( $this->run_ability( 'create-post', array( 'title' => 'Pg', 'post_type' => 'page' ) ) );
		$this->assertSame( 'page', get_post_type( $result['id'] ) );
		$this->assertWPError( $this->run_ability( 'create-post', array( 'title' => 'x', 'post_type' => 'nav_menu_item' ) ) );
	}

	public function test_publishing_is_destructive_and_needs_approval(): void {
		$this->require_approval();
		$draft = $this->run_ability( 'create-post', array( 'title' => 'Draft ok' ) );
		$this->assertOk( $draft );

		$blocked = $this->run_ability( 'create-post', array( 'title' => 'Live', 'status' => 'publish' ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( 0, $this->count_rows( 'changes', "ability = 'site-switchboard/create-post' AND object_id <> '{$draft['id']}'" ) );
		$this->assertTrue( wp_get_ability( 'site-switchboard/create-post' )->get_meta()['annotations']['destructive'] );
	}

	public function test_create_post_denied(): void {
		$this->assertDeniedFor( 'subscriber', 'create-post', array( 'title' => 'x' ) );
		$this->assertDeniedFor( 'contributor', 'create-post', array( 'title' => 'x', 'status' => 'publish' ) );
	}

	public function test_update_post_meta_and_terms_undo(): void {
		$id  = self::factory()->post->create( array( 'post_title' => 'T' ) );
		$cat = self::factory()->category->create();
		update_post_meta( $id, 'keep', '1' );
		update_post_meta( $id, 'drop', '1' );

		$result = $this->assertOk(
			$this->run_ability(
				'update-post',
				array(
					'post_id' => $id,
					'meta'    => array( 'keep' => '2', 'drop' => null, 'added' => 'a' ),
					'terms'   => array( 'category' => array( $cat ) ),
				)
			)
		);
		$this->assertSame( '2', get_post_meta( $id, 'keep', true ) );
		$this->assertSame( '', get_post_meta( $id, 'drop', true ) );
		$this->assertContains( $cat, wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( '1', get_post_meta( $id, 'keep', true ) );
		$this->assertSame( '1', get_post_meta( $id, 'drop', true ) );
		$this->assertSame( '', get_post_meta( $id, 'added', true ) );
		$this->assertNotContains( $cat, wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post', array( 'post_id' => $id, 'meta' => array( '_edit_lock' => 'x' ) ) ) );
	}

	public function test_a_restored_post_is_a_draft_even_where_others_bring_its_status_back(): void {
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$ids = self::factory()->post->create_many( 2, array( 'post_status' => 'publish', 'post_type' => 'page' ) );
		array_map( 'wp_trash_post', $ids );
		$result = $this->assertOk( $this->run_ability( 'restore-post', array( 'post_id' => $ids[0] ) ) );
		$this->assertSame( 'draft', get_post_status( $ids[0] ) );
		$this->assertSame( 'draft', $result['status'] ?? $result['post']['status'] ?? null );
		wp_untrash_post( $ids[1] );
		$this->assertSame( 'publish', get_post_status( $ids[1] ), 'a person restoring one is not affected' );
	}

	public function test_trash_and_restore_post_with_undo(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Live' ) );

		$trashed = $this->assertOk( $this->run_ability( 'trash-post', array( 'post_id' => $id ) ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertJournaled( $trashed, 'post', 'trash-post' );
		$this->assertTrue( Journal::undo_change( $trashed['change_id'] ) );
		$this->assertSame( 'publish', get_post_status( $id ) );

		$this->assertOk( $this->run_ability( 'trash-post', array( 'post_id' => $id ) ) );
		$restored = $this->assertOk( $this->run_ability( 'restore-post', array( 'post_id' => $id ) ) );
		$this->assertNotSame( 'trash', get_post_status( $id ) );
		$this->assertJournaled( $restored, 'post', 'restore-post' );
		$this->assertTrue( Journal::undo_change( $restored['change_id'] ) );
		$this->assertSame( 'trash', get_post_status( $id ) );

		$this->assertWPError( $this->run_ability( 'restore-post', array( 'post_id' => self::factory()->post->create() ) ) );
	}

	public function test_trash_works_for_pages_and_checks_post_type(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertWPError( $this->run_ability( 'trash-post', array( 'post_id' => $page, 'post_type' => 'post' ) ) );
		$this->assertOk( $this->run_ability( 'trash-post', array( 'post_id' => $page, 'post_type' => 'page' ) ) );
		$this->assertSame( 'trash', get_post_status( $page ) );
	}

	public function test_trash_needs_approval_and_permission(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->require_approval();
		$blocked = $this->run_ability( 'trash-post', array( 'post_id' => $id ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $id ) );

		$this->assertDeniedFor( 'subscriber', 'trash-post', array( 'post_id' => $id ) );
		$this->assertDeniedFor( 'subscriber', 'restore-post', array( 'post_id' => $id ) );
		$this->assertTrue( wp_get_ability( 'site-switchboard/trash-post' )->get_meta()['annotations']['destructive'] );
	}

	public function test_terms_list_create_update_undo(): void {
		self::factory()->category->create( array( 'name' => 'Alpha' ) );

		$list = $this->assertOk( $this->run_ability( 'list-terms', array( 'taxonomy' => 'category', 'search' => 'Alpha' ) ) );
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( array( 'id', 'name', 'slug', 'taxonomy', 'count' ), array_keys( $list['items'][0] ) );

		$created = $this->assertOk( $this->run_ability( 'create-term', array( 'taxonomy' => 'category', 'name' => 'Beta' ) ) );
		$this->assertTrue( term_exists( 'Beta', 'category' ) > 0 );
		$this->assertJournaled( $created, 'term', 'create-term' );
		$this->assertTrue( Journal::undo_change( $created['change_id'] ) );
		$this->assertEmpty( term_exists( 'Beta', 'category' ) );

		$tag     = self::factory()->tag->create( array( 'name' => 'Old', 'slug' => 'old', 'description' => 'Old description' ) );
		$updated = $this->assertOk( $this->run_ability( 'update-term', array( 'term_id' => $tag, 'taxonomy' => 'post_tag', 'name' => 'New', 'description' => 'd' ) ) );
		$this->assertSame( 'New', get_term( $tag )->name );
		$this->assertJournaled( $updated, 'term', 'update-term' );
		$this->assertTrue( Journal::undo_change( $updated['change_id'] ) );
		$this->assertSame( 'Old', get_term( $tag )->name );
		$this->assertSame( 'Old description', get_term( $tag )->description );
	}

	public function test_terms_denied(): void {
		$tag = self::factory()->tag->create();
		$this->assertDeniedFor( 'subscriber', 'list-terms', array( 'taxonomy' => 'category' ) );
		$this->assertDeniedFor( 'subscriber', 'create-term', array( 'taxonomy' => 'category', 'name' => 'x' ) );
		$this->assertDeniedFor( 'author', 'update-term', array( 'term_id' => $tag, 'taxonomy' => 'post_tag', 'name' => 'x' ) );
		$this->assertWPError( $this->run_ability( 'list-terms', array( 'taxonomy' => 'nope' ) ) );
	}

	private function menu_with_item(): array {
		require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
		$menu = wp_create_nav_menu( 'Main' );
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => 'Home',
				'menu-item-url'    => 'https://example.com/',
				'menu-item-type'   => 'custom',
				'menu-item-status' => 'publish',
			)
		);
		return array( $menu, $item );
	}

	public function test_list_menus_and_denial(): void {
		list( $menu, $item ) = $this->menu_with_item();
		$result = $this->assertOk( $this->run_ability( 'list-menus' ) );
		$this->assertSame( 'Main', $result['items'][0]['name'] );
		$this->assertSame( $item, $result['items'][0]['items'][0]['id'] );
		$this->assertDeniedFor( 'editor', 'list-menus' );
	}

	public function test_add_menu_item_undo(): void {
		list( $menu ) = $this->menu_with_item();
		$page         = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Contact' ) );

		$custom = $this->assertOk( $this->run_ability( 'add-menu-item', array( 'menu_id' => $menu, 'title' => 'Blog', 'url' => 'https://example.com/blog' ) ) );
		$linked = $this->assertOk( $this->run_ability( 'add-menu-item', array( 'menu_id' => $menu, 'object' => 'page', 'object_id' => $page ) ) );
		$this->assertCount( 3, wp_get_nav_menu_items( $menu ) );
		$this->assertJournaled( $custom, 'menu_item', 'add-menu-item' );

		$this->assertTrue( Journal::undo_change( $custom['change_id'] ) );
		$this->assertTrue( Journal::undo_change( $linked['change_id'] ) );
		$this->assertCount( 1, wp_get_nav_menu_items( $menu ) );
		$this->assertWPError( $this->run_ability( 'add-menu-item', array( 'menu_id' => $menu ) ) );
		$this->assertDeniedFor( 'editor', 'add-menu-item', array( 'menu_id' => $menu, 'url' => 'https://x.test' ) );
	}

	public function test_update_menu_item_undo(): void {
		list( , $item ) = $this->menu_with_item();
		$result = $this->assertOk( $this->run_ability( 'update-menu-item', array( 'menu_item_id' => $item, 'title' => 'Start', 'url' => 'https://example.com/start' ) ) );
		$this->assertSame( 'Start', get_post( $item )->post_title );
		$this->assertSame( 'https://example.com/start', get_post_meta( $item, '_menu_item_url', true ) );
		$this->assertJournaled( $result, 'menu_item', 'update-menu-item' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'Home', get_post( $item )->post_title );
		$this->assertSame( 'https://example.com/', get_post_meta( $item, '_menu_item_url', true ) );
		$this->assertDeniedFor( 'editor', 'update-menu-item', array( 'menu_item_id' => $item, 'title' => 'x' ) );
	}

	public function test_delete_menu_item_undo_restores_item_in_its_menu(): void {
		list( $menu, $item ) = $this->menu_with_item();

		$this->require_approval();
		$blocked = $this->run_ability( 'delete-menu-item', array( 'menu_item_id' => $item ) );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertNotNull( get_post( $item ) );
		$this->trust_all();

		$result = $this->assertOk( $this->run_ability( 'delete-menu-item', array( 'menu_item_id' => $item ) ) );
		$this->assertNull( get_post( $item ) );
		$this->assertJournaled( $result, 'menu_item', 'delete-menu-item' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$items = wp_get_nav_menu_items( $menu );
		$this->assertCount( 1, $items );
		$this->assertSame( $item, $items[0]->ID );
		$this->assertSame( 'Home', $items[0]->title );
		$this->assertDeniedFor( 'editor', 'delete-menu-item', array( 'menu_item_id' => $item ) );
	}

	public function test_comments_list_and_denial(): void {
		$post = self::factory()->post->create();
		self::factory()->comment->create_many( 2, array( 'comment_post_ID' => $post, 'comment_approved' => '1' ) );
		self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => '0', 'comment_author_email' => 'a@example.com' ) );

		$all = $this->assertOk( $this->run_ability( 'list-comments' ) );
		$this->assertSame( 3, $all['total'] );
		$held = $this->assertOk( $this->run_ability( 'list-comments', array( 'status' => 'hold', 'fields' => array( 'id', 'status', 'author_email' ) ) ) );
		$this->assertSame( 'hold', $held['items'][0]['status'] );
		$this->assertSame( 'a***@e***.com', $held['items'][0]['author_email'] );
		$this->assertDeniedFor( 'subscriber', 'list-comments' );
	}

	public function test_moderate_comment_undo_for_each_action(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => '1' ) );

		foreach ( array( 'hold' => '0', 'spam' => 'spam', 'trash' => 'trash' ) as $action => $stored ) {
			$result = $this->assertOk( $this->run_ability( 'moderate-comment', array( 'comment_id' => $comment, 'action' => $action ) ) );
			$this->assertSame( $stored, get_comment( $comment )->comment_approved, $action );
			$this->assertJournaled( $result, 'comment', 'moderate-comment' );
			$this->assertTrue( Journal::undo_change( $result['change_id'] ), $action );
			$this->assertSame( '1', get_comment( $comment )->comment_approved, 'undo ' . $action );
		}

		$changes  = $this->count_rows( 'changes' );
		$approved = $this->assertOk( $this->run_ability( 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'approve' ) ) );
		$this->assertSame( 'approve', $approved['status'] );
		$this->assertNull( $approved['change_id'], 'approving an approved comment changes nothing' );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );
	}

	public function test_moderate_spam_needs_approval_and_denial(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => '1' ) );

		$this->require_approval();
		$blocked = $this->run_ability( 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'spam' ) );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( '1', get_comment( $comment )->comment_approved );
		$this->assertOk( $this->run_ability( 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'hold' ) ) );

		$this->assertDeniedFor( 'subscriber', 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'approve' ) );
		$this->assertTrue( wp_get_ability( 'site-switchboard/moderate-comment' )->get_meta()['annotations']['destructive'] );
	}

	public function test_update_comment_edits_content_author_and_status_with_undo(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_approved'     => '1',
				'comment_content'      => 'Original text',
				'comment_author'       => 'Old Name',
				'comment_author_url'   => 'https://old.example.com',
				'comment_author_email' => 'keep@example.com',
			)
		);

		$result = $this->assertOk(
			$this->run_ability(
				'update-comment',
				array(
					'comment_id' => $comment,
					'content'    => 'Fixed text',
					'author'     => 'New Name',
					'author_url' => 'https://new.example.com',
					'status'     => 'hold',
				)
			)
		);
		$fresh = get_comment( $comment );
		$this->assertSame( 'Fixed text', $fresh->comment_content );
		$this->assertSame( 'New Name', $fresh->comment_author );
		$this->assertSame( 'https://new.example.com', $fresh->comment_author_url );
		$this->assertSame( '0', $fresh->comment_approved );
		$this->assertSame( 'keep@example.com', $fresh->comment_author_email, 'fields that were not passed stay' );
		$this->assertJournaled( $result, 'comment', 'update-comment' );
		$this->assertEqualSets( array( 'comment_content', 'comment_author', 'comment_author_url', 'comment_approved' ), $result['changed_fields'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$back = get_comment( $comment );
		$this->assertSame( 'Original text', $back->comment_content );
		$this->assertSame( 'Old Name', $back->comment_author );
		$this->assertSame( 'https://old.example.com', $back->comment_author_url );
		$this->assertSame( '1', $back->comment_approved );
	}

	public function test_update_comment_expected_version_and_input_checks(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_content' => 'One' ) );
		$version = $this->assertOk( $this->run_ability( 'list-comments', array( 'fields' => array( 'id', 'version' ) ) ) )['items'][0]['version'];

		wp_update_comment( array( 'comment_ID' => $comment, 'comment_content' => 'Changed meanwhile' ) );
		$stale = $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'content' => 'Mine', 'expected' => $version ) );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
		$this->assertSame( 'Changed meanwhile', get_comment( $comment )->comment_content );

		$this->assertWPError( $this->run_ability( 'update-comment', array( 'comment_id' => $comment ) ), 'nothing to change' );
		$this->assertWPError( $this->run_ability( 'update-comment', array( 'comment_id' => 999999, 'content' => 'x' ) ) );
		$this->assertWPError( $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'content' => 'x', 'author_email' => 'a@b.example' ) ), 'email is not editable' );
	}

	public function test_update_comment_is_denied_to_users_who_cannot_edit_it_and_spam_needs_approval(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => '1', 'comment_content' => 'Stay' ) );

		$this->require_approval();
		$edit = $this->assertOk( $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'content' => 'Edited' ) ) );
		$this->assertSame( 'Edited', get_comment( $comment )->comment_content, 'an edit alone does not wait' );
		$this->assertNotNull( $edit['change_id'] );

		$blocked = $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'status' => 'spam' ) );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( '1', get_comment( $comment )->comment_approved );

		$this->assertDeniedFor( 'subscriber', 'update-comment', array( 'comment_id' => $comment, 'content' => 'Nope' ) );
		$this->assertSame( 'Edited', get_comment( $comment )->comment_content );
	}

	public function test_undoing_a_moderation_is_refused_after_a_later_text_edit(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => '1', 'comment_content' => 'Text' ) );
		$mod     = $this->assertOk( $this->run_ability( 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'hold' ) ) );
		wp_update_comment( array( 'comment_ID' => $comment, 'comment_content' => 'Edited by a human' ) );

		$this->assertFalse( Journal::undo_change( $mod['change_id'] ), 'the comment changed after this action' );
		$this->assertSame( '0', get_comment( $comment )->comment_approved );
	}

	public function test_search_across_post_types(): void {
		self::factory()->post->create( array( 'post_title' => 'Zebra crossing', 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_title' => 'Zebra page', 'post_type' => 'page', 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_title' => 'Giraffe' ) );

		$result = $this->assertOk( $this->run_ability( 'search', array( 'query' => 'Zebra' ) ) );
		$this->assertSame( 2, $result['total'] );
		$this->assertEqualSets( array( 'post', 'page' ), wp_list_pluck( $result['items'], 'type' ) );

		$pages = $this->assertOk( $this->run_ability( 'search', array( 'query' => 'Zebra', 'post_types' => array( 'page' ) ) ) );
		$this->assertSame( 1, $pages['total'] );
		$this->assertDeniedFor( 'subscriber', 'search', array( 'query' => 'Zebra' ) );
	}

	public function test_private_and_future_need_publish_rights_and_approval(): void {
		$this->assertDeniedFor( 'contributor', 'create-post', array( 'title' => 'x', 'status' => 'private' ) );

		$contributor = $this->as_role( 'contributor' );
		$own         = self::factory()->post->create( array( 'post_author' => $contributor, 'post_status' => 'draft' ) );
		$result      = $this->run_ability( 'update-post', array( 'post_id' => $own, 'status' => 'private' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'draft', get_post_status( $own ) );

		wp_set_current_user( $this->admin_id );
		$this->require_approval();
		$created = $this->run_ability( 'create-post', array( 'title' => 'p', 'status' => 'private' ) );
		$this->assertSame( 'site_switchboard_approval_required', $created->get_error_code() );
		$updated = $this->run_ability( 'update-post', array( 'post_id' => $own, 'status' => 'private' ) );
		$this->assertSame( 'site_switchboard_approval_required', $updated->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $own ) );
	}

	public function test_literal_replace_ignores_block_delimiter_comments(): void {
		$content = "<!-- wp:paragraph -->\n<p>A paragraph about a paragraph.</p>\n<!-- /wp:paragraph -->";
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );

		$dry = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'paragraph', 'replace' => 'text', 'dry_run' => true ) ) );
		$this->assertSame( 2, $dry['replaced'] );

		$this->assertWPError( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'paragraph', 'replace' => 'text', 'expected_count' => 4 ) ) );
		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'paragraph', 'replace' => 'text', 'expected_count' => 2 ) ) );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>A text about a text.</p>\n<!-- /wp:paragraph -->", get_post( $id )->post_content );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( $content, get_post( $id )->post_content );
	}

	public function test_literal_replace_keeps_comments_with_attributes_and_matches_case_insensitively(): void {
		$content = '<!-- wp:heading {"level":2,"className":"paragraph"} --><h2>Paragraph</h2><!-- /wp:heading --><!-- wp:acme/box /-->';
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );

		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'paragraph', 'replace' => 'Intro', 'case_sensitive' => false ) ) );
		$this->assertSame( 1, $result['replaced'] );
		$this->assertSame( '<!-- wp:heading {"level":2,"className":"paragraph"} --><h2>Intro</h2><!-- /wp:heading --><!-- wp:acme/box /-->', get_post( $id )->post_content );
	}

	public function test_a_find_that_contains_a_delimiter_targets_the_markup(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => "<!-- wp:paragraph -->\n<p>Text</p>\n<!-- /wp:paragraph -->" ) );

		$dry = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '<!-- wp:paragraph -->', 'replace' => '<!-- wp:paragraph {"className":"x"} -->' ) ) );
		$this->assertSame( 1, $dry['replaced'] );
		$this->assertStringContainsString( '{"className":"x"}', get_post( $id )->post_content );
	}

	public function test_regex_replace_can_still_target_block_markup(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => "<!-- wp:paragraph -->\n<p>Text</p>\n<!-- /wp:paragraph -->" ) );

		$dry = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '(<!-- wp:paragraph) -->', 'replace' => '$1 {"className":"x"} -->', 'regex' => true, 'dry_run' => true ) ) );
		$this->assertSame( 1, $dry['replaced'] );
		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '(<!-- wp:paragraph) -->', 'replace' => '$1 {"className":"x"} -->', 'regex' => true ) ) );
		$this->assertSame( "<!-- wp:paragraph {\"className\":\"x\"} -->\n<p>Text</p>\n<!-- /wp:paragraph -->", get_post( $id )->post_content );
	}

	public function test_literal_replace_skips_tags_attribute_values_and_entities(): void {
		$this->grant_network_power();
		$content = '<!-- wp:paragraph {"className":"review"} --><p class="review">A <a href="https://example.com/review/" title="Read the review">review</a> of R&amp;D tools, amp and more.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image {"alt":"review"} --><figure class="wp-block-image"><img src="https://example.com/review.png" alt="review"/></figure><!-- /wp:image -->';
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );

		$dry = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'review', 'replace' => 'test', 'dry_run' => true ) ) );
		$this->assertSame( 1, $dry['replaced'], 'only the link text is visible content' );

		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'review', 'replace' => 'test', 'expected_count' => 1 ) ) );
		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'amp', 'replace' => 'lamp', 'expected_count' => 1 ) ) );
		$this->assertSame( str_replace( array( '">review</a>', 'tools, amp and' ), array( '">test</a>', 'tools, lamp and' ), $content ), get_post( $id )->post_content );
		$this->assertSame( array( 'core/paragraph', 'core/image' ), array_values( array_filter( array_column( parse_blocks( get_post( $id )->post_content ), 'blockName' ) ) ) );
	}

	public function test_literal_replace_reaching_into_a_comment_or_tag_is_skipped_but_a_whole_entity_matches(): void {
		$content = "<!-- wp:paragraph -->\n<p>Tom &amp; Jerry <!--more--> more</p>\n<!-- /wp:paragraph -->";
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );

		$this->assertSame( 0, $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'p>Tom', 'replace' => 'x', 'dry_run' => true ) ) )['replaced'] );
		$this->assertSame( 1, $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'more', 'replace' => 'less', 'dry_run' => true ) ) )['replaced'] );
		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '&amp;', 'replace' => 'and', 'expected_count' => 1 ) ) );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>Tom and Jerry <!--more--> more</p>\n<!-- /wp:paragraph -->", get_post( $id )->post_content );
	}

	public function test_a_replacement_that_changes_the_block_structure_is_refused(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$content = "<!-- wp:paragraph -->\n<p>Text</p>\n<!-- /wp:paragraph -->";
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );
		$changes = $this->count_rows( 'changes' );

		$attempts = array(
			'text adds a block'       => array( 'find' => 'Text', 'replace' => 'Text<!-- wp:separator /-->' ),
			'markup find adds one'    => array( 'find' => '<p>Text</p>', 'replace' => '<p>Text</p><!-- wp:separator /-->' ),
			'regex renames the block' => array( 'find' => 'wp:paragraph', 'replace' => 'wp:heading', 'regex' => true ),
		);
		foreach ( $attempts as $label => $input ) {
			$result = $this->run_ability( 'replace-in-post', array_merge( array( 'post_id' => $id ), $input ) );
			$this->assertWPError( $result, $label );
			$this->assertSame( 'site_switchboard_breaks_blocks', $result->get_error_code(), $label );
		}
		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );

		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '<p>Text</p>', 'replace' => '<p><strong>Text</strong></p>' ) ) );
		$this->assertSame( "<!-- wp:paragraph -->\n<p><strong>Text</strong></p>\n<!-- /wp:paragraph -->", get_post( $id )->post_content );
	}

	public function test_replace_in_post_refuses_a_catastrophic_pattern_quickly(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$id = self::factory()->post->create( array( 'post_content' => str_repeat( 'a', 20 * 1024 ) ) );

		$start  = microtime( true );
		$result = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '(?:a|a){15}c|', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_unsafe_pattern', $result->get_error_code() );
		$this->assertSame( str_repeat( 'a', 20 * 1024 ), get_post( $id )->post_content );

		$refused = array(
			'(a|b)+'              => 'alternatives under a repeat',
			'((a|b)c)*'           => 'alternatives inside a repeated outer group',
			'(?:x|y){2}'          => 'alternatives under a counted repeat',
			'(ab){6}'             => 'a group repeated more than five times',
			'(ab){2,}'            => 'an open-ended counted repeat',
			'(ab){1,9}'           => 'a range above five',
			'a*'                  => 'matches empty text',
			'b|'                  => 'an empty alternative',
			str_repeat( 'a', 101 ) => 'longer than 100 characters',
		);
		foreach ( $refused as $pattern => $why ) {
			$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => (string) $pattern, 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
			$this->assertWPError( $out, $why );
			$this->assertSame( 'site_switchboard_unsafe_pattern', $out->get_error_code(), $why );
		}

		$ok = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '(aa){5}', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) ) );
		$this->assertGreaterThan( 0, $ok['replaced'], 'control: a group repeated five times still runs' );
		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '[|(]a', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) ) );
	}

	public function test_replace_in_post_refuses_a_pattern_that_multiplies_repeats(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$text = str_repeat( 'a', 20 * 1024 );
		$id   = self::factory()->post->create( array( 'post_content' => $text ) );

		$start  = microtime( true );
		$result = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '\w{0,30}\w{0,30}\w{0,30}\w{0,30}!|\w', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_unsafe_pattern', $result->get_error_code() );

		$refused = array(
			'\w{0,30}\w{0,30}!'  => 'ranges multiplying past 100 choices',
			'a?b?c?d?e?f?g?'     => 'seven optional parts',
			'\w+\s+\w+\s+\w+' => 'more than two open-ended repeats',
			'a{0,20}b{0,20}c*'   => 'wide and open-ended repeats',
			'\w+!|\w'           => 'a top-level alternative beside a repeat',
			'x|a{2}'             => 'a counted repeat in an alternative',
		);
		foreach ( $refused as $pattern => $why ) {
			$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => (string) $pattern, 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
			$this->assertWPError( $out, $why );
			$this->assertSame( 'site_switchboard_unsafe_pattern', $out->get_error_code(), $why );
		}
		foreach ( array( 'colou?r', '\d{4}-\d{2}-\d{2}', 'w(or)ld|planet', '\x{61}{2}b', 'a{1,9}b{1,9}' ) as $pattern ) {
			$this->assertNotWPError( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => $pattern, 'replace' => 'x', 'regex' => true, 'dry_run' => true ) ), 'control: ' . $pattern );
		}

		$over = self::factory()->post->create( array( 'post_content' => $text . 'a' ) );
		$out  = $this->run_ability( 'replace-in-post', array( 'post_id' => $over, 'find' => 'a', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
		$this->assertSame( 'site_switchboard_text_too_large', $out->get_error_code(), 'regex mode stops at 20 KB a field' );
		$this->assertSame( 20 * 1024, $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'a', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) ) )['replaced'], 'control: 20 KB runs' );
	}

	public function test_replace_in_post_stops_a_pattern_at_the_backtrack_limit(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$id  = self::factory()->post->create( array( 'post_content' => str_repeat( 'ab', 10 * 1024 ) ) );
		$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '\\w*\\w*[!?]', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
		$this->assertWPError( $out );
		$this->assertSame( 'site_switchboard_unsafe_pattern', $out->get_error_code() );
	}

	public function test_replace_in_post_cannot_probe_hidden_contact_details(): void {
		$content = 'Write to jane.doe@example.com or 203.0.113.77 about the jane plan.';
		$id      = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );

		$refused = array(
			'site_switchboard_search_refused' => array( 'find' => '@' ),
			'site_switchboard_regex_refused'  => array( 'find' => 'j\w*\x40example\.com', 'regex' => true ),
		);
		$refused['site_switchboard_search_refused '] = array( 'find' => 'Write', 'replace' => 'a@b.co' );
		foreach ( $refused as $code => $input ) {
			$out = $this->run_ability( 'replace-in-post', array_merge( array( 'post_id' => $id, 'replace' => 'x', 'dry_run' => true ), $input ) );
			$this->assertWPError( $out, $code );
			$this->assertSame( trim( $code ), $out->get_error_code(), (string) wp_json_encode( $input ) );
		}

		foreach ( array( true, false ) as $dry ) {
			$nothing = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'zzqqzz', 'replace' => 'x', 'dry_run' => $dry ) );
			$this->assertOk( $nothing );
			$this->assertSame( 0, $nothing['replaced'] );
			foreach ( array( 'doe', 'example', '77 about', 'jane.d', 'e.com or 203' ) as $probe ) {
				$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => $probe, 'replace' => 'x', 'dry_run' => $dry ) );
				$this->assertSame( wp_json_encode( $nothing ), wp_json_encode( $out ), "{$probe} answers like a find that matches nothing" );
			}
		}
		$this->assertSame( $content, get_post( $id )->post_content );

		$edges = array(
			'right after an address'  => array( 'find' => ' or', 'replace' => 'x or' ),
			'right before an address' => array( 'find' => 'to ', 'replace' => 'to x' ),
			'after an IP'             => array( 'find' => ' about', 'replace' => '1 about' ),
			'only inside an address'  => array( 'find' => 'doe', 'replace' => 'x' ),
			'into an address'         => array( 'find' => 'Write', 'replace' => 'x', 'fields' => array( 'content' ) ),
		);
		$edges['into an address']['find'] = 'or 2';
		foreach ( $edges as $label => $edge ) {
			foreach ( array( true, false ) as $dry ) {
				$nothing = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'zzqqzz', 'replace' => $edge['replace'], 'dry_run' => $dry ) );
				$out     = $this->run_ability( 'replace-in-post', array_merge( array( 'post_id' => $id, 'dry_run' => $dry ), $edge ) );
				$this->assertSame( wp_json_encode( $nothing ), wp_json_encode( $out ), $label );
			}
		}
		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertWPError( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => "a\x1e", 'replace' => 'x', 'dry_run' => true ) ), 'the placeholder can not be searched for' );

		$ok = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'jane', 'replace' => 'June' ) ) );
		$this->assertSame( 1, $ok['replaced'], 'only the hit clear of the address counts' );
		$this->assertSame( 'Write to jane.doe@example.com or 203.0.113.77 about the June plan.', get_post( $id )->post_content );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( 1, $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'doe', 'replace' => 'x', 'dry_run' => true ) ) )['replaced'], 'control: matched when shared' );
	}

	public function test_replace_in_post_takes_one_write_of_the_allowance(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		$id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Hello world' ) );

		$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'world', 'replace' => 'there' ) );
		$this->assertOk( $out );
		$this->assertSame( 'Hello there', get_post( $id )->post_content );

		$next = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'there', 'replace' => 'world' ) );
		$this->assertWPError( $next, 'control: the allowance is used up' );
		$this->assertSame( 'site_switchboard_rate_limited', $next->get_error_code() );
	}

	public function test_replace_in_post_caps_the_text_a_regex_runs_on(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$big = self::factory()->post->create( array( 'post_content' => str_repeat( 'word ', 41000 ) ) );
		$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $big, 'find' => 'wor+d', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) );
		$this->assertWPError( $out );
		$this->assertSame( 'site_switchboard_text_too_large', $out->get_error_code() );
		$plain = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $big, 'find' => 'word', 'replace' => 'x', 'dry_run' => true ) ) );
		$this->assertSame( 41000, $plain['replaced'], 'control: a plain find still runs on long text' );
	}

	public function test_replace_in_post_dry_runs_respect_the_kill_switch_and_disabled_tools(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$id = self::factory()->post->create( array( 'post_content' => 'Hello world' ) );
		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'w(or)ld', 'replace' => 'x', 'regex' => true, 'dry_run' => true ) ) );

		Settings::update( array( 'kill_switch' => true ) );
		foreach ( array( false, true ) as $regex ) {
			$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => $regex ? 'w(or)ld' : 'world', 'replace' => 'x', 'regex' => $regex, 'dry_run' => true ) );
			$this->assertWPError( $out );
			$this->assertSame( 'site_switchboard_kill_switch', $out->get_error_code() );
		}

		Settings::update( array( 'kill_switch' => false, 'disabled_abilities' => array( 'site-switchboard/replace-in-post' ) ) );
		$out = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'world', 'replace' => 'x', 'dry_run' => true ) );
		$this->assertWPError( $out );
		$this->assertSame( 'Hello world', get_post( $id )->post_content );
	}

	public function test_posts_do_not_expose_or_assign_private_taxonomy_terms(): void {
		register_taxonomy( 'site_switchboard_visibility', 'post', array( 'public' => false, 'show_ui' => false, 'query_var' => false, 'rewrite' => false, 'show_in_nav_menus' => false ) );
		$hidden = self::factory()->term->create( array( 'taxonomy' => 'site_switchboard_visibility', 'name' => 'exclude-from-catalog' ) );
		$other  = self::factory()->term->create( array( 'taxonomy' => 'site_switchboard_visibility', 'name' => 'featured' ) );
		$cat    = self::factory()->category->create( array( 'name' => 'Visible' ) );
		$id     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_set_object_terms( $id, array( $hidden ), 'site_switchboard_visibility' );
		wp_set_object_terms( $id, array( $cat ), 'category' );

		try {
			$read  = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id, 'fields' => array( 'terms' ) ) ) );
			$terms = (array) $read['terms'];
			$this->assertSame( array( $cat ), $terms['category'], 'control: a public taxonomy is listed' );
			$this->assertArrayNotHasKey( 'site_switchboard_visibility', $terms );

			foreach ( array( array( 'terms' => array( 'site_switchboard_visibility' => array( $other ) ) ), array( 'term_changes' => array( 'site_switchboard_visibility' => array( 'add' => array( $other ) ) ) ) ) as $change ) {
				$out = $this->run_ability( 'update-post', array_merge( array( 'post_id' => $id ), $change ) );
				$this->assertWPError( $out, (string) wp_json_encode( $change ) );
				$this->assertSame( 'site_switchboard_terms_forbidden', $out->get_error_code() );
			}
			$this->assertSame( array( $hidden ), wp_get_object_terms( $id, 'site_switchboard_visibility', array( 'fields' => 'ids' ) ) );

			$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'terms' => array( 'category' => array( $cat ) ) ) ) );
		} finally {
			unregister_taxonomy( 'site_switchboard_visibility' );
		}
	}

	public function test_update_term_stays_inside_the_taxonomies_agents_may_use(): void {
		register_taxonomy( 'site_switchboard_secret_tax', 'post', array( 'public' => false, 'show_ui' => false ) );
		register_taxonomy( 'site_switchboard_admin_tax', 'post', array( 'public' => false, 'show_ui' => true, 'show_in_rest' => true ) );
		$hidden = self::factory()->term->create( array( 'taxonomy' => 'site_switchboard_secret_tax', 'name' => 'Hidden' ) );
		$admin  = self::factory()->term->create( array( 'taxonomy' => 'site_switchboard_admin_tax', 'name' => 'Admin only' ) );
		$menu   = wp_create_nav_menu( 'Main' );
		$cat    = self::factory()->category->create( array( 'name' => 'News' ) );

		foreach ( array( array( $hidden, 'site_switchboard_secret_tax' ), array( $menu, 'nav_menu' ) ) as $case ) {
			$out = $this->run_ability( 'update-term', array( 'term_id' => $case[0], 'taxonomy' => $case[1], 'name' => 'Pwned' ) );
			$this->assertWPError( $out, $case[1] );
			$this->assertNotSame( 'Pwned', get_term( $case[0] )->name, $case[1] );
		}
		$this->assertFalse( \RebelCode\SiteSwitchboard\Abilities\Terms::can_edit( array( 'term_id' => $hidden, 'taxonomy' => 'site_switchboard_secret_tax' ) ) );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Abilities\Terms::can_edit( array( 'term_id' => $hidden, 'taxonomy' => 'category' ) ), 'the taxonomy in the input is not what is checked' );

		$wrong = $this->run_ability( 'update-term', array( 'term_id' => $hidden, 'taxonomy' => 'category', 'name' => 'Pwned' ) );
		$this->assertWPError( $wrong );
		$this->assertSame( 'Hidden', get_term( $hidden )->name );

		$this->assertOk( $this->run_ability( 'update-term', array( 'term_id' => $admin, 'taxonomy' => 'site_switchboard_admin_tax', 'name' => 'Renamed' ) ) );
		$this->assertSame( 'Renamed', get_term( $admin )->name, 'control: a dashboard and REST taxonomy is editable' );
		$this->assertOk( $this->run_ability( 'update-term', array( 'term_id' => $cat, 'taxonomy' => 'category', 'name' => 'Updates' ) ) );
		$this->assertSame( 'Updates', get_term( $cat )->name, 'control: a public taxonomy is editable' );

		unregister_taxonomy( 'site_switchboard_secret_tax' );
		unregister_taxonomy( 'site_switchboard_admin_tax' );
	}

	public function test_list_and_search_totals_count_only_posts_the_user_can_edit(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		self::factory()->post->create( array( 'post_author' => $author, 'post_status' => 'draft', 'post_title' => 'Zebrafish mine' ) );
		self::factory()->post->create_many( 3, array( 'post_author' => $other, 'post_status' => 'draft', 'post_title' => 'Zebrafish theirs' ) );
		self::factory()->post->create( array( 'post_author' => $other, 'post_status' => 'private', 'post_title' => 'Zebrafish private' ) );

		$admin_view = $this->assertOk( $this->run_ability( 'list-posts', array( 'search' => 'Zebrafish' ) ) );
		$this->assertSame( 5, $admin_view['total'], 'control: the administrator sees every match' );

		wp_set_current_user( $author );
		$list = $this->assertOk( $this->run_ability( 'list-posts', array( 'search' => 'Zebrafish' ) ) );
		$this->assertSame( 1, $list['total'] );
		$this->assertCount( 1, $list['items'] );

		$search = $this->assertOk( $this->run_ability( 'search', array( 'query' => 'Zebrafish' ) ) );
		$this->assertSame( 1, $search['total'] );
		$this->assertCount( 1, $search['items'] );

		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		self::factory()->post->create( array( 'post_author' => $contributor, 'post_status' => 'publish', 'post_title' => 'Zebrafish live' ) );
		self::factory()->post->create( array( 'post_author' => $contributor, 'post_status' => 'pending', 'post_title' => 'Zebrafish pending' ) );
		wp_set_current_user( $contributor );
		$own = $this->assertOk( $this->run_ability( 'list-posts', array( 'search' => 'Zebrafish' ) ) );
		$this->assertSame( 1, $own['total'], 'a contributor cannot edit their own published post' );
	}

	public function test_replace_in_post_snippets_never_cut_through_an_email_or_ip(): void {
		$pad   = str_repeat( 'x', 33 );
		$posts = array(
			'email on the right' => 'needle' . $pad . ' straddler.person@example.org tail',
			'email on the left'  => 'xx straddler.person@example.org ' . $pad . ' needle tail',
			'ip on the right'    => 'needle' . $pad . 'xxx 203.0.113.77 tail',
		);
		foreach ( $posts as $label => $content ) {
			$id   = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => $content ) );
			$dry  = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'needle', 'replace' => 'n', 'dry_run' => true ) ) );
			$text = (string) wp_json_encode( $dry );
			$this->assertStringContainsString( 'needle', $text, $label );
			foreach ( array( 'strad', 'person', 'xample', 'ample.', '113', '.77' ) as $part ) {
				$this->assertStringNotContainsString( $part, $text, "{$label}: {$part}" );
			}
		}
	}
}
