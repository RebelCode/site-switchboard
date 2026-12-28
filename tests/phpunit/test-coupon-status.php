<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

class Test_Coupon_Status extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		update_option( 'woocommerce_enable_coupons', 'yes' );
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
		$this->assertContains( 'unapproved_coupon_removed', $this->audit_events() );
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
