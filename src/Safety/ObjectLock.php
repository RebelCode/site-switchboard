<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Redirects;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Abilities\SiteSettings;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\TermSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps two changes of the same object apart, from the check of its version to
 * the entry in the change history.
 *
 * The lock is a named lock of the database (GET_LOCK), which belongs to the
 * connection: it ends with it, so a PHP process that dies never leaves one
 * behind, and it needs no table, no expiry and no object cache. Names carry
 * the database and the site's table prefix, because a server shares them
 * between all its databases.
 *
 * Two calls can't wait for each other in a circle: locks are taken in the
 * order of their names, and a call that already holds one never waits for a
 * name that comes before it.
 */
final class ObjectLock {

	private const WAIT_SECONDS = 5;

	private const POSTS = array( 'post', 'menu_item', 'attachment', 'elementor_page', 'elementor_kit', 'woo_product', 'woo_coupon', 'woo_order', 'woo_refund', 'cf7_form', 'wpforms_form' );

	private const SETTINGS = 'settings';

	/** @var array<string,int> Lock name => how many calls in this request, one inside another, hold it. */
	private static array $held = array();

	/**
	 * What to lock for an object in the change history. Several types name the
	 * same post or term, and some keep all their objects in one stored option,
	 * where a change of one rewrites the others.
	 */
	public static function key( string $type, string $id ): string {
		if ( in_array( $type, self::POSTS, true ) ) {
			return 'post:' . (int) $id;
		}
		switch ( $type ) {
			case 'acf':
				return 0 === strpos( $id, 'term_' ) ? 'term:' . (int) substr( $id, 5 ) : 'post:' . (int) $id;
			case 'nav_menu':
				return 'term:' . (int) $id;
			case 'option':
				return in_array( $id, SiteSettings::WRITABLE, true ) ? self::SETTINGS : 'option:' . $id;
			case 'menu_location':
				return 'option:theme_mods_' . get_stylesheet();
			case 'term_seo':
				return 'option:' . TermSeo::OPTION;
			case Redirects::TYPE:
				return 'option:' . Redirects::OPTION;
			case SiteGuide::TYPE:
				return 'option:' . SiteGuide::OPTION;
		}
		return $type . ':' . $id;
	}

	/**
	 * Runs $work while no other call can change the objects. What this request
	 * read of them before is forgotten first, so $work sees what is stored now.
	 *
	 * @param array<int,string> $keys From key().
	 * @return mixed What $work returns, or an error, before anything ran, when another call holds one of them.
	 */
	public static function hold( array $keys, callable $work ) {
		$names = array();
		foreach ( self::one_at_a_time() ? array( 'site' ) : $keys as $key ) {
			$names[] = self::name( $key );
		}
		$names = array_unique( $names );
		sort( $names, SORT_STRING );

		$taken    = array();
		$new      = false;
		$deadline = microtime( true ) + self::WAIT_SECONDS;
		try {
			foreach ( $names as $name ) {
				$new = $new || ! isset( self::$held[ $name ] );
				$got = self::take( $name, $deadline );
				if ( true !== $got ) {
					return false === $got
						? Support::error( 'busy', __( 'This is being changed right now by another call, so nothing was changed. Try again in a few seconds.', 'site-switchboard' ), 409 )
						: Support::error( 'lock_failed', __( 'The site\'s database did not give the lock that keeps two changes apart, so nothing was changed. Tell the site owner if it keeps happening.', 'site-switchboard' ), 500 );
				}
				$taken[] = $name;
			}
			if ( $new ) {
				self::forget( $keys );
			}
			return $work();
		} finally {
			foreach ( array_reverse( $taken ) as $name ) {
				self::drop( $name );
			}
		}
	}

	/**
	 * Has the next read of these objects come from the database.
	 *
	 * @param array<int,string> $keys From key().
	 */
	public static function forget( array $keys ): void {
		foreach ( $keys as $key ) {
			list( $kind, $id ) = array_pad( explode( ':', $key, 2 ), 2, '' );
			if ( 'post' === $kind ) {
				wp_cache_delete( (int) $id, 'posts' );
				wp_cache_delete( (int) $id, 'post_meta' );
				foreach ( get_taxonomies() as $taxonomy ) {
					wp_cache_delete( (int) $id, $taxonomy . '_relationships' );
				}
				if ( class_exists( '\\WC_Cache_Helper' ) ) {
					\WC_Cache_Helper::invalidate_cache_group( 'object_' . (int) $id );
				}
			} elseif ( 'term' === $kind ) {
				wp_cache_delete( (int) $id, 'terms' );
				wp_cache_delete( (int) $id, 'term_meta' );
			} elseif ( 'comment' === $kind ) {
				wp_cache_delete( (int) $id, 'comment' );
			} else {
				wp_cache_delete_multiple( array_merge( array( 'alloptions', 'notoptions' ), '' === $id ? SiteSettings::WRITABLE : array( $id ) ), 'options' );
			}
		}
		if ( function_exists( 'acf_get_store' ) && acf_get_store( 'values' ) ) {
			acf_get_store( 'values' )->reset();
		}
		// The copies this request keeps for itself, of anything built from these objects. What a shared cache holds stays.
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	private static function name( string $key ): string {
		global $wpdb;
		return 'sswb:' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $key );
	}

	/**
	 * @return bool|null False when another call holds it, null when the database gave no answer.
	 */
	private static function take( string $name, float $deadline ): ?bool {
		global $wpdb;
		if ( isset( self::$held[ $name ] ) ) {
			++self::$held[ $name ];
			return true;
		}
		$wait = self::$held && strcmp( $name, (string) max( array_keys( self::$held ) ) ) < 0 ? 0 : max( 0, (int) ceil( $deadline - microtime( true ) ) );
		// With read replicas, the lock and what is read under it have to come from the server that takes the writes.
		foreach ( array( 'send_reads_to_masters', 'send_reads_to_primaries' ) as $method ) {
			if ( method_exists( $wpdb, $method ) ) {
				$wpdb->$method();
			}
		}
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) );
		$wpdb->suppress_errors( $quiet );
		if ( null === $got ) {
			return null;
		}
		if ( 1 !== (int) $got ) {
			return false;
		}
		self::$held[ $name ] = 1;
		return true;
	}

	private static function drop( string $name ): void {
		global $wpdb;
		if ( --self::$held[ $name ] > 0 ) {
			return;
		}
		unset( self::$held[ $name ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * Before MySQL 5.7.5 and MariaDB 10.0.2 a connection holds one named lock,
	 * and taking a second silently gives up the first. There, one lock covers
	 * the whole site.
	 */
	private static function one_at_a_time(): bool {
		global $wpdb;
		return self::holds_one( (string) $wpdb->db_server_info(), (string) $wpdb->db_version() );
	}

	private static function holds_one( string $server, string $version ): bool {
		if ( preg_match( '/(\d+\.\d+\.\d+)-MariaDB/i', $server, $found ) ) {
			return version_compare( $found[1], '10.0.2', '<' );
		}
		return version_compare( $version, '5.7.5', '<' );
	}
}
