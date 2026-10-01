<?php
/**
 * PromotableItem — the facts of one promotable thing, as its owner states them.
 *
 * @package GatherGrove\Core\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Promotable;

defined( 'ABSPATH' ) || exit;

/**
 * A readonly snapshot the owner builds in {@see Promotable::get()} and the
 * promoter plans from. {@see to_array()} / {@see from_array()} round-trip it,
 * so a promoter can store the snapshot and compare it later (facts changed →
 * replan). {@see from_array()} is tolerant: a missing or mistyped field takes
 * a safe default rather than failing.
 *
 * Datetimes are UTC `Y-m-d H:i:s`. For a `recurring` item the dates, seats
 * and registration close are those of the chosen occurrence.
 */
final class PromotableItem {

	public const SHAPE_SERIES    = 'series';
	public const SHAPE_RECURRING = 'recurring';
	public const SHAPE_EVENT     = 'event';

	public const SHAPES = array( self::SHAPE_SERIES, self::SHAPE_RECURRING, self::SHAPE_EVENT );

	public const STATUSES = array( 'open', 'closed', 'full', 'started', 'ended', 'unpublished', 'restricted' );

	/** Sessions carried by {@see from_array()} at most. */
	public const MAX_SESSIONS = 50;

	/**
	 * @param string                                        $type                   `<plugin>.<noun>`, e.g. 'booking.class'.
	 * @param int                                           $id                     Item id.
	 * @param string|null                                   $occurrence             Occurrence key (recurring), else null.
	 * @param string                                        $name                   Display name.
	 * @param string                                        $shape                  'series' | 'recurring' | 'event'.
	 * @param string                                        $status                 'open'|'closed'|'full'|'started'|'ended'|'unpublished'|'restricted'.
	 * @param string|null                                   $starts_at              UTC; for recurring = that occurrence.
	 * @param string|null                                   $ends_at                UTC; for recurring = that occurrence.
	 * @param list<array{starts_at:string, ends_at:string}> $sessions               UTC, at most 50.
	 * @param float|null                                    $price                  Null = no price stated.
	 * @param string                                        $currency               ISO code, e.g. 'USD'.
	 * @param string                                        $price_label            Formatted ('$95', 'Free').
	 * @param int|null                                      $capacity               Null = unlimited.
	 * @param int|null                                      $seats_left             Null = unlimited.
	 * @param int                                           $registered_count       Live registrations.
	 * @param string|null                                   $registration_closes_at UTC, the ENFORCED close; null = open until start.
	 * @param string                                        $image_url              Image URL or ''.
	 * @param string                                        $url                    Public URL.
	 * @param string                                        $edit_url               Admin edit URL.
	 * @param list<array{id:int, slug:string, name:string}> $categories             Including ancestors.
	 * @param array<string, mixed>                          $extra                  Owner-specific extras.
	 */
	public function __construct(
		public readonly string $type,
		public readonly int $id,
		public readonly ?string $occurrence,
		public readonly string $name,
		public readonly string $shape,
		public readonly string $status,
		public readonly ?string $starts_at,
		public readonly ?string $ends_at,
		public readonly array $sessions,
		public readonly ?float $price,
		public readonly string $currency,
		public readonly string $price_label,
		public readonly ?int $capacity,
		public readonly ?int $seats_left,
		public readonly int $registered_count,
		public readonly ?string $registration_closes_at,
		public readonly string $image_url,
		public readonly string $url,
		public readonly string $edit_url,
		public readonly array $categories,
		public readonly array $extra = array()
	) {
	}

	/**
	 * Every field, keyed by property name, in declaration order.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'type'                   => $this->type,
			'id'                     => $this->id,
			'occurrence'             => $this->occurrence,
			'name'                   => $this->name,
			'shape'                  => $this->shape,
			'status'                 => $this->status,
			'starts_at'              => $this->starts_at,
			'ends_at'                => $this->ends_at,
			'sessions'               => $this->sessions,
			'price'                  => $this->price,
			'currency'               => $this->currency,
			'price_label'            => $this->price_label,
			'capacity'               => $this->capacity,
			'seats_left'             => $this->seats_left,
			'registered_count'       => $this->registered_count,
			'registration_closes_at' => $this->registration_closes_at,
			'image_url'              => $this->image_url,
			'url'                    => $this->url,
			'edit_url'               => $this->edit_url,
			'categories'             => $this->categories,
			'extra'                  => $this->extra,
		);
	}

	/**
	 * Rebuild from {@see to_array()} output (or a stored/decoded copy of it).
	 * Tolerant: missing or mistyped fields take defaults — an unknown shape
	 * reads as 'series', an unknown status as 'closed' (never promote on a
	 * guess), a malformed session/category entry is dropped, sessions are
	 * capped at {@see MAX_SESSIONS}.
	 *
	 * @param array<string, mixed> $data Field map.
	 */
	public static function from_array( array $data ): self {
		$shape  = self::str( $data['shape'] ?? null );
		$status = self::str( $data['status'] ?? null );

		$sessions = array();
		foreach ( is_array( $data['sessions'] ?? null ) ? $data['sessions'] : array() as $session ) {
			if ( ! is_array( $session ) || ! is_string( $session['starts_at'] ?? null ) ) {
				continue;
			}
			$sessions[] = array(
				'starts_at' => $session['starts_at'],
				'ends_at'   => is_string( $session['ends_at'] ?? null ) ? $session['ends_at'] : $session['starts_at'],
			);
			if ( count( $sessions ) >= self::MAX_SESSIONS ) {
				break;
			}
		}

		$categories = array();
		foreach ( is_array( $data['categories'] ?? null ) ? $data['categories'] : array() as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			$categories[] = array(
				'id'   => self::int( $category['id'] ?? null ) ?? 0,
				'slug' => self::str( $category['slug'] ?? null ),
				'name' => self::str( $category['name'] ?? null ),
			);
		}

		return new self(
			self::str( $data['type'] ?? null ),
			self::int( $data['id'] ?? null ) ?? 0,
			self::nullable_str( $data['occurrence'] ?? null ),
			self::str( $data['name'] ?? null ),
			in_array( $shape, self::SHAPES, true ) ? $shape : self::SHAPE_SERIES,
			in_array( $status, self::STATUSES, true ) ? $status : 'closed',
			self::nullable_str( $data['starts_at'] ?? null ),
			self::nullable_str( $data['ends_at'] ?? null ),
			$sessions,
			is_numeric( $data['price'] ?? null ) ? (float) $data['price'] : null,
			self::str( $data['currency'] ?? null ),
			self::str( $data['price_label'] ?? null ),
			self::int( $data['capacity'] ?? null ),
			self::int( $data['seats_left'] ?? null ),
			self::int( $data['registered_count'] ?? null ) ?? 0,
			self::nullable_str( $data['registration_closes_at'] ?? null ),
			self::str( $data['image_url'] ?? null ),
			self::str( $data['url'] ?? null ),
			self::str( $data['edit_url'] ?? null ),
			$categories,
			is_array( $data['extra'] ?? null ) ? $data['extra'] : array()
		);
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private static function str( $value ): string {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/**
	 * A string, or null when absent/empty/mistyped.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function nullable_str( $value ): ?string {
		$str = self::str( $value );
		return '' === $str ? null : $str;
	}

	/**
	 * An integer, or null when absent/non-numeric.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function int( $value ): ?int {
		return is_numeric( $value ) ? (int) $value : null;
	}
}
