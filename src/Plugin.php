<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Admin\Connect\Page;
use RebelCode\SiteSwitchboard\Approvals\Endpoint;
use RebelCode\SiteSwitchboard\Approvals\Links;
use RebelCode\SiteSwitchboard\Approvals\Mailer;
use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Auth\DiscoveryProbe;
use RebelCode\SiteSwitchboard\Auth\OAuth;
use RebelCode\SiteSwitchboard\Digest\Digest;
use RebelCode\SiteSwitchboard\Doctor\Doctor;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\ExecutionGate;
use RebelCode\SiteSwitchboard\Safety\Privacy;
use RebelCode\SiteSwitchboard\Safety\Retention;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) );
		add_action( 'plugins_loaded', array( Server::class, 'boot' ) );

		Profiles::boot();
		require_once SITE_SWITCHBOARD_DIR . 'src/Packs/api.php';

		Context::boot();
		Registry::boot();
		ExecutionGate::boot();
		Retention::boot();
		Privacy::boot();
		OAuth::boot();
		DiscoveryProbe::boot();
		Doctor::boot();
		Gate::boot();
		LegacyBridge::boot();
		Digest::boot();
		Mailer::boot();
		Links::boot();
		Endpoint::boot();

		// Right after ExecutionGate's check, so a call it refuses isn't logged as run.
		add_action( 'wp_before_execute_ability', array( __CLASS__, 'audit_tool_call' ), 1, 1 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'site-switchboard', Migration\Cli::class );
		}

		if ( is_admin() ) {
			Menu::boot();
			Screens::boot();
			Page::boot();
		}
	}

	/**
	 * Log every ability executed during an MCP request, ours or not.
	 */
	public static function audit_tool_call( string $ability ): void {
		if ( ! ExecutionGate::take_unlogged() && null !== Context::current() ) {
			Audit::log( 'tool_call', array( 'ability' => $ability ) );
		}
	}
}
