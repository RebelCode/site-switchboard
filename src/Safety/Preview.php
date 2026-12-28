<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Patterns;
use RebelCode\SiteSwitchboard\Abilities\PostPreview;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Revisions;
use RebelCode\SiteSwitchboard\Abilities\WritePreview;
use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * A dry run of a write that waits for approval: what it will do, worked out
 * from reads only when the approval is created and stored on the approval
 * row. Packs describe their own writes through a `preview` callable; other
 * plugins' abilities, and third-party pack abilities without one, get their
 * label, description, annotations and the input with secrets scrubbed. A tool
 * registered to run another plugin's ability can ask for that preview through
 * `site_switchboard_preview_source`.
 *
 * Shape: kind, title, facts (label and value pairs), lists (label and items)
 * and code (preformatted text), as a person reads it on the Approvals screen.
 * When contact details are masked for the agent, `masked` holds the title,
 * facts and lists it and the approval emails get instead. text() turns either
 * into the short form returned to the agent.
 */
final class Preview {

	private const TEXT_MAX = 900;

	/**
	 * @param array<string,mixed> $input
	 * @return array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string,masked?:array<string,mixed>}|null
	 */
	public static function build( string $ability, array $input ): ?array {
		$masked = self::describe( $ability, $input );
		if ( null === $masked || Redact::shares_contact_details() ) {
			return $masked;
		}
		$preview = Redact::unmasked(
			static function () use ( $ability, $input ): ?array {
				return self::describe( $ability, $input );
			}
		);
		if ( null === $preview ) {
			return $masked;
		}
		$masked['code'] = '';
		return array_merge( $preview, array( 'code' => '' ) ) === $masked ? $preview : $preview + array( 'masked' => $masked );
	}

	/**
	 * What of a preview an agent or an email may hold.
	 *
	 * @param array<string,mixed> $preview
	 * @return array<string,mixed>
	 */
	public static function masked( array $preview ): array {
		return (array) Redact::personal( $preview['masked'] ?? $preview, array(), true );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string}|null
	 */
	private static function describe( string $ability, array $input ): ?array {
		try {
			$source = '';
			if ( Catalog::is_ours( $ability ) ) {
				/**
				 * Names the ability a tool runs on another plugin's behalf, so
				 * its approval shows that ability's label, description, plugin
				 * and input.
				 *
				 * @param string              $source  Empty unless a filter names one.
				 * @param string              $ability The tool waiting for approval.
				 * @param array<string,mixed> $input
				 */
				$source = (string) apply_filters( 'site_switchboard_preview_source', '', $ability, $input );
			}
			$raw = '' !== $source ? self::bridged( $source, $input ) : null;
			if ( null !== $raw ) {
				return self::normalize( $raw );
			}
			$raw = null;
			if ( Catalog::is_ours( $ability ) ) {
				$raw = Registry::PREFIX . 'restore-revision' === $ability ? Revisions::preview( $input ) : Packs::preview( $ability, $input );
				$raw = $raw ?? Patterns::preview( $ability, $input ) ?? PostPreview::build( $ability, $input ) ?? WritePreview::build( $ability, $input );
			}
			if ( null === $raw && ( ! Catalog::is_ours( $ability ) || Packs::is_third_party_ability( $ability ) ) ) {
				$raw = self::bridged( $ability, $input );
			}
		} catch ( \Throwable $e ) {
			// A preview is a courtesy; failing to build one must not stop the approval request.
			return null;
		}
		return self::normalize( $raw );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function bridged( string $ability, array $input ): ?array {
		$object = function_exists( 'wp_has_ability' ) && wp_has_ability( $ability ) ? Catalog::ability( $ability ) : null;
		if ( null === $object ) {
			return null;
		}
		$meta        = $object->get_meta();
		$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
		$flags       = array();
		foreach ( $annotations as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$flags[] = $key . ': ' . ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : ( null === $value ? 'null' : (string) $value ) );
			}
		}
		$truncated = false;
		$clean     = Journal::scrub( $input, $truncated );
		$facts     = array(
			array( __( 'Tool', 'site-switchboard' ), $ability ),
			array( __( 'Plugin', 'site-switchboard' ), (string) strtok( $ability, '/' ) ),
			array( __( 'Description', 'site-switchboard' ), (string) $object->get_description() ),
			array( __( 'Kind', 'site-switchboard' ), Catalog::ability_is_destructive( $object ) ? __( 'Destructive, or does not say otherwise', 'site-switchboard' ) : __( 'Changes data, not marked destructive', 'site-switchboard' ) ),
			array( __( 'Undo', 'site-switchboard' ), __( 'Another plugin makes this change, so it can\'t be undone.', 'site-switchboard' ) ),
		);
		if ( $truncated ) {
			$facts[] = array( __( 'Input', 'site-switchboard' ), __( 'Long values are shortened below.', 'site-switchboard' ) );
		}
		return array(
			'kind'  => 'bridged',
			'title' => (string) $object->get_label(),
			'facts' => $facts,
			'lists' => array( array( __( 'Annotations', 'site-switchboard' ), $flags ? $flags : array( __( 'None', 'site-switchboard' ) ) ) ),
			'code'  => (string) wp_json_encode( $clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
	}

	/**
	 * Adds the size of a call that exceeds the allowance left to its preview.
	 *
	 * @param array<string,mixed>|null $preview
	 * @param int                      $left    What the session had left, or PHP_INT_MAX when only a session grant limited it.
	 * @return array<string,mixed>
	 */
	public static function with_batch( ?array $preview, int $writes, int $left ): array {
		if ( isset( $preview['masked'] ) ) {
			$preview['masked'] = self::with_batch( $preview['masked'], $writes, $left );
		}
		$preview          = $preview ?? array(
			'kind'  => 'batch',
			'title' => __( 'Changes many items in one call', 'site-switchboard' ),
		);
		$preview['facts'] = (array) ( $preview['facts'] ?? array() );
		array_unshift(
			$preview['facts'],
			array(
				__( 'Items', 'site-switchboard' ),
				sprintf(
					/* translators: %d: number of items the call changes */
					_n( '%d item', '%d items', max( 1, $writes - 1 ), 'site-switchboard' ),
					max( 1, $writes - 1 )
				),
			),
			array(
				__( 'Allowance', 'site-switchboard' ),
				$left < PHP_INT_MAX
					? sprintf(
						/* translators: 1: number of changes the call makes, 2: changes the session has left */
						__( 'Exceeds the remaining allowance: %1$d changes, %2$d left in this session. Needs a one-off approval.', 'site-switchboard' ),
						$writes,
						$left
					)
					: __( 'Exceeds what is left of the low-risk session approval. Needs a one-off approval.', 'site-switchboard' ),
			)
		);
		return self::normalize( $preview ) ?? $preview;
	}

	/**
	 * Accepts facts and lists either as keyed arrays or as [label, value] pairs.
	 *
	 * @param mixed $raw
	 * @return array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string}|null
	 */
	public static function normalize( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$facts = array();
		foreach ( (array) ( $raw['facts'] ?? array() ) as $fact ) {
			if ( ! is_array( $fact ) ) {
				continue;
			}
			$label = (string) ( $fact['label'] ?? $fact[0] ?? '' );
			$value = $fact['value'] ?? $fact[1] ?? '';
			if ( '' !== $label && is_scalar( $value ) ) {
				$facts[] = array(
					'label' => $label,
					'value' => (string) $value,
				);
			}
		}
		$lists = array();
		foreach ( (array) ( $raw['lists'] ?? array() ) as $list ) {
			if ( ! is_array( $list ) ) {
				continue;
			}
			$label = (string) ( $list['label'] ?? $list[0] ?? '' );
			$items = array_values( array_map( 'strval', array_filter( (array) ( $list['items'] ?? $list[1] ?? array() ), 'is_scalar' ) ) );
			if ( '' !== $label ) {
				$lists[] = array(
					'label' => $label,
					'items' => $items,
				);
			}
		}
		$preview = array(
			'kind'  => sanitize_key( (string) ( $raw['kind'] ?? '' ) ),
			'title' => (string) ( $raw['title'] ?? '' ),
			'facts' => $facts,
			'lists' => $lists,
			'code'  => is_string( $raw['code'] ?? null ) ? $raw['code'] : '',
		);
		$masked  = self::normalize( $raw['masked'] ?? null );
		if ( null !== $masked ) {
			$preview['masked'] = $masked;
		}
		return '' === $preview['title'] && ! $facts && ! $lists && '' === $preview['code'] ? null : $preview;
	}

	/**
	 * @return array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string}|null
	 */
	public static function decode( string $stored ): ?array {
		return '' === $stored ? null : self::normalize( json_decode( $stored, true ) );
	}

	/**
	 * The short form for the agent: title, facts and lists on one line each.
	 * The pretty-printed input stays on the approvals screen, the agent sent it.
	 *
	 * @param array<string,mixed>|null $preview
	 * @param int                      $max     Longest text returned; 0 returns all of it.
	 */
	public static function text( ?array $preview, int $max = self::TEXT_MAX ): string {
		if ( null === $preview ) {
			return '';
		}
		$lines = array();
		if ( '' !== $preview['title'] ) {
			$lines[] = $preview['title'];
		}
		foreach ( $preview['facts'] as $fact ) {
			$lines[] = $fact['label'] . ': ' . $fact['value'];
		}
		foreach ( $preview['lists'] as $list ) {
			$lines[] = $list['label'] . ': ' . ( $list['items'] ? implode( '; ', $list['items'] ) : __( 'none', 'site-switchboard' ) );
		}
		$text = implode( "\n", $lines );
		return $max > 0 && mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '… ' . __( '[shortened: the whole summary is on the Approvals screen]', 'site-switchboard' ) : $text;
	}
}
