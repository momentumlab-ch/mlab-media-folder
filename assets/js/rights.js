/**
 * Dialog for credit, licence and the last day of use, for one or many files.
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
			$input.attr( { id: id, 'aria-describedby': hint ? id + '-hint' : null } ),
			hint ? $( '<small></small>' ).attr( 'id', id + '-hint' ).text( hint ) : ''
		);
	}

	/**
	 * @param {number[]} ids     Attachment IDs.
	 * @param {?Object}  current Stored values of a single file, null for several files.
	 * @param {Function} done    Called after saving.
	 */
	window.mlabMediaFolderRights = function ( ids, current, done ) {
		var many = ! current;
		var $credit = $( '<input type="text" maxlength="500">' ).val( many ? '' : current.credit ).attr( 'placeholder', i18n.creditExample );
		var $license = $( '<input type="text" maxlength="500">' ).val( many ? '' : current.license ).attr( 'placeholder', i18n.licenseExample );
		var $expires = $( '<input type="date">' ).val( many ? '' : current.expires );
		var $status = $( '<p class="mlab-mf-alt-status" role="alert"></p>' );
		var $save = $( '<button type="submit" class="button button-primary"></button>' ).text( i18n.save );
		var $form = $( '<form class="mlab-mf-rights-form"></form>' ).append(
			many ? $( '<p></p>' ).text( i18n.many.replace( '%d', ids.length ) ) : '',
			field( 'mlab-mf-rights-credit', i18n.credit, $credit ),
			field( 'mlab-mf-rights-license', i18n.license, $license ),
			field( 'mlab-mf-rights-expires', i18n.expires, $expires, i18n.expiresHint ),
			$status,
			$( '<div class="mlab-mf-alt-actions"></div>' ).append(
				$save,
				$( '<button type="button" class="button"></button>' ).text( i18n.cancel ).on( 'click', function () {
					dialog.close();
				} )
			)
		);
		var dialog = $( '<dialog class="mlab-mf-alt mlab-mf-rights" aria-labelledby="mlab-mf-rights-title"></dialog>' ).append(
			$( '<div class="mlab-mf-alt-head"></div>' ).append( $( '<h2 id="mlab-mf-rights-title"></h2>' ).text( i18n.title ) ),
			$form
		).appendTo( document.body )[ 0 ];

		dialog.addEventListener( 'close', function () {
			$( dialog ).remove();
		} );
		$form.on( 'submit', function ( event ) {
			event.preventDefault();
			var body = { ids: ids };
			$.each( { credit: $credit, license: $license, expires: $expires }, function ( name, $input ) {
				var value = $.trim( $input.val() );
				// For several files an empty field means "leave as it is".
				if ( ! many || value ) {
					body[ name ] = value;
				}
			} );
			$save.prop( 'disabled', true );
			$status.text( '' );
			wp.apiFetch( { path: data.restPath + '/rights', method: 'POST', data: body } )
				.then( function ( response ) {
					dialog.close();
					done( response );
				} )
				.catch( function ( error ) {
					$save.prop( 'disabled', false );
					$status.text( error && error.message ? error.message : i18n.error );
				} );
		} );
		dialog.showModal();
		$credit.trigger( 'focus' );
	};
} )( jQuery, window.wp, window.mlabMediaFolderRightsData );
