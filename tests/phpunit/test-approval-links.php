<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Approvals\Endpoint;
use RebelCode\SiteSwitchboard\Approvals\Links;
use RebelCode\SiteSwitchboard\Approvals\Mailer;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Privacy;
use RebelCode\SiteSwitchboard\Safety\Tier;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Approval_Links extends TestCase {

	private const CLIENT = 'client@example.com';

	/** @var array<int,array<string,mixed>> */
	private array $mails = array();

	private string $owner_email = '';

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . Schema::table( 'approval_links' ) . '`' );
		Guard::end_call();
		wp_clear_scheduled_hook( Mailer::HOOK );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 254 );
		$this->owner_email      = get_userdata( $this->admin_id )->user_email;
		Settings::update(
			array(
				'approval_email'          => true,
				'approval_email_users'    => array( $this->admin_id ),
				'approval_email_external' => array( self::CLIENT ),
			)
		);
		$profile = Repository::get(
			Repository::create(
				array(
					'name'          => 'Client agent',
					'preset'        => Presets::FULL,
					'approval_mode' => 'ask-all-writes',
					'user_id'       => $this->admin_id,
				)
			)
		);
		Profiles::activate( $profile );
		Context::set( new Context( 'sess-mail', 'app-password', $this->admin_id, 'cred-mail' ) );
	}

	public function tear_down(): void {
		Guard::end_call();
		wp_clear_scheduled_hook( Mailer::HOOK );
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private function request( string $ability, bool $destructive, bool $forced = false, array $input = array() ): int {
		Guard::end_call();
		try {
			Guard::check( $ability, $input ? $input : array( 'n' => wp_rand() ), $destructive, $forced );
		} catch ( GuardException $e ) {
			return (int) $e->approval_id();
		}
		$this->fail( 'The call was not held for approval.' );
	}

	private function low(): int {
		return $this->request( 'site-switchboard/update-post', false );
	}

	private function destructive(): int {
		return $this->request( 'site-switchboard/delete-post', true );
	}

	private function forced(): int {
		return $this->request( 'site-switchboard/create-woo-refund', true, true );
	}

	private function bridged(): int {
		return $this->request( 'other-plugin/tag-item', false );
	}

	private function token( int $approval_id, string $action, string $recipient = self::CLIENT, int $user_id = 0 ): string {
		return Links::create( $approval_id, $action, $recipient, $user_id, time() + HOUR_IN_SECONDS );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function get( string $token ): array {
		return Endpoint::process( 'GET', array( 'k' => $token ) );
	}

	/**
	 * Opens the link, then submits the confirmation form it shows.
	 *
	 * @return array<string,mixed>
	 */
	private function confirm( string $token ): array {
		$page = $this->get( $token );
		$this->assertSame( 'confirm', $page['state'], $page['message'] );
		return Endpoint::process(
			'POST',
			array(
				'k'        => $page['form']['k'],
				'decision' => $page['form']['decision'],
				'_wpnonce' => $page['form']['nonce'],
			)
		);
	}

	private function status( int $approval_id ): string {
		return (string) Guard::get_approval( $approval_id )['status'];
	}

	/**
	 * @return array<string,string> action => token, from the links in the last email to $to.
	 */
	private function tokens_in_mail( string $to ): array {
		$tokens = array();
		foreach ( array_reverse( $this->mails ) as $mail ) {
			if ( (array) $mail['to'] !== array( $to ) ) {
				continue;
			}
			preg_match_all( '#href="([^"]*action=' . Endpoint::ACTION . '[^"]*)"[^>]*>([^<]+)<#', $mail['message'], $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$query = array();
				wp_parse_str( (string) wp_parse_url( html_entity_decode( $match[1] ), PHP_URL_QUERY ), $query );
				$tokens[ trim( html_entity_decode( $match[2] ) ) ] = rawurldecode( (string) $query['k'] );
			}
			break;
		}
		return $tokens;
	}

	public function test_a_link_stores_only_a_hash_of_its_token(): void {
		global $wpdb;
		$token = $this->token( $this->low(), Links::APPROVE );
		$this->assertMatchesRegularExpression( '/^\d+\.[A-Za-z0-9_-]{32}$/', $token );
		list( $id, $secret ) = explode( '.', $token );
		$row                 = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'approval_links' ), (int) $id ), ARRAY_A );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $row['token_hash'] );
		$this->assertStringNotContainsString( $secret, implode( '|', array_map( 'strval', $row ) ) );
		$this->assertNotSame( hash( 'sha256', $secret ), $row['token_hash'], 'keyed, not a plain hash' );
		$this->assertNotNull( Links::check( $token ) );
		$this->assertNull( Links::check( $id . '.' . strrev( $secret ) ) );
		$this->assertNull( Links::check( $token . 'x' ) );
		$this->assertNull( Links::check( '' ) );
	}

	public function test_a_token_is_bound_to_its_approval_action_recipient_and_expiry(): void {
		global $wpdb;
		$first   = $this->low();
		$second  = $this->low();
		$approve = $this->token( $first, Links::APPROVE );
		$reject  = $this->token( $first, Links::REJECT );
		$other   = $this->token( $second, Links::APPROVE );
		$secret  = explode( '.', $approve )[1];

		$this->assertNull( Links::check( $approve, Links::REJECT ), 'an approve token cannot reject' );
		$this->assertNull( Links::check( explode( '.', $reject )[0] . '.' . $secret ), 'nor be used on the reject link' );
		$this->assertNull( Links::check( explode( '.', $other )[0] . '.' . $secret ), 'nor on another approval' );

		$table = Schema::table( 'approval_links' );
		$id    = (int) explode( '.', $approve )[0];
		$swaps = array(
			'approval_id' => array( '%d', $second ),
			'action'      => array( '%s', Links::REJECT ),
			'recipient'   => array( '%s', 'someone@example.com' ),
			'expires_at'  => array( '%s', gmdate( 'Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS ) ),
		);
		foreach ( $swaps as $column => list( $format, $value ) ) {
			$before = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE id = %d', $column, $table, $id ) );
			$wpdb->update( $table, array( $column => $value ), array( 'id' => $id ), array( $format ), array( '%d' ) );
			$this->assertNull( Links::check( $approve ), 'changing ' . $column . ' breaks the signature' );
			$wpdb->update( $table, array( $column => $before ), array( 'id' => $id ), array( $format ), array( '%d' ) );
		}
		$this->assertNotNull( Links::check( $approve, Links::APPROVE ), 'control: the untouched token still checks' );

		$page = Endpoint::process( 'POST', array( 'k' => $approve, 'decision' => Links::REJECT, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . $id ) ) );
		$this->assertSame( 'invalid', $page['state'] );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $first ) );
	}

	public function test_a_token_expires(): void {
		$now = time();
		$this->hold_clock( $now );
		$approval = $this->low();
		$this->assertSame( '', Links::create( $approval, Links::APPROVE, self::CLIENT, 0, $now ) );
		$token = Links::create( $approval, Links::APPROVE, self::CLIENT, 0, $now + 1 );
		$this->assertNotNull( Links::check( $token ), 'control: valid until it expires' );
		$this->hold_clock( $now + 1 );
		$this->assertNull( Links::check( $token ) );
		$this->assertSame( 'invalid', $this->get( $token )['state'] );

		$moved = $this->token( $approval, Links::APPROVE );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d', Schema::table( 'approval_links' ), gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), (int) explode( '.', $moved )[0] ) );
		$this->assertNull( Links::check( $moved ), 'the expiry is signed, so it can\'t be extended in the table' );
	}

	public function test_link_expiry_never_outlives_the_approval(): void {
		Settings::update( array( 'approval_ttl' => 2 * HOUR_IN_SECONDS ) );
		$row = Guard::get_approval( $this->low() );
		$this->assertLessThanOrEqual( strtotime( $row['created_at'] . ' UTC' ) + 2 * HOUR_IN_SECONDS, Mailer::link_expiry( $row ) );
		$short = static function () {
			return 10 * MINUTE_IN_SECONDS;
		};
		add_filter( 'site_switchboard_approval_link_ttl', $short );
		$this->assertLessThanOrEqual( time() + 10 * MINUTE_IN_SECONDS, Mailer::link_expiry( $row ) );
		remove_filter( 'site_switchboard_approval_link_ttl', $short );
	}

	public function test_opening_a_link_never_acts(): void {
		$approval = $this->low();
		$token    = $this->token( $approval, Links::APPROVE );
		for ( $i = 0; $i < 3; $i++ ) {
			$page = $this->get( $token );
			$this->assertSame( 'confirm', $page['state'] );
		}
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
		$this->assertNotNull( Links::check( $token ), 'a prefetch does not spend the link' );
		$this->assertSame( 'POST', $this->post_form_method( $page ) );

		$reject = $this->token( $approval, Links::REJECT );
		$this->assertSame( 'confirm', $this->get( $reject )['state'] );
		$this->assertSame( 'confirm', Endpoint::process( 'HEAD', array( 'k' => $reject ) )['state'] );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
	}

	/**
	 * @param array<string,mixed> $page
	 */
	private function post_form_method( array $page ): string {
		$html = Endpoint::render( $page );
		$this->assertSame( 1, preg_match( '#<form method="([a-z]+)"#', $html, $m ) );
		return strtoupper( $m[1] );
	}

	public function test_the_post_needs_a_valid_nonce(): void {
		$approval = $this->low();
		$token    = $this->token( $approval, Links::APPROVE );
		foreach ( array( '', 'bad', wp_create_nonce( Endpoint::ACTION . '_999999' ) ) as $nonce ) {
			$page = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => Links::APPROVE, '_wpnonce' => $nonce ) );
			$this->assertSame( 'nonce', $page['state'] );
			$this->assertSame( 403, $page['code'] );
		}
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
		$this->assertNotNull( Links::check( $token ) );

		$this->assertSame( 'done', $this->confirm( $token )['state'] );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );
	}

	public function test_a_link_works_once_and_bad_tokens_all_get_the_same_page(): void {
		$approval = $this->low();
		$token    = $this->token( $approval, Links::APPROVE );
		$sibling  = $this->token( $approval, Links::REJECT );
		$this->assertSame( 'done', $this->confirm( $token )['state'] );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );

		$expired = $this->token( $this->low(), Links::APPROVE );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d', Schema::table( 'approval_links' ), gmdate( 'Y-m-d H:i:s', time() - 5 ), (int) explode( '.', $expired )[0] ) );

		$used  = Endpoint::render( $this->get( $token ) );
		$pages = array(
			'used'    => $used,
			'sibling' => Endpoint::render( $this->get( $sibling ) ),
			'expired' => Endpoint::render( $this->get( $expired ) ),
			'wrong'   => Endpoint::render( $this->get( explode( '.', $token )[0] . '.' . str_repeat( 'A', 32 ) ) ),
			'unknown' => Endpoint::render( $this->get( '999999.' . str_repeat( 'B', 32 ) ) ),
			'garbage' => Endpoint::render( $this->get( '<script>' ) ),
		);
		foreach ( $pages as $label => $html ) {
			$this->assertSame( $used, $html, $label );
		}
		$this->assertStringContainsString( 'can&#039;t be used', $used );
		$this->assertStringNotContainsString( 'update-post', $used, 'nothing about the approval leaks' );
		$this->assertSame( 403, $this->get( $sibling )['code'] );

		$again = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => Links::APPROVE, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
		$this->assertSame( 'invalid', $again['state'] );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );
	}

	public function test_an_approval_decided_elsewhere_shows_its_status(): void {
		$approval = $this->low();
		$token    = $this->token( $approval, Links::APPROVE );
		Guard::decide( $approval, Guard::STATUS_REJECTED, $this->admin_id );
		$page = $this->get( $token );
		$this->assertSame( 'decided', $page['state'] );
		$this->assertStringContainsString( 'already rejected', $page['message'] );
		$this->assertNull( $page['form'] );
	}

	public function test_failed_token_checks_are_rate_limited_per_link_and_address(): void {
		$limit = static function () {
			return 5;
		};
		add_filter( 'site_switchboard_approval_link_rate', $limit );
		$token = $this->token( $this->low(), Links::APPROVE );
		$id    = explode( '.', $token )[0];
		$other = $this->token( $this->low(), Links::APPROVE );

		for ( $i = 0; $i < 8; $i++ ) {
			$this->assertSame( 'confirm', $this->get( $token )['state'], 'opening a good link never counts' );
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'invalid', $this->get( $id . '.' . str_repeat( 'C', 32 ) )['state'] );
		}
		$page = $this->get( $token );
		$this->assertSame( 'limited', $page['state'], 'once guessing at a link fails too often, that link waits for this address' );
		$this->assertSame( 429, $page['code'] );
		$this->assertSame( 'confirm', $this->get( $other )['state'], 'other links are unaffected' );

		$_SERVER['REMOTE_ADDR'] = '192.0.2.77';
		$this->assertSame( 'confirm', $this->get( $token )['state'], 'another address is unaffected' );
		remove_filter( 'site_switchboard_approval_link_rate', $limit );
	}

	public function test_a_bad_nonce_counts_as_a_failure(): void {
		$limit = static function () {
			return 2;
		};
		add_filter( 'site_switchboard_approval_link_rate', $limit );
		$token = $this->token( $this->low(), Links::APPROVE );
		for ( $i = 0; $i < 2; $i++ ) {
			$this->assertSame( 'nonce', Endpoint::process( 'POST', array( 'k' => $token, 'decision' => Links::APPROVE, '_wpnonce' => 'bad' ) )['state'] );
		}
		$this->assertSame( 'limited', $this->get( $token )['state'] );
		remove_filter( 'site_switchboard_approval_link_rate', $limit );
	}

	public function test_a_site_users_link_never_decides_even_low_risk_requests(): void {
		wp_set_current_user( $this->admin_id );
		foreach ( array( 'low' => $this->low(), 'bridged' => $this->bridged() ) as $label => $approval ) {
			foreach ( Links::ACTIONS as $action ) {
				$token = $this->token( $approval, $action, $this->owner_email, $this->admin_id );
				$page  = $this->get( $token );
				$this->assertSame( 'refused', $page['state'], $label . ' ' . $action );
				$this->assertNull( $page['form'] );
				$this->assertStringContainsString( 'site_switchboard_highlight=', $page['link'] );
				$post = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => $action, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
				$this->assertSame( 'refused', $post['state'] );
			}
			$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ), $label );
		}
	}

	public function test_external_approvers_decide_only_low_risk_requests(): void {
		$low = $this->low();
		$this->assertSame( 'done', $this->confirm( $this->token( $low, Links::APPROVE ) )['state'] );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $low ) );

		wp_set_current_user( 0 );
		$bridged = $this->bridged();
		$token   = $this->token( $bridged, Links::APPROVE );
		$this->assertSame( 'refused', $this->get( $token )['state'], 'another plugin\'s change' );
		$post = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => Links::APPROVE, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
		$this->assertSame( 'refused', $post['state'] );
		$this->assertFalse( Guard::decide_by_link( $bridged, Guard::STATUS_APPROVED, 0, self::CLIENT ) );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $bridged ) );

		$this->assertTrue( Guard::decide( $bridged, Guard::STATUS_APPROVED, $this->admin_id ), 'control: an administrator decides it on the Approvals screen' );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $bridged ) );
	}

	public function test_an_external_address_that_belongs_to_a_site_user_gets_no_sign_in_free_link(): void {
		$editor = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'colleague@example.com' ) );
		Settings::update( array( 'approval_email_users' => array(), 'approval_email_external' => array( 'Colleague@Example.com', self::CLIENT ) ) );

		$by_email = array();
		foreach ( Mailer::recipients() as $recipient ) {
			$by_email[ strtolower( $recipient['email'] ) ] = $recipient['user_id'];
		}
		$this->assertSame( $editor, $by_email['colleague@example.com'] );
		$this->assertSame( 0, $by_email[ self::CLIENT ] );
		$this->assertSame( array(), Mailer::actions_for( array( 'tier' => 'low' ), $by_email['colleague@example.com'] ) );
	}

	public function test_external_approvers_are_refused_destructive_and_forced_requests_by_default(): void {
		wp_set_current_user( 0 );
		foreach ( array( 'destructive' => $this->destructive(), 'always' => $this->forced() ) as $label => $approval ) {
			foreach ( array( Links::APPROVE, Links::REJECT ) as $action ) {
				$token = $this->token( $approval, $action );
				$page  = $this->get( $token );
				$this->assertSame( 'refused', $page['state'], $label . ' ' . $action );
				$this->assertNull( $page['form'] );
				$this->assertSame( '', $page['link'], 'no wp-admin link for an outside approver' );
				$post = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => $action, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
				$this->assertSame( 'refused', $post['state'] );
			}
			$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ), $label );
		}

		wp_set_current_user( $this->admin_id );
		$user = $this->token( $this->destructive(), Links::APPROVE, $this->owner_email, $this->admin_id );
		$page = $this->get( $user );
		$this->assertSame( 'refused', $page['state'], 'a site user decides destructive changes on the Approvals screen' );
		$this->assertStringContainsString( 'site_switchboard_highlight=', $page['link'] );
	}

	public function test_an_old_setting_cannot_let_external_approvers_decide_destructive_or_forced_requests(): void {
		$stored = get_option( Settings::OPTION, array() );
		$stored['approval_email_external_destructive'] = true;
		update_option( Settings::OPTION, $stored );
		wp_set_current_user( 0 );
		$destructive = $this->destructive();
		$forced      = $this->forced();
		foreach ( array( $destructive, $forced ) as $approval ) {
			$token = $this->token( $approval, Links::APPROVE );
			$this->assertSame( 'refused', $this->get( $token )['state'] );
			$post = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => Links::APPROVE, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
			$this->assertSame( 'refused', $post['state'] );
			$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
		}
		$this->assertFalse( Guard::decide_by_link( $destructive, Guard::STATUS_APPROVED, 0, self::CLIENT ), 'Guard refuses a link decision on a destructive request too' );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $destructive ) );
	}

	public function test_an_agent_reading_the_approvers_mail_cannot_approve_without_their_session(): void {
		$approval = $this->low();
		Mailer::flush();
		$this->assertSame( array(), $this->tokens_in_mail( $this->owner_email ), 'the owner\'s email carries no decision link' );
		$this->assertStringContainsString( 'site_switchboard_highlight=' . $approval, $this->mails[0]['message'], 'it links to the Approvals screen' );
		$this->assertArrayHasKey( 'Approve', $this->tokens_in_mail( self::CLIENT ), 'control: the outside approver\'s email does carry one' );
		$token = $this->token( $approval, Links::APPROVE, $this->owner_email, $this->admin_id );

		wp_set_current_user( 0 );
		$page = $this->get( $token );
		$this->assertSame( 'login', $page['state'], 'opening the link signed out goes to the login screen' );
		$this->assertNull( $page['form'] );
		$this->assertNull( $page['approval'], 'nothing about the request shows without the session' );
		$this->assertStringContainsString( 'wp-login.php', $page['redirect'] );
		$this->assertStringContainsString( rawurlencode( Endpoint::ACTION ), $page['redirect'], 'and comes back to the link after signing in' );

		$forged = Endpoint::process( 'POST', array( 'k' => $token, 'decision' => Links::APPROVE, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
		$this->assertSame( 'login', $forged['state'], 'a POST without the session decides nothing' );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
		$this->assertNotNull( Links::check( $token ), 'the link is not spent' );

		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $other );
		$this->assertSame( 'wrong_user', $this->get( $token )['state'], 'another signed-in user cannot use it' );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );

		wp_set_current_user( $this->admin_id );
		$page = $this->get( $token );
		$this->assertSame( 'refused', $page['state'], 'signed in, an older link points to the Approvals screen' );
		$this->assertStringContainsString( 'site_switchboard_highlight=' . $approval, $page['link'] );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
	}

	public function test_a_removed_approver_or_a_disabled_feature_stops_old_links(): void {
		$approval = $this->low();
		$token    = $this->token( $approval, Links::APPROVE );
		Settings::update( array( 'approval_email_external' => array() ) );
		$this->assertSame( 'refused', $this->get( $token )['state'] );
		Settings::update(
			array(
				'approval_email_external' => array( self::CLIENT ),
				'approval_email'          => false,
			)
		);
		$this->assertSame( 'refused', $this->get( $token )['state'] );
		Settings::update( array( 'approval_email' => true ) );
		$this->assertSame( 'confirm', $this->get( $token )['state'], 'control' );

		$editor = self::factory()->user->create( array( 'role' => 'editor', 'user_email' => 'ed@example.com' ) );
		Settings::update( array( 'approval_email_users' => array( $this->admin_id, $editor ) ) );
		$this->assertSame( array( $this->owner_email, self::CLIENT ), wp_list_pluck( Mailer::recipients(), 'email' ), 'users without the capability never receive links' );
		wp_set_current_user( $editor );
		$this->assertSame( 'refused', $this->get( $this->token( $approval, Links::APPROVE, 'ed@example.com', $editor ) )['state'] );
	}

	public function test_links_never_offer_or_grant_a_session_approval(): void {
		global $wpdb;
		$low = Guard::get_approval( $this->low() );
		$this->assertTrue( Guard::session_grantable( $low ), 'precondition: the screen could grant a session for it' );
		$this->assertSame( array( Links::APPROVE, Links::REJECT ), Mailer::actions_for( $low, 0 ) );
		$this->assertSame( array(), Mailer::actions_for( $low, $this->admin_id ), 'a site user decides on the Approvals screen' );
		$this->assertSame( array(), Mailer::actions_for( Guard::get_approval( $this->bridged() ), $this->admin_id ) );
		$this->assertSame( array(), Mailer::actions_for( Guard::get_approval( $this->bridged() ), 0 ) );
		$this->assertSame( array(), Mailer::actions_for( Guard::get_approval( $this->destructive() ), $this->admin_id ) );
		$this->assertSame( '', Links::create( (int) $low['id'], 'approve_session', self::CLIENT, 0, time() + HOUR_IN_SECONDS ), 'no session link can be made' );

		$wpdb->insert(
			Schema::table( 'approval_links' ),
			array(
				'approval_id' => (int) $low['id'],
				'action'      => 'approve_session',
				'recipient'   => self::CLIENT,
				'user_id'     => 0,
				'token_hash'  => str_repeat( 'a', 64 ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'  => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);
		$this->assertSame( 'invalid', $this->get( $wpdb->insert_id . '.' . str_repeat( 'D', 32 ) )['state'] );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( (int) $low['id'] ) );
	}

	public function test_a_link_approval_is_for_one_call_only(): void {
		global $wpdb;
		$approval = $this->low();
		wp_set_current_user( 0 );
		$this->assertSame( 'done', $this->confirm( $this->token( $approval, Links::APPROVE ) )['state'] );
		$this->assertSame( Guard::SCOPE_ONCE, Guard::get_approval( $approval )['scope'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE approval_id = %d', Schema::table( 'grants' ), $approval ) ) );
		wp_set_current_user( $this->admin_id );
		$this->assertNotSame( 0, $this->request_or_zero( 'site-switchboard/update-post-meta' ), 'the session\'s next low-risk call still asks' );
	}

	private function request_or_zero( string $ability ): int {
		Guard::end_call();
		try {
			Guard::check( $ability, array( 'n' => wp_rand() ), false );
		} catch ( GuardException $e ) {
			return (int) $e->approval_id();
		}
		return 0;
	}

	public function test_the_decision_records_who_and_how_in_the_row_and_the_audit_log(): void {
		global $wpdb;
		$approval = $this->low();
		wp_set_current_user( 0 );
		$this->confirm( $this->token( $approval, Links::REJECT ) );
		$row = Guard::get_approval( $approval );
		$this->assertSame( 'email', $row['decided_via'] );
		$this->assertSame( self::CLIENT, $row['decided_email'] );
		$this->assertSame( '0', (string) $row['decided_by'] );
		$audit = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s ORDER BY id DESC LIMIT 1', Schema::table( 'audit' ), 'approval_rejected' ) ), true );
		$this->assertSame( $approval, $audit['approval_id'] );
		$this->assertSame( 'email', $audit['decided_via'] );
		$this->assertSame( self::CLIENT, $audit['recipient'] );

		$screen = $this->low();
		Guard::decide( $screen, Guard::STATUS_APPROVED, $this->admin_id );
		$this->assertSame( '', Guard::get_approval( $screen )['decided_via'] );
	}

	public function test_new_requests_are_grouped_into_one_email_per_approver_after_a_short_delay(): void {
		$this->low();
		$this->assertSame( array(), $this->mails, 'nothing is sent while the request is made' );
		$next = wp_next_scheduled( Mailer::HOOK );
		$this->assertNotFalse( $next );
		$this->assertGreaterThan( time(), $next );
		$this->low();
		$this->bridged();
		$this->assertSame( $next, wp_next_scheduled( Mailer::HOOK ), 'later requests join the scheduled send' );

		$this->assertSame( 2, Mailer::flush() );
		$this->assertCount( 2, $this->mails );
		$this->assertSame( array( $this->owner_email ), (array) $this->mails[0]['to'] );
		$this->assertSame( array( self::CLIENT ), (array) $this->mails[1]['to'] );
		$this->assertStringContainsString( '3 changes waiting for approval', $this->mails[0]['subject'] );
		$this->assertSame( 2, substr_count( $this->mails[1]['message'], '>Approve<' ), 'the outside approver gets buttons for the low-risk requests only' );
		$this->assertSame( 0, substr_count( $this->mails[0]['message'], '>Approve<' ), 'the site user decides on the Approvals screen' );
		$this->assertSame( 3, substr_count( $this->mails[0]['message'], '>Review in WordPress<' ) );

		$this->assertSame( 0, Mailer::flush(), 'each request is emailed once' );
		$this->assertCount( 2, $this->mails );

		$this->mails = array();
		$this->low();
		Mailer::flush();
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( 'Approval needed: site-switchboard/update-post', $this->mails[0]['subject'] );

		$this->mails = array();
		$this->request( 'site-switchboard/update-post', false, false, array( 'same' => 1 ) );
		Mailer::flush();
		$this->request( 'site-switchboard/update-post', false, false, array( 'same' => 1 ) );
		$this->assertSame( 0, Mailer::flush(), 'repeating a pending call does not email again' );
		$this->assertCount( 2, $this->mails );
	}

	public function test_nothing_is_queued_while_the_feature_is_off(): void {
		Settings::update( array( 'approval_email' => false ) );
		$this->low();
		$this->assertFalse( wp_next_scheduled( Mailer::HOOK ) );
		Settings::update( array( 'approval_email' => true ) );
		$this->assertSame( 0, Mailer::flush() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_requests_decided_before_the_send_are_left_out(): void {
		$decided = $this->low();
		$this->destructive();
		Guard::decide( $decided, Guard::STATUS_APPROVED, $this->admin_id );
		Mailer::flush();
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( 'site-switchboard/delete-post', $this->mails[0]['subject'] );
	}

	public function test_the_email_links_match_what_each_approver_may_do(): void {
		$this->low();
		$this->destructive();
		Mailer::flush();
		$owner  = $this->mails[0]['message'];
		$client = $this->mails[1]['message'];

		$this->assertStringNotContainsString( 'for this session', $client );
		$this->assertStringNotContainsString( 'for this session', $owner );
		$this->assertSame( 1, substr_count( $client, '>Approve<' ), 'only the low-risk request gets buttons for the client' );
		$this->assertStringContainsString( 'Anyone who can read this email can use them', $client );
		$this->assertStringContainsString( 'signed in to WordPress, on the Approvals screen', $owner );
		$this->assertStringContainsString( 'A site administrator approves changes like this', $client );
		$this->assertStringNotContainsString( 'wp-admin/admin.php', $client );

		$this->assertSame( 0, substr_count( $owner, '>Approve<' ), 'a site user decides signed in, never from the email' );
		$this->assertStringContainsString( 'site_switchboard_highlight=', $owner );
		$this->assertStringContainsString( '>Review in WordPress<', $owner );

		$tokens = $this->tokens_in_mail( self::CLIENT );
		$this->assertCount( 2, $tokens );
		$this->assertSame( 'confirm', $this->get( $tokens['Approve'] )['state'] );
		$this->assertSame( 'done', $this->confirm( $tokens['Reject'] )['state'] );
		$this->assertSame( 'invalid', $this->get( $tokens['Approve'] )['state'], 'a decision spends the other buttons' );
	}

	public function test_the_email_masks_personal_data_unless_sharing_is_on(): void {
		$input = array(
			'title'   => 'Contact jane.doe@example.org from 203.0.113.9',
			'post_id' => 5,
		);
		$masked = $this->request( 'other-plugin/tag-item', false, false, $input );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET preview = %s', Schema::table( 'approvals' ), wp_json_encode( array( 'title' => 'Email jane.doe@example.org', 'facts' => array( array( 'Customer email', 'jane.doe@example.org' ), array( 'IP', '203.0.113.9' ) ) ) ) ) );
		Mailer::flush();
		$this->assertNotEmpty( $this->mails );
		foreach ( $this->mails as $mail ) {
			$this->assertStringNotContainsString( 'jane.doe@example.org', $mail['message'] );
			$this->assertStringNotContainsString( '203.0.113.9', $mail['message'] );
			$this->assertStringContainsString( 'j***@e***.org', $mail['message'] );
		}
		$this->assertSame( array(), $this->tokens_in_mail( $this->owner_email ), 'a masked request gets no buttons' );
		$token = $this->token( $masked, Links::APPROVE, $this->owner_email, $this->admin_id );
		$this->assertStringNotContainsString( 'jane.doe@example.org', Endpoint::render( $this->get( $token ) ) );

		$this->mails = array();
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->request( 'other-plugin/tag-item', false, false, array( 'x' => 1 ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET preview = %s WHERE notice = %s', Schema::table( 'approvals' ), wp_json_encode( array( 'title' => 'Email jane.doe@example.org' ) ), Mailer::QUEUED ) );
		Mailer::flush();
		$this->assertStringContainsString( 'jane.doe@example.org', $this->mails[0]['message'], 'control: shared when the site shares contact details' );
	}

	public function test_the_page_is_escaped_and_marked_noindex(): void {
		$approval = $this->request( 'other-plugin/<b>bad</b>', false );
		$html     = Endpoint::render( $this->get( $this->token( $approval, Links::APPROVE ) ) );
		$this->assertStringContainsString( '<meta name="robots" content="noindex, nofollow">', $html );
		$this->assertStringContainsString( '<meta name="referrer" content="no-referrer">', $html );
		$this->assertStringNotContainsString( '<b>bad</b>', $html );
		$this->assertStringContainsString( '&lt;b&gt;bad&lt;/b&gt;', $html );
	}

	public function test_the_endpoint_is_reachable_signed_out_and_signed_in(): void {
		$this->assertNotFalse( has_action( 'admin_post_nopriv_' . Endpoint::ACTION ) );
		$this->assertNotFalse( has_action( 'admin_post_' . Endpoint::ACTION ) );
	}

	public function test_the_approvals_screen_highlights_the_linked_request(): void {
		$approval               = $this->low();
		$_GET['site_switchboard_highlight'] = (string) $approval;
		ob_start();
		\RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['site_switchboard_highlight'] );
		$this->assertMatchesRegularExpression( '#<div class="site-switchboard-card is-highlighted" id="site-switchboard-approval-' . $approval . '">#', $html );
	}

	public function test_settings_keep_valid_approvers_only(): void {
		Settings::update(
			array(
				'approval_email_users'    => array( (string) $this->admin_id, 'x', 0, -3 ),
				'approval_email_external' => array( 'Client@Example.com', 'not-an-email', 'client@example.com' ),
			)
		);
		$this->assertSame( array( $this->admin_id ), Settings::get( 'approval_email_users' ) );
		$this->assertSame( array( 'Client@Example.com' ), Settings::get( 'approval_email_external' ) );
		$this->assertFalse( Settings::defaults()['approval_email'] );
		$this->assertArrayNotHasKey( 'approval_email_external_destructive', Settings::defaults(), 'nothing widens what external approvers decide' );
	}

	public function test_privacy_export_and_erase_cover_approver_emails(): void {
		$approval = $this->low();
		$this->token( $approval, Links::APPROVE );
		wp_set_current_user( 0 );
		$this->confirm( $this->token( $approval, Links::REJECT ) );

		$export = Privacy::export( self::CLIENT );
		$ids    = wp_list_pluck( $export['data'], 'item_id' );
		$this->assertContains( Privacy::ID . '-approvals-' . $approval, $ids );
		$this->assertCount( 2, preg_grep( '/-approval_links-/', $ids ) );

		Privacy::erase( self::CLIENT );
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE recipient = %s', Schema::table( 'approval_links' ), self::CLIENT ) ) );
		$row = Guard::get_approval( $approval );
		$this->assertNotNull( $row, 'the approval record stays' );
		$this->assertSame( '', $row['decided_email'] );
		$this->assertSame( Guard::STATUS_REJECTED, $row['status'] );
		$this->assertSame( array(), Privacy::export( self::CLIENT )['data'] );
	}

	public function test_uninstall_covers_the_links_table_and_the_send_hook(): void {
		$uninstall = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );
		$this->assertStringContainsString( "'site_switchboard_approval_mail'", $uninstall );
		$this->assertStringStartsWith( $GLOBALS['wpdb']->prefix . 'site_switchboard_', Schema::table( 'approval_links' ) );
	}

	public function test_expired_links_are_pruned(): void {
		global $wpdb;
		$keep = $this->token( $this->low(), Links::APPROVE );
		$this->token( $this->low(), Links::APPROVE );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id <> %d', Schema::table( 'approval_links' ), gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), (int) explode( '.', $keep )[0] ) );
		$this->assertSame( 1, Links::prune() );
		$this->assertNotNull( Links::check( $keep ) );
	}

	public function test_the_confirm_page_shows_the_whole_input_with_secrets_blanked(): void {
		$input    = array(
			'title'   => str_repeat( 'Lorem ipsum dolor sit amet. ', 150 ) . 'TAIL-MARKER',
			'api_key' => 'live-key-should-not-show',
		);
		$approval = $this->low_with( $input );
		wp_set_current_user( 0 );
		$html     = Endpoint::render( $this->get( $this->token( $approval, Links::APPROVE ) ) );
		$this->assertStringContainsString( 'TAIL-MARKER', $html, 'the end of a long value is on the page' );
		$this->assertStringNotContainsString( 'live-key-should-not-show', $html );
		$this->assertStringContainsString( '[redacted]', $html );
	}

	public function test_a_request_with_a_blanked_secret_gets_no_buttons(): void {
		$secret = $this->low_with( array( 'post_id' => 4, 'meta' => array( 'api_key' => 'live-key-should-not-show' ) ) );
		$plain  = $this->low_with( array( 'post_id' => 4, 'meta' => array( 'colour' => 'blue' ) ) );
		$this->assertFalse( Mailer::email_preview( Guard::get_approval( $secret ) )['complete'] );
		$this->assertTrue( Mailer::email_preview( Guard::get_approval( $plain ) )['complete'], 'control: nothing blanked' );

		Mailer::flush();
		$owner  = $this->mails[0]['message'];
		$client = $this->mails[1]['message'];
		$this->assertSame( 0, substr_count( $owner, '>Approve<' ) );
		$this->assertSame( 1, substr_count( $client, '>Approve<' ), 'only the request shown whole gets buttons' );
		foreach ( array( $owner, $client ) as $message ) {
			$this->assertStringNotContainsString( 'live-key-should-not-show', $message );
			$this->assertStringContainsString( 'blanked out or masked in email', $message );
		}
		$this->assertStringContainsString( '>Review in WordPress<', $owner );
		$this->assertCount( 2, $this->tokens_in_mail( self::CLIENT ), 'buttons for the plain request only' );
	}

	public function test_a_request_with_masked_contact_details_gets_no_buttons(): void {
		$masked = $this->low_with( array( 'post_id' => 4, 'title' => 'Write to jane.doe@example.org' ) );
		$this->assertFalse( Mailer::email_preview( Guard::get_approval( $masked ) )['complete'] );
		$preview = $this->low_with( array( 'post_id' => 5, 'title' => 'plain' ) );
		global $wpdb;
		$wpdb->update( Schema::table( 'approvals' ), array( 'preview' => wp_json_encode( array( 'title' => 'Email jane.doe@example.org' ) ) ), array( 'id' => $preview ) );
		$this->assertFalse( Mailer::email_preview( Guard::get_approval( $preview ) )['complete'], 'masked in the preview' );

		Mailer::flush();
		foreach ( array( $this->mails[0]['message'], $this->mails[1]['message'] ) as $message ) {
			$this->assertStringNotContainsString( '>Approve<', $message );
			$this->assertStringNotContainsString( 'jane.doe@example.org', $message );
			$this->assertStringContainsString( 'blanked out or masked in email', $message );
		}
		$this->assertStringContainsString( '>Review in WordPress<', $this->mails[0]['message'] );
		$this->assertSame( array(), $this->tokens_in_mail( self::CLIENT ) );
		$this->assertSame( array(), $this->tokens_in_mail( $this->owner_email ) );

		$this->mails = array();
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->low_with( array( 'post_id' => 6, 'title' => 'Write to jane.doe@example.org' ) );
		Mailer::flush();
		$this->assertSame( 1, substr_count( $this->mails[1]['message'], '>Approve<' ), 'control: nothing is masked while contact details are shared' );
	}

	private function low_with( array $input ): int {
		return $this->request( 'site-switchboard/update-post', false, false, $input );
	}

	public function test_a_request_too_long_for_the_email_gets_no_buttons(): void {
		$long = $this->request( 'other-plugin/tag-item', false, false, array( 'title' => str_repeat( 'word ', 700 ) . 'TAIL-MARKER' ) );
		$this->assertFalse( Mailer::email_preview( Guard::get_approval( $long ) )['complete'] );
		Mailer::flush();
		$owner  = $this->mails[0]['message'];
		$client = $this->mails[1]['message'];
		foreach ( array( $owner, $client ) as $message ) {
			$this->assertStringNotContainsString( '>Approve<', $message );
			$this->assertStringNotContainsString( '>Reject<', $message );
			$this->assertStringNotContainsString( 'TAIL-MARKER', $message );
			$this->assertStringContainsString( 'too long to show here in full', $message );
		}
		$this->assertStringContainsString( '>Review in WordPress<', $owner );
		$this->assertSame( array(), $this->tokens_in_mail( self::CLIENT ) );

		$this->mails = array();
		$this->low_with( array( 'post_id' => 4, 'title' => 'short' ) );
		Mailer::flush();
		$this->assertSame( 1, substr_count( $this->mails[1]['message'], '>Approve<' ), 'control: a short request keeps its buttons' );
	}

	/**
	 * A real tool call that waits for approval.
	 *
	 * @param array<string,mixed> $input
	 */
	private function ask( string $tool, array $input ): int {
		wp_set_current_user( $this->admin_id );
		Guard::end_call();
		$ability = wp_get_ability( 'site-switchboard/' . $tool );
		$this->assertNotNull( $ability, $tool . ' is registered' );
		$held = $ability->execute( $input );
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $held->get_error_message() );
		return (int) $held->get_error_data()['approval_id'];
	}

	/**
	 * Submits a decision with a valid nonce, without opening the confirm page.
	 *
	 * @return array<string,mixed>
	 */
	private function submit( string $token, string $decision ): array {
		return Endpoint::process( 'POST', array( 'k' => $token, 'decision' => $decision, '_wpnonce' => wp_create_nonce( Endpoint::ACTION . '_' . explode( '.', $token )[0] ) ) );
	}

	private function draft( string $type ): int {
		return self::factory()->post->create( array( 'post_type' => $type, 'post_status' => 'draft', 'post_title' => 'Offer', 'post_content' => '<!-- wp:paragraph --><p>Old offer</p><!-- /wp:paragraph -->' ) );
	}

	/**
	 * @return array<string,array{0:string,1:string,2:array<string,mixed>}>
	 */
	public function data_changes_a_link_does_not_show(): array {
		$new = '<!-- wp:paragraph --><p>New offer</p><!-- /wp:paragraph -->';
		return array(
			'draft pattern edit'       => array( 'wp_block', 'update-post', array( 'content' => $new ) ),
			'draft pattern title'      => array( 'wp_block', 'update-post', array( 'title' => 'Deal' ) ),
			'draft pattern find'       => array( 'wp_block', 'replace-in-post', array( 'find' => 'Old', 'replace' => 'New' ) ),
			'draft pattern restore'    => array( 'wp_block', 'restore-revision', array() ),
			'ordinary draft, restored' => array( 'post', 'restore-revision', array() ),
		);
	}

	/**
	 * @dataProvider data_changes_a_link_does_not_show
	 */
	public function test_a_link_never_approves_a_change_whose_text_it_does_not_show( string $type, string $tool, array $input ): void {
		$id    = $this->draft( $type );
		$input = array( 'post_id' => $id ) + $input;
		if ( 'restore-revision' === $tool ) {
			wp_update_post( array( 'ID' => $id, 'post_content' => '<!-- wp:paragraph --><p>Newer offer</p><!-- /wp:paragraph -->' ) );
			$revisions = wp_get_post_revisions( $id );
			$this->assertNotEmpty( $revisions );
			$input['revision_id'] = (int) end( $revisions )->ID;
		}
		$approval = $this->ask( $tool, $input );
		$row      = Guard::get_approval( $approval );
		$this->assertSame( Tier::LOW, $row['tier'], 'low risk, so only the missing text blocks it' );

		Mailer::flush();
		$this->assertSame( array(), $this->tokens_in_mail( self::CLIENT ), 'no buttons' );
		$this->assertCount( 2, $this->mails );
		foreach ( $this->mails as $mail ) {
			$this->assertStringContainsString( 'has to be reviewed on the Approvals screen', $mail['message'] );
			$this->assertStringContainsString( esc_url( Mailer::screen_url( $approval ) ), $mail['message'] );
		}

		wp_set_current_user( 0 );
		$token = $this->token( $approval, Links::APPROVE );
		$page  = $this->get( $token );
		$this->assertSame( 'refused', $page['state'], 'a link sent earlier follows the same rule' );
		$this->assertSame( 403, $page['code'] );
		$this->assertNull( $page['form'] );
		$html = Endpoint::render( $page );
		$this->assertStringContainsString( 'has to be reviewed on the Approvals screen', $html );
		$this->assertStringContainsString( esc_url( Mailer::screen_url( $approval ) ), $html );

		$this->assertSame( 'refused', $this->submit( $token, Links::APPROVE )['state'] );
		$this->assertFalse( Guard::decide_by_link( $approval, Guard::STATUS_APPROVED, 0, self::CLIENT ), 'refused where the decision is recorded' );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );

		$reject = $this->token( $approval, Links::REJECT );
		$this->assertSame( 'invalid', $this->submit( $reject, Links::APPROVE )['state'], 'a reject link cannot be turned into an approval' );
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
		$this->assertSame( 'done', $this->confirm( $reject )['state'], 'rejecting still works' );
		$this->assertSame( Guard::STATUS_REJECTED, $this->status( $approval ) );

		$screen = $this->ask( $tool, $input );
		$this->assertTrue( Guard::decide( $screen, Guard::STATUS_APPROVED, $this->admin_id ), 'control: approved on the Approvals screen' );
	}

	public function test_a_published_pattern_stays_closed_to_links_both_ways(): void {
		$id = $this->draft( 'wp_block' );
		wp_publish_post( $id );
		$approval = $this->ask( 'update-post', array( 'post_id' => $id, 'title' => 'Deal' ) );
		wp_set_current_user( 0 );
		foreach ( Links::ACTIONS as $action ) {
			$token = $this->token( $approval, $action );
			$this->assertSame( 'refused', $this->get( $token )['state'], $action );
			$this->assertSame( 'refused', $this->submit( $token, $action )['state'], $action );
		}
		$this->assertSame( Guard::STATUS_PENDING, $this->status( $approval ) );
	}

	public function test_any_tool_with_a_code_block_the_page_leaves_out_is_covered(): void {
		global $wpdb;
		$cases = array(
			'left out' => array( "before\nafter", array(), false ),
			'shown'    => array( 'wide', array( array( 'Layout', 'wide' ) ), true ),
			'none'     => array( '', array( array( 'Layout', 'wide' ) ), true ),
		);
		foreach ( $cases as $label => list( $code, $facts, $approves ) ) {
			$approval = $this->low();
			$preview  = array( 'kind' => 'something_new', 'title' => 'Change it', 'facts' => $facts, 'code' => $code );
			$wpdb->update( Schema::table( 'approvals' ), array( 'preview' => wp_json_encode( $preview ) ), array( 'id' => $approval ) );
			$row = Guard::get_approval( $approval );
			$this->assertSame( $approves, Mailer::email_preview( $row )['complete'], $label );
			$this->assertSame( $approves ? Links::ACTIONS : array( Links::REJECT ), Mailer::actions_for( $row, 0 ), $label );
			$this->assertSame( $approves, Guard::decide_by_link( $approval, Guard::STATUS_APPROVED, 0, self::CLIENT ), $label );
		}
	}

	public function test_an_ordinary_post_edit_is_still_approved_by_email(): void {
		$id    = $this->draft( 'post' );
		$input = array( 'post_id' => $id, 'title' => 'Autumn deal' );
		$this->ask( 'update-post', $input );
		Mailer::flush();
		$tokens = $this->tokens_in_mail( self::CLIENT );
		$this->assertSame( array( 'Approve', 'Reject' ), array_keys( $tokens ) );

		wp_set_current_user( 0 );
		$this->assertSame( 'done', $this->confirm( $tokens['Approve'] )['state'] );

		wp_set_current_user( $this->admin_id );
		Guard::end_call();
		$this->assertIsArray( wp_get_ability( 'site-switchboard/update-post' )->execute( $input ) );
		$this->assertSame( 'Autumn deal', get_post( $id )->post_title );
	}

	public function test_request_params_reads_only_the_fields_it_uses(): void {
		$post  = $_POST;
		$get   = $_GET;
		$_POST = array(
			'k'        => "tok\\'en",
			'decision' => 'APPROVE',
			'_wpnonce' => array( 'x' ),
			'other'    => 'y',
		);
		$_GET  = array(
			'k'        => ' <b>t</b> ',
			'decision' => 'approve',
		);
		$from_post = Endpoint::request_params( 'POST' );
		$from_get  = Endpoint::request_params( 'GET' );
		$_POST     = $post;
		$_GET      = $get;

		$this->assertSame(
			array(
				'k'        => "tok'en",
				'decision' => 'approve',
				'_wpnonce' => '',
			),
			$from_post
		);
		$this->assertSame( array( 'k' => 't' ), $from_get );
	}
}
