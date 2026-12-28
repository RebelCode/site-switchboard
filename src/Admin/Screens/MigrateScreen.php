<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Admin\Connect\Page;
use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Doctor\WellKnownConflicts;
use RebelCode\SiteSwitchboard\Migration\DeactivateWarning;
use RebelCode\SiteSwitchboard\Migration\Plan;
use RebelCode\SiteSwitchboard\Migration\Registry;
use RebelCode\SiteSwitchboard\Migration\Source;
use RebelCode\SiteSwitchboard\Migration\State;

defined( 'ABSPATH' ) || exit;

final class MigrateScreen {

	public static function render(): void {
		Screens::header( __( 'Migrate', 'site-switchboard' ) );
		echo '<p class="description">' . esc_html__( 'Switch to Site Switchboard from another MCP plugin. Settings, tool switches and history come across. The other plugin\'s data is only read, never changed or deleted.', 'site-switchboard' ) . '</p>';

		WellKnownConflicts::render_notice( true );

		$sources = Registry::detected();
		if ( ! $sources ) {
			echo '<div class="site-switchboard-empty"><p>' . esc_html__( 'No other MCP plugin was found on this site.', 'site-switchboard' ) . '</p></div>';
			Screens::footer();
			return;
		}

		foreach ( $sources as $source ) {
			self::source( $source );
		}
		Screens::footer();
	}

	public static function maybe_notice(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || State::is_dismissed( get_current_user_id() ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, Menu::SLUG ) || false !== strpos( (string) $screen->id, '-migrate' ) ) {
			return;
		}
		$pending = array();
		foreach ( Registry::detected() as $source ) {
			if ( ! State::is_finished( $source->id() ) ) {
				$pending[] = $source->label();
			}
		}
		if ( ! $pending ) {
			return;
		}

		echo '<div class="notice notice-info site-switchboard-migrate-notice"><p>';
		/* translators: %s: plugin names */
		echo esc_html( sprintf( __( '%s was found on this site. Bring its settings, tool switches and history over.', 'site-switchboard' ), implode( ', ', $pending ) ) );
		echo ' <a href="' . esc_url( Screens::url( 'migrate' ) ) . '">' . esc_html__( 'Review the migration', 'site-switchboard' ) . '</a></p>';
		Screens::form_open( Actions::DISMISS_MIGRATE, 'site-switchboard-inline' );
		echo '<p><button type="submit" class="button-link">' . esc_html__( 'Dismiss', 'site-switchboard' ) . '</button></p></form></div>';
	}

	private static function source( Source $source ): void {
		$plan = $source->plan();

		echo '<section class="site-switchboard-migrate-source">';
		echo '<h2>' . esc_html( $source->label() ) . ' ';
		echo '<span class="site-switchboard-badge ' . ( $source->is_active() ? 'site-switchboard-badge-write' : 'site-switchboard-badge-muted' ) . '">'
			. esc_html( $source->is_active() ? __( 'Active', 'site-switchboard' ) : __( 'Not active, data left behind', 'site-switchboard' ) ) . '</span></h2>';

		echo '<div class="site-switchboard-migrate-grid">';
		foreach ( $plan->sections as $id => $section ) {
			self::plan_section( (string) $id, $section );
		}
		echo '</div>';
		foreach ( $plan->notes as $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}

		self::run_form( $source, $plan );

		echo '<div class="site-switchboard-migrate-grid">';
		self::last_report( $source );
		self::reconnect( $plan );
		self::deactivate( $source );
		echo '</div>';
		echo '</section>';
	}

	/**
	 * @param array<string,mixed> $section
	 */
	private static function plan_section( string $id, array $section ): void {
		echo '<div class="site-switchboard-migrate-section"><h3>' . esc_html( (string) $section['label'] ) . '</h3>';

		$labels = self::count_labels();
		echo '<ul class="site-switchboard-counts">';
		foreach ( (array) $section['counts'] as $key => $count ) {
			if ( isset( $labels[ $key ] ) ) {
				echo '<li' . ( 0 === (int) $count ? ' class="is-zero"' : '' ) . '><strong>' . esc_html( number_format_i18n( (int) $count ) ) . '</strong> ' . esc_html( $labels[ $key ] ) . '</li>';
			}
		}
		echo '</ul>';

		$items = (array) $section['items'];
		if ( $items ) {
			echo '<details class="site-switchboard-migrate-items"><summary>' . esc_html__( 'Show details', 'site-switchboard' ) . '</summary>';
			echo '<table class="widefat striped site-switchboard-table site-switchboard-stack"><thead><tr>';
			foreach ( array( __( 'Item', 'site-switchboard' ), __( 'Now', 'site-switchboard' ), __( 'After import', 'site-switchboard' ) ) as $heading ) {
				echo '<th scope="col">' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $items as $item ) {
				echo '<tr>';
				echo '<td data-label="' . esc_attr__( 'Item', 'site-switchboard' ) . '">' . ( 'tools' === $id ? '<code>' . wp_kses_post( Screens::breakable( (string) $item['label'] ) ) . '</code>' : esc_html( (string) $item['label'] ) ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'Now', 'site-switchboard' ) . '">' . esc_html( (string) $item['from'] ) . '</td>';
				echo '<td data-label="' . esc_attr__( 'After import', 'site-switchboard' ) . '">' . esc_html( (string) $item['to'] ) . ( 'same' === $item['state'] ? ' <span class="site-switchboard-muted">' . esc_html__( '(no change)', 'site-switchboard' ) . '</span>' : '' ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></details>';
		}
		foreach ( (array) $section['notes'] as $note ) {
			echo '<p class="description">' . esc_html( (string) $note ) . '</p>';
		}
		echo '</div>';
	}

	private static function run_form( Source $source, Plan $plan ): void {
		Screens::form_open( Actions::RUN_MIGRATION, 'site-switchboard-migrate-form' );
		echo '<input type="hidden" name="source" value="' . esc_attr( $source->id() ) . '">';
		echo '<input type="hidden" name="plan" value="' . esc_attr( $plan->digest() ) . '">';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'What to import', 'site-switchboard' ) . '</legend>';
		foreach ( $plan->sections as $id => $section ) {
			echo '<label><input type="checkbox" name="sections[]" value="' . esc_attr( (string) $id ) . '" checked> ' . esc_html( (string) $section['label'] ) . '</label> ';
		}
		echo '</fieldset>';
		foreach ( $plan->warnings as $warning ) {
			echo '<p class="description site-switchboard-migrate-warning"><strong>' . esc_html( $warning ) . '</strong></p>';
		}
		/* translators: %s: plugin name */
		echo '<p><button type="submit" class="button button-primary">' . esc_html( sprintf( __( 'Import from %s', 'site-switchboard' ), $source->label() ) ) . '</button> ';
		echo '<span class="description">' . esc_html__( 'Running it again imports only what is new.', 'site-switchboard' ) . '</span></p>';
		echo '</form>';
	}

	private static function last_report( Source $source ): void {
		$report = State::value( $source->id(), 'last_report' );
		if ( ! is_array( $report ) || empty( $report['sections'] ) ) {
			return;
		}
		echo '<div class="site-switchboard-migrate-report"><h3>' . esc_html__( 'Last import', 'site-switchboard' );
		if ( ! empty( $report['finished_at'] ) ) {
			echo ' <span class="site-switchboard-muted">' . esc_html( human_time_diff( (int) $report['finished_at'] ) . ' ' . __( 'ago', 'site-switchboard' ) ) . '</span>';
		}
		echo '</h3><ul class="site-switchboard-counts">';
		foreach ( (array) $report['sections'] as $section ) {
			echo '<li><strong>' . esc_html( (string) $section['label'] ) . '</strong>: ';
			/* translators: 1: number imported, 2: number left alone */
			echo esc_html( sprintf( __( '%1$s imported, %2$s skipped', 'site-switchboard' ), number_format_i18n( (int) $section['imported'] ), number_format_i18n( (int) $section['skipped'] ) ) );
			if ( empty( $section['complete'] ) ) {
				echo ' <span class="site-switchboard-badge site-switchboard-badge-write">' . esc_html__( 'Run again to continue', 'site-switchboard' ) . '</span>';
			}
			foreach ( (array) $section['notes'] as $note ) {
				echo '<br><span class="description">' . esc_html( (string) $note ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';

		$unmapped = (array) ( $report['unmapped'] ?? array() );
		if ( $unmapped ) {
			echo '<details class="site-switchboard-migrate-items"><summary>' . esc_html__( 'Tools with no equivalent here yet', 'site-switchboard' ) . '</summary><ul class="site-switchboard-counts">';
			foreach ( array_slice( $unmapped, 0, 40, true ) as $tool => $calls ) {
				echo '<li><code>' . wp_kses_post( Screens::breakable( (string) $tool ) ) . '</code>' . ( (int) $calls > 0 ? ' <span class="site-switchboard-muted">' . esc_html( sprintf( /* translators: %s: number of calls */ _n( '%s call', '%s calls', (int) $calls, 'site-switchboard' ), number_format_i18n( (int) $calls ) ) ) . '</span>' : '' ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';
	}

	private static function reconnect( Plan $plan ): void {
		$clients = $plan->reconnect['clients'];
		$keys    = $plan->reconnect['keys'];

		echo '<div class="site-switchboard-migrate-reconnect"><h3>' . esc_html__( 'Reconnect your AI clients', 'site-switchboard' ) . '</h3>';
		echo '<p>' . esc_html__( 'Connections are not copied, so each client connects to this plugin again.', 'site-switchboard' ) . '</p>';
		echo '<div class="site-switchboard-migrate-grid site-switchboard-migrate-cols"><div>';
		if ( $clients ) {
			echo '<p><strong>' . esc_html__( 'Clients that were connected', 'site-switchboard' ) . '</strong></p><ul class="site-switchboard-counts">';
			foreach ( $clients as $name ) {
				echo '<li>' . esc_html( $name ) . '</li>';
			}
			echo '</ul>';
		}
		if ( $keys ) {
			echo '<p><strong>' . esc_html__( 'API keys that were in use', 'site-switchboard' ) . '</strong></p><ul class="site-switchboard-counts">';
			foreach ( $keys as $name ) {
				echo '<li>' . esc_html( $name ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div><div><ol class="site-switchboard-steps"><li>' . esc_html__( 'Open the Connect page and copy the endpoint for your client.', 'site-switchboard' ) . '</li>'
			. '<li>' . esc_html__( 'Add it in the client, replacing the old connector.', 'site-switchboard' ) . '</li>'
			. '<li>' . esc_html__( 'Approve the connection when the client asks.', 'site-switchboard' ) . '</li></ol>';
		echo '<p><a class="button" href="' . esc_url( Page::url() ) . '">' . esc_html__( 'Go to Connect', 'site-switchboard' ) . '</a></p></div></div></div>';
	}

	private static function deactivate( Source $source ): void {
		if ( ! $source->is_active() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="site-switchboard-migrate-deactivate"><h3>' . esc_html__( 'When you have reconnected', 'site-switchboard' ) . '</h3>';
		Screens::form_open( Actions::DEACTIVATE_SRC, 'site-switchboard-inline' );
		echo '<input type="hidden" name="source" value="' . esc_attr( $source->id() ) . '">';
		$warning = $source instanceof DeactivateWarning ? $source->deactivate_warning() : '';
		$confirm = trim( $warning . ' ' . __( 'Deactivate this plugin? Its data stays in the database.', 'site-switchboard' ) );
		/* translators: %s: plugin name */
		echo '<button type="submit" class="button" data-site-switchboard-confirm="' . esc_attr( $confirm ) . '">' . esc_html( sprintf( __( 'Deactivate %s', 'site-switchboard' ), $source->label() ) ) . '</button></form>';
		echo ' <span class="description">' . esc_html__( 'Deactivates only. Nothing is deleted.', 'site-switchboard' ) . '</span>';
		if ( '' !== $warning ) {
			echo '<p class="description site-switchboard-migrate-warning"><strong>' . esc_html( $warning ) . '</strong></p>';
		}
		echo '</div>';
	}

	/**
	 * @return array<string,string>
	 */
	private static function count_labels(): array {
		return array(
			'to_change'          => __( 'to import', 'site-switchboard' ),
			'unchanged'          => __( 'already the same', 'site-switchboard' ),
			'to_switch_off'      => __( 'tools to switch off', 'site-switchboard' ),
			'already_off'        => __( 'already off', 'site-switchboard' ),
			'no_equivalent'      => __( 'with no equivalent here', 'site-switchboard' ),
			'activity_to_import' => __( 'audit entries to import', 'site-switchboard' ),
			'activity_too_old'   => __( 'audit entries older than your retention setting, skipped', 'site-switchboard' ),
			'changes_to_import'  => __( 'changes to import as history', 'site-switchboard' ),
			'changes_undoable'   => __( 'of those can be undone', 'site-switchboard' ),
		);
	}
}
