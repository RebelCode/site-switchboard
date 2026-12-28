<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class Seo {

	private const FIELDS = array( 'title', 'description', 'focus_keyword', 'canonical', 'og_title', 'og_description', 'twitter_title', 'twitter_description' );

	/**
	 * Where each supported SEO plugin keeps its fields, as post meta keys. The
	 * first one that is active is the one the tools work with.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private const ADAPTERS = array(
		'yoast'     => array(
			'label'    => 'Yoast SEO',
			'plugins'  => array( 'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php' ),
			'variable' => '%%title%%',
			'text'     => array(
				'title'               => '_yoast_wpseo_title',
				'description'         => '_yoast_wpseo_metadesc',
				'focus_keyword'       => '_yoast_wpseo_focuskw',
				'canonical'           => '_yoast_wpseo_canonical',
				'og_title'            => '_yoast_wpseo_opengraph-title',
				'og_description'      => '_yoast_wpseo_opengraph-description',
				'twitter_title'       => '_yoast_wpseo_twitter-title',
				'twitter_description' => '_yoast_wpseo_twitter-description',
			),
			'noindex'  => '_yoast_wpseo_meta-robots-noindex',
			'nofollow' => '_yoast_wpseo_meta-robots-nofollow',
			'primary'  => '_yoast_wpseo_primary_',
		),
		'rank-math' => array(
			'label'    => 'Rank Math',
			'plugins'  => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
			'variable' => '%title%',
			'text'     => array(
				'title'               => 'rank_math_title',
				'description'         => 'rank_math_description',
				'focus_keyword'       => 'rank_math_focus_keyword',
				'canonical'           => 'rank_math_canonical_url',
				'og_title'            => 'rank_math_facebook_title',
				'og_description'      => 'rank_math_facebook_description',
				'twitter_title'       => 'rank_math_twitter_title',
				'twitter_description' => 'rank_math_twitter_description',
			),
			'robots'   => 'rank_math_robots',
			'primary'  => 'rank_math_primary_',
			'caps'     => array(
				'general'  => 'rank_math_onpage_general',
				'social'   => 'rank_math_onpage_social',
				'advanced' => 'rank_math_onpage_advanced',
			),
		),
		'seopress'  => array(
			'label'    => 'SEOPress',
			'plugins'  => array( 'wp-seopress/seopress.php', 'wp-seopress-pro/seopress-pro.php' ),
			'variable' => '%%post_title%%',
			'text'     => array(
				'title'               => '_seopress_titles_title',
				'description'         => '_seopress_titles_desc',
				'focus_keyword'       => '_seopress_analysis_target_kw',
				'canonical'           => '_seopress_robots_canonical',
				'og_title'            => '_seopress_social_fb_title',
				'og_description'      => '_seopress_social_fb_desc',
				'twitter_title'       => '_seopress_social_twitter_title',
				'twitter_description' => '_seopress_social_twitter_desc',
			),
			'noindex'  => '_seopress_robots_index',
			'nofollow' => '_seopress_robots_follow',
			'primary'  => '_seopress_robots_primary_',
		),
		'aioseo'    => array(
			'label'    => 'All in One SEO',
			'plugins'  => array( 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ),
			'variable' => '#post_title',
			'text'     => array(
				'title'               => 'title',
				'description'         => 'description',
				'focus_keyword'       => 'focus_keyword',
				'canonical'           => 'canonical_url',
				'og_title'            => 'og_title',
				'og_description'      => 'og_description',
				'twitter_title'       => 'twitter_title',
				'twitter_description' => 'twitter_description',
			),
			'caps'     => array(
				'general'  => 'aioseo_page_general_settings',
				'social'   => 'aioseo_page_social_settings',
				'advanced' => 'aioseo_page_advanced_settings',
			),
		),
	);

	private const JOURNAL_KEY = 'site-switchboard:aioseo';

	private const AIOSEO_MODEL = 'AIOSEO\\Plugin\\Common\\Models\\Post';

	private const GROUPS = array(
		'title'               => 'general',
		'description'         => 'general',
		'focus_keyword'       => 'general',
		'canonical'           => 'advanced',
		'og_title'            => 'social',
		'og_description'      => 'social',
		'twitter_title'       => 'social',
		'twitter_description' => 'social',
	);

	private const NOINDEX = array(
		'default' => '',
		'noindex' => '1',
		'index'   => '2',
	);

	public static function active(): bool {
		return '' !== self::plugin();
	}

	/**
	 * The supported SEO plugin in use, or an empty string.
	 */
	public static function plugin(): string {
		$found = '';
		if ( defined( 'WPSEO_VERSION' ) && class_exists( 'WPSEO_Meta' ) ) {
			$found = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			$found = 'rank-math';
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$found = 'seopress';
		} elseif ( defined( 'AIOSEO_VERSION' ) && class_exists( self::AIOSEO_MODEL ) ) {
			$found = 'aioseo';
		}
		$chosen = apply_filters( 'site_switchboard_seo_plugin', $found );
		return isset( self::ADAPTERS[ $chosen ] ) ? $chosen : '';
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function adapter(): array {
		return self::ADAPTERS[ self::plugin() ?: 'yoast' ];
	}

	private static function primary_key( string $taxonomy, string $post_type ): string {
		if ( 'aioseo' === self::plugin() ) {
			return $taxonomy;
		}
		$primary = self::adapter()['primary'];
		if ( 'seopress' !== self::plugin() ) {
			return $primary . $taxonomy;
		}
		// SEOPress keeps the old key for one of category or product_cat per post type (product_cat first on products) and gives every other taxonomy its own.
		$attached = get_object_taxonomies( $post_type );
		$order    = 'product' === $post_type ? array( 'product_cat', 'category' ) : array( 'category', 'product_cat' );
		$legacy   = '';
		foreach ( $order as $candidate ) {
			if ( in_array( $candidate, $attached, true ) ) {
				$legacy = $candidate;
				break;
			}
		}
		return $taxonomy === $legacy ? '_seopress_robots_primary_cat' : $primary . 'term_' . $taxonomy;
	}

	/**
	 * Rank Math keeps index, noindex and nofollow together in one array.
	 *
	 * @return array<int,string>
	 */
	private static function robots( int $post_id ): array {
		$value = get_post_meta( $post_id, (string) self::adapter()['robots'], true );
		return is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : array();
	}

	/**
	 * Rank Math applies a post type's own robots only while the post has none of its own, so a first write has to start from them.
	 *
	 * @return array<int,string>
	 */
	private static function robots_default( string $post_type ): array {
		$titles = get_option( 'rank-math-options-titles' );
		if ( ! is_array( $titles ) || empty( $titles[ "pt_{$post_type}_custom_robots" ] ) || 'off' === $titles[ "pt_{$post_type}_custom_robots" ] ) {
			return array();
		}
		return array_values( array_map( 'strval', (array) ( $titles[ "pt_{$post_type}_robots" ] ?? array() ) ) );
	}

	/**
	 * All in One SEO keeps its fields in a table of its own, read and written through its model.
	 *
	 * @return array<string,mixed>
	 */
	private static function aioseo_state( int $post_id ): array {
		$model = call_user_func( array( self::AIOSEO_MODEL, 'getPost' ), $post_id );
		$state = array();
		foreach ( self::adapter()['text'] as $column ) {
			$state[ $column ] = (string) ( $model->$column ?? '' );
		}
		$state['twitter_use_og'] = (bool) ( $model->twitter_use_og ?? true );
		$state['default']        = (bool) ( $model->robots_default ?? true );
		$state['noindex']        = (bool) ( $model->robots_noindex ?? false );
		$state['nofollow']       = (bool) ( $model->robots_nofollow ?? false );
		$state['primary_term']   = (array) ( $model->primary_term ?? array() );
		return $state;
	}

	private static function noindex_of( int $post_id ): string {
		$adapter = self::adapter();
		if ( 'aioseo' === self::plugin() ) {
			$state = self::aioseo_state( $post_id );
			return $state['default'] ? 'default' : ( $state['noindex'] ? 'noindex' : 'index' );
		}
		if ( isset( $adapter['robots'] ) ) {
			$robots = self::robots( $post_id );
			return in_array( 'noindex', $robots, true ) ? 'noindex' : ( in_array( 'index', $robots, true ) ? 'index' : 'default' );
		}
		$stored = (string) get_post_meta( $post_id, $adapter['noindex'], true );
		if ( 'seopress' === self::plugin() ) {
			return 'yes' === $stored ? 'noindex' : 'default';
		}
		return (string) array_search( $stored, self::NOINDEX, true ) ?: 'default';
	}

	private static function nofollow_of( int $post_id ): bool {
		$adapter = self::adapter();
		if ( 'aioseo' === self::plugin() ) {
			$state = self::aioseo_state( $post_id );
			return ! $state['default'] && $state['nofollow'];
		}
		if ( isset( $adapter['robots'] ) ) {
			return in_array( 'nofollow', self::robots( $post_id ), true );
		}
		$stored = (string) get_post_meta( $post_id, $adapter['nofollow'], true );
		return ( 'seopress' === self::plugin() ? 'yes' : '1' ) === $stored;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$properties = array();
		foreach ( self::FIELDS as $name ) {
			$properties[ $name ] = array( 'type' => 'string' );
		}
		/* translators: %s: a variable of the SEO plugin */
		$properties['title']['description'] = sprintf( __( 'SEO title. Variables of the SEO plugin such as %s are kept as written. An empty string clears it.', 'site-switchboard' ), self::adapter()['variable'] );
		$properties['noindex']              = array(
			'type'        => 'string',
			'enum'        => array_keys( self::NOINDEX ),
			'description' => __( '"noindex" hides the post from search engines, "index" forces it in (Yoast SEO, Rank Math and All in One SEO), "default" follows the post type setting.', 'site-switchboard' ),
		);
		$properties['nofollow']             = array( 'type' => 'boolean' );
		$properties['primary_term']         = array(
			'type'        => 'object',
			'description' => __( 'Sets the primary term the SEO plugin uses for the post, for example the primary category. The term has to be assigned to the post already; a term_id of 0 clears it.', 'site-switchboard' ),
			'properties'  => array(
				'taxonomy' => array( 'type' => 'string' ),
				'term_id'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
			'required'    => array( 'taxonomy', 'term_id' ),
		);
		$post_id                            = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		return array(
			'api_version' => 1,
			'label'       => self::active() ? self::adapter()['label'] : __( 'Yoast SEO', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'Read and change the SEO fields of posts for Yoast SEO, Rank Math, SEOPress or All in One SEO.', 'site-switchboard' ),
			'requires'    => array(
				'plugin' => array_merge( ...array_column( self::ADAPTERS, 'plugins' ) ),
				'name'   => self::active() ? self::adapter()['label'] : 'Yoast SEO',
				'detect' => array( __CLASS__, 'active' ),
			),
			'tags'        => array( 'seo', 'content' ),
			'skills'      => array(
				__( 'Read a post\'s SEO fields with get-post-seo, then change only the ones that need it with update-post-seo, passing the version you read as expected. Variables of the SEO plugin are stored as written; keep them unless asked to replace them.', 'site-switchboard' ),
			),
			'abilities'   => array(
				'get-post-seo'    => array(
					'label'       => __( 'Get post SEO', 'site-switchboard' ),
					'description' => __( 'Read the SEO title, meta description, focus keyword, canonical URL, robots settings, social titles and primary terms of a post, or of up to 100 posts with post_ids. Values are as stored, so variables are not expanded.', 'site-switchboard' ),
					'input'       => array(
						'post_id'  => $post_id,
						'post_ids' => array(
							'type'     => 'array',
							'items'    => $post_id,
							'maxItems' => 100,
						),
					),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( Posts::class, 'can_edit' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'audit-seo'       => SeoAudit::definition(),
				'update-post-seo' => array(
					'label'         => __( 'Update post SEO', 'site-switchboard' ),
					'description'   => __( 'Set the SEO fields of a post. Only the fields you pass change; an empty string clears a field. Pass expected (the version from get-post-seo) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
					'input'         => array_merge( array( 'post_id' => $post_id ), $properties ),
					'required'      => array( 'post_id' ),
					'write'         => array( __CLASS__, 'plan' ),
					'permission'    => array( Posts::class, 'can_edit' ),
					'risk'          => 'destructive',
					'object_type'   => 'post',
					'idempotent'    => true,
					'versioned'     => true,
					'state_version' => array( __CLASS__, 'state' ),
				),
			),
		);
	}

	/**
	 * Yoast shows the advanced tab to users with its capability, or to everyone
	 * when the site owner has not switched the advanced settings off. Rank Math
	 * has a capability per tab of its metabox.
	 */
	private static function group_allowed( string $group ): bool {
		if ( 'yoast' === self::plugin() ) {
			return 'advanced' !== $group || current_user_can( 'wpseo_edit_advanced_metadata' ) || current_user_can( 'wpseo_manage_options' ) || ! \WPSEO_Options::get( 'disableadvanced_meta' );
		}
		$cap = (string) ( self::adapter()['caps'][ $group ] ?? '' );
		if ( 'aioseo' === self::plugin() && function_exists( 'aioseo' ) ) {
			return (bool) aioseo()->access->hasAccess( $cap );
		}
		return '' === $cap || current_user_can( $cap );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = Support::arr( $input );
		if ( ! empty( $input['post_ids'] ) ) {
			return self::get_many( array_slice( array_values( array_unique( array_map( 'intval', (array) $input['post_ids'] ) ) ), 0, 100 ) );
		}
		$post = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		return null === $post ? Support::not_found( 'post' ) : self::fields_of( $post );
	}

	/**
	 * @param array<int,int> $ids
	 * @return array<string,mixed>
	 */
	private static function get_many( array $ids ): array {
		_prime_post_caches( $ids, true, true );
		$items   = array();
		$skipped = array();
		foreach ( $ids as $id ) {
			$post = Posts::allowed_post( $id );
			if ( null === $post || ! current_user_can( 'edit_post', $id ) ) {
				$skipped[] = $id;
				continue;
			}
			$items[] = self::fields_of( $post );
		}
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function fields_of( \WP_Post $post ): array {
		$out    = array(
			'id'      => $post->ID,
			'version' => Write::post_version( $post->ID ),
		);
		$aioseo = 'aioseo' === self::plugin() ? self::aioseo_state( $post->ID ) : array();
		foreach ( self::adapter()['text'] as $name => $key ) {
			$out[ $name ] = (string) Redact::personal( array() === $aioseo ? (string) get_post_meta( $post->ID, $key, true ) : $aioseo[ $key ], array(), true );
		}
		$out['noindex']  = self::noindex_of( $post->ID );
		$out['nofollow'] = self::nofollow_of( $post->ID );

		$out['primary_terms'] = (object) self::primary_terms( $post, $aioseo );
		return $out;
	}

	/**
	 * Where the active plugin keeps the fields an audit checks, as post meta
	 * keys. Null when they are not post meta.
	 *
	 * @return array<string,string>|null
	 */
	public static function audit_keys(): ?array {
		return 'aioseo' === self::plugin() ? null : array_intersect_key( self::adapter()['text'], array_flip( SeoAudit::FIELDS ) );
	}

	/**
	 * @return array<string,string> The audited fields of one post, as stored.
	 */
	public static function audit_values( int $post_id ): array {
		$state = self::aioseo_state( $post_id );
		$out   = array();
		foreach ( SeoAudit::FIELDS as $name ) {
			$out[ $name ] = (string) ( $state[ self::adapter()['text'][ $name ] ] ?? '' );
		}
		return $out;
	}

	public static function label(): string {
		return (string) self::adapter()['label'];
	}

	/**
	 * What an approval of update-post-seo covers: the post's status and the
	 * SEO values as stored now.
	 *
	 * @param mixed $input
	 */
	public static function state( $input = null ): string {
		$post = Posts::allowed_post( (int) ( Support::arr( $input )['post_id'] ?? 0 ) );
		return null === $post ? '' : 'post-seo:' . $post->ID . ':' . Write::post_version( $post->ID, array() ) . ':' . Write::exact( self::stored( $post ) );
	}

	/**
	 * The SEO values stored for a post now.
	 *
	 * @return array<string,mixed>
	 */
	public static function stored( \WP_Post $post ): array {
		$aioseo = 'aioseo' === self::plugin() ? self::aioseo_state( $post->ID ) : array();
		$stored = array();
		foreach ( self::adapter()['text'] as $key ) {
			$stored[ $key ] = array() === $aioseo ? get_post_meta( $post->ID, $key, false ) : $aioseo[ $key ];
		}
		$stored['noindex']  = self::noindex_of( $post->ID );
		$stored['nofollow'] = self::nofollow_of( $post->ID );
		$stored['primary']  = self::primary_terms( $post, $aioseo );
		if ( 'rank-math' === self::plugin() ) {
			$stored['twitter_use_facebook'] = get_post_meta( $post->ID, 'rank_math_twitter_use_facebook', false );
		}
		if ( array() !== $aioseo ) {
			$stored['twitter_use_og'] = $aioseo['twitter_use_og'];
		}
		return $stored;
	}

	/**
	 * Primary terms in the taxonomies agents may reach.
	 *
	 * @param array<string,mixed> $aioseo
	 * @return array<string,int>
	 */
	private static function primary_terms( \WP_Post $post, array $aioseo ): array {
		$primary = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy => $tax ) {
			if ( ! Terms::taxonomy_allowed( $tax ) ) {
				continue;
			}
			$key     = self::primary_key( $taxonomy, $post->post_type );
			$term_id = array() !== $aioseo ? (int) ( $aioseo['primary_term'][ $taxonomy ] ?? 0 ) : ( '' === $key ? 0 : (int) get_post_meta( $post->ID, $key, true ) );
			if ( $term_id > 0 ) {
				$primary[ $taxonomy ] = $term_id;
			}
		}
		return $primary;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		if ( 'aioseo' === self::plugin() ) {
			return self::plan_aioseo( $input, $post );
		}
		$adapter = self::adapter();
		$changes = array();
		$groups  = array();
		$primary = array();
		$robots  = array();
		foreach ( $adapter['text'] as $name => $key ) {
			if ( array_key_exists( $name, $input ) ) {
				$changes[ $key ] = (string) $input[ $name ];
				$groups[ $key ]  = self::GROUPS[ $name ];
				if ( Redact::adds_masked( $changes[ $key ], (string) get_post_meta( $post->ID, $key, true ) ) ) {
					return Redact::masked_write_error();
				}
			}
		}
		if ( 'rank-math' === self::plugin() && ( ( $input['twitter_title'] ?? '' ) !== '' || ( $input['twitter_description'] ?? '' ) !== '' ) ) {
			// Rank Math shows the Facebook values on Twitter until this is off.
			$changes['rank_math_twitter_use_facebook'] = 'off';
			$groups['rank_math_twitter_use_facebook']  = 'social';
		}
		if ( isset( $input['noindex'] ) ) {
			if ( ! isset( self::NOINDEX[ $input['noindex'] ] ) ) {
				return Support::error( 'bad_value', __( 'noindex must be default, index or noindex.', 'site-switchboard' ) );
			}
			if ( 'seopress' === self::plugin() && 'index' === $input['noindex'] ) {
				return Support::error( 'bad_value', __( 'SEOPress has no setting that forces a post into search results. Use default or noindex.', 'site-switchboard' ) );
			}
			if ( isset( $adapter['robots'] ) ) {
				$robots['noindex']            = (string) $input['noindex'];
				$groups[ $adapter['robots'] ] = 'advanced';
			} else {
				$changes[ $adapter['noindex'] ] = 'seopress' === self::plugin() ? ( 'noindex' === $input['noindex'] ? 'yes' : '' ) : self::NOINDEX[ $input['noindex'] ];
				$groups[ $adapter['noindex'] ]  = 'advanced';
			}
		}
		if ( array_key_exists( 'nofollow', $input ) ) {
			if ( isset( $adapter['robots'] ) ) {
				$robots['nofollow']           = (bool) $input['nofollow'];
				$groups[ $adapter['robots'] ] = 'advanced';
			} else {
				$changes[ $adapter['nofollow'] ] = $input['nofollow'] ? ( 'seopress' === self::plugin() ? 'yes' : '1' ) : '';
				$groups[ $adapter['nofollow'] ]  = 'advanced';
			}
		}
		if ( array_key_exists( 'primary_term', $input ) ) {
			$term = self::primary_change( $post, $input['primary_term'] );
			if ( is_wp_error( $term ) ) {
				return $term;
			}
			$key = self::primary_key( $term['taxonomy'], $post->post_type );
			if ( '' === $key || ( 'seopress' === self::plugin() && ! is_taxonomy_hierarchical( $term['taxonomy'] ) ) ) {
				return Support::error( 'bad_taxonomy', __( 'The active SEO plugin has no primary term for that taxonomy.', 'site-switchboard' ) );
			}
			$primary[]       = $key;
			$changes[ $key ] = $term['term_id'] > 0 ? (string) $term['term_id'] : '';
		}
		if ( array() === $changes && array() === $robots ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one SEO field to change.', 'site-switchboard' ) );
		}

		foreach ( array_merge( array_keys( $changes ), isset( $adapter['robots'] ) && $robots ? array( $adapter['robots'] ) : array() ) as $key ) {
			if ( in_array( $key, $primary, true ) ) {
				continue;
			}
			if ( isset( $groups[ $key ] ) && ! self::group_allowed( $groups[ $key ] ) ) {
				return Support::error( 'seo_advanced_forbidden', __( 'Your role cannot change those SEO settings.', 'site-switchboard' ), 403 );
			}
			if ( ! current_user_can( 'edit_post_meta', $post->ID, $key ) ) {
				return Support::error( 'meta_forbidden', __( 'You cannot change those SEO fields on this post.', 'site-switchboard' ), 403 );
			}
		}

		$plan = Write::post_plan(
			$input,
			static function ( \WP_Post $post ) use ( $changes, $robots, $adapter ) {
				foreach ( $changes as $key => $value ) {
					if ( '' === $value ) {
						delete_post_meta( $post->ID, $key );
					} else {
						update_post_meta( $post->ID, $key, wp_slash( $value ) );
					}
				}
				if ( array() !== $robots ) {
					$stored  = self::robots( $post->ID );
					$default = array() === $stored ? self::robots_default( $post->post_type ) : array();
					$current = array() === $stored ? $default : $stored;
					if ( isset( $robots['noindex'] ) ) {
						$current = array_diff( $current, array( 'index', 'noindex' ) );
						if ( 'default' !== $robots['noindex'] ) {
							$current[] = $robots['noindex'];
						}
					}
					if ( isset( $robots['nofollow'] ) ) {
						$current = array_diff( $current, array( 'nofollow' ) );
						if ( $robots['nofollow'] ) {
							$current[] = 'nofollow';
						}
					}
					$current = array_values( array_unique( $current ) );
					if ( array() === $current || ( array() === $stored && array() === array_merge( array_diff( $current, $default ), array_diff( $default, $current ) ) ) ) {
						delete_post_meta( $post->ID, $adapter['robots'] );
					} else {
						update_post_meta( $post->ID, $adapter['robots'], $current );
					}
				}
				return self::get( array( 'post_id' => $post->ID ) );
			}
		);
		return is_wp_error( $plan ) ? $plan : array_merge( $plan, array( 'destructive' => UpdatePost::is_destructive( $post, array() ) ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function plan_aioseo( array $input, \WP_Post $post ) {
		$state  = self::aioseo_state( $post->ID );
		$data   = array();
		$groups = array();
		foreach ( self::adapter()['text'] as $name => $column ) {
			if ( array_key_exists( $name, $input ) ) {
				$data[ $column ]   = (string) $input[ $name ];
				$groups[ $column ] = self::GROUPS[ $name ];
				if ( Redact::adds_masked( $data[ $column ], (string) $state[ $column ] ) ) {
					return Redact::masked_write_error();
				}
			}
		}
		if ( ( ( $input['twitter_title'] ?? '' ) !== '' || ( $input['twitter_description'] ?? '' ) !== '' ) ) {
			$data['twitter_use_og']   = false;
			$groups['twitter_use_og'] = 'social';
		}
		if ( isset( $input['noindex'] ) || array_key_exists( 'nofollow', $input ) ) {
			if ( isset( $input['noindex'] ) && ! isset( self::NOINDEX[ $input['noindex'] ] ) ) {
				return Support::error( 'bad_value', __( 'noindex must be default, index or noindex.', 'site-switchboard' ) );
			}
			$was              = $state['default'] ? 'default' : ( $state['noindex'] ? 'noindex' : 'index' );
			$index            = isset( $input['noindex'] ) ? (string) $input['noindex'] : $was;
			$nofollow         = array_key_exists( 'nofollow', $input ) ? (bool) $input['nofollow'] : ( ! $state['default'] && $state['nofollow'] );
			$default          = 'default' === $index && ! $nofollow;
			$data             = array_merge(
				$data,
				array(
					'default'  => $default,
					'noindex'  => 'noindex' === $index,
					'nofollow' => $nofollow,
				)
			);
			$groups['robots'] = 'advanced';
		}
		if ( array_key_exists( 'primary_term', $input ) ) {
			$term = self::primary_change( $post, $input['primary_term'] );
			if ( is_wp_error( $term ) ) {
				return $term;
			}
			$terms = $state['primary_term'];
			if ( $term['term_id'] > 0 ) {
				$terms[ $term['taxonomy'] ] = $term['term_id'];
			} else {
				unset( $terms[ $term['taxonomy'] ] );
			}
			$data['primary_term'] = $terms;
		}
		if ( array() === $data ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one SEO field to change.', 'site-switchboard' ) );
		}
		foreach ( $groups as $group ) {
			if ( ! self::group_allowed( $group ) ) {
				return Support::error( 'seo_advanced_forbidden', __( 'Your role cannot change those SEO settings.', 'site-switchboard' ), 403 );
			}
		}

		$plan = Write::post_plan(
			$input,
			static function ( \WP_Post $post ) use ( $data ) {
				$saved = call_user_func( array( self::AIOSEO_MODEL, 'savePost' ), $post->ID, $data );
				if ( is_string( $saved ) && '' !== $saved ) {
					return Support::error( 'seo_save_failed', __( 'All in One SEO did not save the change.', 'site-switchboard' ), 500 );
				}
				return self::get( array( 'post_id' => $post->ID ) );
			}
		);
		return is_wp_error( $plan ) ? $plan : array_merge( $plan, array( 'destructive' => UpdatePost::is_destructive( $post, array() ) ) );
	}

	/**
	 * @param array<string,array<int,mixed>> $meta
	 * @return array<string,array<int,mixed>>
	 */
	public static function journal_meta( $meta, $post_id ) {
		if ( 'aioseo' === self::plugin() ) {
			$meta[ self::JOURNAL_KEY ] = array( self::aioseo_state( (int) $post_id ) );
		}
		return $meta;
	}

	/**
	 * @param mixed $handled
	 * @param mixed $values
	 */
	public static function restore_meta( $handled, $post_id, $key, $values ): bool {
		if ( self::JOURNAL_KEY !== $key ) {
			return (bool) $handled;
		}
		$state = is_array( $values ) && is_array( $values[0] ?? null ) ? $values[0] : null;
		if ( null !== $state && 'aioseo' === self::plugin() ) {
			call_user_func( array( self::AIOSEO_MODEL, 'savePost' ), (int) $post_id, $state );
		}
		return true;
	}

	/**
	 * @param mixed $spec
	 * @return array{taxonomy:string,term_id:int}|\WP_Error
	 */
	private static function primary_change( \WP_Post $post, $spec ) {
		if ( ! is_array( $spec ) || ! isset( $spec['taxonomy'], $spec['term_id'] ) || ! is_numeric( $spec['term_id'] ) ) {
			return Support::error( 'bad_value', __( 'primary_term needs a taxonomy and a term_id.', 'site-switchboard' ) );
		}
		$taxonomy = sanitize_key( (string) $spec['taxonomy'] );
		$tax      = get_taxonomy( $taxonomy );
		if ( ! $tax || ! Terms::taxonomy_allowed( $tax ) || ! in_array( $taxonomy, get_object_taxonomies( $post->post_type ), true ) ) {
			/* translators: %s: taxonomy slug */
			return Support::error( 'bad_taxonomy', sprintf( __( 'The taxonomy "%s" does not apply to this post.', 'site-switchboard' ), $taxonomy ) );
		}
		if ( ! current_user_can( $tax->cap->assign_terms ) ) {
			return Support::error( 'meta_forbidden', __( 'You cannot change those SEO fields on this post.', 'site-switchboard' ), 403 );
		}
		$term_id = (int) $spec['term_id'];
		if ( $term_id < 0 ) {
			return Support::error( 'bad_value', __( 'term_id must be 0 or a term ID.', 'site-switchboard' ) );
		}
		if ( $term_id > 0 ) {
			if ( ! get_term( $term_id, $taxonomy ) instanceof \WP_Term ) {
				/* translators: 1: term ID, 2: taxonomy slug */
				return Support::error( 'term_not_found', sprintf( __( 'Term %1$d does not exist in "%2$s".', 'site-switchboard' ), $term_id, $taxonomy ), 404 );
			}
			if ( ! has_term( $term_id, $taxonomy, $post ) ) {
				/* translators: %d: term ID */
				return Support::error( 'term_not_assigned', sprintf( __( 'Term %d is not assigned to this post. Assign it first, then make it the primary term.', 'site-switchboard' ), $term_id ), 409 );
			}
		}
		return array(
			'taxonomy' => $taxonomy,
			'term_id'  => $term_id,
		);
	}
}
