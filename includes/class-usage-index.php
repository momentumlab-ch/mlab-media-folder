<?php
/**
 * Index of the places where files are used.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Stores which file is used by which post, term, user or setting.
 *
 * One row per place. A source (for example one page) is always read and
 * written as a whole, so the index never depends on an earlier state.
 */
final class Usage_Index {

	const TABLE      = 'mlab_mf_usage';
	const DB_OPTION  = 'mlab_mf_usage_db';
	const DB_VERSION = '1';

	/**
	 * Up to how many posts the content is searched again before a delete.
	 */
	const LIVE_LIMIT = 2000;

	/**
	 * Post meta that holds one or more attachment IDs, with the name of the place.
	 */
	const META_PLACES = array(
		'_thumbnail_id'                   => 'featured',
		'thumbnail_id'                    => 'image',
		'_product_image_gallery'          => 'product_gallery',
		'_downloadable_files'             => 'download',
		'_elementor_data'                 => 'content',
		'_yoast_wpseo_opengraph-image-id' => 'social',
		'_yoast_wpseo_twitter-image-id'   => 'social',
		'rank_math_facebook_image_id'     => 'social',
		'rank_math_twitter_image_id'      => 'social',
	);

	/**
	 * Meta keys that never hold a usage of their own.
	 */
	const IGNORED_META = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_elementor_css', '_elementor_controls_usage', '_elementor_element_cache', '_elementor_page_assets', 'session_tokens' );

	/**
	 * Table name of this website.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates or updates the table.
	 */
	public static function install(): void {
		global $wpdb;
		if ( self::ready() && self::exists() ) {
			return;
		}
		delete_option( self::DB_OPTION );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			kind varchar(10) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			source_type varchar(20) NOT NULL,
			source_id bigint(20) unsigned NOT NULL,
			place varchar(80) NOT NULL,
			PRIMARY KEY  (kind,object_id,source_type,source_id,place),
			KEY source (source_type,source_id)
			) " . $wpdb->get_charset_collate() . ';'
		);
		if ( self::exists() ) {
			update_option( self::DB_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Whether the table is really there. Some tools copy a website without
	 * the tables of plugins; an empty answer would then look like "not used".
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checks that the table exists.
		return self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
	}

	/**
	 * Whether the table can be used.
	 *
	 * @return bool
	 */
	public static function ready(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Path of the uploads folder in URLs.
	 *
	 * @return string
	 */
	public static function upload_path(): string {
		$uploads = wp_get_upload_dir();
		return (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
	}

	/**
	 * Folder name that every address of an upload contains. In a network the
	 * path ends with the number of the website, which is no useful search term.
	 *
	 * @return string
	 */
	public static function marker(): string {
		return wp_basename( (string) preg_replace( '#/sites/\\d+/?$#', '', self::upload_path() ) );
	}

	/**
	 * Post types that never show files themselves.
	 *
	 * @return string[]
	 */
	public static function ignored_post_types(): array {
		/**
		 * Filters the post types the usage check skips.
		 *
		 * @param string[] $types Post type names.
		 */
		return array_map( 'strval', (array) apply_filters( 'mlab_media_folder_usage_ignored_post_types', array( 'revision', 'customize_changeset', 'oembed_cache', 'scheduled-action', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'acf-field', 'acf-field-group' ) ) );
	}

	/**
	 * Reads sources again and replaces their rows.
	 *
	 * @param string $type 'post', 'term', 'user' or 'site'.
	 * @param int[]  $ids  Source IDs (ignored for 'site').
	 */
	public static function index( string $type, array $ids = array() ): void {
		if ( ! self::ready() ) {
			return;
		}
		$ids     = 'site' === $type ? array( 0 ) : array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$found   = array_fill_keys( $ids, array() );
		$collect = array();
		foreach ( self::values( $type, $ids ) as $value ) {
			$collect[] = self::read( $value );
		}

		$files = self::existing( array_merge( array(), ...array_column( $collect, 'ids' ) ) );
		$paths = self::resolve( array_merge( array(), ...array_column( $collect, 'paths' ) ), $files );
		foreach ( $collect as $item ) {
			$objects = array_values( array_intersect( $item['ids'], $files ) );
			foreach ( $item['paths'] as $path ) {
				$objects = array_merge( $objects, $paths[ $path ] ?? array() );
			}
			foreach ( array_unique( array_merge( $objects, $item['children'] ) ) as $object ) {
				$found[ $item['source'] ][ "file|{$object}|{$item['place']}" ] = true;
			}
			foreach ( $item['folders'] as $folder ) {
				$found[ $item['source'] ][ "folder|{$folder}|{$item['place']}" ] = true;
			}
		}

		foreach ( $found as $source => $rows ) {
			/**
			 * Adds files a source uses in a way this plugin does not know.
			 *
			 * @param int[]  $ids    Attachment IDs, empty by default.
			 * @param string $type   'post', 'term', 'user' or 'site'.
			 * @param int    $source Source ID.
			 */
			foreach ( (array) apply_filters( 'mlab_media_folder_usage_ids', array(), $type, (int) $source ) as $extra ) {
				if ( absint( $extra ) ) {
					$rows[ 'file|' . absint( $extra ) . '|other' ] = true;
				}
			}
			self::store( $type, (int) $source, array_map( 'strval', array_keys( $rows ) ) );
		}
	}

	/**
	 * References of one stored value.
	 *
	 * @param array{source:int, place:string, value:mixed, plain:bool} $value Stored value.
	 * @return array{source:int, place:string, ids:int[], paths:string[], folders:int[], children:int[]}
	 */
	private static function read( array $value ): array {
		$text = Usage_Parser::normalize( Usage_Parser::text( $value['value'] ) );
		$ids  = Usage_Parser::ids( $text );
		if ( $value['plain'] ) {
			// The field is known to hold IDs: "12", "12,13" or ["12","13"].
			preg_match_all( '/(?<![\w.-])\d+(?![\w.-])/', $text, $numbers );
			$ids = array_merge( $ids, array_map( 'intval', $numbers[0] ) );
		}
		$children = array();
		if ( 'content' === $value['place'] && preg_match( '/\[gallery(?![^\]]*\bids=)[^\]]*\]/', $text ) ) {
			// A gallery without IDs shows everything that was uploaded to the page.
			$children = get_children(
				array(
					'post_parent' => $value['source'],
					'post_type'   => 'attachment',
					'fields'      => 'ids',
				)
			);
		}
		return array(
			'source'   => $value['source'],
			'place'    => $value['place'],
			'ids'      => array_values( array_unique( array_filter( $ids ) ) ),
			'paths'    => Usage_Parser::paths( $text, self::upload_path() ),
			'folders'  => Folder_Gallery::folders_in( $text ),
			'children' => array_map( 'intval', $children ),
		);
	}

	/**
	 * Stored values of sources that can hold references.
	 *
	 * @param string $type Source type.
	 * @param int[]  $ids  Source IDs.
	 * @return \Generator<array{source:int, place:string, value:mixed, plain:bool}>
	 */
	private static function values( string $type, array $ids ): \Generator {
		global $wpdb;
		if ( 'site' === $type ) {
			yield from self::options();
			return;
		}
		if ( ! $ids ) {
			return;
		}
		$marks       = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$attachments = array();
		if ( 'post' === $type ) {
			$ignored = self::ignored_post_types();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded read by primary key, keeps large content out of the cache.
			$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID IN ({$marks})", $ids ) );
			$ids   = array();
			foreach ( (array) $posts as $post ) {
				if ( 'auto-draft' === $post->post_status || in_array( $post->post_type, $ignored, true ) ) {
					continue;
				}
				$ids[] = (int) $post->ID;
				if ( 'attachment' === $post->post_type ) {
					$attachments[] = (int) $post->ID;
					continue;
				}
				yield self::value( (int) $post->ID, 'content', $post->post_content, false, 'post_content' );
				if ( '' !== $post->post_excerpt ) {
					yield self::value( (int) $post->ID, 'content', $post->post_excerpt, false, 'post_excerpt' );
				}
			}
			if ( ! $ids ) {
				return;
			}
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		}

		$table   = _get_meta_table( $type );
		$row_id  = 'user' === $type ? 'umeta_id' : 'meta_id';
		$ignored = implode( ',', array_fill( 0, count( self::IGNORED_META ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded read by indexed ID.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$type}_id AS source, {$row_id} AS row_id, meta_key AS name, meta_value AS value FROM {$table} WHERE {$type}_id IN ({$marks}) AND meta_key NOT IN ({$ignored})", array_merge( $ids, self::IGNORED_META ) ) );
		yield from self::fields( $rows, $attachments );
	}

	/**
	 * Values of meta rows or options that can hold references.
	 *
	 * @param object[] $rows        Rows with source, name and value.
	 * @param int[]    $attachments Sources that are files themselves: only their cover image counts.
	 * @return \Generator<array{source:int, place:string, value:mixed, plain:bool}>
	 */
	private static function fields( array $rows, array $attachments = array() ): \Generator {
		$media = array();
		foreach ( $rows as $row ) {
			// Custom fields (ACF) store the field key next to the value: _photo = field_….
			if ( '_' === ( $row->name[0] ?? '' ) && str_starts_with( (string) $row->value, 'field_' ) && Usage_Parser::is_media_field( (string) $row->value ) ) {
				$media[ $row->source . '|' . substr( $row->name, 1 ) ] = true;
			}
		}
		foreach ( $rows as $row ) {
			if ( in_array( $row->name, self::IGNORED_META, true ) || ( '_thumbnail_id' !== $row->name && in_array( (int) $row->source, $attachments, true ) ) ) {
				continue;
			}
			$place = self::META_PLACES[ $row->name ] ?? '';
			$plain = ( '' !== $place && ! in_array( $row->name, array( '_elementor_data', '_downloadable_files' ), true ) ) || isset( $media[ $row->source . '|' . $row->name ] );
			if ( ! $plain && is_numeric( $row->value ) ) {
				continue;
			}
			yield self::value( (int) $row->source, '' !== $place ? $place : 'field', $row->value, $plain, $row->name, (int) ( $row->row_id ?? 0 ) );
		}
		foreach ( $rows as $row ) {
			if ( '_menu_item_object' === $row->name && 'attachment' === $row->value ) {
				foreach ( $rows as $target ) {
					if ( $target->source === $row->source && '_menu_item_object_id' === $target->name ) {
						yield self::value( (int) $row->source, 'content', $target->value, true, $target->name, (int) ( $target->row_id ?? 0 ) );
					}
				}
			}
		}
	}

	/**
	 * One value for the parser.
	 *
	 * @param int    $source Source ID.
	 * @param string $place  Place.
	 * @param mixed  $value  Stored value.
	 * @param bool   $plain  Whether the value holds nothing but IDs.
	 * @param string $name   Column, meta key or option.
	 * @param int    $row    Meta row, 0 for columns and options.
	 * @return array{source:int, place:string, value:mixed, plain:bool, name:string, row:int}
	 */
	private static function value( int $source, string $place, $value, bool $plain = false, string $name = '', int $row = 0 ): array {
		return array(
			'name'   => $name,
			'row'    => $row,
			'source' => $source,
			'place'  => $place,
			'value'  => $value,
			'plain'  => $plain,
		);
	}

	/**
	 * Settings that can hold references: logo, icon, theme, widgets and every
	 * option with a link to the uploads folder.
	 *
	 * @return \Generator<array{source:int, place:string, value:mixed, plain:bool}>
	 */
	private static function options(): \Generator {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One read of the settings, transients excluded.
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT 0 AS source, option_name AS name, option_value AS value FROM {$wpdb->options}
				WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ( 'cron', 'rewrite_rules', 'upload_path', 'upload_url_path' )
				AND ( option_name IN ( 'site_icon', 'site_logo', 'woocommerce_placeholder_image' )
					OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_value LIKE %s )",
				$wpdb->esc_like( '_transient_' ) . '%',
				$wpdb->esc_like( '_site_transient_' ) . '%',
				$wpdb->esc_like( 'mlab_' ) . '%',
				$wpdb->esc_like( 'theme_mods_' ) . '%',
				$wpdb->esc_like( 'widget_' ) . '%',
				$wpdb->esc_like( 'options_' ) . '%',
				$wpdb->esc_like( '_options_' ) . '%',
				'%' . $wpdb->esc_like( self::marker() ) . '%'
			)
		);
		$ids   = array( 'site_icon', 'site_logo', 'woocommerce_placeholder_image' );
		$names = array_column( $rows, null, 'name' );
		foreach ( $rows as $row ) {
			if ( in_array( $row->name, $ids, true ) ) {
				yield self::value( 0, $row->name, $row->value, true, $row->name );
				continue;
			}
			foreach ( self::fields( array_values( array_filter( array( $row, $names[ '_' . $row->name ] ?? null ) ) ) ) as $value ) {
				if ( $value['value'] === $row->value ) {
					$value['place'] = mb_substr( $row->name, 0, 80 );
					yield $value;
				}
			}
		}
	}

	/**
	 * The stored values behind the index, for changing them.
	 *
	 * @param string $type Source type.
	 * @param int[]  $ids  Source IDs.
	 * @return array<int,array{source:int, place:string, value:mixed, plain:bool, name:string, row:int}>
	 */
	public static function stored( string $type, array $ids ): array {
		return iterator_to_array( self::values( $type, $ids ), false );
	}

	/**
	 * Keeps the IDs that belong to files.
	 *
	 * @param int[] $ids Candidate IDs.
	 * @return int[]
	 */
	private static function existing( array $ids ): array {
		global $wpdb;
		$files = array();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), 1000 ) as $part ) {
			$marks = implode( ',', array_fill( 0, count( $part ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Lookup by primary key.
			$files = array_merge( $files, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ({$marks})", $part ) ) ) );
		}
		return $files;
	}

	/**
	 * Attachments behind paths of the uploads folder.
	 *
	 * @param string[] $paths Relative paths.
	 * @param int[]    $known Attachments the same content names by ID. Most
	 *                        addresses belong to them and need no search.
	 * @return array<string,int[]>
	 */
	public static function resolve( array $paths, array $known = array() ): array {
		global $wpdb;
		$paths  = array_values( array_unique( $paths ) );
		$result = array();
		if ( $paths && $known ) {
			$names = array();
			foreach ( array_chunk( array_values( array_unique( $known ) ), 1000 ) as $part ) {
				$marks = implode( ',', array_fill( 0, count( $part ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Lookup by indexed ID.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value AS file FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id IN ({$marks})", $part ) ) as $row ) {
					$names[ $row->file ][] = (int) $row->post_id;
				}
			}
			foreach ( $paths as $path ) {
				foreach ( Usage_Parser::main_files( $path ) as $file ) {
					$result[ $path ] = array_merge( $result[ $path ] ?? array(), $names[ $file ] ?? array() );
				}
			}
			$result = array_filter( $result );
		}
		$wanted = array();
		foreach ( array_diff( $paths, array_map( 'strval', array_keys( $result ) ) ) as $path ) {
			foreach ( Usage_Parser::main_files( $path ) as $file ) {
				$wanted[ $file ][] = $path;
			}
		}
		foreach ( array_chunk( array_map( 'strval', array_keys( $wanted ) ), 5000 ) as $part ) {
			$marks = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One lookup for many paths; the binary comparison is much faster.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value AS file FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND CAST( meta_value AS BINARY ) IN ({$marks})", $part ) );
			foreach ( (array) $rows as $row ) {
				foreach ( $wanted[ $row->file ] ?? array() as $path ) {
					$result[ $path ][] = (int) $row->post_id;
				}
			}
		}

		// Pages can still show the version from before an image was edited.
		$open = array_slice( array_diff( $paths, array_map( 'strval', array_keys( $result ) ) ), 0, 20 );
		foreach ( $open as $path ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only edited images have this entry.
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_backup_sizes' AND meta_value LIKE %s LIMIT 5", '%' . $wpdb->esc_like( '"' . wp_basename( $path ) . '"' ) . '%' ) );
			foreach ( $rows as $id ) {
				if ( dirname( (string) get_post_meta( (int) $id, '_wp_attached_file', true ) ) === dirname( $path ) ) {
					$result[ $path ][] = (int) $id;
				}
			}
		}
		return $result;
	}

	/**
	 * Replaces the rows of one source if they changed.
	 *
	 * @param string   $type   Source type.
	 * @param int      $source Source ID.
	 * @param string[] $rows   Rows as "kind|object|place".
	 */
	private static function store( string $type, int $source, array $rows ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own table.
		$before = $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT( kind, '|', object_id, '|', place ) FROM %i WHERE source_type = %s AND source_id = %d", self::table(), $type, $source ) );
		if ( ! array_diff( $before, $rows ) && ! array_diff( $rows, $before ) ) {
			return;
		}
		foreach ( array_diff( $before, $rows ) as $row ) {
			list( $kind, $object, $place ) = explode( '|', $row, 3 );
			$wpdb->delete(
				self::table(),
				array(
					'kind'        => $kind,
					'object_id'   => $object,
					'source_type' => $type,
					'source_id'   => $source,
					'place'       => $place,
				)
			);
		}
		foreach ( array_chunk( array_diff( $rows, $before ), 200 ) as $part ) {
			$values = array( self::table() );
			foreach ( $part as $row ) {
				list( $kind, $object, $place ) = explode( '|', $row, 3 );
				array_push( $values, $kind, $object, $type, $source, $place );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i ( kind, object_id, source_type, source_id, place ) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%s,%d,%s,%d,%s)' ) ), $values ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		if ( str_contains( implode( "\n", array_merge( $before, $rows ) ), 'folder|' ) ) {
			self::refresh_galleries();
		}
	}

	/**
	 * Removes a deleted source or file.
	 *
	 * @param string $type Source type.
	 * @param int    $id   Source ID.
	 */
	public static function forget( string $type, int $id ): void {
		if ( self::ready() ) {
			self::store( $type, $id, array() );
		}
	}

	/**
	 * Removes all rows of a deleted file or folder.
	 *
	 * @param string $kind 'file' or 'folder'.
	 * @param int    $id   Attachment or folder ID.
	 */
	public static function forget_object( string $kind, int $id ): void {
		global $wpdb;
		if ( self::ready() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
			$wpdb->delete(
				self::table(),
				array(
					'kind'      => $kind,
					'object_id' => $id,
				)
			);
		}
	}

	/**
	 * Remembers the folders shown by galleries, because every file move asks for them.
	 */
	public static function refresh_galleries(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		update_option( Usage_Audit::GALLERY_OPTION, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM %i WHERE kind = 'folder'", self::table() ) ) ), true );
	}

	/**
	 * Places where files are used.
	 *
	 * @param int[] $ids   Attachment IDs.
	 * @param int   $limit Places per file, 0 = all.
	 * @return array<int, array{total:int, places:array<int,array{type:string,id:int,place:string}>}>
	 */
	public static function places( array $ids, int $limit = 0 ): array {
		global $wpdb;
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$result = array_fill_keys(
			$ids,
			array(
				'total'  => 0,
				'places' => array(),
			)
		);
		if ( ! $ids || ! self::ready() ) {
			return $result;
		}

		$add = static function ( int $id, $row, string $place ) use ( &$result, $limit ): void {
			++$result[ $id ]['total'];
			if ( ! $limit || count( $result[ $id ]['places'] ) < $limit ) {
				$result[ $id ]['places'][] = array(
					'type'  => $row->source_type,
					'id'    => (int) $row->source_id,
					'place' => $place,
				);
			}
		};

		foreach ( array_chunk( $ids, 500 ) as $part ) {
			$marks = implode( ',', array_fill( 0, count( $part ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Own table, primary key.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, source_type, source_id, MIN( place ) AS place FROM %i WHERE kind = 'file' AND object_id IN ({$marks}) GROUP BY object_id, source_type, source_id, IF( source_type = 'site', place, '' )", array_merge( array( self::table() ), $part ) ) );
			foreach ( (array) $rows as $row ) {
				$add( (int) $row->object_id, $row, $row->place );
			}
		}

		if ( get_option( Usage_Audit::GALLERY_OPTION ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table, few rows.
			$galleries = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_id, source_type, source_id FROM %i WHERE kind = 'folder'", self::table() ) );
			foreach ( $ids as $id ) {
				$folders = Folders::all_of_attachment( $id );
				foreach ( $folders as $folder ) {
					$folders = array_merge( $folders, get_ancestors( $folder, Taxonomy::NAME, 'taxonomy' ) );
				}
				foreach ( $galleries as $row ) {
					if ( in_array( (int) $row->object_id, $folders, true ) ) {
						$add( $id, $row, 'folder_gallery' );
					}
				}
			}
		}
		return $result;
	}

	/**
	 * Looks at the website itself for a few files, so the answer before a
	 * delete does not depend on the background scan.
	 *
	 * @param int[] $ids  Attachment IDs.
	 * @param bool  $full Search all content, even if it takes seconds.
	 */
	public static function check_now( array $ids, bool $full = false ): void {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		if ( ! self::exists() ) {
			Usage_Audit::restart();
			return;
		}
		self::index( 'site' );

		// Places that are already known may have changed.
		$known = array();
		foreach ( self::places( $ids, 20 ) as $file ) {
			foreach ( $file['places'] as $place ) {
				if ( 'site' !== $place['type'] && count( $known[ $place['type'] ] ?? array() ) < 100 ) {
					$known[ $place['type'] ][ $place['id'] ] = $place['id'];
				}
			}
		}
		foreach ( $known as $type => $sources ) {
			self::index( $type, $sources );
		}

		// Searching all content takes seconds on large websites; there the index has to do.
		if ( ! $ids || count( $ids ) > 20 || ( ! $full && Usage_Audit::status()['total'] > self::LIVE_LIMIT ) ) {
			return;
		}
		$content = array();
		$meta    = array();
		foreach ( $ids as $id ) {
			$name = wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
			$name = (string) preg_replace( '/(?:-e\d{10,})?(?:-scaled|-rotated)?\.[^.]+$/', '', $name );
			if ( '' !== $name ) {
				$like      = '%' . $wpdb->esc_like( '/' . $name ) . '%';
				$content[] = $wpdb->prepare( 'CAST( p.post_content AS BINARY ) LIKE %s', $like );
				$meta[]    = $wpdb->prepare( 'CAST( m.meta_value AS BINARY ) LIKE %s', $like );
			}
			$content[] = $wpdb->prepare( 'CAST( p.post_content AS BINARY ) LIKE %s', '%' . $wpdb->esc_like( 'wp-image-' . $id ) . '%' );
			$meta[]    = $wpdb->prepare( "( m.meta_key = '_thumbnail_id' AND m.meta_value = %s )", (string) $id );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Conditions are prepared above.
		$posts = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type NOT IN ( 'revision', 'attachment' ) AND ( " . implode( ' OR ', $content ) . ' ) LIMIT 200' );
		$posts = array_merge( $posts, $wpdb->get_col( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type <> 'revision' AND m.meta_key NOT IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) AND ( " . implode( ' OR ', $meta ) . ' ) LIMIT 200' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array_chunk( $posts, 50 ) as $part ) {
			self::index( 'post', $part );
		}
	}

	/**
	 * Readable name and link of a place. Names of content the user may not
	 * open stay hidden.
	 *
	 * @param array{type:string,id:int,place:string} $place Place.
	 * @return array{label:string, url:string}|null Null if the source is gone.
	 */
	public static function describe( array $place ): ?array {
		if ( 'site' === $place['type'] ) {
			return self::describe_option( $place['place'] );
		}
		if ( 'term' === $place['type'] ) {
			$term = get_term( $place['id'] );
			if ( ! $term instanceof \WP_Term ) {
				return null;
			}
			$taxonomy = get_taxonomy( $term->taxonomy );
			return array(
				'label' => ( $taxonomy ? $taxonomy->labels->singular_name . ': ' : '' ) . $term->name,
				'url'   => (string) get_edit_term_link( $term ),
			);
		}
		if ( 'user' === $place['type'] ) {
			$user = get_userdata( $place['id'] );
			if ( ! $user ) {
				return null;
			}
			$allowed = current_user_can( 'edit_user', $user->ID );
			return array(
				/* translators: %s: user name. */
				'label' => $allowed ? sprintf( __( 'Profile of %s', 'mlab-media-folder' ), $user->display_name ) : __( 'A user profile', 'mlab-media-folder' ),
				'url'   => $allowed ? (string) get_edit_user_link( $user->ID ) : '',
			);
		}

		$post = get_post( $place['id'] );
		if ( ! $post ) {
			return null;
		}
		$type = get_post_type_object( $post->post_type );
		$name = $type ? $type->labels->singular_name : $post->post_type;
		if ( ! current_user_can( 'edit_post', $post->ID ) && ( 'publish' !== $post->post_status || '' !== $post->post_password || ! is_post_type_viewable( $post->post_type ) ) ) {
			return array(
				/* translators: %s: content type, for example page. */
				'label' => sprintf( __( '%s you have no access to', 'mlab-media-folder' ), $name ),
				'url'   => '',
			);
		}
		$title = get_the_title( $post );
		$notes = array();
		$names = array(
			'featured'        => __( 'featured image', 'mlab-media-folder' ),
			'product_gallery' => __( 'product gallery', 'mlab-media-folder' ),
			'download'        => __( 'download', 'mlab-media-folder' ),
			'social'          => __( 'image for social media', 'mlab-media-folder' ),
			'folder_gallery'  => __( 'folder gallery', 'mlab-media-folder' ),
		);
		if ( isset( $names[ $place['place'] ] ) ) {
			$notes[] = $names[ $place['place'] ];
		}
		if ( 'trash' === $post->post_status ) {
			$notes[] = __( 'in the trash', 'mlab-media-folder' );
		}
		return array(
			'label' => $name . ': ' . ( '' === $title ? __( '(no title)', 'mlab-media-folder' ) : html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ) . ( $notes ? ' (' . implode( ', ', $notes ) . ')' : '' ),
			'url'   => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Readable name of a setting.
	 *
	 * @param string $name Option name.
	 * @return array{label:string, url:string}
	 */
	private static function describe_option( string $name ): array {
		$url = '';
		if ( ! current_user_can( 'manage_options' ) ) {
			return array(
				'label' => __( 'Website settings', 'mlab-media-folder' ),
				'url'   => '',
			);
		}
		if ( 'site_icon' === $name ) {
			$label = __( 'Website icon', 'mlab-media-folder' );
			$url   = admin_url( 'options-general.php' );
		} elseif ( 'site_logo' === $name ) {
			$label = __( 'Website logo', 'mlab-media-folder' );
		} elseif ( str_starts_with( $name, 'widget_' ) ) {
			$label = __( 'Widget', 'mlab-media-folder' );
			$url   = admin_url( 'widgets.php' );
		} elseif ( str_starts_with( $name, 'theme_mods_' ) ) {
			$theme = wp_get_theme( substr( $name, 11 ) );
			/* translators: %s: theme name. */
			$label = sprintf( __( 'Theme settings: %s', 'mlab-media-folder' ), $theme->exists() ? $theme->get( 'Name' ) : substr( $name, 11 ) );
		} else {
			/* translators: %s: technical name of the setting. */
			$label = sprintf( __( 'Setting: %s', 'mlab-media-folder' ), $name );
		}
		return array(
			'label' => $label,
			'url'   => $url,
		);
	}
}
