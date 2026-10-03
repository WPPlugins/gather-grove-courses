<?php
/**
 * The single, defensive boundary between Gather Grove and Elementor 4's
 * Variables system. Moved from Booking's `Admin\Brand\ElementorVariablesBridge`
 * in core 0.64.0 (ADR 0016; ADR 0015 §3: one place touches Elementor
 * internals, and it lives in core). Behaviour unchanged.
 *
 * Why a dedicated adapter: Elementor's Variables module ships in *free* core
 * (4.0+) but is gated behind the ALPHA experiments `e_variables` +
 * `e_atomic_elements` and exposes only INTERNAL classes
 * (`Elementor\Modules\Variables\…`) with no stable public facade. This class is
 * the ONLY place in the suite that names those internals or assumes that
 * shape — so if a future Elementor release moves or renames them, this is a
 * one-file patch, and everything above it degrades cleanly via
 * {@see self::is_available()} to the legacy `gather_grove_style` override path.
 *
 * Spike (2026-05-25, Elementor 4.0.9 + Elementor Pro 4.0.4) confirmed:
 *   - Color (`global-color-variable`) + Font (`global-font-variable`) Variables
 *     are FREE-tier; only Size Variables need Elementor Pro. Our 7 brand Variables are
 *     5 colors + 2 fonts → all free.
 *   - `Variables_Service::create(['type','label','value'])` persists to the
 *     active Kit's JSON meta; the Kit CSS file then emits
 *     `:root { --<label>: <value>; }` using the label verbatim — so a Variable
 *     labelled `gg-brand-primary` feeds the `var(--gg-brand-primary, …)` tier
 *     in tokens.css (Phase 1B PR-1B-1).
 *
 * Every public method is wrapped so a Throwable from the ALPHA internals can
 * never bubble into product code — reads return null/[], writes return false.
 *
 * @package GatherGrove\Core\Brand
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

final class ElementorVariables {

	/** Elementor Variable type keys (see Color_/Font_Variable_Prop_Type::get_key()). */
	public const TYPE_COLOR = 'global-color-variable';
	public const TYPE_FONT  = 'global-font-variable';

	/** Elementor experiment slugs that must both be active for Variables to emit CSS. */
	private const EXPERIMENT_VARIABLES = 'e_variables';
	private const EXPERIMENT_ATOMIC    = 'e_atomic_elements';

	/**
	 * The 7 canonical brand Variables. Keyed by the Brand screen's field key
	 * (so the same key resolves a legacy `gather_grove_style` override and the
	 * Variable), each mapping to the Elementor Variable label + type.
	 *
	 * @var array<string, array{label: string, type: string}>
	 */
	private const MAP = array(
		'primary'      => array(
			'label' => 'gg-brand-primary',
			'type'  => self::TYPE_COLOR,
		),
		'primary_dark' => array(
			'label' => 'gg-brand-secondary',
			'type'  => self::TYPE_COLOR,
		),
		'accent'       => array(
			'label' => 'gg-brand-accent',
			'type'  => self::TYPE_COLOR,
		),
		'text'         => array(
			'label' => 'gg-brand-text',
			'type'  => self::TYPE_COLOR,
		),
		'background'   => array(
			'label' => 'gg-brand-background',
			'type'  => self::TYPE_COLOR,
		),
		'font_base'    => array(
			'label' => 'gg-brand-font-body',
			'type'  => self::TYPE_FONT,
		),
		'font_heading' => array(
			'label' => 'gg-brand-font-heading',
			'type'  => self::TYPE_FONT,
		),
	);

	/**
	 * The brand-key → {label, type} map. Public so the Brand screen can render
	 * the Variable label next to each row.
	 *
	 * @return array<string, array{label: string, type: string}>
	 */
	public static function map(): array {
		return self::MAP;
	}

	/**
	 * True when the Elementor 4 Variables system is usable for writing:
	 * Elementor active, neither gating experiment registered-but-off (see
	 * {@see self::experiments_allow()} — else the module's CSS renderer never
	 * registered, so written Variables wouldn't emit `:root`), the internal
	 * service classes loadable, and an active Kit present.
	 */
	public function is_available(): bool {
		try {
			if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
				return false;
			}

			$elementor   = \Elementor\Plugin::$instance;
			$experiments = $elementor->experiments ?? null;

			if ( ! $experiments || ! self::experiments_allow( $experiments ) ) {
				return false;
			}

			if ( ! class_exists( '\\Elementor\\Modules\\Variables\\Services\\Variables_Service' )
				|| ! class_exists( '\\Elementor\\Modules\\Variables\\Storage\\Variables_Repository' )
				|| ! class_exists( '\\Elementor\\Modules\\Variables\\Services\\Batch_Operations\\Batch_Processor' )
			) {
				return false;
			}

			$kit = $elementor->kits_manager->get_active_kit();

			return $kit && $kit->get_id();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Whether Elementor's experiments manager permits the Variables system.
	 *
	 * A gating experiment that Elementor no longer REGISTERS has been promoted
	 * to core, not switched off — `is_feature_active()` returns false for any
	 * slug it does not know, which is how Elementor 4.3 (which dropped
	 * `e_variables` from the experiments list while keeping the Variables
	 * module) made this bridge report "unavailable" on every site (booking#282).
	 * So: an unregistered slug allows; a registered slug must be active.
	 *
	 * @param object $experiments \Elementor\Core\Experiments\Manager (untyped so
	 *                            the unit harness can pass a stub).
	 */
	public static function experiments_allow( object $experiments ): bool {
		foreach ( array( self::EXPERIMENT_VARIABLES, self::EXPERIMENT_ATOMIC ) as $slug ) {
			$registered = method_exists( $experiments, 'get_features' ) ? $experiments->get_features( $slug ) : null;
			if ( empty( $registered ) ) {
				continue; // Promoted to core (or unknown to this Elementor) — not a gate.
			}
			if ( ! $experiments->is_feature_active( $slug ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reads the current value of one brand Variable (by brand key).
	 * Returns null when unavailable, the key is unknown, or no such Variable.
	 */
	public function read( string $brand_key ): ?string {
		if ( ! isset( self::MAP[ $brand_key ] ) || ! $this->is_available() ) {
			return null;
		}

		$label = self::MAP[ $brand_key ]['label'];

		foreach ( $this->list_raw() as $variable ) {
			if ( self::is_tombstone( $variable ) ) {
				continue;
			}
			if ( ( $variable['label'] ?? '' ) === $label ) {
				return isset( $variable['value'] ) ? (string) $variable['value'] : null;
			}
		}

		return null;
	}

	/**
	 * Reads all 7 brand Variables. Returns brand_key => value for the ones that
	 * exist (missing ones are omitted). Empty array when unavailable.
	 *
	 * @return array<string, string>
	 */
	public function read_all(): array {
		if ( ! $this->is_available() ) {
			return array();
		}

		$by_label = array();
		foreach ( $this->list_raw() as $variable ) {
			if ( self::is_tombstone( $variable ) ) {
				continue;
			}
			$label = (string) ( $variable['label'] ?? '' );
			if ( '' !== $label ) {
				$by_label[ $label ] = isset( $variable['value'] ) ? (string) $variable['value'] : '';
			}
		}

		$out = array();
		foreach ( self::MAP as $brand_key => $cfg ) {
			if ( array_key_exists( $cfg['label'], $by_label ) ) {
				$out[ $brand_key ] = $by_label[ $cfg['label'] ];
			}
		}

		return $out;
	}

	/**
	 * Reads the studio's CURRENT site brand from Elementor's classic Globals
	 * (system colors) + Site Settings typography (system fonts), mapped to our
	 * brand keys — the source for "Adopt my site brand". Only keys that resolve
	 * are returned; the caller merges these over the GG defaults (so e.g.
	 * background, which has no Elementor global, falls back to the GG default).
	 * [] when unavailable.
	 *
	 * @return array<string, string>
	 */
	public function read_site_globals(): array {
		if ( ! $this->is_available() ) {
			return array();
		}

		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit();
			$out = array();

			// System colors: Elementor's canonical global ids are
			// primary / secondary / accent / text. (No "background" global.)
			$colors = $kit->get_settings_for_display( 'system_colors' );
			if ( is_array( $colors ) ) {
				$by_id = array();
				foreach ( $colors as $entry ) {
					if ( isset( $entry['_id'], $entry['color'] ) && '' !== (string) $entry['color'] ) {
						$by_id[ (string) $entry['_id'] ] = (string) $entry['color'];
					}
				}
				$color_map = array(
					'primary'   => 'primary',
					'secondary' => 'primary_dark',
					'accent'    => 'accent',
					'text'      => 'text',
				);
				foreach ( $color_map as $global_id => $brand_key ) {
					if ( isset( $by_id[ $global_id ] ) ) {
						$out[ $brand_key ] = $by_id[ $global_id ];
					}
				}
			}

			// System typography: body ← "text" global, heading ← "primary" global.
			$typo = $kit->get_settings_for_display( 'system_typography' );
			if ( is_array( $typo ) ) {
				foreach ( $typo as $entry ) {
					$id     = (string) ( $entry['_id'] ?? '' );
					$family = (string) ( $entry['typography_font_family'] ?? '' );
					if ( '' === $family ) {
						continue;
					}
					if ( 'text' === $id ) {
						$out['font_base'] = $family;
					} elseif ( 'primary' === $id ) {
						$out['font_heading'] = $family;
					}
				}
			}

			return $out;
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Upserts one brand Variable by label.
	 *
	 * @param string $brand_key      One of the MAP keys.
	 * @param string $value          Hex color or font-family string.
	 * @param bool   $skip_if_exists When true, leave an existing Variable
	 *                               untouched (the "Adopt — don't clobber"
	 *                               semantic). When false, update it (edit / re-sync).
	 * @return bool True on success (including a skipped no-op), false on failure
	 *              or when the system is unavailable.
	 */
	public function write( string $brand_key, string $value, bool $skip_if_exists = false ): bool {
		if ( ! isset( self::MAP[ $brand_key ] ) || '' === trim( $value ) || ! $this->is_available() ) {
			return false;
		}

		$label = self::MAP[ $brand_key ]['label'];
		$type  = self::MAP[ $brand_key ]['type'];

		try {
			$service     = $this->service();
			$existing_id = $this->find_id_by_label( $label );

			if ( null !== $existing_id ) {
				if ( $skip_if_exists ) {
					return true;
				}
				$service->update( $existing_id, array( 'value' => $value ) );
			} else {
				$service->create(
					array(
						'type'  => $type,
						'label' => $label,
						'value' => $value,
					)
				);
			}

			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Bulk upsert for the first-run "Adopt my site brand" / "Start from GG
	 * defaults" flows. Takes brand_key => value; skips keys not in the MAP.
	 *
	 * @param array<string, string> $values
	 * @param bool                  $skip_if_exists Pass true for Adopt (don't
	 *                              clobber Variables the studio already made);
	 *                              false for re-sync (replace).
	 * @return array{written: int, failed: int}
	 */
	public function write_all( array $values, bool $skip_if_exists = true ): array {
		$written = 0;
		$failed  = 0;

		foreach ( $values as $brand_key => $value ) {
			if ( ! isset( self::MAP[ $brand_key ] ) ) {
				continue;
			}
			if ( $this->write( (string) $brand_key, (string) $value, $skip_if_exists ) ) {
				++$written;
			} else {
				++$failed;
			}
		}

		return array(
			'written' => $written,
			'failed'  => $failed,
		);
	}

	/**
	 * Soft-deletes one brand Variable by label. Used for re-sync rebuilds and
	 * cleanup. Returns false when unavailable or no such Variable.
	 */
	public function delete( string $brand_key ): bool {
		if ( ! isset( self::MAP[ $brand_key ] ) || ! $this->is_available() ) {
			return false;
		}

		try {
			$id = $this->find_id_by_label( self::MAP[ $brand_key ]['label'] );
			if ( null === $id ) {
				return false;
			}
			$this->service()->delete( $id );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/* ─────────────────────────── internals ─────────────────────────── */

	/**
	 * Builds a Variables_Service exactly as Elementor's own Hooks::variables_service()
	 * does. Only call after is_available() has returned true.
	 */
	private function service(): \Elementor\Modules\Variables\Services\Variables_Service {
		$kit  = \Elementor\Plugin::$instance->kits_manager->get_active_kit();
		$repo = new \Elementor\Modules\Variables\Storage\Variables_Repository( $kit );

		return new \Elementor\Modules\Variables\Services\Variables_Service(
			$repo,
			new \Elementor\Modules\Variables\Services\Batch_Operations\Batch_Processor()
		);
	}

	/**
	 * The raw Variables list (id => [label, type, value, …]). [] on any failure.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_raw(): array {
		try {
			$list = $this->service()->get_variables_list();
			return is_array( $list ) ? $list : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	private function find_id_by_label( string $label ): ?string {
		foreach ( $this->list_raw() as $id => $variable ) {
			if ( self::is_tombstone( $variable ) ) {
				continue;
			}
			if ( ( $variable['label'] ?? '' ) === $label ) {
				return (string) $id;
			}
		}
		return null;
	}

	/**
	 * Elementor soft-deletes Variables (sets `deleted_at`); `get_variables_list()`
	 * still returns them (marked `deleted`). Treat either marker as "not live"
	 * so a tombstone is never read as a value or matched as an existing row.
	 *
	 * @param array<string, mixed> $variable
	 */
	private static function is_tombstone( array $variable ): bool {
		return ! empty( $variable['deleted'] ) || ! empty( $variable['deleted_at'] );
	}
}
