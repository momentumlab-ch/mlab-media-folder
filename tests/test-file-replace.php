<?php
/**
 * Replacing a file must never leave the uploads folder, and it must pick the
 * uploaded original unless the image was edited in WordPress.
 */

namespace {
	$root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/mlab-replace-' . getmypid();
	mkdir( $root . '/uploads/2027/01', 0777, true );
	mkdir( $root . '/uploads-old', 0777, true );
	define( 'ABSPATH', $root . '/' );
	define( 'MB_IN_BYTES', 1048576 );

	$attached = '';
	$metadata = array();

	function get_post_meta() {
		global $attached;
		return $attached;
	}
	function wp_get_attachment_metadata() {
		global $metadata;
		return $metadata;
	}
	function wp_get_upload_dir() {
		global $root;
		return array( 'basedir' => $root . '/uploads' );
	}
	function path_join( $base, $path ) {
		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}
	function wp_basename( $path ) {
		return basename( $path );
	}
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', $path );
	}
	function trailingslashit( $path ) {
		return rtrim( $path, '/' ) . '/';
	}
	function apply_filters( $hook, $value ) {
		return $value;
	}
	function target( $file, array $meta = array() ) {
		global $attached, $metadata;
		$attached = $file;
		$metadata = $meta;
		return \MomentumLab\MediaFolder\File_Replace::target( 1 );
	}
	function check( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "File replace test failed: {$message}\n" );
			exit( 1 );
		}
	}

	foreach ( array( 'content-audit', 'large-files', 'file-replace' ) as $file ) {
		require_once dirname( __DIR__ ) . "/includes/class-{$file}.php";
	}

	$dir = $root . '/uploads/2027/01';
	check( "{$dir}/a.jpg" === target( '2027/01/a.jpg' ), 'plain file' );
	check( "{$dir}/a.jpg" === target( '2027/01/a-scaled.webp', array( 'original_image' => 'a.jpg' ) ), 'the uploaded original is replaced' );
	check( "{$dir}/a-e1700000000000.jpg" === target( '2027/01/a-e1700000000000.jpg', array( 'original_image' => 'a.jpg' ) ), 'an edited image replaces the edit' );
	check( "{$dir}/wp-config.php" === target( '2027/01/a.jpg', array( 'original_image' => '../../../wp-config.php' ) ), 'metadata must not add a path' );
	foreach ( array( '', '../secret.jpg', '2027/../../secret.jpg', '/etc/passwd', 'C:/x.jpg', 'https://cdn.example/x.jpg', '2099/01/x.jpg' ) as $bad ) {
		check( '' === target( $bad ), "'{$bad}' must be refused" );
	}

	$own  = array( 'relation' => 'OR', array( 'key' => 'a' ), array( 'key' => 'b' ) );
	$args = \MomentumLab\MediaFolder\Large_Files::apply( array( 'meta_query' => $own ) );
	check( 'AND' === $args['meta_query']['relation'] && $own === $args['meta_query'][0], 'an existing OR query must stay a group' );
	check( 'DESC' === $args['orderby']['mlab_size'] && MB_IN_BYTES === $args['meta_query']['mlab_size']['value'], 'largest first from 1 MB' );

	foreach ( array( '/uploads/2027/01', '/uploads/2027', '/uploads', '/uploads-old', '' ) as $path ) {
		rmdir( $root . $path );
	}
	echo "File replace tests passed.\n";
}
