<?php
/**
 * The Email delivery setup flow, step by step.
 *
 * @package GatherGrove\Core\Mail
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail;

use GatherGrove\Core\Mail\Dns\DnsRecord;
use GatherGrove\Core\Mail\Provider\ProviderClient;
use GatherGrove\Core\Mail\Webhooks\PostmarkWebhooks;
use GatherGrove\Core\Mail\Webhooks\Receiver;
use GatherGrove\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Everything after the studio pastes one key (ADR 0017 step 5).
 *
 * Pulse's `Transport\Onboarding`, moved with its rules, plus what core adds:
 * webhooks registered automatically, the From address, and the "send all
 * site email through it" switch with its guard.
 *
 * ## 🔑 Each step returns a sentence, always
 *
 * "Did it work?" is answered by the screen, not by support. So every method
 * returns an operator-readable message, success or failure, and the
 * provider's own words are passed through rather than replaced by ours.
 *
 * @since 0.64.2
 */
final class Onboarding {

	private Connection $connection;

	private ProviderRegistry $registry;

	private ProviderClient $client;

	private MailerDetector $detector;

	public function __construct(
		?Connection $connection = null,
		?ProviderRegistry $registry = null,
		?ProviderClient $client = null,
		?MailerDetector $detector = null
	) {
		$this->client     = $client ?? new Provider\WpHttpClient();
		$this->connection = $connection ?? new Connection();
		$this->registry   = $registry ?? new ProviderRegistry( $this->client );
		$this->detector   = $detector ?? new MailerDetector();
	}

	/**
	 * Step 1 — store a pasted key, having checked the provider accepts it.
	 *
	 * ⚠ **Checked before it is stored.** Storing first leaves a site
	 * configured with a key that cannot send, and the failure surfaces days
	 * later as mail that quietly did nothing.
	 *
	 * 🔑 `last_error` is cleared at the START of every attempt, so a stale
	 * reason from a previous try never sits beside a fresh one that
	 * contradicts it (Pulse's first live setup showed both).
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function save_key( string $provider_id, string $api_key ): array {
		$this->connection->update( array( 'last_error' => '' ) );

		if ( ! $this->connection->can_store_keys() ) {
			return array(
				'ok'      => false,
				'message' => __( 'This site cannot store a sending key safely — it needs the OpenSSL extension and a security key in wp-config.php. Ask your host.', 'gather-grove-core' ),
			);
		}

		$provider = $this->registry->get( $provider_id );

		if ( null === $provider ) {
			return array(
				'ok'      => false,
				'message' => __( 'That is not a provider this version of Gather Grove can set up.', 'gather-grove-core' ),
			);
		}

		$api_key = trim( $api_key );
		$check   = $provider->check_key( $api_key );

		if ( ! $check['ok'] ) {
			return $check;
		}

		// Read BEFORE the new key is stored: the old key is the only way to
		// learn which account a connection made before #193 sends through.
		$account     = $provider instanceof Provider\KnowsSendingAccount ? $provider->sending_account( $api_key ) : '';
		$same        = $this->is_same_account( $provider_id, $provider, $account );
		$was_routing = $this->connection->routes_all_mail();

		if ( ! $this->connection->save_key( $provider_id, $api_key ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'The key was accepted but could not be saved.', 'gather-grove-core' ),
			);
		}

		// 🔑 #193: a key for the SAME account changes nothing that setup
		// proved — the domain, the sender, the streams and the webhooks all
		// belong to the account, not to the key. Restarting setup here once
		// switched a live site's routing off and sent every wp_mail() through
		// the web server's own mail, because a studio removed a token it did
		// not need. Keep the state; only the stored key changes.
		if ( $same ) {
			$this->connection->update(
				array(
					'sending_account' => $account,
					'last_error'      => '',
				)
			);
			$this->repair_webhooks();

			return array(
				'ok'      => true,
				'message' => __( 'Saved. This key is for the same Postmark server, so nothing else changed — your domain and your site\'s email carry on exactly as before.', 'gather-grove-core' ),
			);
		}

		// A key for a different account (or one we could not identify)
		// restarts the proof: whatever was verified was verified for the old
		// account. The domain is kept so the studio does not retype it.
		$this->connection->update(
			array(
				'provider'        => $provider_id,
				'state'           => Connection::STATE_KEY_SAVED,
				'verified_at'     => '',
				'routing'         => false,
				'last_error'      => '',
				'sending_account' => $account,
			)
		);

		// ⚠ Say it when this switched site email off. Silence here is how a
		// studio finds out days later from a family whose receipt went to spam.
		if ( $was_routing && $check['ok'] ) {
			$check['message'] = trim( (string) $check['message'] . ' ' . __( 'This key is for a different Postmark server, so setup starts again. Until it is finished, your site\'s email goes out through your web server\'s own mail.', 'gather-grove-core' ) );
		}

		// 🔑 Webhooks are registered as soon as there is a key to do it with,
		// so nobody ever adds one by hand. A failure here does not fail the
		// connection; the card shows it and offers Repair.
		$this->repair_webhooks();

		return $check;
	}

	/**
	 * Whether a newly pasted key reaches the account this connection already
	 * set up (#193).
	 *
	 * Only matters once setup got past the key: before that there is nothing
	 * to keep. An account we cannot identify (the provider could not be
	 * asked, or does not implement `KnowsSendingAccount`) is treated as
	 * different, which is today's safe behaviour.
	 */
	private function is_same_account( string $provider_id, Provider\Provider $provider, string $account ): bool {
		if ( '' === $account
			|| $this->connection->provider_id() !== $provider_id
			|| ! in_array( $this->connection->state(), array( Connection::STATE_DOMAIN_PENDING, Connection::STATE_DOMAIN_VERIFIED, Connection::STATE_VERIFIED ), true )
			|| ! $provider instanceof Provider\KnowsSendingAccount
		) {
			return false;
		}

		$known = (string) $this->connection->all()['sending_account'];

		// A connection made before #193 never recorded its account: ask with
		// the key it still holds.
		if ( '' === $known ) {
			$old = $this->connection->key();
			if ( null === $old || '' === $old ) {
				return false;
			}
			$known = $provider->sending_account( $old );
		}

		return '' !== $known && $known === $account;
	}

	/**
	 * Stops storing credentials that only setup needed, once setup no longer
	 * needs them (#193, Rob's suggestion).
	 *
	 * For Postmark that is the Account token: it opens the studio's whole
	 * Postmark account, and nothing after the domain is verified uses it —
	 * sending, streams and webhooks are server-level. Written straight to the
	 * vault, NOT through `save_key()`, so nothing about the connection resets.
	 *
	 * @return bool Whether anything was removed.
	 */
	public function shed_setup_credentials(): bool {
		$provider = $this->registry->for_connection( $this->connection );
		$key      = $this->connection->key();

		if ( ! $provider instanceof Provider\KnowsSendingAccount
			|| null === $key
			|| ! in_array( $this->connection->state(), array( Connection::STATE_DOMAIN_VERIFIED, Connection::STATE_VERIFIED ), true )
		) {
			return false;
		}

		$sending = $provider->sending_key( $key );

		if ( $sending === $key || '' === $sending ) {
			return false;
		}

		$changes = array( 'setup_key_shed_at' => gmdate( 'Y-m-d H:i:s' ) );

		// Record the account while the full key is still in hand, so a later
		// re-save can be recognised as the same server.
		if ( '' === (string) $this->connection->all()['sending_account'] ) {
			$changes['sending_account'] = $provider->sending_account( $key );
		}

		if ( ! $this->connection->save_key( $this->connection->provider_id(), $sending ) ) {
			return false;
		}

		$this->connection->update( $changes );

		return true;
	}

	/**
	 * The one-time pass for connections verified before #193 existed: they
	 * still hold the Account token from setup. Runs once per connection, so a
	 * token a studio pastes again on purpose (to set up a new domain) is not
	 * taken away before they use it.
	 */
	public function shed_legacy_setup_credentials(): bool {
		if ( ! empty( $this->connection->all()['setup_key_reviewed'] ) ) {
			return false;
		}

		$shed = $this->shed_setup_credentials();
		$this->connection->update( array( 'setup_key_reviewed' => true ) );

		return $shed;
	}

	/**
	 * Step 2 — register the sending domain and generate the records.
	 *
	 * @return array{ok:bool, message:string, records:array<int, DnsRecord>}
	 */
	public function register_domain( string $domain ): array {
		$this->connection->update( array( 'last_error' => '' ) );

		$domain  = strtolower( trim( $domain ) );
		$problem = self::domain_problem( $domain );

		if ( null !== $problem ) {
			$this->connection->update( array( 'last_error' => $problem ) );

			return array(
				'ok'      => false,
				'message' => $problem,
				'records' => array(),
			);
		}

		// 🚨 Stored BEFORE the provider is called, and kept whatever happens:
		// discarding it on failure made the field look like it had reverted.
		// It is what they intend to send from, not a claim it is verified.
		$changed = $domain !== $this->connection->domain();

		$this->connection->update( array( 'domain' => $domain ) );

		$provider = $this->registry->for_connection( $this->connection );
		$key      = null === $provider ? null : $this->connection->key();

		if ( null === $provider || null === $key ) {
			$message = null === $provider
				? __( 'Connect a provider first.', 'gather-grove-core' )
				: __( 'The saved key could not be read. Paste it again.', 'gather-grove-core' );

			$this->connection->update( array( 'last_error' => $message ) );

			return array(
				'ok'      => false,
				'message' => $message,
				'records' => array(),
			);
		}

		$result = $provider->register_domain( $key, $domain );

		if ( ! $result['ok'] ) {
			$this->connection->update( array( 'last_error' => $result['message'] ) );

			return $result;
		}

		// ⚠ SPF is ours, not the provider's: it is a record about the whole
		// domain, and may already list other senders. See DnsRecord::spf().
		$records = array_merge( $result['records'], array( DnsRecord::spf( $domain, $provider->spf_include() ) ) );

		$changes = array(
			'domain'     => $domain,
			'last_error' => '',
		);

		// A new domain restarts verification; re-registering the same one
		// (a studio re-running setup) must not undo a verified domain.
		if ( $changed || in_array( $this->connection->state(), array( Connection::STATE_UNCONFIGURED, Connection::STATE_KEY_SAVED ), true ) ) {
			$changes['state']       = Connection::STATE_DOMAIN_PENDING;
			$changes['verified_at'] = '';
			$changes['routing']     = false;
		}

		$this->connection->update( $changes );
		$this->connection->store_records( $records );

		return array(
			'ok'      => true,
			'message' => $result['message'],
			'records' => $records,
		);
	}

	/**
	 * Why this cannot be a sending domain, or null when it can.
	 *
	 * 🚨 Checked before the provider is called: Postmark answers a malformed
	 * domain with a 422, which the adapter reads as "already registered", so
	 * an empty field used to register nothing and report success.
	 *
	 * ⚠ A `.local` / `.test` host can never send mail, and it is the likeliest
	 * wrong answer on the likeliest machine to be setting this up on.
	 */
	public static function domain_problem( string $domain ): ?string {
		if ( '' === $domain ) {
			return __( 'Enter the domain your email should come from, like example.com.', 'gather-grove-core' );
		}

		if ( false !== strpos( $domain, '@' ) ) {
			return __( 'That looks like an email address. Enter just the domain — the part after the @.', 'gather-grove-core' );
		}

		if ( false === strpos( $domain, '.' ) || ! preg_match( '/^[a-z0-9.-]+$/', $domain ) ) {
			return __( 'That is not a domain name.', 'gather-grove-core' );
		}

		foreach ( array( '.local', '.test', '.localhost', '.invalid', '.example' ) as $suffix ) {
			if ( str_ends_with( $domain, $suffix ) ) {
				return sprintf(
					/* translators: %s: the domain the operator typed. */
					__( '“%s” is a local development address, so no email can ever be delivered from it. Use the real domain your studio sends from — the same one your website is on when it is live.', 'gather-grove-core' ),
					$domain
				);
			}
		}

		return null;
	}

	/**
	 * Step 3 — ask the provider whether the domain is verified yet.
	 *
	 * ⚠ Advances to `domain_verified`, not `verified`: the live test send is
	 * still owed.
	 *
	 * @return array{ok:bool, verified:bool, message:string}
	 */
	public function check_domain(): array {
		$provider = $this->registry->for_connection( $this->connection );
		$key      = null === $provider ? null : $this->connection->key();

		if ( null === $provider || null === $key || '' === $this->connection->domain() ) {
			return array(
				'ok'       => false,
				'verified' => false,
				'message'  => __( 'Register a sending domain first.', 'gather-grove-core' ),
			);
		}

		// #193: once the setup-only token is gone, a re-check cannot be asked
		// — and must not read as "not verified". The domain stays exactly as
		// it was proved; the studio is told what a re-check would need.
		if ( $provider instanceof Provider\KnowsSendingAccount
			&& $provider->sending_key( $key ) === $key
			&& in_array( $this->connection->state(), array( Connection::STATE_DOMAIN_VERIFIED, Connection::STATE_VERIFIED ), true )
		) {
			return array(
				'ok'       => true,
				'verified' => true,
				'message'  => __( 'Your domain is verified. To have Postmark check it again, paste your key once more with your Account token after it.', 'gather-grove-core' ),
			);
		}

		$result = $provider->check_domain( $key, $this->connection->domain() );

		if ( $result['ok'] && $result['verified'] && in_array( $this->connection->state(), array( Connection::STATE_KEY_SAVED, Connection::STATE_DOMAIN_PENDING ), true ) ) {
			$this->connection->update( array( 'state' => Connection::STATE_DOMAIN_VERIFIED ) );
		}

		if ( $result['ok'] && $result['verified'] ) {
			$this->shed_setup_credentials();
		}

		return $result;
	}

	/**
	 * Which records are live in DNS right now, keyed like `records()`.
	 *
	 * 🚨 This is the answer to "which one is it waiting on?". Without it the
	 * screen can only say "not verified yet" over three correct-looking rows.
	 *
	 * @return array<int, bool>
	 */
	public function records_live( ?Dns\DnsLookup $dns = null ): array {
		$dns = $dns ?? new Dns\SystemDnsLookup();
		$out = array();

		foreach ( $this->connection->records() as $i => $record ) {
			$out[ $i ] = false;

			foreach ( $dns->values( $record->host, $record->type ) as $actual ) {
				if ( $record->is_published( $actual ) ) {
					$out[ $i ] = true;
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * The From name and address.
	 *
	 * ⚠ Changing who mail comes from invalidates the test send (a different
	 * path is now in use), so a verified connection drops back to
	 * `domain_verified` — see `Connection::invalidate_verification()`.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function set_from( string $email, string $name ): array {
		$email = trim( $email );

		if ( '' !== $email && ! is_email( $email ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'That is not an email address.', 'gather-grove-core' ),
			);
		}

		$before = $this->connection->from_header();

		$this->connection->update(
			array(
				'from_email' => $email,
				'from_name'  => trim( wp_strip_all_tags( $name ) ),
			)
		);

		if ( $this->connection->is_verified() && $before !== $this->connection->from_header() ) {
			$this->connection->invalidate_verification();
			$this->connection->update( array( 'routing' => false ) );

			return array(
				'ok'      => true,
				'message' => __( 'Saved. Send one more test, since the address changed.', 'gather-grove-core' ),
			);
		}

		return array(
			'ok'      => true,
			'message' => __( 'Saved.', 'gather-grove-core' ),
		);
	}

	/**
	 * Step 4 — the live test send, the one thing that proves the path.
	 *
	 * ## 🚨 An on-domain test does not finish setup, and that is the point
	 *
	 * A Postmark account awaiting approval may send only to its own domain. A
	 * test to an on-domain address succeeds whether or not the account can
	 * reach a single member, so only an off-domain recipient finishes setup.
	 * Pulse learned this by watching a live setup reach `verified` on an
	 * account that could email nobody.
	 *
	 * ⚠ Sent through the provider directly, not through `wp_mail()`: the test
	 * proves the connection, whether or not routing is on yet.
	 *
	 * @return array{ok:bool, verified:bool, message:string}
	 */
	public function send_test( string $to ): array {
		$to = sanitize_email( $to );

		if ( '' === $to || ! is_email( $to ) ) {
			return array(
				'ok'       => false,
				'verified' => false,
				'message'  => __( 'That is not an email address.', 'gather-grove-core' ),
			);
		}

		$provider = $this->registry->for_connection( $this->connection );
		$key      = null === $provider ? null : $this->connection->key();

		if ( null === $provider || null === $key ) {
			return array(
				'ok'       => false,
				'verified' => false,
				'message'  => __( 'Connect a provider first.', 'gather-grove-core' ),
			);
		}

		$sent = $provider->send(
			$key,
			array(
				'from'    => $this->connection->from_header(),
				'to'      => $to,
				'subject' => __( 'Your Gather Grove email setup works', 'gather-grove-core' ),
				'body'    => '<p>' . esc_html__( 'If you are reading this, your site can send email through your own provider. Nothing else to do.', 'gather-grove-core' ) . '</p>',
				// 🔑 Transactional: a setup test goes to the operator, not a
				// member, and must not depend on anyone's marketing consent.
				'purpose' => 'transactional',
			)
		);

		if ( ! $sent ) {
			$reason  = $provider->last_send_error();
			$message = sprintf(
				/* translators: %s: the provider's own explanation of the refusal. */
				__( 'The test email was not accepted. %s', 'gather-grove-core' ),
				'' !== $reason ? $reason : __( 'The provider did not say why.', 'gather-grove-core' )
			);

			$this->connection->update( array( 'last_error' => $message ) );

			Logger::warning( 'Email delivery test send failed.', array( 'reason' => $message ) );

			return array(
				'ok'       => false,
				'verified' => false,
				'message'  => $message,
			);
		}

		if ( $this->connection->is_on_domain( $to ) ) {
			$this->connection->update( array( 'last_error' => '' ) );

			return array(
				'ok'       => true,
				'verified' => false,
				'message'  => sprintf(
					/* translators: 1: the address the test went to, 2: the sending domain. */
					__( 'Sent, and %1$s is on %2$s — so that proves your records are right, but not that your account can reach anyone else. Providers often let a new account email its own domain while it is still waiting to be approved. Send one more to an address somewhere else, like a personal Gmail: that is the one that proves your members will get their email.', 'gather-grove-core' ),
					$to,
					$this->connection->domain()
				),
			);
		}

		$this->connection->update(
			array(
				'state'       => Connection::STATE_VERIFIED,
				'verified_at' => current_time( 'mysql', true ),
				'last_error'  => '',
			)
		);

		// Setup is finished: nothing from here on needs the setup-only token.
		$this->shed_setup_credentials();

		return array(
			'ok'       => true,
			'verified' => true,
			'message'  => sprintf(
				/* translators: %s: an email address. */
				__( 'Sent. Check %s — if it arrived, your email is ready.', 'gather-grove-core' ),
				$to
			),
		);
	}

	/**
	 * The streams this connection sends on, for webhook registration.
	 *
	 * @return array<int, string>
	 */
	public function streams(): array {
		$provider = $this->registry->for_connection( $this->connection );

		if ( null === $provider ) {
			return array();
		}

		return array_values( array_unique( array_filter( array( 'outbound', (string) $provider->marketing_stream() ) ) ) );
	}

	/**
	 * Creates or re-points core's webhook on every stream (ADR 0017 §5.4).
	 *
	 * The result is kept on the connection so the card can show webhook
	 * health without calling Postmark on every page load.
	 *
	 * @param array<int, string> $previous The receiver's address on the old
	 *                                     site, after a move (since 0.85.0):
	 *                                     a webhook there is re-pointed.
	 * @return array<string, array{state:string, id:int, message:string}>
	 */
	public function repair_webhooks( array $previous = array() ): array {
		$key = $this->connection->key();

		if ( 'postmark' !== $this->connection->provider_id() || null === $key ) {
			return array();
		}

		$result = ( new PostmarkWebhooks( $this->client ) )->ensure( $key, Receiver::url( 'postmark' ), $this->streams(), $previous );

		$this->connection->update(
			array(
				'webhooks'            => $result,
				'webhooks_checked_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return $result;
	}

	/**
	 * Turns "send all site email through the provider" on or off.
	 *
	 * 🚨 On only when it can actually work: the connection verified by a live
	 * send, and no plugin replacing `wp_mail()` itself (then `pre_wp_mail`
	 * never runs and the switch would claim something that is not true).
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function set_routing( bool $on ): array {
		if ( ! $on ) {
			$this->connection->update( array( 'routing' => false ) );

			return array(
				'ok'      => true,
				'message' => __( 'Site email is back to being sent the way it was before.', 'gather-grove-core' ),
			);
		}

		if ( ! $this->connection->is_verified() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Finish setup first: a test email has to reach an address outside your domain.', 'gather-grove-core' ),
			);
		}

		if ( $this->detector->blocks_routing() ) {
			$names = implode( ', ', array_column( $this->detector->detect(), 'name' ) );

			return array(
				'ok'      => false,
				'message' => sprintf(
					/* translators: %s: plugin name(s), e.g. "FluentSMTP". */
					__( '%s is handling your site\'s email in a way that cannot be shared. Deactivate it first, then switch this on.', 'gather-grove-core' ),
					'' !== $names ? $names : __( 'Another plugin', 'gather-grove-core' )
				),
			);
		}

		$this->connection->update( array( 'routing' => true ) );

		$others = array_column( $this->detector->detect(), 'name' );

		return array(
			'ok'      => true,
			'message' => array() === $others
				? __( 'All your site\'s email now goes through your provider.', 'gather-grove-core' )
				: sprintf(
					/* translators: %s: plugin name(s), e.g. "FluentSMTP". */
					__( 'All your site\'s email now goes through your provider. %s is no longer needed for sending; you can deactivate it.', 'gather-grove-core' ),
					implode( ', ', $others )
				),
		);
	}

	/**
	 * Disconnects: forgets the key and resets the connection, keeping the
	 * From address and domain the studio typed.
	 *
	 * 🔑 Routing goes off first, so mail falls back to WordPress the moment
	 * the key is gone rather than failing.
	 */
	public function disconnect(): void {
		$provider = $this->connection->provider_id();

		$this->connection->update(
			array(
				'routing'     => false,
				'state'       => Connection::STATE_UNCONFIGURED,
				'provider'    => '',
				'verified_at' => '',
				'records'     => array(),
				'webhooks'    => array(),
				'last_error'  => '',
			)
		);

		if ( '' !== $provider ) {
			$this->connection->forget_key( $provider );
		}
	}
}
