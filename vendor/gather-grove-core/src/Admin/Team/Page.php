<?php
/**
 * Gather Grove → Team: who on the staff can do what (team-and-roles spec §4,
 * milestones T1 + T2).
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Team;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Admin\Shell\Menu;

/**
 * The roster of everyone holding a staff role, each row a set of role
 * CHECKBOXES (spec §5 — never a dropdown), plus "Add a team member" for an
 * account that already exists (a member who starts working the desk).
 *
 * Core chrome, not a registered module (§10 Q1): Menu adds it under the
 * Gather Grove parent; with no parent (a single-plugin install) it sits under
 * Users, so a Booking-only studio can still give someone a role.
 *
 * Every write is an admin-post action: nonce, then the capability re-checked
 * in the handler (§6.6), then RoleService and its guards.
 */
final class Page {

	public const SLUG          = 'gather-grove-team';
	public const ACTION_SAVE   = 'gather_grove_team_save';
	public const ACTION_ADD    = 'gather_grove_team_add';
	private const NONCE_SAVE   = 'gather_grove_team_save';
	private const NONCE_ADD    = 'gather_grove_team_add';
	private const ROSTER_LIMIT = 300;

	public static function register_hooks(): void {
		add_action( 'admin_post_' . self::ACTION_SAVE, [ self::class, 'handle_save' ] );
		add_action( 'admin_post_' . self::ACTION_ADD, [ self::class, 'handle_add' ] );
		add_action( 'admin_menu', [ self::class, 'add_fallback_page' ], 99 );
	}

	/**
	 * With no Gather Grove parent menu, Team lives under Users.
	 */
	public static function add_fallback_page(): void {
		if ( [] === RoleRegistry::assignable() || ! current_user_can( Capability::CAP ) ) {
			return;
		}
		global $submenu;
		if ( isset( $submenu[ Menu::PARENT_SLUG ] ) ) {
			return;
		}
		add_users_page(
			__( 'Gather Grove Team', 'gather-grove-core' ),
			__( 'Gather Grove Team', 'gather-grove-core' ),
			Capability::CAP,
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	public static function url( array $args = [] ): string {
		global $submenu;
		$base = isset( $submenu[ Menu::PARENT_SLUG ] ) ? admin_url( 'admin.php' ) : admin_url( 'users.php' );
		return add_query_arg( [ 'page' => self::SLUG ] + $args, $base );
	}

	public static function render(): void {
		if ( ! current_user_can( Capability::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the team.', 'gather-grove-core' ) );
		}

		$assignable = RoleRegistry::assignable();
		$service    = new RoleService();

		echo '<div class="wrap gg-shell-page gg-shell-team">';
		printf( '<h1>%s</h1>', esc_html__( 'Team', 'gather-grove-core' ) );
		printf(
			'<p class="gg-shell-page__intro">%s</p>',
			esc_html__( 'Who on your staff can do what. Tick the roles each person should have — someone can hold several (an instructor who also works the front desk). Roles from other plugins are shown but never changed here.', 'gather-grove-core' )
		);

		self::render_notice();

		if ( [] === $assignable ) {
			printf( '<p>%s</p></div>', esc_html__( 'No Gather Grove plugin that defines staff roles is active.', 'gather-grove-core' ) );
			return;
		}

		self::render_add_form( $assignable );

		$staff = RoleRegistry::staff_slugs( $assignable );
		$users = [] === $staff ? [] : get_users( [
			'role__in' => $staff,
			'orderby'  => 'display_name',
			'order'    => 'ASC',
			'number'   => self::ROSTER_LIMIT,
		] );

		echo '<table class="widefat striped gg-shell-team__table"><thead><tr>';
		printf( '<th scope="col">%s</th>', esc_html__( 'Person', 'gather-grove-core' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Roles', 'gather-grove-core' ) );
		printf( '<th scope="col">%s</th>', esc_html__( 'Can do', 'gather-grove-core' ) );
		echo '</tr></thead><tbody>';

		foreach ( $users as $user ) {
			self::render_row( $user, $assignable, $service->can_edit( (int) $user->ID ) );
		}
		if ( [] === $users ) {
			printf( '<tr><td colspan="3">%s</td></tr>', esc_html__( 'No one holds a staff role yet. Add someone above.', 'gather-grove-core' ) );
		}

		echo '</tbody></table></div>';
	}

	/**
	 * @param array<string, array{label: string, staff: bool, describes: string}> $assignable
	 */
	private static function render_row( \WP_User $user, array $assignable, bool $editable ): void {
		$roles  = (array) $user->roles;
		$form   = 'gg-team-' . (int) $user->ID;
		$others = array_diff( $roles, array_keys( $assignable ) );
		$does   = [];
		foreach ( $roles as $slug ) {
			if ( isset( $assignable[ $slug ] ) && '' !== $assignable[ $slug ]['describes'] ) {
				$does[] = $assignable[ $slug ]['describes'];
			}
		}

		echo '<tr>';

		echo '<td>';
		printf( '<strong>%s</strong><br><span class="description">%s</span>', esc_html( $user->display_name ), esc_html( $user->user_email ) );
		printf( '<br><a href="%s">%s</a>', esc_url( get_edit_user_link( (int) $user->ID ) ), esc_html__( 'Profile', 'gather-grove-core' ) );
		echo '</td>';

		echo '<td>';
		if ( $editable ) {
			printf( '<form id="%s" method="post" action="%s">', esc_attr( $form ), esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION_SAVE ) );
			printf( '<input type="hidden" name="user_id" value="%d">', (int) $user->ID );
			// Marks the field as submitted even when every box is unticked.
			echo '<input type="hidden" name="roles[]" value="">';
			wp_nonce_field( self::NONCE_SAVE . '_' . (int) $user->ID );
		}
		echo '<fieldset><legend class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: person's name */ __( 'Roles for %s', 'gather-grove-core' ), $user->display_name ) ) . '</legend>';
		foreach ( $assignable as $slug => $meta ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="roles[]" value="%s"%s%s> %s</label>',
				esc_attr( $slug ),
				checked( in_array( $slug, $roles, true ), true, false ),
				disabled( ! $editable, true, false ),
				esc_html( $meta['label'] )
			);
		}
		echo '</fieldset>';
		if ( [] !== $others ) {
			printf(
				'<p class="description">%s %s</p>',
				esc_html__( 'Also:', 'gather-grove-core' ),
				esc_html( implode( ', ', array_map( [ self::class, 'role_name' ], $others ) ) )
			);
		}
		if ( $editable ) {
			printf( '<button type="submit" class="button">%s</button></form>', esc_html__( 'Save', 'gather-grove-core' ) );
		} else {
			printf(
				'<p class="description">%s <a href="%s">%s</a></p>',
				esc_html__( 'Site administrator — change their roles in WordPress.', 'gather-grove-core' ),
				esc_url( get_edit_user_link( (int) $user->ID ) ),
				esc_html__( 'Edit user', 'gather-grove-core' )
			);
		}
		echo '</td>';

		printf( '<td>%s</td>', esc_html( implode( ' · ', $does ) ) );

		echo '</tr>';
	}

	/**
	 * @param array<string, array{label: string, staff: bool, describes: string}> $assignable
	 */
	private static function render_add_form( array $assignable ): void {
		echo '<div class="gg-shell-card gg-shell-team__add">';
		printf( '<h2 class="gg-shell-card__title">%s</h2>', esc_html__( 'Add a team member', 'gather-grove-core' ) );
		printf( '<p class="description">%s</p>', esc_html__( 'For someone who already has an account here — a member who starts working the desk, say. New to the site? Add them under Users → Add New first.', 'gather-grove-core' ) );
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION_ADD ) );
		wp_nonce_field( self::NONCE_ADD );
		printf( '<label for="gg-team-email">%s</label> ', esc_html__( 'Their email', 'gather-grove-core' ) );
		echo '<input type="email" id="gg-team-email" name="email" required class="regular-text"> ';
		printf( '<label for="gg-team-role">%s</label> ', esc_html__( 'Role', 'gather-grove-core' ) );
		echo '<select id="gg-team-role" name="role">';
		foreach ( $assignable as $slug => $meta ) {
			if ( ! empty( $meta['staff'] ) ) {
				printf( '<option value="%s">%s</option>', esc_attr( $slug ), esc_html( $meta['label'] ) );
			}
		}
		echo '</select> ';
		printf( '<button type="submit" class="button button-primary">%s</button>', esc_html__( 'Add', 'gather-grove-core' ) );
		echo '</form></div>';
	}

	private static function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only; the write was nonce-checked.
		$done = isset( $_GET['gg_team'] ) ? sanitize_key( wp_unslash( $_GET['gg_team'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$messages = [
			'saved'        => [ 'success', __( 'Roles saved.', 'gather-grove-core' ) ],
			'added'        => [ 'success', __( 'Added to the team.', 'gather-grove-core' ) ],
			'unchanged'    => [ 'info', __( 'Nothing changed.', 'gather-grove-core' ) ],
			'no_account'   => [ 'error', __( 'No account uses that email. Add them under Users → Add New first.', 'gather-grove-core' ) ],
			'protected'    => [ 'error', __( 'That person is a site administrator — change their roles in WordPress.', 'gather-grove-core' ) ],
			'last_manager' => [ 'error', __( 'That would leave nobody who can manage the team. Give someone else that role first.', 'gather-grove-core' ) ],
			'bad_role'     => [ 'error', __( 'That role can’t be given here.', 'gather-grove-core' ) ],
			'no_user'      => [ 'error', __( 'That person no longer exists.', 'gather-grove-core' ) ],
		];
		if ( isset( $messages[ $done ] ) ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $messages[ $done ][0] ), esc_html( $messages[ $done ][1] ) );
		}
	}

	public static function handle_save(): void {
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		check_admin_referer( self::NONCE_SAVE . '_' . $user_id );
		if ( ! current_user_can( Capability::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the team.', 'gather-grove-core' ) );
		}

		$wanted = array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['roles'] ?? [] ) ) );
		$result = ( new RoleService() )->apply( $user_id, $wanted, RoleRegistry::assignable(), get_current_user_id() );

		self::finish( $result );
	}

	public static function handle_add(): void {
		check_admin_referer( self::NONCE_ADD );
		if ( ! current_user_can( Capability::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the team.', 'gather-grove-core' ) );
		}

		$email  = sanitize_email( wp_unslash( (string) ( $_POST['email'] ?? '' ) ) );
		$role   = sanitize_key( wp_unslash( (string) ( $_POST['role'] ?? '' ) ) );
		$result = ( new RoleService() )->add_member( $email, $role, RoleRegistry::assignable(), get_current_user_id() );

		self::finish( $result, 'added' );
	}

	/**
	 * @param array{ok: bool, error?: string, added: string[], removed: string[]} $result
	 */
	private static function finish( array $result, string $success = 'saved' ): void {
		$code = $result['ok']
			? ( [] === $result['added'] && [] === $result['removed'] ? 'unchanged' : $success )
			: (string) ( $result['error'] ?? 'unchanged' );

		// Back to the screen the form was on: admin-post runs before the menu
		// is built, so url() cannot tell Gather Grove → Team from Users → Team.
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( 'gg_team', $back ) : admin_url( 'admin.php?page=' . self::SLUG );
		wp_safe_redirect( add_query_arg( 'gg_team', $code, $back ) );
		exit;
	}

	private static function role_name( string $slug ): string {
		$names = wp_roles()->get_names();
		return isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : $slug;
	}
}
