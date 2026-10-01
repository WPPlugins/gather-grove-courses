<?php
/**
 * Forms submission-context bridge — injects the canonical application target.
 *
 * @package GatherGrove\Courses\Bridge
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Bridge;

use GatherGrove\Courses\Gating\ApplicationGate;
use GatherGrove\Courses\PostTypes\CoursePostType;

/**
 * Subscribes Forms' trusted server-side `gather_grove/forms/submission_context`
 * filter and promotes the **scalar** placement hints a shortcode/widget can
 * carry (`course_id`, optional `cohort_id` — Forms' PlacementContext is
 * scalar-only by design, Slice-1 D3) into the **nested** canonical
 * `application_for` target the approval overlay hashes on
 * ({@see ApplicationGate} class docblock).
 *
 * The promotion is trusted because it happens server-side and only when the
 * submitted form's uuid is exactly the one the named course (or cohort
 * override) is gated on — a client inventing `course_id=999` on an unrelated
 * form injects nothing, and a spoofed nested `application_for` in the client
 * payload never survives Forms' scalar-only context sanitisation anyway.
 *
 * Studio wiring (documented in docs/application-gate-kickoff.md): the
 * application page embeds the form with the hint att —
 *
 *     [gather_grove_form id="<form-uuid>" course_id="71"]
 *     [gather_grove_form id="<form-uuid>" course_id="71" cohort_id="3"]
 *
 * No Forms classes are touched: `$form` is treated as an opaque object and read
 * via a duck-typed `uuid()` (the filter only ever fires when Forms is active).
 */
final class FormsContextBridge {

	public function __construct( private readonly ApplicationGate $gate ) {}

	public function register_hooks(): void {
		add_filter( 'gather_grove/forms/submission_context', array( $this, 'filter_submission_context' ), 10, 2 );
	}

	/**
	 * Inject the canonical `application_for` target when the submission names a
	 * course this form uuid gates. Leaves every other submission untouched.
	 *
	 * @param array<string, mixed> $context The (client-supplied, scalar) placement context.
	 * @param object               $form    Forms' Form object — opaque here; only uuid() is read.
	 * @return array<string, mixed>
	 */
	public function filter_submission_context( array $context, object $form ): array {
		if ( ! method_exists( $form, 'uuid' ) ) {
			return $context;
		}

		$course_id = absint( $context['course_id'] ?? 0 );
		if ( $course_id <= 0 ) {
			return $context;
		}

		$post = get_post( $course_id );
		if ( null === $post || CoursePostType::POST_TYPE !== $post->post_type ) {
			return $context;
		}

		$cohort_id = absint( $context['cohort_id'] ?? 0 );

		list( $form_uuid, $target ) = $this->gate->resolve( $course_id, $cohort_id );
		if ( '' === $form_uuid || (string) $form->uuid() !== $form_uuid ) {
			return $context;
		}

		$context['application_for'] = $target;

		return $context;
	}
}
