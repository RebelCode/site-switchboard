<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Profiles;

defined( 'ABSPATH' ) || exit;

final class Presets {

	public const DEFAULT_PRESET = 'content-editor';
	public const FULL           = 'full-site';
	public const EDITORIAL      = 'editorial';

	public const THIRD_PARTY_ALL      = 'all';
	public const THIRD_PARTY_READONLY = 'readonly';
	public const THIRD_PARTY_NONE     = 'none';

	/**
	 * Tool presets are data: a name, a default role ceiling, and which
	 * abilities the connection may see and call. `allow` and `deny` hold
	 * ability names or `*` patterns; `third_party` covers abilities from other
	 * plugins. A profile can only narrow what the site-wide settings allow.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$deny_admin = array(
			'site-switchboard/list-users',
			'site-switchboard/get-user',
			'site-switchboard/get-settings',
			'site-switchboard/update-settings',
			'site-switchboard/list-plugins',
			'site-switchboard/list-themes',
			'site-switchboard/get-site-health',
			'site-switchboard/rest-read',
			'site-switchboard/list-rest-routes',
			'site-switchboard/get-error-log',
		);

		$presets = array(
			self::DEFAULT_PRESET => array(
				'label'       => __( 'Content editor', 'site-switchboard' ),
				'description' => __( 'Posts, pages, media, terms, menus, comments and SEO fields. No users, settings, plugins or themes.', 'site-switchboard' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array( 'site-switchboard/*' ),
				'deny'        => $deny_admin,
				'third_party' => self::THIRD_PARTY_READONLY,
			),
			self::EDITORIAL      => array(
				'label'       => __( 'Editorial', 'site-switchboard' ),
				'description' => __( 'Day-to-day editing for a content site: posts, pages, media, terms, menus, comments, revisions, find and replace in a post, Yoast SEO fields and primary terms, Yoast Premium redirects, ACF and custom fields, and Katina links. No users, settings, plugins, themes, WooCommerce or error logs.', 'site-switchboard' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array(
					'site-switchboard/get-site-info',
					'site-switchboard/get-site-guide',
					'site-switchboard/search',
					'site-switchboard/list-posts',
					'site-switchboard/get-post',
					'site-switchboard/get-post-blocks',
					'site-switchboard/create-post',
					'site-switchboard/update-post',
					'site-switchboard/update-post-blocks',
					'site-switchboard/replace-in-post',
					'site-switchboard/find-in-post',
					'site-switchboard/find-in-site',
					'site-switchboard/trash-post',
					'site-switchboard/restore-post',
					'site-switchboard/list-terms',
					'site-switchboard/create-term',
					'site-switchboard/update-term',
					'site-switchboard/list-media',
					'site-switchboard/get-media',
					'site-switchboard/upload-media',
					'site-switchboard/upload-media-from-url',
					'site-switchboard/create-upload-url',
					'site-switchboard/update-media',
					'site-switchboard/list-menus',
					'site-switchboard/add-menu-item',
					'site-switchboard/update-menu-item',
					'site-switchboard/delete-menu-item',
					'site-switchboard/create-menu',
					'site-switchboard/set-menu-location',
					'site-switchboard/list-comments',
					'site-switchboard/update-comment',
					'site-switchboard/moderate-comment',
					'site-switchboard/get-post-seo',
					'site-switchboard/update-post-seo',
					'site-switchboard/audit-seo',
					'site-switchboard/get-term-seo',
					'site-switchboard/update-term-seo',
					'site-switchboard/list-acf-field-groups',
					'site-switchboard/get-acf-fields',
					'site-switchboard/update-acf-fields',
					'site-switchboard/get-post-meta',
					'site-switchboard/update-post-meta',
					'site-switchboard/list-revisions',
					'site-switchboard/restore-revision',
					'site-switchboard/list-redirects',
					'site-switchboard/create-redirect',
				),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_NONE,
			),
			'read-only'          => array(
				'label'       => __( 'Read only', 'site-switchboard' ),
				'description' => __( 'Reads content and fields. Cannot change anything.', 'site-switchboard' ),
				'ceiling'     => 'editor',
				'readonly'    => true,
				'allow'       => array( 'site-switchboard/*' ),
				'deny'        => $deny_admin,
				'third_party' => self::THIRD_PARTY_READONLY,
			),
			'seo'                => array(
				'label'       => __( 'SEO', 'site-switchboard' ),
				'description' => __( 'Reads posts and edits their custom fields, SEO fields and ACF values.', 'site-switchboard' ),
				'ceiling'     => 'editor',
				'readonly'    => false,
				'allow'       => array(
					'site-switchboard/get-site-info',
					'site-switchboard/get-site-guide',
					'site-switchboard/list-posts',
					'site-switchboard/get-post',
					'site-switchboard/search',
					'site-switchboard/find-in-post',
					'site-switchboard/find-in-site',
					'site-switchboard/list-terms',
					'site-switchboard/get-post-meta',
					'site-switchboard/update-post-meta',
					'site-switchboard/get-post-seo',
					'site-switchboard/update-post-seo',
					'site-switchboard/audit-seo',
					'site-switchboard/get-term-seo',
					'site-switchboard/update-term-seo',
					'site-switchboard/list-acf-field-groups',
					'site-switchboard/get-acf-fields',
					'site-switchboard/update-acf-fields',
				),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_NONE,
			),
			self::FULL           => array(
				'label'       => __( 'Full site (admin)', 'site-switchboard' ),
				'description' => __( 'Every tool the site allows, limited only by the role ceiling and the site-wide settings.', 'site-switchboard' ),
				'ceiling'     => 'administrator',
				'readonly'    => false,
				'allow'       => array( '*' ),
				'deny'        => array(),
				'third_party' => self::THIRD_PARTY_ALL,
			),
		);

		/**
		 * Filters the tool presets offered for connection profiles.
		 *
		 * @param array<string,array<string,mixed>> $presets Keyed by preset slug.
		 */
		$filtered = apply_filters( 'site_switchboard_profile_presets', $presets );

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $slug => $preset ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || ! is_array( $preset ) ) {
				continue;
			}
			$clean[ $slug ] = array(
				'label'       => (string) ( $preset['label'] ?? $slug ),
				'description' => (string) ( $preset['description'] ?? '' ),
				'ceiling'     => sanitize_key( (string) ( $preset['ceiling'] ?? 'editor' ) ),
				'readonly'    => ! empty( $preset['readonly'] ),
				'allow'       => self::strings( $preset['allow'] ?? array() ),
				'deny'        => self::strings( $preset['deny'] ?? array() ),
				'third_party' => in_array( $preset['third_party'] ?? '', array( self::THIRD_PARTY_ALL, self::THIRD_PARTY_READONLY, self::THIRD_PARTY_NONE ), true ) ? (string) $preset['third_party'] : self::THIRD_PARTY_NONE,
			);
		}
		return $clean;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function get( string $slug ): ?array {
		$all = self::all();
		return $all[ $slug ] ?? null;
	}

	public static function exists( string $slug ): bool {
		return null !== self::get( $slug );
	}

	/**
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function strings( $value ): array {
		return array_values( array_filter( array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ), static fn( $item ) => '' !== $item ) );
	}
}
