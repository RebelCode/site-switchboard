<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

class Test_Packs_WooCommerce_Writes extends AbilitiesTestCase {

	/** @var array<int,string> */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		$this->mails = array();
		update_option( 'woocommerce_enable_coupons', 'yes' );
		if ( ! post_type_exists( 'shop_coupon' ) ) {
			register_post_type( 'shop_coupon', array( 'capability_type' => 'shop_coupon', 'map_meta_cap' => true, 'public' => false ) );
		}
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

	public function test_a_product_from_the_trash_does_not_go_on_sale_unasked(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_status( 'publish' );
		$variation->save();
		$this->require_approval();
		foreach ( array( $this->product( array( 'status' => 'publish' ) )->get_id(), $parent->get_id() ) as $id ) {
			wp_trash_post( $id );
			$this->assertOk( $this->run_ability( 'restore-post', array( 'post_id' => $id ) ) );
			$this->assertSame( 'draft', get_post_status( $id ) );
			$held = $this->run_ability( 'update-post', array( 'post_id' => $id, 'status' => 'publish' ) );
			$this->assertWPError( $held );
			$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		}
		$this->assertSame( 'publish', get_post_status( $variation->get_id() ), 'a variation keeps the status it had' );
	}

	private function product( array $args = array() ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( $args['name'] ?? 'Mug' );
		$product->set_regular_price( $args['price'] ?? '20.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $args['stock'] ?? 10 );
		$product->set_status( $args['status'] ?? 'draft' );
		$product->save();
		return $product;
	}

	private function stored( int $id ): \WC_Product {
		return wc_get_product( $id );
	}

	private function version( int $id ): string {
		return $this->assertOk( $this->run_ability( 'get-woo-product', array( 'product_id' => $id ) ) )['version'];
	}

	private function term( string $name, string $taxonomy = 'product_cat' ): int {
		return (int) self::factory()->term->create( array( 'name' => $name, 'taxonomy' => $taxonomy ) );
	}

	private function attachment(): int {
		return (int) self::factory()->attachment->create_object( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'pic' ) );
	}

	private function order( string $status = 'processing', string $total_item = '50' ): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$item = new \WC_Order_Item_Fee();
		$item->set_name( 'Service' );
		$item->set_total( $total_item );
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->set_status( $status );
		$order->save();
		$this->mails = array();
		return wc_get_order( $order->get_id() );
	}

	private function approved( string $name, array $input ) {
		$first = $this->run_ability( $name, $input );
		if ( is_wp_error( $first ) && 'site_switchboard_approval_required' === $first->get_error_code() ) {
			$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
			return $this->run_ability( $name, $input );
		}
		return $first;
	}

	private function variation(): array {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Shirt' );
		$variable->set_status( 'draft' );
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'L' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$variable->set_attributes( array( $attribute ) );
		$variable->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_attributes( array( 'size' => 'S' ) );
		$variation->set_regular_price( '12.00' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 4 );
		$variation->set_status( 'publish' );
		$variation->save();
		return array( $variable->get_id(), $variation->get_id() );
	}

	public function test_update_product_changes_only_what_is_passed_and_is_journaled(): void {
		$id      = $this->product()->get_id();
		$version = $this->version( $id );

		$result = $this->assertOk(
			$this->run_ability(
				'update-woo-product',
				array(
					'product_id'        => $id,
					'name'              => 'Blue mug',
					'description'       => '<p>Holds 300 ml, C:\\path stays</p><script>x()</script>',
					'short_description' => 'Short',
					'sku'               => 'MUG-1',
					'regular_price'     => '24.50',
					'sale_price'        => '19.99',
					'expected'          => $version,
				)
			)
		);
		$product = $this->stored( $id );
		$this->assertSame( 'Blue mug', $product->get_name() );
		// WordPress 7.2 drops what was inside the script tag as well.
		$this->assertContains( $product->get_description(), array( '<p>Holds 300 ml, C:\\path stays</p>x()', '<p>Holds 300 ml, C:\\path stays</p>' ), 'markup is cleaned and backslashes survive' );
		$this->assertSame( 'Short', $product->get_short_description() );
		$this->assertSame( 'MUG-1', $product->get_sku() );
		$this->assertSame( '19.99', $product->get_price() );
		$this->assertSame( 10, $product->get_stock_quantity(), 'stock is not touched' );
		$this->assertSame( 'draft', $product->get_status() );
		$this->assertEqualsCanonicalizing( array( 'name', 'description', 'short_description', 'sku', 'regular_price', 'sale_price' ), $result['changed_fields'] );
		$this->assertJournaled( $result, 'woo_product', 'update-woo-product' );
		$this->assertNotSame( $version, $result['version'] );
	}

	public function test_the_journal_keeps_only_the_fields_that_changed(): void {
		$id     = $this->product()->get_id();
		$result = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Renamed' ) ) );
		$row    = Journal::get_change( $result['change_id'] );
		$this->assertSame( array( 'name' => 'Mug' ), json_decode( $row['before'], true ) );
		$this->assertSame( array( 'name' => 'Renamed' ), json_decode( $row['after'], true ) );
	}

	public function test_undo_puts_back_only_the_changed_fields_and_keeps_later_unrelated_edits(): void {
		$id     = $this->product()->get_id();
		$rename = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Renamed', 'sku' => 'A-1' ) ) );

		$person = $this->stored( $id );
		$person->set_stock_quantity( 3 );
		$person->set_short_description( 'Written by a person' );
		$person->save();

		$this->assertTrue( Journal::undo_change( $rename['change_id'] ), 'unrelated later edits do not block the undo' );
		$product = $this->stored( $id );
		$this->assertSame( 'Mug', $product->get_name() );
		$this->assertSame( '', $product->get_sku() );
		$this->assertSame( 3, $product->get_stock_quantity() );
		$this->assertSame( 'Written by a person', $product->get_short_description() );
	}

	public function test_undo_is_refused_when_a_person_changed_one_of_the_same_fields(): void {
		$id     = $this->product()->get_id();
		$result = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Renamed' ) ) );

		$person = $this->stored( $id );
		$person->set_name( 'Person name' );
		$person->save();

		$this->assertFalse( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Person name', $this->stored( $id )->get_name() );
		$this->assertTrue( Journal::undo_change( $result['change_id'], true ) );
		$this->assertSame( 'Mug', $this->stored( $id )->get_name() );
	}

	public function test_sale_dates_are_set_cleared_and_undone(): void {
		$id = $this->product()->get_id();
		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sale_price' => '15' ) ) );

		$set = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sale_from' => '2030-01-10', 'sale_to' => '2030-01-20' ) ) );
		$p   = $this->stored( $id );
		$this->assertSame( '2030-01-10 00:00:00', $p->get_date_on_sale_from()->date( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2030-01-20 23:59:59', $p->get_date_on_sale_to()->date( 'Y-m-d H:i:s' ) );
		$this->assertSame( '20.00', $p->get_price(), 'a sale that has not started does not apply' );

		$clear = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sale_from' => '', 'sale_to' => '' ) ) );
		$this->assertNull( $this->stored( $id )->get_date_on_sale_from() );
		$this->assertSame( '15', $this->stored( $id )->get_price() );

		$this->assertTrue( Journal::undo_change( $clear['change_id'] ) );
		$this->assertSame( '2030-01-20 23:59:59', $this->stored( $id )->get_date_on_sale_to()->date( 'Y-m-d H:i:s' ) );
		$this->assertTrue( Journal::undo_change( $set['change_id'] ) );
		$this->assertNull( $this->stored( $id )->get_date_on_sale_from() );

		$bad = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sale_from' => '2030-02-01', 'sale_to' => '2030-01-01' ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'site_switchboard_bad_date', $bad->get_error_code() );
		$this->assertWPError( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sale_from' => 'soonish' ) ) );
	}

	public function test_categories_tags_and_images_add_remove_set_and_undo(): void {
		$product = $this->product();
		$id      = $product->get_id();
		$shirts  = $this->term( 'Shirts' );
		$mugs    = $this->term( 'Mugs' );
		$sale    = $this->term( 'On sale' );
		$tag_a   = $this->term( 'gift', 'product_tag' );
		$tag_b   = $this->term( 'new', 'product_tag' );
		$img     = $this->attachment();
		$img2    = $this->attachment();
		$before  = $this->stored( $id )->get_category_ids();

		$added = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'categories' => array( 'add' => array( $shirts, $mugs ) ), 'tags' => array( 'set' => array( $tag_a ) ), 'image_id' => $img, 'gallery' => array( 'add' => array( $img2 ) ) ) ) );
		$p     = $this->stored( $id );
		$this->assertEqualsCanonicalizing( array_merge( $before, array( $shirts, $mugs ) ), $p->get_category_ids() );
		$this->assertSame( array( $tag_a ), $p->get_tag_ids() );
		$this->assertSame( $img, (int) $p->get_image_id() );
		$this->assertSame( array( $img2 ), $p->get_gallery_image_ids() );

		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'categories' => array( 'remove' => array( $shirts ), 'add' => array( $sale ) ) ) ) );
		$this->assertEqualsCanonicalizing( array_merge( $before, array( $mugs, $sale ) ), $this->stored( $id )->get_category_ids() );

		$dropping = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'tags' => array( 'set' => array( $tag_b ) ) ) );
		$this->assertWPError( $dropping );
		$this->assertSame( 'site_switchboard_confirm_replace', $dropping->get_error_code() );
		$this->assertSame( array( $tag_a ), $this->stored( $id )->get_tag_ids() );
		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'tags' => array( 'set' => array( $tag_b ) ), 'confirm_replace' => true ) ) );
		$this->assertSame( array( $tag_b ), $this->stored( $id )->get_tag_ids() );

		$no_image = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'image_id' => 0 ) ) );
		$this->assertSame( 0, (int) $this->stored( $id )->get_image_id() );
		$this->assertTrue( Journal::undo_change( $no_image['change_id'] ) );
		$this->assertSame( $img, (int) $this->stored( $id )->get_image_id() );

		$this->assertTrue( Journal::undo_change( $added['change_id'], true ) );
		$p = $this->stored( $id );
		$this->assertSame( 0, (int) $p->get_image_id() );
		$this->assertSame( array(), $p->get_gallery_image_ids() );
		$this->assertSame( array(), $p->get_tag_ids() );
	}

	public function test_bad_references_and_duplicate_skus_are_refused_before_anything_changes(): void {
		$id    = $this->product()->get_id();
		$other = $this->product( array( 'name' => 'Plate' ) );
		$other->set_sku( 'TAKEN' );
		$other->save();
		$changes = $this->count_rows( 'changes' );

		$cases = array(
			'site_switchboard_duplicate_sku'  => array( 'sku' => 'TAKEN' ),
			'site_switchboard_bad_term'       => array( 'categories' => array( 'add' => array( 987654 ) ) ),
			'site_switchboard_bad_attachment' => array( 'image_id' => 987654 ),
			'site_switchboard_bad_value'      => array( 'name' => '  ' ),
			'site_switchboard_bad_price'      => array( 'regular_price' => 'free' ),
		);
		foreach ( $cases as $code => $args ) {
			$result = $this->run_ability( 'update-woo-product', array_merge( array( 'product_id' => $id, 'name' => 'Should not stick' ), $args ) );
			$this->assertWPError( $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}
		$this->assertSame( 'Mug', $this->stored( $id )->get_name() );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );

		$this->assertWPError( $this->run_ability( 'update-woo-product', array( 'product_id' => $id ) ), 'nothing to change' );
		$unknown = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'price' => '5' ) );
		$this->assertSame( 'site_switchboard_unknown_argument', $unknown->get_error_code() );
	}

	public function test_a_stale_version_is_refused(): void {
		$id    = $this->product()->get_id();
		$stale = $this->version( $id );
		$other = $this->stored( $id );
		$other->set_name( 'Person' );
		$other->save();

		$result = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Agent', 'expected' => $stale ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
		$this->assertSame( 'Person', $this->stored( $id )->get_name() );
	}

	public function test_variable_products_refuse_prices_and_variations_have_their_own_tool(): void {
		list( $parent, $variation ) = $this->variation();

		$price = $this->run_ability( 'update-woo-product', array( 'product_id' => $parent, 'regular_price' => '9' ) );
		$this->assertSame( 'site_switchboard_price_on_variations', $price->get_error_code() );
		$rename = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $parent, 'name' => 'T-shirt' ) ) );
		$this->assertSame( 'T-shirt', $this->stored( $parent )->get_name() );
		$this->assertArrayHasKey( 'change_id', $rename );

		$wrong = $this->run_ability( 'update-woo-product', array( 'product_id' => $variation, 'name' => 'x' ) );
		$this->assertSame( 'site_switchboard_is_variation', $wrong->get_error_code() );
	}

	public function test_publishing_and_editing_a_live_product_wait_for_approval_but_a_draft_does_not(): void {
		$draft = $this->product()->get_id();
		$live  = $this->product( array( 'name' => 'Live', 'status' => 'publish' ) )->get_id();
		$this->require_approval();

		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $draft, 'name' => 'Draft edit' ) ) );

		$publish = $this->run_ability( 'update-woo-product', array( 'product_id' => $draft, 'status' => 'publish' ) );
		$this->assertSame( 'site_switchboard_approval_required', $publish->get_error_code() );
		$this->assertSame( 'draft', $this->stored( $draft )->get_status() );

		$edit = $this->run_ability( 'update-woo-product', array( 'product_id' => $live, 'name' => 'Live edit' ) );
		$this->assertSame( 'site_switchboard_approval_required', $edit->get_error_code() );
		$this->assertSame( 'Live', $this->stored( $live )->get_name() );

		$this->assertTrue( Guard::decide( (int) $edit->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $live, 'name' => 'Live edit' ) ) );
		$this->assertSame( 'Live edit', $this->stored( $live )->get_name() );
	}

	public function test_dropping_items_waits_for_approval_even_on_a_draft(): void {
		$id  = $this->product()->get_id();
		$tag = $this->term( 'gift', 'product_tag' );
		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'tags' => array( 'add' => array( $tag ) ) ) ) );
		$this->require_approval();

		$result = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'tags' => array( 'remove' => array( $tag ) ) ) );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( array( $tag ), $this->stored( $id )->get_tag_ids() );
	}

	public function test_create_product_starts_as_a_draft_and_undo_moves_it_to_the_trash(): void {
		$cat    = $this->term( 'Mugs' );
		$result = $this->assertOk( $this->run_ability( 'create-woo-product', array( 'name' => 'New mug', 'description' => 'Fine\\ware', 'regular_price' => '12', 'sku' => 'NEW-1', 'category_ids' => array( $cat ) ) ) );
		$id     = $result['id'];
		$p      = $this->stored( $id );
		$this->assertSame( 'draft', $p->get_status() );
		$this->assertSame( 'simple', $p->get_type() );
		$this->assertSame( 'Fine\\ware', $p->get_description() );
		$this->assertSame( '12', $p->get_regular_price() );
		$this->assertSame( array( $cat ), $p->get_category_ids() );
		$row = $this->assertJournaled( $result, 'woo_product', 'create-woo-product' );
		$this->assertNull( json_decode( $row['before'], true ) );

		$dup = $this->run_ability( 'create-woo-product', array( 'name' => 'Other', 'sku' => 'NEW-1' ) );
		$this->assertSame( 'site_switchboard_duplicate_sku', $dup->get_error_code() );
		$this->assertWPError( $this->run_ability( 'create-woo-product', array( 'name' => 'Other', 'regular_price' => '5', 'sale_price' => '9' ) ) );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'trash', $this->stored( $id )->get_status() );
	}

	public function test_publishing_a_new_product_waits_for_approval(): void {
		$this->require_approval();
		$before = (int) wp_count_posts( 'product' )->draft + (int) wp_count_posts( 'product' )->publish;

		$this->assertOk( $this->run_ability( 'create-woo-product', array( 'name' => 'Draft one' ) ) );
		$live = $this->run_ability( 'create-woo-product', array( 'name' => 'Live one', 'status' => 'publish' ) );
		$this->assertSame( 'site_switchboard_approval_required', $live->get_error_code() );
		$this->assertSame( $before + 1, (int) wp_count_posts( 'product' )->draft + (int) wp_count_posts( 'product' )->publish, 'only the draft was created' );

		$this->assertTrue( Guard::decide( (int) $live->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$done = $this->assertOk( $this->run_ability( 'create-woo-product', array( 'name' => 'Live one', 'status' => 'publish' ) ) );
		$this->assertSame( 'publish', $this->stored( $done['id'] )->get_status() );
	}

	public function test_a_variation_is_updated_with_its_own_tool_and_undone(): void {
		list( $parent, $variation ) = $this->variation();
		$detail = $this->assertOk( $this->run_ability( 'get-woo-product', array( 'product_id' => $variation ) ) );

		$result = $this->assertOk( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '14.00', 'sale_price' => '11', 'stock_quantity' => 9, 'sku' => 'SH-S', 'status' => 'private', 'expected' => $detail['version'] ) ) );
		$v      = $this->stored( $variation );
		$this->assertSame( '14.00', $v->get_regular_price() );
		$this->assertSame( '11', $v->get_sale_price() );
		$this->assertSame( 9, $v->get_stock_quantity() );
		$this->assertSame( 'SH-S', $v->get_sku() );
		$this->assertSame( 'private', $v->get_status() );
		$this->assertJournaled( $result, 'woo_product', 'update-woo-product-variation' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$v = $this->stored( $variation );
		$this->assertSame( '12.00', $v->get_regular_price() );
		$this->assertSame( '', $v->get_sale_price() );
		$this->assertSame( 4, $v->get_stock_quantity() );
		$this->assertSame( 'publish', $v->get_status() );

		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $parent, 'regular_price' => '1' ) )->get_error_code(), 'a parent is not a variation' );
		$this->assertSame( 'site_switchboard_bad_price', $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'sale_price' => '99' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_nothing_to_change', $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation ) )->get_error_code() );
	}

	public function test_a_variation_of_a_live_product_waits_for_approval(): void {
		list( $parent, $variation ) = $this->variation();
		$this->require_approval();
		$this->assertOk( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '13' ) ) );

		$parent_product = $this->stored( $parent );
		$parent_product->set_status( 'publish' );
		$parent_product->save();
		$result = $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '15' ) );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( '13', $this->stored( $variation )->get_regular_price() );
	}

	public function test_order_status_always_asks_even_in_a_trusted_run_and_refuses_session_grants(): void {
		$order = $this->order();
		$id    = $order->get_id();
		$this->require_approval();
		$this->trust_all();
		Context::set( new Context( 'woo-status', 'app-password', $this->admin_id, 'cred' ) );
		$this->assertSame( 1, count( Grants::active_runs() ) );

		$input  = array( 'order_id' => $id, 'status' => 'completed' );
		$result = $this->run_ability( 'update-woo-order-status', $input );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
		$this->assertSame( array(), $this->mails, 'nothing was sent while waiting' );

		$approval = (int) $result->get_error_data()['approval_id'];
		$this->assertSame( 1, (int) Guard::get_approval( $approval )['forced'] );
		$this->assertFalse( Guard::decide( $approval, 'approved', $this->admin_id, Guard::SCOPE_SESSION ) );
		$this->assertTrue( Guard::decide( $approval, 'approved', $this->admin_id ) );

		$done = $this->assertOk( $this->run_ability( 'update-woo-order-status', $input ) );
		$this->assertSame( 'completed', wc_get_order( $id )->get_status() );
		$this->assertSame( 'completed', $done['status'] );
		$this->assertJournaled( $done, 'woo_order', 'update-woo-order-status' );
		$this->assertWPError( $this->run_ability( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'on-hold' ) ), 'the approval was single use' );
	}

	public function test_undoing_an_order_status_restores_it_without_sending_emails(): void {
		$order = $this->order();
		$id    = $order->get_id();
		$notes = count( wc_get_order_notes( array( 'order_id' => $id ) ) );

		$done = $this->assertOk( $this->approved( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'completed' ) ) );
		$this->assertNotEmpty( $this->mails, 'WooCommerce emails the customer when the order completes' );
		$sent = count( $this->mails );

		$row = Journal::get_change( $done['change_id'] );
		$this->assertSame( array( 'status' => 'processing' ), json_decode( $row['before'], true ) );

		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
		$this->assertCount( $sent, $this->mails, 'the undo sent no email' );
		$this->assertGreaterThan( $notes, count( wc_get_order_notes( array( 'order_id' => $id ) ) ), 'the transition notes stay in the order history' );
		$this->assertCount( 0, array_filter( array_keys( $GLOBALS['wp_filter']['woocommerce_mail_callback']->callbacks ?? array() ), static function ( $p ) {
			return PHP_INT_MAX === $p;
		} ), 'the silencing filter is removed again' );
	}

	public function test_order_status_undo_is_refused_when_the_status_moved_on(): void {
		$id   = $this->order()->get_id();
		$done = $this->assertOk( $this->approved( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'completed' ) ) );
		wc_get_order( $id )->update_status( 'on-hold' );

		$this->assertFalse( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'on-hold', wc_get_order( $id )->get_status() );
	}

	public function test_order_status_rules(): void {
		$id = $this->order()->get_id();

		$same = $this->run_ability( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'wc-processing' ) );
		$this->assertSame( 'site_switchboard_nothing_to_change', $same->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_status', $this->run_ability( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'shipped-ish' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_use_refund', $this->run_ability( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'refunded' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'update-woo-order-status', array( 'order_id' => 999999, 'status' => 'completed' ) )->get_error_code() );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
	}

	public function test_a_refund_is_bounded_asks_always_and_cannot_be_undone(): void {
		$order = $this->order( 'processing', '50' );
		$id    = $order->get_id();
		$this->require_approval();
		$this->trust_all();
		Context::set( new Context( 'woo-refund', 'app-password', $this->admin_id, 'cred' ) );

		$too_much = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '60' ) );
		$this->assertSame( 'site_switchboard_refund_too_large', $too_much->get_error_code(), 'the bound is checked before the approval' );
		$this->assertSame( 'site_switchboard_bad_amount', $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '0' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_amount', $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => 'lots' ) )->get_error_code() );

		$input  = array( 'order_id' => $id, 'amount' => '20.00', 'reason' => 'Damaged in transit' );
		$result = $this->run_ability( 'create-woo-refund', $input );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code(), 'a trusted run does not cover refunds' );
		$this->assertCount( 0, wc_get_order( $id )->get_refunds() );
		$approval = (int) $result->get_error_data()['approval_id'];
		$this->assertFalse( Guard::decide( $approval, 'approved', $this->admin_id, Guard::SCOPE_SESSION ) );
		$this->assertTrue( Guard::decide( $approval, 'approved', $this->admin_id ) );

		$done = $this->assertOk( $this->run_ability( 'create-woo-refund', $input ) );
		$this->assertFalse( $done['api_refund'] );
		$refunds = wc_get_order( $id )->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( '20.00', (string) wc_format_decimal( $refunds[0]->get_amount(), 2 ) );
		$this->assertSame( 'Damaged in transit', $refunds[0]->get_reason() );
		$this->assertFalse( (bool) $refunds[0]->get_refunded_payment(), 'no money went back through the gateway' );
		$this->assertSame( 'processing', $done['status'], 'a partial refund leaves the status alone' );

		$row = $this->assertJournaled( $done, 'woo_refund', 'create-woo-refund' );
		$this->assertSame( (string) $id, $row['object_id'] );
		$this->assertFalse( Packs::can_undo( 'woo_refund' ) );
		$this->assertFalse( Journal::undo_change( $done['change_id'], true ), 'there is no undo for a refund' );
		$this->assertCount( 1, wc_get_order( $id )->get_refunds() );

		$over = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '31' ) );
		$this->assertSame( 'site_switchboard_refund_too_large', $over->get_error_code(), 'only 30 is left to refund' );
	}

	public function test_refunding_the_rest_sets_the_order_to_refunded(): void {
		$id = $this->order( 'processing', '40' )->get_id();
		$this->require_approval();
		$input = array( 'order_id' => $id, 'amount' => '40' );
		$ask   = $this->run_ability( 'create-woo-refund', $input );
		$this->assertTrue( Guard::decide( (int) $ask->get_error_data()['approval_id'], 'approved', $this->admin_id ) );

		$done = $this->assertOk( $this->run_ability( 'create-woo-refund', $input ) );
		$this->assertSame( 'refunded', $done['status'] );
		$this->assertSame( 'refunded', wc_get_order( $id )->get_status() );
	}

	public function test_sending_money_back_through_the_gateway_needs_its_own_confirmation(): void {
		$id    = $this->order()->get_id();
		$input = array( 'order_id' => $id, 'amount' => '10', 'api_refund' => true );

		$result = $this->run_ability( 'create-woo-refund', $input );
		$this->assertSame( 'site_switchboard_confirm_api_refund', $result->get_error_code() );
		$this->assertCount( 0, wc_get_order( $id )->get_refunds() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ), 'no approval is requested for a call that cannot run' );

		$no_gateway = $this->run_ability( 'create-woo-refund', array_merge( $input, array( 'confirm_api_refund' => true ) ) );
		$this->assertSame( 'site_switchboard_gateway_cannot_refund', $no_gateway->get_error_code(), 'an order without a refund-capable gateway is refused' );
		$this->assertCount( 0, wc_get_order( $id )->get_refunds() );

		$this->require_approval();
		$ask = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '10' ) );
		$this->assertTrue( Guard::decide( (int) $ask->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '10' ) ) );
		$replay = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '10', 'api_refund' => true, 'confirm_api_refund' => true ) );
		$this->assertWPError( $replay, 'an approval for a records-only refund does not cover a gateway refund' );
	}

	public function test_a_stale_order_version_refuses_a_refund(): void {
		$id      = $this->order()->get_id();
		$version = $this->assertOk( $this->run_ability( 'get-woo-order', array( 'order_id' => $id ) ) )['version'];
		wc_get_order( $id )->add_order_note( 'A person added a note.' );

		$result = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '5', 'expected' => $version ) );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
	}

	public function test_create_coupon_starts_as_a_draft_and_keeps_emails_out_of_the_audit_log(): void {
		$product = $this->product()->get_id();
		$cat     = $this->term( 'Mugs' );
		$result  = $this->assertOk(
			$this->run_ability(
				'create-woo-coupon',
				array(
					'code'                 => 'Spring-10',
					'discount_type'        => 'percent',
					'amount'               => '10',
					'expires'              => '2030-06-30',
					'usage_limit'          => 50,
					'usage_limit_per_user' => 1,
					'product_ids'          => array( $product ),
					'product_categories'   => array( $cat ),
					'email_restrictions'   => array( 'Pat@Example.com' ),
				)
			)
		);
		$coupon = new \WC_Coupon( $result['id'] );
		$this->assertSame( 'draft', $coupon->get_status() );
		$this->assertSame( 'spring-10', $coupon->get_code() );
		$this->assertSame( 'percent', $coupon->get_discount_type() );
		$this->assertSame( '10', $coupon->get_amount() );
		$this->assertSame( '2030-06-30 00:00:00', $coupon->get_date_expires()->date( 'Y-m-d H:i:s' ) );
		$this->assertSame( 50, $coupon->get_usage_limit() );
		$this->assertSame( array( $product ), $coupon->get_product_ids() );
		$this->assertSame( array( $cat ), $coupon->get_product_categories() );
		$this->assertSame( array( 'pat@example.com' ), $coupon->get_email_restrictions() );
		$this->assertJournaled( $result, 'woo_coupon', 'create-woo-coupon' );

		global $wpdb;
		$audit = implode( ' ', (array) $wpdb->get_col( 'SELECT data FROM `' . Schema::table( 'audit' ) . '`' ) );
		$this->assertStringNotContainsString( 'pat@example.com', strtolower( $audit ) );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'trash', get_post_status( $result['id'] ) );
	}

	public function test_coupons_are_refused_while_the_store_has_them_turned_off(): void {
		update_option( 'woocommerce_enable_coupons', 'no' );
		$result = $this->run_ability( 'create-woo-coupon', array( 'code' => 'off1', 'discount_type' => 'percent', 'amount' => '5' ) );
		$this->assertSame( 'site_switchboard_coupons_disabled', $result->get_error_code() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_coupon_rules(): void {
		$this->assertSame( 'site_switchboard_bad_amount', $this->run_ability( 'create-woo-coupon', array( 'code' => 'x1', 'discount_type' => 'percent', 'amount' => '150' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_amount', $this->run_ability( 'create-woo-coupon', array( 'code' => 'x1', 'discount_type' => 'fixed_cart', 'amount' => '-5' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_email', $this->run_ability( 'create-woo-coupon', array( 'code' => 'x1', 'discount_type' => 'fixed_cart', 'amount' => '5', 'email_restrictions' => array( 'not-an-email' ) ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_id', $this->run_ability( 'create-woo-coupon', array( 'code' => 'x1', 'discount_type' => 'fixed_cart', 'amount' => '5', 'product_ids' => array( 987654 ) ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_date', $this->run_ability( 'create-woo-coupon', array( 'code' => 'x1', 'discount_type' => 'fixed_cart', 'amount' => '5', 'expires' => 'someday' ) )->get_error_code() );

		$first = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'SAVE5', 'discount_type' => 'fixed_cart', 'amount' => '5', 'status' => 'publish' ) ) );
		$dup   = $this->run_ability( 'create-woo-coupon', array( 'code' => 'save5', 'discount_type' => 'fixed_cart', 'amount' => '5' ) );
		$this->assertSame( 'site_switchboard_duplicate_code', $dup->get_error_code() );
		$this->assertSame( 1, count( get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'numberposts' => -1 ) ) ) );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $this->product()->get_id(), 'amount' => '3' ) )->get_error_code(), 'a product is not a coupon' );
		$this->assertNotEmpty( $first['id'] );
	}

	public function test_publishing_a_coupon_and_editing_a_live_one_wait_for_approval(): void {
		$this->require_approval();
		$draft = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'draft1', 'discount_type' => 'percent', 'amount' => '5' ) ) )['id'];
		$this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'amount' => '6' ) ) );

		$live = $this->run_ability( 'create-woo-coupon', array( 'code' => 'live1', 'discount_type' => 'percent', 'amount' => '5', 'status' => 'publish' ) );
		$this->assertSame( 'site_switchboard_approval_required', $live->get_error_code() );
		$this->assertSame( 0, count( get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'publish', 'numberposts' => -1 ) ) ) );

		$publish = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'status' => 'publish' ) );
		$this->assertSame( 'site_switchboard_approval_required', $publish->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $publish->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'status' => 'publish' ) ) );

		$edit = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'amount' => '50' ) );
		$this->assertSame( 'site_switchboard_approval_required', $edit->get_error_code(), 'a published coupon is live to shoppers' );
		$this->assertSame( '6', ( new \WC_Coupon( $draft ) )->get_amount() );
	}

	public function test_update_coupon_is_field_precise_and_undoable(): void {
		$a    = $this->product( array( 'name' => 'A' ) )->get_id();
		$b    = $this->product( array( 'name' => 'B' ) )->get_id();
		$made = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'mix', 'discount_type' => 'fixed_cart', 'amount' => '5', 'product_ids' => array( $a ), 'email_restrictions' => array( 'a@example.com' ) ) ) );
		$id   = $made['id'];

		$result = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '7.50', 'product_ids' => array( 'add' => array( $b ) ), 'email_restrictions' => array( 'add' => array( 'B@example.com' ) ), 'expected' => $made['version'] ) ) );
		$coupon = new \WC_Coupon( $id );
		$this->assertSame( '7.50', $coupon->get_amount() );
		$this->assertEqualsCanonicalizing( array( $a, $b ), $coupon->get_product_ids() );
		$this->assertEqualsCanonicalizing( array( 'a@example.com', 'b@example.com' ), $coupon->get_email_restrictions() );
		$this->assertEqualsCanonicalizing( array( 'amount', 'product_ids', 'email_restrictions' ), $result['changed_fields'] );

		$row = Journal::get_change( $result['change_id'] );
		$touched = array_keys( json_decode( $row['before'], true ) );
		sort( $touched );
		$this->assertSame( array( 'amount', 'email_restrictions', 'product_ids' ), $touched );

		$person = new \WC_Coupon( $id );
		$person->set_usage_limit( 9 );
		$person->save();
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$coupon = new \WC_Coupon( $id );
		$this->assertSame( '5', $coupon->get_amount() );
		$this->assertSame( array( $a ), $coupon->get_product_ids() );
		$this->assertSame( array( 'a@example.com' ), $coupon->get_email_restrictions() );
		$this->assertSame( 9, $coupon->get_usage_limit(), 'a later unrelated edit stays' );

		$drop = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'product_ids' => array( 'set' => array( $b ) ) ) );
		$this->assertSame( 'site_switchboard_confirm_replace', $drop->get_error_code() );
		$stale = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '9', 'expected' => $made['version'] ) );
		$this->assertSame( 'site_switchboard_conflict', $stale->get_error_code() );
	}

	public function test_a_shop_manager_can_use_the_writes_and_other_roles_cannot(): void {
		$id    = $this->product()->get_id();
		$order = $this->order()->get_id();
		$names = array(
			'update-woo-product'           => array( 'product_id' => $id, 'name' => 'x' ),
			'create-woo-product'           => array( 'name' => 'x' ),
			'update-woo-order-status'      => array( 'order_id' => $order, 'status' => 'completed' ),
			'create-woo-refund'            => array( 'order_id' => $order, 'amount' => '1' ),
			'create-woo-coupon'            => array( 'code' => 'x', 'discount_type' => 'percent', 'amount' => '1' ),
		);
		foreach ( $names as $name => $args ) {
			$this->assertDeniedFor( 'subscriber', $name, $args );
			$this->assertDeniedFor( 'editor', $name, $args );
		}
		$this->as_role( 'shop_manager' );
		$this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Manager edit' ) ) );
		$this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'mgr', 'discount_type' => 'percent', 'amount' => '1' ) ) );
	}

	private function as_non_publisher(): void {
		add_role(
			'woo_nopublish',
			'Woo no publish',
			array(
				'read'                       => true,
				'edit_products'              => true,
				'edit_product'               => true,
				'edit_others_products'       => true,
				'edit_published_products'    => true,
				'edit_private_products'      => true,
				'edit_shop_coupons'          => true,
				'edit_others_shop_coupons'   => true,
				'edit_published_shop_coupons' => true,
				'edit_private_shop_coupons'  => true,
			)
		);
		$this->as_role( 'woo_nopublish' );
	}

	public function test_a_user_who_cannot_publish_cannot_publish_or_unpublish_coupons(): void {
		$draft = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'np1', 'discount_type' => 'percent', 'amount' => '5' ) ) )['id'];
		$live  = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'np2', 'discount_type' => 'percent', 'amount' => '5', 'status' => 'publish' ) ) )['id'];
		$this->as_non_publisher();

		$this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'amount' => '6' ) ) );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'status' => 'publish' ) )->get_error_code() );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $live, 'status' => 'draft' ) )->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $draft ) );
		$this->assertSame( 'publish', get_post_status( $live ) );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'create-woo-coupon', array( 'code' => 'np3', 'discount_type' => 'percent', 'amount' => '5', 'status' => 'publish' ) )->get_error_code() );
	}

	public function test_a_user_who_cannot_publish_cannot_publish_a_variation_and_needs_the_parent(): void {
		list( $parent, $variation ) = $this->variation();
		$this->as_non_publisher();

		$this->assertOk( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '13' ) ) );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'status' => 'publish' ) )->get_error_code() );

		$role = get_role( 'woo_nopublish' );
		$role->remove_cap( 'edit_others_products' );
		$role->remove_cap( 'edit_published_products' );
		$uid = get_current_user_id();
		wp_set_current_user( 0 );
		wp_set_current_user( $uid );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '14' ) )->get_error_code(), 'the parent product must be editable too' );
		$this->assertSame( '13', $this->stored( $variation )->get_regular_price() );
		$this->assertGreaterThan( 0, $parent );
	}

	public function test_a_variation_id_must_be_a_variation_with_a_parent(): void {
		list( , $variation ) = $this->variation();
		$product             = $this->product()->get_id();
		$post                = self::factory()->post->create();
		$orphan              = (int) wp_insert_post( array( 'post_type' => 'product_variation', 'post_status' => 'publish', 'post_title' => 'Orphan', 'post_parent' => 0 ) );

		foreach ( array( $product, $post, $orphan ) as $bad ) {
			$result = $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $bad, 'regular_price' => '9' ) );
			$this->assertWPError( $result, (string) $bad );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), (string) $bad );
		}
		$this->as_role( 'shop_manager' );
		$this->assertOk( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '9' ) ) );
	}

	public function test_refund_amounts_must_be_plain_decimals_and_match_what_is_approved(): void {
		$id = $this->order( 'processing', '50' )->get_id();
		$this->require_approval();
		$this->trust_all();
		Context::set( new Context( 'woo-refund', 'app-password', $this->admin_id, 'cred' ) );

		foreach ( array( '1e-2', '1e1', '0.001', '0.004', '-5', '+5', ' ', '1,5', '.5', '5.', '0x10', 'INF', '0.00', '10.005' ) as $bad ) {
			$result = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => $bad ) );
			$this->assertWPError( $result, $bad );
			$this->assertSame( 'site_switchboard_bad_amount', $result->get_error_code(), $bad );
		}
		$this->assertCount( 0, wc_get_order( $id )->get_refunds() );

		$input = array( 'order_id' => $id, 'amount' => '12.500' );
		$first = $this->run_ability( 'create-woo-refund', $input );
		$this->assertSame( 'site_switchboard_approval_required', $first->get_error_code() );
		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'create-woo-refund', $input ) );
		$refunds = wc_get_order( $id )->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( '12.50', (string) wc_format_decimal( $refunds[0]->get_amount(), 2 ) );
	}

	public function test_prices_and_coupon_amounts_must_be_plain_decimals(): void {
		$id = $this->product()->get_id();
		foreach ( array( '1e-2', '1e1', '0x10', '-1', '1,5', 'INF' ) as $bad ) {
			$price = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'regular_price' => $bad ) );
			$this->assertWPError( $price, $bad );
			$this->assertSame( 'site_switchboard_bad_price', $price->get_error_code(), $bad );
			$coupon = $this->run_ability( 'create-woo-coupon', array( 'code' => 'dec' . md5( $bad ), 'discount_type' => 'fixed_cart', 'amount' => $bad ) );
			$this->assertWPError( $coupon, $bad );
			$this->assertSame( 'site_switchboard_bad_amount', $coupon->get_error_code(), $bad );
		}
		$this->assertSame( '20.00', $this->stored( $id )->get_regular_price() );
		$this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'plain', 'discount_type' => 'fixed_cart', 'amount' => '7.50' ) ) );
	}

	private function order_role( array $extra ): void {
		$caps = array_merge( array( 'read' => true, 'edit_shop_orders' => true ), array_fill_keys( $extra, true ) );
		add_role( 'woo_orders_limited', 'Woo orders limited', $caps );
		$this->as_role( 'woo_orders_limited' );
	}

	public function test_order_status_and_refund_need_the_object_and_create_permissions(): void {
		$id = $this->order( 'processing', '50' )->get_id();

		$this->order_role( array() );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'completed' ) )->get_error_code(), 'edit_shop_orders alone is not enough for another person\'s order' );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '1' ) )->get_error_code() );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
		remove_role( 'woo_orders_limited' );

		$this->order_role( array( 'edit_others_shop_orders', 'edit_published_shop_orders', 'edit_private_shop_orders' ) );
		$status = $this->run_ability( 'update-woo-order-status', array( 'order_id' => $id, 'status' => 'completed' ) );
		$this->assertNotSame( 'ability_invalid_permissions', is_wp_error( $status ) ? $status->get_error_code() : '', 'object-level edit is enough for a status change' );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '1' ) )->get_error_code(), 'a refund needs the create permission' );
		remove_role( 'woo_orders_limited' );

		$this->order_role( array( 'edit_others_shop_orders', 'edit_published_shop_orders', 'edit_private_shop_orders', 'publish_shop_orders' ) );
		$refund = $this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '1' ) );
		$this->assertNotSame( 'ability_invalid_permissions', is_wp_error( $refund ) ? $refund->get_error_code() : '' );
		remove_role( 'woo_orders_limited' );
	}

	public function test_coupon_undo_refuses_a_code_another_coupon_now_holds(): void {
		$first = $this->assertOk( $this->run_ability( 'create-woo-coupon', array( 'code' => 'spring', 'discount_type' => 'percent', 'amount' => '5' ) ) );
		$id    = $first['id'];
		$edit  = $this->assertOk( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'code' => 'summer' ) ) );

		$other = new \WC_Coupon();
		$other->set_code( 'spring' );
		$other->set_discount_type( 'percent' );
		$other->set_amount( '9' );
		$other->save();

		$this->assertFalse( Journal::undo_change( $edit['change_id'] ), 'a code held by another coupon is not restored' );
		$this->assertSame( 'summer', ( new \WC_Coupon( $id ) )->get_code() );
		$this->assertSame( 'spring', ( new \WC_Coupon( $other->get_id() ) )->get_code() );
		$this->assertSame( Journal::ERROR_CODE_IN_USE, Journal::last_error() );

		$other->delete( true );
		$this->assertTrue( Journal::undo_change( $edit['change_id'] ) );
		$this->assertSame( 'spring', ( new \WC_Coupon( $id ) )->get_code() );
	}

	public function test_undo_restores_a_sku_with_quotes_and_backslashes_exactly(): void {
		foreach ( array( "AB'12", 'AB\\12', "A\\'B\"C" ) as $sku ) {
			$product = $this->product( array( 'name' => 'S' . md5( $sku ) ) );
			$product->set_sku( $sku );
			$product->save();
			$id = $product->get_id();
			$this->assertSame( $sku, $this->stored( $id )->get_sku(), 'fixture' );

			$change = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sku' => 'PLAIN-' . $id ) ) );
			$this->assertTrue( Journal::undo_change( $change['change_id'] ) );
			$this->assertSame( $sku, $this->stored( $id )->get_sku(), $sku );
		}
	}

	public function test_nothing_here_deletes_or_touches_customers(): void {
		foreach ( array_keys( Packs::get( 'woocommerce' )->abilities ) as $name ) {
			$this->assertDoesNotMatchRegularExpression( '/delete|trash|remove|customer.*(update|create)|(update|create).*customer/', $name );
		}
	}

	public function test_a_session_undo_reverts_the_edits_and_leaves_the_refund_alone(): void {
		$product = $this->product()->get_id();
		$order   = $this->order()->get_id();
		$rename  = $this->assertOk( $this->run_ability( 'update-woo-product', array( 'product_id' => $product, 'name' => 'Renamed' ) ) );
		$refund  = $this->assertOk( $this->approved( 'create-woo-refund', array( 'order_id' => $order, 'amount' => '5' ) ) );

		$this->assertSame( array( $rename['change_id'] ), Journal::undo_session( 'test-session' ) );
		$this->assertSame( 'Mug', $this->stored( $product )->get_name() );
		$this->assertCount( 1, wc_get_order( $order )->get_refunds() );
		$skipped = Journal::last_skipped();
		$this->assertSame( array( $refund['change_id'] ), array_column( $skipped, 'change_id' ) );
		$this->assertSame( 'woo_refund', $skipped[0]['object_type'] );
	}

	public function test_audit_events_record_the_refund_request(): void {
		$id = $this->order()->get_id();
		$this->require_approval();
		$this->run_ability( 'create-woo-refund', array( 'order_id' => $id, 'amount' => '5' ) );
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event = %s', Schema::table( 'audit' ), 'approval_requested' ) );
		$this->assertSame( 1, $count );
	}
}
