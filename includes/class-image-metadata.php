<?php
/**
 * Removes private metadata from generated images.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Cleans EXIF data without touching the visible image.
 */
final class Image_Metadata {

	/**
	 * EXIF tag that points to the GPS block.
	 */
	const GPS_POINTER = 0x8825;

	/**
	 * Bytes per value for each EXIF data type.
	 */
	const TYPE_SIZES = array( 0, 1, 1, 2, 4, 8, 1, 1, 2, 4, 8, 4, 8 );

	/**
	 * Apply one privacy policy to a generated image file.
	 *
	 * @param string $path    Image path.
	 * @param string $policy  'strip_gps' or 'strip_all'.
	 * @param int    $quality Output quality for WebP/AVIF, 0 to keep the default.
	 */
	public static function clean( string $path, string $policy, int $quality = 0 ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local file written by WordPress.
		if ( ! class_exists( 'Imagick' ) || ! is_file( $path ) || ! is_writable( $path ) ) {
			return;
		}

		try {
			$image    = new \Imagick( $path );
			$profiles = $image->getImageProfiles( '*', true );
			if ( 'strip_all' === $policy ) {
				$image->stripImage();
				if ( ! empty( $profiles['icc'] ) ) {
					// The colour profile is not private; without it colours would change.
					$image->profileImage( 'icc', $profiles['icc'] );
				}
			} elseif ( ! self::strip_location( $image, $profiles ) ) {
				$image->clear();
				return;
			}
			if ( 0 < $quality && in_array( $image->getImageFormat(), array( 'WEBP', 'AVIF' ), true ) ) {
				$image->setImageCompressionQuality( $quality );
			}
			$image->writeImage( $path );
			$image->clear();
		} catch ( \Throwable $error ) {
			// Privacy cleanup is best effort and must never break an upload.
			unset( $error );
		}
	}

	/**
	 * Removes the location from the metadata of an open image.
	 *
	 * @param \Imagick             $image    Image.
	 * @param array<string,string> $profiles Its metadata profiles.
	 * @return bool Whether something changed.
	 */
	private static function strip_location( \Imagick $image, array $profiles ): bool {
		$changed = false;
		if ( ! empty( $profiles['xmp'] ) && false !== stripos( $profiles['xmp'], 'GPS' ) ) {
			$image->removeImageProfile( 'xmp' );
			$changed = true;
		}
		if ( ! empty( $profiles['exif'] ) ) {
			$exif = self::without_gps( $profiles['exif'] );
			if ( $exif !== $profiles['exif'] ) {
				$image->removeImageProfile( 'exif' );
				if ( '' !== $exif ) {
					$image->profileImage( 'exif', $exif );
				}
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * Blanks the GPS block of an EXIF profile.
	 *
	 * @param string $exif EXIF profile.
	 * @return string Same length with an empty GPS block; '' when the data cannot be read safely.
	 */
	public static function without_gps( string $exif ): string {
		$base  = str_starts_with( $exif, "Exif\0\0" ) ? 6 : 0;
		$order = substr( $exif, $base, 2 );
		if ( 'II' !== $order && 'MM' !== $order ) {
			return '';
		}
		$size = strlen( $exif );
		$read = static function ( int $offset, int $bytes ) use ( $exif, $size, $order ): int {
			if ( 0 > $offset || $offset + $bytes > $size ) {
				throw new \OutOfRangeException( 'EXIF offset' );
			}
			$format = 2 === $bytes ? ( 'II' === $order ? 'v' : 'n' ) : ( 'II' === $order ? 'V' : 'N' );
			return (int) unpack( $format, substr( $exif, $offset, $bytes ) )[1];
		};

		try {
			$directory = $base + $read( $base + 4, 4 );
			$entries   = $read( $directory, 2 );
			for ( $index = 0; $index < $entries; $index++ ) {
				$entry = $directory + 2 + $index * 12;
				if ( self::GPS_POINTER === $read( $entry, 2 ) ) {
					$exif = self::blank_directory( $exif, $base, $base + $read( $entry + 8, 4 ), $read );
				}
			}
		} catch ( \OutOfRangeException $error ) {
			return '';
		}
		return $exif;
	}

	/**
	 * Overwrites one EXIF directory and its values with zeros.
	 *
	 * @param string   $exif      EXIF profile.
	 * @param int      $base      Start of the TIFF data.
	 * @param int      $directory Start of the directory.
	 * @param callable $read      Bounds-checked integer reader.
	 * @return string
	 */
	private static function blank_directory( string $exif, int $base, int $directory, callable $read ): string {
		$entries = $read( $directory, 2 );
		for ( $index = 0; $index < $entries; $index++ ) {
			$entry  = $directory + 2 + $index * 12;
			$length = ( self::TYPE_SIZES[ $read( $entry + 2, 2 ) ] ?? 0 ) * $read( $entry + 4, 4 );
			if ( 4 < $length ) {
				$exif = self::blank( $exif, $base + $read( $entry + 8, 4 ), $length );
			}
		}
		return self::blank( $exif, $directory, 2 + $entries * 12 );
	}

	/**
	 * Overwrites a range with zeros.
	 *
	 * @param string $data   Data.
	 * @param int    $offset Start.
	 * @param int    $length Number of bytes.
	 * @return string
	 * @throws \OutOfRangeException When the range is outside the data.
	 */
	private static function blank( string $data, int $offset, int $length ): string {
		if ( 0 > $offset || $offset + $length > strlen( $data ) ) {
			throw new \OutOfRangeException( 'EXIF range' );
		}
		return substr_replace( $data, str_repeat( "\0", $length ), $offset, $length );
	}
}
