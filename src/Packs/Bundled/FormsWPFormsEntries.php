<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

defined( 'ABSPATH' ) || exit;

/**
 * The entries of the paid WPForms, changed through the calls the free version
 * makes to their store. What the free version doesn't show how to do is
 * refused: spam, notes, and taking an entry out of the trash.
 */
final class FormsWPFormsEntries implements FormsEntryWriter {

	private const CAPS = array(
		'read'    => 'edit_entries_form_single',
		'starred' => 'edit_entries_form_single',
		'spam'    => 'edit_entries_form_single',
		'trash'   => 'delete_entries_form_single',
		'note'    => 'edit_entries_form_single',
	);

	public function type(): string {
		return 'wpforms_entry';
	}

	public function allows( string $action, int $form_id ): bool {
		return wpforms_current_user_can( self::CAPS[ $action ], $form_id );
	}

	public function lacks( string $action, $value, int $form_id ): ?string {
		$can = in_array( $action, array( 'read', 'starred' ), true ) || ( 'trash' === $action && $value );
		return $can ? null : __( 'For WPForms this tool can only mark entries as read or unread, star them and move them to the trash. Spam, notes and taking an entry out of the trash are done on the entries screen of WPForms.', 'site-switchboard' );
	}

	public function state( int $entry_id ): ?array {
		$store = wpforms()->obj( 'entry' );
		$row   = is_object( $store ) ? $store->get( $entry_id, array( 'cap' => false ) ) : null;
		return $row ? array(
			'form_id' => (int) $row->form_id,
			'date'    => (string) ( $row->date ?? '' ),
			'status'  => '' === (string) ( $row->status ?? '' ) ? 'active' : (string) $row->status,
			'read'    => ! empty( $row->viewed ),
			'starred' => ! empty( $row->starred ),
		) : null;
	}

	public function set( int $entry_id, array $state ): bool {
		$row = array();
		foreach ( array(
			'read'    => 'viewed',
			'starred' => 'starred',
		) as $key => $column ) {
			if ( isset( $state[ $key ] ) ) {
				$row[ $column ] = (int) $state[ $key ];
			}
		}
		if ( isset( $state['status'] ) ) {
			$row['status'] = 'active' === $state['status'] ? '' : $state['status'];
		}
		wpforms()->obj( 'entry' )->update( $entry_id, $row, '', '', array( 'cap' => false ) );
		return array_intersect_key( (array) $this->state( $entry_id ), $state ) == $state; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- in any order.
	}

	public function add_note( int $entry_id, string $note, int &$note_id ): void {
	}

	public function has_note( int $entry_id, int $note_id ): bool {
		return false;
	}

	public function remove_note( int $note_id ): void {
	}
}
