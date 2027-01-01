/**
 * Delete preview: shows where files are used, then lets WordPress delete them.
 */
( function ( $, wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.apiFetch || window.mlabMediaFolderDelete ) {
		return;
	}

	var i18n = data.i18n;
	var dialog;
	var $title;
	var $body;
	var run = 0;
	var passing = false;
	var dismissed = null;

	function text( template ) {
		var values = Array.prototype.slice.call( arguments, 1 );
		return values.reduce( function ( result, value, index ) {
			return result.replace( '%' + ( index + 1 ) + '$d', value ).replace( '%d', value );
		}, template );
	}

	function button( label, className, action ) {
		return $( '<button type="button" class="button"></button>' ).addClass( className ).text( label ).on( 'click', action );
	}

	function close() {
		run++;
		if ( dialog && dialog.open ) {
			dialog.close();
		}
	}

	/**
	 * Closes the dialog without deleting anything.
	 */
	function dismiss() {
		var done = dismissed;
		dismissed = null;
		close();
		if ( done ) {
			done();
		}
	}

	function show( title, content ) {
		if ( ! dialog ) {
			$title = $( '<h2 id="mlab-mf-delete-title" tabindex="-1"></h2>' );
			$body = $( '<div class="mlab-mf-alt-body"></div>' );
			dialog = $( '<dialog class="mlab-mf-alt mlab-mf-delete" aria-labelledby="mlab-mf-delete-title"></dialog>' ).append(
				$( '<div class="mlab-mf-alt-head"></div>' ).append(
					$title,
					button( '×', 'mlab-mf-inspector-close', dismiss ).removeClass( 'button' ).attr( 'aria-label', i18n.close )
				),
				$body
			).appendTo( document.body )[ 0 ];
			dialog.addEventListener( 'cancel', function ( event ) {
				event.preventDefault();
				dismiss();
			} );
			// The media window behind must not react to keys of this dialog.
			dialog.addEventListener( 'keydown', function ( event ) {
				event.stopPropagation();
			} );
		}
		$title.text( title );
		$body.empty().append( content );
		dialog.removeAttribute( 'aria-hidden' );
		if ( ! dialog.open ) {
			dialog.showModal();
		}
		$title.trigger( 'focus' );
	}

	/**
	 * Runs the WordPress action. The user has already decided, so its own
	 * question is answered for the length of this one call.
	 *
	 * @param {Function} action Action.
	 */
	function pass( action ) {
		var ask = window.confirm;
		window.confirm = function () {
			return true;
		};
		passing = true;
		try {
			action();
		} finally {
			passing = false;
			window.confirm = ask;
		}
	}

	function request( path, ids, trash ) {
		var parts = [];
		for ( var i = 0; i < ids.length; i += data.max ) {
			parts.push( ids.slice( i, i + data.max ) );
		}
		return Promise.all( ( parts.length ? parts : [ [] ] ).map( function ( part ) {
			return wp.apiFetch( { path: data.restPath + path, method: 'POST', data: { ids: part, trash: !! trash } } );
		} ) );
	}

	function merge( answers ) {
		return answers.reduce( function ( all, answer ) {
			all.count += answer.count;
			all.used = all.used.concat( answer.used );
			all.items = all.items.concat( answer.items );
			return all;
		} );
	}

	function places( item ) {
		var $list = $( '<ul></ul>' );
		item.places.forEach( function ( place ) {
			$( '<li></li>' ).append(
				place.url ? $( '<a target="_blank" rel="noopener"></a>' ).attr( 'href', place.url ).text( place.label ) : document.createTextNode( place.label )
			).appendTo( $list );
		} );
		if ( item.more ) {
			$( '<li></li>' ).text( text( i18n.more, item.more ) ).appendTo( $list );
		}
		return $list;
	}

	/**
	 * Checks files and asks before they are deleted.
	 *
	 * @param {Object}   job           What to delete.
	 * @param {number[]} job.ids       Attachment IDs.
	 * @param {boolean}  job.final     Deleted for good instead of moved to the trash.
	 * @param {boolean}  [job.trash]   All files in the trash, ids is empty.
	 * @param {Function} job.run       Deletes the files.
	 * @param {Function} [job.same]    Whether the selection is still the same.
	 * @param {Function} [job.only]    Limits the selection to the given IDs.
	 * @param {Function} [job.cancel]  Called when nothing is deleted.
	 */
	function preview( job ) {
		var current = ++run;
		dismissed = job.cancel || null;
		var many = job.trash || job.ids.length !== 1;
		var title = many ? ( job.ids.length ? text( i18n.titleMany, job.ids.length ) : i18n.checking ) : i18n.titleOne;
		var wait = window.setTimeout( function () {
			if ( current === run ) {
				show( title, $( '<p role="status"></p>' ).append( '<span class="spinner is-active"></span>', document.createTextNode( i18n.checking ) ) );
			}
		}, 300 );

		function stopped() {
			return current !== run;
		}

		function fail( message ) {
			show( title, [
				$( '<p role="alert"></p>' ).text( message ),
				$( '<div class="mlab-mf-alt-actions"></div>' ).append(
					button( i18n.retry, 'button-primary', function () {
						preview( job );
					} ),
					button( i18n.cancel, '', dismiss )
				),
			] );
		}

		function start( ids, used ) {
			if ( job.same && ! job.same() ) {
				fail( i18n.changed );
				return;
			}
			$body.find( 'button' ).prop( 'disabled', true );
			( used.length && job.final ? request( '/usage/confirm', job.trash ? [] : used, job.trash ) : Promise.resolve() ).then( function () {
				if ( stopped() ) {
					return;
				}
				close();
				if ( ids && job.only ) {
					job.only( ids );
				}
				pass( job.run );
			} ).catch( function ( error ) {
				fail( error && error.message ? error.message : i18n.error );
			} );
		}

		request( '/usage/check', job.ids, job.trash ).then( merge ).then( function ( result ) {
			window.clearTimeout( wait );
			if ( stopped() ) {
				return;
			}
			if ( ! many && ! job.final && ! result.used.length && result.complete ) {
				// Nothing to decide: the file can be restored and is not used.
				close();
				pass( job.run );
				return;
			}

			var free = job.ids.filter( function ( id ) {
				return result.used.indexOf( id ) < 0;
			} );
			var count = job.trash ? result.count : job.ids.length;
			var unused = job.trash ? result.count - result.used.length : free.length;
			var content = [];
			title = count === 1 ? i18n.titleOne : text( i18n.titleMany, count );

			if ( result.used.length ) {
				var $files = $( '<ul class="mlab-mf-delete-files"></ul>' );
				result.items.forEach( function ( item ) {
					$( '<li></li>' ).append(
						item.thumbnail ? $( '<img alt="" width="40" height="40">' ).attr( 'src', item.thumbnail ) : $( '<span class="dashicons dashicons-media-default" aria-hidden="true"></span>' ),
						$( '<div></div>' ).append( $( '<strong></strong>' ).text( item.name ), places( item ) )
					).appendTo( $files );
				} );
				if ( result.used.length > result.items.length ) {
					$( '<li></li>' ).text( text( i18n.more, result.used.length - result.items.length ) ).appendTo( $files );
				}
				content.push( $( '<div class="mlab-mf-delete-used"></div>' ).append(
					$( '<p></p>' ).append( $( '<strong></strong>' ).text( result.used.length === 1 && count === 1 ? i18n.usedOne : text( i18n.usedMany, result.used.length ) ) ),
					$files
				) );
			}
			if ( unused ) {
				content.push( $( '<p></p>' ).text( count === 1 ? i18n.freeOne : text( i18n.freeMany, unused ) ) );
			}
			if ( ! result.complete ) {
				content.push( $( '<p class="mlab-mf-delete-warning"></p>' ).text( text( i18n.incomplete, result.checked, result.total ) ) );
			}
			content.push(
				$( '<p></p>' ).text( job.final ? i18n.final : i18n.toTrash ),
				$( '<p class="mlab-mf-alt-hint"></p>' ).text( i18n.limits )
			);

			var label = job.final ? ( result.used.length ? i18n.deleteUsed : i18n[ 'delete' ] ) : ( result.used.length ? i18n.trashUsed : i18n.trash );
			var $actions = $( '<div class="mlab-mf-alt-actions"></div>' );
			if ( result.used.length && free.length && job.only ) {
				$actions.append( button( text( i18n.onlyFree, free.length ), 'button-primary', function () {
					start( free, [] );
				} ) );
			}
			$actions.append(
				button( label, result.used.length || job.final ? 'mlab-mf-delete-go' : 'button-primary', function () {
					start( null, result.used );
				} ),
				button( i18n.cancel, '', dismiss )
			);
			content.push( $actions );
			show( title, content );
		} ).catch( function ( error ) {
			window.clearTimeout( wait );
			if ( ! stopped() ) {
				fail( error && error.message ? error.message : i18n.error );
			}
		} );
	}

	/* ---------- details of one file (library and media window) ---------- */

	function patchDetails() {
		var details = wp.media && wp.media.view && wp.media.view.Attachment && wp.media.view.Attachment.Details;
		if ( ! details || details.prototype.mlabDelete ) {
			return;
		}
		details.prototype.mlabDelete = true;
		var toTrash = details.prototype.trashAttachment;
		[ 'deleteAttachment', 'trashAttachment' ].forEach( function ( name ) {
			var core = details.prototype[ name ];
			details.prototype[ name ] = function ( event ) {
				var view = this;
				var final = ! data.trash || 'trash' === view.model.get( 'status' );
				event.preventDefault();
				preview( {
					ids: [ view.model.get( 'id' ) ],
					final: final,
					run: function () {
						// The trash of the grid only lists files that were moved there this way.
						( final ? core : toTrash ).call( view, event );
					},
				} );
			};
		} );
	}

	/* ---------- bulk actions and links ---------- */

	function gridSelection() {
		// wp.media.frame is the details window once a file was opened.
		var frame = window.mlabMediaFolderFrame ? window.mlabMediaFolderFrame() : wp.media && wp.media.frame;
		return frame && frame.state && frame.state() ? frame.state().get( 'selection' ) : null;
	}

	function again( element ) {
		return function () {
			element.click();
		};
	}

	function gridJob( element ) {
		var selection = gridSelection();
		if ( ! selection || ! selection.length ) {
			return null;
		}
		var permanent = $( element ).hasClass( 'delete-selected-permanently-button' );
		if ( ! permanent && data.trash && 'trash' === selection.at( 0 ).get( 'status' ) ) {
			return null; // Restores files.
		}
		var ids = selection.pluck( 'id' );
		return {
			ids: ids,
			final: permanent || ! data.trash,
			same: function () {
				return selection.pluck( 'id' ).join() === ids.join();
			},
			only: function ( keep ) {
				selection.remove( selection.filter( function ( model ) {
					return keep.indexOf( model.get( 'id' ) ) < 0;
				} ) );
			},
			run: again( element ),
		};
	}

	function listJob( element ) {
		var form = element.form;
		var select = form && form.querySelector( 'doaction2' === element.id ? '#bulk-action-selector-bottom' : '#bulk-action-selector-top' );
		if ( ! select || [ 'trash', 'delete' ].indexOf( select.value ) < 0 ) {
			return null;
		}
		function boxes() {
			return Array.prototype.slice.call( form.querySelectorAll( 'input[name="media[]"]:checked' ) );
		}
		function values() {
			return boxes().map( function ( box ) {
				return parseInt( box.value, 10 );
			} );
		}
		var ids = values();
		var action = select.value;
		return ids.length ? {
			ids: ids,
			final: 'delete' === action || ! data.trash,
			same: function () {
				return select.value === action && values().join() === ids.join();
			},
			only: function ( keep ) {
				boxes().forEach( function ( box ) {
					box.checked = keep.indexOf( parseInt( box.value, 10 ) ) >= 0;
				} );
			},
			run: again( element ),
		} : null;
	}

	function linkJob( element ) {
		var url = new URL( element.href, window.location.href );
		var action = url.searchParams.get( 'action' );
		var id = parseInt( url.searchParams.get( 'post' ), 10 );
		// The edit screen links to "delete", but the plugin moves the file to the trash.
		var final = ! data.trash || ( 'delete' === action && ! ( data.relabel && ! document.body.classList.contains( 'upload-php' ) ) );
		return id && ( 'trash' === action || 'delete' === action ) ? { ids: [ id ], final: final, run: again( element ) } : null;
	}

	document.addEventListener( 'click', function ( event ) {
		if ( passing || ! event.target.closest || event.button ) {
			return;
		}
		var element;
		var job = null;
		if ( ( element = event.target.closest( '.delete-selected-button, .delete-selected-permanently-button' ) ) ) {
			job = gridJob( element );
		} else if ( document.body.classList.contains( 'upload-php' ) && ( element = event.target.closest( '#doaction, #doaction2' ) ) ) {
			job = listJob( element );
		} else if ( document.body.classList.contains( 'upload-php' ) && ( element = event.target.closest( '#delete_all, #delete_all2' ) ) ) {
			job = { ids: [], trash: true, final: true, run: again( element ) };
		} else if ( document.body.matches( '.upload-php, .post-type-attachment' ) && ( element = event.target.closest( 'a.submitdelete' ) ) ) {
			job = linkJob( element );
		}
		if ( job ) {
			event.preventDefault();
			event.stopImmediatePropagation();
			preview( job );
		}
	}, true );

	patchDetails();
	$( patchDetails );

	// WordPress prints "Delete permanently" on buttons that now lead to the trash.
	if ( data.relabel ) {
		$( function () {
			$( '.post-type-attachment #delete-action .submitdelete' ).text( i18n.trash ).removeAttr( 'onclick' );
		} );
		$( '#tmpl-attachment-details, #tmpl-attachment-details-two-column' ).each( function () {
			this.textContent = this.textContent.replace( /(<button[^>]*class="[^"]*\bdelete-attachment\b[^"]*"[^>]*>)([^<]*)(<\/button>)/, function ( all, open, label, end ) {
				return '<# if ( "trash" === data.status ) { #><button type="button" class="button-link untrash-attachment">' + i18n.restore + '</button> ' + all + '<# } else { #>' + open + i18n.trash + end + '<# } #>';
			} );
		} );
	}

	window.mlabMediaFolderDelete = preview;
} )( jQuery, window.wp, window.mlabMediaFolderDeleteData );
