<?php
/**
 * REST routes for merging duplicates.
 *
 * @package MomentumLab\MediaFolder
 */

namespace MomentumLab\MediaFolder;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lists groups, previews, applies and undoes a merge.
 */
final class Merge_Controller {

	/**
	 * Groups shown at once.
	 */
	const PER_PAGE = 20;

	/**
	 * Data for the dialog.
	 *
	 * @return array<string,mixed>
	 */
	public static function script_data(): array {
		return array(
			'restPath' => '/' . Rest_Controller::NAMESPACE,
			'trash'    => Safe_Delete::trash_active(),
			'days'     => Merge::days(),
			'i18n'     => array(
				'title'     => __( 'Merge duplicates', 'mlab-media-folder' ),
				'intro'     => __( 'Choose the file that stays. All pages then use this file, the copies go to the trash.', 'mlab-media-folder' ),
				'keep'      => __( 'Which file stays?', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'uses'      => __( 'used in %d place(s)', 'mlab-media-folder' ),
				'unused'    => __( 'no known usage', 'mlab-media-folder' ),
				'check'     => __( 'Check', 'mlab-media-folder' ),
				'checking'  => __( 'Checking all pages …', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'changes'   => __( '"%1$s": %2$d place(s) will be changed:', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'nothing'   => __( '"%s" is not used anywhere, nothing has to be changed.', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'stays'     => __( '"%s" cannot be merged:', 'mlab-media-folder' ),
				/* translators: %d: number of days. */
				'toTrash'   => __( 'You can undo this for %d days.', 'mlab-media-folder' ),
				'noTrash'   => __( 'The trash is off. The copies stay in the media library and can be deleted by hand.', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'merge'     => __( 'Merge %d file(s)', 'mlab-media-folder' ),
				'merging'   => __( 'Merging …', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'merged'    => __( '%d file(s) merged.', 'mlab-media-folder' ),
				'last'      => __( 'Last merges', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'entry'     => __( '"%1$s" · %2$s · %3$d place(s)', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'aborted'   => __( '"%1$s" · %2$s · interrupted, please undo', 'mlab-media-folder' ),
				'undo'      => __( 'Undo', 'mlab-media-folder' ),
				'undone'    => __( 'The merge was undone.', 'mlab-media-folder' ),
				/* translators: %s: name, date or number. */
				'undoneBut' => __( 'Undone. These places were changed since then and stay as they are: %s', 'mlab-media-folder' ),
				'none'      => __( 'There are no files with the same content.', 'mlab-media-folder' ),
				'notReady'  => __( 'The website is still being checked for usages. Please try again in a few minutes.', 'mlab-media-folder' ),
				'more'      => __( 'There are more duplicates. They appear when these are done.', 'mlab-media-folder' ),
				'loading'   => __( 'Loading …', 'mlab-media-folder' ),
				'close'     => __( 'Close', 'mlab-media-folder' ),
				'error'     => __( 'That did not work. Please try again.', 'mlab-media-folder' ),
			),
		);
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$id    = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);
		$pair  = array(
			'original' => $id,
			'copy'     => $id,
		);
		$route = function ( string $path, string $method, string $callback, array $args ): void {
			register_rest_route(
				Rest_Controller::NAMESPACE,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( Merge::class, 'allowed' ),
					'args'                => $args,
				)
			);
		};
		$route( '/merge', WP_REST_Server::READABLE, 'groups', array() );
		$route( '/merge/preview', WP_REST_Server::CREATABLE, 'preview', $pair );
		$route( '/merge', WP_REST_Server::CREATABLE, 'merge', $pair );
		$route( '/merge/(?P<id>[a-z0-9]{12})/undo', WP_REST_Server::CREATABLE, 'undo', array() );
	}

	/**
	 * GET /merge.
	 *
	 * @return array{groups:array[], more:bool, merges:array[], trash:bool, ready:bool}
	 */
	public function groups(): array {
		Merge::clean_up();
		$groups = Merge::groups( self::PER_PAGE + 1 );
		$more   = count( $groups ) > self::PER_PAGE;
		$groups = array_slice( $groups, 0, self::PER_PAGE );
		$all    = array_merge( array(), ...$groups );
		_prime_post_caches( $all );
		$uses = $all && Usage_Index::ready() && Usage_Index::exists() ? Usage_Index::places( $all ) : array();
		return array(
			'groups' => array_map(
				fn( array $ids ): array => array_map( fn( int $id ): array => $this->file( $id, $uses[ $id ] ?? array() ), $ids ),
				$groups
			),
			'more'   => $more,
			'merges' => $this->merges(),
			'trash'  => Safe_Delete::trash_active(),
			'ready'  => (bool) Usage_Audit::status()['complete'],
		);
	}

	/**
	 * One file for the list.
	 *
	 * @param int   $id  Attachment ID.
	 * @param array $usage Places.
	 * @return array<string,mixed>
	 */
	private function file( int $id, array $usage ): array {
		$folders = array_filter( array_map( static fn( int $term ) => get_term( $term, Taxonomy::NAME ), Folders::all_of_attachment( $id ) ), static fn( $term ): bool => $term instanceof \WP_Term );
		return array(
			'id'     => $id,
			'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'file'   => (string) get_post_meta( $id, '_wp_attached_file', true ),
			'thumb'  => (string) wp_get_attachment_image_url( $id, 'thumbnail', true ),
			'date'   => get_the_date( '', $id ),
			'folder' => implode( ', ', array_map( static fn( $term ): string => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ), $folders ) ),
			'uses'   => count( $usage['places'] ?? array() ),
		);
	}

	/**
	 * Merges that can still be undone.
	 *
	 * @return array[]
	 */
	private function merges(): array {
		$list = array();
		foreach ( Merge::all() as $entry ) {
			$list[] = array(
				'id'      => $entry['id'],
				'name'    => html_entity_decode( $entry['name'], ENT_QUOTES, 'UTF-8' ),
				'date'    => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry['time'] ),
				'places'  => $entry['places'],
				// The request ended in the middle; undo repairs it.
				'aborted' => 'done' !== $entry['state'] && $entry['time'] < time() - 10 * MINUTE_IN_SECONDS,
			);
		}
		return $list;
	}

	/**
	 * POST /merge/preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{places:array[], problems:string[]}
	 */
	public function preview( WP_REST_Request $request ): array {
		$plan   = Merge::plan( (int) $request['original'], (int) $request['copy'] );
		$places = array();
		foreach ( $plan['cells'] as $cell ) {
			$place = Usage_Index::describe(
				array(
					'type'  => $cell['type'],
					'id'    => $cell['source'],
					'place' => 'site' === $cell['type'] ? $cell['name'] : '',
				)
			);
			if ( $place ) {
				$places[ $cell['type'] . $cell['source'] . ( 'site' === $cell['type'] ? $cell['name'] : '' ) ] = $place;
			}
		}
		return array(
			'places'   => array_values( $places ),
			'problems' => $plan['problems'],
		);
	}

	/**
	 * POST /merge.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function merge( WP_REST_Request $request ) {
		$result = Merge::run( (int) $request['original'], (int) $request['copy'] );
		return is_wp_error( $result ) ? $result : array(
			'id'      => $result['id'],
			'places'  => $result['places'],
			'trashed' => $result['trashed'],
		);
	}

	/**
	 * POST /merge/ID/undo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public function undo( WP_REST_Request $request ) {
		return Merge::undo( (string) $request['id'] );
	}
}
