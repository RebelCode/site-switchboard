<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use Elementor\Core\Base\Document;
use Elementor\Core\Files\CSS\Post as PostCss;
use Elementor\Core\Kits\Documents\Kit;
use Elementor\Core\Settings\Manager as SettingsManager;
use Elementor\Core\Settings\Page\Manager as PageSettings;
use Elementor\Plugin;
use Elementor\TemplateLibrary\Source_Local;
use RebelCode\SiteSwitchboard\Abilities\Posts;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;
use RebelCode\SiteSwitchboard\Abilities\UpdatePost;
use RebelCode\SiteSwitchboard\Abilities\Write;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Safety\Journal;
use RebelCode\SiteSwitchboard\Safety\ObjectLock;

defined( 'ABSPATH' ) || exit;

final class Elementor {

	public const PAGE_TYPE = 'elementor_page';
	public const KIT_TYPE  = 'elementor_kit';

	/** Meta query for posts built with Elementor, leaving out site styles. */
	public const BUILT = array(
		array(
			'key'   => Document::BUILT_WITH_ELEMENTOR_META_KEY,
			'value' => 'builder',
		),
		array(
			'relation' => 'OR',
			array(
				'key'     => Document::TYPE_META_KEY,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => Document::TYPE_META_KEY,
				'value'   => 'kit',
				'compare' => '!=',
			),
		),
	);

	private const CACHES         = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_markdown_cache', '_elementor_oembed_cache' );
	/** Fields with their own line on a card. */
	private const NAMED          = array( '_elementor_edit_mode', '_elementor_data', '_elementor_page_settings' );
	/** Written by Elementor on each save, and no part of the design. */
	private const RECORDS        = array( '_elementor_version', '_elementor_pro_version', '_elementor_controls_usage' );
	/** Counts visitors' clicks on a floating button. */
	private const CLICKS         = '_elementor_click_tracking';
	/** Settings names Elementor keeps elsewhere, in the post itself, and takes out of the stored settings. */
	private const STORED_APART   = array( 'id', 'post_title', 'post_status', 'template', 'post_excerpt', 'post_featured_image', 'menu_order', 'comment_status' );
	private const MAX_OPERATIONS = 50;
	private const LONG_TEXT      = 1500;
	private const NAMED_TEXT     = 20000;
	private const MAX_OPTIONS    = 40;

	public static function active(): bool {
		return did_action( 'elementor/loaded' ) && class_exists( Plugin::class ) && isset( Plugin::$instance->documents, Plugin::$instance->widgets_manager, Plugin::$instance->kits_manager );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function pack(): array {
		$post_id    = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'ID of the page, post or template.', 'site-switchboard' ),
		);
		$element_id = array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 60,
		);
		$paging     = Support::list_props();
		unset( $paging['fields'] );

		return array(
			'api_version' => 1,
			'label'       => __( 'Elementor', 'site-switchboard' ),
			'version'     => SITE_SWITCHBOARD_VERSION,
			'description' => __( 'Read and change pages and templates built with Elementor: their elements, layout and page settings, and the site\'s Elementor colours and fonts. Every change can be undone exactly. Changing site colours or fonts always waits for the site owner\'s approval.', 'site-switchboard' ),
			'requires'    => array(
				'plugin' => array( 'elementor/elementor.php' ),
				'name'   => 'Elementor',
				'detect' => array( __CLASS__, 'active' ),
			),
			'skills'      => array(
				__( 'Pages built with Elementor keep their content in elements, so use these tools instead of update-post for them. Start with list-elementor-pages, then get-elementor-page for an outline with element ids, and get-elementor-element for one element\'s settings. Before setting something for the first time, look up its name and accepted values with get-elementor-widget. Put related changes in one update-elementor-page call: its operations run in order, are approved together and undone together. Pass the version you read as expected. Layouts are either section > column > widget or container > widget; a widget always needs a column or container as its parent. Settings ending in _tablet or _mobile apply to that screen size. For an image or other file, pass the id of a media library item; its address is filled in. Prefer site colours and fonts through __globals__ over fixed values, so the page follows the site\'s style. update-elementor-kit changes every page that uses those colours and fonts, so only use it when the user asks for a site-wide change. HTML widgets, custom CSS and dynamic tags may be refused for this connection.', 'site-switchboard' ),
			),
			'restore'     => array(
				self::PAGE_TYPE => array(
					'restore'  => array( __CLASS__, 'restore' ),
					'snapshot' => array( __CLASS__, 'snapshot' ),
				),
				self::KIT_TYPE  => array(
					'restore'  => array( ElementorKit::class, 'restore' ),
					'snapshot' => array( __CLASS__, 'snapshot' ),
				),
			),
			'abilities'   => array_merge(
				array(
					'list-elementor-pages'           => array(
						'label'       => __( 'List Elementor pages', 'site-switchboard' ),
						'description' => __( 'List the pages and posts built with Elementor, or with kind set to templates the saved templates, newest change first. Filter by search, status or post_type.', 'site-switchboard' ),
						'input'       => array_merge(
							$paging,
							array(
								'kind'      => array(
									'type' => 'string',
									'enum' => array( 'pages', 'templates' ),
								),
								'search'    => array( 'type' => 'string' ),
								'status'    => array(
									'type' => 'string',
									'enum' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
								),
								'post_type' => array( 'type' => 'string' ),
							)
						),
						'execute'     => array( __CLASS__, 'list_pages' ),
						'permission'  => array( __CLASS__, 'can_read' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'get-elementor-page'             => array(
						'label'       => __( 'Get an Elementor page', 'site-switchboard' ),
						'description' => __( 'Outline of a page built with Elementor, in page order: each element\'s id, type, a short text, its parent, depth and number of children. Also returns the page settings (template, hide_title) and the version to pass as expected. Pass type (such as heading or button) or text to find elements. Long pages come in parts: use limit and page.', 'site-switchboard' ),
						'input'       => array(
							'post_id' => $post_id,
							'type'    => array(
								'type'        => 'string',
								'description' => __( 'Only elements of this type.', 'site-switchboard' ),
							),
							'text'    => array(
								'type'        => 'string',
								'minLength'   => 2,
								'description' => __( 'Only elements with this text somewhere in their settings.', 'site-switchboard' ),
							),
							'limit'   => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 200,
								'description' => __( 'Elements per part. Default 100.', 'site-switchboard' ),
							),
							'page'    => $paging['page'],
						),
						'required'    => array( 'post_id' ),
						'execute'     => array( __CLASS__, 'get_page' ),
						'permission'  => array( Posts::class, 'can_edit' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'get-elementor-element'          => array(
						'label'       => __( 'Get an Elementor element', 'site-switchboard' ),
						'description' => __( 'The settings of one element on an Elementor page. Only settings that differ from their default are stored, so others are left out. Long texts are shortened and listed in shortened; pass their names in settings to get them whole. Secrets and contact details are masked.', 'site-switchboard' ),
						'input'       => array(
							'post_id'    => $post_id,
							'element_id' => $element_id,
							'settings'   => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'maxItems'    => 50,
								'description' => __( 'Only these settings, by name.', 'site-switchboard' ),
							),
						),
						'required'    => array( 'post_id', 'element_id' ),
						'execute'     => array( __CLASS__, 'get_element' ),
						'permission'  => array( Posts::class, 'can_edit' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'get-elementor-widget'           => array(
						'label'       => __( 'Get Elementor widget settings', 'site-switchboard' ),
						'description' => __( 'Without type, lists the widgets and layout elements this site has. With type, lists its settings: name, label, kind, default, accepted values, the fields of list items, and when a setting applies. Returns the content and layout settings unless you pass tab.', 'site-switchboard' ),
						'input'       => array(
							'type'   => array(
								'type'        => 'string',
								'description' => __( 'Widget type such as heading, or section, column or container.', 'site-switchboard' ),
							),
							'tab'    => array(
								'type' => 'string',
								'enum' => array( 'content', 'style', 'advanced', 'all' ),
							),
							'search' => array(
								'type'        => 'string',
								'description' => __( 'Only names or labels with this text.', 'site-switchboard' ),
							),
							'limit'  => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 200,
								'description' => __( 'Items per page. Default 80.', 'site-switchboard' ),
							),
							'page'   => $paging['page'],
						),
						'execute'     => array( __CLASS__, 'get_widget' ),
						'permission'  => array( __CLASS__, 'can_read' ),
						'risk'        => 'read',
						'idempotent'  => true,
					),
					'update-elementor-page'          => array(
						'label'         => __( 'Update an Elementor page', 'site-switchboard' ),
						'description'   => __( 'Change the elements of an Elementor page with a list of operations that run in order and are approved, saved and undone as one change. update merges settings into an element: null removes a setting, an object is merged, a list replaces the old one, and items of a list setting can be changed with an object of item _id to fields. add places a new widget, section, column or container; give it a ref and later operations can use "ref:NAME" as id or parent. move, duplicate and remove take an element with everything in it. If one operation is not possible, nothing is saved. Changes to a published page wait for approval like other edits to published content. Pass expected (the version from get-elementor-page).', 'site-switchboard' ),
						'input'         => array(
							'post_id'    => $post_id,
							'operations' => array(
								'type'     => 'array',
								'minItems' => 1,
								'maxItems' => self::MAX_OPERATIONS,
								'items'    => array(
									'type'                 => 'object',
									'properties'           => array(
										'op'       => array(
											'type' => 'string',
											'enum' => array( 'update', 'add', 'move', 'duplicate', 'remove' ),
										),
										'id'       => array_merge( $element_id, array( 'description' => __( 'The element to change. Not for add.', 'site-switchboard' ) ) ),
										'type'     => array(
											'type'        => 'string',
											'description' => __( 'For add: widget type, or section, column or container.', 'site-switchboard' ),
										),
										'settings' => array(
											'type'        => 'object',
											'description' => __( 'For update and add: setting names and values.', 'site-switchboard' ),
										),
										'parent'   => array(
											'type'        => 'string',
											'description' => __( 'For add, move and duplicate: id of the element to put it in. Leave out for the top level, or, when duplicating, to stay beside the original.', 'site-switchboard' ),
										),
										'position' => array(
											'type'        => 'integer',
											'minimum'     => 0,
											'description' => __( 'Place among its siblings, 0 is first. Leave out for last. A move with only a position stays in the same parent.', 'site-switchboard' ),
										),
										'ref'      => array(
											'type'        => 'string',
											'pattern'     => '^[A-Za-z0-9_-]{1,40}$',
											'description' => __( 'A name for the new element.', 'site-switchboard' ),
										),
									),
									'required'             => array( 'op' ),
									'additionalProperties' => false,
								),
							),
						),
						'required'      => array( 'post_id', 'operations' ),
						'write'         => array( __CLASS__, 'plan_page' ),
						'preview'       => array( __CLASS__, 'preview_page' ),
						'state_version' => array( __CLASS__, 'page_state' ),
						'permission'    => array( Posts::class, 'can_edit' ),
						'risk'          => 'write',
						'object_type'   => self::PAGE_TYPE,
						'versioned'     => true,
					),
					'update-elementor-page-settings' => array(
						'label'         => __( 'Update Elementor page settings', 'site-switchboard' ),
						'description'   => __( 'Change the page template (one of available_templates from get-elementor-page, or default) and whether the page title is hidden. Changes to a published page wait for approval like other edits to published content. Pass expected (the version from get-elementor-page).', 'site-switchboard' ),
						'input'         => array(
							'post_id'    => $post_id,
							'template'   => array( 'type' => 'string' ),
							'hide_title' => array( 'type' => 'boolean' ),
						),
						'required'      => array( 'post_id' ),
						'write'         => array( __CLASS__, 'plan_settings' ),
						'preview'       => array( __CLASS__, 'preview_settings' ),
						'state_version' => array( __CLASS__, 'page_state' ),
						'permission'    => array( Posts::class, 'can_edit' ),
						'risk'          => 'write',
						'object_type'   => self::PAGE_TYPE,
						'idempotent'    => true,
						'versioned'     => true,
					),
				),
				ElementorKit::abilities()
			),
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_read( $input = null ): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * The Elementor document of a post the connection may edit.
	 *
	 * @return Document|\WP_Error
	 */
	private static function document( int $post_id ) {
		$post     = Posts::allowed_post( $post_id );
		$document = null !== $post ? Plugin::$instance->documents->get( $post_id, false ) : null;
		if ( ! $document instanceof Document || $document instanceof Kit || wp_is_post_revision( $post_id ) ) {
			return Support::not_found( 'post' );
		}
		if ( ! $document->is_built_with_elementor() ) {
			return Support::error( 'not_elementor', __( 'That post is not built with Elementor. List the ones that are with list-elementor-pages.', 'site-switchboard' ), 409 );
		}
		return self::denied( $document ) ?? $document;
	}

	/**
	 * Elementor's own rules on who may use it, applied to the user and to the
	 * connection's role limit.
	 */
	public static function denied( Document $document ): ?\WP_Error {
		$role     = RoleCeiling::active_role();
		$excluded = '' !== $role && in_array( $role, (array) get_option( 'elementor_exclude_user_roles', array() ), true );
		if ( $excluded || ! $document->is_editable_by_current_user() ) {
			return Support::error( 'elementor_denied', __( 'Elementor is not open to this user or connection for that post.', 'site-switchboard' ), 403 );
		}
		return null;
	}

	/**
	 * Whether Elementor's role settings limit the user, or the connection's
	 * role limit, to content without design.
	 */
	public static function content_only(): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor's own filter, the only place it lists these.
		$limits = (array) apply_filters( 'elementor/editor/user/restrictions', array() );
		foreach ( array_merge( (array) wp_get_current_user()->roles, array( RoleCeiling::active_role() ) ) as $role ) {
			if ( in_array( 'design', (array) ( $limits[ $role ] ?? array() ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function page_settings( int $id ): array {
		$settings = get_post_meta( $id, PageSettings::META_KEY, true );
		return is_array( $settings ) ? $settings : array();
	}

	public static function version( int $id ): string {
		$post = get_post( $id );
		return $post instanceof \WP_Post
			? Write::hash( array( $post->post_modified_gmt, $post->post_status, $post->post_title, get_post_meta( $id, Document::ELEMENTOR_DATA_META_KEY, true ), self::page_settings( $id ), (string) get_post_meta( $id, '_wp_page_template', true ) ) )
			: '';
	}

	/**
	 * What an approval is bound to: the page as the approver saw it.
	 *
	 * @param mixed $input
	 */
	public static function page_state( $input = null ): string {
		$input   = Support::arr( $input );
		$id      = (int) ( $input['post_id'] ?? 0 );
		$version = self::version( $id );
		$calls   = Support::arr( $input['operations'] ?? null );
		$files   = ElementorMedia::addresses( array_column( $calls, 'settings' ) );
		$named   = array_map( 'strval', array_filter( array_column( $calls, 'id' ), 'is_scalar' ) );
		ElementorTree::walk(
			$named ? self::stored( $id ) : array(),
			static function ( array $element ) use ( &$files, $named ): void {
				if ( in_array( (string) ( $element['id'] ?? '' ), $named, true ) ) {
					$files += ElementorMedia::addresses( array( $element ) );
				}
			}
		);
		return '' === $version || ! $files ? $version : Write::hash( array( $version, $files ) );
	}

	/**
	 * Elementor's part of what an approval to restore a revision is bound to:
	 * every field a restore copies and the files in them, on the page and on
	 * the revision. What Elementor derives from them when a page is viewed
	 * is in no snapshot, and a visitor's click must not cancel an approval.
	 * Empty when Elementor is in use on neither.
	 */
	public static function revision_state( int $id, int $revision ): string {
		if ( null === self::revision_sides( $id, $revision ) ) {
			return '';
		}
		$held  = array();
		$files = array();
		foreach ( array( $id, $revision ) as $side ) {
			$fields = self::copied( Journal::snapshot_post( $side ) ?? array() );
			unset( $fields[ self::CLICKS ] );
			$held[] = $fields;
			$files += ElementorMedia::addresses( array( self::stored( $side ), self::page_settings( $side ), array( 'id' => (string) get_post_meta( $side, '_thumbnail_id', true ) ) ) );
		}
		return Write::hash( array( $held, $files ) );
	}

	/**
	 * A page now and as it will be once a revision is restored. Elementor
	 * copies the revision's design over the page's, and is turned on or off
	 * for the page to match the revision. Null when it is in use on neither.
	 *
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}|null
	 */
	private static function revision_sides( int $id, int $revision ): ?array {
		$now  = self::active() ? Journal::snapshot_post( $id ) : null;
		$kept = self::active() ? Journal::snapshot_post( $revision ) : null;
		if ( null === $now || null === $kept || ! ( self::is_built( $now ) || self::is_built( $kept ) ) ) {
			return null;
		}
		$then           = $now;
		$then['fields'] = array_intersect_key( $kept['fields'], array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) ) + $now['fields'];
		unset( $then['meta'][ Document::BUILT_WITH_ELEMENTOR_META_KEY ] );
		$then['meta'] = ( self::is_built( $kept ) ? self::copied( $kept ) : array() ) + $then['meta'];
		return array( $now, $then );
	}

	/**
	 * The fields Elementor copies between a page and its revisions.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	private static function copied( array $snapshot ): array {
		return array_filter(
			Support::arr( $snapshot['meta'] ?? null ),
			static function ( $key ): bool {
				return 0 === strpos( (string) $key, '_elementor' ) || in_array( $key, array( '_wp_page_template', '_thumbnail_id' ), true );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Elementor's fields apart from the design and page settings, such as
	 * where a template shows.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	private static function other_fields( array $snapshot ): array {
		$fields = array();
		foreach ( array_diff_key( self::copied( $snapshot ), array_flip( array_merge( self::NAMED, array( '_wp_page_template', '_thumbnail_id' ) ) ) ) as $key => $values ) {
			$fields[ $key ] = is_array( $values ) ? ( $values[0] ?? null ) : $values;
		}
		return $fields;
	}

	/**
	 * @param array<string,mixed> $snapshot
	 */
	private static function is_built( array $snapshot ): bool {
		return ! empty( $snapshot['meta'][ Document::BUILT_WITH_ELEMENTOR_META_KEY ][0] );
	}

	/**
	 * How restoring a revision is recorded: as a change of an Elementor page
	 * or of the site style when it touches their design, or as a change of a
	 * plain post. An error when the user or connection may not make it.
	 *
	 * @return string|\WP_Error
	 */
	public static function revision_type( int $id, int $revision ) {
		$sides = self::revision_sides( $id, $revision );
		if ( null === $sides ) {
			return 'post';
		}
		$document = Plugin::$instance->documents->get( $id, false );
		if ( ! $document instanceof Document ) {
			return Support::not_found( 'post' );
		}
		$denied = self::denied( $document );
		if ( $denied ) {
			return $denied;
		}
		$is_kit = $document instanceof Kit;
		if ( $is_kit && ! ElementorKit::can_update() ) {
			return Support::error( 'elementor_denied', __( 'This user or connection may not change the site\'s Elementor style.', 'site-switchboard' ), 403 );
		}
		$lost = self::lost( $id, $revision );
		if ( $lost ) {
			/* translators: %s: one or more parts, such as "the site's variables" */
			return Support::error( 'unreadable_revision', sprintf( __( 'Restoring this revision would lose %s: the copy Elementor kept can no longer be read once it is put back. Nothing was changed.', 'site-switchboard' ), implode( ', ', $lost ) ), 409 );
		}
		if ( self::content_only() ) {
			$seen = array_map( array( __CLASS__, 'seen' ), $sides );
			$records = array_flip( array_merge( self::RECORDS, array( self::CLICKS ) ) );
			$fields  = array( array_diff_key( self::other_fields( $sides[0] ), $records ), array_diff_key( self::other_fields( $sides[1] ), $records ) );
			if ( self::is_built( $sides[0] ) !== self::is_built( $sides[1] ) || Write::exact( array( $seen[0]['settings'], $fields[0] ) ) !== Write::exact( array( $seen[1]['settings'], $fields[1] ) ) || ElementorTree::redesigns( $seen[0]['elements'], $seen[1]['elements'] ) ) {
				return ElementorTree::design_error();
			}
		}
		if ( self::brings_back_code( $id, $sides[1] ) ) {
			return Support::error( 'code_not_allowed', __( 'This revision holds code that is not on the page now, and this connection or its user may not place code on the site. Ask an administrator to restore it. Nothing was changed.', 'site-switchboard' ), 403 );
		}
		return $is_kit ? self::KIT_TYPE : self::PAGE_TYPE;
	}

	/**
	 * What a page would lose to a restore, in words. Elementor drops a layer
	 * of backslashes from every field it copies except the design, which
	 * breaks JSON with a double quote in a value.
	 *
	 * @return array<int,string>
	 */
	private static function lost( int $id, int $revision ): array {
		$kept = Journal::snapshot_post( $revision ) ?? array();
		$now  = self::copied( Journal::snapshot_post( $id ) ?? array() );
		$lost = array();
		foreach ( self::is_built( $kept ) ? self::copied( $kept ) : array() as $key => $values ) {
			$value = $values[0] ?? null;
			if ( ! is_string( $value ) || '' === $value || ! self::is_json( $now[ $key ][0] ?? null ) ) {
				continue;
			}
			if ( self::is_json( Document::ELEMENTOR_DATA_META_KEY === $key ? $value : wp_unslash( $value ) ) ) {
				continue;
			}
			$name = str_replace( '_elementor_', '', (string) $key );
			if ( 'data' === $name ) {
				$lost[] = __( 'the design of the page', 'site-switchboard' );
			} elseif ( 'global_variables' === $name ) {
				$lost[] = __( 'the site\'s variables', 'site-switchboard' );
			} elseif ( 0 === strpos( $name, 'global_class' ) ) {
				$lost[] = __( 'the site\'s classes', 'site-switchboard' );
			} else {
				$lost[] = '"' . ElementorSettings::label( array(), $name ) . '"';
			}
		}
		return array_values( array_unique( $lost ) );
	}

	/**
	 * Whether a stored field is a list or object in JSON.
	 *
	 * @param mixed $value
	 */
	private static function is_json( $value ): bool {
		return is_string( $value ) && is_array( json_decode( $value, true ) );
	}

	public static function revision_restored( int $id, string $type ): void {
		if ( 'post' !== $type ) {
			self::refresh( $id );
		}
		if ( self::KIT_TYPE === $type ) {
			ElementorKit::rebuild( $id );
		}
	}

	/**
	 * @return array<int,mixed>
	 */
	private static function stored( int $id ): array {
		return Support::arr( json_decode( (string) get_post_meta( $id, Document::ELEMENTOR_DATA_META_KEY, true ), true ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function snapshot( string $id ): ?array {
		return Journal::snapshot_post( (int) $id );
	}

	/**
	 * Puts a page back and has Elementor build its styles again.
	 *
	 * @param mixed $before
	 */
	public static function restore( string $id, $before ): bool {
		if ( ! is_array( $before ) || ! isset( $before['fields'] ) || ! get_post( (int) $id ) ) {
			return false;
		}
		if ( self::brings_back_code( (int) $id, $before ) ) {
			return Journal::refuse( Journal::ERROR_CODE_NOT_ALLOWED );
		}
		return self::write_back( (int) $id, $before );
	}

	/**
	 * @param array<string,mixed> $before
	 */
	private static function write_back( int $id, array $before ): bool {
		if ( ! Journal::restore_post_parts( $id, $before ) ) {
			return false;
		}
		self::refresh( $id );
		return true;
	}

	/**
	 * Whether putting a page back would add code that isn't there now and
	 * that the current user may not place. Code in a design that shows again
	 * because Elementor is turned back on for the page counts as added.
	 *
	 * @param array<string,mixed> $before
	 */
	private static function brings_back_code( int $id, array $before ): bool {
		if ( ! self::active() ) {
			return ! ElementorSettings::may_place_code();
		}
		$now  = Journal::snapshot_post( $id ) ?? array();
		$then = array( 'meta' => Support::arr( $before['meta'] ?? null ) + Support::arr( $now['meta'] ?? null ) );

		$controls = self::page_controls( Plugin::$instance->documents->get( $id, false ) );
		return self::adds( self::code_out_of_reach( $then, $controls ), self::is_built( $then ) && ! self::is_built( $now ) ? array() : self::code_out_of_reach( $now, $controls ) );
	}

	/**
	 * @param mixed $document
	 * @return array<string,array<string,mixed>>
	 */
	private static function page_controls( $document ): array {
		return $document instanceof Document ? ElementorSettings::controls_of( $document ) : array();
	}

	/**
	 * Whether one list of code holds more than another, a second copy of the
	 * same code included.
	 *
	 * @param array<int,string> $code
	 * @param array<int,string> $known
	 */
	private static function adds( array $code, array $known ): bool {
		$known = array_count_values( $known );
		foreach ( array_count_values( $code ) as $piece => $times ) {
			if ( $times > ( $known[ $piece ] ?? 0 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * All the code visitors get from a page: in its design, and in its own
	 * text.
	 *
	 * @param array<string,mixed>               $snapshot
	 * @param array<string,array<string,mixed>> $controls
	 * @return array<int,string>
	 */
	private static function code_on_page( array $snapshot, array $controls ): array {
		$text = ElementorSettings::code_in( '', array_intersect_key( Support::arr( $snapshot['fields'] ?? null ), array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) ) );
		return array_merge( self::is_built( $snapshot ) ? self::code_out_of_reach( $snapshot, $controls, true ) : array(), ...array_values( $text ) );
	}

	/**
	 * The code in a stored page that the current user may not place.
	 *
	 * @param array<string,mixed>               $snapshot
	 * @param array<string,array<string,mixed>> $controls Those of the page settings.
	 * @return array<int,string>
	 */
	private static function code_out_of_reach( array $snapshot, array $controls, bool $all = false ): array {
		$parts  = self::parts( $snapshot );
		$groups = array();
		if ( $all || ! ElementorSettings::may_place_code() ) {
			$groups   = ElementorSettings::code_in( '', $parts['settings'], $controls );
			$groups[] = ElementorParts::code_in_fields( self::other_fields( $snapshot ) );
		}
		ElementorTree::walk(
			$parts['elements'],
			static function ( array $element ) use ( &$groups, $all ): void {
				$name = ElementorTree::type_of( $element );
				if ( $all || ! ElementorSettings::may_place_code( $name ) ) {
					$groups = array_merge( array_values( $groups ), array_values( ElementorTree::code_in( $element ) ) );
				}
			}
		);
		return $groups ? array_merge( ...array_values( $groups ) ) : array();
	}

	/**
	 * The elements and page settings a snapshot holds.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array{elements:array<int,mixed>,settings:array<string,mixed>}
	 */
	private static function parts( array $snapshot ): array {
		$meta     = Support::arr( $snapshot['meta'] ?? null );
		$settings = Support::arr( $meta['_elementor_page_settings'][0] ?? null );
		if ( isset( $meta['_wp_page_template'][0] ) ) {
			$settings['template'] = $meta['_wp_page_template'][0];
		}
		return array(
			'elements' => Support::arr( json_decode( (string) ( $meta['_elementor_data'][0] ?? '' ), true ) ),
			'settings' => $settings,
		);
	}

	/**
	 * The parts visitors see: without Elementor turned on for the page, only
	 * its layout is left.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array{elements:array<int,mixed>,settings:array<string,mixed>}
	 */
	private static function seen( array $snapshot ): array {
		$parts = self::parts( $snapshot );
		if ( ! self::is_built( $snapshot ) ) {
			$parts = array(
				'elements' => array(),
				'settings' => array_intersect_key( $parts['settings'], array( 'template' => true ) ),
			);
		}
		$parts['settings'] += array( 'template' => 'default' );
		return $parts;
	}

	/**
	 * Drops what Elementor derived from a page, so the next view rebuilds it.
	 */
	private static function refresh( int $id ): void {
		foreach ( self::CACHES as $key ) {
			delete_post_meta( $id, $key );
		}
		if ( ! self::active() ) {
			return;
		}
		PostCss::create( $id )->delete();
		Plugin::$instance->documents->get( $id, false );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function list_pages( $input = null ) {
		$input                = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$templates            = 'templates' === ( $input['kind'] ?? 'pages' );
		$types                = $templates ? array( Source_Local::CPT ) : array_values( array_diff( get_post_types_by_support( 'elementor' ), array( Source_Local::CPT ) ) );
		if ( ! empty( $input['post_type'] ) ) {
			$types = array_intersect( $types, array( sanitize_key( (string) $input['post_type'] ) ) );
		}
		$types = array_values( array_filter( $types, array( Posts::class, 'type_allowed' ) ) );
		if ( ! $types ) {
			return Support::page_result( array(), 0, $limit, $page );
		}
		$search = trim( (string) ( $input['search'] ?? '' ) );
		if ( '' !== $search && Redact::refuses_search( $search ) ) {
			return Redact::search_refused_error();
		}
		$args = array(
			'post_type'      => $types,
			'post_status'    => $input['status'] ?? array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $limit,
			'paged'          => $page,
			'orderby'        => 'modified',
			'order'          => 'DESC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the marker Elementor itself uses, and the result is paged.
			'meta_query'     => self::BUILT,
		);
		if ( '' !== $search ) {
			$args['s']              = sanitize_text_field( $search );
			$args['search_columns'] = array( 'post_title' );
		}
		$query = Posts::editable_query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$row = Posts::row( $post, array( 'id', 'title', 'type', 'status', 'modified', 'link' ) );
			if ( $templates ) {
				$row['template_type'] = (string) get_post_meta( $post->ID, Document::TYPE_META_KEY, true );
			}
			$items[] = $row;
		}
		return Support::page_result( (array) Redact::personal( $items, array(), true ), (int) $query->found_posts, $limit, $page );
	}

	/**
	 * @return array<string,string> Template file => name.
	 */
	private static function templates( Document $document ): array {
		$post = $document->get_main_post();
		return array( 'default' => __( 'Default', 'site-switchboard' ) ) + array_map( 'strval', wp_get_theme()->get_page_templates( $post, $post->post_type ) );
	}

	private static function template( int $id ): string {
		$template = (string) get_post_meta( $id, '_wp_page_template', true );
		return '' === $template ? 'default' : $template;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_page( $input = null ) {
		$input    = Support::arr( $input );
		$id       = (int) ( $input['post_id'] ?? 0 );
		$document = self::document( $id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$type = (string) ( $input['type'] ?? '' );
		$text = trim( (string) ( $input['text'] ?? '' ) );
		if ( '' !== $text && Redact::refuses_search( $text ) ) {
			return Redact::search_refused_error();
		}
		$limit = max( 1, min( 200, (int) ( $input['limit'] ?? 100 ) ) );
		$page  = max( 1, (int) ( $input['page'] ?? 1 ) );
		$first = ( $page - 1 ) * $limit;
		$total = 0;
		$items = array();
		ElementorTree::walk(
			$document->get_elements_data(),
			static function ( array $element, ?array $parent, int $depth ) use ( $type, $text, $limit, $first, &$total, &$items ): void {
				$name = ElementorTree::type_of( $element );
				if ( '' !== $type && $type !== $name ) {
					return;
				}
				$settings = null;
				if ( '' !== $text ) {
					$settings = ElementorSettings::mask( Support::arr( $element['settings'] ?? null ) );
					if ( ! self::mentions( $settings, $text ) ) {
						return;
					}
				}
				$at = $total++;
				if ( $at < $first || $at >= $first + $limit ) {
					return;
				}
				$row     = array(
					'id'   => (string) ( $element['id'] ?? '' ),
					'type' => $name,
				);
				$excerpt = ElementorTree::excerpt( $settings ?? ElementorSettings::mask( Support::arr( $element['settings'] ?? null ) ) );
				if ( '' !== $excerpt ) {
					$row['text'] = $excerpt;
				}
				$row['parent'] = null === $parent ? null : (string) ( $parent['id'] ?? '' );
				$row['depth']  = $depth;
				$children      = count( Support::arr( $element['elements'] ?? null ) );
				if ( $children ) {
					$row['children'] = $children;
				}
				if ( null === ElementorSettings::type( $name ) ) {
					$row['missing'] = true;
				}
				$items[] = $row;
			}
		);
		$settings = self::page_settings( $id );
		return array_merge(
			array(
				'id'                  => $id,
				'title'               => Redact::personal( $document->get_main_post()->post_title, array(), true ),
				'status'              => $document->get_main_post()->post_status,
				'template'            => self::template( $id ),
				'hide_title'          => 'yes' === ( $settings['hide_title'] ?? '' ),
				'available_templates' => array_keys( self::templates( $document ) ),
				'version'             => self::version( $id ),
			),
			Support::page_result( $items, $total, $limit, $page )
		);
	}

	/**
	 * @param mixed $value
	 */
	private static function mentions( $value, string $text ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::mentions( $item, $text ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && ( false !== mb_stripos( $value, $text ) || false !== mb_stripos( Support::text( $value ), $text ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_element( $input = null ) {
		$input    = Support::arr( $input );
		$id       = (int) ( $input['post_id'] ?? 0 );
		$document = self::document( $id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$element = ( new ElementorTree( $document->get_elements_data() ) )->get( (string) ( $input['element_id'] ?? '' ) );
		if ( null === $element ) {
			return Support::error( 'unknown_element', __( 'There is no element with that id on this page.', 'site-switchboard' ), 404 );
		}
		$settings = ElementorSettings::mask( Support::arr( $element['settings'] ?? null ) );
		$named    = array_map( 'strval', Support::arr( $input['settings'] ?? null ) );
		if ( $named ) {
			$settings = array_intersect_key( $settings, array_flip( $named ) );
		}
		$cut      = array();
		$settings = ElementorSettings::trim_long( $settings, $named ? self::NAMED_TEXT : self::LONG_TEXT, $cut );
		$type     = ElementorSettings::type( ElementorTree::type_of( $element ) );
		$out      = array(
			'id'       => (string) $element['id'],
			'type'     => ElementorTree::type_of( $element ),
			'editable' => null !== $type && ! ElementorSettings::is_typed( $type ),
			'settings' => (object) $settings,
			'children' => array_map( 'strval', array_column( Support::arr( $element['elements'] ?? null ), 'id' ) ),
			'version'  => self::version( $id ),
		);
		if ( $cut ) {
			$out['shortened'] = $cut;
		}
		return $out;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_widget( $input = null ) {
		$input  = Support::arr( $input );
		$name   = (string) ( $input['type'] ?? '' );
		$search = trim( (string) ( $input['search'] ?? '' ) );
		$limit  = max( 1, min( 200, (int) ( $input['limit'] ?? 80 ) ) );
		$page   = max( 1, (int) ( $input['page'] ?? 1 ) );
		$found  = static function ( string $id, string $label ) use ( $search ): bool {
			return '' === $search || false !== mb_stripos( $id . ' ' . $label, $search );
		};
		$rows   = array();
		if ( '' === $name ) {
			foreach ( array_merge( Plugin::$instance->elements_manager->get_element_types(), Plugin::$instance->widgets_manager->get_widget_types() ) as $id => $type ) {
				$label = wp_strip_all_tags( (string) $type->get_title() );
				$shown = in_array( $id, array( 'section', 'column', 'container' ), true ) || ( is_callable( array( $type, 'show_in_panel' ) ) && $type->show_in_panel() );
				if ( '' === $label || ! $shown || ! $found( (string) $id, $label ) ) {
					continue;
				}
				$row = array(
					'type'  => (string) $id,
					'label' => $label,
				);
				if ( ElementorSettings::is_typed( $type ) || ElementorSettings::is_nested( (string) $id ) ) {
					$row['can_add'] = false;
				}
				$rows[] = $row;
			}
			return Support::page_result( array_slice( $rows, ( $page - 1 ) * $limit, $limit ), count( $rows ), $limit, $page );
		}

		$type = ElementorSettings::type( $name );
		if ( null === $type ) {
			return ElementorSettings::unknown_type( $name );
		}
		if ( ElementorSettings::is_typed( $type ) ) {
			return ElementorSettings::typed_error( $name );
		}
		$tab      = (string) ( $input['tab'] ?? '' );
		$tab      = '' === $tab && '' !== $search ? 'all' : $tab;
		$controls = ElementorSettings::controls( $name );
		$tabs     = array();
		foreach ( $controls as $id => $control ) {
			$id = (string) $id;
			if ( ! ElementorSettings::takes_value( $control ) || 'hidden' === $control['type'] || ( ! empty( $control['responsive']['max'] ) && isset( $controls[ (string) preg_replace( '/_[a-z]+(?:_extra)?$/', '', $id ) ] ) ) ) {
				continue;
			}
			$in          = in_array( $control['tab'] ?? 'content', array( 'style', 'advanced' ), true ) ? $control['tab'] : 'content';
			$tabs[ $in ] = ( $tabs[ $in ] ?? 0 ) + 1;
			$label       = ElementorSettings::label( $controls, $id );
			if ( ( 'all' !== $tab && ( '' === $tab ? 'content' : $tab ) !== $in ) || ! $found( $id, $label ) ) {
				continue;
			}
			$rows[] = self::control_row( $id, $label, $control );
		}
		return array_merge(
			array(
				'type'  => $name,
				'label' => wp_strip_all_tags( (string) $type->get_title() ),
				'tabs'  => $tabs,
			),
			Support::page_result( array_slice( $rows, ( $page - 1 ) * $limit, $limit ), count( $rows ), $limit, $page )
		);
	}

	/**
	 * @param array<string,mixed> $control
	 * @return array<string,mixed>
	 */
	private static function control_row( string $id, string $label, array $control ): array {
		$row     = array(
			'name'  => $id,
			'label' => $label,
			'kind'  => (string) $control['type'],
		);
		$default = ElementorSettings::default_of( $id, $control );
		if ( isset( $control['fields'] ) ) {
			$fields = array();
			foreach ( (array) $control['fields'] as $key => $field ) {
				if ( ElementorSettings::takes_value( (array) $field ) && 'hidden' !== ( $field['type'] ?? '' ) ) {
					$fields[] = (string) ( $field['name'] ?? $key );
				}
			}
			$row['fields'] = $fields;
		} elseif ( '' !== $default && array() !== $default && null !== $default && strlen( (string) wp_json_encode( $default ) ) < 300 ) {
			$row['default'] = $default;
		}
		if ( ! empty( $control['options'] ) && is_array( $control['options'] ) ) {
			$options        = array_map( 'strval', array_keys( $control['options'] ) );
			$row['options'] = array_slice( $options, 0, self::MAX_OPTIONS );
			if ( count( $options ) > self::MAX_OPTIONS ) {
				$row['more_options'] = count( $options ) - self::MAX_OPTIONS;
			}
		}
		if ( ! empty( $control['size_units'] ) ) {
			$row['units'] = array_values( (array) $control['size_units'] );
		}
		if ( 'switcher' === $control['type'] ) {
			$row['on'] = (string) ( $control['return_value'] ?? 'yes' );
		}
		if ( ! empty( $control['condition'] ) ) {
			$row['applies_when'] = $control['condition'];
		}
		if ( isset( $control['responsive'] ) ) {
			$row['per_device'] = true;
		}
		return $row;
	}

	/**
	 * Works out an update without saving it.
	 *
	 * @param array<string,mixed> $input
	 * @return array{document:Document,tree:ElementorTree,post:\WP_Post,seen:string}|\WP_Error
	 */
	private static function prepare( array $input ) {
		$seen     = self::version( (int) ( $input['post_id'] ?? 0 ) );
		$document = self::document( (int) ( $input['post_id'] ?? 0 ) );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$elements = $document->get_elements_data();
		$tree     = new ElementorTree( $elements );
		$error    = $tree->apply( Support::arr( $input['operations'] ?? null ), self::content_only() );
		if ( $error ) {
			return $error;
		}
		if ( Write::exact( $tree->elements() ) === Write::exact( $elements ) ) {
			return Support::error( 'nothing_to_change', __( 'The page already looks like that. Nothing was changed.', 'site-switchboard' ) );
		}
		$missing = $tree->missing_types();
		if ( $missing ) {
			/* translators: %s: element types */
			return Support::error( 'missing_widgets', sprintf( __( 'This page uses elements this site cannot load now (%s), usually because a plugin is off. Elementor would drop them when it saves. Turn that plugin on, or remove those elements first. Nothing was changed.', 'site-switchboard' ), implode( ', ', $missing ) ), 409 );
		}
		return array(
			'document' => $document,
			'tree'     => $tree,
			'post'     => $document->get_main_post(),
			'seen'     => $seen,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_page( $input = null ) {
		$input    = Support::arr( $input );
		$prepared = self::prepare( $input );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		return self::plan(
			$prepared['post'],
			$prepared['seen'],
			static function ( int $id ) use ( $prepared ) {
				$tree   = $prepared['tree'];
				$before = Journal::snapshot_post( $id );
				$saved  = self::save( $prepared['document'], array( 'elements' => $tree->elements() ) );
				$fresh  = Plugin::$instance->documents->get( $id, false );
				$stored = $fresh->get_elements_data();
				if ( ! $saved || ElementorTree::shape( $stored ) !== ElementorTree::shape( $tree->elements() ) ) {
					return self::put_back( $id, $before );
				}
				$adjusted = $tree->adjusted( $stored );
				$whole    = $tree->keep_untouched( $stored );
				if ( Write::exact( $whole ) !== Write::exact( $stored ) ) {
					$fresh->update_json_meta( Document::ELEMENTOR_DATA_META_KEY, $whole );
					self::forget( $id );
					if ( Write::exact( json_decode( (string) wp_json_encode( $whole ), true ) ) !== Write::exact( $fresh->get_json_meta( Document::ELEMENTOR_DATA_META_KEY ) ) ) {
						return self::put_back( $id, $before );
					}
				}
				$out = array(
					'id'      => $id,
					'changes' => $tree->lines(),
				);
				if ( $tree->created() ) {
					$out['created'] = $tree->created();
				}
				if ( $adjusted ) {
					$out['adjusted'] = $adjusted;
				}
				return $out;
			}
		);
	}

	/**
	 * @param string                                        $seen   The page's version when the change was prepared.
	 * @param callable(int):(array<string,mixed>|\WP_Error) $mutate
	 * @return array<string,mixed>
	 */
	private static function plan( \WP_Post $post, string $seen, callable $mutate ): array {
		$id = $post->ID;
		return array(
			'id'          => (string) $id,
			'seen'        => $seen,
			'destructive' => UpdatePost::is_destructive( $post, array() ),
			'snapshot'    => static function () use ( $id ) {
				return Journal::snapshot_post( $id );
			},
			'version'     => static function () use ( $id ) {
				return self::version( $id );
			},
			'current'     => static function () use ( $id ) {
				return array(
					'id'      => $id,
					'version' => self::version( $id ),
				);
			},
			'mutate'      => static function () use ( $mutate, $id ) {
				return $mutate( $id );
			},
		);
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function save( Document $document, array $data ): bool {
		try {
			return (bool) $document->save( $data );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function forget( int $id ): void {
		ObjectLock::forget( array( ObjectLock::key( 'elementor_page', (string) $id ) ) );
	}

	/**
	 * Restores the page after a save that went wrong, and says whether that worked.
	 *
	 * @param array<string,mixed>|null $before
	 */
	public static function put_back( int $id, ?array $before ): \WP_Error {
		self::forget( $id );
		list( $was ) = Journal::touched( $before, Journal::snapshot_post( $id ) );
		if ( is_array( $was ) ) {
			try {
				self::write_back( $id, $was );
			} catch ( \Throwable $e ) {
				unset( $e ); // Whether it worked shows in the comparison.
			}
		}
		self::forget( $id );
		if ( ! Journal::same( 'elementor_page', $before, Journal::snapshot_post( $id ) ) ) {
			return Support::error( 'elementor_save_failed', __( 'Elementor did not save this the way it was asked to, and it could not be put back as it was, so it was left partly changed.', 'site-switchboard' ), 500 );
		}
		return Support::error( 'elementor_save_failed', __( 'Elementor did not save this the way it was asked to, so it was put back as it was. Nothing was changed.', 'site-switchboard' ), 500 );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{document:Document,template:string|null,settings:array<string,mixed>,lines:array<int,string>,seen:string}|\WP_Error
	 */
	private static function prepare_settings( array $input ) {
		$id       = (int) ( $input['post_id'] ?? 0 );
		$seen     = self::version( $id );
		$document = self::document( $id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		if ( self::content_only() ) {
			return ElementorTree::design_error();
		}
		$settings = self::page_settings( $id );
		$template = null;
		$lines    = array();
		if ( isset( $input['template'] ) ) {
			$template  = (string) $input['template'];
			$available = self::templates( $document );
			if ( ! isset( $available[ $template ] ) ) {
				/* translators: %s: template names */
				return Support::error( 'bad_value', sprintf( __( 'That template is not available for this page. Available: %s. Nothing was changed.', 'site-switchboard' ), implode( ', ', array_keys( $available ) ) ) );
			}
			$old = self::template( $id );
			if ( $old !== $template ) {
				/* translators: 1: current template, 2: new template */
				$lines[] = sprintf( __( 'Page layout: "%1$s" to "%2$s"', 'site-switchboard' ), $available[ $old ] ?? $old, $available[ $template ] );
			} else {
				$template = null;
			}
		}
		if ( isset( $input['hide_title'] ) ) {
			if ( ! $document->get_controls( 'hide_title' ) ) {
				return Support::error( 'no_title_setting', __( 'This kind of page has no setting for its title. Nothing was changed.', 'site-switchboard' ) );
			}
			$hide = (bool) $input['hide_title'];
			if ( ( 'yes' === ( $settings['hide_title'] ?? '' ) ) !== $hide ) {
				$lines[] = $hide ? __( 'The page title is hidden', 'site-switchboard' ) : __( 'The page title is shown', 'site-switchboard' );
				if ( $hide ) {
					$settings['hide_title'] = 'yes';
				} else {
					unset( $settings['hide_title'] );
				}
			}
		}
		if ( ! $lines ) {
			return Support::error( 'nothing_to_change', __( 'The page already has those settings. Nothing was changed.', 'site-switchboard' ) );
		}
		return array(
			'document' => $document,
			'template' => $template,
			'settings' => $settings,
			'lines'    => $lines,
			'seen'     => $seen,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function plan_settings( $input = null ) {
		$prepared = self::prepare_settings( Support::arr( $input ) );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		return self::plan(
			$prepared['document']->get_main_post(),
			$prepared['seen'],
			static function ( int $id ) use ( $prepared ) {
				$before = Journal::snapshot_post( $id );
				// Elementor skips an empty set of settings, so the template always goes along.
				$data  = array_merge( $prepared['settings'], array( 'template' => $prepared['template'] ?? self::template( $id ) ) );
				$saved = self::save( $prepared['document'], array( 'settings' => $data ) );
				if ( ! self::keep_settings( $id, $prepared['settings'] ) || ! $saved || self::template( $id ) !== $data['template'] ) {
					return self::put_back( $id, $before );
				}
				Plugin::$instance->documents->get( $id, false );
				return array(
					'id'         => $id,
					'changes'    => $prepared['lines'],
					'template'   => self::template( $id ),
					'hide_title' => 'yes' === ( self::page_settings( $id )['hide_title'] ?? '' ),
				);
			}
		);
	}

	/**
	 * Elementor cleans every setting on each save, which for a user without
	 * unfiltered_html would alter the ones that weren't part of the change.
	 *
	 * @param array<string,mixed> $settings
	 * @return bool Whether the stored settings are the ones asked for.
	 */
	public static function keep_settings( int $id, array $settings ): bool {
		if ( Write::exact( self::page_settings( $id ) ) === Write::exact( $settings ) ) {
			return true;
		}
		try {
			SettingsManager::get_settings_managers( 'page' )->save_settings( $settings, $id );
		} catch ( \Throwable $e ) {
			return false;
		}
		self::forget( $id );
		$apart = array_flip( self::STORED_APART );
		return Write::exact( array_diff_key( self::page_settings( $id ), $apart ) ) === Write::exact( array_diff_key( $settings, $apart ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_page( $input = null ): ?array {
		$prepared = self::prepare( Support::arr( $input ) );
		if ( is_wp_error( $prepared ) ) {
			return null;
		}
		$tree  = $prepared['tree'];
		$facts = array();
		if ( $tree->adds_code() ) {
			$facts[] = self::code_fact();
		}
		if ( $tree->hides() ) {
			$facts[] = array( __( 'Partly hidden', 'site-switchboard' ), __( 'Contact details or secrets are masked below. To see a hidden value, use "Show hidden values" below this request on the Approvals screen. For a copied element, open the page in Elementor.', 'site-switchboard' ) );
		}
		return self::describe( $prepared['post'], $tree->details(), $facts );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|null
	 */
	public static function preview_settings( $input = null ): ?array {
		$prepared = self::prepare_settings( Support::arr( $input ) );
		return is_wp_error( $prepared ) ? null : self::describe( $prepared['document']->get_main_post(), $prepared['lines'] );
	}

	/**
	 * What restoring a revision does to an Elementor page or the site style.
	 * Null when Elementor is in use on neither the post nor the revision.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function preview_revision( \WP_Post $post, \WP_Post $revision ): ?array {
		$sides = self::revision_sides( $post->ID, $revision->ID );
		if ( null === $sides ) {
			return null;
		}
		$document = Plugin::$instance->documents->get( $post->ID, false );
		$is_kit   = $document instanceof Kit;
		$controls = array( 'template' => array( 'label' => __( 'Page layout', 'site-switchboard' ) ) ) + self::page_controls( $document );
		$lists    = array_flip( array_merge( ...array_values( ElementorKit::LISTS ) ) );
		$seen     = array_map( array( __CLASS__, 'seen' ), $sides );
		$layouts  = $document instanceof Document ? self::templates( $document ) : array();
		foreach ( $seen as $side => $parts ) {
			$seen[ $side ]['settings']['template'] = $layouts[ $parts['settings']['template'] ] ?? $parts['settings']['template'];
		}
		$styles = ElementorKit::compare( $seen[0]['settings'], $seen[1]['settings'] );
		$safe   = ElementorSettings::mask( $styles );
		$masked = $safe !== $styles;
		$lines  = array_merge(
			self::page_lines( $sides[0], $sides[1], $masked ),
			ElementorTree::compare( $seen[0]['elements'], $seen[1]['elements'], $masked ),
			$safe,
			ElementorSettings::compare( '', $controls, array_diff_key( $seen[0]['settings'], $lists ), array_diff_key( $seen[1]['settings'], $lists ), $masked )
		);

		/* translators: 1: revision id, 2: date and time */
		$facts = array( array( __( 'Revision', 'site-switchboard' ), sprintf( __( '#%1$d, saved %2$s', 'site-switchboard' ), $revision->ID, $revision->post_modified ) ) );
		if ( $is_kit ) {
			$facts[] = ElementorKit::reach();
		}
		$code = array( self::code_on_page( $sides[0], $controls ), self::code_on_page( $sides[1], $controls ) );
		if ( self::adds( $code[1], $code[0] ) ) {
			$facts[] = self::code_fact();
		} elseif ( $code[1] ) {
			$facts[] = array( __( 'Contains code', 'site-switchboard' ), __( 'The revision holds the same code the page already has.', 'site-switchboard' ) );
		}
		if ( $masked ) {
			$facts[] = array( __( 'Partly hidden', 'site-switchboard' ), __( 'Contact details or secrets are masked below. Open the revision to read them.', 'site-switchboard' ) );
		}
		$card          = self::describe( $post, $lines ? $lines : array( __( 'Nothing visible: it already looks like this revision', 'site-switchboard' ) ), $facts );
		$card['title'] = $is_kit ? __( 'Restores an earlier version of the site\'s Elementor style', 'site-switchboard' ) : __( 'Restores an earlier version of an Elementor page, with its design', 'site-switchboard' );
		return $card;
	}

	/**
	 * What differs in a page apart from its design, in words.
	 *
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 * @return array<int,string>
	 */
	private static function page_lines( array $before, array $after, bool &$masked ): array {
		$was_on   = self::is_built( $before );
		$is_on    = self::is_built( $after );
		$lines    = array();
		$controls = array(
			'post_title'   => array( 'label' => __( 'Title', 'site-switchboard' ) ),
			'post_excerpt' => array( 'label' => __( 'Excerpt', 'site-switchboard' ) ),
			'post_content' => array( 'label' => __( 'Text without Elementor', 'site-switchboard' ) ),
			'image'        => array( 'label' => __( 'Featured image', 'site-switchboard' ) ),
		);
		if ( $was_on !== $is_on ) {
			$lines[] = $is_on
				? __( 'Elementor is turned on for this page: visitors see its Elementor design in place of its own text', 'site-switchboard' )
				: __( 'Elementor is turned off for this page: visitors see its own text in place of its Elementor design', 'site-switchboard' );
		}
		$sides = array();
		foreach ( array( $before, $after ) as $side ) {
			$image   = (int) ( $side['meta']['_thumbnail_id'][0] ?? 0 );
			$sides[] = array_intersect_key( Support::arr( $side['fields'] ?? null ), $controls ) + array( 'image' => $image > 0 ? trim( '#' . $image . ' ' . wp_basename( (string) wp_get_attachment_url( $image ) ) ) : '' );
		}
		// Elementor keeps a copy of the design's words there, which only shows once it is turned off.
		if ( $was_on === $is_on && ! ( $is_on && ElementorSettings::code_in( '', array_diff_assoc( array_intersect_key( $sides[1], array( 'post_content' => true ) ), $sides[0] ) ) ) ) {
			unset( $sides[0]['post_content'], $sides[1]['post_content'] );
		}
		return array_merge( $lines, ElementorSettings::compare( '', $controls, $sides[0], $sides[1], $masked ), self::field_lines( self::other_fields( $before ), self::other_fields( $after ), $masked ) );
	}

	/**
	 * What differs in Elementor's other fields, in words.
	 *
	 * @param array<string,mixed> $was
	 * @param array<string,mixed> $now
	 * @return array<int,string>
	 */
	private static function field_lines( array $was, array $now, bool &$masked ): array {
		$labels   = array(
			'_elementor_conditions'             => __( 'Where it shows', 'site-switchboard' ),
			'_elementor_template_type'          => __( 'Kind of template', 'site-switchboard' ),
			'_elementor_floating_elements_type' => __( 'Kind of floating element', 'site-switchboard' ),
			'_elementor_version'                => __( 'Elementor version it was saved with', 'site-switchboard' ),
			'_elementor_pro_version'            => __( 'Elementor Pro version it was saved with', 'site-switchboard' ),
			self::CLICKS                        => __( 'Number of clicks counted', 'site-switchboard' ),
		);
		$controls = array();
		$sides    = array( array(), array() );
		foreach ( array( $was, $now ) as $side => $fields ) {
			foreach ( $fields as $key => $value ) {
				$name                       = str_replace( '_elementor_', '', (string) $key );
				$controls[ $name ]['label'] = $labels[ $key ] ?? '';
				if ( ElementorParts::code_in_fields( array( $key => $value ) ) ) {
					$controls[ $name ]['type'] = 'code';
				}
				$sides[ $side ][ $name ]    = '_elementor_conditions' === $key ? self::places( $value ) : ElementorParts::readable( $value );
			}
		}
		$count = Write::exact( $sides[0]['controls_usage'] ?? '' ) !== Write::exact( $sides[1]['controls_usage'] ?? '' );
		unset( $sides[0]['controls_usage'], $sides[1]['controls_usage'] );
		$lines = ElementorParts::lines( $controls, $sides[0], $sides[1], $masked );
		return $count ? array_merge( $lines, array( __( 'Elementor\'s own count of the settings in use', 'site-switchboard' ) ) ) : $lines;
	}

	/**
	 * A template's display conditions, such as "include/singular/page/12".
	 *
	 * @param mixed $conditions
	 */
	private static function places( $conditions ): string {
		$out = array();
		foreach ( Support::arr( $conditions ) as $condition ) {
			$parts = array_values( array_filter( is_array( $condition ) ? array_map( 'strval', array_filter( $condition, 'is_scalar' ) ) : explode( '/', (string) $condition ), 'strlen' ) );
			$rule  = (string) array_shift( $parts );
			if ( 'general' === ( $parts[0] ?? '' ) ) {
				$place = __( 'the whole site', 'site-switchboard' );
			} else {
				$parts = 'singular' === ( $parts[0] ?? '' ) && isset( $parts[1] ) ? array_slice( $parts, 1 ) : $parts;
				$place = str_replace( '_', ' ', implode( ' ', $parts ) );
			}
			/* translators: %s: part of the site */
			$out[] = sprintf( 'exclude' === $rule ? __( 'not on %s', 'site-switchboard' ) : __( 'on %s', 'site-switchboard' ), $place );
		}
		return implode( ', ', $out );
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private static function code_fact(): array {
		return array( __( 'Contains code', 'site-switchboard' ), __( 'This puts code on the page, which can run in a visitor\'s browser. It is marked and shown in full below: read it before you approve.', 'site-switchboard' ) );
	}

	/**
	 * @param array<int,string>            $lines
	 * @param array<int,array<int,string>> $notes Facts the owner has to see first.
	 * @return array<string,mixed>
	 */
	private static function describe( \WP_Post $post, array $lines, array $notes = array() ): array {
		$status = get_post_status_object( $post->post_status );
		$live   = in_array( $post->post_status, Posts::PUBLISHING, true );
		$facts  = array(
			array( __( 'Page', 'site-switchboard' ), sprintf( '%s (#%d)', '' !== $post->post_title ? $post->post_title : __( '(no title)', 'site-switchboard' ), $post->ID ) ),
			array( __( 'Status', 'site-switchboard' ), $live && 'publish' === $post->post_status ? __( 'Published: visitors see the change once it is approved', 'site-switchboard' ) : (string) ( $status->label ?? $post->post_status ) ),
		);
		$editor = self::open_by( $post->ID );
		if ( '' !== $editor ) {
			/* translators: %s: user name */
			$facts[] = array( __( 'Open now', 'site-switchboard' ), sprintf( __( '%s has this page open. Saving there later would overwrite this change.', 'site-switchboard' ), $editor ) );
		}
		return array(
			'kind'  => 'elementor',
			'title' => __( 'Changes to an Elementor page', 'site-switchboard' ),
			'facts' => array_merge( $facts, $notes ),
			'lists' => array( array( __( 'What changes', 'site-switchboard' ), $lines ) ),
		);
	}

	/**
	 * A recorded change of a page or of the site style, for the Activity
	 * screen: what changed in words, and the settings before and after.
	 *
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 * @return array{lines:array<int,string>,before:array<string,mixed>,after:array<string,mixed>}
	 */
	public static function history( array $before, array $after ): array {
		$sides = array();
		foreach ( array( $before, $after ) as $side ) {
			$parts             = self::parts( $side );
			$parts['settings'] = self::active() ? ElementorSettings::mask( $parts['settings'] ) + array( 'template' => 'default' ) : array();
			$sides[]           = $parts;
		}
		if ( ! self::active() ) {
			$lines = array( __( 'Turn Elementor on to see what changed.', 'site-switchboard' ) );
		} else {
			$masked  = false;
			$records = array_flip( self::RECORDS );
			foreach ( array( &$before, &$after ) as &$side ) {
				$side['meta'] = array_diff_key( Support::arr( $side['meta'] ?? null ), $records );
			}
			unset( $side );
			$lines = array_merge(
				self::page_lines( $before, $after, $masked ),
				ElementorTree::compare( $sides[0]['elements'], $sides[1]['elements'] ),
				ElementorSettings::mask( ElementorKit::compare( self::parts( $before )['settings'], self::parts( $after )['settings'] ) )
			);
			foreach ( array_merge( ...array_values( ElementorKit::LISTS ) ) as $list ) {
				unset( $sides[0]['settings'][ $list ], $sides[1]['settings'][ $list ] );
			}
		}
		return array(
			'lines'  => $lines,
			'before' => array_udiff_assoc( $sides[0]['settings'], $sides[1]['settings'], array( __CLASS__, 'differ' ) ),
			'after'  => array_udiff_assoc( $sides[1]['settings'], $sides[0]['settings'], array( __CLASS__, 'differ' ) ),
		);
	}

	/**
	 * @param mixed $a
	 * @param mixed $b
	 */
	public static function differ( $a, $b ): int {
		return strcmp( Write::exact( $a ), Write::exact( $b ) );
	}

	private static function open_by( int $id ): string {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$user = get_userdata( (int) wp_check_post_lock( $id ) );
		return $user instanceof \WP_User ? $user->display_name : '';
	}
}
