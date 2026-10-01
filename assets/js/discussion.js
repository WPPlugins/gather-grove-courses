/**
 * Gather Grove Courses — lesson reflections & discussion (frontend behavior).
 *
 * Two forms, one script:
 *
 *  1. The reflection form (`[data-gg-reflection-form]`): "Save privately" or
 *     "Share…" POSTs to the Courses reflections route. The server always
 *     stores the private note; `share` is sent only from the Share button —
 *     the D3 opt-in lives in which button was pressed, never in a default.
 *     The returned note markup is appended to "My notes"; when a share went
 *     through, the shared thread is repainted from `thread_html`.
 *
 *  2. Reply forms inside the shared thread (`[data-gg-discussion-reply]`,
 *     rendered by Communities): POST to the Communities comments route the
 *     form names, with the same shared `wp_rest` nonce. The returned reply
 *     markup is appended under its post.
 *
 * Config via wp_localize_script as `gatherGroveCoursesDiscussion`
 * ({ restUrl, nonce, i18n }). Vanilla JS. The forms are server-rendered;
 * with JS off they cannot submit (an explicit action; acceptable).
 *
 * The section lives inside the lesson article and is never re-mounted —
 * lesson audio keeps playing while a member writes (D8).
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveCoursesDiscussion || {};
	if ( ! cfg.restUrl ) {
		return;
	}

	var i18n = cfg.i18n || {};

	document.addEventListener( 'submit', function ( event ) {
		var reflection = event.target.closest( '[data-gg-reflection-form]' );
		if ( reflection ) {
			event.preventDefault();
			saveReflection( reflection, event.submitter );
			return;
		}

		var reply = event.target.closest( '[data-gg-discussion-reply]' );
		if ( reply ) {
			event.preventDefault();
			sendReply( reply );
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-gg-reflection-delete]' );
		if ( button ) {
			event.preventDefault();
			deleteReflection( button );
		}
	} );

	/**
	 * Headers for a GG REST call. The nonce header is DROPPED when empty —
	 * an empty X-WP-Nonce is checked (and 403s) where an absent one is not.
	 */
	function headers() {
		var h = { 'Content-Type': 'application/json' };
		if ( cfg.nonce ) {
			h['X-WP-Nonce'] = cfg.nonce;
		}
		return h;
	}

	function request( url, method, body ) {
		return fetch( url, {
			method: method,
			credentials: 'same-origin',
			headers: headers(),
			body: body ? JSON.stringify( body ) : undefined
		} ).then( function ( response ) {
			return response
				.json()
				.catch( function () {
					return {};
				} )
				.then( function ( data ) {
					return { ok: response.ok, status: response.status, data: data };
				} );
		} );
	}

	function setStatus( form, selector, message, isError ) {
		var status = form.querySelector( selector );
		if ( ! status ) {
			return;
		}
		status.textContent = message || '';
		status.classList.toggle( 'is-error', !! isError );
	}

	function setBusy( form, busy ) {
		form.querySelectorAll( 'button' ).forEach( function ( b ) {
			b.disabled = busy;
		} );
	}

	function errorMessage( data, fallback ) {
		return data && data.message ? data.message : ( fallback || i18n.error || 'Could not save — please try again.' );
	}

	function appendHtml( container, html ) {
		var tpl = document.createElement( 'template' );
		tpl.innerHTML = html.trim();
		while ( tpl.content.firstChild ) {
			container.appendChild( tpl.content.firstChild );
		}
	}

	/**
	 * @param {HTMLFormElement}   form      The reflection form.
	 * @param {HTMLElement|null}  submitter The button that submitted it.
	 */
	function saveReflection( form, submitter ) {
		var lessonId = parseInt( form.getAttribute( 'data-gg-reflection-form' ), 10 );
		var input = form.querySelector( 'textarea[name="content"]' );
		if ( ! lessonId || ! input ) {
			return;
		}

		var content = input.value.trim();
		if ( ! content ) {
			setStatus( form, '.gg-courses-discussion__status', i18n.empty || 'Write something first.', true );
			input.focus();
			return;
		}

		var share = !! ( submitter && submitter.getAttribute( 'data-gg-reflection-save' ) === 'share' );

		setBusy( form, true );
		setStatus( form, '.gg-courses-discussion__status', '' );

		request( cfg.restUrl, 'POST', { lesson_id: lessonId, content: content, share: share } )
			.then( function ( payload ) {
				setBusy( form, false );
				if ( ! payload.ok ) {
					setStatus( form, '.gg-courses-discussion__status', errorMessage( payload.data ), true );
					return;
				}

				input.value = '';
				var section = form.closest( '[data-gg-discussion]' );
				var list = section ? section.querySelector( '[data-gg-reflection-list]' ) : null;
				if ( list && payload.data.html ) {
					var title = list.querySelector( '[data-gg-reflection-list-title]' );
					if ( title ) {
						title.classList.remove( 'is-hidden' );
					}
					appendHtml( list, payload.data.html );
				}

				if ( payload.data.shared && section && typeof payload.data.thread_html === 'string' ) {
					repaintThread( section, payload.data.thread_html );
				}

				var message = payload.data.shared
					? ( i18n.shared || 'Shared with the group.' )
					: payload.data.share_failed
						? ( i18n.shareFailed || 'Saved privately — sharing is not available right now.' )
						: ( i18n.saved || 'Saved privately.' );
				setStatus( form, '.gg-courses-discussion__status', message, !! payload.data.share_failed );
			} )
			.catch( function () {
				setBusy( form, false );
				setStatus( form, '.gg-courses-discussion__status', i18n.error || 'Could not save — please try again.', true );
			} );
	}

	/**
	 * Replace the shared thread's contents (everything after its heading).
	 */
	function repaintThread( section, html ) {
		var thread = section.querySelector( '[data-gg-discussion-thread]' );
		if ( ! thread ) {
			return;
		}
		var heading = thread.querySelector( 'h3' );
		thread.innerHTML = '';
		if ( heading ) {
			thread.appendChild( heading );
		}
		if ( html ) {
			appendHtml( thread, html );
		}
	}

	function deleteReflection( button ) {
		var id = parseInt( button.getAttribute( 'data-gg-reflection-delete' ), 10 );
		var note = button.closest( '[data-gg-reflection]' );
		if ( ! id || ! note ) {
			return;
		}

		button.disabled = true;

		request( cfg.restUrl + '/' + id, 'DELETE' )
			.then( function ( payload ) {
				if ( ! payload.ok ) {
					button.disabled = false;
					return;
				}
				var list = note.parentElement;
				note.remove();
				if ( list && ! list.querySelector( '[data-gg-reflection]' ) ) {
					var title = list.querySelector( '[data-gg-reflection-list-title]' );
					if ( title ) {
						title.classList.add( 'is-hidden' );
					}
				}
			} )
			.catch( function () {
				button.disabled = false;
			} );
	}

	/**
	 * @param {HTMLFormElement} form A Communities-rendered reply form.
	 */
	function sendReply( form ) {
		var endpoint = form.getAttribute( 'data-gg-discussion-endpoint' );
		var postId = form.getAttribute( 'data-gg-discussion-reply' );
		var input = form.querySelector( 'textarea[name="content"]' );
		if ( ! endpoint || ! input ) {
			return;
		}

		var content = input.value.trim();
		if ( ! content ) {
			input.focus();
			return;
		}

		setBusy( form, true );
		setStatus( form, '.gg-communities-discussion__reply-status', '' );

		request( endpoint, 'POST', { content: content } )
			.then( function ( payload ) {
				setBusy( form, false );
				if ( ! payload.ok ) {
					setStatus( form, '.gg-communities-discussion__reply-status', errorMessage( payload.data, i18n.replyError ), true );
					return;
				}
				input.value = '';
				var item = form.closest( '[data-gg-discussion-post]' );
				var replies = item ? item.querySelector( '[data-gg-discussion-replies="' + postId + '"]' ) : null;
				if ( replies && payload.data.html ) {
					appendHtml( replies, payload.data.html );
				}
			} )
			.catch( function () {
				setBusy( form, false );
				setStatus( form, '.gg-communities-discussion__reply-status', i18n.replyError || 'Could not reply — please try again.', true );
			} );
	}
} )();
