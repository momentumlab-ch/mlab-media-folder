<?php
/**
 * Incremental missing-file audit.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-audit-queue.php';

/**
 * Checks the complete attachment library in bounded, resumable batches.
 */
final class Background_Audit {

	use Audit_Queue;

	/**
	 * Persisted audit state option.
	 */
	const OPTION = 'mlab_media_folder_audit_state';

	/**
	 * WP-Cron hook.
	 */
	const HOOK = 'mlab_media_folder_audit_batch';

	/**
	 * Maximum attachments checked per batch.
	 */
	const BATCH = 1000;

	/**
	 * Registers audit lifecycle hooks.
	 */
	public function hooks() {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_action( 'add_attachment', array( __CLASS__, 'queue' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'queue' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'forget' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		add_action( 'updated_post_meta', array( $this, 'meta_changed' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'meta_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'meta_changed' ), 10, 4 );
		add_action( 'init', array( $this, 'schedule_if_needed' ), 30 );
	}

	/**
	 * Restarts the audit when the physical attachment path changes.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $post_id    Attachment ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public function meta_changed( $meta_id, $post_id, $meta_key, $meta_value ) {
		unset( $meta_id, $meta_value );
		if ( '_wp_attached_file' === $meta_key && 'attachment' === get_post_type( $post_id ) ) {
			self::queue( $post_id );
		}
	}

	/**
	 * Clears progress and schedules the first batch.
	 */
	public static function restart_scan() {
		delete_option( self::OPTION );
		Health::clear_cache();
		self::schedule();
	}

	/**
	 * Ensures an enabled audit eventually runs without a repeating cron.
	 */
	public function schedule_if_needed() {
		$state   = get_option( self::OPTION );
		$enabled = (bool) apply_filters( 'mlab_media_folder_check_missing_files', true );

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
	 * Runs one read-only keyset-pagination batch.
	 */
	public function run_batch() {
		global $wpdb;

		if ( ! apply_filters( 'mlab_media_folder_check_missing_files', true ) ) {
			update_option(
				self::OPTION,
				array(
					'cursor'   => 0,
					'checked'  => 0,
					'missing'  => array(),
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

		$before = $state;
		$state += array( 'found' => array() );
		if ( empty( $state['complete'] ) ) {
			$state['found'] = (array) $state['missing'];
		}
		$started = microtime( true );
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded indexed keyset scan.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, m.meta_value AS file FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
					WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
					ORDER BY p.ID ASC LIMIT %d",
					absint( $state['cursor'] ),
					self::BATCH
				)
			);
			foreach ( $rows as $row ) {
				$state['cursor'] = (int) $row->ID;
				++$state['checked'];
				if ( self::is_missing( (string) $row->file, $base ) ) {
					$state['found'][] = (int) $row->ID;
				}
			}
			$done = count( $rows ) < self::BATCH;
		} while ( ! $done && microtime( true ) - $started < 8 );

		$state['found'] = array_values( array_unique( array_map( 'absint', $state['found'] ) ) );
		if ( $done || empty( $state['complete'] ) ) {
			// A repeated check replaces the previous result only at the end.
			$state['missing'] = $state['found'];
		}
		if ( $done ) {
			unset( $state['found'], $state['running'] );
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
	 * Whether the file of an entry is gone. Files outside of the uploads
	 * folder are not checked.
	 *
	 * @param string $file Stored file name.
	 * @param string $base Uploads folder.
	 */
	private static function is_missing( string $file, string $base ): bool {
		$relative = Content_Audit::safe_relative_path( $file );
		return null !== $relative && ! file_exists( $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative ) );
	}

	/**
	 * Checks single files and corrects the stored result.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	private static function check( array $ids ): void {
		$uploads = wp_get_upload_dir();
		$base    = realpath( (string) ( $uploads['basedir'] ?? '' ) );
		if ( false === $base || ! apply_filters( 'mlab_media_folder_check_missing_files', true ) ) {
			return;
		}
		$gone = array_filter( $ids, static fn( int $id ): bool => self::is_missing( (string) get_post_meta( $id, '_wp_attached_file', true ), $base ) );
		self::correct( $ids, $gone );
	}

	/**
	 * Takes a deleted entry out of the result.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function forget( $id ): void {
		self::correct( array( (int) $id ), array() );
	}

	/**
	 * Replaces the result of some entries.
	 *
	 * @param int[] $ids  Checked entries.
	 * @param int[] $gone Those without a file.
	 */
	private static function correct( array $ids, array $gone ): void {
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) ) {
			return;
		}
		$before = $state;
		foreach ( array( 'missing', 'found' ) as $list ) {
			if ( isset( $state[ $list ] ) ) {
				$state[ $list ] = array_values( array_unique( array_merge( array_diff( (array) $state[ $list ], $ids ), $gone ) ) );
			}
		}
		if ( $state !== $before ) {
			update_option( self::OPTION, $state, false );
			Health::clear_cache();
		}
	}

	/**
	 * Returns normalized persisted progress.
	 *
	 * @return array{cursor:int,checked:int,missing:int[],complete:bool,disabled?:bool,updated?:int}
	 */
	public static function status() {
		$state = get_option( self::OPTION );
		return is_array( $state )
			? $state
			: array(
				'cursor'   => 0,
				'checked'  => 0,
				'missing'  => array(),
				'complete' => false,
			);
	}
}
