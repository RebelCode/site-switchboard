<?php

namespace RebelCode\SiteSwitchboard\Tests;

class Test_Secret_Meta extends AbilitiesTestCase {

	private const SECRETS = array( 'api_token', 'smtp_password', 'gateway_secret_key' );

	public function set_up(): void {
		parent::set_up();
		// The bundled adapter reports itself as deprecated the first time it starts.
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	private function seed( int $id, string $type = 'post' ): void {
		foreach ( self::SECRETS as $key ) {
			add_metadata( $type, $id, $key, 'hush-' . $key );
		}
		add_metadata( $type, $id, 'subtitle', 'visible' );
	}

	private function register_shown( string $type ): void {
		foreach ( array_merge( self::SECRETS, array( 'subtitle' ) ) as $key ) {
			register_meta(
				$type,
				$key,
				array(
					'show_in_rest' => true,
					'single'       => true,
					'type'         => 'string',
				)
			);
		}
	}

	private function unregister_shown( string $type ): void {
		foreach ( array_merge( self::SECRETS, array( 'subtitle' ) ) as $key ) {
			unregister_meta_key( $type, $key );
		}
	}

	private function assert_secrets_withheld( $data, string $where = '' ): void {
		$json = (string) wp_json_encode( $data );
		$this->assertStringContainsString( 'visible', $json, $where );
		$this->assertStringNotContainsString( 'hush-', $json, $where );
		foreach ( self::SECRETS as $key ) {
			$this->assertStringNotContainsString( $key, $json, $where );
		}
	}

	public function test_get_post_and_list_posts_withhold_what_get_post_meta_withholds(): void {
		$id = self::factory()->post->create();
		$this->seed( $id );

		$one  = $this->assertOk( $this->run_ability( 'get-post', array( 'post_id' => $id, 'fields' => array( 'meta' ) ) ) );
		$list = $this->assertOk( $this->run_ability( 'list-posts', array( 'fields' => array( 'id', 'meta' ) ) ) );
		$meta = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $id ) ) );

		$this->assert_secrets_withheld( $one );
		$this->assert_secrets_withheld( $list );
		$this->assertEquals( (array) $meta['meta'], (array) $one['meta'] );
	}

	public function test_rest_read_withholds_secret_named_meta_of_posts_terms_and_users(): void {
		$post = self::factory()->post->create();
		$term = self::factory()->category->create();
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->seed( $post );
		$this->seed( $term, 'term' );
		$this->seed( $user, 'user' );
		foreach ( array( 'post', 'term', 'user' ) as $type ) {
			$this->register_shown( $type );
		}
		add_filter( 'site_switchboard_rest_read_route_allowed', '__return_true' );
		$this->fresh_rest_server();
		try {
			foreach ( array( '/wp/v2/posts/' . $post, '/wp/v2/posts', '/wp/v2/categories/' . $term, '/wp/v2/users/' . $user ) as $route ) {
				// Editing another user's context needs a super admin on multisite.
				$params = 0 === strpos( $route, '/wp/v2/users' ) ? array() : array( 'context' => 'edit' );
				$out    = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => $route, 'params' => $params ) ) );
				$this->assertSame( 200, $out['status'], $route );
				$this->assert_secrets_withheld( $out['data'], $route );
			}
		} finally {
			foreach ( array( 'post', 'term', 'user' ) as $type ) {
				$this->unregister_shown( $type );
			}
		}
	}

	/**
	 * Elementor registers its design for REST, which opens other internal keys.
	 */
	public function test_the_raw_elementor_design_is_out_of_reach_of_the_general_tools(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$raw  = '[{"id":"a1","settings":{"webhooks":"https://hooks.example.com/hush-1"}}]';
		$keys = array( '_elementor_data', '_elementor_page_settings', '_shown_internal' );
		foreach ( $keys as $key ) {
			register_post_meta( 'post', $key, array( 'show_in_rest' => true, 'single' => true, 'type' => 'string', 'auth_callback' => '__return_true' ) );
			add_post_meta( $post, $key, '_shown_internal' === $key ? 'visible' : $raw );
		}
		$this->fresh_rest_server();
		try {
			$meta = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $post ) ) );
			$this->assertSame( array( '_shown_internal' => 'visible' ), (array) $meta['meta'], 'control: another internal key that is open to REST' );
			$rest = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts/' . $post, 'params' => array( 'context' => 'edit' ) ) ) );
			$this->assertSame( 'visible', ( (array) $rest['data']['meta'] )['_shown_internal'] );
			$found = $this->assertOk( $this->run_ability( 'find-in-site', array( 'queries' => array( 'hush-1' ) ) ) );
			foreach ( array( $rest, $found['items'] ?? $found['results'] ?? $found ) as $out ) {
				$this->assertStringNotContainsString( '_elementor', (string) wp_json_encode( $out ) );
			}

			foreach ( array( '_elementor_data', '_elementor_page_settings' ) as $key ) {
				$change = array( 'meta' => array( $key => '[]' ) );
				foreach (
					array(
						$this->run_ability( 'get-post-meta', array( 'post_id' => $post, 'keys' => array( $key ) ) ),
						$this->run_ability( 'update-post-meta', array( 'post_id' => $post ) + $change ),
						$this->run_ability( 'update-post', array( 'post_id' => $post ) + $change ),
						$this->run_ability( 'create-post', array( 'title' => 'New' ) + $change ),
					) as $at => $result
				) {
					$this->assertWPError( $result, $key . ' ' . $at );
					$this->assertSame( 'site_switchboard_meta_forbidden', $result->get_error_code(), $key . ' ' . $at );
				}
				$this->assertSame( $raw, get_post_meta( $post, $key, true ) );
			}
			$this->assertOk( $this->run_ability( 'update-post-meta', array( 'post_id' => $post, 'meta' => array( '_shown_internal' => 'still open' ) ) ) );

			add_filter(
				'site_switchboard_post_meta_allowed_keys',
				static function () {
					return array( '_elementor_data' );
				}
			);
			$own = $this->assertOk( $this->run_ability( 'get-post-meta', array( 'post_id' => $post, 'keys' => array( '_elementor_data' ) ) ) );
			$this->assertArrayHasKey( '_elementor_data', (array) $own['meta'], 'the owner can still open a key' );
		} finally {
			foreach ( $keys as $key ) {
				unregister_post_meta( 'post', $key );
			}
		}
	}

	public function test_rest_read_withholds_secret_named_acf_fields(): void {
		$post = self::factory()->post->create();
		$this->fresh_rest_server();
		register_rest_field(
			'post',
			'acf',
			array(
				'get_callback' => static function () {
					return array(
						'api_token' => 'hush-acf',
						'subtitle'  => 'visible',
					);
				},
			)
		);
		try {
			$out = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => '/wp/v2/posts/' . $post ) ) );
			$this->assertSame( array( 'subtitle' => 'visible' ), (array) $out['data']['acf'] );
		} finally {
			unset( $GLOBALS['wp_rest_additional_fields']['post']['acf'] );
		}
	}

	public function test_rest_read_withholds_secret_named_product_meta(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Lamp' );
		$product->set_status( 'publish' );
		$product->save();
		$this->seed( $product->get_id() );
		$this->fresh_rest_server();

		foreach ( array( '/wc/v3/products/' . $product->get_id(), '/wc/v3/products' ) as $route ) {
			$out = $this->assertOk( $this->run_ability( 'rest-read', array( 'route' => $route ) ) );
			$this->assertSame( 200, $out['status'], $route );
			$this->assert_secrets_withheld( $out['data'], $route );
		}
	}
}
