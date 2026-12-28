<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Packs\Bundled\Elementor;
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
			'p'        => $class,
			'span'     => array(
				'class'       => true,
				'aria-hidden' => true,
			),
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
