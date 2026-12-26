<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

final class Registry {

	public const PREFIX = 'site-switchboard/';

	public const CATEGORY_CONTENT = 'site-switchboard-content';
	public const CATEGORY_MEDIA   = 'site-switchboard-media';
	public const CATEGORY_SITE    = 'site-switchboard-site';
	public const CATEGORY_USERS   = 'site-switchboard-users';
	public const CATEGORY_SAFETY  = 'site-switchboard-safety';

	public static function boot(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		Write::boot();
		Restore::boot();
		Packs::boot();
	}

	public static function register_categories(): void {
		$categories = array(
			self::CATEGORY_CONTENT => array( __( 'Content', 'site-switchboard' ), __( 'Posts, pages, terms, menus and comments.', 'site-switchboard' ) ),
			self::CATEGORY_MEDIA   => array( __( 'Media', 'site-switchboard' ), __( 'The media library.', 'site-switchboard' ) ),
			self::CATEGORY_SITE    => array( __( 'Site', 'site-switchboard' ), __( 'Site information, settings, plugins and themes.', 'site-switchboard' ) ),
			self::CATEGORY_USERS   => array( __( 'Users', 'site-switchboard' ), __( 'Site users.', 'site-switchboard' ) ),
			self::CATEGORY_SAFETY  => array( __( 'Safety', 'site-switchboard' ), __( 'Change history, undo and approvals.', 'site-switchboard' ) ),
		);

		foreach ( $categories as $slug => $labels ) {
			if ( wp_has_ability_category( $slug ) ) {
				continue;
			}
			wp_register_ability_category(
				$slug,
				array(
					'label'       => $labels[0],
					'description' => $labels[1],
				)
			);
		}
	}

	public static function register_abilities(): void {
		/**
		 * Filters the ability classes this plugin registers. Each class has a
		 * static `register()` method.
		 *
		 * @param array<int,class-string> $classes
		 */
		$classes = (array) apply_filters(
			'site_switchboard_ability_classes',
			array(
				GetSiteInfo::class,
				UpdatePost::class,
				Posts::class,
				Media::class,
				Terms::class,
				Menus::class,
				Comments::class,
				Users::class,
				SiteSettings::class,
				Inventory::class,
				ReplaceInPost::class,
				FindInPost::class,
				FindInSite::class,
				PostMeta::class,
				Revisions::class,
				Blocks::class,
				RestRead::class,
				ErrorLog::class,
			)
		);

		foreach ( $classes as $class ) {
			if ( is_string( $class ) && is_callable( array( $class, 'register' ) ) ) {
				call_user_func( array( $class, 'register' ) );
			}
		}

		Packs::register_abilities();
	}

	/**
	 * Annotation block in both the WordPress and MCP spellings.
	 *
	 * @return array<string,bool>
	 */
	public static function annotations( bool $readonly, bool $destructive, bool $idempotent ): array {
		return array(
			'readonly'        => $readonly,
			'destructive'     => $destructive,
			'idempotent'      => $idempotent,
			'readOnlyHint'    => $readonly,
			'destructiveHint' => $destructive,
			'idempotentHint'  => $idempotent,
		);
	}
}
