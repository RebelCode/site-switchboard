<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Admin\Connect;

defined( 'ABSPATH' ) || exit;

/**
 * Setup steps per client. Each entry cites the vendor page it was taken from.
 * BASIC_PLACEHOLDER is replaced in the browser once an Application Password exists.
 */
final class Clients {

	public const BASIC_PLACEHOLDER = 'BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD';

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function all( string $url ): array {
		$basic = 'Basic ' . self::BASIC_PLACEHOLDER;

		$json = static function ( array $data ): string {
			return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		};

		// https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp
		$claude_connector_steps = array(
			__( 'Open Customize, then Connectors (claude.ai/customize/connectors).', 'site-switchboard' ),
			__( 'Click "+ Add", then "Add custom connector".', 'site-switchboard' ),
			__( 'Enter a name and the endpoint URL above, then click "Continue".', 'site-switchboard' ),
			__( 'Under Authentication choose "Sign in now". Claude sends you to this site to approve the connection.', 'site-switchboard' ),
			__( 'Click "Add". To use it in a chat, click "+" at the lower left of the chat, then "Connectors", and switch it on.', 'site-switchboard' ),
		);

		return array(
			array(
				'id'       => 'claude-ai',
				'label'    => 'Claude.ai',
				'steps'    => $claude_connector_steps,
				'notes'    => array(
					__( 'On Team and Enterprise plans an Owner adds it under Organization settings, then Connectors: Add, hover Custom, choose Web.', 'site-switchboard' ),
				),
				'snippet'  => '',
				'basic'    => '',
				'source'   => 'https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp',
			),
			array(
				'id'       => 'claude-desktop',
				'label'    => 'Claude Desktop',
				'steps'    => $claude_connector_steps,
				'notes'    => array(
					__( 'Claude Desktop uses the same connectors as Claude.ai, tied to your account. claude_desktop_config.json is for local servers only; do not add this URL there.', 'site-switchboard' ),
				),
				'snippet'  => '',
				'basic'    => '',
				'source'   => 'https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp',
			),
			array(
				'id'       => 'claude-code',
				'label'    => 'Claude Code',
				'steps'    => array(
					__( 'Run the command below in your terminal.', 'site-switchboard' ),
					__( 'Start Claude Code, run /mcp and follow the browser sign-in. Tokens are stored and refreshed for you.', 'site-switchboard' ),
				),
				'notes'    => array(
					__( 'With an Application Password, add the header instead. Claude Code then uses that header and does not fall back to OAuth.', 'site-switchboard' ),
				),
				'snippet'  => 'claude mcp add --transport http site-switchboard ' . $url,
				'basic'    => 'claude mcp add --transport http site-switchboard ' . $url . ' --header "Authorization: ' . $basic . '"',
				'source'   => 'https://code.claude.com/docs/en/mcp',
			),
			array(
				'id'       => 'chatgpt',
				'label'    => 'ChatGPT',
				'steps'    => array(
					__( 'Open chatgpt.com/plugins, click the plus button and choose "Add custom MCP server".', 'site-switchboard' ),
					__( 'Enter a name and description. Under Connection choose the public endpoint and paste the endpoint URL above.', 'site-switchboard' ),
					__( 'Configure authentication, accept the risk warning ("I understand and want to continue") and select "Create as a plugin".', 'site-switchboard' ),
					__( 'Review the tools ChatGPT discovered. After you change tools or settings on this site, open the connection on the Plugins page and select "Refresh".', 'site-switchboard' ),
				),
				'notes'    => array(
					__( 'The endpoint must be public HTTPS. Whether you can add custom servers depends on your ChatGPT plan and workspace policy.', 'site-switchboard' ),
				),
				'snippet'  => '',
				'basic'    => '',
				'source'   => 'https://developers.openai.com/apps-sdk/deploy/connect-chatgpt',
			),
			array(
				'id'       => 'cursor',
				'label'    => 'Cursor',
				'steps'    => array(
					__( 'Create ~/.cursor/mcp.json in your home folder.', 'site-switchboard' ),
					__( 'Add the server below and reload Cursor.', 'site-switchboard' ),
				),
				'notes'    => array(
					__( 'When you sign in with the browser, .cursor/mcp.json inside one project works too.', 'site-switchboard' ),
					__( 'With an Application Password, add the headers block shown under "Application Password" to ~/.cursor/mcp.json.', 'site-switchboard' ),
				),
				'snippet'  => $json( array( 'mcpServers' => array( 'site-switchboard' => array( 'url' => $url ) ) ) ),
				'basic'    => $json(
					array(
						'mcpServers' => array(
							'site-switchboard' => array(
								'url'     => $url,
								'headers' => array( 'Authorization' => $basic ),
							),
						),
					)
				),
				'source'   => 'https://cursor.com/docs/context/mcp',
			),
			array(
				'id'       => 'vscode',
				'label'    => 'VS Code',
				'steps'    => array(
					__( 'Create .vscode/mcp.json in your workspace.', 'site-switchboard' ),
					__( 'Add the server below. The top-level key is "servers", not "mcpServers".', 'site-switchboard' ),
				),
				'notes'    => array(
					__( 'With an Application Password, VS Code can prompt for it so it never sits in the file: use the inputs block shown under "Application Password".', 'site-switchboard' ),
				),
				'snippet'  => $json( array( 'servers' => array( 'site-switchboard' => array( 'type' => 'http', 'url' => $url ) ) ) ),
				'basic'    => $json(
					array(
						'inputs'  => array(
							array(
								'type'        => 'promptString',
								'id'          => 'site-switchboard-basic',
								'description' => 'Base64 of username:application-password',
								'password'    => true,
							),
						),
						'servers' => array(
							'site-switchboard' => array(
								'type'    => 'http',
								'url'     => $url,
								'headers' => array( 'Authorization' => 'Basic ${input:site-switchboard-basic}' ),
							),
						),
					)
				),
				'source'   => 'https://code.visualstudio.com/docs/agents/reference/mcp-configuration',
			),
			self::codex( $url ),
			self::opencode( $url ),
			self::openclaw( $url ),
			self::antigravity( $url ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function codex( string $url ): array {
		// A JSON string is also a valid TOML basic string.
		$table = "[mcp_servers.site-switchboard]\nurl = " . wp_json_encode( $url, JSON_UNESCAPED_SLASHES );

		return array(
			'id'      => 'codex',
			'label'   => 'Codex',
			'steps'   => array(
				__( 'Add the lines below to ~/.codex/config.toml.', 'site-switchboard' ),
				__( 'Run "codex mcp login site-switchboard" in your terminal and approve the connection in your browser.', 'site-switchboard' ),
			),
			'notes'   => array(
				__( 'With an Application Password, use the lines shown under "Application Password" and skip the login command.', 'site-switchboard' ),
			),
			'snippet' => $table,
			'basic'   => $table . "\nhttp_headers = { \"Authorization\" = \"Basic " . self::BASIC_PLACEHOLDER . '" }',
			'source'  => 'https://learn.chatgpt.com/docs/extend/mcp?surface=cli',
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function opencode( string $url ): array {
		$config = static function ( array $server ): string {
			return (string) wp_json_encode( array( 'mcp' => array( 'servers' => array( 'site-switchboard' => $server ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		};
		$server = array(
			'type' => 'remote',
			'url'  => $url,
		);

		return array(
			'id'      => 'opencode',
			'label'   => 'OpenCode',
			'steps'   => array(
				__( 'Open ~/.config/opencode/opencode.json in your home folder.', 'site-switchboard' ),
				__( 'Add the server below.', 'site-switchboard' ),
				__( 'Run "opencode mcp auth site-switchboard" and approve the connection in your browser.', 'site-switchboard' ),
			),
			'notes'   => array(
				__( 'These settings are for OpenCode 2. In OpenCode 1, put "site-switchboard" directly under "mcp", without the "servers" level.', 'site-switchboard' ),
				__( 'When you sign in with the browser, opencode.json inside one project works too.', 'site-switchboard' ),
				__( 'With an Application Password, put the settings shown under "Application Password" in ~/.config/opencode/opencode.json and skip the sign-in step.', 'site-switchboard' ),
			),
			'snippet' => $config( $server ),
			'basic'   => $config(
				$server + array(
					'oauth'   => false,
					'headers' => array( 'Authorization' => 'Basic ' . self::BASIC_PLACEHOLDER ),
				)
			),
			'source'  => 'https://opencode.ai/docs/mcp-servers/',
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function openclaw( string $url ): array {
		$config = static function ( array $server ): string {
			return (string) wp_json_encode( array( 'mcp' => array( 'servers' => array( 'site-switchboard' => $server ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		};
		$server = array(
			'url'       => $url,
			'transport' => 'streamable-http',
		);

		return array(
			'id'      => 'openclaw',
			'label'   => 'OpenClaw',
			'steps'   => array(
				__( 'Open ~/.openclaw/openclaw.json. The command "openclaw config file" prints the path in use.', 'site-switchboard' ),
				__( 'Add the server below. If the file already has an "mcp" section, add the entry inside it.', 'site-switchboard' ),
				__( 'Run "openclaw mcp login site-switchboard", open the address it prints and approve the connection.', 'site-switchboard' ),
			),
			'notes'   => array(
				__( 'With an Application Password, use the settings shown under "Application Password" and skip the login command.', 'site-switchboard' ),
				__( 'To keep the password out of the file, write ${SITE_SWITCHBOARD_BASIC} in place of the value after "Basic", and set that environment variable for OpenClaw, for example in ~/.openclaw/.env.', 'site-switchboard' ),
			),
			'snippet' => $config( $server + array( 'auth' => 'oauth' ) ),
			'basic'   => $config( $server + array( 'headers' => array( 'Authorization' => 'Basic ' . self::BASIC_PLACEHOLDER ) ) ),
			'source'  => 'https://docs.openclaw.ai/cli/mcp/transports',
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function antigravity( string $url ): array {
		$config = static function ( array $server ): string {
			return (string) wp_json_encode( array( 'mcpServers' => array( 'site-switchboard' => $server ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		};

		return array(
			'id'      => 'antigravity',
			'label'   => 'Antigravity',
			'steps'   => array(
				__( 'Open ~/.gemini/config/mcp_config.json in your home folder. In the app, "Copy Config File Path" under MCP Servers gives you its path.', 'site-switchboard' ),
				__( 'Add the server below.', 'site-switchboard' ),
				__( 'In the app, open Plugins, then Installed, and click "Authenticate" next to the server. In the CLI, run /mcp, select the server and choose "Authenticate".', 'site-switchboard' ),
				__( 'Approve the connection in your browser, then paste the code you are given back into Antigravity.', 'site-switchboard' ),
			),
			'notes'   => array(
				__( 'When you sign in with the browser, .agents/mcp_config.json in your workspace works too.', 'site-switchboard' ),
				__( 'With an Application Password, put the settings shown under "Application Password" in ~/.gemini/config/mcp_config.json and skip the sign-in steps.', 'site-switchboard' ),
			),
			'snippet' => $config( array( 'serverUrl' => $url ) ),
			'basic'   => $config(
				array(
					'serverUrl' => $url,
					'headers'   => array( 'Authorization' => 'Basic ' . self::BASIC_PLACEHOLDER ),
				)
			),
			'source'  => 'https://antigravity.google/docs/mcp',
		);
	}
}
