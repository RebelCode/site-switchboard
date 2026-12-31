<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\ObjectLock;
use RebelCode\SiteSwitchboard\Safety\Unfinished;

defined( 'ABSPATH' ) || exit;

final class Write {

	/** Result field that says a saved change is missing from the history. */
	public const HISTORY_NOTE = 'history_note';

	private const LIST_OPS = array( 'add', 'remove', 'set' );

	private const POST_COLUMNS = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'status'  => 'post_status',
		'slug'    => 'post_name',
	);

	/** @var array<string,array<int,string>> Full ability name => accepted argument names. */
	private static array $registered = array();

	public static function boot(): void {
		add_filter( 'wp_ability_validate_input', array( __CLASS__, 'explain_unknown' ), 10, 3 );
	}

	/**
	 * @param array<int,string> $arguments
	 */
	public static function track( string $name, array $arguments ): void {
		self::$registered[ $name ] = $arguments;
	}

	public static function forget( string $name ): void {
		unset( self::$registered[ $name ] );
	}

	/**
	 * @return array<string,array<int,string>>
	 */
	public static function registered(): array {
		return self::$registered;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function expected_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'The "version" returned when you last read this object. If it has changed since, nothing is written and a conflict error with the current version is returned.', 'site-switchboard' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function confirm_replace_schema(): array {
		return array(
			'type'        => 'boolean',
			'description' => __( 'Needed when a set would remove items that are there now.', 'site-switchboard' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function list_patch_schema( string $what ): array {
		return array(
			'type'        => 'object',
			'description' => $what,
			'properties'  => array(
				'add'    => array( 'type' => 'array' ),
				'remove' => array( 'type' => 'array' ),
				'set'    => array( 'type' => 'array' ),
			),
		);
	}

	public static function wrap( string $name, callable $exec ): callable {
		return static function ( $input = null ) use ( $name, $exec ) {
			$input = Support::arr( $input );
			$bad   = self::unknown_arguments( $name, $input );
			return $bad ?? $exec( $input );
		};
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function unknown_arguments( string $name, array $input ): ?\WP_Error {
		if ( ! isset( self::$registered[ $name ] ) ) {
			return null;
		}
		$unknown = array_values( array_diff( array_map( 'strval', array_keys( $input ) ), self::$registered[ $name ] ) );
		if ( ! $unknown ) {
			return null;
		}
		return new \WP_Error(
			'site_switchboard_unknown_argument',
			sprintf(
				/* translators: 1: tool name, 2: unknown argument names, 3: accepted argument names */
				__( 'Unknown argument(s) for %1$s: %2$s. Accepted arguments: %3$s. Nothing was changed.', 'site-switchboard' ),
				substr( $name, strlen( Registry::PREFIX ) ),
				implode( ', ', $unknown ),
				implode( ', ', self::$registered[ $name ] )
			),
			array(
				'status'   => 400,
				'unknown'  => $unknown,
				'accepted' => self::$registered[ $name ],
			)
		);
	}

	/**
	 * @param true|\WP_Error $valid
	 * @param mixed          $input
	 * @return true|\WP_Error
	 */
	public static function explain_unknown( $valid, $input, $name ) {
		if ( is_array( $input ) && is_string( $name ) ) {
			$bad = self::unknown_arguments( $name, $input );
			if ( $bad ) {
				return $bad;
			}
		}
		return $valid;
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function guard( string $ability, array $input, bool $destructive, bool $always_approve = false, int $writes = 1 ): ?\WP_Error {
		try {
			Guard::check( $ability, $input, $destructive, $always_approve, $writes );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}
		return null;
	}

	public static function pre_guard( string $ability ): ?\WP_Error {
		try {
			Guard::pre_check( $ability );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}
		return null;
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function record( string $ability, string $object_type, string $object_id, $before, $after ): int {
		return Journal::record( $ability, $object_type, $object_id, $before, $after );
	}

	/**
	 * A string that differs whenever the value does, for comparing and hashing.
	 * JSON where JSON can hold the value, so existing hashes keep matching.
	 *
	 * @param mixed $value
	 */
	public static function exact( $value ): string {
		// wp_json_encode() rewrites invalid UTF-8, which would make different strings equal.
		$json = json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return false === $json ? 'serialized:' . serialize( $value ) : $json; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	/**
	 * A short version of a value, for agents to hold. Keyed with the site's
	 * salt, so a withheld part of the value can't be guessed from it.
	 *
	 * @param mixed $value
	 */
	public static function hash( $value ): string {
		return substr( hash_hmac( 'sha256', self::exact( $value ), wp_salt( 'auth' ) ), 0, 16 );
	}

	/**
	 * With $input, the post's status, password, type and parent count, plus
	 * only the post fields, custom fields and taxonomies the call names, so a
	 * view counter or another plugin's meta doesn't move it. A taxonomy that
	 * doesn't resolve falls back to the whole post. A call that puts a post
	 * live counts everything an agent could have changed in it before.
	 *
	 * @param array<string,mixed>|null $input
	 */
	public static function post_version( int $post_id, ?array $input = null ): string {
		$post     = get_post( $post_id );
		$modified = $post instanceof \WP_Post ? $post->post_modified_gmt : '';
		$snapshot = Journal::snapshot_post( $post_id );
		if ( null === $input || null === $snapshot ) {
			return self::hash( array( $modified, $snapshot ) );
		}
		if ( in_array( $input['status'] ?? '', Posts::PUBLISHING, true ) && ! in_array( $post->post_status, Posts::PUBLISHING, true ) ) {
			return self::hash( array( $modified, self::draft_state( $post, $snapshot ) ) );
		}
		$touched = array(
			'fields' => array(),
			'meta'   => array(),
			'terms'  => array(),
		);
		$columns = array_merge( array( 'post_status', 'post_password', 'post_type', 'post_parent' ), array_values( array_intersect_key( self::POST_COLUMNS, $input ) ) );
		foreach ( $columns as $column ) {
			$touched['fields'][ $column ] = $snapshot['fields'][ $column ] ?? null;
		}
		foreach ( array( 'meta', 'meta_changes' ) as $key ) {
			foreach ( isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? array_keys( $input[ $key ] ) : array() as $name ) {
				$touched['meta'][ (string) $name ] = $snapshot['meta'][ (string) $name ] ?? null;
			}
		}
		foreach ( array( 'terms', 'term_changes' ) as $key ) {
			foreach ( isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? array_keys( $input[ $key ] ) : array() as $name ) {
				$tax = get_taxonomy( sanitize_key( (string) $name ) );
				if ( ! $tax ) {
					return self::hash( array( $modified, $snapshot ) );
				}
				$touched['terms'][ $tax->name ] = $snapshot['terms'][ $tax->name ] ?? null;
			}
		}
		return self::hash( array( $modified, $touched ) );
	}

	/**
	 * What a post that isn't live yet would show visitors. Agents change all of
	 * it without approval, some of it through the SEO and Elementor tools.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	private static function draft_state( \WP_Post $post, array $snapshot ): array {
		$snapshot['meta'] = array_filter(
			$snapshot['meta'],
			static function ( $key ) use ( $post ): bool {
				$key = (string) $key;
				return in_array( $key, array( '_wp_page_template', '_thumbnail_id' ), true ) || PostMeta::is_elementor( $key ) || null === PostMeta::key_problem( $key, $post );
			},
			ARRAY_FILTER_USE_KEY
		);
		ksort( $snapshot['meta'] );
		return $snapshot + array( 'seo' => Seo::active() ? Seo::stored( $post ) : array() );
	}

	/**
	 * Check the caller's version, guard, snapshot, change, journal, with the
	 * object locked. What the call worked out before it got here came from the
	 * object as it was then, so it is refused when the object is different now.
	 *
	 * @param array{ability:string,type:string,id:string,input:array<string,mixed>,destructive:bool,always_approve?:bool,snapshot:callable,mutate:callable,version?:callable,current?:callable,holds?:callable,seen?:string} $a
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run( array $a ) {
		$state = $a['version'] ?? static function () use ( $a ): string {
			return self::hash( ( $a['snapshot'] )() );
		};
		$seen  = $a['seen'] ?? self::read_state( $state );
		if ( null === $seen ) {
			return self::unreadable();
		}
		return ObjectLock::hold(
			array( ObjectLock::key( $a['type'], $a['id'] ) ),
			static function () use ( $a, $state, $seen ) {
				return self::run_locked( $a, $state, $seen );
			}
		);
	}

	private static function read_state( callable $state ): ?string {
		try {
			return (string) $state();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private static function unreadable(): \WP_Error {
		return Support::error( 'forbidden', __( 'What this call would change could not be read, so it was refused and nothing was changed. Try again, and tell the site owner if it keeps happening.', 'site-switchboard' ), 403 );
	}

	/**
	 * @param array<string,mixed> $a
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function run_locked( array $a, callable $state, string $seen ) {
		$name  = Registry::PREFIX . $a['ability'];
		$input = $a['input'];

		if ( isset( $a['version'] ) ) {
			$conflict = self::check_expected( $input, $a['version'], $a['current'] ?? null, $a['holds'] ?? null );
			if ( $conflict ) {
				return $conflict;
			}
		}
		$now = self::read_state( $state );
		if ( null === $now ) {
			return self::unreadable();
		}
		if ( isset( $a['holds'] ) ? ! $a['holds']( $seen ) : ! hash_equals( $seen, $now ) ) {
			return self::conflict(
				__( 'Another change was saved here while this one was being prepared, so nothing was written. Read it again and repeat the change on top of the current version.', 'site-switchboard' ),
				isset( $a['version'] ) ? ( $a['version'] )() : null,
				$a['current'] ?? null
			);
		}
		$denied = self::guard( $name, $input, $a['destructive'], ! empty( $a['always_approve'] ) );
		if ( $denied ) {
			return $denied;
		}

		$changed = self::change( $name, $a['type'], $a['id'], $a['snapshot'], $a['mutate'] );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		$out = array_merge( (array) $changed['result'], array( 'change_id' => $changed['change_id'] ) );
		if ( isset( $a['version'] ) ) {
			$out['version'] = ( $a['version'] )();
		}
		$out['changed_fields'] = self::changed_fields( $changed['before'], $changed['after'] );
		return $out;
	}

	/**
	 * Changes an object and puts the change in the history, also when the save
	 * failed or PHP stopped before it was over but something was written. The
	 * caller holds the lock and has passed the guard.
	 *
	 * @param callable():mixed        $snapshot
	 * @param callable():mixed        $mutate   Returns an error when it failed.
	 * @param callable(int):void|null $recorded Gets the id of the entry, at shutdown too.
	 * @return array{result:mixed,before:mixed,after:mixed,change_id:int}|\WP_Error
	 */
	public static function change( string $name, string $type, string $id, callable $snapshot, callable $mutate, ?callable $recorded = null ) {
		$before = $snapshot();
		$record = static function ( $after ) use ( $name, $type, $id, $before, $recorded ): int {
			$change_id = self::record( $name, $type, $id, $before, $after );
			if ( $recorded ) {
				$recorded( $change_id );
			}
			return $change_id;
		};
		return self::watched(
			$type,
			static function () use ( $snapshot, $mutate, $record, $before ) {
				$result = $mutate();
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$after = $snapshot();
				return array(
					'result'    => $result,
					'before'    => $before,
					'after'     => $after,
					'change_id' => $record( $after ),
				);
			},
			static function () use ( $snapshot, $record, $type, $id, $before ): ?int {
				ObjectLock::forget( array( ObjectLock::key( $type, $id ) ) );
				$now = $snapshot();
				return Journal::same( $type, $before, $now ) ? null : $record( $now );
			}
		);
	}

	/**
	 * The same for something new, whose id is only known once it is stored.
	 *
	 * @param string                       $kind     Its post type or taxonomy, or with a $filter its table.
	 * @param callable(int):mixed          $snapshot
	 * @param callable():(int|\WP_Error)   $create
	 * @param string                       $filter   For what is neither: the first filter its plugin runs with the new id as the second argument.
	 * @param callable(int):?int|null      $discard  Clears away what a failed save left, and returns the id of its entry in the history. Without it what is left is only recorded.
	 * @return array{id:int,change_id:int}|\WP_Error
	 */
	public static function create( string $name, string $type, string $kind, callable $snapshot, callable $create, string $filter = '', ?callable $discard = null ) {
		global $wpdb;
		$made    = 0;
		$empty   = false;
		$is_term = 0 === strpos( ObjectLock::key( $type, '0' ), 'term:' );
		$hook    = $is_term ? 'create_term' : 'clean_post_cache';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$last = $is_term ? 0 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ID) FROM %i', '' === $filter ? $wpdb->posts : $kind ) );
		// The first thing WordPress announces about a new post or term, before any other plugin's hooks for it.
		$notice = $is_term
			? static function ( $id, $tt_id, $taxonomy ) use ( &$made, $kind ): void {
				$made = 0 === $made && $taxonomy === $kind ? (int) $id : $made;
			}
			: static function ( $id, $post ) use ( &$made, $kind, $last ): void {
				$made = 0 === $made && $id > $last && $post->post_type === $kind ? (int) $id : $made;
			};
		if ( '' !== $filter ) {
			$hook   = $filter;
			$notice = static function ( $value, $id ) use ( &$made, $last ) {
				// Its plugin can save an older one on the way.
				$made = 0 === $made && $id > $last ? (int) $id : $made;
				return $value;
			};
		}
		add_action( $hook, $notice, PHP_INT_MIN, $is_term ? 3 : 2 );
		try {
			$result = self::watched(
				$type,
				static function () use ( $name, $type, $snapshot, $create ) {
					$id = $create();
					return is_wp_error( $id ) ? $id : array(
						'id'        => $id,
						'change_id' => self::record( $name, $type, (string) $id, null, $snapshot( $id ) ),
					);
				},
				static function () use ( $name, $type, $kind, $snapshot, $is_term, $filter, $discard, &$made, &$empty ): ?int {
					ObjectLock::forget( array( ObjectLock::key( $type, (string) $made ) ) );
					if ( '' !== $filter ) {
						$there = $made > 0 && null !== $snapshot( $made );
						$empty = $made > 0 && ! $there && self::has_row( $kind, $made );
					} else {
						$there = $made > 0 && ( $is_term ? get_term( $made ) instanceof \WP_Term : get_post( $made ) instanceof \WP_Post );
					}
					if ( $there && $discard ) {
						return $discard( $made );
					}
					if ( $empty ) {
						return 0;
					}
					return $there ? self::record( $name, $type, (string) $made, null, $snapshot( $made ) ) : null;
				}
			);
			if ( $empty && is_wp_error( $result ) ) {
				/* translators: %d: ID of a form */
				$result = new \WP_Error( $result->get_error_code(), $result->get_error_message() . ' ' . sprintf( __( 'It is unfinished and has the ID %d. Tell the site owner.', 'site-switchboard' ), $made ), $result->get_error_data() );
			}
			return $result;
		} finally {
			remove_action( $hook, $notice, PHP_INT_MIN );
		}
	}

	private static function has_row( string $table, int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $table, $id ) );
	}

	/**
	 * @param callable():mixed $work   Saves and records.
	 * @param callable():?int  $settle Records what a save that wasn't finished left behind. Null when it left nothing, 0 when the entry failed.
	 * @return mixed
	 */
	private static function watched( string $type, callable $work, callable $settle ) {
		$watch = Unfinished::watch( $settle );
		$none  = '';
		try {
			$result = $work();
		} catch ( GuardException $e ) {
			$settle();
			Unfinished::done( $watch );
			throw $e;
		} catch ( \Throwable $e ) {
			$none   = ' ' . __( 'It changed nothing.', 'site-switchboard' );
			$result = new \WP_Error(
				'site_switchboard_save_stopped',
				__( 'An error stopped this save.', 'site-switchboard' ),
				array(
					'status'            => 500,
					'exception_message' => get_class( $e ) . ': ' . $e->getMessage(),
				)
			);
		}
		if ( is_wp_error( $result ) ) {
			$change_id = $settle();
			if ( null !== $change_id ) {
				// The adapter leaves the data of an error out of its answer, so the id has to be in the message.
				$result = new \WP_Error( $result->get_error_code(), $result->get_error_message() . ' ' . self::left_behind( $type, $change_id ), array_merge( (array) $result->get_error_data(), array( 'change_id' => $change_id ) ) );
			} elseif ( '' !== $none ) {
				$result = new \WP_Error( $result->get_error_code(), $result->get_error_message() . $none, $result->get_error_data() );
			}
		}
		Unfinished::done( $watch );
		return $result;
	}

	private static function left_behind( string $type, int $change_id ): string {
		if ( $change_id <= 0 ) {
			return self::not_in_history();
		}
		return Packs::can_undo( $type )
			/* translators: %d: change id */
			? sprintf( __( 'What was saved before that is change #%d, which the site owner can undo on the Activity screen.', 'site-switchboard' ), $change_id )
			/* translators: %d: change id */
			: sprintf( __( 'What was saved before that is change #%d.', 'site-switchboard' ), $change_id );
	}

	private static function not_in_history(): string {
		return __( 'What was saved before that could not be added to the change history, so it can\'t be undone there. Read it again before you repeat the call.', 'site-switchboard' );
	}

	/**
	 * Runs a call, and has its result say so when something it saved is
	 * missing from the change history.
	 *
	 * @return mixed What the call returned.
	 */
	public static function with_history_note( callable $call ) {
		$before  = Journal::unrecorded();
		$result  = $call();
		$missing = Journal::unrecorded() - $before;
		if ( 0 === $missing ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			$note    = self::not_in_history();
			return false !== strpos( $message, $note ) ? $result : new \WP_Error( $result->get_error_code(), $message . ' ' . $note, $result->get_error_data() );
		}
		if ( is_array( $result ) && self::is_map( $result ) ) {
			$result[ self::HISTORY_NOTE ] = sprintf(
				/* translators: %d: number of changes */
				_n(
					'This call saved %d change that could not be added to the change history (its change_id is 0). It is in place, so don\'t repeat it, but it can\'t be undone there.',
					'This call saved %d changes that could not be added to the change history (their change_id is 0). They are in place, so don\'t repeat them, but they can\'t be undone there.',
					$missing,
					'site-switchboard'
				),
				$missing
			);
		}
		return $result;
	}

	/**
	 * Guarded change of one post, with the post's own snapshot and version.
	 *
	 * @param array<string,mixed>                                       $input
	 * @param callable(\WP_Post):(\WP_Error|array<string,mixed>|null) $mutate Returns an error before changing anything, or extra result fields.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function post( string $ability, array $input, bool $destructive, callable $mutate ) {
		$plan = self::post_plan( $input, $mutate );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		return self::run(
			array_merge(
				$plan,
				array(
					'ability'     => $ability,
					'type'        => 'post',
					'input'       => $input,
					'destructive' => $destructive,
				)
			)
		);
	}

	/**
	 * The change description of one post for a pack's write callback: id,
	 * snapshot, version, current and mutate.
	 *
	 * @param array<string,mixed>                                       $input
	 * @param callable(\WP_Post):(\WP_Error|array<string,mixed>|null) $mutate
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function post_plan( array $input, callable $mutate ) {
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$id = $post->ID;
		return array(
			'id'       => (string) $id,
			'snapshot' => static function () use ( $id ) {
				return Journal::snapshot_post( $id );
			},
			'version'  => static function () use ( $id ) {
				return self::post_version( $id );
			},
			'current'  => static function () use ( $id ) {
				return Posts::row( get_post( $id ), array( 'id', 'title', 'status', 'modified', 'version' ) );
			},
			'mutate'   => static function () use ( $mutate, $post ) {
				$extra = $mutate( $post );
				return is_wp_error( $extra ) ? $extra : array_merge( array( 'id' => $post->ID ), $extra ?? array() );
			},
		);
	}

	/**
	 * @param array<string,mixed>                $input
	 * @param callable():string                  $version
	 * @param callable():array<string,mixed>|null $current
	 * @param callable(string):bool|null        $holds   Decides whether a version read earlier still counts, when it doesn't have to match in full.
	 */
	public static function check_expected( array $input, callable $version, ?callable $current = null, ?callable $holds = null ): ?\WP_Error {
		if ( ! isset( $input['expected'] ) ) {
			return null;
		}
		$now = $version();
		if ( $holds ? $holds( (string) $input['expected'] ) : hash_equals( $now, (string) $input['expected'] ) ) {
			return null;
		}
		return self::conflict(
			__( 'This has changed since you read it, so nothing was written. Read it again and repeat the change on top of the current version.', 'site-switchboard' ),
			$now,
			$current,
			array( 'expected' => (string) $input['expected'] )
		);
	}

	/**
	 * @param callable():array<string,mixed>|null $current
	 * @param array<string,mixed>                 $data
	 */
	private static function conflict( string $message, ?string $version, ?callable $current, array $data = array() ): \WP_Error {
		return new \WP_Error(
			'site_switchboard_conflict',
			$message,
			array( 'status' => 409 ) + $data + array(
				'current_version' => $version,
				'current'         => $current ? $current() : null,
			)
		);
	}

	/**
	 * Paths that differ between two snapshots, such as `fields.post_title` or `meta.price`.
	 *
	 * @param mixed $before
	 * @param mixed $after
	 * @return array<int,string>
	 */
	public static function changed_fields( $before, $after, string $path = '', int $depth = 0 ): array {
		if ( null === $before || null === $after ) {
			return array();
		}
		if ( $depth < 2 && is_array( $before ) && is_array( $after ) && self::is_map( $before ) && self::is_map( $after ) ) {
			$out = array();
			foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
				$out = array_merge( $out, self::changed_fields( $before[ $key ] ?? null, $after[ $key ] ?? null, '' === $path ? (string) $key : $path . '.' . $key, $depth + 1 ) );
				if ( ! array_key_exists( $key, $before ) || ! array_key_exists( $key, $after ) || ( null === $before[ $key ] ) !== ( null === $after[ $key ] ) ) {
					$out[] = '' === $path ? (string) $key : $path . '.' . $key;
				}
			}
			return array_values( array_unique( $out ) );
		}
		return self::exact( $before ) === self::exact( $after ) ? array() : array( $path );
	}

	/**
	 * @param array<mixed> $value
	 */
	private static function is_map( array $value ): bool {
		return array() === $value || array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	/**
	 * Equal for two list items that are the same. 5 and "5" are, and a string
	 * is never the same as an array or object, whatever it spells.
	 *
	 * @param mixed $item
	 */
	public static function item_key( $item ): string {
		return is_scalar( $item ) ? '=' . $item : '{' . self::exact( $item );
	}

	/**
	 * Applies add, remove or set to a list. Adding what is there and removing
	 * what is not are no-ops. A set that drops existing items needs confirm.
	 *
	 * @param array<int,mixed> $current
	 * @param mixed            $spec
	 * @return array<int,mixed>|\WP_Error
	 */
	public static function list_patch( array $current, $spec, bool $confirm, string $label ) {
		$current = array_values( $current );
		if ( ! is_array( $spec ) || array() === $spec || array_diff( array_keys( $spec ), self::LIST_OPS ) ) {
			/* translators: %s: field name */
			return Support::error( 'bad_list_change', sprintf( __( '"%s" takes an object with add, remove or set, each a list.', 'site-switchboard' ), $label ) );
		}
		foreach ( $spec as $op => $items ) {
			if ( ! is_array( $items ) ) {
				/* translators: 1: field name, 2: add, remove or set */
				return Support::error( 'bad_list_change', sprintf( __( '"%1$s": %2$s must be a list.', 'site-switchboard' ), $label, $op ) );
			}
		}
		if ( isset( $spec['set'] ) ) {
			if ( isset( $spec['add'] ) || isset( $spec['remove'] ) ) {
				/* translators: %s: field name */
				return Support::error( 'bad_list_change', sprintf( __( '"%s": set cannot be combined with add or remove.', 'site-switchboard' ), $label ) );
			}
			$keep    = array_map( array( __CLASS__, 'item_key' ), $spec['set'] );
			$dropped = array_filter(
				$current,
				static function ( $item ) use ( $keep ) {
					return ! in_array( self::item_key( $item ), $keep, true );
				}
			);
			if ( $dropped && ! $confirm ) {
				return new \WP_Error(
					'site_switchboard_confirm_replace',
					sprintf(
						/* translators: 1: field name, 2: number of items */
						__( '"%1$s": this set would remove %2$d item(s) that are there now. Use add and remove, or repeat with confirm_replace set to true.', 'site-switchboard' ),
						$label,
						count( $dropped )
					),
					array( 'status' => 409 )
				);
			}
			return array_values( $spec['set'] );
		}

		$list = $current;
		if ( ! empty( $spec['remove'] ) ) {
			$gone = array_map( array( __CLASS__, 'item_key' ), $spec['remove'] );
			$list = array_values(
				array_filter(
					$list,
					static function ( $item ) use ( $gone ) {
						return ! in_array( self::item_key( $item ), $gone, true );
					}
				)
			);
		}
		if ( ! empty( $spec['add'] ) ) {
			$have = array_map( array( __CLASS__, 'item_key' ), $list );
			foreach ( $spec['add'] as $item ) {
				if ( ! in_array( self::item_key( $item ), $have, true ) ) {
					$list[] = $item;
					$have[] = self::item_key( $item );
				}
			}
		}
		return $list;
	}

	/**
	 * Checks every meta and term change on a post and works out the final
	 * values, so nothing is written until all of it is known to be valid.
	 *
	 * @param array<string,mixed> $input meta, meta_changes, terms, term_changes, confirm_replace.
	 * @return array{meta:array<string,mixed>,delete:array<int,string>,terms:array<string,array<int,int>>,destructive:bool}|\WP_Error
	 */
	public static function prepare_extras( \WP_Post $post, array $input ) {
		$confirm = ! empty( $input['confirm_replace'] );
		$plan    = array(
			'meta'        => array(),
			'delete'      => array(),
			'terms'       => array(),
			'destructive' => false,
		);

		$meta = isset( $input['meta'] ) && is_array( $input['meta'] ) ? $input['meta'] : array();
		foreach ( $meta as $key => $value ) {
			$key   = (string) $key;
			$error = self::meta_key_error( $key, $post );
			if ( $error ) {
				return $error;
			}
			if ( PostMeta::has_marker( $value ) || PostMeta::holds_secrets( get_post_meta( $post->ID, $key, false ), $key ) ) {
				return PostMeta::withheld_error( $key );
			}
			if ( null === $value ) {
				$plan['delete'][] = $key;
				continue;
			}
			$coerced = self::coerce_meta( $key, $value, $post );
			if ( is_wp_error( $coerced ) ) {
				return $coerced;
			}
			if ( Redact::adds_masked( (string) wp_json_encode( $coerced ), (string) wp_json_encode( get_post_meta( $post->ID, $key, false ) ) ) ) {
				return Redact::masked_write_error();
			}
			$plan['meta'][ $key ] = $coerced;
		}

		$changes = isset( $input['meta_changes'] ) && is_array( $input['meta_changes'] ) ? $input['meta_changes'] : array();
		foreach ( $changes as $key => $spec ) {
			$key   = (string) $key;
			$error = self::meta_key_error( $key, $post );
			if ( $error ) {
				return $error;
			}
			if ( array_key_exists( $key, $meta ) ) {
				/* translators: %s: meta key */
				return Support::error( 'bad_list_change', sprintf( __( '"%s" is in both meta and meta_changes.', 'site-switchboard' ), $key ) );
			}
			if ( PostMeta::is_url_key( $key, $post ) ) {
				/* translators: %s: meta key */
				return Support::error( 'bad_list_change', sprintf( __( '"%s" holds one URL, so use meta to set it.', 'site-switchboard' ), $key ) );
			}
			if ( count( get_post_meta( $post->ID, $key, false ) ) > 1 ) {
				/* translators: %s: meta key */
				return Support::error( 'meta_multiple_rows', sprintf( __( '"%s" is stored as several separate values, so it cannot be changed as one list. Use meta to set it.', 'site-switchboard' ), $key ) );
			}
			if ( ! self::holds_list( $key, $post ) ) {
				/* translators: %s: meta key */
				return Support::error( 'bad_meta_type', sprintf( __( '"%s" takes a single value. Only fields registered as an array or object, or that already hold a list, take a list.', 'site-switchboard' ), $key ) );
			}
			$now = get_post_meta( $post->ID, $key, true );
			if ( PostMeta::patch_hits_withheld( $now, $spec, $key ) ) {
				return PostMeta::withheld_error( $key );
			}
			$list = is_array( $now ) ? $now : ( '' === $now || null === $now ? array() : array( $now ) );
			$new  = self::list_patch( $list, $spec, $confirm, $key );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$plan['destructive']  = $plan['destructive'] || self::drops_items( $list, $new );
			$plan['meta'][ $key ] = $new;
		}

		$terms = isset( $input['terms'] ) && is_array( $input['terms'] ) ? $input['terms'] : array();
		foreach ( $terms as $taxonomy => $ids ) {
			$tax = self::assignable_taxonomy( (string) $taxonomy, $post );
			if ( is_wp_error( $tax ) ) {
				return $tax;
			}
			$plan['terms'][ $tax->name ] = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
			$assigned                    = wp_get_object_terms( $post->ID, $tax->name, array( 'fields' => 'ids' ) );
			$plan['destructive']         = $plan['destructive'] || self::drops_items( is_wp_error( $assigned ) ? array() : array_map( 'intval', $assigned ), $plan['terms'][ $tax->name ] );
		}
		$term_changes = isset( $input['term_changes'] ) && is_array( $input['term_changes'] ) ? $input['term_changes'] : array();
		foreach ( $term_changes as $taxonomy => $spec ) {
			$tax = self::assignable_taxonomy( (string) $taxonomy, $post );
			if ( is_wp_error( $tax ) ) {
				return $tax;
			}
			if ( isset( $plan['terms'][ $tax->name ] ) ) {
				/* translators: %s: taxonomy slug */
				return Support::error( 'bad_list_change', sprintf( __( '"%s" is in both terms and term_changes.', 'site-switchboard' ), $tax->name ) );
			}
			$now = wp_get_object_terms( $post->ID, $tax->name, array( 'fields' => 'ids' ) );
			$new = self::list_patch( is_wp_error( $now ) ? array() : array_map( 'intval', $now ), self::int_items( $spec ), $confirm, $tax->name );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$plan['terms'][ $tax->name ] = array_values( array_unique( array_map( 'intval', $new ) ) );
			$plan['destructive']         = $plan['destructive'] || self::drops_items( is_wp_error( $now ) ? array() : array_map( 'intval', $now ), $plan['terms'][ $tax->name ] );
		}
		$plan['destructive'] = $plan['destructive'] || array() !== $plan['delete'];
		return $plan;
	}

	/**
	 * @param array<int,mixed> $before
	 * @param array<int,mixed> $after
	 */
	private static function drops_items( array $before, array $after ): bool {
		$kept = array_map( array( __CLASS__, 'item_key' ), $after );
		foreach ( $before as $item ) {
			if ( ! in_array( self::item_key( $item ), $kept, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed $spec
	 * @return mixed
	 */
	private static function int_items( $spec ) {
		if ( ! is_array( $spec ) ) {
			return $spec;
		}
		foreach ( $spec as $op => $items ) {
			if ( is_array( $items ) ) {
				$spec[ $op ] = array_map( 'intval', $items );
			}
		}
		return $spec;
	}

	/**
	 * @param array{meta:array<string,mixed>,delete:array<int,string>,terms:array<string,array<int,int>>} $plan
	 */
	public static function apply_extras( int $post_id, array $plan ): ?\WP_Error {
		foreach ( $plan['meta'] as $key => $value ) {
			update_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ) );
		}
		foreach ( $plan['delete'] as $key ) {
			delete_post_meta( $post_id, wp_slash( $key ) );
		}
		foreach ( $plan['terms'] as $taxonomy => $ids ) {
			$result = wp_set_object_terms( $post_id, $ids, $taxonomy );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return null;
	}

	/**
	 * Whether prepare_extras() would take the meta and terms of a post that
	 * doesn't exist yet, as far as that can be told before it does.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function takes_new( array $input, \WP_Post $draft ): bool {
		foreach ( Support::arr( $input['meta'] ?? null ) as $key => $value ) {
			$key = (string) $key;
			if ( null !== PostMeta::key_problem( $key, $draft ) || PostMeta::has_marker( $value ) || ( null !== $value && is_wp_error( self::coerce_meta( $key, $value, $draft ) ) ) ) {
				return false;
			}
		}
		foreach ( array_keys( Support::arr( $input['terms'] ?? null ) ) as $taxonomy ) {
			if ( is_wp_error( self::assignable_taxonomy( (string) $taxonomy, $draft ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function has_extras( array $input ): bool {
		foreach ( array( 'meta', 'meta_changes', 'terms', 'term_changes' ) as $key ) {
			if ( ! empty( $input[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function meta_key_error( string $key, \WP_Post $post ): ?\WP_Error {
		$problem = PostMeta::key_problem( $key, $post );
		if ( null !== $problem ) {
			/* translators: 1: meta key, 2: reason */
			return Support::error( 'meta_forbidden', sprintf( __( 'The meta key "%1$s" cannot be changed: %2$s.', 'site-switchboard' ), $key, $problem ), 403 );
		}
		if ( ! PostMeta::filter_allows( $key, $post ) && ! current_user_can( 'edit_post_meta', $post->ID, $key ) ) {
			/* translators: %s: meta key */
			return Support::error( 'meta_forbidden', sprintf( __( 'The meta key "%s" cannot be changed.', 'site-switchboard' ), $key ), 403 );
		}
		return null;
	}

	/**
	 * Casts a value to the type its key was registered with, and refuses one
	 * that cannot be. Arrays and objects are handed to WordPress as they are,
	 * never serialized here, and only for keys registered as array or object
	 * or that already hold an array.
	 *
	 * @param mixed $value
	 * @return mixed|\WP_Error
	 */
	private static function coerce_meta( string $key, $value, \WP_Post $post ) {
		if ( PostMeta::is_url_key( $key, $post ) ) {
			$url = is_string( $value ) && 1 === preg_match( '#^https?://#i', trim( $value ) ) ? esc_url_raw( trim( $value ), array( 'http', 'https' ) ) : '';
			if ( '' === $url ) {
				/* translators: %s: meta key */
				return Support::error( 'bad_meta_url', sprintf( __( '"%s" needs a full http or https URL.', 'site-switchboard' ), $key ) );
			}
			return $url;
		}
		$registered = array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $post->post_type ) );
		$type       = $registered[ $key ]['type'] ?? '';
		$bad        = static function () use ( $key, $type ) {
			/* translators: 1: meta key, 2: registered type */
			return Support::error( 'bad_meta_type', sprintf( __( '"%1$s" is registered as %2$s, and that value does not fit.', 'site-switchboard' ), $key, $type ) );
		};
		switch ( $type ) {
			case 'integer':
				return is_numeric( $value ) || is_bool( $value ) ? (int) $value : $bad();
			case 'number':
				return is_numeric( $value ) ? (float) $value : $bad();
			case 'boolean':
				return is_bool( $value ) || in_array( $value, array( 0, 1, '0', '1', 'true', 'false' ), true ) ? filter_var( $value, FILTER_VALIDATE_BOOLEAN ) : $bad();
			case 'string':
				return is_scalar( $value ) ? (string) $value : $bad();
			case 'array':
			case 'object':
				return is_array( $value ) ? $value : $bad();
		}
		if ( ( is_array( $value ) || is_object( $value ) ) && ! self::holds_list( $key, $post ) ) {
			/* translators: %s: meta key */
			return Support::error( 'bad_meta_type', sprintf( __( '"%s" takes a single value. Only fields registered as an array or object, or that already hold a list, take a list.', 'site-switchboard' ), $key ) );
		}
		return $value;
	}

	private static function holds_list( string $key, \WP_Post $post ): bool {
		$registered = array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $post->post_type ) );
		if ( in_array( $registered[ $key ]['type'] ?? '', array( 'array', 'object' ), true ) ) {
			return true;
		}
		$stored = get_post_meta( $post->ID, $key, false );
		return 1 === count( $stored ) && is_array( $stored[0] );
	}

	/**
	 * @return \WP_Taxonomy|\WP_Error
	 */
	private static function assignable_taxonomy( string $taxonomy, \WP_Post $post ) {
		$tax = get_taxonomy( sanitize_key( $taxonomy ) );
		if ( ! $tax || ! Terms::taxonomy_allowed( $tax ) || ! in_array( $post->post_type, $tax->object_type, true ) || ! current_user_can( $tax->cap->assign_terms ) ) {
			/* translators: %s: taxonomy slug */
			return Support::error( 'terms_forbidden', sprintf( __( 'Terms in "%s" cannot be assigned to this post.', 'site-switchboard' ), $taxonomy ), 403 );
		}
		return $tax;
	}
}
