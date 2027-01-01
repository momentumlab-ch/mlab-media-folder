<?php
/**
 * Finds references to media in stored text.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Reads IDs and upload paths from blocks, shortcodes and builder data.
 *
 * Works on plain text without a database. It prefers one reference too many
 * over a missed one: a wrong ID only matters if a file with that ID exists.
 */
final class Usage_Parser {

	/**
	 * Names of JSON keys that hold one attachment ID.
	 */
	const ID_KEYS = 'id|[\w-]*(?:image|media|attachment|thumbnail|logo|icon|photo|picture|file|video|audio|poster|cover)[_-]?id|custom_logo|site_logo|site_icon';

	/**
	 * Names of JSON keys and shortcode attributes that hold several IDs.
	 */
	const LIST_KEYS = 'ids|[\w-]*(?:gallery|image|media|attachment)[_-]?ids|gallery|images|include';

	/**
	 * Image types a generated size can have, whatever the type of the original.
	 */
	const IMAGE_TYPES = array( 'jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'heic' );

	/**
	 * All references in one stored value.
	 *
	 * @param mixed  $value       Text, JSON, serialized or plain array.
	 * @param string $upload_path Path of the uploads folder in URLs, for example "/wp-content/uploads".
	 * @return array{ids:int[], paths:string[]}
	 */
	public static function references( $value, string $upload_path ): array {
		$text = self::normalize( self::text( $value ) );
		return array(
			'ids'   => self::ids( $text ),
			'paths' => self::paths( $text, $upload_path ),
		);
	}

	/**
	 * Turns serialized values and arrays into JSON, so one set of rules fits all.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	public static function text( $value ): string {
		if ( is_string( $value ) && preg_match( '/^(?:a|O|s):\d+:/', $value ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Read only, objects are never created.
			$data  = @unserialize( $value, array( 'allowed_classes' => false ) );
			$value = false === $data ? $value : $data;
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Works without WordPress in the tests.
			$value = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Removes the escaping of JSON, block comments and builder tags.
	 *
	 * @param string $text Stored text.
	 * @return string
	 */
	public static function normalize( string $text ): string {
		if ( str_contains( $text, 'elementor-tag' ) ) {
			$text .= ' ' . rawurldecode( $text );
		}
		$text = str_ireplace(
			array( '\u0022', '\u0026', '\u002d', '\u002f', '\u003c', '\u003e', '&quot;', '&#34;', '&#034;', '&#8221;', '&#8243;', '&amp;' ),
			array( '"', '&', '-', '/', '<', '>', '"', '"', '"', '"', '"', '&' ),
			$text
		);
		// Broken text must not hide its references.
		return preg_replace( '#\\\\+(["/])#', '$1', $text ) ?? $text;
	}

	/**
	 * Attachment IDs in normalized text.
	 *
	 * @param string $text Normalized text.
	 * @return int[]
	 */
	public static function ids( string $text ): array {
		$found = array();
		$rules = array(
			'/\bwp-image-(\d+)/',
			'/\battachment_(\d+)\b/',
			'/["\'](?:' . self::ID_KEYS . ')["\']\s*:\s*["\']?(\d+)["\']?\s*[,}\]]/i',
			'/"(?:' . self::ID_KEYS . ')";(?:i:|s:\d+:")(\d+)/i',
			'/image-attachment-id["\']\s*,\s*["\']value["\']\s*:\s*["\']?(\d+)/',
			'/["\'](?:' . self::LIST_KEYS . ')["\']\s*:\s*[\["\']([\d\s,"\']+)[\]"\']/i',
			'/(?<![\w-])(?:' . self::LIST_KEYS . '|image|[\w-]*(?:image|media|attachment|logo|photo)_id)=["\']([\d\s,]+)["\']/i',
		);
		foreach ( $rules as $rule ) {
			if ( preg_match_all( $rule, $text, $matches ) ) {
				foreach ( $matches[1] as $list ) {
					preg_match_all( '/\d+/', $list, $numbers );
					$found = array_merge( $found, array_map( 'intval', $numbers[0] ) );
				}
			}
		}

		// Blocks with custom fields name each field twice: "photo":12 and "_photo":"field_…".
		if ( preg_match_all( '/"_([^"]+)"\s*:\s*"(field_[^"]+)"/', $text, $fields, PREG_SET_ORDER ) ) {
			foreach ( $fields as $field ) {
				if ( self::is_media_field( $field[2] ) && preg_match( '/"' . preg_quote( $field[1], '/' ) . '"\s*:\s*(\[[^\]]*\]|"?\d+"?)/', $text, $match ) ) {
					preg_match_all( '/\d+/', $match[1], $numbers );
					$found = array_merge( $found, array_map( 'intval', $numbers[0] ) );
				}
			}
		}
		return array_values( array_unique( array_filter( $found ) ) );
	}

	/**
	 * Whether a custom field (ACF) holds media. Unknown fields count as media.
	 *
	 * @param string $key Field key.
	 * @return bool
	 */
	public static function is_media_field( string $key ): bool {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return true;
		}
		$field = acf_get_field( $key );
		return ! is_array( $field ) || empty( $field['type'] ) || in_array( $field['type'], array( 'image', 'file', 'gallery', 'image_aspect_ratio_crop', 'focal_point', 'photo_gallery' ), true );
	}

	/**
	 * Files of the uploads folder in normalized text, relative to that folder.
	 *
	 * The host is ignored, so links to a CDN or an old domain count as well.
	 *
	 * @param string $text        Normalized text.
	 * @param string $upload_path Path of the uploads folder in URLs.
	 * @return string[]
	 */
	public static function paths( string $text, string $upload_path ): array {
		$upload_path = trim( $upload_path, '/' );
		if ( '' === $upload_path ) {
			return array();
		}
		$rule = '#' . preg_quote( $upload_path, '#' ) . '/([^\s"\'<>\\\\?\#&,;|()\[\]{}]+\.[a-z0-9]{2,5})#i';
		if ( false === preg_match_all( $rule . 'u', $text, $matches ) ) {
			preg_match_all( $rule, $text, $matches );
		}
		return array_values( array_unique( array_map( 'rawurldecode', $matches[1] ) ) );
	}

	/**
	 * Main files a path can belong to: generated sizes, scaled and edited
	 * images and other image types lead back to the library entry.
	 *
	 * @param string $path Path relative to the uploads folder.
	 * @return string[]
	 */
	public static function main_files( string $path ): array {
		$dot  = strrpos( $path, '.' );
		$type = false === $dot ? '' : strtolower( substr( $path, $dot + 1 ) );
		if ( ! in_array( $type, self::IMAGE_TYPES, true ) ) {
			return array( $path );
		}
		$stem = substr( $path, 0, $dot );
		// Optimizers append their type: photo.jpg.webp.
		$stem  = (string) preg_replace( '/\.(?:' . implode( '|', self::IMAGE_TYPES ) . ')$/i', '', $stem );
		$stems = array( $stem );
		foreach ( array( '/-\d+x\d+$/', '/-(?:scaled|rotated)$/', '/-e\d{10,}$/' ) as $suffix ) {
			$stem    = (string) preg_replace( $suffix, '', $stem );
			$stems[] = $stem;
		}
		// A new type is part of the name of a generated size: photo-jpg-300x200.webp.
		$stems[] = (string) preg_replace( '/-(?:' . implode( '|', self::IMAGE_TYPES ) . ')$/i', '', $stem );

		$files = array( $path );
		foreach ( array_unique( $stems ) as $name ) {
			foreach ( array_merge( array( substr( $path, $dot + 1 ) ), self::IMAGE_TYPES ) as $ending ) {
				$files[] = $name . '.' . $ending;
				$files[] = $name . '-scaled.' . $ending;
				$files[] = $name . '-rotated.' . $ending;
			}
		}
		return array_values( array_unique( $files ) );
	}
}
