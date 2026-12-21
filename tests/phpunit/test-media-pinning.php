<?php

namespace RebelCode\SiteSwitchboard\Tests;

class Test_Media_Pinning extends AbilitiesTestCase {

	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	/**
	 * The address the host "resolves to" when the plugin checks it. The
	 * pinned-download test needs it on a local interface.
	 */
	private const CHECKED_IP = '93.184.214.14';

	/** @var resource|null */
	private $server;

	private string $docroot = '';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'site_switchboard_resolve_host', static fn() => array( self::CHECKED_IP ), 20 );
	}

	public function tear_down(): void {
		if ( $this->server ) {
			proc_terminate( $this->server );
			proc_close( $this->server );
			$this->server = null;
		}
		if ( '' !== $this->docroot ) {
			array_map( 'unlink', glob( $this->docroot . '/*' ) );
			rmdir( $this->docroot );
			$this->docroot = '';
		}
		parent::tear_down();
	}

	private function serve_png( string $ip = '127.0.0.1' ): string {
		$this->docroot = sys_get_temp_dir() . '/ssb-pin-' . wp_generate_password( 8, false );
		mkdir( $this->docroot );
		file_put_contents( $this->docroot . '/dot.png', base64_decode( self::PNG ) ); // phpcs:ignore
		$this->server = proc_open( array( PHP_BINARY, '-S', $ip . ':8080', '-t', $this->docroot ), array( array( 'pipe', 'r' ), array( 'file', '/dev/null', 'w' ), array( 'file', $this->docroot . '/access.log', 'w' ) ), $pipes );
		for ( $i = 0; $i < 50; $i++ ) {
			$socket = @fsockopen( $ip, 8080 ); // phpcs:ignore
			if ( $socket ) {
				fclose( $socket ); // phpcs:ignore
				return 'http://' . $ip . ':8080/dot.png';
			}
			usleep( 100000 );
		}
		$this->fail( 'the fixture server did not start' );
	}

	private function served(): int {
		usleep( 200000 );
		return substr_count( (string) file_get_contents( $this->docroot . '/access.log' ), 'GET /dot.png' ); // phpcs:ignore
	}

	/**
	 * @return int[]
	 */
	private function attachment_ids(): array {
		return get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);
	}

	public function test_from_url_downloads_from_the_checked_address_when_the_host_now_answers_elsewhere(): void {
		$probe = @stream_socket_server( 'tcp://' . self::CHECKED_IP . ':0' ); // phpcs:ignore
		if ( ! $probe ) {
			$this->markTestSkipped( self::CHECKED_IP . ' is not on a local interface here.' );
		}
		fclose( $probe ); // phpcs:ignore
		$this->serve_png( self::CHECKED_IP );
		add_filter( 'http_request_host_is_external', '__return_true' );
		$url = 'http://localhost:8080/dot.png';

		$this->assertSame( '127.0.0.1', gethostbyname( 'localhost' ), 'control: at connect time the host answers with loopback' );
		$this->assertWPError( wp_safe_remote_get( $url ), 'control: an unpinned request goes to loopback, where nothing listens' );
		$this->assertSame( 0, $this->served() );

		$before = $this->attachment_ids();
		$result = $this->assertOk( $this->run_ability( 'upload-media-from-url', array( 'url' => $url ) ) );
		$this->assertSame( 1, $this->served() );
		$this->assertCount( count( $before ) + 1, $this->attachment_ids() );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertSame( base64_decode( self::PNG ), file_get_contents( get_attached_file( $result['id'] ) ) ); // phpcs:ignore
	}

	public function test_from_url_goes_over_curl_even_when_another_transport_is_preferred(): void {
		$started = array();
		add_action(
			'requests-requests.before_request',
			static function ( $url, $headers, $data, $type, &$options ) {
				$options['transport'] = \WpOrg\Requests\Transport\Fsockopen::class;
			},
			10,
			5
		);
		add_action(
			'requests-fsockopen.before_request',
			static function () use ( &$started ) {
				$started[] = 'fsockopen';
				throw new \WpOrg\Requests\Exception( 'stopped before connecting', 'test' );
			}
		);
		add_action(
			'requests-curl.before_send',
			static function () use ( &$started ) {
				$started[] = 'curl';
				throw new \WpOrg\Requests\Exception( 'stopped before connecting', 'test' );
			}
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://' . self::CHECKED_IP . '/a.png' ) );
		$this->assertWPError( $result );
		$this->assertSame( array( 'curl' ), $started );
	}

	public function test_from_url_refuses_before_connecting_when_the_request_is_switched_to_fsockopen(): void {
		$url = str_replace( '127.0.0.1', 'localhost', $this->serve_png() );
		add_filter( 'http_request_host_is_external', '__return_true' );
		$to_fsockopen = static function ( $url, $headers, $data, $type, &$options ) {
			$options['transport'] = \WpOrg\Requests\Transport\Fsockopen::class;
		};

		add_action( 'requests-requests.before_request', $to_fsockopen, PHP_INT_MAX, 5 );
		$control = wp_safe_remote_get( $url );
		remove_action( 'requests-requests.before_request', $to_fsockopen, PHP_INT_MAX );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $control ), 'control: over fsockopen the host reaches the loopback fixture' );
		$this->assertSame( 1, $this->served() );

		// Registered once the plugin's own hooks are in place, so it runs after them.
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( $to_fsockopen ) {
				add_action( 'requests-requests.before_request', $to_fsockopen, PHP_INT_MAX, 5 );
				return $pre;
			}
		);
		$attachments = $this->attachment_ids();
		$result      = $this->run_ability( 'upload-media-from-url', array( 'url' => $url ) );
		remove_action( 'requests-requests.before_request', $to_fsockopen, PHP_INT_MAX );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_fetch_unsupported', $result->get_error_code() );
		$this->assertSame( 1, $this->served(), 'nothing reached the fixture' );
		$this->assertSame( $attachments, $this->attachment_ids() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_from_url_discards_a_download_from_an_address_that_was_not_checked(): void {
		$url = $this->serve_png();
		add_filter( 'http_request_host_is_external', '__return_true' );

		$control = wp_safe_remote_get( $url );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $control ), 'control: the fixture answers on loopback' );
		$this->assertSame( base64_decode( self::PNG ), wp_remote_retrieve_body( $control ) ); // phpcs:ignore

		$attachments = $this->attachment_ids();
		$result      = $this->run_ability( 'upload-media-from-url', array( 'url' => $url ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_fetch_failed', $result->get_error_code() );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
		$this->assertSame( $attachments, $this->attachment_ids() );
	}

	public function test_from_url_checks_the_connected_address_on_every_redirect_hop(): void {
		$url = $this->serve_png();
		add_filter( 'http_request_host_is_external', '__return_true' );
		$hops = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $requested ) use ( &$hops, $url ) {
				$hops[] = $requested;
				if ( $requested === $url ) {
					return $pre;
				}
				return array(
					'headers'  => array( 'location' => $url ),
					'body'     => '',
					'response' => array(
						'code'    => 302,
						'message' => 'Found',
					),
					'cookies'  => array(),
					'filename' => $args['filename'],
				);
			},
			10,
			3
		);
		$result = $this->run_ability( 'upload-media-from-url', array( 'url' => 'https://' . self::CHECKED_IP . '/start' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_fetch_failed', $result->get_error_code() );
		$this->assertSame( array( 'https://' . self::CHECKED_IP . '/start', $url ), $hops );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}
}
