/**
 * FileDeck — Document Download block (editor).
 *
 * No build step: wp.element.createElement directly. Title, description, icon
 * and attributes come from includes/blocks/download/block.json through the
 * server's block definitions; only the editor UI lives here.
 *
 * The document picker searches the core REST route for documents
 * (/wp/v2/filedeck_document), which FileDeck_Access already filters to what
 * the signed-in editor may see — and which, unlike the visitor-facing quick
 * search route (/filedeck/v1/palette), is not rate-limited like a visitor and
 * does not record each lookup in the Pro search reports. The preview is the
 * real server render
 * ([filedeck_download]) inside Disabled, so clicking it in the editor never
 * starts a download or leaves the post.
 */
( function ( blocks, element, blockEditor, components, serverSideRender, i18n, apiFetch, htmlEntities ) {
	'use strict';

	var el = element.createElement;
	var useState = element.useState;
	var __ = i18n.__;
	var useBlockProps = blockEditor.useBlockProps;
	var InspectorControls = blockEditor.InspectorControls;
	var PanelBody = components.PanelBody;
	var ComboboxControl = components.ComboboxControl;
	var SelectControl = components.SelectControl;
	var TextControl = components.TextControl;
	var Placeholder = components.Placeholder;
	var Disabled = components.Disabled;

	function plain( text ) {
		return htmlEntities && htmlEntities.decodeEntities ? htmlEntities.decodeEntities( text ) : text;
	}

	function NothingToDownload() {
		return el( Placeholder, {
			icon: 'download',
			label: __( 'Document Download', 'filedeck' ),
			instructions: __( 'This document has no file or link to download yet, or it is not published. The block shows nothing on the site until it does.', 'filedeck' )
		} );
	}

	blocks.registerBlockType( 'filedeck/download', {
		edit: function ( props ) {
			var atts = props.attributes;

			// Seed the picker with the saved document so its name shows on
			// reopening (the block stores the ID and the title at the time).
			var seed = atts.id && atts.title ? [ { value: String( atts.id ), label: atts.title } ] : [];
			var state = useState( seed );
			var options = state[ 0 ];
			var setOptions = state[ 1 ];

			function onSearch( input ) {
				if ( ! input || input.length < 2 ) {
					return;
				}
				apiFetch( { path: '/wp/v2/filedeck_document?per_page=20&_fields=id,title&search=' + encodeURIComponent( input ) } )
					.then( function ( docs ) {
						setOptions(
							( docs || [] ).map( function ( d ) {
								return { value: String( d.id ), label: plain( ( d.title && d.title.rendered ) || String( d.id ) ) };
							} )
						);
					} )
					.catch( function () {
						setOptions( [] );
					} );
			}

			function onPick( value ) {
				var picked = options.filter( function ( o ) {
					return o.value === value;
				} )[ 0 ];
				props.setAttributes( {
					id: parseInt( value, 10 ) || 0,
					title: picked ? picked.label : ''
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
					el( SelectControl, {
						label: __( 'Show as', 'filedeck' ),
						value: atts.appearance,
						options: [
							{ label: __( 'Button', 'filedeck' ), value: 'button' },
							{ label: __( 'Card with file type and size', 'filedeck' ), value: 'card' },
							{ label: __( 'Text link', 'filedeck' ), value: 'text' }
						],
						onChange: function ( value ) {
							props.setAttributes( { appearance: value || 'button' } );
						}
					} ),
					el( TextControl, {
						label: __( 'Button text', 'filedeck' ),
						help: __( 'Empty: “Download” (“View” for a document set to open in the browser).', 'filedeck' ),
						value: atts.text,
						onChange: function ( value ) {
							props.setAttributes( { text: value || '' } );
						}
					} ),
					el( 'p', { className: 'description' }, __( 'Visitors who cannot open this document see a padlock instead, exactly as in your library.', 'filedeck' ) )
				)
			);

			var preview;
			if ( atts.id ) {
				preview = el(
					Disabled,
					null,
					el( serverSideRender, {
						block: 'filedeck/download',
						attributes: atts,
						EmptyResponsePlaceholder: NothingToDownload
					} )
				);
			} else {
				preview = el( Placeholder, {
					icon: 'download',
					label: __( 'Document Download', 'filedeck' ),
					instructions: __( 'Choose a document in the block settings to show its download button or card.', 'filedeck' )
				} );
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
	window.wp.apiFetch,
	window.wp.htmlEntities
);
