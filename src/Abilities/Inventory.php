<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class Inventory {

	public static function register(): void {
		Support::register(
			'list-plugins',
			array(
				'label'       => __( 'List plugins', 'site-switchboard' ),
				'description' => __( 'List installed plugins with version, active state and whether an update is available. Read only.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => Support::with_list_props(
					array(
						'status' => array(
							'type' => 'string',
							'enum' => array( 'all', 'active', 'inactive' ),
						),
					)
				),
				'exec'        => array( __CLASS__, 'list_plugins' ),
				'perm'        => static function (): bool {
					return current_user_can( 'activate_plugins' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'list-themes',
			array(
				'label'       => __( 'List themes', 'site-switchboard' ),
				'description' => __( 'List installed themes with version and which one is active. Read only.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'properties'  => Support::list_props(),
				'exec'        => array( __CLASS__, 'list_themes' ),
				'perm'        => static function (): bool {
					return current_user_can( 'switch_themes' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'get-site-health',
			array(
				'label'       => __( 'Get site health', 'site-switchboard' ),
				'description' => __( 'Run the WordPress Site Health checks that finish within one request and summarize the result: counts by status and the items that need attention.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_SITE,
				'exec'        => array( __CLASS__, 'site_health' ),
				'perm'        => static function (): bool {
					return current_user_can( 'view_site_health_checks' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'search',
			array(
				'label'       => __( 'Search content', 'site-switchboard' ),
				'description' => __( 'Search across all public post types. Returns id, title, type, status and link for each match.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'query'      => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'post_types' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'limit'      => Support::list_props()['limit'],
					'page'       => Support::list_props()['page'],
				),
				'required'    => array( 'query' ),
				'exec'        => array( __CLASS__, 'search' ),
				'perm'        => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_plugins( $input = null ): array {
		$input   = Support::arr( $input );
		$updates = get_site_transient( 'update_plugins' );
		$rows    = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $file => $data ) {
			$active = is_plugin_active( $file );
			$status = $input['status'] ?? 'all';
			if ( ( 'active' === $status && ! $active ) || ( 'inactive' === $status && $active ) ) {
				continue;
			}
			$rows[] = array(
				'file'             => $file,
				'name'             => $data['Name'],
				'version'          => $data['Version'],
				'active'           => $active,
				'update_available' => is_object( $updates ) && isset( $updates->response[ $file ] ),
			);
		}
		list( $limit, $page ) = Support::paging( $input );
		return Support::page_result( array_slice( $rows, ( $page - 1 ) * $limit, $limit ), count( $rows ), $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_themes( $input = null ): array {
		$active = get_stylesheet();
		$rows   = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$rows[] = array(
				'slug'    => $slug,
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
				'active'  => $slug === $active,
				'parent'  => $theme->parent() ? $theme->parent()->get_stylesheet() : '',
			);
		}
		list( $limit, $page ) = Support::paging( Support::arr( $input ) );
		return Support::page_result( array_slice( $rows, ( $page - 1 ) * $limit, $limit ), count( $rows ), $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function site_health( $input = null ): array {
		// The direct Site Health tests call these admin functions without loading their files.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( ! function_exists( 'wp_check_php_version' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		}
		$health = \WP_Site_Health::get_instance();
		$counts = array(
			'good'        => 0,
			'recommended' => 0,
			'critical'    => 0,
		);
		$issues = array();
		$tests  = \WP_Site_Health::get_tests();
		foreach ( $tests['direct'] as $id => $test ) {
			$callable = $test['test'];
			if ( is_string( $callable ) && ! is_callable( $callable ) ) {
				$callable = array( $health, 'get_test_' . $callable );
			}
			if ( ! is_callable( $callable ) ) {
				continue;
			}
			$result = call_user_func( $callable );
			if ( ! is_array( $result ) || ! isset( $result['status'] ) ) {
				continue;
			}
			$status = (string) $result['status'];
			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}
			if ( 'good' !== $status ) {
				$issues[] = array(
					'test'        => (string) $id,
					'label'       => Support::text( (string) ( $result['label'] ?? '' ) ),
					'status'      => $status,
					'description' => wp_trim_words( Support::text( (string) ( $result['description'] ?? '' ) ), 40 ),
				);
			}
		}
		return array(
			'counts' => $counts,
			'issues' => $issues,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function search( $input = null ): array {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$public = get_post_types( array( 'public' => true ) );
		$types  = $public;
		if ( ! empty( $input['post_types'] ) ) {
			$types = array_values( array_intersect( array_map( 'sanitize_key', (array) $input['post_types'] ), $public ) );
		}
		$query = Posts::editable_query(
			array(
				'post_type'      => $types ?: array( 'post' ),
				'post_status'    => 'any',
				's'              => sanitize_text_field( (string) $input['query'] ),
				'posts_per_page' => $limit,
				'paged'          => $page,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = array(
					'id'     => $post->ID,
					'title'  => $post->post_title,
					'type'   => $post->post_type,
					'status' => $post->post_status,
					'link'   => (string) get_permalink( $post ),
				);
			}
		}
		return Support::page_result( $items, (int) $query->found_posts, $limit, $page );
	}
}
