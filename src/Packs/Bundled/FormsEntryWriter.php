<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

defined( 'ABSPATH' ) || exit;

/**
 * The entries of one form plugin as update-form-entry sees them. Nothing here
 * reads or changes an answer.
 */
interface FormsEntryWriter {

	/** Its entries' object type in the change history. */
	public function type(): string;

	/**
	 * @param string $action read, starred, spam, trash or note.
	 */
	public function allows( string $action, int $form_id ): bool;

	/**
	 * Why the plugin can't do this with the entries of a form. Null when it can.
	 *
	 * @param mixed $value
	 */
	public function lacks( string $action, $value, int $form_id ): ?string;

	/**
	 * @return array<string,mixed>|null form_id, date, status (active, spam, trash or one of the plugin's own), read and starred, and restores_to where the plugin keeps the status an entry goes back to.
	 */
	public function state( int $entry_id ): ?array;

	/**
	 * @param array<string,mixed> $state Any of status, read, starred and restores_to.
	 */
	public function set( int $entry_id, array $state ): bool;

	/**
	 * @param int $note_id Gets the ID as soon as there is one.
	 */
	public function add_note( int $entry_id, string $note, int &$note_id ): void;

	public function has_note( int $entry_id, int $note_id ): bool;

	public function remove_note( int $note_id ): void;
}
