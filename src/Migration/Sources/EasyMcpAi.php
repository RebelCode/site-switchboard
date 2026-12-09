<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Abilities\Registry as Abilities;
use RebelCode\SiteSwitchboard\Abilities\SiteSettings;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Release;
use RebelCode\SiteSwitchboard\Migration\Report;
use RebelCode\SiteSwitchboard\Migration\Scrub;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\State;
use RebelCode\SiteSwitchboard\Profiles\Upgrade;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Easy MCP AI's options and tables (never writes to them) and carries
 * the settings, tool switches and history over.
 *
 * Option names are `easy_mcp_ai_<setting>`; tables are `<prefix>easy_mcp_ai_audit_log`,
 * `_change_log`, `_tokens`, `_oauth_clients` and `_oauth_access_tokens`.
 */
final class EasyMcpAi implements Source {

	public const ID = 'easy-mcp-ai';

	private const PLUGIN_DIR     = 'easy-mcp-ai/';
	private const OPTION_PREFIX  = 'easy_mcp_ai_';
	private const DEFAULT_BATCH  = 200;
	private const MAX_BATCH      = 1000;
	private const CAP_TO_ROLE    = array(
		'publish_posts'     => 'author',
		'edit_others_posts' => 'editor',
		'manage_options'    => 'administrator',
	);
	private const UNUSED_ON_SITE = array( 'approval_required', 'approval_always', 'approval_never', 'ip_whitelist', 'hide_admin' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Easy MCP AI';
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$option = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );
		if ( null !== $option ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . self::OPTION_PREFIX ) . '%' ) );
	}

	/**
	 * Easy MCP AI tool name => array{ability:string,group:?string,provisional:bool}.
	 *
	 * @return array<string,array{ability:string,group:?string,provisional:bool}>
	 */
	public static function tool_map(): array {
		static $map = null;
		if ( null === $map ) {
			$map = (array) require __DIR__ . '/../data/easy-mcp-ai-tools.php';
		}
		/**
		 * Filters the Easy MCP AI tool to ability map, for abilities added after
		 * this plugin shipped.
		 *
		 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_easy_mcp_ai_tool_map', $map );
	}

	public static function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return 0 === strpos( $name, 'wp_' ) ? substr( $name, 3 ) : $name;
	}

	public function plan(): Plan {
		$plan = new Plan( self::ID );

		$settings = $this->plan_settings();
		$tools    = $this->plan_tools();

		$plan->data = array(
			'settings'    => $settings['values'],
			'holds_edits' => $settings['edits'],
			'disable'     => $tools['disable'],
			'bridge'      => $tools['bridge'],
			'allow'       => $tools['allow'],
			'release'     => $tools['release'],
			'retention'   => $settings['values']['audit_retention_days'] ?? (int) Settings::get( 'audit_retention_days' ),
		);
		if ( ! $settings['edits'] ) {
			$plan->warnings[] = __( 'Importing Settings turns off approval for edits to published content on the "Migrated from Easy MCP AI" connection: it will change live posts and pages without waiting for you. Untick Settings to keep those approvals on.', 'site-switchboard' );
		}

		$plan->add_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), $settings['counts'], $settings['items'], $settings['notes'] );
		$plan->add_section( Plan::SECTION_TOOLS, __( 'Tool switches', 'site-switchboard' ), $tools['counts'], $tools['items'], $tools['notes'] );

		$history = $this->plan_history( (int) $plan->data['retention'] );
		$plan->add_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), $history['counts'], array(), $history['notes'] );

		$carried         = array();
		$plan->unmapped  = $this->unmapped_tools( $tools['unmapped_off'], $carried );
		if ( $carried ) {
			$plan->data['carried'] = $carried;
			$plan->sections[ Plan::SECTION_TOOLS ]['counts']['carried_over'] = count( $carried );
			$plan->sections[ Plan::SECTION_TOOLS ]['notes'][]               = sprintf(
				/* translators: %s: comma-separated ability names */
				__( 'Carried over as bridged abilities from other plugins: %s.', 'site-switchboard' ),
				implode( ', ', array_values( array_unique( $carried ) ) )
			);
		}
		$plan->reconnect = array(
			'clients' => $this->reconnect_clients(),
			'keys'    => $this->reconnect_keys(),
		);
		$plan->notes     = array(
			__( 'OAuth clients, access tokens and API keys are never copied. They were issued by Easy MCP AI, so each client connects again here.', 'site-switchboard' ),
		);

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
	private function option( string $suffix ) {
		$missing = new \stdClass();
		$value   = get_option( self::OPTION_PREFIX . $suffix, $missing );
		return $value === $missing ? null : $value;
	}

	/**
	 * @param mixed $value
	 */
	private static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	/**
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function string_list( $value ): array {
		return is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) ) ) : array();
	}

	/**
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function tool_list( $value ): array {
		return array_values( array_unique( array_map( array( __CLASS__, 'normalize_tool' ), self::string_list( $value ) ) ) );
	}

	/**
	 * @return array{values:array<string,mixed>,edits:bool,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>}
	 */
	private function plan_settings(): array {
		$current = Settings::all();
		$values  = array();
		$items   = array();
		$notes   = array();
		$same    = 0;

		$add = static function ( string $label, string $key, $new, $shown_from, $shown_to ) use ( &$values, &$items, &$same, $current ): void {
			$changed = $current[ $key ] !== $new;
			if ( $changed ) {
				$values[ $key ] = $new;
			} else {
				++$same;
			}
			$items[] = array(
				'label' => $label,
				'from'  => (string) $shown_from,
				'to'    => (string) $shown_to,
				'state' => $changed ? 'change' : 'same',
			);
		};

		$paused = $this->option( 'paused' );
		if ( null !== $paused && self::truthy( $paused ) ) {
			$add( __( 'Kill switch', 'site-switchboard' ), 'kill_switch', true, $current['kill_switch'] ? __( 'on', 'site-switchboard' ) : __( 'off', 'site-switchboard' ), __( 'on', 'site-switchboard' ) );
		}

		$rate = $this->option( 'rate_limit_per_minute' );
		if ( is_numeric( $rate ) && (int) $rate >= 1 && (int) $rate <= 1000 ) {
			$add( __( 'Calls per minute', 'site-switchboard' ), 'calls_per_minute', (int) $rate, $current['calls_per_minute'], (int) $rate );
		}

		$retention = $this->option( 'audit_log_retention' );
		if ( is_numeric( $retention ) && (int) $retention >= 1 && (int) $retention <= 365 ) {
			$add( __( 'Audit log retention (days)', 'site-switchboard' ), 'audit_retention_days', (int) $retention, $current['audit_retention_days'], (int) $retention );
		}

		$capability = $this->option( 'oauth_min_capability' );
		if ( is_string( $capability ) && isset( self::CAP_TO_ROLE[ $capability ] ) && get_role( self::CAP_TO_ROLE[ $capability ] ) ) {
			$role = self::CAP_TO_ROLE[ $capability ];
			$add( __( 'Default role ceiling', 'site-switchboard' ), 'role_ceiling_default', $role, $current['role_ceiling_default'], $role );
			$notes[] = __( 'Easy MCP AI\'s minimum capability for connecting is mapped to the nearest role ceiling. Review it under Settings.', 'site-switchboard' );
		}

		$holds_edits = self::truthy( $this->option( 'approval_required' ) );
		if ( ! $holds_edits ) {
			$items[] = array(
				'label' => __( 'Edits to published content need approval', 'site-switchboard' ),
				'from'  => __( 'on', 'site-switchboard' ),
				'to'    => __( 'off', 'site-switchboard' ),
				'state' => 'change',
			);
			$notes[] = __( 'Easy MCP AI never held edits for approval, so the "Migrated from Easy MCP AI" profile edits published content without waiting. Publishing a draft, trashing, deleting and the tools that always ask still wait.', 'site-switchboard' );
		}

		if ( null !== $this->option( 'force_draft_on_create' ) && self::truthy( $this->option( 'force_draft_on_create' ) ) ) {
			$notes[] = __( 'Force draft on create needs no setting here: new posts are saved as drafts unless the agent asks otherwise, and publishing waits for approval.', 'site-switchboard' );
		}

		$left = array();
		foreach ( self::UNUSED_ON_SITE as $suffix ) {
			$value = $this->option( $suffix );
			if ( null !== $value && '' !== $value && array() !== $value && ! in_array( $value, array( false, 0, '0', 'false' ), true ) ) {
				$left[] = $suffix;
			}
		}
		if ( $left ) {
			/* translators: %s: comma-separated list of setting names */
			$notes[] = sprintf( __( 'Not carried over, set up again here if you still need them: %s.', 'site-switchboard' ), implode( ', ', $left ) );
		}

		return array(
			'values' => $values,
			'edits'  => $holds_edits,
			'counts' => array(
				'to_change' => count( $values ),
				'unchanged' => $same,
			),
			'items'  => $items,
			'notes'  => $notes,
		);
	}

	/**
	 * Which of this plugin's abilities to switch off, and what to do about
	 * bridged abilities.
	 *
	 * @return array{disable:array<int,string>,bridge:?bool,allow:array<int,string>,release:array<int,string>,counts:array<string,int>,items:array<int,array<string,string>>,notes:array<int,string>,unmapped_off:array<int,string>}
	 */
	private function plan_tools(): array {
		$map = self::tool_map();

		$disabled    = self::tool_list( $this->option( 'disabled_tools' ) );
		$plugin_off  = self::tool_list( $this->option( 'disabled_plugin_tools' ) );
		$patterns    = self::string_list( $this->option( 'allowed_tool_patterns' ) );
		$groups      = $this->option( 'enabled_plugin_groups' );
		$opted_in    = self::tool_list( $this->option( 'enabled_tools' ) );
		$policy      = $this->option( 'tool_policy' );
		$choices     = is_array( $policy ) && isset( $policy['choices'] ) && is_array( $policy['choices'] ) ? $policy['choices'] : array();
		$known       = is_array( $policy ) && isset( $policy['known'] ) && is_array( $policy['known'] ) ? $policy['known'] : array();
		$choice_for  = static function ( string $tool ) use ( $choices ) {
			foreach ( $choices as $name => $choice ) {
				if ( self::normalize_tool( (string) $name ) === $tool && is_array( $choice ) && isset( $choice['enabled'] ) && is_bool( $choice['enabled'] ) ) {
					return $choice['enabled'];
				}
			}
			return null;
		};
		$is_held     = static function ( string $tool ) use ( $known ): bool {
			foreach ( $known as $name => $flags ) {
				if ( self::normalize_tool( (string) $name ) === $tool ) {
					return is_array( $flags ) && ! empty( $flags['held'] );
				}
			}
			return false;
		};
		$group_names = is_array( $groups ) ? self::string_list( $groups ) : null;

		$per_ability = array();
		foreach ( $map as $tool => $entry ) {
			$off = false;
			$choice = $choice_for( $tool );
			if ( in_array( $tool, $disabled, true ) || in_array( $tool, $plugin_off, true ) ) {
				$off = true;
			} elseif ( false === $choice ) {
				$off = true;
			} elseif ( $patterns && ! $this->matches_patterns( $tool, $patterns ) ) {
				$off = true;
			} elseif ( null !== $entry['group'] && null !== $group_names && ! in_array( $entry['group'], $group_names, true ) ) {
				$off = true;
			} elseif ( true !== $choice && $is_held( $tool ) && ! in_array( $tool, $opted_in, true ) ) {
				$off = true;
			}
			$per_ability[ $entry['ability'] ]['tools'][ $tool ] = $off;
			$per_ability[ $entry['ability'] ]['provisional']    = $entry['provisional'];
		}

		$current_off = (array) Settings::get( 'disabled_abilities' );
		$disable     = array();
		$items       = array();
		$already     = 0;
		foreach ( $per_ability as $ability => $info ) {
			if ( in_array( false, $info['tools'], true ) ) {
				continue;
			}
			$disable[] = $ability;
			$was_off   = in_array( $ability, $current_off, true );
			$already  += $was_off ? 1 : 0;
			$items[]   = array(
				'label' => $ability . ( $info['provisional'] ? ' ' . __( '(name provisional)', 'site-switchboard' ) : '' ),
				'from'  => $was_off ? __( 'off', 'site-switchboard' ) : __( 'on', 'site-switchboard' ),
				'to'    => __( 'off', 'site-switchboard' ),
				'state' => $was_off ? 'same' : 'change',
			);
		}

		$notes  = array();
		$bridge = null;
		$allowed = array();
		$allow  = $this->option( 'enabled_abilities' );
		if ( null !== $allow ) {
			$allowed     = self::string_list( $allow );
			$bridge_plan = $this->plan_bridge( self::string_list( $allow ) );
			$bridge      = $bridge_plan['bridge'];
			foreach ( $bridge_plan['disable'] as $name ) {
				$disable[] = $name;
				$was_off   = in_array( $name, $current_off, true );
				$already  += $was_off ? 1 : 0;
				$items[]   = array(
					'label' => $name,
					'from'  => $was_off ? __( 'off', 'site-switchboard' ) : __( 'on', 'site-switchboard' ),
					'to'    => __( 'off', 'site-switchboard' ),
					'state' => $was_off ? 'same' : 'change',
				);
			}
			$notes = array_merge( $notes, $bridge_plan['notes'] );
			$items[] = array(
				'label' => __( 'Abilities from other plugins', 'site-switchboard' ),
				'from'  => Settings::get( 'bridge_public_abilities' ) ? __( 'on', 'site-switchboard' ) : __( 'off', 'site-switchboard' ),
				'to'    => $bridge ? __( 'on, allowed ones only', 'site-switchboard' ) : __( 'off', 'site-switchboard' ),
				'state' => (bool) Settings::get( 'bridge_public_abilities' ) === $bridge ? 'same' : 'change',
			);
		}

		$unmapped_off = array();
		foreach ( array_merge( $disabled, $plugin_off ) as $tool ) {
			if ( ! isset( $map[ $tool ] ) ) {
				$unmapped_off[] = $tool;
			}
		}
		foreach ( $choices as $name => $choice ) {
			$tool = self::normalize_tool( (string) $name );
			if ( ! isset( $map[ $tool ] ) && is_array( $choice ) && isset( $choice['enabled'] ) && false === $choice['enabled'] ) {
				$unmapped_off[] = $tool;
			}
		}
		$unmapped_off = array_values( array_unique( $unmapped_off ) );

		$release = Release::held( $allowed );
		$lines   = Release::plan_lines( $release );
		$items   = array_merge( $items, $lines['items'] );
		$notes   = array_merge( $notes, $lines['notes'] );

		if ( $unmapped_off ) {
			$notes[] = sprintf(
				/* translators: %d: number of tools */
				_n( '%d tool switched off in Easy MCP AI has no equivalent here, so there is nothing to switch off.', '%d tools switched off in Easy MCP AI have no equivalent here, so there is nothing to switch off.', count( $unmapped_off ), 'site-switchboard' ),
				count( $unmapped_off )
			);
		}

		return array(
			'disable'      => array_values( array_unique( $disable ) ),
			'bridge'       => $bridge,
			'allow'        => $allowed,
			'release'      => $release,
			'counts'       => array(
				'to_switch_off' => count( $disable ) - $already,
				'already_off'   => $already,
				'no_equivalent' => count( $unmapped_off ),
			),
			'items'        => $items,
			'notes'        => $notes,
			'unmapped_off' => $unmapped_off,
		);
	}

	/**
	 * @param array<int,string> $allowed Ability names Easy MCP AI exposes from the Abilities API.
	 * @return array{bridge:bool,disable:array<int,string>,notes:array<int,string>}
	 */
	private function plan_bridge( array $allowed ): array {
		$notes   = array();
		$disable = array();

		if ( ! $allowed ) {
			return array(
				'bridge'  => false,
				'disable' => array(),
				'notes'   => array( __( 'Easy MCP AI exposed no abilities from other plugins, so bridging them is switched off here.', 'site-switchboard' ) ),
			);
		}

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
		);
	}

	/**
	 * @param array<int,string> $patterns
	 */
	private function matches_patterns( string $tool, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			$pattern = trim( $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			if ( false === strpos( $pattern, '*' ) && false === strpos( $pattern, '?' ) ) {
				$pattern = '*' . $pattern . '*';
			}
			if ( fnmatch( $pattern, $tool ) || fnmatch( $pattern, 'wp_' . $tool ) ) {
				return true;
			}
		}
		return false;
	}

	private function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . self::OPTION_PREFIX . $suffix;
	}

	private function table_exists( string $suffix ): bool {
		global $wpdb;
		$table = $this->table( $suffix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	private function cutoff( int $retention_days ): string {
		return $retention_days > 0 ? gmdate( 'Y-m-d H:i:s', time() - $retention_days * DAY_IN_SECONDS ) : '';
	}

	/**
	 * @return array{counts:array<string,int>,notes:array<int,string>}
	 */
	private function plan_history( int $retention_days ): array {
		global $wpdb;
		$cutoff = $this->cutoff( $retention_days );
		$counts = array(
			'activity_total'     => 0,
			'activity_to_import' => 0,
			'activity_too_old'   => 0,
			'changes_total'      => 0,
			'changes_to_import'  => 0,
			'changes_undoable'   => 0,
		);
		$notes  = array();

		foreach ( array(
			'audit_log'  => 'activity',
			'change_log' => 'changes',
		) as $suffix => $prefix ) {
			if ( ! $this->table_exists( $suffix ) ) {
				continue;
			}
			$table = $this->table( $suffix );
			$last  = (int) State::value( self::ID, $prefix . '_last_id', 0 );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$counts[ $prefix . '_total' ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			$remaining                    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id > %d', $table, $last ) );
			$old                          = '' === $cutoff || 'changes' === $prefix ? 0 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id > %d AND created_at < %s', $table, $last, $cutoff ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$counts[ $prefix . '_too_old' ]   = $old;
			$counts[ $prefix . '_to_import' ] = max( 0, $remaining - $old );
		}

		if ( $counts['changes_to_import'] > 0 && $this->table_exists( 'change_log' ) ) {
			$names        = SiteSettings::writable();
			$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
			$last         = (int) State::value( self::ID, 'changes_last_id', 0 );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of option names.
			$counts['changes_undoable'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id > %d AND object_type = 'option' AND action = 'update' AND truncated = 0 AND object_id IN ({$placeholders})", $this->table( 'change_log' ), $last, ...$names ) );
		}

		if ( ! $this->table_exists( 'audit_log' ) && ! $this->table_exists( 'change_log' ) ) {
			$notes[] = __( 'No Easy MCP AI history tables were found.', 'site-switchboard' );
		} else {
			$notes[] = __( 'Imported entries keep their original time and show as imported. IP addresses and tool arguments that look like credentials are not copied.', 'site-switchboard' );
			$notes[] = __( 'Imported changes are history only. Easy MCP AI did not keep a full copy of a post before it changed, so those cannot be undone from here. Option changes that were captured in full can be.', 'site-switchboard' );
		}
		return array(
			'counts' => $counts,
			'notes'  => $notes,
		);
	}

	/**
	 * Tools seen in the history or switched off in settings that have no
	 * ability here, with how often the history called each.
	 *
	 * @param array<int,string>    $extra   Tool names to list even with no calls.
	 * @param array<string,string> $carried Filled with Easy tool name => ability for tools that are a bridged ability here.
	 * @return array<string,int>
	 */
	private function unmapped_tools( array $extra, ?array &$carried = null ): array {
		global $wpdb;
		$carried = array();
		$map  = self::tool_map();
		$seen = array();
		if ( $this->table_exists( 'audit_log' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT tool_name, COUNT(*) AS calls FROM %i GROUP BY tool_name ORDER BY calls DESC, tool_name ASC LIMIT 300', $this->table( 'audit_log' ) ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$tool = self::normalize_tool( (string) $row['tool_name'] );
				if ( '' === $tool || isset( $map[ $tool ] ) ) {
					continue;
				}
				$bridged = $this->bridged_ability( $tool );
				if ( null !== $bridged ) {
					$carried[ $tool ] = $bridged;
					continue;
				}
				$seen[ $tool ] = ( $seen[ $tool ] ?? 0 ) + (int) $row['calls'];
			}
		}
		foreach ( $extra as $tool ) {
			$seen[ $tool ] = $seen[ $tool ] ?? 0;
		}
		arsort( $seen );
		return $seen;
	}

	/**
	 * Easy MCP AI names a tool for another plugin's ability `ability_<namespace>_<name>`,
	 * with dashes and the slash turned into underscores. Matches it to a registered
	 * ability from another plugin that this plugin bridges.
	 */
	private function bridged_ability( string $tool ): ?string {
		if ( 0 !== strpos( $tool, 'ability_' ) || ! function_exists( 'wp_get_abilities' ) ) {
			return null;
		}
		$wanted = substr( $tool, 8 );
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 !== strpos( $name, Abilities::PREFIX ) && str_replace( array( '/', '-' ), '_', strtolower( $name ) ) === $wanted && Server::is_bridgeable( $ability ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Names only, of clients that connected through OAuth.
	 *
	 * @return array<int,string>
	 */
	private function reconnect_clients(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'oauth_clients' ) ) {
			return array();
		}
		$ids = array();
		if ( $this->table_exists( 'audit_log' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT oauth_client_id FROM %i WHERE oauth_client_id IS NOT NULL LIMIT 500', $this->table( 'audit_log' ) ) ) );
		}
		if ( $this->table_exists( 'oauth_access_tokens' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT client_id FROM %i WHERE is_active = 1 LIMIT 500', $this->table( 'oauth_access_tokens' ) ) ) );
		}
		$ids = array_values( array_unique( array_map( 'strval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of client ids.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT client_name FROM %i WHERE is_active = 1 AND client_id IN ({$placeholders}) ORDER BY client_name LIMIT 50", $this->table( 'oauth_clients' ), ...$ids ) );
		return $this->clean_names( (array) $names );
	}

	/**
	 * Labels of API keys that are still active. The key values stay put.
	 *
	 * @return array<int,string>
	 */
	private function reconnect_keys(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'tokens' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT name FROM %i WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > %s) ORDER BY name LIMIT 50', $this->table( 'tokens' ), gmdate( 'Y-m-d H:i:s' ) ) );
		return $this->clean_names( (array) $names );
	}

	/**
	 * @param array<int,mixed> $names
	 * @return array<int,string>
	 */
	private function clean_names( array $names ): array {
		$clean = array();
		foreach ( $names as $name ) {
			$name = trim( sanitize_text_field( (string) $name ) );
			if ( '' !== $name && ! Scrub::looks_secret( $name ) ) {
				$clean[] = mb_substr( $name, 0, 80 );
			}
		}
		return array_values( array_unique( $clean ) );
	}

	private function run_settings( Plan $plan, Report $report ): void {
		$values  = (array) $plan->data['settings'];
		$section = $plan->sections[ Plan::SECTION_SETTINGS ] ?? array();
		$same    = (int) ( $section['counts']['unchanged'] ?? 0 );

		if ( ! $report->dry_run ) {
			if ( $values ) {
				Settings::update( $values );
			}
			$fields = array_filter(
				array(
					'calls_per_minute' => $values['calls_per_minute'] ?? null,
					'ceiling_role'     => $values['role_ceiling_default'] ?? null,
				)
			);
			if ( empty( $plan->data['holds_edits'] ) ) {
				$fields['approve_published_edits'] = false;
			}
			if ( $fields ) {
				Upgrade::migrated( $this->id(), $this->label(), $fields );
			}
		}
		$report->set_section( Plan::SECTION_SETTINGS, __( 'Settings', 'site-switchboard' ), count( $values ), $same, true );
	}

	private function run_tools( Plan $plan, Report $report ): void {
		$disable = (array) $plan->data['disable'];
		$bridge  = $plan->data['bridge'];
		$current = (array) Settings::get( 'disabled_abilities' );
		$added   = array_values( array_diff( $disable, $current ) );

		$changed = $added ? count( $added ) : 0;
		if ( null !== $bridge && (bool) Settings::get( 'bridge_public_abilities' ) !== $bridge ) {
			++$changed;
		}

		if ( ! $report->dry_run && ( $added || null !== $bridge ) ) {
			$values = array( 'disabled_abilities' => array_merge( $current, $added ) );
			if ( null !== $bridge ) {
				$values['bridge_public_abilities'] = $bridge;
			}
			Settings::update( $values );
			if ( $added ) {
				Upgrade::migrated( $this->id(), $this->label(), array( 'deny' => $added ) );
			}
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

		$batch    = max( 10, min( self::MAX_BATCH, (int) ( $options['batch_size'] ?? self::DEFAULT_BATCH ) ) );
		$limit    = (int) ( $options['time_limit'] ?? 0 );
		$deadline = $limit > 0 ? time() + $limit : 0;
		$cutoff   = $this->cutoff( (int) Settings::get( 'audit_retention_days' ) );

		$imported = 0;
		$skipped  = 0;
		$complete = true;

		$activity = $this->import_activity( $batch, $deadline, $cutoff );
		$imported += $activity['imported'];
		$skipped  += $activity['skipped'];
		$complete  = $complete && $activity['complete'];

		$changes = array(
			'imported' => 0,
			'skipped'  => 0,
			'undoable' => 0,
			'complete' => false,
		);
		if ( ! $deadline || time() < $deadline ) {
			$changes   = $this->import_changes( $batch, $deadline );
			$imported += $changes['imported'];
			$skipped  += $changes['skipped'];
		}
		$complete = $complete && $changes['complete'];

		if ( $changes['undoable'] > 0 ) {
			/* translators: %d: number of changes */
			$notes[] = sprintf( _n( '%d imported change can be undone from Activity.', '%d imported changes can be undone from Activity.', $changes['undoable'], 'site-switchboard' ), $changes['undoable'] );
		}
		if ( ! $complete ) {
			$notes[] = __( 'Stopped at the time limit. Run it again to continue where it left off.', 'site-switchboard' );
		}
		$report->set_section( Plan::SECTION_HISTORY, __( 'History', 'site-switchboard' ), $imported, $skipped, $complete, $notes );
	}

	/**
	 * @return array{imported:int,skipped:int,complete:bool}
	 */
	private function import_activity( int $batch, int $deadline, string $cutoff ): array {
		global $wpdb;
		$result = array(
			'imported' => 0,
			'skipped'  => 0,
			'complete' => true,
		);
		if ( ! $this->table_exists( 'audit_log' ) ) {
			return $result;
		}
		$table = $this->table( 'audit_log' );
		$last  = (int) State::value( self::ID, 'activity_last_id', 0 );

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IP addresses are left out of the column list on purpose.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, tool_name, arguments, result_status, auth_source, wp_user_id, duration_ms, error_message, created_at FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $last, $batch ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}

			$sessions = array();
			foreach ( $rows as $row ) {
				$sessions[] = Importer::session_id( self::ID, 'a' . $row['id'] );
			}
			$existing = Importer::existing_audit_sessions( $sessions );

			foreach ( $rows as $row ) {
				$session = Importer::session_id( self::ID, 'a' . $row['id'] );
				if ( ( '' !== $cutoff && (string) $row['created_at'] < $cutoff ) || isset( $existing[ $session ] ) ) {
					++$result['skipped'];
				} elseif ( Importer::insert_audit( $this->audit_row( $row, $session ) ) ) {
					++$result['imported'];
				} else {
					++$result['skipped'];
				}
				$last = max( $last, (int) $row['id'] );
			}
			State::update( self::ID, array( 'activity_last_id' => $last ) );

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
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function audit_row( array $row, string $session ): array {
		$data = array(
			'tool'      => self::normalize_tool( (string) $row['tool_name'] ),
			'status'    => sanitize_key( (string) $row['result_status'] ),
			'source'    => self::ID,
			'source_id' => (int) $row['id'],
		);
		if ( null !== $row['auth_source'] && '' !== $row['auth_source'] ) {
			$data['auth'] = sanitize_key( (string) $row['auth_source'] );
		}
		if ( null !== $row['duration_ms'] ) {
			$data['duration_ms'] = (int) $row['duration_ms'];
		}
		$arguments = Scrub::arguments( (string) $row['arguments'] );
		if ( '' !== $arguments ) {
			$data['arguments'] = $arguments;
		}
		if ( ! empty( $row['error_message'] ) ) {
			$data['error'] = Scrub::text( (string) $row['error_message'] );
		}
		return array(
			'session_id' => $session,
			'source'     => self::ID,
			'user_id'    => (int) $row['wp_user_id'],
			'data'       => $data,
			'created_at' => (string) $row['created_at'],
		);
	}

	/**
	 * @return array{imported:int,skipped:int,undoable:int,complete:bool}
	 */
	private function import_changes( int $batch, int $deadline ): array {
		global $wpdb;
		$result = array(
			'imported' => 0,
			'skipped'  => 0,
			'undoable' => 0,
			'complete' => true,
		);
		if ( ! $this->table_exists( 'change_log' ) ) {
			return $result;
		}
		$table = $this->table( 'change_log' );
		$last  = (int) State::value( self::ID, 'changes_last_id', 0 );

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IP addresses are left out of the column list on purpose.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, audit_id, wp_user_id, tool_name, action, object_type, object_id, object_subtype, before_value, after_value, truncated, created_at FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $last, $batch ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}

			$mapped   = array();
			$sessions = array();
			foreach ( $rows as $row ) {
				$mapped[ (int) $row['id'] ] = $this->change_row( $row );
				$sessions[]                 = $mapped[ (int) $row['id'] ]['session_id'];
			}
			$existing = Importer::existing_changes( array_values( array_unique( $sessions ) ) );

			foreach ( $rows as $row ) {
				$change = $mapped[ (int) $row['id'] ];
				$key    = Importer::change_key( $change );
				if ( isset( $existing[ $key ] ) ) {
					++$result['skipped'];
				} elseif ( Importer::insert_change( $change ) ) {
					++$result['imported'];
					$result['undoable'] += Importer::READ_ONLY === $change['object_type'] ? 0 : 1;
					$existing[ $key ]    = true;
				} else {
					++$result['skipped'];
				}
				$last = max( $last, (int) $row['id'] );
			}
			State::update( self::ID, array( 'changes_last_id' => $last ) );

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
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function change_row( array $row ): array {
		$session = Importer::session_id( self::ID, $row['audit_id'] ? 'a' . $row['audit_id'] : 'c' . $row['id'] );
		$base    = array(
			'session_id' => $session,
			'source'     => self::ID,
			'user_id'    => (int) $row['wp_user_id'],
			'ability'    => mb_substr( self::normalize_tool( (string) $row['tool_name'] ), 0, 191 ),
			'created_at' => (string) $row['created_at'],
		);

		$option = $this->undoable_option( $row );
		if ( null !== $option ) {
			return $base + array(
				'object_type' => 'option',
				'object_id'   => $option['name'],
				'before'      => wp_json_encode(
					array(
						'exists' => true,
						'value'  => $option['before'],
					)
				),
				'after'       => wp_json_encode(
					array(
						'exists' => true,
						'value'  => $option['after'],
					)
				),
			);
		}

		$id = (string) $row['object_id'];
		return $base + array(
			'object_type' => Importer::READ_ONLY,
			'object_id'   => mb_substr( $row['object_type'] . ':' . $id, 0, 191 ),
			'before'      => $this->snapshot( $row['before_value'] ),
			'after'       => $this->snapshot( $row['after_value'] ),
		);
	}

	/**
	 * Only an option change that Easy MCP AI stored whole, on an option this
	 * plugin could change itself, can be put back by the Journal.
	 *
	 * @param array<string,mixed> $row
	 * @return array{name:string,before:mixed,after:mixed}|null
	 */
	private function undoable_option( array $row ): ?array {
		$name = (string) $row['object_id'];
		if ( 'option' !== $row['object_type'] || 'update' !== $row['action'] || ! empty( $row['truncated'] ) || (string) $row['object_subtype'] !== $name || ! in_array( $name, SiteSettings::writable(), true ) ) {
			return null;
		}
		$before_raw = (string) $row['before_value'];
		$after_raw  = (string) $row['after_value'];
		if ( false !== strpos( $before_raw . $after_raw, '[REDACTED]' ) ) {
			return null;
		}
		$before = json_decode( $before_raw, true );
		$after  = json_decode( $after_raw, true );
		foreach ( array( $before, $after ) as $payload ) {
			if ( ! is_array( $payload ) || ( $payload['name'] ?? null ) !== $name || ! array_key_exists( 'value', $payload ) || ! is_scalar( $payload['value'] ) ) {
				return null;
			}
		}
		return array(
			'name'   => $name,
			'before' => $before['value'],
			'after'  => $after['value'],
		);
	}

	/**
	 * @param mixed $raw
	 */
	private function snapshot( $raw ): string {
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
