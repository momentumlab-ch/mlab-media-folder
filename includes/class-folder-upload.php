<?php
/**
 * Uploads a folder from the computer with its subfolders.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the folders. The files themselves go through the normal upload of
 * WordPress, one by one, with the target folder.
 */
final class Folder_Upload {

	const MAX_PATHS = 500;

	const MAX_DEPTH = 20;

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/folders/paths',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( new Rest_Controller(), 'can_manage' ),
				'args'                => array(
					'parent' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'paths'  => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => self::MAX_PATHS,
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * POST /folders/paths: "Event/Photos" becomes two nested folders.
	 * Existing folders are used again.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create( WP_REST_Request $request ) {
		$parent = (int) $request['parent'];
		$ids    = array();
		$failed = array();
		foreach ( array_unique( array_map( 'strval', (array) $request['paths'] ) ) as $path ) {
			$id = self::folder( $path, $parent, $ids );
			if ( is_wp_error( $id ) ) {
				$failed[ $path ] = $id->get_error_message();
			}
		}
		return rest_ensure_response(
			array(
				'folders' => (object) $ids,
				'failed'  => (object) $failed,
			)
		);
	}

	/**
	 * Finds or creates one path.
	 *
	 * @param string            $path   Path with slashes.
	 * @param int               $target Target folder.
	 * @param array<string,int> $ids    Known folders by path, extended here.
	 * @return int|\WP_Error Folder ID.
	 */
	private static function folder( string $path, int $target, array &$ids ) {
		$above = '';
		$id    = $target;
		foreach ( array_slice( explode( '/', $path ), 0, self::MAX_DEPTH ) as $segment ) {
			$above .= ( '' === $above ? '' : '/' ) . $segment;
			if ( isset( $ids[ $above ] ) ) {
				$id = $ids[ $above ];
				continue;
			}
			$name = Folders::sanitize_name( $segment );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
			$found = Migration::find_child_by_name( $name, $id );
			if ( ! $found || ! Folder_Permissions::can_access( $found ) ) {
				// Also says so when the name belongs to a folder the user must not use.
				$folder = Folders::create( $name, $id );
				if ( is_wp_error( $folder ) ) {
					return $folder;
				}
				$found = $folder['id'];
			}
			$id            = (int) $found;
			$ids[ $above ] = $id;
		}
		return $id;
	}

	/**
	 * Loads the dialog on the media library screen.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( 'upload.php' !== $hook_suffix || ! current_user_can( 'upload_files' ) || ! current_user_can( Plugin::manage_capability() ) || ! wp_script_is( 'mlab-media-folder-workspace', 'enqueued' ) ) {
			return;
		}
		$file = 'assets/js/folder-upload.js';
		wp_enqueue_script( 'mlab-media-folder-upload', MLAB_MEDIA_FOLDER_URL . $file, array( 'jquery', 'wp-api-fetch', 'mlab-media-folder-workspace' ), MLAB_MEDIA_FOLDER_VERSION . '.' . (int) filemtime( MLAB_MEDIA_FOLDER_DIR . $file ), true );
		wp_localize_script(
			'mlab-media-folder-upload',
			'mlabMediaFolderUpload',
			array(
				'restPath'   => '/' . Rest_Controller::NAMESPACE,
				'url'        => admin_url( 'async-upload.php' ),
				'nonce'      => wp_create_nonce( 'media-form' ),
				'param'      => Query::PARAM,
				'maxBytes'   => wp_max_upload_size(),
				'maxPaths'   => self::MAX_PATHS,
				'extensions' => explode( '|', implode( '|', array_keys( get_allowed_mime_types() ) ) ),
				'i18n'       => array(
					'open'        => __( 'Upload folder', 'mlab-media-folder' ),
					'title'       => __( 'Upload folder', 'mlab-media-folder' ),
					/* translators: 1: number of files, 2: number of folders, 3: size. */
					'summary'     => __( '%1$d file(s) in %2$d folder(s), %3$s', 'mlab-media-folder' ),
					'target'      => __( 'Put into', 'mlab-media-folder' ),
					'top'         => __( 'Top level', 'mlab-media-folder' ),
					'hint'        => __( 'Subfolders are created as well. Existing folders with the same name are used.', 'mlab-media-folder' ),
					/* translators: %s: file types. */
					'types'       => __( 'Not uploaded, because WordPress does not allow the file type: %s', 'mlab-media-folder' ),
					/* translators: %s: file size. */
					'large'       => __( 'Not uploaded, because larger than %s:', 'mlab-media-folder' ),
					'nothing'     => __( 'This folder contains no files that can be uploaded.', 'mlab-media-folder' ),
					/* translators: %d: number of folders. */
					'tooMany'     => __( 'Please choose a folder with no more than %d subfolders.', 'mlab-media-folder' ),
					'start'       => __( 'Upload', 'mlab-media-folder' ),
					'cancel'      => __( 'Cancel', 'mlab-media-folder' ),
					'stop'        => __( 'Stop', 'mlab-media-folder' ),
					'close'       => __( 'Close', 'mlab-media-folder' ),
					'reading'     => __( 'Reading the folder…', 'mlab-media-folder' ),
					/* translators: 1: current file, 2: number of files, 3: file name. */
					'progress'    => __( 'File %1$d of %2$d: %3$s', 'mlab-media-folder' ),
					/* translators: 1: uploaded files, 2: number of files. */
					'done'        => __( '%1$d of %2$d files uploaded.', 'mlab-media-folder' ),
					'failed'      => __( 'These files were not uploaded:', 'mlab-media-folder' ),
					'retry'       => __( 'Try again', 'mlab-media-folder' ),
					'show'        => __( 'Show folder', 'mlab-media-folder' ),
					'noFolder'    => __( 'The folder could not be created.', 'mlab-media-folder' ),
					'uploadError' => __( 'The upload did not work.', 'mlab-media-folder' ),
				),
			)
		);
	}
}
