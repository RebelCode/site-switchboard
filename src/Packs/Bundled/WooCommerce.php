<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class WooCommerce {

	private const PRODUCT_STATUSES = array( 'publish', 'draft', 'pending', 'private' );

	public const STOCK_DATA = array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount' );

	/**
	 * Product data that sales, reviews and other plugins move by themselves.
	 */
	private const MOVING_DATA = array( 'date_modified', 'total_sales', 'rating_counts', 'average_rating', 'review_count', 'meta_data' );

	private const PII = array(
		'billing_first_name',
		'billing_last_name',
		'billing_company',
		'billing_email',
		'billing_phone',
		'billing_address_1',
		'billing_address_2',
		'billing_city',
		'billing_postcode',
		'shipping_first_name',
		'shipping_last_name',
		'shipping_company',
		'shipping_phone',
		'shipping_address_1',
		'shipping_address_2',
		'shipping_city',
		'shipping_postcode',
		'customer_ip_address',
		'customer_user_agent',
		'customer_email',
		'billing',
		'billing_address',
		'shipping_address',
		'customer_first_name',
		'customer_last_name',
		'customer_username',
		'email_restrictions',
	);

	/**
	 * @param array<string,mixed> $extra
	 * @return array<string,array<string,mixed>>
	 */
	private static function list_props( array $extra ): array {
		$base = Support::list_props();
		unset( $base['fields'] );
		return array_merge( $base, $extra );
	}

	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' ) && function_exists( 'wc_get_order' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$product_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$order_id   = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		return array(
			'api_version' => 1,
			'label'       => __( 'WooCommerce', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'Products and variations, stock and prices, orders and refunds, customers, coupons, sales reports and store settings. Products, variations, prices, stock, order status, order notes and coupons can be changed; refunds always wait for the site owner\'s approval. Nothing is deleted.', 'site-switchboard' ),
			'requires'    => array(
				'plugin' => array( 'woocommerce/woocommerce.php' ),
				'name'   => 'WooCommerce',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'commerce' ),
			'pii'         => self::PII,
			'skills'      => array(
				WooCommerceWrites::skill(),
				__( 'Read a product with get-woo-product and pass its version as expected when you change its price, stock or status, so a change made by a person in the meantime is not overwritten. Prices are strings in the store currency. Variable products carry prices and stock on their variations: list them with list-woo-products and parent_id. Orders can be read and given notes; a note marked customer_note is emailed to the customer, so it waits for approval. Everything else here only reads: variations, categories and attributes, customers (personal data), coupons, order refunds, get-woo-sales-report (a bounded range, at most 366 days) and the store settings, shipping zone, tax rate and payment gateway tools. Gateway settings are never returned.', 'site-switchboard' ),
			),
			'restore'     => array(
				'woo_product' => array(
					'restore'  => array( __CLASS__, 'restore_product' ),
					'snapshot' => static function ( string $id ) {
						return self::product_snapshot( (int) $id );
					},
				),
				'woo_order'   => array(
					'restore'  => array( __CLASS__, 'restore_order' ),
					'snapshot' => static function ( string $id ) {
						return self::order_snapshot( (int) $id );
					},
				),
				WooCommerceBulk::BATCH_TYPE => array(
					'restore'  => array( WooCommerceBulk::class, 'restore_batch' ),
					'snapshot' => array( WooCommerceBulk::class, 'batch_snapshot' ),
				),
				'woo_coupon'  => array(
					'restore'  => array( WooCommerceWrites::class, 'restore_coupon' ),
					'snapshot' => static function ( string $id ) {
						return WooCommerceWrites::coupon_snapshot( (int) $id );
					},
				),
			),
			'abilities'   => array_merge(
				array(
					'list-woo-products'         => array(
						'label'       => __( 'List WooCommerce products', 'site-switchboard' ),
						'description' => __( 'List products with price, stock and status. Filter by status, stock_status, a search term, SKU or category slug. Pass parent_id to list the variations of a variable product.', 'site-switchboard' ),
						'input'       => self::list_props(
							array(
								'status'       => array(
									'type' => 'string',
									'enum' => self::PRODUCT_STATUSES,
								),
								'stock_status' => array(
									'type' => 'string',
									'enum' => array( 'instock', 'outofstock', 'onbackorder' ),
								),
								'search'       => array( 'type' => 'string' ),
								'sku'          => array( 'type' => 'string' ),
								'category'     => array(
									'type'        => 'string',
									'description' => __( 'Product category slug.', 'site-switchboard' ),
								),
								'parent_id'    => $product_id,
							)
						),
						'execute'     => array( __CLASS__, 'list_products' ),
						'permission'  => array( __CLASS__, 'can_list_products' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'get-woo-product'           => array(
						'label'       => __( 'Get a WooCommerce product', 'site-switchboard' ),
						'description' => __( 'One product or variation with its prices, stock, status and a version to pass as expected when changing it.', 'site-switchboard' ),
						'input'       => array( 'product_id' => $product_id ),
						'required'    => array( 'product_id' ),
						'execute'     => array( __CLASS__, 'get_product' ),
						'permission'  => array( __CLASS__, 'can_edit_product' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'update-woo-product-price'  => array(
						'label'       => __( 'Update a WooCommerce product price', 'site-switchboard' ),
						'description' => __( 'Set the regular price and, or, the sale price of a simple product or a variation. Prices are decimal strings in the store currency; an empty sale_price ends the sale. Variable products take their prices on their variations. Changing the price of a live product waits for the site owner\'s approval. Pass expected (the version from get-woo-product) to refuse the change if the product changed since you read it; stock sold in between does not count. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
						'input'       => array(
							'product_id'    => $product_id,
							'regular_price' => array( 'type' => 'string' ),
							'sale_price'    => array( 'type' => 'string' ),
						),
						'required'    => array( 'product_id' ),
						'write'       => array( __CLASS__, 'plan_price' ),
						'preview'     => array( WooCommerceWrites::class, 'preview_field' ),
						'state_version' => array( WooCommerceWrites::class, 'product_state' ),
						'permission'  => array( __CLASS__, 'can_edit_product' ),
						'risk'        => 'write',
						'object_type' => 'woo_product',
						'idempotent'  => true,
						'versioned'   => true,
					),
					'update-woo-product-stock'  => array(
						'label'       => __( 'Update WooCommerce product stock', 'site-switchboard' ),
						'description' => __( 'Set the stock of a product or variation: manage_stock and stock_quantity when WooCommerce tracks the quantity, or stock_status when it does not. While stock is tracked the status follows the quantity. Changing the stock of a live product waits for the site owner\'s approval. Pass expected (the version from get-woo-product) to refuse the change if the product changed since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
						'input'       => array(
							'product_id'     => $product_id,
							'manage_stock'   => array( 'type' => 'boolean' ),
							'stock_quantity' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'stock_status'   => array(
								'type' => 'string',
								'enum' => array( 'instock', 'outofstock', 'onbackorder' ),
							),
							'backorders'     => array(
								'type' => 'string',
								'enum' => array( 'no', 'notify', 'yes' ),
							),
						),
						'required'    => array( 'product_id' ),
						'write'       => array( __CLASS__, 'plan_stock' ),
						'preview'     => array( WooCommerceWrites::class, 'preview_field' ),
						'state_version' => array( WooCommerceWrites::class, 'product_state' ),
						'permission'  => array( __CLASS__, 'can_edit_product' ),
						'risk'        => 'write',
						'object_type' => 'woo_product',
						'idempotent'  => true,
						'versioned'   => true,
					),
					'update-woo-product-status' => array(
						'label'       => __( 'Update a WooCommerce product status', 'site-switchboard' ),
						'description' => __( 'Publish a product, move it back to draft or pending, or make it private. Publishing or unpublishing changes what shoppers see, so it can wait for the site owner\'s approval. Pass expected (the version from get-woo-product) to refuse the change if the product changed since you read it; stock sold in between counts only if shoppers can\'t buy the product now. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
						'input'       => array(
							'product_id' => $product_id,
							'status'     => array(
								'type' => 'string',
								'enum' => self::PRODUCT_STATUSES,
							),
						),
						'required'    => array( 'product_id', 'status' ),
						'write'       => array( __CLASS__, 'plan_status' ),
						'preview'     => array( WooCommerceWrites::class, 'preview_field' ),
						'state_version' => array( WooCommerceWrites::class, 'product_state' ),
						'permission'  => array( __CLASS__, 'can_edit_product' ),
						'risk'        => 'write',
						'object_type' => 'woo_product',
						'idempotent'  => true,
						'versioned'   => true,
					),
					'list-woo-orders'           => array(
						'label'       => __( 'List WooCommerce orders', 'site-switchboard' ),
						'description' => __( 'List orders, newest first, with status, total and date. Filter by status (without the wc- prefix) or customer_id.', 'site-switchboard' ),
						'input'       => self::list_props(
							array(
								'status'      => array( 'type' => 'string' ),
								'customer_id' => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							)
						),
						'execute'     => array( __CLASS__, 'list_orders' ),
						'permission'  => array( __CLASS__, 'can_use_orders' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'get-woo-order'             => array(
						'label'       => __( 'Get a WooCommerce order', 'site-switchboard' ),
						'description' => __( 'One order with its items, totals, billing contact and notes, and a version to pass as expected when adding a note.', 'site-switchboard' ),
						'input'       => array( 'order_id' => $order_id ),
						'required'    => array( 'order_id' ),
						'execute'     => array( __CLASS__, 'get_order' ),
						'permission'  => array( __CLASS__, 'can_use_orders' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'add-woo-order-note'        => array(
						'label'       => __( 'Add a WooCommerce order note', 'site-switchboard' ),
						'description' => __( 'Add a private note to an order. With customer_note set to true the note is emailed to the customer, so that waits for the site owner\'s approval. Pass expected (the version from get-woo-order) to refuse the note if the order changed since you read it. The note is recorded and the site owner can undo it.', 'site-switchboard' ),
						'input'       => array(
							'order_id'      => $order_id,
							'note'          => array(
								'type'      => 'string',
								'minLength' => 1,
								'maxLength' => 2000,
							),
							'customer_note' => array( 'type' => 'boolean' ),
						),
						'required'    => array( 'order_id', 'note' ),
						'write'       => array( __CLASS__, 'plan_order_note' ),
						'state_version' => array( __CLASS__, 'note_state' ),
						'permission'  => array( __CLASS__, 'can_use_orders' ),
						'risk'        => 'write',
						'object_type' => 'woo_order',
						'versioned'   => true,
					),
				),
				WooCommerceReads::abilities(),
				WooCommerceStuck::abilities(),
				WooCommerceWrites::abilities(),
				WooCommerceBulk::abilities()
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_list_products( $input = null ): bool {
		return current_user_can( 'edit_products' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit_product( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['product_id'] ?? 0 );
		return $id > 0 ? current_user_can( 'edit_post', $id ) : current_user_can( 'edit_products' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_use_orders( $input = null ): bool {
		return current_user_can( 'edit_shop_orders' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit_order( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['order_id'] ?? 0 );
		if ( $id <= 0 || null === self::order( $id ) ) {
			return wc_rest_check_post_permissions( 'shop_order', 'read' );
		}
		return wc_rest_check_post_permissions( 'shop_order', 'edit', $id );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_refund_order( $input = null ): bool {
		return self::can_edit_order( $input ) && wc_rest_check_post_permissions( 'shop_order_refund', 'create' );
	}

	/**
	 * @return \WC_Product|null
	 */
	public static function product( int $id ) {
		$product = $id > 0 ? wc_get_product( $id ) : false;
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * @return \WC_Order|null
	 */
	public static function order( int $id ) {
		$order = $id > 0 ? wc_get_order( $id ) : false;
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function product_snapshot( int $id ): ?array {
		$product = self::product( $id );
		if ( null === $product ) {
			return null;
		}
		$manage = $product->get_manage_stock( 'edit' );
		$from   = $product->get_date_on_sale_from( 'edit' );
		$to     = $product->get_date_on_sale_to( 'edit' );
		return array(
			'name'              => (string) $product->get_name( 'edit' ),
			'description'       => (string) $product->get_description( 'edit' ),
			'short_description' => (string) $product->get_short_description( 'edit' ),
			'sku'               => (string) $product->get_sku( 'edit' ),
			'regular_price'     => (string) $product->get_regular_price( 'edit' ),
			'sale_price'        => (string) $product->get_sale_price( 'edit' ),
			'sale_from'         => $from ? $from->date( 'c' ) : '',
			'sale_to'           => $to ? $to->date( 'c' ) : '',
			'manage_stock'      => is_bool( $manage ) ? $manage : (string) $manage,
			'stock_quantity'    => $product->get_stock_quantity( 'edit' ),
			'stock_status'      => (string) $product->get_stock_status( 'edit' ),
			'backorders'        => (string) $product->get_backorders( 'edit' ),
			'status'            => (string) $product->get_status( 'edit' ),
			'category_ids'      => self::sorted_ids( $product->get_category_ids( 'edit' ) ),
			'tag_ids'           => self::sorted_ids( $product->get_tag_ids( 'edit' ) ),
			'image_id'          => (int) $product->get_image_id( 'edit' ),
			'gallery_ids'       => array_values( array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) ),
		);
	}

	/**
	 * @param mixed $ids
	 * @return array<int,int>
	 */
	public static function sorted_ids( $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Everything WooCommerce keeps about the product itself, without stock.
	 *
	 * @return array<string,mixed>
	 */
	public static function product_details( \WC_Product $product ): array {
		$data = array_diff_key( $product->get_data(), array_flip( array_merge( self::MOVING_DATA, self::STOCK_DATA ) ) );
		return self::plain( array( 'type' => $product->get_type() ) + $data );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function product_stock( \WC_Product $product ): array {
		return array_intersect_key( $product->get_data(), array_flip( self::STOCK_DATA ) );
	}

	/**
	 * What tells an approver which product a request is about. WooCommerce
	 * leaves the attributes out of some variation names, and a shared term can
	 * be renamed while its slug stays.
	 *
	 * @return array<string,mixed>
	 */
	public static function product_identity( \WC_Product $product ): array {
		$identity = array( 'name' => (string) $product->get_name( 'edit' ) );
		if ( $product->is_type( 'variation' ) ) {
			$parent                 = self::product( (int) $product->get_parent_id( 'edit' ) );
			$identity['attributes'] = $product->get_attributes( 'edit' );
			$identity['options']    = wc_get_formatted_variation( $product, true );
			$identity['parent']     = null === $parent ? '' : (string) $parent->get_name( 'edit' );
		}
		return $identity;
	}

	/**
	 * A product with everything its page is made of: the variations of a
	 * variable product, whatever their status, and the products of a group.
	 *
	 * @return array<int,\WC_Product> By ID.
	 */
	public static function product_family( \WC_Product $product ): array {
		$family = array( $product->get_id() => $product );
		$queue  = self::children_of( $product );
		while ( $queue ) {
			$id    = (int) array_shift( $queue );
			$child = isset( $family[ $id ] ) ? null : self::product( $id );
			if ( null !== $child ) {
				$family[ $id ] = $child;
				$queue         = array_merge( $queue, self::children_of( $child ) );
			}
		}
		ksort( $family );
		return $family;
	}

	/**
	 * @return array<int,int>
	 */
	private static function children_of( \WC_Product $product ): array {
		global $wpdb;
		$ids = array();
		if ( $product instanceof \WC_Product_Grouped ) {
			$ids = self::sorted_ids( $product->get_children( 'edit' ) );
		} elseif ( $product instanceof \WC_Product_Variable ) {
			// WooCommerce's own list leaves out drafts and is cached.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = self::sorted_ids( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation'", $product->get_id() ) ) );
		}
		if ( $ids ) {
			_prime_post_caches( $ids );
		}
		return $ids;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function plain( $value ) {
		if ( $value instanceof \WC_DateTime ) {
			return (string) $value->getTimestamp();
		}
		if ( is_object( $value ) && is_callable( array( $value, 'get_data' ) ) ) {
			$value = $value->get_data();
		}
		return is_array( $value ) ? array_map( array( __CLASS__, 'plain' ), $value ) : $value;
	}

	/**
	 * Two hashes, details then stock, so a sale doesn't make a version stale
	 * for a call that leaves stock alone.
	 */
	public static function product_version( int $id ): string {
		$product = self::product( $id );
		if ( null === $product ) {
			return '';
		}
		$details = self::product_details( $product );
		if ( $product instanceof \WC_Product_Variable || $product instanceof \WC_Product_Grouped ) {
			// WooCommerce works this price out from the products in stock below it.
			unset( $details['price'] );
			$details['children'] = self::sorted_ids( $product->get_children() );
		}
		return Write::hash( $details ) . '.' . Write::hash( self::product_stock( $product ) );
	}

	/**
	 * Whether shoppers can buy it now, so its stock moves by itself. A
	 * variation also needs its product to be published.
	 */
	public static function can_be_bought_now( \WC_Product $product ): bool {
		$parent = $product->is_type( 'variation' ) ? self::product( (int) $product->get_parent_id( 'edit' ) ) : $product;
		return null !== $parent && 'publish' === $product->get_status( 'edit' ) && 'publish' === $parent->get_status( 'edit' );
	}

	/**
	 * Whether the version an agent read still holds for its call. Stock counts
	 * for a call that changes it, and for a status change of a product that
	 * can't be bought now.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function version_holds( int $id, array $input, string $expected ): bool {
		if ( 1 !== preg_match( '/^[a-f0-9]{16}\.[a-f0-9]{16}$/D', $expected ) ) {
			return false;
		}
		$now = self::product_version( $id );
		$product = self::product( $id );
		$stock   = array_intersect_key( $input, array_flip( self::STOCK_DATA ) ) || ( array_key_exists( 'status', $input ) && ! ( $product && self::can_be_bought_now( $product ) ) );
		if ( $stock ) {
			return hash_equals( $now, $expected );
		}
		return hash_equals( substr( $now, 0, 16 ), substr( $expected, 0, 16 ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function order_snapshot( int $id ): ?array {
		$order = self::order( $id );
		if ( null === $order ) {
			return null;
		}
		return array(
			'status'   => (string) $order->get_status( 'edit' ),
			'note_ids' => self::note_ids( $id ),
		);
	}

	public static function order_version( int $id ): string {
		$order    = self::order( $id );
		$modified = $order && $order->get_date_modified( 'edit' ) ? $order->get_date_modified( 'edit' )->getTimestamp() : 0;
		return Write::hash( array( $modified, $order ? $order->get_status( 'edit' ) : '', $order ? (string) $order->get_total( 'edit' ) : '', self::note_ids( $id ) ) );
	}

	/**
	 * @return array<int,int>
	 */
	public static function note_ids( int $order_id ): array {
		$ids = array();
		foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			$ids[] = (int) $note->id;
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * @param mixed $before
	 */
	public static function restore_product( string $object_id, $before ): bool {
		$product = self::product( (int) $object_id );
		if ( null === $product ) {
			return false;
		}
		if ( null === $before ) {
			return EMPTY_TRASH_DAYS ? false !== $product->delete( false ) : Journal::refuse( Journal::ERROR_TRASH_OFF );
		}
		if ( ! is_array( $before ) ) {
			return false;
		}
		try {
			self::apply_snapshot( $product, $before );
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			return false;
		}
		return true;
	}

	/**
	 * Puts back the fields a snapshot holds and leaves the others as they are.
	 *
	 * @param array<string,mixed> $before
	 */
	private static function apply_snapshot( \WC_Product $product, array $before ): void {
		$text = array(
			'name'              => 'set_name',
			'description'       => 'set_description',
			'short_description' => 'set_short_description',
		);
		foreach ( $text as $key => $setter ) {
			if ( array_key_exists( $key, $before ) ) {
				$product->$setter( wp_slash( (string) $before[ $key ] ) );
			}
		}
		if ( array_key_exists( 'sku', $before ) ) {
			$product->set_sku( (string) $before['sku'] );
		}
		foreach ( array( 'regular_price' => 'set_regular_price', 'sale_price' => 'set_sale_price', 'backorders' => 'set_backorders', 'stock_status' => 'set_stock_status', 'status' => 'set_status' ) as $key => $setter ) {
			if ( array_key_exists( $key, $before ) ) {
				$product->$setter( (string) $before[ $key ] );
			}
		}
		if ( array_key_exists( 'manage_stock', $before ) ) {
			$product->set_manage_stock( $before['manage_stock'] );
		}
		if ( array_key_exists( 'stock_quantity', $before ) ) {
			$product->set_stock_quantity( null === $before['stock_quantity'] ? '' : $before['stock_quantity'] );
		}
		foreach ( array( 'sale_from' => 'set_date_on_sale_from', 'sale_to' => 'set_date_on_sale_to' ) as $key => $setter ) {
			if ( array_key_exists( $key, $before ) ) {
				$product->$setter( '' === (string) $before[ $key ] ? null : (string) $before[ $key ] );
			}
		}
		if ( array_key_exists( 'category_ids', $before ) ) {
			$product->set_category_ids( (array) $before['category_ids'] );
		}
		if ( array_key_exists( 'tag_ids', $before ) ) {
			$product->set_tag_ids( (array) $before['tag_ids'] );
		}
		if ( array_key_exists( 'image_id', $before ) ) {
			$product->set_image_id( (int) $before['image_id'] > 0 ? (int) $before['image_id'] : '' );
		}
		if ( array_key_exists( 'gallery_ids', $before ) ) {
			$product->set_gallery_image_ids( (array) $before['gallery_ids'] );
		}
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function restore_order( string $object_id, $before, $after ): bool {
		$order = self::order( (int) $object_id );
		if ( null === $order || ! is_array( $before ) || ! is_array( $after ) ) {
			return false;
		}
		if ( array_key_exists( 'note_ids', $before ) ) {
			$added = array_diff( array_map( 'intval', (array) ( $after['note_ids'] ?? array() ) ), array_map( 'intval', (array) $before['note_ids'] ) );
			foreach ( $added as $note_id ) {
				wc_delete_order_note( $note_id );
			}
		}
		if ( array_key_exists( 'status', $before ) && (string) $before['status'] !== $order->get_status( 'edit' ) ) {
			return self::restore_status( $order, (string) $before['status'] );
		}
		return true;
	}

	private static function restore_status( \WC_Order $order, string $status ): bool {
		$silence = static function () {
			return '__return_false';
		};
		$direct  = '__return_false';
		add_filter( 'woocommerce_mail_callback', $silence, PHP_INT_MAX );
		add_filter( 'woocommerce_defer_transactional_emails', $direct, PHP_INT_MAX );
		$done = $order->update_status( $status, __( 'Status restored by an undo in Site Switchboard.', 'site-switchboard' ), true );
		remove_filter( 'woocommerce_mail_callback', $silence, PHP_INT_MAX );
		remove_filter( 'woocommerce_defer_transactional_emails', $direct, PHP_INT_MAX );
		return $done;
	}

	public static function is_plain_decimal( string $value ): bool {
		return 1 === preg_match( '/^\d+(\.\d+)?$/', $value );
	}

	/**
	 * @param mixed $price
	 * @return string|\WP_Error
	 */
	private static function price( $price, string $name, bool $allow_empty ) {
		$price = trim( (string) $price );
		if ( '' === $price && $allow_empty ) {
			return '';
		}
		if ( ! self::is_plain_decimal( $price ) ) {
			/* translators: %s: field name */
			return Support::error( 'bad_price', sprintf( __( '%s must be a non-negative number such as 19.99.', 'site-switchboard' ), $name ) );
		}
		return (string) wc_format_decimal( $price );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function product_plan( array $input, callable $mutate, bool $destructive ) {
		$id = (int) ( $input['product_id'] ?? $input['variation_id'] ?? 0 );
		return array(
			'id'          => (string) $id,
			'destructive' => $destructive,
			'snapshot'    => static function () use ( $id ) {
				return self::product_snapshot( $id );
			},
			'version'     => static function () use ( $id ) {
				return self::product_version( $id );
			},
			'holds'       => static function ( string $expected ) use ( $id, $input ): bool {
				return self::version_holds( $id, $input, $expected );
			},
			'current'     => static function () use ( $id ) {
				return self::product_row( self::product( $id ), true );
			},
			'mutate'      => static function () use ( $id, $mutate ) {
				$product = self::product( $id );
				$result  = $product ? $mutate( $product ) : Support::not_found( 'product' );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				try {
					$product->save();
				} catch ( \WC_Data_Exception $e ) {
					return Support::error( 'woo_rejected', $e->getMessage() );
				}
				return self::product_row( self::product( $id ), true );
			},
		);
	}

	public static function is_live( \WC_Product $product ): bool {
		return in_array( $product->get_status( 'edit' ), Posts::PUBLISHING, true );
	}

	/**
	 * Checks a price change and returns what applies it, or the error.
	 *
	 * @param array<string,mixed> $input
	 * @return callable|\WP_Error
	 */
	public static function price_setter( \WC_Product $product, array $input ) {
		if ( ! array_key_exists( 'regular_price', $input ) && ! array_key_exists( 'sale_price', $input ) ) {
			return Support::error( 'nothing_to_change', __( 'Pass regular_price or sale_price.', 'site-switchboard' ) );
		}
		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			return Support::error( 'price_on_variations', __( 'This product takes its price from its variations or children. Change the price on those.', 'site-switchboard' ), 409 );
		}

		$regular = $product->get_regular_price( 'edit' );
		$sale    = $product->get_sale_price( 'edit' );
		if ( array_key_exists( 'regular_price', $input ) ) {
			$regular = self::price( $input['regular_price'], 'regular_price', false );
			if ( is_wp_error( $regular ) ) {
				return $regular;
			}
		}
		if ( array_key_exists( 'sale_price', $input ) ) {
			$sale = self::price( $input['sale_price'], 'sale_price', true );
			if ( is_wp_error( $sale ) ) {
				return $sale;
			}
		}
		if ( '' !== (string) $sale && (float) $sale >= (float) $regular ) {
			return Support::error( 'bad_price', __( 'The sale price must be lower than the regular price.', 'site-switchboard' ) );
		}

		return static function ( \WC_Product $product ) use ( $input, $regular, $sale ): void {
			if ( array_key_exists( 'regular_price', $input ) ) {
				$product->set_regular_price( (string) $regular );
			}
			if ( array_key_exists( 'sale_price', $input ) ) {
				$product->set_sale_price( (string) $sale );
			}
		};
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_price( $input = null ) {
		$input   = Support::arr( $input );
		$product = self::product( (int) ( $input['product_id'] ?? 0 ) );
		if ( null === $product ) {
			return Support::not_found( 'product' );
		}
		$setter = self::price_setter( $product, $input );
		if ( is_wp_error( $setter ) ) {
			return $setter;
		}

		return self::product_plan(
			$input,
			static function ( \WC_Product $product ) use ( $setter ) {
				$setter( $product );
				return true;
			},
			self::is_live( $product )
		);
	}

	/**
	 * Checks a stock change and returns what applies it, or the error.
	 *
	 * @param array<string,mixed> $input
	 * @return callable|\WP_Error
	 */
	public static function stock_setter( \WC_Product $product, array $input ) {
		$keys = array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders' );
		if ( ! array_intersect( $keys, array_keys( $input ) ) ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one stock field.', 'site-switchboard' ) );
		}
		if ( 'parent' === $product->get_manage_stock( 'edit' ) ) {
			return Support::error( 'stock_on_parent', __( 'This variation takes its stock from its parent product. Change the parent.', 'site-switchboard' ), 409 );
		}

		$managed = array_key_exists( 'manage_stock', $input ) ? (bool) $input['manage_stock'] : (bool) $product->get_manage_stock( 'edit' );
		if ( $managed && array_key_exists( 'stock_status', $input ) ) {
			return Support::error( 'stock_status_derived', __( 'While stock is tracked, the stock status follows the quantity. Set stock_quantity instead, or turn manage_stock off.', 'site-switchboard' ) );
		}
		if ( ! $managed && ( array_key_exists( 'stock_quantity', $input ) || array_key_exists( 'backorders', $input ) ) ) {
			return Support::error( 'stock_not_tracked', __( 'Stock is not tracked for this product. Pass manage_stock as true to set a quantity or backorders.', 'site-switchboard' ) );
		}
		if ( $managed && ! array_key_exists( 'stock_quantity', $input ) && ! $product->get_manage_stock( 'edit' ) ) {
			return Support::error( 'stock_quantity_needed', __( 'Pass stock_quantity when turning stock tracking on.', 'site-switchboard' ) );
		}

		return static function ( \WC_Product $product ) use ( $input, $managed ): void {
			$product->set_manage_stock( $managed );
			if ( array_key_exists( 'stock_quantity', $input ) ) {
				$product->set_stock_quantity( (int) $input['stock_quantity'] );
			}
			if ( array_key_exists( 'backorders', $input ) ) {
				$product->set_backorders( (string) $input['backorders'] );
			}
			if ( array_key_exists( 'stock_status', $input ) ) {
				$product->set_stock_status( (string) $input['stock_status'] );
			}
		};
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_stock( $input = null ) {
		$input   = Support::arr( $input );
		$product = self::product( (int) ( $input['product_id'] ?? 0 ) );
		if ( null === $product ) {
			return Support::not_found( 'product' );
		}
		$setter = self::stock_setter( $product, $input );
		if ( is_wp_error( $setter ) ) {
			return $setter;
		}

		return self::product_plan(
			$input,
			static function ( \WC_Product $product ) use ( $setter ) {
				$setter( $product );
				return true;
			},
			self::is_live( $product )
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_status( $input = null ) {
		$input   = Support::arr( $input );
		$product = self::product( (int) ( $input['product_id'] ?? 0 ) );
		if ( null === $product ) {
			return Support::not_found( 'product' );
		}
		$status = (string) ( $input['status'] ?? '' );
		if ( ! in_array( $status, self::PRODUCT_STATUSES, true ) ) {
			return Support::error( 'bad_value', __( 'status must be publish, draft, pending or private.', 'site-switchboard' ) );
		}

		return self::product_plan(
			$input,
			static function ( \WC_Product $product ) use ( $status ) {
				$product->set_status( $status );
				return true;
			},
			self::is_live( $product ) || in_array( $status, Posts::PUBLISHING, true )
		);
	}

	/**
	 * What an approval of an order note is bound to: the order's status and
	 * money, and who gets the email.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function note_state( array $input ): string {
		$order = self::order( (int) ( $input['order_id'] ?? 0 ) );
		return null === $order ? '' : WooCommerceWrites::order_state( $input ) . '|' . $order->get_billing_email( 'edit' );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_order_note( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['order_id'] ?? 0 );
		if ( null === self::order( $id ) ) {
			return Support::not_found( 'order' );
		}
		$note = trim( wp_kses_post( (string) ( $input['note'] ?? '' ) ) );
		if ( '' === $note ) {
			return Support::error( 'bad_value', __( 'The note is empty.', 'site-switchboard' ) );
		}
		$customer = ! empty( $input['customer_note'] );

		return array(
			'id'          => (string) $id,
			'destructive' => $customer,
			'always_approve' => $customer,
			'snapshot'    => static function () use ( $id ) {
				return self::order_snapshot( $id );
			},
			'version'     => static function () use ( $id ) {
				return self::order_version( $id );
			},
			'current'     => static function () use ( $id ) {
				return self::order_row( self::order( $id ) );
			},
			'mutate'      => static function () use ( $id, $note, $customer ) {
				$order   = self::order( $id );
				$note_id = $order ? $order->add_order_note( $note, $customer ? 1 : 0, true ) : 0;
				if ( ! $note_id ) {
					return Support::error( 'note_failed', __( 'WooCommerce did not save the note.', 'site-switchboard' ), 500 );
				}
				return array(
					'order_id' => $id,
					'note_id'  => (int) $note_id,
				);
			},
		);
	}

	/**
	 * @param \WC_Product|null $product
	 * @return array<string,mixed>
	 */
	public static function product_row( $product, bool $detail = false ): array {
		if ( ! $product instanceof \WC_Product ) {
			return array();
		}
		$id  = $product->get_id();
		$row = array(
			'id'             => $id,
			'type'           => $product->get_type(),
			'name'           => Support::text( $product->get_name( 'edit' ) ),
			'sku'            => (string) $product->get_sku( 'edit' ),
			'status'         => (string) $product->get_status( 'edit' ),
			'price'          => (string) $product->get_price( 'edit' ),
			'regular_price'  => (string) $product->get_regular_price( 'edit' ),
			'sale_price'     => (string) $product->get_sale_price( 'edit' ),
			'stock_status'   => (string) $product->get_stock_status( 'edit' ),
			'manage_stock'   => $product->get_manage_stock( 'edit' ),
			'stock_quantity' => $product->get_stock_quantity( 'edit' ),
		);
		if ( $detail ) {
			$row['backorders'] = (string) $product->get_backorders( 'edit' );
			$row['parent_id']  = (int) $product->get_parent_id();
			$row['url']        = (string) get_permalink( $id );
			$row['version']    = self::product_version( $id );
			$snapshot          = (array) self::product_snapshot( $id );
			foreach ( array( 'description', 'short_description', 'sale_from', 'sale_to', 'category_ids', 'tag_ids', 'image_id' ) as $key ) {
				$row[ $key ] = $snapshot[ $key ] ?? null;
			}
			$row['gallery_image_ids'] = $snapshot['gallery_ids'] ?? array();
			if ( $product->is_type( 'variable' ) ) {
				$row['variation_ids'] = array_map( 'intval', $product->get_children() );
			}
		}
		return $row;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_products( $input = null ): array {
		$input         = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args          = array(
			'limit'    => $limit,
			'page'     => $page,
			'paginate' => true,
			'orderby'  => 'ID',
			'order'    => 'DESC',
			'status'   => isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : self::PRODUCT_STATUSES,
		);
		if ( ! empty( $input['parent_id'] ) ) {
			$args['parent'] = (int) $input['parent_id'];
			$args['type']   = 'variation';
		}
		if ( ! empty( $input['stock_status'] ) ) {
			$args['stock_status'] = sanitize_key( (string) $input['stock_status'] );
		}
		if ( ! empty( $input['sku'] ) ) {
			$args['sku'] = sanitize_text_field( (string) $input['sku'] );
		}
		if ( ! empty( $input['category'] ) ) {
			$args['category'] = array( sanitize_title( (string) $input['category'] ) );
		}
		if ( ! empty( $input['search'] ) ) {
			$ids             = \WC_Data_Store::load( 'product' )->search_products( sanitize_text_field( (string) $input['search'] ), '', true, true, 200 );
			$args['include'] = $ids ? array_map( 'intval', $ids ) : array( 0 );
		}

		$result = wc_get_products( $args );
		$items  = array_map(
			static function ( $product ) {
				return self::product_row( $product );
			},
			$result->products
		);
		return Support::page_result( $items, (int) $result->total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_product( $input = null ) {
		$product = self::product( (int) ( Support::arr( $input )['product_id'] ?? 0 ) );
		return $product ? self::product_row( $product, true ) : Support::not_found( 'product' );
	}

	/**
	 * @param \WC_Order|null $order
	 * @return array<string,mixed>
	 */
	public static function order_row( $order ): array {
		if ( ! $order instanceof \WC_Order ) {
			return array();
		}
		$created = $order->get_date_created( 'edit' );
		return array(
			'id'          => $order->get_id(),
			'number'      => (string) $order->get_order_number(),
			'status'      => (string) $order->get_status( 'edit' ),
			'total'       => (string) $order->get_total( 'edit' ),
			'currency'    => (string) $order->get_currency( 'edit' ),
			'created'     => $created ? $created->date( 'c' ) : '',
			'item_count'  => (int) $order->get_item_count(),
			'customer_id' => (int) $order->get_customer_id( 'edit' ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_orders( $input = null ): array {
		$input         = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args          = array(
			'limit'    => $limit,
			'paged'    => $page,
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( ! empty( $input['status'] ) ) {
			$args['status'] = sanitize_key( preg_replace( '/^wc-/', '', (string) $input['status'] ) );
		}
		if ( ! empty( $input['customer_id'] ) ) {
			$args['customer_id'] = (int) $input['customer_id'];
		}

		$result = wc_get_orders( $args );
		$items  = array_map(
			static function ( $order ) {
				return self::order_row( $order );
			},
			$result->orders
		);
		return Support::page_result( $items, (int) $result->total, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_order( $input = null ) {
		$order = self::order( (int) ( Support::arr( $input )['order_id'] ?? 0 ) );
		if ( null === $order ) {
			return Support::not_found( 'order' );
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'name'         => Support::text( (string) $item->get_name() ),
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'quantity'     => (int) $item->get_quantity(),
				'total'        => (string) $item->get_total(),
			);
		}
		$notes = array();
		foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
			$notes[] = array(
				'id'            => (int) $note->id,
				'note'          => Support::text( (string) $note->content ),
				'customer_note' => (bool) $note->customer_note,
				'added_by'      => (string) $note->added_by,
			);
		}
		$row = array_merge(
			self::order_row( $order ),
			array(
				'items'          => $items,
				'subtotal'       => (string) $order->get_subtotal(),
				'shipping_total' => (string) $order->get_shipping_total( 'edit' ),
				'tax_total'      => (string) $order->get_total_tax( 'edit' ),
				'payment_method' => (string) $order->get_payment_method_title( 'edit' ),
				'billing_name'   => trim( $order->get_billing_first_name( 'edit' ) . ' ' . $order->get_billing_last_name( 'edit' ) ),
				'billing_email'  => (string) $order->get_billing_email( 'edit' ),
				'notes'          => $notes,
				'version'        => self::order_version( $order->get_id() ),
			)
		);
		return Redact::personal( $row, array(), true );
	}
}
