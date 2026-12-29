<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Digest;

use RebelCode\SiteSwitchboard\Admin\Screens\Screens;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	/**
	 * @param array<string,mixed> $report
	 */
	public static function subject( array $report, string $site ): string {
		$parts = array();
		if ( $report['change_total'] > 0 ) {
			/* translators: %d: number of changes */
			$parts[] = sprintf( _n( '%d change', '%d changes', $report['change_total'], 'site-switchboard' ), $report['change_total'] );
		}
		if ( $report['approvals']['total'] > 0 ) {
			/* translators: %d: number of approvals */
			$parts[] = sprintf( _n( '%d waiting for approval', '%d waiting for approval', $report['approvals']['total'], 'site-switchboard' ), $report['approvals']['total'] );
		}
		if ( $report['refused']['total'] > 0 ) {
			/* translators: %d: number of refused calls */
			$parts[] = sprintf( _n( '%d call refused', '%d calls refused', $report['refused']['total'], 'site-switchboard' ), $report['refused']['total'] );
		}
		if ( ! $parts ) {
			$parts[] = $report['empty'] ? __( 'no activity', 'site-switchboard' ) : __( 'connections changed', 'site-switchboard' );
		}
		/* translators: 1: site name, 2: summary such as "14 changes, 2 waiting for approval" */
		return sprintf( __( 'Agent activity on %1$s: %2$s', 'site-switchboard' ), $site, implode( ', ', $parts ) );
	}

	/**
	 * @param array<string,mixed> $report
	 */
	public static function html( array $report, string $site ): string {
		$activity  = Screens::url( 'activity' );
		$approvals = Screens::url( 'approvals' );
		$settings  = Screens::url( 'settings' );
		$connect   = Screens::url( 'connections' );

		$body = '';
		if ( $report['empty'] ) {
			$body .= self::paragraph( __( 'Nothing happened in this period: no changes, no refused calls and nothing waiting for approval.', 'site-switchboard' ) );
		}

		if ( $report['change_total'] > 0 ) {
			$body .= self::heading(
				/* translators: %d: number of changes */
				sprintf( _n( '%d change made by agents', '%d changes made by agents', $report['change_total'], 'site-switchboard' ), $report['change_total'] )
			);
			foreach ( $report['groups'] as $group ) {
				$body .= '<p style="margin:16px 0 4px;font-size:15px;font-weight:600;color:#1d2327;">' . esc_html( $group['label'] ) . ' <span style="font-weight:400;color:#646970;">' . esc_html( self::type_counts( $group['types'] ) ) . '</span></p>';
				$body .= '<ul style="margin:0;padding:0 0 0 18px;word-break:break-word;overflow-wrap:anywhere;color:#3c434a;font-size:14px;line-height:1.6;">';
				foreach ( $group['recent'] as $item ) {
					$body .= '<li><a href="' . esc_url( $activity ) . '" style="color:#2271b1;text-decoration:none;">' . esc_html( $item['title'] ) . '</a>' . ( $item['undone'] ? ' <span style="color:#646970;">(' . esc_html__( 'undone', 'site-switchboard' ) . ')</span>' : '' ) . ' <span style="color:#8c8f94;">' . esc_html( self::when( (int) $item['at'] ) ) . '</span></li>';
				}
				$body .= '</ul>';
				if ( $group['total'] > count( $group['recent'] ) ) {
					/* translators: %d: number of further changes */
					$body .= '<p style="margin:4px 0 0;font-size:13px;color:#646970;">' . esc_html( sprintf( __( 'and %d more', 'site-switchboard' ), $group['total'] - count( $group['recent'] ) ) ) . '</p>';
				}
			}
			$body .= self::button( $activity, __( 'See all activity', 'site-switchboard' ) );
		}

		if ( $report['approvals']['total'] > 0 ) {
			$body .= self::heading(
				/* translators: %d: number of approvals */
				sprintf( _n( '%d waiting for your approval', '%d waiting for your approval', $report['approvals']['total'], 'site-switchboard' ), $report['approvals']['total'] )
			);
			$body .= '<ul style="margin:0;padding:0 0 0 18px;word-break:break-word;overflow-wrap:anywhere;color:#3c434a;font-size:14px;line-height:1.6;">';
			foreach ( $report['approvals']['items'] as $item ) {
				$body .= '<li><a href="' . esc_url( $approvals ) . '" style="color:#2271b1;text-decoration:none;">' . esc_html( $item['title'] ) . '</a> <span style="color:#646970;">' . esc_html( $item['who'] ) . '</span> <span style="color:#8c8f94;">' . esc_html( self::when( (int) $item['at'] ) ) . '</span></li>';
			}
			$body .= '</ul>';
			$body .= self::button( $approvals, __( 'Review approvals', 'site-switchboard' ) );
		}

		if ( $report['refused']['total'] > 0 ) {
			$body .= self::heading(
				/* translators: %d: number of refused calls */
				sprintf( _n( '%d call refused', '%d calls refused', $report['refused']['total'], 'site-switchboard' ), $report['refused']['total'] )
			);
			$body .= '<ul style="margin:0;padding:0 0 0 18px;word-break:break-word;overflow-wrap:anywhere;color:#3c434a;font-size:14px;line-height:1.6;">';
			foreach ( $report['refused']['reasons'] as $reason ) {
				$body .= '<li>' . esc_html( $reason['label'] ) . ': ' . (int) $reason['count'] . '</li>';
			}
			$body .= '</ul>';
			if ( $report['refused']['tools'] ) {
				$body .= self::paragraph( self::tool_counts( $report['refused']['tools'] ), 'margin-top:8px;color:#646970;' );
			}
		}

		$added   = $report['connections']['added'];
		$revoked = $report['connections']['revoked'];
		if ( $added || $revoked || $report['connections']['app_passwords'] > 0 ) {
			$body .= self::heading( __( 'Connections', 'site-switchboard' ) );
			$body .= '<ul style="margin:0;padding:0 0 0 18px;word-break:break-word;overflow-wrap:anywhere;color:#3c434a;font-size:14px;line-height:1.6;">';
			foreach ( $added as $item ) {
				/* translators: %s: connection name */
				$body .= '<li>' . esc_html( sprintf( __( 'Added: %s', 'site-switchboard' ), $item['name'] ) ) . ' <span style="color:#8c8f94;">' . esc_html( self::when( (int) $item['at'] ) ) . '</span></li>';
			}
			if ( $report['connections']['app_passwords'] > 0 ) {
				/* translators: %d: number of Application Passwords */
				$body .= '<li>' . esc_html( sprintf( _n( 'Added: %d Application Password', 'Added: %d Application Passwords', $report['connections']['app_passwords'], 'site-switchboard' ), $report['connections']['app_passwords'] ) ) . '</li>';
			}
			foreach ( $revoked as $item ) {
				/* translators: %s: connection name */
				$body .= '<li>' . esc_html( sprintf( __( 'Revoked: %s', 'site-switchboard' ), $item['name'] ) ) . ( '' !== $item['reason'] ? ' <span style="color:#646970;">(' . esc_html( $item['reason'] ) . ')</span>' : '' ) . ' <span style="color:#8c8f94;">' . esc_html( self::when( (int) $item['at'] ) ) . '</span></li>';
			}
			$body .= '</ul>';
			$body .= self::button( $connect, __( 'Manage connections', 'site-switchboard' ) );
		}

		if ( $report['not_undoable']['total'] > 0 ) {
			$body .= self::heading( __( 'Changes from other plugins', 'site-switchboard' ) );
			$body .= self::paragraph( __( 'These came from other plugins\' tools. They\'re recorded in Activity with their input and result.', 'site-switchboard' ) );
			$body .= '<ul style="margin:0;padding:0 0 0 18px;word-break:break-word;overflow-wrap:anywhere;color:#3c434a;font-size:14px;line-height:1.6;">';
			foreach ( $report['not_undoable']['items'] as $item ) {
				$body .= '<li>' . esc_html( $item['label'] ) . ': ' . (int) $item['count'] . '</li>';
			}
			$body .= '</ul>';
		}

		$range = self::range( $report );
		$foot  = sprintf(
			/* translators: %s: link to the settings screen */
			esc_html__( 'You get this email once a week from Site Switchboard. Change when it arrives, or turn it off, in %s.', 'site-switchboard' ),
			'<a href="' . esc_url( $settings ) . '" style="color:#646970;">' . esc_html__( 'Settings', 'site-switchboard' ) . '</a>'
		);

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( self::subject( $report, $site ) ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f0f0f1;">'
			. '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;background:#f0f0f1;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;table-layout:fixed;background:#ffffff;border:1px solid #dcdcde;border-radius:6px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
			. '<tr><td style="padding:28px 28px 8px;">'
			. '<p style="margin:0 0 4px;font-size:13px;color:#646970;">' . esc_html( $site ) . '</p>'
			. '<h1 style="margin:0;font-size:22px;line-height:1.3;color:#1d2327;">' . esc_html__( 'What your AI agents did this week', 'site-switchboard' ) . '</h1>'
			. '<p style="margin:6px 0 0;font-size:13px;color:#646970;">' . esc_html( $range ) . '</p>'
			. '</td></tr>'
			. '<tr><td style="padding:8px 28px 24px;">' . $body . '</td></tr>'
			. '<tr><td style="padding:16px 28px 24px;border-top:1px solid #dcdcde;word-break:break-word;overflow-wrap:anywhere;font-size:12px;line-height:1.5;color:#646970;">' . $foot . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/**
	 * @param array<string,mixed> $report
	 */
	public static function text( array $report, string $site ): string {
		$lines   = array();
		$lines[] = self::subject( $report, $site );
		$lines[] = self::range( $report );
		$lines[] = '';

		if ( $report['empty'] ) {
			$lines[] = __( 'Nothing happened in this period: no changes, no refused calls and nothing waiting for approval.', 'site-switchboard' );
			$lines[] = '';
		}

		if ( $report['change_total'] > 0 ) {
			/* translators: %d: number of changes */
			$lines[] = strtoupper( sprintf( _n( '%d change made by agents', '%d changes made by agents', $report['change_total'], 'site-switchboard' ), $report['change_total'] ) );
			foreach ( $report['groups'] as $group ) {
				$lines[] = '';
				$lines[] = $group['label'] . ' (' . self::type_counts( $group['types'] ) . ')';
				foreach ( $group['recent'] as $item ) {
					$lines[] = '- ' . $item['title'] . ( $item['undone'] ? ' (' . __( 'undone', 'site-switchboard' ) . ')' : '' ) . ', ' . self::when( (int) $item['at'] );
				}
				if ( $group['total'] > count( $group['recent'] ) ) {
					/* translators: %d: number of further changes */
					$lines[] = '  ' . sprintf( __( 'and %d more', 'site-switchboard' ), $group['total'] - count( $group['recent'] ) );
				}
			}
			$lines[] = '';
			$lines[] = __( 'See all activity:', 'site-switchboard' ) . ' ' . Screens::url( 'activity' );
			$lines[] = '';
		}

		if ( $report['approvals']['total'] > 0 ) {
			/* translators: %d: number of approvals */
			$lines[] = strtoupper( sprintf( _n( '%d waiting for your approval', '%d waiting for your approval', $report['approvals']['total'], 'site-switchboard' ), $report['approvals']['total'] ) );
			foreach ( $report['approvals']['items'] as $item ) {
				$lines[] = '- ' . $item['title'] . ' (' . $item['who'] . '), ' . self::when( (int) $item['at'] );
			}
			$lines[] = __( 'Review approvals:', 'site-switchboard' ) . ' ' . Screens::url( 'approvals' );
			$lines[] = '';
		}

		if ( $report['refused']['total'] > 0 ) {
			/* translators: %d: number of refused calls */
			$lines[] = strtoupper( sprintf( _n( '%d call refused', '%d calls refused', $report['refused']['total'], 'site-switchboard' ), $report['refused']['total'] ) );
			foreach ( $report['refused']['reasons'] as $reason ) {
				$lines[] = '- ' . $reason['label'] . ': ' . $reason['count'];
			}
			if ( $report['refused']['tools'] ) {
				$lines[] = self::tool_counts( $report['refused']['tools'] );
			}
			$lines[] = '';
		}

		$conn = $report['connections'];
		if ( $conn['added'] || $conn['revoked'] || $conn['app_passwords'] > 0 ) {
			$lines[] = strtoupper( __( 'Connections', 'site-switchboard' ) );
			foreach ( $conn['added'] as $item ) {
				/* translators: %s: connection name */
				$lines[] = '- ' . sprintf( __( 'Added: %s', 'site-switchboard' ), $item['name'] ) . ', ' . self::when( (int) $item['at'] );
			}
			if ( $conn['app_passwords'] > 0 ) {
				/* translators: %d: number of Application Passwords */
				$lines[] = '- ' . sprintf( _n( 'Added: %d Application Password', 'Added: %d Application Passwords', $conn['app_passwords'], 'site-switchboard' ), $conn['app_passwords'] );
			}
			foreach ( $conn['revoked'] as $item ) {
				/* translators: %s: connection name */
				$lines[] = '- ' . sprintf( __( 'Revoked: %s', 'site-switchboard' ), $item['name'] ) . ( '' !== $item['reason'] ? ' (' . $item['reason'] . ')' : '' ) . ', ' . self::when( (int) $item['at'] );
			}
			$lines[] = __( 'Manage connections:', 'site-switchboard' ) . ' ' . Screens::url( 'connections' );
			$lines[] = '';
		}

		if ( $report['not_undoable']['total'] > 0 ) {
			$lines[] = strtoupper( __( 'Changes from other plugins', 'site-switchboard' ) );
			$lines[] = __( 'These came from other plugins\' tools. They\'re recorded in Activity with their input and result.', 'site-switchboard' );
			foreach ( $report['not_undoable']['items'] as $item ) {
				$lines[] = '- ' . $item['label'] . ': ' . $item['count'];
			}
			$lines[] = '';
		}

		$lines[] = '--';
		/* translators: %s: URL of the settings screen */
		$lines[] = sprintf( __( 'You get this email once a week from Site Switchboard. Change when it arrives, or turn it off, at %s', 'site-switchboard' ), Screens::url( 'settings' ) );

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * @param array<string,int> $types
	 */
	private static function type_counts( array $types ): string {
		$parts = array();
		foreach ( $types as $type => $count ) {
			$parts[] = $count . ' ' . self::type_label( (string) $type, (int) $count );
		}
		return implode( ', ', $parts );
	}

	private static function type_label( string $type, int $count ): string {
		switch ( $type ) {
			case 'post':
				return _n( 'post', 'posts', $count, 'site-switchboard' );
			case 'option':
				return _n( 'setting', 'settings', $count, 'site-switchboard' );
			case 'term':
				return _n( 'term', 'terms', $count, 'site-switchboard' );
			case 'menu_item':
				return _n( 'menu item', 'menu items', $count, 'site-switchboard' );
			case 'attachment':
				return _n( 'media file', 'media files', $count, 'site-switchboard' );
			case 'acf':
				return _n( 'custom field group', 'custom field groups', $count, 'site-switchboard' );
			case 'yoast_redirect':
				return _n( 'redirect', 'redirects', $count, 'site-switchboard' );
			case 'woo_product':
				return _n( 'product', 'products', $count, 'site-switchboard' );
			case 'woo_order':
				return _n( 'order', 'orders', $count, 'site-switchboard' );
			case 'woo_coupon':
				return _n( 'coupon', 'coupons', $count, 'site-switchboard' );
			case 'woo_refund':
				return _n( 'refund', 'refunds', $count, 'site-switchboard' );
			case 'woo_bulk':
			case 'form_entries':
				return _n( 'bulk update', 'bulk updates', $count, 'site-switchboard' );
			case 'elementor_page':
				return _n( 'Elementor page', 'Elementor pages', $count, 'site-switchboard' );
			case 'elementor_kit':
				return _n( 'Elementor site style', 'Elementor site styles', $count, 'site-switchboard' );
			case 'gravity_form':
			case 'cf7_form':
			case 'wpforms_form':
				return _n( 'form', 'forms', $count, 'site-switchboard' );
			case 'gravity_entry':
			case 'wpforms_entry':
				return _n( 'form entry', 'form entries', $count, 'site-switchboard' );
			case 'bridged':
				return __( 'other plugins\' tools', 'site-switchboard' );
		}
		return str_replace( '_', ' ', $type );
	}

	/**
	 * @param array<int,array{tool:string,count:int}> $tools
	 */
	private static function tool_counts( array $tools ): string {
		$parts = array();
		foreach ( $tools as $tool ) {
			$parts[] = $tool['tool'] . ' (' . $tool['count'] . ')';
		}
		/* translators: %s: list of tool names with counts */
		return sprintf( __( 'Most refused: %s', 'site-switchboard' ), implode( ', ', $parts ) );
	}

	private static function when( int $timestamp ): string {
		return $timestamp > 0 ? wp_date( 'j M, H:i', $timestamp ) : '';
	}

	/**
	 * @param array<string,mixed> $report
	 */
	private static function range( array $report ): string {
		/* translators: 1: start date, 2: end date */
		return sprintf( __( '%1$s to %2$s', 'site-switchboard' ), wp_date( 'j M Y', (int) $report['since'] ), wp_date( 'j M Y', (int) $report['until'] ) );
	}

	private static function heading( string $text ): string {
		return '<h2 style="margin:28px 0 4px;padding-top:4px;font-size:16px;line-height:1.4;color:#1d2327;">' . esc_html( $text ) . '</h2>';
	}

	private static function paragraph( string $text, string $style = '' ): string {
		return '<p style="margin:8px 0;word-break:break-word;overflow-wrap:anywhere;font-size:14px;line-height:1.6;color:#3c434a;' . esc_attr( $style ) . '">' . esc_html( $text ) . '</p>';
	}

	private static function button( string $url, string $label ): string {
		return '<p style="margin:14px 0 0;"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:8px 16px;background:#2271b1;color:#ffffff;font-size:14px;text-decoration:none;border-radius:4px;">' . esc_html( $label ) . '</a></p>';
	}
}
