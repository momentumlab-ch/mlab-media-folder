/**
 * Dialog for caption, description and tags of several files.
 */
( function ( $, wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.apiFetch ) {
		return;
	}

	var i18n = data.i18n;

	function field( id, label, $input, hint ) {
		return $( '<p></p>' ).append(
			$( '<label></label>' ).attr( 'for', id ).text( label ),
			$input.attr( { id: id, 'aria-describedby': id + '-hint' } ),
			$( '<small></small>' ).attr( 'id', id + '-hint' ).text( hint )
		);
	}

	/**
	 * @param {number[]} ids  Attachment IDs.
	 * @param {Function} done Called with { saved, skipped } after saving.
	 */
	window.mlabMediaFolderDetails = function ( ids, done ) {
		var $caption = $( '<textarea rows="2" maxlength="5000"></textarea>' );
		var $description = $( '<textarea rows="3" maxlength="5000"></textarea>' );
		var $tags = $( '<input type="text" maxlength="1000">' );
		var $status = $( '<p class="mlab-mf-alt-status" role="alert"></p>' );
		var $save = $( '<button type="submit" class="button button-primary"></button>' ).text( i18n.save );
		var $cancel = $( '<button type="button" class="button"></button>' ).text( i18n.cancel );
		var $form = $( '<form class="mlab-mf-rights-form"></form>' ).append(
			$( '<p></p>' ).text( i18n.many.replace( '%d', ids.length ) ),
			field( 'mlab-mf-details-caption', i18n.caption, $caption, i18n.replaces ),
			field( 'mlab-mf-details-description', i18n.description, $description, i18n.replaces ),
			field( 'mlab-mf-details-tags', i18n.tags, $tags, i18n.tagsHint ),
			$( '<p></p>' ).append( $( '<small></small>' ).text( i18n.altHint ) ),
			$status,
			$( '<div class="mlab-mf-alt-actions"></div>' ).append( $save, $cancel )
		);
		var total = { saved: 0, skipped: 0 };
		var left = ids.slice();
		var busy = false;
		var dialog = $( '<dialog class="mlab-mf-alt mlab-mf-rights" aria-labelledby="mlab-mf-details-title"></dialog>' ).append(
			$( '<div class="mlab-mf-alt-head"></div>' ).append( $( '<h2 id="mlab-mf-details-title"></h2>' ).text( i18n.title ) ),
			$form
		).appendTo( document.body )[ 0 ];

		dialog.addEventListener( 'cancel', function ( event ) {
			if ( busy ) {
				event.preventDefault();
			}
		} );
		dialog.addEventListener( 'close', function () {
			$( dialog ).remove();
			if ( total.saved || total.skipped ) {
				done( total );
			}
		} );
		$cancel.on( 'click', function () {
			dialog.close();
		} );

		/**
		 * Saves in blocks, so a large selection does not time out. After an
		 * error "Save" continues with the files that are left.
		 *
		 * @param {Object} body Fields.
		 * @return {Promise} Resolves when all blocks are saved.
		 */
		function next( body ) {
			if ( ! left.length ) {
				return Promise.resolve();
			}
			var block = left.slice( 0, 50 );
			return wp.apiFetch( { path: data.restPath + '/details', method: 'POST', data: $.extend( { ids: block }, body ) } )
				.catch( function ( error ) {
					// None of this block may be changed; others may.
					if ( error && 'mlab_media_folder_forbidden' === error.code ) {
						return { saved: 0, skipped: block.length };
					}
					throw error;
				} )
				.then( function ( response ) {
					total.saved += response.saved;
					total.skipped += response.skipped;
					left = left.slice( block.length );
					return next( body );
				} );
		}

		$form.on( 'submit', function ( event ) {
			event.preventDefault();
			var body = {
				caption: $.trim( $caption.val() ),
				description: $.trim( $description.val() ),
				tags: $tags.val().split( ',' ).map( $.trim ).filter( Boolean ).slice( 0, 20 ),
			};
			if ( ! body.caption && ! body.description && ! body.tags.length ) {
				$status.text( i18n.empty );
				$caption.trigger( 'focus' );
				return;
			}
			busy = true;
			$save.add( $cancel ).prop( 'disabled', true );
			$status.text( '' );
			next( body )
				.then( function () {
					busy = false;
					dialog.close();
				} )
				.catch( function ( error ) {
					busy = false;
					$save.add( $cancel ).prop( 'disabled', false );
					$status.text( error && error.message ? error.message : i18n.error );
				} );
		} );
		dialog.showModal();
		$caption.trigger( 'focus' );
	};
} )( jQuery, window.wp, window.mlabMediaFolderDetailsData );
