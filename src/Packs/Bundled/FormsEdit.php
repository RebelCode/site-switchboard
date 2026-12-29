<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\ChangeText;
use RebelCode\SiteSwitchboard\Abilities\Redact;

defined( 'ABSPATH' ) || exit;

/**
 * The changes one call makes to one form: checks each, makes it in the open
 * form of a FormsWriter, and keeps what the site owner has to know about it.
 * It only reads the site.
 */
final class FormsEdit {

	private const KEYS = array(
		'form'         => array( 'title', 'description', 'submit_text' ),
		'add-field'    => array( 'type', 'label', 'required', 'choices', 'placeholder', 'help', 'after' ),
		'change-field' => array( 'field', 'label', 'required', 'choices', 'placeholder', 'help' ),
		'remove-field' => array( 'field' ),
		'move-field'   => array( 'field', 'after' ),
		'notification' => array( 'notification', 'name', 'active', 'to', 'add_to', 'subject', 'message', 'reply_to' ),
		'confirmation' => array( 'confirmation', 'message', 'page_id', 'url' ),
	);

	/** The tags of every text that is sent. Gravity Forms fills in tags that a visitor typed where {all_fields} stands, so only a message that goes by email takes that one. */
	private const TAGS = array( 'field', 'date' );

	private FormsWriter $writer;
	private bool $is_new;
	private bool $asks = false;

	/** @var array<string,mixed> */
	private array $routes;

	/** @var array<int,array<string,mixed>> */
	private array $mails;

	/** @var array<int,array<string,mixed>> */
	private array $endings;

	/** @var array<int,string> */
	private array $lines = array();

	/**
	 * The lines for the agent. What it was not shown and guessed right must not
	 * read differently here from what it guessed wrong.
	 *
	 * @var array<int,string>
	 */
	private array $told = array();

	/** @var array<int,string> What decides who gets an email, read before the other lines. */
	private array $first = array();

	/** @var array<int,string> */
	private array $first_told = array();

	/** @var array<string,array<string,string>> For the agent, by part and ID: only what the call gave, not what it changes. */
	private array $given = array();

	/** @var array<int,string> */
	private array $outside = array();

	/** @var array<int,string> The same, next to what the agent was shown of the text before. */
	private array $outside_told = array();

	/** @var array<int,string> */
	private array $texts = array();

	/** @var array<int,array{id:string,label:string}> */
	private array $added = array();

	/**
	 * @param array<string,mixed>|null $form What the plugin has stored, or null for a new form.
	 */
	public function __construct( FormsWriter $writer, ?array $form ) {
		$this->writer = $writer;
		$this->is_new = null === $form;
		if ( null === $form ) {
			$writer->open_blank();
		} else {
			$writer->open( $form );
		}
		$this->routes  = $writer->routes();
		$this->mails   = $writer->notifications();
		$this->endings = $writer->confirmations();
	}

	/**
	 * @return array<int,string>
	 */
	public static function actions(): array {
		return array_keys( self::KEYS );
	}

	/**
	 * @param array<string,mixed> $input The input of create-form.
	 */
	public function fill( array $input ): void {
		$this->change( array( 'action' => 'form' ) + array_intersect_key( $input, array_flip( self::KEYS['form'] ) ) );
		foreach ( $input['fields'] as $field ) {
			$this->change( array( 'action' => 'add-field' ) + $field );
		}
		$email = current( wp_list_filter( $this->writer->fields(), array( 'type' => 'email' ) ) );
		$mail  = (array) ( $input['notification'] ?? array() ) + array(
			/* translators: %s: title of a form */
			'subject' => sprintf( __( 'New submission from %s', 'site-switchboard' ), $this->writer->settings()['title'] ),
			'message' => '{all_fields}',
		);
		if ( $email ) {
			$mail += array( 'reply_to' => '{field:' . ( 1 + (int) array_search( $email['id'], array_column( $this->added, 'id' ), true ) ) . '}' );
		}
		$this->change(
			array(
				'action'       => 'notification',
				'notification' => $this->mails[0]['id'],
			) + $mail
		);
		if ( ! empty( $input['confirmation'] ) ) {
			$this->change(
				array(
					'action'       => 'confirmation',
					'confirmation' => $this->endings[0]['id'],
				) + (array) $input['confirmation']
			);
		}
	}

	/**
	 * @param array<string,mixed> $change One item of update-form's changes.
	 */
	public function change( array $change ): void {
		$action  = (string) ( $change['action'] ?? '' );
		$unknown = array_diff( array_map( 'strval', array_keys( $change ) ), array( 'action' ), self::KEYS[ $action ] ?? array() );
		if ( ! isset( self::KEYS[ $action ] ) ) {
			/* translators: %s: list of actions */
			FormsText::refuse( 'unknown_action', sprintf( __( 'Every change needs one of these actions: %s.', 'site-switchboard' ), implode( ', ', array_keys( self::KEYS ) ) ) );
		}
		if ( $unknown ) {
			FormsText::refuse(
				'not_writable',
				sprintf(
					/* translators: 1: names of settings, 2: action such as change-field, 3: names of settings, 4: form plugin name */
					__( 'These tools can\'t set %1$s. The action %2$s takes %3$s. Copies (cc and bcc), other mail headers, the sender, attachments, default values, captcha, payments, passwords, webhooks and add-on settings are changed in the form editor of %4$s.', 'site-switchboard' ),
					implode( ', ', $unknown ),
					$action,
					implode( ', ', self::KEYS[ $action ] ),
					$this->writer->label()
				)
			);
		}
		switch ( $action ) {
			case 'form':
				$this->change_settings( $change );
				break;
			case 'add-field':
				$this->add_field( $change );
				break;
			case 'change-field':
				$this->change_field( $change );
				break;
			case 'remove-field':
				$this->remove_field( $this->field( $change ) );
				break;
			case 'move-field':
				$this->move_field( $this->field( $change ), $this->position( $change ) );
				break;
			case 'notification':
				$this->change_notification( $change );
				break;
			case 'confirmation':
				$this->change_confirmation( $change );
				break;
		}
	}

	/**
	 * Whether the owner is asked whatever the agent's settings are.
	 */
	public function asks(): bool {
		return $this->asks || ( ! $this->is_new && $this->routes !== $this->writer->routes() );
	}

	/**
	 * @return array<int,array{id:string,label:string}>
	 */
	public function added(): array {
		return $this->added;
	}

	/**
	 * @return array<int,string>
	 */
	public function notes(): array {
		$notes = array();
		$texts = implode( "\n", array_column( $this->writer->notifications(), 'message' ) );
		foreach ( false === strpos( $texts, '{all_fields' ) ? $this->added : array() as $field ) {
			if ( ! $this->writer->uses( $field['id'] ) ) {
				/* translators: 1: field label, 2: field ID */
				$notes[] = sprintf( __( 'No email of this form holds the answers to "%1$s" yet. Add {field:%2$s} to the message of a notification to send them.', 'site-switchboard' ), FormsText::decoded( wp_strip_all_tags( $field['label'] ) ), $field['id'] );
			}
		}
		return $notes;
	}

	/**
	 * For Preview: what the owner reads, or with contact details masked what the agent and emails get.
	 *
	 * @return array<string,mixed>
	 */
	public function card( int $form_id ): array {
		$show  = static function ( string $text ): string {
			return Redact::is_unmasked() ? $text : Forms::safe_text( $text );
		};
		$title = $show( $this->writer->settings()['title'] );
		// With contact details shared, the owner gets this card too.
		$full  = Redact::is_unmasked() || Redact::shares_contact_details();
		$mails = $this->compared( $this->mails, $this->writer->notifications(), array( __CLASS__, 'mail_line' ), $full ? array() : $this->given['mail'] ?? array() );
		$ends  = $this->compared( $this->endings, $this->writer->confirmations(), array( __CLASS__, 'ending_line' ), $full ? array() : $this->given['ending'] ?? array() );
		$facts = array(
			array( __( 'Form plugin', 'site-switchboard' ), $this->writer->label() ),
		);
		if ( ! $this->is_new ) {
			$facts[] = array( __( 'Form', 'site-switchboard' ), sprintf( '#%d', $form_id ) );
		}
		$facts[] = array( __( 'Visitors can send it', 'site-switchboard' ), $this->writer->is_live() ? __( 'Yes, wherever it is on a page', 'site-switchboard' ) : __( 'No, it is inactive', 'site-switchboard' ) );
		$outside = array_unique( $full ? $this->outside : $this->outside_told );
		// A mail link whose text is its address is found twice.
		$outside = array_filter(
			$outside,
			static function ( string $address ) use ( $outside ): bool {
				return 0 !== strpos( $address, 'mailto:' ) || ! in_array( substr( $address, 7 ), $outside, true );
			}
		);
		return array(
			'kind'  => 'form',
			/* translators: %s: form title */
			'title' => sprintf( $this->is_new ? __( 'Create the form "%s"', 'site-switchboard' ) : __( 'Change the form "%s"', 'site-switchboard' ), $title ),
			'facts' => $facts,
			'lists' => array_values(
				array_filter(
					array(
						array( __( 'New outside addresses', 'site-switchboard' ), array_map( $show, array_values( $outside ) ) ),
						array( __( 'Who gets the emails', 'site-switchboard' ), array_map( $show, $mails ) ),
						array( __( 'What visitors get after sending', 'site-switchboard' ), array_map( $show, $ends ) ),
						array( __( 'Changes', 'site-switchboard' ), array_map( $show, $full ? array_merge( $this->first, $this->lines ) : array_merge( $this->first_told, $this->told ) ) ),
					),
					static function ( array $row ): bool {
						return array() !== $row[1];
					}
				)
			),
			'code'  => ChangeText::join( $this->texts ),
		);
	}

	/**
	 * One line for each notification or confirmation that is new or reads differently now.
	 *
	 * @param array<int,array<string,mixed>> $before
	 * @param array<int,array<string,mixed>> $after
	 * @param array<string,string>           $given Lines to use instead, by ID.
	 * @return array<int,string>
	 */
	private function compared( array $before, array $after, callable $line, array $given ): array {
		$old = $this->is_new ? array() : array_map( $line, array_column( $before, null, 'id' ) );
		$out = array();
		foreach ( $after as $item ) {
			if ( isset( $given[ $item['id'] ] ) ) {
				$out[] = $given[ $item['id'] ];
				continue;
			}
			$now = $line( $item );
			$was = $old[ $item['id'] ] ?? null;
			if ( $now !== $was ) {
				// On two lines, so the old and the new can be told apart.
				$out[] = null === $was ? $now : $was . "\n→ " . $now;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $mail
	 */
	public static function mail_line( array $mail ): string {
		$parts = array();
		foreach ( array(
			/* translators: %s: email addresses */
			'to'       => __( 'to %s', 'site-switchboard' ),
			/* translators: %s: email addresses */
			'cc'       => __( 'copy to %s', 'site-switchboard' ),
			/* translators: %s: email addresses */
			'bcc'      => __( 'hidden copy to %s', 'site-switchboard' ),
			/* translators: %s: email address */
			'reply_to' => __( 'replies go to %s', 'site-switchboard' ),
		) as $key => $text ) {
			if ( '' !== $mail[ $key ] ) {
				$parts[] = sprintf( $text, self::in_words( $mail[ $key ] ) );
			}
		}
		return sprintf( '"%1$s" (%2$s): %3$s', $mail['name'], $mail['active'] ? __( 'on', 'site-switchboard' ) : __( 'off', 'site-switchboard' ), implode( ', ', $parts ) );
	}

	/**
	 * A list of addresses as a person reads it, with the tags of the form
	 * plugin said in words.
	 */
	private static function in_words( string $addresses ): string {
		return (string) preg_replace_callback(
			'/\{(?<label>[^{}]*):(?<id>[\d.]+)\}|\{field_id="(?<number>[\d.]+)"\}|(?<admin>\{admin_email\}|\[_site_admin_email\])|\[(?<name>[a-zA-Z][\w-]*)\]/',
			static function ( array $tag ): string {
				if ( ! empty( $tag['admin'] ) ) {
					return __( 'the site\'s admin address', 'site-switchboard' );
				}
				if ( isset( $tag['id'] ) && '' !== $tag['id'] ) {
					/* translators: 1: field label, 2: field ID */
					return sprintf( __( 'the address from the field "%1$s" (field %2$s)', 'site-switchboard' ), $tag['label'], $tag['id'] );
				}
				/* translators: %s: name or ID of a field */
				return sprintf( __( 'the address from the field "%s"', 'site-switchboard' ), ! empty( $tag['name'] ) ? $tag['name'] : $tag['number'] );
			},
			(string) preg_replace( '/\s*,\s*/', ', ', $addresses )
		);
	}

	/**
	 * @param array<string,mixed> $ending
	 */
	public static function ending_line( array $ending ): string {
		$name  = '"' . $ending['name'] . '": ';
		// What stands behind the address can pass on answers. The owner reads it, the agent never does.
		$whole = static function ( string $url ) use ( $ending ): string {
			if ( ! Redact::is_unmasked() ) {
				return Forms::bare_address( $url );
			}
			$parts = explode( '#', $url, 2 );
			if ( '' !== $ending['query'] ) {
				$parts[0] .= ( false === strpos( $parts[0], '?' ) ? '?' : '&' ) . $ending['query'];
			}
			return implode( '#', $parts );
		};
		if ( 'redirect' === $ending['type'] ) {
			/* translators: %s: web address */
			return $name . sprintf( __( 'sent to %s', 'site-switchboard' ), $whole( $ending['url'] ) );
		}
		if ( 'page' === $ending['type'] ) {
			/* translators: 1: page title, 2: web address */
			return $name . sprintf( __( 'sent to the page "%1$s", %2$s', 'site-switchboard' ), get_the_title( $ending['page_id'] ), $whole( (string) get_permalink( $ending['page_id'] ) ) );
		}
		return $name . __( 'a message', 'site-switchboard' );
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private function change_settings( array $change ): void {
		$now   = $this->writer->settings();
		$names = array(
			'title'       => __( 'title', 'site-switchboard' ),
			'description' => __( 'description', 'site-switchboard' ),
			'submit_text' => __( 'text of the submit button', 'site-switchboard' ),
		);
		foreach ( array_intersect_key( $names, $change ) as $key => $name ) {
			$text = (string) $change[ $key ];
			$text = $this->checked_text( $text, $now[ $key ], $name, 'description' === $key ? 'rich' : 'plain' );
			if ( '' === $text && 'description' !== $key ) {
				/* translators: %s: part of a form, such as "title" */
				FormsText::refuse( 'empty_text', sprintf( __( 'The %s can\'t be empty.', 'site-switchboard' ), $name ) );
			}
			$this->writer->set( $key, $text );
			$this->line( ucfirst( $name ), $this->is_new ? null : $now[ $key ], $text );
		}
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private function add_field( array $change ): void {
		$type = (string) ( $change['type'] ?? '' );
		if ( ! in_array( $type, FormsWriter::TYPES, true ) ) {
			/* translators: 1: field type, 2: list of field types, 3: form plugin name */
			FormsText::refuse( 'unknown_type', sprintf( __( 'A field of type "%1$s" can\'t be added with this tool, which knows %2$s. It can be added in the form editor of %3$s.', 'site-switchboard' ), $type, implode( ', ', FormsWriter::TYPES ), $this->writer->label() ) );
		}
		$this->available( $type, 'type' );
		if ( ! isset( $change['label'] ) || ( in_array( $type, FormsWriter::WITH_CHOICES, true ) && empty( $change['choices'] ) ) ) {
			FormsText::refuse( 'incomplete_field', __( 'A new field needs a type and a label, and a dropdown, radio or checkboxes field its choices.', 'site-switchboard' ) );
		}
		$after = $this->position( $change );
		$field = $this->checked( $change, $type, null );
		$id    = $this->writer->add_field( array( 'type' => $type ) + $field, $after );

		$this->added[] = array(
			'id'    => $id,
			'label' => $field['label'],
		);
		$parts = array( $type );
		if ( ! empty( $field['required'] ) ) {
			$parts[] = __( 'required', 'site-switchboard' );
		}
		foreach ( array(
			/* translators: %s: list of choices */
			'choices'     => __( 'choices: %s', 'site-switchboard' ),
			/* translators: %s: text shown inside an empty field */
			'placeholder' => __( 'placeholder: %s', 'site-switchboard' ),
			/* translators: %s: help text of a field */
			'help'        => __( 'help text: %s', 'site-switchboard' ),
		) as $key => $text ) {
			if ( ! empty( $field[ $key ] ) ) {
				$parts[] = sprintf( $text, implode( ', ', (array) $field[ $key ] ) );
			}
		}
		/* translators: 1: field label, 2: what it is */
		$this->note( sprintf( __( 'New field "%1$s" (%2$s)', 'site-switchboard' ), $field['label'], implode( '; ', $parts ) ) );
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private function change_field( array $change ): void {
		$old = $this->field( $change );
		$new = $this->checked( $change, $old['type'], $old );
		if ( isset( $new['choices'] ) && $new['choices'] !== $old['choices'] ) {
			$this->route_choices( $old, array_diff( $old['choices'], $new['choices'] ) );
		}
		$this->writer->change_field( $old['id'], $new );
		$names = array(
			'label'       => __( 'label', 'site-switchboard' ),
			'required'    => __( 'required', 'site-switchboard' ),
			'choices'     => __( 'choices', 'site-switchboard' ),
			'placeholder' => __( 'placeholder', 'site-switchboard' ),
			'help'        => __( 'help text', 'site-switchboard' ),
		);
		foreach ( array_intersect_key( $names, $new ) as $key => $name ) {
			/* translators: 1: field label, 2: setting, such as "help text" */
			$this->line( sprintf( __( 'Field "%1$s", %2$s', 'site-switchboard' ), $old['label'], $name ), $old[ $key ], $new[ $key ] );
		}
	}

	/**
	 * Asks where the choices of a field decide who gets an email, and says whose emails the choices that go were for.
	 *
	 * @param array<string,mixed> $field
	 * @param array<int,string>   $gone
	 */
	private function route_choices( array $field, array $gone ): void {
		foreach ( wp_list_filter( $this->writer->uses( $field['id'] ), array( 'routes' => true ) ) as $use ) {
			$this->asks = true;
			foreach ( array_intersect_key( $use['addresses'] ?? array(), array_flip( $gone ) ) as $choice => $addresses ) {
				/* translators: 1: text of a choice, 2: such as: the notification "Admin", 3: email addresses */
				$this->first[] = sprintf( __( 'The choice "%1$s" decides who gets %2$s. This change affects %3$s.', 'site-switchboard' ), $choice, $use['place'], implode( ', ', $addresses ) );
				if ( ! $this->is_hidden( $field['choices'] ) ) {
					// What stands behind a choice is not always an address, so masking could miss it.
					/* translators: 1: text of a choice, 2: such as: the notification "Admin" */
					$this->first_told[] = sprintf( __( 'The choice "%1$s" decides who gets %2$s.', 'site-switchboard' ), $choice, $use['place'] );
				}
			}
		}
	}

	/**
	 * The settings of a field a change names, each checked.
	 *
	 * @param array<string,mixed>      $change
	 * @param array<string,mixed>|null $old
	 * @return array<string,mixed>
	 */
	private function checked( array $change, string $type, ?array $old ): array {
		$out = array();
		foreach ( array_intersect( array( 'label', 'required', 'choices', 'placeholder', 'help' ), array_keys( $change ) ) as $key ) {
			$value = $change[ $key ];
			if ( null === $old && ( false === $value || '' === $value || array() === $value ) && 'label' !== $key ) {
				continue;
			}
			$this->available( $type, $key );
			switch ( $key ) {
				case 'label':
					$name  = __( 'label', 'site-switchboard' );
					$value = $this->checked_text( (string) $value, $old['label'] ?? '', $name, 'line' );
					if ( '' === $value ) {
						FormsText::refuse( 'empty_text', __( 'A field needs a label.', 'site-switchboard' ) );
					}
					break;
				case 'help':
					$name  = __( 'help text', 'site-switchboard' );
					$value = $this->checked_text( (string) $value, $old['help'] ?? '', $name, 'rich' );
					break;
				case 'placeholder':
					$name  = __( 'placeholder', 'site-switchboard' );
					$value = $this->checked_text( (string) $value, $old['placeholder'] ?? '', $name );
					break;
				case 'choices':
					$value = $this->choices( (array) $value, $old['choices'] ?? array() );
					break;
				default:
					$value = (bool) $value;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * @param array<int,mixed>  $choices
	 * @param array<int,string> $old
	 * @return array<int,string>
	 */
	private function choices( array $choices, array $old ): array {
		$out  = array();
		$name = __( 'choice', 'site-switchboard' );
		foreach ( $choices as $choice ) {
			$choice = (string) $choice;
			// A choice the form has stays as the owner wrote it.
			$out[] = in_array( $choice, $old, true ) && ! Forms::hides( $choice ) ? $choice : $this->checked_text( $choice, '', $name );
		}
		if ( ! $out || in_array( '', $out, true ) || count( array_unique( $out ) ) !== count( $out ) ) {
			FormsText::refuse( 'bad_choices', __( 'Give the whole list of choices, each with its own text.', 'site-switchboard' ) );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $field
	 */
	private function remove_field( array $field ): void {
		$uses = array_unique( array_column( $this->writer->uses( $field['id'] ), 'place' ) );
		if ( $uses ) {
			/* translators: 1: field label, 2: list of places */
			FormsText::refuse( 'field_in_use', sprintf( __( 'The field "%1$s" is still used in %2$s. Take it out there first, then remove it.', 'site-switchboard' ), $field['label'], implode( ', ', $uses ) ) );
		}
		$this->writer->remove_field( $field['id'] );
		$this->asks = true;
		/* translators: 1: field label, 2: field type */
		$this->note( sprintf( __( 'Remove the field "%1$s" (%2$s). Answers sent before stay stored.', 'site-switchboard' ), $field['label'], $field['type'] ) );
	}

	/**
	 * @param array<string,mixed> $field
	 */
	private function move_field( array $field, string $after ): void {
		if ( '' === $after || $after === $field['id'] ) {
			FormsText::refuse( 'bad_position', __( 'Give in after the ID of the field it goes behind, or start.', 'site-switchboard' ) );
		}
		$labels = array_column( $this->writer->fields(), 'label', 'id' );
		$this->writer->move_field( $field['id'], $after );
		// A condition can hide it in its new place, and with it what depends on its answer.
		$this->asks = true;
		$this->note(
			FormsWriter::AT_START === $after
				/* translators: %s: field label */
				? sprintf( __( 'Move the field "%s" to the start', 'site-switchboard' ), $field['label'] )
				/* translators: 1: field label, 2: label of another field */
				: sprintf( __( 'Move the field "%1$s" behind "%2$s"', 'site-switchboard' ), $field['label'], $labels[ $after ] )
		);
	}

	/**
	 * The field a change is about, which has to be one the tools know.
	 *
	 * @param array<string,mixed> $change
	 * @return array<string,mixed>
	 */
	private function field( array $change ): array {
		$field = $this->find_field( (string) ( $change['field'] ?? '' ) );
		if ( null === $field ) {
			/* translators: %s: field ID */
			FormsText::refuse( 'no_field', sprintf( __( 'The form has no field with the ID "%s" that can be changed on its own. The IDs are in the fields of get-form.', 'site-switchboard' ), (string) ( $change['field'] ?? '' ) ) );
		}
		if ( '' === $field['type'] && 'move-field' !== $change['action'] ) {
			/* translators: 1: field label, 2: field type, 3: form plugin name */
			FormsText::refuse( 'field_not_supported', sprintf( __( '"%1$s" is a field of type %2$s, which this tool can only move. It can be changed in the form editor of %3$s.', 'site-switchboard' ), $field['label'], $field['own_type'], $this->writer->label() ) );
		}
		return $field;
	}

	/**
	 * In a new form, whose IDs nobody knows yet, fields go by their place in the call.
	 */
	private function field_id( string $id ): string {
		return $this->is_new && ctype_digit( $id ) ? ( $this->added[ (int) $id - 1 ]['id'] ?? '' ) : $id;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function find_field( string $id ): ?array {
		foreach ( $this->writer->fields() as $field ) {
			if ( $field['id'] === $id ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private function position( array $change ): string {
		$after = (string) ( $change['after'] ?? '' );
		if ( '' !== $after && FormsWriter::AT_START !== $after && null === $this->find_field( $after ) ) {
			/* translators: %s: field ID */
			FormsText::refuse( 'no_field', sprintf( __( 'The form has no field with the ID "%s" to put this one behind.', 'site-switchboard' ), $after ) );
		}
		return $after;
	}

	private function available( string $type, string $key ): void {
		$why = $this->writer->lacks( $type, $key );
		if ( null !== $why ) {
			FormsText::refuse( 'not_supported', $why );
		}
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private function change_notification( array $change ): void {
		$old = $this->named( $this->writer->notifications(), (string) ( $change['notification'] ?? '' ), __( 'notification', 'site-switchboard' ) );
		$new = array();
		if ( isset( $change['name'] ) ) {
			$name        = __( 'name', 'site-switchboard' );
			$new['name'] = $this->checked_text( (string) $change['name'], $old['name'], $name );
			if ( '' === $new['name'] ) {
				/* translators: %s: part of a form, such as "title" */
				FormsText::refuse( 'empty_text', sprintf( __( 'The %s can\'t be empty.', 'site-switchboard' ), $name ) );
			}
		}
		if ( isset( $change['active'] ) ) {
			$new['active'] = (bool) $change['active'];
		}
		foreach ( array( 'to', 'add_to' ) as $key ) {
			if ( isset( $change[ $key ] ) ) {
				$new[ $key ] = array_values( array_unique( array_map( array( $this, 'recipient' ), (array) $change[ $key ] ) ) );
				if ( ! $new[ $key ] ) {
					FormsText::refuse( 'no_recipient', __( 'A notification needs a recipient. To stop it, turn it off with active.', 'site-switchboard' ) );
				}
			}
		}
		if ( isset( $change['reply_to'] ) ) {
			$new['reply_to'] = '' === $change['reply_to'] ? '' : $this->address( (string) $change['reply_to'], true );
		}
		if ( isset( $change['subject'] ) ) {
			$name           = __( 'subject', 'site-switchboard' );
			if ( 'wpforms_form' === $this->writer->type() && false !== strpos( FormsText::decoded( (string) $change['subject'] ), '{field' ) ) {
				FormsText::refuse( 'tag_not_allowed', __( 'WPForms also fills in tags that a visitor typed when an answer is in a subject. Put the answer in the message instead.', 'site-switchboard' ) );
			}
			$new['subject'] = $this->checked_text( (string) $change['subject'], $old['subject'], $name, 'plain', self::TAGS );
		}
		if ( isset( $change['message'] ) ) {
			$name           = __( 'message', 'site-switchboard' );
			$new['message'] = $this->checked_text( (string) $change['message'], $old['message'], $name, 'rich', array_merge( self::TAGS, array( 'all_fields' ) ) );
			$this->text( $name, $old, $new['message'] );
		}
		$this->writer->set_notification( $old['id'], $new );
		$this->give_addresses( $old, $new );
		if ( ! $this->is_new ) {
			foreach ( array(
				/* translators: %s: name of a notification */
				'name'    => __( 'Name of the notification "%s"', 'site-switchboard' ),
				/* translators: %s: name of a notification */
				'subject' => __( 'Subject of "%s"', 'site-switchboard' ),
			) as $key => $text ) {
				if ( isset( $new[ $key ] ) ) {
					$this->line( sprintf( $text, $old['name'] ), $old[ $key ], $new[ $key ] );
				}
			}
		} else {
			$this->line( __( 'Subject of the email', 'site-switchboard' ), null, $new['subject'] );
		}
	}

	/**
	 * Keeps the addresses a call names apart for the agent's card. Next to the
	 * present ones, masked, they would show whether one of them was guessed.
	 *
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $values
	 */
	private function give_addresses( array $old, array $values ): void {
		$parts = array();
		foreach ( array(
			/* translators: %s: email addresses */
			'to'       => __( 'to %s', 'site-switchboard' ),
			/* translators: %s: email addresses */
			'add_to'   => __( 'also to %s', 'site-switchboard' ),
			/* translators: %s: email address */
			'reply_to' => __( 'replies go to %s', 'site-switchboard' ),
		) as $key => $text ) {
			if ( ! empty( $values[ $key ] ) ) {
				$parts[] = sprintf( $text, implode( ', ', (array) $values[ $key ] ) );
			}
		}
		if ( $parts && ! $this->is_new ) {
			$before = $this->given['mail'][ $old['id'] ] ?? '"' . $old['name'] . '": ';
			/* translators: 1: name of a notification, or what was asked for it before, 2: such as "also to a@example.com" */
			$this->given['mail'][ $old['id'] ] = sprintf( __( '%1$s asked for: %2$s', 'site-switchboard' ), trim( $before, ': ' ), implode( ', ', $parts ) );
		}
	}

	/**
	 * @param mixed $address
	 */
	private function recipient( $address ): string {
		return $this->address( (string) $address, false );
	}

	/**
	 * One address, the site's admin address or the answer to an email field, as the plugin writes it.
	 */
	private function address( string $address, bool $is_reply ): string {
		if ( '{admin_email}' === $address ) {
			return $this->writer->tag( 'admin_email' );
		}
		if ( 1 === preg_match( '/^\{field:([^{}]+)\}$/D', $address, $found ) ) {
			$field = $this->find_field( $this->field_id( $found[1] ) );
			if ( null === $field || 'email' !== $field['type'] ) {
				/* translators: %s: field ID */
				FormsText::refuse( 'no_email_field', sprintf( __( 'Field "%s" is not an email field of this form, so nothing can be sent to what visitors type there.', 'site-switchboard' ), $found[1] ) );
			}
			$this->asks = $this->asks || ! $is_reply;
			return $this->writer->tag( 'field', $field['id'] );
		}
		FormsText::not_masked( $address, '', __( 'address', 'site-switchboard' ) );
		if ( ! FormsText::is_address( $address ) ) {
			FormsText::refuse( 'bad_address', __( 'Give every address as its own item: a bare email address without a name, spaces or commas, {admin_email} for the site\'s admin address, or {field:ID} for an email field of the form.', 'site-switchboard' ) );
		}
		// The admin address too: not asking would confirm it to an agent that guessed it.
		$this->asks = true;
		return $address;
	}

	/**
	 * @param array<string,mixed> $change
	 */
	private function change_confirmation( array $change ): void {
		$old  = $this->named( $this->writer->confirmations(), (string) ( $change['confirmation'] ?? '' ), __( 'confirmation', 'site-switchboard' ) );
		$kind = array_keys( array_intersect_key( $change, array_flip( array( 'message', 'page_id', 'url' ) ) ) );
		if ( 1 !== count( $kind ) ) {
			FormsText::refuse( 'bad_confirmation', __( 'Give a confirmation one of message, page_id or url.', 'site-switchboard' ) );
		}
		if ( 'message' === $kind[0] ) {
			$name = __( 'message', 'site-switchboard' );
			$text = $this->checked_text( (string) $change['message'], $old['message'], $name, 'rich', self::TAGS );
			if ( '' === $text ) {
				/* translators: %s: part of a form, such as "title" */
				FormsText::refuse( 'empty_text', sprintf( __( 'The %s can\'t be empty.', 'site-switchboard' ), $name ) );
			}
			$this->text( $name, $old, $text );
			$this->writer->set_confirmation( $old['id'], 'message', $text );
			return;
		}
		$this->asks = true;
		if ( 'url' === $kind[0] ) {
			$url = FormsText::url( (string) $change['url'] );
			$this->writer->set_confirmation( $old['id'], 'redirect', $url );
			$this->given['ending'][ $old['id'] ] = self::ending_line(
				array(
					'type'  => 'redirect',
					'url'   => $url,
					'query' => '',
				) + $old
			);
			return;
		}
		$page = get_post( (int) $change['page_id'] );
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			FormsText::refuse( 'no_page', __( 'page_id has to be the ID of a published page.', 'site-switchboard' ) );
		}
		$this->writer->set_confirmation( $old['id'], 'page', $page->ID );
	}

	/**
	 * @param array<int,array<string,mixed>> $items
	 * @return array<string,mixed>
	 */
	private function named( array $items, string $id, string $what ): array {
		$found = array_column( $items, null, 'id' );
		if ( ! isset( $found[ $id ] ) ) {
			/* translators: 1: notification or confirmation, 2: an ID, 3: the IDs the form has */
			FormsText::refuse( 'no_such_part', sprintf( __( 'The form has no %1$s with the ID "%2$s". It has: %3$s.', 'site-switchboard' ), $what, $id, $found ? implode( ', ', array_keys( $found ) ) : __( 'none', 'site-switchboard' ) ) );
		}
		return $found[ $id ];
	}

	/**
	 * Every text goes through here.
	 *
	 * @param string            $kind  plain, line or rich.
	 * @param array<int,string> $names The tags it can hold, which are then written the plugin's way. In a text of the
	 *                                 form itself they could put the data of whoever looks at it there.
	 */
	private function checked_text( string $text, string $old, string $what, string $kind = 'plain', array $names = array() ): string {
		// A new form starts with texts of its plugin, which nobody here wrote.
		$old  = $this->is_new ? '' : $old;
		$mark = $this->writer->tag_mark();
		$text = 'plain' === $kind ? FormsText::plain( $text, $old, $what ) : FormsText::rich( $text, $old, $what, 'line' === $kind );
		if ( $names ) {
			$this->refuse_tagged_places( $text, $old, $what, '{' );
			$text = FormsText::whole(
				preg_replace_callback(
					'/\{(?:field:([^{}]+)|(all_fields|date))\}/',
					function ( array $found ) use ( $names ): string {
						if ( isset( $found[2] ) ) {
							return in_array( $found[2], $names, true ) ? $this->writer->tag( $found[2] ) : $found[0];
						}
						$field = $this->find_field( $this->field_id( $found[1] ) );
						return null === $field ? $found[0] : $this->writer->tag( 'field', $field['id'] );
					},
					$text
				)
			);
		}
		$tags = '/\{[^{}]*\}|\[[^\[\]]*\]/';
		preg_match_all( $tags, FormsText::decoded( $old ), $kept );
		preg_match_all( $tags, FormsText::decoded( Forms::safe_text( $old ) ), $seen );
		$own = $names ? array_diff( $this->writer->own_tags(), in_array( 'all_fields', $names, true ) ? array() : array( $this->writer->tag( 'all_fields' ) ) ) : array();
		// Of the old ones only what the agent was shown: anything else it can only have guessed.
		// Something stays in its place, or the text around one tag could close up to another.
		$rest = str_replace( array_merge( array_intersect( $kept[0], $seen[0] ), $own ), "\0", FormsText::decoded( $text ) );
		if ( false !== strpbrk( $rest, $names ? '{[' : $mark . '[' ) ) {
			FormsText::refuse(
				'tag_not_allowed',
				$names
					/* translators: %s: part of a form, such as "message" */
					? sprintf( __( 'The %s holds a tag or a square bracket that can\'t be used there. Use {field:ID} with an ID from get-form and {date}, and {all_fields} only in the message of a notification. Write the title of the form or the name of the site as text, and round brackets for square ones.', 'site-switchboard' ), $what )
					/* translators: %s: part of a form, such as "label" */
					: sprintf( __( 'The %s can\'t hold new tags or square brackets, which could fill in the data of whoever opens the form. Use round brackets.', 'site-switchboard' ), $what )
			);
		}
		$this->refuse_tagged_places( $text, $old, $what, $mark );
		$found = FormsText::outside_addresses( $text, $mark );
		array_push( $this->outside, ...array_values( array_diff( $found, FormsText::outside_addresses( $old, $mark ) ) ) );
		array_push( $this->outside_told, ...array_values( array_diff( $found, FormsText::outside_addresses( Forms::safe_text( $old ), $mark ) ) ) );
		$this->asks = $this->asks || $this->outside || $this->outside_told;
		return $text;
	}

	private function refuse_tagged_places( string $text, string $old, string $what, string $mark ): void {
		$places = array_intersect( FormsText::tagged_places( $old, $mark ), FormsText::tagged_places( Forms::safe_text( $old ), $mark ) );
		if ( array_diff( FormsText::tagged_places( $text, $mark ), $places ) ) {
			/* translators: %s: part of a form, such as "message" */
			FormsText::refuse( 'tag_in_address', sprintf( __( 'The %s has a tag right next to a web address or another tag, so what visitors typed could be sent to that address. Put each tag in the text, with a space on both sides.', 'site-switchboard' ), $what ) );
		}
	}

	private function note( string $line ): void {
		$this->lines[] = $line;
		$this->told[]  = $line;
	}

	/**
	 * Whether the agent was not shown all of what a change replaces. The owner
	 * is asked then, and only after that does the answer depend on what it was.
	 *
	 * @param mixed $old
	 */
	private function is_hidden( $old ): bool {
		$hidden     = array_filter( array_filter( (array) $old, 'is_string' ), array( Forms::class, 'hides' ) );
		$this->asks = $this->asks || $hidden;
		return (bool) $hidden;
	}

	/**
	 * @param mixed $old Null when there is nothing to compare with.
	 * @param mixed $new
	 */
	private function line( string $name, $old, $new ): void {
		$text = static function ( $value ): string {
			if ( is_bool( $value ) ) {
				return $value ? __( 'yes', 'site-switchboard' ) : __( 'no', 'site-switchboard' );
			}
			return '"' . implode( '", "', (array) $value ) . '"';
		};
		$line   = $name . ': ' . ( null === $old ? '' : $text( $old ) . ' → ' ) . $text( $new );
		if ( is_array( $old ) && is_array( $new ) ) {
			// In a long list nobody finds the one choice that differs between two copies of it.
			$parts = array();
			if ( array_diff( $old, $new ) ) {
				/* translators: %s: texts of choices */
				$parts[] = sprintf( __( 'removed %s', 'site-switchboard' ), $text( array_diff( $old, $new ) ) );
			}
			if ( array_diff( $new, $old ) ) {
				/* translators: %s: texts of choices */
				$parts[] = sprintf( __( 'added %s', 'site-switchboard' ), $text( array_diff( $new, $old ) ) );
			}
			if ( $parts ) {
				/* translators: 1: name of a setting, 2: what was removed and added, 3: the whole new list */
				$line = sprintf( __( '%1$s: %2$s. The list is now %3$s', 'site-switchboard' ), $name, implode( ', ', $parts ), $text( $new ) );
			}
		}
		$hidden = $this->is_hidden( $old );
		if ( $old !== $new ) {
			$this->lines[] = $line;
		}
		if ( $hidden || $old !== $new ) {
			$this->told[] = $hidden ? $name . ': ' . $text( $new ) : $line;
		}
	}

	/**
	 * A message in full. The agent may not have seen all of the one it replaces.
	 *
	 * @param array<string,mixed> $old
	 */
	private function text( string $what, array $old, string $text ): void {
		$hidden = ! $this->is_new && $this->is_hidden( $old['message'] );
		$name   = '' === $old['name'] ? $what : $what . ' "' . $old['name'] . '"';
		$line   = $this->is_new
			/* translators: %s: which message */
			? sprintf( __( 'Text of the %s', 'site-switchboard' ), $name )
			/* translators: %s: which message */
			: sprintf( __( 'New text of the %s', 'site-switchboard' ), $name );
		if ( $text !== $old['message'] ) {
			$this->texts[] = ChangeText::section( ucfirst( $name ), $this->is_new ? null : $old['message'], $text );
			$this->lines[] = $line;
		}
		if ( $hidden || $text !== $old['message'] ) {
			$this->told[] = $line;
		}
	}
}
