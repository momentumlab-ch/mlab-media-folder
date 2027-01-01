<?php
/**
 * Caption, description and tags for several files at once.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Changes only the fields that were filled in. There is no shared
 * alternative text, because it describes one single image.
 */
final class Bulk_Details {

	/**
	 * Files per request.
	 */
	const MAX = 100;

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		$text = array(
			'type'      => 'string',
			'maxLength' => 5000,
			'default'   => '',
		);
		register_rest_route(
			Rest_Controller::NAMESPACE,
			'/details',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( new Rest_Controller(), 'can_use' ),
				'args'                => array(
					'ids'         => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::MAX,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'caption'     => $text,
					'description' => $text,
					'tags'        => array(
						'type'     => 'array',
						'maxItems' => 20,
						'default'  => array(),
						'items'    => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
					),
				),
			)
		);
	}

	/**
	 * POST /details.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save( WP_REST_Request $request ) {
		$fields = array();
		foreach ( array(
			'caption'     => 'post_excerpt',
			'description' => 'post_content',
		) as $name => $column ) {
			$value = trim( wp_kses_post( (string) $request[ $name ] ) );
			if ( '' !== $value ) {
				$fields[ $column ] = wp_slash( $value );
			}
		}
		$tags = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $request['tags'] ), 'strlen' ) ) );
		if ( ! $fields && ! $tags ) {
			return new WP_Error( 'mlab_media_folder_empty', __( 'Please fill in at least one field.', 'mlab-media-folder' ), array( 'status' => 400 ) );
		}

		$saved   = 0;
		$skipped = 0;
		foreach ( array_unique( array_map( 'absint', (array) $request['ids'] ) ) as $id ) {
			if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) || ! Folder_Permissions::can_access_attachment( $id ) || ! self::change( $id, $fields, $tags ) ) {
				++$skipped;
				continue;
			}
			++$saved;
		}
		if ( ! $saved ) {
			return new WP_Error( 'mlab_media_folder_forbidden', __( 'You are not allowed to change this file.', 'mlab-media-folder' ), array( 'status' => 403 ) );
		}
		return rest_ensure_response( compact( 'saved', 'skipped' ) );
	}

	/**
	 * Writes the fields of one file. Tags are added to the existing ones.
	 *
	 * @param int      $id     Attachment ID.
	 * @param string[] $fields Post fields.
	 * @param string[] $tags   Tag names.
	 */
	private static function change( int $id, array $fields, array $tags ): bool {
		if ( $fields && is_wp_error( wp_update_post( array( 'ID' => $id ) + $fields, true ) ) ) {
			return false;
		}
		return ! $tags || ! is_wp_error( wp_set_object_terms( $id, $tags, Tags::NAME, true ) );
	}
}
