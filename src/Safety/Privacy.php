<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Personal data export and erasure for the audit log, change history,
 * approvals, approval email links, grants and OAuth connections. A row belongs
 * to a person when they are its user, when it names them as the approver who
 * decided by email, or when their email address appears in what it stored.
 * Erasing deletes rows that hold the address and takes the person's id and
 * approver address off the rest. OAuth connections are revoked, then removed
 * with their tokens, and email links are removed.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Privacy {

	public const ID = 'site-switchboard';

	private const PAGE = 100;

	/**
	 * Table => payload columns, user id columns and approver address columns.
	 */
	private const TABLES = array(
		'audit'        => array(
			'payload' => array( 'data' ),
			'users'   => array( 'user_id' ),
			'action'  => 'event',
		),
		'changes'      => array(
			'payload' => array( 'before', 'after' ),
			'users'   => array( 'user_id' ),
			'action'  => 'ability',
		),
		'approvals'      => array(
			'payload' => array( 'input', 'preview' ),
			'users'   => array( 'user_id', 'decided_by' ),
			'emails'  => array( 'decided_email' ),
			'action'  => 'ability',
		),
		'approval_links' => array(
			'payload' => array(),
			'users'   => array( 'user_id' ),
			'emails'  => array( 'recipient' ),
			'action'  => 'action',
			'purge'   => true,
		),
		'grants'       => array(
			'payload' => array(),
			'users'   => array( 'user_id', 'created_by', 'ended_by' ),
			'action'  => 'kind',
		),
		'oauth_grants' => array(
			'payload' => array(),
			'users'   => array( 'user_id' ),
			'action'  => 'client_id',
			'purge'   => true,
		),
		'oauth_codes'  => array(
			'payload' => array(),
			'users'   => array( 'user_id' ),
			'action'  => 'client_id',
			'time'    => 'expires_at',
			'purge'   => true,
		),
	);

	public static function boot(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * @param array<string,array<string,mixed>> $exporters
	 * @return array<string,array<string,mixed>>
	 */
	public static function register_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Site Switchboard', 'site-switchboard' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string,array<string,mixed>> $erasers
	 * @return array<string,array<string,mixed>>
	 */
	public static function register_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Site Switchboard', 'site-switchboard' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email
	 * @param int    $page
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		global $wpdb;
		$email  = trim( (string) $email );
		$offset = ( max( 1, (int) $page ) - 1 ) * self::PAGE;
		$items  = array();
		$done   = true;
		if ( '' === $email ) {
			return array(
				'data' => $items,
				'done' => $done,
			);
		}

		foreach ( self::TABLES as $name => $table ) {
			list( $where, $args ) = self::where( $table, $email );
			if ( '' === $where ) {
				continue;
			}
			$rows                 = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", Schema::table( $name ), ...array_merge( $args, array( self::PAGE, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only, filled from $args.
			$rows                 = is_array( $rows ) ? $rows : array();
			if ( count( $rows ) === self::PAGE ) {
				$done = false;
			}
			$user_id              = self::user_id( $email );
			foreach ( $rows as $row ) {
				$about_user = false;
				foreach ( $table['users'] as $column ) {
					$about_user = $about_user || ( $user_id > 0 && (int) $row[ $column ] === $user_id );
				}
				foreach ( $table['emails'] ?? array() as $column ) {
					$about_user = $about_user || 0 === strcasecmp( (string) $row[ $column ], $email );
				}
				if ( $about_user || self::holds_email( $table, $row, $email ) ) {
					$items[] = self::item( $name, $table, $row, $email );
				}
			}
		}

		return array(
			'data' => $items,
			'done' => $done,
		);
	}

	/**
	 * Walks each table by id in one call, so rows that only look like a match
	 * can't hide real matches behind them.
	 *
	 * @param string $email
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public static function erase( $email ): array {
		global $wpdb;
		$email   = trim( (string) $email );
		$removed = false;
		$done    = true;
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$user_id = self::user_id( $email );
		if ( $user_id > 0 ) {
			Store::revoke_user_grants( $user_id, 'erased' );
		}
		foreach ( self::TABLES as $name => $table ) {
			$db                   = Schema::table( $name );
			list( $where, $args ) = self::where( $table, $email );
			if ( '' === $where ) {
				continue;
			}
			$after                = 0;
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id > %d AND {$where} ORDER BY id ASC LIMIT %d", $db, ...array_merge( array( $after ), $args, array( self::PAGE ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only, filled from $args.
				$rows = is_array( $rows ) ? $rows : array();
				$seen = count( $rows );
				foreach ( $rows as $row ) {
					$after = (int) $row['id'];
					if ( self::holds_email( $table, $row, $email ) || ! empty( $table['purge'] ) ) {
						if ( 'oauth_grants' === $name ) {
							$wpdb->delete( Schema::table( 'oauth_tokens' ), array( 'family_id' => (string) $row['family_id'] ), array( '%s' ) );
						}
						$removed = (bool) $wpdb->delete( $db, array( 'id' => (int) $row['id'] ), array( '%d' ) ) || $removed;
						continue;
					}
					$clear  = array();
					$format = array();
					foreach ( $table['users'] as $column ) {
						if ( $user_id > 0 && (int) $row[ $column ] === $user_id ) {
							$clear[ $column ] = 0;
							$format[]         = '%d';
						}
					}
					foreach ( $table['emails'] ?? array() as $column ) {
						if ( 0 === strcasecmp( (string) $row[ $column ], $email ) ) {
							$clear[ $column ] = '';
							$format[]         = '%s';
						}
					}
					if ( $clear ) {
						$removed = (bool) $wpdb->update( $db, $clear, array( 'id' => (int) $row['id'] ), $format, array( '%d' ) ) || $removed;
					}
				}
			} while ( self::PAGE === $seen );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $done,
		);
	}

	private static function user_id( string $email ): int {
		$user = get_user_by( 'email', $email );
		return $user instanceof \WP_User ? (int) $user->ID : 0;
	}

	/**
	 * The address as it appears in the stored JSON, and as typed.
	 *
	 * @return array<int,string>
	 */
	private static function needles( string $email ): array {
		$encoded = substr( (string) wp_json_encode( $email ), 1, -1 );
		return array_values( array_unique( array( $email, $encoded ) ) );
	}

	/**
	 * @param array<string,mixed> $table
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private static function where( array $table, string $email ): array {
		global $wpdb;
		$parts   = array();
		$args    = array();
		$user_id = self::user_id( $email );
		if ( $user_id > 0 ) {
			foreach ( $table['users'] as $column ) {
				$parts[] = '%i = %d';
				$args[]  = $column;
				$args[]  = $user_id;
			}
		}
		foreach ( $table['emails'] ?? array() as $column ) {
			$parts[] = '%i = %s';
			$args[]  = $column;
			$args[]  = $email;
		}
		foreach ( $table['payload'] as $column ) {
			foreach ( self::needles( $email ) as $needle ) {
				$parts[] = '%i LIKE %s';
				$args[]  = $column;
				$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
			}
		}
		return array( $parts ? '(' . implode( ' OR ', $parts ) . ')' : '', $args );
	}

	/**
	 * @param array<string,mixed> $table
	 * @param array<string,mixed> $row
	 */
	private static function holds_email( array $table, array $row, string $email ): bool {
		$pattern = self::address_pattern( $email );
		foreach ( $table['payload'] as $column ) {
			$raw     = (string) $row[ $column ];
			$decoded = json_decode( $raw, true );
			$strings = null === $decoded && 'null' !== trim( $raw ) ? array( $raw ) : self::strings( $decoded );
			foreach ( $strings as $string ) {
				if ( preg_match( $pattern, $string ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Every key and string value in a decoded payload, so escapes in the
	 * stored JSON can't hide an address from the boundary check.
	 *
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function strings( $value ): array {
		if ( is_string( $value ) ) {
			return array( $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) ) {
				$out[] = $key;
			}
			$out = array_merge( $out, self::strings( $item ) );
		}
		return $out;
	}

	/**
	 * A stored payload with other people's contact details masked, whether or
	 * not the site shows them to AI agents.
	 */
	private static function without_others( string $stored, string $email, bool $preview ): string {
		$value = json_decode( $stored, true );
		$json  = null !== $value || 'null' === trim( $stored );
		if ( ! $json ) {
			$value = $stored;
		}
		// Names and phone numbers are told by their key, so a preview's plain text code stays out, as it does from the masked copy.
		if ( $preview && is_array( $value ) ) {
			$value = is_array( $value['masked'] ?? null ) ? $value['masked'] : $value;
			unset( $value['code'] );
		}
		add_filter( 'site_switchboard_share_customer_contact', '__return_false', PHP_INT_MAX );
		$masked = Redact::personal( $value, array(), true );
		remove_filter( 'site_switchboard_share_customer_contact', '__return_false', PHP_INT_MAX );
		$kept = self::keeping_own( $value, $masked, $email );
		return $json ? (string) wp_json_encode( $kept, JSON_UNESCAPED_SLASHES ) : (string) $kept;
	}

	/**
	 * The masked copy, with every string whose only address is this person's
	 * left as it was.
	 *
	 * @param mixed $value
	 * @param mixed $masked
	 * @return mixed
	 */
	private static function keeping_own( $value, $masked, string $email ) {
		if ( is_array( $value ) && is_array( $masked ) ) {
			foreach ( $masked as $key => $item ) {
				$masked[ $key ] = self::keeping_own( $value[ $key ] ?? null, $item, $email );
			}
			return $masked;
		}
		if ( ! is_string( $value ) || ! preg_match( self::address_pattern( $email ), $value ) ) {
			return $masked;
		}
		$rest = preg_replace( self::address_pattern( $email ), ' ', $value );
		return null !== $rest && array() === Redact::contact_spans( $rest ) ? $value : $masked;
	}

	/**
	 * Matches the whole address only, not one that merely contains it. A quote
	 * before it is part of a longer address only when something comes before the quote.
	 */
	private static function address_pattern( string $email ): string {
		return '/(?<![A-Za-z0-9._%+\-])(?<![A-Za-z0-9._%+\-]\')' . preg_quote( $email, '/' ) . '(?![A-Za-z0-9\-]|\.[A-Za-z0-9])/i';
	}

	/**
	 * @param array<string,mixed> $table
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function item( string $name, array $table, array $row, string $email ): array {
		$labels = array(
			'audit'        => __( 'Audit log entry', 'site-switchboard' ),
			'changes'      => __( 'Change made by an AI agent', 'site-switchboard' ),
			'approvals'      => __( 'Approval request', 'site-switchboard' ),
			'approval_links' => __( 'Approval email link', 'site-switchboard' ),
			'grants'       => __( 'Approval grant', 'site-switchboard' ),
			'oauth_grants' => __( 'App connection', 'site-switchboard' ),
			'oauth_codes'  => __( 'App authorization code', 'site-switchboard' ),
		);
		$time   = $table['time'] ?? 'created_at';
		$when   = (string) $row[ $time ];
		if ( ctype_digit( $when ) ) {
			$when = gmdate( 'Y-m-d H:i:s', (int) $when );
		}
		$data = array(
			array(
				'name'  => __( 'Record', 'site-switchboard' ),
				'value' => $labels[ $name ],
			),
			array(
				'name'  => 'expires_at' === $time ? __( 'Expires (UTC)', 'site-switchboard' ) : __( 'Date (UTC)', 'site-switchboard' ),
				'value' => $when,
			),
			array(
				'name'  => in_array( $name, array( 'oauth_grants', 'oauth_codes' ), true ) ? __( 'App', 'site-switchboard' ) : __( 'Action', 'site-switchboard' ),
				'value' => (string) $row[ $table['action'] ],
			),
		);
		if ( 'changes' === $name ) {
			$data[] = array(
				'name'  => __( 'Object', 'site-switchboard' ),
				'value' => $row['object_type'] . ' ' . $row['object_id'],
			);
		}
		if ( 'approvals' === $name ) {
			$data[] = array(
				'name'  => __( 'Status', 'site-switchboard' ),
				'value' => (string) $row['status'],
			);
		}
		foreach ( $table['emails'] ?? array() as $column ) {
			if ( 0 === strcasecmp( (string) $row[ $column ], $email ) ) {
				$data[] = array(
					'name'  => 'approval_links' === $name ? __( 'Sent to', 'site-switchboard' ) : __( 'Decided by email', 'site-switchboard' ),
					'value' => (string) $row[ $column ],
				);
			}
		}
		// Payloads can hold other people's data, so they're exported only when they hold this person's address.
		if ( self::holds_email( $table, $row, $email ) ) {
			foreach ( $table['payload'] as $column ) {
				$data[] = array(
					'name'  => $column,
					'value' => self::without_others( (string) $row[ $column ], $email, 'preview' === $column ),
				);
			}
		}
		return array(
			'group_id'    => self::ID,
			'group_label' => __( 'Site Switchboard activity', 'site-switchboard' ),
			'item_id'     => self::ID . '-' . $name . '-' . (int) $row['id'],
			'data'        => $data,
		);
	}
}
