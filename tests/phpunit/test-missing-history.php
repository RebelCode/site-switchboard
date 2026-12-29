<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

/**
 * Changes that were saved while the database refused their history entry.
 */
class Test_Missing_History extends AbilitiesTestCase {

	/** @var array<int,int> Which inserts fail, counted from 1. Empty for all. */
	private array $fails = array();

	private int $inserts = 0;

	/**
	 * Runs a tool while inserts into the change history fail, and nothing else does.
	 *
	 * @return mixed
	 */
	private function without_history( string $name, array $input, array $fails = array() ) {
		$this->fails   = $fails;
		$this->inserts = 0;
		add_filter( 'query', array( $this, 'refuse_entry' ) );
		$result = $this->run_ability( $name, $input );
		remove_filter( 'query', array( $this, 'refuse_entry' ) );
		$this->assertGreaterThan( 0, $this->inserts, 'control: an entry was attempted' );
		return $result;
	}

	public function refuse_entry( string $query ): string {
		if ( 0 !== strpos( $query, 'INSERT INTO `' . Schema::table( 'changes' ) . '`' ) ) {
			return $query;
		}
		++$this->inserts;
		return ! $this->fails || in_array( $this->inserts, $this->fails, true ) ? '' : $query;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function logged( string $event ): array {
		global $wpdb;
		return array_map(
			static function ( string $data ): array {
				return json_decode( $data, true );
			},
			$wpdb->get_col( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s ORDER BY id', Schema::table( 'audit' ), $event ) )
		);
	}

	private function assertSaidSo( array $result, int $changes ): void {
		$this->assertStringContainsString( 'saved ' . $changes . ' change', $result['history_note'] ?? '' );
		$this->assertStringContainsString( 'don\'t repeat', $result['history_note'] );
		$this->assertStringContainsString( 'can\'t be undone', $result['history_note'] );
	}

	private function assertLogged( string $ability, string $type, array $ids ): void {
		$entries = $this->logged( 'change_not_recorded' );
		$this->assertSame( array_map( 'strval', $ids ), array_column( $entries, 'object_id' ) );
		$this->assertSame( array( $type ), array_values( array_unique( array_column( $entries, 'object_type' ) ) ) );
		$this->assertSame( array( Registry::PREFIX . $ability ), array_values( array_unique( array_column( $entries, 'ability' ) ) ) );
	}

	private function product( string $price ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Before' );
		$product->set_status( 'draft' );
		$product->set_regular_price( $price );
		return $product->save();
	}

	public function test_a_post(): void {
		$id     = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Before' ) );
		$result = $this->assertOk( $this->without_history( 'update-post', array( 'post_id' => $id, 'content' => 'After' ) ) );
		$this->assertSame( 'After', get_post( $id )->post_content );
		$this->assertSame( 0, $result['change_id'] );
		$this->assertSaidSo( $result, 1 );
		$this->assertLogged( 'update-post', 'post', array( $id ) );
		$this->assertSame( array(), $this->logged( 'change_recorded' ) );
	}

	public function test_a_new_post(): void {
		$result = $this->assertOk( $this->without_history( 'create-post', array( 'title' => 'New' ) ) );
		$this->assertSaidSo( $result, 1 );
		$this->assertLogged( 'create-post', 'post', array( $result['id'] ) );
	}

	public function test_a_recorded_change_says_nothing_about_it(): void {
		$id     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->without_history( 'update-post', array( 'post_id' => $id, 'title' => 'One' ) );
		$result = $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Two' ) ) );
		$this->assertGreaterThan( 0, $result['change_id'] );
		$this->assertArrayNotHasKey( 'history_note', $result );
		$this->assertCount( 1, $this->logged( 'change_recorded' ) );
	}

	public function test_a_product(): void {
		$id     = $this->product( '10' );
		$result = $this->assertOk( $this->without_history( 'update-woo-product', array( 'product_id' => $id, 'name' => 'After' ) ) );
		$this->assertSame( 'After', WooCommerce::product( $id )->get_name() );
		$this->assertSaidSo( $result, 1 );
		$this->assertLogged( 'update-woo-product', 'woo_product', array( $id ) );
	}

	private function bulk( array $ids, array $fails ): array {
		$input   = array( 'product_ids' => $ids, 'mode' => 'set', 'value' => '30' );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$result  = $this->assertOk( $this->without_history( 'bulk-update-prices', $input + array( 'confirm' => true, 'token' => $preview['token'] ), $fails ) );
		$this->assertSame( 2, $result['count'], 'control: both were changed' );
		return $result;
	}

	public function test_one_product_of_a_bulk_change(): void {
		$ids    = array( $this->product( '10' ), $this->product( '20' ) );
		$result = $this->bulk( $ids, array( 3 ) ); // The batch, the first product, the second.
		$this->assertSaidSo( $result, 1 );
		$this->assertGreaterThan( 0, $result['items'][0]['change_id'] );
		$this->assertSame( 0, $result['items'][1]['change_id'] );
		$this->assertLogged( 'bulk-update-prices', 'woo_product', array( $ids[1] ) );
		$this->assertTrue( Journal::undo_change( $result['batch_id'] ), 'the rest can still be undone' );
		$this->assertSame( array( '10', '30.00' ), array( WooCommerce::product( $ids[0] )->get_regular_price(), WooCommerce::product( $ids[1] )->get_regular_price() ) );
	}

	public function test_a_whole_bulk_change(): void {
		$result = $this->bulk( array( $this->product( '10' ), $this->product( '20' ) ), array() );
		$this->assertSaidSo( $result, 2 );
		$this->assertArrayNotHasKey( 'batch_id', $result );
		$this->assertCount( 3, $this->logged( 'change_not_recorded' ), 'both products and the batch' );
	}

	public function test_a_bulk_change_that_only_misses_its_batch_can_be_undone_per_product(): void {
		$result = $this->bulk( array( $this->product( '10' ), $this->product( '20' ) ), array( 1 ) );
		$this->assertArrayNotHasKey( 'history_note', $result );
		$this->assertArrayNotHasKey( 'batch_id', $result );
		$this->assertTrue( Journal::undo_change( $result['items'][0]['change_id'] ) );
	}

	private function assertHalfSaved( string $message ): void {
		$this->assertStringNotContainsString( 'othing was changed', $message );
		$this->assertStringNotContainsString( 'changed nothing', $message );
		$this->assertStringNotContainsString( '#0', $message );
		$this->assertSame( 1, substr_count( $message, 'could not be added to the change history' ), $message );
	}

	public function test_a_save_that_failed_half_way(): void {
		$id    = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Before' ) );
		$break = static function () {
			throw new \Error( 'A plugin broke.' );
		};
		add_action( 'save_post', $break );
		$result = $this->without_history( 'update-post', array( 'post_id' => $id, 'content' => 'After' ) );
		$made   = $this->without_history( 'create-post', array( 'title' => 'Half made' ) );
		remove_action( 'save_post', $break );
		$this->assertSame( 'After', get_post( $id )->post_content );
		$this->assertWPError( $result );
		$this->assertHalfSaved( $result->get_error_message() );
		$this->assertWPError( $made );
		$this->assertHalfSaved( $made->get_error_message() );
		$this->assertCount( 2, $this->logged( 'change_not_recorded' ) );
	}

	public function test_an_error_before_anything_was_written_still_says_that(): void {
		$id    = self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Before' ) );
		$break = static function () {
			throw new \Error( 'A plugin broke.' );
		};
		add_filter( 'wp_insert_post_data', $break );
		$result = $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => 'After' ) );
		remove_filter( 'wp_insert_post_data', $break );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'changed nothing', $result->get_error_message() );
		$this->assertSame( array(), $this->logged( 'change_not_recorded' ) );
	}

	public function test_a_product_in_a_bulk_change_that_failed_half_way(): void {
		$id      = $this->product( '10' );
		$input   = array( 'product_ids' => array( $id ), 'mode' => 'set', 'value' => '30' );
		$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
		$break   = static function () {
			throw new \WC_Data_Exception( 'broken', 'WooCommerce broke.' );
		};
		add_action( 'woocommerce_update_product', $break );
		$result = $this->assertOk( $this->without_history( 'bulk-update-prices', $input + array( 'confirm' => true, 'token' => $preview['token'] ) ) );
		remove_action( 'woocommerce_update_product', $break );
		$this->assertSame( 1, $result['failed_count'] );
		$this->assertHalfSaved( $result['failed'][0]['error'] );
		$this->assertSaidSo( $result, 1 );
	}

	public function test_a_setting_saved_before_the_one_that_failed(): void {
		$break = static function () {
			throw new \Error( 'A plugin broke.' );
		};
		$input = array( 'blogname' => 'After', 'blogdescription' => 'After' );
		$held  = $this->run_ability( 'update-settings', $input );
		if ( is_wp_error( $held ) && 'site_switchboard_approval_required' === $held->get_error_code() ) {
			\RebelCode\SiteSwitchboard\Safety\Guard::decide( (int) $held->get_error_data()['approval_id'], \RebelCode\SiteSwitchboard\Safety\Guard::STATUS_APPROVED, $this->admin_id );
		} else {
			$this->assertOk( $held );
			$input = array( 'blogname' => 'Later', 'blogdescription' => 'Later' );
		}
		add_filter( 'pre_update_option_blogdescription', $break );
		$result = $this->without_history( 'update-settings', $input );
		remove_filter( 'pre_update_option_blogdescription', $break );
		$this->assertSame( $input['blogname'], get_option( 'blogname' ) );
		$this->assertWPError( $result );
		$this->assertStringNotContainsString( 'othing was changed', $result->get_error_message() );
		$this->assertStringNotContainsString( '#0', $result->get_error_message() );
		$this->assertStringContainsString( 'could not be added to the change history', $result->get_error_message() );
	}

	public function test_a_strict_output_schema_leaves_room_for_the_note(): void {
		$id   = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$args = \RebelCode\SiteSwitchboard\Safety\ExecutionGate::watch_failures(
			array(
				'execute_callback' => static function () use ( $id ): array {
					return array( 'change_id' => site_switchboard_record_change( Registry::PREFIX . 'strict', 'post', (string) $id, array(), null ) );
				},
				'output_schema'    => array(
					'type'                 => 'object',
					'properties'           => array( 'change_id' => array( 'type' => 'integer' ) ),
					'additionalProperties' => false,
				),
			),
			Registry::PREFIX . 'strict'
		);
		add_filter( 'query', array( $this, 'refuse_entry' ) );
		$result = ( $args['execute_callback'] )();
		remove_filter( 'query', array( $this, 'refuse_entry' ) );
		$this->assertSaidSo( $result, 1 );
		$this->assertTrue( rest_validate_value_from_schema( $result, $args['output_schema'] ) );
	}
}
