/**
 * Gather Grove Courses — two-pane course builder (admin).
 *
 * Outline tree on the left (modules → lessons: add / rename / delete / reorder),
 * lesson content editor on the right. Lesson content is an ordered list of
 * blocks (text / video / audio / gallery / file / materials / form / spacer /
 * divider — content_json v2):
 * one card per block with its fields, up/down reorder, and remove; text blocks
 * carry an HTML/Markdown format toggle (Markdown converts server-side on save).
 * Hydrates the #gg-courses-builder-app mount from the builder REST routes
 * (gather-grove/courses/v1, BuilderController) and writes back as the
 * cookie-authenticated admin with the wp_rest nonce.
 *
 * Vanilla JS, no build step (matches player.js). Config + all copy arrive via
 * wp_localize_script as `gatherGroveCoursesBuilder` ({ restBase, nonce, courseId, blocksMax, i18n, … }).
 * The whole app re-renders on structural changes (add/delete/reorder/select);
 * rename and lesson-save write through without a re-render to preserve focus.
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveCoursesBuilder || {};
	var i18n = cfg.i18n || {};

	// The interactive block's fields live in builder-interactive.js, which
	// loads first where the block is available and defines this hook. Where it
	// is absent an interactive block still shows, read-only, and saves exactly
	// the data it was loaded with — so nothing is lost on a site that can't
	// edit it.
	var IA = window.ggCoursesBuilderInteractive || null;
	var mount = document.getElementById( 'gg-courses-builder-app' );
	if ( ! mount || ! cfg.restBase ) {
		return;
	}

	// `members` is the course's member list (the Members panel): null until
	// loaded, and it stays null when the viewer lacks gg_manage_enrollments —
	// the panel is then not drawn at all. `removed` is the panel's Removed
	// view, loaded the first time it is opened; `membersView` says which of
	// the two is showing.
	var state = {
		modules: [],
		resources: null,
		selectedLessonId: null,
		members: null,
		removed: null,
		membersView: 'active'
	};

	// ── REST ──────────────────────────────────────────────────────────

	function api( method, path, body ) {
		return fetch( cfg.restBase + path, {
			method: method,
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
			body: body ? JSON.stringify( body ) : undefined
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( 'HTTP ' + res.status );
			}
			return res.json();
		} );
	}

	// ── DOM helper ────────────────────────────────────────────────────

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( key ) {
			if ( key === 'text' ) {
				node.textContent = attrs[ key ];
			} else if ( key === 'html' ) {
				node.innerHTML = attrs[ key ];
			} else if ( key.indexOf( 'data' ) === 0 || key === 'type' || key === 'value' || key === 'placeholder' || key === 'rows' ) {
				node.setAttribute( key, attrs[ key ] );
			} else if ( key === 'class' ) {
				node.className = attrs[ key ];
			} else if ( key === 'checked' ) {
				node.checked = !! attrs[ key ];
			} else {
				node.setAttribute( key, attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( child );
			}
		} );
		return node;
	}

	function findLesson( lessonId ) {
		for ( var m = 0; m < state.modules.length; m++ ) {
			var lessons = state.modules[ m ].lessons || [];
			for ( var l = 0; l < lessons.length; l++ ) {
				if ( lessons[ l ].id === lessonId ) {
					return lessons[ l ];
				}
			}
		}
		return null;
	}

	// Move `from` to sit at `to`, where `to` is an index in the ARRAY AS IT IS
	// NOW (i.e. before the item is lifted out) — so "insert after target t" is
	// `t + 1`. The shift-back keeps that meaning true once the splice removes an
	// earlier element.
	function moveInArray( list, from, to ) {
		if ( from < 0 || from >= list.length || from === to ) {
			return;
		}
		var item = list.splice( from, 1 )[ 0 ];
		list.splice( to > from ? to - 1 : to, 0, item );
	}

	// ── Media Library picker (wp.media) ───────────────────────────────
	//
	// Every URL-bearing field pairs its text input with a "Choose…" button. The
	// input stays editable on purpose: hosted video (a YouTube or Vimeo link) is
	// pasted, self-hosted media is picked. A fresh frame per open — frames are
	// cheap, and reusing one means re-binding its `select` handler anyway.

	function openMedia( spec, onSelect ) {
		if ( ! ( window.wp && wp.media ) ) {
			return;
		}

		var frame = wp.media( {
			title: spec.title,
			button: { text: i18n.mediaUse },
			library: spec.type ? { type: spec.type } : {},
			multiple: !! spec.multiple
		} );

		frame.on( 'select', function () {
			var items = [];
			frame.state().get( 'selection' ).each( function ( model ) {
				items.push( model.toJSON() );
			} );
			if ( items.length ) {
				onSelect( items );
			}
		} );

		frame.open();
	}

	var MEDIA_SPECS = {
		video:    { type: 'video', titleKey: 'mediaTitleVideo' },
		audio:    { type: 'audio', titleKey: 'mediaTitleAudio' },
		file:     { type: '',      titleKey: 'mediaTitleFile' },
		material: { type: '',      titleKey: 'mediaTitleFile' },
		gallery:  { type: 'image', titleKey: 'mediaTitleImages', multiple: true },
		poster:   { type: 'image', titleKey: 'mediaTitlePoster' },
		cover:    { type: 'image', titleKey: 'mediaTitleCover' },
		lessonimage: { type: 'image', titleKey: 'mediaTitleLessonImage' },
		resource: { type: '',      titleKey: 'mediaTitleFile' }
	};

	// Fill the field the clicked button belongs to. Nothing is addressed by id —
	// the handler walks up to the owning row and back down to its control, so
	// repeated rows (materials) need no per-row plumbing.
	function pickMedia( button ) {
		var kind = button.getAttribute( 'data-media-kind' );
		var spec = MEDIA_SPECS[ kind ] || MEDIA_SPECS.file;
		var fieldNode = button.closest( '.gg-courses-builder__field' );

		openMedia( { type: spec.type, title: i18n[ spec.titleKey ], multiple: spec.multiple }, function ( items ) {
			if ( 'gallery' === kind ) {
				var area = fieldNode && fieldNode.querySelector( '.gg-courses-builder__block-gallery' );
				if ( ! area ) {
					return;
				}
				var lines = area.value.split( '\n' ).filter( function ( line ) {
					return '' !== line.trim();
				} );
				items.forEach( function ( item ) {
					if ( item.url ) {
						lines.push( item.url );
					}
				} );
				area.value = lines.join( '\n' );
				return;
			}

			var picked = items[ 0 ];
			if ( ! picked || ! picked.url ) {
				return;
			}

			// Resource Library rows repeat the same way.
			if ( 'resource' === kind ) {
				var resourceRow = button.closest( '.gg-courses-builder__resource' );
				if ( ! resourceRow ) {
					return;
				}
				setValue( resourceRow.querySelector( '.gg-courses-builder__resource-url' ), picked.url );
				fillIfEmpty( resourceRow.querySelector( '.gg-courses-builder__resource-label' ), picked.title );
				return;
			}

			// Materials repeat, so scope to the row rather than the field.
			if ( 'material' === kind ) {
				var row = button.closest( '.gg-courses-builder__material' );
				if ( ! row ) {
					return;
				}
				setValue( row.querySelector( '.gg-courses-builder__material-url' ), picked.url );
				fillIfEmpty( row.querySelector( '.gg-courses-builder__material-label' ), picked.title );
				return;
			}

			setValue( fieldNode && fieldNode.querySelector( 'input' ), picked.url );

			if ( 'video' === kind || 'audio' === kind ) {
				refreshWatchGate( button.closest( '.gg-courses-builder__block' ) );
			}

			if ( 'poster' === kind ) {
				paintPosterPreview( button.closest( '.gg-courses-builder__block' ), picked.url );
				return;
			}

			if ( 'cover' === kind ) {
				paintCoverPreview( button.closest( '.gg-courses-builder__block' ), picked.url );
				return;
			}

			if ( 'lessonimage' === kind ) {
				paintLessonImage( fieldNode, picked.url );
				return;
			}

			// A downloadable file gets a sensible default label from the
			// attachment title, without overwriting one the author wrote.
			if ( 'file' === kind ) {
				var card = button.closest( '.gg-courses-builder__block' );
				fillIfEmpty( card && card.querySelector( '.gg-courses-builder__block-file-label' ), picked.title );
			}

			// A self-hosted video gets a poster on its own: the first usable
			// frame, captured from the file just chosen. Only when the poster is
			// still empty — an author's chosen image is never overwritten.
			if ( 'video' === kind ) {
				var videoCard = button.closest( '.gg-courses-builder__block' );
				var posterInput = videoCard && videoCard.querySelector( '.gg-courses-builder__block-poster' );
				if ( posterInput && ! posterInput.value ) {
					capturePoster( videoCard );
				}
			}
		} );
	}

	// ── Video poster capture ──────────────────────────────────────────
	//
	// Draws one frame of the block's video onto a canvas and uploads it to the
	// Media Library as a JPEG, then fills the poster field. Runs in the
	// author's browser — no ffmpeg on the host, no server-side decoding. Works
	// for media the site serves itself (and any CDN that sends CORS headers);
	// a cross-origin file without them taints the canvas and the capture fails
	// cleanly, leaving "Choose image" as the way through.
	//
	// Defaults to ONE second in, not frame zero: the very first frame of most
	// recordings is black or mid-fade.

	// Resolves true when a poster was captured and filled in, false otherwise
	// (no URL, a provider embed, a tainted canvas…) — never rejects, so the
	// bulk "Add missing posters" run can keep going past one bad video.
	function capturePoster( card ) {
		var urlInput = card.querySelector( '.gg-courses-builder__block-url' );
		var posterInput = card.querySelector( '.gg-courses-builder__block-poster' );
		var atInput = card.querySelector( '.gg-courses-builder__block-poster-at' );
		var status = card.querySelector( '.gg-courses-builder__poster-status' );
		var url = urlInput ? urlInput.value.trim() : '';
		if ( ! url || ! posterInput || ! cfg.mediaUploadUrl ) {
			return Promise.resolve( false );
		}
		var at = atInput ? parseFloat( atInput.value ) : 1;
		if ( ! ( at >= 0 ) ) {
			at = 1;
		}

		if ( status ) {
			status.textContent = i18n.capturing;
		}

		return captureFrame( url, at ).then( function ( blob ) {
			return uploadPoster( blob );
		} ).then( function ( posterUrl ) {
			posterInput.value = posterUrl;
			paintPosterPreview( card, posterUrl );
			if ( status ) {
				status.textContent = '';
			}
			return true;
		} ).catch( function () {
			if ( status ) {
				status.textContent = i18n.captureFailed;
			}
			return false;
		} );
	}

	// A video file we can draw from: a direct media URL, not a provider page
	// (YouTube/Vimeo hand us an iframe we cannot read a frame out of).
	var VIDEO_FILE = /\.(mp4|m4v|webm|mov|ogv)(?:[?#]|$)/i;

	// "Add missing posters": fill every self-hosted video in the open lesson
	// whose poster is empty, one at a time (each is a decode + an upload), and
	// say what happened. Existing posters are never replaced. Fills the fields
	// only — the author saves the lesson as for any other edit.
	function fillMissingPosters( button ) {
		var region = button.closest( '.gg-courses-builder__content-blocks' );
		var note = region && region.querySelector( '.gg-courses-builder__posters-status' );
		var cards = Array.prototype.filter.call( region ? region.querySelectorAll( '.gg-courses-builder__block' ) : [], function ( card ) {
			var poster = card.querySelector( '.gg-courses-builder__block-poster' );
			var url = card.querySelector( '.gg-courses-builder__block-url' );
			return poster && ! poster.value && url && VIDEO_FILE.test( url.value.trim() );
		} );

		if ( ! cards.length ) {
			if ( note ) {
				note.textContent = i18n.postersNone;
			}
			return Promise.resolve( 0 );
		}

		button.disabled = true;
		if ( note ) {
			note.textContent = i18n.capturing;
		}

		var added = 0;
		return cards.reduce( function ( chain, card ) {
			return chain.then( function () {
				return capturePoster( card ).then( function ( ok ) {
					if ( ok ) {
						added++;
					}
				} );
			} );
		}, Promise.resolve() ).then( function () {
			button.disabled = false;
			if ( note ) {
				note.textContent = added
					? i18n.postersAdded.replace( '%d', String( added ) )
					: i18n.captureFailed;
			}
			return added;
		} );
	}

	function captureFrame( url, at ) {
		return new Promise( function ( resolve, reject ) {
			var video = document.createElement( 'video' );
			video.crossOrigin = 'anonymous';
			video.muted = true;
			video.playsInline = true;
			video.preload = 'metadata';

			var done = false;
			function fail() {
				if ( ! done ) {
					done = true;
					reject( new Error( 'capture' ) );
				}
			}

			// A frame that is still (nearly) black — a slow fade-in — is no
			// poster at all: try two seconds later, a few times, before
			// settling for it. chakrabreathing's recordings are black at 0s
			// and bright from 1s; a longer fade would otherwise ship a black box.
			var target = at;
			var tries = 0;
			function seek( to ) {
				var duration = video.duration;
				if ( isFinite( duration ) && duration > 0 && to > duration - 0.1 ) {
					to = Math.max( 0, duration - 0.1 );
				}
				target = to;
				video.currentTime = to;
			}

			video.addEventListener( 'error', fail );
			video.addEventListener( 'loadedmetadata', function () {
				seek( at );
			} );
			video.addEventListener( 'seeked', function () {
				if ( done ) {
					return;
				}
				try {
					var canvas = document.createElement( 'canvas' );
					canvas.width = video.videoWidth;
					canvas.height = video.videoHeight;
					if ( ! canvas.width || ! canvas.height ) {
						return fail();
					}
					var context = canvas.getContext( '2d' );
					context.drawImage( video, 0, 0, canvas.width, canvas.height );
					if ( tries < 3 && isDark( context, canvas.width, canvas.height ) && target + 2 < video.duration ) {
						tries++;
						return seek( target + 2 );
					}
					canvas.toBlob( function ( blob ) {
						if ( blob ) {
							done = true;
							resolve( blob );
						} else {
							fail();
						}
					}, 'image/jpeg', 0.85 );
				} catch ( e ) {
					// A tainted canvas (cross-origin without CORS) throws here.
					fail();
				}
			} );

			video.src = url;
			video.load();
		} );
	}

	// Mean brightness of a sparse grid of pixels, 0–255; under 16 is black.
	// Throws on a tainted canvas, which the caller already treats as failure.
	function isDark( context, width, height ) {
		var data = context.getImageData( 0, 0, width, height ).data;
		var step = Math.max( 4, Math.floor( data.length / 4 / 2000 ) ) * 4;
		var sum = 0;
		var count = 0;
		for ( var i = 0; i < data.length; i += step ) {
			sum += ( data[ i ] + data[ i + 1 ] + data[ i + 2 ] ) / 3;
			count++;
		}
		return count > 0 && sum / count < 16;
	}

	function uploadPoster( blob ) {
		var name = 'video-poster-' + Date.now() + '.jpg';
		var form = new FormData();
		form.append( 'file', blob, name );
		form.append( 'title', name );
		return fetch( cfg.mediaUploadUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce || '' },
			body: form
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( 'HTTP ' + res.status );
			}
			return res.json();
		} ).then( function ( attachment ) {
			if ( ! attachment || ! attachment.source_url ) {
				throw new Error( 'upload' );
			}
			return attachment.source_url;
		} );
	}

	function paintPosterPreview( card, url ) {
		var preview = card.querySelector( '.gg-courses-builder__poster-preview' );
		if ( ! preview ) {
			return;
		}
		preview.innerHTML = '';
		if ( url ) {
			preview.appendChild( el( 'img', { src: url, alt: '' } ) );
		}
	}

	function paintCoverPreview( card, url ) {
		var preview = card && card.querySelector( '.gg-courses-builder__cover-preview' );
		if ( ! preview ) {
			return;
		}
		preview.innerHTML = '';
		if ( url ) {
			preview.appendChild( el( 'img', { src: url, alt: '' } ) );
		}
	}

	// The practice card on an audio block: cover art, title, teacher line and
	// a short description. All optional; with any one set the member sees the
	// audio as a card instead of the bare strip. A <details>, closed until
	// something is in it, so an audio block that doesn't want a card stays as
	// short as it was. The server (`LessonContentSanitizer::sanitize_audio_card`)
	// stays the authority on what is kept.
	var AUDIO_CARD_KEYS = [ 'cover', 'title', 'teacher', 'description' ];

	function audioCardField( data ) {
		var hasCard = AUDIO_CARD_KEYS.some( function ( key ) {
			return !! ( data[ key ] && String( data[ key ] ).trim() );
		} );

		var cover = mediaField(
			i18n.audioCover,
			el( 'input', { type: 'url', class: 'gg-courses-builder__block-cover', value: data.cover || '' } ),
			'cover',
			i18n.choosePoster,
			i18n.audioCoverHelp
		);
		var preview = el( 'div', { class: 'gg-courses-builder__cover-preview gg-courses-builder__poster-preview' } );
		if ( data.cover ) {
			preview.appendChild( el( 'img', { src: data.cover, alt: '' } ) );
		}
		cover.appendChild( preview );

		var details = el( 'details', { class: 'gg-courses-builder__audio-card' }, [
			el( 'summary', { text: i18n.audioCard } ),
			el( 'p', { class: 'gg-courses-builder__field-help', text: i18n.audioCardHelp } ),
			cover,
			field( i18n.audioTitle, el( 'input', { type: 'text', class: 'gg-courses-builder__block-card-title', maxlength: '160', value: data.title || '' } ) ),
			field( i18n.audioTeacher, el( 'input', { type: 'text', class: 'gg-courses-builder__block-card-teacher', maxlength: '120', placeholder: i18n.audioTeacherPlaceholder, value: data.teacher || '' } ) ),
			field( i18n.audioDescription, el( 'textarea', { class: 'gg-courses-builder__block-card-description', rows: '3', maxlength: '1000' }, [ document.createTextNode( data.description || '' ) ] ) )
		] );
		details.open = hasCard;

		return details;
	}

	// Read the card fields back; only the ones with something in them.
	function collectAudioCard( card, data ) {
		var map = {
			cover: '.gg-courses-builder__block-cover',
			title: '.gg-courses-builder__block-card-title',
			teacher: '.gg-courses-builder__block-card-teacher',
			description: '.gg-courses-builder__block-card-description'
		};
		AUDIO_CARD_KEYS.forEach( function ( key ) {
			var input = card.querySelector( map[ key ] );
			var value = input ? input.value.trim() : '';
			if ( value ) {
				data[ key ] = value;
			}
		} );
	}

	// The lesson's own image: its thumbnail in the course nav and the
	// Curriculum widget when the course shows thumbnails. Optional — without
	// one the lesson's first video poster is used. Lesson-level, saved on the
	// content like the transcript (`content.image`).
	function lessonImageField( content ) {
		var input = el( 'input', { type: 'url', id: 'gg-lesson-image', class: 'gg-courses-builder__lesson-image', value: content.image || '' } );
		var node = mediaField( i18n.lessonImage, input, 'lessonimage', i18n.choosePoster, i18n.lessonImageHelp );
		var preview = el( 'div', { class: 'gg-courses-builder__lesson-image-preview gg-courses-builder__poster-preview' } );
		if ( content.image ) {
			preview.appendChild( el( 'img', { src: content.image, alt: '' } ) );
		}
		node.appendChild( preview );
		input.addEventListener( 'change', function () {
			paintLessonImage( node, input.value.trim() );
		} );
		return node;
	}

	function paintLessonImage( fieldNode, url ) {
		var preview = fieldNode && fieldNode.querySelector( '.gg-courses-builder__lesson-image-preview' );
		if ( ! preview ) {
			return;
		}
		preview.innerHTML = '';
		if ( url ) {
			preview.appendChild( el( 'img', { src: url, alt: '' } ) );
		}
	}

	// The poster field for a video block: the URL input + Choose image, a
	// "Capture frame at second N" control, and a small preview of what is set.
	function posterField( data ) {
		var input = el( 'input', { type: 'url', class: 'gg-courses-builder__block-poster', value: data.poster || '' } );
		var choose = el( 'button', { type: 'button', class: 'button gg-courses-builder__media-button', 'data-action': 'pick-media', 'data-media-kind': 'poster', text: i18n.choosePoster } );
		var at = el( 'input', { type: 'number', class: 'gg-courses-builder__block-poster-at small-text', min: '0', step: '0.5', value: '1' } );
		var capture = el( 'button', { type: 'button', class: 'button', 'data-action': 'capture-poster', text: i18n.captureFrame } );
		var preview = el( 'div', { class: 'gg-courses-builder__poster-preview' } );
		if ( data.poster ) {
			preview.appendChild( el( 'img', { src: data.poster, alt: '' } ) );
		}

		return el( 'div', { class: 'gg-courses-builder__field gg-courses-builder__poster' }, [
			el( 'label', { text: i18n.posterImage } ),
			el( 'div', { class: 'gg-courses-builder__media-row' }, [ input, choose ] ),
			el( 'div', { class: 'gg-courses-builder__media-row gg-courses-builder__poster-capture' }, [
				capture,
				el( 'span', { text: i18n.captureAt } ),
				at,
				el( 'span', { class: 'gg-courses-builder__poster-status', 'aria-live': 'polite' } )
			] ),
			preview,
			el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.posterHelp } )
		] );
	}

	function setValue( node, value ) {
		if ( node ) {
			node.value = value;
		}
	}

	function fillIfEmpty( node, value ) {
		if ( node && ! node.value && value ) {
			node.value = value;
		}
	}

	// ── Rich text (core TinyMCE/Quicktags via wp.editor) ──────────────
	//
	// Rich-text blocks mount a real wp.editor instance. `render()` wipes the
	// mount wholesale, so every live editor MUST be torn down first: TinyMCE
	// keeps a reference to its textarea, and one left pointing at detached DOM
	// both leaks and refuses to re-initialize under the same id.

	var liveEditors = [];

	function hasEditorApi() {
		return !! ( window.wp && window.wp.editor && wp.editor.initialize );
	}

	function textEditorId( blockId ) {
		return 'gg-block-text-' + blockId;
	}

	function initEditors() {
		if ( ! hasEditorApi() ) {
			return;
		}
		Array.prototype.slice.call( mount.querySelectorAll( 'textarea[data-editor="rich"]' ) ).forEach( function ( node ) {
			if ( ! node.id ) {
				return;
			}
			wp.editor.initialize( node.id, {
				tinymce: {
					wpautop: true,
					toolbar1: 'formatselect,styleselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,link,unlink,undo,redo',
					block_formats: 'Paragraph=p;Heading 2=h2;Heading 3=h3;Heading 4=h4',
					// "Text size" — classes, not inline font-size. A class rides
					// the studio's type scale (player.css maps it onto
					// --gg-type-size-*), survives a font change, and passes
					// wp_kses_post untouched; an inline `font-size: 14pt` would
					// do none of those. Applied to the whole block the cursor is
					// in so a paragraph scales as one thing.
					style_formats: [
						{ title: i18n.sizeSmall, selector: 'p,li,blockquote,h2,h3,h4', classes: 'gg-text-sm' },
						{ title: i18n.sizeNormal, selector: 'p,li,blockquote,h2,h3,h4', classes: 'gg-text-md' },
						{ title: i18n.sizeLarge, selector: 'p,li,blockquote,h2,h3,h4', classes: 'gg-text-lg' },
						{ title: i18n.sizeLead, selector: 'p,li,blockquote,h2,h3,h4', classes: 'gg-text-xl' }
					],
					style_formats_merge: false,
					// So the author sees the size in the editor, not only in the player.
					content_style: '.gg-text-sm{font-size:.875em}.gg-text-md{font-size:1em}.gg-text-lg{font-size:1.125em}.gg-text-xl{font-size:1.25em}'
				},
				quicktags: true,
				mediaButtons: true
			} );
			liveEditors.push( node.id );
		} );
	}

	function teardownEditors() {
		if ( hasEditorApi() ) {
			liveEditors.forEach( function ( id ) {
				try {
					wp.editor.remove( id );
				} catch ( e ) {
					// An editor whose DOM already went away — nothing to release.
				}
			} );
		}
		liveEditors = [];
	}

	// Read a rich-text block. Goes through wp.editor.getContent so it is correct
	// in BOTH Visual and Text mode; falls back to the raw textarea when the
	// editor stack is unavailable (then the field is a plain textarea anyway).
	function editorValue( id, node ) {
		if ( hasEditorApi() && -1 !== liveEditors.indexOf( id ) ) {
			try {
				return wp.editor.getContent( id );
			} catch ( e ) {
				// Fall through to the textarea's own value.
			}
		}
		return node ? node.value : '';
	}

	// ── Render ────────────────────────────────────────────────────────

	// The four independently replaceable regions, and the node currently
	// standing in for each.
	//
	// 🚨 **Only `editor` holds TinyMCE.** `render()` used to wipe `mount`
	// wholesale on all 35 of its call sites, which meant every cohort field
	// edit, every resource-section change and every drag-reorder tore down
	// each rich-text editor on the screen and re-initialized it — on a
	// 60-lesson course that is the most expensive thing the builder does, for
	// a change that touched none of it. Regions let the eight cohort/resource
	// actions and the four pure-reorder actions redraw what they changed and
	// leave the editors alone.
	//
	// ⚠ Safe to swap children because every listener is DELEGATED on `mount`
	// (mousedown / dragstart / dragover / drop / dragend / click / change /
	// blur / toggle, bound once at boot). Replacing a region loses no handlers. If a
	// direct listener is ever bound inside a region renderer, this stops being
	// true.
	//
	// The members-only screen (an enrollments-only role, `Menu::SLUG_MEMBERS`)
	// has one region: the Members panel. Nothing else is drawn or loaded.
	var REGIONS = cfg.membersOnly ? [ 'members' ] : [ 'members', 'resources', 'outline', 'editor' ];

	var regionNodes = { members: null, resources: null, outline: null, editor: null };

	// The stable flex container the two panes live in.
	var panesNode = null;

	function buildRegion( name ) {
		if ( 'members' === name ) {
			return renderMembers();
		}
		if ( 'resources' === name ) {
			return renderResources();
		}
		if ( 'outline' === name ) {
			return renderOutline();
		}
		return renderEditor();
	}

	function paintAll() {
		if ( cfg.membersOnly ) {
			mount.innerHTML = '';
			regionNodes.members = buildRegion( 'members' );
			mount.appendChild( regionNodes.members );
			return;
		}

		teardownEditors();
		mount.innerHTML = '';

		regionNodes.members   = buildRegion( 'members' );
		regionNodes.resources = buildRegion( 'resources' );
		regionNodes.outline   = buildRegion( 'outline' );
		regionNodes.editor    = buildRegion( 'editor' );

		panesNode = el( 'div', { class: 'gg-courses-builder__panes' }, [ regionNodes.outline, regionNodes.editor ] );

		mount.appendChild( regionNodes.members );
		mount.appendChild( regionNodes.resources );
		mount.appendChild( panesNode );

		initEditors();
	}

	/**
	 * Redraw the whole builder, or only the regions named.
	 *
	 * Callers that need the author's unsaved text (syncLessonContentFromDom)
	 * still read it BEFORE calling, while the editors are live.
	 *
	 * @param {Array<string>} [regions] Any of REGIONS. Omit for everything,
	 *                                  which is exactly the old behaviour.
	 */
	function render( regions ) {
		var names = regions && regions.length ? regions : REGIONS;

		// A region whose node was never painted (or was removed by a full
		// repaint elsewhere) has nothing to swap — start clean.
		var mounted = REGIONS.every( function ( name ) {
			return regionNodes[ name ] && regionNodes[ name ].parentNode;
		} );

		if ( ! mounted || names === REGIONS ) {
			paintAll();
			return;
		}

		var touchesEditor = -1 !== names.indexOf( 'editor' );

		// Release TinyMCE only when the DOM it points at is about to go.
		if ( touchesEditor ) {
			teardownEditors();
		}

		names.forEach( function ( name ) {
			var next    = buildRegion( name );
			var current = regionNodes[ name ];

			current.parentNode.replaceChild( next, current );
			regionNodes[ name ] = next;
		} );

		if ( touchesEditor ) {
			initEditors();
		}
	}

	// ── Collapsible panels (1.39.1) ─────────────────────────────────────
	//
	// The Members and Resource Library panels sit above the outline, and open
	// they pushed it below the fold — the one thing an author opens the
	// builder for. They now render as `<details>` (keyboard and screen-reader
	// behaviour from the platform, no aria-expanded dance, and they still
	// work with no JS state at all), CLOSED by default, with a count in the
	// summary so the collapsed header still says what is inside.
	//
	// Open/closed is remembered per panel, per browser. `panelMemory` keeps it
	// for this page view even where storage throws (private mode, blocked site
	// data), so a region redraw never snaps an open panel shut.
	var PANEL_STORAGE_KEY = 'gatherGroveCourses.builderPanels';
	var panelMemory = null;

	function panelStates() {
		if ( null !== panelMemory ) {
			return panelMemory;
		}
		panelMemory = {};
		try {
			var stored = JSON.parse( window.localStorage.getItem( PANEL_STORAGE_KEY ) || '{}' );
			if ( stored && 'object' === typeof stored ) {
				Object.keys( stored ).forEach( function ( key ) {
					panelMemory[ key ] = true === stored[ key ];
				} );
			}
		} catch ( e ) {
			// Unreadable or unavailable storage: every panel starts closed.
		}
		return panelMemory;
	}

	function rememberPanel( name, open ) {
		var states = panelStates();
		if ( states[ name ] === open ) {
			return;
		}
		states[ name ] = open;
		try {
			window.localStorage.setItem( PANEL_STORAGE_KEY, JSON.stringify( states ) );
		} catch ( e ) {
			// Storage unavailable — the in-page memory above still holds it.
		}
	}

	/**
	 * A collapsible course-level panel: `<details>` whose `<summary>` carries
	 * the heading (so the document outline keeps it) and a count.
	 *
	 * @param {string}        name     Storage key for this panel.
	 * @param {string}        cls      The panel's own block class.
	 * @param {string}        title    Heading text.
	 * @param {number}        count    Shown after the title.
	 * @param {Array<?Node>} children Panel body.
	 */
	function panel( name, cls, title, count, children ) {
		var heading = el( 'h2', { class: cls + '-title gg-courses-builder__panel-title' }, [
			document.createTextNode( title + ' ' ),
			el( 'span', { class: 'gg-courses-builder__panel-count', text: '· ' + String( count ) } )
		] );
		var node = el( 'details', { class: 'gg-courses-builder__panel ' + cls, 'data-panel': name }, [
			el( 'summary', { class: 'gg-courses-builder__panel-summary' }, [ heading ] ),
			el( 'div', { class: 'gg-courses-builder__panel-body' }, children )
		] );
		node.open = true === panelStates()[ name ];
		return node;
	}

	// ── Members (add / remove people, any course) ───────────────────────
	//
	// Who is enrolled, a people search to add someone, and Remove. Only for
	// holders of gg_manage_enrollments — member data. The search results list
	// is filled in place (not a region redraw) so typing never loses focus.

	function renderMembers() {
		if ( ! cfg.canManageEnrollments || null === state.members ) {
			return el( 'div', { class: 'gg-courses-builder__members is-empty' } );
		}

		var showingRemoved = 'removed' === state.membersView;

		// Enrolled | Removed. aria-pressed toggle buttons, not tabs: the two
		// views share one list area and nothing else changes.
		var views = el( 'div', { class: 'gg-courses-builder__members-views', role: 'group', 'aria-label': i18n.membersTitle }, [
			el( 'button', { type: 'button', class: 'button' + ( showingRemoved ? '' : ' is-active' ), 'data-action': 'members-view', 'data-view': 'active', 'aria-pressed': showingRemoved ? 'false' : 'true', text: i18n.membersViewActive + ' (' + state.members.length + ')' } ),
			el( 'button', { type: 'button', class: 'button' + ( showingRemoved ? ' is-active' : '' ), 'data-action': 'members-view', 'data-view': 'removed', 'aria-pressed': showingRemoved ? 'true' : 'false', text: i18n.membersViewRemoved + ( null === state.removed ? '' : ' (' + state.removed.length + ')' ) } )
		] );

		var node = panel( 'members', 'gg-courses-builder__members', i18n.membersTitle, state.members.length, [ views ].concat( showingRemoved ? renderRemovedMembers() : renderActiveMembers() ) );
		if ( cfg.membersOnly ) {
			// The panel is the whole screen here; never start it closed.
			node.open = true;
		}
		return node;
	}

	function renderActiveMembers() {
		var rows = state.members.map( function ( m ) {
			return el( 'li', { class: 'gg-courses-builder__member' }, [
				el( 'span', { class: 'gg-courses-builder__member-name', text: m.name } ),
				el( 'span', { class: 'gg-courses-builder__member-email', text: m.email || '' } ),
				el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'remove-course-member', 'data-enrollment-id': m.id, text: i18n.removeMember } )
			] );
		} );

		return [
			el( 'p', { class: 'gg-courses-builder__members-intro', text: i18n.membersIntro } ),
			rows.length
				? el( 'ul', { class: 'gg-courses-builder__member-list' }, rows )
				: el( 'p', { class: 'gg-courses-builder__empty', text: i18n.noMembers } ),
			el( 'div', { class: 'gg-courses-builder__field gg-courses-builder__member-add' }, [
				el( 'label', { for: 'gg-member-search', text: i18n.addPerson } ),
				el( 'input', { type: 'search', id: 'gg-member-search', 'data-action': 'member-search', placeholder: i18n.searchPeople, autocomplete: 'off' } ),
				el( 'ul', { class: 'gg-courses-builder__member-results', 'aria-live': 'polite' } )
			] )
		];
	}

	function renderRemovedMembers() {
		if ( null === state.removed ) {
			return [ el( 'p', { class: 'gg-courses-builder__loading', text: '…' } ) ];
		}

		var rows = state.removed.map( function ( m ) {
			return el( 'li', { class: 'gg-courses-builder__member is-removed' }, [
				el( 'span', { class: 'gg-courses-builder__member-name', text: m.name } ),
				el( 'span', { class: 'gg-courses-builder__member-email', text: m.email || '' } ),
				m.removed_at ? el( 'span', { class: 'gg-courses-builder__member-removed', text: ( i18n.removedOn || '%s' ).replace( '%s', formatDate( m.removed_at ) ) } ) : null,
				el( 'button', { type: 'button', class: 'button', 'data-action': 'restore-course-member', 'data-enrollment-id': m.id, text: i18n.restoreMember } )
			] );
		} );

		return [
			el( 'p', { class: 'gg-courses-builder__members-intro', text: i18n.removedIntro } ),
			rows.length
				? el( 'ul', { class: 'gg-courses-builder__member-list' }, rows )
				: el( 'p', { class: 'gg-courses-builder__empty', text: i18n.noRemoved } )
		];
	}

	// A UTC MySQL datetime as the viewer's local date. Falls back to the raw
	// date part where the browser cannot parse it.
	function formatDate( mysql ) {
		var date = new Date( String( mysql ).replace( ' ', 'T' ) + 'Z' );
		return isNaN( date.getTime() ) ? String( mysql ).slice( 0, 10 ) : date.toLocaleDateString();
	}


	function loadMembers() {
		if ( ! cfg.canManageEnrollments ) {
			return Promise.resolve();
		}
		return api( 'GET', '/courses/' + cfg.courseId + '/members' ).then( function ( r ) {
			state.members = r.members || [];
			render( [ 'members' ] );
		} ).catch( function () {
			state.members = null;
		} );
	}

	function loadRemoved() {
		if ( ! cfg.canManageEnrollments ) {
			return Promise.resolve();
		}
		return api( 'GET', '/courses/' + cfg.courseId + '/members?status=removed' ).then( function ( r ) {
			state.removed = r.members || [];
			render( [ 'members' ] );
		} ).catch( notifyError );
	}

	function showMembersView( view ) {
		state.membersView = 'removed' === view ? 'removed' : 'active';
		render( [ 'members' ] );
		if ( 'removed' === state.membersView ) {
			loadRemoved();
		}
	}

	var memberSearchTimer = null;
	var memberSearchSeq = 0;

	function searchPeople( term ) {
		window.clearTimeout( memberSearchTimer );
		var list = mount.querySelector( '.gg-courses-builder__member-results' );
		if ( ! list ) {
			return;
		}
		if ( term.trim().length < 2 ) {
			list.innerHTML = '';
			return;
		}
		memberSearchTimer = window.setTimeout( function () {
			var seq = ++memberSearchSeq;
			api( 'GET', '/members/search?search=' + encodeURIComponent( term.trim() ) ).then( function ( r ) {
				// A slower, older answer must not overwrite a newer one.
				if ( seq !== memberSearchSeq ) {
					return;
				}
				paintPeople( list, r.people || [] );
			} ).catch( notifyError );
		}, 250 );
	}

	function paintPeople( list, people ) {
		var enrolled = {};
		( state.members || [] ).forEach( function ( m ) {
			enrolled[ m.user_id ] = true;
		} );
		list.innerHTML = '';
		if ( ! people.length ) {
			list.appendChild( el( 'li', { class: 'gg-courses-builder__empty', text: i18n.noPeopleFound } ) );
			return;
		}
		people.forEach( function ( p ) {
			var label = p.name + ( p.email ? ' — ' + p.email : '' );
			list.appendChild( el( 'li', { class: 'gg-courses-builder__member-result' }, [
				el( 'span', { text: label } ),
				enrolled[ p.user_id ]
					? el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.alreadyEnrolled } )
					: el( 'button', { type: 'button', class: 'button', 'data-action': 'add-course-member', 'data-user-id': p.user_id, text: i18n.addToCourse } )
			] ) );
		} );
	}

	function addCourseMember( userId ) {
		var body = { user_id: userId };
		api( 'POST', '/courses/' + cfg.courseId + '/members', body ).then( function () {
			return loadMembers();
		} ).catch( notifyError );
	}

	function removeCourseMember( enrollmentId ) {
		if ( ! window.confirm( i18n.confirmRemoveMember ) ) {
			return;
		}
		api( 'DELETE', '/courses/' + cfg.courseId + '/members/' + enrollmentId ).then( function () {
			// The Removed view is stale now; it reloads when next opened.
			state.removed = null;
			return loadMembers();
		} ).catch( notifyError );
	}

	function restoreCourseMember( enrollmentId ) {
		api( 'POST', '/courses/' + cfg.courseId + '/members/' + enrollmentId + '/restore', {} ).then( function () {
			return Promise.all( [ loadMembers(), loadRemoved() ] );
		} ).catch( notifyError );
	}


	// ── Resource Library (course-wide sections, 1.23.0) ───────────────────
	//
	// Course-level, so it sits with the cohorts above the panes. The section
	// list is edited in place and saved as one document (like a lesson's
	// blocks): structural changes sync the DOM into state and re-render; the
	// Save button posts the whole thing.

	function resourcesState() {
		if ( ! state.resources ) {
			state.resources = { version: 1, follow_gating: true, include_lessons: true, sections: [] };
		}
		state.resources.sections = state.resources.sections || [];
		return state.resources;
	}

	function newSectionId() {
		return 's' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 );
	}

	function renderResources() {
		var res = resourcesState();
		var sections = res.sections.map( function ( section, index ) {
			return renderResourceSection( section, index, res.sections.length );
		} );

		var flags = el( 'div', { class: 'gg-courses-builder__resources-flags' }, [
			el( 'div', { class: 'gg-courses-builder__field' }, [
				el( 'label', { class: 'gg-courses-builder__checkbox' }, [
					el( 'input', { type: 'checkbox', id: 'gg-resources-include', checked: !! res.include_lessons } ),
					el( 'span', { text: ' ' + i18n.resourcesIncludeLessons } )
				] )
			] ),
			el( 'div', { class: 'gg-courses-builder__field' }, [
				el( 'label', { class: 'gg-courses-builder__checkbox' }, [
					el( 'input', { type: 'checkbox', id: 'gg-resources-follow', checked: !! res.follow_gating } ),
					el( 'span', { text: ' ' + i18n.resourcesFollowGate } )
				] ),
				el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.resourcesFollowHelp } )
			] )
		] );

		var itemCount = res.sections.reduce( function ( sum, section ) {
			return sum + ( section.items || [] ).length;
		}, 0 );

		return panel( 'resources', 'gg-courses-builder__resources', i18n.resourcesTitle, itemCount, [
			el( 'p', { class: 'gg-courses-builder__resources-intro', text: i18n.resourcesIntro } ),
			flags,
			el( 'div', { class: 'gg-courses-builder__resource-sections' }, sections.length ? sections : [ el( 'p', { class: 'gg-courses-builder__empty', text: i18n.noSections } ) ] ),
			el( 'div', { class: 'gg-courses-builder__resources-actions' }, [
				el( 'button', { type: 'button', class: 'button', 'data-action': 'add-resource-section', text: '+ ' + i18n.addSection } ),
				el( 'button', { type: 'button', class: 'button button-primary', 'data-action': 'save-resources', text: i18n.saveResources } ),
				el( 'span', { class: 'gg-courses-builder__save-status', id: 'gg-resources-status' } )
			] )
		] );
	}

	function renderResourceSection( section, index, total ) {
		var rows = ( section.items || [] ).map( function ( item, itemIndex ) {
			return el( 'div', { class: 'gg-courses-builder__resource' }, [
				el( 'input', { type: 'text', class: 'gg-courses-builder__resource-label', value: item.label || '', placeholder: i18n.resourceLabel } ),
				el( 'input', { type: 'url', class: 'gg-courses-builder__resource-url', value: item.url || '', placeholder: i18n.resourceUrl } ),
				el( 'button', { type: 'button', class: 'button gg-courses-builder__media-button', 'data-action': 'pick-media', 'data-media-kind': 'resource', text: i18n.chooseMedia } ),
				el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'remove-resource-item', 'data-section-id': section.id, 'data-item-index': String( itemIndex ), title: i18n.removeResource, text: '✕' } )
			] );
		} );

		var head = el( 'div', { class: 'gg-courses-builder__resource-section-head' }, [
			el( 'input', { type: 'text', class: 'gg-courses-builder__resource-section-title', value: section.title || '', placeholder: i18n.sectionTitle } ),
			index > 0 ? el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-resource-section-up', 'data-section-id': section.id, title: i18n.moveUp, text: '↑' } ) : null,
			index < total - 1 ? el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-resource-section-down', 'data-section-id': section.id, title: i18n.moveDown, text: '↓' } ) : null,
			el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'remove-resource-section', 'data-section-id': section.id, title: i18n.removeSection, text: '✕' } )
		] );

		return el( 'div', { class: 'gg-courses-builder__resource-section', 'data-section-id': section.id }, [
			head,
			el( 'div', { class: 'gg-courses-builder__resource-rows' }, rows ),
			el( 'button', { type: 'button', class: 'button-link', 'data-action': 'add-resource-item', 'data-section-id': section.id, text: '+ ' + i18n.addResource } )
		] );
	}

	function collectResources() {
		var include = document.getElementById( 'gg-resources-include' );
		var follow = document.getElementById( 'gg-resources-follow' );
		var out = {
			version: 1,
			include_lessons: ! include || include.checked,
			follow_gating: ! follow || follow.checked,
			sections: []
		};
		Array.prototype.slice.call( mount.querySelectorAll( '.gg-courses-builder__resource-section' ) ).forEach( function ( card ) {
			var title = card.querySelector( '.gg-courses-builder__resource-section-title' );
			out.sections.push( {
				id: card.getAttribute( 'data-section-id' ),
				title: title ? title.value : '',
				items: Array.prototype.slice.call( card.querySelectorAll( '.gg-courses-builder__resource' ) ).map( function ( row ) {
					var label = row.querySelector( '.gg-courses-builder__resource-label' );
					var url = row.querySelector( '.gg-courses-builder__resource-url' );
					return { label: label ? label.value : '', url: url ? url.value : '' };
				} )
			} );
		} );
		return out;
	}

	// Structural edits to the library re-render the whole app, so the lesson
	// editor's in-flight text must be captured too (same rule as blocks).
	function syncResourcesFromDom() {
		if ( mount.querySelector( '.gg-courses-builder__resources' ) ) {
			state.resources = collectResources();
		}
		syncLessonContentFromDom();
		return resourcesState();
	}

	function resourceSectionById( id ) {
		return resourcesState().sections.filter( function ( s ) { return s.id === id; } )[ 0 ] || null;
	}

	function addResourceSection() {
		var res = syncResourcesFromDom();
		if ( res.sections.length >= 20 ) {
			return;
		}
		res.sections.push( { id: newSectionId(), title: '', items: [ { label: '', url: '' } ] } );
		render( [ 'resources' ] );
	}

	function removeResourceSection( id ) {
		if ( ! window.confirm( i18n.confirmSection ) ) {
			return;
		}
		var res = syncResourcesFromDom();
		res.sections = res.sections.filter( function ( s ) { return s.id !== id; } );
		render( [ 'resources' ] );
	}

	function moveResourceSection( id, delta ) {
		var res = syncResourcesFromDom();
		var i = res.sections.findIndex( function ( s ) { return s.id === id; } );
		var j = i + delta;
		if ( i < 0 || j < 0 || j >= res.sections.length ) {
			return;
		}
		var tmp = res.sections[ i ];
		res.sections[ i ] = res.sections[ j ];
		res.sections[ j ] = tmp;
		render( [ 'resources' ] );
	}

	function addResourceItem( sectionId ) {
		syncResourcesFromDom();
		var section = resourceSectionById( sectionId );
		if ( ! section || section.items.length >= 50 ) {
			return;
		}
		section.items.push( { label: '', url: '' } );
		render( [ 'resources' ] );
	}

	function removeResourceItem( sectionId, index ) {
		syncResourcesFromDom();
		var section = resourceSectionById( sectionId );
		if ( ! section ) {
			return;
		}
		section.items.splice( index, 1 );
		render( [ 'resources' ] );
	}

	function saveResources() {
		var payload = collectResources();
		var status = document.getElementById( 'gg-resources-status' );
		if ( status ) {
			status.textContent = i18n.saving;
		}
		api( 'POST', '/courses/' + cfg.courseId + '/resources', payload ).then( function ( saved ) {
			state.resources = saved || payload;
			if ( status ) {
				status.textContent = i18n.saved;
			}
		} ).catch( function () {
			if ( status ) {
				status.textContent = i18n.error;
			}
		} );
	}


	function renderOutline() {
		var modules = state.modules.map( function ( module, index ) {
			return renderModule( module, index );
		} );

		var addBtn = el( 'button', { type: 'button', class: 'button gg-courses-builder__add-module', 'data-action': 'add-module', text: '+ ' + i18n.addModule } );

		return el( 'aside', { class: 'gg-courses-builder__outline' }, modules.concat( [ addBtn ] ) );
	}

	function renderModule( module, index ) {
		var titleInput = el( 'input', { type: 'text', class: 'gg-courses-builder__module-title', value: module.title, 'data-action': 'rename-module', 'data-module-id': module.id } );

		var controls = el( 'div', { class: 'gg-courses-builder__module-controls' }, [
			el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-module-up', 'data-module-id': module.id, title: i18n.moveUp, text: '↑' } ),
			el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-module-down', 'data-module-id': module.id, title: i18n.moveDown, text: '↓' } ),
			el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'delete-module', 'data-module-id': module.id, title: i18n.deleteModule, text: '✕' } )
		] );

		var lessons = ( module.lessons || [] ).map( function ( lesson, lIndex ) {
			return renderLessonRow( lesson, module.id, lIndex );
		} );

		var addLesson = el( 'button', { type: 'button', class: 'button-link gg-courses-builder__add-lesson', 'data-action': 'add-lesson', 'data-module-id': module.id, text: '+ ' + i18n.addLesson } );

		// The <ul> carries the module id so a lesson can be dropped into an
		// empty module (no row to aim at) and land in the right parent.
		return el( 'div', { class: 'gg-courses-builder__module', 'data-drag-kind': 'module', 'data-drag-id': String( module.id ) }, [
			el( 'div', { class: 'gg-courses-builder__module-head' }, [ dragHandle(), titleInput, controls ] ),
			renderModulePrereq( module ),
			el( 'ul', { class: 'gg-courses-builder__lessons', 'data-module-id': String( module.id ) }, lessons ),
			addLesson
		] );
	}

	// A grab affordance. The card is NOT draggable at rest — mousedown here arms
	// it (see the mousedown delegate) so that click-dragging to select text
	// inside the card's own inputs keeps working normally.
	function dragHandle() {
		return el( 'span', {
			class: 'gg-courses-builder__drag-handle',
			'data-drag-handle': '1',
			title: i18n.dragHandle,
			'aria-hidden': 'true',
			text: '⠿'
		} );
	}

	// "Unlocks after" gate (ADR 0009 §4): lock this module until another module in
	// the course is complete. Null child (skipped by el()) when there is nothing
	// else to require yet.
	function renderModulePrereq( module ) {
		var others = state.modules.filter( function ( m ) { return m.id !== module.id; } );
		if ( ! others.length ) {
			return null;
		}

		var select = el( 'select', { class: 'gg-courses-builder__module-prereq', 'data-action': 'change-module-prereq', 'data-module-id': module.id } );
		var none = el( 'option', { value: '0', text: i18n.noPrereq } );
		if ( ! module.prerequisite_module_id ) {
			none.selected = true;
		}
		select.appendChild( none );

		others.forEach( function ( m ) {
			var option = el( 'option', { value: String( m.id ), text: m.title || i18n.untitled } );
			if ( module.prerequisite_module_id === m.id ) {
				option.selected = true;
			}
			select.appendChild( option );
		} );

		return el( 'label', { class: 'gg-courses-builder__module-prereq-label' }, [
			document.createTextNode( i18n.unlocksAfter + ' ' ),
			select
		] );
	}

	function renderLessonRow( lesson, moduleId, lIndex ) {
		var isCurrent = lesson.id === state.selectedLessonId;
		var label = lesson.title || i18n.untitled;
		var classes = 'gg-courses-builder__lesson' + ( isCurrent ? ' is-current' : '' );

		var title = el( 'button', { type: 'button', class: 'gg-courses-builder__lesson-title', 'data-action': 'select-lesson', 'data-lesson-id': lesson.id, text: label } );
		var preview = lesson.is_preview ? el( 'span', { class: 'gg-courses-builder__tag', text: 'preview' } ) : null;

		// Deep-link this lesson in the real player. The nonce is minted once in
		// PHP for the course; only the lesson id varies, so the link is built
		// here rather than round-tripping for a token per row.
		// Keyed off the lesson UUID: the player resolves ?gather_grove_courses_lesson= by uuid,
		// not by row id, so a numeric id silently lands on the default lesson.
		var previewLink = null;
		if ( cfg.previewUrl && cfg.lessonQueryVar && lesson.uuid ) {
			var sep = cfg.previewUrl.indexOf( '?' ) === -1 ? '?' : '&';
			previewLink = el( 'a', {
				class: 'gg-courses-builder__lesson-preview',
				href: cfg.previewUrl + sep + encodeURIComponent( cfg.lessonQueryVar ) + '=' + encodeURIComponent( lesson.uuid ),
				target: '_blank',
				rel: 'noopener',
				title: i18n.previewLesson,
				text: '↗'
			} );
		}

		var controls = el( 'span', { class: 'gg-courses-builder__lesson-controls' }, [
			previewLink,
			el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-lesson-up', 'data-lesson-id': lesson.id, 'data-module-id': moduleId, title: i18n.moveUp, text: '↑' } ),
			el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-lesson-down', 'data-lesson-id': lesson.id, 'data-module-id': moduleId, title: i18n.moveDown, text: '↓' } ),
			el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'delete-lesson', 'data-lesson-id': lesson.id, title: i18n.deleteLesson, text: '✕' } )
		] );

		return el( 'li', {
			class: classes,
			'data-drag-kind': 'lesson',
			'data-drag-id': String( lesson.id ),
			'data-module-id': String( moduleId )
		}, [ dragHandle(), title, preview, controls ] );
	}

	function renderEditor() {
		var lesson = state.selectedLessonId ? findLesson( state.selectedLessonId ) : null;
		if ( ! lesson ) {
			return el( 'section', { class: 'gg-courses-builder__editor' }, [
				el( 'p', { class: 'gg-courses-builder__empty', text: i18n.selectLesson } )
			] );
		}

		var content = lessonContent( lesson );

		var fields = [
			field( i18n.title, el( 'input', { type: 'text', id: 'gg-lesson-title', value: lesson.title || '' } ) )
		];

		fields.push( renderBlocksField( content ) );
		fields.push( field( i18n.transcript, el( 'textarea', { id: 'gg-lesson-transcript', rows: '3' }, [ document.createTextNode( content.transcript || '' ) ] ) ) );
		fields.push( lessonImageField( content ) );

		var previewLabel = el( 'label', { class: 'gg-courses-builder__check' }, [
			el( 'input', { type: 'checkbox', id: 'gg-lesson-preview', checked: !! lesson.is_preview } ),
			document.createTextNode( ' ' + i18n.isPreview )
		] );

		var durationValue = ( lesson.estimated_duration_min === null || typeof lesson.estimated_duration_min === 'undefined' ) ? '' : String( lesson.estimated_duration_min );
		var durationField = el( 'div', { class: 'gg-courses-builder__field' }, [
			el( 'label', { for: 'gg-lesson-duration', text: i18n.duration } ),
			el( 'input', { type: 'number', id: 'gg-lesson-duration', min: '0', step: '1', value: durationValue } ),
			el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.durationHelp } )
		] );
		fields.push( durationField );



		var saveBtn = el( 'button', { type: 'button', class: 'button button-primary', 'data-action': 'save-lesson', text: i18n.save } );
		var status = el( 'span', { class: 'gg-courses-builder__save-status', id: 'gg-lesson-status' } );

		var checks = [ previewLabel ];

		var sections = [
			el( 'div', { class: 'gg-courses-builder__fields' }, fields.concat( checks ) ),
			el( 'div', { class: 'gg-courses-builder__editor-actions' }, [ saveBtn, status ] )
		];

		return el( 'section', { class: 'gg-courses-builder__editor', 'data-lesson-id': lesson.id }, sections );
	}


	function field( labelText, input ) {
		return el( 'div', { class: 'gg-courses-builder__field' }, [
			el( 'label', { text: labelText } ),
			input
		] );
	}

	// A URL field paired with its Media Library button. `kind` selects the
	// library filter and the frame title (see MEDIA_SPECS).
	// Watch gate for one media block. It lives HERE, on the block, rather than in
	// lesson settings, because a lesson can hold a main video that should gate
	// completion and a ten-second aside that should not — and because the author
	// should meet the setting where they added the video, not hunt for it.
	//
	// The checkbox and the number are one setting in the stored data: absent means
	// ungated, an int 1–100 means gated at that coverage. No redundant
	// boolean-plus-int, so the two can never disagree.
	function watchGateField( data ) {
		var percent = parseInt( data.watch_percent, 10 );
		var trackable = isTrackableMediaUrl( data.url || '' );
		var gated = trackable && percent >= 1 && percent <= 100;

		var number = el( 'input', {
			type: 'number',
			class: 'gg-courses-builder__block-watch-percent small-text',
			min: '1',
			max: '100',
			step: '1',
			value: gated ? String( percent ) : '90'
		} );
		number.disabled = ! gated;

		var toggle = el( 'input', { type: 'checkbox', class: 'gg-courses-builder__block-watch-gate', checked: gated } );
		toggle.disabled = ! trackable;
		toggle.addEventListener( 'change', function () {
			number.disabled = ! toggle.checked;
		} );

		var note = el( 'span', { class: 'gg-courses-builder__field-help gg-courses-builder__block-watch-note', text: i18n.watchGateUnavailable || '' } );
		note.hidden = trackable;

		return el( 'div', { class: 'gg-courses-builder__field gg-courses-builder__watch-gate' }, [
			el( 'label', { class: 'gg-courses-builder__checkbox' }, [
				toggle,
				el( 'span', { text: ' ' + i18n.watchGate } )
			] ),
			el( 'div', { class: 'gg-courses-builder__media-row' }, [
				number,
				el( 'span', { text: '%' } )
			] ),
			note,
			el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.watchGateHelp } )
		] );
	}

	// Whether media.js could measure coverage on this URL: a direct media file
	// (by extension), which the player renders as our own <video>/<audio>. A
	// YouTube / Vimeo / Spotify link renders as the provider's iframe and can
	// never report how much was watched, so a gate there could never open. This
	// mirrors `Lessons\WatchGate::is_trackable_url()`, which stays the authority:
	// the sanitizer drops `watch_percent` on anything it refuses, whatever this
	// says. The extension list comes from the server so the two cannot drift.
	var TRACKABLE_EXTENSIONS = Array.isArray( cfg.trackableExtensions ) && cfg.trackableExtensions.length
		? cfg.trackableExtensions
		: [ 'mp4', 'm4v', 'webm', 'ogv', 'mov', 'mp3', 'm4a', 'm4b', 'aac', 'oga', 'ogg', 'opus', 'wav', 'flac' ];

	function isTrackableMediaUrl( url ) {
		url = String( url || '' ).trim();
		if ( ! url ) {
			return false;
		}
		var path = url.split( '#' )[ 0 ].split( '?' )[ 0 ];
		var slash = path.lastIndexOf( '/' );
		var name = slash >= 0 ? path.slice( slash + 1 ) : path;
		// A URL whose last segment is the host itself ("https://x.test") has no file.
		if ( /^[a-z][a-z0-9+.-]*:\/\/[^/]*$/i.test( path ) ) {
			return false;
		}
		var dot = name.lastIndexOf( '.' );
		if ( dot < 1 ) {
			return false;
		}
		return TRACKABLE_EXTENSIONS.indexOf( name.slice( dot + 1 ).toLowerCase() ) !== -1;
	}

	// Re-evaluate a media block's watch-gate control after its URL changes
	// (typed, pasted, or picked from the Media Library). An untrackable URL
	// unticks and disables the gate and shows why; a trackable one re-enables
	// the checkbox but never ticks it — opting in stays the author's call.
	function refreshWatchGate( card ) {
		if ( ! card ) {
			return;
		}
		var urlEl = card.querySelector( '.gg-courses-builder__block-url' );
		var toggle = card.querySelector( '.gg-courses-builder__block-watch-gate' );
		var number = card.querySelector( '.gg-courses-builder__block-watch-percent' );
		var note = card.querySelector( '.gg-courses-builder__block-watch-note' );
		if ( ! urlEl || ! toggle ) {
			return;
		}
		var trackable = isTrackableMediaUrl( urlEl.value );
		toggle.disabled = ! trackable;
		if ( ! trackable ) {
			toggle.checked = false;
		}
		if ( number ) {
			number.disabled = ! toggle.checked;
		}
		if ( note ) {
			note.hidden = trackable;
		}
	}

	function mediaField( labelText, input, kind, buttonText, helpText ) {
		var button = el( 'button', {
			type: 'button',
			class: 'button gg-courses-builder__media-button',
			'data-action': 'pick-media',
			'data-media-kind': kind,
			text: buttonText || i18n.chooseMedia
		} );

		var children = [
			el( 'label', { text: labelText } ),
			el( 'div', { class: 'gg-courses-builder__media-row' }, [ input, button ] )
		];

		if ( helpText ) {
			children.push( el( 'span', { class: 'gg-courses-builder__field-help', text: helpText } ) );
		}

		return el( 'div', { class: 'gg-courses-builder__field' }, children );
	}


	// ── Content blocks (ordered multi-block lesson content, v2) ─────────

	// Normalize a lesson's content into the v2 blocks shape the editor works
	// on. The server always returns v2 (stored v1 rows are migrated on read),
	// so this only has to cover a null content (a brand-new lesson).
	function lessonContent( lesson ) {
		var content = lesson.content || {};
		return {
			version: 2,
			blocks: content.blocks || [],
			transcript: content.transcript || '',
			image: content.image || ''
		};
	}

	// Client-generated block id: a short unique string, stable across saves
	// (the server round-trips it).
	function newBlockId() {
		return 'b' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 );
	}

	function blockTypeLabel( type ) {
		var labels = {
			text: i18n.typeText,
			video: i18n.typeVideo,
			audio: i18n.typeAudio,
			gallery: i18n.typeGallery,
			file: i18n.typeFile,
			materials: i18n.materials,
			form: i18n.typeForm,
			interactive: ( IA && IA.label ) || i18n.typeInteractive,
			spacer: i18n.typeSpacer,
			divider: i18n.typeDivider
		};
		return labels[ type ] || type;
	}

	// The lesson content area: one card per block (type label, its fields,
	// up/down/remove), an add-block menu, and the author's "Authoring format"
	// preference (the default format of NEW text blocks).
	function renderBlocksField( content ) {
		var cards = content.blocks.map( function ( block, index ) {
			return renderBlock( block, index, content.blocks.length );
		} );

		var typeSelect = el( 'select', { id: 'gg-add-block-type' } );
		var addTypes = [ [ 'text', i18n.typeText ], [ 'video', i18n.typeVideo ], [ 'audio', i18n.typeAudio ], [ 'gallery', i18n.typeGallery ], [ 'file', i18n.typeFile ], [ 'materials', i18n.materials ], [ 'form', i18n.typeForm ] ];
		// Offered only when a widget is registered (spec §1.1: no widget, no menu item).
		if ( IA && IA.available() ) {
			addTypes.push( [ 'interactive', IA.label ] );
		}
		addTypes.push( [ 'spacer', i18n.typeSpacer ], [ 'divider', i18n.typeDivider ] );
		addTypes.forEach( function ( opt ) {
			typeSelect.appendChild( el( 'option', { value: opt[ 0 ], text: opt[ 1 ] } ) );
		} );

		return el( 'div', { class: 'gg-courses-builder__field gg-courses-builder__content-blocks' }, [
			el( 'label', { text: i18n.lessonContent } ),
			el( 'div', { class: 'gg-courses-builder__blocks' }, cards.length ? cards : [ el( 'p', { class: 'gg-courses-builder__empty', text: i18n.noBlocks } ) ] ),
			el( 'div', { class: 'gg-courses-builder__add-block' }, [
				typeSelect,
				el( 'button', { type: 'button', class: 'button', 'data-action': 'add-block', text: '+ ' + i18n.addBlock } ),
				el( 'button', { type: 'button', class: 'button', 'data-action': 'fill-posters', text: i18n.addMissingPosters } ),
				el( 'span', { class: 'gg-courses-builder__posters-status', role: 'status' } )
			] ),
			renderAuthoringFormat()
		] );
	}

	// The per-author "Authoring format" default (user meta via REST). A quiet
	// corner of the content section: it only affects NEW text blocks; each text
	// block keeps its own per-block toggle.
	function renderAuthoringFormat() {
		var select = el( 'select', { id: 'gg-authoring-format', 'data-action': 'authoring-format' } );
		[ [ 'html', i18n.formatHtml ], [ 'md', i18n.formatMarkdown ] ].forEach( function ( opt ) {
			var option = el( 'option', { value: opt[ 0 ], text: opt[ 1 ] } );
			if ( opt[ 0 ] === ( cfg.authoringFormat || 'html' ) ) {
				option.selected = true;
			}
			select.appendChild( option );
		} );

		return el( 'div', { class: 'gg-courses-builder__authoring-format' }, [
			el( 'label', { for: 'gg-authoring-format', text: i18n.authoringFormat } ),
			select,
			el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.authoringFormatHelp } )
		] );
	}

	function renderBlock( block, index, total ) {
		var head = el( 'div', { class: 'gg-courses-builder__block-head' }, [
			dragHandle(),
			el( 'span', { class: 'gg-courses-builder__tag', text: blockTypeLabel( block.type ) } ),
			el( 'span', { class: 'gg-courses-builder__block-controls' }, [
				index > 0 ? el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-block-up', 'data-block-id': block.id, title: i18n.moveUp, text: '↑' } ) : null,
				index < total - 1 ? el( 'button', { type: 'button', class: 'button-link', 'data-action': 'move-block-down', 'data-block-id': block.id, title: i18n.moveDown, text: '↓' } ) : null,
				el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'remove-block', 'data-block-id': block.id, title: i18n.removeBlock, text: '✕' } )
			] )
		] );

		return el( 'div', {
			class: 'gg-courses-builder__block',
			'data-block-id': block.id,
			'data-block-type': block.type,
			'data-drag-kind': 'block',
			'data-drag-id': block.id
		}, [ head ].concat( blockFields( block ) ) );
	}

	// Per-type block fields — exactly the fields the single-type editor had.
	function blockFields( block ) {
		var data = block.data || {};
		switch ( block.type ) {
			case 'text':
				return textBlockFields( block );
			case 'video':
				return [
					mediaField( i18n.videoUrl, el( 'input', { type: 'url', class: 'gg-courses-builder__block-url', value: data.url || '' } ), 'video', i18n.chooseVideo, i18n.videoUrlHelp ),
					posterField( data ),
					watchGateField( data ),
					inResourcesField( block )
				];
			case 'audio':
				return [
					mediaField( i18n.audioUrl, el( 'input', { type: 'url', class: 'gg-courses-builder__block-url', value: data.url || '' } ), 'audio', i18n.chooseAudio ),
					audioCardField( data ),
					watchGateField( data ),
					inResourcesField( block )
				];
			case 'gallery':
				return [ mediaField( i18n.galleryUrls, el( 'textarea', { class: 'gg-courses-builder__block-gallery', rows: '5', placeholder: i18n.galleryHelp }, [ document.createTextNode( galleryLines( data ) ) ] ), 'gallery', i18n.chooseImages, i18n.galleryHelp ) ];
			case 'file':
				return [
					mediaField( i18n.fileUrl, el( 'input', { type: 'url', class: 'gg-courses-builder__block-file-url', value: data.url || '' } ), 'file', i18n.chooseMedia ),
					field( i18n.fileLabel, el( 'input', { type: 'text', class: 'gg-courses-builder__block-file-label', value: data.label || '' } ) ),
					inResourcesField( block )
				];
			case 'materials':
				return [ materialsBlockFields( block ), inResourcesField( block ) ];
			case 'form':
				return formBlockFields( data );
			case 'interactive':
				return IA ? IA.fields( block, { el: el, field: field } ) : [ el( 'p', { class: 'gg-courses-builder__field-help', text: i18n.blockKept } ) ];
			case 'spacer':
				return [ choiceField( i18n.spacerSize, 'gg-courses-builder__block-spacer-size', [ [ 'sm', i18n.sizeSmall ], [ 'md', i18n.sizeMedium ], [ 'lg', i18n.sizeLarge ], [ 'xl', i18n.sizeXLarge ] ], data.size || 'md', i18n.spacerHelp ) ];
			case 'divider':
				return [ choiceField( i18n.dividerStyle, 'gg-courses-builder__block-divider-style', [ [ 'line', i18n.dividerLine ], [ 'dots', i18n.dividerDots ], [ 'short', i18n.dividerShort ] ], data.style || 'line' ) ];
			default:
				return [];
		}
	}

	// "Also show in Resources" — the per-block opt-in that lists this block in
	// the course's Resources tab, grouped under its lesson. Offered only on the
	// block types a member would come BACK to (mirrors the server's
	// `LessonContentSanitizer::RESOURCE_BLOCK_TYPES`, which stays the authority:
	// it drops the flag anywhere else). Stored as `in_resources: true` or not at
	// all, so an untouched block saves exactly what it always did.
	var RESOURCE_TYPES = [ 'video', 'audio', 'file', 'materials' ];

	function inResourcesField( block ) {
		var data = block.data || {};
		var media = block.type === 'video' || block.type === 'audio';

		return el( 'div', { class: 'gg-courses-builder__field gg-courses-builder__in-resources' }, [
			el( 'label', { class: 'gg-courses-builder__checkbox' }, [
				el( 'input', { type: 'checkbox', class: 'gg-courses-builder__block-in-resources', checked: true === data.in_resources } ),
				el( 'span', { text: ' ' + i18n.inResources } )
			] ),
			el( 'span', { class: 'gg-courses-builder__field-help', text: ( media ? i18n.inResourcesMediaHelp : i18n.inResourcesFilesHelp ) || '' } )
		] );
	}

	// A labelled <select> over fixed choices — the Spacer and Divider blocks
	// are nothing but one of these. `options` is [ [ value, label ], … ].
	function choiceField( labelText, className, options, current, helpText ) {
		var select = el( 'select', { class: className } );
		options.forEach( function ( opt ) {
			var option = el( 'option', { value: opt[ 0 ], text: opt[ 1 ] } );
			if ( opt[ 0 ] === current ) {
				option.selected = true;
			}
			select.appendChild( option );
		} );
		var wrap = field( labelText, select );
		if ( helpText ) {
			wrap.appendChild( el( 'span', { class: 'gg-courses-builder__field-help', text: helpText } ) );
		}
		return wrap;
	}

	// Form block: pick one of the site's GG Forms forms, plus the per-block
	// "completes the lesson" opt-in. The form list is localized from PHP
	// (Support\FormsCatalog) — with Forms inactive it is empty, and we say so
	// rather than rendering an empty select.
	function formBlockFields( data ) {
		var options = cfg.formOptions || [];
		if ( ! options.length ) {
			return [ el( 'p', { class: 'gg-courses-builder__field-help', text: i18n.formNone } ) ];
		}

		var select = el( 'select', { class: 'gg-courses-builder__block-form-uuid' } );
		select.appendChild( el( 'option', { value: '', text: i18n.formChoose } ) );
		options.forEach( function ( opt ) {
			var option = el( 'option', { value: opt.uuid, text: opt.title } );
			if ( opt.uuid === data.form_uuid ) {
				option.selected = true;
			}
			select.appendChild( option );
		} );

		return [
			field( i18n.formSelect, select ),
			el( 'div', { class: 'gg-courses-builder__field' }, [
				el( 'label', { class: 'gg-courses-builder__checkbox' }, [
					el( 'input', { type: 'checkbox', class: 'gg-courses-builder__block-form-completes', checked: !! data.completes_lesson } ),
					el( 'span', { text: ' ' + i18n.formCompletes } )
				] ),
				el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.formCompletesHelp } )
			] )
		];
	}

	// Text block: a Rich text / Markdown toggle + the body field. Rich text
	// mounts a core wp.editor instance (Visual + Text tabs, the same editor the
	// author knows from posts); Markdown stays a plain textarea, because a
	// WYSIWYG over Markdown source would fight the author on every keystroke.
	// In MD mode the textarea holds the Markdown source (converted server-side
	// on save; the stored source survives for lossless editing).
	function textBlockFields( block ) {
		var data = block.data || {};
		var format = data.format === 'md' ? 'md' : 'html';
		var rich = 'html' === format && hasEditorApi();

		var formatSelect = el( 'select', { class: 'gg-courses-builder__block-format', 'data-action': 'block-format' } );
		[ [ 'html', i18n.formatHtml ], [ 'md', i18n.formatMarkdown ] ].forEach( function ( opt ) {
			var option = el( 'option', { value: opt[ 0 ], text: opt[ 1 ] } );
			if ( opt[ 0 ] === format ) {
				option.selected = true;
			}
			formatSelect.appendChild( option );
		} );

		var attrs = { class: 'gg-courses-builder__block-text', rows: '8' };
		if ( rich ) {
			// initEditors() picks the textarea up by this marker after render.
			attrs.id = textEditorId( block.id );
			attrs[ 'data-editor' ] = 'rich';
		}

		var textarea = el( 'textarea', attrs, [
			document.createTextNode( ( format === 'md' ? data.source : data.html ) || '' )
		] );

		var bodyField = field( i18n.body, textarea );
		if ( format === 'md' ) {
			bodyField.appendChild( el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.mdHelp } ) );
		}

		return [ field( i18n.format, formatSelect ), bodyField ];
	}

	// Materials block: label + URL rows with add/remove — the same repeater the
	// per-lesson materials list had, now scoped to its block.
	function materialsBlockFields( block ) {
		var rows = ( ( block.data || {} ).items || [] ).map( function ( material, index ) {
			return el( 'div', { class: 'gg-courses-builder__material' }, [
				el( 'input', { type: 'text', class: 'gg-courses-builder__material-label', value: material.label || '', placeholder: i18n.materialLabel } ),
				el( 'input', { type: 'url', class: 'gg-courses-builder__material-url', value: material.url || '', placeholder: i18n.materialUrl } ),
				el( 'button', { type: 'button', class: 'button gg-courses-builder__media-button', 'data-action': 'pick-media', 'data-media-kind': 'material', text: i18n.chooseMedia } ),
				el( 'button', { type: 'button', class: 'button-link gg-courses-builder__danger', 'data-action': 'remove-block-material', 'data-block-id': block.id, 'data-material-index': String( index ), title: i18n.removeMaterial, text: '✕' } )
			] );
		} );

		return el( 'div', { class: 'gg-courses-builder__field gg-courses-builder__materials' }, [
			el( 'div', { class: 'gg-courses-builder__material-rows' }, rows ),
			el( 'button', { type: 'button', class: 'button-link', 'data-action': 'add-block-material', 'data-block-id': block.id, text: '+ ' + i18n.addMaterial } ),
			el( 'span', { class: 'gg-courses-builder__field-help', text: i18n.materialsHelp } )
		] );
	}

	function galleryLines( data ) {
		return ( data.images || [] ).map( function ( image ) {
			return image && image.url ? image.url : '';
		} ).filter( function ( url ) {
			return '' !== url;
		} ).join( '\n' );
	}

	// ── Content collection (DOM → v2 payload) ───────────────────────────

	function collectContent() {
		var content = { version: 2, blocks: [] };
		Array.prototype.slice.call( mount.querySelectorAll( '.gg-courses-builder__block' ) ).forEach( function ( card ) {
			content.blocks.push( collectBlock( card ) );
		} );
		var transcript = document.getElementById( 'gg-lesson-transcript' );
		if ( transcript ) {
			content.transcript = transcript.value;
		}
		// Only when set, so a lesson without an image saves what it always did.
		var image = document.getElementById( 'gg-lesson-image' );
		if ( image && image.value.trim() ) {
			content.image = image.value.trim();
		}
		return content;
	}

	function collectBlock( card ) {
		var type = card.getAttribute( 'data-block-type' );
		var block = { id: card.getAttribute( 'data-block-id' ), type: type, data: {} };

		if ( type === 'text' ) {
			var formatEl = card.querySelector( '.gg-courses-builder__block-format' );
			var textEl = card.querySelector( '.gg-courses-builder__block-text' );
			var isMd = formatEl && formatEl.value === 'md';
			// Read from wherever the body CURRENTLY lives — a live TinyMCE wins,
			// because its content is not mirrored into the textarea until it
			// syncs. Deliberately independent of `isMd`: on a Rich text →
			// Markdown toggle the select already reads 'md' while the text is
			// still in the editor, and keying the read off the new format would
			// silently drop the author's body.
			var text = editorValue( textEditorId( block.id ), textEl );
			if ( isMd ) {
				block.data = { format: 'md', source: text };
			} else {
				block.data = { format: 'html', html: text };
			}
		} else if ( type === 'video' || type === 'audio' ) {
			var urlEl = card.querySelector( '.gg-courses-builder__block-url' );
			var gateEl = card.querySelector( '.gg-courses-builder__block-watch-gate' );
			var pctEl = card.querySelector( '.gg-courses-builder__block-watch-percent' );
			block.data = { url: urlEl ? urlEl.value : '' };
			// Only written when gated. The sanitizer treats an absent key as
			// ungated, so omitting it is how a block is turned back off — and it is
			// what keeps every pre-existing media block ungated forever.
			if ( gateEl && gateEl.checked && pctEl && isTrackableMediaUrl( block.data.url ) ) {
				block.data.watch_percent = parseInt( pctEl.value, 10 ) || 90;
			}
			var posterEl = card.querySelector( '.gg-courses-builder__block-poster' );
			if ( type === 'video' && posterEl && posterEl.value.trim() ) {
				block.data.poster = posterEl.value.trim();
			}
			if ( type === 'audio' ) {
				collectAudioCard( card, block.data );
			}
		} else if ( type === 'file' ) {
			var fileUrl = card.querySelector( '.gg-courses-builder__block-file-url' );
			var fileLabel = card.querySelector( '.gg-courses-builder__block-file-label' );
			block.data = { url: fileUrl ? fileUrl.value : '', label: fileLabel ? fileLabel.value : '' };
		} else if ( type === 'gallery' ) {
			block.data = { images: collectGalleryImages( card, block.id ) };
		} else if ( type === 'materials' ) {
			block.data = { items: collectBlockMaterials( card ) };
		} else if ( type === 'form' ) {
			var formUuid = card.querySelector( '.gg-courses-builder__block-form-uuid' );
			var completes = card.querySelector( '.gg-courses-builder__block-form-completes' );
			block.data = {
				form_uuid: formUuid ? formUuid.value : '',
				completes_lesson: !! ( completes && completes.checked )
			};
		} else if ( type === 'spacer' ) {
			var sizeEl = card.querySelector( '.gg-courses-builder__block-spacer-size' );
			block.data = { size: sizeEl ? sizeEl.value : 'md' };
		} else if ( type === 'divider' ) {
			var styleEl = card.querySelector( '.gg-courses-builder__block-divider-style' );
			block.data = { style: styleEl ? styleEl.value : 'line' };
		} else if ( type === 'interactive' && IA ) {
			block.data = IA.collect( card );
		} else {
			// A block this builder can't edit (an interactive block where the
			// block isn't available): save it exactly as it was loaded.
			var kept = findBlock( block.id );
			block.data = kept && kept.data ? kept.data : {};
		}

		// Only written when ticked — absent is "off" (see inResourcesField).
		var inResourcesEl = card.querySelector( '.gg-courses-builder__block-in-resources' );
		if ( RESOURCE_TYPES.indexOf( type ) !== -1 && inResourcesEl && inResourcesEl.checked ) {
			block.data.in_resources = true;
		}

		return block;
	}

	function collectBlockMaterials( card ) {
		return Array.prototype.slice.call( card.querySelectorAll( '.gg-courses-builder__material' ) ).map( function ( row ) {
			var label = row.querySelector( '.gg-courses-builder__material-label' );
			var url = row.querySelector( '.gg-courses-builder__material-url' );
			return { label: label ? label.value : '', url: url ? url.value : '' };
		} );
	}

	// The gallery textarea is one image URL per line. Alt text has no authoring
	// field here yet — preserve any alt already stored (e.g. from an import) for
	// URLs that survive the edit rather than dropping it.
	function collectGalleryImages( card, blockId ) {
		var node = card.querySelector( '.gg-courses-builder__block-gallery' );
		if ( ! node ) {
			return [];
		}
		var stored = findBlock( blockId );
		var alts = {};
		( ( stored && stored.data && stored.data.images ) || [] ).forEach( function ( image ) {
			if ( image && image.url ) {
				alts[ image.url ] = image.alt || '';
			}
		} );
		return node.value.split( '\n' ).map( function ( line ) {
			return line.trim();
		} ).filter( function ( line ) {
			return '' !== line;
		} ).map( function ( url ) {
			return { url: url, alt: alts[ url ] || '' };
		} );
	}

	function findBlock( blockId ) {
		var lesson = findLesson( state.selectedLessonId );
		var blocks = ( lesson && lesson.content && lesson.content.blocks ) || [];
		return blocks.filter( function ( b ) { return b.id === blockId; } )[ 0 ] || null;
	}

	function val( id ) {
		var node = document.getElementById( id );
		return node ? node.value : '';
	}

	// ── Actions ─────────────────────────────────────────────────────────

	function moduleById( id ) {
		return state.modules.filter( function ( m ) { return m.id === id; } )[ 0 ] || null;
	}

	function addModule() {
		api( 'POST', '/courses/' + cfg.courseId + '/modules', { title: i18n.newModuleTitle } ).then( function ( module ) {
			module.lessons = module.lessons || [];
			state.modules.push( module );
			render();
		} ).catch( notifyError );
	}

	function deleteModule( id ) {
		if ( ! window.confirm( i18n.confirmModule ) ) {
			return;
		}
		api( 'DELETE', '/modules/' + id ).then( function () {
			state.modules = state.modules.filter( function ( m ) { return m.id !== id; } );
			render();
		} ).catch( notifyError );
	}

	function renameModule( id, title ) {
		var module = moduleById( id );
		if ( module ) {
			module.title = title;
		}
		api( 'POST', '/modules/' + id, { title: title } ).catch( notifyError );
	}

	function addLesson( moduleId ) {
		api( 'POST', '/modules/' + moduleId + '/lessons', { title: i18n.newLessonTitle } ).then( function ( lesson ) {
			var module = moduleById( moduleId );
			if ( module ) {
				module.lessons = module.lessons || [];
				module.lessons.push( lesson );
				state.selectedLessonId = lesson.id;
				render();
			}
		} ).catch( notifyError );
	}

	function deleteLesson( id ) {
		if ( ! window.confirm( i18n.confirmLesson ) ) {
			return;
		}
		api( 'DELETE', '/lessons/' + id ).then( function () {
			state.modules.forEach( function ( m ) {
				m.lessons = ( m.lessons || [] ).filter( function ( l ) { return l.id !== id; } );
			} );
			if ( state.selectedLessonId === id ) {
				state.selectedLessonId = null;
			}
			render();
		} ).catch( notifyError );
	}

	function saveLesson() {
		var lesson = findLesson( state.selectedLessonId );
		if ( ! lesson ) {
			return;
		}
		var durationRaw = val( 'gg-lesson-duration' );
		var payload = {
			title: val( 'gg-lesson-title' ),
			// v2 blocks, in on-page order. The server derives content_type from
			// them (first media block, else text) — it is no longer sent.
			content: collectContent(),
			is_preview: document.getElementById( 'gg-lesson-preview' ).checked,
			// '' clears the estimate (no "~N min" badge in the player nav).
			estimated_duration_min: durationRaw
		};

		var status = document.getElementById( 'gg-lesson-status' );
		if ( status ) {
			status.textContent = i18n.saving;
		}

		api( 'POST', '/lessons/' + lesson.id, payload ).then( function ( saved ) {
			// Reflect saved values back into local state so navigating away keeps them.
			lesson.title = payload.title;
			lesson.content = payload.content;
			if ( saved && saved.content_type ) {
				lesson.content_type = saved.content_type;
			}
			lesson.is_preview = payload.is_preview ? 1 : 0;
			lesson.estimated_duration_min = '' === durationRaw ? null : parseInt( durationRaw, 10 );
			var titleBtn = mount.querySelector( '.gg-courses-builder__lesson.is-current .gg-courses-builder__lesson-title' );
			if ( titleBtn ) {
				titleBtn.textContent = payload.title || i18n.untitled;
			}
			if ( status ) {
				status.textContent = i18n.saved;
			}
		} ).catch( function () {
			if ( status ) {
				status.textContent = i18n.error;
			}
		} );
	}

	// ── Block actions ────────────────────────────────────────────────────

	// Every structural block change first syncs the editor DOM into state so a
	// re-render keeps in-flight edits to the other fields (the quiz cards' and
	// old materials repeater's pattern).
	function syncLessonContentFromDom() {
		var lesson = findLesson( state.selectedLessonId );
		if ( lesson ) {
			lesson.content = collectContent();
		}
		return lesson;
	}

	function defaultBlockData( type ) {
		if ( type === 'text' ) {
			// New text blocks default to the author's "Authoring format".
			return cfg.authoringFormat === 'md' ? { format: 'md', source: '' } : { format: 'html', html: '' };
		}
		if ( type === 'file' ) {
			return { url: '', label: '' };
		}
		if ( type === 'gallery' ) {
			return { images: [] };
		}
		if ( type === 'materials' ) {
			return { items: [] };
		}
		if ( type === 'form' ) {
			return { form_uuid: '', completes_lesson: false };
		}
		if ( type === 'spacer' ) {
			return { size: 'md' };
		}
		if ( type === 'divider' ) {
			return { style: 'line' };
		}
		if ( type === 'interactive' ) {
			return IA ? IA.defaultData() : {};
		}
		if ( type === 'video' || type === 'audio' ) {
			// New media is UNGATED. The watch gate is per-block opt-in (D6): a
			// studio owner who never ticked the box must not find their members
			// unable to complete a lesson. (1.18.0 defaulted this to 90, which
			// silently gated every video anyone added — including YouTube embeds
			// that can never report coverage.) The author turns it on per block.
			return { url: '' };
		}
		return { url: '' };
	}

	function addBlock() {
		var lesson = syncLessonContentFromDom();
		if ( ! lesson ) {
			return;
		}
		// The server cap (LessonContentSanitizer::BLOCKS_MAX), localized.
		if ( lesson.content.blocks.length >= ( cfg.blocksMax || 150 ) ) {
			window.alert( i18n.blocksMax );
			return;
		}
		var typeEl = document.getElementById( 'gg-add-block-type' );
		var type = typeEl ? typeEl.value : 'text';
		lesson.content.blocks.push( { id: newBlockId(), type: type, data: defaultBlockData( type ) } );
		render( [ 'editor' ] );
	}

	function removeBlock( blockId ) {
		if ( ! window.confirm( i18n.confirmBlock ) ) {
			return;
		}
		var lesson = syncLessonContentFromDom();
		if ( ! lesson ) {
			return;
		}
		lesson.content.blocks = lesson.content.blocks.filter( function ( b ) { return b.id !== blockId; } );
		render( [ 'editor' ] );
	}

	function moveBlock( blockId, delta ) {
		var lesson = syncLessonContentFromDom();
		if ( ! lesson ) {
			return;
		}
		var blocks = lesson.content.blocks;
		var i = blocks.findIndex( function ( b ) { return b.id === blockId; } );
		var j = i + delta;
		if ( i < 0 || j < 0 || j >= blocks.length ) {
			return;
		}
		var tmp = blocks[ i ];
		blocks[ i ] = blocks[ j ];
		blocks[ j ] = tmp;
		render( [ 'editor' ] );
	}

	// A text block's HTML ↔ Markdown toggle: the textarea's current text is
	// reinterpreted in the new format (collectContent reads the select's new
	// value), and the card re-renders so the Markdown help note tracks it.
	function changeBlockFormat() {
		if ( syncLessonContentFromDom() ) {
			render( [ 'editor' ] );
		}
	}

	function addBlockMaterial( blockId ) {
		var lesson = syncLessonContentFromDom();
		var block = lesson ? findBlock( blockId ) : null;
		if ( ! block ) {
			return;
		}
		block.data.items = block.data.items || [];
		block.data.items.push( { label: '', url: '' } );
		render( [ 'editor' ] );
	}

	function removeBlockMaterial( blockId, index ) {
		var lesson = syncLessonContentFromDom();
		var block = lesson ? findBlock( blockId ) : null;
		if ( ! block || ! block.data.items ) {
			return;
		}
		if ( index >= 0 && index < block.data.items.length ) {
			block.data.items.splice( index, 1 );
		}
		render( [ 'editor' ] );
	}

	// The per-author "Authoring format" preference — persisted as user meta so
	// it follows the author across courses and sessions.
	function changeAuthoringFormat( value ) {
		cfg.authoringFormat = value === 'md' ? 'md' : 'html';
		api( 'POST', '/preferences/authoring-format', { format: cfg.authoringFormat } ).catch( notifyError );
	}

	function reorder() {
		var payload = { modules: [], lessons: {} };
		state.modules.forEach( function ( m ) {
			payload.modules.push( m.id );
			payload.lessons[ m.id ] = ( m.lessons || [] ).map( function ( l ) { return l.id; } );
		} );
		api( 'POST', '/courses/' + cfg.courseId + '/reorder', payload ).catch( notifyError );
	}

	function moveModule( id, delta ) {
		var i = state.modules.findIndex( function ( m ) { return m.id === id; } );
		var j = i + delta;
		if ( i < 0 || j < 0 || j >= state.modules.length ) {
			return;
		}
		var tmp = state.modules[ i ];
		state.modules[ i ] = state.modules[ j ];
		state.modules[ j ] = tmp;
		render( [ 'outline' ] );
		reorder();
	}

	function moveLesson( moduleId, lessonId, delta ) {
		var module = moduleById( moduleId );
		if ( ! module ) {
			return;
		}
		var lessons = module.lessons || [];
		var i = lessons.findIndex( function ( l ) { return l.id === lessonId; } );
		var j = i + delta;
		if ( i < 0 || j < 0 || j >= lessons.length ) {
			return;
		}
		var tmp = lessons[ i ];
		lessons[ i ] = lessons[ j ];
		lessons[ j ] = tmp;
		render( [ 'outline' ] );
		reorder();
	}

	function changeModulePrereq( moduleId, value ) {
		var module = moduleById( moduleId );
		var prereqId = parseInt( value, 10 ) || 0;
		if ( module ) {
			module.prerequisite_module_id = prereqId || null;
		}
		// 0 reaches the server as a clear (resolve_module_prereq → null).
		api( 'POST', '/modules/' + moduleId, { prerequisite_module_id: prereqId } ).catch( notifyError );
	}


	function notifyError() {
		window.alert( i18n.error );
	}

	function selectLesson( lessonId ) {
		state.selectedLessonId = lessonId;
		render( [ 'outline', 'editor' ] );
	}


	// ── Drag and drop reordering ────────────────────────────────────────
	//
	// Native HTML5 drag events — no jQuery UI, keeping the builder the
	// dependency-free vanilla JS it already is. Three independent lanes
	// (module / lesson / block) keyed off `data-drag-kind`, so a block can
	// never be dropped into the outline or a module into a lesson list.
	//
	// The ↑/↓ buttons stay: dragging is a pointer gesture, and removing them
	// would leave keyboard-only authors with no way to reorder at all.

	var dragState = null;

	function clearDropMarkers() {
		Array.prototype.slice.call( mount.querySelectorAll( '.is-drop-before, .is-drop-after' ) ).forEach( function ( node ) {
			node.classList.remove( 'is-drop-before', 'is-drop-after' );
		} );
	}

	function clearDrag() {
		Array.prototype.slice.call( mount.querySelectorAll( '.is-dragging' ) ).forEach( function ( node ) {
			node.classList.remove( 'is-dragging' );
			node.draggable = false;
		} );
		clearDropMarkers();
		dragState = null;
	}

	// The element a drop would land on: a sibling card of the same kind, or —
	// for lessons only — a module's lesson list, so an empty module is a valid
	// target. Returns null when the pointer is over the dragged card itself.
	function dropTarget( node ) {
		if ( ! dragState || ! node || ! node.closest ) {
			return null;
		}

		var card = node.closest( '[data-drag-kind="' + dragState.kind + '"][data-drag-id]' );
		if ( card && card.getAttribute( 'data-drag-id' ) !== dragState.id ) {
			return card;
		}

		if ( 'lesson' === dragState.kind && ! card ) {
			return node.closest( '.gg-courses-builder__lessons' );
		}

		return null;
	}

	// Past the vertical midpoint means "insert after".
	function isAfter( node, event ) {
		var rect = node.getBoundingClientRect();
		return ( event.clientY - rect.top ) > ( rect.height / 2 );
	}

	function dropModule( target, after ) {
		var from = state.modules.findIndex( function ( m ) { return String( m.id ) === dragState.id; } );
		var to = state.modules.findIndex( function ( m ) { return String( m.id ) === target.getAttribute( 'data-drag-id' ); } );
		if ( from < 0 || to < 0 ) {
			return;
		}
		moveInArray( state.modules, from, after ? to + 1 : to );
		render( [ 'outline' ] );
		reorder();
	}

	// Lessons may cross modules — the one reorder the ↑/↓ buttons cannot do.
	function dropLesson( target, after ) {
		var fromModule = moduleById( parseInt( dragState.moduleId, 10 ) );
		if ( ! fromModule ) {
			return;
		}
		var fromLessons = fromModule.lessons || [];
		var from = fromLessons.findIndex( function ( l ) { return String( l.id ) === dragState.id; } );
		if ( from < 0 ) {
			return;
		}

		var isList = target.classList.contains( 'gg-courses-builder__lessons' );
		var toModule = moduleById( parseInt( target.getAttribute( 'data-module-id' ), 10 ) );
		if ( ! toModule ) {
			return;
		}
		toModule.lessons = toModule.lessons || [];

		var to;
		if ( isList ) {
			to = toModule.lessons.length;
		} else {
			var at = toModule.lessons.findIndex( function ( l ) { return String( l.id ) === target.getAttribute( 'data-drag-id' ); } );
			if ( at < 0 ) {
				return;
			}
			to = after ? at + 1 : at;
		}

		if ( toModule === fromModule ) {
			moveInArray( fromLessons, from, to );
		} else {
			toModule.lessons.splice( to, 0, fromLessons.splice( from, 1 )[ 0 ] );
		}

		render( [ 'outline' ] );
		reorder();
	}

	function dropBlock( target, after ) {
		// Reads the live editors before render() tears them down.
		var lesson = syncLessonContentFromDom();
		if ( ! lesson ) {
			return;
		}
		var blocks = lesson.content.blocks;
		var from = blocks.findIndex( function ( b ) { return b.id === dragState.id; } );
		var to = blocks.findIndex( function ( b ) { return b.id === target.getAttribute( 'data-drag-id' ); } );
		if ( from < 0 || to < 0 ) {
			return;
		}
		moveInArray( blocks, from, after ? to + 1 : to );
		render( [ 'editor' ] );
	}

	mount.addEventListener( 'mousedown', function ( event ) {
		var handle = event.target.closest ? event.target.closest( '[data-drag-handle]' ) : null;
		if ( ! handle ) {
			return;
		}
		var card = handle.closest( '[data-drag-id]' );
		if ( card ) {
			card.draggable = true;
		}
	} );

	// A press on the handle that never became a drag must disarm, or the card
	// stays draggable and later steals ordinary text selection inside it.
	document.addEventListener( 'mouseup', function () {
		if ( dragState ) {
			return;
		}
		Array.prototype.slice.call( mount.querySelectorAll( '[data-drag-id][draggable="true"]' ) ).forEach( function ( node ) {
			node.draggable = false;
		} );
	} );

	mount.addEventListener( 'dragstart', function ( event ) {
		var card = event.target.closest ? event.target.closest( '[data-drag-id]' ) : null;
		if ( ! card || ! card.draggable ) {
			return;
		}
		dragState = {
			kind: card.getAttribute( 'data-drag-kind' ),
			id: card.getAttribute( 'data-drag-id' ),
			moduleId: card.getAttribute( 'data-module-id' )
		};
		card.classList.add( 'is-dragging' );
		if ( event.dataTransfer ) {
			event.dataTransfer.effectAllowed = 'move';
			// Firefox will not start a drag unless some data is set.
			event.dataTransfer.setData( 'text/plain', dragState.id );
		}
	} );

	mount.addEventListener( 'dragover', function ( event ) {
		var target = dropTarget( event.target );
		if ( ! target ) {
			return;
		}
		event.preventDefault();
		if ( event.dataTransfer ) {
			event.dataTransfer.dropEffect = 'move';
		}
		clearDropMarkers();
		if ( target.classList.contains( 'gg-courses-builder__lessons' ) ) {
			target.classList.add( 'is-drop-after' );
		} else {
			target.classList.add( isAfter( target, event ) ? 'is-drop-after' : 'is-drop-before' );
		}
	} );

	mount.addEventListener( 'drop', function ( event ) {
		var target = dropTarget( event.target );
		if ( ! target ) {
			clearDrag();
			return;
		}
		event.preventDefault();

		var after = target.classList.contains( 'gg-courses-builder__lessons' ) ? true : isAfter( target, event );
		var kind = dragState.kind;

		// clearDrag() nulls dragState, so resolve everything the handlers need
		// first — render() below rebuilds the nodes these classes sit on anyway.
		if ( 'module' === kind ) {
			dropModule( target, after );
		} else if ( 'lesson' === kind ) {
			dropLesson( target, after );
		} else if ( 'block' === kind ) {
			dropBlock( target, after );
		}

		clearDrag();
	} );

	mount.addEventListener( 'dragend', clearDrag );

	// ── Event delegation ────────────────────────────────────────────────

	mount.addEventListener( 'click', function ( event ) {
		var target = event.target.closest( '[data-action]' );
		if ( ! target ) {
			return;
		}
		var action = target.getAttribute( 'data-action' );
		if ( IA && 0 === action.indexOf( 'ia-' ) ) {
			IA.action( action, target );
			return;
		}
		var moduleId = parseInt( target.getAttribute( 'data-module-id' ), 10 );
		var lessonId = parseInt( target.getAttribute( 'data-lesson-id' ), 10 );

		switch ( action ) {
			case 'add-module': addModule(); break;
			case 'delete-module': deleteModule( moduleId ); break;
			case 'add-lesson': addLesson( moduleId ); break;
			case 'select-lesson': selectLesson( lessonId ); break;
			case 'delete-lesson': deleteLesson( lessonId ); break;
			case 'save-lesson': saveLesson(); break;
			case 'move-module-up': moveModule( moduleId, -1 ); break;
			case 'move-module-down': moveModule( moduleId, 1 ); break;
			case 'move-lesson-up': moveLesson( moduleId, lessonId, -1 ); break;
			case 'move-lesson-down': moveLesson( moduleId, lessonId, 1 ); break;
			case 'add-course-member': addCourseMember( parseInt( target.getAttribute( 'data-user-id' ), 10 ) ); break;
			case 'remove-course-member': removeCourseMember( parseInt( target.getAttribute( 'data-enrollment-id' ), 10 ) ); break;
			case 'restore-course-member': restoreCourseMember( parseInt( target.getAttribute( 'data-enrollment-id' ), 10 ) ); break;
			case 'members-view': showMembersView( target.getAttribute( 'data-view' ) ); break;
			case 'add-block': addBlock(); break;
			case 'remove-block': removeBlock( target.getAttribute( 'data-block-id' ) ); break;
			case 'move-block-up': moveBlock( target.getAttribute( 'data-block-id' ), -1 ); break;
			case 'move-block-down': moveBlock( target.getAttribute( 'data-block-id' ), 1 ); break;
			case 'pick-media': pickMedia( target ); break;
			case 'capture-poster': capturePoster( target.closest( '.gg-courses-builder__block' ) ); break;
			case 'fill-posters': fillMissingPosters( target ); break;
			case 'add-resource-section': addResourceSection(); break;
			case 'remove-resource-section': removeResourceSection( target.getAttribute( 'data-section-id' ) ); break;
			case 'move-resource-section-up': moveResourceSection( target.getAttribute( 'data-section-id' ), -1 ); break;
			case 'move-resource-section-down': moveResourceSection( target.getAttribute( 'data-section-id' ), 1 ); break;
			case 'add-resource-item': addResourceItem( target.getAttribute( 'data-section-id' ) ); break;
			case 'remove-resource-item': removeResourceItem( target.getAttribute( 'data-section-id' ), parseInt( target.getAttribute( 'data-item-index' ), 10 ) ); break;
			case 'save-resources': saveResources(); break;
			case 'add-block-material': addBlockMaterial( target.getAttribute( 'data-block-id' ) ); break;
			case 'remove-block-material': removeBlockMaterial( target.getAttribute( 'data-block-id' ), parseInt( target.getAttribute( 'data-material-index' ), 10 ) ); break;
		}
	} );

	// A text block's format toggle re-renders its card; the "Authoring format"
	// preference and the module "unlocks after" select write through immediately.
	mount.addEventListener( 'change', function ( event ) {
		if ( ! event.target.getAttribute ) {
			return;
		}
		var changeAction = event.target.getAttribute( 'data-action' );
		if ( 'ia-widget' === changeAction ) {
			// A different widget means a different settings form.
			changeBlockFormat();
		} else if ( 'block-format' === changeAction ) {
			changeBlockFormat();
		} else if ( 'authoring-format' === changeAction ) {
			changeAuthoringFormat( event.target.value );
		} else if ( 'change-module-prereq' === changeAction ) {
			changeModulePrereq( parseInt( event.target.getAttribute( 'data-module-id' ), 10 ), event.target.value );
		}
	} );

	// A media block's URL decides whether its watch gate is available at all.
	mount.addEventListener( 'input', function ( event ) {
		var target = event.target;
		if ( target && target.classList && target.classList.contains( 'gg-courses-builder__block-url' ) ) {
			refreshWatchGate( target.closest( '.gg-courses-builder__block' ) );
		}
		if ( target && target.getAttribute && 'member-search' === target.getAttribute( 'data-action' ) ) {
			searchPeople( target.value );
		}
	} );

	// Inline rename/write-through on blur (no full re-render — preserves focus).
	mount.addEventListener( 'blur', function ( event ) {
		if ( ! event.target.getAttribute ) {
			return;
		}
		var blurAction = event.target.getAttribute( 'data-action' );
		if ( 'rename-module' === blurAction ) {
			renameModule( parseInt( event.target.getAttribute( 'data-module-id' ), 10 ), event.target.value );
		}
	}, true );

	// `toggle` does not bubble, so it is caught on the way down (capture) —
	// still one delegated listener on `mount`, which regions never replace.
	mount.addEventListener( 'toggle', function ( event ) {
		var node = event.target;
		if ( node && node.matches && node.matches( 'details.gg-courses-builder__panel[data-panel]' ) ) {
			rememberPanel( node.getAttribute( 'data-panel' ), node.open );
		}
	}, true );

	// ── Boot ─────────────────────────────────────────────────────────────

	// Members-only: one request, one region. None of the authoring routes
	// below are called — the viewer could not open them.
	if ( cfg.membersOnly ) {
		paintAll();
		loadMembers().then( function () {
			if ( null === state.members ) {
				mount.innerHTML = '<p class="gg-courses-builder__empty">' + ( i18n.error || 'Error' ) + '</p>';
			}
		} );
		return;
	}

	var requests = [ api( 'GET', '/courses/' + cfg.courseId + '/builder' ) ];

	Promise.all( requests ).then( function ( results ) {
		state.modules = ( results[ 0 ].modules || [] ).map( function ( m ) {
			m.lessons = m.lessons || [];
			return m;
		} );
		state.resources = results[ 0 ].resources || null;
		render( [ 'editor' ] );
		return loadMembers();
	} ).catch( function () {
		mount.innerHTML = '<p class="gg-courses-builder__empty">' + ( i18n.error || 'Error' ) + '</p>';
	} );
} )();
