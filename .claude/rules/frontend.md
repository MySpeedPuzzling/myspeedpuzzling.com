---
paths:
  - "templates/**"
  - "assets/**"
  - "src/Component/**"
  - "src/Twig/**"
  - ".claude/symfony-ux-hotwire-architecture-guide.md"
---

# Frontend: Turbo, Stimulus, Live Components

## Design work (`docs/design-system/impeccable.md`)
Jan does not type design commands: pick the step by the size of the change and just do it. He sees the result, not the process.
- **A look Jan has not picked waits for his yes** (2026-12-22: "users are already used to our design"): before / after pictures at
  390 px and wide, and the apps where they differ; no merge before. A pick from the design lab is his yes for what its picture shows;
  a state no picture shows keeps today's look or is asked about. Never restyle as a side effect.
- **Before you touch a component read its page**, not only `DESIGN.md`: the rule is there, the sizes, states, exceptions and platforms stand in
  `docs/design-system/<component>.md` (the index is its `README.md`). A change of a component changes its page in the same PR.
- **You changed how a page looks: review it** against `DESIGN.md` with the list in `docs/design-system/page-review.md`. Fix small gaps in what
  you touched, write bigger ones into its table; the add-result form only with its own PR.
- **Small fix** (a text, a gap, a bug): reuse what is there; the hook is enough.
- **A page's name and its buttons = `_page_head.html.twig`, the name of a part = `_part_head.html.twig`** (`DESIGN.md` "The Page Title
  Rule"; sizes `$title-size`, `$title-size-wide`, `$heading-size` in `_variables.scss`). Never an own `<h1>` with buttons beside it. The
  buttons fold in CSS alone (`_page-head.scss`). Headings go down one level at a time. A line of facts with dots
  between them = `.facts-line` with a `.facts-dot` at the start of every fact but the first: no dot is left alone where it wraps.
- **A colour is typed once, in `_variables.scss`**, and used by its name (`$primary`, `$text-soft`, …): `HandTypedColourGuardTest`,
  `docs/design-system/colour-unification.md`.
- **Tabs to sister pages = `_tabs.html.twig`** (`DESIGN.md` "The Tabs Rule"), never Bootstrap's `nav-tabs`; in the apps a tab replaces the page.
  An own `<h1>` look or own tabs need a reason in `PageTitleGuardTest`.
- **A visible change to a screen**: read `DESIGN.md` and the pages of the components in it, reuse the shared partial, then cut: what can go, fold away or be said in
  fewer words? Look at the rendered page at 390 px and wide (`~/.claude/skills/impeccable/scripts/impeccable shot <dev url>`,
  `... detect --viewport 390x844 <dev url>`) and fix what you see before you call it done.
- **A new screen or a redesign**: load the skill `impeccable` yourself; also `PRODUCT.md`. Its `shape` before code, its `polish` at
  the end; `critique` first when an existing page is redesigned. Ask Jan only what changes the result, in one round.
- **Online events' pages stay as they are until March 2027** (`links-as-before`): ask `OnlineEventPages` / Twig `online_event_page()`.
- **One coral**: buttons (white label) and links are `$primary`. Never dark text on coral, never a new hand-typed red or grey;
  contrast findings about coral are settled (`docs/design-system/colour-unification.md`). Grey words are `$text-soft`,
  `$gray-600` is for icons, lines and what is switched off (`PaleGreyWordsGuardTest`).
- A real finding in lines you touched is fixed; a false alarm gets `hooks ignore-value ... --file ... --reason`; old findings
  never widen the PR, also when the hook names them in a file you only touched. Mention findings to Jan only when he has to decide.

## Turbo Configuration
- **Turbo Drive is globally enabled** for SPA-like forward navigation
- **Snapshot cache is disabled** via `<meta name="turbo-cache-control" content="no-cache">` — no stale content flashes. Exception: the native apps keep class A and B pages for Back and refresh B in place (`NativeSnapshotPolicy`, `native_page_cache.js`, `native_page_refresh.js` - `.claude/rules/features/mobile-apps.md` "Page cache"); the web is unchanged. A controller that builds DOM or toggles state on a B page must survive a restored copy and a morph of `<main>` (native-chrome.md "Page cache, stage B")
- **Link prefetch is disabled** via `<meta name="turbo-prefetch" content="false">`
- **Back/forward is Turbo's restoration visit, also on the web** (only the pages of online events still load in full, from them and to them, until after 28 February 2027: `back_in_place.js`): no copy is kept, so the page is fetched fresh, the page being left stays until the answer is there, and Turbo scrolls to the old place at once (`back_in_place.js`: no slide) **in the same document** (never answer it with `window.location.href`: every Back then starts at the top). So a script may not count on a new document after Back (page views, listeners, timers: tidy up in `disconnect()`). Rows fetched by "Show more" are gone unless the list remembers them per history entry (`rows_in_steps.js`, `puzzle_load_more_controller.js`: Turbo's `restorationIdentifier`; what a script opened itself: `kept_for_back.js`; the open one of Bootstrap's tabs: `kept_tab_controller.js` on the tablist, `KeptTabScriptTest`); a page that comes back more than a screen shorter starts at the top, Home's feed always (`data-back-at-top`). **A Live Component with "Show more"** puts `data-kept-rows` (`Value\KeptRows`: its list's key and sizes, null while nothing was opened) on its root and reads `RequestedKeptRows::of()` in a `PostMount` before its rows are loaded: Back's own request carries it in a header (`kept_rows.js`), so the first answer has the old place in it. A board that fetches its rows from an address puts it into what every answer brings anew (`LadderTable::keptRowsOf()`, the end of a frame). Only sizes, at most 200 rows, only for the same list; never in an address, never in the shared cache (`KeptRowsTest`: every such list goes in there). Guard: `BackOnTheWebTest`
- **A save in a window over a list** answers `_refresh_in_place_stream.html.twig`: closes it and loads the page again in its place, with the opened rows (`stay_in_place.js`, web and apps; the header above). `EditedResultInList` changes the message when a filter leaves the edited result out: a new list of own results with filters calls it (`EditedResultInListTest`)
- To disable Turbo on specific links or forms, use `data-turbo="false"`
- Turbo Frames still work as before: `<a href="..." data-turbo-frame="modal-frame">`
- **Forms inside the `modal-frame` MUST set an explicit `action:` on `form_start`.** Without it the browser posts to the hosting page URL (not the route that rendered the modal), and the hosting page's response usually includes an empty `<turbo-frame id="modal-frame">` from `base.html.twig` → Turbo swaps the empty frame in → modal silently closes, nothing saved, no error logged. See `.claude/symfony-ux-hotwire-architecture-guide.md` §Gotchas.
- Gate stream responses on the `Turbo-Frame: modal-frame` header, not just `getPreferredFormat() === TurboBundle::STREAM_FORMAT` — Turbo 8 sends stream-accept on every form submission, including full-page ones, so a stream-only check returns the stream for full-page flows too and the redirect is skipped. See Gotchas §2. Guard: `WindowStreamGuardTest` (a form replaced where it stands is listed there with its reason); both answers of each form: `PageOrWindowAnswerTest`.
- **Full-page form POSTs must never answer 200.** Turbo Drive discards a 200 answer to a form submission (only a `console.error`) — no page, no flash, no field error; the visitor sees nothing happen. Redirect on success; re-render with 422. `render()` sets 422 only when handed the `FormInterface` itself (`'form' => $form`), never `$form->createView()`; a valid form re-rendered with a flash needs an explicit `new Response(status: 422)`. Frame submissions (`Turbo-Frame` header) are exempt. `TurboDriveFormResponseSubscriber` logs a warning (→ Sentry) for every such answer a real browser gets
- See `.claude/symfony-ux-hotwire-architecture-guide.md` for modal architecture patterns and the full Gotchas list
- **A page the browser brings back whole** (Back from another site, its back/forward cache) is loaded again so it is never stale (`pwa_lifecycle_controller.js`) - not while a form on it holds something typed and not sent (`assets/unsaved_typing.js`; sent = saved, GET forms do not count). Pinned by `UnsavedTypingTest`.


## Messages (DESIGN.md "The Message Rule")

- **The one floating message**: `templates/_floating_message.html.twig` + `assets/styles/_floating-message.scss` +
  `toast_controller.js` on `<body>`. From a stream `_toast_stream.html.twig`, from a script `say(text, type)` of
  `assets/floating_message.js` (clones the `<template>` in `base.html.twig`), from a Live Component the browser event
  `toast:show`. Never build another one, never pass a duration: 6 s, 10 s with an action or more than 60 characters, longer
  while touched, hovered or focused.
- **After a redirect: `addFlash()`**, `base.html.twig` decides (`flash_floats()`): `success` and `info` up to 120 characters on one
  line float, everything else is the notice above the content (`_flash_notice.html.twig`, `data-flash="<type>"` on both).
  `danger` / `warning` = it did not work, never something that is done. Short, but to be read: `stays` (money, the account,
  something to do) or `waiting` (somebody else's turn). A page answered to a POST (422) floats nothing.
  With a link: a named flash and a line of its own in `base.html.twig` (`AddComparisonSubjectController::ADDED_FLASH`).
- One at a time: a newer one replaces it; two within 500 ms are one answer and follow each other, but one with
  a form (Undo) never waits. It stays until its Undo is answered. It measures what bar lies
  at the bottom (any `fixed` / `sticky` element lower than 40 % of the screen) and stands above it, so a new bar needs
  nothing. **What opens after it lies over it** and stops its clock (`LAYERS` in `toast_controller.js`: a new kind of menu, sheet or
  window goes in there); a message that comes while something is open stands above it, an open `<dialog>` takes it in (outside it is inert). `body:has(.rpe)` keeps it at the top.

## Windows (`assets/styles/_window.scss`, DESIGN.md "The Window Rule")
- A Bootstrap window may open over the shared one: closing it (button, Escape, a tap outside) leaves the lower one open with
  everything typed. A listener for `…bs.modal` on a window checks `event.target`, the events of an inner one bubble
  (`WindowOverWindowScriptTest`).
- One frame for every Bootstrap window, the shared `modal-frame` included: corners, shadow, title, × and "from the bottom" on
  phones, for the web and the apps. Values: `$window-*`, `$shadow-window`, `$shadow-sheet`. It is imported before the pages' own
  styles; only the iPhone app's keyboard rules live elsewhere (`_native-app.scss`). A page adds no corners, shadow or place.
- A phone browser's keyboard lies over the window's end: `assets/window_keyboard.js` gives it that much room (`docs/features/mobile-apps/keyboard.md`).
- One that has to be a `<dialog>` (over a form, over another window): `<dialog class="modal">` around the same inside, `showModal()`.
  It never has `.show`: a script asks for `dialog[open]` too. Its `.bottom-edge` for the iPhone app stands inside it.
- `modal-dialog-scrollable` = only the body scrolls; without it the `.modal` scrolls and nothing inside is clipped (pickers' lists).

## The list behind ⋯ (`templates/action_list/`, `assets/action_list.js`, DESIGN.md "The List Rule")
- A Bootstrap dropdown whose `<ul>` has the class `action-list` and prints `action_list/_attributes.html.twig` (title, second line,
  picture). Each `.dropdown-item` holds `action_list/_line.html.twig`; what deletes also has `action-list-danger` and stands last
  after a divider. A shared button in a list: `in_list: true`.
- On a phone the same `<ul>` is a `popover` while it is open: it stays in its row, form or Live Component and is painted above
  everything. Never move it, never give it an id (a header and its compact bar print the same list).
- Clicks that hit no line stop in the list, so `row-link` around it hears nothing.
- A puzzle's list: `puzzle/_dropdown_actions.html.twig`, what removes in `puzzle/_dropdown_removals.html.twig`; a seller's offer:
  `sell-swap/_own_offer_lines.html.twig`; behind a page title's ⋯: the `menu` of `_page_head.html.twig`, `<li>`s with these lines.
- One of many is chosen (an order, a country): each line is `action_list/_choice.html.twig` (tick, `aria-current`), no icons.
  A long list opens with that line in sight: the list's own `scrollTop`, never `scrollIntoView()` or `scrollBy()`; by a key at its first line.
- A list a script of the participants sheet builds: `listLineHtml()` (`assets/participants_sheet/sheet_grid.js`) prints the same line; the menu at a cell (`.sheet-cell-menu`) has the look without the class.
- A stream that draws a list again passes the same title, second line and picture as the page (`ActionListTest`).

## Asking first (`assets/question.js`, `templates/_question.html.twig`)
- "Delete this?" on a page for players: `data-turbo-confirm` (the question, then what happens) + `data-native-confirm-button`
  (the verb, max. 40 characters) + `data-native-confirm-style="destructive"` where something is gone, on the form or its button.
  The web opens our own question, the apps the system's box (iOS reads the same attributes and needs the unchanged text). Never a
  bare `confirm()`. Without the verb the browser's box asks: admin pages and the few places that `DestructiveActionsAskFirstTest`
  lists. Organiser pages ask with `organizer/_confirm_dialog.html.twig` (same look, the focus always on Cancel) or as here; leaving with unsaved changes still asks with
  the browser's box (`turbo:before-visit` needs its answer at once).
- A form with `data-turbo="false"` also needs `onsubmit="return window.askFirst ? askFirst(event) : confirm(this.dataset.turboConfirm)"`.
- A button a script listens to (a Live Component's action): the same attributes + the `onclick` of
  `RoundTableManager.html.twig` (`askFirstOnClick`, with the browser's box for a cached older script).
- A window with the class `question` that a script opens itself: `markTapped(dialog)` (`assets/tapped.js`) before `showModal()`.
- A script: `await ask(question, { yes, danger: true, opener })`. The answer comes later: read again what it acts on.
- The question sits in the browser's top layer, above every Bootstrap window, and keeps Escape for itself.
- Only a question that needs a count from the server, a small choice, a third answer or a script's words is a Bootstrap window:
  `_question_window.html.twig` in a `.modal-dialog.modal-question`; in `modal-frame` its wrapper and the button that opens it both
  carry `data-modal-size="modal-question"` (the bar of ticked puzzles: `danger` or `asks` on the action).

## Notices (DESIGN.md "The One Notice Rule")

- **A box that stays on a page** is `templates/_notice.html.twig` (`problem`, `waiting`, `info`, `done`, `tip`), never `class="alert"`:
  `NoticeTest` holds the list of pages that still have one, and it only gets shorter. Always `with_context = false` / `only`.
- In a card or a form `inside: true`. Rich words and forms go into the blocks `body` / `actions` of an embed. A tip gets × from
  its `hint` (a `HintType`), only for somebody signed in.
- In a window a refusal or an error is the first thing in `.modal-body`; a hint about one field stays at the field. With something
  under it, it stands in a `<div class="mb-3">`, an answer to a sent form also with `role="alert"`.

## The computer's top bar (`templates/desk_bar/`, DESIGN.md "The Top Bar Rule", `docs/design-system/top-bar.md`)
- From 992 px on the web only (`is_web()`): words, More, Me. Phones and apps keep the header around it byte for byte; `html.desk-off`
  (very large letters) shows that header on a computer too, so its old parts stay in `base.html.twig`.
- **A new menu line goes into two lists**: `_account_menu_items.html.twig` (phones, apps) and `desk_bar/_me.html.twig` - or a reason in
  `DeskBarTest`. Which word is lit: `DeskBarWord`.
- One bell and one message badge per page, only restyled there. An offset from the top is `--header-height`, never a number.

## Private addresses
A page whose address carries a secret (a personal competition link, a claim link, a password reset, a gallery) tells the
address to nobody. Two independent halves:
- **Google Analytics hears only addresses we built** (`assets/analytics_address.js`): site + path + the parameters in
  `MEASURED_PARAMETERS` (campaign and ad-click marks), everything else is dropped. `analytics_controller.js` tells each page
  view itself (`send_page_view: false`, one per `turbo:load` at a new address) and gives the same to whatever GA sends later
  (`gtag('set')`, the first one before `config`, or the site search event carries the raw address); a referrer of ours is only the site. GA's enhanced measurement reads addresses by itself and wins over
  `set`, so `keepAddressesOut()` stands before `dataLayer`: its history events are dropped, the address of a sent form or
  a clicked link is cut. **Never hand GA `location.href`, a path or a link of your own**; `gtag('event', …)` needs none.
  A filter that changes the address is no page view.
- **A page with a secret in its address has no analytics at all**, and the layout's links (Feedback `url`, progression
  `return`) leave the address out. `PrivateAddress` decides it: any `{…token}` in the route, its `QUERY_PARAMETERS`, and
  `?return=` back to such a page - **a new page with a `{token}` sets nothing**. A layout include tests
  `private_address|default(false)`. No analytics on error pages either (a mangled personal link).
- GA stays in a Turbo document, so it is **off (`ga-disable-<id>`) from every `turbo:visit`** until a page with the
  `analytics` controller is shown and 1.5 s old (GA reads a changed address after one); our page views wait for that. The
  filter above is the second net, for what happens on the page. Turbo works to and from private pages as everywhere - nothing to set on their forms.
- `{% set no_analytics = true %}` is for a page whose route does not tell; it also turns Turbo Drive off (galleries).
- `PrivateAddressCanaryTest` asks about every new `{variable}` and `?parameter=` of a controller: a secret goes into
  `PrivateAddress`, anything else into the test's lists. `AnalyticsScriptTest` runs the real controller. Public on purpose:
  `/play/{slug}`, `/@{code}`, `/puzzled/2026/{code}` - but the venue QR code's `?k=` is a secret (`QUERY_PARAMETERS`; the
  page moves it into a cookie and redirects to the clean address at once, venue.md "As built: the door").

## Frontend Architecture

- **Scripts run in Safari 15 and old Android WebViews too**; Babel adds no missing function (`.at(-1)`, `findLast`, `:has()` in
  `querySelector()` …): the list is in `NestedHasSelectorTest`. `requestSubmit()` is fine (`request_submit.js`).
- **Form fields** (`docs/design-system/forms.md`): a form of a player's page starts with `{% form_theme form 'form/fields.html.twig' %}`; fields by hand include `form/_label`, `_help`, `_error`, `_choice` (switch, tick), such a form ends with `form/_end`. Star or "optional" is worked out by `FieldMarkExtension`; the option `field_mark` corrects it where the server says something else - never change `required` for the look. Pages move family by family; which organiser pages still say " * Required" is in the doc
- **Our own icons**: `{{ own_icon('wish', 'off', 'me-1') }}` - look `line` (a fact), `off` (soft coral: choose or open) or `on` (red: chosen, yours); a script toggles the one class `own-icon--on` on the `<i>`. One icon = one meaning: take the name from the dictionary in `docs/design-system/icons.md` before you use or draw one
- **The puzzle icon** is Lucide's `puzzle` through `{{ include('_puzzle_icon.html.twig', {class: 'bi me-1'}) }}` (an `<i>` with the glyph's classes holding an inline 1em SVG - Jan 2026-12-06, the Android tab's piece; iOS's tab uses an SF Symbol), never `bi-puzzle`
- **Stimulus Controllers** (`assets/controllers/`): Interactive components (stopwatch, barcode scanner, charts)
- **Live Components** (`src/Component/`): Server-rendered dynamic components
- **A page of an older release** whose Live Components cannot re-render (stale checksum, or a signed prop that no longer fits
  after a `LiveProp` type was narrowed) is reloaded by `StaleLiveComponentPageSubscriber`; a repeat within 10 min reaches Sentry.
- **Every list runs edge to edge on phones** (below 576 px; DESIGN.md "The Edge to Edge Rule"): the mixin
  `list-edge-to-edge` (`assets/styles/_mixins.scss`) on the list, never negative margins of its own. `sm` is 500 px here,
  so no `media-breakpoint-down(sm)` for what belongs to it; `var(--list-edge-room)` is the side room inside.
- **A page that only says one thing** (private list, dead link, used voucher, error page; DESIGN.md "The One Thing Page Rule") is
  `_one_thing.html.twig`, never an alert or a card; a private list uses `collections/_private_list.html.twig`, which never says
  the list's own name. Its test calls `OneThingPageAssertions`.
- **A fold** (question and answer, a part that opens; DESIGN.md "The Fold Rule") is `_fold.html.twig` in a `.fold-list`, never
  Bootstrap's accordion or an own `<details>` with an own arrow. Its `id` is linked from elsewhere: never rename it;
  `data-controller="fold"` on the list opens the one the address names. "Tell me more" inside a text is `more: true`. Folded
  on a phone only to save room and open on a computer = the mixin `details-open-from` (footer, membership
  benefits). Pages not moved yet keep theirs until they are touched.
- **A list with nothing in it** (DESIGN.md "The Nothing Here Rule") is `_nothing_here.html.twig`: the kind of its rows (`puzzles`, `results`, `people`, `events`, `offers`, `photos`; by the width of its place, not the screen), a sentence,
  a button; its texts under `nothing_here.*`. The owner's list gets the button, anybody else's only the sentence. A Turbo
  stream that empties a list renders the same partial as the page.
  After a filter or a search: `_nothing_found.html.twig` ("Nobody fits all 3 filters", "Nothing found for …"), its "Clear all"
  calls the same action as the bar above the list; a list filtered by a script hands it `in_browser` and `assets/nothing_found.js`.
- **A part that comes after the page = `_loading.html.twig` + `loading-place`** (DESIGN.md "The Loading Rule"): a lazy frame, a
  deferred Live component (`data-loading-place-live-value`), a box a script fills. Nothing for 1 s, then grey shapes in the real
  rows' boxes, after 10 s and on a failure "Try again". Never a spinner of its own. In a window somebody opened the shapes stand from the start
  (`ls-now` on the place: the bell, `players/_card_waiting.html.twig`, the line-up sheet). The page's own window (`modal-frame`) does it
  by itself, after 300 ms, and holds what was tapped pressed until then (`data-window-coming`): a link needs nothing for it.
- **A list a Live component filters or sorts = `ls-list`** around its rows and their number, never around the filters: the old rows stay
  and fade after 1 s (`_loading.scss` reads the component's `aria-busy`; nothing fades for "Show more"). No `data-loading="show"` wheel.
- **A Live component's request that was cut off** ends by itself and is said once (`assets/live_lost_request.js`): a view "This did
  not load.", an action "… Check if it worked." It is never sent again. A script with words of its own sets `displayError = false`
  in `response:error`; one that asks again after an error (`MultiscanTray`) goes into `LEFT_ALONE`.
- **Filters above a list** (`docs/design-system/filters.md`): `filters/_bar.html.twig` with `FilterPill`s, the search before it
  (`filters/_search`). In the address, so Back brings them again; a members' filter is dropped in the component for everybody
  else. No spinner in the row. More than yes/no filters: every field once in `filters/_sheet` (`_part` each; phones and apps a
  sheet, a computer a panel under the pill), the order beside the count = `filters/_sort`. Pages not moved yet keep theirs.
- **The end of a list that goes on = `_show_more.html.twig`** (DESIGN.md "The Show More Rule"): hand it how the list grows (a Live
  action, a frame, a link, a script's `data-*`), what is shown and the total if the page knows it; "Show all" needs a
  `showAllRows` action or an address and is offered up to `ShowAll::UP_TO`. `show_more_controller.js` moves the focus and speaks
  (`announce()` of `assets/live_region.js`, the page's one live region). Leaderboards still have `leaderboards/_show_more`.
  A short list whose rest is folded away: `_show_rest.html.twig` as the `summary` of a `<details class="show-rest-list">` (its
  comment shows how); a whole table or a second group is a `_fold` with `wide`, last in a card with the class `fold--ends-card`.
  A list with all its rows in the page and filters in the browser (the library's five): `_rows_in_steps.html.twig` +
  `assets/rows_in_steps.js`. A waiting row has the class `row-waits`; an inline `display: none` means "the filters hide it" - never mix them.
- **Pages with addresses of their own = `_page_numbers.html.twig`** (DESIGN.md "The Page Numbers Rule"): hand it the route, its
  parameters (filters) and the page; `jumps: true` only for the catalogue's indexed lists. Never `page-link` on a player's page.
- **Bootstrap's CSS custom properties are `--cz-*`, never `--bs-*`** (the theme compiles Bootstrap 5.2 with `$prefix: cz-`): `var(--#{$prefix}border-color)` in SCSS, `--cz-…` in a template or a page entry without the variables. Bootstrap 5.2 has no secondary-color, secondary/tertiary-bg, `*-subtle`, `*-emphasis` or form-(in)valid-color property - use `$text-muted`, `--cz-gray-*`, `$form-feedback-invalid-color`, `tint-color()`/`shade-color()`. `CssCustomPropertyPrefixTest` fails on any `--bs-` read or write
- **Never a second Back in the apps (`web-back`)**: every app screen has the native ‹ (a sheet its ✕), so a page's own link back to its parent ("‹ Back to sign in", the "Back to" chip, "← Messages", a bottom "Back to profile settings") carries the class `web-back` - the one rule in `_native-app.scss` hides it under `html.native-app`, the web is unchanged. Put it on the link; on the wrapper when that holds only the link (no gap stays); on the arrow alone when the link's words still say something (an event's name above a competitor). Prefer `_return_back_button.html.twig` / `_page_crumbs.html.twig`, which have it; an address of your own goes into `_back_button.html.twig` (the one look of Back in words: small grey "Back to", dark name). A layout without `html.native-app` (the live entry page) uses `{% if is_web() %}`. **Keep** Back where the native one does something else: steps of a flow or wizard, a step inside a modal, leaving a filter or preview, "what next" buttons, print sheets. `NativeBackLinkTest` finds every link with a left arrow or an English text "Back" / "Back to …" and fails until it has the class or a reason in its list (polish.md R4-5)
- **`:hover` only where something hovers**: the build's PostCSS step `assets/build/postcss-hover-only.js` wraps every `:hover` rule in `@media (hover: hover)` (a tap left hover stuck on touch - polish.md "Hover on touch"); write hover as usual, pressed feedback on touch is `:active`; a rule that must keep hover on touch says `--hover-on-touch: 1;`. Inline `<style>` is not processed
- **A page glides only within itself**: `scroll-behavior: smooth` sits on `html:where(:not([aria-busy]))` (app.scss), so a tapped link's page starts at its top, or at its `#place`, at once. A plain `#place` link on the same page is a Turbo visit too (it asks for the page again and jumps): on the web give it, or what holds the links, `jump_link_controller.js` `glide` (Membership, Insights, the moderator guide; a holder needs `click->`), in the apps leave it plain. `jump` = at once, for long lists.
- **Less motion when asked for** (polish.md "Reduced motion"): `assets/styles/_reduced-motion.scss`, imported LAST in `app.scss`, ends every transition/animation at once under `prefers-reduced-motion: reduce` (Android "Remove animations", iOS Reduce Motion) - .01ms, so the end events still fire; busy spinners keep turning (add a new one to its list). Scripts take `scrollBehavior()` / `prefersReducedMotion()` from `assets/reduced_motion.js` - never a literal `behavior: 'smooth'` (`ReducedMotionTest`); charts draw without animation
- **Lazy puzzle pictures** (`lazy_puzzle_image()`): transparent over the grey box until `loaded` - the first four of a list rendered with it, the rest by their `onload`. A morph that keeps an `<img>` can take `loaded` away from a picture that never loads again (a re-sorted Live list moving a row out of the first four - grey boxes, 2026-12-12), so `assets/lazy_image_reveal.js` gives it back after every Live Component render and Turbo render/morph (`LazyImageRevealScriptTest`, the real library)
- **iOS app, keyboard up**: `<html>` carries `native-keyboard-up` and every web modal is as high as what is left above the keyboard (`_native-app.scss`, `native_keyboard_fields_controller.js`) - iOS never shrinks the layout viewport, `vh`/`dvh`/`fixed` do not know the keyboard. Never scroll the page back when iOS pans it (`docs/features/mobile-apps/keyboard.md` "Sheets above the keyboard"). A fixed sheet or bar with fields that is no Bootstrap `.modal` gets neither: it needs its own rule under `native-keyboard-up` and, for a sheet, a place in `OWN_SCROLLER` (`native_keyboard_keep.js`) - the scanner's "not found" sheet was missed twice.
- **A short form that ends its page** (field + button, nothing below) gets the class `keyboard-keep`, else the iOS app leaves both under the keyboard with no way to scroll (`native_keyboard_keep.js`, `docs/features/mobile-apps/keyboard.md`).
- **A date on a page**: `|format_date('medium')`, `result_date()`, `event_dates()`, in PHP a locale from `DateLocale`, in a script `dateLocale()` of `assets/date_locale.js` - English is "8 Oct 2026", "19:30"; never `|date('d.m.Y')` for a person (`EnglishDatesTest`).
- **Date and time fields: one picker** (Jan 2026-12-12): a text input with class `date-picker` + `data-datepicker-options` (`dateFormat` = what the server reads), never `type="date"` / `datetime-local` / `time` or a Symfony date type with html5 on (`DateFieldsUseThePickerTest`). `datepicker_controller.js` builds flatpickr: our calendar with a mouse; on a touch-first phone (`isTouchFirst()` + flatpickr's user-agent check - an iPad with a desktop user agent keeps the calendar) flatpickr's mobile mode = the device's own picker, the form field hidden and still posting `dateFormat`. A field loaded later (modal, frame, Live part) sits in its own `data-controller="datepicker"`; in a Live Component the box is `data-live-ignore` with an id carrying the values (a server change replaces it); in a modal `static: true`, or the calendar over the window as on "Edit time" (`openOverWindow()`: it follows the window's scrolling, Escape closes only the calendar). Many days at once (`mode: multiple`) always get the calendar. Scripts set a day through `_flatpickr.setDate()`; the shown input is `mobileInput ?? altInput`. An optional field gets a × on the desktop (`addClearButton()`, label `forms.clear` from `<body data-datepicker-clear>`; a field with its own end icon - `pe-5` + `i.position-absolute.end-0` beside it - gets the × before the icon, never over it). The controller destroys its pickers on disconnect. One exception on purpose: My data's spreadsheet cell editor (`my_data_edit_controller.js`) keeps the browser's date input - typed from the keyboard, Enter saves. A value equal to its placeholder is kept (`keepGivenValue()` - flatpickr alone empties the field); a time field with `allowInput` reads "1800" / "6 pm" (`typed_clock_time.js`). Tests: `DatePickerScriptTest` (real flatpickr, phone + desktop)
- **A page must let go of itself when Turbo replaces it** (`docs/features/mobile-apps/performance.md`): the apps keep one document per tab for the whole session, so anything left holding an element of the page that went (a Bootstrap instance, a listener on `window`/`document`, a library's own registry) keeps that whole `<body>`. A controller removes in `disconnect()` exactly the function it added (never a fresh `bind()`), disposes the Bootstrap instances it made (`disposeBootstrapInstance()`) and destroys what a library built; `assets/left_page_release.js` sweeps Bootstrap's leftovers (Modals before the render: `Modal.dispose()` takes every Modal resize handler off `window`), `native_page_cache.js` takes srcset / sizes / media off every Back copy that goes and points `src` at an empty picture (Chromium keeps a never-shown copy's responsive pictures; the plain `src` would be fetched, no `src` keeps it again). The live stream (`mercure_hub_controller.js`) lives in its module and survives visits. Background refreshes on "shown again" go through `assets/refresh_coalesce.js` (shown again + the morph's `msp:page-refreshed` arrive together - one ask). Pins: `LeftPageReleaseScriptTest`, `MercureHubScriptTest`, `NativePageCacheScriptTest`, `ShownAgainRefreshScriptTest`
- **A file input that accepts by extension takes its `accept` from `PlatformDetector::acceptExtensions()`**, never a literal `.xlsx,.csv`: the Android app's picker (Hotwire Native) reads the first entry as a MIME type and opens nothing ("No apps can perform this action", 2026-12-19). MIME types (`image/*`) are fine (`SpreadsheetPickerAcceptTest`).
- **A members-only lock = `members_only/_glass.html.twig`** (`docs/features/membership-page.md` "How a lock looks"), never a blur, a screenshot or a "Members exclusive" button of your own.
- **Sharing a page = `_share_link_button.html.twig`** (`share_link_controller.js`; `docs/features/sharing.md`): the apps' share sheet (bridge `share`), a browser's own sheet, else copy + "Link copied". Hand it the page's clean absolute URL (never `?return=`) and a title, never build another share widget; the icon defaults to the platform's (`bi-share` in the Android app). Gate it like the page: nothing for a secret puzzle, a draft / non-public event, a private list. Where each page has it and why: the doc's table
- **Twig Templates** (`templates/`): Server-side rendered views with reusable partials
- **The homepage** (`templates/homepage.html.twig`, `_homepage.scss`) shares the apps' guest Home pieces - the cover wall and "Today in the community" partials with a `--web` look, the anonymous `CommunityShowcase` snapshot (in both privacy canaries); design and SEO notes in `docs/features/homepage.md`

## Performance Optimizations
See `docs/performance-optimizations.md` for details on LCP & CLS optimizations:
- Critical CSS strategy (inline styles for skeleton rendering, `<main>` not hidden)
- Font loading with `display=optional` (no FOUT)
- Dynamic imports for flatpickr and barcode scanner polyfill
- Selective Bootstrap SCSS imports (excluded: offcanvas, carousel, popover, tooltip)
- Skeleton placeholder height alignment for Live Components
