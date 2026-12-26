<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Preview;

class Test_Addon_Preview extends AddonTestCase {

	private const TOOL = 'site-switchboard/shop-connect';

	public function set_up(): void {
		parent::set_up();
		$this->register( 'shop/connect', array( 'label' => 'Connect the shop', 'description' => 'Links the shop to its provider.' ) );
		$this->register_tool( self::TOOL );
		add_filter(
			'site_switchboard_preview_source',
			static fn( $source, $ability ) => self::TOOL === $ability ? 'shop/connect' : $source,
			10,
			2
		);
	}

	private function ask( array $input ): int {
		try {
			Guard::check( self::TOOL, $input, true );
		} catch ( GuardException $e ) {
			return (int) $e->approval_id();
		}
		$this->fail( 'the call should wait for approval' );
	}

	private function screen(): string {
		ob_start();
		ApprovalsScreen::render();
		return (string) ob_get_clean();
	}

	public function test_a_tool_can_show_the_preview_of_the_ability_it_runs(): void {
		$row     = Guard::get_approval( $this->ask( array( 'id' => 1 ) ) );
		$preview = Preview::decode( (string) $row['preview'] );

		$this->assertSame( 'Connect the shop', $preview['title'] );
		$facts = array_column( $preview['facts'], 'value', 'label' );
		$this->assertSame( 'shop', $facts['Plugin'] );
		$this->assertSame( 'Links the shop to its provider.', $facts['Description'] );
		$this->assertStringContainsString( 'can\'t be undone', $facts['Undo'] );
	}

	public function test_the_card_and_the_history_show_no_secrets(): void {
		$input = array( 'account' => 'main-store', 'api_key' => 'plain-thing-1', 'settings' => array( 'option' => 'smtp_password', 'value' => 'plain-thing-2' ) );
		$id    = $this->ask( $input );

		$card = $this->screen();
		$this->assertStringContainsString( 'Input, partly hidden', $card );
		$this->assertStringContainsString( 'main-store', $card );
		$this->assertStringNotContainsString( 'plain-thing', $card );

		Guard::decide( $id, Guard::STATUS_REJECTED, $this->admin_id );
		$_GET['tab'] = 'history';
		$history     = $this->screen();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'main-store', $history );
		$this->assertStringNotContainsString( 'plain-thing', $history );
	}

	public function test_a_card_without_a_preview_shows_no_secrets(): void {
		global $wpdb;
		$this->ask( array( 'api_key' => 'plain-thing-1' ) );
		$wpdb->query( 'UPDATE `' . \RebelCode\SiteSwitchboard\Schema::table( 'approvals' ) . "` SET preview = ''" );

		$card = $this->screen();
		$this->assertStringContainsString( 'site-switchboard-summary', $card );
		$this->assertStringNotContainsString( 'plain-thing', $card );
	}

	public function test_the_approved_call_still_matches_its_full_input(): void {
		$input = array( 'api_key' => 'plain-thing-1' );
		Guard::decide( $this->ask( $input ), Guard::STATUS_APPROVED, $this->admin_id );
		Guard::check( self::TOOL, $input, true );
		$this->assertSame( 1, $this->count_rows( 'approvals', "status = 'executed'" ) );
	}
}
