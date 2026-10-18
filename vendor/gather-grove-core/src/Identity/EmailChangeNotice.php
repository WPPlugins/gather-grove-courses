<?php
/**
 * The two emails a login-email change sends: one to the OLD address ("your
 * email was changed — not you? tell the studio") and one to the NEW address
 * ("this is now your email", which also shows up a typo at once).
 *
 * Security mail, like a password reset: tagged for the message log
 * ({@see \GatherGrove\Core\Messages\WordPressMail::types()}) but never
 * registered, so no setting can switch it off. Rendered in the studio's
 * email chrome: a plugin answers `gather_grove/member/email_change_styles`
 * with its resolved email styles; core's defaults otherwise.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Identity;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Email\Layout;
use GatherGrove\Core\Email\Styles;
use GatherGrove\Core\Messages\MessageRegistry;
use GatherGrove\Core\Messages\WordPressMail;

final class EmailChangeNotice {

	/** Message-log keys (labels live in WordPressMail::types()). */
	public const KEY_OLD = WordPressMail::PREFIX . 'email_changed';
	public const KEY_NEW = WordPressMail::PREFIX . 'email_changed_new';

	/**
	 * Sends both notices. Each send is independent: a failure on one never
	 * stops the other.
	 *
	 * @param array{actor_role: string, notify_old?: bool} $context
	 * @return array{old: bool, new: bool}
	 */
	public static function send( int $user_id, string $old_email, string $new_email, array $context ): array {
		/**
		 * The studio's name in the notices (a plugin returns its own studio-name
		 * setting; the site title otherwise).
		 *
		 * @param string $name
		 */
		$studio   = (string) apply_filters( 'gather_grove/member/email_change_studio_name', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		$by_staff = EmailChange::ROLE_MEMBER !== ( $context['actor_role'] ?? '' );

		$old_body = $by_staff
			? sprintf(
				/* translators: 1: studio name, 2: new email address */
				__( '%1$s updated the email address on your account to %2$s. From now on, sign in and reset your password with the new address.', 'gather-grove-core' ),
				$studio,
				$new_email
			)
			: sprintf(
				/* translators: 1: studio name, 2: new email address */
				__( 'The email address on your %1$s account was changed to %2$s. From now on, sign in and reset your password with the new address.', 'gather-grove-core' ),
				$studio,
				$new_email
			);

		// Not after a typo fix: the old address may be a stranger's.
		$sent_old = false !== ( $context['notify_old'] ?? true ) && '' !== $old_email && is_email( $old_email )
			? self::mail(
				$old_email,
				__( 'Your email address was changed', 'gather-grove-core' ),
				array( $old_body, __( 'If you didn’t ask for this, please contact the studio straight away.', 'gather-grove-core' ) ),
				self::KEY_OLD,
				$user_id
			)
			: false;

		$sent_new = self::mail(
			$new_email,
			__( 'This is now the email on your account', 'gather-grove-core' ),
			array(
				sprintf(
					/* translators: %s: studio name */
					__( 'This address is now the email on your %s account. Use it to sign in and to reset your password.', 'gather-grove-core' ),
					$studio
				),
				__( 'If this isn’t you, please let the studio know.', 'gather-grove-core' ),
			),
			self::KEY_NEW,
			$user_id
		);

		return array(
			'old' => $sent_old,
			'new' => $sent_new,
		);
	}

	/**
	 * @param string[] $paragraphs Plain text, escaped here.
	 */
	private static function mail( string $to, string $subject, array $paragraphs, string $key, int $user_id ): bool {
		$content = '';
		foreach ( $paragraphs as $p ) {
			$content .= '<p>' . esc_html( $p ) . '</p>';
		}

		/**
		 * The email styles the notice is drawn in — a plugin returns its
		 * studio's resolved email styles so the notice matches the rest of
		 * its mail.
		 *
		 * @param array<string, string|int> $styles Core's defaults.
		 */
		$styles = (array) apply_filters( 'gather_grove/member/email_change_styles', Styles::resolve( array() ) );

		$html    = Layout::render(
			$content,
			Styles::resolve( $styles ),
			array(
				'subject'     => $subject,
				'studio_name' => (string) apply_filters( 'gather_grove/member/email_change_studio_name', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
			)
		);
		$headers = array_merge(
			array( 'Content-Type: text/html; charset=UTF-8' ),
			MessageRegistry::tag( $key, array( 'user_id' => $user_id ) )
		);

		return (bool) wp_mail( $to, $subject, $html, $headers );
	}
}
