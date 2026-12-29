<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\ApprovalsScreen;
use RebelCode\SiteSwitchboard\Safety\Guard;

class Test_Write_Preview extends SiteBuildingTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->require_approval();
	}

	private function draft( array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_status'  => 'draft',
				'post_title'   => 'Summer sale',
				'post_content' => 'Everything half price',
				'post_excerpt' => 'Sale news',
			)
		);
	}

	/**
	 * Asks for the call, checks the card, approves it, changes one thing the
	 * card shows and expects the same call to be asked for again.
	 */
	private function card( string $name, array $input, ?callable $change = null ): array {
		$asked = $this->run_ability( $name, $input );
		$this->preview_of( $asked );
		$card = $this->stored_preview( $asked );
		if ( null !== $change ) {
			$this->assertTrue( Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
			$change();
			$again = $this->run_ability( $name, $input );
			$this->preview_of( $again );
			$this->assertNotSame( $asked->get_error_data()['approval_id'], $again->get_error_data()['approval_id'] );
		}
		return $card;
	}

	private static function facts( array $card ): array {
		return array_column( $card['facts'], 'value', 'label' );
	}

	private static function kept( string $name, string $text ): string {
		return \RebelCode\SiteSwitchboard\Abilities\ChangeText::kept( $name, $text );
	}

	private static function part( string $name, ?string $before, ?string $after ): string {
		return \RebelCode\SiteSwitchboard\Abilities\ChangeText::section( $name, $before, $after );
	}

	public function test_publishing_a_post_shows_everything_that_goes_live(): void {
		$id   = $this->draft();
		$card = $this->card(
			'update-post',
			array( 'post_id' => $id, 'status' => 'publish' ),
			static function () use ( $id ): void {
				update_post_meta( $id, '_thumbnail_id', 99 );
			}
		);
		$this->assertSame( 'Summer sale (#' . $id . ')', self::facts( $card )['Title'] );
		$this->assertSame( 'Post', self::facts( $card )['Type'] );
		$this->assertSame( 'Draft', self::facts( $card )['Status'] );
		$this->assertSame( 'No', self::facts( $card )['Visible to visitors now'] );
		$this->assertSame( 'Publish a post, so visitors see it', $card['title'] );
		$this->assertStringContainsString( self::part( 'status', 'Draft', 'Published' ), $card['code'] );
		$this->assertStringContainsString( self::kept( 'Title that goes live', 'Summer sale' ), $card['code'] );
		$this->assertStringContainsString( self::kept( 'Content that goes live', 'Everything half price' ), $card['code'] );
		$this->assertStringContainsString( self::kept( 'Excerpt that goes live', 'Sale news' ), $card['code'] );
	}

	public function test_a_private_post_made_public_is_asked_again_when_its_text_changes(): void {
		global $wpdb;
		$id = $this->draft( array( 'post_status' => 'private' ) );
		$this->card(
			'update-post',
			array( 'post_id' => $id, 'status' => 'publish' ),
			static function () use ( $wpdb, $id ): void {
				$wpdb->update( $wpdb->posts, array( 'post_content' => 'Changed behind its back' ), array( 'ID' => $id ) );
				clean_post_cache( $id );
			}
		);
	}

	public function test_an_edit_to_a_live_post_shows_fields_terms_and_custom_fields(): void {
		$id  = $this->draft( array( 'post_status' => 'publish' ) );
		$old = self::factory()->category->create( array( 'name' => 'Old news' ) );
		$new = self::factory()->category->create( array( 'name' => 'Offers' ) );
		wp_set_post_categories( $id, array( $old ) );
		update_post_meta( $id, 'phone_line', 'Call Ann' );
		update_post_meta( $id, 'service', array( 'name' => 'Maps' ) );
		$card = $this->card(
			'update-post',
			array(
				'post_id' => $id,
				'title'   => 'Winter sale',
				'meta'    => array( 'phone_line' => 'Call Bob', 'service' => array( 'name' => 'Mail', 'api_key' => 'plain words' ) ),
				'terms'   => array( 'category' => array( $new ) ),
			),
			static function () use ( $old ): void {
				wp_update_term( $old, 'category', array( 'name' => 'Older news' ) );
			}
		);
		$this->assertSame( 'Yes', self::facts( $card )['Visible to visitors now'] );
		$this->assertStringContainsString( self::part( 'title', 'Summer sale', 'Winter sale' ), $card['code'] );
		$this->assertStringContainsString( self::part( 'Custom field phone_line', 'Call Ann', 'Call Bob' ), $card['code'] );
		$this->assertStringContainsString( self::part( 'Categories', 'Old news', 'Offers' ), $card['code'] );
		$this->assertStringContainsString( '"name": "Mail"', $card['code'] );
		$this->assertStringNotContainsString( 'plain words', $card['code'] );
		$this->assertStringNotContainsString( 'that goes live', $card['code'] );
	}

	public function test_replacing_text_shows_the_field_before_and_after(): void {
		$id   = $this->draft( array( 'post_status' => 'publish' ) );
		$card = $this->card( 'replace-in-post', array( 'post_id' => $id, 'find' => 'half', 'replace' => 'full' ) );
		$this->assertStringContainsString( self::part( 'content', 'Everything half price', 'Everything full price' ), $card['code'] );
	}

	public function test_publishing_a_new_post_shows_its_text(): void {
		$card = $this->card( 'create-post', array( 'title' => 'Hello', 'content' => 'First words', 'status' => 'publish' ) );
		$this->assertSame( 'Yes', self::facts( $card )['Visible to visitors'] );
		$this->assertSame( 'Published', self::facts( $card )['Status'] );
		$this->assertStringContainsString( self::part( 'content', null, 'First words' ), $card['code'] );
	}

	private function comment( array $args = array() ): int {
		return self::factory()->comment->create(
			$args + array(
				'comment_post_ID'  => $this->draft( array( 'post_status' => 'publish' ) ),
				'comment_author'   => 'Ann Borg',
				'comment_content'  => 'Great shop',
				'comment_approved' => '0',
			)
		);
	}

	public function test_approving_a_comment_shows_the_text_that_goes_public(): void {
		$id   = $this->comment();
		$card = $this->card(
			'moderate-comment',
			array( 'comment_id' => $id, 'action' => 'approve' ),
			static function () use ( $id ): void {
				wp_update_comment( array( 'comment_ID' => $id, 'comment_content' => 'Buy pills' ) );
			}
		);
		$this->assertStringStartsWith( 'Summer sale (#', self::facts( $card )['On'] );
		$this->assertSame( 'Pending', self::facts( $card )['Status'] );
		$this->assertSame( 'Approved', self::facts( $card )['Status after'] );
		$this->assertStringContainsString( self::kept( 'Text that goes live', 'Great shop' ), $card['code'] );
	}

	public function test_a_comment_card_is_bound_to_the_post_it_names(): void {
		$id = $this->comment( array( 'comment_approved' => '1' ) );
		$on = (int) get_comment( $id )->comment_post_ID;
		$card = $this->card(
			'moderate-comment',
			array( 'comment_id' => $id, 'action' => 'spam' ),
			static function () use ( $on ): void {
				wp_update_post( array( 'ID' => $on, 'post_title' => 'Another page' ) );
			}
		);
		$this->assertStringContainsString( self::kept( 'Comment text, unchanged', 'Great shop' ), $card['code'] );
	}

	public function test_editing_a_comment_shows_the_text_before_and_after(): void {
		$card = $this->card( 'update-comment', array( 'comment_id' => $this->comment( array( 'comment_approved' => '1' ) ), 'content' => 'Great shop!', 'status' => 'trash' ) );
		$this->assertStringContainsString( self::part( 'Comment text', 'Great shop', 'Great shop!' ), $card['code'] );
		$this->assertSame( 'Trash', self::facts( $card )['Status after'] );
	}

	public function test_contact_details_are_on_the_card_only(): void {
		$id    = $this->comment( array( 'comment_content' => 'Write to zed@example.org' ) );
		$asked = $this->run_ability( 'moderate-comment', array( 'comment_id' => $id, 'action' => 'approve' ) );
		$this->preview_of( $asked );
		$this->assertOnlyTheCardShows( array( 'zed@example.org' ), $asked );
		$post  = $this->draft( array( 'post_title' => 'Ask amy@example.org' ) );
		$asked = $this->run_ability( 'update-post', array( 'post_id' => $post, 'status' => 'publish' ) );
		$this->preview_of( $asked );
		$this->assertOnlyTheCardShows( array( 'amy@example.org' ), $asked );
	}

	private function menu(): array {
		register_nav_menus( array( 'primary' => 'Main menu' ) );
		$menu = wp_create_nav_menu( 'Top links' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Shop', 'menu-item-url' => 'https://example.org/shop', 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
		return array( $menu, $item );
	}

	public function test_menu_cards_name_the_menu_the_place_and_the_link(): void {
		list( $menu, $item ) = $this->menu();
		$card                = $this->card(
			'update-menu-item',
			array( 'menu_item_id' => $item, 'url' => 'https://example.org/sale' ),
			static function () use ( $menu ): void {
				wp_update_term( $menu, 'nav_menu', array( 'name' => 'Header links' ) );
			}
		);
		$this->assertSame( 'Top links', self::facts( $card )['Menu'] );
		$this->assertSame( 'Main menu', self::facts( $card )['Where it is shown'] );
		$this->assertStringContainsString( self::kept( 'Title, unchanged', 'Shop' ), $card['code'] );
		$this->assertStringContainsString( self::part( 'Link', 'https://example.org/shop', 'https://example.org/sale' ), $card['code'] );

		$card = $this->card(
			'delete-menu-item',
			array( 'menu_item_id' => $item ),
			static function (): void {
				set_theme_mod( 'nav_menu_locations', array() );
			}
		);
		$this->assertStringContainsString( self::part( 'Title', 'Shop', null ), $card['code'] );

		$card = $this->card( 'add-menu-item', array( 'menu_id' => $menu, 'title' => 'Blog', 'url' => 'https://example.org/blog' ) );
		$this->assertStringContainsString( self::part( 'Link', null, 'https://example.org/blog' ), $card['code'] );
	}

	public function test_term_cards_show_before_and_after(): void {
		$id   = self::factory()->category->create( array( 'name' => 'Offers' ) );
		$card = $this->card(
			'update-term',
			array( 'term_id' => $id, 'taxonomy' => 'category', 'name' => 'Deals' ),
			static function () use ( $id ): void {
				wp_update_term( $id, 'category', array( 'slug' => 'moved' ) );
			}
		);
		$this->assertStringContainsString( self::part( 'Name', 'Offers', 'Deals' ), $card['code'] );
		$card = $this->card( 'create-term', array( 'taxonomy' => 'category', 'name' => 'Fresh' ) );
		$this->assertStringContainsString( self::part( 'Name', null, 'Fresh' ), $card['code'] );
	}

	public function test_the_settings_card_shows_before_and_after(): void {
		update_option( 'blogname', 'Old shop' );
		$card = $this->card(
			'update-settings',
			array( 'blogname' => 'New shop' ),
			static function (): void {
				update_option( 'blogname', 'Third name' );
			}
		);
		$this->assertStringContainsString( self::part( 'Site title', 'Old shop', 'New shop' ), $card['code'] );
	}

	public function test_writes_that_only_ask_in_ask_everything_mode_have_cards_too(): void {
		$id      = $this->draft();
		$trashed = $this->draft();
		wp_trash_post( $trashed );
		$file = self::factory()->attachment->create( array( 'post_title' => 'Logo' ) );
		$this->assertNotWPError( $this->run_ability( 'update-media', array( 'media_id' => $file, 'title' => 'Logo 2' ) ), 'control: does not ask by default' );
		$this->assertNotWPError( $this->run_ability( 'update-post', array( 'post_id' => $id, 'title' => 'Draft title' ) ), 'a draft edit still does not ask' );

		$repository = \RebelCode\SiteSwitchboard\Profiles\Repository::class;
		\RebelCode\SiteSwitchboard\Profiles\Profiles::activate( $repository::get( $repository::create( array( 'name' => 'Careful', 'approval_mode' => 'ask-all-writes' ) ) ) );
		foreach ( array(
			'update-media'          => array( 'media_id' => $file, 'alt' => 'Our logo' ),
			'restore-post'          => array( 'post_id' => $trashed ),
			'create-menu'           => array( 'name' => 'Footer' ),
			'upload-media'          => array( 'filename' => 'a.png', 'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ),
			'create-upload-url'     => array( 'title' => 'Brochure' ),
		) as $name => $input ) {
			$this->assertNotSame( '', $this->card( $name, $input )['title'] ?? '', $name );
		}
	}

	public function test_custom_fields_of_a_field_group_are_shown_before_and_after(): void {
		acf_add_local_field_group(
			array(
				'key'      => 'group_write_preview',
				'title'    => 'Card fields',
				'fields'   => array( array( 'key' => 'field_write_preview', 'label' => 'Card line', 'name' => 'card_line', 'type' => 'text' ) ),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		$id = $this->draft( array( 'post_status' => 'publish' ) );
		update_field( 'field_write_preview', 'Before words', $id );
		$card = $this->card(
			'update-acf-fields',
			array( 'post_id' => $id, 'values' => array( 'card_line' => 'After words' ) ),
			static function () use ( $id ): void {
				update_field( 'field_write_preview', 'Someone else', $id );
			}
		);
		$this->assertStringContainsString( self::part( 'Custom field card_line', 'Before words', 'After words' ), $card['code'] );
		acf_remove_local_field_group( 'group_write_preview' );
	}

	public function test_search_settings_are_shown_before_and_after(): void {
		$id = $this->draft( array( 'post_status' => 'publish' ) );
		update_post_meta( $id, '_yoast_wpseo_title', 'Old heading' );
		$card = $this->card(
			'update-post-seo',
			array( 'post_id' => $id, 'title' => 'New heading', 'noindex' => 'noindex' ),
			static function () use ( $id ): void {
				update_post_meta( $id, '_yoast_wpseo_title', 'Third heading' );
			}
		);
		$this->assertStringContainsString( self::part( 'SEO title', 'Old heading', 'New heading' ), $card['code'] );
		$this->assertStringContainsString( self::part( 'Hide from search engines', 'default', 'noindex' ), $card['code'] );
	}

	public function test_a_note_emailed_to_a_customer_is_on_the_card(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.org' );
		$order->save();
		$asked = $this->run_ability( 'add-woo-order-note', array( 'order_id' => $order->get_id(), 'note' => 'Your parcel is late', 'customer_note' => true ) );
		$this->preview_of( $asked );
		$card = $this->stored_preview( $asked );
		$this->assertStringContainsString( self::part( 'Note', null, 'Your parcel is late' ), $card['code'] );
		$this->assertOnlyTheCardShows( array( 'buyer@example.org' ), $asked );
	}

	public function test_publishing_a_new_product_shows_its_price_and_text(): void {
		$card = $this->card( 'create-woo-product', array( 'name' => 'Mug', 'status' => 'publish', 'regular_price' => '9.50', 'description' => 'A blue mug' ) );
		$this->assertSame( '9.50', self::facts( $card )['Regular price'] );
		$this->assertSame( 'Yes', self::facts( $card )['Visible to visitors'] );
		$this->assertStringContainsString( self::part( 'Description', null, 'A blue mug' ), $card['code'] );
	}

	/**
	 * A page of a type the dashboard shows no screen for, which no connection can read.
	 */
	private function hidden_post(): int {
		register_post_type( 'form_entry', array( 'public' => false, 'show_ui' => false, 'supports' => array( 'title', 'comments' ) ) );
		return self::factory()->post->create( array( 'post_type' => 'form_entry', 'post_title' => 'Entry from Zed', 'post_status' => 'publish' ) );
	}

	private function assertNamesNothing( string $secret, \WP_Error $asked ): void {
		$card = $this->stored_preview( $asked );
		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $card ) );
		$this->assertStringNotContainsString( $secret, $this->preview_of( $asked ) );
	}

	public function test_a_parent_the_connection_cannot_read_is_only_a_number(): void {
		$hidden = $this->hidden_post();
		$asked  = $this->run_ability( 'create-post', array( 'title' => 'Child', 'status' => 'publish', 'parent' => $hidden ) );
		$this->assertNamesNothing( 'Entry from Zed', $asked );
		$this->assertSame( '#' . $hidden, self::facts( $this->stored_preview( $asked ) )['Parent'] );

		$private = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Pay review', 'post_author' => $this->admin_id ) );
		$this->as_role( 'author' );
		$asked = $this->run_ability( 'create-post', array( 'title' => 'Child', 'status' => 'publish', 'parent' => $private ) );
		$this->assertNamesNothing( 'Pay review', $asked );
	}

	public function test_a_comment_on_something_the_connection_cannot_read_names_only_its_number(): void {
		$hidden = $this->hidden_post();
		$id     = $this->comment( array( 'comment_post_ID' => $hidden ) );
		$asked  = $this->run_ability( 'moderate-comment', array( 'comment_id' => $id, 'action' => 'approve' ) );
		$this->assertNamesNothing( 'Entry from Zed', $asked );
		$this->assertSame( '#' . $hidden, self::facts( $this->stored_preview( $asked ) )['On'] );
	}

	public function test_a_product_image_the_connection_cannot_read_is_only_a_number(): void {
		$image = self::factory()->attachment->create_object( '2026/12/payslip-zed.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user, array $args ) use ( $image ): array {
				return 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $image ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);
		$asked = $this->run_ability( 'create-woo-product', array( 'name' => 'Mug', 'status' => 'publish', 'image_id' => $image ) );
		$this->assertNamesNothing( 'payslip-zed', $asked );
		$this->assertSame( '#' . $image, self::facts( $this->stored_preview( $asked ) )['Image'] );
	}

	public function test_a_term_of_a_private_taxonomy_is_not_named_on_a_menu_card(): void {
		register_taxonomy( 'staff_note', 'post', array( 'public' => false ) );
		$term = self::factory()->term->create( array( 'taxonomy' => 'staff_note', 'name' => 'Owes money' ) );
		list( $menu ) = $this->menu();
		$asked        = $this->run_ability( 'add-menu-item', array( 'menu_id' => $menu, 'object' => 'staff_note', 'object_id' => $term ) );
		if ( 'site_switchboard_approval_required' === $asked->get_error_code() ) {
			$this->assertNamesNothing( 'Owes money', $asked );
		}
	}

	private function grouped_field( string $stored_key ): int {
		acf_add_local_field_group(
			array(
				'key'      => 'group_card_box',
				'title'    => 'Box',
				'fields'   => array(
					array(
						'key'        => 'field_card_box',
						'label'      => 'Box',
						'name'       => 'card_box',
						'type'       => 'group',
						'sub_fields' => array(
							array( 'key' => 'field_box_note', 'label' => 'Note', 'name' => 'note', 'type' => 'text' ),
							array( 'key' => 'field_box_key', 'label' => 'Key', 'name' => 'api_key', 'type' => 'text' ),
						),
					),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		$id = $this->draft( array( 'post_status' => 'publish' ) );
		update_field( 'field_card_box', array( 'field_box_note' => 'Before words', 'field_box_key' => $stored_key ), $id );
		return $id;
	}

	public function test_a_secret_sub_field_keyed_by_field_key_is_withheld(): void {
		$id    = $this->grouped_field( '' );
		$asked = $this->run_ability( 'update-acf-fields', array( 'post_id' => $id, 'values' => array( 'card_box' => array( 'field_box_note' => 'After words', 'field_box_key' => 'brand new words' ) ) ) );
		$this->assertNamesNothing( 'brand new words', $asked );
		$this->assertStringContainsString( 'After words', $this->stored_preview( $asked )['code'] );
		acf_remove_local_field_group( 'group_card_box' );

		$id   = $this->grouped_field( 'old secret words' );
		$card = \RebelCode\SiteSwitchboard\Safety\Preview::build( 'site-switchboard/update-acf-fields', array( 'post_id' => $id, 'values' => array( 'card_box' => array( 'field_box_note' => 'After words', 'field_box_key' => 'brand new words' ) ) ) );
		$this->assertStringContainsString( 'After words', $card['code'] );
		$this->assertStringNotContainsString( 'old secret words', (string) wp_json_encode( $card ) );
		$this->assertStringNotContainsString( 'brand new words', (string) wp_json_encode( $card ) );
		$this->assertStringContainsString( 'Changes in a part that is hidden here', $card['code'] );
		acf_remove_local_field_group( 'group_card_box' );
	}

	public function test_publishing_a_post_dated_ahead_says_when_it_goes_live(): void {
		$date = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		foreach ( array( 'draft' => array( 'status' => 'publish' ), 'future' => array( 'title' => 'Winter sale' ) ) as $status => $change ) {
			$id   = $this->draft( array( 'post_status' => $status, 'post_date' => get_date_from_gmt( $date ), 'post_date_gmt' => $date ) );
			$this->assertSame( 'draft' === $status ? 'Schedule a post, so visitors see it later' : 'Change a post', $this->card( 'update-post', array( 'post_id' => $id ) + $change )['title'], $status );
			$this->assertSame( $status, get_post_status( $id ) );
			$card = $this->card( 'update-post', array( 'post_id' => $id ) + $change );
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $date . ' UTC' ) );
			$this->assertStringContainsString( $when, self::facts( $card )['Goes live'] );
			$this->assertStringContainsString( self::kept( 'Content that goes live', 'Everything half price' ), $card['code'] );
		}
		$draft = $this->card( 'update-post', array( 'post_id' => $id, 'status' => 'draft' ) );
		$this->assertArrayNotHasKey( 'Goes live', self::facts( $draft ) );
	}

	public function test_a_call_the_write_would_refuse_gets_no_card_of_its_own(): void {
		$calls = array(
			array( 'create-post', array( 'title' => 'A', 'status' => 'publish', 'meta' => array( '_wp_page_template' => 'x.php' ) ) ),
			array( 'create-post', array( 'title' => 'A', 'status' => 'publish', 'meta' => array( 'api_key' => 'x' ) ) ),
			array( 'create-post', array( 'title' => 'A', 'status' => 'publish', 'terms' => array( 'nav_menu' => array( 1 ) ) ) ),
		);
		foreach ( $calls as list( $name, $input ) ) {
			$asked = $this->run_ability( $name, $input );
			$this->preview_of( $asked );
			$this->assertStringStartsNotWith( 'write_', (string) ( $this->stored_preview( $asked )['kind'] ?? '' ), $name . ' ' . wp_json_encode( $input ) );
		}
	}

	public function test_a_parent_from_another_taxonomy_is_only_a_number(): void {
		$other = self::factory()->term->create( array( 'taxonomy' => 'post_tag', 'name' => 'A tag' ) );
		$card  = $this->card( 'create-term', array( 'taxonomy' => 'category', 'name' => 'B', 'parent' => $other ) );
		$this->assertStringContainsString( self::part( 'Parent', null, '#' . $other ), $card['code'] );
	}

	public function test_email_buttons_depend_on_what_the_email_can_show(): void {
		$complete = function ( string $name, array $input ): bool {
			$asked = $this->run_ability( $name, $input );
			$this->preview_of( $asked );
			return \RebelCode\SiteSwitchboard\Approvals\Mailer::email_preview( Guard::get_approval( (int) $asked->get_error_data()['approval_id'] ) )['complete'];
		};
		$live = $this->draft( array( 'post_status' => 'publish' ) );
		$this->assertTrue( $complete( 'update-post', array( 'post_id' => $live, 'title' => 'Winter sale' ) ), 'the new text is in the call' );
		$this->assertFalse( $complete( 'update-post', array( 'post_id' => $this->draft(), 'status' => 'publish' ) ), 'what goes live is not' );
		$this->assertFalse( $complete( 'moderate-comment', array( 'comment_id' => $this->comment(), 'action' => 'approve' ) ) );
		$this->assertTrue( $complete( 'update-post', array( 'post_id' => $live, 'status' => 'draft' ) ), 'a status by its name' );
		update_post_meta( $live, 'days', array( 'Sun' ) );
		$this->assertTrue( $complete( 'update-post', array( 'post_id' => $live, 'meta' => array( 'days' => array( 'Mon', 'Tue' ) ) ) ), 'a list the call sends' );
		$term = self::factory()->category->create( array( 'name' => 'Clearance' ) );
		$this->assertFalse( $complete( 'update-post', array( 'post_id' => $live, 'terms' => array( 'category' => array( $term ) ) ) ), 'the call has only the number of the term' );

		$menu = wp_create_nav_menu( 'Shop' );
		$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Returns', 'menu-item-url' => 'https://example.org/returns', 'menu-item-status' => 'publish' ) );
		$this->assertFalse( $complete( 'delete-menu-item', array( 'menu_item_id' => $item ) ), 'nor does it name the link that goes' );
	}

	public function test_the_screen_shows_a_text_that_goes_live_once(): void {
		$this->card( 'update-post', array( 'post_id' => $this->draft(), 'status' => 'publish' ) );
		ob_start();
		ApprovalsScreen::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Content that goes live', $html );
		$this->assertStringContainsString( '<pre class="site-switchboard-preview-code">Everything half price</pre>', $html );
	}
}
