<?php
/**
 * Personal favourites: files a user needs again and again.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the favourites per user and website.
 */
final class Favorites {

	/**
	 * User option. WordPress adds the prefix of the website.
	 */
	const OPTION = 'mlab_mf_favorites';

	/**
	 * Most favourites per user.
	 */
	const MAX = 500;

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/favorites/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( new Rest_Controller(), 'can_use' ),
				'args'                => array(
					'on' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Favourites of the current user, newest first.
	 *
	 * @return int[]
	 */
	public static function ids(): array {
		$ids = get_user_option( self::OPTION );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : array();
	}

	/**
	 * Number of favourites the media library shows.
	 */
	public static function count(): int {
		return Folders::count_ids( self::ids() );
	}

	/**
	 * POST /favorites/ID: adds or removes one file.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( 'attachment' !== get_post_type( $id ) || ! Folder_Permissions::can_access_attachment( $id ) ) {
			return new WP_Error( 'mlab_media_folder_not_found', __( 'File not found.', 'mlab-media-folder' ), array( 'status' => 404 ) );
		}
		$ids = array_values( array_diff( self::ids(), array( $id ) ) );
		if ( $request['on'] ) {
			if ( count( $ids ) >= self::MAX ) {
				// Deleted files do not count.
				$ids = array_values( array_filter( $ids, static fn( int $known ): bool => 'attachment' === get_post_type( $known ) ) );
			}
			if ( count( $ids ) >= self::MAX ) {
				/* translators: %d: number of files. */
				return new WP_Error( 'mlab_media_folder_favorites_full', sprintf( __( 'You already have %d favourites. Remove one first.', 'mlab-media-folder' ), self::MAX ), array( 'status' => 400 ) );
			}
			array_unshift( $ids, $id );
		}
		update_user_option( get_current_user_id(), self::OPTION, $ids );
		return rest_ensure_response(
			array(
				'favorite' => (bool) $request['on'],
				'count'    => self::count(),
			)
		);
	}
}
