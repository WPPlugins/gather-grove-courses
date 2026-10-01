<?php
/**
 * Who is sending this site's mail today.
 *
 * @package GatherGrove\Core\Mail
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Finds an SMTP plugin, or anything else, that already handles `wp_mail()`.
 *
 * ## Why core asks (ADR 0017 Decision 3)
 *
 * When another mailer is active, core does not take over by default. The card
 * names it plainly ("Mail is currently sent by FluentSMTP") and offers to
 * switch. That needs a name, and it needs to know whether switching can work
 * while the other plugin stays active.
 *
 * ## 🚨 Two ways another mailer can hold the site's mail
 *
 * 1. **It replaces `wp_mail()` itself.** `wp_mail()` is a pluggable function,
 *    and several SMTP plugins define their own copy. Then WordPress's
 *    `pre_wp_mail` filter, which the router uses, never runs at all: routing
 *    cannot take over until that plugin is deactivated. `blocks_routing()`
 *    says so, so the card can say so instead of claiming a switch that does
 *    nothing.
 * 2. **It hooks in along the way** (`pre_wp_mail`, or reconfiguring PHPMailer).
 *    Core's router runs on `pre_wp_mail` and short-circuits PHPMailer, so a
 *    `phpmailer_init` mailer is bypassed once routing is on, and is reported
 *    so the studio knows to deactivate it.
 *
 * ⚠ Known plugins are named by their own constants and classes. Anything else
 * is reported generically rather than guessed at.
 *
 * @since 0.64.0
 */
final class MailerDetector {

	/**
	 * Known SMTP plugins: id => [ name, constants, classes, functions ].
	 *
	 * @var array<string, array{0: string, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>}>
	 */
	private const KNOWN = array(
		'fluent-smtp'  => array( 'FluentSMTP', array( 'FLUENTMAIL', 'FLUENTMAIL_PLUGIN_VERSION' ), array(), array() ),
		'wp-mail-smtp' => array( 'WP Mail SMTP', array( 'WPMS_PLUGIN_VER' ), array( 'WPMailSMTP\\Core' ), array( 'wp_mail_smtp' ) ),
		'post-smtp'    => array( 'Post SMTP', array( 'POST_SMTP_VER' ), array( 'PostmanWpMail' ), array() ),
		'easy-wp-smtp' => array( 'Easy WP SMTP', array( 'EasyWPSMTP_PLUGIN_VERSION' ), array( 'EasyWPSMTP' ), array() ),
	);

	/**
	 * @var array{constants: array<int, string>, classes: array<int, string>, functions: array<int, string>, wp_mail_file: string, pre_wp_mail: int}
	 */
	private array $env;

	/**
	 * Whether to ask PHP (true) or the test seam (false).
	 *
	 * @var bool
	 */
	private bool $live;

	/**
	 * @param array<string, mixed>|null $env Test seam. Keys: `constants`,
	 *                                       `classes`, `functions` (names that
	 *                                       exist), `wp_mail_file` (where
	 *                                       `wp_mail()` is defined), `pre_wp_mail`
	 *                                       (callbacks on that filter besides
	 *                                       core's router).
	 */
	public function __construct( ?array $env = null ) {
		$this->env = array(
			'constants'    => (array) ( $env['constants'] ?? array() ),
			'classes'      => (array) ( $env['classes'] ?? array() ),
			'functions'    => (array) ( $env['functions'] ?? array() ),
			'wp_mail_file' => null === $env ? self::wp_mail_file() : (string) ( $env['wp_mail_file'] ?? '' ),
			'pre_wp_mail'  => null === $env ? self::other_pre_wp_mail_callbacks() : (int) ( $env['pre_wp_mail'] ?? 0 ),
		);

		$this->live = null === $env;
	}

	/**
	 * Every other mailer found.
	 *
	 * @return array<int, array{id: string, name: string}>
	 */
	public function detect(): array {
		$found = array();

		foreach ( self::KNOWN as $id => [ $name, $constants, $classes, $functions ] ) {
			if ( $this->any( $constants, 'constants' ) || $this->any( $classes, 'classes' ) || $this->any( $functions, 'functions' ) ) {
				$found[] = array(
					'id'   => $id,
					'name' => $name,
				);
			}
		}

		if ( array() === $found && ( $this->wp_mail_is_replaced() || $this->env['pre_wp_mail'] > 0 ) ) {
			$found[] = array(
				'id'   => 'other',
				'name' => __( 'another plugin', 'gather-grove-core' ),
			);
		}

		return $found;
	}

	/**
	 * Whether turning routing on would do nothing until another plugin is
	 * deactivated.
	 */
	public function blocks_routing(): bool {
		return $this->wp_mail_is_replaced();
	}

	/**
	 * Whether `wp_mail()` is defined somewhere other than WordPress itself.
	 */
	public function wp_mail_is_replaced(): bool {
		$file = str_replace( '\\', '/', $this->env['wp_mail_file'] );

		return '' !== $file && ! str_ends_with( $file, 'wp-includes/pluggable.php' );
	}

	/**
	 * @param array<int, string> $names
	 */
	private function any( array $names, string $kind ): bool {
		foreach ( $names as $name ) {
			if ( $this->live ) {
				$exists = match ( $kind ) {
					'constants' => defined( $name ),
					'classes'   => class_exists( $name, false ),
					default     => function_exists( $name ),
				};
			} else {
				$exists = in_array( $name, $this->env[ $kind ], true );
			}

			if ( $exists ) {
				return true;
			}
		}

		return false;
	}

	private static function wp_mail_file(): string {
		if ( ! function_exists( 'wp_mail' ) ) {
			return '';
		}

		try {
			return (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName();
		} catch ( \ReflectionException $e ) {
			return '';
		}
	}

	/**
	 * Callbacks on `pre_wp_mail` other than core's own router.
	 */
	private static function other_pre_wp_mail_callbacks(): int {
		global $wp_filter;

		$hook = $wp_filter['pre_wp_mail'] ?? null;

		if ( ! is_object( $hook ) || ! isset( $hook->callbacks ) || ! is_array( $hook->callbacks ) ) {
			return 0;
		}

		$count = 0;

		foreach ( $hook->callbacks as $at_priority ) {
			foreach ( (array) $at_priority as $entry ) {
				$function = $entry['function'] ?? null;

				if ( is_array( $function ) && Router::class === ( is_object( $function[0] ?? null ) ? get_class( $function[0] ) : ( $function[0] ?? '' ) ) ) {
					continue;
				}

				++$count;
			}
		}

		return $count;
	}
}
