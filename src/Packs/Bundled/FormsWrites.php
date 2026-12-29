<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * The tools that change forms. FormsEdit makes the changes in a copy, a
 * FormsWriter stores it.
 */
final class FormsWrites {

	public const POST_TYPES = array(
		'cf7_form'     => 'wpcf7_contact_form',
		'wpforms_form' => 'wpforms',
	);

	/**
	 * @return array<string,FormsWriter>
	 */
	private static function writers(): array {
		return array(
			'gravity-forms'  => new FormsGravityWriter(),
			'contact-form-7' => new FormsContact7Writer(),
			'wpforms'        => new FormsWPFormsWriter(),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function writer( $input ): ?FormsWriter {
		return Forms::named( $input ) ? self::writers()[ $input['plugin'] ] : null;
	}

	private static function writer_of( string $type ): ?FormsWriter {
		foreach ( self::writers() as $plugin => $writer ) {
			if ( $type === $writer->type() ) {
				return Forms::named( array( 'plugin' => $plugin ) ) ? $writer : null;
			}
		}
		return null;
	}

	/**
	 * The object types with their undo and their current state, for Packs.
	 *
	 * @return array<string,array{restore:callable,snapshot:callable}>
	 */
	public static function restore_handlers(): array {
		$out = array();
		foreach ( self::writers() as $writer ) {
			$type         = $writer->type();
			$out[ $type ] = array(
				'restore'  => static function ( string $id, $before, $after ) use ( $type ): bool {
					return self::restore( $type, (int) $id, $before, $after );
				},
				'snapshot' => static function ( string $id ) use ( $type ) {
					$writer = self::writer_of( $type );
					return $writer ? $writer->stored( (int) $id ) : false;
				},
			);
		}
		return $out;
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function abilities( string $covers ): array {
		$text         = static function ( int $max, string $about = '' ): array {
			return array_filter(
				array(
					'type'        => 'string',
					'maxLength'   => $max,
					'description' => $about,
				)
			);
		};
		$plugin       = array(
			'type' => 'string',
			'enum' => Forms::PLUGINS,
		);
		$settings     = array(
			'title'       => $text( 200 ),
			'description' => $text( 5000 ),
			'submit_text' => $text( 200 ),
		);
		$field        = array(
			'type'        => array(
				'type' => 'string',
				'enum' => FormsWriter::TYPES,
			),
			'label'       => $text( 1000 ),
			'required'    => array( 'type' => 'boolean' ),
			'choices'     => array(
				'type'        => 'array',
				'items'       => $text( 500 ),
				'maxItems'    => 200,
				'description' => __( 'For dropdown, radio and checkboxes: the whole list, in order. A choice that keeps its text keeps its other settings.', 'site-switchboard' ),
			),
			'placeholder' => $text( 500 ),
			'help'        => $text( 5000, __( 'Help text shown with the field.', 'site-switchboard' ) ),
		);
		$addresses    = array(
			'type'     => 'array',
			'items'    => $text( 254 ),
			'minItems' => 1,
			'maxItems' => 20,
		);
		$notification = array(
			'name'     => $text( 200 ),
			'to'       => array( 'description' => __( 'All recipients. Each is one bare address, {admin_email} or {field:ID} of an email field.', 'site-switchboard' ) ) + $addresses,
			'subject'  => $text( 500 ),
			'message'  => $text( 20000, __( 'Text or simple HTML. Can hold {field:ID} and {date}, and in an email {all_fields}.', 'site-switchboard' ) ),
			'reply_to' => $text( 254, __( 'One address, {admin_email}, {field:ID} of an email field, or empty for none.', 'site-switchboard' ) ),
		);
		$confirmation = array(
			'message' => $text( 20000, __( 'The message visitors see after sending.', 'site-switchboard' ) ),
			'page_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'A published page to send visitors to instead.', 'site-switchboard' ),
			),
			'url'     => $text( 2000, __( 'A web address to send visitors to instead.', 'site-switchboard' ) ),
		);
		$undo         = __( 'The change is recorded and the site owner can undo it.', 'site-switchboard' );
		return array(
			'create-form' => array(
				'label'         => __( 'Create a form', 'site-switchboard' ),
				'description'   => __( 'Create a form with a title and fields, and optionally the email notification and what visitors get after sending. Without them, submissions go to the site\'s admin address and visitors see a short message. In a new form, {field:1} is its first field, {field:2} the second. It starts inactive in Gravity Forms. Contact Form 7 and WPForms have no such state, but the form is on no page yet. Another recipient than the admin address, and sending visitors to a page or web address, always wait for the site owner\'s approval. Undoing it moves the form to the trash.', 'site-switchboard' ) . ' ' . $covers,
				'input'         => array( 'plugin' => $plugin ) + $settings + array(
					'fields'       => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => 100,
						'items'    => array(
							'type'       => 'object',
							'properties' => $field,
							'required'   => array( 'type', 'label' ),
						),
					),
					'notification' => array(
						'type'       => 'object',
						'properties' => $notification,
					),
					'confirmation' => array(
						'type'        => 'object',
						'properties'  => $confirmation,
						'description' => __( 'One of message, page_id and url.', 'site-switchboard' ),
					),
				),
				'required'      => array( 'plugin', 'title', 'fields' ),
				'execute'       => array( __CLASS__, 'create_form' ),
				'permission'    => array( __CLASS__, 'can_create' ),
				'preview'       => array( __CLASS__, 'preview_create' ),
				'state_version' => array( __CLASS__, 'create_state' ),
				'risk'          => 'write',
				'object_type'   => 'gravity_form',
				'self_guarded'  => true,
			),
			'update-form' => array(
				'label'         => __( 'Update a form', 'site-switchboard' ),
				'description'   => __( 'Make one or more changes to a form in order, all or none. Read it with get-form first and pass its version as expected. Actions: form (title, description, submit_text), add-field (type, label, and any of required, choices, placeholder, help, after), change-field (field, and any of label, required, choices, placeholder, help), remove-field (field), move-field (field, after), notification (notification, and any of name, active, to, add_to, subject, message, reply_to) and confirmation (confirmation, and one of message, page_id, url). field, notification and confirmation take the IDs from get-form. Existing recipients can be masked, so use add_to to add one and to only to replace them all. Removing or moving a field, and any change to who gets an email or where visitors are sent, always wait for the site owner\'s approval.', 'site-switchboard' ) . ' ' . $undo . ' ' . $covers,
				'input'         => array(
					'plugin'  => $plugin,
					'form_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'changes' => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => 50,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'action'       => array(
									'type' => 'string',
									'enum' => FormsEdit::actions(),
								),
								'field'        => $text( 200, __( 'ID of the field to change.', 'site-switchboard' ) ),
								'after'        => $text( 200, __( 'ID of the field to put it behind, or start. A new field goes to the end without it.', 'site-switchboard' ) ),
								'notification' => $text( 200, __( 'ID of the notification to change.', 'site-switchboard' ) ),
								'confirmation' => $text( 200, __( 'ID of the confirmation to change.', 'site-switchboard' ) ),
								'active'       => array(
									'type'        => 'boolean',
									'description' => __( 'Whether the notification is on.', 'site-switchboard' ),
								),
								'add_to'       => array( 'description' => __( 'Recipients to add to the ones there are.', 'site-switchboard' ) ) + $addresses,
							) + $settings + $field + $notification + $confirmation,
							'required'   => array( 'action' ),
						),
					),
				),
				'required'      => array( 'plugin', 'form_id', 'expected', 'changes' ),
				'execute'       => array( __CLASS__, 'update_form' ),
				'permission'    => array( __CLASS__, 'can_update' ),
				'preview'       => array( __CLASS__, 'preview_update' ),
				'state_version' => array( __CLASS__, 'update_state' ),
				'risk'          => 'write',
				'object_type'   => 'gravity_form',
				'self_guarded'  => true,
				'versioned'     => true,
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_create( $input = null ): bool {
		return self::allowed(
			$input,
			static function ( FormsWriter $writer ): bool {
				return $writer->can_create();
			}
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_update( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['form_id'] ?? 0 );
		return self::allowed(
			$input,
			static function ( FormsWriter $writer ) use ( $id ): bool {
				return $writer->can_edit( $id );
			}
		);
	}

	/**
	 * For a call that names no plugin this site runs, whether any other would let the user.
	 *
	 * @param mixed                       $input
	 * @param callable(FormsWriter):bool $check
	 */
	public static function allowed( $input, callable $check ): bool {
		$input  = Support::arr( $input );
		$writer = self::writer( $input );
		if ( $writer ) {
			return $check( $writer );
		}
		unset( $input['form_id'] );
		foreach ( self::writers() as $plugin => $writer ) {
			if ( Forms::named( array( 'plugin' => $plugin ) ) && $check( $writer ) ) {
				return true;
			}
		}
		return false;
	}

	public static function forbidden(): \WP_Error {
		return Support::error( 'forbidden', __( 'You may not change this form.', 'site-switchboard' ), 403 );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return FormsEdit|\WP_Error
	 */
	private static function filled( FormsWriter $writer, array $input ) {
		try {
			$edit = new FormsEdit( $writer, null );
			$edit->fill( $input );
			return $edit;
		} catch ( FormsRefused $refused ) {
			return $refused->error();
		}
	}

	/**
	 * @param array<string,mixed>            $stored
	 * @param array<int,array<string,mixed>> $changes
	 * @return FormsEdit|\WP_Error
	 */
	public static function edited( FormsWriter $writer, array $stored, array $changes ) {
		$at = 0;
		try {
			$edit = new FormsEdit( $writer, $stored );
			foreach ( $changes as $at => $change ) {
				$edit->change( Support::arr( $change ) );
			}
			return $edit;
		} catch ( FormsRefused $refused ) {
			$error = $refused->error();
			/* translators: 1: number of a change in a list, 2: what is wrong with it */
			return count( $changes ) < 2 ? $error : new \WP_Error( $error->get_error_code(), sprintf( __( 'Change %1$d: %2$s', 'site-switchboard' ), $at + 1, $error->get_error_message() ), $error->get_error_data() );
		}
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_form( $input = null ) {
		$input  = Support::arr( $input );
		$writer = self::writer( $input );
		if ( ! $writer ) {
			return Forms::inactive_error( (string) ( $input['plugin'] ?? '' ) );
		}
		if ( ! $writer->can_create() ) {
			return self::forbidden();
		}
		$edit = self::filled( $writer, $input );
		if ( is_wp_error( $edit ) ) {
			return $edit;
		}
		$name   = Registry::PREFIX . 'create-form';
		$denied = Write::guard( $name, $input, false, $edit->asks() );
		if ( $denied ) {
			return $denied;
		}
		$routes = $writer->routes();
		$made   = Write::create(
			$name,
			$writer->type(),
			self::POST_TYPES[ $writer->type() ] ?? \GFFormsModel::get_form_table_name(),
			static function ( int $id ) use ( $writer ) {
				return $writer->stored( $id );
			},
			static function () use ( $writer, $routes ) {
				$id = $writer->insert();
				return is_wp_error( $id ) ? $id : ( self::changed_on_save( $writer, $id, $routes ) ?? $id );
			},
			'gravity_form' === $writer->type() ? 'gform_form_update_meta' : ''
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$notes = $edit->notes();
		array_unshift(
			$notes,
			$writer->is_live()
				/* translators: %s: form plugin name */
				? sprintf( __( '%s has no inactive state for a form, so visitors can use it as soon as it is on a page. It is on none yet.', 'site-switchboard' ), $writer->label() )
				/* translators: %s: form plugin name */
				: sprintf( __( 'The form is inactive. It can be turned on in %s.', 'site-switchboard' ), $writer->label() )
		);
		return self::result( $input['plugin'], $made['id'], $writer, $edit, $notes ) + array(
			'change_id' => $made['change_id'],
			'version'   => Write::hash( $writer->stored( $made['id'] ) ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update_form( $input = null ) {
		$input  = Support::arr( $input );
		$writer = self::writer( $input );
		if ( ! $writer ) {
			return Forms::inactive_error( (string) ( $input['plugin'] ?? '' ) );
		}
		$id = (int) ( $input['form_id'] ?? 0 );
		if ( ! $writer->can_edit( $id ) ) {
			return self::forbidden();
		}
		$stored = $writer->stored( $id );
		if ( null === $stored ) {
			return Support::not_found( 'form' );
		}
		$snapshot = static function () use ( $writer, $id ): ?array {
			return $writer->stored( $id );
		};
		$version  = static function () use ( $snapshot ): string {
			return Write::hash( $snapshot() );
		};
		// Before anything is said about the changes, which may be about a form that is no more.
		$conflict = Write::check_expected( $input, $version );
		if ( $conflict ) {
			return $conflict;
		}
		$edit = self::edited( $writer, $stored, (array) $input['changes'] );
		if ( is_wp_error( $edit ) ) {
			return $edit;
		}
		$form = $writer->form();
		if ( Write::exact( $form ) === Write::exact( $stored ) ) {
			// What the agent was not shown it can only have guessed, so the owner is asked before it hears that it was right.
			$denied = $edit->asks() ? Write::guard( Registry::PREFIX . 'update-form', $input, false, true ) : null;
			return $denied ?? Support::error( 'no_change', __( 'The form would be exactly what it is now, so nothing was changed.', 'site-switchboard' ) );
		}
		$routes = $writer->routes();
		return Write::run(
			array(
				'ability'        => 'update-form',
				'type'           => $writer->type(),
				'id'             => (string) $id,
				'input'          => $input,
				'destructive'    => $writer->is_live() && ApprovalMode::published_edits_need_approval(),
				'always_approve' => $edit->asks(),
				'snapshot'       => $snapshot,
				'version'        => $version,
				'seen'           => Write::hash( $stored ),
				'mutate'         => static function () use ( $input, $writer, $edit, $id, $form, $routes ) {
					if ( ! $writer->save( $id, $form ) ) {
						/* translators: %s: form plugin name */
						return Support::error( 'save_failed', sprintf( __( '%s did not save the form.', 'site-switchboard' ), $writer->label() ), 500 );
					}
					$changed = self::changed_on_save( $writer, $id, $routes );
					if ( $changed ) {
						return $changed;
					}
					$notes = $edit->notes();
					if ( Write::exact( $writer->stored( $id ) ) !== Write::exact( $form ) ) {
						$notes[] = __( 'Another plugin changed something else in the form while it was saved. Read it again before the next change.', 'site-switchboard' );
					}
					return self::result( $input['plugin'], $id, $writer, $edit, $notes );
				},
			)
		);
	}

	/**
	 * An error when the emails or the visitors now go elsewhere than what was asked for, and approved.
	 *
	 * @param array<string,mixed> $routes
	 */
	public static function changed_on_save( FormsWriter $writer, int $id, array $routes ): ?\WP_Error {
		$now = $writer->stored( $id );
		if ( null !== $now ) {
			$writer->open( $now );
			if ( Write::exact( $routes ) === Write::exact( $writer->routes() ) ) {
				return null;
			}
		}
		return Support::error( 'changed_on_save', __( 'The form was saved, but another plugin changed who gets its emails or where visitors are sent. Tell the site owner.', 'site-switchboard' ), 500 );
	}

	/**
	 * @param array<int,string> $notes
	 * @return array<string,mixed>
	 */
	private static function result( string $plugin, int $id, FormsWriter $writer, FormsEdit $edit, array $notes ): array {
		$added = array();
		foreach ( $edit->added() as $field ) {
			$added[] = array(
				'id'    => $field['id'],
				'label' => Forms::safe_text( $field['label'] ),
			);
		}
		return array(
			'plugin'     => $plugin,
			'form_id'    => $id,
			'title'      => Forms::safe_text( $writer->settings()['title'] ),
			'active'     => $writer->is_live(),
			'new_fields' => $added,
			'notes'      => array_map( array( Forms::class, 'safe_text' ), $notes ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_create( $input = null ): ?array {
		$input  = Support::arr( $input );
		$writer = self::writer( $input );
		$edit   = $writer ? self::filled( $writer, $input ) : null;
		return $edit instanceof FormsEdit ? $edit->card( 0 ) : null;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_update( $input = null ): ?array {
		$input  = Support::arr( $input );
		$writer = self::writer( $input );
		$id     = (int) ( $input['form_id'] ?? 0 );
		$stored = $writer ? $writer->stored( $id ) : null;
		$edit   = null === $stored ? null : self::edited( $writer, $stored, (array) $input['changes'] );
		return $edit instanceof FormsEdit ? $edit->card( $id ) : null;
	}

	/**
	 * What an approval covers: all the owner read, and the address {admin_email} stands for.
	 *
	 * @param mixed $input
	 */
	public static function create_state( $input = null ): string {
		return self::state( array( __CLASS__, 'preview_create' ), $input, null );
	}

	/**
	 * @param mixed $input
	 */
	public static function update_state( $input = null ): string {
		$input  = Support::arr( $input );
		$writer = self::writer( $input );
		return self::state( array( __CLASS__, 'preview_update' ), $input, $writer ? $writer->stored( (int) ( $input['form_id'] ?? 0 ) ) : null );
	}

	/**
	 * What an approval is bound to. Only a hash of it is kept.
	 *
	 * @param mixed                        $input
	 * @param array<int|string,mixed>|null $stored
	 */
	public static function state( callable $preview, $input, ?array $stored ): string {
		$card = Redact::unmasked(
			static function () use ( $preview, $input ): ?array {
				return $preview( $input );
			}
		);
		return Write::exact( array( $stored, $card, get_option( 'admin_email' ) ) );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function restore( string $type, int $id, $before, $after ): bool {
		$writer = self::writer_of( $type );
		// Only a form this change moved to the trash is taken out of it.
		$trashed = $writer && null === $after && is_array( $before ) ? $writer->stored( $id, true ) : null;
		$now     = $writer ? $trashed ?? $writer->stored( $id ) : null;
		if ( null === $now ) {
			return false;
		}
		if ( null === $before ) {
			return $writer->trash( $id );
		}
		if ( ! is_array( $before ) ) {
			return false;
		}
		$same = Write::exact( $now ) === Write::exact( $before );
		if ( $same && null === $trashed ) {
			return true;
		}
		if ( ! $same && ! current_user_can( 'unfiltered_html' ) ) {
			$kept = self::texts( $writer->readable( $now ) );
			foreach ( array_diff( self::texts( $writer->readable( $before ) ), $kept ) as $text ) {
				if ( 1 === preg_match( '/<\s*\/?\s*(?:script|iframe|object|embed|svg|style)\b|\bon[a-z]+\s*=|javascript:/i', FormsText::decoded( $text ) ) ) {
					return Journal::refuse( Journal::ERROR_CODE_NOT_ALLOWED );
				}
			}
		}
		if ( null !== $trashed && ( ! $writer->can_trash( $id ) || ( ! $same && ! $writer->can_edit( $id ) ) || is_wp_error( self::edited( $writer, $before, array() ) ) || ! $writer->untrash( $id ) ) ) {
			return false;
		}
		$done = Write::exact( $writer->stored( $id ) ) === Write::exact( $before )
			|| ( $writer->save( $id, $before ) && Write::exact( $writer->stored( $id ) ) === Write::exact( $before ) );
		if ( ! $done && null !== $trashed ) {
			$writer->trash( $id );
		}
		return $done;
	}

	/**
	 * @param array<string,mixed> $form
	 * @return array<int,string>
	 */
	private static function texts( array $form ): array {
		$out = array();
		array_walk_recursive(
			$form,
			static function ( $value ) use ( &$out ): void {
				if ( is_string( $value ) ) {
					$out[] = $value;
				}
			}
		);
		return $out;
	}

	public static function is_form_type( string $type ): bool {
		return isset( self::restore_handlers()[ $type ] );
	}

	/**
	 * The title of a form in the change history, also when it is in the trash. Empty when it is gone.
	 */
	public static function title( string $type, int $id ): string {
		$writer = self::writer_of( $type );
		$form   = $writer ? $writer->stored( $id ) ?? $writer->stored( $id, true ) : null;
		return Support::text( (string) ( $form['title'] ?? '' ) );
	}

	/**
	 * The parts of a form that a change in the history touched. The rest can
	 * hold the settings of any add-on.
	 *
	 * @param mixed $before
	 * @param mixed $after
	 * @return array{0:mixed,1:mixed}
	 */
	public static function touched( string $type, $before, $after ): array {
		foreach ( self::writers() as $writer ) {
			if ( $type === $writer->type() ) {
				return self::differing( is_array( $before ) ? $writer->readable( $before ) : $before, is_array( $after ) ? $writer->readable( $after ) : $after );
			}
		}
		return array( $before, $after );
	}

	/**
	 * What a change in the history did to a form, in words: a label, the text
	 * before and the text after. Empty when there is nothing it can say.
	 *
	 * @param mixed $before
	 * @param mixed $after
	 * @return array<int,array{0:string,1:string,2:string}>
	 */
	public static function summary( string $type, string $ability, $before, $after ): array {
		$writer = self::writer_of( $type );
		if ( ! $writer || ( ! is_array( $before ) && ! is_array( $after ) ) ) {
			return array();
		}
		try {
			$old = is_array( $before ) ? self::parts( $writer, $before ) : array();
			$new = is_array( $after ) ? self::parts( $writer, $after ) : array();
		} catch ( \Throwable $e ) {
			return array();
		}
		$rows = array();
		$made = ! $old;
		if ( $made ) {
			$rows[] = array( __( 'Form', 'site-switchboard' ), '', Registry::PREFIX . 'set-form-status' === $ability ? __( 'Taken out of the trash', 'site-switchboard' ) : __( 'Created', 'site-switchboard' ) );
		} elseif ( ! $new ) {
			return array( array( __( 'Form', 'site-switchboard' ), '', __( 'Moved to the trash', 'site-switchboard' ) ) );
		}
		foreach ( $new + $old as $key => $part ) {
			$was   = $old[ $key ][1] ?? '';
			$now   = $new[ $key ][1] ?? '';
			$field = 1 === preg_match( '/^(field [^ ]+) /', $key, $found ) ? $found[1] : '';
			// A field that comes or goes is one line, and a new form is told without the settings and texts of each part.
			if ( '' !== $field && ( $made || ! isset( $old[ $field ], $new[ $field ] ) ) ) {
				continue;
			}
			if ( $made && preg_match( '/ (subject|message)$/', $key ) ) {
				continue;
			}
			if ( 'order' === $key && ! $made ) {
				// Only a move counts here: a field that comes or goes has its own line.
				$ids = array_keys( array_intersect_key( $old, $new ) );
				if ( array_values( array_intersect( array_keys( $old ), $ids ) ) === array_values( array_intersect( array_keys( $new ), $ids ) ) ) {
					continue;
				}
			}
			if ( $was !== $now ) {
				$name = $part[0];
				if ( 0 === strpos( $key, 'field ' ) && '' === $field && ! $made ) {
					$name = '' === $now ? __( 'Removed field', 'site-switchboard' ) : ( '' === $was ? __( 'New field', 'site-switchboard' ) : $name );
				}
				if ( $made && 0 === strpos( $key, 'field ' ) ) {
					continue;
				}
				$rows[] = array( $name, $was, $now );
			}
		}
		return $rows;
	}

	/**
	 * The parts of a form a person knows, each with its name and its text.
	 *
	 * @param array<string,mixed> $form
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function parts( FormsWriter $writer, array $form ): array {
		$writer->open( $form );
		$yes_no = static function ( bool $value ): string {
			return $value ? __( 'Yes', 'site-switchboard' ) : __( 'No', 'site-switchboard' );
		};
		$out    = array();
		$names  = array(
			'title'       => __( 'Title', 'site-switchboard' ),
			'description' => __( 'Description', 'site-switchboard' ),
			'submit_text' => __( 'Text of the submit button', 'site-switchboard' ),
		);
		foreach ( array_intersect_key( $writer->settings(), $names ) as $key => $value ) {
			$out[ $key ] = array( $names[ $key ], (string) $value );
		}
		if ( $writer instanceof FormsGravityWriter ) {
			$out['live'] = array( __( 'Visitors can send it', 'site-switchboard' ), $yes_no( $writer->is_live() ) );
		}
		$settings = array(
			'required'    => __( 'required', 'site-switchboard' ),
			'choices'     => __( 'choices', 'site-switchboard' ),
			'placeholder' => __( 'placeholder', 'site-switchboard' ),
			'help'        => __( 'help text', 'site-switchboard' ),
		);
		$order    = array();
		foreach ( $writer->fields() as $field ) {
			$id                    = 'field ' . $field['id'];
			$order[]               = $field['label'];
			$out[ $id ]            = array( __( 'Field', 'site-switchboard' ), (string) $field['label'] );
			foreach ( $settings as $key => $name ) {
				$value = $field[ $key ] ?? '';
				$value = is_bool( $value ) ? $yes_no( $value ) : implode( "\n", (array) $value );
				/* translators: 1: field label, 2: setting, such as "help text" */
				$out[ $id . ' ' . $key ] = array( sprintf( __( 'Field "%1$s", %2$s', 'site-switchboard' ), $field['label'], $name ), $value );
			}
		}
		$out['order'] = array( __( 'Fields, in order', 'site-switchboard' ), implode( "\n", $order ) );
		foreach ( $writer->notifications() as $mail ) {
			$id                   = 'mail ' . $mail['id'];
			$out[ $id ]           = array( __( 'Who gets the email', 'site-switchboard' ), FormsEdit::mail_line( $mail ) );
			/* translators: %s: name of a notification */
			$out[ $id . ' subject' ] = array( sprintf( __( 'Subject of "%s"', 'site-switchboard' ), $mail['name'] ), (string) $mail['subject'] );
			/* translators: %s: name of a notification */
			$out[ $id . ' message' ] = array( sprintf( __( 'Message of "%s"', 'site-switchboard' ), $mail['name'] ), (string) $mail['message'] );
		}
		foreach ( $writer->confirmations() as $ending ) {
			$id         = 'ending ' . $ending['id'];
			$out[ $id ] = array( __( 'What visitors get after sending', 'site-switchboard' ), FormsEdit::ending_line( $ending ) );
			if ( 'message' === $ending['type'] ) {
				/* translators: %s: name of a confirmation */
				$out[ $id . ' message' ] = array( sprintf( __( 'Message of "%s"', 'site-switchboard' ), $ending['name'] ), (string) $ending['message'] );
			}
		}
		return $out;
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 * @return array{0:mixed,1:mixed}
	 */
	private static function differing( $before, $after ): array {
		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return array( $before, $after );
		}
		// Fields in a list are told apart by their ID, so one that is new or gone doesn't move the rest.
		$before = self::by_id( $before );
		$after  = self::by_id( $after );
		$out    = array( array(), array() );
		foreach ( array_keys( $before + $after ) as $key ) {
			if ( ! array_key_exists( $key, $before ) ) {
				$out[1][ $key ] = $after[ $key ];
			} elseif ( ! array_key_exists( $key, $after ) ) {
				$out[0][ $key ] = $before[ $key ];
			} elseif ( $before[ $key ] !== $after[ $key ] ) {
				list( $out[0][ $key ], $out[1][ $key ] ) = self::differing( $before[ $key ], $after[ $key ] );
			}
		}
		$order = array( array_keys( array_intersect_key( $before, $after ) ), array_keys( array_intersect_key( $after, $before ) ) );
		if ( $order[0] !== $order[1] ) {
			$out[0]['order'] = implode( ', ', $order[0] );
			$out[1]['order'] = implode( ', ', $order[1] );
		}
		return $out;
	}

	/**
	 * @param array<int|string,mixed> $items
	 * @return array<int|string,mixed>
	 */
	private static function by_id( array $items ): array {
		$out = array();
		foreach ( $items as $key => $item ) {
			if ( ! is_int( $key ) || ! is_array( $item ) || ! is_scalar( $item['id'] ?? null ) ) {
				return $items;
			}
			$out[ '#' . $item['id'] ] = $item;
		}
		return $out;
	}
}
