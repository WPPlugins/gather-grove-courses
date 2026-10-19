<?php
/**
 * Sends the site's `wp_mail()` through the email delivery connection.
 *
 * @package GatherGrove\Core\Mail
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail;

use GatherGrove\Core\Consent\Consent;
use GatherGrove\Core\Mail\Provider\Provider;
use GatherGrove\Core\Messages\SentTracker;
use GatherGrove\Core\Support\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * ADR 0017 Decision 3: every `wp_mail()` on the site, through the studio's
 * own provider, once they have switched it on.
 *
 * ## How it takes over
 *
 * `pre_wp_mail` (WordPress 5.7+) runs inside `wp_mail()` after the `wp_mail`
 * filter and before PHPMailer. Returning a bool there short-circuits
 * PHPMailer entirely, so no SMTP is involved and no call site changes.
 *
 * ## 🚨 Dormant unless all of these hold
 *
 * - the connection is `verified` (a live test send got through),
 * - the studio switched routing on (`Connection::routes_all_mail()`),
 * - core offers the provider it names, and
 * - the stored key decrypts.
 *
 * Otherwise it returns `null`, and WordPress sends exactly as it did before.
 * **A configuration problem falls back to the old path; it never swallows
 * mail.** A key that no longer decrypts (an `AUTH_KEY` rotation) is logged
 * and the message goes out the way it always did.
 *
 * ## 🚨 A provider refusal is loud, not retried elsewhere
 *
 * When Postmark refuses a message, `wp_mail_failed` fires with Postmark's own
 * words, the error is logged, and it is kept on the connection for the card.
 * It is **not** re-sent through the server's own mail: that would send a
 * booking receipt from an unauthenticated server exactly when something is
 * wrong, and hide the problem (spec §5.2, "mail never silently vanishes").
 *
 * ## What the sender filters still decide
 *
 * - A `From:` header on the call wins, as in WordPress — **as long as it is
 *   on the verified domain** (0.87.0). One that isn't is sent as the
 *   connection's address, with the original in Reply-To ({@see align_from()}).
 * - Otherwise `wp_mail_from` / `wp_mail_from_name` run with **WordPress's own
 *   defaults** (`wordpress@host`, `WordPress`), because that is what plugins'
 *   filters look for. Booking's replaces only that default with the studio's
 *   configured sender. If nothing changes them, the connection's From is used.
 * - `wp_mail_content_type` runs when there is no Content-Type header.
 *
 * ## Purpose → stream
 *
 * Transactional unless the caller says otherwise, with an `X-GG-Purpose:
 * marketing` header (stripped before sending) or the
 * `gather_grove/mail/purpose` filter. Marketing goes to the provider's
 * broadcast stream; everything else to the transactional one.
 *
 * @since 0.64.0
 */
final class Router {

	/** The header a sender sets to mark marketing mail. Never forwarded. */
	public const PURPOSE_HEADER = 'X-GG-Purpose';

	/** Filter: `( string $purpose, array $atts )`. */
	public const PURPOSE_FILTER = 'gather_grove/mail/purpose';

	/**
	 * Action after an accepted send: `( string $provider_message_id, array $message, string $provider_id )`.
	 * Fires BEFORE `wp_mail_succeeded` (since 0.69.0).
	 */
	public const SENT_ACTION = 'gather_grove/mail/sent';

	/**
	 * Key in a refusal's `wp_mail_failed` error data naming the provider
	 * (`'postmark'`), so `Messages\SentTracker` can say whose refusal it was.
	 * The rest of the data is `wp_mail()`'s arguments, as before. Since 0.70.0.
	 */
	public const ERROR_PROVIDER_KEY = 'gg_mail_provider';

	/** How often a successful send refreshes `last_sent_at`, in seconds. */
	private const HEALTH_INTERVAL = 300;

	private Connection $connection;

	private ProviderRegistry $registry;

	public function __construct( ?Connection $connection = null, ?ProviderRegistry $registry = null ) {
		$this->connection = $connection ?? new Connection();
		$this->registry   = $registry ?? new ProviderRegistry();
	}

	public static function register_hooks(): void {
		add_filter( 'pre_wp_mail', array( new self(), 'maybe_send' ), 10, 2 );
	}

	/**
	 * `pre_wp_mail` callback.
	 *
	 * @param null|bool            $result Another callback's answer, if any.
	 * @param array<string, mixed> $atts   `to`, `subject`, `message`, `headers`, `attachments`.
	 * @return null|bool Null to let WordPress send; a bool once sent here.
	 */
	public function maybe_send( $result, $atts ) {
		// Someone earlier already answered. Theirs stands.
		if ( null !== $result ) {
			return $result;
		}

		if ( ! is_array( $atts ) || ! $this->connection->is_verified() || ! $this->connection->routes_all_mail() ) {
			return null;
		}

		$provider = $this->registry->for_connection( $this->connection );
		$key      = null === $provider ? null : $this->connection->key();

		if ( null === $provider || null === $key ) {
			Logger::warning(
				'Mail routing is on but the connection cannot send; WordPress sent this message itself.',
				array( 'provider' => $this->connection->provider_id() )
			);

			return null;
		}

		return $this->send( $provider, $key, $atts );
	}

	/**
	 * @param array<string, mixed> $atts
	 */
	private function send( Provider $provider, string $key, array $atts ): bool {
		$message = $this->build_message( $atts );

		if ( $message instanceof WP_Error ) {
			return $this->fail( $message->get_error_message(), $atts, $provider->id() );
		}

		if ( $provider->send( $key, $message ) ) {
			$this->note_success();

			// 🚨 SENT_ACTION first (0.69.0): Messages\SentTracker adds the
			// provider's message id to the tagged message on SENT_ACTION and
			// announces it on `wp_mail_succeeded`. The other order announced
			// every routed send without its provider id, so no delivery
			// event could ever be joined to it.
			do_action( self::SENT_ACTION, $provider->last_message_id(), $message, $provider->id() );
			do_action( 'wp_mail_succeeded', $atts );

			return true;
		}

		return $this->fail( $provider->last_send_error(), $atts, $provider->id() );
	}

	/**
	 * `wp_mail()`'s arguments as a provider message.
	 *
	 * @param array<string, mixed> $atts
	 * @return array<string, mixed>|WP_Error
	 */
	public function build_message( array $atts ) {
		$parsed = self::parse_headers( $atts['headers'] ?? array() );

		$content_type = '' !== $parsed['content_type']
			? $parsed['content_type']
			: (string) apply_filters( 'wp_mail_content_type', 'text/plain' );

		$purpose = strtolower( $parsed['purpose'] ) === Consent::PURPOSE_MARKETING
			? Consent::PURPOSE_MARKETING
			: Consent::PURPOSE_TRANSACTIONAL;
		$purpose = (string) apply_filters( self::PURPOSE_FILTER, $purpose, $atts );

		$attachments = self::attachments( $atts['attachments'] ?? array() );

		if ( $attachments instanceof WP_Error ) {
			return $attachments;
		}

		[ $from, $reply_to ] = $this->align_from( '' !== $parsed['from'] ? $parsed['from'] : $this->from(), $parsed['reply_to'] );

		return array(
			'from'         => $from,
			'to'           => implode( ', ', self::address_list( $atts['to'] ?? '' ) ),
			'cc'           => implode( ', ', $parsed['cc'] ),
			'bcc'          => implode( ', ', $parsed['bcc'] ),
			'reply_to'     => implode( ', ', $reply_to ),
			'subject'      => (string) ( $atts['subject'] ?? '' ),
			'body'         => (string) ( $atts['message'] ?? '' ),
			'content_type' => strtolower( $content_type ),
			'purpose'      => Consent::PURPOSE_MARKETING === $purpose ? Consent::PURPOSE_MARKETING : Consent::PURPOSE_TRANSACTIONAL,
			'headers'      => $parsed['other'],
			'attachments'  => $attachments,
		);
	}

	/**
	 * One sender for the whole site (0.87.0, audit CS-5).
	 *
	 * 🚨 A provider refuses a From address that isn't on the verified domain.
	 * Booking's own sender setting (`owner@gmail.com`, set years before the
	 * studio connected Postmark) put that address on every receipt and
	 * invite, and every one was refused. So an off-domain From is sent as the
	 * connection's address instead, **keeping the display name** and putting
	 * the original address in Reply-To (unless the call set one), so replies
	 * still reach the mailbox the plugin meant. The replaced address is kept on
	 * the connection (`sender_replaced`) for the Email delivery card.
	 *
	 * Nothing changes when there is no domain to check against, or the From is
	 * already on it.
	 *
	 * @param string             $from     `"Name" <email>` or a bare address.
	 * @param array<int, string> $reply_to Reply-To addresses from the call.
	 * @return array{0: string, 1: array<int, string>}
	 */
	public function align_from( string $from, array $reply_to ): array {
		$email = self::address_of( $from );

		if ( '' === $this->connection->domain() || '' === $email || $this->connection->is_on_domain( $email ) ) {
			return array( $from, $reply_to );
		}

		$name = self::name_of( $from );
		$this->note_replaced( $email );

		return array(
			self::format_address( '' !== $name ? $name : $this->connection->from_name(), $this->connection->from_email() ),
			array() !== $reply_to ? $reply_to : array( $email ),
		);
	}

	/**
	 * The address part of `"Name" <email>` (or a bare address), lower-cased.
	 */
	public static function address_of( string $from ): string {
		$from = trim( $from );

		if ( preg_match( '/<([^>]+)>\s*$/', $from, $m ) ) {
			$from = $m[1];
		}

		return strtolower( trim( $from ) );
	}

	/**
	 * The display name of `"Name" <email>`, or ''.
	 */
	private static function name_of( string $from ): string {
		if ( ! preg_match( '/^(.*)<[^>]+>\s*$/', trim( $from ), $m ) ) {
			return '';
		}

		return trim( str_replace( array( '"', '\\' ), '', $m[1] ) );
	}

	/**
	 * Remember the address that was replaced, at most once a day per address.
	 */
	private function note_replaced( string $email ): void {
		$noted = $this->connection->all()['sender_replaced'] ?? null;

		if ( is_array( $noted ) && ( $noted['email'] ?? '' ) === $email && strtotime( (string) ( $noted['at'] ?? '' ) . ' UTC' ) > time() - DAY_IN_SECONDS ) {
			return;
		}

		$this->connection->update(
			array(
				'sender_replaced' => array(
					'email' => $email,
					'at'    => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
	}

	/**
	 * The From address when the call did not set one.
	 */
	private function from(): string {
		$host = strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );

		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		$wp_email = 'wordpress@' . $host;
		$email    = (string) apply_filters( 'wp_mail_from', $wp_email );
		$name     = (string) apply_filters( 'wp_mail_from_name', 'WordPress' );

		// Unchanged by every filter means nobody chose: the connection's
		// sender is the studio's choice, and on the verified domain.
		if ( strtolower( $email ) === $wp_email ) {
			$email = $this->connection->from_email();
		}

		if ( 'WordPress' === $name ) {
			$name = $this->connection->from_name();
		}

		return self::format_address( $name, $email );
	}

	/**
	 * `"Name" <email>`, safe to put in a header.
	 *
	 * 🚨 Same rules as `Connection::from_header()`: cut at the first control
	 * character (a newline is header injection) and drop quotes and
	 * backslashes, which would break the address out of the display name.
	 */
	public static function format_address( string $name, string $email ): string {
		$email = trim( (string) preg_replace( '/[\r\n\t].*$/s', '', $email ) );
		$name  = (string) preg_replace( '/[\r\n\t].*$/s', '', $name );
		$name  = trim( str_replace( array( '"', '\\' ), '', $name ) );

		return '' === $name ? $email : sprintf( '"%s" <%s>', $name, $email );
	}

	/**
	 * Splits `wp_mail()` headers the way WordPress does, into what the
	 * provider takes as fields and what it takes as extra headers.
	 *
	 * @param string|array<int|string, string> $headers
	 * @return array{from: string, content_type: string, purpose: string, cc: array<int, string>, bcc: array<int, string>, reply_to: array<int, string>, other: array<int, string>}
	 */
	public static function parse_headers( $headers ): array {
		$out = array(
			'from'         => '',
			'content_type' => '',
			'purpose'      => '',
			'cc'           => array(),
			'bcc'          => array(),
			'reply_to'     => array(),
			'other'        => array(),
		);

		$lines = is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );

		foreach ( $lines as $line ) {
			$line = trim( (string) $line );

			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}

			[ $name, $value ] = array_map( 'trim', explode( ':', $line, 2 ) );

			if ( '' === $value ) {
				continue;
			}

			// Belt and braces (0.69.0): Messages\SentTracker strips the
			// message tag on the `wp_mail` filter before this runs; a call
			// that reached the router some other way still never forwards
			// one to the provider.
			if ( SentTracker::is_tag_header( $name ) ) {
				continue;
			}

			switch ( strtolower( $name ) ) {
				case 'from':
					$out['from'] = self::sanitize_from_header( $value );
					break;

				case 'content-type':
					$out['content_type'] = trim( explode( ';', $value )[0] );
					break;

				case 'cc':
				case 'bcc':
				case 'reply-to':
					$bucket         = 'reply-to' === strtolower( $name ) ? 'reply_to' : strtolower( $name );
					$out[ $bucket ] = array_merge( $out[ $bucket ], self::address_list( $value ) );
					break;

				case strtolower( self::PURPOSE_HEADER ):
					$out['purpose'] = $value;
					break;

				default:
					$out['other'][] = $name . ': ' . $value;
			}
		}

		return $out;
	}

	/**
	 * A From header as given, cut at any line break.
	 */
	private static function sanitize_from_header( string $value ): string {
		return trim( (string) preg_replace( '/[\r\n\t].*$/s', '', $value ) );
	}

	/**
	 * @param string|array<int, string> $value A comma-separated list or an array.
	 * @return array<int, string>
	 */
	private static function address_list( $value ): array {
		$items = is_array( $value ) ? $value : explode( ',', (string) $value );

		return array_values(
			array_filter(
				array_map( static fn( $v ): string => trim( (string) $v ), $items ),
				static fn( string $v ): bool => '' !== $v
			)
		);
	}

	/**
	 * Attachments in the provider's shape: name, base64 content, type.
	 *
	 * ⚠ An attachment that cannot be read fails the send rather than going out
	 * without it. A receipt missing its PDF looks sent and is not.
	 *
	 * @param string|array<int|string, string> $attachments Paths; string keys name the file (WordPress 6.2+).
	 * @return array<int, array{Name: string, Content: string, ContentType: string}>|WP_Error
	 */
	private static function attachments( $attachments ) {
		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}

		$out = array();

		foreach ( $attachments as $name => $path ) {
			$path = trim( (string) $path );

			if ( '' === $path ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local attachment path handed to wp_mail().
			$content = is_readable( $path ) ? file_get_contents( $path ) : false;

			if ( false === $content ) {
				return new WP_Error(
					'gg_mail_attachment_unreadable',
					sprintf(
						/* translators: %s: a file name. */
						__( 'The attachment %s could not be read, so the email was not sent.', 'gather-grove-core' ),
						basename( $path )
					)
				);
			}

			$filename = is_string( $name ) && '' !== $name ? $name : basename( $path );
			$type     = function_exists( 'wp_check_filetype' ) ? (string) ( wp_check_filetype( $filename )['type'] ?? '' ) : '';

			$out[] = array(
				'Name'        => $filename,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the provider API takes attachments as base64.
				'Content'     => base64_encode( $content ),
				'ContentType' => '' !== $type ? $type : 'application/octet-stream',
			);
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $atts
	 */
	private function fail( string $reason, array $atts, string $provider_id = '' ): bool {
		$reason = '' !== $reason ? $reason : __( 'The email provider did not accept the message.', 'gather-grove-core' );

		$this->connection->update(
			array(
				'last_error'    => $reason,
				'last_error_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		Logger::error( 'An email was refused by the provider.', array( 'reason' => $reason ) );

		if ( '' !== $provider_id ) {
			$atts[ self::ERROR_PROVIDER_KEY ] = $provider_id;
		}

		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $reason, $atts ) );

		return false;
	}

	/**
	 * Keeps the card's "last successful send" current without writing an
	 * option on every email: at most every few minutes, or at once when it
	 * clears an error.
	 */
	private function note_success(): void {
		$all = $this->connection->all();
		$raw = (string) ( $all['last_sent_at'] ?? '' );
		// ⚠ An empty value is "never", not a time: `strtotime( ' UTC' )` is
		// NOW, which read a site's first send as already recorded.
		$last = '' === $raw ? false : strtotime( $raw . ' UTC' );

		if ( '' === (string) $all['last_error'] && false !== $last && ( time() - $last ) < self::HEALTH_INTERVAL ) {
			return;
		}

		$this->connection->update(
			array(
				'last_sent_at' => gmdate( 'Y-m-d H:i:s' ),
				'last_error'   => '',
			)
		);
	}
}
