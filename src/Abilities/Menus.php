<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;
use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Menus {

	/** Term meta holding when create-menu made a menu. */
	private const CREATED_META = '_site_switchboard_created';

	public static function register(): void {
		$item = array(
			'title'       => array( 'type' => 'string' ),
			'url'         => array(
				'type'        => 'string',
				'description' => __( 'For a custom link. Leave out when linking to a post or term.', 'site-switchboard' ),
			),
			'parent'      => array(
				'type'        => 'integer',
				'description' => __( 'Menu item ID of the parent, 0 for top level.', 'site-switchboard' ),
			),
			'position'    => array( 'type' => 'integer' ),
			'target'      => array(
				'type' => 'string',
				'enum' => array( '', '_blank' ),
			),
			'description' => array( 'type' => 'string' ),
		);

		Support::register(
			'list-menus',
			array(
				'label'       => __( 'List menus', 'site-switchboard' ),
				'description' => __( 'List navigation menus with their items (id, title, url, parent, order, type, object, object_id).', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'menu_id' => array(
						'type'        => 'integer',
						'description' => __( 'Only this menu.', 'site-switchboard' ),
					),
					'fields'  => Support::list_props()['fields'],
				),
				'exec'        => array( __CLASS__, 'list_menus' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'add-menu-item',
			array(
				'label'       => __( 'Add menu item', 'site-switchboard' ),
				'description' => __( 'Add a link to a navigation menu: a custom URL, or a post, page or term via object and object_id.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge(
					array(
						'menu_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'object'    => array(
							'type'        => 'string',
							'description' => __( 'Post type or taxonomy slug when linking to content.', 'site-switchboard' ),
						),
						'object_id' => array( 'type' => 'integer' ),
					),
					$item
				),
				'required'    => array( 'menu_id' ),
				'exec'        => array( __CLASS__, 'add_item' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
			)
		);

		Support::register(
			'update-menu-item',
			array(
				'label'       => __( 'Update menu item', 'site-switchboard' ),
				'description' => __( 'Change the title, link, parent, position or target of a menu item; fields you leave out stay as they are. Pass expected (the version from list-menus with fields including version) to refuse the change if the item was edited since you read it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array_merge(
					array(
						'menu_item_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					$item
				),
				'required'    => array( 'menu_item_id' ),
				'exec'        => array( __CLASS__, 'update_item' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'idempotent'  => true,
				'versioned'   => true,
			)
		);

		Support::register(
			'delete-menu-item',
			array(
				'label'       => __( 'Delete menu item', 'site-switchboard' ),
				'description' => __( 'Remove an item from a navigation menu. Pass expected (the version from list-menus with fields including version) to refuse the removal if the item changed since you read it. The site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'menu_item_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'    => array( 'menu_item_id' ),
				'exec'        => array( __CLASS__, 'delete_item' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'destructive' => true,
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		return current_user_can( 'edit_theme_options' );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function item_row( $item, ?array $fields ): array {
		$all = array(
			'id'        => (int) $item->ID,
			'title'     => $item->title,
			'url'       => $item->url,
			'parent'    => (int) $item->menu_item_parent,
			'order'     => (int) $item->menu_order,
			'type'      => $item->type,
			'object'    => $item->object,
			'object_id' => (int) $item->object_id,
		);
		if ( $fields && in_array( 'version', $fields, true ) ) {
			$all['version'] = Write::post_version( (int) $item->ID );
		}
		return $fields ? array_intersect_key( $all, array_flip( $fields ) ) : $all;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_menus( $input = null ): array {
		$input = Support::arr( $input );
		$menus = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( ! empty( $input['menu_id'] ) && (int) $input['menu_id'] !== $menu->term_id ) {
				continue;
			}
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'any' ) ) as $item ) {
				$items[] = self::item_row( $item, Support::fields( $input ) );
			}
			$menus[] = array(
				'id'    => $menu->term_id,
				'name'  => $menu->name,
				'slug'  => $menu->slug,
				'items' => $items,
			);
		}
		return array(
			'items'     => $menus,
			'total'     => count( $menus ),
			'locations' => self::locations(),
		);
	}

	/**
	 * The theme's menu locations and what each one shows.
	 *
	 * @return array<int,array{location:string,label:string,menu_id:int,version:string}>
	 */
	private static function locations(): array {
		$out = array();
		foreach ( get_registered_nav_menus() as $location => $label ) {
			$out[] = array(
				'location' => (string) $location,
				'label'    => (string) $label,
				'menu_id'  => self::menu_at( (string) $location ),
				'version'  => self::location_version( (string) $location ),
			);
		}
		return $out;
	}

	private static function menu_at( string $location ): int {
		$locations = get_nav_menu_locations();
		return (int) ( $locations[ $location ] ?? 0 );
	}

	private static function location_version( string $location ): string {
		return Write::hash( array( get_stylesheet(), $location, self::menu_at( $location ) ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		return array(
			'api_version' => 1,
			'label'       => __( 'Menu setup', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'tags'        => array( 'menus' ),
			'restore'     => array(
				'nav_menu'      => array(
					'restore'  => array( __CLASS__, 'restore_menu' ),
					'snapshot' => array( __CLASS__, 'current_menu' ),
				),
				'menu_location' => array(
					'restore'  => array( __CLASS__, 'restore_location' ),
					'snapshot' => array( __CLASS__, 'current_location' ),
				),
			),
			'abilities'   => array(
				'create-menu'       => array(
					'label'        => __( 'Create menu', 'site-switchboard' ),
					'description'  => __( 'Create an empty navigation menu. Fill it with add-menu-item and show it with set-menu-location.', 'site-switchboard' ),
					'input'        => array( 'name' => array( 'type' => 'string' ) ),
					'required'     => array( 'name' ),
					'execute'      => array( __CLASS__, 'create_menu' ),
					'self_guarded' => true,
					'permission'   => array( __CLASS__, 'can_edit' ),
					'risk'         => 'write',
					'object_type'  => 'nav_menu',
				),
				'set-menu-location' => array(
					'label'          => __( 'Set menu location', 'site-switchboard' ),
					'description'    => __( 'Choose which menu a theme location shows, or pass menu_id 0 to leave it empty. list-menus returns the locations and their versions. It changes what visitors see, so it always waits for the site owner\'s approval.', 'site-switchboard' ),
					'input'          => array(
						'location' => array( 'type' => 'string' ),
						'menu_id'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
					'required'       => array( 'location', 'menu_id' ),
					'write'          => array( __CLASS__, 'plan_location' ),
					'preview'        => array( __CLASS__, 'preview_location' ),
					'state_version'  => array( __CLASS__, 'location_state' ),
					'permission'     => array( __CLASS__, 'can_edit' ),
					'risk'           => 'destructive',
					'always_approve' => true,
					'object_type'    => 'menu_location',
					'versioned'      => true,
					'idempotent'     => true,
				),
			),
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function menu_snapshot( int $menu_id ): ?array {
		$menu = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
		if ( ! $menu ) {
			return null;
		}
		$items = get_objects_in_term( $menu_id, 'nav_menu' );
		$items = is_wp_error( $items ) ? array() : array_map( 'intval', $items );
		sort( $items );
		$locations = array_keys( array_map( 'intval', get_nav_menu_locations() ), $menu_id, true );
		sort( $locations );
		return array(
			'name'        => $menu->name,
			'slug'        => $menu->slug,
			'description' => $menu->description,
			'items'       => $items,
			'locations'   => $locations,
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function current_menu( string $object_id ): ?array {
		return self::menu_snapshot( (int) $object_id );
	}

	/**
	 * A menu this plugin created is removed again. An existing menu is never deleted.
	 *
	 * @param mixed $before
	 */
	public static function restore_menu( string $object_id, $before ): bool {
		if ( null !== $before ) {
			return false;
		}
		return ! wp_get_nav_menu_object( (int) $object_id ) || true === wp_delete_nav_menu( (int) $object_id );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_menu( $input = null ) {
		$input = Support::arr( $input );
		$name  = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
		if ( '' === $name ) {
			return Support::error( 'bad_value', __( 'A menu needs a name.', 'site-switchboard' ) );
		}
		if ( wp_get_nav_menu_object( $name ) ) {
			return Support::error( 'menu_exists', __( 'A menu with that name already exists, so nothing was changed.', 'site-switchboard' ), 409 );
		}
		$denied = Write::guard( Registry::PREFIX . 'create-menu', $input, false );
		if ( $denied ) {
			return $denied;
		}
		$made = Write::create(
			Registry::PREFIX . 'create-menu',
			'nav_menu',
			'nav_menu',
			static function ( int $id ): ?array {
				return self::menu_snapshot( $id );
			},
			static function () use ( $name ) {
				$id = wp_create_nav_menu( wp_slash( $name ) );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				add_term_meta( (int) $id, self::CREATED_META, time(), true );
				return (int) $id;
			}
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		return array(
			'id'        => $made['id'],
			'name'      => $name,
			'change_id' => $made['change_id'],
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function location_snapshot( string $location ): array {
		$locations = get_nav_menu_locations();
		return array(
			'set'     => isset( $locations[ $location ] ),
			'menu_id' => (int) ( $locations[ $location ] ?? 0 ),
		);
	}

	/**
	 * Journal object IDs are "stylesheet|location".
	 *
	 * @return array<string,mixed>
	 */
	public static function current_location( string $object_id ): array {
		$parts = explode( '|', $object_id, 2 );
		return get_stylesheet() === $parts[0] ? self::location_snapshot( $parts[1] ?? '' ) : array( 'theme' => get_stylesheet() );
	}

	/**
	 * The name of the menu a location snapshot shows.
	 *
	 * @param mixed $state
	 */
	public static function shown_menu( $state ): string {
		$menu_id = is_array( $state ) ? (int) ( $state['menu_id'] ?? 0 ) : 0;
		if ( 0 === $menu_id ) {
			return __( '(no menu)', 'site-switchboard' );
		}
		$menu = wp_get_nav_menu_object( $menu_id );
		/* translators: %d: menu ID */
		return $menu ? $menu->name : sprintf( __( '(menu %d, which no longer exists)', 'site-switchboard' ), $menu_id );
	}

	public static function location_label( string $object_id ): string {
		$parts    = explode( '|', $object_id, 2 );
		$location = $parts[1] ?? $object_id;
		$labels   = get_stylesheet() === $parts[0] ? get_registered_nav_menus() : array();
		return (string) ( $labels[ $location ] ?? $location );
	}

	/**
	 * @param array<string,mixed> $state set and menu_id.
	 */
	private static function assign( string $location, array $state ): void {
		$locations = get_nav_menu_locations();
		if ( empty( $state['set'] ) ) {
			unset( $locations[ $location ] );
		} else {
			$locations[ $location ] = (int) $state['menu_id'];
		}
		set_theme_mod( 'nav_menu_locations', $locations );
	}

	/**
	 * @param mixed $before
	 */
	public static function restore_location( string $object_id, $before ): bool {
		$parts = explode( '|', $object_id, 2 );
		if ( get_stylesheet() !== $parts[0] || ! is_array( $before ) ) {
			return false;
		}
		if ( ! empty( $before['menu_id'] ) && ! wp_get_nav_menu_object( (int) $before['menu_id'] ) ) {
			return false;
		}
		self::assign( $parts[1] ?? '', $before );
		return true;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{location:string,label:string,menu_id:int,menu:string,old:string}|\WP_Error
	 */
	private static function resolve_location( array $input ) {
		$location = (string) ( $input['location'] ?? '' );
		$labels   = get_registered_nav_menus();
		if ( ! isset( $labels[ $location ] ) ) {
			return Support::error( 'unknown_location', __( 'The theme has no menu location with that name.', 'site-switchboard' ), 404 );
		}
		$menu_id = (int) ( $input['menu_id'] ?? 0 );
		$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : null;
		if ( $menu_id > 0 && ! $menu ) {
			return Support::not_found( 'menu' );
		}
		$current = self::menu_at( $location );
		if ( $current === $menu_id ) {
			return Support::error( 'nothing_to_change', __( 'That location already is like that, so nothing was changed.', 'site-switchboard' ) );
		}
		$old = $current ? wp_get_nav_menu_object( $current ) : null;
		return array(
			'location' => $location,
			'label'    => (string) $labels[ $location ],
			'menu_id'  => $menu_id,
			'menu'     => $menu ? $menu->name : '',
			'old'      => $old ? $old->name : '',
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_location( array $input ) {
		$change = self::resolve_location( $input );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$location = $change['location'];
		return array(
			'id'       => get_stylesheet() . '|' . $location,
			'snapshot' => static function () use ( $location ) {
				return self::location_snapshot( $location );
			},
			'version'  => static function () use ( $location ) {
				return self::location_version( $location );
			},
			'mutate'   => static function () use ( $change ) {
				self::assign(
					$change['location'],
					array(
						'set'     => $change['menu_id'] > 0,
						'menu_id' => $change['menu_id'],
					)
				);
				return array(
					'location' => $change['location'],
					'menu_id'  => $change['menu_id'],
				);
			},
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function location_state( $input = null ): string {
		$input = Support::arr( $input );
		$menu  = wp_get_nav_menu_object( (int) ( $input['menu_id'] ?? 0 ) );
		return self::location_version( (string) ( $input['location'] ?? '' ) ) . ':' . Write::exact( $menu ? array( self::menu_snapshot( (int) $menu->term_id ), self::link_states( (int) $menu->term_id ) ) : null );
	}

	/**
	 * Everything about each link that changes what a visitor sees or where it
	 * leads. Read item by item, because wp_get_nav_menu_items() leaves some out
	 * on the front end and not in wp-admin.
	 *
	 * @return array<int,array<int,mixed>>
	 */
	private static function link_states( int $menu_id ): array {
		$ids = get_objects_in_term( $menu_id, 'nav_menu' );
		$ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
		sort( $ids );
		_prime_post_caches( $ids );
		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$out[] = self::link_state( $post );
			}
		}
		return $out;
	}

	/**
	 * @return array<int,mixed>
	 */
	private static function link_state( \WP_Post $post ): array {
		$item = wp_setup_nav_menu_item( clone $post );
		return array( $post->ID, $post->post_status, (string) $item->title, (string) $item->url, (string) $item->type, (string) $item->object, (int) $item->object_id, (int) $item->menu_item_parent, (int) $item->menu_order, (string) $item->target );
	}

	/**
	 * What an approval of a change to one menu item is bound to.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function item_state( array $input ): string {
		$found = self::locate( $input );
		if ( is_wp_error( $found ) ) {
			return '';
		}
		$post = get_post( $found[1] );
		return Write::exact( array( $found[0], self::link_state( $post ), $post->post_content ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_location( array $input ): ?array {
		$change = self::resolve_location( $input );
		if ( is_wp_error( $change ) ) {
			return null;
		}
		$none  = __( 'no menu', 'site-switchboard' );
		$items = array();
		foreach ( $change['menu_id'] ? (array) wp_get_nav_menu_items( $change['menu_id'] ) : array() as $item ) {
			/* translators: 1: link text, 2: link address */
			$items[] = (string) Redact::personal( sprintf( __( '%1$s (%2$s)', 'site-switchboard' ), $item->title, $item->url ), array(), true );
		}
		return array(
			'kind'  => 'menu_location',
			/* translators: %s: menu location name */
			'title' => sprintf( __( 'Change the menu in "%s"', 'site-switchboard' ), $change['label'] ),
			'facts' => array(
				array( __( 'Shows now', 'site-switchboard' ), '' === $change['old'] ? $none : $change['old'] ),
				array( __( 'Will show', 'site-switchboard' ), '' === $change['menu'] ? $none : $change['menu'] ),
				array( __( 'Where visitors see it', 'site-switchboard' ), __( 'Every page that shows this menu location, as soon as the change is made.', 'site-switchboard' ) ),
			),
			'lists' => $change['menu_id'] ? array( array( __( 'Links in the new menu', 'site-switchboard' ), $items ) ) : array(),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private static function args( array $input ): array {
		$args = array();
		$map  = array(
			'title'       => 'menu-item-title',
			'url'         => 'menu-item-url',
			'parent'      => 'menu-item-parent-id',
			'position'    => 'menu-item-position',
			'target'      => 'menu-item-target',
			'description' => 'menu-item-description',
		);
		foreach ( $map as $key => $arg ) {
			if ( isset( $input[ $key ] ) ) {
				$args[ $arg ] = is_int( $input[ $key ] ) ? $input[ $key ] : (string) $input[ $key ];
			}
		}
		$args['menu-item-status'] = 'publish';
		return $args;
	}

	/**
	 * Whether visitors may see this menu. A block or a page builder can show any
	 * menu, so only one that create-menu made within the last hour, and that no
	 * theme location or Navigation Menu widget uses, is taken as unseen.
	 */
	private static function is_live( int $menu_id ): bool {
		if ( in_array( $menu_id, array_map( 'intval', get_nav_menu_locations() ), true ) ) {
			return true;
		}
		foreach ( (array) get_option( 'widget_nav_menu', array() ) as $widget ) {
			if ( is_array( $widget ) && (int) ( $widget['nav_menu'] ?? 0 ) === $menu_id ) {
				return true;
			}
		}
		return (int) get_term_meta( $menu_id, self::CREATED_META, true ) < time() - HOUR_IN_SECONDS;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function add_item( $input = null ) {
		$input   = Support::arr( $input );
		$menu_id = (int) ( $input['menu_id'] ?? 0 );
		if ( ! wp_get_nav_menu_object( $menu_id ) ) {
			return Support::not_found( 'menu' );
		}
		$args = self::args( $input );
		if ( ! empty( $input['object'] ) && ! empty( $input['object_id'] ) ) {
			$object = sanitize_key( (string) $input['object'] );
			if ( ! taxonomy_exists( $object ) ) {
				$linked = Posts::allowed_post( (int) $input['object_id'] );
				if ( null === $linked || $linked->post_type !== $object || ! current_user_can( 'read_post', $linked->ID ) ) {
					return Support::not_found( 'post' );
				}
			}
			$args['menu-item-type']  = taxonomy_exists( $object ) ? 'taxonomy' : 'post_type';
			$args['menu-item-object'] = $object;
			$args['menu-item-object-id'] = (int) $input['object_id'];
		} elseif ( ! empty( $input['url'] ) ) {
			$args['menu-item-type'] = 'custom';
			$args['menu-item-url']  = esc_url_raw( (string) $input['url'] );
		} else {
			return Support::error( 'bad_menu_item', __( 'Pass a url, or an object and object_id.', 'site-switchboard' ) );
		}
		$denied = Write::guard( Registry::PREFIX . 'add-menu-item', $input, self::is_live( $menu_id ) && ApprovalMode::published_edits_need_approval() );
		if ( $denied ) {
			return $denied;
		}
		$made = Write::create(
			Registry::PREFIX . 'add-menu-item',
			'menu_item',
			'nav_menu_item',
			array( Journal::class, 'snapshot_post' ),
			static function () use ( $menu_id, $args ) {
				return wp_update_nav_menu_item( $menu_id, 0, $args );
			}
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		return array(
			'id'        => $made['id'],
			'menu_id'   => $menu_id,
			'change_id' => $made['change_id'],
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{0:int,1:int}|\WP_Error menu id, item id
	 */
	private static function locate( array $input ) {
		$id   = (int) ( $input['menu_item_id'] ?? 0 );
		$menu = is_nav_menu_item( $id ) ? wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) ) : array();
		if ( is_wp_error( $menu ) || ! $menu ) {
			return Support::not_found( 'menu item' );
		}
		return array( (int) $menu[0], $id );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update_item( $input = null ) {
		$input = Support::arr( $input );
		$found = self::locate( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $menu_id, $id ) = $found;
		$args                 = self::args( $input );
		if ( count( $args ) < 2 ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}
		unset( $args['menu-item-status'] );
		return Write::run(
			array(
				'ability'     => 'update-menu-item',
				'type'        => 'menu_item',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => self::is_live( $menu_id ) && ApprovalMode::published_edits_need_approval(),
				'snapshot'    => static function () use ( $id ) {
					return Journal::snapshot_post( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::post_version( $id );
				},
				'mutate'      => static function () use ( $id, $menu_id, $args ) {
					$current = wp_setup_nav_menu_item( get_post( $id ) );
					$args    = array_merge(
						array(
							'menu-item-type'      => $current->type,
							'menu-item-object'    => $current->object,
							'menu-item-object-id' => $current->object_id,
							'menu-item-title'     => $current->title,
							'menu-item-url'       => $current->url,
							'menu-item-parent-id' => $current->menu_item_parent,
							'menu-item-position'  => $current->menu_order,
							'menu-item-target'    => $current->target,
							'menu-item-status'    => 'publish',
						),
						$args
					);
					$result  = wp_update_nav_menu_item( $menu_id, $id, $args );
					return is_wp_error( $result ) ? $result : array(
						'id'      => $id,
						'menu_id' => $menu_id,
					);
				},
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function delete_item( $input = null ) {
		$input = Support::arr( $input );
		$found = self::locate( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $menu_id, $id ) = $found;
		return Write::run(
			array(
				'ability'     => 'delete-menu-item',
				'type'        => 'menu_item',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => true,
				'snapshot'    => static function () use ( $id ) {
					return Journal::snapshot_post( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::post_version( $id );
				},
				'mutate'      => static function () use ( $id, $menu_id ) {
					return wp_delete_post( $id, true ) ? array(
						'deleted' => $id,
						'menu_id' => $menu_id,
					) : Support::error( 'delete_failed', __( 'The menu item could not be deleted.', 'site-switchboard' ), 500 );
				},
			)
		);
	}
}
