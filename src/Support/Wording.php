<?php
/**
 * Wording — Courses' member-facing nouns and labels, customizable per studio.
 *
 * @package GatherGrove\Courses\Support
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Support;

use GatherGrove\Core\Settings\SettingsManager;

/**
 * One place every member-facing Courses string gets its studio-owned words.
 *
 * **Nouns go through core's shared vocabulary registry**
 * (`GatherGrove\Core\Vocabulary\Vocabulary`, core 0.20.0). Courses registers
 * the terms it owns — `course`, `module`, `lesson`, `cohort` — so a studio
 * that calls its courses "Programs" or its cohorts "Circles" means it
 * everywhere, and a
 * sibling plugin can read them without knowing Courses exists. Stored
 * overrides live in core's `gg_vocabulary_terms` option (keys
 * `{term}_singular` / `{term}_plural`), which core's Wording screen writes.
 *
 * **`member` is Communities' term, reused, not duplicated.** The registry is
 * first-registrant-wins, so registering it here too would at best be a no-op
 * and at worst steal ownership on a site where Courses boots first. Courses
 * therefore registers `member` a priority later than its own terms and only
 * when nobody has — which on a Courses-only site keeps the word customizable,
 * and on a site with Communities leaves Communities the owner. Either way the
 * stored value is the same `member_*` key, so the studio's word is identical.
 * Courses shows no "student" anywhere members see it (only in the LearnDash
 * importer's admin screen), so it registers no `student` term.
 *
 * **Labels that are not nouns are Courses settings.** The member-portal tab
 * reads "Learning" — not a noun with a plural, and not a word any other plugin
 * would ask for — so it is a plain setting under `gather_grove_courses_general`
 * ({@see self::KEY_LEARNING_TAB_LABEL}), not a vocabulary term.
 *
 * Guarded throughout: without the registry (an older winning core copy) every
 * read falls back to the translated default, so the plugin reads correctly in
 * every language with nothing configured. **Defaults reproduce today's copy
 * exactly** — that is pinned by `tests/integration/WordingTest.php`.
 *
 * Grammar (core 0.63.0, vocabulary spec §7.3): {@see self::singular()} /
 * {@see self::plural()} are the TITLE form, for headings, labels and buttons.
 * {@see self::lower()} is the word in running prose and is core's
 * `Vocabulary::in_sentence()`, so a term the studio marked "keep my capitals"
 * (a proper noun) or gave an explicit mid-sentence form ("Zoom room") reads
 * as the studio set it — never a call-site lowercase. {@see self::with_article()}
 * is the singular with its 'a'/'an' ("an offering"), honouring the studio's
 * article override. Against an older winning core without those helpers each
 * degrades to a plain lowercase and a first-letter article guess.
 */
final class Wording {

	/** Registrant slug in the vocabulary registry. */
	public const PLUGIN = 'courses';

	/** Option-name prefix shared with {@see \GatherGrove\Courses\Admin\SettingsPage}. */
	private const PREFIX = 'gather_grove_courses';

	/**
	 * The member-portal tab label (stored in `gather_grove_courses_general`). '' means
	 * the built-in default, "Learning".
	 */
	public const KEY_LEARNING_TAB_LABEL = 'general.learning_tab_label';

	/**
	 * Whether Courses adds "My Courses" to Booking's account menu. '1' / '0';
	 * absent means on.
	 */
	public const KEY_ACCOUNT_MENU_ITEM = 'general.account_menu_my_courses';

	/**
	 * Site-level override for the Learning tab label, applied last.
	 *
	 * @see self::learning_tab_label()
	 */
	public const LEARNING_TAB_LABEL_FILTER = 'gather_grove/courses/learning_tab_label';

	private const VOCABULARY = '\GatherGrove\Core\Vocabulary\Vocabulary';

	private function __construct() {
	}

	/**
	 * Wire the registrations. Deferred to `init`, as Communities does: every
	 * default is translated, and a `__()` before `init` trips WordPress 6.7's
	 * just-in-time textdomain notice.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_terms' ), 0 );
		// One tick later, so Communities (priority 0) keeps `member` when present.
		add_action( 'init', array( self::class, 'register_member_term' ), 1 );
	}

	/**
	 * Register the nouns Courses owns.
	 */
	public static function register_terms(): void {
		$vocabulary = self::VOCABULARY;
		if ( ! class_exists( $vocabulary ) ) {
			return;
		}

		$terms = array();
		foreach ( array( 'course', 'module', 'lesson', 'cohort' ) as $key ) {
			$terms[ $key ] = self::defaults( $key );
		}

		$vocabulary::register( self::PLUGIN, $terms );
	}

	/**
	 * Register `member` only when no other plugin (Communities) already owns it.
	 */
	public static function register_member_term(): void {
		$vocabulary = self::VOCABULARY;
		if ( ! class_exists( $vocabulary ) || $vocabulary::has( 'member' ) ) {
			return;
		}

		$vocabulary::register( self::PLUGIN, array( 'member' => self::defaults( 'member' ) ) );
	}

	/**
	 * Title Case singular — "Course" unless the studio says otherwise.
	 */
	public static function singular( string $key ): string {
		return self::resolve( $key, 'singular' );
	}

	/**
	 * Title Case plural — "Courses" unless the studio says otherwise.
	 */
	public static function plural( string $key ): string {
		return self::resolve( $key, 'plural' );
	}

	/**
	 * The word as it reads mid-sentence ("your courses") — core's
	 * `Vocabulary::in_sentence()`, which keeps a keep-case term (a proper
	 * noun) and acronyms as typed and prefers an explicit mid-sentence form.
	 */
	public static function lower( string $key, bool $plural = false ): string {
		$form       = $plural ? 'plural' : 'singular';
		$vocabulary = self::VOCABULARY;
		if ( class_exists( $vocabulary ) && method_exists( $vocabulary, 'in_sentence' ) && $vocabulary::has( $key ) ) {
			$value = trim( $vocabulary::in_sentence( $key, $form ) );
			if ( '' !== $value ) {
				return $value;
			}
		}

		// Older core (< 0.63.0) or an unregistered term: lowercase the title form.
		return mb_strtolower( self::resolve( $key, $form ) );
	}

	/**
	 * Whether the studio has renamed a term's singular away from its default.
	 *
	 * Sentences with an article keep their original, fully translated literal
	 * ("Complete a course…") until the term is renamed, and only then switch to
	 * {@see self::with_article()}: core's article helper is English-only by
	 * design, so this keeps every existing translation of the default copy.
	 */
	public static function renamed( string $key ): bool {
		return ! self::same_word( self::singular( $key ), self::defaults( $key )['singular'] );
	}

	private static function same_word( string $a, string $b ): bool {
		return mb_strtolower( trim( $a ) ) === mb_strtolower( trim( $b ) );
	}

	/**
	 * The indefinite article for a term's singular: 'a' or 'an'.
	 *
	 * Core's `Vocabulary::article()` — the studio's override, else the first
	 * letter of the mid-sentence form. English only by design (spec §7.3).
	 */
	public static function article( string $key ): string {
		$vocabulary = self::VOCABULARY;
		if ( class_exists( $vocabulary ) && method_exists( $vocabulary, 'article' ) && $vocabulary::has( $key ) ) {
			$article = $vocabulary::article( $key );
			if ( in_array( $article, array( 'a', 'an' ), true ) ) {
				return $article;
			}
		}

		return preg_match( '/^[aeiou]/i', self::lower( $key ) ) ? 'an' : 'a';
	}

	/**
	 * The singular in running prose with its article: "a course", or
	 * "an offering" once the studio renames it. Starting a sentence with it?
	 * `ucfirst()` the result — the article is always plain ASCII.
	 */
	public static function with_article( string $key ): string {
		return self::article( $key ) . ' ' . self::lower( $key );
	}

	/**
	 * Singular or plural by count, lowercased for mid-sentence use.
	 */
	public static function lower_for_count( string $key, int $count ): string {
		return self::lower( $key, 1 !== $count );
	}

	/**
	 * "My Courses" — the library heading and the account-menu item, one label.
	 */
	public static function my_courses_label(): string {
		/* translators: %s: the studio's plural word for courses, e.g. "Courses". */
		return sprintf( __( 'My %s', 'gather-grove-courses' ), self::plural( 'course' ) );
	}

	/**
	 * The member-portal tab label.
	 *
	 * Resolution: the Courses setting → "Learning" → the
	 * `gather_grove/courses/learning_tab_label` filter. The result rides on the
	 * `library` tab entry Courses adds to `gather_grove/portal/tabs`, so any
	 * dashboard that renders that entry (Booking's Client Dashboard today) shows
	 * it with no change on its side. A per-widget override in the dashboard (an
	 * Elementor control keyed on tab id `library`) should replace the entry's
	 * `label` and therefore wins over this site-wide value.
	 */
	public static function learning_tab_label(): string {
		$stored = trim( (string) SettingsManager::for( self::PREFIX )->get( self::KEY_LEARNING_TAB_LABEL, '' ) );
		$label  = '' !== $stored ? $stored : __( 'Learning', 'gather-grove-courses' );

		/**
		 * Filter the label of Courses' tab in the member portal.
		 *
		 * @param string $label The resolved label (setting, else "Learning").
		 */
		$label = trim( (string) apply_filters( self::LEARNING_TAB_LABEL_FILTER, $label ) );

		return '' !== $label ? $label : __( 'Learning', 'gather-grove-courses' );
	}

	/**
	 * Whether Courses adds its "My Courses" item to Booking's account menu.
	 */
	public static function account_menu_item_enabled(): bool {
		$stored = SettingsManager::for( self::PREFIX )->get( self::KEY_ACCOUNT_MENU_ITEM, '1' );

		return ! in_array( $stored, array( '0', 0, false, 'no', 'off', '' ), true );
	}

	/**
	 * The built-in defaults — today's copy.
	 *
	 * @return array{singular: string, plural: string}
	 */
	public static function defaults( string $key ): array {
		switch ( $key ) {
			case 'course':
				return array(
					'singular' => __( 'Course', 'gather-grove-courses' ),
					'plural'   => __( 'Courses', 'gather-grove-courses' ),
				);
			case 'module':
				return array(
					'singular' => __( 'Module', 'gather-grove-courses' ),
					'plural'   => __( 'Modules', 'gather-grove-courses' ),
				);
			case 'lesson':
				return array(
					'singular' => __( 'Lesson', 'gather-grove-courses' ),
					'plural'   => __( 'Lessons', 'gather-grove-courses' ),
				);
			case 'cohort':
				return array(
					'singular' => __( 'Cohort', 'gather-grove-courses' ),
					'plural'   => __( 'Cohorts', 'gather-grove-courses' ),
				);
			case 'member':
				return array(
					'singular' => __( 'Member', 'gather-grove-courses' ),
					'plural'   => __( 'Members', 'gather-grove-courses' ),
				);
		}

		$word = ucfirst( $key );

		return array(
			'singular' => $word,
			'plural'   => $word . 's',
		);
	}

	private static function resolve( string $key, string $form ): string {
		$vocabulary = self::VOCABULARY;
		if ( class_exists( $vocabulary ) && $vocabulary::has( $key ) ) {
			$value = trim( 'plural' === $form ? $vocabulary::plural( $key ) : $vocabulary::singular( $key ) );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return self::defaults( $key )[ $form ];
	}
}
