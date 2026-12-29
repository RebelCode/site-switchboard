<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

defined( 'ABSPATH' ) || exit;

/**
 * WPForms. Only the paid version keeps entries, and its store is used through
 * the calls the free version makes to it: get() and get_entries().
 */
final class FormsWPForms implements FormsSource {

	private const NOT_FIELDS = array( 'html', 'content', 'divider', 'pagebreak', 'entry-preview', 'internal-information', 'captcha', 'recaptcha' );

	public function label(): string {
		return 'WPForms';
	}

	public function active(): bool {
		return function_exists( 'wpforms' ) && function_exists( 'wpforms_current_user_can' ) && is_object( wpforms()->obj( 'form' ) );
	}

	public function allows( string $what, int $form_id = 0 ): bool {
		$caps = array(
			self::READ_FORMS   => array( 'view_forms', 'view_forms' ),
			self::READ_FORM    => array( 'view_forms', 'view_form_single' ),
			self::READ_ENTRIES => array( 'view_entries', 'view_entries_form_single' ),
		);
		return wpforms_current_user_can( $caps[ $what ][ $form_id > 0 ? 1 : 0 ], $form_id );
	}

	/**
	 * @return object|null
	 */
	private static function store() {
		$store = function_exists( 'wpforms' ) ? wpforms()->obj( 'entry' ) : null;
		return is_object( $store ) && method_exists( $store, 'get_entries' ) && method_exists( $store, 'get' ) ? $store : null;
	}

	public function keeps_entries(): bool {
		return null !== self::store();
	}

	public function forms(): array {
		$posts = wpforms()->obj( 'form' )->get( '', array( 'post_status' => array( 'publish', 'draft', 'pending', 'private' ) ) );
		$out   = array();
		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			if ( ! $this->allows( self::READ_FORM, (int) $post->ID ) ) {
				continue;
			}
			$out[] = array(
				'id'      => (int) $post->ID,
				'title'   => (string) $post->post_title,
				'active'  => 'publish' === $post->post_status,
				'changed' => (string) $post->post_modified_gmt,
			);
		}
		return $out;
	}

	public function entry_count( int $form_id ): ?int {
		$store = self::store();
		return $store && $this->allows( self::READ_ENTRIES, $form_id ) ? (int) $store->get_entries( array( 'form_id' => $form_id ), true ) : null;
	}

	public function placed_on( int $form_id ): array {
		$places = get_post_meta( $form_id, 'wpforms_form_locations', true );
		$ids    = array_column( is_array( $places ) ? $places : array(), 'id' );
		return array_values( array_unique( array_filter( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) ) ) );
	}

	/**
	 * @return \WP_Post|null
	 */
	private static function post( int $form_id ) {
		$post = get_post( $form_id );
		return $post && 'wpforms' === $post->post_type && 'trash' !== $post->post_status ? $post : null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function data( \WP_Post $post ): array {
		$data = wpforms_decode( $post->post_content );
		return is_array( $data ) ? $data : array();
	}

	public function form( int $form_id ): ?array {
		$post = self::post( $form_id );
		if ( ! $post ) {
			return null;
		}
		$data   = self::data( $post );
		$fields = array();
		foreach ( (array) ( $data['fields'] ?? array() ) as $field ) {
			$fields[] = self::field_definition( (array) $field, $data['fields'] );
		}
		return array(
			'title'         => (string) $post->post_title,
			'active'        => 'publish' === $post->post_status,
			'changed'       => (string) $post->post_modified_gmt,
			'description'   => (string) ( $data['settings']['form_desc'] ?? '' ),
			'submit_text'   => (string) ( $data['settings']['submit_text'] ?? '' ),
			'fields'        => $fields,
			'notifications' => self::notifications( (array) ( $data['settings'] ?? array() ) ),
			'confirmations' => self::confirmations( (array) ( $data['settings'] ?? array() ) ),
			'raw'           => ( new FormsWPFormsWriter() )->stored( $form_id ),
		);
	}

	/**
	 * @param array<string,mixed> $field
	 */
	private static function label_of( array $field, string $id ): string {
		foreach ( array( $field['label'] ?? '', $field['name'] ?? '' ) as $label ) {
			if ( is_scalar( $label ) && '' !== trim( (string) $label ) ) {
				return (string) $label;
			}
		}
		return 'Field ' . $id;
	}

	/**
	 * @param array<string,mixed>     $field
	 * @param array<int|string,mixed> $others The form's fields.
	 * @return array<string,mixed>
	 */
	private static function field_definition( array $field, array $others ): array {
		$id  = (string) ( $field['id'] ?? '' );
		$out = array(
			'id'       => $id,
			'type'     => (string) ( $field['type'] ?? '' ),
			'label'    => self::label_of( $field, $id ),
			'required' => ! empty( $field['required'] ),
		);
		if ( ! empty( $field['choices'] ) && is_array( $field['choices'] ) ) {
			$out['choices'] = array();
			foreach ( $field['choices'] as $choice ) {
				$out['choices'][] = (string) ( $choice['label'] ?? '' );
			}
		}
		$out += array_filter(
			array(
				'placeholder' => self::text( $field['placeholder'] ?? '' ),
				'help'        => self::text( $field['description'] ?? '' ),
			),
			'strlen'
		);
		if ( ! empty( $field['conditional_logic'] ) && ! empty( $field['conditionals'] ) ) {
			$groups = array();
			foreach ( (array) $field['conditionals'] as $group ) {
				$rules = array();
				foreach ( (array) $group as $rule ) {
					$about   = $rule['field'] ?? '';
					$rules[] = sprintf( 'field %s %s %s', $about, $rule['operator'] ?? '==', Forms::rule_value( $rule['value'] ?? '', ! empty( $others[ explode( '_', (string) $about )[0] ]['choices'] ) ) );
				}
				$groups[] = implode( ' and ', $rules );
			}
			$out['conditions'] = ( $field['conditional_type'] ?? 'show' ) . ' when ' . implode( ', or ', $groups );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $settings
	 * @return array<int,array<string,mixed>>
	 */
	public static function notifications( array $settings ): array {
		$out = array();
		foreach ( (array) ( $settings['notifications'] ?? array() ) as $key => $notification ) {
			$out[] = array(
				'id'       => (string) $key,
				'name'     => (string) ( $notification['notification_name'] ?? 'Default notification' ),
				'active'   => ! empty( $settings['notification_enable'] ) && ( ! isset( $notification['enable'] ) || ! empty( $notification['enable'] ) ),
				'to'       => (string) ( $notification['email'] ?? '' ),
				'cc'       => (string) ( $notification['carboncopy'] ?? '' ),
				'bcc'      => '',
				'reply_to' => (string) ( $notification['replyto'] ?? '' ),
				'subject'  => (string) ( $notification['subject'] ?? '' ),
				'message'  => (string) ( $notification['message'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $settings
	 * @return array<int,array<string,mixed>>
	 */
	public static function confirmations( array $settings ): array {
		$out = array();
		foreach ( (array) ( $settings['confirmations'] ?? array() ) as $key => $confirmation ) {
			$out[] = array(
				'id'      => (string) $key,
				'name'    => (string) ( $confirmation['name'] ?? '' ),
				'active'  => true,
				'type'    => (string) ( $confirmation['type'] ?? 'message' ),
				'message' => (string) ( $confirmation['message'] ?? '' ),
				'page_id' => (int) ( $confirmation['page'] ?? 0 ),
				'url'     => (string) ( $confirmation['redirect'] ?? '' ),
				'query'   => 'page' === ( $confirmation['type'] ?? '' ) ? (string) ( $confirmation['page_url_parameters'] ?? '' ) : '',
			);
		}
		return $out;
	}

	public function needs_scan( array $filters ): bool {
		return '' !== $filters['from'] || '' !== $filters['to'] || in_array( $filters['status'], array( 'unread', 'starred' ), true );
	}

	public function keeps( array $entry, array $filters ): bool {
		$aside = in_array( $entry['status'], array( 'spam', 'trash' ), true );
		if ( in_array( $filters['status'], array( 'spam', 'trash' ), true ) ? $entry['status'] !== $filters['status'] : $aside ) {
			return false;
		}
		if ( ( 'unread' === $filters['status'] && $entry['read'] ) || ( 'starred' === $filters['status'] && ! $entry['starred'] ) ) {
			return false;
		}
		$day = '' === $entry['date'] ? '' : get_date_from_gmt( $entry['date'], 'Y-m-d' );
		return ( '' === $filters['from'] || $day >= $filters['from'] ) && ( '' === $filters['to'] || $day <= $filters['to'] );
	}

	public function entries( int $form_id, array $filters, int $offset, int $limit ): array {
		$store = self::store();
		$post  = self::post( $form_id );
		if ( ! $store || ! $post ) {
			return array( array(), 0 );
		}
		$args = array( 'form_id' => $form_id );
		if ( in_array( $filters['status'], array( 'spam', 'trash' ), true ) ) {
			$args['status'] = $filters['status'];
		}
		$total = (int) $store->get_entries( $args, true );
		$rows  = $store->get_entries(
			$args + array(
				'number'  => $limit,
				'offset'  => $offset,
				'orderby' => 'entry_id',
				'order'   => 'DESC',
			)
		);
		$data  = self::data( $post );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = self::row( (object) $row, $data );
		}
		return array( $out, $total );
	}

	public function entry( int $entry_id ): ?array {
		$store = self::store();
		// The caller checks the permission against the entry's form.
		$row  = $store ? $store->get( $entry_id, array( 'cap' => false ) ) : null;
		$post = $row ? self::post( (int) $row->form_id ) : null;
		return $post ? self::row( $row, self::data( $post ) ) : null;
	}

	/**
	 * @param object              $row
	 * @param array<string,mixed> $data The form's data.
	 * @return array<string,mixed>
	 */
	private static function row( $row, array $data ): array {
		$stored = wpforms_decode( (string) ( $row->fields ?? '' ) );
		$fields = array();
		foreach ( is_array( $stored ) ? $stored : array() as $id => $field ) {
			// What is not a field as WPForms stores one is passed on as a value of nothing known.
			$field = is_array( $field ) ? $field : array( 'value' => $field );
			$id    = self::text( $field['id'] ?? $id );
			// A repeated field is stored as "7_2": the second copy of field 7.
			$definition = (array) ( $data['fields'][ explode( '_', $id )[0] ] ?? array() );
			$type       = self::text( $field['type'] ?? $definition['type'] ?? '' );
			if ( in_array( $type, self::NOT_FIELDS, true ) ) {
				continue;
			}
			$own = array();
			foreach ( (array) ( $definition['choices'] ?? array() ) as $choice ) {
				$own[] = (string) ( $choice['label'] ?? '' );
				$own[] = (string) ( $choice['value'] ?? '' );
			}
			$name     = self::text( $field['name'] ?? '' );
			$fields[] = array(
				'id'      => $id,
				'label'   => self::label_of( array( 'name' => $name ) + $definition, $id ),
				'names'   => array( $name ),
				'type'    => $type,
				'known'   => array() !== $definition,
				'value'   => self::value( $type, $field ),
				'own'     => $own,
				// Every default the field has, its parts' included.
				'default' => implode( ' ', array_filter( array_intersect_key( $definition, array_flip( preg_grep( '/default(?:_value)?$/', array_keys( $definition ) ) ) ), 'is_string' ) ),
			);
		}
		return array(
			'id'         => (int) $row->entry_id,
			'form_id'    => (int) $row->form_id,
			'date'       => (string) ( $row->date ?? '' ),
			'status'     => (string) ( $row->status ?? '' ),
			'read'       => ! empty( $row->viewed ),
			'starred'    => ! empty( $row->starred ),
			'ip'         => (string) ( $row->ip_address ?? '' ),
			'user_agent' => (string) ( $row->user_agent ?? '' ),
			'source_url' => '',
			'fields'     => $fields,
		);
	}

	/**
	 * @param mixed $value
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param array<string,mixed> $field
	 * @return mixed
	 */
	private static function value( string $type, array $field ) {
		$value = $field['value'] ?? '';
		if ( 'file-upload' === $type || 'camera' === $type || 'signature' === $type ) {
			return array_values( array_filter( is_array( $value ) ? $value : explode( "\n", (string) $value ) ) );
		}
		if ( 'address' === $type ) {
			$address = array();
			foreach ( array( 'address1' => 'street', 'address2' => 'street2', 'city' => 'city', 'state' => 'state', 'postal' => 'zip', 'country' => 'country' ) as $key => $part ) {
				if ( ! empty( $field[ $key ] ) ) {
					$address[ $part ] = $field[ $key ];
				}
			}
			return $address ? $address : $value;
		}
		$several = 'checkbox' === $type || ( 'select' === $type && is_string( $value ) && false !== strpos( $value, "\n" ) );
		return is_string( $value ) && $several ? array_values( array_filter( explode( "\n", $value ), 'strlen' ) ) : $value;
	}
}
