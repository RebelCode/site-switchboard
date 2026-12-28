<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Guard extends TestCase {

	private function reason_for( callable $call ): ?GuardException {
		try {
			$call();
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	public function test_allows_a_plain_write_by_default(): void {
		Guard::check( 'site-switchboard/update-post', array( 'post_id' => 1 ), false );
		$this->assertSame( 0, $this->count_rows( 'audit', "event = 'guard_refused'" ) );
	}

	public function test_kill_switch_refuses_every_write(): void {
		Settings::update( array( 'kill_switch' => true ) );

		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/update-post', array( 'post_id' => 1 ), false ) );

		$this->assertInstanceOf( GuardException::class, $e );
		$this->assertSame( GuardException::KILL_SWITCH, $e->reason() );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'guard_refused'" ) );
	}

	public function test_kill_switch_wins_over_approval(): void {
		Settings::update( array( 'kill_switch' => true ) );
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 1 ), true ) );
		$this->assertSame( GuardException::KILL_SWITCH, $e->reason() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_destructive_call_creates_pending_approval(): void {
		$input = array(
			'post_id' => 7,
			'force'   => true,
		);

		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );

		$this->assertInstanceOf( GuardException::class, $e );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $e->reason() );
		$this->assertGreaterThan( 0, $e->approval_id() );

		$row = Guard::get_approval( (int) $e->approval_id() );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 'site-switchboard/delete-post', $row['ability'] );
		$this->assertSame( 'test-session', $row['session_id'] );
		$this->assertSame( (string) $this->admin_id, (string) $row['user_id'] );
		$this->assertSame( 1, $this->count_rows( 'audit', "event = 'approval_requested'" ) );
		$error = $e->to_wp_error();
		$this->assertSame( 'site_switchboard_approval_required', $error->get_error_code() );
		$this->assertSame( $e->approval_id(), $error->get_error_data()['approval_id'] );
	}

	public function test_repeat_of_pending_call_reuses_its_approval(): void {
		$first  = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 7 ), true ) );
		$second = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 7 ), true ) );
		$this->assertSame( $first->approval_id(), $second->approval_id() );
		$this->assertSame( 1, $this->count_rows( 'approvals' ) );
	}

	public function test_approved_call_runs_once(): void {
		$input = array(
			'b' => 2,
			'a' => 1,
		);
		$e     = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );
		$this->assertTrue( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id ) );

		// Key order must not matter.
		Guard::check(
			'site-switchboard/delete-post',
			array(
				'a' => 1,
				'b' => 2,
			),
			true
		);
		$this->assertSame( 'executed', Guard::get_approval( (int) $e->approval_id() )['status'] );

		$again = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $again->reason() );
		$this->assertNotSame( $e->approval_id(), $again->approval_id() );
	}

	public function test_rejected_call_is_not_run(): void {
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 9 ), true ) );
		Guard::decide( (int) $e->approval_id(), 'rejected', $this->admin_id );
		$again = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 9 ), true ) );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $again->reason() );
	}

	public function test_an_approval_is_not_consumed_by_another_application_password_of_the_same_user(): void {
		$input = array( 'post_id' => 7 );
		Context::set( new Context( 's-a', 'app-password:uuid-a', $this->admin_id, 'cred-a' ) );
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );
		Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id );

		Context::set( new Context( 's-b', 'app-password:uuid-b', $this->admin_id, 'cred-b' ) );
		$other = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $other->reason(), 'the second password asks for its own approval' );
		$this->assertNotSame( $e->approval_id(), $other->approval_id() );

		Context::set( new Context( 's-a', 'app-password:uuid-a', $this->admin_id, 'cred-a' ) );
		Guard::check( 'site-switchboard/delete-post', $input, true );
		$this->assertSame( 'executed', Guard::get_approval( (int) $e->approval_id() )['status'], 'control: the password that was asked can use it' );
	}

	public function test_an_approval_belongs_to_the_profile_it_was_requested_under(): void {
		global $wpdb;
		$input = array( 'post_id' => 9 );
		$e     = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );
		Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id );
		$wpdb->update( \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ), array( 'profile_id' => 99 ), array( 'id' => (int) $e->approval_id() ) );

		$again = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', $input, true ) );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $again->reason() );
	}

	public function test_destructive_call_passes_when_approval_setting_is_off(): void {
		$this->trust_all();
		Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 7 ), true );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_disabled_ability_is_forbidden(): void {
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/update-post' ) ) );
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/update-post', array(), false ) );
		$this->assertSame( GuardException::FORBIDDEN, $e->reason() );
	}

	public function test_per_minute_limit(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 2 ) );
		Guard::check( 'site-switchboard/update-post', array(), false );
		Guard::check( 'site-switchboard/update-post', array(), false );
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/update-post', array(), false ) );
		$this->assertSame( GuardException::RATE_LIMITED, $e->reason() );
	}

	public function test_per_session_write_limit(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		Guard::check( 'site-switchboard/update-post', array(), false );
		Journal::record( 'site-switchboard/update-post', 'option', 'site_switchboard_test', null, array( 'exists' => true ) );
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/update-post', array(), false ) );
		$this->assertSame( GuardException::RATE_LIMITED, $e->reason() );
	}

	public function test_stale_approvals_expire(): void {
		global $wpdb;
		$e = $this->reason_for( static fn() => Guard::check( 'site-switchboard/delete-post', array( 'post_id' => 3 ), true ) );
		$wpdb->update( \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $e->approval_id() ) );
		$this->assertSame( 1, Guard::expire_stale() );
		$this->assertSame( 'expired', Guard::get_approval( (int) $e->approval_id() )['status'] );
		$this->assertFalse( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id ) );
	}
}
