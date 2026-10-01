/**
 * Shared REST-nonce resilience for every Gather Grove plugin.
 *
 * Wraps window.fetch and does exactly two things, ONLY to requests aimed at a
 * `gather-grove/*` REST route:
 *
 *   1. Strips an EMPTY `X-WP-Nonce` header. WP core branches on the header
 *      existing, not on it being truthy — so `X-WP-Nonce: ''` is checked and
 *      403s, while an absent header is served as an ordinary anonymous request.
 *      This is what lets a plugin emit `''` for logged-out visitors (see
 *      core's REST\Nonce) without editing every fetch() call site it owns.
 *
 *   2. On `rest_cookie_invalid_nonce`, fetches a live nonce and replays the
 *      request once. This is the half that covers a signed-in member whose tab
 *      sat open past the 24-hour nonce lifetime — the server-side guard in
 *      REST\PublicRoutes deliberately refuses to touch those.
 *
 * WHY REPLAYING A POST IS SAFE HERE. The nonce check runs in
 * WP_REST_Server::check_authentication(), before dispatch — so a request that
 * failed it never reached its route callback and cannot have booked a class,
 * charged a card or created an account. Nothing is retried on any other error.
 *
 * @package GatherGrove\Core
 */
( function () {
	'use strict';

	var cfg = window.ggRestNonce || {};

	var NONCE_URL = cfg.url || '';
	var PREFIX    = cfg.prefix || '/gather-grove/';
	var GLOBALS   = cfg.globals || [];
	var HEADER    = 'X-WP-Nonce';

	if ( typeof window.fetch !== 'function' ) {
		return;
	}

	var nativeFetch = window.fetch.bind( window );
	var refreshing  = null;

	/**
	 * Read a header out of any of the three shapes fetch() accepts.
	 *
	 * @param {Headers|Array|Object} bag  Header collection.
	 * @param {string}               name Header name (case-insensitive).
	 * @return {string|null} The value, or null when absent.
	 */
	function readHeader( bag, name ) {
		if ( ! bag ) {
			return null;
		}
		var lower = name.toLowerCase();

		if ( typeof Headers !== 'undefined' && bag instanceof Headers ) {
			return bag.get( name );
		}
		if ( Array.isArray( bag ) ) {
			for ( var i = 0; i < bag.length; i++ ) {
				if ( bag[ i ] && String( bag[ i ][ 0 ] ).toLowerCase() === lower ) {
					return bag[ i ][ 1 ];
				}
			}
			return null;
		}
		for ( var key in bag ) {
			if ( Object.prototype.hasOwnProperty.call( bag, key ) && key.toLowerCase() === lower ) {
				return bag[ key ];
			}
		}
		return null;
	}

	/**
	 * Copy a header collection into a plain object with one header set or removed.
	 * Never mutates the caller's object.
	 *
	 * @param {Headers|Array|Object} bag   Header collection.
	 * @param {string}               name  Header name.
	 * @param {string|null}          value New value, or null to remove.
	 * @return {Object} A fresh header bag.
	 */
	function withHeader( bag, name, value ) {
		var out   = {};
		var lower = name.toLowerCase();

		if ( bag ) {
			if ( typeof Headers !== 'undefined' && bag instanceof Headers ) {
				bag.forEach( function ( v, k ) {
					out[ k ] = v;
				} );
			} else if ( Array.isArray( bag ) ) {
				bag.forEach( function ( pair ) {
					if ( pair ) {
						out[ pair[ 0 ] ] = pair[ 1 ];
					}
				} );
			} else {
				Object.keys( bag ).forEach( function ( k ) {
					out[ k ] = bag[ k ];
				} );
			}
		}

		Object.keys( out ).forEach( function ( k ) {
			if ( k.toLowerCase() === lower ) {
				delete out[ k ];
			}
		} );

		if ( null !== value ) {
			out[ name ] = value;
		}

		return out;
	}

	/**
	 * Shallow-clone a fetch init object.
	 *
	 * @param {Object} init Original init.
	 * @return {Object} Clone.
	 */
	function cloneInit( init ) {
		var out = {};
		Object.keys( init ).forEach( function ( k ) {
			out[ k ] = init[ k ];
		} );
		return out;
	}

	/**
	 * Whether this URL points at one of our REST routes ON THIS ORIGIN.
	 *
	 * The origin check is load-bearing security, not tidiness: without it a
	 * page fetch to a foreign absolute URL that merely CONTAINS our prefix
	 * (e.g. `https://evil.example/gather-grove/x`) would get the live session
	 * nonce attached — or, worse, replayed with a freshly minted one after the
	 * attacker's server answers 403 `rest_cookie_invalid_nonce` — handing the
	 * victim's `wp_rest` nonce cross-origin (CSRF for the nonce's lifetime).
	 * Relative URLs resolve to our own origin and stay in scope.
	 *
	 * @param {string} url Request URL.
	 * @return {boolean}
	 */
	function isOurRoute( url ) {
		if ( -1 === url.indexOf( PREFIX ) ) {
			return false;
		}
		try {
			return new URL( url, window.location.href ).origin === window.location.origin;
		} catch ( e ) {
			return false;
		}
	}

	/**
	 * Whether a body can be sent a second time. A stream is consumed by the
	 * first send; strings, FormData, URLSearchParams and Blobs are not.
	 *
	 * @param {*} body Request body.
	 * @return {boolean}
	 */
	function isReplayable( body ) {
		if ( ! body ) {
			return true;
		}
		return ! ( typeof ReadableStream !== 'undefined' && body instanceof ReadableStream );
	}

	/**
	 * Write a fresh nonce back into the page so later calls stop failing too —
	 * one refresh repairs the whole page, not one request.
	 *
	 * @param {string} nonce Fresh nonce.
	 * @return {void}
	 */
	function propagate( nonce ) {
		GLOBALS.forEach( function ( name ) {
			var g = window[ name ];
			if ( ! g || 'object' !== typeof g ) {
				return;
			}
			if ( 'undefined' !== typeof g.nonce ) {
				g.nonce = nonce;
			}
			if ( 'undefined' !== typeof g.restNonce ) {
				g.restNonce = nonce;
			}
		} );

		// Widgets that carry their nonce on the element rather than in a config
		// global (e.g. Booking's booking form and notification preferences).
		try {
			document.querySelectorAll( '[data-nonce],[data-rest-nonce]' ).forEach( function ( el ) {
				if ( el.hasAttribute( 'data-nonce' ) ) {
					el.setAttribute( 'data-nonce', nonce );
				}
				if ( el.hasAttribute( 'data-rest-nonce' ) ) {
					el.setAttribute( 'data-rest-nonce', nonce );
				}
			} );
		} catch ( e ) {
			// Non-fatal: the config globals above are the primary path.
		}
	}

	/**
	 * Fetch a live nonce. Concurrent callers share one in-flight request.
	 *
	 * @return {Promise<string>} The fresh nonce, or '' if it could not be had.
	 */
	function refresh() {
		if ( refreshing ) {
			return refreshing;
		}
		if ( ! NONCE_URL ) {
			return Promise.resolve( '' );
		}

		refreshing = nativeFetch( NONCE_URL, {
			credentials: 'same-origin',
			cache:       'no-store',
			headers:     { Accept: 'application/json' }
		} )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( data ) {
				var nonce = data && data.nonce ? String( data.nonce ) : '';
				if ( nonce ) {
					propagate( nonce );
				}
				refreshing = null;
				return nonce;
			} )
			.catch( function () {
				refreshing = null;
				return '';
			} );

		return refreshing;
	}

	window.fetch = function ( input, init ) {
		// Only (url, init) calls are ours to reason about; a Request object
		// carries its own consumed-once body, so hand it straight through.
		if ( 'string' !== typeof input || ! init || ! isOurRoute( input ) ) {
			return nativeFetch( input, init );
		}

		var sent = readHeader( init.headers, HEADER );
		var opts = init;

		// Drop anything that isn't a real nonce. '' is the deliberate
		// logged-out signal; 'undefined' / 'null' are what a fallback chain
		// like `cfg.nonce || ( window.x && window.x.nonce )` sends when the
		// global isn't there — fetch stringifies the value, so those reach the
		// server as literal words and fail the check exactly like a stale one.
		if ( '' === sent || 'undefined' === sent || 'null' === sent ) {
			opts         = cloneInit( init );
			opts.headers = withHeader( init.headers, HEADER, null );
		}

		return nativeFetch( input, opts ).then( function ( response ) {
			if ( 403 !== response.status || ! NONCE_URL || ! isReplayable( opts.body ) ) {
				return response;
			}

			return response
				.clone()
				.json()
				.then( function ( body ) {
					if ( ! body || 'rest_cookie_invalid_nonce' !== body.code ) {
						return response;
					}

					return refresh().then( function ( fresh ) {
						if ( ! fresh ) {
							return response;
						}
						var retry = cloneInit( opts );
						retry.headers = withHeader( opts.headers, HEADER, fresh );
						return nativeFetch( input, retry );
					} );
				} )
				.catch( function () {
					// Body wasn't JSON, or the replay failed — return the
					// original response so the caller's own error path runs.
					return response;
				} );
		} );
	};

	// Public seam: a plugin can force a refresh, or re-register a config global
	// that is created after this script runs.
	window.GGRestNonce = {
		refresh: refresh,
		watch:   function ( name ) {
			if ( 'string' === typeof name && -1 === GLOBALS.indexOf( name ) ) {
				GLOBALS.push( name );
			}
		}
	};
} )();
