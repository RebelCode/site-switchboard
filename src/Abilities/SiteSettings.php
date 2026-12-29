<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\ObjectLock;

defined( 'ABSPATH' ) || exit;

final class SiteSettings {

	public const WRITABLE = array( 'blogname', 'blogdescription', 'timezone_string', 'date_format', 'posts_per_page', 'default_comment_status' );

	/**
	 * @return array<int,string>
	 */
	public static function writable(): array {
		return self::WRITABLE;
	}

	public static function register(): void {
		$props = array(
			'blogname'               => array( 'type' => 'string' ),
			'blogdescription'        => array( 'type' => 'string' ),
			'timezone_string'        => array(
				'type'        => 'string',
				'description' => __( 'A timezone name such as Europe/Lisbon.', 'site-switchboard' ),
			),
			'date_format'            => array( 'type' => 'string' ),
			'posts_per_page'         => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
			),
			'default_comment_status' => array(
				'type' => 'string',
				'enum' => array( 'open', 'closed' ),
			),
		);

		Support::register(
			'get-settings',
			array(
				'label'       => __( 'Get settings', 'site-switchboard' ),
				'description' => __( 'Read the site title, tagline, timezone, date format, posts per page, default comment status and permalink structure.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'exec'        => array( __CLASS__, 'get_settings' ),
				'perm'        => array( __CLASS__, 'can_manage' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'update-settings',
			array(
				'label'       => __( 'Update settings', 'site-switchboard' ),
				'description' => __( 'Change the site title, tagline, timezone, date format, posts per page or default comment status. Settings you leave out stay as they are. The permalink structure is read-only. Pass expected (the version from get-settings) to refuse the change if the settings were edited since you read them. May wait for the site owner\'s approval.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => $props,
				'exec'        => array( __CLASS__, 'update_settings' ),
				'perm'        => array( __CLASS__, 'can_manage' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_manage( $input = null ): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function values(): array {
		$out = array();
		foreach ( array_merge( self::WRITABLE, array( 'permalink_structure' ) ) as $name ) {
			$value        = Journal::snapshot_option( $name )['value'];
			$out[ $name ] = 'posts_per_page' === $name ? (int) $value : (string) $value;
		}
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function get_settings( $input = null ): array {
		return array_merge(
			self::values(),
			array(
				'read_only' => array( 'permalink_structure' ),
				'version'   => self::version(),
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update_settings( $input = null ) {
		$input = Support::arr( $input );
		$clean = array();
		foreach ( self::WRITABLE as $name ) {
			if ( ! array_key_exists( $name, $input ) ) {
				continue;
			}
			$value = $input[ $name ];
			switch ( $name ) {
				case 'posts_per_page':
					$value = max( 1, min( 100, (int) $value ) );
					break;
				case 'default_comment_status':
					$value = 'closed' === $value ? 'closed' : 'open';
					break;
				case 'timezone_string':
					$value = (string) $value;
					if ( '' !== $value && ! in_array( $value, timezone_identifiers_list(), true ) ) {
						return Support::error( 'bad_timezone', __( 'That is not a valid timezone name.', 'site-switchboard' ) );
					}
					break;
				default:
					$value = sanitize_text_field( (string) $value );
			}
			$clean[ $name ] = $value;
		}
		if ( ! $clean ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one setting to change.', 'site-switchboard' ) );
		}
		return ObjectLock::hold(
			array( ObjectLock::key( 'option', key( $clean ) ) ),
			static function () use ( $input, $clean ) {
				return self::save( $input, $clean );
			}
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @param array<string,mixed> $clean Setting name => checked value.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function save( array $input, array $clean ) {
		$conflict = Write::check_expected( $input, array( __CLASS__, 'version' ), array( __CLASS__, 'values' ) );
		if ( $conflict ) {
			return $conflict;
		}
		$denied = Write::guard( Registry::PREFIX . 'update-settings', $input, true );
		if ( $denied ) {
			return $denied;
		}
		$change_ids = array();
		foreach ( $clean as $name => $value ) {
			$changed = Write::change(
				Registry::PREFIX . 'update-settings',
				'option',
				$name,
				static function () use ( $name ) {
					return Journal::snapshot_option( $name );
				},
				static function () use ( $name, $value ) {
					update_option( $name, $value );
				}
			);
			if ( is_wp_error( $changed ) ) {
				$change_ids = array_filter( $change_ids );
				/* translators: %s: comma-separated change ids */
				$earlier = $change_ids ? ' ' . sprintf( __( 'The settings before it were saved: change %s.', 'site-switchboard' ), '#' . implode( ', #', $change_ids ) ) : '';
				return new \WP_Error( $changed->get_error_code(), $name . ': ' . $changed->get_error_message() . $earlier, $changed->get_error_data() );
			}
			$change_ids[] = $changed['change_id'];
		}
		return array_merge(
			self::values(),
			array(
				'change_ids'     => $change_ids,
				'changed_fields' => array_keys( $clean ),
				'version'        => self::version(),
			)
		);
	}

	public static function version(): string {
		return Write::hash( self::values() );
	}
}
