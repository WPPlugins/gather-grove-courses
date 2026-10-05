/**
 * `gg/hotspots` — an image with numbered points; open one to read its note
 * (core 0.72.0, spec §6 wave 1).
 *
 * Config: { image: { url, width, height, alt } | null,
 *           points: [ { x, y (percent of the image), title, text (sanitized HTML) } ] }
 * Saved progress: { opened: [ index, … ] }
 * Completes when every point has been opened.
 *
 * The note opens in a panel under the image rather than a popover over it,
 * so it never covers the part being explained and works at 360 px.
 */
( function () {
	'use strict';

	if ( ! window.ggInteractive ) {
		return;
	}

	window.ggInteractive.define( 'gg/hotspots', function ( mount, config, api ) {
		var h = api.h;
		var t = api.t;
		var image = config.image;
		var points = Array.isArray( config.points ) ? config.points : [];

		if ( ! image || ! image.url || ! points.length ) {
			return { destroy: function () {} };
		}

		var opened = {};
		var buttons = [];
		var current = -1;

		var progress = h( 'p', { class: 'gg-hotspots__progress', 'aria-live': 'polite' } );
		var stage = h( 'div', { class: 'gg-hotspots__stage' }, [
			h( 'img', {
				class: 'gg-hotspots__image',
				src: image.url,
				alt: image.alt || '',
				width: image.width || null,
				height: image.height || null,
			} ),
		] );

		var panelTitle = h( 'h4', { class: 'gg-hotspots__title', tabindex: '-1' } );
		var panelBody = h( 'div', { class: 'gg-hotspots__text' } );
		var close = h( 'button', { type: 'button', class: 'gg-interactive__button', onclick: closePanel }, [ t( 'close' ) ] );
		var panel = h( 'div', { class: 'gg-hotspots__panel', hidden: true }, [ panelTitle, panelBody, close ] );

		points.forEach( function ( point, i ) {
			var x = Math.min( 100, Math.max( 0, Number( point.x ) || 0 ) );
			var y = Math.min( 100, Math.max( 0, Number( point.y ) || 0 ) );
			var label = t( 'point', i + 1 ) + ( point.title ? ': ' + point.title : '' );
			var button = h(
				'button',
				{
					type: 'button',
					class: 'gg-hotspots__point',
					style: 'left:' + x + '%;top:' + y + '%',
					'aria-label': label,
					'aria-expanded': 'false',
					onclick: function () {
						open( i );
					},
				},
				[ String( i + 1 ) ]
			);
			buttons.push( button );
			stage.appendChild( button );
		} );

		var root = h( 'div', { class: 'gg-hotspots' }, [ progress, stage, panel ] );
		if ( api.loginHint ) {
			root.appendChild( h( 'p', { class: 'gg-interactive__hint' }, [ t( 'logIn' ) ] ) );
		}
		mount.appendChild( root );

		function count() {
			return Object.keys( opened ).length;
		}

		function update() {
			progress.textContent = t( 'pointsSeen', count(), points.length );
			buttons.forEach( function ( b, i ) {
				b.classList.toggle( 'is-opened', !! opened[ i ] );
				b.classList.toggle( 'is-current', i === current );
				b.setAttribute( 'aria-expanded', i === current ? 'true' : 'false' );
			} );
			if ( count() >= points.length ) {
				api.complete( 'all-points' );
			}
		}

		function open( i ) {
			current = i;
			var point = points[ i ];
			panelTitle.textContent = t( 'point', i + 1 ) + ( point.title ? ': ' + point.title : '' );
			// Sanitized server-side with wp_kses_post (OptionSchema `html`).
			panelBody.innerHTML = String( point.text || '' );
			panel.hidden = false;
			panelTitle.focus();
			if ( ! opened[ i ] ) {
				opened[ i ] = true;
				api.state.set( { opened: Object.keys( opened ).map( Number ) } );
			}
			update();
		}

		function closePanel() {
			var back = buttons[ current ];
			current = -1;
			panel.hidden = true;
			update();
			if ( back ) {
				back.focus();
			}
		}

		api.state.get().then( function ( saved ) {
			if ( saved && Array.isArray( saved.opened ) ) {
				saved.opened.forEach( function ( i ) {
					if ( Number( i ) >= 0 && Number( i ) < points.length ) {
						opened[ Number( i ) ] = true;
					}
				} );
			}
			update();
		} );

		return {
			destroy: function () {
				mount.textContent = '';
			},
		};
	} );
} )();
