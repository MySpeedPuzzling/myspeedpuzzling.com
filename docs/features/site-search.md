# Site search (F12, built 2026-12-05)

The search behind the magnifying glass in the web header and the apps' top bar. Jan picked **"A + new web search"** from
the mockups (`search-mockups` branch, mockup README in the session scratchpad `feedback/F12/mockups/`): the apps get a
native search screen, the web a new overlay; both show the same web panel below their field.

## Hosts

| Host | Who | Field | Template / code |
|---|---|---|---|
| Web overlay | every web page (`is_web()`) except the search page itself | web, focused in the same tap | `site_search/_overlay.html.twig` in `base.html.twig`, `site_search_overlay_controller.js` on `<body>` |
| Search page `/{locale}/search` (`site_search`) | the header link's `href` (no JavaScript), shareable `?q=` | web | `site_search/page.html.twig`, results rendered server-side, `noindex` |
| Native search screen `/native/{locale}/search` (`native_search`) | app shells advertising the bridge component `search` (404 for the web and older shells, `#[OnlyInNativeApp(bridgeComponent: 'search')]`) | native | `site_search/native.html.twig`; iOS `SearchScreen.swift`, Android `MspSearchFragment.kt` |
| Old overlay (`GlobalSearch` Live Component, `global_search_controller.js`, `.global-search*`) | app shells **without** `search` - the store builds before 2027 | web | unchanged, incl. the app-only fixes #583/#597 |

`base.html.twig` decides once: `site_search_web = is_web()`, `old_global_search = is_native_app() and not
native_bridge_component('search')`; a new shell gets neither overlay (its Search is the native screen). The 404 page's
Search button follows the same three ways.

## The panel (`site_search/_panel.html.twig`, `site_search_controller.js`)

One markup for every host (`mode` = overlay | page | native):

- **Empty state** (top to bottom, empty sections hidden): recent searches, "Scan a barcode", your favourite puzzlers,
  Browse (Puzzles, Brands A–Z, Players, Events).
- **Results** while typing: `site_search_results` (`/{locale}/search/results?q=`), an HTML fragment, asked after a
  200 ms pause (`DEBOUNCE_MS`), one request at a time (the older one aborted). `private, no-store`, `noindex`. Nothing
  typed = the favourite puzzlers (the overlay asks on its first open - no page pays for them).
- **Keyboard (combobox)**: the focus stays in the field; ↑/↓/Home/End move the active option
  (`aria-activedescendant`, `role=option` set on the fly), Enter opens it; a `change` on Enter keeps the option. Results
  and empty state live in one `role=listbox` with a `role=group` per section; a polite status line says the count or
  "No matches".
- **Overlay**: header link, `/` (not while typing) and Ctrl/⌘+K open it; Esc, Cancel, the backdrop and a Turbo visit
  close it (the text is cleared, the focus goes back to the opener); Tab is trapped inside (not while a Bootstrap modal
  is open over it). The field is focused synchronously in the opening tap - a phone raises its keyboard only for a focus
  inside the person's own gesture. Desktop: a 42rem panel from the top over the blurred page; below `md` the whole
  screen with Cancel. `body.global-search-shown` is kept as the open signal, so the floating page parts (compare bar,
  homepage CTA, collection bar) and the PWA's pull-to-refresh behave as with the old search. z-index under Bootstrap's
  modals (the members-only modal opens over it).
- Rules without a page are in `assets/site_search.js` (recent list, arrow keys, focus trap, shortcuts) -
  `tests/site-search-harness.mjs` runs them and both controllers with the real Stimulus in jsdom
  (`SiteSearchScriptTest`).

### Recent searches

The query text only - never names, avatars or results, so a later block or private switch always wins (a recent search
runs the query again through the same rules). This device's `localStorage` under the player's own key
`msp-recent-searches:<playerId>` (a guest: `…:guest`); at most 8, newest first, once (case and spacing ignored), at
least 2 characters; × per item and Clear all; rendered with `textContent`. Stored when the person commits to a text:
Enter / the keyboard's Search, a tapped result, a picked recent search, a scanned code - never per keystroke. Never
synced, never sent as a list (the queries themselves reach the server as searches, as before). In the apps it is the
web view's storage.

### Barcode scanner - members only, as before

The panel's scan button (next to the field, desktop and phone) and the "Scan a barcode" row: a member's starts the web
scanner (`barcode_scanner_controller.js`, the code goes into the field and is a recent search); anybody else's opens
`#membersExclusiveModal` (base.html.twig - in the apps it offers no web purchase, `sells_membership()`), the lock icon
as before. In the native screen the shell's scan button asks the page (`scan`), which clicks its own control - the
gate is decided by the server; `scanLocked` in `connect` only draws the lock on the native button.

## Results (`Services\SiteSearch`)

Groups and limits: Puzzles 8 (+ "Show all N" when more), Players 4, Organizers 3, Brands 3, Events 5, Artists 3. The
**group holding the best name match comes first**: a folded name equal to the text (3), starting with it (2), holding
every typed word (1); equal groups keep Puzzles, Players, Organizers, Brands, Events, Artists. A scanned/typed code of
a shown puzzle counts as an exact match. "Sarah Does Puzzles" → the organizer first, "sarah" → the player first. An
**organizer or brand named exactly as typed** (folded: case, accents and outer spaces ignored) outranks even an exact
puzzle or player match and is the first item of its group - "Ravensburger" → Brands first with Ravensburger on top,
even when a puzzle is named "Ravensburger" too.

- **Puzzles**: `SearchPuzzle::byUserInput()` (PuzzleTextSearch - hidden puzzles stay hidden).
- **Players**: `SearchPlayers::fulltext()` - blocked players never (`HiddenPlayers`), a private player only by the exact
  code and then masked (`PrivateProfileAccess`); a leading `#` is dropped (codes are shown as `#CODE`). Names via
  `player_display_name()`.
- **Brands** (new - the old search had none): `SearchBrands` - approved brands with a hub slug and a visible puzzle,
  name containing the text (`immutable_unaccent`, 2+ characters), exact / prefix first, then most puzzles. One LATERAL
  count per matching brand.
- **Organizers**: the organizations directory's own rows (`GetOrganizations::publicDirectory()` -
  `IsOrganizationPubliclyVisible`, the same as `/en/organizations`), with logo, region + country (flag), its series and
  one-time event counts, linking to `organization_detail`.
- **Events**: `SearchEvents::allPublic()` - one statement, publicly visible series (`IsSeriesPubliclyVisible`) and
  events/editions (`IsCompetitionPubliclyVisible`): never a draft, an unapproved or rejected one, admins included. A
  series found by its name keeps its editions out. Order: series, upcoming (running today and undated included) soonest
  first, then past latest first ("Results"). Links through `CompetitionReference` (event / edition / series pages).
- **Matching for organizers and events** = the events page's rule: every typed word in the folded text
  (`SearchText::fold()`), `wjpc`/`ejpc` aliases - **`Value\EventsTextQuery`**, extracted from
  `EventsSearchTwigExtension` (which now delegates to it, behaviour unchanged; `assets/events_index.js` untouched).
  Texts: organizer = name, short name, region, country (page language + English); event = name, series name, place,
  country, "online", the public organizer's names.
- Folding thousands of event texts per keystroke cost ~35 µs each (100 ms for 3,000), so `SiteSearchFolds` keeps the
  folds of a whole list in the cache pool `site_search_folds_cache` (Redis) under the hash of the exact texts - a day;
  a changed name is another list. Folds only (public names); visibility always from the request's own SQL; no service
  state (worker mode).
- Every value is escaped (`highlight()` escapes before it marks; "No matches for “…”" is a translation without
  `|raw`) - `HtmlEscapingCanaryTest::testSiteSearch`.
- Statement budget pinned by `SiteSearchQueryBudgetTest`: 6 statements a guest's search (7 with the puzzles' count),
  +2 signed in; the favourites 1 (+2).

## The apps: native search screen

- Search in the top bar links to `native_search` for shells advertising `search` (`native/_nav_buttons.html.twig`;
  older shells keep `click->global-search#toggleSearchBar`). Path configuration (`NativePathConfiguration::
  SEARCH_SCREEN_ROUTES`): context `modal`, no pull-to-refresh; iOS `modal_style: full` + `view_controller: search`
  (`SceneController` → `SearchScreen`), Android `uri: hotwire://fragment/search` (`MspSearchFragment`) with
  `fallback_uri: hotwire://fragment/web`. The page sends no top bar (`base.html.twig` leaves `_nav_buttons` out).
- **Platform defaults over our own look** (Jan: "native and natural, the UX people are familiar with"): iOS = the
  system `UISearchBar` in the navigation bar with its own Cancel (drawn as ✕ on iOS 26+) and the scan as the field's
  trailing icon (the bookmark slot, as Notes/Mail put an icon there; it gives way to the clear button while there is
  text; a small padlock for non-members), the screen fades in (cross dissolve, no slide, no backdrop); Android =
  Material 3's search view: ←, the bare input (no pill, no leading icon), trailing clear (while there is text) and scan
  icons with the borderless ripple, a divider under the bar, system Back hides the keyboard first, then closes.
- The native field is first responder / focused before the screen animates in - the keyboard is up at once on every
  open, also the first after launch; scrolling the results puts it away (iOS). Results replace the old ones in place
  when they arrive (nothing is cleared while typing - no blink).
- Close (iOS Cancel / ✕, Android ←) closes with the first tap whatever the keyboard does (F19). A bare `UISearchBar`
  disables its Cancel whenever the field stops editing (a tap outside, Search, the scan, a drag) and a tap on the
  disabled button falls through to the field - it only brought the keyboard back; `SearchScreen` re-enables it, as
  `UISearchController` screens keep theirs. Guard: `SearchScreenCloseTests` (UI test against a running site, skipped
  in CI: `TEST_RUNNER_MSP_SITE_TESTS=1`).
- A tapped result is an ordinary link: a default-context visit from the modal - Hotwire closes the screen and pushes
  the page on the tab the search was opened from.
- Placeholder and scan label: native strings in 6 locales until the page sends its own in `connect`.

### Bridge component `search` (native contract, `NativeContractTest`)

| Direction | Event | Data |
|---|---|---|
| web → native | `connect` (once per page) | `{placeholder, scanTitle, scanLocked: bool, query}` |
| native → web | reply to `connect`, as often as needed | `{action: "query", query}` on every change of the field; `{action: "submit", query}` for Search; `{action: "scan"}` for the scan button |
| web → native | `fill` | `{query}` - a recent search picked or a code scanned in the page: the field shows it, nothing is sent back |

On `connect` the shell sends a text typed before the page was there; a page started with `?q=` fills an empty field
(`SearchBridge.onConnect`). Debounced once, in the page. Pure decisions: iOS `SearchBridge` (`SearchBridgeTests`),
Android `SearchBridge` (`SearchBridgeTest`).

**Needs new app builds** (iOS + Android). Until people update, their builds keep today's overlay.

## Guards

`SiteSearchControllerTest` (hosts, old/new shells, members-only scanner for web + app user agents, fragment headers,
locales), `SiteSearchTest` (groups, visibility, order, tiers), `EventsTextQueryTest`, `SiteSearchQueryBudgetTest`,
`SiteSearchScriptTest`; canaries: `BlocklistCanaryTest` (results + page), `PrivateProfileCanaryTest` (by name for the
friend only, by exact code masked), `DraftCanaryTest` (6 items × guest/player/admin), `HtmlEscapingCanaryTest`;
`NativeContractTest` (`search`, `view_controller`, `fallback_uri`), bundled path configurations.
