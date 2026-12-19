/**
 * FileDeck library block (no-build, wp.element createElement).
 */
/* global wp */
( function () {
	'use strict';

	var el = wp.element.createElement;
	var registerBlockType = wp.blocks.registerBlockType;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var TextControl = wp.components.TextControl;
	var RangeControl = wp.components.RangeControl;
	var ServerSideRender = wp.serverSideRender;
	var __ = wp.i18n.__;

	var Button = wp.components.Button;
	var BaseControl = wp.components.BaseControl;
	var ColorPalette = wp.components.ColorPalette;
	var Modal = wp.components.Modal;
	var useState = wp.element.useState;
	var useRef = wp.element.useRef;
	var useEffect = wp.element.useEffect;

	// The block's settings as the library builder's values: the four the
	// sidebar once edited directly, then everything in `atts`.
	function builderValues( atts ) {
		var v = {};
		if ( atts.layout ) {
			v.layout = atts.layout;
		}
		if ( atts.columns ) {
			v.columns = atts.columns;
		}
		if ( atts.category ) {
			v.category = atts.category;
		}
		if ( atts.perPage ) {
			v.per_page = String( atts.perPage );
		}
		var extra = atts.atts || {};
		Object.keys( extra ).forEach( function ( key ) {
			v[ key ] = String( extra[ key ] );
		} );
		return v;
	}

	function shortcodeOf( values ) {
		var parts = Object.keys( values ).map( function ( key ) {
			return key + '="' + String( values[ key ] ).replace( /[\[\]"<>]/g, '' ) + '"';
		} );
		return '[filedeck' + ( parts.length ? ' ' + parts.join( ' ' ) : '' ) + ']';
	}

	// The builder's own list of styles, so the sidebar cannot disagree with it.
	function styleOptions() {
		var cfg = window.filedeckBuilderBlock;
		var opt = cfg ? cfg.schema.filter( function ( o ) {
			return 'style_preset' === o.key;
		} )[ 0 ] : null;
		var options = [ { label: __( 'Default (your site’s look)', 'filedeck' ), value: '' } ];
		return options.concat( ( opt ? opt.choices : [] ).map( function ( c ) {
			return { label: c[ 1 ], value: c[ 0 ] };
		} ) );
	}

	function themeColours() {
		var cfg = window.filedeckBuilderBlock;
		return ( cfg && cfg.palette ? cfg.palette : [] ).map( function ( c ) {
			return { name: c.name, color: c.hex };
		} );
	}

	// The library builder (assets/js/filedeck-builder.js) inside a modal. It
	// previews the library on the site's front end, in the theme, as a visitor.
	function BuilderModal( props ) {
		var mountRef = useRef( null );
		var instance = useRef( null );

		useEffect( function () {
			var cfg = window.filedeckBuilderBlock;
			if ( ! cfg || ! window.FileDeckBuilder || ! mountRef.current ) {
				return undefined;
			}
			instance.current = window.FileDeckBuilder.mount( mountRef.current, Object.assign( {}, cfg, { values: props.values } ) );
			return function () {
				instance.current = null;
			};
		}, [] );

		return el(
			Modal,
			{
				title: __( 'Library builder', 'filedeck' ),
				onRequestClose: props.onClose,
				isFullScreen: true,
				className: 'fdk-lb-modal'
			},
			el( 'div', { ref: mountRef } ),
			el(
				'div',
				{ className: 'fdk-lb-modal-foot' },
				el( Button, { variant: 'tertiary', onClick: props.onClose }, __( 'Cancel', 'filedeck' ) ),
				el(
					Button,
					{
						variant: 'primary',
						onClick: function () {
							if ( instance.current ) {
								props.onApply( instance.current.values() );
							}
						}
					},
					__( 'Apply to this block', 'filedeck' )
				)
			)
		);
	}

	registerBlockType( 'filedeck/library', {
		title: __( 'Document Library', 'filedeck' ),
		description: __( 'Searchable, sortable document library by FileDeck.', 'filedeck' ),
		icon: 'media-document',
		category: 'widgets',
		keywords: [ __( 'documents', 'filedeck' ), __( 'downloads', 'filedeck' ), __( 'files', 'filedeck' ) ],

		edit: function ( props ) {
			var atts = props.attributes;
			var open = useState( false );
			var values = builderValues( atts );
			var canBuild = !! ( window.FileDeckBuilder && window.filedeckBuilderBlock );

			// Everything is written to `atts`; the four legacy attributes are
			// folded in and cleared the first time the block is edited this way.
			function apply( next ) {
				props.setAttributes( { atts: next, layout: '', columns: '', category: '', perPage: 0 } );
			}

			function setOption( key, value ) {
				var next = builderValues( atts );
				if ( value ) {
					next[ key ] = value;
				} else {
					delete next[ key ];
				}
				apply( next );
			}

			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Library settings', 'filedeck' ) },
						el( SelectControl, {
							label: __( 'Layout', 'filedeck' ),
							value: values.layout || '',
							options: [
								{ label: __( 'Default (from settings)', 'filedeck' ), value: '' },
								{ label: __( 'Table', 'filedeck' ), value: 'table' },
								{ label: __( 'Grid', 'filedeck' ), value: 'grid' },
								{ label: __( 'Gallery (large thumbnails)', 'filedeck' ), value: 'gallery' },
								{ label: __( 'Folders', 'filedeck' ), value: 'folders' }
							],
							onChange: function ( value ) {
								setOption( 'layout', value );
							}
						} ),
						el( SelectControl, {
							label: __( 'Style', 'filedeck' ),
							value: values.style_preset || '',
							options: styleOptions(),
							onChange: function ( value ) {
								setOption( 'style_preset', value );
							}
						} ),
						el(
							BaseControl,
							{ label: __( 'Accent colour', 'filedeck' ), id: 'fdk-block-accent' },
							el( ColorPalette, {
								colors: themeColours(),
								value: values.accent_color || undefined,
								onChange: function ( value ) {
									setOption( 'accent_color', value );
								}
							} )
						),
						el( 'p', null, __( 'Columns, filters, sorting, more colours, messages and more, with a live preview in your theme:', 'filedeck' ) ),
						el(
							Button,
							{
								variant: 'secondary',
								disabled: ! canBuild,
								onClick: function () {
									open[ 1 ]( true );
								}
							},
							__( 'Open the library builder', 'filedeck' )
						),
						Object.keys( values ).length ? el(
							'p',
							{ style: { marginTop: '12px', wordBreak: 'break-word' } },
							el( 'code', null, shortcodeOf( values ) )
						) : null
					)
				),
				el( ServerSideRender, {
					block: 'filedeck/library',
					attributes: atts
				} ),
				open[ 0 ] ? el( BuilderModal, {
					values: values,
					onClose: function () {
						open[ 1 ]( false );
					},
					onApply: function ( next ) {
						apply( next );
						open[ 1 ]( false );
					}
				} ) : null
			);
		},

		save: function () {
			return null; // Dynamic block.
		}
	} );

	var ToggleControl = wp.components.ToggleControl;
	var Placeholder = wp.components.Placeholder;

	// What an empty "Related" list means in the editor: usually that the post
	// being edited has nothing to relate to (no document of its own, none
	// placed in it). On the site the block then renders nothing at all.
	function RelatedEmpty() {
		return el( Placeholder, {
			icon: 'chart-bar',
			label: __( 'Popular Documents', 'filedeck' ),
			instructions: __( 'Nothing related to show here yet. On a document’s page this lists documents in the same category, then with the same tag; on a post or page, documents related to the ones placed in it. Elsewhere it shows nothing.', 'filedeck' )
		} );
	}

	registerBlockType( 'filedeck/popular', {
		title: __( 'Popular Documents', 'filedeck' ),
		description: __( 'A compact list of your most-downloaded, newest, recently updated or related documents — the sidebar widget, usable on any page.', 'filedeck' ),
		icon: 'chart-bar',
		category: 'widgets',
		keywords: [ __( 'popular', 'filedeck' ), __( 'top downloads', 'filedeck' ), __( 'documents', 'filedeck' ), __( 'recent', 'filedeck' ), __( 'related', 'filedeck' ) ],

		edit: function ( props ) {
			var atts = props.attributes;

			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'List settings', 'filedeck' ) },
						el( SelectControl, {
							label: __( 'Order by', 'filedeck' ),
							value: atts.orderBy,
							options: [
								{ label: __( 'Most downloaded', 'filedeck' ), value: 'downloads' },
								{ label: __( 'Newest', 'filedeck' ), value: 'date' },
								{ label: __( 'Recently updated', 'filedeck' ), value: 'modified' },
								{ label: __( 'Related to the page being viewed', 'filedeck' ), value: 'related' }
							],
							help: 'related' === atts.orderBy ? __( 'Documents in the same category as the document being viewed, then with the same tag. On a post or page, documents related to the ones placed in it. Shows nothing where there is nothing to relate to.', 'filedeck' ) : undefined,
							onChange: function ( value ) {
								props.setAttributes( { orderBy: value } );
							}
						} ),
						el( RangeControl, {
							label: __( 'Number to show', 'filedeck' ),
							min: 1,
							max: 20,
							value: atts.number,
							onChange: function ( value ) {
								props.setAttributes( { number: value } );
							}
						} ),
						el( TextControl, {
							label: __( 'Limit to category (slug)', 'filedeck' ),
							value: atts.category,
							onChange: function ( value ) {
								props.setAttributes( { category: value } );
							}
						} ),
						// Counts only mean something on the most-downloaded list,
						// and the server only prints them there.
						'downloads' === atts.orderBy ? el( ToggleControl, {
							label: __( 'Show download counts', 'filedeck' ),
							checked: !! atts.showCount,
							onChange: function ( value ) {
								props.setAttributes( { showCount: !! value } );
							}
						} ) : null
					)
				),
				el( ServerSideRender, {
					block: 'filedeck/popular',
					attributes: atts,
					EmptyResponsePlaceholder: 'related' === atts.orderBy ? RelatedEmpty : undefined
				} )
			);
		},

		save: function () {
			return null; // Dynamic block.
		}
	} );
} )();
