/**
 * The install prompt — `Pwa\Install::print_prompt()`.
 *
 * One calm line, dismissible, platform-aware. Android spends the browser's
 * `beforeinstallprompt`; iOS has no such event, so it is shown the gesture.
 */
( function () {
	var box = document.querySelector( '[data-gg-pwa-install]' );
	if ( ! box ) {
		return;
	}

	// Already installed? Then this was answered long ago.
	if ( window.matchMedia && window.matchMedia( '(display-mode: standalone)' ).matches ) {
		return;
	}
	if ( window.navigator.standalone ) {
		return;
	}

	// 🚨 "Not now" means not now, not never. The first version stored a
	// permanent flag, so one tap — or a mis-tap on a small × — closed the only
	// invitation a member would ever get. It now expires, and the KEY NAME
	// CHANGED deliberately: an old permanent dismissal is ignored rather than
	// migrated, so anybody stuck behind one gets the offer back.
	try {
		var until = parseInt( window.localStorage.getItem( 'ggPwaSnoozedUntil' ) || '0', 10 );
		if ( until && Date.now() < until ) {
			return;
		}
	} catch ( e ) {}

	var go = box.querySelector( '[data-gg-pwa-go]' );
	var ios = box.querySelector( '[data-gg-pwa-ios]' );
	var no = box.querySelector( '[data-gg-pwa-dismiss]' );
	var deferred = null;

	window.addEventListener( 'beforeinstallprompt', function ( e ) {
		e.preventDefault();
		deferred = e;
		box.hidden = false;
		if ( go ) {
			go.hidden = false;
		}
	} );

	// iOS: no event will ever come, so decide from the platform and show the
	// gesture instead.
	var isIos = /iPad|iPhone|iPod/.test( window.navigator.userAgent ) && ! window.MSStream;
	if ( isIos ) {
		box.hidden = false;
		if ( ios ) {
			ios.hidden = false;
		}
	}

	if ( go ) {
		go.addEventListener( 'click', function () {
			if ( ! deferred ) {
				return;
			}
			deferred.prompt();
			deferred = null;
			box.hidden = true;
		} );
	}

	if ( no ) {
		no.addEventListener( 'click', function () {
			box.hidden = true;
			try {
				window.localStorage.setItem( 'ggPwaSnoozedUntil', String( Date.now() + 30 * 24 * 60 * 60 * 1000 ) );
			} catch ( e ) {}
		} );
	}
} )();
