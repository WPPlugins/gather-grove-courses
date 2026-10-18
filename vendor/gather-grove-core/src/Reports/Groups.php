<?php
/**
 * The Reports hub's fixed groups (reports-hub spec §3, ADR 0018 point 2).
 *
 * @package GatherGrove\Core\Reports
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Reports;

use GatherGrove\Core\Vocabulary\Vocabulary;

defined( 'ABSPATH' ) || exit;

/**
 * Groups are the studio's questions, not the plugins' names. Core owns the
 * list: a plugin places each section in one of these and can never add one.
 * A new group is a core decision recorded in the spec.
 */
final class Groups {

	public const OVERVIEW  = 'overview';
	public const MONEY     = 'money';
	public const PEOPLE    = 'people';
	public const CLASSES   = 'classes';
	public const COURSES   = 'courses';
	public const COMMUNITY = 'community';
	public const MARKETING = 'marketing';
	public const TEAM      = 'team';

	/**
	 * Group id => sort weight (spec §3).
	 *
	 * @var array<string, int>
	 */
	public const ORDER = array(
		self::OVERVIEW  => 0,
		self::MONEY     => 10,
		self::PEOPLE    => 20,
		self::CLASSES   => 30,
		self::COURSES   => 40,
		self::COMMUNITY => 50,
		self::MARKETING => 60,
		self::TEAM      => 70,
	);

	private function __construct() {
	}

	/**
	 * Every group id, in display order.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_keys( self::ORDER );
	}

	/**
	 * Whether a string is one of the fixed group ids.
	 *
	 * @param mixed $id A candidate group id.
	 */
	public static function is_valid( $id ): bool {
		return is_string( $id ) && isset( self::ORDER[ $id ] );
	}

	/**
	 * The group's label, translated. Called at render time only.
	 *
	 * "Classes & appointments" uses the studio's own word for classes when a
	 * plugin registered the `class` term with Vocabulary (spec §5.8).
	 *
	 * @param string $id A group id.
	 */
	public static function label( string $id ): string {
		switch ( $id ) {
			case self::OVERVIEW:
				return __( 'Overview', 'gather-grove-core' );
			case self::MONEY:
				return __( 'Money', 'gather-grove-core' );
			case self::PEOPLE:
				return __( 'Clients & members', 'gather-grove-core' );
			case self::CLASSES:
				if ( Vocabulary::has( 'class' ) ) {
					return sprintf(
						/* translators: %s: the studio's plural word for classes, e.g. "Sessions". */
						__( '%s & appointments', 'gather-grove-core' ),
						Vocabulary::plural( 'class' )
					);
				}
				return __( 'Classes & appointments', 'gather-grove-core' );
			case self::COURSES:
				return __( 'Courses', 'gather-grove-core' );
			case self::COMMUNITY:
				return __( 'Community', 'gather-grove-core' );
			case self::MARKETING:
				return __( 'Marketing', 'gather-grove-core' );
			case self::TEAM:
				return __( 'Team', 'gather-grove-core' );
		}

		return $id;
	}

	/**
	 * The question a group answers — the intro line under its tab.
	 *
	 * @param string $id A group id.
	 */
	public static function question( string $id ): string {
		switch ( $id ) {
			case self::OVERVIEW:
				return __( 'How are we doing, at a glance?', 'gather-grove-core' );
			case self::MONEY:
				return __( 'What came in, what is owed, what went back?', 'gather-grove-core' );
			case self::PEOPLE:
				return __( 'Who are our people, and are they staying?', 'gather-grove-core' );
			case self::CLASSES:
				return __( 'Are classes filling, and do people show up?', 'gather-grove-core' );
			case self::COURSES:
				return __( 'Are people enrolling, progressing and finishing?', 'gather-grove-core' );
			case self::COMMUNITY:
				return __( 'Is the community alive?', 'gather-grove-core' );
			case self::MARKETING:
				return __( 'What is bringing people in?', 'gather-grove-core' );
			case self::TEAM:
				return __( 'What is the staff doing, and what are they owed?', 'gather-grove-core' );
		}

		return '';
	}
}
