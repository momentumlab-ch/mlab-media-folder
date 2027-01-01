/**
 * A click in the grid must open the Inspector, but never while files are being
 * selected and never outside the plugin workspace (media dialogs).
 */
const fs = require( 'fs' );
const path = require( 'path' );
const source = fs.readFileSync( path.join( __dirname, '../assets/js/workspace.js' ), 'utf8' );

const ready = [];
const requests = [];
let capture = null;
let selecting = false;

// Stands in for every jQuery object; only the click logic is under test.
const chain = new Proxy( function () {}, {
	get: ( target, key ) => {
		if ( 'length' === key ) {
			return 1;
		}
		return key === Symbol.toPrimitive ? () => '' : () => chain;
	},
	apply: () => chain,
} );
const empty = new Proxy( chain, { get: ( target, key ) => ( 'length' === key ? 0 : chain[ key ] ) } );
function jQuery( value ) {
	if ( 'function' === typeof value ) {
		ready.push( value );
	}
	return '.mlab-mf-shell' === value ? empty : chain;
}
jQuery.trim = ( value ) => String( value ).trim();

const window = {
	jQuery,
	wp: {
		apiFetch: ( options ) => {
			requests.push( options.path );
			return { then: () => ( { catch: () => {} } ) };
		},
	},
	mlabMediaFolderFrame: () => ( { isModeActive: ( mode ) => 'select' === mode && selecting } ),
	mlabMediaFolderWorkspace: { restPath: '/r', itemUrl: '', workspaceI18n: {} },
};
const document = {
	createTextNode: () => ( {} ),
	addEventListener: ( name, handler, useCapture ) => {
		if ( 'click' === name && useCapture ) {
			capture = handler;
		}
	},
};
new Function( 'window', 'document', 'jQuery', source )( window, document, jQuery );
ready.forEach( ( callback ) => callback() );

function click( inWorkspace ) {
	let stopped = false;
	const attachment = { getAttribute: () => '42' };
	requests.length = 0;
	capture( {
		target: {
			closest: ( selector ) => {
				if ( ! selector.includes( '.attachment' ) ) {
					return null;
				}
				return inWorkspace || ! selector.includes( '.mlab-mf-shell' ) ? attachment : null;
			},
		},
		preventDefault: () => {},
		stopPropagation: () => {
			stopped = true;
		},
		stopImmediatePropagation: () => {},
	} );
	return { stopped, requests: requests.slice() };
}

function check( condition, message ) {
	if ( ! condition ) {
		console.error( 'Workspace click test failed: ' + message );
		process.exit( 1 );
	}
}

let result = click( true );
check( result.stopped && '/r/attachment/42' === result.requests[ 0 ], 'a click in the grid must open the Inspector' );
result = click( false );
check( ! result.stopped && ! result.requests.length, 'a media dialog must keep its own clicks' );
selecting = true;
result = click( true );
check( ! result.stopped && ! result.requests.length, 'bulk select must keep its own clicks' );

console.log( 'Workspace click tests passed.' );
