# Performance Optimizations (LCP & CLS)

Optimizations targeting Largest Contentful Paint (LCP) and Cumulative Layout Shift (CLS) on mobile, primarily for the hub page (`/en/hub`).

## Critical CSS Strategy (`base.html.twig`)

- **`<main>` is NOT hidden** while CSS loads. Instead of `visibility:hidden`, we use `opacity:0` with a quick transition so skeleton placeholders are visible immediately.
- Footer remains hidden until full CSS loads.
- Inline critical CSS in `<style>` block includes: `.row`, `.col-lg-6`, `.table`, `.nav-tabs`, `.placeholder-glow`, `.tab-content`, `.custom-table-wrapper`, and other layout primitives needed for above-the-fold skeleton rendering.

## Font Loading (Self-hosted Rubik, `display=optional`)

Rubik is self-hosted as a variable font (WOFF2) in `public/fonts/rubik/`, with only latin and latin-ext subsets (needed for Czech diacritics). The `@font-face` declarations are inlined in the critical CSS `<style>` block and use `display=optional` to eliminate FOUT.

Both font files are `<link rel="preload">`-ed so the browser starts downloading them at highest priority before CSS parsing. Combined with same-origin serving (no cross-origin DNS/TLS overhead), the font typically arrives within the ~100ms `optional` window even on first visit. On slow connections, the system font is used gracefully with zero layout shift.

The service worker precaches both font files on install, so repeat visits serve fonts instantly from cache.

## No Early Hints (removed 2026-10-06)

The app used to send `103 Early Hints` preloading the `app` CSS/JS. Measured 2026-10-05 in Chromium 152 with the real
guest puzzle page and assets (cold cache, shaped networks) and removed, so do not bring them back without new data:

- A working 103 changed LCP by -20 to -180 ms at our server think time (p50 ~67 ms, p95 ~170 ms) and made it 250-1050 ms
  *worse* on mobile at 250 ms think time (the preloads fill the slow link before the HTML arrives).
- Only ~1 % of page views could use it: a cold first visit after an asset change, Chrome 152+ (older Chrome drops a
  `Link` entry with `integrity`), no service worker yet (a page the service worker serves starts no early preloads).
  No measurable effect on CrUX p75, no SEO effect (Googlebot crawls over HTTP/1.1, where 103 is ignored).
- In production the 103 never reached browsers anyway - Traefik v3.7's retry middleware swallows 1xx - and the copy of
  the `Link` header PHP leaves on the 200 measured worse than no hints (the JS competed with the render-blocking CSS).

## Dynamic Imports

### Flatpickr (`datepicker_controller.js`)
- Flatpickr CSS (128KB) and JS are loaded dynamically via `import()` only when `.date-picker` elements exist on the page.
- This eliminates a large CSS chunk from initial load on 95%+ of pages.

### Barcode Scanner Polyfill (`barcode_scanner_controller.js`)
- `@undecaf/zbar-wasm` and `@undecaf/barcode-detector-polyfill` CDN scripts are no longer in `base.html.twig`.
- They are loaded dynamically in the barcode scanner controller's `scanLoop()` method, only when the scanner is actually activated.
- Saves ~25KB on every page load.

### LightGallery (`gallery_controller.js`)
- LightGallery JS (~46KB), plugins (fullscreen, zoom), and CSS are loaded dynamically via `import()` only when `.gallery` elements exist on the page.
- Moved out of the main vendor chunk into a separate lazy chunk.

### Google Analytics (`analytics_controller.js`)
- GA is deferred using `requestIdleCallback` (with 5s max timeout fallback) instead of a fixed 300ms timeout.
- This ensures GA doesn't compete with LCP resources — it loads when the browser is idle.
- User interaction (scroll, click, touch) still triggers immediate loading.

## Selective Bootstrap Imports

### SCSS (`app.scss`)
Instead of `@import 'bootstrap/scss/bootstrap'`, we import individual Bootstrap components. Excluded unused components:
- `offcanvas` (~16KB) - the puzzle database's filter sheet has its own small subset (`_puzzle-search.scss`: `.offcanvas`,
  `.offcanvas-lg`, the backdrop) instead of the partial's every-breakpoint variants
- `carousel` (~7.5KB)
- `popover` (~6.3KB)
- `tooltip` (~5.3KB)
- `accordion` - what opens on a tap is our own fold (`_fold.scss`)

### JS (`app.js`)
Instead of `import 'bootstrap'`, we import only used JS components:
- `modal`, `dropdown`, `collapse`, `tab`, `toast`
- Exposed on `window.bootstrap` for controllers that use `bootstrap.Modal` etc.
- Excluded: tooltip, popover, offcanvas, carousel, scrollspy, alert, button plugins (`Offcanvas` is imported by
  `filter_sheet_controller.js` only - the filter sheet of `/puzzle`)

## CLS Fixes

### Live Component Skeletons
- All placeholder macros in `MostSolvedPuzzles` and `LadderTable` use `height: 80px` for image placeholders, matching the real `lazy-img-wrapper lazy-img-80` wrapper size.

### Hub Page First RecentActivity
- The first `<twig:RecentActivity>` on the hub page does NOT use `loading="lazy"` since it's above-the-fold. This eliminates the deferred AJAX round-trip and skeleton-to-content shift.

### Puzzle Detail Hero Image
- Hero `<img>` tags on puzzle detail pages have `fetchpriority="high"` for faster LCP.

## Server time of the lazy parts (2026-12)

Measured with Tempo (96 h to 2026-12-05) and EXPLAIN ANALYZE on production (read-only) and a local copy; the PR
that shipped this has the before/after numbers.

- **Ladder Times boards** (`LadderTable`, `GetFastest*::window()`): every board statement rebuilt every entry's best
  time of the piece count (~85 of ~100 ms on production for a 500-piece board, 394k solo times), for the overview's
  two inline and four lazy tables and again on every "Show more" / gap-row tap (p50 1.8 s on production, mostly a
  growing board re-sent on each tap). Now `TimesBoardSnapshot` keeps those best times (with the id of each best time)
  for 10 minutes per board, shared by every viewer who hides nobody. Every read checks the snapshot against the
  database: who may stand on the board and the country are decided now, an entry whose stored best was deleted,
  changed or marked for verification is read live, as are entries with a time saved since the build and the viewer's
  own (`TimesLeaderboardSql::bestTimesFromSnapshot()`, `.claude/rules/features/results.md`). Up to 10 minutes late:
  somebody else's back-dated saves (event and spreadsheet imports, claims of imported results), another of their times
  edited to faster than the stored best or cleared of its mark, a stored best moved to a puzzle of another piece count.
  Production 2026-12-05 (EXPLAIN, 500 pieces): solo 104 -> ~56 ms, pairs 97 -> ~60 ms per statement (+7 ms planning);
  the checks cost ~25 ms of that, the read-time board rule ~10-20 ms. A miss builds the snapshot (118 ms for solo 500)
  and costs ~157 ms, so at today's traffic (~57 % of solo page views hit) the average page gains little; the board's
  actions ("Show more", the gap row) nearly always hit. On since Jan's call (`TIMES_BOARD_SNAPSHOT`,
  `docs/features/feature_flags.md` has the numbers).
- **The full board's "Show more" and gap row send only the new rows** (2026-12-06): a tap was a Live re-render of the
  whole board - every row shown went over the wire again (~2.9 KB of HTML per row) and was morphed in the browser;
  one session of ~40 taps on 2026-12-02 grew from 3 s to 16 s per tap (Tempo). Now both are GET forms
  (`data-turbo-stream`) to `LadderRowsController` (`/{_locale}/ladder-rows/{type}/{pieces}`): the window on screen
  travels as plain numbers (`LadderTable::revealParamsOf()`), the reveal comes from the same `LeaderboardWindow`
  methods, and the board's own statement is cut to the revealed positions (`GetFastest*::window(range:)` -
  `TimesLeaderboardSql::board()` with `:rangeFrom..:rangeTo` + the first row for the gap to the leader; the window's
  SQL text is unchanged without a range), so the snapshot, `$onBoard` and `HiddenPlayers` are the board's. The answer
  inserts at most 50 rows (`before` / `after` the gap row, `append` to the rows), replaces the gap row and "Show more"
  and fills the announcer - each tap costs the same whatever was shown before. Rows already on screen are not
  refreshed: a board that changed since the page loaded may skip or repeat a row at the edge of the new ones (a
  repeated id is dropped by `times_board_controller.js`); the counts are always the fresh ones. One reveal at a time:
  while an answer is on its way the board's other reveal buttons are disabled and a further submit is stopped; nothing
  to reveal (204) keeps focus on the button and says "No more rows to show" (`leaderboards.nothing_more`). Bad input is
  a 400/404, a tampered window stays within the board's rules (`LadderRowsControllerTest`). Pinned by
  `LadderTableWindowTest` (`TimesBoardOnScreen` applies the answers like Turbo) and the board canaries.
- **One puzzle's times the same way** (2026-12-30, `PUZZLE_TIMES_IN_STEPS`): `PuzzleTimesRowsController`. Its statements still read all
  times of the puzzle (the filters and the grouping of attempts are PHP), what a tap saves is the drawing, the sending and the
  comparing of every row already shown. `docs/features/puzzle-leaderboard-chart.md` "Update 2026-12-30".
- **The other boards** (measured 2026-12-05 for Jan's "cache the ladders that only change on a recalculation";
  production EXPLAIN ANALYZE + Tempo, 72 h, people only):

  | Board | Page p50 / p90 | Statement on production | Data changes | Decision |
  |---|---|---|---|---|
  | MSP Rating ladder (`MspRatingLadder`, `GetPlayerRatingRanking::window()`) | 67-77 / 132-161 ms | 12-14 ms (signed in), of which ~4 ms must stay live (who is on the ladder, blocks, country, names) | the 15-minute batch | not cached: ~9 ms saved per hit at ~60 % hits = ~5 ms of a ~73 ms page, and a miss would cost an extra statement |
  | Level, Achievement Points (`GetXpLeaderboard`) | 43-66 / 82-124 ms | 9-10 ms | every solve (`XpLedger`, `BadgeEvaluator`) | not cached: not batch data |
  | Karma, default view | 43-65 / 72-87 ms | ~10 ms | `KarmaRecalculator` after each decision | not cached: ~10 ms on ~8 views/hour |
  | Karma by kind / period | 154-188 / 200-225 ms | derived from the karma items live | every decision | not cached: ~1.3 views/hour, one key per filter |
  | Players page spotlight (`GetSpotlightPeople`) | 115 / 176 ms (whole page) | 23-26 ms -> **12-14 ms** | the 15-minute community stats | **query fix, no cache**: one read of the people who can be on a list, a top-N cut before ranking (the ranks of the first rows only count the rows above them) - same rows, always fresh |
  | Players page moments, suggestions | - | < 7 ms; suggestions are per viewer | - | nothing to do |

  The MSP ladder's "Show more" / gap row (Tempo: p50 174-231 ms, p90 0.5-1.2 s) is the pattern the Times boards had
  before 2026-12-06: the whole list re-rendered per tap - `docs/TODO.md`.
- **Hub "Most solved"** (`MostSolvedPuzzles`, removed from Home 2026-12 - Home feed + Community, Phase 1): the "My time" line asked `GetRanking::allForPlayer()` - the player's
  rank on every puzzle they ever solved (84 ms on production for ~1,800 puzzles) - to show the best time of 20 rows;
  now `GetPlayerBestSoloTimes::forPuzzles()` like the activity feed. The month list counts per puzzle before joining
  the puzzle and brand (full month of November: 63 -> 31 ms on production).
- **Hub activity feed** (`RecentActivity`): already in the first response (see "Hub Page First RecentActivity"); its
  60 s refresh is a Live re-render whose statements take ~5 ms on production, the rest is rendering. Not changed.

## Guidelines for Future Changes

- When adding new Bootstrap components, check if they need to be added to the selective imports in `app.scss` and `app.js` (+ `window.bootstrap` object).
- When creating new Live Component skeletons, ensure placeholder dimensions match the real rendered content dimensions.
- Prefer dynamic `import()` for heavy libraries that are only used on specific pages (datepickers, charts, scanners).
- Keep CDN scripts out of `base.html.twig` — load them dynamically in the controller that needs them.
