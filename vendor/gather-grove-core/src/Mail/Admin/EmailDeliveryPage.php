<?php
/**
 * Gather Grove → Settings → Email delivery.
 *
 * @package GatherGrove\Core\Mail\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail\Admin;

use GatherGrove\Core\Admin\Shell\Contract;
use GatherGrove\Core\Admin\Shell\Menu;
use GatherGrove\Core\Core;
use GatherGrove\Core\Mail\Connection;
use GatherGrove\Core\Mail\Health;
use GatherGrove\Core\Mail\MailerDetector;
use GatherGrove\Core\Mail\Onboarding;
use GatherGrove\Core\Mail\ProviderRegistry;
use GatherGrove\Core\Email\MarketingFooter;
use GatherGrove\Core\Mail\Webhooks\PostmarkWebhooks;

defined( 'ABSPATH' ) || exit;

/**
 * The one screen where a studio connects its email provider (ADR 0017 step 5).
 *
 * A core-owned `settings` module (ADR 0016 §7), so it is a tab on the Gather
 * Grove Settings page, or on Settings → Gather Grove on a single-plugin site.
 *
 * ## The flow, top to bottom
 *
 * 1. Connect — paste the Postmark key (checked before it is stored).
 * 2. Domain — register it, see each DNS record with a Live? column, check.
 * 3. Sender — the From name and address.
 * 4. Test — send one to an address off the domain; that finishes setup.
 * 5. Delivery reports — webhook health per stream, with Repair.
 * 6. Site email — who sends the site's mail today, and the switch that
 *    sends all of it through the provider.
 *
 * 🔑 Each action posts to its own `admin-post.php` handler and comes back
 * with the step's own sentence (see `Onboarding`), kept for one page load.
 * The shell's generic "Settings saved." would say nothing useful here.
 *
 * ⚠ **`manage_options` by default, not studio managers.** Brand is safe to
 * hand to a manager; this screen holds a key that can send mail as the studio
 * and a switch that moves every email the site sends. Filterable through
 * `gather_grove/mail/capabilities`.
 *
 * @since 0.64.2
 */
final class EmailDeliveryPage {

	public const MODULE_ID = 'email-delivery';

	public const CAPABILITY = 'gather_grove_manage_email_delivery';

	public const FILTER_CAPABILITIES = 'gather_grove/mail/capabilities';

	public const ACTION = 'gather_grove_mail';

	private const NONCE = 'gather_grove_mail_';

	private const NOTICE = 'gather_grove_mail_notice_';

	private const ORDER = 20;

	private const STYLE_HANDLE = 'gg-email-delivery';

	/** The admin-post actions this screen handles. */
	private const ACTIONS = array( 'connect', 'replace', 'disconnect', 'domain', 'check', 'from', 'test', 'repair', 'routing', 'marketing' );

	private static bool $hooked = false;

	private function __construct() {}

	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;

		add_action( 'plugins_loaded', array( self::class, 'register_module' ), Contract::PRIORITY_SIBLINGS_REGISTER );
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 3 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 10, 0 );
	}

	public static function register_module(): void {
		do_action( Contract::HOOK_REGISTER_MODULE, self::module() );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function module(): array {
		return array(
			'id'           => self::MODULE_ID,
			'label'        => static fn(): string => __( 'Email delivery', 'gather-grove-core' ),
			'version'      => Core::VERSION,
			'capability'   => self::CAPABILITY,
			'placement'    => Contract::PLACEMENT_SETTINGS,
			'order'        => self::ORDER,
			'settings_tab' => array( self::class, 'render_tab' ),
			'attention'    => static fn(): int => ( new Health() )->count(),
			'description'  => static fn(): string => __( 'Send your site\'s email through your own email provider, with delivery and bounce reports.', 'gather-grove-core' ),
		);
	}

	/**
	 * @return string[]
	 */
	public static function capabilities(): array {
		/**
		 * Capabilities that may manage the site's email delivery. Any one suffices.
		 *
		 * @param string[] $caps Default: manage_options.
		 */
		return array_values( array_filter( (array) apply_filters( self::FILTER_CAPABILITIES, array( 'manage_options' ) ), 'is_string' ) );
	}

	/**
	 * @param string[] $caps    Primitive caps WordPress would check.
	 * @param string   $cap     The capability being checked.
	 * @param int      $user_id The user.
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id ): array {
		if ( self::CAPABILITY !== $cap ) {
			return (array) $caps;
		}

		foreach ( self::capabilities() as $primitive ) {
			if ( '' !== $primitive && user_can( (int) $user_id, $primitive ) ) {
				return array( $primitive );
			}
		}

		return array( 'do_not_allow' );
	}

	public static function url(): string {
		return add_query_arg(
			array(
				'page' => Menu::SLUG_SETTINGS,
				'tab'  => self::MODULE_ID,
			),
			admin_url( 'admin.php' )
		);
	}

	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab check.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( Menu::SLUG_SETTINGS !== $page || self::MODULE_ID !== $tab ) {
			return;
		}

		wp_enqueue_style( self::STYLE_HANDLE, Core::asset_url( 'assets/admin/css/gg-email-delivery.css' ), array(), Core::VERSION );
	}

	/* ───────────────────────────── Actions ──────────────────────────── */

	/**
	 * One handler for every step: nonce per step, capability, then back to
	 * the tab with that step's sentence.
	 */
	public static function handle(): void {
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

		if ( ! in_array( $do, self::ACTIONS, true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'gather-grove-core' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE . $do );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change the site\'s email delivery.', 'gather-grove-core' ), '', array( 'response' => 403 ) );
		}

		$result = self::run( $do, $_POST );

		set_transient( self::NOTICE . get_current_user_id(), $result, MINUTE_IN_SECONDS );

		wp_safe_redirect( self::url() . '#gg-mail-' . $do );
		exit;
	}

	/**
	 * Runs one step. Public for tests; the handler above guards it.
	 *
	 * @param array<string, mixed> $post The request body (slashed, as WordPress gives it).
	 * @return array{ok:bool, message:string}
	 */
	public static function run( string $step, array $post, ?Onboarding $onboarding = null ): array {
		$onboarding = $onboarding ?? new Onboarding();
		$field      = static fn( string $key ): string => isset( $post[ $key ] ) ? trim( sanitize_text_field( wp_unslash( (string) $post[ $key ] ) ) ) : '';

		switch ( $step ) {
			case 'connect':
				// ⚠ Not sanitize_text_field's job to judge a key, but it must not
				// strip the colon between the two Postmark tokens; it does not.
				$result = $onboarding->save_key( $field( 'provider' ), $field( 'api_key' ) );
				break;

			case 'replace':
				// #193: a new key for the connected provider, without
				// disconnecting. save_key() keeps everything setup proved when
				// the key reaches the same account; Disconnect + reconnect
				// throws all of that away and switches site email off.
				$result = $onboarding->save_key( ( new Connection() )->provider_id(), $field( 'api_key' ) );
				break;

			case 'disconnect':
				$onboarding->disconnect();
				$result = array(
					'ok'      => true,
					'message' => __( 'Disconnected. Your site sends email the way it did before.', 'gather-grove-core' ),
				);
				break;

			case 'domain':
				$result = $onboarding->register_domain( $field( 'domain' ) );
				break;

			case 'check':
				$result = $onboarding->check_domain();
				break;

			case 'from':
				$result = $onboarding->set_from( sanitize_email( $field( 'from_email' ) ), $field( 'from_name' ) );
				break;

			case 'test':
				$result = $onboarding->send_test( $field( 'to' ) );
				break;

			case 'repair':
				$states = $onboarding->repair_webhooks();
				$failed = array_filter( $states, static fn( array $s ): bool => PostmarkWebhooks::STATE_FAILED === $s['state'] );
				$result = array(
					'ok'      => array() !== $states && array() === $failed,
					'message' => array() === $states
						? __( 'Connect a provider first.', 'gather-grove-core' )
						: ( array() === $failed
							? __( 'Delivery reports are set up on every stream.', 'gather-grove-core' )
							: implode( ' ', array_column( $failed, 'message' ) ) ),
				);
				break;

			case 'marketing':
				// The legally required details every marketing email carries
				// (0.87.0, audit CS-6). Multi-line, so not $field().
				$address = isset( $post['postal_address'] ) ? sanitize_textarea_field( wp_unslash( (string) $post['postal_address'] ) ) : '';
				$note    = isset( $post['receiving_note'] ) ? sanitize_textarea_field( wp_unslash( (string) $post['receiving_note'] ) ) : null;
				$saved   = MarketingFooter::save( $address, $field( 'sender_name' ), $note );
				$result  = array(
					'ok'      => $saved,
					'message' => ! $saved
						? __( 'The address could not be saved. Please try again, or contact support if it keeps happening.', 'gather-grove-core' )
						: ( '' === trim( $address )
							? __( 'Saved. Without a postal address, marketing email (newsletters, offers, “News & offers” automations) won’t be sent.', 'gather-grove-core' )
							: __( 'Saved. Every marketing email now carries this address.', 'gather-grove-core' ) ),
				);
				break;

			default: // routing
				$result = $onboarding->set_routing( '1' === $field( 'routing' ) );
		}

		return array(
			'ok'      => (bool) $result['ok'],
			'message' => (string) $result['message'],
		);
	}

	/* ───────────────────────────── Render ───────────────────────────── */

	/**
	 * Render tab.
	 */
	public static function render_tab(): void {
		$connection = new Connection();
		$registry   = new ProviderRegistry();
		$onboarding = new Onboarding( $connection, $registry );

		// #193: a connection verified before this existed still holds the
		// setup-only Account token. Drop it once, here, where the studio
		// will see the sentence saying so below.
		$onboarding->shed_legacy_setup_credentials();

		$provider = $registry->for_connection( $connection );
		$state    = $connection->state();
		$all      = $connection->all();

		echo '<div class="gg-mail">';

		self::render_notice();
		self::render_status( $connection );

		if ( ! $connection->can_store_keys() ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'This site cannot store a sending key safely — it needs the OpenSSL extension and a security key in wp-config.php. Ask your host.', 'gather-grove-core' )
			);
			self::render_marketing();
			echo '</div>';
			return;
		}

		// 1. Connect.
		self::open_step( 'connect', __( '1. Connect your email provider', 'gather-grove-core' ) );
		if ( null === $provider || null === $connection->key() ) {
			$postmark = $registry->get( 'postmark' );
			echo '<p>' . esc_html__( 'Your site sends through your own provider account: your key, your bill, your sending reputation. Gather Grove never sees your mail.', 'gather-grove-core' ) . '</p>';
			if ( null !== $postmark ) {
				printf(
					'<p><strong>%1$s</strong> — %2$s <a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a></p>',
					esc_html( $postmark->label() ),
					esc_html( $postmark->summary() ),
					esc_url( $postmark->signup_url() ),
					esc_html__( 'Create a Postmark account', 'gather-grove-core' )
				);
			}
			self::form_open( 'connect' );
			echo '<input type="hidden" name="provider" value="postmark" />';
			printf( '<p><label for="gg-mail-key">%s</label><br />', esc_html__( 'Postmark key', 'gather-grove-core' ) );
			echo '<input type="password" id="gg-mail-key" name="api_key" class="regular-text code" autocomplete="off" spellcheck="false" required /></p>';
			if ( null !== $postmark ) {
				printf( '<p class="description">%s</p>', esc_html( $postmark->key_hint() ) );
			}
			self::form_close( __( 'Connect', 'gather-grove-core' ) );
		} else {
			printf(
				'<p>%1$s <code>%2$s</code></p>',
				esc_html(
					sprintf(
						/* translators: %s: provider name, e.g. Postmark. */
						__( 'Connected to %s. Key:', 'gather-grove-core' ),
						$provider->label()
					)
				),
				esc_html( self::key_hint( $connection ) )
			);

			$shed = self::shed_note( $connection );
			if ( '' !== $shed ) {
				printf( '<p class="description">%s</p>', esc_html( $shed ) );
			}

			// Replacing a key in place keeps the domain, sender and routing
			// when it is for the same account (#193).
			echo '<details class="gg-mail__replace"><summary>' . esc_html__( 'Replace key', 'gather-grove-core' ) . '</summary>';
			self::form_open( 'replace' );
			printf( '<p><label for="gg-mail-replace-key">%s</label><br />', esc_html__( 'New key', 'gather-grove-core' ) );
			echo '<input type="password" id="gg-mail-replace-key" name="api_key" class="regular-text code" autocomplete="off" spellcheck="false" required /></p>';
			printf( '<p class="description">%s</p>', esc_html__( 'A key for the same Postmark server changes nothing else — your domain and site email carry on. A key for a different server starts setup again.', 'gather-grove-core' ) );
			self::form_close( __( 'Save new key', 'gather-grove-core' ), 'secondary' );
			echo '</details>';

			self::form_open( 'disconnect' );
			self::form_close( __( 'Disconnect', 'gather-grove-core' ), 'secondary gg-mail__danger' );
		}
		self::close_step();

		if ( null === $provider || null === $connection->key() ) {
			self::render_marketing();
			echo '</div>';
			return;
		}

		// 2. Domain.
		self::open_step( 'domain', __( '2. Your sending domain', 'gather-grove-core' ) );
		self::form_open( 'domain' );
		printf( '<p><label for="gg-mail-domain">%s</label><br />', esc_html__( 'Domain', 'gather-grove-core' ) );
		printf(
			'<input type="text" id="gg-mail-domain" name="domain" class="regular-text" value="%1$s" placeholder="%2$s" /></p>',
			esc_attr( $connection->domain() ),
			esc_attr( self::site_domain() )
		);
		self::form_close( '' === $connection->domain() || array() === $connection->records() ? __( 'Set up domain', 'gather-grove-core' ) : __( 'Set up again', 'gather-grove-core' ), 'secondary' );

		if ( array() !== $connection->records() ) {
			self::render_records( $connection, $onboarding );

			if ( in_array( $state, array( Connection::STATE_KEY_SAVED, Connection::STATE_DOMAIN_PENDING ), true ) ) {
				self::form_open( 'check' );
				self::form_close( __( 'Check with Postmark', 'gather-grove-core' ) );
			} else {
				printf( '<p class="gg-mail__ok">%s</p>', esc_html__( 'Postmark has verified your domain.', 'gather-grove-core' ) );
			}
		}
		self::close_step();

		// 3. Sender.
		self::open_step( 'from', __( '3. Who your email comes from', 'gather-grove-core' ) );
		self::form_open( 'from' );
		printf( '<p><label for="gg-mail-from-name">%s</label><br />', esc_html__( 'Name', 'gather-grove-core' ) );
		printf( '<input type="text" id="gg-mail-from-name" name="from_name" class="regular-text" value="%1$s" placeholder="%2$s" /></p>', esc_attr( (string) $all['from_name'] ), esc_attr( (string) get_bloginfo( 'name' ) ) );
		printf( '<p><label for="gg-mail-from-email">%s</label><br />', esc_html__( 'Address', 'gather-grove-core' ) );
		printf( '<input type="email" id="gg-mail-from-email" name="from_email" class="regular-text" value="%1$s" placeholder="%2$s" /></p>', esc_attr( (string) $all['from_email'] ), esc_attr( $connection->from_email() ) );
		echo '<p class="description">' . esc_html__( 'Use a real mailbox someone reads, on your sending domain. Replies go there.', 'gather-grove-core' ) . '</p>';
		self::form_close( __( 'Save sender', 'gather-grove-core' ), 'secondary' );
		$replaced = is_array( $all['sender_replaced'] ?? null ) ? $all['sender_replaced'] : null;
		if ( null !== $replaced && $connection->routes_all_mail() && strtotime( (string) ( $replaced['at'] ?? '' ) . ' UTC' ) > time() - 30 * DAY_IN_SECONDS ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: the address a plugin asked to send from, 2: the sending domain, 3: the address used instead. */
						__( 'Some of your site’s email is set to come from %1$s, which isn’t on %2$s, so Postmark would refuse it. Gather Grove sends it from %3$s instead, and replies still go to %1$s. To stop this, change the sender in the plugin that sends it (for example Booking’s notification settings) to an address on %2$s.', 'gather-grove-core' ),
						(string) ( $replaced['email'] ?? '' ),
						$connection->domain(),
						$connection->from_email()
					)
				)
			);
		}
		if ( '' !== $connection->domain() && ! $connection->from_matches_domain() ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: an email address, 2: a domain. */
						__( '%1$s is not on %2$s, so Postmark will refuse to send from it. Use an address on your sending domain.', 'gather-grove-core' ),
						$connection->from_email(),
						$connection->domain()
					)
				)
			);
		}
		self::close_step();

		// 4. Test.
		self::open_step( 'test', __( '4. Send a test', 'gather-grove-core' ) );
		if ( in_array( $state, array( Connection::STATE_DOMAIN_VERIFIED, Connection::STATE_VERIFIED ), true ) && $connection->from_matches_domain() ) {
			echo '<p>' . esc_html__( 'Send it to an address outside your domain, like a personal Gmail. That is the one that proves your members will get their email.', 'gather-grove-core' ) . '</p>';
			self::form_open( 'test' );
			$user = wp_get_current_user();
			printf( '<p><input type="email" name="to" class="regular-text" value="%s" required /></p>', esc_attr( (string) $user->user_email ) );
			self::form_close( __( 'Send test', 'gather-grove-core' ) );
		} else {
			echo '<p class="description">' . esc_html__( 'Available once Postmark has verified your domain and your sender is on it.', 'gather-grove-core' ) . '</p>';
		}
		self::close_step();

		// 5. Delivery reports.
		self::open_step( 'repair', __( 'Delivery reports', 'gather-grove-core' ) );
		self::render_webhooks( $all );
		self::form_open( 'repair' );
		self::form_close( __( 'Repair', 'gather-grove-core' ), 'secondary' );
		self::close_step();

		// 6. Site email.
		self::open_step( 'routing', __( 'Send all your site\'s email through Postmark', 'gather-grove-core' ) );
		self::render_routing( $connection );
		self::close_step();

		self::render_marketing();

		echo '</div>';
	}

	/**
	 * The marketing details every marketing email must carry (0.87.0, audit
	 * CS-6): the studio's postal address (CAN-SPAM; similar rules in Canada
	 * and the EU), the sender name and the "why you're receiving this"
	 * sentence. Shown whether or not a provider is connected: Booking's
	 * "News & offers" automations send without one.
	 */
	private static function render_marketing(): void {
		$address = MarketingFooter::address();

		self::open_step( 'marketing', __( 'Marketing email details', 'gather-grove-core' ) );
		echo '<p>' . esc_html__( 'The law requires every newsletter, offer and “News & offers” email to show where your studio is. Gather Grove adds these details to the bottom of each one. Confirmations, reminders and receipts don’t need them.', 'gather-grove-core' ) . '</p>';
		if ( '' === $address ) {
			printf( '<div class="notice notice-warning inline"><p>%s</p></div>', esc_html__( 'No postal address yet, so no marketing email is sent.', 'gather-grove-core' ) );
		}
		self::form_open( 'marketing' );
		printf( '<p><label for="gg-mail-postal">%s</label><br />', esc_html__( 'Postal address', 'gather-grove-core' ) );
		printf( '<textarea id="gg-mail-postal" name="postal_address" rows="3" class="large-text">%s</textarea></p>', esc_textarea( $address ) );
		echo '<p class="description">' . esc_html__( 'Your studio’s street address, or a PO box or registered mailbox.', 'gather-grove-core' ) . '</p>';
		printf( '<p><label for="gg-mail-sender-name">%s</label><br />', esc_html__( 'Name shown above the address', 'gather-grove-core' ) );
		$settings = \GatherGrove\Core\Settings\SettingsManager::for( 'gather_grove' );
		printf(
			'<input type="text" id="gg-mail-sender-name" name="sender_name" class="regular-text" value="%1$s" placeholder="%2$s" /></p>',
			esc_attr( (string) $settings->get( MarketingFooter::SETTING_SENDER, '' ) ),
			esc_attr( (string) get_bloginfo( 'name' ) )
		);
		printf( '<p><label for="gg-mail-note">%s</label><br />', esc_html__( 'Why they’re getting it (optional)', 'gather-grove-core' ) );
		printf(
			'<textarea id="gg-mail-note" name="receiving_note" rows="2" class="large-text" maxlength="%1$d" placeholder="%2$s">%3$s</textarea></p>',
			(int) MarketingFooter::NOTE_MAX,
			esc_attr( MarketingFooter::default_note() ),
			esc_textarea( MarketingFooter::custom_note() )
		);
		self::form_close( __( 'Save marketing details', 'gather-grove-core' ), 'secondary' );
		self::close_step();
	}

	private static function render_notice(): void {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}

		delete_transient( $key );

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			! empty( $notice['ok'] ) ? 'success' : 'error',
			esc_html( (string) $notice['message'] )
		);
	}

	private static function render_status( Connection $connection ): void {
		$verified = $connection->is_verified();

		printf(
			'<p class="gg-mail__status"><span class="gg-mail__pill gg-mail__pill--%1$s">%2$s</span> %3$s</p>',
			esc_attr( $verified ? 'ok' : ( Connection::STATE_UNCONFIGURED === $connection->state() ? 'off' : 'pending' ) ),
			esc_html( $verified ? __( 'Ready', 'gather-grove-core' ) : ( Connection::STATE_UNCONFIGURED === $connection->state() ? __( 'Not connected', 'gather-grove-core' ) : __( 'Setting up', 'gather-grove-core' ) ) ),
			esc_html( Connection::explain( $connection->state() ) )
		);

		foreach ( ( new Health( $connection ) )->problems() as $problem ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $problem ) );
		}

		$last_error = (string) $connection->all()['last_error'];

		if ( '' !== $last_error && ! $connection->routes_all_mail() ) {
			printf( '<div class="notice notice-warning inline"><p>%s</p></div>', esc_html( $last_error ) );
		}
	}

	private static function render_records( Connection $connection, Onboarding $onboarding ): void {
		$live = $onboarding->records_live();

		echo '<p>' . esc_html__( 'Add these records where your domain\'s DNS is managed (often your domain registrar or Cloudflare). Each row says whether it is live yet.', 'gather-grove-core' ) . '</p>';
		echo '<table class="widefat striped gg-mail__records"><thead><tr>';
		foreach ( array( __( 'Type', 'gather-grove-core' ), __( 'Host', 'gather-grove-core' ), __( 'Value', 'gather-grove-core' ), __( 'What it does', 'gather-grove-core' ), __( 'Live?', 'gather-grove-core' ) ) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';

		foreach ( $connection->records() as $i => $record ) {
			$is_live = ! empty( $live[ $i ] );
			printf(
				'<tr><td><code>%1$s</code></td><td><code>%2$s</code></td><td class="gg-mail__value"><code>%3$s</code></td><td>%4$s</td><td><span class="gg-mail__pill gg-mail__pill--%5$s">%6$s</span></td></tr>',
				esc_html( $record->type ),
				esc_html( $record->host ),
				esc_html( $record->value ),
				esc_html( $record->purpose ),
				esc_attr( $is_live ? 'ok' : 'pending' ),
				esc_html( $is_live ? __( 'Live', 'gather-grove-core' ) : __( 'Not yet', 'gather-grove-core' ) )
			);
		}

		echo '</tbody></table>';

		if ( in_array( 'CNAME', array_map( static fn( $r ): string => $r->type, $connection->records() ), true ) ) {
			echo '<p class="description">' . esc_html__( 'On Cloudflare, set the CNAME record to "DNS only" (grey cloud). Proxied, it cannot work.', 'gather-grove-core' ) . '</p>';
		}
	}

	/**
	 * @param array<string, mixed> $all
	 */
	private static function render_webhooks( array $all ): void {
		$webhooks = (array) ( $all['webhooks'] ?? array() );

		if ( array() === $webhooks ) {
			echo '<p>' . esc_html__( 'Not set up yet. Choose Repair to set them up now.', 'gather-grove-core' ) . '</p>';
			return;
		}

		$labels = array(
			'outbound'  => __( 'Transactional (receipts, reminders, password resets)', 'gather-grove-core' ),
			'broadcast' => __( 'Broadcasts (newsletters)', 'gather-grove-core' ),
		);

		$reports = (array) ( $all['last_reports'] ?? array() );

		echo '<ul class="gg-mail__streams">';
		foreach ( $webhooks as $stream => $status ) {
			$state = (string) ( $status['state'] ?? '' );
			$ok    = in_array( $state, array( PostmarkWebhooks::STATE_OK, PostmarkWebhooks::STATE_CREATED, PostmarkWebhooks::STATE_UPDATED ), true );

			printf(
				'<li><span class="gg-mail__pill gg-mail__pill--%1$s">%2$s</span> %3$s%4$s</li>',
				esc_attr( $ok ? 'ok' : 'pending' ),
				esc_html( $ok ? __( 'Reporting', 'gather-grove-core' ) : __( 'Not reporting', 'gather-grove-core' ) ),
				esc_html( $labels[ $stream ] ?? (string) $stream ),
				$ok || '' === (string) ( $status['message'] ?? '' ) ? '' : ' — ' . esc_html( (string) $status['message'] )
			);
			printf( '<li class="gg-mail__last-report">%s</li>', esc_html( self::last_report_line( (array) ( $reports[ $stream ] ?? array() ) ) ) );
		}
		echo '</ul>';
	}

	private static function render_routing( Connection $connection ): void {
		$detector = new MailerDetector();
		$others   = array_column( $detector->detect(), 'name' );

		if ( $connection->routes_all_mail() ) {
			echo '<p class="gg-mail__ok">' . esc_html__( 'On. Every email your site sends — booking confirmations, receipts, password resets, forms — goes through Postmark.', 'gather-grove-core' ) . '</p>';

			if ( array() !== $others ) {
				printf(
					'<p class="description">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: plugin name(s). */
							__( '%s is still active but no longer sends your mail. You can deactivate it.', 'gather-grove-core' ),
							implode( ', ', $others )
						)
					)
				);
			}

			self::form_open( 'routing' );
			echo '<input type="hidden" name="routing" value="0" />';
			self::form_close( __( 'Turn off', 'gather-grove-core' ), 'secondary' );
			return;
		}

		printf(
			'<p>%s</p>',
			esc_html(
				array() === $others
					? __( 'Today your site\'s own emails (bookings, receipts, password resets, forms) are sent by your web server.', 'gather-grove-core' )
					: sprintf(
						/* translators: %s: plugin name(s), e.g. FluentSMTP. */
						__( 'Today your site\'s emails are sent by %s.', 'gather-grove-core' ),
						implode( ', ', $others )
					)
			)
		);

		if ( ! $connection->is_verified() ) {
			echo '<p class="description">' . esc_html__( 'Available once setup is finished.', 'gather-grove-core' ) . '</p>';
			return;
		}

		if ( $detector->blocks_routing() ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: plugin name(s). */
						__( 'Deactivate %s first: it replaces WordPress\'s email function, so nothing else can send the site\'s mail while it is active.', 'gather-grove-core' ),
						array() !== $others ? implode( ', ', $others ) : __( 'the other email plugin', 'gather-grove-core' )
					)
				)
			);
			return;
		}

		self::form_open( 'routing' );
		echo '<input type="hidden" name="routing" value="1" />';
		self::form_close( __( 'Send all site email through Postmark', 'gather-grove-core' ) );
	}

	/* ───────────────────────────── Helpers ──────────────────────────── */

	/**
	 * Open step.
	 */
	private static function open_step( string $id, string $title ): void {
		printf( '<section class="gg-mail__step card" id="gg-mail-%1$s"><h2>%2$s</h2>', esc_attr( $id ), esc_html( $title ) );
	}

	private static function close_step(): void {
		echo '</section>';
	}

	private static function form_open( string $step ): void {
		printf( '<form method="post" action="%s" class="gg-mail__form">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="do" value="%s" />', esc_attr( $step ) );
		wp_nonce_field( self::NONCE . $step );
	}

	private static function form_close( string $label, string $type = 'primary' ): void {
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * "Last report: Delivered, 3 minutes ago" — or that none has come yet.
	 *
	 * @param array<string, mixed> $report
	 */
	public static function last_report_line( array $report ): string {
		$at = isset( $report['received_at'] ) ? strtotime( (string) $report['received_at'] . ' UTC' ) : false;

		if ( false === $at ) {
			return __( 'Last report: none yet. One arrives a few seconds after the first email on this stream.', 'gather-grove-core' );
		}

		$labels = array(
			'delivered'    => __( 'Delivered', 'gather-grove-core' ),
			'opened'       => __( 'Opened', 'gather-grove-core' ),
			'clicked'      => __( 'Clicked', 'gather-grove-core' ),
			'bounced'      => __( 'Bounced', 'gather-grove-core' ),
			'complained'   => __( 'Spam complaint', 'gather-grove-core' ),
			'unsubscribed' => __( 'Unsubscribed', 'gather-grove-core' ),
		);

		return sprintf(
			/* translators: 1: an event such as "Delivered", 2: a time span such as "3 minutes". */
			__( 'Last report: %1$s, %2$s ago', 'gather-grove-core' ),
			$labels[ (string) ( $report['event'] ?? '' ) ] ?? (string) ( $report['event'] ?? '' ),
			human_time_diff( $at, time() )
		);
	}

	/**
	 * The masked key for display. Never the key itself.
	 */
	/**
	 * One line under the key once the setup-only token is no longer stored, so
	 * a studio who later needs it is not left wondering where it went.
	 */
	private static function shed_note( Connection $connection ): string {
		$key = (string) $connection->key();

		if ( '' === (string) ( $connection->all()['setup_key_shed_at'] ?? '' ) || str_contains( $key, ':' ) ) {
			return '';
		}

		return __( 'Your domain is set up, so Gather Grove no longer keeps your Postmark Account token — it opens your whole Postmark account and sending does not need it. You will only need it again to set up a different domain.', 'gather-grove-core' );
	}

	private static function key_hint( Connection $connection ): string {
		$key = (string) $connection->key();

		return strlen( $key ) < 4 ? '' : str_repeat( '•', 8 ) . substr( explode( ':', $key )[0], -4 ) . ( str_contains( $key, ':' ) ? ' + ' . __( 'account token', 'gather-grove-core' ) : '' );
	}

	private static function site_domain(): string {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
