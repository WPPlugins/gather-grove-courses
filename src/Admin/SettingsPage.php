<?php
/**
 * Settings admin page / shell settings tab.
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Core\Settings\SettingsManager;
use GatherGrove\Courses\Library\ClassroomSection;
use GatherGrove\Courses\Frontend\CourseTypography;
use GatherGrove\Courses\Support\Wording;

defined( 'ABSPATH' ) || exit;

/**
 * Renders Courses' settings surface and persists it through the shared
 * gather-grove-core SettingsManager (Foundation Kit, core 0.18.0).
 *
 * The same form body renders in two places: a full standalone page under
 * Courses' own top-level menu ({@see render_page()}, with `.wrap` chrome) and
 * the body of Courses' tab on the unified Gather Grove → Settings page
 * ({@see render()}, no chrome — the shell owns it). Both post to admin-post.php
 * with the same Courses-owned action, so saving works identically in either
 * context and returns the editor to wherever they came from.
 *
 * Settings live under the `gather_grove_courses_*` option namespace via
 * `SettingsManager::for( self::PREFIX )`. The first real setting is the
 * studio-wide default refund policy; the per-course `gg_course_refund_policy`
 * meta still wins when set, with this value as the fallback default (see
 * {@see \GatherGrove\Courses\Enrollment\RefundListener}).
 */
final class SettingsPage {

	/**
	 * Option-name prefix for Courses settings (the SettingsManager binding).
	 */
	private const PREFIX = 'gather_grove_courses';

	/**
	 * The admin-post.php action that persists this page.
	 */
	public const SAVE_ACTION = 'gather_grove_courses_save_settings_page';

	/**
	 * Nonce action for the save form.
	 */
	private const NONCE_ACTION = 'gather_grove_courses_settings_page_save';

	/**
	 * Nonce field name for the save form.
	 */
	private const NONCE_FIELD = 'gather_grove_courses_settings_page_nonce';

	/**
	 * Dot-notation key of the studio-wide default refund policy. Mirrored by
	 * RefundListener (same key + PREFIX) as the per-course fallback.
	 */
	public const KEY_DEFAULT_REFUND_POLICY = 'general.default_refund_policy';

	/**
	 * The admin-post.php action that runs the starter-page import.
	 *
	 * Its own action and its own <form>, NOT a second submit on the settings
	 * form: nesting a form inside another is invalid HTML, and browsers resolve
	 * it by dropping the inner one — the button would silently save settings
	 * instead of importing.
	 */
	public const IMPORT_ACTION = 'gather_grove_courses_import_starter_pages';

	/**
	 * Nonce action / field for the import form.
	 */
	private const IMPORT_NONCE_ACTION = 'gather_grove_courses_import_starter_pages_run';
	private const IMPORT_NONCE_FIELD  = 'gather_grove_courses_import_nonce';

	/**
	 * Transient holding the last import's per-item result for the redirect that
	 * follows it. Per-user so two admins importing at once cannot read each
	 * other's summary; short-lived because it is only ever consumed once.
	 *
	 * `gather_grove_`-prefixed, not `gg_`: the wp.org review flags the short
	 * prefix on option and transient keys every round. This repo currently skips
	 * that convention check via `.conventions-skip` because clearing its existing
	 * keys is a data migration — but a NEW key has nothing stored against it, so
	 * it costs nothing to start correct instead of joining the backlog.
	 */
	private const IMPORT_RESULT_TRANSIENT = 'gather_grove_courses_starter_import_result_';

	/**
	 * Safe built-in default when nothing is stored — revoke access but never
	 * silently wipe a Member's progress.
	 */
	public const DEFAULT_REFUND_POLICY = 'revoke_keep_progress';

	/**
	 * @param GeneralSettings $general The General card (its own form).
	 */
	public function __construct( private readonly GeneralSettings $general = new GeneralSettings() ) {}

	/**
	 * Register the centralized save handlers. admin-post fires only on
	 * admin-post.php (an admin context), so this is inert elsewhere.
	 */
	public function register_hooks(): void {
		$this->general->register();
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( $this, 'handle_import' ) );
	}

	/**
	 * Allowed refund-policy values mapped to their human labels. Single source
	 * of truth for the select options and the save-time whitelist.
	 *
	 * @return array<string, string>
	 */
	public static function refund_policy_choices(): array {
		return array(
			'revoke_keep_progress' => __( 'Revoke access, keep progress (recommended)', 'gather-grove-courses' ),
			'revoke_all'           => __( 'Revoke access and delete progress', 'gather-grove-courses' ),
			'keep_access'          => __( 'Keep access (honor despite the refund)', 'gather-grove-courses' ),
		);
	}

	/**
	 * Shell tab body — no page chrome (the shell owns `.wrap`/`<h1>`).
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			return;
		}

		// No heading of its own any more: `render_form()` opens a titled card
		// per group, and the shell already prints the tab's name above this.
		$this->render_form();
	}

	/**
	 * Standalone page — full `.wrap` chrome under Courses' own menu.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			return;
		}

		echo '<div class="wrap gg-admin">';
		echo '<h1>' . esc_html__( 'Gather Grove Courses Settings', 'gather-grove-courses' ) . '</h1>';
		$this->render_form();
		echo '</div>';
	}

	/**
	 * Centralized save: capability + nonce gate, whitelist the submitted policy,
	 * persist via SettingsManager, then return to the originating screen.
	 */
	public function handle_save(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to change these settings.', 'gather-grove-courses' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$submitted = isset( $_POST['default_refund_policy'] )
			? sanitize_key( wp_unslash( $_POST['default_refund_policy'] ) )
			: '';
		$policy    = array_key_exists( $submitted, self::refund_policy_choices() )
			? $submitted
			: self::DEFAULT_REFUND_POLICY;

		SettingsManager::for( self::PREFIX )->set( self::KEY_DEFAULT_REFUND_POLICY, $policy );

		

		// The Classroom tab's destination. Empty is meaningful: it is how a
		// studio says "we have no classroom page", and the shell section
		// stays absent rather than growing a tab that lands nowhere.
		$classroom = isset( $_POST['classroom_page_url'] )
			? esc_url_raw( wp_unslash( $_POST['classroom_page_url'] ) )
			: '';
		SettingsManager::for( self::PREFIX )->set( ClassroomSection::KEY_CLASSROOM_URL, $classroom );

		// Typography defaults (1.23.0): whitelisted font keys; '' = brand cascade.
		$font_heading = isset( $_POST['typography_font_heading'] ) ? CourseTypography::sanitize( sanitize_text_field( wp_unslash( $_POST['typography_font_heading'] ) ) ) : '';
		$font_body    = isset( $_POST['typography_font_body'] ) ? CourseTypography::sanitize( sanitize_text_field( wp_unslash( $_POST['typography_font_body'] ) ) ) : '';
		SettingsManager::for( self::PREFIX )->set( CourseTypography::KEY_DEFAULT_HEADING, $font_heading );
		SettingsManager::for( self::PREFIX )->set( CourseTypography::KEY_DEFAULT_BODY, $font_body );

		// Member wording (Wording): '' keeps "Learning"; the menu row is on
		// unless the box is cleared.
		$tab_label = isset( $_POST['learning_tab_label'] )
			? sanitize_text_field( wp_unslash( $_POST['learning_tab_label'] ) )
			: '';
		SettingsManager::for( self::PREFIX )->set( Wording::KEY_LEARNING_TAB_LABEL, trim( $tab_label ) );
		SettingsManager::for( self::PREFIX )->set( Wording::KEY_ACCOUNT_MENU_ITEM, isset( $_POST['account_menu_my_courses'] ) ? '1' : '0' );

		$redirect = isset( $_POST['_gg_redirect_to'] )
			? esc_url_raw( wp_unslash( $_POST['_gg_redirect_to'] ) )
			: admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS );

		wp_safe_redirect( add_query_arg( 'updated', '1', $redirect ) );
		exit;
	}

	/**
	 * The shared form body (settings fields + submit). Posts to admin-post.php
	 * so it behaves identically standalone or embedded in the shell tab.
	 */
	private function render_form(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-save redirect flag only.
		if ( isset( $_GET['updated'] ) ) {
			Ui::banner( __( 'Settings saved.', 'gather-grove-courses' ), 'success' );
		}

		$current  = (string) SettingsManager::for( self::PREFIX )->get(
			self::KEY_DEFAULT_REFUND_POLICY,
			self::DEFAULT_REFUND_POLICY
		);
		$choices  = self::refund_policy_choices();
		$referer  = wp_get_referer();
		$redirect = false !== $referer ? $referer : admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '" />';
		echo '<input type="hidden" name="_gg_redirect_to" value="' . esc_url( $redirect ) . '" />';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		// 🔑 Cards, not one `.form-table`. The screen carries unrelated
		// decisions — how a refund behaves, where members land, how lessons
		// read — and a single two-column table presented them as one
		// undifferentiated list of rows.
		Ui::card_open(
			__( 'Course delivery', 'gather-grove-courses' ),
			__( 'How courses behave for members across the whole studio.', 'gather-grove-courses' )
		);

		echo '<div class="gg-courses-field">';
		echo '<label for="gather_grove_courses_default_refund_policy">'
			. esc_html__( 'Default refund policy', 'gather-grove-courses' ) . '</label>';
		echo '<select id="gather_grove_courses_default_refund_policy" name="default_refund_policy">';
		foreach ( $choices as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">'
			. esc_html__( 'Applied when a course is refunded and that course has no policy of its own. Individual courses can override this in the course editor.', 'gather-grove-courses' )
			. '</p>';
		echo '</div>';

		$this->render_classroom_row();

		Ui::card_close();

		Ui::card_open(
			__( 'Member wording', 'gather-grove-courses' ),
			__( 'What members see in their account. The words course, module, lesson, cohort and member come from the studio\'s shared Gather Grove wording.', 'gather-grove-courses' )
		);
		$this->render_wording_rows();
		Ui::card_close();

		Ui::card_open(
			__( 'Typography', 'gather-grove-courses' ),
			__( 'The fonts the lesson player uses on every course. Individual courses can override these in the course editor.', 'gather-grove-courses' )
		);
		$this->render_typography_rows();
		Ui::card_close();

		

		echo '<p class="gg-courses-actions">';
		submit_button( __( 'Save settings', 'gather-grove-courses' ), 'primary', 'submit', false );
		echo '</p>';
		echo '</form>';

		// Its own form, rendered AFTER the settings form is closed.
		$this->render_starter_section();

		$this->general->render();
	}

	/**
	 * Where the suite's shared member shell sends people when they tap
	 * "Classroom".
	 *
	 * This field exists because the section cannot be reached without it,
	 * and this plugin family has shipped that mistake four times — curation
	 * behind an unpassable gate, profile fields with no form, an avatar
	 * resolver with no uploader, a post attachments column with no picker.
	 * Every capability needs a surface a real person reaches it through.
	 */
	private function render_classroom_row(): void {
		$url = ClassroomSection::classroom_url();

		echo '<div class="gg-courses-field">';
		echo '<label for="gather_grove_courses_classroom_page_url">'
			. esc_html__( 'Classroom page', 'gather-grove-courses' ) . '</label>';
		echo '<input type="url" id="gather_grove_courses_classroom_page_url" name="classroom_page_url" value="' . esc_attr( $url ) . '" placeholder="https://" />';
		echo '<p class="description">'
			. esc_html__( 'The page your members land on when they choose "Classroom" in the community navigation — usually the page holding the [gather_grove_courses_library] shortcode. Leave this empty and no Classroom tab appears at all.', 'gather-grove-courses' )
			. '</p>';
		echo '</div>';
	}

	/**
	 * The account-page tab label and the account-menu "My Courses" row
	 * ({@see Wording}). Rendered inside the one settings form, so both are
	 * saved by {@see handle_save()} with everything else.
	 */
	private function render_wording_rows(): void {
		$stored  = (string) SettingsManager::for( self::PREFIX )->get( Wording::KEY_LEARNING_TAB_LABEL, '' );
		$menu_on = Wording::account_menu_item_enabled();

		echo '<div class="gg-courses-field">';
		echo '<label for="gather_grove_courses_learning_tab_label">'
			. esc_html__( 'Account page tab label', 'gather-grove-courses' ) . '</label>';
		echo '<input type="text" id="gather_grove_courses_learning_tab_label" name="learning_tab_label" value="' . esc_attr( $stored ) . '" placeholder="' . esc_attr__( 'Learning', 'gather-grove-courses' ) . '" />';
		echo '<p class="description">'
			. esc_html__( 'The name of the tab that holds a member\'s courses on their account page. Leave empty for "Learning".', 'gather-grove-courses' )
			. '</p>';
		echo '</div>';

		echo '<div class="gg-courses-field">';
		echo '<label for="gather_grove_courses_account_menu_my_courses">'
			. '<input type="checkbox" id="gather_grove_courses_account_menu_my_courses" name="account_menu_my_courses" value="1"' . checked( $menu_on, true, false ) . ' /> '
			. esc_html( sprintf( /* translators: %s: the account-menu label, e.g. "My Courses". */ __( 'Add "%s" to the account menu', 'gather-grove-courses' ), Wording::my_courses_label() ) )
			. '</label>';
		echo '<p class="description">'
			. esc_html__( 'Shown to members with at least one course, directly under "My Account", and linking to their courses on the account page. Skipped when the menu already has a link there.', 'gather-grove-courses' )
			. '</p>';
		echo '</div>';
	}

	/**
	 * Typography (1.23.0): the studio-wide default heading + body fonts for the
	 * lesson player. Individual courses override these in the course editor.
	 * '' keeps the brand cascade (studio brand → Elementor global → GG default).
	 */
	private function render_typography_rows(): void {
		$defaults = CourseTypography::defaults();
		$groups   = CourseTypography::grouped_choices( __( '— Theme / brand default —', 'gather-grove-courses' ) );

		$rows = array(
			'typography_font_heading' => array( __( 'Heading font', 'gather-grove-courses' ), $defaults['heading'] ),
			'typography_font_body'    => array( __( 'Body font', 'gather-grove-courses' ), $defaults['body'] ),
		);

		foreach ( $rows as $name => $row ) {
			echo '<div class="gg-courses-field">';
			echo '<label for="gather_grove_courses_' . esc_attr( $name ) . '">' . esc_html( $row[0] ) . '</label>';
			echo '<select id="gather_grove_courses_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
			foreach ( $groups as $group_label => $options ) {
				if ( '' !== $group_label ) {
					echo '<optgroup label="' . esc_attr( $group_label ) . '">';
				}
				foreach ( $options as $value => $label ) {
					printf(
						'<option value="%s"%s>%s</option>',
						esc_attr( (string) $value ),
						selected( $row[1], (string) $value, false ),
						esc_html( $label )
					);
				}
				if ( '' !== $group_label ) {
					echo '</optgroup>';
				}
			}
			echo '</select>';
			if ( 'typography_font_heading' === $name ) {
				echo '<p class="description">'
					. esc_html__( 'Elementor global fonts follow your Site Settings; Google Fonts ship with the plugin and load from your own site on course pages.', 'gather-grove-courses' )
					. '</p>';
			}
			echo '</div>';
		}
	}

	/**
	 * The "Starter pages" section: a short pitch, a parent-page selector, and
	 * the run button.
	 *
	 * Rendered below the settings form as a form of its own (see
	 * {@see IMPORT_ACTION}). Safe to run repeatedly — the importer reuses anything
	 * that already exists and only backfills what is missing.
	 */
	private function render_starter_section(): void {
		$classroom_url = ClassroomSection::classroom_url();
		$has_classroom = StarterPageImporter::url_points_to_published_page( $classroom_url );
		$referer       = wp_get_referer();
		$redirect      = false !== $referer ? $referer : admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS );

		$pitch = __( 'Builds the page your members actually reach Courses through — a Classroom — and, with Elementor Pro, the Theme Builder templates for your course pages. Your Classroom page address is filled in above automatically.', 'gather-grove-courses' );
		
		Ui::card_open( __( 'Starter pages', 'gather-grove-courses' ), $pitch );

		// 🔑 A missing Classroom page is the one thing on this screen that
		// stops members reaching courses at all, so it is a warning, not the
		// info tone it used to carry.
		if ( ! $has_classroom ) {
			Ui::banner(
				__( 'Members have no way into your courses until one exists.', 'gather-grove-courses' ),
				'warning',
				__( 'No Classroom page yet.', 'gather-grove-courses' )
			);
		}

		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			Ui::banner(
				__( 'The Theme Builder templates will be skipped. The pages themselves are still created.', 'gather-grove-courses' ),
				'info',
				__( 'Elementor Pro is not active.', 'gather-grove-courses' )
			);
		}

		$this->render_last_import_result();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::IMPORT_ACTION ) . '" />';
		echo '<input type="hidden" name="_gg_redirect_to" value="' . esc_url( $redirect ) . '" />';
		wp_nonce_field( self::IMPORT_NONCE_ACTION, self::IMPORT_NONCE_FIELD );

		echo '<div class="gg-courses-field">';
		echo '<label for="gather_grove_courses_starter_parent">'
			. esc_html__( 'Nest pages under', 'gather-grove-courses' ) . '</label>';
		wp_dropdown_pages(
			array(
				'name'              => 'parent_id',
				'id'                => 'gather_grove_courses_starter_parent',
				'show_option_none'  => esc_html__( '— Top level —', 'gather-grove-courses' ),
				'option_none_value' => '0',
				'selected'          => 0,
			)
		);
		echo '<p class="description">'
			. esc_html__( 'Optional. Choose a parent to group the new pages beneath an existing one.', 'gather-grove-courses' )
			. '</p>';
		echo '</div>';

		

		echo '<p class="gg-courses-actions">';
		submit_button(
			__( 'Create starter pages', 'gather-grove-courses' ),
			'secondary',
			'submit',
			false
		);
		echo '</p>';
		echo '</form>';

		Ui::card_close();
	}

	/**
	 * Renders the per-item outcome of the import that just ran, then clears it.
	 *
	 * Read-and-delete: the summary belongs to the redirect that follows the
	 * import, and leaving it behind would have it reappear on every later visit
	 * to Settings as though a fresh import had run.
	 */
	private function render_last_import_result(): void {
		$key    = self::IMPORT_RESULT_TRANSIENT . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) || empty( $result['items'] ) ) {
			return;
		}

		delete_transient( $key );

		Ui::banner( (string) ( $result['message'] ?? '' ), 'success', __( 'Starter pages', 'gather-grove-courses' ) );

		Ui::table_open(
			array(
				__( 'Page', 'gather-grove-courses' ),
				__( 'Outcome', 'gather-grove-courses' ),
				'',
			)
		);

		foreach ( (array) $result['items'] as $item ) {
			$status = (string) ( $item['status'] ?? '' );

			// Created is the good outcome; already-existing is fine but inert;
			// skipped is the one a studio may want to act on.
			list( $label, $tone ) = match ( $status ) {
				'created'  => array( __( 'Created', 'gather-grove-courses' ), 'success' ),
				'existing' => array( __( 'Already existed', 'gather-grove-courses' ), 'muted' ),
				'skipped'  => array( __( 'Skipped', 'gather-grove-courses' ), 'warning' ),
				default    => array( $status, 'neutral' ),
			};

			echo '<tr>';

			echo '<td><strong>' . esc_html( (string) ( $item['title'] ?? '' ) ) . '</strong>';
			if ( ! empty( $item['reason'] ) ) {
				Ui::muted( (string) $item['reason'] );
			}
			echo '</td>';

			echo '<td>';
			Ui::badge( $label, $tone );
			echo '</td>';

			echo '<td>';
			if ( ! empty( $item['url'] ) ) {
				echo '<a href="' . esc_url( (string) $item['url'] ) . '">' . esc_html__( 'View', 'gather-grove-courses' ) . '</a> ';
			}
			if ( ! empty( $item['edit_url'] ) ) {
				echo '<a href="' . esc_url( (string) $item['edit_url'] ) . '">' . esc_html__( 'Edit', 'gather-grove-courses' ) . '</a>';
			}
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();
	}

	/**
	 * Runs the starter import, stashes its result for the redirect, and returns
	 * the editor to wherever they came from.
	 */
	public function handle_import(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to create these pages.', 'gather-grove-courses' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::IMPORT_NONCE_ACTION, self::IMPORT_NONCE_FIELD );

		$parent_id = isset( $_POST['parent_id'] ) ? absint( wp_unslash( $_POST['parent_id'] ) ) : 0;

		// A parent that is not a published page is treated as "no parent" rather
		// than as an error — the pages are the point, the nesting is a nicety.
		if ( $parent_id > 0 ) {
			$parent = get_post( $parent_id );
			if ( ! $parent instanceof \WP_Post || 'page' !== $parent->post_type || 'publish' !== $parent->post_status ) {
				$parent_id = 0;
			}
		}

		$create_learn = isset( $_POST['create_learn'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['create_learn'] ) );

		$result = StarterPageImporter::import( $parent_id, $create_learn );

		set_transient( self::IMPORT_RESULT_TRANSIENT . get_current_user_id(), $result, MINUTE_IN_SECONDS );

		$redirect = isset( $_POST['_gg_redirect_to'] )
			? esc_url_raw( wp_unslash( $_POST['_gg_redirect_to'] ) )
			: admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS );

		wp_safe_redirect( add_query_arg( 'gather_grove_courses_imported', '1', $redirect ) );
		exit;
	}
}
