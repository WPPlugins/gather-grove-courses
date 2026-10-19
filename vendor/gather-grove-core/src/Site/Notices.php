<?php
/**
 * The site-identity admin notices and their two admin-post handlers.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Site;

defined( 'ABSPATH' ) || exit;

/**
 * What a site manager sees (docs/site-identity-spec-draft.md §2, §3.2).
 *
 * - **Keys changed** — on every admin screen, NOT dismissible, until the keys
 *   match again or someone clicks "I've reconnected everything".
 * - **Copy mode** — the two-button question ("This is the live site now" /
 *   "This is a copy, keep it paused"); once answered "copy", a one-line banner
 *   with a "Change" button that brings the question back.
 * - **Moved** (0.85.0) — after "This is the live site now" at a new address:
 *   what each plugin re-pointed, what failed and what needs a person
 *   ({@see Identity::FILTER_URL_DEPENDENTS}), until "Got it".
 *
 * Both are shown only to `manage_options` users, and both handlers check a
 * nonce and `manage_options`.
 *
 * @since 0.81.0
 */
final class Notices {

	public const CAPABILITY = 'manage_options';

	/** The admin-post action for the copy-mode decision. */
	public const ACTION_IDENTITY = 'gather_grove_site_identity';

	/** The copy-mode handler's decision for the move report's "Got it". */
	public const DECISION_MOVE_READ = 'move_read';

	/** The admin-post action for "I've reconnected everything". */
	public const ACTION_KEYS = 'gather_grove_site_keys';

	private function __construct() {}

	/**
	 * Wire the notices, the handlers, and the checks they read.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'admin_notices', array( self::class, 'render' ), 5, 0 );
		add_action( 'admin_post_' . self::ACTION_IDENTITY, array( self::class, 'handle_identity' ), 10, 0 );
		add_action( 'admin_post_' . self::ACTION_KEYS, array( self::class, 'handle_keys' ), 10, 0 );
	}

	/**
	 * `admin_notices`: whichever notices apply.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$changed = KeyCanary::changed();
		if ( null !== $changed ) {
			self::render_keys( (array) ( $changed['names'] ?? array() ) );
		}

		if ( Identity::is_copy() ) {
			self::render_copy();
		} elseif ( null !== Identity::moved() ) {
			self::render_moved( (array) Identity::moved() );
		}
	}

	/**
	 * The sentence that says why a site is in copy mode (notice and email).
	 *
	 * @param string $canonical The confirmed address.
	 * @param string $current   The current address.
	 * @param string $why       An Identity::WHY_* reason.
	 * @return string Plain text (escape at output).
	 */
	public static function reason_sentence( string $canonical, string $current, string $why ): string {
		if ( Identity::WHY_CONSTANT === $why ) {
			return __( 'GATHER_GROVE_SITE_LIVE is set to false in wp-config.php.', 'gather-grove-core' );
		}

		if ( Identity::WHY_ENVIRONMENT === $why ) {
			return sprintf(
				/* translators: %s: the WordPress environment type, e.g. "staging". */
				__( 'WordPress reports this as a %s site.', 'gather-grove-core' ),
				function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : ''
			);
		}

		return sprintf(
			/* translators: 1: the address the site used to be at, 2: the address it is at now. */
			__( 'It used to be at %1$s and is now at %2$s.', 'gather-grove-core' ),
			$canonical,
			$current
		);
	}

	/**
	 * The keys-changed notice.
	 *
	 * @param string[] $names The constants that changed.
	 * @return void
	 */
	private static function render_keys( array $names ): void {
		echo '<div class="notice notice-error gg-site-keys"><p><strong>';
		echo esc_html__( 'This site’s security keys changed.', 'gather-grove-core' );
		echo '</strong> ';
		echo esc_html__( 'Anything Gather Grove encrypted with the old keys can’t be read any more:', 'gather-grove-core' );
		echo '</p><ul class="ul-disc">';

		foreach ( KeyCanary::dependents( $names ) as $row ) {
			echo '<li>' . esc_html( $row['label'] );
			if ( '' !== $row['fix_url'] ) {
				echo ' &middot; <a href="' . esc_url( $row['fix_url'] ) . '">' . esc_html__( 'Reconnect', 'gather-grove-core' ) . '</a>';
			}
			echo '</li>';
		}
		echo '<li>' . esc_html__( 'Anything else a Gather Grove plugin connected or encrypted before the change.', 'gather-grove-core' ) . '</li>';
		echo '</ul><p>';

		echo esc_html__( 'If you moved hosts, the fix is to copy the old keys into wp-config.php (from the old host’s wp-config.php). The list will clear by itself. If the change was on purpose, reconnect each item, then click “I’ve reconnected everything”.', 'gather-grove-core' );
		echo '</p><p class="description">';
		echo esc_html(
			sprintf(
				/* translators: %s: comma-separated wp-config.php constant names, e.g. "AUTH_KEY, NONCE_SALT". */
				__( 'Changed: %s', 'gather-grove-core' ),
				implode( ', ', array_map( 'strval', $names ) )
			)
		);
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_KEYS ) . '" />';
		wp_nonce_field( self::ACTION_KEYS );
		echo '<button type="submit" class="button">' . esc_html__( 'I’ve reconnected everything', 'gather-grove-core' ) . '</button>';
		echo '</p></form></div>';
	}

	/**
	 * The copy-mode notice: the question, or the banner once answered.
	 *
	 * @return void
	 */
	private static function render_copy(): void {
		$canonical = Identity::canonical_home();
		$current   = Identity::current_home();
		$why       = Identity::why();

		if ( ! Identity::forced() && Identity::DECISION_COPY === Identity::decision() ) {
			echo '<div class="notice notice-info gg-site-copy-banner"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: the live site's address. */
					__( 'Copy of %s — automatic jobs paused.', 'gather-grove-core' ),
					$canonical
				)
			);
			echo ' ';
			self::identity_fields();
			echo '<button type="submit" name="decision" value="reset" class="button-link">' . esc_html__( 'Change', 'gather-grove-core' ) . '</button>';
			echo '</p></form></div>';
			return;
		}

		echo '<div class="notice notice-warning gg-site-copy"><p><strong>';
		echo esc_html__( 'Gather Grove paused automatic jobs on this site.', 'gather-grove-core' );
		echo '</strong> ';
		echo esc_html( self::reason_sentence( $canonical, $current, $why ) );
		echo ' ';
		echo esc_html__( 'Until you say which this is, scheduled emails, reminders, renewals, late fees and syncs are on hold. Anything you do by hand still works.', 'gather-grove-core' );
		echo '</p>';

		if ( Identity::forced() ) {
			echo '<p>' . esc_html__( 'Remove the constant, or set it to true, when this is the live site.', 'gather-grove-core' ) . '</p></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		self::identity_fields();
		echo '<button type="submit" name="decision" value="' . esc_attr( Identity::DECISION_LIVE ) . '" class="button button-primary">' . esc_html__( 'This is the live site now', 'gather-grove-core' ) . '</button> ';
		echo '<button type="submit" name="decision" value="' . esc_attr( Identity::DECISION_COPY ) . '" class="button">' . esc_html__( 'This is a copy, keep it paused', 'gather-grove-core' ) . '</button>';
		echo '</p></form></div>';
	}

	/**
	 * The move report: one line per thing a plugin re-pointed (or could not).
	 *
	 * @param array{old: string, new: string, at: string} $moved The move.
	 * @return void
	 */
	private static function render_moved( array $moved ): void {
		$rows   = Identity::url_dependents();
		$all_ok = array() === array_filter( $rows, static fn( array $row ): bool => Identity::STATUS_DONE !== $row['status'] );

		echo '<div class="notice ' . ( $all_ok ? 'notice-success' : 'notice-warning' ) . ' gg-site-moved"><p><strong>';
		echo esc_html(
			sprintf(
				/* translators: 1: the site's old address, 2: its new address. */
				__( 'This site moved from %1$s to %2$s.', 'gather-grove-core' ),
				(string) $moved['old'],
				(string) $moved['new']
			)
		);
		echo '</strong> ';

		if ( array() === $rows ) {
			echo esc_html__( 'Nothing Gather Grove connected to an outside service needed changing.', 'gather-grove-core' );
			echo '</p>';
		} else {
			echo esc_html__( 'Here’s what Gather Grove updated:', 'gather-grove-core' );
			echo '</p><ul class="ul-disc">';
			foreach ( $rows as $row ) {
				echo '<li>';
				if ( Identity::STATUS_DONE === $row['status'] ) {
					echo esc_html__( 'Done:', 'gather-grove-core' );
				} elseif ( Identity::STATUS_FAILED === $row['status'] ) {
					echo '<strong>' . esc_html__( 'Didn’t work:', 'gather-grove-core' ) . '</strong>';
				} else {
					echo '<strong>' . esc_html__( 'Needs you:', 'gather-grove-core' ) . '</strong>';
				}
				echo ' ' . esc_html( $row['label'] );
				if ( '' !== $row['detail'] ) {
					echo ' &mdash; ' . esc_html( $row['detail'] );
				}
				if ( '' !== $row['fix_url'] && Identity::STATUS_DONE !== $row['status'] ) {
					echo ' &middot; <a href="' . esc_url( $row['fix_url'] ) . '">' . esc_html__( 'Fix it', 'gather-grove-core' ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		echo '<p class="description">' . esc_html__( 'Anything outside Gather Grove that calls the old address (Zapier or Make, calendar subscriptions, links in old emails) has to be changed there.', 'gather-grove-core' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		self::identity_fields();
		echo '<button type="submit" name="decision" value="' . esc_attr( self::DECISION_MOVE_READ ) . '" class="button">' . esc_html__( 'Got it', 'gather-grove-core' ) . '</button>';
		echo '</p></form></div>';
	}

	/**
	 * The hidden fields both copy-mode forms post.
	 *
	 * @return void
	 */
	private static function identity_fields(): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_IDENTITY ) . '" />';
		wp_nonce_field( self::ACTION_IDENTITY );
	}

	/**
	 * Admin-post: the copy-mode decision (`live`, `copy` or `reset`), or the
	 * move report's "Got it".
	 *
	 * @param callable|null $finish Test seam: receives the redirect URL instead
	 *                              of redirecting and exiting.
	 * @return void
	 */
	public static function handle_identity( $finish = null ): void {
		check_admin_referer( self::ACTION_IDENTITY );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'gather-grove-core' ), '', array( 'response' => 403 ) );
		}

		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';

		if ( Identity::DECISION_LIVE === $decision ) {
			Identity::confirm_live();
		} elseif ( Identity::DECISION_COPY === $decision ) {
			Identity::mark_copy();
		} elseif ( 'reset' === $decision ) {
			Identity::reset_decision();
		} elseif ( self::DECISION_MOVE_READ === $decision ) {
			Identity::acknowledge_move();
		}

		self::finish( $finish );
	}

	/**
	 * Admin-post: "I've reconnected everything" — take the current keys as
	 * the baseline.
	 *
	 * @param callable|null $finish Test seam (see handle_identity()).
	 * @return void
	 */
	public static function handle_keys( $finish = null ): void {
		check_admin_referer( self::ACTION_KEYS );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'gather-grove-core' ), '', array( 'response' => 403 ) );
		}

		( new KeyCanary() )->rebaseline();

		self::finish( $finish );
	}

	/**
	 * Back to where the person was.
	 *
	 * @param callable|null $finish Test seam.
	 * @return void
	 */
	private static function finish( $finish ): void {
		$back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
		$url  = is_string( $back ) && '' !== $back ? $back : admin_url();

		if ( is_callable( $finish ) ) {
			$finish( $url );
			return;
		}

		wp_safe_redirect( $url );
		exit;
	}
}
