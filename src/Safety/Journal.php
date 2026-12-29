<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsEntries;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerceBulk;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Schema;

defined( 'ABSPATH' ) || exit;

final class Journal {

	private const POST_FIELDS = array(
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_name',
		'post_author',
		'post_parent',
		'post_password',
		'menu_order',
		'comment_status',
		'ping_status',
		'post_date',
		'post_date_gmt',
		'post_type',
	);

	private const SKIP_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_markdown_cache', '_elementor_oembed_cache', '_elementor_used_global_class', '_elementor_used_global_class_preview', '_elementor_global_class_usage_indexed', '_elementor_global_class_usage_indexed_preview' );

	/**
	 * Object types whose snapshots have the post shape (fields, meta, terms)
	 * and are recorded, compared and restored one field at a time.
	 */
	private const POST_SHAPED = array( 'post', 'menu_item', 'elementor_page', 'elementor_kit' );

	/**
	 * Object types whose snapshots are flat maps of field => value. A change
	 * keeps only the fields it altered, so undoing it puts back those fields and
	 * nothing a person changed in the meantime.
	 */
	private const FIELD_MAPS = array( 'woo_product', 'woo_order', 'woo_coupon' );

	private const NO_DATE = '0000-00-00 00:00:00';

	/**
	 * Statuses whose post_date floats while post_date_gmt is unset: WordPress
	 * stamps the current time on every save, so it isn't an edit.
	 */
	private const FLOATING_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	public const ERROR_CHANGED_SINCE = 'changed_since';

	public const ERROR_RESTORE_FAILED = 'restore_failed';

	public const ERROR_COUPON_PUBLISHED = 'coupon_still_published';

	public const ERROR_COUPON_SCHEDULED = 'coupon_scheduled';

	public const ERROR_COUPON_UNPUBLISHED = 'coupon_not_published';

	public const ERROR_CODE_IN_USE = 'code_in_use';

	/** The state to restore holds scripts or other code the current user may not place. */
	public const ERROR_CODE_NOT_ALLOWED = 'code_not_allowed';

	public const ERROR_NOT_REVERSIBLE = 'not_reversible';

	/** WordPress deletes for good where it would trash, so what an agent created can't be undone. */
	public const ERROR_TRASH_OFF = 'trash_off';

	/** Another call is changing the object right now. */
	public const ERROR_BUSY = 'busy';

	/**
	 * Object type of a call to another plugin's ability. Kept as a record of
	 * what ran; there is nothing to restore it from.
	 */
	public const BRIDGED = 'bridged';

	private const BRIDGED_MAX_BYTES = 65536;

	private const BRIDGED_MAX_STRING = 2048;

	private const BRIDGED_MAX_DEPTH = 20;

	private const SECRET_WORDS = array( 'password', 'pass', 'passwd', 'passphrase', 'pwd', 'secret', 'token', 'key', 'auth', 'authorization', 'credential', 'credentials', 'signature', 'salt', 'card', 'iban', 'cvv', 'cvc', 'apikey', 'privatekey', 'clientsecret', 'licensekey', 'accesstoken' );

	/**
	 * Prefix of a value kept only as a keyed hash: a post password, or a meta
	 * value under a key that names a secret. It shows that the value changed
	 * and can't be put back.
	 */
	public const HASHED = 'site-switchboard-hashed:';

	/** Types whose entry only groups the entries of the items one call changed. */
	private const BATCHES = array( WooCommerceBulk::BATCH_TYPE, FormsEntries::BATCH_TYPE );

	private static string $last_error = '';

	private static int $unrecorded = 0;

	/** @var array<int,array<string,mixed>> */
	private static array $skipped = array();

	/**
	 * Meta keys WordPress itself adds, changes and removes in the background,
	 * such as `_encloseme` after saving content with links, and the styles and
	 * caches Elementor rebuilds when a page is viewed. They are never
	 * recorded, compared or restored.
	 *
	 * @return array<int,string>
	 */
	public static function ignored_meta(): array {
		/**
		 * Post meta keys left out of change snapshots, undo conflict checks and restores.
		 *
		 * @param array<int,string> $keys
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'site_switchboard_journal_ignored_meta', self::SKIP_META ) ) ) );
	}

	/**
	 * @param mixed $before Snapshot before the change, null when the object was created.
	 * @param mixed $after  Snapshot after the change, null when the object was deleted.
	 * @return int 0 when the database did not take the entry, for example because it is too large.
	 */
	public static function record( string $ability, string $object_type, string $object_id, $before, $after ): int {
		global $wpdb;
		$context = Context::current();
		if ( in_array( $object_type, self::POST_SHAPED, true ) ) {
			list( $before, $after ) = self::touched( $before, $after );
		} elseif ( in_array( $object_type, self::FIELD_MAPS, true ) ) {
			list( $before, $after ) = self::touched_fields( $before, $after );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			Schema::table( 'changes' ),
			array(
				'session_id'  => $context ? $context->session_id() : '',
				'client_id'   => $context ? $context->client_id() : 'local',
				'user_id'     => $context ? $context->user_id() : get_current_user_id(),
				'ability'     => $ability,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'before'      => wp_json_encode( $before ),
				'after'       => wp_json_encode( $after ),
				'profile_id'  => Profiles::active_id(),
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		$change_id = (int) $wpdb->insert_id;
		$changed   = ! ( self::BRIDGED === $object_type && is_array( $after ) && ! empty( $after['failed'] ) );
		if ( $changed ) {
			Guard::writes_done();
		}
		if ( $change_id <= 0 ) {
			// The row of a batch only groups its items, which have entries of their own.
			self::$unrecorded += $changed && ! in_array( $object_type, self::BATCHES, true ) ? 1 : 0;
			Audit::log(
				'change_not_recorded',
				array(
					'ability'     => $ability,
					'object_type' => $object_type,
					'object_id'   => $object_id,
					'reason'      => 'insert_failed',
				)
			);
			return 0;
		}

		Audit::log(
			'change_recorded',
			array(
				'change_id'   => $change_id,
				'ability'     => $ability,
				'object_type' => $object_type,
				'object_id'   => $object_id,
			)
		);

		return $change_id;
	}

	/**
	 * How many changes this request saved that have no entry.
	 */
	public static function unrecorded(): int {
		return self::$unrecorded;
	}

	/**
	 * Another plugin's input and output can carry credentials. Values under a
	 * key that names one are blanked, every other string is masked by shape,
	 * and long strings are cut.
	 *
	 * @param mixed $value
	 * @param int   $max_string Longest string kept whole; 0 keeps every string whole.
	 * @return mixed
	 */
	public static function scrub( $value, bool &$truncated, int $depth = 0, int $max_string = self::BRIDGED_MAX_STRING ) {
		if ( is_string( $value ) ) {
			$value = Redact::mask( $value );
			if ( $max_string > 0 && mb_strlen( $value ) > $max_string ) {
				$truncated = true;
				$value     = mb_substr( $value, 0, $max_string ) . '…';
			}
			return $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( $depth >= self::BRIDGED_MAX_DEPTH ) {
			$truncated = true;
			return '[…]';
		}
		$paired = self::paired_secrets( $value );
		foreach ( $value as $key => $item ) {
			$secret        = isset( $paired[ $key ] ) || ( is_string( $key ) && ( self::is_secret_key( $key ) || self::is_secret_shaped( $key, $item ) ) && null !== $item && '' !== $item );
			$value[ $key ] = $secret ? '[redacted]' : self::scrub( $item, $truncated, $depth + 1, $max_string );
		}
		return $value;
	}

	/**
	 * The values to blank in a pair such as {"option":"smtp_password","value":"…"},
	 * where the secret is named by a sibling rather than by its own key.
	 *
	 * @param array<mixed> $pair
	 * @return array<string,true> Keys of $pair.
	 */
	private static function paired_secrets( array $pair ): array {
		$secrets = array();
		foreach ( array( 'value', 'option_value', 'meta_value' ) as $key ) {
			$item = $pair[ $key ] ?? null;
			// An on/off setting about passwords or tokens holds nothing secret.
			if ( null === $item || is_bool( $item ) || ( is_scalar( $item ) && in_array( strtolower( (string) $item ), array( '', '0', '1', 'yes', 'no', 'on', 'off', 'true', 'false' ), true ) ) ) {
				continue;
			}
			foreach ( array( 'name', 'key', 'option', 'option_name', 'meta_key', 'setting' ) as $label ) {
				if ( isset( $pair[ $label ] ) && is_string( $pair[ $label ] ) && self::names_secret( $pair[ $label ], $item ) ) {
					$secrets[ $key ] = true;
					break;
				}
			}
		}
		return $secrets;
	}

	/**
	 * Stricter than is_secret_key(): a name given as data is often ordinary
	 * text, so "key" counts only next to a word that makes it a credential.
	 *
	 * @param mixed $item The value the name belongs to.
	 */
	private static function names_secret( string $name, $item ): bool {
		$words = self::words( $name );
		// More than a few spaced words is a sentence, not a name.
		if ( count( $words ) > 5 && 1 === preg_match( '/\s/', trim( $name ) ) ) {
			return false;
		}
		$clear = array_diff( self::SECRET_WORDS, array( 'key', 'auth', 'card' ) );
		if ( array_intersect( array_merge( $words, array( implode( '', $words ) ) ), $clear ) ) {
			return true;
		}
		if ( array_intersect( $words, array( 'card', 'auth' ) ) && self::is_credential_shaped( $item ) ) {
			return true;
		}
		return 1 === preg_match( '/(?:^| )(?:api|secret|private|license|licence|access|client|auth|encryption|signing|webhook|consumer|master) ?key(?: |$)/', implode( ' ', $words ) )
			|| self::is_secret_shaped( $name, $item );
	}

	/**
	 * A card number, or a long token.
	 *
	 * @param mixed $item
	 */
	private static function is_credential_shaped( $item ): bool {
		if ( ! is_string( $item ) && ! is_int( $item ) ) {
			return false;
		}
		return 1 === preg_match( '/^\d{12,19}$/', str_replace( array( ' ', '-' ), '', (string) $item ) )
			|| 1 === preg_match( '#^(?=.*(?:\d|[a-z][A-Z]))[A-Za-z0-9+/=_.~-]{20,}$#', (string) $item );
	}

	/**
	 * Names too common to blank on their own, which count when the value has
	 * the shape of a secret: a grouped licence key, or a PIN.
	 *
	 * @param mixed $item
	 */
	private static function is_secret_shaped( string $name, $item ): bool {
		if ( ! is_string( $item ) && ! is_int( $item ) ) {
			return false;
		}
		$words = self::words( $name );
		if ( array_intersect( $words, array( 'license', 'licence' ) ) ) {
			return 1 === preg_match( '/^(?=.*\d)[A-Za-z0-9]{4,}(?:-[A-Za-z0-9]{4,}){2,}$/', (string) $item );
		}
		return in_array( 'pin', $words, true ) && 1 === preg_match( '/^\d{4,8}$/', (string) $item );
	}

	/**
	 * @return array<int,string> The lowercase words of a snake_case, camelCase or spaced name.
	 */
	private static function words( string $name ): array {
		$words = preg_split( '/[^a-z0-9]+/', strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name ) ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? $words : array();
	}

	private static function is_secret_key( string $key ): bool {
		$words = self::words( $key );
		return (bool) array_intersect( array_merge( $words, array( implode( '', $words ) ) ), self::SECRET_WORDS );
	}

	/**
	 * Why the last undo_change() call returned false: ERROR_CHANGED_SINCE when
	 * the object no longer matches what the agent left, else empty.
	 */
	public static function last_error(): string {
		return self::$last_error;
	}

	public static function refuse( string $reason ): bool {
		self::$last_error = $reason;
		return false;
	}

	/**
	 * @param bool $force Undo even when the object changed after this change.
	 */
	public static function undo_change( int $change_id, bool $force = false ): bool {
		self::$last_error = '';
		$change           = self::get_change( $change_id );
		if ( null === $change ) {
			return false;
		}
		$type = (string) $change['object_type'];
		$done = ObjectLock::hold(
			in_array( $type, self::BATCHES, true ) ? WooCommerceBulk::batch_keys( $change ) : array( ObjectLock::key( $type, (string) $change['object_id'] ) ),
			static function () use ( $change_id, $force ): bool {
				return self::undo_locked( $change_id, $force );
			}
		);
		if ( is_wp_error( $done ) ) {
			return self::refuse( 'site_switchboard_busy' === $done->get_error_code() ? self::ERROR_BUSY : self::ERROR_RESTORE_FAILED );
		}
		return $done;
	}

	private static function undo_locked( int $change_id, bool $force ): bool {
		global $wpdb;
		// Read again: another undo may have finished while this one waited.
		$change = self::get_change( $change_id );
		if ( null === $change || null !== $change['undone_at'] || Importer::READ_ONLY === $change['object_type'] ) {
			return false;
		}
		if ( self::BRIDGED === $change['object_type'] ) {
			return self::refuse( self::ERROR_NOT_REVERSIBLE );
		}

		// A state that couldn't be encoded was stored empty, which would read as an object that didn't exist.
		if ( '' === (string) $change['before'] || '' === (string) $change['after'] ) {
			return self::refuse( self::ERROR_NOT_REVERSIBLE );
		}

		$before = json_decode( (string) $change['before'], true );
		$after  = json_decode( (string) $change['after'], true );

		if ( ! $force && self::changed_since( $change, $after ) ) {
			self::$last_error = self::ERROR_CHANGED_SINCE;
			Audit::log(
				'undo_refused',
				array(
					'change_id' => $change_id,
					'reason'    => self::ERROR_CHANGED_SINCE,
				)
			);
			return false;
		}

		if ( in_array( $change['object_type'], self::POST_SHAPED, true ) ) {
			list( $before, $after ) = self::touched( $before, $after );
		}

		switch ( $change['object_type'] ) {
			case 'post':
				$restored = self::restore_post( (int) $change['object_id'], $before );
				break;
			case 'option':
				$restored = self::restore_option( (string) $change['object_id'], $before );
				break;
			default:
				/**
				 * Restore an object type this class doesn't know. Return true once
				 * the object is back to its `$before` state.
				 *
				 * @param bool                $restored
				 * @param string              $object_id
				 * @param mixed               $before
				 * @param mixed               $after
				 * @param array<string,mixed> $change
				 */
				$restored = (bool) apply_filters( 'site_switchboard_journal_restore_' . sanitize_key( (string) $change['object_type'] ), false, (string) $change['object_id'], $before, $after, $change );
		}

		if ( ! $restored ) {
			self::$last_error = '' === self::$last_error ? self::ERROR_RESTORE_FAILED : self::$last_error;
			Audit::log(
				'undo_failed',
				array(
					'change_id' => $change_id,
					'reason'    => self::$last_error,
				)
			);
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::table( 'changes' ),
			array( 'undone_at' => current_time( 'mysql', true ) ),
			array( 'id' => $change_id ),
			array( '%s' ),
			array( '%d' )
		);

		Audit::log(
			'undo',
			array(
				'change_id'   => $change_id,
				'object_type' => $change['object_type'],
				'object_id'   => $change['object_id'],
				'forced'      => $force,
			)
		);

		return true;
	}

	/**
	 * Has the object changed since the agent's change, by a person or a later
	 * change? Undoing it then would silently overwrite that newer work.
	 *
	 * @param array<string,mixed> $change
	 * @param mixed               $after
	 */
	public static function changed_since( array $change, $after ): bool {
		$id     = (string) $change['object_id'];
		$shaped = in_array( $change['object_type'], self::POST_SHAPED, true );
		if ( $shaped ) {
			list( , $after ) = self::touched( json_decode( (string) $change['before'], true ), $after );
		}
		switch ( $change['object_type'] ) {
			case 'post':
				$current = self::snapshot_post( (int) $id );
				break;
			case 'option':
				$current = self::snapshot_option( $id );
				break;
			default:
				/**
				 * The current state of an object type this class doesn't know, in
				 * the same shape as the snapshots recorded for it. Leave it false
				 * when the type can't be compared.
				 *
				 * @param mixed               $current
				 * @param string              $object_id
				 * @param array<string,mixed> $change
				 */
				$current = apply_filters( 'site_switchboard_journal_snapshot_' . sanitize_key( (string) $change['object_type'] ), false, $id, $change );
				if ( false === $current ) {
					return false;
				}
		}
		$current = json_decode( (string) wp_json_encode( $current ), true );
		if ( in_array( $change['object_type'], self::FIELD_MAPS, true ) && is_array( $after ) && is_array( $current ) && null !== json_decode( (string) $change['before'], true ) ) {
			$current = array_intersect_key( $current, $after );
		}
		if ( $shaped && is_array( $after ) && is_array( $current ) && null !== json_decode( (string) $change['before'], true ) ) {
			$current = self::project( $current, $after );
		}
		return self::normalize( $after ) !== self::normalize( $current );
	}

	/**
	 * @param mixed $snapshot
	 */
	private static function is_post_shaped( $snapshot ): bool {
		return is_array( $snapshot ) && isset( $snapshot['fields'] ) && is_array( $snapshot['fields'] );
	}

	/**
	 * Only what a change touched: the fields, meta keys and taxonomies whose
	 * value differs between the two snapshots. A meta key or taxonomy that
	 * didn't exist on one side is null there. Creations and deletions are
	 * returned whole. Trimming an already trimmed pair changes nothing.
	 *
	 * @param mixed $before
	 * @param mixed $after
	 * @return array{0:mixed,1:mixed}
	 */
	public static function touched( $before, $after ): array {
		if ( ! self::is_post_shaped( $before ) || ! self::is_post_shaped( $after ) ) {
			return array( $before, $after );
		}
		$out     = array(
			array(
				'fields' => array(),
				'meta'   => array(),
				'terms'  => array(),
			),
			array(
				'fields' => array(),
				'meta'   => array(),
				'terms'  => array(),
			),
		);
		$ignored = self::ignored_meta();
		foreach ( array( 'fields', 'meta', 'terms' ) as $part ) {
			$old  = isset( $before[ $part ] ) && is_array( $before[ $part ] ) ? $before[ $part ] : array();
			$new  = isset( $after[ $part ] ) && is_array( $after[ $part ] ) ? $after[ $part ] : array();
			$keys = array_unique( array_merge( array_map( 'strval', array_keys( $old ) ), array_map( 'strval', array_keys( $new ) ) ) );
			foreach ( $keys as $key ) {
				if ( 'meta' === $part && in_array( $key, $ignored, true ) ) {
					continue;
				}
				$was = array_key_exists( $key, $old ) ? $old[ $key ] : null;
				$now = array_key_exists( $key, $new ) ? $new[ $key ] : null;
				if ( self::normalize( $was ) === self::normalize( $now ) ) {
					continue;
				}
				$out[0][ $part ][ $key ] = $was;
				$out[1][ $part ][ $key ] = $now;
			}
		}
		return $out;
	}

	/**
	 * The fields whose value differs between two flat snapshots. A creation or
	 * a deletion is kept whole.
	 *
	 * @param mixed $before
	 * @param mixed $after
	 * @return array{0:mixed,1:mixed}
	 */
	public static function touched_fields( $before, $after ): array {
		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return array( $before, $after );
		}
		$was = array();
		$now = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			$old = $before[ $key ] ?? null;
			$new = $after[ $key ] ?? null;
			if ( self::normalize( $old ) === self::normalize( $new ) ) {
				continue;
			}
			$was[ $key ] = $old;
			$now[ $key ] = $new;
		}
		return array( $was, $now );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function same( string $object_type, $before, $after ): bool {
		if ( in_array( $object_type, self::POST_SHAPED, true ) ) {
			$pair = self::touched( $before, $after );
		} else {
			$pair = self::touched_fields( $before, $after );
		}
		return Write::exact( $pair[0] ) === Write::exact( $pair[1] );
	}

	/**
	 * The parts of a full post snapshot that a trimmed one holds, absent meta
	 * keys and taxonomies as null.
	 *
	 * @param array<string,mixed> $current
	 * @param array<string,mixed> $like
	 * @return array<string,mixed>
	 */
	private static function project( array $current, array $like ): array {
		$out = array();
		foreach ( array( 'fields', 'meta', 'terms' ) as $part ) {
			$out[ $part ] = array();
			foreach ( array_keys( (array) ( $like[ $part ] ?? array() ) ) as $key ) {
				$out[ $part ][ $key ] = $current[ $part ][ $key ] ?? null;
			}
		}
		return $out;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function normalize( $value ) {
		if ( ! is_array( $value ) ) {
			return is_int( $value ) || is_float( $value ) ? (string) $value : $value;
		}
		if ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value );
		}
		return array_map( array( __CLASS__, 'normalize' ), $value );
	}

	/**
	 * @return array<int,int> Change ids undone, newest first.
	 */
	public static function undo_session( string $session_id ): array {
		global $wpdb;
		if ( '' === $session_id ) {
			return array();
		}
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE session_id = %s AND undone_at IS NULL AND object_type <> %s ORDER BY id DESC', $table, $session_id, Importer::READ_ONLY ) );

		$undone        = array();
		$skipped       = array();
		$changed_since = false;
		$failed        = false;
		foreach ( $ids as $id ) {
			if ( self::undo_change( (int) $id ) ) {
				$undone[] = (int) $id;
				continue;
			}
			$change        = self::get_change( (int) $id );
			$reason        = '' !== self::$last_error ? self::$last_error : self::ERROR_RESTORE_FAILED;
			$changed_since = $changed_since || self::ERROR_CHANGED_SINCE === $reason;
			$failed        = $failed || self::ERROR_NOT_REVERSIBLE !== $reason;
			$skipped[]     = array(
				'change_id'   => (int) $id,
				'ability'     => (string) ( $change['ability'] ?? '' ),
				'object_type' => (string) ( $change['object_type'] ?? '' ),
				'object_id'   => (string) ( $change['object_id'] ?? '' ),
				'reason'      => $reason,
			);
		}
		self::$skipped = $skipped;
		if ( ! $skipped ) {
			self::$last_error = '';
		} elseif ( $changed_since ) {
			self::$last_error = self::ERROR_CHANGED_SINCE;
		} else {
			self::$last_error = $failed ? self::ERROR_RESTORE_FAILED : self::ERROR_NOT_REVERSIBLE;
		}
		if ( $skipped ) {
			Audit::log(
				'undo_session_skipped',
				array(
					'session_id' => $session_id,
					'skipped'    => $skipped,
				)
			);
		}
		return $undone;
	}

	/**
	 * The changes the last undo_session() call left alone, newest first, each
	 * with its reason: ERROR_CHANGED_SINCE or ERROR_RESTORE_FAILED.
	 *
	 * @return array<int,array{change_id:int,ability:string,object_type:string,object_id:string,reason:string}>
	 */
	public static function last_skipped(): array {
		return self::$skipped;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get_change( int $change_id ): ?array {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $change_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Everything needed to put a post back: core fields, meta and terms.
	 *
	 * @return array<string,mixed>|null Null when the post doesn't exist.
	 */
	public static function snapshot_post( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$fields = array();
		foreach ( self::POST_FIELDS as $field ) {
			$fields[ $field ] = $post->$field;
		}
		if ( '' !== (string) $post->post_password ) {
			$fields['post_password'] = self::hashed( (string) $post->post_password );
		}
		if ( self::NO_DATE === $post->post_date_gmt && in_array( $post->post_status, self::FLOATING_STATUSES, true ) ) {
			$fields['post_date'] = self::NO_DATE;
		}

		$meta    = array();
		$ignored = self::ignored_meta();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( in_array( (string) $key, $ignored, true ) ) {
				continue;
			}
			$values       = array_map( 'maybe_unserialize', (array) $values );
			$meta[ $key ] = self::is_secret_key( (string) $key ) ? array( self::hashed( $values ) ) : $values;
		}
		/**
		 * Adds state kept outside post meta to a post snapshot, as extra meta entries.
		 *
		 * @param array<string,array<int,mixed>> $meta
		 * @param int                            $post_id
		 */
		$meta = (array) apply_filters( 'site_switchboard_journal_post_meta_snapshot', $meta, $post_id );

		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $ids ) ) {
				$terms[ $taxonomy ] = array_map( 'intval', $ids );
			}
		}

		return array(
			'fields' => $fields,
			'meta'   => $meta,
			'terms'  => $terms,
		);
	}

	/**
	 * @param mixed $value
	 */
	private static function hashed( $value ): string {
		return self::HASHED . hash_hmac( 'sha256', Write::exact( $value ), wp_salt( 'auth' ) );
	}

	/**
	 * @param mixed $value
	 */
	public static function is_hashed( $value ): bool {
		if ( is_array( $value ) && 1 === count( $value ) && isset( $value[0] ) ) {
			$value = $value[0];
		}
		return is_string( $value ) && 0 === strpos( $value, self::HASHED );
	}

	/**
	 * @return array{exists:bool,value:mixed}
	 */
	public static function snapshot_option( string $name ): array {
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		return array(
			'exists' => $value !== $missing,
			'value'  => $value === $missing ? null : $value,
		);
	}

	/**
	 * @param mixed $before
	 */
	private static function restore_post( int $post_id, $before ): bool {
		if ( null === $before ) {
			if ( ! get_post( $post_id ) ) {
				return true;
			}
			return EMPTY_TRASH_DAYS ? (bool) wp_trash_post( $post_id ) : self::refuse( self::ERROR_TRASH_OFF );
		}
		if ( ! self::is_post_shaped( $before ) ) {
			return false;
		}
		return self::restore_post_parts( $post_id, $before );
	}

	/**
	 * Puts back exactly the fields, meta keys and taxonomies in a snapshot,
	 * trimmed or whole, and leaves everything else on the post alone. A null
	 * meta key or taxonomy didn't exist before, so it is removed.
	 *
	 * @param array<string,mixed> $before
	 */
	public static function restore_post_parts( int $post_id, array $before ): bool {
		$fields = (array) $before['fields'];
		if ( isset( $fields['post_password'] ) && self::is_hashed( $fields['post_password'] ) ) {
			$current = self::snapshot_post( $post_id );
			// Only a hash was kept. Putting the post back without its password would publish protected content.
			if ( ( $current['fields']['post_password'] ?? '' ) !== $fields['post_password'] ) {
				return false;
			}
			unset( $fields['post_password'] );
		}
		if ( ! get_post( $post_id ) ) {
			if ( ! isset( $fields['post_type'], $fields['post_title'] ) ) {
				return false;
			}
			$fields['import_id'] = $post_id;
			$result              = wp_insert_post( wp_slash( $fields ), true );
			if ( is_wp_error( $result ) || (int) $result !== $post_id ) {
				return false;
			}
		} elseif ( $fields ) {
			$fields['ID'] = $post_id;
			if ( isset( $fields['post_date'] ) && self::NO_DATE !== $fields['post_date'] ) {
				$fields['edit_date'] = true;
			}
			$result = wp_update_post( wp_slash( $fields ), true );
			if ( is_wp_error( $result ) || (int) $result !== $post_id ) {
				return false;
			}
		}

		$ignored = self::ignored_meta();
		$meta    = isset( $before['meta'] ) && is_array( $before['meta'] ) ? $before['meta'] : array();
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			// A secret kept only as a hash can't be put back; whatever the post holds now stays.
			if ( in_array( $key, $ignored, true ) || self::is_hashed( $values ) ) {
				continue;
			}
			/**
			 * Restores a snapshot meta entry that isn't stored as post meta. Return true once it's handled.
			 *
			 * @param bool   $handled
			 * @param int    $post_id
			 * @param string $key
			 * @param mixed  $values
			 */
			if ( apply_filters( 'site_switchboard_journal_restore_post_meta', false, $post_id, $key, $values ) ) {
				continue;
			}
			delete_post_meta( $post_id, wp_slash( $key ) );
			foreach ( null === $values ? array() : (array) $values as $value ) {
				add_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ) );
			}
		}

		$terms = isset( $before['terms'] ) && is_array( $before['terms'] ) ? $before['terms'] : array();
		foreach ( $terms as $taxonomy => $ids ) {
			if ( taxonomy_exists( (string) $taxonomy ) ) {
				wp_set_object_terms( $post_id, array_map( 'intval', (array) $ids ), (string) $taxonomy );
			}
		}

		clean_post_cache( $post_id );
		return true;
	}

	/**
	 * @param mixed $before
	 */
	private static function restore_option( string $name, $before ): bool {
		if ( ! is_array( $before ) || ! array_key_exists( 'exists', $before ) ) {
			return false;
		}
		if ( ! $before['exists'] ) {
			delete_option( $name );
			return true;
		}
		update_option( $name, $before['value'] );
		return true;
	}
}
