<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Settings;

defined( 'ABSPATH' ) || exit;

final class Redact {

	private const HIDDEN = '[redacted]';

	private const NAME_KEY    = '#^(?:billing_name|shipping_name|customer_name|full_name|author|author_name|comment_author|reviewer|display_name)$#';
	private const FIRST_KEY   = '#(?:^|_)first_?name$#';
	private const PAYMENT_KEY = '#(?:^|_)(?:card|card_number|cc_number|card_last4|last4|last_four|cvc|cvv|card_expiry|exp_month|exp_year|iban|bic|swift|account_number|routing_number|sort_code|bank_account|transaction_id|payment_token|payment_method_token|stripe_customer_id|stripe_source_id|paypal_payer_id)$#';
	private const PHONE_KEY   = '#(?:^|_)(?:phone|phone_number|mobile|telephone|tel|fax)$#';
	private const IP_KEY      = '#(?:^|_)(?:ip|ip_address|ip_addr|remote_addr|user_agent)$#';
	private const AVATAR_KEY  = '#(?:^|_)avatar(?:_urls?)?$#';
	private const ADDRESS_KEY = '#(?:^|_)(?:address_?[12]|address_line_?[12]|street|street_address|postcode|post_code|postal_code|zip|zip_code|zipcode)$#';
	private const LOGIN_KEYS  = array( 'login', 'user_login', 'username', 'customer_username', 'nicename', 'user_nicename' );

	private const SECRET_NAMES = '[\w-]*(?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|apikey|auth(?:orization)?|access[_-]?key|private[_-]?key|client[_-]?secret|signature|salt|license[_-]?key)[\w-]*';

	private const KEY_BLOCK_MAX = 65536;

	/** An at sign in full width (two forms, as bytes) or as an HTML entity, and a dot as one. */
	private const AT  = '/\xEF(?:\xBC\xA0|\xB9\xAB)|&(?:amp;)*(?:commat|#0*64|#x0*40);/i';
	private const DOT = '/&(?:amp;)*(?:period|#0*46|#x0*2e);/i';

	/** A match starts where a run of its characters does, or where the last one ended, so a long run is read once. */
	private const EMAIL_TEXT = '/(?:\G|(?<![\p{L}\p{M}\p{N}._%+\'-]))[\p{L}\p{M}\p{N}._%+\'-]++@[\p{L}\p{M}\p{N}.-]{1,253}\.(?:[A-Za-z]{2,}|\p{L}[\p{L}\p{M}]+)/iu';

	/** Each byte that is not part of valid UTF-8. */
	private const BAD_BYTE = '/(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})(*SKIP)(*F)|./s';

	/** A word with an at sign and a DEL, which is put in place of a bad byte. */
	private const BROKEN_WORD = '/(?<![^\s<>"])(?=[^\s<>"\x7F]*+\x7F)(?=[^\s<>"@]*+@)[^\s<>"]++/u';

	private const IPV4_TEXT  = '/(?<!\d)(?<!\d\.)(?:\d{1,3}\.){3}\d{1,3}(?!\.?\d)/';
	private const IPV6_TEXT  = '/(?<![\w:])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![\w:])/';

	private const MASKED = '/[^\s*]\*\*\*@[^\s*]{1,6}\*\*\*(?:\.[A-Za-z0-9-]+)?|(?<![\d.])\d{1,3}\.\d{1,3}\.x\.x(?!\w)|\b[0-9A-Fa-f]{1,4}:[0-9A-Fa-f]{1,4}::x\b/';

	private static bool $as_stored = false;

	/**
	 * Masks strings shaped like credentials, whatever they are called.
	 */
	public static function mask( string $text ): string {
		$text = self::mask_key_blocks( $text );
		if ( null === $text ) {
			return '[redacted]';
		}
		$rules = array(
			'#eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*#'                 => '[redacted]',
			'#\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}#'                             => '[redacted]',
			'#\b(?:ghp|gho|ghs|ghu|ghr|github_pat)_[A-Za-z0-9_]{16,}#'                   => '[redacted]',
			'#\bwhsec_[A-Za-z0-9+/=]{16,}#'                                              => '[redacted]',
			'#\bSG\.[A-Za-z0-9_-]{16,}\.[A-Za-z0-9_-]{16,}#'                             => '[redacted]',
			'#\b(?:npm_[A-Za-z0-9]{36}|glpat-[A-Za-z0-9_-]{20,}|GOCSPX-[A-Za-z0-9_-]{20,}|ya29\.[A-Za-z0-9_-]{20,}|shp(?:at|ss|ca|pa)_[A-Fa-f0-9]{32})#' => '[redacted]',
			'#\bsk-(?=[A-Za-z0-9_-]*[A-Z])(?=[A-Za-z0-9_-]*\d)[A-Za-z0-9_-]{20,}#'       => '[redacted]',
			'#(hooks\.slack\.com/services/)[A-Za-z0-9/_-]{20,}#'                          => '$1[redacted]',
			// A block with no END line: only what a key can hold, so whatever follows it stays readable.
			'#-----BEGIN [A-Z ]{0,30}PRIVATE KEY(?: BLOCK)?-----'
				. '(?:(?:\s|\\\\++[rn]|<br[ \t]?/?>|&gt;|[>"\'])*+(?:Proc-Type|DEK-Info|Version|Comment|MessageID|Hash|Charset): [^\r\n\\\\<"\']{0,100}+){0,8}+'
				. '(?:(?:\s|\\\\++[rn]|<br[ \t]?/?>|&gt;|[>"\'])*+[A-Za-z0-9+/=]{16,8192}+){0,256}+#' => '[redacted]',
			'#\bxox[abprs]-[A-Za-z0-9-]{10,}#'                                           => '[redacted]',
			'#\b(?:AKIA|ASIA)[A-Z0-9]{12,}#'                                             => '[redacted]',
			'#\bAIza[A-Za-z0-9_-]{30,}#'                                                 => '[redacted]',
			'#(?i)\bbearer\s+[A-Za-z0-9._~+/=-]{8,}#'                                    => 'Bearer [redacted]',
			'#(?i)\b(basic)\s+[A-Za-z0-9+/=]{12,}#'                                      => '$1 [redacted]',
			'#(?i)(://[^/\s:@]+:)[^@\s/]+@#'                                             => '$1[redacted]@',
			'#(?i)(\[(["\']?)' . self::SECRET_NAMES . '\2\]\s*=>[ \t]*)(?!Array\s*$|[\w\\\\]+ Object\s*$)[^\r\n]+#m' => '$1[redacted]',
			'#(?i)(\[(["\'])' . self::SECRET_NAMES . '\2\]\s*=>\s*string\(\d+\)\s*")[^\r\n]*#' => '$1[redacted]"',
			'#\$[PH]\$[./0-9A-Za-z]{31}#'                                               => '[redacted]',
			'#(?:\$wp)?\$2[abxy]?\$\d{2}\$[./A-Za-z0-9]{53}#'                           => '[redacted]',
			'#\$argon2(?:id|i|d)\$[^\s"\',]+#'                                           => '[redacted]',
			'#(?i)\b(token|bearer|basic)(\s*[:=]?\s+)(?!\[redacted\])[^\s"\',;)]{4,}#'   => '$1$2[redacted]',
			'#(?i)((?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|apikey|auth(?:orization)?|access[_-]?key|private[_-]?key|client[_-]?secret|signature|salt|license[_-]?key)["\']?\s*[:=]>?\s*["\']?)[^\s"\',;&)]+#' => '$1[redacted]',
			'#(?i)([?&](?:key|token|password|secret|api_key|apikey|access_token|auth)=)[^&\s]+#' => '$1[redacted]',
			'#\b[A-Fa-f0-9]{32,}\b#'                                                     => '[redacted]',
		);
		foreach ( $rules as $pattern => $replacement ) {
			$text = preg_replace( $pattern, $replacement, $text );
			// The pattern engine gave up, so nothing is known about the text.
			if ( null === $text ) {
				return '[redacted]';
			}
		}
		// Long runs are blanked last, except a slug that is a segment of an address.
		$text = preg_replace_callback(
			'#\b[A-Za-z0-9+_-]{40,}={0,2}#',
			static function ( array $run ) use ( $text ): string {
				list( $found, $at ) = $run[0];
				$in_address = $at > 0 && '/' === $text[ $at - 1 ]
					&& 1 === preg_match( '~\G(?:\z|[/?#.,)\]"\'<>\s])~', $text, $unused, 0, $at + strlen( $found ) );
				return $in_address && self::is_slug( $found ) ? $found : '[redacted]';
			},
			$text,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
		return null === $text ? '[redacted]' : $text;
	}

	/**
	 * Lower-case words joined by single hyphens, a few of them short numbers.
	 * Anything else that long is taken for a token.
	 */
	private static function is_slug( string $run ): bool {
		// The lookahead keeps out what starts like an API key.
		if ( 1 !== preg_match( '/\A(?!(?:sk|pk|rk)-)(?:[a-z]{1,24}|[0-9]{1,4})(?:-(?:[a-z]{1,24}|[0-9]{1,4})){3,}\z/', $run ) ) {
			return false;
		}
		$parts  = explode( '-', $run );
		$words  = preg_grep( '/[a-z]/', $parts );
		$vowels = preg_grep( '/[aeiou]/', $words );
		return ( count( $parts ) - count( $words ) ) * 4 <= count( $parts ) && count( $vowels ) * 2 > count( $words );
	}

	/**
	 * Whether a text a person wrote carries something shaped like a credential.
	 * mask() blanks whatever follows "basic", "token" or "bearer"; in prose
	 * that is usually a plain word, which is let through here.
	 */
	public static function holds_secret( string $text ): bool {
		$probe = preg_replace( '/\b((?i:basic|token|bearer))([ \t\r\n]+)(?=[A-Za-z]{1,24}(?:[\'-][A-Za-z]{1,24})*(?![A-Za-z0-9+\/=_~\'-]|\.[A-Za-z0-9]))/', '$1,$2', $text );
		// The pattern engine gave up, so nothing is known about the text.
		return null === $probe || self::mask( $probe ) !== $probe;
	}

	/**
	 * Blank each private key from its BEGIN line through its END line, whatever
	 * is between, up to KEY_BLOCK_MAX bytes. The markers are found first and
	 * paired in one pass, so many BEGIN lines cost no backtracking.
	 *
	 * @return string|null Null when the markers could not be searched for.
	 */
	private static function mask_key_blocks( string $text ): ?string {
		$found = preg_match_all( '#-----(BEGIN|END) [A-Z ]{0,30}PRIVATE KEY(?: BLOCK)?-----#', $text, $markers, PREG_OFFSET_CAPTURE );
		if ( false === $found ) {
			return null;
		}
		$out    = '';
		$copied = 0;
		$open   = array();
		$first  = 0;
		foreach ( $markers[0] as $i => $marker ) {
			list( $line, $at ) = $marker;
			if ( 'BEGIN' === $markers[1][ $i ][0] ) {
				$open[] = $at;
				continue;
			}
			$end   = $at + strlen( $line );
			$count = count( $open );
			while ( $first < $count && $end - $open[ $first ] > self::KEY_BLOCK_MAX ) {
				++$first;
			}
			if ( $first < $count ) {
				$out   .= substr( $text, $copied, $open[ $first ] - $copied ) . '[redacted]';
				$copied = $end;
				$first  = $count;
			}
		}
		return $out . substr( $text, $copied );
	}

	/**
	 * Whether agents see customers' and users' contact details as stored.
	 * Off unless the site owner turns it on.
	 */
	public static function shares_contact_details(): bool {
		/**
		 * Whether customer and user contact details reach the AI unmasked.
		 *
		 * @param bool                     $share   The site setting.
		 * @param array<string,mixed>|null $profile The connection profile in use, if any.
		 */
		return (bool) apply_filters( 'site_switchboard_share_customer_contact', (bool) Settings::get( 'share_customer_contact' ), Profiles::active() );
	}

	/**
	 * Whether a search term has to be refused because it could be used to
	 * test for an email address that masking hides.
	 */
	public static function refuses_search( string $term ): bool {
		if ( self::shares_contact_details() ) {
			return false;
		}
		return false !== strpos( $term, '@' )
			|| 1 === preg_match( self::AT, $term )
			|| 1 === preg_match( '/\d{1,3}\.\d{1,3}/', $term )
			|| false !== strpos( $term, '::' )
			|| 1 === preg_match( '/[0-9a-f]{1,4}:[0-9a-f]{1,4}/i', $term );
	}

	/**
	 * Byte ranges of the email and IP addresses in $text, as [start, end).
	 * Null when the text can't be scanned.
	 *
	 * @return array<int,array{0:int,1:int}>|null
	 */
	public static function contact_spans( string $text ): ?array {
		$emails = self::emails( $text );
		if ( null === $emails ) {
			return null;
		}
		$spans = array();
		foreach ( $emails as list( $start, $length ) ) {
			$spans[] = array( $start, $start + $length );
		}
		foreach ( array( array( self::IPV4_TEXT, FILTER_FLAG_IPV4 ), array( self::IPV6_TEXT, FILTER_FLAG_IPV6 ) ) as list( $pattern, $flag ) ) {
			$found = preg_match_all( $pattern, $text, $matches, PREG_OFFSET_CAPTURE );
			if ( false === $found ) {
				return null;
			}
			foreach ( $found ? $matches[0] : array() as $match ) {
				if ( false !== filter_var( $match[0], FILTER_VALIDATE_IP, $flag ) ) {
					$spans[] = array( $match[1], $match[1] + strlen( $match[0] ) );
				}
			}
		}
		return $spans;
	}

	/**
	 * Whether personal() removes or masks what is filed under this key.
	 */
	public static function withholds_key( string $key ): bool {
		return self::is_avatar_key( $key ) || self::is_contact_meta_key( $key );
	}

	private static function is_avatar_key( string $key ): bool {
		return 1 === preg_match( self::AVATAR_KEY, strtolower( ltrim( $key, '_' ) ) );
	}

	public static function is_contact_meta_key( string $key ): bool {
		return '' !== self::kind( $key, array(), array() );
	}

	/**
	 * The user columns an agent's search may match: only the display name
	 * unless contact details are shared, because the login, email and the
	 * nicename derived from the login all give an address away.
	 *
	 * @return array<int,string>
	 */
	public static function user_search_columns(): array {
		return self::shares_contact_details()
			? array( 'user_login', 'user_email', 'user_nicename', 'display_name' )
			: array( 'display_name' );
	}

	public static function limit_user_search(): void {
		if ( self::shares_contact_details() ) {
			return;
		}
		$limit = static function ( $query ) use ( &$limit ) {
			remove_action( 'pre_user_query', $limit );
			global $wpdb;
			// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users -- narrows the WP_User_Query that is already running on this table.
			$query->query_where .= " AND {$wpdb->users}.display_name <> {$wpdb->users}.user_login AND {$wpdb->users}.display_name <> {$wpdb->users}.user_email AND LOCATE('@', {$wpdb->users}.display_name) = 0";
		};
		add_action( 'pre_user_query', $limit );
	}

	public static function regex_refused_error(): \WP_Error {
		return Support::error( 'regex_refused', __( 'Regular expression search is not available while the site hides customer contact details. Turn on contact sharing to use regex search.', 'site-switchboard' ) );
	}

	public static function search_refused_error(): \WP_Error {
		return Support::error( 'search_refused', __( 'Searching by email address is not available because the site does not share customer contact details.', 'site-switchboard' ) );
	}

	/**
	 * Masks customer and user contact details in data an ability returns:
	 * emails, phone numbers, street addresses and postcodes, IP addresses and
	 * payment details. Names keep their first letter and the last name. IDs,
	 * totals and statuses are left alone.
	 *
	 * @param mixed             $data
	 * @param array<int,string> $name_keys  Extra keys that hold a person's full name.
	 * @param bool              $free_text  Also mask emails and IP addresses inside any other text.
	 * @param array<int,string> $login_keys Extra keys that hold a login or a slug derived from one.
	 * @return mixed
	 */
	public static function personal( $data, array $name_keys = array(), bool $free_text = false, array $login_keys = array() ) {
		if ( self::$as_stored || self::shares_contact_details() ) {
			return $data;
		}
		return self::walk( $data, $name_keys, $login_keys, $free_text, '' );
	}

	/**
	 * Runs $read with personal() leaving contact details as they are stored,
	 * for what a person reads on the Approvals screen and for comparing values.
	 * Nothing it returns may reach an agent or an email.
	 *
	 * @return mixed
	 */
	public static function unmasked( callable $read ) {
		$before          = self::$as_stored;
		self::$as_stored = true;
		try {
			return $read();
		} finally {
			self::$as_stored = $before;
		}
	}

	/**
	 * Runs $read as for an agent, also inside unmasked().
	 *
	 * @return mixed
	 */
	public static function masked( callable $read ) {
		$before          = self::$as_stored;
		self::$as_stored = false;
		try {
			return $read();
		} finally {
			self::$as_stored = $before;
		}
	}

	/**
	 * Whether what is read now is for the site owner, as unmasked() has it.
	 */
	public static function is_unmasked(): bool {
		return self::$as_stored;
	}

	/**
	 * Whether $new holds a masked email or IP address that $old doesn't, which
	 * means an agent is writing back a value it only saw masked.
	 */
	public static function adds_masked( string $new, string $old ): bool {
		if ( self::shares_contact_details() || ! preg_match_all( self::MASKED, $new, $found ) ) {
			return false;
		}
		foreach ( array_unique( $found[0] ) as $token ) {
			if ( false === strpos( $old, $token ) ) {
				return true;
			}
		}
		return false;
	}

	public static function masked_write_error(): \WP_Error {
		return Support::error( 'masked_value', __( 'The new value contains an email or IP address that was masked when you read it, so saving it would overwrite the real one. Nothing was changed. Change only the parts you need, for example with replace-in-post, or ask the site owner to share contact details.', 'site-switchboard' ), 409 );
	}

	/**
	 * @param mixed             $data
	 * @param array<int,string> $name_keys
	 * @param array<int,string> $login_keys
	 * @return mixed
	 */
	private static function walk( $data, array $name_keys, array $login_keys, bool $free_text, string $kind ) {
		if ( $data instanceof \stdClass ) {
			return (object) self::walk( (array) $data, $name_keys, $login_keys, $free_text, $kind );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				if ( is_string( $key ) && self::is_avatar_key( $key ) ) {
					unset( $data[ $key ] );
					continue;
				}
				$data[ $key ] = self::walk( $value, $name_keys, $login_keys, $free_text, is_string( $key ) ? self::kind( $key, $name_keys, $login_keys ) : $kind );
			}
			return $data;
		}
		if ( ( is_int( $data ) || is_float( $data ) ) && in_array( $kind, array( 'phone', 'hidden' ), true ) ) {
			$data = (string) $data;
		}
		if ( ! is_string( $data ) || '' === trim( $data ) ) {
			return $data;
		}
		switch ( $kind ) {
			case 'email':
				return self::email( $data );
			case 'phone':
				return self::phone( $data );
			case 'ip':
				return self::ip( $data );
			case 'first':
				return self::initial( $data );
			case 'name':
				return self::name( $data );
			case 'login':
				return false !== strpos( $data, '@' ) ? self::email( $data ) : self::first_char( trim( $data ) ) . '***';
			case 'hidden':
				return self::HIDDEN;
		}
		return $free_text ? self::text( $data ) : $data;
	}

	/**
	 * @param array<int,string> $name_keys
	 * @param array<int,string> $login_keys
	 */
	private static function kind( string $key, array $name_keys, array $login_keys ): string {
		$key = strtolower( ltrim( $key, '_' ) );
		if ( in_array( $key, $login_keys, true ) ) {
			return 'login';
		}
		if ( in_array( $key, $name_keys, true ) || 1 === preg_match( self::NAME_KEY, $key ) ) {
			return 'name';
		}
		if ( 1 === preg_match( self::FIRST_KEY, $key ) ) {
			return 'first';
		}
		if ( in_array( $key, self::LOGIN_KEYS, true ) ) {
			return 'login';
		}
		if ( 1 === preg_match( self::PAYMENT_KEY, $key ) ) {
			return 'hidden';
		}
		if ( false !== strpos( $key, 'email' ) ) {
			return 'email';
		}
		if ( 1 === preg_match( self::PHONE_KEY, $key ) ) {
			return 'phone';
		}
		if ( 1 === preg_match( self::IP_KEY, $key ) ) {
			return 'ip';
		}
		if ( 1 === preg_match( self::ADDRESS_KEY, $key ) ) {
			return 'hidden';
		}
		return '';
	}

	public static function email( string $email ): string {
		$email = trim( $email );
		$at    = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return self::HIDDEN;
		}
		$domain = substr( $email, $at + 1 );
		$dot    = strrpos( $domain, '.' );
		$tld    = false === $dot ? '' : substr( $domain, $dot );
		return self::first_char( $email ) . '***@' . self::first_char( $domain ) . '***' . $tld;
	}

	private static function phone( string $phone ): string {
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		return strlen( $digits ) > 4 ? '***' . substr( $digits, -2 ) : self::HIDDEN;
	}

	private static function ip( string $ip ): string {
		$ip = trim( $ip );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$parts = explode( '.', $ip );
			return $parts[0] . '.' . $parts[1] . '.x.x';
		}
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$parts = explode( ':', $ip );
			return $parts[0] . ':' . $parts[1] . '::x';
		}
		return self::HIDDEN;
	}

	private static function initial( string $first ): string {
		return self::first_char( trim( $first ) ) . '.';
	}

	private static function name( string $name ): string {
		if ( false !== strpos( $name, '@' ) ) {
			return self::email( $name );
		}
		$words = preg_split( '/\s+/u', trim( $name ) );
		if ( ! is_array( $words ) || count( $words ) < 2 ) {
			return self::initial( $name );
		}
		$last = (string) array_pop( $words );
		return self::initial( (string) $words[0] ) . ' ' . $last;
	}

	private static function first_char( string $text ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 1 ) : substr( $text, 0, 1 );
	}

	/**
	 * Where each email address starts, how long it is and how it reads with a
	 * plain at sign and dots. They are looked for in a copy of the same length,
	 * so the positions hold. What a broken byte stood for can't be known, so a
	 * word with one and an at sign is taken whole, and reads as nothing. Null
	 * when the text can't be scanned.
	 *
	 * @return array<int,array{0:int,1:int,2:string}>|null
	 */
	private static function emails( string $text ): ?array {
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = preg_replace( self::BAD_BYTE, "\x7F", $text );
		}
		$copy = null === $text ? null : preg_replace_callback(
			self::AT,
			static function ( array $sign ): string {
				return str_pad( '@', strlen( $sign[0] ), 'x' );
			},
			$text
		);
		$copy = null === $copy ? null : preg_replace_callback(
			self::DOT,
			static function ( array $sign ): string {
				return str_repeat( '.', strlen( $sign[0] ) );
			},
			$copy
		);
		$out  = array();
		$copy = null === $copy ? null : preg_replace_callback(
			self::BROKEN_WORD,
			static function ( array $word ) use ( &$out ): string {
				$out[ $word[0][1] ] = array( $word[0][1], strlen( $word[0][0] ), '' );
				return str_repeat( ' ', strlen( $word[0][0] ) );
			},
			$copy,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
		if ( null === $copy || false === preg_match_all( self::EMAIL_TEXT, $copy, $found, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $found[0] as list( $match, $start ) ) {
			$length        = strlen( $match );
			$out[ $start ] = array( $start, $length, (string) preg_replace( array( self::AT, self::DOT ), array( '@', '.' ), substr( $text, $start, $length ) ) );
		}
		ksort( $out );
		return array_values( $out );
	}

	private static function text( string $text ): string {
		$emails = self::emails( $text );
		if ( null === $emails ) {
			return self::HIDDEN;
		}
		$masked = '';
		$from   = 0;
		foreach ( $emails as list( $start, $length, $email ) ) {
			$masked .= substr( $text, $from, $start - $from ) . self::email( $email );
			$from    = $start + $length;
		}
		$text = $masked . substr( $text, $from );
		$text = (string) preg_replace_callback(
			self::IPV4_TEXT,
			static function ( array $match ): string {
				return false !== filter_var( $match[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? self::ip( $match[0] ) : $match[0];
			},
			$text
		);
		return (string) preg_replace_callback(
			self::IPV6_TEXT,
			static function ( array $match ): string {
				return false !== filter_var( $match[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? self::ip( $match[0] ) : $match[0];
			},
			$text
		);
	}

	/**
	 * Turns the email values an agent passes back into real addresses, so it
	 * never has to hold the raw value: "customer:12" or "user:12" becomes that
	 * account's email, and a masked address becomes the one entry in $known
	 * it stands for.
	 *
	 * @param array<int,mixed>  $items
	 * @param array<int,string> $known
	 * @return array<int,string>|\WP_Error
	 */
	public static function resolve_emails( array $items, array $known ) {
		$out = array();
		foreach ( $items as $item ) {
			$item = trim( (string) $item );
			if ( 1 === preg_match( '/^(?:customer|user):(\d+)$/i', $item, $match ) ) {
				$user = get_userdata( (int) $match[1] );
				if ( ! $user instanceof \WP_User || '' === (string) $user->user_email ) {
					/* translators: %s: the reference that was passed */
					return Support::error( 'bad_email', sprintf( __( '%s is not a user with an email address.', 'site-switchboard' ), $item ) );
				}
				$out[] = (string) $user->user_email;
				continue;
			}
			if ( false !== strpos( $item, '***' ) ) {
				$matches = array_values(
					array_filter(
						$known,
						static function ( $email ) use ( $item ): bool {
							return strtolower( self::email( (string) $email ) ) === strtolower( $item );
						}
					)
				);
				if ( 1 !== count( $matches ) ) {
					/* translators: %s: the masked address that was passed */
					return Support::error( 'bad_email', sprintf( __( '%s does not match exactly one stored address. Pass customer:ID instead.', 'site-switchboard' ), $item ) );
				}
				$out[] = (string) $matches[0];
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}
}
