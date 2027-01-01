<?php
/**
 * Image rights: credit, licence and the last day a file may be used.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the rights and finds files whose permission runs out. Nothing is
 * hidden or deleted automatically.
 */
final class Media_Rights {

	const CREDIT_META  = '_mlab_mf_credit';
	const LICENSE_META = '_mlab_mf_license';
	const EXPIRES_META = '_mlab_mf_expires';

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		$text = array(
			'type'      => 'string',
			'maxLength' => 500,
		);
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/rights',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( new Rest_Controller(), 'can_use' ),
				'args'                => array(
					'ids'     => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => Folders::MAX_ASSIGN,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'credit'  => $text,
					'license' => $text,
					'expires' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Days before the last day on which a file is listed.
	 */
	public static function notice_days(): int {
		/**
		 * Filters how many days in advance expiring rights are listed.
		 *
		 * @param int $days Default 30.
		 */
		return max( 0, (int) apply_filters( 'mlab_media_folder_rights_notice_days', 30 ) );
	}

	/**
	 * Last date that is listed, in the time zone of the site.
	 */
	public static function notice_date(): string {
		return wp_date( 'Y-m-d', time() + self::notice_days() * DAY_IN_SECONDS );
	}

	/**
	 * Rights of one file.
	 *
	 * @param int $id Attachment ID.
	 * @return array{credit:string,license:string,expires:string,label:string,state:string}
	 */
	public static function get( int $id ): array {
		$expires = (string) get_post_meta( $id, self::EXPIRES_META, true );
		$state   = '';
		if ( '' !== $expires ) {
			$state = $expires < wp_date( 'Y-m-d' ) ? 'expired' : ( $expires <= self::notice_date() ? 'soon' : 'valid' );
		}
		return array(
			'credit'  => (string) get_post_meta( $id, self::CREDIT_META, true ),
			'license' => (string) get_post_meta( $id, self::LICENSE_META, true ),
			'expires' => $expires,
			'label'   => '' !== $expires ? (string) mysql2date( get_option( 'date_format' ), $expires . ' 12:00:00' ) : '',
			'state'   => $state,
		);
	}

	/**
	 * Checks a date of the form YYYY-MM-DD.
	 *
	 * @param string $date Date.
	 */
	public static function is_date( string $date ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $part ) && checkdate( (int) $part[2], (int) $part[3], (int) $part[1] );
	}

	/**
	 * Limits a query to files whose rights run out, the earliest first.
	 *
	 * @param array $args WP_Query arguments.
	 * @return array
	 */
	public static function apply( array $args ): array {
		$clause = array(
			'mlab_expires' => array(
				'key'     => self::EXPIRES_META,
				'value'   => self::notice_date(),
				'compare' => '<=',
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
			'mlab_expires' => 'ASC',
			'ID'           => 'DESC',
		);
		return $args;
	}

	/**
	 * SQL condition for the counter (post alias p).
	 */
	public static function expiring_sql(): string {
		global $wpdb;
		return $wpdb->prepare( "AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} r WHERE r.post_id = p.ID AND r.meta_key = %s AND r.meta_value <= %s )", self::EXPIRES_META, self::notice_date() );
	}

	/**
	 * POST /rights: only the fields that were sent are changed; an empty value clears a field.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save( WP_REST_Request $request ) {
		if ( ! Features::available( 'media_rights' ) ) {
			return new WP_Error( 'mlab_media_folder_pro_required', __( 'Image rights require MomentumLab Media Folder Pro.', 'mlab-media-folder' ), array( 'status' => 403 ) );
		}
		$values = array();
		foreach ( array(
			'credit'  => self::CREDIT_META,
			'license' => self::LICENSE_META,
			'expires' => self::EXPIRES_META,
		) as $field => $key ) {
			if ( $request->has_param( $field ) ) {
				$values[ $key ] = trim( sanitize_text_field( (string) $request[ $field ] ) );
			}
		}
		if ( '' !== ( $values[ self::EXPIRES_META ] ?? '' ) && ! self::is_date( $values[ self::EXPIRES_META ] ) ) {
			return new WP_Error( 'mlab_media_folder_bad_date', __( 'Please enter a valid date.', 'mlab-media-folder' ), array( 'status' => 400 ) );
		}

		$saved   = 0;
		$skipped = 0;
		foreach ( array_unique( array_map( 'absint', (array) $request['ids'] ) ) as $id ) {
			if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) || ! Folder_Permissions::can_access_attachment( $id ) ) {
				++$skipped;
				continue;
			}
			foreach ( $values as $key => $value ) {
				if ( '' === $value ) {
					delete_post_meta( $id, $key );
				} else {
					update_post_meta( $id, $key, wp_slash( $value ) );
				}
			}
			++$saved;
		}
		if ( ! $saved ) {
			return new WP_Error( 'mlab_media_folder_forbidden', __( 'You are not allowed to change this file.', 'mlab-media-folder' ), array( 'status' => 403 ) );
		}
		Folders::clear_cache();
		return rest_ensure_response(
			array(
				'saved'   => $saved,
				'skipped' => $skipped,
			)
		);
	}
}
