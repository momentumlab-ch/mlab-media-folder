<?php
/**
 * Rebuilds the generated sizes of one image in the optimised format.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces only the smaller sizes. The main file, its URL and the link to the
 * uploaded original stay as they are.
 *
 * Replaced files stay on disk because pages can link to them directly. They
 * are listed in the backup sizes of WordPress, which deletes them together
 * with the image.
 */
final class Size_Rebuild {

	/**
	 * Backup-size key prefix. Never "-orig": WordPress restores those.
	 */
	const PREFIX = 'mlab-';

	const DONE    = 'done';
	const SKIPPED = 'skipped';
	const FAILED  = 'failed';

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_filter( 'wp_calculate_image_srcset_meta', array( $this, 'srcset_meta' ), 10, 4 );
	}

	/**
	 * Rebuild one image.
	 *
	 * @param int $id Attachment ID.
	 * @return string One of DONE, SKIPPED, FAILED.
	 */
	public static function run( int $id ): string {
		$meta   = wp_get_attachment_metadata( $id, true );
		$source = self::source( $id );
		$target = Image_Optimization::target_mime( (string) get_post_mime_type( $id ) );
		if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || empty( $meta['file'] ) || '' === $target ) {
			return self::SKIPPED;
		}
		$pending = array_filter( $meta['sizes'], static fn( $size ): bool => is_array( $size ) && ( $size['mime-type'] ?? '' ) !== $target );
		$wanted  = array_intersect_key( wp_get_registered_image_subsizes(), $pending );
		if ( ! $wanted ) {
			return self::SKIPPED;
		}
		if ( '' === $source ) {
			return self::FAILED;
		}

		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) ) {
			return self::FAILED;
		}
		// The original keeps the camera rotation as a flag; the sizes need it applied.
		$editor->maybe_exif_rotate();
		$created = $editor->multi_resize( $wanted );

		return self::store( $id, $meta, $created, dirname( $source ), $target );
	}

	/**
	 * Best source: the uploaded original, or the current file after an edit in WordPress.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function source( int $id ): string {
		$current = (string) get_attached_file( $id );
		$edited  = 1 === preg_match( '/-e\d{13}(-|\.)/', wp_basename( $current ) );
		$source  = $edited ? $current : (string) wp_get_original_image_path( $id );
		if ( '' === $source || ! is_readable( $source ) ) {
			$source = $current;
		}
		return '' !== $source && is_readable( $source ) ? $source : '';
	}

	/**
	 * Switch to the new sizes that are smaller and remember the replaced ones.
	 *
	 * @param int                 $id      Attachment ID.
	 * @param array<string,mixed> $meta    Current metadata.
	 * @param array<string,array> $created New sizes.
	 * @param string              $dir     Folder of the files.
	 * @param string              $target  Target MIME type.
	 * @return string
	 */
	private static function store( int $id, array $meta, array $created, string $dir, string $target ): string {
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$backups = is_array( $backups ) ? $backups : array();
		$changed = false;

		foreach ( $created as $name => $size ) {
			$old = $meta['sizes'][ $name ];
			if ( $size['file'] === $old['file'] || ( $size['mime-type'] ?? '' ) !== $target ) {
				continue;
			}
			$new_path = path_join( $dir, $size['file'] );
			Image_Optimization::clean( $new_path );
			clearstatcache( true, $new_path );
			$old_path = path_join( $dir, $old['file'] );
			if ( is_file( $old_path ) && filesize( $new_path ) >= filesize( $old_path ) ) {
				wp_delete_file( $new_path );
				continue;
			}
			$size['filesize'] = filesize( $new_path );

			$backups[ self::PREFIX . $name . '-' . substr( md5( $old['file'] ), 0, 8 ) ] = $old;

			$meta['sizes'][ $name ] = $size;
			$changed                = true;
		}

		if ( ! $changed ) {
			return $created ? self::SKIPPED : self::FAILED;
		}
		// Backups first: if the second write fails, no file is left without an owner.
		update_post_meta( $id, '_wp_attachment_backup_sizes', $backups );
		wp_update_attachment_metadata( $id, $meta );
		return self::DONE;
	}

	/**
	 * Keeps responsive images working in content that links to a replaced size.
	 *
	 * @param array  $image_meta    Image metadata.
	 * @param int[]  $size_array    Requested width and height.
	 * @param string $image_src     Image URL in the content.
	 * @param int    $attachment_id Attachment ID.
	 * @return array
	 */
	public function srcset_meta( $image_meta, $size_array, $image_src, $attachment_id ) {
		unset( $size_array );
		$backups = $attachment_id ? get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) : array();
		if ( ! is_array( $backups ) || ! is_array( $image_meta ) ) {
			return $image_meta;
		}
		$replaced = array();
		foreach ( $backups as $key => $size ) {
			if ( str_starts_with( (string) $key, self::PREFIX ) ) {
				$replaced[ $key ] = $size;
			}
		}
		if ( $replaced && in_array( wp_basename( (string) $image_src ), array_column( $replaced, 'file' ), true ) ) {
			$image_meta['sizes'] = $replaced;
		}
		return $image_meta;
	}
}
