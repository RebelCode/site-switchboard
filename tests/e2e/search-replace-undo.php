<?php
/**
 * End-to-end check of search-replace-run and its undo on a real site (not the PHPUnit tables).
 *
 *   wp eval-file wp-content/plugins/site-switchboard/tests/e2e/search-replace-undo.php
 *
 * Set SITE_SWITCHBOARD_E2E_STUB_RESTORE=1 to replace the restore step with a stub; the script must then fail.
 * Set SITE_SWITCHBOARD_E2E_TABLE_MODE=1 to undo by restoring whole tables from the backup instead of the changed cells.
 */

use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

if ( ! class_exists( '\Swapline\Api' ) ) {
	WP_CLI::error( 'Swapline is not active.' );
}

global $wpdb;

$check = static function ( bool $ok, string $what ): void {
	if ( ! $ok ) {
		WP_CLI::error( 'FAILED: ' . $what );
	}
	WP_CLI::log( 'ok: ' . $what );
};
$content_of = static function ( int $id ) use ( $wpdb ): string {
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
};

if ( getenv( 'SITE_SWITCHBOARD_E2E_TABLE_MODE' ) ) {
	add_filter( 'site_switchboard_search_replace_row_undo_bytes', '__return_zero' );
	WP_CLI::log( 'undo restores whole tables' );
}

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admins[0] );

if ( getenv( 'SITE_SWITCHBOARD_E2E_STUB_RESTORE' ) ) {
	wp_get_ability( 'site-switchboard/search-replace-run' );
	remove_all_filters( 'site_switchboard_journal_restore_search_replace' );
	add_filter( 'site_switchboard_journal_restore_search_replace', '__return_true' );
	WP_CLI::log( 'restore is stubbed out' );
}

$suffix = wp_generate_password( 8, false );
$old    = 'e2e-old-marker-' . $suffix;
$new    = 'e2e-new-marker-' . $suffix;
$body   = '<p>Hello ' . $old . ' world</p>';
$post   = wp_insert_post(
	array(
		'post_title'   => 'Search replace e2e ' . $suffix,
		'post_content' => $body,
		'post_status'  => 'publish',
	)
);
$input  = array(
	'search'  => $old,
	'replace' => $new,
);
$run    = static function ( string $name, array $input ) {
	return wp_get_ability( 'site-switchboard/' . $name )->execute( $input );
};

$cleanup = static function () use ( $post ): void {
	wp_delete_post( $post, true );
};

$preview = $run( 'search-replace-preview', $input );
$check( ! is_wp_error( $preview ) && $preview['rows'] >= 1, 'preview finds the marker' );
$check( $content_of( $post ) === $body, 'preview changed nothing' );

$first = $run( 'search-replace-run', $input );
$check( is_wp_error( $first ) && 'site_switchboard_approval_required' === $first->get_error_code(), 'run waits for approval although the approval setting is off' );
$check( $content_of( $post ) === $body, 'nothing changed before approval' );
$check( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', get_current_user_id() ), 'approved through the approval flow' );

$result = $run( 'search-replace-run', $input );
$check( ! is_wp_error( $result ) && $result['rows'] >= 1, 'the approved run completed' );
$check( $content_of( $post ) === str_replace( $old, $new, $body ), 'the replacement landed in the database' );
WP_CLI::log( 'front-end URL while replaced: ' . get_permalink( $post ) );

$entry = Journal::get_change( $result['change_id'] );
$check( 'search_replace' === $entry['object_type'], 'one journal entry holds the backup' );

$after = json_decode( (string) $entry['after'], true );
$check( isset( $after[ getenv( 'SITE_SWITCHBOARD_E2E_TABLE_MODE' ) ? 'checksums' : 'cells' ] ), 'the entry holds what undo needs to check for later edits' );
$check( in_array( $wpdb->posts, (array) $result['searched_tables'], true ) && $result['searched_tables'] === $preview['searched_tables'], 'preview and run searched the same tables' );

$undone = Journal::undo_change( $result['change_id'] );
wp_cache_flush();
$check( true === $undone, 'Journal reports the undo succeeded without forcing' );
$check( $content_of( $post ) === $body, 'the original content is back after undo' );
$check( (bool) get_userdata( get_current_user_id() ), 'the admin user still exists' );
$check( '' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'siteurl' ) ), 'siteurl is still set' );

WP_CLI::log( 'front-end URL after undo: ' . get_permalink( $post ) );
if ( ! getenv( 'SITE_SWITCHBOARD_E2E_KEEP' ) ) {
	$cleanup();
}
WP_CLI::success( 'search-replace-run and its undo work end to end.' );
