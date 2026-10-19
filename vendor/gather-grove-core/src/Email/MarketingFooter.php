<?php
/**
 * MarketingFooter — the identification block every marketing send carries.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Email;

use GatherGrove\Core\Consent\Consent;
use GatherGrove\Core\Consent\UnsubscribeLink;
use GatherGrove\Core\Settings\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the sender identification and unsubscribe block required on
 * marketing mail, and reports whether the studio has configured what it needs.
 *
 * `pulse-spec-draft.md` §6.5 requires this to be **injected by the engine**,
 * not authored by the studio, on the reasoning that the legal exposure is the
 * studio's but the failure is ours: *"a studio that has to remember a footer
 * will not have one."*
 *
 * ## Marketing only
 *
 * A booking confirmation is not marketing and must not carry an unsubscribe
 * link — offering to stop a member's class reminders is a support fire, and
 * `Consent` refuses to honour it anyway. Callers pass the purpose and this
 * class returns an empty string for transactional mail rather than trusting
 * the caller to have branched first.
 *
 * ## The address is a hard gate, not a nag
 *
 * A physical mailing address is required by CAN-SPAM on every commercial
 * message. {@see is_configured()} is what System Status reads, and what the
 * broadcast composer's send gate checks — the studio cannot send marketing
 * until it is set. That is deliberately stricter than a warning: the whole
 * point of generating the footer is that the compliant path is the only path.
 */
final class MarketingFooter {

	/**
	 * Settings key holding the studio's physical mailing address.
	 *
	 * ## 🚨 This moved out of the `email` group, and it had to
	 *
	 * It used to be `email.marketing_postal_address`, which
	 * `Settings\SettingsManager` stores in the option `gather_grove_email`.
	 * **Booking owns that option**, registers it with `register_setting()`,
	 * and its `sanitize_options()` rebuilds the array from an **allowlist**.
	 *
	 * ⚠ `update_option()` runs `sanitize_option()` on *every* write, not only
	 * on writes that come through the Settings API. So core wrote the address,
	 * Booking's sanitizer dropped the key it did not recognise, and nothing
	 * persisted — on **every site with Booking active**, which is every Gather
	 * Grove studio.
	 *
	 * 🚨 And it looked like it worked. `SettingsManager` caches the group for
	 * the request, so the screen that saved it read its own cache back and
	 * showed the value it had just failed to store. Measured on a live dev
	 * site: written, absent from the database, and still reported as saved.
	 *
	 * 🔑 `marketing` is a group **no plugin registers**, so nothing can
	 * sanitise it out from underneath us. Before adding any settings key here,
	 * check the group is not one Booking claims — `general`, `booking`,
	 * `notifications`, `email`, `brand`, `style`, `branding`, `payments`,
	 * `integrations`, `automation` are all spoken for.
	 */
	public const SETTING_ADDRESS = 'marketing.postal_address';

	/** Settings key holding the sender name shown in the footer. */
	public const SETTING_SENDER = 'marketing.sender_name';

	/**
	 * Settings key holding the site's own "why you are receiving this" sentence.
	 *
	 * ## 🚨 The sentence was hardcoded, and it was only true for a studio
	 *
	 * *"Class reminders and booking confirmations are separate and will keep
	 * arriving."* On 2026-09-17 that went out from an audio-plugin company —
	 * no classes, no bookings — to its beta testers, and read as a mistake.
	 * The sentence has a real job: it tells the reader that unsubscribing from
	 * marketing does not stop transactional mail. What it must not do is
	 * assume WHICH transactional mail a site sends.
	 *
	 * 🔑 Empty means "use the default", never "no sentence" — see
	 * {@see note()}. Core owns the key, the read and (0.87.0) the screen: the
	 * field sits with the address on core's Email delivery page, because
	 * Booking sends marketing mail too ("News & offers" automations), not
	 * only Pulse (audit CS-6). Pulse's Sending screen edits the same keys.
	 *
	 * ⚠ In `marketing`, the group nothing else registers. See
	 * {@see SETTING_ADDRESS} before moving it.
	 */
	public const SETTING_NOTE = 'marketing.receiving_note';

	/**
	 * The longest sentence the footer will carry, in characters.
	 *
	 * ⚠ Enforced on READ as well as by the screen that saves it. This is small
	 * print under a legal block; a value written straight to the option must
	 * not be able to turn it into a second email.
	 */
	public const NOTE_MAX = 300;

	/**
	 * Where these lived before the move.
	 *
	 * ⚠ Read as a fallback, never written. On a Booking site nothing can ever
	 * have been stored there — proven, not assumed — but a studio running Pulse
	 * without Booking could have set one by hand, and losing a compliance
	 * setting in a silent rename is exactly the failure this whole class exists
	 * to prevent.
	 */
	private const LEGACY = array(
		self::SETTING_ADDRESS => 'email.marketing_postal_address',
		self::SETTING_SENDER  => 'email.marketing_sender_name',
	);

	/**
	 * The footer's ink — the address, the small print, and the unsubscribe link.
	 *
	 * 🔑 A constant so `MarketingFooterContrastTest` can measure it against the
	 * backgrounds `Email\Styles` actually paints. It was a literal, and it was
	 * a literal that failed WCAG AA — see {@see render()}.
	 */
	public const INK = '#6b675f';

	/** The sender name, one step darker than the ink it sits above. */
	public const INK_STRONG = '#5d574e';

	/** The hairline above the block. Decorative, so no contrast minimum. */
	public const RULE = '#e8e3d8';

	/**
	 * Whether the studio has configured everything a marketing send needs.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== self::address();
	}

	/**
	 * What is missing, for a System Status row or a send-gate message.
	 *
	 * @return array<int, string> Human-readable, translated. Empty when ready.
	 */
	public static function missing(): array {
		$missing = array();

		if ( '' === self::address() ) {
			$missing[] = __( 'A physical mailing address for marketing email', 'gather-grove-core' );
		}

		return $missing;
	}

	/**
	 * Save the marketing details, and say whether they really stuck.
	 *
	 * 🚨 Checked against the option itself, not SettingsManager's cache: the
	 * cache once reported a postal address as saved while another plugin's
	 * sanitiser had dropped it (see {@see SETTING_ADDRESS}).
	 *
	 * @since 0.87.0
	 *
	 * @param string      $address The postal address (multi-line plain text).
	 * @param string      $sender  The sender name ('' = the site name).
	 * @param string|null $note    The "why you're receiving this" sentence; null leaves it.
	 * @return bool True when the stored address is the one given.
	 */
	public static function save( string $address, string $sender, ?string $note = null ): bool {
		$address  = trim( sanitize_textarea_field( $address ) );
		$sender   = trim( sanitize_text_field( $sender ) );
		$settings = SettingsManager::for( 'gather_grove' );

		$settings->set( self::SETTING_ADDRESS, $address );
		$settings->set( self::SETTING_SENDER, $sender );
		if ( null !== $note ) {
			$settings->set( self::SETTING_NOTE, self::clean_note( $note ) );
		}

		$stored = get_option( 'gather_grove_marketing', array() );

		return is_array( $stored ) && trim( (string) ( $stored['postal_address'] ?? '' ) ) === $address;
	}

	/**
	 * The studio's configured postal address, or ''.
	 */
	public static function address(): string {
		return self::read( self::SETTING_ADDRESS );
	}

	/**
	 * A setting, falling back to the key it used to live under.
	 */
	private static function read( string $key ): string {
		$settings = SettingsManager::for( 'gather_grove' );
		$value    = $settings->get( $key, '' );
		$value    = is_string( $value ) ? trim( $value ) : '';

		if ( '' !== $value ) {
			return $value;
		}

		// ⚠ A key added after the move has no older home to fall back to.
		if ( ! isset( self::LEGACY[ $key ] ) ) {
			return '';
		}

		$legacy = $settings->get( self::LEGACY[ $key ], '' );

		return is_string( $legacy ) ? trim( $legacy ) : '';
	}

	/**
	 * The sender name shown above the address. Falls back to the site name,
	 * which is right far more often than it is wrong.
	 */
	public static function sender_name(): string {
		$value = self::read( self::SETTING_SENDER );

		if ( '' !== $value ) {
			return $value;
		}

		return function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
	}

	/**
	 * A sentence as the footer will accept it: plain text, one line, capped.
	 *
	 * 🔑 The one definition of "plain text" for this field — the screen that
	 * saves it and the read that renders it both come through here, so they
	 * cannot disagree about what is allowed.
	 *
	 * ⚠ Tags are removed, and a URL is left as the characters somebody typed:
	 * this class never turns one into a link. (A mail client may still choose
	 * to make a bare address clickable on its own. Nothing sent from here can
	 * stop that, and it is the client's link, not ours.)
	 */
	public static function clean_note( string $raw ): string {
		$text = wp_strip_all_tags( $raw );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::NOTE_MAX ) : substr( $text, 0, self::NOTE_MAX );
	}

	/**
	 * The site's own sentence, or '' when it has not written one.
	 */
	public static function custom_note(): string {
		return self::clean_note( self::read( self::SETTING_NOTE ) );
	}

	/**
	 * The sentence used when the site has not written its own.
	 *
	 * 🔑 **Chosen from what the site can actually send.** Class reminders and
	 * booking confirmations are promised only where Booking is running to send
	 * them; everywhere else the sentence names nothing it cannot be sure of.
	 *
	 * ⚠ Both are deliberately noun-free. `vocabulary-spec-draft.md` §3.3 found
	 * that ZERO email templates read a studio's renamed labels, so a studio
	 * that renames Member → Patron still gets "member" in the body — and §3.1
	 * has since decided there is exactly one renameable person-noun. Rather
	 * than hardcode the losing side of a decision that just landed, neither
	 * sentence uses the noun at all. It reads better anyway, and it stops
	 * being a lie the day the vocabulary work reaches email.
	 */
	public static function default_note(): string {
		if ( self::sends_class_mail() ) {
			return __( 'You are receiving this because you have an account here. Class reminders and booking confirmations are separate and will keep arriving.', 'gather-grove-core' );
		}

		return __( 'You are receiving this because you have an account here. Account and purchase emails are separate and will keep arriving.', 'gather-grove-core' );
	}

	/**
	 * The sentence this site's footer carries.
	 *
	 * 🚨 **Never ''.** An empty or whitespace-only setting means "use the
	 * default". The sentence is how a reader learns that unsubscribing here
	 * leaves their receipts alone — a site may reword it, not remove it.
	 *
	 * ⚠ A custom sentence is the site's own words and is NOT run through
	 * gettext; the defaults are.
	 */
	public static function note(): string {
		$custom = self::custom_note();

		return '' !== $custom ? $custom : self::default_note();
	}

	/**
	 * Whether this site sends class reminders and booking confirmations.
	 *
	 * ⚠ `GATHER_GROVE_VERSION` is Booking's constant — the unprefixed name is
	 * historical, from when Booking was the only plugin. Filterable because a
	 * site can run Booking and take no bookings (the suite's own company
	 * does), though the field on the Sending screen is the better answer.
	 */
	private static function sends_class_mail(): bool {
		$sends = defined( 'GATHER_GROVE_VERSION' );

		/**
		 * Filters whether the default footer sentence mentions class reminders
		 * and booking confirmations.
		 *
		 * @param bool $sends True when Gather Grove Booking is active.
		 */
		return (bool) apply_filters( 'gather_grove/email/marketing_footer_mentions_classes', $sends );
	}

	/**
	 * The footer as a settings screen should show it: the real block, with a
	 * link that goes nowhere.
	 *
	 * 🔑 Built by the same {@see markup()} a send uses and passed through the
	 * same filter, so what somebody sees while editing the sentence is what a
	 * reader gets — including anything a site's own filter does to it.
	 *
	 * @return string HTML, or '' while there is no postal address (a send is
	 *                refused in that state, so there is nothing true to show).
	 */
	public static function preview(): string {
		$address = self::address();

		if ( '' === $address ) {
			return '';
		}

		$html = self::markup( self::sender_name(), $address, '#', self::note() );

		/** This filter is documented in {@see render()}. */
		return (string) apply_filters( 'gather_grove/email/marketing_footer', $html, 0, UnsubscribeLink::SCOPE_ALL );
	}

	/**
	 * The footer HTML for a send.
	 *
	 * @param int    $member_id WP user ID the mail is addressed to.
	 * @param string $purpose   A `Consent::PURPOSE_*` constant. Transactional
	 *                          returns '' — see the class docblock.
	 * @param string $scope     Unsubscribe scope: `UnsubscribeLink::SCOPE_ALL`,
	 *                          or a sequence/broadcast handle.
	 * @param string $source    Optional `<kind>:<id>` naming the send, carried
	 *                          on the link so the unsubscribe page can say which
	 *                          email prompted it. See `UnsubscribeLink::VAR_SOURCE`.
	 * @return string HTML, or '' when no footer applies.
	 */
	public static function render( int $member_id, string $purpose, string $scope = UnsubscribeLink::SCOPE_ALL, string $source = '' ): string {
		if ( Consent::PURPOSE_MARKETING !== $purpose || $member_id <= 0 ) {
			return '';
		}

		$address = self::address();
		$link    = UnsubscribeLink::url( $member_id, Consent::CHANNEL_EMAIL, $scope, $source );

		// No address means the send should never have got here. Returning ''
		// would silently ship a non-compliant email, so say so loudly in the
		// output instead — a studio that sees this in a test send fixes it,
		// and the send gate should have refused before this point anyway.
		if ( '' === $address || '' === $link ) {
			return '<p style="font:12px/1.5 sans-serif;color:#8c4a3f;">'
				. esc_html__( 'This message is missing its required sender address or unsubscribe link. Configure them before sending marketing email.', 'gather-grove-core' )
				. '</p>';
		}

		$html = self::markup( self::sender_name(), $address, $link, self::note() );

		/**
		 * Filters the marketing footer HTML.
		 *
		 * ⚠ Returning '' or stripping the unsubscribe link makes the send
		 * non-compliant. The filter exists for restyling, not removal.
		 *
		 * @param string $html      The rendered footer.
		 * @param int    $member_id Recipient user ID.
		 * @param string $scope     Unsubscribe scope.
		 */
		return (string) apply_filters( 'gather_grove/email/marketing_footer', $html, $member_id, $scope );
	}

	/**
	 * The block itself, for a send and for {@see preview()} alike.
	 *
	 * @param string $sender  Sender name, or ''.
	 * @param string $address Postal address. Never '' — callers have checked.
	 * @param string $link    Unsubscribe URL.
	 * @param string $note    The closing sentence, as plain text.
	 */
	private static function markup( string $sender, string $address, string $link, string $note ): string {
		/*
		 * ## 🚨 This footer failed WCAG AA, and it is the one part of a
		 * marketing email a reader is legally entitled to act on
		 *
		 * `#8a8279` measures **3.26:1** on the card background Pulse renders
		 * these emails on (`#f5ede0`) and **3.65:1** on the body (`#fefaf7`).
		 * Normal text needs 4.5:1. That applied to the address, and — worse —
		 * to the **unsubscribe link**, the only interactive element in the
		 * block and the one the law requires to be there.
		 *
		 * 🔑 `#6b675f` is not a new colour: it is already the palette's own
		 * `footer_text_color` in `Email\Styles`. It measures 4.84:1 and
		 * 5.42:1 on those two backgrounds. The footer was the only place in
		 * the email chrome not using it.
		 *
		 * ⚠ Found by review, not by a test — and Pulse's own composer refuses
		 * to let a studio publish a button below 4.5:1 while this shipped at
		 * 3.26:1 underneath it. **A gate on what the studio writes is not a
		 * gate on what we append.**
		 */
		$html  = '<div style="margin-top:28px;padding-top:16px;border-top:1px solid ' . self::RULE . ';font:12px/1.6 sans-serif;color:' . self::INK . ';">';
		$html .= '<p style="margin:0 0 6px;">';
		if ( '' !== $sender ) {
			$html .= '<strong style="color:' . self::INK_STRONG . ';">' . esc_html( $sender ) . '</strong><br>';
		}
		$html .= nl2br( esc_html( $address ) );
		$html .= '</p>';
		$html .= '<p style="margin:0;">';
		$html .= '<a href="' . esc_url( $link ) . '" style="color:' . self::INK . ';">' . esc_html__( 'Unsubscribe', 'gather-grove-core' ) . '</a>';
		$html .= ' &middot; ';
		// 🚨 The ONLY editable words in the block, and they arrive as plain
		// text: escaped here, never trusted to have been cleaned on the way in.
		// The link, the name and the address above are not the site's to
		// reword. See {@see note()}.
		$html .= esc_html( $note );
		$html .= '</p>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Headers enabling RFC 8058 one-click unsubscribe.
	 *
	 * Gmail and Yahoo both require these on bulk mail. Merge into the send's
	 * headers; the POST target is handled by the same verified token the
	 * visible link carries.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $purpose   A `Consent::PURPOSE_*` constant.
	 * @param string $source    Optional `<kind>:<id>` naming the send — the
	 *                          same hint {@see render()} puts on the visible
	 *                          link, so a one-click POST attributes too.
	 * @return array<int, string> Header lines, empty for transactional mail.
	 */
	public static function headers( int $member_id, string $purpose, string $source = '' ): array {
		if ( Consent::PURPOSE_MARKETING !== $purpose || $member_id <= 0 ) {
			return array();
		}

		$link = UnsubscribeLink::url( $member_id, Consent::CHANNEL_EMAIL, UnsubscribeLink::SCOPE_ALL, $source );
		if ( '' === $link ) {
			return array();
		}

		return array(
			'List-Unsubscribe: <' . $link . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}
}
