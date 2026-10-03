<?php
/**
 * Branded HTML wrapper for Gather Grove transactional emails.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the shared HTML email shell (header + logo, white card body, footer)
 * around a plugin's pre-rendered inner content. The single wrapper every GG
 * plugin's transactional emails use, so a studio that styled their Booking
 * emails gets identically-branded emails everywhere.
 *
 * The wrapper consumes a SUBSET of the {@see Styles} bag — header / body /
 * footer colours, the font family + base size, the footer text, the runtime
 * studio logo URL, and since 0.56.0 the card's width, the logo's height, the
 * header's layout and alignment and the web font. The card-body, link, and
 * button colours live in the bag for the inner CONTENT templates, not the
 * chrome here.
 */
final class Layout {

	/**
	 * Builds the full HTML email document.
	 *
	 * @param string                    $content Pre-rendered inner HTML (output via wp_kses_post()).
	 * @param array<string, string|int> $styles  A resolved {@see Styles} bag (every key present).
	 * @param array{
	 *     subject?: string,
	 *     preview_text?: string,
	 *     studio_name?: string,
	 *     before_card_html?: string,
	 *     banner_html?: string,
	 *     hide_header?: bool,
	 *     body_flush?: bool,
	 *     footer_fallback?: string,
	 *     hide_footer_note?: bool
	 * } $context {
	 *     @type string $subject          Subject line (used in <title>, and in the preview text
	 *                                    when no `preview_text` is given). Default ''.
	 *     @type string $preview_text     The mail-list snippet, when it should differ from the subject.
	 *                                    Empty falls back to `$subject` — see the note below.
	 *     @type string $studio_name      Studio name for the header/footer. Default get_bloginfo('name').
	 *     @type string $before_card_html Markup rendered ABOVE the card, outside the email itself.
	 *     @type string $banner_html      Full-bleed markup rendered IN PLACE OF the default header row.
	 *     @type bool   $hide_header      Render no header at all. Ignored when banner_html is given.
	 *     @type bool   $body_flush       The body cell drops its horizontal padding; the content's own
	 *                                    rows carry it as `class="gg-gutter"` (or not, to bleed).
	 *     @type string $footer_fallback  Footer line shown when the studio set no custom `footer_text`.
	 *                                    Each plugin passes its own (already i18n'd, in its text domain);
	 *                                    if empty, core uses a neutral "You're receiving this email from X."
	 *     @type bool   $hide_footer_note Drops that note entirely. The © line stays.
	 * }
	 *
	 * ## 🔑 Why `hide_footer_note` exists
	 *
	 * A marketing send already carries {@see MarketingFooter}, whose whole job
	 * is to say who this is from and why it arrived — *"You are receiving this
	 * because you have an account here."* The layout then added *"You are
	 * receiving this email from X."* underneath it. Two answers to one
	 * question, in two voices, and the reader is being asked to read the small
	 * print twice.
	 *
	 * ⚠ Passing `''` could not solve it: an empty `footer_fallback` means *"I
	 * have no line of my own, use yours"*, which is the opposite. Silence had
	 * to be sayable.
	 *
	 * @return string The complete HTML email.
	 */
	public static function render( string $content, array $styles, array $context = array() ): string {
		$subject     = (string) ( $context['subject'] ?? '' );
		$studio_name = (string) ( $context['studio_name'] ?? '' );
		if ( '' === $studio_name && function_exists( 'get_bloginfo' ) ) {
			$studio_name = (string) get_bloginfo( 'name' );
		}
		$footer_fallback  = (string) ( $context['footer_fallback'] ?? '' );
		$hide_footer_note = (bool) ( $context['hide_footer_note'] ?? false );

		// 🚨 **The subject was being shown to the reader twice.** The preview
		// snippet is the line under the subject in a mail list, and this
		// template had always filled it with the subject itself — so every
		// email spent its second line repeating its first.
		//
		// Pulse had collected a preheader per email since 0.25.0, stored it,
		// and carried it the whole length of the send pipeline; there was no
		// key here to hand it to, so `EmailShell::wrap()` dropped it at the
		// last step. A studio typed a preheader, saw it saved, and it reached
		// nobody.
		//
		// ⚠ **Empty falls back to the subject rather than rendering nothing.**
		// A blank snippet is not neutral — mail clients fill the space with
		// whatever text comes first in the body, which here is the studio's
		// own header markup. Repeating the subject is a poor snippet; leaking
		// layout scaffolding into the mail list is a worse one.
		$preview_text = (string) ( $context['preview_text'] ?? '' );
		if ( '' === trim( $preview_text ) ) {
			$preview_text = $subject;
		}

		// 🚨 **Resolved HERE so no consumer can forget.** Booking hit both of
		// SafeImage's bugs by doing something entirely reasonable — resolving its
		// logo with `wp_get_attachment_image_url( $id, 'medium' )`, an
		// intermediate size, which on an optimised library is a WebP that
		// classic Outlook cannot draw and which carried no pixel dimensions
		// Outlook would honour either. Every caller of `render()` gets the
		// guard whether or not it knows the guard exists.
		// ── 0.56.0: the five layout keys, clamped here so the template can
		// trust them. A bag from an older consumer has none of them and gets
		// the literals the template always used.
		$content_width = Styles::clamp_width( $styles['content_width'] ?? 0 );
		$logo_box      = Styles::clamp_logo_height( $styles['logo_height'] ?? 0 );
		$header_layout = Styles::header_layout( $styles['header_layout'] ?? '' );
		$header_align  = Styles::header_align( $styles['header_align'] ?? '' );
		$font_family   = Styles::font_stack( $styles );
		$web_font_url  = Styles::web_font_url( $styles );

		// ── 0.60.0: leading and the paragraph gap, resolved the same way.
		// ⚠ `?? 0` for the line height (zero is unset), but `?? null` for the
		// gap — `clamp_paragraph_gap()` keeps a real `0` and only a
		// non-numeric means "this consumer has no such key". Passing `0` here
		// would make every older bag ask for butted paragraphs.
		$line_height   = Styles::line_height_css( $styles['base_line_height'] ?? 0 );
		$paragraph_gap = Styles::clamp_paragraph_gap( $styles['base_paragraph_gap'] ?? null );

		// 🔑 The logo's box grows with its height. 300 wide at 80 tall was the
		// literal; a studio who asks for a 160px logo and gets one capped at
		// 300 wide has a short wide logo drawn small. The ratio is kept, and
		// the box never exceeds the card less its gutters.
		$logo_box_width = min( $content_width - 80, (int) round( 300 * $logo_box / 80 ) );

		$logo = SafeImage::logo( (string) ( $styles['studio_logo_url'] ?? '' ), $logo_box_width, $logo_box );

		// 🔑 Full-bleed for CONTENT, not only for the header. The body cell
		// owns the 40px gutter, so nothing rendered inside it can reach the
		// card's edge — the reason the banner slot exists. A consumer that
		// wants an edge-to-edge picture in the middle of an email asks for
		// `body_flush`, takes the gutter onto each of its own rows as
		// `class="gg-gutter"` (which the media query shrinks on a phone), and
		// leaves it off the row that should bleed.
		$body_flush = (bool) ( $context['body_flush'] ?? false );

		// 🚨 **A banner REPLACES the header rather than sitting above it.** The
		// header row spans the card edge to edge; the body cell below it has
		// 40px of padding, so anything rendered as content is structurally
		// incapable of reaching the card's edges. A studio who wants a
		// full-bleed image at the top of a newsletter therefore cannot build
		// one out of blocks — and one did try, ending up with a picture inset
		// by 40px sitting directly under the default green band she could not
		// turn off.
		//
		// 🔑 So the slot is the header's own row. Full-bleed comes free because
		// it IS the header, it works in Outlook because it is a table row
		// rather than a negative margin, and the duplicate-header problem
		// cannot arise: supplying a banner is what removes the default one.
		$banner_html = (string) ( $context['banner_html'] ?? '' );

		// ⚠ Hiding is separate from replacing. "I have my own header" and "I
		// want no header at all" are different intentions, and collapsing them
		// would make the toggle mean something different depending on whether
		// a block happened to exist.
		$hide_header = (bool) ( $context['hide_header'] ?? false );

		// 🚨 **Above the card, not inside it — and the difference is the whole
		// point.** A test send carries a note from whoever sent it, and that
		// note is emphatically NOT part of the email. Rendered as body content
		// it landed under the studio's header, inside their card, looking for
		// all the world like the first paragraph of the newsletter — which
		// defeats showing somebody a test at all.
		//
		// ⚠ Deliberately outside every studio-controlled surface: no header
		// band above it, no card around it, on the page background. It reads
		// as scaffolding because it IS scaffolding.
		$before_card = (string) ( $context['before_card_html'] ?? '' );

		ob_start();
		include __DIR__ . '/templates/email-layout.php';
		return (string) ob_get_clean();
	}
}
