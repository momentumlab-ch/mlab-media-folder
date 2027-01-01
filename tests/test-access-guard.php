<?php
/**
 * Folder restrictions in core capabilities and queries, including inheritance,
 * visitors, several folders per file and folder ownership.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	// Folder 1 is for editors, 2 is inside 1, 3 is free, 4 and 5 point at each other.
	$parents = array( 1 => 0, 2 => 1, 3 => 0, 4 => 5, 5 => 4 );
	$meta    = array( 1 => array( '_mlab_mf_allowed_roles' => array( 'editor' ) ), 3 => array( '_mlab_mf_creator' => 20 ) );
	$files   = array( 100 => array( 2 ), 101 => array( 3 ), 102 => array( 3, 1 ), 103 => array() );
	$roles   = array( 10 => 'editor', 20 => 'author', 30 => 'administrator' );
	$current = 0;

	function get_option() {
		return 1;
	}
	function sanitize_key( $value ) {
		return strtolower( (string) $value );
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function get_current_user_id() {
		global $current;
		return $current;
	}
	function get_userdata( $id ) {
		global $roles;
		return isset( $roles[ $id ] ) ? (object) array( 'ID' => $id, 'roles' => array( $roles[ $id ] ) ) : false;
	}
	function user_can( $user, $cap ) {
		return 'administrator' === $user->roles[0] || ( 'edit_others_posts' === $cap && 'editor' === $user->roles[0] );
	}
	function current_user_can( $cap ) {
		$user = get_userdata( get_current_user_id() );
		return $user && user_can( $user, $cap );
	}
	function get_term_meta( $id, $key ) {
		global $meta;
		return $meta[ $id ][ $key ] ?? '';
	}
	function get_term( $id ) {
		global $parents;
		return isset( $parents[ $id ] ) ? (object) array( 'term_id' => $id, 'parent' => $parents[ $id ] ) : null;
	}
	function get_terms() {
		global $parents;
		return array_keys( $parents );
	}
	function is_wp_error() {
		return false;
	}
	function get_post( $id ) {
		return (object) array( 'ID' => $id, 'post_type' => 999 === $id ? 'page' : 'attachment' );
	}
	function check( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "Access guard test failed: {$message}\n" );
			exit( 1 );
		}
	}
}

namespace MomentumLab\MediaFolder {
	final class Taxonomy {
		const NAME = 'mlab_media_folder';
	}
	final class Plugin {
		public static function manage_others_capability() {
			return 'edit_others_posts';
		}
		public static function settings_capability() {
			return 'manage_options';
		}
	}
	final class Folders {
		public static function all_of_attachment( $id ) {
			global $files;
			return $files[ $id ] ?? array();
		}
	}
}

namespace {
	use MomentumLab\MediaFolder\Access_Guard;
	use MomentumLab\MediaFolder\Folder_Permissions;
	use MomentumLab\MediaFolder\Query;

	foreach ( array( 'folder-permissions', 'query', 'access-guard' ) as $file ) {
		require_once dirname( __DIR__ ) . "/includes/class-{$file}.php";
	}

	$guard  = new Access_Guard();
	$denied = static fn( $cap, $user, $post ) => array( 'do_not_allow' ) === $guard->capabilities( array( 'x' ), $cap, $user, array( $post ) );

	foreach ( array( 'edit_post', 'delete_post', 'read_post' ) as $cap ) {
		check( $denied( $cap, 20, 100 ), "{$cap}: inherited restriction must deny authors" );
		check( ! $denied( $cap, 10, 100 ), "{$cap}: an allowed role must pass" );
		check( ! $denied( $cap, 30, 100 ), "{$cap}: administrators must pass" );
		check( ! $denied( $cap, 20, 101 ), "{$cap}: free folders must pass" );
	}
	check( $denied( 'edit_post', 20, 102 ), 'one restricted folder among several must deny' );
	check( ! $denied( 'edit_post', 20, 103 ), 'unfiled files must pass' );
	check( ! $denied( 'edit_post', 20, 999 ), 'other post types must pass' );
	check( ! $denied( 'publish_posts', 20, 100 ), 'other capabilities must pass' );

	check( Folder_Permissions::can_access_attachment( 101 ), 'visitors must keep free folders' );
	check( ! Folder_Permissions::can_access_attachment( 100 ), 'visitors must not read restricted files' );
	check( ! Folder_Permissions::can_access( 4, 20 ), 'a damaged tree must deny' );

	check( Folder_Permissions::loosens( 1, 0 ) && Folder_Permissions::loosens( 2, 3 ), 'leaving a restricted folder loosens access' );
	check( ! Folder_Permissions::loosens( 2, 1 ) && ! Folder_Permissions::loosens( 3, 1 ), 'staying inside or moving in does not' );

	$current = 20;
	check( Folder_Permissions::can_change( 3 ), 'authors may change their own folder' );
	$meta[3]['_mlab_mf_creator'] = 21;
	check( ! Folder_Permissions::can_change( 3 ), 'authors must not change folders of others' );
	unset( $meta[3]['_mlab_mf_creator'] );
	check( ! Folder_Permissions::can_change( 3 ), 'old folders without creator belong to nobody' );
	$current = 10;
	check( Folder_Permissions::can_change( 3 ), 'editors may change every accessible folder' );

	$clause = array( 'taxonomy' => 'x' );
	$or     = array( 'relation' => 'or', array( 'a' ), array( 'b' ) );
	check( array( $or, $clause, 'relation' => 'AND' ) === Query::merge( $or, $clause ), 'a clause must not become optional inside OR' );
	check( array( $clause ) === Query::merge( '', $clause ), 'an empty query takes the clause' );

	$current = 20;
	$args    = Access_Guard::restrict( array( 'tax_query' => $or ) );
	check( 'NOT IN' === $args['tax_query'][1]['operator'] && array( 1, 2, 4, 5 ) === $args['tax_query'][1]['terms'], 'queries must leave out restricted folders' );
	check( $args === Access_Guard::restrict( $args ), 'the restriction is added once' );

	echo "Access guard tests passed.\n";
}
