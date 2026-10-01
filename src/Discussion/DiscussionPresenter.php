<?php
/**
 * The lesson Discussion block — the §2.14 in-lesson reflection surface.
 *
 * @package GatherGrove\Courses\Discussion
 */

declare(strict_types=1);

namespace GatherGrove\Courses\Discussion;

use GatherGrove\Courses\Enrollment\AccessPolicy;
use GatherGrove\Courses\Support\Kses;
use GatherGrove\Courses\Support\MemberContext;
use GatherGrove\Courses\Support\Wording;
use GatherGrove\Courses\Support\Dates;

/**
 * Renders, under a lesson, the Reflection affordance (bundle-handshakes
 * §2.14 step 1): a note box that saves PRIVATELY by default and, when the
 * member has a share target, offers "Share with my cohort" / "…the group"
 * as an explicit, per-note opt-in (D3). Below it: the member's own notes
 * on this lesson, then the lesson's shared thread as Communities renders
 * it, then — for the course's instructor / a manager only — every
 * member's private notes, for feedback.
 *
 * Mounted on `gather_grove/courses/after_lesson_content`, the seam the
 * player froze for exactly this add-on, so it inherits the player's
 * access decisions: the hook never fires for a drip-locked lesson or a
 * non-enrolled viewer. The block itself is a plain `<section>` appended to
 * the lesson article — the player never re-mounts, so audio keeps playing
 * while the member writes (D8).
 *
 * Off unless the course's "Lesson reflections" setting is on
 * ({@see DiscussionSettings}). A preview viewer (a manager holding a
 * preview token) is not an enrolled member: they see the instructor view
 * of private notes, if any, but no note box.
 */
final class DiscussionPresenter {

	public function __construct(
		private readonly ReflectionRepository $reflections,
		private readonly CommunityBridge $bridge,
		private readonly AccessPolicy $access,
		private readonly MemberContext $member_context
	) {}

	public function register_hooks(): void {
		add_action( 'gather_grove/courses/after_lesson_content', array( $this, 'render_after_lesson' ), 10, 2 );
	}

	/**
	 * Hook callback: untyped params — cross-seam args are cast, never assumed.
	 *
	 * @param mixed $lesson    The lesson row.
	 * @param mixed $member_id The viewing Member.
	 */
	public function render_after_lesson( $lesson, $member_id ): void {
		if ( ! is_array( $lesson ) ) {
			return;
		}
		echo wp_kses( $this->render( $lesson, (int) $member_id ), Kses::allowed() );
	}

	/**
	 * @param array<string, mixed> $lesson
	 */
	public function render( array $lesson, int $member_id ): string {
		$lesson_id = (int) ( $lesson['id'] ?? 0 );
		$course_id = (int) ( $lesson['course_id'] ?? 0 );
		if ( $lesson_id <= 0 || $course_id <= 0 || $member_id <= 0 || ! DiscussionSettings::enabled( $course_id ) ) {
			return '';
		}

		$is_member  = $this->access->can_complete( $member_id, $course_id );
		$can_share  = $is_member && $this->bridge->can_share( $member_id, $course_id );
		$target     = $can_share ? $this->bridge->share_target( $member_id, $course_id ) : array( 'type' => 'none' );
		$share_word = 'cohort' === $target['type']
			? sprintf( /* translators: %s: the studio's word for a cohort, lowercase. */ __( 'Share with my %s', 'gather-grove-courses' ), Wording::lower( 'cohort' ) )
			: __( 'Share with the group', 'gather-grove-courses' );

		$html  = '<section class="gg-courses-discussion" data-gg-discussion="' . esc_attr( (string) $lesson_id ) . '" aria-labelledby="gg-courses-discussion-title-' . esc_attr( (string) $lesson_id ) . '">';
		$html .= '<h2 id="gg-courses-discussion-title-' . esc_attr( (string) $lesson_id ) . '" class="gg-courses-discussion__title">' . esc_html__( 'Reflections & discussion', 'gather-grove-courses' ) . '</h2>';

		if ( $is_member ) {
			$html .= $this->render_form( $lesson_id, $can_share, $share_word );
			$html .= $this->render_own_notes( $member_id, $lesson_id );
		}

		$thread = $this->bridge->render_discussion( $lesson_id, $member_id );
		$html  .= '<div class="gg-courses-discussion__thread" data-gg-discussion-thread>';
		$html  .= '<h3 class="gg-courses-discussion__subtitle">' . esc_html__( 'Shared with the group', 'gather-grove-courses' ) . '</h3>';
		$html  .= '' !== $thread
			? $thread
			: '<p class="gg-courses-discussion__empty">' . esc_html(
				$can_share
					? __( 'Nothing shared here yet — yours could be the first.', 'gather-grove-courses' )
					: __( 'Nothing shared here yet.', 'gather-grove-courses' )
			) . '</p>';
		$html  .= '</div>';

		$viewer_user = get_current_user_id();
		if ( DiscussionSettings::can_review( $viewer_user, $course_id ) ) {
			$html .= $this->render_instructor_view( $lesson_id, $member_id );
		}

		return $html . '</section>';
	}

	private function render_form( int $lesson_id, bool $can_share, string $share_word ): string {
		$id = 'gg-courses-reflection-' . $lesson_id;

		$html  = '<form class="gg-courses-discussion__form" method="post" data-gg-reflection-form="' . esc_attr( (string) $lesson_id ) . '">';
		$html .= '<label class="gg-courses-discussion__label" for="' . esc_attr( $id ) . '">' . esc_html__( 'A question, a noticing, a reflection…', 'gather-grove-courses' ) . '</label>';
		$html .= '<textarea id="' . esc_attr( $id ) . '" name="content" rows="3" maxlength="' . esc_attr( (string) ReflectionRepository::MAX_LENGTH ) . '" class="gg-courses-discussion__input"></textarea>';
		$html .= '<div class="gg-courses-discussion__actions">';
		$html .= '<button type="submit" class="gg-courses-discussion__button gg-courses-discussion__button--private" data-gg-reflection-save="private">' . esc_html__( 'Save privately', 'gather-grove-courses' ) . '</button>';
		if ( $can_share ) {
			$html .= '<button type="submit" class="gg-courses-discussion__button gg-courses-discussion__button--share" data-gg-reflection-save="share">' . esc_html( $share_word ) . '</button>';
			$html .= '<p class="gg-courses-discussion__hint">' . esc_html__( 'Private notes are yours (and your instructor’s). Sharing posts it to the group, where others can reply.', 'gather-grove-courses' ) . '</p>';
		} else {
			$html .= '<p class="gg-courses-discussion__hint">' . esc_html__( 'Private notes are yours (and your instructor’s).', 'gather-grove-courses' ) . '</p>';
		}
		$html .= '</div>';
		$html .= '<p class="gg-courses-discussion__status" role="status" aria-live="polite"></p>';
		$html .= '</form>';

		return $html;
	}

	private function render_own_notes( int $member_id, int $lesson_id ): string {
		$notes = $this->reflections->for_member_lesson( $member_id, $lesson_id );

		$html  = '<div class="gg-courses-discussion__own" data-gg-reflection-list>';
		$html .= '<h3 class="gg-courses-discussion__subtitle' . ( array() === $notes ? ' is-hidden' : '' ) . '" data-gg-reflection-list-title>' . esc_html( sprintf( /* translators: %s: the studio's word for a lesson, lowercase. */ __( 'My notes on this %s', 'gather-grove-courses' ), Wording::lower( 'lesson' ) ) ) . '</h3>';
		foreach ( $notes as $note ) {
			$html .= self::note_html( $note, true );
		}
		$html .= '</div>';

		return $html;
	}

	private function render_instructor_view( int $lesson_id, int $viewer_member_id ): string {
		$notes = array_values(
			array_filter(
				$this->reflections->for_lesson( $lesson_id ),
				static fn ( array $note ): bool => $note['member_id'] !== $viewer_member_id
			)
		);

		// One user query for the page, not one per note. `for_lesson()` is
		// capped at 200 rows, so an instructor opening a popular lesson on a
		// 2,000-member site was issuing up to 200 user + 200 usermeta reads to
		// draw one panel — on the exact page they use most.
		if ( array() !== $notes ) {
			cache_users( array_values( array_unique( array_map( static fn ( array $n ): int => (int) $n['member_id'], $notes ) ) ) );
		}

		$html  = '<details class="gg-courses-discussion__review">';
		$html .= '<summary class="gg-courses-discussion__subtitle">' . esc_html(
			sprintf(
				/* translators: %d: number of private notes. */
				_n( 'Private notes from members (%d) — instructor view', 'Private notes from members (%d) — instructor view', count( $notes ), 'gather-grove-courses' ),
				count( $notes )
			)
		) . '</summary>';
		if ( array() === $notes ) {
			$html .= '<p class="gg-courses-discussion__empty">' . esc_html( sprintf( /* translators: %s: the studio's word for a lesson, lowercase. */ __( 'No private notes on this %s yet.', 'gather-grove-courses' ), Wording::lower( 'lesson' ) ) ) . '</p>';
		}
		foreach ( $notes as $note ) {
			// 🚨 Resolved HERE, through the seam — never inside note_html()
			// with `get_userdata( $note['member_id'] )`, which is what this
			// did. A `wp_gg_members.id` is not a WP user id; it only looks
			// like one while the two spaces are identity, and the moment the
			// Member-extraction owner registers the real resolver this line
			// would print the WRONG member's name above someone's private
			// journal entry — a PII mis-attribution on the most sensitive
			// surface in the plugin. `note_html()` stays pure markup so the
			// identity decision has exactly one home.
			$html .= self::note_html( $note, false, $this->member_context->display_name_for_member( (int) $note['member_id'] ) );
		}
		$html .= '</details>';

		return $html;
	}

	/**
	 * Who wrote a shared note when the name is unknown: "A member", or "A
	 * student" / "An apprentice" once the studio renames its members.
	 */
	private static function anonymous_author(): string {
		return Wording::renamed( 'member' )
			? ucfirst( Wording::with_article( 'member' ) )
			: __( 'A member', 'gather-grove-courses' );
	}

	/**
	 * One private note. Public so the REST client gets identical markup to
	 * append after a save. `$own` adds the delete control and omits the
	 * author line (the member knows who wrote their own note).
	 *
	 * @param array<string, mixed> $note
	 */
	public static function note_html( array $note, bool $own, string $author_name = '' ): string {
		$html  = '<article class="gg-courses-discussion__note' . ( null !== $note['shared_post_id'] ? ' is-shared' : '' ) . '" data-gg-reflection="' . esc_attr( (string) $note['id'] ) . '">';
		$html .= '<p class="gg-courses-discussion__meta">';
		if ( ! $own ) {
			$html .= '<span class="gg-courses-discussion__author">' . esc_html( '' !== $author_name ? $author_name : self::anonymous_author() ) . '</span> ';
		}
		$html .= '<time datetime="' . esc_attr( (string) $note['created_at'] ) . '">' . esc_html( Dates::format_utc( (string) $note['created_at'] ) ) . '</time>';
		if ( null !== $note['shared_post_id'] ) {
			$html .= ' <span class="gg-courses-discussion__badge">' . esc_html__( 'Shared', 'gather-grove-courses' ) . '</span>';
		}
		if ( $own ) {
			$html .= ' <button type="button" class="gg-courses-discussion__delete" data-gg-reflection-delete="' . esc_attr( (string) $note['id'] ) . '">' . esc_html__( 'Delete', 'gather-grove-courses' ) . '</button>';
		}
		$html .= '</p>';
		$html .= '<div class="gg-courses-discussion__body">' . wp_kses_post( wpautop( (string) $note['content'] ) ) . '</div>';

		return $html . '</article>';
	}
}
