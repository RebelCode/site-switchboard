<?php

declare( strict_types=1 );

use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'site_switchboard_get_pack_tags' ) ) {
	/**
	 * Tags of pack abilities, keyed by full ability name.
	 *
	 * @return array<string,array<int,string>>
	 */
	function site_switchboard_get_pack_tags(): array {
		return Packs::tags();
	}
}

if ( ! function_exists( 'site_switchboard_record_change' ) ) {
	/**
	 * Records a change in the history, for an execute ability that changes
	 * things itself. Returns the change id.
	 *
	 * @param mixed $before State before the change, null when the object was created.
	 * @param mixed $after  State after the change, null when it was deleted.
	 */
	function site_switchboard_record_change( string $ability, string $object_type, string $object_id, $before, $after ): int {
		return Write::record( $ability, $object_type, $object_id, $before, $after );
	}
}
