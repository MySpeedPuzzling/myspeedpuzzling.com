# Puzzled 2026

A player's 2026 as a short, Instagram-style story - pieces, hours, months, colours, people, a personality revealed by
placing the last piece, the community's year - and a share image at the end. Free, no members-only number in it.
The name **"Puzzled 2026"** is the brand and is never translated.

Status (2026-12-11): **live for everybody** - built dark behind `PUZZLED_2026` (2026-12-08), launched by removing the
flag on 2026-12-11 (`docs/features/feature_flags.md` "Retired: `PUZZLED_2026`"). Loose ends and cuts: `docs/TODO.md`
"Puzzled 2026". No announcement modal: the Hub card announces it (feature_flags.md "Retired:
`PUZZLED_2026_ANNOUNCEMENT`"). On 1-10 January the month recap's card takes its place on the Hub until it is shared or hidden
(month-recap.md) - a player without a December recap keeps the Puzzled card; from 11 January it is back for the last
days before the freeze (15 January the last day). The cards and the menu row leave after that day ("Entry points"). Rule file for sessions: `.claude/rules/features/puzzled.md`.

## The gate

- **`PuzzledFeature`** (`src/Services/Puzzled/`) is the single decision point:
  - `isVisibleTo(?PlayerProfile)`: every signed-in player (an admin too);
  - `isCommunityStoryFor(?PlayerProfile)`: a guest (signed out, not an admin) - the community's story at the story's
    own URL (Jan 2026-12-19, "Who gets a story");
  - `isMosaicServedTo(?PlayerProfile $viewer, string $ownerId)`: the colour slide's picture, asked by the story page
    with the session - an admin always (the `?as=` preview shows it too), else the owner of the year;
  - `isPublicPageOpenTo(PuzzledPublicPage)`: the owner's opt-in and no block either way ("The public page") - anybody,
    guests too;
  - `isAdmin()`: the `?as=` preview.
- A card image needs no session: its signed URL is its gate (the apps download it without cookies - "Share images");
  the community's card is nobody's and unsigned, served to anybody (`isCommunityCardServed()`, "The community's card").
- **Twig:** `puzzled_visible()` (`PuzzledTwigExtension`) wraps every link to the own story - a guest gets no trace of
  it; `puzzled_community_card_shown()` the guest's card ("Entry points"); `puzzled_has_year()` the entry card's words.
- A guest opening the story gets the community's year, ending in "sign in to see your own" (no longer the sign-in
  first - Jan 2026-12-19).
- **Admin preview `?as={code}`:** another player's story, read-only. Non-admins get a 404 before the code is looked
  up. An "Admin preview" bar, no share buttons, no phone QR code; the share step shows the
  player's card and style chips read-only with the note "Admin preview - sharing is off" (Jan 2026-12-09).
- `PuzzledGateTest` reads every `puzzled_*` route from the router and asks each as a guest, a player and an admin - a
  new route fails it until it has its entry in `ROUTES`.

| Route | Path | What |
|---|---|---|
| `puzzled_story` | `GET /{_locale}/puzzled/2026` (+ `?as=`) | the story, always the signed-in player's own year; `private, no-store` |
| `puzzled_card` | `GET /{_locale}/puzzled/2026/card/{variant}/{version}.{ext}` | a share image: `story` or `og`, `png` or `jpg` |
| `puzzled_community_card` | `GET /{_locale}/puzzled/2026/community-card/{variant}/{style}/{version}.jpg` | the community's share image ("The community's card"): nobody's, unsigned, served to anybody; `public, max-age=3600` |
| `puzzled_mosaic` | `GET /{_locale}/puzzled/2026/mosaic/{playerId}/{version}.webp` | the colour slide's picture ("The colour slide"); `private, no-store`; also served to whoever may watch the owner's opened public page |
| `puzzled_public` | `GET /{_locale}/puzzled/2026/{code}` | the owner's opt-in public page ("The public page"); `private, no-store` |
| `puzzled_public_switch` | `POST /{_locale}/puzzled/2026/public-page` | the owner's switch (CSRF `puzzled_public_page`, stateless); JSON or a 303 |

All are `noindex`.

## Data

- **`player_year_recap`** (`PlayerYearRecap`): `player_id` (CASCADE) + `year` unique, `payload` jsonb,
  `facts_version`, `computed_at`; plus the public page's switch: `public_page_enabled(_at)` and
  `public_page_confirmed_while_private` (`enablePublicPage()` / `disablePublicPage()` / `isPublicPageOpen()`, set only
  through `ChangePuzzledPublicPage` - "The public page"). A recompute keeps them.
- **`year_recap_community`** (`YearRecapCommunity`): one row per year, `payload`, `facts_version`, `computed_at`.
- Payloads hold **ids and numbers only** - never a name, nothing that depends on who looks. A player's payload holds
  raw co-puzzler ids (blocked and private included) and facts still to be filtered: it is read **only** by
  `GetYearRecap`, never by a `SELECT payload` elsewhere.

### Computing: on demand, no cron

- `EnsureYearRecap::ensure()` runs before the story renders: the community snapshot first, then the player's recap,
  each only while stale, each a message handled at once (not routed) in its own transaction -
  `ComputeYearRecapCommunity` / `ComputePlayerYearRecap` and their handlers. A player's compute takes tens of
  milliseconds even for the busiest players, the community snapshot about 1.5 s.
- **`RecapFreshness`** (the one staleness rule for both): nothing stored or another `RecapFacts::VERSION` → stale,
  always (also after the freeze); before the freeze stale once `MAX_AGE_HOURS` (24) old (a player's recap also once they
  added a result of their own after it was computed); **freeze on 16 January of the
  next year, 00:00 UTC** (`freezesAt()`; Puzzled runs through 15 January - Jan 2026-12-19, it was 8 January) - computed at or after it, a recap never changes again; computed before it,
  it is recomputed once (late, back-dated results).
- **`RecapFacts::VERSION`**: bump it with every change of a calculation or of a payload's shape - every stored row is
  then recomputed on its next read.
- **`YearRecapLocks`** (transaction-scoped advisory locks): a player's compute locks and asks freshness again - two
  requests compute once. The community compute only tries the lock: with an older snapshot the reader goes on with it;
  only a year's very first compute is waited for.

### What counts

One SQL source, `YearRecapPersonResults` (`sqlOfPlayer()` / `sqlOfEveryone()`), so a player's habit and the
distribution it is ranked in use the same expression.

- **A person-result** = the tracker's own row plus a row for every other registered member of a pair or team
  (`team -> 'puzzlers'`). A member id of a deleted account is nobody; an imported result nobody claimed has no person
  but counts in the community totals.
- **Canonical filters** (`.claude/rules/queries.md`): no suspicious time, no secret puzzle, the year by
  `COALESCE(finished_at, tracked_at)`; an unfinished result is no solve, but its pieces count (`CountsAsSolve`).
- **Imported event results** (`created_via = event_import`) are solves, **never times**: no seconds, not in the speed
  fact, out of the `zen` habit.
- **Times:** hours = the player's known times only ("about"). Speed = the fastest **solo 500-piece** own tracked time
  of the year (no relay, no imported result), compared only with the player's own best before the year - "a new
  personal best" or "still waiting to be beaten". A player whose 500-piece times all fall in the year (joined this
  year) is compared with their best time of the year before the fastest one (solve moment, logging moment, id); "your
  first 500-piece time" only when the fastest is truly the first own 500-piece time (since `RecapFacts::VERSION` 6 -
  before it everybody who joined during the year read "your first 500-piece time", 2026-12-12). Never anybody else's
  time.
- **Date precision:** a result known only to its month or year never shows a day and is never the first or last puzzle;
  one known only to its year has no month. Weekday facts use exact days only; events and speed carry their precision.
- **Active days and the streak** are the profile calendar's (`GetPlayerActivityCalendar::activeDaysInYear()`,
  `ActivityCalendarStreakCalculator`) - the story never disagrees with the calendar. No streak when the player turned
  streaks off, checked again at read time.
- **Never in a payload:** custom values, the year of birth, the time zone, copy photos, members-only numbers.
- A card GET never computes: the card shows what the story showed.

### Payload keys

Player (`GetYearRecapFacts::forPlayer()`); every key but `version`, `year`, `tier` and `counts.solves` is optional - a
fact without data is left out, never stored empty.

| Key | Content |
|---|---|
| `version`, `year`, `tier` | `RecapFacts::VERSION`, the year, `full` / `short` / `single` / `community` |
| `counts` | `solves`, `pieces`, `seconds`, `distinctPuzzles`, `brands`, `activeDays`, `firstTries` (zeros left out, but `solves`) |
| `months`, `bestMonth` | 12 solve counts, the busiest month (1-12) |
| `covers` | up to 12 puzzle ids - the most solved first, then the most recent |
| `first`, `last` | `{puzzleId, date}` - the first / last solve that knows its day |
| `biggest` | `{puzzleId, pieces}` |
| `coPuzzlers` | up to 10 `{playerId, solves}` (raw ids; the read model shows 5) |
| `events` | `{competitionId, date, precision, solves}` - editions and one-time events with a result |
| `colours` | `{puzzles, families, chips}` - `puzzles`: every distinct puzzle of the year whose picture is not secret, in the order first solved, up to 1,200 (taken evenly), each `{puzzleId, hex?}` - `hex` = the dominant colour of its `colors` analysis' palette (`MosaicOrder::dominant()`), missing when not analysed; `families`: each family's share of the analysed solves; `chips`: the 3 families that are the largest real colour (not grey, black or white) of the most solves (since `RecapFacts::VERSION` 4; before it a `stripes` list per solve) |
| `themes` | up to 6 `{tag, puzzles}` (`puzzle_tag`, never uncertain) |
| `speed` | `{pieces, puzzleId, seconds, date, precision, previousBest, isNewBest}` - `previousBest`: the best before the year, else the best of the year before the fastest (`RecapFacts::VERSION` 6), null only for a first-ever 500-piece time |
| `streak` | `{days, from, to}` - left out when the player opted out of streaks |
| `habits` | the eight habit ratios (5+ solves only; until `RecapFacts::VERSION` 5 also `perfectionist`) |
| `habitCounts` | per habit `{count, of}` - the numbers behind each ratio as the player knows them (5+ solves only; `YearRecapPersonResults::sqlHabitCounts()`, the same expressions as the ratios): solves showing the habit / solves it is a share of (weekender: the solves that know their day, zen: the non-imported ones, else every solve); explorer: brands / solves, steady: active months / 12 |

Community (`GetYearRecapCommunityFacts::forYear()`): `version`, `year`, `totals` (`puzzlers`, `solves`, `pieces`),
`podium` (3 `{puzzleId, players}` - the puzzles the most people solved, at least `PODIUM_MINIMUM_PLAYERS`, never a
secret puzzle or a relay result), `solveCounts` and per-personality `habits` (`RankDistribution`s; habits over
everybody with 5+ solves), `personalities` (how many players each one picks).

### Read time: `GetYearRecap`

`GetYearRecap::forOwner()` resolves the payloads for the current viewer (the owner or an admin's preview) **when
read** - a co-puzzler blocked or gone private later disappears at once:

- puzzles: a deleted, merged-away or secret puzzle is left out, a secret picture has no image;
- the colour mosaic (`RecapColours::$tiles`): a secret puzzle or picture is left out entirely - not even its colour; a
  puzzle without a picture is a tile of its colour (or left out when not analysed); no chip of a known family → no
  colours at all (the slide is not shown);
- co-puzzlers: hidden ones left out (`HiddenPlayers`); a private one the viewer may not see (`PrivateProfileAccess`)
  is masked - only the number of shared solves, no id, code, name, link or avatar; up to 5 rows;
- events: publicly visible only (`IsCompetitionPubliclyVisible` - no draft, nothing unapproved);
- null while nothing is stored.

## Personality

Only for 5+ solves (`PuzzledTier::FULL_FROM_SOLVES`). `PersonalityCalculator::pick()`: each of the eight habit ratios
(`YearRecapPersonResults::sqlHabits()`, rounded to `HABIT_SCALE` decimals in SQL so stored and community values are
equal after the JSON round trip) is ranked against the community's distribution of that habit - Postgres'
`percent_rank()` over everybody with 5+ solves, reproduced exactly by `RankDistribution` (never above 1, also for a
recap newer than the snapshot). The highest percentile wins; a tie goes to the enum's case order. A habit the player
does not have at all ranks 0 for `event_regular`, `team_player`, `marathoner`, `zen`, `no_peeking`
(`zeroRanksNobody()`) - "never at an event" must not rank high in a year when most were not.

| Key (case order) | Name (en) | Habit |
|---|---|---|
| `weekender` | The Weekend Puzzler | share on Saturday/Sunday (exact days only) |
| `explorer` | The Explorer | distinct brands per √solves |
| `event_regular` | The Event Regular | share at an event (edition, one-time event or series pick) |
| `no_peeking` | The No-Peeker | share unboxed |
| `team_player` | The Team Player | share in a pair or team |
| `zen` | The Zen Puzzler | share without a clock (no relay result; imported results left out) |
| `steady` | The Metronome | active months |
| `marathoner` | The Marathoner | share of 1000+ pieces |

Never reorder the cases; a new one goes at the end.

**The Polisher dropped** (`perfectionist`, "share of solves that were not a first try", Jan 2026-12-09): it rested on
the "1st try" box, which many players never tick, so it mislabelled them. The case was first in the enum; it is gone
(nothing turns a stored value back into the enum - the pick is computed on read), the others keep their order. Its
habit, counts, texts and icon are gone with it and `RecapFacts::VERSION` went to 5. An older payload or snapshot still
carrying `perfectionist` reads safely until it is recomputed: its habit is never asked for and "1 in N" sums only
today's personalities (`GetYearRecap::oneIn()`). The same calculator gives "about 1 in N puzzlers got this one
too" (`personalities`). `PersonalityParityTest` pins it against SQL `percent_rank()`. **"More puzzles than about N %"**
(community slide): from `solveCounts`, only from 50 % (capped at 99), never with the ranking opt-out.

**Why this one** (the reveal, Jan 2026-12-09: "what does it mean"): under the name and its line a card gives the
player's own number for the habit that won - `YearRecap::personalityReason` (`RecapPersonalityReason`) from the
payload's `habitCounts` - and one plain line on what a personality is ("Picked from your year: the habit where you
stood out most among puzzlers."). The pick is relative to other puzzlers, so the number is never worded as a majority.
A count of 0 shows no number (every habit ranked the same and the tie order picked one the player lacks), only the
line. Texts `puzzled.personality.<key>.reason` (`%count%` plural, `%total%`, weekender `%percent%`):

| Key | Reason (en) |
|---|---|
| `weekender` | 68% of your puzzles were on a Saturday or Sunday (a percent: its base is the solves that know their day) |
| `explorer` | Puzzles from 14 different brands |
| `event_regular` | 12 of your 40 puzzles were at events |
| `no_peeking` | 31 of your 40 puzzles were unboxed, without a peek at the picture |
| `team_player` | 9 of your 40 puzzles were in a pair or team |
| `zen` | 20 puzzles without a clock (a count only: its base leaves imported results out) |
| `steady` | Puzzles in 11 of the 12 months / Puzzles in every month of the year |
| `marathoner` | 6 of your 40 puzzles had 1000 pieces or more |

**The share cards say why too** (Jan 2026-12-09: "the shared image is missing info about the achievement - to make it
interesting"): under the personality's name the full tier's Story and og cards carry a **why line**
(`PuzzledCardRenderer::why()`, part of `PuzzledCardFacts` - `personalityReason`, the owner's own `count` / `of`, in
the card's version hash). Written for whoever sees the card - neutral or first person ("my"), never "you": texts
`puzzled.card.reason.<key>` (`%count%` picks the plural form, `%number%` and `%total%` are drawn formatted like the
panel's figures, weekender `%percent%`). The same rule as the slide: no count above 0 → no number, the card says the
personality's line instead, rewritten for the card (`puzzled.card.line.<key>`). Both were rendered side by side
(`puzzled-lab/cards/reason-r1/`, `line-*` = the line); the number won - it is the player's own and says what the name
means, where the line repeats the name in other words. Every `of` is the panel's puzzles figure (the solves), except
weekender (a percent) and zen / explorer / steady (a count only).

| Key | Card (en) |
|---|---|
| `weekender` | 68% of puzzles at the weekend |
| `explorer` | Puzzles from 14 different brands |
| `event_regular` | 12 of 40 puzzles at events |
| `no_peeking` | 31 of 40 puzzles without a peek at the box |
| `team_player` | 9 of 40 puzzles in a pair or team |
| `zen` | 20 puzzles without a clock |
| `steady` | Puzzles in 11 of the 12 months / Puzzles in every month of the year |
| `marathoner` | 6 of 40 puzzles with 1000 pieces or more |

Czech says "z mých 40 puzzlí" (first person keeps "z"/"ze" out of it), Japanese "40個中26個" (one line where it fits).

## The story page

`PuzzledStoryController` → `templates/puzzled/story.html.twig`, one partial per slide in `templates/puzzled/slides/`.

### Tiers and slides

`PuzzledTier::fromSolves()`: **full** 5+ solves, **short** 2-4, **single** 1, **community** 0. `StoryPlan::of()` picks
the slides; a slide is in the list only when its facts exist - **a missing fact skips the slide**, never an empty one.
Every story starts with `intro` and ends with `share`; `community` comes right before the end.

| Slide | Tiers | Shown when |
|---|---|---|
| `intro` | all | always - the covers fly into a 4 × 3 jigsaw (a missing cover is a coloured piece); every tile IS its piece: an SVG of its cell + 30 for the knobs, clipped by `puzzled_cell()` (seed 11), so its own picture fills its tabs; the seams (`puzzled_grid_lines`, same seed) fade in once landed |
| `pieces` | full, short | pieces > 0 (the guess first) |
| `single` | single | always - that one puzzle, its pieces, its day when known |
| `hours` | full, short, single | known times round to at least 1 hour |
| `calendar` | full, short | months known and active days > 0; streak line unless opted out |
| `colours` | full, short | a chip of a known family exists (one analysed puzzle) - the covers sorted by colour in one big piece, 3 chips |
| `first_last` | full, short | first and last known and not the same solve on the same day |
| `biggest` | full, short | a biggest puzzle with pieces |
| `speed` | full, short | a solo 500-piece own time this year |
| `together` | full, short, single | co-puzzlers or events left after privacy |
| `last_piece` | full | a personality - the reveal |
| `see_you` | short, single | "see you in 2027" instead of a personality (also full without one) |
| `community` | all | the snapshot has pieces - pieces odometer, percentile, podium |
| `invite` | community | an invitation to log a puzzle - reached by nobody since 2026-12-09 (no story without a solve) |
| `share` | all | always |

`together`: masked people are counted together ("… and 2 more puzzlers"); events are tickets, never with a day.

### The colour slide

"Your year in colour" (`slides/_colours.html.twig`; Jan 2026-12-09, after the one-stripe-per-solve barcode read as
noise): the title names the 3 chips' families ("Yellow, orange and blue"), then **every puzzle of the year** as a small
tile, sorted by colour and packed into the silhouette of **one big jigsaw piece** - a single picture drawn on the
server, then the chips, then the caption "Every puzzle of your year, sorted by colour."

- **Chips** show a clean, fixed swatch per family (`RecapColourChip::SWATCHES`: red `#e5484d`, orange `#f76b15`,
  yellow `#ffc53d`, green `#30a46c`, teal `#12a594`, blue `#3e7bf6`, purple `#8e4ec6`, pink `#e93d82`, brown
  `#a0643c`) with the family's share - never the covers' averaged colour (an "orange" looked beige). The slide's two
  background glows (`looks.colours`) are the first two chips' swatches. The stored chip `hex` is drawn nowhere (it is
  part of the share card's version hash only, so the cards' drawing is unchanged).
- **The picture** (`PuzzledMosaicRenderer`, Imagick, a transparent WebP 1200 × 1200; after Jan's reference - an
  Instagram post of hundreds of cover thumbnails in one piece, 2026-12-09): a grid of square tiles clipped by the
  smooth outline of `JigsawGeometry::piece([1, 1, -1, -1])` (tabs top and right, like the prototype's `#pc`), a faint
  light edge along it. The grid's lines fall on the body's four straight edges (the body is a whole number of columns
  and rows, cells within 15 % of square - up to 2:1 for 12 covers or fewer); `layout()` picks the columns × rows whose
  cells at least 20 % inside the piece (`INSIDE`, a summed-area table of the piece's mask) hold every cover with the
  least flat area left. The cells least inside that are left over and the slivers the outline cuts into are flat tiles
  of their nearest neighbour's colour, leaning 35 % to the ground (`EDGE_SHADE`) - the piece's rim, never a hole. Square
  corners, gaps of 6 % of a tile (1-3 px, `GROUND` showing through). A few puzzles are big tiles, hundreds small ones,
  no cover ever repeated.
- **The order** (`MosaicOrder`): by each cover's **dominant** colour (`dominant()`: the saturated colours in 30° hue
  buckets weighted by share × vividness, the best bucket smoothed with its neighbours gives the mean of its colours; a
  cover with under 10 % saturated colour is a grey, its mean) - from the stored `colors` analysis' palette, or from the
  cover's own pixels (12 × 12) when not analysed. Colourful ones by OKLCH hue from red (`HUE_START` 10°) through
  orange, the beige band, yellow, green, teal, blue, purple to pink, then greys (chroma below `GREY_CHROMA` 0.04) light
  to dark, then unknown. The column-by-column fill (`assign()`): each column takes the next tiles of the hue order, the
  lightest on top - the rainbow runs left to right, light to dark runs down. A year above `MosaicOrder::MAX_TILES`
  (600) is sampled evenly over that order.
- **Covers**: the internal image proxy's renditions (`puzzle_small`, `puzzle_medium` above 200 px tiles,
  `puzzle_large` above 400), all asked at once by `PuzzledCoverFetcher` (its client `puzzled_covers.http_client`: 16
  connections - the framework's keeps 6 per host) and read as they arrive; when the first 16 all failed the proxy is
  down and the rest is cancelled. Not a cover (a tile of its colour): an error, a body that is no image or under 100
  bytes, the dev proxy's "?" placeholder (`X-Cache-Status: PLACEHOLDER`; production's proxy answers 404). Any
  colourspace (a HEIC rendition's YCbCr, a print file's CMYK) is turned into sRGB; a cover is its middle square, box
  scaled. Measured in dev with 600 real covers: fetch 1.7 s cold / 0.1 s cached + drawing 1.1-1.2 s - drawn in the
  request, kept by `CardCache` (`cards/puzzled/<playerId>/<version>.webp`, 48 h), but not a drawing with a cover
  missing (the next view asks again).
- **URL** `puzzled_mosaic` with the owner and the mosaic version (`PuzzledMosaic::versionOf()`: a hash of the
  renderer's version, `RecapFacts::VERSION` and the drawn tiles as resolved at read time). The controller asks
  `isMosaicServedTo()` first, rebuilds the tiles and compares the version: a puzzle or picture gone secret since makes
  the old URL a 404 even when its file is still kept, and the story hands out the new one. `private, no-store`.
- **On the slide**: one `<img>` (eager, low priority) over the piece's faint silhouette (`puzzled_mosaic_piece_path()`),
  so a slow first drawing is never a hole; the markup names no puzzle. Without a tile left (every picture gone secret)
  the piece is striped in the families' swatches, as wide as their shares. The kicker, title, piece and chips pop in one
  after another (`.pz-pop`), still with reduced motion.

### Interaction

- **The guess** (`pieces`, `guess_controller.js`): three "about" answers (two significant digits) - the truth and two
  of its halves/doubles, which ones depending on the number (`StoryPlan::guess()`; none when they would not be three
  different numbers). The badge "Take a guess!" and the line "Pick one, then see the real number:" right above the answers make it read as a game at first sight (Jan 2026-12-09: the old "Quick guess" kicker and the small "Tap an answer" under the answers did not); every answer names its unit ("About 26,000 pieces"). The answer says "Spot on!", "Even more!" or "A bit fewer!" - never a fail.
- **The last piece** (`last_piece_controller.js`): a cover on a 4 × 3 board with one hole; drag the piece in, tap it or
  press Enter/Space (it is a button) - it snaps, pieces burst out, the personality is revealed (emblem, name, one
  line, the "why" card - the player's own number + what a personality is - and "about 1 in N puzzlers got this one
  too"); the group under the kicker is centred in the slide.
- **Waiting slides** (`StoryPlan::WAITING`, `data-wait`) stop the timer. The first Next on an unanswered one resolves
  it (the guess shows the truth, the piece places itself) - nobody loses the reveal by tapping through; the second
  moves on. A resolved slide stays resolved when you come back; Watch again plays the guess and the last piece afresh
  (`puzzled:reset`, Jan 2026-12-09: the guess remembered the answer).
- **Engine** (`story_controller.js`): progress bars; tap left 30 % = back, the rest = next; swipe; ← / → / Space.
- **Pause/hold:** a visible Pause/Play button (WCAG 2.2.2) pauses across slides until Play; a hold (or a hidden tab)
  pauses only meanwhile, never resuming a button pause. The history is never touched - Back closes the story.
- **Accessibility:** other slides are `inert` + `aria-hidden`, focus moves to the new slide, a polite live region says
  "Slide N of M", numbers are real text; `prefers-reduced-motion`: every slide finished and still, no auto-advance.
- **Pictures:** thumbnails of the current and the next slide load while the current one plays (`data-src`).

### The intro's background

Navy with a soft coral and an indigo glow (`.pz-wash--glow`), the same as the share slide - CSS gradients only. Until
2026-12-17 it was the year's first four covers, blurred by the browser itself (`filter: blur(12cqw)` over the whole
screen). In the iPhone app 1.1.1 every crash of a page in front was this story (Sentry IOS-3: 21 events, 4 phones with
4 GB of memory, the story opened seconds after a sign-in): WebKit draws all pages of an app in one graphics process;
when that one dies three times within 30 seconds WebKit ends every page, the app loaded the story again, and it died
again. Measured in the iOS 27 simulator (peak of the graphics process, 43 MB before the story): 106-108 MB with the
blur, 60-67 MB without the filter, 59-60 MB without the pictures. Blurring small and scaling up in CSS costs as much
as before (107 MB). **That memory is the reason is likely, not proven** - the crash did not happen in the simulator.

So: never a live `blur()` of pictures over the whole screen here. To get the covers' colours back, the server draws one
small blurred picture (docs/TODO.md "Puzzled 2026").

### When the story dies

`templates/puzzled/_crash_guard.html.twig`, an inline script, first in `<body>` - a story that ends its own page does so
within a second of being drawn, before `puzzled_story.js` could help. It exists because the iPhone app loads an ended
page again by itself, without a limit (the section above), and works in every installed version.

- The page notes that it started (`sessionStorage`) and takes the note back after 6 s, when it is left or goes off the
  screen. A note at most 60 s old at the next load = the last try died.
- **Once** → `pz-calm` on `<html>`: the intro's pieces lie still in plain colours, no covers loaded (`data-pz-cover`, put in by the
  intro's own inline script - a picture only hidden by CSS would still be decoded). That browser keeps the calm version for a day
  (`localStorage`); the other slides are unchanged.
- **Twice** → `pz-off`: a plain page (`.pz-rest`, `puzzled.rest.*`) with Try again, which opens the calm version.
- Apps only: each step goes to `/native/js-error` ("Puzzled story ended by itself, opened calm" / "... as the plain
  page") - Sentry and Loki show whether stories still die.
- **sessionStorage, not localStorage**: iOS suspends an app before localStorage is written down, so leaving within the first
  seconds and quitting the app looked like a death. **Not a cookie**: a reload's request leaves before the old page can take
  the note back.
- Without storage, or with an error in it, the story is as always.
- Tests: `PuzzledCrashGuardScriptTest` (the rendered script in a fake browser). Walked in the iOS app (27.2 simulator,
  2026-12-17) by ending WebKit's graphics process three times, twice over: full → calm → plain page. Closing and opening
  again at once, switching apps, quitting the app: always the full story.

### Page, bundle, platforms

- **Standalone page**, no site chrome: Encore entry `puzzled_story` (`assets/puzzled_story.js`: Stimulus + the four
  controllers in `assets/puzzled/`, `assets/styles/puzzled_story.scss`) - no `app` bundle, no Turbo, no Bootstrap;
  outside the shared split chunks and in the service worker's `PRECACHE_SKIP_ENTRIES`.
- **No white flash:** the background is inline before anything paints.
- **Web:** links carry `data-turbo="false"` (a Turbo visit would load it twice). Desktop: a phone-sized frame, arrows,
  a top bar with the way out; a QR code "continue on your phone" on the share slide.
- **Apps:** `puzzled_story` is in `NativePathConfiguration::FULL_SCREEN_STORY_ROUTES` (whole-path match): modal
  context, no pull-to-refresh; iOS `modal_style: full` without swipe-down dismiss, Android the web fragment in the
  modal context. The shell's close (iOS) and system Back (Android) end it; the web bar and close links are not rendered
  (`is_web()`). The page loads `live_entry_native` (a WebView visit needs Turbo). No app build needed.

## Share images

`PuzzledCardRenderer` draws them with Imagick from `PuzzledCardFacts` only - everything a card draws, nothing else,
the same bytes for whoever asks. `PuzzledCards` versions and keeps them; `PuzzledCardController` serves `puzzled_card`.

### Styles, variants and tiers

**Four styles** (`PuzzledCardStyle`, the player picks one on the share slide; redesign of 2026-12-09, Jan's board
`puzzled-lab/redesign/round3.html`), backgrounds drawn by `PuzzledCardBackdrop`:

- **Light** "Aurora on white": white, a soft coral and a lavender glow behind the covers, navy ink, the year in a
  deeper text coral `#df4049` (`TEXT_CORAL`, 4.2:1 on white and ≥ 3.5:1 on the glows wherever the title lies - round
  5; the lavender glow is softer, 0.17 - the brand's `#fe696a` is 2.8:1 and stays in accents), quieter text `#5d6679` (the board's `#6b7488` is 4.3:1 on the coral glow), a white numbers
  panel with a soft shadow.
- **Dark** "Navy glow": `#232a3b`, a coral glow top right (its bright core in the Story's top safe zone, behind no
  text) and an indigo glow bottom left - true radial glows (Gaussian falloff, no edge), mixed in linear light so the
  coral reads coral, not maroon; white ink, a frosted panel.
- **Colour** "Coral to rose": `#f45f63 → #e9505f (22 %) → #c8385f (40 %) → #b02f5c` (og: 30 / 48 %), white ink, a
  white panel with navy numbers. The light top holds only large bold text (name, title: ≥ 3:1, `COLOUR_CONTRAST` for
  Bold+ at ≥ `LARGE_TEXT` 32 px); from 40 % down every point is ≥ 4.5:1, for the kicker, the footer and the og's
  kicker and site.
- **From my puzzles** (the default) - "Dusky", Jan's pick of 2026-12-09 from the r3/r4/r5 board (r5's vivid orange →
  magenta → blue was not taken): a soft mesh gradient of the covers' own colours, one family held dark and soft (wine →
  plum with the lab covers), not a picture (`PuzzledCardBackdrop::palette()` + `mesh()`): a hue histogram in OKLab over
  all the covers, weighted by chroma (greys, near-whites, near-blacks left out). **One hue family** (round 4, after
  red-into-green mud): the strongest hue and the others within 60° of it (`FAMILY`), at least 25° apart, up to 6; one
  hue alone gets an analogous neighbour. **Never the olive / khaki / brown band** (OKLCH 50-150° held dark): yellows
  and oranges count less and turn red (reds and orange-reds 18-50° lean to crimson 12-20°: held dark they are brick and
  rust), yellow-greens turn emerald. Each colour is held as light as white ink allows at 6:1 (`MESH_MAX_LUMINANCE`
  0.12, so the frosted panel's figures keep 4.5:1 too), chroma at least 0.12 (duller reads grey-brown); dull covers get
  the faint cast of their greys, no hue at all the brand's indigo. The colours glow as large overlapping Gaussian blobs
  on a ground as deep as the darkest of them in the family's **coolest hue, never a red** (round 5: a brick `#812535`
  bottom looked muddy - a red family's ground turns 60 % of the way towards violet, `groundHue()`: crimson → plum),
  **mixed in OKLCH** - lightness and chroma averaged, the hue a weighted circular mean - so two glows meet through their
  hues at full chroma, never through grey or brown; each pixel's chroma and lightness fitted by bisection (no contour
  lines), a light grain on top. Deterministic: the same covers give the same colours. Needs a cover picture: without one
  that can be read it is drawn as Light (`PuzzledCardImage::$style` says what was drawn) and the share slide does not
  offer it.

`PuzzledCardVariant`: **Story** 1080 × 1920 and **og** 1200 × 630, both JPEG.

- **Story:** one layout for every style. Instagram's profile bar covers the top 250 px and its reply bar the bottom
  340 px (`SAFE_TOP` / `SAFE_BOTTOM`): only background there; everything sits in the 1330 px band between: the name and
  "Puzzled 2026", the covers, the identity row (a white disc with the personality icon from
  `public/img/puzzled/personality/`, or the site's puzzle icon in coral, next to a kicker, a bold line and - full
  tier - the why line: the kicker's weight in the ink, 36 px; **one line while it fits at 32 px** (the row then
  stays as tall as the disc - a taller row shrinks the covers' box, and 7 covers need 434 px for 4 + 3 where a
  one-line-name card has 466; Japanese is never broken between two characters), else two balanced lines 36 → 32 px;
  above it the personality's name stays one line down to 78 % (`ONE_LINE_SHRINK_WITH_WHY`: fr "Habitué des événements"
  at 51 px, the only name that took two lines), the three
  numbers on a panel with the site and code under it. The covers take what the other blocks leave at the smallest gap
  (60 px; the grid whose pieces cover most of that box AND span most of its width: `storyGrid()`). **Every cover is a
  piece** (round 5): as many places as covers, or one more with the bottom row's first piece double-wide (5 as 3 + 2,
  7 as 4 + 3; never flatter than 2.1:1, `wideCells()`); the column's width is shared out exactly (`gridCells()`, a
  piece up to 1.25 × taller than wide or 1.5 × wider), and `JigsawGeometry::cellIn()` keeps the tabs' shape in a
  non-square cell (scaled by the shorter side, centred on its edge). So 2-5 covers are one row across the column, 6
  3 × 2, 7 4 + 3, 8 4 × 2, 9 5 + 4, no covers a 3 × 2 of tints - every grid spans the column; the gaps are equal and
  at most 90 px. The single piece and the podium are centred. The name's last line and the title keep ≥ 20 px apart; the bold line ends 24 px inside
  the column, the panel's figures start 40 px inside it. Under `STORY_MAX_BYTES`.
- **og:** under `OG_MAX_BYTES`: the covers in a 470 × 534 box on the left (44 % of the width with its margin) as
  the Story shows them - every cover (one big piece, else the grid that fills that box best: two or three in a row,
  5 as 3 + 2) and never
  scaled up past their source; on the right a 580 px column: the name (two lines before it shrinks, never under
  34 px - large text on every style), "Puzzled 2026", the identity row (a 96 px disc; the kicker and a personality's
  name one line in every locale, `OG_ONE_LINE_MIN` 34 px, a tier's line two; the full tier's why line 32 px, one
  line while it fits at 30 px, else two lines - the longest with 4-digit figures takes 30 px) and the site - no text under 30 px
  (`OG_MIN_TEXT`). The public page's link preview (`og:image`, `twitter:image`).
- **The covers are a real jigsaw** (`jigsawMosaic()`, `JigsawGeometry` outlines); a card without any cover is a
  pattern of tints - brand coral, indigo and pale ones, on Colour white, navy, indigo and soft pink (never coral on
  coral).
- **Tiers:** full - covers, the personality icon with "My puzzle personality", its name and the why line, puzzles /
  pieces / hours; short - covers, the puzzle icon, a kind line; single - the one cover as one big piece, "One puzzle, and it
  counts"; community - "Puzzles of the year" over the three podium covers (the middle one raised; two side by side,
  centred, the same height), "Our community in 2026", the community's totals, nothing of the player but name and
  code. A space-grouped figure (cs, fr: "351 708") is drawn with two no-break spaces between the groups (`GROUP_GAP`,
  ≈ 0.37 em - one space closed up in the heavy weight); the story's big figures get the same (the `figure` macro turns
  fr's narrow U+202F into U+00A0, widened by `word-spacing`; the count-up likewise). Hours "≈N" ("~" read as a minus
  at thumbnail size; Japanese "約N" with the label "計測時間"); under an hour
  minutes; none at
  all: puzzling days. A personality **without an icon file** gets the puzzle icon.
- **The site's line** ends with the player's short address (`myspeedpuzzling.com/@code`, `PuzzledCardRenderer::siteLine()`,
  `docs/features/profile-link.md`); where `#CODE` stands in place of the name, the site alone.
- **Names** follow the owner's own choices, never the viewer's: a private profile's card carries `#CODE` - unless
  the owner opened the public page past the private-profile warning (`YearRecap::$publicPageOpen`, Jan 2026-12-09:
  the page shows the name anyway), then the name; turned off, `#CODE` again. Texts shrink to fit, a name is then
  shortened at a word boundary. No co-puzzler, event or anybody else's time is on a card.
- **Fonts** (`PuzzledCardFonts`): Rubik, then a committed **Noto Sans JP subset** (`assets/fonts/NotoSansJP/`, OFL;
  Bold with Jōyō + Jinmeiyō kanji for names, Regular with Jōyō for labels - how it was cut: its README), then the
  image's Droid Sans Fallback when present. Picked by each font's `cmap`, by the letters, never the locale; a
  character no font has (an emoji) is left out, never a box.

### Signed URLs

The apps' `share` bridge downloads the image **without the WebView's cookies** (iOS `URLSession.shared`, Android
`HttpURLConnection`), so the URL says whose card it is and proves the server issued it (`PuzzledCardSignature`):

- `{version}` = `<owner id, 32 hex>-<card version, 16 hex>-<signature, 32 hex>`; signature = HMAC-SHA256 with the
  kernel secret over `puzzled-card|<owner>|<year>|<variant>|<style>|<locale>|<RecapFacts::VERSION>|<card version>`,
  128 bits; the route is `/{_locale}/puzzled/2026/card/{variant}/{style}/{version}.jpg` - a token opens only its style;
- **card version** (`PuzzledCards::versionOf()`) = a hash of everything drawn, `PuzzledCardRenderer::VERSION`, the
  style and the icon file included: a new name, privacy switched, a recompute or a new drawing = a new URL;
- only the owner gets URLs: `puzzled_card_urls(owner, recap, preview, publicPage)` (`PuzzledCardTwigExtension` →
  `PuzzledCardUrls`) is null unless the owner is the signed-in viewer - or, with `preview`, the viewer is an admin (the
  `?as=` preview's read-only share step, Jan 2026-12-09) - or, with `publicPage`, the owner's public page is open to
  this viewer (`PuzzledFeature::isPublicPageOpenTo()`): the visitor's last slide and the og meta. A public owner's
  card URL stays valid after they turn the page off - the same signed URL they share anyway, it dies with the next
  card version. A private owner's card carries the name only while the page is open, so turning it on or off is a new
  card version both ways: the old URL is a 404 at the origin (a shared cache may still hold the named card up to the
  hour of `SHARED_CACHE_SECONDS`, like a player who went private), and the switch's answer
  hands the share step the new URLs (`cards`, `applyCards()` in `puzzled_share_controller.js`).

Per request: signature → owner → recap → facts rebuilt, version + extension compared (any failure = 404): **an outdated URL is a 404 even when its file is still
kept** (a player who went private never keeps their name on an old card) → the kept file, or drawn.

**Caching:** `public, max-age=3600` (`SHARED_CACHE_SECONDS`, never immutable: a shared cache keeps an old card at most
an hour after its owner went private), not turned private for a signed-in browser (while dark, until 2026-12-11:
`private, no-store`). Kept on local disk by `CardCache` (kind `puzzled`, `cards/puzzled/<playerId>/<version>.<ext>`,
`KEEP_HOURS` = 48). A cover that cannot be had becomes a colour tile (warning logged), never a failed card.

**The covers** (`PuzzledCards::covers()`, since 2026-12-15): the internal image proxy's `puzzle_large` renditions, all
asked at once by `PuzzledCoverFetcher` (shared with the colour slide) - before, up to nine originals were read from
storage one after another, and when storage stalled the waits added up.

- **Size:** one preset for every variant, tier and style - at most 1200 px, JPEG, upright, sRGB, without metadata. The
  largest place for a 3:2 cover (a Story of two covers: 642 × 693 px with the tabs, 4 % cut off every edge) needs
  1130 px; nine covers need about 500, the single tier's big piece 785. `puzzle_medium` (400 px) is too small for almost
  every Story, and the og shrinks its grid to its smallest cover. Only a cover wider than about 3:2 on a Story of two is
  scaled up a little (2:1 needs 1507 px; the originals were capped at 1400). The same URLs for every style, so a player's
  next card finds them in the proxy's cache.
- **Time:** `COVERS_MAX_SECONDS` = 6 for all covers together (every request's `max_duration`; nine fit the client's 16
  connections). One stalled cover could take that long before (two storage timeouts of 3 s); the mosaic allows 20. Locally, with
  a server that never answers for 1 / 3 / 9 of nine covers: 6.2 / 18.6 / 55.9 s before, 6.0 s each after. The storage client's second
  try is gone with it: the proxy asks storage once, so a rendition it has not cached yet is lost when storage
  stalls for longer than the limit.
- **A picture waiting in the upload spool** (uploaded while storage was down) is unknown to the proxy: its original is
  read from the local spool, never from storage.
- **Privacy** is decided before: a secret puzzle or picture is a null path in `PuzzledCardFacts::$covers` and is never asked for.
- Against the originals the pictures look the same; a print file's CMYK now has its true colours, a transparent PNG lies on white
  instead of navy, and the From my puzzles background can settle on another of the covers' hues when two are close.
- The span `puzzled_card` / `fetch covers` (data `covers.count`, `covers.missing`) is next to `draw …` in the trace.

**A card without a cover it should have** (its path is in `PuzzledCardFacts::$covers`, but neither the image proxy - a
timeout, a 404, the placeholder - nor the upload spool gave its bytes) is incomplete
(`PuzzledCard::$complete`): answered `no-store`, so no browser, service worker or crawler keeps it, and kept on the
server only for `PuzzledCards::INCOMPLETE_KEEP_SECONDS` (2 minutes) in a file of its own, never under the complete
card's path. The first request after that draws it again, and a complete card is then kept as above. Why not zero: while
the covers cannot be had, every drawing first waits up to `COVERS_MAX_SECONDS`, and a share step asks for the same card
several times. The same limit covers a picture missing for good (the database names it, storage answers 404): at most one
drawing per 2 minutes while somebody looks, without telling a 404 from an outage
(`FailoverS3Adapter::fileExists()` answers "no" to both). A cover read from the spool counts as read. A cover without a path (no picture, or still secret) misses nothing: that card is complete.

### The community's card

Jan 2026-12-19 (for the App Store's in-app event, which sends guests and players without a solve to the story): the
share step of **a guest and of a year without a solve yet** offers the community's card, the same for everybody.
(Not the guest's Home entry card behind `puzzled_community_card_shown()` - this is the share image.)

- **Nobody's.** `PuzzledCardFacts::community()` - the snapshot's totals (puzzlers, puzzles, pieces) and its podium of
  puzzles (`GetYearRecap::forCommunity()`: secret puzzles left out, `PODIUM_MINIMUM_PLAYERS`), no name, no code, no own
  number, subject `COMMUNITY_SUBJECT` (the nil UUID - its `CardCache` folder and its jigsaw seed).
  `PuzzledCardFacts::of()` gives exactly this card for any Community-tier recap, so a player's name never reaches it
  (the image reviewer's note "the community card's top line names the player"). Where a name stands the card draws
  `puzzled.card.community_head` ("Puzzlers around the world", `PuzzledCardRenderer::headOf()`, part of the card
  version), the footer the bare site (`siteLine()`). Its kicker and numbers are the tier's as before
  (`puzzled.card.community`, `community_numbers`).
- **Unsigned URL** `puzzled_community_card` `/{_locale}/puzzled/2026/community-card/{variant}/{style}/{version}.jpg`
  (`PuzzledCommunityCardController`, `PuzzledCardUrls::forCommunity()`, Twig `puzzled_community_card_urls(year)`): the
  card is public aggregate data, so no signature - `{version}` is the card version (`PuzzledCards::versionOf()`), any
  other is a 404, so the URL space is a handful of cards (3 styles × 2 variants × 6 locales) per snapshot. No session
  (the apps' `share` bridge; in `DOWNLOAD_ROUTES`). A GET never computes the snapshot; none stored → 404. Headers as
  a player's card: `public, max-age=3600`, never immutable (it follows the snapshot), `no-store` while a cover is
  missing, `noindex`.
- **The og draws its own podium** (`drawOgPodium()`, after the blind review of 2026-12-19 failed the shared jigsaw strip -
  three wide covers joined by knobs, too thin to read): the "Puzzles of the year" plate over square tiles with gaps,
  three as a pyramid (the first on top), one or two side by side. Player og cards keep `ogMosaic()` unchanged.
- **Styles**: Light, Dark (the default) and Colour - never "From my puzzles" (they are other people's puzzles); the
  route answers 404 for it. `PuzzledCardRenderer::VERSION` was not bumped: no player's card draws differently (a bump would
  have turned every shared card URL into a 404).
- **Share step**: the same buttons; no public page switch (`cardUrls.community`), Copy link copies the site's address.
  The public page never shows it (a year without a solve has no public page).
- Guard tests: `PuzzledGateTest` (route cases), `PuzzledStoryControllerTest` (guest + no-solve share step, the card
  fetched cookieless), `PuzzledCardRendererTest::testTheCommunityCardNamesNobody()` (every locale, both variants),
  `PrivateProfileCanaryTest` (a private player without a solve shares the guest's very URL),
  `PuzzledCommunityCardControllerTest` (a podium picture or puzzle turned secret leaves the card at once), the image
  matrices.
- The card's URL follows the snapshot (recomputed about daily until the freeze): a share step left open across a
  recompute gets a 404 for its image, as a player's card does after their recap changes.

### The share slide

`templates/puzzled/slides/_share.html.twig` + `_share_buttons.html.twig` + `puzzled_share_controller.js`; in an
admin's preview the card and style chips only, read-only, with a note instead of the buttons. Round 5: on the Dark style's navy `#232a3b` with its soft coral
and indigo glows (`.pz-wash--glow`, like the intro) instead of the coral gradient, where white text reached 2.9:1 -
every text, chip and button is ≥ 4.5:1 now (the primary button white with deep coral `#c8314a` text, 5.3:1; the
secondary ones translucent white; the quiet row white). Japanese gets a font stack with bold weights (Hiragino Sans,
Noto Sans JP, Yu Gothic …) and 700/800 for the headline and the buttons. The whole step fits a phone down to 360x740 (2026-12-09, after
Jan saw the Close button cut off and a picker without a picture): the title, then a column that takes the rest -

- **Preview** of the chosen Story card: the very signed JPEG the buttons share, 9:16, rounded with a soft shadow, as
  tall as the slide allows (about 380-435 px at 390x844, 295-350 px at 360x740 - Japanese the lowest), not a link. Its alt says what
  the card says (`puzzled.share.preview` with `PuzzledCardRenderer::describe()`: the bold line - with the why line
  after it on the full tier - and the numbers).
  Round 7 (no grey flash): once the default card is fetched, the other offered styles' Story cards are fetched one
  after another (`warmOthers()`: only on the share slide, only the owner's - nobody else gets URLs - sequential,
  aborted on disconnect; each card fetched once, a pick and the buttons share it), so a switch is an instant
  cross-fade (the fetched file shown as an object URL). A card not here yet when tapped: the shown card stays at full
  opacity and only the tapped chip shows a small turning ring in its swatch (after 150 ms), then the cross-fade. The
  first card's load shimmers only after 150 ms. The box has its size before the picture is there - no layout jump. Status messages ("Image copied") are a pill over it.
- **Card style**: radio chips in one row, a swatch and a short label each (`puzzled.share.style.*`, "My puzzles" =
  `covers_short`; the full name is the radio's accessible name); the row is exactly as wide as the buttons and
  scrolls sideways inside that column when a translation needs more, never past it. Every control has a ≥ 44 px
  tall hit area (round 7): a chip's label is 44 px with a slimmer pill drawn in it, the primary button 48 px, Copy
  image / Copy link 44 px, Watch again / Close 44 px - the preview gives up the height (≥ 295 px at 360x740 in
  Japanese). The "My puzzles" swatch is the card's dusky wine → plum.
  From my puzzles checked when the card has a cover picture, else Light (`PuzzledCardUrls::offered()` /
  `defaultStyle()`). Picking one makes its signed URL the one the preview, Share, Save, Copy image and the apps'
  `share` bridge use, and fetches it at once.
- **One primary button**, then **Copy image + Copy link** side by side (smaller, Copy image only where the browser
  can write images), then **Watch again + Close** as a quiet text row (Close only on the web). The primary button:

- **Apps** (the shell advertises the `share` bridge component): Share - the native share sheet gets the
  signed URL; if the bridge cannot be reached, the web buttons appear - never a dead tap. `puzzled_card` is in
  `NativePathConfiguration::DOWNLOAD_ROUTES`, so a card URL is never a WebView visit.
- **Web with file sharing** (`navigator.canShare({files})`): Share; the image is fetched as soon as the slide shows
  (Safari drops the tap's user activation across a slow fetch).
- **Otherwise:** Save image (download link). Copy image is a `ClipboardItem` with a Promise (a JPEG turned into
  PNG); Copy link copies the owner's **public page** once it is open, else the **site's address only** (the story's URL
  is personal).
- **Public page switch** under the buttons ("The public page"): a row "Public page" with a line saying what it means
  and a switch (`role="switch"`, ≥ 44 px), off by default. Without JavaScript a form with a button. Its JSON answer
  carries the card URLs as they are after the switch (a private owner's card changes with it - "Signed URLs"); the
  chips, buttons and preview take them.

## Personality icons

The eight personalities show the **approved achievement-badge icons** of the same meaning (Jan 2026-12-09: the first,
hand-drawn emblems read as generic icon-pack art, so the year in review speaks the badges' MSP style instead).
`tools/puzzled-art/personality_icons.py` copies `tools/badge-art/icons/svg/<icon>-msp.svg` (MSP coral colourway) to
`public/img/puzzled/personality/<key>.{svg,png,webp}` - SVG for the story, PNG 1024 for the share cards, WebP 512.
The files are the icon only; the story and the cards draw it on a white disc.

| key | name (en) | badge icon |
|---|---|---|
| weekender | The Weekend Puzzler | weekend-puzzler (the sofa) |
| explorer | The Explorer | brand-explorer (the brand tag) |
| event_regular | The Event Regular | competitor (the trophy) |
| no_peeking | The No-Peeker | unboxed (the crossed-out eye) |
| team_player | The Team Player | team-spirit (the group) |
| zen | The Zen Puzzler | zen-puzzler (the lotus) |
| steady | The Metronome | steady-hands (the calendar of ticks) |
| marathoner | The Marathoner | marathoner (the mountain) |

- **One geometry source:** `JigsawGeometry` is the only place piece shapes come from (the story via
  `puzzled_piece_path()`, `puzzled_grid_lines()`, `puzzled_cell()`; the cards). `JigsawGeometryTest` proves the shape
  (one centred tab or blank per inner side, flat border, shared edges). Never a piece by hand or AI.

## The image quality gate

An image ships only after passing it; one that does not is cut, never shipped "almost good". The personality icons
passed the badges' own gate (`tools/badge-art/qa.py`); the cards' outcome is recorded in `docs/TODO.md`.

1. **Automatic checks:** cards `PuzzledCardRendererTest` (sizes and file limits, empty safe zones, every glyph in a font that has
   it, texts inside their boxes, contrast ≥ 4.5:1 - every tier and locale, long / private / CJK names, noisy covers).
2. **Visual check** in a browser, in the real context (the slide on a phone, the card full size and as a thumbnail).
3. **An independent reviewer** that did not make the image scores 1-5: **clear** (readable at first sight),
   **on-style** (the MSP illustration style), **geometry** (every piece exact), **clean** (no AI tells: melted shapes,
   extra knobs, garbled letters), **kind** (not offensive in any locale), **legible** (where there is text). Pass =
   every score ≥ 4; any score ≤ 2 is a hard fail.
4. A few fix rounds, then the image is cut (a card variant → a simpler layout or none).

## Who gets a story

**Every signed-in player** (the gate, `PuzzledStoryAvailability::isStoryFor()`), and **a guest the community's year**
(Jan 2026-12-19, for the App Store's in-app event "Puzzled 2026", whose deep link opens the Home - `/app/home`,
`AppHomeLinkController`, a universal link / App Link of tab `home`; until then a year without a solve had no story and
a guest went to the sign-in):

- **A year with a solve** (`HasYearInPuzzles` - one EXISTS over `YearRecapPersonResults::sqlOfPlayer()` with
  `is_solve`, the tier's own definition): the full / short / single story.
- **A year without a solve yet** - the community tier (`StoryPlan`: intro → community → invite → share): the community's
  year, then "There's still time: every puzzle you add by 15 January fills in your story" with "Add a puzzle". The
  share step offers the community's card ("The community's card" - nothing of the player to draw), no public page (its page and its switch
  ask `hasYear()`). The Hub card says it too (`puzzled.entry.card_empty`). The first solve shows at once: a player's
  recap is stale before the freeze as soon as they added a result of their own after it was computed
  (`RecapFreshness`, `GetYearRecapState::hasResultTrackedAfter()`). Unfinished, suspicious and secret-puzzle results are
  no solve. An admin's `?as=` preview of such a player shows the same, without "Add a puzzle".
- **A guest** (`PuzzledFeature::isCommunityStoryFor()`, `PuzzledStoryPage::renderCommunity()`): the community tier with
  nobody's facts (`GetYearRecap::forCommunity()` - the snapshot's totals and podium only), no owner (the header is
  "Puzzled 2026" with the piece), the community's card on the share step, no QR; the invite slide "See your own year" signs in and comes back - the
  web's `/login?return=`, the apps' "Sign in to continue" page (`native_sign_in_required`, as `LoginEntryPoint` sends
  a guest). `private, no-store`, `noindex` - the same URL is a player's own year once signed in.

`hasYear()` is kept per request (`ResetInterface`).

## Entry points

All behind `puzzled_visible()` (every signed-in player), but the guest's card:

- **All of them leave after 15 January 2027** (Jan 2026-12-19: the cards and the menu row; `PuzzledFeature::ENTRIES_LAST_DAY`,
  `areEntriesInSeason()`). The story, its address, shared links and pictures and the frozen facts stay for whoever has the
  link. **Two different moments:** the facts freeze for everybody at once, 16 January 00:00 UTC (`freezesAt()`); the ways in go
  by the viewer's own day - a player's time zone, Prague for a guest and for a player who has not said one. So in Auckland
  the row is gone 13 hours before the freeze, in Los Angeles 8 hours after it.
- **Menu row** "Puzzled 2026 - your year in puzzles" (`templates/_account_menu_items.html.twig`, icon
  `bi-calendar-heart`): the web avatar dropdown, the apps' "You" page, an older shell's More page. No × of its own.
- **Card** `templates/puzzled/_entry_card.html.twig` on the **Hub** (the signed-in Home of web and apps), since
  2026-12-26 nowhere else (Jan; until then on the own profile too). A year without a solve yet says "No puzzle finished in 2026 yet? There's still time". The whole card is the year's colour: soft coral, plum and
  indigo blobs drifting slowly like a lava lamp on navy (`_puzzled-entry.scss`; still with reduced motion; dim enough
  that white text keeps 4.5:1), white text, no arrow (only the × in the corner - the whole card is the link), the site's puzzle icon (Jan 2026-12-09: no sparkles - they
  read as "AI"). The title is a stretched link. **×** hides the card for good for this player, on every
  device (`HintType::Puzzled2026Entry` through `dismiss-hint`; `puzzled_entry_shown()` = gate AND not hidden); its
  label says where the story stays: the account menu.
- **The guest's card** `templates/puzzled/_community_card.html.twig` (`puzzled_community_card_shown()`, the same look,
  no ×): the web homepage (above "Today in the community") and the apps' guest Home (`native/welcome.html.twig`) -
  "Our community's year in puzzles, in one short story", the story's URL (the community's year for a guest). Anonymous
  pages are shared-cached: the card is the same for every guest.
- **No announcement modal** (Jan 2026-12-11): the Hub card announces the story. One was built behind
  `PUZZLED_2026_ANNOUNCEMENT` and removed before it was ever switched on (feature_flags.md "Retired").

`PuzzledEntryPointsTest`: every entry point per viewer.

## Translations

`puzzled.*` keys in all six catalogues (en, cs, de, es, fr, ja); the brand goes in through `%name%` or as the literal
"Puzzled 2026", never translated. `PuzzledMessagesTest`: every key in every locale, the same placeholders, the name
unchanged. `OnlinePluralMessagesTest` (root `puzzled.`) renders every plural for every count in every locale.
Personality names in cs/de/es/fr use the generic masculine, like the site's badge names.

## Privacy guarantees

- Payloads are ids and numbers, resolved per viewer by `GetYearRecap`; cards follow the owner's own privacy (a
  private owner's name only while their public page is open).
- Never shown: custom field values, copy photos (the story shows the puzzles' own pictures), the year of birth, the
  time zone, members-only numbers, suspicious times, anybody else's time.
- **Canary tests** with a Puzzled case: `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`,
  `TrackerlessTimeCanaryTest`, `CustomValuesPrivacyCanaryTest`, `CopyPhotosPrivacyCanaryTest`. **Coverage lists**:
  `BlocklistQueryCoverageTest`, `SeriesPickQueryCoverageTest`, `TrackerlessTimeQueryCoverageTest`,
  `SolvingTimeReadersAreClassifiedTest`, `DatePrecisionCoverageTest`.
- A new surface showing recap data goes into the matching canaries. The colour mosaic shows only puzzles' catalogue
  pictures (never a copy photo, no player), resolved at read time like every puzzle of the story
  (`GetYearRecapTest`, `PuzzledStoryControllerTest`).

## The public page

Jan 2026-12-09: a player may open their whole story to anybody with the link - opt-in, per player, off by default.

- **The switch** is on the owner's own share step (never in an admin's preview): `puzzled_public_switch` (POST, CSRF,
  sent by `fetch` with a JSON answer `{open, url, cards}`, a 303 back to the story without JavaScript) dispatches
  `ChangePuzzledPublicPage` → `ChangePuzzledPublicPageHandler` (the controller decides nothing). Off → the page is a
  404 at once. Turned on, Copy link copies the page's URL (`/{locale}/puzzled/2026/{code}`), the line says "Anyone
  with the link can watch your Puzzled 2026"; off it says "Off - only you can watch your Puzzled 2026".
- **A private owner** may open it too, but first answers a warning **inside the step** (`role="alertdialog"`, never a
  browser dialog): "Your profile is private - with the public page on, anyone with the link can watch your Puzzled
  2026: your name, your puzzles and your numbers. Your profile itself stays private." Without the confirmation the
  handler throws `PrivateOwnerMustConfirmPuzzledPublicPage` (JSON 409 `{confirm: true}`, the warning shows). The
  confirmation is stored (`public_page_confirmed_while_private`): **a public owner who later goes private gets a
  closed page** until they confirm (`PlayerYearRecap::isPublicPageOpen()`, the same rule in SQL in `GetYearRecap` and
  `GetPuzzledPublicPage`). Turning it off clears the confirmation.
- **The page** `puzzled_public` `GET /{_locale}/puzzled/2026/{code}` (code case-insensitive) renders the same story
  (`PuzzledStoryPage`, mode `PuzzledStoryMode::PublicPage`): the guess and the last piece stay playable, a bar "The
  year of NAME" (`player_display_name()`), the last slide in the third person ("That was the 2026 of NAME - and
  what did your year look like?"); every other slide speaks **about the owner by name** ("Voice of the public page"
  below). Never the owner's share buttons, chips or switch. The last slide shows
  the owner's default Story card (the signed JPEG, read-only), then **"See your own Puzzled 2026"** (`puzzled_story`:
  a guest goes through the sign-in and back; shown also to a signed-in viewer with a story) or "Discover
  MySpeedPuzzling" (a signed-in viewer without a solve this year), and Watch again. Close leads to the homepage; the
  desktop QR code to the public page.
- **Gate, one 404 for every refusal**, decided before anything says whether the code exists:
  `GetPuzzledPublicPage::byCode()` with the viewer → `isPublicPageOpenTo()` = opted in (+ confirmed when private) and
  no block between owner and viewer; then the owner by `GetPlayerProfile` and a solve of the year (`hasYear`).
  `X-Robots-Tag: noindex` + `<meta name="robots" content="noindex">`, `private, no-store`; not in the sitemap, no
  JSON-LD.
- **Link preview:** `og:title` / `<title>` "NAME's Puzzled 2026", a description, `og:url`, `og:image` = the owner's og
  card 1200×630 (signed URL), `twitter:card` `summary_large_image`.
- **Whose rules:** the owner's own data as the owner sees it - their name even when the profile is private (they
  opted in past the warning). Everybody else follows the **viewer** (`GetYearRecap` with the viewer's
  `HiddenPlayers` / `PrivateProfileAccess`): a private co-puzzler stays masked for a guest or a stranger (no id, code,
  name, link or avatar); drafts, secrets and opt-outs as anywhere.
- **Blocks (decision):** a block between owner and viewer, **either way**, is a 404 for that viewer - like a gallery
  shared by link (`GetGallery`); a guest cannot be checked (a blocked player signed out sees the page - the link is
  public by the owner's choice). A co-puzzler **the owner blocked** is left out of the public view for everybody (the
  owner's own story does not name them; `GetYearRecap::forOwner(publicPage: true)`), one the viewer blocked for that
  viewer.
- **The colour mosaic** is served to whoever may watch the opened page (`PuzzledMosaicController` asks
  `isPublicPageOpenTo()` after `isMosaicServedTo()`).
- **The cards carry the name the page shows** (Jan 2026-12-09): a private owner's og/Story card is `#CODE`, but the
  name while the page is open (turned on + confirmed, `YearRecap::$publicPageOpen` in `PuzzledCardFacts::of()`); the
  name is in the card's version hash, so the switch changes every card URL both ways ("Signed URLs").
- **Apps:** `puzzled_public` is in `FULL_SCREEN_STORY_ROUTES` (the full-screen modal like the story). It is not in the
  apps' universal links (`NativeAppLinks`), so a shared link opens in the browser.
- Tests: `PuzzledPublicPageTest`, `ChangePuzzledPublicPageHandlerTest`, `PuzzledGateTest` (both routes), the six
  canaries' public-page cases, `BlocklistQueryCoverageTest` (`GetPuzzledPublicPage` allow-listed).

### Voice of the public page

Jan 2026-12-09: a visitor read "You puzzled with friends" as said to them. On the public page every text that says
"you"/"your" to the owner - in any of the six languages - is said **about the owner by name** (or neutrally) instead.
`story.html.twig` sets `voice` (`puzzled.story.` for the owner and an admin's `?as=` preview, `puzzled.visitor.` on the
public page) and `ownerName` (`player_display_name()`, escaped like every `|trans` - never `|raw`); the slides ask
`(voice ~ '<slide>.<key>')|trans({'%player%': ownerName, …})`. `puzzled.visitor.*` mirrors the story's paths for the
keys that need it (a key some language needs exists in all six, e.g. cs `together.most_often` "po tvém boku"). The
personality's line is the share card's (`puzzled.card.line.<key>`, already written for whoever sees it), its why
`puzzled.visitor.reason.<key>` (cs "z celkových 40" - "z/ze" never depends on the number). Texts that address the
person tapping stay as they are ("Tap to start", "Take a guess!", the drag hint, "And what did your year look like?").
The admin's preview keeps the owner's own wording - it shows the story as the owner sees it. Not reached on a public
page and left alone: `intro.kicker_community`, the `invite` slide (no story without a solve).

Names: no gendered form for the owner (we do not know it) - cs "hráče %player%" (the site's generic masculine, as the
bar "Rok hráče X") or "%player%: …", present tense ("%player% má na kontě", never "poskládal(a)"); fr passive or
"a posé" (avoir, no agreement); es/fr possessives agree with the thing ("su historia", "son histoire").

| Key (`puzzled.visitor.`) | Owner (en) | Visitor (en) |
|---|---|---|
| `intro.kicker` | NAME, this was your [Puzzled 2026] | This was NAME's [Puzzled 2026] |
| `pieces.question` | How many puzzle pieces did you put together in 2026? | How many puzzle pieces did NAME put together in 2026? |
| `pieces.placed`, `pieces.feedback.*` | (Spot on! / Even more! / A bit fewer!) You put together | (…) NAME put together |
| `hours.days`, `hours.days_only` | That is 2 days and 3 hours, if you had done it all in one go. | All in one go, that would be 2 days and 3 hours. |
| `calendar.kicker` | Your 2026, month by month | NAME's 2026, month by month |
| `calendar.best_month` | May was your busiest month. | May was the busiest month. |
| `colours.kicker` | Your year in colour | NAME's year in colour |
| `colours.caption` | Every puzzle of your year, sorted by colour. | Every puzzle of the year, sorted by colour. |
| `first_last.title` | Your first and last puzzle of the year | NAME's first and last puzzle of the year |
| `first_last.still_time` | There's still time to change the last one. | The year is not over yet - the last one may still change. |
| `biggest.kicker` | Your biggest one | NAME's biggest one |
| `speed.kicker` | Your fastest 500-piece puzzle | NAME's fastest 500-piece puzzle |
| `speed.new_best` | A new personal best. Your best before was … | A new personal best. The best before was … |
| `speed.first_best` | Your first 500-piece time, and already your personal best. | The first 500-piece time, and already a personal best. |
| `speed.waiting` | Your best ever, …, is still waiting to be beaten. | The best ever, …, is still waiting to be beaten. |
| `together.title` | You puzzled with friends this year | NAME puzzled with friends this year |
| `together.most_often(_one)` | Most often with … (cs "po tvém boku") | the same (cs "Nejčastěji spolu u puzzlí: …") |
| `last_piece.title` | Place it to find your puzzle personality | Place it to find NAME's puzzle personality |
| `last_piece.personality` | Your puzzle personality | NAME's puzzle personality |
| `last_piece.what` | Picked from your year: the habit where you stood out most among puzzlers. | Picked from NAME's year: the habit that stood out most among puzzlers. |
| (`puzzled.card.line.<key>`) | You go for the big ones. | Going for the big ones |
| `reason.<key>` | 12 of your 40 puzzles were at events | 12 of 40 puzzles were at events |
| `see_you.text` | Every puzzle you add … into your 2027 story. | Every puzzle NAME adds … into the 2027 story. |
| `single.kicker` | In 2026 you finished | In 2026, NAME finished |
| `community.kicker` | You and 1,234 puzzlers placed | NAME and 1,234 puzzlers placed |
| `community.percentile` | You finished more puzzles than about 80% of them. | NAME finished more puzzles than about 80% of them. |

`PuzzledPublicPageTest::testThePublicPageSpeaksAboutTheOwnerNeverToYou` reads every slide but the last (and the guess's
answers) for "you"/"your", and the owner's own story for its own wording.

## Computing recaps from the console

`php bin/console myspeedpuzzling:puzzled:compute [--year=2026] [--player=CODE]` (`ComputePuzzledRecapsConsoleCommand`)
dispatches the same messages a page does (community, then one player or everybody with a solve), each only while
stale; a failing player is logged and skipped, the run then fails. **Not scheduled** - an optional warm-up.

## Launch

Launched 2026-12-11 by removing the flag `PUZZLED_2026` (no migration, no cron, no app build); the recaps of
everybody with a 2026 solve were warmed up the same day with `myspeedpuzzling:puzzled:compute`. No announcement modal.

## Not built

- The share variants Collectible card, Receipt and Colour poster.
- The colour mosaic as a share image (a 5th style "Mosaic" on the share step).
- Sound in the story.
- Slides for the stored but unshown facts (theme stickers, brands, first tries).
