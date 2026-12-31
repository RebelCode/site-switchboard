<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

abstract class AbilitiesTestCase extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->trust_all();
	}

	/**
	 * @return mixed
	 */
	protected function run_ability( string $name, array $input = array() ) {
		$ability = wp_get_ability( 'site-switchboard/' . $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	protected function as_role( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		return $id;
	}

	protected function assertDeniedFor( string $role, string $name, array $input = array() ): void {
		$before_changes = $this->count_rows( 'changes' );
		$this->as_role( $role );
		$result = $this->run_ability( $name, $input );
		$this->assertWPError( $result, $name . ' should be denied for ' . $role );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertSame( $before_changes, $this->count_rows( 'changes' ), 'a denied call writes no journal entry' );
	}

	protected function assertJournaled( array $result, string $type, string $ability ): array {
		$this->assertArrayHasKey( 'change_id', $result );
		$row = Journal::get_change( $result['change_id'] );
		$this->assertNotNull( $row );
		$this->assertSame( $type, $row['object_type'] );
		$this->assertSame( 'site-switchboard/' . $ability, $row['ability'] );
		return $row;
	}

	protected function assertOk( $result ): array {
		$data = is_wp_error( $result ) ? $result->get_error_data() : null;
		$this->assertNotWPError( $result, (string) ( $data['exception_message'] ?? '' ) );
		$this->assertIsArray( $result );
		return $result;
	}
}
