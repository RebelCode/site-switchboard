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

	private function approve( array $input ): int {
		$refusal = $this->refusal( $input );
		$this->assertNotNull( $refusal );
		$id = (int) $refusal->approval_id();
		$this->assertTrue( Guard::decide( $id, Guard::STATUS_APPROVED, $this->admin_id ) );
		return $id;
	}

	/** Each pair holds the same entries one level down, in another order. */
	public function reordered(): array {
		return array(
			'list sent back to front'      => array( array( 'backup', 'delete' ), array( 1 => 'delete', 0 => 'backup' ) ),
			'keys counted from one'        => array( array( 1 => 'backup', 2 => 'delete' ), array( 2 => 'delete', 1 => 'backup' ) ),
			'gaps in the numbers'          => array( array( 2 => 'backup', 5 => 'delete' ), array( 5 => 'delete', 2 => 'backup' ) ),
			'numbers mixed with names'     => array( array( 0 => 'a', 'x' => 'b' ), array( 'x' => 'b', 0 => 'a' ) ),
			'names given for a list'       => array( array( 'b' => 'one', 'a' => 'two' ), array( 'a' => 'two', 'b' => 'one' ) ),
			'map deeper in a custom field' => array( array( 'k' => array( 'first' => 1, 'then' => 2 ) ), array( 'k' => array( 'then' => 2, 'first' => 1 ) ) ),
		);
	}

	/** @dataProvider reordered */
	public function test_another_order_is_another_call( array $first, array $other ): void {
		$id = $this->approve( array( 'set' => $first ) );
		$this->assertSame( wp_json_encode( array( 'set' => $first ) ), Guard::get_approval( $id )['input'], 'stored in the order received' );

		$second = $this->refusal( array( 'set' => $other ) );
		$this->assertNotNull( $second, 'the other order waits for its own approval' );
		$this->assertSame( wp_json_encode( array( 'set' => $other ) ), Guard::get_approval( (int) $second->approval_id() )['input'] );
		$this->assertNull( $this->refusal( array( 'set' => $first ) ), 'the approved order still runs' );
	}

	public function test_a_plain_list_still_matches(): void {
		$this->approve( array( 'post_id' => 1, 'steps' => array( 'one', 'two' ) ) );
		$this->assertNull( $this->refusal( array( 'post_id' => 1, 'steps' => array( 'one', 'two' ) ) ) );
	}

	public function test_the_order_of_argument_names_does_not_matter(): void {
		$this->approve( array( 'title' => 'T', 'post_id' => 1, 'meta' => array( 'y' => 1, 'x' => 2 ) ) );
		$this->assertNull( $this->refusal( array( 'meta' => array( 'y' => 1, 'x' => 2 ), 'post_id' => 1, 'title' => 'T' ) ) );
	}

	public function test_a_request_approved_under_sorted_keys_no_longer_matches(): void {
		global $wpdb;
		$input = array( 'post_id' => 1, 'meta' => array( 'z' => 1, 'a' => 2 ) );
		$id    = $this->approve( $input );
		// What earlier versions stored and hashed for this input.
		$old = '{"meta":{"a":2,"z":1},"post_id":1}';
		$wpdb->update( Schema::table( 'approvals' ), array( 'input' => $old, 'input_hash' => hash( 'sha256', $old ) ), array( 'id' => $id ) );

		$again = $this->refusal( $input );

		$this->assertSame( GuardException::APPROVAL_REQUIRED, $again->reason() );
		$this->assertNotSame( $id, $again->approval_id() );
	}
}
