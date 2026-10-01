<?php
/**
 * An owning plugin's messages, manageable from another plugin's screen.
 *
 * @package GatherGrove\Core\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Messages;

defined( 'ABSPATH' ) || exit;

/**
 * One object per OWNING plugin (Booking's `BookingMessages`), handed to
 * {@see MessageRegistry::manage()}. Another plugin (Pulse → Messages) reads
 * and edits the owner's emails through it — wording, on/off, preview, test —
 * and every write lands in the OWNER's own template/option, so the edit
 * survives the managing plugin being switched off (Rob, decision 1,
 * 2026-09-29). core 0.69.0; see `docs/bundle-handshakes.md` §2.18.
 *
 * ⚠ A separate, optional interface: never add methods to it once shipped.
 * Core loads newest-wins, so a method added here fatals every plugin that
 * implements the older shape. Add a NEW interface and detect it with
 * `instanceof`.
 *
 * Every `$by` is `array{user_id:int, source:'pulse'|'voice'|'owner'}` — who
 * made the change and from which screen. After every successful write the
 * owner records {@see EditLog::record()} (wording/reset) and fires
 * {@see MessageRegistry::ACTION_CHANGED}.
 *
 * ⚠ The native return type of the four writers is `bool|\WP_Error`, not the
 * `true|\WP_Error` the plan sketched: the `true` type needs PHP 8.2 and core
 * (and Pulse) support 8.1, where it is a compile error that would fatal every
 * site the moment this file loads. The contract is still "true or WP_Error" —
 * never answer false. An implementation on PHP 8.2+ may narrow to
 * `true|\WP_Error` (covariant), but `bool|\WP_Error` is the portable choice.
 *
 * Errors are `WP_Error`s. Codes the caller can act on:
 * `gg_message_conflict` (save_template: the stored revision moved — someone
 * else saved first; error data carries `current` = the fresh `template()`
 * answer), `gg_message_locked` (a locked or unknown field was posted),
 * `gg_message_no_switch` (set_enabled on an always-sent message),
 * `gg_message_no_preview`, `gg_message_unknown`.
 */
interface ManageableMessages {

	/**
	 * The owning plugin's slug — the `plugin` its messages registered under.
	 */
	public function plugin(): string;

	/**
	 * How `$key` can be managed, or null when it cannot be (unknown key, or
	 * a message this owner does not offer for management).
	 *
	 * - `capability`: the owner's capability a user needs on top of the
	 *   managing plugin's own (e.g. `gg_manage_settings`).
	 * - `switch`: 'toggle' (on/off via set_enabled), 'always' (members need
	 *   it; no switch), 'none' (the owner has no switch for it).
	 * - `editable`: whether template()/save_template() work for this key.
	 * - `fields`: field id → `{label, multiline, locked, locked_reason?}`, in
	 *   display order. A locked field is shown read-only and refused on save.
	 * - `fixed_parts`: plain descriptions of what the owner fills in and the
	 *   studio cannot edit ("class details table", "cancellation terms").
	 * - `tokens`: `{token}` → plain description, for click-to-insert chips.
	 * - `overrides`: null, or `{label, url}` — e.g. "Off for 3 classes".
	 * - `settings`: null, or `{label, url}` — where the owner's other settings
	 *   for it live (timing, extras).
	 * - `manage_url`: the owner's own screen for this message.
	 *
	 * @param string $key Message key.
	 * @return array{capability:string, switch:string, editable:bool, fields:array<string, array{label:string, multiline:bool, locked:bool, locked_reason?:string}>, fixed_parts:list<string>, tokens:array<string,string>, overrides:?array{label:string, url:string}, settings:?array{label:string, url:string}, manage_url:string}|null
	 */
	public function describe( string $key ): ?array;

	/**
	 * Switch the owner's send of `$key` on or off.
	 *
	 * @param string                            $key Message key.
	 * @param bool                              $on  On (true) or off.
	 * @param array{user_id:int, source:string} $by  Who, from where.
	 * @return true|\WP_Error
	 */
	public function set_enabled( string $key, bool $on, array $by ): bool|\WP_Error;

	/**
	 * The current wording: each editable field's stored value and default,
	 * plus a revision token save_template() must be handed back. Null when
	 * the key is not editable.
	 *
	 * @param string $key Message key.
	 * @return array{fields: array<string, array{value:string, default:string}>, revision:string}|null
	 */
	public function template( string $key ): ?array;

	/**
	 * Save new wording. Refuses a stale `$revision` with `gg_message_conflict`
	 * and a locked or unknown field with `gg_message_locked`.
	 *
	 * @param string                            $key      Message key.
	 * @param array<string, string>             $fields   Field id → new value (the fields being changed).
	 * @param string                            $revision The revision template() answered.
	 * @param array{user_id:int, source:string} $by       Who, from where.
	 * @return true|\WP_Error
	 */
	public function save_template( string $key, array $fields, string $revision, array $by ): bool|\WP_Error;

	/**
	 * Back to the original wording.
	 *
	 * @param string                            $key Message key.
	 * @param array{user_id:int, source:string} $by  Who, from where.
	 * @return true|\WP_Error
	 */
	public function reset_template( string $key, array $by ): bool|\WP_Error;

	/**
	 * Render `$key` with sample data, with `$fields` (unsaved edits) laid
	 * over the stored wording. Sends nothing, logs nothing.
	 *
	 * @param string                $key    Message key.
	 * @param array<string, string> $fields Unsaved field overrides.
	 * @return array{subject:string, html:string}|\WP_Error
	 */
	public function preview( string $key, array $fields = array() ): array|\WP_Error;

	/**
	 * Send `$key` with sample data to `$to`, tagged as a test
	 * ({@see MessageRegistry::tag()} with `test`), so it never counts as sent
	 * and writes no log row.
	 *
	 * @param string                $key    Message key.
	 * @param string                $to     Recipient address.
	 * @param array<string, string> $fields Unsaved field overrides.
	 * @return true|\WP_Error
	 */
	public function send_test( string $key, string $to, array $fields = array() ): bool|\WP_Error;
}
