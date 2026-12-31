<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\ObjectLock;
use RebelCode\SiteSwitchboard\Safety\Unfinished;
use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

final class WooCommerceBulk {

	public const MAX_ITEMS = 500;

	public const BATCH_TYPE = 'woo_bulk';

	private const PREVIEW_SECONDS = 1800;
	private const APPROVAL_ROWS   = 20;
	private const STATUSES        = array( 'publish', 'draft', 'pending', 'private' );
	private const PRICE_MODES     = array( 'set', 'increase_percent', 'decrease_percent', 'increase_amount', 'decrease_amount' );
	private const STOCK_MODES     = array( 'set', 'add', 'subtract' );
	private const STOCK_STATE     = array( 'manage_stock', 'stock', 'stock_status', 'backorders' );

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities(): array {
		$selection = array(
			'product_ids'        => array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'description' => __( 'Product or variation IDs.', 'site-switchboard' ),
			),
			'categories'         => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Product category slugs.', 'site-switchboard' ),
			),
			'tags'               => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Product tag slugs.', 'site-switchboard' ),
			),
			'skus'               => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Exact SKUs of products or variations.', 'site-switchboard' ),
			),
			'search'             => array(
				'type'        => 'string',
				'description' => __( 'A search term for product names, descriptions and SKUs.', 'site-switchboard' ),
			),
			'include_variations' => array(
				'type'        => 'boolean',
				'description' => __( 'Also select the variations of every variable product in the selection. Defaults to true.', 'site-switchboard' ),
			),
		);
		$confirm   = array(
			'confirm' => array(
				'type'        => 'boolean',
				'description' => __( 'Apply the change. Needs the token from the preview.', 'site-switchboard' ),
			),
			'token'   => array(
				'type'        => 'string',
				'description' => __( 'The token the preview returned. It only works for the same selection and the same change, and only while the selected products and the values it changes stay as they were.', 'site-switchboard' ),
			),
		);
		$date      = array(
			'type'        => 'string',
			'description' => __( 'YYYY-MM-DD or a full date and time in the site timezone. Empty clears it.', 'site-switchboard' ),
		);

		return array(
			'bulk-update-prices' => array(
				'label'        => __( 'Bulk update WooCommerce prices', 'site-switchboard' ),
				'description'  => sprintf(
					/* translators: %d: maximum number of items */
					__( 'Change the regular or sale price of many products and variations at once. Select by product_ids, categories, tags, skus or search (several selectors must all match; at most %d items). mode is set, increase_percent, decrease_percent, increase_amount or decrease_amount, with a value. field is regular_price (default) or sale_price; a sale price changes relative to the current sale price, or to the regular price when there is none. Round with round_decimals, or round_ending such as .99 for the nearest price with that ending. sale_from and sale_to schedule the sale; clear_sale ends it. Variable products are skipped and their variations used. Two steps: a call without confirm only previews every item as old to new price, with the skipped ones and why, and returns a token. Repeat the same call with confirm true and the token to apply it; the token expires, and is refused if the selected products, their status or their prices changed since the preview. Stock sold in between does not matter. Changing published products waits for the site owner\'s approval. Every change is recorded: the site owner can undo single products or the whole batch (batch_id).', 'site-switchboard' ),
					self::MAX_ITEMS
				),
				'input'        => array_merge(
					$selection,
					array(
						'field'          => array(
							'type' => 'string',
							'enum' => array( 'regular_price', 'sale_price' ),
						),
						'mode'           => array(
							'type' => 'string',
							'enum' => self::PRICE_MODES,
						),
						'value'          => array(
							'type'        => 'number',
							'minimum'     => 0,
							'description' => __( 'A price for set, a percentage for the percent modes, an amount for the amount modes.', 'site-switchboard' ),
						),
						'round_decimals' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 4,
						),
						'round_ending'   => array(
							'type'        => 'string',
							'description' => __( 'Round to the nearest price ending in this, such as .99 or .95.', 'site-switchboard' ),
						),
						'sale_from'      => $date,
						'sale_to'        => $date,
						'clear_sale'     => array(
							'type'        => 'boolean',
							'description' => __( 'End the sale: empties the sale price and the sale dates. Cannot be combined with mode.', 'site-switchboard' ),
						),
					),
					$confirm
				),
				'execute'      => array( __CLASS__, 'bulk_prices' ),
				'preview'      => array( __CLASS__, 'preview_prices' ),
				'permission'   => array( __CLASS__, 'can_bulk_edit' ),
				'risk'         => 'write',
				'object_type'  => 'woo_product',
				'self_guarded' => true,
			),
			'bulk-update-stock'  => array(
				'label'        => __( 'Bulk update WooCommerce stock', 'site-switchboard' ),
				'description'  => sprintf(
					/* translators: %d: maximum number of items */
					__( 'Change the stock of many products and variations at once. Select by product_ids, categories, tags, skus or search (several selectors must all match; at most %d items). mode is set, add or subtract, with a quantity, for products that track stock. manage_stock true starts tracking (with a mode and quantity), false stops it. stock_status applies to products that do not track stock. A result below zero is skipped. Two steps: a call without confirm only previews every item as old to new, with the skipped ones and why, and returns a token. Repeat the same call with confirm true and the token to apply it; the token expires, and is refused if anything in the selection changed since the preview. Changing published products waits for the site owner\'s approval. Every change is recorded: the site owner can undo single products or the whole batch (batch_id).', 'site-switchboard' ),
					self::MAX_ITEMS
				),
				'input'        => array_merge(
					$selection,
					array(
						'mode'         => array(
							'type' => 'string',
							'enum' => self::STOCK_MODES,
						),
						'quantity'     => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'manage_stock' => array( 'type' => 'boolean' ),
						'stock_status' => array(
							'type' => 'string',
							'enum' => array( 'instock', 'outofstock', 'onbackorder' ),
						),
					),
					$confirm
				),
				'execute'      => array( __CLASS__, 'bulk_stock' ),
				'preview'      => array( __CLASS__, 'preview_stock' ),
				'permission'   => array( __CLASS__, 'can_bulk_edit' ),
				'risk'         => 'write',
				'object_type'  => 'woo_product',
				'self_guarded' => true,
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_bulk_edit( $input = null ): bool {
		return current_user_can( 'edit_products' );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function bulk_prices( $input = null ) {
		$input  = Support::arr( $input );
		$params = self::price_params( $input );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		return self::run(
			'bulk-update-prices',
			$input,
			static function ( \WC_Product $product ) use ( $params ) {
				return self::evaluate_price( $product, $params );
			}
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function bulk_stock( $input = null ) {
		$input  = Support::arr( $input );
		$params = self::stock_params( $input );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		return self::run(
			'bulk-update-stock',
			$input,
			static function ( \WC_Product $product ) use ( $params ) {
				return self::evaluate_stock( $product, $params );
			}
		);
	}

	/**
	 * What a confirmed bulk price change will do, for its approval request.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_prices( $input = null ): ?array {
		$input  = Support::arr( $input );
		$params = self::price_params( $input );
		if ( is_wp_error( $params ) ) {
			return null;
		}
		return self::approval_preview(
			__( 'Bulk price change', 'site-switchboard' ),
			$input,
			static function ( \WC_Product $product ) use ( $params ) {
				return self::evaluate_price( $product, $params );
			}
		);
	}

	/**
	 * What a confirmed bulk stock change will do, for its approval request.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_stock( $input = null ): ?array {
		$input  = Support::arr( $input );
		$params = self::stock_params( $input );
		if ( is_wp_error( $params ) ) {
			return null;
		}
		return self::approval_preview(
			__( 'Bulk stock change', 'site-switchboard' ),
			$input,
			static function ( \WC_Product $product ) use ( $params ) {
				return self::evaluate_stock( $product, $params );
			}
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	private static function approval_preview( string $title, array $input, callable $evaluate ): ?array {
		$plan = self::plan( $input, $evaluate );
		if ( is_wp_error( $plan ) ) {
			return null;
		}
		$count = count( $plan['items'] );
		$live  = count(
			array_filter(
				$plan['items'],
				static function ( array $item ): bool {
					return ! empty( $item['live'] );
				}
			)
		);
		$rows  = array();
		foreach ( array_slice( $plan['items'], 0, self::APPROVAL_ROWS ) as $item ) {
			$rows[] = $item['name'] . ': ' . self::change_text( (array) $item['changes'] );
		}
		if ( $count > count( $rows ) ) {
			/* translators: %d: number of products not listed */
			$rows[] = sprintf( __( 'and %d more', 'site-switchboard' ), $count - count( $rows ) );
		}
		return array(
			'kind'  => 'woo_bulk',
			'title' => $title,
			'facts' => array(
				array( __( 'Products to change', 'site-switchboard' ), (string) $count ),
				array( __( 'Of those live', 'site-switchboard' ), (string) $live ),
				array( __( 'Skipped', 'site-switchboard' ), (string) count( $plan['skipped'] ) ),
			),
			'lists' => array( array( __( 'Changes', 'site-switchboard' ), $rows ) ),
		);
	}

	/**
	 * @param array<string,array{from:mixed,to:mixed}> $changes
	 */
	private static function change_text( array $changes ): string {
		$labels = array(
			'regular_price'  => __( 'regular price', 'site-switchboard' ),
			'sale_price'     => __( 'sale price', 'site-switchboard' ),
			'sale_from'      => __( 'sale from', 'site-switchboard' ),
			'sale_to'        => __( 'sale to', 'site-switchboard' ),
			'manage_stock'   => __( 'tracked', 'site-switchboard' ),
			'stock_quantity' => __( 'quantity', 'site-switchboard' ),
			'stock_status'   => __( 'stock status', 'site-switchboard' ),
		);
		$show   = static function ( $value ): string {
			if ( is_bool( $value ) ) {
				return $value ? __( 'yes', 'site-switchboard' ) : __( 'no', 'site-switchboard' );
			}
			return null === $value || '' === $value ? __( 'none', 'site-switchboard' ) : (string) $value;
		};
		$parts  = array();
		foreach ( $changes as $key => $change ) {
			$text    = $show( $change['from'] ?? null ) . ' → ' . $show( $change['to'] ?? null );
			$parts[] = 1 === count( $changes ) ? $text : ( $labels[ $key ] ?? (string) $key ) . ' ' . $text;
		}
		return implode( ', ', $parts );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function price_params( array $input ) {
		$clear     = ! empty( $input['clear_sale'] );
		$mode      = isset( $input['mode'] ) ? (string) $input['mode'] : '';
		$has_dates = array_key_exists( 'sale_from', $input ) || array_key_exists( 'sale_to', $input );
		$field     = isset( $input['field'] ) ? (string) $input['field'] : 'regular_price';

		if ( '' === $mode && ! $clear && ! $has_dates ) {
			return Support::error( 'nothing_to_change', __( 'Pass mode and value, sale_from or sale_to, or clear_sale.', 'site-switchboard' ) );
		}
		if ( $clear && ( '' !== $mode || $has_dates ) ) {
			return Support::error( 'bad_value', __( 'clear_sale ends the sale, so it cannot be combined with mode, sale_from or sale_to.', 'site-switchboard' ) );
		}
		if ( ! in_array( $field, array( 'regular_price', 'sale_price' ), true ) ) {
			return Support::error( 'bad_value', __( 'field must be regular_price or sale_price.', 'site-switchboard' ) );
		}
		if ( '' !== $mode ) {
			if ( ! in_array( $mode, self::PRICE_MODES, true ) ) {
				return Support::error( 'bad_value', __( 'mode must be set, increase_percent, decrease_percent, increase_amount or decrease_amount.', 'site-switchboard' ) );
			}
			if ( ! isset( $input['value'] ) || ! is_numeric( $input['value'] ) || (float) $input['value'] < 0 ) {
				return Support::error( 'bad_value', __( 'value must be a number of zero or more.', 'site-switchboard' ) );
			}
		}

		$ending = isset( $input['round_ending'] ) ? trim( (string) $input['round_ending'] ) : '';
		if ( '' !== $ending && 1 !== preg_match( '/^\.\d{2}$/', $ending ) ) {
			return Support::error( 'bad_value', __( 'round_ending must look like .99 or .95.', 'site-switchboard' ) );
		}
		$decimals = isset( $input['round_decimals'] ) ? max( 0, min( 4, (int) $input['round_decimals'] ) ) : wc_get_price_decimals();

		$dates = array();
		foreach ( array(
			'sale_from' => '00:00:00',
			'sale_to'   => '23:59:59',
		) as $key => $time ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$date = WooCommerceWrites::date( $input[ $key ], $key, $time );
			if ( is_wp_error( $date ) ) {
				return $date;
			}
			$dates[ $key ] = null === $date ? '' : $date;
		}
		if ( ! empty( $dates['sale_from'] ) && ! empty( $dates['sale_to'] ) && strtotime( $dates['sale_to'] ) < strtotime( $dates['sale_from'] ) ) {
			return Support::error( 'bad_date', __( 'sale_to is before sale_from.', 'site-switchboard' ) );
		}

		return array(
			'clear'    => $clear,
			'mode'     => $mode,
			'value'    => '' === $mode ? 0.0 : (float) $input['value'],
			'field'    => $field,
			'decimals' => '' !== $ending ? 2 : $decimals,
			'ending'   => $ending,
			'dates'    => $dates,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function stock_params( array $input ) {
		$mode   = isset( $input['mode'] ) ? (string) $input['mode'] : '';
		$manage = array_key_exists( 'manage_stock', $input ) ? (bool) $input['manage_stock'] : null;
		$status = isset( $input['stock_status'] ) ? (string) $input['stock_status'] : '';

		if ( '' !== $mode && ! in_array( $mode, self::STOCK_MODES, true ) ) {
			return Support::error( 'bad_value', __( 'mode must be set, add or subtract.', 'site-switchboard' ) );
		}
		if ( '' !== $mode && ! isset( $input['quantity'] ) ) {
			return Support::error( 'bad_value', __( 'mode needs a quantity.', 'site-switchboard' ) );
		}
		if ( '' === $mode && isset( $input['quantity'] ) ) {
			return Support::error( 'bad_value', __( 'quantity needs a mode: set, add or subtract.', 'site-switchboard' ) );
		}
		if ( '' === $mode && null === $manage && '' === $status ) {
			return Support::error( 'nothing_to_change', __( 'Pass mode and quantity, manage_stock or stock_status.', 'site-switchboard' ) );
		}
		if ( true === $manage && '' === $mode ) {
			return Support::error( 'bad_value', __( 'Starting stock tracking needs a mode and quantity.', 'site-switchboard' ) );
		}
		if ( false === $manage && '' !== $mode ) {
			return Support::error( 'bad_value', __( 'A quantity cannot be set while stock tracking is turned off.', 'site-switchboard' ) );
		}

		return array(
			'mode'     => $mode,
			'quantity' => isset( $input['quantity'] ) ? max( 0, (int) $input['quantity'] ) : 0,
			'manage'   => $manage,
			'status'   => $status,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function run( string $ability, array $input, callable $evaluate ) {
		$plan = self::plan( $input, $evaluate );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$digest = self::digest( $ability, $input, $plan );
		if ( empty( $input['confirm'] ) ) {
			return self::preview( $ability, $plan, $digest );
		}

		if ( empty( $input['token'] ) ) {
			return Support::error( 'preview_required', __( 'Run the call without confirm first and pass the token it returns.', 'site-switchboard' ) );
		}
		$refused = self::check_token( $ability, $digest, (string) $input['token'] );
		if ( $refused ) {
			return $refused;
		}
		if ( ! $plan['items'] ) {
			return Support::error( 'nothing_to_change', __( 'Nothing in the selection would change.', 'site-switchboard' ) );
		}

		return ObjectLock::hold(
			self::item_keys( array_column( $plan['items'], 'id' ) ),
			static function () use ( $ability, $input, $evaluate, $digest ) {
				// Worked out again from what is stored now that nobody else can change it.
				$plan = self::plan( $input, $evaluate );
				if ( is_wp_error( $plan ) ) {
					return $plan;
				}
				if ( ! hash_equals( $digest, self::digest( $ability, $input, $plan ) ) ) {
					return self::changed_error();
				}
				$denied = Write::guard( Registry::PREFIX . $ability, $input, $plan['live'], false, count( $plan['items'] ) + 1 );
				return $denied ?? self::apply( $ability, $plan );
			}
		);
	}

	/**
	 * @param array<int,int|string> $product_ids
	 * @return array<int,string>
	 */
	private static function item_keys( array $product_ids ): array {
		return array_map(
			static function ( $id ): string {
				return ObjectLock::key( 'woo_product', (string) $id );
			},
			$product_ids
		);
	}

	/**
	 * What a preview's token stands for: the call, what it changes and the
	 * products as they are.
	 *
	 * @param array<string,mixed> $input
	 * @param array<string,mixed> $plan
	 */
	private static function digest( string $ability, array $input, array $plan ): string {
		$state = $plan['state'];
		if ( 'bulk-update-prices' === $ability ) {
			foreach ( $state as $i => $product ) {
				// A sale doesn't move a price; a selection it changes still shows in the list of products.
				$state[ $i ] = array_diff_key( $product, array_flip( self::STOCK_STATE ) );
			}
		}
		$changes = wp_list_pluck( $plan['items'], 'changes', 'id' );
		return hash( 'sha256', Write::exact( array( $ability, self::canonical( $input ), $state, $changes, $plan['missing'] ) ) );
	}

	/**
	 * Resolves the selection and works out each item's change. Nothing is written.
	 *
	 * @param array<string,mixed> $input
	 * @return array{items:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>,missing:array<int,array<string,mixed>>,state:array<int,array<string,mixed>>,live:bool}|\WP_Error
	 */
	private static function plan( array $input, callable $evaluate ) {
		$selection = self::select( $input );
		if ( is_wp_error( $selection ) ) {
			return $selection;
		}

		$items   = array();
		$skipped = array();
		$state   = array();
		$live    = false;
		foreach ( $selection['products'] as $product ) {
			$state[] = self::state_of( $product );
			$row     = self::describe( $product );
			$result  = self::unavailable( $product ) ?? $evaluate( $product );
			if ( isset( $result['skip'] ) ) {
				$skipped[] = array_merge( $row, $result['skip'] );
				continue;
			}
			$row['live'] = self::is_live( $product );
			$live        = $live || $row['live'];
			$items[]     = array_merge( $row, $result );
		}

		return array(
			'items'   => $items,
			'skipped' => array_merge( $selection['missing'], $skipped ),
			'missing' => $selection['missing'],
			'state'   => $state,
			'live'    => $live,
		);
	}

	/**
	 * @param array<string,mixed> $plan
	 * @return array<string,mixed>
	 */
	private static function preview( string $ability, array $plan, string $digest ): array {
		$rows = array();
		foreach ( $plan['items'] as $item ) {
			unset( $item['apply'] );
			$rows[] = $item;
		}
		$out = array(
			'preview'       => true,
			'count'         => count( $rows ),
			'skipped_count' => count( $plan['skipped'] ),
			'live'          => $plan['live'],
			'items'         => $rows,
			'skipped'       => $plan['skipped'],
		);
		if ( ! $rows ) {
			$out['message'] = __( 'Nothing in the selection would change.', 'site-switchboard' );
			return $out;
		}

		$expires           = time() + (int) apply_filters( 'site_switchboard_woo_bulk_preview_seconds', self::PREVIEW_SECONDS );
		$out['token']      = $expires . '.' . self::sign( $ability, $digest, $expires );
		$out['expires_at'] = gmdate( 'c', $expires );
		$out['message']    = __( 'Nothing has changed yet. Repeat the same call with confirm true and this token to apply it.', 'site-switchboard' );
		return $out;
	}

	private static function sign( string $ability, string $digest, int $expires ): string {
		return hash_hmac( 'sha256', $ability . '|' . get_current_user_id() . '|' . $expires . '|' . $digest, wp_salt( 'auth' ) );
	}

	private static function changed_error(): \WP_Error {
		return new \WP_Error(
			'site_switchboard_preview_changed',
			__( 'The selection or the prices or stock in it changed since the preview, or this token belongs to another call. Nothing was changed. Run the call again without confirm for a new preview.', 'site-switchboard' ),
			array( 'status' => 409 )
		);
	}

	private static function check_token( string $ability, string $digest, string $token ): ?\WP_Error {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! hash_equals( self::sign( $ability, $digest, (int) $parts[0] ), $parts[1] ) ) {
			return self::changed_error();
		}
		if ( (int) $parts[0] < time() ) {
			return new \WP_Error(
				'site_switchboard_preview_expired',
				__( 'The preview has expired. Nothing was changed. Run the call again without confirm for a new preview.', 'site-switchboard' ),
				array( 'status' => 409 )
			);
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $plan
	 * @return array<string,mixed>
	 */
	private static function apply( string $ability, array $plan ): array {
		$name  = Registry::PREFIX . $ability;
		$batch = Write::record( $name, self::BATCH_TYPE, $ability, array( 'changes' => array() ), array( 'changes' => array() ) );

		$done   = array();
		$failed = array();
		$ids    = array();
		$added  = static function ( int $change_id ) use ( &$ids ): void {
			if ( $change_id > 0 ) {
				$ids[] = $change_id;
			}
		};
		$watch  = Unfinished::watch(
			static function () use ( $batch, &$ids ): void {
				self::close_batch( $batch, $ids );
			}
		);
		foreach ( $plan['items'] as $item ) {
			$id     = (int) $item['id'];
			$loaded = WooCommerce::product( $id );
			if ( null === $loaded ) {
				$failed[] = array(
					'id'    => $id,
					'error' => __( 'The product no longer exists.', 'site-switchboard' ),
				);
				continue;
			}
			$changed = Write::change(
				$name,
				'woo_product',
				(string) $id,
				static function () use ( $id ) {
					return WooCommerce::product_snapshot( $id );
				},
				static function () use ( $item, $loaded ) {
					try {
						$item['apply']( $loaded );
						$loaded->save();
					} catch ( \WC_Data_Exception $e ) {
						return Support::error( 'woo_rejected', $e->getMessage() );
					}
					return true;
				},
				$added
			);
			if ( is_wp_error( $changed ) ) {
				$failed[] = array(
					'id'    => $id,
					'error' => $changed->get_error_message(),
				) + array_intersect_key( (array) $changed->get_error_data(), array( 'change_id' => 1 ) );
				continue;
			}
			$done[] = array(
				'id'        => $id,
				'change_id' => $changed['change_id'],
				'changes'   => $item['changes'],
			);
		}

		self::close_batch( $batch, $ids );
		Unfinished::done( $watch );

		$out = array(
			'applied'       => true,
			'count'         => count( $done ),
			'failed_count'  => count( $failed ),
			'skipped_count' => count( $plan['skipped'] ),
			'items'         => $done,
			'failed'        => $failed,
			'skipped'       => $plan['skipped'],
		);
		if ( $ids && $batch > 0 ) {
			$out['batch_id'] = $batch;
		}
		return $out;
	}

	/**
	 * The batch row is written before its items so an undo of the whole session
	 * meets it last; it is filled in with the item changes once they exist.
	 *
	 * @param array<int,int> $change_ids
	 */
	public static function close_batch( int $batch, array $change_ids ): void {
		global $wpdb;
		$table = Schema::table( 'changes' );
		if ( ! $change_ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $table, array( 'id' => $batch ), array( '%d' ) );
			return;
		}
		$payload = wp_json_encode(
			array(
				'changes' => $change_ids,
				'count'   => count( $change_ids ),
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'before' => $payload,
				'after'  => $payload,
			),
			array( 'id' => $batch ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * What an undo of a batch locks: every item it still has to put back.
	 *
	 * @param array<string,mixed> $change
	 * @return array<int,string>
	 */
	public static function batch_keys( array $change ): array {
		global $wpdb;
		$before = json_decode( (string) $change['before'], true );
		$ids    = array_map( 'intval', (array) ( $before['changes'] ?? array() ) );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one %d per id.
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id FROM %i WHERE undone_at IS NULL AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', Schema::table( 'changes' ), ...$ids ) );
		return array_map(
			static function ( $item ): string {
				return ObjectLock::key( $item->object_type, $item->object_id );
			},
			$items
		);
	}

	/**
	 * Undoes the item changes of a batch. Items already undone are left as they
	 * are, and one that cannot be undone is reported and stops the batch from
	 * being marked undone, so a later retry picks up the rest.
	 *
	 * @param mixed               $before
	 * @param mixed               $after
	 * @param array<string,mixed> $change
	 */
	public static function restore_batch( string $object_id, $before, $after, array $change = array() ): bool {
		$ids    = is_array( $before ) && isset( $before['changes'] ) ? array_map( 'intval', (array) $before['changes'] ) : array();
		$reason = '';
		foreach ( array_reverse( $ids ) as $change_id ) {
			$item = Journal::get_change( $change_id );
			if ( null === $item || null !== $item['undone_at'] ) {
				continue;
			}
			if ( ! Journal::undo_change( $change_id ) && '' === $reason ) {
				$reason = Journal::last_error();
			}
		}
		return '' === $reason ? true : Journal::refuse( $reason );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function batch_snapshot( string $object_id, array $change ): ?array {
		$after = json_decode( (string) ( $change['after'] ?? '' ), true );
		return is_array( $after ) ? $after : null;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function canonical( array $input ): array {
		unset( $input['confirm'], $input['token'] );
		foreach ( array( 'product_ids', 'categories', 'tags', 'skus' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_array( $input[ $key ] ) ) {
				$list = array_map( 'strval', $input[ $key ] );
				sort( $list );
				$input[ $key ] = $list;
			}
		}
		ksort( $input );
		return $input;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{products:array<int,\WC_Product>,missing:array<int,array<string,mixed>>}|\WP_Error
	 */
	private static function select( array $input ) {
		$sets    = array();
		$missing = array();

		if ( ! empty( $input['product_ids'] ) ) {
			$found = array();
			foreach ( array_unique( array_filter( array_map( 'intval', (array) $input['product_ids'] ) ) ) as $id ) {
				if ( WooCommerce::product( $id ) ) {
					$found[] = $id;
					continue;
				}
				$missing[] = array(
					'id'      => $id,
					'reason'  => 'not_found',
					'message' => __( 'No product or variation with this ID.', 'site-switchboard' ),
				);
			}
			$sets[] = $found;
		}
		if ( ! empty( $input['skus'] ) ) {
			$found = array();
			foreach ( array_unique( array_filter( array_map( 'strval', (array) $input['skus'] ) ) ) as $sku ) {
				$id = (int) wc_get_product_id_by_sku( $sku );
				if ( $id > 0 ) {
					$found[] = $id;
					continue;
				}
				$missing[] = array(
					'sku'     => $sku,
					'reason'  => 'not_found',
					'message' => __( 'No product or variation with this SKU.', 'site-switchboard' ),
				);
			}
			$sets[] = $found;
		}
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'tag',
		) as $key => $arg ) {
			if ( empty( $input[ $key ] ) ) {
				continue;
			}
			$sets[] = array_map(
				'intval',
				wc_get_products(
					array(
						$arg     => array_values( array_filter( array_map( 'sanitize_title', array_map( 'strval', (array) $input[ $key ] ) ) ) ),
						'status' => self::STATUSES,
						'limit'  => -1,
						'return' => 'ids',
					)
				)
			);
		}
		if ( isset( $input['search'] ) && '' !== trim( (string) $input['search'] ) ) {
			$sets[] = array_map( 'intval', (array) \WC_Data_Store::load( 'product' )->search_products( sanitize_text_field( (string) $input['search'] ), '', true, true, self::MAX_ITEMS + 1 ) );
		}
		if ( ! $sets ) {
			return Support::error( 'no_selection', __( 'Select products with product_ids, categories, tags, skus or search.', 'site-switchboard' ) );
		}

		$ids = array_shift( $sets );
		foreach ( $sets as $set ) {
			$ids = array_intersect( $ids, $set );
		}
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > self::MAX_ITEMS ) {
			return self::too_many( count( $ids ) );
		}
		if ( ! $ids ) {
			$error = Support::error( 'nothing_selected', __( 'No product matches the selection.', 'site-switchboard' ), 404 );
			$error->add_data(
				array(
					'status'  => 404,
					'missing' => $missing,
				)
			);
			return $error;
		}

		update_meta_cache( 'post', $ids );
		$products = array();
		foreach ( $ids as $id ) {
			$product = WooCommerce::product( $id );
			if ( null === $product ) {
				continue;
			}
			$products[ $id ] = $product;
			if ( $product->is_type( 'variable' ) && ( ! array_key_exists( 'include_variations', $input ) || ! empty( $input['include_variations'] ) ) ) {
				foreach ( array_map( 'intval', $product->get_children() ) as $child ) {
					if ( ! isset( $products[ $child ] ) && WooCommerce::product( $child ) ) {
						$products[ $child ] = WooCommerce::product( $child );
					}
				}
			}
		}
		if ( count( $products ) > self::MAX_ITEMS ) {
			return self::too_many( count( $products ) );
		}
		ksort( $products );

		return array(
			'products' => array_values( $products ),
			'missing'  => $missing,
		);
	}

	private static function too_many( int $count ): \WP_Error {
		return new \WP_Error(
			'site_switchboard_too_many_items',
			sprintf(
				/* translators: 1: number of items selected, 2: maximum */
				__( 'The selection has %1$d items and one call changes at most %2$d. Narrow the selection, or split it by category or SKU, and nothing was changed.', 'site-switchboard' ),
				$count,
				self::MAX_ITEMS
			),
			array(
				'status' => 400,
				'count'  => $count,
				'max'    => self::MAX_ITEMS,
			)
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function describe( \WC_Product $product ): array {
		$row = array(
			'id'     => $product->get_id(),
			'name'   => Support::text( $product->get_name( 'edit' ) ),
			'sku'    => (string) $product->get_sku( 'edit' ),
			'type'   => $product->get_type(),
			'status' => (string) $product->get_status( 'edit' ),
		);
		if ( $product->is_type( 'variation' ) ) {
			$row['parent_id'] = (int) $product->get_parent_id();
		}
		return $row;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function state_of( \WC_Product $product ): array {
		$from   = $product->get_date_on_sale_from( 'edit' );
		$to     = $product->get_date_on_sale_to( 'edit' );
		$manage = $product->get_manage_stock( 'edit' );
		return array(
			'id'           => $product->get_id(),
			'item'         => WooCommerce::product_identity( $product ),
			'type'         => $product->get_type(),
			'status'       => (string) $product->get_status( 'edit' ),
			'regular'      => (string) $product->get_regular_price( 'edit' ),
			'sale'         => (string) $product->get_sale_price( 'edit' ),
			'sale_from'    => $from ? $from->getTimestamp() : 0,
			'sale_to'      => $to ? $to->getTimestamp() : 0,
			'manage_stock' => is_bool( $manage ) ? $manage : (string) $manage,
			'stock'        => $product->get_stock_quantity( 'edit' ),
			'stock_status' => (string) $product->get_stock_status( 'edit' ),
			'backorders'   => (string) $product->get_backorders( 'edit' ),
		);
	}

	private static function is_live( \WC_Product $product ): bool {
		if ( $product->is_type( 'variation' ) ) {
			$parent = WooCommerce::product( (int) $product->get_parent_id() );
			return null !== $parent && WooCommerce::is_live( $parent );
		}
		return WooCommerce::is_live( $product );
	}

	/**
	 * @return array{skip:array<string,string>}|null
	 */
	private static function unavailable( \WC_Product $product ): ?array {
		if ( ! in_array( $product->get_status( 'edit' ), self::STATUSES, true ) ) {
			return self::skip( 'status_not_editable', __( 'Only published, draft, pending and private products are changed.', 'site-switchboard' ) );
		}
		$id = $product->get_id();
		if ( ! current_user_can( 'edit_post', $id ) || ( $product->is_type( 'variation' ) && ! current_user_can( 'edit_post', (int) $product->get_parent_id() ) ) ) {
			return self::skip( 'forbidden', __( 'You are not allowed to edit this product.', 'site-switchboard' ) );
		}
		return null;
	}

	/**
	 * @return array{skip:array<string,string>}
	 */
	private static function skip( string $reason, string $message ): array {
		return array(
			'skip' => array(
				'reason'  => $reason,
				'message' => $message,
			),
		);
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private static function evaluate_price( \WC_Product $product, array $params ): array {
		if ( $product->is_type( 'variable' ) ) {
			return self::skip( 'variable_parent', __( 'A variable product takes its prices from its variations. Change the variations.', 'site-switchboard' ) );
		}
		if ( $product->is_type( 'grouped' ) ) {
			return self::skip( 'grouped', __( 'A grouped product takes its price from its children.', 'site-switchboard' ) );
		}

		$old_regular = (string) $product->get_regular_price( 'edit' );
		$old_sale    = (string) $product->get_sale_price( 'edit' );
		$old_from    = $product->get_date_on_sale_from( 'edit' );
		$old_to      = $product->get_date_on_sale_to( 'edit' );
		$regular     = $old_regular;
		$sale        = $old_sale;
		$dates       = array();

		if ( $params['clear'] ) {
			if ( '' === $old_sale && ! $old_from && ! $old_to ) {
				return self::skip( 'no_sale', __( 'There is no sale to end.', 'site-switchboard' ) );
			}
			$sale  = '';
			$dates = array(
				'sale_from' => '',
				'sale_to'   => '',
			);
		}

		if ( '' !== $params['mode'] ) {
			$field = $params['field'];
			$base  = 'regular_price' === $field ? $old_regular : $old_sale;
			if ( 'sale_price' === $field && '' === $base ) {
				$base = $old_regular;
			}
			if ( 'set' !== $params['mode'] && ! is_numeric( $base ) ) {
				return self::skip( 'no_base_price', __( 'There is no current price to change.', 'site-switchboard' ) );
			}
			$new = self::round_price( self::compute( (float) $base, $params['mode'], $params['value'] ), $params['decimals'], $params['ending'] );
			if ( $new <= 0 ) {
				return self::skip( 'bad_price', __( 'The new price would be zero or negative.', 'site-switchboard' ) );
			}
			$formatted = number_format( $new, $params['decimals'], '.', '' );
			if ( 'regular_price' === $field ) {
				$regular = $formatted;
			} else {
				$sale = $formatted;
			}
		}

		if ( $params['dates'] ) {
			if ( '' === $sale ) {
				return self::skip( 'no_sale', __( 'There is no sale price to schedule.', 'site-switchboard' ) );
			}
			$dates = $params['dates'];
		}

		if ( '' !== $sale && ( ! is_numeric( $regular ) || (float) $regular <= 0 ) ) {
			return self::skip( 'no_regular_price', __( 'There is no regular price to put the sale price below.', 'site-switchboard' ) );
		}
		if ( '' !== $sale && (float) $sale >= (float) $regular ) {
			return self::skip( 'sale_not_below_regular', __( 'The sale price would not be lower than the regular price.', 'site-switchboard' ) );
		}

		$changes = array();
		if ( $regular !== $old_regular ) {
			$changes['regular_price'] = array(
				'from' => $old_regular,
				'to'   => $regular,
			);
		}
		if ( $sale !== $old_sale ) {
			$changes['sale_price'] = array(
				'from' => $old_sale,
				'to'   => $sale,
			);
		}
		foreach ( array(
			'sale_from' => $old_from,
			'sale_to'   => $old_to,
		) as $key => $current ) {
			if ( ! isset( $dates[ $key ] ) ) {
				continue;
			}
			$target = '' === $dates[ $key ] ? 0 : wc_string_to_datetime( $dates[ $key ] )->getTimestamp();
			if ( ( $current ? $current->getTimestamp() : 0 ) !== $target ) {
				$changes[ $key ] = array(
					'from' => $current ? $current->date( 'Y-m-d H:i:s' ) : '',
					'to'   => $dates[ $key ],
				);
			}
		}
		if ( ! $changes ) {
			return self::skip( 'unchanged', __( 'The result is the same as it is now.', 'site-switchboard' ) );
		}

		$main = 'sale_price' === $params['field'] || $params['clear'] ? 'sale_price' : 'regular_price';
		$out  = array( 'changes' => $changes );
		if ( isset( $changes[ $main ] ) ) {
			$out['old'] = (string) ( $changes[ $main ]['from'] ?? '' );
			$out['new'] = (string) ( $changes[ $main ]['to'] ?? '' );
		}
		$out['apply'] = static function ( \WC_Product $product ) use ( $changes, $regular, $sale, $dates ): void {
			if ( isset( $changes['regular_price'] ) ) {
				$product->set_regular_price( $regular );
			}
			if ( isset( $changes['sale_price'] ) ) {
				$product->set_sale_price( $sale );
			}
			if ( isset( $changes['sale_from'] ) ) {
				$product->set_date_on_sale_from( '' === $dates['sale_from'] ? null : $dates['sale_from'] );
			}
			if ( isset( $changes['sale_to'] ) ) {
				$product->set_date_on_sale_to( '' === $dates['sale_to'] ? null : $dates['sale_to'] );
			}
		};
		return $out;
	}

	private static function compute( float $base, string $mode, float $value ): float {
		switch ( $mode ) {
			case 'increase_percent':
				return $base * ( 1 + $value / 100 );
			case 'decrease_percent':
				return $base * ( 1 - $value / 100 );
			case 'increase_amount':
				return $base + $value;
			case 'decrease_amount':
				return $base - $value;
		}
		return $value;
	}

	private static function round_price( float $price, int $decimals, string $ending ): float {
		if ( '' !== $ending ) {
			$fraction = (float) $ending;
			return max( 0.0, round( $price - $fraction ) ) + $fraction;
		}
		return round( $price, $decimals );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private static function evaluate_stock( \WC_Product $product, array $params ): array {
		if ( $product->is_type( 'grouped' ) ) {
			return self::skip( 'grouped', __( 'A grouped product has no stock of its own.', 'site-switchboard' ) );
		}

		if ( 'parent' === $product->get_manage_stock() && true !== $params['manage'] ) {
			return self::skip( 'stock_on_parent', __( 'This variation takes its stock from its parent product. Change the parent.', 'site-switchboard' ) );
		}

		$managed = true === $product->get_manage_stock( 'edit' );
		$old     = self::stock_view( $product );
		$input   = array();
		if ( null !== $params['manage'] ) {
			$input['manage_stock'] = $params['manage'];
		}
		if ( '' !== $params['mode'] ) {
			$base     = $managed ? (int) $product->get_stock_quantity( 'edit' ) : 0;
			$quantity = $params['quantity'];
			$target   = 'set' === $params['mode'] ? $quantity : ( 'add' === $params['mode'] ? $base + $quantity : $base - $quantity );
			if ( $target < 0 ) {
				return self::skip( 'negative_stock', __( 'The new quantity would be below zero.', 'site-switchboard' ) );
			}
			$input['stock_quantity'] = $target;
		}
		if ( '' !== $params['status'] ) {
			$input['stock_status'] = $params['status'];
		}

		$setter = WooCommerce::stock_setter( $product, $input );
		if ( is_wp_error( $setter ) ) {
			return self::skip( preg_replace( '/^site_switchboard_/', '', $setter->get_error_code() ), $setter->get_error_message() );
		}
		$preview = clone $product;
		$setter( $preview );
		$preview->validate_props();
		$new = self::stock_view( $preview );

		$changes = array();
		foreach ( $new as $key => $value ) {
			if ( $value !== $old[ $key ] ) {
				$changes[ $key ] = array(
					'from' => $old[ $key ],
					'to'   => $value,
				);
			}
		}
		if ( ! $changes ) {
			return self::skip( 'unchanged', __( 'The result is the same as it is now.', 'site-switchboard' ) );
		}

		return array(
			'changes' => $changes,
			'apply'   => static function ( \WC_Product $product ) use ( $setter ): void {
				$setter( $product );
			},
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function stock_view( \WC_Product $product ): array {
		$manage = $product->get_manage_stock( 'edit' );
		return array(
			'manage_stock'   => is_bool( $manage ) ? $manage : (string) $manage,
			'stock_quantity' => $product->get_stock_quantity( 'edit' ),
			'stock_status'   => (string) $product->get_stock_status( 'edit' ),
		);
	}
}
