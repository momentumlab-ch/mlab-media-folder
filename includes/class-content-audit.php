<?php
/**
 * Incremental content fingerprint audit for duplicate detection.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-audit-queue.php';

/**
 * Builds SHA-256 fingerprints in small, restartable background batches.
 */
final class Content_Audit {

	use Audit_Queue;

	/**
	 * Persisted audit progress.
	 */
	const OPTION = 'mlab_media_folder_content_audit_state';

	/**
	 * WP-Cron hook for one audit batch.
	 */
	const HOOK = 'mlab_media_folder_content_audit_batch';

	/**
	 * Maximum attachments considered per cron batch.
	 */
	const BATCH = 50;

	/**
	 * Attachment meta containing the SHA-256 digest.
	 */
	const HASH_META = '_mlab_media_folder_sha256';

	/**
	 * Attachment meta used to avoid re-hashing an unchanged physical file.
	 */
	const SIG_META = '_mlab_media_folder_signature';

	/**
	 * Attachment meta containing the latest readable physical file size in bytes.
	 */
	const SIZE_META = '_mlab_media_folder_file_size';

	/**
	 * Registers lifecycle hooks.
	 */
	public function hooks() {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_action( 'add_attachment', array( __CLASS__, 'queue' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		add_action( 'updated_post_meta', array( $this, 'file_meta_changed' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'file_meta_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'file_meta_changed' ), 10, 4 );
		add_action( 'init', array( $this, 'schedule_if_needed' ), 31 );
	}

	/**
	 * Invalidates a fingerprint when the attachment's physical file changes.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $post_id    Attachment ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public function file_meta_changed( $meta_id, $post_id, $meta_key, $meta_value ) {
		unset( $meta_id, $meta_value );
		if ( '_wp_attached_file' === $meta_key && 'attachment' === get_post_type( $post_id ) ) {
			delete_post_meta( $post_id, self::HASH_META );
			delete_post_meta( $post_id, self::SIG_META );
			delete_post_meta( $post_id, self::SIZE_META );
			self::queue( $post_id );
		}
	}

	/**
	 * Clears persisted progress and schedules a fresh audit.
	 */
	public static function restart_scan() {
		delete_option( self::OPTION );
		Health::clear_cache();
		self::schedule();
	}

	/**
	 * Clears all persisted fingerprints and starts a full rebuild.
	 *
	 * Intended for an explicit administrator rescan, not normal upload events.
	 */
	public static function force_restart() {
		delete_post_meta_by_key( self::HASH_META );
		delete_post_meta_by_key( self::SIG_META );
		delete_post_meta_by_key( self::SIZE_META );
		self::restart_scan();
	}

	/**
	 * Ensures a scan exists without repeatedly scheduling work when disabled.
	 */
	public function schedule_if_needed() {
		$state   = get_option( self::OPTION );
		$enabled = (bool) apply_filters( 'mlab_media_folder_check_content_duplicates', true );

		if ( $enabled && is_array( $state ) && ! empty( $state['disabled'] ) ) {
			self::restart_scan();
			return;
		}

		if ( ! is_array( $state ) ) {
			self::schedule();
		} elseif ( $enabled ) {
			self::repeat_if_old( $state );
		}
	}

	/**
	 * Runs one bounded fingerprint batch.
	 */
	public function run_batch() {
		global $wpdb;

		if ( ! apply_filters( 'mlab_media_folder_check_content_duplicates', true ) ) {
			update_option(
				self::OPTION,
				array(
					'cursor'   => 0,
					'checked'  => 0,
					'complete' => true,
					'disabled' => true,
					'updated'  => time(),
				),
				false
			);
			Health::clear_cache();
			return;
		}

		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		if ( false === $base ) {
			self::schedule();
			return;
		}

		$state = self::status();
		if ( ! empty( $state['complete'] ) && empty( $state['running'] ) ) {
			return;
		}

		$before  = $state;
		$started = microtime( true );
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded indexed keyset scan.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, m.meta_value AS file FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
					WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
					ORDER BY p.ID ASC LIMIT %d",
					absint( $state['cursor'] ),
					self::BATCH
				)
			);
			update_meta_cache( 'post', array_map( 'intval', array_column( $rows, 'ID' ) ) );
			$done = count( $rows ) < self::BATCH;
			foreach ( $rows as $index => $row ) {
				if ( self::is_large( (string) $row->file, $base ) ) {
					// If the server ends this run, the next one continues after the file.
					$next = array_merge(
						$state,
						array(
							'cursor'  => (int) $row->ID,
							'checked' => $state['checked'] + 1,
							'updated' => time(),
						)
					);
					if ( ! self::save_progress( $before, $next ) ) {
						return;
					}
					$before = $next;
				}
				self::read_file( (int) $row->ID, (string) $row->file, $base );
				wp_cache_delete( (int) $row->ID, 'post_meta' );
				$state['cursor'] = (int) $row->ID;
				++$state['checked'];
				if ( microtime( true ) - $started >= 10 ) {
					$done = $done && count( $rows ) === $index + 1;
					break;
				}
			}
		} while ( ! $done && microtime( true ) - $started < 10 );

		if ( $done ) {
			unset( $state['running'], $state['found'] );
			$state['complete'] = true;
		}
		$state['disabled'] = false;
		$state['updated']  = time();
		if ( ! self::save_progress( $before, $state ) ) {
			return;
		}

		if ( $done ) {
			Health::clear_cache();
		} else {
			self::schedule();
		}
	}

	/**
	 * Stores size and fingerprint of one file, if it changed.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $file Stored file name.
	 * @param string $base Uploads folder.
	 */
	private static function read_file( int $id, string $file, string $base ): void {
		$relative = self::safe_relative_path( $file );
		if ( null === $relative ) {
			return;
		}

		$path = $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			delete_post_meta( $id, self::HASH_META );
			delete_post_meta( $id, self::SIG_META );
			delete_post_meta( $id, self::SIZE_META );
			return;
		}

		$meta = wp_get_attachment_metadata( $id, true );
		if ( is_array( $meta ) && ! empty( $meta['original_image'] ) && ! metadata_exists( 'post', $id, Duplicate_Upload::SOURCE_META ) ) {
			// A new upload of the same large picture only matches the unscaled original.
			$original = path_join( dirname( $path ), wp_basename( (string) $meta['original_image'] ) );
			update_post_meta( $id, Duplicate_Upload::SOURCE_META, is_readable( $original ) ? (string) hash_file( 'sha256', $original ) : '' );
		}

		$size  = filesize( $path );
		$mtime = filemtime( $path );
		if ( false === $size || false === $mtime ) {
			return;
		}
		update_post_meta( $id, self::SIZE_META, (int) $size );

		$signature = $size . ':' . $mtime;
		if ( (string) get_post_meta( $id, self::SIG_META, true ) === $signature && '' !== (string) get_post_meta( $id, self::HASH_META, true ) ) {
			return;
		}
		$hash = hash_file( 'sha256', $path );
		if ( false !== $hash ) {
			update_post_meta( $id, self::HASH_META, $hash );
			update_post_meta( $id, self::SIG_META, $signature );
		}
	}

	/**
	 * Whether reading a file takes too long for a normal request.
	 *
	 * @param string $file Stored file name.
	 * @param string $base Uploads folder.
	 */
	private static function is_large( string $file, string $base ): bool {
		$path = $base . DIRECTORY_SEPARATOR . (string) self::safe_relative_path( $file );
		return is_file( $path ) && (int) filesize( $path ) > 200 * MB_IN_BYTES;
	}

	/**
	 * Reads single changed files right away, very large ones in the background.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	private static function check( array $ids ): void {
		$uploads = wp_get_upload_dir();
		$base    = realpath( (string) ( $uploads['basedir'] ?? '' ) );
		if ( false === $base || ! apply_filters( 'mlab_media_folder_check_content_duplicates', true ) ) {
			return;
		}
		$large = false;
		foreach ( $ids as $id ) {
			$file = (string) get_post_meta( $id, '_wp_attached_file', true );
			if ( self::is_large( $file, $base ) ) {
				$large = true;
				continue;
			}
			self::read_file( $id, $file, $base );
		}
		if ( $large ) {
			self::repeat_scan();
		}
		Health::clear_cache();
	}

	/**
	 * Returns normalized audit progress.
	 *
	 * @return array{cursor:int,checked:int,complete:bool,disabled?:bool,updated?:int}
	 */
	public static function status() {
		$state = get_option( self::OPTION );
		return is_array( $state )
			? $state
			: array(
				'cursor'   => 0,
				'checked'  => 0,
				'complete' => false,
			);
	}

	/**
	 * Validates a stored attachment path as a safe relative uploads path.
	 *
	 * @param string $file Stored _wp_attached_file value.
	 * @return string|null Normalized path or null when unsafe/non-local.
	 */
	public static function safe_relative_path( $file ) {
		if ( '' === $file || preg_match( '#^[a-z][a-z0-9+.-]*://#i', $file ) ) {
			return null;
		}

		$relative = str_replace( '\\', '/', $file );
		$segments = explode( '/', $relative );
		if (
			'' === $relative
			|| '/' === $relative[0]
			|| preg_match( '/^[a-z]:/i', $relative )
			|| in_array( '..', $segments, true )
			|| in_array( '.', $segments, true )
		) {
			return null;
		}

		return implode( '/', $segments );
	}
}
