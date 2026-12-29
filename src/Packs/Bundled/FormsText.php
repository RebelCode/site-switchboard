<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Redact;

defined( 'ABSPATH' ) || exit;

/**
 * What an agent may write into a form. Everything here refuses, and changes
 * nothing it is given but line endings and the space around it.
 */
final class FormsText {

	/** What a text may hold, without attributes, besides links. */
	private const INLINE = 'strong|b|em|i|u';
	private const BLOCKS = 'p|br|ul|ol|li|h2|h3|h4|blockquote';

	/** Elements whose content is not read as HTML, so that an opening tag of the owner would change what is written behind it. */
	private const RAW = 'script|style|textarea|title|xmp|iframe|noembed|noframes|noscript|plaintext|svg|math|template';

	/** Comments, tags, and what only starts like one. */
	private const MARKUP = '~<!--.*?-->|<[a-z/!?](?:"[^"]*"|\'[^\']*\'|[^\'">])*+>|<[a-z/!?]~is';

	private const LINK = '~^<a\s+href=(["\'])((?:https?://|mailto:|tel:)[^\x00-\x20"\'<>\\\\{}\[\]\x7F-\xFF]+)\1\s*>$~iD';

	/** Characters that don't show or that turn the direction of the text round them. */
	private const HIDDEN = '\x00-\x08\x0B-\x1F\x7F\x{85}\x{2028}-\x{202E}\x{2066}-\x{2069}';

	/**
	 * @throws FormsRefused Always.
	 */
	public static function refuse( string $reason, string $message ): void {
		throw new FormsRefused( $reason, $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- becomes a WP_Error, never output.
	}

	/**
	 * One line without any HTML.
	 *
	 * @param string $old  What it replaces.
	 * @param string $what What it is, for the message.
	 */
	public static function plain( string $text, string $old, string $what ): string {
		self::check( $text, $old, $what, false );
		foreach ( array( $text, self::decoded( $text ) ) as $read ) {
			if ( 0 !== preg_match( '/<[a-z\/!?]/i', $read ) ) {
				/* translators: %s: part of a form, such as "title" */
				self::refuse( 'no_html', sprintf( __( 'The %s takes plain text only, without HTML.', 'site-switchboard' ), $what ) );
			}
		}
		return trim( $text );
	}

	/**
	 * Text with a few plain elements, or on one line only those that fit in a
	 * label. Any other stays only as the owner wrote it, byte for byte.
	 */
	public static function rich( string $text, string $old, string $what, bool $one_line ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		self::check( $text, $old, $what, ! $one_line );
		$names = self::INLINE . ( $one_line ? '|br' : '|' . self::BLOCKS );
		// Only what the agent was shown: anything else it can only have guessed.
		$shown = self::markup( self::decoded( Forms::safe_text( $old ) ) );
		foreach ( array( array( $text, $old ), array( self::decoded( $text ), self::decoded( $old ) ) ) as list( $read, $before ) ) {
			$before = self::markup( $before );
			foreach ( self::markup( $read ) as $element ) {
				$is_plain = 1 === preg_match( '~^</?(?:' . $names . ')\s*/?>$|^</a\s*>$~iD', $element ) || ( 1 === preg_match( self::LINK, $element, $link ) && false === strpbrk( rawurldecode( self::decoded( $link[2] ) ), '{}[]' ) );
				$is_owned = '>' === substr( $element, -1 ) && 1 !== preg_match( '~^</?(?:' . self::RAW . ')\b~i', $element ) && in_array( $element, $before, true ) && in_array( self::decoded( $element ), $shown, true );
				if ( ! $is_plain && ! $is_owned ) {
					/* translators: 1: part of a form, such as "message", 2: name of an HTML element, 3: list of HTML elements */
					self::refuse( 'unsafe_html', sprintf( __( 'The %1$s holds the HTML element "%2$s" in a way that can\'t be written here. It takes %3$s without attributes, and links with only an href that starts with http://, https://, mailto: or tel: and holds no tag. What the text already has can stay exactly as it is, and anything else can be added in the form editor.', 'site-switchboard' ), $what, trim( (string) strtok( $element, " \t\n>" ), '</' ), str_replace( '|', ', ', $names ) ) );
				}
			}
		}
		$plainly = static function ( string $html ): string {
			return strtolower( self::whole( preg_replace( array( '~\s*/?>~', '~\s+~' ), array( '>', ' ' ), self::decoded( $html ) ) ) );
		};
		if ( $plainly( force_balance_tags( $text ) ) !== $plainly( $text ) ) {
			/* translators: %s: part of a form, such as "message" */
			self::refuse( 'unbalanced_html', sprintf( __( 'The HTML in the %s has a tag that is not closed or not opened.', 'site-switchboard' ), $what ) );
		}
		// Where a mail program or a plain text version drops these tags, the words on both sides must not close up to one.
		return $one_line || $text === $old ? trim( $text ) : trim( self::whole( preg_replace( '~(?<=\S)(?=</?(?:' . self::BLOCKS . ')\b)~iu', ' ', $text ) ) );
	}

	private static function check( string $text, string $old, string $what, bool $lines ): void {
		// 1 for a character that can't be there, false for text that is not valid UTF-8.
		if ( 0 !== preg_match( '/[' . self::HIDDEN . ( $lines ? '' : '\t\n' ) . ']/u', $text ) ) {
			/* translators: %s: part of a form, such as "subject" */
			self::refuse( 'bad_text', sprintf( __( 'The %s holds a line break or a character that doesn\'t show, which can\'t be used there.', 'site-switchboard' ), $what ) );
		}
		// Browsers and mail programs read these without a semicolon too, and PHP doesn't.
		for ( $read = $text, $i = 0; $i < 4; ++$i, $read = html_entity_decode( $read, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) {
			if ( 0 !== preg_match( '/&(?:#|(?:lt|gt|quot|amp)(?!;))/i', $read ) ) {
				/* translators: %s: part of a form, such as "message" */
				self::refuse( 'character_code', sprintf( __( 'The %s holds a character written as a code that starts with &#, or one such as &lt without its semicolon. Type the character itself.', 'site-switchboard' ), $what ) );
			}
		}
		self::not_masked( $text, $old, $what );
	}

	/**
	 * Refuses what the agent only saw masked, which would overwrite the real value.
	 */
	public static function not_masked( string $text, string $old, string $what ): void {
		$masked = Redact::adds_masked( $text, $old );
		foreach ( array( '[redacted]', '[not shared]', __( '[file link not shared]', 'site-switchboard' ) ) as $note ) {
			$masked = $masked || ( false !== strpos( $text, $note ) && false === strpos( $old, $note ) );
		}
		if ( $masked ) {
			/* translators: %s: part of a form, such as "message" */
			self::refuse( 'masked_value', sprintf( __( 'The %s holds a value that was hidden or masked when you read it, so saving it would overwrite the real one. Leave it out, or ask the site owner for the real value.', 'site-switchboard' ), $what ) );
		}
	}

	/**
	 * Whether it is one bare address, that no mail program reads as two or as a name with an address.
	 */
	public static function is_address( string $text ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._+-]*@(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/D', $text ) && false !== is_email( $text );
	}

	public static function url( string $url ): string {
		self::not_masked( $url, '', 'url' );
		$parts = 1 === preg_match( '~^https?://[^\s\\\\"\'<>{}\[\]|^\x60\x00-\x20\x7F-\xFF]+$~Di', $url ) ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || 1 !== preg_match( '/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*$/D', $parts['host'] ?? '' ) || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url || false !== strpos( $url, '&#' ) || false !== strpbrk( rawurldecode( $url ), '{}[]' ) ) {
			self::refuse( 'bad_url', __( 'The url has to be a full web address that starts with https:// or http://, without a login, tags or spaces.', 'site-switchboard' ) );
		}
		return $url;
	}

	/**
	 * Every place where a form or mail tag stands in one word with a web address
	 * or a second tag. What the tag stands for would be sent to that address.
	 *
	 * @param string $mark The character that opens a tag.
	 * @return array<int,string> To compare with the places in another text.
	 */
	public static function tagged_places( string $text, string $mark ): array {
		$out = array();
		$end = '{' === $mark ? '}' : ']';
		foreach ( array_unique( array( $text, self::decoded( $text ), rawurldecode( self::decoded( $text ) ) ) ) as $read ) {
			$read = self::folded( self::with_plain_tags( $read, $mark ), '' );
			$read = self::without_markup( $read, '' ) . ' ' . self::without_markup( $read, '', '' );
			foreach ( explode( ' ', self::whole( preg_replace( '/[\s<>]+/', ' ', $read ) ) ) as $word ) {
				if ( false === strpos( $word, $mark ) ) {
					continue;
				}
				$bare = self::whole( preg_replace( '/' . preg_quote( $mark, '/' ) . '[0-9a-f]*[}\]]/', '', $word ) );
				if ( self::has_address( $bare ) || 0 !== preg_match( '/' . preg_quote( $end, '/' ) . '[\x21-\x7E]*' . preg_quote( $mark, '/' ) . '/', $word ) ) {
					$out[] = $word;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Every word of a text and its links that still looks like an address when
	 * the complete addresses of this site are taken out.
	 *
	 * @param string $mark The character that opens a tag.
	 * @return array<int,string>
	 */
	public static function outside_addresses( string $text, string $mark ): array {
		$out   = array();
		$text  = self::with_plain_tags( self::decoded( $text ), $mark );
		$links = implode( ' ', (array) preg_replace( self::LINK, '$2', preg_grep( self::LINK, self::markup( $text ) ) ) );
		// Some programs read an address across an inline tag or a character that doesn't show, others end it there.
		foreach ( array( '', ' ' ) as $gap ) {
			$read = self::without_own_addresses( self::without_markup( self::folded( $text, $gap ), $gap ) . ' ' . $links );
			foreach ( explode( ' ', self::whole( preg_replace( '/[\s<>"\']+/', ' ', $read ) ) ) as $word ) {
				$word = trim( $word, '().,;:!?[]{}' );
				if ( self::has_address( $word ) ) {
					$out[] = $word;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * @return array<int,string>
	 */
	private static function markup( string $text ): array {
		return false === preg_match_all( self::MARKUP, $text, $found ) ? array( self::whole( null ) ) : $found[0];
	}

	/**
	 * The text a reader sees.
	 *
	 * @param string $between What stands in the place of a block's tags.
	 */
	private static function without_markup( string $text, string $gap, string $between = ' ' ): string {
		return self::whole( preg_replace( self::MARKUP, $gap, self::whole( preg_replace( '~</?(?:' . self::BLOCKS . ')\s*/?>~i', $between, $text ) ) ) );
	}

	/**
	 * Without the complete addresses of this site: its exact host, with or
	 * without http or https, a port and a path of plain characters. An address
	 * that goes on with a login or holds another one stays.
	 */
	private static function without_own_addresses( string $text ): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$ends = '\s"\'()<>\[\],;|';
		if ( '' === $host ) {
			return $text;
		}
		return self::whole(
			preg_replace_callback(
				'~(?<![^' . $ends . '])(?:https?://)?(' . preg_quote( $host, '~' ) . '(?::\d{1,5})?(?![^\s/?#]*@)(?:[/?#][\w.\~%&+=:/?#-]*|(?=[.:!]*(?:[' . $ends . ']|$))))~i',
				static function ( array $found ): string {
					return false === strpos( rawurldecode( $found[1] ), '//' ) ? ' ' : $found[0];
				},
				$text
			)
		);
	}

	/**
	 * Whether a text holds "//", a scheme, "www." or something shaped like a host name.
	 */
	private static function has_address( string $text ): bool {
		$schemes = implode( '|', array_map( 'preg_quote', array_merge( wp_allowed_protocols(), array( 'data', 'javascript' ) ) ) );
		return 0 !== preg_match( '~//|www\.|\b(?:' . $schemes . '):|[\p{L}\p{M}\p{N}\p{S}-]\.[\p{L}\p{M}]{2,}|\d{1,3}(?:\.\d{1,3}){3}~iu', $text );
	}

	/**
	 * What a pattern made of a text. PHP gives null when it gave up on it, and a text that can't be checked is refused.
	 */
	public static function whole( ?string $text ): string {
		if ( null === $text ) {
			self::refuse( 'text_too_long', __( 'One of the texts is too long or too complex to check. Give a shorter one.', 'site-switchboard' ) );
		}
		return (string) $text;
	}

	/**
	 * The text as browsers read an address in it: full-width characters and
	 * backslashes as plain ones, and what doesn't show replaced.
	 */
	private static function folded( string $text, string $gap ): string {
		$plain = array(
			"\u{A0}" => ' ',
			'\\'     => '/',
		);
		foreach ( str_split( '/:@%?#&=-_abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' ) as $character ) {
			$plain[ html_entity_decode( '&#' . ( ord( $character ) + 0xFEE0 ) . ';', ENT_QUOTES, 'UTF-8' ) ] = $character;
		}
		// Decoding %XX can leave bytes that are no text, which these patterns do not take.
		$text = self::whole( preg_replace( '/\p{Cf}+/u', $gap, strtr( wp_scrub_utf8( $text ), $plain ) ) );
		// Elsewhere these end a sentence, in Japanese and Chinese.
		return self::whole( preg_replace( '/(?<=[a-z0-9])[\x{3002}\x{FF0E}\x{FF61}](?=[a-z0-9])/iu', '.', $text ) );
	}

	/**
	 * With each tag as one word, as a tag can hold spaces, quotes and brackets that are no part of the HTML.
	 */
	private static function with_plain_tags( string $text, string $mark ): string {
		$end = '{' === $mark ? '}' : ']';
		return self::whole(
			preg_replace_callback(
				'/' . preg_quote( $mark, '/' ) . '([^' . preg_quote( $mark . $end, '/' ) . ']*)' . preg_quote( $end, '/' ) . '/',
				static function ( array $tag ) use ( $mark, $end ): string {
					return $mark . bin2hex( $tag[1] ) . $end;
				},
				$text
			)
		);
	}

	/**
	 * The text with its entities read, as often as something might read them.
	 */
	public static function decoded( string $text ): string {
		for ( $i = 0; $i < 3 && false !== strpos( $text, '&' ); ++$i ) {
			$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $text;
	}
}
