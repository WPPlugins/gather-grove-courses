<?php
/**
 * Promotable — something a plugin owns that another plugin can promote.
 *
 * @package GatherGrove\Core\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Promotable;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's side of "Promote this". A plugin that owns promotable things
 * (Booking's classes) implements this once per kind of thing and registers it
 * with {@see PromotableRegistry::register()}. The promoter (Pulse) never reads
 * the owner's tables: every fact, registration, audience and discount code it
 * needs comes through these methods (ADR 0012).
 *
 * **Shapes.** An item is a `series` (one registration covers every session —
 * a course-style class), `recurring` (people register for ONE session at a
 * time — a drop-in class; a promotion promotes one chosen occurrence) or an
 * `event` (one sitting). For `recurring` items every per-item method takes the
 * occurrence key returned by {@see occurrences()}; `series`/`event` ignore it.
 *
 * All datetimes are UTC `Y-m-d H:i:s` strings. All user lists are WordPress
 * user ids; a dependent without a login maps to the payer/manager who does.
 * See `docs/bundle-handshakes.md` §2.17.
 */
interface Promotable {

	/**
	 * The item type this provider answers for, `<plugin>.<noun>` in the
	 * {@see \GatherGrove\Core\Messages\MessageRegistry::KEY_PATTERN} shape,
	 * e.g. `booking.class`.
	 */
	public function type(): string;

	/**
	 * The noun for one or many items ('class' / 'classes'). Translate lazily
	 * here, never at registration.
	 *
	 * @param int $count How many.
	 */
	public function label( int $count = 1 ): string;

	/**
	 * Upcoming bookable dates of a `recurring` item; [] for series/event.
	 *
	 * @param int $id    Item id.
	 * @param int $limit Most to return.
	 * @return list<array{key:string, starts_at:string, label:string, seats_left:?int}>
	 *         `starts_at` UTC; `label` site-local and formatted; `seats_left` null = unlimited.
	 */
	public function occurrences( int $id, int $limit = 20 ): array;

	/**
	 * The item's facts now. A `recurring` item REQUIRES an occurrence (null →
	 * null); series/event ignore it. Null for an unknown id.
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key from {@see occurrences()}.
	 */
	public function get( int $id, ?string $occurrence = null ): ?PromotableItem;

	/**
	 * Items matching `$query`, upcoming first (recurring items come back with
	 * their next occurrence).
	 *
	 * @param string $query Free text; '' = everything upcoming.
	 * @param int    $limit Most to return.
	 * @return list<PromotableItem>
	 */
	public function search( string $query = '', int $limit = 20 ): array;

	/**
	 * Does this person already hold a live registration? True if the user OR
	 * anyone they pay for/manage does (for recurring: a live booking on that
	 * occurrence); a guest matches by email.
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring only).
	 * @param int         $user_id    WP user id (0 = guest).
	 * @param string      $email      Email address.
	 */
	public function is_registered( int $id, ?string $occurrence, int $user_id, string $email ): bool;

	/**
	 * WP user ids holding a live registration (dependents → payer/manager).
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring only).
	 * @return list<int>
	 */
	public function registered_user_ids( int $id, ?string $occurrence ): array;

	/**
	 * The audiences the owner can build for this item.
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring only).
	 * @return list<array{key:string, label:string, description:string}>
	 */
	public function audiences( int $id, ?string $occurrence ): array;

	/**
	 * The members of one audience from {@see audiences()}; unknown key → [].
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring only).
	 * @param string      $key        Audience key.
	 * @return list<int>
	 */
	public function audience_user_ids( int $id, ?string $occurrence, string $key ): array;

	/**
	 * People who took part: `registered` (live registration) or `completed`
	 * (live registration + attended at least one session).
	 *
	 * @param int         $id         Item id.
	 * @param string|null $occurrence Occurrence key (recurring only).
	 * @param string      $scope      'registered' | 'completed'.
	 * @return list<int>
	 */
	public function participants( int $id, ?string $occurrence, string $scope ): array;

	/**
	 * The owner's discount-code system, or null when it has none.
	 */
	public function discounts(): ?PromotableDiscounts;
}
