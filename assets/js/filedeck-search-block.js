/**
 * FileDeck — Document Search block (editor).
 *
 * No build step: wp.element.createElement directly. The block's title,
 * description, icon and attributes come from includes/blocks/search/block.json
 * (WordPress hands the editor the server's definition), so only the editor UI
 * lives here. The preview renders through ServerSideRender — the same
 * [filedeck_search] code the page runs — inside Disabled, because a real form
 * in the editor would navigate away from the post on Enter.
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
	var TextControl = components.TextControl;
	var Placeholder = components.Placeholder;
	var Disabled = components.Disabled;

	// Rendered titles carry HTML entities (&#8217;); the picker shows text.
	function plain( text ) {
		return htmlEntities && htmlEntities.decodeEntities ? htmlEntities.decodeEntities( text ) : text;
	}

	function NoLibraryPage() {
		return el( Placeholder, {
			icon: 'search',
			label: __( 'Document Search', 'filedeck' ),
			instructions: __( 'No library page found to send searches to. Choose the page your document library is on in the block settings.', 'filedeck' )
		} );
	}

	blocks.registerBlockType( 'filedeck/search', {
		edit: function ( props ) {
			var atts = props.attributes;

			// Seed the picker with the saved page so its name shows on reopening
			// (the block stores the page's ID and its title at the time).
			var seed = atts.targetPage && atts.targetTitle ? [ { value: String( atts.targetPage ), label: atts.targetTitle } ] : [];
			var state = useState( seed );
			var options = state[ 0 ];
			var setOptions = state[ 1 ];

			function onSearch( input ) {
				if ( ! input || input.length < 2 ) {
					return;
				}
				// apiFetch's own root/nonce handling copes with plain permalinks.
				apiFetch( { path: '/wp/v2/pages?per_page=20&_fields=id,title&search=' + encodeURIComponent( input ) } )
					.then( function ( pages ) {
						setOptions(
							( pages || [] ).map( function ( p ) {
								return { value: String( p.id ), label: plain( ( p.title && p.title.rendered ) || String( p.id ) ) };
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
					targetPage: parseInt( value, 10 ) || 0,
					targetTitle: picked ? picked.label : ''
				} );
			}

			var inspector = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Search box', 'filedeck' ) },
					el( ComboboxControl, {
						label: __( 'Library page', 'filedeck' ),
						help: __( 'Where searches go. Leave empty to use your document library page automatically.', 'filedeck' ),
						value: atts.targetPage ? String( atts.targetPage ) : '',
						options: options,
						onFilterValueChange: onSearch,
						onChange: onPick
					} ),
					atts.targetPage ? null : el( TextControl, {
						label: __( 'Or a web address', 'filedeck' ),
						help: __( 'For a library that is not on a page of this site, e.g. /documents/ or a full address.', 'filedeck' ),
						value: atts.target,
						onChange: function ( value ) {
							props.setAttributes( { target: value || '' } );
						}
					} ),
					el( TextControl, {
						label: __( 'Placeholder', 'filedeck' ),
						help: __( 'Empty: “Search documents…”', 'filedeck' ),
						value: atts.placeholder,
						onChange: function ( value ) {
							props.setAttributes( { placeholder: value || '' } );
						}
					} ),
					el( TextControl, {
						label: __( 'Button text', 'filedeck' ),
						help: __( 'Empty: “Search”', 'filedeck' ),
						value: atts.buttonText,
						onChange: function ( value ) {
							props.setAttributes( { buttonText: value || '' } );
						}
					} )
				)
			);

			return el(
				'div',
				useBlockProps(),
				inspector,
				el(
					Disabled,
					null,
					el( serverSideRender, {
						block: 'filedeck/search',
						attributes: atts,
						EmptyResponsePlaceholder: NoLibraryPage
					} )
				)
			);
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
