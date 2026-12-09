<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Digest\Digest;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class SettingsScreen {

	public static function render(): void {
		$s    = Settings::all();
		$kill = (bool) $s['kill_switch'];

		Screens::header( __( 'Settings', 'site-switchboard' ) );

		echo '<div class="site-switchboard-kill' . ( $kill ? ' is-on' : '' ) . '"><div>';
		echo '<h2>' . esc_html__( 'Kill switch', 'site-switchboard' ) . '</h2>';
		echo '<p>' . esc_html( $kill ? __( 'On. Every change by AI agents is refused right now.', 'site-switchboard' ) : __( 'Off. Turn it on to refuse every change by AI agents immediately. Reading still works.', 'site-switchboard' ) ) . '</p></div>';
		Screens::form_open( Actions::KILL_SWITCH, 'site-switchboard-inline' );
		echo '<input type="hidden" name="kill_switch" value="' . ( $kill ? '0' : '1' ) . '">';
		echo '<button type="submit" class="button ' . ( $kill ? 'button-primary' : 'site-switchboard-button-danger' ) . '">' . esc_html( $kill ? __( 'Turn kill switch off', 'site-switchboard' ) : __( 'Pause all AI changes', 'site-switchboard' ) ) . '</button></form></div>';

		Screens::form_open( Actions::SAVE_SETTINGS );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="site-switchboard-role">' . esc_html__( 'Default role ceiling', 'site-switchboard' ) . '</label></th><td><select id="site-switchboard-role" name="role_ceiling_default">';
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			echo '<option value="' . esc_attr( (string) $slug ) . '"' . selected( $s['role_ceiling_default'], $slug, false ) . '>' . esc_html( translate_user_role( $name ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'The most an agent can do, never more than the connecting user can. Agents using an Application Password always get this role; OAuth connections start with it selected.', 'site-switchboard' ) . '</p></td></tr>';
		self::checkbox_row( 'ceiling_unfiltered_html', __( 'Unfiltered HTML', 'site-switchboard' ), __( 'Let agents save unfiltered HTML, such as scripts and iframes, when their role ceiling includes it', 'site-switchboard' ), (bool) $s['ceiling_unfiltered_html'], __( 'Off by default: agents\' posts, comments and fields are cleaned the way an Author\'s are, so nothing they write can run code in a visitor\'s browser.', 'site-switchboard' ) );

		echo '<tr><th scope="row">' . esc_html__( 'Approvals', 'site-switchboard' ) . '</th><td><p class="description">' . esc_html__( 'Destructive changes always wait for your approval. Choose how each connection asks on the Connections screen.', 'site-switchboard' ) . '</p></td></tr>';
		self::number_row( 'approval_ttl_hours', __( 'Approval expires after (hours)', 'site-switchboard' ), (int) round( (int) $s['approval_ttl'] / HOUR_IN_SECONDS ), 1, '' );
		self::number_row( 'calls_per_minute', __( 'Calls per minute', 'site-switchboard' ), (int) $s['calls_per_minute'], 0, __( 'Counts every tool call, reads included. 0 means no limit.', 'site-switchboard' ) );
		self::number_row( 'writes_per_session', __( 'Changes per session', 'site-switchboard' ), (int) $s['writes_per_session'], 0, __( 'Stops a runaway agent. The same limit applies to each connection per hour, so a new session doesn\'t reset it. 0 means no limit.', 'site-switchboard' ) );
		self::number_row( 'media_upload_max_mb', __( 'Media upload size cap (MB)', 'site-switchboard' ), (int) $s['media_upload_max_mb'], 1, '' );
		self::number_row( 'audit_retention_days', __( 'Keep activity records for (days)', 'site-switchboard' ), (int) $s['audit_retention_days'], 0, __( 'Audit log entries, change history and settled approvals older than this are deleted once a day, and their changes can no longer be undone. 0 keeps everything.', 'site-switchboard' ) );
		self::checkbox_row( 'bridge_public_abilities', __( 'Other plugins', 'site-switchboard' ), __( 'Offer other plugins\' abilities to agents too', 'site-switchboard' ), (bool) $s['bridge_public_abilities'] );
		self::checkbox_row( 'share_customer_contact', __( 'Customer data', 'site-switchboard' ), __( 'Share customer contact details with AI', 'site-switchboard' ), (bool) $s['share_customer_contact'] );
		echo '<tr><th scope="row"></th><td><p class="description">' . esc_html__( 'When this is off, agents see emails, phone numbers, street addresses, postcodes, IP addresses and payment details masked, and names as an initial and last name. Order numbers, totals and statuses are always shown.', 'site-switchboard' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="site-switchboard-rest-routes">' . esc_html__( 'Extra REST routes agents can read', 'site-switchboard' ) . '</label></th><td>';
		echo '<textarea id="site-switchboard-rest-routes" name="rest_read_routes" rows="4" class="large-text code" placeholder="/wp/v2/comments">' . esc_textarea( implode( "\n", (array) $s['rest_read_routes'] ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One route prefix per line, such as /wp/v2/comments. Agents can already read posts, pages, media, terms, post types, blocks, patterns, templates, menus and WooCommerce products. Each line opens the route and everything below it.', 'site-switchboard' ) . '</p></td></tr>';

		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'site-switchboard' ) . '</button></p></form>';
		self::digest( $s );
		self::approval_mail( $s );
		Screens::footer();
	}

	/**
	 * @param array<string,mixed> $s
	 */
	private static function digest( array $s ): void {
		echo '<h2>' . esc_html__( 'Weekly digest', 'site-switchboard' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'An email once a week with what your AI agents changed, what\'s waiting for approval, what was refused and which connections came or went. Weeks with no activity send nothing.', 'site-switchboard' ) . '</p>';
		Screens::form_open( Actions::SAVE_DIGEST );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'digest_enabled', __( 'Send the digest', 'site-switchboard' ), __( 'Email me a weekly summary of agent activity', 'site-switchboard' ), Digest::enabled(), 'auto' === $s['digest_enabled'] ? __( 'On by default once an agent is connected.', 'site-switchboard' ) : '' );

		echo '<tr><th scope="row"><label for="site-switchboard-digest-day">' . esc_html__( 'Send on', 'site-switchboard' ) . '</label></th><td><select id="site-switchboard-digest-day" name="digest_day">';
		global $wp_locale;
		foreach ( Settings::DIGEST_DAYS as $index => $day ) {
			echo '<option value="' . esc_attr( $day ) . '"' . selected( $s['digest_day'], $day, false ) . '>' . esc_html( $wp_locale->get_weekday( ( $index + 1 ) % 7 ) ) . '</option>';
		}
		echo '</select> <label for="site-switchboard-digest-hour">' . esc_html__( 'at', 'site-switchboard' ) . '</label> <select id="site-switchboard-digest-hour" name="digest_hour">';
		for ( $hour = 0; $hour < 24; $hour++ ) {
			echo '<option value="' . (int) $hour . '"' . selected( (int) $s['digest_hour'], $hour, false ) . '>' . esc_html( sprintf( '%02d:00', $hour ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'In your site\'s time zone.', 'site-switchboard' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="site-switchboard-digest-recipients">' . esc_html__( 'Recipients', 'site-switchboard' ) . '</label></th><td>';
		echo '<textarea id="site-switchboard-digest-recipients" name="digest_recipients" rows="3" class="large-text code">' . esc_textarea( implode( "\n", Digest::recipients() ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One email address per line. Leave the site admin address here, or replace it.', 'site-switchboard' ) . '</p></td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save digest settings', 'site-switchboard' ) . '</button></p></form>';

		Screens::form_open( Actions::TEST_DIGEST );
		echo '<p><button type="submit" class="button">' . esc_html__( 'Send a test digest now', 'site-switchboard' ) . '</button> <span class="description">' . esc_html__( 'Sends this week\'s digest to your own email address, even if nothing happened.', 'site-switchboard' ) . '</span></p></form>';
	}

	/**
	 * @param array<string,mixed> $s
	 */
	private static function approval_mail( array $s ): void {
		echo '<h2>' . esc_html__( 'Approval emails', 'site-switchboard' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Email approvers when an agent asks for approval, with buttons to approve or reject. Requests that arrive within a few minutes of each other share one email.', 'site-switchboard' ) . '</p>';
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The buttons in these emails decide the request. Anyone or anything that can read an approver\'s mailbox can use them, including an AI assistant with access to that mail. Site approvers must also be signed in to WordPress as themselves; other approvers can only decide low-risk edits and other plugins\' non-destructive changes. Don\'t send approval emails to a mailbox the agent being approved can read.', 'site-switchboard' ) . '</p></div>';
		Screens::form_open( Actions::SAVE_APPROVAL_MAIL );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'approval_email', __( 'Send approval emails', 'site-switchboard' ), __( 'Email approvers when a change waits for approval', 'site-switchboard' ), (bool) $s['approval_email'] );

		echo '<tr><th scope="row">' . esc_html__( 'Site approvers', 'site-switchboard' ) . '</th><td><fieldset>';
		$chosen = array_map( 'intval', (array) $s['approval_email_users'] );
		$users  = get_users(
			array(
				'capability' => Menu::CAPABILITY,
				'number'     => 100,
				'orderby'    => 'display_name',
			)
		);
		foreach ( $users as $user ) {
			echo '<label><input type="checkbox" name="approval_email_users[]" value="' . (int) $user->ID . '"' . checked( in_array( (int) $user->ID, $chosen, true ), true, false ) . '> ' . esc_html( $user->display_name . ' (' . $user->user_email . ')' ) . '</label><br>';
		}
		echo '<p class="description">' . esc_html__( 'Administrators who get the emails. Every request links to the Approvals screen, where they decide signed in.', 'site-switchboard' ) . '</p></fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="site-switchboard-approval-external">' . esc_html__( 'Other approvers', 'site-switchboard' ) . '</label></th><td>';
		echo '<textarea id="site-switchboard-approval-external" name="approval_email_external" rows="3" class="large-text code">' . esc_textarea( implode( "\n", (array) $s['approval_email_external'] ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One email address per line, such as a client\'s. They can approve or reject low-risk edits, which can be undone, from the email, so use inboxes only people read. Everything else, including other plugins\' changes, is decided by an administrator in WordPress.', 'site-switchboard' ) . '</p></td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save approval email settings', 'site-switchboard' ) . '</button></p></form>';
	}

	private static function checkbox_row( string $name, string $heading, string $label, bool $checked, string $help = '' ): void {
		echo '<tr><th scope="row">' . esc_html( $heading ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function number_row( string $name, string $label, int $value, int $min, string $help ): void {
		echo '<tr><th scope="row"><label for="site-switchboard-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="number" class="small-text" id="site-switchboard-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . (int) $value . '" min="' . (int) $min . '" step="1">';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}
}
