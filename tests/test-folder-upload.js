/**
 * Folder upload: which files are uploaded, which folders are created.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const assert = require( 'assert' );

const window = {};
const jQuery = () => {};
const data = { extensions: [ 'jpg', 'png', 'pdf' ], maxBytes: 1000, i18n: {} };
window.wp = { apiFetch() {} };
window.mlabMediaFolderUpload = data;
new Function( 'window', 'jQuery', 'document', fs.readFileSync( path.join( __dirname, '../assets/js/folder-upload.js' ), 'utf8' ) )( window, jQuery, {} );

const row = ( name, size = 10 ) => ( { path: name, file: { name: name.split( '/' ).pop(), size } } );
const result = window.mlabMediaFolderUploadPlan( [
	row( 'Fest/a.JPG' ),
	row( 'Fest/Team/b.png' ),
	row( 'Fest/Team/Chef/c.pdf' ),
	row( 'Fest/Leer/notiz.txt' ),
	row( 'Fest/gross.jpg', 2000 ),
	row( 'Fest/.DS_Store' ),
	row( 'Fest/.git/x.jpg' ),
	row( 'Fest/Thumbs.db' ),
	row( '__MACOSX/Fest/a.jpg' ),
	row( 'Fest/ohne-endung' ),
] );
assert.deepStrictEqual( result.files.map( ( file ) => file.path ), [ 'Fest/a.JPG', 'Fest/Team/b.png', 'Fest/Team/Chef/c.pdf' ] );
assert.deepStrictEqual( result.paths, [ 'Fest', 'Fest/Team', 'Fest/Team/Chef' ] );
assert.deepStrictEqual( result.types, [ '.txt', 'ohne-endung' ] );
assert.deepStrictEqual( result.large, [ 'Fest/gross.jpg' ] );
assert.strictEqual( result.bytes, 30 );
console.log( 'Folder upload tests passed.' );
