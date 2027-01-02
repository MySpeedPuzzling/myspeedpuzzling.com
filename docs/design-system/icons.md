# Our own icon set

111 icons drawn for MySpeedPuzzling, picked by Jan on 2026-12-23 and 2026-12-25. **One icon has one meaning everywhere**, and the
word stays next to it except for the few everybody knows. As built: the drawings are in `src/Value/OwnIcons.php`, the Twig function
in `OwnIconTwigExtension`, the colours in `assets/styles/_own-icons.scss`. The player card, the marketplace cards and the
puzzle rows use the set already; the other pages move to it one meaning at a time, and `OwnIconMeaningsTest` keeps a finished
meaning from getting its old glyph back. The old icon font (`ci-…`) goes away: the same test counts it per file, and only fewer pass.
Bootstrap Icons stay for what has no drawing here (scan, filters, sort, close, more,
share, delete, settings, report, warning, the plain tick and arrows).

## Print an icon

```twig
{{ own_icon('photo') }}                                  {# line: only tells you something #}
{{ own_icon('brand', 'off', 'me-1') }}                   {# soft coral: choose it or open it #}
{{ own_icon('solved', solved ? 'on' : 'off', 'bi me-1') }}
{{ own_icon('wish', wished ? 'on' : 'off', 'own-icon--empty') }}   {# a heart or star without a word #}
```

| Look | Shows | For |
|---|---|---|
| `line` (when left out) | a plain line in the text's colour, no filling | facts, controls |
| `off` | the same line over a soft coral filling (`$icon-soft`, 28 %) | something to choose or open |
| `on` | solid red (`$icon-on`, #ee5253), the lines on it white | chosen, or yours |

- It prints an `<i>` with a 1em SVG and stands exactly where a Bootstrap Icons glyph stood, sized by `font-size`. When it replaces a
  glyph, hand it the glyph's classes without `bi-…` and keep `bi`: the page's own `.bi` rules go on applying, and the drawing is
  as large as the glyph was (1.25em in the place of 1em, `_own-icons.scss`), so nothing around it moves. A new component
  that sets its own size leaves `bi` out.
- Large letters: the drawing grows with the words, also in the Android app (`ex`, not `em`); in a round button it takes at most 60 % of
  the circle (`_own-icons.scss`). The `<i>` itself is never
  narrower than its drawing or glyph then (one rule for `.bi` and `.own-icon`): a page may go on giving it a place of `1em`, which
  does not grow in the Android app. A box of fixed width **around** it says `min-width: max-content` for large letters itself. So does a
  grid column (`max-content` in place of `18px`), or the drawing stands on the words (the lock on the members' glass). A coloured square that
  stays as it is keeps its drawing at 60 % as well (`.library-mark`).
  One exception on purpose: the Bootstrap glyphs in the apps' menu under the page keep their size, the room there belongs to the
  words (`_side-menu.scss`).
- What stays in px with large letters on purpose: counts on the messages and the bell, "+3" on photos, initials in a small face, the
  signs in a picture's corner, the tick of a solved puzzle in its box's tile, the star of a required field. They stand in small
  shapes that do not grow, and would run out of them.
- Beside a word in a text or a button it has `me-1` and no blank behind it: `{{ own_icon('edit', 'line', 'bi me-1') }}{{ … }}`, or
  `-}}` at the end of a line. The gap is the same everywhere (`_own-icons.scss`); a flex part with its own `gap` needs no `me-1`.
- It is decoration (`aria-hidden`). An icon without a word needs its name on the button around it (`aria-label`) or as
  `visually-hidden` text, and "on" also needs a sign for screen readers (`aria-pressed`, `aria-current`).
- A heart or a star **without a word** is empty when off: add `own-icon--empty` in both states. The streak flame is
  `line` until the player has puzzled today, then `on` (with `own-icon--empty` if a script may switch it back).
- On **inside a filled button** (coral, red, dark) a heart or a star is solid in the button's own colour:
  `own_icon('fav', 'line', 'bi own-icon--solid')`. The state never hangs on the button's fill alone.
- "On" always has a second sign: a tick, an edge, a changed word. The icon is 24 px where it is what you recognise, so it helps people
  with poor sight.
- An unknown name or look throws. Write names as literals (a condition or a map of literals is fine): `OwnIconNamesTest`
  then checks them without rendering the page.
- A name that comes in a variable (a list of tiles, an enum of PHP) goes through `_icon_named.html.twig`: a bare name is one of
  these icons, `bi-…` / `ci-…` a glyph whose meaning has not moved yet. The test also reads the lists (`icon: 'place'`).
- "On" is only for the first group below; the others were drawn to be `off` or `line`, and some lose a detail in red.
- The line and its colour are in the SVG, the coral and the red come with `app.css`. A page that does not load it shows the
  plain line, or imports `own-icons` after the theme's variables. Not for e-mails.

- **The plus** of live results, online rounds, the overview of results, displays and the stopwatch is still a glyph:
  those pages change after 28 February. So does the eye in the line under a countdown on the round's stopwatch page
  (`competition_toolkit/_stopwatch_reveal.html.twig`: `public` / `hidden`).
- **The language** at the foot of the page and **the messages** at its top keep the old signs on the pages of online events until then
  (`links_as_before`). Check-in in the organisers' menus and the team in a standing's table, which its embeds print, wait too.
- **No drawing of ours:** a link (`bi-link-45deg`), the whole world (`bi-globe2`, never for a language).

## Switch an icon in a script

The markup is the same in every look, so a script toggles one class on the `<i>` and never swaps the SVG:

```js
button.querySelector('.own-icon').classList.toggle('own-icon--on', isOn);
```

An icon printed as `off` or `on` goes back to soft coral, one printed as `line` or with `own-icon--empty` to the empty line.

A controller that builds its own rows clones an icon the page printed - there is no second copy of the drawings in JavaScript:

```twig
<template data-my-list-target="favoriteIcon">{{ own_icon('fav', 'on', 'bi me-1') }}</template>
```
```js
if (this.hasFavoriteIconTarget) row.prepend(this.favoriteIconTarget.content.cloneNode(true));
```

An icon that scripts of many pages need (`plus`, `several`) is printed once for all pages, as `<template data-own-icon="plus">` in `base.html.twig`:
`ownIconHtml('plus', 'me-1')` or `ownIcon('plus')` of `assets/own_icon.js` clones it.

The words for a screen reader stand in the same `<template>`. Without the template (a page from the cache of an older version) the
row has no icon and still works. `OwnIconScriptTemplatesTest` keeps scripts and pages together.

## The dictionary

`OwnIconNamesTest` keeps this list and the drawings the same. A new icon starts with a row here; a new meaning never borrows
an icon that has one.

### Can be switched on

| Name | The one meaning |
|---|---|
| `pieces` | number of pieces |
| `difficulty` | difficulty: as a filter and in a list of what there is (a chosen level shows its own level icon) |
| `brand` | brand |
| `artist` | artist |
| `condition` | condition of the puzzle |
| `offer` | for sale, marketplace |
| `price` | price |
| `ship` | ships to me |
| `country` | country (a chosen one shows its flag) |
| `solved` | **I** solved it - never a count, never "saved" |
| `list` | collection, library |
| `wish` | wishlist, nothing else (a player may still pick a heart as the picture of an own collection) |
| `fav` | favourite player, nothing else (a seller's rating keeps its yellow star with a number) |
| `first` | 1st try |
| `firstsmall` | the same in the calendar's yellow pill (10 - 13 px): one ring less, stronger lines |
| `unboxed` | Unboxed: solved without the picture on the box |
| `relax` | Relax |
| `time` | time, stopwatch: how long; getting faster and the time between two people |
| `period` | period, history: when |
| `place` | place, fastest time, leaderboards - how far behind it is `crown` |
| `one` | one person: solo, Me |
| `pair` | pair |
| `team` | team, community |
| `photo` | photo; the picture on the front of a gallery |
| `event` | event, competition (never the cup; a plain calendar, `cal`, is a date) |
| `compare` | compare |
| `thumb` | helpful, karma; for now also what somebody is good at (partner finder), waits for Jan |
| `hidden` | hidden, private, secret - a private **player** in place of a photo is `private` |
| `streak` | streak, nothing else |

### Lead somewhere: soft coral, or a line as a fact

| Name | The one meaning |
|---|---|
| `puzzle` | puzzle, puzzles (the same piece as `_puzzle_icon.html.twig`) |
| `box` | your box, your copy |
| `home` | Home |
| `chat` | messages between players |
| `comment` | comment, question |
| `mail` | e-mail |
| `tip` | tip, idea |
| `gallery` | gallery |
| `video` | live video, the camera on or off - never something recorded |
| `recording` | a recorded video to watch: a time-lapse, a solve filmed in advance |
| `saved` | reserved |
| `stats` | statistics |
| `medal` | achievements, milestones and first times |
| `pin` | in person, a place on the map |
| `online` | online |
| `cal` | calendar |
| `year` | the year in review (Puzzled) |
| `xp` | the XP history page - XP itself has no icon, only the letters |
| `world` | worldwide and the world championship (WJPC), never the language |
| `data` | My data, my own fields; a sheet of a file (the import's lists) |
| `import` | import |
| `export` | export |
| `pplus` | partner finder |
| `gift` | referrals |
| `steps` | how progress works |
| `sign` | getting started |
| `book` | guides, documentation |
| `faq` | FAQ |
| `help` | help; a question that waits for your answer |
| `lang` | choosing the language, never a flag and never the globe (`world`). In the computer's top bar on every page, those of online events too |
| `info` | about, information |
| `shield` | moderation: the team's menu at the top of the page and what is in it. Not "What we ask of you" in the moderators' guide, right above "Your tools": there it would stand for two things |
| `security` | sign-in settings: the password, the key to the account |
| `token` | an access token for the API: a key on a card |
| `wrench` | improve puzzles |
| `insights` | Insights, a predicted time and why; a player's skill |
| `next` | What next? |
| `code` | developers |
| `default` | the list new puzzles go to |
| `unlisted` | my puzzles that are not in our catalogue; closes up when small, 20 px or more where the line has room |
| `ordered` | ordered, on its way |
| `arrived` | what I ordered has arrived |
| `lent` | lent out, lend |
| `borrowed` | borrowed, borrow, ask to borrow |
| `several` | one box with several puzzles |
| `series` | a series of events |
| `league` | a league |
| `referee` | referees, judges |
| `nametag` | name tags |
| `shirt` | T-shirts of an event: the size somebody wears |
| `checkin` | check-in at an event |
| `participants` | the people of an event; 18 px or more, the heads are small |
| `organization` | an organisation, a club; 20 px or more where the line has room |
| `public` | visible to everybody |
| `shared` | shared with chosen people |
| `voucher` | gift voucher, free trial |
| `discount` | discount |
| `memorability` | easier the second time |
| `skillgap` | how much skill matters |
| `predictable` | how well we can predict it |
| `boxhelp` | how much the picture on the box helps |
| `say` | speaking up: our answer, announcements |

### Only a line

| Name | The one meaning |
|---|---|
| `times` | how many times solved ("122×"), always with the number |
| `best` | personal best, faster than my own time before |
| `gem` | membership |
| `lock` | members only - never "private" |
| `crown` | behind the fastest: the gap to it, always with the time (the arrow up beside it is the gap to the time above) |
| `wait` | waiting, needs verification, something that comes by itself (votes next month, a daily limit) |
| `timeup` | the time ran out before the puzzle was done, with the time limit beside it ("90 min") |
| `missing` | pieces are missing: "12 pieces missing", or a puzzle not finished whose time limit nobody knows |
| `swap` | swap |
| `search` | search |
| `bell` | notifications; follow an event, a series, an organisation (filled in the button's own colour while followed) |
| `edit` | edit |
| `eplus` | for organisers: a calendar with a plus |
| `lines` | the menu More (three lines) |
| `plus` | add: always the plain plus, the button around it is the circle. Also on every button that opens the add form, never `time` |
| `private` | a private player, in place of a photo, from 32 px |
| `privatesmall` | the same in a face under 32 px and beside their name: fewer, stronger lines |
| `unsolved` | not solved yet: a ring that is never filled, `on` is only its colour |
| `noedit` | cannot be edited here |
| `signin` | sign in - the sign-in settings are `security` |
| `out` | sign out: the mirror of `signin` |

## Draw a new one

- 24 × 24 grid, line 1.5, round ends. Mark the shape that takes the filling `own-icon__tone` and a line that lies on the
  filling `own-icon__in`; everything else is a plain line.
- Lines meet on their middle or stand 1.5 apart (a line's width of white between them): lines that nearly touch run together when small.
- A stroke through the shape stays visible when the icon is `on`: the filling keeps 2 units away from it (`unboxed`, `hidden`), or on
  one side where the outline touches it (`noedit`).
- A head too small for an open ring (its hole would be under 1 unit) is a solid dot in the line's colour, white when the icon is `on`.
- No `id`, `mask`, `clipPath` or `<use>`: an icon is printed many times on a page, and an id inside a `display: none` part takes the
  drawing with it. No white shapes either: a gap is really cut out, so the icon works on a grey pill and on a picture.
- `unboxed` is cut that way. Its edge stops before the slash on both sides, and the mountain is one slope.

## Why inline and not a sprite

Measured on 100 rows with 6 icons each (2026-12-23). One icon is 302 to 744 bytes of HTML, 427 in the middle, but the same drawing repeats:

| 600 icons | HTML | gzip | Brotli |
|---|---|---|---|
| Bootstrap Icons glyphs | 43 kB | 4.4 kB | 4.1 kB |
| **inline SVG** | 298 kB | 7.5 kB | 5.7 kB |
| `<symbol>` sprite in the page, the 6 used | 109 kB | 6.4 kB | 5.4 kB |
| `<symbol>` sprite in the page, all 75 | 133 kB | 10.7 kB | 9.4 kB |
| sprite as its own file, all 75 | 124 kB + 26 kB file | 5.8 kB + 4.5 kB file | 4.7 kB + 4.5 kB file |

Production sends HTML with Brotli, so an icon costs about 3 bytes over the line (5 with gzip). A sprite file would save 1 kB on a page
once it is cached, but its icons appear a moment after the page; a sprite in the page is missing in a Turbo Frame or stream that arrives
alone, and needs ids. Chrome also lays the inline page out no slower (18 to 19 ms against 21 to 25 ms).

## Where the drawings come from

`puzzle` is Lucide's `puzzle` as it is (ISC). The others were drawn for us on Lucide's grid and in its manner, some after its idea of the
same thing (the scales, for example). A comparison of the numbers with every path of lucide-static 1.88.0 found no other verbatim copy; it cannot
recognise a redrawn one, so the licence note covers the whole set: `assets/icons/lucide/LICENSE.txt`.
