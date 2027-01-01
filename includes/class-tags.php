<?php
/**
 * Private media tags used by AI and Smart Views.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Registers private attachment tags used by automation and Smart Views.
 */
final class Tags {

	const NAME = 'mlab_media_tag';

	/**
	 * Register the non-public attachment taxonomy.
	 */
	public static function register(): void {
		register_taxonomy(
			self::NAME,
			'attachment',
			array(
				'public'            => false,
				'show_ui'           => false,
				'show_in_rest'      => false,
				'hierarchical'      => false,
				'query_var'         => false,
				'rewrite'           => false,
				'show_admin_column' => false,
				// Only the plugin's own functions change these terms; core screens and XML-RPC would skip the folder rules.
				'capabilities'      => array(
					'manage_terms' => 'do_not_allow',
					'edit_terms'   => 'do_not_allow',
					'delete_terms' => 'do_not_allow',
					'assign_terms' => 'do_not_allow',
				),
			)
		);
	}
}
