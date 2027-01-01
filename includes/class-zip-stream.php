<?php
/**
 * Sends files as a ZIP archive without a temporary file.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Writes an uncompressed ZIP (images are already compressed). The download
 * starts at once, needs no disk space and hardly any memory, and the exact
 * size is known in advance, so an interrupted download is noticed.
 */
final class Zip_Stream {

	/**
	 * Limits: size without the 64-bit extension of the format, number of files for memory and time.
	 */
	const MAX_BYTES = 4200000000;
	const MAX_FILES = 20000;

	/**
	 * Size of the finished archive.
	 *
	 * @param array<int,array{path:string,name:string,size:int}> $files Files.
	 */
	public static function length( array $files ): int {
		$length = 22;
		foreach ( $files as $file ) {
			$length += 76 + 2 * strlen( $file['name'] ) + $file['size'];
		}
		return $length;
	}

	/**
	 * Outputs the archive.
	 *
	 * @param array<int,array{path:string,name:string,size:int}> $files Files; names are UTF-8 with "/" between folders.
	 * @return bool False when a file changed or vanished meanwhile; the output is then incomplete.
	 */
	public static function send( array $files ): bool {
		$directory = '';
		$offset    = 0;
		foreach ( $files as $file ) {
			$hash = is_readable( $file['path'] ) ? hash_file( 'crc32b', $file['path'], true ) : false;
			if ( ! $hash ) {
				return false;
			}
			$stamp = getdate( max( 315619200, (int) filemtime( $file['path'] ) ) );
			$time  = ( $stamp['hours'] << 11 ) | ( $stamp['minutes'] << 5 ) | ( $stamp['seconds'] >> 1 );
			$date  = ( min( 127, $stamp['year'] - 1980 ) << 9 ) | ( $stamp['mon'] << 5 ) | $stamp['mday'];
			// Version 2.0, UTF-8 names, stored without compression.
			$common = pack( 'vvvvv', 20, 0x0800, 0, $time, $date ) . strrev( $hash ) . pack( 'VVvv', $file['size'], $file['size'], strlen( $file['name'] ), 0 );

			echo "PK\x03\x04" . $common . $file['name']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary archive.
			if ( ! self::copy( $file['path'], $file['size'] ) ) {
				return false;
			}
			$directory .= "PK\x01\x02" . pack( 'v', 20 ) . $common . pack( 'vvvVV', 0, 0, 0, 0, $offset ) . $file['name'];
			$offset    += 30 + strlen( $file['name'] ) + $file['size'];
		}
		$count = count( $files );
		echo $directory . "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, $count, $count, strlen( $directory ), $offset, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary archive.
		flush();
		return true;
	}

	/**
	 * Outputs exactly the announced number of bytes of a file.
	 *
	 * @param string $path File.
	 * @param int    $size Bytes.
	 */
	private static function copy( string $path, int $size ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem would load the whole file into memory.
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		while ( $size > 0 && ! connection_aborted() ) {
			$part = fread( $handle, min( 262144, $size ) );
			if ( false === $part || '' === $part ) {
				break;
			}
			echo $part; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary archive.
			flush();
			$size -= strlen( $part );
		}
		fclose( $handle );
		// phpcs:enable
		return 0 === $size;
	}
}
