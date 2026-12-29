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

	private const INLINE = array( 'a', 'abbr', 'b', 'br', 'code', 'em', 'i', 'small', 'span', 'strong', 'sub', 'sup', 'u' );

	/** Elements that would change what a form does or loads, some of which other plugins allow in posts. */
	private const NEVER = array( 'form', 'input', 'button', 'select', 'option', 'textarea', 'fieldset', 'legend', 'label', 'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'link', 'meta', 'base' );

	/** Elements that end a line or a word where they stand. */
	private const BREAKS = 'address|article|aside|blockquote|br|caption|d[dlt]|div|figcaption|figure|footer|h[1-6]|header|hr|img|li|main|nav|ol|p|pre|section|t[dhr]|table|tbody|tfoot|thead|ul';

	private const HTML_TAG = '~<([a-z/!?][^\s<>"\'/]*)(?:"[^"]*"|\'[^\']*\'|[^\'">])*+>~i';

	private const ATTRIBUTE = '~([^\s"\'<>/=]+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+)~';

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
	 * Text with the HTML a post may hold, or on one line only what fits in a label.
	 */
	public static function rich( string $text, string $old, string $what, bool $one_line ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		self::check( $text, $old, $what, ! $one_line );
		$allowed = array();
		foreach ( wp_kses_allowed_html( 'post' ) as $tag => $attributes ) {
			if ( ! in_array( $tag, self::NEVER, true ) && ( ! $one_line || in_array( $tag, self::INLINE, true ) ) ) {
				$allowed[ $tag ] = is_array( $attributes ) ? array_diff_key( $attributes, array_flip( preg_grep( '/^on/i', array_keys( $attributes ) ) ) ) : $attributes;
			}
		}
		foreach ( array( $text, self::decoded( $text ) ) as $read ) {
			if ( false !== strpos( $read, '<!--' ) || self::plainly( wp_kses( $read, $allowed ) ) !== self::plainly( $read ) ) {
				/* translators: %s: part of a form, such as "message" */
				self::refuse( 'unsafe_html', sprintf( __( 'The %s holds HTML that can\'t be used there, such as a script, an event handler, a form control or an unusual attribute. Use plain text or simple tags such as strong, em and a.', 'site-switchboard' ), $what ) );
			}
		}
		if ( self::plainly( force_balance_tags( $text ) ) !== self::plainly( $text ) ) {
			/* translators: %s: part of a form, such as "message" */
			self::refuse( 'unbalanced_html', sprintf( __( 'The HTML in the %s has a tag that is not closed or not opened.', 'site-switchboard' ), $what ) );
		}
		return trim( $text );
	}

	private static function check( string $text, string $old, string $what, bool $lines ): void {
		// 1 for a character that can't be there, false for text that is not valid UTF-8.
		if ( 0 !== preg_match( '/[' . self::HIDDEN . ( $lines ? '' : '\t\n' ) . ']/u', $text ) ) {
			/* translators: %s: part of a form, such as "subject" */
			self::refuse( 'bad_text', sprintf( __( 'The %s holds a line break or a character that doesn\'t show, which can\'t be used there.', 'site-switchboard' ), $what ) );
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
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || 1 !== preg_match( '/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*$/D', $parts['host'] ?? '' ) || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url || false !== strpbrk( rawurldecode( $url ), '{}[]' ) ) {
			self::refuse( 'bad_url', __( 'The url has to be a full web address that starts with https:// or http://, without a login, tags or spaces.', 'site-switchboard' ) );
		}
		return $url;
	}

	/**
	 * Every place where a form or mail tag stands in an attribute, or in one word
	 * with a web address or a second tag. What the tag stands for would be sent
	 * to that address when the text is opened, and a tag can hold an address too,
	 * such as the title of the form.
	 *
	 * @param string $mark The character that opens a tag.
	 * @return array<int,string> To compare with the places in another text.
	 */
	public static function tagged_places( string $text, string $mark ): array {
		$out = array();
		$end = '{' === $mark ? '}' : ']';
		foreach ( array_unique( array( $text, self::decoded( $text ), rawurldecode( self::decoded( $text ) ) ) ) as $read ) {
			$read = self::whole(
				preg_replace_callback(
					self::HTML_TAG,
					static function ( array $html ) use ( $mark, &$out ): string {
						$rest = self::whole(
							preg_replace_callback(
								self::ATTRIBUTE,
								static function ( array $attribute ) use ( $mark, &$out ): string {
									if ( false !== strpos( $attribute[2], $mark ) ) {
										$out[] = strtolower( $attribute[1] ) . '=' . trim( $attribute[2], '"\'' );
									}
									return '';
								},
								$html[0]
							)
						);
						if ( false !== strpos( $rest, $mark ) ) {
							$out[] = $html[0];
						}
						return self::space_for( $html[1] );
					},
					self::folded( self::with_plain_tags( $read, $mark ), '' )
				)
			);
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
	 * Every word of a text and its attributes that still looks like an address
	 * when the complete addresses of this site are taken out.
	 *
	 * @param string $mark The character that opens a tag.
	 * @return array<int,string>
	 */
	public static function outside_addresses( string $text, string $mark ): array {
		$out = array();
		// Some programs read an address across an inline tag or a character that doesn't show, others end it there.
		foreach ( array( '', ' ' ) as $gap ) {
			$parts   = array();
			$parts[] = self::whole(
				preg_replace_callback(
					self::HTML_TAG,
					static function ( array $html ) use ( $gap, &$out, &$parts ): string {
						$parts[] = self::whole(
							preg_replace_callback(
								self::ATTRIBUTE,
								static function ( array $attribute ) use ( &$out, &$parts ): string {
									// Browsers read an address without its line breaks and tabs.
									$value = self::whole( preg_replace( '/[\x00-\x1F]+/', '', trim( $attribute[2], '"\'' ) ) );
									if ( false !== strpos( $value, '@' ) ) {
										$out[] = $value;
									} else {
										$parts[] = $value;
									}
									return '';
								},
								$html[0]
							)
						);
						return '' === $gap ? self::space_for( $html[1] ) : $gap;
					},
					self::folded( self::with_plain_tags( self::decoded( $text ), $mark ), $gap )
				)
			);
			foreach ( $parts as $part ) {
				foreach ( explode( ' ', self::whole( preg_replace( '/[\s<>"\']+/', ' ', self::without_own_addresses( $part ) ) ) ) as $word ) {
					$word = trim( $word, '().,;:!?[]{}' );
					if ( self::has_address( $word ) ) {
						$out[] = $word;
					}
				}
			}
		}
		return array_values( array_unique( $out ) );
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
	 * What stands for an HTML tag in the text a reader sees: only some of them part two words.
	 */
	private static function space_for( string $element ): string {
		return 1 === preg_match( '~^/?(?:' . self::BREAKS . ')$~i', $element ) ? ' ' : '';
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

	/**
	 * Without the differences wp_kses() and force_balance_tags() make to HTML
	 * they leave alone, the order of an image's attributes among them.
	 */
	private static function plainly( string $html ): string {
		return self::whole(
			preg_replace_callback(
				self::HTML_TAG,
				static function ( array $tag ): string {
					preg_match_all( self::ATTRIBUTE, $tag[0], $attributes );
					sort( $attributes[0], SORT_STRING );
					return self::whole( preg_replace( array( self::ATTRIBUTE, '~\s+~' ), '', $tag[0] ) ) . implode( ' ', $attributes[0] );
				},
				self::whole( preg_replace( array( '~\s*/?>~', '~\'~', '~\s+~' ), array( '>', '"', ' ' ), trim( self::decoded( $html ) ) ) )
			)
		);
	}
}
