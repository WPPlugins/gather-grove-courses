<?php
/**
 * WordPress's own emails, tagged so they are announced like any other.
 *
 * @package GatherGrove\Core\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Messages;

defined( 'ABSPATH' ) || exit;

/**
 * Tags the emails WordPress itself sends — a password reset, a new-user
 * welcome, an admin's "password changed" notice — with a `wordpress.*` key,
 * so {@see SentTracker} announces them on {@see MessageRegistry::ACTION_SENT}
 * and Pulse's sent-mail list can say "Password reset" instead of a subject
 * line. core 0.70.0; bundle-handshakes §2.16 step 9.
 *
 * ## Why WordPress's own filters, not the subject
 *
 * Every one of these emails passes through a filter that hands over its
 * `headers` before `wp_mail()` is called. Appending {@see MessageRegistry::tag()}
 * there is exact. A subject line is translated, customised by plugins, and
 * changes between WordPress versions.
 *
 * ## 🚨 Only an existing `headers` value is changed
 *
 * `retrieve_password()` reads its array POSITIONALLY
 * (`list( $to, $subject, $message, $headers ) = array_values( … )`), so a key
 * is never added — only the value already there is extended. A string stays a
 * string; an array stays an array.
 *
 * Hooked at `PHP_INT_MAX`, after any plugin that rewrites the same email, so
 * a rewrite that replaces the headers wholesale does not drop the tag. If the
 * tag is lost anyway (a `wp_mail` filter that rebuilds headers), the email is
 * still announced — as untagged mail, with its subject.
 *
 * These keys are NOT registered with {@see MessageRegistry}: registered
 * messages can be switched off or covered, and a password reset must never be.
 *
 * @since 0.70.0
 */
final class WordPressMail {

	/** Every key's prefix: `wordpress.password_reset`. */
	public const PREFIX = 'wordpress.'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- a lowercase message key, not the product name.

	/** Keys whose recipient is the site's staff, not a member. */
	private const STAFF = array(
		self::PREFIX . 'new_user_admin',
		self::PREFIX . 'password_changed_admin',
		self::PREFIX . 'admin_email_changed',
		self::PREFIX . 'core_update',
		self::PREFIX . 'plugin_update',
		self::PREFIX . 'recovery_mode',
		self::PREFIX . 'privacy_request_confirmed',
		self::PREFIX . 'comment_notification',
		self::PREFIX . 'comment_moderation',
	);

	private function __construct() {
	}

	/**
	 * Wire the filters. Called once, from the winning core copy's bootstrap.
	 */
	public static function register_hooks(): void {
		// An array with a `headers` value, and the user it is about.
		add_filter( 'retrieve_password_notification_email', array( self::class, 'password_reset' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_new_user_notification_email', array( self::class, 'new_user' ), PHP_INT_MAX, 2 );
		add_filter( 'password_change_email', array( self::class, 'password_changed' ), PHP_INT_MAX, 2 );
		add_filter( 'email_change_email', array( self::class, 'email_changed' ), PHP_INT_MAX, 2 );

		// An array with a `headers` value, to the site's staff.
		add_filter( 'wp_new_user_notification_email_admin', array( self::class, 'new_user_admin' ), PHP_INT_MAX, 1 );
		add_filter( 'wp_password_change_notification_email', array( self::class, 'password_changed_admin' ), PHP_INT_MAX, 1 );
		add_filter( 'site_admin_email_change_email', array( self::class, 'admin_email_changed' ), PHP_INT_MAX, 1 );
		add_filter( 'auto_core_update_email', array( self::class, 'core_update' ), PHP_INT_MAX, 1 );
		add_filter( 'auto_plugin_theme_update_email', array( self::class, 'plugin_update' ), PHP_INT_MAX, 1 );
		add_filter( 'recovery_mode_email', array( self::class, 'recovery_mode' ), PHP_INT_MAX, 1 );

		// The headers themselves.
		add_filter( 'user_request_action_email_headers', array( self::class, 'privacy_request' ), PHP_INT_MAX, 1 );
		add_filter( 'user_request_confirmed_email_headers', array( self::class, 'privacy_request_confirmed' ), PHP_INT_MAX, 1 );
		add_filter( 'wp_privacy_personal_data_email_headers', array( self::class, 'privacy_export_ready' ), PHP_INT_MAX, 1 );
		add_filter( 'user_erasure_fulfillment_email_headers', array( self::class, 'privacy_erasure_done' ), PHP_INT_MAX, 1 );
		add_filter( 'comment_notification_headers', array( self::class, 'comment_notification' ), PHP_INT_MAX, 1 );
		add_filter( 'comment_moderation_headers', array( self::class, 'comment_moderation' ), PHP_INT_MAX, 1 );
	}

	/**
	 * Every key this class tags, with its label and audience.
	 *
	 * @return array<string, array{label:string, audience:string}>
	 */
	public static function types(): array {
		$labels = array(
			self::PREFIX . 'password_reset'            => __( 'Password reset', 'gather-grove-core' ),
			self::PREFIX . 'new_user'                  => __( 'New account details', 'gather-grove-core' ),
			self::PREFIX . 'password_changed'          => __( 'Password changed', 'gather-grove-core' ),
			self::PREFIX . 'email_changed'             => __( 'Email address changed', 'gather-grove-core' ),
			// Sent by Gather Grove's own email change (Identity\EmailChangeNotice, 0.79.0).
			self::PREFIX . 'email_changed_new'         => __( 'Email address changed (to the new address)', 'gather-grove-core' ),
			// Sent by Gather Grove before an unsubscribe is undone (Consent\Reconfirm, 0.86.0).
			self::PREFIX . 'marketing_reconfirm'       => __( 'Confirm marketing email again', 'gather-grove-core' ),
			self::PREFIX . 'new_user_admin'            => __( 'New user registered (to staff)', 'gather-grove-core' ),
			self::PREFIX . 'password_changed_admin'    => __( 'Password changed (to staff)', 'gather-grove-core' ),
			self::PREFIX . 'admin_email_changed'       => __( 'Site admin email changed', 'gather-grove-core' ),
			self::PREFIX . 'core_update'               => __( 'WordPress update notice', 'gather-grove-core' ),
			self::PREFIX . 'plugin_update'             => __( 'Plugin and theme update notice', 'gather-grove-core' ),
			self::PREFIX . 'recovery_mode'             => __( 'Site error (recovery mode)', 'gather-grove-core' ),
			self::PREFIX . 'privacy_request'           => __( 'Privacy request confirmation', 'gather-grove-core' ),
			self::PREFIX . 'privacy_request_confirmed' => __( 'Privacy request confirmed (to staff)', 'gather-grove-core' ),
			self::PREFIX . 'privacy_export_ready'      => __( 'Personal data export ready', 'gather-grove-core' ),
			self::PREFIX . 'privacy_erasure_done'      => __( 'Personal data erased', 'gather-grove-core' ),
			self::PREFIX . 'comment_notification'      => __( 'New comment', 'gather-grove-core' ),
			self::PREFIX . 'comment_moderation'        => __( 'Comment awaiting moderation', 'gather-grove-core' ),
		);

		$out = array();
		foreach ( $labels as $key => $label ) {
			$out[ $key ] = array(
				'label'    => $label,
				'audience' => in_array( $key, self::STAFF, true ) ? MessageRegistry::AUDIENCE_STAFF : MessageRegistry::AUDIENCE_MEMBERS,
			);
		}

		return $out;
	}

	/**
	 * @param mixed $email     `to`, `subject`, `message`, `headers`.
	 * @param mixed $key       The reset key (unused — it lives in the body, which is never read).
	 * @param mixed $user_login Login (unused).
	 * @param mixed $user_data The WP_User.
	 * @return mixed
	 */
	public static function password_reset( $email, $key = '', $user_login = '', $user_data = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WordPress's signature.
		return self::tag_email( $email, self::PREFIX . 'password_reset', self::user_id( $user_data ) );
	}

	/**
	 * @param mixed $email `to`, `subject`, `message`, `headers`.
	 * @param mixed $user  The WP_User.
	 * @return mixed
	 */
	public static function new_user( $email, $user = null ) {
		return self::tag_email( $email, self::PREFIX . 'new_user', self::user_id( $user ) );
	}

	/**
	 * @param mixed $email `to`, `subject`, `message`, `headers`.
	 * @param mixed $user  The user's row before the change, as an array.
	 * @return mixed
	 */
	public static function password_changed( $email, $user = null ) {
		return self::tag_email( $email, self::PREFIX . 'password_changed', self::user_id( $user ) );
	}

	/**
	 * Sent to the OLD address.
	 *
	 * @param mixed $email `to`, `subject`, `message`, `headers`.
	 * @param mixed $user  The user's row before the change, as an array.
	 * @return mixed
	 */
	public static function email_changed( $email, $user = null ) {
		return self::tag_email( $email, self::PREFIX . 'email_changed', self::user_id( $user ) );
	}

	/**
	 * @param mixed $email `to`, `subject`, `message`, `headers`.
	 * @return mixed
	 */
	public static function new_user_admin( $email ) {
		return self::tag_email( $email, self::PREFIX . 'new_user_admin' );
	}

	/**
	 * @param mixed $email `to`, `subject`, `message`, `headers`.
	 * @return mixed
	 */
	public static function password_changed_admin( $email ) {
		return self::tag_email( $email, self::PREFIX . 'password_changed_admin' );
	}

	/**
	 * @param mixed $email `to`, `subject`, `message`, `headers`.
	 * @return mixed
	 */
	public static function admin_email_changed( $email ) {
		return self::tag_email( $email, self::PREFIX . 'admin_email_changed' );
	}

	/**
	 * @param mixed $email `to`, `subject`, `body`, `headers`.
	 * @return mixed
	 */
	public static function core_update( $email ) {
		return self::tag_email( $email, self::PREFIX . 'core_update' );
	}

	/**
	 * @param mixed $email `to`, `subject`, `body`, `headers`.
	 * @return mixed
	 */
	public static function plugin_update( $email ) {
		return self::tag_email( $email, self::PREFIX . 'plugin_update' );
	}

	/**
	 * @param mixed $email `to`, `subject`, `message`, `headers`, `attachments`.
	 * @return mixed
	 */
	public static function recovery_mode( $email ) {
		return self::tag_email( $email, self::PREFIX . 'recovery_mode' );
	}

	/**
	 * @param mixed $headers String or array.
	 * @return mixed
	 */
	public static function privacy_request( $headers ) {
		return self::tag_headers( $headers, self::PREFIX . 'privacy_request' );
	}

	/**
	 * @param mixed $headers String or array.
	 * @return mixed
	 */
	public static function privacy_request_confirmed( $headers ) {
		return self::tag_headers( $headers, self::PREFIX . 'privacy_request_confirmed' );
	}

	/**
	 * @param mixed $headers String or array.
	 * @return mixed
	 */
	public static function privacy_export_ready( $headers ) {
		return self::tag_headers( $headers, self::PREFIX . 'privacy_export_ready' );
	}

	/**
	 * @param mixed $headers String or array.
	 * @return mixed
	 */
	public static function privacy_erasure_done( $headers ) {
		return self::tag_headers( $headers, self::PREFIX . 'privacy_erasure_done' );
	}

	/**
	 * @param mixed $headers String.
	 * @return mixed
	 */
	public static function comment_notification( $headers ) {
		return self::tag_headers( $headers, self::PREFIX . 'comment_notification' );
	}

	/**
	 * @param mixed $headers String.
	 * @return mixed
	 */
	public static function comment_moderation( $headers ) {
		return self::tag_headers( $headers, self::PREFIX . 'comment_moderation' );
	}

	/**
	 * Extend an email array's existing `headers` value. An array without one
	 * (a plugin replaced the whole thing) is returned unchanged.
	 *
	 * @param mixed $email The filtered email array.
	 * @return mixed
	 */
	private static function tag_email( $email, string $key, int $user_id = 0 ) {
		if ( ! is_array( $email ) || ! array_key_exists( 'headers', $email ) ) {
			return $email;
		}

		$email['headers'] = self::tag_headers( $email['headers'], $key, $user_id );

		return $email;
	}

	/**
	 * `$headers` plus the tag lines, in the same form.
	 *
	 * @param mixed $headers String, array, or anything a plugin left there.
	 * @return mixed
	 */
	private static function tag_headers( $headers, string $key, int $user_id = 0 ) {
		$lines = MessageRegistry::tag( $key, $user_id > 0 ? array( 'user_id' => $user_id ) : array() );

		if ( is_array( $headers ) ) {
			return array_merge( $headers, $lines );
		}

		if ( null === $headers || '' === $headers ) {
			return implode( "\n", $lines );
		}

		if ( is_string( $headers ) ) {
			return rtrim( $headers, "\r\n" ) . "\n" . implode( "\n", $lines );
		}

		return $headers;
	}

	/**
	 * A user id from a WP_User or a user row.
	 *
	 * @param mixed $user WP_User, an array with `ID`, or anything else.
	 */
	private static function user_id( $user ): int {
		if ( is_object( $user ) && isset( $user->ID ) && is_numeric( $user->ID ) ) {
			return (int) $user->ID;
		}

		if ( is_array( $user ) && isset( $user['ID'] ) && is_numeric( $user['ID'] ) ) {
			return (int) $user['ID'];
		}

		return 0;
	}
}
