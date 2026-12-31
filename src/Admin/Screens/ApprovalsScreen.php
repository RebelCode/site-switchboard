<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\ChangeText;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Admin\Menu;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Shown;
use RebelCode\SiteSwitchboard\Safety\Tier;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class ApprovalsScreen {

	private const PER_PAGE = 20;

	/** Past this many bytes, with LINE_COST added per line for the table rows a diff draws, a card shows only the start of each text. */
	private const CARD_MAX  = 400000;
	private const LINE_COST = 100;

	/** What a card that is too large shows: characters of a text, and entries of a list. */
	private const START = 1000;
	private const FIRST = 10;

	/** Characters of unchanged text a cut comparison shows before the first difference. */
	private const LEAD = 100;

	public static function pending_count(): int {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		$ttl   = (int) Settings::get( 'approval_ttl' );
		$since = $ttl > 0 ? gmdate( 'Y-m-d H:i:s', time() - $ttl ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = %s AND ( %s = '' OR created_at >= %s )", $table, Guard::STATUS_PENDING, $since, $since ) );
	}

	public static function render(): void {
		Guard::expire_stale();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab   = isset( $_GET['tab'] ) && 'history' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'history' : 'pending';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$pending = self::pending_count();

		Screens::header( __( 'Approvals', 'site-switchboard' ) );

		echo '<nav class="nav-tab-wrapper site-switchboard-tabs">';
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s%4$s</a>',
			esc_url( Screens::url( 'approvals' ) ),
			'pending' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'Pending', 'site-switchboard' ),
			$pending > 0 ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : ''
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( Screens::url( 'approvals', array( 'tab' => 'history' ) ) ),
			'history' === $tab ? ' nav-tab-active' : '',
			esc_html__( 'History', 'site-switchboard' )
		);
		echo '</nav>';

		if ( 'pending' === $tab ) {
			self::pending();
		} else {
			self::history( $paged );
		}
		RunBanner::panel();
		Screens::footer();
	}

	private static function pending(): void {
		$rows = self::rows( true, 1 );
		echo '<p class="description">' . esc_html__( 'Changes an AI agent asked to make that need your OK. After you approve, the agent repeats the same call and it goes through once.', 'site-switchboard' ) . '</p>';
		if ( ! $rows['items'] ) {
			echo '<div class="site-switchboard-empty"><p>' . esc_html__( 'Nothing is waiting for approval.', 'site-switchboard' ) . '</p></div>';
			return;
		}
		$ttl       = (int) Settings::get( 'approval_ttl' );
		$highlight = isset( $_GET['site_switchboard_highlight'] ) ? absint( wp_unslash( $_GET['site_switchboard_highlight'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only marks a card.
		$whole     = isset( $_GET['site_switchboard_whole'] ) ? absint( wp_unslash( $_GET['site_switchboard_whole'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks how much of a card is shown.
		echo '<div class="site-switchboard-cards">';
		foreach ( $rows['items'] as $row ) {
			$shown    = Shown::request( $row );
			$revealed = $shown['hidden'] && self::reveal_asked( (int) $row['id'] );
			$input    = $revealed ? $shown['raw_input'] : $shown['input'];
			$preview  = $revealed ? $shown['raw_preview'] : $shown['preview'];
			$sections = null === $preview ? null : self::sections( $preview, $shown['raw_preview'] );
			$stored   = $row['input'] . $row['preview'];
			$large    = strlen( $stored ) + self::LINE_COST * substr_count( $stored, '\n' ) > self::CARD_MAX;
			$cut      = $large && ! $revealed && (int) $row['id'] !== $whole;
			echo '<div class="site-switchboard-card' . ( (int) $row['id'] === $highlight ? ' is-highlighted' : '' ) . ( SiteGuide::UPDATE === $row['ability'] || $sections ? ' is-wide' : '' ) . '" id="site-switchboard-approval-' . (int) $row['id'] . '">';
			echo '<div class="site-switchboard-card-head"><strong>' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</strong>';
			echo '<span class="site-switchboard-muted">' . esc_html( Screens::age( (string) $row['created_at'] ) ) . '</span></div>';
			echo '<p><span class="site-switchboard-badge site-switchboard-badge-held">' . esc_html( ApprovalMode::label( (string) $row['mode'] ) ) . '</span>';
			$profile = (int) $row['profile_id'] > 0 ? Repository::get( (int) $row['profile_id'] ) : null;
			if ( null !== $profile ) {
				echo ' <span class="site-switchboard-muted">' . esc_html( $profile['name'] ) . '</span>';
			}
			$tier = Tier::label( (string) ( $row['tier'] ?? '' ) );
			if ( ! empty( $row['forced'] ) ) {
				echo ' <span class="site-switchboard-badge site-switchboard-badge-destructive">' . esc_html__( 'Always asks', 'site-switchboard' ) . '</span>';
			} elseif ( '' !== $tier ) {
				echo ' <span class="site-switchboard-badge site-switchboard-badge-' . esc_attr( Tier::LOW === $row['tier'] ? 'write' : 'destructive' ) . '">' . esc_html( $tier ) . '</span>';
			}
			echo '</p>';
			if ( $large ) {
				self::large_notice( (int) $row['id'], strlen( $stored ), $cut );
			}
			if ( null !== $preview ) {
				self::preview( $preview, is_array( $input ) ? $input : array(), $sections, $large, $cut );
			} else {
				echo '<p class="site-switchboard-summary">' . esc_html( Screens::summarize( $input ) ) . '</p>';
			}
			echo '<p class="site-switchboard-muted">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) );
			$user = Screens::user_label( (int) $row['user_id'] );
			if ( '' !== $user ) {
				echo ' &middot; ' . esc_html( $user );
			}
			if ( $ttl > 0 ) {
				$left = Screens::timestamp( (string) $row['created_at'] ) + $ttl - time();
				/* translators: %s: time span such as "3 hours" */
				echo ' &middot; ' . esc_html( sprintf( __( 'Expires in %s', 'site-switchboard' ), human_time_diff( time(), time() + max( 60, $left ) ) ) );
			}
			echo '</p>';
			if ( $cut ) {
				$label = $shown['hidden'] ? __( 'Start of the input, partly hidden', 'site-switchboard' ) : __( 'Start of the input', 'site-switchboard' );
			} elseif ( ! $shown['hidden'] ) {
				$label = __( 'Full input', 'site-switchboard' );
			} elseif ( $revealed ) {
				$label = __( 'Full input, hidden values shown', 'site-switchboard' );
			} else {
				$label = __( 'Input, partly hidden', 'site-switchboard' );
			}
			$raw = self::start( Diff::pretty( $input ), $cut );
			echo '<details class="site-switchboard-raw"' . ( $revealed ? ' open' : '' ) . '><summary>' . esc_html( $label ) . '</summary><pre>' . esc_html( $raw ) . '</pre>' . wp_kses( Screens::show_all( $raw ), Diff::allowed_html() ) . '</details>';
			if ( $shown['hidden'] ) {
				self::hidden_warning( (int) $row['id'], $shown['hidden'], $revealed );
			}
			echo '<div class="site-switchboard-card-actions">';
			self::decide_form( $row );
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * Whether this page load is the one the owner asked to see a request's
	 * hidden values on. Raw values are never in the page otherwise.
	 */
	private static function reveal_asked( int $approval_id ): bool {
		$asked = isset( $_GET['site_switchboard_reveal'] ) ? absint( wp_unslash( $_GET['site_switchboard_reveal'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		return $asked === $approval_id && current_user_can( Menu::CAPABILITY ) && false !== wp_verify_nonce( $nonce, 'site_switchboard_reveal_' . $approval_id );
	}

	/**
	 * @param array<int,string> $hidden
	 */
	private static function hidden_warning( int $approval_id, array $hidden, bool $revealed ): void {
		$named = implode( '; ', array_slice( $hidden, 0, 10 ) );
		if ( count( $hidden ) > 10 ) {
			/* translators: %d: how many more hidden parts there are */
			$named .= '; ' . sprintf( __( 'and %d more', 'site-switchboard' ), count( $hidden ) - 10 );
		}
		echo '<div class="site-switchboard-hidden" role="alert"><p><strong>';
		echo esc_html( $revealed ? __( 'Hidden values are shown above, for this page load only:', 'site-switchboard' ) : __( 'Part of this request is hidden:', 'site-switchboard' ) );
		echo '</strong> ' . esc_html( $named ) . '</p>';
		if ( ! $revealed ) {
			$url = Screens::url(
				'approvals',
				array(
					'site_switchboard_reveal'    => $approval_id,
					'site_switchboard_highlight' => $approval_id,
					'_wpnonce'                   => wp_create_nonce( 'site_switchboard_reveal_' . $approval_id ),
				)
			);
			echo '<p><a href="' . esc_url( $url . '#site-switchboard-approval-' . $approval_id ) . '">' . esc_html__( 'Show hidden values', 'site-switchboard' ) . '</a></p>';
		}
		echo '</div>';
	}

	private static function large_notice( int $approval_id, int $bytes, bool $cut ): void {
		/* translators: %s: size such as "3 MB" */
		$text = sprintf( __( 'This change is too large to compare here: the request holds %s.', 'site-switchboard' ), size_format( $bytes ) );
		echo '<div class="site-switchboard-hidden" role="alert"><p><strong>' . esc_html( $text ) . '</strong> ';
		if ( $cut ) {
			$url = Screens::url(
				'approvals',
				array(
					'site_switchboard_whole'     => $approval_id,
					'site_switchboard_highlight' => $approval_id,
				)
			);
			echo esc_html__( 'You see only part of each text.', 'site-switchboard' ) . '</p><p><a href="' . esc_url( $url . '#site-switchboard-approval-' . $approval_id ) . '">' . esc_html__( 'Show the full text', 'site-switchboard' ) . '</a>';
		} else {
			echo esc_html__( 'The full text is below.', 'site-switchboard' );
		}
		echo '</p></div>';
	}

	/**
	 * A text as a cut card shows it: its start, or both sides of "was → now".
	 */
	private static function start( string $text, bool $cut ): string {
		if ( ! $cut || mb_strlen( $text ) <= self::START ) {
			return $text;
		}
		$sides = explode( ' → ', $text );
		if ( 2 !== count( $sides ) ) {
			return self::excerpt( $text, 0 );
		}
		list( $from, $notes ) = self::cut_at( $sides[0], $sides[1] );
		return self::excerpt( $sides[0], $from ) . ' → ' . self::excerpt( $sides[1], $from ) . ( $notes ? ' (' . implode( ' ', $notes ) . ')' : '' );
	}

	private static function excerpt( string $text, int $from ): string {
		$part = ( $from > 0 ? '…' : '' ) . mb_substr( $text, $from, self::START );
		return mb_strlen( $text ) > $from + self::START
			/* translators: 1: part of a text, 2: size of the whole text, such as "3 MB" */
			? sprintf( __( '%1$s… [cut here, %2$s in all]', 'site-switchboard' ), $part, size_format( strlen( $text ) ) )
			: $part;
	}

	/**
	 * Where the excerpts of two texts begin so that both show their first
	 * difference, and what has to be said about that.
	 *
	 * @return array{0:int,1:array<int,string>} Characters skipped, and notes.
	 */
	private static function cut_at( string $before, string $after ): array {
		if ( $before === $after || max( mb_strlen( $before ), mb_strlen( $after ) ) <= self::START ) {
			return array( 0, array() );
		}
		$same = strspn( $before ^ $after, "\0" );
		// Back to where a character begins, so none is cut in half.
		while ( $same > 0 && 0x80 === ( ord( $before[ $same ] ?? $after[ $same ] ?? '' ) & 0xC0 ) ) {
			--$same;
		}
		$from  = max( 0, mb_strlen( substr( $before, 0, $same ) ) - self::LEAD );
		$tail  = min( min( strlen( $before ), strlen( $after ) ) - $same, strspn( strrev( $before ) ^ strrev( $after ), "\0" ) );
		$end   = max( mb_strlen( substr( $before, 0, strlen( $before ) - $tail ) ), mb_strlen( substr( $after, 0, strlen( $after ) - $tail ) ) );
		$notes = array();
		if ( $from > 0 ) {
			/* translators: %s: a number of characters */
			$notes[] = sprintf( __( 'Starts %s characters in, just before the first difference.', 'site-switchboard' ), number_format_i18n( $from ) );
		}
		if ( $end > $from + self::START ) {
			$notes[] = __( 'The two also differ further on, past what is shown.', 'site-switchboard' );
		}
		return array( $from, $notes );
	}

	/**
	 * Both sides of one change on a card too large for line diffs.
	 */
	private static function compared( ?string $before, ?string $after, bool $cut ): void {
		$sides = array();
		foreach ( array( $before, $after ) as $side ) {
			$sides[] = null === $side ? null : Diff::visible( $side );
		}
		$from = 0;
		if ( $cut && null !== $sides[0] && null !== $sides[1] ) {
			list( $from, $notes ) = self::cut_at( $sides[0], $sides[1] );
			if ( $notes ) {
				echo '<p class="site-switchboard-muted">' . esc_html( implode( ' ', $notes ) ) . '</p>';
			}
		}
		foreach ( $sides as $i => $side ) {
			if ( null === $side ) {
				$sides[ $i ] = __( '(not set)', 'site-switchboard' );
			} elseif ( $cut && mb_strlen( $side ) > self::START ) {
				$sides[ $i ] = self::excerpt( $side, $from );
			}
		}
		self::both_texts( $sides[0], $sides[1] );
	}

	/**
	 * How many entries a card leaves out of a list that is cut.
	 */
	private static function more( int $count ): void {
		if ( $count > self::FIRST ) {
			/* translators: %d: how many entries are not shown */
			echo '<p class="site-switchboard-muted">' . esc_html( sprintf( __( 'and %d more', 'site-switchboard' ), $count - self::FIRST ) ) . '</p>';
		}
	}

	/**
	 * The parts of a change to show as line diffs, or null when the code has
	 * to be shown as it is.
	 *
	 * @param array<string,mixed> $preview As shown.
	 * @param array<string,mixed> $raw     As stored.
	 * @return array<int,array{name:string,before:?string,after:?string,hidden:bool,kept?:bool}>|null
	 */
	private static function sections( array $preview, array $raw ): ?array {
		$shown  = ChangeText::parse( $preview['code'] );
		$stored = ChangeText::parse( $raw['code'] );
		// Blanking a secret that runs over a marker can join two parts into one.
		if ( null === $shown || null === $stored || array_column( $shown, 'name' ) !== array_column( $stored, 'name' ) ) {
			return null;
		}
		foreach ( $shown as $i => $section ) {
			$shown[ $i ]['hidden'] = $section !== $stored[ $i ];
		}
		return $shown;
	}

	/**
	 * @param array{kind:string,title:string,facts:array<int,array{label:string,value:string}>,lists:array<int,array{label:string,items:array<int,string>}>,code:string} $preview
	 * @param array<string,mixed> $input
	 * @param array<int,array{name:string,before:?string,after:?string,hidden:bool}>|null $sections
	 * @param bool $large Too large for line diffs.
	 * @param bool $cut   Only the start of each text is shown.
	 */
	private static function preview( array $preview, array $input, ?array $sections, bool $large, bool $cut ): void {
		echo '<div class="site-switchboard-preview' . ( '' !== $preview['kind'] ? ' is-' . esc_attr( $preview['kind'] ) : '' ) . '">';
		echo '<p class="site-switchboard-preview-title"><strong>' . esc_html__( 'What it will do:', 'site-switchboard' ) . '</strong> ' . esc_html( self::start( $preview['title'], $cut ) ) . '</p>';
		if ( $preview['facts'] ) {
			echo '<dl class="site-switchboard-preview-facts">';
			foreach ( $cut ? array_slice( $preview['facts'], 0, self::FIRST ) : $preview['facts'] as $fact ) {
				echo '<dt>' . esc_html( self::start( $fact['label'], $cut ) ) . '</dt><dd>' . esc_html( self::start( $fact['value'], $cut ) ) . '</dd>';
			}
			echo '</dl>';
			self::more( $cut ? count( $preview['facts'] ) : 0 );
		}
		// The list of changed styles is the short form of the sections below it.
		foreach ( $sections && 'global_styles' === $preview['kind'] ? array() : $preview['lists'] as $list ) {
			echo '<p class="site-switchboard-preview-list-label">' . esc_html( $list['label'] ) . '</p>';
			if ( ! $list['items'] ) {
				echo '<p class="site-switchboard-muted">' . esc_html__( 'None', 'site-switchboard' ) . '</p>';
				continue;
			}
			echo '<ul class="site-switchboard-preview-list">';
			foreach ( $cut ? array_slice( $list['items'], 0, self::FIRST ) : $list['items'] as $item ) {
				echo '<li>' . esc_html( self::start( $item, $cut ) ) . '</li>';
			}
			echo '</ul>';
			self::more( $cut ? count( $list['items'] ) : 0 );
		}
		$texts = SiteGuide::preview_texts( $preview );
		if ( $large && $sections ) {
			foreach ( $cut ? array_slice( $sections, 0, self::FIRST ) : $sections as $section ) {
				echo '<p class="site-switchboard-preview-list-label"><strong>' . esc_html( self::start( Diff::part_label( $section['name'] ), $cut ) ) . '</strong></p>';
				if ( ! empty( $section['kept'] ) && ! $section['hidden'] ) {
					$text = Diff::visible( (string) $section['after'] );
					self::one_text( __( 'As it is now', 'site-switchboard' ), $cut && mb_strlen( $text ) > self::START ? self::excerpt( $text, 0 ) : $text );
					continue;
				}
				self::compared( $section['before'], $section['after'], $cut );
			}
			self::more( $cut ? count( $sections ) : 0 );
		} elseif ( $large && null !== $texts ) {
			self::compared( $texts[0], $texts[1], $cut );
		} elseif ( null !== $texts ) {
			$append = 'append' === ( $input['mode'] ?? '' );
			self::text_change( $texts[0], $texts[1], $append );
		} elseif ( $sections ) {
			echo '<div class="site-switchboard-diff site-switchboard-sections">';
			foreach ( $sections as $section ) {
				$same = $section['hidden'] ? __( 'What changes here is hidden.', 'site-switchboard' ) : __( 'Only the line endings differ.', 'site-switchboard' );
				if ( ! empty( $section['kept'] ) ) {
					// The text goes out as it is, so it is shown even when parts of it are masked.
					$label = Diff::part_label( $section['name'] );
					/* translators: %s: name of a text, such as Comment text */
					$label = $section['hidden'] ? sprintf( __( '%s (partly hidden)', 'site-switchboard' ), $label ) : $label;
					self::one_text( $label, Diff::visible( (string) $section['after'] ) );
					continue;
				}
				echo wp_kses( Diff::text_row( Diff::part_label( $section['name'] ), $section['before'], $section['after'], $same ), Diff::allowed_html() );
				$before = Diff::visible( (string) $section['before'] );
				$after  = Diff::visible( (string) $section['after'] );
				if ( '' !== $before && '' !== $after && $before !== $after && false !== strpos( $before . $after, "\n" ) ) {
					self::whole_texts( $before, $after );
				}
			}
			echo '</div>';
		} elseif ( '' !== $preview['code'] ) {
			$code = self::start( $preview['code'], $cut );
			echo '<pre class="site-switchboard-preview-code">' . esc_html( $code ) . '</pre>' . wp_kses( Screens::show_all( $code ), Diff::allowed_html() );
		}
		echo '</div>';
	}

	/**
	 * What an approval would change in a long text: the added part of an
	 * append, otherwise the changed lines, with both whole texts behind a
	 * disclosure.
	 */
	private static function text_change( string $before, string $after, bool $append ): void {
		$append  = $append && 0 === strpos( $after, $before );
		$changes = $append ? LineDiff::table( '', ltrim( substr( $after, strlen( $before ) ), "\n" ) ) : LineDiff::table( $before, $after );
		echo '<p class="site-switchboard-preview-list-label">' . ( $append ? esc_html__( 'Added text', 'site-switchboard' ) : esc_html__( 'Changes', 'site-switchboard' ) ) . '</p>';
		echo '<div class="site-switchboard-diff site-switchboard-text-change">' . wp_kses( $changes, Diff::allowed_html() ) . '</div>';
		echo wp_kses( Screens::show_all( Diff::row_text( $changes ) ), Diff::allowed_html() );
		self::whole_texts( $before, $after );
	}

	private static function whole_texts( string $before, string $after ): void {
		echo '<details class="site-switchboard-texts"><summary>' . esc_html__( 'Complete text before and after', 'site-switchboard' ) . '</summary>';
		self::both_texts( $before, $after );
		echo '</details>';
	}

	private static function both_texts( string $before, string $after ): void {
		self::one_text( __( 'Before', 'site-switchboard' ), $before );
		self::one_text( __( 'After', 'site-switchboard' ), $after );
	}

	private static function one_text( string $label, string $text ): void {
		echo '<p class="site-switchboard-preview-list-label">' . esc_html( $label ) . '</p>';
		echo '<pre class="site-switchboard-preview-code">' . esc_html( '' === $text ? __( '(empty)', 'site-switchboard' ) : $text ) . '</pre>';
		echo wp_kses( Screens::show_all( $text ), Diff::allowed_html() );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function decide_form( array $row ): void {
		Screens::form_open( Actions::DECIDE, 'site-switchboard-inline' );
		echo '<input type="hidden" name="approval_id" value="' . (int) $row['id'] . '">';
		printf(
			'<button type="submit" name="decision" value="approve" class="button button-primary" data-site-switchboard-confirm="%s">%s</button> ',
			esc_attr__( 'Approve this change once? The agent can then repeat the call and it will run one time.', 'site-switchboard' ),
			esc_html__( 'Approve this one', 'site-switchboard' )
		);
		if ( Guard::session_grantable( $row ) ) {
			printf(
				'<button type="submit" name="decision" value="approve_session" class="button" data-site-switchboard-confirm="%s">%s</button> ',
				esc_attr(
					sprintf(
						/* translators: 1: number of changes, 2: time span such as "2 hours" */
						__( 'Approve all low-risk edits for the rest of this agent session? Up to %1$d non-destructive changes to drafts, fields, terms, menus and similar, within %2$s, will run without asking. Deleting, publishing, live edits and store changes still ask each time. Everything is recorded and can be undone.', 'site-switchboard' ),
						Grants::session_writes(),
						human_time_diff( 0, Grants::session_ttl() )
					)
				),
				esc_html__( 'Approve all low-risk edits for this session', 'site-switchboard' )
			);
		}
		printf(
			'<button type="submit" name="decision" value="reject" class="button" data-site-switchboard-confirm="%s">%s</button></form>',
			esc_attr__( 'Reject this request?', 'site-switchboard' ),
			esc_html__( 'Reject', 'site-switchboard' )
		);
	}

	private static function history( int $paged ): void {
		$data = self::rows( false, $paged );
		if ( ! $data['items'] ) {
			echo '<div class="site-switchboard-empty"><p>' . esc_html__( 'No past requests yet.', 'site-switchboard' ) . '</p></div>';
			return;
		}
		$labels = array(
			Guard::STATUS_APPROVED => __( 'Approved, waiting for the agent', 'site-switchboard' ),
			Guard::STATUS_REJECTED => __( 'Rejected', 'site-switchboard' ),
			Guard::STATUS_EXPIRED  => __( 'Expired', 'site-switchboard' ),
			Guard::STATUS_EXECUTED => __( 'Approved and run', 'site-switchboard' ),
		);
		echo '<table class="widefat striped site-switchboard-table site-switchboard-stack"><thead><tr>';
		foreach ( array( __( 'Requested', 'site-switchboard' ), __( 'Tool', 'site-switchboard' ), __( 'Input', 'site-switchboard' ), __( 'Client', 'site-switchboard' ), __( 'Result', 'site-switchboard' ), __( 'Decided', 'site-switchboard' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $data['items'] as $row ) {
			$status = (string) $row['status'];
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Requested', 'site-switchboard' ) . '">' . wp_kses_post( Screens::time_html( (string) $row['created_at'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Tool', 'site-switchboard' ) . '">' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Input', 'site-switchboard' ) . '">' . esc_html( Screens::summarize( Shown::request( $row )['input'], 40, 3 ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Client', 'site-switchboard' ) . '">' . esc_html( Screens::client_label( (string) $row['client_id'], (int) $row['user_id'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Result', 'site-switchboard' ) . '"><span class="site-switchboard-badge site-switchboard-badge-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>' . ( Guard::SCOPE_SESSION === ( $row['scope'] ?? '' ) && Guard::STATUS_REJECTED !== $status ? ' <span class="site-switchboard-muted">' . esc_html__( 'with low-risk edits for the session', 'site-switchboard' ) . '</span>' : '' ) . '</td>';
			$by = ! empty( $row['decided_by'] ) ? Screens::user_label( (int) $row['decided_by'] ) : '';
			if ( 'email' === ( $row['decided_via'] ?? '' ) ) {
				/* translators: %s: approver's email address, or their name */
				$by = sprintf( __( '%s, by email', 'site-switchboard' ), '' !== $by ? $by : (string) $row['decided_email'] );
			}
			echo '<td data-label="' . esc_attr__( 'Decided', 'site-switchboard' ) . '">' . wp_kses_post( Screens::time_html( (string) ( $row['decided_at'] ?? '' ) ) ) . ( '' !== $by ? ' ' . esc_html( $by ) : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $data['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) );
			echo '</div></div>';
		}
	}

	/**
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function rows( bool $pending, int $paged ): array {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		$offset = ( $paged - 1 ) * self::PER_PAGE;
		if ( $pending ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, Guard::STATUS_PENDING ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, Guard::STATUS_PENDING, self::PER_PAGE, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status <> %s', $table, Guard::STATUS_PENDING ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, Guard::STATUS_PENDING, self::PER_PAGE, $offset ), ARRAY_A );
		}
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}
}
