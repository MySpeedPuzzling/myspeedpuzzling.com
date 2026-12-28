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
| Green words and small ticks on a light ground (`.text-success` is this colour) | #17714a | `$success-ink` |
| The green button that starts something (your own stopwatch) or says yes (the moderators' pages): the mixin `green-button`, its white word 4.6:1 | #1a8558 | `$success-button` |
| The red button that stops something (your own stopwatch), solid buttons that delete on the event pages, their frames, 5.6:1 | #c8213f | `$danger-button` |
| Green fills, big numbers, charts | #42d697 | `$success` |
| Titles, names, times: the one dark colour (Jan, 2026-12-25; no more #111 or #222) | #2b3445 | `$ink` (`$gray-900`) |
| Something got worse ("▼ 3"), always with an arrow, a sign or the word | #a8393b | `$numbers-down` |
| Grey words: the second line, notes, numbers beside a title (Jan, 2026-12-25). Not yet on the online event's pages and displays; the embedded table keeps its grey | #5b6478 | `$text-soft`, `.text-muted` |
| Icons, ⋯, marks, lines, what is switched off; an icon in a line of words has the colour of the line. Never words (`PaleGreyWordsGuardTest`) | #7d879c | `$quiet` (`$gray-600`) |

`$primary-ink` is #c7393b and not the more frequent #d63c42, because it is readable on white (5.15:1), grey (4.72) and pale
coral (4.56); #d63c42 only on white.

The moderators' pages (`/admin` and the moderators' guide) still have Bootstrap's labels, notices and buttons. `_moderators.scss`
gives those the dark colours of this table, for the class `moderators-page` that `base.html.twig` puts on their `<main>`: a new
page there has it by its route's name, and no other page changes. White on coral stays there as everywhere.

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

Not touched: the logo, artwork and badges, other companies' colours, `$danger`, stage displays, the pictures people make and
save (`assets/result_picture/`; the panel around them has the shared coral since 2026-12-25 and the shared greys since 2026-12-27), printed sheets.

## Before you delete a class

A class that no file contains as a whole word can still be in use: many names are put together from a beginning and a value.
`bg-purple` stands nowhere, but the Library page writes `bg-` and the list's colour (`puzzle_library/_list_tile.html.twig`).

1. Search the templates, `assets/` and `src/` for the whole name **and** for every shorter beginning followed by `{{`, `${`,
   `' ~`, `' .` or `' +`. The cut need not be after a hyphen: `cmp-matrix-r{{ n }}`.
2. Search the same way for a class that is surely in use and only ever joined (`cmp-matrix-r3`). Not found = the search is wrong.
3. Then look at the values: `text-` plus a tone is only ever a Bootstrap colour, `bg-` is not.

Beginnings that were joined on 2026-12-24 (search again, this list ages; the live screens' `online-…`, `msp-…`, `as-…` too):

`alert-`, `badge-skill-`, `bg-`, `bracket-round-`, `bracket-status-`, `btn-`,
`btn-outline-`, `cmp-avatar--`, `cmp-dot--`, `cmp-duel__side--`, `cmp-gap--`, `cmp-key-`, `cmp-matrix-r`, `cmp-ring-`,
`cmp-swatch-`, `collection-tile-`, `community-fact-`, `community-header-`, `community-today--`, `compete-puzzle--`,
`cover-wall--`, `dr-tier-`, `ev-cal-day-`, `ev-cal-grid-`, `ev-cal-name-`, `ev-cal-run-`, `ev-leaf-`, `ev-org-card-next-`,
`ev-round-`, `ev-series-next-`, `ev-your-event-`, `gift-voucher-status--`, `gift-voucher-swatch--`, `has-marker-`,
`ins-dot--`, `ins-kind--`, `ins-moves__list--`, `ins-pace__bar--`, `ins-stag--`, `ins-strip--`, `lb-avatar-`, `lb-tint-`,
`lb-value-`, `lg-grid-wrap--`, `live-refresh-status-`, `lpp-status--`, `lpp-tint-`, `lu-avatar--`, `medal-rarity-`,
`members-glass--`, `members-preview--`, `membership-status-icon--`, `mng-notice--`, `mng-pill--` (the online pages only), `mng-ready--`,
`msp-photo-viewer-`, `nothing-here--`, `ns-body-`, `ns-row-`, `ntf-icon-`, `numbers__grid--`, `one-thing--`,
`popular-chip-`, `popular-rows-`, `popular-strip-`, `progress-bar-skill-`,
`progression-hub-icon-`, `pz-style--`, `range-bar__zone--`, `result-photos-public-`, `result-pill-`, `rp-beyond-`,
`rp-more-`, `rp-print--`, `rpe-type--`, `sheet-…-`, `social-identity-badge-`, `text-`, `text-skill-`, `tier-`,
`xp-avatar-ring-`, `xp-level-band-`
