<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Screens;

use RebelCode\SiteSwitchboard\Abilities\Catalog;
use RebelCode\SiteSwitchboard\Packs\Pack;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;
use RebelCode\SiteSwitchboard\ToolGate\Notice;

defined( 'ABSPATH' ) || exit;

final class ToolsScreen {

	public static function render(): void {
		$candidates = Server::candidate_tools();
		$set_aside  = Gate::evaluate( $candidates )['quarantined'];
		$held       = Gate::held();
		$budget     = Gate::exposed_budget();
		$rows       = Catalog::describe( array_values( array_diff( $candidates, array_keys( $set_aside ) ) ) );
		$disabled  = (array) Settings::get( 'disabled_abilities' );
		$read_only = (bool) Settings::get( 'read_only_mode' );

		Screens::header( __( 'Tools', 'site-switchboard' ) );
		echo '<p class="description">' . esc_html__( 'The tools AI agents can use on this site. Turn off any you do not want offered.', 'site-switchboard' ) . '</p>';

		Notice::render_stale();

		if ( $budget['over'] ) {
			$heavy = implode( ', ', array_map( static fn( $row ) => $row['name'], $budget['heaviest'] ) );
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: estimated tokens, 2: budget, 3: tool names */
					__( 'The tool list is about %1$s tokens, over the %2$s budget, which leaves less room for the conversation. Turn off tools you do not need. Largest: %3$s.', 'site-switchboard' ),
					number_format_i18n( $budget['tokens'] ),
					number_format_i18n( $budget['budget'] ),
					$heavy
				)
			) . '</p></div>';
		}

		if ( $set_aside ) {
			self::render_set_aside( $set_aside );
		}

		echo '<div class="site-switchboard-panel"><div>';
		echo '<strong>' . esc_html__( 'Read-only mode', 'site-switchboard' ) . '</strong>';
		echo '<p class="description">' . esc_html__( 'Turns off every tool that changes something. Agents can still read. Your per-tool choices below are kept.', 'site-switchboard' ) . '</p></div>';
		Screens::form_open( Actions::READ_ONLY, 'site-switchboard-inline' );
		echo '<input type="hidden" name="read_only" value="' . ( $read_only ? '0' : '1' ) . '">';
		echo '<button type="submit" class="button ' . ( $read_only ? '' : 'button-primary' ) . '">' . esc_html( $read_only ? __( 'Turn off read-only mode', 'site-switchboard' ) : __( 'Turn on read-only mode', 'site-switchboard' ) ) . '</button></form></div>';

		if ( ! $rows && ! $set_aside ) {
			echo '<div class="site-switchboard-empty"><p>' . esc_html__( 'No tools are registered.', 'site-switchboard' ) . '</p></div>';
			Screens::footer();
			return;
		}

		if ( ! $rows ) {
			Screens::footer();
			return;
		}

		$groups = array();
		foreach ( $rows as $row ) {
			$pack = '' !== $row['pack'] ? Packs::get( $row['pack'] ) : null;
			$key  = $pack ? 'pack:' . $pack->id : 'category:' . $row['category_label'];

			$groups[ $key ]['label']   = $pack ? $pack->label : $row['category_label'];
			$groups[ $key ]['pack']    = $pack;
			$groups[ $key ]['tools'][] = $row;
		}
		foreach ( Packs::all() as $pack ) {
			if ( Packs::STATE_ACTIVE !== Packs::status( $pack )['state'] ) {
				$groups[ 'pack:' . $pack->id ] = array(
					'label' => $pack->label,
					'pack'  => $pack,
					'tools' => array(),
				);
			}
		}
		uasort(
			$groups,
			static function ( $a, $b ) {
				return strcasecmp( $a['label'], $b['label'] );
			}
		);

		Screens::form_open( Actions::SAVE_TOOLS );
		foreach ( $groups as $group ) {
			$tools = $group['tools'];
			echo '<h2 class="site-switchboard-group">' . esc_html( (string) $group['label'] ) . '</h2>';
			if ( $group['pack'] instanceof Pack ) {
				self::render_pack_status( $group['pack'] );
			}
			if ( ! $tools ) {
				continue;
			}
			echo '<ul class="site-switchboard-tools">';
			foreach ( $tools as $tool ) {
				$is_held = in_array( $tool['name'], $held, true );
				$locked  = $read_only && ! $tool['readonly'];
				$enabled = ! $is_held && ! $locked && ! in_array( $tool['name'], $disabled, true );
				$id      = 'site-switchboard-tool-' . sanitize_html_class( str_replace( '/', '-', $tool['name'] ) );
				echo '<li class="site-switchboard-tool' . ( $tool['destructive'] ? ' is-destructive' : '' ) . '">';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="enabled[]" value="' . esc_attr( $tool['name'] ) . '"' . checked( $enabled, true, false ) . disabled( $locked, true, false ) . '>';
				echo '<label for="' . esc_attr( $id ) . '"><span class="site-switchboard-tool-name">' . esc_html( '' !== $tool['label'] ? $tool['label'] : $tool['name'] ) . '</span>';
				echo '<code>' . wp_kses_post( Screens::breakable( $tool['name'] ) ) . '</code>';
				if ( '' !== $tool['description'] ) {
					echo '<span class="site-switchboard-muted site-switchboard-tool-desc">' . esc_html( Screens::shorten( $tool['description'], 160 ) ) . '</span>';
				}
				echo '</label><span class="site-switchboard-tool-tags">';
				if ( $tool['no_undo'] ) {
					echo '<span class="site-switchboard-badge site-switchboard-badge-destructive">' . esc_html__( 'No undo', 'site-switchboard' ) . '</span>';
				}
				if ( $tool['readonly'] ) {
					echo '<span class="site-switchboard-badge site-switchboard-badge-read">' . esc_html__( 'Read-only', 'site-switchboard' ) . '</span>';
				} elseif ( $tool['destructive'] ) {
					echo '<span class="site-switchboard-badge site-switchboard-badge-destructive">' . esc_html__( 'Destructive', 'site-switchboard' ) . '</span>';
				} else {
					echo '<span class="site-switchboard-badge site-switchboard-badge-write">' . esc_html__( 'Changes content', 'site-switchboard' ) . '</span>';
				}
				if ( $is_held ) {
					echo '<span class="site-switchboard-badge site-switchboard-badge-held">' . esc_html__( 'New: tick to enable', 'site-switchboard' ) . '</span>';
				}
				if ( ! $tool['ours'] && '' === $tool['pack'] ) {
					/* translators: %s: plugin namespace */
					echo '<span class="site-switchboard-badge site-switchboard-badge-muted">' . esc_html( sprintf( __( 'From %s', 'site-switchboard' ), $tool['source'] ) ) . '</span>';
				}
				echo '</span></li>';
			}
			echo '</ul>';
		}
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save tools', 'site-switchboard' ) . '</button></p></form>';
		Screens::footer();
	}

	private static function render_pack_status( Pack $pack ): void {
		$status = Packs::status( $pack );
		$labels = array(
			Packs::STATE_ACTIVE   => __( 'active', 'site-switchboard' ),
			Packs::STATE_INACTIVE => __( 'installed, not active', 'site-switchboard' ),
			Packs::STATE_MISSING  => __( 'not installed', 'site-switchboard' ),
		);
		$parts  = array();
		if ( '' !== $pack->version ) {
			/* translators: %s: pack version */
			$parts[] = sprintf( __( 'Pack version %s', 'site-switchboard' ), $pack->version );
		}
		if ( '' !== $status['name'] ) {
			/* translators: 1: plugin name, 2: its state, such as active or not installed */
			$parts[] = sprintf( __( 'Needs %1$s: %2$s', 'site-switchboard' ), $status['name'], $labels[ $status['state'] ] ?? $status['state'] );
		}
		if ( $pack->description ) {
			array_unshift( $parts, $pack->description );
		}
		if ( $parts ) {
			echo '<p class="description">' . esc_html( implode( ' | ', $parts ) ) . '</p>';
		}
	}

	/**
	 * @param array<string,string> $set_aside
	 */
	private static function render_set_aside( array $set_aside ): void {
		echo '<div class="site-switchboard-set-aside"><h2 class="site-switchboard-group">' . esc_html__( 'Set aside', 'site-switchboard' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These tools have an invalid schema and are not offered to AI agents. Every other tool is unaffected. The plugin that registers each one needs to fix it.', 'site-switchboard' ) . '</p>';
		echo '<ul class="site-switchboard-tools">';
		foreach ( $set_aside as $name => $reason ) {
			echo '<li class="site-switchboard-tool is-set-aside"><span class="site-switchboard-tool-text"><code>' . wp_kses_post( Screens::breakable( $name ) ) . '</code>';
			echo '<span class="site-switchboard-muted site-switchboard-tool-desc">' . esc_html( $reason ) . '</span></span>';
			echo '<span class="site-switchboard-tool-tags"><span class="site-switchboard-badge site-switchboard-badge-destructive">' . esc_html__( 'Set aside', 'site-switchboard' ) . '</span></span></li>';
		}
		echo '</ul></div>';
	}
}
