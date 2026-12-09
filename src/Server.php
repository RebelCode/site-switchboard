<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the bundled `wordpress/mcp-adapter` and serves our abilities at
 * `/wp-json/site-switchboard/mcp`.
 *
 * The adapter's default server (`/wp-json/mcp/mcp-adapter-default-server`) is
 * turned off only when this plugin is the one booting the adapter. Other
 * plugins (Rank Math, for one) serve their abilities through that default
 * server, and the filter that disables it is global. Which plugins use the
 * adapter is only known once they have all loaded, so the decision happens one
 * priority before the adapter initialises. Servers can only be created during
 * `mcp_adapter_init`.
 */
final class Server {

	public const SERVER_ID = 'site-switchboard';
	public const NAMESPACE = 'site-switchboard';
	public const ROUTE     = 'mcp';

	private static bool $we_booted_adapter = false;

	public static function boot(): void {
		if ( ! self::load_adapter() ) {
			return;
		}

		add_action( 'mcp_adapter_init', array( __CLASS__, 'register_server' ) );
		add_filter( 'mcp_adapter_create_default_server', array( __CLASS__, 'filter_default_server' ) );
		add_filter( 'mcp_adapter_default_server_config', array( __CLASS__, 'filter_default_server_config' ), 99 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'init', array( __CLASS__, 'maybe_boot_adapter' ), 19 );
		} else {
			add_action( 'rest_api_init', array( __CLASS__, 'maybe_boot_adapter' ), 14 );
		}
	}

	/**
	 * The adapter registers the default server's three abilities from a hook
	 * it adds when first instantiated. A plugin that instantiates it after
	 * the abilities registry has initialised (WooCommerce does, on
	 * rest_api_init) misses that hook, and the default server then logs a
	 * missing-ability error per tool. The server stays; only tools that don't
	 * exist are left out of it.
	 *
	 * @param mixed $config
	 * @return mixed
	 */
	public static function filter_default_server_config( $config ) {
		if ( ! is_array( $config ) || ! isset( $config['tools'] ) || ! is_array( $config['tools'] ) ) {
			return $config;
		}
		$config['tools'] = array_values(
			array_filter(
				$config['tools'],
				static function ( $name ) {
					return is_string( $name ) && wp_has_ability( $name );
				}
			)
		);
		return $config;
	}

	/**
	 * When another plugin instantiated our adapter copy directly, the adapter
	 * logs a deprecation because WP_MCP_VERSION, which only its own plugin
	 * class defines, is missing. It defines the constant itself right after
	 * logging, so defining it first, at the same point, only skips the log line.
	 * Left alone when the loaded copy isn't ours. The path where we boot the
	 * adapter through its plugin class defines the constant there.
	 */
	private static function declare_bundled_adapter(): void {
		if ( defined( 'WP_MCP_VERSION' ) || ! class_exists( '\WP\MCP\Core\McpAdapter', false ) ) {
			return;
		}
		$adapter = new \ReflectionClass( '\WP\MCP\Core\McpAdapter' );
		if ( 0 === strpos( wp_normalize_path( (string) $adapter->getFileName() ), wp_normalize_path( SITE_SWITCHBOARD_DIR ) ) && $adapter->hasConstant( 'VERSION' ) ) {
			// The MCP Adapter reads this exact constant to know it was bundled, so it can't carry our prefix.
			define( 'WP_MCP_VERSION', (string) $adapter->getConstant( 'VERSION' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
	}

	public static function maybe_boot_adapter(): void {
		if ( self::$we_booted_adapter ) {
			return;
		}
		if ( self::adapter_booted() ) {
			self::declare_bundled_adapter();
			return;
		}

		self::$we_booted_adapter = true;

		if ( class_exists( '\WP\MCP\Plugin' ) ) {
			\WP\MCP\Plugin::instance();
		} else {
			\WP\MCP\Core\McpAdapter::instance();
		}
	}

	/**
	 * Only suppress the adapter's site-wide default server when we were the
	 * one to boot the adapter; another plugin may depend on it.
	 *
	 * @param mixed $create
	 */
	public static function filter_default_server( $create ): bool {
		return self::$we_booted_adapter ? false : (bool) $create;
	}

	public static function we_booted_adapter(): bool {
		return self::$we_booted_adapter;
	}

	public static function available(): bool {
		return class_exists( '\WP\MCP\Core\McpAdapter' ) || is_file( self::autoload_path() );
	}

	public static function endpoint_url(): string {
		return rest_url( self::NAMESPACE . '/' . self::ROUTE );
	}

	/**
	 * WordPress matches REST routes without regard to case, and with a regex ending in `$`, which also accepts a final line break, so trailing whitespace is dropped the way it matches.
	 */
	public static function is_server_route( string $route ): bool {
		return 0 === strcasecmp( '/' . self::NAMESPACE . '/' . self::ROUTE, untrailingslashit( rtrim( $route ) ) );
	}

	public static function is_exact_server_route( string $route ): bool {
		return '/' . self::NAMESPACE . '/' . self::ROUTE === untrailingslashit( $route );
	}

	/**
	 * The route this request will dispatch, read before WordPress parses it: a POSTed or queried rest_route wins over the URL path, and every one of them is checked.
	 */
	public static function is_mcp_request(): bool {
		// phpcs:disable WordPress.Security.NonceVerification
		foreach ( array( $_POST, $_GET ) as $source ) {
			if ( isset( $source['rest_route'] ) && is_string( $source['rest_route'] ) && self::is_server_route( urldecode( wp_unslash( $source['rest_route'] ) ) ) ) {
				return true;
			}
		}
		// phpcs:enable
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only parsed to match the route, never stored or output; sanitize_text_field would strip percent-encoded octets the match depends on.
		$path = urldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$base = empty( $GLOBALS['wp_rewrite'] )
			? (string) wp_parse_url( home_url( '/' . rest_get_url_prefix() . '/' ), PHP_URL_PATH )
			: (string) wp_parse_url( rest_url(), PHP_URL_PATH );
		return '' !== $base && 0 === stripos( $path, $base ) && self::is_server_route( '/' . substr( $path, strlen( $base ) ) );
	}

	public static function reject_odd_route( $result, $server, $request ) {
		if ( $request instanceof \WP_REST_Request && self::is_server_route( (string) $request->get_route() ) && 1 === preg_match( '/[\x00-\x20\x7f]/', (string) $request->get_route() ) ) {
			return new \WP_Error( 'site_switchboard_bad_route', __( 'That is not a valid MCP endpoint address.', 'site-switchboard' ), array( 'status' => 400 ) );
		}
		return $result;
	}

	/**
	 * @param \WP\MCP\Core\McpAdapter $adapter
	 */
	public static function register_server( $adapter ): void {
		$tools = self::tools();
		Gate::log_quarantine( Gate::evaluate( self::candidate_tools() )['quarantined'] );
		if ( empty( $tools ) ) {
			return;
		}

		$adapter->create_server(
			self::SERVER_ID,
			self::NAMESPACE,
			self::ROUTE,
			__( 'Site Switchboard', 'site-switchboard' ),
			self::description(),
			SITE_SWITCHBOARD_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			McpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			$tools,
			array(),
			array(),
			array( __CLASS__, 'transport_permission_check' )
		);
	}

	public static function description(): string {
		$description = __( 'Work on this WordPress site: read content and settings, and make changes. Every change is recorded and can be undone by the site owner. Some changes wait for the owner\'s approval; when a tool says so, tell the user and repeat the same call once it is approved.', 'site-switchboard' );

		/**
		 * Filters the instructions an MCP client receives from this server.
		 *
		 * @param string $description
		 */
		return (string) apply_filters( 'site_switchboard_server_description', $description );
	}

	/**
	 * Ability names offered as tools: ours, plus other plugins' public
	 * abilities when bridging is on, minus any the owner turned off, any still
	 * held for approval, and any whose schema failed validation.
	 *
	 * @return array<int,string>
	 */
	public static function tools(): array {
		return self::tools_for( Profiles::active() );
	}

	/**
	 * The tools a connection with this profile receives, without touching the
	 * active profile. Null means no profile narrows the list.
	 *
	 * @param array<string,mixed>|null $profile
	 * @return array<int,string>
	 */
	public static function tools_for( ?array $profile ): array {
		$disabled   = (array) Settings::get( 'disabled_abilities' );
		$read_only  = (bool) Settings::get( 'read_only_mode' );
		$candidates = self::candidate_tools();
		$held       = Gate::held();
		$set_aside  = Gate::evaluate( $candidates )['quarantined'];
		$names      = array();

		foreach ( $candidates as $name ) {
			if ( in_array( $name, $disabled, true ) || in_array( $name, $held, true ) || isset( $set_aside[ $name ] ) ) {
				continue;
			}
			if ( $read_only && ! Catalog::is_readonly( $name ) ) {
				continue;
			}
			if ( null !== $profile && ! Profiles::allows_tool( $profile, $name ) ) {
				continue;
			}
			if ( RoleCeiling::active_user_id() > 0 && Catalog::is_ours( $name ) && ! Support::listable( $name ) ) {
				continue;
			}
			$names[] = $name;
		}

		return $names;
	}

	/**
	 * Every ability that could be served, before the owner's on/off choices.
	 *
	 * @return array<int,string>
	 */
	public static function candidate_tools(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}

		$bridge      = (bool) Settings::get( 'bridge_public_abilities' );
		$names       = array();
		$third_party = array();

		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 === strpos( $name, Registry::PREFIX ) && Support::owns( $name ) ) {
				$names[] = $name;
			} elseif ( 0 !== strpos( $name, Registry::PREFIX ) && self::is_bridgeable( $ability ) ) {
				$third_party[] = $name;
				if ( $bridge ) {
					$names[] = $name;
				}
			}
		}

		/**
		 * Filters the abilities served as MCP tools.
		 *
		 * @param array<int,string> $names
		 */
		$names = array_values( array_unique( array_filter( (array) apply_filters( 'site_switchboard_server_tools', $names ), 'is_string' ) ) );

		Gate::sync( array_values( array_unique( array_merge( $third_party, array_filter( $names, array( Gate::class, 'is_third_party' ) ) ) ) ) );

		return $names;
	}

	/**
	 * The transport only lets in users who can manage the site. Every ability
	 * re-checks its own permission as well. A dispatched request that arrives
	 * here without an agent Context would run with no Guard, so it is refused.
	 *
	 * @param \WP_REST_Request|null $request
	 */
	public static function transport_permission_check( $request = null ): bool {
		if ( $request instanceof \WP_REST_Request && null === Context::current() ) {
			return false;
		}
		/**
		 * Filters the capability required to connect to the MCP endpoint.
		 *
		 * @param string $capability
		 */
		return current_user_can( (string) apply_filters( 'site_switchboard_transport_capability', 'manage_options' ) );
	}

	public static function is_bridgeable( \WP_Ability $ability ): bool {
		$name = $ability->get_name();
		if ( 0 === strpos( $name, 'mcp-adapter/' ) ) {
			return false;
		}
		$meta = $ability->get_meta();
		if ( isset( $meta['mcp']['type'] ) && 'tool' !== $meta['mcp']['type'] ) {
			return false;
		}
		if ( class_exists( '\WP\MCP\Abilities\McpAbilityExposure' ) ? \WP\MCP\Abilities\McpAbilityExposure::is_public( $ability ) : self::declares_public( $meta ) ) {
			return true;
		}
		return 0 === strpos( $name, 'core/' ) && self::core_leaves_exposure_open( $meta ) && ! empty( $meta['show_in_rest'] );
	}

	/**
	 * @param array<string,mixed> $meta
	 */
	private static function declares_public( array $meta ): bool {
		$mcp = $meta['mcp'] ?? array();
		if ( ! is_array( $mcp ) ) {
			return false;
		}
		return isset( $mcp['public'] ) ? (bool) $mcp['public'] : true === ( $meta['public'] ?? false );
	}

	/**
	 * WordPress 6.9 registers its core abilities with `show_in_rest` and no
	 * public flag at all. An explicit `public` value, either way, is final.
	 *
	 * @param array<string,mixed> $meta
	 */
	private static function core_leaves_exposure_open( array $meta ): bool {
		return ! isset( $meta['public'] ) && ! ( is_array( $meta['mcp'] ?? null ) && isset( $meta['mcp']['public'] ) );
	}

	private static function autoload_path(): string {
		return SITE_SWITCHBOARD_DIR . 'vendor/autoload.php';
	}

	/**
	 * Load the bundled adapter unless another copy is already loaded; two
	 * copies declaring the same classes would fatal. Plugins that bundle an
	 * older copy (WooCommerce does) register their autoloader before this
	 * runs, so asking for the class first would load their copy. Registering
	 * ours first, ahead of theirs, makes the newer copy serve every plugin.
	 */
	private static function load_adapter(): bool {
		if ( class_exists( '\WP\MCP\Core\McpAdapter', false ) ) {
			return true;
		}

		$autoload = self::autoload_path();
		if ( is_file( $autoload ) ) {
			$loader = require $autoload; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- the plugin's own vendor/autoload.php.
			if ( $loader instanceof \Composer\Autoload\ClassLoader ) {
				$loader->unregister();
				$loader->register( true );
			}
		}

		return class_exists( '\WP\MCP\Core\McpAdapter' );
	}

	/**
	 * Has another plugin already instantiated the adapter? The adapter plugin
	 * fires `wp_mcp_init`; a plugin calling `McpAdapter::instance()` directly
	 * fires nothing, but leaves the adapter's init callback on `rest_api_init`
	 * (or `init` under WP-CLI).
	 */
	private static function adapter_booted(): bool {
		if ( did_action( 'mcp_adapter_init' ) > 0 || did_action( 'wp_mcp_init' ) > 0 ) {
			return true;
		}

		global $wp_filter;
		foreach ( array( 'rest_api_init', 'init' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if ( is_array( $function ) && $function[0] instanceof \WP\MCP\Core\McpAdapter ) {
						return true;
					}
				}
			}
		}
		return false;
	}
}
