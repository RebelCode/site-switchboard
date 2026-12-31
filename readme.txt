=== Site Switchboard ===
Contributors: rebelcode
Tags: mcp, ai agent, abilities api, model context protocol, content management
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let AI assistants such as Claude, ChatGPT or Cursor work on your site over MCP, with approvals, role limits and undo for every change.

== Description ==

Site Switchboard turns your site into an MCP server, so an AI assistant can read and edit your content, media, menus and settings when you ask it to in plain language.

Every change the agent makes is recorded. You can review a session change by change and roll back a single edit or the whole session with one click.

= Connect in a few minutes =

* Sign in from Claude.ai, Claude Desktop, Claude Code, ChatGPT, Cursor or VS Code with OAuth. No keys to copy around.
* Clients that run on your own computer, such as Claude Code, Cursor and VS Code, can use an Application Password instead. The ones the plugin creates only work on the MCP endpoint, and every Application Password connection gets the default role ceiling. Claude.ai, Claude Desktop and ChatGPT connect with OAuth.
* The connection doctor tests your site the way a client sees it. It fixes stripped Authorization headers and blocked `.well-known` paths with one click, and shows the exact rule to add for Cloudflare, firewalls and caching plugins.

= Stay in control =

* Undo any content or settings change, or a whole agent session, from the Activity screen.
* Approvals: destructive actions wait in an inbox until you approve them.
* Role ceiling: the agent acts with the capabilities of a role you choose, such as Editor or Author, even when an administrator connects it.
* Limits: calls per minute, writes per session, and a kill switch.
* Turn any tool on or off.
* Audit log with CSV export.

= Tools the agent gets =

* Posts, pages and custom post types: list, read, create drafts, update, trash and restore
* Find and replace inside one post, with a match count check and a preview
* Find text in chosen posts, or across posts, custom fields and terms, without reading their content
* Custom fields and the block structure of a post, read and edited block by block
* Works with Advanced Custom Fields: read and update field values on posts and terms
* Works with Yoast SEO: read and update a post's SEO title, description, focus keyword, canonical and robots settings
* Works with Elementor: read and edit pages, elements, page settings and the site style
* Works with Gravity Forms, Contact Form 7 and WPForms: create, edit and copy forms, and read entries where the plugin keeps them
* Block templates, template parts, synced patterns and global styles
* A site guide you write, which connected agents read first
* Read-only access to the site's REST API, run with the connected user's permissions
* The debug log, for administrators, with passwords and keys masked
* Media: upload from a URL or a file, edit alt text and captions
* Categories, tags and custom taxonomies
* Menus and menu items
* Comments and moderation
* Users (read), plugins and themes (read), site settings and site health

Reads return only the fields the agent asks for, which keeps conversations fast and cheap.

= Built on WordPress standards =

Site Switchboard runs on the WordPress Abilities API and the official MCP Adapter. It serves the abilities it registers itself, and works alongside other plugins that use the same APIs.

= Privacy =

Site Switchboard has no account, no licence check, no update server and no analytics, and it sends no data to RebelCode. Every call an agent makes is logged on your site, and the Activity retention setting controls how long that log is kept. The plugin hooks into the WordPress personal data exporter and eraser.

= External services =

The plugin makes no request to a service run by its authors. It connects to the following only when you use the feature that needs it.

The AI client you connect (Claude, ChatGPT, Cursor, VS Code or any other MCP client). You choose and connect the client. The client calls your site's MCP endpoint, and the plugin returns what the agent asked for: post content, media details, settings, form entries and similar data, limited by the role ceiling and the tools you leave on. That data is then processed by the provider of the client you connected, under that provider's terms. The plugin sends nothing until a client you connected makes a request. Customer contact details stay masked unless you turn on sharing.

* Anthropic (Claude): [Terms](https://www.anthropic.com/legal/consumer-terms), [Privacy](https://www.anthropic.com/legal/privacy)
* OpenAI (ChatGPT): [Terms](https://openai.com/policies/terms-of-use), [Privacy](https://openai.com/policies/privacy-policy)
* Cursor: [Terms](https://cursor.com/terms-of-service), [Privacy](https://cursor.com/privacy)

For any other client, see that client's own terms and privacy policy.

Media downloaded from a web address. When an agent uses the "upload media from URL" tool, your site downloads the file from the address the agent gave. The request is a plain GET from your server and carries no site data beyond the standard WordPress request headers. Only public addresses are fetched, redirects are re-checked, and the file size is capped. The address is chosen at request time, so there is no fixed provider. The tool is subject to approval and can be switched off under Tools.

Connection doctor. The doctor requests your own site's addresses (home page, REST API, `/.well-known/` paths) to test the way a client reaches it. Nothing leaves your site.

Email. The weekly digest and approval emails go to the people you list, or to the site administrator, through your site's normal email setup (`wp_mail`), so they pass through whatever mail service your site uses. They carry links to your own site. The digest can be switched off under Settings, and approval emails are off until you enable them.

Site Switchboard is an independent plugin by RebelCode and is not affiliated with or endorsed by the Model Context Protocol project or the Linux Foundation.

== Installation ==

1. Install and activate Site Switchboard from Plugins → Add New.
2. Go to Site Switchboard → Connect and pick your AI client.
3. Follow the steps shown for that client and approve the connection when your browser asks.
4. Ask your assistant to do something on your site, like "list my last five drafts".

== Frequently Asked Questions ==

= Which AI clients work? =

Any client that supports remote MCP servers, including Claude.ai, Claude Desktop, Claude Code, ChatGPT, Cursor and VS Code. The Connect screen shows the exact steps for each.

= Can I undo what the agent did? =

Yes. Open Site Switchboard → Activity, pick the session and undo one change or all of them. Undo puts posts, pages, Elementor designs, templates, forms, products, terms, menus, settings and order fields back the way they were. Refunds and status changes ask for your approval before they run.

= Can the agent delete my content? =

Only if you allow it. Destructive actions such as trashing a post need your approval by default, and you can switch individual tools off.

= What can the agent access? =

Once you connect an app, the assistant can read and edit the content you approve, within the role ceiling you set and with the permissions of the person who approved it. The role ceiling sets the most it can do: set it to Author and the agent can only do what an Author can, whoever connected it.

= My host blocks the connection. What now? =

Run the connection doctor under Site Switchboard → Connect. It tests the path a client takes, fixes what it can with one click, and shows the exact setting to change for the rest.

== Screenshots ==

1. The Connect screen: the endpoint URL and step-by-step setup for Claude, ChatGPT, Cursor and other MCP clients.
2. Activity groups every change an agent made by session, with a before and after diff and an undo button for each change or the whole session.
3. Approvals lists the destructive actions an agent asked for, so you can approve or reject each one before it runs.
4. Tools shows every action offered to agents, marked read-only or destructive, with a switch to turn off any you don't want.
5. Settings holds the kill switch, the role ceiling, approval expiry and rate limits.
6. The connection doctor tests the path an AI client takes to your site and explains anything that would block it.

== Changelog ==

= 0.6.0 =
* New: Elementor. Read a page's structure, edit, add, move and remove elements, change page settings and the site style, and undo each change.
* New: forms. Create, edit, copy, turn off and trash forms in Gravity Forms, Contact Form 7 and WPForms, and read the entries those plugins keep. In Gravity Forms, agents can also mark, star, trash and annotate entries.
* New: block templates, template parts, synced patterns and global styles, with undo.
* New: create a menu and assign it to a location.
* New: SEO titles and descriptions for categories and tags, SEO data for many posts in one read, and an SEO audit.
* New: a site guide. Write down what agents should know about your site, and connected agents read it first.
* New: setup steps for Codex, OpenCode, OpenClaw and Antigravity on the Connect screen.
* Approval cards show what will change: the old and new text line by line, the product and its price, every link in a menu, who gets a form's emails.
* An approval counts only for what the card showed. When the item changes in the meantime, the agent has to ask again.
* Two changes of the same item at the same moment no longer overwrite each other. The second is told to read the item again.
* A save that fails half-way is in the change history, so you can undo what it left behind.
* Changing who gets a form's emails, where visitors go after sending, or a published synced pattern always asks for approval.
* With the Trash turned off, a request to trash a post is refused, so nothing is deleted for good.
* Email addresses with accents or in encoded form are masked too, and other people's details are masked in data exports.
* The Approvals, Activity and Connect screens work better on phones, tablets and in right-to-left languages.

= 0.5.0 =
* New: find-in-post counts and locates text in up to 20 posts, with the block each match is in.
* New: find-in-site finds where text appears across posts, custom fields and terms, including inside block settings.
* Approvals cover items in the order they were given.
* Arguments that can't be stored exactly are refused.
* The Approvals screen says when part of a request is hidden, and can show it.
* Elementor's raw design data stays out of the general field and REST tools.
* Secret-named custom fields are withheld from post lists, single posts, field reads, search and REST reads, at any depth.
* REST reads show the same internal custom fields that field reads do.
* Version numbers are tied to the site. Read an item again before saving a change you prepared before the update; a waiting approval may be asked for again.
* Tools from add-ons can show a preview and set their own permission for listing.
* Coupons are saved with the status that was asked for, on older WooCommerce versions too. After updating, check the status of coupons agents made there.
* A coupon that goes on sale without approval is taken off sale again, and the audit log says so.
* A post or product that an agent restores from the trash always comes back as a draft, so publishing it asks for approval.
* Approved price and status changes still go through when a sale changes the stock in the meantime.
* An approved price or stock change is asked for again when the product is renamed or a variation gets other options first.
* An approval to publish or hide a product covers its variations, stock settings and page content. An approval for a coupon covers everything shoppers get from it.
* A change whose text doesn't fit in the approval email is approved on the Approvals screen.
* Tools list correctly when another plugin loads its own copy of the MCP Adapter first, as Elementor and WooCommerce can.
* Long tool names and addresses wrap on the Approvals, Audit log and Migrate screens.

= 0.4.6 =
* Ships MCP Adapter 0.7.4, the version WooCommerce 11.4 needs for its abilities.
* On WordPress 6.9 and 7.0, a refused call tells the agent why: tool turned off, limit reached or agents paused.

= 0.4.5 =
* Advanced Custom Fields abilities cover posts and terms.
* Each request's route is sanitized before it's matched against the MCP endpoint.

= 0.4.4 =
* Media uploads from a URL connect only to the address that passed the safety check, on every redirect hop, over cURL pinned to that address. Servers that can't make a pinned cURL connection ask for a direct upload instead.
* Approval links, the connection doctor and uninstall read and clean up only what they need.

= 0.4.3 =
* Claude.ai, Claude Desktop and ChatGPT connect with OAuth. Application Passwords are for clients on your own computer, such as Claude Code, Cursor and VS Code.
* The MCP server offers the abilities Site Switchboard registers itself. The setting for other plugins' abilities and the public pack registration are gone, and migrations list abilities from other plugins as not carried over.

= 0.4.2 =
* Passes the WordPress VIP code scan.
* Rate limits read the visitor's address through the new site_switchboard_client_ip filter, so sites behind a proxy can supply the real one.

= 0.4.1 =
* New name: Site Switchboard.
* Admin screens escape all output late.

= 0.4.0 =
* New name: Harbormaster for MCP.

= 0.3.2 =
* Styles load through WordPress's style queue, admin files load only for the tools that use them, and the app approval screen says plainly what an approved app can do.

= 0.3.1 =
* SEO tools work with Rank Math, SEOPress and All in One SEO as well as Yoast, and follow each plugin's own permissions.
* Each Application Password is its own connection, listed by name on the plugin's screens.
* Approval cards and emails show the tool's name, and pending requests sit above the unattended run panel.
* Editing a menu visitors see, approving a held comment, and creating or editing terms ask for approval in the default mode.
* Security: Application Passwords issued by the plugin work only on the MCP endpoint, under the connection's role ceiling and profile, on every URL form. Any other Application Password gets the role ceiling on every form of the MCP route.
* Security: approvals match the exact request and the current state of the post, its SEO fields, the order, product or coupon, and stay valid across OAuth token refreshes.
* Security: approval emails to site users link to the Approvals screen, where they decide signed in. Outside approvers can approve everyday edits that can be undone.
* Security: find and replace previews ask for approval after 20 in an hour from one connection, the connection doctor's probe answers only requests that carry its hash, and revoke attempts with another client's id are logged.
* Security: changes to live prices, stock and coupon terms always ask for approval, and the approval shows what will change.
* Security: write limits hold under parallel calls.
* Multisite: issuing Application Passwords needs the plugin network-active and permission to manage that user, and uninstall cleans every site.
* Customer contact details stay masked in content, custom fields, SEO fields, logs, search and find-and-replace while sharing is off.
* Safer find and replace with regular expressions, private taxonomies left alone, and media downloads limited to public addresses.
* Yoast redirects can't start from login or admin paths, and migration runs the exact plan you reviewed.

= 0.3.0 =
* Approve all low-risk edits for a session in one click. Deletes, publishing and live edits are approved one at a time, and refunds and order status changes always ask.
* Approvals for refunds, order status changes and other plugins' tools show what will happen first, including the emails WooCommerce sends.
* Approve or reject from an email, without logging in. Clients you add can approve everyday edits.
* A weekly email sums up what agents changed, what's waiting for approval and what was refused.
* WooCommerce: bulk price and stock updates with a preview and one-click undo of the whole batch.
* WooCommerce: find orders stuck in processing or on hold.
* Find and replace in posts changes text only and leaves block markup alone.
* The Editorial profile covers a content team's tools and leaves out store data.
* Personal data export and erase cover connections and approval links.

= 0.2.1 =
* Deactivating or uninstalling revokes the Application Passwords and OAuth logins the plugin issued.
* Abilities from other plugins are off on new installs. Destructive ones ask every time and every write is recorded in Activity.
* The REST read tool reads content routes, and owners can add more under Settings.
* Customer contact details stay with your site unless you switch on sharing them with AI.
* Role ceilings leave out unfiltered HTML unless you allow it.
* Personal data export and erase cover agent activity, and the retention setting covers change history and approvals.

= 0.2.0 =
* WooCommerce: HPOS and block checkout compatibility.
* WooCommerce: tools to read variations, categories, attributes, customers, coupons, refunds, sales reports and store settings.
* WooCommerce: tools to edit products, variations and coupons, change order status and create refunds. Order status changes and refunds always ask for approval.
* Orders and order notes are only reachable through the WooCommerce tools.
* OAuth discovery uses the REST addresses until the site confirms /.well-known/ reaches WordPress.
* Tool budget is measured against what each connection profile exposes.

= 0.1.0 =
* First release.
