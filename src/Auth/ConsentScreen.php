<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Auth;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * The OAuth authorization endpoint: a hidden admin screen where the signed-in
 * user approves or denies a client. Logged-out visitors are sent through the
 * login screen and back by wp-admin itself.
 *
 * Administrators pick a profile preset (or an existing profile). Everyone
 * else can only approve a profile an administrator issued to them, so nobody
 * has to be made an administrator to connect.
 */
final class ConsentScreen {

	public const SLUG = 'site-switchboard-authorize';

	private const PARAMS = array( 'client_id', 'redirect_uri', 'response_type', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'scope' );

	/** @var array<string,mixed>|null */
	private static ?array $request = null;
	private static string $error = '';
	private static string $return_url = '';

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register' ), 20 );
	}

	public static function capability(): string {
		return 'read';
	}

	public static function register(): void {
		$hook = add_submenu_page(
			'',
			__( 'Connect an app', 'site-switchboard' ),
			__( 'Connect an app', 'site-switchboard' ),
			self::capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle' ) );
		}
	}

	public static function handle(): void {
		wp_enqueue_style( 'site-switchboard-connect', SITE_SWITCHBOARD_URL . 'assets/connect.css', array(), SITE_SWITCHBOARD_VERSION );
		$GLOBALS['title'] = __( 'Connect an app', 'site-switchboard' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- hidden admin pages have no menu title for the admin header.

		if ( ! current_user_can( self::capability() ) || empty( Profiles::consent_choices( wp_get_current_user() ) ) ) {
			wp_die( esc_html__( 'You are not allowed to connect apps to this site. Ask a site administrator to set up a connection for you.', 'site-switchboard' ), 403 );
		}

		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		$params  = self::read_params( $is_post );

		try {
			$request = AuthorizationServer::validate_authorization_request( $params );
		} catch ( OAuthError $e ) {
			self::$error = $e->getMessage();
			return;
		} catch ( RedirectableError $e ) {
			// Anyone can register a client, so an error on a link the user
			// only followed must not bounce them on automatically: that
			// would make this page an open redirect. Once they've acted on
			// the form, returning them to the app is expected.
			if ( $is_post ) {
				self::redirect( $e->redirect_url() );
			}
			self::$error      = $e->getMessage();
			self::$return_url = $e->redirect_url();
			return;
		}

		if ( ! $is_post ) {
			self::$request = $request;
			return;
		}

		check_admin_referer( 'site_switchboard_authorize_' . $request['client']['client_id'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		if ( 'approve' !== $decision ) {
			Audit::log( 'oauth_denied', array( 'client_id' => (string) $request['client']['client_id'] ) );
			self::redirect( AuthorizationServer::deny( $request ) );
		}

		$user = wp_get_current_user();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$role = isset( $_POST['ceiling_role'] ) ? sanitize_key( wp_unslash( $_POST['ceiling_role'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$choice = isset( $_POST['profile'] ) ? sanitize_text_field( wp_unslash( $_POST['profile'] ) ) : '';
		if ( '' !== $role && ! isset( RoleCeiling::allowed_roles( $user )[ $role ] ) ) {
			self::$request = $request;
			self::$error   = __( 'Choose a role from the list.', 'site-switchboard' );
			return;
		}

		$profile_id = Profiles::profile_for_choice( $choice, $user, $role, (string) $request['client']['client_name'] );
		$profile    = Repository::get( $profile_id );
		if ( null === $profile ) {
			self::$request = $request;
			self::$error   = __( 'Choose one of the profiles in the list.', 'site-switchboard' );
			return;
		}

		self::redirect( AuthorizationServer::approve( $request, $user->ID, $profile['ceiling_role'], $profile_id ) );
	}

	public static function render(): void {
		echo '<div class="wrap site-switchboard-consent">';

		if ( null === self::$request ) {
			echo '<h1>' . esc_html__( 'Connect an app', 'site-switchboard' ) . '</h1>';
			echo '<div class="notice notice-error inline"><p>' . esc_html( '' !== self::$error ? self::$error : __( 'This link is missing the details of the app to connect. Start the connection again from the app.', 'site-switchboard' ) ) . '</p></div>';
			if ( '' !== self::$return_url ) {
				$host = (string) wp_parse_url( self::$return_url, PHP_URL_HOST );
				printf(
					'<p><a class="button" href="%1$s" rel="noopener noreferrer">%2$s</a></p>',
					esc_url( self::$return_url, array( strtolower( (string) wp_parse_url( self::$return_url, PHP_URL_SCHEME ) ) ) ),
					/* translators: %s: host name of the app's return address */
					esc_html( sprintf( __( 'Return to %s', 'site-switchboard' ), '' !== $host ? $host : __( 'the app', 'site-switchboard' ) ) )
				);
			}
			echo '</div>';
			return;
		}

		$request  = self::$request;
		$client   = $request['client'];
		$user     = wp_get_current_user();
		$roles    = RoleCeiling::allowed_roles( $user );
		$choices  = Profiles::consent_choices( $user );
		$host     = (string) wp_parse_url( (string) $request['redirect_uri'], PHP_URL_HOST );
		$site     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		/* translators: 1: app name, 2: site name */
		echo '<h1>' . esc_html( sprintf( __( 'Connect %1$s to %2$s?', 'site-switchboard' ), $client['client_name'], $site ) ) . '</h1>';

		if ( '' !== self::$error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::$error ) . '</p></div>';
		}

		echo '<p class="site-switchboard-consent-destination">' . esc_html__( 'Access goes to:', 'site-switchboard' ) . ' <strong>' . esc_html( self::destination( (string) $request['redirect_uri'] ) ) . '</strong></p>';

		echo '<p>' . esc_html__( 'An AI app is asking to work on this site as you, through MCP. Only approve it if you started this connection yourself.', 'site-switchboard' ) . ' ' . esc_html__( 'Once approved, the assistant can read and edit the content you approve, within the role ceiling you set.', 'site-switchboard' ) . '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'App', 'site-switchboard' ) . '</th><td><strong>' . esc_html( $client['client_name'] ) . '</strong> <span class="site-switchboard-unverified">' . esc_html__( 'Unverified', 'site-switchboard' ) . '</span><p class="description">' . esc_html__( 'The app registered itself, so its name hasn\'t been checked. Check where access goes, shown above.', 'site-switchboard' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Sends you back to', 'site-switchboard' ) . '</th><td><code>' . esc_html( (string) $request['redirect_uri'] ) . '</code>';
		if ( RedirectUri::is_loopback( (string) $request['redirect_uri'] ) ) {
			echo '<p class="description">' . esc_html__( 'An app running on your own computer.', 'site-switchboard' ) . '</p>';
		} else {
			/* translators: %s: host name */
			echo '<p class="description">' . esc_html( sprintf( __( 'The approval is delivered to %s.', 'site-switchboard' ), $host ) ) . '</p>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Acting as', 'site-switchboard' ) . '</th><td>' . esc_html( $user->display_name ) . '</td></tr>';
		echo '</tbody></table>';

		echo '<form method="post" action="' . esc_url( Endpoints::authorization_url() ) . '">';
		wp_nonce_field( 'site_switchboard_authorize_' . $client['client_id'] );

		$hidden = array(
			'client_id'             => (string) $client['client_id'],
			'redirect_uri'          => (string) $request['redirect_uri'],
			'response_type'         => 'code',
			'state'                 => (string) $request['state'],
			'code_challenge'        => (string) $request['code_challenge'],
			'code_challenge_method' => Pkce::METHOD,
			'resource'              => (string) $request['resource'],
			'scope'                 => (string) $request['scope'],
		);
		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}

		echo '<h2>' . esc_html__( 'What it can do', 'site-switchboard' ) . '</h2>';
		echo '<fieldset class="site-switchboard-profile-choices">';
		$first = true;
		foreach ( $choices as $key => $choice ) {
			echo '<p><label><input type="radio" name="profile" value="' . esc_attr( (string) $key ) . '"' . checked( $first, true, false ) . '> <strong>' . esc_html( (string) $choice['label'] ) . '</strong></label><br>';
			echo '<span class="description">' . esc_html( (string) $choice['description'] ) . '</span><br>';
			echo '<span class="description">' . esc_html( implode( ' | ', Profiles::describe( $choice['profile'] ) ) ) . '</span></p>';
			$first = false;
		}
		echo '</fieldset>';

		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="site-switchboard-ceiling">' . esc_html__( 'Most it can do', 'site-switchboard' ) . '</label></th><td>';
		echo '<select id="site-switchboard-ceiling" name="ceiling_role">';
		echo '<option value="">' . esc_html__( 'As set by the profile', 'site-switchboard' ) . '</option>';
		foreach ( $roles as $role => $label ) {
			echo '<option value="' . esc_attr( $role ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The app gets your access, limited to the profile and to this role. Every change it makes is recorded and can be undone, and you can disconnect it any time under Site Switchboard > Connections.', 'site-switchboard' ) . '</p>';
		echo '</td></tr></tbody></table>';

		echo '<p class="submit">';
		echo '<button type="submit" name="decision" value="approve" class="button button-primary">' . esc_html__( 'Approve', 'site-switchboard' ) . '</button> ';
		echo '<button type="submit" name="decision" value="deny" class="button">' . esc_html__( 'Deny', 'site-switchboard' ) . '</button>';
		echo '</p></form></div>';
	}

	/**
	 * Where the approval is delivered, in words a person can check.
	 */
	private static function destination( string $uri ): string {
		$scheme = strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $uri, PHP_URL_HOST );
		if ( RedirectUri::is_loopback( $uri ) ) {
			$port = (int) wp_parse_url( $uri, PHP_URL_PORT );
			/* translators: %s: host and port, such as 127.0.0.1:33418 */
			return sprintf( __( 'an app on this computer (%s)', 'site-switchboard' ), $host . ( $port > 0 ? ':' . $port : '' ) );
		}
		if ( 'https' === $scheme ) {
			return $host;
		}
		/* translators: %s: the app's URL scheme, such as cursor:// */
		return sprintf( __( 'the app that opens %s links on your device', 'site-switchboard' ), $scheme . '://' . $host );
	}

	/**
	 * @return array<string,string>
	 */
	private static function read_params( bool $is_post ): array {
		$params = array();
		foreach ( self::PARAMS as $key ) {
			// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked before a POST acts and GET only renders; each value is sanitized per key just below (redirect_uri keeps its scheme and %-escapes, so sanitize_text_field does not fit).
			if ( $is_post ) {
				$raw = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
			} else {
				$raw = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
			}
			// phpcs:enable
			if ( 'redirect_uri' === $key ) {
				// Native apps use their own schemes (cursor://), which esc_url_raw
				// would strip. Only control characters and spaces go; the value
				// must then match a registered URI exactly.
				$params[ $key ] = (string) preg_replace( '/[\x00-\x20\x7f]/', '', wp_check_invalid_utf8( $raw ) );
			} elseif ( 'resource' === $key ) {
				$params[ $key ] = esc_url_raw( $raw );
			} else {
				$params[ $key ] = sanitize_text_field( $raw );
			}
		}
		return $params;
	}

	private static function redirect( string $url ): void {
		// Redirect URIs are external by nature and were matched exactly against the client's registration.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
}
