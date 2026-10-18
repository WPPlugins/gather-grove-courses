<?php
/**
 * Portal Shell — sections as nav-menu items.
 *
 * @package GatherGrove\Core\Portal\Shell
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Portal\Shell;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a studio place Community / Classroom / Schedule / Account in **their own
 * nav menu**, from Appearance → Menus, like any other item.
 *
 * Tier 1 of `seamless-integration.md` — *adopted*, the step between "Gather
 * Grove ships its own strip" and "there is no GG chrome at all". Slice **S2**,
 * unblocked once P4 settled what the sections are: there is no point inviting
 * studios to adopt a menu that then changes underneath them.
 *
 * ## 🔑 A registered item TYPE, not injected items
 *
 * The spec offered two seams and preferred this one, because it is *"the more
 * respectful of the two: the studio places them, names them, orders them."*
 * `wp_nav_menu_items` would have let us push items into a menu we do not own,
 * on our terms, in our order. This instead adds a box to Appearance → Menus and
 * then gets out of the way.
 *
 * So the division is exact, and it is the same one the whole shell runs on:
 *
 * | the studio owns | Gather Grove owns |
 * |---|---|
 * | whether it is in the menu at all | where the link points |
 * | its label — rename it "The Grove" | whether the section still exists |
 * | its position, parent, CSS classes | who can see it |
 *
 * **Renaming is free**, and that is not an accident of the design — it is the
 * point. WordPress stores the studio's title on the menu item; we only supply
 * one when they have not.
 *
 * ## 🔑 Why a type rather than a plain link
 *
 * A studio *could* add a custom link by hand today. It would be wrong within a
 * month: a section's URL comes from a setting (`general.schedule_page_url` and
 * friends), so the moment a studio moves their Schedule page, a hand-made link
 * 404s and nobody finds out until a member complains.
 *
 * A typed item **resolves at render time**, so it cannot go stale — and when a
 * section stops resolving entirely (the studio cleared the setting, or
 * deactivated the plugin that registered it) the item marks itself
 * `_invalid` and WordPress drops it. **A menu that quietly heals is worth more
 * than one that quietly rots.**
 *
 * ## ⚠ Viewer-scoped, deliberately
 *
 * Sections are viewer-scoped throughout the contract, and these items inherit
 * that: a logged-out visitor sees no Community item, because there is nothing
 * behind it for them but a sign-in wall. A studio who wants to *advertise* the
 * community to visitors wants a page link, not a section — and can still add
 * one by hand. This item type is the one that knows who is looking.
 */
final class NavMenu {

	/** `_menu_item_type` for a section item. */
	public const ITEM_TYPE = 'gg_section';

	/** Screen the metabox is added to. */
	private const SCREEN = 'nav-menus';

	/**
	 * Static host — never instantiated.
	 */
	private function __construct() {
	}

	public static function register_hooks(): void {
		add_action( 'admin_head-nav-menus.php', [ self::class, 'add_meta_box' ] );
		add_filter( 'wp_setup_nav_menu_item', [ self::class, 'hydrate' ] );
	}

	public static function add_meta_box(): void {
		add_meta_box(
			'gg-portal-sections',
			__( 'Gather Grove', 'gather-grove-core' ),
			[ self::class, 'render_meta_box' ],
			self::SCREEN,
			'side'
		);
	}

	/**
	 * The Appearance → Menus box.
	 *
	 * Markup follows WordPress's own nav-menu metabox contract to the letter —
	 * `categorychecklist` + `menu-item[...]` field names + a
	 * `submit-add-to-menu` button — because `nav-menu.js` reads those names
	 * directly. This is a case where matching core's shape IS the integration;
	 * a tidier structure of our own would simply not submit.
	 */
	public static function render_meta_box(): void {
		$sections = self::placeable();

		if ( [] === $sections ) {
			echo '<p class="description">'
				. esc_html__( 'No Gather Grove sections are available yet. A section appears here once the page it points at has been set.', 'gather-grove-core' )
				. '</p>';

			return;
		}

		echo '<div id="gg-portal-sections" class="posttypediv">';
		echo '<div class="tabs-panel tabs-panel-active">';
		echo '<ul class="categorychecklist form-no-clear">';

		foreach ( $sections as $section ) {
			$id = (string) $section['id'];

			printf(
				'<li><label class="menu-item-title">'
					. '<input type="checkbox" class="menu-item-checkbox" name="menu-item[%1$s][menu-item-object-id]" value="-1"> %2$s'
					. '</label>'
					. '<input type="hidden" class="menu-item-type" name="menu-item[%1$s][menu-item-type]" value="%3$s">'
					. '<input type="hidden" class="menu-item-object" name="menu-item[%1$s][menu-item-object]" value="%1$s">'
					. '<input type="hidden" class="menu-item-title" name="menu-item[%1$s][menu-item-title]" value="%4$s">'
					. '</li>',
				esc_attr( $id ),
				esc_html( (string) $section['label'] ),
				esc_attr( self::ITEM_TYPE ),
				esc_attr( (string) $section['label'] )
			);
		}

		echo '</ul></div>';
		echo '<p class="button-controls">'
			. '<span class="add-to-menu">'
			. '<input type="submit" class="button-secondary submit-add-to-menu right" value="' . esc_attr__( 'Add to Menu', 'gather-grove-core' ) . '" name="add-gg-portal-section">'
			. '<span class="spinner"></span>'
			. '</span></p>';
		echo '</div>';
	}

	/**
	 * Give a stored section item its live URL, title and label.
	 *
	 * @param object $item A `WP_Post` decorated as a nav-menu item.
	 * @return object
	 */
	public static function hydrate( $item ) {
		if ( ! is_object( $item ) || self::ITEM_TYPE !== ( $item->type ?? '' ) ) {
			return $item;
		}

		// Shown beside the item in Appearance → Menus, where "Custom Link"
		// would otherwise be the only clue about what a studio is looking at.
		$item->type_label = __( 'Gather Grove', 'gather-grove-core' );

		$section = self::resolve_one( (string) ( $item->object ?? '' ) );

		if ( null === $section ) {
			// The studio cleared the setting, or the plugin that registered
			// this section is gone. WordPress drops `_invalid` items from the
			// front end and flags them in the admin, which is exactly the
			// behaviour a broken link deserves.
			$item->_invalid = true;

			return $item;
		}

		$item->url = (string) $section['url'];

		// The studio's own title always wins. WordPress stores it on the item
		// the moment they edit it, so an empty title means they never did.
		if ( '' === (string) ( $item->title ?? '' ) ) {
			$item->title = (string) $section['label'];
		}

		return $item;
	}

	/**
	 * Sections that can be placed, for the admin picker.
	 *
	 * Resolved for **every role and merged**, because the studio placing the
	 * menu is not necessarily the audience for it — an owner who does not teach
	 * should still be able to put "My Classes" in a menu for the people who do,
	 * and "Front Desk" in one for the people at the desk (0.78.0).
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function placeable(): array {
		$viewer_id = get_current_user_id();
		if ( $viewer_id <= 0 ) {
			return [];
		}

		$merged = [];
		foreach ( Contract::VALID_ROLES as $role ) {
			foreach ( Sections::for_surface( Contract::SURFACE_BAR, [], [ 'viewer_id' => $viewer_id, 'role' => $role ] ) as $section ) {
				$merged[ (string) $section['id'] ] ??= $section;
			}
		}

		return array_values( $merged );
	}

	/**
	 * One section by id for the CURRENT viewer, or null.
	 *
	 * The viewer lookup, the `viewer_role` filter and the memo all moved to
	 * {@see Sections::for_current_viewer()} at 0.33.0, when `MemberSurface`
	 * became the second core caller needing exactly the same three steps. The
	 * memo still matters here for the reason it always did:
	 * `wp_setup_nav_menu_item` fires once per item, and a menu with four
	 * sections in it would otherwise run every sibling's filter four times.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function resolve_one( string $id ): ?array {
		if ( '' === $id ) {
			return null;
		}

		// In wp-admin the menu is being EDITED, not walked: an owner placing
		// "My Students" for their instructors would otherwise see it stamped
		// _invalid in Appearance → Menus because the owner is not one. So the
		// admin resolves against everything {@see placeable()} offers — the
		// same merged list the picker showed — and only the front end (where
		// the URL is for the person looking) resolves by their own role.
		$pool = function_exists( 'is_admin' ) && is_admin()
			? self::placeable_memo()
			: Sections::for_current_viewer( Contract::SURFACE_BAR );

		foreach ( $pool as $section ) {
			if ( $id === (string) $section['id'] ) {
				return $section;
			}
		}

		return null;
	}

	/**
	 * Memo of the merged member+instructor list, one resolution per request.
	 *
	 * @var list<array<string, mixed>>|null
	 */
	private static $placeable = null;

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function placeable_memo(): array {
		if ( null === self::$placeable ) {
			self::$placeable = self::placeable();
		}

		return self::$placeable;
	}

	/**
	 * Drop the memo — for tests, and for anything that changes who is looking
	 * mid-request.
	 *
	 * Kept as its own name rather than pointed at {@see Sections::flush()}:
	 * this one is vendored into every sibling, and a public method that has
	 * been callable since 0.30.0 is cheaper to forward than to retire.
	 */
	public static function flush(): void {
		self::$placeable = null;
		Sections::flush();
	}
}
