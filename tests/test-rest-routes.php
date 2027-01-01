<?php
/**
 * Every REST route must point to callbacks that exist, and the attachment
 * permission must require both edit rights and folder access.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'PATCH';
		const DELETABLE = 'DELETE';
	}
	class WP_REST_Request extends ArrayObject {}

	$routes = array();
	$caps   = array();
	$types  = array( 5 => 'attachment', 6 => 'post' );

	function register_rest_route( $route_namespace, $route, $args ) {
		global $routes;
		$routes[ $route ] = isset( $args['methods'] ) ? array( $args ) : array_filter( $args, static fn( $item, $key ) => is_int( $key ), ARRAY_FILTER_USE_BOTH );
	}
	function current_user_can( $cap, $id = 0 ) {
		global $caps;
		return in_array( $id ? $cap . ':' . $id : $cap, $caps, true );
	}
	function get_post_type( $id ) {
		global $types;
		return $types[ $id ] ?? false;
	}
	function check( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "REST route test failed: {$message}\n" );
			exit( 1 );
		}
	}
}

namespace MomentumLab\MediaFolder {
	final class Folders {
		const MAX_ASSIGN = 500;
	}
	final class Plugin {
		public static function use_capability() {
			return 'upload_files';
		}
	}
	final class Folder_Permissions {
		public static $allowed = true;
		public static function can_access_attachment( int $id ): bool {
			return self::$allowed;
		}
	}
}

namespace {
	use MomentumLab\MediaFolder\Folder_Permissions;
	use MomentumLab\MediaFolder\Rest_Controller;

	require_once dirname( __DIR__ ) . '/includes/class-rest-controller.php';

	$controller = new Rest_Controller();
	$controller->register_routes();
	check( count( $routes ) >= 8, 'routes are missing' );
	foreach ( $routes as $route => $handlers ) {
		foreach ( $handlers as $handler ) {
			check( is_callable( $handler['callback'] ), "{$route}: callback does not exist" );
			check( is_callable( $handler['permission_callback'] ?? null ), "{$route}: permission_callback does not exist" );
		}
	}

	$request = new WP_REST_Request( array( 'id' => 5 ) );
	$caps    = array( 'upload_files', 'edit_post:5', 'edit_post:6' );
	check( true === $controller->can_edit_attachment( $request ), 'an editor of the file must be allowed' );
	check( false === $controller->can_edit_attachment( new WP_REST_Request( array( 'id' => 6 ) ) ), 'other post types must be refused' );
	check( false === $controller->can_edit_attachment( new WP_REST_Request( array( 'id' => 7 ) ) ), 'unknown IDs must be refused' );
	Folder_Permissions::$allowed = false;
	check( false === $controller->can_edit_attachment( $request ), 'a restricted folder must be refused' );
	Folder_Permissions::$allowed = true;
	$caps                        = array( 'upload_files' );
	check( false === $controller->can_edit_attachment( $request ), 'missing edit rights must be refused' );
	$caps = array( 'edit_post:5' );
	check( false === $controller->can_edit_attachment( $request ), 'missing folder capability must be refused' );

	echo "REST route tests passed.\n";
}
