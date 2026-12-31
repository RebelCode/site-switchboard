<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Approvals;

use RebelCode\SiteSwitchboard\Abilities\ChangeText;
use RebelCode\SiteSwitchboard\Abilities\GlobalStyles;
use RebelCode\SiteSwitchboard\Abilities\PostPreview;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Registry;
use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Admin\Screens\Screens;
use RebelCode\SiteSwitchboard\Packs\Bundled\Forms;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsEntries;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Preview;
use RebelCode\SiteSwitchboard\Safety\Shown;
use RebelCode\SiteSwitchboard\Safety\Tier;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Emails approvers when an agent asks for approval. New requests are queued
 * on the approval row and sent by a short cron delay, so a burst from one
 * agent session goes out as one email per approver listing them all. Each
 * request is emailed once.
 *
 * Approvers are site users who can manage the plugin, plus optional external
 * addresses. A site user, including one listed by an external address, gets
 * a link to the Approvals screen and decides there, signed in, so reading
 * their mail is not enough to approve. Other addresses get buttons for
 * low-risk edits, which can be undone; everything else needs a signed-in
 * administrator. Those buttons are bearer tokens: anything that reads that
 * mailbox can use them. A request the email can't show whole, or whose
 * changed text it leaves out, gets no buttons at all.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Mailer {

	public const HOOK = 'site_switchboard_approval_mail';

	public const QUEUED = 'queued';
	public const SENT   = 'sent';

	private const EMAIL_PREVIEW_MAX = 1500;

	public static function boot(): void {
		add_action( 'site_switchboard_approval_created', array( __CLASS__, 'queue' ) );
		add_action( self::HOOK, array( __CLASS__, 'flush' ) );
	}

	public static function enabled(): bool {
		return (bool) Settings::get( 'approval_email' );
	}

	public static function delay(): int {
		return max( 0, (int) apply_filters( 'site_switchboard_approval_mail_delay', 2 * MINUTE_IN_SECONDS ) );
	}

	public static function queue( int $approval_id ): void {
		global $wpdb;
		if ( $approval_id <= 0 || ! self::enabled() || ! self::recipients() ) {
			return;
		}
		$wpdb->update( Schema::table( 'approvals' ), array( 'notice' => self::QUEUED ), array( 'id' => $approval_id ), array( '%s' ), array( '%d' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + self::delay(), self::HOOK );
		}
	}

	/**
	 * Cron callback: send everything queued since the last run.
	 *
	 * @return int Emails sent.
	 */
	public static function flush(): int {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE notice = %s ORDER BY id ASC', $table, self::QUEUED ) );
		$rows  = array();
		Guard::expire_stale();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( ! $wpdb->query( $wpdb->prepare( 'UPDATE %i SET notice = %s WHERE id = %d AND notice = %s', $table, self::SENT, (int) $id, self::QUEUED ) ) ) {
				continue;
			}
			$row = Guard::get_approval( (int) $id );
			if ( null !== $row && Guard::STATUS_PENDING === $row['status'] ) {
				$rows[] = $row;
			}
		}
		if ( ! $rows || ! self::enabled() ) {
			return 0;
		}
		$sent = 0;
		foreach ( self::recipients() as $recipient ) {
			$sent += self::send( $recipient, $rows ) ? 1 : 0;
		}
		return $sent;
	}

	/**
	 * @return array<int,array{email:string,user_id:int}> Users first; user_id 0 marks an approver who isn't a site user.
	 */
	public static function recipients(): array {
		$list = array();
		foreach ( (array) Settings::get( 'approval_email_users' ) as $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( $user && user_can( $user, Menu::CAPABILITY ) && is_email( $user->user_email ) ) {
				$list[ strtolower( $user->user_email ) ] = array(
					'email'   => (string) $user->user_email,
					'user_id' => (int) $user->ID,
				);
			}
		}
		foreach ( Settings::valid_emails( Settings::get( 'approval_email_external' ) ) as $email ) {
			$key  = strtolower( $email );
			$user = get_user_by( 'email', $email );
			// An address that belongs to a site user decides on the Approvals screen like any user.
			$list[ $key ] = $list[ $key ] ?? array(
				'email'   => $email,
				'user_id' => $user ? (int) $user->ID : 0,
			);
		}
		return array_values( $list );
	}

	/**
	 * Whether this approver is still on the list, for a link issued earlier.
	 */
	public static function is_approver( string $email, int $user_id ): bool {
		foreach ( self::recipients() as $recipient ) {
			if ( 0 === strcasecmp( $recipient['email'], $email ) && $recipient['user_id'] === $user_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The tier a stored request is decided under. Forced requests are
	 * `always`; requests from before tiers count as destructive.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function tier( array $row ): string {
		if ( ! empty( $row['forced'] ) ) {
			return Tier::ALWAYS;
		}
		$tier = (string) ( $row['tier'] ?? '' );
		return in_array( $tier, array( Tier::LOW, Tier::BRIDGED, Tier::ALWAYS ), true ) ? $tier : Tier::DESTRUCTIVE;
	}

	/**
	 * What a link may do for this request: approve or reject it once, as far
	 * as Guard::link_decidable() allows each.
	 *
	 * @param array<string,mixed> $row
	 * @param int                 $user_id The recipient's site user, 0 for an approver outside the site.
	 * @return array<int,string>
	 */
	public static function actions_for( array $row, int $user_id ): array {
		$decisions = array(
			Links::APPROVE => Guard::STATUS_APPROVED,
			Links::REJECT  => Guard::STATUS_REJECTED,
		);
		$allowed   = static function ( string $status ) use ( $row, $user_id ): bool {
			return Guard::link_decidable( $row, $user_id, $status );
		};
		return array_keys( array_filter( $decisions, $allowed ) );
	}

	/**
	 * Whether the email and the confirm page show the text a request changes.
	 * Both leave out the preview's code block, where tools put the text before
	 * and after, and name a revision to restore by its ID only.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function shows_change( array $row ): bool {
		$request = Shown::request( $row );
		if ( is_array( $request['raw_input'] ) && array_key_exists( 'revision_id', $request['raw_input'] ) ) {
			return false;
		}
		$code = (string) ( $request['raw_preview']['code'] ?? '' );
		if ( '' === $code || false !== strpos( self::preview_text( $row ), $code ) ) {
			return true;
		}
		// The email holds the call's input, so a WritePreview card is covered when all it changes to is in there, and not something the site looked up from an ID.
		if ( 0 !== strpos( (string) $request['raw_preview']['kind'], 'write_' ) ) {
			return false;
		}
		$sections = ChangeText::parse( $code );
		if ( null === $sections || array() !== array_column( $sections, 'kept' ) ) {
			return false;
		}
		$sent = self::sent_texts( $request['raw_input'] );
		foreach ( $sections as $section ) {
			if ( ! in_array( $section['after'], $sent, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every value in a call's input, in the forms a card can show it.
	 *
	 * @param mixed $value
	 * @return array<int,string>
	 */
	private static function sent_texts( $value ): array {
		if ( is_bool( $value ) ) {
			return array( $value ? __( 'Yes', 'site-switchboard' ) : __( 'No', 'site-switchboard' ) );
		}
		$texts = array( (string) GlobalStyles::whole( $value ) );
		if ( is_string( $value ) ) {
			$texts[] = PostPreview::status_name( $value );
		}
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			$texts = array_merge( $texts, self::sent_texts( $item ) );
		}
		return $texts;
	}

	/**
	 * The last moment a link for this request may be used: the request's own
	 * expiry, or sooner if filtered.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function link_expiry( array $row ): int {
		$ttl     = (int) Settings::get( 'approval_ttl' );
		$ttl     = $ttl > 0 ? $ttl : DAY_IN_SECONDS;
		$created = (int) strtotime( $row['created_at'] . ' UTC' );
		$cap     = max( MINUTE_IN_SECONDS, (int) apply_filters( 'site_switchboard_approval_link_ttl', $ttl ) );
		return min( $created + $ttl, time() + $cap );
	}

	public static function url( string $token ): string {
		return add_query_arg(
			array(
				'action' => Endpoint::ACTION,
				'k'      => rawurlencode( $token ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function screen_url( int $approval_id ): string {
		return Screens::url( 'approvals', array( 'site_switchboard_highlight' => $approval_id ) ) . '#site-switchboard-approval-' . $approval_id;
	}

	/**
	 * What the request will do and the whole input it was asked with, secrets
	 * blanked and contact details masked unless the site shares them.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function preview_text( array $row ): string {
		$parts   = array();
		$preview = Shown::request( $row )['preview'];
		if ( null !== $preview ) {
			$parts[] = Preview::text( Preview::masked( $preview ), 0 );
		}
		$input = self::input_text( $row );
		if ( '' !== $input ) {
			$parts[] = __( 'Input', 'site-switchboard' ) . ":\n" . $input;
		}
		return implode( "\n\n", array_filter( $parts, 'strlen' ) );
	}

	/**
	 * The preview for an email, and whether it is the whole of it. A shortened
	 * one, or one with part of the request blanked out as a secret or masked
	 * as contact details, or one that leaves out the text it changes, gets no
	 * buttons: nobody decides from a part of the request.
	 *
	 * @param array<string,mixed> $row
	 * @return array{text:string,complete:bool,hidden:bool,unshown:bool}
	 */
	public static function email_preview( array $row ): array {
		$text    = self::preview_text( $row );
		$fits    = mb_strlen( $text ) <= self::EMAIL_PREVIEW_MAX;
		$hidden  = self::partly_hidden( $row );
		$unshown = ! self::shows_change( $row );
		return array(
			'text'     => $fits ? $text : mb_substr( $text, 0, self::EMAIL_PREVIEW_MAX ) . '…',
			'complete' => $fits && ! $hidden && ! $unshown,
			'hidden'   => $hidden,
			'unshown'  => $unshown,
		);
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function partly_hidden( array $row ): bool {
		$shown = Shown::request( $row );
		return array() !== $shown['hidden']
			|| Redact::personal( $shown['input'], array(), true ) !== $shown['input']
			|| ( null !== $shown['preview'] && Preview::masked( $shown['preview'] ) !== $shown['preview'] );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function input_text( array $row ): string {
		if ( '' === (string) ( $row['input'] ?? '' ) ) {
			return '';
		}
		$clean = Redact::personal( Shown::request( $row )['input'], array(), true );
		if ( FormsEntries::TOOL === ( $row['ability'] ?? '' ) && isset( $clean['note'] ) ) {
			$clean['note'] = __( '[on the Approvals screen]', 'site-switchboard' );
		}
		if ( is_array( $clean ) && in_array( $row['ability'] ?? '', array( Registry::PREFIX . 'create-form', Registry::PREFIX . 'update-form' ), true ) ) {
			array_walk_recursive(
				$clean,
				static function ( &$value, $key ): void {
					if ( 'url' === $key && is_string( $value ) ) {
						// As on the card: what an address passes on is on the Approvals screen only.
						$value = Forms::bare_address( $value );
					}
				}
			);
		}
		return is_string( $clean ) ? $clean : (string) wp_json_encode( $clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public static function connection( array $row ): string {
		$profile = (int) $row['profile_id'] > 0 ? Repository::get( (int) $row['profile_id'] ) : null;
		return null !== $profile ? (string) $profile['name'] : Screens::client_label( (string) $row['client_id'], (int) ( $row['user_id'] ?? 0 ) );
	}

	/**
	 * @param array{email:string,user_id:int}   $recipient
	 * @param array<int,array<string,mixed>> $rows
	 */
	private static function send( array $recipient, array $rows ): bool {
		$items = array();
		foreach ( $rows as $row ) {
			$links   = array();
			$expires = self::link_expiry( $row );
			$preview = self::email_preview( $row );
			foreach ( $preview['complete'] ? self::actions_for( $row, (int) $recipient['user_id'] ) : array() as $action ) {
				$token = Links::create( (int) $row['id'], $action, $recipient['email'], $recipient['user_id'], $expires );
				if ( '' !== $token ) {
					$links[ $action ] = self::url( $token );
				}
			}
			$items[] = array(
				'row'      => $row,
				'tier'     => self::tier( $row ),
				'preview'  => $preview['text'],
				'complete' => $preview['complete'],
				'hidden'   => $preview['hidden'],
				'unshown'  => $preview['unshown'],
				'links'    => $links,
				'screen'   => $recipient['user_id'] > 0 || $preview['unshown'] ? self::screen_url( (int) $row['id'] ) : '',
			);
		}

		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		if ( 1 === count( $items ) ) {
			/* translators: 1: site name, 2: tool name */
			$subject = sprintf( __( '[%1$s] Approval needed: %2$s', 'site-switchboard' ), $site, (string) $items[0]['row']['ability'] );
		} else {
			/* translators: 1: site name, 2: number of requests */
			$subject = sprintf( _n( '[%1$s] %2$d change waiting for approval', '[%1$s] %2$d changes waiting for approval', count( $items ), 'site-switchboard' ), $site, count( $items ) );
		}
		$text = self::text( $items, $site );
		$alt  = static function ( $mailer ) use ( $text ): void {
			$mailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};
		add_action( 'phpmailer_init', $alt );
		try {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- one email per pending approval to its approvers, opt-in.
			return wp_mail( $recipient['email'], $subject, self::html( $items, $site, $recipient['user_id'] > 0 ), array( 'Content-Type: text/html; charset=UTF-8' ) );
		} finally {
			remove_action( 'phpmailer_init', $alt );
		}
	}

	/**
	 * @return array<string,string>
	 */
	private static function labels(): array {
		return array(
			Links::APPROVE => __( 'Approve', 'site-switchboard' ),
			Links::REJECT  => __( 'Reject', 'site-switchboard' ),
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $items
	 */
	private static function html( array $items, string $site, bool $site_user ): string {
		$labels = self::labels();
		$out    = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;font-size:15px;line-height:1.5;color:#1d2327;max-width:640px">';
		/* translators: %s: site name */
		$out .= '<p>' . esc_html( sprintf( _n( 'An AI agent on %s is waiting for approval:', 'AI agents on %s are waiting for approval:', count( $items ), 'site-switchboard' ), $site ) ) . '</p>';
		foreach ( $items as $item ) {
			$row  = $item['row'];
			$out .= '<div style="border:1px solid #c3c4c7;padding:12px 16px;margin:0 0 16px">';
			$out .= '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Tool', 'site-switchboard' ) . ':</strong> ' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '<br>';
			$out .= '<strong>' . esc_html__( 'Connection', 'site-switchboard' ) . ':</strong> ' . esc_html( self::connection( $row ) ) . '<br>';
			$out .= '<strong>' . esc_html__( 'Risk', 'site-switchboard' ) . ':</strong> ' . esc_html( Tier::label( $item['tier'] ) ) . '</p>';
			if ( '' !== $item['preview'] ) {
				$out .= '<pre style="white-space:pre-wrap;background:#f6f7f7;padding:8px;margin:8px 0;font-size:13px">' . esc_html( $item['preview'] ) . '</pre>';
			}
			if ( $item['links'] ) {
				$out .= '<p style="margin:12px 0 0">';
				foreach ( $item['links'] as $action => $url ) {
					$primary = Links::APPROVE === $action;
					$out    .= '<a href="' . esc_url( $url ) . '" style="display:inline-block;margin:0 8px 8px 0;padding:8px 14px;text-decoration:none;border-radius:3px;' . ( $primary ? 'background:#2271b1;color:#fff' : 'border:1px solid #2271b1;color:#2271b1' ) . '">' . esc_html( $labels[ $action ] ) . '</a>';
				}
				$out .= '</p>';
			} elseif ( '' !== $item['screen'] ) {
				$out .= '<p style="margin:12px 0 0"><a href="' . esc_url( $item['screen'] ) . '" style="display:inline-block;padding:8px 14px;text-decoration:none;border-radius:3px;background:#2271b1;color:#fff">' . esc_html__( 'Review in WordPress', 'site-switchboard' ) . '</a></p>';
				$out .= '<p style="margin:4px 0 0;color:#646970;font-size:13px">' . esc_html( $item['complete'] ? __( 'Changes like this are approved by a signed-in administrator.', 'site-switchboard' ) : self::partial_note( $item ) ) . '</p>';
			} else {
				$out .= '<p style="margin:8px 0 0;color:#646970;font-size:13px">' . esc_html( $item['complete'] ? __( 'A site administrator approves changes like this in WordPress.', 'site-switchboard' ) : self::partial_note( $item, true ) ) . '</p>';
			}
			$out .= '</div>';
		}
		$out .= '<p style="color:#646970;font-size:13px">' . esc_html( $site_user ? __( 'You decide each request signed in to WordPress, on the Approvals screen.', 'site-switchboard' ) : __( 'Each button works once and asks you to confirm before anything happens. Anyone who can read this email can use them.', 'site-switchboard' ) );
		if ( $site_user ) {
			$out .= ' <a href="' . esc_url( Screens::url( 'approvals' ) ) . '">' . esc_html__( 'Open all approvals', 'site-switchboard' ) . '</a>';
		}
		$out .= '</p></div>';
		return $out;
	}

	public static function review_note(): string {
		return __( 'The text this changes is not shown here, so the change has to be reviewed on the Approvals screen.', 'site-switchboard' );
	}

	/**
	 * Why an email shows no buttons for a request it can't show whole.
	 *
	 * @param array<string,mixed> $item
	 */
	private static function partial_note( array $item, bool $outside = false ): string {
		if ( $item['unshown'] ) {
			return self::review_note();
		}
		if ( $item['hidden'] ) {
			return $outside ? __( 'Part of this request is blanked out or masked in email, so a site administrator decides it in WordPress.', 'site-switchboard' ) : __( 'Part of this request is blanked out or masked in email, so it is decided in WordPress.', 'site-switchboard' );
		}
		return $outside ? __( 'This request is too long to show here in full, so a site administrator decides it in WordPress.', 'site-switchboard' ) : __( 'This request is too long to show here in full, so it is decided in WordPress.', 'site-switchboard' );
	}

	/**
	 * @param array<int,array<string,mixed>> $items
	 */
	private static function text( array $items, string $site ): string {
		$labels = self::labels();
		/* translators: %s: site name */
		$lines = array( sprintf( _n( 'An AI agent on %s is waiting for approval:', 'AI agents on %s are waiting for approval:', count( $items ), 'site-switchboard' ), $site ), '' );
		foreach ( $items as $item ) {
			$row     = $item['row'];
			$tool    = Screens::tool_label( (string) $row['ability'] );
			$lines[] = __( 'Tool', 'site-switchboard' ) . ': ' . $tool . ( $tool === $row['ability'] ? '' : ' (' . $row['ability'] . ')' );
			$lines[] = __( 'Connection', 'site-switchboard' ) . ': ' . self::connection( $row );
			$lines[] = __( 'Risk', 'site-switchboard' ) . ': ' . Tier::label( $item['tier'] );
			if ( '' !== $item['preview'] ) {
				$lines[] = $item['preview'];
			}
			foreach ( $item['links'] as $action => $url ) {
				$lines[] = $labels[ $action ] . ': ' . $url;
			}
			if ( ! $item['complete'] ) {
				$lines[] = self::partial_note( $item );
			}
			if ( ! $item['links'] && '' !== $item['screen'] ) {
				$lines[] = __( 'Review in WordPress', 'site-switchboard' ) . ': ' . $item['screen'];
			}
			$lines[] = '';
		}
		return implode( "\n", $lines );
	}
}
