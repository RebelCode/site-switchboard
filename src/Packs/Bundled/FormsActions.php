<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\ObjectLock;

defined( 'ABSPATH' ) || exit;

/**
 * The tools that act on a form as a whole: turn it on or off, move it to the
 * trash and back, and copy it.
 */
final class FormsActions {

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities( string $covers ): array {
		$form   = array(
			'plugin'  => array(
				'type' => 'string',
				'enum' => Forms::PLUGINS,
			),
			'form_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$common = array(
			'risk'         => 'write',
			'object_type'  => 'gravity_form',
			'self_guarded' => true,
			'versioned'    => true,
		);
		return array(
			'set-form-status' => $common + array(
				'label'         => __( 'Turn a form on or off, or trash it', 'site-switchboard' ),
				'description'   => __( 'Set a form to active or inactive (Gravity Forms only: Contact Form 7 and WPForms have no such state), move it to the trash with trash, or take it out again with restore. Nothing is deleted for good. Making a form available to visitors, and turning off or trashing one they can use now, always wait for the site owner\'s approval. The change is recorded and the site owner can undo it.', 'site-switchboard' ) . ' ' . $covers,
				'input'         => $form + array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'active', 'inactive', 'trash', 'restore' ),
					),
				),
				'required'      => array( 'plugin', 'form_id', 'status' ),
				'execute'       => array( __CLASS__, 'set_status' ),
				'permission'    => array( __CLASS__, 'can_set_status' ),
				'preview'       => array( __CLASS__, 'preview_status' ),
				'state_version' => array( __CLASS__, 'status_state' ),
			),
			'duplicate-form'  => $common + array(
				'label'         => __( 'Copy a form', 'site-switchboard' ),
				'description'   => __( 'Copy a form under a new title. The copy sends its emails to the same people, sends visitors to the same places and can keep add-on settings, so it always waits for the site owner\'s approval. Change those afterwards with update-form. It starts inactive in Gravity Forms. Contact Form 7 and WPForms have no such state, but the copy is on no page yet. Entries are not copied. The notes in the result say what is different in the copy. Undoing it moves the copy to the trash.', 'site-switchboard' ) . ' ' . $covers,
				'input'         => $form + array(
					'title' => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( 'Title of the copy.', 'site-switchboard' ),
					),
				),
				'required'      => array( 'plugin', 'form_id', 'title' ),
				'execute'       => array( __CLASS__, 'duplicate' ),
				'permission'    => array( __CLASS__, 'can_duplicate' ),
				'preview'       => array( __CLASS__, 'preview_duplicate' ),
				'state_version' => array( __CLASS__, 'duplicate_state' ),
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_set_status( $input = null ): bool {
		$given = Support::arr( $input );
		$id    = (int) ( $given['form_id'] ?? 0 );
		$trash = in_array( $given['status'] ?? '', array( 'trash', 'restore' ), true );
		return FormsWrites::allowed(
			$input,
			static function ( FormsWriter $writer ) use ( $id, $trash ): bool {
				return $trash ? $writer->can_trash( $id ) : $writer->can_edit( $id );
			}
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_duplicate( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['form_id'] ?? 0 );
		return FormsWrites::allowed(
			$input,
			static function ( FormsWriter $writer ) use ( $id ): bool {
				return $writer->can_create() && $writer->can_edit( $id );
			}
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function set_status( $input = null ) {
		$input  = Support::arr( $input );
		$writer = FormsWrites::writer( $input );
		if ( ! $writer ) {
			return Forms::inactive_error( (string) ( $input['plugin'] ?? '' ) );
		}
		if ( ! self::can_set_status( $input ) ) {
			return FormsWrites::forbidden();
		}
		$id     = (int) $input['form_id'];
		$status = (string) $input['status'];
		$form   = $writer->stored( $id );
		$stored = $form ?? $writer->stored( $id, true );
		if ( null === $stored ) {
			return Support::not_found( 'form' );
		}
		$snapshot = static function () use ( $writer, $id ): ?array {
			return $writer->stored( $id );
		};
		$version  = static function () use ( $snapshot ): string {
			return Write::hash( $snapshot() );
		};
		$refused  = Write::check_expected( $input, $version ) ?? self::refused( $writer, $id, $status, $form );
		if ( $refused ) {
			return $refused;
		}
		$opened = FormsWrites::edited( $writer, $stored, array() );
		if ( is_wp_error( $opened ) ) {
			return $opened;
		}
		return Write::run(
			array(
				'ability'        => 'set-form-status',
				'type'           => $writer->type(),
				'id'             => (string) $id,
				'input'          => $input,
				'destructive'    => 'trash' === $status,
				'always_approve' => 'active' === $status || $writer->is_live(),
				'snapshot'       => $snapshot,
				'version'        => $version,
				'seen'           => Write::hash( $form ),
				'mutate'         => static function () use ( $input, $writer, $id, $status ) {
					if ( 'trash' === $status ) {
						$done = $writer->trash( $id );
					} elseif ( 'restore' === $status ) {
						$done = $writer->untrash( $id );
					} else {
						$done = $writer instanceof FormsGravityWriter && $writer->turn( $id, 'active' === $status );
					}
					if ( ! $done ) {
						/* translators: %s: form plugin name */
						return Support::error( 'save_failed', sprintf( __( '%s did not change the status of the form.', 'site-switchboard' ), $writer->label() ), 500 );
					}
					if ( 'trash' !== $status ) {
						$writer->open( (array) $writer->stored( $id ) );
						$status = $writer->is_live() ? 'active' : 'inactive';
					}
					return array(
						'plugin'  => $input['plugin'],
						'form_id' => $id,
						'title'   => Forms::safe_text( $writer->settings()['title'] ),
						'status'  => $status,
						'notes'   => self::trash_notes( $writer, $status ),
					);
				},
			)
		);
	}

	/**
	 * @param array<string,mixed>|null $form Null when it is in the trash.
	 */
	private static function refused( FormsWriter $writer, int $id, string $status, ?array $form ): ?\WP_Error {
		$turns = in_array( $status, array( 'active', 'inactive' ), true );
		if ( $turns && ! $writer instanceof FormsGravityWriter ) {
			/* translators: %s: form plugin name */
			return Support::error( 'not_supported', sprintf( __( '%s has no active or inactive state for a form: visitors can use it wherever it is on a page. To stop that, the site owner can take it off its pages, or it can go to the trash with the status trash. Nothing was changed.', 'site-switchboard' ), $writer->label() ) );
		}
		if ( null === $form ) {
			if ( 'restore' === $status ) {
				return null;
			}
			return $turns
				? Support::error( 'in_trash', __( 'The form is in the trash. Take it out with the status restore first. Nothing was changed.', 'site-switchboard' ) )
				: Support::error( 'no_change', __( 'The form is in the trash already, so nothing was changed.', 'site-switchboard' ) );
		}
		if ( 'restore' === $status ) {
			return Support::error( 'no_change', __( 'The form is not in the trash, so nothing was changed.', 'site-switchboard' ) );
		}
		if ( $turns && ( 'active' === $status ) === (bool) $form['is_active'] ) {
			return Support::error( 'no_change', 'active' === $status ? __( 'The form is active already, so nothing was changed.', 'site-switchboard' ) : __( 'The form is inactive already, so nothing was changed.', 'site-switchboard' ) );
		}
		if ( 'trash' === $status && 'wpforms_form' === $writer->type() && 'publish' !== get_post_status( $id ) ) {
			return Support::error( 'not_supported', __( 'This form is not published, and WPForms publishes every form it takes out of the trash, so this could not be undone. Nothing was changed.', 'site-switchboard' ) );
		}
		if ( 'trash' === $status && 'cf7_form' === $writer->type() && ! EMPTY_TRASH_DAYS ) {
			return Support::error( 'trash_off', __( 'The trash is turned off on this site, so WordPress would delete the form for good. Nothing was changed. The site owner can take the form off its pages instead.', 'site-switchboard' ) );
		}
		return null;
	}

	/**
	 * What the trash means for a form beyond what anyone would expect of it.
	 *
	 * @return array<int,string>
	 */
	private static function trash_notes( FormsWriter $writer, string $status ): array {
		if ( 'trash' !== $status || 'cf7_form' !== $writer->type() ) {
			return array();
		}
		return array(
			__( 'Pages that show it through an older shortcode, with a plain number as its id, go on showing it, and visitors can still send it there.', 'site-switchboard' ),
			/* translators: %d: number of days */
			sprintf( __( 'WordPress deletes it for good after %d days in the trash. Contact Form 7 does not list its trash: undo this change, or use the status restore, to get it back.', 'site-switchboard' ), EMPTY_TRASH_DAYS ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function duplicate( $input = null ) {
		$input  = Support::arr( $input );
		$writer = FormsWrites::writer( $input );
		if ( ! $writer ) {
			return Forms::inactive_error( (string) ( $input['plugin'] ?? '' ) );
		}
		if ( ! self::can_duplicate( $input ) ) {
			return FormsWrites::forbidden();
		}
		// Held while it is copied, so the copy is of the form the owner approved.
		return ObjectLock::hold(
			array( ObjectLock::key( $writer->type(), (string) $input['form_id'] ) ),
			static function () use ( $writer, $input ) {
				return self::copied( $writer, $input );
			}
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function copied( FormsWriter $writer, array $input ) {
		$id = (int) $input['form_id'];
		if ( $writer instanceof FormsGravityWriter ) {
			// Gravity Forms stores what an old form lacks once it reads it, and the copy gets that too.
			\GFAPI::get_form( $id );
		}
		$form = $writer->stored( $id );
		if ( null === $form ) {
			return Support::not_found( 'form' );
		}
		$conflict = Write::check_expected(
			$input,
			static function () use ( $form ): string {
				return Write::hash( $form );
			}
		);
		$edit     = $conflict ?? self::retitled( $writer, $form, (string) $input['title'] );
		if ( is_wp_error( $edit ) ) {
			return $edit;
		}
		$name   = Registry::PREFIX . 'duplicate-form';
		$denied = Write::guard( $name, $input, false, true );
		if ( $denied ) {
			return $denied;
		}
		$title  = $writer->settings()['title'];
		$routes = $writer->routes();
		$addons = $writer->addons( $id );
		$left   = 0;
		$made   = Write::create(
			$name,
			$writer->type(),
			FormsWrites::POST_TYPES[ $writer->type() ] ?? \GFFormsModel::get_form_table_name(),
			static function ( int $copy ) use ( $writer ) {
				return $writer->stored( $copy );
			},
			static function () use ( $writer, $id, $title, $routes ) {
				$copy = $writer->copy( $id );
				if ( is_wp_error( $copy ) ) {
					return $copy;
				}
				$writer->open( (array) $writer->stored( $copy ) );
				try {
					$writer->set( 'title', $title );
					$saved = $writer->save( $copy, $writer->form() );
				} catch ( FormsRefused $refused ) {
					// Another form got the title in the meantime.
					$saved = false;
				}
				if ( ! $saved ) {
					/* translators: %s: form plugin name */
					return Support::error( 'save_failed', sprintf( __( '%s copied the form but did not save its new title.', 'site-switchboard' ), $writer->label() ), 500 );
				}
				return FormsWrites::changed_on_save( $writer, $copy, $routes ) ?? $copy;
			},
			'gravity_form' === $writer->type() ? 'gform_form_update_meta' : '',
			static function ( int $copy ) use ( $name, $writer, $id, &$left ): ?int {
				if ( $copy === $id ) {
					return null;
				}
				$left     = $copy;
				$snapshot = static function () use ( $writer, $copy ): ?array {
					return $writer->stored( $copy );
				};
				$trashed  = Write::change(
					$name,
					$writer->type(),
					(string) $copy,
					$snapshot,
					static function () use ( $writer, $copy ) {
						return $writer->trash( $copy ) ? true : Support::error( 'save_failed', '', 500 );
					}
				);
				$recorded = is_wp_error( $trashed ) ? $trashed->get_error_data() : $trashed;
				return $recorded['change_id'] ?? Write::record( $name, $writer->type(), (string) $copy, null, $snapshot() );
			}
		);
		if ( is_wp_error( $made ) && $left > 0 ) {
			$where = null === $writer->stored( $left )
				/* translators: %d: form id */
				? __( 'The unfinished copy, form %d, is in the trash. Undoing that change takes it out again.', 'site-switchboard' )
				/* translators: %d: form id */
				: __( 'The unfinished copy, form %d, could not be moved to the trash, and visitors may be able to use it. Tell the site owner.', 'site-switchboard' );
			return new \WP_Error( $made->get_error_code(), $made->get_error_message() . ' ' . sprintf( $where, $left ), $made->get_error_data() );
		}
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$copy = (array) $writer->stored( $made['id'] );
		return array(
			'plugin'    => $input['plugin'],
			'form_id'   => $made['id'],
			'copied'    => $id,
			'title'     => Forms::safe_text( $copy['title'] ),
			'active'    => $writer->is_live(),
			'notes'     => self::copy_notes( $writer, $id, $form, $copy, $addons, $writer->addons( $made['id'] ) ),
			'change_id' => $made['change_id'],
			'version'   => Write::hash( $copy ),
		);
	}

	/**
	 * Opens the form as the copy will be.
	 *
	 * @param array<string,mixed> $form
	 * @return FormsEdit|\WP_Error
	 */
	private static function retitled( FormsWriter $writer, array $form, string $title ) {
		$edit = FormsWrites::edited(
			$writer,
			$form,
			array(
				array(
					'action' => 'form',
					'title'  => $title,
				),
			)
		);
		if ( $edit instanceof FormsEdit && $writer instanceof FormsGravityWriter && ! \GFFormsModel::is_unique_title( $writer->settings()['title'] ) ) {
			return Support::error( 'bad_title', __( 'Gravity Forms needs a title for the copy that no other form has. Nothing was changed.', 'site-switchboard' ) );
		}
		return $edit;
	}

	/**
	 * @param array<string,mixed> $form
	 * @param array<string,mixed> $copy
	 * @param array<int,string>   $addons      What the form is connected to.
	 * @param array<int,string>   $copy_addons What the copy is connected to.
	 * @return array<int,string>
	 */
	private static function copy_notes( FormsWriter $writer, int $id, array $form, array $copy, array $addons, array $copy_addons ): array {
		$notes = array(
			$writer->is_live()
				/* translators: %s: form plugin name */
				? sprintf( __( '%s has no inactive state for a form, so visitors can use the copy as soon as it is on a page. It is on none yet.', 'site-switchboard' ), $writer->label() )
				: __( 'The copy is inactive. Turn it on with set-form-status.', 'site-switchboard' ),
			__( 'Pages with the original go on showing the original. Its entries were not copied.', 'site-switchboard' ),
		);
		if ( $copy_addons ) {
			/* translators: %s: names of add-ons */
			$notes[] = sprintf( __( 'Copied with their settings, so what visitors enter goes to the same accounts: %s.', 'site-switchboard' ), implode( ', ', array_unique( $copy_addons ) ) );
		}
		$left = array_diff( $addons, $copy_addons );
		if ( $left ) {
			/* translators: %s: names of add-ons */
			$notes[] = sprintf( __( 'Not copied, so the copy does not use them until they are set up for it in the form editor: %s.', 'site-switchboard' ), implode( ', ', array_unique( $left ) ) );
		} elseif ( count( $addons ) !== count( $copy_addons ) ) {
			$notes[] = __( 'The copy does not have the same number of add-on connections as the original. Compare them in the form editor.', 'site-switchboard' );
		}
		if ( 'cf7_form' === $writer->type() ) {
			$notes[] = __( 'Settings that add-ons of Contact Form 7 keep outside the form are not copied.', 'site-switchboard' );
		}
		$ids = array( (string) $id );
		if ( 'cf7_form' === $writer->type() ) {
			$ids[] = wpcf7_contact_form( $id )->hash();
		}
		if ( 1 === preg_match( '/\[(?:gravityforms?|contact-form-7|wpforms)\b[^\]]*\bid=[\\\\"\']*(?:' . implode( '|', $ids ) . ')\b/', Write::exact( $copy ) ) ) {
			$notes[] = __( 'A text in the copy holds a shortcode that shows the original form. Change it in the form editor if it should show the copy.', 'site-switchboard' );
		}
		if ( self::content( $writer, $form ) !== self::content( $writer, $copy ) ) {
			/* translators: %s: form plugin name */
			$notes[] = sprintf( __( '%s, or another plugin, changed something in the copy. Compare the two with get-form.', 'site-switchboard' ), $writer->label() );
		}
		return $notes;
	}

	/**
	 * @param array<string,mixed> $form
	 */
	private static function content( FormsWriter $writer, array $form ): string {
		$writer->open( $form );
		return Write::exact( array( $writer->fields(), array( 'title' => '' ) + $writer->settings(), $writer->notifications(), $writer->confirmations() ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_status( $input = null ): ?array {
		$input  = Support::arr( $input );
		$writer = FormsWrites::writer( $input );
		$id     = (int) ( $input['form_id'] ?? 0 );
		$form   = $writer ? $writer->stored( $id ) ?? $writer->stored( $id, true ) : null;
		if ( null === $form ) {
			return null;
		}
		$writer->open( $form );
		$status = (string) $input['status'];
		$titles = array(
			/* translators: %s: form title */
			'active'   => __( 'Turn on the form "%s"', 'site-switchboard' ),
			/* translators: %s: form title */
			'inactive' => __( 'Turn off the form "%s"', 'site-switchboard' ),
			/* translators: %s: form title */
			'trash'    => __( 'Move the form "%s" to the trash', 'site-switchboard' ),
			/* translators: %s: form title */
			'restore'  => __( 'Take the form "%s" out of the trash', 'site-switchboard' ),
		);
		$live   = 'active' === $status || ( 'restore' === $status && $writer->is_live() );
		$facts  = array( array( __( 'Visitors can send it afterwards', 'site-switchboard' ), $live ? __( 'Yes, wherever it is on a page', 'site-switchboard' ) : __( 'No', 'site-switchboard' ) ) );
		foreach ( self::trash_notes( $writer, $status ) as $note ) {
			$facts[] = array( __( 'Note', 'site-switchboard' ), $note );
		}
		$source = Forms::named( $input );
		$places = Forms::places( $source, $id );
		$more   = count( $source->placed_on( $id ) ) - count( $places );
		$pages  = array_map(
			static function ( array $place ): string {
				return sprintf( '%s (#%d)', $place['title'], $place['post_id'] );
			},
			$places
		);
		if ( $more > 0 ) {
			/* translators: %d: number of pages */
			$pages[] = sprintf( _n( 'and %d more', 'and %d more', $more, 'site-switchboard' ), $more );
		}
		if ( ! $pages ) {
			/* translators: %s: form plugin name */
			$facts[] = array( __( 'Pages', 'site-switchboard' ), $source instanceof FormsWPForms ? __( 'WPForms knows of none with this form', 'site-switchboard' ) : sprintf( __( '%s does not keep track of the pages a form is on', 'site-switchboard' ), $writer->label() ) );
		}
		return self::card( $writer, $id, sprintf( $titles[ $status ], self::shown( $writer->settings()['title'] ) ), $facts, array( array( __( 'Pages it is on', 'site-switchboard' ), $pages ) ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_duplicate( $input = null ): ?array {
		$input  = Support::arr( $input );
		$writer = FormsWrites::writer( $input );
		$id     = (int) ( $input['form_id'] ?? 0 );
		$form   = $writer ? $writer->stored( $id ) : null;
		if ( null === $form || is_wp_error( self::retitled( $writer, $form, (string) $input['title'] ) ) ) {
			return null;
		}
		return self::card(
			$writer,
			$id,
			/* translators: 1: form title, 2: title of the copy */
			sprintf( __( 'Copy the form "%1$s" as "%2$s"', 'site-switchboard' ), self::shown( (string) $form['title'] ), self::shown( $writer->settings()['title'] ) ),
			array( array( __( 'Visitors can send the copy', 'site-switchboard' ), $writer instanceof FormsGravityWriter ? __( 'No, it starts inactive', 'site-switchboard' ) : __( 'Yes, once it is on a page. It is on none yet', 'site-switchboard' ) ) ),
			array( array( __( 'Add-ons the original is connected to, and the copy may be too', 'site-switchboard' ), array_values( array_unique( $writer->addons( $id ) ) ) ) )
		);
	}

	private static function shown( string $text ): string {
		return Redact::is_unmasked() ? $text : Forms::safe_text( $text );
	}

	/**
	 * @param array<int,array{0:string,1:string}>            $facts
	 * @param array<int,array{0:string,1:array<int,string>}> $lists
	 * @return array<string,mixed>
	 */
	private static function card( FormsWriter $writer, int $id, string $title, array $facts, array $lists ): array {
		$lists[] = array( __( 'Who gets the emails', 'site-switchboard' ), array_map( array( FormsEdit::class, 'mail_line' ), $writer->notifications() ) );
		$lists[] = array( __( 'What visitors get after sending', 'site-switchboard' ), array_map( array( FormsEdit::class, 'ending_line' ), $writer->confirmations() ) );
		foreach ( $lists as $at => $row ) {
			$lists[ $at ][1] = array_map( array( __CLASS__, 'shown' ), $row[1] );
		}
		return array(
			'kind'  => 'form',
			'title' => $title,
			'facts' => array_merge(
				array(
					array( __( 'Form plugin', 'site-switchboard' ), $writer->label() ),
					array( __( 'Form', 'site-switchboard' ), sprintf( '#%d', $id ) ),
				),
				$facts
			),
			'lists' => array_values(
				array_filter(
					$lists,
					static function ( array $row ): bool {
						return array() !== $row[1];
					}
				)
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function status_state( $input = null ): string {
		$input  = Support::arr( $input );
		$writer = FormsWrites::writer( $input );
		$id     = (int) ( $input['form_id'] ?? 0 );
		return FormsWrites::state( array( __CLASS__, 'preview_status' ), $input, $writer ? array( $writer->stored( $id ), $writer->stored( $id, true ) ) : null );
	}

	/**
	 * @param mixed $input
	 */
	public static function duplicate_state( $input = null ): string {
		$input  = Support::arr( $input );
		$writer = FormsWrites::writer( $input );
		$id     = (int) ( $input['form_id'] ?? 0 );
		return FormsWrites::state( array( __CLASS__, 'preview_duplicate' ), $input, $writer ? array( $writer->stored( $id ), $writer instanceof FormsGravityWriter ? $writer->feeds( $id ) : null ) : null );
	}
}
