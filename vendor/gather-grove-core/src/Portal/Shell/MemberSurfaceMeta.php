<?php
/**
 * Portal Shell — the studio's own pages, marked as members' area.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * A checkbox on the page editor: **"This page is part of the members' area."**
 *
 * Spec §7.3, and the last thing the R-arc left open.
 *
 * ## Why a checkbox and not a heuristic
 *
 * The boundary is a **manifest, not a heuristic** ({@see MemberSurface}) —
 * registered sections cover the pages GG plugins know about. A page a studio
 * assembled themselves out of a GG widget, a members-only shortcode and their
 * own layout is a member surface *by intent* and registers nothing.
 *
 * ⚠ The tempting fix is to sniff the content for GG blocks or shortcodes. It
 * would guess wrong in **both directions**: it would claim a marketing page that
 * happens to show a class list, and miss a members page whose GG content sits
 * inside a template part or a reusable block. Guessing wrong toward "claim" is
 * the expensive one — that is a studio's own page getting our chrome.
 *
 * **So the studio says so.** One checkbox, in the place they are already
 * standing when they build the page.
 *
 * ## 🔑 Marking a page adds it to the boundary, not to any section
 *
 * A declared page is a member surface that belongs to **no container** — so the
 * dock appears, the body class appears, and the contextual slot correctly finds
 * nothing to switch within. That falls out of the shapes rather than needing a
 * rule: `is_current()` is true, `current()` is null.
 *
 * ## Where this sits in core
 *
 * Core owns the boundary, so core owns the way to extend it — and this is admin
 * furniture, not a member-facing screen, so it does not touch §9.4's *"core
 * collects them; it does not own a screen"*. {@see NavMenu} already adds a
 * metabox to Appearance → Menus on exactly this reasoning.
 */
final class MemberSurfaceMeta {

	/** Metabox id, and the nonce action it signs. */
	private const BOX_ID = 'gg-portal-member-surface';

	/**
	 * Static host — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'add_meta_boxes', [ self::class, 'add_meta_box' ] );
		add_action( 'save_post', [ self::class, 'save' ], 10, 2 );
	}

	/**
	 * Which post types may be marked.
	 *
	 * Pages by default, because that is what a studio builds a members' area
	 * out of. Filterable rather than "every public type": offering the checkbox
	 * on posts and products would put a members-area question in front of
	 * people writing a blog post, which is noise for everyone it does not help.
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		/**
		 * Post types offered the members'-area checkbox.
		 *
		 * @param list<string> $types Defaults to `page`.
		 */
		$types = apply_filters( 'gather_grove/portal/member_surface_post_types', [ 'page' ] );

		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : [ 'page' ];
	}

	public static function add_meta_box(): void {
		add_meta_box(
			self::BOX_ID,
			__( 'Gather Grove', 'gather-grove-core' ),
			[ self::class, 'render' ],
			self::post_types(),
			'side',
			'default'
		);
	}

	/**
	 * @param \WP_Post $post The post being edited.
	 */
	public static function render( $post ): void {
		$checked = is_object( $post )
			&& '1' === (string) get_post_meta( (int) $post->ID, Contract::META_MEMBER_SURFACE, true );

		wp_nonce_field( self::BOX_ID, self::BOX_ID . '-nonce' );

		echo '<p><label>';
		echo '<input type="checkbox" name="' . esc_attr( self::BOX_ID ) . '" value="1" ' . checked( $checked, true, false ) . '> ';
		echo esc_html__( 'This page is part of the members\' area', 'gather-grove-core' );
		echo '</label></p>';

		echo '<p class="description">'
			. esc_html__( 'Tick this for a page you built yourself that members use once they are signed in — an account page, a members\' hub, a page holding a Gather Grove widget. Gather Grove already knows about the pages it created; this is how you tell it about yours.', 'gather-grove-core' )
			. '</p>';

		echo '<p class="description">'
			. esc_html__( 'It changes nothing for signed-out visitors, and nothing on your ordinary pages.', 'gather-grove-core' )
			. '</p>';
	}

	/**
	 * Persist the checkbox.
	 *
	 * ⚠ Every guard here is load-bearing, and the order matters. An autosave or
	 * a revision arrives with no metabox fields at all, so saving on one would
	 * read "unchecked" and silently clear a studio's mark — the kind of loss
	 * nobody reports as a bug because it looks like they never set it.
	 *
	 * @param int      $post_id The post being saved.
	 * @param \WP_Post $post    The post object.
	 */
	public static function save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
			return;
		}

		// The metabox was not on this screen, so this save says nothing about
		// the mark either way. Bailing is what protects a REST or quick-edit
		// save from clearing it.
		if ( ! isset( $_POST[ self::BOX_ID . '-nonce' ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::BOX_ID . '-nonce' ] ) );
		if ( ! wp_verify_nonce( $nonce, self::BOX_ID ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( is_object( $post ) && ! in_array( (string) $post->post_type, self::post_types(), true ) ) {
			return;
		}

		if ( isset( $_POST[ self::BOX_ID ] ) ) {
			update_post_meta( $post_id, Contract::META_MEMBER_SURFACE, '1' );

			return;
		}

		// Unticked: remove rather than store '0'. The boundary asks whether the
		// mark is there, so an absent row and a falsy one mean the same thing —
		// and one of them leaves no litter behind.
		delete_post_meta( $post_id, Contract::META_MEMBER_SURFACE );
	}
}
