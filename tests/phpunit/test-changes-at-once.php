<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Packs\Bundled\Elementor;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;
use RebelCode\SiteSwitchboard\Safety\Journal;

/**
 * Two calls for the same object at the same moment, in two processes.
 */
class Test_Changes_At_Once extends ProcessesTestCase {

	private function draft( array $args = array() ): int {
		return self::factory()->post->create( $args + array( 'post_status' => 'draft', 'post_title' => 'Before', 'post_content' => 'Before' ) );
	}

	private function edit( int $id, array $input, array $more = array() ): array {
		return $more + array(
			'name'  => 'update-post',
			'at'    => 'wp_insert_post_data',
			'input' => array( 'post_id' => $id ) + $input,
		);
	}

	public function test_two_edits_with_the_same_version_do_not_both_save(): void {
		$id      = $this->draft();
		$version = Write::post_version( $id );
		list( $one, $two ) = $this->at_once(
			$this->edit( $id, array( 'content' => 'First', 'expected' => $version ) ),
			$this->edit( $id, array( 'content' => 'Second', 'expected' => $version ) )
		);
		$this->assertArrayHasKey( 'change_id', (array) $one, (string) wp_json_encode( $one ) );
		$this->assertConflict( $two );
		$this->assertSame( 'First', get_post( $id )->post_content );
		$this->assertSame( 1, $this->count_rows( 'changes' ), 'the refused edit leaves no entry' );
	}

	public function test_an_edit_worked_out_from_the_older_object_is_refused_without_a_version(): void {
		$id = $this->draft();
		list( $one, $two ) = $this->at_once(
			$this->edit( $id, array( 'content' => 'First' ) ),
			array(
				'name'  => 'replace-in-post',
				'input' => array( 'post_id' => $id, 'find' => 'Before', 'replace' => 'Second' ),
			)
		);
		$this->assertArrayHasKey( 'change_id', (array) $one );
		$this->assertConflict( $two );
		$this->assertSame( 'First', get_post( $id )->post_content );
	}

	public function test_edits_of_two_posts_do_not_wait_for_each_other(): void {
		$first  = $this->draft();
		$second = $this->draft();
		$one    = $this->start( array( 'stop' => 'wait' ) + $this->edit( $first, array( 'content' => 'First' ) ) );
		$this->await( '/in' );
		$two = $this->finish( $this->start( $this->edit( $second, array( 'content' => 'Second' ) ) ) );
		$this->assertArrayHasKey( 'change_id', (array) $two, 'it saved while the other call was still in the middle of its own' );
		$this->kill( $one );
	}

	public function test_a_call_that_cannot_get_its_turn_says_so_and_changes_nothing(): void {
		$id = $this->draft();
		list( $one, $two ) = $this->at_once(
			$this->edit( $id, array( 'content' => 'First' ) ),
			$this->edit( $id, array( 'title' => 'Second' ) ),
			8
		);
		$this->assertArrayHasKey( 'change_id', (array) $one );
		$this->assertSame( 'site_switchboard_busy', $two['error'] ?? 'saved' );
		$this->assertStringContainsString( 'being changed right now', $two['message'] );
		$this->assertStringContainsString( 'ry again', $two['message'] );
		$this->assertSame( 'Before', get_post( $id )->post_title );
		$this->assertSame( 1, $this->count_rows( 'changes' ) );
	}

	public function test_a_killed_process_leaves_no_lock_behind(): void {
		$id  = $this->draft();
		$one = $this->start( array( 'stop' => 'wait' ) + $this->edit( $id, array( 'content' => 'First' ) ) );
		$this->await( '/in' );
		$this->kill( $one );
		$two = $this->finish( $this->start( $this->edit( $id, array( 'content' => 'Second' ) ) ) );
		$this->assertArrayHasKey( 'change_id', (array) $two, (string) wp_json_encode( $two ) );
		$this->assertSame( 'Second', get_post( $id )->post_content );
	}

	public function test_undo_waits_for_a_save_and_does_not_overwrite_it(): void {
		$id     = $this->draft();
		$change = (int) $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => 'Earlier' ) ) )['change_id'];
		list( $one, $undo ) = $this->at_once(
			$this->edit( $id, array( 'content' => 'First' ) ),
			array( 'undo' => $change )
		);
		$this->assertArrayHasKey( 'change_id', (array) $one );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, $undo );
		$this->assertSame( 'First', get_post( $id )->post_content );
	}

	public function test_undo_says_when_an_agent_is_still_saving(): void {
		$id     = $this->draft();
		$change = (int) $this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => 'Earlier' ) ) )['change_id'];
		list( , $undo ) = $this->at_once(
			$this->edit( $id, array( 'content' => 'First' ) ),
			array( 'undo' => $change ),
			8
		);
		$this->assertSame( 'busy', $undo );
		$this->assertNull( Journal::get_change( $change )['undone_at'] );
	}

	public function test_settings_saved_at_once(): void {
		$name = get_option( 'blogname' );
		$version = $this->assertOk( $this->run_ability( 'get-settings' ) )['version'];
		list( $one, $two ) = $this->at_once(
			array( 'name' => 'update-settings', 'at' => 'pre_update_option_blogname', 'input' => array( 'blogname' => 'First', 'expected' => $version ) ),
			array( 'name' => 'update-settings', 'input' => array( 'blogdescription' => 'Second', 'expected' => $version ) )
		);
		$now = array( get_option( 'blogname' ), get_option( 'blogdescription' ) );
		update_option( 'blogname', $name );
		$this->assertArrayHasKey( 'change_ids', (array) $one, (string) wp_json_encode( $one ) );
		$this->assertConflict( $two );
		$this->assertSame( 'First', $now[0] );
		$this->assertNotSame( 'Second', $now[1] );
	}

	/**
	 * Two tools reach the same product, one as a post and one as a product.
	 */
	public function test_a_product_is_locked_whichever_tool_changes_it(): void {
		$id = $this->product( '10' );
		list( $one, $two ) = $this->at_once(
			$this->edit( $id, array( 'title' => 'First' ), array( 'plugins' => self::WOO ) ),
			array( 'name' => 'update-woo-product', 'input' => array( 'product_id' => $id, 'name' => 'Second' ), 'plugins' => self::WOO )
		);
		$this->assertArrayHasKey( 'change_id', (array) $one, (string) wp_json_encode( $one ) );
		$this->assertConflict( $two );
		$this->assertSame( 'First', get_post( $id )->post_title );
	}

	/**
	 * Both want the same two products, in opposite order.
	 */
	public function test_two_bulk_changes_neither_mix_nor_block_each_other_for_good(): void {
		$a   = $this->product( '10' );
		$b   = $this->product( '20' );
		$job = function ( array $ids, string $value ): array {
			$input   = array( 'product_ids' => $ids, 'mode' => 'set', 'value' => $value );
			$preview = $this->assertOk( $this->run_ability( 'bulk-update-prices', $input ) );
			return array(
				'name'    => 'bulk-update-prices',
				'at'      => 'woocommerce_before_product_object_save',
				'input'   => $input + array( 'confirm' => true, 'token' => $preview['token'] ),
				'plugins' => self::WOO,
			);
		};
		list( $one, $two ) = $this->at_once( $job( array( $a, $b ), '11' ), $job( array( $b, $a ), '12' ) );
		$this->assertSame( 2, $one['count'] ?? 0, (string) wp_json_encode( $one ) );
		$this->assertSame( 'site_switchboard_preview_changed', $two['error'] ?? 'saved', (string) wp_json_encode( $two ) );
		$this->assertSame( array( '11.00', '11.00' ), array( WooCommerce::product( $a )->get_regular_price(), WooCommerce::product( $b )->get_regular_price() ) );
	}

	public function test_an_elementor_change_prepared_before_another_was_saved_is_refused(): void {
		$heading = static function ( string $id, string $title ): array {
			return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => $title ), 'elements' => array() );
		};
		$id = $this->draft( array( 'post_type' => 'page' ) );
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( array( array( 'id' => 'aaaaaaa', 'elType' => 'container', 'settings' => array(), 'elements' => array( $heading( 'bbbbbbb', 'One' ), $heading( 'ccccccc', 'Two' ) ) ) ) ) ) );
		$job = static function ( string $element, string $title ) use ( $id ): array {
			return array(
				'name'    => 'update-elementor-page',
				'at'      => 'elementor/document/before_save',
				'input'   => array( 'post_id' => $id, 'operations' => array( array( 'op' => 'update', 'id' => $element, 'settings' => array( 'title' => $title ) ) ) ),
				'plugins' => self::ELEMENTOR,
			);
		};
		$this->assertNotSame( '', Elementor::version( $id ) );
		list( $one, $two ) = $this->at_once( $job( 'bbbbbbb', 'First' ), $job( 'ccccccc', 'Second' ) );
		$this->assertArrayHasKey( 'change_id', (array) $one, (string) wp_json_encode( $one ) );
		$this->assertConflict( $two );
		$data = (string) get_post_meta( $id, '_elementor_data', true );
		$this->assertStringContainsString( 'First', $data, 'the change that was reported as saved is on the page' );
		$this->assertStringNotContainsString( 'Second', $data );
	}

	public function test_a_tool_that_calls_another_inside_itself_does_not_wait_for_itself(): void {
		$id    = $this->draft();
		$inner = null;
		$start = microtime( true );
		add_action(
			'post_updated',
			function ( $post_id ) use ( $id, &$inner ) {
				if ( $post_id === $id && null === $inner ) {
					$inner = false;
					$inner = $this->run_ability( 'update-post', array( 'post_id' => $id, 'excerpt' => 'Inner' ) );
				}
			}
		);
		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Outer' ) ) );
		$this->assertOk( $inner );
		$this->assertLessThan( 4, microtime( true ) - $start );
		$this->assertSame( array( 'Outer', 'Inner' ), array( get_post( $id )->post_title, get_post( $id )->post_excerpt ) );
		$other = $this->finish( $this->start( $this->edit( $id, array( 'title' => 'After' ) ) ) );
		$this->assertArrayHasKey( 'change_id', (array) $other, 'the lock is given back once the outer call ends' );
	}

	/**
	 * @dataProvider data_servers
	 */
	public function test_old_database_servers_get_one_lock_for_the_site( string $server, string $version, bool $one ): void {
		$holds_one = new \ReflectionMethod( \RebelCode\SiteSwitchboard\Safety\ObjectLock::class, 'holds_one' );
		$holds_one->setAccessible( true );
		$this->assertSame( $one, $holds_one->invoke( null, $server, $version ) );
	}

	public function data_servers(): array {
		return array(
			array( '5.6.51', '5.6.51', true ),
			array( '5.7.44-log', '5.7.44', false ),
			array( '8.0.36', '8.0.36', false ),
			array( '5.5.5-10.0.1-MariaDB-log', '5.5.5', true ),
			array( '5.5.5-10.6.16-MariaDB-1:10.6.16', '5.5.5', false ),
			array( '11.8.10-MariaDB', '11.8.10', false ),
		);
	}

	private function product( string $price ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Before' );
		$product->set_status( 'draft' );
		$product->set_regular_price( $price );
		return $product->save();
	}
}
