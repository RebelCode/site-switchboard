<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

defined( 'ABSPATH' ) || exit;

/**
 * One form plugin as the tools that change forms see it. stored() and save()
 * deal in a form exactly as the plugin keeps it. open() takes one up, the
 * methods after it read and change that copy, and form() gives it back.
 * Nothing reaches the site before save() or insert().
 */
interface FormsWriter {

	/** The field types the tools know, by their own names. */
	public const TYPES = array( 'text', 'paragraph', 'email', 'phone', 'number', 'website', 'date', 'dropdown', 'radio', 'checkboxes', 'name', 'address', 'consent' );

	public const WITH_CHOICES = array( 'dropdown', 'radio', 'checkboxes' );

	/** Where add_field() and move_field() put a field, instead of after another. */
	public const AT_START = 'start';

	public function label(): string;

	/** Its forms' object type in the change history. */
	public function type(): string;

	public function can_create(): bool;

	public function can_edit( int $form_id ): bool;

	/** Whether the user may move the form to the trash and take it out again. */
	public function can_trash( int $form_id ): bool;

	/**
	 * @param bool $trashed Look in the trash instead.
	 * @return array<string,mixed>|null Null when there is no such form, or it is in the trash.
	 */
	public function stored( int $form_id, bool $trashed = false ): ?array;

	/**
	 * @param array<string,mixed> $form From stored() or form().
	 */
	public function save( int $form_id, array $form ): bool;

	/**
	 * Stores the open form as a new one.
	 *
	 * @return int|\WP_Error
	 */
	public function insert();

	public function trash( int $form_id ): bool;

	public function untrash( int $form_id ): bool;

	/**
	 * Copies a form with the plugin's own function, inactive where the plugin has that.
	 *
	 * @return int|\WP_Error
	 */
	public function copy( int $form_id );

	/**
	 * @return array<int,string> The add-ons the form is connected to, once for each connection.
	 */
	public function addons( int $form_id ): array;

	/**
	 * A stored form with everything in it readable, for comparing its parts.
	 *
	 * @param array<string,mixed> $form
	 * @return array<string,mixed>
	 */
	public function readable( array $form ): array;

	/**
	 * @param array<string,mixed> $form
	 */
	public function open( array $form ): void;

	/** Takes up a new form with one notification to the site's admin address and one confirmation message. */
	public function open_blank(): void;

	/**
	 * @return array<string,mixed>
	 */
	public function form(): array;

	/** Whether visitors can send it once it is on a page. */
	public function is_live(): bool;

	/**
	 * @return array{title:string,description:string,submit_text:string}
	 */
	public function settings(): array;

	/**
	 * @param string $key title, description or submit_text.
	 */
	public function set( string $key, string $value ): void;

	/**
	 * @return array<int,array{id:string,type:string,own_type:string,label:string,required:bool,placeholder:string,help:string,choices:array<int,string>}> With an empty type for a field the tools don't know.
	 */
	public function fields(): array;

	/**
	 * Why a field type, or a setting of one, can't be had. Null when it can.
	 *
	 * @param string $key type, label, required, choices, placeholder or help.
	 */
	public function lacks( string $type, string $key ): ?string;

	/**
	 * @param array<string,mixed> $field type, label, and any of required, choices, placeholder and help.
	 * @param string              $after A field ID, AT_START, or empty for the end.
	 * @return string The new field's ID.
	 */
	public function add_field( array $field, string $after ): string;

	/**
	 * @param array<string,mixed> $field Only what changes.
	 */
	public function change_field( string $id, array $field ): void;

	public function remove_field( string $id ): void;

	public function move_field( string $id, string $after ): void;

	/**
	 * Where else in the form a field is used.
	 *
	 * @return array<int,array{place:string,routes:bool,addresses?:array<int|string,array<int,string>>}> routes when it decides who gets an email or where visitors go, addresses who does for each choice of the field.
	 */
	public function uses( string $id ): array;

	/**
	 * @return array<int,array<string,mixed>> id, name, active, to, cc, bcc, reply_to, subject and message, all as text.
	 */
	public function notifications(): array;

	/**
	 * @param array<string,mixed> $values Any of name, active, subject, message, to and add_to (lists of tags or addresses) and reply_to.
	 */
	public function set_notification( string $id, array $values ): void;

	/**
	 * @return array<int,array<string,mixed>> id, name, active, type, message, page_id, url and query, which the plugin adds to the address of either.
	 */
	public function confirmations(): array;

	/**
	 * @param string     $type  message, page or redirect.
	 * @param string|int $value
	 */
	public function set_confirmation( string $id, string $type, $value ): void;

	/**
	 * Everything that decides who gets an email and where visitors go.
	 *
	 * @return array<string,mixed>
	 */
	public function routes(): array;

	/**
	 * The plugin's own way to write a tag.
	 *
	 * @param string $name field, all_fields, date or admin_email.
	 */
	public function tag( string $name, string $field = '' ): string;

	/** The character that opens one of its tags. */
	public function tag_mark(): string;

	/**
	 * Every tag a text may hold, as tag() writes it: the form's own fields, all of them at once where the plugin has that, and the date.
	 *
	 * @return array<int,string>
	 */
	public function own_tags(): array;
}
