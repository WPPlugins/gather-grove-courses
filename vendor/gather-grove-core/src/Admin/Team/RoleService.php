<?php
/**
 * Applies a role change from Team, with every guard in team-and-roles spec §6.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Admin\Team;

defined( 'ABSPATH' ) || exit;

/**
 * 🔑 §5: the submitted set is DIFFED against the person's current Gather
 * Grove roles and each change applied with add_role() / remove_role(). Never
 * set_role(), never a wholesale list — that is what silently strips an
 * instructor who is also a manager (the 2026-08-31 incident). Roles Team does
 * not offer (subscriber, a membership plugin's role) are never touched.
 *
 * Guards:
 *  - §6.2 a WordPress administrator's row is read-only;
 *  - §6.3 only roles the registry offers are applied — anything else in the
 *    request is ignored;
 *  - §6.4 the last person who can manage the team cannot lose that power;
 *  - §6.5 every change is announced on `gather_grove/activity`
 *    (kind `team.role_changed`).
 */
final class RoleService {

	public const KIND = 'team.role_changed';

	private UserGateway $users;

	public function __construct( ?UserGateway $users = null ) {
		$this->users = $users ?? new WpUserGateway();
	}

	/**
	 * Whether Team may change this person's roles.
	 */
	public function can_edit( int $user_id ): bool {
		return $user_id > 0
			&& $this->users->exists( $user_id )
			&& ! $this->users->user_can( $user_id, 'manage_options' );
	}

	/**
	 * Makes the person's Gather Grove roles exactly `$wanted` (within the
	 * assignable set).
	 *
	 * @param string[]                                $wanted     Role slugs that should be ticked.
	 * @param array<string, array<string, mixed>>     $assignable RoleRegistry::assignable().
	 * @return array{ok: bool, error?: string, added: string[], removed: string[]}
	 */
	public function apply( int $user_id, array $wanted, array $assignable, int $actor_id ): array {
		$none = [ 'added' => [], 'removed' => [] ];

		if ( ! $this->users->exists( $user_id ) ) {
			return [ 'ok' => false, 'error' => 'no_user' ] + $none;
		}
		if ( ! $this->can_edit( $user_id ) ) {
			return [ 'ok' => false, 'error' => 'protected' ] + $none;
		}

		$offered = array_keys( $assignable );
		$wanted  = array_values( array_intersect( array_unique( array_map( 'strval', $wanted ) ), $offered ) );
		$roles   = $this->users->roles( $user_id );
		$current = array_values( array_intersect( $roles, $offered ) );
		$add     = array_values( array_diff( $wanted, $current ) );
		$remove  = array_values( array_diff( $current, $wanted ) );

		if ( [] === $add && [] === $remove ) {
			return [ 'ok' => true ] + $none;
		}

		// §6.4 — never leave the studio with nobody who can manage its team.
		if ( $this->users->user_can( $user_id, Capability::CAP ) ) {
			$after = array_values( array_diff( array_merge( $roles, $add ), $remove ) );
			$keeps = false;
			foreach ( $after as $slug ) {
				if ( $this->users->role_has_cap( $slug, Capability::CAP ) ) {
					$keeps = true;
					break;
				}
			}
			if ( ! $keeps && 0 === $this->users->count_with_cap( Capability::CAP, $user_id ) ) {
				return [ 'ok' => false, 'error' => 'last_manager' ] + $none;
			}
		}

		foreach ( $add as $slug ) {
			$this->users->add_role( $user_id, $slug );
		}
		foreach ( $remove as $slug ) {
			$this->users->remove_role( $user_id, $slug );
		}

		do_action( 'gather_grove/activity', [
			'member_id'   => $user_id,
			'kind'        => self::KIND,
			'subject'     => [ 'type' => 'user', 'id' => $user_id ],
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'context'     => [
				'actor_id' => $actor_id,
				'added'    => $add,
				'removed'  => $remove,
				// Something done TO the person, not by them (activity-events §1).
				'passive'  => true,
			],
		] );

		return [ 'ok' => true, 'added' => $add, 'removed' => $remove ];
	}

	/**
	 * Gives one role to an existing account found by email — how a studio
	 * puts someone already on the site (a member, an instructor) on the team.
	 *
	 * @param array<string, array<string, mixed>> $assignable
	 * @return array{ok: bool, error?: string, user_id?: int, added: string[], removed: string[]}
	 */
	public function add_member( string $email, string $role, array $assignable, int $actor_id ): array {
		$none    = [ 'added' => [], 'removed' => [] ];
		$user_id = $this->users->find_by_email( $email );
		if ( $user_id <= 0 ) {
			return [ 'ok' => false, 'error' => 'no_account' ] + $none;
		}
		if ( ! isset( $assignable[ $role ] ) ) {
			return [ 'ok' => false, 'error' => 'bad_role' ] + $none;
		}

		$current = array_values( array_intersect( $this->users->roles( $user_id ), array_keys( $assignable ) ) );
		$result  = $this->apply( $user_id, array_merge( $current, [ $role ] ), $assignable, $actor_id );

		return $result + [ 'user_id' => $user_id ];
	}
}
