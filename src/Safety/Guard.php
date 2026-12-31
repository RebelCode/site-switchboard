<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Safety;

use RebelCode\SiteSwitchboard\Approvals\Mailer;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Guard {

	public const STATUS_PENDING  = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_EXPIRED  = 'expired';
	public const STATUS_EXECUTED = 'executed';

	public const SCOPE_ONCE    = 'once';
	public const SCOPE_SESSION = 'session';

	private static bool $call_counted = false;

	/**
	 * Allowance the current call reserved, until it writes (kept) or fails
	 * without writing (given back).
	 *
	 * @var array<int,array{bucket:string,amount:int}>
	 */
	private static array $reserved = array();

	/**
	 * Calls under way, one run inside another: where each one's reservations
	 * start, and whether the call around it had been counted.
	 *
	 * @var array<int,array{ability:string,from:int,counted:bool}>
	 */
	private static array $calls = array();

	/**
	 * A call is about to be checked. end_call() with the same name ends it.
	 */
	public static function begin_call( string $ability, bool $nested = false ): void {
		self::$calls[] = array(
			'ability' => $ability,
			'from'    => count( self::$reserved ),
			// Only a call that is running has a count to come back to.
			'counted' => $nested && self::$call_counted,
		);
	}

	/**
	 * Count one tool call of any kind toward the per-minute limit. Guard::check()
	 * skips its own count for a call already counted here.
	 *
	 * @throws GuardException When the limit is exceeded.
	 */
	public static function count_call( string $ability = '' ): void {
		$context = Context::current();
		if ( null === $context ) {
			return;
		}
		self::$call_counted = true;
		$per_minute         = Profiles::limit( 'calls_per_minute' );
		if ( $per_minute > 0 && ! self::take_minute( $context->user_id(), $context->client_id(), $per_minute ) ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'Too many calls in the last minute. Wait a minute and try again.', 'site-switchboard' ) );
		}
	}

	/**
	 * The call is over. Allowance it reserved but never used, because it
	 * recorded no change, goes back, so limits count changes as before. What
	 * a call around it reserved stays. Without a name begun, everything ends.
	 */
	public static function end_call( string $ability = '' ): void {
		$from    = 0;
		$counted = false;
		for ( $i = count( self::$calls ) - 1; $i >= 0; $i-- ) {
			if ( self::$calls[ $i ]['ability'] === $ability ) {
				$from        = self::$calls[ $i ]['from'];
				$counted     = self::$calls[ $i ]['counted'];
				self::$calls = array_slice( self::$calls, 0, $i );
				break;
			}
		}
		self::$call_counted = $counted;
		self::release_writes( $from );
	}

	/**
	 * The current call recorded a change, so what it reserved stays used.
	 */
	public static function writes_done(): void {
		self::$reserved = array();
	}

	/**
	 * Give back what the current call reserved from the session and hourly
	 * limits, for a call that failed or ended before changing anything.
	 */
	public static function release_writes( int $from = 0 ): void {
		global $wpdb;
		$table = Schema::table( 'counters' );
		foreach ( array_slice( self::$reserved, $from ) as $taken ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = IF(used > %d, used - %d, 0) WHERE bucket = %s', $table, $taken['amount'], $taken['amount'], $taken['bucket'] ) );
		}
		self::$reserved = array_slice( self::$reserved, 0, $from );
	}

	/**
	 * The refusals check() makes before it asks for approval: kill switch,
	 * turned-off tool, profile, read-only mode and used-up limits. It
	 * reserves nothing and never requests approval, so a call can run it
	 * before work that must not happen when the call would be refused.
	 *
	 * @throws GuardException When the call must not run now.
	 */
	public static function pre_check( string $ability ): void {
		$context    = Context::current();
		$user_id    = $context ? $context->user_id() : get_current_user_id();
		$client_id  = $context ? $context->client_id() : 'local';
		$session_id = $context ? $context->session_id() : '';

		if ( Settings::get( 'kill_switch' ) ) {
			self::refuse( $ability, GuardException::KILL_SWITCH, __( 'The site owner has paused all AI agent changes.', 'site-switchboard' ) );
		}
		if ( in_array( $ability, (array) Settings::get( 'disabled_abilities' ), true ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'This tool is turned off on this site.', 'site-switchboard' ) );
		}
		if ( ! Profiles::allows( $ability ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'site-switchboard' ) );
		}
		if ( Settings::get( 'read_only_mode' ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'The site is in read-only mode. AI agents can read but not change anything.', 'site-switchboard' ) );
		}

		$per_minute = Profiles::limit( 'calls_per_minute' );
		if ( $per_minute > 0 ) {
			$bucket = 'm:' . md5( $user_id . '|' . $client_id . '|' . Profiles::active_id() ) . ':' . (int) floor( time() / MINUTE_IN_SECONDS );
			$seen   = self::limit( $bucket, $per_minute, 0, 2 * MINUTE_IN_SECONDS )['used'];
			if ( $seen >= $per_minute ) {
				self::refuse( $ability, GuardException::RATE_LIMITED, __( 'Too many changes in the last minute. Wait a minute and try again.', 'site-switchboard' ) );
			}
		}
		$per_session = Profiles::limit( 'writes_per_session' );
		if ( $per_session > 0 && '' !== $session_id && self::session_limit( $session_id, $per_session )['used'] >= $per_session ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'This session has reached its limit of changes. Start a new session to continue.', 'site-switchboard' ) );
		}
		if ( $per_session > 0 && null !== $context && self::hour_limit( $user_id, $client_id, $per_session )['used'] >= $per_session ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'This connection has reached its limit of changes for the last hour. Try again later.', 'site-switchboard' ) );
		}
	}

	/**
	 * @param array<string,mixed> $input
	 * @param int                 $writes How many writes the call makes. A call that writes more than the session, the connection's hourly limit or a low-risk session grant has left waits for a one-off approval; once approved it runs in full.
	 * @throws GuardException When the call must not run now.
	 */
	public static function check( string $ability, array $input, bool $destructive, bool $always_approve = false, int $writes = 1 ): void {
		$context    = Context::current();
		$user_id    = $context ? $context->user_id() : get_current_user_id();
		$client_id  = $context ? $context->client_id() : 'local';
		$session_id = $context ? $context->session_id() : '';

		if ( Settings::get( 'kill_switch' ) ) {
			self::refuse( $ability, GuardException::KILL_SWITCH, __( 'The site owner has paused all AI agent changes.', 'site-switchboard' ) );
		}

		if ( in_array( $ability, (array) Settings::get( 'disabled_abilities' ), true ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'This tool is turned off on this site.', 'site-switchboard' ) );
		}

		if ( ! Profiles::allows( $ability ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'This connection is not allowed to use this tool.', 'site-switchboard' ) );
		}

		if ( Settings::get( 'read_only_mode' ) ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'The site is in read-only mode. AI agents can read but not change anything.', 'site-switchboard' ) );
		}

		$per_minute = Profiles::limit( 'calls_per_minute' );
		if ( ! ( self::$call_counted && null !== $context ) && $per_minute > 0 && ! self::take_minute( $user_id, $client_id, $per_minute ) ) {
			self::refuse( $ability, GuardException::RATE_LIMITED, __( 'Too many changes in the last minute. Wait a minute and try again.', 'site-switchboard' ) );
		}

		$encoded = self::encode_input( $input );
		if ( null === $encoded ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'The arguments of this call could not be read exactly, so it was refused and nothing was changed.', 'site-switchboard' ) );
		}

		$per_session = Profiles::limit( 'writes_per_session' );
		$room        = PHP_INT_MAX;
		$limits      = array();
		$session_out = __( 'This session has reached its limit of changes. Start a new session to continue.', 'site-switchboard' );
		$hour_out    = __( 'This connection has reached its limit of changes for the last hour. Try again later.', 'site-switchboard' );
		if ( $per_session > 0 && '' !== $session_id ) {
			$limit = self::session_limit( $session_id, $per_session );
			if ( $limit['used'] >= $per_session ) {
				self::refuse( $ability, GuardException::RATE_LIMITED, $session_out );
			}
			$room     = min( $room, $per_session - $limit['used'] );
			$limits[] = $limit + array( 'refusal' => $session_out );
		}
		if ( $per_session > 0 && null !== $context ) {
			$limit = self::hour_limit( $user_id, $client_id, $per_session );
			if ( $limit['used'] >= $per_session ) {
				self::refuse( $ability, GuardException::RATE_LIMITED, $hour_out );
			}
			$room     = min( $room, $per_session - $limit['used'] );
			$limits[] = $limit + array( 'refusal' => $hour_out );
		}

		$writes = max( 1, $writes );
		$batch  = $writes > 1 && $writes > $room;
		$from   = count( self::$reserved );
		if ( ! $batch ) {
			$full = self::reserve( $limits, $writes, true );
			if ( '' !== $full ) {
				self::refuse( $ability, GuardException::RATE_LIMITED, $full );
			}
		}
		try {
			self::approve_or_ask( $ability, $input, $encoded, $destructive, $always_approve, $writes, $batch, $room, $limits );
		} catch ( GuardException $e ) {
			self::release_writes( $from );
			throw $e;
		}
	}

	/**
	 * The approval half of check(), once the call fits the limits.
	 *
	 * @param array<string,mixed>                                                     $input
	 * @param array<int,array{bucket:string,cap:int,floor:int,ttl:int,used:int,refusal:string}> $limits
	 * @throws GuardException When the call must wait for approval.
	 */
	private static function approve_or_ask( string $ability, array $input, string $encoded, bool $destructive, bool $always_approve, int $writes, bool $batch, int $room, array $limits ): void {
		$context    = Context::current();
		$user_id    = $context ? $context->user_id() : get_current_user_id();
		$client_id  = $context ? $context->client_id() : 'local';
		$session_id = $context ? $context->session_id() : '';
		$grant_key  = $context ? $context->grant_key() : '';

		$forced   = $always_approve || $batch;
		$mode     = ApprovalMode::current();
		$tier     = Tier::classify( $ability, $destructive, $forced );
		$required = $forced || $destructive || ApprovalMode::ASK_ALL_WRITES === $mode;
		if ( ! $required ) {
			return;
		}

		try {
			$state = StateVersion::of( $ability, $input );
		} catch ( \Throwable $e ) {
			self::refuse( $ability, GuardException::FORBIDDEN, __( 'What this call would change could not be read, so it was refused and nothing was changed. Try again, and tell the site owner if it keeps happening.', 'site-switchboard' ) );
		}

		$call  = array(
			'user_id'    => $user_id,
			'client_id'  => $client_id,
			'ability'    => $ability,
			'hash'       => hash( 'sha256', $encoded ),
			'state'      => $state,
			'profile_id' => Profiles::active_id(),
			'grant_key'  => $grant_key,
		);
		$stale = false;
		if ( self::consume_approval( $call, $writes, $tier, $forced, $stale ) ) {
			if ( $batch ) {
				// A batch over the allowance runs in full once someone approved it.
				self::reserve( $limits, $writes, false );
			}
			return;
		}

		$exhausted = false;
		if ( ! $forced ) {
			$profile_id = $call['profile_id'];
			$grant      = Grants::use_session_grant( $profile_id, $grant_key, $user_id, $client_id, $ability, $tier, $writes );
			$grant_id   = $grant['id'];
			$exhausted  = $grant['exhausted'];
			$via        = 'session_grant';
			if ( ! $grant_id ) {
				$grant_id = Grants::run_covering( $profile_id, $ability );
				$via      = 'trusted_session';
			}
			if ( $grant_id ) {
				Audit::log(
					'approval_auto',
					array(
						'ability'       => $ability,
						'approved_via'  => $via,
						'grant_id'      => $grant_id,
						'tier'          => $tier,
						'approval_mode' => $mode,
					)
				);
				return;
			}
		}

		if ( $exhausted && $writes > 1 ) {
			$batch = true;
			$tier  = Tier::ALWAYS;
		}
		$request     = self::request_approval( $call, $session_id, $input, $encoded, $mode, $tier, $forced || $batch, $writes, $batch ? $room : null );
		$approval_id = $request['id'];
		$grantable   = Tier::session_grantable( $tier ) && Profiles::active_id() > 0 && '' !== $grant_key
			&& ! Shown::partly_hidden(
				array(
					'input'   => $encoded,
					'preview' => (string) wp_json_encode( $request['preview'] ),
				)
			);
		Audit::log(
			'approval_requested',
			array(
				'ability'       => $ability,
				'approval_id'   => $approval_id,
				'tier'          => $tier,
				'approval_mode' => $mode,
			)
		);

		$url = admin_url( 'admin.php?page=site-switchboard-approvals' );
		if ( $grantable ) {
			$message = sprintf(
				/* translators: 1: approval request id, 2: approval mode name, 3: Approvals screen URL, 4: number of changes, 5: time span such as "2 hours" */
				__( 'This change needs the site owner\'s approval (request #%1$d, mode: %2$s). Ask a site administrator to open Site Switchboard > Approvals (%3$s) and either approve this one, or approve all low-risk edits for this session (up to %4$d changes within %5$s), then repeat the same call.', 'site-switchboard' ),
				$approval_id,
				ApprovalMode::label( $mode ),
				$url,
				Grants::session_writes(),
				human_time_diff( 0, Grants::session_ttl() )
			);
		} else {
			$message = sprintf(
				/* translators: 1: approval request id, 2: approval mode name, 3: Approvals screen URL */
				__( 'This change needs the site owner\'s approval (request #%1$d, mode: %2$s). Changes like this are approved one at a time: ask a site administrator to approve this one under Site Switchboard > Approvals (%3$s), then repeat the same call.', 'site-switchboard' ),
				$approval_id,
				ApprovalMode::label( $mode ),
				$url
			);
		}
		if ( $batch ) {
			$message = sprintf(
				/* translators: %d: number of changes the call makes */
				__( 'This call makes %d changes, more than this session has left, so it needs its own approval.', 'site-switchboard' ),
				$writes
			) . ' ' . $message;
		} elseif ( $exhausted ) {
			$message = __( 'The session approval for low-risk edits has used all its changes.', 'site-switchboard' ) . ' ' . $message;
		}
		if ( $stale ) {
			$message = __( 'The earlier approval for this call no longer applies: what it changes is different from when it was approved, or the call now carries more risk.', 'site-switchboard' ) . ' ' . $message;
		}
		$preview = Preview::text( null === $request['preview'] ? null : Preview::masked( $request['preview'] ) );
		if ( '' !== $preview ) {
			/* translators: %s: what the change will do, several lines */
			$message .= "\n\n" . sprintf( __( 'What it will do, to show the user:%s', 'site-switchboard' ), "\n" . $preview );
		}
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is returned to the MCP client as a JSON error, never printed as HTML; escaping would encode apostrophes in it.
		$refusal = new GuardException( GuardException::APPROVAL_REQUIRED, $message, $approval_id );
		throw $refusal->with_mode( $mode )->with_options( $tier, $grantable ? array( self::SCOPE_ONCE, self::SCOPE_SESSION ) : array( self::SCOPE_ONCE ), $preview );
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Fetch one approval row as an associative array.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get_approval( int $approval_id ): ?array {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $approval_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Approve or reject a pending request.
	 *
	 * @param string $status approved|rejected.
	 * @param string $scope  once|session. A session approval also covers the agent's other low-risk calls for the rest of its session, within the grant's cap; only low-risk requests accept it.
	 */
	public static function decide( int $approval_id, string $status, int $decided_by, string $scope = self::SCOPE_ONCE ): bool {
		return self::settle( $approval_id, $status, $decided_by, $scope, '' );
	}

	/**
	 * Approve or reject a pending request, once, from a signed email link. The
	 * link endpoint has already checked the token, the recipient and, for a
	 * site user, their session; $user_id is 0 for an approver outside the site.
	 * Only requests a link may decide are accepted here.
	 */
	public static function decide_by_link( int $approval_id, string $status, int $user_id, string $email ): bool {
		$row = self::get_approval( $approval_id );
		return '' !== $email && null !== $row && self::link_decidable( $row, $user_id, $status ) && self::settle( $approval_id, $status, $user_id, self::SCOPE_ONCE, $email );
	}

	/**
	 * Whether an email link may decide this request: low-risk edits, which
	 * can be undone, for an approver outside the site. Site users decide
	 * every request signed in on the Approvals screen, since an agent that
	 * can read their inbox could otherwise open the link itself. A change
	 * whose text the confirm page leaves out can be rejected there, not
	 * approved.
	 *
	 * @param array<string,mixed> $row
	 * @param int                 $user_id The link's site user, 0 for an approver outside the site.
	 * @param string              $status  approved|rejected.
	 */
	public static function link_decidable( array $row, int $user_id, string $status ): bool {
		return 0 === $user_id && empty( $row['forced'] ) && Tier::LOW === (string) ( $row['tier'] ?? '' )
			&& ( self::STATUS_REJECTED === $status || Mailer::shows_change( $row ) );
	}

	private static function settle( int $approval_id, string $status, int $decided_by, string $scope, string $email ): bool {
		global $wpdb;
		if ( ! in_array( $status, array( self::STATUS_APPROVED, self::STATUS_REJECTED ), true ) ) {
			return false;
		}
		$session = self::STATUS_APPROVED === $status && self::SCOPE_SESSION === $scope;
		$row     = $session ? self::get_approval( $approval_id ) : null;
		if ( $session && ( null === $row || '' !== $email || ! self::session_grantable( $row ) || ! user_can( $decided_by, 'manage_options' ) ) ) {
			return false;
		}
		self::expire_stale();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			Schema::table( 'approvals' ),
			array(
				'status'        => $status,
				'decided_by'    => $decided_by,
				'decided_at'    => current_time( 'mysql', true ),
				'scope'         => $session ? self::SCOPE_SESSION : self::SCOPE_ONCE,
				'decided_via'   => '' === $email ? '' : 'email',
				'decided_email' => $email,
			),
			array(
				'id'     => $approval_id,
				'status' => self::STATUS_PENDING,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( $updated && $session && null !== $row ) {
			Grants::create_session_grant( (int) $row['profile_id'], (string) $row['grant_key'], (int) $row['user_id'], (string) $row['client_id'], (string) $row['tier'], $approval_id, $decided_by );
		}
		if ( $updated ) {
			$data = array(
				'approval_id' => $approval_id,
				'decided_by'  => $decided_by,
			);
			if ( '' !== $email ) {
				$data['decided_via'] = 'email';
				$data['recipient']   = $email;
			}
			Audit::log( 'approval_' . $status, $data );
		}
		return (bool) $updated;
	}

	/**
	 * Whether "approve all low-risk edits for this session" may be offered
	 * for a request on the Approvals screen. Requests stored before tiers have no tier and are
	 * approved once.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function session_grantable( array $row ): bool {
		// Nobody approves a run of edits from a request they were shown only part of.
		return ! Shown::partly_hidden( $row ) && empty( $row['forced'] ) && (int) ( $row['writes'] ?? 1 ) <= 1 && Tier::session_grantable( (string) ( $row['tier'] ?? '' ) ) && (int) $row['profile_id'] > 0 && '' !== (string) $row['grant_key'];
	}

	public static function expire_stale(): int {
		global $wpdb;
		$ttl = (int) Settings::get( 'approval_ttl' );
		if ( $ttl <= 0 ) {
			return 0;
		}
		$table  = Schema::table( 'approvals' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $ttl );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE status IN (%s, %s) AND created_at < %s', $table, self::STATUS_EXPIRED, self::STATUS_PENDING, self::STATUS_APPROVED, $cutoff ) );
	}

	/**
	 * @return never
	 * @throws GuardException Always.
	 */
	private static function refuse( string $ability, string $reason, string $message ): void {
		Audit::log(
			'guard_refused',
			array(
				'ability' => $ability,
				'reason'  => $reason,
			)
		);
		throw new GuardException( $reason, $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the MCP client as a JSON error, never printed as HTML.
	}

	private static function take_minute( int $user_id, string $client_id, int $per_minute ): bool {
		$bucket = 'm:' . md5( $user_id . '|' . $client_id . '|' . Profiles::active_id() ) . ':' . (int) floor( time() / MINUTE_IN_SECONDS );
		return self::bump( $bucket, 1, $per_minute, 0, 2 * MINUTE_IN_SECONDS, true );
	}

	/**
	 * @return array{bucket:string,cap:int,floor:int,ttl:int,used:int}
	 */
	private static function session_limit( string $session_id, int $cap ): array {
		global $wpdb;
		$table = Schema::table( 'changes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$floor = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE session_id = %s', $table, $session_id ) );
		return self::limit( 's:' . hash( 'sha256', $session_id ), $cap, $floor, 30 * DAY_IN_SECONDS );
	}

	/**
	 * The hourly limit counts per clock hour; the floor still counts the
	 * changes recorded in the last sixty minutes.
	 *
	 * @return array{bucket:string,cap:int,floor:int,ttl:int,used:int}
	 */
	private static function hour_limit( int $user_id, string $client_id, int $cap ): array {
		global $wpdb;
		$table      = Schema::table( 'changes' );
		$profile_id = Profiles::active_id();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$floor = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND client_id = %s AND profile_id = %d AND created_at >= %s', $table, $user_id, $client_id, $profile_id, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		return self::limit( 'h:' . md5( $user_id . '|' . $client_id . '|' . $profile_id ) . ':' . (int) floor( time() / HOUR_IN_SECONDS ), $cap, $floor, 2 * HOUR_IN_SECONDS );
	}

	/**
	 * @return array{bucket:string,cap:int,floor:int,ttl:int,used:int}
	 */
	private static function limit( string $bucket, int $cap, int $floor, int $ttl ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$counted = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT used FROM %i WHERE bucket = %s', Schema::table( 'counters' ), $bucket ) );
		return array(
			'bucket' => $bucket,
			'cap'    => $cap,
			'floor'  => $floor,
			'ttl'    => $ttl,
			'used'   => max( $floor, $counted ),
		);
	}

	/**
	 * Take $writes from every limit, or from none. Guarded, each take is one
	 * conditional UPDATE, so parallel calls can't both get the last of it.
	 *
	 * @param array<int,array{bucket:string,cap:int,floor:int,ttl:int,refusal:string}> $limits
	 * @return string Empty when taken, else the refusal message of the limit that was full.
	 */
	private static function reserve( array $limits, int $writes, bool $guarded ): string {
		$from = count( self::$reserved );
		foreach ( $limits as $limit ) {
			if ( ! self::bump( $limit['bucket'], $writes, $limit['cap'], $limit['floor'], $limit['ttl'], $guarded ) ) {
				self::release_writes( $from );
				return $limit['refusal'];
			}
			self::$reserved[] = array(
				'bucket' => $limit['bucket'],
				'amount' => $writes,
			);
		}
		return '';
	}

	private static function bump( string $bucket, int $amount, int $cap, int $floor, int $ttl, bool $guarded ): bool {
		global $wpdb;
		$table   = Schema::table( 'counters' );
		$expires = gmdate( 'Y-m-d H:i:s', time() + $ttl );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (bucket, used, expires_at) VALUES (%s, 0, %s) ON DUPLICATE KEY UPDATE bucket = bucket', $table, $bucket, $expires ) );
		if ( $guarded ) {
			$taken = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = GREATEST(used, %d) + %d, expires_at = %s WHERE bucket = %s AND GREATEST(used, %d) + %d <= %d', $table, $floor, $amount, $expires, $bucket, $floor, $amount, $cap ) );
		} else {
			$taken = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used = GREATEST(used, %d) + %d, expires_at = %s WHERE bucket = %s', $table, $floor, $amount, $expires, $bucket ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $taken;
	}

	public static function prune_counters(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', Schema::table( 'counters' ), gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Canonical JSON, so an identical repeat of the call matches its approval.
	 * Null when JSON can't hold the input as it is, such as an infinite number.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function encode_input( array $input ): ?string {
		// Arguments are read by name, so their order is free. What they hold is kept as received: a tool that walks a map takes it in that order.
		if ( array() === array_filter( array_keys( $input ), 'is_int' ) ) {
			ksort( $input );
		}
		// wp_json_encode() rewrites invalid UTF-8, which would make different inputs equal.
		$json = json_encode( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return false !== $json && self::reads_back( $input, json_decode( $json, true ) ) ? $json : null;
	}

	/**
	 * @param mixed $sent
	 * @param mixed $read
	 */
	private static function reads_back( $sent, $read ): bool {
		if ( is_object( $sent ) ) {
			$sent = get_object_vars( $sent );
		}
		if ( is_array( $sent ) ) {
			if ( ! is_array( $read ) || array_keys( $sent ) !== array_keys( $read ) ) {
				return false;
			}
			foreach ( $sent as $key => $value ) {
				if ( ! self::reads_back( $value, $read[ $key ] ) ) {
					return false;
				}
			}
			return true;
		}
		// JSON writes 10.0 as 10.
		return is_float( $sent ) && is_int( $read ) ? (float) $read === $sent : $sent === $read;
	}

	/**
	 * Claim an approval given for exactly this call, by the same connection
	 * and session, for the object as it is now, under the same or a stricter
	 * classification. An approved row for the same input that no longer fits
	 * is expired, so the agent asks again and the approver sees the change.
	 *
	 * @param array{user_id:int,client_id:string,ability:string,hash:string,state:string,profile_id:int,grant_key:string} $call
	 */
	private static function consume_approval( array $call, int $writes, string $tier, bool $forced, bool &$stale ): bool {
		global $wpdb;
		self::expire_stale();
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, tier, forced, state_version, grant_key FROM %i WHERE input_hash = %s AND user_id = %d AND client_id = %s AND ability = %s AND status = %s AND profile_id = %d AND grant_key = %s AND writes >= %d ORDER BY id ASC', $table, $call['hash'], $call['user_id'], $call['client_id'], $call['ability'], self::STATUS_APPROVED, $call['profile_id'], $call['grant_key'], $writes ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! hash_equals( (string) $row['grant_key'], $call['grant_key'] ) ) {
				continue;
			}
			$id     = (int) $row['id'];
			$covers = Tier::rank( (string) $row['tier'] ) >= Tier::rank( $tier ) && ( ! $forced || ! empty( $row['forced'] ) );
			$same   = hash_equals( (string) $row['state_version'], $call['state'] );
			if ( ! $covers || ! $same ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $table, array( 'status' => self::STATUS_EXPIRED ), array( 'id' => $id, 'status' => self::STATUS_APPROVED ), array( '%s' ), array( '%d', '%s' ) );
				Audit::log(
					'approval_stale',
					array(
						'ability'     => $call['ability'],
						'approval_id' => $id,
						'reason'      => $covers ? 'state_changed' : 'tier_changed',
					)
				);
				$stale = true;
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$claimed = $wpdb->update(
				$table,
				array( 'status' => self::STATUS_EXECUTED ),
				array(
					'id'     => $id,
					'status' => self::STATUS_APPROVED,
				),
				array( '%s' ),
				array( '%d', '%s' )
			);
			if ( $claimed ) {
				Audit::log(
					'approval_executed',
					array(
						'ability'     => $call['ability'],
						'approval_id' => $id,
					)
				);
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array{user_id:int,client_id:string,ability:string,hash:string,state:string,profile_id:int,grant_key:string} $call
	 * @param array<string,mixed> $input
	 * @param int|null            $room   What the session had left, when the call exceeds it.
	 * @return array{id:int,preview:?array<string,mixed>}
	 */
	private static function request_approval( array $call, string $session_id, array $input, string $encoded, string $mode, string $tier, bool $forced, int $writes = 1, ?int $room = null ): array {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, preview FROM %i WHERE input_hash = %s AND user_id = %d AND client_id = %s AND ability = %s AND status = %s AND tier = %s AND forced = %d AND writes = %d AND profile_id = %d AND grant_key = %s AND state_version = %s ORDER BY id DESC LIMIT 1', $table, $call['hash'], $call['user_id'], $call['client_id'], $call['ability'], self::STATUS_PENDING, $tier, $forced ? 1 : 0, $writes, $call['profile_id'], $call['grant_key'], $call['state'] ), ARRAY_A );
		if ( is_array( $existing ) ) {
			return array(
				'id'      => (int) $existing['id'],
				'preview' => Preview::decode( (string) $existing['preview'] ),
			);
		}
		// A pending request for the same call made under another classification, or for the object as it was before, must not be approved in its place.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE input_hash = %s AND user_id = %d AND client_id = %s AND ability = %s AND status = %s', $table, self::STATUS_EXPIRED, $call['hash'], $call['user_id'], $call['client_id'], $call['ability'], self::STATUS_PENDING ) );
		$preview = Preview::build( $call['ability'], $input );
		if ( null !== $room ) {
			$preview = Preview::with_batch( $preview, $writes, $room );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			array(
				'session_id'    => $session_id,
				'client_id'     => $call['client_id'],
				'user_id'       => $call['user_id'],
				'profile_id'    => $call['profile_id'],
				'grant_key'     => $call['grant_key'],
				'mode'          => $mode,
				'forced'        => $forced ? 1 : 0,
				'tier'          => $tier,
				'writes'        => $writes,
				'ability'       => $call['ability'],
				'input'         => $encoded,
				'input_hash'    => $call['hash'],
				'state_version' => $call['state'],
				'preview'       => null === $preview ? '' : (string) wp_json_encode( $preview ),
				'status'        => self::STATUS_PENDING,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		if ( $id > 0 ) {
			/**
			 * Fires once when an agent's call creates a new approval request.
			 *
			 * @param int $id The approval id.
			 */
			do_action( 'site_switchboard_approval_created', $id );
		}
		return array(
			'id'      => $id,
			'preview' => $preview,
		);
	}

	/**
	 * Requests stored before input_hash existed get it from their stored input,
	 * which is the exact canonical JSON the hash is taken of. One without its
	 * input can't be matched to a call, so it expires.
	 */
	public static function backfill_input_hashes(): int {
		global $wpdb;
		$table = Schema::table( 'approvals' );
		$last  = 0;
		$done  = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, input FROM %i WHERE input_hash = %s AND id > %d ORDER BY id ASC LIMIT 500', $table, '', $last ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();
			$more = 500 === count( $rows );
			foreach ( $rows as $row ) {
				$last = (int) $row['id'];
				if ( '' === (string) $row['input'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update( $table, array( 'status' => self::STATUS_EXPIRED ), array( 'id' => $last ), array( '%s' ), array( '%d' ) );
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$done += (int) $wpdb->update( $table, array( 'input_hash' => hash( 'sha256', (string) $row['input'] ) ), array( 'id' => $last ), array( '%s' ), array( '%d' ) );
			}
		} while ( $more );
		return $done;
	}
}
