<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Abilities\Comments;
use RebelCode\SiteSwitchboard\Abilities\Media;
use RebelCode\SiteSwitchboard\Abilities\Menus;
use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Revisions;
use RebelCode\SiteSwitchboard\Abilities\SiteSettings;
use RebelCode\SiteSwitchboard\Abilities\Terms;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Abilities\WritePreview;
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
 * Where WritePreview draws the card, the approval is bound to the card too,
 * so it covers everything the approver read. A bulk change is bound by the
 * token of its preview.
 *
 * Pack abilities give a `state_version` callable; other plugins can answer
 * through the `site_switchboard_approval_state_version` filter. An empty version means
 * the ability doesn't track one. An error while reading the state is left to
 * the caller, because it is not the same as tracking none.
 */
final class StateVersion {

	private const POST_ABILITIES = array( 'update-post', 'replace-in-post', 'update-post-blocks', 'update-post-meta', 'trash-post', 'restore-post' );

	/**
	 * @param array<string,mixed> $input
	 */
	public static function of( string $ability, array $input ): string {
		$version = Catalog::is_ours( $ability ) ? self::ours( $ability, $input ) : '';
		$card    = Redact::unmasked(
			static function () use ( $ability, $input ): ?array {
				return WritePreview::build( $ability, $input );
			}
		);
		if ( null !== $card ) {
			$version .= '|card:' . Write::exact( $card );
		}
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
			} elseif ( 'update-post-blocks' === $short ) {
				$input = array( 'content' => true );
			}
			if ( null === $post ) {
				return '';
			}
			$version = 'post:' . $post->ID . ':' . Write::post_version( $post->ID, in_array( $short, array( 'trash-post', 'restore-post' ), true ) ? null : $input );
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
		switch ( $short ) {
			case 'restore-revision':
				return Revisions::state( $input );
			case 'update-menu-item':
			case 'delete-menu-item':
				return Menus::item_state( $input );
			case 'update-term':
				return Write::exact( Terms::snapshot( (int) ( $input['term_id'] ?? 0 ) ) );
			case 'moderate-comment':
			case 'update-comment':
				return Comments::version( (int) ( $input['comment_id'] ?? 0 ) );
			case 'update-media':
				return Write::exact( Media::snapshot( (int) ( $input['media_id'] ?? 0 ) ) );
			case 'update-settings':
				return Write::exact( array_intersect_key( SiteSettings::values(), $input ) );
		}
		return Packs::state_version( $ability, $input );
	}
}
