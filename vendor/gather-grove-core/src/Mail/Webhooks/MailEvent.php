<?php
/**
 * The delivery events core reports after a send.
 *
 * @package GatherGrove\Core\Mail\Webhooks
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Event names, and the one action they are announced on.
 *
 * 🔑 **The strings are Pulse's `Send\SendEvents` values, exactly.** Pulse
 * subscribes to `ACTION` when it adopts core's connection (ADR 0017 step 6)
 * and records these into its existing table with no mapping in between.
 *
 * @since 0.64.0
 */
final class MailEvent {

	/**
	 * Subscribe with `add_action( MailEvent::ACTION, $callback, 10, 3 )`; the
	 * callback receives `( array $event, string $provider_message_id, array $context )`.
	 *
	 * ⚠ Core calls each listener itself rather than through `do_action()`, so
	 * one that throws cannot stop the rest (see `Receiver::handle()`). The
	 * action is therefore never "fired" as far as `did_action()` is concerned.
	 *
	 * 🚨 **Listeners must be idempotent** on the provider message id plus the
	 * event name (ADR 0017 Decision 4). Providers redeliver freely, and one
	 * delivery reaches every listener.
	 */
	public const ACTION = 'gather_grove/mail/event';

	public const DELIVERED    = 'delivered';
	public const OPENED       = 'opened';
	public const CLICKED      = 'clicked';
	public const BOUNCED      = 'bounced';
	public const COMPLAINED   = 'complained';
	public const UNSUBSCRIBED = 'unsubscribed';

	private function __construct() {}
}
