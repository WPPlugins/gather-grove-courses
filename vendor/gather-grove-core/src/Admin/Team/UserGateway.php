<?php
/**
 * The WordPress user/role calls RoleService makes — an interface so the
 * guards are unit-testable without WordPress.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Team;

defined( 'ABSPATH' ) || exit;

interface UserGateway {

	public function exists( int $user_id ): bool;

	/** @return string[] */
	public function roles( int $user_id ): array;

	public function user_can( int $user_id, string $cap ): bool;

	public function role_has_cap( string $role, string $cap ): bool;

	/** Users holding `$cap`, not counting `$except_user_id`. */
	public function count_with_cap( string $cap, int $except_user_id ): int;

	public function add_role( int $user_id, string $role ): void;

	public function remove_role( int $user_id, string $role ): void;

	/** 0 when no account has that email. */
	public function find_by_email( string $email ): int;
}
