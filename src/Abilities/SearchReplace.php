<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

final class SearchReplace {

	public const RUN = 'site-switchboard/search-replace-run';

	private const SNIPPET = 160;

	private const PREVIEWS_PER_HOUR = 20;

	private const CONTENT_TABLES = 'posts|comments|terms|term_taxonomy|term_relationships|links';

	private const ROW_UNDO_BYTES = 4194304;

	public static function active(): bool {
		return class_exists( '\Swapline\Api' ) && class_exists( '\Swapline\Plugin' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$properties = array(
			'search'           => array(
				'type'        => 'string',
				'description' => __( 'Text to find.', 'site-switchboard' ),
			),
			'replace'          => array(
				'type'        => 'string',
				'description' => __( 'Replacement text.', 'site-switchboard' ),
			),
			'tables'           => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Table names to search. Leave out to search the content tables (posts, comments, terms and links). Naming tables, such as the postmeta or options table, needs the site owner\'s approval.', 'site-switchboard' ),
			),
			'case_insensitive' => array( 'type' => 'boolean' ),
			'regex'            => array(
				'type'        => 'boolean',
				'description' => __( 'Treat search as a regular expression.', 'site-switchboard' ),
			),
			'skip_guid'        => array(
				'type'    => 'boolean',
				'default' => true,
			),
		);

		return array(
			'api_version' => 1,
			'label'       => __( 'Swapline search and replace', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'Preview and run a database-wide find and replace with Swapline.', 'site-switchboard' ),
			'requires'    => array(
				'plugin' => array( 'swapline/swapline.php', 'swapline-api/swapline.php' ),
				'name'   => 'Swapline',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'admin' ),
			'skills'      => array(
				__( 'Run search-replace-preview first and show the user the matches. search-replace-run always waits for the site owner\'s approval.', 'site-switchboard' ),
			),
			'restore'     => array(
				'search_replace' => array(
					'restore'  => static function ( string $backup, $before ): bool {
						return self::restore( false, $backup, $before );
					},
					'snapshot' => static function ( string $backup, array $change ) {
						return self::current( $change );
					},
				),
			),
			'abilities'   => array(
				'search-replace-preview' => array(
					'label'       => __( 'Preview a site-wide search and replace', 'site-switchboard' ),
					'description' => __( 'Dry run of a find and replace, run by Swapline, which rebuilds serialized data and JSON correctly. Searches the same tables search-replace-run would and lists them in searched_tables. Reports the matching rows and replacements per table and a few before/after samples. Nothing is changed.', 'site-switchboard' ),
					'category'    => Registry::CATEGORY_SITE,
					'input'       => array_merge(
						$properties,
						array(
							'samples' => array(
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => 20,
								'default' => 5,
							),
						)
					),
					'required'    => array( 'search', 'replace' ),
					'execute'     => array( __CLASS__, 'preview' ),
					'permission'  => array( __CLASS__, 'can_use' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'search-replace-run'     => array(
					'label'        => __( 'Run a site-wide search and replace', 'site-switchboard' ),
					'description'  => __( 'Find and replace with Swapline, in the same tables as search-replace-preview, listed in searched_tables. Always waits for the site owner\'s approval. The tables that contain a match are backed up first, and nothing changes if the backup fails. Undo puts back exactly the values the run changed, and is refused when any of them changed again since. Use search-replace-preview first.', 'site-switchboard' ),
					'category'     => Registry::CATEGORY_SITE,
					'input'        => $properties,
					'required'     => array( 'search', 'replace' ),
					'execute'      => array( __CLASS__, 'run' ),
					'permission'   => array( __CLASS__, 'can_use' ),
					'risk'         => 'destructive',
					'object_type'  => 'search_replace',
					'self_guarded' => true,
				),
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_use( $input = null ): bool {
		return current_user_can( 'manage_options' ) && current_user_can( \Swapline\Plugin::capability() );
	}

	private const CREDENTIAL_PREFIXES = array( 'sk_live', 'sk_test', 'rk_live', 'rk_test', 'pk_live', 'ghp_', 'gho_', 'ghs_', 'github_pat', 'xox', 'AKIA', 'ASIA', 'AIza', 'eyJ', '-----BEGIN' );

	/**
	 * Tables with posts, comments, terms and links, on every site of a network.
	 */
	private static function table_pattern( string $names ): string {
		global $wpdb;
		return '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?(' . $names . ')$/';
	}

	/**
	 * Preview and run share this, so both always cover the same tables: the
	 * named ones, else the content tables.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function swapline_input( array $input ): array {
		$input = array_intersect_key( $input, array_flip( array( 'search', 'replace', 'tables', 'case_insensitive', 'regex', 'skip_guid', 'samples' ) ) );
		if ( empty( $input['tables'] ) ) {
			$pattern = self::table_pattern( self::CONTENT_TABLES );
			$names   = array();
			foreach ( array_keys( \Swapline\Database\Tables::all() ) as $name ) {
				if ( 1 === preg_match( $pattern, (string) $name ) ) {
					$names[] = (string) $name;
				}
			}
			$input['tables'] = $names;
		}
		$input['tables'] = array_values( array_map( 'strval', (array) $input['tables'] ) );
		return $input;
	}

	/**
	 * Probing for credentials by prefix through match counts or samples is refused.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function looks_like_probe( array $input ): bool {
		$search = (string) ( $input['search'] ?? '' );
		if ( Redact::mask( $search ) !== $search ) {
			return true;
		}
		foreach ( self::CREDENTIAL_PREFIXES as $prefix ) {
			if ( false !== stripos( $search, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Naming tables or using a regular expression can reach credentials, so those go through approval.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function needs_approval( array $input ): bool {
		return ! empty( $input['tables'] ) || ! empty( $input['regex'] );
	}

	/**
	 * Match counts per table are a side channel for values that can't be searched for directly, so a connection that keeps previewing is asked to get approval.
	 */
	private static function previews_used_up(): bool {
		$context = Context::current();
		$key     = 'site_switchboard_sr_prev_' . md5( get_current_user_id() . '|' . ( $context ? $context->client_id() : '' ) );
		$count   = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, HOUR_IN_SECONDS );
		return $count > self::PREVIEWS_PER_HOUR;
	}

	/**
	 * Every table this plugin has created, found by name so new tables are covered.
	 *
	 * @param array<int,string> $tables
	 * @return array<int,string>
	 */
	public static function exclude_own_tables( $tables ): array {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) as $name ) {
			if ( 1 === preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+_)?site_switchboard_/', (string) $name ) ) {
				$tables[] = (string) $name;
			}
		}
		return array_values( array_unique( array_merge( (array) $tables, array( Schema::table( 'changes' ) ) ) ) );
	}

	/**
	 * @param callable():mixed $job
	 * @return mixed
	 */
	private static function without_own_tables( callable $job ) {
		add_filter( 'swapline_excluded_tables', array( __CLASS__, 'exclude_own_tables' ) );
		try {
			return $job();
		} finally {
			remove_filter( 'swapline_excluded_tables', array( __CLASS__, 'exclude_own_tables' ) );
		}
	}

	/**
	 * A short stretch of the value around the first change.
	 */
	private static function window( string $value, int $at ): string {
		$start  = max( 0, $at - 120 );
		$window = mb_scrub( substr( $value, $start, 400 ) );
		if ( $start > 0 ) {
			$window = (string) preg_replace( '/^[^\s"\'=,:;&\/?<>(){}\[\]]*/', '', $window );
		}
		return $window;
	}

	/**
	 * The before and after text of a change. Both values are masked in full before a window is cut, so a credential
	 * cannot be split by the window. When either holds anything credential-shaped, only the masked before text is shown,
	 * because the leftovers of a partly replaced secret would otherwise show in the after text.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function snippets( string $before, string $after ): array {
		$masked_before = Redact::mask( $before );
		$masked_after  = Redact::mask( $after );
		if ( $masked_before !== $before || $masked_after !== $after ) {
			$at = strpos( $masked_before, '[redacted]' );
			return array( mb_substr( self::window( $masked_before, false === $at ? 0 : $at ), 0, self::SNIPPET ), __( '[hidden: the text contains credential-like values]', 'site-switchboard' ) );
		}
		$at = strspn( $before ^ $after, "\0" );
		return array( mb_substr( self::window( $before, $at ), 0, self::SNIPPET ), mb_substr( self::window( $after, $at ), 0, self::SNIPPET ) );
	}

	/**
	 * Options and meta tables exist for every site; a row named like a secret is never sampled.
	 *
	 * @param array<string,mixed> $sample
	 */
	private static function sample_is_sensitive( array $sample, bool $masking = false ): bool {
		global $wpdb;
		$table = (string) $sample['table'];
		if ( 1 !== preg_match( self::table_pattern( 'options|postmeta|termmeta|commentmeta|usermeta|sitemeta|users' ), $table, $found ) ) {
			return false;
		}
		$kind = $found[2];
		if ( 'users' === $kind ) {
			return true;
		}
		$columns = 'options' === $kind ? array( 'option_name', 'option_id' ) : array( 'meta_key', 'usermeta' === $kind ? 'umeta_id' : 'meta_id' );
		$id      = $sample['row'][ $columns[1] ] ?? null;
		if ( null === $id ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s', $columns[0], $table, $columns[1], (string) $id ) );
		return null === $name || PostMeta::looks_secret( (string) $name ) || 0 === strpos( (string) $name, 'site_switchboard_' ) || 'session_tokens' === $name
			|| ( $masking && 'options' !== $kind && Redact::is_contact_meta_key( (string) $name ) );
	}

	/**
	 * With contact details hidden, only tables known to hold no contact
	 * columns show counts or samples. Anything else, comments and users
	 * included, are left out whether or not they matched.
	 *
	 * @param array<string,array<string,int>> $tables
	 * @return array<string,array<string,int>>
	 */
	private static function visible_tables( array $tables ): array {
		if ( Redact::shares_contact_details() ) {
			return $tables;
		}
		$pattern = self::table_pattern( 'posts|terms|term_taxonomy|term_relationships|links|options' );
		$shown   = array();
		foreach ( $tables as $name => $counts ) {
			if ( 1 === preg_match( $pattern, (string) $name ) ) {
				$shown[ $name ] = $counts;
			}
		}
		return $shown;
	}

	private static function table_is_visible( string $table ): bool {
		return Redact::shares_contact_details() || 1 === preg_match( self::table_pattern( 'posts|terms|term_taxonomy|term_relationships|links|options' ), $table );
	}

	/**
	 * @param array<string,array<string,int>> $tables
	 */
	private static function sum_counts( array $tables, string $key ): int {
		$column = array_column( $tables, $key );
		return (int) array_sum( $column );
	}

	/**
	 * @return array<string,string>
	 */
	private static function hidden_note(): array {
		return Redact::shares_contact_details() ? array() : array( 'matches_hidden' => __( 'Matches in comments, users, meta and plugin tables are hidden while contact sharing is off.', 'site-switchboard' ) );
	}

	/**
	 * @param array<string,array<string,int>> $tables
	 * @return array<string,array<string,int>>
	 */
	private static function table_summary( array $tables ): array {
		$out = array();
		foreach ( $tables as $name => $counts ) {
			$out[ $name ] = array(
				'rows'         => (int) $counts['rows_matched'],
				'replacements' => (int) $counts['replacements'],
			);
		}
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function preview( $input = null ) {
		$input = Support::arr( $input );
		if ( self::looks_like_probe( $input ) ) {
			return Support::error( 'credential_search', __( 'Searching for text shaped like a credential is not allowed.', 'site-switchboard' ), 403 );
		}
		if ( Redact::refuses_search( (string) ( $input['search'] ?? '' ) ) ) {
			return Redact::search_refused_error();
		}
		if ( ! empty( $input['regex'] ) && ! Redact::shares_contact_details() ) {
			return Redact::regex_refused_error();
		}
		if ( self::needs_approval( $input ) || self::previews_used_up() ) {
			$denied = Write::guard( 'site-switchboard/search-replace-preview', $input, true, true );
			if ( $denied ) {
				return $denied;
			}
		}
		$input  = self::swapline_input( $input );
		$result = self::without_own_tables(
			static function () use ( $input ) {
				return \Swapline\Api::preview( $input );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$tables = self::visible_tables( $result['tables'] );
		$samples = array();
		$masking = ! Redact::shares_contact_details();
		foreach ( $result['samples'] as $sample ) {
			if ( ! self::table_is_visible( (string) $sample['table'] ) || self::sample_is_sensitive( $sample, $masking ) ) {
				continue;
			}
			list( $before, $after ) = self::snippets( (string) $sample['before'], (string) $sample['after'] );
			$samples[]              = array(
				'table'  => $sample['table'],
				'row'    => $sample['row'],
				'column' => $sample['column'],
				'before' => Redact::personal( $before, array(), true ),
				'after'  => Redact::personal( $after, array(), true ),
			);
		}

		return array_merge(
			array(
				'rows'            => $masking ? self::sum_counts( $tables, 'rows_matched' ) : (int) $result['totals']['rows_matched'],
				'replacements'    => $masking ? self::sum_counts( $tables, 'replacements' ) : (int) $result['totals']['replacements'],
				'unparsed'        => (int) $result['totals']['failures'],
				'tables'          => (object) self::table_summary( $tables ),
				'searched_tables' => $input['tables'],
				'samples'         => $samples,
			),
			self::hidden_note()
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run( $input = null ) {
		$input = Support::arr( $input );
		if ( Redact::refuses_search( (string) ( $input['search'] ?? '' ) ) ) {
			return Redact::search_refused_error();
		}
		if ( ! empty( $input['regex'] ) && ! Redact::shares_contact_details() ) {
			return Redact::regex_refused_error();
		}
		$denied = Write::guard( self::RUN, $input, true, true );
		if ( $denied ) {
			return $denied;
		}

		$searched = self::swapline_input( $input );
		$result   = self::without_own_tables(
			static function () use ( $searched ) {
				return \Swapline\Api::replace( $searched, true );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( null === $result['run'] ) {
			return array(
				'rows'            => 0,
				'replacements'    => 0,
				'tables'          => (object) array(),
				'searched_tables' => $searched['tables'],
			);
		}
		wp_cache_flush();

		$run     = $result['run'];
		$summary = array(
			'rows'         => (int) $run['totals']['rows_matched'],
			'replacements' => (int) $run['totals']['replacements'],
			'tables'       => array_map( 'strval', array_keys( $run['tables'] ) ),
		);
		$before  = array( 'backup' => $result['backup'] );
		$after   = array_merge( array( 'run' => $run['id'] ), $summary );
		$cells   = self::run_cells( (string) $run['id'] );
		if ( null !== $cells ) {
			$before['cells'] = array();
			$after['cells']  = array();
			foreach ( $cells as $cell ) {
				$where             = array(
					'table'  => $cell['table'],
					'row'    => $cell['row'],
					'column' => $cell['column'],
				);
				$before['cells'][] = $where + array( 'value' => $cell['before'] );
				$after['cells'][]  = $where + array( 'hash' => self::cell_hash( $cell['after'] ) );
			}
		} else {
			$after['checksums'] = self::checksums( $summary['tables'] );
		}
		$change_id = Write::record( self::RUN, 'search_replace', (string) $result['backup'], $before, $after );

		$shown = self::visible_tables( $run['tables'] );
		$counts                 = array(
			'rows'         => Redact::shares_contact_details() ? $summary['rows'] : self::sum_counts( $shown, 'rows_matched' ),
			'replacements' => Redact::shares_contact_details() ? $summary['replacements'] : self::sum_counts( $shown, 'replacements' ),
		);

		return array_merge(
			$counts,
			array(
				'tables'          => (object) self::table_summary( $shown ),
				'searched_tables' => $searched['tables'],
				'change_id'       => $change_id,
			),
			self::hidden_note()
		);
	}

	/**
	 * Every cell the run changed, with its value before, when Swapline still
	 * holds all of them and they fit in the change record. Null means undo
	 * falls back to restoring whole tables.
	 *
	 * @return array<int,array{table:string,row:array<string,string|null>,column:string,before:string,after:string}>|null
	 */
	private static function run_cells( string $run_id ): ?array {
		if ( ! method_exists( '\Swapline\Api', 'changes' ) || ! method_exists( '\Swapline\Api', 'write_cells' ) || ! method_exists( '\Swapline\Api', 'read_cells' ) ) {
			return null;
		}
		$changes = \Swapline\Api::changes( $run_id );
		if ( empty( $changes['complete'] ) || empty( $changes['cells'] ) ) {
			return null;
		}
		/**
		 * The most bytes of earlier values a search-replace change record keeps
		 * so its undo can put back exactly the changed cells. Larger runs are
		 * undone by restoring the backed-up tables.
		 *
		 * @param int $bytes
		 */
		$limit = (int) apply_filters( 'site_switchboard_search_replace_row_undo_bytes', self::ROW_UNDO_BYTES );
		$size  = 0;
		foreach ( $changes['cells'] as $cell ) {
			$size += strlen( (string) $cell['before'] );
		}
		return $size <= $limit ? $changes['cells'] : null;
	}

	private static function cell_hash( ?string $value ): ?string {
		return null === $value ? null : hash( 'sha256', $value );
	}

	/**
	 * @param array<int,string> $tables
	 * @return array<string,string>
	 */
	private static function checksums( array $tables ): array {
		global $wpdb;
		$out = array();
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row           = $wpdb->get_row( $wpdb->prepare( 'CHECKSUM TABLE %i', $table ), ARRAY_A );
			$out[ $table ] = is_array( $row ) ? (string) $row['Checksum'] : '';
		}
		return $out;
	}

	/**
	 * The state of what a run changed, in the shape of its recorded after
	 * value: the hash of every changed cell, or the checksum of every table
	 * when cells weren't kept. A record with neither can't be checked, so it
	 * always reads as changed and needs a forced undo.
	 *
	 * @param array<string,mixed> $change
	 * @return mixed
	 */
	public static function current( array $change ) {
		if ( ! self::active() ) {
			return false;
		}
		$after = json_decode( (string) ( $change['after'] ?? '' ), true );
		if ( ! is_array( $after ) ) {
			return false;
		}
		if ( isset( $after['cells'] ) && is_array( $after['cells'] ) && method_exists( '\Swapline\Api', 'read_cells' ) ) {
			$values = \Swapline\Api::read_cells( $after['cells'] );
			if ( is_wp_error( $values ) ) {
				return array( 'unreadable' => $values->get_error_code() );
			}
			foreach ( $after['cells'] as $i => $cell ) {
				$after['cells'][ $i ]['hash'] = self::cell_hash( $values[ $i ] ?? null );
			}
			return $after;
		}
		if ( isset( $after['checksums'] ) && is_array( $after['checksums'] ) ) {
			$after['checksums'] = self::checksums( array_map( 'strval', array_keys( $after['checksums'] ) ) );
			return $after;
		}
		return array( 'unverifiable' => true );
	}

	/**
	 * @param mixed $restored
	 * @param mixed $before
	 */
	public static function restore( $restored, string $backup, $before ): bool {
		if ( ! self::active() || ! is_array( $before ) || ( $before['backup'] ?? '' ) !== $backup ) {
			return false;
		}
		if ( isset( $before['cells'] ) && is_array( $before['cells'] ) ) {
			if ( ! method_exists( '\Swapline\Api', 'write_cells' ) ) {
				return false;
			}
			$written = \Swapline\Api::write_cells( $before['cells'] );
			wp_cache_flush();
			return ! is_wp_error( $written ) && ( 0 === $written['missing'] || $written['written'] > 0 );
		}
		$done = self::without_own_tables(
			static function () use ( $backup ) {
				return \Swapline\Api::restore( $backup );
			}
		);
		wp_cache_flush();
		return true === $done;
	}
}
