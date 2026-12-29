<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Write;

defined( 'ABSPATH' ) || exit;

/**
 * Gravity Forms keeps a form as three sets of settings beside its title and
 * whether it is active. They are changed as stored: GFAPI::get_form() and
 * update_form() add settings and convert fields on the way.
 */
final class FormsGravityWriter implements FormsWriter {

	private const PARTS = array( 'display_meta', 'confirmations', 'notifications' );

	private const OWN_TYPES = array(
		'text'       => 'text',
		'paragraph'  => 'textarea',
		'email'      => 'email',
		'phone'      => 'phone',
		'number'     => 'number',
		'website'    => 'website',
		'date'       => 'date',
		'dropdown'   => 'select',
		'radio'      => 'radio',
		'checkboxes' => 'checkbox',
		'name'       => 'name',
		'address'    => 'address',
		'consent'    => 'consent',
	);

	private const WITH_PLACEHOLDER = array( 'text', 'paragraph', 'email', 'phone', 'number', 'website', 'date', 'dropdown' );

	/** Longer ones are cut when they are stored. */
	private const TITLE_MAX = 150;

	/** Fields whose answers never go into an email. */
	private const SECRET = array( 'password', 'creditcard' );

	/** @var array<string,mixed> */
	private array $form = array();

	public function label(): string {
		return 'Gravity Forms';
	}

	public function type(): string {
		return 'gravity_form';
	}

	public function can_create(): bool {
		return \GFCommon::current_user_can_any( 'gravityforms_create_form' ) || FormsGravity::is_administrator_under_ceiling();
	}

	public function can_edit( int $form_id ): bool {
		return \GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) || FormsGravity::is_administrator_under_ceiling();
	}

	public function can_trash( int $form_id ): bool {
		return \GFCommon::current_user_can_any( 'gravityforms_delete_forms' ) || FormsGravity::is_administrator_under_ceiling();
	}

	public function stored( int $form_id, bool $trashed = false ): ?array {
		global $wpdb;
		// Gravity Forms has no function that returns a form as stored.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT f.title, f.is_active, m.display_meta, m.confirmations, m.notifications FROM %i f INNER JOIN %i m ON m.form_id = f.id WHERE f.id = %d AND f.is_trash = %d', \GFFormsModel::get_form_table_name(), \GFFormsModel::get_meta_table_name(), $form_id, $trashed ? 1 : 0 ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$form = array(
			'title'     => (string) $row['title'],
			'is_active' => (int) $row['is_active'],
		);
		foreach ( self::PARTS as $part ) {
			$form[ $part ] = \GFFormsModel::unserialize( $row[ $part ] );
		}
		return is_array( $form['display_meta'] ) ? $form : null;
	}

	public function save( int $form_id, array $form ): bool {
		$now = $this->stored( $form_id );
		if ( null === $now || ( $now['title'] !== $form['title'] && ! \GFFormsModel::is_unique_title( $form['title'], $form_id ) ) ) {
			return false;
		}
		foreach ( self::PARTS as $part ) {
			if ( Write::exact( $now[ $part ] ) !== Write::exact( $form[ $part ] ) && false === \GFFormsModel::update_form_meta( $form_id, $form[ $part ], $part ) ) {
				return false;
			}
		}
		foreach ( array( 'title', 'is_active' ) as $column ) {
			if ( $now[ $column ] !== $form[ $column ] && ! is_int( \GFAPI::update_form_property( $form_id, $column, $form[ $column ] ) ) ) {
				return false;
			}
		}
		return true;
	}

	public function insert() {
		$id = \GFAPI::add_form(
			array(
				'confirmations' => $this->form['confirmations'],
				'notifications' => $this->form['notifications'],
			) + $this->form['display_meta']
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$off = \GFAPI::update_form_property( (int) $id, 'is_active', 0 );
		return is_wp_error( $off ) ? $off : (int) $id;
	}

	public function trash( int $form_id ): bool {
		\GFFormsModel::trash_form( $form_id );
		return null === $this->stored( $form_id );
	}

	public function untrash( int $form_id ): bool {
		\GFFormsModel::restore_form( $form_id );
		return null !== $this->stored( $form_id );
	}

	/** Only Gravity Forms can turn a form off. */
	public function turn( int $form_id, bool $on ): bool {
		\GFFormsModel::update_form_active( $form_id, $on );
		$form = $this->stored( $form_id );
		return null !== $form && (bool) $form['is_active'] === $on;
	}

	public function copy( int $form_id ) {
		$id = \GFAPI::duplicate_form( $form_id );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->turn( (int) $id, false ) ? (int) $id : new \WP_Error( 'site_switchboard_create_failed', __( 'Gravity Forms did not make a whole copy of the form.', 'site-switchboard' ), array( 'status' => 500 ) );
	}

	public function addons( int $form_id ): array {
		$names = array();
		foreach ( array_column( $this->feeds( $form_id ), 'addon_slug' ) as $slug ) {
			$names[] = self::addon_name( (string) $slug );
		}
		return $names;
	}

	/** The name of an add-on, or for one that is not running its ID in words. */
	private static function addon_name( string $slug ): string {
		foreach ( class_exists( 'GFAddOn' ) ? \GFAddOn::get_registered_addons( true ) : array() as $addon ) {
			if ( $addon->get_slug() === $slug ) {
				return (string) $addon->get_short_title();
			}
		}
		return ucwords( str_replace( array( '-', '_' ), ' ', (string) preg_replace( '/^gravityforms/', '', $slug ) ) );
	}

	/**
	 * What connects the form to add-ons, with all their settings.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function feeds( int $form_id ): array {
		$feeds = \GFAPI::get_feeds( null, $form_id, null, null );
		return is_wp_error( $feeds ) ? array() : $feeds;
	}

	public function readable( array $form ): array {
		return $form;
	}

	public function open( array $form ): void {
		$this->form = $form;
	}

	public function open_blank(): void {
		$ending     = \GFFormsModel::get_default_confirmation();
		$mail       = array(
			'id'       => uniqid(),
			'isActive' => true,
			'to'       => '{admin_email}',
			'name'     => __( 'Admin Notification', 'site-switchboard' ),
			'event'    => 'form_submission',
			'toType'   => 'email',
			'subject'  => '',
			'message'  => '',
		);
		$this->form = array(
			'title'         => '',
			'is_active'     => 0,
			'display_meta'  => array(
				'title'                => '',
				'description'          => '',
				'labelPlacement'       => 'top_label',
				'descriptionPlacement' => 'below',
				'button'               => array(
					'type'     => 'text',
					'text'     => __( 'Submit', 'site-switchboard' ),
					'imageUrl' => '',
				),
				'fields'               => array(),
				'version'              => \GFForms::$version,
			),
			'confirmations' => array( $ending['id'] => $ending ),
			'notifications' => array( $mail['id'] => $mail ),
		);
	}

	public function form(): array {
		return $this->form;
	}

	public function is_live(): bool {
		return (bool) $this->form['is_active'];
	}

	public function settings(): array {
		return array(
			'title'       => $this->form['title'],
			'description' => (string) ( $this->form['display_meta']['description'] ?? '' ),
			'submit_text' => (string) ( $this->form['display_meta']['button']['text'] ?? '' ),
		);
	}

	public function set( string $key, string $value ): void {
		if ( 'submit_text' === $key ) {
			if ( 'text' !== ( $this->form['display_meta']['button']['type'] ?? 'text' ) ) {
				FormsText::refuse( 'not_supported', __( 'The submit button of this form is an image. It can be changed in the form editor of Gravity Forms.', 'site-switchboard' ) );
			}
			$this->form['display_meta']['button'] = array_merge( array( 'type' => 'text' ), (array) ( $this->form['display_meta']['button'] ?? array() ), array( 'text' => $value ) );
			return;
		}
		if ( 'title' === $key ) {
			if ( mb_strlen( $value ) > self::TITLE_MAX ) {
				/* translators: %d: number of characters */
				FormsText::refuse( 'bad_title', sprintf( __( 'Gravity Forms can\'t take a title of more than %d characters.', 'site-switchboard' ), self::TITLE_MAX ) );
			}
			// Gravity Forms stores a title that is a number as that number, without its zeros.
			// Told apart, "taken" would confirm an address guessed in the title of another form.
			if ( is_numeric( $value ) || Forms::hides( $value ) || ! \GFFormsModel::is_unique_title( $value, (int) ( $this->form['display_meta']['id'] ?? 0 ) ) ) {
				FormsText::refuse( 'bad_title', __( 'Gravity Forms needs a title that no other form has, in its trash too, and that is not just a number and holds no contact details.', 'site-switchboard' ) );
			}
			$this->form['title'] = $value;
		}
		$this->form['display_meta'][ $key ] = $value;
	}

	public function fields(): array {
		$out = array();
		foreach ( (array) ( $this->form['display_meta']['fields'] ?? array() ) as $field ) {
			$own   = (string) ( $field['type'] ?? '' );
			$input = (string) ( $field['inputType'] ?? '' );
			$out[] = array(
				'id'          => (string) ( $field['id'] ?? '' ),
				'type'        => '' === $input || $input === $own ? (string) array_search( $own, self::OWN_TYPES, true ) : '',
				'own_type'    => $own,
				'label'       => (string) ( $field['label'] ?? '' ),
				'required'    => ! empty( $field['isRequired'] ),
				'placeholder' => (string) ( $field['placeholder'] ?? '' ),
				'help'        => (string) ( $field['description'] ?? '' ),
				'choices'     => array_map( 'strval', array_column( is_array( $field['choices'] ?? null ) ? $field['choices'] : array(), 'text' ) ),
			);
		}
		return $out;
	}

	public function lacks( string $type, string $key ): ?string {
		if ( ( 'placeholder' === $key && ! in_array( $type, self::WITH_PLACEHOLDER, true ) ) || ( 'choices' === $key && ! in_array( $type, self::WITH_CHOICES, true ) ) ) {
			/* translators: 1: setting of a field, 2: field type */
			return sprintf( __( 'Gravity Forms has no single %1$s for a %2$s field. What it offers for one is in its form editor.', 'site-switchboard' ), $key, $type );
		}
		return null;
	}

	public function add_field( array $field, string $after ): string {
		$id  = $this->next_id();
		$own = self::OWN_TYPES[ $field['type'] ];
		$new = array(
			'type'         => $own,
			'id'           => $id,
			'formId'       => (int) ( $this->form['display_meta']['id'] ?? 0 ),
			'label'        => $field['label'],
			'adminLabel'   => '',
			'isRequired'   => false,
			'size'         => 'large',
			'errorMessage' => '',
			'visibility'   => 'visible',
			'inputs'       => null,
			'description'  => '',
		);
		switch ( $field['type'] ) {
			case 'email':
			case 'website':
			case 'phone':
				$tokens                       = array(
					'email'   => 'email',
					'website' => 'url',
					'phone'   => 'tel',
				);
				$new['autocompleteAttribute'] = $tokens[ $field['type'] ];
				if ( 'phone' === $field['type'] ) {
					$new['phoneFormat'] = 'international';
				}
				break;
			case 'number':
				$new['numberFormat'] = 'decimal_dot';
				break;
			case 'date':
				$new['dateType'] = 'datepicker';
				break;
			case 'name':
				$new['nameFormat'] = 'advanced';
				$new['inputs']     = self::inputs( $id, array( 2 => 'Prefix', 3 => 'First', 4 => 'Middle', 6 => 'Last', 8 => 'Suffix' ), array( 2, 4, 8 ) );
				break;
			case 'address':
				$new['addressType'] = \GF_Fields::get( 'address' )->get_default_address_type( $new['formId'] );
				$new['inputs']      = self::inputs( $id, array( 1 => 'Street Address', 2 => 'Address Line 2', 3 => 'City', 4 => 'State / Province', 5 => 'ZIP / Postal Code', 6 => 'Country' ), array() );
				break;
			case 'consent':
				$new['inputType']      = 'consent';
				$new['labelPlacement'] = 'hidden_label';
				$new['checkboxLabel']  = $field['label'];
				$new['inputs']         = self::inputs( $id, array( 1 => 'Consent', 2 => 'Text', 3 => 'Description' ), array( 2, 3 ) );
				$new['choices']        = array(
					array(
						'text'       => 'Checked',
						'value'      => '1',
						'isSelected' => false,
						'price'      => '',
					),
				);
				break;
		}
		$fields = array_values( (array) ( $this->form['display_meta']['fields'] ?? array() ) );
		$at     = '' === $after ? count( $fields ) : $this->index( $after ) + 1;
		array_splice( $fields, $at, 0, array( $this->with( $new, $field ) ) );
		$this->form['display_meta']['fields']      = $fields;
		$this->form['display_meta']['nextFieldId'] = $id + 1;
		return (string) $id;
	}

	/**
	 * @param array<int,string> $labels
	 * @param array<int,int>    $hidden
	 * @return array<int,array<string,mixed>>
	 */
	private static function inputs( int $id, array $labels, array $hidden ): array {
		$out = array();
		foreach ( $labels as $part => $label ) {
			$input = array(
				'id'    => $id . '.' . $part,
				'label' => $label,
				'name'  => '',
			);
			if ( in_array( $part, $hidden, true ) ) {
				$input['isHidden'] = true;
			}
			$out[] = $input;
		}
		return $out;
	}

	/**
	 * Higher than every ID the form has or has answers for, as an answer to a
	 * removed field would show as one to the new field.
	 */
	private function next_id(): int {
		global $wpdb;
		$form = (int) ( $this->form['display_meta']['id'] ?? 0 );
		$last = max( 0, (int) ( $this->form['display_meta']['nextFieldId'] ?? 1 ) - 1, self::highest( (array) ( $this->form['display_meta']['fields'] ?? array() ) ) );
		if ( $form > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$last = max( $last, (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(CAST(meta_key AS UNSIGNED)) FROM %i WHERE form_id = %d AND meta_key REGEXP '^[0-9]{1,9}([.][0-9]+)?$'", \GFFormsModel::get_entry_meta_table_name(), $form ) ) );
		}
		return $last + 1;
	}

	/**
	 * @param array<int,array<string,mixed>> $fields
	 */
	private static function highest( array $fields ): int {
		$ids = array( 0 );
		foreach ( $fields as $field ) {
			$ids[] = (int) ( $field['id'] ?? 0 );
			$ids[] = self::highest( is_array( $field['fields'] ?? null ) ? $field['fields'] : array() );
		}
		return max( $ids );
	}

	/**
	 * The place of a field, or -1 for AT_START.
	 */
	private function index( string $id ): int {
		foreach ( $this->fields() as $index => $field ) {
			if ( $field['id'] === $id ) {
				return $index;
			}
		}
		return -1;
	}

	/**
	 * @param array<string,mixed> $stored
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	private function with( array $stored, array $values ): array {
		if ( isset( $values['label'] ) ) {
			if ( 'consent' === $stored['type'] && ( $stored['checkboxLabel'] ?? '' ) === ( $stored['label'] ?? '' ) ) {
				$stored['checkboxLabel'] = $values['label'];
			}
			$stored['label'] = $values['label'];
		}
		if ( isset( $values['required'] ) ) {
			$stored['isRequired'] = $values['required'];
		}
		if ( isset( $values['help'] ) ) {
			$stored['description'] = $values['help'];
		}
		if ( isset( $values['placeholder'] ) ) {
			if ( ! empty( $stored['inputs'] ) ) {
				FormsText::refuse( 'not_supported', __( 'This field has several inputs, each with its own placeholder. They can be changed in the form editor of Gravity Forms.', 'site-switchboard' ) );
			}
			$stored['placeholder'] = $values['placeholder'];
		}
		if ( isset( $values['choices'] ) ) {
			$stored = self::with_choices( $stored, $values['choices'] );
		}
		return $stored;
	}

	/**
	 * A choice that stays keeps all its settings, its value and price among them.
	 *
	 * @param array<string,mixed> $stored
	 * @param array<int,string>   $texts
	 * @return array<string,mixed>
	 */
	private static function with_choices( array $stored, array $texts ): array {
		$old    = is_array( $stored['choices'] ?? null ) ? array_values( $stored['choices'] ) : array();
		$inputs = is_array( $stored['inputs'] ?? null ) ? array_values( $stored['inputs'] ) : array();
		if ( array_filter( array_column( $old, 'key' ) ) ) {
			FormsText::refuse( 'not_supported', __( 'The choices of this field are tied to its stored answers in a way this tool can\'t keep up. They can be changed in the form editor of Gravity Forms.', 'site-switchboard' ) );
		}
		$places = array_flip( array_reverse( array_map( 'strval', array_column( $old, 'text' ) ), true ) );
		$made   = array();
		$parts  = array();
		$part   = 0;
		foreach ( $texts as $text ) {
			$place  = $places[ $text ] ?? null;
			$made[] = null === $place ? array(
				'text'       => $text,
				'value'      => $text,
				'isSelected' => false,
				'price'      => '',
			) : $old[ $place ];
			// Gravity Forms numbers checkboxes by their place, without the tens.
			$part   += 9 === $part % 10 ? 2 : 1;
			$parts[] = array(
				'id'    => $stored['id'] . '.' . $part,
				'label' => $text,
			) + ( null === $place ? array() : (array) ( $inputs[ $place ] ?? array() ) ) + array( 'name' => '' );
		}
		$stored['choices'] = $made;
		if ( 'checkbox' === $stored['type'] ) {
			$stored['inputs'] = $parts;
		}
		return $stored;
	}

	public function change_field( string $id, array $field ): void {
		$index = $this->index( $id );
		$this->form['display_meta']['fields'][ $index ] = $this->with( $this->form['display_meta']['fields'][ $index ], $field );
	}

	public function remove_field( string $id ): void {
		array_splice( $this->form['display_meta']['fields'], $this->index( $id ), 1 );
	}

	public function move_field( string $id, string $after ): void {
		$field = array_splice( $this->form['display_meta']['fields'], $this->index( $id ), 1 );
		array_splice( $this->form['display_meta']['fields'], $this->index( $after ) + 1, 0, $field );
	}

	public function uses( string $id ): array {
		$out  = array();
		$note = static function ( string $place, $node, bool $routes = false, array $addresses = array() ) use ( &$out, $id ): void {
			if ( self::mentions( $node, $id ) ) {
				$out[] = array(
					'place'     => $place,
					'routes'    => $routes,
					'addresses' => $addresses,
				);
			}
		};
		$meta = $this->form['display_meta'];
		foreach ( (array) ( $meta['fields'] ?? array() ) as $field ) {
			if ( (string) ( $field['id'] ?? '' ) !== $id ) {
				/* translators: %s: field label */
				$note( sprintf( __( 'the field "%s"', 'site-switchboard' ), (string) ( $field['label'] ?? '' ) ), $field );
			}
		}
		$parts = array(
			/* translators: %s: name of a notification */
			'notifications' => __( 'the notification "%s"', 'site-switchboard' ),
			/* translators: %s: name of a confirmation */
			'confirmations' => __( 'the confirmation "%s"', 'site-switchboard' ),
		);
		foreach ( $parts as $part => $name ) {
			$texts = array_flip( array( 'name', 'subject', 'message' ) );
			foreach ( (array) $this->form[ $part ] as $item ) {
				$place = sprintf( $name, (string) ( $item['name'] ?? '' ) );
				$note( $place, array_intersect_key( $item, $texts ) );
				$addresses = 'notifications' === $part ? $this->addresses( $item, $id ) : array();
				$note( $place, array_diff_key( $item, $texts ), true, $addresses );
				if ( self::goes_to( $item, $id ) ) {
					$note( $place, array( 'fieldId' => $id ), true, $addresses );
				}
			}
		}
		$note( __( 'the settings of the form', 'site-switchboard' ), array_diff_key( $meta, array_flip( array( 'fields', 'nextFieldId' ) ) ) );
		$feeds = empty( $meta['id'] ) ? array() : \GFAPI::get_feeds( null, (int) $meta['id'], null, null );
		foreach ( is_array( $feeds ) ? $feeds : array() as $feed ) {
			/* translators: %s: add-on name */
			$note( sprintf( __( 'a feed of the add-on %s', 'site-switchboard' ), (string) ( $feed['addon_slug'] ?? '' ) ), $feed['meta'] ?? array() );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $mail
	 */
	private static function goes_to( array $mail, string $id ): bool {
		return 'field' === ( $mail['toType'] ?? '' ) && (string) ( $mail['to'] ?? '' ) === $id;
	}

	/**
	 * Who a notification goes to for each choice of a field, by the text of the choice.
	 *
	 * @param array<string,mixed> $mail
	 * @return array<int|string,array<int,string>>
	 */
	private function addresses( array $mail, string $id ): array {
		$rules = array();
		foreach ( 'routing' === ( $mail['toType'] ?? '' ) ? (array) ( $mail['routing'] ?? array() ) : array() as $rule ) {
			$rules[] = array( $rule, (string) ( $rule['email'] ?? '' ) );
		}
		foreach ( (array) ( $mail['conditionalLogic']['rules'] ?? array() ) as $rule ) {
			$rules[] = array( $rule, current( FormsGravity::notifications( array( 'notifications' => array( $mail ) ) ) )['to'] );
		}
		$is_answer = self::goes_to( $mail, $id ) || self::mentions( array_intersect_key( $mail, array_flip( array( 'to', 'cc', 'bcc', 'replyTo' ) ) ), $id );
		$choices   = $this->form['display_meta']['fields'][ $this->index( $id ) ]['choices'] ?? array();
		$out       = array();
		foreach ( is_array( $choices ) ? $choices : array() as $choice ) {
			$text  = (string) ( $choice['text'] ?? '' );
			$value = (string) ( $choice['value'] ?? $text );
			$found = $is_answer ? array( $value ) : array();
			foreach ( $rules as list( $rule, $address ) ) {
				// Only these two compare with the whole value.
				$is_other = in_array( $rule['operator'] ?? 'is', array( 'is', 'isnot' ), true ) && (string) ( $rule['value'] ?? '' ) !== $value;
				if ( (string) ( $rule['fieldId'] ?? '' ) === $id && ! $is_other ) {
					$found[] = $address;
				}
			}
			if ( $found ) {
				$out[ $text ] = array_values( array_unique( $found ) );
			}
		}
		return $out;
	}

	/**
	 * Whether anything in there names the field: a tag, or its ID in a setting about a field.
	 *
	 * @param mixed $node
	 */
	private static function mentions( $node, string $id, bool $about_field = false ): bool {
		if ( is_array( $node ) ) {
			foreach ( $node as $key => $item ) {
				// Below "fields" are whole fields, whose own settings are looked at one by one.
				if ( self::mentions( $item, $id, 'fields' !== $key && ( $about_field || 1 === preg_match( '/field/i', (string) $key ) ) ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! is_scalar( $node ) || is_bool( $node ) ) {
			return false;
		}
		$id = preg_quote( $id, '/' );
		return ( $about_field && 1 === preg_match( '/^' . $id . '(?:\.\d+)?$/D', (string) $node ) ) || 1 === preg_match( '/\{[^{]*?:' . $id . '(?:\.\w+)?(?::[^}]*)?\}/', (string) $node );
	}

	public function notifications(): array {
		return FormsGravity::notifications( $this->form );
	}

	public function set_notification( string $id, array $values ): void {
		$key  = $this->key( 'notifications', $id );
		$mail = $this->form['notifications'][ $key ];
		foreach ( array(
			'name'     => 'name',
			'active'   => 'isActive',
			'subject'  => 'subject',
			'message'  => 'message',
			'reply_to' => 'replyTo',
		) as $name => $own ) {
			if ( isset( $values[ $name ] ) ) {
				$mail[ $own ] = $values[ $name ];
			}
		}
		$type = $mail['toType'] ?? 'email';
		if ( isset( $values['to'] ) ) {
			$type = 'email';
			$to   = $values['to'];
			if ( 1 === count( $to ) && 1 === preg_match( '/:(\d+)\}$/D', $to[0], $field ) ) {
				$type = 'field';
				$to   = array( $field[1] );
			}
			$mail['toType'] = $type;
			$mail['to']     = implode( ',', $to );
			// Older notifications keep the field here, and Gravity Forms looks here first.
			if ( isset( $mail['toField'] ) ) {
				$mail['toField'] = 'field' === $type ? $to[0] : '';
			}
		}
		if ( isset( $values['add_to'] ) ) {
			if ( 'email' !== $type ) {
				FormsText::refuse( 'not_supported', __( 'This notification goes to the answer to a field or by rules, so a recipient can\'t be added. Give the whole list in to, which replaces that, or change it in the form editor of Gravity Forms.', 'site-switchboard' ) );
			}
			$now        = array_filter( array_map( 'trim', explode( ',', (string) ( $mail['to'] ?? '' ) ) ), 'strlen' );
			$mail['to'] = implode( ',', array_unique( array_merge( $now, $values['add_to'] ) ) );
		}
		$this->form['notifications'][ $key ] = $mail;
	}

	public function confirmations(): array {
		return FormsGravity::confirmations( $this->form );
	}

	public function set_confirmation( string $id, string $type, $value ): void {
		$key    = $this->key( 'confirmations', $id );
		$ending = $this->form['confirmations'][ $key ];
		$names  = array(
			'message'  => 'message',
			'page'     => 'pageId',
			'redirect' => 'url',
		);

		$ending['type']            = $type;
		$ending[ $names[ $type ] ] = $value;
		// It can carry answers to the address, and the owner chose it for another one.
		if ( 'message' !== $type && ! empty( $ending['queryString'] ) ) {
			$ending['queryString'] = '';
		}
		$this->form['confirmations'][ $key ] = $ending;
	}

	/**
	 * @return int|string
	 */
	private function key( string $part, string $id ) {
		foreach ( $this->form[ $part ] as $key => $item ) {
			if ( (string) ( $item['id'] ?? $key ) === $id ) {
				return $key;
			}
		}
		return $id;
	}

	public function routes(): array {
		$without = static function ( array $keys ): callable {
			return static function ( $item ) use ( $keys ): array {
				return array_diff_key( (array) $item, array_flip( $keys ) );
			};
		};
		return array(
			array_map( $without( array( 'name', 'subject', 'message' ) ), (array) $this->form['notifications'] ),
			array_map( $without( array( 'name', 'message' ) ), (array) $this->form['confirmations'] ),
		);
	}

	public function tag( string $name, string $field = '' ): string {
		if ( 'field' === $name ) {
			$labels = array_column( $this->fields(), 'label', 'id' );
			$label  = trim( str_replace( array( '{', '}', ':', '[', ']' ), '', FormsText::decoded( wp_strip_all_tags( $labels[ $field ] ) ) ) );
			// With one of these in front, Gravity Forms would read a tag for something else.
			$other = array( 'user', 'entry', 'custom_field', 'embed_post', 'embed_url', 'referer' );
			return '{' . ( in_array( strtolower( $label ), $other, true ) ? '' : $label ) . ':' . $field . '}';
		}
		return 'date' === $name ? '{date_mdy}' : '{' . $name . '}';
	}

	public function tag_mark(): string {
		return '{';
	}

	public function own_tags(): array {
		$tags = array( $this->tag( 'all_fields' ), $this->tag( 'date' ) );
		foreach ( $this->fields() as $field ) {
			if ( ! in_array( $field['own_type'], self::SECRET, true ) ) {
				$tags[] = $this->tag( 'field', $field['id'] );
			}
		}
		return $tags;
	}
}
