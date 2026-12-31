<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Auth\AppPasswordAuth;
use RebelCode\SiteSwitchboard\Auth\AuthorizationServer;
use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Auth\Endpoints;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Profiles\Admin;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Profiles\Upgrade;
use RebelCode\SiteSwitchboard\Safety\CallGuard;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

class Test_Profiles extends AbilitiesTestCase {

	/** @var array<string,mixed> */
	private array $server_backup = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'application_password_is_api_request', '__return_true' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		BearerAuth::reset();
		$this->server_backup = $_SERVER;
		if ( is_multisite() ) {
			// On a network the plugin only issues Application Passwords while network-active.
			update_site_option( 'active_sitewide_plugins', array( plugin_basename( SITE_SWITCHBOARD_FILE ) => time() ) );
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . \RebelCode\SiteSwitchboard\Schema::table( 'oauth_grants' ) . '`' );
		$wpdb->query( 'DELETE FROM `' . \RebelCode\SiteSwitchboard\Schema::table( 'oauth_tokens' ) . '`' );
		delete_option( Upgrade::VERSION_OPTION );
	}

	public function tear_down(): void {
		$_SERVER = $this->server_backup;
		$GLOBALS['wp_rest_application_password_uuid']   = null;
		$GLOBALS['wp_rest_application_password_status'] = null;
		BearerAuth::reset();
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $fields
	 */
	private function profile( array $fields = array() ): array {
		$id = Repository::create( array_merge( array( 'preset' => Presets::DEFAULT_PRESET ), $fields ) );
		return Repository::get( $id );
	}

	/**
	 * A grant and access token for a user, the way the token endpoint makes them.
	 */
	private function token_for( int $user_id, int $profile_id, string $role = 'editor' ): string {
		$family = Store::create_grant(
			array(
				'client_id'    => 'c',
				'user_id'      => $user_id,
				'ceiling_role' => $role,
				'profile_id'   => $profile_id,
				'resource'     => Endpoints::resource(),
				'scope'        => Endpoints::SCOPE,
			)
		);
		return Store::create_token( Store::TYPE_ACCESS, $family, 600 );
	}

	/**
	 * @return int|false
	 */
	private function bearer( string $token ) {
		BearerAuth::reset();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$_SERVER['REQUEST_URI']        = '/wp-json/site-switchboard/mcp';
		unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		$user_id = BearerAuth::determine_current_user( false );
		if ( $user_id ) {
			wp_set_current_user( (int) $user_id );
		}
		return $user_id;
	}

	private function sign_in_with_password( int $user_id, string $password ): int {
		AppPasswordAuth::reset();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $user_id )->user_login;
		$_SERVER['PHP_AUTH_PW']   = $password;
		$_SERVER['REQUEST_URI']   = '/wp-json/site-switchboard/mcp';
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$signed_in = (int) apply_filters( 'determine_current_user', false );
		wp_set_current_user( $signed_in );
		return $signed_in;
	}

	private function tool( string $ability ): object {
		return new class( $ability ) {
			private string $ability;

			public function __construct( string $ability ) {
				$this->ability = $ability;
			}

			/** @return array<string,string> */
			public function get_observability_context(): array {
				return array( 'ability_name' => $this->ability );
			}
		};
	}

	public function test_a_profile_narrower_than_the_user_is_enforced(): void {
		$profile = $this->profile( array( 'preset' => 'read-only', 'ceiling_role' => 'author' ) );
		$token   = $this->token_for( $this->admin_id, $profile['id'] );

		$this->assertSame( $this->admin_id, $this->bearer( $token ) );
		$this->assertSame( $profile['id'], Profiles::active_id() );

		$tools = Server::tools();
		$this->assertContains( 'site-switchboard/get-post', $tools );
		$this->assertNotContains( 'site-switchboard/update-post', $tools, 'a write tool is hidden from a read-only profile' );
		$this->assertNotContains( 'site-switchboard/list-users', $tools, 'users are outside the preset' );

		Context::set( new Context( 's', 'c', $this->admin_id ) );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Before' ) );
		$result  = UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'After' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'Before', get_post( $post_id )->post_title );

		$refused = CallGuard::before_call( array(), 'site-switchboard-list-users', $this->tool( 'site-switchboard/list-users' ) );
		$this->assertWPError( $refused, 'a hidden tool is refused if a client calls it by name' );
		$this->assertSame( array(), CallGuard::before_call( array(), 'site-switchboard-get-post', $this->tool( 'site-switchboard/get-post' ) ) );

		$this->assertFalse( current_user_can( 'manage_options' ), 'the profile ceiling applies' );
		$this->assertFalse( current_user_can( 'edit_others_posts' ), 'an author ceiling is narrower than the editor default' );
		$this->assertTrue( current_user_can( 'publish_posts' ) );
	}

	public function test_a_profile_cannot_exceed_the_site_wide_caps(): void {
		$full  = $this->profile( array( 'preset' => Presets::FULL, 'ceiling_role' => 'administrator', 'calls_per_minute' => 500, 'writes_per_session' => 900 ) );
		$token = $this->token_for( $this->admin_id, $full['id'], 'administrator' );
		$this->bearer( $token );
		Context::set( new Context( 's', 'c', $this->admin_id ) );

		Settings::update( array( 'calls_per_minute' => 5, 'writes_per_session' => 7 ) );
		$this->assertSame( 5, Profiles::limit( 'calls_per_minute' ), 'a higher profile limit is capped by the site' );
		$this->assertSame( 7, Profiles::limit( 'writes_per_session' ) );

		Settings::update( array( 'calls_per_minute' => 100, 'writes_per_session' => 0 ) );
		$this->assertSame( 100, Profiles::limit( 'calls_per_minute' ) );
		$this->assertSame( 900, Profiles::limit( 'writes_per_session' ), 'a profile limit applies when the site sets none' );

		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/trash-post' ) ) );
		$this->assertNotContains( 'site-switchboard/trash-post', Server::tools(), 'a tool the site turned off stays off for a full profile' );
		$this->assertContains( 'site-switchboard/update-post', Server::tools() );

		Settings::update( array( 'read_only_mode' => true ) );
		$this->assertNotContains( 'site-switchboard/update-post', Server::tools() );
		$post_id = self::factory()->post->create();
		$this->assertWPError( UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'x' ) ) );

		Settings::update( array( 'read_only_mode' => false, 'kill_switch' => true ) );
		$this->assertWPError( UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'x' ) ) );
	}

	public function test_limits_are_counted_per_connection(): void {
		$this->hold_clock();
		$a = $this->profile( array( 'calls_per_minute' => 2 ) );
		$b = $this->profile( array( 'calls_per_minute' => 2 ) );
		Context::set( new Context( 's', 'same-client', $this->admin_id ) );

		Profiles::activate( $a );
		Guard::count_call();
		Guard::count_call();
		try {
			Guard::count_call();
			$this->fail( 'The third call in a minute should be refused.' );
		} catch ( GuardException $e ) {
			$this->assertSame( GuardException::RATE_LIMITED, $e->reason() );
		}

		Profiles::activate( $b );
		Guard::count_call();
		Guard::count_call();

		Profiles::activate( $a );
		$this->expectException( GuardException::class );
		Guard::count_call();
	}

	public function test_revoking_a_profile_kills_its_tokens_and_passwords(): void {
		$profile = $this->profile();
		$token   = $this->token_for( $this->admin_id, $profile['id'] );
		$this->assertSame( $this->admin_id, $this->bearer( $token ) );

		$user    = get_userdata( $this->admin_id );
		$created = AppPassword::issue( $user, $profile['id'] );
		$this->assertIsArray( $created );
		$this->assertSame( $this->admin_id, $this->sign_in_with_password( $this->admin_id, $created['password'] ) );
		AppPasswordAuth::reset();

		$counts = Profiles::revoke( $profile['id'] );
		$this->assertSame( array( 'grants' => 1, 'passwords' => 1 ), $counts );
		$this->assertSame( Repository::STATUS_REVOKED, Repository::get( $profile['id'] )['status'] );

		$this->assertFalse( $this->bearer( $token ), 'the access token no longer works' );
		$this->assertNotSame( '', BearerAuth::error() );
		$this->assertCount( 0, \WP_Application_Passwords::get_user_application_passwords( $this->admin_id ) );
		$this->assertNotSame( $this->admin_id, $this->sign_in_with_password( $this->admin_id, $created['password'] ) );
	}

	public function test_revoking_one_profile_leaves_another_connection_working(): void {
		$one   = $this->profile();
		$two   = $this->profile();
		$token = $this->token_for( $this->admin_id, $two['id'] );
		Profiles::revoke( $one['id'] );
		$this->assertSame( $this->admin_id, $this->bearer( $token ) );
	}

	public function test_existing_grants_and_passwords_migrate_to_a_profile_and_keep_working(): void {
		$token = $this->token_for( $this->admin_id, 0, 'editor' );
		$admin = $this->token_for( $this->admin_id, 0, 'administrator' );

		list( $password, $item ) = \WP_Application_Passwords::create_new_application_password( $this->admin_id, array( 'name' => 'old' ) );
		AppPasswordAuth::record( $this->admin_id, $item['uuid'] );
		$this->assertSame( array(), AppPasswordAuth::profile_map( $this->admin_id ) );

		Upgrade::run();

		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT ceiling_role, profile_id FROM `' . \RebelCode\SiteSwitchboard\Schema::table( 'oauth_grants' ) . '`', ARRAY_A );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertGreaterThan( 0, (int) $row['profile_id'] );
			$profile = Repository::get( (int) $row['profile_id'] );
			$this->assertSame( 'legacy', $profile['origin'] );
			$this->assertSame( Presets::FULL, $profile['preset'] );
			$this->assertSame( $row['ceiling_role'], $profile['ceiling_role'] );
			$this->assertSame( 0, $profile['calls_per_minute'] );
		}
		$this->assertNotEmpty( AppPasswordAuth::profile_map( $this->admin_id ) );

		$all_tools = Server::tools();
		$this->assertSame( $this->admin_id, $this->bearer( $token ) );
		$listable = array_values( array_filter( $all_tools, static fn( $name ) => ! \RebelCode\SiteSwitchboard\Abilities\Catalog::is_ours( $name ) || \RebelCode\SiteSwitchboard\Abilities\Support::listable( $name ) ) );
		$this->assertSame( $listable, Server::tools(), 'an existing grant keeps every tool its role ceiling can run' );
		$this->assertContains( 'site-switchboard/update-post', Server::tools() );
		$this->assertFalse( current_user_can( 'manage_options' ), 'and its role ceiling' );
		$this->assertSame( $this->admin_id, $this->bearer( $admin ) );
		$this->assertTrue( current_user_can( 'manage_options' ) );

		BearerAuth::reset();
		$this->assertSame( $this->admin_id, $this->sign_in_with_password( $this->admin_id, $password ) );
		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertSame( $listable, Server::tools() );

		$count = count( Repository::all() );
		delete_option( Upgrade::VERSION_OPTION );
		Upgrade::run();
		$this->assertCount( $count, Repository::all(), 'running the migration again adds no profiles' );
	}

	public function test_a_grant_without_a_stored_profile_still_authenticates(): void {
		$token = $this->token_for( $this->admin_id, 0, 'editor' );
		$this->assertSame( $this->admin_id, $this->bearer( $token ) );
		$this->assertSame( 0, Profiles::active_id() );
	}

	public function test_a_connection_issued_for_an_author_acts_as_an_author(): void {
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$profile = $this->profile( array( 'user_id' => $author, 'ceiling_role' => 'editor', 'origin' => 'issued' ) );

		$created = AppPassword::issue( get_userdata( $author ), $profile['id'] );
		$this->assertIsArray( $created );
		$this->assertSame( $author, $this->sign_in_with_password( $author, $created['password'] ) );

		$this->assertTrue( AppPasswordAuth::ceiling_active() );
		$this->assertTrue( Server::transport_permission_check(), 'a non-administrator reaches the endpoint through a profile' );
		$this->assertFalse( current_user_can( 'edit_others_posts' ), 'still an author' );
		$this->assertTrue( current_user_can( 'publish_posts' ) );
		$this->assertContains( 'site-switchboard/create-post', Server::tools() );
		$this->assertNotContains( 'site-switchboard/update-settings', Server::tools() );

		$other = self::factory()->post->create( array( 'post_author' => $this->admin_id, 'post_title' => 'Not theirs' ) );
		Context::set( new Context( 's', 'app-password', $author ) );
		$this->assertWPError( $this->run_ability( 'update-post', array( 'post_id' => $other, 'title' => 'Changed' ) ) );
		$this->assertSame( 'Not theirs', get_post( $other )->post_title );
	}

	public function test_an_author_connects_over_oauth_without_being_an_administrator(): void {
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$profile = $this->profile( array( 'user_id' => $author, 'origin' => 'issued' ) );

		$this->assertSame( $author, $this->bearer( $this->token_for( $author, $profile['id'] ) ) );
		$this->assertFalse( current_user_can( 'edit_others_posts' ) );
		$this->assertSame( $profile['id'], Profiles::active_id() );

		$legacy = Repository::legacy_for_role( 'editor' );
		$this->assertFalse( $this->bearer( $this->token_for( $author, $legacy ) ), 'an old-style grant still needs the administrator capability' );
	}

	public function test_a_profile_issued_to_one_user_does_not_work_for_another(): void {
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$profile = $this->profile( array( 'user_id' => $author, 'origin' => 'issued' ) );
		$this->assertFalse( $this->bearer( $this->token_for( $this->admin_id, $profile['id'] ) ) );
	}

	public function test_a_user_cannot_raise_a_profile_above_their_role(): void {
		$editor = get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( array(), Profiles::consent_choices( $editor ), 'nothing to pick until an administrator issues a profile' );
		$this->assertSame( 0, Profiles::profile_for_choice( 'preset:full-site', $editor, '', 'App' ) );
		$this->assertSame( 0, Profiles::profile_for_choice( 'profile:' . $this->profile()['id'], $editor, '', 'App' ), 'an unassigned profile is not theirs to use' );

		$issued = $this->profile( array( 'user_id' => $editor->ID, 'preset' => Presets::FULL, 'ceiling_role' => 'administrator', 'origin' => 'issued' ) );
		$this->assertArrayHasKey( 'profile:' . $issued['id'], Profiles::consent_choices( $editor ) );
		$this->assertArrayNotHasKey( 'preset:full-site', Profiles::consent_choices( $editor ) );

		$this->assertSame( $editor->ID, $this->bearer( $this->token_for( $editor->ID, $issued['id'], 'administrator' ) ) );
		$this->assertFalse( current_user_can( 'manage_options' ), 'an administrator ceiling gives an editor nothing extra' );
		$this->assertTrue( current_user_can( 'edit_others_posts' ) );
	}

	public function test_an_administrator_cannot_pick_a_ceiling_above_their_own(): void {
		$admin = get_userdata( $this->admin_id );
		$id    = Profiles::profile_for_choice( 'preset:content-editor', $admin, 'administrator', 'App' );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 'administrator', Repository::get( $id )['ceiling_role'] );

		$editor_admin = get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$editor_admin->add_cap( 'manage_options' );
		$this->assertSame( 0, Profiles::profile_for_choice( 'preset:content-editor', $editor_admin, 'administrator', 'App' ) );
	}

	public function test_the_form_saves_the_published_edit_approval(): void {
		$id = $this->profile()['id'];
		wp_set_current_user( $this->admin_id );
		$redirected = static function () {
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $redirected );

		foreach ( array(
			'0' => false,
			'1' => true,
		) as $posted => $expected ) {
			$_POST = array(
				'profile_id'              => (string) $id,
				'_wpnonce'                => wp_create_nonce( 'site_switchboard_profile_save_' . $id ),
				'name'                    => 'Form',
				'preset'                  => Presets::DEFAULT_PRESET,
				'approve_published_edits' => (string) $posted,
			);
			$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
			try {
				Admin::handle_save();
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'redirected', $e->getMessage() );
			}
			$this->assertSame( $expected, Repository::get( $id )['approve_published_edits'], 'posted ' . $posted );
		}
		remove_filter( 'wp_redirect', $redirected );
		$_POST    = array();
		$_REQUEST = array();

		ob_start();
		$render = new \ReflectionMethod( Admin::class, 'render_form' );
		$render->setAccessible( true );
		$render->invoke( null, null );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<input (?=[^>]*name="approve_published_edits")(?=[^>]*\bchecked)[^>]*>/', $html, 'a new profile starts with it on' );
		$this->assertStringContainsString( 'Edits to published content need approval', $html );
	}

	public function test_connect_page_password_can_use_a_migrated_profile(): void {
		$migrated = Upgrade::migrated( 'easy-mcp-ai', 'Easy MCP AI', array( 'calls_per_minute' => 120, 'approve_published_edits' => false ) );
		$this->assertGreaterThan( 0, $migrated );
		$before = $this->count_rows( 'profiles' );

		$created = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'profile:' . $migrated );
		$this->assertIsArray( $created );
		$this->assertSame( $before, $this->count_rows( 'profiles' ), 'no new profile is made for an existing one' );

		$map = AppPasswordAuth::profile_map( $this->admin_id );
		$this->assertSame( array( $migrated ), array_values( $map ) );

		$this->assertSame( $this->admin_id, $this->sign_in_with_password( $this->admin_id, $created['password'] ) );
		$active = Profiles::active();
		$this->assertNotNull( $active );
		$this->assertSame( $migrated, $active['id'] );
		$this->assertSame( 120, $active['calls_per_minute'] );
		$this->assertFalse( $active['approve_published_edits'] );
	}

	public function test_connect_page_password_defaults_to_a_new_content_editor_profile_and_accepts_other_presets(): void {
		$first = AppPassword::create( wp_create_nonce( AppPassword::NONCE ) );
		$this->assertIsArray( $first );
		$second = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'preset:read-only' );
		$this->assertIsArray( $second );
		$plain = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'seo' );
		$this->assertIsArray( $plain, 'a bare preset slug still works' );

		$presets = array();
		foreach ( AppPasswordAuth::profile_map( $this->admin_id ) as $profile_id ) {
			$presets[] = Repository::get( $profile_id )['preset'];
		}
		$this->assertSame( array( Presets::DEFAULT_PRESET, 'read-only', 'seo' ), $presets );
	}

	public function test_connect_page_password_refuses_profiles_the_user_may_not_bind_to(): void {
		$other   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$theirs  = $this->profile( array( 'user_id' => $other ) );
		$revoked = $this->profile();
		Profiles::revoke( $revoked['id'] );
		$legacy = Repository::legacy_for_role( 'editor' );

		foreach ( array( 'profile:' . $theirs['id'], 'profile:' . $revoked['id'], 'profile:' . $legacy, 'profile:999999', 'preset:no-such-preset', 'profile:abc' ) as $choice ) {
			$result = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), $choice );
			$this->assertWPError( $result, $choice );
			$this->assertSame( 'site_switchboard_forbidden', $result->get_error_code(), $choice );
		}
		$this->assertSame( array(), \WP_Application_Passwords::get_user_application_passwords( $this->admin_id ), 'nothing was issued' );

		$mine = $this->profile( array( 'user_id' => $this->admin_id ) );
		$this->assertIsArray( AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'profile:' . $mine['id'] ), 'a profile issued to this user is fine' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$denied = AppPassword::create( wp_create_nonce( AppPassword::NONCE ), 'profile:' . $mine['id'] );
		$this->assertSame( 'site_switchboard_forbidden', $denied->get_error_code(), 'only an administrator can use the Connect page' );

		wp_set_current_user( $this->admin_id );
		$this->assertSame( 'site_switchboard_bad_nonce', AppPassword::create( 'nope', 'profile:' . $mine['id'] )->get_error_code() );
	}

	public function test_the_connect_page_offers_a_profile_picker(): void {
		$migrated = Upgrade::migrated( 'easy-mcp-ai', 'Easy MCP AI', array( 'calls_per_minute' => 120 ) );
		$other    = $this->profile( array( 'name' => 'Someone elses', 'user_id' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );

		ob_start();
		\RebelCode\SiteSwitchboard\Admin\Connect\Page::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="site-switchboard-apppass-profile"', $html );
		$this->assertStringContainsString( 'value="profile:' . $migrated . '"', $html );
		$this->assertStringContainsString( 'Migrated from Easy MCP AI', $html );
		$this->assertMatchesRegularExpression( '/<option (?=[^>]*value="preset:content-editor")(?=[^>]*\bselected)[^>]*>/', $html, 'Content editor is preselected' );
		$this->assertStringContainsString( 'value="preset:read-only"', $html );
		$this->assertStringNotContainsString( 'value="profile:' . $other['id'] . '"', $html );
		$this->assertStringNotContainsString( 'Someone elses', $html );
	}

	public function test_admin_actions_need_a_capability_and_a_nonce(): void {
		$_POST = array(
			'action'     => 'site_switchboard_profile_save',
			'profile_id' => '0',
			'name'       => 'Nope',
			'preset'     => Presets::FULL,
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			Admin::handle_save();
			$this->fail( 'An editor must not manage profiles.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}

		wp_set_current_user( $this->admin_id );
		try {
			Admin::handle_save();
			$this->fail( 'A request without a nonce must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertNotSame( 200, $e->getCode() );
		}

		$existing = $this->profile()['id'];
		$_POST    = array( 'profile_id' => (string) $existing );
		try {
			Admin::handle_revoke();
			$this->fail( 'Revoking without a nonce must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( Repository::STATUS_ACTIVE, Repository::get( $existing )['status'] );
		}
		$_POST = array();
		$this->assertSame( 0, $this->count_rows( 'profiles', "name = 'Nope'" ) );
	}

	public function test_presets_are_data_and_filterable(): void {
		$presets = Presets::all();
		foreach ( array( 'content-editor', 'read-only', 'seo', 'full-site' ) as $slug ) {
			$this->assertArrayHasKey( $slug, $presets );
		}
		$this->assertSame( 'content-editor', Presets::DEFAULT_PRESET );

		$seo = $this->profile( array( 'preset' => 'seo' ) );
		$this->assertTrue( Profiles::allows_tool( $seo, 'site-switchboard/get-post-seo' ) );
		$this->assertTrue( Profiles::allows_tool( $seo, 'site-switchboard/update-post-meta' ) );
		$this->assertTrue( Profiles::allows_tool( $seo, 'site-switchboard/update-acf-fields' ) );
		$this->assertTrue( Profiles::allows_tool( $seo, 'site-switchboard/get-post' ) );
		$this->assertFalse( Profiles::allows_tool( $seo, 'site-switchboard/update-post' ) );
		$this->assertFalse( Profiles::allows_tool( $seo, 'site-switchboard/upload-media' ) );
		$this->assertFalse( Profiles::allows_tool( $seo, 'vireo-analytics/report' ) );

		$content = $this->profile();
		$this->assertTrue( Profiles::allows_tool( $content, 'site-switchboard/update-post' ) );
		$this->assertFalse( Profiles::allows_tool( $content, 'site-switchboard/update-settings' ) );
		$this->assertFalse( Profiles::allows_tool( $content, 'site-switchboard/list-plugins' ) );

		$extra = $this->profile( array( 'deny' => array( 'site-switchboard/trash-post' ) ) );
		$this->assertFalse( Profiles::allows_tool( $extra, 'site-switchboard/trash-post' ) );
		$this->assertTrue( Profiles::allows_tool( $extra, 'site-switchboard/create-post' ) );

		add_filter(
			'site_switchboard_profile_presets',
			static function ( $presets ) {
				$presets['comments-only'] = array(
					'label'       => 'Comments only',
					'ceiling'     => 'editor',
					'allow'       => array( 'site-switchboard/*-comment*' ),
					'third_party' => 'none',
				);
				return $presets;
			}
		);
		$custom = $this->profile( array( 'preset' => 'comments-only' ) );
		$this->assertSame( 'comments-only', $custom['preset'] );
		$this->assertTrue( Profiles::allows_tool( $custom, 'site-switchboard/moderate-comment' ) );
		$this->assertTrue( Profiles::allows_tool( $custom, 'site-switchboard/list-comments' ) );
		$this->assertFalse( Profiles::allows_tool( $custom, 'site-switchboard/update-post' ) );

		$vanished = $custom;
		remove_all_filters( 'site_switchboard_profile_presets' );
		$this->assertFalse( Profiles::allows_tool( $vanished, 'site-switchboard/update-post' ), 'a profile whose preset is gone falls back to read only' );
		$this->assertTrue( Profiles::allows_tool( $vanished, 'site-switchboard/get-post' ) );
	}

	public function test_a_held_tool_stays_hidden_from_a_full_profile(): void {
		$this->bearer( $this->token_for( $this->admin_id, $this->profile( array( 'preset' => Presets::FULL, 'ceiling_role' => 'administrator' ) )['id'], 'administrator' ) );
		add_filter(
			'site_switchboard_server_tools',
			static function ( $names ) {
				return array_diff( $names, array( 'site-switchboard/get-error-log' ) );
			}
		);
		$this->assertNotContains( 'site-switchboard/get-error-log', Server::tools() );
		$this->assertContains( 'site-switchboard/get-site-info', Server::tools() );
	}

	public function test_profile_fields_are_sanitized(): void {
		$id = Repository::create(
			array(
				'name'               => '  <b>Bad</b> name  ',
				'preset'             => 'does-not-exist',
				'ceiling_role'       => 'no-such-role',
				'approval_mode'      => 'bypass-everything',
				'environment'        => 'moon',
				'calls_per_minute'   => -4,
				'writes_per_session' => '12',
			)
		);
		$profile = Repository::get( $id );
		$this->assertSame( 'Bad name', $profile['name'] );
		$this->assertSame( Presets::DEFAULT_PRESET, $profile['preset'] );
		$this->assertSame( 'editor', $profile['ceiling_role'] );
		$this->assertSame( 'default', $profile['approval_mode'], 'the stored approval mode defaults to today\'s behaviour' );
		$this->assertSame( '', $profile['environment'] );
		$this->assertSame( 0, $profile['calls_per_minute'] );
		$this->assertSame( 12, $profile['writes_per_session'] );
	}

	public function test_audit_and_journal_rows_carry_the_profile(): void {
		$profile = $this->profile( array( 'approval_mode' => 'trusted-session' ) );
		\RebelCode\SiteSwitchboard\Safety\Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id );
		Profiles::activate( $profile );
		Context::set( new Context( 's', 'c', $this->admin_id ) );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Old' ) );
		$result  = $this->assertOk( UpdatePost::execute( array( 'post_id' => $post_id, 'title' => 'New' ) ) );

		$this->assertSame( 1, $this->count_rows( 'changes', 'id = ' . (int) $result['change_id'] . ' AND profile_id = ' . $profile['id'] ) );
		$this->assertGreaterThan( 0, $this->count_rows( 'audit', 'profile_id = ' . $profile['id'] ) );
	}

	public function test_consent_hands_an_approved_profile_to_the_grant(): void {
		$author  = get_userdata( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$profile = $this->profile( array( 'user_id' => $author->ID, 'origin' => 'issued' ) );
		$choice  = 'profile:' . $profile['id'];
		$this->assertSame( $profile['id'], Profiles::profile_for_choice( $choice, $author, '', 'App' ) );

		$client   = Store::create_client( 'App', array( 'http://127.0.0.1:8080/cb' ), array() );
		$verifier = str_repeat( 'a', 64 );
		$request  = AuthorizationServer::validate_authorization_request(
			array(
				'response_type'         => 'code',
				'client_id'             => $client,
				'redirect_uri'          => 'http://127.0.0.1:8080/cb',
				'code_challenge'        => \RebelCode\SiteSwitchboard\Auth\Pkce::challenge_for( $verifier ),
				'code_challenge_method' => 'S256',
				'state'                 => 'x',
				'resource'              => Endpoints::resource(),
			)
		);
		$url = AuthorizationServer::approve( $request, $author->ID, 'editor', $profile['id'] );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$tokens = AuthorizationServer::token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $query['code'],
				'client_id'     => $client,
				'redirect_uri'  => 'http://127.0.0.1:8080/cb',
				'code_verifier' => $verifier,
			)
		);
		$this->assertSame( $author->ID, $this->bearer( $tokens['access_token'] ) );
		$this->assertSame( $profile['id'], Profiles::active_id() );
	}

	public function test_settings_migrated_from_another_plugin_land_in_one_profile(): void {
		$id = Upgrade::migrated( 'easy-mcp-ai', 'Easy MCP AI', array( 'calls_per_minute' => 120, 'ceiling_role' => 'editor', 'deny' => array( 'site-switchboard/update-settings' ) ) );
		$this->assertGreaterThan( 0, $id );
		$profile = Repository::get( $id );
		$this->assertSame( 'Migrated from Easy MCP AI', $profile['name'] );
		$this->assertSame( 120, $profile['calls_per_minute'] );
		$this->assertFalse( Profiles::allows_tool( $profile, 'site-switchboard/update-settings' ) );

		$again = Upgrade::migrated( 'easy-mcp-ai', 'Easy MCP AI', array( 'deny' => array( 'site-switchboard/trash-post' ) ) );
		$this->assertSame( $id, $again, 'a second run updates the same profile' );
		$this->assertSame( array( 'site-switchboard/update-settings', 'site-switchboard/trash-post' ), Repository::get( $id )['deny'] );
		$this->assertSame( 120, Repository::get( $id )['calls_per_minute'] );
		$this->assertSame( 0, Upgrade::migrated( 'easy-mcp-ai', 'Easy MCP AI', array() ) );
	}

	public function test_editorial_preset_covers_editing_tools_and_nothing_administrative(): void {
		$preset = Presets::get( Presets::EDITORIAL );
		$this->assertNotNull( $preset );
		$this->assertSame( 'editor', $preset['ceiling'] );
		$this->assertFalse( $preset['readonly'] );

		$profile = $this->profile( array( 'preset' => Presets::EDITORIAL ) );
		$content = $this->profile();
		foreach ( array( 'get-post', 'create-post', 'update-post', 'replace-in-post', 'upload-media', 'update-term', 'update-menu-item', 'moderate-comment', 'update-post-seo', 'get-acf-fields', 'update-acf-fields', 'get-post-meta', 'update-post-meta', 'list-revisions', 'restore-revision', 'list-redirects', 'create-redirect' ) as $tool ) {
			$this->assertTrue( Profiles::allows_tool( $profile, 'site-switchboard/' . $tool ), $tool );
			$this->assertTrue( Profiles::allows_tool( $content, 'site-switchboard/' . $tool ), $tool . ' is in Content editor too' );
		}
		foreach ( array( 'list-users', 'get-user', 'get-settings', 'update-settings', 'list-plugins', 'list-themes', 'get-site-health', 'rest-read', 'get-error-log' ) as $tool ) {
			$this->assertFalse( Profiles::allows_tool( $profile, 'site-switchboard/' . $tool ), $tool );
		}
	}

	public function test_editorial_is_offered_on_the_consent_screen_to_administrators_only(): void {
		$admin = Profiles::consent_choices( get_userdata( $this->admin_id ) );
		$this->assertArrayHasKey( 'preset:editorial', $admin );
		$this->assertSame( 'Editorial', $admin['preset:editorial']['label'] );
		$this->assertSame( 'editor', $admin['preset:editorial']['profile']['ceiling_role'] );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertArrayNotHasKey( 'preset:editorial', Profiles::consent_choices( get_userdata( $editor ) ) );
	}

	public function test_editorial_redirects_still_need_the_redirect_capability(): void {
		$plain = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $plain );
		Profiles::activate( Profiles::from_preset( Presets::EDITORIAL, get_userdata( $plain ), '' ) );
		foreach ( array( 'list-redirects', 'create-redirect' ) as $name ) {
			$this->assertWPError( wp_get_ability( 'site-switchboard/' . $name )->execute( array( 'origin' => '/a', 'target' => '/b' ) ), $name . ' for a plain editor' );
		}

		get_role( 'editor' )->add_cap( 'wpseo_manage_redirects' );
		$manager = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $manager );
		$result = wp_get_ability( 'site-switchboard/list-redirects' )->execute( array() );
		get_role( 'editor' )->remove_cap( 'wpseo_manage_redirects' );
		$this->assertNotWPError( $result );
	}

	public function test_editorial_leaves_out_other_plugins_tools_such_as_woocommerce_orders(): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Internal\Abilities\Domain\OrdersQuery' ) ) {
			$this->markTestSkipped( 'This WooCommerce version has no order query tool yet.' );
		}
		$profile = $this->profile( array( 'preset' => Presets::EDITORIAL ) );
		$this->assertTrue( function_exists( 'wp_get_ability' ) && null !== wp_get_ability( 'woocommerce/orders-query' ), 'WooCommerce registers its order query tool in the test site' );
		foreach ( array( 'woocommerce/orders-query', 'woocommerce/products-query', 'woocommerce/order-update-status', 'yoast-seo/set-xml-sitemap-status' ) as $tool ) {
			$this->assertFalse( Profiles::allows_tool( $profile, $tool ), $tool );
		}
		foreach ( array( 'list-woo-orders', 'get-woo-order', 'create-woo-refund', 'list-woo-order-refunds', 'get-woo-customer', 'list-rest-routes' ) as $tool ) {
			$this->assertFalse( Profiles::allows_tool( $profile, 'site-switchboard/' . $tool ), $tool );
		}
		$this->assertStringContainsString( 'Katina links', Presets::get( Presets::EDITORIAL )['description'] );
	}

	public function test_an_editor_on_editorial_can_edit_katina_links_and_set_the_primary_category(): void {
		register_post_type( 'katina_link', array( 'public' => false, 'show_ui' => true ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$id = Repository::create( array( 'preset' => Presets::EDITORIAL, 'user_id' => $editor, 'approval_mode' => 'default' ) );
		$this->assertSame( 'editor', Repository::get( $id )['ceiling_role'] );
		$this->assertSame( 'default', Repository::get( $id )['approval_mode'] );
		Profiles::activate( Repository::get( $id ) );
		Context::set( new Context( 'editorial', 'app-password', $editor, 'cred-e' ) );

		$link    = self::factory()->post->create( array( 'post_type' => 'katina_link', 'post_status' => 'draft', 'post_author' => $editor ) );
		$updated = wp_get_ability( 'site-switchboard/update-post-meta' )->execute( array( 'post_id' => $link, 'meta' => array( '_katina_destination_url' => 'https://example.com/go' ) ) );
		$this->assertNotWPError( $updated );
		$this->assertSame( 'https://example.com/go', get_post_meta( $link, '_katina_destination_url', true ) );

		$news = self::factory()->category->create( array( 'name' => 'News' ) );
		$post = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $editor, 'post_category' => array( 1, $news ) ) );
		$seo  = wp_get_ability( 'site-switchboard/update-post-seo' )->execute( array( 'post_id' => $post, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => $news ) ) );
		$this->assertNotWPError( $seo );
		$this->assertEquals( $news, get_post_meta( $post, '_yoast_wpseo_primary_category', true ) );

		$denied = wp_get_ability( 'site-switchboard/list-users' )->execute( array() );
		$this->assertWPError( $denied );
		unregister_post_type( 'katina_link' );
	}

	public function test_the_connect_page_and_profile_form_offer_editorial(): void {
		ob_start();
		\RebelCode\SiteSwitchboard\Admin\Connect\Page::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<option value="preset:editorial">Editorial</option>', $html );

		$_GET['profile'] = 'new';
		ob_start();
		Admin::render();
		$form = (string) ob_get_clean();
		unset( $_GET['profile'] );
		$this->assertStringContainsString( '<option value="editorial">Editorial</option>', $form );
	}
}
