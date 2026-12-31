<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\CustomFieldGroups;
use RebelCode\SiteSwitchboard\Abilities\PostMeta;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

class Test_Nested_Secrets extends AbilitiesTestCase {

	private const MAILER = array(
		'host'          => 'visible.example.com',
		'smtp_password' => 'hush-mailer',
	);

	private const ROWS = array(
		array(
			'name'  => 'first',
			'login' => array( 'password' => 'hush-row' ),
		),
		array( 'name' => 'second' ),
	);

	private const API = array(
		'key' => 'hush-api',
		'url' => 'visible',
	);

	public function set_up(): void {
		parent::set_up();
		// The bundled adapter reports itself as deprecated the first time it starts.
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	private function seeded(): int {
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		add_post_meta( $id, 'mailer', self::MAILER );
		add_post_meta( $id, 'rows', self::ROWS );
		add_post_meta( $id, 'api', (object) self::API );
		add_post_meta( $id, 'api_0_key', 'hush-flat' );
		add_post_meta( $id, 'note_line', 'visible' );
		return $id;
	}

	private function assert_withheld( $data, string $where = '' ): void {
		$json = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( 'hush-', $json, $where );
		$this->assertStringContainsString( PostMeta::WITHHELD, $json, $where );
		foreach ( array( 'visible.example.com', 'smtp_password', 'second' ) as $shape ) {
			$this->assertStringContainsString( $shape, $json, $where );
		}
	}

	private function assert_refused( int $id, array $input, string $ability = 'update-post-meta' ): void {
		$before  = get_post_meta( $id );
		$changes = $this->count_rows( 'changes' );
		$result  = $this->run_ability( $ability, array( 'post_id' => $id ) + $input );
		$this->assertWPError( $result, (string) wp_json_encode( $input ) );
		$this->assertSame( 'site_switchboard_withheld_value', $result->get_error_code(), (string) wp_json_encode( $input ) );
		$this->assertStringContainsString( 'Nothing was changed', $result->get_error_message() );
		$this->assertEquals( $before, get_post_meta( $id ) );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );
	}

	public function test_post_reads_withhold_nested_secret_names(): void {
		$id = $this->seeded();

		$meta = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) );
		$one  = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id, 'fields' => array( 'meta' ) ) ) );
		$list = $this->assertOk( $this->run_ability( 'list-posts', array( 'status' => 'draft', 'fields' => array( 'id', 'meta' ) ) ) );

		$this->assert_withheld( $meta, 'get-post-meta' );
		$this->assert_withheld( $one, 'get-post' );
		$this->assert_withheld( $list, 'list-posts' );
	}

	public function test_rest_read_withholds_nested_secret_names(): void {
		$id = self::factory()->post->create();
		$this->fresh_rest_server();
		register_rest_field(
			'post',
			'box',
			array(
				'get_callback' => static function () {
					return array(
						'acf'       => array(
							'mailer' => self::MAILER,
							'rows'   => self::ROWS,
							'api'    => (object) self::API,
						),
						'meta_data' => array(
							array(
								'key'   => 'api',
								'value' => self::API,
							),
						),
					);
				},
			)
		);
		try {
			$out = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts/' . $id ) ) );
			$this->assert_withheld( $out['data'] );
			$this->assertSame( PostMeta::WITHHELD, ( (array) $out['data']['box']['meta_data'][0]['value'] )['key'] );
		} finally {
			unset( $GLOBALS['wp_rest_additional_fields']['post']['box'] );
		}
	}

	public function test_rest_read_leaves_internal_keys_out_of_woocommerce_meta_data(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed.' );
		}
		$product = new \WC_Product_Simple();
		$product->set_name( 'Lamp' );
		$product->set_status( 'publish' );
		$product->update_meta_data( '_internal_note', 'hidden-internal' );
		$product->update_meta_data( '_shown_note', 'visible-allowed' );
		$product->update_meta_data( 'note', 'visible-plain' );
		$product->save();
		$order = wc_create_order();
		$order->update_meta_data( '_internal_note', 'hidden-internal' );
		$order->update_meta_data( 'note', 'visible-plain' );
		$order->save();
		$allow = static function ( array $keys ): array {
			return array_merge( $keys, array( '_shown_note' ) );
		};
		add_filter( 'site_switchboard_post_meta_allowed_keys', $allow );
		add_filter( 'site_switchboard_rest_read_route_allowed', '__return_true' );
		$this->fresh_rest_server();
		foreach ( array( '/wc/v3/products', '/wc/v3/products/' . $product->get_id(), '/wc/v3/orders/' . $order->get_id() ) as $route ) {
			$out  = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => $route ) ) );
			$json = (string) wp_json_encode( $out['data'] );
			$this->assertSame( 200, $out['status'], $route );
			$this->assertStringContainsString( 'visible-plain', $json, $route );
			$this->assertStringNotContainsString( 'hidden-internal', $json, $route );
			$this->assertStringNotContainsString( '_internal_note', $json, $route );
			$this->assertSame( false === strpos( $route, 'orders' ), false !== strpos( $json, 'visible-allowed' ), $route );
		}
	}

	public function test_json_text_of_a_stored_row_never_matches_it(): void {
		$right = (string) wp_json_encode( self::ROWS[0] );
		$wrong = str_replace( 'hush-row', 'guess', $right );
		foreach ( array( $right, $wrong ) as $guess ) {
			foreach ( array( 'add', 'remove', 'set' ) as $op ) {
				$id     = $this->seeded();
				$result = $this->run_ability(
					'update-post-meta',
					array(
						'post_id'         => $id,
						'meta_changes'    => array( 'rows' => array( $op => array( $guess ) ) ),
						'confirm_replace' => true,
					)
				);
				$rows = 'add' === $op ? array_merge( self::ROWS, array( $guess ) ) : self::ROWS;
				$this->assertSame( $rows, get_post_meta( $id, 'rows', true ), $op );
				// set is refused whatever it holds; add and remove answer alike for a right and a wrong guess.
				$this->assertSame( 'set' === $op, is_wp_error( $result ), $op );
			}
		}
	}

	public function test_rest_read_withholds_every_part_of_a_meta_data_entry(): void {
		$id = self::factory()->post->create();
		$this->fresh_rest_server();
		register_rest_field(
			'post',
			'box',
			array(
				'get_callback' => static function () {
					return array(
						'meta_data' => array(
							array(
								'key'           => 'api',
								'value'         => array( 'key' => 'hush-value' ),
								'display_key'   => 'api',
								'display_value' => 'key: hush-rendered',
							),
							array(
								'key'           => 'mailer',
								'value'         => 'visible',
								'display_value' => array( 'smtp_password' => 'hush-display' ),
							),
							array(
								'key'           => 'field_7',
								'value'         => 'hush-labelled',
								'display_key'   => 'API Key',
								'display_value' => 'hush-labelled',
							),
						),
					);
				},
			)
		);
		try {
			$out  = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts/' . $id ) ) );
			$json = (string) wp_json_encode( $out['data']['box'] );
			$this->assertStringNotContainsString( 'hush-', $json );
			$this->assertStringContainsString( 'visible', $json );
		} finally {
			unset( $GLOBALS['wp_rest_additional_fields']['post']['box'] );
		}
	}

	public function test_a_post_version_cannot_be_rebuilt_without_the_site_salt(): void {
		$id      = $this->seeded();
		$version = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) )['version'];
		$this->assertNotSame( $this->unkeyed( array( get_post( $id )->post_modified_gmt, Journal::snapshot_post( $id ) ) ), $version );
		$this->assertSame( $version, Write::post_version( $id ) );
	}

	public function test_an_approval_bound_to_an_earlier_version_form_is_asked_again(): void {
		global $wpdb;
		$this->require_approval();
		$id    = $this->seeded();
		$input = array(
			'post_id' => $id,
			'title'   => 'Next',
		);
		$ask   = static function () use ( $input ): ?GuardException {
			try {
				Guard::check( 'site-switchboard/update-post', $input, true );
			} catch ( GuardException $e ) {
				return $e;
			}
			return null;
		};
		$first = (int) $ask()->approval_id();
		Guard::decide( $first, Guard::STATUS_APPROVED, $this->admin_id );
		// What the earlier form was for a change of title: the columns that call touches.
		$fields = Journal::snapshot_post( $id )['fields'];
		$touched = array();
		foreach ( array( 'post_status', 'post_password', 'post_type', 'post_parent', 'post_title' ) as $column ) {
			$touched[ $column ] = $fields[ $column ] ?? null;
		}
		$earlier = $this->unkeyed(
			array(
				get_post( $id )->post_modified_gmt,
				array(
					'fields' => $touched,
					'meta'   => array(),
					'terms'  => array(),
				),
			)
		);
		$current = Write::post_version( $id, $input );
		$stored  = Guard::get_approval( $first )['state_version'];
		$this->assertSame( \RebelCode\SiteSwitchboard\Safety\StateVersion::of( 'site-switchboard/update-post', $input ), $stored );
		$wpdb->update( Schema::table( 'approvals' ), array( 'state_version' => hash( 'sha256', 'post:' . $id . ':' . $earlier ) ), array( 'id' => $first ) );

		$again = $ask();

		$this->assertNotNull( $again );
		$this->assertNotSame( $first, (int) $again->approval_id() );
		Guard::decide( (int) $again->approval_id(), Guard::STATUS_APPROVED, $this->admin_id );
		$this->assertNull( $ask(), 'the new approval runs' );
	}

	private function unkeyed( $value ): string {
		return substr( hash( 'sha256', Write::exact( $value ) ), 0, 16 );
	}

	public function test_find_in_site_leaves_out_joined_names(): void {
		$this->seeded();
		foreach ( array( 'hush-api', 'hush-flat', 'hush-row', 'hush-mailer' ) as $needle ) {
			$out = $this->assertOk( $this->run_ability( 'find-in-site', array( 'queries' => array( $needle ) ) ) );
			$this->assertSame( array(), $out['locations'], $needle );
		}
		$out = $this->assertOk( $this->run_ability( 'find-in-site', array( 'queries' => array( 'visible' ) ) ) );
		$this->assertNotEmpty( $out['locations'] );
	}

	public function test_writes_over_a_withheld_part_are_refused(): void {
		$id = $this->seeded();
		foreach (
			array(
				array( 'meta' => array( 'mailer' => array( 'host' => 'new' ) ) ),
				array( 'meta' => array( 'mailer' => array( 'host' => 'new', 'smtp_password' => PostMeta::WITHHELD ) ) ),
				array( 'meta' => array( 'mailer' => null ) ),
				array( 'meta' => array( 'mailer' => 'text' ) ),
				array( 'meta' => array( 'api' => array( 'url' => 'new' ) ) ),
				array( 'meta' => array( 'note_line' => 'x ' . PostMeta::WITHHELD ) ),
				array( 'meta_changes' => array( 'mailer' => array( 'add' => array( 'x' ) ) ) ),
				array( 'meta_changes' => array( 'rows' => array( 'set' => array( array( 'name' => 'second' ) ) ) ), 'confirm_replace' => true ),
				array( 'meta_changes' => array( 'rows' => array( 'add' => array( self::ROWS[0] ) ) ) ),
				array( 'meta_changes' => array( 'rows' => array( 'remove' => array( self::ROWS[0] ) ) ) ),
				array( 'meta_changes' => array( 'rows' => array( 'add' => array( array( 'name' => PostMeta::WITHHELD ) ) ) ) ),
			) as $input
		) {
			$this->assert_refused( $id, $input );
		}
		$this->assert_refused( $id, array( 'meta' => array( 'mailer' => array( 'host' => 'new' ) ) ), 'update-post' );
		$this->assert_refused( $id, array( 'meta_changes' => array( 'rows' => array( 'set' => array() ) ), 'confirm_replace' => true ), 'update-post' );
	}

	public function test_a_list_change_that_leaves_the_withheld_part_alone_works(): void {
		$id = $this->seeded();
		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta_changes' => array( 'rows' => array( 'add' => array( array( 'name' => 'third' ) ), 'remove' => array( self::ROWS[1] ) ) ) ) ) );
		$this->assertSame( array( self::ROWS[0], array( 'name' => 'third' ) ), get_post_meta( $id, 'rows', true ) );
	}

	public function test_create_post_does_not_store_the_marker(): void {
		$before = wp_count_posts()->draft;
		$result = $this->run_ability( 'create-post', array( 'title' => 'Copy', 'meta' => array( 'mailer' => array( 'smtp_password' => PostMeta::WITHHELD ) ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_withheld_value', $result->get_error_code() );
		wp_cache_delete( _count_posts_cache_key(), 'counts' );
		$this->assertEquals( $before, wp_count_posts()->draft );
	}

	public function test_acf_group_values_are_withheld_and_kept(): void {
		$sub = static function ( string $name, string $type = 'text', array $more = array() ) {
			return array(
				'key'   => 'field_nested_' . $name,
				'label' => $name,
				'name'  => $name,
				'type'  => $type,
			) + $more;
		};
		acf_add_local_field_group(
			array(
				'key'      => 'group_nested_secrets',
				'title'    => 'Nested',
				'fields'   => array(
					$sub( 'mailer', 'group', array( 'sub_fields' => array( $sub( 'host' ), $sub( 'smtp_password' ) ) ) ),
					$sub( 'api', 'group', array( 'sub_fields' => array( $sub( 'key' ) ) ) ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		try {
			$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
			update_field(
				'field_nested_mailer',
				array(
					'field_nested_host'          => 'visible.example.com',
					'field_nested_smtp_password' => 'hush-acf',
				),
				$id
			);
			update_field( 'field_nested_api', array( 'field_nested_key' => 'hush-acf-api' ), $id );

			foreach ( array( false, true ) as $format ) {
				$out  = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'post_id' => $id, 'format' => $format ) ) );
				$json = (string) wp_json_encode( $out );
				$this->assertStringNotContainsString( 'hush-', $json );
				$this->assertStringContainsString( 'visible.example.com', $json );
				$this->assertSame( 2, substr_count( $json, PostMeta::WITHHELD ) );
				$this->assertNotSame( $this->unkeyed( CustomFieldGroups::snapshot( (string) $id, array( 'mailer', 'api' ) ) ), $out['version'] );
			}
			$this->assert_refused( $id, array( 'values' => array( 'mailer' => array( 'host' => 'new' ) ) ), 'update-acf-fields' );
			$this->assert_refused( $id, array( 'values' => array( 'mailer' => null ) ), 'update-acf-fields' );
			$this->assert_refused( $id, array( 'values' => array( 'api' => array( 'key' => PostMeta::WITHHELD ) ) ), 'update-acf-fields' );
			$this->assert_refused( $id, array( 'field_changes' => array( 'mailer' => array( 'add' => array( 'x' ) ) ) ), 'update-acf-fields' );
		} finally {
			acf_remove_local_field_group( 'group_nested_secrets' );
		}
	}

	public function test_repeater_rows_under_field_keys_are_withheld(): void {
		$rows = array( array( 'field_a' => 'hush-row', 'field_b' => 'visible' ) );
		$out  = PostMeta::withhold_secrets( $rows, 'api', array( 'field_a' => 'key', 'field_b' => 'url' ) );
		$this->assertSame( array( array( 'field_a' => PostMeta::WITHHELD, 'field_b' => 'visible' ) ), $out );
	}
}
