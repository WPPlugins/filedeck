/**
 * FileDeck — inline document embed block (editor).
 *
 * No build step: wp.element.createElement directly. A searchable document
 * picker (ComboboxControl) queries the free /palette endpoint; the preview
 * renders via ServerSideRender so it matches the front end exactly.
 */
( function ( blocks, element, blockEditor, components, serverSideRender, i18n, apiFetch ) {
	'use strict';

	var el = element.createElement;
	var useState = element.useState;
	var __ = i18n.__;
	var useBlockProps = blockEditor.useBlockProps;
	var InspectorControls = blockEditor.InspectorControls;
	var PanelBody = components.PanelBody;
	var ComboboxControl = components.ComboboxControl;
	var RangeControl = components.RangeControl;
	var ToggleControl = components.ToggleControl;
	var SelectControl = components.SelectControl;
	var TextControl = components.TextControl;
	var Placeholder = components.Placeholder;

	var cfg = window.filedeckEmbed || {};

	blocks.registerBlockType( 'filedeck/embed', {
		apiVersion: 2,
		title: __( 'FileDeck: Document Embed', 'filedeck' ),
		description: __( 'Embed a single document inline as a persistent viewer (PDF, image, Google Doc — Pro adds Office, audio, video).', 'filedeck' ),
		icon: 'media-default',
		category: 'widgets',
		keywords: [ __( 'document', 'filedeck' ), __( 'embed', 'filedeck' ), __( 'pdf', 'filedeck' ), __( 'viewer', 'filedeck' ) ],
		attributes: {
			id: { type: 'number', default: 0 },
			title: { type: 'string', default: '' },
			height: { type: 'number', default: 600 },
			width: { type: 'string', default: '' },
			engine: { type: 'string', default: '' },
			mode: { type: 'string', default: '' },
			download: { type: 'boolean', default: false },
			fullscreen: { type: 'boolean', default: true },
			showTitle: { type: 'boolean', default: false },
			page: { type: 'number', default: 0 }
		},

		edit: function ( props ) {
			var atts = props.attributes;

			// Seed the combobox with the currently-selected document so its label
			// shows when re-opening a saved block (attributes store only id+title).
			var seed = [];
			if ( atts.id && atts.title ) {
				seed = [ { value: String( atts.id ), label: atts.title } ];
			}
			var stateOptions = useState( seed );
			var options = stateOptions[ 0 ];
			var setOptions = stateOptions[ 1 ];

			function onSearch( input ) {
				if ( ! input || input.length < 2 || ! cfg.searchUrl ) {
					return;
				}
				// Plain permalinks make rest_url() return "…/?rest_route=/…", which
				// already has a "?", so a second "?" would 404 the route. Append
				// with the right separator.
				var sep = cfg.searchUrl.indexOf( '?' ) === -1 ? '?' : '&';
				apiFetch( { url: cfg.searchUrl + sep + 'q=' + encodeURIComponent( input ) } )
					.then( function ( res ) {
						var results = ( res && res.results ) || [];
						setOptions(
							results.map( function ( r ) {
								var label = r.title;
								if ( r.type ) {
									label += ' (' + r.type + ')';
								}
								return { value: String( r.id ), label: label };
							} )
						);
					} )
					.catch( function () {
						setOptions( [] );
					} );
			}

			function onPick( value ) {
				var idNum = parseInt( value, 10 ) || 0;
				var picked = options.filter( function ( o ) {
					return o.value === value;
				} )[ 0 ];
				props.setAttributes( {
					id: idNum,
					title: picked ? picked.label.replace( /\s*\([^)]*\)\s*$/, '' ) : ''
				} );
			}

			var inspector = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Document', 'filedeck' ) },
					el( ComboboxControl, {
						label: __( 'Choose a document', 'filedeck' ),
						help: __( 'Type to search your library.', 'filedeck' ),
						value: atts.id ? String( atts.id ) : '',
						options: options,
						onFilterValueChange: onSearch,
						onChange: onPick
					} ),
					el( RangeControl, {
						label: __( 'Height (px)', 'filedeck' ),
						min: 200,
						max: 1600,
						value: atts.height,
						onChange: function ( value ) {
							props.setAttributes( { height: value || 600 } );
						}
					} ),
					el( TextControl, {
						label: __( 'Width', 'filedeck' ),
						help: __( 'e.g. 640px or 80%. Empty = full width.', 'filedeck' ),
						value: atts.width,
						onChange: function ( value ) {
							props.setAttributes( { width: value || '' } );
						}
					} ),
					el( SelectControl, {
						label: __( 'Viewer engine', 'filedeck' ),
						help: __( 'External viewers need publicly reachable files; protected files never use them.', 'filedeck' ),
						value: atts.engine,
						options: [
							{ value: '', label: __( 'Site default', 'filedeck' ) },
							{ value: 'native', label: __( 'Browser built-in (no external services)', 'filedeck' ) },
							{ value: 'office', label: __( 'Microsoft Office viewer (Office files)', 'filedeck' ) },
							{ value: 'google', label: __( 'Google Docs viewer', 'filedeck' ) },
							{ value: 'pdfjs', label: __( 'FileDeck viewer — self-hosted, zoom/find/print (Pro, PDFs)', 'filedeck' ) }
						],
						onChange: function ( value ) {
							props.setAttributes( { engine: value || '' } );
						}
					} ),
					el( TextControl, {
						label: __( 'Start at page', 'filedeck' ),
						help: __( 'PDFs only: the page the viewer opens at. Empty = the first page.', 'filedeck' ),
						type: 'number',
						min: 1,
						value: atts.page > 1 ? String( atts.page ) : '',
						onChange: function ( value ) {
							var n = parseInt( value, 10 );
							props.setAttributes( { page: n > 1 ? n : 0 } );
						}
					} ),
					el( ToggleControl, {
						label: __( 'Open in a popup (Pro)', 'filedeck' ),
						help: __( 'Shows a button; the document opens in an overlay and only loads when opened.', 'filedeck' ),
						checked: 'popup' === atts.mode,
						onChange: function ( value ) {
							props.setAttributes( { mode: value ? 'popup' : '' } );
						}
					} ),
					el( ToggleControl, {
						label: __( 'Show a download link below the viewer', 'filedeck' ),
						checked: !! atts.download,
						onChange: function ( value ) {
							props.setAttributes( { download: !! value } );
						}
					} ),
					el( ToggleControl, {
						label: __( 'Full-screen button', 'filedeck' ),
						checked: !! atts.fullscreen,
						onChange: function ( value ) {
							props.setAttributes( { fullscreen: !! value } );
						}
					} ),
					el( ToggleControl, {
						label: __( 'Show document title as caption', 'filedeck' ),
						checked: !! atts.showTitle,
						onChange: function ( value ) {
							props.setAttributes( { showTitle: !! value } );
						}
					} )
				)
			);

			var preview;
			if ( atts.id ) {
				preview = el( serverSideRender, {
					block: 'filedeck/embed',
					attributes: atts
				} );
			} else {
				preview = el(
					Placeholder,
					{
						icon: 'media-default',
						label: __( 'FileDeck Document Embed', 'filedeck' ),
						instructions: __( 'Pick a document in the block settings to embed it inline.', 'filedeck' )
					}
				);
			}

			return el( 'div', useBlockProps(), inspector, preview );
		},

		save: function () {
			return null; // Dynamic block — rendered server-side.
		}
	} );
} )(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.serverSideRender,
	window.wp.i18n,
	window.wp.apiFetch
);
