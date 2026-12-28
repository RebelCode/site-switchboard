<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Packs\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's notes about the site, sent to every connected agent. The text
 * steers later agents, so only the settings screen and an approved tool call
 * write it, and nothing from the site's content flows into it.
 */
final class SiteGuide {

	public const OPTION     = 'site_switchboard_site_guide';
	public const TYPE       = 'site_guide';
	public const GET        = 'site-switchboard/get-site-guide';
	public const UPDATE     = 'site-switchboard/update-site-guide';
	public const URI        = 'site-switchboard://site-guide';
	public const SECTIONS   = array( 'guide', 'change_notes' );
	public const MAX_LENGTH = 20000;
	public const EXCERPT    = 2000;

	private const KIND = 'site-guide';

	/** A control character, which mark() writes out, so neither text can hold it. */
	private const SPLIT = "\n\x1E\n";

	// Format, control and private-use characters, line separators and the blank fillers that draw nothing.
	private const INVISIBLE = '/(?<=\p{So})[\x{FE0E}\x{FE0F}](*SKIP)(*FAIL)|[^\P{Cc}\n\r\t]|[\p{Cf}\p{Co}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2065}\x{2800}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{FFF0}-\x{FFF8}\x{E0000}-\x{E0FFF}]/u';

	public static function boot(): void {
		add_filter( 'site_switchboard_server_tools', array( __CLASS__, 'advertised' ) );
	}

	/**
	 * @return array{enabled:bool,limited_roles:bool,guide:string,change_notes:string}
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled'       => ! empty( $stored['enabled'] ),
			'limited_roles' => ! empty( $stored['limited_roles'] ),
			'guide'         => (string) ( $stored['guide'] ?? '' ),
			'change_notes'  => (string) ( $stored['change_notes'] ?? '' ),
		);
	}

	/**
	 * @param array<string,mixed> $values
	 */
	public static function save( array $values ): void {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	public static function normalize( string $text ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $text ) );
	}

	/**
	 * Why a text can't be saved, or null when it can.
	 */
	public static function problem( string $text ): ?\WP_Error {
		if ( 1 !== preg_match( '//u', $text ) ) {
			return Support::error( 'site_guide_encoding', __( 'The text is not valid UTF-8, so it was not saved.', 'site-switchboard' ) );
		}
		$length = mb_strlen( $text, 'UTF-8' );
		if ( $length > self::MAX_LENGTH ) {
			return Support::error(
				'site_guide_too_long',
				sprintf(
					/* translators: 1: length of the text, 2: the most allowed */
					__( 'The text is %1$s characters long and the limit is %2$s, so it was not saved.', 'site-switchboard' ),
					number_format_i18n( $length ),
					number_format_i18n( self::MAX_LENGTH )
				)
			);
		}
		if ( ! Redact::holds_secret( $text ) ) {
			return null;
		}
		foreach ( explode( "\n", $text ) as $index => $line ) {
			if ( Redact::holds_secret( $line ) ) {
				return Support::error(
					'site_guide_secret',
					/* translators: %d: line number */
					sprintf( __( 'Line %d looks like it holds a password, key or token, so the text was not saved. Remove it and say where the secret is kept.', 'site-switchboard' ), $index + 1 )
				);
			}
		}
		return Support::error( 'site_guide_secret', __( 'The text looks like it holds a password, key or token, so it was not saved. Remove it and say where the secret is kept.', 'site-switchboard' ) );
	}

	/**
	 * @return array<string,int> Code point such as "U+200B" => times it appears.
	 */
	public static function invisible( string $text ): array {
		if ( ! preg_match_all( self::INVISIBLE, $text, $found ) ) {
			return array();
		}
		$counts = array();
		foreach ( $found[0] as $char ) {
			$name            = self::code_point( $char );
			$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * @param array<string,int> $counts
	 */
	public static function invisible_summary( array $counts ): string {
		$parts = array();
		foreach ( $counts as $name => $times ) {
			$parts[] = $times > 1 ? $name . ' x' . $times : $name;
		}
		return implode( ', ', $parts );
	}

	/**
	 * The text with every invisible character written out, for a person to see.
	 */
	public static function mark( string $text ): string {
		return (string) preg_replace_callback(
			self::INVISIBLE,
			static function ( array $found ): string {
				return '[' . self::code_point( $found[0] ) . ']';
			},
			$text
		);
	}

	/**
	 * Decoded by hand, so it works without the mbstring extension.
	 */
	private static function code_point( string $char ): string {
		$bytes = array_values( (array) unpack( 'C*', $char ) );
		$count = count( $bytes );
		$code  = $count > 1 ? $bytes[0] & ( 0xFF >> ( $count + 1 ) ) : $bytes[0];
		for ( $i = 1; $i < $count; $i++ ) {
			$code = ( $code << 6 ) | ( $bytes[ $i ] & 0x3F );
		}
		return sprintf( 'U+%04X', $code );
	}

	public static function label( string $section ): string {
		return 'change_notes' === $section ? __( 'Change notes', 'site-switchboard' ) : __( 'Site guide', 'site-switchboard' );
	}

	private static function has_text(): bool {
		$all = self::all();
		return '' !== $all['guide'] || '' !== $all['change_notes'];
	}

	/**
	 * A role ceiling below administrator lacks manage_options, so it reads the
	 * guide only when the owner allows it.
	 */
	public static function can_read(): bool {
		return current_user_can( 'manage_options' ) || ( self::all()['limited_roles'] && current_user_can( 'edit_posts' ) );
	}

	public static function can_write(): bool {
		return current_user_can( 'manage_options' );
	}

	private static function off_error(): \WP_Error {
		return Support::error( 'site_guide_off', __( 'The site guide is turned off on this site. The site owner can turn it on under Site Switchboard, Site guide.', 'site-switchboard' ), 403 );
	}

	/**
	 * Keeps the tools out of the list while there is nothing to serve.
	 *
	 * @param mixed $names
	 * @return mixed
	 */
	public static function advertised( $names ) {
		if ( ! is_array( $names ) ) {
			return $names;
		}
		$hidden = array();
		if ( ! self::all()['enabled'] ) {
			$hidden = array( self::GET, self::UPDATE );
		} elseif ( ! self::has_text() ) {
			$hidden = array( self::GET );
		}
		return array_values( array_diff( $names, $hidden ) );
	}

	private static function delivered(): bool {
		return self::all()['enabled'] && self::has_text() && self::can_read() && Support::offered( 'get-site-guide' );
	}

	/**
	 * The start of the guide, for the server instructions. Empty when this
	 * connection gets none.
	 */
	public static function instructions(): string {
		if ( ! self::delivered() ) {
			return '';
		}
		$text = self::document();
		if ( mb_strlen( $text, 'UTF-8' ) > self::EXCERPT ) {
			$text = mb_substr( $text, 0, self::EXCERPT, 'UTF-8' ) . "\n" . __( '(Cut here. Call get-site-guide for the rest.)', 'site-switchboard' );
		}
		return "\n\n" . __( 'Site guide from the site owner. Follow it.', 'site-switchboard' ) . "\n" . $text;
	}

	private static function document(): string {
		$all   = self::all();
		$parts = array();
		if ( '' !== $all['guide'] ) {
			$parts[] = $all['guide'];
		}
		if ( '' !== $all['change_notes'] ) {
			$parts[] = self::label( 'change_notes' ) . ":\n" . $all['change_notes'];
		}
		return (string) Redact::personal( implode( "\n\n", $parts ), array(), true );
	}

	/**
	 * Reading the resource runs get-site-guide, so the call limit, the activity
	 * log, the profile and a turned-off tool apply to it as they do to the tool.
	 *
	 * @return string|\WP_Error
	 */
	private static function read_resource() {
		$ability = wp_has_ability( self::GET ) ? wp_get_ability( self::GET ) : null;
		if ( null === $ability ) {
			return self::off_error();
		}
		try {
			$result = $ability->execute( array() );
		} catch ( GuardException $e ) {
			return $e->to_wp_error();
		}
		return is_wp_error( $result ) ? $result : self::document();
	}

	/**
	 * @return array<int,object> The guide as an MCP resource, when this connection may read it.
	 */
	public static function resources(): array {
		if ( ! self::delivered() || ! method_exists( '\\WP\\MCP\\Domain\\Resources\\McpResource', 'fromArray' ) ) {
			return array();
		}
		$resource = \WP\MCP\Domain\Resources\McpResource::fromArray(
			array(
				'uri'         => self::URI,
				'name'        => 'site-guide',
				'title'       => __( 'Site guide', 'site-switchboard' ),
				'description' => __( 'How this site is built, the rules to follow and what changed, written by the site owner.', 'site-switchboard' ),
				'mimeType'    => 'text/markdown',
				'handler'     => static function () {
					return self::read_resource();
				},
				'permission'  => static function (): bool {
					return self::delivered();
				},
			)
		);
		return is_wp_error( $resource ) ? array() : array( $resource );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		return array(
			'api_version' => 1,
			'label'       => __( 'Site guide', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'The notes about this site that connected agents read first.', 'site-switchboard' ),
			'restore'     => array(
				self::TYPE => array(
					'restore'  => array( __CLASS__, 'restore' ),
					'snapshot' => array( __CLASS__, 'snapshot' ),
				),
			),
			'abilities'   => array(
				'get-site-guide'    => array(
					'label'       => __( 'Get site guide', 'site-switchboard' ),
					'description' => __( 'The full notes the site owner wrote for agents: how the site is built, the rules to follow, and what changed and why. Read it before changing anything. Each part comes with its version.', 'site-switchboard' ),
					'category'    => Registry::CATEGORY_SITE,
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( __CLASS__, 'can_read' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-site-guide' => array(
					'label'          => __( 'Update site guide', 'site-switchboard' ),
					'description'    => __( 'Replace or append to the site guide or the change notes, which every later agent reads. It always waits for the site owner\'s approval, is recorded, and the owner can undo it. Plain Markdown, never passwords, keys or tokens.', 'site-switchboard' ),
					'category'       => Registry::CATEGORY_SITE,
					'input'          => array(
						'section' => array(
							'type'        => 'string',
							'enum'        => self::SECTIONS,
							'description' => __( 'guide: how the site is built and its rules. change_notes: what changed and why.', 'site-switchboard' ),
						),
						'mode'    => array(
							'type' => 'string',
							'enum' => array( 'replace', 'append' ),
						),
						'text'    => array( 'type' => 'string' ),
					),
					'required'       => array( 'section', 'mode', 'text' ),
					'write'          => array( __CLASS__, 'plan' ),
					'permission'     => array( __CLASS__, 'can_write' ),
					'risk'           => 'write',
					'object_type'    => self::TYPE,
					'versioned'      => true,
					'always_approve' => true,
					'preview'        => array( __CLASS__, 'preview' ),
					'state_version'  => array( __CLASS__, 'state' ),
				),
			),
		);
	}

	/**
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get() {
		$all = self::all();
		if ( ! $all['enabled'] ) {
			return self::off_error();
		}
		$out = array();
		foreach ( self::SECTIONS as $section ) {
			$out[ $section ] = array(
				'text'    => (string) Redact::personal( $all[ $section ], array(), true ),
				'version' => Write::hash( $all[ $section ] ),
			);
		}
		$out['max_length'] = self::MAX_LENGTH;
		return $out;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{section:string,before:string,after:string}
	 */
	private static function change( array $input ): array {
		$section = in_array( $input['section'] ?? '', self::SECTIONS, true ) ? (string) $input['section'] : 'guide';
		$before  = self::all()[ $section ];
		$text    = self::normalize( (string) ( $input['text'] ?? '' ) );
		if ( 'append' === ( $input['mode'] ?? '' ) ) {
			$text = '' === $text ? $before : ltrim( $before . "\n\n" . $text );
		}
		return array(
			'section' => $section,
			'before'  => $before,
			'after'   => $text,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( array $input ) {
		if ( ! self::all()['enabled'] ) {
			return self::off_error();
		}
		$change  = self::change( $input );
		$section = $change['section'];
		if ( $change['after'] === $change['before'] ) {
			return Support::error( 'no_change', __( 'The text would be exactly what it is now, so nothing was changed.', 'site-switchboard' ) );
		}
		$problem = self::problem( $change['after'] );
		if ( $problem ) {
			return $problem;
		}
		if ( Redact::adds_masked( $change['after'], $change['before'] ) ) {
			return Redact::masked_write_error();
		}
		$version = static function () use ( $section ) {
			return Write::hash( self::all()[ $section ] );
		};
		return array(
			'id'       => $section,
			'snapshot' => static function () use ( $section ) {
				return self::snapshot( $section );
			},
			'version'  => $version,
			'current'  => static function () use ( $section ) {
				return self::get()[ $section ];
			},
			'mutate'   => static function () use ( $section, $change ) {
				self::save( array( $section => $change['after'] ) );
				return array(
					'section' => $section,
					'length'  => mb_strlen( $change['after'], 'UTF-8' ),
				);
			},
		);
	}

	/**
	 * The before and after texts of a stored approval preview, or null when it
	 * is not one of this tool's.
	 *
	 * @param array<string,mixed> $preview
	 * @return array{0:string,1:string}|null
	 */
	public static function preview_texts( array $preview ): ?array {
		if ( self::KIND !== ( $preview['kind'] ?? '' ) ) {
			return null;
		}
		$texts = explode( self::SPLIT, (string) ( $preview['code'] ?? '' ) );
		return 2 === count( $texts ) ? array( $texts[0], $texts[1] ) : null;
	}

	/**
	 * Both texts go in the code block, which stays on the approval screen and
	 * is not sent back to the agent.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public static function preview( array $input ): array {
		$change = self::change( $input );
		$facts  = array(
			array( __( 'Part', 'site-switchboard' ), self::label( $change['section'] ) ),
			array( __( 'How', 'site-switchboard' ), 'append' === ( $input['mode'] ?? '' ) ? __( 'Adds to the end', 'site-switchboard' ) : __( 'Replaces the whole text', 'site-switchboard' ) ),
			array(
				__( 'Length', 'site-switchboard' ),
				/* translators: 1: characters before, 2: characters after */
				sprintf( __( '%1$s characters now, %2$s after', 'site-switchboard' ), number_format_i18n( mb_strlen( $change['before'], 'UTF-8' ) ), number_format_i18n( mb_strlen( $change['after'], 'UTF-8' ) ) ),
			),
		);
		$hidden = self::invisible( $change['after'] );
		if ( $hidden ) {
			array_unshift( $facts, array( __( 'Hidden characters', 'site-switchboard' ), self::invisible_summary( $hidden ) ) );
		}
		return array(
			'kind'  => self::KIND,
			'title' => __( 'Change what every connected agent is told about this site', 'site-switchboard' ),
			'facts' => $facts,
			'code'  => self::mark( $change['before'] ) . self::SPLIT . self::mark( $change['after'] ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function state( array $input ): string {
		return Write::hash( self::change( $input )['before'] );
	}

	/**
	 * @return array{text:string}
	 */
	public static function snapshot( string $section ): array {
		return array( 'text' => (string) ( self::all()[ $section ] ?? '' ) );
	}

	/**
	 * @param mixed $before
	 */
	public static function restore( string $section, $before ): bool {
		if ( ! in_array( $section, self::SECTIONS, true ) || ! is_array( $before ) || ! isset( $before['text'] ) ) {
			return false;
		}
		self::save( array( $section => (string) $before['text'] ) );
		return true;
	}

	/**
	 * Whether an approval request for this tool can be shown as written: its
	 * texts passed the secret check, which lets ordinary prose such as "the
	 * basic layout" through where masking by shape would blank it.
	 *
	 * @param mixed $input
	 * @param mixed $preview
	 */
	public static function shows_in_full( string $ability, $input, $preview ): bool {
		return self::UPDATE === $ability
			&& is_array( $input ) && ! Redact::holds_secret( (string) ( $input['text'] ?? '' ) )
			&& is_array( $preview ) && ! Redact::holds_secret( (string) ( $preview['code'] ?? '' ) );
	}
}
