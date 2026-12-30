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

## Results (120 visits, one document)

| | before | JS fixes only (1, 2, 4-7 below) | all fixes, iOS UA | all fixes, Android UA |
|---|---|---|---|---|
| JS heap | 53.5 MB | 7.3-7.8 MB | 7.8 MB | 8.5 MB |
| DOM nodes | 948,405 | 296,674-304,810 | 38,699 | 49,595 |
| JS event listeners | 5,834 | 1,413-1,432 | 329 | 421 |
| Documents | 317 | 185-188 | 87 | 90 |

- "JS fixes only" = three runs before fix 3 existed or worked (ranges). The JS fixes apply to both engines. The step from 305,000 to 39,000 nodes is fix 3 (responsive pictures), a Chromium
  retainer: it is the Android WebView's number; WebKit (iOS) has no such registry, so on iOS expect the "JS fixes" column.
- Growth per visit before: about 7,900 nodes and 0.4 MB of heap. After: flat - the ten copies Turbo keeps for Back and
  Turbo's parsed answers waiting for GC are the plateau.
- `window` + `document` listeners after 36 visits: 121 → 284 before, 123 → 136 after (the 13 are one-time listeners of
  lazily loaded modules).
- Live stream (signed in): a new EventSource per visit before, one for the session after (20 visits in real Chromium
  against a local hub: 1 connection; a page with its own topic opens one and closes the other; signed out = closed
  after 1 s; a Turbo Stream and a JSON message still arrive after the visits).
- Main-thread task time per visit was not comparable between the runs (it includes the forced GCs and the machine was
  not idle) - no CPU number is claimed for the leaks; a smaller live heap makes every garbage collection cheaper.

## What held the pages and the fixes

1. **The dynamic modal** (`dynamic_modal_controller.js`, on every page): `Modal.getOrCreateInstance()` in `connect()`,
   never disposed. Bootstrap 5.2 keeps instances in a module-wide map keyed by the element, plus a `resize` handler on
   `window`. This one alone kept every page. Now disposed in `disconnect()` (`disposeBootstrapInstance()`, which waits
   out a running transition - a disposed instance's transition callback throws).
2. **Bootstrap instances made by its data API** (a dropdown or collapse opened by a tap, `new Tab()`): swept from the old
   `<body>` 600 ms after every Turbo render that replaced it (`assets/left_page_release.js`, Dropdown, Collapse, Tab,
   Toast; a morph keeps the body and is left alone). Modals right before the page is replaced instead (`assets/page_replaced.js`;
   not at `turbo:before-render` itself, which Turbo also fires after a redirect, when the page stays): `Modal.dispose()` takes
   every Modal `resize` handler off `window` (`EventHandler.off(window, '.bs.modal')`), the live page's too - disposed
   before the next page's controllers make theirs, the live one keeps it (harness: `liveModalKeepsItsResize`).
3. **Chromium's hold on responsive pictures**: an `<img>` whose `srcset`/`sizes` (or `<picture>` source) depends on the
   viewport is registered with the document's media query matcher. One that was in the document is let go of when its
   page goes; one in a copy that was never shown - the copies Turbo makes for Back (`snapshot.clone()`) - is not, so
   every copy ever made stayed after it was dropped. Now every copy that goes (`native_page_cache.js`: dropped, pushed
   out of Turbo's ten, replaced by a newer copy, never kept) gets `releaseResponsivePictures()`. Measured in real
   Chromium at device scale 3 (30 copies made and dropped, nodes after GC; `srcset-*.mjs` in the session's scratchpad):

   | on a dropped copy | nodes | image requests caused |
   |---|---|---|
   | nothing | 30,124 (every copy kept) | 0 |
   | srcset / sizes / media taken off | 11,048 (let go) | 38 (each picture's 1x `src`) |
   | ... and `src` removed | 30,314 (kept again) | 0 |
   | ... and `src` = an empty data: GIF (as built) | 11,081 (let go) | 0 |

   The old `<body>` itself (connected, then replaced) is let go of without any change (30 pages: 1,008 nodes), so the
   first version's strip of it was dropped - it only made Chromium fetch the 1x files of a page already gone. In the
   soak: nodes went from +2,500 per visit to flat. WebKit (iOS) has no such registry; the change is harmless there.
4. **`toast_controller.js`**: `removeEventListener('toast:show', this.showToast.bind(this))` removed nothing (a fresh
   function), so every page's controller stayed on the document and showed each toast once more into a container no
   longer on screen. One bound function now.
5. **`tabs_controller.js`** (the profile's tabs): a `hashchange` listener on `window` and a start timer never removed;
   now removed in `disconnect()`, `Tab.getOrCreateInstance()` instead of a new instance per show. (The controller is gone
   since: the profile's switch uses Bootstrap's own `data-bs-toggle`.)
6. **`datepicker_controller.js`** (on `<body>`): flatpickr's `resize` (window), `focus` and `touchstart` (document)
   listeners stay until `destroy()`, which was never called. Fixed by #809 (landed on main while this was measured):
   each controller builds only the fields inside its element and destroys them in `disconnect()`. The harness pins it
   (no flatpickr listener left after the page went; a modal's own datepicker going leaves the page's picker).
7. **lightGallery 2.7.2's fullscreen plugin** (`gallery_controller.js`): it listens on the document under a multi-line
   list of event names; `on()` splits by single spaces (the newline and indentation become "event names") and its
   `off()` matches none of them. The listeners - and blank "event names" in lightGallery's static registry - stayed
   after every `destroy()`. Now collected before `destroy()` and taken off once it finished
   (`lightGalleryLeftovers()`).

Bounded, left alone: Hotwire Native bridge 1.2.2 keeps the callback of a message sent before the shell's adapter was set
(id null) - one page per document; Turbo's ten copies for Back (by design, page cache stages A/B).

## Animations that repaint every frame

Idle cost of a page left alone for 15 s (headless Chromium, no GPU, main-thread task time per second; ~8 ms/s is the
measuring loop itself): most pages 8-10 ms/s; the guest Home 17 (the cover wall, transform - run by the compositor on a
device); Community 15.5 (the Cup's live mark, transform + opacity, even off screen); Recent activity 37.5 (the
auto-update ring, transform, plus the one-second ticker); **Events 65** - `live-dot-pulse` animated `box-shadow`, which no
engine can hand to the compositor: style, layout-free repaint of every "Live" dot 60 times a second (120 on a ProMotion
iPhone) for as long as the page is visible. Changed: `.live-dot` and `.guide-live-dot` pulse through a ring behind the dot
(`::after`, transform + opacity, same size and colours), the infinite-karma chip's glow fades a still shadow in and out
(opacity, on `::before`: the chip's `::after` is the 44 px tap area in the player header) - Events went to 35.5 ms/s in the same headless run (no GPU: the compositor's work stays on the main thread
there; on a device it leaves it). `InfiniteAnimationsCompositedTest` keeps every endless animation on transform and
opacity. Left as they are: the two loading shimmers (`background-position`, only until their content arrives) and the
Christmas voucher modal's snow, which animates `top` (layout every frame) while the modal is open - worth moving to
`transform: translateY()` if the modal comes back next year.

## Mercure (the live stream)

Production, 2026-12-12 05:09-16:32 (Traefik log, read-only): Mercure connections by client - web 15,554, Android app
1,835, iOS app 33; HTTP/3 15,158, HTTP/2 1,740, HTTP/1.1 524. The apps' 2,520 connections of the day (29 Android
players, 1 iOS player):

- **A new connection per visit**: the controller sits in `<body>`; about half of the apps' connections lived under 30 s
  and several tabs reconnected in the same millisecond (foreground, start-over). Each is a request (and on HTTP/1.1 / 2
  without a warm connection a TLS handshake) and a radio wake-up.
- **A reconnect storm**: one Android player (HTTP/1.1, 8 IPs, every connection held 180 s by the server with 10 bytes
  sent) opened **855 connections in 58 minutes**, a new one every 3-5 s. That is consistent with a path (a proxy or VPN)
  that cuts the stream right after it opens - the browser's EventSource reconnects 3 s after each failure, for as long
  as the page is open, in every tab - and with a proxy holding the server side open after the client went; the server
  log cannot tell which.
- **One stream per tab**: 4-5 concurrent connections per player is the norm (one per WebView); a heartbeat comes every
  ~40 s on each (2 bytes - `DownstreamContentSize` against `Duration`), unsynchronised.
- Messages themselves are rare (unread counts, chat, import progress) and replacing a badge in a hidden tab is a few
  microseconds of work - not a cost worth optimising.

Changed (`mercure_hub_controller.js`): the EventSource lives in the module; the next page's controller takes it over
when it asks for the same URL (same topics), another URL (a page with topics of its own, another account) opens a new
one, a page without the element (signed out) closes it once that page has loaded (`turbo:load`; 1 s at the latest) -
no message for the player before reaches it. After 3 quick failures in a row (a stream that lived under 15 s) it stops
the browser's 3 s retries and waits 15 s, doubling up to 5 min. It tries at once, the count starting over, when the
network is back (`online`) and when the page is shown again (`visibilitychange`, the Android shell's `msp:shown-again` -
its WebViews always report visible); a visit tries at once too but keeps the count, so a path that still cuts the
stream costs one connection a visit. A closed stream (iOS after the background) is reopened the same way. Bell, chat
and badges stay live: the stream is open whenever the page is.

Not changed - **pausing the stream in hidden tabs**: it would save the 4 hidden tabs' heartbeats, but a chat page in a
hidden tab would come back stale (the conversation page is not refreshed when shown again, only class B pages and the
badges are). It is safe only with a replay of what was missed (`lastEventID` on reopen - needs the production hub's
transport to keep history; not checked) or a refresh of every page with a live part when shown. Proposal for a later
change.

## Other requests of the apps (the same log, read-only)

12,966 app requests on 2026-12-12 until 16:32 (337 clients, by IP + user agent): median 5 requests per active minute,
p90 26, max 110. **743 of 10,984 GETs repeated the same URL (query included) from the same client within 1.5 s**:
`result_social_counts` 276 of 564, `result_comments_counts` 185 of 473, `hub_feed_new_count` 111 of 533 (the native search
screen's typing aside). A page shown again hears `visibilitychange`, the shell's `msp:shown-again` and, on a class B
page, the morph's `msp:page-refreshed` within a second, and each of them asked - the pattern is consistent with that (read
from the log and the listeners, not traced on a device; the harnesses reproduce 3 asks for the feed and 2 for the
counts). Changed: `assets/refresh_coalesce.js` -
one ask per 3 s and page shown - its `<body>` element - for the applause and comment counts' hooks: the shell's signal
and the morph of `<main>` after it keep the body, another page asks (Back to Home inside the window too: the same
address, but its copy is a body of its own - Home's feed is a held block only these asks refresh); a failed ask
(offline, 5xx) closes the window at once. The feed's "↑ N new" poll waits 3 s after the last one, per controller (a Back
copy connects a new one), a failed poll not counted (`ShownAgainRefreshScriptTest`, `HomeFeedNewItemsScriptTest`). Tab-root GETs repeated within 1.5 s were rare (`/en/hub` 18 of 248, `/en/puzzle` 17 of
233, `/en/puzzlers` 19 of 216) - not worth a change.

## iOS: the tab in front after a long break (measured 2026-12-16, nothing built)

When iOS ends the web processes of the app in the background, every tab that was opened before loads again at once when the
player comes back (Hotwire's `Navigator.appWillEnterForeground`), and the page in front has to share the phone with them.

Time from `sceneWillEnterForeground` to the render of Home, all web processes ended while the app was in the background
(`ios/ci/end_web_processes.sh`), 8 runs each:

| | Four tabs load again | Only Home does | Difference of the medians |
|---|---|---|---|
| iOS 26.1 | 2.18 s (1.82-2.48) | 1.61 s (1.14-1.79) | 0.58 s |
| iOS 27.2 | 6.16 s (5.01-7.64) | 5.06 s (4.42-6.24) | 1.09 s |

"Only Home" = the other tabs loaded in the background and were never opened: Hotwire does not load those again.

**Limits:** this is the most a perfect solution could gain. Debug build, simulators on a Mac, a local site (it answers about
as fast as production, but without a mobile connection); the four-tab runs always came first; 27.2 is slow on this simulator
in everything. A real iPhone can gain more (fewer cores) or less (more waiting for the network).

**Idea, only read from the code, not tried:** Hotwire finds a dead page by running a small script in it
(`queryWebContentProcessState`) and makes a new web view when that fails. `MspWebView` could hold that answer for an ended tab
that is not in front until the page in front has rendered, or about 3 s at most, then let it fail, one tab after another.
Hotwire's own recovery stays in charge, and a tab opened meanwhile loads at once, as today (`EndedPage`). The web process's
end itself must then not reach Hotwire for such a tab, or it loads again without asking; sheets need a look of their own.

**When:** not in 1.1.1. It touches the fix for blank tabs (1.1.0), which matters more than half a second after a long break.
After 1.1.0 is out and the same is measured on a real iPhone.

## Not measured

- A real iPhone / Android device (thermal, GPU, radio) - only headless Chromium on a Mac; WebKit's memory behaviour was
  inferred from the code paths, not measured.
- Signed-in pages in the soak (home feed, chat, unread counts) - the dev database has no password set on purpose; the
  Mercure findings come from the production log and the harness.
- Idle cost in a hidden tab: headless Chromium has no real hidden WebView. By the code: the feed's poll, the counters'
  polls and the live feed's refresh all stop while `document.visibilityState` is not `visible`; WebKit and Chromium stop
  rAF and CSS animations of a hidden page; what stays is the live stream's heartbeat (above).
- The duplicate tab-root visits the iOS breadcrumbs hinted at (a second "visit started" under a second after a tab root
  rendered) - the access log shows few such GETs (above); not traced in the shell.
