<?php
/**
 * Admin Shell — Module Registry.
 *
 * Collects module registrations fired against
 * Contract::HOOK_REGISTER_MODULE by sibling plugins (Companion, Forms, Notion Sync,
 * and Booking itself starting at Phase B). The shell uses the assembled list
 * to build the Gather Grove top-level menu, the cross-plugin dashboard widget,
 * and the shared settings tabs.
 *
 * Phase A: registry only. Menu / widget / settings rendering lands in Phase B.
 * See ../../../docs/admin-shell-contract.md §2-§4.
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Shell;

use GatherGrove\Core\Admin\Shell\Exceptions\InvalidModuleException;
use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

final class Registry {

	/** @var array<string, array<string, mixed>> id => normalised module. */
	private array $modules = [];

	/**
	 * @var callable(string, array<string, mixed>): void
	 *      Logger sink for duplicate-id warnings. Injected for testability;
	 *      defaults to the core static Logger::warning().
	 */
	private $warning_logger;

	/**
	 * @param callable(string, array<string, mixed>): void|null $warning_logger
	 *        Optional warning logger. Receives ($message, $context). When null,
	 *        the core Logger::warning() static is used.
	 */
	public function __construct( ?callable $warning_logger = null ) {
		$this->warning_logger = $warning_logger ?? [ Logger::class, 'warning' ];
	}

	/**
	 * Registers a module. First registration wins on duplicate id; the second
	 * is logged at WARNING level and silently ignored, per the contract §2.
	 *
	 * @param array<string, mixed> $module Module shape per contract §3.
	 *
	 * @throws InvalidModuleException When a required key is missing/empty,
	 *         id is not kebab-case, placement is not a Contract::VALID_PLACEMENTS
	 *         value, menu_callback is not callable, or a `settings` module
	 *         has no callable settings_tab.
	 */
	public function add( array $module ): void {
		$this->validate( $module );

		$id = (string) $module['id'];

		if ( isset( $this->modules[ $id ] ) ) {
			( $this->warning_logger )(
				'Admin Shell: duplicate module id; ignoring second registration',
				[ 'id' => $id ]
			);
			return;
		}

		$this->modules[ $id ] = $this->normalise( $module );
	}

	/**
	 * Returns every registered module, in insertion order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		return $this->modules;
	}

	/**
	 * Returns a single module by id, or null when not registered.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		return $this->modules[ $id ] ?? null;
	}

	/**
	 * The registered plugin modules: every module except core-owned
	 * `settings`-placement tabs. What R1 counts and what Integrations lists.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function plugins(): array {
		return array_filter(
			$this->modules,
			static fn( array $module ): bool => Contract::PLACEMENT_SETTINGS !== $module['placement']
		);
	}

	/**
	 * Indicates whether a module with the given id is registered.
	 */
	public function has( string $id ): bool {
		return isset( $this->modules[ $id ] );
	}

	/* ------------------------------------------------------------------
	 * Internal helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Validates a raw module array. Throws on any contract violation.
	 *
	 * @param array<string, mixed> $module
	 *
	 * @throws InvalidModuleException
	 */
	private function validate( array $module ): void {
		$settings_only = Contract::PLACEMENT_SETTINGS === ( $module['placement'] ?? null );

		foreach ( Contract::REQUIRED_FIELDS as $field ) {
			if ( $settings_only && 'menu_callback' === $field ) {
				continue;
			}

			if ( ! array_key_exists( $field, $module ) ) {
				throw new InvalidModuleException(
					esc_html( sprintf( 'Admin Shell module is missing required field: %s', $field ) )
				);
			}

			$value = $module[ $field ];
			if ( is_string( $value ) && '' === trim( $value ) ) {
				throw new InvalidModuleException(
					esc_html( sprintf( 'Admin Shell module field "%s" is empty', $field ) )
				);
			}
		}

		$id = (string) $module['id'];
		if ( 1 !== preg_match( '/^[a-z][a-z0-9-]*$/', $id ) ) {
			throw new InvalidModuleException(
				esc_html( sprintf( 'Admin Shell module id "%s" must be kebab-case (lowercase letters, digits, hyphens; leading letter required)', $id ) )
			);
		}

		$placement = (string) $module['placement'];
		if ( ! in_array( $placement, Contract::VALID_PLACEMENTS, true ) ) {
			throw new InvalidModuleException(
				esc_html( sprintf( 'Admin Shell module placement "%s" must be one of: %s', $placement, implode( ', ', Contract::VALID_PLACEMENTS ) ) )
			);
		}

		if ( $settings_only ) {
			if ( ! is_callable( $module['settings_tab'] ?? null ) ) {
				throw new InvalidModuleException(
					esc_html( sprintf( 'Admin Shell module "%s" has placement "settings" but no callable settings_tab', $id ) )
				);
			}
			return;
		}

		if ( ! is_callable( $module['menu_callback'] ) ) {
			throw new InvalidModuleException(
				esc_html( sprintf( 'Admin Shell module "%s" menu_callback is not callable', $id ) )
			);
		}
	}

	/**
	 * Applies defaults and trims the module down to the contract's known
	 * fields, so consumers don't have to defensively coalesce later.
	 *
	 * @param array<string, mixed> $module
	 * @return array<string, mixed>
	 */
	private function normalise( array $module ): array {
		return [
			'id'                => (string) $module['id'],
			// label + description may be a callable (Contract::resolve) so a
			// sibling can defer __() past init; do NOT stringify here.
			'label'             => is_callable( $module['label'] ) ? $module['label'] : (string) $module['label'],
			'version'           => (string) $module['version'],
			'capability'        => (string) $module['capability'],
			'placement'         => (string) $module['placement'],
			'menu_callback'     => $module['menu_callback'] ?? null,
			'icon'              => $module['icon']              ?? null,
			'order'             => isset( $module['order'] ) ? (int) $module['order'] : Contract::DEFAULT_ORDER,
			'settings_tab'      => $module['settings_tab']      ?? null,
			'save_settings_tab' => $module['save_settings_tab'] ?? null,
			'dashboard_panel'   => $module['dashboard_panel']   ?? null,
			'rest_namespace'    => $module['rest_namespace']    ?? null,
			'description'       => $module['description']       ?? null,
			'attention'         => is_callable( $module['attention'] ?? null ) ? $module['attention'] : null,
			// 0.76.0, ADR 0018: the module's report sections. Kept, never
			// called here — Reports\Sections calls it lazily (§3, §4.4).
			'report_sections'   => is_callable( $module['report_sections'] ?? null ) ? $module['report_sections'] : null,
		];
	}
}
