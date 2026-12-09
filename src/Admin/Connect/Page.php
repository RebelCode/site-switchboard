<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Connect;

use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Doctor\AppPassword;
use RebelCode\SiteSwitchboard\Doctor\Doctor;
use RebelCode\SiteSwitchboard\Doctor\Fixes;
use RebelCode\SiteSwitchboard\Doctor\WellKnownConflicts;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\ToolGate\Notice;

defined( 'ABSPATH' ) || exit;

final class Page {

	public static function boot(): void {
		add_action( 'site_switchboard_admin_page_' . Menu::SLUG, array( __CLASS__, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_site_switchboard_doctor', array( __CLASS__, 'handle_fix' ) );
		add_action( 'wp_ajax_site_switchboard_app_password', array( __CLASS__, 'handle_app_password' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => Menu::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || Menu::SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		wp_enqueue_style( 'site-switchboard-connect', SITE_SWITCHBOARD_URL . 'assets/connect.css', array(), SITE_SWITCHBOARD_VERSION );
		wp_enqueue_script( 'site-switchboard-connect', SITE_SWITCHBOARD_URL . 'assets/connect.js', array(), SITE_SWITCHBOARD_VERSION, true );
		wp_localize_script(
			'site-switchboard-connect',
			'siteSwitchboardConnect',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( AppPassword::NONCE ),
				'placeholder' => Clients::BASIC_PLACEHOLDER,
				'copied'      => __( 'Copied', 'site-switchboard' ),
				'copy'        => __( 'Copy', 'site-switchboard' ),
				'failed'      => __( 'Could not create a password.', 'site-switchboard' ),
			)
		);
	}

	public static function handle_fix(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Fixes::process() verifies the nonce passed in and the capability before acting.
		$action = isset( $_POST['site_switchboard_action'] ) ? sanitize_key( wp_unslash( $_POST['site_switchboard_action'] ) ) : '';
		$nonce  = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = Fixes::process( $action, $nonce );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) ( $result->get_error_data()['status'] ?? 403 ) ) );
		}

		wp_safe_redirect(
			self::url(
				array(
					'site_switchboard_done' => $action,
					'site_switchboard_ok'   => $result['ok'] ? '1' : '0',
				)
			) . '#site-switchboard-doctor'
		);
		exit;
	}

	public static function handle_app_password(): void {
		$nonce  = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- AppPassword::create() verifies this nonce.
		$choice = isset( $_POST['profile'] ) ? sanitize_text_field( wp_unslash( $_POST['profile'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- AppPassword::create() verifies the nonce.
		$result = AppPassword::create( $nonce, $choice );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 400 ) );
		}
		wp_send_json_success( $result );
	}

	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$url = Server::endpoint_url();

		echo '<div class="wrap site-switchboard-connect">';
		echo '<h1>' . esc_html__( 'Connect an AI client', 'site-switchboard' ) . '</h1>';

		self::render_notice();
		Notice::render_stale();
		WellKnownConflicts::render_notice( false );

		echo '<section class="site-switchboard-card site-switchboard-endpoint">';
		echo '<h2>' . esc_html__( 'Endpoint URL', 'site-switchboard' ) . '</h2>';
		echo '<div class="site-switchboard-copyrow"><code id="site-switchboard-endpoint">' . esc_html( $url ) . '</code>';
		echo '<button type="button" class="button" data-site-switchboard-copy="' . esc_attr( $url ) . '">' . esc_html__( 'Copy', 'site-switchboard' ) . '</button></div>';
		echo '<p class="description">' . esc_html__( 'Every client below connects to this address. Run the checks further down if one of them fails to connect.', 'site-switchboard' ) . '</p>';
		echo '</section>';

		echo '<section class="site-switchboard-card">';
		echo '<h2>' . esc_html__( 'Set up your client', 'site-switchboard' ) . '</h2>';
		foreach ( Clients::all( $url ) as $i => $client ) {
			self::render_client( $client, 0 === $i );
		}
		echo '</section>';

		self::render_app_password();
		self::render_doctor();

		echo '</div>';
	}

	private static function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['site_switchboard_done'], $_GET['site_switchboard_ok'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['site_switchboard_done'] ) );
		$ok     = '1' === sanitize_text_field( wp_unslash( $_GET['site_switchboard_ok'] ) );
		// phpcs:enable
		$labels = Fixes::labels();
		if ( ! isset( $labels[ $action ] ) ) {
			return;
		}
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s: %3$s</p></div>',
			esc_attr( $ok ? 'notice-success' : 'notice-error' ),
			esc_html( $labels[ $action ] ),
			esc_html( $ok ? __( 'done.', 'site-switchboard' ) : __( 'could not be completed.', 'site-switchboard' ) )
		);
	}

	/**
	 * @param array<string,mixed> $client
	 */
	private static function render_client( array $client, bool $open ): void {
		echo '<details class="site-switchboard-client"' . ( $open ? ' open' : '' ) . ' id="site-switchboard-client-' . esc_attr( $client['id'] ) . '">';
		echo '<summary>' . esc_html( $client['label'] ) . '</summary>';
		echo '<div class="site-switchboard-client-body"><ol>';
		foreach ( $client['steps'] as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';

		if ( '' !== $client['snippet'] ) {
			self::code_block( $client['snippet'] );
		}
		foreach ( $client['notes'] as $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}
		if ( '' !== $client['basic'] ) {
			echo '<h4>' . esc_html__( 'Application Password', 'site-switchboard' ) . '</h4>';
			self::code_block( $client['basic'], true );
		}
		echo '<p class="site-switchboard-source"><a href="' . esc_url( $client['source'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Official documentation', 'site-switchboard' ) . '</a></p>';
		echo '</div></details>';
	}

	private static function code_block( string $code, bool $with_basic = false ): void {
		echo '<div class="site-switchboard-code"><pre' . ( $with_basic ? ' data-site-switchboard-basic' : '' ) . '>' . esc_html( $code ) . '</pre>';
		echo '<button type="button" class="button button-small" data-site-switchboard-copy-sibling>' . esc_html__( 'Copy', 'site-switchboard' ) . '</button></div>';
	}

	private static function render_app_password(): void {
		echo '<section class="site-switchboard-card" id="site-switchboard-apppass">';
		echo '<h2>' . esc_html__( 'Application Password', 'site-switchboard' ) . '</h2>';
		echo '<p>' . esc_html__( 'Clients that run on your own computer, such as Claude Desktop, Claude Code, Cursor and VS Code, can use a username and an Application Password instead of signing in with OAuth. Create one here, and the snippets above fill in the Authorization header for you.', 'site-switchboard' ) . '</p>';
		echo '<p>' . esc_html__( 'It works only on the MCP endpoint. The agent acts as you, with the tools, role ceiling and limits of the profile you pick.', 'site-switchboard' ) . '</p>';
		self::render_profile_picker();
		echo '<p><button type="button" class="button button-primary" id="site-switchboard-create-apppass">' . esc_html__( 'Create one for me', 'site-switchboard' ) . '</button></p>';
		echo '<div id="site-switchboard-apppass-result" hidden>';
		echo '<p>' . esc_html__( 'Shown once. Copy it now; WordPress cannot show it again.', 'site-switchboard' ) . '</p>';
		echo '<dl class="site-switchboard-kv"><dt>' . esc_html__( 'Username', 'site-switchboard' ) . '</dt><dd><code id="site-switchboard-apppass-user"></code></dd>';
		echo '<dt>' . esc_html__( 'Password', 'site-switchboard' ) . '</dt><dd><code id="site-switchboard-apppass-pass"></code></dd>';
		echo '<dt>' . esc_html__( 'Authorization header', 'site-switchboard' ) . '</dt><dd><code id="site-switchboard-apppass-header"></code></dd></dl>';
		echo '</div><p class="description" id="site-switchboard-apppass-error" hidden></p>';
		echo '<p class="description">' . esc_html__( 'You can revoke it any time under Users, then Profile, in the Application Passwords list.', 'site-switchboard' ) . '</p>';
		echo '</section>';
	}

	private static function render_profile_picker(): void {
		$choices   = Profiles::consent_choices( wp_get_current_user() );
		$existing  = '';
		$presets   = '';
		$preferred = 'preset:' . Presets::DEFAULT_PRESET;
		foreach ( $choices as $key => $choice ) {
			$option = '<option value="' . esc_attr( (string) $key ) . '"' . selected( $key, $preferred, false ) . '>' . esc_html( (string) $choice['label'] ) . '</option>';
			if ( 0 === strpos( (string) $key, 'profile:' ) ) {
				$existing .= $option;
			} else {
				$presets .= $option;
			}
		}
		echo '<p class="site-switchboard-profile-pick"><label for="site-switchboard-apppass-profile"><strong>' . esc_html__( 'Profile', 'site-switchboard' ) . '</strong></label> ';
		echo '<select id="site-switchboard-apppass-profile">';
		if ( '' !== $presets ) {
			echo '<optgroup label="' . esc_attr__( 'New profile from a preset', 'site-switchboard' ) . '">' . wp_kses( $presets, array( 'option' => array( 'value' => true, 'selected' => true ) ) ) . '</optgroup>';
		}
		if ( '' !== $existing ) {
			echo '<optgroup label="' . esc_attr__( 'Existing profile', 'site-switchboard' ) . '">' . wp_kses( $existing, array( 'option' => array( 'value' => true, 'selected' => true ) ) ) . '</optgroup>';
		}
		echo '</select></p>';
	}

	private static function render_doctor(): void {
		$last = Doctor::last();

		echo '<section class="site-switchboard-card" id="site-switchboard-doctor">';
		echo '<h2>' . esc_html__( 'Connection doctor', 'site-switchboard' ) . '</h2>';
		echo '<p>' . esc_html__( 'Sends test requests from this server to its own address and tells you what would stop an AI client from connecting.', 'site-switchboard' ) . '</p>';
		self::fix_form( Fixes::RUN, true );

		if ( null === $last ) {
			echo '<p class="description">' . esc_html__( 'No checks have been run yet.', 'site-switchboard' ) . '</p></section>';
			return;
		}

		$counts = Doctor::counts( $last['results'] );
		echo '<p class="site-switchboard-summary">';
		/* translators: %s: time difference such as "5 minutes" */
		echo esc_html( sprintf( __( 'Last run %s ago.', 'site-switchboard' ), human_time_diff( (int) $last['time'] ) ) ) . ' ';
		/* translators: 1: passed count, 2: warning count, 3: failed count */
		echo esc_html( sprintf( __( '%1$d passed, %2$d warnings, %3$d failed.', 'site-switchboard' ), $counts['pass'], $counts['warn'], $counts['fail'] ) );
		echo '</p>';

		echo '<ul class="site-switchboard-results">';
		foreach ( $last['results'] as $result ) {
			self::render_result( $result );
		}
		echo '</ul></section>';
	}

	/**
	 * @param array<string,mixed> $result
	 */
	private static function render_result( array $result ): void {
		$status = in_array( $result['status'], array( 'pass', 'warn', 'fail' ), true ) ? $result['status'] : 'warn';
		$names  = array(
			'pass' => __( 'Pass', 'site-switchboard' ),
			'warn' => __( 'Warning', 'site-switchboard' ),
			'fail' => __( 'Fail', 'site-switchboard' ),
		);

		echo '<li class="site-switchboard-result site-switchboard-' . esc_attr( $status ) . '" data-check="' . esc_attr( $result['id'] ) . '">';
		echo '<div class="site-switchboard-result-head"><span class="site-switchboard-badge">' . esc_html( $names[ $status ] ) . '</span><strong>' . esc_html( $result['label'] ) . '</strong></div>';
		echo '<p>' . esc_html( $result['message'] ) . '</p>';

		if ( 'pass' !== $status ) {
			if ( $result['steps'] ) {
				echo '<ul class="site-switchboard-steps">';
				foreach ( $result['steps'] as $step ) {
					echo '<li>' . esc_html( $step ) . '</li>';
				}
				echo '</ul>';
			}
			if ( '' !== $result['snippet'] ) {
				self::code_block( $result['snippet'] );
			}
			$buttons = array_filter( (array) $result['fixes'], array( Fixes::class, 'applicable' ) );
			if ( $buttons ) {
				echo '<div class="site-switchboard-fixes">';
				foreach ( $buttons as $action ) {
					self::fix_form( (string) $action, false );
				}
				echo '</div>';
			}
			if ( $result['docs'] ) {
				echo '<p class="site-switchboard-source">';
				$links = array();
				foreach ( $result['docs'] as $doc ) {
					$links[] = '<a href="' . esc_url( $doc[1] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $doc[0] ) . '</a>';
				}
				echo wp_kses(
					implode( ' &middot; ', $links ),
					array(
						'a' => array(
							'href'   => true,
							'target' => true,
							'rel'    => true,
						),
					)
				);
				echo '</p>';
			}
		}
		echo '</li>';
	}

	private static function fix_form( string $action, bool $primary ): void {
		$labels = Fixes::labels();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="site-switchboard-inline">';
		echo '<input type="hidden" name="action" value="site_switchboard_doctor" />';
		echo '<input type="hidden" name="site_switchboard_action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( Fixes::NONCE );
		echo '<button type="submit" class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $labels[ $action ] ) . '</button>';
		echo '</form>';
	}
}
