<?php
/**
 * Checks single changed files instead of reading the whole library again.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Collects changed attachments and checks them at the end of the request.
 */
trait Audit_Queue {

	/**
	 * Changed attachments of this request, per website of a network.
	 *
	 * @var array<int,array<int,int>>
	 */
	private static $queue = array();

	/**
	 * Remembers one file for a check at the end of the request.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function queue( $id ): void {
		if ( 'attachment' === get_post_type( (int) $id ) ) {
			self::$queue[ get_current_blog_id() ][ (int) $id ] = (int) $id;
		}
	}

	/**
	 * Checks the changed files. The results of the other files stay valid.
	 */
	public static function flush(): void {
		$queue       = self::$queue;
		self::$queue = array();
		foreach ( $queue as $blog => $ids ) {
			$switch = get_current_blog_id() !== $blog;
			if ( $switch ) {
				switch_to_blog( $blog );
			}
			if ( count( $ids ) > 50 ) {
				// A large import is read in the background.
				self::repeat_scan();
			} else {
				self::check( $ids );
			}
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Reads the whole library again and keeps the current results until then.
	 */
	public static function repeat_scan(): void {
		$state = self::status();
		if ( empty( $state['complete'] ) || ! empty( $state['disabled'] ) ) {
			self::restart_scan();
			return;
		}
		$state['running'] = true;
		$state['run']     = wp_generate_password( 8, false );
		$state['cursor']  = 0;
		$state['checked'] = 0;
		$state['found']   = array();
		update_option( self::OPTION, $state, false );
		self::schedule();
	}

	/**
	 * Starts the weekly repeat. Files can also change or disappear outside of WordPress.
	 *
	 * @param array $state Current state.
	 */
	private static function repeat_if_old( array $state ): void {
		if ( ! empty( $state['complete'] ) && empty( $state['running'] ) && (int) ( $state['updated'] ?? 0 ) < time() - WEEK_IN_SECONDS ) {
			self::repeat_scan();
		} elseif ( empty( $state['complete'] ) || ! empty( $state['running'] ) ) {
			// Also picks up a run the server ended in the middle.
			self::schedule();
		}
	}

	/**
	 * Saves the progress of a background run. Other requests may have changed
	 * the state in the meantime.
	 *
	 * @param array $before State at the start of the run.
	 * @param array $state  New state.
	 * @return bool False if the library has to be read again from the start.
	 */
	private static function save_progress( array $before, array $state ): bool {
		wp_cache_delete( self::OPTION, 'options' );
		$now = get_option( self::OPTION );
		if ( isset( $before['updated'] ) && ( ! is_array( $now ) || ( $now['run'] ?? '' ) !== ( $before['run'] ?? '' ) ) ) {
			self::schedule();
			return false;
		}
		if ( is_array( $now ) && isset( $now['missing'], $before['missing'], $state['missing'] ) ) {
			$gone             = array_diff( $now['missing'], $before['missing'] );
			$back             = array_diff( $before['missing'], $now['missing'] );
			$state['missing'] = array_values( array_unique( array_merge( array_diff( $state['missing'], $back ), $gone ) ) );
		}
		update_option( self::OPTION, $state, false );
		return true;
	}

	/**
	 * Schedules the next background run.
	 */
	private static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}
}
