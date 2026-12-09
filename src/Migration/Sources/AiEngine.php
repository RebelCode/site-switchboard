<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\DeactivateWarning;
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
 * Reads AI Engine's MCP settings and change history, never writes to them.
 *
 * Every setting sits in the array option `mwai_options`, next to the AI
 * provider keys. Only the keys in MCP_KEYS are ever taken out of it.
 */
final class AiEngine implements Source, DeactivateWarning {

	public const ID = 'ai-engine';

	private const OPTION         = 'mwai_options';
	private const USAGE_OPTION   = 'mwai_mcp_usage';
	private const PLUGIN_DIRS    = array( 'ai-engine/', 'ai-engine-pro/' );
	private const DEFAULT_BATCH  = 200;
	private const MAX_BATCH      = 1000;
	private const MCP_KEYS       = array( 'module_mcp', 'mcp_abilities', 'mcp_role', 'mcp_oauth_editors', 'mcp_approvals', 'mcp_drafts_only', 'mcp_default_readonly', 'mcp_core', 'mcp_dynamic_rest' );
	private const REST_ABILITIES = array( 'site-switchboard/rest-read', 'site-switchboard/list-rest-routes' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'AI Engine';
	}

	public function is_active(): bool {
		return '' !== $this->plugin_file();
	}

	public function plugin_file(): string {
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}
			foreach ( self::PLUGIN_DIRS as $dir ) {
				if ( 0 === strpos( $file, $dir ) ) {
					return $file;
				}
			}
		}
		return '';
	}

	public function deactivate_warning(): string {
		return __( 'AI Engine is also a chatbot and content plugin. Deactivating it turns those off too, not only its MCP server.', 'site-switchboard' );
	}

	/**
	 * AI Engine counts as a source only when MCP was in use: the MCP switch is
	 * on, or it left a change history or call counters behind.
	 */
	public function detect(): bool {
		return self::truthy( $this->mcp_settings()['module_mcp'] ?? false ) || $this->table_exists() || $this->usage_exists();
	}

	/**
	 * @return array<string,array{ability:string,group:?string,provisional:bool}>
	 */
	public static function tool_map(): array {
		static $map = null;
		if ( null === $map ) {
			$map = (array) require __DIR__ . '/../data/ai-engine-tools.php';
		}
		/**
		 * Filters the AI Engine tool to ability map, for abilities added after
		 * this plugin shipped.
		 *
		 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_ai_engine_tool_map', $map );
	}

	public static function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return 0 === strpos( $name, 'wp_' ) ? substr( $name, 3 ) : $name;
	}

	/**
	 * The MCP keys of `mwai_options` that are stored, and nothing else. The
	 * rest of the array, provider keys included, is dropped here.
	 *
	 * @return array<string,mixed>
	 */
	private function mcp_settings(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? array_intersect_key( $all, array_flip( self::MCP_KEYS ) ) : array();
	}

	/**
	 * Whether a static bearer token is set. The value itself never leaves this method.
	 */
	private function has_bearer_token(): bool {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && ! empty( $all['mcp_bearer_token'] );
	}

	/**
	 * @param mixed $value
	 */
	private static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	private function usage_exists(): bool {
		$usage = get_option( self::USAGE_OPTION, array() );
		return is_array( $usage ) && (bool) $usage;
	}

	private function table_name( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'mwai_mcp_' . $suffix;
	}

	private function table_exists( string $suffix = 'changes' ): bool {
		global $wpdb;
		$table = $this->table_name( $suffix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public function plan(): Plan {
		$plan = new Plan( self::ID );

		$settings = $this->plan_settings();
		$tools    = $this->plan_tools();
		$history  = $this->plan_history();

		$plan->data = array(
			'settings' => $settings['values'],
			'disable'  => $tools['disable'],
		);
		$plan->add_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), $settings['counts'], $settings['items'], $settings['notes'] );
		$plan->add_section( Plan::SECTION_TOOLS, __( 'Tool switches', 'site-switchboard' ), $tools['counts'], $tools['items'], $tools['notes'] );
		$plan->add_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), $history['counts'], array(), $history['notes'] );

		$plan->unmapped  = $this->unmapped_tools();
		$plan->reconnect = array(
			'clients' => $this->reconnect_clients(),
			'keys'    => $this->has_bearer_token() ? array( __( 'AI Engine bearer token', 'site-switchboard' ) ) : array(),
		);
		$plan->notes     = array(
			__( 'OAuth clients, access tokens and the bearer token are never copied. AI Engine issued them, so each client connects again here. Its chatbot settings and AI provider keys are not read.', 'site-switchboard' ),
		);
		return $plan;
	}

	public function run( Plan $plan, array $options = array() ): Report {
		$report          = new Report( self::ID );
		$report->dry_run = ! empty( $options['dry_run'] );
		$only            = isset( $options['only'] ) && is_array( $options['only'] ) && $options['only'] ? array_map( 'strval', $options['only'] ) : $plan->section_ids();

		if ( in_array( Plan::SECTION_SETTINGS, $only, true ) ) {
			$values = (array) $plan->data['settings'];
			$same   = (int) ( $plan->sections[ Plan::SECTION_SETTINGS ]['counts']['unchanged'] ?? 0 );
			if ( $values && ! $report->dry_run ) {
				Settings::update( $values );
			}
			$report->set_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), count( $values ), $same, true );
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
	 * @return array{values:array<string,mixed>,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_settings(): array {
		$current = Settings::all();
		$stored  = $this->mcp_settings();
		$values  = array();
		$items   = array();
		$notes   = array();
		$same    = 0;
		$on      = __( 'on', 'site-switchboard' );
		$off     = __( 'off', 'site-switchboard' );

		if ( ! $stored || ! self::truthy( $stored['module_mcp'] ?? false ) ) {
			return array(
				'values' => array(),
				'counts' => array(
					'to_change' => 0,
					'unchanged' => 0,
				),
				'items'  => array(),
				'notes'  => $stored ? array( __( 'MCP was switched off in AI Engine, so there are no MCP settings to carry over.', 'site-switchboard' ) ) : array(),
			);
		}

		$add = static function ( string $label, string $key, $new, string $shown_from, string $shown_to ) use ( &$values, &$items, &$same, $current ): void {
			$changed = $current[ $key ] !== $new;
			if ( $changed ) {
				$values[ $key ] = $new;
			} else {
				++$same;
			}
			$items[] = array(
				'label' => $label,
				'from'  => $shown_from,
				'to'    => $shown_to,
				'state' => $changed ? 'change' : 'same',
			);
		};

		if ( array_key_exists( 'mcp_abilities', $stored ) ) {
			$bridge = self::truthy( $stored['mcp_abilities'] );
			$add( __( 'Abilities from other plugins', 'site-switchboard' ), 'bridge_public_abilities', $bridge, $current['bridge_public_abilities'] ? $on : $off, $bridge ? $on : $off );
		}

		$role     = isset( $stored['mcp_role'] ) ? (string) $stored['mcp_role'] : '';
		$approval = isset( $stored['mcp_approvals'] ) ? (string) $stored['mcp_approvals'] : '';
		if ( 'readonly' === $role ) {
			$add( __( 'Read-only mode', 'site-switchboard' ), 'read_only_mode', true, $current['read_only_mode'] ? $on : $off, $on );
			$notes[] = __( 'AI Engine applied its read-only role to bearer-token callers only. Here read-only mode covers every client.', 'site-switchboard' );
		}
		if ( in_array( $approval, array( 'deletes', 'site' ), true ) || ( '' === $approval && 'readwrite' === $role ) ) {
			$add( __( 'Destructive actions need approval', 'site-switchboard' ), 'destructive_requires_approval', true, $current['destructive_requires_approval'] ? $on : $off, $on );
		}
		if ( 'off' === $approval ) {
			$notes[] = __( 'AI Engine had approvals off. Approvals stay on here. Set how each connection asks on the Connections screen.', 'site-switchboard' );
		}

		if ( array_key_exists( 'mcp_oauth_editors', $stored ) ) {
			$ceiling = self::truthy( $stored['mcp_oauth_editors'] ) ? 'editor' : 'administrator';
			if ( get_role( $ceiling ) ) {
				$add( __( 'Default role ceiling', 'site-switchboard' ), 'role_ceiling_default', $ceiling, (string) $current['role_ceiling_default'], $ceiling );
			}
		}

		$left = array();
		foreach ( array( 'mcp_drafts_only' => 'drafts only', 'mcp_default_readonly' => 'read-only consent default' ) as $key => $label ) {
			if ( self::truthy( $stored[ $key ] ?? false ) ) {
				$left[] = $label;
			}
		}
		if ( $left ) {
			/* translators: %s: comma-separated list of setting names */
			$notes[] = sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) );
		}

		return array(
			'values' => $values,
			'counts' => array(
				'to_change' => count( $values ),
				'unchanged' => $same,
			),
			'items'  => $items,
			'notes'  => $notes,
		);
	}

	/**
	 * AI Engine has no per-tool switches. Its tool groups are the only thing
	 * to carry: with the core group off every mapped tool was off, and
	 * without dynamic REST there was no generic REST reading.
	 *
	 * @return array{disable:array<int,string>,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_tools(): array {
		$stored  = $this->mcp_settings();
		$disable = array();
		$notes   = array();

		if ( self::truthy( $stored['module_mcp'] ?? false ) ) {
			if ( array_key_exists( 'mcp_core', $stored ) && ! self::truthy( $stored['mcp_core'] ) ) {
				foreach ( self::tool_map() as $entry ) {
					$disable[] = $entry['ability'];
				}
				$notes[] = __( 'AI Engine had its core WordPress tool group switched off, so every tool that maps to one here is switched off.', 'site-switchboard' );
			}
			if ( array_key_exists( 'mcp_dynamic_rest', $stored ) && ! self::truthy( $stored['mcp_dynamic_rest'] ) ) {
				$disable = array_merge( $disable, self::REST_ABILITIES );
			}
		}
		$disable = array_values( array_unique( $disable ) );

		$current_off = (array) Settings::get( 'disabled_abilities' );
		$items       = array();
		$already     = 0;
		foreach ( $disable as $ability ) {
			$was_off  = in_array( $ability, $current_off, true );
			$already += $was_off ? 1 : 0;
			$items[]  = array(
				'label' => $ability,
				'from'  => $was_off ? __( 'off', 'site-switchboard' ) : __( 'on', 'site-switchboard' ),
				'to'    => __( 'off', 'site-switchboard' ),
				'state' => $was_off ? 'same' : 'change',
			);
		}
		$notes[] = __( 'AI Engine does not let you switch single tools off, so there is no per-tool list to carry.', 'site-switchboard' );

		return array(
			'disable' => $disable,
			'counts'  => array(
				'to_switch_off' => count( $disable ) - $already,
				'already_off'   => $already,
			),
			'items'   => $items,
			'notes'   => $notes,
		);
	}

	private function cutoff(): string {
		$days = (int) Settings::get( 'audit_retention_days' );
		return $days > 0 ? gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) : '';
	}

	/**
	 * @return array{counts:array<string,int>,notes:array<int,string>}
	 */
	private function plan_history(): array {
		global $wpdb;
		$counts = array(
			'changes_total'     => 0,
			'changes_to_import' => 0,
		);
		if ( ! $this->table_exists() ) {
			return array(
				'counts' => $counts,
				'notes'  => array( __( 'No AI Engine change history was found.', 'site-switchboard' ) ),
			);
		}
		$table  = $this->table_name( 'changes' );
		$last   = (int) State::value( self::ID, 'changes_last_id', 0 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$counts['changes_total']     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$counts['changes_to_import'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id > %d', $table, $last ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array(
			'counts' => $counts,
			'notes'  => array(
				__( 'AI Engine keeps its change history for 30 days. Imported entries keep their original time and show as imported, and they are history only: they cannot be undone from here.', 'site-switchboard' ),
			),
		);
	}

	/**
	 * Tools seen in the call counters or the change history that have no
	 * ability here, with how often each was called.
	 *
	 * @return array<string,int>
	 */
	private function unmapped_tools(): array {
		global $wpdb;
		$map  = self::tool_map();
		$seen = array();

		$usage = get_option( self::USAGE_OPTION, array() );
		foreach ( is_array( $usage ) ? $usage : array() as $day ) {
			foreach ( is_array( $day ) && isset( $day['t'] ) && is_array( $day['t'] ) ? $day['t'] : array() as $name => $calls ) {
				$tool = self::normalize_tool( (string) $name );
				if ( '' !== $tool && ! isset( $map[ $tool ] ) && is_numeric( $calls ) ) {
					$seen[ $tool ] = ( $seen[ $tool ] ?? 0 ) + (int) $calls;
				}
			}
		}
		if ( $this->table_exists() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT tool, COUNT(*) AS calls FROM %i GROUP BY tool ORDER BY calls DESC LIMIT 300', $this->table_name( 'changes' ) ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$tool = self::normalize_tool( (string) $row['tool'] );
				if ( '' !== $tool && ! isset( $map[ $tool ] ) && ! isset( $seen[ $tool ] ) ) {
					$seen[ $tool ] = (int) $row['calls'];
				}
			}
		}
		arsort( $seen );
		return array_slice( $seen, 0, 100, true );
	}

	/**
	 * Names only, of OAuth clients that still hold a live token.
	 *
	 * @return array<int,string>
	 */
	private function reconnect_clients(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'oauth_clients' ) || ! $this->table_exists( 'oauth_tokens' ) ) {
			return array();
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT c.client_name FROM %i c INNER JOIN %i t ON t.client_id = c.client_id WHERE t.revoked = 0 AND (t.access_expires > %s OR t.refresh_expires > %s) ORDER BY c.client_name LIMIT 50', $this->table_name( 'oauth_clients' ), $this->table_name( 'oauth_tokens' ), $now, $now ) );
		$clean = array();
		foreach ( (array) $names as $name ) {
			$name = trim( sanitize_text_field( (string) $name ) );
			if ( '' !== $name && ! Scrub::looks_secret( $name ) ) {
				$clean[] = mb_substr( $name, 0, 80 );
			}
		}
		return array_values( array_unique( $clean ) );
	}

	private function run_tools( Plan $plan, Report $report ): void {
		$disable = (array) $plan->data['disable'];
		$current = (array) Settings::get( 'disabled_abilities' );
		$added   = array_values( array_diff( $disable, $current ) );

		if ( $added && ! $report->dry_run ) {
			Settings::update( array( 'disabled_abilities' => array_merge( $current, $added ) ) );
		}
		$report->set_section( Plan::SECTION_TOOLS, __( 'Tool switches', 'site-switchboard' ), count( $added ), count( $disable ) - count( $added ), true );
	}

	/**
	 * @param array<string,mixed> $options
	 */
	private function run_history( Plan $plan, Report $report, array $options ): void {
		global $wpdb;
		$counts = (array) ( $plan->sections[ Plan::SECTION_HISTORY ]['counts'] ?? array() );

		if ( $report->dry_run ) {
			$report->set_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), (int) ( $counts['changes_to_import'] ?? 0 ), 0, false );
			return;
		}
		if ( ! $this->table_exists() ) {
			$report->set_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), 0, 0, true );
			return;
		}

		$batch    = max( 10, min( self::MAX_BATCH, (int) ( $options['batch_size'] ?? self::DEFAULT_BATCH ) ) );
		$limit    = (int) ( $options['time_limit'] ?? 0 );
		$deadline = $limit > 0 ? time() + $limit : 0;
		$table    = $this->table_name( 'changes' );
		$last     = (int) State::value( self::ID, 'changes_last_id', 0 );
		$imported = 0;
		$skipped  = 0;
		$complete = true;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, time, user_id, tool, object_type, object_id, title, before_state, after_hash FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $last, $batch ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}

			$mapped   = array();
			$sessions = array();
			foreach ( $rows as $row ) {
				$mapped[ (int) $row['id'] ] = $this->change_row( $row );
				$sessions[]                 = $mapped[ (int) $row['id'] ]['session_id'];
			}
			$existing = Importer::existing_changes( $sessions );

			foreach ( $rows as $row ) {
				$change = $mapped[ (int) $row['id'] ];
				$key    = Importer::change_key( $change );
				if ( isset( $existing[ $key ] ) ) {
					++$skipped;
				} elseif ( Importer::insert_change( $change ) ) {
					++$imported;
					$existing[ $key ] = true;
				} else {
					++$skipped;
				}
				$last = max( $last, (int) $row['id'] );
			}
			State::update( self::ID, array( 'changes_last_id' => $last ) );

			if ( count( $rows ) < $batch ) {
				break;
			}
			if ( $deadline && time() >= $deadline ) {
				$complete = false;
				break;
			}
		}

		$notes = $complete ? array() : array( __( 'Stopped at the time limit. Run it again to continue where it left off.', 'site-switchboard' ) );
		$report->set_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), $imported, $skipped, $complete, $notes );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function change_row( array $row ): array {
		$state = null;
		if ( null !== $row['before_state'] && '' !== $row['before_state'] ) {
			$decoded = json_decode( (string) $row['before_state'], true );
			$state   = Scrub::value( null === $decoded ? (string) $row['before_state'] : $decoded, 2000 );
		}
		$before = (string) wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( mb_strlen( $before ) > 20000 ) {
			$before = (string) wp_json_encode(
				array(
					'truncated' => true,
					'preview'   => mb_substr( $before, 0, 2000 ),
				)
			);
		}

		return array(
			'session_id'  => Importer::session_id( self::ID, 'c' . $row['id'] ),
			'source'      => self::ID,
			'user_id'     => (int) $row['user_id'],
			'ability'     => mb_substr( self::normalize_tool( (string) $row['tool'] ), 0, 191 ),
			'object_type' => Importer::READ_ONLY,
			'object_id'   => mb_substr( $row['object_type'] . ':' . $row['object_id'], 0, 191 ),
			'before'      => $before,
			'after'       => (string) wp_json_encode(
				array(
					'title'      => Scrub::text( (string) $row['title'], 191 ),
					'after_hash' => sanitize_key( (string) $row['after_hash'] ),
				)
			),
			'created_at'  => (string) $row['time'],
		);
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
