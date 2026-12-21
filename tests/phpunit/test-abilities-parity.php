<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\ErrorLog;
use RebelCode\SiteSwitchboard\Abilities\PostMeta;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Settings;

class Test_Abilities_Parity extends AbilitiesTestCase {

	private const BLOCKS = "<!-- wp:paragraph -->\n<p>Hello old world</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:group {\"className\":\"box\"} -->\n<div class=\"wp-block-group box\"><!-- wp:paragraph -->\n<p>Inner old text</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->";

	private function blocks_post( array $extra = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_title' => 'Old title', 'post_content' => self::BLOCKS ), $extra ) );
	}

	public function test_replace_literal_reports_hits_and_undo_restores(): void {
		$id     = $this->blocks_post();
		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'new', 'expected_count' => 2 ) ) );
		$this->assertSame( 2, $result['replaced'] );
		$this->assertSame( 2, $result['fields']->content['count'] );
		$this->assertStringContainsString( 'Hello old world', $result['fields']->content['hits'][0] );
		$this->assertStringContainsString( 'Hello new world', get_post( $id )->post_content );
		$this->assertStringNotContainsString( 'old', get_post( $id )->post_content );

		$this->assertJournaled( $result, 'post', 'replace-in-post' );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( self::BLOCKS, get_post( $id )->post_content );
	}

	public function test_replace_expected_count_mismatch_and_dry_run_change_nothing(): void {
		$id      = $this->blocks_post();
		$changes = $this->count_rows( 'changes' );
		$wrong   = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'x', 'expected_count' => 5 ) );
		$this->assertWPError( $wrong );
		$this->assertSame( 'site_switchboard_count_mismatch', $wrong->get_error_code() );
		$dry = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'x', 'dry_run' => true ) ) );
		$this->assertSame( 2, $dry['replaced'] );
		$this->assertSame( self::BLOCKS, get_post( $id )->post_content );
		$this->assertSame( $changes, $this->count_rows( 'changes' ) );
	}

	public function test_replace_regex_title_and_excerpt_and_case(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
		$id = $this->blocks_post( array( 'post_excerpt' => 'Old excerpt' ) );
		$this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '(Hello|Inner) old', 'replace' => '$1 fresh', 'regex' => true ) ) );
		$this->assertStringContainsString( 'Inner fresh text', get_post( $id )->post_content );

		$result = $this->assertOk( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'New', 'fields' => array( 'title', 'excerpt' ), 'case_sensitive' => false ) ) );
		$this->assertSame( 2, $result['replaced'] );
		$this->assertSame( 'New title', get_post( $id )->post_title );
		$this->assertSame( 'New excerpt', get_post( $id )->post_excerpt );
	}

	public function test_replace_refuses_unsafe_patterns_and_block_breaking_edits(): void {
		$id = $this->blocks_post();
		foreach ( array( '(a+)+$', '(.*)*x', '(?R)', '(unclosed' ) as $pattern ) {
			$this->assertWPError( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => $pattern, 'replace' => 'x', 'regex' => true ) ), $pattern );
		}
		$broken = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '<!-- /wp:paragraph -->', 'replace' => '' ) );
		$this->assertWPError( $broken );
		$this->assertSame( 'site_switchboard_breaks_blocks', $broken->get_error_code() );
		$this->assertSame( self::BLOCKS, get_post( $id )->post_content );
		$this->assertWPError( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => '' ) ) );
	}

	public function test_replace_needs_edit_rights_and_approval_on_live_posts(): void {
		$id = $this->blocks_post( array( 'post_status' => 'publish' ) );
		$this->assertDeniedFor( 'subscriber', 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'x' ) );
		$this->assertDeniedFor( 'contributor', 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'x' ) );
		wp_set_current_user( $this->admin_id );
		$this->require_approval();
		$blocked = $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'old', 'replace' => 'x' ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( self::BLOCKS, get_post( $id )->post_content );
		$this->assertTrue( wp_get_ability( 'site-switchboard/replace-in-post' )->get_meta()['annotations']['destructive'] );
	}

	public function test_post_meta_read_write_delete_undo(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'color', 'red' );
		update_post_meta( $id, '_internal', 'x' );
		update_post_meta( $id, 'api_key', 'sk_live_abcdef' );
		update_post_meta( $id, 'long', str_repeat( 'a', 5000 ) );

		$all = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) );
		$this->assertSame( 'red', $all['meta']->color );
		$this->assertFalse( isset( $all['meta']->_internal ) );
		$this->assertFalse( isset( $all['meta']->api_key ) );
		$this->assertSame( array( 'long' ), $all['truncated'] );
		$this->assertSame( 2000, strlen( $all['meta']->long ) );

		$this->assertWPError( $this->run_ability( 'get-post-meta', array( 'post_id' => $id, 'keys' => array( '_internal' ) ) ) );
		$this->assertWPError( $this->run_ability( 'get-post-meta', array( 'post_id' => $id, 'keys' => array( 'api_key' ) ) ) );
		$one = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id, 'keys' => array( 'color', 'missing' ) ) ) );
		$this->assertNull( $one['meta']->missing );

		register_post_meta( 'post', 'size', array( 'type' => 'array', 'single' => true ) );
		$result = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'color' => 'blue', 'size' => array( 1, 2 ), 'long' => null ) ) ) );
		unregister_post_meta( 'post', 'size' );
		$this->assertSame( 'blue', get_post_meta( $id, 'color', true ) );
		$this->assertSame( array( 1, 2 ), get_post_meta( $id, 'size', true ) );
		$this->assertSame( '', get_post_meta( $id, 'long', true ) );
		$this->assertJournaled( $result, 'post', 'update-post-meta' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'red', get_post_meta( $id, 'color', true ) );
		$this->assertSame( '', get_post_meta( $id, 'size', true ) );
		$this->assertSame( 5000, strlen( get_post_meta( $id, 'long', true ) ) );
	}

	public function test_post_meta_refuses_protected_secret_and_denied_callers(): void {
		$id = self::factory()->post->create();
		foreach ( array( '_edit_lock', 'password_hash', 'my_token', 'AUTH_KEY', 'client-secret' ) as $key ) {
			$this->assertWPError( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( $key => 'x' ) ) ), $key );
		}
		$this->assertTrue( PostMeta::looks_secret( 'stripe_api_key' ) );
		$this->assertFalse( PostMeta::looks_secret( 'author_name' ) );
		$this->assertFalse( PostMeta::looks_secret( 'passage' ) );

		add_filter(
			'site_switchboard_post_meta_allowed_keys',
			static function () {
				return array( '_allowed_internal' );
			}
		);
		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( '_allowed_internal' => 'ok' ) ) ) );

		register_post_meta( 'post', '_exposed', array( 'show_in_rest' => true, 'single' => true, 'type' => 'string', 'auth_callback' => '__return_true' ) );
		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( '_exposed' => 'ok' ) ) ) );

		$this->assertDeniedFor( 'subscriber', 'get-post-meta', array( 'post_id' => $id ) );
		$this->assertDeniedFor( 'subscriber', 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'a' => 'b' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array() ) ) );
	}

	public function test_meta_delete_needs_approval(): void {
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $id, 'color', 'red' );
		$this->require_approval();
		$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'color' => 'green' ) ) ) );
		$blocked = $this->run_ability( 'update-post-meta', array( 'post_id' => $id, 'meta' => array( 'color' => null ) ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );
		$this->assertSame( 'green', get_post_meta( $id, 'color', true ) );
	}

	public function test_get_blocks_is_compact_and_addressable(): void {
		$id  = $this->blocks_post();
		$out = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id ) ) );
		$this->assertSame( 3, $out['total'], 'the blank line between blocks counts as an index' );
		$this->assertCount( 2, $out['blocks'] );
		$this->assertSame( array( 0, 2 ), array_column( $out['blocks'], 'index' ) );
		$this->assertSame( 'core/paragraph', $out['blocks'][0]['blockName'] );
		$this->assertSame( '<p>Hello old world</p>', $out['blocks'][0]['innerHTML'] );
		$this->assertSame( array( 'className' => 'box' ), $out['blocks'][1]['attrs'] );
		$this->assertSame( '<p>Inner old text</p>', $out['blocks'][1]['innerBlocks'][0]['innerHTML'] );

		$flat = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id, 'depth' => 1 ) ) );
		$this->assertSame( 1, $flat['blocks'][1]['innerBlocks'] );

		$inner = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id, 'path' => array( 2, 0 ) ) ) );
		$this->assertSame( 'core/paragraph', $inner['block']['blockName'] );
		$this->assertWPError( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id, 'path' => array( 9 ) ) ) );
		$this->assertDeniedFor( 'subscriber', 'get-post-blocks', array( 'post_id' => $id ) );
	}

	public function test_update_one_block_by_path_and_undo(): void {
		$id     = $this->blocks_post();
		$result = $this->assertOk(
			$this->run_ability(
				'update-post-blocks',
				array(
					'post_id' => $id,
					'path'    => array( 2, 0 ),
					'block'   => array(
						'blockName' => 'core/paragraph',
						'attrs'     => array( 'align' => 'center' ),
						'innerHTML' => '<p class="has-text-align-center">Changed</p>',
					),
				)
			)
		);
		$content = get_post( $id )->post_content;
		$this->assertStringContainsString( '<!-- wp:paragraph {"align":"center"} -->', $content );
		$this->assertStringContainsString( 'Changed', $content );
		$this->assertStringContainsString( 'Hello old world', $content );
		$this->assertStringContainsString( 'wp-block-group box', $content );
		$blocks = parse_blocks( $content );
		$this->assertSame( 'core/group', $blocks[2]['blockName'] );
		$this->assertSame( 'core/paragraph', $blocks[2]['innerBlocks'][0]['blockName'] );

		$this->assertJournaled( $result, 'post', 'update-post-blocks' );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( self::BLOCKS, get_post( $id )->post_content );
	}

	public function test_replace_whole_block_list_is_destructive_and_validated(): void {
		$id = $this->blocks_post();
		$this->assertWPError( $this->run_ability( 'update-post-blocks', array( 'post_id' => $id ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'path' => array( 0 ), 'blocks' => array() ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'blocks' => array( array( 'blockName' => 'Not A Block' ) ) ) ) );
		$this->assertWPError(
			$this->run_ability(
				'update-post-blocks',
				array(
					'post_id' => $id,
					'blocks'  => array( array( 'blockName' => 'core/group', 'innerBlocks' => array( array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>x</p>' ) ) ) ),
				)
			),
			'inner blocks need innerContent'
		);
		$this->assertWPError( $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'path' => array( 7 ), 'block' => array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>x</p>' ) ) ) );

		$this->assertDeniedFor( 'subscriber', 'update-post-blocks', array( 'post_id' => $id, 'blocks' => array() ) );
		wp_set_current_user( $this->admin_id );
		$this->require_approval();
		$blocked = $this->run_ability( 'update-post-blocks', array( 'post_id' => $id, 'blocks' => array( array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>Only</p>' ) ) ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_approval_required', $blocked->get_error_code() );

		$this->trust_all();
		$result = $this->assertOk(
			$this->run_ability(
				'update-post-blocks',
				array(
					'post_id' => $id,
					'blocks'  => array(
						array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>Only</p>' ),
						array(
							'blockName'    => 'core/group',
							'innerHTML'    => '<div class="wp-block-group"></div>',
							'innerContent' => array( '<div class="wp-block-group">', null, '</div>' ),
							'innerBlocks'  => array( array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>Nested</p>' ) ),
						),
					),
				)
			)
		);
		$this->assertSame( 2, $result['blocks'] );
		$parsed = parse_blocks( get_post( $id )->post_content );
		$this->assertSame( 'core/group', $parsed[ count( $parsed ) - 1 ]['blockName'] );
		$this->assertSame( '<p>Nested</p>', trim( $parsed[ count( $parsed ) - 1 ]['innerBlocks'][0]['innerHTML'] ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( self::BLOCKS, get_post( $id )->post_content );
	}

	public function test_custom_post_type_uses_its_own_capabilities(): void {
		register_post_type(
			'ssw_book',
			array(
				'label'           => 'Books',
				'public'          => false,
				'show_ui'         => true,
				'show_in_rest'    => true,
				'capability_type' => array( 'ssw_book', 'site_switchboard_books' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor', 'custom-fields' ),
			)
		);
		foreach ( array( 'edit_site_switchboard_books', 'edit_published_site_switchboard_books', 'edit_others_site_switchboard_books', 'publish_site_switchboard_books', 'read_private_site_switchboard_books', 'delete_site_switchboard_books', 'delete_others_site_switchboard_books', 'delete_published_site_switchboard_books', 'delete_private_site_switchboard_books', 'edit_private_site_switchboard_books' ) as $cap ) {
			get_role( 'administrator' )->add_cap( $cap );
		}
		wp_get_current_user()->get_role_caps();

		$created = $this->assertOk( $this->run_ability( 'create-post', array( 'post_type' => 'ssw_book', 'title' => 'Dune' ) ) );
		$this->assertSame( 'ssw_book', get_post_type( $created['id'] ) );
		$list = $this->assertOk( $this->run_ability( 'list-posts', array( 'post_type' => 'ssw_book' ) ) );
		$this->assertSame( 'Dune', $list['items'][0]['title'] );
		$this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $created['id'] ) ) );
		$this->assertOk( $this->run_ability( 'update-post', array( 'post_id' => $created['id'], 'title' => 'Dune 2' ) ) );
		$meta = $this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $created['id'], 'meta' => array( 'isbn' => '123' ) ) ) );
		$this->assertSame( '123', get_post_meta( $created['id'], 'isbn', true ) );
		$this->assertSame( 'Dune 2', get_post( $created['id'] )->post_title );
		$trashed = $this->assertOk( $this->run_ability( 'trash-post', array( 'post_id' => $created['id'], 'post_type' => 'ssw_book' ) ) );
		$this->assertSame( 'trash', get_post_status( $created['id'] ) );

		$other = self::factory()->post->create( array( 'post_type' => 'ssw_book' ) );
		$this->assertDeniedFor( 'editor', 'list-posts', array( 'post_type' => 'ssw_book' ) );
		$this->assertDeniedFor( 'editor', 'create-post', array( 'post_type' => 'ssw_book', 'title' => 'x' ) );
		$this->assertDeniedFor( 'editor', 'update-post', array( 'post_id' => $other, 'title' => 'x' ) );
		$this->assertDeniedFor( 'editor', 'get-post', array( 'post_id' => $other ) );
		$this->assertDeniedFor( 'editor', 'trash-post', array( 'post_id' => $other ) );
		$this->assertDeniedFor( 'editor', 'replace-in-post', array( 'post_id' => $other, 'find' => 'a', 'replace' => 'b' ) );

		$this->assertWPError( $this->run_ability( 'create-post', array( 'post_type' => 'nav_menu_item', 'title' => 'x' ) ) );
		$this->assertTrue( isset( $meta['change_id'] ) && isset( $trashed['change_id'] ) );
		unregister_post_type( 'ssw_book' );
		foreach ( array( 'edit_site_switchboard_books', 'edit_published_site_switchboard_books', 'edit_others_site_switchboard_books', 'publish_site_switchboard_books', 'read_private_site_switchboard_books', 'delete_site_switchboard_books', 'delete_others_site_switchboard_books', 'delete_published_site_switchboard_books', 'delete_private_site_switchboard_books', 'edit_private_site_switchboard_books' ) as $cap ) {
			get_role( 'administrator' )->remove_cap( $cap );
		}
	}

	public function test_rest_read_uses_the_callers_permissions(): void {
		$id   = self::factory()->post->create( array( 'post_title' => 'Visible', 'post_status' => 'publish' ) );
		$draft = self::factory()->post->create( array( 'post_title' => 'Secret draft', 'post_status' => 'draft' ) );

		$one = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts/' . $id, 'params' => array( '_fields' => 'id,title' ) ) ) );
		$this->assertSame( 200, $one['status'] );
		$this->assertSame( $id, $one['data']['id'] );
		$this->assertArrayNotHasKey( '_links', $one['data'] );

		$list = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts?per_page=1', 'params' => array( '_fields' => 'id' ) ) ) );
		$this->assertCount( 1, $list['data'] );
		$this->assertGreaterThanOrEqual( 1, $list['total'] );

		$this->as_role( 'contributor' );
		$hidden = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts/' . $draft ) ) );
		$this->assertGreaterThanOrEqual( 400, $hidden['status'] );

		foreach ( array( '/site-switchboard/v1/anything', '/wp/v2/users/1/application-passwords', '/wp/v2/users/me/application-passwords', '/oauth/token', '/mcp/mcp-adapter-default-server', '/wp/v2/../site-switchboard/v1', '/' ) as $route ) {
			$this->assertWPError( $this->run_ability( 'rest-read', array( 'route' => $route ) ), $route );
		}
		$this->assertDeniedFor( 'subscriber', 'rest-read', array( 'route' => '/wp/v2/posts' ) );
	}

	public function test_rest_read_caps_response_size_and_honours_the_filter(): void {
		self::factory()->post->create_many( 3, array( 'post_content' => str_repeat( 'x', 40000 ), 'post_status' => 'publish' ) );
		$big = $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts', 'params' => array( 'per_page' => 3, 'context' => 'edit' ) ) );
		$this->assertWPError( $big );
		$this->assertSame( 'site_switchboard_response_too_large', $big->get_error_code() );

		add_filter(
			'site_switchboard_rest_read_route_allowed',
			static function ( $allowed, $route ) {
				return 0 === strpos( $route, '/wp/v2/posts' ) ? false : $allowed;
			},
			10,
			2
		);
		$this->assertWPError( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts' ) ) );
		$this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/types' ) ) );
	}

	public function test_list_rest_routes_is_compact_and_hides_refused_routes(): void {
		$ns = $this->assertOk( $this->run_ability( 'list-rest-routes' ) );
		$this->assertContains( 'wp/v2', $ns['namespaces'] );
		$this->assertNotContains( 'site-switchboard', $ns['namespaces'] );

		$routes = $this->assertOk( $this->run_ability( 'list-rest-routes', array( 'namespace' => 'wp/v2', 'search' => 'posts', 'limit' => 3 ) ) );
		$this->assertLessThanOrEqual( 3, count( $routes['routes'] ) );
		$this->assertGreaterThan( 3, $routes['total'] );
		$this->assertContains( 'GET', $routes['routes'][0]['methods'] );
		foreach ( $routes['routes'] as $row ) {
			$this->assertStringContainsString( 'posts', $row['route'] );
		}
		$own = $this->assertOk( $this->run_ability( 'list-rest-routes', array( 'namespace' => 'site-switchboard/v1' ) ) );
		$this->assertSame( 0, $own['total'] );
		$this->assertDeniedFor( 'subscriber', 'list-rest-routes' );
	}

	public function test_error_log_is_admin_only_tailed_and_redacted(): void {
		$file = wp_tempnam( 'site-switchboard-log' );
		$log  = $file . '.log';
		rename( $file, $log );
		$lines = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$lines[] = "[07-Nov-2026 10:00:{$i} UTC] PHP Notice: line {$i} in " . ABSPATH . 'wp-content/plugins/x/y.php';
		}
		$lines[] = '[x] request failed Authorization: Bearer abcdef0123456789abcdef and api_key=sk_live_ABCDEFGH12345678 at https://user:hunter2@example.com/?token=zzz999';
		$lines[] = '[x] password => "p4ssw0rd!" ok';
		file_put_contents( $log, implode( "\n", $lines ) . "\n" );
		add_filter(
			'site_switchboard_error_log_path',
			static function () use ( $log ) {
				return $log;
			}
		);

		$out  = $this->assertOk( $this->run_ability( 'get-error-log', array( 'lines' => 4 ) ) );
		$text = implode( "\n", $out['lines'] );
		$this->assertCount( 4, $out['lines'] );
		foreach ( array( 'abcdef0123456789', 'sk_live_ABCDEFGH', 'hunter2', 'zzz999', 'p4ssw0rd' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
		$this->assertStringContainsString( '[redacted]', $text );

		$notices = $this->assertOk( $this->run_ability( 'get-error-log', array( 'lines' => 200, 'search' => 'Notice' ) ) );
		$this->assertCount( 30, $notices['lines'] );
		$this->assertStringContainsString( '{ABSPATH}/wp-content/plugins/x/y.php', $notices['lines'][0] );
		$this->assertStringNotContainsString( ABSPATH, $notices['lines'][0] );
		$this->assertSame( array(), $this->assertOk( $this->run_ability( 'get-error-log', array( 'search' => 'hunter2' ) ) )['lines'] );

		$this->assertDeniedFor( 'editor', 'get-error-log' );
		wp_set_current_user( $this->admin_id );

		remove_all_filters( 'site_switchboard_error_log_path' );
		add_filter(
			'site_switchboard_error_log_path',
			static function () use ( $file ) {
				return $file;
			}
		);
		$this->assertWPError( $this->run_ability( 'get-error-log' ), 'a file that is not a .log is refused' );
		add_filter(
			'site_switchboard_error_log_path',
			static function () {
				return '';
			},
			20
		);
		$this->assertWPError( $this->run_ability( 'get-error-log' ) );
		unlink( $log );
		$this->assertTrue( method_exists( ErrorLog::class, 'redact' ) );
	}

	public function test_acf_fields_read_write_undo_for_post_and_term(): void {
		$this->grant_network_power();
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'ACF is installed in the test site' );
		acf_add_local_field_group(
			array(
				'key'      => 'group_site-switchboard',
				'title'    => 'Site Switchboard fields',
				'fields'   => array(
					array( 'key' => 'field_site_switchboard_sub', 'label' => 'Subtitle', 'name' => 'subtitle', 'type' => 'text' ),
					array( 'key' => 'field_site_switchboard_rating', 'label' => 'Rating', 'name' => 'rating', 'type' => 'number' ),
					array( 'key' => 'field_site_switchboard_flavours', 'label' => 'Flavours', 'name' => 'flavours', 'type' => 'checkbox', 'choices' => array( 'a' => 'A', 'b' => 'B' ) ),
				),
				'location' => array(
					array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ),
					array( array( 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ) ),
					array( array( 'param' => 'user_form', 'operator' => '==', 'value' => 'all' ) ),
				),
			)
		);

		$groups = $this->assertOk( $this->run_ability( 'list-acf-field-groups' ) );
		$mine   = array_values( array_filter( $groups['groups'], static function ( $g ) {
			return 'group_site-switchboard' === $g['key'];
		} ) );
		$this->assertSame( array( 'subtitle', 'rating', 'flavours' ), array_column( $mine[0]['fields'], 'name' ) );

		$id = self::factory()->post->create();
		update_field( 'field_site_switchboard_sub', 'Before', $id );

		$read = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'post_id' => $id ) ) );
		$this->assertSame( 'Before', $read['values']->subtitle );
		$named = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'post_id' => $id, 'fields' => array( 'rating' ) ) ) );
		$this->assertEmpty( $named['values']->rating );

		$result = $this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'subtitle' => 'After', 'rating' => 4, 'flavours' => array( 'a', 'b' ) ) ) ) );
		$this->assertSame( 'After', get_field( 'subtitle', $id ) );
		$this->assertSame( array( 'a', 'b' ), get_field( 'flavours', $id, false ) );
		$this->assertSame( 'field_site_switchboard_rating', get_post_meta( $id, '_rating', true ) );
		$row = $this->assertJournaled( $result, 'acf', 'update-acf-fields' );
		$this->assertSame( (string) $id, $row['object_id'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'Before', get_field( 'subtitle', $id ) );
		$this->assertFalse( metadata_exists( 'post', $id, 'rating' ) );
		$this->assertFalse( metadata_exists( 'post', $id, 'flavours' ) );

		$again = $this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'subtitle' => 'Newer' ) ) ) );
		update_field( 'field_site_switchboard_sub', 'Edited by hand', $id );
		$this->assertFalse( Journal::undo_change( $again['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );

		$term = self::factory()->category->create();
		$t    = $this->assertOk( $this->run_ability( 'update-acf-fields', array( 'term_id' => $term, 'values' => array( 'subtitle' => 'Term sub' ) ) ) );
		$this->assertSame( 'Term sub', get_field( 'subtitle', 'term_' . $term ) );
		$this->assertSame( 'Term sub', $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'term_id' => $term ) ) )['values']->subtitle );
		$this->assertTrue( Journal::undo_change( $t['change_id'] ) );
		$this->assertFalse( metadata_exists( 'term', $term, 'subtitle' ) );

		// User profiles are not a target, for an administrator either; rows from versions that allowed them are not restored.
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'user_id' => $user, 'values' => array( 'subtitle' => 'User sub' ) ) ) );
		$this->assertWPError( $this->run_ability( 'get-acf-fields', array( 'user_id' => $user ) ) );
		$this->assertFalse( \RebelCode\SiteSwitchboard\Abilities\CustomFieldGroups::restore( false, 'user_' . $user, array( 'subtitle' => 'x' ) ) );
		$this->assertFalse( metadata_exists( 'user', $user, 'subtitle' ) );

		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'not_a_field' => 'x' ) ) ) );
		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'term_id' => $term, 'values' => array( 'subtitle' => 'x' ) ) ) );
		$this->assertWPError( $this->run_ability( 'get-acf-fields', array() ) );

		$this->assertDeniedFor( 'subscriber', 'get-acf-fields', array( 'post_id' => $id ) );
		$this->assertDeniedFor( 'subscriber', 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'subtitle' => 'x' ) ) );
		$this->assertDeniedFor( 'subscriber', 'list-acf-field-groups' );
		$this->assertDeniedFor( 'author', 'update-acf-fields', array( 'term_id' => $term, 'values' => array( 'subtitle' => 'x' ) ) );
	}

	public function test_acf_only_reaches_fields_of_groups_that_apply_to_the_target(): void {
		acf_add_local_field_group(
			array(
				'key'      => 'group_site_switchboard_post',
				'title'    => 'Posts only',
				'fields'   => array(
					array( 'key' => 'field_site_switchboard_p_sub', 'label' => 'P', 'name' => 'post_sub', 'type' => 'text' ),
					array( 'key' => 'field_site_switchboard_p_tok', 'label' => 'T', 'name' => 'service_token', 'type' => 'text' ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_site_switchboard_page',
				'title'    => 'Pages only',
				'fields'   => array( array( 'key' => 'field_site_switchboard_pg', 'label' => 'Pg', 'name' => 'page_only', 'type' => 'text' ) ),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
			)
		);
		$post = self::factory()->post->create();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $post, 'rogue_meta', 'private value' );
		update_post_meta( $post, 'service_token', 'abc123' );
		update_post_meta( $page, 'page_only', 'p' );

		foreach ( array( 'rogue_meta', '_edit_lock', 'page_only', 'service_token' ) as $name ) {
			$this->assertWPError( $this->run_ability( 'get-acf-fields', array( 'post_id' => $post, 'fields' => array( $name ) ) ), 'read ' . $name );
		}
		$all = $this->assertOk( $this->run_ability( 'get-acf-fields', array( 'post_id' => $post ) ) );
		$this->assertFalse( isset( $all['values']->rogue_meta ) );
		$this->assertFalse( isset( $all['values']->service_token ) );

		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'post_id' => $post, 'values' => array( 'page_only' => 'x' ) ) ), 'group for pages only' );
		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'post_id' => $post, 'values' => array( 'service_token' => 'x' ) ) ) );
		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'post_id' => $post, 'values' => array( 'rogue_meta' => 'x' ) ) ) );
		$this->assertFalse( metadata_exists( 'post', $post, '_page_only' ) );
		$this->assertSame( 'abc123', get_post_meta( $post, 'service_token', true ) );
		$this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $page, 'values' => array( 'page_only' => 'ok' ) ) ) );
		$this->assertSame( 'ok', get_field( 'page_only', $page ) );
		$this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $post, 'values' => array( 'post_sub' => 'ok' ) ) ) );

		$term = self::factory()->category->create();
		acf_add_local_field_group(
			array(
				'key'      => 'group_site_switchboard_term',
				'title'    => 'Terms',
				'fields'   => array( array( 'key' => 'field_site_switchboard_t', 'label' => 'T', 'name' => 'term_note', 'type' => 'text' ) ),
				'location' => array( array( array( 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ) ) ),
			)
		);
		$this->assertOk( $this->run_ability( 'update-acf-fields', array( 'term_id' => $term, 'values' => array( 'term_note' => 'ok' ) ) ) );
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user_id, $args ) {
				return 'edit_term_meta' === $cap && isset( $args[1] ) && 'term_note' === $args[1] ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);
		$blocked = $this->run_ability( 'update-acf-fields', array( 'term_id' => $term, 'values' => array( 'term_note' => 'blocked' ) ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 'site_switchboard_meta_forbidden', $blocked->get_error_code() );
		$this->assertSame( 'ok', get_field( 'term_note', 'term_' . $term ) );
		$this->assertWPError( $this->run_ability( 'update-acf-fields', array( 'term_id' => $term, 'values' => array( 'post_sub' => 'x' ) ) ), 'a post group does not apply to a term' );
	}

	public function test_yoast_seo_read_write_undo(): void {
		$this->assertTrue( class_exists( 'WPSEO_Meta' ), 'Yoast SEO is installed in the test site' );
		get_role( 'administrator' )->add_cap( 'wpseo_manage_options' );
		wp_get_current_user()->get_role_caps();
		$id = self::factory()->post->create();

		$empty = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_id' => $id ) ) );
		$this->assertSame( 'default', $empty['noindex'] );
		$this->assertFalse( $empty['nofollow'] );

		$result = $this->assertOk(
			$this->run_ability(
				'update-post-seo',
				array(
					'post_id'             => $id,
					'title'               => '%%title%% | Site',
					'description'         => 'A short description.',
					'focus_keyword'       => 'widgets',
					'canonical'           => 'https://example.com/canonical/',
					'noindex'             => 'noindex',
					'nofollow'            => true,
					'og_title'            => 'OG title',
					'og_description'      => 'OG desc',
					'twitter_title'       => 'TW title',
					'twitter_description' => 'TW desc',
				)
			)
		);
		$this->assertSame( '%%title%% | Site', get_post_meta( $id, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'A short description.', get_post_meta( $id, '_yoast_wpseo_metadesc', true ) );
		$this->assertSame( 'widgets', get_post_meta( $id, '_yoast_wpseo_focuskw', true ) );
		$this->assertSame( 'https://example.com/canonical/', get_post_meta( $id, '_yoast_wpseo_canonical', true ) );
		$this->assertSame( '1', get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true ) );
		$this->assertSame( '1', get_post_meta( $id, '_yoast_wpseo_meta-robots-nofollow', true ) );
		$this->assertSame( 'OG title', get_post_meta( $id, '_yoast_wpseo_opengraph-title', true ) );
		$this->assertSame( 'TW desc', get_post_meta( $id, '_yoast_wpseo_twitter-description', true ) );
		$this->assertSame( 'noindex', $result['noindex'] );
		$this->assertJournaled( $result, 'post', 'update-post-seo' );

		$read = $this->assertOk( $this->run_ability( 'get-post-seo', array( 'post_id' => $id ) ) );
		$this->assertSame( 'widgets', $read['focus_keyword'] );
		$this->assertTrue( $read['nofollow'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_title' ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_meta-robots-noindex' ) );

		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'Kept' ) ) );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => '' ) ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_title' ) );
		$this->assertWPError( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'maybe' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-seo', array( 'post_id' => $id ) ) );
		$this->assertDeniedFor( 'subscriber', 'get-post-seo', array( 'post_id' => $id ) );
		$this->assertDeniedFor( 'subscriber', 'update-post-seo', array( 'post_id' => $id, 'title' => 'x' ) );
		get_role( 'administrator' )->remove_cap( 'wpseo_manage_options' );
	}

	public function test_yoast_advanced_fields_need_the_advanced_capability(): void {
		$author = $this->as_role( 'author' );
		$id     = self::factory()->post->create( array( 'post_author' => $author, 'post_status' => 'draft' ) );

		$this->assertTrue( (bool) \WPSEO_Options::get( 'disableadvanced_meta' ), 'Yoast turns advanced settings off by default' );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'Mine', 'description' => 'Desc' ) ) );
		foreach ( array( array( 'noindex' => 'noindex' ), array( 'nofollow' => true ), array( 'canonical' => 'https://example.com/x/' ) ) as $advanced ) {
			$result = $this->run_ability( 'update-post-seo', array_merge( array( 'post_id' => $id ), $advanced ) );
			$this->assertWPError( $result, key( $advanced ) );
			$this->assertSame( 'site_switchboard_seo_advanced_forbidden', $result->get_error_code() );
		}
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_meta-robots-noindex' ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_yoast_wpseo_canonical' ) );

		\WPSEO_Options::set( 'disableadvanced_meta', false );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'noindex' => 'noindex' ) ) );
		\WPSEO_Options::set( 'disableadvanced_meta', true );
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'title' => 'Still fine' ) ) );
		$this->assertWPError( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'nofollow' => true ) ) );

		get_role( 'author' )->add_cap( 'wpseo_edit_advanced_metadata' );
		wp_get_current_user()->get_role_caps();
		$this->assertOk( $this->run_ability( 'update-post-seo', array( 'post_id' => $id, 'nofollow' => true ) ) );
		get_role( 'author' )->remove_cap( 'wpseo_edit_advanced_metadata' );
	}

	private function acf_text_group( string $key ): void {
		acf_add_local_field_group(
			array(
				'key'      => 'group_' . $key,
				'title'    => 'Journal fields',
				'fields'   => array(
					array( 'key' => 'field_' . $key . '_a', 'label' => 'Alpha', 'name' => $key . '_alpha', 'type' => 'text' ),
					array( 'key' => 'field_' . $key . '_b', 'label' => 'Beta', 'name' => $key . '_beta', 'type' => 'text' ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
	}

	public function test_acf_journal_holds_field_name_to_value_and_undo_deletes_new_fields(): void {
		$this->acf_text_group( 'jrn' );
		$id = self::factory()->post->create();
		update_field( 'field_jrn_a', 'Old', $id );

		$result = $this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'jrn_alpha' => 'New', 'jrn_beta' => 'Fresh' ) ) ) );
		$row    = $this->assertJournaled( $result, 'acf', 'update-acf-fields' );
		$this->assertSame( array( 'jrn_alpha' => 'Old', 'jrn_beta' => null ), json_decode( $row['before'], true ) );
		$this->assertSame( array( 'jrn_alpha' => 'New', 'jrn_beta' => 'Fresh' ), json_decode( $row['after'], true ) );
		$this->assertSame( array( 'jrn_alpha', 'jrn_beta' ), $result['changed_fields'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'Old', get_post_meta( $id, 'jrn_alpha', true ) );
		$this->assertFalse( metadata_exists( 'post', $id, 'jrn_beta' ) );
	}

	public function test_acf_undo_restores_a_field_that_was_empty_and_deleted_back_to_empty(): void {
		$this->acf_text_group( 'jrm' );
		$id = self::factory()->post->create();
		update_field( 'field_jrm_a', '', $id );

		$result = $this->assertOk( $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'jrm_alpha' => 'Filled' ) ) ) );
		$this->assertSame( '', json_decode( $this->assertJournaled( $result, 'acf', 'update-acf-fields' )['before'], true )['jrm_alpha'] );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertTrue( metadata_exists( 'post', $id, 'jrm_alpha' ), 'an empty value is not a missing field' );
		$this->assertSame( '', get_post_meta( $id, 'jrm_alpha', true ) );
	}

	public function test_acf_undo_still_reads_journal_rows_in_the_old_exists_value_shape(): void {
		$this->acf_text_group( 'jrl' );
		$id = self::factory()->post->create();
		update_field( 'field_jrl_a', 'Changed', $id );
		update_field( 'field_jrl_b', 'Added', $id );
		$change = Journal::record(
			'site-switchboard/update-acf-fields',
			'acf',
			(string) $id,
			array( 'jrl_alpha' => array( 'exists' => true, 'value' => 'Was' ), 'jrl_beta' => array( 'exists' => false, 'value' => null ) ),
			array( 'jrl_alpha' => array( 'exists' => true, 'value' => 'Changed' ), 'jrl_beta' => array( 'exists' => true, 'value' => 'Added' ) )
		);

		$this->assertTrue( Journal::undo_change( $change ) );
		$this->assertSame( 'Was', get_post_meta( $id, 'jrl_alpha', true ) );
		$this->assertFalse( metadata_exists( 'post', $id, 'jrl_beta' ) );
	}

	public function test_acf_journal_names_real_fields_for_terms_and_undo_removes_new_ones(): void {
		$this->grant_network_power();
		acf_add_local_field_group(
			array(
				'key'      => 'group_jrx',
				'title'    => 'Journal targets',
				'fields'   => array(
					array( 'key' => 'field_jrx_t', 'label' => 'Tagline', 'name' => 'jrx_tagline', 'type' => 'text' ),
					array( 'key' => 'field_jrx_l', 'label' => 'Link', 'name' => 'jrx_link', 'type' => 'link' ),
				),
				'location' => array(
					array( array( 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ) ),
				),
			)
		);
		$term = self::factory()->category->create();

		foreach ( array( array( 'term_id' => $term ) ) as $target ) {
			$selector = 'term_' . $term;
			$before   = null;
			$link     = array( 'title' => 'Docs', 'url' => 'https://example.com/docs', 'target' => '' );
			$result   = $this->assertOk( $this->run_ability( 'update-acf-fields', array_merge( $target, array( 'values' => array( 'jrx_tagline' => 'New', 'jrx_link' => $link ) ) ) ) );
			$row      = $this->assertJournaled( $result, 'acf', 'update-acf-fields' );

			$this->assertSame( array( 'jrx_tagline', 'jrx_link' ), array_keys( json_decode( $row['before'], true ) ), $selector );
			$this->assertSame( array( 'jrx_tagline' => $before, 'jrx_link' => null ), json_decode( $row['before'], true ), $selector );
			$this->assertSame( array( 'jrx_tagline' => 'New', 'jrx_link' => $link ), json_decode( $row['after'], true ), $selector );
			$this->assertSame( array( 'jrx_tagline', 'jrx_link' ), $result['changed_fields'], $selector );
			$this->assertStringNotContainsString( 'exists', $row['before'] . $row['after'] . implode( ',', $result['changed_fields'] ), $selector );

			$this->assertTrue( Journal::undo_change( $result['change_id'] ), $selector );
			$this->assertSame( $before, get_field( 'jrx_tagline', $selector, false ), $selector );
			$this->assertNull( get_field( 'jrx_link', $selector, false ), $selector );
			list( $kind, $id ) = array( 'term', $term );
			$this->assertFalse( metadata_exists( $kind, $id, 'jrx_link' ), $selector . ' link did not exist before' );
			$this->assertSame( null !== $before, metadata_exists( $kind, $id, 'jrx_tagline' ), $selector );
		}
	}
}
