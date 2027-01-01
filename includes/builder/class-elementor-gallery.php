<?php
/**
 * Elementor widget for the folder gallery.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder\Builder;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use MomentumLab\MediaFolder\Features;
use MomentumLab\MediaFolder\Folder_Gallery;

defined( 'ABSPATH' ) || exit;

/**
 * Settings only; the output comes from Folder_Gallery.
 */
final class Elementor_Gallery extends Widget_Base {

	/**
	 * Name.
	 */
	public function get_name() {
		return 'mlab-folder-gallery';
	}

	/**
	 * Title.
	 */
	public function get_title() {
		return esc_html__( 'Folder gallery', 'mlab-media-folder' );
	}

	/**
	 * Icon.
	 */
	public function get_icon() {
		return 'eicon-gallery-grid';
	}

	/**
	 * Categories.
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Search words.
	 */
	public function get_keywords() {
		return array( 'gallery', 'folder', 'image', 'media' );
	}

	/**
	 * New galleries need Pro, existing ones keep working.
	 */
	public function show_in_panel() {
		return Features::available( 'folder_gallery' );
	}

	/**
	 * Styles of the WordPress gallery, also for the preview in the editor.
	 */
	public function get_style_depends() {
		return array_values( array_filter( array( 'wp-block-library', 'wp-block-gallery', 'wp-block-image' ), static fn( string $style ): bool => wp_style_is( $style, 'registered' ) ) );
	}

	/**
	 * The content changes with the folder, so Elementor must not cache it.
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Settings.
	 */
	protected function register_controls() {
		// Visitors only get the output, so the folder tree is not read for them.
		$editing = is_admin() || ( class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->preview->is_preview_mode() );
		$labels  = Folder_Gallery::labels();
		$default = Folder_Gallery::DEFAULTS;
		$this->start_controls_section( 'gallery', array( 'label' => esc_html__( 'Gallery', 'mlab-media-folder' ) ) );
		foreach ( array(
			'folder'   => $editing ? Folder_Gallery::folder_options() : array(),
			'order'    => Folder_Gallery::orders(),
			'captions' => Folder_Gallery::captions(),
		) as $name => $options ) {
			$this->add_control(
				$name,
				array(
					'label'       => $labels[ $name ],
					'type'        => Controls_Manager::SELECT,
					'options'     => $options,
					'default'     => $default[ $name ],
					'label_block' => 'folder' === $name,
				)
			);
		}
		foreach ( array(
			'columns' => 8,
			'limit'   => Folder_Gallery::MAX_IMAGES,
		) as $name => $max ) {
			$this->add_control(
				$name,
				array(
					'label'   => $labels[ $name ],
					'type'    => Controls_Manager::NUMBER,
					'min'     => 1,
					'max'     => $max,
					'default' => $default[ $name ],
				)
			);
		}
		foreach ( array( 'subfolders', 'lightbox', 'crop' ) as $name ) {
			$this->add_control(
				$name,
				array(
					'label'        => $labels[ $name ],
					'type'         => Controls_Manager::SWITCHER,
					'return_value' => 'yes',
					'default'      => $default[ $name ] ? 'yes' : '',
				)
			);
		}
		$this->end_controls_section();
	}

	/**
	 * Output.
	 */
	protected function render() {
		echo Folder_Gallery::render( array_intersect_key( $this->get_settings_for_display(), Folder_Gallery::DEFAULTS ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the renderer.
	}
}
