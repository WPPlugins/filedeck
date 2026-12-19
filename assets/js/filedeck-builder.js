/**
 * FileDeck library builder.
 *
 * One component, five hosts: the Library builder and Appearance screens in
 * wp-admin, the library block's builder modal, getfiledeck.com/library-builder/
 * and the panel on getfiledeck.com/demo/. Each host passes the option schema (built in PHP by
 * FileDeck_Library_Options), a baseline (the value every option takes when the
 * library leaves it unset), and where its preview lives; the component draws
 * the controls, reloads the preview, and writes the [filedeck] shortcode.
 *
 * A host showing the library itself passes controlsOnly: no preview frames,
 * just the controls and the shortcode. An option in no group gets no control;
 * the host sets it with set(), and it still counts towards everything else.
 * A host saving the design itself passes noShortcode.
 *
 *   var b = window.FileDeckBuilder.mount( rootElement, cfg );
 *   b.values();     // the options that differ from the baseline
 *   b.all();        // every value the library takes, with cfg.preview.all
 *   b.shortcode();  // "[filedeck layout="grid"]"
 *
 * The root element also fires `filedeck-builder:change` (detail: values,
 * shortcode) after every change, which is how host pages keep their own
 * forms (create a page, apply to the block) in step.
 *
 * The preview is the host's front end in an iframe, so it shows the library in
 * the site's own theme. Two frames take turns: the next preview loads behind
 * the current one and swaps in when ready, so a change never flashes white.
 */
( function () {
	'use strict';

	var uid = 0;

	function el( tag, cls ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		return node;
	}

	function list( value ) {
		return String( value || '' ).split( ',' ).map( function ( s ) {
			return s.trim();
		} ).filter( Boolean );
	}

	function mount( root, cfg ) {
		if ( ! root || ! cfg || ! Array.isArray( cfg.schema ) ) {
			return null;
		}
		var i18n     = cfg.i18n || {};
		var baseline = cfg.baseline || {};
		var schema   = {};
		var order    = [];
		var values   = {};
		var setters  = {};
		var fields   = {};
		var id       = 'fdk-lb-' + ( ++uid );

		function t( key, fallback ) {
			return i18n[ key ] || fallback;
		}

		cfg.schema.forEach( function ( opt ) {
			schema[ opt.key ] = opt;
			order.push( opt.key );
		} );

		function effective( key ) {
			if ( Object.prototype.hasOwnProperty.call( values, key ) ) {
				return values[ key ];
			}
			return undefined !== baseline[ key ] && null !== baseline[ key ] ? String( baseline[ key ] ) : '';
		}

		// Whether an option does anything in the current design: right layout,
		// and none of its "unless" conditions met (a grouped library never
		// pages, for one).
		function applies( opt ) {
			if ( opt.layouts && -1 === opt.layouts.indexOf( effective( 'layout' ) ) ) {
				return false;
			}
			// A condition is one value or a list of them (any one counts).
			var unless = opt.unless || {};
			return ! Object.keys( unless ).some( function ( key ) {
				return [].concat( unless[ key ] ).map( String ).indexOf( effective( key ) ) !== -1;
			} );
		}

		// The options this library sets: applicable, and different from what
		// it would get anyway.
		function output() {
			var out = {};
			order.forEach( function ( key ) {
				if ( Object.prototype.hasOwnProperty.call( values, key ) && applies( schema[ key ] ) && '' !== values[ key ] ) {
					out[ key ] = values[ key ];
				}
			} );
			return out;
		}

		function shortcode() {
			var out   = output();
			var parts = Object.keys( out ).map( function ( key ) {
				return key + '="' + String( out[ key ] ).replace( /[\[\]"<>]/g, '' ) + '"';
			} );
			return '[filedeck' + ( parts.length ? ' ' + parts.join( ' ' ) : '' ) + ']';
		}

		// What the preview is asked to render. A host previewing someone else's
		// defaults (getfiledeck.com showing a fresh install) sends every value,
		// so its own saved settings never leak into the picture.
		function previewValues() {
			if ( ! cfg.preview || ! cfg.preview.all ) {
				return output();
			}
			var out = {};
			order.forEach( function ( key ) {
				var v = effective( key );
				if ( '' !== v && applies( schema[ key ] ) ) {
					out[ key ] = v;
				}
			} );
			return out;
		}

		function set( key, value ) {
			value = undefined === value || null === value ? '' : String( value );
			var base = undefined !== baseline[ key ] && null !== baseline[ key ] ? String( baseline[ key ] ) : '';
			if ( value === base || ( '' === value && '' === base ) ) {
				delete values[ key ];
			} else {
				values[ key ] = value;
			}
			refresh( key );
		}

		// --- skeleton -------------------------------------------------------
		root.classList.add( 'fdk-lb' );
		var controls = el( 'div', 'fdk-lb-controls' );
		var stage    = el( 'div', 'fdk-lb-stage' );
		var toolbar  = el( 'div', 'fdk-lb-toolbar' );
		var view     = el( 'div', 'fdk-lb-view' );
		var frames   = [ el( 'iframe', 'fdk-lb-frame is-front' ), el( 'iframe', 'fdk-lb-frame' ) ];
		var loading  = el( 'p', 'fdk-lb-loading' );
		var outBox   = el( 'div', 'fdk-lb-output' );

		frames.forEach( function ( f, n ) {
			f.title = t( 'previewTitle', 'Library preview' );
			f.setAttribute( 'loading', 'eager' );
			f.setAttribute( 'tabindex', n ? '-1' : '0' );
			if ( n ) {
				f.setAttribute( 'aria-hidden', 'true' );
			}
			view.appendChild( f );
		} );
		loading.textContent = t( 'loading', 'Updating the preview…' );
		loading.setAttribute( 'aria-live', 'polite' );
		view.appendChild( loading );

		// Toolbar: width, and (where the host can) whose eyes the preview uses.
		function segmented( label, items, current, onPick ) {
			var wrap = el( 'div', 'fdk-lb-seg' );
			wrap.setAttribute( 'role', 'group' );
			wrap.setAttribute( 'aria-label', label );
			var buttons = items.map( function ( item ) {
				var b = el( 'button', 'fdk-lb-seg-btn' );
				b.type        = 'button';
				b.textContent = item[ 1 ];
				b.setAttribute( 'aria-pressed', item[ 0 ] === current ? 'true' : 'false' );
				b.addEventListener( 'click', function () {
					buttons.forEach( function ( other ) {
						other.setAttribute( 'aria-pressed', other === b ? 'true' : 'false' );
					} );
					onPick( item[ 0 ] );
				} );
				wrap.appendChild( b );
				return b;
			} );
			return wrap;
		}

		toolbar.appendChild(
			segmented(
				t( 'width', 'Preview width' ),
				[ [ 'wide', t( 'desktop', 'Desktop' ) ], [ 'phone', t( 'phone', 'Phone' ) ] ],
				'wide',
				function ( w ) {
					view.classList.toggle( 'is-phone', 'phone' === w );
				}
			)
		);

		// A look applies to every layout, so a host may offer them all here. This
		// only changes what the preview shows; it is not part of the design.
		var shownLayout = cfg.preview && cfg.preview.layouts ? cfg.preview.layout : '';
		if ( shownLayout ) {
			toolbar.appendChild(
				segmented(
					t( 'previewLayout', 'Preview layout' ),
					cfg.preview.layouts,
					shownLayout,
					function ( layout ) {
						shownLayout = layout;
						schedulePreview();
					}
				)
			);
		}

		var as = cfg.preview && cfg.preview.as ? 'visitor' : '';
		if ( as ) {
			toolbar.appendChild(
				segmented(
					t( 'previewAs', 'Preview as' ),
					[ [ 'visitor', t( 'asVisitor', 'A visitor' ) ], [ 'me', t( 'asMe', 'Me' ) ] ],
					as,
					function ( who ) {
						as = who;
						schedulePreview();
					}
				)
			);
			var asNote = el( 'p', 'fdk-lb-note' );
			asNote.textContent = t( 'asNote', '“A visitor” shows the library to someone who is not logged in.' );
			toolbar.appendChild( asNote );
		}

		var reset = el( 'button', 'fdk-lb-reset' );
		reset.type        = 'button';
		reset.textContent = t( 'reset', 'Start again' );
		reset.addEventListener( 'click', function () {
			values = {};
			syncAll();
			refresh( 'layout' );
		} );
		toolbar.appendChild( reset );

		stage.appendChild( toolbar );
		stage.appendChild( view );

		// Output: the shortcode and a copy button. Host pages add their own
		// actions around the root and listen for the change event.
		var outLabel = el( 'label', 'fdk-lb-out-label' );
		var outText  = el( 'textarea', 'fdk-lb-code' );
		var copyBtn  = el( 'button', 'fdk-lb-copy' );
		var copyMsg  = el( 'span', 'fdk-lb-copied' );
		outText.id = id + '-code';
		outText.readOnly = true;
		outText.rows     = 2;
		outText.spellcheck = false;
		outLabel.setAttribute( 'for', outText.id );
		outLabel.textContent = t( 'shortcode', 'Your shortcode' );
		copyBtn.type        = 'button';
		copyBtn.textContent = t( 'copy', 'Copy shortcode' );
		copyMsg.setAttribute( 'role', 'status' );
		copyBtn.addEventListener( 'click', function () {
			var text = outText.value;
			var done = function () {
				copyMsg.textContent = t( 'copied', 'Copied' );
				window.setTimeout( function () {
					copyMsg.textContent = '';
				}, 2500 );
				emit( 'filedeck-builder:copy' );
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( done, function () {
					outText.select();
				} );
				return;
			}
			outText.select();
			try {
				document.execCommand( 'copy' );
				done();
			} catch ( e ) {
				// Selected for the visitor to copy by hand.
			}
		} );
		outText.addEventListener( 'focus', function () {
			outText.select();
		} );
		var outRow = el( 'div', 'fdk-lb-out-row' );
		outRow.appendChild( outText );
		outRow.appendChild( copyBtn );
		outBox.appendChild( outLabel );
		outBox.appendChild( outRow );
		outBox.appendChild( copyMsg );

		// --- controls -------------------------------------------------------
		function fieldId( key ) {
			return id + '-' + key;
		}

		function proBadge( opt, field ) {
			if ( 'pro' !== opt.tier ) {
				return;
			}
			var badge = el( 'span', 'fdk-lb-pro' );
			badge.textContent = t( 'pro', 'Pro' );
			field.querySelector( '.fdk-lb-label' ).appendChild( badge );
		}

		function textInput( opt, type, placeholder ) {
			var input = el( 'input', 'fdk-lb-input' );
			input.type = type;
			input.id   = fieldId( opt.key );
			if ( placeholder ) {
				input.placeholder = placeholder;
			}
			if ( 'number' === type ) {
				input.min = opt.min;
				input.max = opt.max;
				input.inputMode = 'numeric';
			}
			input.addEventListener( 'input', function () {
				var v = input.value.trim();
				if ( 'number' === type && '' !== v ) {
					// Mid-typing values outside the range (the "2" of "2024")
					// wait for the change event instead of being clamped.
					if ( ! /^-?\d+$/.test( v ) || +v < opt.min || +v > opt.max ) {
						return;
					}
					v = String( +v );
				}
				set( opt.key, v );
			} );
			if ( 'number' === type ) {
				input.addEventListener( 'change', function () {
					var v = input.value.trim();
					if ( '' !== v && /^-?\d+$/.test( v ) ) {
						v = String( Math.max( opt.min, Math.min( opt.max, +v ) ) );
						input.value = v;
					} else if ( '' !== v ) {
						input.value = Object.prototype.hasOwnProperty.call( values, opt.key ) ? values[ opt.key ] : '';
						return;
					}
					set( opt.key, v );
				} );
			}
			setters[ opt.key ] = function () {
				var v = Object.prototype.hasOwnProperty.call( values, opt.key ) ? values[ opt.key ] : '';
				if ( document.activeElement !== input ) {
					input.value = v;
				}
			};
			return input;
		}

		function choiceInput( opt ) {
			var select = el( 'select', 'fdk-lb-input' );
			select.id = fieldId( opt.key );
			var base = undefined !== baseline[ opt.key ] ? String( baseline[ opt.key ] ) : '';
			opt.choices.forEach( function ( c ) {
				var o = el( 'option' );
				o.value       = c[ 0 ];
				o.textContent = c[ 0 ] === base ? t( 'defaultChoice', '%s (default)' ).replace( '%s', c[ 1 ] ) : c[ 1 ];
				select.appendChild( o );
			} );
			select.addEventListener( 'change', function () {
				set( opt.key, select.value );
			} );
			setters[ opt.key ] = function () {
				var v = effective( opt.key );
				if ( v && opt.custom && ! select.querySelector( 'option[value="' + v.replace( /[^0-9]/g, '' ) + '"]' ) && /^\d+$/.test( v ) ) {
					var extra = el( 'option' );
					extra.value       = v;
					extra.textContent = opt.custom.replace( '%s', v );
					select.appendChild( extra );
				}
				select.value = v;
			};
			return select;
		}

		// A choice as picture cards: radios, so the arrow keys move between them.
		function cardsInput( opt ) {
			var wrap   = el( 'div', 'fdk-lb-styles' );
			var radios = opt.choices.map( function ( c ) {
				var card  = el( 'label', 'fdk-lb-style' );
				var radio = el( 'input' );
				var thumb = el( 'span', 'fdk-lb-style-thumb' );
				var name  = el( 'span', 'fdk-lb-style-name' );
				radio.type  = 'radio';
				radio.name  = fieldId( opt.key );
				radio.value = c[ 0 ];
				radio.addEventListener( 'change', function () {
					set( opt.key, radio.value );
				} );
				card.setAttribute( 'data-style', c[ 0 ] );
				thumb.setAttribute( 'aria-hidden', 'true' );
				[ 0, 1, 2, 3 ].forEach( function () {
					thumb.appendChild( el( 'i' ) );
				} );
				name.textContent = c[ 1 ];
				card.appendChild( radio );
				card.appendChild( thumb );
				card.appendChild( name );
				wrap.appendChild( card );
				return radio;
			} );
			wrap.id = fieldId( opt.key );
			wrap.setAttribute( 'role', 'radiogroup' );
			setters[ opt.key ] = function () {
				var v = effective( opt.key );
				radios.forEach( function ( r ) {
					r.checked = r.value === v;
				} );
			};
			return wrap;
		}

		function flagInput( opt, field ) {
			var box = el( 'input', 'fdk-lb-check' );
			box.type = 'checkbox';
			box.id   = fieldId( opt.key );
			box.addEventListener( 'change', function () {
				set( opt.key, box.checked ? '1' : '0' );
			} );
			setters[ opt.key ] = function () {
				box.checked = '1' === effective( opt.key );
			};
			field.classList.add( 'is-flag' );
			return box;
		}

		function colorInput( opt ) {
			var wrap   = el( 'div', 'fdk-lb-color' );
			var swatch = el( 'input', 'fdk-lb-swatch' );
			var hex    = el( 'input', 'fdk-lb-input' );
			var clear  = el( 'button', 'fdk-lb-linkbtn' );
			swatch.type = 'color';
			swatch.setAttribute( 'aria-label', t( 'pickColour', 'Pick a colour' ) );
			hex.type        = 'text';
			hex.id          = fieldId( opt.key );
			hex.maxLength   = 7;
			hex.spellcheck  = false;
			hex.placeholder = t( 'hexPlaceholder', 'e.g. #1e40af' );
			clear.type        = 'button';
			clear.textContent = t( 'useDefault', 'Use default' );
			swatch.addEventListener( 'input', function () {
				set( opt.key, swatch.value );
			} );
			hex.addEventListener( 'input', function () {
				var v = hex.value.trim();
				if ( '' === v || /^#[0-9a-f]{6}$/i.test( v ) || /^#[0-9a-f]{3}$/i.test( v ) ) {
					set( opt.key, v.toLowerCase() );
				}
			} );
			clear.addEventListener( 'click', function () {
				set( opt.key, '' );
			} );
			setters[ opt.key ] = function () {
				var v = effective( opt.key );
				wrap.classList.toggle( 'is-empty', '' === v );
				swatch.value = /^#[0-9a-f]{6}$/i.test( v ) ? v : '#ffffff';
				if ( document.activeElement !== hex ) {
					hex.value = v;
				}
				clear.hidden = ! Object.prototype.hasOwnProperty.call( values, opt.key );
			};
			wrap.appendChild( swatch );
			wrap.appendChild( hex );
			wrap.appendChild( clear );
			if ( palette.length ) {
				wrap.appendChild( paletteRow( opt ) );
			}
			return wrap;
		}

		// One button per theme colour, marked when it is the colour in use,
		// however that colour was chosen.
		function paletteRow( opt ) {
			var row   = el( 'div', 'fdk-lb-palette' );
			var chips = [];
			row.setAttribute( 'role', 'group' );
			row.setAttribute( 'aria-label', t( 'themeColours', 'Your theme\'s colours' ) );
			palette.forEach( function ( colour ) {
				var chip = el( 'button', 'fdk-lb-palette-chip' );
				chip.type             = 'button';
				chip.title            = colour.name;
				chip.style.background = colour.hex;
				chip.setAttribute( 'aria-label', colour.name );
				chip.addEventListener( 'click', function () {
					set( opt.key, colour.hex );
				} );
				chips.push( { hex: colour.hex, el: chip } );
				row.appendChild( chip );
			} );
			var draw = setters[ opt.key ];
			setters[ opt.key ] = function () {
				var v = effective( opt.key );
				draw();
				chips.forEach( function ( c ) {
					c.el.setAttribute( 'aria-pressed', c.hex === v ? 'true' : 'false' );
				} );
			};
			return row;
		}

		function termsInput( opt ) {
			var wrap  = el( 'div', 'fdk-lb-terms' );
			var terms = ( cfg.terms && cfg.terms[ opt.taxonomy ] ) || [];
			wrap.id = fieldId( opt.key );
			wrap.setAttribute( 'role', 'group' );
			if ( ! terms.length ) {
				var none = el( 'p', 'fdk-lb-note' );
				none.textContent = t( 'noTerms', 'None yet. Every document shows.' );
				wrap.appendChild( none );
				setters[ opt.key ] = function () {};
				return wrap;
			}
			var boxes = terms.map( function ( term ) {
				var label = el( 'label', 'fdk-lb-term' );
				var box   = el( 'input' );
				box.type  = 'checkbox';
				box.value = term[ 0 ];
				box.addEventListener( 'change', function () {
					var picked = boxes.filter( function ( b ) {
						return b.checked;
					} ).map( function ( b ) {
						return b.value;
					} );
					set( opt.key, picked.join( ',' ) );
				} );
				label.appendChild( box );
				label.appendChild( document.createTextNode( ' ' + term[ 1 ] ) );
				wrap.appendChild( label );
				return box;
			} );
			setters[ opt.key ] = function () {
				var picked = list( effective( opt.key ) );
				boxes.forEach( function ( b ) {
					b.checked = -1 !== picked.indexOf( b.value );
				} );
			};
			return wrap;
		}

		function columnsInput( opt ) {
			var wrap   = el( 'div', 'fdk-lb-cols' );
			var chips  = el( 'ol', 'fdk-lb-chips' );
			var add    = el( 'select', 'fdk-lb-input fdk-lb-col-add' );
			var known  = {};
			var groups = cfg.columnGroups || {};
			( cfg.columns || [] ).forEach( function ( c ) {
				known[ c.token ] = c;
			} );
			add.id = fieldId( opt.key );

			function labelFor( token ) {
				if ( known[ token ] ) {
					return known[ token ].label;
				}
				return token.replace( /^(cf|tax):/, '' ).replace( /[_-]+/g, ' ' );
			}

			function current() {
				return list( effective( opt.key ) );
			}

			function write( cols ) {
				set( opt.key, cols.join( ',' ) );
			}

			function iconButton( cls, label, glyph, onClick ) {
				var b = el( 'button', 'fdk-lb-chip-btn ' + cls );
				b.type = 'button';
				b.setAttribute( 'aria-label', label );
				b.textContent = glyph;
				b.addEventListener( 'click', onClick );
				return b;
			}

			function draw() {
				var cols = current();
				chips.textContent = '';
				cols.forEach( function ( token, n ) {
					var li   = el( 'li', 'fdk-lb-chip' );
					var name = el( 'span', 'fdk-lb-chip-name' );
					var label = labelFor( token );
					name.textContent = label;
					li.appendChild( name );
					if ( n > 0 ) {
						li.appendChild( iconButton( 'is-up', t( 'moveUp', 'Move %s up' ).replace( '%s', label ), '↑', function () {
							var next = current();
							next.splice( n - 1, 0, next.splice( n, 1 )[ 0 ] );
							write( next );
						} ) );
					}
					if ( n < cols.length - 1 ) {
						li.appendChild( iconButton( 'is-down', t( 'moveDown', 'Move %s down' ).replace( '%s', label ), '↓', function () {
							var next = current();
							next.splice( n + 1, 0, next.splice( n, 1 )[ 0 ] );
							write( next );
						} ) );
					}
					// The last column stays: a library with none falls back to
					// the default columns, which is not what an empty list says.
					if ( cols.length > 1 ) {
						li.appendChild( iconButton( 'is-remove', t( 'remove', 'Remove %s' ).replace( '%s', label ), '×', function () {
							var next = current();
							next.splice( n, 1 );
							write( next );
						} ) );
					}
					chips.appendChild( li );
				} );

				add.textContent = '';
				var first = el( 'option' );
				first.value       = '';
				first.textContent = t( 'addColumn', 'Add a column…' );
				add.appendChild( first );
				var byGroup = {};
				( cfg.columns || [] ).forEach( function ( c ) {
					if ( -1 !== cols.indexOf( c.token ) ) {
						return;
					}
					( byGroup[ c.group ] = byGroup[ c.group ] || [] ).push( c );
				} );
				Object.keys( byGroup ).forEach( function ( g ) {
					var og = el( 'optgroup' );
					og.label = groups[ g ] || g;
					byGroup[ g ].forEach( function ( c ) {
						var o = el( 'option' );
						o.value       = c.token;
						o.textContent = c.label;
						og.appendChild( o );
					} );
					add.appendChild( og );
				} );
			}

			add.addEventListener( 'change', function () {
				if ( add.value ) {
					var next = current();
					next.push( add.value );
					write( next );
				}
			} );
			setters[ opt.key ] = draw;
			wrap.appendChild( chips );
			wrap.appendChild( add );
			return wrap;
		}

		var groupEls = {};
		var palette  = cfg.palette || [];
		Object.keys( cfg.groups || {} ).forEach( function ( g, n ) {
			var details = el( 'details', 'fdk-lb-group' );
			var summary = el( 'summary', 'fdk-lb-group-title' );
			summary.textContent = cfg.groups[ g ];
			details.appendChild( summary );
			if ( 0 === n || -1 !== ( cfg.openGroups || [] ).indexOf( g ) ) {
				details.open = true;
			}
			details.setAttribute( 'data-group', g );
			groupEls[ g ] = details;
			controls.appendChild( details );
		} );

		order.forEach( function ( key ) {
			var opt   = schema[ key ];
			var group = groupEls[ opt.group ];
			if ( ! group ) {
				return;
			}
			var field = el( 'div', 'fdk-lb-field' );
			var label = el( 'label', 'fdk-lb-label' );
			var input;
			field.setAttribute( 'data-key', key );
			label.setAttribute( 'for', fieldId( key ) );
			label.textContent = opt.label;
			field.appendChild( label );

			var base = undefined !== baseline[ key ] ? String( baseline[ key ] ) : '';
			switch ( opt.type ) {
				case 'choice':
					if ( 'cards' === opt.control ) {
						input = cardsInput( opt );
						label.removeAttribute( 'for' );
						label.id = fieldId( key ) + '-label';
						input.setAttribute( 'aria-labelledby', label.id );
						break;
					}
					input = choiceInput( opt );
					break;
				case 'flag':
					input = flagInput( opt, field );
					break;
				case 'number':
					input = textInput( opt, 'number', base );
					break;
				case 'url':
					input = textInput( opt, 'url', base || t( 'urlPlaceholder', 'https://' ) );
					break;
				case 'length':
					input = textInput( opt, 'text', base || t( 'lengthPlaceholder', 'e.g. 600px' ) );
					break;
				case 'ids':
					input = textInput( opt, 'text', t( 'idsPlaceholder', 'e.g. 12, 15' ) );
					break;
				case 'color':
					input = colorInput( opt );
					label.setAttribute( 'for', fieldId( key ) );
					break;
				case 'terms':
					input = termsInput( opt );
					label.removeAttribute( 'for' );
					label.id = fieldId( key ) + '-label';
					input.setAttribute( 'aria-labelledby', label.id );
					break;
				case 'columns':
					input = columnsInput( opt );
					label.textContent = opt.label;
					break;
				default:
					input = textInput( opt, 'text', base );
			}
			if ( 'flag' === opt.type ) {
				field.insertBefore( input, label );
			} else {
				field.appendChild( input );
			}
			proBadge( opt, field );
			if ( opt.help ) {
				var help = el( 'p', 'fdk-lb-help' );
				help.id = fieldId( key ) + '-help';
				help.textContent = opt.help;
				field.appendChild( help );
				var described = 'flag' === opt.type || 'choice' === opt.type || 'number' === opt.type ? input : field.querySelector( 'input, select' );
				if ( described ) {
					described.setAttribute( 'aria-describedby', help.id );
				}
			}
			if ( false === opt.available ) {
				field.classList.add( 'is-locked' );
				Array.prototype.forEach.call( field.querySelectorAll( 'input, select, button' ), function ( c ) {
					c.disabled = true;
				} );
				var locked = el( 'p', 'fdk-lb-help' );
				locked.textContent = t( 'needsPro', 'Available with FileDeck Pro.' );
				field.appendChild( locked );
			}
			fields[ key ] = field;
			group.appendChild( field );
		} );

		Object.keys( groupEls ).forEach( function ( g ) {
			if ( ! groupEls[ g ].querySelector( '.fdk-lb-field' ) ) {
				controls.removeChild( groupEls[ g ] );
			}
		} );
		if ( controls.firstElementChild && ! controls.querySelector( 'details[open]' ) ) {
			controls.firstElementChild.open = true;
		}

		root.appendChild( controls );
		if ( cfg.controlsOnly ) {
			root.classList.add( 'is-controls-only' );
		} else {
			root.appendChild( stage );
		}
		if ( ! cfg.noShortcode ) {
			root.appendChild( outBox );
		}

		// --- refresh cycle --------------------------------------------------
		function syncAll() {
			order.forEach( function ( key ) {
				if ( setters[ key ] ) {
					setters[ key ]();
				}
			} );
		}

		function emit( name ) {
			var detail = { values: output(), shortcode: shortcode() };
			var ev;
			try {
				ev = new CustomEvent( name, { detail: detail, bubbles: true } );
			} catch ( e ) {
				ev = document.createEvent( 'CustomEvent' );
				ev.initCustomEvent( name, true, false, detail );
			}
			root.dispatchEvent( ev );
		}

		var urlTimer;
		function syncUrl() {
			if ( ! cfg.syncParam || ! window.history || ! window.history.replaceState ) {
				return;
			}
			window.clearTimeout( urlTimer );
			urlTimer = window.setTimeout( function () {
				var u  = new URL( window.location.href );
				var sc = shortcode();
				// A one-off import link has done its job once the builder holds
				// the design; left in place, a reload would import it again.
				( cfg.dropParams || [] ).forEach( function ( p ) {
					u.searchParams.delete( p );
				} );
				if ( '[filedeck]' === sc ) {
					u.searchParams.delete( cfg.syncParam );
				} else {
					u.searchParams.set( cfg.syncParam, sc );
				}
				window.history.replaceState( window.history.state, '', u.toString() );
			}, 400 );
		}

		function refresh( changed ) {
			if ( setters[ changed ] ) {
				setters[ changed ]();
			}
			order.forEach( function ( key ) {
				if ( fields[ key ] ) {
					fields[ key ].hidden = ! applies( schema[ key ] );
				}
			} );
			outText.value = shortcode();
			syncUrl();
			emit( 'filedeck-builder:change' );
			schedulePreview();
		}

		// --- preview --------------------------------------------------------
		var timer;
		var seq     = 0;
		var front   = 0;
		var lastUrl = '';

		function previewUrl() {
			var u = new URL( cfg.preview.url, window.location.href );
			var params = cfg.preview.params || {};
			Object.keys( params ).forEach( function ( k ) {
				u.searchParams.set( k, params[ k ] );
			} );
			var vals = previewValues();
			Object.keys( vals ).forEach( function ( k ) {
				u.searchParams.set( 'fdk_lb[' + k + ']', vals[ k ] );
			} );
			if ( shownLayout ) {
				u.searchParams.set( 'fdk_lb[layout]', shownLayout );
			}
			if ( as ) {
				u.searchParams.set( 'fdk_lb_as', as );
			}
			return u.toString();
		}

		function schedulePreview() {
			if ( ! cfg.preview || ! cfg.preview.url ) {
				return;
			}
			window.clearTimeout( timer );
			view.classList.add( 'is-loading' );
			timer = window.setTimeout( loadPreview, 350 );
		}

		function loadPreview() {
			var url = previewUrl();
			if ( url === lastUrl ) {
				view.classList.remove( 'is-loading' );
				return;
			}
			lastUrl = url;
			var mine = ++seq;
			var back = frames[ 1 - front ];
			back.onload = function () {
				if ( mine !== seq ) {
					return;
				}
				var old = frames[ front ];
				back.classList.add( 'is-front' );
				back.removeAttribute( 'aria-hidden' );
				back.setAttribute( 'tabindex', '0' );
				old.classList.remove( 'is-front' );
				old.setAttribute( 'aria-hidden', 'true' );
				old.setAttribute( 'tabindex', '-1' );
				front = 1 - front;
				view.classList.remove( 'is-loading' );
				emit( 'filedeck-builder:preview' );
			};
			back.src = url;
		}

		// --- start ----------------------------------------------------------
		Object.keys( cfg.values || {} ).forEach( function ( key ) {
			if ( schema[ key ] ) {
				values[ key ] = String( cfg.values[ key ] );
			}
		} );
		syncAll();
		refresh( 'layout' );

		return {
			values: output,
			all: previewValues,
			shortcode: shortcode,
			set: function ( next ) {
				values = {};
				Object.keys( next || {} ).forEach( function ( key ) {
					if ( schema[ key ] ) {
						values[ key ] = String( next[ key ] );
					}
				} );
				syncAll();
				refresh( 'layout' );
			},
			element: root
		};
	}

	window.FileDeckBuilder = { mount: mount };

	// Hosts that only need the default wiring mark a root with
	// data-fdk-builder="<global config name>".
	function autoMount() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-fdk-builder]' ), function ( root ) {
			if ( root.getAttribute( 'data-fdk-builder-ready' ) ) {
				return;
			}
			var cfg = window[ root.getAttribute( 'data-fdk-builder' ) ];
			if ( cfg && mount( root, cfg ) ) {
				root.setAttribute( 'data-fdk-builder-ready', '1' );
			}
		} );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', autoMount );
	} else {
		autoMount();
	}
}() );
