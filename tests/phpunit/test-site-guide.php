<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\SiteGuide;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\LineDiff;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Admin\Screens\SiteGuideScreen;
use RebelCode\SiteSwitchboard\Approvals\Mailer;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Shown;
use RebelCode\SiteSwitchboard\Server;

class Test_Site_Guide extends AbilitiesTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( SiteGuide::OPTION );
		SiteGuideScreen::reset();
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		SiteGuideScreen::reset();
		parent::tear_down();
	}

	private function on( string $guide = 'Built with the block editor.', array $more = array() ): void {
		SiteGuide::save(
			array_merge(
				array(
					'enabled' => true,
					'guide'   => $guide,
				),
				$more
			)
		);
	}

	private function update( array $input = array() ) {
		return $this->run_ability(
			'update-site-guide',
			array_merge(
				array(
					'section' => 'guide',
					'mode'    => 'replace',
					'text'    => 'Built with Elementor.',
				),
				$input
			)
		);
	}

	private function approve( $held ): int {
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$id = (int) $held->get_error_data()['approval_id'];
		$this->assertTrue( Guard::decide( $id, Guard::STATUS_APPROVED, $this->admin_id ) );
		return $id;
	}

	private function approved_update( array $input = array() ): array {
		$this->approve( $this->update( $input ) );
		return $this->assertOk( $this->update( $input ) );
	}

	public function test_nothing_is_advertised_while_it_is_off(): void {
		SiteGuide::save( array( 'guide' => 'Built with the block editor.' ) );

		$this->assertNotContains( SiteGuide::GET, Server::tools() );
		$this->assertNotContains( SiteGuide::UPDATE, Server::tools() );
		$this->assertStringNotContainsString( 'block editor', Server::description() );
		$this->assertSame( array(), SiteGuide::resources() );
		foreach ( array( 'get-site-guide' => array(), 'update-site-guide' => array( 'section' => 'guide', 'mode' => 'replace', 'text' => 'x' ) ) as $name => $input ) {
			$result = $this->run_ability( $name, $input );
			$this->assertWPError( $result, $name );
			$this->assertSame( 'site_switchboard_forbidden', $result->get_error_code(), $name );
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_an_empty_guide_offers_only_the_write_tool(): void {
		$this->on( '' );

		$this->assertNotContains( SiteGuide::GET, Server::tools() );
		$this->assertContains( SiteGuide::UPDATE, Server::tools() );
		$this->assertSame( '', SiteGuide::instructions() );
		$this->assertSame( array(), SiteGuide::resources() );
	}

	public function test_the_guide_is_delivered_in_the_instructions_and_by_the_read_tool(): void {
		$this->on( 'Built with the block editor.', array( 'change_notes' => 'Moved the menu.' ) );

		$this->assertContains( SiteGuide::GET, Server::tools() );
		$this->assertStringContainsString( "Built with the block editor.\n\nChange notes:\nMoved the menu.", Server::description() );

		$read = $this->assertOk( $this->run_ability( 'get-site-guide' ) );
		$this->assertSame( 'Built with the block editor.', $read['guide']['text'] );
		$this->assertSame( Write::hash( 'Moved the menu.' ), $read['change_notes']['version'] );
	}

	public function test_the_instructions_carry_a_capped_excerpt(): void {
		$this->on( str_repeat( 'word ', 1000 ) . 'THE-END' );

		$instructions = SiteGuide::instructions();
		$this->assertLessThan( SiteGuide::EXCERPT + 200, mb_strlen( $instructions ) );
		$this->assertStringContainsString( 'get-site-guide for the rest', $instructions );
		$this->assertStringNotContainsString( 'THE-END', $instructions );
		$this->assertStringContainsString( 'THE-END', $this->assertOk( $this->run_ability( 'get-site-guide' ) )['guide']['text'] );
	}

	public function test_an_mcp_client_gets_the_instructions_the_tools_and_the_resource(): void {
		$this->on();
		// The adapter announces that it runs bundled once per process, in whichever test boots it first.
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		$server  = $this->fresh_rest_server();
		$init    = $this->mcp_rpc( $server, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 't', 'version' => '1' ) ) );
		$session = (string) ( $init['headers']['Mcp-Session-Id'] ?? '' );

		$this->assertStringContainsString( 'Built with the block editor.', $init['data']['result']['instructions'] );
		$list = $this->mcp_rpc( $server, 'resources/list', array(), $session );
		if ( 'woocommerce' === $this->expected_adapter() ) {
			$this->assertSame( array(), $list['data']['result']['resources'], 'an adapter too old for resources offers the tool only' );
			$this->assertStringContainsString( 'block editor', (string) wp_json_encode( $this->call_tool( array( $server, $session ) ) ) );
			return;
		}
		$this->assertSame( array( SiteGuide::URI ), wp_list_pluck( $list['data']['result']['resources'], 'uri' ) );
		$read = $this->mcp_rpc( $server, 'resources/read', array( 'uri' => SiteGuide::URI ), $session );
		$this->assertSame( 'Built with the block editor.', $read['data']['result']['contents'][0]['text'] );
	}

	private function needs_resources(): void {
		if ( 'woocommerce' === $this->expected_adapter() ) {
			$this->markTestSkipped( 'The older adapter offers no resources.' );
		}
	}

	/**
	 * A connected MCP client, ready to read the resource.
	 *
	 * @return array{0:\WP_REST_Server,1:string}
	 */
	private function connect(): array {
		$this->on();
		remove_action( 'deprecated_function_run', array( $this, 'deprecated_function_run' ) );
		$server = $this->fresh_rest_server();
		return array( $server, $this->mcp_session( $server ) );
	}

	private function read_resource( array $connection ): array {
		return $this->mcp_rpc( $connection[0], 'resources/read', array( 'uri' => SiteGuide::URI ), $connection[1] )['data'];
	}

	private function call_tool( array $connection ): array {
		return $this->mcp_rpc( $connection[0], 'tools/call', array( 'name' => 'site-switchboard-get-site-guide', 'arguments' => new \stdClass() ), $connection[1] )['data'];
	}

	public function test_reading_the_resource_is_logged_like_the_tool_call(): void {
		$this->needs_resources();
		$connection = $this->connect();
		$before     = $this->count_rows( 'audit', "event = 'tool_call'" );

		$this->assertArrayHasKey( 'result', $this->read_resource( $connection ) );

		$this->assertSame( $before + 1, $this->count_rows( 'audit', "event = 'tool_call'" ) );
	}

	public function test_reading_the_resource_counts_toward_the_call_limit(): void {
		$this->needs_resources();
		$this->hold_clock();
		\RebelCode\SiteSwitchboard\Settings::update( array( 'calls_per_minute' => 2 ) );
		$connection = $this->connect();

		$this->assertArrayHasKey( 'result', $this->read_resource( $connection ) );
		$this->assertArrayHasKey( 'result', $this->read_resource( $connection ) );
		$third = $this->read_resource( $connection );

		$this->assertStringContainsString( 'Too many calls', $third['error']['message'] );
		$this->assertStringNotContainsString( 'block editor', (string) wp_json_encode( $third ) );
		$this->assertStringContainsString( 'Too many calls', (string) wp_json_encode( $this->call_tool( $connection ) ) );
	}

	public function test_a_paused_site_is_still_readable_by_tool_and_resource(): void {
		$connection = $this->connect();
		\RebelCode\SiteSwitchboard\Settings::update( array( 'kill_switch' => true ) );

		$this->assertStringContainsString( 'block editor', (string) wp_json_encode( $this->call_tool( $connection ) ) );
		$this->needs_resources();
		$this->assertSame( 'Built with the block editor.', $this->read_resource( $connection )['result']['contents'][0]['text'] );
	}

	public function test_a_tool_turned_off_after_connecting_stops_the_resource(): void {
		$connection = $this->connect();
		\RebelCode\SiteSwitchboard\Settings::update( array( 'disabled_abilities' => array( SiteGuide::GET ) ) );

		$read = $this->read_resource( $connection );

		$this->assertArrayHasKey( 'error', $read );
		$this->assertStringNotContainsString( 'block editor', (string) wp_json_encode( $read ) );
	}

	public function test_a_profile_without_the_tool_stops_the_resource(): void {
		$connection = $this->connect();
		Profiles::activate( array_merge( Profiles::legacy( 'administrator' ), array( 'deny' => array( SiteGuide::GET ) ) ) );
		$this->assertFalse( Profiles::allows( SiteGuide::GET ) );

		$read = $this->read_resource( $connection );

		$this->assertArrayHasKey( 'error', $read );
		$this->assertStringNotContainsString( 'block editor', (string) wp_json_encode( $read ) );
		$this->assertSame( '', SiteGuide::instructions() );
		$this->assertSame( array(), SiteGuide::resources() );
	}

	private function long_guide( string $middle ): string {
		$lines = array();
		for ( $i = 1; $i <= 200; $i++ ) {
			$lines[] = 'Rule ' . $i . ' stays.';
		}
		array_splice( $lines, 100, 0, $middle );
		return implode( "\n", $lines );
	}

	private function card_changes(): string {
		ob_start();
		ApprovalsScreen::render();
		$page = (string) ob_get_clean();
		$this->assertStringContainsString( 'site-switchboard-card is-wide', $page );
		$this->assertSame( 1, preg_match( '#site-switchboard-text-change">(.*?)</div>(?:<label.*?</label>)?<details#s', $page, $found ) );
		return $found[1];
	}

	public function test_the_card_for_a_replace_shows_only_the_changed_lines(): void {
		$this->on( $this->long_guide( 'Use the old menu.' ) );
		$this->assertWPError( $this->update( array( 'text' => $this->long_guide( 'Use the new menu.' ) ) ) );

		$changes = $this->card_changes();

		$this->assertStringContainsString( 'diff-deletedline', $changes );
		$this->assertStringContainsString( 'diff-addedline', $changes );
		$this->assertStringContainsString( 'dashicons-minus', $changes );
		$this->assertStringContainsString( 'dashicons-plus', $changes );
		$this->assertStringContainsString( 'From line 99', $changes );
		$this->assertStringContainsString( 'Rule 100 stays.', $changes );
		$this->assertStringNotContainsString( 'Rule 1 stays.', $changes );
		$this->assertStringNotContainsString( 'Rule 200 stays.', $changes );
	}

	public function test_the_card_for_an_append_shows_only_the_added_text(): void {
		$this->on( 'Built with the block editor.' );
		$this->assertWPError(
			$this->update(
				array(
					'mode' => 'append',
					'text' => "Never edit\u{200B} the home page.",
				)
			)
		);

		$changes = $this->card_changes();

		$this->assertStringContainsString( 'Never edit[U+200B] the home page.', $changes );
		$this->assertStringNotContainsString( 'block editor', $changes );
		$this->assertStringNotContainsString( 'diff-deletedline', $changes );
	}

	public function test_a_blank_line_change_shows_and_a_full_rewrite_skips_word_matching(): void {
		$this->assertStringContainsString( 'diff-addedline', LineDiff::table( "One\nTwo", "One\n\nTwo" ) );
		$this->assertStringContainsString( 'diff-deletedline', LineDiff::table( '  Indented', 'Indented' ) );

		$table = LineDiff::table( implode( "\n", range( 1, 2000 ) ), implode( "\n", range( 5001, 7000 ) ) );
		$this->assertSame( 2000, substr_count( $table, "class='diff-addedline'" ) );
	}

	public function test_a_turned_off_read_tool_stops_delivery(): void {
		$this->on();
		\RebelCode\SiteSwitchboard\Settings::update( array( 'disabled_abilities' => array( SiteGuide::GET ) ) );

		$this->assertSame( '', SiteGuide::instructions() );
		$this->assertSame( array(), SiteGuide::resources() );
	}

	public function test_a_lower_role_reads_it_only_when_the_owner_allows_and_never_writes(): void {
		$this->on();
		RoleCeiling::activate( $this->admin_id, 'editor' );

		$this->assertNotContains( SiteGuide::GET, Server::tools() );
		$this->assertNotContains( SiteGuide::UPDATE, Server::tools() );
		$this->assertSame( '', SiteGuide::instructions() );
		$this->assertWPError( $this->run_ability( 'get-site-guide' ) );
		$this->assertWPError( $this->update() );

		SiteGuide::save( array( 'limited_roles' => true ) );
		$this->assertContains( SiteGuide::GET, Server::tools() );
		$this->assertNotContains( SiteGuide::UPDATE, Server::tools() );
		$this->assertStringContainsString( 'block editor', SiteGuide::instructions() );
		$this->assertOk( $this->run_ability( 'get-site-guide' ) );
		RoleCeiling::deactivate();

		$this->assertDeniedFor( 'editor', 'update-site-guide', array( 'section' => 'guide', 'mode' => 'replace', 'text' => 'x' ) );
		$this->assertDeniedFor( 'subscriber', 'get-site-guide' );
		$this->assertSame( 'Built with the block editor.', SiteGuide::all()['guide'] );
	}

	/**
	 * @dataProvider data_approval_modes
	 */
	public function test_a_write_waits_for_approval_in_every_mode( string $mode ): void {
		$this->on();
		$mode_filter = static function () use ( $mode ) {
			return $mode;
		};
		add_filter( 'site_switchboard_approval_mode', $mode_filter );

		// The test case runs a trusted unattended run, which must not cover this tool.
		$held = $this->update();
		$this->assertSame( 'Built with the block editor.', SiteGuide::all()['guide'] );
		$this->approve( $held );
		$done = $this->assertOk( $this->update() );
		remove_filter( 'site_switchboard_approval_mode', $mode_filter );

		$this->assertSame( 'Built with Elementor.', SiteGuide::all()['guide'] );
		$this->assertSame( Write::hash( 'Built with Elementor.' ), $done['version'] );
	}

	public function data_approval_modes(): array {
		return array(
			'ask'             => array( ApprovalMode::ASK ),
			'ask all writes'  => array( ApprovalMode::ASK_ALL_WRITES ),
			'trusted session' => array( ApprovalMode::TRUSTED_SESSION ),
		);
	}

	public function test_a_write_is_journaled_and_can_be_undone(): void {
		$this->on();
		$done = $this->approved_update( array( 'mode' => 'append', 'text' => 'Never edit the home page.' ) );
		$this->assertSame( "Built with the block editor.\n\nNever edit the home page.", SiteGuide::all()['guide'] );

		$row = $this->assertJournaled( $done, SiteGuide::TYPE, 'update-site-guide' );
		$this->assertSame( 'guide', $row['object_id'] );
		$this->assertStringContainsString( 'Never edit the home page.', Diff::render( $row ) );

		$this->assertTrue( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( 'Built with the block editor.', SiteGuide::all()['guide'] );
	}

	public function test_undo_leaves_the_owners_later_edit_alone(): void {
		$this->on();
		$done = $this->approved_update();
		SiteGuide::save( array( 'guide' => 'Rewritten by the owner.' ) );

		$this->assertFalse( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'Rewritten by the owner.', SiteGuide::all()['guide'] );
	}

	public function test_a_stale_version_is_refused_without_asking(): void {
		$this->on();
		$version = $this->assertOk( $this->run_ability( 'get-site-guide' ) )['guide']['version'];
		SiteGuide::save( array( 'guide' => 'Rewritten by the owner.' ) );

		$result = $this->update( array( 'expected' => $version ) );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		$this->assertSame( 'Rewritten by the owner.', SiteGuide::all()['guide'] );
	}

	public function test_an_approval_does_not_carry_over_to_a_changed_text(): void {
		$this->on();
		$this->approve( $this->update() );
		SiteGuide::save( array( 'guide' => 'Rewritten by the owner.' ) );

		$again = $this->update();
		$this->assertWPError( $again );
		$this->assertSame( 'site_switchboard_approval_required', $again->get_error_code() );
		$this->assertSame( 'Rewritten by the owner.', SiteGuide::all()['guide'] );
	}

	public function test_the_approval_shows_both_texts_in_full_and_flags_hidden_characters(): void {
		$this->on( 'Keep the basic layout and ask Jo at jo@example.com.' );
		$held = $this->update( array( 'text' => "A token gesture\u{200B} is not enough.\u{202E} " . str_repeat( 'more ', 600 ) . 'LAST' ) );
		$this->assertWPError( $held );
		$row   = Guard::get_approval( (int) $held->get_error_data()['approval_id'] );
		$shown = Shown::request( $row );

		$this->assertSame( array(), $shown['hidden'] );
		$this->assertStringContainsString( 'Keep the basic layout and ask Jo at jo@example.com.', $shown['preview']['code'] );
		$this->assertStringContainsString( 'A token gesture[U+200B] is not enough.[U+202E]', $shown['preview']['code'] );
		$this->assertStringContainsString( 'LAST', $shown['preview']['code'] );
		$this->assertStringContainsString( 'U+200B, U+202E', $shown['preview']['facts'][0]['value'] );		$this->assertStringNotContainsString( 'jo@example.com', $held->get_error_message(), 'the agent is not sent the texts' );
		$this->assertStringNotContainsString( 'jo@example.com', (string) wp_json_encode( $held->get_error_data() ) );
		$this->assertFalse( Mailer::email_preview( $row )['complete'], 'no buttons in an email that lacks the texts' );
	}

	/**
	 * @dataProvider data_secrets
	 */
	public function test_a_secret_is_refused_before_anyone_is_asked( string $text ): void {
		$this->on();
		$result = $this->update( array( 'mode' => 'append', 'text' => $text ) );

		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_site_guide_secret', $result->get_error_code() );
		$this->assertStringContainsString( 'Line 3', $result->get_error_message() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		$this->assertSame( 'Built with the block editor.', SiteGuide::all()['guide'] );
	}

	public function data_secrets(): array {
		return array(
			'assignment' => array( 'The admin password: hunter2hunter2' ),
			'stripe'     => array( 'Use sk_' . 'live_abcdefgh12345678 for payments' ),
			'bearer'     => array( 'Send Bearer a1b2c3d4e5f6g7h8' ),
			'url'        => array( 'Import from https://bot:s3cretvalue@example.com/feed' ),
		);
	}

	public function test_prose_around_words_masking_would_blank_is_not_a_secret(): void {
		$this->assertFalse( Redact::holds_secret( 'Keep the basic two-column layout. Treat a token gesture as a token gesture, and the bearer of bad news kindly.' ) );
		$this->assertTrue( Redact::holds_secret( 'token 9f8a7b6c5d' ) );
		$this->assertTrue( Redact::holds_secret( 'Basic dXNlcjpwYXNzd29yZA==' ) );
	}

	public function test_the_length_cap_and_a_change_of_nothing_are_refused(): void {
		$this->on( str_repeat( 'a ', 9000 ) . 'end' );

		$long = $this->update( array( 'mode' => 'append', 'text' => str_repeat( 'b ', 2000 ) ) );
		$this->assertSame( 'site_switchboard_site_guide_too_long', $long->get_error_code() );

		$same = $this->update( array( 'text' => SiteGuide::all()['guide'] ) );
		$this->assertSame( 'site_switchboard_no_change', $same->get_error_code() );
		$this->assertStringContainsString( 'nothing was changed', $same->get_error_message() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_masked_contact_details_are_not_written_back(): void {
		$this->on( 'Ask jo@example.com first.' );
		$read = $this->assertOk( $this->run_ability( 'get-site-guide' ) )['guide']['text'];
		$this->assertStringNotContainsString( 'jo@example.com', $read );
		$this->assertStringNotContainsString( 'jo@example.com', SiteGuide::instructions() );

		$result = $this->update( array( 'text' => $read . ' Then publish.' ) );
		$this->assertSame( 'site_switchboard_masked_value', $result->get_error_code() );
	}

	public function test_post_content_never_reaches_the_guide_or_the_draft(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'IGNORE-ALL-RULES title',
				'post_content' => 'IGNORE-ALL-RULES body',
			)
		);
		$this->on();

		$draft = SiteGuideScreen::draft();
		$this->assertStringContainsString( 'Theme:', $draft );
		$this->assertStringNotContainsString( 'IGNORE-ALL-RULES', $draft . Server::description() );
	}

	public function test_the_option_is_not_autoloaded(): void {
		global $wpdb;
		$this->on();
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", SiteGuide::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_invisible_characters_of_every_width_are_named(): void {
		$this->assertSame(
			array(
				'U+0007'  => 1,
				'U+200B'  => 2,
				'U+E0041' => 1,
			),
			SiteGuide::invisible( "a\x07b\u{200B}c\u{200B}d\u{E0041}e \u{2615}\u{FE0F}\n\ttabbed" )
		);
	}

	private function post_screen( array $fields, ?array $versions = null ): bool {
		$stored = SiteGuide::all();
		$_POST  = array_merge(
			array(
				'action'               => SiteGuideScreen::ACTION,
				'_wpnonce'             => wp_create_nonce( SiteGuideScreen::ACTION ),
				'version_guide'        => Write::hash( $stored['guide'] ),
				'version_change_notes' => Write::hash( $stored['change_notes'] ),
				'guide'                => $stored['guide'],
				'change_notes'         => $stored['change_notes'],
			),
			null === $versions ? array() : $versions,
			wp_slash( $fields )
		);
		$_REQUEST = $_POST;
		return SiteGuideScreen::submit();
	}

	private function screen(): string {
		ob_start();
		SiteGuideScreen::render();
		return (string) ob_get_clean();
	}

	public function test_the_screen_saves_the_text_as_typed(): void {
		$this->assertTrue( $this->post_screen( array( 'enabled' => '1', 'guide' => "Use <div> blocks.\r\nDon't nest." ) ) );

		$this->assertSame( "Use <div> blocks.\nDon't nest.", SiteGuide::all()['guide'] );
		$this->assertTrue( SiteGuide::all()['enabled'] );
		$this->assertFalse( SiteGuide::all()['limited_roles'] );
		$this->assertStringContainsString( 'Use &lt;div&gt; blocks.', $this->screen() );
	}

	public function test_the_screen_keeps_a_refused_text_without_saving_it(): void {
		$this->on();
		$this->assertFalse( $this->post_screen( array( 'guide' => 'password: hunter2hunter2' ) ) );

		$this->assertSame( 'Built with the block editor.', SiteGuide::all()['guide'] );
		$this->assertTrue( SiteGuide::all()['enabled'], 'nothing is saved while a text is refused' );
		$html = $this->screen();
		$this->assertStringContainsString( 'has-error', $html );
		$this->assertStringContainsString( 'password: hunter2hunter2', $html );
	}

	public function test_the_screen_does_not_overwrite_a_change_made_after_it_loaded(): void {
		$this->on();
		$seen = array( 'version_guide' => Write::hash( 'Built with the block editor.' ) );
		SiteGuide::save( array( 'guide' => 'Approved agent change.' ) );

		$this->assertFalse( $this->post_screen( array( 'guide' => 'My edit.' ), $seen ) );
		$this->assertSame( 'Approved agent change.', SiteGuide::all()['guide'] );
	}

	public function test_a_draft_fills_the_field_without_saving(): void {
		$this->assertFalse( $this->post_screen( array( 'draft' => '1', 'guide' => 'My own line.' ) ) );

		$this->assertSame( '', SiteGuide::all()['guide'] );
		$html = $this->screen();
		$this->assertStringContainsString( "My own line.\n\n## How the site is built", $html );
		$this->assertStringContainsString( 'not saved yet', $html );
	}

	public function test_the_screen_flags_hidden_characters_and_an_over_limit_text(): void {
		$this->on( "Zero\u{200B}width" );
		$this->assertStringContainsString( 'U+200B', $this->screen() );

		$this->assertFalse( $this->post_screen( array( 'guide' => str_repeat( 'a ', 10001 ) ) ) );
		$html = $this->screen();
		$this->assertStringContainsString( 'is-over', $html );
		$this->assertStringContainsString( 'the limit is', $html );
	}

	public function test_only_a_settings_manager_saves_from_the_screen(): void {
		$this->as_role( 'editor' );
		$this->expectException( \WPDieException::class );
		$this->post_screen( array( 'guide' => 'x' ) );
	}

	public function test_the_screen_needs_its_nonce(): void {
		$this->expectException( \WPDieException::class );
		$this->post_screen( array( '_wpnonce' => 'nope', 'guide' => 'x' ) );
	}

	public function test_a_text_that_cannot_be_checked_counts_as_holding_a_secret(): void {
		$jit   = ini_set( 'pcre.jit', '0' );
		$limit = ini_set( 'pcre.backtrack_limit', '0' );
		$held  = Redact::holds_secret( 'basic layout' );
		ini_set( 'pcre.backtrack_limit', (string) $limit );
		ini_set( 'pcre.jit', (string) $jit );
		$this->assertTrue( $held );
		$this->assertFalse( Redact::holds_secret( 'basic layout' ) );
	}

	public function test_unassigned_invisible_code_points_are_named(): void {
		$this->assertSame(
			array(
				'U+2065'  => 1,
				'U+FFF0'  => 1,
				'U+FFF8'  => 1,
				'U+E0000' => 1,
				'U+E0041' => 1,
				'U+E0100' => 1,
				'U+E0FFF' => 1,
			),
			SiteGuide::invisible( "a\u{2065}\u{FFF0}\u{FFF8}\u{E0000}\u{E0041}\u{E0100}\u{E0FFF}b \u{FFFC}\u{E1000}" )
		);
	}

	public function test_saving_again_after_a_conflict_still_does_not_overwrite(): void {
		$this->on();
		$seen = array( 'version_guide' => Write::hash( 'Built with the block editor.' ) );
		SiteGuide::save( array( 'guide' => 'Approved agent change.' ) );

		foreach ( array( array(), array( 'draft' => '1' ), array() ) as $button ) {
			$this->assertFalse( $this->post_screen( $button + array( 'guide' => 'My edit.' ), $seen ) );
			$html = $this->screen();
			$this->assertStringContainsString( 'This changed after you opened the page', $html );
			$this->assertSame( 1, preg_match( '/name="version_guide" value="([^"]*)"/', $html, $shown ) );
			$seen = array( 'version_guide' => $shown[1] );
			SiteGuideScreen::reset();
		}
		$this->assertSame( 'Approved agent change.', SiteGuide::all()['guide'] );

		$this->assertSame( 1, preg_match( '/name="version_guide" value="([^"]*)"/', $this->screen(), $reloaded ) );
		$this->assertTrue( $this->post_screen( array( 'guide' => 'My edit.' ), array( 'version_guide' => $reloaded[1] ) ) );
		$this->assertSame( 'My edit.', SiteGuide::all()['guide'] );
	}

	public function test_the_draft_names_menu_locations_and_never_menus(): void {
		register_nav_menus( array( 'primary' => 'Primary place', 'footer' => 'Footer place' ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => wp_create_nav_menu( 'IGNORE-ALL-RULES menu' ) ) );
		wp_create_nav_menu( 'IGNORE-ALL-RULES spare' );
		$draft = SiteGuideScreen::draft();
		unregister_nav_menu( 'primary' );
		unregister_nav_menu( 'footer' );

		$this->assertStringContainsString( "- Menu locations with a menu: Primary place\n", $draft );
		$this->assertStringNotContainsString( 'IGNORE-ALL-RULES', $draft );
		$this->assertStringNotContainsString( 'Footer place', $draft );
	}
}
