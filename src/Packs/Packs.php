<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs;

use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Migration\Importer;

defined( 'ABSPATH' ) || exit;

final class Packs {

	public const API_VERSION = 1;

	public const RISK_READ        = 'read';
	public const RISK_WRITE       = 'write';
	public const RISK_DESTRUCTIVE = 'destructive';

	public const STATE_ACTIVE   = 'active';
	public const STATE_INACTIVE = 'inactive';
	public const STATE_MISSING  = 'missing';

	private const SUPPORTED_API_VERSIONS = array( 1 );
	private const RISKS                  = array( self::RISK_READ, self::RISK_WRITE, self::RISK_DESTRUCTIVE );
	private const RESERVED_IDS           = array( 'site-guide', 'acf', 'yoast', 'yoast-premium', 'swapline', 'woocommerce', 'block-templates', 'global-styles', 'menu-setup', 'yoast-terms', 'elementor', 'forms' );
	private const OWN_TYPES              = array( 'post', 'option', 'term', 'menu_item', 'comment', 'attachment', Importer::READ_ONLY );
	private const MAX_SKILL_LENGTH       = 1500;
	private const REDACTED               = '[redacted]';

	/** @var array<string,Pack> */
	private static array $packs = array();

	/** @var array<string,string> Journal object type => pack id. */
	private static array $types = array();

	/** @var array<string,string> Full ability name => id of the pack that registered it. */
	private static array $registered = array();

	private static bool $abilities_ready = false;

	/** @var array<string,true>|null */
	private static ?array $pii_keys = null;

	private static bool $initialised = false;
	private static bool $bundled     = false;

	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'init' ), 5 );
	}

	public static function init(): void {
		if ( self::$initialised ) {
			return;
		}
		self::$initialised = true;

		self::$bundled = true;
		Bundled::register();
		self::$bundled = false;
	}

	/**
	 * @param array<string,mixed> $args
	 * @return true|\WP_Error
	 */
	public static function register( string $id, array $args ) {
		if ( ! self::$bundled ) {
			return new \WP_Error( 'site_switchboard_pack_closed', __( 'Only the packs that ship with the plugin can be registered.', 'site-switchboard' ) );
		}
		return self::add( $id, $args );
	}

	/**
	 * @param array<string,mixed> $args
	 * @return true|\WP_Error
	 */
	private static function add( string $id, array $args ) {
		$pack = self::build( $id, $args );
		if ( is_wp_error( $pack ) ) {
			_doing_it_wrong( 'Packs::register', esc_html( $pack->get_error_message() ), esc_html( SITE_SWITCHBOARD_VERSION ) );
			return $pack;
		}

		self::$packs[ $id ] = $pack;
		self::$pii_keys     = null;
		foreach ( $pack->restore as $type => $handlers ) {
			self::$types[ $type ] = $id;
			add_filter( 'site_switchboard_journal_restore_' . $type, self::restore_filter( $handlers['restore'] ), 10, 5 );
			if ( null !== $handlers['snapshot'] ) {
				add_filter( 'site_switchboard_journal_snapshot_' . $type, self::snapshot_filter( $handlers['snapshot'] ), 10, 3 );
			}
		}
		return true;
	}

	public static function unregister( string $id ): void {
		if ( ! isset( self::$packs[ $id ] ) ) {
			return;
		}
		foreach ( array_keys( self::$packs[ $id ]->restore ) as $type ) {
			unset( self::$types[ $type ] );
		}
		unset( self::$packs[ $id ] );
		self::$pii_keys = null;
	}

	/**
	 * Registers the abilities of every pack whose plugin is present. Call on
	 * wp_abilities_api_init.
	 */
	public static function register_abilities(): void {
		self::init();
		self::$abilities_ready = true;
		foreach ( self::$packs as $pack ) {
			if ( self::STATE_ACTIVE !== self::status( $pack )['state'] ) {
				continue;
			}
			foreach ( $pack->abilities as $ability ) {
				$full = Registry::PREFIX . $ability['name'];
				if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $full ) ) {
					continue;
				}
				self::register_ability( $pack, $ability );
				self::$registered[ $full ] = $pack->id;
			}
		}
	}

	/**
	 * @return array<string,Pack>
	 */
	public static function all(): array {
		self::init();
		return self::$packs;
	}

	public static function get( string $id ): ?Pack {
		return self::all()[ $id ] ?? null;
	}

	public static function for_ability( string $name ): ?Pack {
		if ( 0 !== strpos( $name, Registry::PREFIX ) ) {
			return null;
		}
		$short = substr( $name, strlen( Registry::PREFIX ) );
		$pack  = self::get( self::$registered[ $name ] ?? '' );
		return null !== $pack && isset( $pack->abilities[ $short ] ) ? $pack : null;
	}

	/**
	 * Whether an ability with this name is already registered by anything
	 * other than the pack, either the plugin itself or another plugin.
	 */
	private static function name_taken( string $pack, string $name ): bool {
		$full = Registry::PREFIX . $name;
		if ( ( self::$registered[ $full ] ?? '' ) === $pack ) {
			return false;
		}
		return Support::is_registered( $full ) || ( ( self::$abilities_ready || did_action( 'wp_abilities_api_init' ) ) && function_exists( 'wp_has_ability' ) && wp_has_ability( $full ) );
	}

	/**
	 * @return array<string,mixed>|null The normalised definition of a pack ability.
	 */
	public static function ability( string $name ): ?array {
		$pack = self::for_ability( $name );
		return $pack ? $pack->abilities[ substr( $name, strlen( Registry::PREFIX ) ) ] : null;
	}

	/**
	 * What a pack write will do, for its pending approval. The pack's
	 * `preview` callable gets the call's input and must only read.
	 *
	 * @param array<string,mixed> $input
	 * @return mixed Null when the ability has no preview.
	 */
	public static function preview( string $name, array $input ) {
		$ability = self::ability( $name );
		return null !== $ability && null !== $ability['preview'] ? call_user_func( $ability['preview'], $input ) : null;
	}

	/**
	 * The version of the object a pack write would change, for binding its
	 * approval to that state. The pack's `state_version` callable gets the
	 * call's input and must only read.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function state_version( string $name, array $input ): string {
		$ability = self::ability( $name );
		return null !== $ability && null !== $ability['state_version'] ? (string) call_user_func( $ability['state_version'], $input ) : '';
	}

	public static function is_third_party_ability( string $name ): bool {
		$pack = self::for_ability( $name );
		return null !== $pack && ! $pack->bundled;
	}

	/**
	 * Full ability name => tags, for every ability a pack declares.
	 *
	 * @return array<string,array<int,string>>
	 */
	public static function tags(): array {
		$map = array();
		foreach ( self::all() as $pack ) {
			foreach ( $pack->abilities as $ability ) {
				if ( self::name_taken( $pack->id, $ability['name'] ) ) {
					continue;
				}
				$map[ Registry::PREFIX . $ability['name'] ] = $ability['tags'];
			}
		}
		/**
		 * Filters the tags of pack abilities, keyed by full ability name. Connection
		 * profiles and other consumers read tags through this.
		 *
		 * @param array<string,array<int,string>> $map
		 */
		return (array) apply_filters( 'site_switchboard_pack_ability_tags', $map );
	}

	/**
	 * @return array<int,string> Full names of the abilities with the tag.
	 */
	public static function abilities_tagged( string $tag ): array {
		$tag = sanitize_key( $tag );
		return array_keys(
			array_filter(
				self::tags(),
				static function ( $tags ) use ( $tag ) {
					return in_array( $tag, (array) $tags, true );
				}
			)
		);
	}

	/**
	 * @return array{state:string,name:string}
	 */
	public static function status( Pack $pack ): array {
		$requires = $pack->requires;
		$name     = $requires['name'];
		if ( null !== $requires['detect'] ) {
			if ( (bool) call_user_func( $requires['detect'] ) ) {
				return array(
					'state' => self::STATE_ACTIVE,
					'name'  => $name,
				);
			}
		} elseif ( ! $requires['plugins'] ) {
			return array(
				'state' => self::STATE_ACTIVE,
				'name'  => $name,
			);
		}

		if ( ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = array_keys( get_plugins() );
		$state     = self::STATE_MISSING;
		foreach ( $requires['plugins'] as $file ) {
			if ( null === $requires['detect'] && is_plugin_active( $file ) ) {
				return array(
					'state' => self::STATE_ACTIVE,
					'name'  => $name,
				);
			}
			if ( in_array( $file, $installed, true ) ) {
				$state = self::STATE_INACTIVE;
			}
		}
		return array(
			'state' => $state,
			'name'  => $name,
		);
	}

	/**
	 * Does a change of this object type have a restore handler?
	 */
	public static function can_undo( string $object_type ): bool {
		return in_array( $object_type, array( 'post', 'option' ), true ) || false !== has_filter( 'site_switchboard_journal_restore_' . $object_type );
	}

	/**
	 * Skill text for the packs whose plugin is present, keyed by pack id.
	 *
	 * @return array<int,array{pack:string,label:string,guidance:string}>
	 */
	public static function skills(): array {
		$out = array();
		foreach ( self::all() as $pack ) {
			if ( ! $pack->skills || self::STATE_ACTIVE !== self::status( $pack )['state'] ) {
				continue;
			}
			$out[] = array(
				'pack'     => $pack->id,
				'label'    => $pack->label,
				'guidance' => implode( "\n", $pack->skills ),
			);
		}
		return $out;
	}

	/**
	 * Masks the personal-data fields packs declare, wherever they appear in
	 * the data. Audit entries and the change history display go through this.
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	public static function redact( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		if ( null === self::$pii_keys ) {
			self::$pii_keys = array();
			foreach ( self::$packs as $pack ) {
				foreach ( $pack->pii as $field ) {
					self::$pii_keys[ self::pii_key( $field ) ] = true;
				}
				foreach ( $pack->abilities as $ability ) {
					foreach ( $ability['pii'] as $field ) {
						self::$pii_keys[ self::pii_key( $field ) ] = true;
					}
				}
			}
		}
		if ( ! self::$pii_keys ) {
			return $data;
		}
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && isset( self::$pii_keys[ self::pii_key( $key ) ] ) ) {
				$data[ $key ] = self::REDACTED;
			} else {
				$data[ $key ] = self::redact( $value );
			}
		}
		return $data;
	}

	private static function pii_key( string $key ): string {
		return strtolower( ltrim( $key, '_' ) );
	}

	/**
	 * @param array<string,mixed> $args
	 * @return Pack|\WP_Error
	 */
	private static function build( string $id, array $args ) {
		if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $id ) ) {
			return self::invalid( $id, __( 'the pack id may use lowercase letters, numbers and hyphens only', 'site-switchboard' ) );
		}
		if ( isset( self::$packs[ $id ] ) ) {
			return self::invalid( $id, __( 'a pack with this id is already registered', 'site-switchboard' ) );
		}
		if ( ! self::$bundled && in_array( $id, self::RESERVED_IDS, true ) ) {
			return self::invalid( $id, __( 'this id is reserved for a pack that ships with the plugin', 'site-switchboard' ) );
		}
		$api = isset( $args['api_version'] ) ? (int) $args['api_version'] : self::API_VERSION;
		if ( ! in_array( $api, self::SUPPORTED_API_VERSIONS, true ) ) {
			/* translators: %d: api version */
			return self::invalid( $id, sprintf( __( 'api_version %d is not supported', 'site-switchboard' ), $api ) );
		}
		$label = isset( $args['label'] ) ? trim( (string) $args['label'] ) : '';
		if ( '' === $label ) {
			return self::invalid( $id, __( 'label is required', 'site-switchboard' ) );
		}

		$restore = self::normalise_restore( $id, isset( $args['restore'] ) && is_array( $args['restore'] ) ? $args['restore'] : array() );
		if ( is_wp_error( $restore ) ) {
			return $restore;
		}

		$pack_tags = self::tag_list( $args['tags'] ?? array() );
		$pack_pii  = self::name_list( $args['pii'] ?? array() );
		$abilities = array();
		foreach ( isset( $args['abilities'] ) && is_array( $args['abilities'] ) ? $args['abilities'] : array() as $name => $def ) {
			$ability = self::normalise_ability( $id, (string) $name, is_array( $def ) ? $def : array(), $pack_tags, array_keys( $restore ) );
			if ( is_wp_error( $ability ) ) {
				return $ability;
			}
			$abilities[ $ability['name'] ] = $ability;
		}
		if ( ! $abilities ) {
			return self::invalid( $id, __( 'a pack needs at least one ability', 'site-switchboard' ) );
		}

		$requires = isset( $args['requires'] ) && is_array( $args['requires'] ) ? $args['requires'] : array();
		$detect   = isset( $requires['detect'] ) && is_callable( $requires['detect'] ) ? $requires['detect'] : null;

		$skills = array();
		foreach ( (array) ( $args['skills'] ?? array() ) as $text ) {
			$text = trim( wp_strip_all_tags( (string) $text ) );
			if ( '' !== $text ) {
				$skills[] = substr( $text, 0, self::MAX_SKILL_LENGTH );
			}
		}

		return new Pack(
			array(
				'id'          => $id,
				'label'       => $label,
				'version'     => isset( $args['version'] ) ? (string) $args['version'] : '',
				'description' => isset( $args['description'] ) ? (string) $args['description'] : '',
				'bundled'     => self::$bundled,
				'requires'    => array(
					'plugins' => array_values( array_filter( array_map( 'strval', (array) ( $requires['plugin'] ?? array() ) ) ) ),
					'name'    => isset( $requires['name'] ) ? (string) $requires['name'] : '',
					'detect'  => $detect,
				),
				'tags'        => $pack_tags,
				'pii'         => $pack_pii,
				'skills'      => $skills,
				'restore'     => $restore,
				'abilities'   => $abilities,
			)
		);
	}

	/**
	 * @param array<int,string> $types Journal types this pack restores.
	 * @param array<string,mixed> $def
	 * @param array<int,string> $pack_tags
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function normalise_ability( string $pack, string $name, array $def, array $pack_tags, array $types ) {
		$fail = static function ( string $why ) use ( $pack, $name ) {
			/* translators: 1: ability name, 2: reason */
			return self::invalid( $pack, sprintf( __( 'ability "%1$s": %2$s', 'site-switchboard' ), $name, $why ) );
		};

		if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $name ) ) {
			return $fail( __( 'the name may use lowercase letters, numbers and hyphens only', 'site-switchboard' ) );
		}
		if ( ! self::$bundled && 0 !== strpos( $name, $pack . '-' ) ) {
			/* translators: %s: pack id */
			return $fail( sprintf( __( 'names must start with "%s-" so they cannot collide with other packs', 'site-switchboard' ), $pack ) );
		}
		foreach ( self::$packs as $other ) {
			if ( isset( $other->abilities[ $name ] ) ) {
				return $fail( __( 'another pack already registers this name', 'site-switchboard' ) );
			}
		}
		if ( self::name_taken( $pack, $name ) ) {
			return $fail( __( 'an ability with this name already exists', 'site-switchboard' ) );
		}
		foreach ( array( 'label', 'description' ) as $required ) {
			if ( empty( $def[ $required ] ) || ! is_string( $def[ $required ] ) ) {
				/* translators: %s: argument name */
				return $fail( sprintf( __( '%s is required', 'site-switchboard' ), $required ) );
			}
		}
		if ( empty( $def['permission'] ) || ! is_callable( $def['permission'] ) ) {
			return $fail( __( 'permission must be a callable', 'site-switchboard' ) );
		}

		$risk = isset( $def['risk'] ) ? (string) $def['risk'] : self::RISK_WRITE;
		if ( ! in_array( $risk, self::RISKS, true ) ) {
			return $fail( __( 'risk must be read, write or destructive', 'site-switchboard' ) );
		}

		$write   = $def['write'] ?? null;
		$execute = $def['execute'] ?? null;
		if ( ( null === $write ) === ( null === $execute ) ) {
			return $fail( __( 'give either execute or write', 'site-switchboard' ) );
		}
		if ( null !== $write && ( ! is_callable( $write ) || self::RISK_READ === $risk ) ) {
			return $fail( __( 'write must be a callable and the risk must be write or destructive', 'site-switchboard' ) );
		}
		$always = $def['always_approve'] ?? false;
		if ( ! is_bool( $always ) && ! is_callable( $always ) ) {
			return $fail( __( 'always_approve must be true, false or a callable', 'site-switchboard' ) );
		}
		if ( null !== $execute && ! is_callable( $execute ) ) {
			return $fail( __( 'execute must be a callable', 'site-switchboard' ) );
		}
		$preview = $def['preview'] ?? null;
		if ( null !== $preview && ( ! is_callable( $preview ) || self::RISK_READ === $risk ) ) {
			return $fail( __( 'preview must be a callable and the risk must be write or destructive', 'site-switchboard' ) );
		}
		$state = $def['state_version'] ?? null;
		if ( null !== $state && ( ! is_callable( $state ) || self::RISK_READ === $risk ) ) {
			return $fail( __( 'state_version must be a callable and the risk must be write or destructive', 'site-switchboard' ) );
		}

		$properties = isset( $def['input'] ) && is_array( $def['input'] ) ? $def['input'] : array();
		$versioned  = self::RISK_READ !== $risk && ! empty( $def['versioned'] );
		if ( $versioned && isset( $properties['expected'] ) ) {
			return $fail( __( 'expected is added for versioned abilities, so input must not define it', 'site-switchboard' ) );
		}

		$type = isset( $def['object_type'] ) ? sanitize_key( (string) $def['object_type'] ) : '';
		$undo = self::RISK_READ !== $risk && '' !== $type && ( in_array( $type, $types, true ) || self::can_undo( $type ) );
		if ( '' === $type ) {
			$type = $pack;
		}

		$tags = array_merge( $pack_tags, self::tag_list( $def['tags'] ?? array() ) );
		if ( self::RISK_READ === $risk ) {
			$tags[] = 'read-only';
		}

		return array(
			'name'        => $name,
			'label'       => $def['label'],
			'description' => $def['description'],
			'category'    => isset( $def['category'] ) ? (string) $def['category'] : Registry::CATEGORY_CONTENT,
			'properties'  => $properties,
			'required'    => isset( $def['required'] ) ? array_values( (array) $def['required'] ) : array(),
			'output'      => isset( $def['output'] ) && is_array( $def['output'] ) ? $def['output'] : array( 'type' => 'object' ),
			'risk'        => $risk,
			'permission'  => $def['permission'],
			'execute'     => $execute,
			'write'       => $write,
			'self_guarded' => ! empty( $def['self_guarded'] ) && self::$bundled,
			'object_type' => $type,
			'versioned'   => $versioned,
			'idempotent'  => ! empty( $def['idempotent'] ),
			'undo'        => $undo,
			'destructive' => self::RISK_DESTRUCTIVE === $risk || ( self::RISK_READ !== $risk && ! $undo ),
			'always_approve' => self::RISK_READ === $risk ? false : $always,
			'preview'     => $preview,
			'state_version' => $state,
			'tags'        => array_values( array_unique( $tags ) ),
			'pii'         => self::name_list( $def['pii'] ?? array() ),
		);
	}

	/**
	 * @param array<string,mixed> $restore
	 * @return array<string,array{restore:callable,snapshot:?callable}>|\WP_Error
	 */
	private static function normalise_restore( string $pack, array $restore ) {
		$out = array();
		foreach ( $restore as $type => $handlers ) {
			$key = sanitize_key( (string) $type );
			if ( '' === $key || $key !== (string) $type ) {
				return self::invalid( $pack, __( 'a restore object type may use lowercase letters, numbers, hyphens and underscores only', 'site-switchboard' ) );
			}
			if ( in_array( $key, self::OWN_TYPES, true ) || isset( self::$types[ $key ] ) ) {
				/* translators: %s: object type */
				return self::invalid( $pack, sprintf( __( 'the object type "%s" already has a restore handler', 'site-switchboard' ), $key ) );
			}
			if ( ! is_array( $handlers ) || empty( $handlers['restore'] ) || ! is_callable( $handlers['restore'] ) ) {
				/* translators: %s: object type */
				return self::invalid( $pack, sprintf( __( 'the restore handler for "%s" must be a callable', 'site-switchboard' ), $key ) );
			}
			$out[ $key ] = array(
				'restore'  => $handlers['restore'],
				'snapshot' => isset( $handlers['snapshot'] ) && is_callable( $handlers['snapshot'] ) ? $handlers['snapshot'] : null,
			);
		}
		return $out;
	}

	/**
	 * @param mixed $tags
	 * @return array<int,string>
	 */
	private static function tag_list( $tags ): array {
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', (array) $tags ) ) ) ) );
	}

	/**
	 * @param mixed $names
	 * @return array<int,string>
	 */
	private static function name_list( $names ): array {
		return array_values( array_unique( array_filter( array_map( 'strval', (array) $names ), 'strlen' ) ) );
	}

	private static function invalid( string $pack, string $why ): \WP_Error {
		/* translators: 1: pack id, 2: reason */
		return new \WP_Error( 'site_switchboard_invalid_pack', sprintf( __( 'Ability pack "%1$s" was not registered: %2$s.', 'site-switchboard' ), $pack, $why ) );
	}

	private static function restore_filter( callable $handler ): callable {
		return static function ( $restored, $object_id = '', $before = null, $after = null, $change = array() ) use ( $handler ) {
			return (bool) call_user_func( $handler, (string) $object_id, $before, $after, (array) $change );
		};
	}

	private static function snapshot_filter( callable $handler ): callable {
		return static function ( $current, $object_id = '', $change = array() ) use ( $handler ) {
			return call_user_func( $handler, (string) $object_id, (array) $change );
		};
	}

	/**
	 * @param array<string,mixed> $ability
	 */
	private static function register_ability( Pack $pack, array $ability ): void {
		$exec = $ability['execute'];
		if ( null !== $ability['write'] ) {
			$exec = self::managed_write( $ability );
		} elseif ( self::RISK_READ !== $ability['risk'] && ! $ability['self_guarded'] ) {
			$exec = self::guarded( $ability );
		}

		$category = $ability['category'];
		if ( ! function_exists( 'wp_has_ability_category' ) || ! wp_has_ability_category( $category ) ) {
			$category = Registry::CATEGORY_CONTENT;
		}

		Support::register(
			$ability['name'],
			array(
				'label'       => $ability['label'],
				'description' => $ability['description'],
				'category'    => $category,
				'properties'  => $ability['properties'],
				'required'    => $ability['required'],
				'exec'        => $exec,
				'perm'        => $ability['permission'],
				'ro'          => self::RISK_READ === $ability['risk'],
				'destructive' => $ability['destructive'],
				'idempotent'  => $ability['idempotent'],
				'versioned'   => $ability['versioned'],
				'output'      => $ability['output'],
			)
		);
	}

	/**
	 * Guard, expected version, snapshots and the journal entry come from the
	 * shared Write helper; the pack only describes the change.
	 *
	 * @param array<string,mixed> $ability
	 */
	private static function managed_write( array $ability ): callable {
		$short   = $ability['name'];
		$write   = $ability['write'];
		$type    = $ability['object_type'];
		$default = self::RISK_DESTRUCTIVE === $ability['risk'];
		$no_undo = ! $ability['undo'];
		$always  = $ability['always_approve'];
		return static function ( $input = null ) use ( $short, $write, $type, $default, $no_undo, $always ) {
			$input = Support::arr( $input );
			$plan  = call_user_func( $write, $input );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			if ( ! is_array( $plan ) || ! isset( $plan['id'], $plan['snapshot'], $plan['mutate'] ) ) {
				return Support::error( 'bad_pack_write', __( 'This pack returned an incomplete change description, so nothing was changed.', 'site-switchboard' ), 500 );
			}
			$plan['ability']     = $short;
			$plan['input']       = $input;
			$plan['type']        = $type;
			$plan['id']          = (string) $plan['id'];
			$plan['destructive'] = ( array_key_exists( 'destructive', $plan ) ? (bool) $plan['destructive'] : $default ) || $no_undo;
			$plan['always_approve'] = self::forced( $always, $input ) || ! empty( $plan['always_approve'] );
			return Write::run( $plan );
		};
	}

	/**
	 * A write the pack runs itself still passes Guard before it starts.
	 *
	 * @param array<string,mixed> $ability
	 */
	private static function guarded( array $ability ): callable {
		$full    = Registry::PREFIX . $ability['name'];
		$execute = $ability['execute'];
		$floor   = $ability['destructive'];
		$always  = $ability['always_approve'];
		return static function ( $input = null ) use ( $full, $execute, $floor, $always ) {
			$input  = Support::arr( $input );
			$denied = Write::guard( $full, $input, $floor, self::forced( $always, $input ) );
			return $denied ?? call_user_func( $execute, $input );
		};
	}

	/**
	 * @param bool|callable       $always
	 * @param array<string,mixed> $input
	 */
	private static function forced( $always, array $input ): bool {
		return is_bool( $always ) ? $always : (bool) call_user_func( $always, $input );
	}
}
