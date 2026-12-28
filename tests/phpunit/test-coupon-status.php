<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerceWrites;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

class Test_Coupon_Status extends AbilitiesTestCase {

	private int $cron_ran = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		update_option( 'woocommerce_enable_coupons', 'yes' );
		// WordPress schedules posts of every registered type. Its test suite drops WooCommerce's types, and that hook after each test.
		if ( ! post_type_exists( 'shop_coupon' ) ) {
			register_post_type( 'shop_coupon', array( 'capability_type' => 'shop_coupon', 'map_meta_cap' => true, 'public' => false ) );
		}
		add_action( 'future_shop_coupon', '_future_post_hook', 5, 2 );
	}

	private function make( string $code, array $args = array() ): array {
		return $this->assertOk( $this->run_ability( 'create-woo-coupon', array_merge( array( 'code' => $code, 'discount_type' => 'percent', 'amount' => '5' ), $args ) ) );
	}

	private function assertCouponStatus( string $status, int $id, string $code ): void {
		global $wpdb;
		$this->assertSame( $status, $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ) ), 'in the database' );
		$this->assertSame( $status, get_post_status( $id ), 'in the post cache' );
		$this->assertSame( 'publish' === $status ? $id : 0, wc_get_coupon_id_by_code( $code ), 'what a shopper typing the code gets' );
	}

	private function recorded( int $change_id, string $side ) {
		return json_decode( Journal::get_change( $change_id )[ $side ], true );
	}

	/**
	 * @return array<int,string>
	 */
	private function audit_events(): array {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i', Schema::table( 'audit' ) ) );
	}

	private function force_status( string $status, bool $also_trash = false ): void {
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) use ( $status, $also_trash ) {
				if ( 'shop_coupon' === $data['post_type'] && ( $also_trash || 'trash' !== $data['post_status'] ) ) {
					$data['post_status'] = $status;
				}
				return $data;
			},
			PHP_INT_MAX
		);
	}

	public function test_a_new_coupon_without_a_status_is_a_draft_and_was_never_live(): void {
		$seen = array();
		add_action(
			'transition_post_status',
			static function ( $now, $before, $post ) use ( &$seen ) {
				if ( 'shop_coupon' === $post->post_type ) {
					$seen[] = $now;
				}
			},
			10,
			3
		);
		$this->require_approval();
		$made = $this->make( 'nostatus' );
		$this->assertSame( 'draft', $made['status'] );
		$this->assertCouponStatus( 'draft', $made['id'], 'nostatus' );
		$this->assertNotContains( 'publish', $seen, 'not even for a moment' );
		$this->assertNotEmpty( $seen );
		$this->assertSame( 'draft', $this->recorded( $made['change_id'], 'after' )['status'] );
		$this->assertFalse( has_filter( 'woocommerce_new_coupon_data' ) );
	}

	public function test_a_new_coupon_created_as_a_draft_is_a_draft(): void {
		$made = $this->make( 'asdraft', array( 'status' => 'draft' ) );
		$this->assertSame( 'draft', $made['status'] );
		$this->assertCouponStatus( 'draft', $made['id'], 'asdraft' );
	}

	public function test_an_approved_new_coupon_is_published(): void {
		$this->require_approval();
		$args = array( 'code' => 'golive', 'discount_type' => 'percent', 'amount' => '5', 'status' => 'publish' );
		$held = $this->run_ability( 'create-woo-coupon', $args );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$made = $this->make( 'golive', array( 'status' => 'publish' ) );
		$this->assertSame( 'publish', $made['status'] );
		$this->assertCouponStatus( 'publish', $made['id'], 'golive' );
		$this->assertSame( 'publish', $this->recorded( $made['change_id'], 'after' )['status'] );
	}

	public function test_an_approved_draft_goes_live_and_the_undo_makes_it_a_draft_again(): void {
		$this->require_approval();
		$id   = $this->make( 'uplift' )['id'];
		$args = array( 'coupon_id' => $id, 'status' => 'publish' );
		$held = $this->run_ability( 'update-woo-coupon', $args );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$done = $this->assertOk( $this->run_ability( 'update-woo-coupon', $args ) );
		$this->assertSame( 'publish', $done['status'] );
		$this->assertCouponStatus( 'publish', $id, 'uplift' );
		$this->assertSame( array( 'status' => 'draft' ), $this->recorded( $done['change_id'], 'before' ) );
		$this->assertSame( array( 'status' => 'publish' ), $this->recorded( $done['change_id'], 'after' ) );

		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertCouponStatus( 'draft', $id, 'uplift' );
	}

	public function test_a_live_coupon_becomes_a_draft_and_the_undo_publishes_it_again(): void {
		$id = $this->make( 'pullme', array( 'status' => 'publish' ) )['id'];
		$this->assertSame( $id, wc_get_coupon_id_by_code( 'pullme' ), 'WooCommerce has the code cached' );
		$done = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'status' => 'draft', 'amount' => '7' ) ) );
		$this->assertSame( 'draft', $done['status'] );
		$this->assertCouponStatus( 'draft', $id, 'pullme' );
		$this->assertSame( 'publish', $this->recorded( $done['change_id'], 'before' )['status'] );
		$this->assertSame( 'draft', $this->recorded( $done['change_id'], 'after' )['status'] );

		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertCouponStatus( 'publish', $id, 'pullme' );
		$this->assertSame( '5', ( new \WC_Coupon( $id ) )->get_amount() );
	}

	public function test_undoing_a_new_live_coupon_takes_its_code_away(): void {
		$made = $this->make( 'oneday', array( 'status' => 'publish' ) );
		$this->assertCouponStatus( 'publish', $made['id'], 'oneday' );
		$this->assertTrue( Journal::undo_change( $made['change_id'] ) );
		$this->assertCouponStatus( 'trash', $made['id'], 'oneday' );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public function data_nested_saves(): array {
		return array(
			'before the coupon is saved, another code' => array( 'woocommerce_before_data_object_save', 'other' ),
			'before the coupon is saved, the same code' => array( 'woocommerce_before_data_object_save', 'mine' ),
			'while its data is filtered, another code' => array( 'woocommerce_new_coupon_data', 'other' ),
			'while its data is filtered, the same code' => array( 'woocommerce_new_coupon_data', 'mine' ),
			'right after the post is stored'           => array( 'woocommerce_new_coupon', 'other' ),
		);
	}

	/**
	 * @dataProvider data_nested_saves
	 */
	public function test_a_coupon_another_plugin_saves_during_ours_is_left_alone( string $hook, string $code ): void {
		$other = 0;
		$first = array();
		add_action(
			'transition_post_status',
			static function ( $now, $before, $post ) use ( &$first ) {
				if ( 'shop_coupon' === $post->post_type ) {
					$first += array( $post->ID => $now );
				}
			},
			10,
			3
		);
		add_filter(
			$hook,
			static function ( $value ) use ( &$other, $code ) {
				if ( 0 === $other ) {
					$other  = -1;
					$coupon = new \WC_Coupon();
					$coupon->set_code( $code );
					$coupon->set_amount( '1' );
					$coupon->set_status( 'publish' );
					$coupon->save();
					$other = $coupon->get_id();
				}
				return $value;
			}
		);
		$made = $this->make( 'mine' );
		$this->assertGreaterThan( 0, $other );
		$this->assertNotSame( $other, $made['id'] );
		$this->assertSame( 'draft', $first[ $made['id'] ], 'ours was a draft from the start' );
		$this->assertSame( 'publish', $first[ $other ], 'the other one never got our status' );
		$this->assertSame( 'draft', get_post_status( $made['id'] ) );
		$this->assertSame( 'publish', get_post_status( $other ) );
		$this->assertSame( $other, wc_get_coupon_id_by_code( $code ) );
	}

	public function test_a_new_coupon_forced_live_goes_to_the_trash_and_the_error_says_so(): void {
		$this->require_approval();
		$this->force_status( 'publish' );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'forced', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertStringContainsString( 'moved to the trash', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertSame( 'trash', $data['coupon_status'] );
		$this->assertSame( 'draft', $data['wanted_status'] );
		$this->assertCouponStatus( 'trash', $data['coupon_id'], 'forced' );
		$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );
		$this->assertNull( $this->recorded( $data['change_id'], 'before' ) );
		$this->assertSame( 'trash', $this->recorded( $data['change_id'], 'after' )['status'] );
	}

	public function test_a_plugin_that_also_blocks_the_trash_does_not_keep_the_coupon_live(): void {
		$this->force_status( 'publish', true );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'stubborn', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertCouponStatus( 'trash', $result->get_error_data()['coupon_id'], 'stubborn' );
	}

	public function test_a_plugin_that_publishes_once_right_after_the_save_is_corrected(): void {
		add_action(
			'woocommerce_new_coupon',
			static function ( $id ) {
				wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
				wc_get_coupon_id_by_code( 'nudged' );
			}
		);
		$made = $this->make( 'nudged' );
		$this->assertCouponStatus( 'draft', $made['id'], 'nudged' );
	}

	public function test_a_status_change_another_plugin_blocks_is_an_error_with_the_real_status(): void {
		$id = $this->make( 'stuck', array( 'status' => 'publish' ) )['id'];
		$this->force_status( 'publish' );
		$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'status' => 'draft', 'amount' => '9' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertStringContainsString( 'its status is Published, not Draft', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertSame( 'publish', $data['coupon_status'] );
		$this->assertCouponStatus( 'publish', $id, 'stuck' );
		$this->assertSame( array( 'amount' => '5' ), $this->recorded( $data['change_id'], 'before' ), 'the status did not change, so it is not recorded as changed' );
		$this->assertSame( array( 'amount' => '9' ), $this->recorded( $data['change_id'], 'after' ) );
	}

	public function test_an_undo_another_plugin_blocks_is_not_reported_as_done(): void {
		$made = $this->make( 'sticky' );
		$done = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $made['id'], 'status' => 'publish' ) ) );
		$this->force_status( 'publish' );
		$this->assertFalse( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( Journal::ERROR_COUPON_PUBLISHED, Journal::last_error() );
		$this->assertNull( Journal::get_change( $done['change_id'] )['undone_at'] );
		$this->assertCouponStatus( 'publish', $made['id'], 'sticky' );
	}

	public function test_an_approved_coupon_kept_as_a_draft_is_an_error_and_so_is_its_undo(): void {
		$live = $this->make( 'wanted', array( 'status' => 'publish' ) )['id'];
		$done = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $live, 'status' => 'draft' ) ) );
		$this->force_status( 'draft' );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'held', 'discount_type' => 'percent', 'amount' => '5', 'status' => 'publish' ) );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'its status is Draft, not Published', $result->get_error_message() );
		$this->assertSame( 'draft', $this->recorded( $result->get_error_data()['change_id'], 'after' )['status'] );
		$this->assertCouponStatus( 'draft', $result->get_error_data()['coupon_id'], 'held' );

		$this->assertFalse( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( Journal::ERROR_COUPON_UNPUBLISHED, Journal::last_error() );
	}

	public function test_the_undo_notices_say_what_the_coupon_is_now(): void {
		$text = static function ( string $code ): string {
			$_GET['site_switchboard_notice'] = $code;
			ob_start();
			Screens::notice();
			unset( $_GET['site_switchboard_notice'] );
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( 'still published', $text( 'undo_coupon_published' ) );
		$this->assertStringContainsString( 'not published', $text( 'undo_coupon_unpublished' ) );
	}

	/**
	 * Another plugin reports an error once the coupon is saved, and may have changed its status first.
	 */
	private function refuse_after_save( string $hook, string $status = '', ?\Throwable $error = null ): void {
		add_action(
			$hook,
			static function ( $id ) use ( $status, $error ) {
				global $wpdb;
				if ( '' !== $status ) {
					$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) );
					clean_post_cache( $id );
				}
				throw $error ?? new \WC_Data_Exception( 'not_this_one', 'Not this coupon.' );
			}
		);
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function data_live_statuses(): array {
		return array(
			'published' => array( 'publish' ),
			'scheduled' => array( 'future' ),
		);
	}

	/**
	 * @dataProvider data_live_statuses
	 */
	public function test_a_new_coupon_that_went_live_before_an_error_goes_to_the_trash( string $status ): void {
		$this->require_approval();
		$this->refuse_after_save( 'woocommerce_new_coupon', $status );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'cutshort', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertStringContainsString( 'moved to the trash', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertCouponStatus( 'trash', $data['coupon_id'], 'cutshort' );
		$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );
		$this->assertNull( $this->recorded( $data['change_id'], 'before' ) );
		$this->assertSame( 'trash', $this->recorded( $data['change_id'], 'after' )['status'] );
	}

	public function test_a_new_coupon_saved_before_an_error_is_recorded_and_can_be_undone(): void {
		$this->refuse_after_save( 'woocommerce_new_coupon' );
		foreach ( array( 'draft' => 'Draft', 'publish' => 'Published' ) as $status => $label ) {
			$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'kept-' . $status, 'discount_type' => 'percent', 'amount' => '5', 'status' => $status ) );
			$this->assertWPError( $result );
			$this->assertStringContainsString( 'Not this coupon.', $result->get_error_message() );
			$this->assertStringContainsString( 'Its status is ' . $label . '.', $result->get_error_message() );
			$data = $result->get_error_data();
			$this->assertCouponStatus( $status, $data['coupon_id'], 'kept-' . $status );
			$this->assertSame( $status, $this->recorded( $data['change_id'], 'after' )['status'] );
			$this->assertTrue( Journal::undo_change( $data['change_id'] ) );
			$this->assertCouponStatus( 'trash', $data['coupon_id'], 'kept-' . $status );
		}
		$this->assertNotContains( 'unapproved_coupon_unpublished', $this->audit_events(), 'an approved live coupon is left alone' );
	}

	public function test_a_new_coupon_refused_before_it_was_saved_leaves_no_record(): void {
		$this->refuse_after_save( 'woocommerce_before_data_object_save' );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'neverwas', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_woo_rejected', $result->get_error_code() );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'neverwas' ) );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	/**
	 * @dataProvider data_live_statuses
	 */
	public function test_an_edit_that_went_live_before_an_error_goes_back_to_a_draft( string $status ): void {
		$id = $this->make( 'editcut' )['id'];
		$this->refuse_after_save( 'woocommerce_update_coupon', $status );
		$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertStringContainsString( 'Its status is Draft.', $result->get_error_message() );
		$this->assertCouponStatus( 'draft', $id, 'editcut' );
		$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );
		$this->assertSame( array( 'amount' => '90' ), $this->recorded( $result->get_error_data()['change_id'], 'after' ) );
	}

	public function test_an_edit_saved_before_an_error_keeps_its_status_and_is_recorded(): void {
		foreach ( array( 'draft', 'publish' ) as $status ) {
			$id = $this->make( 'editkept-' . $status, array( 'status' => $status ) )['id'];
			$this->refuse_after_save( 'woocommerce_update_coupon' );
			$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) );
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_woo_rejected', $result->get_error_code() );
			$this->assertStringContainsString( 'Not this coupon.', $result->get_error_message() );
			$this->assertCouponStatus( $status, $id, 'editkept-' . $status );
			$this->assertSame( array( 'amount' => '90' ), $this->recorded( $result->get_error_data()['change_id'], 'after' ) );
		}
		$this->assertNotContains( 'unapproved_coupon_unpublished', $this->audit_events() );
	}

	/**
	 * @return array<string,array{0:string,1:string,2:string}> The status another plugin sets, the one the coupon ends with and its label.
	 */
	public function data_broken_plugins(): array {
		return array(
			'published first'   => array( 'publish', 'trash', 'Trash' ),
			'status left alone' => array( '', 'draft', 'Draft' ),
		);
	}

	private function assertPlainError( $result, string $label ): array {
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertStringNotContainsString( 'undefined_thing', $result->get_error_message(), 'written for developers' );
		$this->assertStringContainsString( 'Its status is ' . $label . '.', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertStringContainsString( 'undefined_thing', $data['exception_message'], 'the adapter writes it to the PHP log' );
		return $data;
	}

	/**
	 * @dataProvider data_broken_plugins
	 */
	public function test_a_new_coupon_is_checked_and_recorded_when_another_plugin_breaks( string $status, string $ends, string $label ): void {
		$this->require_approval();
		$this->refuse_after_save( 'woocommerce_new_coupon', $status, new \Error( 'Call to undefined function undefined_thing()' ) );
		$data = $this->assertPlainError( $this->run_ability( 'create-woo-coupon', array( 'code' => 'broken', 'discount_type' => 'percent', 'amount' => '5' ) ), $label );
		$this->assertCouponStatus( $ends, $data['coupon_id'], 'broken' );
		$this->assertNull( $this->recorded( $data['change_id'], 'before' ) );
		$this->assertSame( $ends, $this->recorded( $data['change_id'], 'after' )['status'] );
		$this->assertSame( '' !== $status, in_array( 'unapproved_coupon_unpublished', $this->audit_events(), true ) );
	}

	/**
	 * @dataProvider data_broken_plugins
	 */
	public function test_an_edit_is_checked_and_recorded_when_another_plugin_breaks( string $status ): void {
		$id = $this->make( 'editbroken' )['id'];
		$this->require_approval();
		$this->refuse_after_save( 'woocommerce_update_coupon', $status, new \Error( 'Call to undefined function undefined_thing()' ) );
		$data = $this->assertPlainError( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) ), 'Draft' );
		$this->assertCouponStatus( 'draft', $id, 'editbroken' );
		$this->assertSame( array( 'amount' => '90' ), $this->recorded( $data['change_id'], 'after' ) );
		$this->assertSame( '' !== $status, in_array( 'unapproved_coupon_unpublished', $this->audit_events(), true ) );
	}

	public function test_a_new_coupon_another_plugin_broke_before_it_was_saved_leaves_no_record(): void {
		$this->refuse_after_save( 'woocommerce_before_data_object_save', '', new \Error( 'Call to undefined function undefined_thing()' ) );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'neverbroke', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_create_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'undefined_thing', $result->get_error_message() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	/**
	 * Another plugin publishes the coupon once it is saved, and again on every
	 * later change of its status, each time followed by an error.
	 */
	private function break_status_changes( string $saved ): void {
		$publish = static function ( int $id ): void {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			wc_get_coupon_id_by_code( get_post( $id )->post_title );
			wp_cache_delete( _count_posts_cache_key( 'shop_coupon' ), 'counts' );
			wp_count_posts( 'shop_coupon' );
		};
		add_action( $saved, $publish );
		add_action(
			'transition_post_status',
			static function ( $now, $before, $post ) use ( $publish ) {
				if ( 'shop_coupon' === $post->post_type && 'new' !== $before ) {
					$publish( $post->ID );
					throw new \Error( 'Call to undefined function undefined_thing()' );
				}
			},
			10,
			3
		);
	}

	private function assertTakenOffSale( string $status, int $id, string $code ): void {
		$this->assertCouponStatus( $status, $id, $code );
		$this->assertSame( 0, ( new \WC_Coupon( $code ) )->get_id(), 'read by its code' );
		$this->assertSame( 0, (int) wp_count_posts( 'shop_coupon' )->publish, 'in the cached counts' );
		$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );
	}

	public function test_a_new_coupon_goes_to_the_trash_when_every_status_change_fails(): void {
		$this->require_approval();
		$this->break_status_changes( 'woocommerce_new_coupon' );
		$data = $this->assertPlainError( $this->run_ability( 'create-woo-coupon', array( 'code' => 'alwaysbroken', 'discount_type' => 'percent', 'amount' => '5' ) ), 'Trash' );
		$this->assertTakenOffSale( 'trash', $data['coupon_id'], 'alwaysbroken' );
		$this->assertSame( 'trash', $this->recorded( $data['change_id'], 'after' )['status'] );
	}

	public function test_an_edited_coupon_goes_back_to_its_status_when_every_status_change_fails(): void {
		$draft     = $this->make( 'draftbroken' )['id'];
		$scheduled = $this->make( 'laterbroken' )['id'];
		$time      = time() + DAY_IN_SECONDS;
		$this->set_schedule( $scheduled, $time );
		$this->require_approval();
		$this->break_status_changes( 'woocommerce_update_coupon' );

		$data = $this->assertPlainError( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'amount' => '90' ) ), 'Draft' );
		$this->assertTakenOffSale( 'draft', $draft, 'draftbroken' );
		$this->assertSame( array( 'amount' => '90' ), $this->recorded( $data['change_id'], 'after' ) );

		$this->trust_all();
		$data = $this->assertPlainError( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $scheduled, 'amount' => '90' ) ), 'Scheduled' );
		$this->assertTakenOffSale( 'future', $scheduled, 'laterbroken' );
		$this->assertSame( $time, wp_next_scheduled( 'publish_future_post', array( $scheduled ) ), 'and still goes live when planned' );
	}

	public function test_a_failed_save_forgets_the_coupon_found_for_a_code(): void {
		$id    = $this->make( 'cached', array( 'status' => 'publish' ) )['id'];
		$found = 0;
		add_action(
			'woocommerce_update_coupon',
			static function () use ( &$found ) {
				$found = wc_get_coupon_id_by_code( 'cached' );
			},
			5
		);
		$this->refuse_after_save( 'woocommerce_update_coupon', 'draft' );
		$this->assertWPError( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) ) );
		$this->assertSame( $id, $found, 'WooCommerce cached the code while the coupon was live' );
		$this->assertCouponStatus( 'draft', $id, 'cached' );
	}

	/**
	 * Another plugin publishes the coupon each time WooCommerce saves an edit.
	 */
	private function publish_on_update( string $how ): void {
		add_action(
			'woocommerce_update_coupon',
			static function ( $id ) use ( $how ) {
				global $wpdb;
				if ( 'blocked' === $how ) {
					$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
					clean_post_cache( $id );
				} else {
					wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
				}
				wc_get_coupon_id_by_code( ( new \WC_Coupon( $id ) )->get_code() );
			}
		);
		if ( 'always' === $how ) {
			$this->force_status( 'publish' );
		} elseif ( 'blocked' === $how ) {
			add_filter( 'wp_insert_post_empty_content', '__return_true', PHP_INT_MAX );
		}
	}

	private function stop_publishing(): void {
		remove_all_actions( 'woocommerce_update_coupon' );
		remove_all_filters( 'wp_insert_post_data' );
		remove_all_filters( 'wp_insert_post_empty_content' );
	}

	public function test_a_draft_edit_published_once_by_another_plugin_is_put_right(): void {
		$id = $this->make( 'edit1' )['id'];
		$this->require_approval();
		$this->publish_on_update( 'once' );
		$done = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) ) );
		$this->assertSame( 'draft', $done['status'] );
		$this->assertCouponStatus( 'draft', $id, 'edit1' );
		$this->assertSame( array( 'amount' => '90' ), $this->recorded( $done['change_id'], 'after' ) );
		$this->assertNotContains( 'unapproved_coupon_unpublished', $this->audit_events() );
	}

	/**
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public function data_forced_edits(): array {
		return array(
			'draft, published every time'                => array( 'draft', 'Draft', 'always' ),
			'draft, and WordPress updates are blocked'   => array( 'draft', 'Draft', 'blocked' ),
			'private, published every time'              => array( 'private', 'Private', 'always' ),
			'private, and WordPress updates are blocked' => array( 'private', 'Private', 'blocked' ),
		);
	}

	/**
	 * @dataProvider data_forced_edits
	 */
	public function test_an_edit_another_plugin_publishes_every_time_goes_back_to_its_status( string $status, string $label, string $how ): void {
		$id = $this->make( 'edit2' )['id'];
		wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );
		$this->publish_on_update( $how );

		$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90', 'usage_limit' => 3 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_coupon_status', $result->get_error_code() );
		$this->assertStringContainsString( 'Its status is ' . $label . '.', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertSame( $status, $data['coupon_status'] );
		$this->assertCouponStatus( $status, $id, 'edit2' );
		$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );

		$coupon = new \WC_Coupon( $id );
		$this->assertSame( '90', $coupon->get_amount() );
		$this->assertSame( 3, $coupon->get_usage_limit() );
		$this->assertSame( 'edit2', $coupon->get_code() );
		$this->assertEquals( array( 'amount' => '5', 'usage_limit' => 0 ), $this->recorded( $data['change_id'], 'before' ) );
		$this->assertEquals( array( 'amount' => '90', 'usage_limit' => 3 ), $this->recorded( $data['change_id'], 'after' ) );

		$this->stop_publishing();
		$this->assertTrue( Journal::undo_change( $data['change_id'] ) );
		$this->assertSame( '5', ( new \WC_Coupon( $id ) )->get_amount() );
		$this->assertCouponStatus( $status, $id, 'edit2' );
	}

	private function set_schedule( int $id, int $time ): void {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', $time );
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_date' => get_date_from_gmt( $gmt ), 'post_date_gmt' => $gmt ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
		wp_schedule_single_event( $time, 'publish_future_post', array( $id ) );
	}

	/**
	 * Another plugin schedules the coupon two seconds ahead when WooCommerce saves it.
	 */
	private function schedule_on( string $hook, string $how ): void {
		add_action(
			$hook,
			function ( $id ) use ( $how ) {
				$this->set_schedule( (int) $id, time() + 2 );
				if ( 'blocked' === $how ) {
					add_filter( 'wp_insert_post_empty_content', '__return_true', PHP_INT_MAX );
				}
			}
		);
		if ( 'always' === $how ) {
			$this->force_status( 'future', true );
		}
	}

	private function run_cron_after_the_date( int $id ): void {
		sleep( 3 );
		$ran = 0;
		foreach ( wp_get_ready_cron_jobs() as $time => $hooks ) {
			foreach ( $hooks['publish_future_post'] ?? array() as $event ) {
				wp_unschedule_event( $time, 'publish_future_post', $event['args'] );
				do_action_ref_array( 'publish_future_post', $event['args'] );
				++$ran;
			}
		}
		$this->cron_ran = $ran;
		clean_post_cache( $id );
	}

	public function test_control_cron_publishes_a_scheduled_coupon(): void {
		$id = $this->make( 'control' )['id'];
		$this->set_schedule( $id, time() + 2 );
		$this->run_cron_after_the_date( $id );
		$this->assertSame( 1, $this->cron_ran );
		$this->assertCouponStatus( 'publish', $id, 'control' );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public function data_scheduled(): array {
		return array(
			'draft, once'                              => array( 'draft', 'once' ),
			'draft, every time'                        => array( 'draft', 'always' ),
			'draft, and WordPress updates are blocked' => array( 'draft', 'blocked' ),
			'private, once'                            => array( 'private', 'once' ),
			'private, every time'                      => array( 'private', 'always' ),
			'private, WordPress updates are blocked'   => array( 'private', 'blocked' ),
		);
	}

	/**
	 * @dataProvider data_scheduled
	 */
	public function test_an_edit_another_plugin_schedules_never_goes_live( string $status, string $how ): void {
		$id = $this->make( 'sched' )['id'];
		wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );
		$this->schedule_on( 'woocommerce_update_coupon', $how );

		$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) );
		if ( 'once' === $how ) {
			$this->assertSame( $status, $this->assertOk( $result )['status'] );
		} else {
			$this->assertWPError( $result );
			$this->assertStringContainsString( 'was scheduled to go live', $result->get_error_message() );
			$this->assertStringContainsString( 'Its status is ' . ucfirst( $status ) . '.', $result->get_error_message() );
			$this->assertSame( $status, $result->get_error_data()['coupon_status'] );
			$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );
		}
		$change = 'once' === $how ? $result['change_id'] : $result->get_error_data()['change_id'];
		$this->assertSame( array( 'amount' => '90' ), $this->recorded( $change, 'after' ) );

		$this->assertCouponStatus( $status, $id, 'sched' );
		$this->assertFalse( wp_next_scheduled( 'publish_future_post', array( $id ) ) );
		$this->run_cron_after_the_date( $id );
		$this->assertCouponStatus( $status, $id, 'sched' );
	}

	/**
	 * Undoes an agent's edit of a draft while another plugin schedules the coupon.
	 *
	 * @return array{0:int,1:string} Coupon ID and where the undo sent the browser.
	 */
	private function undo_scheduled_by_a_plugin( string $action ): array {
		$this->grant_network_power();
		Screens::boot();
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'undosched' );
		$coupon->set_amount( '5' );
		$coupon->save();
		$id = $coupon->get_id();
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		$change = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) ) )['change_id'];
		$this->schedule_on( 'woocommerce_update_coupon', 'always' );

		$_POST    = array( 'change_id' => $change, 'session_id' => 'test-session', '_wpnonce' => wp_create_nonce( $action ) );
		$_REQUEST = $_POST;
		$location = '';
		$redirect = static function ( $to ) use ( &$location ) {
			$location = (string) $to;
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_redirect', $redirect );
		$_POST    = array();
		$_REQUEST = array();

		$this->assertNull( Journal::get_change( $change )['undone_at'] );
		$this->assertCouponStatus( 'future', $id, 'undosched' );
		return array( $id, $location );
	}

	public function test_the_undo_notice_says_a_scheduled_coupon_goes_live(): void {
		list( , $location ) = $this->undo_scheduled_by_a_plugin( Actions::UNDO_CHANGE );
		$this->assertStringContainsString( 'site_switchboard_notice=undo_coupon_scheduled', $location );

		$_GET['site_switchboard_notice'] = 'undo_coupon_scheduled';
		ob_start();
		Screens::notice();
		unset( $_GET['site_switchboard_notice'] );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'the coupon is scheduled and goes live on its date', $html );
		$this->assertStringNotContainsString( 'cannot use it', $html );
	}

	public function test_the_activity_reason_says_when_a_scheduled_coupon_goes_live(): void {
		$report = new \ReflectionProperty( ActivityScreen::class, 'report' );
		if ( PHP_VERSION_ID < 80100 ) {
			$report->setAccessible( true );
		}
		$report->setValue( null, null );
		list( $id ) = $this->undo_scheduled_by_a_plugin( Actions::UNDO_SESSION );

		ob_start();
		ActivityScreen::render();
		$html = (string) ob_get_clean();
		$report->setValue( null, null );
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), get_post_timestamp( $id ) );
		$this->assertStringContainsString( 'The coupon is scheduled and goes live on ' . $date . '.', $html );
		$this->assertStringNotContainsString( 'cannot use it', $html );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function data_scheduled_create(): array {
		return array(
			'once'                              => array( 'once' ),
			'every time'                        => array( 'always' ),
			'and WordPress updates are blocked' => array( 'blocked' ),
		);
	}

	/**
	 * @dataProvider data_scheduled_create
	 */
	public function test_a_new_draft_another_plugin_schedules_never_goes_live( string $how ): void {
		$this->schedule_on( 'woocommerce_new_coupon', $how );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'newsched', 'discount_type' => 'percent', 'amount' => '5' ) );
		$status = 'once' === $how ? 'draft' : 'trash';
		if ( 'once' === $how ) {
			$id = $this->assertOk( $result )['id'];
		} else {
			$this->assertWPError( $result );
			$this->assertStringContainsString( 'was scheduled to go live', $result->get_error_message() );
			$this->assertStringContainsString( 'Its status is Trash.', $result->get_error_message() );
			$id = $result->get_error_data()['coupon_id'];
		}
		$this->assertCouponStatus( $status, $id, 'newsched' );
		$this->assertFalse( wp_next_scheduled( 'publish_future_post', array( $id ) ) );
		$this->run_cron_after_the_date( $id );
		$this->assertCouponStatus( $status, $id, 'newsched' );
	}

	public function test_a_scheduled_coupon_whose_time_comes_during_an_edit_stays_published(): void {
		$id = $this->make( 'ontime' )['id'];
		$this->set_schedule( $id, time() + 2 );
		$this->assertSame( 'future', get_post_status( $id ) );
		add_action(
			'woocommerce_update_coupon',
			static function ( $saved ) {
				sleep( 3 );
				check_and_publish_future_post( $saved );
			}
		);
		$done = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) ) );
		$this->assertSame( 'publish', $done['status'] );
		$this->assertCouponStatus( 'publish', $id, 'ontime' );
		$this->assertSame( '90', ( new \WC_Coupon( $id ) )->get_amount() );
		$this->assertSame( 'publish', $this->recorded( $done['change_id'], 'after' )['status'] );
		$this->assertNotContains( 'unapproved_coupon_unpublished', $this->audit_events() );
	}

	/**
	 * Another plugin publishes a scheduled coupon ahead of its date.
	 */
	private function publish_early( string $how, bool $move_date ): void {
		add_action(
			'woocommerce_update_coupon',
			static function ( $id ) use ( $how, $move_date ) {
				global $wpdb;
				$fields = array( 'post_status' => 'publish' );
				if ( $move_date ) {
					$fields += array( 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00' );
				}
				$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $id ) );
				clean_post_cache( $id );
				wp_clear_scheduled_hook( 'publish_future_post', array( (int) $id ) );
				if ( 'blocked' === $how ) {
					add_filter( 'wp_insert_post_empty_content', '__return_true', PHP_INT_MAX );
				}
			}
		);
		if ( 'always' === $how ) {
			$this->force_status( 'publish' );
		}
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	public function data_early(): array {
		return array(
			'once'                                             => array( 'once', false ),
			'once, and its date moved'                         => array( 'once', true ),
			'every time'                                       => array( 'always', false ),
			'every time, and its date moved'                   => array( 'always', true ),
			'WordPress updates are blocked'                    => array( 'blocked', false ),
			'WordPress updates are blocked and its date moved' => array( 'blocked', true ),
		);
	}

	/**
	 * @dataProvider data_early
	 */
	public function test_a_scheduled_coupon_published_early_goes_back_to_its_schedule( string $how, bool $move_date ): void {
		global $wpdb;
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$id   = $this->make( 'early' )['id'];
		$when = time() + HOUR_IN_SECONDS;
		$this->set_schedule( $id, $when );
		$dates = static fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT post_date, post_date_gmt FROM %i WHERE ID = %d', $wpdb->posts, $id ), ARRAY_A );
		$start = $dates();
		$this->assertNotSame( $start['post_date'], $start['post_date_gmt'] );
		$this->publish_early( $how, $move_date );

		$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '90' ) );
		if ( 'once' === $how ) {
			$change = $this->assertOk( $result )['change_id'];
			$this->assertSame( 'future', $result['status'] );
		} else {
			$this->assertWPError( $result );
			$this->assertStringContainsString( 'The coupon was published', $result->get_error_message() );
			$this->assertStringContainsString( 'It was changed back. Its status is Scheduled.', $result->get_error_message() );
			$this->assertSame( 'future', $result->get_error_data()['coupon_status'] );
			$this->assertContains( 'unapproved_coupon_unpublished', $this->audit_events() );
			$change = $result->get_error_data()['change_id'];
		}
		$this->assertSame( array( 'amount' => '90' ), $this->recorded( $change, 'after' ) );
		$this->assertCouponStatus( 'future', $id, 'early' );
		$this->assertSame( $start, $dates() );
		$this->assertSame( $when, wp_next_scheduled( 'publish_future_post', array( $id ) ) );

		$this->stop_publishing();
		do_action( 'publish_future_post', $id );
		$this->assertCouponStatus( 'future', $id, 'early' );
		$this->assertSame( $when, wp_next_scheduled( 'publish_future_post', array( $id ) ) );

		$this->set_schedule( $id, time() - 1 );
		$this->run_cron_after_the_date( $id );
		$this->assertCouponStatus( 'publish', $id, 'early' );
	}

	public function test_an_approved_change_from_scheduled_to_draft_that_is_forced_live_ends_as_a_draft(): void {
		$id = $this->make( 'pulled' )['id'];
		$this->set_schedule( $id, time() + HOUR_IN_SECONDS );
		$this->require_approval();
		$args = array( 'coupon_id' => $id, 'status' => 'draft' );
		$held = $this->run_ability( 'update-woo-coupon', $args );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $held->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->publish_early( 'always', true );

		$result = $this->run_ability( 'update-woo-coupon', $args );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'Its status is Draft.', $result->get_error_message() );
		$this->assertCouponStatus( 'draft', $id, 'pulled' );
		$this->assertFalse( wp_next_scheduled( 'publish_future_post', array( $id ) ) );
		$this->assertSame( array( 'status' => 'draft' ), $this->recorded( $result->get_error_data()['change_id'], 'after' ) );
	}

	public function test_a_due_coupon_that_should_have_become_a_draft_keeps_the_honest_error(): void {
		$id = $this->make( 'toolate' )['id'];
		$this->set_schedule( $id, time() - 1 );
		$this->publish_early( 'always', false );
		$result = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'status' => 'draft' ) );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'its status is Published, not Draft', $result->get_error_message() );
		$this->assertCouponStatus( 'publish', $id, 'toolate' );
		$this->assertNotContains( 'unapproved_coupon_unpublished', $this->audit_events() );
	}

	public function test_the_coupon_tool_does_not_create_private_coupons(): void {
		$args = array( 'code' => 'hidden', 'discount_type' => 'percent', 'amount' => '5', 'status' => 'private' );
		$this->assertWPError( $this->run_ability( 'create-woo-coupon', $args ) );
		$this->assertSame( 'site_switchboard_bad_value', WooCommerceWrites::create_coupon( $args )->get_error_code() );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'numberposts' => -1 ) ) );
	}

	/**
	 * @return array<string,array{0:string,1:string,2:string,3:bool,4?:int|string}> The last one is the date before the save: seconds from now, or as stored.
	 */
	public function data_went_live(): array {
		return array(
			'new, a draft was asked for'       => array( '', 'draft', 'publish', true ),
			'new, private was asked for'       => array( '', 'private', 'publish', true ),
			'new, a schedule was asked for'    => array( '', 'future', 'publish', true ),
			'new draft, scheduled'             => array( '', 'draft', 'future', true ),
			'new, approved'                    => array( '', 'publish', 'publish', false ),
			'new, approved but scheduled'      => array( '', 'publish', 'future', false ),
			'new, stored as private'           => array( '', 'draft', 'private', false ),
			'edit of a draft'                  => array( 'draft', 'draft', 'publish', true ),
			'edit of a private coupon'         => array( 'private', 'private', 'publish', true ),
			'edit of a draft, scheduled'       => array( 'draft', 'draft', 'future', true ),
			'edit of a private one, scheduled' => array( 'private', 'private', 'future', true ),
			'draft with a past date'           => array( 'draft', 'draft', 'publish', true, -HOUR_IN_SECONDS ),
			'scheduled, published early'       => array( 'future', 'future', 'publish', true, HOUR_IN_SECONDS ),
			'scheduled, published 2 min early' => array( 'future', 'future', 'publish', true, 2 * MINUTE_IN_SECONDS ),
			'scheduled, and its time came'     => array( 'future', 'future', 'publish', false, -1 ),
			'scheduled, due within a minute'   => array( 'future', 'future', 'publish', false, 30 ),
			'scheduled with a zero date'       => array( 'future', 'future', 'publish', true, '0000-00-00 00:00:00' ),
			'scheduled with a broken date'     => array( 'future', 'future', 'publish', true, 'soon' ),
			'scheduled, draft asked, early'    => array( 'future', 'draft', 'publish', true, HOUR_IN_SECONDS ),
			'scheduled, draft asked, due'      => array( 'future', 'draft', 'publish', false, -1 ),
			'scheduled, publishing approved'   => array( 'future', 'publish', 'publish', false, HOUR_IN_SECONDS ),
			'scheduled and left scheduled'     => array( 'future', 'future', 'future', false, HOUR_IN_SECONDS ),
			'live already, now scheduled'      => array( 'publish', 'draft', 'future', false ),
			'draft, publishing was approved'   => array( 'draft', 'publish', 'publish', false ),
			'live already, a draft asked for'  => array( 'publish', 'draft', 'publish', false ),
		);
	}

	/**
	 * @dataProvider data_went_live
	 * @param int|string $date
	 */
	public function test_what_counts_as_going_live_without_approval( string $before, string $wanted, string $now, bool $expected, $date = 0 ): void {
		$gmt  = is_int( $date ) ? gmdate( 'Y-m-d H:i:s', time() + $date ) : $date;
		$due  = $this->private_method( 'was_due', array( 'post_status' => $before, 'post_date' => $gmt, 'post_date_gmt' => $gmt ) );
		$this->assertSame( $expected, $this->private_method( 'went_live_unapproved', $before, $wanted, $now, $due ) );
	}

	private function private_method( string $name, ...$args ) {
		$method = new \ReflectionMethod( WooCommerceWrites::class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, ...$args );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function data_hidden(): array {
		return array(
			'draft'   => array( 'draft' ),
			'private' => array( 'private' ),
		);
	}

	/**
	 * @dataProvider data_hidden
	 */
	public function test_products_and_variations_get_the_hidden_status_they_were_given( string $status ): void {
		$stored = function ( int $id ): string {
			global $wpdb;
			return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
		};
		$made   = $this->assertOk( $this->run_ability( 'create-woo-product', array( 'name' => 'Hidden mug', 'status' => $status ) ) );
		$id     = (int) ( $made['id'] ?? $made['product_id'] );
		$this->assertSame( $status, $stored( $id ) );

		$live = new \WC_Product_Simple();
		$live->set_name( 'Mug' );
		$live->set_status( 'publish' );
		$live->save();
		$this->assertSame( 'publish', $stored( $live->get_id() ) );
		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $live->get_id(), 'status' => $status ) ) );
		$this->assertSame( $status, $stored( $live->get_id() ) );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '12' );
		$variation->set_status( $status );
		$variation->save();
		$this->assertSame( $status, $stored( $variation->get_id() ) );
		$variation->set_status( 'publish' );
		$variation->save();
		$this->assertSame( 'publish', $stored( $variation->get_id() ) );
		$variation->set_status( $status );
		$variation->save();
		$this->assertSame( $status, $stored( $variation->get_id() ) );
	}

	public function test_a_variation_turned_off_is_stored_as_private(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '12' );
		$variation->save();
		$this->assertSame( 'publish', get_post_status( $variation->get_id() ) );
		$done = $this->assertOk( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation->get_id(), 'status' => 'private' ) ) );
		clean_post_cache( $variation->get_id() );
		$this->assertSame( 'private', get_post_status( $variation->get_id() ) );
		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( 'publish', get_post_status( $variation->get_id() ) );
	}
}
