<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Schema;

class Test_Approval_Order extends TestCase {

	private const ABILITY = 'site-switchboard/update-post';

	private function refusal( array $input ): ?GuardException {
		try {
			Guard::check( self::ABILITY, $input, true );
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	private function approve( array $input ): void {
		$refusal = $this->refusal( $input );
		$this->assertNotNull( $refusal );
		$this->assertTrue( Guard::decide( (int) $refusal->approval_id(), Guard::STATUS_APPROVED, $this->admin_id ) );
	}

	public function reordered(): array {
		return array(
			'list sent back to front' => array( array( 'steps' => array( 'backup', 'delete' ) ), array( 'steps' => array( 1 => 'delete', 0 => 'backup' ) ) ),
			'nested list'             => array( array( 'plan' => array( 'steps' => array( 'backup', 'delete' ) ) ), array( 'plan' => array( 'steps' => array( 1 => 'delete', 0 => 'backup' ) ) ) ),
			'gaps in the numbers'     => array( array( 'steps' => array( 2 => 'backup', 5 => 'delete' ) ), array( 'steps' => array( 5 => 'delete', 2 => 'backup' ) ) ),
		);
	}

	/** @dataProvider reordered */
	public function test_an_approval_does_not_cover_the_same_items_in_another_order( array $approved, array $other ): void {
		$this->approve( $approved );
		$this->assertNotNull( $this->refusal( $other ), 'the other order waits for its own approval' );
		$this->assertNull( $this->refusal( $approved ), 'the approved order still runs' );
	}

	public function test_the_order_of_named_keys_does_not_matter(): void {
		$this->approve( array( 'b' => 2, 'a' => array( 'y' => 1, 'x' => array( 'one', 'two' ) ) ) );
		$this->assertNull( $this->refusal( array( 'a' => array( 'x' => array( 'one', 'two' ), 'y' => 1 ), 'b' => 2 ) ) );
	}

	public function test_a_request_stored_before_the_upgrade_still_matches(): void {
		global $wpdb;
		$input = array( 'post_id' => 1, 'meta' => array( 'z' => array( 'a', 'b' ), 'a' => array( 3 => 'c', 7 => 'd' ) ) );
		$this->approve( $input );
		// The canonical form earlier versions stored and hashed for this input.
		$old = '{"meta":{"a":{"3":"c","7":"d"},"z":["a","b"]},"post_id":1}';
		$this->assertSame( hash( 'sha256', $old ), $wpdb->get_var( 'SELECT input_hash FROM `' . Schema::table( 'approvals' ) . '`' ) );
		$this->assertNull( $this->refusal( $input ) );
	}
}
