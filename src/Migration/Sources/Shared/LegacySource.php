<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources\Shared;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Report;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Plumbing shared by the sources that read another plugin's options and
 * tables: detection, the tool switch aggregation, resumable history import
 * and the report. A source supplies what is specific to its plugin.
 *
 * A history stream is array{kind:string,table:string,columns:string,where:string,time:string,local_time:bool,map:callable,tool_column?:string,tool_value?:callable}
 * where `kind` is `audit` or `changes` and `map` turns a source row into the
 * row for Importer::insert_audit() / insert_change(), or null to skip it.
 */
abstract class LegacySource implements Source {

	private const DEFAULT_BATCH = 200;
	private const MAX_BATCH     = 1000;

	/**
	 * @return array<string,array{ability:string,group:?string,provisional:bool}>
	 */
	abstract public static function tool_map(): array;

	abstract protected function plugin_dir(): string;

	/**
	 * @return array<int,string> Option names that only this plugin creates.
	 */
	abstract protected function option_markers(): array;

	/**
	 * @return array<int,string> Table names without the site prefix.
	 */
	abstract protected function table_markers(): array;

	abstract protected function normalize_tool( string $name ): string;

	/**
	 * @return array{values:array<string,mixed>,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	abstract protected function plan_settings(): array;

	/**
	 * Whether the source has each of its tools switched off, for every tool in the map.
	 *
	 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
	 * @return array<string,bool>
	 */
	abstract protected function tool_states( array $map ): array;

	/**
	 * @return array<int,array<string,mixed>>
	 */
	abstract protected function streams(): array;

	/**
	 * @return array<int,string>
	 */
	abstract protected function reconnect_clients(): array;

	/**
	 * @return array<int,string>
	 */
	abstract protected function reconnect_keys(): array;

	/**
	 * Abilities from other plugins to switch off on top of the mapped ones.
	 *
	 * @return array<int,string>
	 */
	protected function extra_disable(): array {
		return array();
	}

	protected function bridge_setting(): ?bool {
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
	protected function history_notes(): array {
		return array(
			__( 'Imported entries keep their original time and show as imported. IP addresses and tool arguments that look like credentials are not copied.', 'site-switchboard' ),
		);
	}

	/**
	 * @param array<string,array{ability:string,group:?string,provisional:bool}> $cache
	 * @return array<string,array{ability:string,group:?string,provisional:bool}>
	 */
	protected static function load_map( string $file, ?array &$cache ): array {
		if ( null === $cache ) {
			$raw   = (array) require $file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- bundled map under src/Migration/data/.
			$cache = array();
			foreach ( $raw as $tool => $entry ) {
				$cache[ $tool ] = array(
					'ability'     => 'site-switchboard/' . $entry[0],
					'group'       => $entry[1] ?? null,
					'provisional' => ! empty( $entry[2] ),
				);
			}
		}
		return $cache;
	}

	public function is_active(): bool {
		return '' !== $this->plugin_file();
	}

	public function plugin_file(): string {
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( is_string( $file ) && 0 === strpos( $file, $this->plugin_dir() ) ) {
				return $file;
			}
		}
		return '';
	}

	public function detect(): bool {
		global $wpdb;
		if ( $this->is_active() || is_dir( WP_PLUGIN_DIR . '/' . untrailingslashit( $this->plugin_dir() ) ) ) {
			return true;
		}
		foreach ( $this->option_markers() as $name ) {
			if ( null !== $this->option( $name ) ) {
				return true;
			}
		}
		foreach ( $this->table_markers() as $suffix ) {
			if ( $this->table_exists( $wpdb->prefix . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	public function plan(): Plan {
		$plan = new Plan( $this->id() );

		$settings = $this->plan_settings();
		$tools    = $this->plan_tools();

		$plan->data = array(
			'settings'  => $settings['values'],
			'disable'   => $tools['disable'],
			'bridge'    => $tools['bridge'],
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
		$plan->notes     = array(
			/* translators: %s: plugin name */
			sprintf( __( 'OAuth clients, access tokens and API keys are never copied. They were issued by %s, so each client connects again here.', 'site-switchboard' ), $this->label() ),
		);

		return $plan;
	}

	public function run( Plan $plan, array $options = array() ): Report {
		$report          = new Report( $this->id() );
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

	/**
	 * @param mixed $value
	 * @return array<int,string>
	 */
	protected function tool_list( $value ): array {
		return array_values( array_unique( array_map( array( $this, 'normalize_tool' ), self::string_list( $value ) ) ) );
	}

	protected function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	protected function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . $suffix;
	}

	/**
	 * @param array<int,mixed> $names
	 * @return array<int,string>
	 */
	protected function clean_names( array $names ): array {
		$clean = array();
		foreach ( $names as $name ) {
			$name = trim( sanitize_text_field( is_scalar( $name ) ? (string) $name : '' ) );
			if ( '' !== $name && ! Scrub::looks_secret( $name ) ) {
				$clean[] = mb_substr( $name, 0, 80 );
			}
		}
		$clean = array_values( array_unique( $clean ) );
		sort( $clean, SORT_NATURAL | SORT_FLAG_CASE );
		return $clean;
	}

	/**
	 * @param mixed $value
	 */
	protected static function onoff( $value ): string {
		return $value ? __( 'on', 'site-switchboard' ) : __( 'off', 'site-switchboard' );
	}

	/**
	 * @return array{values:array<string,mixed>,items:array<int,array<string,string>>,notes:array<int,string>,same:int,current:array<string,mixed>}
	 */
	protected function start_settings(): array {
		return array(
			'values'  => array(),
			'items'   => array(),
			'notes'   => array(),
			'same'    => 0,
			'current' => Settings::all(),
		);
	}

	/**
	 * @param array<string,mixed> $state
	 * @param mixed               $new
	 * @param mixed               $shown_from
	 * @param mixed               $shown_to
	 */
	protected function add_setting( array &$state, string $label, string $key, $new, $shown_from, $shown_to ): void {
		$changed = $state['current'][ $key ] !== $new;
		if ( $changed ) {
			$state['values'][ $key ] = $new;
		} else {
			++$state['same'];
		}
		$state['items'][] = array(
			'label' => $label,
			'from'  => (string) $shown_from,
			'to'    => (string) $shown_to,
			'state' => $changed ? 'change' : 'same',
		);
	}

	/**
	 * @param array<string,mixed> $state
	 * @param array<int,string>   $left   Names of source settings with no target here.
	 * @return array{values:array<string,mixed>,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	protected function finish_settings( array $state, array $left = array() ): array {
		$notes = $state['notes'];
		if ( $left ) {
			/* translators: %s: comma-separated list of setting names */
			$notes[] = sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) );
		}
		return array(
			'values' => $state['values'],
			'counts' => array(
				'to_change' => count( $state['values'] ),
				'unchanged' => $state['same'],
			),
			'items'  => $state['items'],
			'notes'  => $notes,
		);
	}

	/**
	 * @return array{disable:array<int,string>,bridge:?bool,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_tools(): array {
		$map    = static::tool_map();
		$states = $this->tool_states( $map );

		$per_ability = array();
		foreach ( $map as $tool => $entry ) {
			$per_ability[ $entry['ability'] ]['tools'][ $tool ] = ! empty( $states[ $tool ] );
			$per_ability[ $entry['ability'] ]['provisional']    = $entry['provisional'];
		}

		$current_off = (array) Settings::get( 'disabled_abilities' );
		$disable     = array();
		$provisional = array();
		foreach ( $per_ability as $ability => $info ) {
			if ( in_array( false, $info['tools'], true ) ) {
				continue;
			}
			$disable[]                = $ability;
			$provisional[ $ability ] = $info['provisional'];
		}
		foreach ( $this->extra_disable() as $name ) {
			$disable[] = $name;
		}
		$disable = array_values( array_unique( $disable ) );

		$items   = array();
		$already = 0;
		foreach ( $disable as $ability ) {
			$was_off  = in_array( $ability, $current_off, true );
			$already += $was_off ? 1 : 0;
			$items[]  = array(
				'label' => $ability . ( ! empty( $provisional[ $ability ] ) ? ' ' . __( '(name provisional)', 'site-switchboard' ) : '' ),
				'from'  => self::onoff( ! $was_off ),
				'to'    => __( 'off', 'site-switchboard' ),
				'state' => $was_off ? 'same' : 'change',
			);
		}

		$bridge = $this->bridge_setting();
		if ( null !== $bridge ) {
			$items[] = array(
				'label' => __( 'Abilities from other plugins', 'site-switchboard' ),
				'from'  => self::onoff( Settings::get( 'bridge_public_abilities' ) ),
				'to'    => self::onoff( $bridge ),
				'state' => (bool) Settings::get( 'bridge_public_abilities' ) === $bridge ? 'same' : 'change',
			);
		}

		return array(
			'disable' => $disable,
			'bridge'  => $bridge,
			'counts'  => array(
				'to_switch_off' => count( $disable ) - $already,
				'already_off'   => $already,
			),
			'items'   => $items,
			'notes'   => $this->tool_notes(),
		);
	}

	private function cutoff( int $retention_days, bool $local = false ): string {
		if ( $retention_days <= 0 ) {
			return '';
		}
		$utc = gmdate( 'Y-m-d H:i:s', time() - $retention_days * DAY_IN_SECONDS );
		return $local ? get_date_from_gmt( $utc ) : $utc;
	}

	/**
	 * @param array<string,mixed> $stream
	 */
	private function last_id( array $stream ): int {
		return (int) State::value( $this->id(), $this->prefix_for( $stream ) . '_last_id', 0 );
	}

	/**
	 * @param array<string,mixed> $stream
	 */
	private function prefix_for( array $stream ): string {
		return 'audit' === $stream['kind'] ? 'activity' : 'changes';
	}

	/**
	 * @return array<int,array<string,mixed>> Streams whose table exists.
	 */
	private function live_streams(): array {
		return array_values(
			array_filter(
				$this->streams(),
				function ( array $stream ): bool {
					return $this->table_exists( (string) $stream['table'] );
				}
			)
		);
	}

	/**
	 * @return array{counts:array<string,int>,notes:array<int,string>}
	 */
	private function plan_history( int $retention_days ): array {
		global $wpdb;
		$counts  = array();
		$streams = $this->live_streams();

		foreach ( $streams as $stream ) {
			$prefix = $this->prefix_for( $stream );
			$table  = (string) $stream['table'];
			$where  = (string) $stream['where'];
			$last   = $this->last_id( $stream );
			$cutoff = 'audit' === $stream['kind'] ? $this->cutoff( $retention_days, ! empty( $stream['local_time'] ) ) : '';
			$time   = (string) $stream['time'];

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where and $time are literals set by the source class.
			$counts[ $prefix . '_total' ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $table ) );
			$remaining                    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id > %d AND {$where}", $table, $last ) );
			$old                          = '' === $cutoff ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id > %d AND {$where} AND {$time} < %s", $table, $last, $cutoff ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( 'audit' === $stream['kind'] ) {
				$counts['activity_too_old'] = $old;
			}
			$counts[ $prefix . '_to_import' ] = max( 0, $remaining - $old );
		}

		$notes = array();
		if ( ! $streams ) {
			/* translators: %s: plugin name */
			$notes[] = sprintf( __( 'No %s history tables were found.', 'site-switchboard' ), $this->label() );
		} else {
			$notes = $this->history_notes();
		}
		return array(
			'counts' => $counts,
			'notes'  => $notes,
		);
	}

	/**
	 * Tools seen in the history that have no ability here, with how often the
	 * history called each.
	 *
	 * @return array<string,int>
	 */
	private function unmapped_tools(): array {
		global $wpdb;
		$map  = static::tool_map();
		$seen = array();
		foreach ( $this->live_streams() as $stream ) {
			if ( empty( $stream['tool_column'] ) ) {
				continue;
			}
			$column = (string) $stream['tool_column'];
			$where  = (string) $stream['where'];
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $column and $where are literals set by the source class.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$column} AS tool, COUNT(*) AS calls FROM %i WHERE {$where} GROUP BY {$column} ORDER BY calls DESC LIMIT 300", (string) $stream['table'] ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$raw  = (string) $row['tool'];
				$tool = $this->normalize_tool( isset( $stream['tool_value'] ) ? (string) call_user_func( $stream['tool_value'], $raw ) : $raw );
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
		$report->set_section( Plan::SECTION_TOOLS, __( 'Tool switches', 'site-switchboard' ), $changed, count( $disable ) - count( $added ), true );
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

		$batch    = max( 10, min( self::MAX_BATCH, (int) ( $options['batch_size'] ?? self::DEFAULT_BATCH ) ) );
		$limit    = (int) ( $options['time_limit'] ?? 0 );
		$deadline = $limit > 0 ? time() + $limit : 0;

		$imported = 0;
		$skipped  = 0;
		$complete = true;

		foreach ( $this->live_streams() as $stream ) {
			if ( $deadline && time() >= $deadline ) {
				$complete = false;
				break;
			}
			$result    = $this->import_stream( $stream, $batch, $deadline );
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
	 * @param array<string,mixed> $stream
	 * @return array{imported:int,skipped:int,complete:bool}
	 */
	private function import_stream( array $stream, int $batch, int $deadline ): array {
		global $wpdb;
		$result = array(
			'imported' => 0,
			'skipped'  => 0,
			'complete' => true,
		);
		$audit  = 'audit' === $stream['kind'];
		$key    = $this->prefix_for( $stream ) . '_last_id';
		$table  = (string) $stream['table'];
		$where  = (string) $stream['where'];
		$cols   = (string) $stream['columns'];
		$last   = $this->last_id( $stream );
		$cutoff = $audit ? $this->cutoff( (int) Settings::get( 'audit_retention_days' ) ) : '';

		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the column list and $where are literals set by the source class; IP addresses are left out of them on purpose.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM %i WHERE id > %d AND {$where} ORDER BY id ASC LIMIT %d", $table, $last, $batch ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}

			$mapped   = array();
			$sessions = array();
			foreach ( $rows as $row ) {
				$out = call_user_func( $stream['map'], $row );
				if ( is_array( $out ) ) {
					$mapped[ (int) $row['id'] ] = $out;
					$sessions[]                 = (string) $out['session_id'];
				}
			}
			$sessions = array_values( array_unique( $sessions ) );
			$existing = $audit ? Importer::existing_audit_sessions( $sessions ) : Importer::existing_changes( $sessions );

			foreach ( $rows as $row ) {
				$id  = (int) $row['id'];
				$out = $mapped[ $id ] ?? null;
				if ( null === $out ) {
					++$result['skipped'];
				} elseif ( $audit ) {
					if ( ( '' !== $cutoff && (string) $out['created_at'] < $cutoff ) || isset( $existing[ $out['session_id'] ] ) ) {
						++$result['skipped'];
					} elseif ( Importer::insert_audit( $out ) ) {
						++$result['imported'];
					} else {
						++$result['skipped'];
					}
				} else {
					$change_key = Importer::change_key( $out );
					if ( isset( $existing[ $change_key ] ) ) {
						++$result['skipped'];
					} elseif ( Importer::insert_change( $out ) ) {
						++$result['imported'];
						$existing[ $change_key ] = true;
					} else {
						++$result['skipped'];
					}
				}
				$last = max( $last, $id );
			}
			State::update( $this->id(), array( $key => $last ) );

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

	/**
	 * @param mixed $raw
	 */
	protected function snapshot( $raw ): string {
		if ( null === $raw || '' === $raw ) {
			return 'null';
		}
		if ( is_array( $raw ) ) {
			$decoded = $raw;
		} else {
			$decoded = json_decode( (string) $raw, true );
			if ( null === $decoded && 'null' !== trim( (string) $raw ) ) {
				$decoded = (string) $raw;
			}
		}
		$encoded = (string) wp_json_encode( Scrub::value( $decoded, 2000 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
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

	/**
	 * The ability here that a source tool maps to, if any.
	 */
	protected function ability_for( string $tool ): string {
		$map = static::tool_map();
		return isset( $map[ $tool ] ) ? $map[ $tool ]['ability'] : '';
	}

	private function record_run( Report $report ): void {
		$state = array(
			'last_report' => $report->to_array(),
			'last_run_at' => $report->finished_at,
		);
		if ( $report->complete() && count( $report->sections ) === 3 ) {
			$state['completed_at'] = $report->finished_at;
		}
		State::update( $this->id(), $state );

		Audit::log(
			'migration_run',
			array(
				'source'   => $this->id(),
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
