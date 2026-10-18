<?php
/**
 * UserGateway on WordPress.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Team;

defined( 'ABSPATH' ) || exit;

final class WpUserGateway implements UserGateway {

	public function exists( int $user_id ): bool {
		return $user_id > 0 && false !== get_userdata( $user_id );
	}

	/** @return string[] */
	public function roles( int $user_id ): array {
		$user = get_userdata( $user_id );
		return $user ? array_values( array_map( 'strval', (array) $user->roles ) ) : [];
	}

	public function user_can( int $user_id, string $cap ): bool {
		return user_can( $user_id, $cap );
	}

	public function role_has_cap( string $role, string $cap ): bool {
		$r = get_role( $role );
		return $r && $r->has_cap( $cap );
	}

	public function count_with_cap( string $cap, int $except_user_id ): int {
		$ids = get_users( [
			'capability' => $cap,
			'fields'     => 'ID',
			'number'     => 2,
			'exclude'    => [ $except_user_id ],
		] );
		return count( (array) $ids );
	}

	public function add_role( int $user_id, string $role ): void {
		$user = get_userdata( $user_id );
		if ( $user ) {
			$user->add_role( $role );
		}
	}

	public function remove_role( int $user_id, string $role ): void {
		$user = get_userdata( $user_id );
		if ( $user ) {
			$user->remove_role( $role );
		}
	}

	public function find_by_email( string $email ): int {
		$user = get_user_by( 'email', sanitize_email( $email ) );
		return $user ? (int) $user->ID : 0;
	}
}
