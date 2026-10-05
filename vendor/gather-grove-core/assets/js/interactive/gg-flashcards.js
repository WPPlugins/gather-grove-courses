/**
 * `gg/flashcards` — flip a card, rate yourself, and the ones marked "again"
 * come back (core 0.72.0, spec §6 wave 1).
 *
 * Config: { cards: [ { front, back (sanitized HTML), image: { url, alt } | null } ], shuffle }
 * Saved progress: { learned: [ cardKey, … ] } — a card's key is a short hash
 * of its front, so reordering the deck keeps what a student learned.
 * Completes when every card has been rated "got it".
 */
( function () {
	'use strict';

	if ( ! window.ggInteractive ) {
		return;
	}

	function keyOf( text ) {
		var hash = 5381;
		for ( var i = 0; i < text.length; i++ ) {
			hash = ( ( hash << 5 ) + hash + text.charCodeAt( i ) ) | 0;
		}
		return ( hash >>> 0 ).toString( 36 );
	}

	function shuffled( list ) {
		var out = list.slice();
		for ( var i = out.length - 1; i > 0; i-- ) {
			var j = Math.floor( Math.random() * ( i + 1 ) );
			var tmp = out[ i ];
			out[ i ] = out[ j ];
			out[ j ] = tmp;
		}
		return out;
	}

	window.ggInteractive.define( 'gg/flashcards', function ( mount, config, api ) {
		var h = api.h;
		var t = api.t;
		var cards = ( Array.isArray( config.cards ) ? config.cards : [] )
			.filter( function ( c ) {
				return c && ( c.front || c.back );
			} )
			.map( function ( c, i ) {
				return { i: i, key: keyOf( String( c.front || '' ) + '|' + String( c.back || '' ) ), card: c };
			} );

		if ( ! cards.length ) {
			return { destroy: function () {} };
		}

		var learned = {};
		var queue = [];
		var flipped = false;

		var progress = h( 'p', { class: 'gg-flashcards__progress', 'aria-live': 'polite' } );
		var face = h( 'div', { class: 'gg-flashcards__face', 'aria-live': 'polite' } );
		// The card is a panel, not a button: its back can hold links, and
		// interactive content inside a <button> is invalid and unreachable.
		// The Flip button beside it is the keyboard path; a click on the
		// panel (outside a link) flips too.
		var card = h(
			'div',
			{
				class: 'gg-flashcards__card',
				onclick: function ( event ) {
					if ( ! ( event.target.closest && event.target.closest( 'a' ) ) ) {
						flip( ! flipped );
					}
				},
			},
			[ face ]
		);
		var flipButton = h(
			'button',
			{
				type: 'button',
				class: 'gg-interactive__button gg-flashcards__flip',
				onclick: function () {
					flip( ! flipped );
				},
			},
			[ t( 'flip' ) ]
		);
		var again = h( 'button', { type: 'button', class: 'gg-interactive__button', onclick: function () { rate( false ); } }, [ t( 'again' ) ] );
		var gotIt = h( 'button', { type: 'button', class: 'gg-interactive__button gg-interactive__button--primary', onclick: function () { rate( true ); } }, [ t( 'gotIt' ) ] );
		var rating = h( 'div', { class: 'gg-flashcards__rate', hidden: true }, [ again, gotIt ] );
		var restart = h( 'button', { type: 'button', class: 'gg-interactive__button', onclick: reset }, [ t( 'restart' ) ] );
		var done = h( 'div', { class: 'gg-flashcards__done', hidden: true }, [ h( 'p', {}, [ t( 'deckDone' ) ] ), restart ] );
		var root = h( 'div', { class: 'gg-flashcards' }, [ progress, card, flipButton, rating, done ] );
		if ( api.loginHint ) {
			root.appendChild( h( 'p', { class: 'gg-interactive__hint' }, [ t( 'logIn' ) ] ) );
		}
		mount.appendChild( root );

		function save() {
			api.state.set( { learned: Object.keys( learned ) } );
		}

		function remaining() {
			return cards.filter( function ( c ) {
				return ! learned[ c.key ];
			} );
		}

		function build() {
			var left = remaining();
			queue = config.shuffle ? shuffled( left ) : left;
		}

		function show() {
			var left = remaining().length;
			progress.textContent = t( 'cardsLeft', left, cards.length );

			if ( ! queue.length ) {
				card.hidden = true;
				flipButton.hidden = true;
				rating.hidden = true;
				done.hidden = false;
				api.complete( 'all-cards' );
				return;
			}
			card.hidden = false;
			flipButton.hidden = false;
			done.hidden = true;
			flip( false );
		}

		function flip( toBack ) {
			flipped = toBack;
			var current = queue[ 0 ].card;
			face.textContent = '';
			flipButton.setAttribute( 'aria-pressed', flipped ? 'true' : 'false' );
			card.classList.toggle( 'is-flipped', flipped );
			face.appendChild( h( 'span', { class: 'gg-interactive__sr' }, [ flipped ? t( 'back' ) : t( 'front' ) ] ) );

			if ( flipped ) {
				var back = h( 'div', { class: 'gg-flashcards__back' } );
				// Sanitized server-side with wp_kses_post (OptionSchema `html`).
				back.innerHTML = String( current.back || '' );
				face.appendChild( back );
			} else {
				if ( current.image && current.image.url ) {
					face.appendChild( h( 'img', { class: 'gg-flashcards__image', src: current.image.url, alt: current.image.alt || '', loading: 'lazy' } ) );
				}
				face.appendChild( h( 'p', { class: 'gg-flashcards__front' }, [ current.front || '' ] ) );
			}
			rating.hidden = ! flipped;
		}

		function rate( ok ) {
			var current = queue.shift();
			if ( ok ) {
				learned[ current.key ] = true;
				save();
			} else {
				queue.push( current );
			}
			show();
			if ( queue.length ) {
				flipButton.focus();
			}
		}

		function reset() {
			learned = {};
			save();
			build();
			show();
			flipButton.focus();
		}

		api.state.get().then( function ( saved ) {
			if ( saved && Array.isArray( saved.learned ) ) {
				saved.learned.forEach( function ( k ) {
					learned[ String( k ) ] = true;
				} );
			}
			build();
			show();
		} );

		return {
			destroy: function () {
				mount.textContent = '';
			},
		};
	} );
} )();
