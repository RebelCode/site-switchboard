<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Settings;

class Test_Packs_Forms extends AbilitiesTestCase {

	private const EMAIL  = 'jane.doe@example.com';
	private const PHONE  = '+356 7912 3456';
	private const STREET = '14 Harbour Street';
	private const CARD   = '4111 1111 1111 1111';
	private const KEY    = 'sk_live_abcdefgh12345678';

	public function set_up(): void {
		parent::set_up();
		if ( null === Packs::get( 'forms' ) || ! wp_get_ability( 'site-switchboard/list-forms' ) ) {
			$this->markTestSkipped( 'No form plugin is installed in this test site.' );
		}
		$this->as_role( 'administrator' );
	}

	public function tear_down(): void {
		if ( function_exists( 'wpforms' ) ) {
			$registry = new \ReflectionProperty( wpforms(), 'registry' );
			$registry->setAccessible( true );
			$objects = $registry->getValue( wpforms() );
			unset( $objects['entry'] );
			$registry->setValue( wpforms(), $objects );
		}
		parent::tear_down();
	}

	private function need( string $plugin ): void {
		$there = array(
			'gravity' => class_exists( 'GFAPI' ),
			'cf7'     => class_exists( 'WPCF7_ContactForm' ),
			'wpforms' => function_exists( 'wpforms' ),
		);
		if ( ! $there[ $plugin ] ) {
			$this->markTestSkipped( $plugin . ' is not installed in this test site.' );
		}
	}

	private function share_contacts(): void {
		Settings::update( array( 'share_customer_contact' => true ) );
	}

	private function gravity_form(): int {
		$inputs = static function ( int $id, array $suffixes ): array {
			return array_map(
				static function ( $suffix ) use ( $id ) {
					return array(
						'id'    => $id . '.' . $suffix,
						'label' => 'Part ' . $suffix,
					);
				},
				$suffixes
			);
		};
		$form = array(
			'title'         => 'Quote request',
			'fields'        => array(
				array(
					'id'     => 1,
					'type'   => 'name',
					'label'  => 'Your name',
					'inputs' => $inputs( 1, array( 3, 6 ) ),
				),
				array(
					'id'         => 2,
					'type'       => 'email',
					'label'      => 'Email',
					'isRequired' => true,
				),
				array(
					'id'    => 3,
					'type'  => 'phone',
					'label' => 'Phone',
				),
				array(
					'id'     => 4,
					'type'   => 'address',
					'label'  => 'Where',
					'inputs' => $inputs( 4, array( 1, 2, 3, 4, 5, 6 ) ),
				),
				array(
					'id'    => 5,
					'type'  => 'textarea',
					'label' => 'Message',
				),
				array(
					'id'    => 6,
					'type'  => 'password',
					'label' => 'Choose one',
				),
				array(
					'id'    => 7,
					'type'  => 'text',
					'label' => 'API key',
				),
				array(
					'id'    => 8,
					'type'  => 'fileupload',
					'label' => 'Plans',
				),
				array(
					'id'    => 9,
					'type'  => 'list',
					'label' => '',
				),
				array(
					'id'     => 10,
					'type'   => 'repeater',
					'label'  => 'Other people',
					'fields' => array(
						array(
							'id'    => 11,
							'type'  => 'email',
							'label' => 'Their email',
						),
						array(
							'id'    => 12,
							'type'  => 'text',
							'label' => 'Room',
						),
					),
				),
				array(
					'id'               => 13,
					'type'             => 'select',
					'label'            => 'Send to',
					'choices'          => array(
						array(
							'text'  => 'Sales',
							'value' => 'sales@example.com',
						),
					),
					'conditionalLogic' => array(
						'actionType' => 'show',
						'logicType'  => 'all',
						'rules'      => array(
							array(
								'fieldId'  => 2,
								'operator' => 'is',
								'value'    => 'owner@example.com',
							),
						),
					),
				),
			),
			'notifications' => array(
				'n1' => array(
					'id'      => 'n1',
					'name'    => 'Admin',
					'to'      => 'owner@example.com',
					'toType'  => 'email',
					'bcc'     => 'books@example.com',
					'subject' => 'New quote',
					'message' => 'Post to https://hooks.slack.com/services/T000/B000/abcdefghijklmnopqrstuvwx for ' . self::KEY,
				),
			),
			'confirmations' => array(
				'c1' => array(
					'id'   => 'c1',
					'name' => 'Thanks',
					'type' => 'redirect',
					'url'  => 'https://example.com/thanks?token=abcdef123456',
				),
			),
			'gravityformsstripe' => array( 'secret_key' => 'addon-setting-value' ),
		);
		$id   = \GFAPI::add_form( $form );
		$this->assertNotWPError( $id );
		return (int) $id;
	}

	private function gravity_entry( int $form, array $over = array() ): int {
		$id = \GFAPI::add_entry(
			$over + array(
				'form_id'    => $form,
				'ip'         => '203.0.113.77',
				'user_agent' => 'Mozilla/5.0',
				'source_url' => 'https://example.com/quote?email=' . self::EMAIL,
				'1.3'        => 'Jane',
				'1.6'        => 'Doe',
				'2'          => self::EMAIL,
				'3'          => self::PHONE,
				'4.1'        => self::STREET,
				'4.3'        => 'Valletta',
				'4.5'        => 'VLT 1234',
				'5'          => 'Write to hidden.person@example.com, card ' . self::CARD . '.',
				'6'          => 'hunter2hunter2',
				'7'          => self::KEY,
				'8'          => '["https://example.com/uploads/plan.pdf"]',
				'9'          => serialize( array( 'Kitchen', 'Bath' ) ),
				'10'         => array(
					array(
						'11' => 'second@example.com',
						'12' => 'Attic',
					),
				),
			)
		);
		$this->assertNotWPError( $id );
		return (int) $id;
	}

	private function cf7_form(): int {
		$form = \WPCF7_ContactForm::get_template( array( 'title' => 'Contact' ) );
		$form->set_properties(
			array(
				'form'                => '<label> Your name [text* your-name] </label> [email* your-email] [select team "Sales|sales@example.com"] [quiz sum "1+1=?|2"] [submit "Send"]',
				'mail'                => array(
					'recipient'          => 'owner@example.com',
					'subject'            => '[your-subject]',
					'body'               => 'From [your-name] [your-email]',
					'additional_headers' => "Reply-To: [your-email]\nBcc: books@example.com",
				),
				'additional_settings' => 'addon_token: addon-setting-value',
			)
		);
		return (int) $form->save();
	}

	private function wpforms_form(): int {
		$data = array(
			'fields'   => array(
				'0' => array(
					'id'    => '0',
					'type'  => 'name',
					'label' => 'Name',
				),
				'1' => array(
					'id'    => '1',
					'type'  => 'email',
					'label' => 'Email',
				),
				'2' => array(
					'id'    => '2',
					'type'  => 'text',
					'label' => 'Phone number',
				),
				'3' => array(
					'id'    => '3',
					'type'  => 'password',
					'label' => 'Code',
				),
				'4' => array(
					'id'      => '4',
					'type'    => 'payment-select',
					'label'   => 'Plan',
					'choices' => array( '1' => array( 'label' => 'Basic' ) ),
				),
			),
			'settings' => array(
				'notification_enable' => '1',
				'antispam_secret'     => 'addon-setting-value',
				'notifications'       => array(
					'1' => array(
						'email'   => 'owner@example.com',
						'subject' => 'Hi',
						'message' => '{all_fields}',
					),
				),
				'confirmations'       => array(
					'1' => array(
						'type'    => 'message',
						'message' => 'Thanks',
					),
				),
			),
			'providers' => array( 'x' => array( 'api' => 'addon-setting-value' ) ),
		);
		return (int) wp_insert_post(
			array(
				'post_type'    => 'wpforms',
				'post_status'  => 'publish',
				'post_title'   => 'Signup',
				'post_content' => wp_slash( wp_json_encode( $data ) ),
			)
		);
	}

	private function wpforms_store( int $form, int $count = 1 ): void {
		$rows = array();
		for ( $i = $count; $i > 0; $i-- ) {
			$rows[ $i ] = (object) array(
				'entry_id'   => $i,
				'form_id'    => $form,
				'status'     => '',
				'viewed'     => $i % 2,
				'starred'    => 0,
				'date'       => '2026-03-0' . ( 1 + $i % 9 ) . ' 12:00:00',
				'ip_address' => '203.0.113.77',
				'user_agent' => 'Mozilla/5.0',
				'fields'     => wp_json_encode(
					array(
						'0' => array(
							'id'    => 0,
							'type'  => 'name',
							'name'  => 'Name',
							'value' => 'Jane Doe',
						),
						'1' => array(
							'id'    => 1,
							'type'  => 'email',
							'name'  => 'Email',
							'value' => self::EMAIL,
						),
						'2' => array(
							'id'    => 2,
							'type'  => 'text',
							'name'  => 'Phone number',
							'value' => self::PHONE,
						),
						'3' => array(
							'id'    => 3,
							'type'  => 'password',
							'name'  => 'Code',
							'value' => 'hunter2hunter2',
						),
					)
				),
			);
		}
		$store = new class( $rows ) {
			private $rows;
			public function __construct( array $rows ) {
				$this->rows = $rows;
			}
			public function get( $id, array $args = array() ) {
				return $this->rows[ $id ] ?? null;
			}
			public function get_entries( array $args, bool $count = false ) {
				$rows = array_values(
					array_filter(
						$this->rows,
						static function ( $row ) use ( $args ) {
							return $row->form_id === $args['form_id'] && ( $args['status'] ?? '' ) === $row->status;
						}
					)
				);
				return $count ? count( $rows ) : array_slice( $rows, $args['offset'] ?? 0, $args['number'] ?? 30 );
			}
		};
		wpforms()->register_instance( 'entry', $store );
	}

	private function json( $result ): string {
		return (string) wp_json_encode( $this->assertOk( $result ), JSON_UNESCAPED_SLASHES );
	}

	private function assertHidesContacts( string $json ): void {
		foreach ( array( self::EMAIL, '7912 3456', self::STREET, 'VLT 1234', '203.0.113.77', 'hidden.person@', 'second@example.com', 'Mozilla', 'plan.pdf' ) as $value ) {
			$this->assertStringNotContainsString( $value, $json, $value );
		}
	}

	private function assertHoldsNoSecret( string $json ): void {
		foreach ( array( self::CARD, '4111111111111111', 'hunter2', self::KEY ) as $value ) {
			$this->assertStringNotContainsString( $value, $json, $value );
		}
	}

	public function test_lists_the_forms_of_each_plugin(): void {
		$expected = array();
		if ( class_exists( 'GFAPI' ) ) {
			$id = $this->gravity_form();
			$this->gravity_entry( $id );
			$expected['gravity-forms'] = $id;
		}
		if ( class_exists( 'WPCF7_ContactForm' ) ) {
			$expected['contact-form-7'] = $this->cf7_form();
		}
		if ( function_exists( 'wpforms' ) ) {
			$expected['wpforms'] = $this->wpforms_form();
			$page                = self::factory()->post->create(
				array(
					'post_type'  => 'page',
					'post_title' => 'Join us',
				)
			);
			update_post_meta( $expected['wpforms'], 'wpforms_form_locations', array( array( 'id' => $page ) ) );
		}
		foreach ( $expected as $plugin => $id ) {
			$result = $this->assertOk( $this->run_ability( 'list-forms', array( 'plugin' => $plugin ) ) );
			$rows   = wp_list_filter( $result['items'], array( 'id' => $id ) );
			$this->assertCount( 1, $rows, $plugin );
			$row = reset( $rows );
			$this->assertTrue( $row['active'] );
			$this->assertNotSame( '', $row['changed'] );
			$this->assertSame( 'gravity-forms' === $plugin ? 1 : null, $row['entries'] ?? null );
			if ( 'wpforms' === $plugin ) {
				$this->assertSame( 'Join us', $row['placed_on'][0]['title'] );
			}
		}
		$all = $this->assertOk( $this->run_ability( 'list-forms', array( 'limit' => 100 ) ) );
		$this->assertGreaterThanOrEqual( count( $expected ), $all['total'] );
		foreach ( $expected as $plugin => $id ) {
			$this->assertNotEmpty( wp_list_filter( $all['items'], array( 'plugin' => $plugin, 'id' => $id ) ) );
		}
		$names       = array(
			'gravity-forms'  => 'Gravity Forms',
			'contact-form-7' => 'Contact Form 7',
			'wpforms'        => 'WPForms',
		);
		$description = wp_get_ability( 'site-switchboard/list-forms' )->get_description();
		foreach ( array_keys( $expected ) as $plugin ) {
			$this->assertStringContainsString( $names[ $plugin ], $description );
		}
	}

	public function test_reads_a_gravity_form_without_addresses_secrets_or_addon_settings(): void {
		$this->need( 'gravity' );
		$id    = $this->gravity_form();
		$input = array(
			'plugin'  => 'gravity-forms',
			'form_id' => $id,
		);
		$form  = $this->assertOk( $this->run_ability( 'get-form', $input ) );
		$json  = $this->json( $form );
		$this->assertSame( 'Quote request', $form['title'] );
		$this->assertTrue( $form['fields'][1]['required'] );
		$this->assertSame( 'Field 9', $form['fields'][8]['label'] );
		$this->assertSame( 'Their email', $form['fields'][9]['fields'][0]['label'] );
		$this->assertSame( array( 'Sales' ), $form['fields'][10]['choices'] );
		$this->assertStringContainsString( 'show when all of: field 2 is', $form['fields'][10]['conditions'] );
		$this->assertSame( 'o***@e***.com', $form['notifications'][0]['to'] );
		foreach ( array( 'owner@example.com', 'books@example.com', 'sales@example.com', 'addon-setting-value', self::KEY, 'abcdefghijklmnopqrstuvwx', 'abcdef123456' ) as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $json, $hidden );
		}
		$this->assertSame( $form['version'], $this->run_ability( 'get-form', $input )['version'] );

		$this->share_contacts();
		$shared = $this->assertOk( $this->run_ability( 'get-form', $input ) );
		$this->assertSame( 'owner@example.com', $shared['notifications'][0]['to'] );
		$this->assertStringNotContainsString( self::KEY, $this->json( $shared ) );
	}

	public function test_reads_contact_form_7_and_says_it_keeps_no_entries(): void {
		$this->need( 'cf7' );
		$id   = $this->cf7_form();
		$form = $this->assertOk(
			$this->run_ability(
				'get-form',
				array(
					'plugin'  => 'contact-form-7',
					'form_id' => $id,
				)
			)
		);
		$json = $this->json( $form );
		$this->assertSame( array( 'your-name', 'your-email', 'team', 'sum' ), array_column( $form['fields'], 'id' ) );
		$this->assertSame( 'Your name', $form['fields'][0]['label'] );
		$this->assertSame( '[your-email]', $form['notifications'][0]['reply_to'] );
		$this->assertSame( 'b***@e***.com', $form['notifications'][0]['bcc'] );
		foreach ( array( 'owner@example.com', 'sales@example.com', 'addon-setting-value', '1+1=?|2' ) as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $json, $hidden );
		}
		foreach ( array( 'list-form-entries' => array( 'form_id' => $id ), 'get-form-entry' => array( 'entry_id' => 1 ) ) as $tool => $input ) {
			$result = $this->run_ability( $tool, array( 'plugin' => 'contact-form-7' ) + $input );
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_no_entries', $result->get_error_code() );
			$this->assertStringContainsString( 'Contact Form 7', $result->get_error_message() );
		}
	}

	public function test_reads_a_wpforms_lite_form_and_says_it_keeps_no_entries(): void {
		$this->need( 'wpforms' );
		$id   = $this->wpforms_form();
		$form = $this->assertOk(
			$this->run_ability(
				'get-form',
				array(
					'plugin'  => 'wpforms',
					'form_id' => $id,
				)
			)
		);
		$this->assertSame( array( 'Basic' ), $form['fields'][4]['choices'] );
		$this->assertSame( 'o***@e***.com', $form['notifications'][0]['to'] );
		$this->assertTrue( $form['notifications'][0]['active'] );
		$this->assertStringNotContainsString( 'addon-setting-value', $this->json( $form ) );

		$result = $this->run_ability(
			'list-form-entries',
			array(
				'plugin'  => 'wpforms',
				'form_id' => $id,
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_no_entries', $result->get_error_code() );
		$this->assertStringContainsString( 'WPForms Lite', $result->get_error_message() );
	}

	public function test_gravity_entries_are_masked_until_the_site_shares_contact_details(): void {
		$this->need( 'gravity' );
		$form  = $this->gravity_form();
		$entry = $this->gravity_entry( $form );
		$calls = array(
			'get-form-entry'    => array(
				'plugin'   => 'gravity-forms',
				'entry_id' => $entry,
			),
			'list-form-entries' => array(
				'plugin'  => 'gravity-forms',
				'form_id' => $form,
			),
		);
		foreach ( $calls as $tool => $input ) {
			$json = $this->json( $this->run_ability( $tool, $input ) );
			$this->assertHidesContacts( $json );
			$this->assertHoldsNoSecret( $json );
			$this->assertStringContainsString( 'J. Doe', $json );
		}
		$full   = $this->assertOk( $this->run_ability( 'get-form-entry', $calls['get-form-entry'] ) );
		$values = array_column( $full['fields'], 'value', 'label' );
		$this->assertSame( 'j***@e***.com', $values['Email'] );
		$this->assertSame( '***56', $values['Phone'] );
		$this->assertSame( array( 'street' => '[redacted]', 'city' => 'Valletta', 'zip' => '[redacted]' ), $values['Where'] );
		$this->assertSame( '1 uploaded file, link not shared', $values['Plans'] );
		$this->assertSame( array( 'Kitchen', 'Bath' ), $values['Field 9'] );
		$this->assertSame( 'Attic', $values['Other people'][0][1]['value'] );
		$this->assertSame( '[not shared]', $values['API key'] );
		$this->assertSame( '203.0.x.x', $full['ip'] );

		$this->share_contacts();
		$json = $this->json( $this->run_ability( 'get-form-entry', $calls['get-form-entry'] ) );
		foreach ( array( self::EMAIL, self::PHONE, self::STREET, 'second@example.com', 'plan.pdf', '203.0.113.77' ) as $value ) {
			$this->assertStringContainsString( $value, $json );
		}
		$this->assertHoldsNoSecret( $json );
	}

	public function test_a_search_cannot_confirm_what_is_masked(): void {
		$this->need( 'gravity' );
		$form = $this->gravity_form();
		$this->gravity_entry( $form );
		$search = function ( string $term ) use ( $form ) {
			return $this->run_ability(
				'list-form-entries',
				array(
					'plugin'  => 'gravity-forms',
					'form_id' => $form,
					'search'  => $term,
				)
			);
		};
		$this->assertSame( 'site_switchboard_search_refused', $search( self::EMAIL )->get_error_code() );
		foreach ( array( 'jane.doe', 'hidden.person', '7912', '3456', 'Harbour', 'VLT 1234', 'hunter2', 'sk_live', '4111', 'plan.pdf', 'not shared', 'Kitchenette' ) as $term ) {
			$this->assertSame( 0, $search( $term )['total'], $term );
		}
		foreach ( array( 'Doe', 'valletta', 'Attic', 'Kitchen' ) as $term ) {
			$this->assertSame( 1, $search( $term )['total'], $term );
		}
		$this->share_contacts();
		foreach ( array( self::EMAIL, '7912', 'Harbour' ) as $term ) {
			$this->assertSame( 1, $search( $term )['total'], $term );
		}
		$this->assertSame( 0, $search( 'hunter2' )['total'] );
	}

	public function test_pages_filters_and_dates_thousands_of_entries(): void {
		$this->need( 'gravity' );
		global $wpdb;
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$form = $this->gravity_form();
		for ( $i = 1; $i <= 2100; $i++ ) {
			$wpdb->insert(
				\GFFormsModel::get_entry_table_name(),
				array(
					'form_id'      => $form,
					'date_created' => 1 === $i ? '2026-01-31 20:00:00' : '2026-03-10 10:00:00',
					'status'       => 2 === $i ? 'spam' : 'active',
					'is_read'      => 3 === $i ? 0 : 1,
					'is_starred'   => 4 === $i ? 1 : 0,
				)
			);
		}
		$first = (int) $wpdb->insert_id - 2099;
		$wpdb->insert(
			\GFFormsModel::get_entry_meta_table_name(),
			array(
				'form_id'    => $form,
				'entry_id'   => $first,
				'meta_key'   => '5',
				'meta_value' => 'the oldest one',
			)
		);
		$list = function ( array $input ) use ( $form ) {
			return $this->assertOk(
				$this->run_ability(
					'list-form-entries',
					$input + array(
						'plugin'  => 'gravity-forms',
						'form_id' => $form,
					)
				)
			);
		};
		$page = $list( array( 'limit' => 50, 'page' => 3 ) );
		$this->assertSame( 2099, $page['total'] );
		$this->assertCount( 50, $page['items'] );
		$this->assertSame( 1, $list( array( 'status' => 'spam' ) )['total'] );
		$this->assertSame( 1, $list( array( 'status' => 'unread' ) )['total'] );
		$this->assertSame( 1, $list( array( 'status' => 'starred' ) )['total'] );
		// 20:00 UTC on 31 January is 1 February in Auckland.
		$this->assertSame( 1, $list( array( 'from' => '2026-02-01', 'to' => '2026-02-01' ) )['total'] );
		$found = $list( array( 'search' => 'oldest' ) );
		$this->assertSame( 1, $found['total'] );
		$this->assertSame( $first, $found['items'][0]['id'] );
	}

	public function test_wpforms_entries_are_read_through_the_paid_store(): void {
		$this->need( 'wpforms' );
		$form = $this->wpforms_form();
		$this->wpforms_store( $form, 450 );
		$input = array(
			'plugin'  => 'wpforms',
			'form_id' => $form,
		);
		$page  = $this->assertOk( $this->run_ability( 'list-form-entries', $input + array( 'limit' => 10, 'page' => 2 ) ) );
		$this->assertSame( 450, $page['total'] );
		$this->assertSame( 440, $page['items'][0]['id'] );
		$this->assertSame( 225, $this->run_ability( 'list-form-entries', $input + array( 'status' => 'unread' ) )['total'] );
		$this->assertSame( 50, $this->run_ability( 'list-form-entries', $input + array( 'from' => '2026-03-02', 'to' => '2026-03-02' ) )['total'] );
		$this->assertSame( 0, $this->run_ability( 'list-form-entries', $input + array( 'search' => '7912' ) )['total'] );

		$one  = $this->run_ability( 'get-form-entry', array( 'plugin' => 'wpforms', 'entry_id' => 7 ) );
		$json = $this->json( $one );
		$this->assertHidesContacts( $json );
		$this->assertHoldsNoSecret( $json );
		$this->assertSame( '***56', array_column( $one['fields'], 'value', 'label' )['Phone number'] );
	}

	public function test_no_permission_no_forms(): void {
		$tools = array();
		foreach ( array( 'gravity' => 'gravity-forms', 'cf7' => 'contact-form-7', 'wpforms' => 'wpforms' ) as $key => $plugin ) {
			$there = 'gravity' === $key ? class_exists( 'GFAPI' ) : ( 'cf7' === $key ? class_exists( 'WPCF7_ContactForm' ) : function_exists( 'wpforms' ) );
			if ( ! $there ) {
				continue;
			}
			$id      = 'gravity' === $key ? $this->gravity_form() : ( 'cf7' === $key ? $this->cf7_form() : $this->wpforms_form() );
			$tools[] = array( 'list-forms', array( 'plugin' => $plugin ) );
			$tools[] = array( 'get-form', array( 'plugin' => $plugin, 'form_id' => $id ) );
			$tools[] = array( 'list-form-entries', array( 'plugin' => $plugin, 'form_id' => $id ) );
			$tools[] = array( 'get-form-entry', array( 'plugin' => $plugin, 'entry_id' => 'gravity' === $key ? $this->gravity_entry( $id ) : 1 ) );
		}
		$tools[] = array( 'list-forms', array() );
		foreach ( $tools as list( $tool, $input ) ) {
			$this->assertDeniedFor( 'subscriber', $tool, $input );
		}
		foreach ( array( 'list-forms', 'get-form', 'list-form-entries', 'get-form-entry' ) as $tool ) {
			$this->assertFalse( Support::listable( 'site-switchboard/' . $tool ), $tool );
		}
	}

	public function test_permission_for_one_plugin_opens_only_that_plugin(): void {
		$this->need( 'gravity' );
		$this->need( 'cf7' );
		$form  = $this->gravity_form();
		$entry = $this->gravity_entry( $form );
		$cf7   = $this->cf7_form();

		$this->as_role( 'subscriber' );
		wp_get_current_user()->add_cap( 'gravityforms_view_entries' );

		$listed = $this->assertOk( $this->run_ability( 'list-forms', array( 'limit' => 100 ) ) );
		$this->assertSame( array( 'gravity-forms' ), array_values( array_unique( array_column( $listed['items'], 'plugin' ) ) ) );
		$this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) );
		foreach ( array(
			array( 'get-form', array( 'plugin' => 'gravity-forms', 'form_id' => $form ) ),
			array( 'get-form', array( 'plugin' => 'contact-form-7', 'form_id' => $cf7 ) ),
			array( 'list-forms', array( 'plugin' => 'contact-form-7' ) ),
			array( 'list-form-entries', array( 'plugin' => 'contact-form-7', 'form_id' => $cf7 ) ),
		) as list( $tool, $input ) ) {
			$result = $this->run_ability( $tool, $input );
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), $tool );
		}

		// Contact Form 7 lets whoever writes posts read forms, which says nothing about Gravity Forms.
		$this->as_role( 'editor' );
		$listed = $this->assertOk( $this->run_ability( 'list-forms', array( 'limit' => 100 ) ) );
		$this->assertSame( array( 'contact-form-7' ), array_values( array_unique( array_column( $listed['items'], 'plugin' ) ) ) );
		$result = $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_a_form_can_be_kept_from_a_user_who_reads_the_others(): void {
		$this->need( 'cf7' );
		$shut = $this->cf7_form();
		$open = $this->cf7_form();
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user, $args ) use ( $shut ) {
				return 'wpcf7_read_contact_form' === $cap && (int) ( $args[0] ?? 0 ) === $shut ? array( 'do_not_allow' ) : $caps;
			},
			20,
			4
		);
		$listed = $this->assertOk( $this->run_ability( 'list-forms', array( 'plugin' => 'contact-form-7', 'limit' => 100 ) ) );
		$this->assertNotContains( $shut, array_column( $listed['items'], 'id' ) );
		$this->assertContains( $open, array_column( $listed['items'], 'id' ) );
		$result = $this->run_ability( 'get-form', array( 'plugin' => 'contact-form-7', 'form_id' => $shut ) );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}
}
