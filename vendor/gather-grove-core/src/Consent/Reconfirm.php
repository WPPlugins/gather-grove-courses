<?php
/**
 * Double opt-in before an unsubscribe is undone.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Core\Email\Layout;
use GatherGrove\Core\Email\Styles;
use GatherGrove\Core\Messages\MessageRegistry;
use GatherGrove\Core\Messages\WordPressMail;

/**
 * An address that unsubscribed or reported spam comes off the suppression
 * list only when the PERSON confirms from that mailbox (member lifecycle spec
 * §3.5, Rob 2026-10-18).
 *
 * A "yes" recorded anywhere else (a ticked box at checkout, the My Account
 * switch, staff at the desk) still records the grant, but the address stays
 * suppressed: `may_send()` keeps saying no, and this sends one email with a
 * link. Only the link lifts it.
 *
 * - **The link opens a page with a button**, and only the button (a POST)
 *   lifts the suppression. Mail scanners (Outlook Safe Links and the like)
 *   open every link in an email; a GET that changed state would re-subscribe
 *   people who never clicked.
 * - **The token** is 32 random characters; only its sha256 is stored, in user
 *   meta {@see META}, with the channel and an expiry ({@see TTL}). A new
 *   request replaces it.
 * - **Rate-limited**: no second email within {@see RESEND_AFTER}, and at most
 *   {@see MAX_PER_DAY} a day, so a ticked box on every booking does not fill
 *   the mailbox.
 * - **Never a bounce.** A permanent bounce is not a choice; no confirmation
 *   makes the address deliverable, so nothing is sent for it.
 * - **Security mail**, like the email-change notice: tagged for the message
 *   log, never registered, so no setting can switch it off — and not
 *   marketing, so the suppression it is about never blocks it.
 *
 * @since 0.86.0
 */
final class Reconfirm {

	/** User meta: `{ hash, channel, expires, sent: int[] }`. */
	public const META = 'gg_consent_reconfirm';

	/** The query argument the link carries. */
	public const QUERY_TOKEN = 'gg_consent_confirm';

	/** The query argument naming the account. */
	public const QUERY_USER = 'gg_member';

	/** Message-log key. */
	public const KEY = WordPressMail::PREFIX . 'marketing_reconfirm';

	public const TTL          = 7 * DAY_IN_SECONDS;
	public const RESEND_AFTER = 10 * MINUTE_IN_SECONDS;
	public const MAX_PER_DAY  = 3;

	/** Fired once the person confirmed and the address came off the list. */
	public const EVENT_CONFIRMED = 'gather_grove/consent/reconfirmed';

	/**
	 * Test seam: `fn( int $user_id, string $to, string $url ): bool` in place
	 * of the real email.
	 *
	 * @var callable|null
	 */
	private static $mailer = null;

	private function __construct() {}

	/**
	 * Swap the mailer (tests); null restores the real one.
	 *
	 * @param callable|null $mailer `fn( int $user_id, string $to, string $url ): bool`.
	 * @return void
	 */
	public static function use_mailer( ?callable $mailer ): void {
		self::$mailer = $mailer;
	}

	/**
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ), 0, 0 );
	}

	/**
	 * Whether the address has an opt-out only its owner can undo.
	 *
	 * @param string $address An email address.
	 * @param string $channel A `Consent::CHANNEL_*` constant.
	 * @return bool
	 */
	public static function needed( string $address, string $channel ): bool {
		return array() !== array_intersect( Suppressions::reasons( $address, $channel ), Suppressions::OPT_OUT_REASONS );
	}

	/**
	 * Whether this member has a confirmation link out that hasn't expired.
	 *
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function pending( int $user_id ): bool {
		$state = self::state( $user_id );

		return null !== $state && (int) $state['expires'] > time();
	}

	/**
	 * Send (or, within the limits, skip) the confirmation email.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $address The account's email address.
	 * @param string $channel A `Consent::CHANNEL_*` constant (email only today).
	 * @return bool True when an email went out.
	 */
	public static function request( int $user_id, string $address, string $channel ): bool {
		if ( $user_id <= 0 || Consent::CHANNEL_EMAIL !== $channel || ! is_email( $address ) ) {
			return false;
		}

		$now   = time();
		$state = self::state( $user_id );
		$sent  = array_values(
			array_filter(
				array_map( 'intval', (array) ( $state['sent'] ?? array() ) ),
				static fn( int $at ): bool => $at > $now - DAY_IN_SECONDS
			)
		);

		if ( array() !== $sent && max( $sent ) > $now - self::RESEND_AFTER ) {
			return false;
		}
		if ( count( $sent ) >= self::MAX_PER_DAY ) {
			return false;
		}

		$token  = wp_generate_password( 32, false, false );
		$sent[] = $now;

		update_user_meta(
			$user_id,
			self::META,
			array(
				'hash'    => hash( 'sha256', $token ),
				'channel' => $channel,
				'expires' => $now + self::TTL,
				'sent'    => $sent,
			)
		);

		$url = self::url( $user_id, $token );

		return null !== self::$mailer ? (bool) ( self::$mailer )( $user_id, $address, $url ) : self::mail( $user_id, $address, $url );
	}

	/**
	 * The confirmation link.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $token   The raw token.
	 * @return string
	 */
	public static function url( int $user_id, string $token ): string {
		return add_query_arg(
			array(
				self::QUERY_TOKEN => $token,
				self::QUERY_USER  => $user_id,
			),
			home_url( '/' )
		);
	}

	/**
	 * Confirm with a token: lift the opt-out, forget the token.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $token   The raw token from the link.
	 * @return bool True when the address came off the list.
	 */
	public static function confirm( int $user_id, string $token ): bool {
		$state = self::state( $user_id );

		if ( null === $state || '' === $token || (int) $state['expires'] <= time() || ! hash_equals( (string) $state['hash'], hash( 'sha256', $token ) ) ) {
			return false;
		}

		$channel = (string) $state['channel'];
		$email   = Consent::email_of( $user_id );
		delete_user_meta( $user_id, self::META );

		if ( '' === $email ) {
			return false;
		}

		Suppressions::lift( $email, $channel, Suppressions::OPT_OUT_REASONS );

		/**
		 * The person confirmed from their mailbox: their address is off the
		 * suppression list and marketing email may go again.
		 *
		 * @since 0.86.0
		 *
		 * @param int    $user_id WP user ID.
		 * @param string $channel A `Consent::CHANNEL_*` constant.
		 */
		do_action( self::EVENT_CONFIRMED, $user_id, $channel );

		return true;
	}

	/**
	 * `template_redirect`: the link's page (GET) and its button (POST).
	 *
	 * @param callable|null $finish Test seam: receives ( $title, $html ) instead of wp_die().
	 * @return void
	 */
	public static function maybe_handle( $finish = null ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the token is the secret; a nonce would tie the page to a session the person doesn't have.
		$source = 'post' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ? $_POST : $_GET;
		if ( ! isset( $source[ self::QUERY_TOKEN ] ) ) {
			return;
		}

		$token   = sanitize_text_field( wp_unslash( (string) $source[ self::QUERY_TOKEN ] ) );
		$user_id = isset( $source[ self::QUERY_USER ] ) ? absint( $source[ self::QUERY_USER ] ) : 0;
		$posted  = $source === $_POST;
		// phpcs:enable WordPress.Security.NonceVerification

		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		$studio = self::studio();
		$state  = self::state( $user_id );
		$valid  = null !== $state && (int) $state['expires'] > time() && hash_equals( (string) $state['hash'], hash( 'sha256', $token ) );

		if ( ! $valid ) {
			self::page(
				__( 'This link has expired', 'gather-grove-core' ),
				'<p>' . esc_html__( 'This confirmation link has expired or was already used. To get emails again, turn them back on from your account and we’ll send a new link.', 'gather-grove-core' ) . '</p>',
				$finish
			);
			return;
		}

		if ( $posted && self::confirm( $user_id, $token ) ) {
			self::page(
				__( 'You’re subscribed again', 'gather-grove-core' ),
				'<p>' . esc_html(
					sprintf(
						/* translators: %s: studio name */
						__( 'Thanks! You’ll get news and offers from %s by email again. You can unsubscribe at any time from the link in any of them.', 'gather-grove-core' ),
						$studio
					)
				) . '</p>',
				$finish
			);
			return;
		}

		$form = '<p>' . esc_html(
			sprintf(
				/* translators: %s: studio name */
				__( 'You unsubscribed from %s’s emails earlier. Do you want to get news and offers by email again?', 'gather-grove-core' ),
				$studio
			)
		) . '</p>';
		$form .= '<form method="post" action="' . esc_url( home_url( '/' ) ) . '">';
		$form .= '<input type="hidden" name="' . esc_attr( self::QUERY_TOKEN ) . '" value="' . esc_attr( $token ) . '" />';
		$form .= '<input type="hidden" name="' . esc_attr( self::QUERY_USER ) . '" value="' . esc_attr( (string) $user_id ) . '" />';
		$form .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Yes, send me emails again', 'gather-grove-core' ) . '</button></p></form>';

		self::page( __( 'Confirm your email preferences', 'gather-grove-core' ), $form, $finish );
	}

	/**
	 * The studio's name, as the email-change notice names it.
	 *
	 * @return string
	 */
	private static function studio(): string {
		$name = (string) get_bloginfo( 'name' );
		$name = function_exists( 'wp_specialchars_decode' ) ? wp_specialchars_decode( $name, ENT_QUOTES ) : $name;

		/** This filter is documented in src/Identity/EmailChangeNotice.php */
		return (string) apply_filters( 'gather_grove/member/email_change_studio_name', $name );
	}

	/**
	 * @param int $user_id WP user ID.
	 * @return array{hash: string, channel: string, expires: int, sent: int[]}|null
	 */
	private static function state( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}

		$state = get_user_meta( $user_id, self::META, true );

		return is_array( $state ) && '' !== (string) ( $state['hash'] ?? '' ) ? $state : null;
	}

	/**
	 * @param string        $title  Plain text.
	 * @param string        $html   Escaped HTML.
	 * @param callable|null $finish Test seam.
	 * @return void
	 */
	private static function page( string $title, string $html, $finish ): void {
		if ( is_callable( $finish ) ) {
			$finish( $title, $html );
			return;
		}

		wp_die(
			wp_kses(
				'<h1>' . esc_html( $title ) . '</h1>' . $html,
				array(
					'h1'     => array(),
					'p'      => array(),
					'form'   => array(
						'method' => true,
						'action' => true,
					),
					'input'  => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
					),
					'button' => array(
						'type'  => true,
						'class' => true,
					),
				)
			),
			esc_html( $title ),
			array( 'response' => 200 )
		);
	}

	/**
	 * The email.
	 *
	 * @param int    $user_id WP user ID.
	 * @param string $to      Address.
	 * @param string $url     The link.
	 * @return bool
	 */
	private static function mail( int $user_id, string $to, string $url ): bool {
		$studio  = self::studio();
		$subject = sprintf(
			/* translators: %s: studio name */
			__( 'Confirm you want emails from %s', 'gather-grove-core' ),
			$studio
		);

		$content = '<p>' . esc_html(
			sprintf(
				/* translators: %s: studio name */
				__( 'You asked to get news and offers from %s by email again. Because this address unsubscribed before, we need you to confirm it’s really you.', 'gather-grove-core' ),
				$studio
			)
		) . '</p>';
		$content .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Yes, send me emails again', 'gather-grove-core' ) . '</a></p>';
		$content .= '<p>' . esc_html__( 'If you didn’t ask for this, ignore this email: nothing changes, and the link stops working in 7 days.', 'gather-grove-core' ) . '</p>';

		/** This filter is documented in src/Identity/EmailChangeNotice.php */
		$styles = (array) apply_filters( 'gather_grove/member/email_change_styles', Styles::resolve( array() ) );
		$html   = Layout::render(
			$content,
			Styles::resolve( $styles ),
			array(
				'subject'     => $subject,
				'studio_name' => $studio,
			)
		);

		$headers = array_merge(
			array( 'Content-Type: text/html; charset=UTF-8' ),
			MessageRegistry::tag( self::KEY, array( 'user_id' => $user_id ) )
		);

		return (bool) wp_mail( $to, $subject, $html, $headers );
	}
}
