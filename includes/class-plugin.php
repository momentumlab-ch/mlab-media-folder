<?php
/**
 * Bootstrap: wires the components together and runs version upgrades.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Plugin {

	/**
	 * Option that stores the installed plugin version (for upgrade routines).
	 */
	const VERSION_OPTION = 'mlab_media_folder_version';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ), 0 );
		add_action( 'init', array( Taxonomy::class, 'register' ) );
		add_action( 'init', array( Tags::class, 'register' ) );
		add_action( 'init', array( $this, 'maybe_upgrade' ), 20 );
		add_action( 'rest_api_init', array( new Rest_Controller(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Alt_Queue(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Media_Rights(), 'register_routes' ) );

		( new Health() )->hooks();
		( new Background_Audit() )->hooks();
		( new Content_Audit() )->hooks();
		( new Usage_Audit() )->hooks();
		( new Safe_Delete() )->hooks();
		( new Migration_Job() )->hooks();
		( new Query() )->hooks();
		( new Access_Guard() )->hooks();
		( new Updater() )->hooks();
		( new Image_Optimization() )->hooks();
		( new Bulk_Optimize() )->hooks();
		( new Size_Rebuild() )->hooks();
		( new Large_Files() )->hooks();
		( new File_Replace() )->hooks();
		( new Duplicate_Upload() )->hooks();
		add_action( 'rest_api_init', array( new Favorites(), 'register_routes' ) );
		add_action( 'rest_api_init', array( new Bulk_Details(), 'register_routes' ) );
		( new Folder_Upload() )->hooks();
		add_action( 'rest_api_init', array( new Merge_Controller(), 'register_routes' ) );
		add_action( 'delete_attachment', array( Merge::class, 'clean_up' ) );
		( new Folder_Zip() )->hooks();
		( new Folder_Gallery() )->hooks();
		( new Upload_Naming() )->hooks();
		( new Automation_Queue() )->hooks();

		if ( is_admin() ) {
			( new Admin() )->hooks();
			( new Settings_Page() )->hooks();
		}
	}

	/**
	 * Loads the bundled translations (.l10n.php files, WordPress 6.5+).
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'mlab-media-folder', false, dirname( plugin_basename( MLAB_MEDIA_FOLDER_FILE ) ) . '/languages' );
	}

	/**
	 * Activation: registers the taxonomy and stores the version.
	 */
	public static function activate() {
		Taxonomy::register();
		Tags::register();
		update_option( self::VERSION_OPTION, MLAB_MEDIA_FOLDER_VERSION, false );
		if ( ! wp_next_scheduled( Background_Audit::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Background_Audit::HOOK );
		}
		if ( ! wp_next_scheduled( Content_Audit::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Content_Audit::HOOK );
		}
		Usage_Audit::restart();
	}

	/**
	 * Deactivation: remove pending one-shot audits. They are scheduled again on activation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Background_Audit::HOOK );
		wp_clear_scheduled_hook( Content_Audit::HOOK );
		wp_clear_scheduled_hook( Usage_Audit::HOOK );
		wp_clear_scheduled_hook( Migration_Job::HOOK );
		wp_clear_scheduled_hook( Automation_Queue::HOOK );
		wp_clear_scheduled_hook( Automation_Queue::BULK_HOOK );
		wp_clear_scheduled_hook( Bulk_Optimize::HOOK );
	}

	/**
	 * Runs upgrade routines when the stored version differs from the code version.
	 */
	public function maybe_upgrade() {
		$installed = get_option( self::VERSION_OPTION, '0' );
		if ( version_compare( $installed, MLAB_MEDIA_FOLDER_VERSION, '>=' ) ) {
			return;
		}

		update_option( self::VERSION_OPTION, MLAB_MEDIA_FOLDER_VERSION, false );
		Background_Audit::restart_scan();
		Content_Audit::restart_scan();
		Usage_Audit::restart();
	}

	/**
	 * Capability needed to change plugin-wide settings and automation.
	 *
	 * @return string
	 */
	public static function settings_capability() {
		/**
		 * Filters the capability required to change Media Folder settings.
		 *
		 * @param string $capability Default 'manage_options'.
		 */
		return (string) apply_filters( 'mlab_media_folder_settings_capability', 'manage_options' );
	}

	/**
	 * Capability needed to see folders and to move files.
	 *
	 * @return string
	 */
	public static function use_capability() {
		/**
		 * Filters the capability required to use media folders.
		 *
		 * @param string $capability Default 'upload_files'.
		 */
		return (string) apply_filters( 'mlab_media_folder_use_capability', 'upload_files' );
	}

	/**
	 * Capability needed to manually restart full Media Health audits.
	 *
	 * @return string
	 */
	public static function audit_capability() {
		/**
		 * Filters the capability required to run a full media audit.
		 *
		 * @param string $capability Default 'manage_options'.
		 */
		return (string) apply_filters( 'mlab_media_folder_audit_capability', 'manage_options' );
	}

	/**
	 * Capability needed to create, rename, move and delete folders.
	 *
	 * @return string
	 */
	public static function manage_capability() {
		/**
		 * Filters the capability required to create, rename and delete folders.
		 *
		 * @param string $capability Default 'upload_files'.
		 */
		return (string) apply_filters( 'mlab_media_folder_manage_capability', 'upload_files' );
	}

	/**
	 * Capability needed to rename, move and delete folders of other users.
	 *
	 * @return string
	 */
	public static function manage_others_capability() {
		/**
		 * Filters the capability required to change folders created by others.
		 *
		 * @param string $capability Default 'edit_others_posts'.
		 */
		return (string) apply_filters( 'mlab_media_folder_manage_others_capability', 'edit_others_posts' );
	}
}
