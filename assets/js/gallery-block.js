/**
 * Block "Folder gallery": settings in the sidebar, preview from the server.
 */
( function ( wp, data ) {
	'use strict';

	if ( ! data || ! wp || ! wp.blocks || wp.blocks.getBlockType( data.name ) ) {
		return;
	}

	var el = wp.element.createElement;
	var c = wp.components;
	var editor = wp.blockEditor;
	var labels = data.labels;
	var Preview = wp.serverSideRender;

	wp.blocks.registerBlockType( data.name, {
		apiVersion: 3,
		title: data.title,
		category: 'media',
		icon: 'format-gallery',
		edit: function ( props ) {
			var values = props.attributes;

			function change( name, number ) {
				return function ( value ) {
					var next = {};
					next[ name ] = number ? parseInt( value, 10 ) || 1 : value;
					props.setAttributes( next );
				};
			}
			function select( name, options ) {
				return el( c.SelectControl, { key: name, label: labels[ name ], value: values[ name ], options: options, onChange: change( name ), __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } );
			}
			function range( name, max ) {
				return el( c.RangeControl, { key: name, label: labels[ name ], value: values[ name ], min: 1, max: max, onChange: change( name, true ), __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } );
			}
			function toggle( name ) {
				return el( c.ToggleControl, { key: name, label: labels[ name ], checked: values[ name ], onChange: change( name ), __nextHasNoMarginBottom: true } );
			}

			return el(
				'div',
				editor.useBlockProps(),
				el(
					editor.InspectorControls,
					null,
					el(
						c.PanelBody,
						{ title: labels.settings },
						select( 'folder', data.folders ),
						toggle( 'subfolders' ),
						range( 'columns', 8 ),
						range( 'limit', data.max ),
						select( 'order', data.orders ),
						select( 'captions', data.captions ),
						toggle( 'lightbox' ),
						toggle( 'crop' )
					)
				),
				values.folder
					? el( c.Disabled, null, el( Preview, { block: data.name, attributes: values } ) )
					: el( c.Placeholder, { icon: 'format-gallery', label: data.title, instructions: labels.choose }, select( 'folder', data.folders ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp, window.mlabMediaFolderGallery );
