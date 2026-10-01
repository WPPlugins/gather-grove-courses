<?php
/**
 * The shared vocabulary — every plugin's studio-facing nouns, one registry.
 *
 * @package GatherGrove\Core\Vocabulary
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Vocabulary;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Settings\SettingsManager;

/**
 * A studio that renames "Instructors" to "Facilitators" means it everywhere —
 * the booking portal, the community room badges, a future course certificate —
 * not just in the plugin that happens to own the setting. This registry is how
 * that works: each plugin REGISTERS the terms it owns (Booking:
 * class/instructor/service; Communities: room/member/campfire), and ANY plugin
 * may READ any registered term. Communities asks for `instructor` and gets
 * "Facilitator" whether or not it knows Booking exists.
 *
 * Resolution order per form (singular/plural):
 *   1. The core-owned stored value (`gg_vocabulary_terms` option — written by
 *      the Wording screen, {@see WordingPage}). A stored singular with no
 *      stored plural derives its plural from the stored singular, so renaming
 *      "Class" → "Session" never leaves a stray "Classes" behind.
 *   2. The registrant's RESOLVER callback — the bridge to wherever that
 *      plugin's existing setting lives. Booking's terms resolve through
 *      LabelHelper's global layer this way, so nothing moves out from under
 *      a studio that already customised labels there.
 *   3. The registered default.
 *   4. Title-cased key (unregistered terms degrade to readable text).
 * The `gather_grove/vocabulary/term` filter runs last — the site-level escape
 * hatch that per-site mu-plugins used to be.
 *
 * **Two cases, one stored word (0.63.0).** A studio types a word once; the
 * reader decides how it sits in the copy:
 *   - {@see singular()} / {@see plural()} — TITLE form, for headings, nav
 *     labels, buttons and badges ("Book a Session", "Circles"). A word typed
 *     all-lowercase is capitalised; a word with any capital is left exactly
 *     as typed.
 *   - {@see in_sentence()} — SENTENCE form, for a noun in running prose
 *     ("your first session", "3 circles this week"). Lowercased, except that
 *     acronyms (VIP) survive, a term marked "keep my capitals" (a proper
 *     noun: a facilitator's own name standing in for "studio") is returned
 *     verbatim, and an explicit mid-sentence form ("Zoom room") — typed by
 *     the studio or registered by the plugin — wins over both rules.
 *   - {@see with_article()} — "a session" / "an hour", with an 'a'/'an'
 *     override for words the first letter guesses wrong.
 * Never `mb_strtolower()` a term at the call site: that turns "Maya Lin" into
 * "maya lin", and only the registry knows the studio said it is a name.
 *
 * **Phrase packs.** Some terms are not nouns but VERB SYSTEMS: a campfire is
 * *lit*, hits *last call*, is *doused*, leaves a *keepsake*. Renaming only the
 * noun yields "Light a Study Hall", so such terms register PACKS — complete,
 * internally-consistent phrase sets — and a studio picks a pack rather than
 * typing free text. The registry stores and serves them (`phrase()` /
 * `active_pack()`); pack selection lives in the same stored option
 * (`{key}_pack`). The default pack is the registrant's own vocabulary and
 * survives unless deliberately changed.
 *
 * **Sentences (0.63.0).** Longer, free-text member-facing copy — an email tip
 * block, a waitlist explainer — that a studio should be able to rewrite
 * without code. A plugin registers them with {@see register_sentences()} (or
 * adds them through the `gather_grove/vocabulary/sentences` filter) and reads
 * them with {@see sentence()}. They render on the same Wording screen under
 * the registrant's group and are stored in `gg_vocabulary_sentences`.
 *
 * **Reach contract (carried over from Booking's LabelHelper — do not
 * rediscover it):** vocabulary applies to studio-facing UI copy, widget
 * output defaults, and email body copy. It deliberately does NOT apply to
 * Elementor widget CONTROL labels or dynamic-tag picker titles (Elementor
 * caches widget definitions; renames orphan saved layouts) nor to CPT
 * registration labels / list-table headers (dev-facing; renaming trips WP
 * internals). Registrants enforce their own reach; this registry only
 * answers questions.
 */
final class Vocabulary {

	/** SettingsManager prefix: terms live in `gg_vocabulary_terms`, sentences in `gg_vocabulary_sentences`. */
	public const SETTINGS_PREFIX = 'gg_vocabulary';

	/** The stored option the Wording screen writes term overrides to. */
	public const OPTION_TERMS = 'gg_vocabulary_terms';

	/** The stored option the Wording screen writes sentence overrides to. */
	public const OPTION_SENTENCES = 'gg_vocabulary_sentences';

	/** Filter: final say on a resolved term (Title form). */
	public const FILTER_TERM = 'gather_grove/vocabulary/term';

	/** Filter: final say on a resolved pack phrase. */
	public const FILTER_PHRASE = 'gather_grove/vocabulary/phrase';

	/** Filter: add or adjust registered sentence fields before they are read or rendered. */
	public const FILTER_SENTENCES = 'gather_grove/vocabulary/sentences';

	/** Filter: final say on a resolved sentence (before `{token}` substitution). */
	public const FILTER_SENTENCE = 'gather_grove/vocabulary/sentence';

	/** Filter: final say on a term's mid-sentence form. */
	public const FILTER_IN_SENTENCE = 'gather_grove/vocabulary/in_sentence';

	/** Filter: final say on a term's indefinite article. */
	public const FILTER_ARTICLE = 'gather_grove/vocabulary/article';

	/** The indefinite articles an override may name. English only, by design. */
	public const ARTICLES = array( 'a', 'an' );

	/**
	 * Every per-term key suffix the Wording screen may store in
	 * `gg_vocabulary_terms` (`{key}{suffix}`). A reset clears all of them.
	 */
	public const STORED_SUFFIXES = array( '_singular', '_plural', '_pack', '_keep_case', '_singular_sentence', '_plural_sentence', '_article' );

	/** Default max length of a single-line sentence field. */
	public const SENTENCE_MAX_LENGTH = 200;

	/** Default max length of a multi-line sentence field. */
	public const SENTENCE_MAX_LENGTH_MULTILINE = 2000;

	/**
	 * Registered terms, keyed by term key.
	 *
	 * @var array<string, array{
	 *   plugin: string,
	 *   singular: string,
	 *   plural: string,
	 *   resolver: ?callable,
	 *   packs: array<string, array{label:string, phrases:array<string,string>}>,
	 *   default_pack: string,
	 *   description: string|callable,
	 *   keep_case: bool,
	 *   sentence: array{singular:string, plural:string},
	 *   article: string
	 * }>
	 */
	private static array $terms = array();

	/**
	 * Registered sentence fields, keyed by sentence id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $sentences = array();

	private function __construct() {
	}

	/**
	 * Register a plugin's terms. Last registration of a key wins within one
	 * plugin; a key already registered by ANOTHER plugin is left alone (first
	 * owner keeps it — terms are owned nouns, not a commons).
	 *
	 * Optional keys (all backward-compatible additions):
	 *   - `description` — one line, "where this appears", shown under the term
	 *     on the Wording screen. A string or a callable returning one; pass a
	 *     callable when the text is translated, because terms register before
	 *     `init` and `__()` there emits a just-in-time textdomain notice.
	 *   - `keep_case` — the default for "keep my capitals": true for a term
	 *     whose value is a proper noun, so {@see in_sentence()} never
	 *     lowercases it. The studio can still flip it on the Wording screen.
	 *   - `sentence_singular` / `sentence_plural` — the exact mid-sentence
	 *     form when lowercasing would mangle it ("Zoom Room" → "Zoom room",
	 *     not "zoom room"). A re-casing only: it applies while it is the
	 *     same word as the title form ignoring case, so a studio rename
	 *     falls back to the rules rather than printing the old word.
	 *   - `article` — 'a' or 'an' when the first letter guesses wrong
	 *     ("an hour", "a university"). Same default-only rule.
	 *
	 * @param string                              $plugin Registrant slug (e.g. 'booking').
	 * @param array<string, array<string, mixed>> $terms  Term definitions keyed by term key:
	 *                                                    `singular`, `plural`, `resolver`, `packs`,
	 *                                                    `default_pack`, `description`, `keep_case`,
	 *                                                    `sentence_singular`, `sentence_plural`, `article`.
	 */
	public static function register( string $plugin, array $terms ): void {
		foreach ( $terms as $key => $def ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $def ) ) {
				continue;
			}
			if ( isset( self::$terms[ $key ] ) && self::$terms[ $key ]['plugin'] !== $plugin ) {
				continue;
			}

			$singular = trim( (string) ( $def['singular'] ?? '' ) );
			if ( '' === $singular ) {
				$singular = ucfirst( $key );
			}

			$packs = array();
			foreach ( (array) ( $def['packs'] ?? array() ) as $pack_key => $pack ) {
				$pack_key = sanitize_key( (string) $pack_key );
				if ( '' === $pack_key || ! is_array( $pack ) ) {
					continue;
				}
				$phrases = array();
				foreach ( (array) ( $pack['phrases'] ?? array() ) as $phrase_key => $phrase ) {
					$phrase_key = sanitize_key( (string) $phrase_key );
					if ( '' !== $phrase_key && is_string( $phrase ) ) {
						$phrases[ $phrase_key ] = $phrase;
					}
				}
				$packs[ $pack_key ] = array(
					'label'   => trim( (string) ( $pack['label'] ?? ucfirst( $pack_key ) ) ),
					'phrases' => $phrases,
				);
			}

			$default_pack = sanitize_key( (string) ( $def['default_pack'] ?? '' ) );
			if ( array() !== $packs && ! isset( $packs[ $default_pack ] ) ) {
				$default_pack = (string) array_key_first( $packs );
			}

			$description = $def['description'] ?? '';
			if ( ! is_string( $description ) && ! is_callable( $description ) ) {
				$description = '';
			}

			self::$terms[ $key ] = array(
				'plugin'       => $plugin,
				'singular'     => $singular,
				'plural'       => trim( (string) ( $def['plural'] ?? '' ) ) !== '' ? trim( (string) $def['plural'] ) : self::pluralize( $singular ),
				'resolver'     => is_callable( $def['resolver'] ?? null ) ? $def['resolver'] : null,
				'packs'        => $packs,
				'default_pack' => $default_pack,
				'description'  => $description,
				'keep_case'    => ! empty( $def['keep_case'] ),
				'sentence'     => array(
					'singular' => trim( (string) ( $def['sentence_singular'] ?? '' ) ),
					'plural'   => trim( (string) ( $def['sentence_plural'] ?? '' ) ),
				),
				'article'      => in_array( $def['article'] ?? '', self::ARTICLES, true ) ? (string) $def['article'] : '',
			);
		}
	}

	public static function has( string $key ): bool {
		return isset( self::$terms[ sanitize_key( $key ) ] );
	}

	/**
	 * Every registered term (introspection / the Wording screen), in
	 * registration order. Resolvers are omitted; `description` is resolved to
	 * a string.
	 *
	 * @return array<string, array{plugin:string, singular:string, plural:string, packs:array<string, array{label:string, phrases:array<string,string>}>, default_pack:string, description:string, keep_case:bool, sentence:array{singular:string, plural:string}, article:string}>
	 */
	public static function registered(): array {
		$out = array();
		foreach ( self::$terms as $key => $def ) {
			unset( $def['resolver'] );
			$def['description'] = self::lazy( $def['description'] );
			$out[ $key ]        = $def;
		}
		return $out;
	}

	/**
	 * The term in TITLE form — headings, nav, buttons, badges.
	 */
	public static function singular( string $key ): string {
		return self::resolve( $key, 'singular' );
	}

	/**
	 * The plural in TITLE form — headings, nav, buttons, badges.
	 */
	public static function plural( string $key ): string {
		return self::resolve( $key, 'plural' );
	}

	/**
	 * The term in SENTENCE form — a noun in running prose.
	 *
	 * `in_sentence( 'class' )` → "session" for "your first session";
	 * `in_sentence( 'room', 'plural' )` → "circles". Returns the title form
	 * verbatim when the term keeps its capitals (a proper noun), and keeps
	 * all-caps words (acronyms) as typed.
	 *
	 * Starting a sentence with a term? Use the title form, or
	 * `ucfirst( in_sentence() )` — both read correctly.
	 *
	 * @param string $key  Term key.
	 * @param string $form 'singular' (default) or 'plural'.
	 */
	public static function in_sentence( string $key, string $form = 'singular' ): string {
		$key  = sanitize_key( $key );
		$form = 'plural' === $form ? 'plural' : 'singular';

		$stored = trim( (string) self::settings()->get( 'terms.' . $key . '_' . $form . '_sentence', '' ) );
		$value  = '' !== $stored && self::same_word( $stored, self::resolve( $key, $form ) )
			? $stored
			: self::sentence_fallback( $key, $form );

		/**
		 * Final say on a term's mid-sentence form.
		 *
		 * @param string $value The resolved mid-sentence form.
		 * @param string $key   The term key.
		 * @param string $form  'singular' or 'plural'.
		 */
		return (string) apply_filters( self::FILTER_IN_SENTENCE, $value, $key, $form );
	}

	/**
	 * What {@see in_sentence()} gives when the studio has typed no explicit
	 * mid-sentence form — the Wording screen's placeholder for it:
	 *   1. plural only: the studio's explicit mid-sentence SINGULAR,
	 *      pluralized ("Zoom room" → "Zoom rooms");
	 *   2. the title form verbatim when the term keeps its capitals;
	 *   3. the registrant's `sentence_{form}`;
	 *   4. the title form, lowercased by {@see sentence_form()}.
	 *
	 * 🔑 An explicit mid-sentence form (steps 1 and 3, and the studio's own
	 * in {@see in_sentence()}) is only ever a RE-CASING of the current title
	 * form — it applies only while the two are the same word ignoring case.
	 * So a plugin's "Zoom room" stops applying the moment a studio renames
	 * the term to "Circle", instead of printing the old word mid-sentence.
	 *
	 * @param string $key  Term key.
	 * @param string $form 'singular' or 'plural'.
	 */
	public static function sentence_fallback( string $key, string $form ): string {
		$key   = sanitize_key( $key );
		$form  = 'plural' === $form ? 'plural' : 'singular';
		$title = self::resolve( $key, $form );

		if ( 'plural' === $form ) {
			$singular_sentence = trim( (string) self::settings()->get( 'terms.' . $key . '_singular_sentence', '' ) );
			if ( '' !== $singular_sentence && self::same_word( self::pluralize( $singular_sentence ), $title ) ) {
				return self::pluralize( $singular_sentence );
			}
		}

		if ( self::keeps_case( $key ) ) {
			return $title;
		}

		$registered = self::$terms[ $key ]['sentence'][ $form ] ?? '';
		if ( '' !== $registered && self::same_word( $registered, $title ) ) {
			return $registered;
		}

		return self::sentence_form( $title );
	}

	/**
	 * Whether two spellings are the same word ignoring case — the test an
	 * explicit mid-sentence form must pass against its title form.
	 *
	 * @param string $a One spelling.
	 * @param string $b The other.
	 */
	public static function same_word( string $a, string $b ): bool {
		return self::lower( trim( $a ) ) === self::lower( trim( $b ) );
	}

	/**
	 * The indefinite article for a term's singular: 'a' or 'an'.
	 *
	 * The studio's stored choice first; then the registrant's `article`
	 * while the term still reads as its registered default; then the first
	 * letter of the mid-sentence form (vowel → 'an'). The letter rule is
	 * wrong for "hour", "university", "MRI" — that is what the override is
	 * for. English only: other languages' articles are gender- and
	 * case-dependent and belong in translated sentences, not here.
	 *
	 * @param string $key Term key.
	 */
	public static function article( string $key ): string {
		$key    = sanitize_key( $key );
		$stored = (string) self::settings()->get( 'terms.' . $key . '_article', '' );

		if ( in_array( $stored, self::ARTICLES, true ) ) {
			$article = $stored;
		} else {
			$article = self::article_fallback( $key );
		}

		/**
		 * Final say on a term's indefinite article.
		 *
		 * @param string $article 'a' or 'an'.
		 * @param string $key     The term key.
		 */
		$filtered = (string) apply_filters( self::FILTER_ARTICLE, $article, $key );

		return in_array( $filtered, self::ARTICLES, true ) ? $filtered : $article;
	}

	/**
	 * The article {@see article()} gives when the studio chose none.
	 *
	 * @param string $key Term key.
	 */
	public static function article_fallback( string $key ): string {
		$key = sanitize_key( $key );
		$def = self::$terms[ $key ] ?? null;

		if ( null !== $def && '' !== $def['article'] && self::title_form( (string) $def['singular'] ) === self::resolve( $key, 'singular' ) ) {
			return $def['article'];
		}

		return self::guess_article( self::in_sentence( $key ) );
	}

	/**
	 * The singular in running prose WITH its article: "a session", "an hour".
	 *
	 * @param string $key Term key.
	 */
	public static function with_article( string $key ): string {
		return self::article( $key ) . ' ' . self::in_sentence( $key );
	}

	/**
	 * First-letter article guess: a vowel letter → 'an', else 'a'.
	 *
	 * @param string $word The word the article precedes.
	 */
	public static function guess_article( string $word ): string {
		$letters = (string) preg_replace( '/[^\p{L}]/u', '', $word );
		if ( '' === $letters ) {
			return 'a';
		}

		return preg_match( '/^[aeiouàáâãäåæèéêëìíîïòóôõöøùúûü]/u', self::lower( $letters ) ) ? 'an' : 'a';
	}

	/**
	 * Whether a term keeps its capitals mid-sentence: the studio's stored
	 * choice when there is one, else the registrant's `keep_case` default.
	 */
	public static function keeps_case( string $key ): bool {
		$key    = sanitize_key( $key );
		$stored = self::settings()->get( 'terms.' . $key . '_keep_case', null );

		if ( null !== $stored && '' !== $stored ) {
			return '1' === (string) $stored;
		}

		return ! empty( self::$terms[ $key ]['keep_case'] );
	}

	/**
	 * What a form resolves to when the studio has typed nothing for it —
	 * the Wording screen's placeholder. Resolver value, else the registered
	 * default; for the plural, a stored singular with no stored plural
	 * derives from the stored singular first. Title form, unfiltered.
	 *
	 * @param string $key  Term key.
	 * @param string $form 'singular' or 'plural'.
	 */
	public static function fallback( string $key, string $form ): string {
		$key  = sanitize_key( $key );
		$form = 'plural' === $form ? 'plural' : 'singular';

		if ( 'plural' === $form ) {
			$stored_singular = trim( (string) self::settings()->get( 'terms.' . $key . '_singular', '' ) );
			if ( '' !== $stored_singular ) {
				return self::pluralize( self::title_form( $stored_singular ) );
			}
		}

		return self::inherited( $key, $form );
	}

	/**
	 * What a form inherits from outside the Wording screen: the registrant's
	 * resolver (e.g. Booking's Custom Labels) — for the plural, the
	 * resolver's singular pluralized when it answers only the singular —
	 * else the registered default, else the title-cased key. Ignores every
	 * stored core value. Title form, unfiltered.
	 *
	 * @param string $key  Term key.
	 * @param string $form 'singular' or 'plural'.
	 */
	public static function inherited( string $key, string $form ): string {
		$key  = sanitize_key( $key );
		$form = 'plural' === $form ? 'plural' : 'singular';
		$def  = self::$terms[ $key ] ?? null;

		$value = '';
		if ( null !== $def && null !== $def['resolver'] ) {
			$value = trim( (string) call_user_func( $def['resolver'], $form ) );

			// A resolver that answers for the singular but not the plural
			// (a studio filled in only one field of an older labels screen)
			// must not pair its singular with the registered plural.
			if ( '' === $value && 'plural' === $form ) {
				$singular = trim( (string) call_user_func( $def['resolver'], 'singular' ) );
				if ( '' !== $singular ) {
					$value = self::pluralize( self::title_form( $singular ) );
				}
			}
		}

		if ( '' === $value ) {
			$value = null !== $def
				? (string) $def[ $form ]
				: ( 'plural' === $form ? self::pluralize( ucfirst( $key ) ) : ucfirst( $key ) );
		}

		return self::title_form( $value );
	}

	/**
	 * The active phrase pack's rendering of one phrase (e.g.
	 * `phrase( 'campfire', 'light' )` → "Light a campfire"). Falls back to
	 * the default pack's phrase, then ''.
	 */
	public static function phrase( string $key, string $phrase_key ): string {
		$key        = sanitize_key( $key );
		$phrase_key = sanitize_key( $phrase_key );
		$def        = self::$terms[ $key ] ?? null;
		if ( null === $def || array() === $def['packs'] ) {
			return '';
		}

		$active = self::active_pack( $key );
		$value  = $def['packs'][ $active ]['phrases'][ $phrase_key ]
			?? $def['packs'][ $def['default_pack'] ]['phrases'][ $phrase_key ]
			?? '';

		/**
		 * Site-level phrase override, the pack-aware sibling of the term
		 * filter.
		 *
		 * @param string $value      The resolved phrase.
		 * @param string $key        The term key.
		 * @param string $phrase_key The phrase key inside the pack.
		 * @param string $active     The active pack key.
		 */
		return (string) apply_filters( self::FILTER_PHRASE, $value, $key, $phrase_key, $active );
	}

	/**
	 * Which phrase pack is active for a term: stored choice when it names a
	 * registered pack, else the registrant's default.
	 */
	public static function active_pack( string $key ): string {
		$key = sanitize_key( $key );
		$def = self::$terms[ $key ] ?? null;
		if ( null === $def || array() === $def['packs'] ) {
			return '';
		}

		$stored = (string) self::settings()->get( 'terms.' . $key . '_pack', '' );

		return isset( $def['packs'][ $stored ] ) ? $stored : $def['default_pack'];
	}

	/**
	 * Register a plugin's editable sentences — longer member-facing copy a
	 * studio can rewrite on the Wording screen (an email tip block, a
	 * waitlist explainer). Same ownership rule as terms: the first plugin to
	 * register an id owns it; the owner may re-register.
	 *
	 * Ids share one namespace across the suite, so prefix them with the
	 * plugin (`booking_email_tip`, not `email_tip`).
	 *
	 * Definition keys (every text key accepts a string OR a callable
	 * returning one — use a callable for translated text):
	 *   - `label`       — the field's name on the screen. Required.
	 *   - `default`     — the text used until the studio writes their own;
	 *                     also the field's placeholder.
	 *   - `description` — one line, "where this appears".
	 *   - `multiline`   — true for a textarea (default false).
	 *   - `max_length`  — characters kept on save (default 200 single-line,
	 *                     2000 multi-line).
	 *   - `tokens`      — `array<name, description>` of `{name}` placeholders
	 *                     the reader substitutes; listed under the field so
	 *                     the studio knows they exist.
	 *
	 * @param string                              $plugin    Registrant slug.
	 * @param array<string, array<string, mixed>> $sentences Definitions keyed by id.
	 */
	public static function register_sentences( string $plugin, array $sentences ): void {
		foreach ( $sentences as $id => $def ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $def ) ) {
				continue;
			}
			if ( isset( self::$sentences[ $id ] ) && self::$sentences[ $id ]['plugin'] !== $plugin ) {
				continue;
			}

			$def['plugin']          = $plugin;
			self::$sentences[ $id ] = $def;
		}
	}

	/**
	 * Every sentence field, after the `gather_grove/vocabulary/sentences`
	 * filter, normalized. Text values are resolved to strings.
	 *
	 * @return array<string, array{plugin:string, label:string, default:string, description:string, multiline:bool, max_length:int, tokens:array<string,string>}>
	 */
	public static function sentences(): array {
		/**
		 * Add or adjust sentence fields on the Wording screen.
		 *
		 * Each entry is keyed by sentence id and carries the same shape
		 * {@see register_sentences()} accepts, plus `plugin` (the group it
		 * renders under). An entry without a `plugin` or a `label` is dropped.
		 *
		 * @param array<string, array<string, mixed>> $sentences Registered sentence definitions.
		 */
		$raw = apply_filters( self::FILTER_SENTENCES, self::$sentences );

		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $def ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $def ) ) {
				continue;
			}

			$plugin = sanitize_key( (string) ( $def['plugin'] ?? '' ) );
			$label  = trim( self::lazy( $def['label'] ?? '' ) );
			if ( '' === $plugin || '' === $label ) {
				continue;
			}

			$multiline = ! empty( $def['multiline'] );
			$max       = (int) ( $def['max_length'] ?? 0 );

			$tokens = array();
			foreach ( (array) ( $def['tokens'] ?? array() ) as $token => $token_description ) {
				$token = sanitize_key( (string) $token );
				if ( '' !== $token ) {
					$tokens[ $token ] = self::lazy( $token_description );
				}
			}

			$out[ $id ] = array(
				'plugin'      => $plugin,
				'label'       => $label,
				'default'     => self::lazy( $def['default'] ?? '' ),
				'description' => self::lazy( $def['description'] ?? '' ),
				'multiline'   => $multiline,
				'max_length'  => $max > 0 ? $max : ( $multiline ? self::SENTENCE_MAX_LENGTH_MULTILINE : self::SENTENCE_MAX_LENGTH ),
				'tokens'      => $tokens,
			);
		}

		return $out;
	}

	/**
	 * A sentence as the studio wrote it, else its registered default, with
	 * `{token}` placeholders substituted from `$vars`. Unknown ids return ''.
	 *
	 * Returns PLAIN TEXT: escape at the point of output (`esc_html()`, or
	 * `nl2br( esc_html() )` for a multi-line field).
	 *
	 * @param string               $id   Sentence id.
	 * @param array<string, mixed> $vars Token values, e.g. `array( 'first_name' => 'Ana' )`.
	 */
	public static function sentence( string $id, array $vars = array() ): string {
		$id  = sanitize_key( $id );
		$all = self::sentences();
		if ( ! isset( $all[ $id ] ) ) {
			return '';
		}

		$value = trim( (string) self::settings()->get( 'sentences.' . $id, '' ) );
		if ( '' === $value ) {
			$value = $all[ $id ]['default'];
		}

		/**
		 * Site-level sentence override — the sibling of the term filter.
		 * Runs before `{token}` substitution, so a replacement may use tokens.
		 *
		 * @param string $value The resolved sentence template.
		 * @param string $id    The sentence id.
		 */
		$value = (string) apply_filters( self::FILTER_SENTENCE, $value, $id );

		if ( array() === $vars ) {
			return $value;
		}

		$map = array();
		foreach ( $vars as $token => $replacement ) {
			if ( is_scalar( $replacement ) ) {
				$map[ '{' . $token . '}' ] = (string) $replacement;
			}
		}

		return strtr( $value, $map );
	}

	/**
	 * TITLE form of a stored word: a word typed all-lowercase ("circle",
	 * "yoga class") gets each word capitalised; anything with a capital in it
	 * is the studio's deliberate casing and is returned as typed.
	 *
	 * @param string $value The stored word.
	 */
	public static function title_form( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || self::lower( $value ) !== $value ) {
			return $value;
		}

		return (string) preg_replace_callback(
			'/(^|[\s\-\/])(\S)/u',
			static fn ( array $m ): string => $m[1] . self::upper( $m[2] ),
			$value
		);
	}

	/**
	 * SENTENCE form of a word: lowercased word by word, except all-caps words
	 * of two or more letters (acronyms such as "VIP") and, when `$keep_case`,
	 * the whole value.
	 *
	 * @param string $value     The title-form word.
	 * @param bool   $keep_case Return verbatim (a proper noun).
	 */
	public static function sentence_form( string $value, bool $keep_case = false ): string {
		$value = trim( $value );
		if ( '' === $value || $keep_case ) {
			return $value;
		}

		return (string) preg_replace_callback(
			'/[^\s\-\/]+/u',
			static function ( array $m ): string {
				$word    = $m[0];
				$letters = (string) preg_replace( '/[^\p{L}]/u', '', $word );
				$acronym = self::length( $letters ) > 1 && self::upper( $word ) === $word;

				return $acronym ? $word : self::lower( $word );
			},
			$value
		);
	}

	/**
	 * Lightweight English pluralizer (consonant+y → -ies; s/x/z/sh/ch/ss →
	 * +es; else +s). Irregulars belong in an explicit registered plural, not
	 * in more rules here.
	 *
	 * @param string $singular The singular word.
	 */
	public static function pluralize( string $singular ): string {
		$s = trim( $singular );
		if ( '' === $s ) {
			return '';
		}
		if ( preg_match( '/[^aeiou]y$/i', $s ) ) {
			return substr( $s, 0, -1 ) . 'ies';
		}
		if ( preg_match( '/(s|x|z|sh|ch)$/i', $s ) ) {
			return $s . 'es';
		}
		return $s . 's';
	}

	/**
	 * Tests only — the registry is process-static.
	 */
	public static function reset(): void {
		self::$terms     = array();
		self::$sentences = array();
	}

	private static function resolve( string $key, string $form ): string {
		$key = sanitize_key( $key );

		$value = self::title_form( (string) self::settings()->get( 'terms.' . $key . '_' . $form, '' ) );

		if ( '' === $value ) {
			$value = self::fallback( $key, $form );
		}

		/**
		 * Site-level vocabulary override — the escape hatch that per-site
		 * label mu-plugins used to be.
		 *
		 * @param string $value The resolved Title Case value.
		 * @param string $key   The term key (e.g. 'instructor').
		 * @param string $form  'singular' or 'plural'.
		 */
		return (string) apply_filters( self::FILTER_TERM, $value, $key, $form );
	}

	/**
	 * Resolves a string-or-callable value to a string.
	 *
	 * @param mixed $value A string, or a callable returning one.
	 */
	private static function lazy( $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_callable( $value ) ) {
			return (string) call_user_func( $value );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function lower( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	private static function upper( string $value ): string {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $value, 'UTF-8' ) : strtoupper( $value );
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function settings(): SettingsManager {
		return SettingsManager::for( self::SETTINGS_PREFIX );
	}
}
