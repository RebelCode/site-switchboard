<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Cowboy MCP's `cowboy_mcp_settings` option and its audit log and
 * undo journal tables, never writing to them.
 *
 * The undo journal keeps a gzip-compressed copy of an object before a change
 * and only a hash of it afterwards, so imported changes are history only.
 */
final class CowboyMcp extends LegacySource {

	public const ID = 'cowboy-mcp';

	private const SETTINGS_OPTION = 'cowboy_mcp_settings';
	private const KEYS_OPTION     = 'cowboy_mcp_api_keys';
	private const CLIENTS_OPTION  = 'cowboy_mcp_oauth_clients';
	private const MAX_BEFORE      = 1048576;

	/** @var array<string,array{ability:string,group:?string,provisional:bool}>|null */
	private static ?array $map_cache = null;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Cowboy MCP';
	}

	public static function tool_map(): array {
		/**
		 * Filters the Cowboy MCP tool to ability map, for abilities added after
		 * this plugin shipped.
		 *
		 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_cowboy_mcp_tool_map', self::load_map( __DIR__ . '/../data/cowboy-mcp-tools.php', self::$map_cache ) );
	}

	protected function plugin_dir(): string {
		return 'cowboy-mcp/';
	}

	protected function option_markers(): array {
		return array( self::SETTINGS_OPTION, 'cowboy_mcp_db_version' );
	}

	protected function table_markers(): array {
		return array( 'cowboy_mcp_audit_log', 'cowboy_mcp_undo_journal' );
	}

	protected function normalize_tool( string $name ): string {
		return strtolower( trim( $name ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function settings(): ?array {
		$stored = $this->option( self::SETTINGS_OPTION );
		return is_array( $stored ) ? $stored : null;
	}

	protected function plan_settings(): array {
		$state    = $this->start_settings();
		$settings = $this->settings() ?? array();
		$left     = array();

		$rate = $settings['rate_limit'] ?? null;
		if ( is_numeric( $rate ) && (int) $rate >= 1 && (int) $rate <= 1000 ) {
			$this->add_setting( $state, __( 'Calls per minute', 'site-switchboard' ), 'calls_per_minute', (int) $rate, $state['current']['calls_per_minute'], (int) $rate );
		}

		if ( array_key_exists( 'safe_mode', $settings ) && ! self::truthy( $settings['safe_mode'] ) ) {
			$left[] = 'safe_mode';
		}
		if ( ! empty( $settings['power_mode'] ) ) {
			$left[] = 'power_mode';
		}
		if ( $this->keys_have_scopes() ) {
			$left[] = 'per-key tool scopes';
		}
		if ( array_key_exists( 'enabled', $settings ) && ! self::truthy( $settings['enabled'] ) ) {
			$state['notes'][] = __( 'Cowboy MCP\'s server was switched off. That is not carried over, so this plugin\'s server stays on.', 'site-switchboard' );
		}

		return $this->finish_settings( $state, $left );
	}

	private function keys_have_scopes(): bool {
		$keys = $this->option( self::KEYS_OPTION );
		if ( ! is_array( $keys ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( is_array( $key ) && ! empty( $key['scope'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<int,string>|null Tool names allowed, or null when every tool is.
	 */
	private function allowed_tools(): ?array {
		$settings = $this->settings();
		$allowed  = null === $settings ? 'all' : ( $settings['allowed_tools'] ?? 'all' );
		if ( ! is_array( $allowed ) || ! $allowed ) {
			return null;
		}
		return $this->tool_list( $allowed );
	}

	protected function tool_states( array $map ): array {
		$allowed = $this->allowed_tools();
		$states  = array();
		foreach ( array_keys( $map ) as $tool ) {
			$states[ $tool ] = null !== $allowed && ! in_array( $tool, $allowed, true );
		}
		return $states;
	}

	protected function tool_notes(): array {
		$settings = $this->settings();
		$notes    = array();
		if ( null !== $settings && is_array( $settings['allowed_tools'] ?? null ) && $this->allowed_tools() !== null ) {
			$notes[] = __( 'Cowboy MCP\'s tool allow-list is carried over: tools outside it are switched off here when they have an equivalent.', 'site-switchboard' );
		}
		if ( null !== $settings && array_key_exists( 'abilities_consume', $settings ) && self::truthy( $settings['abilities_consume'] ) ) {
			$notes[] = __( 'Cowboy MCP also used abilities from other plugins. This plugin only serves its own abilities, so those are not carried over.', 'site-switchboard' );
		}
		return $notes;
	}

	protected function history_notes(): array {
		return array(
			__( 'Imported entries keep their original time and show as imported. IP addresses and tool arguments that look like credentials are not copied. Cowboy MCP only logs calls when its request logging is on.', 'site-switchboard' ),
			__( 'Imported changes are history only. Cowboy MCP kept a copy of each object before it changed but not the result, so they cannot be undone from here.', 'site-switchboard' ),
		);
	}

	protected function streams(): array {
		return array(
			array(
				'kind'        => 'audit',
				'table'       => $this->table( 'cowboy_mcp_audit_log' ),
				'columns'     => 'id, `timestamp`, tool, args, result_status',
				'where'       => "event = 'tool_call'",
				'time'        => '`timestamp`',
				'local_time'  => false,
				'tool_column' => 'tool',
				'map'         => array( $this, 'map_call' ),
			),
			array(
				'kind'    => 'changes',
				'table'   => $this->table( 'cowboy_mcp_undo_journal' ),
				'columns' => 'id, `timestamp`, tool, action, object_type, object_id, object_label, IF(LENGTH(before_state) > ' . self::MAX_BEFORE . ', NULL, before_state) AS before_state, LENGTH(before_state) AS before_len, after_hash, status',
				'where'   => '1=1',
				'time'    => '`timestamp`',
				'map'     => array( $this, 'map_change' ),
			),
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function map_call( array $row ): array {
		$tool = $this->normalize_tool( (string) $row['tool'] );
		$data = array(
			'tool'      => $tool,
			'status'    => sanitize_key( (string) $row['result_status'] ),
			'source'    => self::ID,
			'source_id' => (int) $row['id'],
		);
		$ability = $this->ability_for( $tool );
		if ( '' !== $ability ) {
			$data['ability'] = $ability;
		}
		$arguments = Scrub::arguments( (string) $row['args'] );
		if ( '' !== $arguments ) {
			$data['arguments'] = $arguments;
		}
		return array(
			'session_id' => Importer::session_id( self::ID, 'a' . $row['id'] ),
			'source'     => self::ID,
			'user_id'    => 0,
			'data'       => $data,
			'created_at' => (string) $row['timestamp'],
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function map_change( array $row ): array {
		$before = null;
		if ( ! empty( $row['before_state'] ) ) {
			$json   = \RebelCode\SiteSwitchboard\Quiet::call( 'gzuncompress', (string) $row['before_state'], 4 * self::MAX_BEFORE ); // A damaged blob is treated as no copy.
			$before = false === $json ? null : json_decode( $json, true );
		} elseif ( (int) $row['before_len'] > 0 ) {
			$before = array(
				'truncated' => true,
				'size'      => (int) $row['before_len'],
			);
		}
		$after = array_filter(
			array(
				'after_hash' => (string) $row['after_hash'],
				'status'     => (string) $row['status'],
				'label'      => (string) $row['object_label'],
			),
			'strlen'
		);

		return array(
			'session_id'  => Importer::session_id( self::ID, 'c' . $row['id'] ),
			'source'      => self::ID,
			'user_id'     => 0,
			'ability'     => mb_substr( $this->normalize_tool( (string) $row['tool'] ), 0, 191 ),
			'object_type' => Importer::READ_ONLY,
			'object_id'   => mb_substr( $row['object_type'] . ':' . $row['object_id'], 0, 191 ),
			'before'      => $this->snapshot( $before ),
			'after'       => $this->snapshot( $after ),
			'created_at'  => (string) $row['timestamp'],
		);
	}

	protected function reconnect_clients(): array {
		$clients = $this->option( self::CLIENTS_OPTION );
		return array_slice( $this->names_in( $clients, 'client_name' ), 0, 50 );
	}

	protected function reconnect_keys(): array {
		return array_slice( $this->names_in( $this->option( self::KEYS_OPTION ), 'label' ), 0, 50 );
	}

	/**
	 * @param mixed $records
	 * @return array<int,string>
	 */
	private function names_in( $records, string $field ): array {
		if ( ! is_array( $records ) ) {
			return array();
		}
		$names = array();
		foreach ( $records as $record ) {
			if ( is_array( $record ) && isset( $record[ $field ] ) ) {
				$names[] = $record[ $field ];
			}
		}
		return $this->clean_names( $names );
	}
}
