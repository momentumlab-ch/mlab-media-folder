<?php
/**
 * Pro folder access rules.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves inherited role/user rules for Pro folders.
 */
final class Folder_Permissions {

	const ROLES_META        = '_mlab_mf_allowed_roles';
	const USERS_META        = '_mlab_mf_allowed_users';
	const COLOR_META        = '_mlab_mf_color';
	const CREATOR_META      = '_mlab_mf_creator';
	const CONFIGURED_OPTION = 'mlab_media_folder_permissions_configured';

	/**
	 * Shown in the colour field of a folder without a colour, which cannot be empty.
	 */
	const DEFAULT_COLOR = '#f2aa00';

	/**
	 * Request-local cache of inaccessible folder IDs by user.
	 *
	 * @var array<int,int[]>
	 */
	private static $inaccessible_cache = array();

	/**
	 * Whether a user can access one folder.
	 *
	 * @param int $folder_id Folder ID.
	 * @param int $user_id User ID, or 0 for current user.
	 */
	public static function can_access( int $folder_id, int $user_id = 0 ): bool {
		if ( 0 === $folder_id || ! self::configured() ) {
			return true;
		}

		$user_id = 0 < $user_id ? $user_id : get_current_user_id();
		$user    = 0 < $user_id ? get_userdata( $user_id ) : false;
		if ( $user && user_can( $user, 'manage_options' ) ) {
			return true;
		}

		$chain = self::restricted_chain( $folder_id );
		if ( null === $chain ) {
			return false;
		}
		// Visitors pass as long as no level of the chain is restricted.
		foreach ( $chain as $rules ) {
			$allowed = $user && ( in_array( $user_id, $rules['users'], true ) || array_intersect( $rules['roles'], (array) $user->roles ) );
			if ( ! $allowed ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Restricted folders from a folder up to the top level.
	 *
	 * @param int $folder_id Folder ID, 0 for the top level.
	 * @return array<int,array{roles:string[],users:int[]}>|null Rules by folder ID; null when the tree is damaged.
	 */
	public static function restricted_chain( int $folder_id ): ?array {
		$chain = array();
		$seen  = array();
		while ( 0 < $folder_id ) {
			if ( isset( $seen[ $folder_id ] ) ) {
				return null;
			}
			$seen[ $folder_id ] = true;

			$roles = array_values( array_filter( array_map( 'sanitize_key', (array) get_term_meta( $folder_id, self::ROLES_META, true ) ) ) );
			$users = array_values( array_filter( array_map( 'absint', (array) get_term_meta( $folder_id, self::USERS_META, true ) ) ) );
			if ( $roles || $users ) {
				$chain[ $folder_id ] = array(
					'roles' => $roles,
					'users' => $users,
				);
			}

			$term = get_term( $folder_id, Taxonomy::NAME );
			if ( ! $term || is_wp_error( $term ) ) {
				break;
			}
			$folder_id = (int) $term->parent;
		}
		return $chain;
	}

	/**
	 * Whether content loses a restriction when it moves between two folders.
	 *
	 * @param int $from Current folder, 0 for none.
	 * @param int $to   New folder, 0 for none.
	 */
	public static function loosens( int $from, int $to ): bool {
		if ( ! self::configured() ) {
			return false;
		}
		$before = self::restricted_chain( $from );
		$after  = self::restricted_chain( $to );
		return null === $before || null === $after || array_diff_key( $before, $after );
	}

	/**
	 * Whether the current user may rename, move or delete a folder.
	 *
	 * @param int $folder_id Folder ID.
	 */
	public static function can_change( int $folder_id ): bool {
		if ( ! self::can_access( $folder_id ) ) {
			return false;
		}
		if ( current_user_can( Plugin::manage_others_capability() ) || current_user_can( Plugin::settings_capability() ) ) {
			return true;
		}
		$creator = absint( get_term_meta( $folder_id, self::CREATOR_META, true ) );
		return 0 < $creator && get_current_user_id() === $creator;
	}

	/**
	 * Whether access restrictions have ever been configured.
	 *
	 * Stored restrictions stay active even if the Pro entitlement later becomes
	 * unavailable, so a licensing outage can never expose previously private media.
	 */
	public static function configured(): bool {
		return (bool) get_option( self::CONFIGURED_OPTION, false );
	}

	/**
	 * Folder IDs the current user must not see.
	 *
	 * @return int[]
	 */
	public static function inaccessible_ids(): array {
		if ( ! self::configured() || current_user_can( 'manage_options' ) ) {
			return array();
		}

		$user_id = get_current_user_id();
		if ( isset( self::$inaccessible_cache[ $user_id ] ) ) {
			return self::$inaccessible_cache[ $user_id ];
		}

		$ids = get_terms(
			array(
				'taxonomy'   => Taxonomy::NAME,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		if ( is_wp_error( $ids ) ) {
			return array();
		}

		self::$inaccessible_cache[ $user_id ] = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static fn( int $id ): bool => ! self::can_access( $id )
			)
		);
		return self::$inaccessible_cache[ $user_id ];
	}

	/**
	 * Whether a user can access an attachment through its folder.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $user_id       User ID, or 0 for the current user.
	 */
	public static function can_access_attachment( int $attachment_id, int $user_id = 0 ): bool {
		if ( ! self::configured() ) {
			return true;
		}
		// An imported file can be in several folders; each of them must be accessible.
		foreach ( Folders::all_of_attachment( $attachment_id ) as $folder_id ) {
			if ( ! self::can_access( $folder_id, $user_id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Filter a folder list for the current user.
	 *
	 * @param array<int,array<string,mixed>> $folders Folders.
	 * @return array<int,array<string,mixed>>
	 */
	public static function visible( array $folders ): array {
		if ( ! self::configured() ) {
			return $folders;
		}
		return array_values(
			array_filter(
				$folders,
				static fn( array $folder ): bool => self::can_access( (int) $folder['id'] )
			)
		);
	}

	/**
	 * Folder presentation and access metadata.
	 *
	 * @param int $folder_id Folder ID.
	 * @return array{roles:string[],users:int[],color:string}
	 */
	public static function get( int $folder_id ): array {
		return array(
			'roles' => array_values( array_filter( array_map( 'sanitize_key', (array) get_term_meta( $folder_id, self::ROLES_META, true ) ) ) ),
			'users' => array_values( array_filter( array_map( 'absint', (array) get_term_meta( $folder_id, self::USERS_META, true ) ) ) ),
			'color' => sanitize_hex_color( (string) get_term_meta( $folder_id, self::COLOR_META, true ) ) ? sanitize_hex_color( (string) get_term_meta( $folder_id, self::COLOR_META, true ) ) : '',
		);
	}

	/**
	 * Copy stored Pro metadata internally when a folder is duplicated.
	 *
	 * @param int $source_id Source folder.
	 * @param int $target_id Target folder.
	 */
	public static function copy( int $source_id, int $target_id ): void {
		if ( ! Features::is_pro() || ! Folders::exists( $source_id ) || ! Folders::exists( $target_id ) ) {
			return;
		}
		$rules = self::get( $source_id );
		update_term_meta( $target_id, self::ROLES_META, $rules['roles'] );
		update_term_meta( $target_id, self::USERS_META, $rules['users'] );
		if ( Features::available( 'advanced_folder_style' ) ) {
			update_term_meta( $target_id, self::COLOR_META, $rules['color'] );
		}
		self::$inaccessible_cache = array();
		Folders::clear_cache();
	}

	/**
	 * Colour to store from the settings form. An untouched field of a folder
	 * without a colour sends the default and must not colour the folder.
	 *
	 * @param string $submitted Submitted colour.
	 * @param string $stored    Stored colour, empty for none.
	 */
	public static function submitted_color( string $submitted, string $stored ): string {
		return '' === $stored && self::DEFAULT_COLOR === strtolower( $submitted ) ? '' : $submitted;
	}

	/**
	 * Save Pro-only folder metadata.
	 *
	 * @param int      $folder_id Folder.
	 * @param string[] $roles     Roles.
	 * @param int[]    $users     Users.
	 * @param string   $color     Optional hex colour.
	 */
	public static function save( int $folder_id, array $roles, array $users, string $color = '' ): void {
		if ( ! Features::available( 'folder_permissions' ) || ! current_user_can( Plugin::settings_capability() ) ) {
			return;
		}

		$roles = array_values( array_unique( array_filter( array_map( 'sanitize_key', $roles ) ) ) );
		$users = array_values( array_unique( array_filter( array_map( 'absint', $users ) ) ) );
		$color = sanitize_hex_color( $color ) ? sanitize_hex_color( $color ) : '';

		update_term_meta( $folder_id, self::ROLES_META, $roles );
		update_term_meta( $folder_id, self::USERS_META, $users );
		if ( $roles || $users ) {
			update_option( self::CONFIGURED_OPTION, 1, false );
		}

		if ( Features::available( 'advanced_folder_style' ) ) {
			update_term_meta( $folder_id, self::COLOR_META, $color );
		}
		self::$inaccessible_cache = array();
		Folders::clear_cache();
	}
}
