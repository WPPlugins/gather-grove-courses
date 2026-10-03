<?php
/**
 * A provider that can say which account a key sends through, and which part
 * of a key is only needed for setup.
 *
 * @package GatherGrove\Core\Mail\Provider
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Optional, alongside `Provider` (#193). Kept off `Provider` itself so a
 * provider class written against the original interface keeps loading.
 *
 * 🔑 **Why it exists.** A studio re-saved its Postmark key with the setup-only
 * Account token removed — same server, same domain, same streams. Core could
 * not tell that from a key to a different server, so it restarted setup and
 * switched site-wide routing off: every `wp_mail()` fell back to the web
 * server's own unauthenticated mail until the Account token was pasted back.
 * Knowing the account a key reaches is what lets a re-save keep the state,
 * and knowing which part of a key is setup-only is what lets core stop
 * storing it once setup is done.
 *
 * @since 0.71.0
 */
interface KnowsSendingAccount {

	/**
	 * A stable identifier for the account / server this key sends through,
	 * e.g. `server:21027180`. Empty when the provider could not be asked.
	 */
	public function sending_account( string $api_key ): string;

	/**
	 * The key with every setup-only credential removed: what sending needs and
	 * nothing more. Returns the key unchanged when there is nothing to remove.
	 */
	public function sending_key( string $api_key ): string;
}
