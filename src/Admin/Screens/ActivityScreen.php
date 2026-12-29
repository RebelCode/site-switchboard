<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\Menus;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Abilities\TermSeo;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsEntries;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsGravityEntries;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsWrites;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

final class ActivityScreen {

	private const PER_PAGE = 10;

	public const REPORT_TRANSIENT = 'site_switchboard_undo_report_';

	/** @var array<int,array<string,mixed>>|null */
	private static ?array $report = null;

	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$total    = self::session_count();
		$sessions = self::sessions( $paged );

		Screens::header( __( 'Activity', 'site-switchboard' ) );
		echo '<p class="description">' . esc_html__( 'Every change an AI agent made, grouped by session. Undo one change or a whole session.', 'site-switchboard' ) . '</p>';
		self::$report = null;
		self::skipped_report();

		if ( ! $sessions ) {
			echo '<div class="site-switchboard-empty"><p>' . esc_html__( 'No changes yet. When an AI agent changes something on this site, it shows up here.', 'site-switchboard' ) . '</p></div>';
			Screens::footer();
			return;
		}

		$changes = self::changes_for( wp_list_pluck( $sessions, 'session_id' ) );
		self::prime_posts( $changes );
		foreach ( $sessions as $index => $session ) {
			self::session( $session, $changes[ $session['session_id'] ] ?? array(), 0 === $index && 1 === $paged );
		}

		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'current'   => $paged,
						'total'     => $pages,
						'prev_text' => '&lsaquo;',
						'next_text' => '&rsaquo;',
					)
				)
			);
			echo '</div></div>';
		}
		Screens::footer();
	}

	/**
	 * @param array<string,mixed>            $session
	 * @param array<int,array<string,mixed>> $changes
	 */
	private static function session( array $session, array $changes, bool $open ): void {
		$total  = (int) $session['changes'];
		$undone = (int) $session['undone'];
		$locked = (int) $session['locked_rows'];
		$sid    = (string) $session['session_id'];

		echo '<details class="site-switchboard-session"' . ( $open ? ' open' : '' ) . '>';
		echo '<summary><span class="site-switchboard-session-main">';
		echo '<strong>' . esc_html( Screens::client_label( (string) $session['client_id'], (int) $session['user_id'] ) ) . '</strong>';
		$user = Screens::user_label( (int) $session['user_id'] );
		if ( '' !== $user ) {
			echo ' <span class="site-switchboard-muted">' . esc_html( $user ) . '</span>';
		}
		echo '</span><span class="site-switchboard-session-meta">';
		echo wp_kses_post( Screens::time_html( (string) $session['started'] ) );
		if ( $session['started'] !== $session['ended'] ) {
			echo ' &ndash; ' . wp_kses_post( Screens::time_html( (string) $session['ended'] ) );
		}
		echo '</span><span class="site-switchboard-session-count">';
		/* translators: %d: number of changes */
		echo esc_html( sprintf( _n( '%d change', '%d changes', $total, 'site-switchboard' ), $total ) );
		if ( $undone > 0 ) {
			/* translators: %d: number of undone changes */
			echo ' <span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html( sprintf( __( '%d undone', 'site-switchboard' ), $undone ) ) . '</span>';
		}
		echo '</span></summary>';

		echo '<div class="site-switchboard-session-body">';
		if ( '' !== $sid ) {
			echo '<div class="site-switchboard-session-actions">';
			echo '<code class="site-switchboard-session-id" title="' . esc_attr__( 'Session id', 'site-switchboard' ) . '">' . esc_html( Screens::shorten( $sid, 40 ) ) . '</code>';
			if ( $undone + $locked < $total ) {
				Screens::form_open( Actions::UNDO_SESSION, 'site-switchboard-inline' );
				echo '<input type="hidden" name="session_id" value="' . esc_attr( $sid ) . '">';
				echo '<button type="submit" class="button" data-site-switchboard-confirm="' . esc_attr__( 'Undo every change in this session? Newest changes are undone first.', 'site-switchboard' ) . '">' . esc_html__( 'Undo whole session', 'site-switchboard' ) . '</button>';
				echo '</form>';
			}
			echo '</div>';
		}

		foreach ( $changes as $change ) {
			self::change( $change );
		}
		echo '</div></details>';
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private static function change( array $change ): void {
		$undone   = ! empty( $change['undone_at'] );
		$imported = Importer::is_imported_client( (string) $change['client_id'] );
		echo '<div class="site-switchboard-change' . ( $undone ? ' is-undone' : '' ) . '">';
		echo '<div class="site-switchboard-change-head"><span class="site-switchboard-change-title">';
		echo '<code>' . wp_kses_post( Screens::breakable( (string) $change['ability'] ) ) . '</code> ';
		echo esc_html( self::object_label( $change ) );
		if ( $imported ) {
			echo ' <span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html__( 'Imported', 'site-switchboard' ) . '</span>';
		}
		if ( Journal::BRIDGED === $change['object_type'] && ! empty( ( (array) json_decode( (string) $change['after'], true ) )['failed'] ) ) {
			echo ' <span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html__( 'Failed', 'site-switchboard' ) . '</span>';
		}
		echo '</span><span class="site-switchboard-muted">' . wp_kses_post( Screens::time_html( (string) $change['created_at'] ) ) . '</span></div>';

		echo '<div class="site-switchboard-diff">' . wp_kses( Diff::render( $change ), Diff::allowed_html() ) . '</div>';

		echo '<div class="site-switchboard-change-foot">';
		if ( Importer::READ_ONLY === $change['object_type'] ) {
			echo '<span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html__( 'Imported, not undoable', 'site-switchboard' ) . '</span>';
		} elseif ( Journal::BRIDGED === $change['object_type'] ) {
			echo '<span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html__( 'Another plugin\'s tool, not undoable', 'site-switchboard' ) . '</span>';
		} elseif ( ! $undone && ! Packs::can_undo( (string) $change['object_type'] ) ) {
			echo '<span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html__( 'Recorded, not undoable', 'site-switchboard' ) . '</span>';
		} elseif ( $undone ) {
			/* translators: %s: how long ago the change was undone */
			echo '<span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html( sprintf( __( 'Undone %s', 'site-switchboard' ), Screens::age( (string) $change['undone_at'] ) ) ) . '</span>';
		} elseif ( self::is_conflict( (int) $change['id'] ) ) {
			echo '<p class="site-switchboard-conflict">' . esc_html__( 'This was changed again after the agent\'s edit, by a person or a later change. Undoing it puts back the version from before the agent\'s edit and overwrites the newer one.', 'site-switchboard' ) . '</p>';
			Screens::form_open( Actions::UNDO_CHANGE, 'site-switchboard-inline' );
			echo '<input type="hidden" name="change_id" value="' . (int) $change['id'] . '">';
			echo '<input type="hidden" name="force" value="1">';
			echo '<button type="submit" class="button button-secondary" data-site-switchboard-confirm="' . esc_attr__( 'Overwrite the newer version with the one from before the agent\'s edit?', 'site-switchboard' ) . '">' . esc_html__( 'Force undo', 'site-switchboard' ) . '</button></form>';
		} else {
			Screens::form_open( Actions::UNDO_CHANGE, 'site-switchboard-inline' );
			echo '<input type="hidden" name="change_id" value="' . (int) $change['id'] . '">';
			echo '<button type="submit" class="button button-secondary">' . esc_html__( 'Undo this change', 'site-switchboard' ) . '</button></form>';
		}
		echo '</div></div>';
	}

	private static function is_conflict( int $change_id ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: picks which change shows the Force undo button, which posts its own nonce.
		if ( isset( $_GET['site_switchboard_conflict'] ) && absint( wp_unslash( $_GET['site_switchboard_conflict'] ) ) === $change_id ) {
			return true;
		}
		foreach ( self::report() as $item ) {
			if ( (int) $item['change_id'] === $change_id && Journal::ERROR_CHANGED_SINCE === $item['reason'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the last session undo by this user left alone. Read once, then gone.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function report(): array {
		if ( null === self::$report ) {
			$key          = self::REPORT_TRANSIENT . get_current_user_id();
			$report       = get_transient( $key );
			self::$report = is_array( $report ) ? $report : array();
			if ( self::$report ) {
				delete_transient( $key );
			}
		}
		return self::$report;
	}

	private static function skipped_report(): void {
		$report = self::report();
		if ( ! $report ) {
			return;
		}
		$reasons = array(
			Journal::ERROR_CHANGED_SINCE    => __( 'changed again after the agent\'s edit, so undoing it would overwrite the newer version. Use Force undo on the change to overwrite it anyway.', 'site-switchboard' ),
			Journal::ERROR_RESTORE_FAILED   => __( 'could not be put back.', 'site-switchboard' ),
			Journal::ERROR_CODE_IN_USE      => __( 'could not be put back because another coupon now uses its code.', 'site-switchboard' ),
			Journal::ERROR_CODE_NOT_ALLOWED => __( 'would put back code, such as a script, that your account may not place.', 'site-switchboard' ),
			Journal::ERROR_NOT_REVERSIBLE   => __( 'was made by another plugin\'s tool, which this plugin can record but not reverse. Undo it in that plugin if needed.', 'site-switchboard' ),
		);
		$reasons[ Journal::ERROR_BUSY ]               = __( 'was being changed by an agent at that moment, so it was left in place. Try again in a few seconds.', 'site-switchboard' );
		$reasons[ Journal::ERROR_TRASH_OFF ]          = __( 'was left in place. The Trash is turned off on this site, so undoing it would delete it for good.', 'site-switchboard' );
		$reasons[ Journal::ERROR_COUPON_PUBLISHED ]   = __( 'could not be fully put back. The coupon is still published, so shoppers can use it.', 'site-switchboard' );
		$reasons[ Journal::ERROR_COUPON_SCHEDULED ]   = __( 'could not be fully put back. The coupon is scheduled and goes live on its date.', 'site-switchboard' );
		$reasons[ Journal::ERROR_COUPON_UNPUBLISHED ] = __( 'could not be fully put back. The coupon is not published, so shoppers cannot use it.', 'site-switchboard' );
		echo '<div class="site-switchboard-undo-report"><p><strong>' . esc_html__( 'Left alone by the session undo:', 'site-switchboard' ) . '</strong></p><ul>';
		foreach ( $report as $item ) {
			$reason = $reasons[ (string) ( $item['reason'] ?? '' ) ] ?? $reasons[ Journal::ERROR_RESTORE_FAILED ];
			$live   = Journal::ERROR_COUPON_SCHEDULED === ( $item['reason'] ?? '' ) ? get_post_timestamp( (int) $item['object_id'] ) : false;
			if ( $live ) {
				/* translators: %s: date and time */
				$reason = sprintf( __( 'could not be fully put back. The coupon is scheduled and goes live on %s.', 'site-switchboard' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $live ) );
			}
			printf(
				'<li><code>%1$s</code> %2$s (#%3$d): %4$s</li>',
				wp_kses_post( Screens::breakable( (string) ( $item['ability'] ?? '' ) ) ),
				esc_html( self::object_label( array( 'object_type' => (string) ( $item['object_type'] ?? '' ), 'object_id' => (string) ( $item['object_id'] ?? '' ) ) ) ),
				(int) ( $item['change_id'] ?? 0 ),
				esc_html( $reason )
			);
		}
		echo '</ul></div>';
	}

	/** @var array<string,string> */
	private static array $gone_names = array();

	/**
	 * @param array<string,array<int,array<string,mixed>>> $changes
	 */
	private static function prime_posts( array $changes ): void {
		$ids = array();
		foreach ( array_merge( array(), ...array_values( $changes ) ) as $change ) {
			if ( in_array( $change['object_type'], array( 'post', 'elementor_page', 'woo_product', 'woo_coupon' ), true ) ) {
				$ids[] = (int) $change['object_id'];
			}
		}
		_prime_post_caches( $ids, false, false );
		self::$gone_names = self::gone_names( $changes );
	}

	/**
	 * What the journal holds of the name of each product and coupon that no
	 * longer exists. An edit records only the fields it changed, so the name
	 * may be in another change than the one shown.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $changes
	 * @return array<string,string> Name by object type and id.
	 */
	private static function gone_names( array $changes ): array {
		global $wpdb;
		$gone = array();
		foreach ( array_merge( array(), ...array_values( $changes ) ) as $change ) {
			if ( in_array( $change['object_type'], array( 'woo_product', 'woo_coupon' ), true ) && null === get_post( (int) $change['object_id'] ) ) {
				$gone[] = (string) $change['object_id'];
			}
		}
		if ( ! $gone ) {
			return array();
		}
		$gone         = array_values( array_unique( $gone ) );
		$placeholders = implode( ',', array_fill( 0, count( $gone ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of ids.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT object_type, object_id, `before`, `after` FROM %i WHERE object_type IN ('woo_product','woo_coupon') AND object_id IN ({$placeholders}) ORDER BY id", Schema::table( 'changes' ), ...$gone ), ARRAY_A );
		$names = array();
		foreach ( (array) $rows as $row ) {
			foreach ( array( 'before', 'after' ) as $side ) {
				$stored = json_decode( (string) $row[ $side ], true );
				$name   = (string) ( $stored[ 'woo_coupon' === $row['object_type'] ? 'code' : 'name' ] ?? '' );
				if ( '' !== $name ) {
					$names[ $row['object_type'] . ':' . $row['object_id'] ] = $name;
				}
			}
		}
		return $names;
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private static function object_label( array $change ): string {
		$id = (string) $change['object_id'];
		if ( 'elementor_kit' === $change['object_type'] ) {
			return __( 'on the Elementor site style', 'site-switchboard' );
		}
		if ( in_array( $change['object_type'], array( 'post', 'elementor_page' ), true ) ) {
			$title = get_the_title( (int) $id );
			/* translators: 1: post id, 2: post title */
			return '' !== $title ? sprintf( __( 'on post #%1$s "%2$s"', 'site-switchboard' ), $id, Screens::shorten( $title, 60 ) ) : sprintf( __( 'on post #%s', 'site-switchboard' ), $id );
		}
		if ( in_array( $change['object_type'], array( 'woo_product', 'woo_coupon' ), true ) ) {
			$coupon = 'woo_coupon' === $change['object_type'];
			$name   = get_the_title( (int) $id );
			$name   = Screens::shorten( '' !== $name ? $name : ( self::$gone_names[ $change['object_type'] . ':' . $id ] ?? '' ), 60 );
			if ( $coupon ) {
				/* translators: 1: coupon id, 2: coupon code */
				return '' !== $name ? sprintf( __( 'on coupon #%1$s "%2$s"', 'site-switchboard' ), $id, $name ) : sprintf( __( 'on coupon #%s', 'site-switchboard' ), $id );
			}
			/* translators: 1: product id, 2: product name */
			return '' !== $name ? sprintf( __( 'on product #%1$s "%2$s"', 'site-switchboard' ), $id, $name ) : sprintf( __( 'on product #%s', 'site-switchboard' ), $id );
		}
		if ( FormsWrites::is_form_type( (string) $change['object_type'] ) ) {
			$name = Screens::shorten( FormsWrites::title( $change['object_type'], (int) $id ), 60 );
			/* translators: 1: form id, 2: form title */
			return '' !== $name ? sprintf( __( 'on form #%1$s "%2$s"', 'site-switchboard' ), $id, $name ) : sprintf( __( 'on form #%s', 'site-switchboard' ), $id );
		}
		if ( FormsGravityEntries::TYPE === $change['object_type'] ) {
			/* translators: %s: entry id */
			return sprintf( __( 'on form entry #%s', 'site-switchboard' ), $id );
		}
		if ( FormsEntries::BATCH_TYPE === $change['object_type'] ) {
			/* translators: %s: form id */
			return sprintf( __( 'on entries of form #%s', 'site-switchboard' ), $id );
		}
		if ( SiteGuide::TYPE === $change['object_type'] ) {
			/* translators: %s: "Site guide" or "Change notes" */
			return sprintf( __( 'on %s', 'site-switchboard' ), SiteGuide::label( $id ) );
		}
		if ( 'template' === $change['object_type'] ) {
			list( $kind, $template ) = array_pad( explode( '|', $id, 2 ), 2, '' );
			/* translators: %s: theme and template slug, such as theme//single */
			return sprintf( 'wp_template_part' === $kind ? __( 'on template part "%s"', 'site-switchboard' ) : __( 'on template "%s"', 'site-switchboard' ), $template );
		}
		if ( 'global_styles' === $change['object_type'] ) {
			/* translators: %s: theme folder name */
			return sprintf( __( 'on the styles of the theme "%s"', 'site-switchboard' ), $id );
		}
		if ( 'menu_location' === $change['object_type'] ) {
			/* translators: %s: menu location name */
			return sprintf( __( 'on menu location "%s"', 'site-switchboard' ), Menus::location_label( $id ) );
		}
		if ( 'term_seo' === $change['object_type'] ) {
			/* translators: %s: term name */
			return sprintf( __( 'on the SEO fields of "%s"', 'site-switchboard' ), TermSeo::term_name( $id ) );
		}
		if ( Journal::BRIDGED === $change['object_type'] ) {
			/* translators: %s: slug of the plugin that registered the ability */
			return sprintf( __( 'through %s', 'site-switchboard' ), $id );
		}
		if ( Importer::READ_ONLY === $change['object_type'] ) {
			/* translators: %s: object reference such as post:42 */
			return sprintf( __( 'on %s', 'site-switchboard' ), $id );
		}
		/* translators: 1: object type, 2: object id */
		return sprintf( __( 'on %1$s %2$s', 'site-switchboard' ), (string) $change['object_type'], $id );
	}

	private static function session_count(): int {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT session_id) FROM %i', $table ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function sessions( int $paged ): array {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT session_id, MIN(client_id) AS client_id, MIN(user_id) AS user_id, MIN(created_at) AS started, MAX(created_at) AS ended, COUNT(*) AS changes, SUM(undone_at IS NOT NULL) AS undone, SUM(object_type IN (\'imported\', \'bridged\')) AS locked_rows FROM %i GROUP BY session_id ORDER BY MAX(id) DESC LIMIT %d OFFSET %d',
				$table,
				self::PER_PAGE,
				( $paged - 1 ) * self::PER_PAGE
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array<int,string> $session_ids
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public static function changes_for( array $session_ids ): array {
		global $wpdb;
		if ( ! $session_ids ) {
			return array();
		}
		$table        = Schema::table( 'changes' );
		$placeholders = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the placeholder list is built from the number of session ids.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE session_id IN ({$placeholders}) ORDER BY id DESC", $table, ...$session_ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['session_id'] ][] = $row;
		}
		return $out;
	}
}
