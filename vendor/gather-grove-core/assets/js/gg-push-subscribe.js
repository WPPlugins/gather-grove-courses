/**
 * The push subscribe control — `Pwa\Push\Subscribe::print_control()`.
 *
 * Reads `window.ggPush` ({ key, url, nonce }), printed just before this file
 * by `wp_add_inline_script()`. Asks only from a click: a permission prompt must
 * come from a gesture or Safari refuses it outright.
 */
( function () {
	var box = document.querySelector( '[data-gg-push]' );
	if ( ! box || ! window.ggPush ) {
		return;
	}

	// No service worker, no push. And on iOS in a browser tab `Notification`
	// does not exist at all — the app must be installed first, which is what
	// P1's prompt is for.
	if ( ! ( 'serviceWorker' in navigator ) || ! ( 'PushManager' in window ) || ! ( 'Notification' in window ) ) {
		return;
	}

	// 🚨 A refusal is permanent. Nothing renders, ever again.
	if ( 'denied' === Notification.permission ) {
		return;
	}

	var go = box.querySelector( '[data-gg-push-go]' );
	var done = box.querySelector( '[data-gg-push-done]' );

	var b64 = function ( s ) {
		var p = '='.repeat( ( 4 - ( s.length % 4 ) ) % 4 );
		var r = ( s + p ).replace( /-/g, '+' ).replace( /_/g, '/' );
		var raw = window.atob( r );
		var out = new Uint8Array( raw.length );
		for ( var i = 0; i < raw.length; i++ ) {
			out[ i ] = raw.charCodeAt( i );
		}
		return out;
	};

	var show = function ( subscribed ) {
		box.hidden = false;
		if ( go ) {
			go.hidden = subscribed;
		}
		if ( done ) {
			done.hidden = ! subscribed;
		}
	};

	navigator.serviceWorker.ready
		.then( function ( reg ) {
			return reg.pushManager.getSubscription().then( function ( existing ) {
				show( !! existing );
				if ( ! go ) {
					return;
				}
				go.addEventListener( 'click', function () {
					// The permission prompt MUST come from a gesture — this click.
					go.disabled = true;
					reg.pushManager
						.subscribe( { userVisibleOnly: true, applicationServerKey: b64( window.ggPush.key ) } )
						.then( function ( sub ) {
							var j = sub.toJSON();
							return fetch( window.ggPush.url, {
								method: 'POST',
								credentials: 'same-origin',
								headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.ggPush.nonce },
								body: JSON.stringify( { endpoint: sub.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth } ),
							} );
						} )
						.then( function () {
							show( true );
						} )
						.catch( function () {
							go.disabled = false;
						} );
				} );
			} );
		} )
		.catch( function () {} );
} )();
