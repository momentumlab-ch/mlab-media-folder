<?php
/**
 * Merges files with the same content: every place uses one file, the copies
 * go to the trash.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Plans, applies and undoes a merge.
 *
 * A merge changes single stored values ("cells"). Each one is planned and
 * proven before anything is written, saved before it is changed, and only
 * changed if nobody else changed it in between.
 */
final class Merge {

	/**
	 * List of the last merges.
	 */
	const OPTION = 'mlab_mf_merges';

	/**
	 * Prefix of the saved values, one option per cell.
	 */
	const SAVED = 'mlab_mf_merge_';

	/**
	 * How long a merge can be undone.
	 */
	const KEEP = 30 * DAY_IN_SECONDS;

	/**
	 * Largest amount of saved text per merge.
	 */
	const MAX_BYTES = 32 * MB_IN_BYTES;

	/**
	 * Details the original takes over from the copy where it has none.
	 */
	const DETAILS = array( '_wp_attachment_image_alt', Media_Rights::CREDIT_META, Media_Rights::LICENSE_META, Media_Rights::EXPIRES_META );

	/**
	 * Whether the current user may merge.
	 */
	public static function allowed(): bool {
		return Features::available( 'merge' ) && current_user_can( Plugin::settings_capability() ) && current_user_can( 'edit_others_posts' );
	}

	/**
	 * Groups of files with the same content.
	 *
	 * @param int $limit Maximum number of groups.
	 * @return array<int,int[]> Lists of attachment IDs, lowest first.
	 */
	public static function groups( int $limit = 100 ): array {
		$groups = array();
		foreach ( Health::content_groups() as $ids ) {
			$ids = array_values( array_filter( $ids, static fn( int $id ): bool => Folder_Permissions::can_access_attachment( $id ) && current_user_can( 'edit_post', $id ) ) );
			// Entries that share one physical file are no copies.
			$files = array();
			foreach ( $ids as $id ) {
				$files[ (string) get_post_meta( $id, '_wp_attached_file', true ) ][] = $id;
			}
			$ids = array_map( static fn( array $same ): int => $same[0], array_values( array_filter( $files, static fn( array $same ): bool => 1 === count( $same ) ) ) );
			if ( count( $ids ) > 1 ) {
				$groups[] = $ids;
			}
			if ( count( $groups ) >= $limit ) {
				break;
			}
		}
		return $groups;
	}

	/**
	 * Checks a merge without changing anything.
	 *
	 * @param int $original File that stays.
	 * @param int $copy     File that goes.
	 * @return array{cells:array[], sources:array<string,int[]>, problems:string[]}
	 */
	public static function plan( int $original, int $copy ): array {
		$plan = array(
			'cells'    => array(),
			'sources'  => array(),
			'problems' => array(),
		);
		$stop = self::obstacle( $original, $copy );
		if ( '' !== $stop ) {
			$plan['problems'][] = $stop;
			return $plan;
		}
		Usage_Index::check_now( array( $copy ), true );
		$rewriter = new Reference_Rewriter( $copy, $original, self::paths( $original, $copy ), Usage_Index::upload_path(), self::hosts() );
		foreach ( Usage_Index::places( array( $copy ) )[ $copy ]['places'] as $place ) {
			if ( 'folder_gallery' === $place['place'] ) {
				if ( array_diff( Folders::all_of_attachment( $copy ), Folders::all_of_attachment( $original ) ) ) {
					$plan['problems'][] = self::problem( $place, __( 'a folder gallery shows the folder of this copy', 'mlab-media-folder' ) );
				}
				continue;
			}
			if ( isset( $plan['sources'][ $place['type'] ][ $place['id'] ] ) ) {
				continue;
			}
			$plan['sources'][ $place['type'] ][ $place['id'] ] = $place['id'];
			$cells = self::cells( $place, $rewriter, $copy );
			if ( is_string( $cells ) ) {
				$plan['problems'][] = self::problem( $place, $cells );
				continue;
			}
			$plan['cells'] = array_merge( $plan['cells'], $cells );
		}
		$plan['problems'] = array_merge( $plan['problems'], self::unknown_fields( $copy, $plan['cells'] ), self::page_links( $copy, $plan['cells'] ) );
		if ( self::bytes( $plan['cells'] ) > self::MAX_BYTES ) {
			$plan['problems'][] = __( 'This copy is used in too many large pages to change them at once.', 'mlab-media-folder' );
		}
		$plan['problems'] = array_values( array_unique( $plan['problems'] ) );
		return $plan;
	}

	/**
	 * Reason why two files cannot be merged at all.
	 *
	 * @param int $original File that stays.
	 * @param int $copy     File that goes.
	 * @return string Empty if nothing speaks against it.
	 */
	private static function obstacle( int $original, int $copy ): string {
		foreach ( array( $original, $copy ) as $id ) {
			if ( 'attachment' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) || ! Folder_Permissions::can_access_attachment( $id ) || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'delete_post', $id ) ) {
				return __( 'This file is no longer available.', 'mlab-media-folder' );
			}
		}
		$files = array_map( 'get_attached_file', array( $original, $copy ) );
		if ( $original === $copy || ! is_file( $files[0] ) || ! is_file( $files[1] ) || wp_normalize_path( (string) realpath( $files[0] ) ) === wp_normalize_path( (string) realpath( $files[1] ) ) ) {
			return __( 'These entries do not have two separate files.', 'mlab-media-folder' );
		}
		if ( get_post_mime_type( $original ) !== get_post_mime_type( $copy ) || filesize( $files[0] ) !== filesize( $files[1] ) || hash_file( 'sha256', $files[0] ) !== hash_file( 'sha256', $files[1] ) ) {
			return __( 'The files are no longer identical.', 'mlab-media-folder' );
		}
		if ( self::language( $original ) !== self::language( $copy ) ) {
			return __( 'The files belong to different languages.', 'mlab-media-folder' );
		}
		if ( ! Usage_Audit::status()['complete'] || ! Usage_Index::ready() ) {
			return __( 'The website is still being checked for usages. Please try again in a few minutes.', 'mlab-media-folder' );
		}
		foreach ( array_slice( self::DETAILS, 1 ) as $key ) {
			$values = array( (string) get_post_meta( $original, $key, true ), (string) get_post_meta( $copy, $key, true ) );
			if ( '' !== $values[0] && '' !== $values[1] && $values[0] !== $values[1] ) {
				return __( 'The image rights of the files differ. Please align them first.', 'mlab-media-folder' );
			}
		}
		return '';
	}

	/**
	 * Language of a file with WPML or Polylang.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function language( int $id ): string {
		if ( function_exists( 'pll_get_post_language' ) ) {
			return (string) pll_get_post_language( $id );
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filter of WPML.
			return (string) apply_filters(
				'wpml_element_language_code',
				null,
				array(
					'element_id'   => $id,
					'element_type' => 'attachment',
				)
			);
		}
		return '';
	}

	/**
	 * Files of the copy and the same files of the original.
	 *
	 * @param int $original File that stays.
	 * @param int $copy     File that goes.
	 * @return array<string,string> Paths relative to the uploads folder.
	 */
	private static function paths( int $original, int $copy ): array {
		$from = self::files( $copy );
		$to   = self::files( $original );
		$map  = array();
		foreach ( $from as $size => $path ) {
			if ( isset( $to[ $size ] ) ) {
				$map[ $path ] = $to[ $size ];
			}
		}
		return $map;
	}

	/**
	 * Files of one entry by size.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,string>
	 */
	private static function files( int $id ): array {
		$file   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$folder = str_contains( $file, '/' ) ? dirname( $file ) . '/' : '';
		$files  = array( 'main' => $file );
		$meta   = wp_get_attachment_metadata( $id, true );
		$meta   = is_array( $meta ) ? $meta : array();
		// Without a scaled version the main file is the original.
		$files['source'] = ! empty( $meta['original_image'] ) ? $folder . wp_basename( (string) $meta['original_image'] ) : $file;
		$base            = trailingslashit( wp_get_upload_dir()['basedir'] );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) && is_file( $base . $folder . $size['file'] ) ) {
				$files[ (int) ( $size['width'] ?? 0 ) . 'x' . (int) ( $size['height'] ?? 0 ) . ( $size['mime-type'] ?? '' ) ] = $folder . $size['file'];
			}
		}
		return $files;
	}

	/**
	 * Changed values of one place.
	 *
	 * @param array              $place    Place from the usage index.
	 * @param Reference_Rewriter $rewriter Rewriter.
	 * @param int                $copy     File that goes.
	 * @return array[]|string Cells, or the reason why it is not possible.
	 */
	private static function cells( array $place, Reference_Rewriter $rewriter, int $copy ) {
		if ( 'post' === $place['type'] ) {
			$lock = explode( ':', (string) get_post_meta( $place['id'], '_edit_lock', true ) );
			if ( (int) $lock[0] > time() - 150 ) {
				return __( 'is open in the editor at the moment', 'mlab-media-folder' );
			}
		}
		$manual = __( 'please change it by hand', 'mlab-media-folder' );
		$cells  = array();
		foreach ( Usage_Index::stored( $place['type'], array( $place['id'] ) ) as $value ) {
			if ( 'post_content' === $value['name'] && (int) wp_get_post_parent_id( $copy ) === $place['id'] && preg_match( '/\[gallery(?![^\]]*\bids=)[^\]]*\]/', (string) $value['value'] ) ) {
				return $manual;
			}
			if ( ! $rewriter->concerns( $value['value'], $value['plain'] ) ) {
				continue;
			}
			if ( 'site' === $place['type'] && ! in_array( $value['name'], array( 'site_icon', 'site_logo', 'woocommerce_placeholder_image' ), true ) && ! str_starts_with( $value['name'], 'theme_mods_' ) ) {
				return $manual;
			}
			if ( $value['plain'] && ! self::certain( $place, $value['name'] ) ) {
				return $manual;
			}
			$after = $rewriter->rewrite( (string) $value['value'], $value['plain'] );
			if ( null === $after ) {
				return $manual;
			}
			$cells[] = array(
				'type'   => $place['type'],
				'source' => $place['id'],
				'name'   => $value['name'],
				'row'    => $value['row'],
				'before' => (string) $value['value'],
				'after'  => $after,
			);
		}
		// The index knows a use the values do not explain.
		return $cells ? $cells : $manual;
	}

	/**
	 * Addresses under which the files of this website are linked.
	 *
	 * @return string[] Hosts with port.
	 */
	private static function hosts(): array {
		$hosts = array();
		foreach ( array( home_url(), site_url(), wp_get_upload_dir()['baseurl'] ) as $url ) {
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			$port = wp_parse_url( $url, PHP_URL_PORT );
			$bare = (string) preg_replace( '/^www\./i', '', $host );
			foreach ( array( $host, $bare, 'www.' . $bare ) as $name ) {
				$hosts[] = $name . ( $port ? ':' . $port : '' );
			}
		}
		/**
		 * Filters the hosts whose upload addresses belong to this website, for
		 * example to add a CDN. Addresses on other hosts are never changed.
		 *
		 * @param string[] $hosts Hosts, with port if there is one.
		 */
		return array_values( array_unique( array_filter( (array) apply_filters( 'mlab_media_folder_merge_hosts', $hosts ), 'is_string' ) ) );
	}

	/**
	 * Links to the page WordPress makes for the copy.
	 *
	 * @param int     $copy  File that goes.
	 * @param array[] $cells Planned cells.
	 * @return string[] Problems.
	 */
	private static function page_links( int $copy, array $cells ): array {
		global $wpdb;
		$rule  = '[?&]attachment_id=' . $copy . '(?!\d)';
		$likes = array( '%attachment_id=' . $copy . '%' );
		$path  = '/' . trim( (string) wp_parse_url( (string) get_attachment_link( $copy ), PHP_URL_PATH ), '/' );
		if ( '' !== (string) get_option( 'permalink_structure' ) && trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) !== trim( $path, '/' ) ) {
			$rule   .= '|' . preg_quote( $path, '#' ) . '(?=/?(?:["\'\s<\#?]|$))';
			$likes[] = '%' . $wpdb->esc_like( $path ) . '%';
		}
		$values = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Has to be current.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ( 'revision', 'attachment' ) AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 500", $likes[0], $likes[1] ?? $likes[0] ) );
		foreach ( (array) $rows as $row ) {
			$values[ 'post' . $row->ID . 'post_content' ] = array( 'post', (int) $row->ID, $row->post_content );
		}
		foreach ( $cells as $cell ) {
			$values[ $cell['type'] . $cell['source'] . $cell['name'] ] = array( $cell['type'], $cell['source'], $cell['after'] );
		}
		$problems = array();
		foreach ( $values as $value ) {
			if ( preg_match( '#' . $rule . '#i', Usage_Parser::normalize( $value[2] ) ) ) {
				$place      = array(
					'type'  => $value[0],
					'id'    => $value[1],
					'place' => '',
				);
				$problems[] = self::problem( $place, __( 'links to the page of this copy, please change it by hand', 'mlab-media-folder' ) );
			}
		}
		return $problems;
	}

	/**
	 * Fields of other plugins that hold the number of the copy and are named
	 * like a file. Their meaning is likely but not certain.
	 *
	 * @param int     $copy  File that goes.
	 * @param array[] $cells Planned cells.
	 * @return string[] Problems.
	 */
	private static function unknown_fields( int $copy, array $cells ): array {
		global $wpdb;
		$known    = array();
		$problems = array();
		foreach ( $cells as $cell ) {
			$known[ $cell['type'] . ( 'site' === $cell['type'] ? $cell['name'] : $cell['row'] ) ] = true;
		}
		$name  = 'image|img|media|attachment|thumbnail|logo|icon|photo|picture|gallery|video|audio|poster|cover|banner|background|avatar|file';
		$list  = '(^|,|"|\\[|i:) *' . $copy . ' *(,|"|;|\\]|$)';
		$error = false;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Rare, and has to be current.
		foreach ( array(
			'post' => 'meta_id',
			'term' => 'meta_id',
			'user' => 'umeta_id',
		) as $type => $key ) {
			$table = (string) _get_meta_table( $type );
			// The names come from the index of the table, so only few rows are read.
			$keys = array_filter( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i', $table ) ), static fn( $field ): bool => preg_match( '/' . $name . '/i', (string) $field ) && ! preg_match( '/^_(?:wp_attach|mlab_)/', (string) $field ) );
			$rows = array();
			foreach ( array_chunk( $keys, 500 ) as $part ) {
				$marks = implode( ',', array_fill( 0, count( $part ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only.
				$rows  = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( "SELECT %i AS row_id, %i AS source, meta_key AS name FROM %i WHERE meta_key IN ({$marks}) AND meta_value REGEXP %s", array_merge( array( $key, $type . '_id', $table ), $part, array( $list ) ) ) ) );
				$error = $error || '' !== $wpdb->last_error;
			}
			foreach ( $rows as $row ) {
				if ( isset( $known[ $type . $row->row_id ] ) || ( 'post' === $type && 'revision' === get_post_type( (int) $row->source ) ) ) {
					continue;
				}
				$place      = array(
					'type'  => $type,
					'id'    => (int) $row->source,
					'place' => '',
				);
				$problems[] = self::problem( $place, self::field_reason( $row->name ) );
			}
		}
		$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name REGEXP %s AND option_value REGEXP %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s", $name, $list, $wpdb->esc_like( 'mlab_' ) . '%', $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		if ( $error || '' !== $wpdb->last_error ) {
			$problems[] = __( 'The fields of other plugins could not be checked.', 'mlab-media-folder' );
		}
		foreach ( $rows as $option ) {
			if ( ! isset( $known[ 'site' . $option ] ) && ! str_ends_with( $option, '_size_w' ) && ! str_ends_with( $option, '_size_h' ) ) {
				$place      = array(
					'type'  => 'site',
					'id'    => 0,
					'place' => $option,
				);
				$problems[] = self::problem( $place, self::field_reason( $option ) );
			}
		}
		return $problems;
	}

	/**
	 * Reason for a field whose meaning is not certain.
	 *
	 * @param string $name Name of the field.
	 */
	private static function field_reason( string $name ): string {
		/* translators: %s: technical name of a field. */
		return sprintf( __( 'the field "%s" may use this file, please change it by hand', 'mlab-media-folder' ), $name );
	}

	/**
	 * Whether a field certainly holds IDs of files. Without its plugin (ACF)
	 * the number in a field can also be a person or a category.
	 *
	 * @param array  $place Place.
	 * @param string $name  Meta key or option.
	 */
	private static function certain( array $place, string $name ): bool {
		if ( 'site' === $place['type'] || isset( Usage_Index::META_PLACES[ $name ] ) || '_menu_item_object_id' === $name ) {
			return true;
		}
		return Reference_Rewriter::is_known_field( (string) get_metadata( $place['type'], $place['id'], '_' . $name, true ) );
	}

	/**
	 * Applies a merge.
	 *
	 * @param int $original File that stays.
	 * @param int $copy     File that goes.
	 * @return array|WP_Error Entry of the list of merges.
	 */
	public static function run( int $original, int $copy ) {
		if ( ! self::lock() ) {
			return self::error( __( 'Another merge is running. Please try again in a moment.', 'mlab-media-folder' ) );
		}
		self::keep_running();
		try {
			$plan = self::plan( $original, $copy );
			if ( $plan['problems'] ) {
				return self::error( implode( ' ', $plan['problems'] ) );
			}
			$cells                                = array_merge( $plan['cells'], self::details( $original, $copy ) );
			$plan['sources']['post'][ $original ] = $original;

			$entry = array(
				'id'       => strtolower( wp_generate_password( 12, false ) ),
				'time'     => time(),
				'original' => $original,
				'copy'     => $copy,
				'name'     => get_the_title( $original ),
				'cells'    => count( $cells ),
				'places'   => count( $plan['cells'] ),
				'trashed'  => false,
				'state'    => 'running',
			);
			if ( ! self::save( $entry, $cells ) ) {
				return self::error( __( 'The backup could not be saved. Nothing was changed.', 'mlab-media-folder' ) );
			}
			if ( ! self::apply( $entry, $cells, $plan['sources'] ) ) {
				return self::error( __( 'Something changed in the meantime, so the merge was undone. Please try again.', 'mlab-media-folder' ) );
			}
			if ( Safe_Delete::trash_active() && EMPTY_TRASH_DAYS ) {
				$entry['trashed'] = (bool) wp_trash_post( $copy );
			}
			$entry['state'] = 'done';
			self::remember( $entry );
			return $entry;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Writes the cells and checks the result. Takes everything back if a
	 * value changed in between or the copy is still used.
	 *
	 * @param array   $entry   Merge.
	 * @param array[] $cells   Cells.
	 * @param array   $sources Changed sources by type.
	 */
	private static function apply( array $entry, array $cells, array $sources ): bool {
		$done = array();
		$good = true;
		foreach ( $cells as $cell ) {
			if ( ! self::write( $cell, $cell['before'], $cell['after'] ) ) {
				$good = false;
				break;
			}
			$done[] = $cell;
		}
		self::refresh( $sources );
		if ( $good ) {
			Usage_Index::check_now( array( $entry['copy'] ), true );
			$left = array_filter( Usage_Index::places( array( $entry['copy'] ) )[ $entry['copy'] ]['places'], static fn( array $place ): bool => 'folder_gallery' !== $place['place'] );
			$good = ! $left;
		}
		if ( ! $good ) {
			$kept = false;
			foreach ( array_reverse( $done ) as $cell ) {
				$kept = ! self::write( $cell, $cell['after'], $cell['before'] ) || $kept;
			}
			self::drop_empty( $cells );
			self::refresh( $sources );
			if ( ! $kept ) {
				self::forget( $entry );
			}
		}
		return $good;
	}

	/**
	 * Takes a merge back. Values somebody changed since then stay as they are.
	 *
	 * @param string $id Merge ID.
	 * @return array|WP_Error { changed: string[] } with the places that stayed.
	 */
	public static function undo( string $id ) {
		$entry = self::all()[ $id ] ?? null;
		if ( ! $entry ) {
			return self::error( __( 'This merge can no longer be undone.', 'mlab-media-folder' ), 404 );
		}
		if ( ! self::lock() ) {
			return self::error( __( 'Another merge is running. Please try again in a moment.', 'mlab-media-folder' ) );
		}
		self::keep_running();
		try {
			if ( 'attachment' !== get_post_type( $entry['copy'] ) ) {
				self::forget( $entry );
				return self::error( __( 'The copy was deleted for good, so this merge can no longer be undone.', 'mlab-media-folder' ), 410 );
			}
			$cells   = array();
			$sources = array();
			$changed = array();
			for ( $index = $entry['cells'] - 1; $index >= 0; $index-- ) {
				$cell = get_option( self::SAVED . $entry['id'] . '_' . $index );
				if ( is_array( $cell ) ) {
					$cells[] = $cell;
				}
			}
			if ( self::newer_change( $entry, $cells ) ) {
				return self::error( __( 'A later merge changed the same page. Please undo that one first.', 'mlab-media-folder' ) );
			}
			if ( 'trash' === get_post_status( $entry['copy'] ) ) {
				wp_untrash_post( $entry['copy'] );
			}
			foreach ( $cells as $cell ) {
				$sources[ $cell['type'] ][ $cell['source'] ] = $cell['source'];
				$now = self::read( $cell );
				if ( $now === $cell['before'] ) {
					continue;
				}
				if ( null === $now || md5( $now ) !== $cell['after'] || ! self::write( $cell, $now, $cell['before'] ) ) {
					$place     = Usage_Index::describe(
						array(
							'type'  => $cell['type'],
							'id'    => $cell['source'],
							'place' => 'site' === $cell['type'] ? $cell['name'] : '',
						)
					);
					$changed[] = $place ? $place['label'] : $cell['name'];
				}
			}
			self::drop_empty( $cells );
			self::refresh( $sources );
			self::forget( $entry );
			return array( 'changed' => array_values( array_unique( $changed ) ) );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Whether a later merge changed one of the same values.
	 *
	 * @param array   $entry Merge.
	 * @param array[] $cells Its cells.
	 */
	private static function newer_change( array $entry, array $cells ): bool {
		$mine = array();
		foreach ( $cells as $cell ) {
			$mine[ implode( '|', self::address( $cell ) ) ] = true;
		}
		foreach ( self::all() as $id => $other ) {
			if ( $id === $entry['id'] ) {
				// Newest first: the rest is older.
				return false;
			}
			for ( $index = 0; $index < $other['cells']; $index++ ) {
				$cell = get_option( self::SAVED . $id . '_' . $index );
				if ( is_array( $cell ) && isset( $mine[ implode( '|', self::address( $cell ) ) ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Removes the empty entries details() added for the original.
	 *
	 * @param array[] $cells Cells.
	 */
	private static function drop_empty( array $cells ): void {
		foreach ( $cells as $cell ) {
			if ( ! empty( $cell['added'] ) && '' === self::read( $cell ) ) {
				delete_metadata_by_mid( 'post', $cell['row'] );
			}
		}
	}

	/**
	 * Forgets merges that are too old or whose copy is gone.
	 *
	 * @param int $deleted Attachment that is being deleted.
	 */
	public static function clean_up( $deleted = 0 ): void {
		foreach ( self::all() as $entry ) {
			if ( $entry['time'] < time() - self::KEEP || (int) $deleted === $entry['copy'] || 'attachment' !== get_post_type( $entry['copy'] ) ) {
				self::forget( $entry );
			}
		}
	}

	/**
	 * Days a merge can be undone. The trash can be emptied earlier.
	 */
	public static function days(): int {
		return (int) min( self::KEEP / DAY_IN_SECONDS, EMPTY_TRASH_DAYS ? EMPTY_TRASH_DAYS : self::KEEP );
	}

	/**
	 * Details the original does not have yet.
	 *
	 * @param int $original File that stays.
	 * @param int $copy     File that goes.
	 * @return array[] Cells.
	 */
	private static function details( int $original, int $copy ): array {
		$cells = array();
		$posts = array( get_post( $original ), get_post( $copy ) );
		foreach ( array( 'post_excerpt', 'post_content' ) as $column ) {
			if ( '' === trim( $posts[0]->$column ) && '' !== trim( $posts[1]->$column ) ) {
				$cells[] = array(
					'type'   => 'post',
					'source' => $original,
					'name'   => $column,
					'row'    => 0,
					'before' => $posts[0]->$column,
					'after'  => $posts[1]->$column,
				);
			}
		}
		foreach ( self::DETAILS as $key ) {
			$value = (string) get_post_meta( $copy, $key, true );
			if ( '' === $value || '' !== (string) get_post_meta( $original, $key, true ) ) {
				continue;
			}
			// An empty entry first, so that every cell is a plain change.
			$old = self::meta_row( $original, $key );
			$row = $old ? $old : (int) add_post_meta( $original, $key, '', true );
			if ( $row ) {
				$cells[] = array(
					'type'   => 'post',
					'source' => $original,
					'name'   => $key,
					'row'    => $row,
					'before' => '',
					'after'  => $value,
					'added'  => ! $old,
				);
			}
		}
		return $cells;
	}

	/**
	 * ID of a meta row.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key Meta key.
	 */
	private static function meta_row( int $id, string $key ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API for the row ID.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $id, $key ) );
	}

	/**
	 * Table, key and column of a cell.
	 *
	 * @param array $cell Cell.
	 * @return array{0:string, 1:string, 2:string|int, 3:string}
	 */
	private static function address( array $cell ): array {
		global $wpdb;
		if ( 'site' === $cell['type'] ) {
			return array( $wpdb->options, 'option_name', $cell['name'], 'option_value' );
		}
		if ( 'post' === $cell['type'] && in_array( $cell['name'], array( 'post_content', 'post_excerpt' ), true ) ) {
			return array( $wpdb->posts, 'ID', $cell['source'], $cell['name'] );
		}
		return array( (string) _get_meta_table( $cell['type'] ), 'user' === $cell['type'] ? 'umeta_id' : 'meta_id', $cell['row'], 'meta_value' );
	}

	/**
	 * Stored value of a cell.
	 *
	 * @param array $cell Cell.
	 * @return string|null Null if the row is gone.
	 */
	private static function read( array $cell ): ?string {
		global $wpdb;
		list( $table, $key, $id, $column ) = self::address( $cell );
		// Not get_var(): it returns null for an empty text.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Exact stored value.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s', $column, $table, $key, $id ), ARRAY_N );
		return $row ? (string) $row[0] : null;
	}

	/**
	 * Changes a cell if it still has the expected value. Written directly:
	 * the WordPress functions would filter HTML, add slashes or convert
	 * serialized values, and the value must stay the same in every other way.
	 *
	 * @param array  $cell Cell.
	 * @param string $from Expected value.
	 * @param string $to   New value.
	 */
	private static function write( array $cell, string $from, string $to ): bool {
		global $wpdb;
		list( $table, $key, $id, $column ) = self::address( $cell );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above; the caches are cleared in refresh().
		$rows = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE %i = %s AND CAST( %i AS BINARY ) = CAST( %s AS BINARY )', $table, $column, $to, $key, $id, $column, $from ) );
		return 1 === $rows && self::read( $cell ) === $to;
	}

	/**
	 * Clears the caches of changed content and reads it into the index again.
	 *
	 * @param array<string,int[]> $sources Source IDs by type.
	 */
	private static function refresh( array $sources ): void {
		global $wpdb;
		foreach ( $sources as $type => $ids ) {
			$ids = array_values( $ids );
			if ( 'site' === $type ) {
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Names only.
				$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'theme_mods_' ) . '%' ) );
				foreach ( array_merge( array( 'site_icon', 'site_logo', 'woocommerce_placeholder_image' ), $names ) as $name ) {
					wp_cache_delete( $name, 'options' );
				}
			}
			foreach ( $ids as $id ) {
				if ( 'post' === $type ) {
					self::clear_builder( $id );
					clean_post_cache( $id );
				} elseif ( 'term' === $type ) {
					clean_term_cache( $id );
				} elseif ( 'user' === $type ) {
					clean_user_cache( $id );
				}
				if ( 'site' !== $type ) {
					wp_cache_delete( $id, $type . '_meta' );
				}
			}
			Usage_Index::index( $type, $ids );
		}
		Folders::clear_cache();

		/**
		 * Fires after references to a file were changed. Page caches can use it.
		 *
		 * @param array<string,int[]> $sources Changed posts, terms, users and settings.
		 */
		do_action( 'mlab_media_folder_references_changed', $sources );
	}

	/**
	 * Elementor and WooCommerce keep finished parts of a page.
	 *
	 * @param int $id Post ID.
	 */
	private static function clear_builder( int $id ): void {
		delete_post_meta( $id, '_elementor_element_cache' );
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) && '' !== (string) get_post_meta( $id, '_elementor_data', true ) ) {
			\Elementor\Core\Files\CSS\Post::create( $id )->delete();
		}
		if ( function_exists( 'wc_delete_product_transients' ) && 'product' === get_post_type( $id ) ) {
			wc_delete_product_transients( $id );
		}
	}

	/**
	 * Merges that can be undone, newest first.
	 *
	 * @return array<string,array>
	 */
	public static function all(): array {
		$all = get_option( self::OPTION );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Saves the values before the change.
	 *
	 * @param array   $entry Merge.
	 * @param array[] $cells Cells.
	 */
	private static function save( array $entry, array $cells ): bool {
		self::clean_up();
		self::remember( $entry );
		foreach ( $cells as $index => $cell ) {
			$name          = self::SAVED . $entry['id'] . '_' . $index;
			$before        = $cell['before'];
			$cell['after'] = md5( $cell['after'] );
			add_option( $name, $cell, '', false );
			// Very long values can exceed the limit of the database.
			wp_cache_delete( $name, 'options' );
			if ( ( get_option( $name )['before'] ?? null ) !== $before ) {
				self::drop_empty( $cells );
				self::forget( $entry );
				return false;
			}
		}
		return true;
	}

	/**
	 * Stores one entry of the list.
	 *
	 * @param array $entry Merge.
	 */
	private static function remember( array $entry ): void {
		update_option( self::OPTION, array( $entry['id'] => $entry ) + self::all(), false );
	}

	/**
	 * Removes a merge and its saved values.
	 *
	 * @param array $entry Merge.
	 */
	private static function forget( array $entry ): void {
		for ( $index = 0; $index < $entry['cells']; $index++ ) {
			delete_option( self::SAVED . $entry['id'] . '_' . $index );
		}
		update_option( self::OPTION, array_diff_key( self::all(), array( $entry['id'] => 1 ) ), false );
	}

	/**
	 * Size of the values.
	 *
	 * @param array[] $cells Cells.
	 */
	private static function bytes( array $cells ): int {
		return array_sum( array_map( static fn( array $cell ): int => strlen( $cell['before'] ), $cells ) );
	}

	/**
	 * A closed browser window must not end a merge in the middle.
	 */
	private static function keep_running(): void {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
	}

	/**
	 * Only one merge at a time. The database releases the lock by itself if
	 * the request dies.
	 */
	private static function lock(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lock of the database.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) );
	}

	/**
	 * Releases the lock.
	 */
	private static function unlock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lock of the database.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/**
	 * Name of the lock, different for every website on the same server.
	 */
	private static function lock_name(): string {
		global $wpdb;
		return 'mlab_mf_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * "Page: About us – please change it by hand".
	 *
	 * @param array  $place  Place.
	 * @param string $reason Reason.
	 */
	private static function problem( array $place, string $reason ): string {
		$text = Usage_Index::describe( $place );
		return ( $text ? $text['label'] : $place['type'] . ' ' . $place['id'] ) . ' – ' . $reason;
	}

	/**
	 * Error for the REST answer.
	 *
	 * @param string $message Message for the user.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $message, int $status = 409 ): WP_Error {
		return new WP_Error( 'mlab_media_folder_merge', $message, array( 'status' => $status ) );
	}
}
