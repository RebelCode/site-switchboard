<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration\Sources;

use RebelCode\SiteSwitchboard\Migration\Importer;
use RebelCode\SiteSwitchboard\Migration\Sources\Shared\LegacySource;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Enable Abilities for MCP's ability list (`ewpa_enabled_abilities`,
 * the abilities that are on) and its `<prefix>ewpa_activity_log` table,
 * never writing to either.
 */
final class EnableAbilitiesForMcp extends LegacySource {

	public const ID = 'enable-abilities-for-mcp';

	private const ENABLED_OPTION  = 'ewpa_enabled_abilities';
	private const DENIED_OPTION   = 'ewpa_thirdparty_disabled';
	private const CLIENTS_OPTION  = 'ewpa_oauth_clients';
	private const API_KEY_OPTION  = 'ewpa_api_key';

	/** Spanish names the plugin renamed in 1.9. */
	private const LEGACY = array(
		'ewpa/obtener-posts'        => 'ewpa/get-posts',
		'ewpa/obtener-post'         => 'ewpa/get-post',
		'ewpa/obtener-categorias'   => 'ewpa/get-categories',
		'ewpa/obtener-tags'         => 'ewpa/get-tags',
		'ewpa/obtener-paginas'      => 'ewpa/get-pages',
		'ewpa/obtener-comentarios'  => 'ewpa/get-comments',
		'ewpa/obtener-medios'       => 'ewpa/get-media',
		'ewpa/obtener-usuarios'     => 'ewpa/get-users',
		'ewpa/crear-post'           => 'ewpa/create-post',
		'ewpa/actualizar-post'      => 'ewpa/update-post',
		'ewpa/eliminar-post'        => 'ewpa/delete-post',
		'ewpa/crear-categoria'      => 'ewpa/create-category',
		'ewpa/crear-tag'            => 'ewpa/create-tag',
		'ewpa/crear-pagina'         => 'ewpa/create-page',
		'ewpa/moderar-comentario'   => 'ewpa/moderate-comment',
		'ewpa/responder-comentario' => 'ewpa/reply-comment',
		'ewpa/subir-imagen'         => 'ewpa/upload-image',
		'ewpa/obtener-rankmath'     => 'ewpa/get-rankmath',
		'ewpa/actualizar-rankmath'  => 'ewpa/update-rankmath',
		'ewpa/buscar-reemplazar'    => 'ewpa/search-replace',
		'ewpa/estadisticas-sitio'   => 'ewpa/site-stats',
	);

	/** @var array<string,array{ability:string,group:?string,provisional:bool}>|null */
	private static ?array $map_cache = null;

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Enable Abilities for MCP';
	}

	public static function tool_map(): array {
		/**
		 * Filters the Enable Abilities for MCP tool to ability map, for abilities added after
		 * this plugin shipped.
		 *
		 * @param array<string,array{ability:string,group:?string,provisional:bool}> $map
		 */
		return (array) apply_filters( 'site_switchboard_migration_enable_abilities_tool_map', self::load_map( __DIR__ . '/../data/enable-abilities-tools.php', self::$map_cache ) );
	}

	protected function plugin_dir(): string {
		return 'enable-abilities-for-mcp/';
	}

	protected function option_markers(): array {
		return array( self::ENABLED_OPTION, 'ewpa_db_version' );
	}

	protected function table_markers(): array {
		return array( 'ewpa_activity_log' );
	}

	protected function normalize_tool( string $name ): string {
		$name = strtolower( trim( $name ) );
		return self::LEGACY[ $name ] ?? $name;
	}

	/**
	 * @return array<int,string>|null Ability names that are on, or null when the list was never saved.
	 */
	private function enabled(): ?array {
		$stored = $this->option( self::ENABLED_OPTION );
		return is_array( $stored ) ? $this->tool_list( $stored ) : null;
	}

	protected function plan_settings(): array {
		$state = $this->start_settings();
		return $this->finish_settings( $state );
	}

	protected function tool_states( array $map ): array {
		$enabled = $this->enabled();
		$states  = array();
		foreach ( array_keys( $map ) as $tool ) {
			$states[ $tool ] = null !== $enabled && ! in_array( $tool, $enabled, true );
		}
		return $states;
	}

	protected function extra_disable(): array {
		$denied = array();
		foreach ( self::string_list( $this->option( self::DENIED_OPTION ) ) as $name ) {
			if ( preg_match( '#^[a-z0-9_-]+/[a-z0-9_/-]+$#', $name ) && 0 !== strpos( $name, 'site-switchboard/' ) ) {
				$denied[] = $name;
			}
		}
		return $denied;
	}

	protected function tool_notes(): array {
		if ( null === $this->enabled() ) {
			return array( __( 'Enable Abilities for MCP has no saved ability list, so it ran on its defaults and there is nothing to switch off here.', 'site-switchboard' ) );
		}
		return array( __( 'Abilities that Enable Abilities for MCP had switched off are switched off here when they have an equivalent. Abilities from other plugins that it blocked stay blocked.', 'site-switchboard' ) );
	}

	protected function history_notes(): array {
		return array(
			__( 'Imported entries keep their original time and show as imported. Enable Abilities for MCP logged only which ability ran, who ran it and whether it worked, so there are no arguments to copy.', 'site-switchboard' ),
		);
	}

	protected function streams(): array {
		return array(
			array(
				'kind'        => 'audit',
				'table'       => $this->table( 'ewpa_activity_log' ),
				'columns'     => 'id, user_id, ability, status, created_at',
				'where'       => '1=1',
				'time'        => 'created_at',
				'local_time'  => true,
				'tool_column' => 'ability',
				'map'         => array( $this, 'map_call' ),
			),
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function map_call( array $row ): array {
		$tool = $this->normalize_tool( (string) $row['ability'] );
		$data = array(
			'tool'      => $tool,
			'status'    => sanitize_key( (string) $row['status'] ),
			'source'    => self::ID,
			'source_id' => (int) $row['id'],
		);
		$ability = $this->ability_for( $tool );
		if ( '' !== $ability ) {
			$data['ability'] = $ability;
		}
		return array(
			'session_id' => Importer::session_id( self::ID, 'a' . $row['id'] ),
			'source'     => self::ID,
			'user_id'    => (int) $row['user_id'],
			'data'       => $data,
			'created_at' => get_gmt_from_date( (string) $row['created_at'] ),
		);
	}

	protected function reconnect_clients(): array {
		$clients = $this->option( self::CLIENTS_OPTION );
		if ( ! is_array( $clients ) ) {
			return array();
		}
		$names = array();
		foreach ( $clients as $client ) {
			if ( is_array( $client ) && isset( $client['client_name'] ) ) {
				$names[] = $client['client_name'];
			}
		}
		return array_slice( $this->clean_names( $names ), 0, 50 );
	}

	protected function reconnect_keys(): array {
		return $this->option( self::API_KEY_OPTION ) ? array( __( 'API key', 'site-switchboard' ) ) : array();
	}
}
