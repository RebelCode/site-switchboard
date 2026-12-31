<?php

defined( 'ABSPATH' ) || exit;

// Easy MCP AI tool name (without the wp_ prefix) => array( ability, plugin group, provisional ).
// Several tools can share one ability; it is switched off only when every tool behind it is off.
// Provisional abilities are still being built, so their names may change.

$site_switchboard_map = array(
	'get_post'              => array( 'get-post' ),
	'get_post_full'         => array( 'get-post' ),
	'get_page'              => array( 'get-post' ),
	'list_posts'            => array( 'list-posts' ),
	'list_pages'            => array( 'list-posts' ),
	'search_posts'          => array( 'list-posts' ),
	'search'                => array( 'search' ),
	'create_post'           => array( 'create-post' ),
	'create_page'           => array( 'create-post' ),
	'update_post'           => array( 'update-post' ),
	'update_page'           => array( 'update-post' ),
	'delete_post'           => array( 'trash-post' ),
	'delete_page'           => array( 'trash-post' ),

	'list_cpt_items'        => array( 'list-posts' ),
	'get_cpt_item'          => array( 'get-post' ),
	'create_cpt_item'       => array( 'create-post' ),
	'update_cpt_item'       => array( 'update-post' ),
	'delete_cpt_item'       => array( 'trash-post' ),

	'replace_in_post'       => array( 'replace-in-post', null, true ),
	'find_in_post'          => array( 'find-in-post' ),
	'find_in_site'          => array( 'find-in-site' ),
	'get_post_meta'         => array( 'get-post-meta', null, true ),
	'update_post_meta'      => array( 'update-post-meta', null, true ),
	'get_post_blocks'       => array( 'get-post-blocks', null, true ),
	'update_post_blocks'    => array( 'update-post-blocks', null, true ),
	'acf_list_field_groups' => array( 'list-acf-field-groups', 'acf', true ),
	'acf_get_fields'        => array( 'get-acf-fields', 'acf', true ),
	'acf_update_fields'     => array( 'update-acf-fields', 'acf', true ),
	'yoast_get_post_seo'    => array( 'get-post-seo', 'yoast-seo', true ),
	'yoast_update_post_seo' => array( 'update-post-seo', 'yoast-seo', true ),
	'list_revisions'        => array( 'list-revisions' ),
	'rest_read'             => array( 'rest-read', null, true ),
	'rest_routes'           => array( 'list-rest-routes', null, true ),

	'get_media'             => array( 'get-media' ),
	'list_media'            => array( 'list-media' ),
	'update_media'          => array( 'update-media' ),
	'upload_media'          => array( 'upload-media' ),
	'upload_media_from_url' => array( 'upload-media-from-url' ),

	'list_terms'            => array( 'list-terms' ),
	'list_categories'       => array( 'list-terms' ),
	'list_tags'             => array( 'list-terms' ),
	'create_term'           => array( 'create-term' ),
	'create_category'       => array( 'create-term' ),
	'create_tag'            => array( 'create-term' ),
	'update_term'           => array( 'update-term' ),
	'update_category'       => array( 'update-term' ),
	'update_tag'            => array( 'update-term' ),

	'list_menus'            => array( 'list-menus' ),
	'create_menu_item'      => array( 'add-menu-item' ),
	'update_menu_item'      => array( 'update-menu-item' ),
	'delete_menu_item'      => array( 'delete-menu-item' ),

	'list_comments'         => array( 'list-comments' ),
	'update_comment'        => array( 'update-comment' ),
	'approve_comment'       => array( 'moderate-comment' ),
	'unapprove_comment'     => array( 'moderate-comment' ),
	'spam_comment'          => array( 'moderate-comment' ),
	'unspam_comment'        => array( 'moderate-comment' ),
	'trash_comment'         => array( 'moderate-comment' ),
	'untrash_comment'       => array( 'moderate-comment' ),

	'list_users'            => array( 'list-users' ),
	'get_user'              => array( 'get-user' ),

	'get_site_settings'     => array( 'get-settings' ),
	'update_site_settings'  => array( 'update-settings' ),
	'get_site_health'       => array( 'get-site-health' ),
	'get_site_info'         => array( 'get-site-info' ),
	'ability_core_get_site_info' => array( 'get-site-info' ),
	'get_error_log'         => array( 'get-error-log' ),
	'list_plugins'          => array( 'list-plugins' ),
	'list_themes'           => array( 'list-themes' ),
);

$site_switchboard_prefix = 'site-switchboard/';
$site_switchboard_out    = array();
foreach ( $site_switchboard_map as $site_switchboard_tool => $site_switchboard_entry ) {
	$site_switchboard_out[ $site_switchboard_tool ] = array(
		'ability'     => $site_switchboard_prefix . $site_switchboard_entry[0],
		'group'       => $site_switchboard_entry[1] ?? null,
		'provisional' => ! empty( $site_switchboard_entry[2] ),
	);
}

return $site_switchboard_out;
