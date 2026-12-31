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
- **Your favourite puzzlers** (Jan 2026-12-06: kept, but by priority, not A-Z): the first 10 (`SiteSearchFavorites::LIMIT`
  - one row on a phone, scrolled sideways) in the add form's order, `GetCoPuzzlers::favoritesInPickerOrder()` - the
  pair/team picker's rule (`RECENT_DAYS`): the ones puzzled with in the last 30 days first, latest first, then by how
  often (the decaying score breaks ties), counted over the same pairs and teams (a team with a hidden member counts for
  nobody). Favourites never puzzled with follow, the latest active first (`community_player_stats.last_solved_at` -
  the Players page's precomputed activity), then by name. Blocked players never; a private one the viewer may not see
  by code with the hat-and-glasses avatar, and their own activity is not read (it would hint at it) - they follow by code.
  "See all" → the favourites page (`player_favorite_puzzlers`). One statement (budget unchanged).
- **Results** while typing: `site_search_results` (`/{locale}/search/results?q=`), an HTML fragment, asked after a
  200 ms pause (`DEBOUNCE_MS`), one request at a time (the older one aborted). `private, no-store`, `noindex`. Nothing
  typed = the favourite puzzlers (the overlay asks on its first open - no page pays for them). The answer is
  `_answer.html.twig`: the filter chips + the groups; the panel puts the chips into their own place above the listbox.
- **Filter chips** (F18, Jan's pick from the mockups - Spotify / Instagram / App Store): `All · Puzzles 128 · Players 12
  · …` (`_filters.html.twig`), the group labels in the results' own order (`results.order`) after All; only types with
  results, the row only when at least two have some. The numbers are **real totals**, counted by the very statements
  that read the rows (players, brands, artists: a window `COUNT(*) OVER ()` on the same SQL; organizers and events: the
  PHP-filtered lists before the cut; puzzles: the existing count) - so a blocked player, a private one found by name, a
  draft or unapproved event, a secret puzzle's artist is never in a number. A chip asks the same endpoint with `type`
  (`SiteSearchResults::type()` = whitelist, anything else = All) at once: that group only, up to 30
  (`SiteSearch::TYPE_LIMIT`); the other groups are still read with their usual limits (the chips' numbers). When the
  type has more, it ends with "Show all N …" (`_show_all.html.twig`, the same option as the puzzles' one) to the
  group's own list with the text: puzzles `puzzles?search=`, players the Players page's instant search
  (`players?search=`, the code without "#"), organizers the directory's filter box (`organizations?q=` - the box starts
  with it), events the events page's search (`events?q=`), artists `artists?q=`; brands: the A–Z directory has no text
  filter - "Brands A–Z" at the typed text's first letter (`#brands-<letter>`, else `#brands-other`), no number. The chosen chip stays while typing (Spotify); a text with none of it answers All - the
  server decides (`data-type` of the answer). Clearing the text goes back to All. The order of the chips is decided by
  the mixed view's rows, so a chip never reorders the chips - brands included: the chosen Brands chip puts an exact
  name from further down first in its list, but the group order is read from the statement's first three, sorted as
  the mixed view sorts them. Toggle buttons (`aria-pressed`) in a labelled
  `role=group`, outside the results' listbox (a listbox holds options only); Tab reaches them, Enter/Space choose and
  keep the focus on the chip; a mouse click leaves the focus in the field (the arrow keys keep moving through the
  results); the status line says the type ("Puzzles – Results: 30"). **Pinned** (`position: sticky`) at the top of
  the results, one block with the field (`.ss-body` has no room above it: a pinned part stands below its scroller's padding, and the
  results showed in that strip): the overlay's scroller, under the site header on the search page (`--header-height`), right under the
  shell's field in the apps (the search screen keeps its white bar - not under the iOS 26 glass); options reached by
  the arrow keys scroll clear of it (`scroll-margin-top`). The search page renders them as its form's submit buttons
  (`?q=&type=` without JavaScript) and keeps `?type=` in the address. On a phone the row scrolls sideways; the chosen
  chip is scrolled into view after every answer.
- **Keyboard (combobox)**: the focus stays in the field; ↑/↓/Home/End move the active option
  (`aria-activedescendant`, `role=option` set on the fly), Enter opens it; a `change` on Enter keeps the option. Results
  and empty state live in one `role=listbox` with a `role=group` per section; a polite status line says the count or
  "No matches".
- **Overlay**: header link, `/` (not while typing) and Ctrl/⌘+K open it; Esc, the × button, the backdrop and a Turbo visit
  close it (the text is cleared, the focus goes back to the opener); Tab is trapped inside (not while a Bootstrap modal
  is open over it). The field is focused synchronously in the opening tap - a phone raises its keyboard only for a focus
  inside the person's own gesture. Desktop: a 42rem panel from the top over the blurred page; below `md` the whole
  screen. **Close button** (F21): × next to the scan button, its twin (same size, corners, ground), accessible name
  "Close search" (`site_search.close`, `aria-keyshortcuts="Escape"`), the same way out as Esc (the focus back to the
  opener); the small "Esc" hint inside it only where a keyboard is likely (`hover: hover` + `pointer: fine`, from `md`) -
  on touch just the × (it replaced the phone's "Cancel" text). **No sideways jump** (F20): the page stops scrolling
  while it is open, and hiding a classic scrollbar would widen the page by its width - `lockPageScroll()`
  (`site_search.js`, Bootstrap's ScrollBarHelper recipe on inline styles) gives that width to the body and the
  full-width `.fixed-top/.fixed-bottom/.is-fixed/.sticky-top` elements as padding (a sticky header also a negative margin,
  so its background reaches the edge) and gives every value back once the close fade has ended (the sheet does not
  slide either); re-opened during the fade it is not locked twice. Overlay scrollbars (macOS "when scrolling", phones)
  are 0 px: only the overflow changes. A Bootstrap modal opened over it measures no scrollbar, adds nothing and restores
  what it found; its Esc closes only the modal (Bootstrap takes `.show` away before the key reaches the document, so the
  overlay also checks `defaultPrevented` / `body.modal-open` - before this one Esc closed both), and a lock released
  while a modal is still there waits for its `hidden.bs.modal` (else the modal would put the lock back afterwards).
  Measured (Chromium, classic 15 px scrollbar, 1280 px): header and content left edges 0 px apart before / open /
  closed, and with the members-only modal opened over it and both closed. `body.global-search-shown` is kept as the open signal, so the floating page parts (compare bar,
  homepage CTA, collection bar) and the PWA's pull-to-refresh behave as with the old search. z-index under Bootstrap's
  modals (the members-only modal opens over it).
- Rules without a page are in `assets/site_search.js` (recent list, arrow keys, focus trap, shortcuts, scroll lock) -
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

- **Puzzles**: `SearchPuzzle::byUserInput()` (PuzzleTextSearch - hidden puzzles stay hidden). A brand, a piece count or a
  code may be typed with the name ("summer time trefl 500" - puzzle-names README "Word by word"), and the whole name of a brand finds its
  puzzles after the names ("A brand alone" there), so "ravensburger" lists what its row in Brands counts.
  **Boxes with several puzzles** (`GetPuzzleBoxes::named()`, `BOXES_LIMIT` 3) stand above the puzzles, a row each that leads to the
  box's page; never by a hidden puzzle, and without one. A box named exactly as typed brings the group up like a puzzle would. One
  statement more, only when puzzles were found and from three letters on: under 1 ms with 41 boxes among 49,000 puzzles.
  **How they look:** the shared compact row (`puzzle/_row_compact.html.twig`, puzzle-search-filters.md "Compact rows") inside the
  hit's own link, boxes too: the picture whole, the pieces first, then the brand, below them the estimate or one's own best time.
  On the picture sit the tick or the heart and, for members, the difficulty. The typed text stays marked in the name and in the
  code. What is the player's own comes from `GetOwnMarksOnPuzzles`, `GetPlayerBestSoloTimes` and `GetPuzzleDifficulty`, asked for
  the puzzles shown only, never for the whole history: the answer is fetched while somebody types. In the first the team half
  (`IN`) is read once a statement; joined to the own half with `OR` in one `EXISTS` it was read again for every puzzle.
  **"Your copy"** (a puzzle the player has; with more of them "· 2 copies") is a line of its own close under the facts, its icon under
  theirs; on a wide list (36 rem) it stands at the end of the facts' line. One place in every language: put in the line wherever it
  fits, one list had both. It is a link beside the row's, never inside it. "In your collection" is said to screen readers.
  **Side room:** the rows stand 16 px from the edge of a phone everywhere. In the overlay the list brings them itself, on the
  search page and in the apps the page's column has them already (`.ss-mode-page`, `.ss-mode-native`); there the filter chips
  and their line run out of the screen (`edge-to-edge`).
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
- **Marks** (`highlight()`, `SearchHighlighter` - every search surface): compared through `SearchText::fold()`, the
  marks mapped back onto the characters as written ("Cats got" marks "Cat's Got", "lodz" marks "Łódź"). The whole
  typed text first wherever the text holds it (the puzzle search finds names holding it in one piece), then with the
  punctuation of either side spaced or dropped ("spiderman" marks "Spider-Man", puzzle-names README "Punctuation
  key"); only a text
  without it gets each typed word marked - 3+ characters anywhere, shorter only at a word start (a lone "g" lit up
  every g of "Salvage Hunting" before).
- Every value is escaped (`highlight()` escapes before it marks; "No matches for “…”" is a translation without
  `|raw`) - `HtmlEscapingCanaryTest::testSiteSearch`.
- Statement budget pinned by `SiteSearchQueryBudgetTest`: 6 statements a guest's search (7 with the puzzles' count),
  +2 signed in, with puzzles found another +2 (tick and heart, own best times) and a member's +1 (difficulty); the
  favourites 1 (+2). The chips' numbers cost no statement more (window counts / the PHP lists), a
  chosen type neither.

### Nothing found as typed

Built 2026-12-29 for the site search (window, page, the apps' screen) and the puzzle database (`/puzzle`, with its
filters). Only when **every** group is empty; a search that finds anything costs no statement more
(`SearchFallbackTest::testTheCost`). `Services\PuzzleSearchFallback` tries two things, a statement each:

1. **The same words in any order** ("time summer" → "Summer Time"; `Value\PuzzleWordsInAnyOrder`): texts of 2 to 5 words,
   all of them in **one** name of a puzzle, whole words first. Nothing is said about it: the person's own words are in the
   names, and marked there. Puzzles only.
2. **A typing mistake repaired** (below). "No matches for “harry poter”. Showing results for “harry potter”." stands between
   the chips and the results (`_repair.html.twig`, outside the listbox, read to screen readers with the number of results),
   with the way to add a puzzle that is missing: the typed name may be right. Puzzles and their boxes, brands and artists of
   the repaired text; "Show all" and the next pages go on with it.

Both have a time limit in the database (`Services\TimeLimitedQueries`), 30 and 70 ms: what is stopped there is "nothing found", as
before, never an error.

The two are never mixed: a repaired word in another order finds nothing. **People are never repaired**, nor organizers or
events: with the Players chip or a `#code` nothing is tried, a repair would say something about who is here.

### Typing mistakes

- **The words** (`Query\GetSearchWords`): every word of 3+ letters in a name of a public puzzle, a brand or an artist, with
  the number of puzzles holding it. A word known only from hidden or unapproved puzzles, or from ones whose picture is still
  hidden, is not in it. `Services\SearchWords` keeps the list packed in the cache pool `search_words_cache` (Redis), 15
  minutes; it is built after a response, never while somebody waits - an old list serves until then. A list from before a
  puzzle was hidden gives nothing away: the repaired text is searched by the normal search with its own rules.
  A failed build is tried again after a minute and told once an hour, searches go on without repairs. From about 100,000 words on think of a table.
- **The rule** (`Value\SearchTypingMistakes`; a mistake = a letter wrong, missing, too many, or two swapped): one mistake in a
  word, two from 8 letters; only words of 2+ puzzles are offered; at most two repaired words in a text. Numbers, codes, short
  words and other scripts stay as typed. A word alone is judged more strictly: no other word confirms the choice.
- **A word we know may be a mistake too** ("doubtful"), beside other words only, one mistake, and only when no word is unknown.
  Three kinds, each a line of `isDoubtful()` that can go by itself: a part of longer words ("hary" is in "zachary"), the
  last word when a listed word starts with it ("poter", "poterie"), a word of a single puzzle.
- **Which one is shown**: up to three texts are counted in one statement by the search's own rules and filters
  (`SearchPuzzle::countEach()`); the fewest mistakes, then the most puzzles found. For a word alone the word of the most
  puzzles, so "ravensburgr" is Ravensburger and not Ravensburg.
- Known and accepted: a surname one letter from another ("petersen") stays as typed; two mistakes in a word of 7 letters too.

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
- A search opened right after the launch stays open (iOS, F19b): the tab preload (`TabPreload`, 1.0 / 1.6 / 2.2 s after
  the first page) routed the hidden tabs' first pages, and Hotwire's route of a page dismisses what is presented over
  that tab - the tab bar presents the search screen (and the ☰ / sign-in sheets) for every tab, so it closed by itself.
  The preload now waits while anything is presented (or the app is in the background) and loads once it is gone, the
  three tabs still 0.6 s apart (`TabPreloadTests`, `ScreensRightAfterLaunchTests`).
- A tapped result is an ordinary link: a default-context visit from the modal - Hotwire closes the screen and pushes
  the page on the tab the search was opened from.
- Placeholder and scan label: native strings in 6 locales until the page sends its own in `connect`.
- **A start type** (the Community page's "Search puzzlers" row, phase-1-community.md): `native_search?type=players`
  opens the screen on that kind even with no text (`NativeSearchController` honours `?type=` alone). The panel carries
  it as `data-site-search-type-value` with the "Search puzzlers" placeholder; `site_search_controller.js` starts on it,
  goes back to it when the field is cleared, and keeps it when an answer has no chips row (one kind of results). Guards:
  `SiteSearchControllerTest` (the attribute) and the harness scenario "native from the Community page"
  (`SiteSearchScriptTest`).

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
locales), `SiteSearchTest` (groups, visibility, order, tiers, counts = the chosen type's whole list, ≤ 30, fallback to All,
drafts never counted), `SiteSearchFiltersTest` (chips markup, `type`, the search page without JavaScript, a blocked or
private player in no number), `GetCoPuzzlersTest` (the favourites' order), `EventsTextQueryTest`,
`SiteSearchQueryBudgetTest`, `SearchFallbackTest` (nothing found as typed: both searches, secrets, cost), `SearchTypingMistakesTest`,
`SearchWordsTest`, `SiteSearchScriptTest` (chips, the repair's line, focus, the scroll lock); canaries: `BlocklistCanaryTest` (results + page), `PrivateProfileCanaryTest` (by name for the
friend only, by exact code masked), `DraftCanaryTest` (6 items × guest/player/admin), `HtmlEscapingCanaryTest`;
`NativeContractTest` (`search`, `view_controller`, `fallback_uri`), bundled path configurations.
