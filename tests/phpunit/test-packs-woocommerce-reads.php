<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Packs_WooCommerce_Reads extends AbilitiesTestCase {

	private const READS = array(
		'list-woo-product-variations' => array( 'product_id' => 1 ),
		'get-woo-product-variation'   => array( 'variation_id' => 1 ),
		'list-woo-product-categories' => array(),
		'list-woo-product-attributes' => array(),
		'list-woo-customers'          => array(),
		'get-woo-customer'            => array( 'customer_id' => 1 ),
		'list-woo-coupons'            => array(),
		'get-woo-coupon'              => array( 'coupon_id' => 1 ),
		'list-woo-order-refunds'      => array( 'order_id' => 1 ),
		'get-woo-sales-report'        => array( 'from' => '2026-01-01', 'to' => '2026-01-31' ),
		'get-woo-store-settings'      => array(),
		'list-woo-shipping-zones'     => array(),
		'list-woo-tax-rates'          => array(),
		'list-woo-payment-gateways'   => array(),
	);

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->fail( 'WooCommerce must be installed in the test site for these tests.' );
		}
		if ( getenv( 'SITE_SWITCHBOARD_WOO_HPOS' ) ) {
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	private function variable_product(): \WC_Product_Variable {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'Small', 'Large' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product = new \WC_Product_Variable();
		$product->set_name( 'Hoodie' );
		$product->set_status( 'publish' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		foreach ( array( 'Small' => array( 'HOOD-S', '40', 5 ), 'Large' => array( 'HOOD-L', '45', 0 ) ) as $size => $data ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->set_sku( $data[0] );
			$variation->set_regular_price( $data[1] );
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $data[2] );
			$variation->set_status( 'publish' );
			$variation->save();
		}
		return wc_get_product( $product->get_id() );
	}

	private function order( string $date, string $status, string $total, array $args = array() ): \WC_Order {
		$order = wc_create_order();
		$order->set_status( $status );
		$order->set_date_created( $date );
		if ( ! empty( $args['product'] ) ) {
			$order->add_product( $args['product'], $args['qty'] ?? 1 );
		}
		$order->set_total( $total );
		if ( ! empty( $args['customer'] ) ) {
			$order->set_customer_id( $args['customer'] );
		}
		$order->save();
		return $order;
	}

	private function customer( array $args = array() ): int {
		$id = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => $args['email'] ?? 'pat@example.com',
				'user_login' => $args['login'] ?? 'pat',
			)
		);
		$customer = new \WC_Customer( $id );
		$customer->set_first_name( $args['first'] ?? 'Pat' );
		$customer->set_last_name( $args['last'] ?? 'Buyer' );
		$customer->set_billing_phone( '+356 5555 5555' );
		$customer->set_billing_address_1( '12 Harbour Street' );
		$customer->set_shipping_postcode( 'VLT 1234' );
		$customer->save();
		return $id;
	}

	public function test_the_sales_report_flags_truncated_refunds_separately_from_orders(): void {
		$parent = wc_create_order();
		$parent->set_total( '5000' );
		$parent->set_status( 'completed' );
		$parent->set_date_created( '2026-03-02 09:00:00' );
		$parent->save();
		for ( $i = 0; $i < 2001; $i++ ) {
			$refund = new \WC_Order_Refund();
			$refund->set_parent_id( $parent->get_id() );
			$refund->set_amount( '1' );
			$refund->set_date_created( '2026-03-05 10:00:00' );
			$refund->save();
		}

		$report = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31' ) ) );
		$this->assertFalse( $report['orders_truncated'] );
		$this->assertTrue( $report['refunds_truncated'] );
		$this->assertTrue( $report['truncated'] );
		$this->assertSame( 2000, $report['refunds_read'] );
		$this->assertSame( 2001, $report['refunds_found'] );
	}

	public function test_every_read_is_registered_read_only_and_never_journals(): void {
		$pack = Packs::get( 'woocommerce' );
		$before = $this->count_rows( 'changes' );
		foreach ( array_keys( self::READS ) as $name ) {
			$this->assertSame( 'read', $pack->abilities[ $name ]['risk'], $name );
			$this->assertContains( 'read-only', $pack->abilities[ $name ]['tags'], $name );
			$this->assertNotSame( '', $pack->abilities[ $name ]['description'], $name );
		}
		$this->run_ability( 'list-woo-customers' );
		$this->run_ability( 'get-woo-store-settings' );
		$this->assertSame( $before, $this->count_rows( 'changes' ) );
	}

	public function test_every_read_is_denied_without_the_matching_capability(): void {
		foreach ( self::READS as $name => $input ) {
			$this->assertDeniedFor( 'subscriber', $name, $input );
			$this->assertDeniedFor( 'editor', $name, $input );
			$this->assertDeniedFor( 'customer', $name, $input );
		}
	}

	public function test_a_shop_manager_can_run_the_reads(): void {
		$this->as_role( 'shop_manager' );
		foreach ( array( 'list-woo-product-categories', 'list-woo-product-attributes', 'list-woo-customers', 'list-woo-coupons', 'get-woo-store-settings', 'list-woo-shipping-zones', 'list-woo-tax-rates', 'list-woo-payment-gateways' ) as $name ) {
			$this->assertOk( $this->run_ability( $name ) );
		}
		$this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-01-01', 'to' => '2026-01-31' ) ) );
	}

	public function test_unknown_arguments_are_refused_on_reads(): void {
		$this->assertWPError( $this->run_ability( 'list-woo-customers', array( 'role' => 'administrator' ) ) );
		$this->assertWPError( $this->run_ability( 'list-woo-payment-gateways', array( 'include_settings' => true ) ) );
	}

	public function test_variations_list_and_get_carry_attributes_price_stock_and_sku(): void {
		$product = $this->variable_product();

		$list = $this->assertOk( $this->run_ability( 'list-woo-product-variations', array( 'product_id' => $product->get_id() ) ) );
		$this->assertSame( 2, $list['total'] );
		$this->assertEqualsCanonicalizing( array( 'HOOD-S', 'HOOD-L' ), array_column( $list['items'], 'sku' ) );
		$small = array_values( array_filter( $list['items'], static fn( $row ) => 'HOOD-S' === $row['sku'] ) )[0];
		$this->assertSame( '40', $small['regular_price'] );
		$this->assertSame( 5, $small['stock_quantity'] );
		$this->assertSame( 'Size', $small['attributes'][0]['name'] );
		$this->assertSame( 'Small', $small['attributes'][0]['option'] );

		$one = $this->assertOk( $this->run_ability( 'get-woo-product-variation', array( 'variation_id' => $small['id'] ) ) );
		$this->assertSame( $product->get_id(), $one['parent_id'] );
		$this->assertSame( 'instock', $one['stock_status'] );
		$this->assertArrayHasKey( 'dimensions', $one );

		$paged = $this->assertOk( $this->run_ability( 'list-woo-product-variations', array( 'product_id' => $product->get_id(), 'limit' => 1, 'page' => 2 ) ) );
		$this->assertCount( 1, $paged['items'] );
		$this->assertSame( 2, $paged['pages'] );
	}

	public function test_variation_reads_refuse_a_wrong_target(): void {
		$simple = new \WC_Product_Simple();
		$simple->set_name( 'Mug' );
		$simple->save();
		$list = $this->run_ability( 'list-woo-product-variations', array( 'product_id' => $simple->get_id() ) );
		$this->assertWPError( $list );
		$this->assertSame( 'site_switchboard_not_variable', $list->get_error_code() );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'list-woo-product-variations', array( 'product_id' => 999999 ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'get-woo-product-variation', array( 'variation_id' => $simple->get_id() ) )->get_error_code() );
		$this->assertWPError( $this->run_ability( 'list-woo-product-variations', array( 'product_id' => 0 ) ) );
		$this->assertWPError( $this->run_ability( 'list-woo-product-variations', array( 'product_id' => $simple->get_id(), 'limit' => 101 ) ) );
	}

	public function test_categories_and_attributes(): void {
		$shirts = wp_insert_term( 'Shirts', 'product_cat' );
		wp_insert_term( 'Polos', 'product_cat', array( 'parent' => $shirts['term_id'] ) );
		wp_insert_term( 'Mugs', 'product_cat' );

		$all = $this->assertOk( $this->run_ability( 'list-woo-product-categories', array() ) );
		$names = array_column( $all['items'], 'name' );
		$this->assertContains( 'Shirts', $names );
		$this->assertContains( 'Polos', $names );

		$children = $this->assertOk( $this->run_ability( 'list-woo-product-categories', array( 'parent' => $shirts['term_id'] ) ) );
		$this->assertSame( array( 'Polos' ), array_column( $children['items'], 'name' ) );
		$this->assertSame( array( 'Mugs' ), array_column( $this->assertOk( $this->run_ability( 'list-woo-product-categories', array( 'search' => 'Mug' ) ) )['items'], 'name' ) );
		$this->assertSame( 1, $this->assertOk( $this->run_ability( 'list-woo-product-categories', array( 'limit' => 1, 'page' => 2 ) ) )['page'] - 1 );

		$attribute_id = wc_create_attribute( array( 'name' => 'Colour', 'slug' => 'colour' ) );
		$this->assertIsInt( $attribute_id );
		register_taxonomy( 'pa_colour', 'product' );
		wp_insert_term( 'Red', 'pa_colour' );
		wp_insert_term( 'Blue', 'pa_colour' );

		$list = $this->assertOk( $this->run_ability( 'list-woo-product-attributes', array() ) );
		$row  = array_values( array_filter( $list['items'], static fn( $item ) => 'Colour' === $item['name'] ) )[0];
		$this->assertSame( 'pa_colour', $row['slug'] );
		$this->assertSame( 2, $row['term_count'] );

		$one = $this->assertOk( $this->run_ability( 'list-woo-product-attributes', array( 'attribute_id' => $attribute_id ) ) );
		$this->assertEqualsCanonicalizing( array( 'Red', 'Blue' ), array_column( $one['terms']['items'], 'name' ) );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'list-woo-product-attributes', array( 'attribute_id' => 999999 ) )->get_error_code() );
	}

	public function test_customers_list_get_and_pii_is_masked_in_the_audit_log(): void {
		$id = $this->customer();
		$this->customer( array( 'email' => 'sam@example.com', 'login' => 'sam', 'first' => 'Sam', 'last' => 'Other' ) );
		$admin = $this->admin_id;
		$this->order( '2026-03-02 10:00:00', 'completed', '30.00', array( 'customer' => $id ) );

		$list = $this->assertOk( $this->run_ability( 'list-woo-customers', array() ) );
		$this->assertSame( 2, $list['total'] );
		$this->assertNotContains( $admin, array_column( $list['items'], 'id' ), 'administrators are not customers' );
		$this->assertWPError( $this->run_ability( 'list-woo-customers', array( 'search' => 'sam@' ) ) );
		Settings::update( array( 'share_customer_contact' => true ) );
		$found = $this->assertOk( $this->run_ability( 'list-woo-customers', array( 'search' => 'sam@' ) ) );
		Settings::update( array( 'share_customer_contact' => false ) );
		$this->assertSame( array( 'Sam' ), array_column( $found['items'], 'customer_first_name' ) );

		$one = $this->assertOk( $this->run_ability( 'get-woo-customer', array( 'customer_id' => $id ) ) );
		$this->assertSame( 'p***@e***.com', $one['customer_email'] );
		$this->assertSame( '***55', $one['billing_address']['phone'] );
		$this->assertSame( '[redacted]', $one['shipping_address']['postcode'] );
		$this->assertSame( 1, $one['order_count'] );

		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'get-woo-customer', array( 'customer_id' => $admin ) )->get_error_code(), 'a non-customer account is not exposed' );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'get-woo-customer', array( 'customer_id' => 999999 ) )->get_error_code() );

		Audit::log( 'woo_customer_read', $one );
		global $wpdb;
		$data = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s', Schema::table( 'audit' ), 'woo_customer_read' ) );
		foreach ( array( 'pat@example.com', 'Buyer', '5555', 'Harbour', 'VLT 1234' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $data, $secret . ' is masked' );
		}
		$this->assertStringContainsString( 'order_count', $data );
	}

	public function test_a_shop_manager_with_list_users_can_read_customers_but_a_user_without_it_cannot(): void {
		$id = $this->customer();
		$this->as_role( 'shop_manager' );
		$this->assertOk( $this->run_ability( 'get-woo-customer', array( 'customer_id' => $id ) ) );

		$user = $this->as_role( 'editor' );
		get_userdata( $user )->add_cap( 'edit_shop_orders' );
		$this->assertWPError( $this->run_ability( 'get-woo-customer', array( 'customer_id' => $id ) ), 'edit_shop_orders alone does not open customer data' );
	}

	public function test_coupons_list_and_get(): void {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'SPRING10' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '10' );
		$coupon->set_usage_limit( 50 );
		$coupon->set_minimum_amount( '25' );
		$coupon->set_email_restrictions( array( 'vip@example.com' ) );
		$coupon->save();
		$draft = new \WC_Coupon();
		$draft->set_code( 'DRAFTONLY' );
		$draft->set_amount( '5' );
		$draft->set_status( 'draft' );
		$draft->save();
		wp_update_post( array( 'ID' => $draft->get_id(), 'post_status' => 'draft' ) ); // WooCommerce 9.0 ignores the status it is given.

		$list = $this->assertOk( $this->run_ability( 'list-woo-coupons', array() ) );
		$this->assertSame( 2, $list['total'] );
		$this->assertSame( array( 'draftonly' ), array_column( $this->assertOk( $this->run_ability( 'list-woo-coupons', array( 'status' => 'draft' ) ) )['items'], 'code' ) );
		$this->assertSame( array( 'spring10' ), array_column( $this->assertOk( $this->run_ability( 'list-woo-coupons', array( 'search' => 'SPRING' ) ) )['items'], 'code' ) );

		$by_id = $this->assertOk( $this->run_ability( 'get-woo-coupon', array( 'coupon_id' => $coupon->get_id() ) ) );
		$this->assertSame( 'percent', $by_id['discount_type'] );
		$this->assertSame( '10', $by_id['amount'] );
		$this->assertSame( 50, $by_id['usage_limit'] );
		$this->assertSame( '25', $by_id['minimum_amount'] );
		$this->assertSame( array( 'v***@e***.com' ), $by_id['email_restrictions'] );
		$by_code = $this->assertOk( $this->run_ability( 'get-woo-coupon', array( 'code' => 'spring10' ) ) );
		$this->assertSame( $by_id['id'], $by_code['id'] );

		$this->assertSame( 'site_switchboard_missing_argument', $this->run_ability( 'get-woo-coupon', array() )->get_error_code() );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'get-woo-coupon', array( 'code' => 'nope' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'get-woo-coupon', array( 'coupon_id' => $this->admin_id ) )->get_error_code() );

		$audit = Audit::class;
		$audit::log( 'woo_coupon_read', $by_id );
		global $wpdb;
		$data = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s', Schema::table( 'audit' ), 'woo_coupon_read' ) );
		$this->assertStringNotContainsString( 'vip@example.com', $data );
	}

	public function test_order_refunds_are_listed_without_creating_any(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '20.00' );
		$product->save();
		$order = $this->order( '2026-03-02 10:00:00', 'completed', '40.00', array( 'product' => $product, 'qty' => 2 ) );
		$order->set_total( '40.00' );
		$order->save();

		$this->assertSame( 0, $this->assertOk( $this->run_ability( 'list-woo-order-refunds', array( 'order_id' => $order->get_id() ) ) )['total'] );

		$item = array_values( $order->get_items() )[0];
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '20.00',
				'reason'         => 'Damaged in transit',
				'refund_payment' => false,
				'line_items'     => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 20 ) ),
			)
		);
		$this->assertNotWPError( $refund );

		$result = $this->assertOk( $this->run_ability( 'list-woo-order-refunds', array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame( 1, $result['total'] );
		$row = $result['items'][0];
		$this->assertSame( '20.00', $row['amount'] );
		$this->assertSame( 'Damaged in transit', $row['reason'] );
		$this->assertSame( 1, $row['line_items'][0]['quantity'] );
		$this->assertSame( '20', $row['line_items'][0]['total'] );
		$this->assertSame( '20', $result['total_refunded'] );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds(), 'reading created nothing' );

		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'list-woo-order-refunds', array( 'order_id' => 999999 ) )->get_error_code() );
	}

	public function test_sales_report_totals_buckets_refunds_and_top_products(): void {
		$mug = new \WC_Product_Simple();
		$mug->set_name( 'Mug' );
		$mug->set_regular_price( '10.00' );
		$mug->save();
		$cap = new \WC_Product_Simple();
		$cap->set_name( 'Cap' );
		$cap->set_regular_price( '5.00' );
		$cap->save();

		$a = $this->order( '2026-03-02 09:00:00', 'completed', '30.00', array( 'product' => $mug, 'qty' => 3 ) );
		$this->order( '2026-03-02 18:30:00', 'processing', '5.00', array( 'product' => $cap, 'qty' => 1 ) );
		$this->order( '2026-03-31 23:30:00', 'completed', '10.00', array( 'product' => $mug, 'qty' => 1 ) );
		$this->order( '2026-03-10 12:00:00', 'cancelled', '99.00' );
		$this->order( '2026-02-28 12:00:00', 'completed', '77.00' );
		$this->order( '2026-04-01 00:30:00', 'completed', '88.00' );

		$item   = array_values( $a->get_items() )[0];
		$refund = wc_create_refund(
			array(
				'order_id'       => $a->get_id(),
				'amount'         => '10.00',
				'date_created'   => '2026-03-05 10:00:00',
				'refund_payment' => false,
				'line_items'     => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 10 ) ),
			)
		);
		$this->assertNotWPError( $refund );

		$report = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31', 'interval' => 'day' ) ) );
		$this->assertFalse( $report['truncated'] );
		$this->assertSame( 3, $report['totals']['orders'], 'cancelled and out-of-range orders are left out' );
		$this->assertSame( '45.00', $report['totals']['gross'] );
		$this->assertSame( '10.00', $report['totals']['refunds'] );
		$this->assertSame( '35.00', $report['totals']['net'] );
		$this->assertSame( '10.00', array_column( $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31', 'limit' => 5 ) ) )['items'], null, 'period' )['2026-03-05']['refunds'], 'a refund counts on its own day' );
		$this->assertSame( '0.00', $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-06', 'to' => '2026-03-31' ) ) )['totals']['refunds'] );
		$this->assertSame( 31, $report['total'], 'one bucket per day, empty days included' );

		$first = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31', 'limit' => 5 ) ) );
		$this->assertCount( 5, $first['items'] );
		$this->assertSame( 7, $first['pages'] );
		$by_day = array_column( $first['items'], null, 'period' );
		$this->assertSame( 2, $by_day['2026-03-02']['orders'] );
		$this->assertSame( '35.00', $by_day['2026-03-02']['gross'] );
		$this->assertSame( '0.00', $by_day['2026-03-01']['gross'] );

		$last = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31', 'limit' => 5, 'page' => 7 ) ) );
		$this->assertSame( '10.00', array_column( $last['items'], null, 'period' )['2026-03-31']['gross'], 'the last evening is in the range' );

		$month = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-04-30', 'interval' => 'month' ) ) );
		$this->assertSame( array( '2026-03', '2026-04' ), array_column( $month['items'], 'period' ) );
		$this->assertSame( '88.00', $month['items'][1]['gross'] );

		$week = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31', 'interval' => 'week' ) ) );
		$this->assertSame( '2026-02-23', $week['items'][0]['period'], 'weeks start on Monday' );

		$this->assertSame( array( 'Mug', 'Cap' ), array_column( $report['top_products'], 'name' ) );
		$this->assertSame( 4, $report['top_products'][0]['quantity'] );
		$this->assertSame( '40.00', $report['top_products'][0]['revenue'] );

		$only = $this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-31', 'status' => array( 'cancelled' ), 'top_products' => 0 ) ) );
		$this->assertSame( 1, $only['totals']['orders'] );
		$this->assertSame( array(), $only['top_products'] );
	}

	public function test_sales_report_rejects_bad_ranges_and_dates(): void {
		$this->assertSame( 'site_switchboard_range_too_long', $this->run_ability( 'get-woo-sales-report', array( 'from' => '2025-01-01', 'to' => '2026-03-31' ) )->get_error_code() );
		$this->assertSame( 'site_switchboard_bad_range', $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-31', 'to' => '2026-03-01' ) )->get_error_code() );
		$this->assertWPError( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-02-31', 'to' => '2026-03-01' ) ) );
		$this->assertWPError( $this->run_ability( 'get-woo-sales-report', array( 'from' => 'yesterday', 'to' => '2026-03-01' ) ) );
		$this->assertWPError( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01' ) ) );
		$this->assertWPError( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-02', 'interval' => 'year' ) ) );
		$this->assertSame( 'site_switchboard_bad_status', $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-03-01', 'to' => '2026-03-02', 'status' => array( 'nonsense' ) ) )->get_error_code() );
		$this->assertOk( $this->run_ability( 'get-woo-sales-report', array( 'from' => '2026-01-01', 'to' => '2026-12-31' ) ) );
	}

	public function test_store_settings_return_currency_and_flags_only(): void {
		update_option( 'woocommerce_currency', 'EUR' );
		$settings = $this->assertOk( $this->run_ability( 'get-woo-store-settings' ) );
		$this->assertSame( 'EUR', $settings['currency']['code'] );
		$this->assertArrayHasKey( 'taxes_enabled', $settings );
		$this->assertArrayHasKey( 'processing', $settings['order_statuses'] );
		$this->assertArrayNotHasKey( 'woocommerce_stripe_settings', $settings );
	}

	public function test_shipping_zones_list_methods_without_their_options(): void {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'Malta' );
		$zone->add_location( 'MT', 'country' );
		$zone->save();
		$zone->add_shipping_method( 'flat_rate' );
		$zone->add_shipping_method( 'free_shipping' );

		$list = $this->assertOk( $this->run_ability( 'list-woo-shipping-zones' ) );
		$malta = array_values( array_filter( $list['items'], static fn( $row ) => 'Malta' === $row['name'] ) )[0];
		$this->assertSame( array( array( 'type' => 'country', 'code' => 'MT' ) ), $malta['locations'] );
		$this->assertEqualsCanonicalizing( array( 'flat_rate', 'free_shipping' ), array_column( $malta['methods'], 'method_id' ) );
		$this->assertSame( 'Rest of the world', end( $list['items'] )['name'] );
		foreach ( $malta['methods'] as $method ) {
			$this->assertSame( array( 'instance_id', 'method_id', 'title', 'enabled' ), array_keys( $method ) );
		}
	}

	public function test_tax_classes_and_rates_are_paginated(): void {
		\WC_Tax::create_tax_class( 'Reduced rate' );
		foreach ( array( 'MT' => '18', 'IT' => '22' ) as $country => $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country' => $country,
					'tax_rate'         => $rate,
					'tax_rate_name'    => 'VAT ' . $country,
					'tax_rate_class'   => '',
				)
			);
		}
		\WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'MT', 'tax_rate' => '5', 'tax_rate_name' => 'VAT reduced', 'tax_rate_class' => 'reduced-rate' ) );

		$standard = $this->assertOk( $this->run_ability( 'list-woo-tax-rates' ) );
		$this->assertSame( 2, $standard['total'] );
		$this->assertSame( 'standard', $standard['tax_class'] );
		$this->assertContains( 'reduced-rate', array_column( $standard['classes'], 'slug' ) );
		$this->assertContains( 'standard', array_column( $standard['classes'], 'slug' ) );

		$page2 = $this->assertOk( $this->run_ability( 'list-woo-tax-rates', array( 'limit' => 1, 'page' => 2 ) ) );
		$this->assertCount( 1, $page2['items'] );
		$this->assertArrayNotHasKey( 'classes', $page2 );

		$reduced = $this->assertOk( $this->run_ability( 'list-woo-tax-rates', array( 'tax_class' => 'reduced-rate' ) ) );
		$this->assertSame( array( 'VAT reduced' ), array_column( $reduced['items'], 'name' ) );
		$this->assertSame( '5.0000', $reduced['items'][0]['rate'] );
		$this->assertSame( 'site_switchboard_not_found', $this->run_ability( 'list-woo-tax-rates', array( 'tax_class' => 'unknown-class' ) )->get_error_code() );
	}

	public function test_gateways_expose_id_title_and_enabled_and_never_their_settings(): void {
		$secret = 'sk_' . 'live_' . 'FAKE' . str_repeat( 'x', 20 );
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = Fake_Secret_Gateway::class;
				return $gateways;
			}
		);
		update_option(
			'woocommerce_fakesecret_settings',
			array(
				'enabled'    => 'yes',
				'title'      => 'Pay by card',
				'api_key'    => $secret,
				'webhook'    => 'whsec_' . 'FAKE' . $secret,
				'testmode'   => 'no',
			)
		);
		WC()->payment_gateways()->init();

		$result = $this->assertOk( $this->run_ability( 'list-woo-payment-gateways', array( 'limit' => 100 ) ) );
		$mine   = array_values( array_filter( $result['items'], static fn( $row ) => 'fakesecret' === $row['id'] ) );
		$this->assertCount( 1, $mine );
		$this->assertSame( array( 'id' => 'fakesecret', 'title' => 'Pay by card', 'enabled' => true ), $mine[0] );
		foreach ( $result['items'] as $row ) {
			$this->assertSame( array( 'id', 'title', 'enabled' ), array_keys( $row ) );
		}
		$json = wp_json_encode( $result );
		$this->assertStringNotContainsString( $secret, $json );
		$this->assertStringNotContainsString( 'whsec_', $json );
		$this->assertStringNotContainsString( 'api_key', $json );
		$this->assertStringNotContainsString( 'description', $json );

		$all = wp_json_encode(
			array(
				$this->run_ability( 'get-woo-store-settings' ),
				$this->run_ability( 'list-woo-shipping-zones' ),
				$this->run_ability( 'list-woo-tax-rates' ),
			)
		);
		$this->assertStringNotContainsString( $secret, $all );
	}
}

class Fake_Secret_Gateway extends \WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = 'fakesecret';
		$this->method_title       = 'Fake secret gateway';
		$this->method_description = 'Test gateway that stores a fake API key.';
		$this->has_fields         = false;
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		$this->description = 'Charge ' . $this->get_option( 'api_key' );
		$this->enabled     = $this->get_option( 'enabled' );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled' => array( 'type' => 'checkbox' ),
			'title'   => array( 'type' => 'text' ),
			'api_key' => array( 'type' => 'password' ),
		);
	}
}
