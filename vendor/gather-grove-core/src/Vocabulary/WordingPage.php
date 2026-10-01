<?php
/**
 * The Wording screen — every registered term and sentence, editable, no code.
 *
 * @package GatherGrove\Core\Vocabulary
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Vocabulary;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Admin\Shell\Bootstrap;
use GatherGrove\Core\Admin\Shell\Contract;
use GatherGrove\Core\Admin\Shell\Menu;
use GatherGrove\Core\Admin\Shell\Registry;
use GatherGrove\Core\Core;
use GatherGrove\Core\Settings\SettingsManager;

/**
 * "The future settings screen" the Vocabulary docblock promised (0.63.0).
 *
 * A breathwork facilitator renames "Room" → "Circle", "Member" → "Student",
 * "Class" → "Session", and rewrites the tip block in her confirmation email —
 * from one screen, in every plugin at once, without code. Each plugin's terms
 * and sentences render under that plugin's own heading.
 *
 * **Where it lives.** Under the `Gather Grove` parent when the shell builds one
 * (2+ modules, R1), beside Dashboard / Integrations / Settings. On a solo
 * install there is no parent, so it falls back to WordPress's own Settings
 * menu — or wherever the `gather_grove/vocabulary/wording_parent` filter says
 * (a solo plugin can hang it under its own top-level menu).
 *
 * **Renders once.** Core is file-copied into every plugin, but only the
 * winning copy's bootstrap.php runs, and {@see register_hooks()} guards itself
 * besides — so three plugins vendoring core still produce one menu item, one
 * save handler, one screen.
 *
 * **Who can edit.** `manage_options`, or the suite's `gg_manage_settings`
 * (Booking's studio-settings capability), filterable through
 * `gather_grove/vocabulary/wording_capabilities`. The save posts to
 * admin-post.php, not options.php, so a `gg_manage_settings` holder is not
 * silently refused by WordPress's `manage_options` gate on options.php (the
 * Booking 1.155.0 bug, `team-and-roles-spec-draft.md`).
 */
final class WordingPage {

	/** Admin page slug. Contains `gather-grove`, so the shell stylesheet loads on it. */
	public const SLUG = 'gather-grove-wording';

	/** The admin-post action. */
	public const SAVE_ACTION = 'gather_grove_save_wording';

	/** Nonce action + field name. */
	public const NONCE_ACTION = 'gather_grove_save_wording';
	public const NONCE_FIELD  = '_gg_wording_nonce';

	/** Filter: the capabilities allowed to edit wording (any one suffices). */
	public const FILTER_CAPABILITIES = 'gather_grove/vocabulary/wording_capabilities';

	/** Filter: the parent menu slug when the Gather Grove parent is absent. */
	public const FILTER_PARENT = 'gather_grove/vocabulary/wording_parent';

	/** Filter: the heading a plugin's group renders under. */
	public const FILTER_GROUP_LABEL = 'gather_grove/vocabulary/group_label';

	/** Action: fired after a save, with the new stored terms + sentences. */
	public const ACTION_SAVED = 'gather_grove/vocabulary/saved';

	/** The admin_menu priority — after the shell builds its parent (9). */
	public const PRIORITY_MENU = 20;

	/** Script handle for the live preview. */
	public const SCRIPT_HANDLE = 'gg-wording';

	/**
	 * Query arg the save redirects back with: what happened
	 * (one of the STATUS_* values). Removable, so a refresh never re-shows it.
	 */
	public const QUERY_STATUS = 'gg_wording_status';

	/** Query arg listing the term keys whose mid-sentence form was refused. */
	public const QUERY_REJECTED = 'gg_wording_rejected';

	/** Status: the wording was saved. */
	public const STATUS_SAVED = 'saved';

	/** Status: one field was set back to its default. */
	public const STATUS_RESET = 'reset';

	/** Status: the nonce failed (a stale tab, most often) — nothing was saved. */
	public const STATUS_EXPIRED = 'expired';

	/**
	 * Whether register_hooks() already ran this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Whether register_menu() already added the page this request.
	 *
	 * @var bool
	 */
	private static bool $menu_added = false;

	private function __construct() {
	}

	/**
	 * Wire the screen. Called once from the winning core copy's bootstrap.php;
	 * idempotent in case anything calls it again.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action(
			'admin_menu',
			static function (): void {
				self::register_menu( Bootstrap::registry() );
			},
			self::PRIORITY_MENU
		);
		// Zero accepted args: WordPress's do_action() hands a lone callback ''
		// when the hook is fired with none, and '' is not the test seam's
		// callable — as a 1-arg callback the real save was a TypeError (0.63.1).
		add_action( 'admin_post_' . self::SAVE_ACTION, array( self::class, 'handle_save' ), 10, 0 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'admin_body_class', array( self::class, 'add_body_class' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
	}

	/**
	 * Test seam — forget that hooks and the menu were registered.
	 */
	public static function reset(): void {
		self::$hooked     = false;
		self::$menu_added = false;
	}

	/**
	 * Is there anything to edit? The page is not added when no plugin has
	 * registered a term or a sentence.
	 */
	public static function has_fields(): bool {
		return array() !== Vocabulary::registered() || array() !== Vocabulary::sentences();
	}

	/**
	 * The first wording capability the current viewer holds, or null.
	 *
	 * @param callable|null $can Capability checker; defaults to `current_user_can`.
	 */
	public static function capability( ?callable $can = null ): ?string {
		$can = $can ?? '\\current_user_can';

		/**
		 * Capabilities that may edit the studio's wording. Any one suffices.
		 *
		 * @param string[] $caps Default: manage_options, gg_manage_settings.
		 */
		$caps = (array) apply_filters( self::FILTER_CAPABILITIES, array( 'manage_options', 'gg_manage_settings' ) );

		foreach ( $caps as $cap ) {
			if ( is_string( $cap ) && '' !== $cap && $can( $cap ) ) {
				return $cap;
			}
		}

		return null;
	}

	/**
	 * Add the page — under the Gather Grove parent when the shell builds it,
	 * else under the filtered fallback parent (default: WordPress Settings).
	 *
	 * @param Registry      $registry         The shell registry.
	 * @param callable|null $add_submenu_page Override for `add_submenu_page`.
	 * @param callable|null $can              Capability checker.
	 * @return string The parent slug used, or '' when nothing was added.
	 */
	public static function register_menu( Registry $registry, ?callable $add_submenu_page = null, ?callable $can = null ): string {
		if ( self::$menu_added || ! self::has_fields() ) {
			return '';
		}

		$capability = self::capability( $can );
		if ( null === $capability ) {
			return '';
		}

		if ( Menu::renders_parent( $registry, $can ) ) {
			$parent = Menu::PARENT_SLUG;
		} else {
			/**
			 * Where the Wording screen lives when there is no Gather Grove
			 * parent menu (a single-plugin install).
			 *
			 * @param string $parent Parent menu slug. Default 'options-general.php'.
			 */
			$parent = (string) apply_filters( self::FILTER_PARENT, 'options-general.php' );
		}

		$add_submenu = $add_submenu_page ?? '\\add_submenu_page';
		$add_submenu(
			$parent,
			__( 'Wording', 'gather-grove-core' ),
			__( 'Wording', 'gather-grove-core' ),
			$capability,
			self::SLUG,
			array( self::class, 'render' )
		);

		self::$menu_added = true;

		return $parent;
	}

	/**
	 * The screen's URL, with optional extra query args.
	 *
	 * @param array<string, string> $args Extra query args.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Add the post-save query args to WordPress's removable list, so
	 * `wp_admin_canonical_url()` strips them from the address bar once the
	 * notice has rendered — a refresh or a bookmark never re-shows it.
	 *
	 * @param mixed $args The removable query args.
	 * @return string[]
	 */
	public static function removable_query_args( $args ): array {
		$args = is_array( $args ) ? $args : array();

		return array_values( array_unique( array_merge( $args, array( self::QUERY_STATUS, self::QUERY_REJECTED ) ) ) );
	}

	/**
	 * Enqueue the live-preview script on this screen only. The stylesheet
	 * comes from the shell's own enqueue (the slug contains `gather-grove`).
	 *
	 * @param string $hook The admin page hook suffix.
	 */
	public static function enqueue( $hook ): void {
		if ( ! self::is_wording_hook( (string) $hook ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Core::asset_url( 'assets/admin/js/gg-wording.js' ),
			array(),
			Core::VERSION,
			true
		);
	}

	/**
	 * `gg-admin` on this screen wherever it is parented. The shell's own
	 * filter already covers `gather-grove_page_*`; this covers the
	 * WordPress-Settings (and filtered) fallback parent.
	 *
	 * @param string $classes Space-separated body classes.
	 */
	public static function add_body_class( $classes ): string {
		$classes = (string) $classes;
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id      = $screen ? (string) $screen->id : '';

		if ( self::is_wording_hook( $id ) && false === strpos( ' ' . $classes . ' ', ' gg-admin ' ) ) {
			$classes .= ' gg-admin';
		}

		return $classes;
	}

	/**
	 * The admin-post save handler. Capability, then nonce, then
	 * {@see WordingStore::apply()}, then one write per option, then a redirect
	 * back to the screen carrying {@see QUERY_STATUS} (and
	 * {@see QUERY_REJECTED}) for {@see notices()} to read.
	 *
	 * A viewer without the capability gets a 403 page: the screen itself is
	 * not registered for them, so a redirect back would only land on
	 * WordPress's generic "not allowed". A failed nonce — almost always a tab
	 * left open past the nonce lifetime — comes back to the screen with an
	 * error notice instead of WordPress's bare "link expired" page.
	 *
	 * @param mixed $finish Test seam: a callable that receives the redirect URL
	 *                      instead of redirecting and exiting. Anything else
	 *                      (WordPress passes nothing, or '') means redirect.
	 */
	public static function handle_save( $finish = null ): void {
		$finish = is_callable( $finish ) ? $finish : null;

		if ( null === self::capability() ) {
			wp_die(
				esc_html__( 'You are not allowed to change the wording.', 'gather-grove-core' ),
				esc_html__( 'Wording not saved', 'gather-grove-core' ),
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			self::finish( self::url( array( self::QUERY_STATUS => self::STATUS_EXPIRED ) ), $finish );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is sanitized in WordingStore::apply(), which also drops keys nothing registered.
		$input = isset( $_POST['gg_wording'] ) && is_array( $_POST['gg_wording'] ) ? wp_unslash( $_POST['gg_wording'] ) : array();
		$reset = isset( $_POST['gg_wording_reset'] ) && is_string( $_POST['gg_wording_reset'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_wording_reset'] ) ) : '';

		$settings = SettingsManager::for( Vocabulary::SETTINGS_PREFIX );
		$result   = WordingStore::apply( (array) $input, $settings->group( 'terms' ), $settings->group( 'sentences' ), $reset );

		$settings->replace_group( 'terms', $result['terms'] );
		$settings->replace_group( 'sentences', $result['sentences'] );

		/**
		 * The studio's wording changed. A plugin that caches rendered copy
		 * (or a site that fronts a page cache) can purge here.
		 *
		 * @param array<string, mixed> $terms     The new `gg_vocabulary_terms`.
		 * @param array<string, mixed> $sentences The new `gg_vocabulary_sentences`.
		 */
		do_action( self::ACTION_SAVED, $result['terms'], $result['sentences'] );

		self::finish( self::url( self::redirect_args( '' !== $reset, $result['rejected'] ) ), $finish );
	}

	/**
	 * The query args a save redirects back with.
	 *
	 * @param bool     $reset    Whether the submit was a per-field reset.
	 * @param string[] $rejected Term keys whose mid-sentence form was refused.
	 * @return array<string, string>
	 */
	public static function redirect_args( bool $reset, array $rejected = array() ): array {
		$args     = array( self::QUERY_STATUS => $reset ? self::STATUS_RESET : self::STATUS_SAVED );
		$rejected = array_values( array_filter( array_map( 'sanitize_key', $rejected ) ) );
		if ( array() !== $rejected ) {
			$args[ self::QUERY_REJECTED ] = implode( ',', $rejected );
		}

		return $args;
	}

	/**
	 * The post-save notices for a request's query args. WordPress-standard
	 * markup (`notice notice-{type} is-dismissible`), announced to screen
	 * readers: `role="status"` for a success, `role="alert"` for an error.
	 *
	 * @param array<string, mixed> $query The request's query args (`$_GET`).
	 */
	public static function notices( array $query ): string {
		$status   = isset( $query[ self::QUERY_STATUS ] ) && is_string( $query[ self::QUERY_STATUS ] ) ? sanitize_key( $query[ self::QUERY_STATUS ] ) : '';
		$rejected = isset( $query[ self::QUERY_REJECTED ] ) && is_string( $query[ self::QUERY_REJECTED ] )
			? array_values( array_filter( array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $query[ self::QUERY_REJECTED ] ) ) ) ) ) )
			: array();

		$html = '';

		if ( self::STATUS_EXPIRED === $status ) {
			return self::notice( 'error', __( 'Your wording was not saved: this page had been open too long. Please make your changes again and save.', 'gather-grove-core' ) );
		}

		if ( self::STATUS_RESET === $status ) {
			$html .= self::notice( 'success', __( 'Set back to the default wording.', 'gather-grove-core' ) );
		} elseif ( self::STATUS_SAVED === $status ) {
			$html .= self::notice(
				'success',
				array() === $rejected
					? __( 'Wording saved.', 'gather-grove-core' )
					: __( 'Wording saved, except as noted below.', 'gather-grove-core' )
			);
		}

		if ( array() !== $rejected ) {
			$terms = Vocabulary::registered();
			$names = array();
			foreach ( $rejected as $key ) {
				// Only registered keys are named: the arg is user-controllable.
				if ( isset( $terms[ $key ] ) ) {
					$names[] = (string) $terms[ $key ]['singular'];
				}
			}
			if ( array() !== $names ) {
				$html .= self::notice(
					'error',
					sprintf(
						/* translators: %s: comma-separated list of term names. */
						__( 'Not saved for %s: the “in a sentence” wording has to be the same word with different capitals. To use a different word, change the word itself.', 'gather-grove-core' ),
						implode( ', ', $names )
					)
				);
			}
		}

		return $html;
	}

	/**
	 * One dismissible admin notice.
	 *
	 * @param string $type    `success` or `error`.
	 * @param string $message Plain text; escaped here.
	 */
	private static function notice( string $type, string $message ): string {
		$role = 'error' === $type ? 'alert' : 'status';

		return '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible gg-wording__notice" role="' . esc_attr( $role ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Hand the redirect URL to the test seam, or redirect and exit.
	 *
	 * @param string        $url    Where to go.
	 * @param callable|null $finish Test seam.
	 */
	private static function finish( string $url, ?callable $finish ): void {
		if ( null !== $finish ) {
			$finish( $url );
			return;
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		echo '<div class="wrap gg-shell-page gg-wording">';
		echo '<h1>' . esc_html__( 'Wording', 'gather-grove-core' ) . '</h1>';
		// WordPress moves admin notices to just after this marker.
		echo '<hr class="wp-header-end" />';

		if ( null === self::capability() ) {
			echo '<p class="gg-shell-empty">' . esc_html__( 'You are not allowed to change the wording.', 'gather-grove-core' ) . '</p></div>';
			return;
		}

		// Post-save redirect flags only (no state change); notices() sanitizes them and escapes its output in notice().
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo wp_kses_post( self::notices( $_GET ) );

		echo '<p class="gg-shell-page__intro">'
			. esc_html__( 'Make every word your members read your own. Leave a field blank to keep the wording shown in grey. Changes apply across every Gather Grove plugin — pages, emails and the member area.', 'gather-grove-core' )
			. '</p>';

		$groups = self::groups();
		if ( array() === $groups ) {
			echo '<p class="gg-shell-empty">' . esc_html__( 'None of your Gather Grove plugins has any wording to change yet.', 'gather-grove-core' ) . '</p></div>';
			return;
		}

		$settings         = SettingsManager::for( Vocabulary::SETTINGS_PREFIX );
		$stored_terms     = $settings->group( 'terms' );
		$stored_sentences = $settings->group( 'sentences' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="gg-wording__form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '" />';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		// The FIRST submit button in the form is what Enter in a text field
		// presses — so Save comes before any per-field Reset button.
		echo '<div class="gg-wording__toolbar">';
		self::save_button();
		if ( count( $groups ) > 1 ) {
			echo '<nav class="gg-wording__jump" aria-label="' . esc_attr__( 'Jump to a plugin', 'gather-grove-core' ) . '">';
			foreach ( $groups as $plugin => $group ) {
				echo '<a href="#gg-wording-group-' . esc_attr( $plugin ) . '">' . esc_html( $group['label'] ) . '</a> ';
			}
			echo '</nav>';
		}
		echo '</div>';

		foreach ( $groups as $plugin => $group ) {
			echo '<section class="gg-shell-card gg-wording__group" id="gg-wording-group-' . esc_attr( $plugin ) . '">';
			echo '<h2 class="gg-shell-card__title">' . esc_html( $group['label'] ) . '</h2>';
			echo '<table class="form-table gg-wording__table" role="presentation"><tbody>';

			foreach ( $group['terms'] as $key => $def ) {
				self::render_term( (string) $key, $def, $stored_terms );
			}
			foreach ( $group['sentences'] as $id => $def ) {
				self::render_sentence( (string) $id, $def, $stored_sentences );
			}

			echo '</tbody></table></section>';
		}

		echo '<p class="submit">';
		self::save_button();
		echo '</p></form></div>';
	}

	/**
	 * Terms and sentences grouped by registrant, in registration order.
	 *
	 * @return array<string, array{label:string, terms:array<string, array<string, mixed>>, sentences:array<string, array<string, mixed>>}>
	 */
	public static function groups(): array {
		$groups = array();

		foreach ( Vocabulary::registered() as $key => $def ) {
			$plugin = (string) $def['plugin'];
			if ( ! isset( $groups[ $plugin ] ) ) {
				$groups[ $plugin ] = self::empty_group( $plugin );
			}
			$groups[ $plugin ]['terms'][ $key ] = $def;
		}

		foreach ( Vocabulary::sentences() as $id => $def ) {
			$plugin = (string) $def['plugin'];
			if ( ! isset( $groups[ $plugin ] ) ) {
				$groups[ $plugin ] = self::empty_group( $plugin );
			}
			$groups[ $plugin ]['sentences'][ $id ] = $def;
		}

		return $groups;
	}

	/**
	 * The heading for a plugin's group: the shell module's own label when
	 * the plugin registered one under the same id, else the slug, readable.
	 *
	 * @param string $plugin Registrant slug.
	 */
	public static function group_label( string $plugin ): string {
		$module = Bootstrap::registry()->get( $plugin );
		$label  = null !== $module ? Contract::resolve( $module['label'] ?? '' ) : '';

		if ( '' === $label ) {
			$label = ucwords( str_replace( array( '-', '_' ), ' ', $plugin ) );
		}

		/**
		 * The heading a plugin's wording renders under.
		 *
		 * @param string $label  The resolved heading.
		 * @param string $plugin The registrant slug.
		 */
		return (string) apply_filters( self::FILTER_GROUP_LABEL, $label, $plugin );
	}

	/**
	 * One term: singular + plural, mid-sentence controls, pack picker,
	 * preview, reset.
	 *
	 * @param string               $key    Term key.
	 * @param array<string, mixed> $def    Registered definition.
	 * @param array<string, mixed> $stored Stored terms.
	 */
	private static function render_term( string $key, array $def, array $stored ): void {
		$base       = 'gg-wording-term-' . $key;
		$name       = 'gg_wording[terms][' . $key . ']';
		$singular   = (string) ( $stored[ $key . '_singular' ] ?? '' );
		$plural     = (string) ( $stored[ $key . '_plural' ] ?? '' );
		$is_stored  = static fn ( string $suffix ): bool => isset( $stored[ $key . $suffix ] ) && '' !== (string) $stored[ $key . $suffix ];
		$changed    = array() !== array_filter( Vocabulary::STORED_SUFFIXES, $is_stored );
		$fine_tuned = array() !== array_filter( array( '_keep_case', '_singular_sentence', '_plural_sentence', '_article' ), $is_stored );
		$keep_case  = Vocabulary::keeps_case( $key );
		$packs      = (array) $def['packs'];
		$active     = Vocabulary::active_pack( $key );
		$inherit_pl = Vocabulary::inherited( $key, 'plural' );

		echo '<tr id="' . esc_attr( $base ) . '" class="gg-wording__row gg-wording__row--term" data-gg-wording-term>';

		echo '<th scope="row">';
		echo '<span class="gg-wording__name">' . esc_html( (string) $def['singular'] ) . '</span>';
		if ( $changed ) {
			echo ' <span class="gg-wording__changed">' . esc_html__( 'Changed', 'gather-grove-core' ) . '</span>';
		}
		if ( '' !== (string) $def['description'] ) {
			echo '<p class="description gg-wording__where">' . esc_html( (string) $def['description'] ) . '</p>';
		}
		echo '</th>';

		echo '<td>';
		echo '<div class="gg-wording__pair">';
		self::text_input(
			$base . '-singular',
			$name . '[singular]',
			__( 'One', 'gather-grove-core' ),
			$singular,
			Vocabulary::inherited( $key, 'singular' ),
			WordingStore::TERM_MAX_LENGTH,
			array( 'data-gg-wording-singular' => '' )
		);
		self::text_input(
			$base . '-plural',
			$name . '[plural]',
			__( 'More than one', 'gather-grove-core' ),
			$plural,
			Vocabulary::fallback( $key, 'plural' ),
			WordingStore::TERM_MAX_LENGTH,
			array(
				'data-gg-wording-plural'         => '',
				'data-gg-wording-plural-default' => $inherit_pl,
			)
		);
		echo '</div>';

		self::render_fine_tune( $key, $def, $stored, $base, $name, $fine_tuned );

		if ( array() !== $packs ) {
			echo '<p class="gg-wording__pack"><label for="' . esc_attr( $base . '-pack' ) . '">' . esc_html__( 'Phrasing', 'gather-grove-core' ) . '</label> ';
			echo '<select id="' . esc_attr( $base . '-pack' ) . '" name="' . esc_attr( $name . '[pack]' ) . '">';
			foreach ( $packs as $pack_key => $pack ) {
				$sample = (string) ( array_values( $pack['phrases'] )[0] ?? '' );
				$text   = '' !== $sample
					/* translators: 1: phrase-set name, 2: an example phrase from it. */
					? sprintf( __( '%1$s — “%2$s”', 'gather-grove-core' ), $pack['label'], $sample )
					: $pack['label'];
				echo '<option value="' . esc_attr( (string) $pack_key ) . '"' . ( $pack_key === $active ? ' selected="selected"' : '' ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select></p>';
		}

		echo '<p class="description gg-wording__preview">';
		printf(
			/* translators: 1: the plural as a heading shows it, 2: the singular with its article as running text shows it (e.g. "a session"). */
			esc_html__( 'Reads as “%1$s” in a heading and “… %2$s …” mid-sentence.', 'gather-grove-core' ),
			'<strong data-gg-wording-title>' . esc_html( Vocabulary::plural( $key ) ) . '</strong>',
			'<strong><span data-gg-wording-article-preview>' . esc_html( Vocabulary::article( $key ) ) . '</span> <span data-gg-wording-sentence>' . esc_html( Vocabulary::in_sentence( $key ) ) . '</span></strong>'
		);
		echo '</p>';

		if ( $changed ) {
			self::reset_button( 'term:' . $key );
		}

		echo '</td></tr>';
	}

	/**
	 * The collapsed "how it reads mid-sentence" controls: keep-capitals, an
	 * explicit mid-sentence form per number, and the a/an override. Open when
	 * any of them is set, so a studio sees what it changed.
	 *
	 * @param string               $key        Term key.
	 * @param array<string, mixed> $def        Registered definition.
	 * @param array<string, mixed> $stored     Stored terms.
	 * @param string               $base       Element id base.
	 * @param string               $name       Field name base.
	 * @param bool                 $fine_tuned Whether any of these is stored.
	 */
	private static function render_fine_tune( string $key, array $def, array $stored, string $base, string $name, bool $fine_tuned ): void {
		echo '<details class="gg-wording__fine"' . ( $fine_tuned ? ' open' : '' ) . '>';
		echo '<summary>' . esc_html__( 'How it reads mid-sentence', 'gather-grove-core' ) . '</summary>';

		echo '<p class="gg-wording__keep"><label>';
		echo '<input type="checkbox" name="' . esc_attr( $name . '[keep_case]' ) . '" value="1" data-gg-wording-keep' . ( Vocabulary::keeps_case( $key ) ? ' checked="checked"' : '' ) . ' /> ';
		echo esc_html__( 'Keep my capitals mid-sentence — it is a name', 'gather-grove-core' );
		echo '</label></p>';

		echo '<div class="gg-wording__pair">';
		self::text_input(
			$base . '-singular-sentence',
			$name . '[singular_sentence]',
			__( 'One, in a sentence', 'gather-grove-core' ),
			(string) ( $stored[ $key . '_singular_sentence' ] ?? '' ),
			Vocabulary::sentence_fallback( $key, 'singular' ),
			WordingStore::TERM_MAX_LENGTH,
			array( 'data-gg-wording-sentence-singular' => '' )
		);
		self::text_input(
			$base . '-plural-sentence',
			$name . '[plural_sentence]',
			__( 'More than one, in a sentence', 'gather-grove-core' ),
			(string) ( $stored[ $key . '_plural_sentence' ] ?? '' ),
			Vocabulary::sentence_fallback( $key, 'plural' ),
			WordingStore::TERM_MAX_LENGTH,
			array( 'data-gg-wording-sentence-plural' => '' )
		);
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Only to change capitals — e.g. “Zoom room” rather than “zoom room”. Same word as above.', 'gather-grove-core' ) . '</p>';

		$article = (string) ( $stored[ $key . '_article' ] ?? '' );
		$auto    = Vocabulary::article_fallback( $key );
		echo '<p class="gg-wording__article"><label for="' . esc_attr( $base . '-article' ) . '">' . esc_html__( 'Before it', 'gather-grove-core' ) . '</label> ';
		echo '<select id="' . esc_attr( $base . '-article' ) . '" name="' . esc_attr( $name . '[article]' ) . '" data-gg-wording-article data-gg-wording-article-registered="' . esc_attr( (string) $def['article'] ) . '">';
		/* translators: %s: the article chosen automatically, "a" or "an". */
		echo '<option value="">' . esc_html( sprintf( __( 'Automatic (%s)', 'gather-grove-core' ), $auto ) ) . '</option>';
		foreach ( Vocabulary::ARTICLES as $option ) {
			echo '<option value="' . esc_attr( $option ) . '"' . ( $option === $article ? ' selected="selected"' : '' ) . '>' . esc_html( $option ) . '</option>';
		}
		echo '</select> <span class="description">' . esc_html__( 'For words like “hour” (an) or “university” (a).', 'gather-grove-core' ) . '</span></p>';

		echo '</details>';
	}

	/**
	 * One sentence field.
	 *
	 * @param string               $id     Sentence id.
	 * @param array<string, mixed> $def    Normalized definition.
	 * @param array<string, mixed> $stored Stored sentences.
	 */
	private static function render_sentence( string $id, array $def, array $stored ): void {
		$field   = 'gg-wording-sentence-' . $id . '-field';
		$name    = 'gg_wording[sentences][' . $id . ']';
		$value   = (string) ( $stored[ $id ] ?? '' );
		$changed = '' !== $value;

		echo '<tr id="' . esc_attr( 'gg-wording-sentence-' . $id ) . '" class="gg-wording__row gg-wording__row--sentence">';

		echo '<th scope="row"><label for="' . esc_attr( $field ) . '">' . esc_html( (string) $def['label'] ) . '</label>';
		if ( $changed ) {
			echo ' <span class="gg-wording__changed">' . esc_html__( 'Changed', 'gather-grove-core' ) . '</span>';
		}
		if ( '' !== (string) $def['description'] ) {
			echo '<p class="description gg-wording__where">' . esc_html( (string) $def['description'] ) . '</p>';
		}
		echo '</th><td>';

		if ( $def['multiline'] ) {
			echo '<textarea id="' . esc_attr( $field ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text" maxlength="' . esc_attr( (string) $def['max_length'] ) . '" placeholder="' . esc_attr( (string) $def['default'] ) . '">' . esc_textarea( $value ) . '</textarea>';
		} else {
			echo '<input type="text" id="' . esc_attr( $field ) . '" name="' . esc_attr( $name ) . '" class="large-text" maxlength="' . esc_attr( (string) $def['max_length'] ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( (string) $def['default'] ) . '" />';
		}

		if ( array() !== $def['tokens'] ) {
			echo '<p class="description gg-wording__tokens">' . esc_html__( 'You can use:', 'gather-grove-core' ) . ' ';
			$first = true;
			foreach ( $def['tokens'] as $token => $token_description ) {
				echo $first ? '' : ' · ';
				echo '<code>' . esc_html( '{' . $token . '}' ) . '</code>';
				if ( '' !== $token_description ) {
					echo ' ' . esc_html( $token_description );
				}
				$first = false;
			}
			echo '</p>';
		}

		if ( $changed ) {
			self::reset_button( 'sentence:' . $id );
		}

		echo '</td></tr>';
	}

	/**
	 * A labelled single-line text input.
	 *
	 * @param string                $id          Element id.
	 * @param string                $name        Field name.
	 * @param string                $label       Visible label.
	 * @param string                $value       Stored value.
	 * @param string                $placeholder What applies when left blank.
	 * @param int                   $max         Max length.
	 * @param array<string, string> $data        `data-*` attributes (name => value) for the preview script.
	 */
	private static function text_input( string $id, string $name, string $label, string $value, string $placeholder, int $max, array $data = array() ): void {
		echo '<p class="gg-wording__field">';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '" maxlength="' . esc_attr( (string) $max ) . '" class="regular-text" autocomplete="off"';
		foreach ( $data as $attr => $attr_value ) {
			echo ' ' . esc_attr( $attr ) . ( '' === $attr_value ? '' : '="' . esc_attr( $attr_value ) . '"' );
		}
		echo ' /></p>';
	}

	private static function save_button(): void {
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Save wording', 'gather-grove-core' ) . '</button>';
	}

	/**
	 * A per-field reset button.
	 *
	 * @param string $target `term:{key}` or `sentence:{id}`.
	 */
	private static function reset_button( string $target ): void {
		echo '<p class="gg-wording__reset-wrap"><button type="submit" class="button-link gg-wording__reset" name="gg_wording_reset" value="' . esc_attr( $target ) . '">'
			. esc_html__( 'Reset to default', 'gather-grove-core' )
			. '</button></p>';
	}

	/**
	 * A new, empty group.
	 *
	 * @param string $plugin Registrant slug.
	 * @return array{label:string, terms:array<string, array<string, mixed>>, sentences:array<string, array<string, mixed>>}
	 */
	private static function empty_group( string $plugin ): array {
		return array(
			'label'     => self::group_label( $plugin ),
			'terms'     => array(),
			'sentences' => array(),
		);
	}

	/**
	 * Whether an admin hook suffix / screen id is this page's, under any parent.
	 *
	 * @param string $hook Hook suffix or screen id.
	 */
	private static function is_wording_hook( string $hook ): bool {
		$suffix = '_page_' . self::SLUG;

		return '' !== $hook && substr( $hook, -strlen( $suffix ) ) === $suffix;
	}
}
