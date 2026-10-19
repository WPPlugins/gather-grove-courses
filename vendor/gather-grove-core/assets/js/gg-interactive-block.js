/**
 * The block-editor block `gather-grove/interactive` (core 0.73.0, spec §7.2).
 *
 * Plain JS on the `wp.*` globals, no build step. The settings form is
 * generated from the widget's option schema (the same types the course
 * builder and the Elementor widget read), and the canvas shows the real
 * widget: the markup comes from the preview route and is mounted by the
 * runtime the canvas already loaded. The front end is rendered on the server.
 *
 * Reads `window.ggInteractiveBlock` ({ widgets, previewUrl, i18n }).
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	var cfg = window.ggInteractiveBlock || {};
	var i18n = cfg.i18n || {};
	// 0.83.0: wp-i18n is a declared dependency; core's JSON translates this.
	var __ = wp.i18n ? wp.i18n.__ : function ( text ) {
		return text;
	};
	var widgets = Array.isArray( cfg.widgets ) ? cfg.widgets : [];
	var h = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var be = wp.blockEditor;
	var c = wp.components;

	function bySlug( slug ) {
		for ( var i = 0; i < widgets.length; i++ ) {
			if ( widgets[ i ].slug === slug ) {
				return widgets[ i ];
			}
		}
		return null;
	}

	function fmt( str, n ) {
		return String( str || '' ).replace( '%d', String( n ) );
	}

	function current( option, value ) {
		return undefined === value ? option.default : value;
	}

	/**
	 * One option's control. `onChange( value )` with `undefined` removes the
	 * key, so a cleared field falls back to the widget's default.
	 */
	function control( key, option, value, onChange ) {
		var label = option.label || key;
		var help = option.help || undefined;

		switch ( option.type ) {
			case 'number':
				return h( c.TextControl, {
					key: key,
					label: label,
					help: help,
					type: 'number',
					min: null === option.min ? undefined : option.min,
					max: null === option.max ? undefined : option.max,
					step: option.step || 'any',
					value: undefined === current( option, value ) ? '' : String( current( option, value ) ),
					onChange: function ( v ) {
						onChange( '' === v ? undefined : Number( v ) );
					},
				} );

			case 'select':
				return h( c.SelectControl, {
					key: key,
					label: label,
					help: help,
					value: current( option, value ) || '',
					options: Object.keys( option.choices || {} ).map( function ( k ) {
						return { value: k, label: option.choices[ k ] };
					} ),
					onChange: onChange,
				} );

			case 'bool':
				return h( c.ToggleControl, {
					key: key,
					label: label,
					help: help,
					checked: !! current( option, value ),
					onChange: onChange,
				} );

			case 'html':
				return h( c.TextareaControl, {
					key: key,
					label: label,
					help: help,
					value: current( option, value ) || '',
					onChange: onChange,
				} );

			case 'list':
				var list = current( option, value );
				return h( c.TextControl, {
					key: key,
					label: label,
					help: help || i18n.listHelp,
					value: Array.isArray( list ) ? list.join( ', ' ) : '',
					onChange: function ( v ) {
						onChange(
							v.split( ',' ).map( function ( s ) {
								return s.trim();
							} ).filter( Boolean )
						);
					},
				} );

			case 'attachment':
				return h(
					'div',
					{ key: key, className: 'gg-interactive-block__media' },
					h( 'p', { className: 'components-base-control__label' }, label ),
					h(
						be.MediaUploadCheck,
						null,
						h( be.MediaUpload, {
							allowedTypes: [ option.media ],
							value: value || undefined,
							onSelect: function ( media ) {
								onChange( media && media.id ? media.id : undefined );
							},
							render: function ( p ) {
								return h(
									c.Button,
									{ variant: 'secondary', onClick: p.open },
									value ? i18n.replace : ( 'audio' === option.media ? i18n.chooseAudio : i18n.chooseImage )
								);
							},
						} )
					),
					value
						? h( c.Button, { variant: 'link', isDestructive: true, onClick: function () {
							onChange( undefined );
						} }, i18n.remove )
						: null
				);

			case 'items':
				return items( key, option, value, onChange );

			default: // text, note.
				return h( c.TextControl, {
					key: key,
					label: label,
					help: help,
					value: current( option, value ) || '',
					onChange: onChange,
				} );
		}
	}

	function items( key, option, value, onChange ) {
		var rows = Array.isArray( value ) ? value : [];
		var max = option.max || 20;

		function update( index, fkey, fvalue ) {
			var next = rows.map( function ( row, i ) {
				if ( i !== index ) {
					return row;
				}
				var copy = Object.assign( {}, row );
				if ( undefined === fvalue ) {
					delete copy[ fkey ];
				} else {
					copy[ fkey ] = fvalue;
				}
				return copy;
			} );
			onChange( next );
		}

		function move( index, delta ) {
			var next = rows.slice();
			var to = index + delta;
			if ( to < 0 || to >= next.length ) {
				return;
			}
			var tmp = next[ index ];
			next[ index ] = next[ to ];
			next[ to ] = tmp;
			onChange( next );
		}

		return h(
			'div',
			{ key: key, className: 'gg-interactive-block__items' },
			h( 'p', { className: 'components-base-control__label' }, option.label || key ),
			rows.map( function ( row, index ) {
				return h(
					c.PanelBody,
					{ key: index, title: fmt( i18n.itemN, index + 1 ), initialOpen: index === rows.length - 1 },
					Object.keys( option.fields || {} ).map( function ( fkey ) {
						return control( fkey, option.fields[ fkey ], row[ fkey ], function ( v ) {
							update( index, fkey, v );
						} );
					} ),
					h(
						'div',
						{ className: 'gg-interactive-block__row-actions' },
						h( c.Button, { variant: 'tertiary', disabled: 0 === index, onClick: function () {
							move( index, -1 );
						} }, i18n.moveUp ),
						h( c.Button, { variant: 'tertiary', disabled: index === rows.length - 1, onClick: function () {
							move( index, 1 );
						} }, i18n.moveDown ),
						h( c.Button, { variant: 'link', isDestructive: true, onClick: function () {
							onChange( rows.filter( function ( r, i ) {
								return i !== index;
							} ) );
						} }, i18n.remove )
					)
				);
			} ),
			rows.length < max
				? h( c.Button, { variant: 'secondary', onClick: function () {
					onChange( rows.concat( [ {} ] ) );
				} }, '+ ' + i18n.add )
				: null
		);
	}

	/**
	 * The real widget in the canvas. Requests are debounced while the author
	 * types, and an answer for settings that have since changed is dropped.
	 */
	function Preview( props ) {
		var ref = useRef( null );
		var state = useState( { html: '', error: false, loading: true } );
		var view = state[ 0 ];
		var setView = state[ 1 ];
		var key = JSON.stringify( [ props.widget, props.config, props.caption ] );

		useEffect( function () {
			var alive = true;
			var timer = setTimeout( function () {
				wp.apiFetch( {
					path: cfg.previewUrl,
					method: 'POST',
					data: { widget: props.widget, config: props.config, caption: props.caption },
				} ).then( function ( res ) {
					if ( alive ) {
						setView( { html: res && res.html ? res.html : '', error: false, loading: false } );
					}
				} ).catch( function () {
					if ( alive ) {
						setView( { html: '', error: true, loading: false } );
					}
				} );
			}, 400 );
			return function () {
				alive = false;
				clearTimeout( timer );
			};
		}, [ key ] );

		useEffect( function () {
			var node = ref.current;
			if ( ! node || ! view.html ) {
				return;
			}
			var win = node.ownerDocument && node.ownerDocument.defaultView;
			if ( win && win.ggInteractive ) {
				win.ggInteractive.mount( node );
			}
		}, [ view.html ] );

		if ( view.error ) {
			return h( c.Notice, { status: 'warning', isDismissible: false }, i18n.previewError );
		}
		if ( view.loading && ! view.html ) {
			return h( 'p', null, h( c.Spinner ), ' ', i18n.loading );
		}
		return h( 'div', { ref: ref, className: 'gg-interactive-block__preview', dangerouslySetInnerHTML: { __html: view.html } } );
	}

	function Edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;
		var blockProps = be.useBlockProps();
		var def = bySlug( a.widget );
		var config = a.config && 'object' === typeof a.config && ! Array.isArray( a.config ) ? a.config : {};

		useEffect( function () {
			if ( ! a.instance ) {
				set( { instance: 'b' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 7 ) } );
			}
		}, [] );

		var picker = h( c.SelectControl, {
			label: i18n.widget,
			value: a.widget,
			options: [ { value: '', label: i18n.choose } ].concat(
				widgets.map( function ( w ) {
					return { value: w.slug, label: w.provider ? w.label + ' — ' + w.provider : w.label };
				} )
			),
			onChange: function ( slug ) {
				set( { widget: slug, config: {} } );
			},
		} );

		var inspector = h(
			be.InspectorControls,
			null,
			h(
				c.PanelBody,
				{ title: i18n.title },
				picker,
				h( c.TextControl, { label: i18n.caption, value: a.caption, onChange: function ( v ) {
					set( { caption: v } );
				} } )
			),
			def
				? h(
					c.PanelBody,
					{ title: i18n.settings },
					Object.keys( def.options || {} ).map( function ( key ) {
						return control( key, def.options[ key ], config[ key ], function ( v ) {
							var next = Object.assign( {}, config );
							if ( undefined === v ) {
								delete next[ key ];
							} else {
								next[ key ] = v;
							}
							set( { config: next } );
						} );
					} )
				)
				: null
		);

		var body = def
			? h( Preview, { widget: a.widget, config: config, caption: a.caption } )
			: h( c.Placeholder, { icon: 'welcome-learn-more', label: i18n.title, instructions: widgets.length ? i18n.description : i18n.noWidgets }, widgets.length ? picker : null );

		return h( 'div', blockProps, inspector, body );
	}

	wp.blocks.registerBlockType( 'gather-grove/interactive', {
		apiVersion: 3,
		title: i18n.title || __( 'Interactive', 'gather-grove-core' ),
		description: i18n.description,
		category: 'widgets',
		icon: 'welcome-learn-more',
		keywords: [ 'flashcards', 'hotspots', 'compare', 'steps' ],
		attributes: {
			widget: { type: 'string', default: '' },
			config: { type: 'object', default: {} },
			caption: { type: 'string', default: '' },
			instance: { type: 'string', default: '' },
		},
		supports: { html: false, align: [ 'wide', 'full' ] },
		edit: Edit,
		save: function () {
			return null;
		},
	} );
} )( window.wp );
