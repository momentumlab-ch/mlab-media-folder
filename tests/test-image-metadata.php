<?php
/**
 * Location data must be gone from EXIF profiles, everything else must stay.
 */

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/includes/class-image-metadata.php';

use MomentumLab\MediaFolder\Image_Metadata;

/**
 * EXIF profile with a camera name and one GPS coordinate.
 */
function exif_profile( bool $little ): string {
	$short = $little ? 'v' : 'n';
	$long  = $little ? 'V' : 'N';
	$gps   = 8 + 2 + 2 * 12 + 4;
	$value = $gps + 2 + 2 * 12 + 4;
	return "Exif\0\0" . ( $little ? 'II' : 'MM' ) . pack( $short, 42 ) . pack( $long, 8 )
		. pack( $short, 2 )
		. pack( $short . $short . $long . $long, 0x010F, 2, 8, $value + 24 )
		. pack( $short . $short . $long . $long, 0x8825, 4, 1, $gps )
		. pack( $long, 0 )
		. pack( $short, 2 )
		. pack( $short . $short . $long, 1, 2, 2 ) . "N\0\0\0"
		. pack( $short . $short . $long . $long, 2, 5, 3, $value )
		. pack( $long, 0 )
		. pack( $long . '6', 46, 1, 37, 1, 1234, 100 )
		. "TestCam\0";
}
function check( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Image metadata test failed: {$message}\n" );
		exit( 1 );
	}
}

foreach ( array( true, false ) as $little ) {
	$before = exif_profile( $little );
	$after  = Image_Metadata::without_gps( $before );
	$coords = pack( ( $little ? 'V' : 'N' ) . '6', 46, 1, 37, 1, 1234, 100 );
	check( str_contains( $before, $coords ), 'the test data has no coordinates' );
	check( ! str_contains( $after, $coords ), 'coordinates are still present' );
	check( strlen( $before ) === strlen( $after ) && str_contains( $after, 'TestCam' ), 'other metadata must stay' );
	check( $after === Image_Metadata::without_gps( $after ), 'a cleaned profile must not change again' );
	check( '' === Image_Metadata::without_gps( substr( $before, 0, 60 ) ), 'a damaged profile must be dropped' );
}
check( '' === Image_Metadata::without_gps( 'garbage' ), 'unknown data must be dropped' );

echo "Image metadata tests passed.\n";
