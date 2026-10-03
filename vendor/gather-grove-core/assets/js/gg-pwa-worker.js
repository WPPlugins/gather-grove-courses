/**
 * Start the service worker (PWA slice P2) — `Pwa\Install::print_tags()`.
 *
 * The two values that differ per site arrive as `window.ggPwaWorker`
 * ({ url, scope }), printed just before this file by `wp_add_inline_script()`.
 *
 * `scope` is stated explicitly. The worker is served from the site root so its
 * default scope is already right, and saying so means a browser that resolves
 * the URL oddly fails loudly here rather than quietly controlling nothing.
 */
( function () {
	var config = window.ggPwaWorker;

	if ( ! config || ! config.url || ! ( 'serviceWorker' in navigator ) ) {
		return;
	}

	var start = function () {
		navigator.serviceWorker.register( config.url, { scope: config.scope } ).catch( function () {} );
	};

	// Registered after `load` so the worker's own fetches never compete with
	// the page's. A deferred script normally runs before `load`; the
	// readyState check covers a copy printed late.
	if ( 'complete' === document.readyState ) {
		start();
	} else {
		window.addEventListener( 'load', start );
	}
} )();
