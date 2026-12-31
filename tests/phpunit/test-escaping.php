<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Approvals\Endpoint;
use RebelCode\SiteSwitchboard\Packs\Packs;

class Test_Escaping extends TestCase {

	private function option_change( string $before, string $after ): array {
		return array(
			'object_type' => 'option',
			'object_id'   => 'blogname',
			'before'      => wp_json_encode( array( 'exists' => true, 'value' => $before ) ),
			'after'       => wp_json_encode( array( 'exists' => true, 'value' => $after ) ),
		);
	}

	public function test_a_translated_diff_heading_with_markup_is_escaped(): void {
		$translate = static function ( $translation, $text ) {
			return in_array( $text, array( 'Before', 'After' ), true ) ? '<img src=x onerror=alert(1)>' . $text : $translation;
		};
		add_filter( 'gettext', $translate, 10, 2 );
		$html = Diff::render( $this->option_change( 'The first long line of text that is well over fifty characters', 'The second long line of text that is also well over fifty characters' ) );
		remove_filter( 'gettext', $translate, 10 );

		$this->assertStringContainsString( 'diff', $html, 'the long values went through wp_text_diff' );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( '&lt;img src=x', $html );
	}

	public function test_a_script_tag_in_a_diffed_value_does_not_survive_the_output_filter(): void {
		$old  = 'Plain old value that is long enough to need the full side by side diff view';
		$new  = 'Plain new value <script>alert(1)</script><img src=x onerror=alert(2)> that is long enough to need the full diff view';
		$html = wp_kses( Diff::render( $this->option_change( $old, $new ) ), Diff::allowed_html() );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'onerror=alert(2)>', $html );
		$this->assertStringContainsString( '<table class="diff is-split-view"', $html, 'the diff table markup is kept' );
		$this->assertStringContainsString( '<ins', $html );
		$this->assertStringContainsString( '<del', $html );
	}

	public function test_the_approval_page_keeps_its_markup_through_the_output_filter(): void {
		$page = array(
			'code'     => 200,
			'state'    => 'confirm',
			'title'    => 'Approve <b>this</b>',
			'message'  => 'Message',
			'approval' => null,
			'form'     => array(
				'k'        => '1.abc',
				'decision' => 'approve',
				'nonce'    => 'abc123',
				'label'    => 'Approve',
			),
			'link'     => 'https://example.com/wp-admin/',
			'redirect' => '',
		);
		$method = new \ReflectionMethod( Endpoint::class, 'allowed_html' );
		$method->setAccessible( true );
		$html = wp_kses( Endpoint::render( $page ), $method->invoke( null ) );

		// WordPress 7.2 sorts attributes by name.
		$this->assertMatchesRegularExpression( '/<meta (?=[^>]*name="robots")(?=[^>]*content="noindex, nofollow")[^>]*>/', $html );
		$this->assertStringContainsString( 'approval.css', $html );
		$this->assertMatchesRegularExpression( '/<form [^>]*method="post"/', $html );
		$this->assertMatchesRegularExpression( '/<input (?=[^>]*name="_wpnonce")(?=[^>]*value="abc123")[^>]*>/', $html );
		$this->assertStringContainsString( 'Approve &lt;b&gt;this&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_the_database_search_and_replace_abilities_are_not_registered(): void {
		$this->assertFalse( wp_has_ability( 'site-switchboard/search-replace-preview' ) );
		$this->assertFalse( wp_has_ability( 'site-switchboard/search-replace-run' ) );
		$this->assertNull( Packs::get( 'swapline' ) );
		foreach ( wp_get_abilities() as $name => $ability ) {
			$this->assertStringNotContainsString( 'search-replace', (string) $name );
		}
	}
}
