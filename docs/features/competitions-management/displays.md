# Displays: timer screens and stream overlays (competition toolkit D1-D8)

An event's **displays** are designed pages that run on their own secret link: a hall TV or projector (`screen`) or an
OBS browser source (`overlay`). The organiser designs them in an editor (backgrounds, logos, a timer, results, QR
codes, sponsor rotators), and the page stays live for hours without anyone signed in. Design:
`toolkit/D-displays-overlays.md`. Binding where they disagree: `toolkit/R-review-and-plan.md` §1-§3 (§3 cut the live
control, spotlight/message elements, copy from another event, ticker marquee, multi-select/align, sibling snapping, 3 of
the 7 fonts and the standings overlay to v2; multi-select, align/distribute and sibling snapping are built - v2 E1; the
live control with its spotlight/message elements - v2 L1/L2). Delivery: the D rows of `toolkit/STATUS.md`.

## What a display is

- **Per competition (edition)**, several per event, **at most 20** (`CompetitionDisplay::MAX_PER_COMPETITION`). Adds
  and duplicates hold the event's lock (`CompetitionDisplaysLock::key()`, `SerializedByLock`), so the cap is exact
  (`CompetitionDisplayLimitReached` → flash).
- **Kinds** (`DisplayKind`, fixed once added):
  - `screen`: opaque, fills the viewport letterboxed, wake lock, a full-screen button and a cursor only while the
    mouse moves (hidden after 3 s);
  - `overlay`: transparent by default, never any UI.

  Both kinds share one entity, one editor and one renderer.
- **Canvas** 16:9 only: a 1920×1080 logical stage scaled with CSS `transform`. Frames are stored in % of the canvas
  (2 decimals), font sizes in logical px at 1080p.
- **Round** (`DisplayFollowMode`): `current` follows `LiveResultsCurrentRound::pick()` among all rounds or a chosen
  subset (parallel halls; when every chosen round is deleted, all rounds are used). `pinned` shows one round; a
  deleted pinned round (`ON DELETE SET NULL`) behaves as `current`.
- **Texts** the display draws itself ("Starts in", "Time's up", "finished", "Table N"…) come from the display's own
  `locale` (one of 6), never from the viewer's.
- **Drafts:** a display works for a draft event (a rehearsal before publishing: the token is the organiser's
  capability). It is never listed or linked anywhere.

## Who may manage it

- Every organiser route needs `IS_AUTHENTICATED_REMEMBERED` + `CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE`
  (= `COMPETITION_EDIT`: every organiser of the event, admins).
  The voter is always asked on **the display's own event, loaded from the database** (`GetCompetitionDisplays::byId()`),
  never on an id from the request.
- The public display routes need no flag and no login. A display exists only if an admin or a flagged organiser made
  it (context rule 2). Referees have no access to the editor.

## Data (`competition_display`, `CompetitionDisplay`, migration `Version20261117005939`)

| Column | Notes |
|---|---|
| `id`, `competition_id` | FK `ON DELETE CASCADE`, index |
| `kind` | `screen` / `overlay`, immutable |
| `name` | ≤ 100 (`cleanName()`: control characters → space, trimmed, non-empty) |
| `token` | 22 chars, unique - `OnlineToken::generate()` (128 random bits, base58) |
| `locale` | `en/cs/de/es/fr/ja` (`checkLocale()`); the add form defaults to the request's locale |
| `design` (jsonb), `design_version` | normalised schema v1; +1 only when a save really changes something (`saveDesign()` compares key-order independently) |
| `follow_mode`, `pinned_round_id` (FK `SET NULL`), `follow_round_ids` (jsonb, null = every round) | `follow()` |
| `uses_results`, `uses_live_results` | derived on save from the **shown** elements (not hidden, ≥ 1 phase) - gate the results payload and the results signal |
| `created_at`, `updated_at`, `created_by_id` (FK `SET NULL`) | audit |

Spotlight and message have tables of their own, per event / per round (v2 L1/L2 - "Live control" below), not per
display as D §3.1 planned.

**Messages** (all writes go through a handler):
- `AddCompetitionDisplay` (kind, name, locale, `DisplayPreset`, actor; the cap is counted under the lock);
- `RenameCompetitionDisplay`, `ChangeCompetitionDisplayLocale`;
- `ChangeCompetitionDisplayFollow`: every round id must be of the display's event, otherwise
  `CompetitionDisplayNotFound`. The subset is kept in the event's round order, and an empty subset or all rounds is
  stored as null;
- `DuplicateCompetitionDisplay`: same event (another event's display is not found under this lock), a new token, the
  name "Copy of …", the design version restarts at 1, and the image paths are shared;
- `RegenerateCompetitionDisplayToken`, `DeleteCompetitionDisplay` (images → after commit);
- `SaveCompetitionDisplayDesign`: locked per display (`CompetitionDisplaysLock::display()`), returns
  `SavedCompetitionDisplayDesign`;
- `DeleteCompetitionDisplayImages`: async, `DispatchAfterCurrentBusStamp`.

## Organiser pages

- **Hub card** "Screens & stream" (until 2026-12 "Displays & overlays") on `competition_toolkit` (`_card_displays.html.twig`): the table partial
  (`_displays_table.html.twig`: name, kind, followed round(s), copy link, open, edit design, settings, duplicate, new
  link, delete) + the "New display" form (`_display_add_form.html.twig`: kind, preset (must fit the kind), name,
  language), "Use a display from another event" (below), and a link to the full page. At 20 displays both hide.
- **List page** `competition_displays` (`displays.html.twig`, `CompetitionDisplaysPage` builds both views).
- **Settings** `competition_display_settings`: name, language, follow mode, round subset or pinned round. It
  dispatches rename + locale + follow, then a `design` signal. 303 back (`?return=` via `ReturnUrl`), 422 on a refused
  form. Every link to it names its page in `?return_title=` (the toolkit, Screens & stream, the editor), so its Back says
  "Back to …".
- Row buttons POST with a per-display CSRF token (`CompetitionDisplayActions::csrfTokenId()`), 303 + flash.
- **Links in:** the hub (itself linked from the event's edit page), "Displays" on the stopwatch control page
  (`manage_round_stopwatch.html.twig`) and the online control room (`online_rounds/control.html.twig`), each shown only
  while the voter grants it, the page byte-identical without it, and with `return`/`return_title` back.

## Routes

| Route | Path (en; cs `/sprava-obrazovek/…`, `/editor-obrazovky/…`) | Notes |
|---|---|---|
| `competition_displays` | GET `/en/manage-displays/{competitionId}` | list page |
| `add_competition_display` | POST `…/{competitionId}/add` | 303 → the editor; limit/invalid → back / 422 |
| `use_display_from_another_event` | POST `…/{competitionId}/from-another-event` (cs `/z-jine-udalosti`) | 303 → the editor; limit / storage → back |
| `competition_display_to_event` | GET `/display-editor/{displayId}/another-event` (cs `/editor-obrazovky/…/jina-udalost`) | the organiser's coming events, each with "Copy there" |
| `edit_competition_display` | GET `/en/display-editor/{displayId}` | the editor |
| `save_competition_display` | POST/PUT `…/{displayId}/save` | JSON, below |
| `upload_competition_display_image` | POST `…/{displayId}/image` | multipart, below |
| `competition_display_settings` | GET/POST `…/{displayId}/settings` | form |
| `duplicate_competition_display` / `delete_competition_display` / `regenerate_competition_display_token` | POST `…/{displayId}/duplicate` / `delete` / `new-link` | 303 + flash |
| `competition_display` | GET `/display/{token}` | the page (no locale prefix) |
| `competition_display_state` | GET `/display/{token}/state` | JSON state |
| `competition_display_design` | GET `/display/{token}/design` | `{designVersion, design}` |

**Save** (`SaveCompetitionDisplayDesignController`, via `OfficialResultsApi::authorise(..., attribute:
COMPETITION_TOOLKIT_MANAGE)`, header `X-CSRF-Token` = `csrf_token('official_results')`): body `{design, baseVersion,
liveConfirmed}` (decoded with objects as `stdClass`, so an object and a list stay apart), at most 256 KB.
- 200 `{designVersion, design, usesResults, usesLiveResults}`: the editor adopts the normalised design.
- 409 `{error: "conflict", designVersion}`: the version check runs first.
- 422 `{error: "invalid_design", errors: [{path, code, message}]}`: JSON pointers. `live_not_confirmed` is raised on
  every results element whose `source` became `live` and was not live in the stored design, unless `liveConfirmed:
  true` (context rule 5: the organiser confirms once).
- 400 `invalid_json`/`invalid_request`, 413 `too_large`, 404, plus the API's 401/403/415.

A save that changed the version forgets the presence cache and sends a `design` signal. A save that changed nothing
keeps its version, so open displays do not reload.

## Token URL security

- The **token is the capability**: an opaque key looked up by its unique index (the shape is checked first, a malformed
  one is a 404). It is stored in plain text, because the organiser must be able to copy it again. Regenerate = the old
  URL is dead at once (its next state fetch answers 404). Deleting the event cascades.
- The `/display/[base58]{22}(/state|/design)?` paths are on the **`stateless` firewall** (`config/packages/security.php`):
  no session, no cookie, no viewer. So nothing depends on who looks: the blocklist does not apply (a documented
  exemption), and names are the organiser's participant/team names only.
- Every answer is `Cache-Control: private, no-store` + `X-Robots-Tag: noindex, nofollow`. The page also sends
  `Referrer-Policy: no-referrer` + `<meta name="referrer" content="no-referrer">` (the token is in the path, and the
  pictures come from the img host), plus `<meta name="robots" content="noindex,nofollow">`.
- **What it reveals:** what the design shows. That means the event, the followed round, its stopwatch, the revealed
  puzzles, and results only as the design allows (below). It never carries participant, player, team or entry ids: row
  `key` = the first 16 hex characters of an HMAC-SHA256 of the entry ref, keyed with the token, so it is stable for DOM
  diffing and opaque.
- An unknown or regenerated token gets `not_found.html.twig` (standalone, 404). The kind is unknown then, so the page is
  transparent with one short "no longer valid" line for both kinds.
- **Rate limit `display_public`** (competition toolkit G3, `CompetitionDisplayRateLimit`, config/packages/rate_limiter.php):
  the page, `/state` and `/design` count together per **token + client IP**, sliding window **1200 a minute**, no lock
  (no Postgres advisory lock per request). Why that many: a screen fetches at most once per 1.5 s while results stream in
  (~40/min) plus the safety poll; 20 screens of one hall on one link behind one NAT address are ~820/min at the busiest,
  and reconnecting together adds 3 requests each. A loop or a script is held to 20/s. Over it: **429** with
  `Retry-After`, empty body, nothing read; logged at **info** (no token in the log). Another address, or another link
  from the same address, goes on. Test env: 100,000 (the 429 test uses a key of its own) - `CompetitionDisplayRateLimitTest`.

## Design schema v1, sanitizer and parity

- `DisplayDesignSanitizer` (PHP, the boundary) and `assets/displays/schema.js` (`normaliseDesign()`: the editor
  normalises what it saves, the renderer what it draws) implement the **same rules**. Both run over
  `tests/fixtures/display-design-cases.json` (45 cases: input → normalised output or error paths), from
  `DisplayDesignSanitizerTest` and `tests/display-schema-harness.mjs` (`DisplaySchemaScriptTest`). Change both
  together, errors in document order.
- Shape: `{schema: 1, canvas: {aspect "16:9", background: {type color|transparent|image|chroma, color, chroma, image:
  {path, fit, opacity}|null}}, theme: {font, color, accent}, elements: [...]}`. Each element is `{id /^[a-z0-9]{8}$/,
  type, name ≤ 60, frame {x, y, w ≥ 0.5, h ≥ 0.5, rotate -180..180}, z 0-999, hidden, locked, when {phases ⊆ idle,
  scheduled, running, times_up, stopped; results any|published|not_published; puzzle any|revealed|not_revealed}, style,
  props}`.
- **Structure errors refuse** (422): not an object, unknown schema, `elements` not a list, more than 60 elements, an
  element that is not an object, a bad or duplicate id, an unknown type, a missing frame, a picture that is not this
  event's upload (`foreign_image`), more than 30 pictures, more than 64 KB normalised.
- **Values are normalised:** clamped/rounded numbers, dropped unknown keys, bad colours (`#rrggbb(aa)` only) and enums →
  the default, plain texts (control characters removed, length capped). A style key (D §4.1 minus the cut fonts) is
  kept only with a valid value; missing = the theme's/type's default. There is no field for raw CSS, HTML, classes or
  URLs, except the event's own uploads and one `https://` QR link (≤ 300 characters).
- **19 element types** (`DisplayDesignSanitizer::ELEMENT_TYPES`, props in `props()`; `standings` = v2 S2, `message` /
  `spotlight` = v2 L1/L2, `bracket` = v2 S6, below): `timer`, `status`, `progress`,
  `text`, `field`, `round_badge`, `image` (upload or the event/series/organization logo), `rotator` (≤ 30 pictures),
  `clock`, `puzzle` (+ `hiddenText`), `finished_count`, `leaderboard` (≤ 30 rows), `ticker` (latest finishers, ≤ 10,
  list only), `qr`, `box`, `standings`, `message`, `spotlight`, `bracket`. The results types (`RESULTS_TYPES`: `finished_count`, `leaderboard`, `ticker`) carry `source`
  published|live + `whenUnpublished` + `unpublishedText`; leaderboard + ticker the optional view keys `division` /
  `challenge` (leaderboard only) - below "Division and challenge views".
- **Fonts (4):** `rubik`, `bebas`, `roboto_mono`, `courier_prime`. They are self-hosted woff2 latin + latin-ext
  (`public/fonts/rubik/`, `public/fonts/display/`, OFL), as `@font-face` "MSP Display …" in
  `competition_display/_fonts.html.twig`, which both the display page and the editor include. They are inline because
  the build's PostCSS turns `font-display: block` into `swap`, and a fallback flash on a projector is worse. Timers use
  `tabular-nums`. Japanese falls back to system fonts.

## Presets (`DisplayPreset`, `DisplayPresets`)

The 7 presets are compact definitions normalised through the sanitizer (`DisplayPresetsTest`: every preset normalises
to itself and keeps every value). They use only the event's own data:
- screen presets:
  - **Classic big timer** (`classic_timer`): event name, round badge, timer, status, progress;
  - **Timer with sponsor bar** (`timer_sponsor_bar`): + a box strip with the event logo, a sponsor rotator and an
    event-page QR;
  - **Timer with live board** (`timer_live_board`): timer left, live top 10 + finished count right;
- overlay presets:
  - **OBS lower third** (`obs_lower_third`): box + round name + timer + status, no spotlight line in v1;
  - **OBS corner timer** (`obs_corner_timer`);
  - **OBS leaderboard sidebar** (`obs_leaderboard_sidebar`): round name, finished count, live top 8, latest finishers;
- **Blank** (`blank`, either kind; an overlay starts transparent).

`showsLiveResults()` presets (the live board and the sidebar) start with `source: live`. That is their point, and the
editor badges those elements. `DisplayPreset::fits()` checks the kind, both in the form and in the handler.

## Read side (`GetCompetitionDisplayState::forToken()` → `CompetitionDisplayPayload`)

- **Statements:** 3 (display + event + series + organization; rounds; visible puzzles), plus 1 for results entries
  only when results may be shown now. Pinned by `CompetitionDisplayStateControllerTest` (4/3/3) and the page test.
- **Round + stopwatch:** a `RoundStopwatchState` read from the same row at the same moment, which is the public
  `/round-stopwatch` payload, so the display counts exactly like the projector page. `refreshAtMs` = the next moment
  the current-round pick may change by itself (a start, a scheduled start, the end of the 12 h "recent" window; not for
  a found pinned round) or the next reveal, whichever comes first.
- **Puzzles:** only `RoundPuzzlesVisibleNow`, the public rule for every viewer: the round reveal including the
  **stopwatch reveal mode** (opens only at a ticked start), image-only hiding, and the site-wide `hide_until` embargo.
  Nothing of a hidden puzzle is sent (name, picture, label, position, count); pick rounds' slots never are.
  `anyPuzzleRevealed` drives `when.puzzle`.
- **Results** only when `uses_results` and a round is shown, per type from `DisplayDesignSanitizer::resultsDemand()`
  (whether any shown element of the type is live, and the most rows any of them shows):
  - published round: everything the design asks for;
  - not published: only the types with an element the organiser switched to `live`. Otherwise
    `{published: false, finished: null, total: null, top: [], latest: []}`;
  - the renderer gates once more **per element**: a `published` element shows nothing (or its `unpublishedText`) even
    when another, live element brought rows;
  - **live rows keep their rank** (`OfficialResultsRanking`, ties included): the organiser opted in (the D3 decision).
- **Rows** (`DisplayResultRow`): `key, rank, name, members, countries, resultSeconds, piecesPlaced, didNotFinish,
  tableNumber, enteredAtMs`.
  - Names are the organiser's participant/team names; an unnamed team shows its members.
  - Country: the participant's own, else a linked player's only when the profile is public.
  - Did-not-start entries, unranked entries, removed participants and the waitlist are left out
    (`CompetitionParticipantGoing`). `finished` = ranked rows, `total` = entries without DNS.
  - `top` is sorted by rank, `latest` by `enteredAtMs`.
- **State JSON** (`CompetitionDisplayState` + payload): `displayId, kind, locale, designVersion, competition, round|null,
  stopwatch, puzzles, anyPuzzleRevealed, refreshAtMs, results, images {path: url}, followedRoundIds, texts, qr,
  rendererBuild, mercure, serverNowMs` + `stillGoingUrl` only for an online round with extra time (below).
- **QR codes** (`DisplayQrCodes`): for each shown `qr` element, the modules (`{size, rows}` of `0`/`1` strings,
  BaconQrCode, ECC M), cached 90 days per URL in the name-tag QR pool. The renderer draws one SVG path in the
  element's colours. Targets: `event_detail`/`edition_detail`, the round's public results page, or the custom
  `https://` link, absolute and in the display's locale. No slug = no code.
- `DisplayRendererBuild`: a 12-character hash of the `display` entry in `entrypoints.json` (null without the entry).

## Renderer (`assets/display.js` + `assets/displays/`)

- **Page** `competition_display/display.html.twig` is **standalone**: no `base.html.twig`, so no site chrome, service
  worker registration, self-heal scripts, Turbo or Bootstrap. Design + first state are inline (`json_encode|e('html_attr')`).
  An overlay gets inline `html,body{background:transparent!important}`; a screen gets black.
- **`render.js`** (`createRenderer()`: design + state + server now → DOM; shared by the display and the editor stage, so
  the editor is WYSIWYG by construction):
  - text only through `textContent`; the harness also scans `assets/displays/` for
    `innerHTML`/`outerHTML`/`insertAdjacentHTML`/`document.write`/`eval`;
  - the design is normalised by `schema.js` first, and every style value is re-checked (colour pattern, number type);
  - picture sources only from the state's URLs (images map, logos, revealed puzzles), http(s) only;
  - fixed class names (the one exception: a flag code checked against `[a-z]{2}`); QR rows digits only, ≤ 177;
  - absolute positions + `transform: scale`, flexbox without `gap` (OBS's CEF, TVs);
  - no timers or listeners: `nextChangeMs()` tells the runtime when the picture changes next.
- **`runtime.js`** (`DisplayRuntime`, DOM-free; `display.js` injects fetch, timers, Mercure and the renderer):
  - a state fetch on each `display.signal`, throttled to one per 1.5 s with one in flight;
  - polling: every 60 s as a safety net, every 5 s while the stream is down;
  - a fetch at `refreshAtMs` + ≤ 250 ms jitter, 2 s before and 1 s after a scheduled start, and when the page is shown
    again;
  - a stopwatch push of the shown round is applied at once (`isNewerState`); one of another followed round triggers a
    fetch (the server re-picks);
  - every fetch is a clock sample (`createServerClock`, the shortest round trip wins);
  - a newer `designVersion` fetches `/design` and rebuilds;
  - **404** → the invalid view, the stream closed, a check every 5 minutes;
  - **429** (`display_public`, `display.js` → `{status: 'busy', retryAfterMs}`) → the picture stays as it is, nothing
    is fetched until `Retry-After` has passed (kept within 1 s-10 min, 30 s when missing) + up to 5 s jitter, so a
    hall's screens do not come back at the same moment; signals and refreshes meanwhile fetch nothing (harness
    scenarios "a 429 …");
  - **reload** when `rendererBuild` changed (a deploy) or after 20 h of uptime, only in a calm phase (idle, stopped,
    times_up) and only right after a successful fetch;
  - wake lock for screens only (asked again when visible);
  - **no leaks:** one named slot per timer, no state history (harness: 10,000 state updates and 1,000 design swaps keep
    timers and DOM nodes constant).
- Mercure goes through `official_results_events.js` as is (fetch SSE with a Bearer token, renewal from each state's
  `mercure`).

## An online round's extra time (2026-12-25)

For an online round with extra time after the limit (`online_round.extra_minutes`,
`docs/features/online-competitions/extra-time.md` "As built: the displays") the clock does what the Stopwatch screen
does: it keeps counting after the limit, the status element says "Extra time 1:48 · 3 still going" until the extra
time's end, then "Time's up".
- State: `stopwatch.extraEndsAtMs` (the public stopwatch payload's own, also in its pushes), `texts.extraTimeLeft`,
  `texts.stillGoing` (raw plural message + locale) and `stillGoingUrl` - all only for such a round; every other answer is
  unchanged.
- `render.js`: `stopwatchExtra()` beside `stopwatchView()` in `context()`, the phase stays `times_up`; timer `auto` /
  `elapsed` = the total time (frozen at the extra time's end), `remaining` = 0:00; the extra line beats an own times_up
  text while it runs and always shrinks to fit its frame (the lower third's narrow status); a tick every second meanwhile.
- `runtime.js`: `stillGoingUrl` asked at once, then every 5 s while the extra time runs (one slot, not while hidden,
  rate limited or invalid); no reload during it.

## Live signals (D5)

- **Topic** `/competition-display/{competitionId}` (private; `OfficialResultsSubscription::forDisplay()` grants it +
  the followed rounds' public `/round-stopwatch/{roundId}`). The payload is `{"type": "display.signal", "what":
  "results|puzzles|round|design", "roundId"?, "displayId"?}` and carries no data.
- **`CompetitionDisplayLiveUpdates`** is called by controllers **after the dispatch returned (after commit)**, never
  from a handler, and logs a hub failure at `warning`. The call sites:
  - `resultsChanged` from `OfficialResultsLiveUpdates` (entries, refresh); `resultsChangedInCompetition` from the
    participants sheet;
  - `puzzlesChanged` from the reveal push (`puzzlesRevealed()`: stopwatch start with the tick, Reveal now, reveal
    settings), add/remove/arrange round puzzles, keep hidden, and the internal API puzzles;
  - `roundChanged` on round edit (UI + internal API) and results (un)publishing;
  - `roundsChanged` when a round is added, deleted or moved (UI, restructure, internal API);
  - `displayChanged` (what = `design`, always sent) on design save, settings, new link and delete.

  Stopwatch actions signal nothing: the public stopwatch topic already reaches the displays.
- **`CompetitionDisplaysPresence`** (`ResetInterface`) is the rule-1 guard. An event without displays publishes
  nothing, and once cached pays **0 statements**: answers per round and per event sit in the cache pool
  `competition_displays_presence_cache` (5 min, tagged per event) plus a per-request memo. A results signal also needs
  a display with `uses_results`. `changed()` forgets an event after a display is added, deleted or its design saved,
  and after a round moves between events.

## Editor (D6, `display_editor.html.twig`)

- `assets/controllers/display_editor_controller.js` (lazy Stimulus, this page only, `display_editor.scss`) + pure
  modules, all node-tested by `tests/display-editor-harness.mjs`:
  - `editor_state.js`: the document, selection (`selectedIds`; `selectedId`/`selected` = the one element when exactly
    one is selected, else null - so single-element paths never act on "one of many"), undo/redo of 100 steps, unsaved
    flag, catalogue groups clock/text/pictures/results/other, add/duplicate/delete/reorder/hide/lock, and the group
    writes of a multi-selection (`setFrames`, `alignSelected`, `distributeSelected`, `removeSelected`,
    `duplicateSelected`, `toggleHidden/LockedSelected`, `editSelected`) - each one commit = **one undo step**;
  - `geometry.js`: move, 8 resize handles, ratio kept for image/QR, nudges 0.1 %/1 %, clamping, snap to the 1 % grid,
    the canvas centre/edges and the **other elements' edges and centres** (`snapLines()`: visible elements, locked
    ones count, the moving ones excluded; nearest line wins, the canvas on a tie; sibling guides magenta, canvas
    guides blue, every other sibling line the frame sits on shown too), hit test, `placeFrame()` avoids overlaps;
  - `arrange.js` (v2 E1): group bounds, group move (snapped and clamped as one box, spacing kept), group resize
    (members mapped proportionally; a QR/picture inside keeps the ratio, font sizes never scaled), group nudge, align
    ×6 (to the selection's bounds; one element to the canvas), distribute ×2 (equal gaps, 3+ unlocked, first and
    furthest-reaching stay), marquee (intersect, visible + unlocked only);
  - `editor_panel.js`: schema-driven property panel + layers list (eye, lock, actions), built with `createElement` only;
  - `sample_data.js`: the preview.
- **Toolbar** below the header: Undo/Redo, Data (**Sample** = the display's own state with a made-up clock, 20 sample
  results and 2 made-up puzzles; **This display** = the state the display shows now, inline from
  `CompetitionDisplayPayload` with secret puzzles under the public rule), preview phase (idle, scheduled, last seconds,
  running, warning, times up, stopped), Published and Revealed toggles, Snap, Save, plus Settings and Open display.
  Shortcuts: Ctrl+S, Ctrl+Z/Y, Ctrl+D, Del, Esc, Ctrl/Cmd+A (every visible unlocked element). An overlay shows a checkerboard behind the stage. Below md a hint says
  to edit on a computer.
- **Multi-select (v2 E1)**: Shift/Ctrl/Cmd+click on the stage or a layer adds/removes; a press on a selected element
  drags the whole selection (a release without moving selects only that one); a drag from an empty spot or a locked
  element selects an area (a locked backdrop no longer blocks it; Shift adds). A 3 px dead zone: a click's jitter never
  commits. Arrows, Delete, Ctrl+D act on the selection; locked members are selectable, never moved by group
  transforms, but deleted/styled/hidden with the rest. The panel's multi view: "N elements selected", Arrange (align,
  distribute), position and style with the shared value or "Mixed" (typing sets it on all), Hide/Lock all, Duplicate,
  Delete; no visibility rules, content props or reordering there. The single view gains only the canvas align row.
  The design JSON, sanitizer, renderer, runtime and save contract are unchanged - every operation ends as ordinary
  frame/style values.
- **Save is explicit** (no autosave: a half-edited design must never reach a hall screen), with a `beforeunload` guard.
  `live_not_confirmed` → ask once, resend with `liveConfirmed: true`. 409 → load the saved version (GET `/design`) or
  overwrite. Live elements carry a badge.
- **Images:** an upload in the panel or a file dropped on the stage (it is placed as an `image` element). No client-side
  compression.

## Images (D7)

- `UploadCompetitionDisplayImageController`: multipart field `file`, header `X-CSRF-Token` (`official_results`), the
  voter on the display's event.
  - Accepts JPEG/PNG/GIF/WebP by sniffed content (`DisplayImages::EXTENSIONS`, never SVG) up to 5 MB
    (`MAX_FILE_BYTES`).
  - Rate limiter `competition_display_image_upload`: 60/h per player.
  - `ImageOptimizer` strips EXIF and scales anything over 2000 px down, keeping alpha.
  - Answers 200 `{path, url}`; 413 `too_large`, 415 `unsupported_type`, 422 `no_file`/`invalid_image`/`upload_failed`,
    429 `rate_limited`.
- Stored at `competition-displays/<competitionId>/<uuid7>.<ext>` (`DisplayImages::newPath()`). The sanitizer keeps only
  this event's paths, so removing a picture never touches another event's file.
- **Delivery** `DisplayImages::url()`: `{nginxProxyBaseUrl}/preset:{DISPLAY_IMAGE_PRESET}/plain/<path>`; the `.env`
  default is `display` (`rs:fit:1920:1920`, alpha kept - defined in dev `compose.yml` and lily's imgproxy). Empty, or
  not a plain name, = the original upload `/original/` (`UploaderHelper::getPublicPath()`).
- **Lifecycle:** `GetStoredFileReferences` has 3 UNION branches over `competition_display.design` (background
  `canvas.background.image.path`, every element's `props.path`, rotator `props.images[].path`), and every row counts,
  so a duplicate keeps shared files. `DeleteCompetitionDisplayImages` (async, after commit) → `DeleteUnreferencedStoredFiles`
  (shared with page sections), only for `DisplayImages::isDisplayUpload()` paths. It is dispatched by a save (the
  pictures that dropped out), by display delete, and by event/series delete (`GetCompetitionDisplayImagePaths`).
  Never-saved uploads are orphans (`docs/TODO.md` prune item).

## Use a display from another event

"New display" has a second button beside it (displays page and the toolkit's Displays card): **"Use a display from another
event"** - for an organiser who draws a screen once and wants it at the next event too. It is a **copy with its own link**,
never a shared design: a change for one event must not change a screen that is running in another hall, and either event
can be deleted without the other.

- **What is offered** (`GetDisplaysOfOtherEvents`): the displays of the other events the person may edit
  (`GetCompetitionPermissions`, so the organization's team too, drafts with their label); an admin gets those of the same
  series or organization besides their own. The same series first, then the same organization, then the others, each the
  newest event first. A series is a list of dates with the same screens, so of the same name + kind only the newest date's
  is listed - not "only the latest date", which would hide a screen the latest date does not have. 8 rows, up to 50 more behind "More displays". No token is read, no
  preview drawn. Nobody without another event (or at 20 displays) sees the button; they pay no statement for it.
- **The copy** (`CopyCompetitionDisplayToEvent`, POST `use_display_from_another_event`, the voter asked about both events):
  name (with "(copy)" when it is taken), kind, language, design. Always **the current round** - the rounds the source was
  pinned to are the other event's. `DisplayDesignForAnotherEvent`: a division of the same name, else the whole round; a
  chosen standing → `auto`; pictures get files of their own under the event's prefix (a lost one is left out).
  Live message and spotlight are never part of a design.
- **Results before they are published** stay off unless the organiser ticks "here too" on that row: the yes was given for
  the other event (`DisplayDesignToCheck::withResultsOncePublished()`).
- **Two messages:** the first runs outside a transaction (up to 30 pictures are copied in the storage), the row is written
  by `AddCopiedCompetitionDisplay` under the event's displays lock, which counts the limit again. Nothing added = the
  copied files are deleted. The storage does not answer = nothing is added, "Try again". The form carries the copy's id, so
  sent twice it makes one display.
- **Then the editor**, with one notice of what to check (`CopiedDisplayNotice`, flash `stays`): texts typed for the other
  event (the first 3), a typed QR address, the round, a missing division, results, a lost picture. Only what is true for
  this copy; nothing to check = "Display added.". On the web the form goes without Turbo: the displays page keeps the light
  look, the editor does not, and Turbo's reload between the two would lose the notice.
- The button opens its list under the whole row (Bootstrap collapse), so what was pressed does not move.
- **The other way round:** "Use at another event" in a display's ⋯ (`competition_display_to_event`, GET), only for who may edit
  another event. A page with the events that are not over (`GetEventsForADisplay`: the same series, the same organization, the
  others, each the nearest first and those without a date last, at most 50; a full one says so), each with "Copy there": one form with one tick for results before publishing, the
  button names the event. It posts to the same `use_display_from_another_event` of that event (`from_display`) and leads to the
  copy's editor - another event's now, so the notice names it, and so does a refusal, which keeps the tick.

## Duplicate event, convert to series

- `DuplicateCompetitionHandler::copyDisplays()` (D8) copies every display: name, kind, locale, follow mode, flags, a
  **new token**, the pinned round and followed rounds remapped onto the copied rounds (an unmapped pin → null =
  current). Pictures are copied to the copy's own prefix (each file once); a missing one is dropped from the design
  with a `warning`. The division of a leaderboard/ticker and a chosen standing become the copy's own
  (`DisplayDesignForAnotherEvent`, the one place that knows what in a design belongs to one event). See `README.md`
  "Duplicating an event".
- `ConvertCompetitionToSeriesHandler` **refuses** an event with displays (`SeriesConversionBlocker` `displays`;
  `ConvertCompetitionForeignKeyCoverageTest` lists `competition_display.competition_id` as refused).

## Standings element (competition toolkit v2 S2)

Design of record: `toolkit/` v2 note `displays-standings.md` §3.2. As built 2026-11-17:

- **Type `standings`** (16th type; sanitizer + `schema.js` + fixture cases): props `standingId` (`auto` | a uuid,
  lowercased; anything else `auto`), `rows` 1-30 (10), `columns` ⊆ `rank, flag, name, members, total, rounds, missing,
  stage` (`rank, flag, name, total`), `title` (true), `rowStyle` (as the leaderboard), `whenEmpty` `nothing|text`,
  `emptyText` ≤ 80. Not a results type (no `source`: a standing is public data), but `usesResults()` is true for a
  shown one, so the `results` signals of a published round reach the display; `standingsDemand()` lists the shown ones.
- **State** (`DisplayStandings`, called by `GetCompetitionDisplayState`): key `standings: {elementId: standing|null}`
  only when a standings element is shown (every other design's answer is byte-identical). A standing = the guest
  snapshot (`PublicStandingSnapshots::forGuest()`, S1): `{name, category, provisional, final, roundsCounted,
  roundsTotal, rounds [{name, counted}], rows [{key, rank, complete, name, members, countries, totalSeconds (T6
  penalised), totalTimeSeconds, totalMissingPieces, totalPenaltySeconds, roundsScored, perRound [{status, scoreSeconds,
  missingPieces}]}]}`, rows cut to the element's `rows`, `key` = HMAC of the entrant key with the token. `auto` = the
  published standing counting the shown round, else the first published one of its category, else the first published
  one (by position); an unpublished, unknown or other event's standing → null → `whenEmpty`. Statuses are passed as
  the calculator's strings (a new one such as `no_show` renders by its score). One try/catch: a failure = every
  element null + a warning, the timer never blanks. Statements: warm +0 (snapshot + list cached per generation), cold
  ≤ +5.
- **Texts** (`CompetitionDisplayPayload`, only with standings): `standingProvisional`, `standingRoundsOf`,
  `standingRoundShort`, `standingTotal` and the plural ones per number shown (`standingFinal` per round count,
  `standingMissing` per missing pieces count) - the public standing page's texts, no new translation.
- **Renderer** (`render.js` `updateStandings()`, `msp-standings__*` in `display.scss`): a title panel (name, accent
  "Provisional" badge + "2 of 6 rounds" / "Final - all 6 rounds"), a head with R1…Rn + Total when the rounds column is
  on, rows diffed by key with podium-coloured rank pills, flags, name with members / "5 of 6 rounds" under it, the
  round scores (unfinished with *, not counted –), the penalised total with "N pieces missing" under it (`missing`
  column). Right-hand cells have fixed widths from the element's font size so the head lines up. Rows get a dark
  translucent background by default (readable over video) unless `rowStyle` sets one.
- **Signals**: a standing or step write → `standingsChanged()` → new generation, then `display.signal` `what:
  standings` (S1); results/round signals as before (the generation is bumped first). The runtime treats it like any
  other signal (debounced fetch).
- **Editor**: catalogue group Results; the standing picker is fed by `config.standings` (`GetCompetitionStandings::
  ofCompetition()`, +1 statement on the editor page; unpublished ones marked); sample data = a 12-row standing after
  4 of 6 rounds (one row with 12 pieces missing, one incomplete) with texts in the display's language
  (`config.standingTexts` = `CompetitionDisplayPayload::sampleStandingTexts()`).
- Tests: `DisplayStandingsTest` (auto/explicit picks, unpublished/foreign/unknown → null, byte-identical answer
  without the element, T6 total + texts per count, Czech texts, statement budget, signal after a generation bump,
  failure → null + warning), fixture cases `standings: …`, `DisplayDesignSanitizerTest::testStandingsDemand…`,
  render harness `standings: …` + XSS, editor harness sample standing.

## Bracket element (competition toolkit v2 S6)

Design of record: `toolkit/` v2 note `displays-standings.md` §3.3. As built 2026-11-18:

- **Type `bracket`** (sanitizer + `schema.js` + fixture cases `bracket: …`): props `category` `auto|solo|duo|team`
  (`auto`), `names` 0-8 per box (3), `status` (true), `boxColor` / `lineColor` / `highlightColor` (null = dark
  translucent box, white 40 % lines, the theme's accent), `whenEmpty` `nothing|text`, `emptyText` ≤ 80. Not a results
  type (no `source`: it names entrants of published rounds only), but `usesResults()` is true for a shown one;
  `bracketDemand()` lists the shown ones.
- **State** (`DisplayBracket`, called by `GetCompetitionDisplayState`): key `bracket: {elementId: bracket|null}` only
  when a bracket element is shown. A bracket = `{category, stages [{rounds [{name, status, current, showsTop,
  entrants [{rank, name, qualified}], more}]}], gaps [[{fromY, toY}]]}` - no ids. Built by `BracketLayout::of()` over
  the rounds the display reads anyway (statement 2 - the same rounds in the same order as `GetBracketRounds`, so no
  statement of its own) and the steps; a box names entrants only once its round is published: its qualified, or the
  top 3 of a round that qualified nobody (`BracketRound::withEntrants()`), through `OfficialEntrantsView::forRounds(…,
  null, asGuest: true)` (nobody hidden - the displays' exemption; private players by the organiser's name), cut to the
  element's `names`, `more` = the rest. `auto` = the bracket of the shown round's category, else the first; a category
  without a bracket, no steps or clashing steps → null → `whenEmpty`. Each box's `status` (`BracketRoundStatus`) is
  computed on every state from the round's stopwatch; `current` = the round on screen.
- **Cache**: pool `competition_standings_cache`, key `bracket_v1_{cid}_{generation}_{rounds fingerprint}` (the
  standings generation - every step write is a new one; the fingerprint = each round's id, name, category, start and
  published flag, so publishing a round shows its qualified on the next state), 15 s (`BRACKET_LIFETIME`): a results
  edit inside a round already published heals within it when no published standing counts the round. The cache failing
  = computed (a warning). One try/catch: a failure = every element null + a warning, the timer never blanks.
  Statements: warm +0, cold ≤ +3 (steps, people, teams).
- **Texts** (only with a bracket element): `bracketStatus` {upcoming, live, finished, published}, `bracketTop`,
  `bracketMore` - the public bracket page's texts, no new translation.
- **Renderer** (`render.js` `updateBracket()`, `bracketColumns()` / `bracketPath()` / `bracketEntrantText()`,
  `msp-bracket__*` in `display.scss`): stage columns absolutely positioned (gaps ≤ 10 %), a box per round centred in an
  equal slot of its column (as the public page: the connectors' y = (index + ½) / rounds × 1000), one SVG per gap with a
  path per line (`preserveAspectRatio="none"`, non-scaling strokes), box = name, status line (live in the highlight
  colour), "Top places" over a top-3 box, "1. Anna Fast ✓" lines, "+ N more"; the shown round's box gets the highlight
  border. Built again only when the bracket, the props or the texts changed. Nothing and no own text = the element is
  hidden entirely.
- **Signals**: a step write → `standingsChanged()` → new generation + `display.signal` `what: standings`; a round's
  publication → the `round` signal (new fingerprint); results → `results` signals.
- **Editor**: catalogue group Results, a help line under Category; sample = 4 groups → 2 semifinals → the final
  (`sampleBracket()`, names cut per element) with `config.bracketTexts` (`CompetitionDisplayPayload::bracketTexts()`).
- Tests: `DisplayBracketTest`, fixture cases `bracket: …`, `DisplayDesignSanitizerTest::testBracketDemand…`, render
  harness `bracket: …` + XSS, editor harness sample bracket, `PrivateProfileCanaryTest::testACompetitionDisplayBracket…`,
  `DisplaySecretPuzzleTest::testABracketCarriesNoPuzzle`.

## Division and challenge views (real events L2b, 2026-11-18)

A leaderboard or ticker can show **one view of the round** instead of all of it (designs of record:
[shared-puzzles-and-divisions.md](shared-puzzles-and-divisions.md) A13 + "As built: D5",
[world-series-rules.md](world-series-rules.md) "As built: W4").

- **Props** (sanitizer `resultsView()`, `schema.js` kinds `division` / `challenge` with `optional: true`, fixture case
  "results views: …"): **optional keys, stored only when set**, after `unpublishedText` - every other design normalises
  byte for byte as before (the older cases and every preset unchanged). `division` (leaderboard, ticker) = a division
  id, lowercased; anything else (`all`, a name) = none. `challenge` (leaderboard only) = a round puzzle position 1..50
  (`MAX_CHALLENGE`, half away from zero; out of range = none, never clamped - 0 is the whole round). Whether the shown
  round uses the division / has the puzzle is the state's question (a display may follow several rounds).
- **Demand**: `resultsViews()` lists the shown leaderboards/tickers with a view (`{type, live, rows, division,
  challenge}` by element id); `resultsDemand()` leaves them out (they ask nothing of the whole round's `top`/`latest`).
- **State** (`GetCompetitionDisplayState::results()` / `viewRows()`): `results.views` = `{elementId: [rows]}` only for a
  design with a view element (`DisplayResults::$views`; no key otherwise), an empty object while none may show. Gating
  as for every results element (published round, or the element itself `source: live`). **+1 statement only when a view
  may show** (`viewFacts()`: format, K, the round's divisions); the entries statement reads `division_id` /
  `result_puzzles` only when a view needs them - every other design runs exactly its old statements (4/3/3 pins
  unchanged). Per view:
  - **challenge** on a solve-all block (`pick`, K ≥ 2) whose puzzle at that position is **shown to everybody**
    (`RoundPuzzlesVisibleNow` slots, never sent): the puzzle's own time (`RoundEntryPuzzles::duration()`) ranked by
    `ChallengeRanking` - the public page's rule (no per-puzzle record = unranked, another puzzle chosen = left out);
    `resultSeconds` = the own time. A challenge **wins over a division** (the public challenge view lists every
    division too);
  - else a **division** the round uses: its entries with the division rank (`rankWithin()` over every entry - A13),
    did-not-start left out;
  - else (a round without that division, not a block, a hidden or missing puzzle) **the whole round**, as the public
    page does for a value that names nothing.

  A leaderboard view is sorted by rank, a ticker view by entry time, each cut to its element's rows.
- **Renderer**: `resultRows()` (`render.js`) - an element with a view reads `results.views[element id]`, without one
  (the editor's sample data, an unsaved element) the whole round's list; the per-element gate is unchanged.
- **Editor**: `config.divisions` + `config.challenges` (`GetDisplayEditorResultsOptions`, 2 statements on the editor
  page; positions of the event's blocks with their labels, "Puzzle 2 - Challenge 2"). "Division" only when the event
  has divisions, "Rank by" only when it has a block (or a value is set - it can then be cleared). Keys
  `competition_display.editor.prop.division*` / `challenge*`.
- **Sandbox demo**: "Challenges board" (World Series) and "Divisions board" (Carnival) - `../sandbox/README.md`.
- Not built: a finished count per division, a ticker per challenge, the challenge label on the element (a text element
  above it, as the demo boards do).
- Tests: `DisplayDesignSanitizerTest::testResultsViews…`, the fixture case, `DisplayResultsViewsTest` (division ranks,
  unused division, challenges 1/2/7, hidden puzzle, no block, challenge over division, live gating, statements), render
  harness "views: …", editor harness "panel: division and challenge fields …", `SandboxDemoEventsTest`.

## Live control - message + spotlight (competition toolkit v2 L1/L2)

Design: `displays-standings.md` §5 (v2 design note). **Message per event, spotlight per round** - one tap never asks
"which display"; a hall screen and the stream overlay of a round agree; parallel halls keep their own spotlight.

- **Data**: `competition_display_control` (`CompetitionDisplayControl`, PK = FK competition `CASCADE`: `message` ≤ 200 one
  line, `message_set_at`, `recent_messages` jsonb ≤ 5 newest first, `updated_by` `SET NULL`; migration
  `Version20261118200000`) and `competition_round_spotlight` (`CompetitionRoundSpotlight`, PK = FK round `CASCADE`:
  `entry_ref` = `RoundEntryRef`, `set_by` `SET NULL`; `Version20261118210000`). Duplicate copies neither (live state);
  the conversion to a series cascades the control row (`ConvertCompetitionForeignKeyCoverageTest`); a moved round takes
  its spotlight with it.
- **Writes**: `SetCompetitionDisplayMessage` (null/"" clears; longer than 200 = `too_long`, never cut) and
  `SetRoundSpotlight` (only an entry of that round as `GetRoundResultEntries` lists it - person of a solo round,
  pair/team otherwise, nobody removed/waitlisted - else `unknown_entry`; null clears), both `no_displays` without a
  display, both on `CompetitionDisplaysLock::key()` - **never the participants lock** (a judge's save never waits for a
  stream operator; `SetRoundSpotlight` is in `SerializedByLockMessagesTest::NOT_LOCKED`). JSON endpoints
  `set_display_message` (`POST /{_locale}/display-control/{competitionId}/message`) and `set_round_spotlight`
  (`POST /{_locale}/display-control/round/{roundId}/spotlight`): COMPETITION_TOOLKIT_MANAGE on the event loaded from the
  database (organisers + admins, never referees), `X-CSRF-Token`, 422 `{error}`.
- **Signal**: `CompetitionDisplayLiveUpdates::controlChanged()` after the commit → `{"what": "control"}` (events with
  displays only); `runtime.js` fetches at once - no 1.5 s debounce, and a fetch in flight is followed at once.
- **Elements**: `message` (`whenEmpty`/`emptyText`, `maxLines` 1-4, ellipsis; nothing at all - not even its panel -
  without a message and own text) and `spotlight` (a **results type**: `source`, `whenUnpublished`; `pick` `chosen` |
  `latest_finisher` (= `results.latest[0]`), `show` ⊆ table/name/members/flag/result/rank, `whenEmpty`/`emptyText`).
  State key `control: {message, spotlight: DisplayResultRow|null}` only for a design with a shown message/spotlight
  element (every other answer unchanged). The message rides on statement 1 (LEFT JOIN), the spotlight ref on statement 2;
  the chosen entry's row comes from the results' entries statement (run only when somebody is in the spotlight or results
  may show): name/table/members/flags always (the organiser chose to show them), result and rank only as the source
  allows - 3 statements with nobody in the spotlight, 4 with somebody (`DisplayControlControllerTest`). Did not start /
  removed / waitlisted = nobody. No puzzle data in either.
- **Pages**: live control `competition_display_control` (`/{_locale}/display-control/{competitionId}`, phone first,
  data-free shell; "Live control" on the displays list/hub card) - round select (default `LiveResultsCurrentRound`), the
  spotlight picker, the message (Set / Clear / 5 recent as chips), a preview iframe of a display on demand; JSON
  `competition_display_control_state` (`?round=`; message, recent, displays, shown elements per type, the round's
  entries with organiser names + `finishedAtMs`, the spotlight). The round's **stopwatch page** gets a "Spotlight on
  displays" card only for an event with displays (`CompetitionDisplaysPresence::forRound()`, the answer the display
  signals keep warm - 0 statements; cold 1) - otherwise byte-identical. Picker = pure `assets/displays/control_picker.js`
  (chips by table, filter by table digits or folded name/members, "Just finished" 6, `SpotlightChoice` = optimistic tap,
  revert on 422, the last tap queued while one is on its way) + `display_control_controller.js` (lazy, 30 s refresh while
  visible); harness `tests/display-control-harness.mjs` (`DisplayControlScriptTest`).
- **Tests**: `DisplayControlMessageTest`, `RoundSpotlightTest`, `DisplayControlControllerTest`,
  `CompetitionDisplayLiveUpdatesTest` (control signal), runtime harness (control = no debounce), render harness (message,
  spotlight chosen/latest, XSS), schema fixture cases `message: …` / `spotlight: …`, editor harness (catalogue, samples).
- **Not built (v3)**: per-display overrides, message expiry, referee operators, leaderboard highlight of the spotlit row.

## Build and service worker

- Encore entry `display` (`assets/display.js` + `assets/styles/display.scss`) gets its own file without shared split
  chunks (`webpack.config.js`).
- `public/service-worker.js` `PRECACHE_SKIP_ENTRIES` includes `display`: never precached for every visitor
  (`ServiceWorkerInstallTest::testTheDisplayEntryIsNeverPrecached`). The display page registers no service worker.

## Known gaps

- Not walked in a real OBS browser source; no multi-hour soak (D4). The D5 live-signal browser walk is pending (the dev
  hub's origin) → H.
- English only so far (`competition_display.*`); the 5 other locales come with the TR package.
- Live control (v2 L1/L2) not walked in a browser yet (no-Docker mode) - phone 375 control page, 1920 overlay.
- Editor v3 (E1 deferrals): copy/paste across displays, group/ungroup, Shift range-select and multi-reorder in the
  layers list, spacing hints between siblings, segment guides, rotation-aware bounds.
- v2 (R §3): copy from another event, ticker marquee, scenes, animations, 4:3 and portrait
  (the standings element is built - v2 S2 above; the bracket element - v2 S6 above).
- Bracket element (v2 S6) not walked in a browser yet (no-Docker mode) - a 1920 screen with a 3-stage bracket while
  publishing rounds; not tried in OBS.

## Tests

- **Handlers** (`tests/MessageHandler/CompetitionDisplay/`): `CompetitionDisplayHandlersTest`,
  `CompetitionDisplayDesignHandlersTest`, `CompetitionDisplayImagesTest`.
- **Services** (`tests/Services/CompetitionToolkit/`): `DisplayDesignSanitizerTest`, `DisplayPresetsTest`,
  `CompetitionDisplayLiveUpdatesTest`.
- **Controllers** (`tests/Controller/CompetitionToolkit/`): `CompetitionDisplaysPagesTest`,
  `EditCompetitionDisplayControllerTest`, `SaveCompetitionDisplayDesignControllerTest`,
  `UploadCompetitionDisplayImageControllerTest`, `CompetitionDisplayControllerTest`,
  `CompetitionDisplayStateControllerTest` (incl. the 4/3/3 statements), `CompetitionDisplaySignalsTest` (hub spy),
  `DisplaysLinksTest`.
- **Secret puzzles:** `tests/CompetitionToolkit/DisplaySecretPuzzleTest.php` (incl. the stopwatch reveal at a ticked
  start, pick rounds), `SecretPuzzleRoutesTest`, `StopwatchRevealPagesTest` (trait `CreatesCompetitionDisplays`).
- **Read-side guards:** `BlocklistCanaryTest` (documented exemption: no viewer), `BlocklistQueryCoverageTest`,
  `PrivateProfileCanaryTest::testACompetitionDisplayNeverNamesHer`, `PrivateProfileQueryCoverageTest`,
  `DraftCanaryTest` (documented exemption), `DraftVisibilityCoverageTest`.
- **Other:** `DuplicateCompetitionHandlerTest`, `ConvertCompetitionToSeriesHandlerTest`,
  `ConvertCompetitionForeignKeyCoverageTest`, `SerializedByLockMessagesTest`, `ServiceWorkerInstallTest`,
  `ApplyParticipantSheetChangesControllerTest` (sheet signal).
- **Node harnesses:** `tests/display-schema-harness.mjs` → `DisplaySchemaScriptTest`, `display-render-harness.mjs` →
  `DisplayRenderScriptTest` (XSS corpus, innerHTML scan), `display-runtime-harness.mjs` → `DisplayRuntimeScriptTest`
  (throttle, polling, reloads, 404, wake lock, leaks), `display-editor-harness.mjs` → `DisplayEditorScriptTest`.
