<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\ApprovalMode;

defined( 'ABSPATH' ) || exit;

/**
 * SEO fields of terms. Yoast SEO keeps them in its wpseo_taxonomy_meta option,
 * by taxonomy and term ID.
 */
final class TermSeo {

	private const OPTION = 'wpseo_taxonomy_meta';

	private const KEYS = array(
		'title'         => 'wpseo_title',
		'description'   => 'wpseo_desc',
		'focus_keyword' => 'wpseo_focuskw',
	);

	public static function supported(): bool {
		return 'yoast' === Seo::plugin() && class_exists( 'WPSEO_Taxonomy_Meta' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$target = array(
			'term_id'  => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'taxonomy' => array( 'type' => 'string' ),
		);
		$fields = array();
		foreach ( array_keys( self::KEYS ) as $name ) {
			$fields[ $name ] = array( 'type' => 'string' );
		}
		return array(
			'api_version' => 1,
			'label'       => __( 'Yoast SEO for terms', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'requires'    => array(
				'plugin' => array( 'wordpress-seo/wp-seo.php' ),
				'name'   => 'Yoast SEO',
				'detect' => array( __CLASS__, 'supported' ),
			),
			'tags'        => array( 'seo' ),
			'restore'     => array(
				'term_seo' => array(
					'restore'  => array( __CLASS__, 'restore' ),
					'snapshot' => array( __CLASS__, 'current' ),
				),
			),
			'abilities'   => array(
				'get-term-seo'    => array(
					'label'       => __( 'Get term SEO', 'site-switchboard' ),
					'description' => __( 'Read the SEO title, meta description and focus keyword stored for a category, tag or other term, and the templates used where they are empty.', 'site-switchboard' ),
					'input'       => $target,
					'required'    => array( 'term_id', 'taxonomy' ),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( __CLASS__, 'can_edit' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-term-seo' => array(
					'label'         => __( 'Update term SEO', 'site-switchboard' ),
					'description'   => __( 'Set the SEO title, meta description or focus keyword of a term. Only the fields you pass change; an empty string clears one. Pass expected (the version from get-term-seo). The site owner can undo it.', 'site-switchboard' ),
					'input'         => array_merge( $target, $fields ),
					'required'      => array( 'term_id', 'taxonomy' ),
					'write'         => array( __CLASS__, 'plan' ),
					'preview'       => array( __CLASS__, 'preview' ),
					'state_version' => array( __CLASS__, 'state' ),
					'permission'    => array( __CLASS__, 'can_edit' ),
					'risk'          => 'write',
					'object_type'   => 'term_seo',
					'versioned'     => true,
					'idempotent'    => true,
				),
			),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function term( array $input ): ?\WP_Term {
		$id   = (int) ( $input['term_id'] ?? 0 );
		$term = $id > 0 ? get_term( $id, sanitize_key( (string) ( $input['taxonomy'] ?? '' ) ) ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$taxonomy = get_taxonomy( $term->taxonomy );
		return $taxonomy && Terms::taxonomy_allowed( $taxonomy ) ? $term : null;
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		if ( ! self::supported() ) {
			return false;
		}
		$input = Support::arr( $input );
		if ( empty( $input['term_id'] ) ) {
			return current_user_can( 'manage_categories' );
		}
		$term = self::term( $input );
		return $term ? current_user_can( 'edit_term', $term->term_id ) : current_user_can( 'manage_categories' );
	}

	/**
	 * The term's entry as Yoast stores it, which leaves out default values.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function entry( string $taxonomy, int $term_id ): ?array {
		$all = get_option( self::OPTION );
		return isset( $all[ $taxonomy ][ $term_id ] ) && is_array( $all[ $taxonomy ][ $term_id ] ) ? $all[ $taxonomy ][ $term_id ] : null;
	}

	/**
	 * Yoast reads term pages from its own index, rebuilt when a term is saved.
	 */
	private static function reindex( int $term_id ): void {
		try {
			YoastSEO()->classes->get( 'Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher' )->build_indexable( $term_id );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * @return array<string,string> By the key Yoast stores.
	 */
	public static function labels(): array {
		return array(
			'wpseo_title'   => __( 'SEO title', 'site-switchboard' ),
			'wpseo_desc'    => __( 'Meta description', 'site-switchboard' ),
			'wpseo_focuskw' => __( 'Focus keyword', 'site-switchboard' ),
		);
	}

	public static function term_name( string $object_id ): string {
		list( $taxonomy, $term_id ) = array_pad( explode( ':', $object_id, 2 ), 2, '0' );
		$term                       = get_term( (int) $term_id, $taxonomy );
		return $term instanceof \WP_Term ? $term->name : $object_id;
	}

	private static function version( string $taxonomy, int $term_id ): string {
		return Write::hash( array( $taxonomy, $term_id, self::entry( $taxonomy, $term_id ) ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function row( \WP_Term $term ): array {
		$entry = (array) self::entry( $term->taxonomy, $term->term_id );
		$out   = array(
			'term_id'  => $term->term_id,
			'taxonomy' => $term->taxonomy,
			'name'     => $term->name,
		);
		foreach ( self::KEYS as $name => $key ) {
			$out[ $name ] = (string) ( $entry[ $key ] ?? '' );
		}
		$out                         = (array) Redact::personal( $out, array(), true );
		$out['title_template']       = (string) \WPSEO_Options::get( 'title-tax-' . $term->taxonomy, '' );
		$out['description_template'] = (string) \WPSEO_Options::get( 'metadesc-tax-' . $term->taxonomy, '' );
		$out['version']              = self::version( $term->taxonomy, $term->term_id );
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$term = self::term( Support::arr( $input ) );
		return $term && self::supported() ? self::row( $term ) : Support::not_found( 'term' );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{term:\WP_Term,values:array<string,string>}|\WP_Error
	 */
	private static function resolve( array $input ) {
		$term = self::term( $input );
		if ( ! $term || ! self::supported() ) {
			return Support::not_found( 'term' );
		}
		$entry  = (array) self::entry( $term->taxonomy, $term->term_id );
		$values = array();
		$given  = false;
		foreach ( self::KEYS as $name => $key ) {
			if ( ! array_key_exists( $name, $input ) ) {
				continue;
			}
			$given = true;
			$value = (string) $input[ $name ];
			$now   = (string) ( $entry[ $key ] ?? '' );
			if ( Redact::adds_masked( $value, $now ) ) {
				return Redact::masked_write_error();
			}
			if ( $value !== $now ) {
				$values[ $key ] = $value;
			}
		}
		if ( ! $values ) {
			return Support::error( 'nothing_to_change', $given ? __( 'The term already is like that, so nothing was changed.', 'site-switchboard' ) : __( 'Pass at least one SEO field to change.', 'site-switchboard' ) );
		}
		return array(
			'term'   => $term,
			'values' => $values,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan( array $input ) {
		$change = self::resolve( $input );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$term     = $change['term'];
		$taxonomy = $term->taxonomy;
		$id       = $term->term_id;
		return array(
			'id'          => $taxonomy . ':' . $id,
			'snapshot'    => static function () use ( $taxonomy, $id ) {
				return array( 'entry' => self::entry( $taxonomy, $id ) );
			},
			'version'     => static function () use ( $taxonomy, $id ) {
				return self::version( $taxonomy, $id );
			},
			'current'     => static function () use ( $term ) {
				return self::row( $term );
			},
			'mutate'      => static function () use ( $change, $term ) {
				// Yoast resets the fields left out of a save, so the others go along.
				$all = array_merge( (array) \WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy ), $change['values'] );
				\WPSEO_Taxonomy_Meta::set_values( $term->term_id, $term->taxonomy, $all );
				self::reindex( $term->term_id );
				return self::row( $term );
			},
			'destructive' => ApprovalMode::published_edits_need_approval(),
		);
	}

	/**
	 * Journal object IDs are "taxonomy:term_id".
	 *
	 * @return array<string,mixed>
	 */
	public static function current( string $object_id ): array {
		$parts = explode( ':', $object_id, 2 );
		return array( 'entry' => self::entry( $parts[0], (int) ( $parts[1] ?? 0 ) ) );
	}

	/**
	 * @param mixed $before
	 */
	public static function restore( string $object_id, $before ): bool {
		list( $taxonomy, $term_id ) = array_pad( explode( ':', $object_id, 2 ), 2, '0' );
		$term_id                    = (int) $term_id;
		if ( ! is_array( $before ) || ! array_key_exists( 'entry', $before ) || ! get_term( $term_id, $taxonomy ) instanceof \WP_Term ) {
			return false;
		}
		$all = get_option( self::OPTION );
		$all = is_array( $all ) ? $all : array();
		if ( null === $before['entry'] ) {
			unset( $all[ $taxonomy ][ $term_id ] );
			if ( isset( $all[ $taxonomy ] ) && ! $all[ $taxonomy ] ) {
				unset( $all[ $taxonomy ] );
			}
		} else {
			$all[ $taxonomy ][ $term_id ] = $before['entry'];
		}
		// Yoast's own flag for a value it has already checked, so the entry goes back exactly as it was.
		$all['wpseo_already_validated'] = true;
		update_option( self::OPTION, $all );
		self::reindex( $term_id );
		return true;
	}

	/**
	 * @param mixed $input
	 */
	public static function state( $input = null ): string {
		$term = self::term( Support::arr( $input ) );
		return $term ? self::version( $term->taxonomy, $term->term_id ) : '';
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview( array $input ): ?array {
		$change = self::resolve( $input );
		if ( is_wp_error( $change ) ) {
			return null;
		}
		$entry  = (array) self::entry( $change['term']->taxonomy, $change['term']->term_id );
		$labels = self::labels();
		$facts  = array();
		foreach ( $change['values'] as $key => $value ) {
			/* translators: 1: old value, 2: new value */
			$facts[] = array( $labels[ $key ], (string) Redact::personal( sprintf( __( '"%1$s" becomes "%2$s"', 'site-switchboard' ), $entry[ $key ] ?? '', $value ), array(), true ) );
		}
		return array(
			'kind'  => 'term_seo',
			/* translators: %s: term name */
			'title' => sprintf( __( 'Change the SEO fields of "%s"', 'site-switchboard' ), $change['term']->name ),
			'facts' => $facts,
		);
	}
}
