<?php
/**
 * Shared HTML email wrapper — rendered by {@see GatherGrove\Core\Email\Layout::render()}.
 *
 * Variables in scope (set by Layout::render):
 *   string                    $content         Pre-rendered inner HTML (output via wp_kses_post()).
 *   array<string, string|int> $styles          Resolved style bag (see Email\Styles).
 *   string                    $subject         Subject line (<title>).
 *   string                    $preview_text    Mail-list snippet; Layout::render defaults it to $subject.
 *   string                    $studio_name     Studio name for header/footer.
 *   string                    $footer_fallback Caller's footer line when no custom footer_text.
 *   bool                      $hide_footer_note Drops that note entirely; the copyright line stays.
 *   int                       $content_width   The card's width, clamped (0.56.0).
 *   int                       $logo_box        The logo's box height, clamped (0.56.0).
 *   string                    $header_layout   One of Styles::HEADER_LAYOUTS (0.56.0).
 *   string                    $header_align    left | center | right (0.56.0).
 *   string                    $font_family     The stack, web font first when set (0.56.0).
 *   string                    $web_font_url    Google Fonts stylesheet URL or '' (0.56.0).
 *   bool                      $body_flush      Body cell drops its horizontal padding (0.56.0).
 *
 * @package GatherGrove\Core
 */

defined( 'ABSPATH' ) || exit;

// Resolve each consumed style with a safe fallback in case $styles arrives partial.
$header_bg         = (string) ( $styles['header_bg_color'] ?? '#254032' );
$header_text       = (string) ( $styles['header_text_color'] ?? '#ffffff' );
$body_bg           = (string) ( $styles['body_bg_color'] ?? '#fefaf7' );
$body_text         = (string) ( $styles['body_text_color'] ?? '#2c2a26' );
$footer_bg_color   = (string) ( $styles['footer_bg_color'] ?? '#fefaf7' );
$footer_text_color = (string) ( $styles['footer_text_color'] ?? '#6b675f' );
// 🔑 The stack `Layout::render()` built — the web font first when there is
// one. The fallback is for a direct include, which has no web font.
$font_family    = (string) ( $font_family ?? ( $styles['font_family'] ?? 'Georgia, "Times New Roman", serif' ) );
$web_font_url   = (string) ( $web_font_url ?? '' );
$base_font_size = absint( $styles['base_font_size'] ?? 15 );
// ── The layout keys, already clamped by Layout::render(). The fallbacks are
// the literals this template carried before 0.56.0.
$content_width = (int) ( $content_width ?? 600 );
$logo_box      = (int) ( $logo_box ?? 80 );
$header_layout = (string) ( $header_layout ?? 'auto' );
$header_align  = (string) ( $header_align ?? 'center' );
$body_flush    = (bool) ( $body_flush ?? false );
$footer_text   = (string) ( $styles['footer_text'] ?? '' );
// 🔑 Handed in by `Layout::render()` via `SafeImage::logo()`, already
// format-checked and measured. ⚠ The fallback keeps this template renderable
// on its own — it is `include`d, not called, and a direct include would
// otherwise emit an unguarded WebP.
$before_card  = (string) ( $before_card ?? '' );
$card_surface = (string) ( $styles['card_surface_color'] ?? '#ffffff' );
$banner_html  = (string) ( $banner_html ?? '' );
$hide_header  = (bool) ( $hide_header ?? false );
$logo_url     = (string) ( $logo['url'] ?? ( $styles['studio_logo_url'] ?? '' ) );
$logo_width   = (int) ( $logo['width'] ?? 0 );
$logo_height  = (int) ( $logo['height'] ?? 0 );

$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en-US';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( $locale ); ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<title><?php echo esc_html( $subject ); ?></title>
	<?php
	// 🚨 **Not declaring a colour scheme is still a decision — it just gets made
	// for you.** Gmail (Android and the iOS app) and Apple Mail invert an
	// undeclared email in dark mode: they repaint backgrounds dark and flip text
	// light, guessing at every colour a studio chose. `color-scheme: light`
	// tells a client this design is already finished, and the ones that honour
	// it stop guessing.
	//
	// ⚠ It is not a guarantee, and pretending otherwise is how this gets built
	// wrong. Apple Mail and Outlook.com honour it; Gmail largely does not, and
	// will still invert. That is exactly why the palette below has to stay
	// legible either way rather than relying on this line — see the class
	// docblock on `Styles`.
	?>
	<meta name="color-scheme" content="light">
	<meta name="supported-color-schemes" content="light">
	<?php if ( '' !== $web_font_url ) : ?>
		<?php
		// 🔑 **A web font, for the mail clients that will load one.** Apple Mail, iOS
		// Mail and a few Android clients fetch it; Gmail and Outlook do not and
		// fall back to the web-safe stack that follows it in every `font-family`
		// below. Both the `<link>` and the `@import` are needed — clients split
		// on which they honour — and the `<link>` is hidden from Outlook, which
		// otherwise renders Times New Roman when it meets one.
		?>
	<!--[if !mso]><!-->
	<link href="<?php echo esc_url( $web_font_url ); ?>" rel="stylesheet" type="text/css">
	<!--<![endif]-->
	<?php endif; ?>
	<style>
		<?php if ( '' !== $web_font_url ) : ?>
		@import url('<?php echo esc_url( $web_font_url ); ?>');
		<?php endif; ?>
		/*
		 * 🔑 **The one <style> block, and it exists for the phone.**
		 * Everything else in this template is inline because Gmail strips
		 * <style> in some contexts and Outlook ignores most of it — but a
		 * media query CANNOT be expressed inline, and without one the desktop
		 * padding follows the email onto a 390px screen.
		 *
		 * ⚠ The numbers: 40px each side left ~278px of text on a phone, which
		 * is where "way too narrow" came from — roughly 30 characters a line,
		 * about half what reads comfortably. 20px gives ~318px. The outer gutter
		 * drops with it, because two nested paddings both shrinking is what
		 * actually buys the width back.
		 *
		 * ⚠ !important throughout: these override INLINE styles, and inline
		 * wins over a stylesheet without it.
		 */
		/*
		 * 🔑 "Hide on desktop": drawn only below the breakpoint. Outside the
		 * query it is hidden; the query's mirror rule shows it. A client that
		 * drops <style> shows it everywhere — nothing lost, only not hidden.
		 */
		.gg-hide-desktop { display: none; max-height: 0; overflow: hidden; }

		/*
		 * 🚨 **The gap between paragraphs was never set by anybody.** The body
		 * cell carries a `line-height` and a `font-size`, and the `<p>` inside
		 * it — whatever the consumer's content template or Pulse's editor
		 * produced — carried NO margin at all. So every client applied its own
		 * default: browsers `1em`, Outlook's Word engine something else
		 * entirely, and the same newsletter had different rhythm in each. That
		 * is an undefined value, not a customisable one.
		 *
		 * ⚠ **No `!important`, unlike every rule in the media query below.**
		 * A consumer that sets the margin inline on its own `<p>` — which is
		 * what Pulse's renderer does, because the Word engine reads inline
		 * styles and ignores this block — must WIN over this. `!important`
		 * here would make a per-block spacing control silently inert in every
		 * browser-based client while working in Outlook, which is the most
		 * confusing possible way for it to break.
		 *
		 * 🔑 So this rule is the floor for consumers that inline nothing
		 * (Booking's transactional templates), and the inline margin is the
		 * ceiling for the one that does.
		 */
		.gg-body p { margin: 0 0 <?php echo esc_attr( (string) $paragraph_gap ); ?>px; }
		.gg-body p:last-child { margin-bottom: 0; }

		@media only screen and (max-width: 600px) {
			.gg-shell    { padding: 16px 8px !important; }
			.gg-body     { padding: 24px 20px !important; }
			.gg-header   { padding: 20px 20px !important; }
			.gg-footer   { padding: 20px 20px !important; }

			/*
			 * 🔑 A flush body has no horizontal padding of its own; the
			 * content's rows carry the gutter as `.gg-gutter` so a picture can
			 * leave it off and reach the card's edge. On a phone both shrink
			 * together, exactly as `.gg-body` does above.
			 */
			.gg-body--flush { padding: 24px 0 !important; }
			.gg-gutter      { padding-left: 20px !important; padding-right: 20px !important; }

			/*
			 * 🔑 A block a studio marked "hide on phones". Only a media query
			 * can say this, so only core can carry it; a consumer puts the
			 * class on the block's row. Clients that drop <style> — some
			 * Gmail contexts, Outlook desktop — show the block, which is the
			 * honest failure: nothing is lost, only not hidden.
			 */
			.gg-hide-mobile { display: none !important; max-height: 0 !important; overflow: hidden !important; }

			/* …and the mirror: a block marked "hide on desktop" is shown here only. */
			.gg-hide-desktop { display: block !important; max-height: none !important; overflow: visible !important; }

			/*
			 * 🚨 **The shell is only the FIRST layer of padding, and it is not
			 * the one that hurts most.** A Booking roster notification nests a
			 * detail card inside the body, and the widths compound: on a 390px
			 * phone the shell left 278px, the card's own 22px gutters took it
			 * to 234, cellpadding took 224 — and then a `width:36%` label
			 * column left the VALUE about 134px. "Mindful Movement / Qi Gong"
			 * wrapped onto three lines in a two-word field.
			 *
			 * 🔑 Shrinking padding cannot fix a fixed-percentage column; at
			 * some width a label beside a value is simply the wrong layout. So
			 * `.gg-stack` makes a two-column row STACK — label above value,
			 * each full width — and any plugin's content template can opt in
			 * by adding the class. Core owns the one `<style>` block in the
			 * document, so this is the only place such a hook can live.
			 */
			.gg-stack td      { display: block !important; width: 100% !important; }
			.gg-stack .gg-key { padding-bottom: 2px !important; }

			/* Nested content cards: trim their gutters with the shell's. */
			.gg-card-pad { padding: 14px 16px !important; }
		}
	</style>
	<!--[if mso]>
	<noscript><xml><o:OfficeDocumentSettings>
		<o:PixelsPerInch>96</o:PixelsPerInch>
	</o:OfficeDocumentSettings></xml></noscript>
	<![endif]-->
</head>
<body style="margin:0;padding:0;background-color:<?php echo esc_attr( $body_bg ); ?>;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;font-family:<?php echo esc_attr( $font_family ); ?>;">

	<!-- Preview text: hidden in email client body, shown in the mail-list snippet -->
	<div style="display:none;max-height:0;overflow:hidden;color:<?php echo esc_attr( $body_bg ); ?>;font-size:1px;line-height:1px;">
		<?php echo esc_html( $preview_text ); ?>
		&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;
	</div>

	<!-- Outer wrapper -->
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
		style="background-color:<?php echo esc_attr( $body_bg ); ?>;">
		<tr>
			<td align="center" class="gg-shell" style="padding:32px 16px;">

				<?php if ( '' !== $before_card ) : ?>
					<?php
					// ⚠ Built by its renderer and passed through wp_kses_post()
					// at the echo (wp.org's scanner reads no annotations; the
					// email markup — tables, inline styles — survives it
					// unchanged but for trailing semicolons). Constrained to the
					// card's width so it reads as a label ON the email rather than
					// a stray band across the page.
					?>
				<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:<?php echo esc_attr( (string) $content_width ); ?>px;">
					<tr><td><?php echo wp_kses_post( $before_card ); ?></td></tr>
				</table>
				<?php endif; ?>

				<!-- Card: max-width <?php echo esc_html( (string) $content_width ); ?>px -->
				<table role="presentation" cellpadding="0" cellspacing="0" border="0"
					style="width:100%;max-width:<?php echo esc_attr( (string) $content_width ); ?>px;background-color:<?php echo esc_attr( $card_surface ); ?>;border-radius:8px;overflow:hidden;">

					<!-- ── Header ── -->
					<?php if ( '' !== $banner_html ) : ?>
						<?php
						// 🚨 **No padding, deliberately.** This row is the whole
						// point of the banner slot: a studio's own header art
						// reaching the card's edges the way the default band does.
						// A gutter here would recreate the inset it exists to
						// avoid.
						//
						// ⚠ It arrives as built email markup — a table with an <img>
						// in it — so esc_html() would print the tags; wp_kses_post()
						// at the echo keeps the markup and its inline styles.
						?>
					<tr>
						<td class="gg-banner" style="padding:0;font-size:0;line-height:0;">
							<?php echo wp_kses_post( $banner_html ); ?>
						</td>
					</tr>
					<?php elseif ( ! $hide_header ) : ?>
						<?php
						// ── What the header shows, and how it is arranged ──
						//
						// 🔑 `auto` is what this template always did: the logo when
						// there is one, else the name. The other layouts came from
						// studios who wanted both, and wanted to say which is on
						// top or on the left. A layout that needs a logo the studio
						// has not uploaded falls back to the name rather than to an
						// empty band.
						$has_logo  = '' !== $logo_url;
						$show_logo = $has_logo && in_array( $header_layout, array( 'auto', 'logo', 'stacked', 'stacked_reverse', 'row', 'row_reverse' ), true );
						$show_name = ! $show_logo || in_array( $header_layout, array( 'stacked', 'stacked_reverse', 'row', 'row_reverse' ), true );
						$is_row    = $show_logo && $show_name && in_array( $header_layout, array( 'row', 'row_reverse' ), true );
						$reversed  = in_array( $header_layout, array( 'stacked_reverse', 'row_reverse' ), true );

						// 🚨 `width`/`height` ATTRIBUTES, not just CSS. Outlook's
						// Word engine ignores `max-width` and `max-height` outright
						// — a 300×300 logo drew at 80px tall in every browser and
						// at 300px tall in Outlook, blowing the header out of every
						// booking confirmation. The CSS stays for the browsers; the
						// attributes are what Word reads. Omitted entirely when the
						// file could not be measured, rather than guessed at.
						$logo_html = '';
						if ( $show_logo ) {
							$logo_html = sprintf(
								'<img src="%1$s" alt="%2$s"%3$s style="max-height:%4$dpx;max-width:%5$dpx;display:inline-block;vertical-align:middle;border:0;">',
								esc_url( $logo_url ),
								esc_attr( $studio_name ),
								( $logo_width > 0 && $logo_height > 0 )
								? sprintf( ' width="%d" height="%d"', $logo_width, $logo_height )
								: '',
								$logo_box,
								min( $content_width - 80, (int) round( 300 * $logo_box / 80 ) )
							);
						}

						$name_html = '';
						if ( $show_name ) {
							$name_html = sprintf(
								'<p style="margin:0;font-size:20px;font-weight:700;color:%1$s;letter-spacing:-0.2px;line-height:1.3;">%2$s</p>',
								esc_attr( $header_text ),
								esc_html( $studio_name )
							);
						}
						?>
					<tr>
						<td class="gg-header" style="background-color:<?php echo esc_attr( $header_bg ); ?>;padding:28px 40px;text-align:<?php echo esc_attr( $header_align ); ?>;">
							<?php if ( $is_row ) : ?>
								<?php
								// 🔑 A nested table, not inline-block: Outlook
								// keeps two cells side by side and ignores
								// `display:inline-block`. The `align` attribute
								// is the half of alignment Outlook reads.
								?>
							<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="<?php echo esc_attr( $header_align ); ?>" style="display:inline-table;">
								<tr>
									<td style="padding:0 14px 0 0;vertical-align:middle;"><?php echo wp_kses_post( $reversed ? $name_html : $logo_html ); ?></td>
									<td style="padding:0;vertical-align:middle;"><?php echo wp_kses_post( $reversed ? $logo_html : $name_html ); ?></td>
								</tr>
							</table>
							<?php elseif ( $show_logo && $show_name ) : ?>
								<?php if ( $reversed ) : ?>
							<div style="padding-bottom:10px;"><?php echo wp_kses_post( $name_html ); ?></div>
									<?php echo wp_kses_post( $logo_html ); ?>
								<?php else : ?>
							<div style="padding-bottom:10px;"><?php echo wp_kses_post( $logo_html ); ?></div>
									<?php echo wp_kses_post( $name_html ); ?>
								<?php endif; ?>
							<?php else : ?>
								<?php echo wp_kses_post( $show_logo ? $logo_html : $name_html ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<?php endif; ?>

					<!-- ── Body ── -->
					<tr>
						<td class="gg-body<?php echo $body_flush ? ' gg-body--flush' : ''; ?>" style="padding:<?php echo $body_flush ? '40px 0' : '40px'; ?>;color:<?php echo esc_attr( $body_text ); ?>;font-size:<?php echo esc_attr( (string) $base_font_size ); ?>px;line-height:<?php echo esc_attr( $line_height ); ?>;font-family:<?php echo esc_attr( $font_family ); ?>;">
							<?php echo wp_kses_post( $content ); ?>
						</td>
					</tr>

					<!-- ── Divider ── -->
					<tr>
						<td style="padding:0 40px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
								<tr>
									<td style="border-top:1px solid #e8e3db;font-size:0;line-height:0;">&nbsp;</td>
								</tr>
							</table>
						</td>
					</tr>

					<!-- ── Footer ── -->
					<tr>
						<td class="gg-footer" style="padding:24px 40px;background-color:<?php echo esc_attr( $footer_bg_color ); ?>;font-size:12px;color:<?php echo esc_attr( $footer_text_color ); ?>;line-height:1.6;text-align:center;font-family:<?php echo esc_attr( $font_family ); ?>;">
							<?php if ( ! $hide_footer_note ) : ?>
							<p style="margin:0 0 6px;color:<?php echo esc_attr( $footer_text_color ); ?>;">
								<?php
								if ( '' !== $footer_text ) {
									echo wp_kses_post( $footer_text );
								} elseif ( '' !== $footer_fallback ) {
									echo wp_kses_post( $footer_fallback );
								} else {
									printf(
										/* translators: %s: studio name */
										esc_html__( 'You are receiving this email from %s.', 'gather-grove-core' ),
										esc_html( $studio_name )
									);
								}
								?>
							</p>
						<?php endif; ?>
							<p style="margin:0;color:<?php echo esc_attr( $footer_text_color ); ?>;">
								&copy; <?php echo esc_html( (string) gmdate( 'Y' ) ); ?>
								<?php echo esc_html( $studio_name ); ?>
							</p>
						</td>
					</tr>

				</table>
				<!-- /Card -->

			</td>
		</tr>
	</table>

</body>
</html>
