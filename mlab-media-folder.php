<?php
/**
 * Plugin Name:       MomentumLab Media Folder
 * Plugin URI:        https://momentumlab.ch/
 * Description:       A focused Media Library workspace with folders, Smart Views, Media Health, search, optimization and optional Pro automation.
 * Version:           3.7.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            MomentumLab
 * Author URI:        https://momentumlab.ch/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mlab-media-folder
 * Domain Path:       /languages
 * Update URI:        https://github.com/momentumlab-ch/mlab-media-folder
 *
 * @package MomentumLab\MediaFolder
 */

defined( 'ABSPATH' ) || exit;

define( 'MLAB_MEDIA_FOLDER_VERSION', '3.7.0' );
define( 'MLAB_MEDIA_FOLDER_FILE', __FILE__ );
define( 'MLAB_MEDIA_FOLDER_DIR', plugin_dir_path( __FILE__ ) );
define( 'MLAB_MEDIA_FOLDER_URL', plugin_dir_url( __FILE__ ) );

require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-features.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-secrets.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-automation-settings.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-optimization-settings.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-naming.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-tags.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-folder-permissions.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-access-guard.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-dynamic-views.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-migration.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-migration-job.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-ai.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-image-metadata.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-image-optimization.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-size-rebuild.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-large-files.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-alt-queue.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-file-replace.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-media-rights.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-favorites.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-bulk-details.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-reference-rewriter.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-merge.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-merge-controller.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-folder-upload.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-duplicate-upload.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-structure-import.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-zip-stream.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-folder-zip.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-folder-gallery.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-bulk-optimize.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-upload-naming.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-automation-queue.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-settings-page.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-taxonomy.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-folders.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-rest-controller.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-health.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-background-audit.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-content-audit.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-usage-parser.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-usage-index.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-usage-audit.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-safe-delete.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-query.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-admin.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-updater.php';
require_once MLAB_MEDIA_FOLDER_DIR . 'includes/class-plugin.php';

\MomentumLab\MediaFolder\Plugin::instance();

register_activation_hook( __FILE__, array( '\MomentumLab\MediaFolder\Plugin', 'activate' ) );

register_deactivation_hook( __FILE__, array( '\MomentumLab\MediaFolder\Plugin', 'deactivate' ) );
