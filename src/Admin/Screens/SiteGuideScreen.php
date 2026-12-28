<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\Inventory;
use RebelCode\SiteSwitchboard\Abilities\Seo;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Admin\Menu;

defined( 'ABSPATH' ) || exit;

final class SiteGuideScreen {

	public const PAGE   = 'site-guide';
	public const ACTION = 'site_switchboard_save_site_guide';

	/** @var array{values:array<string,mixed>,errors:array<string,string>,versions:array<string,string>,drafted:bool}|null What was submitted and not saved, kept for this request only. */
	private static ?array $unsaved = null;

	public static function boot(): void {
		add_action( 'site_switchboard_admin_page_' . Screens::slug( self::PAGE ), array( __CLASS__, 'render' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Handled on the screen itself so a refused text can be shown again
	 * without ever being written anywhere.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- verified in submit().
		if ( ! isset( $_POST['action'] ) || self::ACTION !== sanitize_key( wp_unslash( $_POST['action'] ) ) ) {
			return;
		}
		if ( self::submit() ) {
			wp_safe_redirect( Screens::url( self::PAGE, array( 'site_switchboard_notice' => 'guide_saved' ) ) );
			exit;
		}
	}

	/**
	 * @return bool Whether the submitted settings were saved.
	 */
	public static function submit(): bool {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'site-switchboard' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		$values = array(
			'enabled'       => ! empty( $_POST['enabled'] ),
			'limited_roles' => ! empty( $_POST['limited_roles'] ),
		);
		foreach ( SiteGuide::SECTIONS as $section ) {
			// Markdown is kept as typed: stripping tags would change it. It is escaped wherever it is shown.
			$values[ $section ] = SiteGuide::normalize( isset( $_POST[ $section ] ) && is_string( $_POST[ $section ] ) ? wp_unslash( $_POST[ $section ] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		$stored   = SiteGuide::all();
		$errors   = array();
		$versions = array();
		foreach ( SiteGuide::SECTIONS as $section ) {
			$versions[ $section ] = Write::hash( $stored[ $section ] );
			if ( $values[ $section ] === $stored[ $section ] ) {
				continue;
			}
			$seen = isset( $_POST[ 'version_' . $section ] ) ? sanitize_key( wp_unslash( $_POST[ 'version_' . $section ] ) ) : '';
			if ( $versions[ $section ] !== $seen ) {
				// The form keeps the old version, so saving again cannot overwrite the newer text.
				$versions[ $section ] = $seen;
				$errors[ $section ]   = __( 'This changed after you opened the page, so nothing was saved. Copy your text, reload the page and add it again.', 'site-switchboard' );
			}
		}

		$drafted = isset( $_POST['draft'] );
		if ( $drafted ) {
			$values['guide'] = ltrim( $values['guide'] . "\n\n" . self::draft() );
		} else {
			foreach ( SiteGuide::SECTIONS as $section ) {
				$problem = $values[ $section ] === $stored[ $section ] ? null : SiteGuide::problem( $values[ $section ] );
				if ( $problem ) {
					$errors[ $section ] = $problem->get_error_message();
				}
			}
		}
		if ( $drafted || $errors ) {
			self::$unsaved = compact( 'values', 'errors', 'versions', 'drafted' );
			return false;
		}
		SiteGuide::save( $values );
		Screens::log( 'site_guide_saved' );
		return true;
	}

	public static function reset(): void {
		self::$unsaved = null;
	}

	public static function render(): void {
		$stored = SiteGuide::all();
		$values = self::$unsaved ? self::$unsaved['values'] : $stored;
		$errors = self::$unsaved ? self::$unsaved['errors'] : array();

		Screens::header( SiteGuide::label( 'guide' ) );
		foreach ( $errors as $section => $message ) {
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html( SiteGuide::label( $section ) ) . ':</strong> ' . esc_html( $message ) . '</p></div>';
		}
		if ( self::$unsaved && self::$unsaved['drafted'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Draft added to the site guide. It is not saved yet.', 'site-switchboard' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( Screens::url( self::PAGE ) ) . '" class="site-switchboard-guide">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<div class="site-switchboard-panel site-switchboard-guide-switches">';
		self::checkbox( 'enabled', __( 'Send the site guide to connected agents', 'site-switchboard' ), (bool) $values['enabled'] );
		self::checkbox( 'limited_roles', __( 'Also let connections limited to a role below administrator read it', 'site-switchboard' ), (bool) $values['limited_roles'] );
		echo '</div>';

		$placeholders = array(
			'guide'        => __( 'How the site is built, and the rules to follow.', 'site-switchboard' ),
			'change_notes' => __( 'What changed, and why.', 'site-switchboard' ),
		);
		foreach ( SiteGuide::SECTIONS as $section ) {
			$id     = 'site-switchboard-' . str_replace( '_', '-', $section );
			$text   = (string) $values[ $section ];
			$length = mb_strlen( $text, 'UTF-8' );
			echo '<div class="site-switchboard-guide-field' . ( isset( $errors[ $section ] ) ? ' has-error' : '' ) . '">';
			echo '<h2><label for="' . esc_attr( $id ) . '">' . esc_html( SiteGuide::label( $section ) ) . '</label></h2>';
			echo '<input type="hidden" name="version_' . esc_attr( $section ) . '" value="' . esc_attr( self::$unsaved ? self::$unsaved['versions'][ $section ] : Write::hash( $stored[ $section ] ) ) . '">';
			// The leading newline is dropped by the HTML parser, so a text that starts with one keeps it.
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $section ) . '" rows="' . ( 'guide' === $section ? 18 : 8 ) . '" class="large-text code" placeholder="' . esc_attr( $placeholders[ $section ] ) . '">' . "\n" . esc_textarea( $text ) . '</textarea>';
			printf(
				'<p class="site-switchboard-guide-count%1$s" data-site-switchboard-count="%2$s" data-max="%3$d"><span>%4$s</span> / %5$s</p>',
				$length > SiteGuide::MAX_LENGTH ? ' is-over' : '',
				esc_attr( $id ),
				(int) SiteGuide::MAX_LENGTH,
				esc_html( number_format_i18n( $length ) ),
				esc_html(
					/* translators: %s: the most characters allowed */
					sprintf( __( '%s characters', 'site-switchboard' ), number_format_i18n( SiteGuide::MAX_LENGTH ) )
				)
			);
			$hidden = SiteGuide::invisible( $text );
			if ( $hidden ) {
				echo '<div class="site-switchboard-hidden" role="alert"><p><strong>' . esc_html__( 'Contains characters you can\'t see:', 'site-switchboard' ) . '</strong> ' . esc_html( SiteGuide::invisible_summary( $hidden ) ) . '</p></div>';
			}
			echo '</div>';
		}

		echo '<p class="submit site-switchboard-guide-actions">';
		echo '<button type="submit" name="save" value="1" class="button button-primary">' . esc_html__( 'Save', 'site-switchboard' ) . '</button> ';
		echo '<button type="submit" name="draft" value="1" class="button">' . esc_html__( 'Draft from this site', 'site-switchboard' ) . '</button>';
		echo '</p></form>';
		Screens::footer();
	}

	private static function checkbox( string $name, string $label, bool $checked ): void {
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> <span>' . esc_html( $label ) . '</span></label>';
	}

	/**
	 * Facts about the setup, never anything from posts or pages.
	 */
	public static function draft(): string {
		$theme = wp_get_theme();
		$lines = array(
			'## ' . __( 'How the site is built', 'site-switchboard' ),
			'',
			/* translators: %s: theme name */
			'- ' . sprintf( __( 'Theme: %s', 'site-switchboard' ), self::flat( (string) $theme->get( 'Name' ) ) )
				/* translators: %s: parent theme name */
				. ( $theme->parent() ? ' (' . sprintf( __( 'child of %s', 'site-switchboard' ), self::flat( (string) $theme->parent()->get( 'Name' ) ) ) . ')' : '' ),
		);

		$plugins = Inventory::list_plugins(
			array(
				'status' => 'active',
				'limit'  => 100,
			)
		);
		$names   = array_map( array( __CLASS__, 'flat' ), array_column( $plugins['items'], 'name' ) );
		/* translators: %s: comma separated plugin names */
		$lines[] = '- ' . sprintf( __( 'Active plugins: %s', 'site-switchboard' ), $names ? implode( ', ', $names ) : __( 'none', 'site-switchboard' ) );

		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$types[] = self::flat( (string) $type->labels->name ) . ' (' . $type->name . ')';
		}
		/* translators: %s: comma separated post types */
		$lines[] = '- ' . sprintf( __( 'Content types: %s', 'site-switchboard' ), implode( ', ', $types ) );

		$menus     = array();
		$locations = get_registered_nav_menus();
		$assigned  = get_nav_menu_locations();
		foreach ( wp_get_nav_menus() as $menu ) {
			$places  = array_intersect_key( $locations, array_flip( array_keys( $assigned, $menu->term_id, true ) ) );
			$menus[] = self::flat( $menu->name ) . ( $places ? ' (' . implode( ', ', array_map( array( __CLASS__, 'flat' ), $places ) ) . ')' : '' );
		}
		/* translators: %s: comma separated menu names */
		$lines[] = '- ' . sprintf( __( 'Menus: %s', 'site-switchboard' ), $menus ? implode( ', ', $menus ) : __( 'none', 'site-switchboard' ) );

		$seo    = array(
			'yoast'     => 'Yoast SEO',
			'rank-math' => 'Rank Math',
			'seopress'  => 'SEOPress',
			'aioseo'    => 'All in One SEO',
		);
		$plugin = Seo::plugin();
		/* translators: %s: SEO plugin name */
		$lines[] = '- ' . sprintf( __( 'SEO plugin: %s', 'site-switchboard' ), $seo[ $plugin ] ?? __( 'none', 'site-switchboard' ) );

		$lines[] = '';
		$lines[] = '## ' . __( 'Rules to follow', 'site-switchboard' );
		$lines[] = '';
		$lines[] = '- ';
		return SiteGuide::normalize( implode( "\n", $lines ) );
	}

	private static function flat( string $name ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', wp_specialchars_decode( wp_strip_all_tags( $name ), ENT_QUOTES ) ) );
	}
}
