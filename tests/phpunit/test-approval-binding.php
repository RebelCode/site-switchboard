<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Admin\Screens\Actions;
use RebelCode\SiteSwitchboard\Packs\Packs;
use RebelCode\SiteSwitchboard\Profiles\Presets;
use RebelCode\SiteSwitchboard\Profiles\Profiles;
use RebelCode\SiteSwitchboard\Profiles\Repository;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Safety\ExecutionGate;
use RebelCode\SiteSwitchboard\Safety\Grants;
use RebelCode\SiteSwitchboard\Safety\Guard;
use RebelCode\SiteSwitchboard\Safety\GuardException;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\StateVersion;
use RebelCode\SiteSwitchboard\Schema;
use RebelCode\SiteSwitchboard\Settings;

/**
 * An approval covers one call, by one connection and session, for the object
 * as the approver saw it and under the classification it was asked under.
 * Write limits are taken before a call runs, so parallel calls can't overrun
 * them.
 */
class Test_Approval_Binding extends TestCase {

	private string $login_cookie = '';

	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	public function set_up(): void {
		parent::set_up();
		Guard::end_call();
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		Guard::end_call();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function profile( string $mode = 'ask-all-writes', string $name = 'Binding' ): array {
		$profile = Repository::get(
			Repository::create(
				array(
					'name'          => $name . wp_rand(),
					'preset'        => Presets::FULL,
					'approval_mode' => $mode,
					'user_id'       => $this->admin_id,
				)
			)
		);
		Profiles::activate( $profile );
		return $profile;
	}

	private function asks( string $ability, array $input, bool $destructive, bool $forced = false ): ?GuardException {
		Guard::end_call();
		try {
			Guard::check( $ability, $input, $destructive, $forced );
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	private function approve( ?GuardException $e ): int {
		$this->assertNotNull( $e, 'the call was held for approval' );
		$this->assertSame( GuardException::APPROVAL_REQUIRED, $e->reason() );
		$this->assertTrue( Guard::decide( (int) $e->approval_id(), Guard::STATUS_APPROVED, $this->admin_id ) );
		return (int) $e->approval_id();
	}

	private function status( int $approval_id ): string {
		return (string) Guard::get_approval( $approval_id )['status'];
	}

	/**
	 * @return mixed
	 */
	private function ability( string $name, array $input ) {
		Guard::end_call();
		$ability = wp_get_ability( 'site-switchboard/' . $name );
		$this->assertNotNull( $ability, $name . ' is registered' );
		return $ability->execute( $input );
	}

	/* Classification ------------------------------------------------------ */

	public function test_an_approval_given_as_low_risk_does_not_cover_the_call_once_it_is_destructive(): void {
		$this->profile();
		Context::set( new Context( 'tier-a', 'app-password', $this->admin_id, 'cred' ) );
		$input    = array( 'post_id' => 4, 'title' => 'x' );
		$approval = $this->approve( $this->asks( 'site-switchboard/update-post', $input, false ) );
		$this->assertSame( 'low', Guard::get_approval( $approval )['tier'] );

		$again = $this->asks( 'site-switchboard/update-post', $input, true );
		$this->assertNotNull( $again, 'the destructive repeat is held' );
		$this->assertNotSame( $approval, (int) $again->approval_id() );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ), 'the low-risk approval is spent' );
		$this->assertStringContainsString( 'no longer applies', $again->getMessage() );
		$this->assertSame( 'destructive', Guard::get_approval( (int) $again->approval_id() )['tier'] );
	}

	public function test_an_approval_given_under_a_stricter_classification_covers_a_lower_one(): void {
		$this->profile();
		Context::set( new Context( 'tier-b', 'app-password', $this->admin_id, 'cred' ) );
		$input    = array( 'post_id' => 5, 'title' => 'y' );
		$approval = $this->approve( $this->asks( 'site-switchboard/update-post', $input, true ) );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', $input, false ) );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
	}

	public function test_an_approval_for_a_non_forced_call_does_not_cover_it_when_forced(): void {
		$this->profile();
		Context::set( new Context( 'forced', 'app-password', $this->admin_id, 'cred' ) );
		$input    = array( 'post_id' => 6 );
		$approval = $this->approve( $this->asks( 'site-switchboard/delete-post', $input, true ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/delete-post', $input, true, true ) );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );
	}

	public function test_an_approval_stays_with_the_profile_and_session_it_was_asked_in(): void {
		$first = $this->profile( 'ask-all-writes', 'First' );
		Context::set( new Context( 'sess-1', 'app-password', $this->admin_id, 'cred' ) );
		$input    = array( 'post_id' => 7, 'title' => 'z' );
		$approval = $this->approve( $this->asks( 'site-switchboard/update-post', $input, false ) );

		Context::set( new Context( 'sess-2', 'app-password', $this->admin_id, 'cred' ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', $input, false ), 'another session of the same connection asks again' );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ), 'and leaves the approval alone' );

		$this->profile( 'ask-all-writes', 'Second' );
		Context::set( new Context( 'sess-1', 'app-password', $this->admin_id, 'cred' ) );
		$this->assertNotNull( $this->asks( 'site-switchboard/update-post', $input, false ), 'another profile asks again' );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );

		Profiles::activate( $first );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', $input, false ), 'control: the session it was asked in can use it' );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
	}

	/**
	 * A context built the way an MCP request builds it, signed in through a
	 * login cookie, an Application Password, or nothing the plugin knows.
	 */
	private function request_context( string $via, string $session = 'same-label' ): Context {
		$_COOKIE = array();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		if ( 'cookie' === $via ) {
			if ( '' === $this->login_cookie ) {
				$expires            = time() + HOUR_IN_SECONDS;
				$token              = \WP_Session_Tokens::get_instance( $this->admin_id )->create( $expires );
				$this->login_cookie = wp_generate_auth_cookie( $this->admin_id, $expires, 'logged_in', $token );
			}
			$_COOKIE[ LOGGED_IN_COOKIE ] = $this->login_cookie;
		} elseif ( 'app' === $via ) {
			$GLOBALS['wp_rest_application_password_uuid'] = 'uuid-binding-test';
		}
		$request = new \WP_REST_Request( 'POST', '/site-switchboard/mcp' );
		$request->set_header( 'Mcp-Session-Id', $session );
		$context = Context::from_request( $request );
		$_COOKIE = array();
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		return $context;
	}

	public function test_a_cookie_session_approval_is_not_usable_by_an_app_password_connection_and_back(): void {
		$this->profile();
		foreach ( array( array( 'cookie', 'app' ), array( 'app', 'cookie' ) ) as $pair ) {
			list( $asked, $other ) = $pair;
			$asker = $this->request_context( $asked );
			$this->assertNotSame( '', $asker->grant_key(), $asked );
			$input = array( 'post_id' => 40, 'title' => $asked );

			Context::set( $asker );
			$approval = $this->approve( $this->asks( 'site-switchboard/update-post', $input, false ) );

			Context::set( $this->request_context( $other ) );
			$this->assertNotNull( $this->asks( 'site-switchboard/update-post', $input, false ), "{$asked} approval, {$other} call" );
			$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ), "{$asked}: the approval is left alone" );

			Context::set( $this->request_context( $asked ) );
			$this->assertNull( $this->asks( 'site-switchboard/update-post', $input, false ), "control: a later {$asked} call uses it" );
			$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		}
	}

	public function test_a_request_without_a_known_credential_binds_its_approval_to_itself(): void {
		$this->profile();
		$first = $this->request_context( 'none' );
		$this->assertNotSame( '', $first->grant_key() );
		$this->assertNotSame( $first->grant_key(), $this->request_context( 'none' )->grant_key() );

		$input = array( 'post_id' => 41, 'title' => 'none' );
		Context::set( $first );
		$approval = $this->approve( $this->asks( 'site-switchboard/update-post', $input, false ) );

		foreach ( array( $this->request_context( 'none' ), new Context( 'same-label', 'app-password', $this->admin_id ) ) as $other ) {
			Context::set( $other );
			$this->assertNotNull( $this->asks( 'site-switchboard/update-post', $input, false ) );
			$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );
		}
		Context::set( $first );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', $input, false ), 'control: the same request context uses it' );
	}

	/* State ------------------------------------------------------------------ */

	public function test_an_update_post_approval_lapses_when_the_post_changes_before_the_repeat(): void {
		$this->profile();
		Context::set( new Context( 'drift', 'app-password', $this->admin_id, 'cred' ) );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original', 'post_content' => 'Body one', 'post_status' => 'draft' ) );
		$input   = array( 'post_id' => $post_id, 'title' => 'Agent title' );

		$held = $this->ability( 'update-post', $input );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$approval = (int) $held->get_error_data()['approval_id'];
		$this->assertNotSame( '', Guard::get_approval( $approval )['state_version'] );
		$this->assertTrue( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id ) );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Someone retitled it after the approval',
			)
		);

		$again = $this->ability( 'update-post', $input );
		$this->assertWPError( $again );
		$this->assertSame( 'site_switchboard_approval_required', $again->get_error_code() );
		$this->assertSame( 'Someone retitled it after the approval', get_post( $post_id )->post_title );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );

		$this->assertTrue( Guard::decide( (int) $again->get_error_data()['approval_id'], Guard::STATUS_APPROVED, $this->admin_id ) );
		$this->assertIsArray( $this->ability( 'update-post', $input ), 'control: approved for the post as it is now, it runs' );
		$this->assertSame( 'Agent title', get_post( $post_id )->post_title );
	}

	public function test_replace_in_post_is_bound_to_the_post_too(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => 'one' ) );
		$before  = StateVersion::of( 'site-switchboard/replace-in-post', array( 'post_id' => $post_id ) );
		$this->assertNotSame( '', $before );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'two',
			)
		);
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/replace-in-post', array( 'post_id' => $post_id ) ) );
		$this->assertSame( '', StateVersion::of( 'site-switchboard/delete-thing', array( 'post_id' => $post_id ) ), 'abilities without a version have none' );
	}

	/**
	 * What the call targets, a change of it by someone else, and one the call has nothing to do with.
	 *
	 * @return array<string,array{0:string,1:callable,2:callable,3:callable}>
	 */
	public function data_targets(): array {
		$post  = static function ( array $input ): callable {
			return static function () use ( $input ): array {
				$id = self::factory()->post->create( array( 'post_content' => '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->', 'post_status' => 'publish' ) );
				update_post_meta( $id, 'site_switchboard_bind_colour', 'red' );
				return array( 'post_id' => $id ) + $input;
			};
		};
		$views = static function ( array $input ): void {
			update_post_meta( $input['post_id'], 'site_switchboard_bind_views', wp_rand() );
		};
		$other = static function (): void {
			self::factory()->post->create();
		};
		$write = static function ( string $field, $value ): callable {
			return static function ( array $input ) use ( $field, $value ): void {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( $field => $value ), array( 'ID' => $input['post_id'] ?? $input['menu_item_id'] ?? $input['media_id'] ) );
				clean_post_cache( $input['post_id'] ?? $input['menu_item_id'] ?? $input['media_id'] );
			};
		};
		$item  = static function ( array $input ): callable {
			return static function () use ( $input ): array {
				$menu = wp_create_nav_menu( 'Bound ' . wp_rand() );
				$link = array( 'menu-item-title' => 'Shop', 'menu-item-url' => 'https://example.com/shop', 'menu-item-status' => 'publish' );
				wp_update_nav_menu_item( $menu, 0, $link );
				return array( 'menu_item_id' => wp_update_nav_menu_item( $menu, 0, $link ) ) + $input;
			};
		};
		$meta  = static function ( string $key, $value ): callable {
			return static function ( array $input ) use ( $key, $value ): void {
				update_post_meta( $input['menu_item_id'] ?? $input['post_id'], $key, $value );
			};
		};
		$sibling = static function ( array $input ): void {
			$menu  = (int) wp_get_object_terms( $input['menu_item_id'], 'nav_menu', array( 'fields' => 'ids' ) )[0];
			$items = array_diff( array_map( 'intval', get_objects_in_term( $menu, 'nav_menu' ) ), array( $input['menu_item_id'] ) );
			update_post_meta( reset( $items ), '_menu_item_url', 'https://example.com/other' );
		};
		$term = static function (): array {
			return array( 'term_id' => self::factory()->category->create(), 'taxonomy' => 'category', 'name' => 'Agent name' );
		};
		$comment = static function ( array $input ): callable {
			return static function () use ( $input ): array {
				return array( 'comment_id' => self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create(), 'comment_approved' => '0' ) ) ) + $input;
			};
		};
		$recomment = static function ( array $input ): void {
			wp_update_comment( array( 'comment_ID' => $input['comment_id'], 'comment_content' => 'Buy pills here' ) );
		};
		$block  = array( 'path' => array( 0 ), 'block' => array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>Two</p>' ) );
		$fields = array( 'meta' => array( 'site_switchboard_bind_colour' => 'blue' ) );
		return array(
			'blocks'            => array( 'update-post-blocks', $post( $block ), $write( 'post_content', '<!-- wp:paragraph --><p>Theirs</p><!-- /wp:paragraph -->' ), $views ),
			'meta'              => array( 'update-post-meta', $post( $fields ), $meta( 'site_switchboard_bind_colour', 'green' ), $views ),
			'trash, content'    => array( 'trash-post', $post( array() ), $write( 'post_content', 'Theirs' ), $other ),
			'trash, meta'       => array( 'trash-post', $post( array() ), $meta( 'site_switchboard_bind_colour', 'green' ), $other ),
			'item title'        => array( 'update-menu-item', $item( array( 'title' => 'New' ) ), $write( 'post_title', 'Free money' ), $sibling ),
			'item address'      => array( 'update-menu-item', $item( array( 'title' => 'New' ) ), $meta( '_menu_item_url', 'https://example.net/' ), $sibling ),
			'item parent'       => array( 'update-menu-item', $item( array( 'title' => 'New' ) ), $meta( '_menu_item_menu_item_parent', '7' ), $sibling ),
			'item position'     => array( 'update-menu-item', $item( array( 'title' => 'New' ) ), $write( 'menu_order', 9 ), $sibling ),
			'item text'         => array( 'update-menu-item', $item( array( 'description' => 'New' ) ), $write( 'post_content', 'Theirs' ), $sibling ),
			'item menu'         => array(
				'update-menu-item',
				$item( array( 'title' => 'New' ) ),
				static function ( array $input ): void {
					wp_set_object_terms( $input['menu_item_id'], array( wp_create_nav_menu( 'Elsewhere ' . wp_rand() ) ), 'nav_menu' );
				},
				$sibling,
			),
			'item removal'      => array( 'delete-menu-item', $item( array() ), $meta( '_menu_item_url', 'https://example.net/' ), $sibling ),
			'term'              => array(
				'update-term',
				$term,
				static function ( array $input ): void {
					wp_update_term( $input['term_id'], 'category', array( 'description' => 'Theirs' ) );
				},
				static function (): void {
					self::factory()->category->create();
				},
			),
			'comment approval'  => array( 'moderate-comment', $comment( array( 'action' => 'approve' ) ), $recomment, $other ),
			'comment edit'      => array( 'update-comment', $comment( array( 'author' => 'Pat' ) ), $recomment, $other ),
			'settings'          => array(
				'update-settings',
				static function (): array {
					return array( 'blogname' => 'Agent name' );
				},
				static function (): void {
					update_option( 'blogname', 'Theirs' );
				},
				static function (): void {
					update_option( 'blogdescription', 'Another tagline' );
				},
			),
			'media'             => array(
				'update-media',
				static function (): array {
					return array( 'media_id' => self::factory()->attachment->create( array( 'post_mime_type' => 'image/png', 'post_title' => 'Dot' ) ), 'title' => 'New' );
				},
				$write( 'post_title', 'Theirs' ),
				$other,
			),
		);
	}

	/**
	 * @dataProvider data_targets
	 */
	public function test_an_approval_covers_what_the_call_changes_as_it_was( string $tool, callable $target, callable $change, callable $unrelated ): void {
		$this->profile();
		Context::set( new Context( 'targets', 'app-password', $this->admin_id, 'cred' ) );
		$input    = $target();
		$approval = $this->approved_call( $tool, $input );
		$change( $input );
		$again = $this->ability( $tool, $input );
		$this->assertWPError( $again, 'it asks again once the target changed' );
		$this->assertSame( 'site_switchboard_approval_required', $again->get_error_code() );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );

		$input    = $target();
		$approval = $this->approved_call( $tool, $input );
		$unrelated( $input );
		$this->assertIsArray( $this->ability( $tool, $input ), 'control: another change leaves the approval in force' );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
	}

	public function test_every_write_tool_tracks_its_target_or_has_none_to_track(): void {
		$tracked = array_merge( array_column( $this->data_targets(), 0 ), array( 'update-post', 'replace-in-post', 'restore-revision', 'restore-post' ) );
		// These add something new, or carry the token of a preview that is checked again.
		$adds = array( 'create-post', 'create-term', 'create-menu', 'add-menu-item', 'create-template', 'create-redirect', 'create-woo-product', 'create-woo-coupon', 'upload-media', 'upload-media-from-url', 'create-upload-url', 'bulk-update-prices', 'bulk-update-stock' );
		$seen = 0;
		foreach ( wp_get_abilities() as $name => $ability ) {
			$short = substr( $name, strlen( 'site-switchboard/' ) );
			if ( 0 !== strpos( $name, 'site-switchboard/' ) || ! empty( $ability->get_meta()['annotations']['readonly'] ) || in_array( $short, $adds, true ) ) {
				continue;
			}
			++$seen;
			$pack = Packs::for_ability( $name );
			$defs = $pack ? array_column( $pack->abilities, 'state_version', 'name' ) : array();
			$this->assertTrue( in_array( $short, $tracked, true ) || isset( $defs[ $short ] ), $short );
		}
		$this->assertGreaterThanOrEqual( 25, $seen );

		$post_id = self::factory()->post->create( array( 'post_status' => 'trash' ) );
		$before  = StateVersion::of( 'site-switchboard/restore-post', array( 'post_id' => $post_id ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_content' => 'Theirs' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/restore-post', array( 'post_id' => $post_id ) ) );
	}

	public function test_a_customer_note_approval_covers_who_gets_the_email(): void {
		$order = $this->woo_order();
		$order->set_billing_email( 'pat@example.com' );
		$order->save();
		$this->approver( 'note' );
		$input    = array( 'order_id' => $order->get_id(), 'note' => 'On its way', 'customer_note' => true );
		$approval = $this->approved_call( 'add-woo-order-note', $input );
		$order->set_billing_email( 'sam@example.com' );
		$order->save();
		$this->assertWPError( $this->ability( 'add-woo-order-note', $input ) );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );

		$input['note'] = 'Packed';
		$this->approved_call( 'add-woo-order-note', $input );
		$order->add_order_note( 'Picked from shelf 4' );
		$this->assertIsArray( $this->ability( 'add-woo-order-note', $input ), 'control: a private note leaves it' );
	}

	public function test_an_acf_approval_covers_the_fields_it_names(): void {
		$this->assertTrue( function_exists( 'acf_add_local_field_group' ), 'ACF is installed in the test site' );
		acf_add_local_field_group(
			array(
				'key'      => 'group_site_switchboard_bind',
				'title'    => 'Bound',
				'fields'   => array(
					array( 'key' => 'field_site_switchboard_bind_a', 'label' => 'Lead', 'name' => 'bind_lead', 'type' => 'text' ),
					array( 'key' => 'field_site_switchboard_bind_b', 'label' => 'Views', 'name' => 'bind_views', 'type' => 'number' ),
				),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		$this->profile();
		Context::set( new Context( 'acf', 'app-password', $this->admin_id, 'cred' ) );
		$input    = array( 'post_id' => self::factory()->post->create(), 'values' => array( 'bind_lead' => 'Agent lead' ) );
		$approval = $this->approved_call( 'update-acf-fields', $input );
		update_field( 'field_site_switchboard_bind_a', 'Theirs', $input['post_id'] );
		$this->assertWPError( $this->ability( 'update-acf-fields', $input ) );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );

		$input['values']['bind_lead'] = 'Second lead';
		$this->approved_call( 'update-acf-fields', $input );
		update_field( 'field_site_switchboard_bind_b', 7, $input['post_id'] );
		$this->assertIsArray( $this->ability( 'update-acf-fields', $input ), 'control: another field leaves it' );
	}

	public function test_a_post_approval_ignores_meta_and_fields_the_call_does_not_touch(): void {
		$this->profile();
		Context::set( new Context( 'narrow', 'app-password', $this->admin_id, 'cred' ) );
		$post_id = self::factory()->post->create( array( 'post_title' => 'Original', 'post_status' => 'draft' ) );
		update_post_meta( $post_id, 'site_switchboard_bind_views', 1 );
		update_post_meta( $post_id, 'site_switchboard_bind_colour', 'red' );

		$cases = array(
			'title'      => array( array( 'title' => 'Agent title' ), 'post_title' ),
			'meta'       => array( array( 'meta' => array( 'site_switchboard_bind_colour' => 'blue' ) ), 'site_switchboard_bind_colour' ),
			'replace-in' => array( array( 'find' => 'Original', 'replace' => 'New' ), 'post_title' ),
		);
		foreach ( $cases as $label => list( $change, $touched ) ) {
			$ability = 'replace-in' === $label ? 'site-switchboard/replace-in-post' : 'site-switchboard/update-post';
			$input   = array_merge( array( 'post_id' => $post_id ), $change, 'replace-in' === $label ? array( 'fields' => array( 'title' ) ) : array() );
			$before  = StateVersion::of( $ability, $input );

			update_post_meta( $post_id, 'site_switchboard_bind_views', (int) get_post_meta( $post_id, 'site_switchboard_bind_views', true ) + 1 );
			$this->assertSame( $before, StateVersion::of( $ability, $input ), "{$label}: a view counter leaves it" );

			if ( 'post_title' === $touched ) {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => 'Changed ' . $label ), array( 'ID' => $post_id ) );
			} else {
				update_post_meta( $post_id, $touched, 'green' );
			}
			clean_post_cache( $post_id );
			$this->assertNotSame( $before, StateVersion::of( $ability, $input ), "{$label}: a touched field moves it" );
		}

		$input    = array( 'post_id' => $post_id, 'title' => 'Approved title' );
		$approval = $this->approve( $this->asks( 'site-switchboard/update-post', $input, false ) );
		update_post_meta( $post_id, 'site_switchboard_bind_views', 99 );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', $input, false ), 'the approval survives a view counter' );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
	}

	public function test_a_post_approval_always_covers_status_and_resolves_taxonomy_names(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Draft', 'post_status' => 'draft' ) );
		$input   = array( 'post_id' => $post_id, 'title' => 'Agent title' );
		$before  = StateVersion::of( 'site-switchboard/update-post', $input );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'publish' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-post', $input ), 'publishing the draft in between expires it' );

		$cat = self::factory()->category->create();
		foreach ( array( 'Category', ' category', 'category' ) as $name ) {
			$terms  = array( 'post_id' => $post_id, 'terms' => array( $name => array( $cat ) ) );
			$before = StateVersion::of( 'site-switchboard/update-post', $terms );
			update_post_meta( $post_id, 'site_switchboard_bind_views', wp_rand() );
			$this->assertSame( $before, StateVersion::of( 'site-switchboard/update-post', $terms ), "{$name}: a view counter leaves it" );
			wp_set_object_terms( $post_id, array( (int) $cat ), 'category', true );
			wp_remove_object_terms( $post_id, 1, 'category' );
			wp_set_object_terms( $post_id, array( wp_rand( 1000, 9999 ) . '-tag' ), 'post_tag' );
			$moved = StateVersion::of( 'site-switchboard/update-post', $terms );
			wp_set_object_terms( $post_id, array(), 'category' );
			$this->assertNotSame( $moved, StateVersion::of( 'site-switchboard/update-post', $terms ), "{$name}: the category's terms are bound" );
		}

		$unknown = array( 'post_id' => $post_id, 'terms' => array( 'no_such_taxonomy' => array( 1 ) ) );
		$before  = StateVersion::of( 'site-switchboard/update-post', $unknown );
		update_post_meta( $post_id, 'site_switchboard_bind_views', 'unresolved' );
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-post', $unknown ), 'an unknown taxonomy binds the whole post' );
	}

	/**
	 * @return array<string,array{0:callable,1?:bool}> A change to a draft, and whether the approval to publish it still counts.
	 */
	public function data_changes_to_a_draft(): array {
		$column = static function ( string $column ): callable {
			return static function ( int $id ) use ( $column ): void {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( $column => 'theirs' ), array( 'ID' => $id ) );
				clean_post_cache( $id );
			};
		};
		$meta   = static function ( string $key, $value ): callable {
			return static function ( int $id ) use ( $key, $value ): void {
				update_post_meta( $id, $key, $value );
			};
		};
		return array(
			'title'             => array( $column( 'post_title' ) ),
			'content'           => array( $column( 'post_content' ) ),
			'excerpt'           => array( $column( 'post_excerpt' ) ),
			'slug'              => array( $column( 'post_name' ) ),
			'new custom field'  => array( $meta( 'site_switchboard_bind_link', 'https://example.net/' ) ),
			'custom field'      => array( $meta( 'site_switchboard_bind_colour', 'green' ) ),
			'custom field gone' => array(
				static function ( int $id ): void {
					delete_post_meta( $id, 'site_switchboard_bind_colour' );
				},
			),
			'tags'              => array(
				static function ( int $id ): void {
					wp_set_object_terms( $id, array( 'theirs' ), 'post_tag' );
				},
			),
			'search title'      => array( $meta( '_yoast_wpseo_title', 'Theirs' ) ),
			'template'          => array( $meta( '_wp_page_template', 'theirs.php' ) ),
			'featured image'    => array( $meta( '_thumbnail_id', 99 ) ),
			'elementor design'  => array( $meta( '_elementor_data', '[]' ) ),
			'editor lock'       => array( $meta( '_edit_lock', '1:1' ), true ),
			'embed cache'       => array( $meta( '_oembed_time_abc', 5 ), true ),
			'nothing'           => array(
				static function (): void {
				},
				true,
			),
		);
	}

	/**
	 * @dataProvider data_changes_to_a_draft
	 */
	public function test_an_approval_to_publish_covers_all_an_agent_can_change_in_a_draft( callable $change, bool $holds = false ): void {
		$this->profile( 'ask' );
		Context::set( new Context( 'publish', 'app-password', $this->admin_id, 'cred' ) );
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$id = self::factory()->post->create( array( 'post_title' => 'Draft', 'post_status' => $status ) );
			update_post_meta( $id, 'site_switchboard_bind_colour', 'red' );
			$input    = array( 'post_id' => $id, 'status' => 'publish' );
			$approval = $this->approved_call( 'update-post', $input );
			$modified = get_post( $id )->post_modified_gmt;
			$change( $id );
			$this->assertSame( $modified, get_post( $id )->post_modified_gmt, 'the modified time does not give it away' );

			$result = $this->ability( 'update-post', $input );
			if ( $holds ) {
				$this->assertIsArray( $result, 'control' );
				$this->assertSame( 'publish', get_post_status( $id ) );
				continue;
			}
			$this->assertWPError( $result );
			$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );
			$this->assertSame( $status, get_post_status( $id ) );
		}
	}

	public function test_a_live_post_keeps_its_status_approval_when_other_fields_change(): void {
		$this->profile( 'ask' );
		Context::set( new Context( 'live', 'app-password', $this->admin_id, 'cred' ) );
		foreach ( array( 'draft', 'private' ) as $status ) {
			$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			$this->approved_call( 'update-post', array( 'post_id' => $id, 'status' => $status ) );
			update_post_meta( $id, 'site_switchboard_bind_views', 5 );
			$this->assertIsArray( $this->ability( 'update-post', array( 'post_id' => $id, 'status' => $status ) ) );
			$this->assertSame( $status, get_post_status( $id ) );
		}
	}

	public function test_a_product_approval_covers_every_price_or_stock_field_once_one_is_touched(): void {
		$this->assertNotNull( wp_get_ability( 'site-switchboard/update-woo-product-price' ) );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Desk' );
		$product->set_regular_price( '50.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();
		$id    = $product->get_id();
		$price = array( 'product_id' => $id, 'regular_price' => '55.00' );
		$stock = array( 'product_id' => $id, 'stock_quantity' => 3 );

		$before = StateVersion::of( 'site-switchboard/update-woo-product-price', $price );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, array( 'meta_value' => '40.00' ), array( 'post_id' => $id, 'meta_key' => '_sale_price' ) );
		if ( 0 === $GLOBALS['wpdb']->rows_affected ) {
			add_post_meta( $id, '_sale_price', '40.00' );
		}
		wp_cache_flush();
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-woo-product-price', $price ), 'a sale price set in between expires a regular price approval' );

		$before = StateVersion::of( 'site-switchboard/update-woo-product-stock', $stock );
		update_post_meta( $id, '_backorders', 'notify' );
		wp_cache_flush();
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-woo-product-stock', $stock ), 'backorders changed in between expire a stock approval' );
	}

	public function test_a_product_approval_is_bound_to_the_fields_the_call_changes(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Lamp' );
		$product->set_regular_price( '20.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$input  = array(
			'product_id'    => $product->get_id(),
			'regular_price' => '22.00',
		);
		$this->assertNotNull( wp_get_ability( 'site-switchboard/update-woo-product-price' ) );
		$this->backdate( $product->get_id() );
		$before = StateVersion::of( 'site-switchboard/update-woo-product-price', $input );
		$this->assertNotSame( '', $before );

		wc_update_product_stock( wc_get_product( $product->get_id() ), 9 );
		$this->assertNotSame( self::BACKDATED, get_post( $product->get_id() )->post_modified_gmt, 'the sale moved the modified time' );
		$this->assertSame( $before, StateVersion::of( 'site-switchboard/update-woo-product-price', $input ), 'a sale moving the stock leaves a price approval' );

		$fresh = wc_get_product( $product->get_id() );
		$fresh->set_regular_price( '21.00' );
		$fresh->save();
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-woo-product-price', $input ), 'a price change expires it' );
	}

	private const BACKDATED = '2026-01-01 10:00:00';

	/**
	 * Puts the modified time in the past, so the next save has to move it.
	 */
	private function backdate( int ...$ids ): void {
		global $wpdb;
		foreach ( $ids as $id ) {
			$wpdb->update( $wpdb->posts, array( 'post_modified' => self::BACKDATED, 'post_modified_gmt' => self::BACKDATED ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		wp_cache_flush();
	}

	/**
	 * @param array<string,mixed> $props
	 */
	private function woo_product( array $props = array() ): int {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$this->assertNotNull( wp_get_ability( 'site-switchboard/update-woo-product-price' ) );
		$product = new \WC_Product_Simple();
		if ( ! empty( $props['variation'] ) ) {
			$size = new \WC_Product_Attribute();
			$size->set_name( 'Size' );
			$size->set_options( array( 'S', 'M' ) );
			$size->set_variation( true );
			$parent = new \WC_Product_Variable();
			$parent->set_name( 'Shirt' );
			$parent->set_status( 'publish' );
			$parent->set_attributes( array( $size ) );
			$product = new \WC_Product_Variation();
			$product->set_parent_id( $parent->save() );
			$product->set_attributes( array( 'size' => 'S' ) );
		}
		unset( $props['variation'] );
		$product->set_props(
			$props + array(
				'name'           => 'Lamp',
				'status'         => 'publish',
				'regular_price'  => '20.00',
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		return $product->save();
	}

	private function sell( int $product_id ): void {
		$order = wc_create_order();
		$order->add_product( wc_get_product( $product_id ), 2 );
		$order->calculate_totals( false );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertSame( 8, (int) wc_get_product( $product_id )->get_stock_quantity( 'edit' ), 'the order took the stock' );
	}

	/**
	 * @return array<string,array{0:string,1:string,2:array<string,mixed>}>
	 */
	public function data_price_calls(): array {
		return array(
			'price tool'       => array( 'update-woo-product-price', 'product_id', array() ),
			'product tool'     => array( 'update-woo-product', 'product_id', array() ),
			'variation, price' => array( 'update-woo-product-price', 'product_id', array( 'variation' => true ) ),
			'variation tool'   => array( 'update-woo-product-variation', 'variation_id', array( 'variation' => true ) ),
		);
	}

	/**
	 * @dataProvider data_price_calls
	 */
	public function test_an_order_leaves_an_approved_price_change_in_force( string $tool, string $key, array $props ): void {
		$id    = $this->woo_product( $props );
		$input = array( $key => $id, 'regular_price' => '25.00' );
		$this->profile( 'ask' );
		Context::set( new Context( 'price-sale', 'app-password', $this->admin_id, 'cred' ) );
		$this->backdate( $id );

		$held = $this->ability( $tool, $input );
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $held->get_error_message() );
		$approval = (int) $held->get_error_data()['approval_id'];
		$this->sell( $id );
		$this->assertTrue( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id ) );
		wc_update_product_stock( wc_get_product( $id ), 0 );
		$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt, 'the sales moved the modified time' );

		$this->assertIsArray( $this->ability( $tool, $input ), 'the approved price change runs' );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		$this->assertSame( '25.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
		$this->assertSame( 0, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ) );
	}

	/**
	 * @return array<string,array{0:callable,1?:bool}>
	 */
	public function data_changes_that_expire_a_price_approval(): array {
		$set = static function ( string $prop, $value ): callable {
			return static function ( int $id ) use ( $prop, $value ): void {
				$product = wc_get_product( $id );
				$product->{'set_' . $prop}( $value );
				$product->save();
			};
		};
		$parent = static function ( callable $change ): callable {
			return static function ( int $id ) use ( $change ): void {
				$change( wc_get_product( $id )->get_parent_id() );
			};
		};
		return array(
			'regular price'     => array( $set( 'regular_price', '21.00' ) ),
			'sale price'        => array( $set( 'sale_price', '15.00' ) ),
			'sale start'        => array( $set( 'date_on_sale_from', '2027-03-01' ) ),
			'sale end'          => array( $set( 'date_on_sale_to', '2027-03-09' ) ),
			'status'            => array( $set( 'status', 'private' ) ),
			'visibility'        => array( $set( 'catalog_visibility', 'hidden' ) ),
			'password'          => array( $set( 'post_password', 'open' ) ),
			'tax status'        => array( $set( 'tax_status', 'none' ) ),
			'tax class'         => array( $set( 'tax_class', 'reduced-rate' ) ),
			'type'              => array(
				static function ( int $id ): void {
					wp_set_object_terms( $id, 'external', 'product_type' );
				},
			),
			'variation price'   => array( $set( 'regular_price', '21.00' ), true ),
			'variation status'  => array( $set( 'status', 'private' ), true ),
			'parent status'     => array( $parent( $set( 'status', 'draft' ) ), true ),
			'parent tax class'  => array( $parent( $set( 'tax_class', 'reduced-rate' ) ), true ),
			'another parent'    => array(
				static function ( int $id ): void {
					$other = new \WC_Product_Variable();
					$other->set_name( 'Coat' );
					$other->set_status( 'publish' );
					wp_update_post( array( 'ID' => $id, 'post_parent' => $other->save() ) );
				},
				true,
			),
		);
	}

	/**
	 * The modified time is put back after each change, so only the changed
	 * value itself can expire the approval.
	 *
	 * @dataProvider data_changes_that_expire_a_price_approval
	 */
	public function test_a_price_approval_expires_when_what_the_price_does_changes( callable $change, bool $variation = false ): void {
		$id    = $this->woo_product( array( 'variation' => $variation ) );
		$input = array( 'product_id' => $id, 'regular_price' => '25.00' );
		$name  = 'site-switchboard/update-woo-product-price';
		$this->backdate( $id );
		$before = StateVersion::of( $name, $input );
		$this->assertNotSame( '', $before );
		$this->assertSame( $before, StateVersion::of( $name, $input ), 'control: stable while nothing changes' );

		$change( $id );
		$this->backdate( $id );
		$this->assertNotSame( $before, StateVersion::of( $name, $input ) );
	}

	public function test_a_stock_approval_expires_when_the_stock_changes_and_not_when_the_price_does(): void {
		foreach ( array( 'update-woo-product-stock' => 'product_id', 'update-woo-product-variation' => 'variation_id' ) as $tool => $key ) {
			$id    = $this->woo_product( array( 'variation' => 'variation_id' === $key ) );
			$input = array( $key => $id, 'stock_quantity' => 50 );
			$this->backdate( $id );
			$before = StateVersion::of( 'site-switchboard/' . $tool, $input );
			$this->assertNotSame( '', $before );

			$product = wc_get_product( $id );
			$product->set_regular_price( '21.00' );
			$product->save();
			$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt );
			$this->assertSame( $before, StateVersion::of( 'site-switchboard/' . $tool, $input ), $tool . ': a price change leaves it' );

			$this->sell( $id );
			$this->backdate( $id );
			$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/' . $tool, $input ), $tool . ': an order expires it' );
		}
	}

	private function colour( string $option ): \WC_Product_Attribute {
		$colour = new \WC_Product_Attribute();
		$colour->set_name( 'Colour' );
		$colour->set_options( array( $option ) );
		return $colour;
	}

	public function test_a_status_approval_covers_the_product_as_it_was_shown(): void {
		$changes = array(
			'name'             => 'Another lamp',
			'regular_price'    => '90.00',
			'description'      => 'Rewritten.',
			'weight'           => '4',
			'attributes'       => array( $this->colour( 'Blue' ) ),
			'backorders'       => 'yes',
			'low_stock_amount' => 3,
		);
		foreach ( array( 'draft' => 'publish', 'publish' => 'draft' ) as $from => $to ) {
			foreach ( array( 'update-woo-product', 'update-woo-product-status' ) as $tool ) {
				$id     = $this->woo_product( array( 'status' => $from, 'attributes' => array( $this->colour( 'Red' ) ) ) );
				$input  = array( 'product_id' => $id, 'status' => $to );
				$before = $this->state_now( $tool, $input, $id );
				foreach ( $changes as $prop => $value ) {
					$this->change( $id, $prop, $value );
					$after = $this->state_now( $tool, $input, $id );
					$this->assertNotSame( $before, $after, "{$tool} {$from}: {$prop} expires it" );
					$before = $after;
				}
			}
		}
	}

	/**
	 * The state with the modified time put back, so it can't be what differs.
	 *
	 * @param array<string,mixed> $input
	 */
	private function state_now( string $tool, array $input, int ...$ids ): string {
		$this->backdate( ...$ids );
		$state = StateVersion::of( 'site-switchboard/' . $tool, $input );
		$this->assertNotSame( '', $state );
		return $state;
	}

	private function change( int $id, string $prop, $value ): void {
		$product = wc_get_product( $id );
		$product->{'set_' . $prop}( $value );
		$product->save();
	}

	/**
	 * @return array{0:int,1:int,2:int} A variable product, its published variation and its draft one.
	 */
	private function woo_variable( string $status ): array {
		$variation = $this->woo_product( array( 'variation' => true ) );
		$parent    = wc_get_product( $variation )->get_parent_id();
		$this->change( $parent, 'manage_stock', true );
		$this->change( $parent, 'status', $status );
		$hidden = new \WC_Product_Variation();
		$hidden->set_parent_id( $parent );
		$hidden->set_attributes( array( 'size' => 'M' ) );
		$hidden->set_regular_price( '30.00' );
		$hidden->set_status( 'draft' );
		$hidden->save();
		$this->assertNotContains( $hidden->get_id(), wc_get_product( $parent )->get_children(), 'WooCommerce does not list a draft variation' );
		return array( $parent, $variation, $hidden->get_id() );
	}

	/**
	 * @return array<string,array{0:callable}> Each gets the parent, the published variation and the draft one.
	 */
	public function data_changes_below_a_draft_variable_product(): array {
		$set = static function ( int $which, string $prop, $value ): callable {
			return static function ( int ...$ids ) use ( $which, $prop, $value ): void {
				$product = wc_get_product( $ids[ $which ] );
				$product->{'set_' . $prop}( $value );
				$product->save();
			};
		};
		return array(
			'variation price'       => array( $set( 1, 'regular_price', '5.00' ) ),
			'variation status'      => array( $set( 1, 'status', 'private' ) ),
			'variation attributes'  => array( $set( 1, 'attributes', array( 'size' => 'M' ) ) ),
			'new variation'         => array(
				static function ( int $parent ): void {
					$new = new \WC_Product_Variation();
					$new->set_parent_id( $parent );
					$new->set_regular_price( '1.00' );
					$new->save();
				},
			),
			'variation deleted'     => array(
				static function ( int $parent, int $variation ): void {
					wc_get_product( $variation )->delete( true );
				},
			),
			'variation backorders'  => array( $set( 1, 'backorders', 'yes' ) ),
			'variation quantity'    => array( $set( 1, 'stock_quantity', 900 ) ),
			'product backorders'    => array( $set( 0, 'backorders', 'yes' ) ),
			'draft variation price' => array( $set( 2, 'regular_price', '5.00' ) ),
			'draft variation shown' => array( $set( 2, 'status', 'publish' ) ),
		);
	}

	/**
	 * @dataProvider data_changes_below_a_draft_variable_product
	 */
	public function test_a_publish_approval_of_a_variable_product_covers_its_variations( callable $change ): void {
		$ids = $this->woo_variable( 'draft' );
		foreach ( array( 'update-woo-product', 'update-woo-product-status' ) as $tool ) {
			$input  = array( 'product_id' => $ids[0], 'status' => 'publish' );
			$before = $this->state_now( $tool, $input, ...$ids );
			$this->assertSame( $before, $this->state_now( $tool, $input, ...$ids ), 'control: stable while nothing changes' );
			if ( 'update-woo-product' === $tool ) {
				$first = $before;
				continue;
			}
			$change( ...$ids );
			$this->assertNotSame( $before, $this->state_now( $tool, $input, ...$ids ) );
			$this->assertNotSame( $first, $this->state_now( 'update-woo-product', $input, ...$ids ) );
		}
	}

	public function test_publishing_a_product_with_the_post_tool_covers_its_variations_too(): void {
		$ids    = $this->woo_variable( 'draft' );
		$input  = array( 'post_id' => $ids[0], 'status' => 'publish' );
		$before = $this->state_now( 'update-post', $input, ...$ids );
		$this->change( $ids[1], 'regular_price', '5.00' );
		$this->assertNotSame( $before, $this->state_now( 'update-post', $input, ...$ids ) );
	}

	public function test_a_draft_products_stock_is_part_of_its_publish_approval(): void {
		$id     = $this->woo_product( array( 'status' => 'draft' ) );
		$input  = array( 'product_id' => $id, 'status' => 'publish' );
		$before = $this->state_now( 'update-woo-product-status', $input, $id );
		$this->change( $id, 'stock_quantity', 900 );
		$this->assertNotSame( $before, $this->state_now( 'update-woo-product-status', $input, $id ) );
	}

	public function test_a_sale_on_a_live_product_leaves_a_status_approval_in_force(): void {
		$simple                    = $this->woo_product();
		list( $parent, $variation ) = $this->woo_variable( 'publish' );
		$member                    = $this->woo_product();
		$group                     = new \WC_Product_Grouped();
		$group->set_name( 'Set' );
		$group->set_status( 'publish' );
		$group->set_children( array( $member ) );
		$group->save();
		$this->approver( 'live-status' );
		foreach ( array( array( $simple, $simple ), array( $parent, $variation ), array( $group->get_id(), $member ), array( $variation, $variation ) ) as $case => list( $target, $sold ) ) {
			if ( 3 === $case ) {
				$this->change( $parent, 'status', 'publish' );
				$this->change( $sold, 'stock_quantity', 10 );
			}
			$tool  = 3 === $case ? 'update-woo-product-variation' : 'update-woo-product-status';
			$input = 3 === $case ? array( 'variation_id' => $target, 'status' => 'private' ) : array( 'product_id' => $target, 'status' => 'draft' );
			$this->backdate( $target, $sold );
			$approval = $this->approved_call( $tool, $input );
			$this->sell( $sold );
			wc_update_product_stock( wc_get_product( $sold ), 0 );
			update_post_meta( $target, 'site_switchboard_bind_views', wp_rand() );
			wp_cache_flush();
			$this->assertNotSame( self::BACKDATED, get_post( $sold )->post_modified_gmt );
			$this->assertIsArray( $this->ability( $tool, $input ), 'case ' . $case );
			$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		}
	}

	public function test_a_publish_approval_of_a_group_covers_the_products_in_it(): void {
		list( $parent, $variation ) = $this->woo_variable( 'publish' );
		$member                    = $this->woo_product();
		$group                     = new \WC_Product_Grouped();
		$group->set_name( 'Set' );
		$group->set_status( 'draft' );
		$group->save();
		$group->set_children( array( $member, $parent, $group->get_id() ) );
		$group->save();
		$input  = array( 'product_id' => $group->get_id(), 'status' => 'publish' );
		$ids    = array( $group->get_id(), $member, $parent, $variation );
		$before = $this->state_now( 'update-woo-product-status', $input, ...$ids );
		foreach ( array( $member, $variation ) as $id ) {
			$this->change( $id, 'regular_price', '3.00' );
			$after = $this->state_now( 'update-woo-product-status', $input, ...$ids );
			$this->assertNotSame( $before, $after );
			$before = $after;
		}
	}

	public function test_a_publish_approval_covers_the_page_content_kept_in_custom_fields(): void {
		$this->assertTrue( \RebelCode\SiteSwitchboard\Abilities\Seo::active(), 'an SEO plugin is loaded' );
		$id     = $this->woo_product( array( 'status' => 'draft' ) );
		$input  = array( 'product_id' => $id, 'status' => 'publish' );
		$before = $this->state_now( 'update-woo-product-status', $input, $id );
		foreach ( array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_meta-robots-noindex', 'care_instructions', '_elementor_data', '_wp_page_template' ) as $key ) {
			update_post_meta( $id, $key, '1' );
			$after = $this->state_now( 'update-woo-product-status', $input, $id );
			$this->assertNotSame( $before, $after, $key );
			$before = $after;
		}
		update_post_meta( $id, '_edit_lock', time() . ':1' );
		update_post_meta( $id, 'total_sales', 5 );
		$this->assertSame( $before, $this->state_now( 'update-woo-product-status', $input, $id ), 'internal fields leave it' );
	}

	public function test_a_status_approval_covers_the_terms_agents_can_change(): void {
		register_taxonomy( 'binding_shelf', 'product', array( 'public' => true ) );
		register_taxonomy( 'binding_ledger', 'product', array( 'public' => false ) );
		foreach ( array( 'draft' => 'publish', 'publish' => 'draft' ) as $from => $to ) {
			$id     = $this->woo_product( array( 'status' => $from ) );
			$input  = array( 'product_id' => $id, 'status' => $to );
			$before = $this->state_now( 'update-woo-product-status', $input, $id );
			wp_set_object_terms( $id, 'Counted', 'binding_ledger' );
			$this->assertSame( $before, $this->state_now( 'update-woo-product-status', $input, $id ), $from . ' control: a taxonomy agents cannot reach leaves it' );
			wp_set_object_terms( $id, 'Top shelf', 'binding_shelf' );
			$this->assertNotSame( $before, $this->state_now( 'update-woo-product-status', $input, $id ), $from );
		}
		unregister_taxonomy( 'binding_shelf' );
		unregister_taxonomy( 'binding_ledger' );
	}

	/**
	 * Page builders keep the layout in protected fields and save the post with it.
	 */
	public function test_a_publish_approval_expires_when_a_page_builder_saves_another_layout(): void {
		$this->approver( 'builder-layout' );
		foreach ( array( 'draft' => 'publish', 'publish' => 'draft' ) as $from => $to ) {
			$id    = $this->woo_product( array( 'status' => $from ) );
			$input = array( 'product_id' => $id, 'status' => $to );
			$this->backdate( $id );
			$approval = $this->approved_call( 'update-woo-product-status', $input );
			update_post_meta( $id, '_fl_builder_data', array( 'row' => 'Another layout' ) );
			wp_update_post( array( 'ID' => $id ) );
			$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt );

			$result = $this->ability( 'update-woo-product-status', $input );
			if ( 'publish' === $from ) {
				$this->assertIsArray( $result, 'control: the modified time of a live product, which sales move, leaves it' );
				$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
				continue;
			}
			$this->assertWPError( $result );
			$this->assertSame( 'site_switchboard_approval_required', $result->get_error_code() );
			$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );
			$this->assertSame( 'draft', get_post_status( $id ) );
		}
	}

	/**
	 * Asks with a call that waits, and approves it.
	 *
	 * @param array<string,mixed> $input
	 */
	private function approved_call( string $tool, array $input ): int {
		$held = $this->ability( $tool, $input );
		$this->assertWPError( $held );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $held->get_error_message() );
		$approval = (int) $held->get_error_data()['approval_id'];
		$this->assertTrue( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id ) );
		return $approval;
	}

	private function read_version( int $id ): string {
		return (string) $this->ability( 'get-woo-product', array( 'product_id' => $id ) )['version'];
	}

	private function assertConflict( $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( 'site_switchboard_conflict', $result->get_error_code(), $message );
	}

	private function reprice( int $id, string $price ): void {
		$product = wc_get_product( $id );
		$product->set_regular_price( $price );
		$product->save();
	}

	private function approver( string $session ): void {
		$this->profile( 'ask' );
		Context::set( new Context( $session, 'app-password', $this->admin_id, 'cred' ) );
	}

	/**
	 * @dataProvider data_price_calls
	 */
	public function test_a_sale_between_approval_and_repeat_keeps_the_expected_version( string $tool, string $key, array $props ): void {
		$id = $this->woo_product( $props );
		$this->approver( 'expected-sale' );
		$this->backdate( $id );
		$input    = array( $key => $id, 'regular_price' => '25.00', 'expected' => $this->read_version( $id ) );
		$approval = $this->approved_call( $tool, $input );

		$this->sell( $id );
		$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt, 'the sale moved the modified time' );

		$this->assertIsArray( $this->ability( $tool, $input ), 'the same call runs with no new approval' );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		$this->assertSame( '25.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
		$this->assertSame( 8, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ) );
	}

	/**
	 * @dataProvider data_price_calls
	 */
	public function test_a_price_someone_else_edited_still_conflicts_with_the_expected_version( string $tool, string $key, array $props ): void {
		$id = $this->woo_product( $props );
		$this->approver( 'expected-price' );
		$this->backdate( $id );
		$input = array( $key => $id, 'regular_price' => '25.00', 'expected' => $this->read_version( $id ) );
		$this->approved_call( $tool, $input );

		$this->reprice( $id, '21.00' );
		$this->backdate( $id );
		$result = $this->ability( $tool, $input );
		$this->assertConflict( $result );
		$this->assertSame( '21.00', $result->get_error_data()['current']['regular_price'] );
		$this->assertSame( '21.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
	}

	public function test_stock_and_status_calls_conflict_with_a_version_from_before_a_sale(): void {
		$id        = $this->woo_product();
		$variation = $this->woo_product( array( 'variation' => true ) );
		$this->approver( 'expected-stock' );
		$versions = array( $id => $this->read_version( $id ), $variation => $this->read_version( $variation ) );
		$this->sell( $id );
		$this->sell( $variation );
		$this->backdate( $id, $variation );
		$calls = array(
			array( 'update-woo-product-stock', array( 'product_id' => $id, 'stock_quantity' => 50 ) ),
			array( 'update-woo-product-variation', array( 'variation_id' => $variation, 'stock_quantity' => 50 ) ),
			array( 'update-woo-product-variation', array( 'variation_id' => $variation, 'stock_quantity' => 50, 'status' => 'private' ) ),
		);
		foreach ( $calls as list( $tool, $input ) ) {
			$target = $input['product_id'] ?? $input['variation_id'];
			$this->assertConflict( $this->ability( $tool, $input + array( 'expected' => $versions[ $target ] ) ), $tool );
			$fresh = $this->ability( $tool, $input + array( 'expected' => $this->read_version( $target ) ) );
			$this->assertSame( 'site_switchboard_approval_required', $fresh->get_error_code(), $tool . ' control: the current version is accepted' );
		}
	}

	/**
	 * @return array<string,array{0:string,1:string,2:array<string,mixed>,3:array<string,mixed>}>
	 */
	public function data_status_calls(): array {
		return array(
			'status tool'    => array( 'update-woo-product-status', 'product_id', array(), array( 'status' => 'draft' ) ),
			'product tool'   => array( 'update-woo-product', 'product_id', array(), array( 'status' => 'draft', 'regular_price' => '25.00' ) ),
			'variation tool' => array( 'update-woo-product-variation', 'variation_id', array( 'variation' => true ), array( 'status' => 'private' ) ),
		);
	}

	/**
	 * @dataProvider data_status_calls
	 */
	public function test_a_live_product_can_be_hidden_after_a_sale_with_the_expected_version( string $tool, string $key, array $props, array $change ): void {
		$id = $this->woo_product( $props );
		$this->approver( 'expected-hide' );
		$this->backdate( $id );
		$input    = array( $key => $id, 'expected' => $this->read_version( $id ) ) + $change;
		$approval = $this->approved_call( $tool, $input );
		$this->sell( $id );
		$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt );

		$this->assertIsArray( $this->ability( $tool, $input ) );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		$this->assertSame( $change['status'], wc_get_product( $id )->get_status( 'edit' ) );
		$this->assertSame( 8, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ) );
	}

	/**
	 * @dataProvider data_status_calls
	 */
	public function test_a_status_call_with_a_stale_version_conflicts( string $tool, string $key, array $props, array $change ): void {
		$id = $this->woo_product( $props );
		$this->approver( 'expected-stale' );
		$input = array( $key => $id, 'expected' => $this->read_version( $id ) ) + $change;
		$this->reprice( $id, '21.00' );
		$this->backdate( $id );
		$this->assertConflict( $this->ability( $tool, $input ), 'a live product whose price changed' );

		$parent = (int) wc_get_product( $id )->get_parent_id();
		foreach ( array_filter( array( $id, $parent ) ) as $hidden ) {
			$this->change( $id, 'status', 'publish' );
			$this->change( $hidden, 'status', $hidden === $parent ? 'draft' : 'private' );
			$input = array( $key => $id, 'expected' => $this->read_version( $id ), 'status' => 'publish' );
			$this->change( $id, 'stock_quantity', wp_rand( 100, 9999 ) );
			$this->backdate( $id );
			$this->assertConflict( $this->ability( $tool, $input ), 'one that cannot be bought, whose stock changed' );
		}
	}

	public function test_an_old_or_malformed_version_is_a_conflict(): void {
		$id = $this->woo_product();
		$this->approver( 'expected-format' );
		$now = $this->read_version( $id );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{16}\.[a-f0-9]{16}$/D', $now );
		list( $details, $stock ) = explode( '.', $now );
		$old = \RebelCode\SiteSwitchboard\Abilities\Write::hash( array( wc_get_product( $id )->get_date_modified( 'edit' )->getTimestamp(), \RebelCode\SiteSwitchboard\Packs\Bundled\WooCommerce::product_snapshot( $id ) ) );
		foreach ( array( $old, $details, $details . '.', $details . '.' . substr( $stock, 1 ), $details . '.' . strtoupper( 'z' . substr( $stock, 1 ) ), $now . "\n", $now . '.' . $stock, $details . $stock, '.' . $stock, '' ) as $bad ) {
			foreach ( array( 'regular_price' => '25.00', 'name' => 'Other' ) as $field => $value ) {
				$this->assertConflict( $this->ability( 'update-woo-product', array( 'product_id' => $id, $field => $value, 'expected' => $bad ) ), $field . ' ' . wp_json_encode( $bad ) );
			}
		}
		$this->assertSame( 'site_switchboard_approval_required', $this->ability( 'update-woo-product-price', array( 'product_id' => $id, 'regular_price' => '25.00', 'expected' => $now ) )->get_error_code(), 'control' );
	}

	/**
	 * Without the modified time, the version itself has to notice every field
	 * the product tools write or show.
	 */
	public function test_the_version_notices_every_product_field_without_the_modified_time(): void {
		$id    = $this->woo_product();
		$image = self::factory()->attachment->create();
		$other = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$tag   = self::factory()->term->create( array( 'taxonomy' => 'product_tag' ) );
		$sets  = array(
			'details' => array( 'name' => 'Desk lamp', 'description' => 'Long', 'short_description' => 'Short', 'sku' => 'L-' . wp_rand(), 'regular_price' => '21.00', 'sale_price' => '15.00', 'date_on_sale_from' => '2026-03-01', 'date_on_sale_to' => '2027-03-09', 'category_ids' => array( $other ), 'tag_ids' => array( $tag ), 'image_id' => $image, 'gallery_image_ids' => array( $image ), 'status' => 'private', 'slug' => 'desk-lamp-' . wp_rand(), 'weight' => '4', 'length' => '1', 'width' => '2', 'height' => '3', 'virtual' => true, 'downloadable' => true, 'attributes' => array( $this->colour( 'Red' ) ), 'tax_status' => 'none', 'tax_class' => 'reduced-rate', 'catalog_visibility' => 'hidden' ),
			'stock'   => array( 'stock_quantity' => 4, 'backorders' => 'notify', 'low_stock_amount' => 2, 'manage_stock' => false, 'stock_status' => 'onbackorder' ),
		);
		$parts = explode( '.', $this->read_version( $id ) );
		foreach ( $sets as $part => $props ) {
			foreach ( $props as $prop => $value ) {
				$product = wc_get_product( $id );
				$product->{'set_' . $prop}( $value );
				$product->save();
				$this->backdate( $id );
				$now   = explode( '.', $this->read_version( $id ) );
				$moved = 'details' === $part ? 0 : 1;
				$this->assertNotSame( $parts[ $moved ], $now[ $moved ], $prop . ' is noticed' );
				$this->assertSame( $parts[ 1 - $moved ], $now[ 1 - $moved ], $prop . ' stays in its part' );
				$parts = $now;
			}
		}
		wp_set_object_terms( $id, 'external', 'product_type' );
		$this->backdate( $id );
		$this->assertNotSame( $parts[0], explode( '.', $this->read_version( $id ) )[0], 'type is noticed' );

		$variation = $this->woo_product( array( 'variation' => true ) );
		$parent    = wc_get_product( $variation )->get_parent_id();
		$before    = $this->read_version( $parent );
		$this->sell( $variation );
		$this->assertSame( explode( '.', $before )[0], explode( '.', $this->read_version( $parent ) )[0], 'a variation sale leaves the parent' );
		$sibling = new \WC_Product_Variation();
		$sibling->set_parent_id( $parent );
		$sibling->save();
		$this->backdate( $parent );
		$this->assertNotSame( explode( '.', $before )[0], explode( '.', $this->read_version( $parent ) )[0], 'a new variation is noticed' );
	}

	public function test_an_approved_bulk_price_change_survives_a_sale(): void {
		$ids = array( $this->woo_product(), $this->woo_product( array( 'variation' => true ) ) );
		$this->approver( 'bulk-sale' );
		$this->backdate( ...$ids );
		$input          = array( 'product_ids' => $ids, 'mode' => 'increase_percent', 'value' => 10 );
		$input['token'] = $this->ability( 'bulk-update-prices', $input )['token'];
		$input['confirm'] = true;
		$approval       = $this->approved_call( 'bulk-update-prices', $input );
		foreach ( $ids as $id ) {
			$this->sell( $id );
			wc_update_product_stock( wc_get_product( $id ), 0 );
			$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt );
		}

		$done = $this->ability( 'bulk-update-prices', $input );
		$this->assertIsArray( $done );
		$this->assertSame( 2, $done['count'] );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		foreach ( $ids as $id ) {
			$this->assertSame( '22.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
			$this->assertSame( 0, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ) );
		}

		$this->sell_out_and_undo( $ids, (int) $done['batch_id'] );
	}

	/**
	 * @param array<int,int> $ids
	 */
	private function sell_out_and_undo( array $ids, int $batch ): void {
		foreach ( $ids as $id ) {
			wc_update_product_stock( wc_get_product( $id ), 7 );
		}
		$this->assertTrue( Journal::undo_change( $batch ), Journal::last_error() );
		foreach ( $ids as $id ) {
			$this->assertSame( '20.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
			$this->assertSame( 7, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ), 'undo leaves the stock' );
		}
	}

	/**
	 * @return array<string,array{0:callable}>
	 */
	public function data_changes_that_void_a_bulk_price_token(): array {
		$set = static function ( string $prop, $value ): callable {
			return static function ( int $id ) use ( $prop, $value ): void {
				$product = wc_get_product( $id );
				$product->{'set_' . $prop}( $value );
				$product->save();
			};
		};
		return array(
			'regular price' => array( $set( 'regular_price', '21.00' ) ),
			'sale price'    => array( $set( 'sale_price', '15.00' ) ),
			'sale start'    => array( $set( 'date_on_sale_from', '2027-03-01' ) ),
			'sale end'      => array( $set( 'date_on_sale_to', '2027-03-09' ) ),
			'status'        => array( $set( 'status', 'draft' ) ),
			'left the set'  => array( $set( 'category_ids', array() ) ),
			'joined set'    => array(
				static function ( int $id ): void {
					$late = new \WC_Product_Simple();
					$late->set_name( 'Late' );
					$late->set_regular_price( '5.00' );
					$late->set_category_ids( wc_get_product( $id )->get_category_ids() );
					$late->save();
				},
			),
		);
	}

	/**
	 * @dataProvider data_changes_that_void_a_bulk_price_token
	 */
	public function test_a_bulk_price_token_is_void_once_a_price_or_the_selection_changes( callable $change ): void {
		$term  = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$ids   = array( $this->woo_product( array( 'category_ids' => array( $term ) ) ), $this->woo_product( array( 'category_ids' => array( $term ) ) ) );
		$input = array( 'categories' => array( get_term( $term )->slug ), 'mode' => 'increase_percent', 'value' => 10 );
		$this->approver( 'bulk-void' );
		$this->backdate( ...$ids );
		$input['token']   = $this->ability( 'bulk-update-prices', $input )['token'];
		$input['confirm'] = true;
		$this->approved_call( 'bulk-update-prices', $input );

		$change( $ids[0] );
		$this->backdate( ...$ids );
		$result = $this->ability( 'bulk-update-prices', $input );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_preview_changed', $result->get_error_code() );
		$this->assertSame( '20.00', wc_get_product( $ids[1] )->get_regular_price( 'edit' ) );
	}

	/**
	 * @return array<string,array{0:bool,1:callable,2?:callable}> Whether it's a variation, the change, and what WooCommerce names variations.
	 */
	public function data_changes_that_make_it_another_item(): array {
		$rename  = static function ( int $id ): void {
			$product = wc_get_product( $id );
			$product->set_name( 'Chandelier' );
			$product->save();
		};
		$resize  = static function ( int $id ): void {
			$variation = wc_get_product( $id );
			$variation->set_attributes( array( 'size' => 'M' ) );
			$variation->save();
		};
		$parent  = static function ( int $id ) use ( $rename ): void {
			$rename( wc_get_product( $id )->get_parent_id() );
		};
		$no_size = static function ( $title, $product, $base ) {
			return $base;
		};
		$fixed   = static function () {
			return 'Small';
		};
		return array(
			'product renamed'                    => array( false, $rename ),
			'another size'                       => array( true, $resize ),
			'another size the name leaves out'   => array( true, $resize, $no_size ),
			'parent renamed'                     => array( true, $parent ),
			'parent renamed, variation name not' => array( true, $parent, $fixed ),
		);
	}

	/**
	 * @dataProvider data_changes_that_make_it_another_item
	 */
	public function test_an_approval_does_not_carry_over_to_an_item_that_became_another( bool $variation, callable $change, ?callable $title = null ): void {
		$this->approver( 'another-item' );
		if ( $title ) {
			add_filter( 'woocommerce_product_variation_title', $title, 10, 3 );
		}
		$own   = $variation ? array( 'update-woo-product-variation', 'variation_id' ) : array( 'update-woo-product', 'product_id' );
		$calls = array(
			array( 'update-woo-product-price', 'product_id', array( 'regular_price' => '25.00' ) ),
			array( 'update-woo-product-stock', 'product_id', array( 'stock_quantity' => 50 ) ),
			array( $own[0], $own[1], array( 'regular_price' => '25.00' ) ),
		);
		if ( $variation ) {
			$calls[] = array( $own[0], $own[1], array( 'stock_quantity' => 50 ) );
		}
		foreach ( $calls as list( $tool, $key, $fields ) ) {
			$label    = $tool . ' ' . key( $fields );
			$id       = $this->woo_product( array( 'variation' => $variation ) );
			$input    = array( $key => $id ) + $fields;
			$approval = $this->approved_call( $tool, $input );
			$change( $id );

			$held = $this->ability( $tool, $input );
			$this->assertWPError( $held, $label );
			$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $label );
			$this->assertNotSame( $approval, (int) $held->get_error_data()['approval_id'], $label );
			$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ), $label );
			$this->assertSame( '20.00', wc_get_product( $id )->get_regular_price( 'edit' ), $label );
			$this->assertSame( 10, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ), $label );

			if ( isset( $fields['regular_price'] ) ) {
				$sold  = $this->woo_product( array( 'variation' => $variation ) );
				$input = array( $key => $sold ) + $fields;
				$this->approved_call( $tool, $input );
				$this->sell( $sold );
				$this->assertIsArray( $this->ability( $tool, $input ), $label . ' control: a sale leaves it' );
				$this->assertSame( '25.00', wc_get_product( $sold )->get_regular_price( 'edit' ), $label );
			}
		}
	}

	/**
	 * @dataProvider data_changes_that_make_it_another_item
	 */
	public function test_a_bulk_token_is_void_once_an_item_became_another( bool $variation, callable $change, ?callable $title = null ): void {
		$this->approver( 'another-bulk-item' );
		if ( $title ) {
			add_filter( 'woocommerce_product_variation_title', $title, 10, 3 );
		}
		foreach ( array( 'bulk-update-prices' => array( 'value' => 25 ), 'bulk-update-stock' => array( 'quantity' => 50 ) ) as $tool => $fields ) {
			$ids              = array( $this->woo_product( array( 'variation' => $variation ) ), $this->woo_product() );
			$input            = array( 'product_ids' => $ids, 'mode' => 'set' ) + $fields;
			$input['token']   = $this->ability( $tool, $input )['token'];
			$input['confirm'] = true;
			$this->approved_call( $tool, $input );
			$change( $ids[0] );

			$result = $this->ability( $tool, $input );
			$this->assertWPError( $result, $tool );
			$this->assertSame( 'site_switchboard_preview_changed', $result->get_error_code(), $tool );
			foreach ( $ids as $id ) {
				$this->assertSame( '20.00', wc_get_product( $id )->get_regular_price( 'edit' ), $tool );
				$this->assertSame( 10, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ), $tool );
			}
		}
	}

	/**
	 * With three attributes WooCommerce leaves them out of the variation's name.
	 */
	public function test_an_approval_does_not_carry_over_to_a_variation_whose_term_was_renamed(): void {
		$this->approver( 'renamed-term' );
		register_taxonomy( 'pa_size', 'product' );
		$small  = self::factory()->term->create( array( 'taxonomy' => 'pa_size', 'name' => 'Small', 'slug' => 'small' ) );
		$large  = self::factory()->term->create( array( 'taxonomy' => 'pa_size', 'name' => 'Large', 'slug' => 'large' ) );
		$id     = $this->woo_product( array( 'variation' => true ) );
		$chosen = array( 'pa_size' => 'small', 'colour' => 'Red', 'cut' => 'Slim' );
		$all    = array();
		foreach ( $chosen as $name => $option ) {
			$all[ $name ] = new \WC_Product_Attribute();
			$all[ $name ]->set_name( $name );
			$all[ $name ]->set_options( array( $option ) );
			$all[ $name ]->set_variation( true );
		}
		$this->change( wc_get_product( $id )->get_parent_id(), 'attributes', $all );
		$this->change( $id, 'attributes', $chosen );
		$this->assertSame( $chosen, wc_get_product( $id )->get_attributes( 'edit' ) );
		$this->assertSame( 'Shirt', wc_get_product( $id )->get_name( 'edit' ) );

		$price    = array( 'product_id' => $id, 'regular_price' => '25.00' );
		$stock    = array( 'product_id' => $id, 'stock_quantity' => 50 );
		$bulk     = array( 'product_ids' => array( $id ), 'mode' => 'set', 'value' => 25 );
		$bulk     = $bulk + array( 'token' => $this->ability( 'bulk-update-prices', $bulk )['token'], 'confirm' => true );
		$approval = $this->approved_call( 'update-woo-product-price', $price );
		$this->approved_call( 'update-woo-product-stock', $stock );
		$this->approved_call( 'bulk-update-prices', $bulk );
		wp_update_term( $small, 'pa_size', array( 'name' => 'XL' ) );
		$this->assertSame( 'small', get_term( $small )->slug );

		foreach ( array( 'update-woo-product-price' => $price, 'update-woo-product-stock' => $stock ) as $tool => $input ) {
			$held = $this->ability( $tool, $input );
			$this->assertWPError( $held, $tool );
			$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code(), $tool );
		}
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );
		$voided = $this->ability( 'bulk-update-prices', $bulk );
		$this->assertWPError( $voided );
		$this->assertSame( 'site_switchboard_preview_changed', $voided->get_error_code() );
		$this->assertSame( '20.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
		$this->assertSame( 10, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ) );

		$price['regular_price'] = '26.00';
		$this->approved_call( 'update-woo-product-price', $price );
		wp_update_term( $large, 'pa_size', array( 'name' => 'XXL' ) );
		$this->assertIsArray( $this->ability( 'update-woo-product-price', $price ), 'control: another size renamed leaves it' );
		$this->assertSame( '26.00', wc_get_product( $id )->get_regular_price( 'edit' ) );
		unregister_taxonomy( 'pa_size' );
	}

	public function test_a_sale_that_changes_which_products_match_voids_a_bulk_price_token(): void {
		$term  = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$ids   = array( $this->woo_product( array( 'category_ids' => array( $term ) ) ), $this->woo_product( array( 'category_ids' => array( $term ) ) ) );
		$input = array( 'categories' => array( get_term( $term )->slug ), 'mode' => 'increase_percent', 'value' => 10 );
		$this->approver( 'bulk-match' );
		add_filter(
			'woocommerce_product_object_query_args',
			static function ( $args ) {
				$args['stock_status'] = 'instock';
				return $args;
			}
		);
		$preview = $this->ability( 'bulk-update-prices', $input );
		$this->assertSame( 2, $preview['count'] );
		$input += array( 'token' => $preview['token'], 'confirm' => true );
		$this->approved_call( 'bulk-update-prices', $input );
		wc_update_product_stock( wc_get_product( $ids[0] ), 0 );
		$this->assertSame( 'site_switchboard_preview_changed', $this->ability( 'bulk-update-prices', $input )->get_error_code() );
	}

	public function test_undoing_a_price_change_leaves_the_stock_sold_since(): void {
		foreach ( $this->data_price_calls() as $label => list( $tool, $key, $props ) ) {
			$id = $this->woo_product( $props );
			$this->approver( 'undo-' . $key . wp_rand() );
			$input = array( $key => $id, 'regular_price' => '25.00' );
			$this->approved_call( $tool, $input );
			$change = (int) $this->ability( $tool, $input )['change_id'];
			$this->sell( $id );

			$this->reprice( $id, '26.00' );
			$this->assertFalse( Journal::undo_change( $change ), $label );
			$this->assertSame( Journal::ERROR_CHANGED_SINCE, Journal::last_error(), $label );
			$this->reprice( $id, '25.00' );

			$this->assertTrue( Journal::undo_change( $change ), $label . ' ' . Journal::last_error() );
			$this->assertSame( '20.00', wc_get_product( $id )->get_regular_price( 'edit' ), $label );
			$this->assertSame( 8, (int) wc_get_product( $id )->get_stock_quantity( 'edit' ), $label );
		}
	}

	public function test_other_plugins_can_bind_their_approvals_to_state(): void {
		$this->profile();
		Context::set( new Context( 'filter', 'app-password', $this->admin_id, 'cred' ) );
		$version = 'v1';
		add_filter(
			'site_switchboard_approval_state_version',
			static function ( $current, $ability ) use ( &$version ) {
				return 'other/edit-thing' === $ability ? $version : $current;
			},
			10,
			2
		);
		$approval = $this->approve( $this->asks( 'other/edit-thing', array( 'id' => 1 ), true ) );
		$version  = 'v2';
		$this->assertNotNull( $this->asks( 'other/edit-thing', array( 'id' => 1 ), true ) );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );
	}

	/**
	 * @return array<string,array{0:string}> The filter that fails while the state is read.
	 */
	public function data_state_that_cannot_be_read(): array {
		return array(
			'reading the post fails'       => array( 'site_switchboard_journal_post_meta_snapshot' ),
			'the filter for other plugins' => array( 'site_switchboard_approval_state_version' ),
		);
	}

	/**
	 * @dataProvider data_state_that_cannot_be_read
	 */
	public function test_a_call_whose_state_cannot_be_read_is_neither_held_nor_run( string $filter ): void {
		$this->profile();
		Context::set( new Context( 'unreadable', 'app-password', $this->admin_id, 'cred' ) );
		$id     = self::factory()->post->create( array( 'post_title' => 'As shown' ) );
		$input  = array( 'post_id' => $id, 'title' => 'Changed' );
		$broken = true;
		add_filter(
			$filter,
			static function ( $value ) use ( &$broken ) {
				if ( $broken ) {
					throw new \Error( 'A plugin broke.' );
				}
				return $value;
			}
		);

		$refused = $this->ability( 'update-post', $input );
		$this->assertWPError( $refused );
		$this->assertSame( 'site_switchboard_forbidden', $refused->get_error_code() );
		$this->assertStringContainsString( 'nothing was changed', $refused->get_error_message() );
		$this->assertSame( 0, $this->count_rows( 'approvals' ), 'nobody is asked to approve it' );

		$broken   = false;
		$approval = $this->approved_call( 'update-post', $input );
		$broken   = true;
		$this->assertSame( 'site_switchboard_forbidden', $this->ability( 'update-post', $input )->get_error_code() );
		$this->assertSame( 'As shown', get_post( $id )->post_title );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );
		$this->assertSame( 1, $this->count_rows( 'approvals' ) );

		$broken = false;
		$this->assertIsArray( $this->ability( 'update-post', $input ), 'control: it runs once the state can be read' );
		$this->assertSame( 'Changed', get_post( $id )->post_title );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
	}

	private function woo_order( string $total = '50' ): \WC_Order {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Fee();
		$item->set_name( 'Service' );
		$item->set_total( $total );
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->set_status( 'processing' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	public function test_a_refund_approval_lapses_when_the_order_is_refunded_in_between(): void {
		$order = $this->woo_order();
		$id    = $order->get_id();
		$this->profile( 'ask' );
		Context::set( new Context( 'refund-drift', 'app-password', $this->admin_id, 'cred' ) );
		$input = array( 'order_id' => $id, 'amount' => '20.00' );

		$held = $this->ability( 'create-woo-refund', $input );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$approval = (int) $held->get_error_data()['approval_id'];
		$this->assertTrue( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id ) );

		wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => '25.00',
				'reason'   => 'Refunded by hand in the meantime',
			)
		);

		$again = $this->ability( 'create-woo-refund', $input );
		$this->assertWPError( $again );
		$this->assertSame( 'site_switchboard_approval_required', $again->get_error_code() );
		$this->assertCount( 1, wc_get_order( $id )->get_refunds(), 'only the manual refund exists' );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );

		$this->assertTrue( Guard::decide( (int) $again->get_error_data()['approval_id'], Guard::STATUS_APPROVED, $this->admin_id ) );
		$this->assertIsArray( $this->ability( 'create-woo-refund', $input ), 'control: approved for the order as it is now, it runs' );
		$this->assertCount( 2, wc_get_order( $id )->get_refunds() );
	}

	public function test_woo_writes_carry_a_state_version(): void {
		$order = $this->woo_order();
		$id    = $order->get_id();
		$state = StateVersion::of( 'site-switchboard/update-woo-order-status', array( 'order_id' => $id ) );
		$this->assertNotSame( '', $state );
		$order->set_status( 'on-hold' );
		$order->save();
		$this->assertNotSame( $state, StateVersion::of( 'site-switchboard/update-woo-order-status', array( 'order_id' => $id ) ) );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '20.00' );
		$product->save();
		$pid = $product->get_id();
		foreach ( array( 'update-woo-product', 'update-woo-product-price', 'update-woo-product-stock', 'update-woo-product-status' ) as $name ) {
			$this->assertNotSame( '', StateVersion::of( 'site-switchboard/' . $name, array( 'product_id' => $pid ) ), $name );
		}
		$price  = array(
			'product_id'    => $pid,
			'regular_price' => '30.00',
		);
		$before = StateVersion::of( 'site-switchboard/update-woo-product', $price );
		$product->set_regular_price( '25.00' );
		$product->save();
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-woo-product', $price ) );

		$coupon = new \WC_Coupon();
		$coupon->set_code( 'bind-' . wp_rand() );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '5' );
		$coupon->save();
		$before = StateVersion::of( 'site-switchboard/update-woo-coupon', array( 'coupon_id' => $coupon->get_id() ) );
		$this->assertNotSame( '', $before );
		$coupon->set_amount( '50' );
		$coupon->save();
		$this->assertNotSame( $before, StateVersion::of( 'site-switchboard/update-woo-coupon', array( 'coupon_id' => $coupon->get_id() ) ) );
	}

	private function woo_coupon(): int {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'bind-' . wp_rand() );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '5' );
		$coupon->set_status( 'publish' );
		$coupon->save();
		return $coupon->get_id();
	}

	/**
	 * @return array<string,array{0:string,1:mixed}>
	 */
	public function data_coupon_changes(): array {
		return array(
			'code'                => array( 'code', 'other-code' ),
			'type'                => array( 'discount_type', 'fixed_cart' ),
			'amount'              => array( 'amount', '50' ),
			'status'              => array( 'status', 'draft' ),
			'expiry'              => array( 'date_expires', '2031-05-01' ),
			'usage limit'         => array( 'usage_limit', 10 ),
			'usage limit, user'   => array( 'usage_limit_per_user', 1 ),
			'usage limit, items'  => array( 'limit_usage_to_x_items', 2 ),
			'minimum spend'       => array( 'minimum_amount', '40' ),
			'maximum spend'       => array( 'maximum_amount', '90' ),
			'free shipping'       => array( 'free_shipping', true ),
			'individual use'      => array( 'individual_use', true ),
			'exclude sale items'  => array( 'exclude_sale_items', true ),
			'products'            => array( 'product_ids', array( 11 ) ),
			'excluded products'   => array( 'excluded_product_ids', array( 12 ) ),
			'categories'          => array( 'product_categories', array( 13 ) ),
			'excluded categories' => array( 'excluded_product_categories', array( 14 ) ),
			'emails'              => array( 'email_restrictions', array( 'pat@example.com' ) ),
		);
	}

	/**
	 * @dataProvider data_coupon_changes
	 * @param mixed $value
	 */
	public function test_a_coupon_approval_expires_when_what_shoppers_get_changes( string $prop, $value ): void {
		$id = $this->woo_coupon();
		$this->approver( 'coupon-change' );
		$this->backdate( $id );
		$input    = array( 'coupon_id' => $id, 'amount' => '20', 'status' => 'publish' );
		$approval = $this->approved_call( 'update-woo-coupon', $input );

		$coupon = new \WC_Coupon( $id );
		$coupon->{'set_' . $prop}( $value );
		$coupon->save();
		if ( 'status' === $prop ) {
			wp_update_post( array( 'ID' => $id, 'post_status' => $value ) ); // WooCommerce 9.0 ignores the status it is given.
		}
		$this->backdate( $id );

		$again = $this->ability( 'update-woo-coupon', $input );
		$this->assertWPError( $again );
		$this->assertSame( 'site_switchboard_approval_required', $again->get_error_code() );
		$this->assertSame( Guard::STATUS_EXPIRED, $this->status( $approval ) );
	}

	public function test_a_coupon_approval_covers_the_post_status_even_if_woocommerce_leaves_it_out(): void {
		$id     = $this->woo_coupon();
		$input  = array( 'coupon_id' => $id, 'amount' => '20' );
		$before = $this->state_now( 'update-woo-coupon', $input, $id );
		$this->assertSame( $before, $this->state_now( 'update-woo-coupon', $input, $id ), 'control' );
		add_filter( 'get_post_status', static fn( $status, $post ) => $post->ID === $id ? 'draft' : $status, 10, 2 );
		$this->assertSame( 'publish', ( new \WC_Coupon( $id ) )->get_status( 'edit' ) );
		$this->assertNotSame( $before, $this->state_now( 'update-woo-coupon', $input, $id ) );
	}

	public function test_the_coupon_changes_above_include_every_field_the_coupon_tools_write(): void {
		$tested = array_column( $this->data_coupon_changes(), 0 );
		foreach ( array( 'create-woo-coupon', 'update-woo-coupon' ) as $tool ) {
			$fields = array_diff( array_keys( wp_get_ability( 'site-switchboard/' . $tool )->get_input_schema()['properties'] ), array( 'coupon_id', 'confirm_replace', 'expected' ) );
			$this->assertGreaterThanOrEqual( 11, count( $fields ), $tool );
			foreach ( $fields as $field ) {
				$this->assertContains( 'expires' === $field ? 'date_expires' : $field, $tested, $tool );
			}
		}
	}

	public function test_a_coupon_being_used_leaves_its_approval_in_force(): void {
		$id      = $this->woo_coupon();
		$product = $this->woo_product();
		$this->approver( 'coupon-used' );
		$this->backdate( $id );
		$input    = array( 'coupon_id' => $id, 'amount' => '20' );
		$approval = $this->approved_call( 'update-woo-coupon', $input );

		$order = wc_create_order();
		$order->set_billing_email( 'shopper@example.com' );
		$order->add_product( wc_get_product( $product ), 1 );
		$this->assertTrue( $order->apply_coupon( ( new \WC_Coupon( $id ) )->get_code() ) );
		$order->update_status( 'processing' );
		wp_update_post( array( 'ID' => $id ) );
		wp_cache_flush();
		$used = new \WC_Coupon( $id );
		$this->assertSame( 1, $used->get_usage_count( 'edit' ) );
		$this->assertCount( 1, $used->get_used_by( 'edit' ) );
		$this->assertNotSame( self::BACKDATED, get_post( $id )->post_modified_gmt );

		$this->assertIsArray( $this->ability( 'update-woo-coupon', $input ) );
		$this->assertSame( Guard::STATUS_EXECUTED, $this->status( $approval ) );
		$this->assertSame( '20', ( new \WC_Coupon( $id ) )->get_amount( 'edit' ) );
	}

	public function test_a_media_upload_approval_is_bound_to_the_file_bytes(): void {
		$this->profile();
		Context::set( new Context( 'upload', 'app-password', $this->admin_id, 'cred' ) );
		$input = array( 'filename' => 'dot.png', 'data' => self::PNG );
		$held  = $this->ability( 'upload-media', $input );
		$this->assertSame( 'site_switchboard_approval_required', $held->get_error_code() );
		$approval = (int) $held->get_error_data()['approval_id'];
		$this->assertTrue( Guard::decide( $approval, Guard::STATUS_APPROVED, $this->admin_id ) );
		$this->assertArrayHasKey( 'data_sha256', json_decode( (string) Guard::get_approval( $approval )['input'], true ) );

		$swapped = $this->ability( 'upload-media', array( 'filename' => 'dot.png', 'data' => base64_encode( 'GIF89a different bytes' ) ) );
		$this->assertWPError( $swapped );
		$this->assertSame( 'site_switchboard_approval_required', $swapped->get_error_code(), 'other bytes under the same name need their own approval' );
		$this->assertSame( Guard::STATUS_APPROVED, $this->status( $approval ) );
	}

	/* Write limits --------------------------------------------------------- */

	/**
	 * Two requests in flight at once: the second is checked while the first
	 * has passed its check but not yet recorded its change.
	 */
	private function in_flight( string $session_a, string $session_b ): ?GuardException {
		Context::set( new Context( $session_a, 'app-password', $this->admin_id ) );
		Guard::check( 'site-switchboard/update-post', array( 'n' => 1 ), false );
		Context::set( new Context( $session_b, 'app-password', $this->admin_id ) );
		try {
			Guard::check( 'site-switchboard/update-post', array( 'n' => 2 ), false );
		} catch ( GuardException $e ) {
			return $e;
		}
		return null;
	}

	public function test_two_calls_in_flight_cannot_both_take_the_last_write_of_a_session(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		$second = $this->in_flight( 'race', 'race' );
		$this->assertNotNull( $second, 'the second call is refused while the first holds the last write' );
		$this->assertSame( GuardException::RATE_LIMITED, $second->reason() );
	}

	public function test_two_calls_in_flight_cannot_both_take_the_last_write_of_the_hour(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		$second = $this->in_flight( 'hour-a', 'hour-b' );
		$this->assertNotNull( $second );
		$this->assertSame( GuardException::RATE_LIMITED, $second->reason() );
	}

	public function test_a_call_that_ends_without_recording_a_change_gives_its_write_back(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		Context::set( new Context( 'no-op', 'app-password', $this->admin_id ) );
		Guard::check( 'site-switchboard/update-post', array( 'n' => 1 ), false );
		Guard::end_call();
		$this->assertNull( $this->asks( 'site-switchboard/update-post', array( 'n' => 2 ), false ) );
		Journal::record( 'site-switchboard/update-post', 'option', 'site_switchboard_binding_test', null, array( 'exists' => true ) );
		Guard::end_call();
		$third = $this->asks( 'site-switchboard/update-post', array( 'n' => 3 ), false );
		$this->assertNotNull( $third, 'a call that recorded its change keeps the write' );
		$this->assertSame( GuardException::RATE_LIMITED, $third->reason() );
	}

	public function test_a_call_that_fails_without_writing_gives_its_write_back(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		Context::set( new Context( 'release', 'app-password', $this->admin_id ) );
		$failing = ExecutionGate::watch_failures(
			array(
				'execute_callback' => static function () {
					Guard::check( 'site-switchboard/update-post', array( 'n' => 1 ), false );
					return new \WP_Error( 'site_switchboard_nope', 'Nothing changed.' );
				},
			),
			'site-switchboard/update-post'
		);
		$this->assertWPError( ( $failing['execute_callback'] )( array() ) );
		$this->assertNull( $this->asks( 'site-switchboard/update-post', array( 'n' => 2 ), false ), 'the allowance came back' );
	}

	public function test_a_call_that_wrote_before_failing_keeps_its_write_used(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		Context::set( new Context( 'partial', 'app-password', $this->admin_id ) );
		$partial = ExecutionGate::watch_failures(
			array(
				'execute_callback' => static function () {
					Guard::check( 'site-switchboard/update-post', array( 'n' => 1 ), false );
					Journal::record( 'site-switchboard/update-post', 'option', 'site_switchboard_binding_test', null, array( 'exists' => true ) );
					throw new \RuntimeException( 'Failed halfway.' );
				},
			),
			'site-switchboard/update-post'
		);
		try {
			( $partial['execute_callback'] )( array() );
			$this->fail( 'Expected the exception to pass through.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Failed halfway.', $e->getMessage() );
		}
		$next = $this->asks( 'site-switchboard/update-post', array( 'n' => 2 ), false );
		$this->assertNotNull( $next );
		$this->assertSame( GuardException::RATE_LIMITED, $next->reason() );
	}

	public function test_a_held_call_does_not_use_up_the_allowance(): void {
		Settings::update( array( 'writes_per_session' => 1 ) );
		$this->profile();
		Context::set( new Context( 'held', 'app-password', $this->admin_id, 'cred' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$e = $this->asks( 'site-switchboard/update-post', array( 'n' => $i ), false );
			$this->assertSame( GuardException::APPROVAL_REQUIRED, $e->reason(), 'waiting for approval, not out of writes' );
		}
	}

	public function test_the_per_minute_limit_is_counted_in_one_guarded_row(): void {
		$this->hold_clock();
		Settings::update( array( 'calls_per_minute' => 2 ) );
		Guard::count_call( 'site-switchboard/get-site-info' );
		Guard::end_call();
		Guard::count_call( 'site-switchboard/get-site-info' );
		Guard::end_call();
		$this->assertSame( 1, $this->count_rows( 'counters', "bucket LIKE 'm:%'" ) );
		try {
			Guard::count_call( 'site-switchboard/get-site-info' );
			$this->fail( 'The third call in the minute must be refused.' );
		} catch ( GuardException $e ) {
			$this->assertSame( GuardException::RATE_LIMITED, $e->reason() );
		}
	}

	/* Unattended runs -------------------------------------------------------- */

	public function test_a_run_limited_to_tools_that_filter_to_nothing_does_not_start(): void {
		$profile = $this->profile( 'trusted-session' );
		$result  = Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array( '', '<b></b>' ), $this->admin_id );
		$this->assertWPError( $result );
		$this->assertSame( 'site_switchboard_run_abilities', $result->get_error_code() );
		$this->assertSame( array(), Grants::active_runs( $profile['id'] ) );
		$this->assertIsInt( Grants::start_run( $profile['id'], HOUR_IN_SECONDS, array(), $this->admin_id ), 'control: an empty list on purpose covers everything' );
	}

	public function test_the_run_form_refuses_a_tool_list_of_blanks(): void {
		$profile               = $this->profile( 'trusted-session' );
		$_POST                 = array(
			'profile_id' => (string) $profile['id'],
			'hours'      => '1',
			'coverage'   => 'list',
			'abilities'  => array( '' ),
			'_wpnonce'   => wp_create_nonce( Actions::START_RUN ),
		);
		$_REQUEST['_wpnonce'] = $_POST['_wpnonce'];
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( (string) $location );
			}
		);
		$location = '';
		try {
			Actions::handle_start_run();
		} catch ( \RuntimeException $e ) {
			$location = $e->getMessage();
		}
		$this->assertStringContainsString( 'run_no_abilities', $location );
		$this->assertSame( array(), Grants::active_runs( $profile['id'] ) );
	}

	/* Upgrade ---------------------------------------------------------------- */

	public function test_stored_requests_get_their_input_hash_on_upgrade(): void {
		global $wpdb;
		$input = '{"search":"\\\\d{4}"}';
		$wpdb->insert(
			Schema::table( 'approvals' ),
			array(
				'ability'    => 'site-switchboard/create-woo-refund',
				'input'      => $input,
				'status'     => Guard::STATUS_APPROVED,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id = (int) $wpdb->insert_id;
		$this->assertGreaterThanOrEqual( 1, Guard::backfill_input_hashes() );
		$this->assertSame( hash( 'sha256', $input ), Guard::get_approval( $id )['input_hash'] );
		$this->assertSame( 0, $this->count_rows( 'approvals', "input_hash = ''" ) );
	}
}
