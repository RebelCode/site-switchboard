<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Packs\Bundled\Forms;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsEdit;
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
		$this->forget_store();
		parent::tear_down();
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
							'label' => 'Product',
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

	private function wpforms_store( int $form, int $count = 1, array $stored = array() ): void {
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
					$stored ? $stored : array(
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
		$this->forget_store();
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
		$this->assertSame( array( '[not shared]', '[not shared]' ), $values['Field 9'] );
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
		foreach ( array( 'jane.doe', 'hidden.person', '7912', '3456', 'Harbour', 'VLT 1234', 'hunter2', 'sk_live', '4111', 'plan.pdf', 'not shared', 'redacted', 'Kitchen' ) as $term ) {
			$this->assertSame( 0, $search( $term )['total'], $term );
		}
		foreach ( array( 'Doe', 'valletta', 'Attic', 'write to' ) as $term ) {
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
		$this->assertSame( '[not shared]', array_column( $one['fields'], 'value', 'label' )['Phone number'] );
	}

	/**
	 * @param array<int,array<string,mixed>> $fields
	 * @param array<int|string,mixed>        $values
	 * @param array<string,mixed>            $form
	 * @return array{0:int,1:int} Form and entry ID.
	 */
	private function gravity( array $fields, array $values, array $form = array() ): array {
		$id = \GFAPI::add_form(
			$form + array(
				'title'  => 'Gaps',
				'fields' => $fields,
			)
		);
		$this->assertNotWPError( $id );
		$entry = \GFAPI::add_entry( $values + array( 'form_id' => $id ) );
		$this->assertNotWPError( $entry );
		return array( (int) $id, (int) $entry );
	}

	/**
	 * @return array<string,mixed> Label => value of one Gravity Forms entry.
	 */
	private function values( int $entry ): array {
		$result = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) );
		return array_column( $result['fields'], 'value', 'label' );
	}

	private function found( int $form, string $term ): int {
		return $this->assertOk(
			$this->run_ability(
				'list-form-entries',
				array(
					'plugin'  => 'gravity-forms',
					'form_id' => $form,
					'search'  => $term,
				)
			)
		)['total'];
	}

	public function test_what_a_visitor_types_into_a_choice_or_number_field_is_masked_by_its_label(): void {
		$this->need( 'gravity' );
		$choices = array(
			array(
				'text'  => 'Call my office',
				'value' => 'office',
			),
		);
		list( $form, $entry ) = $this->gravity(
			array(
				array(
					'id'    => 1,
					'type'  => 'number',
					'label' => 'Phone number',
				),
				array(
					'id'                => 2,
					'type'              => 'radio',
					'label'             => 'Which phone',
					'choices'           => $choices,
					'enableOtherChoice' => true,
				),
				array(
					'id'      => 3,
					'type'    => 'radio',
					'label'   => 'Phone preference',
					'choices' => $choices,
				),
				array(
					'id'                => 4,
					'type'              => 'radio',
					'label'             => 'Best email',
					'choices'           => $choices,
					'enableOtherChoice' => true,
				),
				array(
					'id'     => 5,
					'type'   => 'consent',
					'label'  => 'Email me news',
					'inputs' => array(
						array(
							'id'    => '5.1',
							'label' => 'Consent',
						),
					),
				),
			),
			array(
				'1'   => '79123456',
				'2'   => '7955 1234',
				'3'   => 'office',
				'4'   => 'ann at example dot org',
				'5.1' => '1',
			)
		);
		$values = $this->values( $entry );
		$this->assertSame( '[not shared]', $values['Phone number'] );
		$this->assertSame( '[not shared]', $values['Which phone'] );
		$this->assertSame( 'office', $values['Phone preference'] );
		$this->assertSame( '[not shared]', $values['Best email'] );
		$this->assertSame( 'Agreed', $values['Email me news'] );
		foreach ( array( '79123456', '7955', 'example dot' ) as $term ) {
			$this->assertSame( 0, $this->found( $form, $term ), $term );
		}
		$this->assertSame( 1, $this->found( $form, 'office' ) );
	}

	public function test_a_redirect_shows_no_login_and_nothing_it_passes_on(): void {
		$urls = array(
			'https://example.com/thanks?n={Your name:1}&ref=x' => 'https://example.com/thanks',
			'https://example.com?to=ann@example.org&ref=x'     => 'https://example.com',
			'https://example.com:8080#ann@example.org'         => 'https://example.com:8080',
			'//example.com/a?b'                                => '//example.com/a',
			'/thanks?to=ann@example.org'                       => '/thanks',
			'thanks/?a=b c'                                    => 'thanks/',
			'https://bob@example.com/a'                        => '[not shared]',
			'https://bob:le?ft@example.com/a'                  => '[not shared]',
			'https://bob:le#ft@example.com/a'                  => '[not shared]',
			'https://bob:le ft@example.com/a'                  => '[not shared]',
			'https://bob:le/ft@example.com/a'                  => '[not shared]',
			'https://{Your name:1}:pw@example.com/a'           => '[not shared]',
			'https://bob:left&#64;example.com/a'               => '[not shared]',
			'https:/\\bob:left@example.com/a'                  => '[not shared]',
			'/\\bob:left@example.com/a'                        => '[not shared]',
		);
		$line = array( 'name' => 'End', 'type' => 'redirect', 'page_id' => 0, 'message' => '', 'query' => 'x={Your name:1}' );
		foreach ( $urls as $url => $shown ) {
			$this->assertSame( $shown, Forms::bare_address( $url ), $url );
			$this->assertSame( '"End": sent to ' . $shown, FormsEdit::ending_line( $line + array( 'url' => $url ) ), $url );
		}
	}

	public function test_web_addresses_lose_their_query_and_encoded_addresses_are_masked(): void {
		$this->need( 'gravity' );
		list( $form, $entry ) = $this->gravity(
			array(
				array(
					'id'    => 1,
					'type'  => 'website',
					'label' => 'Website',
				),
				array(
					'id'    => 2,
					'type'  => 'textarea',
					'label' => 'Notes',
				),
			),
			array(
				'1'          => 'https://bob:pw@example.com/u/ann%40example.org/page?email=ann%40example.org#ann',
				'2'          => 'see /quote?who=ann%2540example.org or ann%40example.org or ann&#64;example.org',
				'source_url' => 'https://example.com/contact%20us?email=ann%40example.org&name=Ann',
			),
			array(
				'confirmations' => array(
					'c1' => array(
						'id'   => 'c1',
						'name' => 'Thanks',
						'type' => 'redirect',
						'url'  => 'https://example.com/thanks?to=ann%40example.org&n={Your name:1}&ref=left over',
					),
				),
				'notifications' => array(
					'n1' => array(
						'id'      => 'n1',
						'name'    => 'Admin',
						'to'      => '{admin_email}',
						'toType'  => 'email',
						'subject' => 'New',
						'message' => 'Open https://example.com/x?who=ann%40example.org or https://example.com/y?n={Your name:1}&who=left or https://example.com/z?n={field_id="1"}&who=over or https://{Your name:1}:bob@example.com/a now',
					),
				),
			)
		);
		$full = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) );
		$this->assertSame( 'https://example.com/contact us', $full['source_url'] );
		$this->assertSame( 'https://example.com/u/a***@e***.org/page', $full['fields'][0]['value'] );
		$definition = $this->assertOk( $this->run_ability( 'get-form', array( 'plugin' => 'gravity-forms', 'form_id' => $form ) ) );
		$this->assertSame( 'https://example.com/thanks', $definition['confirmations'][0]['url'] );
		foreach ( array( $this->json( $full ), $this->json( $definition ) ) as $json ) {
			foreach ( array( 'ann%', 'ann@', 'ann&#', 'who=', 'bob' ) as $hidden ) {
				$this->assertStringNotContainsString( $hidden, $json, $hidden );
			}
		}
		foreach ( array( 'ann', 'example.org?', 'who=', 'bob' ) as $term ) {
			$this->assertSame( 0, $this->found( $form, $term ), $term );
		}

		$this->share_contacts();
		$shared = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) );
		$this->assertStringContainsString( 'name=Ann', $shared['source_url'] );
	}

	public function test_fields_are_classified_by_how_gravity_stores_them(): void {
		$this->need( 'gravity' );
		$custom = static function ( int $id, string $input, string $label ): array {
			return array(
				'id'        => $id,
				'type'      => 'post_custom_field',
				'inputType' => $input,
				'label'     => $label,
			);
		};
		list( , $entry ) = $this->gravity(
			array(
				$custom( 1, 'email', 'Reach me' ),
				$custom( 2, 'phone', 'Or here' ),
				$custom( 3, 'fileupload', 'Attachment' ),
				$custom( 4, 'list', 'Products' ),
			),
			array(
				'1' => self::EMAIL,
				'2' => self::PHONE,
				'3' => 'https://example.com/uploads/plan.pdf',
				'4' => serialize( array( 'Attic' ) ),
			)
		);
		$values = $this->values( $entry );
		$this->assertSame( 'j***@e***.com', $values['Reach me'] );
		$this->assertSame( '***56', $values['Or here'] );
		$this->assertSame( '1 uploaded file, link not shared', $values['Attachment'] );
		$this->assertSame( array( 'Attic' ), $values['Products'] );
	}

	public function test_each_column_of_a_list_is_masked_like_a_field(): void {
		$this->need( 'gravity' );
		$columns = array();
		foreach ( array( 'Name', 'Phone', 'Email', 'Product' ) as $column ) {
			$columns[] = array(
				'text'  => $column,
				'value' => $column,
			);
		}
		list( $form, $entry ) = $this->gravity(
			array(
				array(
					'id'            => 1,
					'type'          => 'list',
					'label'         => 'People',
					'enableColumns' => true,
					'choices'       => $columns,
				),
			),
			array(
				'1' => serialize(
					array(
						array(
							'Name'  => 'Jane Doe',
							'Phone' => self::PHONE,
							'Email' => self::EMAIL,
							'Product' => 'Attic',
						),
					)
				),
			)
		);
		$row = $this->values( $entry )['People'][0];
		$this->assertSame( array( '[not shared]', '[not shared]', '[not shared]', 'Attic' ), array_column( $row, 'value' ) );
		$this->assertSame( 0, $this->found( $form, '7912' ) );
		$this->assertSame( 0, $this->found( $form, 'jane' ) );
		$this->assertSame( 1, $this->found( $form, 'Attic' ) );
	}

	public function test_filled_in_merge_tags_and_file_links_are_not_passed_on(): void {
		$this->need( 'gravity' );
		$hidden = static function ( int $id, string $default, string $label ): array {
			return array(
				'id'           => $id,
				'type'         => 'hidden',
				'label'        => $label,
				'defaultValue' => $default,
			);
		};
		list( , $entry ) = $this->gravity(
			array(
				$hidden( 1, '{user:display_name}', 'Member' ),
				$hidden( 2, '{user:billing_phone}', 'Ref' ),
				$hidden( 3, '{Plans:9}', 'Copy' ),
				$hidden( 4, '{Phone:9}', 'Again' ),
			),
			array(
				'1' => 'Jane Doe',
				'2' => self::PHONE,
				'3' => 'https://example.com/wp-content/uploads/gravity_forms/1-abc/plan.pdf, https://example.com/?gf-download=plan.pdf',
				'4' => self::PHONE,
			)
		);
		$values = $this->values( $entry );
		foreach ( array( 'Member', 'Ref', 'Again', 'Copy' ) as $label ) {
			$this->assertSame( '[not shared]', $values[ $label ], $label );
		}
	}

	public function test_wpforms_other_answers_and_filled_in_tags_are_masked(): void {
		$this->need( 'wpforms' );
		$choices = array( '1' => array( 'label' => 'At the office' ) );
		$data    = array(
			'fields' => array(
				'1' => array(
					'id'      => '1',
					'type'    => 'radio',
					'label'   => 'Phone',
					'choices' => $choices,
				),
				'2' => array(
					'id'      => '2',
					'type'    => 'checkbox',
					'label'   => 'Phones',
					'choices' => $choices,
				),
				'3' => array(
					'id'            => '3',
					'type'          => 'hidden',
					'label'         => 'Ref',
					'default_value' => '{user_email}',
				),
			),
		);
		$form    = wp_insert_post(
			array(
				'post_type'    => 'wpforms',
				'post_status'  => 'publish',
				'post_title'   => 'Other',
				'post_content' => wp_slash( wp_json_encode( $data ) ),
			)
		);
		$answers = array(
			'1' => '7955 1234',
			'2' => "At the office\n7955 5678",
			'3' => 'ann at example',
		);
		$fields  = array();
		foreach ( $answers as $id => $value ) {
			$fields[ $id ] = array(
				'id'    => $id,
				'type'  => $data['fields'][ $id ]['type'],
				'name'  => $data['fields'][ $id ]['label'],
				'value' => $value,
			);
		}
		$this->wpforms_store( $form, 1, $fields );
		$one    = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'wpforms', 'entry_id' => 1 ) ) );
		$values = array_column( $one['fields'], 'value', 'label' );
		$this->assertSame( '[not shared]', $values['Phone'] );
		$this->assertSame( array( 'At the office', '[not shared]' ), $values['Phones'] );
		$this->assertSame( '[not shared]', $values['Ref'] );
	}

	private static function text_field( int $id, string $label, array $more = array() ): array {
		return $more + array(
			'id'    => $id,
			'type'  => 'text',
			'label' => $label,
		);
	}

	public function test_a_value_shaped_like_a_phone_number_is_masked_whatever_its_field_is_called(): void {
		$this->need( 'gravity' );
		$fields               = array(
			self::text_field( 1, 'Subject' ),
			self::text_field( 2, 'Company' ),
			array(
				'id'    => 3,
				'type'  => 'textarea',
				'label' => 'Notes',
			),
			array(
				'id'    => 4,
				'type'  => 'date',
				'label' => 'When',
			),
			array(
				'id'    => 5,
				'type'  => 'quantity',
				'label' => 'How many',
			),
			self::text_field( 6, 'Order' ),
		);
		list( $form, $entry ) = $this->gravity(
			$fields,
			array(
				'1' => '+356 (79) 12-34.56',
				'2' => "79\u{00A0}12\u{00A0}34\u{00A0}57",
				'3' => 'Call after six on 7912 3458 please',
				'4' => '2026-03-01',
				'5' => '1000000',
				'6' => 'A-1234567',
			)
		);
		$values = $this->values( $entry );
		$this->assertSame( '***56', $values['Subject'] );
		$this->assertSame( '***57', $values['Company'] );
		$this->assertSame( 'Call after six on ***58 please', $values['Notes'] );
		$this->assertSame( '2026-03-01', $values['When'] );
		$this->assertSame( '1000000', $values['How many'] );
		$this->assertSame( 'A-1234567', $values['Order'] );
		$this->assertSame( 0, $this->found( $form, '12-34' ) );
	}

	public function test_only_a_harmless_label_shows_what_was_typed(): void {
		$this->need( 'gravity' );
		$shown    = array( 'Subject', 'Your company', 'Company / Organisation', 'Order number', 'Order reference', 'orderNumber', 'Which product?', 'Product size', 'Colour', 'Color', 'City', 'Country', 'Website', 'Asunto', 'Número de pedido', 'Tamaño', 'Assunto', 'Orçamento', 'Sujet', 'Société', 'Numéro de référence', 'Betreff', 'Größe', 'Ihr Unternehmen', 'Bestellnummer', 'Oggetto', 'Città', 'Onderwerp', 'Uw bedrijf', 'Company name', 'Your company name *', 'Company name (optional)', 'Name of the company', 'Name of your business', 'Organisation name', 'Organization Name:', 'Product name', 'Service name', 'Event name', 'Project name', 'company_name', 'companyName', 'company-name', 'Nombre de la empresa', 'Nombre del producto', 'Nome da empresa', 'Nome do evento', 'Nom de la société', "Nom de l'entreprise", 'Nom du projet', 'Firmenname', 'Name der Firma', 'Name des Unternehmens', 'Produktname', "Nome dell'azienda", 'Nome del progetto', 'Bedrijfsnaam', 'Naam van het bedrijf' );
		$withheld = array( 'Customer name', 'Guest name', 'Votre nom', 'Ihr Name', 'Naam', 'Zipcode', 'Company contact', 'Order name', 'Name', 'Company contact name', 'Name (company or person)', 'Name or company', 'Name / company', 'Company, name', 'Name - Company', 'Name & company', 'Name (company)', 'Company: name', 'Naam of bedrijf', 'name_or_company', 'nameOrCompany', 'naam_of_bedrijf', 'company_or_name', 'Company your name', 'Name required company', 'Nom et entreprise', 'Nome o azienda', 'Nombre y empresa', 'Name und Firma', 'Company owner name', 'Customer company name', 'First name company', 'Product tester name', 'Firma nombre', 'Company name and address', 'Company director', 'Order placed by', 'Product for', 'Your reference', 'Company reference', 'Firma', 'What should we call you?', 'Teléfono', 'Numéro de TÉLÉPHONE', 'Handynummer', 'Correo', 'Courriel', 'Móvil', 'Telemóvel', 'Dirección', 'Endereço', 'Code postal', 'Straße', 'Indirizzo', 'Prénom', 'Voornaam', 'Company address', 'Company e-mail', 'Username', 'Address1', 'Contraseña', 'Mot de passe', 'Field 9', '???', 'Имя' );
		$fields   = array();
		$answers  = array();
		foreach ( array_merge( $shown, $withheld ) as $i => $label ) {
			$fields[]                       = self::text_field( $i + 1, $label );
			$answers[ (string) ( $i + 1 ) ] = 'nine words';
		}
		// Named by the field as well as by the label.
		$fields[]                = self::text_field( 201, 'City', array( 'adminLabel' => 'user_email' ) );
		$fields[]                = self::text_field( 202, 'Subject', array( 'autocompleteAttribute' => 'tel-national' ) );
		$fields[]                = self::text_field( 203, 'Company', array( 'inputName' => 'postal_code' ) );
		$fields[]                = self::text_field( 204, 'Tell us', array( 'inputName' => 'order_number' ) );
		$fields[]                = self::text_field( 205, 'Company name', array( 'inputName' => 'first_name' ) );
		$fields[]                = self::text_field( 206, 'Company name', array( 'defaultValue' => '{user:display_name}' ) );
		$fields[]                = self::text_field( 207, 'Company name' );
		$answers                += array_fill_keys( array( '201', '202', '203', '204', '205', '206' ), 'nine words' ) + array( '207' => 'Acme 7912 3456, jane.doe@example.com' );
		list( $form, $entry )    = $this->gravity( $fields, $answers );
		$result                  = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) );
		$expected                = array_merge( array_fill_keys( $shown, 'nine words' ), array_fill_keys( $withheld, '[not shared]' ) );
		$values                  = array_column( $result['fields'], 'value' );
		$this->assertSame( $expected, array_combine( array_keys( $expected ), array_slice( $values, 0, count( $expected ) ) ) );
		$this->assertSame( array( '[not shared]', '[not shared]', '[not shared]', 'nine words', '[not shared]', '[not shared]', 'Acme ***56, j***@e***.com' ), array_slice( $values, count( $expected ) ) );

		$this->share_contacts();
		$values = $this->values( $entry );
		$this->assertSame( 'nine words', $values['Customer name'] );
		$this->assertSame( '[not shared]', $values['Contraseña'] );
	}

	public function test_a_label_that_is_not_valid_text_is_treated_as_secret(): void {
		$kind = new \ReflectionMethod( \RebelCode\SiteSwitchboard\Packs\Bundled\Forms::class, 'kind' );
		$kind->setAccessible( true );
		$field = array(
			'type'  => 'text',
			'value' => 'x',
		);
		$this->assertSame( 'secret', $kind->invoke( null, $field + array( 'label' => "Subject\xC3 broken" ) ) );
		$this->assertSame( 'withheld', $kind->invoke( null, $field + array( 'label' => "Te\u{0301}le\u{0301}phone" ) ) );
	}

	public function test_card_numbers_go_with_whatever_is_typed_after_them(): void {
		$this->need( 'gravity' );
		$typed                = array(
			'code'    => '4111 1111 1111 1111 123',
			'slash'   => '4111 1111 1111 1111 12/27',
			'before'  => 'ref 2026 0042 4111 1111 1111 1111',
			'dotted'  => '4111.1111.1111.1111',
			'spaced'  => "3782\u{00A0}822463\u{2009}10005, cvv 9876",
			'long'    => str_repeat( '12345 ', 50 ),
			'order'   => 'order 1122 1122 1122 1122',
		);
		$fields               = array();
		$answers              = array();
		$id                   = 0;
		foreach ( $typed as $label => $value ) {
			++$id;
			$fields[]                = self::text_field( $id, $label, array( 'type' => 'textarea' ) );
			$answers[ (string) $id ] = $value;
		}
		list( $form, $entry ) = $this->gravity( $fields, $answers );
		$values               = $this->values( $entry );
		foreach ( array( 'code', 'slash', 'before', 'dotted', 'spaced', 'long', 'order' ) as $label ) {
			$this->assertStringContainsString( '[redacted]', $values[ $label ], $label );
			$this->assertDoesNotMatchRegularExpression( '/[0-9]/', $values[ $label ], $label );
		}
		foreach ( array( '1111', '10005', '12/27', '9876' ) as $term ) {
			$this->assertSame( 0, $this->found( $form, $term ), $term );
		}
	}

	public function test_a_card_takes_every_digit_of_its_text_wherever_they_stand(): void {
		$this->need( 'gravity' );
		$typed = array();
		foreach ( array( ',', ';', ':', '|', '/', "\n" ) as $i => $separator ) {
			$typed[ 'after ' . $i ] = '0035679123456' . $separator . ' 4111 1111 1111 1111';
		}
		$typed['apart']   = 'exp 12/27, cvv 987, then 4111 1111 1111 1111';
		$typed['unknown'] = 'number 1234 5678 1234 5670';
		$typed['mir']     = '2200 0000 0000 0004 then 9';
		$typed['arabic']  = 'then ٤١١١ ١١١١ ١١١١ ١١١١, ١٢٣';
		$typed['wide']    = '４１１１ １１１１ 1111 1111';
		$typed['order']   = 'order 1122 1122 1122 1122';
		$typed['normal']  = 'Booked for 12/03/2027, the price was 1,250.00 EUR.';
		$fields           = array();
		$answers          = array();
		$id               = 0;
		foreach ( $typed as $label => $value ) {
			++$id;
			$fields[]                = array(
				'id'    => $id,
				'type'  => 'textarea',
				'label' => $label,
			);
			$answers[ (string) $id ] = $value;
		}
		list( , $entry ) = $this->gravity( $fields, $answers );
		$values          = $this->values( $entry );
		foreach ( $values as $label => $value ) {
			if ( 'normal' === $label ) {
				$this->assertSame( $typed[ $label ], $value, $label );
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/\p{Nd}/u', $value, $label );
		}
	}

	public function test_a_card_split_over_the_parts_of_one_field_is_a_card(): void {
		$this->need( 'gravity' );
		$columns = array();
		foreach ( array( 'Product', 'Size', 'Colour', 'Quantity' ) as $column ) {
			$columns[] = array(
				'text'  => $column,
				'value' => $column,
			);
		}
		list( $form, $entry ) = $this->gravity(
			array(
				array(
					'id'    => 1,
					'type'  => 'list',
					'label' => 'Products',
				),
				array(
					'id'            => 2,
					'type'          => 'list',
					'label'         => 'Columns',
					'enableColumns' => true,
					'choices'       => $columns,
				),
			),
			array(
				'1' => serialize( array( '4111', '1111', '1111', '1111' ) ),
				'2' => serialize(
					array(
						array(
							'Product' => '4111',
							'Size' => '1111',
							'Colour' => '1111',
							'Quantity' => '1111',
						),
					)
				),
			)
		);
		$values = $this->values( $entry );
		$this->assertSame( array_fill( 0, 4, '[redacted]' ), $values['Products'] );
		$this->assertSame( array_fill( 0, 4, '[redacted]' ), array_column( $values['Columns'][0], 'value' ) );
		$this->assertSame( 0, $this->found( $form, '4111' ) );
	}

	public function test_a_secret_tag_is_withheld_in_any_language_even_when_contacts_are_shared(): void {
		$this->need( 'gravity' );
		list( , $entry ) = $this->gravity(
			array(
				array(
					'id'           => 1,
					'type'         => 'hidden',
					'label'        => 'Ref',
					'defaultValue' => '{user:contraseña}',
				),
			),
			array( '1' => 'plainword' )
		);
		$this->share_contacts();
		$this->assertSame( '[not shared]', $this->values( $entry )['Ref'] );
	}

	public function test_a_login_never_survives_in_a_web_address(): void {
		$this->need( 'gravity' );
		$typed   = array(
			'hash'     => 'https://bob:p#w@example.org/a',
			'question' => 'https://bob:p?w@example.org/a',
			'encoded'  => 'https://bob:pw%40example.org/a',
			'bare'     => 'ftp://bob@example.org/a',
			'quote'    => 'https://bob:p"w@example.org/a',
		);
		$fields  = array();
		$answers = array();
		$id      = 0;
		foreach ( $typed as $label => $value ) {
			++$id;
			$fields[]                = self::text_field( $id, $label, array( 'type' => 'textarea' ) );
			$answers[ (string) $id ] = $value;
		}
		list( , $entry ) = $this->gravity( $fields, $answers );
		foreach ( $this->values( $entry ) as $label => $value ) {
			$this->assertStringNotContainsString( 'bob', $value, $label );
			$this->assertStringContainsString( 'example.org/a', $value, $label );
		}
	}

	public function test_a_field_filled_by_anything_unknown_is_withheld(): void {
		$this->need( 'gravity' );
		$hidden  = static function ( int $id, string $label, array $more ): array {
			return $more + array(
				'id'    => $id,
				'type'  => 'hidden',
				'label' => $label,
			);
		};
		$filled  = static function ( string $default ): array {
			return array( 'defaultValue' => $default );
		};
		$fields  = array(
			$hidden( 1, 'two', $filled( '{user:display_name} {user:billing_phone}' ) ),
			$hidden( 2, 'copy', $filled( '{:3}' ) ),
			$hidden( 3, 'colon', $filled( '{today: really:3}' ) ),
			$hidden( 4, 'prefill', array( 'allowsPrepopulate' => true ) ),
			$hidden( 5, 'date', $filled( '{today:format:d/m} {form_title} {entry_id}' ) ),
			$hidden( 6, 'key', $filled( '{user_meta:api_key}' ) ),
			array(
				'id'     => 7,
				'type'   => 'name',
				'label'  => 'part',
				'inputs' => array(
					array(
						'id'           => '7.3',
						'label'        => 'First',
						'defaultValue' => '{user:first_name}',
					),
					array(
						'id'    => '7.6',
						'label' => 'Last',
					),
				),
			),
		);
		$answers = array(
			'1'   => 'Jane Doe',
			'2'   => 'Jane Doe',
			'3'   => 'Jane Doe',
			'4'   => 'Jane Doe',
			'5'   => '01/03 Gaps 7',
			'6'   => 'plainword',
			'7.3' => 'Jane',
			'7.6' => 'Doe',
		);
		list( $form, $entry ) = $this->gravity( $fields, $answers );
		$values               = $this->values( $entry );
		foreach ( array( 'two', 'copy', 'colon', 'prefill', 'date', 'key' ) as $label ) {
			$this->assertSame( '[not shared]', $values[ $label ], $label );
		}
		$this->assertSame( 'J. Doe', $values['part'] );
		$this->assertSame( 0, $this->found( $form, 'Jane' ) );

		$this->share_contacts();
		$values = $this->values( $entry );
		$this->assertSame( 'Jane Doe', $values['two'] );
		$this->assertSame( '[not shared]', $values['key'] );
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<int|string,mixed> $stored
	 * @return array<string,mixed> Label => value of the entry.
	 */
	private function wpforms_values( array $data, array $stored ): array {
		$form = wp_insert_post(
			array(
				'post_type'    => 'wpforms',
				'post_status'  => 'publish',
				'post_title'   => 'Gaps',
				'post_content' => wp_slash( wp_json_encode( $data ) ),
			)
		);
		$this->wpforms_store( $form, 1, $stored );
		$one = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'wpforms', 'entry_id' => 1 ) ) );
		return array_column( $one['fields'], 'value', 'label' );
	}

	public function test_an_address_is_masked_however_its_letters_and_at_sign_are_written(): void {
		$addresses = array( 'info@müller.de', 'josé@example.com', 'jane&commat;example.com', 'jane&#64;example.com', 'jane＠example.com' );
		foreach ( $addresses as $address ) {
			$masked = Redact::personal( array( 'text' => 'Write to ' . $address . ', please' ), array(), true )['text'];
			$this->assertMatchesRegularExpression( '/^Write to [ij]\*\*\*@[em](?:x|ü)?\*\*\*\.(?:com|de), please$/u', $masked, $address );
			$this->assertSame( array( array( 9, 9 + strlen( $address ) ) ), Redact::contact_spans( 'Write to ' . $address . ', please' ), $address );
		}
		// The same with a dot as an entity, and behind a byte that is not valid text.
		foreach ( array( 'jane&#46;doe@example.com', 'jane@example&period;com', 'jane&commat;example&#x2e;com', 'jane&amp;period;doe&#64;example&#046;com' ) as $address ) {
			$addresses[] = $address;
			$this->assertSame( 'j***@e***.com.', Redact::personal( array( 'text' => $address . '.' ), array(), true )['text'], $address );
		}
		foreach ( $addresses as $address ) {
			$text = "caf\xE9 " . $address . " \xFF b@c.org";
			$end  = 5 + strlen( $address );
			$this->assertSame( array( array( 5, $end ), array( $end + 3, $end + 10 ) ), Redact::contact_spans( $text ), $address );
			$masked = Redact::personal( array( 'text' => $text ), array(), true )['text'];
			$this->assertMatchesRegularExpression( '/^caf\xE9 [ij]\*\*\*@[^ ]{1,2}\*\*\*\.(?:com|de) \xFF b\*\*\*@c\*\*\*\.org$/', $masked, $address );
		}
		// What a broken byte stood for is unknown, so the word around it goes whole.
		foreach ( array(
			"jane@example.com\xA0bob@x.org"       => '[redacted]',
			"jane@example.com\xE9bob@x.org"       => '[redacted]',
			"jos\xE9@example.com bob@x.org"       => '[redacted] b***@x***.org',
			"jos\xC3@example.com\x96bob@x.org"    => '[redacted]',
			"jane@m\xFCller.de\xD7bob@x.org"      => '[redacted]',
			"ask micha\xB3@example.com, a@b.org"  => 'ask [redacted] a***@b***.org',
			"<b>jane@example.r\xE9</b> \xE9t\xE9" => "<b>[redacted]</b> \xE9t\xE9",
			"\xE9t\xE9 at 5 @ home"               => "\xE9t\xE9 at 5 @ home",
		) as $text => $masked ) {
			$this->assertSame( $masked, Redact::personal( array( 'text' => $text ), array(), true )['text'], bin2hex( $text ) );
		}
		$this->assertSame( array( array( 0, 16 ) ), Redact::contact_spans( "jos\xE9@example.com" ) );
		$this->assertSame( array( array( 3, 15 ) ), Redact::contact_spans( 'to jane@exa.com&#46; Bye' ) );
		$this->assertTrue( Redact::refuses_search( 'jane＠example' ) );
		$this->assertTrue( Redact::adds_masked( 'i***@ü***.de', '' ) );
		// A plain address is found as before, also beside bytes that are not valid text.
		$this->assertSame( array( array( 2, 12 ), array( 12, 21 ) ), Redact::contact_spans( 'x a_b@cd.com.e@fg.com' ) );
		$this->assertSame( "\xE9 a***@b***.com", Redact::personal( array( 'text' => "\xE9 a@b.com" ), array(), true )['text'] );
	}

	public function test_password_inputs_card_types_and_codes_are_never_shown(): void {
		$this->need( 'gravity' );
		$secret = array(
			self::text_field( 1, 'Subject', array( 'enablePasswordInput' => true ) ),
			self::text_field( 2, 'Product', array( 'type' => 'acme_creditcard_v2' ) ),
			self::text_field( 3, 'Order', array( 'type' => 'acme-credit-card' ) ),
			self::text_field( 4, 'PIN' ),
			self::text_field( 5, 'Security code' ),
			self::text_field( 6, 'CVV2' ),
			self::text_field( 7, 'Access code' ),
			self::text_field( 8, 'Your PIN code', array( 'type' => 'number' ) ),
		);
		list( $form, $entry ) = $this->gravity( $secret, array_fill_keys( array( '1', '2', '3', '4', '5', '6', '7', '8' ), '4711' ) );
		foreach ( array( false, true ) as $shared ) {
			if ( $shared ) {
				$this->share_contacts();
			}
			foreach ( $this->values( $entry ) as $label => $value ) {
				$this->assertSame( '[not shared]', $value, $label );
			}
			$this->assertSame( 0, $this->found( $form, '4711' ) );
		}
	}

	public function test_a_card_is_found_whatever_stands_between_its_digits(): void {
		$this->need( 'gravity' );
		$fields  = array();
		$answers = array();
		foreach ( array( '/', '_', ',', ', ', '*', ' - ', '+', '&nbsp;', "\u{200B}", '</b> <b>', '%20', '' ) as $i => $between ) {
			$fields[]                       = self::text_field( $i + 1, 'Notes ' . $between, array( 'type' => 'textarea' ) );
			$answers[ (string) ( $i + 1 ) ] = 'pay ' . implode( $between, array( '4111', '1111', '1111', '1112' ) ) . ' code 987';
		}
		// Inside a tag, encoded as one, in an attribute, and partly in a tag.
		foreach ( array( '<%s>', '&lt;%s&gt;', '<b title="%s">x</b>', '<%s' ) as $i => $around ) {
			$fields[]                        = self::text_field( $i + 13, 'Notes ' . $i, array( 'type' => 'textarea' ) );
			$answers[ (string) ( $i + 13 ) ] = 'pay ' . sprintf( $around, implode( ' ', array( '4111', '1111', '1111', '1112' ) ) ) . ' code 987';
		}
		list( , $entry ) = $this->gravity( $fields, $answers );
		foreach ( array( false, true ) as $shared ) {
			if ( $shared ) {
				$this->share_contacts();
			}
			$values = array_column( $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) )['fields'], 'value' );
			$this->assertCount( 16, $values );
			foreach ( $values as $i => $value ) {
				$this->assertDoesNotMatchRegularExpression( '/[0-9]/', $value, $i . ( $shared ? ' shared' : '' ) );
				$this->assertStringContainsString( 'pay ', $value );
			}
		}
	}

	public function test_the_numbers_of_an_ordinary_message_are_not_a_card(): void {
		$this->need( 'gravity' );
		$message = array(
			'type'  => 'textarea',
			'label' => 'Message',
		);
		$typed   = array(
			'1' => 'We arrive 12/03/2027 at 14:30 and leave 2027-03-19, 2 adults and 3 children. You quoted 1,250.00 EUR, then €980.50, €1.100,00. Order 10045, room 12. Call +356 7912 3456 or +356 2137 4567.',
			'2' => 'Free: 12/03/2027, 13/03/2027, 14/03/2027; paid 1,250.00, 1,300.00, 1,450.00',
			'3' => '+356 7912 3456, +356 2137 4567',
			'4' => '€12.50, €13.50, €14.50, €15.50, €16.50',
		);
		list( $form, $entry ) = $this->gravity( array( array( 'id' => 1 ) + $message, array( 'id' => 2 ) + $message, array( 'id' => 3 ) + $message, array( 'id' => 4 ) + $message ), $typed );
		$read = function () use ( $entry ): array {
			return array_column( $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) )['fields'], 'value' );
		};
		$expected    = array_values( $typed );
		$expected[0] = str_replace( array( '+356 7912 3456', '+356 2137 4567' ), array( '***56', '***67' ), $expected[0] );
		$expected[2] = '***56, ***67';
		$this->assertSame( $expected, $read() );
		$this->assertSame( 0, $this->found( $form, '7912' ) );
		$this->share_contacts();
		$this->assertSame( array_values( $typed ), $read() );
	}

	public function test_hostile_text_is_read_in_a_second(): void {
		$this->need( 'gravity' );
		$forms = \RebelCode\SiteSwitchboard\Packs\Bundled\Forms::class;
		$show  = new \ReflectionMethod( $forms, 'show' );
		$kind  = new \ReflectionMethod( $forms, 'kind' );
		$show->setAccessible( true );
		$kind->setAccessible( true );
		$pieces = array( '-/', '%40', '1 ', '//', '@', '{', '&#64;', '&#46;', 'a&#46;', '&period;', '&commat;', "\xE9", "a\xE9", '<1', '<1>', '&amp;amp;', '&#0', 'a', 'a-', 'a.', '?', '<', '%25', '&amp;', ' ', '=?', "\u{200B}", '1,', '+1', 'a@', '/?', '12/', 'é' );
		foreach ( array( false, true ) as $shared ) {
			if ( $shared ) {
				$this->share_contacts();
			}
			foreach ( $pieces as $piece ) {
				$text = str_repeat( $piece, (int) ceil( 200000 / strlen( $piece ) ) );
				foreach ( array( $text, $text . ' x@y.', 'https://' . $text . '!' ) as $i => $hostile ) {
					$start = microtime( true );
					$show->invoke( null, 'text', $hostile );
					$this->assertLessThan( 1, microtime( true ) - $start, $piece . ' ' . $i . ( $shared ? ' shared' : '' ) );
				}
				$start = microtime( true );
				$kind->invoke(
					null,
					array(
						'type'    => 'text',
						'label'   => $text,
						'value'   => $text,
						'default' => $text,
					)
				);
				$kind->invoke(
					null,
					array(
						'type'  => 'number',
						'label' => 'Quantity',
						'value' => $text,
					)
				);
				$this->assertLessThan( 1, microtime( true ) - $start, $piece . ' as a label' );
			}
		}
	}

	public function test_the_shared_email_pattern_reads_hostile_text_in_a_second(): void {
		foreach ( array( '@', 'a', 'a@', 'a.', 'a@a.', '&#64;', '&#46;', 'a&#46;', '&period;', '&commat;', '&amp;', '&#0', '&#x0', "\xE9", "a\xE9", "\xC3", 'é' ) as $piece ) {
			foreach ( array( '', "\xFF" ) as $bad ) {
				$text  = $bad . str_repeat( $piece, (int) ceil( 200000 / strlen( $piece ) ) );
				$start = microtime( true );
				foreach ( array( $text, $text . ' x@y.', '&#' . str_repeat( '0', 200000 ) . $text ) as $hostile ) {
					$this->assertIsArray( Redact::contact_spans( $hostile ), $piece );
					Redact::personal( array( 'text' => $hostile ), array(), true );
				}
				$this->assertLessThan( 1, microtime( true ) - $start, $piece . ( $bad ? ' broken' : '' ) );
			}
		}
	}

	public function test_a_contact_form_7_template_is_read_in_a_second(): void {
		$labels = new \ReflectionMethod( \RebelCode\SiteSwitchboard\Packs\Bundled\FormsContact7::class, 'labels' );
		$labels->setAccessible( true );
		foreach ( array( '<label>', '<label', '<label>[', '[a', '-/' ) as $piece ) {
			$start = microtime( true );
			$labels->invoke( null, str_repeat( $piece, (int) ( 200000 / strlen( $piece ) ) ) );
			$this->assertLessThan( 1, microtime( true ) - $start, $piece );
		}
		$this->assertSame(
			array(
				'your-name' => 'Your name',
				'mail-1'    => 'Mail',
			),
			$labels->invoke( null, '<label> Your name [text* your-name] </label> x <label for="a">Mail<br>[email mail-1] </label><label>none</label>' )
		);
	}

	public function test_a_list_whose_columns_were_turned_off_keeps_its_old_rows_masked(): void {
		$this->need( 'gravity' );
		list( $form, $entry ) = $this->gravity(
			array(
				array(
					'id'            => 1,
					'type'          => 'list',
					'label'         => 'Products',
					'enableColumns' => false,
				),
			),
			array(
				'1' => serialize(
					array(
						array(
							'Guest'   => 'Jane Doe',
							'Phone'   => self::PHONE,
							'Product' => 'Attic',
						),
						'Plain row',
					)
				),
			)
		);
		$rows = $this->values( $entry )['Products'];
		$this->assertSame( array( '[not shared]', '[not shared]', 'Attic' ), array_column( $rows[0], 'value' ) );
		$this->assertSame( array( 'Plain row' ), array_column( $rows[1], 'value' ) );
		$this->assertSame( 0, $this->found( $form, 'Jane' ) );
		$this->assertSame( 0, $this->found( $form, '7912' ) );
		$this->assertSame( 1, $this->found( $form, 'Attic' ) );
	}

	public function test_gravity_forms_follows_the_role_ceiling(): void {
		$this->need( 'gravity' );
		$form  = $this->gravity_form();
		$entry = $this->gravity_entry( $form );
		$calls = array(
			'list-forms'        => array( 'plugin' => 'gravity-forms' ),
			'get-form'          => array( 'plugin' => 'gravity-forms', 'form_id' => $form ),
			'list-form-entries' => array( 'plugin' => 'gravity-forms', 'form_id' => $form ),
			'get-form-entry'    => array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ),
		);
		foreach ( array( '', 'administrator' ) as $ceiling ) {
			if ( '' !== $ceiling ) {
				RoleCeiling::activate( get_current_user_id(), $ceiling );
			}
			foreach ( $calls as $tool => $input ) {
				$this->assertOk( $this->run_ability( $tool, $input ) );
			}
		}
		$refused = function () use ( $calls ): void {
			foreach ( $calls as $tool => $input ) {
				$result = $this->run_ability( $tool, $input );
				$this->assertWPError( $result, $tool );
				$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), $tool );
			}
		};
		RoleCeiling::activate( get_current_user_id(), 'editor' );
		$refused();
		// The ceiling gives nothing to someone who is not an administrator.
		RoleCeiling::deactivate();
		$this->as_role( 'editor' );
		RoleCeiling::activate( get_current_user_id(), 'administrator' );
		$refused();
	}

	public function test_conditions_leave_out_what_was_typed(): void {
		$rules = array(
			'1' => 'hunter2hunter2',
			'2' => 'red',
		);
		if ( class_exists( 'GFAPI' ) ) {
			$logic = array(
				'actionType' => 'show',
				'logicType'  => 'all',
				'rules'      => array(),
			);
			foreach ( $rules as $id => $value ) {
				$logic['rules'][] = array(
					'fieldId'  => $id,
					'operator' => 'is',
					'value'    => $value,
				);
			}
			list( $form ) = $this->gravity(
				array(
					self::text_field( 1, 'Word' ),
					array(
						'id'      => 2,
						'type'    => 'select',
						'label'   => 'Shade',
						'choices' => array(
							array(
								'text'  => 'Red',
								'value' => 'red',
							),
						),
					),
					self::text_field( 3, 'More', array( 'conditionalLogic' => $logic ) ),
				),
				array( '1' => 'x' )
			);
			$shown = $this->assertOk( $this->run_ability( 'get-form', array( 'plugin' => 'gravity-forms', 'form_id' => $form ) ) );
			$this->assertSame( 'show when all of: field 1 is [not shared]; field 2 is "red"', $shown['fields'][2]['conditions'] );
		}
		if ( function_exists( 'wpforms' ) ) {
			$group = array();
			foreach ( $rules as $id => $value ) {
				$group[] = array(
					'field'    => $id,
					'operator' => '==',
					'value'    => $value,
				);
			}
			$fields = array(
				'1' => array(
					'id'    => '1',
					'type'  => 'text',
					'label' => 'Word',
				),
				'2' => array(
					'id'      => '2',
					'type'    => 'radio',
					'label'   => 'Shade',
					'choices' => array( '1' => array( 'label' => 'red' ) ),
				),
				'3' => array(
					'id'                => '3',
					'type'              => 'text',
					'label'             => 'More',
					'conditional_logic' => '1',
					'conditional_type'  => 'show',
					'conditionals'      => array( $group ),
				),
			);
			$form   = wp_insert_post(
				array(
					'post_type'    => 'wpforms',
					'post_status'  => 'publish',
					'post_title'   => 'Rules',
					'post_content' => wp_slash( wp_json_encode( array( 'fields' => $fields ) ) ),
				)
			);
			$shown  = $this->assertOk( $this->run_ability( 'get-form', array( 'plugin' => 'wpforms', 'form_id' => $form ) ) );
			$this->assertSame( 'show when field 1 == [not shared] and field 2 == "red"', $shown['fields'][2]['conditions'] );
		}
		$this->assertTrue( class_exists( 'GFAPI' ) || function_exists( 'wpforms' ) );
	}

	public function test_a_filled_value_stays_withheld_after_its_tag_or_field_is_removed(): void {
		$this->need( 'gravity' );
		$this->need( 'wpforms' );
		list( $form, $entry ) = $this->gravity( array( self::text_field( 1, 'Ref', array( 'type' => 'hidden', 'defaultValue' => '{user:display_name}' ) ), self::text_field( 2, 'Tier' ) ), array( '1' => 'Jane Doe', '2' => 'Jane Doe' ) );
		$this->assertSame( '[not shared]', $this->values( $entry )['Ref'] );
		$stored = \GFAPI::get_form( $form );
		$stored['fields'][0]->defaultValue = '';
		$this->assertTrue( \GFAPI::update_form( $stored ) );
		$this->assertSame( '[not shared]', $this->values( $entry )['Ref'] );
		$stored['fields'] = array( $stored['fields'][0] );
		$this->assertTrue( \GFAPI::update_form( $stored ) );
		$this->assertStringNotContainsString( 'Jane', $this->json( $this->values( $entry ) ) );

		$field  = static function ( string $type, string $label ): array {
			return array(
				'id'    => '1',
				'type'  => $type,
				'name'  => $label,
				'label' => $label,
				'value' => 'Jane Doe',
			);
		};
		$hidden = array( '1' => $field( 'hidden', 'Ref' ) );
		$this->assertSame( array( 'Ref' => '[not shared]' ), $this->wpforms_values( array( 'fields' => $hidden ), $hidden ) );
		foreach ( array( 'hidden', 'textarea', 'text', 'date-time' ) as $type ) {
			$this->assertSame( array( 'Ref' => '[not shared]' ), $this->wpforms_values( array( 'fields' => array() ), array( '1' => $field( $type, 'Ref' ) ) ), $type );
		}
		$this->assertSame( array( 'Subject' => 'Jane Doe' ), $this->wpforms_values( array( 'fields' => array() ), array( '1' => $field( 'text', 'Subject' ) ) ) );
	}

	public function test_wpforms_repeaters_of_any_shape_are_read_or_withheld(): void {
		$this->need( 'wpforms' );
		$data = array(
			'fields' => array(
				'0' => array(
					'id'      => '0',
					'type'    => 'radio',
					'label'   => 'Products',
					'choices' => array( '1' => array( 'label' => 'Lamp' ) ),
				),
				'7' => array(
					'id'            => '7',
					'type'          => 'hidden',
					'label'         => 'Company',
					'default_value' => '{user_email}',
				),
			),
		);
		$repeater = static function ( $id, $value ): array {
			return array(
				'id'    => $id,
				'type'  => 'repeater',
				'name'  => 'Orders ' . $id,
				'value' => $value,
			);
		};
		$values   = $this->wpforms_values(
			$data,
			array(
				'0_2' => array(
					'id'    => '0_2',
					'type'  => 'radio',
					'name'  => 'Products',
					'value' => 'Lamp',
				),
				'7_2' => array(
					'id'    => '7_2',
					'type'  => 'hidden',
					'name'  => 'Company',
					'value' => 'Jane Doe',
				),
				'20'  => $repeater( 20, '' ),
				'21'  => $repeater( 21, array( array( 'a' => 'Jane Doe' ) ) ),
				'22'  => $repeater( 22, null ),
				'23'  => array(
					'id'    => array( 'x' ),
					'type'  => array( 'x' ),
					'value' => 'Jane Doe',
				),
				'24'  => 'Jane Doe',
			)
		);
		$expected = array(
			'Products'  => 'Lamp',
			'Company'   => '[not shared]',
			'Orders 20' => '',
			'Orders 21' => array( '[not shared]' ),
			'Orders 22' => '',
			'Field '    => '[not shared]',
			'Field 24'  => '[not shared]',
		);
		$this->assertSame( $expected, $values );
	}

	public function test_long_text_and_numbers_are_withheld_when_their_label_is_personal(): void {
		$this->need( 'gravity' );
		$fields = array();
		foreach ( array( 'Delivery address', 'Names of the guests', 'Your message', 'Guests', 'Post code', 'Budget', 'Nights' ) as $i => $label ) {
			$fields[] = self::text_field( $i + 1, $label, array( 'type' => $i < 3 ? 'textarea' : 'number' ) );
		}
		list( , $entry ) = $this->gravity(
			$fields,
			array(
				'1' => self::STREET,
				'2' => 'Jane Doe',
				'3' => 'Hello there',
				'4' => '4',
				'5' => '12345',
				'6' => '250000',
				'7' => '1234567',
			)
		);
		$expected        = array(
			'Delivery address'    => '[not shared]',
			'Names of the guests' => '[not shared]',
			'Your message'        => 'Hello there',
			'Guests'              => '4',
			'Post code'           => '[not shared]',
			'Budget'              => '250000',
			'Nights'              => '[not shared]',
		);
		$this->assertSame( $expected, $this->values( $entry ) );
	}

	public function test_nothing_encoded_split_or_named_in_a_link_gets_through(): void {
		$this->need( 'gravity' );
		$typed   = array(
			'jane%40example.org',
			"jane\u{200B}@example.org",
			'j&#97;ne&#64;example&#46;org',
			'https%3A%2F%2Fexample.org%2F%3Fwho%3Djane%20smith',
			'https://example.org/contact%20us#jane',
			'example.org/?who=jane',
			'example.org?who=jane',
			"7912\u{200B}3456",
			'7912&nbsp;3456',
			'tel.7912-3456',
		);
		$fields  = array();
		$answers = array();
		foreach ( $typed as $i => $value ) {
			$fields[]                       = self::text_field( $i + 1, 'Notes', array( 'type' => 'textarea' ) );
			$answers[ (string) ( $i + 1 ) ] = $value;
		}
		list( , $entry ) = $this->gravity( $fields, $answers );
		$result          = $this->assertOk( $this->run_ability( 'get-form-entry', array( 'plugin' => 'gravity-forms', 'entry_id' => $entry ) ) );
		$this->assertCount( count( $typed ), $result['fields'] );
		foreach ( $result['fields'] as $i => $field ) {
			$this->assertNotSame( '', $field['value'], $typed[ $i ] );
			$this->assertDoesNotMatchRegularExpression( '/jane|smith|7912|3456/', $field['value'], $typed[ $i ] );
		}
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
