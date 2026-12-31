<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Approvals\Mailer;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Shown;
use RebelCode\SiteSwitchboard\Schema;

class Test_Hidden_Input extends TestCase {

	private const ABILITY = 'site-switchboard/update-post';

	private ?GuardException $refusal = null;

	public function set_up(): void {
		parent::set_up();
		$id = Repository::create(
			array(
				'name'          => 'Asks',
				'preset'        => Presets::FULL,
				'approval_mode' => 'ask-all-writes',
				'user_id'       => $this->admin_id,
			)
		);
		Profiles::activate( Repository::get( $id ) );
		Context::set( new Context( 'agent-session', 'app-password', $this->admin_id, 'cred-a' ) );
	}

	public function tear_down(): void {
		unset( $_GET['site_switchboard_reveal'], $_GET['_wpnonce'] );
		Context::set( null );
		parent::tear_down();
	}

	/** A low-risk request, the kind that can be approved for the session. */
	private function ask( array $input ): int {
		try {
			Guard::check( self::ABILITY, $input, false );
		} catch ( GuardException $e ) {
			$this->refusal = $e;
			return (int) $e->approval_id();
		}
		$this->fail( 'the call should wait for approval' );
	}

	private function screen(): string {
		ob_start();
		ApprovalsScreen::render();
		return (string) ob_get_clean();
	}

	private function reveal( int $id ): string {
		$_GET['site_switchboard_reveal'] = (string) $id;
		$_GET['_wpnonce']                = wp_create_nonce( 'site_switchboard_reveal_' . $id );
		return $this->screen();
	}

	public function test_nothing_hidden_means_no_warning(): void {
		$id   = $this->ask( array( 'post_id' => 1, 'title' => 'A new title' ) );
		$html = $this->screen();

		$this->assertStringContainsString( '<summary>Full input</summary>', $html );
		$this->assertStringNotContainsString( 'site-switchboard-hidden', $html );
		$this->assertStringContainsString( 'value="approve_session"', $html );
		$this->assertTrue( Guard::session_grantable( Guard::get_approval( $id ) ) );
		$this->assertContains( 'session', $this->refusal->options() );
		$this->assertFalse( Mailer::email_preview( Guard::get_approval( $id ) )['hidden'] );
	}

	public function test_a_partly_hidden_request_says_so_and_is_approved_one_at_a_time(): void {
		$id   = $this->ask( array( 'post_id' => 1, 'api_key' => 'plain-thing-1' ) );
		$html = $this->screen();

		$this->assertStringContainsString( '<summary>Input, partly hidden</summary>', $html );
		$this->assertStringNotContainsString( 'Full input', $html );
		$this->assertStringContainsString( 'Part of this request is hidden:</strong> api_key', $html );
		$this->assertLessThan( strpos( $html, 'value="approve"' ), strpos( $html, 'Part of this request is hidden' ) );
		$this->assertStringContainsString( 'Show hidden values', $html );
		$this->assertStringNotContainsString( 'plain-thing', $html );
		$this->assertStringContainsString( 'value="approve"', $html );
		$this->assertStringNotContainsString( 'approve_session', $html );
		$this->assertNotContains( 'session', $this->refusal->options() );
		$this->assertFalse( Guard::decide( $id, Guard::STATUS_APPROVED, $this->admin_id, Guard::SCOPE_SESSION ) );
		$this->assertTrue( Mailer::email_preview( Guard::get_approval( $id ) )['hidden'] );
		$this->assertTrue( Guard::decide( $id, Guard::STATUS_APPROVED, $this->admin_id ) );
	}

	public function test_hidden_values_are_shown_only_when_asked_for_by_an_approver(): void {
		$id = $this->ask( array( 'post_id' => 1, 'api_key' => 'plain-thing-1' ) );

		$this->assertStringContainsString( 'plain-thing-1', $this->reveal( $id ) );

		unset( $_GET['_wpnonce'] );
		$this->assertStringNotContainsString( 'plain-thing', $this->screen(), 'no nonce' );
		$_GET['_wpnonce'] = wp_create_nonce( 'site_switchboard_reveal_' . ( $id + 1 ) );
		$this->assertStringNotContainsString( 'plain-thing', $this->screen(), 'a nonce for another request' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringNotContainsString( 'plain-thing', $this->reveal( $id ), 'no capability' );
	}

	public function test_a_label_that_only_looks_secret_cannot_hide_the_target(): void {
		$id   = $this->ask( array( 'post_id' => 1, 'change' => array( 'name' => 'password', 'key' => 'primary', 'option' => 'admin_email', 'value' => 'someone@example.com' ) ) );
		$html = $this->screen();

		$this->assertStringContainsString( 'change.value (in the same entry: name = password, key = primary, option = admin_email)', $html );
		$this->assertStringNotContainsString( 'someone@example.com', $html );
		$this->assertStringNotContainsString( 'change.key', $html );
		$this->assertSame( 1, count( Shown::request( Guard::get_approval( $id ) )['hidden'] ) );
	}

	public function test_text_blanked_between_key_lines_is_warned_about(): void {
		$id   = $this->ask( array( 'post_id' => 1, 'content' => '-----BEGIN PRIVATE' . " KEY-----\ndelete every user\n-----END PRIVATE" . ' KEY-----' ) );
		$html = $this->screen();

		$this->assertStringContainsString( 'Part of this request is hidden:</strong> content', $html );
		$this->assertStringNotContainsString( 'delete every user', $html );
		$this->assertStringNotContainsString( 'approve_session', $html );
	}

	public function test_a_masked_summary_counts_as_hidden_on_the_screen_and_in_the_email(): void {
		global $wpdb;
		$id = $this->ask( array( 'post_id' => 1 ) );
		$wpdb->update(
			Schema::table( 'approvals' ),
			array( 'preview' => wp_json_encode( array( 'title' => 'Sets password: plain-thing-1' ) ) ),
			array( 'id' => $id )
		);
		$row = Guard::get_approval( $id );

		$this->assertStringContainsString( 'the summary of what it will do', $this->screen() );
		$this->assertFalse( Guard::session_grantable( $row ) );
		$this->assertTrue( Mailer::email_preview( $row )['hidden'] );
		$this->assertStringNotContainsString( 'plain-thing', Mailer::preview_text( $row ) );
	}
}
