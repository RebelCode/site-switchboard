<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;

defined( 'ABSPATH' ) || exit;

/**
 * A stored approval request as a person is shown it: secrets blanked, with a
 * note of where, so the screen, the email and the choice of approvals agree on
 * whether part of it is hidden.
 */
final class Shown {

	private const LABELS = array( 'name', 'key', 'option', 'option_name', 'meta_key', 'setting' );
	private const VALUES = array( 'value', 'option_value', 'meta_value' );

	/**
	 * @param array<string,mixed> $row An approval row.
	 * @return array{input:mixed,preview:?array<string,mixed>,raw_input:mixed,raw_preview:?array<string,mixed>,hidden:array<int,string>} `hidden` names each part with something blanked; empty when all is shown.
	 */
	public static function request( array $row ): array {
		$stored = (string) ( $row['input'] ?? '' );
		$raw    = json_decode( $stored, true );
		if ( null === $raw && 'null' !== $stored ) {
			$raw = $stored;
		}
		$input  = self::scrub( $raw );
		$hidden = array();
		self::compare( $raw, $input, '', $hidden );

		$raw_preview = Preview::decode( (string) ( $row['preview'] ?? '' ) );
		if ( SiteGuide::shows_in_full( (string) ( $row['ability'] ?? '' ), $raw, $raw_preview ) ) {
			$input         = $raw;
			$input['text'] = SiteGuide::mark( (string) $input['text'] );
			return array(
				'input'       => $input,
				'preview'     => $raw_preview,
				'raw_input'   => $raw,
				'raw_preview' => $raw_preview,
				'hidden'      => array(),
			);
		}
		$preview     = null === $raw_preview ? null : self::scrub( $raw_preview );
		if ( $preview !== $raw_preview ) {
			$hidden[] = __( 'the summary of what it will do', 'site-switchboard' );
		}

		return array(
			'input'       => $input,
			'preview'     => $preview,
			'raw_input'   => $raw,
			'raw_preview' => $raw_preview,
			'hidden'      => $hidden,
		);
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public static function partly_hidden( array $row ): bool {
		return array() !== self::request( $row )['hidden'];
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function scrub( $value ) {
		$truncated = false;
		return Journal::scrub( $value, $truncated, 0, 0 );
	}

	/**
	 * Name every place where scrubbing changed the input. A blanked value in a
	 * name and value pair is listed with all the names beside it, unblanked,
	 * so one that looks secret can't stand in for the one actually written to.
	 *
	 * @param mixed             $raw
	 * @param mixed             $clean
	 * @param array<int,string> $hidden
	 */
	private static function compare( $raw, $clean, string $path, array &$hidden ): void {
		if ( $raw === $clean ) {
			return;
		}
		if ( ! is_array( $raw ) || ! is_array( $clean ) ) {
			$hidden[] = '' === $path ? __( 'the whole input', 'site-switchboard' ) : $path;
			return;
		}

		$labels = array();
		foreach ( self::VALUES as $value ) {
			if ( ! array_key_exists( $value, $raw ) || $raw[ $value ] === $clean[ $value ] ) {
				continue;
			}
			foreach ( self::LABELS as $label ) {
				if ( isset( $raw[ $label ] ) && is_string( $raw[ $label ] ) ) {
					$labels[ $label ] = $label . ' = ' . mb_substr( Redact::mask( $raw[ $label ] ), 0, 100 );
				}
			}
		}

		foreach ( $raw as $key => $item ) {
			// A name shown beside the value it labels isn't hidden, even if the input block blanks it.
			if ( isset( $labels[ $key ] ) && Redact::mask( (string) $item ) === $item ) {
				continue;
			}
			$child = '' === $path ? (string) $key : $path . '.' . $key;
			if ( $labels && in_array( $key, self::VALUES, true ) && $item !== $clean[ $key ] ) {
				/* translators: 1: argument name, 2: the names given beside it, such as "option = admin_email" */
				$hidden[] = sprintf( __( '%1$s (in the same entry: %2$s)', 'site-switchboard' ), $child, implode( ', ', $labels ) );
				continue;
			}
			self::compare( $item, $clean[ $key ], $child, $hidden );
		}
	}
}
