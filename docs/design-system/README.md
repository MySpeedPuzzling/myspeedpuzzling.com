# MySpeedPuzzling Design System

Visual identity and style reference for MySpeedPuzzling.com.

> **The rules for screens live in [`DESIGN.md`](../../DESIGN.md)** (colours, type, corners, shadows, components, do's and
> don'ts) and the product facts in [`PRODUCT.md`](../../PRODUCT.md). **Why** it looks like that, and what was
> turned down: [decisions.md](decisions.md). Where this page differs, `DESIGN.md` wins. This page
> stays for the logo, the mood and the artwork. One coral: [colour-unification.md](colour-unification.md). How we
> work with the design tool: [impeccable.md](impeccable.md).

## Color Palette

### Brand Colors

| Name | Hex | CSS Variable | Usage |
|------|-----|-------------|-------|
| **Primary (Coral-salmon)** | `#fe696a` | `$primary` | Buttons, badges, active navigation, CTA elements |
| **Accent (Indigo)** | `#4e54c8` | `$accent` | List markers, secondary interactive elements |
| **Info (Sky blue)** | `#69b3fe` | `$info` | Informational badges, secondary accents |
| **Success (Soft green)** | `#42d697` | `$success` | Success states, positive indicators |
| **Warning (Soft orange)** | `#fea569` | `$warning` | Warning states |
| **Danger (Pink-red)** | `#f34770` | `$danger` | Error states, destructive actions |

The user-facing brand color used in marketing and social is `#EC726F`, which is very close to the CSS primary `#fe696a`. Both are coral-salmon tones.

### Neutrals

| Name | Hex | CSS Variable | Usage |
|------|-----|-------------|-------|
| White | `#ffffff` | `$white` | Page background, card backgrounds |
| Gray 100 | `#f6f9fc` | `$gray-100` | Subtle background tints |
| Gray 200 | `#f3f5f9` | `$gray-200` / `$secondary` | Secondary backgrounds, section fills |
| Gray 300 | `#e3e9ef` | `$gray-300` / `$border-color` | Borders, dividers |
| Gray 400 | `#dae1e7` | `$gray-400` | Disabled borders |
| Gray 500 | `#aeb4be` | `$gray-500` | Decoration only, too pale for words. Grey words, also the ones inside an empty field: `$text-soft` |
| Gray 600 | `#7d879c` | `$gray-600` | Icons, ⋯, marks, lines, what is switched off. Never words |
| Gray 700 | `#4b566b` | `$gray-700` / `$body-color` | Body text |
| Gray 800 | `#373f50` | `$gray-800` / `$dark` / `$headings-color` | Headings, emphasis text |
| Gray 900 | `#2b3445` | `$gray-900` | Strongest contrast, near-black |

### Color Personality

The palette is **warm and approachable**. The coral-salmon primary avoids the aggressiveness of pure red while maintaining energy and sportiness. The blue-gray neutrals keep things professional without being cold. Overall the colors say: "competitive but friendly community".

## Typography

### Font

**Rubik** (Google Fonts) with weights 300, 400, 500, 700. Rubik is a rounded, geometric sans-serif that reinforces the friendly, approachable brand personality.

```
font-family: 'Rubik', sans-serif;
font-display: optional; // No FOUT - invisible text until font loads, falls back if slow
```

### Scale

| Element | Size | Weight |
|---------|------|--------|
| H1 | 2.5rem (40px) | 500 |
| H2 | 2rem (32px) | 500 |
| H3 | 1.75rem (28px) | 500 |
| H4 | 1.5rem (24px) | 500 |
| H5 | 1.25rem (20px) | 500 |
| H6 | 1.0625rem (17px) | 500 |
| Body | 1rem (16px) | 400 |
| Body medium | 0.9375rem (15px) | 400 |
| Small | 0.875rem (14px) | 400 |
| Extra small | 0.75rem (12px) | 400 |

### Text Colors

- **Headings**: `#373f50` (gray-800) - dark blue-gray, strong but not black
- **Body text**: `#4b566b` (gray-700) - softer blue-gray for comfortable reading
- **Links**: `#c7393b` (`$link-color`, `coral-ink`), underlined in running text, darker under the mouse (`DESIGN.md` "The Link Rule")
- **Captions/secondary**: `#5b6478` (`$text-soft`, `.text-muted`)

## Spacing & Layout

### Grid

- Bootstrap 5 grid with custom breakpoints
- Max container width: 1260px at xl breakpoint
- Gutter: 1.875rem (30px)
- Base spacer: 1rem with multipliers (0.25, 0.5, 1, 1.5, 3)

### Breakpoints

| Name | Width |
|------|-------|
| xs | 0 |
| sm | 500px |
| md | 768px |
| lg | 992px |
| xl | 1280px |
| xxl | 1400px |

## Components

### Navbar

- Fixed to top of page
- **Frosted glass effect**: `backdrop-filter: blur(10px)` on semi-transparent white `rgba(255,255,255,.66)`
- Content padding accounts for ~101px navbar height
- Navigation icons are thin-line style with labels below
- Active nav item highlighted in coral primary color
- Right side: Search, Sign in, Add, notification bell with badge count

### Cards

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
- No coloured frames and no tinted ground on a card; `CardFrameGuardTest` holds the exceptions with their reason
- Never the black `$box-shadow*` on a new card
- `bg-light` is white here: never use it for a grey ground
- No cards in cards: a `.card` inside a `.card` and a `.card.bg-light` lie flat with a thin line
- A coloured frame (`.border-danger`, `.border-warning` …) only where the colour says something, never as decoration
- Windows, menus, notices and the organisers' option cards are not cards and keep their own look
- Settings groups (`.ns-group`) are cards on the web only; in the apps they follow the platform's own list

### A page's title

`templates/_page_head.html.twig` builds the name and everything beside it; its inputs are in its head comment.

- `beside`: the one more button that may stand in the title's own line on a phone
- `facts`: the line under the name (`.facts-line`). Where it wraps, no dot is left alone
- The sentence or two under the name is `class="page-intro"`, never Bootstrap's `.lead`

### Folds

`templates/_fold.html.twig` builds every line that opens; its inputs are in its head comment. Several in a row stand in a
`.fold-list`.

- **How wide:** a page of questions is one column of 720 px in the middle, its name on one line and the button below it
  (`.fold-page`). Questions on a wide page are 720 px under their title (`.fold-list--column`), beside a side column they fill their
  own. Rows and cards inside a fold take the whole width (`wide`)
- **What stands in the line:** how much is in it, quiet before the arrow (`count`); labels before the count (block `state`), on a phone
  both on a line under the title
- **A whole card that folds** (`card`): what it sums up is seen while closed, quiet words (`note`) or a bar (block `under`)
- **"Tell me more"** inside a text (`more`; `less` = "Less" while it is open) is as large as the text it belongs to: `fs-sm` on it in small
  text
- A menu, a form and "Show 7 more" are not folds. They stand in `FoldGuardTest` with a reason

### The keyboard's ring

Links, buttons and folds have it by themselves (`assets/styles/components/_buttons.scss`). A part that needs it elsewhere takes
`@include focus-ring` (`$inside: true` where it would be cut off) or `focus-ring-white` for what can stand on coral or on a photo
(`_mixins.scss`), in `:focus-visible` only. It is a real `outline`, so nothing moves and it stays in the high contrast colours of
Windows. It follows the part's own corners, 4 px where the part has none.

### A sheet from the bottom

A Bootstrap window comes from the bottom on a phone by itself (`_window.scss`). A sheet of another kind (the filters, the list
behind ⋯, a player's card, the scanner's sheets) says in its own file when it is open:

```scss
@include sheet-behind-the-menu('.players-card-layer.is-sheet:not([hidden])');
```

Then the strip behind the iPhone app's glass menu is white with it. `BottomSheetEdgeTest` fails for a new sheet without it. How it
works: `docs/features/mobile-apps/native-chrome.md` "Glass tab bar". It reaches no `<dialog>`: the browser puts that above
everything, so a sheet from the bottom is better no `<dialog>`. Where it has to be one (a window over a form or over another
window: the add form's "My fields"), `<dialog class="modal">` with `.modal-dialog` > `.modal-content` inside is the same window as
the others, and the strip stands in it: `{% if is_ios() %}<div class="bottom-edge" aria-hidden="true"></div>{% endif %}` as its
last child. A script that builds one takes the title, the end and that strip from `assets/window_html.js`. `long: true`
is for a long list or text: wide on a computer, almost the whole height of a phone, the whole screen in the Android app.

### Shadows, rings and bars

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

### Buttons

- **Shape**: fully round (`$btn-border-radius: 1.75rem` in `_user-variables.scss`: a pill in every size up to 56 px high, large
  corners when a long label wraps to two lines), words in weight 500
- **Primary (filled)**: Coral-salmon `#fe696a` background, white text
- **The second button** (`.btn-outline-primary`): white, a grey line (`$edge`), dark words, a coral icon, no shadow. Under the
  mouse, pressed or chosen it is filled with the coral and its icon takes the colour of the words; while its list is open it stays white. The coral icon must be
  a direct child of the button. A page with a darker coral of its own sets `--btn-icon` on its root (events, organiser)
- **`.btn-outline-secondary`**: the same button without coral - the icon has the words' colour, the filling is grey. Side by side
  the two weigh the same, so a row that needs a leader needs one `.btn-primary`
- **Only an icon**: add `.btn-icon` - a circle of 44 px (48 px in the Android app; `.btn-sm` and `.btn-xs` as high as the
  buttons beside them). `.btn-icon-until-sm` / `-until-xl`: a circle only below that width, where the word is hidden;
  `.btn-icon-md-until-xxl`: only between the two
- **Plain words** (`.btn.btn-quiet`): the way out that changes nothing ("Not now", "Keep", "Cancel" under the main button),
  "Select all", and "Back to top" with its arrow under a long list. "Cancel" beside another button is `.btn-outline-secondary`.
  In a form both are the `cancel` of `form/_end.html.twig`. What leads to another page ("How the import works") is a link,
  never this
- **A word that does something** (`.link-button`, on an `<a>` or a `<button>`): inside a sentence or a line, it looks like every
  link. `.link-button--quiet`: dark and underlined, what can be done in a row but need not be ("Withdraw", "Not this person")
- **A small button to touch** (`.btn-hit` beside `.btn-sm` / `.btn-xs`): 44 px to hit (48 px in the Android app) around what is
  drawn smaller. The two classes above have it already
- **A row of such buttons that can wrap** (`.btn-hit-row` around them): its lines stand just far enough apart (9 px, 13 px in the
  Android app) that no two hit areas overlap
- **Two parts in a button's words** (`.btn-facts` around two spans, "Continue to payment · €6.00 / month"): the style draws the dot
  between them, and none when they stand on two lines
- **Joined to a field** (`.input-group`): the button keeps the field's corners. A `.btn-group` is round at its two ends only
- **Android app**: buttons are 48 px high (`html.platform-android`, written by the server)
- **The page of an online round and its stage** (`.compete`, `.online-stage`, `.online-stage-leave`): round corners only. Size,
  padding, weight, place and colours stay as walked, also in the Android app (`$btn-kept` in `components/_buttons.scss`)
- No heavy shadows on buttons

### One of a few (the switch)

A small set of choices where exactly one is on (This week / This month / All time). **One template,
`templates/_seg_switch.html.twig`** (inputs in its head comment), one stylesheet, `assets/styles/_seg-switch.scss`; no page
writes this markup or a look of its own. It carries what the page needs: links, buttons, radio buttons or tabs, counts, hooks.

- **Web and iPhone app**: a grey round track, the chosen one a white plate with a coral edge (`$shadow-chosen`)
- **Android app**: separate segments with a small gap, the chosen one round, tinted, with the same edge
- **Icon above the word** where it pictures the thing: `icon` for our own set (`one`, `pair`, `team`, `time`, `relax`, `list`);
  the stylesheet makes the chosen one solid red, `icon_look` is the look of the others (plain line, or `off` = soft filling);
  `glyph` for a Bootstrap icon our set has no drawing of. All parts are equally wide. Time periods have none.
- An option with nothing in it is dimmed; its count stays readable as 0. `waiting` = how many wait for you behind it, white on
  coral like in the tabs
- On a phone it takes the whole line, `fit: true` keeps it as wide as its words. `wide: true` (the add and edit form)
  takes the whole line on a computer too. Words wrap when they must, they are never cut.
- The look follows what a screen reader is told (`aria-current`, `aria-pressed`, `aria-checked`, `aria-selected`,
  a checked radio), so a
  controller changes the attribute and nothing else
- `icons_only: true` writes no words (said to a screen reader, shown under a mouse): the small switch of a part's look in
  its head, like the two charts on the puzzle page. A `glyph` with a colon is a drawing of `assets/icons`

### Badges & Pills

- **Competition badges**: Coral-salmon background, white text, rounded pill shape, small diamond/heart icon prefix (e.g., "WJPC 2024", "Australia National 2024")
- **Status badges**: a thin grey line for a fact, a coral line for what is about you, solid coral for "New" ([labels.md](labels.md)).
  Only a result's "1st try" (blue) and Unboxed (orange) keep a colour ([result-badges.md](../features/result-badges.md))
- **"New" badge**: Coral pill on navigation items (e.g., Marketplace)
- **Notification count**: Small circular coral badge on bell icon

### Tables

Facts and numbers stand in the **small table** (`assets/styles/_small-table.scss`), in a `small-table-card` or inside a card:

- A quiet grey line of column names (12 px), thin lines between the rows, the first column the strongest. No stripes, no
  colour under the mouse, no coloured head (`SmallTableGuardTest`).
- `small-table-numbers`: everything after the first column on the right, digits of one width.
- `small-table-folds`: more columns than a phone has room for. In a narrow card the first two stay, the others follow under
  them as "Half of all solves 2h 36min – 4h 14min", the name from the cell's `data-label` (empty: that cell is left out there). It
  stays one table, so a screen reader hears every cell once: `role` on the table, its row groups, rows, heads and cells, because
  the folded ones give up their table boxes. Four short columns still fit a 320 px phone without it.
- `small-table-tight` for many short lines, `small-table-lit` on the row the page is about.
- A table that ranks: the number it is ranked by is the strongest one, `small-table-ranked-by` on each of its cells (the wins in
  Compare's league table). The column's name stays as quiet as the others.
- Nothing scrolls sideways. On a phone the card runs from edge to edge.
- **What happened** (what a player lent and sold) is no comparison: below 992 px rows that say it as a sentence ("Lent to Noah",
  the day at the right), from there the small table, people in the shared person line (`_history_row`, `_history_person`,
  `_history_puzzle`, `_history_when`; `assets/styles/_history.scss`).
- A sample of a spreadsheet (import guide, results import) slides sideways inside its card: it shows how the file looks.
- The other exception is My data on a computer: one's own data in many columns slides sideways inside its card. The row of column
  names stays at the top; the first column slides away with the others.

- **Rows for what happened, without a picture** (a sign-in, a decision): `happened-rows` in a `small-table-card` where the table has
  no room - what and when on the first line, the rest in quiet lines under it (`assets/styles/_happened-rows.scss`, Recent
  account activity). The table takes over from the width at which its columns fit.
- **Tables that keep a look of their own, on purpose:**
  - What stands on other people's sites: the embeds of a standing and of a league. The same templates take `calm: true` from our own
    pages (`standing/_public_table`, `league/_tables`, `assets/styles/_league-calm.scss`); without it nothing changes there.
  - Tables one works in: the results desk's entry table, the league's puzzle plan. They are forms with fixed heads and keys.
  - Compare: its own matrix with a pinned column, the same person in the same colour everywhere.
  - Online timing's accuracy page: it belongs to the pages of the online studio.
  - Print pages: paper has no hover and no phone.
  - A chart's table for screen readers: nobody sees it.

Who solved it and how fast is the list of times (`docs/features/list-of-times.md`).

### Tabs

- Clean underline style tabs
- Active tab: dark words with a 3 px coral line under them
- Inactive: gray text, no underline
- No icons. Solo / Pair / Team with icons is the switch above ("One of a few")

### Filter/Piece Count Chips

- Round pills with a thin line for piece count filters (e.g., "All", "500", "1000"); 8 px corners in the Android app
- Active pill: pale coral ground, a coral line, dark words
- Inactive: white, a grey line, dark words. All of it: [filters.md](filters.md)

### Dropdown/Sort Controls

- Outline style with dark words and small dropdown arrow
- Consistent with the outline button aesthetic

## Logo

### Description

A **stopwatch merged with a jigsaw puzzle piece** - the two core concepts of speed puzzling unified into one mark.

### Visual Characteristics

- **Style**: Semi-flat line illustration with soft color fills
- **Outlines**: Consistent ~2px dark navy blue strokes (`#2b3445`)
- **Fills**: Soft gradient washes - coral-salmon, sky blue, lavender-purple, teal-aqua
- **Clock face**: White to light blue subtle gradient
- **Speed lines**: Horizontal dashes on the left side suggesting motion
- **Geometry**: Rounded and friendly, no sharp or aggressive angles
- **Background**: Transparent (PNG)

### Color Breakdown in Logo

- Coral-salmon pink (`#EC726F`) - warm accent shapes
- Sky blue - cool accent shapes
- Lavender-purple - depth accents on puzzle piece
- Dark navy (`#2b3445`) - all outlines and clock hands
- White/light blue - clock face
- Teal-aqua - small decorative accents

## Overall Aesthetic

### Mood

**Competitive but welcoming.** The site serves a community of speed puzzling enthusiasts - from casual hobbyists to world championship competitors. The design balances:

- **Sporty energy** (coral color, speed lines, timers, leaderboards) with **warmth** (rounded fonts, soft colors, no harsh contrasts)
- **Data-rich content** (times, rankings, statistics, PPM scores) with **clean readability** (generous spacing, clear hierarchy, subtle cards)
- **Community feel** (player names with country flags, puzzle images, completion counts) with **professional polish** (consistent components, frosted glass navbar, soft shadows)

### Design Principles

1. **Light and airy** - White-dominant with coral accents, never dark or heavy
2. **Rounded and friendly** - Rubik font, rounded corners, soft shadows, no sharp edges
3. **Information-dense but not cluttered** - Good use of hierarchy, spacing, and progressive disclosure
4. **Consistent coral accent** - The coral-salmon color ties everything together as the single brand color that appears in buttons, links, badges, and the logo
5. **Photography as content** - Puzzle box images are the main visual content; UI chrome stays minimal and lets the colorful puzzle images shine

### What the Design is NOT

- Not dark/moody (no dark mode, no heavy backgrounds)
- Not minimalist to the point of being sparse (it's information-rich)
- Not corporate/enterprise (it's a community hobby platform)
- Not childish despite the playful subject (clean, professional execution)
- Not gradient-heavy or neon (colors are soft and muted)
