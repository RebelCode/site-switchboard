<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs;

use RebelCode\SiteSwitchboard\Abilities\CustomFieldGroups;
use RebelCode\SiteSwitchboard\Abilities\Redirects;
use RebelCode\SiteSwitchboard\Abilities\Seo;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Bundled {

	public static function register(): void {
		SiteGuide::boot();
		Packs::register( 'site-guide', SiteGuide::pack() );
		Packs::register( 'acf', CustomFieldGroups::pack() );
		Packs::register( 'yoast', Seo::pack() );
		Packs::register( 'yoast-premium', Redirects::pack() );
		Packs::register( 'woocommerce', WooCommerce::pack() );
	}
}
