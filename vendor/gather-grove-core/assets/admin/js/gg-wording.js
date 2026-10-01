/**
 * Gather Grove — Wording screen live preview (core 0.63.0).
 *
 * As the studio types, the plural field's placeholder follows the singular
 * ("Session" → "Sessions") — the nudge that stops a new singular sitting
 * beside an old plural — the mid-sentence placeholders follow both, and the
 * "Reads as" line shows the heading form and "a/an + mid-sentence" form.
 * The rules mirror Vocabulary::pluralize(), ::title_form(), ::sentence_form()
 * and ::guess_article() in PHP; the server remains the source of truth —
 * this only previews.
 *
 * No dependencies, no build step. Text is written with textContent, never
 * innerHTML.
 */
( function () {
	'use strict';

	function pluralize( word ) {
		var s = String( word || '' ).trim();
		if ( '' === s ) {
			return '';
		}
		if ( /[^aeiou]y$/i.test( s ) ) {
			return s.slice( 0, -1 ) + 'ies';
		}
		if ( /(s|x|z|sh|ch)$/i.test( s ) ) {
			return s + 'es';
		}
		return s + 's';
	}

	function titleForm( word ) {
		var s = String( word || '' ).trim();
		if ( '' === s || s.toLowerCase() !== s ) {
			return s;
		}
		return s.replace( /(^|[\s\-\/])(\S)/g, function ( m, sep, ch ) {
			return sep + ch.toUpperCase();
		} );
	}

	function sentenceForm( word, keepCase ) {
		var s = String( word || '' ).trim();
		if ( '' === s || keepCase ) {
			return s;
		}
		return s.replace( /[^\s\-\/]+/g, function ( w ) {
			var letters = w.replace( /[^A-Za-zÀ-ɏ]/g, '' );
			return letters.length > 1 && w.toUpperCase() === w ? w : w.toLowerCase();
		} );
	}

	function guessArticle( word ) {
		var letters = String( word || '' ).replace( /[^A-Za-z\u00C0-\u024F]/g, '' ).toLowerCase();
		return /^[aeiou\u00E0-\u00E6\u00E8-\u00EF\u00F2-\u00F6\u00F8-\u00FC]/.test( letters ) ? 'an' : 'a';
	}

	function sameWord( a, b ) {
		return String( a || '' ).trim().toLowerCase() === String( b || '' ).trim().toLowerCase();
	}

	function wire( row ) {
		var singular = row.querySelector( '[data-gg-wording-singular]' );
		var plural = row.querySelector( '[data-gg-wording-plural]' );
		var keep = row.querySelector( '[data-gg-wording-keep]' );
		var sentenceOne = row.querySelector( '[data-gg-wording-sentence-singular]' );
		var sentenceMany = row.querySelector( '[data-gg-wording-sentence-plural]' );
		var article = row.querySelector( '[data-gg-wording-article]' );
		var title = row.querySelector( '[data-gg-wording-title]' );
		var sentence = row.querySelector( '[data-gg-wording-sentence]' );
		var articlePreview = row.querySelector( '[data-gg-wording-article-preview]' );

		if ( ! singular || ! plural ) {
			return;
		}

		var inheritedPlural = plural.getAttribute( 'data-gg-wording-plural-default' ) || plural.placeholder;
		var initialKeep = !! ( keep && keep.checked );
		var initialOnePh = sentenceOne ? sentenceOne.placeholder : '';
		var initialManyPh = sentenceMany ? sentenceMany.placeholder : '';
		var registeredArticle = article ? article.getAttribute( 'data-gg-wording-article-registered' ) || '' : '';
		var autoOption = article ? article.querySelector( 'option[value=""]' ) : null;
		var autoLabel = autoOption ? autoOption.textContent : '';

		function update() {
			var typedOne = '' !== singular.value.trim();
			var typedMany = '' !== plural.value.trim();
			var keepCase = !! ( keep && keep.checked );
			var untouched = ! typedOne && ! typedMany && keepCase === initialKeep;

			plural.placeholder = typedOne ? pluralize( titleForm( singular.value ) ) : inheritedPlural;

			var one = titleForm( singular.value ) || titleForm( singular.placeholder );
			var many = titleForm( plural.value ) || plural.placeholder;

			var onePh = untouched ? initialOnePh : sentenceForm( one, keepCase );
			var manyPh = untouched ? initialManyPh : sentenceForm( many, keepCase );
			var explicitOne = sentenceOne ? sentenceOne.value.trim() : '';

			if ( explicitOne && sameWord( explicitOne, one ) && ! typedMany ) {
				manyPh = pluralize( explicitOne );
			}
			if ( sentenceOne ) {
				sentenceOne.placeholder = onePh;
			}
			if ( sentenceMany ) {
				sentenceMany.placeholder = manyPh;
			}

			var shownOne = explicitOne && sameWord( explicitOne, one ) ? explicitOne : onePh;
			var chosen = article ? article.value : '';
			var auto = registeredArticle && ! typedOne ? registeredArticle : guessArticle( shownOne );

			if ( autoOption ) {
				autoOption.textContent = autoLabel.replace( /\((a|an)\)/, '(' + auto + ')' );
			}
			if ( title ) {
				title.textContent = many;
			}
			if ( sentence ) {
				sentence.textContent = shownOne;
			}
			if ( articlePreview ) {
				articlePreview.textContent = chosen || auto;
			}
		}

		[ singular, plural, sentenceOne, sentenceMany ].forEach( function ( input ) {
			if ( input ) {
				input.addEventListener( 'input', update );
			}
		} );
		[ keep, article ].forEach( function ( control ) {
			if ( control ) {
				control.addEventListener( 'change', update );
			}
		} );
	}

	function boot() {
		var rows = document.querySelectorAll( '[data-gg-wording-term]' );
		for ( var i = 0; i < rows.length; i++ ) {
			wire( rows[ i ] );
		}
	}

	window.ggWording = {
		pluralize: pluralize,
		titleForm: titleForm,
		sentenceForm: sentenceForm,
		guessArticle: guessArticle,
	};

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
