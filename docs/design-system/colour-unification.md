# One coral: unifying the colours

Jan, 2026-12-22: "it must be unified, nothing is worse than have different colors (as we have already now)". The same day he
compared today's look with two higher-contrast versions on real pages and kept **today's look**: white on coral, coral links.
"Definitely I do not like dark text on coral background." Do not propose either again.

So this is a clean-up, not a new look: what is coral stays coral, and the many hand-made shades become one.

## Where we are (counted 2026-12-22 in `assets/` and `templates/`, hex values typed by hand)

- 78 different reds, 315 uses. About ten do one job, "a darker coral" (#d63c42 35x, #c7393b 17x, #c9393f 11x, #c0353b,
  #d23a3e, #b8323a ...).
- 44 different mid greys, 214 uses, most of them "secondary text".

## The target

| Job | Colour | Sass |
|---|---|---|
| Buttons (white label), links, outlines, selected state, icons, tints, charts | #fe696a | `$primary` |
| Small coral text on a tint | #c7393b | `$primary-ink` |
| The solid fill of an icon that is on, nothing else | #ee5253 | see `icons.md` |
| Secondary text in new parts | #5b6478 | `$text-soft` |
| Secondary text on pages not moved yet, ⋯, placeholders | #7d879c | `$gray-600` |

`$primary-ink` is #c7393b and not the more frequent #d63c42, because it is readable on white (5.15:1), grey (4.72) and pale
coral (4.56); #d63c42 only on white.

## Steps

Each step is one PR with before / after pictures at 390 and 1280 px.

- [x] 0. The two names exist in `_variables.scss`.
- [ ] 1. The hand-made corals file by file, most used first: a button or link goes to `$primary`, small text on a tint to
      `$primary-ink`. The local names (`$ins-primary-ink`, `$pfg-coral-ink`, `$membership-coral-ink`, `$rp-coral-link` ...) go.
- [ ] 2. The hand-made greys the same way.
- [ ] 3. E-mails (inline colours).
- [x] 4. `HandTypedColourGuardTest`: a new hand-typed colour fails. Files not cleaned yet stand there with their number of
      typed colours, which nobody raises; colours that belong to one file alone stand there with a reason.
- [x] 5. Every typed value that equals a shared colour uses its name in the site's styles (the compiled CSS did not change).
      Left: the live screens, templates and scripts.

Not touched: the logo, artwork and badges, other companies' colours, `$danger`, stage displays, the picture editor, printed
sheets.
