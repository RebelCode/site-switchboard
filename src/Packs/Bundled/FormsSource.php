<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

defined( 'ABSPATH' ) || exit;

/**
 * One form plugin as the forms tools see it. Values come back as stored: Forms
 * masks them.
 */
interface FormsSource {

	public const READ_FORMS   = 'forms';
	public const READ_FORM    = 'form';
	public const READ_ENTRIES = 'entries';

	public function label(): string;

	public function active(): bool;

	/**
	 * A form ID of 0 asks whether the user may do this at all.
	 */
	public function allows( string $what, int $form_id = 0 ): bool;

	public function keeps_entries(): bool;

	/**
	 * @return array<int,array{id:int,title:string,active:bool,changed:string}> The forms the user may see.
	 */
	public function forms(): array;

	public function entry_count( int $form_id ): ?int;

	/**
	 * @return array<int,int> IDs of the posts the form is placed on, empty when that is not cheap to know.
	 */
	public function placed_on( int $form_id ): array;

	/**
	 * @return array<string,mixed>|null title, active, changed, fields, notifications, confirmations and raw.
	 */
	public function form( int $form_id ): ?array;

	/**
	 * Whether the filters can't be left to the plugin, so Forms has to read
	 * through the entries and ask keeps() about each.
	 *
	 * @param array<string,string> $filters status, from and to.
	 */
	public function needs_scan( array $filters ): bool;

	/**
	 * @param array<string,string> $filters
	 * @return array{0:array<int,array<string,mixed>>,1:int} Entries, newest first, and how many there are.
	 */
	public function entries( int $form_id, array $filters, int $offset, int $limit ): array;

	/**
	 * @param array<string,mixed>  $entry
	 * @param array<string,string> $filters
	 */
	public function keeps( array $entry, array $filters ): bool;

	/**
	 * @return array<string,mixed>|null
	 */
	public function entry( int $entry_id ): ?array;
}
