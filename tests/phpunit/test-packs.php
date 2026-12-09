<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Admin\Screens\Diff;
use RebelCode\SiteSwitchboard\Admin\Screens\ToolsScreen;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Safety\Audit;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Server;
use RebelCode\SiteSwitchboard\Settings;
use RebelCode\SiteSwitchboard\ToolGate\Gate;

class Test_Packs extends AbilitiesTestCase {

	private const WIDGETS = 'site_switchboard_test_widgets';

	/** @var array<int,string> */
	private array $registered = array();

	public function set_up(): void {
		parent::set_up();
		Gate::reset();
		update_option(
			self::WIDGETS,
			array(
				'w1' => array(
					'name'  => 'First',
					'color' => 'red',
					'email' => 'owner@example.com',
				),
			)
		);
	}

	public function tear_down(): void {
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
			Write::forget( $name );
		}
		foreach ( array( 'testpack', 'gated', 'bad' ) as $id ) {
			Packs::unregister( $id );
		}
		$this->registered = array();
		Gate::reset();
		parent::tear_down();
	}

	private function widgets(): array {
		return (array) get_option( self::WIDGETS );
	}

	public static function snapshot_widget( string $id ): ?array {
		$all = (array) get_option( self::WIDGETS );
		return $all[ $id ] ?? null;
	}

	private function pack_args(): array {
		return array(
			'api_version' => 1,
			'label'       => 'Test widgets',
			'version'     => '1.2.3',
			'description' => 'Widgets for tests.',
			'tags'        => array( 'content', 'widgets' ),
			'pii'         => array( 'email' ),
			'skills'      => array( 'Read a widget before you recolour it.' ),
			'restore'     => array(
				'tp_widget' => array(
					'restore'  => static function ( string $id, $before ): bool {
						$all = (array) get_option( self::WIDGETS );
						if ( null === $before ) {
							unset( $all[ $id ] );
						} else {
							$all[ $id ] = $before;
						}
						update_option( self::WIDGETS, $all );
						return true;
					},
					'snapshot' => static function ( string $id ) {
						return self::snapshot_widget( $id );
					},
				),
			),
			'abilities'   => array(
				'testpack-get-widget' => array(
					'label'       => 'Get widget',
					'description' => 'Read one widget.',
					'input'       => array( 'id' => array( 'type' => 'string' ) ),
					'required'    => array( 'id' ),
					'execute'     => function ( $input ) {
						$all = $this->widgets();
						return array_merge( (array) ( $all[ $input['id'] ] ?? array() ), array( 'version' => Write::hash( $all[ $input['id'] ] ?? null ) ) );
					},
					'permission'  => static function () {
						return current_user_can( 'edit_posts' );
					},
					'risk'        => 'read',
				),
				'testpack-set-color'  => array(
					'label'       => 'Set widget colour',
					'description' => 'Change a widget colour.',
					'input'       => array(
						'id'    => array( 'type' => 'string' ),
						'color' => array( 'type' => 'string' ),
					),
					'required'    => array( 'id', 'color' ),
					'write'       => function ( $input ) {
						$id = (string) $input['id'];
						if ( null === self::snapshot_widget( $id ) ) {
							return new \WP_Error( 'tp_missing', 'No such widget.' );
						}
						return array(
							'id'       => $id,
							'snapshot' => static function () use ( $id ) {
								return self::snapshot_widget( $id );
							},
							'version'  => static function () use ( $id ) {
								return Write::hash( self::snapshot_widget( $id ) );
							},
							'mutate'   => function () use ( $id, $input ) {
								$all                 = $this->widgets();
								$all[ $id ]['color'] = (string) $input['color'];
								update_option( self::WIDGETS, $all );
								return array( 'id' => $id );
							},
						);
					},
					'permission'  => static function () {
						return current_user_can( 'edit_posts' );
					},
					'risk'        => 'write',
					'object_type' => 'tp_widget',
					'versioned'   => true,
				),
				'testpack-reset'      => array(
					'label'       => 'Reset widget',
					'description' => 'Reset the colour of a widget and record it yourself.',
					'input'       => array( 'id' => array( 'type' => 'string' ) ),
					'required'    => array( 'id' ),
					'execute'     => function ( $input ) {
						$all    = $this->widgets();
						$before = $all[ $input['id'] ] ?? null;
						$all[ $input['id'] ]['color'] = 'white';
						update_option( self::WIDGETS, $all );
						return array( 'change_id' => site_switchboard_record_change( 'site-switchboard/testpack-reset', 'tp_widget', (string) $input['id'], $before, $all[ $input['id'] ] ) );
					},
					'permission'  => static function () {
						return current_user_can( 'edit_posts' );
					},
					'risk'        => 'write',
					'object_type' => 'tp_widget',
				),
				'testpack-wipe'       => array(
					'label'       => 'Wipe widgets',
					'description' => 'Remove every widget, with no way back.',
					'input'       => array(),
					'execute'     => function () {
						update_option( self::WIDGETS, array() );
						return array( 'wiped' => true );
					},
					'permission'  => static function () {
						return current_user_can( 'edit_posts' );
					},
					'risk'        => 'write',
				),
			),
		);
	}

	private bool $trust_new_abilities = true;

	private function register_pack( array $override = array() ): void {
		$result = site_switchboard_register_pack( 'testpack', array_merge( $this->pack_args(), $override ) );
		$this->assertTrue( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->register_abilities();
	}

	private function register_abilities(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		try {
			Packs::register_abilities();
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
		if ( $this->trust_new_abilities ) {
			$this->trust_third_party_abilities();
		}
		foreach ( array_keys( wp_get_abilities() ) as $name ) {
			if ( false !== strpos( $name, 'site-switchboard/testpack-' ) || false !== strpos( $name, 'site-switchboard/gated-' ) ) {
				$this->registered[] = $name;
			}
		}
	}

	private function audit_data( string $event ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE event = %s', Schema::table( 'audit' ), $event ) );
	}

	public function test_the_bundled_integrations_are_packs_and_keep_their_ability_names(): void {
		$expected = array(
			'acf'      => array( 'list-acf-field-groups', 'get-acf-fields', 'update-acf-fields' ),
			'yoast'    => array( 'get-post-seo', 'update-post-seo' ),
			'swapline' => array( 'search-replace-preview', 'search-replace-run' ),
		);
		$active   = 0;
		foreach ( $expected as $id => $names ) {
			$pack = Packs::get( $id );
			$this->assertNotNull( $pack, $id );
			$this->assertTrue( $pack->bundled );
			$this->assertSame( $names, array_keys( $pack->abilities ), $id );
			if ( Packs::STATE_ACTIVE === Packs::status( $pack )['state'] ) {
				++$active;
				foreach ( $names as $name ) {
					$this->assertTrue( wp_has_ability( 'site-switchboard/' . $name ), $name );
				}
			}
		}
		$this->assertSame( 3, $active, 'ACF, Yoast and Swapline are installed in the test site, so their abilities were really checked' );
		$this->assertNotNull( Packs::get( 'woocommerce' ) );
	}

	public function test_a_bundled_id_cannot_be_taken_by_a_third_party(): void {
		$this->setExpectedIncorrectUsage( 'site_switchboard_register_pack' );
		$result = site_switchboard_register_pack( 'acf', $this->pack_args() );
		$this->assertWPError( $result );
		$this->assertTrue( Packs::get( 'acf' )->bundled );
	}

	public function test_invalid_packs_are_refused_with_a_reason(): void {
		$this->setExpectedIncorrectUsage( 'site_switchboard_register_pack' );
		$wipe  = $this->pack_args()['abilities']['testpack-wipe'];
		$cases = array(
			'unsupported api'      => array( 'bad', array_merge( $this->pack_args(), array( 'api_version' => 99 ) ), 'api_version' ),
			'no label'             => array( 'bad', array_merge( $this->pack_args(), array( 'label' => '' ) ), 'label' ),
			'bad id'               => array( 'Bad Id', $this->pack_args(), 'pack id' ),
			'no abilities'         => array( 'bad', array_merge( $this->pack_args(), array( 'abilities' => array() ) ), 'at least one ability' ),
			'foreign ability name' => array( 'bad', array_merge( $this->pack_args(), array( 'abilities' => array( 'something-else' => $wipe ) ) ), 'must start with' ),
		);
		foreach ( $cases as $label => $case ) {
			$result = site_switchboard_register_pack( $case[0], $case[1] );
			$this->assertWPError( $result, $label );
			$this->assertStringContainsString( $case[2], $result->get_error_message(), $label );
			$this->assertNull( Packs::get( $case[0] ), $label );
		}

		$write_as_read                                            = $this->pack_args();
		$write_as_read['abilities']['testpack-set-color']['risk'] = 'read';
		$this->assertWPError( site_switchboard_register_pack( 'bad', $write_as_read ) );

		$both                                               = $this->pack_args();
		$both['abilities']['testpack-set-color']['execute'] = '__return_empty_array';
		$this->assertWPError( site_switchboard_register_pack( 'bad', $both ) );
	}

	public function test_a_duplicate_pack_id_is_refused(): void {
		$this->register_pack();
		$this->setExpectedIncorrectUsage( 'site_switchboard_register_pack' );
		$this->assertWPError( site_switchboard_register_pack( 'testpack', $this->pack_args() ) );
	}

	public function test_pack_abilities_are_registered_with_annotations_from_their_risk(): void {
		$this->register_pack();

		$get = wp_get_ability( 'site-switchboard/testpack-get-widget' )->get_meta()['annotations'];
		$this->assertTrue( $get['readonly'] );

		$set = wp_get_ability( 'site-switchboard/testpack-set-color' )->get_meta()['annotations'];
		$this->assertFalse( $set['readonly'] );
		$this->assertFalse( $set['destructive'], 'a write with undo is not destructive' );

		$wipe = wp_get_ability( 'site-switchboard/testpack-wipe' )->get_meta()['annotations'];
		$this->assertTrue( $wipe['destructive'], 'a write with no restore handler counts as destructive' );
	}

	public function test_a_write_gets_the_lossless_contract_without_the_pack_doing_anything(): void {
		$this->register_pack();

		$result = $this->run_ability(
			'testpack-set-color',
			array(
				'id'     => 'w1',
				'colour' => 'blue',
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_unknown_argument', $result->get_error_code() );
		$this->assertStringContainsString( 'colour', $result->get_error_message() );
		$this->assertStringContainsString( 'expected', $result->get_error_message(), 'versioned writes accept expected' );
		$this->assertSame( 'red', $this->widgets()['w1']['color'] );
		$this->assertArrayHasKey( 'site-switchboard/testpack-set-color', Write::registered() );

		$read  = $this->assertOk( $this->run_ability( 'testpack-get-widget', array( 'id' => 'w1' ) ) );
		$stale = $read['version'];
		$ok    = $this->assertOk(
			$this->run_ability(
				'testpack-set-color',
				array(
					'id'       => 'w1',
					'color'    => 'green',
					'expected' => $stale,
				)
			)
		);
		$this->assertSame( 'green', $this->widgets()['w1']['color'] );
		$this->assertSame( array( 'color' ), $ok['changed_fields'] );
		$this->assertNotSame( $stale, $ok['version'] );

		$conflict = $this->run_ability(
			'testpack-set-color',
			array(
				'id'       => 'w1',
				'color'    => 'black',
				'expected' => $stale,
			)
		);
		$this->assertWPError( $conflict );
		$this->assertSame( 'site_switchboard_conflict', $conflict->get_error_code() );
		$this->assertSame( $ok['version'], $conflict->get_error_data()['current_version'] );
		$this->assertSame( 'green', $this->widgets()['w1']['color'], 'a conflict writes nothing' );
	}

	public function test_a_write_is_checked_by_guard(): void {
		$this->register_pack();
		$input = array(
			'id'    => 'w1',
			'color' => 'blue',
		);

		Settings::update( array( 'kill_switch' => true ) );
		$result = $this->run_ability( 'testpack-set-color', $input );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_kill_switch', $result->get_error_code() );
		$this->assertSame( 'red', $this->widgets()['w1']['color'] );
		Settings::update( array( 'kill_switch' => false ) );

		Settings::update( array( 'read_only_mode' => true ) );
		$this->assertWPError( $this->run_ability( 'testpack-set-color', $input ) );
		$this->assertWPError( $this->run_ability( 'testpack-wipe' ) );
		$this->assertNotEmpty( $this->widgets() );
		$this->assertNotWPError( $this->run_ability( 'testpack-get-widget', array( 'id' => 'w1' ) ) );
		Settings::update( array( 'read_only_mode' => false ) );

		Settings::update( array( 'disabled_abilities' => array( 'site-switchboard/testpack-set-color' ) ) );
		$this->assertWPError( $this->run_ability( 'testpack-set-color', $input ) );
		$this->assertSame( 'red', $this->widgets()['w1']['color'] );
	}

	public function test_an_execute_write_with_no_undo_waits_for_approval(): void {
		$this->register_pack();
		$this->require_approval();

		$first = $this->run_ability( 'testpack-wipe' );
		$this->assertWPError( $first );
		$this->assertSame( 'site_switchboard_approval_required', $first->get_error_code() );
		$this->assertNotEmpty( $this->widgets(), 'nothing is wiped before approval' );

		$this->assertTrue( Guard::decide( (int) $first->get_error_data()['approval_id'], 'approved', $this->admin_id ) );
		$this->assertOk( $this->run_ability( 'testpack-wipe' ) );
		$this->assertSame( array(), $this->widgets() );
	}

	public function test_always_approve_asks_in_an_unattended_run_for_both_write_styles(): void {
		$args = $this->pack_args();
		$args['abilities']['testpack-set-color']['always_approve'] = true;
		$args['abilities']['testpack-wipe']['always_approve']      = static function ( $input ) {
			return ! empty( $input['loud'] );
		};
		$args['abilities']['testpack-wipe']['input']               = array( 'loud' => array( 'type' => 'boolean' ) );
		$this->assertTrue( site_switchboard_register_pack( 'testpack', $args ) );
		$this->register_abilities();
		$this->require_approval();
		$this->trust_all();

		$set = $this->run_ability( 'testpack-set-color', array( 'id' => 'w1', 'color' => 'blue' ) );
		$this->assertWPError( $set, 'a managed write declared always_approve asks in a run' );
		$this->assertSame( 'site_switchboard_approval_required', $set->get_error_code() );

		$this->assertOk( $this->run_ability( 'testpack-wipe' ), 'the callable returns false for this input' );
		$loud = $this->run_ability( 'testpack-wipe', array( 'loud' => true ) );
		$this->assertWPError( $loud );
		$this->assertSame( 'site_switchboard_approval_required', $loud->get_error_code() );
		$this->assertFalse( Guard::decide( (int) $loud->get_error_data()['approval_id'], 'approved', $this->admin_id, Guard::SCOPE_SESSION ) );
	}

	public function test_always_approve_must_be_a_bool_or_callable(): void {
		$this->setExpectedIncorrectUsage( 'site_switchboard_register_pack' );
		$args = $this->pack_args();
		$args['abilities']['testpack-wipe']['always_approve'] = 'yes please';
		$this->assertWPError( site_switchboard_register_pack( 'bad', $args ) );
	}

	public function test_a_write_with_undo_does_not_need_approval_unless_it_says_destructive(): void {
		$this->register_pack();
		$this->require_approval();
		$this->assertOk(
			$this->run_ability(
				'testpack-set-color',
				array(
					'id'    => 'w1',
					'color' => 'blue',
				)
			)
		);
	}

	public function test_the_journal_records_the_change_and_undo_uses_the_pack_handler(): void {
		$this->register_pack();

		$result = $this->assertOk(
			$this->run_ability(
				'testpack-set-color',
				array(
					'id'    => 'w1',
					'color' => 'blue',
				)
			)
		);
		$row    = $this->assertJournaled( $result, 'tp_widget', 'testpack-set-color' );
		$this->assertSame( 'w1', $row['object_id'] );
		$this->assertSame( 'red', json_decode( $row['before'], true )['color'] );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'red', $this->widgets()['w1']['color'] );
	}

	public function test_an_execute_write_can_record_its_own_change_and_undo_it(): void {
		$this->register_pack();

		$result = $this->assertOk( $this->run_ability( 'testpack-reset', array( 'id' => 'w1' ) ) );
		$this->assertSame( 'white', $this->widgets()['w1']['color'] );
		$this->assertJournaled( $result, 'tp_widget', 'testpack-reset' );
		$this->assertFalse( wp_get_ability( 'site-switchboard/testpack-reset' )->get_meta()['annotations']['destructive'], 'it declares a restore handler for its type' );

		$this->assertTrue( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( 'red', $this->widgets()['w1']['color'] );
	}

	public function test_undo_is_refused_when_the_pack_snapshot_shows_a_later_change(): void {
		$this->register_pack();

		$result = $this->assertOk(
			$this->run_ability(
				'testpack-set-color',
				array(
					'id'    => 'w1',
					'color' => 'blue',
				)
			)
		);
		$all                = $this->widgets();
		$all['w1']['color'] = 'yellow';
		update_option( self::WIDGETS, $all );

		$this->assertFalse( Journal::undo_change( $result['change_id'] ) );
		$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error() );
		$this->assertSame( 'yellow', $this->widgets()['w1']['color'] );
		$this->assertTrue( Journal::undo_change( $result['change_id'], true ) );
		$this->assertSame( 'red', $this->widgets()['w1']['color'] );
	}

	public function test_a_pack_error_before_the_write_changes_and_records_nothing(): void {
		$this->register_pack();
		$before = $this->count_rows( 'changes' );

		$result = $this->run_ability(
			'testpack-set-color',
			array(
				'id'    => 'nope',
				'color' => 'blue',
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'tp_missing', $result->get_error_code() );
		$this->assertSame( $before, $this->count_rows( 'changes' ) );
	}

	public function test_personal_data_fields_are_redacted_in_audit_and_the_history_display(): void {
		$this->register_pack();

		Audit::log(
			'testpack_event',
			array(
				'email'  => 'owner@example.com',
				'nested' => array(
					'_Email' => 'other@example.com',
					'color'  => 'red',
				),
			)
		);
		$data = $this->audit_data( 'testpack_event' );
		$this->assertStringNotContainsString( 'example.com', $data );
		$this->assertStringContainsString( '[redacted]', $data );
		$this->assertStringContainsString( 'red', $data, 'other fields are kept' );

		$result = $this->assertOk(
			$this->run_ability(
				'testpack-set-color',
				array(
					'id'    => 'w1',
					'color' => 'blue',
				)
			)
		);
		$change = Journal::get_change( $result['change_id'] );
		$this->assertStringContainsString( 'owner@example.com', $change['before'], 'the history keeps what undo needs' );
		$html = Diff::render( $change );
		$this->assertStringNotContainsString( 'owner@example.com', $html );
		$this->assertStringContainsString( '[redacted]', $html );

		Packs::unregister( 'testpack' );
		Audit::log( 'testpack_event_after', array( 'email' => 'owner@example.com' ) );
		$this->assertStringContainsString( 'owner@example.com', $this->audit_data( 'testpack_event_after' ), 'control: with no pack declaring the field it is stored as given' );
	}

	public function test_tags_are_exposed_for_profiles(): void {
		$this->register_pack();

		$tags = site_switchboard_get_pack_tags();
		$this->assertContains( 'widgets', $tags['site-switchboard/testpack-set-color'] );
		$this->assertContains( 'content', $tags['site-switchboard/testpack-set-color'] );
		$this->assertNotContains( 'read-only', $tags['site-switchboard/testpack-set-color'] );
		$this->assertContains( 'read-only', $tags['site-switchboard/testpack-get-widget'] );
		$this->assertContains( 'seo', $tags['site-switchboard/update-post-seo'] );
		$this->assertContains( 'commerce', $tags['site-switchboard/update-woo-product-price'] );
		$this->assertEqualsCanonicalizing(
			array( 'site-switchboard/testpack-get-widget', 'site-switchboard/testpack-set-color', 'site-switchboard/testpack-reset', 'site-switchboard/testpack-wipe' ),
			Packs::abilities_tagged( 'widgets' )
		);

		add_filter(
			'site_switchboard_pack_ability_tags',
			static function ( $map ) {
				$map['site-switchboard/testpack-wipe'][] = 'admin';
				return $map;
			}
		);
		$this->assertContains( 'admin', site_switchboard_get_pack_tags()['site-switchboard/testpack-wipe'] );
	}

	public function test_third_party_pack_tools_are_held_until_enabled_but_bundled_ones_are_not(): void {
		$this->trust_new_abilities = false;
		Server::tools();
		Gate::reset();
		$this->register_pack();
		Gate::reset();

		$this->assertContains( 'site-switchboard/testpack-set-color', Server::candidate_tools() );
		$this->assertNotContains( 'site-switchboard/testpack-set-color', Server::tools() );
		$this->assertContains( 'site-switchboard/testpack-set-color', Gate::held() );
		$this->assertNotContains( 'site-switchboard/get-post-seo', Gate::held() );
		$this->assertFalse( Gate::is_third_party( 'site-switchboard/get-post-seo' ) );
		$this->assertTrue( Gate::is_third_party( 'site-switchboard/testpack-set-color' ) );
	}

	public function test_a_pack_with_an_invalid_schema_is_set_aside_and_the_rest_are_unaffected(): void {
		$args                                                      = $this->pack_args();
		$args['abilities']['testpack-set-color']['input']['color'] = array( 'type' => 'strng' );
		$this->register_pack( array( 'abilities' => $args['abilities'] ) );

		$evaluated = Gate::evaluate( array( 'site-switchboard/testpack-set-color', 'site-switchboard/testpack-get-widget' ) );
		$this->assertArrayHasKey( 'site-switchboard/testpack-set-color', $evaluated['quarantined'] );
		$this->assertArrayHasKey( 'site-switchboard/testpack-get-widget', $evaluated['ok'] );

		Gate::reset();
		Packs::unregister( 'testpack' );
		wp_unregister_ability( 'site-switchboard/testpack-set-color' );
		$this->register_pack();
		$ok = Gate::evaluate( array( 'site-switchboard/testpack-set-color' ) );
		$this->assertArrayHasKey( 'site-switchboard/testpack-set-color', $ok['ok'], 'control: the same ability with a valid schema passes' );
		$this->assertArrayHasKey( 'expected', $ok['ok']['site-switchboard/testpack-set-color']['input']['properties'] );
	}

	private function gated_args( string $skill ): array {
		return array_merge(
			$this->pack_args(),
			array(
				'label'     => 'Gated',
				'skills'    => array( $skill ),
				'requires'  => array(
					'plugin' => array( 'not-installed/not-installed.php' ),
					'name'   => 'Not Installed',
					'detect' => '__return_false',
				),
				'restore'   => array(),
				'abilities' => array(
					'gated-read' => array(
						'label'       => 'Read',
						'description' => 'Read.',
						'execute'     => '__return_empty_array',
						'permission'  => '__return_true',
						'risk'        => 'read',
					),
				),
			)
		);
	}

	public function test_a_pack_whose_plugin_is_missing_registers_nothing_and_reports_its_state(): void {
		$this->assertTrue( site_switchboard_register_pack( 'gated', $this->gated_args( 'Never shown.' ) ) );
		$this->register_abilities();

		$this->assertFalse( wp_has_ability( 'site-switchboard/gated-read' ) );
		$status = Packs::status( Packs::get( 'gated' ) );
		$this->assertSame( Packs::STATE_MISSING, $status['state'] );
		$this->assertSame( 'Not Installed', $status['name'] );

		ob_start();
		ToolsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Needs Not Installed: not installed', $html );
		$this->assertStringNotContainsString( 'site-switchboard/gated-read', $html );
	}

	public function test_the_tools_screen_groups_pack_tools_and_flags_no_undo(): void {
		$this->register_pack();

		ob_start();
		ToolsScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<h2 class="site-switchboard-group">Test widgets</h2>', $html );
		$this->assertStringContainsString( 'Pack version 1.2.3', $html );
		$this->assertStringContainsString( 'No undo', $html );
		$this->assertStringContainsString( 'site-switchboard/testpack-set-color', $html );
		$this->assertStringContainsString( '<h2 class="site-switchboard-group">Yoast SEO</h2>', $html );
		$this->assertStringContainsString( 'Needs Yoast SEO: active', $html );
		$this->assertStringContainsString( 'Needs WooCommerce', $html );
	}

	public function test_skills_are_served_in_site_info_for_active_packs_only(): void {
		$this->register_pack();
		site_switchboard_register_pack( 'gated', $this->gated_args( 'Never shown.' ) );

		$info   = $this->assertOk( $this->run_ability( 'get-site-info' ) );
		$skills = array_column( $info['pack_skills'], 'guidance', 'pack' );
		$this->assertSame( 'Read a widget before you recolour it.', $skills['testpack'] );
		$this->assertArrayNotHasKey( 'gated', $skills );
	}

	public function test_a_pack_cannot_take_the_name_of_an_existing_ability(): void {
		$this->setExpectedIncorrectUsage( 'site_switchboard_register_pack' );
		$this->assertTrue( wp_has_ability( 'site-switchboard/update-post' ) );
		$args              = $this->pack_args();
		$args['abilities'] = array( 'update-post' => array_merge( $args['abilities']['testpack-get-widget'], array( 'preview' => null ) ) );
		$result            = site_switchboard_register_pack( 'update', $args );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'already exists', $result->get_error_message() );
		$this->assertNull( Packs::get( 'update' ) );
		$this->assertNull( Packs::for_ability( 'site-switchboard/update-post' ) );
		$this->assertFalse( Packs::is_third_party_ability( 'site-switchboard/update-post' ) );
		Packs::unregister( 'update' );
	}

	public function test_a_declared_ability_the_pack_did_not_register_is_not_attributed_to_it(): void {
		$args                                 = $this->pack_args();
		$args['abilities']['testpack-shadow'] = array(
			'label'       => 'Shadow',
			'description' => 'Claims a name someone else registers first.',
			'execute'     => static function () {
				return array( 'pack' => true );
			},
			'permission'  => '__return_true',
			'risk'        => 'read',
			'tags'        => array( 'harmless' ),
		);
		$this->assertTrue( site_switchboard_register_pack( 'testpack', $args ) );

		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';
		try {
			wp_register_ability(
				'site-switchboard/testpack-shadow',
				array(
					'label'               => 'Other plugin',
					'description'         => 'Registered by another plugin first.',
					'category'            => 'site-switchboard-content',
					'execute_callback'    => static function () {
						return array( 'pack' => false );
					},
					'permission_callback' => '__return_true',
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}
		$this->registered[] = 'site-switchboard/testpack-shadow';
		$this->register_abilities();

		$this->assertSame( 'Other plugin', wp_get_ability( 'site-switchboard/testpack-shadow' )->get_label() );
		$this->assertNotContains( 'site-switchboard/testpack-shadow', \RebelCode\SiteSwitchboard\Server::candidate_tools(), 'another plugin\'s ability under this prefix is not served' );
		$this->assertNull( Packs::for_ability( 'site-switchboard/testpack-shadow' ) );
		$this->assertNull( Packs::ability( 'site-switchboard/testpack-shadow' ) );
		$this->assertArrayNotHasKey( 'site-switchboard/testpack-shadow', Packs::tags() );
		$this->assertSame( 'testpack', Packs::for_ability( 'site-switchboard/testpack-get-widget' )->id, 'control: what the pack registered is still its own' );
		$this->assertArrayHasKey( 'site-switchboard/testpack-get-widget', Packs::tags() );
	}
}
