<?php
/**
 * Postmark — the reference onboarding flow.
 *
 * @package GatherGrove\Core\Mail\Provider
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Provider;

use GatherGrove\Core\Mail\Dns\DnsRecord;

defined( 'ABSPATH' ) || exit;

/**
 * The provider §2.2b is written around.
 *
 * Promoted from Pulse's `Transport\Provider\PostmarkProvider` (ADR 0017 step 2).
 * The `§` references are to Pulse's spec (`pulse-spec-draft.md`).
 *
 * ## 🚨 Postmark needs TWO tokens, and §2.2b's "one paste" cannot cover both
 *
 * Sending is a *server*-level operation and needs a **Server token**. Registering
 * a domain is an *account*-level operation and needs the **Account token**. They
 * look alike, they are pasted into the same kind of box, and using the wrong one
 * produces a bare 401.
 *
 * ⚠ **This is the second provider of three where §2.2b's "one browser tab and
 * one paste" is not achievable** — SES needs an access key and a secret. The
 * promise holds for *sending*; it does not hold for the domain automation built
 * on top. Worth saying plainly rather than discovering per provider.
 *
 * So the stored credential is `server-token:account-token`, the same compound
 * shape `SesProvider` uses, and **the account half is optional**. Without it
 * sending works completely and only the domain automation is unavailable — with
 * a message saying so, rather than a 401 nobody can read. A studio that only
 * ever sends through an already-verified domain never needs the second token.
 *
 * 🔑 The first draft of this class stored one token and sent it to both kinds of
 * endpoint, while its own docblock claimed the two were "stored separately".
 * That is the failure M7 recorded — a comment telling the next reader a problem
 * is handled when it is not.
 *
 * 🔑 **Message streams are Postmark's reputation isolation** (§2.3 #6): the
 * `broadcast` stream is separate from `outbound`, so a campaign that draws
 * complaints cannot poison booking confirmations.
 *
 * @since 0.64.0 (Pulse 0.10.0)
 */
final class PostmarkProvider implements Provider, KnowsSendingAccount {

	public const ID = 'postmark';

	private const API = 'https://api.postmarkapp.com';

	/**
	 * 🚨 **Postmark's list endpoints REQUIRE `count` and `offset`.**
	 *
	 * Without them `/domains` answers **422**, not 200 — so a perfectly valid
	 * Account token reads as rejected, and the message blames the operator for
	 * pasting the wrong value. That is exactly what happened on the first real
	 * setup: correct token, correct page, and a screen insisting it was wrong.
	 *
	 * ⚠ The failure is indistinguishable from a bad token unless the provider's
	 * own words are surfaced — which is why they now are.
	 */
	private const LIST_QUERY = '?count=500&offset=0';

	/**
	 * See `Provider::last_send_error()`.
	 *
	 * @var string
	 */
	private string $last_send_error = '';

	/**
	 * See `Provider::last_message_id()`.
	 *
	 * @var string
	 */
	private string $last_message_id = '';

	public function __construct( private readonly ProviderClient $client ) {}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Postmark';
	}

	public function summary(): string {
		return __( 'The one we recommend. Setup is simple, delivery is excellent, and the free tier covers a small studio. Around $15/month once you outgrow it.', 'gather-grove-core' );
	}

	public function tagline(): string {
		return __( 'Recommended — simplest setup, free to start', 'gather-grove-core' );
	}

	public function signup_url(): string {
		return 'https://account.postmarkapp.com/sign_up';
	}

	public function key_hint(): string {
		return __( 'Your Server token, from Postmark under Servers → API Tokens. To let Gather Grove set your domain up for you, add your Account token after it separated by a colon — find it under Account → API Tokens.', 'gather-grove-core' );
	}

	/**
	 * Splits the stored credential into its two halves.
	 *
	 * @return array{0: string, 1: string} Server token, account token ('' when absent).
	 */
	private function tokens( string $api_key ): array {
		$parts = array_pad( explode( ':', trim( $api_key ), 2 ), 2, '' );

		return array( trim( (string) $parts[0] ), trim( (string) $parts[1] ) );
	}

	/**
	 * `server:<ID>` from `GET /server` — the ID, never the name. Two of one
	 * studio's servers were both called "Inspire Roots", and a half-done switch
	 * once read "verified" on the wrong one.
	 */
	public function sending_account( string $api_key ): string {
		[ $server_token ] = $this->tokens( $api_key );

		if ( '' === $server_token ) {
			return '';
		}

		$response = $this->client->request(
			'GET',
			self::API . '/server',
			array(),
			array( 'X-Postmark-Server-Token' => $server_token )
		);

		$id = 200 === $response['status'] ? (string) ( $response['body']['ID'] ?? '' ) : '';

		return '' === $id ? '' : 'server:' . $id;
	}

	/**
	 * The Server token alone. The Account token opens the studio's whole
	 * Postmark account and is used only to register and check a domain;
	 * sending, streams and webhooks are all server-level.
	 */
	public function sending_key( string $api_key ): string {
		[ $server_token ] = $this->tokens( $api_key );

		return '' === $server_token ? trim( $api_key ) : $server_token;
	}

	/**
	 * The message shown when domain automation is asked for without the second
	 * token.
	 */
	private function needs_account_token(): string {
		return __( 'Setting your domain up automatically needs your Postmark Account token as well. Paste your key again as server-token:account-token — the Account token is under Account → API Tokens.', 'gather-grove-core' );
	}

	/**
	 * @return array{ok:bool, message:string}
	 */
	public function check_key( string $api_key ): array {
		[ $server_token, $account_token ] = $this->tokens( $api_key );

		$response = $this->client->request(
			'GET',
			self::API . '/server',
			array(),
			array( 'X-Postmark-Server-Token' => $server_token )
		);

		if ( 200 === $response['status'] ) {
			// ⚠ Validated here rather than at domain-registration time. A studio
			// who pasted the wrong second token should find out now, while they
			// still have both tabs open — not three steps later.
			if ( '' !== $account_token ) {
				$account = $this->client->request(
					'GET',
					self::API . '/domains' . self::LIST_QUERY,
					array(),
					array( 'X-Postmark-Account-Token' => $account_token )
				);

				if ( 200 !== $account['status'] ) {
					return array(
						'ok'      => false,
						// ⚠ Postmark's own words, appended. A generic "did not
						// accept it" sent the first real setup hunting for a
						// token that was already correct — the fault was a
						// missing query parameter on our side, and only the
						// provider's message could have said so.
						'message' => sprintf(
							/* translators: %s: the provider's own explanation. */
							__( 'The Server token works, but Postmark did not accept the second one. The Account token is a different value, under Account → API Tokens. Postmark said: %s', 'gather-grove-core' ),
							$this->failure_message( $account )
						),
					);
				}
			}

			return array(
				'ok'      => true,
				'message' => '' !== $account_token
					? __( 'Connected to Postmark. Gather Grove can set your sending domain up for you.', 'gather-grove-core' )
					: __( 'Connected to Postmark. Add your Account token too if you would like Gather Grove to set your domain up for you.', 'gather-grove-core' ),
			);
		}

		if ( 401 === $response['status'] ) {
			// See the class docblock — the single likeliest setup failure.
			return array(
				'ok'      => false,
				'message' => __( 'Postmark did not accept that token. Make sure it is a Server token from Servers → API Tokens, not the Account token.', 'gather-grove-core' ),
			);
		}

		return array(
			'ok'      => false,
			'message' => $this->failure_message( $response ),
		);
	}

	/**
	 * @return array{ok:bool, message:string, records:array<int, DnsRecord>}
	 */
	public function register_domain( string $api_key, string $domain ): array {
		[ , $account_token ] = $this->tokens( $api_key );

		if ( '' === $account_token ) {
			return array(
				'ok'      => false,
				'message' => $this->needs_account_token(),
				'records' => array(),
			);
		}

		$response = $this->client->request(
			'POST',
			self::API . '/domains',
			array( 'Name' => $domain ),
			array( 'X-Postmark-Account-Token' => $account_token )
		);

		if ( 200 !== $response['status'] && 422 !== $response['status'] ) {
			return array(
				'ok'      => false,
				'message' => $this->failure_message( $response ),
				'records' => array(),
			);
		}

		// 🚨 **A 422 body is an ERROR object, not a domain.** Postmark answers
		// 422 when it refuses the create, and the usual reason is that the
		// domain is already registered — a studio re-running a half-finished
		// setup, which must not be told their own domain is a problem. But the
		// body then carries `ErrorCode` and `Message` and **none** of the
		// record fields, so treating it as success returned `ok` with an empty
		// record set: the setup table showed the SPF row (generated locally)
		// and no DKIM row at all, with nothing anywhere saying why.
		//
		// 🔑 `SesProvider` re-fetches the identity on its equivalent 409. The
		// two adapters had diverged on the same idea.
		if ( 422 === $response['status'] ) {
			$existing = $this->fetch_domain( $account_token, $domain );

			// ⚠ Nothing to fetch means the 422 was NOT "already registered" —
			// an invalid name, say. That is a real refusal, and Postmark's own
			// words are the only thing that can explain it.
			if ( array() === $existing ) {
				return array(
					'ok'      => false,
					'message' => $this->failure_message( $response ),
					'records' => array(),
				);
			}

			$response['body'] = $existing;
		}

		return array(
			'ok'      => true,
			'message' => __( 'Domain registered with Postmark.', 'gather-grove-core' ),
			'records' => $this->records_from( $response['body'], $domain ),
		);
	}

	/**
	 * Postmark's full record for one domain, looked up by name.
	 *
	 * ⚠ There is no get-domain-by-name endpoint: the list gives an `ID`, and
	 * only `GET /domains/{id}` carries the DKIM and Return-Path fields. Both
	 * calls have to succeed for there to be anything worth showing.
	 *
	 * @return array<string, mixed> Empty when the domain is not there, or the
	 *                              lookup could not be completed.
	 */
	private function fetch_domain( string $account_token, string $domain ): array {
		$list = $this->client->request(
			'GET',
			self::API . '/domains' . self::LIST_QUERY,
			array(),
			array( 'X-Postmark-Account-Token' => $account_token )
		);

		if ( 200 !== $list['status'] ) {
			return array();
		}

		foreach ( (array) ( $list['body']['Domains'] ?? array() ) as $row ) {
			if ( strtolower( (string) ( $row['Name'] ?? '' ) ) !== strtolower( $domain ) ) {
				continue;
			}

			$id = (int) ( $row['ID'] ?? 0 );

			if ( $id <= 0 ) {
				return array();
			}

			$detail = $this->client->request(
				'GET',
				self::API . '/domains/' . $id,
				array(),
				array( 'X-Postmark-Account-Token' => $account_token )
			);

			return 200 === $detail['status'] ? (array) $detail['body'] : array();
		}

		return array();
	}

	/**
	 * @return array{ok:bool, verified:bool, message:string}
	 */
	public function check_domain( string $api_key, string $domain ): array {
		[ , $account_token ] = $this->tokens( $api_key );

		if ( '' === $account_token ) {
			return array(
				'ok'       => false,
				'verified' => false,
				'message'  => $this->needs_account_token(),
			);
		}

		$response = $this->client->request(
			'GET',
			self::API . '/domains' . self::LIST_QUERY,
			array(),
			array( 'X-Postmark-Account-Token' => $account_token )
		);

		if ( 200 !== $response['status'] ) {
			return array(
				'ok'       => false,
				'verified' => false,
				'message'  => $this->failure_message( $response ),
			);
		}

		foreach ( (array) ( $response['body']['Domains'] ?? array() ) as $row ) {
			if ( strtolower( (string) ( $row['Name'] ?? '' ) ) !== strtolower( $domain ) ) {
				continue;
			}

			$id = (int) ( $row['ID'] ?? 0 );

			// 🚨 **Postmark must be ASKED to re-check.** `GET /domains` reports
			// a cached status; it does not look at DNS. The first cut only read
			// that value, so a studio who had published every record correctly
			// sat on "has not verified the records yet" indefinitely, refreshing
			// a screen that was never going to change its mind.
			//
			// §2.2b promises the setup "polls until they resolve" — polling a
			// value that nothing refreshes is not polling. These two endpoints
			// are what Postmark's own Verify button calls.
			$dkim        = $this->verify( $account_token, $id, 'verifyDkim' );
			$return_path = $this->verify( $account_token, $id, 'verifyReturnPath' );

			// ⚠ BOTH must be true. DKIM alone signs the mail but leaves the
			// envelope sender on Postmark's domain, which is what produces the
			// "via postmarkapp.com" line in Gmail — technically delivered, and
			// it looks like a phishing attempt to the member.
			$verified = ( $dkim ?? ! empty( $row['DKIMVerified'] ) )
				&& ( $return_path ?? ! empty( $row['ReturnPathDomainVerified'] ) );

			return array(
				'ok'       => true,
				'verified' => $verified,
				'message'  => $verified
					? __( 'Postmark has verified your domain.', 'gather-grove-core' )
					: __( 'Postmark checked your DNS and is still missing something. The table above shows which record it cannot see.', 'gather-grove-core' ),
			);
		}

		return array(
			'ok'       => true,
			'verified' => false,
			'message'  => __( 'Postmark does not have this domain registered yet.', 'gather-grove-core' ),
		);
	}

	/**
	 * Asks Postmark to look at DNS again for one half of the setup.
	 *
	 * ⚠ Returns **null** when the call itself could not be made, so the caller
	 * falls back to the cached flag rather than reading a failed request as
	 * "not verified". A network hiccup must not tell a studio their correct DNS
	 * is wrong.
	 *
	 * @param string $endpoint `verifyDkim` or `verifyReturnPath`.
	 */
	private function verify( string $account_token, int $domain_id, string $endpoint ): ?bool {
		if ( $domain_id <= 0 ) {
			return null;
		}

		$response = $this->client->request(
			'PUT',
			self::API . '/domains/' . $domain_id . '/' . $endpoint,
			array(),
			array( 'X-Postmark-Account-Token' => $account_token )
		);

		if ( 200 !== $response['status'] ) {
			return null;
		}

		return 'verifyDkim' === $endpoint
			? ! empty( $response['body']['DKIMVerified'] )
			: ! empty( $response['body']['ReturnPathDomainVerified'] );
	}

	/**
	 * Postmark's link-tracking mode for marketing mail.
	 *
	 * `HtmlAndText` rather than `HtmlOnly`: Pulse sends an HTML body today, and
	 * the day it adds a plain-text part that part would otherwise carry
	 * untracked copies of every link — a click from a text-only client
	 * silently invisible. Choosing the wider mode now costs nothing.
	 */
	private const TRACK_LINKS = 'HtmlAndText';

	/**
	 * @param array<string, mixed> $message
	 */
	public function send( string $api_key, array $message ): bool {
		$marketing = 'marketing' === ( $message['purpose'] ?? '' );

		$payload = array(
			'From'          => (string) ( $message['from'] ?? '' ),
			'To'            => (string) ( $message['to'] ?? '' ),
			'Subject'       => (string) ( $message['subject'] ?? '' ),
			'MessageStream' => $marketing
				? (string) $this->marketing_stream()
				: 'outbound',
		);

		// ## 🚨 Plain text stays plain text (new in core, for the router)
		//
		// Pulse only ever sent HTML. WordPress's own mail — password resets,
		// admin notices, many plugins' — is `text/plain` by default, and put in
		// `HtmlBody` its line breaks collapse into one paragraph and a reset link
		// runs into the sentence around it. `content_type` is absent on Pulse's
		// messages, so they keep going out exactly as before.
		if ( 'text/plain' === strtolower( (string) ( $message['content_type'] ?? 'text/html' ) ) ) {
			$payload['TextBody'] = (string) ( $message['body'] ?? '' );
		} else {
			$payload['HtmlBody'] = (string) ( $message['body'] ?? '' );
		}

		// Cc, Bcc, Reply-To and attachments: `wp_mail()` supports them, so the
		// router passes them and Postmark takes each as its own field.
		foreach ( array(
			'cc'       => 'Cc',
			'bcc'      => 'Bcc',
			'reply_to' => 'ReplyTo',
		) as $key => $field ) {
			if ( '' !== (string) ( $message[ $key ] ?? '' ) ) {
				$payload[ $field ] = (string) $message[ $key ];
			}
		}

		if ( ! empty( $message['attachments'] ) && is_array( $message['attachments'] ) ) {
			$payload['Attachments'] = array_values( $message['attachments'] );
		}

		// ## 🔑 Tracking is asked for on the message, not left to the server
		//
		// Postmark tracks opens and clicks only when told to, per message or
		// per server. M12 wired the webhook that RECEIVES opens and clicks and
		// never asked for them — so on a server whose tracking defaults were
		// off (every new one), the webhook card was live and the columns it
		// promised stayed at zero. The setup copy blamed the studio ("switch
		// tracking on in Postmark") for a field this class had simply not sent.
		//
		// ⚠ Marketing only, deliberately. A class reminder's links are not
		// rewritten through a click domain and a receipt carries no pixel: a
		// transactional message is not something to measure engagement on,
		// and a member forwarding a booking confirmation should get the link
		// they were sent.
		if ( $marketing ) {
			$payload['TrackOpens'] = true;
			$payload['TrackLinks'] = self::TRACK_LINKS;
		}

		// The one-click unsubscribe pair, among others. See `MessageHeaders`.
		$headers = MessageHeaders::name_value_list( $message );

		if ( $headers ) {
			$payload['Headers'] = $headers;
		}

		[ $server_token ] = $this->tokens( $api_key );

		$response = $this->client->request(
			'POST',
			self::API . '/email',
			$payload,
			array( 'X-Postmark-Server-Token' => $server_token )
		);

		if ( 200 === $response['status'] ) {
			$this->last_send_error = '';
			$this->last_message_id = (string) ( $response['body']['MessageID'] ?? '' );

			return true;
		}

		$this->last_message_id = '';

		// 🔑 Postmark's refusals are already written for a human — "you are
		// trying to send with a From address that doesn't have a corresponding
		// Sender Signature", "account pending approval". Nothing here can
		// improve on that; the only mistake available is discarding it.
		$this->last_send_error = $this->failure_message( $response ) . $this->approval_hint( $response );

		return false;
	}

	/**
	 * The one refusal that needs a next step Postmark does not give.
	 *
	 * ## 🚨 This is the SES sandbox, on the provider we recommend
	 *
	 * A Postmark account awaiting approval may send **only to its own sending
	 * domain**. That is the same shape as the SES sandbox that `SesProvider`'s
	 * docblock calls out as *"exactly the shape of failure `parity-arc-2026.md`
	 * §10.0.1b names as the thing that could prove the whole in-house decision
	 * wrong"* — and it went unhandled here, because Postmark's setup is
	 * otherwise the easiest of the three and reads as finished.
	 *
	 * Postmark says what the rule is; it does not say the account is waiting on
	 * a person, or that asking is what clears it. A studio reading only the
	 * refusal reasonably concludes the restriction is permanent and sends their
	 * test somewhere it will pass — which is precisely how a setup reaches
	 * "verified" while unable to reach a single member.
	 *
	 * ⚠ **Matched on Postmark's own wording, deliberately kept to a hint.** The
	 * status code is shared with a dozen unrelated validation failures, so the
	 * message is the only thing that identifies this one. If Postmark rewords
	 * it the hint silently stops appearing and the refusal itself still shows —
	 * degrading to today's behaviour rather than to a wrong instruction.
	 *
	 * @param array{status:int, body:array<string, mixed>, error:string} $response
	 */
	private function approval_hint( array $response ): string {
		$detail = strtolower( (string) ( $response['body']['Message'] ?? '' ) );

		if ( false === strpos( $detail, 'pending approval' ) ) {
			return '';
		}

		return ' ' . __( 'This is not something you have set up wrongly: new Postmark accounts wait for approval before they can send to anyone outside your own domain. Ask Postmark to approve your account — it is a short form in their dashboard, and they usually answer the same day. Until they do, your studio cannot email its members.', 'gather-grove-core' );
	}

	public function last_send_error(): string {
		return $this->last_send_error;
	}

	public function last_message_id(): string {
		return $this->last_message_id;
	}

	public function marketing_stream(): ?string {
		return 'broadcast';
	}

	public function spf_include(): string {
		return 'spf.mtasv.net';
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<int, DnsRecord>
	 */
	private function records_from( array $body, string $domain ): array {
		$records = array();

		// ⚠ **Postmark names the DKIM key in two different places.** While a key
		// is waiting to be seen in DNS it is `DKIMPendingHost`; once verified it
		// moves to `DKIMHost`. Reading only the pending pair showed no DKIM row
		// at all to a studio re-running setup on a domain that had got part of
		// the way — which is precisely who is looking at that table.
		$dkim_host  = (string) ( $body['DKIMPendingHost'] ?? '' );
		$dkim_value = (string) ( $body['DKIMPendingTextValue'] ?? '' );

		if ( '' === $dkim_host ) {
			$dkim_host  = (string) ( $body['DKIMHost'] ?? '' );
			$dkim_value = (string) ( $body['DKIMTextValue'] ?? '' );
		}

		if ( '' !== $dkim_host ) {
			$records[] = new DnsRecord(
				'TXT',
				$dkim_host,
				$dkim_value,
				__( 'Signs your emails so they are provably from you. This is a NEW record — if you already have other _domainkey records, from Google or Zoho or anyone else, leave them exactly as they are. Unlike SPF, every sender gets its own and they work side by side.', 'gather-grove-core' )
			);
		}

		if ( ! empty( $body['ReturnPathDomainCNAMEValue'] ) ) {
			$records[] = new DnsRecord(
				'CNAME',
				(string) ( $body['ReturnPathDomain'] ?? 'pm-bounces.' . $domain ),
				(string) $body['ReturnPathDomainCNAMEValue'],
				__( 'Makes bounces come back to you, and stops "via postmarkapp.com" appearing next to your name.', 'gather-grove-core' )
			);
		}

		return $records;
	}

	/**
	 * @param array{status:int, body:array<string, mixed>, error:string} $response
	 */
	private function failure_message( array $response ): string {
		if ( '' !== $response['error'] ) {
			return sprintf(
				/* translators: %s: an HTTP error message. */
				__( 'Could not reach Postmark: %s', 'gather-grove-core' ),
				$response['error']
			);
		}

		$detail = (string) ( $response['body']['Message'] ?? '' );

		return '' !== $detail
			? sprintf(
				/* translators: %s: the provider's own error message. */
				__( 'Postmark said: %s', 'gather-grove-core' ),
				$detail
			)
			: sprintf(
				/* translators: %d: an HTTP status code. */
				__( 'Postmark returned HTTP %d.', 'gather-grove-core' ),
				$response['status']
			);
	}
}
