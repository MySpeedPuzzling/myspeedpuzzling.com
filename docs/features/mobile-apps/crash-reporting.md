# Crash, hang and freeze reporting in the apps (#708)

**Decided 2026-12-09 (Jan)**: "we must know about crashes and debug info to fix it without users letting us know".
This reverses V1-PLAN decision #8 ("no Sentry SDK in the shells for v1"). Why: a tester reported that the Android app
"sometimes freezes", and the first real crash (#707) was found only by opening Play Console by hand. Play vitals only
sees users who share diagnostics with Google, it lags about a day, and it gives a bare stack trace. Xcode Organizer is
similar. A blank or stuck screen is not a crash at all, so no console reports it.

## Where it goes

| | Sentry project | DSN |
|---|---|---|
| Android | `speedpuzzling/android` (created 2026-12-09) | `https://9401c4f153ed034a0484350b24fcd6c5@o4506172941991936.ingest.us.sentry.io/4512572737912832` |
| iOS | `speedpuzzling/ios` (created 2026-12-09) | `https://6d5ccab6e6602b1dabe7db3035f8bee0@o4506172941991936.ingest.us.sentry.io/4512572738109440` |

These are separate from the `web` project, so a crash wave in an app never eats the web's 1,000 events/hour, and each
platform gets its own issues, alerts and symbolication. A DSN of a mobile app is public by nature: it is inside every
binary. It only lets someone send events, it cannot read anything. So it lives in the build configuration (release
builds only), not in a secret.

## What every app event carries

- **release** = the SDK's default `<bundle id>@<version>+<build>` (e.g. `com.myspeedpuzzling.app@1.0.0+1327`), so it
  matches the build number shown at the bottom of the menu.
- **environment**: `production` (a release build against myspeedpuzzling.com) or `sandbox` (a build whose base URL is
  sandbox.myspeedpuzzling.com). Debug builds send nothing (no DSN) unless a developer passes one for a test.
- **tags**: `app.platform` (`android` / `ios`) and `app.build` (the build number), the same names the server's
  `NativeAppSentryTagger` puts on web events from the apps. A crash and the server errors around it then line up.
- **No personal data**: `sendDefaultPii` off, never the player's account, e-mail, name or IP on an event. The SDK's
  **random installation id** stays (the id it creates at first start, not the account and not an advertising id): it is
  what lets Sentry count "users affected" and crash-free users, so an alert can say a crash hits many people. Both stores
  already declare a device/installation id, and it is never joined with the account. No IP: the project setting
  "Prevent storing of IP addresses" is on in both projects. No screenshots, no view hierarchy, no session replay (the
  pages show other players' data), no tracing or profiling (not needed to fix crashes; may come later).
- **Rate limit**: 300 events per hour per DSN key (set 2026-12-09), so a crash loop or someone sending junk with the
  public key never eats the organisation's quota.
- **One sanitizer** for everything that leaves the app (`beforeBreadcrumb` + `beforeSend`): any URL or path in a
  breadcrumb, a message, an exception value or a tag is reduced to its **path template** (allowlist: only a path of
  known shape survives - no host, no query, no fragment; UUIDs, numbers, tokens and codes become `:id`). The SDKs' own
  **network (HTTP) breadcrumbs are off** (they would carry full URLs, e.g. `/native/browser/t/{ticket}`,
  `/native-auth?token=`). Unit-tested on both platforms with the dangerous inputs (tickets, sign-in tokens, push
  tokens, `?return=`, e-mail addresses).
- **Breadcrumbs** (the trail that makes a crash debuggable), from the shell itself:
  - visits: proposed, started, rendered, completed, failed (with the error kind and HTTP status), dropped by
    `RouteWhenReady` (Android). Every location is reduced to its **path template**: no host, no query, no fragment,
    UUIDs and numbers replaced with `:id` (e.g. `/en/puzzle/:id`). Never a full URL.
  - tab selected, tab started over, sheet / modal opened and closed, app to background / foreground, memory warnings
    (the SDKs add lifecycle and memory breadcrumbs themselves).
  - bridge messages: component and event name only, never their data.
  - the WebView's render process gone (Android) / web content process terminated (iOS).

## What is reported

| Kind | Android | iOS |
|---|---|---|
| Crashes | Java/Kotlin uncaught exceptions + NDK native crashes | signals, Mach exceptions, uncaught NSExceptions |
| Not responding | ANR (main thread blocked 5 s) | watchdog terminations (app hangs until 1.3.0, see "Noise" below) |
| Out of memory | (the system's low-memory kill is not a crash; breadcrumbs only) | out-of-memory terminations |
| **Stuck screen** | our watchdog (below) | our watchdog (below) |
| **Page does not scroll** | our detector (below) | - (the cause found was page-level, fixed for both) |
| WebView died | render process gone → event + the existing recovery | web content process terminated → event + the existing recovery |

### Stuck screen watchdog (our own, both apps)

A web screen that is **in front** and has **no rendered page** after **30 s** (iOS from 1.2.1, Android from
1.3.1; 15 s before - most of those reports were slow connections whose page came a few seconds later) (counted only while the app is in the
foreground; a hidden app pauses it) sends one Sentry event `Screen stuck without a page` (level warning) with:
the screen's path template, how it got there (visit proposed / started / never started), seconds waited, whether the
WebView is attached to this screen, the session's ready state, and the breadcrumbs. Fingerprint
`["screen-stuck", <how far the visit got>]` (by path until 1.3.0; `…/welcome` keeps its path, see "Noise"), at most one event per screen instance. A rendered page, an error screen (which
already has its own visit-error beacon) or leaving the screen clears it - on iOS until the screen loads again (Back, a
reload; since 2026-12-13). iOS also sends `Screen lost its page` (fingerprint `["screen-lost-page"]`, by path until 1.3.0; tag `screen.hold`)
when a screen in front had no web view and was loaded again - native-chrome.md "Back after a deploy". This catches the blank tab that caused the
2026-12-09 reports (a screen that never got a visit at all) and any future visit that hangs.

**Reading "how far the visit got" on Android.** `request ended, not rendered` (called "request finished" until 1.5.0) does not
mean that the page arrived. Hotwire passes on Turbo's `visitRequestFinished`, which Turbo says as soon as the answer's headers
are in, and also when the request failed or was given up (`finally` in `FetchRequest.perform`). The usual story: nothing
answered for 12 s, `native_visit_limit.js` gave the visit up with -1, and Hotwire was asking for the page once more (up to
30 s, native-chrome.md "No endless loading") when the watchdog fired. The breadcrumbs say which: a page that was put in place
sends its bridge lines (`push: status`, `button: connect`) at once, a missing page sends none. The server's access log settles
it. The new name starts an issue of its own in Sentry. iOS knows only proposed and started.

### Page stays empty (our own, 2026-12-16)

A player saw a blank page on Android after using other apps; it did not come back by itself and nothing told us why (the
stuck screen watchdog ends once a page has rendered). `EmptyPage.kt` looks at what is really on the screen 2, 4 and 7 s after
a page is shown: rendered, its tab selected, or the app back in front. The page's area is copied into 96 x 192 pixels on
the phone, never stored or sent (PixelCopy reads single points: at 24 x 48 one thin line of text could be missed). One light colour from edge to edge at all three looks, with no error screen, loading view or
sheet over it, sends one warning `Page stays empty`, at most one an hour of each kind. Tag `empty.kind` (also the fingerprint):

| Kind | Means |
|---|---|
| `nothing inside` | the document has no text, picture or field: the page is loaded again by itself, once, and again only after it was seen with something on it |
| `not painted` | the page has text or elements but nothing is drawn; only reported, it may hold what the player typed |
| `no answer` | the page did not answer within 3 s |
| `web view elsewhere` | this screen does not hold the tab's web view: another one, a sheet, or none does (`WebViewHandOver`, tag `screen.webview`) |

Context `empty_page`: path template, length of the text (never the text), number of pictures and fields, height, scroll position, ready state, visibility, the web view's size,
the last loading stage. Walked on the emulator with a page emptied and one made invisible by script; ordinary tabs raise
nothing.

**iOS (1.1.1, `EmptyPage.swift`):** the page itself is asked instead of the screen being looked at, about 2, 4 and 7 s
after it is shown (later while its pictures still load or a sheet is over it; a page that gives no answer is reported after about 16 s), because a page whose process iOS ended is known without asking (native-chrome.md "A page iOS ended").
So it knows `nothing inside` (loaded again, the same rule) and `no answer` (3 s, only reported); a page that is there but not
painted, or one with its layout and nothing in the middle, is not noticed on iOS. Walks: `NoEndlessLoadingTests.testAnEmptyPageComesBack` and
`testAPageThatStaysEmptyIsLoadedAgainOnce`, through the proxy's `/__probe/empty`.

### Page does not scroll (Android, our own)

Two Samsung testers (builds 1304-1370, 2026-12-09/10) found a page that no longer moved under the finger while its
buttons still worked ("after a lot of notifications I can't scroll up or down"; "froze when I tried to scroll down,
though it let me go back"). Sentry had nothing: no crash, no error, the shell idle.

**Cause (reproduced on the emulator against production, debug build 1370 code):** the picture viewer of a page's
`.gallery` (lightGallery, the body-level `gallery` controller - the puzzle's picture on its page, a listing's photos,
moderator pages) puts `lg-on` on `<html>` (`.lg-on { overflow: hidden }`) and only its own close takes it off. Turbo
replaces `<body>` on a visit, never `<html>`, and the apps keep one document per tab. A page left with the viewer open
(the top bar ←, a tapped push, the drawer, a tab starting over) left the lock on every later page of that tab, the drawer's menu page included, until the app was closed. Probe on the
locked `/en/puzzle`: `html.lg-on`, `overflow-y: hidden`, page 2186 px in a 711 px window, no viewer shown; a drag up and
down: touchstart 2, touchmove 17, none prevented, no touchcancel, 0 scroll events. The same `gallery_controller.js`
never closed its viewers (no `disconnect`) and never answered the `overlay` component's `msp:close-viewer`: on
production Android's system Back did nothing at all while the puzzle's picture was open (pressed three times on the
emulator - the component asked, nobody closed, Back stayed held), which leaves the top bar ← as the way out. iOS (by reading, not walked): the same shared document per tab and native
ways out over an open viewer (the bar's back, swipe back, a tab tap, a push), so the same lock. The web: practically
never - the viewer covers every link and a browser Back loaded the page in full until 2026-12-24, which dropped
`<html>`'s classes (since then Turbo's Back like in the apps; the viewer closes and the page scrolls, walked). Hotwire's screenshot
left over a live page (the other suspect) did not show in any trigger tried (pause/resume, pushes idle / after HOME /
in a burst / with the drawer open, recents, tab switches and Back during loads, sheets opened and cancelled at once).

**Fix (web code, all three platforms):** `gallery_controller.js` keeps its instances and destroys them on disconnect
and `turbo:before-cache` (lightGallery's `destroy()` closes first - the lock goes at once), answers the `overlay`
component's `msp:close-viewer` (Back closes the picture), and builds nothing for a page that went while its code loaded;
`assets/viewer_lock.js` takes off a `lg-on` no shown viewer (`.lg-container.lg-show`) owns on every `turbo:render` /
`turbo:load`, whatever left it; `native_overlay_controller.js` no longer counts such a lock as an open overlay, and sends
`msp:close-viewer` cancelable: a viewer's controller answers with `preventDefault()` (`gallery_controller.js`,
`photo_viewer_controller.js`), and a viewer nobody answers for releases Back instead of keeping it dead. Pinned by
`ViewerLockScriptTest` (`tests/viewer-lock-harness.mjs`: the real Stimulus controllers, lightGallery's lock behaviour
and the bridge library stubbed - stale lock, answered / unanswered viewer, viewer over a modal; the lock scenarios fail
on the old controller).

**Signal** (`DeadScroll.kt`), so the next page lock of any kind is seen:
`MainActivity.dispatchTouchEvent` hands every touch to the `MspWebFragment` in front (it only looks). A vertical drag
up of at least 48 dp over its WebView is *dead* when the WebView's scrollY at its start equals the one at the previous
drag's start (the WebView's scrollY at the finger's lift is useless: on the locked page it read 142-576 px there and 0
again at the next touch). A drag down is never dead (the pull-to-refresh at the top) but a page that moved between two
drags resets the count; a page's first drag has nothing to compare with and is never dead, so no page gets the probe
just for being touched. Drags while Hotwire's Back screenshot or the loading view covers the WebView count for nothing
and are never reported (the shared WebView may still hold the previous document). The first dead drag installs a passive touch counter in the page (`window.__mspDeadScroll`:
touchstart / touchmove / touchmove prevented / touchcancel / touchend / scroll of an element under the finger (while a touch is down or up to 1 s after it; never the document, never a script's scroll while nobody touches) / `held` = touches that
started in a fixed layer, on a canvas or under `touch-action` without vertical panning); at 3 dead drags within
30 s the page is asked once (`FACTS_SCRIPT`). Reported only when the page has room to scroll (taller than the window by
100 px and not at its end), nothing is open over it (modal, offcanvas, dialog, viewer, search - every deliberate root lock of ours), no element scrolled since the counter started
(an inner scroller is not the page) and no drag started on something that keeps it by design (`held`: a sheet, a
chart, a drag handle). A new deliberate page lock goes into `FACTS_SCRIPT`'s list. One warning `Page does not scroll` per screen, at most
one per app run (a lock on the tab's document would send one per page), at most 3 checks per page that could not be judged (an inner scroller moved, `held`) - a check that found the page at its end, short or with something open over it does not count, and every new page of the screen starts the count afresh (round two below). Fingerprint
`["page-does-not-scroll", <html/body computed overflow>, <where the touches went>]`; tags `scroll.path` / `.tab` /
`.overflow` / `.touches` (`page saw touches`, `page prevented`, `cancelled`, `page saw no touch`) / `.screenshot`,
`screen.webview`; context `dead_scroll`: `<html>`/`<body>` classes and inline styles (`url(…)` cut, 200 characters),
their computed overflow / touch-action / position, heights and scroll, the touch counts, screenshot and progress view
shown, `WebViewHandOver.holder`, `ShellTrail.lastPageStage`, app in front. Path template only, never a URL. Sheets and
the drawer are windows of their own: not watched. Logcat `DeadScroll` logs every vertical drag's verdict, the checks
and the event (the per-drag lines in debug builds only); debug builds watch without a DSN too. Walked on the emulator
(2026-12-11, as a guest): the real lock fired on the fourth drag - the page's first, then three dead
(`hidden/auto/static / visible/auto/static, start 2, move 12, prevented 0, cancel 0, end 1, scroll 0, held 0`); a long
page scrolled down and up (first, then live only - no probe), Home's sideways strips, a
page's end dragged further ("room false") and drags on the Events country sheet (open `sheet`, `held 2`) sent nothing.
Not walked: signed-in pages (feed, messages, charts). The new page code itself never ran inside the app (the debug app
loads production's pages): it is pinned by the harness, and the release of the stale lock was checked by doing the
same through DevTools on the really locked page, which then scrolled (11 scroll events, y 0 → 80). Tests:
`DeadScrollTest`.

**Round two (2026-12-12, build 1396 - with the fix above and the signal - still stuck; Sentry still had nothing).** The
tester: links work, Back and switching tabs do not help, 1-3 pull-to-refreshes do; much worse in a burst of pushes
(followed players' times, bell notifications, live updates), when even refreshes did not help; also "at random" on
puzzles, profiles and settings pages. **Not reproduced end to end on the emulator** (debug build of this branch against
the local stack, signed in: Home's ⋯ sheet, Customize feed, the Puzzled story's own document, pushed pages and Back, tab
switches, and a 40 s burst of the bell + unread-count streams at ~9/s in all four tab documents at once - every tab's
`<body>` has its own `mercure-hub` EventSource, so each message is applied in every tab, hidden ones included - while
Home's ⋯ sheet and a result-detail modal opened and closed mid-burst, with two tab switches, a HOME/foreground cycle
and drags in between: no lock was left, and after the last modal closed the page scrolled. Those streams replace only
`<data hidden>` badge elements and the web header's `#unread-badge-container`, nothing that holds an overlay. Real FCM
pushes were not delivered on the emulator image and the Mercure hub refused the hand-signed publish, so the streams
were replayed with `Turbo.renderStreamMessage`). What the walk did prove:

- **A lock on `<body>` that nothing owns comes back with every Back and outlives tab switches.** Bootstrap's modal and
  offcanvas lock the page with inline styles on `<body>` (ScrollBarHelper: `overflow: hidden; padding-right: …`; the
  offcanvas adds no class). The page cache (`native_page_cache.js` `prepareSnapshot`) refused a copy only for
  `modal-open` / `global-search-shown` and open overlays, never for the inline style: an `overflow: hidden` put on Home's
  `<body>` with nothing open (DevTools) was still there after a push + Back (`bs: "overflow: hidden;"` on the restored
  copy) and after two tab switches (the same document - a `window` marker stayed); pull-to-refresh, a new document
  (marker gone), took it off. That matches "Back and tabs do not help, refresh does", but not all of it: one refresh
  always clears document state, so "1-3 refreshes" and "even refreshes did not help during the burst" mean something
  re-locked the new document - unexplained. Such a lock is what an offcanvas leaves whose element went another way while
  open - a stream, a morph or a re-render that replaced the part of the page holding it (its backdrop sits in the sheet's
  parent and goes along; pinned with Bootstrap's real Offcanvas in the harness). A modal replaced that way keeps its
  backdrop on `<body>`: a dimmed page nobody can tap, not this report - the net leaves a lock under a backdrop alone.
  Which part did it on her phone is not known: **the root cause is not found; the fix below closes the hole that
  made such a lock survive Back and adds a safety net, it does not name the trigger.**
- **Why DeadScroll stayed silent (walked):** the same lock fired the detector at once on a fresh screen (`fired: /en/hub in home,
  visible/auto/static / hidden/auto/static, start 2, move 31, prevented 0, cancel 0, end 1, scroll 0, held 0`), so the
  signal works for it - but a screen gave up for good after 3 checks without a report and `newPage()` never reset that.
  On the build-1396 detector, 11 drags inside Home's open ⋯ sheet gave three `checked, not reported: … open 'offcanvas'`
  and the same lock put on Home afterwards gave not a single log line over 6 dead drags; on this branch's detector the
  same walk ended in `fired` (and an inner scroller still excused the drags: `scroll 60` / `scroll 93`).
  A tab's first screen (Home, Puzzles, Me) lives the whole app run, and the checks were used up by what every player does:
  flicking at the end of a page (no room left) or inside a modal/sheet (open overlay) - after three of those the screen
  never looked again, whatever locked later. The probe's `scroll` also counted any element's scroll, a script's included
  (an anchor kept while a stream renders), which excused a locked page in a burst.

**Fix (round two):** `assets/stale_scroll_lock.js` (web code, all three platforms) - `releaseStaleBodyLock()` takes a
`<body>` lock no shown overlay owns (`.modal.show`, `.modal-backdrop`, `.offcanvas.show/.showing/.hiding`,
`.offcanvas-backdrop`, the site search's `global-search-shown` and its overlay still fading `.ss-overlay:not([hidden])`) off the way Bootstrap's reset does (`data-bs-*` copies
back, else `overflow` / `padding-right` removed, `modal-open` off). `prepareSnapshot` runs it on every copy before it is
kept - the real hole: a copy never carries a lock, so Back cannot bring it back. As a **safety net** on the live page it
runs on `turbo:render`, `turbo:load`, `turbo:frame-load`, after every stream (`turbo:before-stream-render` + a task),
`msp:page-refreshed`, `msp:shown-again` and `visibilitychange` to visible - a lock left by whatever cause goes with the
next of those (a tab switch now helps). Pinned by `StaleScrollLockScriptTest` (`tests/stale-scroll-lock-harness.mjs`:
the copy scenario fails on the old `prepareSnapshot` - it kept `overflow: hidden; padding-right: 0px;`). DeadScroll:
`newPage()` resets the checks, a check that found no room or an open overlay does not count (`countsAsCheck`), the
probe counts only scrolls under the finger (`DeadScrollTest`). Still open: the exact trigger on her phone - the next
event's `body_style` / `html_class` will name it. Settings pages opened as Android sheets are their own window: the
detector does not watch them.

## Symbols (readable stack traces)

- Android: R8 mapping uploaded by the Sentry Gradle plugin in the signed release job (`android.yml`), with
  `SENTRY_AUTH_TOKEN` (repo secret). Without the token (local builds, PRs) nothing is uploaded and the build still
  works.
- iOS: the archive's dSYMs uploaded with `sentry-cli debug-files upload` in the TestFlight job (`ios.yml`).

## Store privacy answers

See `store/privacy-answers.md` C11-C12: Apple "Diagnostics - Crash Data" and Google "App info and performance -
Crash logs" become **Yes**, not linked to the user, App functionality. The privacy policy already names Sentry
(Functional Software, Inc., USA) for error reports, so no legal text changes.

## Alerts

Sentry alert rules for both projects, e-mails to Jan (since 2026-12-27):

| Rule | E-mails when |
|---|---|
| `6483689` new, regressed or reappeared error or crash | level error or fatal: at once |
| `6580812` a warning hits 5+ installations in a day | level warning (our own watchdogs), at most once a day per issue |
| `6483690` an issue hits 5+ installations in an hour | any level |
| `6483656` / `6483658` high priority issues | Sentry's own default, one per project |

Before that every new issue sent one, warnings too, and the watchdogs grouped by page and language: one problem was up to
18 issues and as many e-mails.

### Noise: what the first weeks taught (2026-12-27)

All open issues of both projects were read one by one. Not a problem of ours, so archived in Sentry and mostly not sent any
more from 1.3.1 on; a fix in the apps reaches new versions only, 1.0.0-1.3.0 go on sending:

- **App hangs (iOS, `IOS-B`)**: 22 of 30 an idle run loop (up to 30 minutes), the rest inside the keyboard, the camera, the
  pasteboard. The SDK calls the feature deprecated for its false positives (gone in 10). Off; MetricKit would be the
  successor, not switched on: new kinds of reports, to be decided on their own.
- **WebView render process gone (Android, `ANDROID-3`)**: never a crash. Of five reports from the foreground that were read,
  four came 60-115 ms after the return to the app: ended for memory while away, heard of on the way back. Reported only
  after 3 s in front (`RenderProcessWatch.SETTLED_IN_FRONT_MS`) or for a crash.
- **The stores' test robots (Android, `ANDROID-A`, `-B`, `-F`)**: three device models, nearly always a new installation id, a
  288 x 448 screen, side-loaded. They open the libraries' own activities without data and stay on the guests' welcome page. Archived for good; the welcome
  page keeps a group of its own (`StuckScreen.fingerprint`), else every upload would look like five stuck players. The price: a real guest stuck
  there goes unseen too.
- **Not noise: "Screen lost its page" (iOS)**: the screen loads again by itself after 1.5 s. The tag `screen.hold` (from 1.3.1) says how
  Hotwire held the screen as it appeared:

  | `screen.hold` | Means |
  |---|---|
  | `replaced` | Hotwire replaced the session after iOS ended the page (`Navigator.recreateWebView`), the screens under the top one still belonged to the old one. 12 of 18 reports of 1.4.0. Repaired in 1.6.0 (native-chrome.md "Back after a deploy"): from there on only a screen that still had a web view |
  | `replaced, re-attached` | From 1.6.0: it got the live session, Hotwire was to load it, and it was lost all the same: the repair does not hold |
  | `replaced, re-attached, loaded by the app` | The same, where the session had shown no page yet and the app started the visit |
  | `live without a page` | The session has shown no page yet |
  | `live` | Another cause, still open (6 of the 18) |
- **Our own reporting ended the app once (`ANDROID-Q`)**: Hotwire's log line of a bridge message holds the whole message, and
  `RenderProcessWatch` built it only to look at it. Running out of memory there is caught now.

## As built

Filled in per platform by its PR: files, how to send a test event, what was verified.

### Android

Shipped in the PR for #708 (Android). Sentry Android SDK 8.67.0 (`sentry-android-core` + `sentry-android-ndk`, nothing
else), Sentry Android Gradle plugin 6.28.0.

**Files** (`android/app/src/main/kotlin/com/myspeedpuzzling/app/`):
- `CrashReporting.kt`: `CrashReporting.start` is the first call in `MspApplication.onCreate`. It runs only when
  `BuildConfig.SENTRY_DSN` is set. It sets the environment from `BASE_URL` (`production` / `sandbox` / `development`
  for anything else), the tags `app.platform` + `app.build`, and the options: NDK on, ANR 5 s, sessions on;
  screenshots, view hierarchy, replay, tracing, profiling, logs and `sendDefaultPii` off. The SDK's own auto-init is
  off (`io.sentry.auto-init=false` in the manifest). `ReportScrubbing` holds the `beforeBreadcrumb` / `beforeSend`
  adapter: it drops HTTP breadcrumbs, scrubs message, params, exception values, thread names, transaction,
  fingerprint, tags, extras, map contexts and breadcrumbs, clears request and server name, and keeps only `user.id`
  (the installation id).
- `ReportScrubber.kt`: the one sanitizer (pure Kotlin). A path template keeps only lowercase words joined by `-` / `_`;
  every other segment becomes `:id`. Scheme, host, port, user info, query and fragment always go. Free text: e-mail
  addresses → `[email]`, `token=` / `ticket=` / `return=` / `code=` … values → `:id`, every URL and bare path → its
  template (also a host without a scheme before a path, `myspeedpuzzling.com/en/…`), a percent-encoded URL goes
  whole, UUIDs, runs of 20+ token characters with a digit (also push tokens), and numbers of 6+ digits (sign-in codes)
  → `:id`. A short whole number after a key stays (`errorCode=-6`, `Code=-1001` are error codes). Map keys are
  scrubbed like values. If anything throws, it answers `[scrubbed]`.
- `ShellTrail.kt`: the shell's breadcrumbs (`app.visit`, `app.tab`, `app.sheet`, `app.bridge`, `app.webview`):
  - visits are proposed (`RouteWhenReady.kt`, with the action and the decision), dropped (no navigation graph),
    started, cold boot started, rendered, completed, failed (kind + status; `MspWebFragments.kt`,
    `MspSearchFragment.kt`);
  - tab selected and tab started over (`MainActivity.kt`);
  - sheet opened / closed;
  - bridge messages by `component: event` (the first line of every component's `onReceive`).

  `RenderProcessWatch` sits in front of Hotwire's logger, because Hotwire 1.4.1 reports a dead renderer only in its log
  line `onRenderProcessGone`. It sends an error event "WebView render process gone" (tag `webview.did_crash`), at most
  one per 10 s, because every tab's WebView hears the same death, and **only for a crash or once the app has been in front for 3 s**
  (`isWorthAnEvent`, `MainActivity.onStart` / `onStop`): Android ending the renderer of an app in the background for memory is
  ordinary, Hotwire reloads every tab (checked on the emulator 2026-12-11, in front and in the background) and it stays a
  breadcrumb - Sentry carries what players feel (Jan 2026-12-11, ANDROID-3). Hotwire's own recovery is unchanged.
  The same watcher turns a page's own loading stages into breadcrumbs `app.page` (`page started` / `page visible` /
  `page finished` / `turbo ready` / `turbo failed to load` / `page error` / `page http error`, with the tab and only
  `isReady` / `progress` / `errorCode` / `statusCode` - never the location): full page loads only (cold boots), so a
  few per tab. They tell "the network never brought the document" from "it came but the page never started"
  (ANDROID-8 said only "visit started").
- `StuckScreen.kt`: the watchdog of `MspWebFragment` only (sheets and the search screen are not watched).
  - Every second while the screen is started, it asks whether the screen is in front: resumed, the tab selected
    (`MainActivity.isFrontNavigator`), and the screen is its navigator's `currentDestination` (no sheet or pushed
    screen over it). Hidden and preloaded tabs are resumed too, so the lifecycle alone cannot tell.
  - It counts only time in front, and `onStop` pauses it. After 30 s it fires once, the warning "Screen stuck without
    a page". Fingerprint `screen-stuck` + how far the visit got; tags `screen.path` / `.tab` / `.visit` / `.webview`; context
    `stuck_screen` with the seconds waited, the session's ready state, the tab's last proposal and `page_stage` - the
    page's own last loading stage and how long ago (`ShellTrail.lastPageStage`, e.g. "page started 14 s ago"; tag
    `screen.page` without the seconds).
  - These settle it: rendered, completed, an error screen (also the one with a snapshot shown), or the screen being
    destroyed.
  - Logcat `StuckScreen` logs armed / cleared / fired, also in release builds.
- `DeadScroll.kt`: "Page does not scroll" (section above) - `Watch` (pure: dead drags, probe, checks), `parse` /
  `worthReport` / `event` (pure), `Tracker` (per `MspWebFragment`, fed by `MainActivity.dispatchTouchEvent`, a new page
  on `onVisitRendered`). Logcat `DeadScroll`.
- `WebViewHandOver.holder()` says who holds the tab's WebView (`self`, `none`, `stopped_screen`, `sheet`, …). The
  stuck event reports it.
- `android/app/build.gradle.kts` sets up the plugin:
  - It is used only for the R8 mapping: a mapping id in every release build, the upload only when `SENTRY_AUTH_TOKEN`
    is set and not blank.
  - Off: auto-installation, tracing instrumentation, source context, dependency report, telemetry, native symbols. The
    debug build type is ignored.
  - `.github/workflows/android.yml` gives the token (repo secret) to the "Signed bundle" step only.
  - Release builds carry the DSN in `BuildConfig.SENTRY_DSN`.

**Building for a test** (never a store build):

```bash
./gradlew assembleRelease -Pmsp.sentryTestHooks=true -Pmsp.versionName=0.0.0-sentry-check -Pmsp.versionCode=7 \
  -Pandroid.injected.signing.store.file=$HOME/.android/debug.keystore -Pandroid.injected.signing.store.password=android \
  -Pandroid.injected.signing.key.alias=androiddebugkey -Pandroid.injected.signing.key.password=android
adb shell am start -n com.myspeedpuzzling.app/com.myspeedpuzzling.app.MainActivity --es msp_sentry_test crash   # or anr, message
```

- `-Pmsp.sentryDsn=<dsn>` points any build, a debug build too, at a DSN. With an empty value a release build sends
  nothing.
- `-Pmsp.sentryTestHooks=true` compiles in `CrashReporting.testHook`; without it R8 drops the hook.
- A crash is sent on the next start of the app.
- A build pointed at the sandbox cannot be used: its welcome gate answers the app's start URLs with 401 without Turbo,
  so every tab shows "Not available". Release builds also refuse cleartext to a local server. So the check below ran
  against production, with a release named `0.0.0-sentry-check`.

**Verified 2026-12-09** (emulator `msp_pixel`, Android 16; R8 release build signed with the debug key; release
`com.myspeedpuzzling.app@0.0.0-sentry-check+7`, environment `production`):
- `testDebugUnitTest` + `lintDebug` + `assembleDebug`, and `bundleRelease assembleRelease` without a token: green.
  `uploadSentryProguardMappingsRelease` says "skipping upload", and the bundle still carries the R8 mapping.
- Test crash → issue `ANDROID-1`:
  - Release, environment and both tags are right.
  - The user is the installation id only, with no IP.
  - Every breadcrumb location is a path template (`/en/puzzle/:id`, `/login`, `/native/tab/home`): no host, no query.
  - The frames are obfuscated (`e4.t`) because no mapping was uploaded for the local build. R8 `retrace` with that
    build's `mapping.txt` gives `CrashReporting$TestCrash` / `testHook$lambda$0 (CrashReporting.kt:94)`.
- The blank restored tab (#709's hand-over turned off in a local build only; Puzzles, Community, Home; three
  `wm density` changes; Home; `am kill`; back; Puzzles selected) → issue `ANDROID-2`, "Screen stuck without a page":
  `/native/tab/puzzles`, visit "never started", 15 s, webview `stopped_screen`, session ready, the trail up to "tab
  selected: puzzles". With the hand-over on, the same steps load the tab.
- The WebView renderer killed (`su 0 kill -9` on the app's sandboxed renderer) → issue `ANDROID-3`, "WebView render
  process gone", one event. The app recovered.
- A normal session stayed silent: start through `/native/tab/*`, hidden preloads (two failed with a 403 and settled
  as error screens), tab switches, a pushed puzzle page and Back, the sign-in sheet open for 18 s, Home again.
  Nothing fired.

**Not verified / known limits**:
- ANR end to end. The SDK reports an ANR at the next start only when Android ended the process for it (Android 11+,
  ApplicationExitInfo). The emulator logged "ANR in com.myspeedpuzzling.app" but showed no dialog and did not end the
  app, so nothing was reported.
- Server-side deobfuscation and whether the `SENTRY_AUTH_TOKEN` repo secret (created 2024-02) may upload to project
  `android`. Both are first seen with the first signed release run.
- Native (NDK) crash events do not pass through `beforeSend`. They carry the scope as it was (breadcrumbs and tags
  already scrubbed) and the native stack.
- Sentry infers a coarse location (country, city) from the sending IP even though the IP itself is not stored ("Prevent
  storing of IP addresses"). The event's `user.geo` showed it.
- Sentry's server-side data scrubbing shows the bridge breadcrumb of the `auth-state` component as `[Filtered]` (the
  word "auth").
- A word-shaped path segment survives the template (a public slug such as `/en/brand/ravensburger`). No route puts a
  letters-only secret into a path.

### iOS
Built 2026-12-09 (#708 PR). Sentry SDK **9.36.1** (`sentry-cocoa`, SwiftPM product `Sentry-Dynamic`; `ios/project.yml`). Dynamic since 2026-12-10: the static
`Sentry` product left a 33 KB stub of the framework in `Frameworks/` (Xcode keeps it for the SDK's privacy manifest)
with no dSYM, so App Store Connect warned "Upload Symbols Failed" on TestFlight 1302. The dynamic xcframework ships
its dSYM (`DebugSymbolsPath`): the archive carries `Sentry.framework.dSYM` (UUID = the embedded binary), App Store
Connect gets it and the TestFlight job's sentry-cli step uploads it with ours, so the SDK's own frames symbolicate too.

**Files** (`ios/MySpeedPuzzling/`):
- `CrashReporting.swift` - `start()` is the first line of `AppDelegate.didFinishLaunching`. Starts only with a DSN
  (`MSPSentryDSN` in Info.plist ← `MSP_SENTRY_DSN`: set in `Config/Release.xcconfig`, empty in `Debug.xcconfig`) and
  never while hosting unit tests. Environment from `Environment.baseURL`: `production` / `sandbox` / `development`
  (anything else, e.g. the local stack). Release = SDK default. Tags `app.platform=ios`, `app.build`.
  Options: crash handler, watchdog terminations (which is how the SDK reports OOM on iOS), auto
  sessions on; **`enableSwizzling = false`** (so no network/touch/screen breadcrumbs, no failed-request events, no
  automatic spans - page titles carry player names), plus network breadcrumbs, failed requests, network tracking,
  performance tracing, UIViewController/user-interaction/file/CoreData tracing explicitly off, `tracesSampleRate` nil,
  no screenshot, no view hierarchy, replay rates 0, `sendDefaultPii` off, `maxBreadcrumbs` 150. `beforeBreadcrumb` and
  `beforeSend` run every crumb and event through the sanitizer; `beforeSend` also drops `request` and `serverName` and
  keeps only `user.id` (the SDK's installation id) plus an empty `user.geo` - Sentry looks a city up from the
  connection IP unless the event brings a geo of its own (`CrashReporting.noLocation`). Not on the scope: a user there
  stops the SDK from adding its installation id (tried - events came without a user). Also: `BridgeTrail` (bridge component + event, a page's `connect`s
  coalesced into one crumb), `webContentProcessTerminated`, `reportStuckScreen`.
- `DiagnosticsScrubber.swift` - the sanitizer (pure). A URL or path → path template: no scheme/host/query/fragment; a
  segment survives only as a lowercase word (`a-z`, `-`, `_`, `.`, ≤ 40 chars, a single word ≤ 20, not a hex run),
  anything else is `:id` (so the custom scheme's `com.myspeedpuzzling.app:/native-auth?token=…` → `/native-auth`,
  `/native/browser/t/<ticket>` → `/native/browser/t/:id`, `/g/LXTXPK` → `/g/:id`, Japanese paths → `:id`). In free text
  also e-mails → `[email]`, UUIDs, long tokens (APNs) and numbers of 6+ digits (sign-in codes) → `:id`,
  `token=`/`ticket=`/`code=`/`pwd=`/`sig=`… values → `:id` (a short whole number stays: `Code=-1001` is an error
  code), a host without a scheme before a path goes, a percent-encoded URL goes whole, dictionary keys are scrubbed
  like values - the same rules as Android's `ReportScrubber`. Idempotent. Network breadcrumb categories are dropped.
- `StuckScreen.swift` - the watchdog: `StuckScreenClock` (pure) + `StuckScreenWatch` (1 s timer, owned by each
  `MspWebViewController`). Counts while the screen is in the window, top of its stack, nothing presented over that stack,
  app active; at most 2 s per tick (a suspended app adds nothing). Ended by `visitableDidRender` or the error screen,
  started again by the screen's next load, over for good after its one report. The event: message `Screen stuck without a page`, warning, fingerprint `["screen-stuck", <visit>]`, tags
  `screen.path` / `screen.visit` / `screen.web_view_attached`, context `stuck_screen` (path, `visit` = `proposed` -
  never started - or `started`, seconds waited, web view attached, the web view's own path, `document.readyState` if the
  page answers within 1 s, `in_sheet`). A sheet's own screen counts (it is in front); the screen under it does not.
  Hotwire's session ready state is private in 1.3.1 - `document.readyState` stands for it.
- `WebProcessWatch.swift` + `MspWebView.navigationDelegate` (TabBar.swift) - a proxy in front of Hotwire's navigation
  delegate (Session / ColdBootVisit) reports `webViewWebContentProcessDidTerminate` (a breadcrumb per web view with `in_front`; one
  warning event `Web content process terminated` per burst within 1 s - iOS ends several tabs' processes at once -
  only when the page the player was looking at was among them, with `count`, `paths`, fingerprint
  `["webview-process-terminated"]`, tag `screen.path`) and passes it on, so
  Hotwire's own reload still runs. Only where Hotwire's delegate handles the termination (Session): during a cold boot
  (ColdBootVisit has no handler) WebKit reloads by itself and nothing is reported. Builds up to 1344 sent every
  termination (tag `app.in_foreground` = the app, not the page): see "Release day" below. Reading
  `navigationDelegate` back returns Hotwire's delegate (ColdBootVisit compares it).
  **A delegate that is gone** (`IOS-N`, 2026-12-17, 1.0.0; every build before 1.2.1 has it): back in the app after 12 hours,
  Hotwire 1.3.1 heard that Home's page had ended and reloaded it, then its own check of the same web view answered "ended"
  too and replaced the session (`Navigator.recreateWebView`). The first load still ran, its delegate was freed with the old
  session, and WebKit - which remembers the methods a delegate had when it was set - called the proxy with nobody behind
  it: `unrecognized selector`. `GoneDelegate` now takes those calls and stops the old load; the new session shows the page.
  `EndedPageTests` runs it through WebKit and fails when a Hotwire update handles one more call.
- Breadcrumbs from the shell (category: message, path template in `data.path`): `visit` proposed
  (`SceneController.handle`, with context/presentation), started (`showVisitableActivityIndicator` - Hotwire skips it for
  a cached snapshot or a page refresh), rendered (`visitableDidRender`), completed (`requestDidFinish` = the visit's
  request finished), failed (`visitableDidFailRequest`, `error` kind + `status`); `tab` selected / started over;
  `sheet` opened / closed (a sheet's root screen); `bridge` (FrameGuard's `OwnPageOnlyHandler`, the one place every
  bridge message passes); `webview`; `watchdog`. The SDK adds app lifecycle, connectivity and memory warnings.
- `PrivacyInfo.xcprivacy` - Crash Data, Performance Data (app hangs, until 1.3.0) and Other Diagnostic Data (not linked, not
  tracking, app functionality - the same three as the SDK's manifest; App Store Connect already says Yes to all three)
  + the SDK's required-reason APIs
  (system boot time 35F9.1, file timestamp C617.1; UserDefaults was already there). The SDK's own manifest also ships
  in `Frameworks/Sentry.framework`.
- Tests: `DiagnosticsScrubberTests`, `StuckScreenTests`, `CrashReportingTests` (event scrubbing with Sentry's own types).
- CI: `ios.yml` TestFlight job, step "Upload dSYMs to Sentry" after the App Store Connect upload - sentry-cli 3.8.4
  (sha256-pinned) `debug-files upload --org speedpuzzling --project ios --type dsym <archive>/dSYMs`; without the
  `SENTRY_AUTH_TOKEN` secret it warns and passes.

**Release day, iOS (checked 2026-12-15, build 1340)** - three open issues, none a crash:
- `IOS-3` web content process terminated, 10 events of 5 phones: never the page the player was looking at. Hidden tabs
  and closed sheets while the app was used (iPhone 13 and 13 mini, 4 GB, 75-130 MB free), or every page after 1.5-2.5
  hours in the background. Hotwire loaded the tabs opened before again by itself, not a preloaded tab nobody had
  opened: blank until the app was left (fixed, native-chrome.md "A page iOS ended"). Reported only for the page in front from the next build.
  On one 4 GB phone the hidden tabs were loaded again at once and ended again four minutes later - loading them only
  when the tab is opened came with 1.2.1 (TestFlight 1.2.0), after pages in front did start to die (native-chrome.md "A page that keeps ending").
- `IOS-7` `/login-link` without a page for 15 s: the server answered in 4 ms, the mobile connection needed 26 s. The
  same phone had the page and its code a minute later. The watchdog did its job.
- `IOS-6` app hang: a local build in our own simulator.

**How to send a test event**: the launch argument `-MSPSentrySelfTest crash` crashes the app 5 s after launch (the report
goes out on the next launch). It is compiled only into Debug or a build with `MSP_SENTRY_SELFTEST` on the command line,
never into a shipped build:
```bash
cd ios && xcodebuild -project MySpeedPuzzling.xcodeproj -scheme MySpeedPuzzling -configuration Release \
  -destination "id=<simulator>" -derivedDataPath build/rel CODE_SIGNING_ALLOWED=NO \
  'SWIFT_ACTIVE_COMPILATION_CONDITIONS=$(inherited) MSP_SENTRY_SELFTEST' build
xcrun simctl install <simulator> build/rel/Build/Products/Release-iphonesimulator/MySpeedPuzzling.app
xcrun simctl launch <simulator> com.myspeedpuzzling.app -MSPSentrySelfTest crash   # crashes after 5 s
xcrun simctl launch <simulator> com.myspeedpuzzling.app                            # sends it
```
Launch with `simctl`, not from Xcode: an attached debugger swallows the crash. A Debug
build sends with `MSP_SENTRY_DSN = https:/$()/…` (the iOS DSN) in `Config/Local.xcconfig`.

**Verified 2026-12-09** (simulator, iPhone 17, iOS 26.1, Release builds launched with `simctl` / an uncommitted
XCUITest walk):
- Unit tests + UI smoke as in CI: 183 unit tests pass (StoreKitBillingTests skipped as in CI).
- Test crash (`IOS-1`): arrived on the next launch as `EXC_BAD_ACCESS`, release `com.myspeedpuzzling.app@1.0.0+<build>`,
  `production` against myspeedpuzzling.com and `sandbox` against sandbox.myspeedpuzzling.com, tags `app.platform` /
  `app.build`, user = the SDK's installation id only (no e-mail, name, IP), breadcrumbs = path templates only. The
  event's `app_id` equals the local dSYM's UUID (`dwarfdump --uuid`): symbolicatable once the TestFlight job uploads
  the dSYMs (no frames are symbolicated without them).
- Stuck screen (`IOS-2`): a local proxy in front of the Docker stack that never answers `/native/tab/community`
  (Release build with `MSP_BASE_URL` set to it - local only). The preloaded hidden Community tab stayed silent for 20 s;
  shown, it reported 15 s later: `screen.path=/native/tab/community`, `visit=started`, web view attached, fingerprint
  `screen-stuck` + path.
- Web content process terminated (`IOS-3`): the app's WebContent processes killed - one event for the burst (4 web
  views: `count` + `paths`), a breadcrumb each, and Hotwire's reload still rendered the page in front.
- App hang (`IOS-4`, reported until 1.3.0): the self test's `hang` of that time - "App Hang Fully Blocked", 4.4-5.2 s.
- Silent in a normal session: tab switches (incl. the preloaded tabs), push + back, the sign-in sheet (`sheet opened` /
  `sheet closed` crumbs), each screen up ≥ 18 s - no event.
- Not verified: watchdog / out-of-memory terminations (need a device and real memory pressure), the background pause
  of the watchdog end to end (unit test only), `tab started over` (needs a signed-in account), the dSYM upload (needs
  the `SENTRY_AUTH_TOKEN` secret in the TestFlight job - never ran).
- No location (`IOS-4` hang, `IOS-1` crash from the previous run, build 9008): `user.id` = the installation id,
  `user.ip` and `user.geo` null.
- Open, seen on the events: Sentry's server-side scrubber shows the bridge crumb `connect auth-state` as `[Filtered]`
  (the word "auth").
