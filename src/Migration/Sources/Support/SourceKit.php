<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources\Support;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Release;
use RebelCode\SiteSwitchboard\Migration\Report;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shared plan and run steps for sources that keep a tool allowlist or
 * switches, a few settings and an audit or change table.
 *
 * The using class defines the constants ID, PLUGIN_DIR, OPTION_PREFIXES
 * (array), TABLE_PREFIX and MAP_FILE.
 */
trait SourceKit {

	/**
	 * Settings worth carrying over.
	 *
	 * @return array<int,array{key:string,label:string,value:mixed}>
	 */
	abstract protected function settings_candidates(): array;

	/**
	 * @return array<int,string>
	 */
	abstract protected function settings_notes(): array;

	/**
	 * Normalized source tool name => true when the source has it switched off.
	 * Tools the source says nothing about are left out.
	 *
	 * @return array<string,bool>
	 */
	abstract protected function tool_states(): array;

	/**
	 * Tables to import. Each is array{key:string,kind:string,suffix:string,columns:string,where:string,time_col:string,time_int:bool,tool_col:string,mapper:string}.
	 * Kind is `audit` or `change`; the key is `activity` or `changes`.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	abstract protected function history_defs(): array;

	/**
	 * @return array<int,string>
	 */
	abstract protected function reconnect_clients(): array;

	/**
	 * @return array<int,string>
	 */
	abstract protected function plan_notes(): array;

	abstract public static function normalize_tool( string $name ): string;

	/**
	 * For sources that also expose other plugins' abilities.
	 *
	 * @return array{bridge:?bool,disable:array<int,string>,notes:array<int,string>,allow?:array<int,string>}|null
	 */
	protected function bridge_plan(): ?array {
		return null;
	}

	/**
	 * @return array<int,string>
	 */
	protected function tool_notes(): array {
		return array();
	}

	/**
	 * @return array<int,string>
	 */
	protected function reconnect_keys(): array {
		return array();
	}

	public function id(): string {
		return self::ID;
	}

	public function is_active(): bool {
		return '' !== $this->plugin_file();
	}

	public function plugin_file(): string {
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( is_string( $file ) && 0 === strpos( $file, self::PLUGIN_DIR ) ) {
				return $file;
			}
		}
		return '';
	}

	public function detect(): bool {
		global $wpdb;
		if ( $this->is_active() || is_dir( WP_PLUGIN_DIR . '/' . untrailingslashit( self::PLUGIN_DIR ) ) ) {
			return true;
		}
		foreach ( self::OPTION_PREFIXES as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$option = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( $prefix ) . '%' ) );
			if ( null !== $option ) {
				return true;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . self::TABLE_PREFIX ) . '%' ) );
	}

	/**
	 * Source tool name => array{ability:string,group:?string,provisional:bool}.
	 *
	 * @return array<string,array{ability:string,group:?string,provisional:bool}>
	 */
	public static function tool_map(): array {
		static $map = null;
		if ( null === $map ) {
			$map = (array) require __DIR__ . '/../../data/' . self::MAP_FILE;
		}
		/**
		 * Filters this source's tool to ability map, for abilities added after
		 * this plugin shipped. The filter name is `site_switchboard_migration_` plus the
		 * source id with dashes as underscores, plus `_tool_map`.
		 *
		 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_' . str_replace( '-', '_', self::ID ) . '_tool_map', $map );
	}

	public function plan(): Plan {
		$plan = new Plan( self::ID );

		$settings = $this->plan_settings();
		$tools    = $this->plan_tools();

		$plan->data = array(
			'settings'  => $settings['values'],
			'disable'   => $tools['disable'],
			'bridge'    => $tools['bridge'],
			'allow'     => $tools['allow'],
			'release'   => $tools['release'],
			'retention' => $settings['values']['audit_retention_days'] ?? (int) Settings::get( 'audit_retention_days' ),
		);

		$plan->add_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), $settings['counts'], $settings['items'], $settings['notes'] );
		$plan->add_section( Plan::SECTION_TOOLS, __( 'Tool switches', 'site-switchboard' ), $tools['counts'], $tools['items'], $tools['notes'] );

		$history = $this->plan_history( (int) $plan->data['retention'] );
		$plan->add_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), $history['counts'], array(), $history['notes'] );

		$plan->unmapped  = $this->unmapped_tools();
		$plan->reconnect = array(
			'clients' => $this->reconnect_clients(),
			'keys'    => $this->reconnect_keys(),
		);
		$plan->notes     = $this->plan_notes();

		return $plan;
	}

	public function run( Plan $plan, array $options = array() ): Report {
		$report          = new Report( self::ID );
		$report->dry_run = ! empty( $options['dry_run'] );
		$only            = isset( $options['only'] ) && is_array( $options['only'] ) && $options['only'] ? array_map( 'strval', $options['only'] ) : $plan->section_ids();

		if ( in_array( Plan::SECTION_SETTINGS, $only, true ) ) {
			$this->run_settings( $plan, $report );
		}
		if ( in_array( Plan::SECTION_TOOLS, $only, true ) ) {
			$this->run_tools( $plan, $report );
		}
		if ( in_array( Plan::SECTION_HISTORY, $only, true ) ) {
			$this->run_history( $plan, $report, $options );
		}

		$report->reconnect   = $plan->reconnect;
		$report->unmapped    = $plan->unmapped;
		$report->finished_at = time();

		if ( ! $report->dry_run ) {
			$this->record_run( $report );
		}
		return $report;
	}

	/**
	 * @return mixed Null when the option is not stored.
	 */
	protected function option( string $name ) {
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		return $value === $missing ? null : $value;
	}

	/**
	 * @param mixed $value
	 */
	protected static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	/**
	 * @param mixed $value
	 * @return array<int,string>
	 */
	protected static function string_list( $value ): array {
		return is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) ) ) : array();
	}

	protected function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_PREFIX . $suffix;
	}

	protected function table_exists( string $suffix ): bool {
		global $wpdb;
		$table = $this->table( $suffix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * @param array<int,mixed> $names
	 * @return array<int,string>
	 */
	protected function clean_names( array $names ): array {
		$clean = array();
		foreach ( $names as $name ) {
			$name = trim( sanitize_text_field( (string) $name ) );
			if ( '' !== $name && ! Scrub::looks_secret( $name ) ) {
				$clean[] = mb_substr( $name, 0, 80 );
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Names, never ids, of OAuth clients that are enabled and hold a live token.
	 * The conditions are constants of the source class, with `c.` for the
	 * client row and `t.` for the token row.
	 *
	 * @return array<int,string>
	 */
	protected function connected_client_names( string $clients, string $client_cond, string $tokens, string $token_cond ): array {
		global $wpdb;
		if ( ! $this->table_exists( $clients ) || ! $this->table_exists( $tokens ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the conditions are constants of the source class.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT c.client_name FROM %i c INNER JOIN %i t ON t.client_id = c.client_id WHERE {$client_cond} AND {$token_cond} ORDER BY c.client_name LIMIT 50", $this->table( $clients ), $this->table( $tokens ) ) );
		return $this->clean_names( (array) $names );
	}

	/**
	 * A tool call row for the audit table. The caller passes only fields that
	 * have already been through Scrub.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	protected function audit_item( string $ref, int $row_id, int $user_id, int $timestamp, array $data ): array {
		$data['source']    = self::ID;
		$data['source_id'] = $row_id;
		return array(
			'session_id' => Importer::session_id( self::ID, $ref ),
			'source'     => self::ID,
			'user_id'    => $user_id,
			'data'       => $data,
			'created_at' => gmdate( 'Y-m-d H:i:s', $timestamp ),
			'timestamp'  => $timestamp,
		);
	}

	/**
	 * @param mixed $raw
	 */
	protected function snapshot( $raw ): string {
		if ( null === $raw || '' === $raw ) {
			return 'null';
		}
		$decoded = json_decode( (string) $raw, true );
		$clean   = Scrub::value( null === $decoded && 'null' !== trim( (string) $raw ) ? (string) $raw : $decoded, 2000 );
		$encoded = (string) wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( mb_strlen( $encoded ) > 20000 ) {
			return (string) wp_json_encode(
				array(
					'truncated' => true,
					'preview'   => mb_substr( $encoded, 0, 2000 ),
				)
			);
		}
		return $encoded;
	}

	private static function on_off( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? __( 'on', 'site-switchboard' ) : __( 'off', 'site-switchboard' );
		}
		return (string) $value;
	}

	/**
	 * @return array{values:array<string,mixed>,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_settings(): array {
		$current = Settings::all();
		$values  = array();
		$items   = array();
		$same    = 0;

		foreach ( $this->settings_candidates() as $candidate ) {
			$key     = $candidate['key'];
			$new     = $candidate['value'];
			$changed = $current[ $key ] !== $new;
			if ( $changed ) {
				$values[ $key ] = $new;
			} else {
				++$same;
			}
			$items[] = array(
				'label' => $candidate['label'],
				'from'  => self::on_off( $current[ $key ] ),
				'to'    => self::on_off( $new ),
				'state' => $changed ? 'change' : 'same',
			);
		}

		return array(
			'values' => $values,
			'counts' => array(
				'to_change' => count( $values ),
				'unchanged' => $same,
			),
			'items'  => $items,
			'notes'  => $this->settings_notes(),
		);
	}

	/**
	 * @return array{disable:array<int,string>,bridge:?bool,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_tools(): array {
		$map    = self::tool_map();
		$states = $this->tool_states();

		$per_ability = array();
		foreach ( $map as $tool => $entry ) {
			if ( ! array_key_exists( $tool, $states ) ) {
				continue;
			}
			$per_ability[ $entry['ability'] ]['tools'][ $tool ] = (bool) $states[ $tool ];
			$per_ability[ $entry['ability'] ]['provisional']    = $entry['provisional'];
		}

		$current_off = (array) Settings::get( 'disabled_abilities' );
		$disable     = array();
		$items       = array();
		$already     = 0;
		$add         = static function ( string $name, string $label ) use ( &$disable, &$items, &$already, $current_off ): void {
			$disable[] = $name;
			$was_off   = in_array( $name, $current_off, true );
			$already  += $was_off ? 1 : 0;
			$items[]   = array(
				'label' => $label,
				'from'  => $was_off ? __( 'off', 'site-switchboard' ) : __( 'on', 'site-switchboard' ),
				'to'    => __( 'off', 'site-switchboard' ),
				'state' => $was_off ? 'same' : 'change',
			);
		};

		foreach ( $per_ability as $ability => $info ) {
			if ( in_array( false, $info['tools'], true ) ) {
				continue;
			}
			$add( $ability, $ability . ( $info['provisional'] ? ' ' . __( '(name provisional)', 'site-switchboard' ) : '' ) );
		}

		$notes  = $this->tool_notes();
		$bridge = null;
		$allow  = array();
		$other  = $this->bridge_plan();
		if ( null !== $other ) {
			$bridge = $other['bridge'];
			$allow  = $other['allow'] ?? array();
			foreach ( $other['disable'] as $name ) {
				$add( $name, $name );
			}
			$notes   = array_merge( $notes, $other['notes'] );
			$items[] = array(
				'label' => __( 'Abilities from other plugins', 'site-switchboard' ),
				'from'  => Settings::get( 'bridge_public_abilities' ) ? __( 'on', 'site-switchboard' ) : __( 'off', 'site-switchboard' ),
				'to'    => $bridge ? __( 'on, allowed ones only', 'site-switchboard' ) : __( 'off', 'site-switchboard' ),
				'state' => (bool) Settings::get( 'bridge_public_abilities' ) === $bridge ? 'same' : 'change',
			);
		}
		$release = Release::held( $allow );
		$lines   = Release::plan_lines( $release );
		$items   = array_merge( $items, $lines['items'] );
		$notes   = array_merge( $notes, $lines['notes'] );

		return array(
			'disable' => array_values( array_unique( $disable ) ),
			'bridge'  => $bridge,
			'allow'   => $allow,
			'release' => $release,
			'counts'  => array(
				'to_switch_off' => count( $disable ) - $already,
				'already_off'   => $already,
			),
			'items'   => $items,
			'notes'   => $notes,
		);
	}

	/**
	 * @return array{counts:array<string,int>,notes:array<int,string>}
	 */
	private function plan_history( int $retention_days ): array {
		global $wpdb;
		$cutoff = $retention_days > 0 ? time() - $retention_days * DAY_IN_SECONDS : 0;
		$counts = array();
		$found  = false;

		foreach ( $this->history_defs() as $def ) {
			$key = $def['key'];

			$counts[ $key . '_total' ]     = 0;
			$counts[ $key . '_to_import' ] = 0;
			if ( 'audit' === $def['kind'] ) {
				$counts[ $key . '_too_old' ] = 0;
			}
			if ( ! $this->table_exists( $def['suffix'] ) ) {
				continue;
			}
			$found = true;
			$table = $this->table( $def['suffix'] );
			$last  = (int) State::value( self::ID, $key . '_last_id', 0 );
			$where = '' === $def['where'] ? '' : ' AND ' . $def['where'];

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the extra condition and column names are constants of the source class.
			$counts[ $key . '_total' ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE 1=1{$where}", $table ) );
			$remaining                 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id > %d{$where}", $table, $last ) );
			$old                       = 0;
			if ( $cutoff > 0 && 'audit' === $def['kind'] ) {
				$placeholder = $def['time_int'] ? '%d' : '%s';
				$limit       = $def['time_int'] ? $cutoff : gmdate( 'Y-m-d H:i:s', $cutoff );
				$old         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id > %d AND %i < {$placeholder}{$where}", $table, $last, $def['time_col'], $limit ) );
			}
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

			if ( 'audit' === $def['kind'] ) {
				$counts[ $key . '_too_old' ] = $old;
			}
			$counts[ $key . '_to_import' ] = max( 0, $remaining - $old );
		}

		$notes = array();
		if ( $found ) {
			$notes[] = __( 'Imported entries keep their original time and show as imported. IP addresses and tool arguments that look like credentials are not copied.', 'site-switchboard' );
		} else {
			$notes[] = __( 'No history tables from this plugin were found.', 'site-switchboard' );
		}
		return array(
			'counts' => $counts,
			'notes'  => $notes,
		);
	}

	/**
	 * Tools seen in the history that have no ability here, with how often.
	 *
	 * @return array<string,int>
	 */
	private function unmapped_tools(): array {
		global $wpdb;
		$map  = self::tool_map();
		$seen = array();
		foreach ( $this->history_defs() as $def ) {
			if ( empty( $def['tool_col'] ) || ! $this->table_exists( $def['suffix'] ) ) {
				continue;
			}
			$where = '' === $def['where'] ? '' : ' WHERE ' . $def['where'];
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the column and condition are constants of the source class.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$def['tool_col']} AS tool_name, COUNT(*) AS calls FROM %i{$where} GROUP BY {$def['tool_col']} ORDER BY calls DESC LIMIT 300", $this->table( $def['suffix'] ) ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$tool = static::normalize_tool( (string) $row['tool_name'] );
				if ( '' !== $tool && ! isset( $map[ $tool ] ) ) {
					$seen[ $tool ] = ( $seen[ $tool ] ?? 0 ) + (int) $row['calls'];
				}
			}
		}
		arsort( $seen );
		return $seen;
	}

	private function run_settings( Plan $plan, Report $report ): void {
		$values  = (array) $plan->data['settings'];
		$section = $plan->sections[ Plan::SECTION_SETTINGS ] ?? array();
		$same    = (int) ( $section['counts']['unchanged'] ?? 0 );

		if ( $values && ! $report->dry_run ) {
			Settings::update( $values );
		}
		$report->set_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), count( $values ), $same, true );
	}

	private function run_tools( Plan $plan, Report $report ): void {
		$disable = (array) $plan->data['disable'];
		$bridge  = $plan->data['bridge'];
		$current = (array) Settings::get( 'disabled_abilities' );
		$added   = array_values( array_diff( $disable, $current ) );

		$changed = count( $added );
		if ( null !== $bridge && (bool) Settings::get( 'bridge_public_abilities' ) !== $bridge ) {
			++$changed;
		}

		if ( ! $report->dry_run && ( $added || null !== $bridge ) ) {
			$values = array( 'disabled_abilities' => array_merge( $current, $added ) );
			if ( null !== $bridge ) {
				$values['bridge_public_abilities'] = $bridge;
			}
			Settings::update( $values );
		}

		$notes = array();
		if ( ! $report->dry_run && ! empty( $plan->data['allow'] ) ) {
			$released = Release::allowed( (array) $plan->data['allow'] );
			if ( $released ) {
				$changed += count( $released );
				/* translators: %s: comma-separated ability names */
				$notes[] = sprintf( __( 'Released from the Schema Gate hold because they were on the source\'s allowlist: %s.', 'site-switchboard' ), implode( ', ', $released ) );
			}
		}
		$report->set_section( Plan::SECTION_TOOLS, __( 'Tool switches', 'site-switchboard' ), $changed, count( $disable ) - count( $added ), true, $notes );
	}

	/**
	 * @param array<string,mixed> $options
	 */
	private function run_history( Plan $plan, Report $report, array $options ): void {
		$section = $plan->sections[ Plan::SECTION_HISTORY ] ?? array();
		$counts  = (array) ( $section['counts'] ?? array() );
		$notes   = array();

		if ( $report->dry_run ) {
			$report->set_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), (int) ( $counts['activity_to_import'] ?? 0 ) + (int) ( $counts['changes_to_import'] ?? 0 ), (int) ( $counts['activity_too_old'] ?? 0 ), false, $notes );
			return;
		}

		$batch     = max( 10, min( 1000, (int) ( $options['batch_size'] ?? 200 ) ) );
		$limit     = (int) ( $options['time_limit'] ?? 0 );
		$deadline  = $limit > 0 ? time() + $limit : 0;
		$retention = (int) Settings::get( 'audit_retention_days' );
		$cutoff    = $retention > 0 ? time() - $retention * DAY_IN_SECONDS : 0;

		$imported = 0;
		$skipped  = 0;
		$complete = true;

		foreach ( $this->history_defs() as $def ) {
			if ( $deadline && time() >= $deadline ) {
				$complete = false;
				break;
			}
			$result    = $this->import_table( $def, $batch, $deadline, $cutoff );
			$imported += $result['imported'];
			$skipped  += $result['skipped'];
			$complete  = $complete && $result['complete'];
		}

		if ( ! $complete ) {
			$notes[] = __( 'Stopped at the time limit. Run it again to continue where it left off.', 'site-switchboard' );
		}
		$report->set_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), $imported, $skipped, $complete, $notes );
	}

	/**
	 * @param array<string,mixed> $def
	 * @return array{imported:int,skipped:int,complete:bool}
	 */
	private function import_table( array $def, int $batch, int $deadline, int $cutoff ): array {
		global $wpdb;
		$result = array(
			'imported' => 0,
			'skipped'  => 0,
			'complete' => true,
		);
		if ( ! $this->table_exists( $def['suffix'] ) ) {
			return $result;
		}
		$table  = $this->table( $def['suffix'] );
		$state  = $def['key'] . '_last_id';
		$last   = (int) State::value( self::ID, $state, 0 );
		$where  = '' === $def['where'] ? '' : ' AND ' . $def['where'];
		$audit  = 'audit' === $def['kind'];
		$mapper = $def['mapper'];

		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the column list names the fields to copy, so IP addresses and user names are never read. Columns and condition are constants of the source class.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$def['columns']} FROM %i WHERE id > %d{$where} ORDER BY id ASC LIMIT %d", $table, $last, $batch ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}

			$mapped   = array();
			$sessions = array();
			foreach ( $rows as $row ) {
				$item                       = $this->$mapper( $row );
				$mapped[ (int) $row['id'] ] = $item;
				if ( null !== $item ) {
					$sessions[] = $item['session_id'];
				}
			}
			$sessions = array_values( array_unique( $sessions ) );
			$existing = $audit ? Importer::existing_audit_sessions( $sessions ) : Importer::existing_changes( $sessions );

			foreach ( $rows as $row ) {
				$item = $mapped[ (int) $row['id'] ];
				$last = max( $last, (int) $row['id'] );
				if ( null === $item ) {
					++$result['skipped'];
				} elseif ( $audit ) {
					$seen = isset( $existing[ $item['session_id'] ] ) || ( $cutoff > 0 && (int) $item['timestamp'] < $cutoff );
					if ( ! $seen && Importer::insert_audit( $item ) ) {
						++$result['imported'];
						$existing[ $item['session_id'] ] = true;
					} else {
						++$result['skipped'];
					}
				} else {
					$key = Importer::change_key( $item );
					if ( ! isset( $existing[ $key ] ) && Importer::insert_change( $item ) ) {
						++$result['imported'];
						$existing[ $key ] = true;
					} else {
						++$result['skipped'];
					}
				}
			}
			State::update( self::ID, array( $state => $last ) );

			if ( count( $rows ) < $batch ) {
				break;
			}
			if ( $deadline && time() >= $deadline ) {
				$result['complete'] = false;
				break;
			}
		}
		return $result;
	}

	private function record_run( Report $report ): void {
		$state = array(
			'last_report' => $report->to_array(),
			'last_run_at' => $report->finished_at,
		);
		if ( $report->complete() && count( $report->sections ) === 3 ) {
			$state['completed_at'] = $report->finished_at;
		}
		State::update( self::ID, $state );

		Audit::log(
			'migration_run',
			array(
				'source'   => self::ID,
				'sections' => array_map(
					static function ( array $section ): int {
						return $section['imported'];
					},
					$report->sections
				),
				'complete' => $report->complete(),
			)
		);
	}
}
