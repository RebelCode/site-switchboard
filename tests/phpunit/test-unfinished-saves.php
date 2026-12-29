<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

/**
 * Saves that end before the tool can record them.
 */
class Test_Unfinished_Saves extends ProcessesTestCase {

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function changes(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Schema::table( 'changes' ) ), ARRAY_A );
	}

	/**
	 * @dataProvider data_stops
	 */
	public function test_a_save_that_php_stops_can_be_undone( string $stop ): void {
		$id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Before' ) );
		$this->assertNull(
			$this->finish(
				$this->start(
					array(
						'name'  => 'update-post',
						'input' => array( 'post_id' => $id, 'content' => 'After' ),
						'at'    => 'save_post',
						'stop'  => $stop,
					)
				)
			),
			'PHP ended before the call answered'
		);
		$this->assertSame( 'After', get_post( $id )->post_content, 'control: the page was changed' );
		$changes = $this->changes();
		$this->assertCount( 1, $changes );
		$this->assertSame( array( 'post', (string) $id, 'child-session' ), array( $changes[0]['object_type'], $changes[0]['object_id'], $changes[0]['session_id'] ) );
		$this->assertTrue( Journal::undo_change( (int) $changes[0]['id'] ), Journal::last_error() );
		$this->assertSame( 'Before', get_post( $id )->post_content );
	}

	public function data_stops(): array {
		return array(
			'the time limit'          => array( 'time' ),
			'the memory limit'        => array( 'memory' ),
			'exit in another plugin'  => array( 'exit' ),
		);
	}

	public function test_a_stop_before_anything_was_written_leaves_no_entry(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Before' ) );
		$this->assertNull( $this->finish( $this->start( array( 'name' => 'update-post', 'input' => array( 'post_id' => $id, 'content' => 'After' ), 'at' => 'wp_insert_post_data', 'stop' => 'exit' ) ) ) );
		$this->assertSame( 'Before', get_post( $id )->post_content );
		$this->assertSame( array(), $this->changes() );
	}

	public function test_a_new_post_that_php_stops_on_can_be_undone(): void {
		$this->assertNull( $this->finish( $this->start( array( 'name' => 'create-post', 'input' => array( 'title' => 'Half made' ), 'at' => 'save_post', 'stop' => 'time' ) ) ) );
		$posts = get_posts( array( 'title' => 'Half made', 'post_status' => 'any' ) );
		$this->assertCount( 1, $posts );
		$changes = $this->changes();
		$this->assertCount( 1, $changes );
		$this->assertSame( (string) $posts[0]->ID, $changes[0]['object_id'] );
		$this->assertTrue( Journal::undo_change( (int) $changes[0]['id'] ), Journal::last_error() );
		$this->assertSame( 'trash', get_post_status( $posts[0]->ID ) );
	}

	public function test_a_new_term_that_php_stops_on_is_recorded(): void {
		$this->assertNull( $this->finish( $this->start( array( 'name' => 'create-term', 'input' => array( 'taxonomy' => 'category', 'name' => 'Half made' ), 'at' => 'created_term', 'stop' => 'exit' ) ) ) );
		$term    = get_term_by( 'name', 'Half made', 'category' );
		$changes = $this->changes();
		$this->assertInstanceOf( \WP_Term::class, $term );
		$this->assertCount( 1, $changes );
		$this->assertSame( array( 'term', (string) $term->term_id ), array( $changes[0]['object_type'], $changes[0]['object_id'] ) );
	}

	public function test_a_bulk_change_that_php_stops_keeps_a_batch_to_undo(): void {
		$ids     = array( $this->product( '10' ), $this->product( '20' ) );
		$input   = array( 'product_ids' => $ids, 'mode' => 'set', 'value' => '30' );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$this->assertNull(
			$this->finish(
				$this->start(
					array(
						'name'    => 'bulk-update-prices',
						'input'   => $input + array( 'confirm' => true, 'token' => $preview['token'] ),
						'at'      => 'woocommerce_update_product',
						'stop'    => 'exit',
						'plugins' => self::WOO,
					)
				)
			)
		);
		$price = static function ( int $id ): string {
			return WooCommerce::product( $id )->get_regular_price();
		};
		$this->assertSame( array( '30.00', '20' ), array_map( $price, $ids ), 'control: one of the two was changed' );
		$changes = $this->changes();
		$this->assertSame( array( 'woo_bulk', 'woo_product' ), array_column( $changes, 'object_type' ) );
		$this->assertTrue( Journal::undo_change( (int) $changes[0]['id'] ), Journal::last_error() );
		$this->assertSame( array( '10', '20' ), array_map( $price, $ids ) );
	}

	public function test_an_error_in_the_middle_of_a_save_names_the_change_to_undo(): void {
		$id    = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Before' ) );
		$break = static function () {
			throw new \Error( 'A plugin broke.' );
		};
		add_action( 'save_post', $break );
		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => 'After' ) );
		remove_action( 'save_post', $break );
		$this->assertWPError( $result );
		$this->assertSame( 'After', get_post( $id )->post_content );
		$changes = $this->changes();
		$this->assertCount( 1, $changes );
		$this->assertStringContainsString( '#' . $changes[0]['id'], $result->get_error_message() );
		$this->assertStringNotContainsString( 'othing was changed', $result->get_error_message() );
		$this->assertStringNotContainsString( 'A plugin broke', $result->get_error_message() );
	}

	public function test_a_product_woocommerce_half_saved_names_the_change_to_undo(): void {
		$ids   = array( $this->product( '10' ), $this->product( '20' ) );
		$break = static function () {
			throw new \WC_Data_Exception( 'broken', 'WooCommerce broke.' );
		};
		$input   = array( 'product_ids' => array( $ids[1] ), 'mode' => 'set', 'value' => '30' );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		add_action( 'woocommerce_update_product', $break );
		add_action( 'woocommerce_new_product', $break );
		$one     = $this->run_ability( 'update-woo-product', array( 'product_id' => $ids[0], 'name' => 'After' ) );
		$bulk    = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input + array( 'confirm' => true, 'token' => $preview['token'] ) ) );
		$created = $this->run_ability( 'create-woo-product', array( 'name' => 'Half made' ) );
		remove_action( 'woocommerce_update_product', $break );
		remove_action( 'woocommerce_new_product', $break );

		$changes = array_column( $this->changes(), 'id', 'object_id' );
		$this->assertWPError( $one );
		$this->assertStringContainsString( '#' . $changes[ $ids[0] ], $one->get_error_message() );
		$this->assertSame( 1, $bulk['failed_count'] );
		$this->assertSame( (int) $changes[ $ids[1] ], $bulk['failed'][0]['change_id'] );
		$this->assertStringContainsString( '#' . $changes[ $ids[1] ], $bulk['failed'][0]['error'] );
		$this->assertWPError( $created );
		$made = get_posts( array( 'post_type' => 'product', 'title' => 'Half made', 'post_status' => 'any' ) );
		$this->assertCount( 1, $made );
		$this->assertStringContainsString( '#' . $changes[ $made[0]->ID ], $created->get_error_message() );
	}

	private function product( string $price ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Before' );
		$product->set_status( 'draft' );
		$product->set_regular_price( $price );
		return $product->save();
	}
}
