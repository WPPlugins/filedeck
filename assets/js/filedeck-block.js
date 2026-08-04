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

	registerBlockType( 'filedeck/library', {
		title: __( 'Document Library', 'filedeck' ),
		description: __( 'Searchable, sortable document library by FileDeck.', 'filedeck' ),
		icon: 'media-document',
		category: 'widgets',
		keywords: [ __( 'documents', 'filedeck' ), __( 'downloads', 'filedeck' ), __( 'files', 'filedeck' ) ],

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
						{ title: __( 'Library settings', 'filedeck' ) },
						el( SelectControl, {
							label: __( 'Layout', 'filedeck' ),
							value: atts.layout,
							options: [
								{ label: __( 'Default (from settings)', 'filedeck' ), value: '' },
								{ label: __( 'Table', 'filedeck' ), value: 'table' },
								{ label: __( 'Grid', 'filedeck' ), value: 'grid' },
								{ label: __( 'Gallery (large thumbnails)', 'filedeck' ), value: 'gallery' },
								{ label: __( 'Folders', 'filedeck' ), value: 'folders' }
							],
							onChange: function ( value ) {
								props.setAttributes( { layout: value } );
							}
						} ),
						el( TextControl, {
							label: __( 'Columns (comma-separated)', 'filedeck' ),
							help: __( 'Leave blank for defaults. E.g. title,categories,size,link', 'filedeck' ),
							value: atts.columns,
							onChange: function ( value ) {
								props.setAttributes( { columns: value } );
							}
						} ),
						el( TextControl, {
							label: __( 'Category slugs (comma-separated)', 'filedeck' ),
							value: atts.category,
							onChange: function ( value ) {
								props.setAttributes( { category: value } );
							}
						} ),
						el( RangeControl, {
							label: __( 'Documents per page (0 = default)', 'filedeck' ),
							min: 0,
							max: 200,
							value: atts.perPage,
							onChange: function ( value ) {
								props.setAttributes( { perPage: value } );
							}
						} )
					)
				),
				el( ServerSideRender, {
					block: 'filedeck/library',
					attributes: atts
				} )
			);
		},

		save: function () {
			return null; // Dynamic block.
		}
	} );

	var ToggleControl = wp.components.ToggleControl;

	registerBlockType( 'filedeck/popular', {
		title: __( 'Popular Documents', 'filedeck' ),
		description: __( 'A compact list of your most-downloaded (or newest) documents — the sidebar widget, usable on any page.', 'filedeck' ),
		icon: 'chart-bar',
		category: 'widgets',
		keywords: [ __( 'popular', 'filedeck' ), __( 'top downloads', 'filedeck' ), __( 'documents', 'filedeck' ) ],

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
								{ label: __( 'Newest', 'filedeck' ), value: 'date' }
							],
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
						el( ToggleControl, {
							label: __( 'Show download counts', 'filedeck' ),
							checked: !! atts.showCount,
							onChange: function ( value ) {
								props.setAttributes( { showCount: !! value } );
							}
						} )
					)
				),
				el( ServerSideRender, {
					block: 'filedeck/popular',
					attributes: atts
				} )
			);
		},

		save: function () {
			return null; // Dynamic block.
		}
	} );
} )();
