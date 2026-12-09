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
				'basic'    => 'Authorization: ' . $basic,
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
					__( 'Create .cursor/mcp.json in your project, or ~/.cursor/mcp.json to use it in every project.', 'site-switchboard' ),
					__( 'Add the server below and reload Cursor.', 'site-switchboard' ),
				),
				'notes'    => array(
					__( 'With an Application Password, add the headers block shown under "Application Password".', 'site-switchboard' ),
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
		);
	}
}
