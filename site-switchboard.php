<?php
/**
 * Plugin Name:       Site Switchboard
 * Description:       Let AI agents work on your site over MCP, with approvals, limits and undo for the content and settings they change.
 * Version:           0.4.4
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * WC requires at least: 8.2
 * WC tested up to:  11.2
 * Author:            RebelCode
 * Author URI:        https://rebelcode.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       site-switchboard
 */

defined( 'ABSPATH' ) || exit;

define( 'SITE_SWITCHBOARD_VERSION', '0.4.4' );
define( 'SITE_SWITCHBOARD_FILE', __FILE__ );
define( 'SITE_SWITCHBOARD_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_SWITCHBOARD_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'RebelCode\\SiteSwitchboard\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = SITE_SWITCHBOARD_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- class file under the plugin's own src/.
		}
	}
);

register_activation_hook( __FILE__, array( \RebelCode\SiteSwitchboard\Schema::class, 'install' ) );
register_activation_hook( __FILE__, array( \RebelCode\SiteSwitchboard\Auth\DiscoveryProbe::class, 'run' ) );
register_deactivation_hook( __FILE__, array( \RebelCode\SiteSwitchboard\Auth\DiscoveryProbe::class, 'clear' ) );
register_deactivation_hook( __FILE__, array( \RebelCode\SiteSwitchboard\Lifecycle::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SITE_SWITCHBOARD_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SITE_SWITCHBOARD_FILE, true );
		}
	}
);

\RebelCode\SiteSwitchboard\Plugin::boot();
