# One coral, one ink: unifying the colours

Jan, 2026-12-22: contrast should be right "everywhere, step by step, it must be unified, nothing is worse than have
different colors (as we have already now)". Coral stays the brand colour.

## Where we are (counted 2026-12-22 in `assets/` and `templates/`, hex values typed by hand)

- 78 different reds, 315 uses. About ten of them do one job: "coral, but dark enough to read" (#d63c42 35x, #c7393b 17x,
  #c9393f 11x, #b42318, #c0353b, #d23a3e, #b8323a …).
- 44 different mid greys, 214 uses, most of them "secondary text".
- Coral #fe696a as text on white is 2.82:1 and so is white text on a coral button; the grey for secondary text #7d879c is
  3.61:1. WCAG AA asks for 4.5:1.

## The target

| Job | Colour | Sass | On white | On grey `$gray-200` | On pale coral #fff0f0 |
|---|---|---|---|---|---|
| Brand: icons, selected state, outlines, tints, charts | #fe696a | `$primary` | 2.82 (not for text) | | |
| Coral text and links | #c7393b | `$primary-ink` | 5.15 | 4.72 | 4.65 |
| Secondary text | #5b6478 | `$text-soft` | 5.93 | 5.44 | 5.36 |

Why #c7393b and not the more frequent #d63c42: #d63c42 passes on pure white only (4.58) and fails on grey (4.20) and on our
pale coral (4.14), where links often stand. #c7393b keeps the same hue and passes on all three, so one colour is enough.

## Filled coral buttons - to be decided by Jan

White on coral cannot pass AA. Two ways, both rendered on real pages (the proposal page, 2026-12-22):

- **B: coral stays, the label turns dark** (#1d2433 on #fe696a, 5.5:1). Recommended: the brand colour stays at full strength
  in its most visible place.
- **C: the fill turns to `$primary-ink`, the label stays white** (5.15:1). Buttons, links and coral text are one colour, but
  the button reads as a dark red "Delete" and the brand coral is left only in icons, tints and outlines.

Until then buttons stay as they are everywhere; no page changes its buttons alone.

## Steps

Each step is one PR with before / after pictures at 390 and 1280 px, so it can be looked at and taken back.

- [x] 0. The two inks exist in `_variables.scss`; new and touched screens use them (`DESIGN.md`).
- [ ] 1. Jan picks B or C for the filled buttons.
- [ ] 2. The shared base: links, `.text-primary` on text, `.text-muted`, placeholders, outline buttons, the selected segment,
      the critical CSS inlined in `base.html.twig` (it repeats the link colour).
- [ ] 3. The filled buttons, badges and coral table headers, in one PR.
- [ ] 4. The hand-made corals and greys file by file, most used first, onto `$primary-ink` / `$text-soft`. The local names
      (`$ins-primary-ink`, `$pfg-coral-ink`, `$membership-coral-ink`, `$rp-coral-link` …) go away.
- [ ] 5. E-mails (inline colours) and the apps' native accent, with the next app version.
- [ ] 6. A test that fails on a new hand-typed red or grey, like `CssCustomPropertyPrefixTest`.

Not touched: the logo, artwork and badges, brand colours of other companies (Google, Facebook), `$danger`, stage displays and
the picture editor, printed sheets.
