<div align="center">

# Site Switchboard

[![License](https://img.shields.io/badge/LICENSE-GPL--2.0--or--later-5C9E31?style=for-the-badge)](LICENSE)
[![Built by](https://img.shields.io/badge/BUILT%20BY-REBELCODE-8A2BE2?style=for-the-badge)](https://rebelcode.com)

**A WordPress plugin that lets AI assistants work on your site over MCP, with approvals, role limits and undo for every change.**

</div>

Site Switchboard turns a WordPress site into an MCP server. Claude, ChatGPT, Cursor, VS Code or any other MCP client signs in with OAuth and can then read and edit posts, media, menus, terms, comments and settings, plus every ability other plugins register through the WordPress Abilities API.

Every change is recorded, and you can undo a single edit or a whole agent session from the Activity screen. Destructive actions wait for your approval, the agent acts with the capabilities of a role you pick, and rate limits and a kill switch sit in front of every call.

## Install

Requires WordPress 6.9 and PHP 7.4.

1. Build the zip with `bin/build.sh`, or download it from WordPress.org once the plugin is listed.
2. Upload it under Plugins → Add New → Upload Plugin and activate it.
3. Add `https://example.com/wp-json/site-switchboard/mcp` to your MCP client as a remote server and sign in.

## Development

```sh
composer install
composer lint                    # WordPress coding standards
npx @wordpress/env start
npx @wordpress/env run tests-cli --env-cwd="wp-content/plugins/$(basename "$PWD")" vendor/bin/phpunit
bin/build.sh                     # writes ../site-switchboard-build/site-switchboard.zip
```

Ability packs, which add tools for other plugins, are documented in [docs/packs.md](docs/packs.md).
