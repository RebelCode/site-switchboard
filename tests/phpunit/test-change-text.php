<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\ChangeText;
use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Schema;

class Test_Change_Text extends SiteBuildingTestCase {

	private const MARKERS = "=== content\n--- before\n  old\n+++ after (none)\n--- before (none)\n\n  +++ after\n";

	private function part( string $name, ?string $before, ?string $after ): array {
		return array(
			'name'   => $name,
			'before' => $before,
			'after'  => $after,
		);
	}

	public function round_trips(): array {
		return array(
			'one part'                => array( array( $this->part( 'title', 'Old', 'New' ) ) ),
			'several parts'           => array( array( $this->part( 'title', 'Old', 'New' ), $this->part( 'content', "a\n\nb\n", "\n a\n" ) ) ),
			'text like the markers'   => array( array( $this->part( 'content', self::MARKERS, '=== content' ), $this->part( 'title', '+++ after', '--- before (none)' ) ) ),
			'a side that is missing'  => array( array( $this->part( 'title', null, 'New' ), $this->part( 'content', 'Old', null ) ) ),
			'a side that is empty'    => array( array( $this->part( 'title', '', 'New' ), $this->part( 'content', 'Old', '' ) ) ),
			'text that says (none)'   => array( array( $this->part( 'title', '(none)', ' (none)' ) ) ),
			'a name like a marker'    => array( array( $this->part( '=== x --- before', 'a', 'b' ) ) ),
			'only blank lines'        => array( array( $this->part( 'content', "\n", "\n\n" ) ) ),
		);
	}

	/**
	 * @dataProvider round_trips
	 */
	public function test_the_parts_come_back_as_they_went_in( array $parts ): void {
		$code = ChangeText::join( array_map( static fn( $part ) => ChangeText::section( $part['name'], $part['before'], $part['after'] ), $parts ) );
		$this->assertSame( $parts, ChangeText::parse( $code ) );
	}

	public function test_windows_line_endings_come_back_as_line_feeds(): void {
		$this->assertSame( array( $this->part( 'content', "a\nb", "a\nc\n" ) ), ChangeText::parse( ChangeText::section( 'content', "a\r\nb", "a\rc\r\n" ) ) );
	}

	public function not_exact(): array {
		$good = "=== title\n--- before\n  Old\n+++ after\n  New\n";
		return array(
			'nothing'                       => array( '' ),
			'other text'                    => array( '{"a": 1}' ),
			'no final line break'           => array( rtrim( $good ) ),
			'text after the last part'      => array( $good . 'tail' ),
			'an unmarked line after it'     => array( $good . "tail\n" ),
			'a line before the first part'  => array( "\n" . $good ),
			'no after side'                 => array( "=== title\n--- before\n  Old\n" ),
			'no before side'                => array( "=== title\n+++ after\n  New\n" ),
			'sides the wrong way round'     => array( "=== title\n+++ after\n  New\n--- before\n  Old\n" ),
			'a line without its indent'     => array( "=== title\n--- before\nOld\n+++ after\n  New\n" ),
			'a carriage return in the text' => array( "=== title\n--- before\n  Old\r\n+++ after\n  New\n" ),
			'a carriage return in the name' => array( "=== ti\rtle\n--- before\n  Old\n+++ after\n  New\n" ),
			'one blank line for no text'    => array( "=== title\n--- before\n  \n+++ after\n  New\n" ),
			'text under a missing side'     => array( "=== title\n--- before (none)\n  Old\n+++ after\n  New\n" ),
			'a repeated side'               => array( $good . "+++ after\n  Newer\n" ),
		);
	}

	/**
	 * @dataProvider not_exact
	 */
	public function test_a_code_field_that_is_not_exactly_in_the_format_is_not_parsed( string $code ): void {
		$this->assertNull( ChangeText::parse( $code ) );
	}

	private function screen(): string {
		ob_start();
		ApprovalsScreen::render();
		return (string) ob_get_clean();
	}

	/**
	 * The approval card for a request whose preview holds this code.
	 */
	private function card_for( string $code, string $kind = 'template' ): string {
		global $wpdb;
		$held = $this->run_ability( 'create-template', array( 'slug' => 'page-card', 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) );
		$this->preview_of( $held );
		$wpdb->update( Schema::table( 'approvals' ), array( 'preview' => wp_json_encode( array( 'kind' => $kind, 'title' => 'Card', 'code' => $code ) ) ), array( 'id' => $held->get_error_data()['approval_id'] ) );
		return $this->screen();
	}

	private function sections( string $page ): string {
		$this->assertStringContainsString( 'site-switchboard-card is-wide', $page );
		$this->assertSame( 1, preg_match( '#site-switchboard-sections">(.*)<p class="site-switchboard-muted">#s', $page, $found ) );
		return $found[1];
	}

	/**
	 * @return array<int,string> The lines a diff shows as added or deleted, without markup.
	 */
	private function lines( string $html, string $kind ): array {
		preg_match_all( "#<td class=['\"]diff-{$kind}line['\"]>(.*?)</td>#s", $html, $found );
		return array_map( static fn( $line ) => html_entity_decode( trim( preg_replace( '/^(Added|Deleted): /', '', trim( wp_strip_all_tags( $line ) ) ) ), ENT_QUOTES ), $found[1] );
	}

	public function test_a_long_template_edit_shows_the_changed_lines_under_a_label(): void {
		$long = static fn( $word ) => implode( "\n\n", array_map( static fn( $i ) => "<!-- wp:paragraph -->\n<p>Line $i " . ( 50 === $i ? $word : 'stays' ) . "</p>\n<!-- /wp:paragraph -->", range( 1, 100 ) ) );
		$this->assertOk( $this->approved( 'create-template', array( 'slug' => 'page-long', 'title' => 'Long', 'content' => $long( 'first' ) ) ) );
		$this->preview_of( $this->run_ability( 'update-template', array( 'id' => $this->theme . '//page-long', 'title' => 'Longer', 'content' => $long( 'second' ) ) ) );

		$html = $this->sections( $this->screen() );
		$this->assertStringContainsString( 'site-switchboard-field-label">Title<', $html );
		$this->assertStringContainsString( '<del>Long</del>', $html );
		$this->assertStringContainsString( '<ins>Longer</ins>', $html );
		$this->assertStringContainsString( 'site-switchboard-field-label">Content<', $html );
		$this->assertSame( array( '<p>Line 50 first</p>' ), $this->lines( $html, 'deleted' ) );
		$this->assertSame( array( '<p>Line 50 second</p>' ), $this->lines( $html, 'added' ) );
		$this->assertStringContainsString( 'Complete text before and after', $html );
		$this->assertStringContainsString( 'Line 100 stays', $html, 'the complete text is still there' );
		$this->assertStringNotContainsString( '--- before', $html );
	}

	public function test_a_new_template_shows_every_line_as_added(): void {
		$content = implode( "\n", array_map( static fn( $i ) => "<!-- wp:paragraph -->\n<p>Line $i</p>\n<!-- /wp:paragraph -->", range( 1, 60 ) ) );
		$this->preview_of( $this->run_ability( 'create-template', array( 'slug' => 'page-new', 'title' => 'New page', 'content' => $content ) ) );
		$html = $this->sections( $this->screen() );
		$this->assertSame( 2, substr_count( $html, 'Not set before.' ) );
		$this->assertSame( explode( "\n", $content ), $this->lines( $html, 'added' ) );
		$this->assertSame( array(), $this->lines( $html, 'deleted' ) );
	}

	public function test_global_styles_show_each_path_once(): void {
		$css = implode( "\n", array_map( static fn( $i ) => ".promo-$i { margin: {$i}px }", range( 1, 60 ) ) );
		$this->preview_of( $this->run_ability( 'update-global-styles', array( 'css' => $css, 'styles' => array( 'color' => array( 'text' => '#111111' ), 'color.text' => '#222222' ) ) ) );
		$html = $this->sections( $this->screen() );
		$this->assertStringContainsString( 'site-switchboard-field-label">Additional CSS<', $html );
		$this->assertSame( explode( "\n", $css ), $this->lines( $html, 'added' ) );
		$this->assertStringContainsString( 'site-switchboard-field-label">styles.color.text<', $html );
		$this->assertStringContainsString( 'site-switchboard-field-label">styles[&quot;color.text&quot;]<', $html );
		$this->assertStringNotContainsString( 'cut here', $this->screen(), 'the short list is left out when every value is shown whole' );
	}

	public function test_a_synced_pattern_shows_the_changed_line(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Offer', 'post_content' => "<!-- wp:paragraph -->\n<p>Old offer</p>\n<!-- /wp:paragraph -->" ) );
		$this->require_approval();
		$this->preview_of( $this->run_ability( 'replace-in-post', array( 'post_id' => $id, 'find' => 'Old', 'replace' => 'Big' ) ) );
		$html = $this->sections( $this->screen() );
		$this->assertSame( array( '<p>Old offer</p>' ), $this->lines( $html, 'deleted' ) );
		$this->assertSame( array( '<p>Big offer</p>' ), $this->lines( $html, 'added' ) );
	}

	/**
	 * A change to one large pattern, waiting for approval.
	 */
	private function large_request( string $content ): int {
		$this->require_approval();
		$id    = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_title' => 'Offer', 'post_content' => "FIRST OLD\n" . str_repeat( "<p>old line</p>\n", 60000 ) . 'LAST OLD' ) );
		$asked = $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => $content ) );
		$this->preview_of( $asked );
		return (int) $asked->get_error_data()['approval_id'];
	}

	public function test_a_change_too_large_to_compare_shows_the_start_and_says_so(): void {
		$approval = $this->large_request( "FIRST NEW\n" . str_repeat( "<p>new line</p>\n", 60000 ) . 'LAST NEW' );
		$page     = $this->screen();
		$this->assertLessThan( 50000, strlen( $page ) );
		$this->assertStringContainsString( 'This change is too large to compare here: the request holds 3 MB.', $page );
		$this->assertStringContainsString( 'You see only part of each text.', $page );
		$this->assertStringContainsString( 'FIRST OLD', $page );
		$this->assertStringContainsString( 'FIRST NEW', $page );
		$this->assertSame( 3, substr_count( $page, '[cut here, ' ), 'both sides and the input' );
		$this->assertStringContainsString( 'Start of the input', $page );
		foreach ( array( 'LAST OLD', 'LAST NEW', 'Full input', 'Complete text', 'diff-addedline' ) as $complete ) {
			$this->assertStringNotContainsString( $complete, $page );
		}
		$this->assertStringContainsString( 'value="approve"', $page );
		$this->assertStringContainsString( 'value="reject"', $page );
		$this->assertStringContainsString( 'site_switchboard_whole=' . $approval, $page );
	}

	public function test_the_full_text_of_a_large_change_opens_for_that_card_only(): void {
		$first  = $this->large_request( "FIRST NEW\n" . str_repeat( "<p>new line</p>\n", 60000 ) . 'LAST NEW' );
		$second = $this->large_request( "SECOND NEW\n" . str_repeat( "<p>new line</p>\n", 60000 ) . 'LAST SECOND' );

		$_GET['site_switchboard_whole'] = (string) $first;
		$page                           = $this->screen();
		unset( $_GET['site_switchboard_whole'] );
		$this->assertSame( 2, substr_count( $page, 'LAST NEW' ), 'the text after and the input' );
		$this->assertStringContainsString( 'LAST OLD', $page );
		$this->assertStringContainsString( 'too large to compare here', $page );
		$this->assertStringNotContainsString( 'LAST SECOND', $page );
		$this->assertStringNotContainsString( 'site_switchboard_whole=' . $first . '&', $page );
		$this->assertStringContainsString( 'site_switchboard_whole=' . $second, $page );
	}

	/**
	 * A large card whose stored preview is replaced by the given one.
	 */
	private function large_card( array $preview ): string {
		global $wpdb;
		$approval = $this->large_request( 'x' );
		$preview += array( 'kind' => 'post', 'title' => 'Card', 'facts' => array() );
		$wpdb->update( Schema::table( 'approvals' ), array( 'preview' => wp_json_encode( $preview ) ), array( 'id' => $approval ) );
		return $this->screen();
	}

	public function test_a_cut_comparison_starts_just_before_the_first_difference(): void {
		$lead = str_repeat( 'é', 3000 );
		$fill = str_repeat( 'word ', 90000 );
		$page = $this->large_card( array( 'code' => ChangeText::section( 'content', $lead . 'OLD PRICE ' . $fill, $lead . 'NEW PRICE ' . $fill ) ) );
		$this->assertStringContainsString( '…' . str_repeat( 'é', 100 ) . 'OLD PRICE ', $page );
		$this->assertStringContainsString( '…' . str_repeat( 'é', 100 ) . 'NEW PRICE ', $page );
		$this->assertStringContainsString( 'Starts 2,900 characters in, just before the first difference.', $page );
		$this->assertStringNotContainsString( 'differ further on', $page );
		$this->assertStringContainsString( 'You see only part of each text.', $page );
		$this->assertStringContainsString( 'Show the full text', $page );
	}

	public function test_a_cut_comparison_says_when_there_is_more_further_on(): void {
		$fill = str_repeat( 'word ', 90000 );
		$page = $this->large_card( array( 'code' => ChangeText::section( 'content', 'one ' . $fill . 'old end', 'two ' . $fill . 'new end' ) ) );
		$this->assertStringContainsString( 'The two also differ further on, past what is shown.', $page );
		$this->assertStringNotContainsString( 'characters in', $page );
	}

	public function test_a_cut_change_of_site_guide_text_shows_the_difference_on_both_sides(): void {
		$guide = new \ReflectionClass( \RebelCode\SiteSwitchboard\Abilities\SiteGuide::class );
		$fill  = str_repeat( 'word ', 90000 );
		$page  = $this->large_card( array( 'kind' => $guide->getConstant( 'KIND' ), 'code' => $fill . 'OLD RULE' . $guide->getConstant( 'SPLIT' ) . $fill . 'NEW RULE' ) );
		$this->assertStringContainsString( 'OLD RULE', $page );
		$this->assertStringContainsString( 'NEW RULE', $page );
	}

	public function test_a_long_fact_with_both_values_shows_where_they_differ(): void {
		$same = str_repeat( 'word ', 90000 );
		$page = $this->large_card( array( 'facts' => array( array( 'Allowed addresses', $same . 'ann → ' . $same . 'bob' ) ) ) );
		$this->assertMatchesRegularExpression( '/word ann → …[^<]*word bob \(Starts/u', $page );
	}

	public function test_long_lists_and_facts_on_a_large_card_are_cut_and_counted(): void {
		global $wpdb;
		$approval = $this->large_request( 'x' );
		$preview  = array(
			'kind'  => 'elementor',
			'title' => 'Card',
			'facts' => array( array( 'Long fact', str_repeat( 'word ', 90000 ) . 'LAST FACT' ) ),
			'lists' => array( array( 'Changes', array_map( static fn( $i ) => "entry number $i", range( 1, 25 ) ) ) ),
		);
		$wpdb->update( Schema::table( 'approvals' ), array( 'preview' => wp_json_encode( $preview ) ), array( 'id' => $approval ) );
		$page = $this->screen();
		$this->assertStringNotContainsString( 'LAST FACT', $page );
		$this->assertStringContainsString( 'entry number 10<', $page );
		$this->assertStringNotContainsString( 'entry number 11<', $page );
		$this->assertStringContainsString( 'and 15 more', $page );
	}

	public function test_an_ordinary_page_is_still_compared_line_by_line(): void {
		$content = static fn( $word ) => implode( "\n", array_map( static fn( $i ) => "<!-- wp:paragraph --><p>Line $i " . ( 50 === $i ? $word : 'stays' ) . ' as it is written here</p><!-- /wp:paragraph -->', range( 1, 300 ) ) );
		$this->require_approval();
		$id = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_content' => $content( 'first' ) ) );
		$this->preview_of( $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => $content( 'second' ) ) ) );
		$page = $this->screen();
		$this->assertStringContainsString( 'diff-addedline', $page );
		$this->assertStringContainsString( 'Full input', $page );
		$this->assertStringNotContainsString( 'too large to compare', $page );
	}

	public function test_a_missing_side_and_an_empty_one_read_differently(): void {
		$missing = $this->sections( $this->card_for( ChangeText::section( 'title', null, 'New' ) . ChangeText::section( 'content', 'Old', null ) ) );
		$this->assertStringContainsString( 'Not set before.', $missing );
		$this->assertStringContainsString( 'Not set after.', $missing );
		$this->assertStringNotContainsString( 'Empty', $missing );
	}

	public function test_an_empty_side_says_so(): void {
		$empty = $this->sections( $this->card_for( ChangeText::section( 'title', '', 'New' ) . ChangeText::section( 'content', 'Old', '' ) . ChangeText::section( 'description', null, '' ) ) );
		$this->assertStringContainsString( 'Empty before.', $empty );
		$this->assertStringContainsString( 'Empty after.', $empty );
		$this->assertStringContainsString( 'Not set before. Empty after.', $empty );
	}

	public function test_text_like_the_markers_stays_text(): void {
		$html = $this->sections( $this->card_for( ChangeText::section( 'content', 'Old text', self::MARKERS . "=== title\n--- before (none)\n+++ after\n  Harmless" ) ) );
		$this->assertSame( 1, substr_count( $html, 'site-switchboard-field-label' ) );
		$this->assertContains( '=== title', $this->lines( $html, 'added' ) );
		$this->assertContains( '--- before (none)', $this->lines( $html, 'added' ) );
	}

	public function test_a_code_field_that_does_not_parse_is_shown_as_it_is(): void {
		$code = ChangeText::section( 'content', 'Old', 'New' ) . "left <b>over</b>\n";
		$page = $this->card_for( $code );
		$this->assertStringContainsString( '<pre class="site-switchboard-preview-code">' . esc_html( $code ) . '</pre>', $page );
		$this->assertStringNotContainsString( 'site-switchboard-sections', $page );
	}

	public function long_lines(): array {
		$css = implode( '', array_map( static fn( $i ) => ".a$i{margin:0 auto}", range( 1, 3000 ) ) );
		return array(
			'one change in the middle'      => array( $css, str_replace( '.a1500{', '.b1500{', $css ), 'a', 'b' ),
			'a change at both ends'         => array( "first $css last", "start $css end", null, null ),
			'added at the end'              => array( $css, "$css.new{color:red}", '', '.new{color:red}' ),
			'characters of several bytes'   => array( str_repeat( '日 é ', 900 ) . 'é' . str_repeat( ' 日', 900 ), str_repeat( '日 é ', 900 ) . 'è' . str_repeat( ' 日', 900 ), 'é', 'è' ),
			'two long lines among others'   => array( "a\n$css\nb", "c\n$css .z{}\nd", null, null ),
		);
	}

	/**
	 * @dataProvider long_lines
	 */
	public function test_a_very_long_line_is_shown_whole_on_both_sides( string $old, string $new, ?string $removed, ?string $added ): void {
		$html = Diff::text_row( 'CSS', $old, $new );
		$this->assertSame( explode( "\n", $old ), $this->lines( $html, 'deleted' ) );
		$this->assertSame( explode( "\n", $new ), $this->lines( $html, 'added' ) );
		if ( null !== $added ) {
			$this->assertStringContainsString( "<del>$removed</del>", $html );
			$this->assertStringContainsString( "<ins>$added</ins>", $html );
		}
	}

	public function test_a_change_of_line_endings_only_says_so(): void {
		$this->assertStringContainsString( 'Only the line endings differ.', $this->sections( $this->card_for( ChangeText::section( 'content', "a\r\nb", "a\nb" ) ) ) );
	}

	public function test_characters_that_draw_nothing_are_written_out(): void {
		$this->assertStringContainsString( 'Pay[U+200B]ment[U+202E]', $this->sections( $this->card_for( ChangeText::section( 'title', 'Payment', "Pay\u{200B}ment\u{202E}" ) ) ) );
	}

	public function test_markup_in_a_name_or_a_value_is_escaped(): void {
		$evil = '<img src=x onerror=alert(1)>';
		$html = $this->card_for( ChangeText::section( $evil, $evil, "$evil more" ) . ChangeText::section( 'content', "$evil\nand a second line", "$evil\nand <script>alert(2)</script>" ) );
		$this->sections( $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&lt;img src=x', $html );
		$this->assertStringContainsString( 'alert(2)', $html );
	}

	public function test_a_secret_in_a_part_stays_hidden_with_the_notice(): void {
		$old  = 'sk_live_' . 'abcdefgh12345678';
		$new  = 'sk_live_' . 'zyxwvuts87654321';
		$page = $this->card_for( ChangeText::section( 'title', 'Old', 'New' ) . ChangeText::section( 'content', $old, $new ) );
		$html = $this->sections( $page );
		$this->assertStringNotContainsString( $old, $page );
		$this->assertStringNotContainsString( $new, $page );
		$this->assertStringContainsString( 'What changes here is hidden.', $html );
		$this->assertStringNotContainsString( 'line endings', $html );
		$this->assertStringContainsString( 'Part of this request is hidden', $page );
	}

	public function test_a_kept_text_with_a_hidden_part_still_shows_the_rest(): void {
		$key  = 'sk_live_' . 'abcdefgh12345678';
		$html = $this->sections( $this->card_for( ChangeText::kept( 'content', "Lovely guide\n" . $key ) ) );
		$this->assertStringContainsString( 'Content (partly hidden)', $html );
		$this->assertStringContainsString( 'Lovely guide', $html );
		$this->assertStringNotContainsString( $key, $html );
	}

	public function test_a_one_line_change_has_no_line_number(): void {
		$long = str_repeat( 'word ', 20 );
		$this->assertStringNotContainsString( 'From line', $this->sections( $this->card_for( ChangeText::section( 'title', $long . 'old', $long . 'new' ) ) ) );
		$this->assertStringContainsString( 'From line', $this->sections( $this->card_for( ChangeText::section( 'content', "a\nold", "a\nnew" ) ) ) );
	}

	public function test_a_secret_that_runs_over_a_marker_does_not_join_two_parts(): void {
		$page = $this->card_for( ChangeText::section( 'title', 'Old', "New -----BEGIN PRIVATE KEY-----" ) . ChangeText::section( 'content', 'Kept text', "-----END PRIVATE KEY-----\nHostile text" ) );
		$this->assertStringContainsString( 'Part of this request is hidden', $page );
		$this->assertStringNotContainsString( 'site-switchboard-sections', $page );
		$this->assertStringContainsString( '<pre class="site-switchboard-preview-code">', $page );
	}
}
