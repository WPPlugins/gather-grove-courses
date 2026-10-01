<?php
/**
 * Postmark's webhook payloads, as core's delivery events.
 *
 * @package GatherGrove\Core\Mail\Webhooks
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * The normaliser from Pulse's `REST\WebhooksController`, moved VERBATIM.
 *
 * 🚨 **Do not "tidy" these rules.** ADR 0017 Decision 4: each one encodes a
 * production incident — 54 hard bounces filed as unsubscribes on the first
 * live broadcast, a re-subscribe undone by the next webhook, Postmark's
 * `"False"` reading as true through `empty()`. The only changes from Pulse are
 * the event constants (`MailEvent`, same strings) and two fields added to the
 * output (`recipient`, `stream`).
 *
 * ⚠ **What moved OUT:** acting on `opts_out`. Pulse wrote the member's consent
 * because Pulse knew the member from its send log. Core's receiver announces
 * the event with `opts_out` set and the listener that knows the member acts on
 * it (Pulse, today).
 *
 * @since 0.64.0
 */
final class PostmarkEvents {

	/**
	 * Postmark bounce `Type` values that mean the address is finished with.
	 *
	 * `SpamNotification` and `Unsubscribe` arrive as bounces, not as their own
	 * record types, and `BadEmailAddress` is a hard bounce Postmark caught
	 * before sending. Everything else — `Transient`, `SoftBounce`, `DnsError`,
	 * an auto-responder — is a bad morning, not a dead address.
	 */
	private const PERMANENT_BOUNCE_TYPES = array( 'HardBounce', 'SpamNotification', 'SpamComplaint', 'Unsubscribe', 'BadEmailAddress', 'ManuallyDeactivated' );

	/**
	 * One Postmark payload, as core's events.
	 *
	 * Each event carries `event`, `is_permanent`, `provider_message_id`,
	 * `occurred_at`, `detail`, `opts_out`, and (new in core) `recipient` and
	 * `stream`, which transactional suppression (P2) and the card's per-stream
	 * health need.
	 *
	 * @param array<string, mixed> $body
	 * @return array<int, array<string, mixed>>
	 */
	public function normalise( array $body ): array {
		$type = strtolower( (string) ( $body['RecordType'] ?? '' ) );
		$id   = (string) ( $body['MessageID'] ?? '' );

		if ( '' === $id ) {
			return array();
		}

		$map = array(
			'delivery'           => MailEvent::DELIVERED,
			'open'               => MailEvent::OPENED,
			'click'              => MailEvent::CLICKED,
			'bounce'             => MailEvent::BOUNCED,
			'spamcomplaint'      => MailEvent::COMPLAINED,
			'subscriptionchange' => MailEvent::UNSUBSCRIBED,
		);

		if ( ! isset( $map[ $type ] ) ) {
			return array();
		}

		$event = $map[ $type ];

		// 🚨 A SubscriptionChange is fired for BOTH directions. Recording
		// every one as an unsubscribe meant a member who re-subscribed in
		// Postmark's own UI was immediately unsubscribed again here. Only a
		// change that suppresses sending is an unsubscribe; a reactivation
		// is nothing Pulse records.
		// ⚠ Read as a boolean, not with `empty()`. Postmark's own API spells
		// this field "True" / "False" in places, and `empty( 'False' )` is
		// false — a reactivation would have read as an unsubscribe.
		if ( MailEvent::UNSUBSCRIBED === $event && ! filter_var( $body['SuppressSending'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
			return array();
		}

		// 🚨 **Most suppressions are not unsubscribes.** Postmark fires a
		// SubscriptionChange for every address it stops sending to — including
		// its OWN automatic suppression after a hard bounce or a spam
		// complaint, which the Bounce and SpamComplaint webhooks have already
		// reported. Filing those as unsubscribes put 54 hard bounces into the
		// first live broadcast's 63 "unsubscribed". `SuppressionReason` says
		// which it was, so each is recorded as what it is, and the unique key
		// folds the echo into the row it repeats.
		if ( MailEvent::UNSUBSCRIBED === $event ) {
			$reason = (string) ( $body['SuppressionReason'] ?? '' );

			if ( 'HardBounce' === $reason ) {
				$event = MailEvent::BOUNCED;
				// So the permanence verdict and `detail()` below read it the
				// way they read the Bounce webhook it echoes.
				$body['Type'] = 'HardBounce';
			} elseif ( 'SpamComplaint' === $reason ) {
				$event = MailEvent::COMPLAINED;
			}
		}

		// 🚨 Only a PERMANENT bounce suppresses. A soft bounce is a full
		// mailbox or a server having a bad morning — suppressing on one would
		// quietly remove a member who is perfectly reachable tomorrow, and
		// they would never know why the studio stopped writing. Postmark files
		// several permanent outcomes under "Bounce", and each of these means
		// the address is not to be written to again.
		// ⚠ `Inactive` is Postmark's own verdict — it has stopped sending
		// to this address whatever the bounce type says — and is honoured
		// alongside the type list.
		$permanent = MailEvent::BOUNCED === $event
			? ( in_array( (string) ( $body['Type'] ?? '' ), self::PERMANENT_BOUNCE_TYPES, true ) || ! empty( $body['Inactive'] ) )
			: MailEvent::COMPLAINED === $event;

		return array(
			array(
				'event'               => $event,
				'is_permanent'        => $permanent,
				'provider_message_id' => $id,
				'occurred_at'         => $this->occurred_at( $body ),
				'detail'              => $this->detail( $event, $body ),
				'opts_out'            => $this->opts_out( $event, $body ),
				'recipient'           => strtolower( trim( (string) ( $body['Recipient'] ?? $body['Email'] ?? '' ) ) ),
				'stream'              => (string) ( $body['MessageStream'] ?? '' ),
			),
		);
	}

	/**
	 * Whether this event is the member telling the studio to stop.
	 *
	 * ## 🚨 Postmark's unsubscribe is not Pulse's, and consent never heard it
	 *
	 * A broadcast stream whose unsubscribe handling is "Postmark" — Postmark's
	 * default, and the only choice until Postmark approves "Custom" —
	 * **replaces** the `List-Unsubscribe` header `Mailer` sets with Postmark's
	 * own, and Postmark documents that it cannot be edited. So the Gmail and
	 * Yahoo unsubscribe button, the one most members actually press, never
	 * reaches `Send\UnsubscribePage`: Postmark suppresses the address and says
	 * so here. This used to record the event and stop. Core went on reading
	 * "granted" — the member had left, Postmark had stopped delivering, and
	 * every Gather Grove surface still counted them as someone the studio may
	 * market to. On the first live broadcast that was every real unsubscribe.
	 *
	 * 🔑 **Only the recipient's own act.** `Origin: Recipient` is the member.
	 * `Customer` and `Admin` are the studio or Postmark's staff editing a
	 * suppression list, which is not a member's decision and must not be
	 * written into their consent record as one. A spam complaint is always the
	 * recipient's.
	 *
	 * ⚠ A hard bounce is never an opt-out. Nobody decided anything, and
	 * `MailEvent::is_undeliverable()` already stops the mail.
	 *
	 * @param array<string, mixed> $body
	 */
	private function opts_out( string $event, array $body ): bool {
		if ( MailEvent::COMPLAINED === $event ) {
			return true;
		}

		return MailEvent::UNSUBSCRIBED === $event
			&& 'recipient' === strtolower( (string) ( $body['Origin'] ?? '' ) );
	}

	/**
	 * The one thing worth keeping about an event beyond that it happened.
	 *
	 * 🚨 Both of these were always in the payload and were read and dropped.
	 * `Type` is consulted for the permanence verdict a few lines up and then
	 * discarded; `OriginalLink` was never looked at. So "who clicked, and on
	 * what?" was a question the data had answered and the schema had thrown
	 * away — see Migration_015.
	 *
	 * ⚠ `OriginalLink`, not the tracked URL Postmark rewrote it to. The studio
	 * wrote the original into the email; the rewritten one is Postmark's
	 * plumbing and means nothing to a person reading a report.
	 *
	 * @param array<string, mixed> $body
	 */
	private function detail( string $event, array $body ): string {
		if ( MailEvent::CLICKED === $event ) {
			return trim( (string) ( $body['OriginalLink'] ?? '' ) );
		}

		if ( MailEvent::BOUNCED === $event ) {
			return trim( (string) ( $body['Type'] ?? '' ) );
		}

		return '';
	}

	/**
	 * When the event happened, from the payload — not when it arrived.
	 *
	 * ⚠ Postmark retries a failed delivery for days. Dating an event at
	 * receipt put a three-day-old open at the moment of the retry, which is
	 * the wrong day on every report that groups by one. Each record type
	 * names its own timestamp field; whichever is present wins, and only a
	 * payload with none of them falls back to now.
	 *
	 * @param array<string, mixed> $body
	 */
	private function occurred_at( array $body ): string {
		foreach ( array( 'ReceivedAt', 'BouncedAt', 'DeliveredAt', 'ChangedAt' ) as $field ) {
			$raw = isset( $body[ $field ] ) ? (string) $body[ $field ] : '';

			if ( '' === $raw ) {
				continue;
			}

			$time = strtotime( $raw );

			if ( false !== $time ) {
				return gmdate( 'Y-m-d H:i:s', $time );
			}
		}

		return gmdate( 'Y-m-d H:i:s' );
	}
}
