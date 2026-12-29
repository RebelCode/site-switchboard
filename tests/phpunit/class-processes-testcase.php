<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Schema;

/**
 * Tests that run calls in PHP processes of their own, each with its own
 * database connection. They see only what is committed, so nothing here runs
 * inside the transaction the other tests are rolled back with.
 */
abstract class ProcessesTestCase extends AbilitiesTestCase {

	protected const WOO = array( 'woocommerce/woocommerce.php' );

	protected const ELEMENTOR = array( 'elementor/elementor.php' );

	/** Tests before this one can leave the salts in the database behind what this process holds, which versions and tokens are made with. */
	private const SALTS = array( 'auth', 'secure_auth', 'logged_in', 'nonce' );

	private string $dir = '';

	/** @var array<int,array{0:resource,1:array<int,resource>}> */
	private array $children = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		self::commit_transaction();
		$wpdb->query( 'SET autocommit = 1' );
		$this->dir = get_temp_dir() . 'sswb-' . wp_generate_password( 12, false );
		mkdir( $this->dir );
	}

	public function tear_down(): void {
		foreach ( $this->children as $child ) {
			$this->finish( $child );
		}
		array_map( 'unlink', (array) glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
		parent::tear_down();
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( array( 'changes', 'approvals', 'audit', 'profiles', 'grants', 'counters' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		parent::tear_down_after_class();
	}

	/**
	 * @param array<string,mixed> $job See stubs/child.php.
	 * @return array{0:resource,1:array<int,resource>}
	 */
	protected function start( array $job ): array {
		$job += array(
			'user_id' => $this->admin_id,
			'profile' => Profiles::active_id(),
			'salts'   => array_combine( self::SALTS, array_map( 'wp_salt', self::SALTS ) ),
			'dir'     => $this->dir,
		);
		$pipes = array();
		$child = proc_open( array( PHP_BINARY, '-d', 'log_errors=0', '-d', 'display_errors=0', __DIR__ . '/stubs/child.php', wp_json_encode( $job ) ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $child );
		return $this->children[] = array( $child, $pipes );
	}

	/**
	 * @param array{0:resource,1:array<int,resource>} $child
	 * @return mixed What the call returned, null when PHP stopped before it did.
	 */
	protected function finish( array $child ) {
		$out = '';
		if ( is_resource( $child[1][1] ) ) {
			$out = (string) stream_get_contents( $child[1][1] );
			fclose( $child[1][1] );
			fclose( $child[1][2] );
			proc_close( $child[0] );
		}
		wp_cache_flush();
		return preg_match( '/^@@(.*)$/m', $out, $found ) ? json_decode( $found[1], true ) : null;
	}

	/**
	 * Starts one call that waits in the middle of its save, starts the other,
	 * lets the first go on a second after the other began, and returns what
	 * both answered.
	 *
	 * @param array<string,mixed> $first
	 * @param array<string,mixed> $second
	 * @return array{0:mixed,1:mixed}
	 */
	protected function at_once( array $first, array $second, float $hold = 1 ): array {
		$one = $this->start( array( 'stop' => 'wait' ) + $first );
		$this->await( '/in' );
		$seen = count( (array) glob( $this->dir . '/ready-*' ) );
		$two  = $this->start( $second );
		$this->await( '/ready-*', $seen + 1 );
		usleep( (int) ( $hold * 1000000 ) );
		touch( $this->dir . '/go' );
		return array( $this->finish( $one ), $this->finish( $two ) );
	}

	protected function await( string $file, int $count = 1 ): void {
		$end = microtime( true ) + 30;
		while ( count( (array) glob( $this->dir . $file ) ) < $count ) {
			if ( microtime( true ) > $end ) {
				$this->fail( 'The other process never got to ' . $file );
			}
			usleep( 20000 );
			clearstatcache();
		}
	}

	/**
	 * Kills a child the way a host does, so that PHP can't run anything more.
	 *
	 * @param array{0:resource,1:array<int,resource>} $child
	 */
	protected function kill( array $child ): void {
		proc_terminate( $child[0], 9 );
		$this->finish( $child );
	}

	protected function assertConflict( $result ): void {
		$this->assertIsArray( $result );
		$this->assertSame( 'site_switchboard_conflict', $result['error'] ?? 'saved', (string) wp_json_encode( $result ) );
	}
}
