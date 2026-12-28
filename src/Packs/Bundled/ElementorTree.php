<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Support;

defined( 'ABSPATH' ) || exit;

/**
 * An Elementor page's elements, and a list of operations applied to them in
 * memory. Nothing here saves.
 */
final class ElementorTree {

	private const MAX_COLUMNS = 10;
	private const EXCERPT     = 80;
	private const TEXT_KEYS   = array( 'title', 'editor', 'text', 'title_text', 'heading', 'paragraph', 'alert_title', 'tab_title', 'item_title', 'testimonial_content', 'description_text', 'description', 'caption', 'inner_text', 'form_name', 'html', 'shortcode', '_title' );
	private const TYPED_BOXES = array( 'e-div-block', 'e-flexbox', 'e-grid' );

	/** @var array<int,array<string,mixed>> */
	private array $elements;

	/** @var array<string,int> Element id => how often it occurs. */
	private array $ids = array();

	/** @var array<string,true> Ids that were on the page before any operation. */
	private array $original = array();

	/** @var array<string,array<int,string>> Element id => settings an operation changed. */
	private array $changed = array();

	/** @var array<string,string> */
	private array $refs = array();

	/** @var array<string,true> Added and copied elements. */
	private array $new = array();

	/** @var array<int,string> */
	private array $lines = array();

	/** @var array<int,string> The same with every new value in full. */
	private array $details = array();

	private bool $code = false;

	private bool $masked = false;

	/** @var array<int,array<string,string>> */
	private array $created = array();

	/**
	 * @param array<int,mixed> $elements
	 */
	public function __construct( array $elements ) {
		$this->elements = array_values( array_filter( $elements, 'is_array' ) );
		self::walk(
			$this->elements,
			function ( array $element ): void {
				$id                    = (string) ( $element['id'] ?? '' );
				$this->ids[ $id ]      = ( $this->ids[ $id ] ?? 0 ) + 1;
				$this->original[ $id ] = true;
			}
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function elements(): array {
		return $this->elements;
	}

	/**
	 * What the operations do, for a person to read.
	 *
	 * @return array<int,string>
	 */
	public function lines(): array {
		return $this->lines;
	}

	/**
	 * What the operations do, with everything they put on the page.
	 *
	 * @return array<int,string>
	 */
	public function details(): array {
		return $this->details;
	}

	/**
	 * Whether an operation puts code on the page.
	 */
	public function adds_code(): bool {
		return $this->code;
	}

	/**
	 * Whether the details leave out contact details or secrets.
	 */
	public function hides(): bool {
		return $this->masked;
	}

	/**
	 * @return array<int,array<string,string>>
	 */
	public function created(): array {
		return $this->created;
	}

	public static function new_id(): string {
		do {
			$id = substr( md5( wp_generate_uuid4() ), 0, 7 );
		} while ( is_numeric( $id ) );
		return $id;
	}

	/**
	 * @param array<string,mixed> $element
	 */
	public static function type_of( array $element ): string {
		$type = (string) ( $element['elType'] ?? '' );
		return 'widget' === $type ? (string) ( $element['widgetType'] ?? '' ) : $type;
	}

	/**
	 * @param array<int,mixed>                                                 $elements
	 * @param callable(array<string,mixed>,array<string,mixed>|null,int):void $visit    Gets the element, its parent and its depth.
	 * @param array<string,mixed>|null                                         $parent
	 */
	public static function walk( array $elements, callable $visit, ?array $parent = null, int $depth = 0 ): void {
		foreach ( $elements as $element ) {
			if ( is_array( $element ) ) {
				$visit( $element, $parent, $depth );
				self::walk( Support::arr( $element['elements'] ?? null ), $visit, $element, $depth + 1 );
			}
		}
	}

	/**
	 * Types on the page that this site can't load now. Elementor drops such
	 * elements when it saves.
	 *
	 * @return array<int,string>
	 */
	public function missing_types(): array {
		$missing = array();
		self::walk(
			$this->elements,
			static function ( array $element ) use ( &$missing ): void {
				$type = self::type_of( $element );
				if ( null === ElementorSettings::type( $type ) ) {
					$missing[ $type ] = $type;
				}
			}
		);
		return array_values( $missing );
	}

	/**
	 * Ids in page order with their nesting, to compare two trees.
	 *
	 * @param array<int,mixed> $elements
	 * @return array<int,string>
	 */
	public static function shape( array $elements ): array {
		$shape = array();
		self::walk(
			$elements,
			static function ( array $element, ?array $parent, int $depth ) use ( &$shape ): void {
				$shape[] = $depth . ':' . ( $element['id'] ?? '' ) . ':' . self::type_of( $element );
			}
		);
		return $shape;
	}

	/**
	 * A short text that tells an element apart, from its masked settings.
	 *
	 * @param array<string,mixed> $settings
	 */
	public static function excerpt( array $settings ): string {
		foreach ( self::TEXT_KEYS as $key ) {
			$text = self::plain( $settings[ $key ] ?? null );
			if ( '' !== $text ) {
				return $text;
			}
		}
		foreach ( $settings as $value ) {
			if ( is_array( $value ) && isset( $value[0] ) && is_array( $value[0] ) ) {
				$parts = array();
				foreach ( array_slice( $value, 0, 4 ) as $item ) {
					foreach ( is_array( $item ) ? array_intersect_key( $item, array_flip( array_merge( self::TEXT_KEYS, array( 'field_label' ) ) ) ) : array() as $text ) {
						$parts[] = self::plain( $text );
						break;
					}
				}
				$text = implode( ', ', array_filter( $parts, 'strlen' ) );
				if ( '' !== $text ) {
					return ElementorSettings::text( $text, self::EXCERPT );
				}
			}
		}
		return '';
	}

	/**
	 * @param mixed $value
	 */
	private static function plain( $value ): string {
		// Version 4 elements wrap a text as {"$$type":"…","value":…}, sometimes more than once.
		for ( $i = 0; $i < 4 && is_array( $value ); $i++ ) {
			$value = $value['value'] ?? $value['content'] ?? null;
		}
		return is_string( $value ) ? ElementorSettings::text( $value, self::EXCERPT ) : '';
	}

	/**
	 * @param array<string,mixed> $element
	 */
	public static function name( array $element ): string {
		$type  = ElementorSettings::type( self::type_of( $element ) );
		$title = null !== $type ? wp_strip_all_tags( (string) $type->get_title() ) : '';
		$title = '' !== $title ? $title : self::type_of( $element );
		$text  = self::excerpt( ElementorSettings::mask( Support::arr( $element['settings'] ?? null ) ) );
		/* translators: 1: element type such as Heading, 2: the text in it */
		return '' === $text ? $title : sprintf( __( '%1$s "%2$s"', 'site-switchboard' ), $title, $text );
	}

	/**
	 * What differs between two stored pages, in words.
	 *
	 * @param array<int,mixed> $before
	 * @param array<int,mixed> $after
	 * @return array<int,string>
	 */
	public static function compare( array $before, array $after, bool &$masked = false ): array {
		$old   = self::entries( $before );
		$new   = self::entries( $after );
		$lines = array();
		foreach ( array_diff_key( $old, $new ) as $entry ) {
			/* translators: %s: element */
			$lines[] = sprintf( __( 'Removed %s', 'site-switchboard' ), self::name( $entry['element'] ) );
		}
		foreach ( $new as $id => $entry ) {
			$name = self::name( $entry['element'] );
			if ( ! isset( $old[ $id ] ) ) {
				/* translators: %s: element */
				$lines[] = sprintf( __( 'Added %s', 'site-switchboard' ), $name );
			} elseif ( $old[ $id ]['parent'] !== $entry['parent'] ) {
				/* translators: %s: element */
				$lines[] = sprintf( __( 'Moved %s', 'site-switchboard' ), $name );
			}
			$type = self::type_of( $entry['element'] );
			$was  = Support::arr( $old[ $id ]['element']['settings'] ?? null );
			$now  = Support::arr( $entry['element']['settings'] ?? null );
			foreach ( ElementorSettings::compare( $type, ElementorSettings::controls( $type ), $was, $now, $masked ) as $line ) {
				$lines[] = $name . '. ' . $line;
			}
			$was = ElementorParts::of( $old[ $id ]['element'] ?? array() );
			$now = ElementorParts::of( $entry['element'] );
			if ( ! isset( $old[ $id ] ) ) {
				unset( $now['version'], $now['isInner'] );
			}
			foreach ( ElementorParts::compare( $was, $now, $masked ) as $line ) {
				$lines[] = $name . '. ' . $line;
			}
		}
		$order = array( array(), array() );
		foreach ( array( $old, $new ) as $side => $entries ) {
			foreach ( $entries as $id => $entry ) {
				if ( isset( $old[ $id ], $new[ $id ] ) && $old[ $id ]['parent'] === $new[ $id ]['parent'] ) {
					$order[ $side ][ $entry['parent'] ][] = $id;
				}
			}
		}
		if ( $order[0] != $order[1] || ( ! $lines && self::shape( $before ) !== self::shape( $after ) ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- the order of the parents themselves does not matter.
			$lines[] = __( 'The order of the elements changed', 'site-switchboard' );
		}
		return $lines;
	}

	/**
	 * Every element by its id and type. Imports and copies can repeat an id,
	 * so those that share one are numbered in page order.
	 *
	 * @param array<int,mixed>                                                $elements
	 * @param array<string,array{element:array<string,mixed>,parent:string}> $out
	 * @return array<string,array{element:array<string,mixed>,parent:string}>
	 */
	private static function entries( array $elements, string $inside = '', array &$out = array() ): array {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$name   = (string) ( $element['id'] ?? '' ) . ':' . self::type_of( $element ) . '#';
			$number = 1;
			while ( isset( $out[ $name . $number ] ) ) {
				++$number;
			}
			$out[ $name . $number ] = array(
				'element' => $element,
				'parent'  => $inside,
			);
			self::entries( Support::arr( $element['elements'] ?? null ), $name . $number, $out );
		}
		return $out;
	}

	/**
	 * Each piece of code in an element, by setting or other part.
	 *
	 * @param array<string,mixed> $element
	 * @return array<string,array<int,string>>
	 */
	public static function code_in( array $element ): array {
		$found = ElementorSettings::code_in( self::type_of( $element ), Support::arr( $element['settings'] ?? null ) );
		$parts = ElementorParts::code_in( ElementorParts::of( $element ) );
		return $parts ? $found + array( 'parts' => $parts ) : $found;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function get( string $id ): ?array {
		$path = $this->locate( $id );
		return null === $path ? null : $this->at( $path );
	}

	/**
	 * Applies the operations in order. The first one that can't be applied
	 * stops the whole call.
	 *
	 * @param array<int,mixed> $operations
	 * @param bool             $content_only Whether Elementor lets this role change content but not design.
	 */
	public function apply( array $operations, bool $content_only = false ): ?\WP_Error {
		foreach ( array_values( $operations ) as $index => $operation ) {
			$operation = Support::arr( $operation );
			if ( $content_only && 'update' !== ( $operation['op'] ?? '' ) ) {
				return self::design_error();
			}
			switch ( (string) ( $operation['op'] ?? '' ) ) {
				case 'update':
					$error = $this->update( $operation );
					break;
				case 'add':
					$error = $this->add( $operation );
					break;
				case 'move':
					$error = $this->move( $operation );
					break;
				case 'duplicate':
					$error = $this->duplicate( $operation );
					break;
				case 'remove':
					$error = $this->remove( $operation );
					break;
				default:
					$error = Support::error( 'bad_operation', __( 'op must be update, add, move, duplicate or remove. Nothing was changed.', 'site-switchboard' ) );
			}
			if ( $error ) {
				/* translators: 1: position of the operation in the list, 2: error message */
				return new \WP_Error( $error->get_error_code(), sprintf( __( 'Operation %1$d: %2$s', 'site-switchboard' ), $index + 1, $error->get_error_message() ), $error->get_error_data() );
			}
		}
		foreach ( $content_only ? $this->changed : array() as $id => $keys ) {
			if ( self::styles( self::type_of( (array) $this->get( (string) $id ) ), $keys ) ) {
				return self::design_error();
			}
		}
		return null;
	}

	/**
	 * @param array<int,string> $keys
	 */
	private static function styles( string $type, array $keys ): bool {
		$controls = ElementorSettings::controls( $type );
		foreach ( $keys as $key ) {
			if ( 'content' !== ( $controls[ $key ]['tab'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether two designs differ in more than their content.
	 *
	 * @param array<int,mixed> $before
	 * @param array<int,mixed> $after
	 */
	public static function redesigns( array $before, array $after ): bool {
		if ( self::shape( $before ) !== self::shape( $after ) ) {
			return true;
		}
		$old = self::entries( $before );
		foreach ( self::entries( $after ) as $id => $entry ) {
			if ( ElementorParts::of( $old[ $id ]['element'] ?? array() ) != ElementorParts::of( $entry['element'] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- the order of the parts does not matter.
				return true;
			}
			$keys = ElementorSettings::changed_keys( Support::arr( $old[ $id ]['element']['settings'] ?? null ), Support::arr( $entry['element']['settings'] ?? null ) );
			if ( self::styles( self::type_of( $entry['element'] ), $keys ) ) {
				return true;
			}
		}
		return false;
	}

	public static function design_error(): \WP_Error {
		return Support::error( 'design_locked', __( 'Elementor lets this role change content only, not layout or styles. Nothing was changed.', 'site-switchboard' ), 403 );
	}

	/**
	 * What Elementor stored, with every setting no operation touched put back
	 * exactly as it was. Both have the same shape, so elements are paired by
	 * place: an id can occur twice. Elementor cleans the whole page on each save, so for
	 * a user without unfiltered_html it would also strip what an
	 * administrator placed elsewhere on the page.
	 *
	 * @param array<int,mixed> $stored
	 * @return array<int,mixed>
	 */
	public function keep_untouched( array $stored ): array {
		return $this->keep( $stored, $this->elements );
	}

	/**
	 * @param array<int,mixed> $stored
	 * @param array<int,mixed> $planned
	 * @return array<int,mixed>
	 */
	private function keep( array $stored, array $planned ): array {
		$stored  = array_values( $stored );
		$planned = array_values( $planned );
		foreach ( $stored as $index => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$original = Support::arr( $planned[ $index ] ?? null );
			$children = $this->keep( Support::arr( $element['elements'] ?? null ), Support::arr( $original['elements'] ?? null ) );
			$id       = (string) ( $element['id'] ?? '' );
			if ( isset( $this->original[ $id ] ) ) {
				$original['settings'] = ElementorSettings::keep( Support::arr( $element['settings'] ?? null ), Support::arr( $original['settings'] ?? null ), $this->changed[ $id ] ?? array() );
				if ( isset( $element['isInner'] ) && ( $original['isInner'] ?? false ) !== $element['isInner'] ) {
					$original['isInner'] = $element['isInner'];
				}
				$element = $original;
			}
			$element['elements'] = $children;
			$stored[ $index ]    = $element;
		}
		return $stored;
	}

	/**
	 * Settings Elementor stored differently from what was sent, such as cleaned markup.
	 *
	 * @param array<int,mixed> $stored
	 * @return array<int,string>
	 */
	public function adjusted( array $stored ): array {
		$out = array();
		self::walk(
			$stored,
			function ( array $element ) use ( &$out ): void {
				$id = (string) ( $element['id'] ?? '' );
				if ( ! isset( $this->changed[ $id ] ) && ! isset( $this->new[ $id ] ) ) {
					return;
				}
				$sent  = Support::arr( $this->get( $id )['settings'] ?? null );
				$saved = Support::arr( $element['settings'] ?? null );
				foreach ( isset( $this->new[ $id ] ) ? array_keys( $sent ) : $this->changed[ $id ] as $key ) {
					if ( ( $sent[ $key ] ?? null ) !== ( $saved[ $key ] ?? null ) ) {
						$out[] = $id . '.' . $key;
					}
				}
			}
		);
		return $out;
	}

	/**
	 * @param array<string,mixed> $operation
	 */
	private function update( array $operation ): ?\WP_Error {
		$path = $this->target( $operation, 'id' );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element = $this->at( $path );
		$old     = Support::arr( $element['settings'] ?? null );
		$change  = ElementorSettings::change( self::type_of( $element ), $old, Support::arr( $operation['settings'] ?? null ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		if ( ElementorSettings::is_nested( self::type_of( $element ) ) ) {
			foreach ( $change['keys'] as $key ) {
				$is_items = isset( $old[ $key ][0]['_id'] ) || isset( $change['settings'][ $key ][0]['_id'] );
				if ( $is_items && count( Support::arr( $old[ $key ] ?? null ) ) !== count( Support::arr( $change['settings'][ $key ] ?? null ) ) ) {
					return $this->nested_error();
				}
			}
		}
		$name = self::name( $element );
		$this->set_settings( $path, $change['settings'], $change['keys'] );
		foreach ( $change['lines'] as $line ) {
			/* translators: 1: element, 2: what changes in it */
			$this->lines[] = sprintf( __( 'Change %1$s. %2$s', 'site-switchboard' ), $name, $line );
		}
		foreach ( $change['whole'] as $line ) {
			/* translators: 1: element, 2: what changes in it */
			$this->details[] = sprintf( __( 'Change %1$s. %2$s', 'site-switchboard' ), $name, $line );
		}
		$this->code   = $this->code || array_intersect_key( ElementorSettings::code_in( self::type_of( $element ), $change['settings'] ), array_flip( $change['keys'] ) );
		$this->masked = $this->masked || $change['masked'];
		return null;
	}

	/**
	 * @param array<string,mixed> $operation
	 */
	private function add( array $operation ): ?\WP_Error {
		$name = (string) ( $operation['type'] ?? '' );
		$type = ElementorSettings::type( $name );
		if ( null === $type ) {
			return ElementorSettings::unknown_type( $name );
		}
		if ( ElementorSettings::is_typed( $type ) ) {
			return ElementorSettings::typed_error( $name );
		}
		if ( ElementorSettings::is_nested( $name ) ) {
			/* translators: %s: widget type */
			return Support::error( 'nested_widget', sprintf( __( '"%s" keeps other elements inside its items, so add it in the Elementor editor or duplicate one that is already on the page. Nothing was changed.', 'site-switchboard' ), $name ), 409 );
		}
		$structure = in_array( $name, array( 'section', 'column', 'container' ), true );
		$element   = $this->blank( $structure ? $name : 'widget', $structure ? '' : $name );
		$change    = ElementorSettings::change( $name, array(), Support::arr( $operation['settings'] ?? null ) );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$element['settings'] = $change['settings'];
		if ( 'section' === $name ) {
			$column                              = $this->blank( 'column', '' );
			$column['settings']                  = array(
				'_column_size' => 100,
				'_inline_size' => null,
			);
			$element['elements']                 = array( $column );
			$this->new[ (string) $column['id'] ] = true;
		}
		$this->new[ (string) $element['id'] ] = true;
		$parent                               = $this->parent_path( $operation );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$error = $this->insert( $element, $parent, $operation['position'] ?? null );
		if ( $error ) {
			return $error;
		}
		$ref = (string) ( $operation['ref'] ?? '' );
		if ( '' !== $ref ) {
			$this->refs[ $ref ] = (string) $element['id'];
		}
		$row = array(
			'id'   => (string) $element['id'],
			'type' => $name,
		);
		if ( '' !== $ref ) {
			$row['ref'] = $ref;
		}
		if ( 'section' === $name ) {
			$row['column_id'] = (string) $element['elements'][0]['id'];
		}
		$this->created[] = $row;
		/* translators: 1: element, 2: where it goes */
		$line            = sprintf( __( 'Add %1$s at %2$s', 'site-switchboard' ), self::name( $element ), $this->place( (string) $element['id'] ) );
		$this->lines[]   = $line;
		$this->details[] = $line;
		$this->detail_new( $element, $change['whole'] );
		$this->code   = $this->code || ElementorSettings::code_in( $name, $change['settings'] );
		$this->masked = $this->masked || $change['masked'];
		return null;
	}

	/**
	 * @param array<string,mixed> $operation
	 */
	private function move( array $operation ): ?\WP_Error {
		$path = $this->target( $operation, 'id' );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$parent = array_key_exists( 'parent', $operation ) || ! isset( $operation['position'] ) ? $this->parent_path( $operation ) : array_slice( $path, 0, -1 );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		if ( array_slice( $parent, 0, count( $path ) ) === $path ) {
			return Support::error( 'bad_position', __( 'An element cannot be moved into itself. Nothing was changed.', 'site-switchboard' ) );
		}
		$element = $this->at( $path );
		$id      = (string) $element['id'];
		$from    = $this->place( $id );
		$into    = $parent ? (string) $this->at( $parent )['id'] : '';
		$same    = array_slice( $path, 0, -1 ) === $parent;
		$error   = $this->detach( $path, ! $same );
		if ( $error ) {
			return $error;
		}
		$error = $this->insert( $element, '' === $into ? array() : (array) $this->locate( $into ), $operation['position'] ?? null, ! $same );
		if ( $error ) {
			return $error;
		}
		$to = $this->place( $id );
		if ( $from !== $to ) {
			/* translators: 1: element, 2: where it was, 3: where it goes */
			$line            = sprintf( __( 'Move %1$s from %2$s to %3$s', 'site-switchboard' ), self::name( $element ), $from, $to );
			$this->lines[]   = $line;
			$this->details[] = $line . self::inside( $element );
			self::walk(
				array( $element ),
				function ( array $moved ): void {
					foreach ( ElementorSettings::mixed_up_media( ElementorSettings::controls( self::type_of( $moved ) ), Support::arr( $moved['settings'] ?? null ), $this->masked ) as $file ) {
						/* translators: 1: element, 2: one of its settings and the file it shows */
						$note            = sprintf( __( 'In the moved %1$s. %2$s', 'site-switchboard' ), self::name( $moved ), $file );
						$this->lines[]   = $note;
						$this->details[] = $note;
					}
				}
			);
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $operation
	 */
	private function duplicate( array $operation ): ?\WP_Error {
		$path = $this->target( $operation, 'id' );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$source = $this->at( $path );
		$error  = null;
		self::walk(
			array( $source ),
			static function ( array $element ) use ( &$error ): void {
				$name = self::type_of( $element );
				$type = ElementorSettings::type( $name );
				if ( null !== $error || null === $type ) {
					return;
				}
				if ( ElementorSettings::is_typed( $type ) ) {
					$error = ElementorSettings::typed_error( $name );
				} elseif ( ! ElementorSettings::may_place_code( $name ) && self::code_in( $element ) ) {
					$error = ElementorSettings::code_error( self::name( $element ) );
				} else {
					$controls = ElementorSettings::controls( $name );
					$settings = Support::arr( $element['settings'] ?? null );
					$error    = ElementorSettings::settle_media( $name, $controls, array(), $settings, ElementorSettings::files_in( $controls, $settings ) );
				}
			}
		);
		if ( $error ) {
			return $error;
		}
		$copy     = $this->with_new_ids( $source );
		$parent   = array_key_exists( 'parent', $operation ) ? $this->parent_path( $operation ) : array_slice( $path, 0, -1 );
		$position = $operation['position'] ?? ( array_key_exists( 'parent', $operation ) ? null : end( $path ) + 1 );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$error = $this->insert( $copy, $parent, $position );
		if ( $error ) {
			return $error;
		}
		$row = array(
			'id'   => (string) $copy['id'],
			'type' => self::type_of( $copy ),
			'from' => (string) $source['id'],
		);
		$ref = (string) ( $operation['ref'] ?? '' );
		if ( '' !== $ref ) {
			$this->refs[ $ref ] = (string) $copy['id'];
			$row['ref']         = $ref;
		}
		$this->created[] = $row;
		/* translators: 1: element, 2: where the copy goes */
		$line            = sprintf( __( 'Copy %1$s to %2$s', 'site-switchboard' ), self::name( $source ), $this->place( (string) $copy['id'] ) );
		$this->lines[]   = $line;
		$this->details[] = $line . self::inside( $source );
		self::walk(
			array( $source ),
			function ( array $element ): void {
				$name     = self::type_of( $element );
				$controls = ElementorSettings::controls( $name );
				$settings = Support::arr( $element['settings'] ?? null );
				$keys     = array_keys( ElementorSettings::code_in( $name, $settings ) );
				if ( $keys ) {
					$this->detail_new( $element, ElementorSettings::changes( $name, $controls, $keys, array(), $settings, true ) );
					$this->code   = true;
					$this->masked = $this->masked || ElementorSettings::hides( $controls, $settings, $keys );
				}
			}
		);
		return null;
	}

	/**
	 * @param array<string,mixed> $operation
	 */
	private function remove( array $operation ): ?\WP_Error {
		$path = $this->target( $operation, 'id' );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element = $this->at( $path );
		$error   = $this->detach( $path );
		if ( $error ) {
			return $error;
		}
		/* translators: %s: element */
		$line            = sprintf( __( 'Remove %s', 'site-switchboard' ), self::name( $element ) );
		$this->lines[]   = $line . self::inside( $element, 8 );
		$this->details[] = $line . self::inside( $element );
		return null;
	}

	/**
	 * The widgets inside an element, to follow its name.
	 *
	 * @param array<string,mixed> $element
	 * @param int                 $most    How many to name; 0 names all.
	 */
	private static function inside( array $element, int $most = 0 ): string {
		$names = array();
		self::walk(
			Support::arr( $element['elements'] ?? null ),
			static function ( array $child ) use ( &$names ): void {
				if ( 'widget' === ( $child['elType'] ?? '' ) ) {
					$names[] = self::name( $child );
				}
			}
		);
		if ( ! $names ) {
			return '';
		}
		$shown = $most > 0 && count( $names ) > $most ? implode( ', ', array_slice( $names, 0, $most ) ) . ', …' : implode( ', ', $names );
		/* translators: 1: number of widgets, 2: their names */
		return ' ' . sprintf( _n( 'and the %1$d widget in it: %2$s', 'and the %1$d widgets in it: %2$s', count( $names ), 'site-switchboard' ), count( $names ), $shown );
	}

	/**
	 * @param array<string,mixed> $element
	 * @param array<int,string>   $settings What each of its settings holds.
	 */
	private function detail_new( array $element, array $settings ): void {
		$name = self::name( $element );
		foreach ( $settings as $line ) {
			/* translators: 1: element, 2: one of its settings */
			$this->details[] = sprintf( __( 'In the new %1$s. %2$s', 'site-switchboard' ), $name, $line );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function blank( string $kind, string $widget ): array {
		$element = array(
			'id'       => self::new_id(),
			'elType'   => $kind,
			'settings' => array(),
			'elements' => array(),
		);
		if ( 'widget' === $kind ) {
			$element['widgetType'] = $widget;
		} else {
			$element['isInner'] = false;
		}
		return $element;
	}

	/**
	 * @param array<string,mixed> $element
	 * @return array<string,mixed>
	 */
	private function with_new_ids( array $element ): array {
		$element['id']                        = self::new_id();
		$this->new[ (string) $element['id'] ] = true;
		$element['elements']                  = array_map( array( $this, 'with_new_ids' ), array_values( array_filter( Support::arr( $element['elements'] ?? null ), 'is_array' ) ) );
		return $element;
	}

	/**
	 * @param array<string,mixed> $operation
	 * @return array<int,int>|\WP_Error Path to the element the operation names.
	 */
	private function target( array $operation, string $key ) {
		$id = (string) ( $operation[ $key ] ?? '' );
		$id = 0 === strpos( $id, 'ref:' ) ? ( $this->refs[ substr( $id, 4 ) ] ?? $id ) : $id;
		if ( ( $this->ids[ $id ] ?? 0 ) > 1 ) {
			/* translators: %s: element id */
			return Support::error( 'ambiguous_element', sprintf( __( 'More than one element on this page has the id "%s". Save the page once in the Elementor editor to give them their own ids. Nothing was changed.', 'site-switchboard' ), $id ), 409 );
		}
		$path = '' === $id ? null : $this->locate( $id );
		if ( null === $path ) {
			/* translators: %s: element id */
			return Support::error( 'unknown_element', sprintf( __( 'There is no element "%s" on this page. Read the page again with get-elementor-page. Nothing was changed.', 'site-switchboard' ), $id ), 404 );
		}
		return $path;
	}

	/**
	 * @param array<string,mixed> $operation
	 * @return array<int,int>|\WP_Error Path to the new parent; empty for the top level.
	 */
	private function parent_path( array $operation ) {
		return '' === (string) ( $operation['parent'] ?? '' ) ? array() : $this->target( $operation, 'parent' );
	}

	/**
	 * @return array<int,int>|null
	 */
	private function locate( string $id ): ?array {
		$find = static function ( array $elements ) use ( &$find, $id ): ?array {
			foreach ( $elements as $index => $element ) {
				if ( (string) ( $element['id'] ?? '' ) === $id ) {
					return array( $index );
				}
				$below = $find( Support::arr( $element['elements'] ?? null ) );
				if ( null !== $below ) {
					return array_merge( array( $index ), $below );
				}
			}
			return null;
		};
		return $find( $this->elements );
	}

	/**
	 * @param array<int,int> $path
	 * @return array<string,mixed>
	 */
	private function at( array $path ): array {
		$last = array_pop( $path );
		return $this->children( $path )[ $last ];
	}

	/**
	 * The list of elements inside the one at $path, or the page's own list.
	 *
	 * @param array<int,int> $path
	 * @return array<int,array<string,mixed>>
	 */
	private function &children( array $path ): array {
		$list = &$this->elements;
		foreach ( $path as $index ) {
			if ( ! isset( $list[ $index ]['elements'] ) || ! is_array( $list[ $index ]['elements'] ) ) {
				$list[ $index ]['elements'] = array();
			}
			$list = &$list[ $index ]['elements'];
		}
		return $list;
	}

	/**
	 * @param array<int,int>      $path
	 * @param array<string,mixed> $settings
	 * @param array<int,string>   $keys
	 */
	private function set_settings( array $path, array $settings, array $keys ): void {
		$last                          = array_pop( $path );
		$siblings                      = &$this->children( $path );
		$siblings[ $last ]['settings'] = $settings;
		$id                            = (string) $siblings[ $last ]['id'];
		if ( $keys ) {
			$this->changed[ $id ] = array_values( array_unique( array_merge( $this->changed[ $id ] ?? array(), $keys ) ) );
		}
	}

	/**
	 * @param array<string,mixed> $element
	 * @param array<int,int>      $parent
	 * @param mixed               $position
	 * @param bool                $resize Whether a column makes its section share the width out again.
	 */
	private function insert( array $element, array $parent, $position, bool $resize = true ): ?\WP_Error {
		$host  = $parent ? $this->at( $parent ) : null;
		$error = $this->placement_error( $element, $host, $parent );
		if ( $error ) {
			return $error;
		}
		$list = &$this->children( $parent );
		$at   = null === $position ? count( $list ) : max( 0, min( count( $list ), (int) $position ) );
		array_splice( $list, $at, 0, array( self::with_inner( $element, $host ) ) );
		unset( $list );
		if ( $resize && 'column' === $element['elType'] ) {
			$this->even_out( $parent );
		}
		return null;
	}

	/**
	 * @param array<int,int> $path
	 */
	private function detach( array $path, bool $resize = true ): ?\WP_Error {
		$last   = array_pop( $path );
		$host   = $path ? $this->at( $path ) : null;
		$list   = &$this->children( $path );
		$column = 'column' === ( $list[ $last ]['elType'] ?? '' );
		if ( null !== $host && self::has_fixed_children( self::type_of( $host ) ) ) {
			return $this->nested_error();
		}
		if ( $resize && $column && count( $list ) < 2 ) {
			return Support::error( 'last_column', __( 'A section needs at least one column. Remove or move the section instead. Nothing was changed.', 'site-switchboard' ), 409 );
		}
		array_splice( $list, $last, 1 );
		unset( $list );
		if ( $resize && $column ) {
			$this->even_out( $path );
		}
		return null;
	}

	/**
	 * Whether what is inside this element belongs to its own structure, such
	 * as the panels of a tabs widget.
	 */
	private static function has_fixed_children( string $name ): bool {
		$type = ElementorSettings::type( $name );
		return ElementorSettings::is_nested( $name ) || ( null !== $type && ElementorSettings::is_typed( $type ) && ! in_array( $name, self::TYPED_BOXES, true ) );
	}

	/**
	 * Gives a section's columns equal widths after one came or went, as the
	 * Elementor editor does.
	 *
	 * @param array<int,int> $section
	 */
	private function even_out( array $section ): void {
		$count = count( $this->children( $section ) );
		for ( $i = 0; $i < $count; $i++ ) {
			$path     = array_merge( $section, array( $i ) );
			$settings = Support::arr( $this->at( $path )['settings'] ?? null );
			$this->set_settings(
				$path,
				array_merge(
					$settings,
					array(
						'_column_size' => intdiv( 100, max( 1, $count ) ),
						'_inline_size' => null,
					)
				),
				array( '_column_size', '_inline_size' )
			);
		}
		$settings              = Support::arr( $this->at( $section )['settings'] ?? null );
		$settings['structure'] = $count . '0';
		$this->set_settings( $section, $settings, array( 'structure' ) );
		$line = __( 'The columns of that section get equal widths', 'site-switchboard' );
		if ( end( $this->lines ) !== $line ) {
			$this->lines[]   = $line;
			$this->details[] = $line;
		}
	}

	/**
	 * @param array<string,mixed>      $element
	 * @param array<string,mixed>|null $host
	 * @return array<string,mixed>
	 */
	private static function with_inner( array $element, ?array $host ): array {
		$kind = (string) $element['elType'];
		if ( 'section' === $kind || 'container' === $kind ) {
			$element['isInner'] = null !== $host;
		} elseif ( 'column' === $kind ) {
			$element['isInner'] = ! empty( $host['isInner'] );
		}
		if ( 'section' === $kind ) {
			foreach ( Support::arr( $element['elements'] ?? null ) as $index => $column ) {
				$element['elements'][ $index ] = self::with_inner( $column, $element );
			}
		}
		return $element;
	}

	/**
	 * @param array<string,mixed>      $element
	 * @param array<string,mixed>|null $host
	 * @param array<int,int>           $parent
	 */
	private function placement_error( array $element, ?array $host, array $parent ): ?\WP_Error {
		$kind = (string) ( $element['elType'] ?? '' );
		$into = null === $host ? '' : (string) $host['elType'];
		if ( null !== $host && self::has_fixed_children( self::type_of( $host ) ) ) {
			return $this->nested_error();
		}
		$typed = in_array( $into, self::TYPED_BOXES, true );
		switch ( $kind ) {
			case 'section':
				$inner = 'column' === $into && empty( $host['isInner'] );
				$ok    = ( '' === $into || $inner ) && ! ( $inner && self::has_inner_section( $element ) );
				$hint  = __( 'A section goes at the top level, or one level deep inside a column.', 'site-switchboard' );
				break;
			case 'column':
				$ok = 'section' === $into && count( $this->children( $parent ) ) < self::MAX_COLUMNS;
				/* translators: %d: largest number of columns */
				$hint = sprintf( __( 'A column goes inside a section, which holds at most %d.', 'site-switchboard' ), self::MAX_COLUMNS );
				break;
			case 'container':
				$ok   = in_array( $into, array( '', 'container', 'column' ), true );
				$hint = __( 'A container goes at the top level, or inside a container or column.', 'site-switchboard' );
				break;
			case 'widget':
				$ok   = in_array( $into, array( 'container', 'column' ), true ) || $typed;
				$hint = __( 'A widget goes inside a container or column. Pass that element\'s id as parent.', 'site-switchboard' );
				break;
			default:
				$ok   = in_array( $into, array( '', 'container' ), true ) || $typed;
				$hint = __( 'That element goes at the top level or inside a container.', 'site-switchboard' );
		}
		/* translators: %s: where the element may go */
		return $ok ? null : Support::error( 'bad_position', sprintf( __( '%s Nothing was changed.', 'site-switchboard' ), $hint ) );
	}

	/**
	 * @param array<string,mixed> $section
	 */
	private static function has_inner_section( array $section ): bool {
		$found = false;
		self::walk(
			Support::arr( $section['elements'] ?? null ),
			static function ( array $element ) use ( &$found ): void {
				$found = $found || 'section' === ( $element['elType'] ?? '' );
			}
		);
		return $found;
	}

	private function nested_error(): \WP_Error {
		return Support::error( 'nested_widget', __( 'The items of a nested widget, such as tabs or an accordion, belong to its settings. Add, move or remove those items in the Elementor editor; what is inside each item can be changed here. Nothing was changed.', 'site-switchboard' ), 409 );
	}

	/**
	 * Where an element is, in words.
	 */
	private function place( string $id ): string {
		$path     = (array) $this->locate( $id );
		$position = (int) array_pop( $path ) + 1;
		if ( ! $path ) {
			/* translators: %d: position on the page, starting at 1 */
			return sprintf( __( 'position %d on the page', 'site-switchboard' ), $position );
		}
		$host = $this->at( $path );
		$top  = (int) $path[0] + 1;
		/* translators: 1: position, 2: parent element type, 3: position of the block it is in on the page */
		return sprintf( __( 'position %1$d in the %2$s of block %3$d on the page', 'site-switchboard' ), $position, self::name( array_diff_key( $host, array( 'settings' => true ) ) ), $top );
	}
}
