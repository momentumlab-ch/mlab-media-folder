<?php
/**
 * Tells the user when an uploaded file is already in the library.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the content of a new upload with the files already in the library.
 * The upload is never blocked: the user decides which file to keep.
 */
final class Duplicate_Upload {

	/**
	 * Fingerprint of the uploaded file before WordPress scales it.
	 */
	const SOURCE_META = '_mlab_mf_source_sha256';

	/**
	 * On a new upload: ID of the older entry, until the user has decided.
	 */
	const PENDING_META = '_mlab_mf_duplicate_of';

	const MAX_PENDING = 50;

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_action( 'add_attachment', array( $this, 'check' ), 50 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/duplicate-uploads',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => array( new Rest_Controller(), 'can_use' ),
				'args'                => array(
					'ids' => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => self::MAX_PENDING,
						'items'    => array( 'type' => 'integer' ),
					),
				),
			)
		);
	}

	/**
	 * Remembers the fingerprint of a new file and looks for an older entry.
	 *
	 * @param int $id New attachment.
	 */
	public function check( $id ): void {
		$id   = (int) $id;
		$file = get_attached_file( $id );
		/**
		 * Filters up to which size an upload is compared with the library.
		 *
		 * @param int $bytes Default 200 MB, 0 turns the comparison off.
		 */
		$limit = (int) apply_filters( 'mlab_media_folder_duplicate_upload_max_bytes', 200 * MB_IN_BYTES );
		if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > $limit || 0 === filesize( $file ) ) {
			return;
		}
		$hash = hash_file( 'sha256', $file );
		if ( ! $hash ) {
			return;
		}
		$older = current_user_can( Plugin::use_capability() ) ? self::find( $hash, $id ) : 0;
		update_post_meta( $id, self::SOURCE_META, $hash );
		if ( $older ) {
			update_post_meta( $id, self::PENDING_META, $older );
		}
	}

	/**
	 * Oldest entry with the same content that the user may see.
	 *
	 * @param string $hash SHA-256.
	 * @param int    $id   Entry to leave out.
	 */
	private static function find( string $hash, int $id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lookup by fingerprint, no API equivalent.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key IN ( %s, %s ) AND m.meta_value = %s AND p.ID <> %d AND p.post_type = 'attachment' AND p.post_status <> 'trash'
				ORDER BY p.ID ASC LIMIT 20",
				self::SOURCE_META,
				Content_Audit::HASH_META,
				$hash,
				$id
			)
		);
		foreach ( array_map( 'intval', (array) $ids ) as $found ) {
			if ( self::usable( $found ) ) {
				return $found;
			}
		}
		return 0;
	}

	/**
	 * Whether the user may see an entry and its file still exists.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function usable( int $id ): bool {
		return 'attachment' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) && current_user_can( 'edit_post', $id )
			&& Folder_Permissions::can_access_attachment( $id ) && is_file( (string) get_attached_file( $id ) );
	}

	/**
	 * Uploads of the current user that wait for a decision.
	 *
	 * @return array<int,int> New ID => older ID.
	 */
	private static function pending_ids(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must be current right after an upload.
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = %s AND p.post_author = %d AND p.post_type = 'attachment'
				ORDER BY p.ID DESC LIMIT %d",
				self::PENDING_META,
				get_current_user_id(),
				self::MAX_PENDING
			)
		);
		return array_reverse( array_map( 'intval', array_column( (array) $found, 'meta_value', 'ID' ) ), true );
	}

	/**
	 * Pending uploads for the notice in the library.
	 *
	 * @return array<int,array{id:int,name:string,older:int,older_name:string,folder:string,thumbnail:string,delete:bool}>
	 */
	public static function pending(): array {
		$rows = array();
		foreach ( self::pending_ids() as $id => $older ) {
			// Either file may have been replaced since the upload.
			$hash = (string) get_post_meta( $id, self::SOURCE_META, true );
			$same = '' !== $hash && in_array( $hash, array( get_post_meta( $older, self::SOURCE_META, true ), get_post_meta( $older, Content_Audit::HASH_META, true ) ), true );
			if ( ! $same || ! self::usable( $id ) || ! self::usable( $older ) ) {
				continue;
			}
			$rows[] = array(
				'id'         => (int) $id,
				'name'       => get_the_title( $id ),
				'older'      => (int) $older,
				'older_name' => get_the_title( $older ),
				'folder'     => implode( ' › ', Folders::path( Folders::of_attachment( $older ) ) ),
				'thumbnail'  => (string) wp_get_attachment_image_url( $older, 'thumbnail' ),
				'delete'     => current_user_can( 'delete_post', $id ),
			);
		}
		return $rows;
	}

	/**
	 * DELETE /duplicate-uploads: the user decided, the files stay as they are.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function dismiss( WP_REST_Request $request ) {
		foreach ( array_map( 'absint', (array) $request['ids'] ) as $id ) {
			if ( current_user_can( 'edit_post', $id ) ) {
				delete_post_meta( $id, self::PENDING_META );
			}
		}
		return rest_ensure_response( array( 'duplicates' => self::pending() ) );
	}
}
