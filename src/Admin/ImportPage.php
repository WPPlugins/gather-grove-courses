<?php
/**
 * LearnDash migrator admin page (dry-run preview).
 *
 * @package GatherGrove\Courses\Admin
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Admin;

use GatherGrove\Courses\Import\LearnDash\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the LearnDash migration dry-run (courses-spec §7). Read-only: it scans
 * LearnDash and shows what *would* be imported — courses, modules, lessons,
 * cohort candidates — plus what is deferred, and offers the mapping plan as a
 * downloadable JSON. Nothing is written; the "Run migration" action is staged
 * for the Arc 2 commit engine.
 *
 * Like {@see SettingsPage}, the same body renders in two places: a standalone
 * page under Courses' own menu ({@see render_page()}, with `.wrap` chrome) and
 * the body of a shell tab ({@see render()}, no chrome). Both are gated on
 * `gg_manage_courses`.
 */
final class ImportPage {

	/**
	 * Asset handle for the page's download helper script.
	 */
	private const HANDLE = 'gather-grove-courses-import';

	public function __construct( private readonly Scanner $scanner ) {}

	/**
	 * Shell tab body — no page chrome (the shell owns `.wrap`/`<h1>`).
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Import from LearnDash', 'gather-grove-courses' ) . '</h2>';
		$this->render_body();
	}

	/**
	 * Standalone page — full `.wrap` chrome under Courses' own menu.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'gg_manage_courses' ) ) {
			return;
		}

		echo '<div class="wrap gg-admin">';
		echo '<h1>' . esc_html__( 'Import from LearnDash', 'gather-grove-courses' ) . '</h1>';
		$this->render_body();
		echo '</div>';
	}

	/**
	 * Run the dry-run scan and render the preview.
	 */
	private function render_body(): void {
		$preview = $this->scanner->scan()->to_array();
		$this->enqueue_assets( $preview );

		// The switching-anxiety reassurance, shown on every render (courses-spec §7.3).
		Ui::banner(
			__( 'It only reads your LearnDash data — nothing is written, changed, or deleted. Your LearnDash courses stay exactly as they are.', 'gather-grove-courses' ),
			'info',
			__( 'This is a dry run.', 'gather-grove-courses' )
		);

		if ( empty( $preview['learndash']['detected'] ) ) {
			Ui::empty_state(
				__( 'LearnDash was not detected on this site', 'gather-grove-courses' ),
				__( 'When you are ready to migrate, activate LearnDash and return to this page to preview the import.', 'gather-grove-courses' )
			);
			return;
		}

		$version = $preview['learndash']['version'];
		if ( is_string( $version ) && '' !== $version ) {
			echo '<p class="gg-courses-intro">' . esc_html(
				sprintf(
					/* translators: %s: LearnDash version. */
					__( 'LearnDash %s detected. Review the plan below, then download it or wait for the one-click migration step.', 'gather-grove-courses' ),
					$version
				)
			) . '</p>';
		} else {
			echo '<p class="gg-courses-intro">' . esc_html__( 'LearnDash detected. Review the plan below.', 'gather-grove-courses' ) . '</p>';
		}

		$this->render_summary( $preview['summary'] );
		echo '<form id="gg-courses-import-form">';
		$this->render_courses_table( $preview['courses'] );
		$this->render_people_options( $preview['groups'] );
		echo '</form>';
		$this->render_deferred( $preview['deferred'] );
		$this->render_warnings( $preview['warnings'] );
		$this->render_actions();
	}

	/**
	 * Headline counts.
	 *
	 * @param array<string,int> $summary Summary counts.
	 */
	private function render_summary( array $summary ): void {
		$rows = array(
			'courses'     => __( 'Courses', 'gather-grove-courses' ),
			'modules'     => __( 'Modules', 'gather-grove-courses' ),
			'lessons'     => __( 'Lessons', 'gather-grove-courses' ),
			'groups'      => __( 'Groups → cohorts', 'gather-grove-courses' ),
			'students'    => __( 'Students', 'gather-grove-courses' ),
			'completions' => __( 'Completions', 'gather-grove-courses' ),
		);

		echo '<h2>' . esc_html__( 'What will be imported', 'gather-grove-courses' ) . '</h2>';

		// 🔑 Six counts are a snapshot, not a table. Tiles read at a glance,
		// which is what a studio actually does with this number.
		echo '<div class="gg-courses-tiles">';

		foreach ( $rows as $key => $label ) {
			Ui::card_open( '', '', '', 'gg-card--accent gg-card--compact gg-courses-tile' );
			printf(
				'<span class="gg-courses-tile__value">%s</span><span class="gg-courses-tile__label">%s</span>',
				esc_html( number_format_i18n( (int) ( $summary[ $key ] ?? 0 ) ) ),
				esc_html( $label )
			);
			Ui::card_close();
		}

		echo '</div>';
	}

	/**
	 * Per-course mapping table.
	 *
	 * @param list<array{ld_id:int, title:string, modules:int, lessons:int, students:int, already_imported:bool}> $courses Course rows.
	 */
	private function render_courses_table( array $courses ): void {
		if ( array() === $courses ) {
			Ui::empty_state(
				__( 'No LearnDash courses found', 'gather-grove-courses' ),
				__( 'LearnDash is active but has no courses to migrate.', 'gather-grove-courses' )
			);
			return;
		}

		Ui::card_open(
			__( 'Courses', 'gather-grove-courses' ),
			__( 'Everything ticked here comes across. A course already imported is unticked so a second run does not duplicate it.', 'gather-grove-courses' ),
			'',
			'gg-card--table'
		);

		Ui::table_open(
			array(
				'',
				__( 'Course', 'gather-grove-courses' ),
				__( 'Modules', 'gather-grove-courses' ),
				__( 'Lessons', 'gather-grove-courses' ),
				__( 'Students', 'gather-grove-courses' ),
				__( 'Status', 'gather-grove-courses' ),
			)
		);

		foreach ( $courses as $course ) {
			$imported = ! empty( $course['already_imported'] );

			echo '<tr>';

			printf(
				'<th scope="row" class="check-column"><input type="checkbox" name="course_ids[]" value="%1$d"%2$s /></th>',
				(int) $course['ld_id'],
				$imported ? '' : ' checked'
			);

			printf( '<td>%s</td>', esc_html( (string) $course['title'] ) );
			printf( '<td>%s</td>', esc_html( number_format_i18n( (int) $course['modules'] ) ) );
			printf( '<td>%s</td>', esc_html( number_format_i18n( (int) $course['lessons'] ) ) );
			printf( '<td>%s</td>', esc_html( number_format_i18n( (int) $course['students'] ) ) );

			echo '<td>';
			if ( $imported ) {
				Ui::badge( __( 'Already imported', 'gather-grove-courses' ), 'muted' );
			} else {
				Ui::badge( __( 'New', 'gather-grove-courses' ), 'success' );
			}
			echo '</td>';

			echo '</tr>';
		}

		Ui::table_close();
		Ui::card_close();
	}

	/**
	 * The people-backfill confirm controls (Arc 2b), inside the run form:
	 *   - one "also import students, their progress & groups" bundle checkbox;
	 *   - a per-group "make this a cohort?" toggle, default OFF (off = members are
	 *     still enrolled, just without a cohort).
	 *
	 * @param list<array{ld_id:int, name:string, courses:int, members:int, proposed_cohort:bool}> $groups Group rows.
	 */
	private function render_people_options( array $groups ): void {
		Ui::card_open( __( 'Students & progress', 'gather-grove-courses' ) );

		printf(
			'<p><label><input type="checkbox" id="gg-courses-import-with-people" name="with_people" value="1" /> %s</label></p>',
			esc_html__( 'Also import students, their completed-lesson progress, and groups', 'gather-grove-courses' )
		);
		echo '<p class="description">' . esc_html__( 'When on, each selected course\'s LearnDash students are enrolled and the lessons they completed are marked done. Off by default — start with curriculum only if you prefer.', 'gather-grove-courses' ) . '</p>';

		if ( array() === $groups ) {
			Ui::card_close();
			return;
		}

		echo '<div id="gg-courses-import-cohorts" class="gg-courses-import-cohorts">';
		echo '<h4>' . esc_html__( 'Turn LearnDash groups into cohorts', 'gather-grove-courses' ) . '</h4>';
		echo '<p class="description">' . esc_html__( 'Optional, and only applies when importing students above. Leave a group unchecked and its members are still enrolled — just without a cohort.', 'gather-grove-courses' ) . '</p>';

		foreach ( $groups as $group ) {
			printf(
				'<p><label><input type="checkbox" name="cohort_group_ids[]" value="%1$d" /> %2$s <span class="description">%3$s</span></label></p>',
				(int) $group['ld_id'],
				esc_html( (string) $group['name'] ),
				esc_html(
					sprintf(
						/* translators: 1: number of courses, 2: number of members. */
						__( '(%1$d courses, %2$d members)', 'gather-grove-courses' ),
						(int) $group['courses'],
						(int) $group['members']
					)
				)
			);
		}

		echo '</div>';

		Ui::card_close();
	}

	/**
	 * What is detected but not migrated at this version.
	 *
	 * @param array{quizzes:int, certificates:int, assignments:int, sections:int} $deferred Deferred counts.
	 */
	private function render_deferred( array $deferred ): void {
		$items = array();
		if ( ( $deferred['quizzes'] ?? 0 ) > 0 ) {
			$items[] = sprintf(
				/* translators: %d: number of quizzes. */
				__( '%d quizzes (no Gather Grove quiz target yet)', 'gather-grove-courses' ),
				(int) $deferred['quizzes']
			);
		}
		if ( ( $deferred['certificates'] ?? 0 ) > 0 ) {
			$items[] = sprintf(
				/* translators: %d: number of certificates. */
				__( '%d certificates (regenerated from Gather Grove templates)', 'gather-grove-courses' ),
				(int) $deferred['certificates']
			);
		}
		if ( ( $deferred['assignments'] ?? 0 ) > 0 ) {
			$items[] = sprintf(
				/* translators: %d: number of assignments. */
				__( '%d assignments (a later release)', 'gather-grove-courses' ),
				(int) $deferred['assignments']
			);
		}
		if ( ( $deferred['sections'] ?? 0 ) > 0 ) {
			$items[] = sprintf(
				/* translators: %d: number of section headings. */
				__( '%d section headings (flattened)', 'gather-grove-courses' ),
				(int) $deferred['sections']
			);
		}

		if ( array() === $items ) {
			return;
		}

		Ui::card_open(
			__( 'Not migrated in this version', 'gather-grove-courses' ),
			__( 'Everything here stays untouched in LearnDash. Nothing is lost — it simply does not come across yet.', 'gather-grove-courses' )
		);

		echo '<ul class="ul-disc">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';

		Ui::card_close();
	}

	/**
	 * Warnings surfaced by the scan.
	 *
	 * @param list<string> $warnings Warning strings.
	 */
	private function render_warnings( array $warnings ): void {
		if ( array() === $warnings ) {
			return;
		}

		// One banner carrying the list, so the whole block is announced once
		// rather than each warning separately. `banner_open()` derives the
		// role from the variant, so the rule lives in exactly one place.
		Ui::banner_open( 'warning', __( 'Heads up', 'gather-grove-courses' ) );

		echo '<ul class="ul-disc">';
		foreach ( $warnings as $warning ) {
			echo '<li>' . esc_html( $warning ) . '</li>';
		}
		echo '</ul>';

		Ui::banner_close();
	}

	/**
	 * The run + download actions, plus the (JS-populated) progress + report nodes.
	 */
	private function render_actions(): void {
		echo '<p class="gg-courses-actions">';
		printf(
			'<button type="button" class="button button-primary" id="gg-courses-import-run">%s</button> ',
			esc_html__( 'Run migration', 'gather-grove-courses' )
		);
		printf(
			'<button type="button" class="button button-secondary" id="gg-courses-import-download">%s</button>',
			esc_html__( 'Download migration plan (JSON)', 'gather-grove-courses' )
		);
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Migration runs in the background, one course at a time. You can leave this page once it starts.', 'gather-grove-courses' ) . '</p>';

		// JS reveals + fills these as the run progresses.
		echo '<div id="gg-courses-import-progress" hidden>';
		echo '<p class="gg-courses-import-progress__label"></p>';
		echo '<progress id="gg-courses-import-progress-bar" class="gg-courses-import-progress-bar" max="100" value="0"></progress>';
		echo '</div>';
		echo '<div id="gg-courses-import-report" hidden></div>';
	}

	/**
	 * Enqueue the small download-helper script and hand it the preview JSON.
	 *
	 * @param array<string,mixed> $preview The dry-run preview payload.
	 */
	private function enqueue_assets( array $preview ): void {
		$src = GATHER_GROVE_COURSES_URL . 'assets/js/import.js';

		wp_enqueue_script(
			self::HANDLE,
			$src,
			array(),
			GATHER_GROVE_COURSES_VERSION,
			true
		);

		wp_localize_script(
			self::HANDLE,
			'gatherGroveCoursesImport',
			array(
				'preview'  => $preview,
				'filename' => 'learndash-migration-plan.json',
				'restBase' => esc_url_raw( rest_url( 'gather-grove/courses/v1' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'i18n'     => array(
					'noSelection'  => __( 'Select at least one course to migrate.', 'gather-grove-courses' ),
					/* translators: 1: courses finished, 2: total courses. */
					'progress'     => __( 'Migrating: %1$d of %2$d courses…', 'gather-grove-courses' ),
					/* translators: 1: imported, 2: skipped, 3: failed. */
					'reportDone'   => __( 'Migration complete: %1$d imported, %2$d skipped, %3$d failed.', 'gather-grove-courses' ),
					/* translators: 1: students enrolled, 2: completions restored, 3: cohorts created. */
					'reportPeople' => __( 'People: %1$d students enrolled, %2$d completions restored, %3$d cohorts created.', 'gather-grove-courses' ),
					'error'        => __( 'Something went wrong starting the migration. Please try again.', 'gather-grove-courses' ),
				),
			)
		);
	}
}
