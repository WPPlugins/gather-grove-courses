/**
 * Gather Grove Admin Shell — dashboard widget lazy loader.
 *
 * Fetches the shell's `/dashboard` REST feed once and renders one card per
 * registered module into the widget container. Vanilla, dependency-free, and
 * self-contained (IIFE-per-feature convention). All values are written via
 * textContent / setAttribute — never innerHTML — so module-supplied strings
 * can't inject markup.
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveAdminShell || {};
	var container = document.querySelector( '[data-gg-admin-dashboard]' );

	if ( ! container || ! cfg.restUrl ) {
		return;
	}

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	/**
	 * The feed's hrefs are already esc_url_raw()'d server-side; this is the
	 * client half of the same rule, so a link is only ever http(s), mailto,
	 * tel or relative. Anything else renders as plain text.
	 */
	function safeHref( href ) {
		var value = String( href || '' ).trim();
		var scheme = /^([a-z][a-z0-9+.-]*):/i.exec( value );

		if ( ! value ) {
			return '';
		}
		if ( scheme && [ 'http', 'https', 'mailto', 'tel' ].indexOf( scheme[ 1 ].toLowerCase() ) === -1 ) {
			return '';
		}
		return value;
	}

	function renderMetric( metric ) {
		var item = el( 'li', 'gg-admin-shell-dashboard__metric' );
		var href = safeHref( metric.href );
		var value = href
			? el( 'a', 'gg-admin-shell-dashboard__value', metric.value )
			: el( 'span', 'gg-admin-shell-dashboard__value', metric.value );

		if ( href ) {
			value.setAttribute( 'href', href );
		}

		item.appendChild( value );
		item.appendChild( el( 'span', 'gg-admin-shell-dashboard__label', metric.label ) );
		return item;
	}

	function renderPanel( panel ) {
		var card = el( 'div', 'gg-admin-shell-dashboard__panel' );

		if ( panel.title ) {
			card.appendChild( el( 'h3', 'gg-admin-shell-dashboard__title', panel.title ) );
		}

		if ( Array.isArray( panel.metrics ) && panel.metrics.length ) {
			var list = el( 'ul', 'gg-admin-shell-dashboard__metrics' );
			panel.metrics.forEach( function ( metric ) {
				list.appendChild( renderMetric( metric ) );
			} );
			card.appendChild( list );
		}

		var ctaHref = panel.cta ? safeHref( panel.cta.href ) : '';
		if ( panel.cta && ctaHref && panel.cta.label ) {
			var cta = el( 'a', 'gg-admin-shell-dashboard__cta', panel.cta.label );
			cta.setAttribute( 'href', ctaHref );
			card.appendChild( cta );
		}

		return card;
	}

	function render( panels ) {
		container.textContent = '';

		if ( ! panels.length ) {
			container.appendChild(
				el( 'p', 'gg-admin-shell-dashboard__empty', cfg.emptyText || '' )
			);
			return;
		}

		panels.forEach( function ( panel ) {
			container.appendChild( renderPanel( panel ) );
		} );
	}

	function fail() {
		var loading = container.querySelector( '.gg-admin-shell-dashboard__loading' );
		if ( loading ) {
			loading.classList.add( 'gg-admin-shell-dashboard__loading--error' );
			loading.textContent = cfg.errorText || '';
		}
	}

	fetch( cfg.restUrl, {
		headers: { 'X-WP-Nonce': cfg.nonce || '' },
		credentials: 'same-origin'
	} )
		.then( function ( response ) {
			return response.ok ? response.json() : Promise.reject( response.status );
		} )
		.then( function ( data ) {
			render( ( data && Array.isArray( data.panels ) ) ? data.panels : [] );
		} )
		.catch( fail );
}() );
