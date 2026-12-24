---
paths:
  - "src/**/*Puzzled*"
  - "src/**/Puzzled/**"
  - "src/**/*YearRecap*"
  - "templates/puzzled/**"
  - "assets/puzzled/**"
  - "assets/puzzled_story.js"
  - "assets/styles/puzzled_story.scss"
  - "assets/fonts/NotoSansJP/**"
  - "tests/**/*Puzzled*"
  - "tests/**/Puzzled/**"
  - "tests/**/*YearRecap*"
  - "docs/features/puzzled-2026.md"
---

# Puzzled 2026 (the year-in-review story)

Loaded automatically when you read or edit files of this area. Design of record (as built):
`docs/features/puzzled-2026.md`; live for everybody since 2026-12-11 (`docs/features/feature_flags.md` "Retired:
`PUZZLED_2026`"); no announcement modal - the Hub card announces it (`PUZZLED_2026_ANNOUNCEMENT` retired);
loose ends and cuts: `docs/TODO.md` "Puzzled 2026". The icon copy script is `tools/puzzled-art/personality_icons.py`. Update
the doc and this file when behaviour changes.

## Rules that must hold

- **`PuzzledFeature` is the only gate.** Every controller, link, menu row and share link asks it (`isVisibleTo()`,
  `isCommunityStoryFor()`, `isMosaicServedTo()`, `isPublicPageOpenTo()`, `isCommunityCardServed()`, `isAdmin()`; Twig `puzzled_visible()`,
  `puzzled_community_card_shown()`) - never a role check or `is_granted` of its own. Refusals are a **404**
  (`NotFoundHttpException`), never a 403; a guest opening the story gets the community's year ending in "sign in to see
  your own" (Jan 2026-12-19); a guest gets no trace of the own-story entry points (the guest's card is its own). A new `puzzled_*` route fails `PuzzledGateTest` until it has its entry in `ROUTES` (guest /
  player / admin).
- **Privacy is resolved at read time.** `player_year_recap.payload` / `year_recap_community.payload` hold ids and
  numbers only (raw co-puzzler ids, blocked and private ones included). Only `GetYearRecap` reads a payload - it
  applies `HiddenPlayers`, `PrivateProfileAccess` (masked rows carry no id, code, name, link or avatar anywhere in the
  markup), `IsCompetitionPubliclyVisible`, secret puzzles/pictures, the streak and ranking opt-outs. Never
  `SELECT payload` anywhere else, never put a name or a viewer-dependent fact into a payload.
- **Every new surface showing recap data goes into the canaries** - `BlocklistCanaryTest`,
  `PrivateProfileCanaryTest`, `DraftCanaryTest`, `TrackerlessTimeCanaryTest`, `CustomValuesPrivacyCanaryTest`,
  `CopyPhotosPrivacyCanaryTest` (each has a Puzzled story case) - and a new statement into the coverage lists it
  touches (`BlocklistQueryCoverageTest`, `SeriesPickQueryCoverageTest`, `TrackerlessTimeQueryCoverageTest`,
  `SolvingTimeReadersAreClassifiedTest`, `DatePrecisionCoverageTest`). A `|raw` translation carrying a name goes into
  `HtmlEscapingCanaryTest`.
- **Card URLs are signed** (`PuzzledCardSignature`) because the apps' `share` bridge downloads the image **without
  cookies** - the URL must say whose card it is and prove the server issued it. Only the owner gets them
  (`puzzled_card_urls()` is null for anybody else) - except an admin's `?as=` preview (`preview` argument: card and
  chips read-only, never a button) and the visitor
  of an opened public page (`publicPage` argument, asks `isPublicPageOpenTo()`: the last slide's card + og meta). The controller rebuilds the
  facts on every request: an outdated version is a 404 even when the file is still kept (a player who went private,
  or a private owner who closed the public page, never keeps their name on an old card). The signature is the card's
  only gate (no session). Cache: `public, max-age=3600`, never immutable (`no-store` when a cover could not be read).
- **Personality icons come only from `tools/badge-art`** (copied by `tools/puzzled-art/personality_icons.py`, no AI)
  and ship only after the **image quality gate** (doc "The image quality gate": automatic checks + an independent
  blind reviewer, every score ≥ 4). An image that fails is cut, never shipped "almost good". Piece shapes come only
  from `JigsawGeometry` - never drawn by hand or by a model.
- **"Puzzled 2026" is never translated** - the brand goes in through `%name%` or as the literal; `PuzzledMessagesTest`
  checks it.
- **Texts in all 6 locales** (en, cs, de, es, fr, ja) under `puzzled.*`, the same placeholders
  (`PuzzledMessagesTest`), every plural rendering for every count (`OnlinePluralMessagesTest`, root `puzzled.`). Never
  "suspicious" or "rival"; personality names praise a habit, never skill, speed, age, body or gender.
- **The public repo:** no real player's data, covers or production numbers in code, tests, fixtures or docs. Tests seed
  made-up players (`tests/Puzzled/YearRecapSeeding.php`).

## Gate and routes

- `PuzzledFeature` (`src/Services/Puzzled/`): `isVisibleTo(?PlayerProfile)` = signed in (an admin too);
  `isMosaicServedTo($viewer, $ownerId)` = admin, or the viewer owns the year (the session decides - the story page
  asks; also served to whoever may watch the owner's opened public page); `isAdmin()` (the `?as=` preview);
  `isPublicPageOpenTo(PuzzledPublicPage)` = the owner opted in (a private owner also confirmed the warning) AND no
  block between owner and viewer, either way - anybody, guests too.
- `puzzled_story` `GET /{_locale}/puzzled/2026` (`PuzzledStoryController`): always the signed-in player's own year;
  a guest → the community's year (`PuzzledStoryPage::renderCommunity()`: `owner` null, `GetYearRecap::forCommunity()`,
  the community's card, no QR, the invite slide signs in - web `/login?return=`, apps `native_sign_in_required?return=` - and back). `?as={code}` = an admin's read-only preview (404 for anybody else before the code
  is read; "Admin preview" bar, no share buttons, no phone QR). `private, no-store`, `noindex`.
- `puzzled_public` `GET /{_locale}/puzzled/2026/{code}` (`PuzzledPublicPageController`, code case-insensitive): the
  owner's opt-in public page (doc "The public page") - the same story via `PuzzledStoryPage` (mode `PublicPage`),
  read-only, bar "The year of NAME", never the owner's share controls. Every refusal is the same 404 before the code
  is revealed: `GetPuzzledPublicPage::byCode()` + `isPublicPageOpenTo()` → owner → `hasYear`. Admins too see only
  opted-in pages here. `private, no-store`, `noindex` (header + meta), og meta with the og card, no JSON-LD.
  Owner data as the owner sees it (their name even when private); everybody else by the VIEWER's rules; co-puzzlers
  the owner blocked are left out for everybody. **The slides speak about the owner by name, never to "you"**:
  `story.html.twig` sets `voice` (`puzzled.story.` / `puzzled.visitor.` on the public page) + `ownerName`; every text
  saying "you" to the owner in ANY locale has a `puzzled.visitor.*` twin with `%player%` (doc "Voice of the public
  page"; the personality line = `puzzled.card.line.*`). Owner's story and `?as=` keep `puzzled.story.*`. No gendered
  form for the name (cs "hráče %player%" / present tense).
- `puzzled_public_switch` `POST /{_locale}/puzzled/2026/public-page` (`PuzzledPublicPageSwitchController`, stateless
  CSRF `puzzled_public_page`): dispatches `ChangePuzzledPublicPage`; JSON `{open, url, cards}` (`cards`: the Story URLs after the switch - a private owner's card version changes
  with it; `applyCards()` swaps them) / 409 `{confirm}` (a private
  owner without the confirmation, `PrivateOwnerMustConfirmPuzzledPublicPage`) / 422 bad token, or a 303 without JS.
- `puzzled_card` `GET /{_locale}/puzzled/2026/card/{story|og}/{light|dark|colour|covers}/{version}.jpg`
  (`PuzzledCardController`), `noindex`; the style is signed.
- `puzzled_community_card` `GET /{_locale}/puzzled/2026/community-card/{story|og}/{light|dark|colour}/{version}.jpg`
  (`PuzzledCommunityCardController`, Jan 2026-12-19; doc "The community's card"): the share card of a guest and of a
  year without a solve - **nobody's** (`PuzzledCardFacts::community()`: snapshot totals + podium, no name/code, subject
  `COMMUNITY_SUBJECT`; `of()` returns it for every Community-tier recap), "Puzzlers around the world"
  (`puzzled.card.community_head`, `headOf()`) where a name stands, the bare site below; its og draws the podium as
  plate + square tiles (`drawOgPodium()`), never the players' jigsaw strip. Unsigned (aggregate data):
  `{version}` = the card version, anything else 404; never "From my puzzles"; gate `isCommunityCardServed()`;
  `puzzled_community_card_urls(year)` in Twig; `cardUrls.community` hides the public switch. In `DOWNLOAD_ROUTES`.
  Not to be mixed up with `puzzled_community_card_shown()`: that is the guest's Home entry card ("The guest's card"),
  this one the share image.
- **No solve of the year yet = the community tier** (Jan 2026-12-19, for the App Store's in-app event - it had no
  story before): intro → community → invite ("There's still time: every puzzle you add by 15 January…", "Add a puzzle")
  → share with the community's card. `PuzzledStoryAvailability::isStoryFor()` = the gate only; `hasYear()` (`HasYearInPuzzles`,
  memoized) decides the entry card's words (`puzzled_has_year()`), the public page and its switch (404 without a solve).
  The first solve shows at once: `RecapFreshness` - stale before the freeze once the player added a result of their own
  after the recap was computed (`GetYearRecapState::hasResultTrackedAfter()`).
- `puzzled_mosaic` `GET /{_locale}/puzzled/2026/mosaic/{playerId}/{version}.webp` (`PuzzledMosaicController`): the
  colour slide's picture; version = `PuzzledMosaic::versionOf()` (an old one is a 404 even when kept), `private,
  no-store`, `noindex`.
- **The Home link** `app_home_link` `GET /app/home` (`AppHomeLinkController`, locale-free, one redirect: a player's
  Hub, an apps guest's welcome page, a web guest the homepage; `private, no-store`, noindex): the in-app event's deep
  link - a universal link / App Link of tab `home` (`NativeAppLinks::ROUTES`, the Android manifest's `android:path`).
- **The guest's card** `templates/puzzled/_community_card.html.twig` behind `puzzled_community_card_shown()`: the web
  homepage and the apps' guest Home (`native/welcome.html.twig`), no ×, the same for every guest (shared cache).
- **The cards and the menu row leave after 15 January 2027** (`PuzzledFeature::ENTRIES_LAST_DAY`, `areEntriesInSeason()`): by
  the player's own day, a guest's by Prague's. The story, its address and shared links stay. Not the freeze's moment (UTC).
- Entry points, all behind `puzzled_visible()`: the menu row in `templates/_account_menu_items.html.twig` (web
  dropdown, the apps' "You" page, an older shell's More page), `templates/puzzled/_entry_card.html.twig` on the Hub
  and on the player's OWN profile only (`PuzzledEntryPointsTest`). Web links carry `data-turbo="false"`. The card
  asks `puzzled_entry_shown()` (the gate AND not hidden): × hides it for good per player (`HintType::Puzzled2026Entry`,
  dismiss-hint); the menu row (icon `bi-calendar-heart`, never sparkles) stays when the card is hidden.

## Data

- Tables `player_year_recap` (`PlayerYearRecap`, unique player + year, CASCADE; `public_page_enabled(_at)` +
  `public_page_confirmed_while_private` = the public page's switch, only through `ChangePuzzledPublicPageHandler`;
  open = `isPublicPageOpen()`, the same rule in SQL in `GetYearRecap` / `GetPuzzledPublicPage`) and `year_recap_community` (`YearRecapCommunity`, one row per year).
- **On demand, no cron:** `EnsureYearRecap::ensure()` before the story renders - community first, then the player -
  each a message handled at once in its own transaction (`ComputeYearRecapCommunity`, `ComputePlayerYearRecap` + their
  handlers). A card GET never computes.
- **`RecapFreshness`** is the one staleness rule: missing or another `RecapFacts::VERSION` → stale (always); 24 h until
  the **freeze on 16 Jan of the next year, 00:00 UTC** (Puzzled runs through 15 January - Jan 2026-12-19); a
  player's recap is also stale once they added a result of their own after it was computed; after it only a recap computed before the freeze is recomputed
  (once). **Bump `RecapFacts::VERSION`** with every change of a calculation or a payload's shape.
- **`YearRecapLocks`**: transaction-scoped advisory locks (never session-level - FrankenPHP workers keep connections);
  handlers ask freshness again after locking; the community compute only tries its lock and readers use an older
  snapshot meanwhile.
- **One SQL source:** `YearRecapPersonResults` (`sqlOfPlayer()`, `sqlOfEveryone()`, `sqlHabits()`) - a player's habits
  and the community distribution use the same expression. Person-result = the tracker's row + one per other registered
  team member; a deleted member id is nobody; an unclaimed imported result is nobody's but counts in community totals.
- **What counts:** never suspicious, never a secret puzzle, year by `COALESCE(finished_at, tracked_at)`; unfinished =
  pieces but no solve (`CountsAsSolve`); imported event results are solves, never times (no seconds, no speed, out of
  `zen`); speed = the fastest solo 500-piece own time vs the player's own earlier best only (before the year, else the year's own times before the fastest - "your first 500-piece time" only when it truly is, `RecapFacts::VERSION` 6); a result known only to its
  month/year never shows a day (`DatePrecision`); active days and the streak are the calendar's own
  (`GetPlayerActivityCalendar`, `ActivityCalendarStreakCalculator`). Never custom values, birth year, time zone, copy
  photos or members-only numbers.
- Payload keys: doc "Payload keys". `themes`, `brands`, `distinctPuzzles`, `firstTries` are stored but not shown
  (`brands` only as the explorer's reason, from `habitCounts`).
- **The colour slide** (doc "The colour slide"): `colours.puzzles` = every distinct puzzle with a non-secret picture
  `{puzzleId, hex?}` (dominant colour of its analysis); `GetYearRecap` drops a puzzle or picture secret by now
  entirely; no known chip → no slide. `PuzzledMosaicRenderer`: a square grid on the body's edges clipped by one
  `JigsawGeometry` piece (one cover per cell, never repeated; leftovers/slivers = shaded neighbour colour);
  `MosaicOrder` sorts by dominant colour (hue across, light to dark down a column, ≤ 600 sampled evenly); covers via
  `PuzzledCoverFetcher` (16 at once), the dev proxy's "?" placeholder = no cover; chips show
  `RecapColourChip::SWATCHES`, never a covers' colour. **Bump `PuzzledMosaicRenderer::VERSION`** when its drawing
  changes.

## Personality

- 5+ solves only (`PuzzledTier::FULL_FROM_SOLVES`). `PersonalityCalculator::pick()`: each of the eight habit ratios
  ranked by `percent_rank()` against the community (`RankDistribution` reproduces Postgres exactly), the highest wins,
  ties by `PuzzledPersonality` case order - **never reorder the cases**, add new ones at the end.
  **The Polisher (`perfectionist`, not-a-1st-try share) was dropped 2026-12-09** (the "1st try" box is left unticked
  by many - it mislabelled them): case, habit, counts, texts, icon gone (`RecapFacts::VERSION` 5); an older payload's
  `perfectionist` is never asked for and `GetYearRecap::oneIn()` sums only today's personalities.
  `zeroRanksNobody()`: a habit the player does not have ranks 0 for event_regular, team_player, marathoner, zen,
  no_peeking. Habit values rounded to `YearRecapPersonResults::HABIT_SCALE` in SQL. `PersonalityParityTest` pins it.
- **The reveal says why**: the player's own number for the winning habit (`habitCounts` → `YearRecap::personalityReason`,
  never shown for a count of 0, never worded as a majority - the pick is relative; the share cards say it too, "Share images") and what a personality is (doc
  "Why this one"). `sqlHabits()` and `sqlHabitCounts()` share one expression per habit (`habitHits()`) - change both
  through it, never one alone.
- "About 1 in N puzzlers got this one too" from the snapshot's `personalities`; "more puzzles than N %" only from 50 % (cap 99) and
  never with the ranking opt-out.

## The story page

- `StoryPlan::of()` picks slides per tier (`PuzzledTier`: full 5+, short 2-4, single 1, community 0); **a slide without
  its facts is not rendered** - never an empty slide. Intro first, share last, community before the end.
- Waiting slides (`StoryPlan::WAITING`: the guess, the last piece): the first Next resolves them (no skipped reveal),
  the second moves on; Watch again resets them (`puzzled:reset`). Pause button (WCAG 2.2.2) vs hold vs hidden tab; reduced motion = still slides, no auto-advance;
  focus moves to the new slide, others `inert`.
- The header's round picture is the owner's: their photo (`avatar` preset), else their country's flag
  (`asset('build/images/<cc>.svg')`), the piece only without either. Covers use presets sharp on a 3x phone:
  `puzzle_large` for the slide-filling ones (single, biggest, first/last, the last piece's board), `puzzle_medium` for
  grid tiles; the mosaic picks its preset with headroom for a landscape cover's square crop (`PuzzledMosaic::presetFor()`).
- **Never a live `filter: blur()` of pictures over the whole screen**: the intro's blurred covers are the likely reason the
  iPhone app closed all its pages again and again (2026-12-17); its background is `.pz-wash--glow`, gradients only (doc
  "The intro's background").
- **Crash guard** (`_crash_guard.html.twig`, inline, first in `<body>`; doc "When the story dies"): a story that ended its own page
  opens calm (`pz-calm`: intro still, no covers), then as a plain page (`pz-off`). The intro's covers stay in `data-pz-cover`
  until the intro's inline script puts them in - never a plain `href`.
- Standalone page with its own Encore entry `puzzled_story` (Stimulus + `assets/puzzled/*` only - no `app` bundle, no
  Turbo, no Bootstrap; outside split chunks, in the service worker's `PRECACHE_SKIP_ENTRIES`). Background inline
  before first paint (no white flash).
- Apps: `NativePathConfiguration::FULL_SCREEN_STORY_ROUTES` (`puzzled_story` + `puzzled_public`; full-screen modal, no swipe-down dismiss, no
  pull-to-refresh; close / system Back end it); the page loads `live_entry_native`; `is_web()` hides the web bar.
  `puzzled_card` is in `DOWNLOAD_ROUTES`.

## Share images

- `PuzzledCardRenderer` (Imagick) draws only from `PuzzledCardFacts` (the owner's own choices decide the name:
  private → `#CODE`, but the name while their public page is open - `YearRecap::$publicPageOpen`; nothing of anybody
  else) in one of four styles (`PuzzledCardStyle`: light, dark, colour,
  covers = "From my puzzles", the default; backgrounds `PuzzledCardBackdrop`; covers without a readable picture is
  drawn as light). Variants `PuzzledCardVariant`: Story 1080×1920 (Instagram's bars - top 250 px, bottom 340 px,
  `SAFE_TOP`/`SAFE_BOTTOM` - hold only background, JPEG ≤ `STORY_MAX_BYTES`) and og 1200×630 JPEG ≤ `OG_MAX_BYTES` (no page links it yet). Contrast ≥
  4.5:1 except large bold white text (Bold+, ≥ 32 px) on the Colour style's light top (≥ 3:1, `COLOUR_CONTRAST`);
  From my puzzles ("Dusky", Jan 12-09) is a mesh of ONE hue family of the covers' colours (within 60°, never the
  olive/brown band), each dark enough for white at 6:1, on a ground of the family's coolest hue - never a red
  (`groundHue()`: crimson → plum) - mixed in OKLCH
  (`PuzzledCardBackdrop::palette()` / `mesh()`); Light's year is `TEXT_CORAL` (≥ 3.5:1 on its glows); every cover
  is a piece and every grid spans the column (`storyGrid()` / `wideCells()` / `gridCells()`, 5 as 3 + 2;
  `JigsawGeometry::cellIn()` for non-square cells); og texts ≥ 30 px (`OG_MIN_TEXT`), kickers and personality names
  one line on the og; **the full tier's why line** under the personality's name on Story and og
  (`PuzzledCardRenderer::why()`: the owner's own count from `PuzzledCardFacts::$personalityReason` -
  `puzzled.card.reason.<key>`, `%count%` for the plural, `%number%`/`%total%` formatted - else, no count above 0,
  `puzzled.card.line.<key>`; written for whoever sees the card, never "you"; one line while it fits at the
  smallest size (Story 32, og 30 px - a taller identity row shrinks the covers' box), else two; the name
  above it one line down to 78 % on the Story; it is in the card's
  version hash and in `describe()`); figures "≈N" (ja "約N"); no covers on Colour = white/navy/indigo/pink tiles; texts never leave their box
  (`PuzzledCardRendererTest`; the image matrices in `PuzzledStoryCardImageChecksTest` + `PuzzledCardImageMatricesTest`, shared checks in `PuzzledCardTestCase`). The puzzle icon is `PUZZLE_ICON`, pinned to `templates/_puzzle_icon.html.twig`.
- **Bump `PuzzledCardRenderer::VERSION`** when the drawing changes - the card version (`PuzzledCards::versionOf()`, a
  hash of everything drawn incl. the emblem file) changes the URL; a URL's bytes never change.
- Fonts (`PuzzledCardFonts`): Rubik → Noto Sans JP subset (`assets/fonts/NotoSansJP/`, its README says how to cut it)
  → Droid fallback; by each font's `cmap`, never by locale; a character no font has is left out (no tofu).
- `CardCache` kind `puzzled`, 48 h; a cover that cannot be had is a colour tile (warning), never a failed card - and
  that card (`PuzzledCard::$complete` false: a path in the facts without bytes from the proxy or the spool) is `no-store` and kept only 2 minutes in
  a file of its own (`PuzzledCards::INCOMPLETE_KEEP_SECONDS`), a picture missing for good included. A null path (no
  picture, still secret) is a complete card. Never ask `fileExists()` whether a picture is gone: it says no in an outage.
- **Covers** (`PuzzledCards::covers()`): the image proxy's `puzzle_large` renditions (`COVER_PRESET`; a 3:2 cover needs up to
  1130 px, `puzzle_medium` is too small), **all at once** through `PuzzledCoverFetcher`, `COVERS_MAX_SECONDS` = 6 for all
  together; one the proxy lacks is looked up in the local `UploadSpool` only. **Never read covers from storage one after
  another** (nine stalled ones took 56 s). Span `puzzled_card` / `fetch covers` (doc "Share images", "The covers").
- Share slide (`slides/_share.html.twig`, `_share_buttons.html.twig`, `puzzled_share_controller.js`): on the Dark
  style's navy with glows (`.pz-wash--glow`; every text, chip and button ≥ 4.5:1; ja font stack with bold), fits a
  360x740 phone whole - the title, a **preview** of the chosen Story card (the signed JPEG itself, 9:16, as tall as
  the slide allows, not a link; alt = `PuzzledCardRenderer::describe()`; the other styles' cards are prefetched one
  after another, so a switch cross-fades at once; one not ready keeps the old card and rings the tapped chip; every
  control ≥ 44 px tall), the style chips in ONE row as wide as the buttons
  (swatch + short label, scrolls sideways inside that column when too wide; covers only with a cover picture, else light is the default), ONE primary button (apps →
  the `share` bridge, falling back to the web buttons; web with file sharing → prefetch on slide show,
  `navigator.share`; else Save image), Copy image + Copy link side by side (the owner's public page once open, else the site's address -
  the story URL is personal), the "Public page" switch (a private owner gets the in-page warning first), Watch again + Close as a quiet text row. A preview: card + chips + the note "sharing is off", no button.

## Emblems

- **The personality icons are the approved achievement-badge icons** (Jan 2026-12-09, after rejecting hand-drawn
  emblems as generic icon-pack art): `tools/puzzled-art/personality_icons.py` copies `tools/badge-art/icons/svg/<icon>-msp.svg`
  to `public/img/puzzled/personality/<key>.{svg,png,webp}` (PNG 1024, icon only - the story and the cards draw the
  white disc). All eight: weekender = sofa, explorer = brand tag, event_regular =
  trophy, no_peeking = crossed-out eye, team_player = group, zen = lotus, steady = calendar of ticks, marathoner =
  mountain. A new personality picks or adds a badge-art icon of the same meaning - never a one-off drawing.
- `JigsawGeometry` is the only piece source (`puzzled_piece_path()`, `puzzled_grid_lines()`, `puzzled_cell()`, the
  cards; shape by `JigsawGeometryTest`).

## Console

`myspeedpuzzling:puzzled:compute [--year] [--player=CODE]` - dispatches the compute messages (only stale ones run);
not scheduled, an optional warm-up.
