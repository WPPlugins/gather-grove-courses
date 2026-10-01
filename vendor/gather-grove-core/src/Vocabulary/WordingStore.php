<?php
/**
 * The Wording screen's save rules — sanitize, normalize, reset.
 *
 * @package GatherGrove\Core\Vocabulary
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Vocabulary;

defined( 'ABSPATH' ) || exit;

/**
 * Turns one Wording-screen POST into the two stored option arrays, in exactly
 * the shape {@see Vocabulary} reads:
 *
 * - `gg_vocabulary_terms`: `{key}_singular`, `{key}_plural`, `{key}_pack`, `{key}_keep_case`
 * - `gg_vocabulary_sentences`: `{id}`
 *
 * Pure: it takes the current stored arrays and returns the new ones, so the
 * rules are testable without a request. {@see WordingPage::handle_save()} does
 * the nonce, capability and write.
 *
 * Rules, each one deliberate:
 *   - Only REGISTERED keys are written. Anything else in the POST is ignored,
 *     so the form cannot be used to plant arbitrary option keys.
 *   - Stored keys for terms/sentences NOT registered right now are KEPT. A
 *     studio that deactivates Communities for a week gets its "Circle" back
 *     when it returns.
 *   - A blank field, or one equal to what it would fall back to anyway, is
 *     UNSET rather than stored — so the term keeps following its default (or
 *     Booking's Custom Labels, via the resolver) instead of freezing a copy.
 *   - A pack must name a registered pack; the default pack is unset.
 *   - "Keep my capitals" is stored only when it differs from the
 *     registrant's default.
 *   - A reset (`term:{key}` / `sentence:{id}`) clears every stored key for
 *     that one field and wins over whatever was typed in it.
 */
final class WordingStore {

	/** Max characters kept for a singular/plural term. */
	public const TERM_MAX_LENGTH = 60;

	private function __construct() {
	}

	/**
	 * Apply one POST to the stored arrays.
	 *
	 * @param array<string, mixed> $input            `$_POST['gg_wording']`, unslashed:
	 *                                               `terms[{key}][singular|plural|pack|keep_case|singular_sentence|plural_sentence|article]`,
	 *                                               `sentences[{id}]`.
	 * @param array<string, mixed> $stored_terms     Current `gg_vocabulary_terms`.
	 * @param array<string, mixed> $stored_sentences Current `gg_vocabulary_sentences`.
	 * @param string               $reset            `term:{key}`, `sentence:{id}`, or ''.
	 * @return array{terms: array<string, mixed>, sentences: array<string, mixed>, rejected: list<string>}
	 *         `rejected` lists term keys whose mid-sentence form was not
	 *         saved because it is not the same word as the title form.
	 */
	public static function apply( array $input, array $stored_terms, array $stored_sentences, string $reset = '' ): array {
		[ $reset_kind, $reset_id ] = self::parse_reset( $reset );
		$rejected                  = array();

		$term_input = is_array( $input['terms'] ?? null ) ? $input['terms'] : array();
		foreach ( Vocabulary::registered() as $key => $def ) {
			if ( 'term' === $reset_kind && $reset_id === $key ) {
				foreach ( Vocabulary::STORED_SUFFIXES as $suffix ) {
					unset( $stored_terms[ $key . $suffix ] );
				}
				continue;
			}

			$row = $term_input[ $key ] ?? null;
			if ( ! is_array( $row ) ) {
				// Not on the submitted form (e.g. registered after render): leave as is.
				continue;
			}

			$stored_terms = self::apply_term( $key, $def, $row, $stored_terms, $rejected );
		}

		$sentence_input = is_array( $input['sentences'] ?? null ) ? $input['sentences'] : array();
		foreach ( Vocabulary::sentences() as $id => $def ) {
			if ( 'sentence' === $reset_kind && $reset_id === $id ) {
				unset( $stored_sentences[ $id ] );
				continue;
			}

			if ( ! array_key_exists( $id, $sentence_input ) || ! is_scalar( $sentence_input[ $id ] ) ) {
				continue;
			}

			$value = self::clean_sentence( (string) $sentence_input[ $id ], $def['multiline'], $def['max_length'] );

			if ( '' === $value || self::normalize_newlines( $def['default'] ) === $value ) {
				unset( $stored_sentences[ $id ] );
			} else {
				$stored_sentences[ $id ] = $value;
			}
		}

		return array(
			'terms'     => $stored_terms,
			'sentences' => $stored_sentences,
			'rejected'  => array_values( array_unique( $rejected ) ),
		);
	}

	/**
	 * Sanitize a single-line term value: plain text, one line, capped.
	 *
	 * @param string $value Raw input.
	 */
	public static function clean_term( string $value ): string {
		return self::cap( sanitize_text_field( $value ), self::TERM_MAX_LENGTH );
	}

	/**
	 * Sanitize a sentence: plain text (tags stripped), newlines kept only
	 * for a multi-line field, capped.
	 *
	 * @param string $value     Raw input.
	 * @param bool   $multiline Keep line breaks.
	 * @param int    $max       Max characters.
	 */
	public static function clean_sentence( string $value, bool $multiline, int $max ): string {
		$clean = $multiline
			? self::normalize_newlines( sanitize_textarea_field( $value ) )
			: sanitize_text_field( $value );

		return trim( self::cap( $clean, $max ) );
	}

	/**
	 * Splits `term:class` / `sentence:booking_tip` into kind + id.
	 *
	 * @param string $reset Raw reset value.
	 * @return array{0: string, 1: string}
	 */
	public static function parse_reset( string $reset ): array {
		$parts = explode( ':', $reset, 2 );
		if ( 2 !== count( $parts ) || ! in_array( $parts[0], array( 'term', 'sentence' ), true ) ) {
			return array( '', '' );
		}

		return array( $parts[0], sanitize_key( $parts[1] ) );
	}

	/**
	 * One term row.
	 *
	 * @param string               $key    Term key.
	 * @param array<string, mixed> $def      Registered definition.
	 * @param array<string, mixed> $row      Submitted fields for this term.
	 * @param array<string, mixed> $stored   Current stored terms.
	 * @param list<string>         $rejected Collects keys whose mid-sentence form was refused.
	 * @return array<string, mixed>
	 */
	private static function apply_term( string $key, array $def, array $row, array $stored, array &$rejected ): array {
		// Singular first: the plural's fallback derives from the stored singular.
		$singular = self::clean_term( is_scalar( $row['singular'] ?? null ) ? (string) $row['singular'] : '' );
		unset( $stored[ $key . '_singular' ] );
		$singular_fallback = self::fallback_given( $key, 'singular', $stored );
		if ( '' !== $singular && Vocabulary::title_form( $singular ) !== $singular_fallback ) {
			$stored[ $key . '_singular' ] = $singular;
		}

		$plural = self::clean_term( is_scalar( $row['plural'] ?? null ) ? (string) $row['plural'] : '' );
		unset( $stored[ $key . '_plural' ] );
		$plural_fallback = self::fallback_given( $key, 'plural', $stored );
		if ( '' !== $plural && Vocabulary::title_form( $plural ) !== $plural_fallback ) {
			$stored[ $key . '_plural' ] = $plural;
		}

		$packs = (array) ( $def['packs'] ?? array() );
		if ( array() !== $packs ) {
			$pack = sanitize_key( is_scalar( $row['pack'] ?? null ) ? (string) $row['pack'] : '' );
			if ( isset( $packs[ $pack ] ) && $pack !== $def['default_pack'] ) {
				$stored[ $key . '_pack' ] = $pack;
			} else {
				unset( $stored[ $key . '_pack' ] );
			}
		}

		$keep = ! empty( $row['keep_case'] );
		if ( $keep === (bool) $def['keep_case'] ) {
			unset( $stored[ $key . '_keep_case' ] );
		} else {
			$stored[ $key . '_keep_case' ] = $keep ? '1' : '0';
		}

		foreach ( array( 'singular', 'plural' ) as $form ) {
			$field = $key . '_' . $form . '_sentence';
			$value = self::clean_term( is_scalar( $row[ $form . '_sentence' ] ?? null ) ? (string) $row[ $form . '_sentence' ] : '' );
			unset( $stored[ $field ] );
			if ( '' === $value ) {
				continue;
			}

			$title = self::candidate_title( $key, $form, $stored );
			if ( ! Vocabulary::same_word( $value, $title ) ) {
				// Only a re-casing of the title form is meaningful here (see
				// Vocabulary::sentence_fallback()); a different word would
				// print one thing in headings and another mid-sentence.
				$rejected[] = $key;
				continue;
			}

			$registered = (string) ( $def['sentence'][ $form ] ?? '' );
			$auto       = $keep
				? $title
				: ( '' !== $registered && Vocabulary::same_word( $registered, $title ) ? $registered : Vocabulary::sentence_form( $title ) );
			if ( $value !== $auto ) {
				$stored[ $field ] = $value;
			}
		}

		$article = is_scalar( $row['article'] ?? null ) ? (string) $row['article'] : '';
		if ( in_array( $article, Vocabulary::ARTICLES, true ) ) {
			$stored[ $key . '_article' ] = $article;
		} else {
			unset( $stored[ $key . '_article' ] );
		}

		return $stored;
	}

	/**
	 * The title form a term will read as once the candidate array is saved.
	 *
	 * @param string               $key    Term key.
	 * @param string               $form   'singular' or 'plural'.
	 * @param array<string, mixed> $stored Candidate stored terms.
	 */
	private static function candidate_title( string $key, string $form, array $stored ): string {
		$value = trim( (string) ( $stored[ $key . '_' . $form ] ?? '' ) );

		return '' !== $value ? Vocabulary::title_form( $value ) : self::fallback_given( $key, $form, $stored );
	}

	/**
	 * What a form would fall back to given a candidate stored array. Mirrors
	 * {@see Vocabulary::fallback()} without reading the option, so the rule
	 * is evaluated against the values being saved rather than the old ones.
	 *
	 * @param string               $key    Term key.
	 * @param string               $form   'singular' or 'plural'.
	 * @param array<string, mixed> $stored Candidate stored terms.
	 */
	private static function fallback_given( string $key, string $form, array $stored ): string {
		if ( 'plural' === $form ) {
			$singular = trim( (string) ( $stored[ $key . '_singular' ] ?? '' ) );
			if ( '' !== $singular ) {
				return Vocabulary::pluralize( Vocabulary::title_form( $singular ) );
			}
		}

		return Vocabulary::inherited( $key, $form );
	}

	private static function normalize_newlines( string $value ): string {
		return str_replace( array( "\r\n", "\r" ), "\n", $value );
	}

	private static function cap( string $value, int $max ): string {
		if ( $max <= 0 ) {
			return $value;
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}
}
