<?php
/**
 * Replace the file of an attachment and keep its address.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The new file takes the place of the uploaded original. Every address the old
 * file had (main file, image sizes, earlier edits) then shows the new content.
 * If a step fails, the old files and data are put back.
 */
final class File_Replace {

	/**
	 * Attachment meta with the files that a running replacement saved.
	 */
	const STATE_META = '_mlab_mf_replace_state';

	/**
	 * Seconds after which an unfinished replacement counts as aborted.
	 */
	const TIMEOUT = 600;

	const SUFFIX = '.mlab-old';

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'recover' ), 5 );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/replace/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => static fn( $request ): bool => current_user_can( 'upload_files' ) && ( new Rest_Controller() )->can_edit_attachment( $request ),
				'args'                => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * File endings the user may choose, for example ".jpg,.jpeg". Empty when a
	 * file cannot be replaced.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function accepts( int $id ): string {
		if ( ! Features::available( 'file_replace' ) || ! current_user_can( 'upload_files' ) ) {
			return '';
		}
		$type = wp_check_filetype( self::target( $id ) )['type'];
		$ends = $type ? array_keys( get_allowed_mime_types(), $type, true ) : array();
		return $ends ? '.' . str_replace( '|', ',.', implode( '|', $ends ) ) : '';
	}

	/**
	 * POST /replace/{id}
	 *
	 * @param WP_REST_Request $request Request with the file in the field "file".
	 */
	public function handle( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! Features::available( 'file_replace' ) ) {
			return self::error( 'pro_required', __( 'Replacing files requires MomentumLab Media Folder Pro.', 'mlab-media-folder' ), 403 );
		}
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) || ! is_array( $files['file'] ) || is_array( $files['file']['name'] ?? array() ) ) {
			return self::error( 'no_file', __( 'Please choose a file.', 'mlab-media-folder' ), 400 );
		}
		$target = self::target( $id );
		if ( '' === $target ) {
			return self::error( 'not_local', __( 'This file is not stored on this server and cannot be replaced here.', 'mlab-media-folder' ), 409 );
		}
		if ( Health::others_sharing_file( $id, 1 ) || self::touches_others( $id, $target ) ) {
			return self::error( 'shared', __( 'Another entry in the library uses the same file. Clear up the duplicates first.', 'mlab-media-folder' ), 409 );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$new = self::receive( $files['file'], $target );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$result = self::replace( $id, $target, $new );
		if ( is_file( $new ) ) {
			wp_delete_file( $new );
		}
		return is_wp_error( $result ) ? $result : ( new Rest_Controller() )->attachment( $request );
	}

	/**
	 * Path that the new file takes: the uploaded original, or the current file
	 * after an edit in WordPress. Empty when the file is not in the uploads folder.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function target( int $id ): string {
		$relative = Content_Audit::safe_relative_path( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		$uploads  = wp_get_upload_dir();
		$base     = realpath( (string) $uploads['basedir'] );
		if ( null === $relative || false === $base ) {
			return '';
		}
		$main   = path_join( $uploads['basedir'], $relative );
		$meta   = wp_get_attachment_metadata( $id, true );
		$name   = wp_basename( $main );
		$source = is_array( $meta ) ? wp_basename( (string) ( $meta['original_image'] ?? '' ) ) : '';
		// After an edit WordPress still names the upload as original, although the edit is the current picture.
		if ( '' !== $source && ( ! self::is_edit( $name ) || self::is_edit( $source ) ) ) {
			$name = $source;
		}
		$dir = realpath( dirname( $main ) );
		if ( false === $dir || ! str_starts_with( wp_normalize_path( $dir ) . '/', trailingslashit( wp_normalize_path( $base ) ) ) ) {
			return '';
		}
		$path = path_join( dirname( $main ), $name );
		return is_link( $path ) ? '' : $path;
	}

	/**
	 * Whether a file name comes from the image editor of WordPress.
	 *
	 * @param string $name File name.
	 */
	private static function is_edit( string $name ): bool {
		return 1 === preg_match( '/-e\d{13}(-|\.)/', $name );
	}

	/**
	 * Whether another entry owns a file whose name WordPress could use for a
	 * size of this one. Creating the sizes would overwrite it.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $target Path to replace.
	 */
	private static function touches_others( int $id, string $target ): bool {
		global $wpdb;

		$folder = dirname( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		$stem   = pathinfo( $target, PATHINFO_FILENAME );
		$prefix = ( '.' === $folder ? '' : $folder . '/' ) . $stem . '-';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lookup by name, no API equivalent.
		$files = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id <> %d AND meta_value LIKE %s", $id, $wpdb->esc_like( $prefix ) . '%' ) );
		return (bool) preg_grep( '/^' . preg_quote( $prefix, '/' ) . '(\d+x\d+|scaled|rotated)\./i', $files );
	}

	/**
	 * Lets WordPress check and store the upload, then compares the type.
	 *
	 * @param array  $file   Entry of the upload.
	 * @param string $target Path that will be replaced.
	 * @return string|WP_Error Path of the received file.
	 */
	private static function receive( array $file, string $target ) {
		$wanted = wp_check_filetype( $target );
		if ( ! $wanted['type'] ) {
			return self::error( 'type', __( 'This file type cannot be replaced.', 'mlab-media-folder' ), 400 );
		}
		$moved = wp_handle_upload( $file, array( 'test_form' => false ) );
		if ( ! empty( $moved['error'] ) || empty( $moved['file'] ) ) {
			return self::error( 'upload', (string) ( $moved['error'] ?? __( 'That did not work. Please try again.', 'mlab-media-folder' ) ), 400 );
		}
		if ( $moved['type'] !== $wanted['type'] ) {
			wp_delete_file( $moved['file'] );
			return self::error(
				'type',
				/* translators: %s: file extension, for example JPG. */
				sprintf( __( 'Please choose a file of the same type (%s). Otherwise the address would change.', 'mlab-media-folder' ), strtoupper( $wanted['ext'] ) ),
				400
			);
		}
		if ( self::is_raster( $wanted['type'] ) && is_wp_error( wp_get_image_editor( $moved['file'] ) ) ) {
			wp_delete_file( $moved['file'] );
			return self::error( 'damaged', __( 'The server cannot read this image. Save it again or choose a smaller one.', 'mlab-media-folder' ), 400 );
		}
		return $moved['file'];
	}

	/**
	 * Images WordPress creates sizes for.
	 *
	 * @param string $mime MIME type.
	 */
	private static function is_raster( string $mime ): bool {
		return str_starts_with( $mime, 'image/' ) && 'image/svg+xml' !== $mime;
	}

	/**
	 * Exchanges the file, with a way back.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $target Path to replace.
	 * @param string $source New file.
	 * @return true|WP_Error
	 */
	public static function replace( int $id, string $target, string $source ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$lock = 'mlab_mf_replace_' . $id;
		if ( ! \WP_Upgrader::create_lock( $lock, self::TIMEOUT ) ) {
			return self::error( 'busy', __( 'This file is being replaced right now. Please wait a moment.', 'mlab-media-folder' ), 409 );
		}
		// Also runs after a fatal error, for example when the memory or time limit is reached.
		register_shutdown_function(
			static function () use ( $id, $lock ): void {
				self::recover( $id );
				\WP_Upgrader::release_lock( $lock );
			}
		);
		self::recover( $id );
		$result = self::exchange( $id, $target, $source );
		\WP_Upgrader::release_lock( $lock );
		return $result;
	}

	/**
	 * Undoes a replacement that did not finish.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function recover( $id ): void {
		$id    = (int) $id;
		$state = get_post_meta( $id, self::STATE_META, true );
		if ( is_array( $state ) ) {
			self::restore( $id, $state );
		}
	}

	/**
	 * Saves the old files, puts the new one in place and renews all addresses.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $target Path to replace.
	 * @param string $source New file.
	 * @return true|WP_Error
	 */
	private static function exchange( int $id, string $target, string $source ) {

		$old   = self::known_files( $id );
		$state = array(
			'files'    => array_column( $old, 'file' ),
			'target'   => wp_basename( $target ),
			'attached' => get_post_meta( $id, '_wp_attached_file', true ),
			'metadata' => get_post_meta( $id, '_wp_attachment_metadata', true ),
			'backups'  => get_post_meta( $id, '_wp_attachment_backup_sizes', true ),
		);
		update_post_meta( $id, self::STATE_META, wp_slash( $state ) );

		$dir = dirname( $target );
		foreach ( $old as $file ) {
			$path = path_join( $dir, $file['file'] );
			if ( is_file( $path ) && ! copy( $path, $path . self::SUFFIX ) ) {
				self::restore( $id, $state );
				return self::error( 'write', __( 'The server could not save the old file. Nothing was changed. Check the free disk space.', 'mlab-media-folder' ), 500 );
			}
		}
		if ( ! copy( $source, $target ) || ! self::rebuild( $id, $target, $old ) ) {
			self::restore( $id, $state );
			return self::error( 'failed', __( 'The file could not be replaced. The old file is still in place.', 'mlab-media-folder' ), 500 );
		}

		self::drop_copies( $dir, $state['files'] );
		delete_post_meta( $id, self::STATE_META );
		self::finish( $id );
		return true;
	}

	/**
	 * Files of an attachment with their dimensions, without duplicates.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,array{file:string,width:int,height:int,mime-type:string}>
	 */
	private static function known_files( int $id ): array {
		$meta  = wp_get_attachment_metadata( $id, true );
		$meta  = is_array( $meta ) ? $meta : array();
		$main  = (string) get_attached_file( $id, true );
		$files = array();
		$add   = static function ( $name, array $size = array() ) use ( &$files, $main ): void {
			$name = wp_basename( (string) $name );
			if ( '' === $name || isset( $files[ $name ] ) ) {
				return;
			}
			if ( empty( $size['width'] ) || empty( $size['height'] ) ) {
				$path = path_join( dirname( $main ), $name );
				$real = is_file( $path ) ? wp_getimagesize( $path ) : false;
				$size = array(
					'width'  => $real ? $real[0] : 0,
					'height' => $real ? $real[1] : 0,
				);
			}
			$files[ $name ] = array(
				'file'      => $name,
				'width'     => (int) $size['width'],
				'height'    => (int) $size['height'],
				'mime-type' => (string) wp_check_filetype( $name )['type'],
			);
		};

		$add( $main );
		$add( $meta['original_image'] ?? '' );
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		foreach ( array( $meta['sizes'] ?? array(), $backups ) as $sizes ) {
			foreach ( is_array( $sizes ) ? $sizes : array() as $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) ) {
					$add( $size['file'], $size );
				}
			}
		}
		return $files;
	}

	/**
	 * Creates the image sizes and renews every other old address.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $target Path of the new file.
	 * @param array  $old    Result of known_files().
	 */
	private static function rebuild( int $id, string $target, array $old ): bool {
		$mime = (string) wp_check_filetype( $target )['type'];
		// WordPress switches to the scaled file itself when the image is large.
		update_attached_file( $id, $target );
		if ( ! self::is_raster( $mime ) ) {
			// Preview pictures of a PDF: WordPress creates them again under the same names.
			foreach ( array_diff( array_keys( $old ), array( wp_basename( $target ) ) ) as $name ) {
				wp_delete_file( path_join( dirname( $target ), $name ) );
			}
		}
		$meta = wp_generate_attachment_metadata( $id, $target );
		if ( self::is_raster( $mime ) && ( ! is_array( $meta ) || empty( $meta['width'] ) ) ) {
			return false;
		}
		$meta = is_array( $meta ) ? $meta : array();
		wp_update_attachment_metadata( $id, $meta );

		if ( ! self::is_raster( $mime ) ) {
			return true;
		}
		$current = array( wp_basename( $target ), wp_basename( (string) get_attached_file( $id, true ) ) );
		$current = array_merge( $current, array_column( array_filter( (array) ( $meta['sizes'] ?? array() ), 'is_array' ), 'file' ) );
		$others  = array_diff_key( $old, array_flip( $current ) );
		return ! $others || self::renew_addresses( $id, $target, $others, self::ratio( $old ) );
	}

	/**
	 * Width to height of the old image. The main file comes first; the upload
	 * itself can lie on its side when a phone stored the rotation as a flag.
	 *
	 * @param array $old Known files.
	 */
	private static function ratio( array $old ): float {
		$full = reset( $old );
		return $full && $full['height'] > 0 ? $full['width'] / $full['height'] : 0.0;
	}

	/**
	 * Writes the new picture to addresses that are no longer part of the image
	 * sizes. Pages can link to them directly.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $picture New picture.
	 * @param array  $others  Old files to renew.
	 * @param float  $ratio   Ratio of the old image, to tell cropped sizes apart.
	 */
	private static function renew_addresses( int $id, string $picture, array $others, float $ratio ): bool {
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$backups = is_array( $backups ) ? $backups : array();
		$listed  = array_column( array_filter( $backups, 'is_array' ), 'file' );
		$keep    = static fn(): array => array();
		$done    = true;

		// The address decides the format here, not the optimisation settings.
		add_filter( 'image_editor_output_format', $keep, 999 );
		foreach ( $others as $name => $size ) {
			$path   = path_join( dirname( $picture ), $name );
			$editor = wp_get_image_editor( $picture );
			if ( is_wp_error( $editor ) ) {
				$done = false;
				break;
			}
			$editor->maybe_exif_rotate();
			if ( $size['width'] && $size['height'] ) {
				$cropped = $ratio > 0 && abs( $size['width'] - $size['height'] * $ratio ) > max( 2, $ratio * 2 );
				// Returns an error when the new picture is smaller; it is then used as it is.
				$editor->resize( $size['width'], $size['height'], $cropped );
			}
			$saved = $editor->save( $path, $size['mime-type'] );
			// WordPress writes the file ending in lower case; the address must not change.
			if ( is_wp_error( $saved ) || ( wp_basename( $saved['path'] ) !== $name && ! rename( $saved['path'], $path ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$done = false;
				break;
			}
			foreach ( $backups as $key => $backup ) {
				if ( is_array( $backup ) && ( $backup['file'] ?? '' ) === $name ) {
					$backups[ $key ]['width']  = (int) $saved['width'];
					$backups[ $key ]['height'] = (int) $saved['height'];
				}
			}
			Image_Optimization::clean( $path );
			if ( ! in_array( $name, $listed, true ) ) {
				// Listed here, WordPress deletes the file together with the image.
				$backups[ Size_Rebuild::PREFIX . 'replaced-' . substr( md5( $name ), 0, 8 ) ] = array(
					'file'      => $name,
					'width'     => (int) $saved['width'],
					'height'    => (int) $saved['height'],
					'mime-type' => $size['mime-type'],
				);
			}
		}
		remove_filter( 'image_editor_output_format', $keep, 999 );
		update_post_meta( $id, '_wp_attachment_backup_sizes', wp_slash( $backups ) );
		return $done;
	}

	/**
	 * Puts the old files and data back.
	 *
	 * @param int   $id    Attachment ID.
	 * @param array $state Saved state.
	 */
	private static function restore( int $id, array $state ): void {
		$uploads = wp_get_upload_dir();
		$dir     = dirname( path_join( $uploads['basedir'], (string) $state['attached'] ) );
		foreach ( self::known_files( $id ) as $file ) {
			if ( ! in_array( $file['file'], $state['files'], true ) ) {
				wp_delete_file( path_join( $dir, $file['file'] ) );
			}
		}
		foreach ( $state['files'] as $name ) {
			$path = path_join( $dir, $name );
			if ( is_file( $path . self::SUFFIX ) ) {
				copy( $path . self::SUFFIX, $path );
			}
		}
		update_post_meta( $id, '_wp_attached_file', wp_slash( $state['attached'] ) );
		foreach ( array(
			'_wp_attachment_metadata'     => $state['metadata'],
			'_wp_attachment_backup_sizes' => $state['backups'],
		) as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
		self::drop_copies( $dir, $state['files'] );
		delete_post_meta( $id, self::STATE_META );
	}

	/**
	 * Deletes the safety copies.
	 *
	 * @param string   $dir   Folder.
	 * @param string[] $names File names.
	 */
	private static function drop_copies( string $dir, array $names ): void {
		foreach ( $names as $name ) {
			$copy = path_join( $dir, $name . self::SUFFIX );
			if ( is_file( $copy ) ) {
				wp_delete_file( $copy );
			}
		}
	}

	/**
	 * Tells WordPress, caches and the audits about the new content.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function finish( int $id ): void {
		delete_post_meta( $id, Content_Audit::HASH_META );
		delete_post_meta( $id, Content_Audit::SIG_META );
		update_post_meta( $id, Duplicate_Upload::SOURCE_META, (string) hash_file( 'sha256', self::target( $id ) ) );
		wp_update_post( array( 'ID' => $id ) );
		clean_attachment_cache( $id );
		Content_Audit::restart_scan();
		Background_Audit::restart_scan();

		/**
		 * Fires after the file of an attachment was replaced. Cache and CDN
		 * plugins can use it to clear the old version.
		 *
		 * @param int $id Attachment ID.
		 */
		do_action( 'mlab_media_folder_file_replaced', $id );
	}

	/**
	 * Error for the REST answer.
	 *
	 * @param string $code    Code.
	 * @param string $message Message for the user.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( 'mlab_media_folder_replace_' . $code, $message, array( 'status' => $status ) );
	}
}
