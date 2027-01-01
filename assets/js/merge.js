/**
 * Dialog for merging files with the same content.
 */
( function ( $, wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.apiFetch ) {
		return;
	}

	var i18n = data.i18n;
	var root = data.restPath + '/merge';

	function text( template ) {
		var values = Array.prototype.slice.call( arguments, 1 );
		return template.replace( /%(?:(\d)\$)?[sd]/g, function ( match, index ) {
			return index ? values[ index - 1 ] : values.shift();
		} );
	}

	function button( label, primary ) {
		return $( '<button type="button" class="button"></button>' ).toggleClass( 'button-primary', !! primary ).text( label );
	}

	function message( error ) {
		return error && error.message ? error.message : i18n.error;
	}

	function links( places ) {
		return $( '<ul></ul>' ).append( places.map( function ( place ) {
			return $( '<li></li>' ).append( place.url ? $( '<a target="_blank" rel="noopener"></a>' ).attr( 'href', place.url ).text( place.label ) : document.createTextNode( place.label ) );
		} ) );
	}

	/**
	 * @param {Function} done Called after closing if something changed.
	 */
	window.mlabMediaFolderMerge = function ( done ) {
		var changed = false;
		var busy = false;
		var $body = $( '<div class="mlab-mf-merge-body"></div>' );
		var $status = $( '<p class="mlab-mf-alt-status" role="status" tabindex="-1"></p>' );
		var $close = button( i18n.close );
		var dialog = $( '<dialog class="mlab-mf-alt mlab-mf-merge" aria-labelledby="mlab-mf-merge-title"></dialog>' ).append(
			$( '<div class="mlab-mf-alt-head"></div>' ).append( $( '<h2 id="mlab-mf-merge-title"></h2>' ).text( i18n.title ) ),
			$( '<p></p>' ).text( i18n.intro ),
			$status,
			$body,
			$( '<div class="mlab-mf-alt-actions"></div>' ).append( $close )
		).appendTo( document.body )[ 0 ];

		dialog.addEventListener( 'cancel', function ( event ) {
			if ( busy ) {
				event.preventDefault();
			}
		} );
		dialog.addEventListener( 'keydown', function ( event ) {
			// Chrome closes a dialog on the second Escape, whatever "cancel" says.
			if ( busy && 'Escape' === event.key ) {
				event.preventDefault();
			}
		} );
		dialog.addEventListener( 'close', function () {
			$( dialog ).remove();
			if ( changed ) {
				done();
			}
		} );
		$close.on( 'click', function () {
			dialog.close();
		} );

		function work( on ) {
			busy = on;
			$( dialog ).find( 'button, input' ).prop( 'disabled', on );
		}

		function say( words ) {
			$status.text( words );
		}

		function group( files, index ) {
			var $group = $( '<fieldset class="mlab-mf-merge-group"></fieldset>' ).append( $( '<legend></legend>' ).text( i18n.keep ) );
			var $plan = $( '<div class="mlab-mf-merge-plan" aria-live="polite"></div>' );
			var $check = button( i18n.check );
			var best = files.slice().sort( function ( a, b ) {
				return b.uses - a.uses || a.id - b.id;
			} )[ 0 ];

			files.forEach( function ( file ) {
				$group.append( $( '<label></label>' ).append(
					$( '<input type="radio">' ).attr( { name: 'mlab-mf-merge-' + index, value: file.id } ).prop( 'checked', file === best ),
					$( '<img alt="" width="48" height="48" loading="lazy">' ).attr( 'src', file.thumb ),
					$( '<span></span>' ).append(
						$( '<strong></strong>' ).text( file.title || file.file ),
						$( '<small></small>' ).text( [ file.file, file.folder, file.date, file.uses ? text( i18n.uses, file.uses ) : i18n.unused ].filter( Boolean ).join( ' · ' ) )
					)
				) );
			} );
			$group.on( 'change', 'input', function () {
				$plan.empty();
				$check.show();
			} );
			$check.on( 'click', function () {
				preview( files, Number( $group.find( 'input:checked' ).val() ), $plan, $check );
			} );
			return $group.append( $check, $plan );
		}

		function preview( files, original, $plan, $check ) {
			var copies = files.filter( function ( file ) {
				return file.id !== original;
			} );
			work( true );
			$plan.text( i18n.checking );
			copies.reduce( function ( before, copy ) {
				return before.then( function ( results ) {
					return wp.apiFetch( { path: root + '/preview', method: 'POST', data: { original: original, copy: copy.id } } ).then( function ( plan ) {
						return results.concat( [ { copy: copy, plan: plan } ] );
					} );
				} );
			}, Promise.resolve( [] ) ).then( function ( results ) {
				work( false );
				draw( results, original, $plan, $check );
				( $check.is( ':visible' ) ? $check : $plan.find( '.button-primary' ) ).trigger( 'focus' );
			} ).catch( function ( error ) {
				work( false );
				$plan.text( message( error ) );
				$check.trigger( 'focus' );
			} );
		}

		function draw( results, original, $plan, $check ) {
			var ready = results.filter( function ( result ) {
				return ! result.plan.problems.length;
			} );
			$plan.empty();
			results.forEach( function ( result ) {
				var name = result.copy.title || result.copy.file;
				if ( result.plan.problems.length ) {
					$plan.append( $( '<p class="is-problem"></p>' ).text( text( i18n.stays, name ) ), links( result.plan.problems.map( function ( problem ) {
						return { label: problem };
					} ) ) );
				} else if ( result.plan.places.length ) {
					$plan.append( $( '<p></p>' ).text( text( i18n.changes, name, result.plan.places.length ) ), links( result.plan.places ) );
				} else {
					$plan.append( $( '<p></p>' ).text( text( i18n.nothing, name ) ) );
				}
			} );
			if ( ! ready.length ) {
				return;
			}
			$check.hide();
			$plan.append( $( '<p></p>' ).text( data.trash ? text( i18n.toTrash, data.days ) : i18n.noTrash ), button( text( i18n.merge, ready.length ), true ).on( 'click', function () {
				apply( ready, original );
			} ) );
		}

		function apply( ready, original ) {
			var count = 0;
			work( true );
			say( i18n.merging );
			ready.reduce( function ( before, result ) {
				return before.then( function () {
					return wp.apiFetch( { path: root, method: 'POST', data: { original: original, copy: result.copy.id } } ).then( function () {
						changed = true;
						count++;
					} );
				} );
			}, Promise.resolve() ).then( function () {
				return load( text( i18n.merged, count ) );
			} ).catch( function ( error ) {
				return load( ( count ? text( i18n.merged, count ) + ' ' : '' ) + message( error ) );
			} );
		}

		function history( merges ) {
			if ( ! merges.length ) {
				return $();
			}
			return $( '<section></section>' ).append( $( '<h3></h3>' ).text( i18n.last ), $( '<ul class="mlab-mf-merge-last"></ul>' ).append( merges.map( function ( merge ) {
				return $( '<li></li>' ).append(
					$( '<span></span>' ).text( text( merge.aborted ? i18n.aborted : i18n.entry, merge.name, merge.date, merge.places ) ),
					button( i18n.undo ).on( 'click', function () {
						work( true );
						wp.apiFetch( { path: root + '/' + merge.id + '/undo', method: 'POST' } ).then( function ( response ) {
							changed = true;
							return load( response.changed.length ? text( i18n.undoneBut, response.changed.join( ', ' ) ) : i18n.undone );
						} ).catch( function ( error ) {
							return load( message( error ) );
						} );
					} )
				);
			} ) ) );
		}

		function load( words ) {
			return wp.apiFetch( { path: root } ).then( function ( response ) {
				data.trash = response.trash;
				$body.empty();
				if ( ! response.ready ) {
					$body.append( $( '<p></p>' ).text( i18n.notReady ) );
				} else if ( ! response.groups.length ) {
					$body.append( $( '<p></p>' ).text( i18n.none ) );
				}
				$body.append( response.ready ? response.groups.map( group ) : [], response.more ? $( '<p></p>' ).text( i18n.more ) : [], history( response.merges ) );
				work( false );
				say( words || '' );
				if ( words ) {
					$status.trigger( 'focus' );
				}
			} ).catch( function ( error ) {
				$body.empty();
				work( false );
				say( words ? words + ' ' + message( error ) : message( error ) );
			} );
		}

		dialog.showModal();
		$body.text( i18n.loading );
		load();
	};
} )( jQuery, window.wp, window.mlabMediaFolderMergeData );
