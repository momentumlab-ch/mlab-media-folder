<?php
/**
 * Describe images one after another.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Delivers images without alternative text in small batches and saves the texts.
 */
final class Alt_Queue {

	/**
	 * Marks an image that needs no text because it is only decoration.
	 */
	const DECORATIVE_META = '_mlab_mf_decorative';

	const ALT_META = '_wp_attachment_image_alt';

	/**
	 * Images per request, and rows read per database query.
	 */
	const BATCH = 10;
	const ROWS  = 50;

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$rest = new Rest_Controller();

		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/alt',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'next' ),
				'permission_callback' => array( $rest, 'can_use' ),
				'args'                => array(
					'before' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/alt/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $rest, 'can_edit_attachment' ),
				'args'                => array(
					'id'         => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'alt_text'   => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 1000,
					),
					'decorative' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * SQL condition for images that still need a text (post alias p).
	 */
	public static function missing_sql(): string {
		global $wpdb;
		return "AND p.post_mime_type LIKE 'image/%'
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} a WHERE a.post_id = p.ID AND a.meta_key = '" . self::ALT_META . "' AND a.meta_value <> '' )
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} d WHERE d.post_id = p.ID AND d.meta_key = '" . self::DECORATIVE_META . "' )";
	}

	/**
	 * Same condition for WP_Query.
	 */
	public static function meta_query(): array {
		return array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'     => self::ALT_META,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::ALT_META,
					'value'   => '',
					'compare' => '=',
				),
			),
			array(
				'key'     => self::DECORATIVE_META,
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * Whether one image still needs a text.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function is_missing( int $id ): bool {
		return wp_attachment_is_image( $id )
			&& '' === trim( (string) get_post_meta( $id, self::ALT_META, true ) )
			&& ! get_post_meta( $id, self::DECORATIVE_META, true );
	}

	/**
	 * GET /alt: the next images the current user may describe, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function next( WP_REST_Request $request ) {
		$before = (int) $request['before'];
		$before = $before > 0 ? $before : PHP_INT_MAX;
		$items  = array();
		$hidden = array_flip( Health::hidden_ids() );

		do {
			$rows = self::rows( $before );
			$full = count( $rows ) === self::ROWS;
			foreach ( $rows as $id ) {
				$before = $id;
				if ( isset( $hidden[ $id ] ) || ! current_user_can( 'edit_post', $id ) ) {
					continue;
				}
				$items[] = self::item( $id );
				if ( count( $items ) >= self::BATCH ) {
					break 2;
				}
			}
		} while ( $full );

		return rest_ensure_response(
			array(
				'items'  => $items,
				'before' => $before,
				'more'   => count( $items ) >= self::BATCH,
			)
		);
	}

	/**
	 * IDs of the next candidates.
	 *
	 * @param int $before Only IDs below this one.
	 * @return int[]
	 */
	private static function rows( int $before ): array {
		global $wpdb;

		$where = self::missing_sql() . ' ' . Folders::access_sql();
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$where .= ' AND p.post_author = ' . get_current_user_id();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Bounded keyset scan; the condition contains only integers and constants.
		$ids = $wpdb->get_col(
			"SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID < " . $before . " {$where}
			ORDER BY p.ID DESC LIMIT " . self::ROWS
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * One image for the dialog.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function item( int $id ): array {
		$parent = (int) get_post_field( 'post_parent', $id );
		return array(
			'id'       => $id,
			'title'    => get_the_title( $id ),
			'filename' => wp_basename( (string) get_attached_file( $id ) ),
			'image'    => (string) wp_get_attachment_image_url( $id, 'large' ),
			'page'     => $parent && current_user_can( 'read_post', $parent ) ? get_the_title( $parent ) : '',
		);
	}

	/**
	 * POST /alt/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! wp_attachment_is_image( $id ) ) {
			return new WP_Error( 'mlab_media_folder_not_an_image', __( 'Only images have an alternative text.', 'mlab-media-folder' ), array( 'status' => 400 ) );
		}
		$decorative = (bool) $request['decorative'];
		$alt        = $decorative ? '' : trim( sanitize_text_field( (string) $request['alt_text'] ) );

		update_post_meta( $id, self::ALT_META, wp_slash( $alt ) );
		if ( $decorative ) {
			update_post_meta( $id, self::DECORATIVE_META, 1 );
		} else {
			delete_post_meta( $id, self::DECORATIVE_META );
		}
		Folders::clear_cache();

		return rest_ensure_response(
			array(
				'id'         => $id,
				'alt_text'   => $alt,
				'decorative' => $decorative,
			)
		);
	}
}
