/**
 * Uploads a folder from the computer. Subfolders become media folders; the
 * files go through the normal WordPress upload, one after the other.
 */
( function ( $, wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.apiFetch ) {
		return;
	}

	var i18n = data.i18n;
	var busy = false;

	function text( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return template.replace( /%(?:(\d)\$)?[sd]/g, function ( match, position ) {
			return String( args[ position ? position - 1 : 0 ] );
		} );
	}

	function size( bytes ) {
		return bytes >= 1048576 ? Math.round( bytes / 1048576 ) + ' MB' : Math.max( 1, Math.round( bytes / 1024 ) ) + ' KB';
	}

	/**
	 * Sorts the files of a folder into uploads and files WordPress refuses.
	 *
	 * @param {Array} entries Rows with file and path ("Event/Photos/a.jpg").
	 * @return {Object} files, paths, bytes, types, large.
	 */
	function plan( entries ) {
		var result = { files: [], paths: [], bytes: 0, types: {}, large: [] };
		var paths = {};
		entries.forEach( function ( entry ) {
			var parts = entry.path.split( '/' );
			var name = parts.pop();
			var hidden = parts.concat( name ).some( function ( part ) {
				return '.' === part.charAt( 0 ) || '__MACOSX' === part;
			} );
			if ( hidden || /^(thumbs\.db|desktop\.ini)$/i.test( name ) ) {
				return;
			}
			var extension = ( name.match( /\.([^.]+)$/ ) || [ '', '' ] )[ 1 ].toLowerCase();
			if ( data.extensions.indexOf( extension ) === -1 ) {
				result.types[ extension ? '.' + extension : name ] = true;
				return;
			}
			if ( data.maxBytes && entry.file.size > data.maxBytes ) {
				result.large.push( entry.path );
				return;
			}
			paths[ parts.join( '/' ) ] = true;
			result.bytes += entry.file.size;
			result.files.push( { file: entry.file, path: entry.path, folder: parts.join( '/' ) } );
		} );
		result.paths = Object.keys( paths ).sort();
		result.types = Object.keys( result.types ).sort();
		return result;
	}

	/**
	 * Uploads one file.
	 *
	 * @param {Object} item   Row of plan().
	 * @param {number} folder Target folder, 0 for none.
	 * @return {Promise} Rejects with a message.
	 */
	function send( item, folder ) {
		var body = new window.FormData();
		body.append( 'action', 'upload-attachment' );
		body.append( '_wpnonce', data.nonce );
		body.append( 'name', item.file.name );
		if ( folder ) {
			body.append( data.param, folder );
		}
		body.append( 'async-upload', item.file, item.file.name );
		return window.fetch( data.url, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.catch( function () {
				return null;
			} )
			.then( function ( answer ) {
				if ( ! answer || ! answer.success ) {
					throw new Error( ( answer && answer.data && answer.data.message ) || i18n.uploadError );
				}
			} );
	}

	function button( label, primary, run ) {
		return $( '<button type="button" class="button"></button>' ).toggleClass( 'button-primary', primary ).text( label ).on( 'click', run );
	}

	function list( names ) {
		var $list = $( '<ul class="mlab-mf-upload-list"></ul>' );
		names.forEach( function ( name ) {
			$( '<li></li>' ).text( name ).appendTo( $list );
		} );
		return $list;
	}

	/**
	 * Dialog with preview, progress and result.
	 *
	 * @param {Promise} reading Resolves with the rows for plan().
	 */
	function open( reading ) {
		var tree = window.mlabMediaFolderTree;
		var stopped = false;
		var changed = false;
		var first = 0;
		var $title = $( '<h2 id="mlab-mf-upload-title" tabindex="-1"></h2>' ).text( i18n.title );
		var $body = $( '<div class="mlab-mf-rights-form"></div>' );
		var dialog = $( '<dialog class="mlab-mf-alt mlab-mf-rights mlab-mf-folder-upload" aria-labelledby="mlab-mf-upload-title"></dialog>' ).append(
			$( '<div class="mlab-mf-alt-head"></div>' ).append( $title ),
			$body
		).appendTo( document.body )[ 0 ];

		function actions() {
			return $( '<div class="mlab-mf-alt-actions"></div>' ).append( Array.prototype.slice.call( arguments ) );
		}

		function close() {
			dialog.close();
		}

		dialog.addEventListener( 'cancel', function ( event ) {
			if ( busy ) {
				// Escape must not hide a running upload.
				event.preventDefault();
			}
		} );
		dialog.addEventListener( 'close', function () {
			$( dialog ).remove();
			if ( changed ) {
				$( document ).trigger( 'mlab-media-folder-changed' );
			}
		} );

		function showPlan( todo ) {
			var $target = $( '<select id="mlab-mf-upload-target"></select>' ).append( $( '<option value="0"></option>' ).text( i18n.top ) );
			tree.folders().forEach( function ( folder ) {
				$( '<option></option>' ).val( folder.id ).text( new Array( folder.depth + 1 ).join( '\u00a0\u00a0\u00a0' ) + folder.name ).appendTo( $target );
			} );
			$target.val( String( tree.current() ) );

			$body.empty();
			if ( todo.files.length ) {
				$body.append(
					$( '<p></p>' ).append( $( '<strong></strong>' ).text( text( i18n.summary, todo.files.length, todo.paths.length, size( todo.bytes ) ) ) ),
					$( '<p></p>' ).append( $( '<label for="mlab-mf-upload-target"></label>' ).text( i18n.target ), $target, $( '<small></small>' ).text( i18n.hint ) )
				);
			} else {
				$body.append( $( '<p></p>' ).text( i18n.nothing ) );
			}
			if ( todo.types.length ) {
				$body.append( $( '<p></p>' ).text( text( i18n.types, todo.types.join( ', ' ) ) ) );
			}
			if ( todo.large.length ) {
				$body.append( $( '<p></p>' ).text( text( i18n.large, size( data.maxBytes ) ) ), list( todo.large ) );
			}
			var tooMany = todo.paths.length > data.maxPaths;
			if ( tooMany ) {
				$body.append( $( '<p class="mlab-mf-alt-status" role="alert"></p>' ).text( text( i18n.tooMany, data.maxPaths ) ) );
			}
			var $cancel = button( todo.files.length && ! tooMany ? i18n.cancel : i18n.close, false, close );
			$body.append( todo.files.length && ! tooMany ? actions( button( i18n.start, true, function () {
				start( todo, parseInt( $target.val(), 10 ) || 0 );
			} ), $cancel ) : actions( $cancel ) );
		}

		function start( todo, parent ) {
			busy = true;
			stopped = false;
			var $status = $( '<p role="status"></p>' ).text( i18n.reading );
			var $bar = $( '<progress value="0"></progress>' ).attr( { max: todo.files.length, 'aria-label': i18n.title } );
			$body.empty().append( $status, $bar, actions( button( i18n.stop, false, function () {
				stopped = true;
				$( this ).prop( 'disabled', true );
			} ) ) );

			wp.apiFetch( { path: data.restPath + '/folders/paths', method: 'POST', data: { parent: parent, paths: todo.paths } } )
				.then( function ( response ) {
					changed = true;
					first = response.folders[ todo.paths[ 0 ].split( '/' )[ 0 ] ] || first;
					var failed = [];
					var done = 0;
					return todo.files.reduce( function ( chain, item, index ) {
						return chain.then( function () {
							if ( stopped ) {
								failed.push( $.extend( { stopped: true }, item ) );
								return;
							}
							var folder = response.folders[ item.folder ];
							if ( ! folder ) {
								// Without its folder a file could become visible for others.
								failed.push( $.extend( {}, item, { reason: response.failed[ item.folder ] || i18n.noFolder } ) );
								return;
							}
							$status.text( text( i18n.progress, index + 1, todo.files.length, item.file.name ) );
							return send( item, folder )
								.then( function () {
									done++;
								} )
								.catch( function ( error ) {
									failed.push( $.extend( {}, item, { reason: error.message } ) );
								} )
								.then( function () {
									$bar.val( index + 1 );
								} );
						} );
					}, Promise.resolve() ).then( function () {
						finish( todo, parent, done, failed );
					} );
				} )
				.catch( function ( error ) {
					busy = false;
					$body.empty().append(
						$( '<p class="mlab-mf-alt-status" role="alert"></p>' ).text( ( error && error.message ) || i18n.noFolder ),
						actions( button( i18n.retry, true, function () {
							start( todo, parent );
						} ), button( i18n.close, false, close ) )
					);
				} );
		}

		function finish( todo, parent, done, failed ) {
			busy = false;
			$body.empty().append( $( '<p role="status"></p>' ).append( $( '<strong></strong>' ).text( text( i18n.done, done, todo.files.length ) ) ) );
			if ( failed.length ) {
				$body.append( $( '<p></p>' ).text( i18n.failed ), list( failed.map( function ( item ) {
					return item.path + ( item.reason ? ' – ' + item.reason : '' );
				} ) ) );
			}
			var $show = first ? button( i18n.show, ! failed.length, function () {
				changed = false;
				close();
				tree.show( first );
			} ) : '';
			var $retry = failed.length ? button( i18n.retry, true, function () {
				start( plan( failed ), parent );
			} ) : '';
			$body.append( actions( $retry, $show, button( i18n.close, false, close ) ) );
			$title.trigger( 'focus' );
		}

		$body.append( $( '<p role="status"></p>' ).text( i18n.reading ) );
		dialog.showModal();
		reading.then( function ( entries ) {
			showPlan( plan( entries ) );
		} ).catch( function () {
			showPlan( plan( [] ) );
		} );
	}

	/**
	 * Reads dropped folders with all subfolders.
	 *
	 * @param {Array} entries File system entries.
	 * @return {Promise} Rows with file and path.
	 */
	function readEntries( entries ) {
		var rows = [];
		function read( entry ) {
			return new Promise( function ( resolve, reject ) {
				if ( entry.isFile ) {
					entry.file( function ( file ) {
						rows.push( { file: file, path: entry.fullPath.replace( /^\//, '' ) } );
						resolve();
					}, reject );
					return;
				}
				var reader = entry.createReader();
				( function next() {
					// The browser returns at most 100 entries at a time.
					reader.readEntries( function ( found ) {
						if ( ! found.length ) {
							resolve();
							return;
						}
						Promise.all( found.map( read ) ).then( next, reject );
					}, reject );
				} )();
			} );
		}
		return Promise.all( entries.map( read ) ).then( function () {
			return rows;
		} );
	}

	$( function () {
		var $input = $( '<input type="file" multiple hidden>' );
		var $upload = $( '.mlab-mf-workspace-actions .mlab-mf-upload' ).first();
		// Phones cannot choose folders.
		if ( ! ( 'webkitdirectory' in $input[ 0 ] ) || ! $upload.length || ! window.mlabMediaFolderTree || window.matchMedia( '(hover: none) and (pointer: coarse)' ).matches ) {
			return;
		}
		$input[ 0 ].webkitdirectory = true;
		$input.on( 'change', function () {
			var rows = Array.prototype.map.call( $input[ 0 ].files, function ( file ) {
				return { file: file, path: file.webkitRelativePath || file.name };
			} );
			$input.val( '' );
			if ( rows.length ) {
				open( Promise.resolve( rows ) );
			}
		} );
		$upload.before( $( '<button type="button" class="button mlab-mf-upload-folder"></button>' ).text( i18n.open ).on( 'click', function () {
			$input.trigger( 'click' );
		} ), $input );

		// WordPress would upload the files of a dropped folder without the folders.
		document.addEventListener( 'drop', function ( event ) {
			var items = event.dataTransfer && event.dataTransfer.items ? Array.prototype.slice.call( event.dataTransfer.items ) : [];
			var entries = items.map( function ( item ) {
				return item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
			} ).filter( Boolean );
			if ( ! entries.length || ! entries.every( function ( entry ) {
				return entry.isDirectory;
			} ) ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			var frame = window.mlabMediaFolderFrame && window.mlabMediaFolderFrame();
			if ( frame && frame.uploader && frame.uploader.hide ) {
				frame.uploader.hide();
			}
			if ( ! busy && ! document.querySelector( '.mlab-mf-folder-upload' ) ) {
				open( readEntries( entries ) );
			}
		}, true );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( busy ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	} );

	// For tests.
	window.mlabMediaFolderUploadPlan = plan;
} )( jQuery, window.wp, window.mlabMediaFolderUpload );
