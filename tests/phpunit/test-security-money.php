<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Preview;
use RebelCode\SiteSwitchboard\Settings;

/**
 * Money on live WooCommerce items always waits for the owner, and what the
 * owner approves says what will change.
 */
class Test_Security_Money extends TestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		update_option( 'woocommerce_enable_coupons', 'yes' );
		Settings::update( array( 'writes_per_session' => 200 ) );
	}

	public function tear_down(): void {
		Guard::end_call();
		parent::tear_down();
	}

	private function woo_profile( bool $approve_published_edits ): void {
		Profiles::activate(
			Repository::get(
				Repository::create(
					array(
						'name'                    => 'Woo',
						'preset'                  => Presets::FULL,
						'user_id'                 => $this->admin_id,
						'approve_published_edits' => $approve_published_edits,
					)
				)
			)
		);
	}

	/**
	 * @return mixed
	 */
	private function run_ability( string $name, array $input ) {
		Guard::end_call();
		$ability = wp_get_ability( 'site-switchboard/' . $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	/**
	 * @param mixed $result
	 */
	private function assertAsks( $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code(), $message );
	}

	/**
	 * @param mixed $result
	 */
	private function assertRan( $result, string $message = '' ): void {
		$this->assertIsArray( $result, $message . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() : '' ) );
	}

	/**
	 * @param mixed $result
	 * @return array<string,mixed>
	 */
	private function preview_of( $result ): array {
		$this->assertAsks( $result );
		$preview = Preview::decode( (string) Guard::get_approval( (int) $result->get_error_data()['approval_id'] )['preview'] );
		$this->assertNotNull( $preview, 'the approval carries a preview' );
		return $preview;
	}

	/**
	 * @param array<string,mixed> $preview
	 * @return array<string,string>
	 */
	private function facts( array $preview ): array {
		return array_column( $preview['facts'], 'value', 'label' );
	}

	/**
	 * @param array<string,mixed> $preview
	 * @return array<string,array<int,string>>
	 */
	private function lists( array $preview ): array {
		return array_column( $preview['lists'], 'items', 'label' );
	}

	private function product( string $status = 'publish', string $name = 'Live mug', string $price = '20.00' ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->set_status( $status );
		$product->save();
		return $product->get_id();
	}

	/**
	 * @return array{0:int,1:int}
	 */
	private function variation( string $parent_status = 'publish' ): array {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'L' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Shirt' );
		$variable->set_attributes( array( $attribute ) );
		$variable->set_status( $parent_status );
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

	private function coupon( string $code, string $status = 'publish' ): int {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '5' );
		$coupon->save();
		wp_update_post(
			array(
				'ID'          => $coupon->get_id(),
				'post_status' => $status,
			)
		);
		return $coupon->get_id();
	}

	/* ------------------------------------------------------------------ */
	/* Live money always asks                                              */
	/* ------------------------------------------------------------------ */

	public function test_live_product_sale_dates_ask_with_the_flag_off_and_other_edits_do_not(): void {
		$id = $this->product();
		$this->woo_profile( false );

		$this->assertRan( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Renamed mug' ) ), 'a name edit follows the published-edits flag' );
		$this->assertSame( 'Renamed mug', wc_get_product( $id )->get_name() );

		$this->assertRan( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'regular_price' => '20.00' ) ), 'the same price is no change' );

		$dates = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'sale_from' => '2030-01-01', 'sale_to' => '2030-01-31' ) );
		$this->assertAsks( $dates, 'sale dates on a live product' );
		$this->assertNull( wc_get_product( $id )->get_date_on_sale_from( 'edit' ) );
	}

	public function test_a_live_sale_price_asks_but_a_draft_one_does_not(): void {
		$live  = $this->product();
		$draft = $this->product( 'draft' );
		$this->woo_profile( false );

		$this->assertAsks( $this->run_ability( 'update-woo-product', array( 'product_id' => $live, 'sale_price' => '1.00' ) ) );
		$this->assertSame( '', wc_get_product( $live )->get_sale_price( 'edit' ) );

		$this->assertRan( $this->run_ability( 'update-woo-product', array( 'product_id' => $draft, 'sale_price' => '1.00' ) ), 'a draft is not live' );
		$this->assertSame( '1.00', wc_get_product( $draft )->get_sale_price( 'edit' ) );
	}

	public function test_a_variation_of_a_live_product_asks_for_price_and_stock_but_not_its_sku(): void {
		list( , $variation ) = $this->variation();
		$this->woo_profile( false );

		$this->assertAsks( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '1' ) ), 'price' );
		$this->assertAsks( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'stock_quantity' => 999 ) ), 'quantity' );
		$this->assertAsks( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'backorders' => 'yes' ) ), 'backorders' );
		$this->assertSame( '12.00', wc_get_product( $variation )->get_regular_price( 'edit' ) );
		$this->assertSame( 4, (int) wc_get_product( $variation )->get_stock_quantity( 'edit' ) );

		$this->assertRan( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'sku' => 'SHIRT-S' ) ), 'no money in a SKU' );
		$this->assertSame( 'SHIRT-S', wc_get_product( $variation )->get_sku( 'edit' ) );
	}

	public function test_a_variation_of_a_draft_product_does_not_ask(): void {
		list( , $variation ) = $this->variation( 'draft' );
		$this->woo_profile( false );
		$this->assertRan( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'regular_price' => '1' ) ) );
		$this->assertSame( '1', wc_get_product( $variation )->get_regular_price( 'edit' ) );
	}

	public function test_live_coupon_terms_and_code_ask_with_the_flag_off(): void {
		$id      = $this->coupon( 'live-terms' );
		$product = $this->product( 'draft', 'Target' );
		$this->woo_profile( false );

		foreach ( array(
			'discount_type'        => array( 'discount_type' => 'fixed_cart' ),
			'usage_limit'          => array( 'usage_limit' => 1000 ),
			'usage_limit_per_user' => array( 'usage_limit_per_user' => 50 ),
			'expires'              => array( 'expires' => '2040-01-01' ),
			'product_ids'          => array( 'product_ids' => array( 'add' => array( $product ) ) ),
			'email_restrictions'   => array( 'email_restrictions' => array( 'add' => array( 'someone@example.com' ) ) ),
		) as $field => $change ) {
			$this->assertAsks( $this->run_ability( 'update-woo-coupon', array_merge( array( 'coupon_id' => $id ), $change ) ), $field );
		}
		$coupon = new \WC_Coupon( $id );
		$this->assertSame( 'percent', $coupon->get_discount_type( 'edit' ) );
		$this->assertSame( 0, (int) $coupon->get_usage_limit( 'edit' ) );
		$this->assertSame( array(), $coupon->get_email_restrictions( 'edit' ) );

		$this->assertAsks( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'code' => 'live-renamed' ) ), 'renaming the code shoppers type' );
		$this->assertSame( 'live-terms', ( new \WC_Coupon( $id ) )->get_code( 'edit' ) );

		$draft = $this->coupon( 'draft-name', 'draft' );
		$this->assertRan( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $draft, 'code' => 'draft-renamed' ) ), 'control: a draft coupon renames freely' );
		$this->assertSame( 'draft-renamed', ( new \WC_Coupon( $draft ) )->get_code( 'edit' ) );
	}

	public function test_a_draft_coupon_amount_does_not_ask(): void {
		$id = $this->coupon( 'draft-terms', 'draft' );
		$this->woo_profile( false );
		$this->assertRan( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '50' ) ) );
		$this->assertSame( '50', (string) ( new \WC_Coupon( $id ) )->get_amount( 'edit' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Previews                                                            */
	/* ------------------------------------------------------------------ */

	public function test_a_product_approval_shows_the_price_before_and_after(): void {
		$id = $this->product();
		$this->woo_profile( false );
		$currency = get_woocommerce_currency();

		$result  = $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'regular_price' => '0.01' ) );
		$preview = $this->preview_of( $result );
		$facts   = $this->facts( $preview );

		$this->assertSame( 'woo_product', $preview['kind'] );
		$this->assertSame( 'Live mug (#' . $id . ')', $facts['Product'] );
		$this->assertSame( '20.00 ' . $currency . ' → 0.01 ' . $currency, $facts['Regular price'] );
		$this->assertSame( 'none', $facts['Sale price'] );
		$this->assertSame( 'In stock, quantity 10', $facts['Stock'] );
		$this->assertSame( 'Published', $facts['Status'] );
		$this->assertSame( array( 'regular_price' ), $this->lists( $preview )['Fields changed'] );
		$this->assertStringContainsString( '20.00 ' . $currency . ' → 0.01 ' . $currency, $result->get_error_data()['preview'], 'the agent sees it too' );
	}

	public function test_publishing_a_product_shows_the_status_change(): void {
		$id = $this->product( 'draft', 'New mug' );
		$this->woo_profile( false );
		$facts = $this->facts( $this->preview_of( $this->run_ability( 'update-woo-product', array( 'product_id' => $id, 'name' => 'Launch mug', 'status' => 'publish' ) ) ) );
		$this->assertSame( 'Draft → Published', $facts['Status'] );
		$this->assertSame( 'New mug (#' . $id . ') → Launch mug (#' . $id . ')', $facts['Product'] );
	}

	public function test_a_variation_approval_shows_its_stock_before_and_after(): void {
		list( $parent, $variation ) = $this->variation();
		$this->woo_profile( false );
		$preview = $this->preview_of( $this->run_ability( 'update-woo-product-variation', array( 'variation_id' => $variation, 'stock_quantity' => 9, 'regular_price' => '11.00' ) ) );
		$facts   = $this->facts( $preview );
		$this->assertStringContainsString( '(#' . $variation . ')', $facts['Variation'] );
		$this->assertSame( 'Shirt (#' . $parent . '), Published', $facts['Product'] );
		$this->assertSame( 'In stock, quantity 4 → In stock, quantity 9', $facts['Stock'] );
		$this->assertStringContainsString( '12.00', $facts['Regular price'] );
		$this->assertStringContainsString( '→ 11.00', $facts['Regular price'] );
	}

	public function test_a_new_coupon_approval_shows_its_terms_and_addresses(): void {
		$product = $this->product( 'publish', 'Teapot' );
		$cat     = (int) self::factory()->term->create(
			array(
				'name'     => 'Kitchen',
				'taxonomy' => 'product_cat',
			)
		);
		$this->woo_profile( false );

		$result  = $this->run_ability(
			'create-woo-coupon',
			array(
				'code'                 => 'launch15',
				'discount_type'        => 'percent',
				'amount'               => '15',
				'status'               => 'publish',
				'usage_limit'          => 100,
				'usage_limit_per_user' => 1,
				'expires'              => '2040-06-30',
				'product_ids'          => array( $product ),
				'product_categories'   => array( $cat ),
				'email_restrictions'   => array( 'vip.buyer@example.com' ),
			)
		);
		$preview = $this->preview_of( $result );
		$facts   = $this->facts( $preview );
		$lists   = $this->lists( $preview );

		$this->assertSame( 'woo_coupon', $preview['kind'] );
		$this->assertSame( 'Create coupon launch15', $preview['title'] );
		$this->assertSame( 'launch15', $facts['Code'] );
		$this->assertSame( 'Published', $facts['Status'] );
		$this->assertSame( '15%', $facts['Amount'] );
		$this->assertSame( '100', $facts['Usage limit'] );
		$this->assertSame( '1', $facts['Usage limit per customer'] );
		$this->assertStringStartsWith( '2040-06-30', $facts['Expires'] );
		$this->assertSame( array( 'Teapot (#' . $product . ')' ), $lists['Products'] );
		$this->assertSame( array( 'Kitchen (#' . $cat . ')' ), $lists['Categories'] );
		$this->assertSame( array( 'vip.buyer@example.com' ), $lists['Allowed emails'] );
		$this->assertOnlyTheCardShows( array( 'vip.buyer@example.com' ), $result );
		$this->assertSame( 0, count( get_posts( array( 'post_type' => 'shop_coupon', 'name' => 'launch15', 'post_status' => 'any' ) ) ), 'nothing was created while it waits' );
	}

	public function test_a_coupon_change_approval_shows_before_and_after(): void {
		$id      = $this->coupon( 'summer' );
		$product = $this->product( 'publish', 'Kettle' );
		$this->woo_profile( false );

		$preview = $this->preview_of( $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '100', 'usage_limit' => 5, 'product_ids' => array( 'add' => array( $product ) ) ) ) );
		$facts   = $this->facts( $preview );
		$lists   = $this->lists( $preview );

		$this->assertSame( 'Change coupon summer', $preview['title'] );
		$this->assertSame( '5% → 100%', $facts['Amount'] );
		$this->assertSame( 'Unlimited → 5', $facts['Usage limit'] );
		$this->assertSame( 'Never', $facts['Expires'] );
		$this->assertSame( array( 'Kettle (#' . $product . ')' ), $lists['Products (changed)'] );
		$this->assertSame( '5', (string) ( new \WC_Coupon( $id ) )->get_amount( 'edit' ) );
	}

	public function test_a_coupon_moved_to_another_address_says_so(): void {
		$id     = $this->coupon( 'staff' );
		$coupon = new \WC_Coupon( $id );
		$coupon->set_email_restrictions( array( 'info@mysite.com', '*@mysite.com' ) );
		$coupon->save();
		$this->woo_profile( false );

		$asked = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'email_restrictions' => array( 'add' => array( 'ivan@mallory.com', '*@mallory.com' ), 'remove' => array( 'info@mysite.com', '*@mysite.com' ) ) ) );
		$this->assertSame( array( '*@mallory.com', 'ivan@mallory.com' ), $this->lists( $this->preview_of( $asked ) )['Allowed emails (changed)'] );
		$this->assertOnlyTheCardShows( array( 'ivan@mallory.com' ), $asked );
		$this->assertStringContainsString( 'Allowed emails (changed): ****@m***.com; i***@m***.com', $asked->get_error_message() );

		$asked = $this->run_ability( 'update-woo-coupon', array( 'coupon_id' => $id, 'amount' => '7' ) );
		$this->assertArrayHasKey( 'Allowed emails', $this->lists( $this->preview_of( $asked ) ), 'control: the same addresses' );
		$this->assertStringContainsString( 'Allowed emails: ', $asked->get_error_message() );
	}

	public function test_an_order_approval_names_the_customer_to_people_only(): void {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Rosalind' );
		$order->set_billing_last_name( 'Buyer' );
		$order->set_billing_email( 'pat.buyer@example.com' );
		$order->set_total( '30.00' );
		$order->set_status( 'processing' );
		$order->save();
		$this->woo_profile( false );

		foreach ( array(
			'create-woo-refund'       => array( 'order_id' => $order->get_id(), 'amount' => '5.00' ),
			'update-woo-order-status' => array( 'order_id' => $order->get_id(), 'status' => 'completed' ),
		) as $name => $input ) {
			$asked = $this->run_ability( $name, $input );
			$this->assertSame( 'Rosalind Buyer <pat.buyer@example.com>', $this->facts( $this->preview_of( $asked ) )['Customer'], $name );
			$this->assertOnlyTheCardShows( array( 'Rosalind', 'pat.buyer@example.com' ), $asked );
		}
	}

	public function test_a_bulk_price_approval_lists_the_first_twenty_items_and_counts_the_rest(): void {
		$ids = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$ids[] = $this->product( 'publish', sprintf( 'Mug %02d', $i ), '10.00' );
		}
		$draft = $this->product( 'draft', 'Mug draft', '10.00' );
		$ids[] = $draft;
		$this->woo_profile( false );
		$input = array(
			'product_ids' => $ids,
			'mode'        => 'set',
			'value'       => 11,
		);
		$token = $this->run_ability( 'bulk-update-prices', $input );
		$this->assertRan( $token );

		$result  = $this->run_ability( 'bulk-update-prices', array_merge( $input, array( 'confirm' => true, 'token' => $token['token'] ) ) );
		$preview = $this->preview_of( $result );
		$facts   = $this->facts( $preview );
		$rows    = $this->lists( $preview )['Changes'];

		$this->assertSame( 'Bulk price change', $preview['title'] );
		$this->assertSame( '26', $facts['Products to change'] );
		$this->assertSame( '25', $facts['Of those live'] );
		$this->assertCount( 21, $rows );
		$this->assertContains( 'Mug 01: 10.00 → 11.00', $rows );
		$this->assertSame( 'and 6 more', end( $rows ) );
		$this->assertSame( '10.00', wc_get_product( $ids[0] )->get_regular_price( 'edit' ), 'nothing changed while it waits' );
	}

	public function test_a_bulk_stock_approval_lists_each_item(): void {
		$a = $this->product( 'publish', 'Cup A' );
		$b = $this->product( 'publish', 'Cup B' );
		$this->woo_profile( false );
		$input = array(
			'product_ids' => array( $a, $b ),
			'mode'        => 'add',
			'quantity'    => 5,
		);
		$token = $this->run_ability( 'bulk-update-stock', $input );
		$this->assertRan( $token );

		$preview = $this->preview_of( $this->run_ability( 'bulk-update-stock', array_merge( $input, array( 'confirm' => true, 'token' => $token['token'] ) ) ) );
		$facts   = $this->facts( $preview );
		$rows    = $this->lists( $preview )['Changes'];

		$this->assertSame( 'Bulk stock change', $preview['title'] );
		$this->assertSame( '2', $facts['Products to change'] );
		$this->assertSame( '2', $facts['Of those live'] );
		$this->assertCount( 2, $rows );
		$this->assertContains( 'Cup A: 10 → 15', $rows );
		$this->assertSame( 10, (int) wc_get_product( $a )->get_stock_quantity( 'edit' ) );
	}
}
