/**
 * Gather Grove — Colour swatches.
 *
 * A click on a swatch writes its hex into the input the row is for, then
 * tells that input what happened: through `wpColorPicker` when the input is
 * wrapped by one (so the picker's own change handler runs and its button
 * repaints), and through `input` + `change` events otherwise. Delegated on
 * the document, so rows rendered after load — a builder's block card, a
 * repeated settings row — work without being wired.
 *
 * Vanilla, dependency-free; jQuery is only touched when the picker is there.
 */
( function () {
	'use strict';

	function fieldFor( row ) {
		var id = row.getAttribute( 'data-gg-swatches-for' );

		return id ? document.getElementById( id ) : null;
	}

	function mark( row, hex ) {
		var swatches = row.querySelectorAll( '.gg-swatch' );

		for ( var i = 0; i < swatches.length; i++ ) {
			swatches[ i ].classList.toggle(
				'is-active',
				hex !== '' && swatches[ i ].getAttribute( 'data-gg-swatch' ) === hex
			);
		}
	}

	function fill( input, hex ) {
		var $ = window.jQuery;

		// 🔑 Through the picker when there is one: setting `.value` behind
		// wp-color-picker's back leaves its button the old colour and skips
		// the change callback the screen relies on.
		if ( $ && $.fn && $.fn.wpColorPicker && $( input ).closest( '.wp-picker-container' ).length ) {
			$( input ).wpColorPicker( 'color', hex );

			return;
		}

		input.value = hex;
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	document.addEventListener( 'click', function ( event ) {
		var swatch = event.target && event.target.closest ? event.target.closest( '.gg-swatch[data-gg-swatch]' ) : null;

		if ( ! swatch || swatch.disabled ) {
			return;
		}

		var row = swatch.closest( '[data-gg-swatches-for]' );
		var input = row ? fieldFor( row ) : null;

		if ( ! input ) {
			return;
		}

		event.preventDefault();

		var hex = String( swatch.getAttribute( 'data-gg-swatch' ) || '' ).toLowerCase();

		fill( input, hex );
		mark( row, hex );
		closeAll();
	} );

	// ── The compact row's "More colours" popover ─────────────────────

	function closeAll() {
		var open = document.querySelectorAll( '.gg-swatches__all:not([hidden])' );

		for ( var i = 0; i < open.length; i++ ) {
			open[ i ].hidden = true;

			var more = open[ i ].parentNode.querySelector( '.gg-swatches__more' );

			if ( more ) {
				more.setAttribute( 'aria-expanded', 'false' );
			}
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var more = event.target && event.target.closest ? event.target.closest( '.gg-swatches__more' ) : null;

		if ( ! more ) {
			// A click anywhere else closes an open library.
			if ( ! ( event.target.closest && event.target.closest( '.gg-swatches__all' ) ) ) {
				closeAll();
			}

			return;
		}

		event.preventDefault();

		var all = more.parentNode.querySelector( '.gg-swatches__all' );
		var opening = all && all.hidden;

		closeAll();

		if ( all && opening ) {
			all.hidden = false;
			more.setAttribute( 'aria-expanded', 'true' );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key ) {
			closeAll();
		}
	} );

	// Reflect a value typed or picked elsewhere.
	document.addEventListener( 'change', function ( event ) {
		var input = event.target;

		if ( ! input || ! input.id ) {
			return;
		}

		var rows = document.querySelectorAll( '[data-gg-swatches-for="' + input.id + '"]' );

		for ( var i = 0; i < rows.length; i++ ) {
			mark( rows[ i ], String( input.value || '' ).toLowerCase() );
		}
	}, true );

	// The initial state.
	var rows = document.querySelectorAll( '[data-gg-swatches-for]' );

	for ( var i = 0; i < rows.length; i++ ) {
		var input = fieldFor( rows[ i ] );

		if ( input ) {
			mark( rows[ i ], String( input.value || '' ).toLowerCase() );
		}
	}
} )();
