/**
 * `gg/steps` — one step at a time, with next / back and a row of dots
 * (core 0.72.0, spec §6 wave 1).
 *
 * Config: { steps: [ { title, text (sanitized HTML), image: { url, alt } | null } ] }
 * Saved progress: { at: index, reached: highest index seen }
 * Completes when the last step is reached.
 */
( function () {
	'use strict';

	if ( ! window.ggInteractive ) {
		return;
	}

	window.ggInteractive.define( 'gg/steps', function ( mount, config, api ) {
		var h = api.h;
		var t = api.t;
		var steps = Array.isArray( config.steps ) ? config.steps : [];

		if ( ! steps.length ) {
			return { destroy: function () {} };
		}

		var at = 0;
		var reached = 0;

		var counter = h( 'p', { class: 'gg-steps__counter', 'aria-live': 'polite' } );
		var body = h( 'div', { class: 'gg-steps__body', tabindex: '-1' } );
		var dots = h( 'div', { class: 'gg-steps__dots' } );
		var prev = h( 'button', { type: 'button', class: 'gg-interactive__button', onclick: function () { go( at - 1 ); } }, [ t( 'previous' ) ] );
		var next = h( 'button', { type: 'button', class: 'gg-interactive__button gg-interactive__button--primary', onclick: function () { go( at + 1 ); } }, [ t( 'next' ) ] );
		var nav = h( 'div', { class: 'gg-steps__nav' }, [ prev, dots, next ] );

		var dotButtons = steps.map( function ( step, i ) {
			var dot = h( 'button', {
				type: 'button',
				class: 'gg-steps__dot',
				'aria-label': t( 'stepOf', i + 1, steps.length ) + ( step.title ? ': ' + step.title : '' ),
				onclick: function () {
					go( i );
				},
			} );
			dots.appendChild( dot );
			return dot;
		} );

		var root = h( 'div', { class: 'gg-steps' }, [ counter, body, nav ] );
		if ( api.loginHint ) {
			root.appendChild( h( 'p', { class: 'gg-interactive__hint' }, [ t( 'logIn' ) ] ) );
		}
		mount.appendChild( root );

		function render( focus ) {
			var step = steps[ at ];
			body.textContent = '';
			if ( step.image && step.image.url ) {
				body.appendChild( h( 'img', { class: 'gg-steps__image', src: step.image.url, alt: step.image.alt || '', loading: 'lazy' } ) );
			}
			if ( step.title ) {
				body.appendChild( h( 'h4', { class: 'gg-steps__title' }, [ step.title ] ) );
			}
			var text = h( 'div', { class: 'gg-steps__text' } );
			// Sanitized server-side with wp_kses_post (OptionSchema `html`).
			text.innerHTML = String( step.text || '' );
			body.appendChild( text );

			counter.textContent = t( 'stepOf', at + 1, steps.length );
			prev.disabled = 0 === at;
			next.disabled = at === steps.length - 1;
			dotButtons.forEach( function ( dot, i ) {
				dot.classList.toggle( 'is-seen', i <= reached );
				if ( i === at ) {
					dot.setAttribute( 'aria-current', 'step' );
				} else {
					dot.removeAttribute( 'aria-current' );
				}
			} );
			if ( focus ) {
				body.focus();
			}
			if ( reached >= steps.length - 1 ) {
				api.complete( 'last-step' );
			}
		}

		function go( i ) {
			if ( i < 0 || i >= steps.length || i === at ) {
				return;
			}
			at = i;
			reached = Math.max( reached, at );
			api.state.set( { at: at, reached: reached } );
			render( true );
		}

		api.state.get().then( function ( saved ) {
			if ( saved ) {
				var max = steps.length - 1;
				reached = Math.min( max, Math.max( 0, Number( saved.reached ) || 0 ) );
				at = Math.min( max, Math.max( 0, Number( saved.at ) || 0 ) );
			}
			render( false );
		} );

		return {
			destroy: function () {
				mount.textContent = '';
			},
		};
	} );
} )();
