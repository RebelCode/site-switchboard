<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Abilities\Registry as Abilities;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\Sources\Support\SourceKit;
use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Agent Abilities for MCP (never writes to it): its safety settings,
 * the abilities it has switched on and its activity log.
 *
 * Options and tables are prefixed `aafm_`; abilities are named `aafm/<name>`.
 */
final class AgentAbilitiesForMcp implements Source {

	use SourceKit;

	public const ID = 'agent-abilities-for-mcp';

	private const PLUGIN_DIR      = 'agent-abilities-for-mcp/';
	private const OPTION_PREFIXES = array( 'aafm_' );
	private const TABLE_PREFIX    = 'aafm_';
	private const MAP_FILE        = 'agent-abilities-for-mcp-tools.php';
	private const ABILITY_PREFIX  = 'aafm/';
	private const NOT_CARRIED     = array(
		'aafm_ip_allowlist',
		'aafm_force_draft',
		'aafm_allowed_post_types',
		'aafm_ability_allowlist_overrides',
		'aafm_allowed_meta_keys',
		'aafm_denied_meta_keys',
		'aafm_allowed_user_meta_keys',
		'aafm_allowed_term_meta_keys',
		'aafm_allowed_site_settings',
	);

	public function label(): string {
		return 'Agent Abilities for MCP';
	}

	public static function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return 0 === strpos( $name, self::ABILITY_PREFIX ) ? substr( $name, strlen( self::ABILITY_PREFIX ) ) : $name;
	}

	protected function settings_candidates(): array {
		$candidates = array();

		if ( self::truthy( $this->option( 'aafm_pause_all' ) ) ) {
			$candidates[] = array(
				'key'   => 'kill_switch',
				'label' => __( 'Kill switch', 'site-switchboard' ),
				'value' => true,
			);
		}
		if ( self::truthy( $this->option( 'aafm_read_only_mode' ) ) ) {
			$candidates[] = array(
				'key'   => 'read_only_mode',
				'label' => __( 'Read-only mode', 'site-switchboard' ),
				'value' => true,
			);
		}

		$rate = $this->option( 'aafm_rate_limit_per_min' );
		if ( is_numeric( $rate ) && (int) $rate >= 1 && (int) $rate <= 1000 ) {
			$candidates[] = array(
				'key'   => 'calls_per_minute',
				'label' => __( 'Calls per minute', 'site-switchboard' ),
				'value' => (int) $rate,
			);
		}

		$retention = $this->option( 'aafm_log_retention_days' );
		if ( is_numeric( $retention ) && (int) $retention >= 1 && (int) $retention <= 365 ) {
			$candidates[] = array(
				'key'   => 'audit_retention_days',
				'label' => __( 'Audit log retention (days)', 'site-switchboard' ),
				'value' => (int) $retention,
			);
		}
		return $candidates;
	}

	protected function settings_notes(): array {
		$left = array();
		foreach ( self::NOT_CARRIED as $name ) {
			$value = $this->option( $name );
			if ( null !== $value && '' !== $value && array() !== $value && ! in_array( $value, array( false, 0, '0', 'false' ), true ) ) {
				$left[] = substr( $name, 5 );
			}
		}
		if ( ! $left ) {
			return array();
		}
		/* translators: %s: comma-separated list of setting names */
		return array( sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) ) );
	}

	/**
	 * An ability is off when it is missing from the plugin's enabled list
	 * (only read when that list has entries) or sits in its omitted list.
	 */
	protected function tool_states(): array {
		$enabled = array_map( array( __CLASS__, 'normalize_tool' ), self::string_list( $this->option( 'aafm_enabled_abilities' ) ) );
		$omitted = array_map( array( __CLASS__, 'normalize_tool' ), self::string_list( $this->option( 'aafm_omitted_abilities' ) ) );

		$states = array();
		foreach ( array_keys( self::tool_map() ) as $tool ) {
			$off = in_array( $tool, $omitted, true );
			if ( $enabled ) {
				$off = $off || ! in_array( $tool, $enabled, true );
			} elseif ( ! $off ) {
				continue;
			}
			$states[ $tool ] = $off;
		}
		return $states;
	}

	protected function tool_notes(): array {
		if ( ! self::string_list( $this->option( 'aafm_enabled_abilities' ) ) ) {
			return array( __( 'Agent Abilities for MCP has no abilities switched on, so none are switched off here.', 'site-switchboard' ) );
		}
		return array();
	}

	/**
	 * @return array{bridge:?bool,disable:array<int,string>,notes:array<int,string>}|null
	 */
	protected function bridge_plan(): ?array {
		$allow = $this->option( 'aafm_enabled_bridged_abilities' );
		if ( null === $allow ) {
			return null;
		}
		$allowed = self::string_list( $allow );
		if ( ! $allowed ) {
			return array(
				'bridge'  => false,
				'disable' => array(),
				'notes'   => array( __( 'Agent Abilities for MCP exposed no abilities from other plugins, so bridging them is switched off here.', 'site-switchboard' ) ),
			);
		}

		$notes     = array();
		$disable   = array();
		$seen      = array();
		$unbridged = array();
		if ( function_exists( 'wp_get_abilities' ) ) {
			foreach ( wp_get_abilities() as $ability ) {
				$name = $ability->get_name();
				if ( 0 === strpos( $name, Abilities::PREFIX ) ) {
					continue;
				}
				if ( in_array( $name, $allowed, true ) ) {
					$seen[ $name ] = true;
					if ( ! Server::is_bridgeable( $ability ) ) {
						$unbridged[] = $name;
					}
				} elseif ( Server::is_bridgeable( $ability ) ) {
					$disable[] = $name;
				}
			}
		}
		$missing = array_values( array_diff( $allowed, array_keys( $seen ) ) );
		if ( $missing ) {
			/* translators: %d: number of abilities */
			$notes[] = sprintf( _n( '%d allowed ability is not registered right now. Abilities other plugins add later are bridged unless you switch them off under Tools.', '%d allowed abilities are not registered right now. Abilities other plugins add later are bridged unless you switch them off under Tools.', count( $missing ), 'site-switchboard' ), count( $missing ) );
		}
		if ( $unbridged ) {
			/* translators: %s: comma-separated ability names */
			$notes[] = sprintf( __( 'Not offered to MCP clients by their own plugin, so they stay unavailable: %s.', 'site-switchboard' ), implode( ', ', $unbridged ) );
		}
		return array(
			'bridge'  => true,
			'disable' => $disable,
			'notes'   => $notes,
			'allow'   => $allowed,
		);
	}

	protected function history_defs(): array {
		return array(
			array(
				'key'      => 'activity',
				'kind'     => 'audit',
				'suffix'   => 'activity_log',
				'columns'  => 'id, ability, principal_user_id, status, arg_keys, result_count, detail, duration_ms, created_at',
				'where'    => "event_type = 'ability_call' AND LEFT(ability, 6) <> 'oauth:'",
				'time_col' => 'created_at',
				'time_int' => false,
				'tool_col' => 'ability',
				'mapper'   => 'audit_row',
			),
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function audit_row( array $row ): array {
		$data = array(
			'tool'   => self::normalize_tool( (string) $row['ability'] ),
			'status' => sanitize_key( (string) $row['status'] ),
		);
		if ( null !== $row['duration_ms'] ) {
			$data['duration_ms'] = (int) $row['duration_ms'];
		}
		if ( null !== $row['result_count'] ) {
			$data['result_count'] = (int) $row['result_count'];
		}
		if ( ! empty( $row['arg_keys'] ) ) {
			$data['argument_keys'] = Scrub::text( (string) $row['arg_keys'], 500 );
		}
		if ( ! empty( $row['detail'] ) ) {
			$data['detail'] = Scrub::text( (string) $row['detail'] );
		}
		$time = strtotime( (string) $row['created_at'] . ' UTC' );
		return $this->audit_item( 'a' . $row['id'], (int) $row['id'], (int) $row['principal_user_id'], false === $time ? 0 : $time, $data );
	}

	protected function reconnect_clients(): array {
		return $this->connected_client_names( 'oauth_clients', 'c.is_active = 1', 'oauth_access_tokens', 't.is_active = 1' );
	}

	protected function plan_notes(): array {
		return array(
			__( 'OAuth clients and grants are never copied. They were issued by Agent Abilities for MCP, so each client connects again here. Application passwords on its agent user stay as they are until you revoke them from that user\'s profile.', 'site-switchboard' ),
		);
	}
}
