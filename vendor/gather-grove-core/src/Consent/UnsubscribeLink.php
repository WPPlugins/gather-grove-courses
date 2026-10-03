<?php
/**
 * UnsubscribeLink — the one-click opt-out every marketing send must carry.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * Mints and honours the unsubscribe link injected into marketing mail.
 *
 * `pulse-spec-draft.md` §6.5: *"Unsubscribe and identification are
 * system-generated, never left to the studio... CAN-SPAM exposure is legally
 * the studio's, but a studio that has to remember a footer will not have one —
 * which makes it the product's failure."*
 *
 * ## Three properties this has to have, and why each is not negotiable
 *
 * **It never expires.** CAN-SPAM requires an opt-out mechanism that works for
 * at least 30 days after the send; in practice a member finds a two-year-old
 * email and clicks. `Auth\MagicLink`'s pattern is borrowed for the signature
 * but *not* its TTL — an expired unsubscribe link is a compliance failure
 * wearing the costume of a security feature.
 *
 * **It works logged out, in one click.** The member is in their mail client,
 * not signed in, possibly on a device that has never seen the site. A link that
 * lands on a login screen is not an unsubscribe mechanism. That is also why the
 * token carries the member id rather than an email address — nothing readable
 * about the account travels in a URL that will sit in a mailbox forever.
 *
 * **It offers two choices, not one.** §16.7(b): unsubscribing from a sequence
 * offers *this sequence* and *all marketing*, and the global choice is honoured
 * suite-wide.
 *
 * ## What lives here, and what does not
 *
 * Core owns the **primitives**: mint ({@see url()}), verify ({@see verify()})
 * and apply ({@see apply()}). It does **not** own the landing page or the
 * route.
 *
 * That is deliberate rather than unfinished. The two-choice page needs to name
 * the sequence the member is leaving, which means it needs sequence enrolments
 * — and those are Pulse's. A core-rendered page could only ever offer the
 * blunt "all marketing" arm, which is the arm §16.7(b) says must not be the
 * only one. Pulse registers the route and renders the page; it calls
 * {@see verify()} then {@see apply()}.
 *
 * ⚠ Two rules for whoever builds that route:
 *
 * - **A bare GET must not mutate.** Mail clients and security scanners
 *   pre-fetch links; a GET that unsubscribes will unsubscribe people who never
 *   clicked. Land on the page, act on the POST.
 * - **The RFC 8058 one-click path is the exception** and *must* mutate on POST
 *   without a page — Gmail and Yahoo require it on bulk mail. The headers for
 *   it are {@see \GatherGrove\Core\Email\MarketingFooter::headers()}.
 *
 * Nothing can click one of these links before Pulse ships, because nothing
 * sends marketing mail before Pulse ships. The primitives land first so the
 * consent model is settled before the first send exists, which is the whole
 * point of §14 listing this as a pre-1.0 must-have.
 */
final class UnsubscribeLink {

	/** Query var carrying the member id. */
	public const VAR_MEMBER = 'gg_unsub';

	/** Query var carrying the signature. */
	public const VAR_TOKEN = 'gg_unsub_token';

	/** Query var carrying the optional scope ('all' or a sequence handle). */
	public const VAR_SCOPE = 'gg_unsub_scope';

	/**
	 * Query var naming the send the link was minted for (`<kind>:<id>`, e.g.
	 * `broadcast:12`), so the plugin that renders the page can attribute the
	 * unsubscribe to the email it came from.
	 *
	 * ## 🔑 An attribution hint, deliberately NOT part of the signature
	 *
	 * The token signs the member and the channel — the two facts that decide
	 * whether the link may act. Which email carried the link decides nothing
	 * about whether the opt-out is honoured; it only decides which broadcast's
	 * report gets the row. A member who edits it in their address bar can
	 * misattribute their own unsubscribe to a different email they were sent
	 * (the renderer checks the send log for that), and nothing else. Signing
	 * it would mean an old link stopped working the day the format changed —
	 * and an unsubscribe link that stops working is the one failure this class
	 * exists to prevent.
	 *
	 * @since 0.61.0
	 */
	public const VAR_SOURCE = 'gg_unsub_from';

	/** Scope value meaning "all marketing on this channel". */
	public const SCOPE_ALL = 'all';

	/**
	 * The link to put in a marketing send.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `Consent::CHANNEL_*` constant.
	 * @param string $scope     `SCOPE_ALL`, or a sequence/broadcast handle for
	 *                          the narrower "just this one" arm.
	 * @param string $source    Optional `<kind>:<id>` naming the send this link
	 *                          rides in — see {@see VAR_SOURCE}. Omitted from
	 *                          the URL when empty.
	 * @return string Absolute URL, or '' when the member id is unusable.
	 */
	public static function url( int $member_id, string $channel = Consent::CHANNEL_EMAIL, string $scope = self::SCOPE_ALL, string $source = '' ): string {
		if ( $member_id <= 0 || ! function_exists( 'home_url' ) ) {
			return '';
		}

		$args = array(
			self::VAR_MEMBER => $member_id,
			self::VAR_TOKEN  => self::sign( $member_id, $channel ),
			self::VAR_SCOPE  => $scope,
		);

		if ( '' !== $source ) {
			$args[ self::VAR_SOURCE ] = $source;
		}

		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Whether a presented token is the one this member's link would carry.
	 *
	 * Constant-time compare — the token is a secret and a timing oracle on it
	 * is a real, if unglamorous, way to forge one.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $token     Signature from the link.
	 * @param string $channel   A `Consent::CHANNEL_*` constant.
	 */
	public static function verify( int $member_id, string $token, string $channel = Consent::CHANNEL_EMAIL ): bool {
		if ( $member_id <= 0 || '' === $token ) {
			return false;
		}

		return hash_equals( self::sign( $member_id, $channel ), $token );
	}

	/**
	 * Applies an unsubscribe.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $scope     `SCOPE_ALL` or a narrower handle. Anything other
	 *                          than `SCOPE_ALL` is recorded as the source so the
	 *                          audit trail names the send that prompted it; the
	 *                          per-sequence suppression itself belongs to Pulse,
	 *                          which owns sequence enrolments.
	 * @param string $channel   A `Consent::CHANNEL_*` constant.
	 */
	public static function apply( int $member_id, string $scope, string $channel = Consent::CHANNEL_EMAIL ): bool {
		if ( self::SCOPE_ALL === $scope ) {
			return Consent::opt_out( $member_id, $channel, 'unsubscribe_link' );
		}

		return Consent::withdraw(
			$member_id,
			$channel,
			Consent::PURPOSE_MARKETING,
			'unsubscribe_link:' . substr( $scope, 0, 64 )
		);
	}

	/**
	 * The signature.
	 *
	 * Keyed on `wp_hash`, so it is derived from the site's salts: it survives a
	 * database move, and rotating the salts invalidates every outstanding link
	 * — acceptable, because the footer is regenerated on every send.
	 *
	 * ⚠ No timestamp in the payload, deliberately. See the class docblock.
	 *
	 * @param int    $member_id WP user ID.
	 * @param string $channel   A `Consent::CHANNEL_*` constant.
	 */
	private static function sign( int $member_id, string $channel ): string {
		return wp_hash( $member_id . '|' . $channel . '|gg_unsubscribe' );
	}
}
