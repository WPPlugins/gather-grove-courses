/**
 * Gather Grove → Settings → Brand (core 0.64.0, ADR 0016).
 *
 * The screen's behaviour, moved from Booking's inline scripts: color pickers,
 * the studio logo picker, the palette picker, the first-run "Adopt my site
 * brand" choice, the brand Variables panel (save + re-sync) and the
 * click-to-copy swatches. Config arrives as `window.ggBrandSettings`
 * (BrandSettingsPage::enqueue()). Every AJAX action and nonce is unchanged
 * from Booking's.
 */
( function ( $ ) {
	'use strict';

	var cfg  = window.ggBrandSettings || {};
	var i18n = cfg.i18n || {};

	function setText( el, msg ) {
		if ( el ) {
			el.textContent = msg;
		}
	}

	function setDisabled( els, disabled ) {
		els.forEach( function ( el ) {
			if ( el ) {
				el.disabled = disabled;
			}
		} );
	}

	/**
	 * POST an admin-ajax action with the screen's nonce. Reloads on success;
	 * otherwise shows the server's message (or a generic one) and re-enables.
	 */
	function post( action, extra, status, buttons ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );
		Object.keys( extra || {} ).forEach( function ( k ) {
			body.append( k, extra[ k ] );
		} );

		setDisabled( buttons, true );

		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
					return;
				}
				setText( status, ( res && res.data && res.data.message ) ? res.data.message : i18n.error );
				setDisabled( buttons, false );
			} )
			.catch( function () {
				setText( status, i18n.error );
				setDisabled( buttons, false );
			} );
	}

	function initColorPickers() {
		if ( ! $ || typeof $.fn.wpColorPicker !== 'function' ) {
			return;
		}
		$( '.gg-brand-color-picker' ).wpColorPicker( { palettes: cfg.pickerPalette || true } );
	}

	function initLogo() {
		var upload = document.getElementById( 'gg-brand-upload-logo' );
		var remove = document.getElementById( 'gg-brand-remove-logo' );
		var input  = document.getElementById( 'gg_studio_logo_id' );
		var slot   = document.getElementById( 'gg-brand-logo-preview' );
		if ( ! upload || ! input ) {
			return;
		}

		upload.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			if ( typeof wp === 'undefined' || ! wp.media ) {
				return;
			}
			var frame = wp.media( {
				title: i18n.logoTitle,
				button: { text: i18n.logoButton },
				library: { type: 'image' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON();
				input.value = attachment.id;
				if ( slot ) {
					var img = document.createElement( 'img' );
					img.src = ( attachment.sizes && attachment.sizes.medium ) ? attachment.sizes.medium.url : attachment.url;
					img.alt = '';
					slot.replaceChildren( img );
				}
				if ( remove ) {
					remove.hidden = false;
				}
			} );
			frame.open();
		} );

		if ( remove ) {
			remove.addEventListener( 'click', function () {
				input.value = '0';
				if ( slot ) {
					slot.replaceChildren();
				}
				remove.hidden = true;
			} );
		}
	}

	function initPalettes() {
		document.querySelectorAll( '.gg-brand-palette-grid' ).forEach( function ( grid ) {
			var ctx    = grid.getAttribute( 'data-gg-context' );
			var status = grid.parentNode ? grid.parentNode.querySelector( '.gg-brand-palette-status' ) : null;

			grid.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest( '[data-gg-palette]' );
				if ( ! btn || ! grid.contains( btn ) ) {
					return;
				}
				// The first-run card is itself the choice; elsewhere, confirm the replace.
				if ( 'firstrun' !== ctx && ! window.confirm( i18n.confirmApply ) ) {
					return;
				}
				setText( status, i18n.applying );
				post(
					'gather_grove_brand_apply_palette',
					{ palette: btn.getAttribute( 'data-gg-palette' ) },
					status,
					Array.prototype.slice.call( grid.querySelectorAll( '[data-gg-palette]' ) )
				);
			} );
		} );
	}

	function initFirstRun() {
		var adopt  = document.getElementById( 'gg-brand-adopt' );
		var status = document.getElementById( 'gg-brand-firstrun-status' );
		if ( ! adopt ) {
			return;
		}
		adopt.addEventListener( 'click', function () {
			setText( status, i18n.working );
			post( 'gather_grove_brand_adopt', null, status, [ adopt ] );
		} );
	}

	function initVariablesPanel() {
		var panel  = document.getElementById( 'gg-brand-variables-panel' );
		var save   = document.getElementById( 'gg-brand-vars-save' );
		var resync = document.getElementById( 'gg-brand-resync' );
		var status = document.getElementById( 'gg-brand-vars-status' );

		// Collapsed by default once set up; remember the studio's last choice.
		if ( panel ) {
			try {
				if ( '1' === window.localStorage.getItem( 'gatherGroveBrandPanelOpen' ) ) {
					panel.open = true;
				}
			} catch ( e ) {}
			panel.addEventListener( 'toggle', function () {
				try {
					window.localStorage.setItem( 'gatherGroveBrandPanelOpen', panel.open ? '1' : '0' );
				} catch ( e ) {}
			} );
		}

		if ( save ) {
			save.addEventListener( 'click', function () {
				var extra = {};
				document.querySelectorAll( '.gg-brand-var' ).forEach( function ( el ) {
					extra[ 'values[' + el.getAttribute( 'data-key' ) + ']' ] = el.value;
				} );
				setText( status, i18n.saving );
				post( 'gather_grove_brand_save_variables', extra, status, [ save, resync ] );
			} );
		}

		if ( resync ) {
			resync.addEventListener( 'click', function () {
				if ( ! window.confirm( i18n.confirmResync ) ) {
					return;
				}
				setText( status, i18n.resyncing );
				post( 'gather_grove_brand_resync', null, status, [ save, resync ] );
			} );
		}
	}

	function initSwatches() {
		var grid   = document.querySelector( '.gg-brand-swatches' );
		var status = document.querySelector( '.gg-brand-swatch-status' );
		if ( ! grid ) {
			return;
		}

		function flash( btn, hex ) {
			setText( status, ( i18n.copied || '%s' ).replace( '%s', hex ) );
			btn.classList.add( 'is-copied' );
			setTimeout( function () {
				btn.classList.remove( 'is-copied' );
			}, 1200 );
		}

		function legacyCopy( hex, btn ) {
			var tmp = document.createElement( 'input' );
			tmp.value = hex;
			document.body.appendChild( tmp );
			tmp.select();
			try {
				document.execCommand( 'copy' );
				flash( btn, hex );
			} catch ( e ) {
				setText( status, i18n.copyFailed );
			}
			tmp.remove();
		}

		grid.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '[data-gg-copy]' );
			if ( ! btn || ! grid.contains( btn ) ) {
				return;
			}
			var hex = btn.getAttribute( 'data-gg-copy' );
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( hex ).then(
					function () {
						flash( btn, hex );
					},
					function () {
						legacyCopy( hex, btn );
					}
				);
			} else {
				legacyCopy( hex, btn );
			}
		} );
	}

	function init() {
		if ( ! document.querySelector( '.gg-brand-settings' ) ) {
			return; // Another Settings tab.
		}
		initColorPickers();
		initLogo();
		initPalettes();
		initFirstRun();
		initVariablesPanel();
		initSwatches();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )( window.jQuery );
