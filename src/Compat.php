<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard;

defined( 'ABSPATH' ) || exit;

final class Compat {

	/**
	 * Newer adapters, 0.6.1 among them, expose tool lookup by name and the list
	 * and call filters. Older copies, such as the one WooCommerce bundled up to
	 * 11.2, have none of them, so the request is handled at the REST layer
	 * instead.
	 */
	public static function is_modern(): bool {
		return class_exists( '\WP\MCP\Core\McpServer' ) && method_exists( '\WP\MCP\Core\McpServer', 'get_mcp_tool' );
	}

	/**
	 * @return \WP\MCP\Core\McpServer|null
	 */
	public static function server() {
		if ( ! class_exists( '\WP\MCP\Core\McpAdapter' ) ) {
			return null;
		}
		$adapter = \WP\MCP\Core\McpAdapter::instance();
		$server  = $adapter->get_server( Server::SERVER_ID );
		return $server instanceof \WP\MCP\Core\McpServer ? $server : null;
	}

	/**
	 * @param \WP\MCP\Core\McpServer $server
	 * @return object|null The adapter's tool object.
	 */
	public static function tool( $server, string $tool_name ) {
		if ( self::is_modern() ) {
			return $server->get_mcp_tool( $tool_name );
		}
		return method_exists( $server, 'get_tool' ) ? $server->get_tool( $tool_name ) : null;
	}

	/**
	 * Name of the ability behind a tool, or an empty string.
	 *
	 * @param object|null $tool
	 */
	public static function ability_of( $tool ): string {
		if ( ! is_object( $tool ) ) {
			return '';
		}
		if ( method_exists( $tool, 'get_adapter_meta' ) ) {
			$meta = $tool->get_adapter_meta();
			return isset( $meta['ability'] ) ? (string) $meta['ability'] : '';
		}
		if ( method_exists( $tool, 'get_observability_context' ) ) {
			$context = $tool->get_observability_context();
			return isset( $context['ability_name'] ) ? (string) $context['ability_name'] : '';
		}
		if ( method_exists( $tool, 'get_ability' ) ) {
			$ability = $tool->get_ability();
			return $ability instanceof \WP_Ability ? $ability->get_name() : '';
		}
		return '';
	}

	/**
	 * @return array{source:string,version:string,modern:bool,file:string}
	 */
	public static function info(): array {
		$file = '';
		if ( class_exists( '\WP\MCP\Core\McpAdapter' ) ) {
			$reflection = new \ReflectionClass( '\WP\MCP\Core\McpAdapter' );
			$file       = (string) $reflection->getFileName();
		}
		$root    = '' !== $file ? dirname( $file, 3 ) : '';
		$version = '';
		if ( '' !== $root ) {
			$composer = $root . '/composer.json';
			if ( is_readable( $composer ) ) {
				$data    = json_decode( (string) file_get_contents( $composer ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- local file.
				$version = is_array( $data ) && isset( $data['version'] ) ? (string) $data['version'] : '';
			}
			if ( '' === $version && is_readable( $root . '/mcp-adapter.php' ) ) {
				$head = (string) file_get_contents( $root . '/mcp-adapter.php', false, null, 0, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- local file.
				if ( 1 === preg_match( '/^\s*\*\s*Version:\s*(\S+)/mi', $head, $m ) ) {
					$version = $m[1];
				}
			}
		}

		return array(
			'source'  => self::source_of( $file ),
			'version' => $version,
			'modern'  => self::is_modern(),
			'file'    => $file,
		);
	}

	private static function source_of( string $file ): string {
		if ( '' === $file ) {
			return '';
		}
		$file = wp_normalize_path( $file );
		if ( 0 === strpos( $file, wp_normalize_path( SITE_SWITCHBOARD_DIR ) ) ) {
			return 'site-switchboard';
		}
		foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ) as $base ) {
			$base = trailingslashit( wp_normalize_path( $base ) );
			if ( 0 === strpos( $file, $base ) ) {
				return (string) strtok( substr( $file, strlen( $base ) ), '/' );
			}
		}
		return 'other';
	}
}
