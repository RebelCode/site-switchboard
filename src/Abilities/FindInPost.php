<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class FindInPost {

	private const FIELDS      = array(
		'content' => 'post_content',
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
	);
	private const MAX_POSTS   = 20;
	private const MATCH_BYTES = 40000;

	public static function register(): void {
		Support::register(
			'find-in-post',
			array(
				'label'       => __( 'Find text in posts', 'site-switchboard' ),
				'description' => __( 'Count and locate text in one field of up to 20 posts without returning their content. counts align with queries; null means it could not be counted. With max_matches, returns snippets and, for content, the block path used by get-post-blocks. A literal query counts everything stored, markup and block settings included, so it can exceed what a text replacement in replace-in-post changes.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'ids'            => array(
						'type'  => 'array',
						'items' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'queries'        => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'field'          => array(
						'type'    => 'string',
						'enum'    => array_keys( self::FIELDS ),
						'default' => 'content',
					),
					'regex'          => array( 'type' => 'boolean' ),
					'case_sensitive' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'max_matches'    => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 20,
						'description' => __( 'Matches to show per post and query. Default 0: counts only.', 'site-switchboard' ),
					),
					'context'        => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 200,
						'default' => 60,
					),
				),
				'required'    => array( 'ids', 'queries' ),
				'exec'        => array( __CLASS__, 'execute' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function execute( $input = null ) {
		if ( ! Support::offered( 'get-post' ) ) {
			return Support::error( 'forbidden', __( 'Reading posts is turned off for this connection.', 'site-switchboard' ), 403 );
		}
		$input = Support::arr( $input );
		$ids   = array_values( array_unique( array_map( 'intval', (array) ( $input['ids'] ?? array() ) ) ) );
		if ( ! $ids || count( $ids ) > self::MAX_POSTS ) {
			return Support::error( 'bad_ids', __( 'Pass 1 to 20 post IDs.', 'site-switchboard' ) );
		}
		$queries = TextMatch::queries( $input['queries'] ?? null );
		if ( is_wp_error( $queries ) ) {
			return $queries;
		}
		$regex          = ! empty( $input['regex'] );
		$case_sensitive = ! array_key_exists( 'case_sensitive', $input ) || ! empty( $input['case_sensitive'] );
		if ( $regex && ! Redact::shares_contact_details() ) {
			return Redact::regex_refused_error();
		}
		$patterns = array();
		foreach ( $queries as $query ) {
			$pattern = $regex ? ReplaceInPost::pattern( $query, true, $case_sensitive ) : TextMatch::pattern( $query, $case_sensitive );
			if ( is_wp_error( $pattern ) ) {
				return $pattern;
			}
			$patterns[] = $pattern;
		}
		$field   = isset( self::FIELDS[ $input['field'] ?? '' ] ) ? (string) $input['field'] : 'content';
		$max     = min( 20, max( 0, (int) ( $input['max_matches'] ?? 0 ) ) );
		$context = min( 200, max( 0, (int) ( $input['context'] ?? 60 ) ) );
		$room    = self::MATCH_BYTES;
		$posts   = array();
		foreach ( $ids as $id ) {
			$post = Posts::allowed_post( $id );
			if ( null === $post || ! current_user_can( 'edit_post', $id ) ) {
				$posts[] = array(
					'id'    => $id,
					'error' => __( 'No post with that ID that you can edit.', 'site-switchboard' ),
				);
				continue;
			}
			$posts[] = self::search( $post, $field, $patterns, $regex, $max, $context, $room );
		}
		return array( 'posts' => $posts );
	}

	/**
	 * @param array<int,string> $patterns
	 * @return array<string,mixed>
	 */
	private static function search( \WP_Post $post, string $field, array $patterns, bool $regex, int $max, int $context, int &$room ): array {
		$column = self::FIELDS[ $field ];
		$text   = (string) $post->$column;
		$spans  = TextMatch::spans( $text );
		$work   = null === $spans ? '' : TextMatch::hide( $text, $spans );
		$blocks = $max > 0 && 'content' === $field ? BlockMarkup::ranges( $text ) : array();
		$row    = array(
			'id'      => $post->ID,
			'field'   => $field,
			'version' => Write::post_version( $post->ID ),
			'counts'  => array(),
		);
		foreach ( $patterns as $i => $pattern ) {
			$hits   = null;
			$reason = __( 'This field could not be searched.', 'site-switchboard' );
			if ( null !== $spans && $regex ) {
				$found = ReplaceInPost::regex_hits( $pattern, $work );
				if ( is_wp_error( $found ) ) {
					$reason = $found->get_error_message();
				} else {
					$hits = $found;
				}
			} elseif ( null !== $spans ) {
				$hits = TextMatch::hits( $pattern, $work );
			}
			if ( null === $hits ) {
				$row['counts'][]      = null;
				$row['reasons'][ $i ] = $reason;
				continue;
			}
			$row['counts'][] = count( $hits );
			foreach ( array_slice( $hits, 0, $max ) as $hit ) {
				$match = array(
					'query'   => $i,
					'snippet' => TextMatch::snippet( $text, $hit[1], strlen( $hit[0] ), $context, (array) $spans ),
				);
				if ( 'content' === $field ) {
					$match['path'] = BlockMarkup::path_at( $blocks, $hit[1] );
				}
				$room -= strlen( (string) wp_json_encode( $match ) );
				if ( $room < 0 ) {
					$row['matches_omitted'] = true;
					break;
				}
				$row['matches'][] = $match;
			}
		}
		if ( isset( $row['reasons'] ) ) {
			$row['reasons'] = (object) $row['reasons'];
		}
		return $row;
	}
}
