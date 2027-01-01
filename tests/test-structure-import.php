<?php
/**
 * Folder lists and export files become the right tree; damaged files do not.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		public function __construct( public string $code = '', public string $message = '' ) {}
	}
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
	function __( $text ) {
		return $text;
	}
	function apply_filters( $hook, $value ) {
		return $value;
	}
	function check( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "Structure import test failed: {$message}\n" );
			exit( 1 );
		}
	}
	require_once dirname( __DIR__ ) . '/includes/class-structure-import.php';
	require_once dirname( __DIR__ ) . '/includes/class-media-rights.php';

	/**
	 * Rows as full paths.
	 */
	function paths( string $text ): array {
		$rows = \MomentumLab\MediaFolder\Structure_Import::parse( $text );
		if ( is_wp_error( $rows ) ) {
			return array( 'ERROR' );
		}
		$out = array();
		foreach ( $rows as $index => $row ) {
			if ( \MomentumLab\MediaFolder\Structure_Import::ORPHAN === $row['parent'] ) {
				continue;
			}
			check( $row['parent'] < $index, 'parents must come first' );
			$out[ $index ] = ( $row['parent'] < 0 ? '' : $out[ $row['parent'] ] . '>' ) . $row['name'];
		}
		return $out;
	}

	$tree = array( 'Logo', 'Team', 'Team>Porträts', 'Team>Porträts>2027', 'Team>Anlässe', 'Blog' );
	check( $tree === paths( "Logo\nTeam\n  Porträts\n    2027\n  Anlässe\n\nBlog\n" ), 'spaces' );
	check( $tree === paths( "\xEF\xBB\xBFLogo\r\nTeam\r\n\tPorträts\r\n\t\t2027\r\n\tAnlässe\r\nBlog" ), 'tabs, BOM and Windows line ends' );
	check( $tree === paths( "- Logo\n- Team\n  - Porträts\n    * 2027\n  • Anlässe\n- Blog" ), 'list marks' );
	check( $tree === paths( "  Logo\n  Team\n     Porträts\n        2027\n     Anlässe\n  Blog" ), 'an indented list keeps its shape' );
	check( array( 'A', 'A>B', 'A>B>C', 'D' ) === paths( "A / B / C\nD" ), 'paths' );
	check( array( 'A', 'A>B', 'A>B>C' ) === paths( "A/B\n  C" ), 'a subfolder below a path' );
	check( array( 'A-B - C' ) === paths( 'A-B - C' ), 'hyphens in a name stay' );
	check( array( 'ERROR' ) === paths( " \n \n" ), 'an empty list' );
	check( array( 'ERROR' ) === paths( implode( "\n", range( 1, 501 ) ) ), 'too many folders' );

	$export = array(
		'format'  => 'mlab-media-folder-export',
		'folders' => array(
			array( 'source_id' => 7, 'name' => 'Kind', 'parent_id' => 3, 'roles' => array( 'editor' ) ),
			array( 'source_id' => 3, 'name' => 'Eltern', 'parent_id' => 0, 'restricted' => true ),
			array( 'source_id' => 8, 'name' => 'Kreis A', 'parent_id' => 9 ),
			array( 'source_id' => 9, 'name' => 'Kreis B', 'parent_id' => 8 ),
			array( 'source_id' => 10, 'name' => array( 'x' ), 'parent_id' => 0 ),
			'damaged',
		),
	);
	check( array( 'Eltern', 'Eltern>Kind' ) === paths( json_encode( $export ) ), 'an export in any order, without circles' );
	$rows = \MomentumLab\MediaFolder\Structure_Import::parse( json_encode( $export ) );
	check( $rows[0]['locked'] && $rows[1]['locked'], 'restricted folders must be reported' );
	check( ! $rows[0]['unknown'] && $rows[1]['unknown'], 'older exports do not know restrictions to people' );
	check( 4 === count( $rows ), 'folders without a parent in the file are reported' );
	check( array( 'ERROR' ) === paths( '{"format":"other","folders":[]}' ) && array( 'ERROR' ) === paths( '{broken' ), 'foreign files' );

	foreach ( array( '2027-02-28' => true, '2028-02-29' => true, '2027-02-29' => false, '28.02.2027' => false, '2027-2-8' => false, "2027-02-28' OR 1" => false ) as $date => $valid ) {
		check( $valid === \MomentumLab\MediaFolder\Media_Rights::is_date( $date ), "date {$date}" );
	}
	echo "Structure import tests passed.\n";
}
