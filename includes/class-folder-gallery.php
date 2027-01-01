<?php
/**
 * Gallery that always shows the current images of a folder.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * One renderer for the block, the shortcode, Elementor and Divi. The output is
 * the gallery of WordPress itself, so the design of the theme applies.
 */
final class Folder_Gallery {

	const SHORTCODE     = 'mlab_folder_gallery';
	const BLOCK         = 'mlab-media-folder/gallery';
	const SECRET_OPTION = 'mlab_mf_gallery_secret';
	const MAX_IMAGES    = 200;

	/**
	 * Defaults of every setting.
	 */
	const DEFAULTS = array(
		'folder'     => '',
		'subfolders' => false,
		'columns'    => 3,
		'limit'      => 24,
		'order'      => 'newest',
		'captions'   => 'none',
		'lightbox'   => true,
		'crop'       => true,
		'size'       => 'large',
	);

	/**
	 * Registers hooks. Existing galleries keep working without Pro; only
	 * adding new ones needs it.
	 */
	public function hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
		add_action(
			'elementor/widgets/register',
			static function ( $widgets ): void {
				require_once MLAB_MEDIA_FOLDER_DIR . 'includes/builder/class-elementor-gallery.php';
				$widgets->register( new Builder\Elementor_Gallery() );
			}
		);
		add_action(
			'et_builder_ready',
			static function (): void {
				if ( class_exists( 'ET_Builder_Module' ) ) {
					require_once MLAB_MEDIA_FOLDER_DIR . 'includes/builder/class-divi-gallery.php';
					new Builder\Divi_Gallery();
				}
			}
		);
	}

	/**
	 * Folders shown by galleries in a text (block, shortcode, Divi or Elementor data).
	 *
	 * @param string $text Post content or builder data.
	 * @return int[]
	 */
	public static function folders_in( string $text ): array {
		if ( ! preg_match( '/mlab_folder_gallery|mlab-media-folder\/gallery|mlab_mf_divi_gallery|mlab-folder-gallery/', str_replace( '\\/', '/', $text ) ) ) {
			return array();
		}
		preg_match_all( '/\bfolder["\']?\s*[:=]\s*["\']?(\d+)/', $text, $found );
		return array_values( array_unique( array_map( 'intval', $found[1] ) ) );
	}

	/**
	 * Registers shortcode and block.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'render' ) );

		$attributes = array();
		foreach ( self::DEFAULTS as $name => $value ) {
			$attributes[ $name ] = array(
				'type'    => is_bool( $value ) ? 'boolean' : ( is_int( $value ) ? 'integer' : 'string' ),
				'default' => $value,
			);
		}
		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 3,
				'title'           => __( 'Folder gallery', 'mlab-media-folder' ),
				'category'        => 'media',
				'attributes'      => $attributes,
				'supports'        => array(
					'align'    => array( 'wide', 'full' ),
					'html'     => false,
					'inserter' => Features::available( 'folder_gallery' ),
				),
				'render_callback' => static function ( $values ): string {
					$html = self::render( $values );
					return '' === $html ? '' : sprintf( '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), $html );
				},
			)
		);
	}

	/**
	 * Script of the block.
	 */
	public function editor_assets(): void {
		wp_enqueue_script(
			'mlab-media-folder-gallery',
			MLAB_MEDIA_FOLDER_URL . 'assets/js/gallery-block.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-server-side-render' ),
			MLAB_MEDIA_FOLDER_VERSION,
			true
		);
		wp_localize_script(
			'mlab-media-folder-gallery',
			'mlabMediaFolderGallery',
			array(
				'name'     => self::BLOCK,
				'title'    => __( 'Folder gallery', 'mlab-media-folder' ),
				'max'      => self::MAX_IMAGES,
				'folders'  => self::choices( self::folder_options() ),
				'orders'   => self::choices( self::orders() ),
				'captions' => self::choices( self::captions() ),
				'labels'   => self::labels() + array(
					'choose'   => __( 'Choose the folder whose images should be shown. New images appear automatically.', 'mlab-media-folder' ),
					'settings' => __( 'Gallery', 'mlab-media-folder' ),
				),
			)
		);
	}

	/**
	 * Options as a list, so the order survives in JavaScript.
	 *
	 * @param array<string,string> $options Value => label.
	 */
	private static function choices( array $options ): array {
		$list = array();
		foreach ( $options as $value => $label ) {
			$list[] = array(
				'value' => (string) $value,
				'label' => $label,
			);
		}
		return $list;
	}

	/**
	 * Labels shared by all editors.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'folder'     => __( 'Folder', 'mlab-media-folder' ),
			'subfolders' => __( 'Include subfolders', 'mlab-media-folder' ),
			'columns'    => __( 'Columns', 'mlab-media-folder' ),
			'limit'      => __( 'Maximum number of images', 'mlab-media-folder' ),
			'order'      => __( 'Order', 'mlab-media-folder' ),
			'captions'   => __( 'Text below the image', 'mlab-media-folder' ),
			'lightbox'   => __( 'Enlarge on click', 'mlab-media-folder' ),
			'crop'       => __( 'Crop images to the same height', 'mlab-media-folder' ),
		);
	}

	/**
	 * Orders.
	 *
	 * @return array<string,string>
	 */
	public static function orders(): array {
		return array(
			'newest' => __( 'Newest first', 'mlab-media-folder' ),
			'oldest' => __( 'Oldest first', 'mlab-media-folder' ),
			'title'  => __( 'By title', 'mlab-media-folder' ),
		);
	}

	/**
	 * Texts below an image.
	 *
	 * @return array<string,string>
	 */
	public static function captions(): array {
		return array(
			'none'    => __( 'None', 'mlab-media-folder' ),
			'caption' => __( 'Caption', 'mlab-media-folder' ),
			'credit'  => __( 'Source or photographer', 'mlab-media-folder' ),
		);
	}

	/**
	 * Folders the current user may choose. The value carries a key, so a
	 * restricted folder cannot be shown by guessing its number.
	 *
	 * @param bool $open_only Only folders without a restriction, for editors that cache the list for all users.
	 * @return array<string,string>
	 */
	public static function folder_options( bool $open_only = false ): array {
		$options = array( '' => __( '— Choose a folder —', 'mlab-media-folder' ) );
		if ( ! current_user_can( Plugin::use_capability() ) ) {
			return $options;
		}
		foreach ( Folders::flattened_tree() as $folder ) {
			$open = array() === Folder_Permissions::restricted_chain( $folder['id'] );
			if ( $open_only && ! $open ) {
				continue;
			}
			$options[ $folder['id'] . ( $open ? '' : '-' . self::key( $folder['id'] ) ) ] = str_repeat( '— ', $folder['depth'] ) . $folder['name'] . ' (' . $folder['count'] . ')';
		}
		return $options;
	}

	/**
	 * Proof that somebody with access chose the folder while it was restricted.
	 * It ends when another level of the tree becomes restricted.
	 *
	 * @param int $folder Folder ID.
	 */
	private static function key( int $folder ): string {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		if ( '' === $secret ) {
			// "add" keeps the value of a parallel request.
			add_option( self::SECRET_OPTION, wp_generate_password( 64, false ), '', true );
			$secret = (string) get_option( self::SECRET_OPTION, '' );
		}
		return substr( hash_hmac( 'sha256', 'gallery|' . $folder . '|' . implode( ',', array_keys( (array) Folder_Permissions::restricted_chain( $folder ) ) ), $secret ), 0, 20 );
	}

	/**
	 * Renders the gallery.
	 *
	 * @param array|string $values Settings.
	 */
	public static function render( $values ): string {
		$values = self::normalize( is_array( $values ) ? $values : array() );
		if ( '' === $values['folder'] ) {
			return self::hint( __( 'Choose the folder whose images should be shown. New images appear automatically.', 'mlab-media-folder' ) );
		}
		list( $folder, $key ) = array_pad( explode( '-', $values['folder'], 2 ), 2, '' );
		$folder               = absint( $folder );
		if ( ! Folders::exists( $folder ) ) {
			return self::hint( __( 'This folder does not exist.', 'mlab-media-folder' ) );
		}
		if ( array() !== Folder_Permissions::restricted_chain( $folder ) && ! hash_equals( self::key( $folder ), $key ) ) {
			return self::hint( __( 'This folder is restricted. Please let somebody with access choose it in the settings of the gallery.', 'mlab-media-folder' ) );
		}

		$images = '';
		foreach ( self::images( $folder, $values ) as $id ) {
			$images .= self::image( $id, $values );
		}
		if ( '' === $images ) {
			return self::hint( __( 'There are no images in this folder yet.', 'mlab-media-folder' ) );
		}
		foreach ( array( 'wp-block-library', 'wp-block-gallery', 'wp-block-image' ) as $style ) {
			if ( wp_style_is( $style, 'registered' ) ) {
				wp_enqueue_style( $style );
			}
		}
		$settings = array(
			'columns'   => $values['columns'],
			'imageCrop' => $values['crop'],
			'linkTo'    => 'none',
			'sizeSlug'  => $values['size'],
		);
		$classes  = 'wp-block-gallery has-nested-images columns-' . $values['columns'] . ( $values['crop'] ? ' is-cropped' : '' );
		// do_blocks() inside a shortcode would switch off wpautop for the next post.
		$html = render_block( parse_blocks( '<!-- wp:gallery ' . wp_json_encode( $settings ) . ' --><figure class="' . esc_attr( $classes ) . '">' . $images . '</figure><!-- /wp:gallery -->' )[0] );
		return wp_filter_content_tags( $html, 'mlab_folder_gallery' );
	}

	/**
	 * Accepts the values of all editors ("on", "yes", "1", true).
	 *
	 * @param array $values Raw values.
	 */
	private static function normalize( array $values ): array {
		$out = array();
		foreach ( self::DEFAULTS as $name => $default ) {
			$value = $values[ $name ] ?? $default;
			if ( is_bool( $default ) ) {
				$out[ $name ] = is_bool( $value ) ? $value : in_array( strtolower( (string) $value ), array( '1', 'on', 'yes', 'true' ), true );
			} else {
				$out[ $name ] = is_int( $default ) ? (int) $value : (string) $value;
			}
		}
		$out['columns']  = min( 8, max( 1, $out['columns'] ) );
		$out['limit']    = min( self::MAX_IMAGES, max( 1, $out['limit'] ) );
		$out['order']    = isset( self::orders()[ $out['order'] ] ) ? $out['order'] : 'newest';
		$out['captions'] = isset( self::captions()[ $out['captions'] ] ) ? $out['captions'] : 'none';
		$out['size']     = in_array( $out['size'], array_merge( get_intermediate_image_sizes(), array( 'full' ) ), true ) ? $out['size'] : 'large';
		return $out;
	}

	/**
	 * Images of the folder.
	 *
	 * @param int   $folder Folder ID.
	 * @param array $values Settings.
	 * @return int[]
	 */
	private static function images( int $folder, array $values ): array {
		$folders = array( $folder );
		if ( $values['subfolders'] ) {
			$chain    = Folder_Permissions::restricted_chain( $folder );
			$children = get_term_children( $folder, Taxonomy::NAME );
			foreach ( is_wp_error( $children ) ? array() : $children as $child ) {
				// A subfolder with its own restriction has to be chosen itself.
				if ( Folder_Permissions::restricted_chain( (int) $child ) === $chain ) {
					$folders[] = (int) $child;
				}
			}
		}
		$order = array(
			'newest' => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'oldest' => array(
				'date' => 'ASC',
				'ID'   => 'ASC',
			),
			'title'  => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
		);
		$query = array(
			'post_type'           => 'attachment',
			'post_status'         => 'inherit',
			'post_mime_type'      => 'image',
			'posts_per_page'      => $values['limit'],
			'orderby'             => $order[ $values['order'] ],
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'tax_query'           => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'relation' => 'AND',
				array(
					'taxonomy'         => Taxonomy::NAME,
					'terms'            => $folders,
					'include_children' => false,
				),
			),
		);
		// A file that is also in another restricted folder stays out.
		$others = array_values( array_diff( self::restricted_folders(), $folders ) );
		if ( $others ) {
			$query['tax_query'][] = array(
				'taxonomy'         => Taxonomy::NAME,
				'terms'            => $others,
				'operator'         => 'NOT IN',
				'include_children' => false,
			);
		}
		return array_map( 'intval', wp_list_pluck( get_posts( $query ), 'ID' ) );
	}

	/**
	 * All folders with a restriction on any level.
	 *
	 * @return int[]
	 */
	private static function restricted_folders(): array {
		if ( ! Folder_Permissions::configured() ) {
			return array();
		}
		// Whole terms, so the checks below need no further queries.
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomy::NAME,
				'hide_empty' => false,
			)
		);
		$ids   = is_wp_error( $terms ) ? array() : wp_list_pluck( $terms, 'term_id' );
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => array() !== Folder_Permissions::restricted_chain( $id ) ) );
	}

	/**
	 * One image as a core image block.
	 *
	 * @param int   $id     Attachment ID.
	 * @param array $values Settings.
	 */
	private static function image( int $id, array $values ): string {
		$tag = wp_get_attachment_image( $id, $values['size'], false, array( 'class' => 'wp-image-' . $id ) );
		if ( '' === $tag ) {
			return '';
		}
		$text = '';
		if ( 'caption' === $values['captions'] ) {
			$text = (string) wp_get_attachment_caption( $id );
		} elseif ( 'credit' === $values['captions'] ) {
			$text = Media_Rights::get( $id )['credit'];
		}
		$text     = trim(
			wp_kses(
				$text,
				array(
					'a'      => array( 'href' => true ),
					'em'     => array(),
					'strong' => array(),
					'br'     => array(),
				)
			)
		);
		$settings = array(
			'id'              => $id,
			'sizeSlug'        => $values['size'],
			'linkDestination' => 'none',
			'lightbox'        => array( 'enabled' => $values['lightbox'] ),
		);
		$html     = '<figure class="wp-block-image size-' . esc_attr( $values['size'] ) . '">' . $tag . ( '' === $text ? '' : '<figcaption class="wp-element-caption">' . $text . '</figcaption>' ) . '</figure>';
		// Texts of a file must not start a block or a shortcode on the page.
		$html = str_replace( array( '<!--', '[' ), array( '&lt;!--', '&#091;' ), $html );
		return '<!-- wp:image ' . wp_json_encode( $settings ) . ' -->' . $html . '<!-- /wp:image -->';
	}

	/**
	 * Note for editors; visitors see nothing.
	 *
	 * @param string $text Text.
	 */
	private static function hint( string $text ): string {
		return current_user_can( 'edit_posts' ) ? '<p class="mlab-folder-gallery-hint"><em>' . esc_html( 'Media Folder: ' . $text ) . '</em></p>' : '';
	}
}
