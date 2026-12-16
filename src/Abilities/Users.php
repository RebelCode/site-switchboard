<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class Users {

	private const DEFAULT_FIELDS = array( 'id', 'name', 'login', 'roles' );

	public static function register(): void {
		Support::register(
			'list-users',
			array(
				'label'       => __( 'List users', 'site-switchboard' ),
				'description' => __( 'List site users. Returns id, name, login and roles by default; pass fields for url, registered, description, or email when your account can list users. Names and emails are masked unless the site owner shares contact details.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_USERS,
				'properties'  => Support::with_list_props(
					array(
						'role'   => array( 'type' => 'string' ),
						'search' => array( 'type' => 'string' ),
					)
				),
				'exec'        => array( __CLASS__, 'list_users' ),
				'perm'        => static function (): bool {
					return current_user_can( 'list_users' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'get-user',
			array(
				'label'       => __( 'Get user', 'site-switchboard' ),
				'description' => __( 'Get one user by ID. Email is only returned to accounts that can list users.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_USERS,
				'properties'  => array(
					'user_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'fields'  => Support::list_props()['fields'],
				),
				'required'    => array( 'user_id' ),
				'exec'        => array( __CLASS__, 'get_user' ),
				'perm'        => array( __CLASS__, 'can_get' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_get( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['user_id'] ?? 0 );
		return current_user_can( 'list_users' ) || ( $id > 0 && get_current_user_id() === $id );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_User $user, ?array $fields ): array {
		$all = array(
			'id'          => $user->ID,
			'name'        => $user->display_name,
			'login'       => $user->user_login,
			'roles'       => array_values( $user->roles ),
			'url'         => $user->user_url,
			'registered'  => $user->user_registered,
			'description' => $user->description,
		);
		if ( current_user_can( 'list_users' ) ) {
			$all['email'] = $user->user_email;
		}
		return Redact::personal( array_intersect_key( $all, array_flip( $fields ?: self::DEFAULT_FIELDS ) ), array( 'name' ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_users( $input = null ) {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args                 = array(
			'number' => $limit,
			'paged'  => $page,
		);
		if ( ! empty( $input['role'] ) ) {
			$args['role'] = sanitize_key( (string) $input['role'] );
		}
		if ( ! empty( $input['search'] ) ) {
			$term = trim( sanitize_text_field( (string) $input['search'] ), '*' );
			if ( Redact::refuses_search( $term ) ) {
				return Redact::search_refused_error();
			}
			$args['search']         = '*' . $term . '*';
			$args['search_columns'] = Redact::user_search_columns();
			Redact::limit_user_search();
		}
		$query  = new \WP_User_Query( $args );
		$fields = Support::fields( $input );
		$items  = array();
		foreach ( $query->get_results() as $user ) {
			$items[] = self::row( $user, $fields );
		}
		return Support::page_result( $items, (int) $query->get_total(), $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_user( $input = null ) {
		$input = Support::arr( $input );
		$user  = get_userdata( (int) ( $input['user_id'] ?? 0 ) );
		if ( ! $user instanceof \WP_User || ( is_multisite() && get_current_user_id() !== $user->ID && ! is_user_member_of_blog( $user->ID ) ) ) {
			return Support::not_found( 'user' );
		}
		return self::row( $user, Support::fields( $input ) ?: array( 'id', 'name', 'login', 'roles', 'registered', 'url', 'description' ) );
	}
}
