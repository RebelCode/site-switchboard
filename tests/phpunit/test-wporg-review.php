<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Comments;
use RebelCode\SiteSwitchboard\Abilities\ErrorLog;
use RebelCode\SiteSwitchboard\Abilities\Inventory;
use RebelCode\SiteSwitchboard\Abilities\Media;
use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Abilities\Terms;
use RebelCode\SiteSwitchboard\Abilities\Users;
use RebelCode\SiteSwitchboard\Admin\Screens\AuditScreen;
use RebelCode\SiteSwitchboard\Approvals\Endpoint;
use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\ExecutionGate;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;

class Test_Wporg_Review extends TestCase {

	public function test_approval_page_links_its_stylesheet_instead_of_inline_css(): void {
		$page = array(
			'code'     => 403,
			'state'    => 'invalid',
			'title'    => 'Title',
			'message'  => 'Message',
			'approval' => null,
			'form'     => null,
			'link'     => '',
			'redirect' => '',
		);
		$first = Endpoint::render( $page );
		$this->assertStringNotContainsString( '<style', $first );
		$this->assertMatchesRegularExpression( "#<link rel='stylesheet' id='site-switchboard-approval-css' href='[^']+/assets/approval\.css#", $first );
		$this->assertSame( $first, Endpoint::render( $page ), 'a second render prints the stylesheet again' );
		$this->assertFileExists( SITE_SWITCHBOARD_DIR . 'assets/approval.css' );
	}

	public function test_shipped_php_prints_no_style_or_script_tags(): void {
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( SITE_SWITCHBOARD_DIR . 'src', \FilesystemIterator::SKIP_DOTS ) );
		$found = array();
		$count = 0;
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$count;
			if ( preg_match( '#<(style|script)[\s>]#i', (string) file_get_contents( $file->getPathname() ) ) ) {
				$found[] = $file->getPathname();
			}
		}
		$this->assertGreaterThan( 100, $count );
		$this->assertSame( array(), $found );
	}

	public function test_upload_route_has_a_real_permission_check(): void {
		$routes = rest_get_server()->get_routes();
		$route  = $routes['/site-switchboard/v1/upload/(?P<token>[A-Za-z0-9]{40})'][0] ?? array();
		$this->assertNotEmpty( $route );
		$this->assertNotSame( '__return_true', $route['permission_callback'] );
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/v1/upload/' . str_repeat( 'a', 40 ) );
		$request->set_url_params( array( 'token' => str_repeat( 'a', 40 ) ) );
		$result = call_user_func( $route['permission_callback'], $request );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_upload_url_invalid', $result->get_error_code() );
	}

	public function test_audit_filters_are_read_one_field_at_a_time(): void {
		Audit::log( 'sample_event', array( 'ability' => 'x/y' ) );
		$_GET = array(
			'event'  => array( 'sample_event' ),
			'client' => array( 'someone' ),
			'user'   => '0',
			'from'   => array( '2020-01-01' ),
			'to'     => wp_slash( '2099-01-01' ),
			'paged'  => '1',
		);
		ob_start();
		AuditScreen::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'sample_event', $html, 'array values are dropped, so nothing is filtered out' );
		$this->assertStringContainsString( 'name="to" value="2099-01-01"', $html );
		$this->assertStringContainsString( 'name="from" value=""', $html );
	}

	public function test_rest_route_control_characters_are_sanitized_without_widening_the_exact_match(): void {
		$uri                    = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/';
		$_POST                  = array();

		$_GET = array( 'rest_route' => '/site-switchboard/mcp' );
		$this->assertTrue( BearerAuth::is_exact_mcp_request(), 'control' );

		$_GET  = array( 'rest_route' => "/site-switchboard/mcp\n" );
		$route = BearerAuth::request_route();
		$this->assertNotSame( '', $route );
		$this->assertSame( 0, preg_match( '/[\x00-\x1f]/', $route ), 'no raw control characters' );
		$this->assertFalse( BearerAuth::is_exact_mcp_request(), 'plugin-issued credentials still need the exact route' );
		$this->assertTrue( Server::is_mcp_request(), 'the MCP rules still apply' );

		$_GET = array( 'rest_route' => "/site-switchboard/m\x01cp" );
		$this->assertFalse( BearerAuth::is_mcp_request() );
		$this->assertTrue( Server::is_mcp_request(), 'the lenient match errs towards applying the rules' );

		$_POST = array( 'rest_route' => array( '/site-switchboard/mcp' ) );
		$_GET  = array();
		$this->assertSame( '', BearerAuth::request_route() );
		$this->assertFalse( Server::is_mcp_request() );

		$_POST = array();
		if ( null === $uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $uri;
		}
	}

	public function test_ability_string_inputs_are_sanitized_where_they_are_read(): void {
		$this->grant_network_power();
		$seen    = array();
		$capture = static function ( $query ) use ( &$seen ) {
			$seen[] = $query->query_vars;
		};
		add_action( 'pre_get_posts', $capture );
		add_action( 'pre_get_users', $capture );
		add_action( 'pre_get_comments', $capture );
		$terms = array();
		$args  = static function ( $args ) use ( &$terms ) {
			$terms[] = $args;
			return $args;
		};
		add_filter( 'get_terms_args', $args );

		Posts::list_posts( array( 'search' => '<em>needle</em>', 'orderby' => 'Title"', 'order' => 'asc"' ) );
		$this->assertSame( 'needle', $seen[0]['s'] );
		$this->assertSame( 'title', $seen[0]['orderby'] );
		$this->assertSame( 'ASC', $seen[0]['order'] );

		$seen = array();
		Posts::list_posts( array( 'orderby' => 'id' ) );
		$this->assertSame( 'ID', $seen[0]['orderby'] );

		$seen = array();
		Media::list_media( array( 'search' => '<em>needle</em>', 'mime_type' => 'image/<png>' ) );
		$this->assertSame( 'needle', $seen[0]['s'] );
		$this->assertSame( 'image/png', $seen[0]['post_mime_type'] );

		$seen = array();
		Inventory::search( array( 'query' => '<em>needle</em>' ) );
		$this->assertSame( 'needle', $seen[0]['s'] );

		$seen = array();
		Users::list_users( array( 'search' => '<em>needle</em>', 'role' => 'Editor<x>' ) );
		$this->assertSame( '*needle*', $seen[0]['search'] );
		$this->assertSame( 'editorx', $seen[0]['role'] );

		Settings::update( array( 'share_customer_contact' => true ) );
		$seen = array();
		Comments::list_comments( array( 'search' => '<em>needle</em>' ) );
		$this->assertSame( 'needle', $seen[0]['search'] );

		Terms::list_terms( array( 'search' => '<em>needle</em>' ) );
		$this->assertSame( 'needle', $terms[0]['search'] );

		remove_action( 'pre_get_posts', $capture );
		remove_action( 'pre_get_users', $capture );
		remove_action( 'pre_get_comments', $capture );
		remove_filter( 'get_terms_args', $args );
	}

	public function test_error_log_search_is_sanitized(): void {
		$log = trailingslashit( get_temp_dir() ) . 'site-switchboard-review-' . wp_generate_password( 8, false ) . '.log';
		file_put_contents( $log, "PHP Warning: needle in the first line\nPHP Warning: nothing here\n" );
		$path = static function () use ( $log ) {
			return $log;
		};
		add_filter( 'site_switchboard_error_log_path', $path );
		$result = ErrorLog::read( array( 'search' => '<em>needle</em>' ) );
		remove_filter( 'site_switchboard_error_log_path', $path );
		unlink( $log );
		$this->assertIsArray( $result );
		$this->assertCount( 1, $result['lines'] );
		$this->assertStringContainsString( 'needle in the first line', $result['lines'][0] );
	}

	public function test_the_failure_watch_wraps_only_this_plugins_abilities(): void {
		$callback = static function () {
			return 'ran';
		};
		$other    = ExecutionGate::watch_failures( array( 'execute_callback' => $callback ), 'other-plugin/thing' );
		$this->assertSame( $callback, $other['execute_callback'] );
		$ours = ExecutionGate::watch_failures( array( 'execute_callback' => $callback ), Registry::PREFIX . 'thing' );
		$this->assertNotSame( $callback, $ours['execute_callback'], 'control' );
		$this->assertSame( 'ran', ( $ours['execute_callback'] )() );
	}
}
