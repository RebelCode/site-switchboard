<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\RawSave;

defined( 'ABSPATH' ) || exit;

/**
 * WPForms keeps a form as one JSON text, which it takes a layer of slashes off
 * whenever it reads it. Text read here has that layer off, and text written
 * gets it.
 */
final class FormsWPFormsWriter implements FormsWriter {

	private const OWN_TYPES = array(
		'text'       => 'text',
		'paragraph'  => 'textarea',
		'email'      => 'email',
		'phone'      => 'phone',
		'number'     => 'number',
		'website'    => 'url',
		'date'       => 'date-time',
		'dropdown'   => 'select',
		'radio'      => 'radio',
		'checkboxes' => 'checkbox',
		'name'       => 'name',
		'address'    => 'address',
		'consent'    => 'gdpr-checkbox',
	);

	private const PAID = array( 'phone', 'website', 'date', 'address' );

	private const WITH_PLACEHOLDER = array( 'text', 'paragraph', 'email', 'phone', 'number', 'website', 'dropdown' );

	/** @var array<string,mixed> */
	private array $form = array();

	/** @var array<string,mixed> What the JSON holds. */
	private array $data = array();

	/** @var array<string,mixed> The same as it was opened. */
	private array $opened = array();

	public function label(): string {
		return 'WPForms';
	}

	public function type(): string {
		return 'wpforms_form';
	}

	public function can_create(): bool {
		// WPForms gives the form of someone who may not edit it settings of its own.
		return wpforms_current_user_can( 'create_forms' ) && wpforms_current_user_can( 'edit_forms' );
	}

	public function can_edit( int $form_id ): bool {
		return wpforms_current_user_can( $form_id > 0 ? 'edit_form_single' : 'edit_forms', $form_id );
	}

	public function can_trash( int $form_id ): bool {
		return wpforms_current_user_can( $form_id > 0 ? 'delete_form_single' : 'delete_forms', $form_id );
	}

	public function stored( int $form_id, bool $trashed = false ): ?array {
		$post = get_post( $form_id );
		return $post && 'wpforms' === $post->post_type && ( 'trash' === $post->post_status ) === $trashed ? array(
			'title'   => $post->post_title,
			'excerpt' => $post->post_excerpt,
			'content' => $post->post_content,
		) : null;
	}

	public function save( int $form_id, array $form ): bool {
		// WPForms rewrites a form it saves, so what it hands to WordPress is replaced before other plugins see it.
		$exact = static function ( $post ) use ( $form_id, $form ) {
			return is_array( $post ) && (int) ( $post['ID'] ?? 0 ) === $form_id ? array_merge(
				$post,
				wp_slash(
					array(
						'post_title'   => $form['title'],
						'post_excerpt' => $form['excerpt'],
						'post_content' => $form['content'],
					)
				)
			) : $post;
		};
		$tidied = static function ( $post ) use ( $form_id, $form ) {
			return is_array( $post ) && (int) ( $post['ID'] ?? 0 ) === $form_id ? array( 'post_content' => wp_slash( self::untidied( wp_unslash( (string) $post['post_content'] ), $form['content'] ) ) ) + $post : $post;
		};
		add_filter( 'wpforms_save_form_args', $exact, PHP_INT_MIN );
		add_filter( 'wpforms_save_form_args', $tidied, PHP_INT_MAX );
		try {
			return (bool) RawSave::run(
				static function () use ( $form_id, $form ) {
					return wpforms()->obj( 'form' )->update( $form_id, wp_slash( (array) wpforms_decode( $form['content'] ) ) );
				}
			);
		} finally {
			remove_filter( 'wpforms_save_form_args', $exact, PHP_INT_MIN );
			remove_filter( 'wpforms_save_form_args', $tidied, PHP_INT_MAX );
		}
	}

	/**
	 * WPForms itself rewrites three settings of every email field on the way,
	 * which nobody asked for. What other plugins changed stays.
	 */
	private static function untidied( string $saved, string $wanted ): string {
		$made = json_decode( $saved, true );
		$want = json_decode( $wanted, true );
		$own  = array_flip( array( 'allowlist', 'denylist', 'default_value' ) );
		foreach ( (array) ( $made['fields'] ?? array() ) as $key => $field ) {
			$asked = $want['fields'][ $key ] ?? null;
			if ( is_array( $asked ) && 'email' === ( $asked['type'] ?? '' ) && array_diff_key( $asked, $own ) === array_diff_key( (array) $field, $own ) ) {
				$made['fields'][ $key ] = $asked;
			}
		}
		return $made === $want ? $wanted : (string) wp_json_encode( $made );
	}

	public function insert() {
		$form = $this->form();
		$id   = (int) wpforms()->obj( 'form' )->add( $this->settings()['title'], array( 'post_content' => wp_slash( $form['content'] ) ) );
		if ( $id <= 0 ) {
			return new \WP_Error( 'site_switchboard_create_failed', __( 'WPForms did not save the form.', 'site-switchboard' ), array( 'status' => 500 ) );
		}
		$this->data = array( 'id' => (string) $id ) + $this->data;
		return $this->save( $id, $this->form() ) ? $id : new \WP_Error( 'site_switchboard_create_failed', __( 'WPForms did not save the whole form.', 'site-switchboard' ), array( 'status' => 500 ) );
	}

	public function trash( int $form_id ): bool {
		return $this->moved( $form_id, 'trash' ) && null === $this->stored( $form_id );
	}

	public function untrash( int $form_id ): bool {
		return $this->moved( $form_id, 'publish' ) && null !== $this->stored( $form_id );
	}

	/** The HTML filters of WordPress would break the JSON of a user without unfiltered_html. */
	private function moved( int $form_id, string $status ): bool {
		return RawSave::keeping_texts(
			$form_id,
			static function () use ( $form_id, $status ): bool {
				return wpforms()->obj( 'form' )->update_status( $form_id, $status );
			}
		);
	}

	public function copy( int $form_id ) {
		$ids = wpforms()->obj( 'form' )->duplicate( $form_id );
		return $ids ? (int) $ids[0] : new \WP_Error( 'site_switchboard_create_failed', __( 'WPForms did not make a whole copy of the form.', 'site-switchboard' ), array( 'status' => 500 ) );
	}

	public function addons( int $form_id ): array {
		$data = json_decode( $this->stored( $form_id )['content'] ?? '', true );
		$paid = array_filter(
			(array) ( $data['payments'] ?? array() ),
			static function ( $settings ): bool {
				return is_array( $settings ) && array() !== array_filter( array_intersect_key( $settings, array_flip( array( 'enable', 'enable_one_time', 'enable_recurring' ) ) ) );
			}
		);
		return array_map( 'strval', array_keys( array_filter( (array) ( $data['providers'] ?? array() ) ) + $paid ) );
	}

	public function readable( array $form ): array {
		return array( 'content' => json_decode( (string) ( $form['content'] ?? '' ), true ) ) + $form;
	}

	public function open( array $form ): void {
		$data = json_decode( $form['content'], true );
		if ( ! is_array( $data ) ) {
			FormsText::refuse( 'unreadable_form', __( 'What WPForms has stored for this form can\'t be read. Open it in the form editor and save it there first.', 'site-switchboard' ) );
		}
		$this->form   = $form;
		$this->data   = $data;
		$this->opened = $data;
	}

	public function open_blank(): void {
		$this->form   = array(
			'title'   => '',
			'excerpt' => '',
			'content' => '',
		);
		$this->opened = array();
		$this->data   = array(
			'fields'   => array(),
			'field_id' => 1,
			'settings' => array(
				'form_title'             => '',
				'form_desc'              => '',
				'submit_text'            => __( 'Submit', 'site-switchboard' ),
				'submit_text_processing' => __( 'Sending...', 'site-switchboard' ),
				'ajax_submit'            => '1',
				'antispam_v3'            => '1',
				'store_spam_entries'     => '0',
				'notification_enable'    => '1',
				'notifications'          => array(
					1 => array(
						'notification_name' => __( 'Default Notification', 'site-switchboard' ),
						'email'             => '{admin_email}',
						'subject'           => '',
						'sender_name'       => '{site_name}',
						'sender_address'    => '{admin_email}',
						'replyto'           => '',
						'message'           => '',
					),
				),
				'confirmations'          => array(
					1 => array(
						'name'           => __( 'Default Confirmation', 'site-switchboard' ),
						'type'           => 'message',
						'message'        => __( 'Thanks for contacting us! We will be in touch with you shortly.', 'site-switchboard' ),
						'message_scroll' => '1',
					),
				),
			),
		);
	}

	public function form(): array {
		return array_merge( $this->form, array( 'content' => $this->data === $this->opened ? $this->form['content'] : (string) wp_json_encode( $this->data ) ) );
	}

	public function is_live(): bool {
		return true;
	}

	/**
	 * @param mixed $value
	 */
	private static function read( $value ): string {
		return is_scalar( $value ) ? wp_unslash( (string) $value ) : '';
	}

	private static function written( string $value ): string {
		return str_replace( '\\', '\\\\', $value );
	}

	public function settings(): array {
		$settings = (array) ( $this->data['settings'] ?? array() );
		return array(
			'title'       => self::read( $settings['form_title'] ?? $this->form['title'] ),
			'description' => self::read( $settings['form_desc'] ?? '' ),
			'submit_text' => self::read( $settings['submit_text'] ?? '' ),
		);
	}

	public function set( string $key, string $value ): void {
		$names = array(
			'title'       => 'form_title',
			'description' => 'form_desc',
			'submit_text' => 'submit_text',
		);

		$this->data['settings'][ $names[ $key ] ] = self::written( $value );
		if ( 'title' === $key ) {
			if ( '0' === $value ) {
				FormsText::refuse( 'bad_title', __( 'WPForms can\'t take 0 as a title.', 'site-switchboard' ) );
			}
			$this->form['title'] = esc_html( $value );
		} elseif ( 'description' === $key ) {
			$this->form['excerpt'] = $value;
		}
	}

	public function fields(): array {
		$out = array();
		foreach ( (array) ( $this->data['fields'] ?? array() ) as $key => $field ) {
			$own     = self::read( $field['type'] ?? '' );
			$choices = array();
			foreach ( is_array( $field['choices'] ?? null ) ? $field['choices'] : array() as $choice ) {
				$choices[] = self::read( $choice['label'] ?? '' );
			}
			$out[] = array(
				'id'          => self::read( $field['id'] ?? $key ),
				'type'        => (string) array_search( $own, self::OWN_TYPES, true ),
				'own_type'    => $own,
				'label'       => self::read( $field['label'] ?? '' ),
				'required'    => ! empty( $field['required'] ),
				'placeholder' => self::read( $field['placeholder'] ?? '' ),
				'help'        => self::read( $field['description'] ?? '' ),
				'choices'     => $choices,
			);
		}
		return $out;
	}

	public function lacks( string $type, string $key ): ?string {
		if ( in_array( $type, self::PAID, true ) && ! wpforms()->is_pro() ) {
			/* translators: %s: field type */
			return sprintf( __( 'WPForms Lite has no %s field, only the paid version does. A text field can ask for the same.', 'site-switchboard' ), $type );
		}
		if ( 'consent' === $type && 'type' === $key && ! wpforms_setting( 'gdpr' ) ) {
			return __( 'WPForms has a consent field only while GDPR Enhancements is on in its settings, which the site owner can turn on. A checkboxes field with one choice does the same.', 'site-switchboard' );
		}
		if ( ( 'placeholder' === $key && ! in_array( $type, self::WITH_PLACEHOLDER, true ) ) || ( 'choices' === $key && ! in_array( $type, self::WITH_CHOICES, true ) ) ) {
			/* translators: 1: setting of a field, 2: field type */
			return sprintf( __( 'WPForms has no single %1$s for a %2$s field. What it offers for one is in its form editor.', 'site-switchboard' ), $key, $type );
		}
		return null;
	}

	public function add_field( array $field, string $after ): string {
		$fields = (array) ( $this->data['fields'] ?? array() );
		$ids    = array_map( 'intval', array_merge( array_keys( $fields ), array_column( $this->fields(), 'id' ) ) );
		$id     = max( array_merge( array( (int) ( $this->data['field_id'] ?? 0 ) - 1 ), $ids ) ) + 1;
		$new    = array(
			'id'          => (string) $id,
			'type'        => self::OWN_TYPES[ $field['type'] ],
			'label'       => '',
			'description' => '',
			'size'        => 'medium',
			'css'         => '',
		);
		switch ( $field['type'] ) {
			case 'name':
				$new['format'] = 'first-last';
				break;
			case 'phone':
				$new['format'] = 'international';
				break;
			case 'address':
				$new['scheme'] = 'international';
				break;
			case 'date':
				$new['format']    = 'date';
				$new['date_type'] = 'datepicker';
				break;
			case 'consent':
				$new['choices'] = array(
					1 => array(
						'label'   => '',
						'value'   => '',
						'image'   => '',
						'default' => '',
					),
				);
				break;
		}
		$this->data['fields']   = $this->placed( $fields, $id, $this->with( $new, $field ), '' === $after ? (string) array_key_last( $fields ) : $after );
		$this->data['field_id'] = $id + 1;
		return (string) $id;
	}

	/**
	 * The fields with one put behind another, each still under its own key.
	 *
	 * @param array<int|string,mixed> $fields
	 * @param int|string              $key
	 * @param array<string,mixed>     $field
	 * @return array<int|string,mixed>
	 */
	private function placed( array $fields, $key, array $field, string $after ): array {
		$at = array_search( self::AT_START === $after ? '' : (string) $this->key( $after ), array_map( 'strval', array_keys( $fields ) ), true );
		$at = false === $at ? 0 : $at + 1;
		return array_slice( $fields, 0, $at, true ) + array( $key => $field ) + array_slice( $fields, $at, null, true );
	}

	/**
	 * @return int|string
	 */
	private function key( string $id ) {
		foreach ( (array) ( $this->data['fields'] ?? array() ) as $key => $field ) {
			if ( self::read( $field['id'] ?? $key ) === $id ) {
				return $key;
			}
		}
		return $id;
	}

	/**
	 * @param array<string,mixed> $stored
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	private function with( array $stored, array $values ): array {
		foreach ( array(
			'label'       => 'label',
			'help'        => 'description',
			'placeholder' => 'placeholder',
		) as $name => $own ) {
			if ( isset( $values[ $name ] ) ) {
				$old            = $stored[ $own ] ?? '';
				$stored[ $own ] = self::written( $values[ $name ] );
				$agreed         = $stored['choices'][1]['label'] ?? null;
				// Visitors of a consent field agree to its one choice, not to its label.
				if ( 'label' === $name && 'gdpr-checkbox' === $stored['type'] && $old === $agreed ) {
					$stored['choices'][1]['label'] = $stored['label'];
				}
			}
		}
		if ( isset( $values['required'] ) && empty( $stored['required'] ) === $values['required'] ) {
			// The form editor leaves the setting out for a field that is not required.
			unset( $stored['required'] );
			if ( $values['required'] ) {
				$stored['required'] = '1';
			}
		}
		if ( isset( $values['choices'] ) ) {
			$old  = array();
			$keys = array( 0 );
			foreach ( is_array( $stored['choices'] ?? null ) ? $stored['choices'] : array() as $key => $choice ) {
				$keys[] = (int) $key;
				$old   += array( self::read( $choice['label'] ?? '' ) => array( $key, $choice ) );
			}
			$next              = max( $keys ) + 1;
			$stored['choices'] = array();
			foreach ( $values['choices'] as $text ) {
				list( $key, $choice ) = $old[ $text ] ?? array(
					$next++,
					array(
						'label' => self::written( $text ),
						'value' => '',
						'image' => '',
					),
				);

				$stored['choices'][ $key ] = $choice;
			}
		}
		return $stored;
	}

	public function change_field( string $id, array $field ): void {
		$key = $this->key( $id );

		$this->data['fields'][ $key ] = $this->with( $this->data['fields'][ $key ], $field );
	}

	public function remove_field( string $id ): void {
		// The next field gets a new ID, so it never shows the answers to this one.
		$this->data['field_id'] = max( (int) $id + 1, (int) ( $this->data['field_id'] ?? 0 ) );
		unset( $this->data['fields'][ $this->key( $id ) ] );
	}

	public function move_field( string $id, string $after ): void {
		$key    = $this->key( $id );
		$fields = $this->data['fields'];
		$field  = $fields[ $key ];
		unset( $fields[ $key ] );
		$this->data['fields'] = $this->placed( $fields, $key, $field, $after );
	}

	public function uses( string $id ): array {
		$out  = array();
		$note = static function ( string $place, $node, bool $routes = false ) use ( &$out, $id ): void {
			if ( self::mentions( $node, $id ) ) {
				$out[] = array(
					'place'  => $place,
					'routes' => $routes,
				);
			}
		};
		foreach ( (array) ( $this->data['fields'] ?? array() ) as $key => $field ) {
			if ( self::read( $field['id'] ?? $key ) !== $id ) {
				/* translators: %s: field label */
				$note( sprintf( __( 'the field "%s"', 'site-switchboard' ), self::read( $field['label'] ?? '' ) ), $field );
			}
		}
		$settings = (array) ( $this->data['settings'] ?? array() );
		$texts    = array_flip( array( 'name', 'notification_name', 'subject', 'message' ) );
		foreach ( $this->notifications() as $mail ) {
			/* translators: %s: name of a notification */
			$place = sprintf( __( 'the notification "%s"', 'site-switchboard' ), $mail['name'] );
			$node  = $settings['notifications'][ $mail['id'] ];
			$note( $place, array_intersect_key( $node, $texts ) );
			$note( $place, array_diff_key( $node, $texts ), true );
		}
		foreach ( $this->confirmations() as $ending ) {
			/* translators: %s: name of a confirmation */
			$place = sprintf( __( 'the confirmation "%s"', 'site-switchboard' ), $ending['name'] );
			$node  = $settings['confirmations'][ $ending['id'] ];
			$note( $place, array_intersect_key( $node, $texts ) );
			$note( $place, array_diff_key( $node, $texts ), true );
		}
		$note( __( 'the settings of the form', 'site-switchboard' ), array_diff_key( $settings, array_flip( array( 'notifications', 'confirmations' ) ) ) );
		foreach ( array_diff_key( $this->data, array_flip( array( 'id', 'field_id', 'fields', 'settings', 'meta' ) ) ) as $part => $node ) {
			/* translators: %s: name of a part of the form, such as "providers" */
			$note( sprintf( __( 'the %s settings of the form', 'site-switchboard' ), $part ), $node );
		}
		return $out;
	}

	/**
	 * Whether anything in there names the field: a tag, a calculation, a
	 * layout, or its ID in a setting about a field.
	 *
	 * @param mixed $node
	 */
	private static function mentions( $node, string $id, bool $about_field = false ): bool {
		if ( is_array( $node ) ) {
			foreach ( $node as $key => $item ) {
				$about = $about_field || 1 === preg_match( '/field|^columns(?:-json)?$/i', (string) $key );
				if ( self::mentions( $item, $id, $about ) || ( 0 === strpos( (string) $key, 'calculation' ) && is_string( $item ) && 1 === preg_match( '/\$F' . preg_quote( $id, '/' ) . '(?!\d)/', $item ) ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! is_scalar( $node ) || is_bool( $node ) ) {
			return false;
		}
		$text = wp_unslash( (string) $node );
		if ( $about_field ) {
			$list = '' !== $text && false !== strpos( '[{', $text[0] ) ? json_decode( $text, true ) : null;
			if ( is_array( $list ) ) {
				return self::mentions( $list, $id, true );
			}
			if ( 1 === preg_match( '/^' . preg_quote( $id, '/' ) . '(?:[._]\w+)*$/D', $text ) ) {
				return true;
			}
		}
		return 1 === preg_match( '/\{field_[a-z_]*id=["\']?' . preg_quote( $id, '/' ) . '(?!\d)/', $text );
	}

	public function notifications(): array {
		return FormsWPForms::notifications( (array) wp_unslash( $this->data['settings'] ?? array() ) );
	}

	public function set_notification( string $id, array $values ): void {
		$mail = $this->data['settings']['notifications'][ $id ];
		foreach ( array(
			'name'     => 'notification_name',
			'subject'  => 'subject',
			'message'  => 'message',
			'reply_to' => 'replyto',
		) as $name => $own ) {
			if ( isset( $values[ $name ] ) ) {
				$mail[ $own ] = self::written( $values[ $name ] );
			}
		}
		if ( isset( $values['to'] ) ) {
			$mail['email'] = self::written( implode( ',', $values['to'] ) );
		}
		if ( isset( $values['add_to'] ) ) {
			$now           = array_filter( array_map( 'trim', explode( ',', self::read( $mail['email'] ?? '' ) ) ), 'strlen' );
			$mail['email'] = self::written( implode( ',', array_unique( array_merge( $now, $values['add_to'] ) ) ) );
		}
		$others = count( $this->data['settings']['notifications'] ) > 1;
		if ( isset( $values['active'] ) && $others && empty( $this->data['settings']['notification_enable'] ) && $values['active'] ) {
			FormsText::refuse( 'not_supported', __( 'All notifications of this form are turned off together, and turning them on would start the others too. They can be turned on in the form editor of WPForms.', 'site-switchboard' ) );
		}
		if ( isset( $values['active'] ) && ( $others || isset( $mail['enable'] ) ) ) {
			$mail['enable'] = $values['active'] ? '1' : '0';
		}
		if ( isset( $values['active'] ) && ! $others ) {
			$this->data['settings']['notification_enable'] = $values['active'] ? '1' : '0';
		}
		$this->data['settings']['notifications'][ $id ] = $mail;
	}

	public function confirmations(): array {
		return FormsWPForms::confirmations( (array) wp_unslash( $this->data['settings'] ?? array() ) );
	}

	public function set_confirmation( string $id, string $type, $value ): void {
		$ending = $this->data['settings']['confirmations'][ $id ];

		$ending['type'] = $type;
		$ending[ $type ] = self::written( (string) $value );
		// They were chosen for another address, and can carry answers to it.
		if ( 'message' !== $type && ! empty( $ending['page_url_parameters'] ) ) {
			$ending['page_url_parameters'] = '';
		}
		$this->data['settings']['confirmations'][ $id ] = $ending;
	}

	public function routes(): array {
		$settings = (array) ( $this->data['settings'] ?? array() );
		$out      = array( ! empty( $settings['notification_enable'] ) );
		foreach ( array( 'notifications', 'confirmations' ) as $part ) {
			foreach ( (array) ( $settings[ $part ] ?? array() ) as $id => $item ) {
				$out[ $part ][ $id ] = array_diff_key( (array) $item, array_flip( array( 'name', 'notification_name', 'subject', 'message' ) ) );
			}
		}
		return $out;
	}

	public function tag( string $name, string $field = '' ): string {
		$tags = array(
			'field' => '{field_id="' . $field . '"}',
			'date'  => '{date format="' . str_replace( array( '"', '{', '}' ), '', (string) get_option( 'date_format' ) ) . '"}',
		);
		return $tags[ $name ] ?? '{' . $name . '}';
	}

	public function tag_mark(): string {
		return '{';
	}

	public function own_tags(): array {
		$tags = array( $this->tag( 'all_fields' ), $this->tag( 'date' ) );
		foreach ( $this->fields() as $field ) {
			if ( ! in_array( $field['own_type'], array( 'password', 'credit-card' ), true ) ) {
				$tags[] = $this->tag( 'field', $field['id'] );
			}
		}
		return $tags;
	}
}
