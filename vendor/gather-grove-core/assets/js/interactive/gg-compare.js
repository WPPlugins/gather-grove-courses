/**
 * `gg/compare` — before and after (core 0.72.0, spec §6 wave 1).
 *
 * Two modes:
 * - **images**: the second image under the first, a divider the student
 *   drags (or moves with the slider underneath, which is the keyboard path).
 * - **audio**: two clips playing in lockstep, one audible at a time, so
 *   switching keeps the playhead. Both elements play and the switch only
 *   swaps which is muted, which keeps them in sync without routing media
 *   through Web Audio (a media file on a CDN without CORS headers would play
 *   silence through `createMediaElementSource`).
 *
 * Config: { mode, a_label, b_label, a_image, b_image, a_audio, b_audio }
 * Saved progress: { a: bool, b: bool } — which sides were seen or heard.
 * Completes when both sides were seen (dragged most of the way each way) or
 * heard (a second of each while playing).
 */
( function () {
	'use strict';

	if ( ! window.ggInteractive ) {
		return;
	}

	var HEARD_SECONDS = 1;

	window.ggInteractive.define( 'gg/compare', function ( mount, config, api ) {
		var h = api.h;
		var t = api.t;
		var labelA = config.a_label || t( 'before' );
		var labelB = config.b_label || t( 'after' );
		var seen = { a: false, b: false };
		var teardown = function () {};

		function mark( side ) {
			if ( seen[ side ] ) {
				return;
			}
			seen[ side ] = true;
			api.state.set( { a: seen.a, b: seen.b } );
			if ( seen.a && seen.b ) {
				api.complete( 'both-sides' );
			}
		}

		function hint( root ) {
			if ( api.loginHint ) {
				root.appendChild( h( 'p', { class: 'gg-interactive__hint' }, [ t( 'logIn' ) ] ) );
			}
		}

		function images() {
			var a = config.a_image;
			var b = config.b_image;
			if ( ! a || ! a.url || ! b || ! b.url ) {
				return false;
			}

			var top = h( 'img', { class: 'gg-compare__image gg-compare__image--a', src: a.url, alt: a.alt || labelA } );
			var clip = h( 'div', { class: 'gg-compare__clip' }, [ top ] );
			var handle = h( 'div', { class: 'gg-compare__handle', 'aria-hidden': 'true' } );
			var stage = h( 'div', { class: 'gg-compare__stage' }, [
				h( 'img', { class: 'gg-compare__image', src: b.url, alt: b.alt || labelB } ),
				clip,
				handle,
				h( 'span', { class: 'gg-compare__tag gg-compare__tag--a', 'aria-hidden': 'true' }, [ labelA ] ),
				h( 'span', { class: 'gg-compare__tag gg-compare__tag--b', 'aria-hidden': 'true' }, [ labelB ] ),
			] );
			var range = h( 'input', {
				type: 'range',
				class: 'gg-compare__range',
				min: '0',
				max: '100',
				step: '1',
				value: '50',
				'aria-label': t( 'divider' ) + ': ' + labelA + ' / ' + labelB,
			} );

			function set( p ) {
				p = Math.min( 100, Math.max( 0, p ) );
				clip.style.clipPath = 'inset(0 ' + ( 100 - p ) + '% 0 0)';
				handle.style.left = p + '%';
				range.value = String( Math.round( p ) );
				if ( p >= 75 ) {
					mark( 'a' );
				}
				if ( p <= 25 ) {
					mark( 'b' );
				}
			}

			range.addEventListener( 'input', function () {
				set( Number( range.value ) );
			} );

			var dragging = false;
			function fromPointer( event ) {
				var box = stage.getBoundingClientRect();
				if ( box.width > 0 ) {
					set( ( ( event.clientX - box.left ) / box.width ) * 100 );
				}
			}
			stage.addEventListener( 'pointerdown', function ( event ) {
				dragging = true;
				if ( stage.setPointerCapture ) {
					stage.setPointerCapture( event.pointerId );
				}
				fromPointer( event );
			} );
			stage.addEventListener( 'pointermove', function ( event ) {
				if ( dragging ) {
					fromPointer( event );
				}
			} );
			stage.addEventListener( 'pointerup', function () {
				dragging = false;
			} );
			stage.addEventListener( 'pointercancel', function () {
				dragging = false;
			} );

			var root = h( 'div', { class: 'gg-compare gg-compare--images' }, [ stage, range ] );
			hint( root );
			mount.appendChild( root );
			set( 50 );
			return true;
		}

		function audio() {
			var a = config.a_audio;
			var b = config.b_audio;
			if ( ! a || ! a.url || ! b || ! b.url ) {
				return false;
			}

			var players = {
				a: h( 'audio', { src: a.url, preload: 'auto' } ),
				b: h( 'audio', { src: b.url, preload: 'auto' } ),
			};
			var side = 'a';
			var heard = { a: 0, b: 0 };
			var lastTime = 0;
			players.b.muted = true;

			var play = h( 'button', { type: 'button', class: 'gg-interactive__button gg-interactive__button--primary gg-compare__play', onclick: toggle }, [ t( 'play' ) ] );
			var sides = {
				a: h( 'button', { type: 'button', class: 'gg-compare__side', 'aria-pressed': 'true', onclick: function () { choose( 'a' ); } }, [ labelA ] ),
				b: h( 'button', { type: 'button', class: 'gg-compare__side', 'aria-pressed': 'false', onclick: function () { choose( 'b' ); } }, [ labelB ] ),
			};
			var bar = h( 'div', { class: 'gg-compare__bar' }, [ h( 'div', { class: 'gg-compare__fill' } ) ] );
			var root = h( 'div', { class: 'gg-compare gg-compare--audio' }, [
				h( 'div', { class: 'gg-compare__controls' }, [ play, h( 'div', { class: 'gg-compare__sides', role: 'group' }, [ sides.a, sides.b ] ) ] ),
				bar,
				players.a,
				players.b,
			] );
			hint( root );
			mount.appendChild( root );

			function playing() {
				return ! players.a.paused;
			}

			function toggle() {
				if ( playing() ) {
					players.a.pause();
					players.b.pause();
					play.textContent = t( 'play' );
					return;
				}
				players.b.currentTime = players.a.currentTime;
				var started = players.a.play();
				players.b.play();
				if ( started && started.catch ) {
					started.catch( function () {} );
				}
				play.textContent = t( 'pause' );
			}

			function choose( next ) {
				side = next;
				players.a.muted = 'a' !== side;
				players.b.muted = 'b' !== side;
				if ( Math.abs( players.a.currentTime - players.b.currentTime ) > 0.05 ) {
					players.b.currentTime = players.a.currentTime;
				}
				sides.a.setAttribute( 'aria-pressed', 'a' === side ? 'true' : 'false' );
				sides.b.setAttribute( 'aria-pressed', 'b' === side ? 'true' : 'false' );
			}

			players.a.addEventListener( 'timeupdate', function () {
				var now = players.a.currentTime;
				var step = now - lastTime;
				lastTime = now;
				if ( playing() && step > 0 && step < 1 ) {
					heard[ side ] += step;
					if ( heard[ side ] >= HEARD_SECONDS ) {
						mark( side );
					}
				}
				var duration = players.a.duration || 0;
				bar.firstChild.style.width = duration ? ( ( now / duration ) * 100 ) + '%' : '0';
			} );
			players.a.addEventListener( 'ended', function () {
				players.b.pause();
				play.textContent = t( 'play' );
			} );

			teardown = function () {
				players.a.pause();
				players.b.pause();
			};
			return true;
		}

		var built = 'audio' === config.mode ? audio() : images();

		if ( built ) {
			api.state.get().then( function ( saved ) {
				// Restored without re-saving what was just read.
				seen.a = seen.a || !! ( saved && saved.a );
				seen.b = seen.b || !! ( saved && saved.b );
				if ( seen.a && seen.b ) {
					api.complete( 'both-sides' );
				}
			} );
		}

		return {
			destroy: function () {
				teardown();
				mount.textContent = '';
			},
		};
	} );
} )();
