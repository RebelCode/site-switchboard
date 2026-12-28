<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\RunBanner;
use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Approval_Modes extends TestCase {

	private const OFF_PATTERN = "/destructive_requires_approval'\\s*(=>|,)\\s*false/";

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private function profile( string $mode, array $fields = array() ): array {
		$id = Repository::create( array_merge( array( 'preset' => Presets::DEFAULT_PRESET, 'approval_mode' => $mode, 'name' => 'P ' . $mode ), $fields ) );
		return Repository::get( $id );
	}

	private function use_profile( array $profile, string $session = 'agent-session', string $binding = 'cred-a', string $client = 'app-password', ?int $user = null ): void {
		Profiles::activate( $profile );
		Context::set( new Context( $session, $client, $user ?? $this->admin_id, $binding ) );
	}

	private function asks( string $ability, bool $destructive, bool $forced = false ): ?GuardException {
		try {
			Guard::check( $ability, array( 'n' => wp_rand() ), $destructive, $forced );
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	private function ability( string $name, array $input ) {
		$ability = wp_get_ability( 'site-switchboard/' . $name );
		$this->assertNotNull( $ability, $name );
		return $ability->execute( $input );
	}

	private function approval_needed( $result ): bool {
		return is_wp_error( $result ) && 'site_switchboard_approval_required' === $result->get_error_code();
	}

	public function test_edits_to_published_content_need_approval_by_default(): void {
		$this->assertTrue( Repository::get( Repository::create( array( 'name' => 'Fresh' ) ) )['approve_published_edits'] );
		$this->assertTrue( Profiles::legacy( 'editor' )['approve_published_edits'] );
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Hello world' ) );

		foreach ( array( null, 'ask' ) as $mode ) {
			$this->use_profile( null === $mode ? Profiles::legacy( 'administrator' ) : $this->profile( $mode ) );
			$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $post, 'title' => 'T' . wp_rand() ) ) ), 'update-post ' . (string) $mode );
			$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', array( 'post_id' => $post, 'find' => 'Hello', 'replace' => 'Bye' ) ) ), 'replace-in-post ' . (string) $mode );
			$this->assertTrue( $this->approval_needed( $this->ability( 'update-post-meta', array( 'post_id' => $post, 'meta' => array( 'k' => 'v' ) ) ) ), 'update-post-meta ' . (string) $mode );
		}
		$this->assertSame( 'Hello world', get_post( $post )->post_content );
	}

	public function test_a_profile_without_the_published_edit_approval_edits_live_content_straight_away(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Hello world', 'post_title' => 'Before' ) );
		$this->use_profile( $this->profile( 'default', array( 'approve_published_edits' => false ) ) );

		$this->assertNotWPError( $this->ability( 'update-post', array( 'post_id' => $post, 'title' => 'After' ) ) );
		$this->assertSame( 'After', get_post( $post )->post_title );
		$this->assertNotWPError( $this->ability( 'replace-in-post', array( 'post_id' => $post, 'find' => 'Hello', 'replace' => 'Bye' ) ) );
		$this->assertSame( 'Bye world', get_post( $post )->post_content );
		$this->assertNotWPError( $this->ability( 'update-post-meta', array( 'post_id' => $post, 'meta' => array( 'k' => 'v' ) ) ) );
		$this->assertSame( 'v', get_post_meta( $post, 'k', true ) );
		$this->assertSame( 3, $this->count_rows( 'changes', "object_id = '" . $post . "'" ), 'still journaled, so still undoable' );
	}

	public function test_without_the_published_edit_approval_the_other_approvals_still_apply(): void {
		$live  = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$other = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $live, 'gone', '1' );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $live, 'comment_approved' => '1' ) );
		$this->use_profile( $this->profile( 'default', array( 'approve_published_edits' => false ) ) );

		$this->assertTrue( $this->approval_needed( $this->ability( 'trash-post', array( 'post_id' => $other ) ) ), 'trash' );
		$this->assertSame( 'publish', get_post_status( $other ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $draft, 'status' => 'publish' ) ) ), 'going live' );
		$this->assertSame( 'draft', get_post_status( $draft ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post-meta', array( 'post_id' => $live, 'meta' => array( 'gone' => null ) ) ) ), 'deleting meta' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'moderate-comment', array( 'comment_id' => $comment, 'action' => 'spam' ) ) ), 'spam' );
		$this->assertNotNull( $this->asks( 'site-switchboard/create-woo-refund', true, true ), 'forced approvals' );
	}

	public function test_menus_visitors_see_and_held_comments_need_approval_by_default(): void {
		require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
		$live   = wp_create_nav_menu( 'Primary' );
		$item   = wp_update_nav_menu_item( $live, 0, array( 'menu-item-title' => 'Home', 'menu-item-url' => 'https://example.com/', 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $live ) );
		$post = self::factory()->post->create();
		$held = self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => '0' ) );
		$this->use_profile( Profiles::legacy( 'administrator' ) );
		$draft = $this->ability( 'create-menu', array( 'name' => 'Scratch' ) )['id'];

		$add = array( 'menu_id' => $live, 'title' => 'Login', 'url' => 'https://example.com/login' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'add-menu-item', $add ) ), 'add to a menu in a theme location' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-menu-item', array( 'menu_item_id' => $item, 'url' => 'https://example.com/other' ) ) ), 'edit an item of that menu' );
		$this->assertCount( 1, wp_get_nav_menu_items( $live ) );
		$this->assertNotWPError( $this->ability( 'add-menu-item', array( 'menu_id' => $draft, 'title' => 'Later', 'url' => 'https://example.com/later' ) ), 'a menu create-menu just made and nothing shows is not live' );

		$this->assertTrue( $this->approval_needed( $this->ability( 'moderate-comment', array( 'comment_id' => $held, 'action' => 'approve' ) ) ), 'approving a held comment' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-comment', array( 'comment_id' => $held, 'status' => 'approve' ) ) ), 'approving through update-comment' );
		$this->assertSame( '0', get_comment( $held )->comment_approved );

		$this->use_profile( $this->profile( 'default', array( 'approve_published_edits' => false ) ) );
		$this->assertNotWPError( $this->ability( 'add-menu-item', array_merge( $add, array( 'title' => 'Relaxed' ) ) ), 'the profile switch relaxes menus' );
		$this->assertNotWPError( $this->ability( 'moderate-comment', array( 'comment_id' => $held, 'action' => 'approve' ) ), 'and comment approval' );
		$this->assertSame( '1', get_comment( $held )->comment_approved );
	}

	public function test_creating_and_editing_terms_need_approval_by_default(): void {
		$tag = self::factory()->tag->create( array( 'name' => 'Old' ) );
		$this->use_profile( Profiles::legacy( 'administrator' ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'create-term', array( 'taxonomy' => 'category', 'name' => 'Held' ) ) ), 'create-term' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-term', array( 'term_id' => $tag, 'taxonomy' => 'post_tag', 'name' => 'New' ) ) ), 'update-term' );
		$this->assertNull( term_exists( 'Held', 'category' ) );
		$this->assertSame( 'Old', get_term( $tag )->name );

		$this->use_profile( $this->profile( 'default', array( 'approve_published_edits' => false ) ) );
		$this->assertNotWPError( $this->ability( 'create-term', array( 'taxonomy' => 'category', 'name' => 'Relaxed' ) ), 'the profile switch relaxes terms' );
		$this->assertNotWPError( $this->ability( 'update-term', array( 'term_id' => $tag, 'taxonomy' => 'post_tag', 'name' => 'New' ) ) );
	}

	public function test_status_changes_into_or_out_of_live_states_always_ask(): void {
		$this->use_profile( $this->profile( 'default', array( 'approve_published_edits' => false ) ) );
		$cases = array(
			'unpublish'        => array( 'publish', 'draft' ),
			'to pending'       => array( 'publish', 'pending' ),
			'to private'       => array( 'publish', 'private' ),
			'future to live'   => array( 'future', 'publish' ),
			'future to draft'  => array( 'future', 'draft' ),
			'draft to live'    => array( 'draft', 'publish' ),
		);
		foreach ( $cases as $label => list( $from, $to ) ) {
			$args = array( 'post_status' => $from );
			if ( 'future' === $from ) {
				$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
			}
			$post  = self::factory()->post->create( $args );
			$input = array( 'post_id' => $post, 'status' => $to );
			$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', $input ) ), $label );
			$this->assertSame( $from, get_post_status( $post ), $label . ' did not run' );
		}
		$same = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Before' ) );
		$this->assertNotWPError( $this->ability( 'update-post', array( 'post_id' => $same, 'status' => 'publish', 'title' => 'After' ) ), 'an unchanged status is just an edit' );
	}

	public function test_deletes_and_confirmed_replacements_through_update_post_always_ask(): void {
		$this->use_profile( $this->profile( 'default', array( 'approve_published_edits' => false ) ) );
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post, 'gone', '1' );
		update_post_meta( $post, 'list_k', array( 'a', 'b' ) );
		$cat_a = self::factory()->category->create();
		$cat_b = self::factory()->category->create();
		wp_set_object_terms( $post, array( $cat_a, $cat_b ), 'category' );

		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $post, 'meta' => array( 'gone' => null ) ) ) ), 'meta delete' );
		$this->assertSame( '1', get_post_meta( $post, 'gone', true ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $post, 'meta_changes' => array( 'list_k' => array( 'set' => array( 'z' ) ) ), 'confirm_replace' => true ) ) ), 'confirmed meta replace' );
		$this->assertSame( array( 'a', 'b' ), get_post_meta( $post, 'list_k', true ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $post, 'term_changes' => array( 'category' => array( 'set' => array( $cat_a ) ) ), 'confirm_replace' => true ) ) ), 'confirmed term replace' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $post, 'terms' => array( 'category' => array( $cat_a ) ) ) ) ), 'term replacement that drops assigned terms' );
		$this->assertCount( 2, wp_get_object_terms( $post, 'category' ) );

		$this->assertNotWPError( $this->ability( 'update-post', array( 'post_id' => $post, 'meta' => array( 'fresh' => 'x' ), 'meta_changes' => array( 'list_k' => array( 'add' => array( 'c' ) ) ) ) ), 'additions are plain edits' );
	}

	public function test_the_published_edit_approval_does_not_loosen_ask_all_writes(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Before' ) );
		$this->use_profile( $this->profile( 'ask-all-writes', array( 'approve_published_edits' => false ) ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'update-post', array( 'post_id' => $post, 'title' => 'After' ) ) ) );
		$this->assertSame( 'Before', get_post( $post )->post_title );
	}

	public function test_the_published_edit_approval_can_be_saved_from_the_profile_form(): void {
		$id = Repository::create( array( 'name' => 'Form' ) );
		$this->assertTrue( Repository::get( $id )['approve_published_edits'] );
		Repository::update( $id, array( 'approve_published_edits' => false ) );
		$this->assertFalse( Repository::get( $id )['approve_published_edits'] );
		Repository::update( $id, array( 'name' => 'Renamed' ) );
		$this->assertFalse( Repository::get( $id )['approve_published_edits'], 'an update that leaves it out keeps it' );
		Repository::update( $id, array( 'approve_published_edits' => true ) );
		$this->assertTrue( Repository::get( $id )['approve_published_edits'] );
	}

	public function test_ask_mode_prompts_for_destructive_only(): void {
		$this->use_profile( $this->profile( 'ask' ) );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );
		$e = $this->asks( 'site-switchboard/delete-post', true );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $e->reason() );
		$this->assertSame( 'ask', Guard::get_approval( (int) $e->approval_id() )['mode'] );
	}

	public function test_default_mode_behaves_like_ask(): void {
		$this->use_profile( $this->profile( 'default' ) );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ) );
	}

	public function test_ask_all_writes_prompts_for_every_write_even_with_the_site_setting_off(): void {
		Settings::update( array( 'destructive_requires_approval' => false ) );
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		$e = $this->asks( 'site-switchboard/update-post', false );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $e->reason() );
		$this->assertSame( 'ask-all-writes', $e->mode() );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ) );
	}

	public function test_a_profile_cannot_loosen_the_site_setting(): void {
		foreach ( array( 'ask', 'trusted-session' ) as $mode ) {
			$this->use_profile( $this->profile( $mode ) );
			$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), $mode . ' still asks on destructive calls' );
		}
	}

	public function test_refusal_names_the_approval_the_mode_and_how_to_approve(): void {
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		$e     = $this->asks( 'site-switchboard/update-post', false );
		$error = $e->to_wp_error();
		$data  = $error->get_error_data();
		$this->assertSame( 'site_switchboard_approval_required', $error->get_error_code() );
		$this->assertSame( $e->approval_id(), $data['approval_id'] );
		$this->assertSame( 'ask-all-writes', $data['approval_mode'] );
		$this->assertStringContainsString( 'site-switchboard-approvals', $data['approvals_url'] );
		$this->assertStringContainsString( '#' . $e->approval_id(), $error->get_error_message() );
		$this->assertStringContainsString( 'Ask before every change', $error->get_error_message() );
		$this->assertStringContainsString( 'Approvals', $error->get_error_message() );
	}

	public function test_session_approval_covers_low_risk_calls_of_that_session_and_profile_only(): void {
		$profile = $this->profile( 'ask-all-writes' );
		$this->use_profile( $profile, 'sess-a' );
		$e = $this->asks( 'site-switchboard/update-post', false );
		$this->assertTrue( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION ) );

		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ), 'same ability, same session, different arguments' );
		$this->assertNull( $this->asks( 'site-switchboard/create-term', false ), 'another low-risk ability' );
		$this->assertSame( 2, $this->count_rows( 'audit', "event = 'approval_auto' AND data LIKE '%session_grant%'" ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'a destructive call still asks' );

		$this->use_profile( $profile, 'sess-b' );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ), 'another session still asks' );

		$this->use_profile( $this->profile( 'ask-all-writes', array( 'name' => 'Other' ) ), 'sess-a' );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ), 'another profile still asks' );
	}

	public function test_a_forged_session_id_from_another_client_is_refused(): void {
		$profile = $this->profile( 'ask-all-writes' );
		$this->use_profile( $profile, 'sess-a', 'cred-a', 'client-a' );
		$e = $this->asks( 'site-switchboard/update-post', false );
		Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );

		$this->use_profile( $profile, 'sess-a', 'cred-b', 'client-a' );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ), 'same id, other credential' );
		$this->use_profile( $profile, 'sess-a', 'cred-a', 'client-b' );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ), 'same id, other client' );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->use_profile( $profile, 'sess-a', 'cred-a', 'client-a', $other );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ), 'same id, other user' );
	}

	public function test_no_session_grants_without_a_stored_profile_or_a_bound_credential(): void {
		$this->use_profile( array_merge( Profiles::legacy( 'administrator' ), array( 'approval_mode' => 'ask-all-writes' ) ) );
		$e = $this->asks( 'site-switchboard/update-post', false );
		$this->assertFalse( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION ), 'profile 0' );
		$this->assertWPError( Grants::start_run( 0, HOUR_IN_SECONDS, array(), $this->admin_id ) );

		$this->use_profile( $this->profile( 'ask-all-writes' ), 'sess-x', '' );
		$e = $this->asks( 'site-switchboard/update-post', false );
		$this->assertFalse( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION ), 'no credential binding' );
		$this->assertSame( 0, $this->count_rows( 'grants' ) );
	}

	public function test_session_grant_expires(): void {
		global $wpdb;
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		$e = $this->asks( 'site-switchboard/update-post', false );
		Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s', Schema::table( 'grants' ), gmdate( 'Y-m-d H:i:s', time() - 5 ) ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ) );
	}

	public function test_once_approval_does_not_create_a_grant(): void {
		$this->use_profile( $this->profile( 'ask' ) );
		$e = $this->asks( 'site-switchboard/delete-post', true );
		Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id );
		$this->assertSame( 0, $this->count_rows( 'grants' ) );
		$this->assertSame( 'once', Guard::get_approval( (int) $e->approval_id() )['scope'] );
	}

	public function test_non_admin_cannot_grant_session_approval(): void {
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		$e      = $this->asks( 'site-switchboard/update-post', false );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertFalse( Guard::decide( (int) $e->approval_id(), 'approved', $editor, Guard::SCOPE_SESSION ) );
		$this->assertSame( 'pending', Guard::get_approval( (int) $e->approval_id() )['status'] );
		$this->assertSame( 0, $this->count_rows( 'grants' ) );
	}

	public function test_forced_abilities_ask_in_every_mode_and_refuse_session_grants(): void {
		foreach ( array( 'ask', 'ask-all-writes', 'trusted-session' ) as $mode ) {
			$profile = $this->profile( $mode, array( 'preset' => Presets::FULL ) );
			$this->use_profile( $profile );
			if ( 'trusted-session' === $mode ) {
				$this->assertIsInt( Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id ) );
			}
			$e = $this->asks( 'site-switchboard/create-woo-refund', true, true );
			$this->assertSame( GuardException::APPROVAL_REQUIRED, $e->reason(), $mode );
			$this->assertFalse( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION ), $mode );
			$this->assertTrue( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id ), $mode . ' still approvable once' );
		}
		$this->assertSame( 0, $this->count_rows( 'grants', "kind = 'session'" ) );
	}

	public function test_unattended_run_needs_a_trusted_profile_an_admin_and_production_confirmation(): void {
		$ask = $this->profile( 'ask' );
		$this->assertWPError( Grants::start_run( $ask['id'], HOUR_IN_SECONDS, array(), $this->admin_id ) );

		$trusted = $this->profile( 'trusted-session' );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertWPError( Grants::start_run( $trusted['id'], HOUR_IN_SECONDS, array(), $editor ) );
		$this->assertSame( 0, $this->count_rows( 'grants' ) );

		$prod = $this->profile( 'trusted-session', array( 'environment' => 'production' ) );
		$this->assertWPError( Grants::start_run( $prod['id'], HOUR_IN_SECONDS, array(), $this->admin_id ) );
		$this->assertIsInt( Grants::start_run( $prod['id'], HOUR_IN_SECONDS, array(), $this->admin_id, true ) );
	}

	public function test_unattended_run_allows_listed_abilities_within_the_window(): void {
		global $wpdb;
		$profile = $this->profile( 'trusted-session' );
		$this->use_profile( $profile );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'asks before the run' );

		$run = Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array( 'site-switchboard/delete-post' ), $this->admin_id );
		$this->assertNull( $this->asks( 'site-switchboard/delete-post', true ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-term', true ), 'not in the list' );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'approval_auto' AND data LIKE '%trusted_session%' AND data LIKE '%\"grant_id\":{$run}%'" ) );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d', Schema::table( 'grants' ), gmdate( 'Y-m-d H:i:s', time() - 5 ), $run ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'expired runs stop covering' );
		$this->assertSame( array(), Grants::active_runs() );
	}

	public function test_an_empty_list_covers_everything_the_profile_may_use(): void {
		$profile = $this->profile( 'trusted-session' );
		$this->use_profile( $profile );
		Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id );
		$this->assertNull( $this->asks( 'site-switchboard/delete-post', true ) );
		$this->assertNull( $this->asks( 'site-switchboard/delete-term', true ) );
	}

	public function test_unattended_run_ends_on_end_now_the_kill_switch_and_a_mode_change(): void {
		$profile = $this->profile( 'trusted-session' );
		$this->use_profile( $profile );

		$run = Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id );
		$this->assertTrue( Grants::end_run( $run, $this->admin_id ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ) );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'unattended_run_ended'" ) );

		Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id );
		Settings::update( array( 'kill_switch' => true ) );
		$this->assertSame( 0, Grants::run_covering( $profile['id'], 'site-switchboard/delete-post' ) );
		Settings::update( array( 'kill_switch' => false ) );
		$this->assertSame( 1, Grants::end_all_runs( $this->admin_id, 'kill_switch' ) );

		Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id );
		Repository::update( $profile['id'], array_merge( $profile, array( 'approval_mode' => 'ask' ) ) );
		$this->assertSame( 0, Grants::run_covering( $profile['id'], 'site-switchboard/delete-post' ) );
	}

	public function test_a_non_admin_cannot_end_a_run_and_duration_is_capped(): void {
		global $wpdb;
		$profile = $this->profile( 'trusted-session' );
		$run     = Grants::start_run( $profile['id'], 90 * HOUR_IN_SECONDS, array(), $this->admin_id );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertFalse( Grants::end_run( $run, $editor ) );
		$this->assertCount( 1, Grants::active_runs() );

		$expires = (int) strtotime( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT expires_at FROM %i WHERE id = %d', Schema::table( 'grants' ), $run ) ) . ' UTC' );
		$this->assertLessThanOrEqual( time() + 24 * HOUR_IN_SECONDS + 5, $expires );
	}

	public function test_unattended_changes_are_journaled_and_undo_as_a_session(): void {
		$profile = $this->profile( 'trusted-session' );
		$this->use_profile( $profile, 'run-session' );
		Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array( 'site-switchboard/update-post' ), $this->admin_id );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Before' ) );

		$this->assertNull( $this->asks( 'site-switchboard/update-post', true ) );
		$result = UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'After' ) );
		$this->assertNotWPError( $result );
		$this->assertSame( 'After', get_post( $post_id )->post_title );
		$this->assertSame( 1, $this->count_rows( 'changes', "session_id = 'run-session'" ) );

		$this->assertCount( 1, Journal::undo_session( 'run-session' ) );
		$this->assertSame( 'Before', get_post( $post_id )->post_title );
	}

	public function test_no_setting_turns_approvals_off_for_all_connections(): void {
		$keys = array_keys( Settings::defaults() );
		foreach ( $keys as $key ) {
			$this->assertDoesNotMatchRegularExpression( '/bypass|skip_approv|auto_approv|unattended|trusted/i', $key );
		}
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		Settings::update( array( 'destructive_requires_approval' => false ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', false ), 'a profile still asks with the site setting off' );
		$this->assertNotNull( $this->asks( 'site-switchboard/create-woo-refund', true, true ), 'forced approvals ignore the setting' );
		$this->assertSame( 'default', Profiles::legacy( 'editor' )['approval_mode'] );
	}

	public function test_the_site_setting_cannot_be_switched_off(): void {
		Settings::update( array( 'destructive_requires_approval' => false ) );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ) );
		update_option( Settings::OPTION, array( 'destructive_requires_approval' => false ) );
		$this->assertTrue( Settings::get( 'destructive_requires_approval' ), 'a stored false is ignored' );

		$this->use_profile( $this->profile( 'ask' ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ) );
		$this->use_profile( Profiles::legacy( 'administrator' ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'profile 0 asks too' );
	}

	public function test_no_migration_source_can_turn_approvals_off(): void {
		$files = array_merge( glob( dirname( __DIR__, 2 ) . '/src/Migration/*.php' ), glob( dirname( __DIR__, 2 ) . '/src/Migration/Sources/*.php' ) );
		$bad   = "'destructive_requires_approval' => false";
		$this->assertSame( 1, preg_match( self::OFF_PATTERN, $bad ), 'the pattern catches a planted off mapping' );
		$this->assertGreaterThan( 10, count( $files ) );
		$hits = 0;
		foreach ( $files as $file ) {
			$code  = (string) file_get_contents( $file );
			$hits += substr_count( $code, 'destructive_requires_approval' );
			$this->assertSame( 0, preg_match( self::OFF_PATTERN, $code ), basename( $file ) );
		}
		$this->assertGreaterThan( 0, $hits, 'the scan reaches the sources that mention the key' );
	}

	public function test_decide_action_and_banner(): void {
		$profile = $this->profile( 'trusted-session' );
		Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id );
		ob_start();
		RunBanner::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'End now', $html );
		$this->assertStringContainsString( Actions::END_RUN, $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		RunBanner::render();
		$this->assertSame( '', (string) ob_get_clean(), 'only administrators see it' );
	}

	public function test_replace_in_post_asks_by_the_same_rule_for_plain_and_regex(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->use_profile( $this->profile( 'ask' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Hello world Hello' ) );
		$live  = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Hello world' ) );

		$this->assertNotWPError( $this->ability( 'replace-in-post', array( 'post_id' => $draft, 'find' => 'world', 'replace' => 'there' ) ), 'plain on a draft' );
		$this->assertNotWPError( $this->ability( 'replace-in-post', array( 'post_id' => $draft, 'find' => 'Hel+o', 'replace' => 'Bye', 'regex' => true ) ), 'regex on a draft' );
		$this->assertSame( 'Bye there Bye', get_post( $draft )->post_content );

		$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => 'world', 'replace' => 'there' ) ) ), 'plain on a live post' );
		$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => 'Hel+o', 'replace' => 'Bye', 'regex' => true ) ) ), 'regex on a live post' );
		$this->assertSame( 'Hello world', get_post( $live )->post_content );
	}

	public function test_replace_in_post_on_a_draft_still_asks_when_every_write_asks(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Hello' ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', array( 'post_id' => $draft, 'find' => 'Hello', 'replace' => 'Bye' ) ) ) );
		$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', array( 'post_id' => $draft, 'find' => 'Hel+o', 'replace' => 'Bye', 'regex' => true ) ) ) );

		$this->assertNotWPError( $this->ability( 'replace-in-post', array( 'post_id' => $draft, 'find' => 'Hello', 'replace' => 'Bye', 'dry_run' => true ) ), 'a preview never waits for approval' );

		$input = array( 'post_id' => $draft, 'find' => 'Hello', 'replace' => 'Bye' );
		$held  = $this->ability( 'replace-in-post', $input );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertNotWPError( $this->ability( 'replace-in-post', $input ), 'one approval is enough' );
		$this->assertSame( 'Bye', get_post( $draft )->post_content );
	}

	public function test_an_editorial_editor_gets_the_same_approval_rule_for_regex_as_for_plain_replace(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$content = "<!-- wp:paragraph -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->";
		$draft   = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $editor, 'post_content' => $content ) );
		$live    = self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $editor, 'post_content' => $content ) );

		$this->use_profile( $this->profile( 'default', array( 'preset' => Presets::EDITORIAL, 'user_id' => $editor ) ), 'editorial', 'cred-e', 'app-password', $editor );
		$this->assertNotWPError( $this->ability( 'replace-in-post', array( 'post_id' => $draft, 'find' => 'w(or)ld', 'replace' => 'there', 'regex' => true ) ) );
		$this->assertStringContainsString( '<p>Hello there</p>', get_post( $draft )->post_content );

		$preview = $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => 'w(or)ld', 'replace' => 'there', 'regex' => true, 'dry_run' => true ) );
		$this->assertNotWPError( $preview, 'a preview never waits for approval' );
		$this->assertSame( 1, $preview['replaced'] );
		$this->assertSame( 'site_switchboard_count_mismatch', $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => 'w(or)ld', 'replace' => 'there', 'regex' => true, 'expected_count' => 2 ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_unsafe_pattern', $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => str_repeat( 'a', 301 ), 'regex' => true ) )->get_error_code() );
		foreach ( array( false, true ) as $regex ) {
			$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => $regex ? 'w(or)ld' : 'world', 'replace' => 'there', 'regex' => $regex ) ) ), 'live post, regex ' . (int) $regex );
		}

		$this->use_profile( $this->profile( 'default', array( 'preset' => Presets::EDITORIAL, 'user_id' => $editor, 'approve_published_edits' => false ) ), 'editorial-2', 'cred-f', 'app-password', $editor );
		$this->assertNotWPError( $this->ability( 'replace-in-post', array( 'post_id' => $live, 'find' => 'w(or)ld', 'replace' => 'there', 'regex' => true ) ) );
		$this->assertStringContainsString( '<p>Hello there</p>', get_post( $live )->post_content );
	}

	public function test_replace_in_post_in_ask_all_writes_still_honours_the_kill_switch_and_limits_before_the_regex_runs(): void {
		global $wpdb;
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->use_profile( $this->profile( 'ask-all-writes' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Hello' ) );
		$input = array( 'post_id' => $draft, 'find' => 'Hel+o', 'replace' => 'Bye', 'regex' => true );

		$this->assertTrue( $this->approval_needed( $this->ability( 'replace-in-post', $input ) ), 'control: with nothing switched on it asks' );
		$this->assertSame( 1, $this->count_rows( 'approvals' ) );

		Settings::update( array( 'kill_switch' => true ) );
		$result = $this->ability( 'replace-in-post', $input );
		$this->assertSame( 'site_switchboard_kill_switch', $result->get_error_code() );
		$this->assertSame( 'site_switchboard_kill_switch', $this->ability( 'replace-in-post', array_merge( $input, array( 'dry_run' => true ) ) )->get_error_code() );
		Settings::update( array( 'kill_switch' => false ) );

		Settings::update( array( 'read_only_mode' => true ) );
		$this->assertSame( 'site_switchboard_forbidden', $this->ability( 'replace-in-post', $input )->get_error_code() );
		Settings::update( array( 'read_only_mode' => false ) );

		Settings::update( array( 'writes_per_session' => 1 ) );
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'session_id' => 'agent-session',
				'client_id'  => 'app-password',
				'user_id'    => $this->admin_id,
				'ability'    => 'site-switchboard/update-post',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$limited = $this->ability( 'replace-in-post', $input );
		$this->assertSame( 'site_switchboard_rate_limited', $limited->get_error_code() );
		$this->assertSame( 1, $this->count_rows( 'approvals' ), 'a refused call asks for no approval' );
		$this->assertSame( 'Hello', get_post( $draft )->post_content );
	}
}
