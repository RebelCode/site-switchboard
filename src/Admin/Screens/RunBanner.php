<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Grants;

defined( 'ABSPATH' ) || exit;

final class RunBanner {

	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false === strpos( (string) $screen->id, Menu::SLUG ) ) {
			return;
		}
		foreach ( Grants::active_runs() as $run ) {
			$profile = Repository::get( $run['profile_id'] );
			echo '<div class="notice notice-warning site-switchboard-run-banner"><p>';
			printf(
				/* translators: 1: profile name, 2: time left such as "3 hours" */
				esc_html__( 'An AI agent is running unattended as "%1$s". It can make changes without asking until the run ends, in %2$s. Every change is recorded, and changes made by this plugin\'s own tools can be undone as a session.', 'site-switchboard' ),
				esc_html( $profile ? $profile['name'] : '' ),
				esc_html( human_time_diff( time(), (int) strtotime( $run['expires_at'] . ' UTC' ) ) )
			);
			echo '</p>';
			Screens::form_open( Actions::END_RUN, 'site-switchboard-inline' );
			echo '<input type="hidden" name="run_id" value="' . (int) $run['id'] . '">';
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'End now', 'site-switchboard' ) . '</button></p></form></div>';
		}
	}

	public static function panel(): void {
		$profiles = array();
		foreach ( Repository::all() as $profile ) {
			if ( Repository::STATUS_ACTIVE === $profile['status'] && ApprovalMode::TRUSTED_SESSION === $profile['approval_mode'] ) {
				$profiles[] = $profile;
			}
		}
		echo '<div class="site-switchboard-card site-switchboard-run-panel"><h2>' . esc_html__( 'Unattended run', 'site-switchboard' ) . '</h2>';
		if ( ! $profiles ) {
			echo '<p class="description">' . esc_html__( 'Set a connection profile to Trusted session to let an agent work for a limited time without asking for each approval.', 'site-switchboard' ) . '</p></div>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Lets one trusted profile make changes without asking, for a limited time. Tools that always ask still ask. Everything is recorded, and changes made by this plugin\'s own tools can be undone as a session.', 'site-switchboard' ) . '</p>';
		$runs = Grants::active_runs();
		foreach ( $runs as $run ) {
			$profile = Repository::get( $run['profile_id'] );
			echo '<p><strong>' . esc_html( $profile ? $profile['name'] : '' ) . '</strong> &middot; ';
			/* translators: %s: time span such as "3 hours" */
			echo esc_html( sprintf( __( 'ends in %s', 'site-switchboard' ), human_time_diff( time(), (int) strtotime( $run['expires_at'] . ' UTC' ) ) ) ) . '</p>';
		}

		Screens::form_open( Actions::START_RUN, 'site-switchboard-run-form' );
		echo '<p><label>' . esc_html__( 'Profile', 'site-switchboard' ) . '<br><select name="profile_id">';
		foreach ( $profiles as $profile ) {
			echo '<option value="' . (int) $profile['id'] . '">' . esc_html( $profile['name'] . ( 'production' === $profile['environment'] ? ' (' . __( 'production', 'site-switchboard' ) . ')' : '' ) ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>' . esc_html__( 'Hours', 'site-switchboard' ) . '<br><input type="number" name="hours" min="1" max="' . (int) Grants::MAX_RUN_HOURS . '" value="' . (int) Grants::DEFAULT_RUN_HOURS . '"></label></p>';
		echo '<p><label><input type="radio" name="coverage" value="all" checked> ' . esc_html__( 'Everything the profile may use', 'site-switchboard' ) . '</label><br>';
		echo '<label><input type="radio" name="coverage" value="list"> ' . esc_html__( 'Only the tools I tick', 'site-switchboard' ) . '</label></p>';
		echo '<details class="site-switchboard-raw"><summary>' . esc_html__( 'Choose tools', 'site-switchboard' ) . '</summary><div class="site-switchboard-run-abilities">';
		foreach ( self::write_abilities() as $name ) {
			echo '<label><input type="checkbox" name="abilities[]" value="' . esc_attr( $name ) . '"> <code>' . wp_kses_post( Screens::breakable( $name ) ) . '</code></label>';
		}
		echo '</div></details>';
		echo '<p><label><input type="checkbox" name="confirm_production" value="1"> ' . esc_html__( 'Confirm: I know a profile marked production changes the live site.', 'site-switchboard' ) . '</label></p>';
		echo '<p><button type="submit" class="button button-primary" data-site-switchboard-confirm="' . esc_attr__( 'Start the unattended run? The agent can make changes without asking until it ends.', 'site-switchboard' ) . '">' . esc_html__( 'Start run', 'site-switchboard' ) . '</button></p></form></div>';
	}

	/**
	 * @return array<int,string>
	 */
	private static function write_abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( $ability instanceof \WP_Ability && ! \RebelCode\SiteSwitchboard\Abilities\Catalog::ability_is_readonly( $ability ) ) {
				$names[] = $ability->get_name();
			}
		}
		sort( $names );
		return $names;
	}
}
