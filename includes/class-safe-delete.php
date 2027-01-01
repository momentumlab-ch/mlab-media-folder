<?php
/**
 * Shows where files are used before they are deleted.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Media trash, delete preview and a server-side stop for files in use.
 *
 * WordPress itself still deletes the files with its own checks and rights.
 */
final class Safe_Delete {

	const TRASH_OPTION = 'mlab_mf_media_trash';
	const CONFIRMED    = 'mlab_mf_delete_ok_';
	const MAX_IDS      = 500;

	/**
	 * The saved setting, on by default.
	 *
	 * @return bool
	 */
	public static function trash_wanted(): bool {
		return '0' !== (string) get_option( self::TRASH_OPTION, '1' );
	}

	/**
	 * Whether wp-config.php switches the media trash on. WordPress then does
	 * everything itself. A plugin cannot set this constant: it is fixed before
	 * plugins load.
	 *
	 * @return bool
	 */
	public static function trash_is_core(): bool {
		return defined( 'MEDIA_TRASH' ) && MEDIA_TRASH;
	}

	/**
	 * Whether files deleted by hand go to the trash first.
	 *
	 * @return bool
	 */
	public static function trash_active(): bool {
		return EMPTY_TRASH_DAYS && ( self::trash_is_core() || self::trash_wanted() );
	}

	/**
	 * Whether this plugin provides the trash.
	 *
	 * @return bool
	 */
	private static function own_trash(): bool {
		return self::trash_active() && ! self::trash_is_core();
	}

	/**
	 * Registers hooks.
	 */
	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'pre_delete_attachment', array( $this, 'stop_delete' ), 20, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'stop_rest_delete' ), 20, 3 );
		add_filter( 'rest_attachment_trashable', static fn( $trashable ) => $trashable || self::trash_active() );
		add_filter( 'media_view_settings', array( $this, 'grid_settings' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'grid_query' ), 5 );
		add_action( 'wp_ajax_save-attachment', array( $this, 'grid_status' ), 0 );
		add_filter( 'media_row_actions', array( $this, 'list_row' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( $this, 'list_bulk' ) );
		add_filter( 'views_upload', array( $this, 'list_views' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_screen' ) );
	}

	/**
	 * Registers the preview and its confirmation.
	 */
	public function register_routes(): void {
		$args = array(
			'ids'   => array(
				'type'     => 'array',
				'default'  => array(),
				'maxItems' => self::MAX_IDS,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'trash' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
		foreach ( array(
			'/usage/check'   => 'check',
			'/usage/confirm' => 'confirm',
		) as $route => $method ) {
			register_rest_route(
				Rest_Controller::NAMESPACE,
				$route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $method ),
					'permission_callback' => static fn(): bool => current_user_can( Plugin::use_capability() ),
					'args'                => $args,
				)
			);
		}
	}

	/**
	 * Files of a request the user may delete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int[]
	 */
	private static function requested( WP_REST_Request $request ): array {
		$ids = array_map( 'absint', (array) $request['ids'] );
		if ( $request['trash'] ) {
			$ids = get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'trash',
					'numberposts' => self::MAX_IDS,
					'fields'      => 'ids',
				)
			);
		}
		return array_values( array_filter( array_unique( $ids ), static fn( $id ) => 'attachment' === get_post_type( $id ) && current_user_can( 'delete_post', $id ) ) );
	}

	/**
	 * Where the files are used.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function check( WP_REST_Request $request ) {
		$ids = self::requested( $request );
		Usage_Index::check_now( $ids );

		$used  = array();
		$items = array();
		foreach ( Usage_Index::places( $ids, 30 ) as $id => $file ) {
			if ( ! $file['total'] ) {
				continue;
			}
			$used[] = $id;
			if ( count( $items ) >= 50 ) {
				continue;
			}
			$places  = array_slice( array_values( array_filter( array_map( array( Usage_Index::class, 'describe' ), $file['places'] ) ) ), 0, 5 );
			$items[] = array(
				'id'        => $id,
				'name'      => wp_basename( (string) get_attached_file( $id ) ),
				'thumbnail' => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
				'places'    => $places,
				'more'      => max( 0, $file['total'] - count( $places ) ),
			);
		}
		$state = Usage_Audit::status();
		return rest_ensure_response(
			array(
				'count'    => count( $ids ),
				'used'     => $used,
				'items'    => $items,
				'complete' => $state['complete'] && Usage_Index::ready(),
				'checked'  => $state['checked'],
				'total'    => max( $state['total'], $state['checked'] ),
			)
		);
	}

	/**
	 * The user has seen where the files are used and deletes them anyway.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function confirm( WP_REST_Request $request ) {
		$key = self::CONFIRMED . get_current_user_id();
		$ids = array_values( array_unique( array_merge( (array) get_transient( $key ), self::requested( $request ) ) ) );
		set_transient( $key, array_slice( $ids, -5 * self::MAX_IDS ), 10 * MINUTE_IN_SECONDS );
		return rest_ensure_response( array( 'confirmed' => true ) );
	}

	/**
	 * Whether a final delete has to wait: the file is in use and nobody confirmed it.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private static function blocked( int $id ): bool {
		if ( ! Usage_Index::places( array( $id ), 1 )[ $id ]['total'] ) {
			return false;
		}
		$user = get_current_user_id();
		if ( $user && in_array( $id, array_map( 'intval', (array) get_transient( self::CONFIRMED . $user ) ), true ) ) {
			return false;
		}
		/**
		 * Filters whether files in use are protected from a final delete.
		 *
		 * @param bool $protect Default true.
		 * @param int  $id      Attachment ID.
		 */
		return (bool) apply_filters( 'mlab_media_folder_protect_used_files', true, $id );
	}

	/**
	 * Stops the final delete of a file in use. Applies to the delete buttons of
	 * WordPress and to the automatic emptying of the trash. Deletes started by
	 * other plugins or WP-CLI are deliberate and go through.
	 *
	 * @param mixed    $check Null to go on.
	 * @param \WP_Post $post  Attachment.
	 * @return mixed
	 */
	public function stop_delete( $check, $post ) {
		if ( null !== $check || ! $post instanceof \WP_Post ) {
			return $check;
		}
		$id     = (int) $post->ID;
		$screen = self::is_delete_screen();
		$manual = ( $screen || doing_action( 'wp_ajax_delete-post' ) ) && self::is_target( $id );
		if ( ! $manual && ! doing_action( 'wp_scheduled_delete' ) ) {
			return $check;
		}
		if ( 'trash' !== $post->post_status && self::own_trash() ) {
			return wp_trash_post( $id ) ? $post : false;
		}
		if ( ! self::blocked( $id ) ) {
			return $check;
		}
		if ( $screen ) {
			wp_die(
				esc_html( self::message( (int) $post->ID ) ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}
		return false;
	}

	/**
	 * Grid: shows the trash buttons and the trash filter of WordPress.
	 *
	 * @param array $settings Settings of the media views.
	 * @return array
	 */
	public function grid_settings( $settings ) {
		if ( self::own_trash() && current_user_can( Plugin::use_capability() ) ) {
			$settings['mediaTrash'] = 1;
		}
		return $settings;
	}

	/**
	 * Grid: lists the trash. WordPress drops this filter without its constant.
	 *
	 * @param array $query Query arguments.
	 * @return array
	 */
	public function grid_query( $query ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		if ( self::own_trash() && 'trash' === sanitize_key( $_REQUEST['query']['post_status'] ?? '' ) ) {
			$query['post_status'] = 'trash';
		}
		return $query;
	}

	/**
	 * Grid: moves a file to the trash or back. WordPress sends the new status
	 * and ignores it without its constant.
	 */
	public function grid_status(): void {
		$id     = absint( $_REQUEST['id'] ?? 0 );
		$status = sanitize_key( $_REQUEST['changes']['status'] ?? '' );
		if ( ! $id || ! in_array( $status, array( 'trash', 'inherit' ), true ) || ! self::own_trash() ) {
			return;
		}
		check_ajax_referer( 'update-post_' . $id, 'nonce' );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || ! current_user_can( 'delete_post', $id ) ) {
			wp_send_json_error();
		}
		if ( 'trash' === $status ) {
			$done = 'trash' === $post->post_status || wp_trash_post( $id );
		} else {
			$done = 'trash' !== $post->post_status || wp_untrash_post( $id );
		}
		$done ? wp_send_json_success() : wp_send_json_error();
	}

	/**
	 * List: "Trash" instead of "Delete permanently".
	 *
	 * @param array    $actions Row actions.
	 * @param \WP_Post $post    Attachment.
	 * @return array
	 */
	public function list_row( $actions, $post ) {
		if ( ! isset( $actions['delete'] ) || 'trash' === $post->post_status || ! self::own_trash() ) {
			return $actions;
		}
		$link = sprintf(
			'<a href="%1$s" class="submitdelete aria-button-if-js" aria-label="%2$s">%3$s</a>',
			esc_url( (string) get_delete_post_link( $post->ID ) ),
			/* translators: %s: file title. */
			esc_attr( sprintf( __( 'Move “%s” to the trash', 'mlab-media-folder' ), get_the_title( $post ) ) ),
			esc_html__( 'Trash', 'mlab-media-folder' )
		);
		$result = array();
		foreach ( $actions as $name => $action ) {
			$result[ 'delete' === $name ? 'trash' : $name ] = 'delete' === $name ? $link : $action;
		}
		return $result;
	}

	/**
	 * Whether the list shows the trash.
	 *
	 * @return bool
	 */
	private static function is_trash_list(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		return 'trash' === sanitize_key( $_REQUEST['attachment-filter'] ?? '' );
	}

	/**
	 * List: bulk actions for the trash.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function list_bulk( $actions ) {
		if ( self::trash_is_core() || ! isset( $actions['delete'] ) ) {
			return $actions;
		}
		if ( self::is_trash_list() ) {
			return array_merge( array( 'untrash' => __( 'Restore', 'mlab-media-folder' ) ), $actions );
		}
		if ( ! self::own_trash() ) {
			return $actions;
		}
		unset( $actions['delete'] );
		return array_merge( array( 'trash' => __( 'Move to trash', 'mlab-media-folder' ) ), $actions );
	}

	/**
	 * List: link to the trash. It stays after the trash was switched off, as
	 * long as there are files in it.
	 *
	 * @param array $views Views.
	 * @return array
	 */
	public function list_views( $views ) {
		if ( self::trash_is_core() ) {
			return $views;
		}
		$count = (int) ( wp_count_attachments()->trash ?? 0 );
		if ( $count || self::is_trash_list() ) {
			$views          = is_array( $views ) ? $views : array();
			$views['trash'] = self::is_trash_list()
				? sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'upload.php?mode=list' ) ), esc_html__( 'Back to all files', 'mlab-media-folder' ) )
				/* translators: %d: number of files. */
				: sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'upload.php?mode=list&attachment-filter=trash' ) ), esc_html( sprintf( __( 'Trash (%d)', 'mlab-media-folder' ), $count ) ) );
		}
		return $views;
	}

	/**
	 * Whether the user chose this very file. Other plugins may delete files
	 * in the same request, for example together with a product.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private static function is_target( int $id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only compares numbers; core checks the nonce.
		if ( isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] ) ) {
			return true;
		}
		$ids = array();
		foreach ( array( 'post', 'post_ID', 'id', 'media', 'ids' ) as $name ) {
			$value = $_REQUEST[ $name ] ?? array();
			$ids   = array_merge( $ids, is_array( $value ) ? $value : explode( ',', (string) $value ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		return in_array( $id, array_map( 'intval', array_filter( $ids, 'is_scalar' ) ), true );
	}

	/**
	 * Whether WordPress runs a delete link or bulk action of the media library.
	 *
	 * @return bool
	 */
	private static function is_delete_screen(): bool {
		global $pagenow;
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ! in_array( $pagenow, array( 'upload.php', 'post.php' ), true ) ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only reads which action WordPress runs; core checks its nonce.
		$actions = array( sanitize_key( $_REQUEST['action'] ?? '' ), sanitize_key( $_REQUEST['action2'] ?? '' ) );
		return in_array( 'delete', $actions, true ) || isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * REST API: a clear answer instead of a failed delete.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function stop_rest_delete( $response, $handler, $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) || 'DELETE' !== $request->get_method() || ! preg_match( '#^/wp/v2/media/(\d+)$#', $request->get_route(), $match ) ) {
			return $response;
		}
		$id    = (int) $match[1];
		$final = ! self::trash_active() || rest_sanitize_boolean( $request['force'] ?? false );
		if ( $final && current_user_can( 'delete_post', $id ) && self::blocked( $id ) ) {
			return new WP_Error( 'mlab_media_folder_file_in_use', self::message( $id ), array( 'status' => 409 ) );
		}
		return $response;
	}

	/**
	 * Explains why a file was not deleted.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function message( int $id ): string {
		$places = array_filter( array_map( array( Usage_Index::class, 'describe' ), Usage_Index::places( array( $id ), 3 )[ $id ]['places'] ) );
		/* translators: 1: file name, 2: places where the file is used. */
		return sprintf( __( 'Media Folder: “%1$s” was not deleted because it is still used: %2$s. Delete it in the media library to confirm this.', 'mlab-media-folder' ), wp_basename( (string) get_attached_file( $id ) ), implode( ', ', array_column( $places, 'label' ) ) );
	}

	/**
	 * Media library and the edit screen of a file.
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public function enqueue_screen( $hook_suffix ): void {
		if ( 'upload.php' === $hook_suffix || ( 'post.php' === $hook_suffix && 'attachment' === get_post_type() ) ) {
			$this->enqueue();
		}
	}

	/**
	 * Loads the delete preview.
	 */
	public function enqueue(): void {
		if ( ! is_user_logged_in() || ! current_user_can( Plugin::use_capability() ) || wp_script_is( 'mlab-media-folder-delete', 'enqueued' ) ) {
			return;
		}
		$script = 'assets/js/safe-delete.js';
		$style  = 'assets/css/media-folder.css';
		wp_enqueue_style( 'mlab-media-folder', MLAB_MEDIA_FOLDER_URL . $style, array(), MLAB_MEDIA_FOLDER_VERSION . '.' . (int) filemtime( MLAB_MEDIA_FOLDER_DIR . $style ) );
		wp_enqueue_script( 'mlab-media-folder-delete', MLAB_MEDIA_FOLDER_URL . $script, array( 'jquery', 'wp-api-fetch' ), MLAB_MEDIA_FOLDER_VERSION . '.' . (int) filemtime( MLAB_MEDIA_FOLDER_DIR . $script ), true );
		wp_localize_script(
			'mlab-media-folder-delete',
			'mlabMediaFolderDeleteData',
			array(
				'restPath' => '/' . Rest_Controller::NAMESPACE,
				'max'      => self::MAX_IDS,
				'trash'    => self::trash_active(),
				'relabel'  => self::own_trash(),
				'i18n'     => array(
					'titleOne'   => __( 'Delete this file?', 'mlab-media-folder' ),
					/* translators: %d: number of files. */
					'titleMany'  => __( 'Delete %d files?', 'mlab-media-folder' ),
					'checking'   => __( 'Checking where the files are used …', 'mlab-media-folder' ),
					'usedOne'    => __( 'This file is still used:', 'mlab-media-folder' ),
					/* translators: %d: number of files. */
					'usedMany'   => __( '%d files are still used:', 'mlab-media-folder' ),
					/* translators: %d: number of further places or files. */
					'more'       => __( 'and %d more', 'mlab-media-folder' ),
					'freeOne'    => __( 'No known usage.', 'mlab-media-folder' ),
					/* translators: %d: number of files. */
					'freeMany'   => __( '%d files have no known usage.', 'mlab-media-folder' ),
					'limits'     => __( 'Not checked: sliders and forms with their own storage, theme files and links from other websites.', 'mlab-media-folder' ),
					/* translators: 1: checked pages, 2: all pages. */
					'incomplete' => __( 'The website is still being checked for the first time (%1$d of %2$d). Some places may be missing here.', 'mlab-media-folder' ),
					/* translators: %d: number of days. */
					'toTrash'    => sprintf( __( 'The files go to the trash and can be restored for %d days.', 'mlab-media-folder' ), (int) EMPTY_TRASH_DAYS ),
					'final'      => __( 'The files are deleted permanently. This cannot be undone.', 'mlab-media-folder' ),
					'cancel'     => __( 'Cancel', 'mlab-media-folder' ),
					'close'      => __( 'Close', 'mlab-media-folder' ),
					'retry'      => __( 'Try again', 'mlab-media-folder' ),
					'restore'    => __( 'Restore', 'mlab-media-folder' ),
					'trash'      => __( 'Move to trash', 'mlab-media-folder' ),
					'trashUsed'  => __( 'Move to trash anyway', 'mlab-media-folder' ),
					'delete'     => __( 'Delete permanently', 'mlab-media-folder' ),
					'deleteUsed' => __( 'Delete permanently anyway', 'mlab-media-folder' ),
					/* translators: %d: number of files. */
					'onlyFree'   => __( 'Only the %d without known usage', 'mlab-media-folder' ),
					'changed'    => __( 'The selection has changed. Please start again.', 'mlab-media-folder' ),
					'error'      => __( 'The check failed. Nothing was deleted.', 'mlab-media-folder' ),
				),
			)
		);
	}
}
