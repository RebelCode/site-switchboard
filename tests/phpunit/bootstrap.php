<?php

$site_switchboard_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/wordpress-phpunit';

require_once dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );

require_once $site_switchboard_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/stubs/clock.php';

if ( getenv( 'SITE_SWITCHBOARD_TRASH_OFF' ) ) {
	define( 'EMPTY_TRASH_DAYS', 0 );
	// A test in its own process fails on anything logged, notices from other plugins loading included.
	ini_set( 'log_errors', '0' );
}

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/site-switchboard.php';
		foreach ( array( 'advanced-custom-fields/acf.php', 'wordpress-seo/wp-seo.php', 'woocommerce/woocommerce.php', 'gravityforms/gravityforms.php', 'contact-form-7/wp-contact-form-7.php', 'wpforms-lite/wpforms.php' ) as $integration ) {
			if ( file_exists( WP_PLUGIN_DIR . '/' . $integration ) ) {
				require_once WP_PLUGIN_DIR . '/' . $integration;
			}
		}
		require_once __DIR__ . '/stubs/yoast-premium.php';
		$site_switchboard_storage = array(
			'hpos'      => array( 'yes', 'no' ),
			'hpos-sync' => array( 'yes', 'yes' ),
			'posts'     => array( 'no', 'no' ),
		);
		$site_switchboard_mode    = getenv( 'SITE_SWITCHBOARD_WC_STORAGE' );
		if ( $site_switchboard_mode && isset( $site_switchboard_storage[ $site_switchboard_mode ] ) ) {
			add_filter(
				'pre_option_woocommerce_custom_orders_table_enabled',
				static function () use ( $site_switchboard_storage, $site_switchboard_mode ) {
					return $site_switchboard_storage[ $site_switchboard_mode ][0];
				}
			);
			add_filter(
				'pre_option_woocommerce_custom_orders_table_data_sync_enabled',
				static function () use ( $site_switchboard_storage, $site_switchboard_mode ) {
					return $site_switchboard_storage[ $site_switchboard_mode ][1];
				}
			);
		}
		if ( getenv( 'SITE_SWITCHBOARD_WITH_EASY' ) && file_exists( WP_PLUGIN_DIR . '/easy-mcp-ai/easy-mcp-ai.php' ) ) {
			require_once WP_PLUGIN_DIR . '/easy-mcp-ai/easy-mcp-ai.php';
		}
		// Simulates an older adapter copy that another plugin loaded before ours. All of it, or Elementor's autoloader fills in the rest from its own.
		if ( getenv( 'SITE_SWITCHBOARD_LEGACY_ADAPTER' ) && class_exists( 'WooCommerce', false ) ) {
			$site_switchboard_adapter = WP_PLUGIN_DIR . '/woocommerce/vendor/wordpress/mcp-adapter/includes/';
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $site_switchboard_adapter, \FilesystemIterator::SKIP_DOTS ) ) as $site_switchboard_file ) {
				if ( false === strpos( $site_switchboard_file, '/Cli/' ) ) {
					class_exists( '\\WP\\MCP\\' . strtr( substr( $site_switchboard_file, strlen( $site_switchboard_adapter ), -4 ), '/', '\\' ) );
				}
			}
		}
		if ( file_exists( WP_PLUGIN_DIR . '/elementor/elementor.php' ) ) {
			// Elementor loads and boots its own, older adapter copy as soon as it is included, as it does on a site.
			// The suite runs on ours, except in the run above and when Elementor's copy is asked for.
			$site_switchboard_own = getenv( 'SITE_SWITCHBOARD_LEGACY_ADAPTER' ) || getenv( 'SITE_SWITCHBOARD_ELEMENTOR_FIRST' ) ? null : require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
			if ( $site_switchboard_own ) {
				$site_switchboard_own->unregister();
				$site_switchboard_own->register( true );
				class_exists( '\\WP\\MCP\\Core\\McpAdapter' );
			}
			require_once WP_PLUGIN_DIR . '/elementor/elementor.php';
			if ( ! getenv( 'SITE_SWITCHBOARD_ELEMENTOR_FIRST' ) ) {
				remove_all_actions( 'plugins_loaded', -15 );
			}
			if ( $site_switchboard_own ) {
				$site_switchboard_own->unregister();
				$site_switchboard_own->register( true );
			}
		}
	}
);

require $site_switchboard_tests_dir . '/includes/bootstrap.php';

\RebelCode\SiteSwitchboard\Schema::install();

// Only Elementor uses this deprecated hook, and only when it is active for a whole network.
remove_all_actions( 'wpmu_new_blog' );

if ( class_exists( 'WC_Install' ) ) {
	WC_Install::install();
	// Email hooks added during a test are dropped when it ends, and WooCommerce adds its own only once. Recent versions do it while installing, 9.0 does not.
	WC()->mailer();
	// WP_Roles::add_cap() leaves the role objects as they were, so read them again with WooCommerce's capabilities.
	wp_roles()->for_site();
	if ( getenv( 'SITE_SWITCHBOARD_WC_STORAGE' ) && 'posts' !== getenv( 'SITE_SWITCHBOARD_WC_STORAGE' ) && function_exists( 'wc_get_container' ) ) {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
	}
}

// The form plugins create their tables on activation, which doesn't happen here.
if ( function_exists( 'gf_upgrade' ) ) {
	gf_upgrade()->install();
}
if ( class_exists( '\WPForms\Helpers\DB' ) ) {
	\WPForms\Helpers\DB::create_custom_tables( true );
}

require_once __DIR__ . '/class-testcase.php';
require_once __DIR__ . '/class-abilities-testcase.php';
require_once __DIR__ . '/class-processes-testcase.php';
require_once __DIR__ . '/class-addon-testcase.php';
require_once __DIR__ . '/class-site-building-testcase.php';
