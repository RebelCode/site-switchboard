<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\RawSave;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Approvals\Mailer;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\Preview;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

class Test_Packs_Forms_Actions extends AbilitiesTestCase {

	private const EMAIL = 'jane.doe@example.com';

	/** @var array<int,array<int,mixed>> */
	private array $sent = array();

	private static bool $made_table = false;

	/** Gravity Forms has no table for add-on feeds before the first add-on that needs it. */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		global $wpdb;
		if ( class_exists( 'GFCommon' ) && ! \GFCommon::table_exists( $wpdb->prefix . 'gf_addon_feed', true ) ) {
			$wpdb->query( "CREATE TABLE {$wpdb->prefix}gf_addon_feed ( id mediumint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, form_id mediumint unsigned NOT NULL, is_active tinyint NOT NULL DEFAULT 1, feed_order mediumint NOT NULL DEFAULT 0, meta longtext, addon_slug varchar(50), event_type varchar(20) )" );
			self::$made_table = \GFCommon::table_exists( $wpdb->prefix . 'gf_addon_feed', true );
		}
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		if ( self::$made_table ) {
			$wpdb->query( "DROP TABLE {$wpdb->prefix}gf_addon_feed" );
			\GFCommon::table_exists( $wpdb->prefix . 'gf_addon_feed', true );
		}
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		if ( null === Packs::get( 'forms' ) || ! wp_get_ability( 'site-switchboard/set-form-status' ) ) {
			$this->markTestSkipped( 'No form plugin is installed in this test site.' );
		}
		wp_set_current_user( $this->admin_id );
		$this->grant_network_power();
		add_filter(
			'pre_wp_mail',
			function ( $done, $mail ) {
				$this->sent[] = $mail;
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		$this->forget_store();
		RoleCeiling::deactivate();
		parent::tear_down();
	}

	public function plugins(): array {
		return array(
			'Gravity Forms'  => array( 'gravity-forms' ),
			'Contact Form 7' => array( 'contact-form-7' ),
			'WPForms'        => array( 'wpforms' ),
		);
	}

	private function need( string $plugin ): void {
		$there = array(
			'gravity-forms'  => class_exists( 'GFAPI' ),
			'contact-form-7' => class_exists( 'WPCF7_ContactForm' ),
			'wpforms'        => function_exists( 'wpforms' ),
		);
		if ( ! $there[ $plugin ] ) {
			$this->markTestSkipped( $plugin . ' is not installed in this test site.' );
		}
	}

	private function form( string $plugin, string $title = 'Quote', string $thanks = 'Thanks' ): int {
		$this->need( $plugin );
		if ( 'gravity-forms' === $plugin ) {
			$id = \GFAPI::add_form(
				array(
					'title'         => $title,
					'button'        => array( 'type' => 'text', 'text' => 'Send' ),
					'fields'        => array(
						array( 'id' => 1, 'type' => 'text', 'label' => 'Subject' ),
						array( 'id' => 2, 'type' => 'email', 'label' => 'Email' ),
					),
					'notifications' => array(
						'n1' => array( 'id' => 'n1', 'name' => 'Admin', 'to' => 'owner@example.com', 'toType' => 'email', 'bcc' => 'books@example.com', 'event' => 'form_submission', 'subject' => 'New', 'message' => '{all_fields}' ),
					),
					'confirmations' => array(
						'c1' => array( 'id' => 'c1', 'name' => 'Default', 'isDefault' => true, 'type' => 'message', 'message' => $thanks ),
						'c2' => array( 'id' => 'c2', 'name' => 'Away', 'type' => 'redirect', 'url' => 'https://elsewhere.example.org/thanks' ),
					),
				)
			);
			$this->assertNotWPError( $id );
			return (int) $id;
		}
		if ( 'contact-form-7' === $plugin ) {
			$form = \WPCF7_ContactForm::get_template( array( 'title' => $title ) );
			$form->set_properties(
				array(
					'form'     => "[text* subject]\n[email* your-email]\n[submit \"Send\"]",
					'mail'     => array( 'recipient' => 'owner@example.com', 'additional_headers' => 'Bcc: books@example.com' ) + $form->prop( 'mail' ),
					'messages' => array( 'mail_sent_ok' => $thanks ) + $form->prop( 'messages' ),
				)
			);
			return (int) $form->save();
		}
		$data = array(
			'fields'    => array(
				'1' => array( 'id' => '1', 'type' => 'text', 'label' => 'Subject' ),
				'2' => array( 'id' => '2', 'type' => 'email', 'label' => 'Email' ),
			),
			'field_id'  => 3,
			'settings'  => array(
				'form_title'          => $title,
				'submit_text'         => 'Send',
				'notification_enable' => '1',
				'notifications'       => array(
					'1' => array( 'notification_name' => 'Admin', 'email' => 'owner@example.com', 'carboncopy' => 'books@example.com', 'subject' => 'New', 'sender_name' => 'Site', 'sender_address' => '{admin_email}', 'message' => '{all_fields}' ),
				),
				'confirmations'       => array(
					'1' => array( 'name' => 'Default', 'type' => 'message', 'message' => $thanks ),
					'2' => array( 'name' => 'Away', 'type' => 'redirect', 'redirect' => 'https://elsewhere.example.org/thanks' ),
				),
			),
			'providers' => array( 'mailerx' => array( 'connection_1' => array( 'list_id' => 'addon-setting-value' ) ) ),
		);
		$form = array(
			'post_type'    => 'wpforms',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => wp_slash( wp_json_encode( $data ) ),
		);
		$id   = (int) RawSave::run(
			static function () use ( $form ) {
				return wp_insert_post( $form );
			}
		);
		$data = array( 'id' => (string) $id ) + $data;
		RawSave::run(
			static function () use ( $id, $data ) {
				return wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( wp_json_encode( $data ) ) ) );
			}
		);
		return $id;
	}

	/** The form's own rows in the database, its trash and dates aside. */
	private function whole( string $plugin, int $id ): array {
		global $wpdb;
		if ( 'gravity-forms' === $plugin ) {
			return $wpdb->get_row( $wpdb->prepare( 'SELECT title, is_active, is_trash, display_meta, confirmations, notifications FROM %i f JOIN %i m ON m.form_id = f.id WHERE f.id = %d', \GFFormsModel::get_form_table_name(), \GFFormsModel::get_meta_table_name(), $id ), ARRAY_A );
		}
		$post = $wpdb->get_row( $wpdb->prepare( 'SELECT post_title, post_name, post_excerpt, post_content, post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ), ARRAY_A );
		$meta = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d ORDER BY meta_key', $wpdb->postmeta, $id ), ARRAY_A );
		// WordPress itself notes the address a post had in the trash.
		return $post + array_diff_key( array_column( $meta, 'meta_value', 'meta_key' ), array( '_wp_old_slug' => 1 ) );
	}

	private function trashed( string $plugin, int $id ): bool {
		$form = $this->whole( $plugin, $id );
		return '1' === ( $form['is_trash'] ?? '' ) || 'trash' === ( $form['post_status'] ?? '' );
	}

	private function status( string $plugin, int $id, string $status, array $more = array() ) {
		return $this->run_ability( 'set-form-status', $more + array( 'plugin' => $plugin, 'form_id' => $id, 'status' => $status ) );
	}

	private function copy( string $plugin, int $id, string $title = 'Quote Lisbon', array $more = array() ) {
		return $this->run_ability( 'duplicate-form', $more + array( 'plugin' => $plugin, 'form_id' => $id, 'title' => $title ) );
	}

	private function version( string $plugin, int $id ): string {
		return $this->assertOk( $this->run_ability( 'get-form', array( 'plugin' => $plugin, 'form_id' => $id ) ) )['version'];
	}

	private function assertRefused( string $code, $result, string $message = '' ): \WP_Error {
		$this->assertWPError( $result, $message );
		$this->assertSame( 'site_switchboard_' . $code, $result->get_error_code(), $message . ' ' . $result->get_error_message() );
		return $result;
	}

	/** Asks, sees nothing change, approves and repeats the call. */
	private function approved( callable $call ): array {
		$changes = $this->count_rows( 'changes' );
		$asked   = $this->assertRefused( 'approval_required', $call() );
		$this->assertSame( $changes, $this->count_rows( 'changes' ), 'it waited' );
		Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
		return $this->assertOk( $call() );
	}

	private function card( \WP_Error $asked ): array {
		global $wpdb;
		return json_decode( $wpdb->get_var( $wpdb->prepare( 'SELECT preview FROM %i WHERE id = %d', Schema::table( 'approvals' ), $asked->get_error_data()['approval_id'] ) ), true );
	}

	private function undo( array $result ): void {
		$this->assertTrue( Journal::undo_change( $result['change_id'] ), Journal::last_error() );
	}

	/** @dataProvider plugins */
	public function test_a_form_goes_to_the_trash_and_back( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$gone   = $this->approved(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'trash' );
			}
		);
		$this->assertSame( 'trash', $gone['status'] );
		$this->assertSame( 'Quote', $gone['title'] );
		$this->assertTrue( $this->trashed( $plugin, $id ) );
		$this->assertRefused( 'no_change', $this->status( $plugin, $id, 'trash' ) );
		$this->assertRefused( 'not_found', $this->run_ability( 'get-form', array( 'plugin' => $plugin, 'form_id' => $id ) ) );

		$this->undo( $gone );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );

		$this->approved(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'trash' );
			}
		);
		$back = $this->approved(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'restore' );
			}
		);
		$this->assertSame( 'active', $back['status'] );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
		$this->assertRefused( 'no_change', $this->status( $plugin, $id, 'restore' ) );
		$this->undo( $back );
		$this->assertTrue( $this->trashed( $plugin, $id ), 'undoing the restore puts it back in the trash' );
	}

	public function test_gravity_forms_are_turned_on_and_off(): void {
		$id   = $this->form( 'gravity-forms' );
		$done = array();
		foreach ( array( 'activated', 'deactivated' ) as $what ) {
			add_action(
				'gform_post_form_' . $what,
				static function () use ( &$done, $what ): void {
					$done[] = $what;
				}
			);
		}
		$off = $this->approved(
			function () use ( $id ) {
				return $this->status( 'gravity-forms', $id, 'inactive' );
			}
		);
		$this->assertSame( 'inactive', $off['status'] );
		$this->assertSame( '0', $this->whole( 'gravity-forms', $id )['is_active'] );
		$this->assertRefused( 'no_change', $this->status( 'gravity-forms', $id, 'inactive' ) );
		$on = $this->approved(
			function () use ( $id ) {
				return $this->status( 'gravity-forms', $id, 'active' );
			}
		);
		$this->assertSame( array( 'deactivated', 'activated' ), $done, 'through the plugin, so add-ons hear of it' );
		$this->undo( $on );
		$this->assertSame( '0', $this->whole( 'gravity-forms', $id )['is_active'] );
		$this->undo( $off );
		$this->assertSame( '1', $this->whole( 'gravity-forms', $id )['is_active'] );
	}

	public function test_an_inactive_form_is_trashed_by_the_sites_setting_and_comes_back_inactive(): void {
		$id = $this->form( 'gravity-forms' );
		\GFFormsModel::update_form_active( $id, false );
		$gone = $this->assertOk( $this->status( 'gravity-forms', $id, 'trash' ) );
		$this->assertRefused( 'in_trash', $this->status( 'gravity-forms', $id, 'active' ) );
		$back = $this->assertOk( $this->status( 'gravity-forms', $id, 'restore' ) );
		$this->assertSame( 'inactive', $back['status'] );
		$this->undo( $back );
		$this->undo( $gone );
		$this->assertSame( array( '0', '0' ), array_values( array_intersect_key( $this->whole( 'gravity-forms', $id ), array( 'is_active' => 1, 'is_trash' => 1 ) ) ) );
		$this->require_approval();
		$this->assertRefused( 'approval_required', $this->status( 'gravity-forms', $id, 'trash' ) );
	}

	public function test_plugins_without_an_inactive_state_say_what_to_do_instead(): void {
		foreach ( array( 'contact-form-7', 'wpforms' ) as $plugin ) {
			$id = $this->form( $plugin );
			foreach ( array( 'active', 'inactive' ) as $status ) {
				$refused = $this->assertRefused( 'not_supported', $this->status( $plugin, $id, $status ) );
				$this->assertStringContainsString( 'take it off its pages', $refused->get_error_message() );
			}
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	public function test_a_wpforms_draft_is_not_trashed_because_it_would_come_back_published(): void {
		$id = $this->form( 'wpforms' );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		$this->assertRefused( 'not_supported', $this->status( 'wpforms', $id, 'trash' ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_what_is_said_about_the_trash_of_contact_form_7_is_true(): void {
		$id   = $this->form( 'contact-form-7' );
		$new  = wpcf7_contact_form( $id )->shortcode();
		$old  = '[contact-form-7 id="' . $id . '"]';
		$gone = $this->approved(
			function () use ( $id ) {
				return $this->status( 'contact-form-7', $id, 'trash' );
			}
		);
		$this->assertStringNotContainsString( '<form', do_shortcode( $new ) );
		$this->assertStringContainsString( '<form', do_shortcode( $old ) );
		$this->assertStringContainsString( 'older shortcode', implode( ' ', $gone['notes'] ) );
		$this->assertStringContainsString( EMPTY_TRASH_DAYS . ' days', implode( ' ', $gone['notes'] ) );
	}

	public function test_the_card_names_the_pages_and_shows_addresses_only_to_the_owner(): void {
		$id   = $this->form( 'wpforms' );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Prices' ) );
		update_post_meta( $id, 'wpforms_form_locations', array( array( 'id' => $page ) ) );
		$asked = $this->assertRefused( 'approval_required', $this->status( 'wpforms', $id, 'trash' ) );
		$card  = $this->card( $asked );
		$this->assertStringContainsString( 'Prices (#' . $page . ')', wp_json_encode( $card ) );
		$this->assertStringContainsString( 'owner@example.com', wp_json_encode( $card['lists'] ) );
		$this->assertStringNotContainsString( 'owner@example.com', wp_json_encode( Preview::masked( $card ) ) );
		$this->assertStringNotContainsString( 'owner@example.com', $asked->get_error_message() . wp_json_encode( $asked->get_error_data() ) );
	}

	/** @dataProvider plugins */
	public function test_an_old_version_and_an_old_approval_do_not_count( string $plugin ): void {
		$id    = $this->form( $plugin );
		$old   = $this->version( $plugin, $id );
		$asked = $this->assertRefused( 'approval_required', $this->status( $plugin, $id, 'trash' ) );
		$copy  = $this->assertRefused( 'approval_required', $this->copy( $plugin, $id ) );
		$this->assertOk( $this->run_ability( 'update-form', array( 'plugin' => $plugin, 'form_id' => $id, 'expected' => $old, 'changes' => array( array( 'action' => 'form', 'submit_text' => 'Go' ) ) ) ) );
		Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
		Guard::decide( (int) $copy->get_error_data()['approval_id'], 'approved', $this->admin_id );
		$this->assertRefused( 'conflict', $this->status( $plugin, $id, 'trash', array( 'expected' => $old ) ) );
		$this->assertRefused( 'conflict', $this->copy( $plugin, $id, 'Quote Lisbon', array( 'expected' => $old ) ) );
		$this->assertRefused( 'approval_required', $this->status( $plugin, $id, 'trash' ) );
		$this->assertRefused( 'approval_required', $this->copy( $plugin, $id ) );
		$this->assertFalse( $this->trashed( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_a_copy_is_the_form_under_another_title( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$asked  = $this->assertRefused( 'approval_required', $this->copy( $plugin, $id ) );
		$card   = wp_json_encode( $this->card( $asked )['lists'] );
		$shown  = $asked->get_error_message() . wp_json_encode( $asked->get_error_data() );
		foreach ( array( 'owner@example.com', 'books@example.com' ) as $address ) {
			$this->assertStringContainsString( $address, $card );
			$this->assertStringNotContainsString( $address, $shown );
		}
		if ( 'contact-form-7' !== $plugin ) {
			$this->assertStringContainsString( 'elsewhere.example.org', $card );
		}
		$made = $this->approved(
			function () use ( $plugin, $id ) {
				return $this->copy( $plugin, $id, 'Quote Porto' );
			}
		);
		$this->assertNotSame( $id, $made['form_id'] );
		$this->assertSame( 'Quote Porto', $made['title'] );
		$this->assertSame( 'gravity-forms' !== $plugin, $made['active'] );
		$this->assertSame( $before, $this->whole( $plugin, $id ), 'the original stays as it is' );

		$read = array();
		foreach ( array( $id, $made['form_id'] ) as $form ) {
			$read[] = array_intersect_key( $this->run_ability( 'get-form', array( 'plugin' => $plugin, 'form_id' => $form ) ), array( 'fields' => 1, 'notifications' => 1, 'confirmations' => 1, 'submit_text' => 1 ) );
		}
		$this->assertSame( $read[0], $read[1] );
		$this->assertSame( $made['version'], $this->version( $plugin, $made['form_id'] ) );
		$this->assertStringNotContainsString( 'Compare the two', implode( ' ', $made['notes'] ) );
		$this->assertSame( array(), $this->sent );

		$this->undo( $made );
		$this->assertTrue( $this->trashed( $plugin, $made['form_id'] ) );
		$this->assertFalse( $this->trashed( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_a_copy_says_that_a_text_still_shows_the_original( string $plugin ): void {
		$id   = $this->form( $plugin );
		$tag  = array( 'gravity-forms' => '[gravityform id="%d"]', 'contact-form-7' => '[contact-form-7 id="%d"]', 'wpforms' => '[wpforms id="%d"]' );
		$with = $this->form( $plugin, 'With', 'Again: ' . sprintf( $tag[ $plugin ], $id ) );
		$own  = $this->form( $plugin, 'Own', 'Again' );
		// Its own ID is known only once it exists.
		if ( 'gravity-forms' === $plugin ) {
			$form = \GFAPI::get_form( $own );
			$form['confirmations']['c1']['message'] = 'Again: ' . sprintf( $tag[ $plugin ], $own );
			\GFFormsModel::update_form_meta( $own, $form['confirmations'], 'confirmations' );
		} elseif ( 'contact-form-7' === $plugin ) {
			update_post_meta( $own, '_messages', array( 'mail_sent_ok' => 'Again: ' . wpcf7_contact_form( $own )->shortcode() ) + get_post_meta( $own, '_messages', true ) );
		} else {
			$data = json_decode( get_post( $own )->post_content, true );
			$data['settings']['confirmations'][1]['message'] = 'Again: ' . sprintf( $tag[ $plugin ], $own );
			wp_update_post( array( 'ID' => $own, 'post_content' => wp_slash( wp_json_encode( $data ) ) ) );
		}
		foreach ( array( $with => false, $own => true ) as $form => $says ) {
			$made = $this->approved(
				function () use ( $plugin, $form ) {
					return $this->copy( $plugin, $form, 'Copy of ' . $form );
				}
			);
			$this->assertSame( $says, false !== strpos( implode( ' ', $made['notes'] ), 'shows the original form' ), $form . ' ' . implode( ' ', $made['notes'] ) );
		}
	}

	public function test_a_gravity_copy_starts_inactive_and_tells_about_its_add_ons(): void {
		$id = $this->form( 'gravity-forms' );
		foreach ( array( 'addonkept', 'addonkept', 'addonleft' ) as $slug ) {
			\GFAPI::add_feed( $id, array( 'feedName' => 'List', 'token' => 'addon-setting-value' ), $slug );
		}
		add_action(
			'gform_post_form_duplicated',
			static function ( $old, $new ): void {
				foreach ( \GFAPI::get_feeds( null, $old, 'addonkept' ) as $feed ) {
					\GFAPI::add_feed( $new, $feed['meta'], 'addonkept' );
				}
			},
			10,
			2
		);
		$asked = $this->assertRefused( 'approval_required', $this->copy( 'gravity-forms', $id ) );
		$card  = wp_json_encode( $this->card( $asked ) );
		$this->assertStringContainsString( '"Addonkept"', $card );
		$this->assertStringNotContainsString( 'addon-setting-value', $card );
		$made  = $this->approved(
			function () use ( $id ) {
				return $this->copy( 'gravity-forms', $id, 'Quote Porto' );
			}
		);
		$notes = implode( ' ', $made['notes'] );
		$this->assertStringContainsString( 'same accounts: Addonkept.', $notes );
		$this->assertStringContainsString( 'in the form editor: Addonleft.', $notes );
		$this->assertStringContainsString( 'The copy is inactive', $notes );
		$this->assertSame( '0', $this->whole( 'gravity-forms', $made['form_id'] )['is_active'] );
		$this->assertSame( '1', $this->whole( 'gravity-forms', $id )['is_active'] );
	}

	public function test_a_wpforms_copy_names_the_connections_it_took_along(): void {
		$id   = $this->form( 'wpforms' );
		$made = $this->approved(
			function () use ( $id ) {
				return $this->copy( 'wpforms', $id );
			}
		);
		$this->assertStringContainsString( 'same accounts: mailerx.', implode( ' ', $made['notes'] ) );
		$this->assertStringNotContainsString( 'addon-setting-value', wp_json_encode( $made ) );
		$data = json_decode( get_post( $made['form_id'] )->post_content, true );
		$this->assertSame( array( (string) $made['form_id'], 'Quote Lisbon' ), array( (string) $data['id'], $data['settings']['form_title'] ) );
	}

	public function test_a_title_that_cannot_be_had_is_refused_before_anyone_is_asked(): void {
		$id = $this->form( 'gravity-forms' );
		$this->form( 'gravity-forms', 'Taken' );
		foreach ( array( 'Quote', 'taken', '' ) as $title ) {
			$this->assertWPError( $this->copy( 'gravity-forms', $id, $title ) );
		}
		$this->assertRefused( 'bad_title', $this->copy( 'gravity-forms', $id, 'Quote' ) );
		$this->assertRefused( 'not_found', $this->copy( 'gravity-forms', 999999 ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	/**
	 * Makes the copy fail as $break has it, and returns the error, the copy's ID and the history since.
	 *
	 * @return array{0:\WP_Error,1:int,2:array<int,array<string,mixed>>}
	 */
	private function failed_copy( string $plugin, string $code, callable $break ): array {
		global $wpdb;
		$id    = $this->form( $plugin );
		$last  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', Schema::table( 'changes' ) ) );
		$asked = $this->assertRefused( 'approval_required', $this->copy( $plugin, $id ) );
		Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
		$break( $id );
		$error   = $this->assertRefused( $code, $this->copy( $plugin, $id ) );
		$history = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d', Schema::table( 'changes' ), $last ), ARRAY_A );
		$this->assertCount( 1, $history );
		$copy = (int) $history[0]['object_id'];
		$this->assertNotSame( $id, $copy );
		$this->assertFalse( $this->trashed( $plugin, $id ), 'the original stays' );
		$this->assertStringContainsString( 'form ' . $copy . ',', $error->get_error_message() );
		$this->assertStringContainsString( 'change #' . $history[0]['id'], $error->get_error_message() );
		return array( $error, $copy, $history );
	}

	public function broken_copies(): array {
		return array(
			'stays on'            => array(
				'create_failed',
				static function (): void {
					add_action(
						'gform_post_form_deactivated',
						static function ( $form ): void {
							global $wpdb;
							$wpdb->update( \GFFormsModel::get_form_table_name(), array( 'is_active' => 1 ), array( 'id' => $form ) );
						}
					);
				},
				'1',
			),
			'title is taken'      => array(
				'save_failed',
				static function (): void {
					add_action(
						'gform_post_form_duplicated',
						static function (): void {
							\GFAPI::add_form( array( 'title' => 'Quote Lisbon', 'fields' => array() ) );
						}
					);
				},
				'0',
			),
			'an add-on breaks'    => array(
				'save_stopped',
				static function (): void {
					add_action(
						'gform_post_form_duplicated',
						static function (): void {
							throw new \RuntimeException( 'Broken add-on' );
						}
					);
				},
				'1',
			),
			'emails go elsewhere' => array(
				'changed_on_save',
				static function ( int $id ): void {
					add_filter(
						'gform_form_update_meta',
						static function ( $value, $form, $name ) use ( $id ) {
							if ( 'notifications' === $name && $form !== $id ) {
								$value['n1']['to'] = 'other@example.com';
							}
							return $value;
						},
						10,
						3
					);
				},
				'0',
			),
		);
	}

	/** @dataProvider broken_copies */
	public function test_a_gravity_copy_that_fails_goes_to_the_trash_and_in_the_history( string $code, callable $break, string $active ): void {
		list( $error, $copy, $history ) = $this->failed_copy( 'gravity-forms', $code, $break );
		$this->assertTrue( $this->trashed( 'gravity-forms', $copy ) );
		$this->assertStringContainsString( 'is in the trash', $error->get_error_message() );
		$this->undo( array( 'change_id' => (int) $history[0]['id'] ) );
		$form = $this->whole( 'gravity-forms', $copy );
		$this->assertSame( array( '0', $active ), array( $form['is_trash'], $form['is_active'] ) );
	}

	public function test_a_failed_copy_that_cannot_be_trashed_is_reported_and_recorded(): void {
		list( $error, $copy, $history ) = $this->failed_copy(
			'contact-form-7',
			'save_stopped',
			static function (): void {
				add_filter( 'pre_trash_post', '__return_false' );
				add_action(
					'wpcf7_after_create',
					static function (): void {
						throw new \RuntimeException( 'Broken add-on' );
					}
				);
			}
		);
		$this->assertFalse( $this->trashed( 'contact-form-7', $copy ) );
		$this->assertStringContainsString( 'could not be moved to the trash', $error->get_error_message() );
		remove_all_filters( 'pre_trash_post' );
		$this->undo( array( 'change_id' => (int) $history[0]['id'] ) );
		$this->assertTrue( $this->trashed( 'contact-form-7', $copy ) );
	}

	/** A form from before Gravity Forms kept confirmations apart. It adds the default one when it reads the form. */
	private function old_gravity_form(): int {
		global $wpdb;
		$id = $this->form( 'gravity-forms' );
		$wpdb->update( \GFFormsModel::get_meta_table_name(), array( 'confirmations' => '' ), array( 'form_id' => $id ) );
		\GFFormsModel::flush_current_forms();
		return $id;
	}

	public function test_an_old_gravity_form_is_copied(): void {
		$id   = $this->old_gravity_form();
		$made = $this->approved(
			function () use ( $id ) {
				\GFFormsModel::flush_current_forms();
				return $this->copy( 'gravity-forms', $id );
			}
		);
		$this->assertNotSame( $id, $made['form_id'] );
		$this->assertFalse( $this->trashed( 'gravity-forms', $id ) );
	}

	public function test_a_failed_copy_of_an_old_gravity_form_leaves_the_original_alone(): void {
		$id = $this->old_gravity_form();
		$this->broken_copies()['stays on'][1]();
		$asked = $this->assertRefused( 'approval_required', $this->copy( 'gravity-forms', $id ) );
		Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
		\GFFormsModel::flush_current_forms();
		$this->assertRefused( 'create_failed', $this->copy( 'gravity-forms', $id ) );
		$form = $this->whole( 'gravity-forms', $id );
		$this->assertSame( array( '1', '0' ), array( $form['is_active'], $form['is_trash'] ) );
		$this->assertTrue( $this->trashed( 'gravity-forms', $id + 1 ) );
	}

	/** @dataProvider makers */
	public function test_only_a_form_that_was_not_there_before_counts_as_new( string $tool ): void {
		$old  = $this->form( 'gravity-forms' );
		$left = array();
		$made = 0;
		$done = Write::create(
			'site-switchboard/' . $tool,
			'gravity_form',
			\GFFormsModel::get_form_table_name(),
			static function ( int $id ): array {
				return array( 'id' => $id );
			},
			function () use ( $old, $tool, &$made ) {
				\GFFormsModel::update_form_meta( $old, array(), 'confirmations' );
				if ( 'duplicate-form' === $tool ) {
					$made = $this->form( 'gravity-forms', 'New' );
				}
				return new \WP_Error( 'site_switchboard_failed', 'Failed.' );
			},
			'gform_form_update_meta',
			static function ( int $id ) use ( &$left ): ?int {
				$left[] = $id;
				return null;
			}
		);
		$this->assertWPError( $done );
		$this->assertSame( $made ? array( $made ) : array(), $left );
	}

	public function makers(): array {
		return array(
			'saved an old one, then made one' => array( 'duplicate-form' ),
			'saved an old one, made none'     => array( 'create-form' ),
		);
	}

	/** Like a site administrator on multisite. */
	private function without_unfiltered_html(): void {
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);
		wp_set_current_user( 0 );
		wp_set_current_user( $this->admin_id );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
	}

	public function posts(): array {
		return array_diff_key( $this->plugins(), array( 'Gravity Forms' => 1 ) );
	}

	/** @dataProvider posts */
	public function test_a_form_keeps_its_texts_in_the_trash_whoever_puts_it_there( string $plugin ): void {
		$id = $this->form( $plugin, 'Quotes & "more" <i>now</i>', 'Thanks <a href="https://example.com/a?b=1&c=2" target="_blank">you</a> <iframe src="https://example.com/v"></iframe>' );
		$this->without_unfiltered_html();
		$before = $this->whole( $plugin, $id );
		$gone   = $this->approved(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'trash' );
			}
		);
		$this->assertSame( $before['post_content'], $this->whole( $plugin, $id )['post_content'] );
		$this->undo( $gone );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
		foreach ( array( 'trash', 'restore' ) as $status ) {
			$this->approved(
				function () use ( $plugin, $id, $status ) {
					return $this->status( $plugin, $id, $status );
				}
			);
		}
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider posts */
	public function test_a_refused_undo_leaves_the_form_in_the_trash( string $plugin ): void {
		global $wpdb;
		$id   = $this->form( $plugin, 'Quote', 'Thanks <iframe src="https://example.com/v"></iframe>' );
		$gone = $this->approved(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'trash' );
			}
		);
		$this->as_role( 'subscriber' );
		$this->assertFalse( Journal::undo_change( $gone['change_id'] ) );
		$this->assertTrue( $this->trashed( $plugin, $id ), 'no right to do it' );

		wp_set_current_user( $this->admin_id );
		if ( 'wpforms' === $plugin ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET post_content = REPLACE( post_content, 'iframe', 'b' ) WHERE ID = %d", $wpdb->posts, $id ) );
			clean_post_cache( $id );
		} else {
			update_post_meta( $id, '_messages', array( 'mail_sent_ok' => 'Thanks' ) );
		}
		$this->without_unfiltered_html();
		$this->assertFalse( Journal::undo_change( $gone['change_id'] ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
		$this->assertTrue( $this->trashed( $plugin, $id ), 'code this user may not write' );
	}

	public function test_a_wpforms_form_that_cannot_be_read_is_left_where_it_is(): void {
		global $wpdb;
		$id = $this->form( 'wpforms' );
		$this->approved(
			function () use ( $id ) {
				return $this->status( 'wpforms', $id, 'trash' );
			}
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => '{"broken' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$this->assertRefused( 'unreadable_form', $this->status( 'wpforms', $id, 'restore' ) );
		$this->assertTrue( $this->trashed( 'wpforms', $id ) );
	}

	/** Approves the call, changes something and expects to be asked again. */
	private function assertExpires( callable $call, callable $change ): void {
		$asked = $this->assertRefused( 'approval_required', $call() );
		Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
		$change();
		$again = $this->assertRefused( 'approval_required', $call() );
		$this->assertNotSame( $asked->get_error_data()['approval_id'], $again->get_error_data()['approval_id'] );
		foreach ( array( $asked, $again ) as $error ) {
			$row = wp_json_encode( Guard::get_approval( (int) $error->get_error_data()['approval_id'] ) );
			$this->assertStringNotContainsString( 'addon-setting-value', $row );
			$this->assertStringNotContainsString( 'answer', $row );
		}
	}

	/** @dataProvider plugins */
	public function test_an_approval_to_restore_ends_when_the_trashed_form_changes( string $plugin ): void {
		$id = $this->form( $plugin );
		$this->approved(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'trash' );
			}
		);
		$this->assertExpires(
			function () use ( $plugin, $id ) {
				return $this->status( $plugin, $id, 'restore' );
			},
			static function () use ( $plugin, $id ): void {
				global $wpdb;
				if ( 'gravity-forms' === $plugin ) {
					$wpdb->query( $wpdb->prepare( "UPDATE %i SET display_meta = REPLACE( display_meta, 'Subject', 'Password' ) WHERE form_id = %d", \GFFormsModel::get_meta_table_name(), $id ) );
				} elseif ( 'contact-form-7' === $plugin ) {
					update_post_meta( $id, '_form', '[text* password] [submit "Send"]' );
				} else {
					$wpdb->query( $wpdb->prepare( "UPDATE %i SET post_content = REPLACE( post_content, 'Subject', 'Password' ) WHERE ID = %d", $wpdb->posts, $id ) );
					clean_post_cache( $id );
				}
			}
		);
		$this->assertTrue( $this->trashed( $plugin, $id ) );
	}

	public function test_an_approval_to_copy_ends_when_an_add_on_connection_changes(): void {
		$id   = $this->form( 'gravity-forms' );
		$feed = \GFAPI::add_feed( $id, array( 'feedName' => 'List', 'token' => 'addon-setting-value' ), 'addonkept' );
		$this->assertExpires(
			function () use ( $id ) {
				return $this->copy( 'gravity-forms', $id );
			},
			static function () use ( $id, $feed ): void {
				\GFAPI::update_feed( $feed, array( 'feedName' => 'List', 'token' => 'addon-setting-value-2' ), $id );
			}
		);
	}

	public function test_an_approval_for_an_entry_ends_when_its_answers_change(): void {
		$form = $this->form( 'gravity-forms' );
		$this->spam_on();
		$this->require_approval();
		foreach ( array( 'spam', 'trash' ) as $action ) {
			$id = $this->entry( $form );
			$this->assertExpires(
				function () use ( $form, $id, $action ) {
					return $this->sort_entries( $form, array( $id ), array( $action => true ) );
				},
				static function () use ( $id ): void {
					\GFAPI::update_entry_field( $id, '1', 'Another answer' );
				}
			);
			$this->assertSame( 'active', $this->stored_entry( $id )['status'] );
		}
	}

	public function test_gravity_titles_are_as_long_as_gravity_forms_keeps_them(): void {
		$id    = $this->form( 'gravity-forms' );
		$fits  = str_repeat( 'é', 150 );
		$input = array( 'plugin' => 'gravity-forms', 'title' => $fits . 'a', 'fields' => array( array( 'type' => 'text', 'label' => 'Name' ) ) );
		$this->assertRefused( 'bad_title', $this->run_ability( 'create-form', $input ) );
		$this->assertRefused( 'bad_title', $this->copy( 'gravity-forms', $id, $fits . 'a' ) );
		$change = array( 'plugin' => 'gravity-forms', 'form_id' => $id, 'expected' => $this->version( 'gravity-forms', $id ) );
		$this->assertRefused( 'bad_title', $this->run_ability( 'update-form', $change + array( 'changes' => array( array( 'action' => 'form', 'title' => $fits . 'a' ) ) ) ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		$made = $this->approved(
			function () use ( $id, $fits ) {
				return $this->copy( 'gravity-forms', $id, $fits );
			}
		);
		$this->assertSame( $fits, $this->whole( 'gravity-forms', $made['form_id'] )['title'] );
		$this->assertSame( 'Quote', $this->whole( 'gravity-forms', $id )['title'] );
	}

	/** @dataProvider sharing */
	public function test_an_approval_email_leaves_out_the_text_of_a_note( bool $shared ): void {
		Settings::update( array( 'share_customer_contact' => $shared ) );
		$form = $this->form( 'gravity-forms' );
		$this->require_approval();
		$asked = $this->assertRefused( 'approval_required', $this->sort_entries( $form, array( $this->entry( $form ) ), array( 'trash' => true, 'note' => 'Call Jane on 020 7946 0958' ) ) );
		$this->assertStringContainsString( '020 7946 0958', wp_json_encode( $this->card( $asked )['lists'] ) );
		$email = Mailer::email_preview( Guard::get_approval( (int) $asked->get_error_data()['approval_id'] ) );
		$this->assertStringNotContainsString( 'Jane', $email['text'] );
		$this->assertStringNotContainsString( '7946', $email['text'] );
		$this->assertStringContainsString( 'Its text is on the Approvals screen', $email['text'] );
		$this->assertFalse( $email['complete'], 'no buttons without all of it' );
	}

	public function sharing(): array {
		return array(
			'contact details masked' => array( false ),
			'contact details shared' => array( true ),
		);
	}

	public function addresses(): array {
		$out = array();
		foreach ( $this->sharing() as $name => $shared ) {
			$out[ 'Gravity Forms, ' . $name ] = array( 'gravity-forms', 'c2', $shared[0] );
			$out[ 'WPForms, ' . $name ]       = array( 'wpforms', '2', $shared[0] );
		}
		return $out;
	}

	/** @dataProvider addresses */
	public function test_the_owner_reads_whole_addresses_and_the_agent_bare_ones( string $plugin, string $ending, bool $shared ): void {
		global $wpdb;
		Settings::update( array( 'share_customer_contact' => $shared ) );
		$id   = $this->form( $plugin );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Done' ) );
		$url  = 'https://elsewhere.example.org/thanks?a=1&key=first part';
		if ( 'gravity-forms' === $plugin ) {
			$ends = \GFAPI::get_form( $id )['confirmations'];

			$ends['c2'] = array( 'url' => $url . '#top', 'queryString' => 'who={Your name:1}&token=second' ) + $ends['c2'];
			$ends['c3'] = array( 'id' => 'c3', 'name' => 'Page', 'type' => 'page', 'pageId' => $page, 'queryString' => 'who={Your name:1}&token=third' );
			\GFFormsModel::update_form_meta( $id, $ends, 'confirmations' );
			$whole = array( $url . '&who={Your name:1}&token=second#top', 'who={Your name:1}&token=third' );
		} else {
			$data = json_decode( get_post( $id )->post_content, true );

			$data['settings']['confirmations'][2]['redirect'] = $url . '&who={field_id="1"}&token=second';
			$data['settings']['confirmations'][3]             = array( 'name' => 'Page', 'type' => 'page', 'page' => (string) $page, 'page_url_parameters' => 'who={field_id="1"}&token=third' );
			$wpdb->update( $wpdb->posts, array( 'post_content' => wp_json_encode( $data ) ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			$whole = array( $url . '&who={field_id="1"}&token=second', 'who={field_id="1"}&token=third' );
		}
		$change = array( 'action' => 'confirmation', 'confirmation' => $ending, 'url' => 'https://elsewhere.example.org/other' );
		$cases  = array(
			array( $this->copy( $plugin, $id ), $whole ),
			array( $this->status( $plugin, $id, 'trash' ), $whole ),
			array( $this->run_ability( 'update-form', array( 'plugin' => $plugin, 'form_id' => $id, 'expected' => $this->version( $plugin, $id ), 'changes' => array( $change ) ) ), array( $whole[0] . "\n→ \"Away\": sent to https://elsewhere.example.org/other" ) ),
		);
		foreach ( $cases as list( $asked, $addresses ) ) {
			$this->assertRefused( 'approval_required', $asked );
			$card  = $this->card( $asked );
			$items = implode( "\n", array_merge( ...array_column( $card['lists'], 'items' ) ) );
			foreach ( $addresses as $address ) {
				$this->assertStringContainsString( $address, $items );
			}
			$told = $asked->get_error_message() . Mailer::preview_text( Guard::get_approval( (int) $asked->get_error_data()['approval_id'] ) );
			$this->assertStringContainsString( 'https://elsewhere.example.org/', $told );
			foreach ( array( 'first', 'part', 'second', 'third', 'who=' ) as $kept ) {
				$this->assertStringNotContainsString( $kept, $told );
			}
		}
	}

	/**
	 * @testWith ["update-form"]
	 *           ["create-form"]
	 */
	public function test_an_approval_email_leaves_out_what_a_new_redirect_passes_on( string $tool ): void {
		$url   = 'https://elsewhere.example.org/other?secret=1#mark';
		$id    = $this->form( 'gravity-forms' );
		$input = array(
			'update-form' => array( 'plugin' => 'gravity-forms', 'form_id' => $id, 'expected' => $this->version( 'gravity-forms', $id ), 'changes' => array( array( 'action' => 'confirmation', 'confirmation' => 'c2', 'url' => $url ) ) ),
			'create-form' => array( 'plugin' => 'gravity-forms', 'title' => 'New', 'fields' => array( array( 'type' => 'text', 'label' => 'Name' ) ), 'confirmation' => array( 'url' => $url ) ),
		);
		$asked = $this->assertRefused( 'approval_required', $this->run_ability( $tool, $input[ $tool ] ) );
		$this->assertStringContainsString( 'other?secret=1#mark', wp_json_encode( $this->card( $asked )['lists'], JSON_UNESCAPED_SLASHES ) );
		$email = Mailer::email_preview( Guard::get_approval( (int) $asked->get_error_data()['approval_id'] ) );
		$this->assertStringContainsString( '"url": "https://elsewhere.example.org/other"', $email['text'] );
		$this->assertStringNotContainsString( 'secret=', $email['text'] . ( $email['html'] ?? '' ) );
		$this->assertStringNotContainsString( '#mark', $email['text'] . ( $email['html'] ?? '' ) );
		$this->assertFalse( $email['complete'], 'no buttons without all of it' );
	}

	public function test_an_empty_form_an_add_on_left_behind_is_named(): void {
		$id    = $this->form( 'gravity-forms' );
		$break = static function ( $value, $form ) use ( $id ) {
			if ( $form > $id ) {
				throw new \RuntimeException( 'Broken add-on' );
			}
			return $value;
		};
		$calls = array(
			function () use ( $id ) {
				return $this->copy( 'gravity-forms', $id );
			},
			function () {
				return $this->run_ability( 'create-form', array( 'plugin' => 'gravity-forms', 'title' => 'Half', 'fields' => array( array( 'type' => 'text', 'label' => 'Name' ) ) ) );
			},
		);
		foreach ( $calls as $call ) {
			add_filter( 'gform_form_update_meta', $break, 10, 2 );
			$result = $call();
			if ( isset( $result->get_error_data()['approval_id'] ) ) {
				Guard::decide( (int) $result->get_error_data()['approval_id'], 'approved', $this->admin_id );
				$result = $call();
			}
			$message = $this->assertRefused( 'save_stopped', $result )->get_error_message();
			remove_filter( 'gform_form_update_meta', $break, 10 );
			global $wpdb;
			$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', \GFFormsModel::get_form_table_name() ) );
			$this->assertGreaterThan( $id, $left );
			$this->assertStringContainsString( "has the ID $left.", $message );
			$this->assertStringNotContainsString( 'changed nothing', $message );
		}
		$this->assertSame( '0', $this->whole( 'gravity-forms', $id )['is_trash'] );
	}

	/** @dataProvider plugins */
	public function test_a_copy_can_be_kept_from_whoever_may_not_make_forms( string $plugin ): void {
		$id = $this->form( $plugin );
		$this->assertDeniedFor( 'author', 'duplicate-form', array( 'plugin' => $plugin, 'form_id' => $id, 'title' => 'X' ) );
		foreach ( array( 'trash', 'restore', 'inactive' ) as $status ) {
			$this->assertDeniedFor( 'author', 'set-form-status', array( 'plugin' => $plugin, 'form_id' => $id, 'status' => $status ) );
		}
	}

	private function user_with( string ...$caps ): void {
		$user = get_user_by( 'id', $this->as_role( 'author' ) );
		foreach ( $caps as $cap ) {
			$user->add_cap( $cap );
		}
		wp_set_current_user( 0 );
		wp_set_current_user( $user->ID );
	}

	private function assertDenied( $result, string $message ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), $message );
	}

	public function test_each_gravity_action_needs_its_own_right(): void {
		$id = $this->form( 'gravity-forms' );
		$this->user_with( 'gravityforms_edit_forms' );
		$this->assertRefused( 'approval_required', $this->status( 'gravity-forms', $id, 'inactive' ) );
		$this->assertDenied( $this->status( 'gravity-forms', $id, 'trash' ), 'trash' );
		$this->assertDenied( $this->copy( 'gravity-forms', $id ), 'copy' );
		$this->user_with( 'gravityforms_delete_forms' );
		$this->assertRefused( 'approval_required', $this->status( 'gravity-forms', $id, 'trash' ) );
		$this->assertDenied( $this->status( 'gravity-forms', $id, 'inactive' ), 'turn off' );

		$entry = $this->entry( $id );
		$needs = array(
			'read'    => array( true, 'gravityforms_edit_entries' ),
			'starred' => array( true, 'gravityforms_edit_entries' ),
			'spam'    => array( false, 'gravityforms_edit_entries' ),
			'trash'   => array( true, 'gravityforms_delete_entries' ),
			'note'    => array( 'Called back', 'gravityforms_edit_entry_notes' ),
		);
		$caps  = array_unique( array_column( $needs, 1 ) );
		foreach ( $needs as $action => list( $value, $cap ) ) {
			$this->user_with( 'gravityforms_view_entries', ...array_diff( $caps, array( $cap ) ) );
			$this->assertDenied( $this->sort_entries( $id, array( $entry ), array( $action => $value ) ), $action );
			$this->user_with( $cap );
			$this->assertDenied( $this->sort_entries( $id, array( $entry ), array( $action => $value ) ), $action . ' without the right to see entries' );
			$this->user_with( 'gravityforms_view_entries', $cap );
			$result = $this->sort_entries( $id, array( $entry ), array( $action => $value ) );
			$this->assertNotSame( 'ability_invalid_permissions', is_wp_error( $result ) ? $result->get_error_code() : '', $action );
		}
	}

	public function test_gravity_actions_follow_the_role_ceiling(): void {
		$id    = $this->form( 'gravity-forms' );
		$entry = $this->entry( $id );
		RoleCeiling::activate( get_current_user_id(), 'administrator' );
		$this->assertRefused( 'approval_required', $this->status( 'gravity-forms', $id, 'trash' ) );
		$this->assertOk( $this->sort_entries( $id, array( $entry ), array( 'read' => true ) ) );
		RoleCeiling::activate( get_current_user_id(), 'editor' );
		$this->assertDenied( $this->status( 'gravity-forms', $id, 'trash' ), 'trash' );
		$this->assertDenied( $this->copy( 'gravity-forms', $id ), 'copy' );
		$this->assertDenied( $this->sort_entries( $id, array( $entry ), array( 'read' => false ) ), 'entry' );
	}

	private function entry( int $form, array $over = array() ): int {
		$id = \GFAPI::add_entry( $over + array( 'form_id' => $form, '1' => 'Private answer', '2' => self::EMAIL ) );
		$this->assertNotWPError( $id );
		return (int) $id;
	}

	private function sort_entries( int $form, array $entries, array $change, string $plugin = 'gravity-forms' ) {
		return $this->run_ability( 'update-form-entry', array( 'plugin' => $plugin, 'form_id' => $form, 'entry_ids' => $entries ) + $change );
	}

	/** The row, the answers, the kept earlier status and the notes of an entry, as stored. */
	private function stored_entry( int $id ): array {
		global $wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT status, is_read, is_starred, post_id FROM %i WHERE id = %d', \GFFormsModel::get_entry_table_name(), $id ), ARRAY_A );
		$meta = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE entry_id = %d ORDER BY meta_key', \GFFormsModel::get_entry_meta_table_name(), $id ), ARRAY_A );
		return $row + array( 'meta' => array_column( $meta, 'meta_value', 'meta_key' ), 'notes' => wp_list_pluck( \GFAPI::get_notes( array( 'entry_id' => $id ) ) ?: array(), 'value' ) );
	}

	private function spam_on(): void {
		add_filter( 'gform_entry_is_spam', '__return_false' );
	}

	public function entry_changes(): array {
		return array(
			'read'      => array( array( 'read' => true ), array( 'is_read' => '1' ) ),
			'unread'    => array( array( 'read' => false ), array( 'is_read' => '0' ), array( 'is_read' => 1 ) ),
			'star'      => array( array( 'starred' => true ), array( 'is_starred' => '1' ) ),
			'no star'   => array( array( 'starred' => false ), array( 'is_starred' => '0' ), array( 'is_starred' => 1 ) ),
			'spam'      => array( array( 'spam' => true ), array( 'status' => 'spam' ) ),
			'not spam'  => array( array( 'spam' => false ), array( 'status' => 'active' ), array( 'status' => 'spam' ) ),
			'trash'     => array( array( 'trash' => true ), array( 'status' => 'trash' ) ),
			'restore'   => array( array( 'trash' => false ), array( 'status' => 'active' ), array( 'status' => 'trash' ) ),
			'several'   => array( array( 'trash' => true, 'read' => true, 'starred' => true, 'note' => 'Done' ), array( 'status' => 'trash', 'is_read' => '1', 'is_starred' => '1' ) ),
		);
	}

	/** @dataProvider entry_changes */
	public function test_one_and_several_gravity_entries_change_and_come_back( array $change, array $after, array $start = array() ): void {
		$this->need( 'gravity-forms' );
		$this->spam_on();
		$form = $this->form( 'gravity-forms' );
		foreach ( array( 1, 3 ) as $count ) {
			$ids    = array();
			$before = array();
			for ( $i = 0; $i < $count; $i++ ) {
				$ids[] = $this->entry( $form );
				foreach ( $start as $column => $value ) {
					\GFFormsModel::update_entry_property( $ids[ $i ], $column, $value, false, true );
				}
				$before[ $ids[ $i ] ] = $this->stored_entry( $ids[ $i ] );
			}
			$result = $this->assertOk( $this->sort_entries( $form, $ids, $change ) );
			$this->assertSame( $ids, array_column( $result['changed'], 'entry_id' ) );
			$this->assertSame( array(), $result['failed'] );
			foreach ( $ids as $id ) {
				$now = $this->stored_entry( $id );
				$this->assertSame( array_replace( array_diff_key( $before[ $id ], array( 'meta' => 1, 'notes' => 1 ) ), $after ), array_diff_key( $now, array( 'meta' => 1, 'notes' => 1 ) ) );
				$this->assertSame( 'Private answer', $now['meta']['1'], 'the answers stay' );
				$this->assertCount( isset( $change['note'] ) ? 1 : 0, $now['notes'] );
			}
			$this->assertSame( $count > 1, isset( $result['batch_id'] ) );
			$this->undo( array( 'change_id' => $result['batch_id'] ?? $result['changed'][0]['change_id'] ) );
			foreach ( $ids as $id ) {
				$this->assertSame( $before[ $id ], $this->stored_entry( $id ) );
			}
		}
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_restored_entry_goes_back_to_spam_when_it_came_from_there(): void {
		$form = $this->form( 'gravity-forms' );
		$this->spam_on();
		$id = $this->entry( $form );
		$this->assertOk( $this->sort_entries( $form, array( $id ), array( 'spam' => true ) ) );
		$this->assertOk( $this->sort_entries( $form, array( $id ), array( 'trash' => true ) ) );
		$this->assertRefused( 'in_trash', $this->sort_entries( $form, array( $id ), array( 'spam' => true ) ) );
		$this->assertSame( 'spam', $this->stored_entry( $id )['meta']['previous_status'], 'so the restore link of Gravity Forms works too' );
		$this->assertOk( $this->sort_entries( $form, array( $id ), array( 'trash' => false ) ) );
		$this->assertSame( 'spam', $this->stored_entry( $id )['status'] );
	}

	public function test_nothing_is_sent_or_made_when_entries_enter_or_leave_spam(): void {
		$form = $this->form( 'gravity-forms' );
		$this->spam_on();
		$heard = array();
		foreach ( array( 'gform_update_status', 'gform_post_update_entry_property', 'gform_pre_create_post' ) as $hook ) {
			add_action(
				$hook,
				static function ( $value ) use ( &$heard, $hook ) {
					$heard[] = $hook;
					return $value;
				}
			);
		}
		add_filter(
			'pre_http_request',
			static function ( $answer, $args, $url ) use ( &$heard ) {
				$heard[] = $url;
				return new \WP_Error( 'off', 'off' );
			},
			10,
			3
		);
		$id     = $this->entry( $form );
		$result = $this->assertOk( $this->sort_entries( $form, array( $id ), array( 'spam' => true ) ) );
		$this->assertStringContainsString( 'spam filter was not told', implode( ' ', $result['notes'] ) );
		$this->undo( $result['changed'][0] );
		$this->assertOk( $this->sort_entries( $form, array( $id ), array( 'spam' => true ) ) );
		$this->assertOk( $this->sort_entries( $form, array( $id ), array( 'spam' => false ) ) );
		$this->assertSame( array(), $heard );
		$this->assertSame( array(), $this->sent );
		// The same hooks do run for the trash, as they do in Gravity Forms.
		$result = $this->assertOk( $this->sort_entries( $form, array( $id ), array( 'trash' => true ) ) );
		$this->assertSame( array( 'gform_update_status', 'gform_post_update_entry_property' ), $heard );
		$this->assertSame( array(), $result['notes'] );
	}

	public function test_spam_needs_a_spam_folder(): void {
		$form = $this->form( 'gravity-forms' );
		$id   = $this->entry( $form );
		remove_all_filters( 'gform_entry_is_spam' );
		$refused = $this->assertRefused( 'not_supported', $this->sort_entries( $form, array( $id ), array( 'spam' => true ) ) );
		$this->assertStringContainsString( 'Gravity Forms', $refused->get_error_message() );
		$this->assertSame( 'active', $this->stored_entry( $id )['status'] );
	}

	public function test_only_trash_and_spam_wait_for_the_owner(): void {
		$form = $this->form( 'gravity-forms' );
		$this->spam_on();
		$ids = array( $this->entry( $form ), $this->entry( $form ) );
		$this->require_approval();
		foreach ( array( array( 'read' => true ), array( 'starred' => true ), array( 'note' => 'Hi' ) ) as $change ) {
			$this->assertOk( $this->sort_entries( $form, $ids, $change ) );
		}
		foreach ( array( 'trash', 'spam' ) as $action ) {
			$result = $this->approved(
				function () use ( $form, $ids, $action ) {
					return $this->sort_entries( $form, $ids, array( $action => true ) );
				}
			);
			$this->undo( array( 'change_id' => $result['batch_id'] ) );
		}
		$this->assertRefused( 'approval_required', $this->sort_entries( $form, $ids, array( 'trash' => true ) ) );
	}

	public function test_an_entry_that_changed_since_is_not_touched(): void {
		$form = $this->form( 'gravity-forms' );
		$id   = $this->entry( $form );
		$old  = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $id ) ) )['version'];
		$one  = $this->assertOk( $this->sort_entries( $form, array( $id ), array( 'read' => true, 'expected' => $old ) ) );
		$this->assertRefused( 'conflict', $this->sort_entries( $form, array( $id ), array( 'starred' => true, 'expected' => $old ) ) );
		$this->assertSame( '0', $this->stored_entry( $id )['is_starred'] );
		$this->assertOk( $this->sort_entries( $form, array( $id ), array( 'starred' => true, 'expected' => $one['version'] ) ) );
		// A star given later has nothing to do with undoing "read"; reading it again has.
		$this->undo( $one['changed'][0] );
		$this->assertSame( array( '0', '1' ), array( $this->stored_entry( $id )['is_read'], $this->stored_entry( $id )['is_starred'] ) );
		$two = $this->assertOk( $this->sort_entries( $form, array( $id ), array( 'read' => true ) ) );
		\GFFormsModel::update_entry_property( $id, 'is_read', 0 );
		$this->assertFalse( Journal::undo_change( $two['changed'][0]['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
	}

	public function test_a_batch_with_one_later_change_undoes_the_rest_and_says_so(): void {
		$form   = $this->form( 'gravity-forms' );
		$ids    = array( $this->entry( $form ), $this->entry( $form ) );
		$result = $this->assertOk( $this->sort_entries( $form, $ids, array( 'read' => true ) ) );
		\GFFormsModel::update_entry_property( $ids[0], 'is_read', 0 );
		$this->assertFalse( Journal::undo_change( $result['batch_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( '0', $this->stored_entry( $ids[1] )['is_read'] );
	}

	public function test_a_batch_with_a_wrong_entry_changes_nothing(): void {
		$form  = $this->form( 'gravity-forms' );
		$other = $this->entry( $this->form( 'gravity-forms', 'Other' ) );
		$id    = $this->entry( $form );
		foreach ( array( $other, 999999 ) as $wrong ) {
			$refused = $this->assertRefused( 'not_found', $this->sort_entries( $form, array( $id, $wrong ), array( 'read' => true ) ) );
			$this->assertStringContainsString( 'has no entry ' . $wrong, $refused->get_error_message() );
		}
		$this->assertRefused( 'not_found', $this->sort_entries( 999999, array( $id ), array( 'read' => true ) ) );
		$this->assertRefused( 'nothing_to_change', $this->sort_entries( $form, array( $id ), array() ) );
		$this->assertRefused( 'bad_input', $this->sort_entries( $form, array( $id ), array( 'spam' => false, 'trash' => true ) ) );
		$this->assertRefused( 'no_change', $this->sort_entries( $form, array( $id ), array( 'read' => false ) ) );
		$this->assertWPError( $this->sort_entries( $form, range( 1, 51 ), array( 'read' => true ) ) );
		$this->assertSame( '0', $this->stored_entry( $id )['is_read'] );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_a_note_says_who_wrote_it_and_stays_out_of_the_history(): void {
		global $wpdb;
		$form = $this->form( 'gravity-forms' );
		$ids  = array( $this->entry( $form ), $this->entry( $form ) );
		foreach ( array( '<b>Bold</b>', '  ' ) as $bad ) {
			$this->assertRefused( 'bad_note', $this->sort_entries( $form, $ids, array( 'note' => $bad ) ) );
		}
		$text   = 'Asked ' . self::EMAIL . " to call.\nAgain on Monday.";
		$result = $this->assertOk( $this->sort_entries( $form, $ids, array( 'note' => $text ) ) );
		$note   = \GFAPI::get_notes( array( 'entry_id' => $ids[0] ) )[0];
		$this->assertSame( "Written by an AI agent through Site Switchboard:\n" . $text, $note->value );
		$this->assertSame( (string) $this->admin_id, (string) $note->user_id );
		$this->assertSame( array(), $this->sent );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', Schema::table( 'changes' ) ), ARRAY_A ) as $row ) {
			$this->assertStringNotContainsString( 'Monday', wp_json_encode( $row ) );
			$this->assertStringNotContainsString( 'Private answer', wp_json_encode( $row ) );
			$this->assertStringNotContainsString( 'Monday', Diff::render( $row ) );
		}

		$both  = array( 'note' => $text, 'trash' => true );
		$shown = function () use ( $form, $ids, $both ): string {
			$asked = $this->assertRefused( 'approval_required', $this->sort_entries( $form, $ids, $both ) );
			$card  = wp_json_encode( $this->card( $asked ) );
			$this->assertStringContainsString( 'Monday', $card );
			$this->assertStringNotContainsString( 'Private answer', $card );
			return $card . $asked->get_error_message();
		};
		$this->require_approval();
		$this->assertStringNotContainsString( self::EMAIL, $shown() );
		Settings::update( array( 'share_customer_contact' => true ) );
		$this->assertStringContainsString( self::EMAIL, $shown() );

		$this->undo( array( 'change_id' => $result['batch_id'] ) );
		$this->assertSame( array(), $this->stored_entry( $ids[0] )['notes'] );
	}

	public function test_an_undo_leaves_the_notes_of_others(): void {
		$form = $this->form( 'gravity-forms' );
		$id   = $this->entry( $form );
		// Another plugin that adds a note of its own each time.
		add_action(
			'gform_post_note_added',
			static function ( $note, $entry, $user, $name, $text ): void {
				if ( 'Echo' !== $text ) {
					\GFAPI::add_note( $entry, 0, 'Other', 'Echo' );
				}
			},
			10,
			5
		);
		$result = $this->assertOk( $this->sort_entries( $form, array( $id ), array( 'note' => 'Mine' ) ) );
		$this->assertCount( 2, $this->stored_entry( $id )['notes'] );
		$this->undo( $result['changed'][0] );
		$this->assertSame( array( 'Echo' ), $this->stored_entry( $id )['notes'] );
	}

	public function test_plugins_without_entries_say_so(): void {
		foreach ( array( 'contact-form-7' => 'Contact Form 7', 'wpforms' => 'WPForms Lite' ) as $plugin => $name ) {
			$refused = $this->assertRefused( 'no_entries', $this->sort_entries( $this->form( $plugin ), array( 1 ), array( 'read' => true ), $plugin ) );
			$this->assertStringContainsString( $name . ' keeps no entries', $refused->get_error_message() );
		}
	}

	private function forget_store(): void {
		if ( function_exists( 'wpforms' ) ) {
			$registry = new \ReflectionProperty( wpforms(), 'registry' );
			$registry->setAccessible( true );
			$objects = $registry->getValue( wpforms() );
			unset( $objects['entry'] );
			$registry->setValue( wpforms(), $objects );
		}
	}

	public function test_entries_of_the_paid_wpforms_are_left_to_wpforms(): void {
		$form = $this->form( 'wpforms' );
		// Has none of the calls that change an entry, so any would end in an error.
		$store = new class() {
			public function get( $id, array $args = array() ) {
				return null;
			}
			public function get_entries( array $args, bool $count = false ) {
				return $count ? 0 : array();
			}
		};
		$this->forget_store();
		wpforms()->register_instance( 'entry', $store );
		foreach ( array( array( 'read' => true ), array( 'starred' => true ), array( 'spam' => true ), array( 'trash' => true ), array( 'note' => 'Hi' ) ) as $change ) {
			$refused = $this->assertRefused( 'not_supported', $this->sort_entries( $form, array( 1 ), $change, 'wpforms' ) );
			$this->assertStringContainsString( 'sorted on the entries screen of WPForms', $refused->get_error_message() );
		}
		$this->assertSame( array( 0, 0 ), array( $this->count_rows( 'changes' ), $this->count_rows( 'approvals' ) ) );
		$this->assertDeniedFor( 'author', 'update-form-entry', array( 'plugin' => 'wpforms', 'form_id' => $form, 'entry_ids' => array( 1 ), 'read' => true ) );
	}

	public function test_the_history_names_forms_in_the_trash_and_entries(): void {
		$form  = $this->form( 'gravity-forms' );
		$label = new \ReflectionMethod( ActivityScreen::class, 'object_label' );
		$label->setAccessible( true );
		$say    = static function ( int $change ) use ( $label ): string {
			return $label->invoke( null, Journal::get_change( $change ) );
		};
		$ids    = array( $this->entry( $form ), $this->entry( $form ) );
		$result = $this->assertOk( $this->sort_entries( $form, $ids, array( 'read' => true ) ) );
		$this->assertSame( 'on entries of form #' . $form, $say( $result['batch_id'] ) );
		$this->assertSame( 'on form entry #' . $ids[0], $say( $result['changed'][0]['change_id'] ) );
		$gone = $this->approved(
			function () use ( $form ) {
				return $this->status( 'gravity-forms', $form, 'trash' );
			}
		);
		$this->assertStringContainsString( '"Quote"', $say( $gone['change_id'] ) );
	}
}
