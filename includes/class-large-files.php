<?php
/**
 * "Large files" view: finds heavy files, largest first.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the file sizes collected by the content audit.
 */
final class Large_Files {

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'remember_size' ), 99, 2 );
	}

	/**
	 * Smallest size in bytes that counts as large.
	 */
	public static function limit(): int {
		/**
		 * Filters from which file size a file is listed under "Large files".
		 *
		 * @param int $bytes Default 1 MB.
		 */
		return max( 1, (int) apply_filters( 'mlab_media_folder_large_file_bytes', MB_IN_BYTES ) );
	}

	/**
	 * Limits a query to large files and sorts them by size.
	 *
	 * @param array $args WP_Query arguments.
	 * @return array
	 */
	public static function apply( array $args ): array {
		$clause = array(
			'mlab_size' => array(
				'key'     => Content_Audit::SIZE_META,
				'value'   => self::limit(),
				'compare' => '>=',
				'type'    => 'UNSIGNED',
			),
		);
		if ( ! empty( $args['meta_query'] ) ) {
			$clause = array(
				'relation' => 'AND',
				$args['meta_query'],
			) + $clause;
		}
		$args['meta_query'] = $clause; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['orderby']    = array(
			'mlab_size' => 'DESC',
			'ID'        => 'DESC',
		);
		return $args;
	}

	/**
	 * Stores the size right after an upload, so the view does not wait for the audit.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function remember_size( $metadata, $attachment_id ) {
		$file = get_attached_file( (int) $attachment_id );
		if ( is_string( $file ) && is_file( $file ) ) {
			clearstatcache( true, $file );
			update_post_meta( (int) $attachment_id, Content_Audit::SIZE_META, (int) filesize( $file ) );
			Folders::clear_cache();
		}
		return $metadata;
	}
}
