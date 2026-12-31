<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Write_Contract extends AbilitiesTestCase {

	private function post_with_everything(): array {
		$cat_a = self::factory()->category->create( array( 'name' => 'Alpha ' . wp_generate_password( 6, false ) ) );
		$cat_b = self::factory()->category->create( array( 'name' => 'Beta ' . wp_generate_password( 6, false ) ) );
		$id    = self::factory()->post->create(
			array(
				'post_title'   => 'Original',
				'post_content' => 'Original body',
				'post_excerpt' => 'Original excerpt',
			)
		);
		update_post_meta( $id, 'color', 'red' );
		wp_set_object_terms( $id, array( $cat_a ), 'category' );
		return array( $id, $cat_a, $cat_b );
	}

	private function changes(): int {
		return $this->count_rows( 'changes' );
	}

	public function test_unknown_argument_is_refused_and_names_the_accepted_ones(): void {
		list( $id ) = $this->post_with_everything();

		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'titel' => 'Typo' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_unknown_argument', $result->get_error_code() );
		$this->assertStringContainsString( 'titel', $result->get_error_message() );
		$this->assertStringContainsString( 'title', $result->get_error_message() );
		$this->assertStringContainsString( 'expected', $result->get_error_message() );
		$this->assertSame( 'Original', get_post( $id )->post_title );
		$this->assertSame( 0, $this->changes() );
	}

	public function test_every_write_ability_refuses_unknown_arguments_through_the_helper(): void {
		// A tool that is off is refused before its arguments are read.
		\RebelCode\SiteSwitchboard\Abilities\SiteGuide::save( array( 'enabled' => true ) );
		$names = array();
		foreach ( wp_get_abilities() as $name => $ability ) {
			if ( 0 !== strpos( $name, 'site-switchboard/' ) || ! empty( $ability->get_meta()['annotations']['readonly'] ) ) {
				continue;
			}
			$names[] = $name;
		}
		$this->assertGreaterThan( 15, count( $names ), 'the write abilities were found' );
		$this->assertEqualsCanonicalizing( $names, array_keys( Write::registered() ), 'every write ability is registered with the Write helper' );

		foreach ( $names as $name ) {
			$error = Write::unknown_arguments( $name, array( 'zzz_not_an_argument' => 1 ) );
			$this->assertWPError( $error, $name );
			$this->assertStringContainsString( 'Accepted arguments', $error->get_error_message(), $name );

			$result = wp_get_ability( $name )->execute( array( 'zzz_not_an_argument' => 1 ) );
			$this->assertWPError( $result, $name );
			$this->assertSame( 'site_switchboard_unknown_argument', $result->get_error_code(), $name );
		}
		$this->assertSame( 0, $this->changes() );
	}

	public function test_abilities_never_call_guard_or_journal_directly(): void {
		$files = glob( dirname( __DIR__, 2 ) . '/src/Abilities/*.php' );
		$this->assertGreaterThan( 15, count( $files ) );
		foreach ( $files as $file ) {
			if ( 'Write.php' === basename( $file ) ) {
				continue;
			}
			$source = file_get_contents( $file );
			$this->assertStringNotContainsString( 'Guard::check(', $source, basename( $file ) );
			$this->assertStringNotContainsString( 'Journal::record(', $source, basename( $file ) );
		}
	}

	public function test_title_only_update_keeps_content_meta_and_terms(): void {
		list( $id, $cat_a ) = $this->post_with_everything();

		$result = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Renamed' ) ) );

		$post = get_post( $id );
		$this->assertSame( 'Renamed', $post->post_title );
		$this->assertSame( 'Original body', $post->post_content );
		$this->assertSame( 'Original excerpt', $post->post_excerpt );
		$this->assertSame( 'red', get_post_meta( $id, 'color', true ) );
		$this->assertSame( array( $cat_a ), wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertContains( 'fields.post_title', $result['changed_fields'] );
		$this->assertNotContains( 'fields.post_content', $result['changed_fields'] );
		$this->assertJournaled( $result, 'post', 'update-post' );
	}

	public function test_meta_update_leaves_other_meta_alone(): void {
		list( $id ) = $this->post_with_everything();
		update_post_meta( $id, 'size', 'large' );

		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'color' => 'blue' ) ) ) );

		$this->assertSame( 'blue', get_post_meta( $id, 'color', true ) );
		$this->assertSame( 'large', get_post_meta( $id, 'size', true ) );
		$this->assertSame( 'Original body', get_post( $id )->post_content );
	}

	public function test_terms_add_and_remove_keep_the_rest(): void {
		list( $id, $cat_a, $cat_b ) = $this->post_with_everything();
		$cat_c                      = self::factory()->category->create();

		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'term_changes' => array( 'category' => array( 'add' => array( $cat_b, $cat_c ) ) ) ) ) );
		$now = wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) );
		$this->assertEqualsCanonicalizing( array( $cat_a, $cat_b, $cat_c ), $now );

		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'term_changes' => array( 'category' => array( 'remove' => array( $cat_a ) ) ) ) ) );
		$now = wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) );
		$this->assertEqualsCanonicalizing( array( $cat_b, $cat_c ), $now );

		$again = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'term_changes' => array( 'category' => array( 'add' => array( $cat_b ), 'remove' => array( $cat_a ) ) ) ) ) );
		$this->assertSame( array(), $again['changed_fields'], 'adding what is there and removing what is not changes nothing' );
	}

	public function test_a_set_that_drops_terms_needs_confirm_replace(): void {
		list( $id, $cat_a, $cat_b ) = $this->post_with_everything();
		$before                     = $this->changes();

		$refused = $this->run_ability( 'update-post', array( 'post_id' => $id, 'term_changes' => array( 'category' => array( 'set' => array( $cat_b ) ) ) ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'site_switchboard_confirm_replace', $refused->get_error_code() );
		$this->assertSame( array( $cat_a ), wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertSame( $before, $this->changes() );

		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'confirm_replace' => true, 'term_changes' => array( 'category' => array( 'set' => array( $cat_b ) ) ) ) ) );
		$this->assertSame( array( $cat_b ), wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );

		$bad = $this->run_ability( 'update-post', array( 'post_id' => $id, 'term_changes' => array( 'category' => array( 'add' => array( $cat_a ), 'set' => array( $cat_a ) ) ) ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'site_switchboard_bad_list_change', $bad->get_error_code() );
	}

	public function test_a_bad_meta_key_stops_the_whole_update_before_anything_is_written(): void {
		list( $id ) = $this->post_with_everything();

		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Half done', 'meta' => array( '_edit_lock' => 'x' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'Original', get_post( $id )->post_title );
		$this->assertSame( 0, $this->changes() );
	}

	public function test_meta_list_changes(): void {
		list( $id ) = $this->post_with_everything();
		update_post_meta( $id, 'tags_list', array( 'a', 'b' ) );

		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta_changes' => array( 'tags_list' => array( 'add' => array( 'c' ), 'remove' => array( 'a' ) ) ) ) ) );
		$this->assertSame( array( 'b', 'c' ), get_post_meta( $id, 'tags_list', true ) );

		$refused = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta_changes' => array( 'tags_list' => array( 'set' => array( 'z' ) ) ) ) );
		$this->assertSame( 'site_switchboard_confirm_replace', $refused->get_error_code() );
		$this->assertSame( array( 'b', 'c' ), get_post_meta( $id, 'tags_list', true ) );
	}

	public function test_meta_arrays_are_stored_by_wordpress_and_registered_types_are_respected(): void {
		list( $id ) = $this->post_with_everything();
		register_post_meta(
			'post',
			'site_switchboard_count',
			array(
				'type'   => 'integer',
				'single' => true,
			)
		);
		register_post_meta(
			'post',
			'plain_list',
			array(
				'type'   => 'array',
				'single' => true,
			)
		);

		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'site_switchboard_count' => '7', 'plain_list' => array( 'x', 'y' ) ) ) ) );
		$this->assertSame( 7, (int) get_post_meta( $id, 'site_switchboard_count', true ) );
		$this->assertSame( array( 'x', 'y' ), get_post_meta( $id, 'plain_list', true ) );
		$raw = get_post_meta( $id, 'plain_list', true );
		$this->assertIsArray( $raw, 'the array was serialized once, by WordPress' );

		$bad = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'site_switchboard_count' => 'many' ) ) );
		$this->assertSame( 'site_switchboard_bad_meta_type', $bad->get_error_code() );
		$this->assertSame( 7, (int) get_post_meta( $id, 'site_switchboard_count', true ) );
		unregister_post_meta( 'post', 'plain_list' );
		unregister_post_meta( 'post', 'site_switchboard_count' );
	}

	public function test_only_list_fields_take_arrays_or_objects(): void {
		list( $id ) = $this->post_with_everything();
		update_post_meta( $id, 'site_switchboard_scalar', 'one' );
		update_post_meta( $id, 'site_switchboard_existing_list', array( 'a' ) );
		$before = $this->changes();

		foreach ( array( array( 'x', 'y' ), array( 'k' => 'v' ), (object) array( 'k' => 'v' ) ) as $value ) {
			foreach ( array( 'site_switchboard_scalar', 'site_switchboard_new_key' ) as $key ) {
				$refused = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( $key => $value ) ) );
				$this->assertWPError( $refused, $key );
				$this->assertSame( 'site_switchboard_bad_meta_type', $refused->get_error_code() );
			}
		}
		$changes = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta_changes' => array( 'site_switchboard_scalar' => array( 'add' => array( 'two' ) ) ) ) );
		$this->assertSame( 'site_switchboard_bad_meta_type', $changes->get_error_code() );
		$this->assertSame( 'one', get_post_meta( $id, 'site_switchboard_scalar', true ) );
		$this->assertSame( '', get_post_meta( $id, 'site_switchboard_new_key', true ) );
		$this->assertSame( $before, $this->changes() );

		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'site_switchboard_existing_list' => array( 'a', 'b' ) ) ) ) );
		$this->assertSame( array( 'a', 'b' ), get_post_meta( $id, 'site_switchboard_existing_list', true ), 'control: a field that already holds a list takes one' );
		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'site_switchboard_scalar' => 'three' ) ) ) );
		$this->assertSame( 'three', get_post_meta( $id, 'site_switchboard_scalar', true ), 'control: a scalar is still accepted' );
	}

	public function test_stale_expected_is_refused_with_nothing_written_and_no_journal_row(): void {
		list( $id ) = $this->post_with_everything();
		$read       = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );
		$this->assertNotEmpty( $read['version'] );

		wp_update_post( array( 'ID' => $id, 'post_content' => 'A human edited this' ) );
		$before = $this->changes();

		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Agent title', 'expected' => $read['version'] ) );

		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
		$data = $result->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( Write::post_version( $id ), $data['current_version'] );
		$this->assertSame( 'Original', get_post( $id )->post_title );
		$this->assertSame( 'A human edited this', get_post( $id )->post_content );
		$this->assertSame( $before, $this->changes() );
	}

	public function test_a_meta_only_change_by_someone_else_is_also_a_conflict(): void {
		list( $id ) = $this->post_with_everything();
		$read       = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) );

		update_post_meta( $id, 'color', 'green' );

		$result = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'color' => 'blue' ), 'expected' => $read['version'] ) );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
		$this->assertSame( 'green', get_post_meta( $id, 'color', true ) );
	}

	public function test_matching_expected_succeeds_and_the_new_version_chains(): void {
		list( $id ) = $this->post_with_everything();
		$read       = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );

		$first = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'One', 'expected' => $read['version'] ) ) );
		$this->assertNotSame( $read['version'], $first['version'] );
		$this->assertSame( Write::post_version( $id ), $first['version'] );

		$second = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Two', 'expected' => $first['version'] ) ) );
		$this->assertSame( 'Two', get_post( $id )->post_title );

		$stale = $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Three', 'expected' => $first['version'] ) );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
		$this->assertSame( 'Two', get_post( $id )->post_title );
		$this->assertNotEmpty( $second['change_id'] );
	}

	public function test_a_conflict_does_not_ask_for_approval(): void {
		list( $id ) = $this->post_with_everything();
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->require_approval();

		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'x', 'expected' => 'stale' ) );

		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_guard_still_runs_with_a_matching_expected(): void {
		list( $id ) = $this->post_with_everything();
		$read       = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );
		Settings::update( array( 'read_only_mode' => true ) );

		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Blocked', 'expected' => $read['version'] ) );

		$this->assertWPError( $result );
		$this->assertNotSame( 'site_switchboard_conflict', $result->get_error_code() );
		$this->assertSame( 'Original', get_post( $id )->post_title );
	}

	public function test_expected_on_the_other_write_abilities(): void {
		list( $blocks_id )  = $this->post_with_everything();
		list( $replace_id ) = $this->post_with_everything();
		list( $trash_id )   = $this->post_with_everything();
		list( $id )         = $this->post_with_everything();

		$term    = self::factory()->category->create( array( 'name' => 'Old name' ) );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $id, 'comment_approved' => '0' ) );
		$media   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Pic' ) );
		require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
		$menu = wp_create_nav_menu( 'Expected menu' );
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

		$cases = array(
			array( 'update-term', array( 'term_id' => $term, 'taxonomy' => 'category', 'name' => 'Agent name' ), $this->version_of( 'list-terms', array( 'taxonomy' => 'category', 'fields' => array( 'id', 'version' ), 'limit' => 100 ), $term ), static function () use ( $term ) {
				wp_update_term( $term, 'category', array( 'description' => 'Changed elsewhere' ) );
			} ),
			array( 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'approve' ), $this->version_of( 'list-comments', array( 'fields' => array( 'id', 'version' ), 'status' => 'all' ), $comment ), static function () use ( $comment ) {
				wp_update_comment( array( 'comment_ID' => $comment, 'comment_content' => 'Edited elsewhere' ) );
			} ),
			array( 'update-media', array( 'media_id' => $media, 'alt' => 'Agent alt' ), $this->assertOk( $this->run_ability( 'get-media', array( 'media_id' => $media ) ) )['version'], static function () use ( $media ) {
				update_post_meta( $media, '_wp_attachment_image_alt', 'Human alt' );
			} ),
			array( 'update-menu-item', array( 'menu_item_id' => $item, 'title' => 'Agent title' ), $this->assertOk( $this->run_ability( 'list-menus', array( 'fields' => array( 'id', 'version' ) ) ) )['items'][0]['items'][0]['version'], static function () use ( $item ) {
				wp_update_post( array( 'ID' => $item, 'post_title' => 'Human title' ) );
			} ),
			array( 'delete-menu-item', array( 'menu_item_id' => $item ), null, null ),
			array( 'update-settings', array( 'blogdescription' => 'Agent tagline' ), $this->assertOk( $this->run_ability( 'get-settings' ) )['version'], static function () {
				update_option( 'blogname', 'Changed elsewhere' );
			} ),
			array( 'update-post-blocks', array( 'post_id' => $blocks_id, 'blocks' => array() ), $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $blocks_id ) ) )['version'], static function () use ( $blocks_id ) {
				wp_update_post( array( 'ID' => $blocks_id, 'post_content' => 'Edited elsewhere' ) );
			} ),
			array( 'replace-in-post', array( 'post_id' => $replace_id, 'find' => 'Original', 'replace' => 'Agent' ), $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $replace_id ) ) )['version'], static function () use ( $replace_id ) {
				update_post_meta( $replace_id, 'color', 'purple' );
			} ),
			array( 'trash-post', array( 'post_id' => $trash_id ), $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $trash_id ) ) )['version'], static function () use ( $trash_id ) {
				wp_update_post( array( 'ID' => $trash_id, 'post_excerpt' => 'Edited elsewhere' ) );
			} ),
		);

		foreach ( $cases as list( $ability, $input, $version, $change ) ) {
			if ( null === $version ) {
				continue;
			}
			$change();
			$before = $this->changes();
			$result = $this->run_ability( $ability, array_merge( $input, array( 'expected' => $version ) ) );
			$this->assertWPError( $result, $ability );
			$this->assertSame( 'site_switchboard_conflict', $result->get_error_code(), $ability );
			$this->assertSame( $before, $this->changes(), $ability . ' wrote a journal row' );
		}

		$this->assertSame( 'Old name', get_term( $term )->name );
		$this->assertSame( '0', get_comment( $comment )->comment_approved );
		$this->assertNotSame( 'Agent alt', get_post_meta( $media, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'Human title', get_post( $item )->post_title );
		$this->assertNotSame( 'Agent tagline', get_option( 'blogdescription' ) );
		$this->assertSame( 'Edited elsewhere', get_post( $blocks_id )->post_content );
		$this->assertSame( 'Original body', get_post( $replace_id )->post_content );
		$this->assertNotSame( 'trash', get_post( $trash_id )->post_status );
	}

	public function test_menu_item_delete_checks_expected_and_succeeds_when_it_matches(): void {
		require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
		$menu = wp_create_nav_menu( 'Delete menu' );
		$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Home', 'menu-item-url' => 'https://example.com/', 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
		$read = $this->assertOk( $this->run_ability( 'list-menus', array( 'fields' => array( 'id', 'version' ) ) ) );
		$v    = $read['items'][0]['items'][0]['version'];

		$stale = $this->run_ability( 'delete-menu-item', array( 'menu_item_id' => $item, 'expected' => 'stale' ) );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
		$this->assertNotNull( get_post( $item ) );

		$done = $this->assertOk( $this->run_ability( 'delete-menu-item', array( 'menu_item_id' => $item, 'expected' => $v ) ) );
		$this->assertJournaled( $done, 'menu_item', 'delete-menu-item' );
		$this->assertNull( get_post( $item ) );
	}

	public function test_matching_expected_succeeds_on_term_comment_media_and_settings(): void {
		list( $id ) = $this->post_with_everything();
		$term       = self::factory()->category->create( array( 'name' => 'Old name' ) );
		$media      = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Pic' ) );

		$tv = $this->version_of( 'list-terms', array( 'taxonomy' => 'category', 'fields' => array( 'id', 'version' ), 'limit' => 100 ), $term );
		$this->assertOk( $this->run_ability( 'update-term', array( 'term_id' => $term, 'taxonomy' => 'category', 'name' => 'New name', 'expected' => $tv ) ) );
		$this->assertSame( 'New name', get_term( $term )->name );

		$mv = $this->assertOk( $this->run_ability( 'get-media', array( 'media_id' => $media ) ) )['version'];
		$this->assertOk( $this->run_ability( 'update-media', array( 'media_id' => $media, 'alt' => 'Alt', 'expected' => $mv ) ) );
		$this->assertSame( 'Alt', get_post_meta( $media, '_wp_attachment_image_alt', true ) );

		$sv     = $this->assertOk( $this->run_ability( 'get-settings' ) )['version'];
		$result = $this->assertOk( $this->run_ability( 'update-settings', array( 'blogdescription' => 'Tagline', 'expected' => $sv ) ) );
		$this->assertSame( 'Tagline', get_option( 'blogdescription' ) );
		$this->assertNotSame( $sv, $result['version'] );
	}

	public function test_reads_return_a_version(): void {
		list( $id ) = $this->post_with_everything();

		foreach ( array(
			array( 'get-post', array( 'post_id' => $id ) ),
			array( 'get-post-meta', array( 'post_id' => $id ) ),
			array( 'get-post-blocks', array( 'post_id' => $id ) ),
			array( 'get-settings', array() ),
		) as list( $ability, $input ) ) {
			$result = $this->assertOk( $this->run_ability( $ability, $input ) );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $result['version'], $ability );
		}

		$listed = $this->assertOk( $this->run_ability( 'list-posts', array( 'fields' => array( 'id', 'version' ) ) ) );
		$this->assertSame( Write::post_version( $id ), $listed['items'][0]['version'] );

		$default = $this->assertOk( $this->run_ability( 'list-posts' ) );
		$this->assertArrayNotHasKey( 'version', $default['items'][0], 'the compact list stays compact' );
	}

	public function test_acf_list_fields_add_remove_and_expected(): void {
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'ACF is installed in the test site' );
		acf_add_local_field_group(
			array(
				'key'      => 'group_site_switchboard_write',
				'title'    => 'Write fields',
				'fields'   => array(
					array( 'key' => 'field_site_switchboard_w_sub', 'label' => 'Subtitle', 'name' => 'subtitle', 'type' => 'text' ),
					array( 'key' => 'field_site_switchboard_w_fl', 'label' => 'Flavours', 'name' => 'flavours', 'type' => 'checkbox', 'choices' => array( 'a' => 'A', 'b' => 'B', 'c' => 'C' ) ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		$id = self::factory()->post->create();
		update_field( 'field_site_switchboard_w_sub', 'Keep me', $id );
		update_field( 'field_site_switchboard_w_fl', array( 'a' ), $id );

		$read = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'post_id' => $id ) ) );
		$this->assertNotEmpty( $read['version'] );

		$this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'field_changes' => array( 'flavours' => array( 'add' => array( 'b', 'c' ), 'remove' => array( 'a' ) ) ), 'expected' => $read['version'] ) ) );
		$this->assertEqualsCanonicalizing( array( 'b', 'c' ), get_field( 'flavours', $id, false ) );
		$this->assertSame( 'Keep me', get_field( 'subtitle', $id, false ) );

		$refused = $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'field_changes' => array( 'flavours' => array( 'set' => array( 'a' ) ) ) ) );
		$this->assertSame( 'site_switchboard_confirm_replace', $refused->get_error_code() );

		$before = $this->changes();
		$stale  = $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'subtitle' => 'Late' ), 'expected' => $read['version'] ) );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
		$this->assertSame( 'Keep me', get_field( 'subtitle', $id, false ) );
		$this->assertSame( $before, $this->changes() );
	}

	public function test_seo_and_replace_write_with_matching_expected(): void {
		list( $id ) = $this->post_with_everything();
		$v          = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) )['version'];

		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'Original', 'replace' => 'Edited', 'expected' => $v ) ) );
		$this->assertSame( 'Edited body', get_post( $id )->post_content );
		$this->assertNotSame( $v, $result['version'] );
	}

	public function test_create_post_applies_meta_and_terms_and_cleans_up_on_a_bad_key(): void {
		$cat = self::factory()->category->create();

		$ok = $this->assertOk( $this->run_ability( 'create-post', array( 'title' => 'Fresh', 'meta' => array( 'k' => 'v' ), 'terms' => array( 'category' => array( $cat ) ) ) ) );
		$this->assertSame( 'v', get_post_meta( $ok['id'], 'k', true ) );

		$posts = wp_count_posts()->draft;
		$bad   = $this->run_ability( 'create-post', array( 'title' => 'Broken', 'meta' => array( '_edit_lock' => 'x' ) ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'meta_forbidden', str_replace( 'site_switchboard_', '', $bad->get_error_code() ) );
		wp_cache_delete( _count_posts_cache_key( 'post' ), 'counts' );
		$this->assertSame( $posts, wp_count_posts()->draft );
	}

	private function version_of( string $ability, array $input, int $id ): string {
		$result = $this->assertOk( $this->run_ability( $ability, $input ) );
		foreach ( $result['items'] as $row ) {
			if ( (int) $row['id'] === $id ) {
				return $row['version'];
			}
		}
		$this->fail( 'no version for ' . $id . ' in ' . $ability );
	}
}
