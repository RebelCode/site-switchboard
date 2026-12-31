<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\ToolGate;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Compat;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Gate {

	public const CONNECTIONS_OPTION = 'site_switchboard_tool_connections';
	public const LOGGED_OPTION      = 'site_switchboard_quarantine_logged';

	private const MAX_CONNECTIONS = 100;
	private const TOUCH_INTERVAL  = 300;

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $cache = null;

	public static function boot(): void {
		add_filter( 'mcp_adapter_tools_list', array( __CLASS__, 'filter_tools_list' ), 20, 3 );
		add_filter( 'site_status_tests', array( SiteHealth::class, 'register' ) );
	}

	public static function reset(): void {
		self::$cache = null;
	}

	/**
	 * Normalised, validated definitions for the given abilities. Abilities that
	 * fail are returned under `quarantined` with the reason; the rest are
	 * unaffected.
	 *
	 * @param array<int,string> $names
	 * @return array{ok:array<string,array<string,mixed>>,quarantined:array<string,string>}
	 */
	public static function evaluate( array $names ): array {
		self::$cache = self::$cache ?? array();
		$flatten     = (bool) apply_filters( 'site_switchboard_schema_flatten_unions', false );
		$result      = array(
			'ok'          => array(),
			'quarantined' => array(),
		);

		foreach ( $names as $name ) {
			$key = $name . '|' . (int) $flatten;
			if ( ! isset( self::$cache[ $key ] ) ) {
				self::$cache[ $key ] = self::evaluate_one( $name, $flatten );
			}
			$entry = self::$cache[ $key ];
			if ( isset( $entry['reason'] ) ) {
				$result['quarantined'][ $name ] = $entry['reason'];
			} else {
				$result['ok'][ $name ] = $entry;
			}
		}

		return $result;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function evaluate_one( string $name, bool $flatten ): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! $ability instanceof \WP_Ability ) {
			return array( 'reason' => __( 'The ability is not registered.', 'site-switchboard' ) );
		}

		try {
			$input  = SchemaNormalizer::normalize( $ability->get_input_schema(), $flatten );
			$output = SchemaNormalizer::normalize( $ability->get_output_schema(), $flatten );
			$empty  = array() === (array) $ability->get_output_schema();
		} catch ( \Throwable $e ) {
			return array( 'reason' => __( 'The schema could not be read.', 'site-switchboard' ) );
		}

		if ( $input['errors'] ) {
			/* translators: %s: first schema problem */
			return array( 'reason' => sprintf( __( 'Input schema: %s', 'site-switchboard' ), $input['errors'][0] ) );
		}
		if ( ! $empty && $output['errors'] ) {
			/* translators: %s: first schema problem */
			return array( 'reason' => sprintf( __( 'Output schema: %s', 'site-switchboard' ), $output['errors'][0] ) );
		}

		return array(
			'name'        => $name,
			'label'       => (string) $ability->get_label(),
			'description' => (string) $ability->get_description(),
			'input'       => $input['schema'],
			'output'      => $empty ? null : $output['schema'],
		);
	}

	/**
	 * Third-party abilities the owner has not yet allowed.
	 *
	 * @return array<int,string>
	 */
	public static function held(): array {
		return array_values( (array) Settings::get( 'held_abilities' ) );
	}

	/**
	 * Record which third-party abilities exist. The first run lets read-only
	 * abilities start enabled and holds every other one until the owner enables
	 * it or a migration's allowlist releases it; later arrivals are held the
	 * same way. Names whose plugin has gone are dropped.
	 *
	 * @param array<int,string> $third_party Every non-ours ability, always empty while only this plugin's abilities are served.
	 */
	public static function sync( array $third_party ): void {
		if ( ! did_action( 'init' ) ) {
			return;
		}

		$settings = Settings::all();
		$known    = $settings['known_abilities'];
		$held     = $settings['held_abilities'];

		if ( ! $settings['abilities_baselined'] ) {
			Settings::update(
				array(
					'abilities_baselined' => true,
					'known_abilities'     => array_values( $third_party ),
					'held_abilities'      => array_values( array_filter( $third_party, static fn( $name ) => ! Catalog::is_readonly( $name ) ) ),
				)
			);
			return;
		}

		$arrived = array_diff( $third_party, $known );
		$known   = array_values( array_intersect( array_merge( $known, $arrived ), $third_party ) );
		$held    = array_values( array_intersect( array_merge( $held, $arrived ), $third_party ) );

		if ( $known !== $settings['known_abilities'] || $held !== $settings['held_abilities'] ) {
			Settings::update(
				array(
					'known_abilities' => $known,
					'held_abilities'  => $held,
				)
			);
		}
	}

	/**
	 * @param array<int,string> $names
	 */
	public static function fingerprint( array $names ): string {
		$names = array_values( array_unique( $names ) );
		sort( $names );
		$evaluated = self::evaluate( $names );
		$rows      = array();
		foreach ( $evaluated['ok'] as $name => $def ) {
			$rows[ $name ] = array( $def['label'], $def['description'], $def['input'], $def['output'] );
		}
		return substr( hash( 'sha256', (string) wp_json_encode( $rows ) ), 0, 16 );
	}

	/**
	 * Fingerprint of the list a client gets right now.
	 */
	public static function current_fingerprint(): string {
		return self::fingerprint( Server::tools() );
	}

	/**
	 * @param array<int,string> $names
	 * @return array{tokens:int,budget:int,over:bool,count:int,heaviest:array<int,array{name:string,tokens:int}>}
	 */
	public static function budget( array $names ): array {
		$evaluated = self::evaluate( $names );
		$sizes     = array();
		$total     = 0;
		foreach ( $evaluated['ok'] as $name => $def ) {
			$tokens         = (int) ceil( strlen( (string) wp_json_encode( SchemaNormalizer::to_wire( $def ) ) ) / 4 );
			$sizes[ $name ] = $tokens;
			$total         += $tokens;
		}
		arsort( $sizes );
		$heaviest = array();
		foreach ( array_slice( $sizes, 0, 3, true ) as $name => $tokens ) {
			$heaviest[] = array(
				'name'   => (string) $name,
				'tokens' => $tokens,
			);
		}
		$budget = (int) Settings::get( 'tool_token_budget' );

		return array(
			'tokens'   => $total,
			'budget'   => $budget,
			'over'     => $budget > 0 && $total > $budget,
			'count'    => count( $sizes ),
			'heaviest' => $heaviest,
		);
	}

	/**
	 * The budget of the largest tool list a connection profile on the site
	 * receives. With no active profile it is the site-wide list.
	 *
	 * @return array{tokens:int,budget:int,over:bool,count:int,heaviest:array<int,array{name:string,tokens:int}>}
	 */
	public static function exposed_budget(): array {
		$worst = null;
		$seen  = array();
		foreach ( Repository::all() as $profile ) {
			if ( Repository::STATUS_ACTIVE !== $profile['status'] ) {
				continue;
			}
			$key = (string) wp_json_encode( array( $profile['preset'], $profile['deny'] ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$budget       = self::budget( Server::tools_for( $profile ) );
			if ( null === $worst || $budget['tokens'] > $worst['tokens'] ) {
				$worst = $budget;
			}
		}
		return $worst ?? self::budget( Server::tools() );
	}

	/**
	 * Runs on every tools/list. Drops anything held or set aside, applies the
	 * normalised schemas, and notes the fingerprint this connection received.
	 *
	 * @param mixed $tools
	 * @param mixed $server
	 * @param mixed $schema
	 * @return mixed
	 */
	public static function filter_tools_list( $tools, $server = null, $schema = null ) {
		if ( ! is_array( $tools ) || ! $server instanceof \WP\MCP\Core\McpServer || Server::SERVER_ID !== $server->get_server_id() ) {
			return $tools;
		}

		$held      = self::held();
		$abilities = array();
		foreach ( $tools as $tool ) {
			$abilities[ $tool->getName() ] = Compat::ability_of( Compat::tool( $server, $tool->getName() ) );
		}

		$evaluated = self::evaluate( array_values( array_filter( $abilities ) ) );
		$kept      = array();
		$served    = array();

		foreach ( $tools as $tool ) {
			$ability = $abilities[ $tool->getName() ];
			if ( '' === $ability || in_array( $ability, $held, true ) || ! isset( $evaluated['ok'][ $ability ] ) ) {
				continue;
			}
			$kept[]   = self::apply_schemas( $tool, $evaluated['ok'][ $ability ], $schema );
			$served[] = $ability;
		}

		self::record_served( $served );

		return $kept;
	}

	/**
	 * Adapters that pass a schema to the list filter build tools through it.
	 * Those before 0.7, such as the copy in Elementor, pass none, and their
	 * tool class builds itself.
	 *
	 * @param object              $tool
	 * @param array<string,mixed> $def
	 * @param mixed               $schema
	 * @return object
	 */
	private static function apply_schemas( $tool, array $def, $schema ) {
		if ( ! $schema instanceof \WP\McpSchema\Schema ) {
			return self::rebuild_tool( $tool, $def );
		}
		$data = json_decode( (string) wp_json_encode( $tool ), true );
		if ( ! is_array( $data ) ) {
			return $tool;
		}

		$changed = false;
		if ( 'object' === ( $def['input']['type'] ?? '' ) && self::signature( $data['inputSchema'] ?? array() ) !== self::signature( $def['input'] ) ) {
			$data['inputSchema'] = SchemaNormalizer::to_wire( $def['input'] );
			$changed             = true;
		}
		if ( null !== $def['output'] && 'object' === ( $def['output']['type'] ?? '' ) && self::signature( $data['outputSchema'] ?? array() ) !== self::signature( $def['output'] ) ) {
			$data['outputSchema'] = SchemaNormalizer::to_wire( $def['output'] );
			$changed              = true;
		}
		if ( ! $changed ) {
			return $tool;
		}

		try {
			return $schema->fromArray( \WP\McpSchema\Record\Tool::class, $data );
		} catch ( \Throwable $e ) {
			return $tool;
		}
	}

	/**
	 * @param object              $tool
	 * @param array<string,mixed> $def
	 * @return object
	 */
	private static function rebuild_tool( $tool, array $def ) {
		if ( ! is_callable( array( $tool, 'toArray' ) ) || ! is_callable( array( get_class( $tool ), 'fromArray' ) ) ) {
			return $tool;
		}
		try {
			$data = $tool->toArray();
			foreach ( array( 'inputSchema' => $def['input'], 'outputSchema' => $def['output'] ) as $key => $wanted ) {
				if ( is_array( $wanted ) && 'object' === ( $wanted['type'] ?? '' ) ) {
					$data[ $key ] = SchemaNormalizer::to_wire( $wanted );
				}
				// This class takes the top-level properties as an array only, and writes an empty one as an object itself.
				if ( isset( $data[ $key ]['properties'] ) ) {
					$data[ $key ]['properties'] = (array) $data[ $key ]['properties'];
				}
			}
			return $tool::fromArray( $data );
		} catch ( \Throwable $e ) {
			return $tool;
		}
	}

	/**
	 * @param mixed $schema
	 */
	private static function signature( $schema ): string {
		$decoded = json_decode( (string) wp_json_encode( $schema ), true );
		return (string) wp_json_encode( is_array( $decoded ) ? self::sort_keys( $decoded ) : $decoded );
	}

	/**
	 * @param array<mixed> $value
	 * @return array<mixed>
	 */
	private static function sort_keys( array $value ): array {
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$value[ $k ] = self::sort_keys( $v );
			}
		}
		if ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * @param array<int,string> $abilities Abilities in the list a client just received.
	 */
	public static function record_served( array $abilities ): void {
		self::touch_connection( self::fingerprint( $abilities ) );
	}

	private static function touch_connection( string $fingerprint ): void {
		$context = Context::current();
		if ( null === $context ) {
			return;
		}
		$id          = $context->session_id();
		$connections = self::connections();
		$existing    = $connections[ $id ] ?? null;
		$now         = time();

		if ( $existing && $existing['fingerprint'] === $fingerprint && $now - (int) $existing['at'] < self::TOUCH_INTERVAL ) {
			return;
		}

		$connections[ $id ] = array(
			'fingerprint' => $fingerprint,
			'at'          => $now,
			'client_id'   => $context->client_id(),
			'user_id'     => $context->user_id(),
			'profile_id'  => Profiles::active_id(),
			'ceiling'     => RoleCeiling::active_role(),
		);
		uasort( $connections, static fn( $a, $b ) => (int) $b['at'] <=> (int) $a['at'] );
		update_option( self::CONNECTIONS_OPTION, array_slice( $connections, 0, self::MAX_CONNECTIONS, true ), false );
	}

	/**
	 * @return array<string,array{fingerprint:string,at:int,client_id:string,user_id:int,profile_id?:int,ceiling?:string}>
	 */
	public static function connections(): array {
		$stored = get_option( self::CONNECTIONS_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Connections that last received a different list from the one served now.
	 *
	 * @return array<string,array{fingerprint:string,at:int,client_id:string,user_id:int,profile_id?:int,ceiling?:string}>
	 */
	public static function stale_connections(): array {
		$expected = array();
		return array_filter(
			self::connections(),
			static function ( $connection ) use ( &$expected ) {
				$key = (int) ( $connection['profile_id'] ?? 0 ) . '|' . (int) $connection['user_id'] . '|' . (string) ( $connection['ceiling'] ?? '' );
				if ( ! isset( $expected[ $key ] ) ) {
					$expected[ $key ] = self::fingerprint_for( $connection );
				}
				return null !== $expected[ $key ] && $connection['fingerprint'] !== $expected[ $key ];
			}
		);
	}

	/**
	 * The fingerprint of the list a connection would receive now, worked out
	 * for its own profile and role ceiling rather than for whoever is looking.
	 * Null when its profile no longer exists.
	 *
	 * @param array{user_id:int,profile_id?:int,ceiling?:string} $connection
	 */
	private static function fingerprint_for( array $connection ): ?string {
		$user_id    = (int) $connection['user_id'];
		$profile_id = (int) ( $connection['profile_id'] ?? 0 );
		$profile    = $profile_id > 0 ? Profiles::resolve( $profile_id, $user_id ) : null;
		if ( $profile_id > 0 && null === $profile ) {
			return null;
		}
		$ceiling  = (string) ( $connection['ceiling'] ?? '' );
		$previous = get_current_user_id();
		$raised   = '' !== $ceiling && 0 === RoleCeiling::active_user_id();
		if ( $raised ) {
			wp_set_current_user( $user_id );
			RoleCeiling::activate( $user_id, $ceiling );
		}
		try {
			return self::fingerprint( Server::tools_for( $profile ) );
		} finally {
			if ( $raised ) {
				RoleCeiling::deactivate();
				wp_set_current_user( $previous );
			}
		}
	}

	public static function session_is_stale(): bool {
		$context = Context::current();
		if ( null === $context ) {
			return false;
		}
		$connections = self::connections();
		$id          = $context->session_id();
		return isset( $connections[ $id ] ) && self::current_fingerprint() !== $connections[ $id ]['fingerprint'];
	}

	/**
	 * Write one audit entry the first time an ability is set aside for a reason.
	 *
	 * @param array<string,string> $quarantined
	 */
	public static function log_quarantine( array $quarantined ): void {
		$logged = get_option( self::LOGGED_OPTION, array() );
		$logged = is_array( $logged ) ? $logged : array();
		$next   = array();
		foreach ( $quarantined as $name => $reason ) {
			$hash          = md5( $reason );
			$next[ $name ] = $hash;
			if ( ( $logged[ $name ] ?? '' ) !== $hash ) {
				Audit::log(
					'tool_set_aside',
					array(
						'ability' => $name,
						'reason'  => $reason,
					)
				);
			}
		}
		if ( $next !== $logged ) {
			update_option( self::LOGGED_OPTION, $next, false );
		}
	}

	public static function is_third_party( string $name ): bool {
		return 0 !== strpos( $name, Registry::PREFIX ) || Packs::is_third_party_ability( $name );
	}
}
