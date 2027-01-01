<?php
/**
 * Download a folder with its subfolders as a ZIP archive.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Contains only files the user may see in the media library.
 */
final class Folder_Zip {

	const ACTION = 'mlab_media_folder_zip';

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'download' ) );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/folders/(?P<id>\d+)/zip',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'prepare' ),
				'permission_callback' => array( new Rest_Controller(), 'can_use' ),
			)
		);
	}

	/**
	 * GET /folders/{id}/zip: number of files, size and address of the download.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function prepare( WP_REST_Request $request ) {
		$id    = (int) $request['id'];
		$files = self::files( $id );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		return rest_ensure_response(
			array(
				'files' => count( $files ),
				'size'  => size_format( array_sum( array_column( $files, 'size' ) ), 1 ),
				'url'   => add_query_arg(
					array(
						'action'   => self::ACTION,
						'folder'   => $id,
						'_wpnonce' => wp_create_nonce( self::ACTION . $id ),
					),
					admin_url( 'admin-post.php' )
				),
			)
		);
	}

	/**
	 * Sends the archive.
	 */
	public function download(): void {
		$id = isset( $_GET['folder'] ) ? absint( $_GET['folder'] ) : 0;
		check_admin_referer( self::ACTION . $id );
		if ( ! current_user_can( Plugin::use_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to download this folder.', 'mlab-media-folder' ), '', array( 'response' => 403 ) );
		}
		$files = self::files( $id );
		if ( is_wp_error( $files ) ) {
			wp_die( esc_html( 'Media Folder: ' . $files->get_error_message() ), '', array( 'response' => 400 ) );
		}

		$path = Folders::path( $id );
		$name = self::clean( (string) end( $path ) ) . '.zip';
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The size is announced.
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close(); // Other pages of this user must not wait for the download.
		}
		while ( ob_get_level() > 0 && ob_end_clean() ) {
			continue;
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Length: ' . Zip_Stream::length( $files ) );
		header( 'Content-Encoding: identity' );
		header( 'X-Accel-Buffering: no' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', '\\' ), '', remove_accents( $name ) ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		Zip_Stream::send( $files );
		exit;
	}

	/**
	 * Files of a folder and its subfolders.
	 *
	 * @param int $id Folder ID.
	 * @return array<int,array{path:string,name:string,size:int}>|WP_Error
	 */
	public static function files( int $id ) {
		if ( ! Features::available( 'folder_zip' ) ) {
			return new WP_Error( 'mlab_media_folder_pro_required', __( 'Downloading folders requires MomentumLab Media Folder Pro.', 'mlab-media-folder' ), array( 'status' => 403 ) );
		}
		$folders = self::folders( $id );
		if ( ! $folders ) {
			return new WP_Error( 'mlab_media_folder_not_found', __( 'This folder does not exist.', 'mlab-media-folder' ), array( 'status' => 404 ) );
		}

		$ids   = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => array( 'inherit', 'private' ),
				'posts_per_page'   => Zip_Stream::MAX_FILES + 1,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => false,
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy'         => Taxonomy::NAME,
						'terms'            => array_keys( $folders ),
						'include_children' => false,
					),
				),
			)
		);
		$files = array();
		$seen  = array();
		$names = array();
		$bytes = 0;
		$limit = self::max_bytes();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			update_object_term_cache( $chunk, 'attachment' );
			foreach ( $chunk as $attachment ) {
				$path = self::source( (int) $attachment );
				if ( '' === $path || isset( $seen[ $path ] ) || ! Folder_Permissions::can_access_attachment( (int) $attachment ) ) {
					continue;
				}
				$seen[ $path ] = true;
				$folder        = current( array_intersect( Folders::all_of_attachment( (int) $attachment ), array_keys( $folders ) ) );
				$size          = (int) filesize( $path );
				$bytes        += $size;
				$files[]       = array(
					'path' => $path,
					'name' => self::unique( $folders[ $folder ] ?? '', wp_basename( $path ), $names ),
					'size' => $size,
				);
				if ( $bytes > $limit || count( $files ) > Zip_Stream::MAX_FILES ) {
					/* translators: %s: size, for example 2 GB. */
					return new WP_Error( 'mlab_media_folder_zip_large', sprintf( __( 'This folder is larger than %s or has too many files. Please download its subfolders one by one.', 'mlab-media-folder' ), size_format( $limit ) ), array( 'status' => 413 ) );
				}
			}
			// Details of many thousand files would fill the memory.
			wp_cache_delete_multiple( $chunk, 'post_meta' );
		}
		if ( ! $files ) {
			return new WP_Error( 'mlab_media_folder_zip_empty', __( 'This folder contains no files.', 'mlab-media-folder' ), array( 'status' => 404 ) );
		}
		return $files;
	}

	/**
	 * Largest download.
	 */
	private static function max_bytes(): int {
		/**
		 * Filters the largest total size of a folder download.
		 *
		 * @param int $bytes Default 2 GB, at most about 4 GB.
		 */
		return min( Zip_Stream::MAX_BYTES, PHP_INT_MAX - MB_IN_BYTES * 50, max( 1, (int) apply_filters( 'mlab_media_folder_zip_max_bytes', 2 * GB_IN_BYTES ) ) );
	}

	/**
	 * The folder and its visible subfolders: ID => path inside the archive.
	 *
	 * @param int $id Folder ID.
	 * @return array<int,string>
	 */
	private static function folders( int $id ): array {
		$found = array();
		$depth = null;
		$parts = array();
		foreach ( Folders::flattened_tree() as $folder ) {
			if ( $folder['id'] === $id ) {
				$depth        = $folder['depth'];
				$found[ $id ] = '';
				continue;
			}
			if ( null === $depth ) {
				continue;
			}
			if ( $folder['depth'] <= $depth ) {
				break;
			}
			$parts                  = array_slice( $parts, 0, $folder['depth'] - $depth - 1 );
			$parts[]                = self::clean( $folder['name'] );
			$found[ $folder['id'] ] = implode( '/', $parts ) . '/';
		}
		return $found;
	}

	/**
	 * Best available file of an entry: the uploaded original, else the main file.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function source( int $id ): string {
		$base = realpath( wp_get_upload_dir()['basedir'] );
		foreach ( array( wp_get_original_image_path( $id ), get_attached_file( $id ) ) as $path ) {
			$real = is_string( $path ) ? realpath( $path ) : false;
			if ( $base && $real && is_file( $real ) && is_readable( $real ) && str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}
		return '';
	}

	/**
	 * Name that every operating system accepts.
	 *
	 * @param string $name Name.
	 */
	private static function clean( string $name ): string {
		$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '-', $name ), " .\t" );
		return '' === $name ? '-' : $name;
	}

	/**
	 * Name inside the archive; equal names get a number.
	 *
	 * @param string             $folder Folder path with "/" at the end.
	 * @param string             $name   File name.
	 * @param array<string,bool> $names  Names in use.
	 */
	private static function unique( string $folder, string $name, array &$names ): string {
		$name  = self::clean( $name );
		$dot   = strrpos( $name, '.' );
		$stem  = false === $dot ? $name : substr( $name, 0, $dot );
		$end   = false === $dot ? '' : substr( $name, $dot );
		$full  = $folder . $name;
		$count = 2;
		while ( isset( $names[ mb_strtolower( $full ) ] ) ) {
			$full = $folder . $stem . '-' . $count . $end;
			++$count;
		}
		$names[ mb_strtolower( $full ) ] = true;
		return $full;
	}
}
