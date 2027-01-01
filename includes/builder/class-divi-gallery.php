<?php
/**
 * Divi module for the folder gallery.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder\Builder;

use MomentumLab\MediaFolder\Folder_Gallery;

defined( 'ABSPATH' ) || exit;

/**
 * Settings only; the output comes from Folder_Gallery.
 */
final class Divi_Gallery extends \ET_Builder_Module {

	/**
	 * Shortcode of the module.
	 *
	 * @var string
	 */
	public $slug = 'mlab_mf_divi_gallery';

	/**
	 * The visual builder shows the output of the server.
	 *
	 * @var string
	 */
	public $vb_support = 'partial';

	/**
	 * Name.
	 */
	public function init() {
		$this->name             = esc_html__( 'Folder gallery', 'mlab-media-folder' );
		$this->main_css_element = '%%order_class%%';
	}

	/**
	 * Whether the settings are needed; visitors only get the output.
	 */
	private function in_editor(): bool {
		return is_admin() || ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() );
	}

	/**
	 * Settings. Divi stores them in a file for all users, so only folders
	 * without a restriction are offered.
	 */
	public function get_fields() {
		$labels  = Folder_Gallery::labels();
		$default = Folder_Gallery::DEFAULTS;
		$fields  = array();
		foreach ( array(
			'folder'   => $this->in_editor() ? Folder_Gallery::folder_options( true ) : array(),
			'order'    => Folder_Gallery::orders(),
			'captions' => Folder_Gallery::captions(),
		) as $name => $options ) {
			$fields[ $name ] = array(
				'label'           => $labels[ $name ],
				'type'            => 'select',
				'option_category' => 'basic_option',
				'options'         => $options,
				'default'         => $default[ $name ],
				'toggle_slug'     => 'main_content',
			);
		}
		foreach ( array( 'columns', 'limit' ) as $name ) {
			$fields[ $name ] = array(
				'label'           => $labels[ $name ],
				'type'            => 'text',
				'option_category' => 'basic_option',
				'default'         => (string) $default[ $name ],
				'toggle_slug'     => 'main_content',
			);
		}
		foreach ( array( 'subfolders', 'lightbox', 'crop' ) as $name ) {
			$fields[ $name ] = array(
				'label'           => $labels[ $name ],
				'type'            => 'yes_no_button',
				'option_category' => 'basic_option',
				'options'         => array(
					'on'  => esc_html__( 'Yes', 'mlab-media-folder' ),
					'off' => esc_html__( 'No', 'mlab-media-folder' ),
				),
				'default'         => $default[ $name ] ? 'on' : 'off',
				'toggle_slug'     => 'main_content',
			);
		}
		return $fields;
	}

	/**
	 * Output.
	 *
	 * @param array       $attrs       Settings as stored.
	 * @param string|null $content     Unused.
	 * @param string      $render_slug Shortcode of the module.
	 */
	public function render( $attrs, $content = null, $render_slug = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$html = Folder_Gallery::render( array_filter( array_intersect_key( (array) $this->props, Folder_Gallery::DEFAULTS ), 'strlen' ) );
		return '' !== $html && method_exists( $this, '_render_module_wrapper' ) ? $this->_render_module_wrapper( $html, $render_slug ) : $html;
	}
}
