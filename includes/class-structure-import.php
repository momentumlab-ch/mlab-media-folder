<?php
/**
 * Create a folder structure from a list or from an export file.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Existing folders are kept and reused, so an import can be repeated.
 */
final class Structure_Import {

	const MAX_FOLDERS = 500;
	const MAX_DEPTH   = 20;
	const MAX_BYTES   = 1048576;
	const ORPHAN      = -2;

	/**
	 * Turns a list or an export into rows; "parent" is the index of an earlier row or -1.
	 *
	 * @param string $text List or JSON.
	 * @return array<int,array{name:string,parent:int,color:string,roles:string[],locked:bool}>|WP_Error
	 */
	public static function parse( string $text ) {
		$text = trim( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text ), "\r\n" );
		if ( '' === trim( $text ) ) {
			return self::error( __( 'Enter at least one folder or choose an export file.', 'mlab-media-folder' ) );
		}
		$rows = '{' === ltrim( $text )[0] ? self::parse_export( $text ) : self::parse_list( $text );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		if ( count( $rows ) > self::MAX_FOLDERS ) {
			/* translators: %d: maximum number of folders. */
			return self::error( sprintf( __( 'Please import at most %d folders at once.', 'mlab-media-folder' ), self::MAX_FOLDERS ) );
		}
		return $rows;
	}

	/**
	 * One folder per line. Indentation or "/" makes subfolders.
	 *
	 * @param string $text List.
	 */
	private static function parse_list( string $text ): array {
		$rows  = array();
		$stack = array();
		foreach ( (array) preg_split( '/\R/u', $text ) as $line ) {
			$line = str_replace( "\t", '    ', (string) $line );
			if ( '' === trim( $line ) ) {
				continue;
			}
			preg_match( '/^( *)(?:[-*•]\s+)?(.*)$/u', $line, $match );
			$indent = strlen( $match[1] ?? '' );
			while ( $stack && end( $stack )['indent'] >= $indent ) {
				array_pop( $stack );
			}
			$parent = $stack ? end( $stack )['row'] : -1;
			foreach ( array_filter( array_map( 'trim', explode( '/', $match[2] ?? '' ) ), 'strlen' ) as $name ) {
				$rows[] = array(
					'name'   => $name,
					'parent' => $parent,
					'color'  => '',
					'roles'  => array(),
					'locked' => false,
				);
				$parent = count( $rows ) - 1;
			}
			$stack[] = array(
				'indent' => $indent,
				'row'    => $parent,
			);
		}
		return $rows;
	}

	/**
	 * Export file of this plugin. Parents are put before their children.
	 *
	 * @param string $text JSON.
	 * @return array|WP_Error
	 */
	private static function parse_export( string $text ) {
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) || 'mlab-media-folder-export' !== ( $data['format'] ?? '' ) || ! is_array( $data['folders'] ?? null ) ) {
			return self::error( __( 'This is not an export file of Media Folder.', 'mlab-media-folder' ) );
		}
		$children = array();
		$reached  = array();
		foreach ( $data['folders'] as $folder ) {
			if ( is_array( $folder ) && is_scalar( $folder['name'] ?? null ) && ! empty( $folder['source_id'] ) ) {
				$children[ (int) ( $folder['parent_id'] ?? 0 ) ][] = $folder;
			}
		}
		$rows = array();
		$walk = static function ( int $source, int $above, int $depth ) use ( &$walk, &$rows, &$reached, $children ): void {
			if ( $depth > self::MAX_DEPTH || count( $rows ) > self::MAX_FOLDERS ) {
				return;
			}
			foreach ( $children[ $source ] ?? array() as $folder ) {
				$reached[ (int) $folder['source_id'] ] = true;
				$rows[]                                = self::row( $folder, $above );
				$walk( (int) $folder['source_id'], count( $rows ) - 1, $depth + 1 );
			}
		};
		$walk( 0, -1, 1 );
		// Folders whose parent is not in the file are reported as not created.
		foreach ( array_merge( ...array_values( $children ) ) as $folder ) {
			if ( ! isset( $reached[ (int) $folder['source_id'] ] ) ) {
				$rows[] = self::row( $folder, self::ORPHAN );
			}
		}
		return $rows;
	}

	/**
	 * One folder of an export file.
	 *
	 * @param array $folder Folder.
	 * @param int   $above  Index of the parent row.
	 */
	private static function row( array $folder, int $above ): array {
		$roles = is_array( $folder['roles'] ?? null ) ? array_filter( $folder['roles'], 'is_string' ) : array();
		return array(
			'name'    => (string) $folder['name'],
			'parent'  => $above,
			'color'   => is_string( $folder['color'] ?? null ) ? $folder['color'] : '',
			'roles'   => $roles,
			'locked'  => ! empty( $folder['restricted'] ) || $roles,
			'unknown' => ! isset( $folder['restricted'] ),
		);
	}

	/**
	 * Creates the missing folders.
	 *
	 * @param array $rows Result of parse().
	 * @return array{created:int,existing:int,failed:string[],open:string[],unknown:bool}
	 */
	public static function run( array $rows ): array {
		$result = array(
			'created'  => 0,
			'existing' => 0,
			'failed'   => array(),
			'open'     => array(),
			'unknown'  => in_array( true, array_column( $rows, 'unknown' ), true ),
		);
		$ids    = array();
		foreach ( $rows as $index => $row ) {
			$parent = -1 === $row['parent'] ? 0 : ( $ids[ $row['parent'] ] ?? null );
			$name   = Folders::sanitize_name( $row['name'] );
			if ( null === $parent || is_wp_error( $name ) ) {
				$result['failed'][] = $row['name'];
				continue;
			}
			$found = Migration::find_child_by_name( $name, $parent );
			if ( $found ) {
				$ids[ $index ] = $found;
				++$result['existing'];
				if ( ! self::is_as_restricted( $found, $row ) ) {
					$result['open'][] = $name;
				}
				continue;
			}
			$folder = Folders::create( $name, $parent );
			if ( is_wp_error( $folder ) ) {
				$result['failed'][] = $name;
				continue;
			}
			$ids[ $index ] = $folder['id'];
			++$result['created'];
			self::apply_rules( $folder['id'], $row );
			if ( ! self::is_as_restricted( $folder['id'], $row ) ) {
				$result['open'][] = $name;
			}
		}
		return $result;
	}

	/**
	 * Takes over colour and access of an exported folder.
	 *
	 * @param int   $id  New folder.
	 * @param array $row Row.
	 */
	private static function apply_rules( int $id, array $row ): void {
		$roles = array_values( array_intersect( $row['roles'], array_keys( wp_roles()->roles ) ) );
		if ( ! Features::available( 'folder_permissions' ) ) {
			$roles = array();
		}
		$color = Features::available( 'advanced_folder_style' ) ? (string) sanitize_hex_color( $row['color'] ) : '';
		if ( $roles || '' !== $color ) {
			Folder_Permissions::save( $id, $roles, array(), $color );
		}
	}

	/**
	 * Whether a folder that was restricted in the export has a restriction here, too.
	 *
	 * @param int   $id  Folder.
	 * @param array $row Row.
	 */
	private static function is_as_restricted( int $id, array $row ): bool {
		$rules = Folder_Permissions::get( $id );
		return ! $row['locked'] || $rules['roles'] || $rules['users'];
	}

	/**
	 * Error for the settings page.
	 *
	 * @param string $message Message.
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'mlab_media_folder_structure', $message );
	}
}
