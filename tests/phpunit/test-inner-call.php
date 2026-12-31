<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\ExecutionGate;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Inner_Call extends AddonTestCase {

	private const TOOL = 'site-switchboard/shop-apply';

	/** @var array<int,string> What ran, as "ability:id". */
	private array $ran = array();

	private bool $throws = false;

	/** @var array<int,mixed> Results of calls made from inside the inner one. */
	private array $nested = array();

	public function set_up(): void {
		parent::set_up();
		$this->ran    = array();
		$this->nested = array();
		$this->throws = false;
		foreach ( array( 'shop/apply', 'crm/delete' ) as $name ) {
			$this->register(
				$name,
				array(
					'execute_callback' => function ( $input = null ) use ( $name ) {
						$this->ran[] = $name . ':' . (int) ( $input['id'] ?? 0 );
						if ( $this->throws ) {
							throw new \RuntimeException( 'failed' );
						}
						return array( 'ok' => true );
					},
				)
			);
		}
		$this->register_tool(
			self::TOOL,
			array( 'execute_callback' => static fn( $input = null ) => ExecutionGate::run_inner( wp_get_ability( 'shop/apply' ), $input ) )
		);
	}

	private function call_tool() {
		return wp_get_ability( self::TOOL )->execute( array( 'id' => 1 ) );
	}

	/**
	 * A direct call to an ability that isn't a served tool is refused.
	 */
	private function assert_refused_directly(): void {
		$before = $this->ran;
		try {
			$result = wp_get_ability( 'shop/apply' )->execute( array( 'id' => 1 ) );
		} catch ( \Exception $e ) {
			$result = new \WP_Error( 'refused', $e->getMessage() );
		}
		$this->assertWPError( $result );
		$this->assertSame( $before, $this->ran );
	}

	private function attempt( string $ability, int $id ): void {
		try {
			$this->nested[] = wp_get_ability( $ability )->execute( array( 'id' => $id ) );
		} catch ( \Exception $e ) {
			$this->nested[] = new \WP_Error( 'refused', $e->getMessage() );
		}
	}

	private function logged_tools(): array {
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT data FROM `' . Schema::table( 'audit' ) . "` WHERE event = 'tool_call' ORDER BY id" );
		return array_map( static fn( $data ) => json_decode( $data, true )['ability'], $rows );
	}

	public function test_the_inner_call_runs_and_only_the_tool_is_logged(): void {
		$this->assertSame( array( 'ok' => true ), $this->call_tool() );
		$this->assertSame( array( 'shop/apply:1' ), $this->ran );
		$this->assertSame( array( self::TOOL ), $this->logged_tools() );
		$this->assertNotNull( Context::current() );
		$this->assert_refused_directly();
	}

	public function hooks(): array {
		return array(
			'before_execute first'  => array( 'wp_before_execute_ability', 0 ),
			'before_execute later'  => array( 'wp_before_execute_ability', 10 ),
			'pre_execute first'     => array( 'wp_pre_execute_ability', 0 ),
			'pre_execute later'     => array( 'wp_pre_execute_ability', 10 ),
		);
	}

	/** @dataProvider hooks */
	public function test_other_calls_made_during_the_inner_one_are_checked( string $hook, int $priority ): void {
		if ( 'wp_pre_execute_ability' === $hook && ! class_exists( '\WP_Filter_Sentinel' ) ) {
			$this->markTestSkipped( 'WordPress 7.1 added this filter.' );
		}
		$done = false;
		add_filter(
			$hook,
			function ( ...$args ) use ( $hook, &$done ) {
				if ( ! $done && 'shop/apply' === ( 'wp_pre_execute_ability' === $hook ? $args[1] : $args[0] ) ) {
					$done = true;
					$this->attempt( 'crm/delete', 9 );
					$this->attempt( 'shop/apply', 9 );
				}
				return $args[0];
			},
			$priority,
			4
		);

		$this->assertSame( array( 'ok' => true ), $this->call_tool() );
		$this->assertCount( 2, $this->nested );
		$this->assertContainsOnlyInstancesOf( \WP_Error::class, $this->nested );
		$this->assertSame( array( 'shop/apply:1' ), $this->ran );
	}

	public function test_an_exception_leaves_nothing_marked(): void {
		$this->throws = true;
		try {
			$result = $this->call_tool();
		} catch ( \Exception $e ) {
			$result = new \WP_Error( 'thrown', $e->getMessage() );
		}
		$this->assertWPError( $result );
		$this->throws = false;
		$this->assert_refused_directly();
	}

	public function test_an_inner_call_stopped_before_its_checks_leaves_nothing_marked(): void {
		$this->register_tool(
			'site-switchboard/shop-bad',
			array( 'execute_callback' => static fn() => ExecutionGate::run_inner( wp_get_ability( 'shop/apply' ), 'not an object' ) )
		);
		wp_get_ability( 'site-switchboard/shop-bad' )->execute( array() );
		$this->assertSame( array(), $this->ran );
		$this->assert_refused_directly();
	}

	public function test_outside_a_tool_it_is_an_ordinary_call(): void {
		try {
			$result = ExecutionGate::run_inner( wp_get_ability( 'shop/apply' ), array( 'id' => 1 ) );
		} catch ( \Exception $e ) {
			$result = new \WP_Error( 'refused', $e->getMessage() );
		}
		$this->assertWPError( $result );
		$this->assertSame( array(), $this->ran );
	}

	public function test_one_of_the_plugins_own_tools_is_checked_as_usual(): void {
		$ran = false;
		$this->register_tool(
			'site-switchboard/shop-off',
			array(
				'execute_callback' => static function () use ( &$ran ) {
					$ran = true;
					return array();
				},
			)
		);
		$this->register_tool(
			'site-switchboard/shop-reach',
			array(
				'execute_callback' => static function () {
					try {
						return ExecutionGate::run_inner( wp_get_ability( 'site-switchboard/shop-off' ), array() );
					} catch ( \Exception $e ) {
						return array( 'refused' => true );
					}
				},
			)
		);
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/shop-off' ) ) );

		wp_get_ability( 'site-switchboard/shop-reach' )->execute( array() );

		$this->assertFalse( $ran );
	}

	public function test_the_inner_call_keeps_what_the_tool_took_from_the_limits(): void {
		global $wpdb;
		Settings::update( array( 'writes_per_session' => 5 ) );
		$used = null;
		$this->register_tool(
			'site-switchboard/shop-write',
			array(
				'execute_callback' => static function () use ( &$used, $wpdb ) {
					Guard::check( 'site-switchboard/shop-write', array(), false );
					ExecutionGate::run_inner( wp_get_ability( 'shop/apply' ), array( 'id' => 1 ) );
					$used = (int) $wpdb->get_var( 'SELECT used FROM `' . Schema::table( 'counters' ) . "` WHERE bucket LIKE 's:%'" );
					return array();
				},
			)
		);

		wp_get_ability( 'site-switchboard/shop-write' )->execute( array() );

		$this->assertSame( 1, $used );
	}
}
