<?php
/**
 * What an onboardable sending provider must be able to do.
 *
 * @package GatherGrove\Core\Mail\Provider
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Provider;

use GatherGrove\Core\Mail\Dns\DnsRecord;

defined( 'ABSPATH' ) || exit;

/**
 * The four things §2.2b automates after the studio pastes one key.
 *
 * ⚠ **Account creation is deliberately absent.** §2.2b is explicit that
 * Postmark has no OAuth and no programmatic signup, so *"account signup
 * genuinely cannot be automated. It is one browser tab and one paste. That is
 * the whole manual step."* An interface with a `create_account()` on it would
 * be promising something no provider in the vetted three can deliver.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
interface Provider {

	public function id(): string;

	public function label(): string;

	/** The plain-language recommendation on the three-options screen. */
	public function summary(): string;

	/**
	 * One line, for a provider the studio has not opened yet.
	 *
	 * 🔑 **The choosing information has to survive being collapsed.** The setup
	 * screen shows three providers as a list rather than three full cards —
	 * §2.2b's promise is that a studio *"never makes a decision they are
	 * unqualified to make"*, and a row reading only "Amazon SES" leaves them
	 * choosing on brand recognition, which is the worst possible basis here.
	 *
	 * ⚠ So this is the trade named in a few words, not a marketing line. The
	 * long `summary()` is one click away and says the rest.
	 */
	public function tagline(): string;

	/** Where the studio goes to get a key. §2.2b's "deep link out". */
	public function signup_url(): string;

	/** What the key looks like, so a paste error is caught before an API call. */
	public function key_hint(): string;

	/**
	 * Verifies a pasted key works at all.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function check_key( string $api_key ): array;

	/**
	 * Registers the sending domain and returns the records to publish.
	 *
	 * @return array{ok:bool, message:string, records:array<int, DnsRecord>}
	 */
	public function register_domain( string $api_key, string $domain ): array;

	/**
	 * Asks the provider whether the domain is verified on its side.
	 *
	 * 🔑 **The provider's answer, not our DNS lookup.** A record can resolve
	 * publicly and still not be live at the provider — propagation, caching, and
	 * the provider's own verification schedule all sit in between. §2.2b's
	 * promise is that *"did it work?" is answered by the screen*, and only the
	 * provider can answer it truthfully.
	 *
	 * @return array{ok:bool, verified:bool, message:string}
	 */
	public function check_domain( string $api_key, string $domain ): array;

	/**
	 * Sends one message through this provider.
	 *
	 * @param array<string, mixed> $message
	 */
	public function send( string $api_key, array $message ): bool;

	/**
	 * Why the most recent `send()` failed, in the provider's own words.
	 *
	 * 🚨 **A bool cannot explain a refusal, and on the test send the
	 * explanation is the whole point.** Every provider here answers a refused
	 * send with something specific and actionable — an unconfirmed sender
	 * signature, an account still pending approval, a From address on the
	 * wrong domain. All of it was discarded at the `bool`, leaving the setup
	 * screen to guess out loud: *"Check the key and the sending address."*
	 * Both were usually fine.
	 *
	 * ⚠ That is the same failure the live run hit at `check_key()`, where a
	 * missing query parameter read as a rejected token. The lesson had not
	 * travelled to the send path.
	 *
	 * 🔑 The bulk path still wants a bool — `Mailer` sends thousands and has
	 * nowhere to put a sentence. So the reason is recorded rather than
	 * returned, and read by the one caller with a human waiting on it. Empty
	 * when the last send succeeded, or when none has been attempted.
	 */
	public function last_send_error(): string;

	/**
	 * The provider's own id for the message `send()` just accepted.
	 *
	 * 🚨 **This is what makes a webhook mean anything.** A provider reports a
	 * bounce or an open by naming the message, in its own id space. Without
	 * that id stored at send time there is nothing to join on — and the
	 * alternatives are both wrong: matching on the recipient's address
	 * attributes an open to whichever campaign guessed right, and storing
	 * nothing means no number in M12 is per-broadcast at all.
	 *
	 * Empty when the last send failed, when none has been attempted, or when
	 * the provider did not return one.
	 */
	public function last_message_id(): string;

	/**
	 * The stream / configuration set marketing mail should use, if any.
	 *
	 * §2.3 #6 — reputation isolation, so a bad campaign cannot poison booking
	 * confirmations. Null where the provider has no such concept.
	 */
	public function marketing_stream(): ?string;

	/**
	 * The `include:` host this provider's SPF entry needs, e.g. `spf.mtasv.net`.
	 *
	 * 🔑 New in core. Pulse kept this as a provider-id map inside
	 * `Onboarding::spf_record()`, which a new provider had to know to edit. On
	 * the interface, a provider cannot be added without saying it.
	 */
	public function spf_include(): string;
}
