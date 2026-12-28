<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Approvals;

use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Tier;

defined( 'ABSPATH' ) || exit;

/**
 * The page an approval email links to, served through admin-post.php. Opening
 * a link only shows what it will do; the decision is a POST from that page
 * with a nonce, so mail scanners that fetch links can't approve anything.
 * Wrong, used and expired tokens all get the same page.
 *
 * Site users decide on the Approvals screen, so a link held by one, from an
 * earlier version's email, only opens in that user's own WordPress session
 * (signed out, it goes to the login screen and back) and then points there.
 * Whoever reads the email, an AI assistant with mail access included, can't
 * approve with it.
 */
final class Endpoint {

	public const ACTION = 'site_switchboard_approval_link';

	public const RATE_WINDOW = 10 * MINUTE_IN_SECONDS;

	public const STYLE = 'site-switchboard-approval';

	public static function boot(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function handle(): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Referrer-Policy: no-referrer', true );
			header( 'X-Frame-Options: DENY', true );
			header( 'Content-Type: text/html; charset=UTF-8', true );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$page   = self::process( $method, self::request_params( $method ) );
		if ( '' !== $page['redirect'] ) {
			wp_safe_redirect( $page['redirect'] );
			exit;
		}
		status_header( $page['code'] );
		echo '<!DOCTYPE html>', wp_kses( self::render( $page ), self::allowed_html() );
		exit;
	}

	/**
	 * process() verifies the nonce on POST; GET never acts.
	 *
	 * @return array<string,string>
	 */
	public static function request_params( string $method ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( 'POST' === $method ) {
			$params = array(
				'k'        => isset( $_POST['k'] ) && is_string( $_POST['k'] ) ? sanitize_text_field( wp_unslash( $_POST['k'] ) ) : '',
				'decision' => isset( $_POST['decision'] ) && is_string( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '',
				'_wpnonce' => isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
			);
		} else {
			$params = array(
				'k' => isset( $_GET['k'] ) && is_string( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '',
			);
		}
		// phpcs:enable
		return $params;
	}

	/**
	 * @param array<string,mixed> $params Unslashed request parameters.
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string,redirect:string}
	 */
	public static function process( string $method, array $params ): array {
		$token = isset( $params['k'] ) && is_string( $params['k'] ) ? sanitize_text_field( $params['k'] ) : '';
		$rate  = self::rate_key( $token );
		if ( self::failures( $rate ) >= self::max_failures() ) {
			return self::page( 429, 'limited', __( 'Too many attempts', 'site-switchboard' ), __( 'Wait a few minutes, then open the link from the email again.', 'site-switchboard' ) );
		}
		$page = self::decide_page( $method, $params, $token );
		if ( in_array( $page['state'], array( 'invalid', 'nonce' ), true ) ) {
			self::fail( $rate );
		}
		return $page;
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string,redirect:string}
	 */
	private static function decide_page( string $method, array $params, string $token ): array {
		$link = Links::check( $token );
		Guard::expire_stale();
		$row = null !== $link ? Guard::get_approval( (int) $link['approval_id'] ) : null;
		if ( null === $link || null === $row ) {
			return self::invalid();
		}
		$user_id = (int) $link['user_id'];
		if ( $user_id > 0 && get_current_user_id() !== $user_id ) {
			if ( ! is_user_logged_in() ) {
				$page             = self::page( 302, 'login', __( 'Sign in to decide this change', 'site-switchboard' ), __( 'This link works while you are signed in to WordPress. Sign in, and you are brought back here.', 'site-switchboard' ) );
				$page['redirect'] = wp_login_url( Mailer::url( $token ) );
				return $page;
			}
			return self::page( 403, 'wrong_user', __( 'This link is for someone else', 'site-switchboard' ), __( 'This approval link was sent to another user. Sign in as that user, or decide the change on the Approvals screen.', 'site-switchboard' ) );
		}
		if ( Guard::STATUS_PENDING !== $row['status'] ) {
			$states = array(
				Guard::STATUS_APPROVED => __( 'This change was already approved.', 'site-switchboard' ),
				Guard::STATUS_EXECUTED => __( 'This change was already approved and has run.', 'site-switchboard' ),
				Guard::STATUS_REJECTED => __( 'This change was already rejected.', 'site-switchboard' ),
				Guard::STATUS_EXPIRED  => __( 'This request expired before anyone decided it. The agent can ask again.', 'site-switchboard' ),
			);
			return self::page( 200, 'decided', __( 'Already decided', 'site-switchboard' ), $states[ (string) $row['status'] ] ?? $states[ Guard::STATUS_EXPIRED ], $row );
		}

		$action  = (string) $link['action'];
		$allowed = Mailer::enabled() && Mailer::is_approver( (string) $link['recipient'], $user_id ) && in_array( $action, Mailer::actions_for( $row, $user_id ), true );
		if ( ! $allowed ) {
			if ( 0 === $user_id && ! Mailer::shows_change( $row ) ) {
				$page         = self::page( 403, 'refused', __( 'Review this change in WordPress', 'site-switchboard' ), Mailer::review_note(), $row );
				$page['link'] = Mailer::screen_url( (int) $row['id'] );
				return $page;
			}
			$page         = $user_id > 0
				? self::page( 403, 'refused', __( 'Decide this change in WordPress', 'site-switchboard' ), __( 'Requests sent to site users are decided on the Approvals screen.', 'site-switchboard' ), $row )
				: self::page( 403, 'refused', __( 'Sign in to decide this change', 'site-switchboard' ), __( 'This change has to be approved by a site administrator signed in to WordPress.', 'site-switchboard' ), $row );
			$page['link'] = $user_id > 0 ? Mailer::screen_url( (int) $row['id'] ) : '';
			return $page;
		}

		$labels = array(
			Links::APPROVE => __( 'Approve this change', 'site-switchboard' ),
			Links::REJECT  => __( 'Reject this change', 'site-switchboard' ),
		);
		if ( 'POST' !== $method ) {
			$messages = array(
				Links::APPROVE => __( 'Approve this change once? The agent can then repeat the call and it will run one time, as long as what it changes stays as it is now.', 'site-switchboard' ),
				Links::REJECT  => __( 'Reject this change? The agent is told it was refused.', 'site-switchboard' ),
			);
			$page         = self::page( 200, 'confirm', __( 'Confirm your decision', 'site-switchboard' ), $messages[ $action ], $row );
			$page['form'] = array(
				'k'        => $token,
				'decision' => $action,
				'nonce'    => wp_create_nonce( self::nonce_action( (int) $link['id'] ) ),
				'label'    => $labels[ $action ],
			);
			return $page;
		}

		$decision = isset( $params['decision'] ) && is_string( $params['decision'] ) ? sanitize_key( $params['decision'] ) : '';
		if ( null === Links::check( $token, $decision ) ) {
			return self::invalid();
		}
		$nonce = isset( $params['_wpnonce'] ) && is_string( $params['_wpnonce'] ) ? sanitize_text_field( $params['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::nonce_action( (int) $link['id'] ) ) ) {
			return self::page( 403, 'nonce', __( 'Open the link again', 'site-switchboard' ), __( 'This page has expired. Open the link from the email again to decide.', 'site-switchboard' ) );
		}
		if ( ! Links::consume( (int) $link['id'] ) ) {
			return self::invalid();
		}
		$status = Links::REJECT === $action ? Guard::STATUS_REJECTED : Guard::STATUS_APPROVED;
		$ok     = Guard::decide_by_link( (int) $row['id'], $status, $user_id, (string) $link['recipient'] );
		Links::retire( (int) $row['id'] );
		if ( ! $ok ) {
			return self::page( 200, 'decided', __( 'Already decided', 'site-switchboard' ), __( 'Someone decided this change before you did.', 'site-switchboard' ), Guard::get_approval( (int) $row['id'] ) );
		}
		$done = array(
			Links::APPROVE => __( 'Approved. The agent can now repeat the call and it will run once.', 'site-switchboard' ),
			Links::REJECT  => __( 'Rejected. The change will not run.', 'site-switchboard' ),
		);
		return self::page( 200, 'done', __( 'Done', 'site-switchboard' ), $done[ $action ], Guard::get_approval( (int) $row['id'] ) );
	}

	/**
	 * @param array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string,redirect:string} $page
	 */
	public static function render( array $page ): string {
		$site = (string) get_bloginfo( 'name' );
		$out  = '<html ' . get_language_attributes() . '><head><meta charset="utf-8">';
		$out .= '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">';
		$out .= '<title>' . esc_html( $page['title'] . ' | ' . $site ) . '</title>';
		$out .= self::stylesheet();
		$out .= '</head><body><main>';
		$out .= '<p class="muted">' . esc_html( $site ) . '</p>';
		$out .= '<h1>' . esc_html( $page['title'] ) . '</h1>';
		$out .= '<p>' . esc_html( $page['message'] ) . '</p>';
		if ( null !== $page['approval'] ) {
			$row     = $page['approval'];
			$out    .= '<dl><dt>' . esc_html__( 'Tool', 'site-switchboard' ) . '</dt><dd>' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</dd>';
			$out    .= '<dt>' . esc_html__( 'Connection', 'site-switchboard' ) . '</dt><dd>' . esc_html( Mailer::connection( $row ) ) . '</dd>';
			$out    .= '<dt>' . esc_html__( 'Risk', 'site-switchboard' ) . '</dt><dd>' . esc_html( Tier::label( Mailer::tier( $row ) ) ) . '</dd></dl>';
			$preview = 'confirm' === $page['state'] ? Mailer::preview_text( $row ) : '';
			if ( '' !== $preview ) {
				$out .= '<pre>' . esc_html( $preview ) . '</pre>';
			}
		}
		if ( null !== $page['form'] ) {
			$form = $page['form'];
			$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$out .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
			$out .= '<input type="hidden" name="k" value="' . esc_attr( $form['k'] ) . '">';
			$out .= '<input type="hidden" name="decision" value="' . esc_attr( $form['decision'] ) . '">';
			$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( $form['nonce'] ) . '">';
			$out .= '<button type="submit">' . esc_html( $form['label'] ) . '</button></form>';
		}
		if ( '' !== $page['link'] ) {
			$out .= '<p><a class="button" href="' . esc_url( $page['link'] ) . '">' . esc_html__( 'Review in WordPress', 'site-switchboard' ) . '</a></p>';
		}
		$out .= '</main></body></html>';
		return $out;
	}

	/**
	 * @return array<string,array<string,bool>>
	 */
	private static function allowed_html(): array {
		return array(
			'html'   => array(
				'lang' => true,
				'dir'  => true,
			),
			'head'   => array(),
			'meta'   => array(
				'charset' => true,
				'name'    => true,
				'content' => true,
			),
			'title'  => array(),
			'link'   => array(
				'rel'   => true,
				'id'    => true,
				'href'  => true,
				'media' => true,
				'type'  => true,
			),
			'body'   => array(),
			'main'   => array(),
			'h1'     => array(),
			'p'      => array( 'class' => true ),
			'dl'     => array(),
			'dt'     => array(),
			'dd'     => array(),
			'code'   => array( 'class' => true ),
			'pre'    => array(),
			'form'   => array(
				'method' => true,
				'action' => true,
			),
			'input'  => array(
				'type'  => true,
				'name'  => true,
				'value' => true,
			),
			'button' => array( 'type' => true ),
			'a'      => array(
				'class' => true,
				'href'  => true,
			),
		);
	}

	private static function stylesheet(): string {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			wp_register_style( self::STYLE, SITE_SWITCHBOARD_URL . 'assets/approval.css', array(), SITE_SWITCHBOARD_VERSION );
		}
		ob_start();
		wp_styles()->do_item( self::STYLE );
		return (string) ob_get_clean();
	}

	private static function nonce_action( int $link_id ): string {
		return self::ACTION . '_' . $link_id;
	}

	/**
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string,redirect:string}
	 */
	private static function invalid(): array {
		return self::page( 403, 'invalid', __( 'This link can\'t be used', 'site-switchboard' ), __( 'Approval links work once and expire with the request. If the change still needs a decision, use a newer email or the Approvals screen in WordPress.', 'site-switchboard' ) );
	}

	/**
	 * @param array<string,mixed>|null $approval
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string,redirect:string}
	 */
	private static function page( int $code, string $state, string $title, string $message, ?array $approval = null ): array {
		return array(
			'code'     => $code,
			'state'    => $state,
			'title'    => $title,
			'message'  => $message,
			'approval' => $approval,
			'form'     => null,
			'link'     => '',
			'redirect' => '',
		);
	}

	private static function max_failures(): int {
		return max( 1, (int) apply_filters( 'site_switchboard_approval_link_rate', 30 ) );
	}

	/**
	 * Failed attempts are counted per link and address, so guessing at one
	 * link locks that link for that address while the link's owner, and
	 * every other link, keep working.
	 */
	private static function rate_key( string $token ): string {
		$ip      = \RebelCode\SiteSwitchboard\ClientIp::get();
		$link_id = 1 === preg_match( '/^([1-9][0-9]{0,18})\./', $token, $match ) ? $match[1] : '0';
		return 'site_switchboard_link_rl_' . md5( $link_id . '|' . $ip ) . '_' . (int) floor( time() / self::RATE_WINDOW );
	}

	private static function failures( string $key ): int {
		return (int) get_transient( $key );
	}

	private static function fail( string $key ): void {
		set_transient( $key, self::failures( $key ) + 1, self::RATE_WINDOW );
	}
}
