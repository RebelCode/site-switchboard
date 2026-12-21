<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Settings;

class Test_Pii_Redaction extends AbilitiesTestCase {

	private function sample(): array {
		return array(
			'id'                  => 41,
			'status'              => 'processing',
			'total'               => '99.50',
			'payment_method'      => 'stripe',
			'transaction_id'      => 'pi_3Abc',
			'customer_ip_address' => '203.0.113.77',
			'customer_user_agent' => 'Mozilla/5.0',
			'billing'             => array(
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'company'    => 'Acme',
				'address_1'  => '1 Main Street',
				'address_2'  => 'Flat 2',
				'city'       => 'Valletta',
				'postcode'   => 'VLT 1000',
				'country'    => 'MT',
				'email'      => 'jane.doe@example.com',
				'phone'      => '+356 2123 4567',
			),
			'billing_name'        => 'Jane Mary Doe',
			'card_last4'          => '4242',
			'note'                => 'Called from 198.51.100.4, reply to jane.doe@example.com. Plugin 1.2.3 at 12:30:45.',
		);
	}

	public function test_contact_details_are_masked_and_ids_totals_and_statuses_kept(): void {
		$out = Redact::personal( $this->sample(), array(), true );

		$this->assertSame( 41, $out['id'] );
		$this->assertSame( 'processing', $out['status'] );
		$this->assertSame( '99.50', $out['total'] );
		$this->assertSame( 'stripe', $out['payment_method'] );
		$this->assertSame( '[redacted]', $out['transaction_id'] );
		$this->assertSame( '[redacted]', $out['card_last4'] );
		$this->assertSame( '203.0.x.x', $out['customer_ip_address'] );
		$this->assertSame( '[redacted]', $out['customer_user_agent'] );
		$this->assertSame( 'J.', $out['billing']['first_name'] );
		$this->assertSame( 'Doe', $out['billing']['last_name'] );
		$this->assertSame( 'Acme', $out['billing']['company'] );
		$this->assertSame( '[redacted]', $out['billing']['address_1'] );
		$this->assertSame( '[redacted]', $out['billing']['address_2'] );
		$this->assertSame( 'Valletta', $out['billing']['city'] );
		$this->assertSame( '[redacted]', $out['billing']['postcode'] );
		$this->assertSame( 'MT', $out['billing']['country'] );
		$this->assertSame( 'j***@e***.com', $out['billing']['email'] );
		$this->assertSame( '***67', $out['billing']['phone'] );
		$this->assertSame( 'J. Doe', $out['billing_name'] );
		$this->assertSame( 'Called from 198.51.x.x, reply to j***@e***.com. Plugin 1.2.3 at 12:30:45.', $out['note'] );

		$encoded = (string) wp_json_encode( $out );
		foreach ( array( 'jane.doe@', '2123 4567', 'Main Street', 'VLT 1000', '203.0.113.77', '198.51.100.4', '4242', 'Jane' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, $secret );
		}

		$keyed = Redact::personal( $this->sample() );
		$this->assertSame( $this->sample()['note'], $keyed['note'], 'free text is left alone unless asked for' );
	}

	public function test_ipv6_and_list_values_are_masked(): void {
		$out = Redact::personal(
			array(
				'ip'                 => '2001:db8:85a3::8a2e:370:7334',
				'email_restrictions' => array( 'a@example.com', 'b@example.org' ),
				'shipping'           => array( 'phone' => 35621234567 ),
			),
			array(),
			true
		);
		$this->assertSame( '2001:db8::x', $out['ip'] );
		$this->assertSame( array( 'a***@e***.com', 'b***@e***.org' ), $out['email_restrictions'] );
		$this->assertSame( '***67', $out['shipping']['phone'] );
		$this->assertSame( 'host 2001:db8::x ok', Redact::personal( array( 'note' => 'host 2001:db8::1 ok' ), array(), true )['note'] );
	}

	public function test_sharing_turns_masking_off_and_the_filter_can_decide_per_connection(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( $this->sample(), Redact::personal( $this->sample(), array(), true ) );

		add_filter(
			'site_switchboard_share_customer_contact',
			static function ( bool $share, $profile ): bool {
				return $share && null === $profile;
			},
			10,
			2
		);
		$this->assertNotNull( \RebelCode\SiteSwitchboard\Profiles\Profiles::active() );
		$this->assertSame( 'j***@e***.com', Redact::personal( $this->sample() )['billing']['email'], 'the filter sees the active profile' );
	}

	public function test_the_setting_defaults_to_off(): void {
		$this->assertFalse( Settings::get( 'share_customer_contact' ) );
		$this->assertSame( array(), Settings::get( 'rest_read_routes' ) );
	}

	public function test_users_are_masked_unless_shared(): void {
		$user = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_email'   => 'ed.itor@example.com',
				'display_name' => 'Eddie Itor',
				'user_login'   => 'ed.itor@example.com',
			)
		);
		$one = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $user, 'fields' => array( 'id', 'name', 'login', 'email', 'roles' ) ) ) );
		$this->assertSame( $user, $one['id'] );
		$this->assertSame( 'E. Itor', $one['name'] );
		$this->assertSame( 'e***@e***.com', $one['email'] );
		$this->assertSame( 'e***@e***.com', $one['login'], 'an email used as a login is masked too' );
		$this->assertSame( array( 'editor' ), $one['roles'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$raw = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $user, 'fields' => array( 'name', 'email' ) ) ) );
		$this->assertSame( 'Eddie Itor', $raw['name'] );
		$this->assertSame( 'ed.itor@example.com', $raw['email'] );
	}

	public function test_user_search_cannot_confirm_an_email_unless_shared(): void {
		$user = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_email'   => 'probe.target@example.com',
				'display_name' => 'Pamela Probe',
				'user_login'   => 'ptarget',
			)
		);
		$refused = $this->run_ability( 'list-users', array( 'search' => 'probe.target@example.com' ) );
		$this->assertWPError( $refused );
		$this->assertWPError( $this->run_ability( 'list-users', array( 'search' => '@example.com' ) ) );

		$by_email_part = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'probe.target' ) ) );
		$this->assertSame( array(), $by_email_part['items'], 'email columns are not searched' );
		$by_login = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'ptarget' ) ) );
		$this->assertSame( array(), $by_login['items'], 'the login and nicename columns are not searched' );
		$by_name = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'Pamela' ) ) );
		$this->assertSame( array( $user ), array_column( $by_name['items'], 'id' ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'probe.target@example.com' ) ) );
		$this->assertSame( array( $user ), array_column( $shared['items'], 'id' ) );
	}

	public function test_comment_search_only_matches_the_content_unless_shared(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'Great article about gardening',
				'comment_author'       => 'Rita Reader',
				'comment_author_email' => 'rita.secret@example.com',
			)
		);
		$none = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'rita.secret@example.com' ) ) );
		$this->assertSame( array(), $none['items'] );
		$this->assertSame( 0, $none['total'] );
		$author = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'Rita' ) ) );
		$this->assertSame( array(), $author['items'] );
		$content = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'gardening' ) ) );
		$this->assertSame( array( $comment ), array_column( $content['items'], 'id' ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'list-comments', array( 'search' => 'rita.secret@example.com' ) ) );
		$this->assertSame( array( $comment ), array_column( $shared['items'], 'id' ) );
	}

	public function test_woo_customer_search_cannot_confirm_an_email_unless_shared(): void {
		$this->require_woo();
		$id = self::factory()->user->create(
			array(
				'role'         => 'customer',
				'user_email'   => 'woo.probe@example.com',
				'user_login'   => 'wooprobe',
				'display_name' => 'Wanda Probe',
			)
		);
		$this->assertWPError( $this->run_ability( 'list-woo-customers', array( 'search' => 'woo.probe@example.com' ) ) );
		$by_email = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'woo.probe' ) ) );
		$this->assertSame( array(), $by_email['items'] );
		$by_name = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'Wanda' ) ) );
		$this->assertCount( 1, $by_name['items'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'woo.probe@example.com' ) ) );
		$this->assertCount( 1, $shared['items'] );
		$this->assertSame( $id, $shared['items'][0]['id'] );
	}

	public function test_prefixed_avatar_keys_are_dropped_and_other_avatar_keys_kept(): void {
		$data = array(
			'author_avatar_urls'   => array( '24' => 'https://secure.gravatar.com/avatar/abc?s=24' ),
			'reviewer_avatar_urls' => array( '24' => 'https://secure.gravatar.com/avatar/def?s=24' ),
			'avatar_size'          => 96,
		);
		$masked = Redact::personal( $data );
		$this->assertArrayNotHasKey( 'author_avatar_urls', $masked );
		$this->assertArrayNotHasKey( 'reviewer_avatar_urls', $masked );
		$this->assertSame( 96, $masked['avatar_size'] );
	}

	public function test_user_search_skips_users_whose_display_name_is_their_login_or_email(): void {
		$by_login = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'loginnamed',
				'display_name' => 'loginnamed',
			)
		);
		$by_email = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'mailnamed',
				'user_email'   => 'mailnamed@example.com',
				'display_name' => 'mailnamed@example.com',
			)
		);
		$this->assertSame( array(), $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'loginnamed' ) ) )['items'] );
		$this->assertSame( array(), $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'mailnamed' ) ) )['items'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( array( $by_login ), array_column( $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'loginnamed' ) ) )['items'], 'id' ) );
		$this->assertSame( array( $by_email ), array_column( $this->assertOk( $this->run_ability( 'list-users', array( 'search' => 'mailnamed' ) ) )['items'], 'id' ) );
	}

	public function test_avatar_keys_are_dropped_unless_shared(): void {
		$data = array(
			'id'          => 4,
			'avatar_urls' => array( '24' => 'https://secure.gravatar.com/avatar/abc?s=24' ),
			'author'      => array(
				'name'       => 'Jane Doe',
				'avatar_url' => 'https://secure.gravatar.com/avatar/abc',
			),
		);
		$masked = Redact::personal( $data );
		$this->assertArrayNotHasKey( 'avatar_urls', $masked );
		$this->assertArrayNotHasKey( 'avatar_url', $masked['author'] );
		$this->assertSame( 4, $masked['id'] );
		$this->assertStringNotContainsString( 'gravatar', (string) wp_json_encode( $masked ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( $data, Redact::personal( $data ) );
	}

	public function test_comments_mask_the_author_and_passing_the_masked_name_back_keeps_the_real_one(): void {
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => self::factory()->post->create(),
				'comment_author'       => 'Rita Reader',
				'comment_author_email' => 'rita@example.com',
			)
		);
		$list = $this->assertOk( $this->run_ability( 'list-comments', array( 'fields' => array( 'id', 'author', 'author_email', 'version' ) ) ) );
		$row  = $list['items'][0];
		$this->assertSame( 'R. Reader', $row['author'] );
		$this->assertSame( 'r***@e***.com', $row['author_email'] );

		$this->assertOk( $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'content' => 'Edited', 'author' => $row['author'] ) ) );
		$fresh = get_comment( $comment );
		$this->assertSame( 'Rita Reader', $fresh->comment_author );
		$this->assertSame( 'Edited', $fresh->comment_content );

		$this->assertOk( $this->run_ability( 'update-comment', array( 'comment_id' => $comment, 'author' => 'Someone Else' ) ) );
		$this->assertSame( 'Someone Else', get_comment( $comment )->comment_author, 'control: a real new name is saved' );
	}

	public function test_revision_author_names_are_masked(): void {
		$author = self::factory()->user->create( array( 'role' => 'editor', 'display_name' => 'Rev Writer' ) );
		wp_set_current_user( $author );
		$post = self::factory()->post->create( array( 'post_author' => $author ) );
		wp_update_post( array( 'ID' => $post, 'post_content' => 'Changed' ) );
		wp_set_current_user( $this->admin_id );
		$list = $this->assertOk( $this->run_ability( 'list-revisions', array( 'post_id' => $post ) ) );
		$this->assertNotEmpty( $list['items'] );
		$this->assertSame( 'R. Writer', $list['items'][0]['author_name'] );
		$this->assertSame( $author, $list['items'][0]['author'] );
	}

	public function test_resolve_emails_from_ids_and_masked_values(): void {
		$user  = self::factory()->user->create( array( 'user_email' => 'pat@example.com' ) );
		$known = array( 'one@example.com', 'two@example.org', 'oscar@example.com' );

		$this->assertSame( array( 'pat@example.com', 'two@example.org', 'new@example.com' ), Redact::resolve_emails( array( 'customer:' . $user, 't***@e***.org', 'new@example.com' ), $known ) );
		$this->assertSame( array( 'pat@example.com' ), Redact::resolve_emails( array( 'user:' . $user ), array() ) );
		$this->assertWPError( Redact::resolve_emails( array( 'o***@e***.com' ), $known ), 'an ambiguous mask is refused' );
		$this->assertWPError( Redact::resolve_emails( array( 'z***@e***.com' ), $known ), 'a mask matching nothing is refused' );
		$this->assertWPError( Redact::resolve_emails( array( 'customer:999999' ), $known ) );
	}

	private function require_woo(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
	}

	public function test_woo_order_keeps_ids_totals_and_status_and_masks_the_customer(): void {
		$this->require_woo();
		$order = wc_create_order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'jane.doe@example.com' );
		$order->set_billing_phone( '+356 2123 4567' );
		$order->set_billing_address_1( '1 Main Street' );
		$order->set_customer_ip_address( '203.0.113.77' );
		$order->set_total( '42.00' );
		$order->set_status( 'processing' );
		$order->save();
		$order->add_order_note( 'Customer asked to email jane.doe@example.com instead.' );

		$got = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame( $order->get_id(), $got['id'] );
		$this->assertSame( '42.00', $got['total'] );
		$this->assertSame( 'processing', $got['status'] );
		$this->assertSame( 'J. Doe', $got['billing_name'] );
		$this->assertSame( 'j***@e***.com', $got['billing_email'] );
		$this->assertStringNotContainsString( 'jane.doe@example.com', (string) wp_json_encode( $got ) );
		$this->assertStringContainsString( 'j***@e***.com', $got['notes'][0]['note'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame( 'jane.doe@example.com', $shared['billing_email'] );
		$this->assertSame( 'Jane Doe', $shared['billing_name'] );
	}

	public function test_woo_customer_and_list_are_masked(): void {
		$this->require_woo();
		$id       = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'cust@example.com',
				'user_login' => 'cust',
			)
		);
		$customer = new \WC_Customer( $id );
		$customer->set_first_name( 'Carla' );
		$customer->set_last_name( 'Stone' );
		$customer->set_billing_email( 'carla.bill@example.com' );
		$customer->set_billing_phone( '+356 9999 1234' );
		$customer->set_billing_address_1( '5 Sea Road' );
		$customer->set_billing_postcode( 'SLM 1234' );
		$customer->set_billing_city( 'Sliema' );
		$customer->save();

		$one = $this->assertOk( $this->run_ability( 'get-woo-customer', array( 'customer_id' => $id ) ) );
		$this->assertSame( $id, $one['id'] );
		$this->assertSame( 'C.', $one['customer_first_name'] );
		$this->assertSame( 'Stone', $one['customer_last_name'] );
		$this->assertSame( 'c***', $one['customer_username'] );
		$this->assertSame( 'Sliema', $one['billing_address']['city'] );
		$encoded = (string) wp_json_encode( $one );
		foreach ( array( 'cust@example.com', 'carla.bill@', '9999 1234', 'Sea Road', 'SLM 1234', 'Carla' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, $secret );
		}

		$list = $this->assertOk( $this->run_ability( 'list-woo-customers', array() ) );
		$this->assertStringNotContainsString( 'cust@example.com', (string) wp_json_encode( $list ) );
	}

	public function test_coupon_email_restrictions_round_trip_without_the_raw_address(): void {
		$this->require_woo();
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'VIPONLY' );
		$coupon->set_amount( '5' );
		$coupon->set_email_restrictions( array( 'vip@example.com', 'boss@example.org' ) );
		$coupon->save();
		$buyer = self::factory()->user->create( array( 'role' => 'customer', 'user_email' => 'loyal@example.com' ) );

		$read = $this->assertOk( $this->run_ability( 'get-woo-coupon', array( 'coupon_id' => $coupon->get_id() ) ) );
		$this->assertEqualsCanonicalizing( array( 'v***@e***.com', 'b***@e***.org' ), $read['email_restrictions'] );

		$result = $this->assertOk(
			$this->run_ability(
				'update-woo-coupon',
				array(
					'coupon_id'          => $coupon->get_id(),
					'email_restrictions' => array(
						'add'    => array( 'customer:' . $buyer ),
						'remove' => array( 'b***@e***.org' ),
					),
				)
			)
		);
		$this->assertEqualsCanonicalizing( array( 'vip@example.com', 'loyal@example.com' ), ( new \WC_Coupon( $coupon->get_id() ) )->get_email_restrictions() );
		$this->assertStringNotContainsString( 'loyal@example.com', (string) wp_json_encode( $result ), 'the write result is masked too' );
	}

	public function test_post_content_and_meta_mask_contact_details_unless_shared(): void {
		$content = '<p>Write to jane.doe@example.com or ping 203.0.113.42.</p>';
		$id      = self::factory()->post->create( array( 'post_content' => $content ) );
		update_post_meta( $id, 'site_switchboard_contact', 'jane.doe@example.com' );
		update_post_meta( $id, 'site_switchboard_note', 'Call from 198.51.100.7 by sam@example.org' );

		$post = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id, 'fields' => array( 'content', 'meta' ) ) ) );
		$meta = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) );
		$blocks = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id ) ) );
		$encoded = (string) wp_json_encode( array( $post, $meta, $blocks ) );
		foreach ( array( 'jane.doe@example.com', '203.0.113.42', '198.51.100.7', 'sam@example.org' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, $secret );
		}
		$this->assertStringContainsString( 'j***@e***.com', $post['content'] );
		$this->assertStringContainsString( '203.0.x.x', $post['content'] );
		$this->assertSame( 'j***@e***.com', $meta['meta']->site_switchboard_contact );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( $content, $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id, 'fields' => array( 'content' ) ) ) )['content'] );
		$this->assertSame( 'jane.doe@example.com', $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) )['meta']->site_switchboard_contact );
	}

	public function test_a_value_read_masked_cannot_be_written_back_over_the_real_one(): void {
		$content = '<p>Write to jane.doe@example.com today.</p>';
		$id      = self::factory()->post->create( array( 'post_content' => $content ) );
		$read    = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) );

		$back = $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => str_replace( 'today', 'tomorrow', $read['content'] ) ) );
		$this->assertWPError( $back );
		$this->assertSame( 'site_switchboard_masked_value', $back->get_error_code() );
		$this->assertSame( $content, get_post( $id )->post_content );

		update_post_meta( $id, 'site_switchboard_contact', 'jane.doe@example.com' );
		$meta = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'site_switchboard_contact' => 'j***@e***.com' ) ) );
		$this->assertSame( 'site_switchboard_masked_value', $meta->get_error_code() );
		$this->assertSame( 'jane.doe@example.com', get_post_meta( $id, 'site_switchboard_contact', true ) );

		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'today', 'replace' => 'tomorrow' ) ) );
		$this->assertSame( '<p>Write to jane.doe@example.com tomorrow.</p>', get_post( $id )->post_content, 'control: a targeted edit keeps the address' );
		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'New title' ) ) );
	}

	public function test_replace_in_post_hits_are_masked(): void {
		$id  = self::factory()->post->create( array( 'post_content' => 'Mail jane.doe@example.com now' ) );
		$out = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'now', 'replace' => 'later', 'dry_run' => true ) ) );
		$hits = (string) wp_json_encode( $out['fields'] );
		$this->assertStringContainsString( 'j***@e***.com', $hits );
		$this->assertStringNotContainsString( 'jane.doe@example.com', $hits );
	}

	public function test_private_post_types_need_the_owners_opt_in(): void {
		register_post_type( 'ssw_entry', array( 'public' => false, 'show_ui' => true, 'show_in_rest' => false ) );
		register_post_type( 'ssw_rest', array( 'public' => false, 'show_ui' => true, 'show_in_rest' => true ) );
		$entry = self::factory()->post->create( array( 'post_type' => 'ssw_entry', 'post_content' => 'Form entry' ) );
		$rest  = self::factory()->post->create( array( 'post_type' => 'ssw_rest', 'post_content' => 'Visible' ) );

		$this->assertWPError( $this->run_ability( 'get-post', array( 'post_id' => $entry ) ) );
		$this->assertWPError( $this->run_ability( 'get-post-meta', array( 'post_id' => $entry ) ) );
		$this->assertWPError( $this->run_ability( 'list-posts', array( 'post_type' => 'ssw_entry' ) ) );
		$this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $rest ) ) );

		$allow = static function () {
			return array( 'ssw_entry' );
		};
		add_filter( 'site_switchboard_private_post_types', $allow );
		$this->assertSame( 'Form entry', $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $entry ) ) )['content'] );
		remove_filter( 'site_switchboard_private_post_types', $allow );
		unregister_post_type( 'ssw_entry' );
		unregister_post_type( 'ssw_rest' );
	}

	public function test_acf_values_are_masked_including_term_targets(): void {
		$this->grant_network_power();
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'ACF is installed in the test site' );
		acf_add_local_field_group(
			array(
				'key'      => 'group_site_switchboard_pii',
				'title'    => 'Site Switchboard pii',
				'fields'   => array(
					array( 'key' => 'field_site_switchboard_pii_backup', 'label' => 'Backup contact', 'name' => 'site_switchboard_backup_contact', 'type' => 'text' ),
					array( 'key' => 'field_site_switchboard_pii_phone', 'label' => 'Phone', 'name' => 'site_switchboard_phone', 'type' => 'text' ),
				),
				'location' => array(
					array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ),
					array( array( 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ) ),
				),
			)
		);
		$term = self::factory()->category->create();
		update_field( 'field_site_switchboard_pii_backup', 'Reach me at rob@example.net from 192.0.2.55', 'term_' . $term );
		update_field( 'field_site_switchboard_pii_phone', '+356 2123 4567', 'term_' . $term );
		$post = self::factory()->post->create();
		update_field( 'field_site_switchboard_pii_backup', 'owner@example.com', $post );

		$on_term = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'term_id' => $term ) ) );
		$on_post = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'post_id' => $post, 'fields' => array( 'site_switchboard_backup_contact' ) ) ) );
		$encoded = (string) wp_json_encode( array( $on_term, $on_post ) );
		foreach ( array( 'rob@example.net', '192.0.2.55', '2123 4567', 'owner@example.com' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $encoded, $secret );
		}
		$this->assertSame( '***67', $on_term['values']->site_switchboard_phone );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'term_id' => $term ) ) );
		$this->assertSame( '+356 2123 4567', $shared['values']->site_switchboard_phone );
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertWPError( $this->run_ability( 'get-acf-fields', array( 'user_id' => $user ) ), 'users are not a target' );
		acf_remove_local_field_group( 'group_site_switchboard_pii' );
	}

	public function test_logins_and_slugs_keep_only_their_first_character_unless_shared(): void {
		$user = self::factory()->user->create(
			array(
				'role'          => 'editor',
				'user_login'    => 'kramer42',
				'user_nicename' => 'kramer42',
				'display_name'  => 'Cosmo Kramer',
			)
		);
		$one = $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $user, 'fields' => array( 'id', 'login' ) ) ) );
		$this->assertSame( 'k***', $one['login'] );
		$list = $this->assertOk( $this->run_ability( 'list-users', array( 'fields' => array( 'id', 'login' ) ) ) );
		$this->assertStringNotContainsString( 'kramer42', (string) wp_json_encode( $list ) );

		$this->assertSame( array( 'login' => 'k***', 'user_nicename' => 'k***', 'customer_username' => 'k***', 'slug' => 'kramer42' ), Redact::personal( array( 'login' => 'kramer42', 'user_nicename' => 'kramer42', 'customer_username' => 'kramer42', 'slug' => 'kramer42' ) ) );
		$this->assertSame( array( 'slug' => 'k***' ), Redact::personal( array( 'slug' => 'kramer42' ), array(), false, array( 'slug' ) ) );

		Settings::update( array( 'rest_read_routes' => array( '/wp/v2/users' ) ) );
		$this->grant_network_power();
		$rest = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/users', 'params' => array( 'context' => 'edit', 'search' => 'Cosmo' ) ) ) );
		$this->assertSame( 200, $rest['status'], (string) wp_json_encode( $rest ) );
		$this->assertNotEmpty( $rest['data'], (string) wp_json_encode( $rest ) );
		$this->assertSame( 'k***', $rest['data'][0]['slug'] );
		$this->assertStringNotContainsString( 'kramer42', (string) wp_json_encode( $rest ) );

		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertSame( 'kramer42', $this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $user, 'fields' => array( 'login' ) ) ) )['login'] );
	}

	public function test_error_log_masks_dumps_hashes_auth_values_and_contact_details(): void {
		$file = wp_tempnam( 'site-switchboard-log' );
		$log  = $file . '.log';
		rename( $file, $log );
		$lines = array(
			'[x] Array',
			'(',
			'    [user_pass] => hunter2-print-r',
			'    [nested] => Array',
			')',
			'array(1) {',
			'  ["api_token"]=>',
			'  string(14) "vardump-secret"',
			'}',
			'[x] stored hash $P$BZlPX7NIx8MYpXokBW2AGsN7i.aUOt0 for admin',
			'[x] bcrypt $2y$10$abcdefghijklmnopqrstuuJw1y8oXaVlD1bXQ2Ty7Q4d3gZbYz9Wq',
			'[x] wp hash $wp$2y$10$abcdefghijklmnopqrstuuJw1y8oXaVlD1bXQ2Ty7Q4d3gZbYz9Wq',
			'[x] header Authorization: Token tok-value-123',
			'[x] header Authorization: Basic dXNlcjpwYXNz',
			'[x] login failed for mary@example.com from 203.0.113.9',
		);
		file_put_contents( $log, implode( "\n", $lines ) . "\n" );
		$path = static function () use ( $log ) {
			return $log;
		};
		add_filter( 'site_switchboard_error_log_path', $path );

		$out  = $this->assertOk( $this->run_ability( 'get-error-log', array( 'lines' => 50 ) ) );
		$text = implode( "\n", $out['lines'] );
		$this->assertCount( count( $lines ), $out['lines'] );
		foreach ( array( 'hunter2-print-r', 'vardump-secret', '$P$BZlPX7NIx8MYpXokBW2AGsN7i', 'abcdefghijklmnopqrstuuJw1y8', 'tok-value-123', 'dXNlcjpwYXNz', 'mary@example.com', '203.0.113.9' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text, $secret );
		}
		$this->assertStringContainsString( '[nested] => Array', $text, 'nested arrays keep their shape' );
		$this->assertStringContainsString( 'm***@e***.com', $text );

		Settings::update( array( 'share_customer_contact' => true ) );
		$shared = implode( "\n", $this->assertOk( $this->run_ability( 'get-error-log', array( 'lines' => 50 ) ) )['lines'] );
		$this->assertStringContainsString( 'mary@example.com', $shared );
		$this->assertStringNotContainsString( 'hunter2-print-r', $shared, 'credentials stay masked when contact details are shared' );
		remove_filter( 'site_switchboard_error_log_path', $path );
		unlink( $log );
	}

	public function test_get_user_on_multisite_hides_users_of_other_sites(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$outsider = self::factory()->user->create( array( 'role' => 'editor' ) );
		remove_user_from_blog( $outsider, get_current_blog_id() );
		$member = self::factory()->user->create( array( 'role' => 'editor' ) );

		$out = $this->run_ability( 'get-user', array( 'user_id' => $outsider ) );
		$this->assertWPError( $out );
		$this->assertSame( 'site_switchboard_not_found', $out->get_error_code() );
		$this->assertOk( $this->run_ability( 'get-user', array( 'user_id' => $member ) ) );
	}
}
