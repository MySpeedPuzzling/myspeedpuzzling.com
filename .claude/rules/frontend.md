---
paths:
  - "templates/**"
  - "assets/**"
  - "src/Component/**"
  - "src/Twig/**"
  - ".claude/symfony-ux-hotwire-architecture-guide.md"
---

# Frontend: Turbo, Stimulus, Live Components

Messages, windows, the list behind ⋯, asking first, notices and the computer's top bar: `components.md` beside this file, loaded in the same moments.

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
- **Large letters** (phones up to 200 %): the mixin `large-letters($limit)` (`_mixins.scss`), never an own `@container` in rem: in the apps only words
  grow, rem and queries stay (`_letter_size.html.twig`, native-chrome.md "Large letters"). Look at 320 px and 200 % in German too.
- **A colour is typed once, in `_variables.scss`**, used by its job, never a grey: `$card`, `$ink`, `$line`; `$white` = words on coral
  (`HandTypedColourGuardTest`, `docs/design-system/colours-by-job.md`).
- **Tabs to sister pages = `_tabs.html.twig`** (`DESIGN.md` "The Tabs Rule"), never Bootstrap's `nav-tabs`; in the apps a tab replaces the page.
  An own `<h1>` look or own tabs need a reason in `PageTitleGuardTest`.
- **A visible change to a screen**: read `DESIGN.md` and the pages of the components in it, reuse the shared partial, then cut: what can go, fold away or be said in
  fewer words? Look at the rendered page at 390 px and wide (`~/.claude/skills/impeccable/scripts/impeccable shot <dev url>`,
  `... detect --viewport 390x844 <dev url>`) and fix what you see before you call it done.
- **A new screen or a redesign**: load the skill `impeccable` yourself; also `PRODUCT.md`. Its `shape` before code, its `polish` at
  the end; `critique` first when an existing page is redesigned. Ask Jan only what changes the result, in one round.
- **Online events' pages stay as they are until March 2027** (`links-as-before`): ask `OnlineEventPages` / Twig `online_event_page()`.
- **One coral** (purple in the dark, `docs/design-system/colours-by-job.md` "The main colour"): buttons (white label) are `$primary-fill`, links `$primary-ink`. Never dark text on coral, never a new hand-typed red or grey;
  contrast findings about coral are settled (`docs/design-system/colour-unification.md`). Grey words are `$text-soft`,
  `$quiet` is for icons, lines and what is switched off (`PaleGreyWordsGuardTest`).
- A real finding in lines you touched is fixed; a false alarm gets `hooks ignore-value ... --file ... --reason`; old findings
  never widen the PR, also when the hook names them in a file you only touched. Mention findings to Jan only when he has to decide.

## Turbo Configuration
- **Turbo Drive is globally enabled** for SPA-like forward navigation
- **Snapshot cache is disabled** via `<meta name="turbo-cache-control" content="no-cache">` — no stale content flashes. Exception: the native apps keep class A and B pages for Back and refresh B in place (`NativeSnapshotPolicy`, `native_page_cache.js`, `native_page_refresh.js` - `.claude/rules/features/mobile-apps.md` "Page cache"); the web is unchanged. A controller that builds DOM or toggles state on a B page must survive a restored copy and a morph of `<main>` (native-chrome.md "Page cache, stage B")
- **Link prefetch is disabled** via `<meta name="turbo-prefetch" content="false">`
- **Back/forward is Turbo's restoration visit, also on the web** (only the pages of online events still load in full, from them and to them, until after 28 February 2027: `back_in_place.js`): no copy is kept, so the page is fetched fresh, the page being left stays until the answer is there, and Turbo scrolls to the old place at once (`back_in_place.js`: no slide) **in the same document** (never answer it with `window.location.href`: every Back then starts at the top). So a script may not count on a new document after Back (page views, listeners, timers: tidy up in `disconnect()`). Rows fetched by "Show more" are gone unless the list remembers them per history entry (`rows_in_steps.js`, `puzzle_load_more_controller.js`: Turbo's `restorationIdentifier`; what a script opened itself: `kept_for_back.js`; a browser's reload keeps that identifier, `entry_over_reload.js`, `EntryOverReloadTest`; the open one of Bootstrap's tabs: `kept_tab_controller.js` on the tablist, `KeptTabScriptTest`). **A Live Component with "Show more"** puts `data-kept-rows` (`Value\KeptRows`: its list's key and sizes, null while nothing was opened) on its root and reads `RequestedKeptRows::of()` in a `PostMount` before its rows are loaded: Back's own request carries it in a header (`kept_rows.js`), so the first answer has the old place in it. A board that fetches its rows from an address: `docs/design-system/long-lists.md`. Only sizes (at most 200 rows, only for the same list) and the private filters of a page others open too (`KeptRows::$collection`, `$ownFields`; `docs/design-system/filters.md`); never in an address, never in the shared cache (`KeptRowsTest`: every such list goes in there). Guard: `BackOnTheWebTest`
- **An error page inside the site** (a link or a form that ends in 404 / 500) runs no script again: Turbo would run `app.js` a second
  time, so its tags carry `data-turbo-eval="false"` and `error_page.js` brings the late styles along; a page of another build loads in
  full. It starts at its top (Turbo scrolls no error page). A new head script that must run once per document gets the attribute too. Guards: `ErrorPageScriptTest`, `ErrorPagesTest`
- **An address no route knows (or a wrong method) is refused before the sign-in is read**: `logged_user.profile` is null there for a
  signed-in player too. What the frame says to guests only ("Sign in", the newsletter) or tells the apps about the sign-in
  (`auth-state`, `widget`, `msp-native-auth`) asks `viewer_is_known()` first (`ViewerIsKnown`, `ErrorPageViewerTest`); in place of the face
  or "Sign in" stands a plain "Me", the phone bar's address (`desk_bar/_me_unknown`). The sign-in is
  not read for it: mostly bots ask for such addresses, their page costs no session and no query. Its language is the beginning of the
  address (`/de/…`, `UnknownAddressLocaleSubscriber`), never the visitor's; without one (our Czech addresses too) it is English.
- **A form that leads to a place** (`redirectToRoute(…, ['_fragment' => 'hidden-results'])`) needs nothing more: `fetch()` drops the
  `#…` of a redirect, so `AnchorAfterFormSubscriber` names the place in the header `X-Page-Anchor` of the page the redirect ends at
  (session, only for the request that follows, known by Turbo's `Accept` of a form), and `anchor_after_form.js` goes there in
  `turbo:load`, before the paint (in `turbo:render` Turbo still scrolls to the top after it). The address stays without the `#`, so
  Back and a reload never jump - and a script that reads `location.hash` hears nothing. At least 12 px below the bars, the
  app's too, also without a `scroll-margin`. Not to a place in a shut fold, not when the page says above its content what did not work or is left to do (flash
  `warning`, `danger`, `stays`, `waiting`: it starts at its top), not for a visitor without a session. Tests: `AnchorAfterFormScriptTest`, `AnchorAfterFormSubscriberTest`
- **A save in a window over a list** answers `_refresh_in_place_stream.html.twig`; a new list of own results with filters
  calls `EditedResultInList` (`docs/design-system/long-lists.md`)
- To disable Turbo on specific links or forms, use `data-turbo="false"`
- Turbo Frames still work as before: `<a href="..." data-turbo-frame="modal-frame">`
- **Forms inside the `modal-frame` MUST set an explicit `action:` on `form_start`.** Without it the browser posts to the hosting page URL (not the route that rendered the modal), and the hosting page's response usually includes an empty `<turbo-frame id="modal-frame">` from `base.html.twig` → Turbo swaps the empty frame in → modal silently closes, nothing saved, no error logged. See `.claude/symfony-ux-hotwire-architecture-guide.md` §Gotchas.
- Gate stream responses on the `Turbo-Frame: modal-frame` header, not just `getPreferredFormat() === TurboBundle::STREAM_FORMAT` — Turbo 8 sends stream-accept on every form submission, including full-page ones, so a stream-only check returns the stream for full-page flows too and the redirect is skipped. See Gotchas §2. Guard: `WindowStreamGuardTest` (a form replaced where it stands is listed there with its reason); both answers of each form: `PageOrWindowAnswerTest`.
- **Full-page form POSTs must never answer 200.** Turbo Drive discards a 200 answer to a form submission (only a `console.error`) — no page, no flash, no field error; the visitor sees nothing happen. Redirect on success; re-render with 422. `render()` sets 422 only when handed the `FormInterface` itself (`'form' => $form`), never `$form->createView()`; a valid form re-rendered with a flash needs an explicit `new Response(status: 422)`. Frame submissions (`Turbo-Frame` header) are exempt. `TurboDriveFormResponseSubscriber` logs a warning (→ Sentry) for every such answer a real browser gets
- See `.claude/symfony-ux-hotwire-architecture-guide.md` for modal architecture patterns and the full Gotchas list
- **A page the browser brings back whole** (Back from another site) is loaded again, never stale (`pwa_lifecycle_controller.js`), but not over something typed and not sent (`unsaved_typing.js`, no GET forms; `UnsavedTypingTest`). **A short text** (a comment) keeps its words on the device till sent: `kept-words` on the field (`kept_words.js`; a field that never starts empty says in `fresh` what it holds then).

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

- **`:has()` in the site's sheet is paid by every long page**: WebKit asks each such rule about each element that comes in. Never a
  loop of `:nth-child()` inside `:has()` there, it goes into its page's template (`advancement_step_form.html.twig`); inside `:has()`
  name what is looked for, not `> *` (`HasRulesGuardTest`; to measure whole sheets: `assets/build/measure-put-in.swift`).
  What is styled **behind** a `:has()` has a class too, never `> *` or `> span`: in Chrome one such rule makes every change
  style the whole page again (same test; why: `docs/design-system/long-lists.md`).
- **No size container (`container-type`, `large-letters-container()`) inside a `<fieldset>`**: Chromium gives it the height 0 when
  something above it comes or goes while something inside changes. Make the card around the fieldset the container
  (`ContainersInFieldsetsGuardTest`).
- **Scripts run in Safari 15 and old Android WebViews too**; Babel adds no missing function (`.at(-1)`, `findLast`, `:has()` in
  `querySelector()` …): the list is in `NestedHasSelectorTest`. `requestSubmit()` is fine (`request_submit.js`).
- **Form fields** (`docs/design-system/forms.md`): a form of a player's page starts with `{% form_theme form 'form/fields.html.twig' %}`; fields by hand include `form/_label`, `_help`, `_error`, `_choice` (switch, tick), such a form ends with `form/_end`. Star or "optional" is worked out by `FieldMarkExtension`; the option `field_mark` corrects it where the server says something else - never change `required` for the look. Pages move family by family; which organiser pages still say " * Required" is in the doc
- **Our own icons**: `{{ own_icon('wish', 'off', 'me-1') }}` - look `line` (a fact), `off` (soft coral: choose or open) or `on` (red: chosen, yours); a script toggles the one class `own-icon--on` on the `<i>`. One icon = one meaning: take the name from the dictionary in `docs/design-system/icons.md` before you use or draw one
- **The puzzle icon** is Lucide's `puzzle` through `{{ include('_puzzle_icon.html.twig', {class: 'bi me-1'}) }}` (an `<i>` with the glyph's classes holding an inline 1em SVG - Jan 2026-12-06, the Android tab's piece; iOS's tab uses an SF Symbol), never `bi-puzzle`
- **Stimulus Controllers** (`assets/controllers/`): Interactive components (stopwatch, barcode scanner, charts)
- **A controller that sits in every row of a list never reads a size and changes the page in its own turn**: each reading then lays the whole
  list out again. The first one that connects reads them all and then changes them all, **in the same turn**: an observer or a frame comes
  after Back has set the page's place, and the rows move away from it (`expandable_text_controller.js`, `ExpandableTextScriptTest`)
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
- **A list with nothing in it** (DESIGN.md "The Nothing Here Rule") is `_nothing_here.html.twig`: `icon` (one of our own per page, the same after a filter: the menu's, or `puzzle`, `time`, `team`,
  `event`, `offer`, `photo`), a sentence, a button, never drawn rows (they say "still loading"); `small` in a window; its texts under `nothing_here.*`. The owner's list gets the button, anybody else's only the sentence. A Turbo
  stream that empties a list renders the same partial as the page.
  After a filter or a search: `_nothing_found.html.twig` ("Nobody fits all 3 filters", "Nothing found for …"), its "Clear all"
  calls the same action as the bar above the list; a list filtered by a script hands it `in_browser` and `assets/nothing_found.js`. A line
  between the count and the rows of such a list gets the target `aboveRows`: it steps back while a search finds nothing.
- **A part that comes after the page = `_loading.html.twig` + `loading-place`** (DESIGN.md "The Loading Rule"): a lazy frame, a
  deferred Live component (`data-loading-place-live-value`), a box a script fills. Nothing for 1 s, then grey shapes in the real
  rows' boxes, after 10 s and on a failure "Try again". Never a spinner of its own. In a window somebody opened the shapes stand from the start
  (`ls-now` on the place: the bell, `players/_card_waiting.html.twig`, the line-up sheet). The page's own window (`modal-frame`) does it
  by itself, after 300 ms, and holds what was tapped pressed until then (`data-window-coming`): a link needs nothing for it.
- **A picker that fetches its entries = `showWaitingRows()`** (`assets/waiting_rows.js`, last before Tom Select starts; loading.md "An open list"): grey rows after 1 s,
  words after 10 s and on a failure (`callback()` without a list = it failed, `callback([])` = there is none). People offered before anything is typed: `fetchFirstRows()`, never waited for before the picker is there. `TurningWheelGuardTest`, `WaitingRowsScriptTest`.
- **A list a Live component filters or sorts = `ls-list`** around its rows and their number, never around the filters: the old rows stay
  and fade after 1 s (`_loading.scss` reads the component's `aria-busy`; nothing fades for "Show more"). No `data-loading="show"` wheel.
- **A Live component's request that was cut off** ends by itself and is said once (`assets/live_lost_request.js`): a view "This did
  not load.", an action "… Check if it worked." It is never sent again. A script with words of its own sets `displayError = false`
  in `response:error`; one that asks again after an error (`MultiscanTray`) goes into `LEFT_ALONE`.
- **Filters above a list** (`docs/design-system/filters.md`): `filters/_bar.html.twig` with `FilterPill`s, the search before it
  (`filters/_search`). In the address, so Back brings them again; a members' filter is dropped in the component for everybody
  else. No spinner in the row. More than yes/no filters: every field once in `filters/_sheet` (`_part` each; phones and apps a
  sheet, a computer a panel under the pill), the order beside the count = `filters/_sort`. Lists of one's own: "Remember my filters"
  (`remembered_filters.js`; what the server filters, also marketplace, puzzle database, a puzzle's times, MSP Rating, Insights: `remembered_lists.js`, a new filter goes into its `LISTS`; Players, Records, Level/AP/Karma: also `RememberedPages::FILTERS`; `filters/_remember`; never on somebody else's or a club's list). Pages not moved yet keep theirs.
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
- **A page glides only within itself**: `scroll-behavior: smooth` sits on `html:where(:not([aria-busy]))` (app.scss), so a tapped link's page starts at its top, or at its `#place`, at once. A plain `#place` link on the same page is a Turbo visit too (it asks for the page again and jumps): on the web give it, or what holds the links, `jump_link_controller.js` `glide` (Membership, Insights, the moderator guide; a holder needs `click->`), in the apps leave it plain. `jump` = at once, for long lists - and for every such link in or beside a form: in the apps a plain one is a visit and what was typed is gone (`SamePageLinksInTheAppsTest`; "Go there" of a refused form is `field`).
- **A refused form shows its topmost mistake by itself** (`assets/refused_form.js`, `docs/design-system/forms.md`): nothing to add per
  form. A script that refuses by itself calls `showThisField()` / `moveIntoSight()` of `assets/first_wrong_field.js`, never `scrollIntoView`.
- **Less motion when asked for** (polish.md "Reduced motion"): `assets/styles/_reduced-motion.scss`, imported LAST in `app.scss`, ends every transition/animation at once under `prefers-reduced-motion: reduce` (Android "Remove animations", iOS Reduce Motion) - .01ms, so the end events still fire (`_reduced-motion-first.scss`, imported FIRST: what declares no transition has none, so a size set by a script is there at once); busy spinners keep turning (add a new one to its list). Scripts take `scrollBehavior()` / `prefersReducedMotion()` from `assets/reduced_motion.js` - never a literal `behavior: 'smooth'` (`ReducedMotionTest`); charts draw without animation
- **Lazy puzzle pictures** (`lazy_puzzle_image()`): transparent over the grey box until `loaded` - the first four of a list rendered with it, the rest by their `onload`. A morph that keeps an `<img>` can take `loaded` away from a picture that never loads again (a re-sorted Live list moving a row out of the first four - grey boxes, 2026-12-12), so `assets/lazy_image_reveal.js` gives it back after every Live Component render and Turbo render/morph (`LazyImageRevealScriptTest`, the real library)
- **The end of the screen = three lengths** of `:root` in `app.scss`, never `env(safe-area-inset-bottom)` of your own (`PageEndTest`):
  a bar at the very edge has `bottom: var(--page-bar)` and `var(--page-safe)` in its padding, what floats above the edge
  `calc(1rem + var(--page-end))`, a box as high as the screen takes `var(--page-bar)` off. Sheets and windows lie over the page's end and ask the device.
- **iOS app, keyboard up**: `<html>` carries `native-keyboard-up` and every web modal is as high as what is left above the keyboard (`_native-app.scss`, `native_keyboard_fields_controller.js`) - iOS never shrinks the layout viewport, `vh`/`dvh`/`fixed` do not know the keyboard. Never scroll the page back while the keyboard is up; the script does it once it is gone (`docs/features/mobile-apps/keyboard.md` "Sheets above the keyboard"). A fixed sheet or bar with fields that is no Bootstrap `.modal` gets neither: it needs its own rule under `native-keyboard-up` and, for a sheet, a place in `OWN_SCROLLER` (`native_keyboard_keep.js`) - the scanner's "not found" sheet was missed twice.
- **A short form that ends its page** (field + button, nothing below) gets the class `keyboard-keep`, else the iOS app leaves its button under the keyboard. The last field of any page comes up by itself, nothing to set (`native_keyboard_keep.js`, `docs/features/mobile-apps/keyboard.md`).
- **A date on a page**: `|format_date('medium')`, `result_date()`, `event_dates()`, in PHP a locale from `DateLocale`, in a script `dateLocale()` of `assets/date_locale.js` - English is "8 Oct 2026", "19:30"; never `|date('d.m.Y')` for a person (`EnglishDatesTest`).
- **Date and time fields: one picker** (Jan 2026-12-12): a text input with class `date-picker` + `data-datepicker-options` (`dateFormat` = what the server reads), never `type="date"` / `datetime-local` / `time` or a Symfony date type with html5 on (`DateFieldsUseThePickerTest`). `datepicker_controller.js` builds flatpickr: our calendar with a mouse; on a touch-first phone (`isTouchFirst()` + flatpickr's user-agent check - an iPad with a desktop user agent keeps the calendar) flatpickr's mobile mode = the device's own picker, the form field hidden and still posting `dateFormat`. A field loaded later (modal, frame, Live part) sits in its own `data-controller="datepicker"`; in a Live Component the box is `data-live-ignore` with an id carrying the values (a server change replaces it); in a modal `static: true`, or the calendar over the window as on "Edit time" (`openOverWindow()`: it follows the window's scrolling, Escape closes only the calendar). Many days at once (`mode: multiple`) always get the calendar. Scripts set a day through `_flatpickr.setDate()`; the shown input is `mobileInput ?? altInput`. An optional field gets a × on the desktop (`addClearButton()`, label `forms.clear` from `<body data-datepicker-clear>`; a field with its own end icon - `pe-5` + `i.position-absolute.end-0` beside it - gets the × before the icon, never over it). The controller destroys its pickers on disconnect. One exception on purpose: My data's spreadsheet cell editor (`my_data_edit_controller.js`) keeps the browser's date input - typed from the keyboard, Enter saves. A value equal to its placeholder is kept (`keepGivenValue()` - flatpickr alone empties the field); a time field with `allowInput` reads "1800" / "6 pm" (`typed_clock_time.js`). Tests: `DatePickerScriptTest` (real flatpickr, phone + desktop)
- **What asks a width on `resize` also listens to the query** (`matchMedia(…).addEventListener?.('change', sameHandler)`, removed
  again): WebKit often sends `resize` before a turned tablet's query has its new answer, and no other one after it. The handler may
  run twice; a harness plays both orders (`TurnedWindowsScriptTest`). It moves the page after the turn too, and an iPad's `innerWidth`
  is the old one in that `resize`: what stands beside something in the page asks `Turn` (`assets/after_turn.js`),
  which also tells when the page grows after its last scroll.
- **A long box with container queries whose parents change `display` at a breakpoint loses the reader's place in WebKit**: built anew it has
  no height for one layout, the scroll is cut to the short page, before any event. In Safari the place stays, in our iPad app it does not: the page is held tall for the other columns in advance (`place_at_turn_controller.js`).
- **A page must let go of itself when Turbo replaces it** (`docs/features/mobile-apps/performance.md`): the apps keep one document per tab for the whole session, so anything left holding an element of the page that went (a Bootstrap instance, a listener on `window`/`document`, a library's own registry) keeps that whole `<body>`. A controller removes in `disconnect()` exactly the function it added (never a fresh `bind()`), disposes the Bootstrap instances it made (`disposeBootstrapInstance()`) and destroys what a library built; `assets/left_page_release.js` sweeps Bootstrap's leftovers (Modals before the render: `Modal.dispose()` takes every Modal resize handler off `window`), `native_page_cache.js` takes srcset / sizes / media off every Back copy that goes and points `src` at an empty picture (Chromium keeps a never-shown copy's responsive pictures; the plain `src` would be fetched, no `src` keeps it again). The live stream (`mercure_hub_controller.js`) lives in its module and survives visits. Background refreshes on "shown again" go through `assets/refresh_coalesce.js` (shown again + the morph's `msp:page-refreshed` arrive together - one ask). Pins: `LeftPageReleaseScriptTest`, `MercureHubScriptTest`, `NativePageCacheScriptTest`, `ShownAgainRefreshScriptTest`
- **A file input that accepts by extension takes its `accept` from `PlatformDetector::acceptExtensions()`**, never a literal `.xlsx,.csv`: the Android app's picker (Hotwire Native) reads the first entry as a MIME type and opens nothing ("No apps can perform this action", 2026-12-19). MIME types (`image/*`) are fine (`SpreadsheetPickerAcceptTest`).
- **A members-only lock = `members_only/_glass.html.twig`** (`docs/features/membership-page.md` "How a lock looks"), never a blur, a screenshot or a "Members exclusive" button of your own.
- **Sharing a page = `_share_link_button.html.twig`** (`share_link_controller.js`; `docs/features/sharing.md`): the apps' share sheet (bridge `share`), a browser's own sheet, else copy + "Link copied". Hand it the page's clean absolute URL (never `?return=`) and a title, never build another share widget; the icon defaults to the platform's (`bi-share` in the Android app). Gate it like the page: nothing for a secret puzzle, a draft / non-public event, a private list. Where each page has it and why: the doc's table
- **The homepage** (`templates/homepage.html.twig`, `_homepage.scss`) shares the apps' guest Home pieces - the cover wall and "Today in the community" partials with a `--web` look, the anonymous `CommunityShowcase` snapshot (in both privacy canaries); design and SEO notes in `docs/features/homepage.md`

## Performance Optimizations
See `docs/performance-optimizations.md` for details on LCP & CLS optimizations:
- Critical CSS strategy (inline styles for skeleton rendering, `<main>` not hidden)
- Font loading with `display=optional` (no FOUT)
- Dynamic imports for flatpickr and barcode scanner polyfill
- Selective Bootstrap SCSS imports (excluded: offcanvas, carousel, popover, tooltip)
- Skeleton placeholder height alignment for Live Components
