<?php
/**
 * Immutable result of a LearnDash dry-run scan.
 *
 * @package GatherGrove\Courses\Import\LearnDash
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Import\LearnDash;

/**
 * The wire shape returned by `GET /import/learndash/dry-run` and rendered by the
 * Import admin page. A read-only summary: what the migrator *would* create, what
 * it would defer, and any warnings — it never touches LearnDash or Gather Grove
 * data (courses-spec §7.1, §7.3).
 *
 * `to_array()` is the stable contract the REST client and the admin renderer
 * both read, so keep added keys backward-compatible.
 */
final class MigrationPreview {

	/**
	 * @param bool                                                                                                $detected Whether LearnDash was found.
	 * @param string|null                                                                                         $version  Detected LearnDash version.
	 * @param array{courses:int, modules:int, lessons:int, groups:int, students:int, completions:int}             $summary  Headline counts.
	 * @param list<array{ld_id:int, title:string, modules:int, lessons:int, students:int, already_imported:bool}> $courses Per-course rows.
	 * @param list<array{ld_id:int, name:string, courses:int, members:int, proposed_cohort:bool}>                 $groups   Per-group (cohort candidate) rows.
	 * @param array{quizzes:int, certificates:int, assignments:int, sections:int}                                 $deferred Scan-and-warn-only counts.
	 * @param list<string>                                                                                        $warnings Human-readable warnings.
	 */
	public function __construct(
		private readonly bool $detected,
		private readonly ?string $version,
		private readonly array $summary,
		private readonly array $courses,
		private readonly array $groups,
		private readonly array $deferred,
		private readonly array $warnings
	) {}

	/**
	 * The empty preview for a site without LearnDash — a clean, non-error
	 * "nothing to migrate" payload (the page shows a friendly notice, not a 4xx).
	 */
	public static function not_detected(): self {
		return new self(
			false,
			null,
			array(
				'courses'     => 0,
				'modules'     => 0,
				'lessons'     => 0,
				'groups'      => 0,
				'students'    => 0,
				'completions' => 0,
			),
			array(),
			array(),
			array(
				'quizzes'      => 0,
				'certificates' => 0,
				'assignments'  => 0,
				'sections'     => 0,
			),
			array()
		);
	}

	/**
	 * Was LearnDash detected?
	 */
	public function detected(): bool {
		return $this->detected;
	}

	/**
	 * Serialize to the stable array/JSON shape.
	 *
	 * @return array{
	 *     learndash: array{detected:bool, version:string|null},
	 *     summary: array<string,int>,
	 *     courses: list<array<string,mixed>>,
	 *     groups: list<array<string,mixed>>,
	 *     deferred: array<string,int>,
	 *     warnings: list<string>
	 * }
	 */
	public function to_array(): array {
		return array(
			'learndash' => array(
				'detected' => $this->detected,
				'version'  => $this->version,
			),
			'summary'   => $this->summary,
			'courses'   => $this->courses,
			'groups'    => $this->groups,
			'deferred'  => $this->deferred,
			'warnings'  => $this->warnings,
		);
	}
}
