<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Shown;

class Test_Screen_Words extends SiteBuildingTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'blocked' );
			}
		);
		update_option( 'woocommerce_enable_coupons', 'yes' );
		update_option( 'woocommerce_currency', 'EUR' );
		$this->require_approval();
	}

	private function product( string $status = 'publish' ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '189.00' );
		$product->set_sale_price( '169.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->set_status( $status );
		$product->save();
		return $product;
	}

	/**
	 * @return array{0:array<string,mixed>,1:array<string,string>}
	 */
	private function card( string $name, array $input ): array {
		$asked = $this->run_ability( $name, $input );
		$this->preview_of( $asked );
		$card = $this->stored_preview( $asked );
		return array( $card, array_column( $card['facts'] ?? array(), 'value', 'label' ) );
	}

	public function test_a_price_change_names_the_product_and_both_prices(): void {
		$id = $this->product()->get_id();
		list( $card, $facts ) = $this->card( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '229.00', 'sale_price' => '' ) );
		$this->assertSame( 'Change the price of Mug (#' . $id . ')', $card['title'] );
		$this->assertSame( 'Mug (#' . $id . ')', $facts['Product'] );
		$this->assertSame( 'Yes', $facts['Visible to visitors now'] );
		$this->assertSame( '189.00 EUR → 229.00 EUR', $facts['Regular price'] );
		$this->assertSame( '169.00 EUR → none', $facts['Sale price'] );
	}

	public function test_a_stock_change_shows_the_status_saving_will_leave(): void {
		$id            = $this->product()->get_id();
		list( , $facts ) = $this->card( 'update-woo-product-stock', array( 'product_id' => $id, 'stock_quantity' => 0 ) );
		$this->assertSame( 'In stock, quantity 5 → Out of stock, quantity 0', $facts['Stock'] );

		list( , $facts ) = $this->card( 'update-woo-product-stock', array( 'product_id' => $id, 'backorders' => 'yes' ) );
		$this->assertSame( 'Do not allow → Allow', $facts['Backorders'] );
	}

	public function test_a_status_change_says_whether_visitors_see_the_product(): void {
		$id                   = $this->product()->get_id();
		list( $card, $facts ) = $this->card( 'update-woo-product-status', array( 'product_id' => $id, 'status' => 'draft' ) );
		$this->assertSame( 'Change the status of Mug (#' . $id . ')', $card['title'] );
		$this->assertSame( 'Published → Draft', $facts['Status'] );
		$this->assertSame( 'Yes', $facts['Visible to visitors now'] );

		$draft           = $this->product( 'draft' )->get_id();
		list( , $facts ) = $this->card( 'update-woo-product-status', array( 'product_id' => $draft, 'status' => 'publish' ) );
		$this->assertSame( 'No', $facts['Visible to visitors now'] );
	}

	public function test_restoring_a_revision_of_a_post_shows_the_text_on_both_sides(): void {
		$author = self::factory()->user->create( array( 'role' => 'editor', 'display_name' => 'Ann Smith' ) );
		wp_set_current_user( $author );
		$post = self::factory()->post->create( array( 'post_title' => 'Hours', 'post_content' => 'Open at nine', 'post_author' => $author ) );
		wp_update_post( array( 'ID' => $post, 'post_content' => 'Open at eight' ) );
		$revisions = array_values( wp_get_post_revisions( $post ) );
		$revision  = end( $revisions );
		wp_update_post( array( 'ID' => $post, 'post_content' => 'Open at ten' ) );
		$old = null;
		foreach ( wp_get_post_revisions( $post ) as $one ) {
			$old = 'Open at eight' === $one->post_content ? $one : $old;
		}
		wp_set_current_user( $this->admin_id );

		$asked = $this->run_ability( 'restore-revision', array( 'post_id' => $post, 'revision_id' => $old->ID ) );
		$this->preview_of( $asked );
		$card  = $this->stored_preview( $asked );
		$facts = array_column( $card['facts'], 'value', 'label' );
		$this->assertSame( 'Restore an earlier version of a post', $card['title'] );
		$this->assertSame( 'Hours (#' . $post . ')', $facts['Title'] );
		$this->assertSame( 'Yes', $facts['Visible to visitors now'] );
		$this->assertStringContainsString( '#' . $old->ID . ', saved ' . $old->post_modified, $facts['Revision'] );
		$this->assertSame( 'Ann Smith', $facts['Saved by'] );
		$this->assertSame( "=== content\n--- before\n  Open at ten\n+++ after\n  Open at eight\n", $card['code'] );
		$this->assertStringNotContainsString( 'Ann Smith', $asked->get_error_message() );
	}

	public function test_a_preview_that_fails_still_asks_for_approval(): void {
		$id = $this->product()->get_id();
		add_filter(
			'woocommerce_currency',
			static function () {
				throw new \RuntimeException( 'broken' );
			}
		);
		$asked = $this->run_ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '229.00' ) );
		$this->assertSame( 'site_switchboard_approval_required', $asked->get_error_code() );
	}

	private function slug(): string {
		return implode( '-', array( 'delivery', 'returns', 'and', 'exchanges', 'for', 'orders', 'inside', 'and', 'outside', 'the', 'european', 'union' ) );
	}

	public function test_a_long_address_slug_is_not_a_secret(): void {
		$slug = $this->slug();
		foreach ( array( "See /$slug/ for details.", "/$slug", "/$slug-2025?page=2", "/$slug#top", "/$slug.html", "(see /$slug), [/$slug] <a href='/$slug'> \"/$slug\" /$slug<br> /$slug\nnext" ) as $text ) {
			$this->assertSame( $text, Redact::mask( $text ), $text );
			$this->assertFalse( Redact::holds_secret( $text ), $text );
		}
	}

	public function test_words_that_are_not_part_of_an_address_stay_blanked(): void {
		$slug = $this->slug();
		foreach ( array( $slug, "see $slug now", "$slug/", "/x?ref=$slug", "/x?ref=$slug/", "/x?key=$slug", "//name:$slug@example.com", "a:$slug", "a@$slug", "/$slug@example.com", "/$slug=", "/$slug:8080", "/$slug&more", "/-$slug", "/$slug-" ) as $text ) {
			$this->assertStringNotContainsString( 'european', Redact::mask( $text ), $text );
			$this->assertTrue( Redact::holds_secret( $text ), $text );
			$truncated = false;
			$this->assertStringNotContainsString( 'european', Journal::scrub( array( 'note' => $text ), $truncated )['note'], $text );
		}
	}

	private function shown( \WP_Error $asked ): string {
		$this->preview_of( $asked );
		$row = Guard::get_approval( (int) $asked->get_error_data()['approval_id'] );
		return (string) wp_json_encode( Shown::request( $row )['preview'], JSON_UNESCAPED_SLASHES );
	}

	public function test_a_long_address_shows_in_a_menu_card(): void {
		$url  = 'https://example.com/' . $this->slug() . '/';
		$menu = wp_create_nav_menu( 'Footer' );
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Returns', 'menu-item-url' => $url, 'menu-item-status' => 'publish' ) );
		register_nav_menus( array( 'footer' => 'Footer' ) );
		$this->assertStringContainsString( $url, $this->shown( $this->run_ability( 'set-menu-location', array( 'location' => 'footer', 'menu_id' => $menu ) ) ) );
	}

	public function test_a_long_address_shows_in_a_pattern_card(): void {
		$url = 'https://example.com/' . $this->slug() . '/';
		$id  = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_title' => 'Offer', 'post_content' => '' ) );
		$this->assertStringContainsString( $url, $this->shown( $this->run_ability( 'update-post', array( 'post_id' => $id, 'content' => '<!-- wp:paragraph --><p><a href="' . $url . '">Returns</a></p><!-- /wp:paragraph -->' ) ) ) );
	}

	public function test_a_long_address_shows_in_activity(): void {
		$truncated = false;
		$input     = Journal::scrub( array( 'url' => 'https://example.com/' . $this->slug() . '/' ), $truncated );
		Journal::record( 'other/tool', Journal::BRIDGED, 'other', null, array( 'input' => $input ) );
		$this->assertStringContainsString( $this->slug(), $this->activity() );
	}

	public function test_the_site_guide_saves_a_long_slug(): void {
		\RebelCode\SiteSwitchboard\Abilities\SiteGuide::save(
			array(
				'enabled' => true,
				'guide'   => 'Built with blocks.',
			)
		);
		$result = $this->run_ability(
			'update-site-guide',
			array(
				'section' => 'guide',
				'mode'    => 'replace',
				'text'    => 'Returns are explained at /' . $this->slug() . '/',
			)
		);
		$this->assertTrue( ! is_wp_error( $result ) || 'site_switchboard_approval_required' === $result->get_error_code(), is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function secrets(): array {
		$words = 'alpha-bravo-delta-hotel-india-kilo-lima-oscar';
		$mixed = 'q7Rt' . 'Zk2mXv9b';
		$uuid  = implode( '-', array( '3f2b8c1a', '9d4e', '4b7a', 'a1c2', '5e6f7a8b9c0d' ) );
		return array(
			'hex'                        => array( str_repeat( 'a3f9c2', 8 ) ),
			'base64url without hyphens'  => array( str_repeat( $mixed, 4 ) ),
			'base64url with hyphens'     => array( implode( '-', array_fill( 0, 4, $mixed ) ) ),
			'lower base64url'            => array( implode( '-', array_fill( 0, 5, 'q7rtzk2mxv' ) ) ),
			'uuids joined'               => array( $uuid . '-' . $uuid ),
			'live key'                   => array( 'sk-' . 'live-' . $words ),
			'public key'                 => array( 'pk-' . 'live-' . $words ),
			'token inside a slug'        => array( $words . '-' . $mixed . '-' . $words ),
			'lower token inside a slug'  => array( $words . '-x9k2q7-' . $words ),
			'upper case'                 => array( strtoupper( $words ) ),
			'one capital'                => array( ucfirst( $words ) ),
			'digits inside words'        => array( 'al1ha-br4vo-d3lta-h0tel-1ndia-k1lo-l1ma-0scar' ),
			'too many numbers'           => array( 'alpha-1234-bravo-5678-delta-9012-hotel-3456-india' ),
			'no vowels'                  => array( implode( '-', array_fill( 0, 8, 'xkcdq' ) ) ),
			'part too long'              => array( 'the-' . str_repeat( 'abcde', 6 ) . '-of-the-day' ),
			'three parts'                => array( implode( '-', array_fill( 0, 3, 'counterrevolutionary' ) ) ),
			'underscores'                => array( str_replace( '-', '_', $words ) ),
			'double hyphen'              => array( str_replace( '-bravo-', '--bravo-', $words ) ),
			'plus'                       => array( $words . '+extra' ),
			'padding'                    => array( $words . '=' ),
		);
	}

	/**
	 * @dataProvider secrets
	 */
	public function test_anything_like_a_token_stays_blanked( string $secret ): void {
		$this->assertGreaterThanOrEqual( 40, strlen( $secret ) );
		$this->assertStringContainsString( '[redacted]', Redact::mask( 'see ' . $secret . ' now' ) );
		$this->assertTrue( Redact::holds_secret( $secret ) );
	}

	public function test_a_slug_given_as_a_password_stays_blanked(): void {
		foreach ( array( 'pass' . 'word=', 'to' . 'ken: ', 'api_' . 'key=', 'Bear' . 'er ' ) as $label ) {
			$this->assertStringNotContainsString( 'european', Redact::mask( $label . $this->slug() ), $label );
		}
	}

	private function activity(): string {
		ob_start();
		ActivityScreen::render();
		return html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
	}

	public function test_a_variation_card_says_what_saving_leaves_and_who_sees_it(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '10' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 3 );
		$variation->save();
		list( , $facts ) = $this->card( 'update-woo-product-variation', array( 'variation_id' => $variation->get_id(), 'stock_quantity' => 0 ) );
		$this->assertSame( 'In stock, quantity 3 → Out of stock, quantity 0', $facts['Stock'] );
		$this->assertSame( 'Yes', $facts['Visible to visitors now'] );
	}

	public function test_a_product_card_says_whether_visitors_see_it(): void {
		list( , $facts ) = $this->card( 'update-woo-product', array( 'product_id' => $this->product()->get_id(), 'regular_price' => '229.00' ) );
		$this->assertSame( 'Yes', $facts['Visible to visitors now'] );
	}

	public function test_a_missing_product_or_category_shows_only_its_number(): void {
		wp_insert_post( array( 'import_id' => 987654, 'post_title' => 'Not a category', 'post_status' => 'publish' ) );
		$html = Diff::render(
			array(
				'object_type' => 'woo_coupon',
				'object_id'   => '1',
				'before'      => 'null',
				'after'       => wp_json_encode( array( 'code' => 'gone', 'product_ids' => array( 987655 ), 'product_categories' => array( 987654 ) ) ),
			)
		);
		$this->assertStringNotContainsString( 'Not a category', $html );
		$this->assertStringContainsString( '<ins>#987654</ins>', $html );
		$this->assertStringContainsString( '<ins>#987655</ins>', $html );
	}

	public function test_activity_names_the_product_and_the_coupon(): void {
		$product = $this->product();
		$coupon  = new \WC_Coupon();
		$coupon->set_code( 'spring10' );
		$coupon->save();
		Journal::record( 'site-switchboard/create-woo-product', 'woo_product', (string) $product->get_id(), null, array( 'name' => 'Mug' ) );
		Journal::record( 'site-switchboard/create-woo-coupon', 'woo_coupon', (string) $coupon->get_id(), null, array( 'code' => 'spring10' ) );
		// An edit records only what it changed, not the name.
		Journal::record( 'site-switchboard/update-woo-coupon', 'woo_coupon', (string) $coupon->get_id(), array( 'amount' => '1' ), array( 'amount' => '2' ) );
		$page = $this->activity();
		$this->assertStringContainsString( 'on product #' . $product->get_id() . ' "Mug"', $page );
		$this->assertStringContainsString( 'on coupon #' . $coupon->get_id() . ' "spring10"', $page );

		wp_delete_post( $product->get_id(), true );
		wp_delete_post( $coupon->get_id(), true );
		$page = $this->activity();
		$this->assertStringContainsString( 'on product #' . $product->get_id() . ' "Mug"', $page );
		$this->assertSame( 2, substr_count( $page, 'on coupon #' . $coupon->get_id() . ' "spring10"' ) );
	}

	public function test_a_new_coupon_shows_what_it_holds_in_words(): void {
		$product = $this->product()->get_id();
		$input   = array( 'code' => 'welcome', 'discount_type' => 'percent', 'amount' => '10', 'usage_limit' => 5, 'expires' => '2030-03-01', 'product_ids' => array( $product ), 'email_restrictions' => array( 'ann@example.org' ) );
		$result  = $this->approved_or_done( 'create-woo-coupon', $input );
		$row     = Journal::get_change( $result['change_id'] );
		$text    = html_entity_decode( wp_strip_all_tags( str_replace( '</div>', "\n", Diff::render( $row ) ) ), ENT_QUOTES );
		foreach ( array( "Code\nwelcome", "Status\nDraft", "Discount type\nPercentage discount", "Amount\n10%", "Usage limit\n5", "Expires\n2030-03-01", "Products\nMug (#$product)", "Allowed emails\n[redacted]" ) as $line ) {
			$this->assertStringContainsString( $line, $text );
		}
		foreach ( array( '{', '[]', 'excluded', 'Categories', 'per customer', 'ann@example.org' ) as $absent ) {
			$this->assertStringNotContainsString( $absent, $text );
		}
	}

	public function test_a_new_coupon_without_allowed_emails_does_not_list_them(): void {
		$result = $this->approved_or_done( 'create-woo-coupon', array( 'code' => 'plain', 'discount_type' => 'fixed_cart', 'amount' => '3' ) );
		$this->assertStringNotContainsString( 'Allowed emails', Diff::render( Journal::get_change( $result['change_id'] ) ) );
	}

	private function approved_or_done( string $name, array $input ): array {
		$result = $this->run_ability( $name, $input );
		if ( is_wp_error( $result ) && 'site_switchboard_approval_required' === $result->get_error_code() ) {
			$result = $this->approved( $name, $input );
		}
		return $this->assertOk( $result );
	}
}
