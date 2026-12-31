<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Write;

defined( 'ABSPATH' ) || exit;

/**
 * Entries of Gravity Forms as update-form-entry sees them. Nothing here reads
 * or changes an answer.
 */
final class FormsGravityEntries {

	/** Their object type in the change history. */
	public const TYPE = 'gravity_entry';

	private const CAPS = array(
		'read'    => 'gravityforms_edit_entries',
		'starred' => 'gravityforms_edit_entries',
		'spam'    => 'gravityforms_edit_entries',
		'trash'   => 'gravityforms_delete_entries',
		'note'    => 'gravityforms_edit_entry_notes',
	);

	/** Where Gravity Forms keeps the status it restores an entry to. */
	private const RESTORES_TO = 'previous_status';

	/**
	 * @param string $action read, starred, spam, trash or note.
	 */
	public function allows( string $action, int $form_id ): bool {
		return \GFCommon::current_user_can_any( self::CAPS[ $action ] ) || FormsGravity::is_administrator_under_ceiling();
	}

	/**
	 * Why Gravity Forms can't do this with the entries of a form. Null when it can.
	 *
	 * @param mixed $value
	 */
	public function lacks( string $action, $value, int $form_id ): ?string {
		return 'spam' === $action && $value && ! \GFCommon::spam_enabled( $form_id )
			? __( 'Gravity Forms has no spam folder for this form, because no spam filter such as Akismet is turned on for it. Use trash instead.', 'site-switchboard' )
			: null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function state( int $entry_id ): ?array {
		$entry = \GFAPI::get_entry( $entry_id );
		if ( ! is_array( $entry ) ) {
			return null;
		}
		$back = gform_get_meta( $entry_id, self::RESTORES_TO );
		return array(
			'form_id'     => (int) $entry['form_id'],
			'date'        => (string) $entry['date_created'],
			'status'      => (string) $entry['status'],
			'restores_to' => is_string( $back ) ? $back : null,
			'read'        => (bool) $entry['is_read'],
			'starred'     => (bool) $entry['is_starred'],
		);
	}

	/**
	 * A hash of what the visitor sent, to tell whether it changed.
	 */
	public function answers( int $entry_id ): string {
		$entry = \GFAPI::get_entry( $entry_id );
		return is_array( $entry ) ? Write::hash( array_filter( $entry, 'is_numeric', ARRAY_FILTER_USE_KEY ) ) : '';
	}

	/**
	 * @param array<string,mixed> $state Any of status, read, starred and restores_to.
	 */
	public function set( int $entry_id, array $state ): bool {
		$now = $this->state( $entry_id );
		if ( null === $now || gf_upgrade()->get_submissions_block() ) {
			return false;
		}
		foreach ( array(
			'read'    => 'is_read',
			'starred' => 'is_starred',
		) as $key => $column ) {
			if ( isset( $state[ $key ] ) && $state[ $key ] !== $now[ $key ] ) {
				\GFFormsModel::update_entry_property( $entry_id, $column, (int) $state[ $key ] );
			}
		}
		if ( isset( $state['status'] ) && $state['status'] !== $now['status'] ) {
			// Into and out of spam, Gravity Forms reports the entry to Akismet, makes the post of a post form and has add-ons send it on.
			$quiet = in_array( 'spam', array( $state['status'], $now['status'] ), true );
			\GFFormsModel::update_entry_property( $entry_id, 'status', $state['status'], ! $quiet, $quiet );
		}
		if ( array_key_exists( 'restores_to', $state ) && $state['restores_to'] !== $now['restores_to'] ) {
			if ( null === $state['restores_to'] ) {
				gform_delete_meta( $entry_id, self::RESTORES_TO );
			} else {
				gform_update_meta( $entry_id, self::RESTORES_TO, $state['restores_to'] );
			}
		}
		$now = (array) $this->state( $entry_id );
		foreach ( $state as $key => $value ) {
			if ( $value !== $now[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param int $note_id Gets the ID as soon as there is one.
	 */
	public function add_note( int $entry_id, string $note, int &$note_id ): void {
		$user = wp_get_current_user();
		$made = static function ( $id ) use ( &$note_id ): void {
			$note_id = 0 === $note_id ? (int) $id : $note_id;
		};
		add_action( 'gform_post_note_added', $made, PHP_INT_MIN );
		try {
			\GFAPI::add_note( $entry_id, $user->ID, $user->display_name, $note );
		} finally {
			remove_action( 'gform_post_note_added', $made, PHP_INT_MIN );
		}
	}

	public function has_note( int $entry_id, int $note_id ): bool {
		return (bool) \GFAPI::get_notes(
			array(
				'id'       => $note_id,
				'entry_id' => $entry_id,
			)
		);
	}

	public function remove_note( int $note_id ): void {
		\GFAPI::delete_note( $note_id );
	}
}
