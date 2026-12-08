<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

defined( 'ABSPATH' ) || exit;

final class GetSiteInfo {

	public const NAME = 'site-switchboard/get-site-info';

	public static function register(): void {
		$registered = wp_register_ability(
			self::NAME,
			array(
				'label'               => __( 'Get site info', 'site-switchboard' ),
				'description'         => __( 'Basic facts about this WordPress site: name, address, language, timezone, WordPress and PHP versions (for administrators), active theme and permalink structure. Call this first to orient yourself.', 'site-switchboard' ),
				'category'            => Registry::CATEGORY_SITE,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'name'                => array( 'type' => 'string' ),
						'description'         => array( 'type' => 'string' ),
						'url'                 => array( 'type' => 'string' ),
						'admin_url'           => array( 'type' => 'string' ),
						'language'            => array( 'type' => 'string' ),
						'timezone'            => array( 'type' => 'string' ),
						'wordpress_version'   => array( 'type' => 'string' ),
						'php_version'         => array( 'type' => 'string' ),
						'theme'               => array( 'type' => 'string' ),
						'permalink_structure' => array( 'type' => 'string' ),
						'multisite'           => array( 'type' => 'boolean' ),
						'plugin_version'      => array( 'type' => 'string' ),
						'tool_list_notice'    => array( 'type' => 'string' ),
						'pack_skills'         => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'pack'     => array( 'type' => 'string' ),
									'label'    => array( 'type' => 'string' ),
									'guidance' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
				'meta'                => array(
					'annotations'  => Registry::annotations( true, false, true ),
					'show_in_rest' => false,
					'mcp'          => array(
						'public' => false,
						'type'   => 'tool',
					),
				),
			)
		);
		Support::claim( $registered );
	}

	/**
	 * @param mixed $input
	 */
	public static function permission( $input = null ): bool {
		return current_user_can( 'read' );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function execute( $input = null ): array {
		$theme = wp_get_theme();

		$info = array(
			'name'                => (string) get_bloginfo( 'name' ),
			'description'         => (string) get_bloginfo( 'description' ),
			'url'                 => home_url( '/' ),
			'admin_url'           => admin_url(),
			'language'            => get_locale(),
			'timezone'            => wp_timezone_string(),
			'wordpress_version'   => (string) get_bloginfo( 'version' ),
			'php_version'         => PHP_VERSION,
			'theme'               => (string) $theme->get( 'Name' ),
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'multisite'           => is_multisite(),
			'plugin_version'      => SITE_SWITCHBOARD_VERSION,
		);
		if ( ! current_user_can( 'manage_options' ) ) {
			unset( $info['wordpress_version'], $info['php_version'] );
		}
		$skills = Packs::skills();
		if ( $skills ) {
			$info['pack_skills'] = $skills;
		}
		if ( Gate::session_is_stale() ) {
			$info['tool_list_notice'] = __( 'The tools on this site have changed since your client last loaded its tool list. Your client needs to refresh its tool list (reconnect the server or start a new conversation) to see the current tools.', 'site-switchboard' );
		}
		return $info;
	}
}
