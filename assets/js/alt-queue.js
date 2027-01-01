/**
 * Describe images one after another: one image, one field, "Save and next".
 */
( function ( $, wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.apiFetch ) {
		return;
	}

	var i18n = data.i18n;
	var dialog;
	var $body;
	var items;
	var index;
	var before;
	var more;
	var saved;
	var busy;
	var total;
	var run = 0;

	function load() {
		var current = run;
		return wp.apiFetch( { path: data.restPath + '/alt?before=' + before } ).then( function ( response ) {
			// The dialog was closed and opened again in the meantime.
			if ( current !== run ) {
				return Promise.reject( { outdated: true } );
			}
			items = items.concat( response.items );
			before = response.before;
			more = response.more;
		} );
	}

	function fail( error ) {
		busy = false;
		$body.find( 'button, textarea' ).prop( 'disabled', false );
		$body.find( '.mlab-mf-alt-status' ).text( error && error.message ? error.message : i18n.error );
	}

	function renderEnd() {
		$body.empty().append(
			$( '<p class="mlab-mf-alt-end"></p>' ).text( saved ? i18n.done.replace( '%d', saved ) : i18n.nothing ),
			$( '<button type="button" class="button button-primary" autofocus></button>' ).text( i18n.close ).on( 'click', function () {
				dialog.close();
			} )
		);
		$body.find( 'button' ).trigger( 'focus' );
	}

	/**
	 * Shows the image at the current position, loading more when needed.
	 */
	function show() {
		var item = items[ index ];
		if ( ! item ) {
			if ( ! more ) {
				renderEnd();
				return;
			}
			$body.html( '<span class="spinner is-active"></span>' );
			load().then( function () {
				if ( items[ index ] ) {
					show();
				} else {
					renderEnd();
				}
			} ).catch( function ( error ) {
				if ( error && error.outdated ) {
					return;
				}
				$body.empty().append(
					$( '<p class="mlab-mf-alt-status" role="alert"></p>' ),
					$( '<button type="button" class="button"></button>' ).text( i18n.retry ).on( 'click', show )
				);
				fail( error );
			} );
			return;
		}

		busy = false;
		var $text = $( '<textarea id="mlab-mf-alt-text" rows="3" maxlength="1000"></textarea>' ).val( item.alt || '' );
		var $actions = $( '<div class="mlab-mf-alt-actions"></div>' ).append(
			$( '<button type="submit" class="button button-primary"></button>' ).text( i18n.save ),
			$( '<button type="button" class="button"></button>' ).text( i18n.decorative ).attr( 'title', i18n.decorativeHint ).on( 'click', function () {
				save( item, '', true );
			} ),
			$( '<button type="button" class="button"></button>' ).text( i18n.skip ).on( 'click', function () {
				go( 1 );
			} )
		);
		if ( index ) {
			$actions.append( $( '<button type="button" class="button button-link"></button>' ).text( i18n.back ).on( 'click', function () {
				go( -1 );
			} ) );
		}
		var $form = $( '<form class="mlab-mf-alt-form"></form>' ).append(
			$( '<p class="mlab-mf-alt-file"></p>' ).append( $( '<strong></strong>' ).text( item.title || item.filename ), document.createTextNode( item.page ? ' · ' + i18n.page.replace( '%s', item.page ) : '' ) ),
			$( '<label for="mlab-mf-alt-text"></label>' ).text( i18n.label ),
			$text,
			$( '<p class="mlab-mf-alt-hint"></p>' ).text( i18n.hint )
		);
		if ( data.ai ) {
			$form.append( $( '<button type="button" class="button mlab-mf-alt-ai"></button>' ).text( i18n.suggest ).on( 'click', function () {
				suggest( item, $text );
			} ) );
		}
		$form.append( $( '<p class="mlab-mf-alt-status" role="status"></p>' ), $actions ).on( 'submit', function ( event ) {
			event.preventDefault();
			var value = $.trim( $text.val() );
			if ( ! value ) {
				$form.find( '.mlab-mf-alt-status' ).text( i18n.empty );
				$text.trigger( 'focus' );
				return;
			}
			save( item, value, false );
		} );
		$text.on( 'keydown', function ( event ) {
			if ( 'Enter' === event.key && ! event.shiftKey && ! event.originalEvent.isComposing ) {
				event.preventDefault();
				$form.trigger( 'submit' );
			}
		} );

		$body.empty().append(
			$( '<div class="mlab-mf-alt-image"></div>' ).append( $( '<img alt="">' ).attr( 'src', item.image ) ),
			$form
		);
		dialog.querySelector( '.mlab-mf-alt-progress' ).textContent = i18n.progress.replace( '%1$d', index + 1 ).replace( '%2$d', Math.max( total, index + 1 ) );
		$text.trigger( 'focus' );
	}

	function go( step ) {
		if ( ! busy ) {
			index += step;
			show();
		}
	}

	function save( item, text, decorative ) {
		if ( busy ) {
			return;
		}
		busy = true;
		$body.find( 'button, textarea' ).prop( 'disabled', true );
		wp.apiFetch( { path: data.restPath + '/alt/' + item.id, method: 'POST', data: { alt_text: text, decorative: decorative } } )
			.then( function ( response ) {
				if ( ! item.saved ) {
					saved++;
				}
				item.saved = true;
				item.alt = response.alt_text;
				busy = false;
				go( 1 );
			} )
			.catch( fail );
	}

	function suggest( item, $text ) {
		if ( busy ) {
			return;
		}
		busy = true;
		$body.find( 'button' ).prop( 'disabled', true );
		$body.find( '.mlab-mf-alt-status' ).text( i18n.suggesting );
		wp.apiFetch( { path: data.restPath + '/ai/suggest/' + item.id, method: 'POST' } )
			.then( function ( suggestion ) {
				fail( { message: ' ' } );
				if ( items[ index ] === item ) {
					$text.val( suggestion.alt_text || '' ).trigger( 'focus' );
				}
			} )
			.catch( fail );
	}

	function open( count ) {
		if ( ! dialog ) {
			dialog = $( '<dialog class="mlab-mf-alt" aria-labelledby="mlab-mf-alt-title"></dialog>' ).append(
				$( '<div class="mlab-mf-alt-head"></div>' ).append(
					$( '<h2 id="mlab-mf-alt-title"></h2>' ).text( i18n.title ),
					$( '<span class="mlab-mf-alt-progress"></span>' ),
					$( '<button type="button" class="mlab-mf-inspector-close"></button>' ).attr( 'aria-label', i18n.close ).text( '×' ).on( 'click', function () {
						dialog.close();
					} )
				),
				$( '<div class="mlab-mf-alt-body"></div>' )
			).appendTo( document.body )[ 0 ];
			$body = $( dialog ).find( '.mlab-mf-alt-body' );
			dialog.addEventListener( 'close', function () {
				if ( saved ) {
					$( document ).trigger( 'mlab-media-folder-changed' );
				}
			} );
		}
		run++;
		items = [];
		index = 0;
		before = 0;
		more = true;
		saved = 0;
		busy = false;
		total = count || 0;
		dialog.querySelector( '.mlab-mf-alt-progress' ).textContent = '';
		dialog.showModal();
		show();
	}

	window.mlabMediaFolderAlt = open;
} )( jQuery, window.wp, window.mlabMediaFolderAltData );
