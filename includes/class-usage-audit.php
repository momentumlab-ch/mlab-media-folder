<?php
/**
 * Keeps the usage index up to date.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the whole website once in the background and afterwards only what changed.
 */
final class Usage_Audit {

	const OPTION = 'mlab_media_folder_usage_audit';
	const HOOK   = 'mlab_media_folder_usage_audit_batch';

	/**
	 * Sources read together.
	 */
	const BATCH = 20;

	/**
	 * Seconds one background run may take.
	 */
	const SECONDS = 10;

	/**
	 * Order of the scan.
	 */
	const PHASES = array( 'post', 'term', 'user', 'site' );

	/**
	 * Folders shown by a folder gallery.
	 */
	const GALLERY_OPTION = 'mlab_mf_gallery_folders';

	/**
	 * Settings that are read again after a change.
	 */
	const SITE_OPTIONS = '/^(?:theme_mods_|widget_|options_|site_icon$|site_logo$|woocommerce_placeholder_image$)/';

	/**
	 * Settings that are only read again if they hold the address of an upload.
	 */
	const BUILDER_OPTIONS = '/^(?:et_|elementor_|woocommerce_|wpseo|rank-math)/';

	/**
	 * Changed sources of this request, per website of a network.
	 *
	 * @var array<int,array<string,array<int,int>>>
	 */
	private static $queue = array();

	/**
	 * Register lifecycle hooks.
	 */
	public function hooks(): void {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_action( 'init', array( $this, 'schedule_if_needed' ), 32 );
		add_action( 'shutdown', array( self::class, 'flush' ), 5 );

		add_action( 'save_post', array( $this, 'post_changed' ), 30, 2 );
		add_action( 'deleted_post', array( $this, 'post_deleted' ), 30 );
		foreach ( array( 'post', 'term', 'user' ) as $type ) {
			foreach ( array( 'added', 'updated', 'deleted' ) as $event ) {
				add_action(
					"{$event}_{$type}_meta",
					static function ( $meta_id, $object_id, $key, $value ) use ( $type ): void {
						unset( $meta_id );
						self::meta_changed( $type, (int) $object_id, (string) $key, $value );
					},
					30,
					4
				);
			}
		}
		add_action( 'deleted_user', static fn( $id ) => Usage_Index::forget( 'user', (int) $id ) );
		add_action( 'delete_term', array( $this, 'term_deleted' ), 30, 3 );
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $event ) {
			add_action( $event, array( $this, 'option_changed' ), 10, 3 );
		}
		add_action( 'set_object_terms', array( $this, 'files_moved' ), 30, 6 );
		add_filter( 'wpmu_drop_tables', array( $this, 'drop_table' ) );
	}

	/**
	 * A post was saved. It is read at the end of the request, because builders
	 * and the REST API write their fields after this event.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public function post_changed( $post_id, $post ): void {
		if ( $post instanceof \WP_Post && 'attachment' !== $post->post_type && ! in_array( $post->post_type, Usage_Index::ignored_post_types(), true ) ) {
			self::$queue[ get_current_blog_id() ]['post'][ (int) $post_id ] = (int) $post_id;
		}
	}

	/**
	 * A field changed. Counters and other plain values are ignored.
	 *
	 * @param string $type  'post', 'term' or 'user'.
	 * @param int    $id    Object ID.
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 */
	private static function meta_changed( string $type, int $id, string $key, $value ): void {
		if ( isset( self::$queue[ get_current_blog_id() ][ $type ][ $id ] ) || in_array( $key, Usage_Index::IGNORED_META, true ) || str_starts_with( $key, '_wp_' ) || str_starts_with( $key, '_mlab_' ) ) {
			return;
		}
		if ( ! isset( Usage_Index::META_PLACES[ $key ] ) && ! str_starts_with( $key, '_menu_item_' ) ) {
			// A field reference (ACF) can arrive after the value it belongs to.
			if ( is_scalar( $value ) && '' !== (string) $value && ! str_starts_with( (string) $value, 'field_' ) && ! preg_match( '/[\/{\[:,]/', (string) $value ) && ! str_starts_with( (string) get_metadata( $type, $id, '_' . $key, true ), 'field_' ) ) {
				return;
			}
		}
		if ( 'post' === $type ) {
			$post_type = (string) get_post_type( $id );
			if ( ( 'attachment' === $post_type && '_thumbnail_id' !== $key ) || in_array( $post_type, Usage_Index::ignored_post_types(), true ) ) {
				return;
			}
		}
		self::$queue[ get_current_blog_id() ][ $type ][ $id ] = $id;
	}

	/**
	 * A setting changed.
	 *
	 * @param string $name   Option name.
	 * @param mixed  ...$values Old and new value.
	 */
	public function option_changed( $name, ...$values ): void {
		if ( preg_match( self::SITE_OPTIONS, (string) $name ) || ( preg_match( self::BUILDER_OPTIONS, (string) $name ) && str_contains( Usage_Parser::text( $values ), Usage_Index::marker() ) ) ) {
			self::$queue[ get_current_blog_id() ]['site'][0] = 0;
		}
	}

	/**
	 * Reads everything that changed in this request.
	 */
	public static function flush(): void {
		$queue       = self::$queue;
		self::$queue = array();
		foreach ( $queue as $blog => $types ) {
			$switch = get_current_blog_id() !== $blog;
			if ( $switch ) {
				switch_to_blog( $blog );
			}
			foreach ( $types as $type => $ids ) {
				foreach ( array_chunk( $ids, self::BATCH ) as $part ) {
					Usage_Index::index( $type, $part );
				}
			}
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Content or a file is gone.
	 *
	 * @param int $post_id Post ID.
	 */
	public function post_deleted( $post_id ): void {
		unset( self::$queue[ get_current_blog_id() ]['post'][ (int) $post_id ] );
		Usage_Index::forget( 'post', (int) $post_id );
		Usage_Index::forget_object( 'file', (int) $post_id );
	}

	/**
	 * A term is gone. Folders can also be the target of a gallery.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public function term_deleted( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id, self::$queue[ get_current_blog_id() ]['term'][ (int) $term_id ] );
		Usage_Index::forget( 'term', (int) $term_id );
		if ( Taxonomy::NAME === $taxonomy && Usage_Index::ready() ) {
			Usage_Index::forget_object( 'folder', (int) $term_id );
			Usage_Index::refresh_galleries();
		}
	}

	/**
	 * Files of a gallery changed: tell cache plugins.
	 *
	 * @param int    $object_id  Attachment.
	 * @param array  $terms      Terms.
	 * @param int[]  $ids_after  New term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether terms were added.
	 * @param int[]  $ids_before Old term taxonomy IDs.
	 */
	public function files_moved( $object_id, $terms, $ids_after, $taxonomy, $append = false, $ids_before = array() ): void {
		static $queued = false;
		if ( $queued || Taxonomy::NAME !== $taxonomy || ! get_option( self::GALLERY_OPTION ) || array_map( 'intval', (array) $ids_after ) === array_map( 'intval', (array) $ids_before ) ) {
			return;
		}
		$queued = true;
		add_action(
			'shutdown',
			static function (): void {
				/**
				 * Files were moved on a website with folder galleries, for example to clear a page cache.
				 */
				do_action( 'mlab_media_folder_gallery_changed' );
			}
		);
	}

	/**
	 * Removes the table together with a website of a network.
	 *
	 * @param string[] $tables Tables to drop.
	 * @return string[]
	 */
	public function drop_table( $tables ) {
		$tables[] = Usage_Index::table();
		return $tables;
	}

	/**
	 * Starts a full scan. Results of an earlier scan stay valid meanwhile.
	 */
	public static function restart(): void {
		global $wpdb;
		$complete = self::status()['complete'] && Usage_Index::ready() && Usage_Index::exists();
		Usage_Index::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Approximate total for the progress.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type NOT IN ( 'attachment', 'revision' ) AND post_status <> 'auto-draft'" );
		update_option(
			self::OPTION,
			array(
				'phase'    => self::PHASES[0],
				'cursor'   => 0,
				'checked'  => 0,
				'total'    => $total,
				'running'  => true,
				'complete' => $complete,
				'updated'  => time(),
			),
			false
		);
		self::schedule();
	}

	/**
	 * Plans the next run.
	 */
	private static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Ensures a first scan, continues an interrupted one and repeats it every
	 * 30 days, because some tools change the database without telling WordPress.
	 */
	public function schedule_if_needed(): void {
		$state = self::status();
		if ( $state['running'] ) {
			self::schedule();
		} elseif ( ! $state['complete'] || $state['updated'] < time() - 30 * DAY_IN_SECONDS ) {
			self::restart();
		}
	}

	/**
	 * Continues the scan for a few seconds.
	 */
	public function run_batch(): void {
		$state = self::status();
		if ( ! $state['running'] ) {
			return;
		}
		if ( ! Usage_Index::ready() || ! Usage_Index::exists() ) {
			self::restart();
			return;
		}
		$end = microtime( true ) + self::SECONDS;
		do {
			$type = $state['phase'];
			$ids  = 'site' === $type ? array() : self::next_sources( $type, (int) $state['cursor'] );
			Usage_Index::index( $type, $ids );
			if ( 'post' === $type ) {
				$state['checked'] += count( $ids );
			}
			if ( count( $ids ) === self::BATCH ) {
				$state['cursor'] = max( $ids );
			} else {
				$next             = array_search( $type, self::PHASES, true ) + 1;
				$state['cursor']  = 0;
				$state['phase']   = self::PHASES[ $next ] ?? '';
				$state['running'] = '' !== $state['phase'];
			}
			$state['updated'] = time();
			update_option( self::OPTION, $state, false );
		} while ( $state['running'] && microtime( true ) < $end );

		if ( $state['running'] ) {
			self::schedule();
			return;
		}
		self::remove_orphans();
		$state['complete'] = true;
		update_option( self::OPTION, $state, false );
		Usage_Index::refresh_galleries();
	}

	/**
	 * Next sources after a cursor.
	 *
	 * @param string $type   'post', 'term' or 'user'.
	 * @param int    $cursor Last ID.
	 * @return int[]
	 */
	private static function next_sources( string $type, int $cursor ): array {
		global $wpdb;
		if ( 'post' === $type ) {
			$ignored = array_merge( Usage_Index::ignored_post_types(), array( 'attachment' ) );
			$marks   = implode( ',', array_fill( 0, count( $ignored ), '%s' ) );
			$sql     = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d AND p.post_status <> 'auto-draft'
				AND ( p.post_type NOT IN ({$marks}) OR ( p.post_type = 'attachment' AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_thumbnail_id' ) ) )
				ORDER BY p.ID ASC LIMIT %d";
			$values  = array_merge( array( $cursor ), $ignored, array( self::BATCH ) );
		} else {
			// Most terms and users have no files, so only candidates are read.
			$table  = _get_meta_table( $type );
			$sql    = "SELECT DISTINCT {$type}_id FROM {$table} WHERE {$type}_id > %d
				AND ( meta_key = 'thumbnail_id' OR meta_value LIKE %s OR meta_value LIKE %s )
				ORDER BY {$type}_id ASC LIMIT %d";
			$values = array( $cursor, $wpdb->esc_like( 'field_' ) . '%', '%' . $wpdb->esc_like( Usage_Index::marker() ) . '%', self::BATCH );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Keyset scan, only placeholders and table names are inserted.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $values ) ) );
	}

	/**
	 * Removes rows of content that was deleted without telling WordPress.
	 */
	private static function remove_orphans(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->query( $wpdb->prepare( "DELETE u FROM %i u LEFT JOIN {$wpdb->posts} p ON p.ID = u.source_id WHERE u.source_type = 'post' AND p.ID IS NULL", Usage_Index::table() ) );
	}

	/**
	 * Current normalized state. "complete" stays true once the website was read.
	 *
	 * @return array{phase:string,cursor:int,checked:int,total:int,running:bool,complete:bool,updated:int}
	 */
	public static function status(): array {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) && isset( $state['phase'] ) ? $state : array();

		return array_merge(
			array(
				'phase'    => '',
				'cursor'   => 0,
				'checked'  => 0,
				'total'    => 0,
				'running'  => false,
				'complete' => false,
				'updated'  => 0,
			),
			$state
		);
	}
}
