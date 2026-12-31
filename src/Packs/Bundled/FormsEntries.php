<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\ObjectLock;
use RebelCode\SiteSwitchboard\Safety\Unfinished;

defined( 'ABSPATH' ) || exit;

/**
 * The tool that sorts the entries of a form. The change history gets their
 * status and the ID of an added note, never an answer or the text of a note.
 */
final class FormsEntries {

	public const BATCH_TYPE = 'form_entries';

	public const TOOL = Registry::PREFIX . 'update-form-entry';

	/** The only plugin whose entries this tool changes. */
	private const PLUGIN = 'gravity-forms';

	private const MAX_ITEMS = 50;

	private const ACTIONS = array( 'read', 'starred', 'spam', 'trash', 'note' );

	/**
	 * @return array<string,array{restore:callable,snapshot:callable}>
	 */
	public static function restore_handlers(): array {
		$active = static function (): bool {
			return null !== Forms::named( array( 'plugin' => self::PLUGIN ) );
		};
		return array(
			self::BATCH_TYPE          => array(
				'restore'  => array( WooCommerceBulk::class, 'restore_batch' ),
				'snapshot' => array( WooCommerceBulk::class, 'batch_snapshot' ),
			),
			FormsGravityEntries::TYPE => array(
				'restore'  => static function ( string $id, $before, $after ) use ( $active ): bool {
					return $active() && is_array( $before ) && is_array( $after ) && self::restore( new FormsGravityEntries(), (int) $id, $before, $after );
				},
				'snapshot' => static function ( string $id, array $change ) use ( $active ) {
					return $active() ? self::snapshot( new FormsGravityEntries(), (int) $id, (array) json_decode( (string) $change['after'], true ) ) : false;
				},
			),
		);
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities( string $covers ): array {
		$flag = static function ( string $about ): array {
			return array(
				'type'        => 'boolean',
				'description' => $about,
			);
		};
		return array(
			'update-form-entry' => array(
				'label'         => __( 'Update form entries', 'site-switchboard' ),
				'description'   => __( 'Mark up to 50 entries of one Gravity Forms form as read or unread, star them, put them in spam or the trash, take them out again, or add the same note to each. Pass only what should change. Answers can\'t be changed and nothing is deleted for good. Entries of WPForms can only be read, and Contact Form 7 keeps none. Putting entries in spam or taking them out here tells no spam filter and starts no add-on. The change is recorded and the site owner can undo it.', 'site-switchboard' ) . ' ' . $covers,
				'input'         => array(
					'plugin'    => array(
						'type' => 'string',
						'enum' => Forms::PLUGINS,
					),
					'form_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'entry_ids' => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => self::MAX_ITEMS,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'read'      => $flag( __( 'true for read, false for unread.', 'site-switchboard' ) ),
					'starred'   => $flag( __( 'true to star, false to take the star off.', 'site-switchboard' ) ),
					'spam'      => $flag( __( 'true to mark as spam, false for not spam. Not together with trash.', 'site-switchboard' ) ),
					'trash'     => $flag( __( 'true to move to the trash, false to take out of it.', 'site-switchboard' ) ),
					'note'      => array(
						'type'        => 'string',
						'maxLength'   => 5000,
						'description' => __( 'Plain text, added in the name of the connected user with a line that says an AI agent wrote it. It is not emailed.', 'site-switchboard' ),
					),
				),
				'required'      => array( 'plugin', 'form_id', 'entry_ids' ),
				'execute'       => array( __CLASS__, 'update' ),
				'permission'    => array( __CLASS__, 'can_update' ),
				'preview'       => array( __CLASS__, 'preview' ),
				'state_version' => array( __CLASS__, 'state' ),
				'risk'          => 'write',
				'object_type'   => FormsGravityEntries::TYPE,
				'self_guarded'  => true,
				'versioned'     => true,
			),
		);
	}

	/**
	 * What the call asks for, by action.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function asked( array $input ): array {
		return array_intersect_key( $input, array_flip( self::ACTIONS ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<int,int>
	 */
	private static function ids( array $input ): array {
		$ids = array_unique( array_map( 'intval', (array) ( $input['entry_ids'] ?? array() ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * @param mixed $input
	 */
	public static function can_update( $input = null ): bool {
		$input  = Support::arr( $input );
		$source = Forms::named( $input );
		if ( ! $source || self::PLUGIN !== $input['plugin'] ) {
			return Forms::can_list_entries( $input );
		}
		$form   = (int) ( $input['form_id'] ?? 0 );
		$writer = new FormsGravityEntries();
		if ( ! $source->allows( FormsSource::READ_ENTRIES, $form ) ) {
			return false;
		}
		foreach ( array_keys( self::asked( $input ) ) as $action ) {
			if ( ! $writer->allows( $action, $form ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input  = Support::arr( $input );
		$source = Forms::named( $input );
		if ( ! $source ) {
			return Forms::inactive_error( (string) ( $input['plugin'] ?? '' ) );
		}
		if ( ! $source->keeps_entries() ) {
			return Forms::no_entries_error( $source );
		}
		if ( self::PLUGIN !== $input['plugin'] ) {
			return Support::error( 'not_supported', __( 'Entries of WPForms can be read here, but they are sorted on the entries screen of WPForms. Nothing was changed.', 'site-switchboard' ) );
		}
		if ( ! self::can_update( $input ) ) {
			return Support::error( 'forbidden', __( 'You may not do this with the entries of this form.', 'site-switchboard' ), 403 );
		}
		$form   = (int) $input['form_id'];
		$writer = new FormsGravityEntries();
		if ( null === FormsWrites::writer( $input )->stored( $form ) ) {
			return Support::not_found( 'form' );
		}
		$asked = self::asked( $input );
		if ( ! $asked ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one of read, starred, spam, trash and note. Nothing was changed.', 'site-switchboard' ) );
		}
		if ( isset( $asked['spam'], $asked['trash'] ) ) {
			return Support::error( 'bad_input', __( 'Pass spam or trash, not both. Nothing was changed.', 'site-switchboard' ) );
		}
		foreach ( $asked as $action => $value ) {
			$lacks = $writer->lacks( $action, $value, $form );
			if ( null !== $lacks ) {
				return Support::error( 'not_supported', $lacks . ' ' . __( 'Nothing was changed.', 'site-switchboard' ) );
			}
		}
		if ( isset( $asked['note'] ) && ( '' === trim( $asked['note'] ) || wp_strip_all_tags( $asked['note'] ) !== trim( $asked['note'] ) ) ) {
			return Support::error( 'bad_note', __( 'A note is plain text, without HTML, and can\'t be empty. Nothing was changed.', 'site-switchboard' ) );
		}
		return ObjectLock::hold(
			array_map(
				static function ( int $id ): string {
					return ObjectLock::key( FormsGravityEntries::TYPE, (string) $id );
				},
				self::ids( $input )
			),
			static function () use ( $writer, $input, $asked ) {
				return self::update_locked( $writer, $input, $asked );
			}
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @param array<string,mixed> $asked
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function update_locked( FormsGravityEntries $writer, array $input, array $asked ) {
		$form    = (int) $input['form_id'];
		$version = static function () use ( $input ): string {
			return self::version( $input );
		};
		$plan    = array();
		$same    = array();
		$spam    = false;
		foreach ( self::ids( $input ) as $id ) {
			$state = $writer->state( $id );
			if ( null === $state || $form !== $state['form_id'] ) {
				/* translators: %d: entry id */
				return Support::error( 'not_found', sprintf( __( 'This form has no entry %d. Nothing was changed.', 'site-switchboard' ), $id ), 404 );
			}
			if ( ! empty( $asked['spam'] ) && 'trash' === $state['status'] ) {
				/* translators: %d: entry id */
				return Support::error( 'in_trash', sprintf( __( 'Entry %d is in the trash. Take it out first. Nothing was changed.', 'site-switchboard' ), $id ) );
			}
			$new = self::wanted( $state, $asked );
			if ( ! $new && ! isset( $asked['note'] ) ) {
				$same[] = $id;
				continue;
			}
			$plan[ $id ] = $new;
			$spam        = $spam || ( isset( $new['status'] ) && in_array( 'spam', array( $new['status'], $state['status'] ), true ) );
		}
		$conflict = Write::check_expected( $input, $version );
		if ( $conflict ) {
			return $conflict;
		}
		if ( ! $plan ) {
			return Support::error( 'no_change', __( 'The entries are like that already, so nothing was changed.', 'site-switchboard' ) );
		}
		$name   = self::TOOL;
		$many   = count( $plan ) > 1;
		$denied = Write::guard( $name, $input, ! empty( $asked['spam'] ) || ! empty( $asked['trash'] ), false, count( $plan ) + ( $many ? 1 : 0 ) );
		if ( $denied ) {
			return $denied;
		}

		$ids   = array();
		$batch = $many ? Write::record( $name, self::BATCH_TYPE, (string) $form, array( 'changes' => array() ), array( 'changes' => array() ) ) : 0;
		$watch = Unfinished::watch(
			static function () use ( $batch, &$ids ): void {
				if ( $batch > 0 ) {
					WooCommerceBulk::close_batch( $batch, $ids );
				}
			}
		);
		$out   = array(
			'plugin'    => $input['plugin'],
			'form_id'   => $form,
			'changed'   => array(),
			'unchanged' => $same,
			'failed'    => array(),
			'notes'     => $spam ? array( __( 'The spam filter was not told about this, and add-ons that act when an entry leaves spam did not run. To have that done, the site owner can mark the entries on the entries screen of the form plugin.', 'site-switchboard' ) ) : array(),
		);
		foreach ( $plan as $id => $new ) {
			$changed = self::change( $name, $writer, $id, $new, (string) ( $asked['note'] ?? '' ), $ids );
			if ( is_wp_error( $changed ) && ! $many ) {
				Unfinished::done( $watch );
				return $changed;
			}
			if ( is_wp_error( $changed ) ) {
				$out['failed'][] = array(
					'entry_id' => $id,
					'error'    => Forms::safe_text( $changed->get_error_message() ),
				);
				continue;
			}
			$out['changed'][] = array(
				'entry_id'  => $id,
				'change_id' => $changed['change_id'],
			) + array_diff_key( (array) $writer->state( $id ), array_flip( array( 'form_id', 'date', 'restores_to' ) ) );
		}
		if ( $batch > 0 ) {
			WooCommerceBulk::close_batch( $batch, $ids );
			if ( $ids ) {
				$out['batch_id'] = $batch;
			}
		}
		Unfinished::done( $watch );
		$out['version'] = $version();
		return $out;
	}

	/**
	 * The parts of an entry's state that the call changes.
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $asked
	 * @return array<string,mixed>
	 */
	private static function wanted( array $state, array $asked ): array {
		$new = array();
		foreach ( array( 'read', 'starred' ) as $key ) {
			if ( isset( $asked[ $key ] ) && $asked[ $key ] !== $state[ $key ] ) {
				$new[ $key ] = $asked[ $key ];
			}
		}
		foreach ( array( 'spam', 'trash' ) as $status ) {
			if ( ! isset( $asked[ $status ] ) || ( $status === $state['status'] ) === $asked[ $status ] ) {
				continue;
			}
			if ( $asked[ $status ] ) {
				$new['status'] = $status;
				if ( array_key_exists( 'restores_to', $state ) ) {
					$new['restores_to'] = $state['status'];
				}
			} else {
				$new['status'] = 'trash' === $status && 'spam' === ( $state['restores_to'] ?? '' ) ? 'spam' : 'active';
			}
		}
		return $new;
	}

	/**
	 * @param array<string,mixed> $new
	 * @param array<int,int>      $ids Gets the ID of the entry in the change history.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function change( string $name, FormsGravityEntries $writer, int $id, array $new, string $note, array &$ids ) {
		$note_id = 0;
		return Write::change(
			$name,
			FormsGravityEntries::TYPE,
			(string) $id,
			static function () use ( $writer, $id, $new, $note, &$note_id ): ?array {
				return self::snapshot( $writer, $id, $new + ( '' === $note ? array() : array( 'note' => $note_id ) ) );
			},
			static function () use ( $writer, $id, $new, $note, &$note_id ) {
				$saved = ! $new || $writer->set( $id, $new );
				if ( $saved && '' !== $note ) {
					$writer->add_note( $id, __( 'Written by an AI agent through Site Switchboard:', 'site-switchboard' ) . "\n" . trim( $note ), $note_id );
					$saved = $note_id > 0;
				}
				return $saved ? true : Support::error( 'save_failed', __( 'The form plugin did not save the whole change to this entry.', 'site-switchboard' ), 500 );
			},
			static function ( int $change_id ) use ( &$ids ): void {
				if ( $change_id > 0 ) {
					$ids[] = $change_id;
				}
			}
		);
	}

	/**
	 * An entry's present state, only the parts a change touches.
	 *
	 * @param array<string,mixed> $touched
	 * @return array<string,mixed>|null
	 */
	private static function snapshot( FormsGravityEntries $writer, int $id, array $touched ): ?array {
		$state = $writer->state( $id );
		if ( null === $state ) {
			return null;
		}
		if ( isset( $touched['note'] ) ) {
			$state['note'] = $touched['note'] > 0 && $writer->has_note( $id, $touched['note'] ) ? $touched['note'] : 0;
		}
		return array_intersect_key( $state, $touched );
	}

	/**
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 */
	private static function restore( FormsGravityEntries $writer, int $id, array $before, array $after ): bool {
		$state = array_diff_key( $before, array( 'note' => 0 ) );
		if ( $state && ! $writer->set( $id, $state ) ) {
			return false;
		}
		$note = (int) ( $after['note'] ?? 0 );
		if ( $note > 0 && $writer->has_note( $id, $note ) ) {
			$writer->remove_note( $note );
			return ! $writer->has_note( $id, $note );
		}
		return true;
	}

	/**
	 * The version of the entries a call names, for expected.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function version( array $input ): string {
		return Write::hash( self::states( $input ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<int,array<string,mixed>|null>
	 */
	private static function states( array $input ): array {
		$writer = new FormsGravityEntries();
		$out    = array();
		foreach ( self::PLUGIN === ( $input['plugin'] ?? '' ) && Forms::named( $input ) ? self::ids( $input ) : array() as $id ) {
			$out[ $id ] = $writer->state( $id );
		}
		return $out;
	}

	/**
	 * @param mixed $input
	 */
	public static function state( $input = null ): string {
		$input  = Support::arr( $input );
		$states = self::states( $input );
		return FormsWrites::state( array( __CLASS__, 'preview' ), $input, array( $states, array_map( array( new FormsGravityEntries(), 'answers' ), array_keys( $states ) ) ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( $input = null ): ?array {
		$input  = Support::arr( $input );
		$asked  = self::asked( $input );
		$states = array_filter( self::states( $input ) );
		$form   = $states ? FormsWrites::writer( $input )->stored( (int) $input['form_id'] ) : null;
		if ( null === $form ) {
			return null;
		}
		$names    = array(
			'read'    => array( __( 'Mark as unread', 'site-switchboard' ), __( 'Mark as read', 'site-switchboard' ) ),
			'starred' => array( __( 'Take the star off', 'site-switchboard' ), __( 'Star', 'site-switchboard' ) ),
			'spam'    => array( __( 'Mark as not spam', 'site-switchboard' ), __( 'Mark as spam', 'site-switchboard' ) ),
			'trash'   => array( __( 'Take out of the trash', 'site-switchboard' ), __( 'Move to the trash', 'site-switchboard' ) ),
		);
		$statuses = array(
			'spam'  => __( 'in spam', 'site-switchboard' ),
			'trash' => __( 'in the trash', 'site-switchboard' ),
		);
		$changes  = array();
		foreach ( array_intersect_key( $asked, $names ) as $action => $value ) {
			$changes[] = $names[ $action ][ (int) $value ];
		}
		if ( isset( $asked['note'] ) ) {
			// Masked for the site owner too: a card is kept, and a note can quote an answer.
			$changes[] = Redact::is_unmasked() ? __( 'Add a note:', 'site-switchboard' ) . ' ' . Redact::masked(
				static function () use ( $asked ): string {
					return Forms::safe_text( $asked['note'] );
				}
			) : __( 'Add a note. Its text is on the Approvals screen.', 'site-switchboard' );
		}
		$entries = array();
		foreach ( $states as $id => $state ) {
			$entries[] = implode( ', ', array_filter( array( '#' . $id, Forms::local_date( $state['date'] ), $statuses[ $state['status'] ] ?? '' ) ) );
		}
		$facts = array(
			array( __( 'Form', 'site-switchboard' ), sprintf( '%s (#%d)', Redact::is_unmasked() ? $form['title'] : Forms::safe_text( (string) $form['title'] ), $input['form_id'] ) ),
		);
		if ( isset( $asked['spam'] ) ) {
			$facts[] = array( __( 'Note', 'site-switchboard' ), __( 'The spam filter is not told, and add-ons that act when an entry leaves spam do not run.', 'site-switchboard' ) );
		}
		return array(
			'kind'  => 'form_entries',
			/* translators: %d: number of entries */
			'title' => sprintf( _n( 'Change %d form entry', 'Change %d form entries', count( $states ), 'site-switchboard' ), count( $states ) ),
			'facts' => $facts,
			'lists' => array(
				array( __( 'Changes', 'site-switchboard' ), $changes ),
				array( __( 'Entries', 'site-switchboard' ), $entries ),
			),
		);
	}
}
