<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\CallGuard;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Preview;
use RebelCode\SiteSwitchboard\Safety\Tier;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Risk_Approvals extends TestCase {

	private const BRIDGED_WRITE       = 'risk-test/tag-item';
	private const BRIDGED_DESTRUCTIVE = 'risk-test/purge';

	/** @var array<int,string> */
	private array $mails = array();

	private static int $pack_runs = 0;

	public function set_up(): void {
		parent::set_up();
		Guard::end_call();
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = (string) ( $atts['subject'] ?? '' );
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		foreach ( array( self::BRIDGED_WRITE, self::BRIDGED_DESTRUCTIVE, 'site-switchboard/riskpack-reset', 'site-switchboard/riskpack-wipe' ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
			Write::forget( $name );
		}
		Packs::unregister( 'riskpack' );
		Guard::end_call();
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private function use_profile( string $mode, string $session = 'sess-a', array $fields = array() ): array {
		$profile = Repository::get(
			Repository::create(
				array_merge(
					array(
						'name'          => 'Risk ' . $mode . wp_rand(),
						'preset'        => Presets::FULL,
						'approval_mode' => $mode,
						'user_id'       => $this->admin_id,
					),
					$fields
				)
			)
		);
		Profiles::activate( $profile );
		Context::set( new Context( $session, 'app-password', $this->admin_id, 'cred-a' ) );
		return $profile;
	}

	private function asks( string $ability, bool $destructive, bool $forced = false, array $input = array() ): ?GuardException {
		try {
			Guard::check( $ability, $input ? $input : array( 'n' => wp_rand() ), $destructive, $forced );
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	private function approve_session( GuardException $e ): bool {
		return Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION );
	}

	private function register_bridged(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			if ( ! wp_has_ability_category( 'risk-test' ) ) {
				wp_register_ability_category( 'risk-test', array( 'label' => 'Risk tests', 'description' => 'Test' ) );
			}
			$abilities = array(
				self::BRIDGED_WRITE       => false,
				self::BRIDGED_DESTRUCTIVE => true,
			);
			foreach ( $abilities as $name => $destructive ) {
				wp_register_ability(
					$name,
					array(
						'label'               => 'Label of ' . $name,
						'description'         => 'Removes every widget in the named bin.',
						'category'            => 'risk-test',
						'input_schema'        => array( 'type' => 'object' ),
						'execute_callback'    => static function () {
							return array( 'ran' => true );
						},
						'permission_callback' => '__return_true',
						'meta'                => array(
							'mcp'         => array( 'public' => true ),
							'annotations' => array(
								'readonly'    => false,
								'destructive' => $destructive,
								'idempotent'  => false,
							),
						),
					)
				);
			}
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
	}

	private function bridged_code( string $ability, array $input = array() ): string {
		Guard::end_call();
		$error = CallGuard::guard_ability( $ability, $input ? $input : array( 'item' => 'x' . wp_rand() ) );
		return null === $error ? '' : $error->get_error_code();
	}

	private function order( string $status = 'processing', string $total = '50' ): \WC_Order {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		$product = new \WC_Product_Simple();
		$product->set_name( 'Blue mug' );
		$product->set_regular_price( $total );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order = wc_create_order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Buyer' );
		$order->set_billing_email( 'jane.buyer@example.com' );
		$order->set_payment_method( 'bacs' );
		$order->set_payment_method_title( 'Direct bank transfer' );
		$order->add_product( $product, 1 );
		$order->calculate_totals( false );
		$order->set_status( $status );
		$order->save();
		$this->mails = array();
		return wc_get_order( $order->get_id() );
	}

	private function run_ability( string $name, array $input ) {
		$ability = wp_get_ability( 'site-switchboard/' . $name );
		$this->assertNotNull( $ability, $name );
		return $ability->execute( $input );
	}

	public function test_tier_classification(): void {
		$this->assertSame( Tier::LOW, Tier::classify( 'site-switchboard/update-post', false, false ) );
		$this->assertSame( Tier::DESTRUCTIVE, Tier::classify( 'site-switchboard/delete-post', true, false ) );
		$this->assertSame( Tier::ALWAYS, Tier::classify( 'site-switchboard/create-woo-refund', true, true ) );
		$this->assertSame( Tier::ALWAYS, Tier::classify( 'site-switchboard/create-woo-refund', false, true ), 'forced wins over the destructive flag' );
		$this->assertSame( Tier::BRIDGED, Tier::classify( 'other/tag', false, false ) );
		$this->assertSame( Tier::ALWAYS, Tier::classify( 'other/purge', true, false ) );
		$this->assertTrue( Tier::session_grantable( Tier::LOW ) );
		foreach ( array( Tier::DESTRUCTIVE, Tier::ALWAYS, Tier::BRIDGED, '', Grants::TIER_TOOL ) as $tier ) {
			$this->assertFalse( Tier::session_grantable( $tier ), $tier );
		}
	}

	public function test_real_calls_store_their_tier_on_the_approval(): void {
		$this->use_profile( 'ask-all-writes' );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$live  = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$cases = array(
			Tier::LOW         => array( 'update-post', array( 'post_id' => $draft, 'title' => 'New' ) ),
			Tier::DESTRUCTIVE => array( 'trash-post', array( 'post_id' => $live ) ),
		);
		foreach ( $cases as $tier => list( $name, $input ) ) {
			$result = $this->run_ability( $name, $input );
			$this->assertWPError( $result, $name );
			$data = $result->get_error_data();
			$this->assertSame( $tier, Guard::get_approval( (int) $data['approval_id'] )['tier'], $name );
			$this->assertSame( $tier, $data['approval_tier'], $name );
		}
		$this->assertSame( 'draft', get_post_status( $draft ) );
		$this->assertSame( 'publish', get_post_status( $live ) );

		$order  = $this->order();
		$result = $this->run_ability( 'create-woo-refund', array( 'order_id' => $order->get_id(), 'amount' => '5' ) );
		$this->assertSame( Tier::ALWAYS, $result->get_error_data()['approval_tier'] );
	}

	public function test_the_refusal_offers_the_session_option_only_for_low_risk_calls(): void {
		$this->use_profile( 'ask-all-writes' );
		$low = $this->asks( 'site-switchboard/update-post', false )->to_wp_error();
		$this->assertSame( array( 'once', 'session' ), $low->get_error_data()['approval_options'] );
		$this->assertStringContainsString( 'approve this one, or approve all low-risk edits for this session', $low->get_error_message() );
		$this->assertStringContainsString( 'up to ' . Grants::session_writes() . ' changes', $low->get_error_message() );

		$destructive = $this->asks( 'site-switchboard/delete-post', true )->to_wp_error();
		$this->assertSame( array( 'once' ), $destructive->get_error_data()['approval_options'] );
		$this->assertStringNotContainsString( 'low-risk edits for this session', $destructive->get_error_message() );
		$this->assertStringContainsString( 'one at a time', $destructive->get_error_message() );
	}

	public function test_a_session_grant_covers_every_low_risk_tool_but_never_destructive_or_forced_calls(): void {
		$this->use_profile( 'ask-all-writes' );
		$this->assertTrue( $this->approve_session( $this->asks( 'site-switchboard/update-post', false ) ) );

		foreach ( array( 'update-post', 'update-post-meta', 'create-term', 'update-seo', 'update-menu-item' ) as $name ) {
			$this->assertNull( $this->asks( 'site-switchboard/' . $name, false ), $name . ' is covered' );
		}
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'destructive' );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', true ), 'the same tool, called destructively' );
		$this->assertNotNull( $this->asks( 'site-switchboard/create-woo-refund', true, true ), 'forced' );
		$this->assertSame( 1, $this->count_rows( 'grants', "kind = 'session' AND tier = 'low' AND ability = ''" ) );
	}

	public function test_a_session_grant_never_covers_other_plugins_writes(): void {
		$this->register_bridged();
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->trust_third_party_abilities();
		$this->use_profile( 'ask-all-writes' );
		$this->assertTrue( $this->approve_session( $this->asks( 'site-switchboard/update-post', false ) ) );

		$this->assertSame( 'site_switchboard_approval_required', $this->bridged_code( self::BRIDGED_DESTRUCTIVE ), 'bridged destructive' );
		$this->assertSame( 'site_switchboard_approval_required', $this->bridged_code( self::BRIDGED_WRITE ), 'bridged non-destructive' );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ), 'the grant itself still works' );
	}

	private function register_third_party_pack(): void {
		self::$pack_runs = 0;
		$ran             = static function () {
			++self::$pack_runs;
			return array( 'done' => true );
		};
		$allowed         = static function () {
			return current_user_can( 'edit_posts' );
		};
		$result          = site_switchboard_register_pack(
			'riskpack',
			array(
				'api_version' => 1,
				'label'       => 'Risk pack',
				'version'     => '1.0.0',
				'description' => 'A third-party pack for tier tests.',
				'restore'     => array(
					'rp_thing' => array( 'restore' => '__return_true' ),
				),
				'abilities'   => array(
					'riskpack-reset' => array(
						'label'       => 'Reset a thing',
						'description' => 'Writes on its own, outside the journal.',
						'input'       => array( 'id' => array( 'type' => 'string' ) ),
						'execute'     => $ran,
						'permission'  => $allowed,
						'risk'        => 'write',
						'object_type' => 'rp_thing',
					),
					'riskpack-wipe'  => array(
						'label'       => 'Wipe things',
						'description' => 'Removes every thing.',
						'input'       => array( 'id' => array( 'type' => 'string' ) ),
						'execute'     => $ran,
						'permission'  => $allowed,
						'risk'        => 'destructive',
						'object_type' => 'rp_thing',
					),
				),
			)
		);
		$this->assertTrue( $result );
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			Packs::register_abilities();
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
		$this->trust_third_party_abilities();
	}

	public function test_a_session_grant_never_covers_a_third_party_pack_write(): void {
		$this->register_third_party_pack();
		$this->assertTrue( Packs::is_third_party_ability( 'site-switchboard/riskpack-reset' ) );
		$this->assertSame( Tier::BRIDGED, Tier::classify( 'site-switchboard/riskpack-reset', false, false ), 'not low risk even with a restore handler' );
		$this->assertSame( Tier::ALWAYS, Tier::classify( 'site-switchboard/riskpack-wipe', true, false ) );
		$this->assertSame( Tier::LOW, Tier::classify( 'site-switchboard/update-post-seo', false, false ), 'bundled packs stay low risk' );

		$this->use_profile( 'ask-all-writes' );
		$this->assertTrue( $this->approve_session( $this->asks( 'site-switchboard/update-post', false ) ) );

		$result = $this->run_ability( 'riskpack-reset', array( 'id' => 'a' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( Tier::BRIDGED, $result->get_error_data()['approval_tier'] );
		$this->assertSame( array( 'once' ), $result->get_error_data()['approval_options'] );
		$this->assertFalse( Guard::decide( (int) $result->get_error_data()['approval_id'], 'approved', $this->admin_id, Guard::SCOPE_SESSION ) );
		$this->assertSame( 0, self::$pack_runs, 'the pack write did not run' );
		$this->assertStringContainsString( 'Writes on its own', $result->get_error_data()['preview'], 'previewed like another plugin\'s ability' );

		$wipe = $this->run_ability( 'riskpack-wipe', array( 'id' => 'a' ) );
		$this->assertSame( Tier::ALWAYS, $wipe->get_error_data()['approval_tier'] );
		$this->assertSame( 0, self::$pack_runs );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ), 'the grant still covers our own low-risk edits' );
	}

	public function test_only_low_risk_requests_can_be_approved_for_the_session(): void {
		$this->register_bridged();
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->trust_third_party_abilities();
		$this->use_profile( 'ask-all-writes' );

		$this->assertFalse( $this->approve_session( $this->asks( 'site-switchboard/delete-post', true ) ), 'destructive' );
		$this->assertFalse( $this->approve_session( $this->asks( 'site-switchboard/create-woo-refund', true, true ) ), 'forced' );
		foreach ( array( self::BRIDGED_DESTRUCTIVE, self::BRIDGED_WRITE ) as $name ) {
			Guard::end_call();
			$error = CallGuard::guard_ability( $name, array( 'item' => 'y' ) );
			$this->assertFalse( Guard::decide( (int) $error->get_error_data()['approval_id'], 'approved', $this->admin_id, Guard::SCOPE_SESSION ), $name );
		}
		$this->assertSame( 0, $this->count_rows( 'grants' ) );
	}

	public function test_ask_mode_never_needs_a_grant_for_low_risk_and_destructive_calls_ask_each_time(): void {
		$this->use_profile( 'ask' );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );
		$e = $this->asks( 'site-switchboard/delete-post', true );
		$this->assertSame( array( 'once' ), $e->options() );
		$this->assertFalse( $this->approve_session( $e ) );
		$this->assertTrue( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'a once approval covers only its own call' );
	}

	public function test_the_grant_is_capped_by_number_of_calls(): void {
		add_filter( 'site_switchboard_session_grant_writes', static fn() => 3 );
		$this->use_profile( 'ask-all-writes' );
		$first = $this->asks( 'site-switchboard/update-post', false, false, array( 'post_id' => 1 ) );
		$this->assertTrue( $this->approve_session( $first ) );

		$this->assertNull( $this->asks( 'site-switchboard/update-post', false, false, array( 'post_id' => 1 ) ), 'the approved call itself does not use the grant' );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );
		$this->assertNull( $this->asks( 'site-switchboard/create-term', false ) );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );
		$over = $this->asks( 'site-switchboard/update-post', false );
		$this->assertNotNull( $over, 'the fourth covered call asks again' );
		$this->assertStringContainsString( 'used all its changes', $over->getMessage() );
		$this->assertSame( array( 'once', 'session' ), $over->options(), 'a new session approval can be given' );

		$this->assertTrue( $this->approve_session( $over ) );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ), 'a fresh grant covers again' );
	}

	public function test_a_pending_low_risk_request_is_not_reused_when_the_call_becomes_an_oversized_batch(): void {
		$this->use_profile( 'ask-all-writes', 'sess-a', array( 'writes_per_session' => 5 ) );
		$input = array( 'n' => 42 );
		$small = $this->asks( 'site-switchboard/update-post', false, false, $input );
		$this->assertSame( array( 'once', 'session' ), $small->options() );

		try {
			Guard::check( 'site-switchboard/update-post', $input, false, false, 9 );
			$this->fail( 'Expected an approval request.' );
		} catch ( GuardException $big ) {
			$this->assertNotSame( $small->approval_id(), $big->approval_id() );
			$this->assertSame( array( 'once' ), $big->options() );
			$this->assertFalse( $this->approve_session( $big ) );
		}
		$row = Guard::get_approval( (int) $big->approval_id() );
		$this->assertSame( 1, (int) $row['forced'] );
		$this->assertSame( 9, (int) $row['writes'] );
		$this->assertSame( Tier::ALWAYS, $row['tier'] );
		$this->assertSame( Guard::STATUS_EXPIRED, Guard::get_approval( (int) $small->approval_id() )['status'] );
		$this->assertFalse( Guard::decide( (int) $small->approval_id(), 'approved', $this->admin_id, Guard::SCOPE_SESSION ), 'the old low-risk request can no longer be approved' );
		$this->assertFalse( Guard::decide( (int) $small->approval_id(), 'approved', $this->admin_id ) );
	}

	public function test_an_approval_for_a_batch_does_not_cover_a_larger_one(): void {
		$this->use_profile( 'ask-all-writes', 'sess-a', array( 'writes_per_session' => 20 ) );
		$input = array( 'n' => 7 );
		try {
			Guard::check( 'site-switchboard/update-post', $input, false, false, 4 );
			$this->fail( 'Expected an approval request.' );
		} catch ( GuardException $e ) {
			$this->assertTrue( Guard::decide( (int) $e->approval_id(), 'approved', $this->admin_id ) );
		}

		try {
			Guard::check( 'site-switchboard/update-post', $input, false, false, 5 );
			$this->fail( 'An approval for 4 must not cover 5.' );
		} catch ( GuardException $larger ) {
			$this->assertNotSame( $e->approval_id(), $larger->approval_id() );
		}
		$this->assertSame( Guard::STATUS_APPROVED, Guard::get_approval( (int) $e->approval_id() )['status'], 'still unused' );

		Guard::check( 'site-switchboard/update-post', $input, false, false, 4 );
		$this->assertSame( Guard::STATUS_EXECUTED, Guard::get_approval( (int) $e->approval_id() )['status'] );
	}

	public function test_the_cap_never_exceeds_the_connections_changes_per_session(): void {
		$this->use_profile( 'ask-all-writes', 'sess-a', array( 'writes_per_session' => 7 ) );
		$this->assertSame( 7, Grants::session_writes() );
		$this->use_profile( 'ask-all-writes', 'sess-a', array( 'writes_per_session' => 0 ) );
		$this->assertSame( Grants::DEFAULT_SESSION_WRITES, Grants::session_writes() );
	}

	public function test_the_grant_expires_and_never_outlives_the_approval_lifetime(): void {
		global $wpdb;
		Settings::update( array( 'approval_ttl' => 15 * MINUTE_IN_SECONDS ) );
		$this->assertSame( 15 * MINUTE_IN_SECONDS, Grants::session_ttl() );
		$this->use_profile( 'ask-all-writes' );
		$this->assertTrue( $this->approve_session( $this->asks( 'site-switchboard/update-post', false ) ) );
		$expires = (int) strtotime( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT expires_at FROM %i', Schema::table( 'grants' ) ) ) . ' UTC' );
		$this->assertEqualsWithDelta( time() + 15 * MINUTE_IN_SECONDS, $expires, 5 );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', false ) );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s', Schema::table( 'grants' ), gmdate( 'Y-m-d H:i:s', time() - 5 ) ) );
		$e = $this->asks( 'site-switchboard/update-post', false );
		$this->assertNotNull( $e );
		$this->assertStringNotContainsString( 'used all its changes', $e->getMessage() );

		Settings::update( array( 'approval_ttl' => 0 ) );
		$this->assertSame( 2 * HOUR_IN_SECONDS, Grants::session_ttl() );
	}

	public function test_per_tool_grants_from_before_tiers_are_migrated_and_keep_working_until_they_expire(): void {
		global $wpdb;
		$profile = $this->use_profile( 'ask' );
		$context = Context::current();
		$table   = Schema::table( 'grants' );
		$wpdb->insert(
			$table,
			array(
				'kind'       => 'session',
				'profile_id' => $profile['id'],
				'session_id' => $context->grant_key(),
				'user_id'    => $this->admin_id,
				'client_id'  => 'app-password',
				'ability'    => 'site-switchboard/delete-post',
				'created_by' => $this->admin_id,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);
		$legacy = (int) $wpdb->insert_id;
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'an untagged row is not read as a tier grant' );

		update_option( Schema::VERSION_OPTION, 6 );
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::VERSION_OPTION ) );
		$this->assertSame( Grants::TIER_TOOL, $wpdb->get_var( $wpdb->prepare( 'SELECT tier FROM %i WHERE id = %d', $table, $legacy ) ) );

		$this->assertNull( $this->asks( 'site-switchboard/delete-post', true ), 'the old grant still covers its tool' );
		$this->assertNull( $this->asks( 'site-switchboard/delete-post', true ), 'with no cap, as before' );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-term', true ), 'and only that tool' );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true, true ), 'never a forced call' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT writes FROM %i WHERE id = %d', $table, $legacy ) ) );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d', $table, gmdate( 'Y-m-d H:i:s', time() - 5 ), $legacy ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', true ), 'until it expires' );
	}

	public function test_refund_preview_shows_what_will_happen(): void {
		$order = $this->order( 'processing', '50' );
		$this->use_profile( 'ask' );

		$result = $this->run_ability( 'create-woo-refund', array( 'order_id' => $order->get_id(), 'amount' => '20', 'reason' => 'Chipped' ) );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$preview = Preview::decode( (string) Guard::get_approval( (int) $result->get_error_data()['approval_id'] )['preview'] );
		$this->assertNotNull( $preview, 'stored on the approval' );
		$this->assertSame( 'woo_refund', $preview['kind'] );
		$this->assertStringContainsString( '20.00 ' . $order->get_currency(), $preview['title'] );
		$this->assertStringContainsString( '#' . $order->get_order_number(), $preview['title'] );

		$facts = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( '#' . $order->get_order_number(), $facts['Order'] );
		$this->assertStringNotContainsString( 'jane.buyer@example.com', $facts['Customer'], 'masked while contact sharing is off' );
		$this->assertStringNotContainsString( 'Jane', $facts['Customer'] );
		$this->assertSame( '20.00 ' . $order->get_currency(), $facts['Amount'] );
		$this->assertStringContainsString( 'Partial', $facts['Refund'] );
		$this->assertStringContainsString( '30.00', $facts['Refund'] );
		$this->assertStringContainsString( 'Manual', $facts['Money'] );
		$this->assertStringContainsString( 'None', $facts['Line items'] );
		$this->assertStringStartsWith( 'No', $facts['Restock'] );
		$this->assertSame( 'Processing', $facts['Order status'] );
		$this->assertSame( 'Chipped', $facts['Reason'] );

		$lists = array_column( $preview['lists'], 'items', 'label' );
		$this->assertSame( array( '1 × Blue mug (50.00 ' . $order->get_currency() . ')' ), $lists['Items on the order'] );
		$this->assertContains( 'Refunded order, to the customer', $lists['Emails WooCommerce sends'] );

		$text = $result->get_error_data()['preview'];
		$this->assertStringContainsString( 'Refunded order, to the customer', $text );
		$this->assertStringContainsString( 'What it will do', $result->get_error_message() );
		$this->assertStringContainsString( 'Amount: 20.00', $result->get_error_message() );
	}

	public function test_a_full_gateway_refund_preview_names_the_gateway_and_the_status_change(): void {
		$order = $this->order( 'processing', '50' );
		Settings::update( array( 'share_customer_contact' => true ) );
		$preview = Preview::normalize( Packs::preview( 'site-switchboard/create-woo-refund', array( 'order_id' => $order->get_id(), 'amount' => '50', 'api_refund' => true, 'confirm_api_refund' => true ) ) );
		$facts   = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( 'Jane Buyer <jane.buyer@example.com>', $facts['Customer'], 'shown as stored when sharing is on' );
		$this->assertStringContainsString( 'Full', $facts['Refund'] );
		$this->assertStringContainsString( 'through Direct bank transfer', $facts['Money'] );
		$this->assertSame( 'Processing → Refunded', $facts['Order status'] );
		$this->assertContains( 'Refunded order, to the customer', array_column( $preview['lists'], 'items', 'label' )['Emails WooCommerce sends'] );
	}

	public function test_status_change_preview_lists_the_emails_woocommerce_has_wired_and_enabled(): void {
		$order = $this->order( 'processing' );
		$this->use_profile( 'ask' );

		$result = $this->run_ability( 'update-woo-order-status', array( 'order_id' => $order->get_id(), 'status' => 'completed' ) );
		$preview = Preview::decode( (string) Guard::get_approval( (int) $result->get_error_data()['approval_id'] )['preview'] );
		$this->assertSame( 'woo_order_status', $preview['kind'] );
		$this->assertSame( 'Order #' . $order->get_order_number() . ': Processing → Completed', $preview['title'] );
		$facts = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( 'Processing → Completed', $facts['Status'] );
		$this->assertStringNotContainsString( 'jane.buyer@example.com', $facts['Customer'] );
		$this->assertSame( array( 'Completed order, to the customer' ), array_column( $preview['lists'], 'items', 'label' )['Emails WooCommerce sends'] );
		$this->assertStringContainsString( 'Completed order, to the customer', $result->get_error_data()['preview'] );

		$pending = $this->order( 'pending' );
		$emails  = array_column( Preview::normalize( Packs::preview( 'site-switchboard/update-woo-order-status', array( 'order_id' => $pending->get_id(), 'status' => 'processing' ) ) )['lists'], 'items', 'label' )['Emails WooCommerce sends'];
		$this->assertContains( 'New order, to the store', $emails );
		$this->assertContains( 'Processing order, to the customer', $emails );

		add_filter( 'woocommerce_email_enabled_customer_completed_order', '__return_false' );
		$emails = array_column( Preview::normalize( Packs::preview( 'site-switchboard/update-woo-order-status', array( 'order_id' => $order->get_id(), 'status' => 'completed' ) ) )['lists'], 'items', 'label' )['Emails WooCommerce sends'];
		$this->assertSame( array(), $emails, 'an email turned off in WooCommerce is not listed' );

		$emails = array_column( Preview::normalize( Packs::preview( 'site-switchboard/update-woo-order-status', array( 'order_id' => $order->get_id(), 'status' => 'on-hold' ) ) )['lists'], 'items', 'label' )['Emails WooCommerce sends'];
		$this->assertSame( array(), $emails, 'processing to on-hold sends nothing' );
	}

	public function test_bridged_preview_shows_label_description_annotations_and_scrubbed_input(): void {
		$this->register_bridged();
		Settings::update( array( 'bridge_public_abilities' => true ) );
		$this->trust_third_party_abilities();
		$this->use_profile( 'ask' );

		$secret = 'sk_live_' . str_repeat( 'a1B2', 6 );
		$input  = array(
			'bin'     => 'kitchen',
			'api_key' => 'plain-value-123',
			'note'    => 'use ' . $secret,
		);
		Guard::end_call();
		$error   = CallGuard::guard_ability( self::BRIDGED_DESTRUCTIVE, $input );
		$row     = Guard::get_approval( (int) $error->get_error_data()['approval_id'] );
		$preview = Preview::decode( (string) $row['preview'] );

		$this->assertSame( 'bridged', $preview['kind'] );
		$this->assertSame( 'Label of ' . self::BRIDGED_DESTRUCTIVE, $preview['title'] );
		$facts = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( 'Removes every widget in the named bin.', $facts['Description'] );
		$this->assertSame( 'risk-test', $facts['Plugin'] );
		$this->assertSame( array( 'readonly: false', 'destructive: true', 'idempotent: false' ), array_column( $preview['lists'], 'items', 'label' )['Annotations'] );
		$this->assertStringContainsString( '"bin": "kitchen"', $preview['code'], 'pretty-printed' );
		$this->assertStringNotContainsString( 'plain-value-123', $preview['code'] );
		$this->assertStringNotContainsString( $secret, $preview['code'] );
		$this->assertStringNotContainsString( 'plain-value-123', (string) $row['preview'] );
		$this->assertStringContainsString( 'Removes every widget', $error->get_error_data()['preview'] );
	}

	public function test_computing_a_preview_has_no_side_effects(): void {
		$order    = $this->order( 'processing', '50' );
		$id       = $order->get_id();
		$notes    = count( wc_get_order_notes( array( 'order_id' => $id ) ) );
		$stock    = wc_get_product( current( $order->get_items() )->get_product_id() )->get_stock_quantity();
		$actions  = array( 'woocommerce_order_partially_refunded', 'woocommerce_order_fully_refunded', 'woocommerce_refund_created', 'woocommerce_order_status_changed', 'woocommerce_order_status_completed' );
		$fired    = array_map( 'did_action', $actions );
		$sent     = did_action( 'woocommerce_email_sent' );
		$this->use_profile( 'ask' );

		$calls = array(
			array( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '50' ) ),
			array( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '10', 'api_refund' => true, 'confirm_api_refund' => true ) ),
			array( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'completed' ) ),
		);
		foreach ( $calls as list( $name, $input ) ) {
			Packs::preview( 'site-switchboard/' . $name, $input );
			$result = $this->run_ability( $name, $input );
			if ( is_wp_error( $result ) && 'site_switchboard_gateway_cannot_refund' === $result->get_error_code() ) {
				continue;
			}
			$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code(), $name );
			$this->assertNotNull( Preview::decode( (string) Guard::get_approval( (int) $result->get_error_data()['approval_id'] )['preview'] ), $name );
		}

		$fresh = wc_get_order( $id );
		$this->assertCount( 0, $fresh->get_refunds(), 'no refund created' );
		$this->assertSame( 'processing', $fresh->get_status(), 'no status change' );
		$this->assertSame( $notes, count( wc_get_order_notes( array( 'order_id' => $id ) ) ), 'no order note' );
		$this->assertSame( $stock, wc_get_product( current( $fresh->get_items() )->get_product_id() )->get_stock_quantity(), 'stock untouched' );
		$this->assertSame( $fired, array_map( 'did_action', $actions ), 'no refund or status action fired' );
		$this->assertSame( $sent, did_action( 'woocommerce_email_sent' ) );
		$this->assertSame( array(), $this->mails, 'no email sent' );
	}

	public function test_approvals_screen_shows_the_preview_tier_and_the_right_buttons(): void {
		$order = $this->order( 'processing' );
		$this->use_profile( 'ask-all-writes' );
		$this->run_ability( 'update-woo-order-status', array( 'order_id' => $order->get_id(), 'status' => 'completed' ) );

		ob_start();
		ApprovalsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'What it will do:', $html );
		$this->assertStringContainsString( 'Processing → Completed', $html );
		$this->assertStringContainsString( 'Completed order, to the customer', $html );
		$this->assertStringContainsString( 'Approve this one', $html );
		$this->assertStringNotContainsString( 'Approve all low-risk edits for this session', $html, 'a forced request is approved once' );

		$this->asks( 'site-switchboard/update-post', false );
		ob_start();
		ApprovalsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Approve all low-risk edits for this session', $html );
		$this->assertStringContainsString( 'Low-risk edit', $html );
	}
}
