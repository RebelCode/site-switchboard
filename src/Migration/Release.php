<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Release {

	/**
	 * The allowlisted abilities the Schema Gate holds now, which a run would
	 * release. Syncs the hold first, as allowed() does.
	 *
	 * @param array<int,string> $names
	 * @return array<int,string>
	 */
	public static function held( array $names ): array {
		$names = array_values( array_unique( array_filter( $names, 'is_string' ) ) );
		if ( ! $names ) {
			return array();
		}
		Server::candidate_tools();
		return array_values( array_intersect( Settings::all()['held_abilities'], $names ) );
	}

	/**
	 * Plan rows and a note naming each ability a run releases from the hold.
	 *
	 * @param array<int,string> $held
	 * @return array{items:array<int,array{label:string,from:string,to:string,state:string}>,notes:array<int,string>}
	 */
	public static function plan_lines( array $held ): array {
		$items = array();
		foreach ( $held as $name ) {
			$items[] = array(
				'label' => $name,
				'from'  => __( 'held for review', 'site-switchboard' ),
				'to'    => __( 'released', 'site-switchboard' ),
				'state' => 'change',
			);
		}
		return array(
			'items' => $items,
			/* translators: %s: comma-separated ability names */
			'notes' => $held ? array( sprintf( __( 'Released from hold: %s. They are on the source\'s allowlist, so the Schema Gate stops holding them for your review.', 'site-switchboard' ), implode( ', ', $held ) ) ) : array(),
		);
	}

	/**
	 * Takes abilities the source had on its allowlist out of the Schema Gate's
	 * hold, and marks them as already seen so a later sync doesn't hold them
	 * again.
	 *
	 * @param array<int,string> $names
	 * @return array<int,string> The names that were held.
	 */
	public static function allowed( array $names ): array {
		$names = array_values( array_unique( array_filter( $names, 'is_string' ) ) );
		if ( ! $names ) {
			return array();
		}
		Server::candidate_tools();
		$settings = Settings::all();
		$released = array_values( array_intersect( $settings['held_abilities'], $names ) );
		Settings::update(
			array(
				'held_abilities'  => array_values( array_diff( $settings['held_abilities'], $names ) ),
				'known_abilities' => array_values( array_unique( array_merge( $settings['known_abilities'], $names ) ) ),
			)
		);
		return $released;
	}
}
