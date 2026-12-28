<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use Elementor\Control_Gallery;
use Elementor\Control_Icons;
use Elementor\Control_Media;
use Elementor\Plugin;
use RebelCode\SiteSwitchboard\Abilities\Redact;
use RebelCode\SiteSwitchboard\Abilities\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Settings that point to a file in the media library. They hold an id and an
 * address, and Elementor shows the file by its id in some places and by its
 * address in others, so both have to mean the same file.
 */
final class ElementorMedia {

	private const MEDIA   = 'media';
	private const GALLERY = 'gallery';
	private const ICONS   = 'icons';
	private const WIDGET  = 'wp_widget';

	/** Settings Elementor shows by id only: an address on its own would show nothing, or other images. */
	private const BY_ID = array(
		'image-gallery' => 'wp_gallery',
		'text-path'     => 'custom_path',
	);

	/**
	 * How a setting holds files, or '' when it doesn't.
	 *
	 * @param array<string,mixed> $control
	 */
	public static function kind( array $control ): string {
		$type = (string) ( $control['type'] ?? '' );
		if ( '' === $type || in_array( $type, array( self::MEDIA, self::GALLERY, self::ICONS, self::WIDGET ), true ) ) {
			return $type;
		}
		// Other plugins build their own media settings on Elementor's.
		$object = Plugin::$instance->controls_manager->get_control( $type );
		if ( $object instanceof Control_Media ) {
			return self::MEDIA;
		}
		if ( $object instanceof Control_Gallery ) {
			return self::GALLERY;
		}
		return $object instanceof Control_Icons ? self::ICONS : '';
	}

	/**
	 * Calls back for each file in a value and puts what it returns in its place.
	 *
	 * @param mixed                                               $value
	 * @param callable(array<string,mixed>):array<string,mixed> $each Gets the file with its id under "id".
	 * @return mixed
	 */
	private static function map( string $kind, $value, callable $each ) {
		if ( '' === $kind || ! is_array( $value ) ) {
			return $value;
		}
		if ( self::GALLERY === $kind ) {
			foreach ( $value as $index => $item ) {
				$value[ $index ] = is_array( $item ) ? $each( $item ) : $item;
			}
			return $value;
		}
		if ( self::ICONS === $kind ) {
			if ( is_array( $value['value'] ?? null ) ) {
				$value['value'] = $each( $value['value'] );
			}
			return $value;
		}
		if ( self::WIDGET === $kind ) {
			if ( empty( $value['attachment_id'] ) ) {
				return $value;
			}
			$file = $each( array_merge( $value, array( 'id' => $value['attachment_id'] ) ) );
			unset( $file['id'] );
			return $file;
		}
		return $each( $value );
	}

	/**
	 * Adds the address to files that were given by id only.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function fill( string $kind, $value ) {
		return self::map(
			$kind,
			$value,
			static function ( array $file ): array {
				$id = self::id( $file['id'] ?? null );
				if ( $id > 0 && '' === ( $file['url'] ?? '' ) ) {
					$file['url'] = self::address( $id );
				}
				return $file;
			}
		);
	}

	/**
	 * Why a value can't be stored, or null.
	 *
	 * @param string $name Element or widget type.
	 * @param mixed  $value
	 */
	public static function error( string $name, string $key, string $kind, $value ): ?\WP_Error {
		$error = null;
		$by_id = self::ICONS === $kind || ( self::BY_ID[ $name ] ?? '' ) === $key;
		$items = $by_id && self::GALLERY === $kind;
		self::map(
			$kind,
			$value,
			static function ( array $file ) use ( &$error, $key, $by_id, $items ): array {
				$error = $error ?? self::file_error( $key, $file, $by_id, $items );
				return $file;
			}
		);
		if ( null === $error && self::WIDGET === $kind && is_array( $value ) && ! empty( $value['ids'] ) ) {
			foreach ( self::ids( $value['ids'] ) as $id ) {
				$error = $error ?? self::file_error( $key, array( 'id' => $id ), true );
			}
		}
		return $error;
	}

	/**
	 * @param array<string,mixed> $file
	 * @param bool                $by_id  Whether an address on its own doesn't show.
	 * @param bool                $filled Whether the file may not be left empty.
	 */
	private static function file_error( string $key, array $file, bool $by_id, bool $filled = false ): ?\WP_Error {
		$given = $file['id'] ?? null;
		$url   = $file['url'] ?? '';
		$id    = self::id( $given );
		if ( ! is_string( $url ) ) {
			/* translators: %s: setting name */
			return Support::error( 'bad_media', sprintf( __( 'The address in "%s" has to be a text. Nothing was changed.', 'site-switchboard' ), $key ) );
		}
		if ( 0 === $id ) {
			/* translators: %s: setting name */
			return $filled || ( $by_id && '' !== $url ) ? Support::error( 'bad_media', sprintf( __( 'Elementor shows "%s" from the media library only, so pass the id of a media library item. Nothing was changed.', 'site-switchboard' ), $key ) ) : null;
		}
		$address = self::address( $id );
		if ( '' === $address ) {
			/* translators: 1: setting name, 2: id */
			return Support::error( 'bad_media', sprintf( __( '"%1$s" points to media library item %2$s, which does not exist. Find the right one with list-media, or leave the id out to use an address on its own. Nothing was changed.', 'site-switchboard' ), $key, is_scalar( $given ) ? '#' . $given : (string) wp_json_encode( $given ) ), 404 );
		}
		if ( ! isset( $file['url'] ) || self::is_address_of( $id, $url ) ) {
			return null;
		}
		/* translators: 1: setting name, 2: id, 3: address */
		return Support::error( 'bad_media', sprintf( __( 'The address in "%1$s" is not the one of media library item #%2$d, which is %3$s. Pass the id on its own, or with its own address. Nothing was changed.', 'site-switchboard' ), $key, $id, $address ) );
	}

	/**
	 * A value for a person to read: each address is that of the file the id
	 * stands for, and anything stored next to it that says otherwise is named.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function shown( string $kind, $value ) {
		$value = self::map(
			$kind,
			$value,
			static function ( array $file ): array {
				if ( isset( $file['url'] ) && ! is_string( $file['url'] ) ) {
					return $file;
				}
				$file['url'] = self::in_words( $file['id'] ?? null, $file['url'] ?? '' );
				return array_diff_key( $file, array( 'source' => true ) );
			}
		);
		if ( self::ICONS === $kind && is_array( $value ) && is_array( $value['value'] ?? null ) ) {
			$more = array_diff_key( $value, array( 'value' => true ) );
			if ( 'svg' === ( $more['library'] ?? '' ) ) {
				unset( $more['library'] );
			}
			return $value['value'] + $more;
		}
		if ( self::WIDGET === $kind && is_array( $value ) && ! empty( $value['ids'] ) ) {
			$value['ids'] = array_map(
				static function ( $id ): string {
					return ( is_scalar( $id ) ? '#' . $id . ' ' : '' ) . self::in_words( $id, '' );
				},
				self::ids( $value['ids'] )
			);
		}
		return $value;
	}

	/**
	 * @param mixed $given
	 */
	private static function in_words( $given, string $url ): string {
		$id = self::id( $given );
		if ( 0 === $id ) {
			return $url;
		}
		$address = self::address( $id );
		$number  = is_scalar( $given ) ? (string) $given : (string) wp_json_encode( $given );
		if ( '' === $address ) {
			/* translators: 1: address, 2: id */
			return trim( sprintf( __( '%1$s (media library item #%2$s does not exist)', 'site-switchboard' ), $url, $number ) );
		}
		// A long name is masked or cut short when a person reads it, so the number says which file it is.
		$named = mb_strlen( $address ) > 200 || Redact::mask( $address ) !== $address
			/* translators: 1: id, 2: address */
			? sprintf( __( 'media library item #%1$s: %2$s', 'site-switchboard' ), $number, $address )
			: $address;
		if ( '' === $url || $address === $url ) {
			return $named;
		}
		return self::is_address_of( $id, $url )
			/* translators: 1: address, 2: another address of the same file */
			? sprintf( __( '%1$s (stored as %2$s)', 'site-switchboard' ), $named, $url )
			/* translators: 1: address, 2: id, 3: address of another file */
			: sprintf( __( '%1$s (media library item #%2$s, but stored with the address of another file: %3$s)', 'site-switchboard' ), $named, $number, $url );
	}

	/**
	 * Files in a stored value whose id and address don't belong together.
	 *
	 * @param mixed $value
	 * @return array<int,string>
	 */
	public static function mixed_up( string $kind, $value ): array {
		$found = array();
		self::map(
			$kind,
			$value,
			static function ( array $file ) use ( &$found ): array {
				$id  = self::id( $file['id'] ?? null );
				$url = $file['url'] ?? '';
				if ( 0 !== $id && is_string( $url ) && '' !== $url && ! self::is_address_of( $id, $url ) ) {
					$found[] = self::in_words( $file['id'], $url );
				}
				return $file;
			}
		);
		return $found;
	}

	/**
	 * The addresses behind the ids in a call's settings, so an approval ends
	 * when one of them comes to mean another file.
	 *
	 * @param mixed $settings
	 * @return array<int,string>
	 */
	public static function addresses( $settings ): array {
		$found = array();
		foreach ( Support::arr( $settings ) as $key => $value ) {
			if ( in_array( $key, array( 'id', 'attachment_id', 'ids' ), true ) ) {
				foreach ( self::ids( $value ) as $given ) {
					$id = self::id( $given );
					if ( $id > 0 ) {
						$found[ $id ] = self::address( $id );
					}
				}
			} elseif ( is_array( $value ) ) {
				$found += self::addresses( $value );
			}
		}
		return $found;
	}

	/**
	 * @param mixed $value A list, or ids with commas between them.
	 * @return array<int,mixed>
	 */
	private static function ids( $value ): array {
		return array_values( is_array( $value ) ? $value : (array) preg_split( '/[\s,]+/', is_scalar( $value ) ? (string) $value : '', -1, PREG_SPLIT_NO_EMPTY ) );
	}

	/**
	 * An id as Elementor and WordPress read it: 0 for none, and -1 for what
	 * is not a whole id, because "12abc" would show item 12.
	 *
	 * @param mixed $value
	 */
	private static function id( $value ): int {
		if ( empty( $value ) ) {
			return 0;
		}
		return ( is_int( $value ) || is_string( $value ) ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', (string) $value ) ? (int) $value : -1;
	}

	/**
	 * The address of a media library item, or '' when there is no such item.
	 */
	private static function address( int $id ): string {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post instanceof \WP_Post && 'attachment' === $post->post_type && 'trash' !== $post->post_status ? (string) wp_get_attachment_url( $id ) : '';
	}

	/**
	 * Whether an address leads to this media library item: the file itself or
	 * one of its other sizes, where this site stores it or where a CDN or
	 * offload plugin says it is.
	 */
	private static function is_address_of( int $id, string $url ): bool {
		$address = self::address( $id );
		if ( '' === $address ) {
			return false;
		}
		$roots = array( $address );
		$file  = get_post_meta( $id, '_wp_attached_file', true );
		if ( is_string( $file ) && '' !== $file ) {
			$roots[] = wp_get_upload_dir()['baseurl'] . '/' . ltrim( $file, '/' );
		}
		$known = $roots;
		$meta  = Support::arr( wp_get_attachment_metadata( $id ) );
		$sizes = array_filter( Support::arr( $meta['sizes'] ?? null ), 'is_array' );
		$names = array_filter( array_merge( array_column( $sizes, 'file' ), array( $meta['original_image'] ?? '' ) ), 'is_string' );
		foreach ( $roots as $root ) {
			foreach ( array_filter( $names, 'strlen' ) as $name ) {
				$known[] = dirname( explode( '?', $root, 2 )[0] ) . '/' . wp_basename( $name );
			}
		}
		foreach ( array_keys( $sizes ) as $size ) {
			$known[] = (string) wp_get_attachment_image_url( $id, (string) $size );
		}
		$given = self::plain( $url );
		$known = array_map( array( __CLASS__, 'plain' ), array_filter( $known, 'strlen' ) );
		if ( in_array( $given, $known, true ) ) {
			return true;
		}
		// A query on the address of a file, such as a version or a signature, still gives that file.
		$files = array();
		foreach ( array_merge( $names, array_filter( array( $file ), 'is_string' ) ) as $name ) {
			$files[] = wp_basename( $name );
		}
		return in_array( wp_basename( $given[0] ), $files, true ) && in_array( $given[0], array_column( $known, 0 ), true );
	}

	/**
	 * An address to compare: without http or https, the host in lower case,
	 * and split from its query before anything is decoded.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function plain( string $url ): array {
		$parts = explode( '?', (string) preg_replace( '#^https?:(?=//)#i', '', $url ), 2 );
		$path  = (string) preg_replace_callback(
			'#^//[^/]*#',
			static function ( array $host ): string {
				return strtolower( $host[0] );
			},
			$parts[0]
		);
		return array( rawurldecode( $path ), $parts[1] ?? '' );
	}
}
