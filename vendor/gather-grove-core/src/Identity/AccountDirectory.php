<?php
/**
 * The WordPress account calls EmailChange makes — an interface so the
 * engine's guards are unit-testable without WordPress (the Team screen's
 * UserGateway pattern).
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

interface AccountDirectory {

	/**
	 * The account's email and display name, or null when there is no such user.
	 *
	 * @return array{email: string, display_name: string}|null
	 */
	public function get( int $user_id ): ?array;

	/** The user id that already has this email, or 0. */
	public function owner_of( string $email ): int;

	/** Whether the account is staff (anything a member or the desk must never edit). */
	public function is_staff( int $user_id ): bool;

	/**
	 * Saves the new login email WITHOUT WordPress's own change notice.
	 *
	 * @return string '' on success, else the reason it failed.
	 */
	public function set_email( int $user_id, string $email ): string;
}
