( function ( $, wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.apiFetch ) {
		return;
	}

	var $workspace;
	var $search;
	var $results;
	var $inspector;
	var timer;
	var inspectorMode = false;
	var inspectRequest = 0;
	var inspectedId = 0;

	function gridFrame() {
		return window.mlabMediaFolderFrame ? window.mlabMediaFolderFrame() : null;
	}

	function escapeHtml( value ) {
		return $( '<div>' ).text( value == null ? '' : String( value ) ).html();
	}

	function closeResults() {
		if ( $results ) {
			$results.attr( 'hidden', true ).empty();
		}
	}

	function search() {
		var q = $.trim( $search.val() );
		if ( q.length < 2 ) {
			closeResults();
			return;
		}

		wp.apiFetch( { path: data.restPath + '/search?q=' + encodeURIComponent( q ) } )
			.then( function ( response ) {
				$results.empty().removeAttr( 'hidden' );

				if ( response.folders && response.folders.length ) {
					$results.append( '<div class="mlab-mf-search-group">' + escapeHtml( data.workspaceI18n.folders ) + '</div>' );
					response.folders.forEach( function ( folder ) {
						$( '<button type="button" class="mlab-mf-search-result is-folder"></button>' )
							.attr( 'data-folder', folder.id )
							.append( '<span class="dashicons dashicons-category" aria-hidden="true"></span>' )
							.append( $( '<span class="mlab-mf-search-result-copy"></span>' ).append( $( '<strong></strong>' ).text( folder.name ), $( '<small></small>' ).text( folder.path ) ) )
							.appendTo( $results );
					} );
				}

				if ( response.media && response.media.length ) {
					$results.append( '<div class="mlab-mf-search-group">' + escapeHtml( data.workspaceI18n.media ) + '</div>' );
					response.media.forEach( function ( item ) {
						var $button = $( '<button type="button" class="mlab-mf-search-result is-media"></button>' ).attr( 'data-attachment', item.id );
						if ( item.thumbnail ) {
							$button.append( $( '<img alt="">' ).attr( 'src', item.thumbnail ) );
						} else {
							$button.append( '<span class="mlab-mf-search-placeholder dashicons dashicons-format-image" aria-hidden="true"></span>' );
						}
						$button.append(
							$( '<span class="mlab-mf-search-result-copy"></span>' )
								.append( $( '<strong></strong>' ).text( item.title || item.filename ) )
								.append( $( '<small></small>' ).text( [ item.filename, item.folder ].filter( Boolean ).join( ' · ' ) ) )
						);
						$button.appendTo( $results );
					} );
				}

				if ( ! $results.children().length ) {
					$results.append( $( '<p class="mlab-mf-search-empty"></p>' ).text( data.workspaceI18n.noResults ) );
				}
			} )
			.catch( function () {
				closeResults();
			} );
	}

	function openFolder( id ) {
		var url = new URL( window.location.href );
		url.searchParams.set( data.param, String( id ) );
		url.searchParams.delete( 'paged' );
		window.location.href = url.toString();
	}

	function healthPill( label, active, tone ) {
		if ( ! active ) {
			return '';
		}
		return '<span class="mlab-mf-health-pill ' + ( tone || '' ) + '">' + escapeHtml( label ) + '</span>';
	}

	function rightsText( rights ) {
		return [ rights.credit, rights.license, rights.label ? data.workspaceI18n.usableUntil.replace( '%s', rights.label ) : '' ].filter( Boolean ).join( ' · ' ) || '—';
	}

	function renderInspector( item ) {
		var size = item.size ? Math.round( item.size / 1024 ) + ' KB' : '—';
		var tags = item.tags && item.tags.length ? item.tags.map( escapeHtml ).join( ' · ' ) : '—';

		$inspector.html(
			'<div class="mlab-mf-inspector-head"><div><span class="mlab-mf-kicker">' + escapeHtml( data.workspaceI18n.inspector ) + '</span><h2>' + escapeHtml( item.title || item.filename ) + '</h2></div><button type="button" class="mlab-mf-inspector-close" aria-label="' + escapeHtml( data.workspaceI18n.close ) + '">×</button></div>' +
			'<dl class="mlab-mf-inspector-meta">' +
				'<div><dt>' + escapeHtml( data.workspaceI18n.filename ) + '</dt><dd>' + escapeHtml( item.filename ) + '</dd></div>' +
				'<div><dt>' + escapeHtml( data.workspaceI18n.folder ) + '</dt><dd>' + escapeHtml( item.folder || data.workspaceI18n.unfiled ) + '</dd></div>' +
				'<div><dt>' + escapeHtml( data.workspaceI18n.author ) + '</dt><dd>' + escapeHtml( item.author || '—' ) + '</dd></div>' +
				'<div><dt>' + escapeHtml( data.workspaceI18n.usage ) + '</dt><dd>' + escapeHtml( item.usage && item.usage.length ? item.usage.join( ' · ' ) : '—' ) + '</dd></div>' +
				'<div><dt>' + escapeHtml( data.workspaceI18n.size ) + '</dt><dd>' + escapeHtml( size ) + '</dd></div>' +
				'<div><dt>' + escapeHtml( data.workspaceI18n.altText ) + '</dt><dd>' + escapeHtml( item.alt_text || ( item.decorative ? data.workspaceI18n.decorative : '—' ) ) + '</dd></div>' +
				( item.rights ? '<div><dt>' + escapeHtml( data.workspaceI18n.rights ) + '</dt><dd>' + escapeHtml( rightsText( item.rights ) ) + '<br><button type="button" class="button-link mlab-mf-rights-edit">' + escapeHtml( data.workspaceI18n.rightsEdit ) + '</button></dd></div>' : '' ) +
				'<div><dt>' + escapeHtml( data.workspaceI18n.tags ) + '</dt><dd>' + tags + '</dd></div>' +
			'</dl>' +
			'<div class="mlab-mf-inspector-health">' +
				healthPill( data.workspaceI18n.duplicate, item.health.duplicate, 'is-warn' ) +
				healthPill( data.workspaceI18n.missing, item.health.missing, 'is-bad' ) +
				healthPill( data.workspaceI18n.expired, item.rights && 'expired' === item.rights.state, 'is-bad' ) +
				healthPill( data.workspaceI18n.expiresSoon, item.rights && 'soon' === item.rights.state, 'is-warn' ) +
				healthPill( data.workspaceI18n.noAlt, item.health.no_alt, 'is-warn' ) +
			'</div>' +
			( item.ai.available ? '<div class="mlab-mf-ai-box"><strong>' + escapeHtml( data.workspaceI18n.aiMetadata ) + '</strong><p>' + escapeHtml( item.ai.key ? data.workspaceI18n.aiReady : data.workspaceI18n.aiNeedsKey ) + '</p><button type="button" class="button mlab-mf-ai-suggest" data-id="' + item.id + '"' + ( item.ai.key ? '' : ' disabled' ) + '>' + escapeHtml( data.workspaceI18n.generate ) + '</button><div class="mlab-mf-ai-output"></div></div>' : '' )
		).addClass( 'is-open' ).removeAttr( 'hidden' );
		$inspector.find( '.mlab-mf-inspector-meta' ).before( editLink( item.id ) );
		$inspector.find( '.mlab-mf-rights-edit' ).on( 'click', function () {
			window.mlabMediaFolderRights( [ item.id ], item.rights, function () {
				$( document ).trigger( 'mlab-media-folder:changed' );
				inspect( item.id );
			} );
		} );
		$inspector.find( '.mlab-mf-inspector-edit' ).after( favoriteButton( item ) );
		if ( item.replace ) {
			$inspector.find( '.mlab-mf-inspector-edit' ).after( replaceBox( item ) );
		}
		$( 'body' ).addClass( 'mlab-mf-inspector-open' );
	}

	/**
	 * Link to the native details, where alt text, title and deletion live.
	 *
	 * @param {number} id Attachment ID.
	 * @return {jQuery} Link.
	 */
	function editLink( id ) {
		return $( '<a class="button button-primary mlab-mf-inspector-edit"></a>' )
			.attr( { href: data.itemUrl + id, 'data-id': id } )
			.text( data.workspaceI18n.edit );
	}

	/**
	 * Star for the personal favourites.
	 *
	 * @param {Object} item Attachment data.
	 * @return {jQuery} Button.
	 */
	function favoriteButton( item ) {
		var $button = $( '<button type="button" class="button mlab-mf-favorite"></button>' );
		function draw() {
			$button.empty().append(
				$( '<span class="dashicons" aria-hidden="true"></span>' ).addClass( item.favorite ? 'dashicons-star-filled' : 'dashicons-star-empty' ),
				document.createTextNode( item.favorite ? data.workspaceI18n.favoriteOff : data.workspaceI18n.favoriteAdd )
			);
		}
		draw();
		return $button.on( 'click', function () {
			$button.prop( 'disabled', true );
			wp.apiFetch( { path: data.restPath + '/favorites/' + item.id, method: 'POST', data: { on: ! item.favorite } } )
				.then( function ( response ) {
					item.favorite = response.favorite;
					draw();
					$( document ).trigger( 'mlab-media-folder-favorites', [ response.count ] );
				} )
				.catch( function ( error ) {
					window.alert( error && error.message ? error.message : data.workspaceI18n.error );
				} )
				.then( function () {
					$button.prop( 'disabled', false ).trigger( 'focus' );
				} );
		} );
	}

	/**
	 * "Replace file": choose, check, confirm.
	 *
	 * @param {Object} item Attachment data.
	 * @return {jQuery} Button, file field and confirmation.
	 */
	function replaceBox( item ) {
		var text = data.workspaceI18n;
		var $confirm = $( '<div class="mlab-mf-replace" hidden></div>' );
		var $file = $( '<input type="file" hidden>' ).attr( 'accept', item.replace );
		var $button = $( '<button type="button" class="button mlab-mf-replace-open"></button>' ).text( text.replace ).on( 'click', function () {
			$file.trigger( 'click' );
		} );

		$file.on( 'change', function () {
			var file = $file[ 0 ].files[ 0 ];
			if ( ! file ) {
				return;
			}
			var url = 0 === file.type.indexOf( 'image/' ) ? window.URL.createObjectURL( file ) : '';
			var $status = $( '<p class="mlab-mf-replace-status" role="status"></p>' );
			var $now = $( '<button type="button" class="button button-primary"></button>' ).text( text.replaceNow );
			var $cancel = $( '<button type="button" class="button"></button>' ).text( text.cancel );

			function close() {
				if ( url ) {
					window.URL.revokeObjectURL( url );
				}
				$file.val( '' );
				$confirm.prop( 'hidden', true ).empty();
				$button.prop( 'hidden', false );
			}
			$cancel.on( 'click', close );
			$now.on( 'click', function () {
				var body = new window.FormData();
				body.append( 'file', file );
				$now.add( $cancel ).prop( 'disabled', true );
				$status.text( text.replacing );
				wp.apiFetch( { path: data.restPath + '/replace/' + item.id, method: 'POST', body: body } )
					.then( function ( response ) {
						close();
						if ( inspectedId === item.id ) {
							renderInspector( response );
							$inspector.find( '.mlab-mf-inspector-meta' ).before( $( '<p class="mlab-mf-replace-status" role="status"></p>' ).text( text.replaced ) );
						}
						$( document ).trigger( 'mlab-media-folder-changed' );
					} )
					.catch( function ( error ) {
						$now.add( $cancel ).prop( 'disabled', false );
						$status.text( error && error.message ? error.message : text.error );
					} );
			} );

			$button.prop( 'hidden', true );
			$confirm.empty().append(
				url ? $( '<img alt="">' ).attr( 'src', url ) : '',
				$( '<p></p>' ).append( $( '<strong></strong>' ).text( text.newFile + ': ' ), document.createTextNode( file.name + ' · ' + Math.round( file.size / 1024 ) + ' KB' ) ),
				$( '<p></p>' ).text( text.replaceInfo ),
				$status,
				$( '<div class="mlab-mf-replace-actions"></div>' ).append( $now, $cancel )
			).prop( 'hidden', false );
			$now.trigger( 'focus' );
		} );
		return $button.add( $file ).add( $confirm );
	}

	/**
	 * Inspector with a heading, a close button and one line of text.
	 *
	 * @param {string} text Text.
	 */
	function renderMessage( text ) {
		$inspector.removeClass( 'is-loading' ).empty().append(
			$( '<div class="mlab-mf-inspector-head"></div>' ).append(
				$( '<div></div>' ).append(
					$( '<span class="mlab-mf-kicker"></span>' ).text( data.workspaceI18n.selection ),
					$( '<h2></h2>' ).text( data.workspaceI18n.inspector )
				),
				$( '<button type="button" class="mlab-mf-inspector-close"></button>' ).attr( 'aria-label', data.workspaceI18n.close ).text( '×' )
			),
			$( '<p class="mlab-mf-inspector-empty"></p>' ).text( text )
		).addClass( 'is-open' ).removeAttr( 'hidden' );
		$( 'body' ).addClass( 'mlab-mf-inspector-open' );
	}

	function inspect( id ) {
		var request = ++inspectRequest;
		inspectorMode = true;
		inspectedId = id;
		closeResults();
		$inspector.removeAttr( 'hidden' ).addClass( 'is-loading' ).html( '<span class="spinner is-active"></span>' );
		wp.apiFetch( { path: data.restPath + '/attachment/' + id } )
			.then( function ( response ) {
				// A newer click or the close button wins over a late answer.
				if ( request !== inspectRequest ) {
					return;
				}
				$inspector.removeClass( 'is-loading' );
				renderInspector( response );
			} )
			.catch( function () {
				if ( request !== inspectRequest ) {
					return;
				}
				renderMessage( data.workspaceI18n.loadError );
				$inspector.append( editLink( id ) );
			} );
	}

	function generateAi( id ) {
		var $button = $inspector.find( '.mlab-mf-ai-suggest' );
		var $out = $inspector.find( '.mlab-mf-ai-output' );
		$button.prop( 'disabled', true ).addClass( 'is-busy' );
		$out.text( data.workspaceI18n.generating );

		wp.apiFetch( { path: data.restPath + '/ai/suggest/' + id, method: 'POST' } )
			.then( function ( suggestion ) {
				$button.prop( 'disabled', false ).removeClass( 'is-busy' );
				var tags = suggestion.tags || [];
				$out.empty().append(
					$( '<label></label>' ).text( data.workspaceI18n.altText ).append( $( '<textarea class="mlab-mf-ai-alt" rows="3"></textarea>' ).val( suggestion.alt_text || '' ) ),
					$( '<label></label>' ).text( data.workspaceI18n.title ).append( $( '<input class="mlab-mf-ai-title" type="text">' ).val( suggestion.title || '' ) ),
					$( '<label></label>' ).text( data.workspaceI18n.description ).append( $( '<textarea class="mlab-mf-ai-description" rows="4"></textarea>' ).val( suggestion.description || '' ) ),
					$( '<label></label>' ).text( data.workspaceI18n.tags ).append( $( '<input class="mlab-mf-ai-tags" type="text">' ).val( tags.join( ', ' ) ) ),
					$( '<button type="button" class="button button-primary mlab-mf-ai-apply"></button>' ).attr( 'data-id', id ).text( data.workspaceI18n.apply )
				);
			} )
			.catch( function ( error ) {
				$button.prop( 'disabled', false ).removeClass( 'is-busy' );
				$out.text( error && error.message ? error.message : data.workspaceI18n.error );
			} );
	}

	function applyAi( id ) {
		var tags = $inspector.find( '.mlab-mf-ai-tags' ).val().split( ',' ).map( function ( value ) { return $.trim( value ); } ).filter( Boolean );
		wp.apiFetch( {
			path: data.restPath + '/ai/apply/' + id,
			method: 'POST',
			data: {
				alt_text: $inspector.find( '.mlab-mf-ai-alt' ).val(),
				title: $inspector.find( '.mlab-mf-ai-title' ).val(),
				description: $inspector.find( '.mlab-mf-ai-description' ).val(),
				tags: tags,
			},
		} )
			.then( renderInspector )
			.catch( function ( error ) {
				window.alert( error && error.message ? error.message : data.workspaceI18n.error );
			} );
	}

	function build() {
		var $layout = $( '.mlab-media-folder-layout' ).first();
		var $wrap = $layout.children( '.wrap' ).first();
		if ( ! $layout.length || ! $wrap.length || $( '.mlab-mf-shell' ).length ) {
			return;
		}

		var $shell = $( '<section class="mlab-mf-shell"></section>' );
		$layout.before( $shell );

		$workspace = $( '<header class="mlab-mf-workspace"></header>' );
		var $brand = $( '<div class="mlab-mf-workspace-brand"></div>' )
			.append( $( '<img class="mlab-mf-workspace-mark" alt="" width="40" height="40">' ).attr( 'src', data.brandMark ) )
			.append( $( '<strong class="mlab-mf-workspace-name"></strong>' ).text( 'MomentumLab Media Folder' ) );

		var $meta = $( '<div class="mlab-mf-workspace-meta"></div>' )
			.append( $( '<span class="mlab-mf-version-badge"></span>' ).text( 'v' + data.version ) )
			.append( $( '<span class="mlab-mf-health-badge"></span>' ).append( '<span aria-hidden="true"></span>' ).append( document.createTextNode( data.workspaceI18n.health ) ) );

		var $actions = $( '<div class="mlab-mf-workspace-actions"></div>' );
		$actions.append( $( '<button type="button" class="button mlab-mf-folder-drawer-toggle"></button>' ).text( data.workspaceI18n.folders ) );
		if ( data.canSettings ) {
			$actions.append( $( '<a class="button"></a>' ).attr( 'href', data.settingsUrl ).text( data.workspaceI18n.settings ) );
		}
		$actions.append( $( '<a class="button button-primary mlab-mf-upload"></a>' ).attr( 'href', data.uploadUrl ).text( '+ ' + data.workspaceI18n.upload ) );
		$actions.append( $( '<button type="button" class="button mlab-mf-inspector-toggle"></button>' ).text( data.workspaceI18n.inspector ) );

		$workspace.append( $brand, $meta, $actions );
		$shell.append( $workspace, $layout );

		var $toolbar = $( '<div class="mlab-mf-library-toolbar"></div>' );
		var $searchWrap = $( '<div class="mlab-mf-global-search"></div>' );
		$search = $( '<input type="search" autocomplete="off">' ).attr( 'placeholder', data.workspaceI18n.search );
		$results = $( '<div class="mlab-mf-search-results" hidden></div>' );
		$searchWrap.append( '<span class="dashicons dashicons-search" aria-hidden="true"></span>', $search, $results );
		$toolbar.append( $searchWrap );

		var $end = $wrap.find( '.wp-header-end' ).first();
		if ( $end.length ) {
			$end.after( $toolbar );
		} else {
			$wrap.prepend( $toolbar );
		}

		// Third-party WordPress notices remain outside the MomentumLab workspace.
		$wrap.children( '.notice, .updated, .error' ).not( '.mlab-mf-own-notice, .mlab-media-folder-audit-notice' ).insertBefore( $shell );

		$inspector = $( '<aside class="mlab-mf-inspector" aria-live="polite"></aside>' ).appendTo( $layout );
		renderMessage( data.workspaceI18n.inspectHint );

		inspectorMode = true;
	}

	/**
	 * Whether the grid is in core's "Bulk select" mode.
	 *
	 * @return {boolean} True while files are being selected.
	 */
	function isSelecting() {
		var frame = gridFrame();
		return !! ( frame && frame.isModeActive && frame.isModeActive( 'select' ) );
	}

	function captureAttachmentClick( event ) {
		if ( ! inspectorMode || isSelecting() ) {
			return;
		}
		var attachment = event.target.closest && event.target.closest( '.mlab-mf-shell .attachment[data-id]' );
		if ( ! attachment || event.target.closest( '.mlab-mf-workspace, .mlab-mf-inspector' ) ) {
			return;
		}
		var id = parseInt( attachment.getAttribute( 'data-id' ), 10 );
		if ( ! id ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		if ( event.stopImmediatePropagation ) {
			event.stopImmediatePropagation();
		}
		inspect( id );
	}

	$( function () {
		build();
		document.addEventListener( 'click', captureAttachmentClick, true );

		$( document )
			.on( 'input', '.mlab-mf-global-search input', function () {
				window.clearTimeout( timer );
				timer = window.setTimeout( search, 180 );
			} )
			.on( 'click', '.mlab-mf-search-result.is-folder', function () {
				openFolder( $( this ).data( 'folder' ) );
			} )
			.on( 'click', '.mlab-mf-search-result.is-media', function () {
				inspect( $( this ).data( 'attachment' ) );
			} )
			.on( 'click', '.mlab-mf-inspector-close', function () {
				inspectorMode = false;
				inspectRequest++;
				$inspector.attr( 'hidden', true ).removeClass( 'is-open' );
				$( 'body' ).removeClass( 'mlab-mf-inspector-open' );
			} )
			.on( 'click', '.mlab-mf-inspector-edit', function ( event ) {
				// Open the details over the grid; the link itself covers files that are not loaded there.
				var frame = gridFrame();
				var library = frame && frame.state && frame.state() && frame.state().get( 'library' );
				var model = library && library.get( parseInt( $( this ).attr( 'data-id' ), 10 ) );
				if ( model && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey ) {
					event.preventDefault();
					frame.trigger( 'edit:attachment', model );
				}
			} )
			.on( 'ajaxComplete', function ( event, xhr, settings ) {
				var body = settings && 'string' === typeof settings.data ? settings.data : '';
				if ( inspectedId && inspectorMode && /(^|&)action=save-attachment(&|$)/.test( body ) && new RegExp( '(^|&)id=' + inspectedId + '(&|$)' ).test( body ) ) {
					inspect( inspectedId );
				}
			} )
			.on( 'click', '.mlab-mf-folder-drawer-toggle', function () {
				$( 'body' ).toggleClass( 'mlab-mf-folder-drawer-open' );
			} )
			.on( 'click', '.mlab-mf-inspector-toggle', function () {
				if ( $inspector.hasClass( 'is-open' ) ) {
					$inspector.find( '.mlab-mf-inspector-close' ).trigger( 'click' );
				} else {
					inspectorMode = true;
					renderMessage( data.workspaceI18n.inspectHint );
				}
			} )
			.on( 'click', '.mlab-mf-ai-suggest', function () {
				generateAi( $( this ).data( 'id' ) );
			} )
			.on( 'click', '.mlab-mf-ai-apply', function () {
				applyAi( $( this ).data( 'id' ) );
			} )
			.on( 'click', function ( event ) {
				if ( $( 'body' ).hasClass( 'mlab-mf-folder-drawer-open' ) && ! $( event.target ).closest( '.mlab-media-folder-panel, .mlab-mf-folder-drawer-toggle' ).length ) {
					$( 'body' ).removeClass( 'mlab-mf-folder-drawer-open' );
				}
				if ( $results && ! $( event.target ).closest( '.mlab-mf-global-search' ).length ) {
					closeResults();
				}
			} );

		$( document ).on( 'keydown.mlabMediaFolderWorkspace', function ( event ) {
			if ( 'Escape' === event.key ) {
				$( 'body' ).removeClass( 'mlab-mf-folder-drawer-open' );
			}
		} );
	} );
} )( jQuery, window.wp, window.mlabMediaFolderWorkspace );
