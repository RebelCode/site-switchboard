<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

defined( 'ABSPATH' ) || exit;

final class Blocks {

	private const HTML_MAX = 2000;

	public static function register(): void {
		$post_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$path    = array(
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'description' => __( 'Position of a block: its index among the top-level blocks, then the index in innerBlocks for each level down.', 'site-switchboard' ),
		);

		Support::register(
			'get-post-blocks',
			array(
				'label'       => __( 'Get post blocks', 'site-switchboard' ),
				'description' => __( 'Read a post\'s block structure: blockName, attrs, innerHTML and innerBlocks, each with its index. Pass path to read one block, depth to limit nesting.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => $post_id,
					'path'    => $path,
					'depth'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 10,
						'description' => __( 'Levels of nested blocks to include. Default 3.', 'site-switchboard' ),
					),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'get' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'update-post-blocks',
			array(
				'label'       => __( 'Update post blocks', 'site-switchboard' ),
				'description' => __( 'Replace one block (pass path and block) or the whole block list (pass blocks). A block is {blockName, attrs, innerHTML, innerBlocks}; a block with innerBlocks also needs innerContent, as returned by get-post-blocks. Pass expected (the version from get-post-blocks) to refuse the change if the post was edited since you read it. The change is recorded and the site owner can undo it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_CONTENT,
				'properties'  => array(
					'post_id' => $post_id,
					'path'    => $path,
					'block'   => array( 'type' => 'object' ),
					'blocks'  => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'object' ),
						'description' => __( 'The complete new block list. Replaces everything in the post.', 'site-switchboard' ),
					),
				),
				'required'    => array( 'post_id' ),
				'exec'        => array( __CLASS__, 'update' ),
				'perm'        => array( Posts::class, 'can_edit' ),
				'destructive' => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<int,array<string,mixed>>
	 */
	private static function compact( array $blocks, int $depth ): array {
		$out = array();
		foreach ( $blocks as $index => $block ) {
			$html = trim( (string) ( $block['innerHTML'] ?? '' ) );
			if ( empty( $block['blockName'] ) && '' === $html ) {
				continue;
			}
			$row = array(
				'index'     => $index,
				'blockName' => $block['blockName'],
			);
			if ( ! empty( $block['attrs'] ) ) {
				$row['attrs'] = $block['attrs'];
			}
			if ( '' !== $html ) {
				$row['innerHTML'] = mb_strlen( $html ) > self::HTML_MAX ? mb_substr( $html, 0, self::HTML_MAX ) : $html;
				if ( mb_strlen( $html ) > self::HTML_MAX ) {
					$row['truncated'] = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$row['innerContent'] = $block['innerContent'];
				if ( $depth > 1 ) {
					$row['innerBlocks'] = self::compact( $block['innerBlocks'], $depth - 1 );
				} else {
					$row['innerBlocks'] = count( $block['innerBlocks'] );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * @param array<int,mixed> $path
	 * @return array<int,int>|null
	 */
	private static function clean_path( $path ): ?array {
		if ( ! is_array( $path ) || array() === $path ) {
			return null;
		}
		return array_map( 'intval', array_values( $path ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$blocks = parse_blocks( $post->post_content );
		$depth  = min( 10, max( 1, (int) ( $input['depth'] ?? 3 ) ) );
		$path   = self::clean_path( $input['path'] ?? null );

		if ( null === $path ) {
			return array(
				'id'      => $post->ID,
				'version' => Write::post_version( $post->ID ),
				'total'   => count( $blocks ),
				'blocks'  => Redact::personal( self::compact( $blocks, $depth ), array(), true ),
			);
		}
		$block = self::at( $blocks, $path );
		if ( null === $block ) {
			return Support::error( 'bad_path', __( 'No block at that path.', 'site-switchboard' ), 404 );
		}
		$rows = self::compact( array( end( $path ) => $block ), $depth );
		return array(
			'id'      => $post->ID,
			'version' => Write::post_version( $post->ID ),
			'block'   => Redact::personal( $rows ? $rows[0] : array( 'index' => end( $path ) ), array(), true ),
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<int,int>                 $path
	 * @return array<string,mixed>|null
	 */
	private static function at( array $blocks, array $path ): ?array {
		$level = $blocks;
		$block = null;
		foreach ( $path as $step ) {
			if ( ! isset( $level[ $step ] ) ) {
				return null;
			}
			$block = $level[ $step ];
			$level = $block['innerBlocks'];
		}
		return $block;
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<int,int>                 $path
	 * @param array<string,mixed>            $new
	 */
	private static function put( array &$blocks, array $path, array $new ): bool {
		$step = array_shift( $path );
		if ( ! isset( $blocks[ $step ] ) ) {
			return false;
		}
		if ( array() === $path ) {
			$blocks[ $step ] = $new;
			return true;
		}
		$inner = $blocks[ $step ]['innerBlocks'];
		if ( ! self::put( $inner, $path, $new ) ) {
			return false;
		}
		$blocks[ $step ]['innerBlocks'] = $inner;
		return true;
	}

	/**
	 * Builds a block in the shape serialize_blocks() wants.
	 *
	 * @param mixed $raw
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function build( $raw ) {
		if ( ! is_array( $raw ) ) {
			return Support::error( 'bad_block', __( 'A block must be an object.', 'site-switchboard' ) );
		}
		$name = $raw['blockName'] ?? null;
		if ( null !== $name && ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]*\/[a-z][a-z0-9_-]*$/', $name ) ) ) {
			return Support::error( 'bad_block', __( 'blockName must look like "core/paragraph", or be null for plain HTML.', 'site-switchboard' ) );
		}
		$attrs = $raw['attrs'] ?? array();
		if ( ! is_array( $attrs ) ) {
			return Support::error( 'bad_block', __( 'attrs must be an object.', 'site-switchboard' ) );
		}
		$html   = (string) ( $raw['innerHTML'] ?? '' );
		$inner  = array();
		foreach ( (array) ( $raw['innerBlocks'] ?? array() ) as $child ) {
			$built = self::build( $child );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			$inner[] = $built;
		}
		if ( array() === $inner ) {
			$content = array( $html );
		} else {
			$content = $raw['innerContent'] ?? null;
			if ( ! is_array( $content ) || count( array_filter( $content, 'is_null' ) ) !== count( $inner ) ) {
				return Support::error( 'bad_block', __( 'A block with innerBlocks needs innerContent with one null for each inner block.', 'site-switchboard' ) );
			}
		}
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $inner,
			'innerHTML'    => implode( '', array_filter( $content, 'is_string' ) ),
			'innerContent' => array_values( $content ),
		);
	}

	/**
	 * The post's blocks as update-post-blocks would leave them.
	 *
	 * @param array<string,mixed> $input
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public static function proposed( \WP_Post $post, array $input ) {
		$replace_all = array_key_exists( 'blocks', $input );
		$path        = self::clean_path( $input['path'] ?? null );
		if ( ( null !== $path ) === $replace_all || ( null !== $path && ! isset( $input['block'] ) ) ) {
			return Support::error( 'bad_request', __( 'Pass either blocks, or path together with block.', 'site-switchboard' ) );
		}

		$blocks = parse_blocks( $post->post_content );
		if ( $replace_all ) {
			$new_list = array();
			foreach ( (array) $input['blocks'] as $raw ) {
				$built = self::build( $raw );
				if ( is_wp_error( $built ) ) {
					return $built;
				}
				$new_list[] = $built;
			}
			$blocks = $new_list;
		} else {
			$built = self::build( $input['block'] );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			if ( ! self::put( $blocks, $path, $built ) ) {
				return Support::error( 'bad_path', __( 'No block at that path.', 'site-switchboard' ), 404 );
			}
		}

		return $blocks;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = Support::arr( $input );
		$post  = Posts::allowed_post( (int) ( $input['post_id'] ?? 0 ) );
		if ( null === $post ) {
			return Support::not_found( 'post' );
		}
		$blocks = self::proposed( $post, $input );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		$replace_all = array_key_exists( 'blocks', $input );

		$content = serialize_blocks( $blocks );
		if ( Redact::adds_masked( $content, $post->post_content ) ) {
			return Redact::masked_write_error();
		}
		if ( ! BlockMarkup::change_ok( $post->post_content, $content ) ) {
			return Support::error( 'breaks_blocks', __( 'That would break the block markup, so nothing was changed.', 'site-switchboard' ) );
		}

		return Write::post(
			'update-post-blocks',
			$input,
			$replace_all || UpdatePost::is_destructive( $post, array() ),
			static function ( \WP_Post $post ) use ( $content, $blocks ) {
				$result = wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $content ) ), true );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return array( 'blocks' => count( $blocks ) );
			}
		);
	}
}
