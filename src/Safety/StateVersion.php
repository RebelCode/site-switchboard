<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Revisions;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce;
use RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerceWrites;
use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * The state of the object a write targets, taken when an approval is asked
 * for and again when the approved call is repeated. An approval only covers
 * the object as the approver saw it: if the post was edited, the order
 * refunded or the price changed in between, the approval no longer applies
 * and the agent has to ask again.
 *
 * Pack abilities give a `state_version` callable; other plugins can answer
 * through the `site_switchboard_approval_state_version` filter. An empty version means
 * the ability doesn't track one. An error while reading the state is left to
 * the caller, because it is not the same as tracking none.
 */
final class StateVersion {

	private const POST_ABILITIES = array( 'update-post', 'replace-in-post' );

	/**
	 * @param array<string,mixed> $input
	 */
	public static function of( string $ability, array $input ): string {
		$version = Catalog::is_ours( $ability ) ? self::ours( $ability, $input ) : '';
		/**
		 * The version of the object a write would change, such as its modified
		 * time. An approval given for one version doesn't cover another.
		 *
		 * @param string              $version Empty when the ability tracks none.
		 * @param string              $ability Full ability name.
		 * @param array<string,mixed> $input   The call's input.
		 */
		$version = (string) apply_filters( 'site_switchboard_approval_state_version', $version, $ability, $input );
		return '' === $version ? '' : hash( 'sha256', $version );
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function ours( string $ability, array $input ): string {
		$short = substr( $ability, strlen( Registry::PREFIX ) );
		if ( in_array( $short, self::POST_ABILITIES, true ) ) {
			$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
			if ( 'replace-in-post' === $short ) {
				$fields = ! empty( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array( 'content' );
				$input  = array_fill_keys( array_map( 'strval', $fields ), true );
			}
			if ( null === $post ) {
				return '';
			}
			$version = 'post:' . $post->ID . ':' . Write::post_version( $post->ID, $input );
			if ( 'product' === $post->post_type && isset( $input['status'] ) && WooCommerce::active() ) {
				$version .= ':' . WooCommerceWrites::product_state(
					array(
						'product_id' => $post->ID,
						'status'     => $input['status'],
					)
				);
			}
			return $version;
		}
		if ( 'restore-revision' === $short ) {
			return Revisions::state( $input );
		}
		return Packs::state_version( $ability, $input );
	}
}
