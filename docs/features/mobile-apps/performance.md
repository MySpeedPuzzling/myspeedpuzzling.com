# Memory, CPU and network of the web code in the apps (2026-12-12)

Asked after Jan's iPhone got hot in the app and Sentry showed `IOS-3` "Web content process terminated" and `ANDROID-3`
"WebView render process gone". The apps keep **one document per tab for the whole session** (5 tabs, Puzzles,
Community and Profile preloaded hidden - native-chrome.md "Tab preload"): Turbo replaces `<body>` on every visit, the
document, `window` and every module live on. Whatever still holds an element of a page that went holds that whole page.

## What the crash reports are

- **IOS-3**: 2 real events (builds 1306 and 1323, iPhone19,2 with 12 GB, iOS 27.2.1; the other 5 are development
  builds). In both, every WebView was reported terminated at the moment the app came back to the foreground, after
  41 min and 5.5 h in the background; thermal state nominal, app memory 42 MB. iOS reclaimed the WebContent processes of
  a suspended app. Not a foreground crash, and not attributable to the leak below - though a bigger process is a likelier
  target when the system needs memory.
- **ANDROID-3**: 2 real events (SM-A266B, 5.7 GB, `did_crash=false`): the renderer was killed 9 s and 2 s after the app
  went to the background (a share sheet, a relaunch). OS background kills.
- **The heat**: no single smoking gun in the crash data. What the measurements below found: every page visited stayed in
  memory for the session (every later garbage collection walks all of it), the live stream reconnected on every visit,
  and a broken network path made it reconnect every 3 s.

## How it was measured

Chromium for Testing driven over CDP (Playwright), the iOS app's user agent with its bridge components, a production
build (`encore production`) of the branch served by `php -S` on the dev database, 120 Turbo visits in **one** document
over 18 pages (welcome, puzzle list and details, profiles, Community, events, recent activity, statistics, ladder,
records, the menu, FAQ, guides), a forced GC before every sample. Measurement traps found on the way: the Symfony debug
toolbar (its AJAX rows grow per visit - blocked), Stimulus' debug logging in a dev build (the DevTools console keeps
every logged object - console stubbed, production build), Playwright's request interception (turns the HTTP cache off).
Retainers found with heap snapshots (shortest paths from the GC roots to old `<body>` elements) and a listener diff of
`window` + `document` after 36 visits.

## Results (120 visits, one document, iOS user agent)

| | before | after |
|---|---|---|
| JS heap | 53.5 MB | 7.8 MB |
| DOM nodes | 948,405 | 38,699 |
| JS event listeners | 5,834 | 329 |
| Documents | 317 | 87 (bounded - Turbo's parsed answers waiting for GC) |
| `window` + `document` listeners after 36 visits | 284 (from 121) | 136 (from 123) |
| Live stream (signed in) | a new EventSource per visit | one for the session |

Growth per visit before: about 7,900 nodes and 0.4 MB of heap. After: flat (the ten copies Turbo keeps for Back are
the plateau). Main-thread task time per visit was not comparable between the runs (it includes the forced GCs and the
machine was not idle) - no CPU number is claimed; a smaller live heap makes every garbage collection cheaper.

## What held the pages and the fixes

1. **The dynamic modal** (`dynamic_modal_controller.js`, on every page): `Modal.getOrCreateInstance()` in `connect()`,
   never disposed. Bootstrap 5.2 keeps instances in a module-wide map keyed by the element, plus a `resize` handler on
   `window`. This one alone kept every page. Now disposed in `disconnect()` (`disposeBootstrapInstance()`, which waits
   out a running transition - a disposed instance's transition callback throws).
2. **Bootstrap instances made by its data API** (a dropdown or collapse opened by a tap, `new Tab()`): swept from the old
   `<body>` 600 ms after every Turbo render that replaced it (`assets/left_page_release.js`, Modal, Dropdown, Collapse,
   Tab, Toast; a morph keeps the body and is left alone).
3. **Chromium's hold on responsive pictures**: an `<img>` whose `srcset`/`sizes` (or `<picture>` source) depends on the
   viewport is registered with the document's media query matcher and let go only when it stops depending on it - never
   when it leaves the document. The copies Turbo makes for Back (`snapshot.clone()`) are such pictures too, so every copy
   ever made stayed after it was dropped. Now the attributes are taken off the old `<body>` (after the same 600 ms - Turbo
   clones the page for Back a task after the render) and off every copy that goes (`native_page_cache.js`: dropped,
   pushed out of Turbo's ten, replaced by a newer copy, never kept). Measured: nodes went from +2,500 per visit to flat.
   WebKit (iOS) has no such registry; the change is harmless there.
4. **`toast_controller.js`**: `removeEventListener('toast:show', this.showToast.bind(this))` removed nothing (a fresh
   function), so every page's controller stayed on the document and showed each toast once more into a container no
   longer on screen. One bound function now.
5. **`tabs_controller.js`** (the profile's tabs): a `hashchange` listener on `window` and a start timer never removed;
   now removed in `disconnect()`, `Tab.getOrCreateInstance()` instead of a new instance per show.
6. **`datepicker_controller.js`** (on `<body>`): flatpickr's `resize` (window), `focus` and `touchstart` (document)
   listeners stay until `destroy()`, never called. Now every picker built is in one module-wide list and a picker whose
   field left the document is destroyed when any datepicker controller disconnects (a modal's own datepicker controller
   rebuilds the page's fields, so the page's pickers can belong to it). A connect that finished loading flatpickr after
   its page went builds nothing.
7. **lightGallery 2.7.2's fullscreen plugin** (`gallery_controller.js`): it listens on the document under a multi-line
   list of event names; `on()` splits by single spaces (the newline and indentation become "event names") and its
   `off()` matches none of them. The listeners - and blank "event names" in lightGallery's static registry - stayed
   after every `destroy()`. Now collected before `destroy()` and taken off once it finished
   (`lightGalleryLeftovers()`).

Bounded, left alone: Hotwire Native bridge 1.2.2 keeps the callback of a message sent before the shell's adapter was set
(id null) - one page per document; Turbo's ten copies for Back (by design, page cache stages A/B).

## Mercure (the live stream)

Production, 2026-12-12 05:09-16:32 (Traefik log, read-only): Mercure connections by client - web 15,554, Android app
1,835, iOS app 33; HTTP/3 15,158, HTTP/2 1,740, HTTP/1.1 524. The apps' 2,520 connections of the day (29 Android
players, 1 iOS player):

- **A new connection per visit**: the controller sits in `<body>`; about half of the apps' connections lived under 30 s
  and several tabs reconnected in the same millisecond (foreground, start-over). Each is a request (and on HTTP/1.1 / 2
  without a warm connection a TLS handshake) and a radio wake-up.
- **A reconnect storm**: one Android player behind a path that cuts the stream right after it opens (HTTP/1.1, 8 IPs,
  every connection held 180 s by the server with 10 bytes sent) opened **855 connections in 58 minutes** - the browser's
  EventSource reconnects 3 s after each failure, for as long as the page is open, in every tab.
- **One stream per tab**: 4-5 concurrent connections per player is the norm (one per WebView); a heartbeat comes every
  ~40 s on each (2 bytes - `DownstreamContentSize` against `Duration`), unsynchronised.
- Messages themselves are rare (unread counts, chat, import progress) and replacing a badge in a hidden tab is a few
  microseconds of work - not a cost worth optimising.

Changed (`mercure_hub_controller.js`): the EventSource lives in the module; the next page's controller takes it over
when it asks for the same URL (same topics), another URL (a page with topics of its own, another account) opens a new
one, a page without the element (signed out) closes it after 1 s. After 3 quick failures in a row (a stream that lived
under 15 s) it stops the browser's 3 s retries and waits 15 s, doubling up to 5 min; shown again, it tries at once. A
closed stream (iOS after the background) is reopened when the page is shown. Bell, chat and badges stay live: the
stream is open whenever the page is.

Not changed - **pausing the stream in hidden tabs**: it would save the 4 hidden tabs' heartbeats, but a chat page in a
hidden tab would come back stale (the conversation page is not refreshed when shown again, only class B pages and the
badges are). It is safe only with a replay of what was missed (`lastEventID` on reopen - needs the production hub's
transport to keep history; not checked) or a refresh of every page with a live part when shown. Proposal for a later
change.

## Not measured

- A real iPhone / Android device (thermal, GPU, radio) - only headless Chromium on a Mac; WebKit's memory behaviour was
  inferred from the code paths, not measured.
- Signed-in pages in the soak (home feed, chat, unread counts) - the dev database has no password set on purpose; the
  Mercure findings come from the production log and the harness.
- Idle cost: see below.
