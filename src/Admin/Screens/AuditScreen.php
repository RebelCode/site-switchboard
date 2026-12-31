<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class AuditScreen {

	private const PER_PAGE = 30;

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$filters = AuditQuery::filters(
			array(
				'event'  => isset( $_GET['event'] ) ? sanitize_key( wp_unslash( $_GET['event'] ) ) : '',
				'client' => isset( $_GET['client'] ) ? sanitize_text_field( wp_unslash( $_GET['client'] ) ) : '',
				'user'   => isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0,
				'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
				'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
			)
		);
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$total = AuditQuery::count( $filters );
		$rows  = AuditQuery::rows( $filters, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );

		Screens::header( __( 'Audit log', 'site-switchboard' ) );
		$days = (int) Settings::get( 'audit_retention_days' );
		echo '<p class="description">' . esc_html(
			$days > 0
				/* translators: %d: number of days */
				? sprintf( __( 'Everything agents did or were refused. Entries older than %d days are deleted automatically.', 'site-switchboard' ), $days )
				: __( 'Everything agents did or were refused. Entries are kept until you change the retention setting.', 'site-switchboard' )
		) . '</p>';

		self::filter_form( $filters );

		if ( ! $rows ) {
			echo '<div class="site-switchboard-empty"><p>' . esc_html__( 'No entries match.', 'site-switchboard' ) . '</p></div>';
			Screens::footer();
			return;
		}

		echo '<table class="widefat striped site-switchboard-table site-switchboard-stack site-switchboard-audit"><thead><tr>';
		foreach ( array( __( 'Time', 'site-switchboard' ), __( 'Event', 'site-switchboard' ), __( 'Client', 'site-switchboard' ), __( 'User', 'site-switchboard' ), __( 'Details', 'site-switchboard' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Time', 'site-switchboard' ) . '">' . wp_kses_post( Screens::time_html( (string) $row['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Event', 'site-switchboard' ) . '"><code>' . wp_kses_post( Screens::breakable( (string) $row['event'] ) ) . '</code></td>';
			echo '<td data-label="' . esc_attr__( 'Client', 'site-switchboard' ) . '">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'User', 'site-switchboard' ) . '">' . esc_html( Screens::user_label( (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Details', 'site-switchboard' ) . '">' . esc_html( Screens::summarize( (string) $row['data'], 50, 5 ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / self::PER_PAGE );
		echo '<div class="tablenav bottom"><div class="displaying-num">';
		/* translators: %s: number of entries */
		echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'site-switchboard' ), number_format_i18n( $total ) ) );
		echo '</div>';
		if ( $pages > 1 ) {
			echo '<div class="tablenav-pages">' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) ) . '</div>';
		}
		echo '</div>';
		Screens::footer();
	}

	/**
	 * @param array{event:string,client:string,user:int,from:string,to:string} $filters
	 */
	private static function filter_form( array $filters ): void {
		echo '<form method="get" class="site-switchboard-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::slug( 'audit' ) ) . '">';

		echo '<label><span>' . esc_html__( 'Event', 'site-switchboard' ) . '</span><select name="event"><option value="">' . esc_html__( 'All events', 'site-switchboard' ) . '</option>';
		foreach ( AuditQuery::distinct( 'event' ) as $event ) {
			echo '<option value="' . esc_attr( $event ) . '"' . selected( $filters['event'], $event, false ) . '>' . esc_html( $event ) . '</option>';
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'Client', 'site-switchboard' ) . '</span><select name="client"><option value="">' . esc_html__( 'All clients', 'site-switchboard' ) . '</option>';
		foreach ( AuditQuery::distinct( 'client_id' ) as $client ) {
			echo '<option value="' . esc_attr( $client ) . '"' . selected( $filters['client'], $client, false ) . '>' . esc_html( Screens::client_label( $client ) ) . '</option>';
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'User', 'site-switchboard' ) . '</span><select name="user"><option value="0">' . esc_html__( 'All users', 'site-switchboard' ) . '</option>';
		foreach ( AuditQuery::distinct( 'user_id' ) as $user_id ) {
			if ( (int) $user_id > 0 ) {
				echo '<option value="' . (int) $user_id . '"' . selected( $filters['user'], (int) $user_id, false ) . '>' . esc_html( Screens::user_label( (int) $user_id ) ) . '</option>';
			}
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'From', 'site-switchboard' ) . '</span><input type="date" name="from" value="' . esc_attr( $filters['from'] ) . '"></label>';
		echo '<label><span>' . esc_html__( 'To', 'site-switchboard' ) . '</span><input type="date" name="to" value="' . esc_attr( $filters['to'] ) . '"></label>';

		echo '<span class="site-switchboard-filter-actions"><button type="submit" class="button">' . esc_html__( 'Filter', 'site-switchboard' ) . '</button> ';
		$export = wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action' => Actions::EXPORT_AUDIT,
						'event'  => $filters['event'],
						'client' => $filters['client'],
						'user'   => $filters['user'] ?: '',
						'from'   => $filters['from'],
						'to'     => $filters['to'],
					)
				),
				admin_url( 'admin-post.php' )
			),
			Actions::EXPORT_AUDIT
		);
		echo '<a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'site-switchboard' ) . '</a></span>';
		echo '</form>';
	}
}
