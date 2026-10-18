<?php
/**
 * Every wp_mail() becomes a "sent" or "failed" announcement.
 *
 * @package GatherGrove\Core\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Messages;

use GatherGrove\Core\Mail\Router;

defined( 'ABSPATH' ) || exit;

/**
 * A plugin appends {@see MessageRegistry::tag()} to a `wp_mail()` call's
 * headers; this class turns the successful send into
 * {@see MessageRegistry::ACTION_SENT} — "booking.reminder went to
 * ana@example.test" — so the managing plugin (Pulse) can show "last sent"
 * and join the provider's delivery events to it. Core stores nothing
 * (ADR 0012). core 0.69.0; bundle-handshakes §2.16.
 *
 * 🔑 **Since 0.70.0 every email is announced, not only tagged ones**, so
 * "did the password reset go?" has an answer on the site:
 *
 * - an untagged send → {@see MessageRegistry::ACTION_SENT_UNTAGGED} (same
 *   payload, no key). WordPress's own emails are tagged `wordpress.*` by
 *   {@see WordPressMail}, so what is left is other plugins' mail;
 * - a failed send, tagged or not → {@see MessageRegistry::ACTION_FAILED}
 *   with the reason (Postmark's own words on the provider rail);
 * - a send another plugin's `pre_wp_mail` callback took over (it answered
 *   without firing `wp_mail_succeeded` / `wp_mail_failed`) → announced on
 *   the matching action with `provider` = {@see PROVIDER_OTHER}
 *   ({@see on_pre_wp_mail()}). Before 0.70.0 that send vanished.
 *
 * A test send is still never announced, on any action.
 *
 * ## The request, step by step
 *
 * 1. `wp_mail` filter at `PHP_INT_MAX` ({@see filter_mail()}): the stash is
 *    RESET, the `X-GG-Message*` lines are read and 🚨 **stripped** — they
 *    never reach a provider or PHPMailer, on either rail — and the message's
 *    key ('' when untagged or malformed), user, ref, test flag, To, Cc,
 *    subject and purpose are stashed. The filter runs after every other `wp_mail` filter, so it sees
 *    the headers as they will be sent, and it runs before `pre_wp_mail`, so
 *    the Router never sees a tag.
 * 2. Provider rail only — {@see Router::SENT_ACTION} ({@see on_provider_sent()}):
 *    the provider's message id and id are added to the stash. The Router
 *    fires it BEFORE `wp_mail_succeeded` (swapped in 0.69.0) so step 3 has it.
 * 3. `wp_mail_succeeded` ({@see on_succeeded()}): a non-test stash is
 *    cleared and announced — on ACTION_SENT when tagged, ACTION_SENT_UNTAGGED
 *    when not. On the plain PHPMailer rail `provider` and
 *    `provider_message_id` are ''.
 * 4. `wp_mail_failed` ({@see on_failed()}): a non-test stash is cleared and
 *    announced on ACTION_FAILED with the error.
 * 5. `pre_wp_mail` at `PHP_INT_MAX` ({@see on_pre_wp_mail()}): if a callback
 *    answered (true/false) and the stash is STILL there, nobody fired step 3
 *    or 4 — another mailer took the message. It is announced as sent or
 *    failed with `provider` = 'other'. The Router's own answer never gets
 *    here: it fires step 3 or 4 before it returns.
 *
 * The stash is one message deep and reset on every `wp_mail()`, so two sends
 * in one request never bleed into each other. Listeners on steps 2–4 run
 * first (`PHP_INT_MIN`) so a listener that itself sends mail cannot reset the
 * stash out from under us; the stash is cleared BEFORE any announcement
 * fires for the same reason.
 *
 * ## ACTION_SENT payload
 *
 * `( string $key, array $sent )`, `$sent` =
 * - `to`, `cc`: list<string> of bare, lowercased addresses (Bcc is never
 *   reported);
 * - `user_id`: int (0 when the sender did not say);
 * - `ref`: string ('' when none);
 * - `subject`: string;
 * - `provider`: e.g. 'postmark', '' on the plain rail;
 * - `provider_message_id`: string, '' on the plain rail;
 * - `stream`: 'transactional' | 'marketing' — the purpose that picked the
 *   provider's stream (the `X-GG-Purpose` header, or the Router's resolved
 *   purpose on the provider rail);
 * - `sent_at`: UTC `Y-m-d H:i:s`;
 * - `channel`: always 'email' (core 0.75.0 — the same field
 *   {@see MessageRegistry::ACTION_DELIVERY} carries for the other channels);
 * - `send_group`: the tag's `X-GG-Message-Group` — one id for every channel
 *   of one send — or '' (core 0.75.0; always '' when untagged).
 *
 * ACTION_SENT_UNTAGGED: `( array $sent )`, the same shape (`user_id` 0,
 * `ref` ''). ACTION_FAILED: `( string $key, array $failed )` — `$key` is ''
 * when untagged; `$failed` is the same shape with `sent_at` (when it was
 * attempted) plus `error` (string, at most 255 characters).
 */
final class SentTracker {

	/** `provider` for a message another plugin's `pre_wp_mail` callback sent. */
	public const PROVIDER_OTHER = 'other';

	/** The longest `error` announced. */
	private const ERROR_MAX = 255;

	/**
	 * The one in-flight tagged message, or null.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $stash = null;

	private function __construct() {
	}

	/**
	 * Wire the five hooks. Called once, from the winning core copy's
	 * bootstrap.
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_mail', array( self::class, 'filter_mail' ), PHP_INT_MAX, 1 );
		add_filter( 'pre_wp_mail', array( self::class, 'on_pre_wp_mail' ), PHP_INT_MAX, 2 );
		add_action( Router::SENT_ACTION, array( self::class, 'on_provider_sent' ), PHP_INT_MIN, 3 );
		add_action( 'wp_mail_succeeded', array( self::class, 'on_succeeded' ), PHP_INT_MIN, 1 );
		add_action( 'wp_mail_failed', array( self::class, 'on_failed' ), PHP_INT_MIN, 1 );
	}

	/**
	 * `wp_mail` filter: reset the stash, strip every `X-GG-Message*` line,
	 * stash the message (tagged or not).
	 *
	 * @param mixed $atts `to`, `subject`, `message`, `headers`, `attachments`.
	 * @return mixed The same atts, tag lines removed.
	 */
	public static function filter_mail( $atts ) {
		self::$stash = null;

		if ( ! is_array( $atts ) ) {
			return $atts;
		}

		$split = self::split_headers( $atts['headers'] ?? '' );
		if ( $split['found'] ) {
			$atts['headers'] = $split['headers'];
		}

		$tag    = $split['tag'];
		$key    = (string) ( $tag['key'] ?? '' );
		$tagged = 1 === preg_match( MessageRegistry::KEY_PATTERN, $key );

		// 🔑 A malformed tag is still stripped; the email is announced as
		// untagged rather than not at all.
		self::$stash = array(
			'key'                 => $tagged ? $key : '',
			'test'                => (bool) ( $tag['test'] ?? false ),
			'to'                  => self::addresses( $atts['to'] ?? '' ),
			'cc'                  => $split['cc'],
			'user_id'             => $tagged ? (int) ( $tag['user_id'] ?? 0 ) : 0,
			'ref'                 => $tagged ? (string) ( $tag['ref'] ?? '' ) : '',
			'subject'             => is_scalar( $atts['subject'] ?? null ) ? (string) $atts['subject'] : '',
			'provider'            => '',
			'provider_message_id' => '',
			'stream'              => 'marketing' === strtolower( $split['purpose'] ) ? 'marketing' : 'transactional',
			'sent_at'             => gmdate( 'Y-m-d H:i:s' ),
			'send_group'          => $tagged ? (string) ( $tag['group'] ?? '' ) : '',
		);

		return $atts;
	}

	/**
	 * {@see Router::SENT_ACTION}: the provider accepted the message.
	 *
	 * @param mixed $provider_message_id The provider's id for it.
	 * @param mixed $message             The Router's provider message (carries `purpose`).
	 * @param mixed $provider_id         e.g. 'postmark'.
	 */
	public static function on_provider_sent( $provider_message_id = '', $message = array(), $provider_id = '' ): void {
		if ( null === self::$stash ) {
			return;
		}
		self::$stash['provider_message_id'] = is_scalar( $provider_message_id ) ? (string) $provider_message_id : '';
		self::$stash['provider']            = is_scalar( $provider_id ) ? (string) $provider_id : '';
		if ( is_array( $message ) && isset( $message['purpose'] ) ) {
			self::$stash['stream'] = 'marketing' === $message['purpose'] ? 'marketing' : 'transactional';
		}
	}

	/**
	 * `wp_mail_succeeded`: announce a non-test send.
	 *
	 * @param mixed $mail_data WordPress's mail data (unused; the stash has it).
	 */
	public static function on_succeeded( $mail_data = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress passes it; the stash carries what is announced.
		$stash       = self::$stash;
		self::$stash = null;

		if ( null === $stash ) {
			return;
		}

		self::announce_sent( $stash );
	}

	/**
	 * `wp_mail_failed`: announce a non-test failure, with its reason.
	 *
	 * @param mixed $error The WP_Error. On the Router's rail its data carries
	 *                     {@see Router::ERROR_PROVIDER_KEY}.
	 */
	public static function on_failed( $error = null ): void {
		$stash       = self::$stash;
		self::$stash = null;

		if ( null === $stash ) {
			return;
		}

		$reason = '';
		if ( is_object( $error ) && method_exists( $error, 'get_error_message' ) ) {
			$reason = (string) $error->get_error_message();
			$data   = method_exists( $error, 'get_error_data' ) ? $error->get_error_data() : null;
			if ( is_array( $data ) && is_scalar( $data[ Router::ERROR_PROVIDER_KEY ] ?? null ) ) {
				$stash['provider'] = (string) $data[ Router::ERROR_PROVIDER_KEY ];
			}
		}

		self::announce_failed( $stash, $reason );
	}

	/**
	 * `pre_wp_mail`, last: a message another plugin's callback answered for.
	 *
	 * Returns `$result` untouched — this only watches.
	 *
	 * @param mixed $result Null (WordPress will send) or the answer a callback gave.
	 * @param mixed $atts   The mail arguments (unused; the stash has them).
	 * @return mixed
	 */
	public static function on_pre_wp_mail( $result = null, $atts = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes it; the stash carries what is announced.
		if ( null === $result || null === self::$stash ) {
			return $result;
		}

		// Still stashed after an answer: whoever answered fired neither
		// wp_mail_succeeded nor wp_mail_failed. (The Router always does.)
		$stash             = self::$stash;
		self::$stash       = null;
		$stash['provider'] = self::PROVIDER_OTHER;

		if ( false === $result ) {
			self::announce_failed( $stash, __( 'Another mail plugin handled this email and reported that it failed.', 'gather-grove-core' ) );
		} else {
			self::announce_sent( $stash );
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $stash A cleared stash.
	 */
	private static function announce_sent( array $stash ): void {
		if ( $stash['test'] ) {
			return;
		}

		$sent = self::payload( $stash );

		if ( '' === $stash['key'] ) {
			do_action( MessageRegistry::ACTION_SENT_UNTAGGED, $sent );
			return;
		}

		do_action( MessageRegistry::ACTION_SENT, $stash['key'], $sent );
	}

	/**
	 * @param array<string, mixed> $stash A cleared stash.
	 */
	private static function announce_failed( array $stash, string $reason ): void {
		if ( $stash['test'] ) {
			return;
		}

		$reason = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $reason ) ) );
		if ( '' === $reason ) {
			$reason = __( 'The email could not be sent.', 'gather-grove-core' );
		}

		$failed          = self::payload( $stash );
		$failed['error'] = function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, self::ERROR_MAX ) : substr( $reason, 0, self::ERROR_MAX );

		do_action( MessageRegistry::ACTION_FAILED, $stash['key'], $failed );
	}

	/**
	 * The announced shape, in its documented key order.
	 *
	 * @param array<string, mixed> $stash
	 * @return array<string, mixed>
	 */
	private static function payload( array $stash ): array {
		return array(
			'to'                  => $stash['to'],
			'cc'                  => $stash['cc'],
			'user_id'             => $stash['user_id'],
			'ref'                 => $stash['ref'],
			'subject'             => $stash['subject'],
			'provider'            => $stash['provider'],
			'provider_message_id' => $stash['provider_message_id'],
			'stream'              => $stash['stream'],
			'sent_at'             => $stash['sent_at'],
			'channel'             => MessageRegistry::CHANNEL_EMAIL,
			'send_group'          => (string) ( $stash['send_group'] ?? '' ),
		);
	}

	/**
	 * A sender's reference, safe for a header and a VARCHAR(60) column:
	 * `[A-Za-z0-9:_.#/-]`, at most 60 characters.
	 *
	 * @param mixed $ref Raw reference.
	 */
	public static function clean_ref( $ref ): string {
		if ( ! is_string( $ref ) && ! is_int( $ref ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[^A-Za-z0-9:_.#\/-]/', '', (string) $ref ), 0, 60 );
	}

	/**
	 * Whether a header name is one of the tag's.
	 *
	 * @param string $name Header name.
	 */
	public static function is_tag_header( string $name ): bool {
		return 0 === strncasecmp( trim( $name ), MessageRegistry::HEADER_MESSAGE, strlen( MessageRegistry::HEADER_MESSAGE ) );
	}

	/**
	 * Tests only.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function stash(): ?array {
		return self::$stash;
	}

	/**
	 * Tests only.
	 */
	public static function reset(): void {
		self::$stash = null;
	}

	/**
	 * Remove the tag lines from `wp_mail()` headers, keeping the headers'
	 * form (a string stays a string; an array keeps its other entries and
	 * keys), and read the tag, Cc and purpose on the way.
	 *
	 * @param mixed $headers String or array of header lines.
	 * @return array{found:bool, headers:mixed, tag:array<string, mixed>, cc:list<string>, purpose:string}
	 */
	private static function split_headers( $headers ): array {
		$out = array(
			'found'   => false,
			'headers' => $headers,
			'tag'     => array(),
			'cc'      => array(),
			'purpose' => '',
		);

		if ( is_array( $headers ) ) {
			foreach ( $headers as $index => $entry ) {
				if ( ! is_string( $entry ) ) {
					continue;
				}
				$kept = self::scan_lines( explode( "\n", str_replace( "\r\n", "\n", $entry ) ), $out );
				if ( null !== $kept ) {
					if ( '' === $kept ) {
						unset( $headers[ $index ] );
					} else {
						$headers[ $index ] = $kept;
					}
				}
			}
		} elseif ( is_string( $headers ) ) {
			$kept = self::scan_lines( explode( "\n", str_replace( "\r\n", "\n", $headers ) ), $out );
			if ( null !== $kept ) {
				$headers = $kept;
			}
		}

		$out['headers'] = $headers;
		$out['cc']      = array_values( array_unique( $out['cc'] ) );
		return $out;
	}

	/**
	 * Read one group of lines into `$out`; answer the lines to keep (joined
	 * with "\n") when any tag line was removed, null when nothing changed.
	 *
	 * @param list<string>         $lines Header lines.
	 * @param array<string, mixed> $out   Accumulator (found, tag, cc, purpose).
	 */
	private static function scan_lines( array $lines, array &$out ): ?string {
		$kept    = array();
		$removed = false;

		foreach ( $lines as $line ) {
			$pos = strpos( $line, ':' );
			if ( false === $pos ) {
				$kept[] = $line;
				continue;
			}
			$name  = trim( substr( $line, 0, $pos ) );
			$value = trim( substr( $line, $pos + 1 ) );
			$lower = strtolower( $name );

			if ( self::is_tag_header( $name ) ) {
				$removed      = true;
				$out['found'] = true;
				self::read_tag( $lower, $value, $out['tag'] );
				continue;
			}

			if ( 'cc' === $lower ) {
				$out['cc'] = array_merge( $out['cc'], self::addresses( $value ) );
			} elseif ( strtolower( Router::PURPOSE_HEADER ) === $lower ) {
				$out['purpose'] = $value;
			}
			$kept[] = $line;
		}

		if ( ! $removed ) {
			return null;
		}
		return implode( "\n", array_filter( $kept, static fn( string $l ): bool => '' !== trim( $l ) ) );
	}

	/**
	 * One tag line into the tag. The first `X-GG-Message` wins.
	 *
	 * @param string               $lower Lowercased header name.
	 * @param string               $value Header value.
	 * @param array<string, mixed> $tag   Accumulator.
	 */
	private static function read_tag( string $lower, string $value, array &$tag ): void {
		switch ( $lower ) {
			case strtolower( MessageRegistry::HEADER_MESSAGE ):
				if ( ! isset( $tag['key'] ) ) {
					$tag['key'] = strtolower( $value );
				}
				break;
			case strtolower( MessageRegistry::HEADER_USER ):
				$tag['user_id'] = ctype_digit( $value ) ? (int) $value : 0;
				break;
			case strtolower( MessageRegistry::HEADER_REF ):
				$tag['ref'] = self::clean_ref( $value );
				break;
			case strtolower( MessageRegistry::HEADER_TEST ):
				$tag['test'] = in_array( strtolower( $value ), array( '1', 'true', 'yes' ), true );
				break;
			case strtolower( MessageRegistry::HEADER_GROUP ):
				$tag['group'] = MessageRegistry::clean_group( $value );
				break;
		}
	}

	/**
	 * Bare, lowercased addresses from a `to`/Cc value (a comma list or an
	 * array; `Name <addr>` reduced to `addr`).
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private static function addresses( $value ): array {
		$items = is_array( $value ) ? $value : explode( ',', is_scalar( $value ) ? (string) $value : '' );
		$out   = array();
		foreach ( $items as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = trim( (string) $item );
			if ( preg_match( '/<([^>]+)>/', $item, $m ) ) {
				$item = trim( $m[1] );
			}
			$item = strtolower( $item );
			if ( '' !== $item && false !== strpos( $item, '@' ) ) {
				$out[] = $item;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
