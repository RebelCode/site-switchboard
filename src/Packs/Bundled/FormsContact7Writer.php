<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\RawSave;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Form 7 keeps the fields of a form as tags in a template the owner
 * writes. Only the tag and the label a change is about are touched. Where they
 * can't be told from the markup round them, the change is refused.
 */
final class FormsContact7Writer implements FormsWriter {

	private const OWN_TYPES = array(
		'text'       => 'text',
		'paragraph'  => 'textarea',
		'email'      => 'email',
		'phone'      => 'tel',
		'number'     => 'number',
		'website'    => 'url',
		'date'       => 'date',
		'dropdown'   => 'select',
		'radio'      => 'radio',
		'checkboxes' => 'checkbox',
		'consent'    => 'acceptance',
	);

	private const WITH_PLACEHOLDER = array( 'text', 'paragraph', 'email', 'phone', 'number', 'website', 'date' );

	/** What stored() returns that no add-on brought. */
	private const OWN_PROPERTIES = array( 'title', 'form', 'mail', 'mail_2', 'messages', 'additional_settings' );

	private const VALUES = '/"[^"]*"|\'[^\']*\'/';

	/** @var array<string,mixed> */
	private array $form = array();

	public function label(): string {
		return 'Contact Form 7';
	}

	public function type(): string {
		return 'cf7_form';
	}

	public function can_create(): bool {
		return current_user_can( 'wpcf7_edit_contact_forms' );
	}

	public function can_edit( int $form_id ): bool {
		return $form_id > 0 ? current_user_can( 'wpcf7_edit_contact_form', $form_id ) : current_user_can( 'wpcf7_edit_contact_forms' );
	}

	public function can_trash( int $form_id ): bool {
		return $form_id > 0 ? current_user_can( 'wpcf7_delete_contact_form', $form_id ) : current_user_can( 'wpcf7_delete_contact_forms' );
	}

	public function stored( int $form_id, bool $trashed = false ): ?array {
		$post = get_post( $form_id );
		$form = $post && ( 'trash' === $post->post_status ) === $trashed ? wpcf7_contact_form( $post ) : null;
		if ( ! $form ) {
			return null;
		}
		$out = array( 'title' => $post->post_title );
		// As stored: what the form object returns has been through the filters of other plugins.
		foreach ( array_keys( $form->get_properties() ) as $property ) {
			$out[ $property ] = metadata_exists( 'post', $form_id, '_' . $property ) ? get_post_meta( $form_id, '_' . $property, true ) : null;
		}
		return $out;
	}

	public function save( int $form_id, array $form ): bool {
		$object = wpcf7_contact_form( $form_id );
		if ( ! $object ) {
			return false;
		}
		$properties = array_diff_key( $form, array( 'title' => true ) );
		$object->set_title( $form['title'] );
		$object->set_properties( array_filter( $properties, array( __CLASS__, 'is_set' ) ) );
		if ( ! $object->save() ) {
			return false;
		}
		foreach ( $properties as $property => $value ) {
			$key = '_' . $property;
			if ( null === $value ) {
				// The save writes the defaults of settings the form never had.
				delete_post_meta( $form_id, $key );
			} elseif ( wpcf7_normalize_newline_deep( $value ) !== $value && get_post_meta( $form_id, $key, true ) === wpcf7_normalize_newline_deep( $value ) ) {
				update_post_meta( $form_id, $key, wp_slash( $value ) );
			}
		}
		return true;
	}

	/**
	 * @param mixed $value
	 */
	private static function is_set( $value ): bool {
		return null !== $value;
	}

	public function insert() {
		$object = \WPCF7_ContactForm::get_template( array( 'title' => $this->form['title'] ) );
		$object->set_properties( array_diff_key( $this->form, array( 'title' => true ) ) );
		$id = (int) $object->save();
		return $id > 0 ? $id : new \WP_Error( 'site_switchboard_create_failed', __( 'Contact Form 7 did not save the form.', 'site-switchboard' ), array( 'status' => 500 ) );
	}

	public function trash( int $form_id ): bool {
		if ( ! EMPTY_TRASH_DAYS ) {
			return Journal::refuse( Journal::ERROR_TRASH_OFF );
		}
		return (bool) RawSave::keeping_texts(
			$form_id,
			static function () use ( $form_id ) {
				return wp_trash_post( $form_id );
			}
		);
	}

	public function untrash( int $form_id ): bool {
		// WordPress makes it a draft otherwise.
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		try {
			return (bool) RawSave::keeping_texts(
				$form_id,
				static function () use ( $form_id ) {
					return wp_untrash_post( $form_id );
				}
			);
		} finally {
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
	}

	public function copy( int $form_id ) {
		$id = (int) wpcf7_contact_form( $form_id )->copy()->save();
		return $id > 0 ? $id : new \WP_Error( 'site_switchboard_create_failed', __( 'Contact Form 7 did not save the copy.', 'site-switchboard' ), array( 'status' => 500 ) );
	}

	public function addons( int $form_id ): array {
		return array_keys( array_filter( array_diff_key( (array) $this->stored( $form_id ), array_flip( self::OWN_PROPERTIES ) ) ) );
	}

	public function readable( array $form ): array {
		return $form;
	}

	public function open( array $form ): void {
		$this->form = $form;
	}

	public function open_blank(): void {
		$form       = \WPCF7_ContactForm::get_template()->get_properties();
		$this->form = array(
			'title'  => '',
			'form'   => '[submit "' . __( 'Submit', 'site-switchboard' ) . '"]',
			'mail'   => array(
				'recipient'          => '[_site_admin_email]',
				'additional_headers' => '',
			) + $form['mail'],
			// Its default sends to fields the form may not have.
			'mail_2' => array(
				'recipient'          => '[_site_admin_email]',
				'additional_headers' => '',
				'subject'            => '[_site_title]',
				'body'               => '',
			) + $form['mail_2'],
		) + $form;
	}

	public function form(): array {
		return $this->form;
	}

	public function is_live(): bool {
		return true;
	}

	/**
	 * The tags of the template in order, the way Contact Form 7 finds them.
	 *
	 * @return array<int,array{type:string,name:string,start:int,end:int,text:int,length:int,content:?array{0:int,1:int}}> text and length are where what follows the type stands.
	 */
	private function tags(): array {
		$template = (string) $this->form['form'];
		$manager  = \WPCF7_FormTagsManager::get_instance();
		$known    = $manager->collect_tag_types();
		$out      = array();
		$from     = 0;
		while ( 1 === preg_match( '/\[([a-z][a-z0-9_]*\*?)(?=[\s\]])([^\[\]]*)\]/', $template, $found, PREG_OFFSET_CAPTURE, $from ) ) {
			$start = $found[0][1];
			$end   = $start + strlen( $found[0][0] );
			$from  = $end;
			$type  = $found[1][0];
			if ( ! in_array( $type, $known, true ) || ( $start > 0 && '[' === $template[ $start - 1 ] && ']' === ( $template[ $end ] ?? '' ) ) ) {
				continue;
			}
			$content = null;
			if ( 1 === preg_match( '/\G([^\[]*)\[\/' . preg_quote( $type, '/' ) . '\]/', $template, $close, PREG_OFFSET_CAPTURE, $end ) ) {
				$content = array( $end, strlen( $close[1][0] ) );
				$end    += strlen( $close[0][0] );
				$from    = $end;
			}
			$words = preg_split( '/\s+/', trim( $found[2][0] ) );
			$out[] = array(
				'type'    => $type,
				'name'    => $manager->tag_type_supports( $type, 'name-attr' ) ? $words[0] : '',
				'start'   => $start,
				'end'     => $end,
				'text'    => $found[2][1],
				'length'  => strlen( $found[2][0] ),
				'content' => $content,
			);
		}
		$theirs = array();
		foreach ( $manager->scan( $template ) as $tag ) {
			$theirs[] = array( $tag['type'], $tag['raw_name'] );
		}
		$ours = array();
		foreach ( $out as $tag ) {
			$ours[] = array( $tag['type'], $tag['name'] );
		}
		if ( $ours !== $theirs ) {
			$this->unclear();
		}
		return $out;
	}

	private function unclear(): void {
		FormsText::refuse( 'unclear_template', __( 'The template of this form is written in a way this tool can\'t change safely there. It can be changed in the form editor of Contact Form 7.', 'site-switchboard' ) );
	}

	/**
	 * @return array{type:string,name:string,start:int,end:int,text:int,length:int,content:?array{0:int,1:int}}
	 */
	private function tag_of( string $name ): array {
		$found = array_values( wp_list_filter( $this->tags(), array( 'name' => $name ) ) );
		if ( 1 !== count( $found ) ) {
			$this->unclear();
		}
		return $found[0];
	}

	/**
	 * The field with the element that holds its label, and where that label stands.
	 *
	 * @param array<string,mixed> $tag From tags().
	 * @return array{start:int,end:int,label:?array{0:int,1:int}}
	 */
	private function block( array $tag ): array {
		$template = (string) $this->form['form'];
		$before   = substr( $template, 0, $tag['start'] );
		$block    = array(
			'start' => $tag['start'],
			'end'   => $tag['end'],
			'label' => $tag['content'],
		);
		if ( 1 === preg_match( '~<label\b[^<>]*>((?:(?!</?label\b).)*)$~is', $before, $open, PREG_OFFSET_CAPTURE ) && 1 === preg_match( '~\G(?:(?!</?label\b).)*</label>~is', $template, $close, 0, $tag['end'] ) ) {
			$block['start'] = $open[0][1];
			$block['end']   = $tag['end'] + strlen( $close[0] );
			$block['label'] = $tag['content'] ?? array( $open[1][1], strlen( $open[1][0] ) );
		} elseif ( 1 === preg_match( '~<fieldset\b[^<>]*>\s*<legend\b[^<>]*>((?:(?!</legend>).)*)</legend>\s*$~is', $before, $open, PREG_OFFSET_CAPTURE ) && 1 === preg_match( '~\G\s*</fieldset>~i', $template, $close, 0, $tag['end'] ) ) {
			$block['start'] = $open[0][1];
			$block['end']   = $tag['end'] + strlen( $close[0] );
			$block['label'] = array( $open[1][1], strlen( $open[1][0] ) );
		}
		if ( null !== $block['label'] ) {
			$text = substr( $template, $block['label'][0], $block['label'][1] );
			$lead = strlen( $text ) - strlen( ltrim( $text ) );
			$text = trim( $text );
			if ( '' === $text || false !== strpbrk( $text, '[]' ) ) {
				$block['label'] = null;
			} else {
				$block['label'] = array( $block['label'][0] + $lead, strlen( $text ) );
			}
		}
		return $block;
	}

	/**
	 * A block that holds only the field and its label in plain text, so that nothing else of the owner's goes with it.
	 *
	 * @return array{start:int,end:int,label:?array{0:int,1:int}}
	 */
	private function own_block( string $name ): array {
		$template = (string) $this->form['form'];
		$tag      = $this->tag_of( $name );
		$block    = $this->block( $tag );
		$around   = substr( $template, $block['start'], $tag['start'] - $block['start'] ) . '[]' . substr( $template, $tag['end'], $block['end'] - $tag['end'] );
		$is_plain = 1 === preg_match( '~^(?:<label\b[^<>]*>[^<>\[\]]*\[\]\s*</label>|<fieldset\b[^<>]*>\s*<legend\b[^<>]*>[^<>\[\]]*</legend>\s*\[\]\s*</fieldset>|\[\])$~iD', $around );
		if ( ! $is_plain || ( $tag['content'] && false !== strpbrk( substr( $template, ...$tag['content'] ), '<>' ) ) ) {
			$this->unclear();
		}
		return $block;
	}

	private function replace( int $start, int $length, string $text ): void {
		$this->form['form'] = substr_replace( (string) $this->form['form'], $text, $start, $length );
	}

	public function settings(): array {
		$button = current( wp_list_filter( \WPCF7_FormTagsManager::get_instance()->scan( (string) $this->form['form'] ), array( 'type' => 'submit' ) ) );
		return array(
			'title'       => $this->form['title'],
			'description' => '',
			'submit_text' => $button ? (string) ( $button['values'][0] ?? '' ) : '',
		);
	}

	public function set( string $key, string $value ): void {
		if ( 'description' === $key ) {
			FormsText::refuse( 'not_supported', __( 'A form of Contact Form 7 has no description.', 'site-switchboard' ) );
		}
		if ( 'title' === $key ) {
			$this->form['title'] = $value;
			return;
		}
		$buttons = array_values( wp_list_filter( $this->tags(), array( 'type' => 'submit' ) ) );
		if ( 1 !== count( $buttons ) ) {
			$this->unclear();
		}
		$this->set_values( $buttons[0], array( self::quoted( $value ) ) );
	}

	/**
	 * What stands in the quotes of a tag.
	 *
	 * @param array<string,mixed> $tag
	 * @return array<int,string>
	 */
	private function values( array $tag ): array {
		preg_match_all( self::VALUES, substr( (string) $this->form['form'], $tag['text'], $tag['length'] ), $found );
		return array_map(
			static function ( string $value ): string {
				return substr( $value, 1, -1 );
			},
			$found[0]
		);
	}

	/**
	 * @param array<string,mixed> $tag
	 * @param array<int,string>   $values With their quotes.
	 */
	private function set_values( array $tag, array $values ): void {
		$text = substr( (string) $this->form['form'], $tag['text'], $tag['length'] );
		$new  = implode( ' ', $values );
		if ( 1 === preg_match( '/(?:"[^"]*"|\'[^\']*\')(?:\s*(?:"[^"]*"|\'[^\']*\'))*/', $text, $found, PREG_OFFSET_CAPTURE ) ) {
			$text = substr_replace( $text, $new, $found[0][1], strlen( $found[0][0] ) );
		} else {
			$text = rtrim( $text ) . ' ' . $new;
		}
		$this->replace( $tag['text'], $tag['length'], '' === $new ? rtrim( $text ) : $text );
	}

	private static function quoted( string $text ): string {
		$quote = false === strpos( $text, '"' ) ? '"' : '\'';
		if ( false !== strpbrk( $text, '[]|' ) || ( '\'' === $quote && false !== strpos( $text, '\'' ) ) ) {
			FormsText::refuse( 'bad_text', __( 'Contact Form 7 can\'t hold square brackets, a vertical bar or both kinds of quotes in a choice, a placeholder or the text of a button.', 'site-switchboard' ) );
		}
		return $quote . $text . $quote;
	}

	/**
	 * @param array<string,mixed> $tag
	 * @return array<int,string>
	 */
	private function options( array $tag ): array {
		return preg_split( '/\s+/', trim( (string) preg_replace( self::VALUES, '', substr( (string) $this->form['form'], $tag['text'], $tag['length'] ) ) ) );
	}

	/**
	 * @param array<string,mixed> $tag
	 */
	private function set_option( array $tag, string $option, bool $on ): void {
		$text = substr( (string) $this->form['form'], $tag['text'], $tag['length'] );
		if ( $on ) {
			$at   = strcspn( $text, '"\'' );
			$text = rtrim( substr( $text, 0, $at ) ) . ' ' . $option . ( $at < strlen( $text ) ? ' ' : '' ) . substr( $text, $at );
		} else {
			$text = (string) preg_replace( '/\s+' . $option . '(?=[\s"\']|$)/', '', $text, 1 );
		}
		$this->replace( $tag['text'], $tag['length'], $text );
	}

	public function fields(): array {
		$out = array();
		foreach ( $this->tags() as $tag ) {
			if ( '' === $tag['name'] ) {
				continue;
			}
			$own     = rtrim( $tag['type'], '*' );
			$type    = (string) array_search( $own, self::OWN_TYPES, true );
			$options = $this->options( $tag );
			$values  = $this->values( $tag );
			$label   = $this->block( $tag )['label'];
			$out[]   = array(
				'id'          => $tag['name'],
				'type'        => $type,
				'own_type'    => $own,
				'label'       => null === $label ? $tag['name'] : substr( (string) $this->form['form'], $label[0], $label[1] ),
				'required'    => 'consent' === $type ? ! in_array( 'optional', $options, true ) : ( 'radio' === $type || '*' === substr( $tag['type'], -1 ) ),
				'placeholder' => array_intersect( array( 'placeholder', 'watermark' ), $options ) ? ( $values[0] ?? '' ) : '',
				'help'        => '',
				'choices'     => in_array( $type, self::WITH_CHOICES, true ) ? array_map( array( __CLASS__, 'choice_text' ), $values ) : array(),
			);
		}
		return $out;
	}

	/**
	 * What visitors read of a choice. What is sent can stand behind a bar.
	 */
	private static function choice_text( string $value ): string {
		return trim( explode( '|', $value, 2 )[0] );
	}

	public function lacks( string $type, string $key ): ?string {
		if ( 'type' === $key && 'address' === $type ) {
			return __( 'Contact Form 7 has no address field. Add a text or paragraph field for the address instead.', 'site-switchboard' );
		}
		if ( 'help' === $key ) {
			return __( 'Contact Form 7 has no help text for a field. It can be written into the template in its form editor.', 'site-switchboard' );
		}
		if ( ( 'placeholder' === $key && ! in_array( $type, self::WITH_PLACEHOLDER, true ) && 'name' !== $type ) || ( 'choices' === $key && ! in_array( $type, self::WITH_CHOICES, true ) ) ) {
			/* translators: 1: setting of a field, 2: field type */
			return sprintf( __( 'Contact Form 7 has no %1$s for a %2$s field.', 'site-switchboard' ), $key, $type );
		}
		return null;
	}

	public function add_field( array $field, string $after ): string {
		$type    = $field['type'];
		$name    = $this->new_name( $field['label'] );
		$own     = self::OWN_TYPES[ $type ] ?? 'text';
		$options = array(
			'name'       => ' autocomplete:name',
			'email'      => ' autocomplete:email',
			'phone'      => ' autocomplete:tel',
			'website'    => ' autocomplete:url',
			'radio'      => ' use_label_element',
			'checkboxes' => ' use_label_element',
		);
		if ( false !== strpbrk( $field['label'], '[]' ) ) {
			$this->no_brackets();
		}
		if ( 'consent' === $type ) {
			$block = '[acceptance ' . $name . ( empty( $field['required'] ) ? ' optional' : '' ) . '] ' . $field['label'] . ' [/acceptance]';
		} else {
			$tag = '[' . $own . ( ! empty( $field['required'] ) && 'radio' !== $type ? '*' : '' ) . ' ' . $name . ( $options[ $type ] ?? '' );
			if ( isset( $field['placeholder'] ) ) {
				$tag .= ' placeholder ' . self::quoted( $field['placeholder'] );
			}
			foreach ( $field['choices'] ?? array() as $choice ) {
				$tag .= ' ' . self::quoted( $choice );
			}
			$tag  .= ']';
			$block = in_array( $type, array( 'radio', 'checkboxes' ), true )
				? '<fieldset><legend>' . $field['label'] . "</legend>\n    " . $tag . '</fieldset>'
				: '<label> ' . $field['label'] . "\n    " . $tag . ' </label>';
		}
		$this->put( $block, $after );
		return $name;
	}

	private function no_brackets(): void {
		FormsText::refuse( 'bad_text', __( 'A label can\'t hold square brackets in Contact Form 7, which reads them as a field.', 'site-switchboard' ) );
	}

	/**
	 * Puts a block behind that of a field, or behind the last one.
	 */
	private function put( string $block, string $after ): void {
		$template = (string) $this->form['form'];
		$fields   = array_values( array_filter( array_column( $this->tags(), 'name' ), 'strlen' ) );
		if ( self::AT_START !== $after && $fields ) {
			$end = $this->block( $this->tag_of( '' === $after ? end( $fields ) : $after ) )['end'];
			$this->replace( $end, 0, "\n\n" . $block );
			return;
		}
		$first = $fields ? $this->block( $this->tag_of( $fields[0] ) ) : current( $this->tags() );
		if ( $first ) {
			$this->replace( $first['start'], 0, $block . "\n\n" );
		} else {
			$this->form['form'] = $template . ( '' === $template ? '' : "\n\n" ) . $block;
		}
	}

	private function new_name( string $label ): string {
		$words = trim( substr( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( FormsText::decoded( wp_strip_all_tags( $label ) ) ) ) ), 0, 40 ), '-' );
		$words = 'your-' . (string) preg_replace( '/^your-/', '', '' === $words ? 'field' : $words );
		$taken = array_column( $this->tags(), 'name' );
		$name  = $words;
		// A recipient can name a field that is long gone.
		for ( $i = 2; in_array( $name, $taken, true ) || in_array( true, array_column( $this->uses( $name ), 'routes' ), true ); ++$i ) {
			$name = $words . '-' . $i;
		}
		return $name;
	}

	public function change_field( string $id, array $field ): void {
		$own = rtrim( $this->tag_of( $id )['type'], '*' );
		if ( isset( $field['label'] ) ) {
			$label = $this->own_block( $id )['label'];
			if ( null === $label ) {
				$this->unclear();
			}
			if ( false !== strpbrk( $field['label'], '[]' ) ) {
				$this->no_brackets();
			}
			$this->replace( $label[0], $label[1], $field['label'] );
		}
		if ( isset( $field['required'] ) ) {
			$this->require( $id, $own, $field['required'] );
		}
		if ( isset( $field['placeholder'] ) ) {
			$this->set_placeholder( $id, $field['placeholder'] );
		}
		if ( isset( $field['choices'] ) ) {
			$tag = $this->tag_of( $id );
			$old = array();
			foreach ( $this->values( $tag ) as $value ) {
				$old += array( self::choice_text( $value ) => false === strpos( $value, '"' ) ? '"' . $value . '"' : '\'' . $value . '\'' );
			}
			$values = array();
			foreach ( $field['choices'] as $choice ) {
				$values[] = $old[ $choice ] ?? self::quoted( $choice );
			}
			$this->set_values( $tag, $values );
		}
	}

	private function require( string $id, string $own, bool $required ): void {
		$tag = $this->tag_of( $id );
		if ( 'radio' === $own ) {
			if ( ! $required ) {
				FormsText::refuse( 'not_supported', __( 'A radio field of Contact Form 7 always needs an answer.', 'site-switchboard' ) );
			}
			return;
		}
		if ( 'acceptance' === $own ) {
			if ( in_array( 'optional', $this->options( $tag ), true ) === $required ) {
				$this->set_option( $tag, 'optional', ! $required );
			}
			return;
		}
		$this->replace( $tag['start'] + 1, strlen( $tag['type'] ), $own . ( $required ? '*' : '' ) );
	}

	private function set_placeholder( string $id, string $text ): void {
		$tag    = $this->tag_of( $id );
		$option = current( array_intersect( array( 'placeholder', 'watermark' ), $this->options( $tag ) ) );
		if ( ! $option && $this->values( $tag ) ) {
			FormsText::refuse( 'not_supported', __( 'This field starts out filled in, and Contact Form 7 can\'t give it a placeholder as well.', 'site-switchboard' ) );
		}
		if ( '' === $text ) {
			if ( $option ) {
				$this->set_values( $tag, array() );
				$this->set_option( $this->tag_of( $id ), $option, false );
			}
			return;
		}
		$this->set_values( $tag, array( self::quoted( $text ) ) );
		if ( ! $option ) {
			$this->set_option( $this->tag_of( $id ), 'placeholder', true );
		}
	}

	public function remove_field( string $id ): void {
		$this->cut( $id );
	}

	/**
	 * Takes a field out with the empty lines after it, and returns its block.
	 */
	private function cut( string $id ): string {
		$template = (string) $this->form['form'];
		$block    = $this->own_block( $id );
		$text     = substr( $template, $block['start'], $block['end'] - $block['start'] );
		$starts   = 0 === $block['start'] || "\n" === $template[ $block['start'] - 1 ];
		$after    = $starts ? strspn( $template, "\r\n", $block['end'] ) : 0;
		$this->replace( $block['start'], strlen( $text ) + $after, '' );
		return $text;
	}

	public function move_field( string $id, string $after ): void {
		$this->put( $this->cut( $id ), $after );
	}

	public function uses( string $id ): array {
		$out   = array();
		$goes  = array();
		$tag   = '/\[(?:_raw_|_format_)?' . preg_quote( $id, '/' ) . '(?=[\s\]])/';
		$parts = array(
			'mail'   => array( 'recipient', 'additional_headers', 'sender' ),
			'mail_2' => array( 'recipient', 'additional_headers', 'sender' ),
		);
		foreach ( wp_list_filter( $this->tags(), array( 'name' => $id ) ) as $field ) {
			foreach ( $this->values( $field ) as $value ) {
				$pair                                  = explode( '|', $value, 2 );
				$goes[ self::choice_text( $value ) ][] = trim( end( $pair ) );
			}
		}
		foreach ( array_diff_key( $this->form, array( 'title' => true ) ) as $property => $value ) {
			if ( 'form' === $property ) {
				continue;
			}
			if ( isset( $parts[ $property ] ) ) {
				/* translators: %s: name of a notification */
				$place = sprintf( __( 'the notification "%s"', 'site-switchboard' ), 'mail' === $property ? 'Mail' : 'Mail (2)' );
			} elseif ( 'messages' === $property ) {
				$place = __( 'the messages of the form', 'site-switchboard' );
			} else {
				/* translators: %s: name of a part of the form, such as "providers" */
				$place = sprintf( __( 'the %s settings of the form', 'site-switchboard' ), $property );
			}
			foreach ( (array) $value as $key => $item ) {
				$text = is_string( $item ) ? $item : (string) wp_json_encode( $item );
				// Other settings name a field in ways of their own.
				$named = isset( $parts[ $property ] ) || 'messages' === $property ? $tag : '/(?<![\w-])' . preg_quote( $id, '/' ) . '(?![\w-])/';
				if ( 1 === preg_match( $named, $text ) ) {
					$out[] = array(
						'place'     => $place,
						'routes'    => in_array( $key, $parts[ $property ] ?? array(), true ),
						'addresses' => $goes,
					);
				}
			}
		}
		return $out;
	}

	public function notifications(): array {
		return FormsContact7::notifications( $this->form );
	}

	public function set_notification( string $id, array $values ): void {
		$mail = $this->form[ $id ];
		if ( isset( $values['name'] ) || ( 'mail' === $id && false === ( $values['active'] ?? true ) ) ) {
			FormsText::refuse( 'not_supported', __( 'Contact Form 7 has two fixed notifications, Mail and Mail (2). They can\'t be renamed, and Mail can\'t be turned off.', 'site-switchboard' ) );
		}
		if ( isset( $values['active'] ) && 'mail_2' === $id ) {
			$mail['active'] = $values['active'];
		}
		foreach ( array(
			'subject' => 'subject',
			'message' => 'body',
		) as $name => $own ) {
			if ( isset( $values[ $name ] ) ) {
				$mail[ $own ] = $values[ $name ];
			}
		}
		if ( isset( $values['to'] ) ) {
			$mail['recipient'] = implode( ', ', $values['to'] );
		}
		if ( isset( $values['add_to'] ) ) {
			$now               = trim( (string) ( $mail['recipient'] ?? '' ), " ,\t\n" );
			$new               = array_diff( $values['add_to'], array_map( 'trim', explode( ',', $now ) ) );
			$mail['recipient'] = $new ? implode( ', ', array_merge( '' === $now ? array() : array( $now ), $new ) ) : $mail['recipient'];
		}
		if ( isset( $values['reply_to'] ) ) {
			$lines = array_filter( explode( "\n", (string) ( $mail['additional_headers'] ?? '' ) ), 'strlen' );
			$old   = preg_grep( '/^\s*reply-to\s*:/i', $lines );
			$at    = $old ? (int) key( $old ) : (int) array_key_last( $lines ) + 1;
			$lines = array_diff_key( $lines, $old );
			if ( '' !== $values['reply_to'] ) {
				$lines[ $at ] = 'Reply-To: ' . $values['reply_to'];
				ksort( $lines );
			}
			$mail['additional_headers'] = implode( "\n", $lines );
		}
		$this->form[ $id ] = $mail;
	}

	public function confirmations(): array {
		return FormsContact7::confirmations( $this->form );
	}

	public function set_confirmation( string $id, string $type, $value ): void {
		if ( 'message' !== $type ) {
			FormsText::refuse( 'not_supported', __( 'Contact Form 7 can only show a message after sending. It has no setting to send visitors to a page or a web address.', 'site-switchboard' ) );
		}
		$this->form['messages'][ $id ] = $value;
	}

	public function routes(): array {
		$out = array();
		foreach ( array( 'mail', 'mail_2' ) as $property ) {
			$out[ $property ] = array_diff_key( (array) $this->form[ $property ], array_flip( array( 'subject', 'body' ) ) );
		}
		return $out;
	}

	public function tag( string $name, string $field = '' ): string {
		if ( 'all_fields' === $name ) {
			$lines = array();
			foreach ( $this->fields() as $item ) {
				if ( '' !== $item['type'] ) {
					$lines[] = str_replace( array( '[', ']' ), '', FormsText::decoded( wp_strip_all_tags( $item['label'] ) ) ) . ': [' . $item['id'] . ']';
				}
			}
			return implode( "\n", $lines );
		}
		$tags = array(
			'field'       => '[' . $field . ']',
			'date'        => '[_date]',
			'admin_email' => '[_site_admin_email]',
		);
		return $tags[ $name ];
	}

	public function tag_mark(): string {
		return '[';
	}

	public function own_tags(): array {
		$tags = array( $this->tag( 'date' ) );
		foreach ( \WPCF7_FormTagsManager::get_instance()->scan( (string) $this->form['form'] ) as $tag ) {
			if ( '' !== $tag['name'] ) {
				$tags[] = $this->tag( 'field', $tag['name'] );
			}
		}
		return $tags;
	}
}
