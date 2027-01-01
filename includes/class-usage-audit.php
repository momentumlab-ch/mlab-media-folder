<?php
/**
 * Conservative background usage audit for potentially unused media.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Scans content and common attachment references in bounded post batches.
 */
final class Usage_Audit {

	const OPTION    = 'mlab_media_folder_usage_audit';
	const HOOK      = 'mlab_media_folder_usage_audit_batch';
	const SEEN_META = '_mlab_media_folder_usage_seen';
	const BATCH     = 100;

	/**
	 * Folders shown by a folder gallery.
	 */
	const GALLERY_OPTION = 'mlab_mf_gallery_folders';

	/**
	 * Register lifecycle hooks.
	 */
	public function hooks(): void {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_action( 'save_post', array( $this, 'content_changed' ), 30, 2 );
		add_action( 'deleted_post', array( $this, 'deleted_post' ), 30, 2 );
		add_action( 'add_attachment', array( __CLASS__, 'restart' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'restart' ) );
		add_action( 'init', array( $this, 'schedule_if_needed' ), 32 );
		add_action( 'set_object_terms', array( $this, 'files_moved' ), 30, 6 );
	}

	/**
	 * Restart after non-attachment content changes.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public function content_changed( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || 'attachment' === $post->post_type || 'revision' === $post->post_type ) {
			return;
		}

		$state = self::status();
		if ( '' !== $state['generation'] ) {
			$folders = self::mark_post_references( $post_id, (string) $post->post_content, $state['generation'] );
			if ( array_diff( $folders, self::gallery_folders() ) ) {
				update_option( self::GALLERY_OPTION, array_values( array_unique( array_merge( self::gallery_folders(), $folders ) ) ), true );
			}
		}
		self::mark_dirty( $state );
	}

	/**
	 * Files of a gallery changed: check usage again and tell cache plugins.
	 *
	 * @param int    $object_id Attachment.
	 * @param array  $terms     Terms.
	 * @param int[]  $ids_after  New term taxonomy IDs.
	 * @param string $taxonomy  Taxonomy.
	 * @param bool   $append    Whether terms were added.
	 * @param int[]  $ids_before Old term taxonomy IDs.
	 */
	public function files_moved( $object_id, $terms, $ids_after, $taxonomy, $append = false, $ids_before = array() ): void {
		static $queued = false;
		if ( $queued || Taxonomy::NAME !== $taxonomy || ! self::gallery_folders() || array_map( 'intval', (array) $ids_after ) === array_map( 'intval', (array) $ids_before ) ) {
			return;
		}
		$queued = true;
		add_action(
			'shutdown',
			static function (): void {
				self::mark_dirty( self::status() );
				/**
				 * Files were moved on a website with folder galleries, for example to clear a page cache.
				 */
				do_action( 'mlab_media_folder_gallery_changed' );
			}
		);
	}

	/**
	 * Folders shown by a folder gallery, including subfolders.
	 *
	 * @return int[]
	 */
	public static function gallery_folders(): array {
		return array_map( 'intval', (array) get_option( self::GALLERY_OPTION, array() ) );
	}

	/**
	 * Restart after non-attachment content is deleted.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Deleted post.
	 */
	public function deleted_post( int $post_id, $post ): void {
		unset( $post_id );
		if ( ! $post instanceof \WP_Post || 'attachment' === $post->post_type ) {
			return;
		}
		self::mark_dirty( self::status() );
	}

	/**
	 * Start a new generation without deleting old markers.
	 */
	public static function restart(): void {
		Folders::clear_cache();
		update_option(
			self::OPTION,
			array(
				'generation' => wp_generate_uuid4(),
				'cursor'     => 0,
				'checked'    => 0,
				'complete'   => false,
				'dirty'      => false,
				'updated'    => time(),
			),
			false
		);

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Ensure a scan exists.
	 */
	public function schedule_if_needed(): void {
		if ( ! is_array( get_option( self::OPTION ) ) ) {
			self::restart();
		}
	}

	/**
	 * Run one bounded post scan.
	 */
	public function run_batch(): void {
		global $wpdb;

		$state = self::status();
		if ( ! empty( $state['complete'] ) ) {
			return;
		}

		$cursor = absint( $state['cursor'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded indexed keyset scan over posts.
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				WHERE ID > %d
				AND post_type NOT IN ('attachment','revision','nav_menu_item')
				AND post_status NOT IN ('trash','auto-draft')
				ORDER BY ID ASC
				LIMIT %d",
				$cursor,
				self::BATCH
			)
		);

		foreach ( (array) $posts as $post ) {
			$post_id         = (int) $post->ID;
			$state['cursor'] = $post_id;
			++$state['checked'];

			$state['galleries'] = array_values( array_unique( array_merge( $state['galleries'], self::mark_post_references( $post_id, (string) $post->post_content, $state['generation'] ) ) ) );
		}

		$state['complete'] = count( (array) $posts ) < self::BATCH;
		$state['updated']  = time();
		update_option( self::OPTION, $state, false );
		if ( $state['complete'] ) {
			update_option( self::GALLERY_OPTION, $state['galleries'], true );
			Folders::clear_cache();
			if ( ! empty( $state['dirty'] ) ) {
				self::restart();
				return;
			}
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Mark the current scan dirty; completed scans restart immediately.
	 *
	 * @param array<string,mixed> $state Current audit state.
	 */
	private static function mark_dirty( array $state ): void {
		if ( ! empty( $state['complete'] ) ) {
			self::restart();
			return;
		}

		$state['dirty']   = true;
		$state['updated'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Mark all references currently visible in one post.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $content    Post content.
	 * @param string $generation Audit generation.
	 * @return int[] Folders shown by galleries of the post.
	 */
	private static function mark_post_references( int $post_id, string $content, string $generation ): array {
		$ids = self::ids_from_content( $content );

		$thumbnail = absint( get_post_meta( $post_id, '_thumbnail_id', true ) );
		if ( 0 < $thumbnail ) {
			$ids[] = $thumbnail;
		}

		$product_gallery = (string) get_post_meta( $post_id, '_product_image_gallery', true );
		if ( '' !== $product_gallery ) {
			$ids = array_merge( $ids, array_map( 'absint', explode( ',', $product_gallery ) ) );
		}

		$folders = Folder_Gallery::folders_in( $content . ' ' . (string) get_post_meta( $post_id, '_elementor_data', true ) );
		foreach ( $folders as $folder ) {
			$children = get_term_children( $folder, Taxonomy::NAME );
			$folders  = array_merge( $folders, is_wp_error( $children ) ? array() : array_map( 'intval', $children ) );
		}
		if ( $folders ) {
			$files = get_objects_in_term( $folders, Taxonomy::NAME );
			$ids   = array_merge( $ids, is_wp_error( $files ) ? array() : array_map( 'intval', $files ) );
		}

		foreach ( array_values( array_unique( array_filter( $ids ) ) ) as $attachment_id ) {
			if ( 'attachment' === get_post_type( $attachment_id ) ) {
				update_post_meta( $attachment_id, self::SEEN_META, $generation );
			}
		}
		return array_values( array_unique( $folders ) );
	}

	/**
	 * Extract attachment IDs from common WordPress/Gutenberg content patterns.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function ids_from_content( string $content ): array {
		$ids = array();

		if ( preg_match_all( '/\bwp-image-(\d+)\b/', $content, $matches ) ) {
			$ids = array_merge( $ids, array_map( 'absint', $matches[1] ) );
		}
		if ( preg_match_all( '/["\']id["\']\s*:\s*(\d+)/', $content, $matches ) ) {
			$ids = array_merge( $ids, array_map( 'absint', $matches[1] ) );
		}
		if ( preg_match_all( '/\bids=["\']([0-9,\s]+)["\']/', $content, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				$ids = array_merge( $ids, array_map( 'absint', false === preg_split( '/\s*,\s*/', $list ) ? array() : preg_split( '/\s*,\s*/', $list ) ) );
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Current normalized state.
	 *
	 * @return array{generation:string,cursor:int,checked:int,complete:bool,dirty:bool,updated:int}
	 */
	public static function status(): array {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array_merge(
			array(
				'generation' => '',
				'cursor'     => 0,
				'checked'    => 0,
				'complete'   => false,
				'dirty'      => false,
				'updated'    => 0,
				'galleries'  => array(),
			),
			$state
		);
	}
}
