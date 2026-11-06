<?php
/**
 * REST route registrar.
 *
 * @package GatherGrove\Courses\REST
 */

declare(strict_types=1);

namespace GatherGrove\Courses\REST;

/**
 * Single entry point that registers every Courses REST controller on
 * `rest_api_init`. Controllers own their own routes under the
 * `gather-grove/courses/v1` namespace (courses-spec §5.4); this just fans the
 * `rest_api_init` action out to each so `Plugin` wires one hook, not many.
 *
 * The progress controller (player), the builder controller (authoring), the
 * import controller (LearnDash migrator), reflections, watch state and course
 * members.
 */
final class RestRoutes {

	/**
	 * @param ProgressController         $progress     Player progress routes.
	 * @param BuilderController          $builder      Authoring routes.
	 * @param ImportController           $import       LearnDash migrator routes.
	 * @param ReflectionsController      $reflections  Lesson notes routes.
	 * @param WatchStateController       $watch_state  Media watch-state routes.
	 * @param StepChecksController       $step_checks  Step check-off routes.
	 * @param MembersController          $members      Course members routes.
	 */
	public function __construct(
		private readonly ProgressController $progress,
		private readonly BuilderController $builder,
		private readonly ImportController $import,
		private readonly ReflectionsController $reflections,
		private readonly WatchStateController $watch_state,
		private readonly StepChecksController $step_checks,
		private readonly MembersController $members,
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$this->progress->register_routes();
		$this->builder->register_routes();
		$this->import->register_routes();
		$this->reflections->register_routes();
		$this->watch_state->register_routes();
		$this->step_checks->register_routes();
		$this->members->register_routes();

		
	}
}
