<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Safety\Journal;

/**
 * A site with EMPTY_TRASH_DAYS set to 0, where WordPress deletes for good
 * whatever it is told to trash. The constant is fixed once WordPress loads, so
 * each test loads its own.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Test_Trash_Off extends AbilitiesTestCase {

	public static function set_up_before_class(): void {
		putenv( 'SITE_SWITCHBOARD_TRASH_OFF=1' );
		parent::set_up_before_class();
	}

	public static function tear_down_after_class(): void {
		putenv( 'SITE_SWITCHBOARD_TRASH_OFF' );
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		$this->assertSame( 0, EMPTY_TRASH_DAYS );
		$this->grant_network_power();
	}

	private function assertStaysPut( int $id, int $change_id ): void {
		foreach ( array( false, true ) as $force ) {
			$undone = Journal::undo_change( $change_id, $force );
			$this->assertInstanceOf( \WP_Post::class, get_post( $id ), 'undoing deleted it for good' );
			$this->assertFalse( $undone );
			$this->assertSame( Journal::ERROR_TRASH_OFF, Journal::last_error() );
			$this->assertNull( Journal::get_change( $change_id )['undone_at'] );
		}
	}

	public function test_trashing_a_post_is_refused(): void {
		$id     = self::factory()->post->create();
		$result = $this->run_ability( 'trash-post', array( 'post_id' => $id ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $id ), 'the post was deleted for good' );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_trash_off', $result->get_error_code() );
		$this->assertStringContainsString( 'delete the post for good. Nothing was changed.', $result->get_error_message() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_trashing_is_refused_before_anyone_is_asked_to_approve_it(): void {
		$this->require_approval();
		$result = $this->run_ability( 'trash-post', array( 'post_id' => self::factory()->post->create() ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ), 'an approval was asked for' );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_trash_off', $result->get_error_code() );
	}

	public function test_undoing_a_created_post_leaves_it_and_says_why(): void {
		$made = $this->assertOk( $this->run_ability( 'create-post', array( 'title' => 'New' ) ) );
		$this->assertStaysPut( $made['id'], $made['change_id'] );

		$this->assertSame( array(), Journal::undo_session( (string) Journal::get_change( $made['change_id'] )['session_id'] ) );
		$this->assertSame( Journal::ERROR_TRASH_OFF, Journal::last_skipped()[0]['reason'] );
		set_transient( ActivityScreen::REPORT_TRANSIENT . get_current_user_id(), Journal::last_skipped() );
		ob_start();
		ActivityScreen::render();
		$this->assertStringContainsString( 'The Trash is turned off on this site, so undoing it would delete it for good.', (string) ob_get_clean() );
	}

	public function test_undoing_a_created_product_leaves_it(): void {
		$made = $this->assertOk( $this->run_ability( 'create-woo-product', array( 'name' => 'Mug', 'regular_price' => '5' ) ) );
		$this->assertStaysPut( $made['id'], $made['change_id'] );
	}

	public function test_undoing_a_created_coupon_leaves_it(): void {
		$made = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'mugs', 'discount_type' => 'percent', 'amount' => '5' ) ) );
		$this->assertStaysPut( $made['id'], $made['change_id'] );
	}

	public function test_a_contact_form_7_form_is_not_trashed_and_a_copy_of_it_stays(): void {
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			$this->markTestSkipped( 'Contact Form 7 is not installed in this test site.' );
		}
		$id     = (int) \WPCF7_ContactForm::get_template( array( 'title' => 'Quote' ) )->save();
		$input  = array( 'plugin' => 'contact-form-7', 'form_id' => $id );
		$result = $this->run_ability( 'set-form-status', $input + array( 'status' => 'trash' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_trash_off', $result->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );

		$input += array( 'title' => 'Copy' );
		$asked  = $this->run_ability( 'duplicate-form', $input );
		\RebelCode\SiteSwitchboard\Safety\Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
		$made = $this->assertOk( $this->run_ability( 'duplicate-form', $input ) );
		$this->assertStaysPut( $made['form_id'], $made['change_id'] );
	}

	/**
	 * Control: these set a status and never reach WordPress's trash functions.
	 */
	public function test_a_comment_marked_as_trash_is_kept_and_comes_back(): void {
		foreach ( array( 'moderate-comment' => 'action', 'update-comment' => 'status' ) as $tool => $argument ) {
			$id   = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create(), 'comment_approved' => '1' ) );
			$done = $this->assertOk( $this->run_ability( $tool, array( 'comment_id' => $id, $argument => 'trash' ) ) );
			wp_scheduled_delete();
			$this->assertSame( 'trash', get_comment( $id )->comment_approved, $tool );
			$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
			$this->assertSame( '1', get_comment( $id )->comment_approved );

			$back = $this->assertOk( $this->run_ability( $tool, array( 'comment_id' => $id, $argument => 'trash' ) ) );
			$back = $this->assertOk( $this->run_ability( $tool, array( 'comment_id' => $id, $argument => 'approve' ) ) );
			$this->assertTrue( Journal::undo_change( $back['change_id'] ) );
			$this->assertSame( 'trash', get_comment( $id )->comment_approved, 'undo puts it back among the trashed ones' );
		}
	}

	/**
	 * Control: a post trashed before the Trash was turned off.
	 */
	public function test_a_post_already_in_the_trash_can_be_restored_and_put_back(): void {
		$id   = self::factory()->post->create( array( 'post_status' => 'trash' ) );
		$done = $this->assertOk( $this->run_ability( 'restore-post', array( 'post_id' => $id ) ) );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
	}
}
