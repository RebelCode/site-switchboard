<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Abilities;

use RebelCode\SiteSwitchboard\Auth\BearerAuth;
use RebelCode\SiteSwitchboard\Auth\RoleCeiling;
use RebelCode\SiteSwitchboard\Auth\Store;
use RebelCode\SiteSwitchboard\Safety\Context;
use RebelCode\SiteSwitchboard\Settings;
use WpOrg\Requests\Capability;
use WpOrg\Requests\Transport\Curl;

defined( 'ABSPATH' ) || exit;

final class Media {

	private const DEFAULT_FIELDS = array( 'id', 'title', 'mime_type', 'date', 'url' );
	private const TOKEN_PREFIX   = 'site_switchboard_upl_';
	private const TOKEN_TTL      = 900;
	private const BLOCKED_RANGES = array( '100.64.0.0/10', '198.18.0.0/15', '192.0.0.0/24', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32', '::ffff:0:0/96', '::/96', 'fec0::/10' );

	public static function register(): void {
		$meta_props = array(
			'title'   => array( 'type' => 'string' ),
			'alt'     => array( 'type' => 'string' ),
			'caption' => array( 'type' => 'string' ),
		);

		Support::register(
			'list-media',
			array(
				'label'       => __( 'List media', 'site-switchboard' ),
				'description' => __( 'List files in the media library. Returns id, title, mime_type, date and url by default; pass fields for alt, caption, filename, width, height, filesize, sizes, parent.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_MEDIA,
				'properties'  => Support::with_list_props(
					array(
						'mime_type' => array(
							'type'        => 'string',
							'description' => __( 'A mime type or prefix such as image.', 'site-switchboard' ),
						),
						'search'    => array( 'type' => 'string' ),
					)
				),
				'exec'        => array( __CLASS__, 'list_media' ),
				'perm'        => static function (): bool {
					return current_user_can( 'upload_files' );
				},
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'get-media',
			array(
				'label'       => __( 'Get media', 'site-switchboard' ),
				'description' => __( 'Get one media item by ID with alt text, caption and image sizes.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_MEDIA,
				'properties'  => array(
					'media_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'fields'   => Support::list_props()['fields'],
				),
				'required'    => array( 'media_id' ),
				'exec'        => array( __CLASS__, 'get_media' ),
				'perm'        => array( __CLASS__, 'can_upload' ),
				'ro'          => true,
				'idempotent'  => true,
			)
		);

		Support::register(
			'upload-media-from-url',
			array(
				'label'       => __( 'Upload media from URL', 'site-switchboard' ),
				'description' => __( 'Download a file from a public http or https URL into the media library.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_MEDIA,
				'properties'  => array_merge(
					array(
						'url'     => array(
							'type'   => 'string',
							'format' => 'uri',
						),
						'post_id' => array( 'type' => 'integer' ),
					),
					$meta_props
				),
				'required'    => array( 'url' ),
				'exec'        => array( __CLASS__, 'upload_from_url' ),
				'perm'        => array( __CLASS__, 'can_upload' ),
			)
		);

		Support::register(
			'upload-media',
			array(
				'label'       => __( 'Upload media', 'site-switchboard' ),
				'description' => __( 'Upload a small file sent as base64. The size limit is set in the plugin settings; use create-upload-url for larger files.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_MEDIA,
				'properties'  => array_merge(
					array(
						'filename' => array( 'type' => 'string' ),
						'data'     => array(
							'type'        => 'string',
							'description' => __( 'Base64-encoded file contents.', 'site-switchboard' ),
						),
						'post_id'  => array( 'type' => 'integer' ),
					),
					$meta_props
				),
				'required'    => array( 'filename', 'data' ),
				'exec'        => array( __CLASS__, 'upload' ),
				'perm'        => array( __CLASS__, 'can_upload' ),
			)
		);

		Support::register(
			'create-upload-url',
			array(
				'label'       => __( 'Create upload URL', 'site-switchboard' ),
				'description' => __( 'Get a one-time URL that accepts a single multipart/form-data POST with the file in the "file" field. Use it for files too large for upload-media. The URL expires after 15 minutes.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_MEDIA,
				'properties'  => array_merge( array( 'post_id' => array( 'type' => 'integer' ) ), $meta_props ),
				'exec'        => array( __CLASS__, 'create_upload_url' ),
				'perm'        => array( __CLASS__, 'can_upload' ),
			)
		);

		Support::register(
			'update-media',
			array(
				'label'       => __( 'Update media', 'site-switchboard' ),
				'description' => __( 'Change the title, alt text or caption of a media item; fields you leave out stay as they are. Pass expected (the version from get-media) to refuse the change if the item was edited since you read it.', 'site-switchboard' ),
				'category'    => Registry::CATEGORY_MEDIA,
				'properties'  => array_merge(
					array(
						'media_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					$meta_props
				),
				'required'    => array( 'media_id' ),
				'exec'        => array( __CLASS__, 'update_media' ),
				'perm'        => array( __CLASS__, 'can_edit' ),
				'idempotent'  => true,
				'versioned'   => true,
			)
		);
	}

	/**
	 * @param mixed $input
	 */
	public static function can_upload( $input = null ): bool {
		$input   = Support::arr( $input );
		$post_id = (int) ( $input['post_id'] ?? 0 );
		if ( $post_id > 0 && ( null === Posts::allowed_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) ) {
			return false;
		}
		$id = (int) ( $input['media_id'] ?? 0 );
		if ( $id > 0 && 'attachment' === get_post_type( $id ) ) {
			return current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $id );
		}
		return current_user_can( 'upload_files' );
	}

	/**
	 * @param mixed $input
	 */
	public static function can_edit( $input = null ): bool {
		$id = (int) ( Support::arr( $input )['media_id'] ?? 0 );
		return $id > 0 && get_post( $id ) ? current_user_can( 'edit_post', $id ) : current_user_can( 'upload_files' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function row( \WP_Post $post, ?array $fields ): array {
		$fields = $fields ?: self::DEFAULT_FIELDS;
		$row    = array();
		foreach ( $fields as $field ) {
			switch ( $field ) {
				case 'id':
					$row['id'] = $post->ID;
					break;
				case 'title':
					$row['title'] = $post->post_title;
					break;
				case 'mime_type':
					$row['mime_type'] = $post->post_mime_type;
					break;
				case 'date':
					$row['date'] = $post->post_date_gmt;
					break;
				case 'url':
					$row['url'] = (string) wp_get_attachment_url( $post->ID );
					break;
				case 'version':
					$row['version'] = Write::hash( self::snapshot( $post->ID ) );
					break;
				case 'alt':
					$row['alt'] = (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true );
					break;
				case 'caption':
					$row['caption'] = $post->post_excerpt;
					break;
				case 'parent':
					$row['parent'] = (int) $post->post_parent;
					break;
				case 'filename':
					$row['filename'] = wp_basename( (string) get_attached_file( $post->ID ) );
					break;
				case 'width':
				case 'height':
				case 'filesize':
					$meta         = (array) wp_get_attachment_metadata( $post->ID );
					$row[ $field ] = isset( $meta[ $field ] ) ? (int) $meta[ $field ] : null;
					break;
				case 'sizes':
					$sizes = array();
					$meta  = (array) wp_get_attachment_metadata( $post->ID );
					foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
						$src = wp_get_attachment_image_src( $post->ID, $name );
						if ( $src ) {
							$sizes[ $name ] = array(
								'url'    => $src[0],
								'width'  => $src[1],
								'height' => $src[2],
							);
						}
					}
					$row['sizes'] = (object) $sizes;
					break;
			}
		}
		return $row;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public static function list_media( $input = null ): array {
		$input = Support::arr( $input );
		list( $limit, $page ) = Support::paging( $input );
		$args  = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $limit,
			'paged'          => $page,
		);
		if ( ! empty( $input['mime_type'] ) ) {
			$args['post_mime_type'] = sanitize_mime_type( (string) $input['mime_type'] );
		}
		if ( ! empty( $input['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $input['search'] );
		}
		$query  = new \WP_Query( $args );
		$fields = Support::fields( $input );
		$items  = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::row( $post, $fields );
		}
		return Support::page_result( $items, (int) $query->found_posts, $limit, $page );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get_media( $input = null ) {
		$input = Support::arr( $input );
		$post  = get_post( (int) ( $input['media_id'] ?? 0 ) );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return Support::not_found( 'media item' );
		}
		return self::row( $post, Support::fields( $input ) ?: array_merge( self::DEFAULT_FIELDS, array( 'alt', 'caption', 'width', 'height', 'sizes', 'version' ) ) );
	}

	public static function max_bytes(): int {
		return max( 1, (int) Settings::get( 'media_upload_max_mb' ) ) * MB_IN_BYTES;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function snapshot( int $id ): array {
		$post = get_post( $id );
		return array(
			'title'   => $post ? $post->post_title : '',
			'caption' => $post ? $post->post_excerpt : '',
			'alt'     => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function apply_details( int $id, array $input ): void {
		$post = array( 'ID' => $id );
		if ( isset( $input['title'] ) ) {
			$post['post_title'] = sanitize_text_field( (string) $input['title'] );
		}
		if ( isset( $input['caption'] ) ) {
			$post['post_excerpt'] = wp_kses_post( (string) $input['caption'] );
		}
		if ( count( $post ) > 1 ) {
			wp_update_post( wp_slash( $post ) );
		}
		if ( isset( $input['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $input['alt'] ) );
		}
	}

	/**
	 * @param array<string,mixed> $file       Entry for media_handle_sideload.
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function ingest( string $ability, array $file, array $input ) {
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		if ( ! function_exists( 'wp_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$made = Write::create(
			$ability,
			'attachment',
			'attachment',
			array( __CLASS__, 'snapshot' ),
			static function () use ( $file, $input ) {
				$id = media_handle_sideload( $file, (int) ( $input['post_id'] ?? 0 ), isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : null );
				if ( ! is_wp_error( $id ) ) {
					self::apply_details( $id, array_diff_key( $input, array( 'title' => 1 ) ) );
				}
				return $id;
			}
		);
		if ( is_wp_error( $made ) ) {
			if ( ! empty( $file['tmp_name'] ) && file_exists( $file['tmp_name'] ) ) {
				wp_delete_file( $file['tmp_name'] );
			}
			return $made;
		}
		return array_merge( self::row( get_post( $made['id'] ), null ), array( 'change_id' => $made['change_id'] ) );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function upload_from_url( $input = null ) {
		$input = Support::arr( $input );
		$url   = esc_url_raw( (string) ( $input['url'] ?? '' ), array( 'http', 'https' ) );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return Support::error( 'bad_url', __( 'Pass a public http or https URL.', 'site-switchboard' ) );
		}
		if ( ! self::public_ips( $url ) ) {
			return Support::error( 'bad_url', __( 'Pass a public http or https URL.', 'site-switchboard' ) );
		}
		$name   = Registry::PREFIX . 'upload-media-from-url';
		$denied = Write::guard( $name, $input, false );
		if ( $denied ) {
			return $denied;
		}
		$cap = self::max_bytes();
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( $url );
		$res = self::fetch( $url, $tmp, $cap );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			wp_delete_file( $tmp );
			return is_wp_error( $res ) ? $res : Support::error( 'fetch_failed', __( 'The remote server did not return the file.', 'site-switchboard' ), 502 );
		}
		if ( (int) wp_remote_retrieve_header( $res, 'content-length' ) > $cap || filesize( $tmp ) > $cap ) {
			wp_delete_file( $tmp );
			return self::too_big( $cap );
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return self::ingest(
			$name,
			array(
				'name'     => sanitize_file_name( wp_basename( $path ) ?: 'download' ),
				'tmp_name' => $tmp,
			),
			$input
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function upload( $input = null ) {
		$input = Support::arr( $input );
		$limit = self::max_bytes();
		$b64   = (string) ( $input['data'] ?? '' );
		if ( strlen( $b64 ) > (int) ceil( $limit * 4 / 3 ) + 8 ) {
			return self::too_big( $limit );
		}
		$bytes = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $bytes || '' === $bytes ) {
			return Support::error( 'bad_data', __( 'The data is not valid base64.', 'site-switchboard' ) );
		}
		if ( strlen( $bytes ) > $limit ) {
			return self::too_big( $limit );
		}
		$name   = Registry::PREFIX . 'upload-media';
		$denied = Write::guard( $name, array_diff_key( $input, array( 'data' => 1 ) ) + array( 'data_sha256' => hash( 'sha256', $bytes ) ), false );
		if ( $denied ) {
			return $denied;
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( (string) $input['filename'] );
		file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- wp_tempnam() file in the temp dir.
		return self::ingest(
			$name,
			array(
				'name'     => sanitize_file_name( (string) $input['filename'] ),
				'tmp_name' => $tmp,
			),
			$input
		);
	}

	/**
	 * Follows up to three redirects by hand so every hop's host is checked,
	 * and sends each hop over cURL pinned to the address that passed the
	 * check, so a DNS answer that changes between check and connect can't
	 * reach an internal service. Servers where that pin can't be applied
	 * get no download at all. $url ends up as the address the file came from.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function fetch( string &$url, string $tmp, int $cap ) {
		for ( $hop = 0; $hop <= 3; $hop++ ) {
			$ips = wp_http_validate_url( $url ) ? self::public_ips( $url ) : array();
			if ( ! $ips ) {
				return Support::error( 'bad_url', __( 'Pass a public http or https URL.', 'site-switchboard' ) );
			}
			if ( ! self::can_pin( $url ) ) {
				return self::unpinnable();
			}
			$res = self::pinned_get(
				$url,
				$ips,
				array(
					'timeout'             => 30, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- streams a whole media file to disk; runs on a tool call, never on a page view.
					'redirection'         => 0,
					'stream'              => true,
					'filename'            => $tmp,
					'limit_response_size' => $cap + 1,
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( $code < 300 || $code >= 400 ) {
				return $res;
			}
			$next = (string) wp_remote_retrieve_header( $res, 'location' );
			if ( '' === $next ) {
				return $res;
			}
			$url = esc_url_raw( \WP_Http::make_absolute_url( $next, $url ), array( 'http', 'https' ) );
		}
		return Support::error( 'fetch_failed', __( 'The remote server redirected too many times.', 'site-switchboard' ), 502 );
	}

	private static function can_pin( string $url ): bool {
		return defined( 'CURLOPT_RESOLVE' )
			&& class_exists( Curl::class )
			&& Curl::test( array( Capability::SSL => 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) );
	}

	private static function unpinnable(): \WP_Error {
		return Support::error( 'fetch_unsupported', __( 'This server can\'t download from a URL safely, because the download can\'t go over PHP\'s cURL extension pinned to the checked address. Upload the file instead.', 'site-switchboard' ), 501 );
	}

	/**
	 * One request that has to go over cURL with the host resolved to $ips[0]
	 * and no proxy. If anything switches it to another transport, or the pin
	 * can't be set, it's stopped before it connects. Unless a pre_http_request
	 * filter answered it without a connection, the address cURL actually
	 * connected to must be one of $ips, or the response is thrown away.
	 *
	 * @param string[]            $ips
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function pinned_get( string $url, array $ips, array $args ) {
		$host  = trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' );
		$port  = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?: ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? 443 : 80 ) );
		$state = (object) array(
			'answered' => false,
			'sent'     => false,
			'pinned'   => false,
			'blocked'  => false,
			'ip'       => '',
		);

		$answered = static function ( $pre ) use ( $state ) {
			$state->answered = false !== $pre;
			return $pre;
		};

		$force_curl = static function ( $request_url, $headers, $data, $type, &$options ) use ( $state ) {
			$options['transport'] = Curl::class;
			$state->sent          = true;
		};
		$pin        = static function ( $handle, $request, $request_url ) use ( $url, $host, $port, $ips, $state ) {
			if ( $request_url !== $url ) {
				return;
			}
			$address = false !== strpos( $ips[0], ':' ) ? '[' . $ips[0] . ']' : $ips[0];
			$resolve = filter_var( $host, FILTER_VALIDATE_IP ) ? array() : array( $host . ':' . $port . ':' . $address );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			$state->pinned = curl_setopt( $handle, CURLOPT_RESOLVE, $resolve ) && curl_setopt( $handle, CURLOPT_PROXY, '' );
			if ( ! $state->pinned ) {
				$state->blocked = true;
				throw new \WpOrg\Requests\Exception( 'Unpinned connection refused.', 'site_switchboard_unpinned' );
			}
		};
		$refuse     = static function () use ( $state ) {
			$state->blocked = true;
			throw new \WpOrg\Requests\Exception( 'Unpinned connection refused.', 'site_switchboard_unpinned' );
		};
		$connected  = static function ( $headers, $info = array() ) use ( $state ) {
			if ( $state->pinned && '' === $state->ip && is_array( $info ) ) {
				$state->ip = (string) ( $info['primary_ip'] ?? '' );
			}
		};

		add_filter( 'pre_http_request', $answered, PHP_INT_MAX );
		add_action( 'requests-requests.before_request', $force_curl, PHP_INT_MAX, 5 );
		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );
		add_action( 'requests-curl.after_request', $connected, 10, 2 );
		add_action( 'requests-fsockopen.before_request', $refuse, PHP_INT_MIN );
		try {
			$res = wp_safe_remote_get( $url, $args );
		} finally {
			remove_filter( 'pre_http_request', $answered, PHP_INT_MAX );
			remove_action( 'requests-requests.before_request', $force_curl, PHP_INT_MAX );
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
			remove_action( 'requests-curl.after_request', $connected, 10 );
			remove_action( 'requests-fsockopen.before_request', $refuse, PHP_INT_MIN );
		}

		if ( $state->blocked ) {
			return self::unpinnable();
		}
		if ( is_wp_error( $res ) || ( $state->answered && ! $state->sent ) ) {
			return $res;
		}
		if ( ! $state->pinned || ! self::ip_in( $state->ip, $ips ) ) {
			return Support::error( 'fetch_failed', __( 'The download didn\'t connect to the address that passed the safety check, so it was discarded.', 'site-switchboard' ), 502 );
		}
		return $res;
	}

	/**
	 * @param string[] $ips
	 */
	private static function ip_in( string $ip, array $ips ): bool {
		$packed = '' === $ip ? false : inet_pton( trim( $ip, '[]' ) );
		if ( false === $packed ) {
			return false;
		}
		foreach ( $ips as $candidate ) {
			if ( inet_pton( (string) $candidate ) === $packed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every address the host resolves to, or an empty list when the host
	 * doesn't resolve or any address is private, loopback, link-local or
	 * reserved.
	 *
	 * @return string[]
	 */
	private static function public_ips( string $url ): array {
		$host = trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' );
		if ( '' === $host ) {
			return array();
		}
		$given = apply_filters( 'site_switchboard_resolve_host', null, $host );
		if ( is_array( $given ) ) {
			$ips = $given;
		} elseif ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = array( $host );
		} else {
			$ips = (array) gethostbynamel( $host );
			$six = function_exists( 'dns_get_record' ) ? \RebelCode\SiteSwitchboard\Quiet::call( 'dns_get_record', $host, DNS_AAAA ) : array();
			foreach ( (array) $six as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}
		$ips = array_values( array_filter( $ips ) );
		if ( ! $ips ) {
			return array();
		}
		foreach ( $ips as $ip ) {
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || self::in_blocked_range( (string) $ip ) ) {
				return array();
			}
		}
		return $ips;
	}

	/**
	 * Ranges PHP's private and reserved flags miss on some versions: carrier
	 * NAT, benchmarking, IETF protocol assignments, the IPv6 forms that embed
	 * an IPv4 address (NAT64, local NAT64, 6to4, Teredo, IPv4-mapped and
	 * IPv4-compatible) and deprecated site-local IPv6.
	 */
	private static function in_blocked_range( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return true;
		}
		foreach ( self::BLOCKED_RANGES as $range ) {
			list( $net, $bits ) = explode( '/', $range );
			$base               = (string) inet_pton( $net );
			if ( strlen( $base ) !== strlen( $packed ) ) {
				continue;
			}
			$bytes = intdiv( (int) $bits, 8 );
			$rest  = (int) $bits % 8;
			if ( substr( $packed, 0, $bytes ) !== substr( $base, 0, $bytes ) ) {
				continue;
			}
			$mask = 0 === $rest ? 0 : ( 0xff << ( 8 - $rest ) ) & 0xff;
			if ( 0 === $mask || ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	private static function too_big( int $limit ): \WP_Error {
		return Support::error(
			'too_large',
			/* translators: %s: size limit, e.g. 5 MB */
			sprintf( __( 'That file is over the %s limit for base64 uploads. Use create-upload-url for larger files.', 'site-switchboard' ), size_format( $limit ) ),
			413
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_upload_url( $input = null ) {
		$input  = Support::arr( $input );
		$denied = Write::guard( Registry::PREFIX . 'create-upload-url', $input, false );
		if ( $denied ) {
			return $denied;
		}
		$token   = wp_generate_password( 40, false, false );
		$context = Context::current();
		add_option(
			self::TOKEN_PREFIX . hash( 'sha256', $token ),
			array(
				'user_id'      => get_current_user_id(),
				'session_id'   => $context ? $context->session_id() : '',
				'client_id'    => $context ? $context->client_id() : 'local',
				'ceiling_role' => RoleCeiling::active_user_id() === get_current_user_id() ? RoleCeiling::active_role() : '',
				'grant_id'     => BearerAuth::grant_id(),
				'app_password' => function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '',
				'expires_at'   => time() + self::TOKEN_TTL,
				'details'      => $input,
			),
			'',
			false
		);
		return array(
			'url'        => rest_url( 'site-switchboard/v1/upload/' . $token ),
			'method'     => 'POST',
			'field'      => 'file',
			'expires_at' => gmdate( 'c', time() + self::TOKEN_TTL ),
			'max_bytes'  => (int) wp_max_upload_size(),
		);
	}

	public static function register_routes(): void {
		register_rest_route(
			'site-switchboard/v1',
			'/upload/(?P<token>[A-Za-z0-9]{40})',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_upload' ),
				'permission_callback' => array( __CLASS__, 'upload_permission' ),
			)
		);
	}

	/**
	 * The upload URL carries its own credential: a single-use token minted for
	 * a signed-in connection. The callback spends it and re-checks that connection.
	 *
	 * @return true|\WP_Error
	 */
	public static function upload_permission( \WP_REST_Request $request ) {
		$data = get_option( self::TOKEN_PREFIX . hash( 'sha256', (string) $request['token'] ) );
		if ( ! is_array( $data ) || (int) ( $data['expires_at'] ?? 0 ) < time() ) {
			return Support::error( 'upload_url_invalid', __( 'This upload URL has expired or was already used.', 'site-switchboard' ), 403 );
		}
		return true;
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_upload( \WP_REST_Request $request ) {
		$key  = self::TOKEN_PREFIX . hash( 'sha256', (string) $request['token'] );
		$data = get_option( $key );
		if ( ! is_array( $data ) || ! self::spend_token( $key ) || (int) ( $data['expires_at'] ?? 0 ) < time() ) {
			return Support::error( 'upload_url_invalid', __( 'This upload URL has expired or was already used.', 'site-switchboard' ), 403 );
		}
		if ( ! self::credential_still_valid( $data ) ) {
			return Support::error( 'upload_url_revoked', __( 'The connection that created this upload URL was disconnected.', 'site-switchboard' ), 403 );
		}

		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) ) {
			return Support::error( 'no_file', __( 'Send the file as multipart/form-data in the "file" field.', 'site-switchboard' ) );
		}

		$user_id      = (int) $data['user_id'];
		$previous     = get_current_user_id();
		$outer        = Context::current();
		$outer_user   = RoleCeiling::active_user_id();
		$outer_role   = RoleCeiling::active_role();
		$ceiling_role = (string) ( $data['ceiling_role'] ?? '' );
		if ( '' !== $ceiling_role ) {
			RoleCeiling::activate( $user_id, $ceiling_role );
		}
		wp_set_current_user( $user_id );
		Context::set( new Context( (string) $data['session_id'], (string) $data['client_id'], $user_id ) );
		try {
			$details = (array) $data['details'];
			if ( ! self::can_upload( $details ) ) {
				return Support::error( 'forbidden', __( 'You are not allowed to upload files.', 'site-switchboard' ), 403 );
			}
			$denied = Write::guard( Registry::PREFIX . 'create-upload-url', $details, false );
			if ( $denied ) {
				return $denied;
			}
			$result = Write::with_history_note(
				static function () use ( $file, $details ) {
					return self::ingest(
						Registry::PREFIX . 'create-upload-url',
						array(
							'name'     => sanitize_file_name( (string) ( $file['name'] ?? 'upload' ) ),
							'tmp_name' => (string) $file['tmp_name'],
						),
						$details
					);
				}
			);
		} finally {
			Context::set( $outer );
			if ( $outer_user > 0 ) {
				RoleCeiling::activate( $outer_user, $outer_role );
			} else {
				RoleCeiling::deactivate();
			}
			wp_set_current_user( $previous );
		}
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 201 );
	}

	/**
	 * Delete the token row and report whether this request was the one that
	 * deleted it, so two parallel uploads can't both redeem one URL.
	 */
	private static function spend_token( string $key ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single use needs the affected row count from the database itself.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $key ) );
		wp_cache_delete( $key, 'options' );
		return 1 === $deleted;
	}

	/**
	 * The OAuth grant or Application Password the URL was made with must
	 * still exist when the file arrives.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function credential_still_valid( array $data ): bool {
		$grant_id = (string) ( $data['grant_id'] ?? '' );
		if ( '' !== $grant_id ) {
			$grant = Store::get_grant( $grant_id );
			if ( null === $grant || null !== $grant['revoked_at'] || (int) $grant['user_id'] !== (int) $data['user_id'] ) {
				return false;
			}
		}
		$uuid = (string) ( $data['app_password'] ?? '' );
		return '' === $uuid || null !== \WP_Application_Passwords::get_user_application_password( (int) $data['user_id'], $uuid );
	}

	public static function prune_upload_tokens(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::TOKEN_PREFIX ) . '%' ) );
		foreach ( $names as $name ) {
			$data = get_option( (string) $name );
			if ( ! is_array( $data ) || (int) ( $data['expires_at'] ?? 0 ) < time() ) {
				delete_option( (string) $name );
			}
		}
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function update_media( $input = null ) {
		$input = Support::arr( $input );
		$id    = (int) ( $input['media_id'] ?? 0 );
		$post  = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return Support::not_found( 'media item' );
		}
		if ( ! array_intersect_key( $input, array_flip( array( 'title', 'alt', 'caption' ) ) ) ) {
			return Support::error( 'nothing_to_change', __( 'Pass at least one field to change.', 'site-switchboard' ) );
		}
		return Write::run(
			array(
				'ability'     => 'update-media',
				'type'        => 'attachment',
				'id'          => (string) $id,
				'input'       => $input,
				'destructive' => false,
				'snapshot'    => static function () use ( $id ) {
					return self::snapshot( $id );
				},
				'version'     => static function () use ( $id ) {
					return Write::hash( self::snapshot( $id ) );
				},
				'mutate'      => static function () use ( $id, $input ) {
					self::apply_details( $id, $input );
					return self::row( get_post( $id ), array_merge( self::DEFAULT_FIELDS, array( 'alt', 'caption' ) ) );
				},
			)
		);
	}
}
