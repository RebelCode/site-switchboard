<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs;

use RebelCode\SiteSwitchboard\Abilities\CustomFieldGroups;
use RebelCode\SiteSwitchboard\Abilities\GlobalStyles;
use RebelCode\SiteSwitchboard\Abilities\Menus;
use RebelCode\SiteSwitchboard\Abilities\Redirects;
use RebelCode\SiteSwitchboard\Abilities\Seo;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Abilities\Templates;
use RebelCode\SiteSwitchboard\Abilities\TermSeo;
use RebelCode\SiteSwitchboard\Packs\Bundled\Elementor;
use RebelCode\SiteSwitchboard\Packs\Bundled\Forms;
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
		Packs::register( 'block-templates', Templates::pack() );
		Packs::register( 'global-styles', GlobalStyles::pack() );
		Packs::register( 'menu-setup', Menus::pack() );
		Packs::register( 'yoast-terms', TermSeo::pack() );
		Packs::register( 'elementor', Elementor::pack() );
		Packs::register( 'forms', Forms::pack() );
	}
}
