<?php
/**
 * One call in a PHP process and database connection of its own, for tests of
 * two calls at once and of a save that stops half-way. It takes a job as JSON,
 * prints the result after "@@", and can't send mail or reach a network.
 *
 * With "stop", the job stops once at the hook in "at": "wait" creates the file
 * "in" and goes on when the file "go" exists, "time" runs into the time limit,
 * "memory" into the memory limit, "exit" ends PHP.
 */

$job   = json_decode( (string) $argv[1], true );
$tests = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

require $tests . '/wp-tests-config.php';
define( 'DISABLE_WP_CRON', true );
define( 'WP_DEBUG_DISPLAY', false );
if ( '1' === getenv( 'WP_MULTISITE' ) ) {
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	$GLOBALS['base'] = '/';
}
require $tests . '/includes/functions.php';
tests_reset__SERVER();

tests_add_filter( 'pre_wp_mail', '__return_true' );
tests_add_filter(
	'pre_http_request',
	static function () {
		return new WP_Error( 'no_network', 'Tests stay offline.' );
	}
);
tests_add_filter(
	'salt',
	static function ( $salt, $scheme ) use ( $job ) {
		return $job['salts'][ $scheme ] ?? $salt;
	},
	10,
	2
);
tests_add_filter(
	'muplugins_loaded',
	static function () use ( $job ) {
		$own = require dirname( __DIR__, 3 ) . '/vendor/autoload.php';
		require dirname( __DIR__, 3 ) . '/site-switchboard.php';
		foreach ( $job['plugins'] ?? array() as $plugin ) {
			require_once WP_PLUGIN_DIR . '/' . $plugin;
			$own->unregister();
			$own->register( true );
		}
	}
);

require ABSPATH . 'wp-settings.php';

wp_set_current_user( (int) $job['user_id'] );
RebelCode\SiteSwitchboard\Safety\Context::set( new RebelCode\SiteSwitchboard\Safety\Context( 'child-session', 'app-password', (int) $job['user_id'] ) );
if ( ! empty( $job['profile'] ) ) {
	RebelCode\SiteSwitchboard\Profiles\Profiles::activate( RebelCode\SiteSwitchboard\Profiles\Repository::get( (int) $job['profile'] ) );
}

$stopped = false;
$stop    = static function ( $value = null ) use ( $job, &$stopped ) {
	if ( $stopped ) {
		return $value;
	}
	$stopped = true;
	switch ( $job['stop'] ) {
		case 'wait':
			touch( $job['dir'] . '/in' );
			$end = microtime( true ) + 25;
			while ( ! file_exists( $job['dir'] . '/go' ) && microtime( true ) < $end ) {
				usleep( 20000 );
				clearstatcache();
			}
			break;
		case 'time':
			set_time_limit( 1 );
			while ( true ) {
				md5( 'x' );
			}
			// No break: PHP ends above.
		case 'memory':
			ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 8 * MB_IN_BYTES ) );
			str_repeat( 'x', 64 * MB_IN_BYTES );
			break;
		case 'exit':
			exit( 1 );
	}
	return $value;
};
if ( isset( $job['stop'] ) ) {
	add_filter( $job['at'], $stop, 1 );
}

touch( $job['dir'] . '/ready-' . getmypid() );
if ( isset( $job['undo'] ) ) {
	$result = RebelCode\SiteSwitchboard\Safety\Journal::undo_change( (int) $job['undo'] ) ? 'undone' : RebelCode\SiteSwitchboard\Safety\Journal::last_error();
} else {
	$result = wp_get_ability( 'site-switchboard/' . $job['name'] )->execute( $job['input'] );
}
if ( is_wp_error( $result ) ) {
	$result = array(
		'error'   => $result->get_error_code(),
		'message' => $result->get_error_message(),
	);
}
echo "\n@@" . wp_json_encode( $result ) . "\n";
