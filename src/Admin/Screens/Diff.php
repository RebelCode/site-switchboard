<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\ChangeText;
use RebelCode\SiteSwitchboard\Abilities\GlobalStyles;
use RebelCode\SiteSwitchboard\Abilities\Menus;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\Templates;
use RebelCode\SiteSwitchboard\Abilities\TermSeo;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Packs\Bundled\Elementor;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsWrites;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Diff {

	private const POST_KEYS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name' );

	/**
	 * Safe HTML describing what a change did.
	 *
	 * @param array<string,mixed> $change A row from the changes table.
	 */
	public static function render( array $change ): string {
		$before = Packs::redact( json_decode( (string) ( $change['before'] ?? 'null' ), true ) );
		$after  = Packs::redact( json_decode( (string) ( $change['after'] ?? 'null' ), true ) );

		switch ( $change['object_type'] ?? '' ) {
			case 'post':
				return self::post( $before, $after );
			case 'woo_coupon':
				if ( null === $before && is_array( $after ) ) {
					// Redaction blanks the emails whether there are any or not.
					$stored = json_decode( (string) $change['after'], true );
					return self::new_coupon( empty( $stored['email_restrictions'] ) ? array_diff_key( $after, array( 'email_restrictions' => true ) ) : $after );
				}
				return self::field_row( __( 'Data', 'site-switchboard' ), self::pretty( $before ), self::pretty( $after ) );
			case 'option':
				return self::option( (string) $change['object_id'], $before, $after );
			case Elementor::PAGE_TYPE:
			case Elementor::KIT_TYPE:
				return self::elementor( $before, $after );
			case Importer::READ_ONLY:
				return self::imported( $before, $after );
			case Journal::BRIDGED:
				return self::bridged( $after );
			case SiteGuide::TYPE:
				return self::text_change( SiteGuide::label( (string) $change['object_id'] ), SiteGuide::mark( (string) ( $before['text'] ?? '' ) ), SiteGuide::mark( (string) ( $after['text'] ?? '' ) ) );
			case 'template':
				return self::template( $change, $before, $after );
			case 'global_styles':
				return self::global_styles( $before, $after );
			case 'menu_location':
				return self::text_row( __( 'Menu', 'site-switchboard' ), Menus::shown_menu( $before ), Menus::shown_menu( $after ) );
			case 'term_seo':
				return self::term_seo( $before, $after );
			case 'gravity_form':
			case 'cf7_form':
			case 'wpforms_form':
				return self::form( $change, $before, $after );
			default:
				return self::field_row( __( 'Data', 'site-switchboard' ), self::pretty( $before ), self::pretty( $after ) );
		}
	}

	/**
	 * The markup render() and wp_text_diff() produce, for wp_kses at the point of output.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html(): array {
		$class = array( 'class' => true );
		return array(
			'div'      => $class,
			'details'  => $class,
			'summary'  => array(),
			'p'        => $class,
			'span'     => array(
				'class'       => true,
				'aria-hidden' => true,
			),
			'label'    => $class,
			'input'    => array( 'type' => true ),
			'ins'      => $class,
			'del'      => $class,
			'table'    => $class,
			'colgroup' => array(),
			'col'      => array(
				'class' => true,
				'span'  => true,
			),
			'thead'    => $class,
			'tbody'    => $class,
			'tr'       => $class,
			'th'       => array(
				'class'   => true,
				'colspan' => true,
				'scope'   => true,
			),
			'td'       => array(
				'class'   => true,
				'colspan' => true,
			),
		);
	}

	/**
	 * A diff table as plain text with one line for each row.
	 */
	public static function row_text( string $table ): string {
		return trim( wp_strip_all_tags( str_replace( array( "\n", '</tr>' ), array( '', "\n" ), $table ) ) );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function post( $before, $after ): string {
		if ( ! is_array( $before ) && is_array( $after ) ) {
			$fields = (array) ( $after['fields'] ?? array() );
			return self::note( __( 'Created', 'site-switchboard' ) )
				. self::field_row( self::label( 'post_title' ), '', (string) ( $fields['post_title'] ?? '' ) )
				. self::field_row( self::label( 'post_status' ), '', (string) ( $fields['post_status'] ?? '' ) );
		}
		if ( is_array( $before ) && ! is_array( $after ) ) {
			$fields = (array) ( $before['fields'] ?? array() );
			return self::note( __( 'Removed', 'site-switchboard' ) )
				. self::field_row( self::label( 'post_title' ), (string) ( $fields['post_title'] ?? '' ), '' );
		}
		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return self::field_row( __( 'Data', 'site-switchboard' ), self::pretty( $before ), self::pretty( $after ) );
		}

		$old_fields = (array) ( $before['fields'] ?? array() );
		$new_fields = (array) ( $after['fields'] ?? array() );
		$html       = '';

		$keys = array_unique( array_merge( self::POST_KEYS, array_keys( $new_fields ) ) );
		foreach ( $keys as $key ) {
			$old = $old_fields[ $key ] ?? '';
			$new = $new_fields[ $key ] ?? '';
			if ( $old === $new || in_array( $key, array( 'post_date', 'post_date_gmt' ), true ) ) {
				continue;
			}
			if ( 'post_password' === $key ) {
				$html .= self::field_row( __( 'Password', 'site-switchboard' ), '', '' === $old ? __( 'set', 'site-switchboard' ) : ( '' === $new ? __( 'removed', 'site-switchboard' ) : __( 'changed', 'site-switchboard' ) ) );
				continue;
			}
			$html .= self::field_row( self::label( (string) $key ), self::flat( $old ), self::flat( $new ) );
		}

		$parts = array(
			'meta'  => __( 'Custom fields', 'site-switchboard' ),
			'terms' => __( 'Terms', 'site-switchboard' ),
		);
		foreach ( $parts as $part => $label ) {
			$old = array_diff_key( (array) ( $before[ $part ] ?? array() ), array_flip( array( '_pingme', '_encloseme' ) ) );
			$new = array_diff_key( (array) ( $after[ $part ] ?? array() ), array_flip( array( '_pingme', '_encloseme' ) ) );
			if ( 'meta' === $part ) {
				list( $old, $new ) = self::hide_secrets( $old, $new );
			}
			if ( $old !== $new ) {
				$html .= self::field_row( $label, self::pretty( $old ), self::pretty( $new ) );
			}
		}

		return '' !== $html ? $html : self::note( __( 'No visible difference.', 'site-switchboard' ) );
	}

	/**
	 * A change to a form in words, with what is stored behind a disclosure.
	 *
	 * @param array<string,mixed> $change
	 * @param mixed               $before
	 * @param mixed               $after
	 */
	private static function form( array $change, $before, $after ): string {
		$html = '';
		foreach ( FormsWrites::summary( $change['object_type'], (string) ( $change['ability'] ?? '' ), $before, $after ) as $row ) {
			$html .= self::field_row( $row[0], $row[1], $row[2] );
		}
		list( $before, $after ) = FormsWrites::touched( $change['object_type'], $before, $after );
		$stored                 = self::field_row( __( 'Form', 'site-switchboard' ), self::pretty( Packs::redact( $before ) ), self::pretty( Packs::redact( $after ) ) );
		return '' === $html ? $stored : $html . '<details class="site-switchboard-texts"><summary>' . esc_html__( 'Stored data, before and after', 'site-switchboard' ) . '</summary>' . $stored . '</details>';
	}

	/**
	 * The fields of a new coupon that hold something.
	 *
	 * @param array<string,mixed> $coupon
	 */
	private static function new_coupon( array $coupon ): string {
		$type   = (string) ( $coupon['discount_type'] ?? '' );
		$types  = function_exists( 'wc_get_coupon_types' ) ? wc_get_coupon_types() : array();
		$amount = (string) ( $coupon['amount'] ?? '' );
		if ( 'percent' === $type ) {
			$amount .= '%';
		} elseif ( function_exists( 'get_woocommerce_currency' ) ) {
			$amount .= ' ' . get_woocommerce_currency();
		}
		$status = get_post_status_object( (string) ( $coupon['status'] ?? '' ) );
		$fields = array(
			__( 'Code', 'site-switchboard' )                     => (string) ( $coupon['code'] ?? '' ),
			__( 'Status', 'site-switchboard' )                   => (string) ( $status->label ?? $coupon['status'] ?? '' ),
			__( 'Discount type', 'site-switchboard' )            => (string) ( $types[ $type ] ?? $type ),
			__( 'Amount', 'site-switchboard' )                   => $amount,
			__( 'Expires', 'site-switchboard' )                  => str_replace( 'T', ' ', substr( (string) ( $coupon['expires'] ?? '' ), 0, 16 ) ),
			__( 'Usage limit', 'site-switchboard' )              => empty( $coupon['usage_limit'] ) ? '' : (string) $coupon['usage_limit'],
			__( 'Usage limit per customer', 'site-switchboard' ) => empty( $coupon['usage_limit_per_user'] ) ? '' : (string) $coupon['usage_limit_per_user'],
		);
		foreach ( array(
			'product_ids'                 => __( 'Products', 'site-switchboard' ),
			'excluded_product_ids'        => __( 'Excluded products', 'site-switchboard' ),
			'product_categories'          => __( 'Categories', 'site-switchboard' ),
			'excluded_product_categories' => __( 'Excluded categories', 'site-switchboard' ),
		) as $key => $label ) {
			$names = array();
			foreach ( (array) ( $coupon[ $key ] ?? array() ) as $id ) {
				if ( false !== strpos( $key, 'categories' ) ) {
					$term = get_term( (int) $id, 'product_cat' );
					$name = $term instanceof \WP_Term ? $term->name : '';
				} else {
					$name = get_the_title( (int) $id );
				}
				$names[] = '' === $name ? '#' . (int) $id : Support::text( $name ) . ' (#' . (int) $id . ')';
			}
			$fields[ $label ] = implode( ', ', $names );
		}
		$fields[ __( 'Allowed emails', 'site-switchboard' ) ] = self::flat( $coupon['email_restrictions'] ?? '' );

		$html = self::note( __( 'Created', 'site-switchboard' ) );
		foreach ( array_filter( $fields, 'strlen' ) as $label => $value ) {
			$html .= self::field_row( $label, '', $value );
		}
		return $html;
	}

	/**
	 * Meta values the journal kept only as a hash show as hidden.
	 *
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}
	 */
	private static function hide_secrets( array $before, array $after ): array {
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			$was = $before[ $key ] ?? null;
			$now = $after[ $key ] ?? null;
			if ( ! Journal::is_hashed( $was ) && ! Journal::is_hashed( $now ) ) {
				continue;
			}
			if ( null !== $was ) {
				$before[ $key ] = __( '(hidden)', 'site-switchboard' );
			}
			if ( null !== $now ) {
				$after[ $key ] = $was === $now ? __( '(hidden)', 'site-switchboard' ) : __( '(hidden, changed)', 'site-switchboard' );
			}
		}
		return array( $before, $after );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function option( string $name, $before, $after ): string {
		$old  = is_array( $before ) && ! empty( $before['exists'] ) ? self::pretty( $before['value'] ?? null ) : '';
		$new  = is_array( $after ) && ! empty( $after['exists'] ) ? self::pretty( $after['value'] ?? null ) : '';
		$html = '';
		if ( is_array( $before ) && empty( $before['exists'] ) ) {
			$html .= self::note( __( 'Option did not exist before.', 'site-switchboard' ) );
		}
		return $html . self::field_row( $name, $old, $new );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function elementor( $before, $after ): string {
		$change = Elementor::history( (array) $before, (array) $after );
		$html   = '';
		foreach ( $change['lines'] as $line ) {
			$html .= self::note( $line );
		}
		if ( $change['before'] || $change['after'] ) {
			$html .= self::field_row( __( 'Settings', 'site-switchboard' ), $change['before'] ? self::pretty( $change['before'] ) : '', $change['after'] ? self::pretty( $change['after'] ) : '' );
		}
		return '' !== $html ? $html : self::note( __( 'No visible difference.', 'site-switchboard' ) );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function imported( $before, $after ): string {
		$html = self::note( __( 'History imported from another plugin. Kept for reference; it cannot be undone from here.', 'site-switchboard' ) );
		if ( is_array( $before ) && is_array( $after ) ) {
			foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
				$old = $before[ $key ] ?? '';
				$new = $after[ $key ] ?? '';
				if ( $old !== $new ) {
					$html .= self::field_row( (string) $key, self::flat( $old ), self::flat( $new ) );
				}
			}
			return $html;
		}
		return $html . self::field_row( __( 'Data', 'site-switchboard' ), self::pretty( $before ), self::pretty( $after ) );
	}

	/**
	 * @param mixed $after
	 */
	private static function bridged( $after ): string {
		$after = is_array( $after ) ? $after : array();
		return self::note( __( 'Run by another plugin\'s tool. Recorded for reference; it cannot be undone from here.', 'site-switchboard' ) )
			. self::field_row( __( 'Input', 'site-switchboard' ), '', self::pretty( $after['input'] ?? null ) )
			. ( ! empty( $after['failed'] ) ? self::field_row( __( 'Failed with', 'site-switchboard' ), '', self::pretty( $after['error'] ?? null ) ) : self::field_row( __( 'Result', 'site-switchboard' ), '', self::pretty( $after['result'] ?? null ) ) );
	}

	/**
	 * @param array<string,mixed> $change
	 * @param mixed               $before
	 * @param mixed               $after
	 */
	private static function template( array $change, $before, $after ): string {
		$html = self::state( $before, $after );
		if ( null === $before && is_array( $after ) && Registry::PREFIX . 'update-template' === ( $change['ability'] ?? '' ) ) {
			$html = self::note( __( 'A customised copy of the theme file was saved.', 'site-switchboard' ) );
			$file = Packs::redact( Templates::theme_file( (string) $change['object_id'] ) );
			if ( null !== $file ) {
				$html  .= self::note( __( 'Compared with the theme file as it is now.', 'site-switchboard' ) );
				$before = $file + $after;
			}
		}
		$labels = array();
		foreach ( array( 'title', 'description', 'status', 'content' ) as $name ) {
			$labels[ $name ] = self::part_label( $name );
		}
		return $html . self::fields( $labels, $before, $after );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function global_styles( $before, $after ): string {
		$html = self::state( $before, $after );
		$old  = is_array( $before ) ? json_decode( (string) ( $before['content'] ?? '' ), true ) : array();
		$new  = is_array( $after ) ? json_decode( (string) ( $after['content'] ?? '' ), true ) : array();
		if ( ! is_array( $old ) || ! is_array( $new ) ) {
			return $html . self::fields( array( 'content' => self::part_label( 'content' ) ), $before, $after );
		}
		$changed = GlobalStyles::changed( Packs::redact( $old ), Packs::redact( $new ) );
		$rows    = '';
		foreach ( $changed as list( $path, $was, $now ) ) {
			$rows .= self::text_row( self::part_label( $path ), GlobalStyles::whole( $was ), GlobalStyles::whole( $now ) );
		}
		$hidden = count( GlobalStyles::changed( $old, $new ) ) - count( $changed );
		if ( $hidden > 0 ) {
			/* translators: %d: number of values */
			$rows .= self::note( sprintf( _n( '%d more changed value is hidden here.', '%d more changed values are hidden here.', $hidden, 'site-switchboard' ), $hidden ) );
		}
		return $html . ( '' !== $rows ? $rows : self::note( __( 'No visible difference.', 'site-switchboard' ) ) );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function term_seo( $before, $after ): string {
		$old    = is_array( $before ) ? (array) ( $before['entry'] ?? array() ) : array();
		$new    = is_array( $after ) ? (array) ( $after['entry'] ?? array() ) : array();
		$labels = TermSeo::labels();
		foreach ( array_keys( $old + $new ) as $key ) {
			$labels[ $key ] = $labels[ $key ] ?? (string) $key;
		}
		return self::fields( $labels, $old, $new );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	private static function state( $before, $after ): string {
		if ( null === $before && null !== $after ) {
			return self::note( __( 'Created', 'site-switchboard' ) );
		}
		return null !== $before && null === $after ? self::note( __( 'Removed', 'site-switchboard' ) ) : '';
	}

	/**
	 * A row for each field that differs.
	 *
	 * @param array<string,string> $labels
	 * @param mixed                $before
	 * @param mixed                $after
	 */
	private static function fields( array $labels, $before, $after ): string {
		$html = '';
		foreach ( $labels as $key => $label ) {
			$was = is_array( $before ) ? ( $before[ $key ] ?? null ) : null;
			$now = is_array( $after ) ? ( $after[ $key ] ?? null ) : null;
			$was = null === $was ? null : self::flat( $was );
			$now = null === $now ? null : self::flat( $now );
			if ( (string) $was !== (string) $now ) {
				$html .= self::text_row( $label, $was, $now );
			}
		}
		return '' !== $html ? $html : self::note( __( 'No visible difference.', 'site-switchboard' ) );
	}

	/**
	 * One named text before and after with nothing cut: short values side by
	 * side, others as the changed lines. Null is a text that isn't there,
	 * which reads differently from an empty one.
	 *
	 * @param string $same What to say when both sides read the same.
	 */
	public static function text_row( string $label, ?string $before, ?string $after, string $same = '' ): string {
		$old   = self::visible( (string) $before );
		$new   = self::visible( (string) $after );
		$notes = array();
		if ( '' === $old ) {
			$notes[] = null === $before ? __( 'Not set before.', 'site-switchboard' ) : __( 'Empty before.', 'site-switchboard' );
		}
		if ( '' === $new ) {
			$notes[] = null === $after ? __( 'Not set after.', 'site-switchboard' ) : __( 'Empty after.', 'site-switchboard' );
		}
		if ( ! $notes && $old === $new ) {
			$notes[] = '' !== $same ? $same : ( $before === $after ? __( 'No visible difference.', 'site-switchboard' ) : __( 'Only the line endings differ.', 'site-switchboard' ) );
		}
		$html = '<div class="site-switchboard-field"><div class="site-switchboard-field-label">' . esc_html( $label ) . '</div>' . ( $notes ? self::note( implode( ' ', $notes ) ) : '' );
		if ( $old !== $new ) {
			$html .= '<div class="site-switchboard-field-value">';
			if ( mb_strlen( $old ) < 50 && mb_strlen( $new ) < 50 && false === strpos( $old . $new, "\n" ) ) {
				$html .= implode(
					' <span aria-hidden="true">&rarr;</span> ',
					array_filter(
						array(
							'' === $old ? '' : '<del>' . esc_html( $old ) . '</del>',
							'' === $new ? '' : '<ins>' . esc_html( $new ) . '</ins>',
						)
					)
				);
			} else {
				$table = LineDiff::table( $old, $new );
				if ( false === strpos( $old . $new, "\n" ) ) {
					// There is only one line to be on.
					$table = (string) preg_replace( '#<tr class="site-switchboard-hunk">.*?</tr>#', '', $table );
				}
				$html .= '<div class="site-switchboard-text-change">' . $table . '</div>' . Screens::show_all( self::row_text( $table ) );
			}
			$html .= '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * The text as shown to a person: one kind of line ending, and characters
	 * that draw nothing written out.
	 */
	public static function visible( string $text ): string {
		$text   = ChangeText::lines( $text );
		$marked = SiteGuide::mark( $text );
		// Marking gives back nothing for text that isn't valid UTF-8.
		return '' === $marked ? $text : $marked;
	}

	/**
	 * A part of a template, pattern or style, named the way an approval names it.
	 */
	public static function part_label( string $name ): string {
		$labels = array(
			'title'       => __( 'Title', 'site-switchboard' ),
			'description' => __( 'Description', 'site-switchboard' ),
			'content'     => __( 'Content', 'site-switchboard' ),
			'excerpt'     => __( 'Excerpt', 'site-switchboard' ),
			'status'      => __( 'Status', 'site-switchboard' ),
			'slug'        => __( 'Slug', 'site-switchboard' ),
			'styles.css'  => __( 'Additional CSS', 'site-switchboard' ),
		);
		return $labels[ $name ] ?? $name;
	}

	private static function field_row( string $label, string $old, string $new ): string {
		$html = '<div class="site-switchboard-field"><div class="site-switchboard-field-label">' . esc_html( $label ) . '</div>';
		if ( '' === $old && '' === $new ) {
			$html .= '<div class="site-switchboard-field-value">' . esc_html__( '(empty)', 'site-switchboard' ) . '</div>';
		} elseif ( '' === $old || '' === $new ) {
			$html .= '<div class="site-switchboard-field-value">' . ( '' === $old ? '<ins>' . esc_html( self::clip( $new ) ) . '</ins>' : '<del>' . esc_html( self::clip( $old ) ) . '</del>' ) . '</div>';
		} elseif ( mb_strlen( $old ) < 50 && mb_strlen( $new ) < 50 && false === strpos( $old . $new, "\n" ) ) {
			$html .= '<div class="site-switchboard-field-value"><del>' . esc_html( $old ) . '</del> <span aria-hidden="true">&rarr;</span> <ins>' . esc_html( $new ) . '</ins></div>';
		} else {
			$diff  = wp_text_diff(
				$old,
				$new,
				array(
					'title_left'  => esc_html__( 'Before', 'site-switchboard' ),
					'title_right' => esc_html__( 'After', 'site-switchboard' ),
				)
			);
			$html .= '<div class="site-switchboard-field-value">' . ( '' !== $diff ? $diff : esc_html__( 'No visible difference.', 'site-switchboard' ) ) . '</div>';
		}
		return $html . '</div>';
	}

	private static function text_change( string $label, string $before, string $after ): string {
		$diff = LineDiff::table( $before, $after );
		return '<div class="site-switchboard-field"><div class="site-switchboard-field-label">' . esc_html( $label ) . '</div><div class="site-switchboard-field-value">'
			. ( '' !== $diff ? $diff : esc_html__( 'No visible difference.', 'site-switchboard' ) ) . '</div></div>';
	}

	private static function note( string $text ): string {
		return '<p class="site-switchboard-note">' . esc_html( $text ) . '</p>';
	}

	private static function label( string $key ): string {
		$labels = array(
			'post_title'   => __( 'Title', 'site-switchboard' ),
			'post_content' => __( 'Content', 'site-switchboard' ),
			'post_excerpt' => __( 'Excerpt', 'site-switchboard' ),
			'post_status'  => __( 'Status', 'site-switchboard' ),
			'post_name'    => __( 'Slug', 'site-switchboard' ),
		);
		return $labels[ $key ] ?? $key;
	}

	private static function clip( string $text ): string {
		return mb_strlen( $text ) > 600 ? mb_substr( $text, 0, 600 ) . '…' : $text;
	}

	/**
	 * @param mixed $value
	 */
	private static function flat( $value ): string {
		return is_scalar( $value ) ? (string) $value : self::pretty( $value );
	}

	/**
	 * @param mixed $value
	 */
	public static function pretty( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_string( $value ) ) {
			return $value;
		}
		return (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
