<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * How much one write can hurt. The tier decides which approvals a session
 * grant can stand in for; whether a call needs approval at all is still up to
 * the approval mode and the caller's destructive and forced flags.
 *
 * - low: a non-destructive write by one of our own or a bundled pack's
 *   abilities to an object this plugin journals and can undo, such as drafts,
 *   meta, SEO fields, terms and menus. The only tier a session grant covers.
 * - destructive: deleting, trashing, publishing or unpublishing, editing live
 *   content when the profile asks for that, and pack writes nothing can undo.
 *   Approved one call at a time; an unattended run may cover it.
 * - always: calls the caller forces through approval, such as refunds, order
 *   status changes, search-replace and other plugins' destructive abilities,
 *   and destructive abilities of third-party packs. No session grant covers
 *   them. A forced call also ignores unattended runs; a third-party pack's
 *   destructive call that isn't forced can still run inside one, as the pack
 *   API documents.
 * - bridged: another plugin's non-destructive write, including abilities a
 *   third-party pack registers under our prefix, whose writes we can't vouch
 *   are journaled or reversible. Approved one call at a time; destructive
 *   ones are `always`.
 *
 * Tiers are derived per call, never stored as a setting. The approvals table
 * keeps the tier a request was made under, and session grants name the tier
 * they cover (see Grants).
 */
final class Tier {

	public const LOW         = 'low';
	public const DESTRUCTIVE = 'destructive';
	public const ALWAYS      = 'always';
	public const BRIDGED     = 'bridged';

	public static function classify( string $ability, bool $destructive, bool $always_approve ): string {
		if ( $always_approve ) {
			return self::ALWAYS;
		}
		if ( '' !== $ability && ( ! Catalog::is_ours( $ability ) || Packs::is_third_party_ability( $ability ) ) ) {
			return $destructive ? self::ALWAYS : self::BRIDGED;
		}
		return $destructive ? self::DESTRUCTIVE : self::LOW;
	}

	/**
	 * How much scrutiny an approval under this tier got. An approval covers a
	 * repeat of its call only under the same or a lower rank. Requests stored
	 * before tiers rank as destructive.
	 */
	public static function rank( string $tier ): int {
		$ranks = array(
			self::LOW         => 0,
			self::BRIDGED     => 1,
			self::DESTRUCTIVE => 2,
			self::ALWAYS      => 3,
		);
		return $ranks[ $tier ] ?? $ranks[ self::DESTRUCTIVE ];
	}

	public static function session_grantable( string $tier ): bool {
		return self::LOW === $tier;
	}

	public static function label( string $tier ): string {
		$labels = array(
			self::LOW         => __( 'Low-risk edit', 'site-switchboard' ),
			self::DESTRUCTIVE => __( 'Destructive change', 'site-switchboard' ),
			self::ALWAYS      => __( 'Always asks', 'site-switchboard' ),
			self::BRIDGED     => __( 'Another plugin\'s change', 'site-switchboard' ),
		);
		return $labels[ $tier ] ?? '';
	}
}
