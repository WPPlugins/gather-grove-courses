# Gather Grove — Palettes

Named palette options for the Gather Grove ecosystem. **Grove** is the default
(hardcoded into `tokens.css`); **Stone**, **River**, and **Hearth** are
alternative themes a studio can choose from any plugin that offers a palette
picker (Booking → Settings → Brand is the canonical picker; every other GG
plugin inherits the choice through `StyleBridge` / the `--gg-brand-*` Variable
tier, so the studio picks once and all plugins follow).

> **Status (2026-06-01):** All four palettes are filled in and WCAG 2.2 AA
> verified (see [Contrast](#contrast-verification)). Plugins may consume any of
> the four.

**Themed scope.** A palette re-themes the **brand + neutral** tokens only:
`primary` (+ derived `primary-strong` / `primary-soft`), `secondary`, `accent`
(+ `accent-soft`), `background`, `text`, `text-muted`, and `border`. The
**semantic** tokens — `success`, `error`, `warning` — stay constant across all
palettes so a studio that expects green = success never gets a teal "success"
on River. (Decision, 2026-06-01: semantic colors carry meaning, not brand.)

| Semantic | Value (all palettes) |
|---|---|
| `--gg-color-success` | `#4a7c4a` |
| `--gg-color-error` | `#b04646` |
| `--gg-color-warning` | `#c98828` |

---

## Grove (default)

Deep forest, sage, warm sand, cream. Calm, earth-toned — the canonical Gather
Grove feel, canonicalized to gathergrove.io. A studio in a sunlit room.

| Token | Value | Notes |
|---|---|---|
| `--gg-color-primary` | `#254032` | Deep forest green |
| `--gg-color-primary-strong` | `#1a2e1a` | Darkest forest (hover/active) |
| `--gg-color-primary-soft` | `#e8efe5` | Pale sage wash |
| `--gg-color-secondary` | `#8eb18c` | Sage |
| `--gg-color-accent` | `#c4a484` | Warm sand |
| `--gg-color-accent-soft` | `#f5ede0` | Pale wheat |
| `--gg-color-text` | `#2c2a26` | Warm charcoal |
| `--gg-color-text-muted` | `#6b675f` | Stone gray |
| `--gg-color-background` | `#fefaf7` | Warm cream |
| `--gg-color-border` | `#e8e3d8` | Soft cream |

**Mood:** Sunlit, calm, intentional. Wellness studio, retreat center, music sanctuary.

---

## Stone

Pebble, slate, sandstone — more mineral than vegetal. For practitioners and
spaces that lean architectural or minimalist.

| Token | Value | Notes |
|---|---|---|
| `--gg-color-primary` | `#3f4b54` | Slate charcoal |
| `--gg-color-primary-strong` | `#2c353c` | Deep slate (hover/active) |
| `--gg-color-primary-soft` | `#e9ecef` | Pale pebble wash |
| `--gg-color-secondary` | `#8a98a3` | Pebble gray |
| `--gg-color-accent` | `#b8a48b` | Sandstone |
| `--gg-color-accent-soft` | `#f0eae2` | Pale sand |
| `--gg-color-text` | `#26292d` | Slate near-black |
| `--gg-color-text-muted` | `#646a70` | Stone gray |
| `--gg-color-background` | `#f7f6f4` | Cool chalk |
| `--gg-color-border` | `#e2e0db` | Pale pebble |

**Mood:** Quiet, architectural, considered. Movement studio, pilates, design-led space.

---

## River

Soft teal, driftwood, chalk. Cooler than Grove — water-near rather than
forest-near.

| Token | Value | Notes |
|---|---|---|
| `--gg-color-primary` | `#2c5a5a` | Deep teal |
| `--gg-color-primary-strong` | `#1f4140` | Deepest teal (hover/active) |
| `--gg-color-primary-soft` | `#e3efee` | Pale teal wash |
| `--gg-color-secondary` | `#7fa6a3` | Soft teal |
| `--gg-color-accent` | `#c2a981` | Driftwood tan |
| `--gg-color-accent-soft` | `#f1ebde` | Pale driftwood |
| `--gg-color-text` | `#233030` | Teal charcoal |
| `--gg-color-text-muted` | `#5f6f6e` | Slate teal-gray |
| `--gg-color-background` | `#f7faf9` | Cool chalk |
| `--gg-color-border` | `#dde7e5` | Pale teal-gray |

**Mood:** Cool, fluid, restorative. Aquatic, breathwork, coastal retreat.

---

## Hearth

Terracotta, cream, warm brown — the warmest of the four. For practices that
lean firelight-and-clay rather than green-and-leaf.

| Token | Value | Notes |
|---|---|---|
| `--gg-color-primary` | `#6e3f2e` | Roasted clay |
| `--gg-color-primary-strong` | `#532e21` | Deep ember-brown (hover/active) |
| `--gg-color-primary-soft` | `#f1e3da` | Pale clay wash |
| `--gg-color-secondary` | `#c98a6b` | Soft terracotta |
| `--gg-color-accent` | `#d4774e` | Terracotta ember |
| `--gg-color-accent-soft` | `#f8e6da` | Pale ember |
| `--gg-color-text` | `#2f261f` | Warm espresso |
| `--gg-color-text-muted` | `#6f6258` | Warm taupe |
| `--gg-color-background` | `#fdf6ef` | Warm cream |
| `--gg-color-border` | `#ece0d3` | Pale sand |

**Mood:** Warm, grounded, intimate. Ceramics, candlelit yoga, hearth-and-home wellness.

---

## Contrast verification

WCAG 2.2 AA, verified 2026-06-01. All four palettes pass every required pair.
"Required" = normal-size body/UI text (≥ 4.5:1). Light tones (`accent`,
`secondary`) are designed for **dark** text, never white.

| Pair | Threshold | Grove | Stone | River | Hearth |
|---|---|---|---|---|---|
| `text` on `background` | 4.5 (AAA 7) | 13.8 | 13.5 | 13.0 | 13.8 |
| `text-muted` on `background` | 4.5 | 5.4 | 5.1 | 5.0 | 5.5 |
| white on `primary` (buttons) | 4.5 | 11.3 | 9.0 | 7.7 | 8.7 |
| `text` on `accent` (badges) | 4.5 | 6.1 | 6.1 | 6.0 | 4.6 |
| `text` on `secondary` | 4.5 | 6.0 | 4.9 | 5.1 | 5.2 |

Hearth's accent was nudged from `#cf6b43` → `#d4774e` to clear 4.5:1 on dark
text. Re-run the check whenever a brand or neutral value changes.

---

## Adding / changing a palette

1. Update this file (name, mood, full token table).
2. Update the palette CSS at `tokens/palettes/<name>.css` (overrides the brand +
   neutral `--gg-color-*` variables — never the semantic three).
3. Booking mirrors the canonical hex values in
   `src/Admin/Brand/Palettes.php` (the runtime registry the picker bakes into
   `gather_grove_style`). Keep the two in lockstep — this file is the source of
   truth; the PHP registry references it.
4. Re-run the WCAG 2.2 AA check for `text`-on-`background`, `text-muted`-on-
   `background`, white-on-`primary`, `text`-on-`accent`, and `text`-on-
   `secondary`. Update the [Contrast](#contrast-verification) table.

---

*Maintained alongside [`tokens.css`](./tokens.css) and [`tokens.json`](./tokens.json). When the Grove (default) values change, update all three.*
