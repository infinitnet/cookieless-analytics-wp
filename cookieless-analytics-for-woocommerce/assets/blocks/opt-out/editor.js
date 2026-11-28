/**
 * Editor side of the opt-out block (cawp/opt-out). Plain JavaScript on wp.blocks, wp.blockEditor, wp.element and
 * wp.components, printed inline by PHP; no build step. The block is dynamic: save() returns null and the server
 * renders the button. The preview mirrors OptOutBlock::button_presentation() in PHP.
 */
( function ( wp, data ) {
	if ( ! wp || ! wp.blocks || ! wp.blockEditor || ! wp.element || ! wp.components || ! data ) {
		return;
	}
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var be = wp.blockEditor;
	var wc = wp.components;

	function slug( v ) {
		return typeof v === 'string' && /^[a-z0-9][a-z0-9-]{0,63}$/.test( v ) ? v : '';
	}

	function cssValue( v ) {
		if ( typeof v === 'number' ) {
			return isFinite( v ) ? String( v ) : '';
		}
		if ( typeof v !== 'string' ) {
			return '';
		}
		v = v.trim();
		var m = /^var:([a-z0-9-]+(?:\|[a-z0-9-]+)+)$/i.exec( v );
		if ( m ) {
			return 'var(--wp--' + m[ 1 ].toLowerCase().split( '|' ).join( '--' ) + ')';
		}
		if ( ! v || v.length > 64 || /[;{}<>"'\\@]|\/\*|url\s*\(|expression\s*\(/i.test( v ) ) {
			return '';
		}
		return v;
	}

	function applyValue( value, preset, prop, classForm, out, flag ) {
		if ( typeof value !== 'string' || ! value.trim() ) {
			return;
		}
		var prefix = 'var:preset|' + preset + '|';
		if ( value.indexOf( prefix ) === 0 ) {
			var s = slug( value.slice( prefix.length ) );
			if ( ! s ) {
				return;
			}
			out.classes.push( classForm.replace( '%s', s ) );
		} else {
			var c = cssValue( value );
			if ( ! c ) {
				return;
			}
			out.style[ prop ] = c;
		}
		if ( flag ) {
			out.classes.push( flag );
		}
	}

	function presentation( a ) {
		var out = { classes: [ 'wp-element-button', 'cawp-optout' ], style: {} };
		var style = a.style || {};
		var color = style.color || {};
		var type = style.typography || {};
		var spacing = style.spacing || {};
		if ( slug( a.textColor ) ) {
			out.classes.push( 'has-text-color', 'has-' + a.textColor + '-color' );
		} else {
			applyValue( color.text, 'color', 'color', 'has-%s-color', out, 'has-text-color' );
		}
		if ( slug( a.backgroundColor ) ) {
			out.classes.push( 'has-background', 'has-' + a.backgroundColor + '-background-color' );
		} else {
			applyValue( color.background, 'color', 'backgroundColor', 'has-%s-background-color', out, 'has-background' );
		}
		if ( slug( a.fontSize ) ) {
			out.classes.push( 'has-' + a.fontSize + '-font-size' );
		} else {
			applyValue( type.fontSize, 'font-size', 'fontSize', 'has-%s-font-size', out, '' );
		}
		var lh = cssValue( type.lineHeight );
		if ( lh ) {
			out.style.lineHeight = lh;
		}
		var p = spacing.padding;
		if ( p && typeof p === 'object' ) {
			[ 'top', 'right', 'bottom', 'left' ].forEach( function ( side ) {
				var v = cssValue( p[ side ] );
				if ( v ) {
					out.style[ 'padding' + side.charAt( 0 ).toUpperCase() + side.slice( 1 ) ] = v;
				}
			} );
		} else if ( cssValue( p ) ) {
			out.style.padding = cssValue( p );
		}
		return out;
	}

	wp.blocks.registerBlockType( data.name, {
		edit: function ( props ) {
			var a = props.attributes;
			var blockProps = be.useBlockProps( a.align === 'center' ? { style: { textAlign: 'center' } } : {} );
			var look = presentation( a );
			return el(
				Fragment,
				null,
				el(
					be.InspectorControls,
					null,
					el(
						wc.PanelBody,
						{ title: data.panel },
						el( wc.TextControl, {
							label: data.fieldOff,
							value: a.label || '',
							placeholder: data.labelOff,
							help: data.help,
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
							onChange: function ( v ) {
								props.setAttributes( { label: v } );
							},
						} ),
						el( wc.TextControl, {
							label: data.fieldOn,
							value: a.labelOut || '',
							placeholder: data.labelOn,
							help: data.editorNotice,
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
							onChange: function ( v ) {
								props.setAttributes( { labelOut: v } );
							},
						} )
					)
				),
				el(
					'div',
					blockProps,
					el(
						'button',
						{ type: 'button', className: look.classes.join( ' ' ), style: look.style, tabIndex: -1 },
						a.label || data.labelOff
					)
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp, window.cawpOptOutEditor );
