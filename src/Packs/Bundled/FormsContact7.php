<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

defined( 'ABSPATH' ) || exit;

final class FormsContact7 implements FormsSource {

	private const NOT_FIELDS = array( 'submit', 'response', 'recaptcha', 'turnstile', 'captchac', 'captchar', 'stripe' );
	private const WITH_CHOICES = array( 'select', 'checkbox', 'radio' );

	public function label(): string {
		return 'Contact Form 7';
	}

	public function active(): bool {
		return class_exists( 'WPCF7_ContactForm' ) && function_exists( 'wpcf7_contact_form' );
	}

	public function allows( string $what, int $form_id = 0 ): bool {
		return $form_id > 0 ? current_user_can( 'wpcf7_read_contact_form', $form_id ) : current_user_can( 'wpcf7_read_contact_forms' );
	}

	public function keeps_entries(): bool {
		return false;
	}

	public function forms(): array {
		$out = array();
		foreach ( \WPCF7_ContactForm::find() as $form ) {
			if ( ! $this->allows( self::READ_FORM, $form->id() ) ) {
				continue;
			}
			$out[] = array(
				'id'      => (int) $form->id(),
				'title'   => (string) $form->title(),
				'active'  => true,
				'changed' => (string) get_post_field( 'post_modified_gmt', $form->id() ),
			);
		}
		return $out;
	}

	public function entry_count( int $form_id ): ?int {
		return null;
	}

	public function placed_on( int $form_id ): array {
		return array();
	}

	public function form( int $form_id ): ?array {
		$form = wpcf7_contact_form( $form_id );
		if ( ! $form ) {
			return null;
		}
		$labels = self::labels( (string) $form->prop( 'form' ) );
		$fields = array();
		foreach ( $form->scan_form_tags() as $tag ) {
			if ( '' === (string) $tag->name || in_array( $tag->basetype, self::NOT_FIELDS, true ) ) {
				continue;
			}
			$field = array(
				'id'       => (string) $tag->name,
				'type'     => (string) $tag->basetype,
				'label'    => $labels[ $tag->name ] ?? (string) $tag->name,
				'required' => (bool) $tag->is_required(),
			);
			// Only the labels: the values behind them can be addresses, and a quiz holds its answers.
			if ( in_array( $tag->basetype, self::WITH_CHOICES, true ) ) {
				$field['choices'] = array_map( 'strval', (array) $tag->labels );
			}
			$fields[] = $field;
		}
		$messages = (array) $form->prop( 'messages' );
		return array(
			'title'         => (string) $form->title(),
			'active'        => true,
			'changed'       => (string) get_post_field( 'post_modified_gmt', $form_id ),
			'fields'        => $fields,
			'notifications' => self::notifications( $form ),
			'confirmations' => array(
				array(
					'name'    => 'Sent message',
					'active'  => true,
					'type'    => 'message',
					'message' => (string) ( $messages['mail_sent_ok'] ?? '' ),
				),
			),
			'raw'           => array( $form->title(), $form->get_properties() ),
		);
	}

	/**
	 * The text of the label wrapped round each form tag.
	 *
	 * @return array<string,string>
	 */
	private static function labels( string $template ): array {
		$out = array();
		foreach ( array_slice( explode( '</label>', $template ), 0, -1 ) as $part ) {
			if ( ! preg_match( '#<label[^<>]*>(.*)#s', $part, $block ) || ! preg_match( '/\[[a-z_]+\*?\s+([A-Za-z][\w:.-]*)/', $block[1], $tag ) ) {
				continue;
			}
			$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) preg_replace( '/\[[^\]]*\]/', '', $block[1] ) ) ) );
			if ( '' !== $text ) {
				$out[ $tag[1] ] = $text;
			}
		}
		return $out;
	}

	/**
	 * @param \WPCF7_ContactForm $form
	 * @return array<int,array<string,mixed>>
	 */
	private static function notifications( $form ): array {
		$out = array();
		foreach ( array( 'mail' => 'Mail', 'mail_2' => 'Mail (2)' ) as $property => $name ) {
			$mail = (array) $form->prop( $property );
			if ( ! $mail ) {
				continue;
			}
			$headers = array();
			foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $mail['additional_headers'] ?? '' ) ) as $line ) {
				if ( preg_match( '/^\s*(cc|bcc|reply-to)\s*:(.*)$/i', $line, $match ) ) {
					$headers[ strtolower( $match[1] ) ] = trim( $match[2] );
				}
			}
			$out[] = array(
				'name'     => $name,
				'active'   => 'mail' === $property || ! empty( $mail['active'] ),
				'to'       => (string) ( $mail['recipient'] ?? '' ),
				'cc'       => $headers['cc'] ?? '',
				'bcc'      => $headers['bcc'] ?? '',
				'reply_to' => $headers['reply-to'] ?? '',
				'subject'  => (string) ( $mail['subject'] ?? '' ),
				'message'  => (string) ( $mail['body'] ?? '' ),
			);
		}
		return $out;
	}

	public function needs_scan( array $filters ): bool {
		return false;
	}

	public function entries( int $form_id, array $filters, int $offset, int $limit ): array {
		return array( array(), 0 );
	}

	public function keeps( array $entry, array $filters ): bool {
		return false;
	}

	public function entry( int $entry_id ): ?array {
		return null;
	}
}
