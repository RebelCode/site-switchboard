<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs;

use RebelCode\SiteSwitchboard\Abilities\CustomFieldGroups;
use RebelCode\SiteSwitchboard\Abilities\Redirects;
use RebelCode\SiteSwitchboard\Abilities\SearchReplace;
use RebelCode\SiteSwitchboard\Abilities\Seo;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Bundled {

	/**
	 * The packs that ship with the plugin, registered through the same public
	 * function a third party uses.
	 */
	public static function register(): void {
		site_switchboard_register_pack( 'acf', CustomFieldGroups::pack() );
		site_switchboard_register_pack( 'yoast', Seo::pack() );
		site_switchboard_register_pack( 'yoast-premium', Redirects::pack() );
		site_switchboard_register_pack( 'swapline', SearchReplace::pack() );
		site_switchboard_register_pack( 'woocommerce', WooCommerce::pack() );
	}
}
