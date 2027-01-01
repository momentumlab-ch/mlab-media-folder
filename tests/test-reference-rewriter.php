<?php
/**
 * References move from a copy to the original, or the value is refused.
 */

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/includes/class-usage-parser.php';
require_once dirname( __DIR__ ) . '/includes/class-reference-rewriter.php';

use MomentumLab\MediaFolder\Reference_Rewriter;

$map = array(
	'2027/01/foto-1.jpg'         => '2026/05/foto.jpg',
	'2027/01/foto-1-300x200.jpg' => '2026/05/foto-300x200.jpg',
	'2027/01/grün 1.jpg'         => '2026/05/grün.jpg',
);
$rewriter = new Reference_Rewriter( 12, 7, $map, '/wp-content/uploads', array( 'x.ch', 'www.x.ch' ) );
$failed   = 0;
function same( string $name, $expected, $actual ): void {
	global $failed;
	if ( $expected !== $actual ) {
		++$failed;
		fwrite( STDERR, "FEHLER {$name}\n  erwartet: " . var_export( $expected, true ) . "\n  erhalten: " . var_export( $actual, true ) . "\n" );
	}
}
$up = 'https://x.ch/wp-content/uploads/';

// Blocks.
same(
	'Bildblock',
	'<!-- wp:image {"id":7,"sizeSlug":"medium"} --><figure><img src="' . $up . '2026/05/foto-300x200.jpg" alt="A &amp; B" class="wp-image-7"/></figure><!-- /wp:image --><p>12 Uhr</p>',
	$rewriter->rewrite( '<!-- wp:image {"id":12,"sizeSlug":"medium"} --><figure><img src="' . $up . '2027/01/foto-1-300x200.jpg" alt="A &amp; B" class="wp-image-12"/></figure><!-- /wp:image --><p>12 Uhr</p>', false )
);
same( 'Medien und Text', '<!-- wp:media-text {"mediaId":7,"x":1.0,"o":{}} -->', $rewriter->rewrite( '<!-- wp:media-text {"mediaId":12,"x":1.0,"o":{}} -->', false ) );
same( 'Galerie alt', '<!-- wp:gallery {"ids":[3,7,120]} --><img data-id="7" data-link="/?attachment_id=7" class="wp-image-7"/><!-- /wp:gallery -->', $rewriter->rewrite( '<!-- wp:gallery {"ids":[3,12,120]} --><img data-id="12" data-link="/?attachment_id=12" class="wp-image-12"/><!-- /wp:gallery -->', false ) );
same( 'Zeichen im Block', '<!-- wp:cover {"id":7,"t":"a\u002d\u002db \u003cb\u003e \u0022q\u0022 \u0026 ü /"} /-->', $rewriter->rewrite( '<!-- wp:cover {"id":12,"t":"a\u002d\u002db \u003cb\u003e \u0022q\u0022 \u0026 ü /"} /-->', false ) );
same( 'Menülink mit gleicher Nummer: abgelehnt', null, $rewriter->rewrite( '<!-- wp:navigation-link {"id":12,"kind":"taxonomy"} /-->', false ) );
same( 'Unbekannte Grösse: abgelehnt', null, $rewriter->rewrite( '<img src="' . $up . '2027/01/foto-1-999x999.jpg">', false ) );
same( 'Andere Datei mit ähnlichem Namen', '<img src="' . $up . '2026/05/foto.jpg"><img src="' . $up . '2027/01/foto-10.jpg">', $rewriter->rewrite( '<img src="' . $up . '2027/01/foto-1.jpg"><img src="' . $up . '2027/01/foto-10.jpg">', false ) );

// Shortcodes and Divi.
same( 'Galerie', '[gallery ids="1,7,112"] [caption id="attachment_7"]', $rewriter->rewrite( '[gallery ids="1,12,112"] [caption id="attachment_12"]', false ) );
same( 'Divi', '[et_pb_gallery gallery_ids="7,13"][et_pb_image src="' . $up . '2026/05/foto.jpg"]', $rewriter->rewrite( '[et_pb_gallery gallery_ids="12,13"][et_pb_image src="' . $up . '2027/01/foto-1.jpg"]', false ) );
same( 'Umlaute', $up . '2026/05/gr%C3%BCn.jpg', $rewriter->rewrite( $up . '2027/01/gr%C3%BCn%201.jpg', false ) );

// Elementor.
$elementor = json_encode( array( array( 'id' => '12', 'elType' => 'widget', 'settings' => array( 'image' => array( 'url' => $up . '2027/01/foto-1.jpg', 'id' => 12 ), 'gallery' => array( array( 'id' => 12, 'url' => $up . '2027/01/foto-1.jpg' ) ), 'html' => '<img src="' . $up . '2027/01/foto-1.jpg">', 'post' => 12, 'leer' => new stdClass() ) ) ) );
$expected  = str_replace( array( '2027\/01\/foto-1.jpg', '"id":12' ), array( '2026\/05\/foto.jpg', '"id":7' ), $elementor );
same( 'Elementor: nur wo es sicher ist', null, $rewriter->rewrite( $elementor, false ) );
same( 'Elementor', str_replace( '"id":"12"', '"id":"a1"', $expected ), $rewriter->rewrite( str_replace( '"id":"12"', '"id":"a1"', $elementor ), false ) );

// Plain values and PHP arrays.
same( 'Beitragsbild', '7', $rewriter->rewrite( '12', true ) );
same( 'Produktgalerie', '5,7,121', $rewriter->rewrite( '5,12,121', true ) );
same( 'ACF-Galerie', serialize( array( '3', '7', 7 ) ), $rewriter->rewrite( serialize( array( '3', '12', 12 ) ), true ) );
same( 'Download', serialize( array( 'x' => array( 'name' => 'A', 'file' => $up . '2026/05/foto.jpg' ) ) ), $rewriter->rewrite( serialize( array( 'x' => array( 'name' => 'A', 'file' => $up . '2027/01/foto-1.jpg' ) ) ), false ) );
same( 'Objekt: abgelehnt', null, $rewriter->rewrite( 'O:8:"stdClass":1:{s:8:"image_id";i:12;}', false ) );
same( 'Beschädigt: abgelehnt', null, $rewriter->rewrite( 'a:1:{s:8:"image_id";i:12;', false ) );
same( 'Kodierter Elementor-Tag: abgelehnt', null, $rewriter->rewrite( '[elementor-tag settings="' . rawurlencode( '{"image":{"id":12,"url":"u"}}' ) . '"]', false ) );
same( 'Betrifft nichts', false, $rewriter->concerns( '<p>12</p> wp-image-120', false ) );

// Everything that only looks like a file.
$inner = serialize( array( 'url' => $up . '2027/01/foto-1.jpg', 'image_id' => 12 ) );
$fixed = serialize( array( 'url' => $up . '2026/05/foto.jpg', 'image_id' => 7 ) );
same( 'Doppelt serialisiert', serialize( array( 'data' => $fixed ) ), $rewriter->rewrite( serialize( array( 'data' => $inner ) ), false ) );
same( 'Serialisiert in JSON', json_encode( array( 'data' => $fixed ) ), $rewriter->rewrite( json_encode( array( 'data' => $inner ) ), false ) );
same( 'Innen beschädigt: abgelehnt', null, $rewriter->rewrite( serialize( array( 'data' => 'a:1:{s:3:"url";s:9:"' . $up . '2027/01/foto-1.jpg";}' ) ), false ) );
same( 'Fremde Website: abgelehnt', null, $rewriter->rewrite( '<img src="https://partner.example/wp-content/uploads/2027/01/foto-1.jpg">', false ) );
same( 'Zweite Installation: abgelehnt', null, $rewriter->rewrite( '<img src="https://x.ch/shop/wp-content/uploads/2027/01/foto-1.jpg">', false ) );
same( 'Ohne Host', '<img src="/wp-content/uploads/2026/05/foto.jpg" srcset="//www.x.ch/wp-content/uploads/2026/05/foto-300x200.jpg 300w">', $rewriter->rewrite( '<img src="/wp-content/uploads/2027/01/foto-1.jpg" srcset="//www.x.ch/wp-content/uploads/2027/01/foto-1-300x200.jpg 300w">', false ) );
same( 'Kategorien: abgelehnt', null, $rewriter->rewrite( '[product_categories ids="12,14"]', false ) );
same( 'Block mit IDs: abgelehnt', null, $rewriter->rewrite( '<!-- wp:acme/terms {"ids":[12,14]} /-->', false ) );
same( 'Profil: abgelehnt', null, $rewriter->rewrite( serialize( array( 'profile_id' => 12 ) ), false ) );
same( 'Fremdes Video: abgelehnt', null, $rewriter->rewrite( '{"video_id":"12","provider":"vimeo"}', false ) );
same( 'Eigenes Video', '{"video_id":7,"url":"\/wp-content\/uploads\/2026\/05\/foto.jpg"}', $rewriter->rewrite( '{"video_id":12,"url":"\/wp-content\/uploads\/2027\/01\/foto-1.jpg"}', false ) );
same( 'Grosse Zahl: abgelehnt', null, $rewriter->rewrite( '{"image_id":12,"fb":12345678901234567890}', false ) );
same( 'Genaue Zahl: abgelehnt', null, $rewriter->rewrite( '{"image_id":12,"p":0.1234567890123456789}', false ) );
same( 'Zahl im Text', '{"image_id":7,"t":"1 \"2\" 12345678901234567890"}', $rewriter->rewrite( '{"image_id":12,"t":"1 \"2\" 12345678901234567890"}', false ) );

if ( $failed ) {
	exit( 1 );
}
echo "Reference rewriter tests passed.\n";
