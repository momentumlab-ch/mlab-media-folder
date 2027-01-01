<?php
/**
 * Usage parser: finds IDs and files in content and builder data.
 */

define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/includes/class-usage-parser.php';

use MomentumLab\MediaFolder\Usage_Parser;

$failed = 0;
function same( $name, $expected, $actual ) {
	global $failed;
	sort( $expected );
	sort( $actual );
	if ( $expected !== $actual ) {
		++$failed;
		fwrite( STDERR, $name . ': ' . json_encode( $actual ) . ' statt ' . json_encode( $expected ) . "\n" );
	}
}
function ids( $value ) {
	return Usage_Parser::references( $value, '/wp-content/uploads' )['ids'];
}
function paths( $value ) {
	return Usage_Parser::references( $value, '/wp-content/uploads' )['paths'];
}

// IDs.
same( 'Klassisch, Block, Galerie', array( 8, 9, 42, 77 ), ids( '<img class="wp-image-42"> <!-- wp:image {"id":77} --> [gallery ids="8, 9, 42"]' ) );
same( 'Ohne Verweise', array(), ids( '<p>No media IDs here.</p>' ) );
same( 'Medien und Text', array( 12 ), ids( '<!-- wp:media-text {"mediaId":12,"mediaType":"image"} -->' ) );
same( 'Alter Galerie-Block', array( 1, 2, 3 ), ids( '<!-- wp:gallery {"ids":[1,2,3]} -->' ) );
same( 'Divi 4 Galerie', array( 5, 6 ), ids( '[et_pb_gallery gallery_ids="5,6" posts_number="4"][/et_pb_gallery]' ) );
same( 'Divi 5 Text-ID', array( 123 ), ids( '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"https://x.ch/a.jpg","id":"123"}}}}} -->' ) );
same( 'Elementor', array( 31, 32, 33 ), ids( '[{"id":"4f2a1b","settings":{"image":{"url":"https:\/\/x.ch\/a.jpg","id":31},"gallery":[{"id":32,"url":""},{"id":33,"url":""}]}}]' ) );
same( 'Elementor 4', array( 88 ), ids( '{"src":{"$$type":"image-src","value":{"id":{"$$type":"image-attachment-id","value":88},"url":null}}}' ) );
same( 'Elementor dynamisch', array( 55 ), ids( '{"__dynamic__":{"image":"[elementor-tag id=\"ab\" settings=\"%7B%22fallback%22%3A%7B%22id%22%3A55%7D%7D\"]"}}' ) );
same( 'WPBakery', array( 7, 8, 9 ), ids( '[vc_single_image image="7" img_size="full"][vc_gallery images="8,9"]' ) );
same( 'ACF-Block', array( 64 ), ids( '<!-- wp:acf/hero {"data":{"photo":64,"_photo":"field_abc","rows":3}} /-->' ) );
same( 'Serialisiert', array( 21 ), ids( serialize( array( 'image' => array( 'id' => '21', 'width' => 300 ) ) ) ) );
same( 'Theme-Einstellungen', array( 9 ), ids( array( 'custom_logo' => 9, 'columns' => 4 ) ) );
same( 'Grössen sind keine IDs', array(), ids( '{"width":300,"image_size":"large","imageHeight":200,"id":"12ab"}' ) );
same( 'Objekte werden nicht erzeugt', array( 3 ), ids( 'O:9:"Dangerous":1:{s:2:"id";i:3;}' ) );

same( 'Beschädigt serialisiert', array( 3 ), ids( 'a:9:{s:5:"image";a:1:{s:2:"id";i:3;}' ) );

// Addresses.
same( 'Fremde Domain und Grösse', array( '2024/05/foto-300x200.jpg' ), paths( '[et_pb_image src="https://cdn.alt.ch/wp-content/uploads/2024/05/foto-300x200.jpg?x=1"]' ) );
same( 'Maskiert', array( '2024/05/a.jpg' ), paths( '{"url":"https:\/\/x.ch\/wp-content\/uploads\/2024\/05\/a.jpg"}' ) );
same( 'srcset', array( 'a-1.jpg', 'a-2.jpg' ), paths( 'srcset="/wp-content/uploads/a-1.jpg 300w, /wp-content/uploads/a-2.jpg 600w"' ) );
same( 'CSS und PDF', array( 'bg.webp', 'Preise_2026.pdf' ), paths( "a{background:url(/wp-content/uploads/bg.webp)} <a href='/wp-content/uploads/Preise_2026.pdf'>" ) );
same( 'Kodierter Umlaut', array( 'tür.jpg' ), paths( '/wp-content/uploads/t%C3%BCr.jpg' ) );

same( 'Ungültige Zeichen', array( 'a.jpg' ), paths( "\xC3\x28 /wp-content/uploads/a.jpg \xFF" ) );

// Back to the library entry.
foreach ( array(
	'2024/a-300x200.jpg'               => '2024/a.jpg',
	'2024/a-1024x683.jpg'              => '2024/a-scaled.jpg',
	'2024/a.jpg'                       => '2024/a-scaled.jpg',
	'2024/a-e1700000000000-150x150.png' => '2024/a-e1700000000000.png',
	'2024/a-300x200.webp'              => '2024/a.jpeg',
	'2024/a-jpg-300x200.webp'          => '2024/a.jpg',
	'2024/a.jpg.webp'                  => '2024/a.jpg',
	'2024/a-rotated-300x200.jpg'       => '2024/a-rotated.jpg',
	'plan.pdf'                         => 'plan.pdf',
) as $used => $main ) {
	if ( ! in_array( $main, Usage_Parser::main_files( $used ), true ) ) {
		++$failed;
		fwrite( STDERR, "$used führt nicht zu $main\n" );
	}
}

if ( $failed ) {
	exit( 1 );
}
echo "Usage parser tests passed.\n";
