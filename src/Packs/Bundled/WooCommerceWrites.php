<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\PostMeta;
use RebelCode\SiteSwitchboard\Abilities\PostPreview;
use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Seo;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Terms;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class WooCommerceWrites {

	private const PRODUCT_STATUSES = array( 'publish', 'draft', 'pending', 'private' );
	private const COUPON_STATUSES  = array( 'publish', 'draft' );
	private const COUPON_LISTS     = array( 'product_ids', 'excluded_product_ids', 'product_categories', 'excluded_product_categories' );
	private const COUPON_LIVE      = array( 'publish', 'private', 'future' );
	private const COUPON_ON_SALE   = array( 'publish', 'future' );
	private const DATE_PATTERN     = '^[0-9]{4}-[0-9]{2}-[0-9]{2}';

	/**
	 * What a shopper pays and can buy. Changing any of these on a live product
	 * or coupon waits for approval whatever the connection's published-edits
	 * setting says.
	 */
	private const PRODUCT_MONEY = array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'manage_stock', 'stock_quantity', 'stock_status', 'backorders' );
	private const COUPON_MONEY  = array( 'code', 'discount_type', 'amount', 'date_expires', 'usage_limit', 'usage_limit_per_user', 'free_shipping', 'product_ids', 'excluded_product_ids', 'product_categories', 'excluded_product_categories', 'email_restrictions' );
	private const COUPON_MOVING = array( 'date_modified', 'usage_count', 'used_by', 'meta_data' );
	private const PRICE_FIELDS  = array( 'regular_price', 'sale_price', 'sale_from', 'sale_to' );
	private const STOCK_FIELDS  = array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders' );
	private const PRODUCT_STATE = array(
		'name'              => 'name',
		'description'       => 'description',
		'short_description' => 'short_description',
		'sku'               => 'sku',
		'regular_price'     => 'regular_price',
		'sale_price'        => 'sale_price',
		'sale_from'         => 'date_on_sale_from',
		'sale_to'           => 'date_on_sale_to',
		'categories'        => 'category_ids',
		'tags'              => 'tag_ids',
		'image_id'          => 'image_id',
		'gallery'           => 'gallery_image_ids',
		'manage_stock'      => 'manage_stock',
		'stock_quantity'    => 'stock_quantity',
		'stock_status'      => 'stock_status',
		'backorders'        => 'backorders',
	);

	public static function skill(): string {
		return __( 'Changing products: update-woo-product edits name, descriptions, SKU, prices, sale dates, categories, tags and images (attachment IDs; categories, tags and gallery take add, remove or set, and a set that drops items needs confirm_replace). create-woo-product makes a simple draft; publishing it, or changing the price, sale dates or stock of a live product or variation, always waits for approval, and other edits to a live product wait when the connection asks for approval of published edits. update-woo-product-variation changes one variation. Orders and money: update-woo-order-status and create-woo-refund always wait for the site owner, whatever the session; a refund only records the refund in WooCommerce unless api_refund and confirm_api_refund are both true, and it cannot be undone. Coupons: create-woo-coupon starts as a draft; a published coupon is live to shoppers, so publishing it, or changing its code, discount, expiry, usage limits or restrictions while it is published, waits for approval. Many products at once: bulk-update-prices and bulk-update-stock first return a preview of every old and new value and a token; repeat the call with confirm true and that token to apply it, and show the user the preview before you do. find-stuck-orders lists orders that have sat in processing, on-hold or pending for days. Pass expected (the version from the read tool) on every single-product change. Nothing here deletes.', 'site-switchboard' );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities(): array {
		$id       = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$ids      = array(
			'type'  => 'array',
			'items' => $id,
		);
		$patch    = array(
			'type'       => 'object',
			'properties' => array(
				'add'    => $ids,
				'remove' => $ids,
				'set'    => $ids,
			),
		);
		$emails   = array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => __( 'Email addresses. Pass customer:ID to use a customer\'s address without reading it, or a masked address exactly as a read returned it to refer to that entry.', 'site-switchboard' ),
		);
		$mail_set = array(
			'type'       => 'object',
			'properties' => array(
				'add'    => $emails,
				'remove' => $emails,
				'set'    => $emails,
			),
		);
		$price    = array( 'type' => 'string' );
		$date     = array(
			'type'        => 'string',
			'description' => __( 'YYYY-MM-DD or a full date and time in the site timezone. Empty clears it.', 'site-switchboard' ),
		);
		$stock    = array(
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
		);
		$limit    = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$status   = array(
			'type' => 'string',
			'enum' => self::PRODUCT_STATUSES,
		);

		$coupon_fields = array(
			'discount_type'        => array(
				'type' => 'string',
				'enum' => array( 'percent', 'fixed_cart', 'fixed_product' ),
			),
			'amount'               => $price,
			'expires'              => $date,
			'usage_limit'          => $limit,
			'usage_limit_per_user' => $limit,
		);

		$create_product = array(
			'name'              => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'description'       => array( 'type' => 'string' ),
			'short_description' => array( 'type' => 'string' ),
			'sku'               => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'regular_price'     => $price,
			'sale_price'        => $price,
			'category_ids'      => $ids,
			'tag_ids'           => $ids,
			'image_id'          => $id,
			'status'            => $status,
		);

		return array(
			'update-woo-product'           => array(
				'label'       => __( 'Update a WooCommerce product', 'site-switchboard' ),
				'description' => __( 'Change a product\'s name, description, short_description, sku, regular_price, sale_price, sale_from, sale_to, categories, tags (term IDs), image_id (attachment ID, 0 removes the image), gallery (attachment IDs) and status. categories, tags and gallery take {add, remove, set}; a set that drops items needs confirm_replace. Pass only what changes. Changing the price or sale dates of a live product, publishing or unpublishing it, and a set that drops items wait for the site owner\'s approval; other edits to a live product wait when the connection asks for approval of published edits. Pass expected (the version from get-woo-product) to refuse the change if the product changed since you read it; stock sold in between counts only when you change the status of a product shoppers can\'t buy now. The change is recorded and the site owner can undo it, field by field.', 'site-switchboard' ),
				'input'       => array(
					'product_id'        => $id,
					'name'              => $create_product['name'],
					'description'       => $create_product['description'],
					'short_description' => $create_product['short_description'],
					'sku'               => $create_product['sku'],
					'regular_price'     => $price,
					'sale_price'        => $price,
					'sale_from'         => $date,
					'sale_to'           => $date,
					'categories'        => $patch,
					'tags'              => $patch,
					'image_id'          => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'gallery'           => $patch,
					'status'            => $status,
					'confirm_replace'   => Write::confirm_replace_schema(),
				),
				'required'    => array( 'product_id' ),
				'write'       => array( __CLASS__, 'plan_update' ),
				'state_version' => array( __CLASS__, 'product_state' ),
				'preview'     => array( __CLASS__, 'preview_product' ),
				'permission'  => array( __CLASS__, 'can_update_product' ),
				'risk'        => 'write',
				'object_type' => 'woo_product',
				'idempotent'  => true,
				'versioned'   => true,
			),
			'create-woo-product'           => array(
				'label'        => __( 'Create a WooCommerce product', 'site-switchboard' ),
				'description'  => __( 'Create a simple product. It starts as a draft; publishing it waits for the site owner\'s approval. Prices are decimal strings in the store currency. Stock is set afterwards with update-woo-product-stock. The change is recorded and undoing it moves the product to the trash.', 'site-switchboard' ),
				'input'        => $create_product,
				'required'     => array( 'name' ),
				'execute'      => array( __CLASS__, 'create_product' ),
				'permission'   => array( __CLASS__, 'can_create_product' ),
				'risk'         => 'write',
				'object_type'  => 'woo_product',
				'self_guarded' => true,
			),
			'update-woo-product-variation' => array(
				'label'       => __( 'Update a WooCommerce product variation', 'site-switchboard' ),
				'description' => __( 'Change one variation: regular_price, sale_price, manage_stock, stock_quantity, stock_status, backorders, sku and status (private disables it). Prices are decimal strings; an empty sale_price ends the sale. Changing the price, stock or status of a variation of a live product waits for the site owner\'s approval; its SKU waits when the connection asks for approval of published edits. Pass expected (the version from get-woo-product, which takes variation IDs too) to refuse the change if the variation changed since you read it; stock sold in between counts only when you change stock, or the status of a variation shoppers can\'t buy now. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
				'input'       => array_merge(
					array(
						'variation_id'  => $id,
						'regular_price' => $price,
						'sale_price'    => $price,
						'sku'           => $create_product['sku'],
						'status'        => array(
							'type' => 'string',
							'enum' => array( 'publish', 'private' ),
						),
					),
					$stock
				),
				'required'    => array( 'variation_id' ),
				'write'       => array( __CLASS__, 'plan_variation' ),
				'state_version' => array( __CLASS__, 'product_state' ),
				'preview'     => array( __CLASS__, 'preview_variation' ),
				'permission'  => array( __CLASS__, 'can_edit_variation' ),
				'risk'        => 'write',
				'object_type' => 'woo_product',
				'idempotent'  => true,
				'versioned'   => true,
			),
			'update-woo-order-status'      => array(
				'label'          => __( 'Update a WooCommerce order status', 'site-switchboard' ),
				'description'    => __( 'Move an order to another status, such as processing, completed, on-hold or cancelled (without the wc- prefix). WooCommerce sends its emails for the new status, so this always waits for the site owner\'s approval, in every approval mode. To refund, use create-woo-refund. Pass expected (the version from get-woo-order). The change is recorded. Undoing it puts the previous status back without sending WooCommerce emails; emails already sent cannot be recalled.', 'site-switchboard' ),
				'input'          => array(
					'order_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'status'   => array(
						'type'      => 'string',
						'minLength' => 1,
					),
				),
				'required'       => array( 'order_id', 'status' ),
				'write'          => array( __CLASS__, 'plan_order_status' ),
				'preview'        => array( __CLASS__, 'preview_order_status' ),
				'state_version'  => array( __CLASS__, 'order_state' ),
				'permission'     => array( WooCommerce::class, 'can_edit_order' ),
				'risk'           => 'write',
				'object_type'    => 'woo_order',
				'always_approve' => true,
				'idempotent'     => true,
				'versioned'      => true,
			),
			'create-woo-refund'            => array(
				'label'          => __( 'Create a WooCommerce refund', 'site-switchboard' ),
				'description'    => __( 'Refund part or all of an order\'s remaining refundable total (amount, a decimal string; reason is optional). Always waits for the site owner\'s approval, in every approval mode. The refund is recorded in WooCommerce only; to also send the money back through the payment gateway set api_refund and confirm_api_refund to true. Refunding the full remaining total sets the order to Refunded and WooCommerce emails the customer. A refund cannot be undone. It is recorded in the change history. Pass expected (the version from get-woo-order).', 'site-switchboard' ),
				'input'          => array(
					'order_id'           => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'amount'             => $price,
					'reason'             => array(
						'type'      => 'string',
						'maxLength' => 500,
					),
					'api_refund'         => array( 'type' => 'boolean' ),
					'confirm_api_refund' => array( 'type' => 'boolean' ),
				),
				'required'       => array( 'order_id', 'amount' ),
				'write'          => array( __CLASS__, 'plan_refund' ),
				'preview'        => array( __CLASS__, 'preview_refund' ),
				'state_version'  => array( __CLASS__, 'order_state' ),
				'permission'     => array( WooCommerce::class, 'can_refund_order' ),
				'risk'           => 'write',
				'object_type'    => 'woo_refund',
				'always_approve' => true,
				'versioned'      => true,
			),
			'create-woo-coupon'            => array(
				'label'        => __( 'Create a WooCommerce coupon', 'site-switchboard' ),
				'description'  => __( 'Create a coupon with a code, discount_type (percent, fixed_cart or fixed_product) and amount, and optionally expires, usage limits (0 means unlimited), product_ids, excluded_product_ids, product_categories, excluded_product_categories (term IDs) and email_restrictions (personal data). It starts as a draft; publishing it makes it usable by shoppers and waits for the site owner\'s approval. The change is recorded and undoing it moves the coupon to the trash.', 'site-switchboard' ),
				'input'        => array_merge(
					array(
						'code'   => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 100,
						),
						'status' => array(
							'type' => 'string',
							'enum' => self::COUPON_STATUSES,
						),
					),
					$coupon_fields,
					array(
						'product_ids'                 => $ids,
						'excluded_product_ids'        => $ids,
						'product_categories'          => $ids,
						'excluded_product_categories' => $ids,
						'email_restrictions'          => $emails,
					)
				),
				'required'     => array( 'code', 'discount_type', 'amount' ),
				'execute'      => array( __CLASS__, 'create_coupon' ),
				'preview'      => array( __CLASS__, 'preview_create_coupon' ),
				'permission'   => array( __CLASS__, 'can_create_coupon' ),
				'risk'         => 'write',
				'object_type'  => 'woo_coupon',
				'self_guarded' => true,
			),
			'update-woo-coupon'            => array(
				'label'       => __( 'Update a WooCommerce coupon', 'site-switchboard' ),
				'description' => __( 'Change a coupon\'s code, discount_type, amount, expires, usage limits, status (draft or publish) and its restrictions: product_ids, excluded_product_ids, product_categories, excluded_product_categories and email_restrictions (personal data), each {add, remove, set}. A set that drops items needs confirm_replace. Publishing or unpublishing a coupon, a set that drops items, and changing the discount_type, amount, expiry, usage limits or restrictions of a published coupon wait for the site owner\'s approval; changing only its code waits when the connection asks for approval of published edits. Pass expected (the version from get-woo-coupon). The change is recorded and the site owner can undo it, field by field.', 'site-switchboard' ),
				'input'       => array_merge(
					array(
						'coupon_id' => $id,
						'code'      => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 100,
						),
						'status'    => array(
							'type' => 'string',
							'enum' => self::COUPON_STATUSES,
						),
					),
					$coupon_fields,
					array(
						'product_ids'                 => $patch,
						'excluded_product_ids'        => $patch,
						'product_categories'          => $patch,
						'excluded_product_categories' => $patch,
						'email_restrictions'          => $mail_set,
						'confirm_replace'             => Write::confirm_replace_schema(),
					)
				),
				'required'    => array( 'coupon_id' ),
				'write'       => array( __CLASS__, 'plan_coupon' ),
				'state_version' => array( __CLASS__, 'coupon_state' ),
				'preview'     => array( __CLASS__, 'preview_update_coupon' ),
				'permission'  => array( __CLASS__, 'can_edit_coupon' ),
				'risk'        => 'write',
				'object_type' => 'woo_coupon',
				'idempotent'  => true,
				'versioned'   => true,
			),
		);
	}

	/**
	 * What an approval of an order write is bound to: its status and money.
	 *
	 * @param mixed $input
	 */
	public static function order_state( $input = null ): string {
		$input = Support::arr( $input );
		$order = wc_get_order( (int) ( $input['order_id'] ?? 0 ) );
		return $order instanceof \WC_Order ? implode( '|', array( $order->get_status( 'edit' ), wc_format_decimal( $order->get_total( 'edit' ) ), wc_format_decimal( $order->get_total_refunded() ) ) ) : '';
	}

	/**
	 * What an approval of a product or variation write is bound to: which
	 * product the approver was told it is, the fields the call changes and who
	 * can see the product. Any price brings all prices and the tax settings,
	 * any stock field brings all stock settings, and a status brings everything
	 * it would show or hide, variations included. The modified time of a
	 * product shoppers can buy is left out, because every sale moves it.
	 *
	 * @param mixed $input
	 */
	public static function product_state( $input = null ): string {
		$input   = Support::arr( $input );
		$product = wc_get_product( (int) ( $input['product_id'] ?? $input['variation_id'] ?? 0 ) );
		if ( ! $product ) {
			return '';
		}
		$keys = array_keys( array_intersect_key( self::PRODUCT_STATE, $input ) );
		foreach ( array( self::PRICE_FIELDS, self::STOCK_FIELDS ) as $group ) {
			if ( array_intersect( $group, $keys ) ) {
				$keys = array_merge( $keys, $group );
			}
		}
		$parent = $product->is_type( 'variation' ) ? WooCommerce::product( (int) $product->get_parent_id( 'edit' ) ) : null;
		$state  = array(
			'type' => $product->get_type(),
			'item' => WooCommerce::product_identity( $product ),
		);
		foreach ( array_filter( array( $product, $parent ) ) as $shown ) {
			$state['seen'][] = array( $shown->get_id(), $shown->get_parent_id( 'edit' ), $shown->get_status( 'edit' ), $shown->get_catalog_visibility( 'edit' ), $shown->get_post_password( 'edit' ) );
			if ( array_intersect( self::PRICE_FIELDS, $keys ) ) {
				$state['tax'][] = array( $shown->get_tax_status( 'edit' ), $shown->get_tax_class( 'edit' ) );
			}
		}
		foreach ( array_unique( $keys ) as $key ) {
			$state[ $key ] = WooCommerce::plain( $product->{'get_' . self::PRODUCT_STATE[ $key ]}( 'edit' ) );
		}
		if ( array_key_exists( 'status', $input ) ) {
			foreach ( WooCommerce::product_family( $product ) as $shown ) {
				$state['shown'][] = self::shown_state( $shown );
			}
			$state['page'] = self::page_state( $product );
		}
		return Write::exact( $state );
	}

	/**
	 * What a change of status shows or hides of one product. While shoppers can
	 * buy it, orders move its stock and modified time and visits can move its
	 * custom fields, so those count only when they can't. The modified time
	 * stands for what a page builder keeps in fields of its own.
	 *
	 * @return array<string,mixed>
	 */
	private static function shown_state( \WC_Product $product ): array {
		$post       = get_post( $product->get_id() );
		$taxonomies = array_filter( get_object_taxonomies( $post, 'objects' ), array( Terms::class, 'taxonomy_allowed' ) );
		$state      = array(
			'details' => array_diff_key( WooCommerce::product_details( $product ), array( 'price' => true ) ),
			'stock'   => WooCommerce::product_stock( $product ),
			'terms'   => WooCommerce::sorted_ids( wp_get_object_terms( $product->get_id(), array_keys( $taxonomies ), array( 'fields' => 'ids' ) ) ),
		);
		if ( WooCommerce::can_be_bought_now( $product ) ) {
			unset( $state['stock']['stock_quantity'], $state['stock']['stock_status'] );
			return $state;
		}
		$state['modified'] = $post instanceof \WP_Post ? $post->post_modified_gmt : '';
		$meta              = (array) get_post_meta( $product->get_id() );
		unset( $meta['total_sales'] );
		foreach ( $post instanceof \WP_Post ? $meta : array() as $key => $values ) {
			if ( null === PostMeta::key_problem( (string) $key, $post ) ) {
				$state['fields'][ $key ] = $values;
			}
		}
		if ( isset( $state['fields'] ) ) {
			ksort( $state['fields'] );
		}
		return $state;
	}

	/**
	 * What else makes up the product's page and our other tools can change:
	 * its search and sharing texts, its template and an Elementor layout.
	 *
	 * @return array<string,mixed>
	 */
	private static function page_state( \WC_Product $product ): array {
		$post = get_post( $product->get_id() );
		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return array();
		}
		$state = array( 'seo' => Seo::active() ? Seo::stored( $post ) : array() );
		foreach ( array( '_wp_page_template', '_elementor_data', '_elementor_page_settings' ) as $key ) {
			$state[ $key ] = get_post_meta( $post->ID, $key, true );
		}
		return $state;
	}

	/**
	 * What an approval of a coupon write is bound to: everything WooCommerce
	 * keeps about the coupon, except what an order that uses it moves.
	 *
	 * @param mixed $input
	 */
	public static function coupon_state( $input = null ): string {
		$input = Support::arr( $input );
		$id    = (int) ( $input['coupon_id'] ?? 0 );
		if ( $id <= 0 || 'shop_coupon' !== get_post_type( $id ) ) {
			return '';
		}
		$coupon = new \WC_Coupon( $id );
		$data   = array_diff_key( $coupon->get_data(), array_flip( self::COUPON_MOVING ) );
		// Read from the post as well, so it doesn't depend on how WooCommerce keeps it.
		return Write::exact( WooCommerce::plain( array( 'post_status' => get_post_status( $id ) ) + $data ) );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_update_product( $input = null ): bool {
		$input = Support::arr( $input );
		$id    = (int) ( $input['product_id'] ?? 0 );
		if ( $id <= 0 || ! WooCommerce::product( $id ) ) {
			return current_user_can( 'edit_products' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		return ! isset( $input['status'] ) || ! in_array( $input['status'], Posts::PUBLISHING, true ) || current_user_can( 'publish_post', $id );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_create_product( $input = null ): bool {
		$input = Support::arr( $input );
		return current_user_can( 'edit_products' ) && ( ! in_array( $input['status'] ?? 'draft', Posts::PUBLISHING, true ) || current_user_can( 'publish_products' ) );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit_variation( $input = null ): bool {
		$input = Support::arr( $input );
		$id    = (int) ( $input['variation_id'] ?? 0 );
		if ( $id <= 0 ) {
			return current_user_can( 'edit_products' );
		}
		$parent = (int) wp_get_post_parent_id( $id );
		if ( 'product_variation' !== get_post_type( $id ) || $parent <= 0 || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'edit_post', $parent ) ) {
			return false;
		}
		return 'publish' !== ( $input['status'] ?? '' ) || current_user_can( 'publish_products' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_create_coupon( $input = null ): bool {
		$input = Support::arr( $input );
		return current_user_can( 'edit_shop_coupons' ) && ( 'publish' !== ( $input['status'] ?? 'draft' ) || current_user_can( 'publish_shop_coupons' ) );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit_coupon( $input = null ): bool {
		$input = Support::arr( $input );
		$id    = (int) ( $input['coupon_id'] ?? 0 );
		if ( $id <= 0 || ! post_type_exists( 'shop_coupon' ) ) {
			return current_user_can( 'edit_shop_coupons' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		$touches_live = isset( $input['status'] ) && ( 'publish' === $input['status'] || 'publish' === get_post_status( $id ) );
		return ! $touches_live || current_user_can( 'publish_shop_coupons' );
	}

	/**
	 * Any change that drops items, goes live or takes something down waits for
	 * approval. So does a change to what a live item costs or who can buy it,
	 * and, when the connection asks for it, any other edit to something live.
	 */
	private static function needs_approval( string $old, string $next, bool $drops, array $live, bool $money = false ): bool {
		if ( $drops ) {
			return true;
		}
		$is_live = in_array( $old, $live, true ) || in_array( $next, $live, true );
		if ( $next !== $old && $is_live ) {
			return true;
		}
		return $is_live && ( $money || ApprovalMode::published_edits_need_approval() );
	}

	/**
	 * Applies a change to a copy that is never saved. Null when WooCommerce
	 * refuses one of the values.
	 */
	private static function dry_run( \WC_Data $data, callable $apply ): ?\WC_Data {
		$copy = clone $data;
		try {
			$apply( $copy );
		} catch ( \WC_Data_Exception $e ) {
			return null;
		}
		return $copy;
	}

	/**
	 * @param array<int,string> $props
	 * @return array<string,string|array<int,string>>
	 */
	private static function money_state( \WC_Data $data, array $props ): array {
		$out = array();
		foreach ( $props as $prop ) {
			$value = $data->{'get_' . $prop}( 'edit' );
			if ( $value instanceof \WC_DateTime ) {
				$value = (string) $value->getTimestamp();
			} elseif ( is_array( $value ) ) {
				$value = array_map( 'strval', $value );
				sort( $value );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? 'yes' : 'no';
			} else {
				$value = (string) $value;
			}
			$out[ $prop ] = $value;
		}
		return $out;
	}

	/**
	 * Whether applying the change moves any of the money fields. A change
	 * WooCommerce would refuse counts as one.
	 *
	 * @param array<int,string> $props
	 */
	private static function touches_money( \WC_Data $data, callable $apply, array $props ): bool {
		$copy = self::dry_run( $data, $apply );
		return null === $copy || self::money_state( $data, $props ) !== self::money_state( $copy, $props );
	}

	/**
	 * @param mixed $value
	 * @return array<int,int>
	 */
	private static function ints( $value ): array {
		return array_values(
			array_filter(
				array_map( 'intval', (array) $value ),
				static function ( $item ) {
					return $item > 0;
				}
			)
		);
	}

	/**
	 * @param mixed $spec
	 * @return mixed
	 */
	private static function int_spec( $spec ) {
		if ( ! is_array( $spec ) ) {
			return $spec;
		}
		foreach ( $spec as $op => $items ) {
			if ( is_array( $items ) ) {
				$spec[ $op ] = self::ints( $items );
			}
		}
		return $spec;
	}

	/**
	 * @param array<int,mixed> $current
	 * @param mixed            $spec
	 * @return array{list:array<int,mixed>,drops:bool}|\WP_Error
	 */
	private static function patch( array $current, $spec, bool $confirm, string $label ) {
		$new = Write::list_patch( $current, $spec, $confirm, $label );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$new  = array_values( array_unique( $new, SORT_REGULAR ) );
		$keys = array_map( array( Write::class, 'item_key' ), $new );
		$drop = false;
		foreach ( $current as $item ) {
			if ( ! in_array( Write::item_key( $item ), $keys, true ) ) {
				$drop = true;
				break;
			}
		}
		return array(
			'list'  => $new,
			'drops' => $drop,
		);
	}

	/**
	 * @param mixed $value
	 * @return string|null|\WP_Error Null clears the date.
	 */
	public static function date( $value, string $name, string $time ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		if ( ! preg_match( '/' . self::DATE_PATTERN . '/', $value ) || false === strtotime( $value ) ) {
			/* translators: %s: field name */
			return Support::error( 'bad_date', sprintf( __( '%s needs a date such as 2026-12-31.', 'site-switchboard' ), $name ) );
		}
		return 10 === strlen( $value ) ? $value . ' ' . $time : $value;
	}

	private static function slash( string $value ): string {
		return wp_slash( $value );
	}

	/**
	 * Checks every field of a product change and returns what applies it. The
	 * product is left alone until the callable runs.
	 *
	 * @param array<string,mixed> $input
	 * @return array{apply:callable,drops:bool,status:string,money:bool}|\WP_Error
	 */
	private static function product_changes( \WC_Product $product, array $input ) {
		$apply   = array();
		$drops   = false;
		$confirm = ! empty( $input['confirm_replace'] );
		$status  = (string) $product->get_status( 'edit' );
		$simple  = ! ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) );
		$id      = $product->get_id();

		foreach ( array(
			'name'              => 'set_name',
			'description'       => 'set_description',
			'short_description' => 'set_short_description',
		) as $key => $setter ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = 'name' === $key ? sanitize_text_field( (string) $input[ $key ] ) : wp_kses_post( (string) $input[ $key ] );
			if ( 'name' === $key && '' === $value ) {
				return Support::error( 'bad_value', __( 'The name cannot be empty.', 'site-switchboard' ) );
			}
			$apply[] = static function ( \WC_Product $product ) use ( $setter, $value ): void {
				$product->$setter( self::slash( $value ) );
			};
		}

		if ( array_key_exists( 'sku', $input ) ) {
			$sku = sanitize_text_field( (string) $input['sku'] );
			if ( '' !== $sku && ! wc_product_has_unique_sku( $id, $sku ) ) {
				return Support::error( 'duplicate_sku', __( 'Another product already uses this SKU.', 'site-switchboard' ), 409 );
			}
			$apply[] = static function ( \WC_Product $product ) use ( $sku ): void {
				$product->set_sku( $sku );
			};
		}

		if ( array_key_exists( 'regular_price', $input ) || array_key_exists( 'sale_price', $input ) ) {
			$setter = WooCommerce::price_setter( $product, $input );
			if ( is_wp_error( $setter ) ) {
				return $setter;
			}
			$apply[] = $setter;
		}

		if ( array_key_exists( 'sale_from', $input ) || array_key_exists( 'sale_to', $input ) ) {
			if ( ! $simple ) {
				return Support::error( 'price_on_variations', __( 'This product takes its price from its variations or children. Change the sale dates on those.', 'site-switchboard' ), 409 );
			}
			$from = $product->get_date_on_sale_from( 'edit' ) ? $product->get_date_on_sale_from( 'edit' )->date( 'c' ) : null;
			$to   = $product->get_date_on_sale_to( 'edit' ) ? $product->get_date_on_sale_to( 'edit' )->date( 'c' ) : null;
			if ( array_key_exists( 'sale_from', $input ) ) {
				$from = self::date( $input['sale_from'], 'sale_from', '00:00:00' );
				if ( is_wp_error( $from ) ) {
					return $from;
				}
			}
			if ( array_key_exists( 'sale_to', $input ) ) {
				$to = self::date( $input['sale_to'], 'sale_to', '23:59:59' );
				if ( is_wp_error( $to ) ) {
					return $to;
				}
			}
			if ( null !== $from && null !== $to && strtotime( $to ) < strtotime( $from ) ) {
				return Support::error( 'bad_date', __( 'sale_to is before sale_from.', 'site-switchboard' ) );
			}
			$apply[] = static function ( \WC_Product $product ) use ( $input, $from, $to ): void {
				if ( array_key_exists( 'sale_from', $input ) ) {
					$product->set_date_on_sale_from( $from );
				}
				if ( array_key_exists( 'sale_to', $input ) ) {
					$product->set_date_on_sale_to( $to );
				}
			};
		}

		$terms = array(
			'categories' => array( 'product_cat', 'set_category_ids', $product->get_category_ids( 'edit' ) ),
			'tags'       => array( 'product_tag', 'set_tag_ids', $product->get_tag_ids( 'edit' ) ),
		);
		foreach ( $terms as $key => $def ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$current = WooCommerce::sorted_ids( $def[2] );
			$result  = self::patch( $current, self::int_spec( $input[ $key ] ), $confirm, $key );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( array_diff( self::ints( $result['list'] ), $current ) as $term_id ) {
				$term = get_term( $term_id, $def[0] );
				if ( ! $term || is_wp_error( $term ) ) {
					/* translators: 1: term ID, 2: field name */
					return Support::error( 'bad_term', sprintf( __( 'Term %1$d does not exist in %2$s.', 'site-switchboard' ), $term_id, $key ) );
				}
			}
			$drops   = $drops || $result['drops'];
			$list    = self::ints( $result['list'] );
			$setter  = $def[1];
			$apply[] = static function ( \WC_Product $product ) use ( $setter, $list ): void {
				$product->$setter( $list );
			};
		}

		if ( array_key_exists( 'image_id', $input ) ) {
			$image = (int) $input['image_id'];
			if ( $image > 0 && ! self::is_attachment( $image ) ) {
				/* translators: %d: attachment ID */
				return Support::error( 'bad_attachment', sprintf( __( 'Attachment %d does not exist.', 'site-switchboard' ), $image ) );
			}
			$drops   = $drops || ( 0 === $image && $product->get_image_id( 'edit' ) );
			$apply[] = static function ( \WC_Product $product ) use ( $image ): void {
				$product->set_image_id( $image > 0 ? $image : '' );
			};
		}

		if ( array_key_exists( 'gallery', $input ) ) {
			$current = self::ints( $product->get_gallery_image_ids( 'edit' ) );
			$result  = self::patch( $current, self::int_spec( $input['gallery'] ), $confirm, 'gallery' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$list = self::ints( $result['list'] );
			foreach ( array_diff( $list, $current ) as $attachment ) {
				if ( ! self::is_attachment( $attachment ) ) {
					/* translators: %d: attachment ID */
					return Support::error( 'bad_attachment', sprintf( __( 'Attachment %d does not exist.', 'site-switchboard' ), $attachment ) );
				}
			}
			$drops   = $drops || $result['drops'];
			$apply[] = static function ( \WC_Product $product ) use ( $list ): void {
				$product->set_gallery_image_ids( $list );
			};
		}

		if ( array_key_exists( 'status', $input ) ) {
			$new = (string) $input['status'];
			if ( ! in_array( $new, self::PRODUCT_STATUSES, true ) ) {
				return Support::error( 'bad_value', __( 'status must be publish, draft, pending or private.', 'site-switchboard' ) );
			}
			$status  = $new;
			$apply[] = static function ( \WC_Product $product ) use ( $new ): void {
				$product->set_status( $new );
			};
		}

		if ( ! $apply ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}

		$run = static function ( \WC_Product $product ) use ( $apply ): bool {
			foreach ( $apply as $step ) {
				$step( $product );
			}
			return true;
		};
		return array(
			'apply'  => $run,
			'drops'  => $drops,
			'status' => $status,
			'money'  => self::touches_money( $product, $run, self::PRODUCT_MONEY ),
		);
	}

	private static function is_attachment( int $id ): bool {
		return 'attachment' === get_post_type( $id );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_update( $input = null ) {
		$input   = Support::arr( $input );
		$product = WooCommerce::product( (int) ( $input['product_id'] ?? 0 ) );
		if ( null === $product ) {
			return Support::not_found( 'product' );
		}
		if ( $product->is_type( 'variation' ) ) {
			return Support::error( 'is_variation', __( 'This is a variation. Use update-woo-product-variation.', 'site-switchboard' ), 409 );
		}
		$changes = self::product_changes( $product, $input );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		return WooCommerce::product_plan(
			$input,
			$changes['apply'],
			self::needs_approval( (string) $product->get_status( 'edit' ), $changes['status'], $changes['drops'], Posts::PUBLISHING, $changes['money'] )
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_product( $input = null ) {
		$input  = Support::arr( $input );
		$status = (string) ( $input['status'] ?? 'draft' );
		if ( ! in_array( $status, self::PRODUCT_STATUSES, true ) ) {
			return Support::error( 'bad_value', __( 'status must be publish, draft, pending or private.', 'site-switchboard' ) );
		}
		$fields = array_intersect_key( $input, array_flip( array( 'name', 'description', 'short_description', 'sku', 'regular_price', 'sale_price', 'image_id', 'status' ) ) );
		foreach ( array(
			'category_ids' => 'categories',
			'tag_ids'      => 'tags',
		) as $from => $to ) {
			if ( ! empty( $input[ $from ] ) ) {
				$fields[ $to ] = array( 'set' => self::ints( $input[ $from ] ) );
			}
		}
		if ( empty( $fields['name'] ) ) {
			return Support::error( 'bad_value', __( 'A product needs a name.', 'site-switchboard' ) );
		}
		$fields['status'] = $status;

		$product = new \WC_Product_Simple();
		$changes = self::product_changes( $product, $fields );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		$denied = Write::guard( Registry::PREFIX . 'create-woo-product', $input, self::needs_approval( 'draft', $status, false, Posts::PUBLISHING ) );
		if ( $denied ) {
			return $denied;
		}

		$made = Write::create(
			Registry::PREFIX . 'create-woo-product',
			'woo_product',
			'product',
			array( WooCommerce::class, 'product_snapshot' ),
			static function () use ( $changes, $product ) {
				try {
					$changes['apply']( $product );
					$product->save();
				} catch ( \WC_Data_Exception $e ) {
					return Support::error( 'woo_rejected', $e->getMessage() );
				}
				$id = (int) $product->get_id();
				return $id > 0 ? $id : Support::error( 'create_failed', __( 'WooCommerce did not save the product.', 'site-switchboard' ), 500 );
			}
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		return array_merge( WooCommerce::product_row( WooCommerce::product( $made['id'] ), true ), array( 'change_id' => $made['change_id'] ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_variation( $input = null ) {
		$input     = Support::arr( $input );
		$variation = WooCommerce::product( (int) ( $input['variation_id'] ?? 0 ) );
		if ( null === $variation || ! $variation->is_type( 'variation' ) ) {
			return Support::not_found( 'variation' );
		}
		$changes = self::variation_changes( $variation, $input );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}

		$parent = WooCommerce::product( (int) $variation->get_parent_id() );
		$live   = $parent && in_array( $parent->get_status( 'edit' ), Posts::PUBLISHING, true );
		return WooCommerce::product_plan(
			$input,
			$changes['apply'],
			$live && ( $changes['status_change'] || $changes['money'] || ApprovalMode::published_edits_need_approval() )
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{apply:callable,status_change:bool,money:bool}|\WP_Error
	 */
	private static function variation_changes( \WC_Product $variation, array $input ) {
		$steps = array();
		if ( array_key_exists( 'regular_price', $input ) || array_key_exists( 'sale_price', $input ) ) {
			$setter = WooCommerce::price_setter( $variation, $input );
			if ( is_wp_error( $setter ) ) {
				return $setter;
			}
			$steps[] = $setter;
		}
		if ( array_intersect( array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders' ), array_keys( $input ) ) ) {
			$setter = WooCommerce::stock_setter( $variation, $input );
			if ( is_wp_error( $setter ) ) {
				return $setter;
			}
			$steps[] = $setter;
		}
		if ( array_key_exists( 'sku', $input ) ) {
			$sku = sanitize_text_field( (string) $input['sku'] );
			if ( '' !== $sku && ! wc_product_has_unique_sku( $variation->get_id(), $sku ) ) {
				return Support::error( 'duplicate_sku', __( 'Another product already uses this SKU.', 'site-switchboard' ), 409 );
			}
			$steps[] = static function ( \WC_Product $variation ) use ( $sku ): void {
				$variation->set_sku( $sku );
			};
		}
		$status_change = false;
		if ( array_key_exists( 'status', $input ) ) {
			$new = (string) $input['status'];
			if ( ! in_array( $new, array( 'publish', 'private' ), true ) ) {
				return Support::error( 'bad_value', __( 'status must be publish or private.', 'site-switchboard' ) );
			}
			$status_change = $new !== $variation->get_status( 'edit' );
			$steps[]       = static function ( \WC_Product $variation ) use ( $new ): void {
				$variation->set_status( $new );
			};
		}
		if ( ! $steps ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}

		$run = static function ( \WC_Product $variation ) use ( $steps ) {
			foreach ( $steps as $step ) {
				$step( $variation );
			}
			return true;
		};
		return array(
			'apply'         => $run,
			'status_change' => $status_change,
			'money'         => self::touches_money( $variation, $run, self::PRODUCT_MONEY ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_order_status( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['order_id'] ?? 0 );
		$order = WooCommerce::order( $id );
		if ( null === $order ) {
			return Support::not_found( 'order' );
		}
		$status   = sanitize_key( (string) preg_replace( '/^wc-/', '', (string) ( $input['status'] ?? '' ) ) );
		$statuses = array_map(
			static function ( $key ) {
				return (string) preg_replace( '/^wc-/', '', (string) $key );
			},
			array_keys( wc_get_order_statuses() )
		);
		if ( ! in_array( $status, $statuses, true ) ) {
			return Support::error(
				'bad_status',
				sprintf(
				/* translators: %s: comma-separated order statuses */
					__( 'Unknown order status. Use one of: %s.', 'site-switchboard' ),
					implode( ', ', $statuses )
				)
			);
		}
		if ( 'refunded' === $status ) {
			return Support::error( 'use_refund', __( 'Refunded is set by creating a refund. Use create-woo-refund.', 'site-switchboard' ) );
		}
		if ( $status === $order->get_status( 'edit' ) ) {
			return Support::error( 'nothing_to_change', __( 'The order already has this status.', 'site-switchboard' ) );
		}

		return array(
			'id'             => (string) $id,
			'destructive'    => true,
			'always_approve' => true,
			'snapshot'       => static function () use ( $id ) {
				$order = WooCommerce::order( $id );
				return $order ? array( 'status' => (string) $order->get_status( 'edit' ) ) : null;
			},
			'version'        => static function () use ( $id ) {
				return WooCommerce::order_version( $id );
			},
			'current'        => static function () use ( $id ) {
				return WooCommerce::order_row( WooCommerce::order( $id ) );
			},
			'mutate'         => static function () use ( $id, $status ) {
				$order = WooCommerce::order( $id );
				if ( ! $order || ! $order->update_status( $status, '', true ) ) {
					return Support::error( 'status_failed', __( 'WooCommerce did not change the status.', 'site-switchboard' ), 500 );
				}
				return WooCommerce::order_row( WooCommerce::order( $id ) );
			},
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function refund_snapshot( int $order_id ): ?array {
		$order = WooCommerce::order( $order_id );
		if ( null === $order ) {
			return null;
		}
		$ids = array();
		foreach ( $order->get_refunds() as $refund ) {
			$ids[] = (int) $refund->get_id();
		}
		sort( $ids );
		return array(
			'total_refunded' => (string) wc_format_decimal( $order->get_total_refunded(), wc_get_price_decimals() ),
			'refund_ids'     => $ids,
			'status'         => (string) $order->get_status( 'edit' ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_refund( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['order_id'] ?? 0 );
		$order = WooCommerce::order( $id );
		if ( null === $order ) {
			return Support::not_found( 'order' );
		}
		$raw      = (string) ( $input['amount'] ?? '' );
		$decimals = wc_get_price_decimals();
		$bad      = Support::error( 'bad_amount', __( 'amount must be a positive decimal such as 10.00, with no more decimal places than the store uses.', 'site-switchboard' ) );
		if ( ! WooCommerce::is_plain_decimal( $raw ) ) {
			return $bad;
		}
		$fraction = false === strpos( $raw, '.' ) ? '' : substr( $raw, strpos( $raw, '.' ) + 1 );
		if ( strlen( $fraction ) > $decimals && '' !== trim( substr( $fraction, $decimals ), '0' ) ) {
			return $bad;
		}
		$amount = (string) wc_format_decimal( $raw, $decimals );
		if ( (float) $amount <= 0 ) {
			return $bad;
		}
		$remaining = (float) $order->get_remaining_refund_amount();
		if ( (float) $amount > $remaining ) {
			return Support::error(
				'refund_too_large',
				sprintf(
					/* translators: 1: requested amount, 2: remaining refundable amount */
					__( 'The refund of %1$s is more than the %2$s still refundable on this order.', 'site-switchboard' ),
					$amount,
					(string) wc_format_decimal( $remaining, wc_get_price_decimals() )
				),
				409
			);
		}
		$api = ! empty( $input['api_refund'] );
		if ( $api ) {
			if ( empty( $input['confirm_api_refund'] ) ) {
				return Support::error( 'confirm_api_refund', __( 'api_refund sends the money back through the payment gateway. Repeat the call with confirm_api_refund set to true to do that.', 'site-switchboard' ) );
			}
			$gateways = WC()->payment_gateways()->payment_gateways();
			$gateway  = $gateways[ $order->get_payment_method() ] ?? null;
			if ( ! $gateway || ! $gateway->supports( 'refunds' ) ) {
				return Support::error( 'gateway_cannot_refund', __( 'The payment gateway of this order does not support refunds through its API.', 'site-switchboard' ), 409 );
			}
		}
		$reason = sanitize_text_field( (string) ( $input['reason'] ?? '' ) );

		return array(
			'id'             => (string) $id,
			'destructive'    => true,
			'always_approve' => true,
			'snapshot'       => static function () use ( $id ) {
				return self::refund_snapshot( $id );
			},
			'version'        => static function () use ( $id ) {
				return WooCommerce::order_version( $id );
			},
			'current'        => static function () use ( $id ) {
				return WooCommerce::order_row( WooCommerce::order( $id ) );
			},
			'mutate'         => static function () use ( $id, $amount, $reason, $api ) {
				$refund = wc_create_refund(
					array(
						'order_id'       => $id,
						'amount'         => $amount,
						'reason'         => '' === $reason ? null : $reason,
						'refund_payment' => $api,
					)
				);
				if ( is_wp_error( $refund ) ) {
					return Support::error( 'refund_failed', $refund->get_error_message(), 409 );
				}
				return array(
					'order_id'   => $id,
					'refund_id'  => (int) $refund->get_id(),
					'amount'     => $amount,
					'api_refund' => $api,
					'status'     => (string) WooCommerce::order( $id )->get_status( 'edit' ),
				);
			},
		);
	}

	/**
	 * What a status change will do, from reads only.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_order_status( $input = null ): ?array {
		$input = Support::arr( $input );
		$order = WooCommerce::order( (int) ( $input['order_id'] ?? 0 ) );
		if ( null === $order ) {
			return null;
		}
		$from = (string) $order->get_status( 'edit' );
		$to   = sanitize_key( (string) preg_replace( '/^wc-/', '', (string) ( $input['status'] ?? '' ) ) );
		return array(
			'kind'  => 'woo_order_status',
			'title' => sprintf(
				/* translators: 1: order number, 2: current status, 3: new status */
				__( 'Order #%1$s: %2$s → %3$s', 'site-switchboard' ),
				$order->get_order_number(),
				wc_get_order_status_name( $from ),
				wc_get_order_status_name( $to )
			),
			'facts' => array(
				array( __( 'Order', 'site-switchboard' ), '#' . $order->get_order_number() ),
				array( __( 'Customer', 'site-switchboard' ), self::preview_customer( $order ) ),
				array( __( 'Total', 'site-switchboard' ), $order->get_total( 'edit' ) . ' ' . $order->get_currency( 'edit' ) ),
				array( __( 'Status', 'site-switchboard' ), wc_get_order_status_name( $from ) . ' → ' . wc_get_order_status_name( $to ) ),
			),
			'lists' => array(
				array( __( 'Emails WooCommerce sends', 'site-switchboard' ), self::preview_emails( array( 'woocommerce_order_status_' . $to, 'woocommerce_order_status_' . $from . '_to_' . $to ) ) ),
			),
		);
	}

	/**
	 * What a refund will do, from reads only. Mirrors wc_create_refund() for a
	 * refund by amount: no line items, nothing restocked, full when nothing
	 * stays refundable.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_refund( $input = null ): ?array {
		$input = Support::arr( $input );
		$order = WooCommerce::order( (int) ( $input['order_id'] ?? 0 ) );
		if ( null === $order ) {
			return null;
		}
		$decimals  = wc_get_price_decimals();
		$currency  = (string) $order->get_currency( 'edit' );
		$amount    = (string) wc_format_decimal( (string) ( $input['amount'] ?? '' ), $decimals );
		$remaining = (float) $order->get_remaining_refund_amount();
		$left      = max( 0.0, $remaining - (float) $amount );
		$full      = $left <= 0;
		$from      = (string) $order->get_status( 'edit' );
		$api       = ! empty( $input['api_refund'] );
		$reason    = sanitize_text_field( (string) ( $input['reason'] ?? '' ) );

		if ( $api ) {
			$gateways = WC()->payment_gateways()->payment_gateways();
			$gateway  = $gateways[ $order->get_payment_method() ] ?? null;
			$title    = $gateway ? (string) $gateway->get_title() : (string) $order->get_payment_method_title();
			/* translators: %s: payment gateway name */
			$money = sprintf( __( 'Sent back to the customer through %s', 'site-switchboard' ), '' !== $title ? $title : $order->get_payment_method() );
		} else {
			$money = __( 'Manual: recorded in WooCommerce only, no money is sent through the payment gateway', 'site-switchboard' );
		}

		$status  = wc_get_order_status_name( $from );
		$actions = array( 'woocommerce_order_partially_refunded' );
		if ( $full ) {
			$to      = (string) apply_filters( 'woocommerce_order_fully_refunded_status', 'refunded', $order->get_id(), 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read to predict its status change.
			$actions = array( 'woocommerce_order_fully_refunded' );
			if ( '' !== $to && $to !== $from ) {
				$status    = $status . ' → ' . wc_get_order_status_name( $to );
				$actions[] = 'woocommerce_order_status_' . $to;
				$actions[] = 'woocommerce_order_status_' . $from . '_to_' . $to;
			}
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = sprintf( '%d × %s (%s %s)', (int) $item->get_quantity(), Support::text( (string) $item->get_name() ), wc_format_decimal( $item->get_total(), $decimals ), $currency );
		}

		$facts = array(
			array( __( 'Order', 'site-switchboard' ), '#' . $order->get_order_number() ),
			array( __( 'Customer', 'site-switchboard' ), self::preview_customer( $order ) ),
			array( __( 'Amount', 'site-switchboard' ), $amount . ' ' . $currency ),
			array( __( 'Refund', 'site-switchboard' ), $full ? __( 'Full: nothing stays refundable', 'site-switchboard' ) : sprintf( /* translators: %s: amount with currency */ __( 'Partial: %s stays refundable', 'site-switchboard' ), wc_format_decimal( $left, $decimals ) . ' ' . $currency ) ),
			array( __( 'Money', 'site-switchboard' ), $money ),
			array( __( 'Line items', 'site-switchboard' ), __( 'None refunded by item, this refunds an amount', 'site-switchboard' ) ),
			array( __( 'Restock', 'site-switchboard' ), __( 'No, stock levels stay as they are', 'site-switchboard' ) ),
			array( __( 'Order status', 'site-switchboard' ), $status ),
		);
		if ( '' !== $reason ) {
			$facts[] = array( __( 'Reason', 'site-switchboard' ), $reason );
		}

		return array(
			'kind'  => 'woo_refund',
			'title' => sprintf(
				/* translators: 1: amount, 2: currency, 3: order number */
				__( 'Refund %1$s %2$s on order #%3$s', 'site-switchboard' ),
				$amount,
				$currency,
				$order->get_order_number()
			),
			'facts' => $facts,
			'lists' => array(
				array( __( 'Items on the order', 'site-switchboard' ), $items ),
				array( __( 'Emails WooCommerce sends', 'site-switchboard' ), self::preview_emails( $actions ) ),
			),
		);
	}

	private static function preview_customer( \WC_Order $order ): string {
		$row  = Redact::personal(
			array(
				'billing_name'  => trim( $order->get_billing_first_name( 'edit' ) . ' ' . $order->get_billing_last_name( 'edit' ) ),
				'billing_email' => (string) $order->get_billing_email( 'edit' ),
			)
		);
		$name = (string) $row['billing_name'];
		$mail = (string) $row['billing_email'];
		if ( '' === $name && '' === $mail ) {
			return __( 'No name or email on the order', 'site-switchboard' );
		}
		return trim( $name . ( '' !== $mail ? ' <' . $mail . '>' : '' ) );
	}

	/**
	 * The WooCommerce emails that would go out when these actions fire. Reads
	 * what WooCommerce itself wires up: an action only sends email when it is
	 * one of WooCommerce's transactional email actions, and then every enabled
	 * WC_Email hooked to its `_notification` twin is triggered.
	 *
	 * @param array<int,string> $actions
	 * @return array<int,string>
	 */
	private static function preview_emails( array $actions ): array {
		global $wp_filter;
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		WC()->mailer();
		$out  = array();
		$seen = array();
		foreach ( $actions as $action ) {
			if ( false === has_action( $action, array( 'WC_Emails', 'send_transactional_email' ) ) && false === has_action( $action, array( 'WC_Emails', 'queue_transactional_email' ) ) ) {
				continue;
			}
			$hook = $action . '_notification';
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if ( ! is_array( $function ) || ! ( $function[0] ?? null ) instanceof \WC_Email ) {
						continue;
					}
					$email = $function[0];
					if ( isset( $seen[ $email->id ] ) || ! $email->is_enabled() ) {
						continue;
					}
					$seen[ $email->id ] = true;
					$out[]              = sprintf(
						/* translators: 1: email name, 2: who receives it, such as "to the customer" */
						__( '%1$s, %2$s', 'site-switchboard' ),
						$email->get_title(),
						$email->is_customer_email() ? __( 'to the customer', 'site-switchboard' ) : __( 'to the store', 'site-switchboard' )
					);
				}
			}
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function coupon_snapshot( int $id ): ?array {
		if ( $id <= 0 || 'shop_coupon' !== get_post_type( $id ) ) {
			return null;
		}
		$coupon  = new \WC_Coupon( $id );
		$expires = $coupon->get_date_expires( 'edit' );
		$emails  = array_values( array_map( 'strval', $coupon->get_email_restrictions( 'edit' ) ) );
		sort( $emails );
		return array(
			'code'                        => (string) $coupon->get_code( 'edit' ),
			'status'                      => (string) $coupon->get_status( 'edit' ),
			'discount_type'               => (string) $coupon->get_discount_type( 'edit' ),
			'amount'                      => (string) $coupon->get_amount( 'edit' ),
			'expires'                     => $expires ? $expires->date( 'c' ) : '',
			'usage_limit'                 => (int) $coupon->get_usage_limit( 'edit' ),
			'usage_limit_per_user'        => (int) $coupon->get_usage_limit_per_user( 'edit' ),
			'product_ids'                 => WooCommerce::sorted_ids( $coupon->get_product_ids( 'edit' ) ),
			'excluded_product_ids'        => WooCommerce::sorted_ids( $coupon->get_excluded_product_ids( 'edit' ) ),
			'product_categories'          => WooCommerce::sorted_ids( $coupon->get_product_categories( 'edit' ) ),
			'excluded_product_categories' => WooCommerce::sorted_ids( $coupon->get_excluded_product_categories( 'edit' ) ),
			'email_restrictions'          => $emails,
		);
	}

	public static function coupon_version( int $id ): string {
		$modified = 0;
		if ( 'shop_coupon' === get_post_type( $id ) ) {
			$date     = ( new \WC_Coupon( $id ) )->get_date_modified( 'edit' );
			$modified = $date ? $date->getTimestamp() : 0;
		}
		return Write::hash( array( $modified, self::coupon_snapshot( $id ) ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function coupon_row( int $id ): array {
		$snapshot = self::coupon_snapshot( $id );
		if ( null === $snapshot ) {
			return array();
		}
		return Redact::personal(
			array_merge(
				array( 'id' => $id ),
				$snapshot,
				array(
					'usage_count' => (int) ( new \WC_Coupon( $id ) )->get_usage_count( 'edit' ),
					'version'     => self::coupon_version( $id ),
				)
			)
		);
	}

	private static function coupon_status_now( int $id ): string {
		return self::coupon_schedule( $id )['post_status'];
	}

	/**
	 * @return array{post_status:string,post_date:string,post_date_gmt:string} Empty strings when the post is gone.
	 */
	private static function coupon_schedule( int $id ): array {
		clean_post_cache( $id );
		return array(
			'post_status'   => (string) get_post_field( 'post_status', $id, 'raw' ),
			'post_date'     => (string) get_post_field( 'post_date', $id, 'raw' ),
			'post_date_gmt' => (string) get_post_field( 'post_date_gmt', $id, 'raw' ),
		);
	}

	/**
	 * @param array<string,string> $schedule From coupon_schedule().
	 * @return int When WordPress publishes it, 0 for a zero or unreadable date.
	 */
	private static function publish_time( array $schedule ): int {
		return max( 0, (int) strtotime( $schedule['post_date_gmt'] . ' GMT' ) );
	}

	/**
	 * Had a scheduled coupon's time come? WordPress publishes up to a minute early.
	 *
	 * @param array<string,string> $schedule From coupon_schedule(), read before the save, which can move the date.
	 */
	private static function was_due( array $schedule ): bool {
		$time = self::publish_time( $schedule );
		return 'future' === $schedule['post_status'] && $time > 0 && $time <= time() + MINUTE_IN_SECONDS;
	}

	/**
	 * Saves a coupon and makes sure its post has the coupon's status. Older
	 * WooCommerce versions publish every new coupon and never save a changed
	 * status, and another plugin can change it during the save.
	 *
	 * @param array<string,string> $was From coupon_schedule(), to keep the date of a scheduled coupon.
	 * @return string The status the post really has now, empty when nothing was saved.
	 * @throws \Throwable When WooCommerce refuses a value or another plugin breaks.
	 */
	private static function save_coupon( \WC_Coupon $coupon, array $was = array() ): string {
		$status = (string) $coupon->get_status( 'edit' );
		$next   = false;
		$ours   = array();
		// Hooks can save other coupons at any point during this save. The first data
		// after WooCommerce announces this coupon is its own, the rest is not.
		$announced = static function ( $saving ) use ( $coupon, &$next ): void {
			$next = $saving === $coupon && ! $coupon->get_id();
		};
		$enter     = static function ( $data ) use ( &$next, &$ours ) {
			$ours[] = $next;
			$next   = false;
			return $data;
		};
		$leave     = static function ( $data ) use ( $status, &$ours ) {
			if ( array_pop( $ours ) && is_array( $data ) ) {
				$data['post_status'] = $status;
			}
			return $data;
		};
		add_action( 'woocommerce_before_data_object_save', $announced, PHP_INT_MAX );
		add_filter( 'woocommerce_new_coupon_data', $enter, PHP_INT_MIN );
		add_filter( 'woocommerce_new_coupon_data', $leave, PHP_INT_MAX );
		try {
			try {
				$coupon->save();
			} finally {
				remove_action( 'woocommerce_before_data_object_save', $announced, PHP_INT_MAX );
				remove_filter( 'woocommerce_new_coupon_data', $enter, PHP_INT_MIN );
				remove_filter( 'woocommerce_new_coupon_data', $leave, PHP_INT_MAX );
			}

			$id = (int) $coupon->get_id();
			if ( $id <= 0 ) {
				return '';
			}
			$now = self::coupon_status_now( $id );
			if ( $now !== $status ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => $status,
					) + ( 'future' === $status ? $was : array() )
				);
				$now = self::coupon_status_now( $id );
			}
			return $now;
		} finally {
			self::forget_coupon_codes();
		}
	}

	/**
	 * WooCommerce keeps the coupon it found for a code, even once that coupon
	 * is no longer published.
	 */
	private static function forget_coupon_codes(): void {
		\WC_Cache_Helper::invalidate_cache_group( 'coupons' );
	}

	/**
	 * Shoppers can use a published coupon, and WordPress publishes a scheduled
	 * one when its time comes. A private one is neither.
	 *
	 * @param string $before Its status before the call, empty for a new coupon.
	 * @param bool   $due    Whether it was scheduled and its time had come.
	 */
	private static function went_live_unapproved( string $before, string $wanted, string $now, bool $due ): bool {
		if ( 'publish' === $now ) {
			return ! $due && 'publish' !== $before && 'publish' !== $wanted;
		}
		return 'future' === $now && ! array_intersect( array( $before, $wanted ), self::COUPON_ON_SALE );
	}

	/**
	 * Takes a coupon that went live without approval off sale.
	 *
	 * @param array<string,string> $target Where it goes: only a post_status, or all of coupon_schedule() for a scheduled coupon.
	 * @return string Its status now, empty when the site deletes instead of using the trash.
	 */
	private static function unpublish_coupon( string $ability, int $id, array $target ): string {
		global $wpdb;
		$scheduled = 'future' === $target['post_status'];
		try {
			if ( 'trash' === $target['post_status'] ) {
				wp_trash_post( $id );
			} else {
				wp_update_post( array( 'ID' => $id ) + $target );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// A hook that fails here must not leave the coupon live. The status read next decides.
		}
		$now = self::coupon_status_now( $id );
		if ( $scheduled ? self::coupon_schedule( $id ) !== $target : in_array( $now, self::COUPON_ON_SALE, true ) ) {
			// Whatever published it can block this the same way, and nobody approved a live coupon.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->posts, $target, array( 'ID' => $id ), '%s', array( '%d' ) );
			$now = self::coupon_status_now( $id );
		}
		// WordPress clears its counts per status in a hook, which neither an error nor the update above gets to.
		wp_cache_delete( _count_posts_cache_key( 'shop_coupon' ), 'counts' );
		wp_cache_delete( _count_posts_cache_key( 'shop_coupon', 'readable' ), 'counts' );
		wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
		if ( $scheduled && self::publish_time( $target ) > 0 ) {
			wp_schedule_single_event( self::publish_time( $target ), 'publish_future_post', array( $id ) );
		}
		self::forget_coupon_codes();
		Audit::log(
			'unapproved_coupon_unpublished',
			array(
				'ability'     => Registry::PREFIX . $ability,
				'object_type' => 'woo_coupon',
				'object_id'   => (string) $id,
				'status_now'  => $now,
			)
		);
		return $now;
	}

	/**
	 * @param string $was    The status nobody approved: publish or future.
	 * @param string $target The status unpublish_coupon() was asked for.
	 * @param string $now    The status after unpublish_coupon().
	 */
	private static function unapproved_coupon_message( string $was, string $target, string $now ): string {
		$what = 'future' === $was
			? __( 'The coupon was scheduled to go live, probably by another plugin, and nobody approved that.', 'site-switchboard' )
			: __( 'The coupon was published, probably by another plugin, and nobody approved that.', 'site-switchboard' );
		if ( $now !== $target && in_array( $now, self::COUPON_ON_SALE, true ) ) {
			/* translators: %s: status the coupon has */
			$then = sprintf( __( 'It could not be changed back. Its status is %s. Ask the site owner to unpublish it now.', 'site-switchboard' ), self::status_name( $now ) );
		} elseif ( '' === $now ) {
			$then = __( 'It was deleted, because this site does not use the trash. Tell the site owner.', 'site-switchboard' );
		} elseif ( 'trash' === $now ) {
			$then = __( 'It was moved to the trash. Its status is Trash. Tell the site owner.', 'site-switchboard' );
		} else {
			/* translators: %s: status the coupon has */
			$then = sprintf( __( 'It was changed back. Its status is %s. The other changes were saved. Tell the site owner.', 'site-switchboard' ), self::status_name( $now ) );
		}
		return $what . ' ' . $then;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private static function coupon_status_error( int $id, string $wanted, string $now, string $message, array $data = array() ): \WP_Error {
		return new \WP_Error(
			'site_switchboard_coupon_status',
			$message,
			array_merge(
				array(
					'status'        => 500,
					'coupon_id'     => $id,
					'coupon_status' => $now,
					'wanted_status' => $wanted,
				),
				$data
			)
		);
	}

	/**
	 * The status is what the coupon has after an error during its save.
	 */
	private static function coupon_failed_message( \Throwable $failed, string $now ): string {
		if ( $failed instanceof \WC_Data_Exception ) {
			/* translators: 1: error message, 2: status the coupon has */
			return sprintf( __( 'WooCommerce reported an error after it saved the coupon: %1$s Its status is %2$s.', 'site-switchboard' ), $failed->getMessage(), self::status_name( $now ) );
		}
		/* translators: %s: status the coupon has */
		return sprintf( __( 'An error came up while the coupon was saved. Its status is %s.', 'site-switchboard' ), self::status_name( $now ) );
	}

	/**
	 * Another plugin's error is written for developers. The adapter puts the
	 * error data in the PHP log and leaves it out of the answer to the agent.
	 *
	 * @return array<string,string>
	 */
	private static function coupon_failed_data( ?\Throwable $failed ): array {
		return null === $failed || $failed instanceof \WC_Data_Exception ? array() : array( 'exception_message' => get_class( $failed ) . ': ' . $failed->getMessage() );
	}

	private static function coupon_status_message( string $wanted, string $now ): string {
		/* translators: 1: status the coupon has, 2: status that was asked for */
		return sprintf( __( 'The coupon was saved, but its status is %1$s, not %2$s. Setting it again did not help, so another plugin may be changing it. Tell the site owner.', 'site-switchboard' ), self::status_name( $now ), self::status_name( $wanted ) );
	}

	/**
	 * @param mixed $before
	 */
	public static function restore_coupon( string $object_id, $before ): bool {
		$id = (int) $object_id;
		if ( $id <= 0 || 'shop_coupon' !== get_post_type( $id ) ) {
			return false;
		}
		$coupon = new \WC_Coupon( $id );
		if ( null === $before ) {
			if ( ! EMPTY_TRASH_DAYS ) {
				return Journal::refuse( Journal::ERROR_TRASH_OFF );
			}
			$coupon->delete( false );
			self::forget_coupon_codes();
			return in_array( self::coupon_status_now( $id ), array( '', 'trash' ), true );
		}
		if ( ! is_array( $before ) ) {
			return false;
		}
		if ( array_key_exists( 'code', $before ) && wc_get_coupon_id_by_code( (string) $before['code'], $id ) ) {
			return Journal::refuse( Journal::ERROR_CODE_IN_USE );
		}
		try {
			foreach ( array(
				'code'                 => 'set_code',
				'status'               => 'set_status',
				'discount_type'        => 'set_discount_type',
				'amount'               => 'set_amount',
				'usage_limit'          => 'set_usage_limit',
				'usage_limit_per_user' => 'set_usage_limit_per_user',
			) as $key => $setter ) {
				if ( array_key_exists( $key, $before ) ) {
					$coupon->$setter( $before[ $key ] );
				}
			}
			if ( array_key_exists( 'expires', $before ) ) {
				$coupon->set_date_expires( '' === (string) $before['expires'] ? null : (string) $before['expires'] );
			}
			foreach ( array(
				'product_ids'                 => 'set_product_ids',
				'excluded_product_ids'        => 'set_excluded_product_ids',
				'product_categories'          => 'set_product_categories',
				'excluded_product_categories' => 'set_excluded_product_categories',
				'email_restrictions'          => 'set_email_restrictions',
			) as $key => $setter ) {
				if ( array_key_exists( $key, $before ) ) {
					$coupon->$setter( (array) $before[ $key ] );
				}
			}
			$wanted = (string) $coupon->get_status( 'edit' );
			$now    = self::save_coupon( $coupon );
			if ( $now !== $wanted ) {
				$reasons = array(
					'publish' => Journal::ERROR_COUPON_PUBLISHED,
					'future'  => Journal::ERROR_COUPON_SCHEDULED,
				);
				return Journal::refuse( $reasons[ $now ] ?? Journal::ERROR_COUPON_UNPUBLISHED );
			}
			return true;
		} catch ( \WC_Data_Exception $e ) {
			return false;
		}
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{apply:callable,drops:bool,status:string,money:bool}|\WP_Error
	 */
	private static function coupon_changes( \WC_Coupon $coupon, array $input ) {
		$apply   = array();
		$drops   = false;
		$confirm = ! empty( $input['confirm_replace'] );
		$status  = (string) $coupon->get_status( 'edit' );
		$type    = (string) $coupon->get_discount_type( 'edit' );

		if ( array_key_exists( 'code', $input ) ) {
			$code = wc_format_coupon_code( sanitize_text_field( (string) $input['code'] ) );
			if ( '' === $code ) {
				return Support::error( 'bad_value', __( 'The code cannot be empty.', 'site-switchboard' ) );
			}
			if ( wc_get_coupon_id_by_code( $code, $coupon->get_id() ) ) {
				return Support::error( 'duplicate_code', __( 'Another coupon already uses this code.', 'site-switchboard' ), 409 );
			}
			$apply[] = static function ( \WC_Coupon $coupon ) use ( $code ): void {
				$coupon->set_code( $code );
			};
		}

		if ( array_key_exists( 'discount_type', $input ) ) {
			$type = (string) $input['discount_type'];
			if ( ! array_key_exists( $type, wc_get_coupon_types() ) ) {
				return Support::error( 'bad_value', __( 'Unknown discount_type.', 'site-switchboard' ) );
			}
		}
		$amount = array_key_exists( 'amount', $input ) ? trim( (string) $input['amount'] ) : (string) $coupon->get_amount( 'edit' );
		if ( array_key_exists( 'discount_type', $input ) || array_key_exists( 'amount', $input ) ) {
			if ( ! WooCommerce::is_plain_decimal( $amount ) || ( 'percent' === $type && (float) $amount > 100 ) ) {
				return Support::error( 'bad_amount', __( 'amount must be a number of 0 or more, and 100 or less for a percentage.', 'site-switchboard' ) );
			}
			$apply[] = static function ( \WC_Coupon $coupon ) use ( $type, $amount ): void {
				$coupon->set_discount_type( $type );
				$coupon->set_amount( $amount );
			};
		}

		if ( array_key_exists( 'expires', $input ) ) {
			$expires = self::date( $input['expires'], 'expires', '00:00:00' );
			if ( is_wp_error( $expires ) ) {
				return $expires;
			}
			$apply[] = static function ( \WC_Coupon $coupon ) use ( $expires ): void {
				$coupon->set_date_expires( $expires );
			};
		}

		foreach ( array(
			'usage_limit'          => 'set_usage_limit',
			'usage_limit_per_user' => 'set_usage_limit_per_user',
		) as $key => $setter ) {
			if ( array_key_exists( $key, $input ) ) {
				$value   = max( 0, (int) $input[ $key ] );
				$apply[] = static function ( \WC_Coupon $coupon ) use ( $setter, $value ): void {
					$coupon->$setter( $value );
				};
			}
		}

		$lists = array(
			'product_ids'                 => array( 'set_product_ids', 'get_product_ids', null ),
			'excluded_product_ids'        => array( 'set_excluded_product_ids', 'get_excluded_product_ids', null ),
			'product_categories'          => array( 'set_product_categories', 'get_product_categories', 'product_cat' ),
			'excluded_product_categories' => array( 'set_excluded_product_categories', 'get_excluded_product_categories', 'product_cat' ),
		);
		foreach ( $lists as $key => $def ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$current = WooCommerce::sorted_ids( $coupon->{$def[1]}( 'edit' ) );
			$result  = self::patch( $current, self::int_spec( $input[ $key ] ), $confirm, $key );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$list = self::ints( $result['list'] );
			foreach ( array_diff( $list, $current ) as $item ) {
				$exists = null === $def[2] ? in_array( get_post_type( $item ), array( 'product', 'product_variation' ), true ) : ( get_term( $item, $def[2] ) && ! is_wp_error( get_term( $item, $def[2] ) ) );
				if ( ! $exists ) {
					/* translators: 1: ID, 2: field name */
					return Support::error( 'bad_id', sprintf( __( '%1$d is not a valid entry for %2$s.', 'site-switchboard' ), $item, $key ) );
				}
			}
			$drops   = $drops || $result['drops'];
			$setter  = $def[0];
			$apply[] = static function ( \WC_Coupon $coupon ) use ( $setter, $list ): void {
				$coupon->$setter( $list );
			};
		}

		if ( array_key_exists( 'email_restrictions', $input ) ) {
			$current = array_values( array_map( 'strval', $coupon->get_email_restrictions( 'edit' ) ) );
			$spec    = $input['email_restrictions'];
			if ( is_array( $spec ) ) {
				foreach ( $spec as $op => $items ) {
					if ( is_array( $items ) ) {
						$items = Redact::resolve_emails( $items, $current );
						if ( is_wp_error( $items ) ) {
							return $items;
						}
						$spec[ $op ] = array_map( 'strtolower', $items );
						foreach ( $spec[ $op ] as $email ) {
							if ( ! is_email( $email ) ) {
								return Support::error( 'bad_email', __( 'email_restrictions holds an address that is not valid.', 'site-switchboard' ) );
							}
						}
					}
				}
			}
			$result = self::patch( $current, $spec, $confirm, 'email_restrictions' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$drops   = $drops || $result['drops'];
			$list    = array_map( 'strval', $result['list'] );
			$apply[] = static function ( \WC_Coupon $coupon ) use ( $list ): void {
				$coupon->set_email_restrictions( $list );
			};
		}

		if ( array_key_exists( 'status', $input ) ) {
			$new = (string) $input['status'];
			if ( ! in_array( $new, self::COUPON_STATUSES, true ) ) {
				return Support::error( 'bad_value', __( 'status must be publish or draft.', 'site-switchboard' ) );
			}
			$status  = $new;
			$apply[] = static function ( \WC_Coupon $coupon ) use ( $new ): void {
				$coupon->set_status( $new );
			};
		}

		if ( ! $apply ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}

		$run = static function ( \WC_Coupon $coupon ) use ( $apply ): void {
			foreach ( $apply as $step ) {
				$step( $coupon );
			}
		};
		return array(
			'apply'  => $run,
			'drops'  => $drops,
			'status' => $status,
			'money'  => self::touches_money( $coupon, $run, self::COUPON_MONEY ),
		);
	}

	private static function coupons_off(): \WP_Error {
		return Support::error( 'coupons_disabled', __( 'Coupons are turned off in the WooCommerce settings, so they cannot be created or changed here.', 'site-switchboard' ), 409 );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_coupon( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['coupon_id'] ?? 0 );
		if ( ! wc_coupons_enabled() ) {
			return self::coupons_off();
		}
		if ( null === self::coupon_snapshot( $id ) ) {
			return Support::not_found( 'coupon' );
		}
		$coupon  = new \WC_Coupon( $id );
		$changes = self::coupon_changes( $coupon, $input );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		$current_status = (string) $coupon->get_status( 'edit' );

		return array(
			'id'          => (string) $id,
			'destructive' => self::needs_approval( $current_status, $changes['status'], $changes['drops'], self::COUPON_LIVE, $changes['money'] ),
			'snapshot'    => static function () use ( $id ) {
				return self::coupon_snapshot( $id );
			},
			'version'     => static function () use ( $id ) {
				return self::coupon_version( $id );
			},
			'current'     => static function () use ( $id ) {
				return self::coupon_row( $id );
			},
			'mutate'      => static function () use ( $id, $changes ) {
				$coupon = new \WC_Coupon( $id );
				$was    = self::coupon_schedule( $id );
				$wanted = $changes['status'];
				$failed = null;
				try {
					$changes['apply']( $coupon );
					$now = self::save_coupon( $coupon, $was );
				} catch ( \Throwable $e ) {
					// The error can come from a hook that runs once the coupon is saved.
					$failed = $e;
					$now    = self::coupon_status_now( $id );
				}
				$data = self::coupon_failed_data( $failed );
				$due  = self::was_due( $was );
				if ( self::went_live_unapproved( $was['post_status'], $wanted, $now, $due ) ) {
					// A person approved hiding it, or set its schedule.
					$target = in_array( $wanted, self::COUPON_ON_SALE, true ) ? $was : array( 'post_status' => $wanted );
					$after  = self::unpublish_coupon( 'update-woo-coupon', $id, $target );
					return self::coupon_status_error( $id, $wanted, $after, self::unapproved_coupon_message( $now, $target['post_status'], $after ), $data );
				}
				if ( $failed instanceof \WC_Data_Exception ) {
					return Support::error( 'woo_rejected', $failed->getMessage() );
				}
				if ( null !== $failed ) {
					return self::coupon_status_error( $id, $wanted, $now, self::coupon_failed_message( $failed, $now ), $data );
				}
				if ( $now !== $wanted && ! ( $due && 'future' === $wanted && 'publish' === $now ) ) {
					return self::coupon_status_error( $id, $wanted, $now, self::coupon_status_message( $wanted, $now ) );
				}
				return self::coupon_row( $id );
			},
		);
	}

	/**
	 * create-woo-coupon's input as a change to an empty coupon.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function new_coupon_fields( array $input ): array {
		$fields = array_intersect_key( $input, array_flip( array( 'code', 'discount_type', 'amount', 'expires', 'usage_limit', 'usage_limit_per_user' ) ) );
		foreach ( self::COUPON_LISTS as $key ) {
			if ( ! empty( $input[ $key ] ) ) {
				$fields[ $key ] = array( 'set' => self::ints( $input[ $key ] ) );
			}
		}
		if ( ! empty( $input['email_restrictions'] ) ) {
			$fields['email_restrictions'] = array( 'set' => array_map( 'strval', (array) $input['email_restrictions'] ) );
		}
		$fields['status'] = (string) ( $input['status'] ?? 'draft' );
		return $fields;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_coupon( $input = null ) {
		$input = Support::arr( $input );
		if ( ! wc_coupons_enabled() ) {
			return self::coupons_off();
		}
		$status = (string) ( $input['status'] ?? 'draft' );
		$fields = self::new_coupon_fields( $input );

		$coupon  = new \WC_Coupon();
		$changes = self::coupon_changes( $coupon, $fields );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		$denied = Write::guard( Registry::PREFIX . 'create-woo-coupon', $input, self::needs_approval( 'draft', $status, false, self::COUPON_LIVE ) );
		if ( $denied ) {
			return $denied;
		}

		$made = Write::create(
			Registry::PREFIX . 'create-woo-coupon',
			'woo_coupon',
			'shop_coupon',
			static function ( int $id ) {
				return self::coupon_snapshot( $id );
			},
			static function () use ( $coupon, $changes, $status ) {
				return self::save_new_coupon( $coupon, $changes['apply'], $status );
			}
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		return array_merge( self::coupon_row( $made['id'] ), array( 'change_id' => $made['change_id'] ) );
	}

	/**
	 * @return int|\WP_Error
	 */
	private static function save_new_coupon( \WC_Coupon $coupon, callable $apply, string $status ) {
		$failed = null;
		try {
			$apply( $coupon );
			$now = self::save_coupon( $coupon );
		} catch ( \Throwable $e ) {
			$failed = $e;
		}
		$data = self::coupon_failed_data( $failed );
		$id   = (int) $coupon->get_id();
		if ( $id <= 0 ) {
			if ( $failed instanceof \WC_Data_Exception ) {
				return Support::error( 'woo_rejected', $failed->getMessage() );
			}
			$message = null === $failed
				? __( 'WooCommerce did not save the coupon.', 'site-switchboard' )
				: __( 'An error came up while the coupon was saved. Check whether the coupon exists before you try again.', 'site-switchboard' );
			return new \WP_Error( 'site_switchboard_create_failed', $message, array( 'status' => 500 ) + $data );
		}
		if ( null === $failed ) {
			$message = self::coupon_status_message( $status, $now );
		} else {
			$now     = self::coupon_status_now( $id );
			$message = self::coupon_failed_message( $failed, $now );
		}
		if ( self::went_live_unapproved( '', $status, $now, false ) ) {
			$was     = $now;
			$now     = self::unpublish_coupon( 'create-woo-coupon', $id, array( 'post_status' => 'trash' ) );
			$message = self::unapproved_coupon_message( $was, 'trash', $now );
		}
		return null !== $failed || $now !== $status ? self::coupon_status_error( $id, $status, $now, $message, $data ) : $id;
	}

	/**
	 * What a product change will leave, from reads only.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_product( $input = null ): ?array {
		$input   = Support::arr( $input );
		$product = WooCommerce::product( (int) ( $input['product_id'] ?? 0 ) );
		if ( null === $product || $product->is_type( 'variation' ) ) {
			return null;
		}
		$changes = self::product_changes( $product, $input );
		$after   = is_wp_error( $changes ) ? null : self::dry_run( $product, $changes['apply'] );
		if ( ! $after instanceof \WC_Product ) {
			return null;
		}
		return array(
			'kind'  => 'woo_product',
			'title' => sprintf(
				/* translators: %s: product name */
				__( 'Change product %s', 'site-switchboard' ),
				Support::text( (string) $after->get_name( 'edit' ) )
			),
			'facts' => array_merge(
				array(
					array( __( 'Product', 'site-switchboard' ), self::arrow( self::item_label( $product ), self::item_label( $after ) ) ),
					array( __( 'Visible to visitors now', 'site-switchboard' ), self::visible( $product ) ),
				),
				self::product_facts( $product, $after )
			),
			'lists' => array(
				array( __( 'Fields changed', 'site-switchboard' ), self::fields_in( $input, array( 'product_id', 'confirm_replace' ) ) ),
			),
		);
	}

	/**
	 * What a change of one product's price, stock or status will leave, from
	 * reads only.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_field( $input = null ): ?array {
		$input   = Support::arr( $input );
		$product = WooCommerce::product( (int) ( $input['product_id'] ?? 0 ) );
		if ( null === $product ) {
			return null;
		}
		if ( array_key_exists( 'status', $input ) ) {
			$status = (string) $input['status'];
			$apply  = static function ( \WC_Product $product ) use ( $status ): void {
				$product->set_status( $status );
			};
			/* translators: %s: product name */
			$title = __( 'Change the status of %s', 'site-switchboard' );
		} elseif ( array_intersect( WooCommerce::STOCK_DATA, array_keys( $input ) ) ) {
			$apply = WooCommerce::stock_setter( $product, $input );
			/* translators: %s: product name */
			$title = __( 'Change the stock of %s', 'site-switchboard' );
		} else {
			$apply = WooCommerce::price_setter( $product, $input );
			/* translators: %s: product name */
			$title = __( 'Change the price of %s', 'site-switchboard' );
		}
		$after = is_wp_error( $apply ) ? null : self::dry_run( $product, $apply );
		if ( ! $after instanceof \WC_Product ) {
			return null;
		}
		return array(
			'kind'  => 'woo_product',
			'title' => sprintf( $title, self::item_label( $product ) ),
			'facts' => array_merge(
				array(
					array( __( 'Product', 'site-switchboard' ), self::item_label( $product ) ),
					array( __( 'Visible to visitors now', 'site-switchboard' ), self::visible( $product ) ),
				),
				self::product_facts( $product, $after )
			),
		);
	}

	private static function visible( \WC_Product $product ): string {
		$post = get_post( $product->get_id() );
		if ( $product->is_type( 'variation' ) ) {
			// A variation has no page of its own: it shows on its product's, unless switched off.
			$post = 'publish' === $post->post_status ? get_post( $product->get_parent_id() ) : null;
		}
		return PostPreview::visible( $post );
	}

	/**
	 * What a variation change will leave, from reads only.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_variation( $input = null ): ?array {
		$input     = Support::arr( $input );
		$variation = WooCommerce::product( (int) ( $input['variation_id'] ?? 0 ) );
		if ( null === $variation || ! $variation->is_type( 'variation' ) ) {
			return null;
		}
		$changes = self::variation_changes( $variation, $input );
		$after   = is_wp_error( $changes ) ? null : self::dry_run( $variation, $changes['apply'] );
		if ( ! $after instanceof \WC_Product ) {
			return null;
		}
		$parent = WooCommerce::product( (int) $variation->get_parent_id() );
		$facts  = array(
			array( __( 'Variation', 'site-switchboard' ), self::item_label( $variation ) ),
			array( __( 'Visible to visitors now', 'site-switchboard' ), self::visible( $variation ) ),
		);
		if ( null !== $parent ) {
			$facts[] = array( __( 'Product', 'site-switchboard' ), self::item_label( $parent ) . ', ' . self::status_name( (string) $parent->get_status( 'edit' ) ) );
		}
		return array(
			'kind'  => 'woo_product',
			'title' => sprintf(
				/* translators: %s: variation name */
				__( 'Change variation %s', 'site-switchboard' ),
				Support::text( (string) $variation->get_name( 'edit' ) )
			),
			'facts' => array_merge( $facts, self::product_facts( $variation, $after ) ),
			'lists' => array(
				array( __( 'Fields changed', 'site-switchboard' ), self::fields_in( $input, array( 'variation_id' ) ) ),
			),
		);
	}

	/**
	 * The coupon create-woo-coupon would make, from reads only.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_create_coupon( $input = null ): ?array {
		$input   = Support::arr( $input );
		$coupon  = new \WC_Coupon();
		$changes = self::coupon_changes( $coupon, self::new_coupon_fields( $input ) );
		$after   = is_wp_error( $changes ) ? null : self::dry_run( $coupon, $changes['apply'] );
		if ( ! $after instanceof \WC_Coupon ) {
			return null;
		}
		return self::coupon_preview(
			sprintf(
				/* translators: %s: coupon code */
				__( 'Create coupon %s', 'site-switchboard' ),
				(string) $after->get_code( 'edit' )
			),
			null,
			$after
		);
	}

	/**
	 * The coupon update-woo-coupon would leave, from reads only.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_update_coupon( $input = null ): ?array {
		$input = Support::arr( $input );
		$id    = (int) ( $input['coupon_id'] ?? 0 );
		if ( null === self::coupon_snapshot( $id ) ) {
			return null;
		}
		$coupon  = new \WC_Coupon( $id );
		$changes = self::coupon_changes( $coupon, $input );
		$after   = is_wp_error( $changes ) ? null : self::dry_run( $coupon, $changes['apply'] );
		if ( ! $after instanceof \WC_Coupon ) {
			return null;
		}
		return self::coupon_preview(
			sprintf(
				/* translators: %s: coupon code */
				__( 'Change coupon %s', 'site-switchboard' ),
				(string) $after->get_code( 'edit' )
			),
			$coupon,
			$after
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function coupon_preview( string $title, ?\WC_Coupon $before, \WC_Coupon $after ): array {
		$show  = static function ( callable $text ) use ( $before, $after ): string {
			return null === $before ? $text( $after ) : self::arrow( $text( $before ), $text( $after ) );
		};
		$types = wc_get_coupon_types();
		$facts = array(
			array(
				__( 'Code', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						return (string) $coupon->get_code( 'edit' );
					}
				),
			),
			array(
				__( 'Status', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						return self::status_name( (string) $coupon->get_status( 'edit' ) );
					}
				),
			),
			array(
				__( 'Discount type', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ) use ( $types ): string {
						$type = (string) $coupon->get_discount_type( 'edit' );
						return (string) ( $types[ $type ] ?? $type );
					}
				),
			),
			array(
				__( 'Amount', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						$amount = (string) $coupon->get_amount( 'edit' );
						return 'percent' === $coupon->get_discount_type( 'edit' ) ? $amount . '%' : self::price_text( $amount );
					}
				),
			),
			array(
				__( 'Usage limit', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						return self::limit_text( (int) $coupon->get_usage_limit( 'edit' ) );
					}
				),
			),
			array(
				__( 'Usage limit per customer', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						return self::limit_text( (int) $coupon->get_usage_limit_per_user( 'edit' ) );
					}
				),
			),
			array(
				__( 'Expires', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						$date = $coupon->get_date_expires( 'edit' );
						return $date ? $date->date_i18n( 'Y-m-d H:i' ) : __( 'Never', 'site-switchboard' );
					}
				),
			),
			array(
				__( 'Free shipping', 'site-switchboard' ),
				$show(
					static function ( \WC_Coupon $coupon ): string {
						return $coupon->get_free_shipping( 'edit' ) ? __( 'Yes', 'site-switchboard' ) : __( 'No', 'site-switchboard' );
					}
				),
			),
		);

		$lists = array();
		foreach ( array(
			'product_ids'                 => __( 'Products', 'site-switchboard' ),
			'excluded_product_ids'        => __( 'Excluded products', 'site-switchboard' ),
			'product_categories'          => __( 'Categories', 'site-switchboard' ),
			'excluded_product_categories' => __( 'Excluded categories', 'site-switchboard' ),
			'email_restrictions'          => __( 'Allowed emails', 'site-switchboard' ),
		) as $key => $label ) {
			$now     = self::restriction_items( $after, $key );
			$changed = null !== $before && Redact::unmasked(
				static function () use ( $before, $after, $key ): bool {
					return self::restriction_items( $before, $key ) !== self::restriction_items( $after, $key );
				}
			);
			if ( ! $now && ! $changed ) {
				continue;
			}
			/* translators: %s: name of a coupon restriction, such as Products */
			$lists[] = array( $changed ? sprintf( __( '%s (changed)', 'site-switchboard' ), $label ) : $label, $now );
		}
		if ( ! $lists ) {
			$lists[] = array( __( 'Restrictions', 'site-switchboard' ), array() );
		}

		return array(
			'kind'  => 'woo_coupon',
			'title' => $title,
			'facts' => $facts,
			'lists' => $lists,
		);
	}

	/**
	 * A coupon restriction as readable items. Addresses are masked unless the
	 * connection may see contact details.
	 *
	 * @return array<int,string>
	 */
	private static function restriction_items( \WC_Coupon $coupon, string $key ): array {
		$values = (array) $coupon->{'get_' . $key}( 'edit' );
		if ( 'email_restrictions' === $key ) {
			$masked = Redact::personal( array( 'email_restrictions' => array_values( array_map( 'strval', $values ) ) ) );
			$items  = array_map( 'strval', (array) $masked['email_restrictions'] );
			sort( $items );
			return $items;
		}
		$items = array();
		foreach ( WooCommerce::sorted_ids( $values ) as $id ) {
			if ( in_array( $key, array( 'product_categories', 'excluded_product_categories' ), true ) ) {
				$term    = get_term( $id, 'product_cat' );
				$name    = $term instanceof \WP_Term ? $term->name : '';
				$items[] = Support::text( $name ) . ' (#' . $id . ')';
				continue;
			}
			$items[] = Support::text( (string) get_the_title( $id ) ) . ' (#' . $id . ')';
		}
		return $items;
	}

	/**
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function product_facts( \WC_Product $before, \WC_Product $after ): array {
		// Saving works the stock status out from a tracked quantity; $after is a copy.
		if ( true === $after->get_manage_stock( 'edit' ) ) {
			$after->validate_props();
		}
		$facts = array(
			array( __( 'Regular price', 'site-switchboard' ), self::arrow( self::price_text( (string) $before->get_regular_price( 'edit' ) ), self::price_text( (string) $after->get_regular_price( 'edit' ) ) ) ),
			array( __( 'Sale price', 'site-switchboard' ), self::arrow( self::price_text( (string) $before->get_sale_price( 'edit' ) ), self::price_text( (string) $after->get_sale_price( 'edit' ) ) ) ),
		);
		$dates = self::arrow( self::sale_dates( $before ), self::sale_dates( $after ) );
		if ( __( 'none', 'site-switchboard' ) !== $dates ) {
			$facts[] = array( __( 'Sale dates', 'site-switchboard' ), $dates );
		}
		$facts[] = array( __( 'Stock', 'site-switchboard' ), self::arrow( self::stock_text( $before ), self::stock_text( $after ) ) );
		$backorders = wc_get_product_backorder_options();
		if ( $before->get_backorders( 'edit' ) !== $after->get_backorders( 'edit' ) ) {
			$was     = (string) $before->get_backorders( 'edit' );
			$now     = (string) $after->get_backorders( 'edit' );
			$facts[] = array( __( 'Backorders', 'site-switchboard' ), self::arrow( (string) ( $backorders[ $was ] ?? $was ), (string) ( $backorders[ $now ] ?? $now ) ) );
		}
		$facts[] = array( __( 'Status', 'site-switchboard' ), self::arrow( self::status_name( (string) $before->get_status( 'edit' ) ), self::status_name( (string) $after->get_status( 'edit' ) ) ) );
		return $facts;
	}

	private static function arrow( string $was, string $now ): string {
		return $was === $now ? $now : $was . ' → ' . $now;
	}

	private static function item_label( \WC_Product $product ): string {
		return Support::text( (string) $product->get_name( 'edit' ) ) . ' (#' . $product->get_id() . ')';
	}

	private static function price_text( string $price ): string {
		return '' === $price ? __( 'none', 'site-switchboard' ) : $price . ' ' . get_woocommerce_currency();
	}

	private static function limit_text( int $limit ): string {
		return $limit > 0 ? (string) $limit : __( 'Unlimited', 'site-switchboard' );
	}

	private static function sale_dates( \WC_Product $product ): string {
		$from = $product->get_date_on_sale_from( 'edit' );
		$to   = $product->get_date_on_sale_to( 'edit' );
		if ( ! $from && ! $to ) {
			return __( 'none', 'site-switchboard' );
		}
		return ( $from ? $from->date_i18n( 'Y-m-d H:i' ) : '…' ) . ' – ' . ( $to ? $to->date_i18n( 'Y-m-d H:i' ) : '…' );
	}

	private static function stock_text( \WC_Product $product ): string {
		$manage = $product->get_manage_stock( 'edit' );
		if ( 'parent' === $manage ) {
			return __( 'Follows the parent product', 'site-switchboard' );
		}
		$status  = (string) $product->get_stock_status( 'edit' );
		$options = wc_get_product_stock_status_options();
		$label   = (string) ( $options[ $status ] ?? $status );
		if ( true !== $manage ) {
			return $label;
		}
		/* translators: 1: stock status such as In stock, 2: quantity */
		return sprintf( __( '%1$s, quantity %2$s', 'site-switchboard' ), $label, (string) $product->get_stock_quantity( 'edit' ) );
	}

	private static function status_name( string $status ): string {
		$object = get_post_status_object( $status );
		return $object && isset( $object->label ) ? (string) $object->label : $status;
	}

	/**
	 * @param array<string,mixed> $input
	 * @param array<int,string>   $skip
	 * @return array<int,string>
	 */
	private static function fields_in( array $input, array $skip ): array {
		return array_values( array_diff( array_map( 'strval', array_keys( $input ) ), array_merge( $skip, array( 'expected' ) ) ) );
	}
}
