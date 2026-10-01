<?php
/**
 * Admin settings — General.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Site-wide switches that belong to no single course. Today that is one:
 * whether deleting the plugin also deletes its data.
 *
 * Default OFF. The most common reason to delete a plugin is reinstalling it,
 * and a default wipe would destroy every course's progress. The option itself
 * has existed since the first release — {@see \GatherGrove\Courses\Uninstaller}
 * reads it on both uninstall paths — but nothing let a studio set it.
 *
 * A separate form from the main settings, as in Gather Grove Forms: it is an
 * administrator's decision (manage_options on top of the Courses capability),
 * not a course editor's.
 */
final class GeneralSettings {

	/**
	 * Read by {@see \GatherGrove\Courses\Uninstaller::run()}.
	 */
	public const OPTION_UNINSTALL_DATA = 'gather_grove_courses_uninstall_data';

	public const ACTION = 'gather_grove_courses_save_general';

	private const NONCE = 'gather_grove_courses_general';

	private const FIELD = 'gather_grove_courses_uninstall_data';

	/**
	 * Register the save handler (admin-post, so inert outside wp-admin).
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_save' ) );
	}

	/**
	 * Destroying data on uninstall is an administrator's call.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'gg_manage_courses' ) && current_user_can( 'manage_options' );
	}

	/**
	 * Is "delete data on uninstall" switched on?
	 */
	public static function uninstall_data(): bool {
		return (bool) get_option( self::OPTION_UNINSTALL_DATA, false );
	}

	/**
	 * Store the switch. Separated from the request handling so it is testable.
	 *
	 * @param bool $on Whether deleting the plugin should delete its data.
	 */
	public static function save( bool $on ): void {
		update_option( self::OPTION_UNINSTALL_DATA, $on, false );
	}

	public function handle_save(): void {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'gather-grove-courses' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE );

		self::save( ! empty( $_POST[ self::FIELD ] ) );

		$redirect = isset( $_POST['_gg_redirect_to'] )
			? esc_url_raw( wp_unslash( $_POST['_gg_redirect_to'] ) )
			: admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS );

		wp_safe_redirect( add_query_arg( 'gather-grove-courses-general', 'saved', $redirect ) );
		exit;
	}

	/**
	 * The General card: its own form, posting to admin-post.php.
	 */
	public function render(): void {
		Ui::card_open(
			__( 'General', 'gather-grove-courses' ),
			__( 'Site-wide choices that belong to no single course.', 'gather-grove-courses' )
		);

		if ( ! self::can_manage() ) {
			Ui::banner( __( 'Ask a site administrator to change these settings.', 'gather-grove-courses' ), 'info' );
			Ui::card_close();
			return;
		}

		if ( isset( $_GET['gather-grove-courses-general'] ) && 'saved' === $_GET['gather-grove-courses-general'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success flag, no action taken on it.
			Ui::banner( __( 'Settings saved.', 'gather-grove-courses' ), 'success' );
		}

		$referer  = wp_get_referer();
		$redirect = false !== $referer ? remove_query_arg( 'gather-grove-courses-general', $referer ) : admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="_gg_redirect_to" value="' . esc_url( $redirect ) . '" />';
		wp_nonce_field( self::NONCE );

		echo '<div class="gg-courses-field">';
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '" value="1"' . checked( self::uninstall_data(), true, false ) . ' /> '
			. esc_html__( 'When the plugin is deleted, also delete every course lesson, enrollment and progress record', 'gather-grove-courses' )
			. '</label>';
		echo '<p class="description">'
			. esc_html__( 'Off by default. Leave it off if you might reinstall — everything will be exactly as you left it. Your courses themselves are WordPress posts and stay either way.', 'gather-grove-courses' )
			. '</p>';
		echo '</div>';

		echo '<p class="gg-courses-actions">';
		submit_button( __( 'Save', 'gather-grove-courses' ), 'secondary', 'submit', false );
		echo '</p>';
		echo '</form>';

		Ui::card_close();
	}
}
