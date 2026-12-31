<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\BlockMarkup;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Unstorable_Arguments extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		Guard::end_call();
		add_filter( 'pre_wp_mail', '__return_true' );
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
	}

	public function tear_down(): void {
		Guard::end_call();
		parent::tear_down();
	}

	private function call( int $post_id ) {
		Guard::end_call();
		return $this->run_ability( 'update-post-meta', array( 'post_id' => $post_id, 'meta' => array( 'score' => INF ) ) );
	}

	public function test_an_approval_cannot_carry_over_to_another_target(): void {
		$this->require_approval();
		$first  = self::factory()->post->create();
		$second = self::factory()->post->create();

		$held = $this->call( $first );
		$this->assertWPError( $held );
		$data = (array) $held->get_error_data();
		if ( isset( $data['approval_id'] ) ) {
			Guard::decide( (int) $data['approval_id'], Guard::STATUS_APPROVED, $this->admin_id );
		}
		foreach ( array( $second, $first ) as $post_id ) {
			$result = $this->call( $post_id );
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_forbidden', $result->get_error_code() );
			$this->assertSame( '', get_post_meta( $post_id, 'score', true ) );
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_a_call_that_needs_no_approval_is_refused_and_uses_no_allowance(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		foreach ( array( INF, -INF, NAN, "\xff" ) as $value ) {
			Guard::end_call();
			try {
				Guard::check( 'site-switchboard/update-post', array( 'n' => $value ), false );
				$this->fail( 'the call ran' );
			} catch ( GuardException $e ) {
				$this->assertSame( GuardException::FORBIDDEN, $e->reason() );
				$this->assertStringContainsString( 'could not be read exactly', $e->getMessage() );
			}
		}
		Guard::end_call();
		Guard::check( 'site-switchboard/update-post', array( 'n' => 1 ), false );
	}

	public function test_a_tool_call_over_rest_with_an_overflowing_number_is_refused(): void {
		$this->require_approval();
		$post_id = self::factory()->post->create();
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'MCP-Protocol-Version', '2025-06-18' );
		$request->set_header( 'Mcp-Session-Id', $session );
		$request->set_body( '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"site-switchboard-update-post-meta","arguments":{"post_id":' . $post_id . ',"meta":{"score":1e999}}}}' );
		$response = wp_json_encode( $server->dispatch( $request )->get_data() );
		$this->assertMatchesRegularExpression( '/finite PHP floating-point range|could not be read exactly/', (string) $response );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		$this->assertSame( '', get_post_meta( $post_id, 'score', true ) );
	}

	public function test_an_overflowing_number_sent_as_text_is_refused_over_rest(): void {
		$this->require_approval();
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '5' );
		$product->set_status( 'publish' );
		$product->save();
		$server  = $this->fresh_rest_server();
		$session = $this->mcp_session( $server );
		$call    = function ( array $more ) use ( $server, $session, $product ) {
			Guard::end_call();
			return $this->mcp_rpc(
				$server,
				'tools/call',
				array(
					'name'      => 'site-switchboard-bulk-update-prices',
					'arguments' => array(
						'product_ids' => array( $product->get_id() ),
						'mode'        => 'set',
						'value'       => '1e999',
					) + $more,
				),
				$session
			)['data'];
		};
		$preview = $call( array() );
		$token   = $preview['result']['structuredContent']['token'] ?? 'none';
		$result = wp_json_encode(
			$call(
				array(
					'confirm' => true,
					'token'   => $token,
				)
			)
		);
		$this->assertStringContainsString( 'could not be read exactly', (string) $result );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		$this->assertSame( '5', wc_get_product( $product->get_id() )->get_regular_price( 'edit' ) );
	}

	public function test_a_whole_number_sent_as_a_float_is_still_accepted(): void {
		Guard::end_call();
		Guard::check( 'site-switchboard/update-post', array( 'n' => 10.0, 'o' => new \stdClass(), 'l' => array( 1.5, null, true ) ), false );
		$this->assertTrue( true );
	}

	public function test_stored_requests_without_their_input_cannot_be_claimed(): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'approvals' ),
			array(
				'ability'    => 'site-switchboard/update-post',
				'input'      => '',
				'status'     => Guard::STATUS_APPROVED,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id = (int) $wpdb->insert_id;
		Guard::backfill_input_hashes();
		$row = Guard::get_approval( $id );
		$this->assertSame( '', $row['input_hash'] );
		$this->assertSame( Guard::STATUS_EXPIRED, $row['status'] );
	}

	public function test_values_that_cannot_be_encoded_still_compare_as_different(): void {
		$this->assertNotSame( Write::hash( array( 'a' => INF ) ), Write::hash( array( 'a' => -INF ) ) );
		$this->assertSame( array( 'a' ), Write::changed_fields( array( 'a' => INF ), array( 'a' => -INF ) ) );
		$this->assertNotSame( Write::item_key( array( INF, 1 ) ), Write::item_key( array( INF, 2 ) ) );
		$this->assertFalse( BlockMarkup::keeps_structure( '<!-- wp:a {"n":1e999} /-->', '<!-- wp:b {"n":1e999} /-->', true ) );
		$this->assertSame( substr( hash_hmac( 'sha256', wp_json_encode( array( 'a' => 1.5, 'b' => 'x/y' ) ), wp_salt( 'auth' ) ), 0, 16 ), Write::hash( array( 'a' => 1.5, 'b' => 'x/y' ) ) );
		$id = self::factory()->post->create();
		add_post_meta( $id, 'api_token', array( 'a', INF ) );
		$before = Journal::snapshot_post( $id )['meta']['api_token'];
		update_post_meta( $id, 'api_token', array( 'b', INF ) );
		$this->assertNotSame( $before, Journal::snapshot_post( $id )['meta']['api_token'] );
	}

	public function test_a_change_whose_old_state_was_not_stored_is_not_undone(): void {
		$id = self::factory()->post->create();
		add_post_meta( $id, 'score', array( INF ) );
		$before = Journal::snapshot_post( $id );
		update_post_meta( $id, 'score', 2 );
		$change = Journal::record( 'site-switchboard/update-post-meta', 'post', (string) $id, $before, Journal::snapshot_post( $id ) );
		$this->assertFalse( Journal::undo_change( $change ) );
		$this->assertFalse( Journal::undo_change( $change, true ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_a_product_state_that_cannot_be_encoded_is_still_tracked(): void {
		$product = new \WC_Product_Simple();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 3 );
		$product->save();
		add_filter(
			'woocommerce_stock_amount',
			static function () {
				return INF;
			}
		);
		$input = array(
			'product_id'     => $product->get_id(),
			'stock_quantity' => 1,
		);
		$this->assertSame( INF, wc_get_product( $product->get_id() )->get_stock_quantity( 'edit' ) );
		$this->assertNotSame( '', \RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerceWrites::product_state( $input ) );
	}
}
