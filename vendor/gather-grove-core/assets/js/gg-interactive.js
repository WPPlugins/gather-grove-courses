/**
 * The interactive-widget runtime — `window.ggInteractive` (core 0.72.0).
 *
 * `courses-interactive-and-listening-spec-draft.md` §1.5. Finds every
 * `[data-gg-interactive]` mount `Interactive\Renderer` printed, parses its
 * config from `data-gg-config`, and hands it to the factory the widget's own
 * script `define()`d:
 *
 *     window.ggInteractive.define( 'acme/tuner', function ( mount, config, api ) {
 *         // api.complete( evidence )  signals completion, once
 *         // api.tokens()              resolved GG design tokens, for canvas drawing
 *         // api.audio()               the page's one shared AudioContext
 *         // api.reducedMotion         boolean
 *         // api.state.get() / set()   progress saved to the member's account
 *         // api.t( key, … )           the built-in widgets' translated words
 *         // api.h( tag, attrs, kids ) a small element builder
 *         // api.loginHint             true when a log-in would save progress
 *         return { destroy: function () {} };
 *     } );
 *
 * Script order doesn't matter: a mount found before its widget defines waits,
 * and a widget defined after the scan mounts when it arrives.
 *
 * Reads `window.ggInteractiveConfig` ({ stateUrl, nonce, loggedIn, i18n }),
 * added just before this file by `wp_add_inline_script()`.
 */
( function () {
	'use strict';

	if ( window.ggInteractive && window.ggInteractive.define ) {
		return; // Loaded twice (two copies on one page): the first one serves.
	}

	var cfg = window.ggInteractiveConfig || {};
	var factories = {};
	var live = [];
	var sharedAudio = null;
	var DEBOUNCE_MS = 600;

	var TOKENS = {
		primary: '--gg-color-primary',
		primarySoft: '--gg-color-primary-soft',
		primaryStrong: '--gg-color-primary-strong',
		secondary: '--gg-color-secondary',
		accent: '--gg-color-accent',
		text: '--gg-color-text',
		textMuted: '--gg-color-text-muted',
		textInverse: '--gg-color-text-inverse',
		background: '--gg-color-background',
		surface: '--gg-color-surface',
		surfaceRaised: '--gg-color-surface-raised',
		border: '--gg-color-border',
		success: '--gg-color-success',
		error: '--gg-color-error',
		focus: '--gg-color-focus',
		fontBody: '--gg-type-body',
		fontHeading: '--gg-type-heading',
		fontMono: '--gg-type-mono',
		radius: '--gg-radius-md',
	};

	/**
	 * A translated string with `%d`, `%s`, `%1$d`, `%2$d` filled in.
	 */
	function t( key ) {
		var str = ( cfg.i18n && cfg.i18n[ key ] ) || key;
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return str.replace( /%(?:(\d)\$)?[ds]/g, function ( match, pos ) {
			var value = pos ? args[ Number( pos ) - 1 ] : args[ next++ ];
			return undefined === value ? match : String( value );
		} );
	}

	/**
	 * A small element builder the built-in widgets share:
	 * `h( 'button', { class: 'x', type: 'button', onclick: fn }, [ 'text', node ] )`.
	 * Text children become text nodes; nothing here parses HTML.
	 */
	function h( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( name ) {
			var value = attrs[ name ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 0 === name.indexOf( 'on' ) && 'function' === typeof value ) {
				node.addEventListener( name.slice( 2 ), value );
			} else if ( 'class' === name ) {
				node.className = value;
			} else {
				node.setAttribute( name, true === value ? '' : String( value ) );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( null === child || undefined === child || false === child ) {
				return;
			}
			node.appendChild( 'object' === typeof child ? child : document.createTextNode( String( child ) ) );
		} );
		return node;
	}

	function reducedMotion() {
		return !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
	}

	/**
	 * One AudioContext per page. Browsers allow only a few, and none may make
	 * sound before a user gesture, so it is created on first ask and resumed
	 * on the first click or key press anywhere.
	 */
	function audio() {
		if ( sharedAudio ) {
			return sharedAudio;
		}
		var Ctx = window.AudioContext || window.webkitAudioContext;
		if ( ! Ctx ) {
			return null;
		}
		sharedAudio = new Ctx();
		var resume = function () {
			if ( sharedAudio && 'suspended' === sharedAudio.state && sharedAudio.resume ) {
				sharedAudio.resume();
			}
		};
		document.addEventListener( 'pointerdown', resume, true );
		document.addEventListener( 'keydown', resume, true );
		return sharedAudio;
	}

	function tokensFor( el ) {
		var style = window.getComputedStyle( el );
		var out = {};
		Object.keys( TOKENS ).forEach( function ( name ) {
			out[ name ] = style.getPropertyValue( TOKENS[ name ] ).trim();
		} );
		return out;
	}

	function withQuery( url, params ) {
		var query = Object.keys( params )
			.map( function ( k ) {
				return encodeURIComponent( k ) + '=' + encodeURIComponent( params[ k ] );
			} )
			.join( '&' );
		return url + ( url.indexOf( '?' ) >= 0 ? '&' : '?' ) + query;
	}

	function headers( json ) {
		var h = {};
		if ( json ) {
			h[ 'Content-Type' ] = 'application/json';
		}
		if ( cfg.nonce ) {
			h[ 'X-WP-Nonce' ] = cfg.nonce;
		}
		return h;
	}

	/**
	 * Progress for one mount. Saved to the member's account when the page
	 * signed a context for it and someone is logged in; otherwise it lives in
	 * memory for this page view.
	 *
	 * 🚨 One write in flight, never abort-and-refire (conventions §5.1): an
	 * aborted fetch doesn't free the PHP worker that is serving it, so a
	 * member dragging through a deck would otherwise stack up requests. The
	 * latest state waits behind the one in flight and goes next.
	 */
	function stateClient( el, slug ) {
		var signed = el.getAttribute( 'data-gg-state' ) || '';
		var persist = !! ( cfg.loggedIn && cfg.stateUrl && signed && window.fetch );
		var memory = null;
		var loaded = null;
		var queued = null;
		var inflight = false;
		var timer = null;

		function send( keepalive ) {
			if ( ! persist || inflight || null === queued ) {
				return;
			}
			var body = JSON.stringify( { context: signed, widget: slug, state: queued } );
			queued = null;
			inflight = true;
			window
				.fetch( cfg.stateUrl, {
					method: 'PUT',
					credentials: 'same-origin',
					headers: headers( true ),
					body: body,
					keepalive: !! keepalive,
				} )
				.catch( function () {} )
				.then( function () {
					inflight = false;
					if ( null !== queued ) {
						send( false );
					}
				} );
		}

		return {
			saved: persist,
			get: function () {
				if ( ! persist ) {
					return Promise.resolve( memory );
				}
				if ( ! loaded ) {
					loaded = window
						.fetch( withQuery( cfg.stateUrl, { context: signed, widget: slug } ), {
							credentials: 'same-origin',
							headers: headers( false ),
						} )
						.then( function ( r ) {
							return r.ok ? r.json() : null;
						} )
						.then( function ( body ) {
							if ( null === memory && body && body.state && 'object' === typeof body.state ) {
								memory = body.state;
							}
							return memory;
						} )
						.catch( function () {
							return memory;
						} );
				}
				return loaded;
			},
			set: function ( obj ) {
				memory = obj && 'object' === typeof obj ? JSON.parse( JSON.stringify( obj ) ) : {};
				if ( ! persist ) {
					return;
				}
				queued = memory;
				clearTimeout( timer );
				timer = setTimeout( function () {
					send( false );
				}, DEBOUNCE_MS );
			},
			flush: function () {
				clearTimeout( timer );
				send( true );
			},
		};
	}

	function mountOne( el ) {
		if ( el.getAttribute( 'data-gg-mounted' ) ) {
			return;
		}
		var slug = el.getAttribute( 'data-gg-interactive' );
		var factory = factories[ slug ];
		if ( ! factory ) {
			return; // Mounted when its script defines it.
		}
		el.setAttribute( 'data-gg-mounted', '1' );

		var config = {};
		try {
			config = JSON.parse( el.getAttribute( 'data-gg-config' ) || '{}' ) || {};
		} catch ( e ) {
			config = {};
		}

		var mount = el.querySelector( '.gg-interactive__mount' ) || el;
		var completed = false;
		var state = stateClient( el, slug );

		var api = {
			slug: slug,
			block: el.getAttribute( 'data-gg-block' ) || '',
			el: el,
			reducedMotion: reducedMotion(),
			// The page would save progress for a member, but nobody is logged in.
			loginHint: !! ( el.getAttribute( 'data-gg-state' ) && ! cfg.loggedIn ),
			t: t,
			h: h,
			audio: audio,
			tokens: function () {
				return tokensFor( el );
			},
			state: state,
			complete: function ( evidence ) {
				if ( completed ) {
					return;
				}
				completed = true;
				el.setAttribute( 'data-gg-completed', '1' );
				el.dispatchEvent(
					new CustomEvent( 'gg:interactive:complete', {
						bubbles: true,
						detail: { widget: slug, block: api.block, evidence: evidence || null },
					} )
				);
			},
		};

		var instance = null;
		try {
			instance = factory( mount, config, api );
		} catch ( e ) {
			if ( window.console ) {
				window.console.error( '[gg-interactive] ' + slug, e );
			}
		}
		live.push( { el: el, state: state, instance: instance } );
	}

	function mountAll( root ) {
		var scope = root || document;
		var els = scope.querySelectorAll( '[data-gg-interactive]' );
		for ( var i = 0; i < els.length; i++ ) {
			mountOne( els[ i ] );
		}
	}

	function define( slug, factory ) {
		if ( 'string' !== typeof slug || 'function' !== typeof factory || factories[ slug ] ) {
			return;
		}
		factories[ slug ] = factory;
		if ( 'loading' !== document.readyState ) {
			mountAll( document );
		}
	}

	window.addEventListener( 'pagehide', function ( event ) {
		live.forEach( function ( entry ) {
			entry.state.flush();
			// A page going into the back/forward cache comes back as it was;
			// only a page really leaving is torn down.
			if ( ! event.persisted && entry.instance && 'function' === typeof entry.instance.destroy ) {
				try {
					entry.instance.destroy();
				} catch ( e ) {}
			}
		} );
	} );

	window.ggInteractive = {
		define: define,
		mount: mountAll,
		audio: audio,
		t: t,
		h: h,
	};

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			mountAll( document );
		} );
	} else {
		mountAll( document );
	}

	// Widgets inserted after the first scan (Elementor re-rendering a widget
	// while it is edited, popups, tabs, anything injected) mount when they
	// arrive. An observer rather than an Elementor hook alone: Elementor's
	// `elementor/frontend/init` is a jQuery event, which `addEventListener`
	// never hears. Cheap: it acts only when an added subtree holds a mount,
	// and mounting is idempotent per element.
	if ( window.MutationObserver && document.documentElement ) {
		new window.MutationObserver( function ( mutations ) {
			for ( var i = 0; i < mutations.length; i++ ) {
				var added = mutations[ i ].addedNodes;
				for ( var j = 0; j < added.length; j++ ) {
					var node = added[ j ];
					if ( 1 === node.nodeType && ( node.matches( '[data-gg-interactive]' ) || node.querySelector( '[data-gg-interactive]' ) ) ) {
						mountAll( document );
						return;
					}
				}
			}
		} ).observe( document.documentElement, { childList: true, subtree: true } );
	}

	// Elementor's own element-ready hook too, when its frontend is already up.
	function hookElementor() {
		var fe = window.elementorFrontend;
		if ( fe && fe.hooks && fe.hooks.addAction ) {
			fe.hooks.addAction( 'frontend/element_ready/gg_interactive.default', function ( $scope ) {
				mountAll( $scope && $scope[ 0 ] ? $scope[ 0 ] : document );
			} );
		}
	}
	if ( window.elementorFrontend && window.elementorFrontend.hooks ) {
		hookElementor();
	} else {
		window.addEventListener( 'elementor/frontend/init', hookElementor );
	}
} )();
