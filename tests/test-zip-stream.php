<?php
/**
 * The streamed archive is a valid ZIP of the announced size.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	require_once dirname( __DIR__ ) . '/includes/class-zip-stream.php';

	function check( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "ZIP stream test failed: {$message}\n" );
			exit( 1 );
		}
	}

	$contents = array(
		'bild.jpg'                    => random_bytes( 700000 ),
		'Porträts/Zoë Müller – 1.jpg' => 'abc',
		'Porträts/leer.txt'           => '',
	);
	$files    = array();
	foreach ( $contents as $name => $content ) {
		$path = tempnam( sys_get_temp_dir(), 'mmf' );
		file_put_contents( $path, $content );
		$files[] = array(
			'path' => $path,
			'name' => $name,
			'size' => strlen( $content ),
		);
	}

	$send = static function ( array $list ): array {
		$out = '';
		ob_start(
			static function ( $part ) use ( &$out ) {
				$out .= $part;
				return '';
			},
			1
		);
		$done = \MomentumLab\MediaFolder\Zip_Stream::send( $list );
		ob_end_clean();
		return array( $done, $out );
	};

	list( $done, $zip ) = $send( $files );
	check( $done, 'sending' );
	check( strlen( $zip ) === \MomentumLab\MediaFolder\Zip_Stream::length( $files ), 'the announced size' );

	if ( class_exists( 'ZipArchive' ) ) {
		$target = tempnam( sys_get_temp_dir(), 'mmf' );
		file_put_contents( $target, $zip );
		$archive = new ZipArchive();
		check( true === $archive->open( $target, ZipArchive::CHECKCONS ), 'opening the archive' );
		check( 3 === $archive->numFiles, 'number of files' );
		foreach ( $contents as $name => $content ) {
			check( $content === $archive->getFromName( $name ), "content of {$name}" );
		}
		$archive->close();
		unlink( $target );
	}

	$broken            = $files;
	$broken[0]['size'] = 800000;
	check( false === $send( $broken )[0], 'a file that became shorter must be noticed' );
	$broken[0]['path'] = '/does/not/exist';
	check( false === $send( $broken )[0], 'a missing file must be noticed' );

	array_map( 'unlink', array_column( $files, 'path' ) );
	echo "ZIP stream tests passed.\n";
}
