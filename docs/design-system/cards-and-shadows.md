# Cards, grey tiles and shadows

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The One Box Rule", "The Lift Rule". Why: [decisions](decisions/icons-colours-words.md#colours).

## Cards

- One look everywhere: white, 14 px corners, the soft dark blue double shadow `$shadow-card`, no line around it
- Bootstrap's `.card` is that card (`assets/styles/components/_card.scss`); the helpers `.shadow`, `.shadow-sm`, `.shadow-lg` on it
  change nothing, so a card is just `class="card"` (`CardFrameGuardTest`). A box that cannot be a `.card` takes `@include white-card`
- Where a card has to stand out ("Today in the community" and the three feature cards on the guests'
  home): `@include white-card-big`, 16 px corners and `$shadow-card-big`. In a scroll area it needs ~40 px below
- A scroll area around cards clips their shadow: leave ~14 px of padding and take it back with a negative margin
  (`.ev-rail`, `.hf-rail`)
- Thin grey lines only between its own parts (`.card-header`, `.card-footer`, a list inside)
- A list that stands on its own is one card with lines between its rows: `class="card list-group list-group-flush"`
- Help inside a card or a form is a grey tile: `class="grey-tile"` (`$gray-200`, 10 px corners, flat)
- Things that belong together and an example are grey tiles too, never one inside another. One thing and a plain explanation have no box
  and no indent
- No coloured frames and no tinted ground on a card; `CardFrameGuardTest` holds the exceptions with their reason
- Never the black `$box-shadow*` on a new card
- `bg-light` is white here: never use it for a grey ground
- No cards in cards: a `.card` inside a `.card` and a `.card.bg-light` lie flat with a thin line
- A coloured frame (`.border-danger`, `.border-warning` …) only where the colour says something, never as decoration
- Windows, menus, notices and the organisers' option cards are not cards and keep their own look
- Settings groups (`.ns-group`) are cards on the web only; in the apps they follow the platform's own list

## Glow

Only the picture of a big moment has one: the picture itself, blurred behind it, over a faint dark blue shadow so a white box stands out
too. Never around the card, never in a small row; no picture, no glow. The light never lies under words: it has faded out before the
first line below or beside the picture.

## Shadows, rings and bars

All in `assets/styles/_variables.scss`. Take the name that says what the thing is, not the one that looks close; nothing fits:
ask before typing a new value. Always our dark blue; black only under the dark message and round a flag.

| What it is | Name |
|---|---|
| A white card; one that has to stand out | `$shadow-card`; `$shadow-card-big` |
| A window, a sheet from the bottom, the list behind ⋯ | `$shadow-window`, `$shadow-sheet`, `$shadow-action-list` |
| The floating message, dark | `$shadow-floating` |
| A white pill that floats over the page; under the mouse | `$shadow-pill`; `$shadow-pill-hover` |
| A puzzle's picture in a row; a round button on a picture | `$shadow-picture`; `$shadow-disc` |
| The one big picture of a page: a result's, the picture editor's | `$shadow-picture-big` |
| The dark cards of the month and of Puzzled | `$shadow-recap` |
| The gap round a face or a picture that lies on another | `$ring-white` |
| The thin edge of a flag; the class `shadow-custom` has it | `$ring-flag` |
| Chosen: always one coral line, 2 px, no glow. Inside; with the lift of a switch's plate | `$line-chosen`; `$shadow-chosen` |
| Chosen and with a grey edge of its own: the edge turns coral, 1 px more inside, so nothing moves | `@include line-chosen` |
| A chosen colour or picture: a white gap before the line | `$ring-chosen` |
| Today in a calendar: its number white in a coral circle, never the line (today is not chosen) | `@include today-number` |
| A quiet grey edge inside a tile or a chip | `$line-inside` |
| The bar at the side of a row: this is you, or next | `$bar-coral` |

## Lists on a phone

"The Edge to Edge Rule". The rows and the lines between them reach both edges, the content stands 10 px from them, a small disc on a
picture may hang out into that room. In code: the mixin `list-edge-to-edge` (`assets/styles/_mixins.scss`; the gap is its `$gap`), never
margins of a list's own.
