<?php
/**
 * Enforces folder access outside the plugin's own screens.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Query;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Applies folder restrictions to WordPress capabilities, queries and interfaces.
 *
 * The public website is not affected: uploaded files are public by URL, so a
 * page keeps showing an image that lives in a restricted folder.
 */
final class Access_Guard {

	/**
	 * Query variable: 'all' skips the restriction (internal integrity checks),
	 * 'applied' marks a query that already carries it.
	 */
	const QUERY_VAR = 'mlab_folder_access';

	/**
	 * Capabilities that are checked for one attachment.
	 */
	const CAPS = array( 'edit_post', 'delete_post', 'read_post', 'edit_page', 'delete_page', 'read_page' );

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_action( 'admin_init', array( $this, 'drop_term_fields' ), 0 );
		add_filter( 'media_send_to_editor', array( $this, 'editor_html' ), 99, 2 );
		add_filter( 'map_meta_cap', array( $this, 'capabilities' ), 20, 4 );
		add_action( 'pre_get_posts', array( $this, 'restrict_query' ), 99 );
		add_filter( 'rest_attachment_query', array( $this, 'rest_query' ), 99 );
		add_filter( 'rest_prepare_attachment', array( $this, 'rest_item' ), 99, 2 );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'js_item' ), 99, 2 );
		add_filter( 'xmlrpc_prepare_media_item', array( $this, 'xmlrpc_item' ), 99, 2 );
	}

	/**
	 * Core assigns attachment taxonomies straight from the submitted media
	 * fields. Folders and tags are only assigned through the plugin.
	 */
	public function drop_term_fields(): void {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only removes fields; core verifies the request.
		foreach ( array( Taxonomy::NAME, Tags::NAME ) as $taxonomy ) {
			if ( isset( $_REQUEST['attachments'] ) && is_array( $_REQUEST['attachments'] ) ) {
				foreach ( array_keys( $_REQUEST['attachments'] ) as $id ) {
					unset( $_REQUEST['attachments'][ $id ][ $taxonomy ], $_POST['attachments'][ $id ][ $taxonomy ] );
				}
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * Classic editor: no markup for a restricted file.
	 *
	 * @param string $html Markup.
	 * @param int    $id   Attachment ID.
	 * @return string
	 */
	public function editor_html( $html, $id ) {
		return Folder_Permissions::can_access_attachment( (int) $id ) ? $html : '';
	}

	/**
	 * Denies reading, editing and deleting files in restricted folders.
	 *
	 * @param string[] $caps    Required primitive capabilities.
	 * @param string   $cap     Requested capability.
	 * @param int      $user_id User ID.
	 * @param array    $args    Arguments; the first one is the post.
	 * @return string[]
	 */
	public function capabilities( $caps, $cap, $user_id, $args ) {
		if ( ! in_array( $cap, self::CAPS, true ) || empty( $args[0] ) || ! Folder_Permissions::configured() ) {
			return $caps;
		}
		$post = get_post( $args[0] );
		if ( ! $post || 'attachment' !== $post->post_type || Folder_Permissions::can_access_attachment( (int) $post->ID, (int) $user_id ) ) {
			return $caps;
		}
		return array( 'do_not_allow' );
	}

	/**
	 * Whether the request belongs to somebody who works with the media library.
	 *
	 * Visitors also use admin-ajax.php, for example to load more images of a
	 * public gallery. Those requests must keep working.
	 */
	private static function is_library_request(): bool {
		$interface = is_admin()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
		return $interface && ( current_user_can( 'upload_files' ) || current_user_can( Plugin::use_capability() ) );
	}

	/**
	 * Leaves restricted files out of every attachment query in the admin and
	 * the interfaces, including those of other plugins.
	 *
	 * @param WP_Query $query Query.
	 */
	public function restrict_query( $query ): void {
		if ( $query->get( self::QUERY_VAR ) || ! Folder_Permissions::configured() ) {
			return;
		}
		$types = (array) $query->get( 'post_type' );
		if ( ! array_intersect( array( 'attachment', 'any' ), $types ) || ! self::is_library_request() ) {
			return;
		}
		$args = self::restrict( array( 'tax_query' => $query->get( 'tax_query' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		if ( isset( $args[ self::QUERY_VAR ] ) ) {
			$query->set( 'tax_query', $args['tax_query'] );
			$query->set( self::QUERY_VAR, $args[ self::QUERY_VAR ] );
		}
	}

	/**
	 * Adds the restriction of the current user to WP_Query arguments.
	 *
	 * @param array $args WP_Query arguments.
	 * @return array
	 */
	public static function restrict( array $args ): array {
		$blocked = Folder_Permissions::inaccessible_ids();
		if ( ! $blocked || ! empty( $args[ self::QUERY_VAR ] ) ) {
			return $args;
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		$args['tax_query']       = Query::merge(
			$args['tax_query'] ?? array(),
			array(
				'taxonomy'         => Taxonomy::NAME,
				'field'            => 'term_id',
				'terms'            => $blocked,
				'operator'         => 'NOT IN',
				'include_children' => false,
			)
		);
		$args[ self::QUERY_VAR ] = 'applied';
		return $args;
	}

	/**
	 * Core media list (/wp/v2/media), also for visitors.
	 *
	 * @param array $args WP_Query arguments.
	 * @return array
	 */
	public function rest_query( $args ) {
		return self::restrict( (array) $args );
	}

	/**
	 * Core media item: no data for a restricted file.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param \WP_Post         $post     Attachment.
	 * @return WP_REST_Response
	 */
	public function rest_item( $response, $post ) {
		if ( Folder_Permissions::can_access_attachment( (int) $post->ID ) ) {
			return $response;
		}
		$status = rest_authorization_required_code();
		return new WP_REST_Response(
			array(
				'code'    => 'mlab_media_folder_forbidden_file',
				'message' => __( 'This file is in a folder you are not allowed to use.', 'mlab-media-folder' ),
				'data'    => array( 'status' => $status ),
			),
			$status
		);
	}

	/**
	 * Media dialogs: no data for a restricted file.
	 *
	 * @param array|false $response   Attachment data.
	 * @param \WP_Post    $attachment Attachment.
	 * @return array|false
	 */
	public function js_item( $response, $attachment ) {
		$blocked = self::is_library_request() && ! Folder_Permissions::can_access_attachment( (int) $attachment->ID );
		return $blocked ? false : $response;
	}

	/**
	 * XML-RPC: no data for a restricted file.
	 *
	 * @param array    $item       Media item.
	 * @param \WP_Post $media_item Attachment.
	 * @return array
	 */
	public function xmlrpc_item( $item, $media_item ) {
		return Folder_Permissions::can_access_attachment( (int) $media_item->ID ) ? $item : array();
	}
}
