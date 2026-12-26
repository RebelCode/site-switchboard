<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

class Test_Find_Tools extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		kses_remove_filters();
	}

	public function tear_down(): void {
		remove_all_filters( 'site_switchboard_find_limits' );
		kses_init();
		parent::tear_down();
	}

	private function post( string $content, array $args = array() ): int {
		return self::factory()->post->create( wp_slash( array_merge( array( 'post_content' => $content, 'post_title' => 'Plain title', 'post_excerpt' => '' ), $args ) ) );
	}

	private function share( bool $share ): void {
		Settings::update( array( 'share_customer_contact' => $share ) );
	}

	private function in_post( array $ids, array $queries, array $more = array() ): array {
		return $this->assertOk( $this->run_ability( 'find-in-post', array_merge( array( 'ids' => $ids, 'queries' => $queries ), $more ) ) );
	}

	private function in_site( array $queries, array $more = array() ): array {
		return $this->assertOk( $this->run_ability( 'find-in-site', array_merge( array( 'queries' => $queries ), $more ) ) );
	}

	private function keys( array $result ): array {
		return array_map(
			static function ( array $at ): string {
				return $at['source'] . ':' . $at['id'] . ':' . ( $at['field'] ?? $at['meta_key'] );
			},
			$result['locations']
		);
	}

	public function test_counts_align_with_queries_and_no_content_comes_back(): void {
		$id  = $this->post( 'alpha beta Alpha', array( 'post_title' => 'beta title', 'post_excerpt' => 'alpha' ) );
		$out = $this->in_post( array( $id ), array( 'alpha', 'beta', 'missing' ) )['posts'][0];
		$this->assertSame( array( 1, 1, 0 ), $out['counts'] );
		$this->assertArrayNotHasKey( 'matches', $out );
		$this->assertSame( $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id ) ) )['version'], $out['version'] );
		$this->assertSame( array( 2 ), $this->in_post( array( $id ), array( 'alpha' ), array( 'case_sensitive' => false ) )['posts'][0]['counts'] );
		$this->assertSame( array( 1 ), $this->in_post( array( $id ), array( 'beta' ), array( 'field' => 'title' ) )['posts'][0]['counts'] );
		$this->assertSame( array( 1 ), $this->in_post( array( $id ), array( 'alpha' ), array( 'field' => 'excerpt' ) )['posts'][0]['counts'] );
	}

	public function test_block_paths_are_the_ones_get_post_blocks_uses(): void {
		$content = "lead needle\n<!-- wp:group --><div><!-- wp:paragraph --><p>one</p><!-- /wp:paragraph -->\n<!-- wp:spacer {\"note\":\"needle\"} /--><!-- wp:paragraph --><p>needle</p><!-- /wp:paragraph --></div><!-- /wp:group -->\n\n<!-- wp:paragraph --><p>needle</p><!-- /wp:paragraph -->tail needle";
		$id      = $this->post( $content );
		$matches = $this->in_post( array( $id ), array( 'needle' ), array( 'max_matches' => 20 ) )['posts'][0]['matches'];
		$paths   = array_column( $matches, 'path' );
		$this->assertCount( 5, $paths );
		foreach ( $paths as $path ) {
			$block = $this->assertOk( $this->run_ability( 'get-post-blocks', array( 'post_id' => $id, 'path' => $path ) ) )['block'];
			$this->assertStringContainsString( 'needle', wp_json_encode( $block ) );
		}
		$this->assertSame( array( 1, 1 ), $paths[1] );
		$this->assertSame( array( 1, 2 ), $paths[2] );
	}

	public function test_context_and_match_limit(): void {
		$id  = $this->post( 'one two needle three four needle' );
		$out = $this->in_post( array( $id ), array( 'needle' ), array( 'max_matches' => 1, 'context' => 4 ) )['posts'][0];
		$this->assertSame( array( 2 ), $out['counts'] );
		$this->assertSame( array( '...two needle thr...' ), array_column( $out['matches'], 'snippet' ) );
		$bare = $this->in_post( array( $id ), array( 'needle' ), array( 'max_matches' => 1, 'context' => 0 ) )['posts'][0];
		$this->assertSame( '...needle...', $bare['matches'][0]['snippet'] );
	}

	public function test_a_count_that_cannot_be_made_is_null(): void {
		$this->share( true );
		$id    = $this->post( str_repeat( 'word ', 6000 ) );
		$short = $this->post( 'word' );
		$out   = $this->in_post( array( $id, $short ), array( 'wor.' ), array( 'regex' => true ) )['posts'];
		$this->assertSame( array( null ), $out[0]['counts'] );
		$this->assertNotEmpty( ( (array) $out[0]['reasons'] )[0] );
		$this->assertSame( array( 1 ), $out[1]['counts'] );
		$this->assertWPError( $this->run_ability( 'find-in-post', array( 'ids' => array( $short ), 'queries' => array( '(a+)+' ), 'regex' => true ) ) );
	}

	public function test_posts_the_user_cannot_edit_get_the_same_error_as_missing_ones(): void {
		register_post_type( 'sswb_hidden', array( 'public' => false ) );
		$secret = $this->post( 'needle' );
		$locked = $this->post( 'needle', array( 'post_password' => 'pw' ) );
		$hidden = $this->post( 'needle', array( 'post_type' => 'sswb_hidden' ) );
		$order  = $this->post( 'needle', array( 'post_type' => 'shop_order' ) );
		$author = $this->as_role( 'author' );
		$mine   = $this->post( 'needle', array( 'post_author' => $author ) );
		$out    = $this->in_post( array( $secret, $locked, $hidden, $order, 999999, $mine ), array( 'needle' ) )['posts'];
		$this->assertSame( array( 1 ), $out[5]['counts'] );
		$errors = array();
		foreach ( array_slice( $out, 0, 5 ) as $row ) {
			$this->assertSame( array( 'id', 'error' ), array_keys( $row ) );
			$errors[] = $row['error'];
		}
		$this->assertCount( 1, array_unique( $errors ) );
		$this->assertSame( array( 'post:' . $mine . ':content' ), $this->keys( $this->in_site( array( 'needle' ) ) ) );
		unregister_post_type( 'sswb_hidden' );
	}

	public function test_private_types_and_orders_stay_out_of_the_site_search_for_admins(): void {
		register_post_type( 'sswb_hidden', array( 'public' => false ) );
		$this->post( 'needle', array( 'post_type' => 'sswb_hidden' ) );
		$order = $this->post( 'needle', array( 'post_type' => 'shop_order' ) );
		add_post_meta( $order, 'note', 'needle' );
		$this->assertSame( array(), $this->keys( $this->in_site( array( 'needle' ) ) ) );
		foreach ( $this->in_post( array( $order ), array( 'needle' ) )['posts'] as $row ) {
			$this->assertSame( array( 'id', 'error' ), array_keys( $row ) );
		}
		$this->assertWPError( $this->run_ability( 'find-in-site', array( 'queries' => array( 'needle' ), 'post_types' => array( 'shop_order' ) ) ) );
		unregister_post_type( 'sswb_hidden' );
	}

	public function test_addresses_cannot_be_confirmed_while_contact_details_are_hidden(): void {
		$id = $this->post( 'Write to zanzibar@quux.example or 203.0.113.77 today', array( 'post_title' => 'zanzibar@quux.example' ) );
		add_post_meta( $id, 'note', 'from zanzibar@quux.example' );
		self::factory()->category->create( array( 'name' => 'Desk', 'description' => 'zanzibar@quux.example' ) );
		$this->share( true );
		$this->assertSame( array( 1, 1 ), $this->in_post( array( $id ), array( 'zanzibar', 'quux' ) )['posts'][0]['counts'] );
		$this->assertCount( 4, $this->in_site( array( 'zanzibar' ) )['locations'] );

		$this->share( false );
		$this->assertSame( array( 0, 0 ), $this->in_post( array( $id ), array( 'zanzibar', 'quux' ) )['posts'][0]['counts'] );
		$this->assertSame( array(), $this->in_site( array( 'zanzibar', 'quux' ) )['locations'] );
		foreach ( array( 'zanzibar@quux.example', '203.0' ) as $query ) {
			foreach ( array( array( 'find-in-post', array( 'ids' => array( $id ) ) ), array( 'find-in-site', array() ) ) as $tool ) {
				$result = $this->run_ability( $tool[0], $tool[1] + array( 'queries' => array( $query ) ) );
				$this->assertWPError( $result );
				$this->assertSame( 'site_switchboard_search_refused', $result->get_error_code() );
			}
		}
		$regex = $this->run_ability( 'find-in-post', array( 'ids' => array( $id ), 'queries' => array( 'zanzi' ), 'regex' => true ) );
		$this->assertWPError( $regex );
		$this->assertSame( 'site_switchboard_regex_refused', $regex->get_error_code() );
		$snippet = $this->in_post( array( $id ), array( 'today' ), array( 'max_matches' => 1, 'context' => 40 ) )['posts'][0]['matches'][0]['snippet'];
		$this->assertStringContainsString( '[redacted]', $snippet );
		$this->assertStringNotContainsString( '113', $snippet );
		$this->assertStringNotContainsString( 'quux', $snippet );
		$short = $this->in_post( array( $id ), array( ' or ' ), array( 'max_matches' => 1, 'context' => 5 ) )['posts'][0]['matches'][0]['snippet'];
		$this->assertStringNotContainsString( 'ample', $short );
		$this->assertStringNotContainsString( '.77', $short );
		$site = wp_json_encode( $this->in_site( array( 'today', 'from', 'Desk' ), array( 'snippets' => true ) ) );
		$this->assertStringNotContainsString( 'quux', $site );
	}

	public function test_meta_that_get_post_meta_would_hide_cannot_be_confirmed(): void {
		$id = $this->post( 'x' );
		foreach ( array( 'api_token', '_internal', 'billing_phone', 'first_name' ) as $key ) {
			add_post_meta( $id, $key, 'needle' );
		}
		add_post_meta( $id, 'box', array( 'phone' => 'needle', 'client_secret' => 'needle', 'label' => 'needle' ) );
		add_post_meta( $id, 'plain', 'needle' );
		$this->share( false );
		$out = $this->in_site( array( 'needle' ) );
		$this->assertEqualsCanonicalizing( array( 'post_meta:' . $id . ':box', 'post_meta:' . $id . ':plain' ), $this->keys( $out ) );
		foreach ( $out['locations'] as $at ) {
			$this->assertSame( array( 1 ), $at['counts'] );
		}
	}

	public function test_terms_need_the_capability_list_terms_needs(): void {
		register_taxonomy( 'sswb_internal', 'post', array( 'public' => false ) );
		register_taxonomy( 'sswb_locked', 'post', array( 'public' => true, 'capabilities' => array( 'assign_terms' => 'manage_options' ) ) );
		$ok = self::factory()->category->create( array( 'name' => 'needle one' ) );
		wp_insert_term( 'needle two', 'sswb_internal' );
		$locked = wp_insert_term( 'needle three', 'sswb_locked' );
		$this->assertEqualsCanonicalizing( array( 'term:' . $ok . ':name', 'term:' . $locked['term_id'] . ':name' ), $this->keys( $this->in_site( array( 'needle' ) ) ) );
		$this->as_role( 'editor' );
		$this->assertSame( array( 'term:' . $ok . ':name' ), $this->keys( $this->in_site( array( 'needle' ) ) ) );
		unregister_taxonomy( 'sswb_internal' );
		unregister_taxonomy( 'sswb_locked' );
	}

	public function test_a_turned_off_reader_closes_its_source(): void {
		$id = $this->post( 'needle' );
		add_post_meta( $id, 'plain', 'needle' );
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-post-meta' ) ) );
		$out = $this->in_site( array( 'needle' ) );
		$this->assertSame( array( 'post:' . $id . ':content' ), $this->keys( $out ) );
		$this->assertStringContainsString( 'post_meta', implode( ' ', $out['not_searched'] ) );
	}

	public function test_find_in_post_follows_get_post_being_offered(): void {
		$id    = $this->post( 'needle' );
		$input = array( 'ids' => array( $id ), 'queries' => array( 'needle' ), 'max_matches' => 1 );
		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/get-post' ) ) );
		$off = $this->run_ability( 'find-in-post', $input );
		$this->assertWPError( $off );
		$this->assertSame( 'site_switchboard_forbidden', $off->get_error_code() );

		Settings::update( array( 'disabled_abilities' => array() ) );
		Profiles::activate(
			array_merge( (array) Profiles::active(), array( 'deny' => array( 'site-switchboard/get-post' ) ) )
		);
		$this->assertContains( 'site-switchboard/get-post', Profiles::active()['deny'] );
		$denied = $this->run_ability( 'find-in-post', $input );
		$this->assertWPError( $denied );
		$this->assertSame( 'site_switchboard_forbidden', $denied->get_error_code() );
	}

	public function test_avatar_fields_are_withheld_at_every_level(): void {
		$id = $this->post( 'x' );
		foreach ( array( 'avatar', 'user_avatar_url' ) as $key ) {
			add_post_meta( $id, $key, 'needle' );
		}
		add_post_meta( $id, 'box', array( 'avatar_urls' => 'needle' ) );
		$this->share( true );
		$this->assertCount( 3, $this->in_site( array( 'needle' ) )['locations'] );
		$this->share( false );
		$this->assertSame( array(), $this->in_site( array( 'needle' ) )['locations'] );
		$meta = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) )['meta'];
		$this->assertStringNotContainsString( 'needle', wp_json_encode( $meta ) );
	}

	public function test_a_field_that_cannot_be_checked_does_not_confirm_a_hidden_address(): void {
		$id = $this->post( 'x' );
		add_post_meta( $id, 'notes', 'hidden@needle.example x@' . str_repeat( 'a.', 30000 ) . '1' );
		$jit   = ini_set( 'pcre.jit', '0' );
		$limit = ini_set( 'pcre.backtrack_limit', '5000' );
		try {
			$this->share( true );
			$this->assertCount( 1, $this->in_site( array( 'needle' ) )['locations'] );
			$this->share( false );
			$masked = $this->in_site( array( 'needle' ) );
		} finally {
			ini_set( 'pcre.jit', $jit );
			ini_set( 'pcre.backtrack_limit', $limit );
		}
		$this->assertSame( array(), $masked['locations'] );
		$this->assertTrue( $masked['complete'] );
	}

	public function test_narrowing_rows_in_sql_keeps_every_internal_key_that_may_be_read(): void {
		$id = $this->post( 'x' );
		register_post_meta(
			'post',
			'_shown_note',
			array(
				'show_in_rest' => true,
				'single'       => true,
				'type'         => 'string',
			)
		);
		add_post_meta( $id, '_shown_note', 'needle' );
		add_post_meta( $id, '_internal_note', 'needle' );
		$keys = function (): array {
			return wp_list_pluck( $this->in_site( array( 'needle' ), array( 'sources' => array( 'post_meta' ) ) )['locations'], 'meta_key' );
		};
		try {
			$this->assertSame( array( '_shown_note' ), $keys() );
			add_filter(
				'site_switchboard_post_meta_allowed_keys',
				static function ( array $allowed ): array {
					$allowed[] = '_internal_note';
					return $allowed;
				}
			);
			$this->assertSame( array( '_shown_note', '_internal_note' ), $keys() );
			remove_all_filters( 'site_switchboard_post_meta_allowed_keys' );
			add_filter(
				'is_protected_meta',
				static function ( bool $protected_key, string $key ): bool {
					return '_internal_note' === $key ? false : $protected_key;
				},
				10,
				2
			);
			$this->assertSame( array( '_shown_note', '_internal_note' ), $keys() );
		} finally {
			remove_all_filters( 'is_protected_meta' );
			unregister_post_meta( 'post', '_shown_note' );
		}
	}

	public function test_json_and_block_attribute_forms_are_found(): void {
		$url = 'https://example.com/a?x=1&y=2';
		$id  = $this->post( '<!-- wp:button ' . serialize_block_attributes( array( 'url' => $url, 'label' => 'a/b' ) ) . ' /-->' );
		add_post_meta( $id, 'data', wp_slash( wp_json_encode( array( 'u' => $url, 'n' => "Caf\u{e9}" ) ) ) );
		$this->assertSame( array( 'post:' . $id . ':content', 'post_meta:' . $id . ':data' ), $this->keys( $this->in_site( array( $url ) ) ) );
		$this->assertSame( array( 'post_meta:' . $id . ':data' ), $this->keys( $this->in_site( array( "Caf\u{e9}" ) ) ) );
		$this->assertSame( array( 1 ), $this->in_post( array( $id ), array( $url ) )['posts'][0]['counts'] );
		$term = self::factory()->category->create( array( 'name' => 'Q&A' ) );
		$this->assertSame( array( 'term:' . $term . ':name' ), $this->keys( $this->in_site( array( 'Q&A' ) ) ) );
	}

	public function test_like_wildcards_are_literal(): void {
		$this->post( 'abc' );
		$id = $this->post( '100% a_c' );
		$this->assertSame( array( 'post:' . $id . ':content' ), $this->keys( $this->in_site( array( '%', 'a_c' ) ) ) );
	}

	public function test_revisions_only_when_asked(): void {
		$id = $this->post( 'needle' );
		wp_update_post( array( 'ID' => $id, 'post_content' => 'changed' ) );
		wp_save_post_revision( $id );
		$this->assertSame( array(), $this->in_site( array( 'needle' ) )['locations'] );
		$found = $this->in_site( array( 'needle' ), array( 'include_revisions' => true ) )['locations'];
		if ( ! $found ) {
			$revision = wp_insert_post( array( 'post_type' => 'revision', 'post_parent' => $id, 'post_content' => 'needle', 'post_status' => 'inherit', 'post_title' => 'r' ) );
			$this->assertIsInt( $revision );
			$found = $this->in_site( array( 'needle' ), array( 'include_revisions' => true ) )['locations'];
		}
		$this->assertNotEmpty( $found );
		$this->assertTrue( $found[0]['revision'] );
		$this->assertSame( $id, $found[0]['parent'] );
	}

	private function seed_many(): array {
		$expected = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$id         = $this->post( 'needle ' . $i );
			$expected[] = 'post:' . $id . ':content';
			add_post_meta( $id, 'plain', 'needle' );
			$expected[] = 'post_meta:' . $id . ':plain';
			$term       = self::factory()->category->create( array( 'name' => 'needle ' . $i ) );
			$expected[] = 'term:' . $term . ':name';
		}
		return $expected;
	}

	/**
	 * @dataProvider limits
	 */
	public function test_resuming_covers_every_row_exactly_once( array $limits ): void {
		$expected = $this->seed_many();
		add_filter(
			'site_switchboard_find_limits',
			static function () use ( $limits ) {
				return $limits;
			}
		);
		$seen   = array();
		$cursor = array();
		$calls  = 0;
		do {
			$out = $this->in_site( array( 'needle' ), $cursor );
			$this->assertSame( $out['complete'], ! isset( $out['next_cursor'] ) );
			$seen   = array_merge( $seen, $this->keys( $out ) );
			$cursor = array( 'cursor' => $out['next_cursor'] ?? '' );
			$this->assertLessThan( 200, ++$calls );
		} while ( ! $out['complete'] );
		$this->assertGreaterThan( 3, $calls );
		$this->assertEqualsCanonicalizing( $expected, $seen );
	}

	public function limits(): array {
		return array(
			'full reply' => array( array( 'seconds' => 30, 'bytes' => 150, 'window' => 200 ) ),
			'out of time' => array( array( 'seconds' => 0, 'bytes' => 30000, 'window' => 3 ) ),
			'growing'     => array(
				array(
					'seconds'    => 30,
					'bytes'      => 150,
					'window'     => 2,
					'max_window' => 1000,
				),
			),
		);
	}

	public function test_a_cursor_only_works_with_its_own_arguments(): void {
		$this->seed_many();
		add_filter(
			'site_switchboard_find_limits',
			static function () {
				return array( 'seconds' => 30, 'bytes' => 150, 'window' => 200 );
			}
		);
		$cursor = $this->in_site( array( 'needle' ) )['next_cursor'];
		$parts  = explode( '.', $cursor );
		$moved  = implode( '.', array( $parts[0], $parts[1] + 5, $parts[2], $parts[3] ) );
		foreach ( array(
			array( 'queries' => array( 'needl' ), 'cursor' => $cursor ),
			array( 'queries' => array( 'needle' ), 'cursor' => $cursor, 'include_revisions' => true ),
			array( 'queries' => array( 'needle' ), 'cursor' => $moved ),
		) as $input ) {
			$result = $this->run_ability( 'find-in-site', $input );
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_bad_cursor', $result->get_error_code() );
		}
	}

	public function test_the_cursor_says_nothing_about_rows_the_user_cannot_see(): void {
		$this->post( 'hidden needle' );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->post( 'hidden other' );
		}
		$this->as_role( 'author' );
		add_filter(
			'site_switchboard_find_limits',
			static function () {
				return array( 'seconds' => 0, 'bytes' => 30000, 'window' => 3 );
			}
		);
		$hit  = $this->in_site( array( 'needle' ), array( 'sources' => array( 'posts' ) ) );
		$miss = $this->in_site( array( 'absent' ), array( 'sources' => array( 'posts' ) ) );
		$this->assertSame( array(), $hit['locations'] );
		$this->assertSame( array_slice( explode( '.', $hit['next_cursor'] ), 0, 2 ), array_slice( explode( '.', $miss['next_cursor'] ), 0, 2 ) );
	}

	public function test_every_preset_that_reads_posts_offers_the_tools_within_budget(): void {
		foreach ( Presets::all() as $slug => $preset ) {
			$profile = array( 'preset' => $slug, 'deny' => array() );
			if ( Profiles::allows_tool( $profile, 'site-switchboard/get-post' ) ) {
				$this->assertTrue( Profiles::allows_tool( $profile, 'site-switchboard/find-in-post' ), $slug );
				$this->assertTrue( Profiles::allows_tool( $profile, 'site-switchboard/find-in-site' ), $slug );
			}
		}
		Profiles::deactivate();
		$this->assertFalse( Gate::budget( \RebelCode\SiteSwitchboard\Server::tools() )['over'] );
	}
}
