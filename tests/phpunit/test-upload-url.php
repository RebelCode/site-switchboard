<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Schema;

class Test_Upload_Url extends AbilitiesTestCase {

	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'oauth_clients', 'oauth_codes', 'oauth_grants', 'oauth_tokens' ) as $table ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $table ) . '`' );
		}
		BearerAuth::reset();
	}

	public function tear_down(): void {
		BearerAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		parent::tear_down();
	}

	/**
	 * Sign in the admin with an OAuth access token limited to $role, the way
	 * an MCP request does.
	 */
	private function connect_with_ceiling( string $role ): string {
		$family = Store::create_grant(
			array(
				'client_id'    => 'site_switchboard_test',
				'user_id'      => $this->admin_id,
				'ceiling_role' => $role,
				'resource'     => Endpoints::resource(),
				'scope'        => Endpoints::SCOPE,
			)
		);
		$token = Store::create_token( Store::TYPE_ACCESS, $family, HOUR_IN_SECONDS );
		$this->assertSame( $this->admin_id, BearerAuth::authenticate( $token ) );
		wp_set_current_user( $this->admin_id );
		return $family;
	}

	private function create_url(): string {
		$made = $this->assertOk( $this->run_ability( 'create-upload-url' ) );
		BearerAuth::reset();
		wp_set_current_user( 0 );
		return $made['url'];
	}

	private function post_file( string $url, string $name, string $contents ): \WP_REST_Response {
		$tmp = wp_tempnam( $name );
		file_put_contents( $tmp, $contents ); // phpcs:ignore
		$request = new \WP_REST_Request( 'POST', (string) preg_replace( '#^.*/wp-json#', '', $url ) );
		if ( false !== strpos( $url, 'rest_route=' ) ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$request = new \WP_REST_Request( 'POST', (string) $query['rest_route'] );
		}
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => $name,
					'type'     => 'application/octet-stream',
					'tmp_name' => $tmp,
					'error'    => 0,
					'size'     => filesize( $tmp ),
				),
			)
		);
		return rest_do_request( $request );
	}

	public function test_upload_url_keeps_the_role_ceiling_it_was_created_under(): void {
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
		}
		$this->assertTrue( user_can( $this->admin_id, 'unfiltered_html' ), 'precondition: the admin may upload HTML outside the ceiling' );
		$this->connect_with_ceiling( 'author' );
		$url = $this->create_url();

		$seen = array();
		add_filter(
			'wp_handle_sideload_prefilter',
			static function ( $file ) use ( &$seen ) {
				$seen = array(
					'unfiltered_html' => current_user_can( 'unfiltered_html' ),
					'manage_options'  => current_user_can( 'manage_options' ),
				);
				return $file;
			}
		);

		$response = $this->post_file( $url, 'page.html', '<script>alert(document.cookie)</script>' );

		$this->assertNotSame( 201, $response->get_status(), 'an Author ceiling cannot upload HTML' );
		$this->assertSame( array( 'unfiltered_html' => false, 'manage_options' => false ), $seen );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
		$this->assertSame( 0, RoleCeiling::active_user_id(), 'the ceiling is switched off after the upload' );
		$this->assertTrue( user_can( $this->admin_id, 'manage_options' ) );
	}

	public function test_upload_url_under_a_ceiling_still_accepts_an_allowed_file(): void {
		$this->connect_with_ceiling( 'author' );
		$response = $this->post_file( $this->create_url(), 'dot.png', base64_decode( self::PNG ) ); // phpcs:ignore
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'attachment', get_post_type( $response->get_data()['id'] ) );
	}

	public function test_an_upload_from_inside_an_agent_call_gives_its_context_back(): void {
		$url = $this->create_url();
		wp_set_current_user( $this->admin_id );
		$context = new \RebelCode\SiteSwitchboard\Safety\Context( 'outer', 'app-password', $this->admin_id );
		\RebelCode\SiteSwitchboard\Safety\Context::set( $context );

		$this->post_file( $url, 'dot.png', (string) base64_decode( self::PNG ) );

		$this->assertSame( $context, \RebelCode\SiteSwitchboard\Safety\Context::current() );
	}

	public function test_upload_url_is_refused_once_its_connection_is_revoked(): void {
		$family = $this->connect_with_ceiling( 'editor' );
		$url    = $this->create_url();
		Store::revoke_family( $family, 'admin_revoked' );

		$response = $this->post_file( $url, 'dot.png', base64_decode( self::PNG ) ); // phpcs:ignore

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'site_switchboard_upload_url_revoked', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_upload_url_is_refused_once_its_application_password_is_deleted(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		list( , $item ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'agent' ) );
		$GLOBALS['wp_rest_application_password_uuid'] = $item['uuid'];
		$url = $this->create_url();
		\WP_Application_Passwords::delete_application_password( $this->admin_id, $item['uuid'] );

		$this->assertSame( 403, $this->post_file( $url, 'dot.png', base64_decode( self::PNG ) )->get_status() ); // phpcs:ignore
	}

	/**
	 * Two uploads racing for one URL: both read the token before either has
	 * deleted it. Only the request whose delete removed the row may go on.
	 */
	public function test_upload_url_is_spent_by_whichever_request_deletes_it_first(): void {
		global $wpdb;
		$url  = $this->create_url();
		$hash = hash( 'sha256', basename( $url ) );

		get_transient( 'site_switchboard_upl_' . $hash );
		get_option( 'site_switchboard_upl_' . $hash );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'site_switchboard_upl_' . $hash ) ) );
		$this->assertGreaterThan( 0, $deleted, 'the other request removed the token row' );

		$response = $this->post_file( $url, 'dot.png', base64_decode( self::PNG ) ); // phpcs:ignore

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}
}
