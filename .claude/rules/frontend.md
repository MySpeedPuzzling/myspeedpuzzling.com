---
paths:
  - "templates/**"
  - "assets/**"
  - "src/Component/**"
  - "src/Twig/**"
  - ".claude/symfony-ux-hotwire-architecture-guide.md"
---

# Frontend: Turbo, Stimulus, Live Components

## Turbo Configuration
- **Turbo Drive is globally enabled** for SPA-like forward navigation
- **Snapshot cache is disabled** via `<meta name="turbo-cache-control" content="no-cache">` — no stale content flashes. Exception: the native apps keep class A and B pages for Back and refresh B in place (`NativeSnapshotPolicy`, `native_page_cache.js`, `native_page_refresh.js` - `.claude/rules/features/mobile-apps.md` "Page cache"); the web is unchanged. A controller that builds DOM or toggles state on a B page must survive a restored copy and a morph of `<main>` (native-chrome.md "Page cache, stage B")
- **Link prefetch is disabled** via `<meta name="turbo-prefetch" content="false">`
- **Back/forward navigation uses native browser behavior** — restoration visits are intercepted in `app.js` and redirected to `window.location.href` for reliable scroll restoration and iOS swipe-back
- To disable Turbo on specific links or forms, use `data-turbo="false"`
- Turbo Frames still work as before: `<a href="..." data-turbo-frame="modal-frame">`
- **Forms inside the `modal-frame` MUST set an explicit `action:` on `form_start`.** Without it the browser posts to the hosting page URL (not the route that rendered the modal), and the hosting page's response usually includes an empty `<turbo-frame id="modal-frame">` from `base.html.twig` → Turbo swaps the empty frame in → modal silently closes, nothing saved, no error logged. See `.claude/symfony-ux-hotwire-architecture-guide.md` §Gotchas.
- Gate stream responses on the `Turbo-Frame: modal-frame` header, not just `getPreferredFormat() === TurboBundle::STREAM_FORMAT` — Turbo 8 sends stream-accept on every form submission, including full-page ones, so a stream-only check returns the stream for full-page flows too and the redirect is skipped. See Gotchas §2.
- **Full-page form POSTs must never answer 200.** Turbo Drive discards a 200 answer to a form submission (only a `console.error`) — no page, no flash, no field error; the visitor sees nothing happen. Redirect on success; re-render with 422. `render()` sets 422 only when handed the `FormInterface` itself (`'form' => $form`), never `$form->createView()`; a valid form re-rendered with a flash needs an explicit `new Response(status: 422)`. Frame submissions (`Turbo-Frame` header) are exempt. `TurboDriveFormResponseSubscriber` logs a warning (→ Sentry) for every such answer a real browser gets
- See `.claude/symfony-ux-hotwire-architecture-guide.md` for modal architecture patterns and the full Gotchas list


## Frontend Architecture
- **The puzzle icon** is Lucide's `puzzle` through `{{ include('_puzzle_icon.html.twig', {class: 'bi me-1'}) }}` (an `<i>` with the glyph's classes holding an inline 1em SVG - Jan 2026-12-06, the Android tab's piece; iOS's tab uses an SF Symbol), never `bi-puzzle`
- **Stimulus Controllers** (`assets/controllers/`): Interactive components (stopwatch, barcode scanner, charts)
- **Live Components** (`src/Component/`): Server-rendered dynamic components
- **Bootstrap's CSS custom properties are `--cz-*`, never `--bs-*`** (the theme compiles Bootstrap 5.2 with `$prefix: cz-`): `var(--#{$prefix}border-color)` in SCSS, `--cz-…` in a template or a page entry without the variables. Bootstrap 5.2 has no secondary-color, secondary/tertiary-bg, `*-subtle`, `*-emphasis` or form-(in)valid-color property - use `$text-muted`, `--cz-gray-*`, `$form-feedback-invalid-color`, `tint-color()`/`shade-color()`. `CssCustomPropertyPrefixTest` fails on any `--bs-` read or write
- **`:hover` only where something hovers**: the build's PostCSS step `assets/build/postcss-hover-only.js` wraps every `:hover` rule in `@media (hover: hover)` (a tap left hover stuck on touch - polish.md "Hover on touch"); write hover as usual, pressed feedback on touch is `:active`; a rule that must keep hover on touch says `--hover-on-touch: 1;`. Inline `<style>` is not processed
- **Less motion when asked for** (polish.md "Reduced motion"): `assets/styles/_reduced-motion.scss`, imported LAST in `app.scss`, ends every transition/animation at once under `prefers-reduced-motion: reduce` (Android "Remove animations", iOS Reduce Motion) - .01ms, so the end events still fire; busy spinners keep turning (add a new one to its list). Scripts take `scrollBehavior()` / `prefersReducedMotion()` from `assets/reduced_motion.js` - never a literal `behavior: 'smooth'` (`ReducedMotionTest`); charts draw without animation
- **Lazy puzzle pictures** (`lazy_puzzle_image()`): transparent over the grey box until `loaded` - the first four of a list rendered with it, the rest by their `onload`. A morph that keeps an `<img>` can take `loaded` away from a picture that never loads again (a re-sorted Live list moving a row out of the first four - grey boxes, 2026-12-12), so `assets/lazy_image_reveal.js` gives it back after every Live Component render and Turbo render/morph (`LazyImageRevealScriptTest`, the real library)
- **Date and time fields: one picker** (Jan 2026-12-12): a text input with class `date-picker` + `data-datepicker-options` (`dateFormat` = what the server reads), never `type="date"` / `datetime-local` / `time` or a Symfony date type with html5 on (`DateFieldsUseThePickerTest`). `datepicker_controller.js` builds flatpickr: our calendar with a mouse; on a touch-first phone (`isTouchFirst()` + flatpickr's user-agent check - an iPad with a desktop user agent keeps the calendar) flatpickr's mobile mode = the device's own picker, the form field hidden and still posting `dateFormat`. A field loaded later (modal, frame, Live part) sits in its own `data-controller="datepicker"`; in a Live Component the box is `data-live-ignore` with an id carrying the values (a server change replaces it); in a modal `static: true`. Many days at once (`mode: multiple`) always get the calendar. Scripts set a day through `_flatpickr.setDate()`; the shown input is `mobileInput ?? altInput`. An optional field gets a × on the desktop (`addClearButton()`, label `forms.clear` from `<body data-datepicker-clear>`). The controller destroys its pickers on disconnect. One exception on purpose: My data's spreadsheet cell editor (`my_data_edit_controller.js`) keeps the browser's date input - typed from the keyboard, Enter saves. Tests: `DatePickerScriptTest` (real flatpickr, phone + desktop)
- **A page must let go of itself when Turbo replaces it** (`docs/features/mobile-apps/performance.md`): the apps keep one document per tab for the whole session, so anything left holding an element of the page that went (a Bootstrap instance, a listener on `window`/`document`, a library's own registry) keeps that whole `<body>`. A controller removes in `disconnect()` exactly the function it added (never a fresh `bind()`), disposes the Bootstrap instances it made (`disposeBootstrapInstance()`) and destroys what a library built; `assets/left_page_release.js` sweeps Bootstrap's leftovers (Modals before the render: `Modal.dispose()` takes every Modal resize handler off `window`), `native_page_cache.js` takes srcset / sizes / media off every Back copy that goes and points `src` at an empty picture (Chromium keeps a never-shown copy's responsive pictures; the plain `src` would be fetched, no `src` keeps it again). The live stream (`mercure_hub_controller.js`) lives in its module and survives visits. Background refreshes on "shown again" go through `assets/refresh_coalesce.js` (shown again + the morph's `msp:page-refreshed` arrive together - one ask). Pins: `LeftPageReleaseScriptTest`, `MercureHubScriptTest`, `NativePageCacheScriptTest`, `ShownAgainRefreshScriptTest`
- **Twig Templates** (`templates/`): Server-side rendered views with reusable partials
- **The homepage** (`templates/homepage.html.twig`, `_homepage.scss`) shares the apps' guest Home pieces - the cover wall and "Today in the community" partials with a `--web` look, the anonymous `CommunityShowcase` snapshot (in both privacy canaries); design and SEO notes in `docs/features/homepage.md`

## Performance Optimizations
See `docs/performance-optimizations.md` for details on LCP & CLS optimizations:
- Critical CSS strategy (inline styles for skeleton rendering, `<main>` not hidden)
- Font loading with `display=optional` (no FOUT)
- Dynamic imports for flatpickr and barcode scanner polyfill
- Selective Bootstrap SCSS imports (excluded: offcanvas, carousel, popover, tooltip)
- Skeleton placeholder height alignment for Live Components
