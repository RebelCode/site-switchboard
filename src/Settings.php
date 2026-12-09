<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'site_switchboard_settings';

	public const DIGEST_DAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'kill_switch'                   => false,
			'destructive_requires_approval' => true,
			'calls_per_minute'              => 60,
			'writes_per_session'            => 200,
			'approval_ttl'                  => DAY_IN_SECONDS,
			'bridge_public_abilities'       => false,
			'disabled_abilities'            => array(),
			'abilities_baselined'           => false,
			'known_abilities'               => array(),
			'held_abilities'                => array(),
			'tool_token_budget'             => 33000,
			'audit_retention_days'          => 90,
			'read_only_mode'                => false,
			'role_ceiling_default'          => 'editor',
			'ceiling_unfiltered_html'       => false,
			'media_upload_max_mb'           => 10,
			'share_customer_contact'        => false,
			'rest_read_routes'              => array(),
			'digest_enabled'                => 'auto',
			'digest_day'                    => 'monday',
			'digest_hour'                   => 8,
			'digest_recipients'             => array(),
			'approval_email'                => false,
			'approval_email_users'          => array(),
			'approval_email_external'       => array(),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return self::sanitize( array_merge( self::defaults(), $stored ) );
	}

	/**
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * @param array<string,mixed> $values
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, self::sanitize( array_merge( self::all(), $values ) ), false );
	}

	/**
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $values ): array {
		$clean = array();
		foreach ( self::defaults() as $key => $default ) {
			$value = $values[ $key ] ?? $default;
			if ( is_bool( $default ) ) {
				$clean[ $key ] = (bool) $value;
			} elseif ( is_int( $default ) ) {
				$clean[ $key ] = max( 0, (int) $value );
			} elseif ( is_string( $default ) ) {
				$clean[ $key ] = sanitize_key( is_scalar( $value ) ? (string) $value : $default );
			} else {
				$clean[ $key ] = array_values( array_unique( array_map( 'sanitize_text_field', array_filter( (array) $value, 'is_string' ) ) ) );
			}
		}
		$clean['destructive_requires_approval'] = true;
		$clean['digest_enabled']                = in_array( $clean['digest_enabled'], array( 'on', 'off' ), true ) ? $clean['digest_enabled'] : 'auto';
		$clean['digest_day']                    = in_array( $clean['digest_day'], self::DIGEST_DAYS, true ) ? $clean['digest_day'] : 'monday';
		$clean['digest_hour']                   = min( 23, $clean['digest_hour'] );
		$clean['digest_recipients']             = self::valid_emails( $values['digest_recipients'] ?? array() );
		$clean['approval_email_users']          = self::user_ids( $values['approval_email_users'] ?? array() );
		$clean['approval_email_external']       = self::valid_emails( $values['approval_email_external'] ?? array() );
		return $clean;
	}

	/**
	 * @param mixed $ids
	 * @return array<int,int>
	 */
	private static function user_ids( $ids ): array {
		$valid = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( ( is_int( $id ) && $id > 0 ) || ( is_string( $id ) && ctype_digit( $id ) && (int) $id > 0 ) ) {
				$valid[] = (int) $id;
			}
		}
		return array_values( array_unique( $valid ) );
	}

	/**
	 * @param mixed $emails
	 * @return array<int,string>
	 */
	public static function valid_emails( $emails ): array {
		$valid = array();
		foreach ( is_array( $emails ) ? $emails : array() as $email ) {
			$email = is_string( $email ) ? sanitize_email( trim( $email ) ) : '';
			if ( '' !== $email && is_email( $email ) ) {
				$valid[ strtolower( $email ) ] = $valid[ strtolower( $email ) ] ?? $email;
			}
		}
		return array_values( $valid );
	}
}
