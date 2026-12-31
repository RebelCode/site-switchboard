<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Safety\Journal;

defined( 'ABSPATH' ) || exit;

final class Templates {

	private const TYPES = array(
		'template'      => 'wp_template',
		'template_part' => 'wp_template_part',
	);

	public static function supported(): bool {
		return current_theme_supports( 'block-templates' ) || current_theme_supports( 'block-template-parts' ) || wp_is_block_theme();
	}

	private static function supports( string $kind ): bool {
		return wp_is_block_theme() || current_theme_supports( 'template_part' === $kind ? 'block-template-parts' : 'block-templates' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		return current_user_can( 'edit_theme_options' ) && self::supported();
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$kind   = array(
			'type'        => 'string',
			'enum'        => array_keys( self::TYPES ),
			'description' => __( '"template" (the default) or "template_part", such as a header or footer.', 'site-switchboard' ),
		);
		$fields = array(
			'content'     => array(
				'type'        => 'string',
				'description' => __( 'The complete new block markup.', 'site-switchboard' ),
			),
			'title'       => array( 'type' => 'string' ),
			'description' => array( 'type' => 'string' ),
		);
		$id     = array(
			'type'        => 'string',
			'description' => __( 'Template ID as returned by get-templates, for example theme//single.', 'site-switchboard' ),
		);

		return array(
			'api_version' => 1,
			'label'       => __( 'Block templates', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'Templates and template parts of the active theme. Listed when the theme supports block templates.', 'site-switchboard' ),
			'requires'    => array( 'detect' => array( __CLASS__, 'supported' ) ),
			'tags'        => array( 'design' ),
			'restore'     => array(
				'template' => array(
					'restore'  => array( __CLASS__, 'restore' ),
					'snapshot' => array( __CLASS__, 'current' ),
				),
			),
			'abilities'   => array(
				'get-templates'   => array(
					'label'       => __( 'Get templates', 'site-switchboard' ),
					'description' => __( 'List the templates or template parts of the active theme, or read one with its block markup and version when you pass id. source is "theme" for an untouched theme file and "custom" for a saved copy.', 'site-switchboard' ),
					'input'       => array(
						'kind' => $kind,
						'id'   => $id,
					),
					'execute'     => array( __CLASS__, 'get' ),
					'permission'  => array( __CLASS__, 'can_edit' ),
					'risk'        => 'read',
					'idempotent'  => true,
				),
				'update-template' => array(
					'label'          => __( 'Update template', 'site-switchboard' ),
					'description'    => __( 'Change a template or template part. It changes what every visitor sees, so it always waits for the site owner\'s approval. Changing a theme file saves a customised copy and leaves the file alone; undo removes the copy. Pass expected (the version from get-templates).', 'site-switchboard' ),
					'input'          => array_merge(
						array(
							'kind' => $kind,
							'id'   => $id,
						),
						$fields
					),
					'required'       => array( 'id' ),
					'write'          => array( __CLASS__, 'plan_update' ),
					'preview'        => array( __CLASS__, 'preview_update' ),
					'state_version'  => array( __CLASS__, 'state' ),
					'permission'     => array( __CLASS__, 'can_edit' ),
					'risk'           => 'destructive',
					'always_approve' => true,
					'object_type'    => 'template',
					'versioned'      => true,
					'idempotent'     => true,
				),
				'create-template' => array(
					'label'          => __( 'Create template', 'site-switchboard' ),
					'description'    => __( 'Add a template or template part to the active theme. A template whose slug WordPress looks for, such as "single" or "page-about", takes over those pages, so it always waits for the site owner\'s approval.', 'site-switchboard' ),
					'input'          => array_merge(
						array(
							'kind' => $kind,
							'slug' => array( 'type' => 'string' ),
							'area' => array(
								'type'        => 'string',
								'description' => __( 'For a template part: header, footer or uncategorized (the default).', 'site-switchboard' ),
							),
						),
						$fields
					),
					'required'       => array( 'slug', 'content' ),
					'write'          => array( __CLASS__, 'plan_create' ),
					'preview'        => array( __CLASS__, 'preview_create' ),
					'permission'     => array( __CLASS__, 'can_edit' ),
					'risk'           => 'destructive',
					'always_approve' => true,
					'object_type'    => 'template',
				),
			),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function kind( array $input ): string {
		$kind = (string) ( $input['kind'] ?? 'template' );
		return isset( self::TYPES[ $kind ] ) && self::supports( $kind ) ? $kind : '';
	}

	/**
	 * A template of the active theme, saved or from a file.
	 */
	private static function find( string $id, string $kind ): ?\WP_Block_Template {
		$parts = explode( '//', $id );
		if ( '' === $kind || 2 !== count( $parts ) || get_stylesheet() !== $parts[0] ) {
			return null;
		}
		$found = get_block_template( $id, self::TYPES[ $kind ] );
		return $found instanceof \WP_Block_Template ? $found : null;
	}

	private static function version( \WP_Block_Template $template ): string {
		return Write::hash( array( $template->id, $template->source, $template->content, $template->title, $template->description ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function row( \WP_Block_Template $template ): array {
		$row = array(
			'id'             => $template->id,
			'slug'           => $template->slug,
			'title'          => (string) $template->title,
			'description'    => (string) $template->description,
			'source'         => $template->source,
			'has_theme_file' => (bool) $template->has_theme_file,
			'version'        => self::version( $template ),
		);
		if ( 'wp_template_part' === $template->type ) {
			$row['area'] = (string) $template->area;
		}
		return (array) Redact::personal( $row, array(), true );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = Support::arr( $input );
		$kind  = self::kind( $input );
		if ( '' === $kind ) {
			return self::unsupported();
		}
		if ( ! empty( $input['id'] ) ) {
			$template = self::find( (string) $input['id'], $kind );
			if ( null === $template ) {
				return Support::not_found( 'template' );
			}
			return array_merge( self::row( $template ), array( 'content' => Redact::personal( (string) $template->content, array(), true ) ) );
		}
		$items = array_map( array( __CLASS__, 'row' ), get_block_templates( array(), self::TYPES[ $kind ] ) );
		return array(
			'items' => array_values( $items ),
			'total' => count( $items ),
		);
	}

	private static function unsupported(): \WP_Error {
		return Support::error( 'unsupported', __( 'The active theme does not support that kind of template.', 'site-switchboard' ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{template:\WP_Block_Template,kind:string,content:string,title:string,description:string,removed:bool}|\WP_Error
	 */
	private static function resolve_update( array $input ) {
		$kind = self::kind( $input );
		if ( '' === $kind ) {
			return self::unsupported();
		}
		$template = self::find( (string) ( $input['id'] ?? '' ), $kind );
		if ( null === $template ) {
			return Support::not_found( 'template' );
		}
		$wanted  = array_key_exists( 'content', $input ) ? (string) $input['content'] : (string) $template->content;
		$content = TemplateMarkup::allowed( (string) $template->content, $wanted );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$title       = array_key_exists( 'title', $input ) ? sanitize_text_field( (string) $input['title'] ) : (string) $template->title;
		$description = array_key_exists( 'description', $input ) ? sanitize_textarea_field( (string) $input['description'] ) : (string) $template->description;
		if ( $content === (string) $template->content && $title === (string) $template->title && $description === (string) $template->description ) {
			return Support::error( 'nothing_to_change', __( 'The template already is like that, so nothing was changed.', 'site-switchboard' ) );
		}
		if ( Redact::adds_masked( $content, (string) $template->content ) || Redact::adds_masked( $title, (string) $template->title ) || Redact::adds_masked( $description, (string) $template->description ) ) {
			return Redact::masked_write_error();
		}
		if ( ! BlockMarkup::change_ok( (string) $template->content, $content ) ) {
			return Support::error( 'breaks_blocks', __( 'That would break the block markup, so nothing was changed.', 'site-switchboard' ) );
		}
		return array(
			'template'    => $template,
			'kind'        => $kind,
			'content'     => $content,
			'title'       => $title,
			'description' => $description,
			'removed'     => $content !== $wanted,
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function resolve_create( array $input ) {
		$kind = self::kind( $input );
		if ( '' === $kind ) {
			return self::unsupported();
		}
		$slug = sanitize_title( (string) ( $input['slug'] ?? '' ) );
		if ( '' === $slug || $slug !== (string) $input['slug'] ) {
			return Support::error( 'bad_slug', __( 'The slug may use lowercase letters, numbers and hyphens.', 'site-switchboard' ) );
		}
		$id = get_stylesheet() . '//' . $slug;
		if ( null !== self::find( $id, $kind ) ) {
			return Support::error( 'template_exists', __( 'A template with that slug already exists. Change it with update-template.', 'site-switchboard' ), 409 );
		}
		$area = (string) ( $input['area'] ?? WP_TEMPLATE_PART_AREA_UNCATEGORIZED );
		if ( 'template_part' === $kind && ! in_array( $area, array_column( get_allowed_block_template_part_areas(), 'area' ), true ) ) {
			return Support::error( 'bad_value', __( 'That is not a template part area of this site.', 'site-switchboard' ) );
		}
		$wanted  = (string) ( $input['content'] ?? '' );
		$content = TemplateMarkup::allowed( '', $wanted );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		if ( Redact::adds_masked( $content, '' ) ) {
			return Redact::masked_write_error();
		}
		if ( ! BlockMarkup::is_valid( $content ) ) {
			return Support::error( 'breaks_blocks', __( 'That would break the block markup, so nothing was changed.', 'site-switchboard' ) );
		}
		$known = get_default_block_template_types()[ $slug ]['title'] ?? $slug;
		return array(
			'id'          => $id,
			'slug'        => $slug,
			'kind'        => $kind,
			'area'        => $area,
			'content'     => $content,
			'title'       => sanitize_text_field( (string) ( $input['title'] ?? $known ) ),
			'description' => sanitize_textarea_field( (string) ( $input['description'] ?? '' ) ),
			'removed'     => $content !== $wanted,
		);
	}

	/**
	 * The saved copy of a template, or null while only a theme file, or nothing, exists.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function snapshot( string $id, string $type ): ?array {
		$template = get_block_template( $id, $type );
		$post     = $template && $template->wp_id ? get_post( $template->wp_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		return array(
			'post_id'     => $post->ID,
			'title'       => $post->post_title,
			'content'     => $post->post_content,
			'description' => $post->post_excerpt,
			'status'      => $post->post_status,
		);
	}

	/**
	 * What the active theme's own file holds for a template now.
	 *
	 * @return array{title:string,content:string,description:string}|null
	 */
	public static function theme_file( string $object_id ): ?array {
		list( $type, $id ) = self::parse_object_id( $object_id );
		if ( ! in_array( $type, self::TYPES, true ) || 0 !== strpos( $id, get_stylesheet() . '//' ) ) {
			return null;
		}
		$file = get_block_file_template( $id, $type );
		return $file instanceof \WP_Block_Template ? array(
			'title'       => (string) $file->title,
			'content'     => (string) $file->content,
			'description' => (string) $file->description,
		) : null;
	}

	/**
	 * Journal object IDs are "post_type|theme//slug".
	 *
	 * @return array{0:string,1:string}
	 */
	private static function parse_object_id( string $object_id ): array {
		$parts = explode( '|', $object_id, 2 );
		return array( $parts[0], $parts[1] ?? '' );
	}

	/**
	 * @return array<string,mixed>|null|false
	 */
	public static function current( string $object_id ) {
		list( $type, $id ) = self::parse_object_id( $object_id );
		return in_array( $type, self::TYPES, true ) ? self::snapshot( $id, $type ) : false;
	}

	/**
	 * @param mixed $before
	 */
	public static function restore( string $object_id, $before ): bool {
		list( $type, $id ) = self::parse_object_id( $object_id );
		if ( ! in_array( $type, self::TYPES, true ) || 0 !== strpos( $id, get_stylesheet() . '//' ) ) {
			return false;
		}
		$now = self::snapshot( $id, $type );
		if ( null === $before ) {
			return null === $now || (bool) wp_delete_post( $now['post_id'], true );
		}
		if ( ! is_array( $before ) || null === $now ) {
			return false;
		}
		if ( TemplateMarkup::allowed( (string) $now['content'], (string) $before['content'] ) !== (string) $before['content'] ) {
			return Journal::refuse( Journal::ERROR_CODE_NOT_ALLOWED );
		}
		// The rest of what an update checks. With raw HTML access the earlier state goes back as it was.
		if ( ! current_user_can( 'unfiltered_html' ) && (
			! BlockMarkup::change_ok( (string) $now['content'], (string) $before['content'] )
			|| ( $before['title'] !== $now['title'] && sanitize_text_field( (string) $before['title'] ) !== $before['title'] )
			|| ( $before['description'] !== $now['description'] && sanitize_textarea_field( (string) $before['description'] ) !== $before['description'] )
		) ) {
			return Journal::refuse( Journal::ERROR_CODE_NOT_ALLOWED );
		}
		$result = RawSave::run(
			static function () use ( $before, $now ) {
				return wp_update_post(
					wp_slash(
						array(
							'ID'           => $now['post_id'],
							'post_title'   => (string) $before['title'],
							'post_content' => (string) $before['content'],
							'post_excerpt' => (string) $before['description'],
							'post_status'  => (string) $before['status'],
						)
					),
					true
				);
			}
		);
		return ! is_wp_error( $result );
	}

	/**
	 * @param array<string,mixed>|null $input
	 */
	public static function state( $input = null ): string {
		$input    = Support::arr( $input );
		$template = self::find( (string) ( $input['id'] ?? '' ), self::kind( $input ) );
		return null === $template ? '' : self::version( $template );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_update( array $input ) {
		$change = self::resolve_update( $input );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$template = $change['template'];
		$type     = self::TYPES[ $change['kind'] ];
		$id       = $template->id;
		return array(
			'id'       => $type . '|' . $id,
			'snapshot' => static function () use ( $id, $type ) {
				return self::snapshot( $id, $type );
			},
			'version'  => static function () use ( $id, $type ) {
				$now = get_block_template( $id, $type );
				return $now ? self::version( $now ) : '';
			},
			'current'  => static function () use ( $id, $type ) {
				$now = get_block_template( $id, $type );
				return $now ? self::row( $now ) : array();
			},
			'mutate'   => static function () use ( $change, $template, $type ) {
				$postarr = array(
					'post_type'    => $type,
					'post_status'  => 'publish',
					'post_name'    => $template->slug,
					'post_title'   => $change['title'],
					'post_content' => $change['content'],
					'post_excerpt' => $change['description'],
				);
				// The markup was checked above; core's filters would rewrite what the change never touched.
				$saved = RawSave::run(
					static function () use ( $postarr, $change, $template, $type ) {
						if ( ! $template->wp_id ) {
							return self::insert( $postarr, $template->theme, 'wp_template_part' === $type ? (string) $template->area : '', (string) $template->source );
						}
						if ( $change['content'] === (string) $template->content ) {
							unset( $postarr['post_content'] );
						}
						return wp_update_post( wp_slash( array_merge( $postarr, array( 'ID' => $template->wp_id ) ) ), true );
					}
				);
				return is_wp_error( $saved ) ? $saved : array(
					'id'             => $template->id,
					'copy_created'   => ! $template->wp_id,
					'markup_removed' => $change['removed'],
				);
			},
		);
	}

	/**
	 * @param array<string,mixed> $postarr
	 * @return int|\WP_Error
	 */
	private static function insert( array $postarr, string $theme, string $area, string $origin ) {
		$postarr['tax_input'] = array( 'wp_theme' => array( $theme ) );
		if ( '' !== $area ) {
			$postarr['tax_input']['wp_template_part_area'] = array( $area );
		}
		if ( '' !== $origin ) {
			$postarr['meta_input'] = array( 'origin' => $origin );
		}
		$id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		foreach ( $postarr['tax_input'] as $taxonomy => $terms ) {
			wp_set_object_terms( $id, $terms, $taxonomy );
		}
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_create( array $input ) {
		$change = self::resolve_create( $input );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$type = self::TYPES[ $change['kind'] ];
		$id   = $change['id'];
		return array(
			'id'       => $type . '|' . $id,
			'snapshot' => static function () use ( $id, $type ) {
				return self::snapshot( $id, $type );
			},
			'mutate'   => static function () use ( $change, $type ) {
				$saved = RawSave::run(
					static function () use ( $change, $type ) {
						return self::insert(
							array(
								'post_type'    => $type,
								'post_status'  => 'publish',
								'post_name'    => $change['slug'],
								'post_title'   => $change['title'],
								'post_content' => $change['content'],
								'post_excerpt' => $change['description'],
							),
							get_stylesheet(),
							'wp_template_part' === $type ? $change['area'] : '',
							''
						);
					}
				);
				return is_wp_error( $saved ) ? $saved : array(
					'id'             => $change['id'],
					'markup_removed' => $change['removed'],
					'version'        => self::version( get_block_template( $change['id'], $type ) ),
				);
			},
		);
	}

	/**
	 * Where visitors see a template or part, in words.
	 */
	private static function where( string $slug, string $kind ): string {
		if ( 'template' === $kind ) {
			$known = get_default_block_template_types()[ $slug ]['description'] ?? '';
			/* translators: %s: what the template is used for */
			return '' === $known ? __( 'Every page that uses this template.', 'site-switchboard' ) : sprintf( __( 'Every page that uses this template. %s', 'site-switchboard' ), $known );
		}
		$used = array();
		foreach ( get_block_templates( array(), 'wp_template' ) as $template ) {
			$seen = array();
			if ( self::shows_part( parse_blocks( (string) $template->content ), $slug, $seen ) ) {
				$used[] = (string) $template->title;
			}
		}
		if ( ! $used ) {
			return __( 'Every page that shows this part. No template of the theme uses it now.', 'site-switchboard' );
		}
		/* translators: %s: template names */
		return sprintf( __( 'Every page that shows this part, in these templates: %s', 'site-switchboard' ), implode( ', ', array_slice( $used, 0, 10 ) ) );
	}

	/**
	 * Whether these blocks show the part, themselves or through another part or
	 * a pattern.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<string,true>             $seen Parts and patterns already read, so a loop ends.
	 */
	private static function shows_part( array $blocks, string $slug, array &$seen ): bool {
		foreach ( $blocks as $block ) {
			$attrs = $block['attrs'];
			$key   = '';
			if ( 'core/template-part' === $block['blockName'] && get_stylesheet() === ( $attrs['theme'] ?? get_stylesheet() ) ) {
				if ( ( $attrs['slug'] ?? '' ) === $slug ) {
					return true;
				}
				$key = 'part ' . ( $attrs['slug'] ?? '' );
			} elseif ( 'core/pattern' === $block['blockName'] ) {
				$key = 'pattern ' . ( $attrs['slug'] ?? '' );
			} elseif ( 'core/block' === $block['blockName'] ) {
				$key = 'block ' . (int) ( $attrs['ref'] ?? 0 );
			}
			if ( '' !== $key && ! isset( $seen[ $key ] ) ) {
				$seen[ $key ]        = true;
				list( $from, $name ) = explode( ' ', $key, 2 );
				if ( 'part' === $from ) {
					$content = get_block_template( get_stylesheet() . '//' . $name, 'wp_template_part' )->content ?? '';
				} elseif ( 'pattern' === $from ) {
					$content = \WP_Block_Patterns_Registry::get_instance()->get_registered( $name )['content'] ?? '';
				} else {
					$post    = get_post( (int) $name );
					$content = $post && 'wp_block' === $post->post_type ? $post->post_content : '';
				}
				if ( self::shows_part( parse_blocks( (string) $content ), $slug, $seen ) ) {
					return true;
				}
			}
			if ( self::shows_part( $block['innerBlocks'], $slug, $seen ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $change
	 * @param array<int,array{0:string,1:string}> $facts
	 * @param array<int,string> $sections
	 * @return array<string,mixed>
	 */
	private static function preview( string $title, array $change, string $slug, array $facts, array $sections ): array {
		$facts = array_merge(
			array(
				array( __( 'Where visitors see it', 'site-switchboard' ), self::where( $slug, $change['kind'] ) ),
				array( __( 'When', 'site-switchboard' ), __( 'As soon as the change is made.', 'site-switchboard' ) ),
			),
			$facts
		);
		if ( $change['removed'] ) {
			$facts[] = array( __( 'Removed markup', 'site-switchboard' ), __( 'This connection cannot save raw HTML, so scripts and other unsafe markup are taken out of what it adds.', 'site-switchboard' ) );
		}
		return array(
			'kind'  => 'template',
			'title' => $title,
			'facts' => $facts,
			// Only the approval screen shows this, to the owner; the agent gets the title and facts.
			'code'  => ChangeText::join( $sections ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_update( array $input ): ?array {
		$change = self::resolve_update( $input );
		if ( is_wp_error( $change ) ) {
			return null;
		}
		$template = $change['template'];
		$facts    = array(
			array(
				__( 'Theme file', 'site-switchboard' ),
				$template->wp_id
					? __( 'The saved copy is changed.', 'site-switchboard' )
					: __( 'A customised copy is created and the theme file stays as it is. Undo removes the copy.', 'site-switchboard' ),
			),
			array(
				__( 'Size', 'site-switchboard' ),
				/* translators: 1: characters before, 2: characters after */
				sprintf( __( '%1$d characters of markup become %2$d.', 'site-switchboard' ), mb_strlen( (string) $template->content ), mb_strlen( $change['content'] ) ),
			),
		);
		if ( $change['title'] !== (string) $template->title ) {
			$facts[] = array( __( 'New name', 'site-switchboard' ), $change['title'] );
		}
		$sections = array();
		foreach ( array( 'title', 'description', 'content' ) as $field ) {
			if ( $change[ $field ] !== (string) $template->$field ) {
				$sections[] = ChangeText::section( $field, (string) $template->$field, $change[ $field ] );
			}
		}
		return self::preview(
			/* translators: %s: template name */
			sprintf( 'template' === $change['kind'] ? __( 'Change the "%s" template', 'site-switchboard' ) : __( 'Change the "%s" template part', 'site-switchboard' ), $template->title ),
			$change,
			$template->slug,
			$facts,
			$sections
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_create( array $input ): ?array {
		$change = self::resolve_create( $input );
		if ( is_wp_error( $change ) ) {
			return null;
		}
		$facts    = array( array( __( 'Slug', 'site-switchboard' ), $change['slug'] ) );
		$sections = array( ChangeText::section( 'title', null, $change['title'] ) );
		if ( 'template_part' === $change['kind'] ) {
			$facts[] = array( __( 'Area', 'site-switchboard' ), (string) array_column( get_allowed_block_template_part_areas(), 'label', 'area' )[ $change['area'] ] );
		}
		if ( '' !== $change['description'] ) {
			$sections[] = ChangeText::section( 'description', null, $change['description'] );
		}
		$sections[] = ChangeText::section( 'content', null, $change['content'] );
		return self::preview(
			/* translators: %s: template name */
			sprintf( 'template' === $change['kind'] ? __( 'Add a "%s" template', 'site-switchboard' ) : __( 'Add a "%s" template part', 'site-switchboard' ), $change['title'] ),
			$change,
			$change['slug'],
			$facts,
			$sections
		);
	}
}
