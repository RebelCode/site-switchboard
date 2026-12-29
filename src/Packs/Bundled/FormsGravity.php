<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Auth\RoleCeiling;

defined( 'ABSPATH' ) || exit;

final class FormsGravity implements FormsSource {

	private const DISPLAY_ONLY = array( 'html', 'section', 'page', 'captcha' );

	public function label(): string {
		return 'Gravity Forms';
	}

	public function active(): bool {
		return class_exists( 'GFAPI' ) && class_exists( 'GFCommon' ) && class_exists( 'GFFormsModel' );
	}

	public function allows( string $what, int $form_id = 0 ): bool {
		$caps = array(
			self::READ_FORMS   => array( 'gravityforms_edit_forms', 'gravityforms_view_entries' ),
			self::READ_FORM    => array( 'gravityforms_edit_forms' ),
			self::READ_ENTRIES => array( 'gravityforms_view_entries' ),
		);
		return \GFCommon::current_user_can_any( $caps[ $what ] ) || self::is_administrator_under_ceiling();
	}

	/**
	 * Gravity Forms gives administrators full access while a request runs, so
	 * no role stores it and the role ceiling drops it. Its rule is applied here
	 * instead: with the Members plugin it holds only while no Gravity Forms
	 * capability is given out by hand.
	 */
	public static function is_administrator_under_ceiling(): bool {
		$user = wp_get_current_user();
		if ( 'administrator' !== RoleCeiling::active_role() || RoleCeiling::active_user_id() !== $user->ID ) {
			return false;
		}
		if ( empty( $user->allcaps['administrator'] ) && ! ( is_multisite() && is_super_admin( $user->ID ) ) ) {
			return false;
		}
		return ! \GFForms::has_members_plugin() || ! array_filter( array_intersect_key( $user->allcaps, array_flip( \GFCommon::all_caps() ) ) );
	}

	public function keeps_entries(): bool {
		return true;
	}

	public function forms(): array {
		$out = array();
		foreach ( (array) \GFFormsModel::get_forms( null, 'title' ) as $row ) {
			$out[] = array(
				'id'      => (int) $row->id,
				'title'   => (string) $row->title,
				'active'  => (bool) $row->is_active,
				'changed' => self::changed( $row ),
			);
		}
		return $out;
	}

	/**
	 * @param object $row
	 */
	private static function changed( $row ): string {
		$date = ! empty( $row->date_updated ) ? $row->date_updated : ( $row->date_created ?? '' );
		return (string) $date;
	}

	public function entry_count( int $form_id ): ?int {
		return $this->allows( self::READ_ENTRIES, $form_id ) ? (int) \GFAPI::count_entries( $form_id, array( 'status' => 'active' ) ) : null;
	}

	public function placed_on( int $form_id ): array {
		return array();
	}

	public function form( int $form_id ): ?array {
		$form = \GFAPI::get_form( $form_id );
		if ( ! is_array( $form ) || ! empty( $form['is_trash'] ) ) {
			return null;
		}
		$fields = array();
		$picks  = self::choice_fields( (array) ( $form['fields'] ?? array() ) );
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			$fields[] = self::field_definition( $field, $picks );
		}
		$row = \GFFormsModel::get_form( $form_id );
		return array(
			'title'         => (string) ( $form['title'] ?? '' ),
			'active'        => ! empty( $form['is_active'] ),
			'changed'       => is_object( $row ) ? self::changed( $row ) : '',
			'description'   => (string) ( $form['description'] ?? '' ),
			'submit_text'   => (string) ( $form['button']['text'] ?? '' ),
			'fields'        => $fields,
			'notifications' => self::notifications( $form ),
			'confirmations' => self::confirmations( $form ),
			'raw'           => ( new FormsGravityWriter() )->stored( $form_id ),
		);
	}

	/**
	 * The IDs of the fields whose answers are the form's own choices.
	 *
	 * @param array<int,object> $fields
	 * @return array<int,int>
	 */
	private static function choice_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( 'list' !== $field->get_input_type() && ! empty( $field->choices ) ) {
				$out[] = (int) $field->id;
			}
			$out = array_merge( $out, self::choice_fields( is_array( $field->fields ) ? $field->fields : array() ) );
		}
		return $out;
	}

	/**
	 * @param object         $field
	 * @param array<int,int> $picks
	 * @return array<string,mixed>
	 */
	private static function field_definition( $field, array $picks ): array {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms' own property names.
		$out     = array(
			'id'       => (string) $field->id,
			'type'     => (string) $field->type,
			'label'    => self::label_of( $field ),
			'required' => ! empty( $field->isRequired ),
		);
		if ( $field->get_input_type() !== $field->type ) {
			$out['input'] = (string) $field->get_input_type();
		}
		$choices = array();
		foreach ( is_array( $field->choices ) ? $field->choices : array() as $choice ) {
			$choices[] = (string) ( $choice['text'] ?? '' );
		}
		if ( $choices ) {
			$out['choices'] = $choices;
		}
		$out  += array_filter(
			array(
				'placeholder' => (string) $field->placeholder,
				'help'        => (string) $field->description,
			),
			'strlen'
		);
		$logic = $field->conditionalLogic;
		if ( is_array( $logic ) && ! empty( $logic['rules'] ) ) {
			$rules = array();
			foreach ( $logic['rules'] as $rule ) {
				$id      = $rule['fieldId'] ?? '';
				$rules[] = sprintf( 'field %s %s %s', $id, $rule['operator'] ?? 'is', Forms::rule_value( $rule['value'] ?? '', in_array( (int) $id, $picks, true ) ) );
			}
			$out['conditions'] = sprintf( '%s when %s of: %s', $logic['actionType'] ?? 'show', $logic['logicType'] ?? 'all', implode( '; ', $rules ) );
		}
		if ( 'repeater' === $field->get_input_type() && is_array( $field->fields ) ) {
			foreach ( $field->fields as $part ) {
				$out['fields'][] = self::field_definition( $part, $picks );
			}
		}
		// phpcs:enable
		return $out;
	}

	/**
	 * @param object $field
	 */
	private static function label_of( $field ): string {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms' own property name.
		foreach ( array( $field->label, $field->adminLabel ) as $label ) {
			if ( '' !== trim( (string) $label ) ) {
				return (string) $label;
			}
		}
		return 'Field ' . $field->id;
	}

	/**
	 * @param array<string,mixed> $form
	 * @return array<int,array<string,mixed>>
	 */
	public static function notifications( array $form ): array {
		$out = array();
		foreach ( (array) ( $form['notifications'] ?? array() ) as $key => $notification ) {
			$to   = (string) ( $notification['to'] ?? '' );
			$type = (string) ( $notification['toType'] ?? 'email' );
			if ( 'field' === $type ) {
				$to = 'the address entered in field ' . $to;
			} elseif ( 'routing' === $type ) {
				$to = implode( ', ', array_map( 'strval', array_column( (array) ( $notification['routing'] ?? array() ), 'email' ) ) );
			}
			$out[] = array(
				'id'       => (string) ( $notification['id'] ?? $key ),
				'name'     => (string) ( $notification['name'] ?? '' ),
				'active'   => (bool) ( $notification['isActive'] ?? true ),
				'to'       => $to,
				'cc'       => (string) ( $notification['cc'] ?? '' ),
				'bcc'      => (string) ( $notification['bcc'] ?? '' ),
				'reply_to' => (string) ( $notification['replyTo'] ?? '' ),
				'subject'  => (string) ( $notification['subject'] ?? '' ),
				'message'  => (string) ( $notification['message'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $form
	 * @return array<int,array<string,mixed>>
	 */
	public static function confirmations( array $form ): array {
		$out = array();
		foreach ( (array) ( $form['confirmations'] ?? array() ) as $key => $confirmation ) {
			$out[] = array(
				'id'      => (string) ( $confirmation['id'] ?? $key ),
				'name'    => (string) ( $confirmation['name'] ?? '' ),
				'active'  => (bool) ( $confirmation['isActive'] ?? true ),
				'type'    => (string) ( $confirmation['type'] ?? 'message' ),
				'message' => (string) ( $confirmation['message'] ?? '' ),
				'page_id' => (int) ( $confirmation['pageId'] ?? 0 ),
				'url'     => (string) ( $confirmation['url'] ?? '' ),
				'query'   => (string) ( $confirmation['queryString'] ?? '' ),
			);
		}
		return $out;
	}

	public function needs_scan( array $filters ): bool {
		return false;
	}

	public function keeps( array $entry, array $filters ): bool {
		return true;
	}

	public function entries( int $form_id, array $filters, int $offset, int $limit ): array {
		$criteria = array( 'status' => 'active' );
		switch ( $filters['status'] ) {
			case 'spam':
			case 'trash':
				$criteria['status'] = $filters['status'];
				break;
			case 'unread':
				$criteria['field_filters'] = array(
					array(
						'key'   => 'is_read',
						'value' => 0,
					),
				);
				break;
			case 'starred':
				$criteria['field_filters'] = array(
					array(
						'key'   => 'is_starred',
						'value' => 1,
					),
				);
				break;
		}
		// Gravity Forms reads these as days in the site's time zone.
		if ( '' !== $filters['from'] ) {
			$criteria['start_date'] = $filters['from'];
		}
		if ( '' !== $filters['to'] ) {
			$criteria['end_date'] = $filters['to'];
		}
		$total   = 0;
		$entries = \GFAPI::get_entries(
			$form_id,
			$criteria,
			array(
				'key'        => 'id',
				'direction'  => 'DESC',
				'is_numeric' => true,
			),
			array(
				'offset'    => $offset,
				'page_size' => $limit,
			),
			$total
		);
		if ( ! is_array( $entries ) ) {
			return array( array(), 0 );
		}
		$form = (array) \GFAPI::get_form( $form_id );
		$out  = array();
		foreach ( $entries as $entry ) {
			$out[] = self::row( (array) $entry, $form );
		}
		return array( $out, (int) $total );
	}

	public function entry( int $entry_id ): ?array {
		$entry = \GFAPI::get_entry( $entry_id );
		if ( ! is_array( $entry ) ) {
			return null;
		}
		$form = \GFAPI::get_form( (int) $entry['form_id'] );
		return is_array( $form ) && empty( $form['is_trash'] ) ? self::row( $entry, $form ) : null;
	}

	/**
	 * @param array<int|string,mixed> $entry
	 * @param array<string,mixed>     $form
	 * @return array<string,mixed>
	 */
	private static function row( array $entry, array $form ): array {
		return array(
			'id'         => (int) $entry['id'],
			'form_id'    => (int) $entry['form_id'],
			'date'       => (string) ( $entry['date_created'] ?? '' ),
			'status'     => (string) ( $entry['status'] ?? 'active' ),
			'read'       => ! empty( $entry['is_read'] ),
			'starred'    => ! empty( $entry['is_starred'] ),
			'ip'         => (string) ( $entry['ip'] ?? '' ),
			'user_agent' => (string) ( $entry['user_agent'] ?? '' ),
			'source_url' => (string) ( $entry['source_url'] ?? '' ),
			'fields'     => self::values( (array) ( $form['fields'] ?? array() ), $entry ),
		);
	}

	/**
	 * @param array<int,object>       $fields
	 * @param array<int|string,mixed> $entry
	 * @return array<int,array<string,mixed>>
	 */
	private static function values( array $fields, array $entry ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$type  = (string) $field->type;
			$input = (string) $field->get_input_type();
			if ( in_array( $type, self::DISPLAY_ONLY, true ) || in_array( $input, self::DISPLAY_ONLY, true ) ) {
				continue;
			}
			$value = self::value( $field, $entry );
			$row   = array(
				'id'      => (string) $field->id,
				'label'   => self::label_of( $field ),
				'type'    => $type,
				'input'   => $input,
				'value'   => $value,
				'own'     => self::own_values( $field, $input ),
				'default' => self::default_of( $field ),
				'names'   => self::names_of( $field ),
				'secret'  => ! empty( $field->enablePasswordInput ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms' own property name.
			);
			if ( 'repeater' === $input ) {
				$row['rows'] = $value;
			} elseif ( 'list' === $input && array_filter( $value, 'is_array' ) ) {
				// Rows with columns stay in old entries after the columns are turned off.
				$row['rows'] = self::rows( $row );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * What a choice field stores when a visitor picks from the form's own list.
	 *
	 * @param object $field
	 * @return array<int,string>
	 */
	private static function own_values( $field, string $input ): array {
		if ( 'consent' === $input ) {
			return array( 'Agreed' );
		}
		$out = array();
		// A list field keeps its columns where other fields keep their choices.
		foreach ( 'list' !== $input && is_array( $field->choices ) ? $field->choices : array() as $choice ) {
			foreach ( array( $choice['value'] ?? '', $choice['text'] ?? '' ) as $value ) {
				if ( '' !== (string) $value ) {
					$out[] = (string) $value;
					$out[] = $value . '|' . ( $choice['price'] ?? '' );
					// How a category is stored.
					$out[] = $value . ':' . ( $choice['value'] ?? '' );
				}
			}
		}
		return $out;
	}

	/**
	 * @param object $field
	 */
	private static function default_of( $field ): string {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms' own property name.
		$defaults = array( $field->defaultValue );
		foreach ( is_array( $field->inputs ) ? $field->inputs : array() as $input ) {
			$defaults[] = $input['defaultValue'] ?? '';
		}
		return implode( ' ', array_filter( $defaults, 'is_string' ) );
	}

	/**
	 * The names a field goes by besides its label.
	 *
	 * @param object $field
	 * @return array<int,string>
	 */
	private static function names_of( $field ): array {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms' own property names.
		$names = array( $field->adminLabel, $field->inputName, $field->autocompleteAttribute );
		// phpcs:enable
		foreach ( is_array( $field->inputs ) ? $field->inputs : array() as $input ) {
			$names[] = $input['name'] ?? '';
			$names[] = $input['autocompleteAttribute'] ?? '';
		}
		return array_values( array_filter( array_map( 'strval', $names ), 'strlen' ) );
	}

	/**
	 * A list with columns, as rows of one labelled value per column.
	 *
	 * @param array<string,mixed> $field
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private static function rows( array $field ): array {
		$rows = array();
		foreach ( $field['value'] as $row ) {
			$cells = array();
			foreach ( (array) $row as $column => $value ) {
				$cells[] = array(
					'id'    => $field['id'] . '.' . ( count( $cells ) + 1 ),
					'label' => is_string( $column ) ? $column : $field['label'],
					'type'  => 'text',
					'value' => $value,
				);
			}
			$rows[] = $cells;
		}
		return $rows;
	}

	/**
	 * @param object                  $field
	 * @param array<int|string,mixed> $entry
	 * @return mixed
	 */
	private static function value( $field, array $entry ) {
		$id     = (string) $field->id;
		$type   = (string) $field->get_input_type();
		$stored = $entry[ $id ] ?? '';

		if ( 'repeater' === $type ) {
			$rows = array();
			foreach ( is_array( $stored ) ? $stored : array() as $row ) {
				$rows[] = self::values( (array) $field->fields, (array) $row );
			}
			return $rows;
		}
		if ( 'fileupload' === $type || 'post_image' === $type ) {
			$files = is_string( $stored ) ? json_decode( $stored, true ) : null;
			$files = array_filter( is_array( $files ) ? $files : array( $stored ) );
			// A post image keeps its captions after the address.
			return array_values(
				array_map(
					static function ( $file ) {
						return explode( '|:|', (string) $file )[0];
					},
					$files
				)
			);
		}
		if ( 'multiselect' === $type ) {
			$chosen = is_string( $stored ) ? json_decode( $stored, true ) : null;
			return is_array( $chosen ) ? $chosen : array_filter( explode( ',', (string) $stored ), 'strlen' );
		}
		if ( 'list' === $type ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Gravity Forms stores a list field serialized; objects are refused.
			$list = is_string( $stored ) && is_serialized( $stored ) ? unserialize( $stored, array( 'allowed_classes' => false ) ) : $stored;
			return array_values( array_filter( (array) $list ) );
		}

		$inputs = $field->get_entry_inputs();
		if ( ! is_array( $inputs ) ) {
			return $stored;
		}
		$parts = array();
		foreach ( $inputs as $input ) {
			$value = (string) ( $entry[ (string) $input['id'] ] ?? '' );
			if ( '' !== $value ) {
				$suffix           = substr( (string) strrchr( (string) $input['id'], '.' ), 1 );
				$parts[ $suffix ] = $value;
			}
		}
		if ( 'address' === $type ) {
			$names   = array( '1' => 'street', '2' => 'street2', '3' => 'city', '4' => 'state', '5' => 'zip', '6' => 'country' );
			$address = array();
			foreach ( $parts as $suffix => $value ) {
				$address[ $names[ $suffix ] ?? $suffix ] = $value;
			}
			return $address;
		}
		if ( 'consent' === $type ) {
			return empty( $parts['1'] ) ? '' : 'Agreed';
		}
		if ( 'name' === $type ) {
			return implode( ' ', $parts );
		}
		return array_values( $parts );
	}
}
