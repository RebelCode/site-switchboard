<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin;

use RebelCode\SiteSwitchboard\Server;

defined( 'ABSPATH' ) || exit;

final class Menu {

	public const SLUG       = 'site-switchboard';
	public const CAPABILITY = 'manage_options';

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register' ) );
	}

	/**
	 * Sub-pages as slug => title. Later modules replace a page's renderer
	 * through the `site_switchboard_admin_page_{slug}` action.
	 *
	 * @return array<string,string>
	 */
	public static function pages(): array {
		return array(
			self::SLUG                  => __( 'Connect', 'site-switchboard' ),
			self::SLUG . '-activity'    => __( 'Activity', 'site-switchboard' ),
			self::SLUG . '-approvals'   => __( 'Approvals', 'site-switchboard' ),
			self::SLUG . '-tools'       => __( 'Tools', 'site-switchboard' ),
			self::SLUG . '-site-guide'  => __( 'Site guide', 'site-switchboard' ),
			self::SLUG . '-connections' => __( 'Connections', 'site-switchboard' ),
			self::SLUG . '-audit'       => __( 'Audit log', 'site-switchboard' ),
			self::SLUG . '-settings'    => __( 'Settings', 'site-switchboard' ),
			self::SLUG . '-migrate'     => __( 'Migrate', 'site-switchboard' ),
		);
	}

	public static function register(): void {
		add_menu_page(
			__( 'Site Switchboard', 'site-switchboard' ),
			__( 'Site Switchboard', 'site-switchboard' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-superhero-alt',
			81
		);

		foreach ( self::pages() as $slug => $title ) {
			add_submenu_page( self::SLUG, $title, $title, self::CAPABILITY, $slug, array( __CLASS__, 'render' ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::SLUG;
		$pages = self::pages();
		if ( ! isset( $pages[ $slug ] ) ) {
			$slug = self::SLUG;
		}

		if ( has_action( 'site_switchboard_admin_page_' . $slug ) ) {
			do_action( 'site_switchboard_admin_page_' . $slug );
			return;
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $pages[ $slug ] ) . '</h1>';
		if ( self::SLUG === $slug ) {
			echo '<p>' . esc_html__( 'MCP endpoint:', 'site-switchboard' ) . ' <code>' . esc_html( Server::endpoint_url() ) . '</code></p>';
		}
		echo '<p>' . esc_html__( 'This screen is coming soon.', 'site-switchboard' ) . '</p>';
		echo '</div>';
	}
}
