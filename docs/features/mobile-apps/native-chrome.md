# Native chrome, error screens, no dead taps, tab reset

The "it must not feel like a website in a frame" work of the v1 plan ([V1-PLAN.md](V1-PLAN.md) WP11-WP14, WP17;
spec [research/E-native-feel.md](research/E-native-feel.md) M1-M12, S8, §8-§9). Branch `mobile-native-chrome`.
Progress: [STATUS.md](STATUS.md) "Stream: native-chrome".

Rules that hold for everything here (README D3, V1-PLAN §5):

- **Native features only through bridge components the shell advertises.** The server reads the shell's
  `bridge-components: [...]` from the user agent (`native_bridge_component('name')` in Twig) and renders a feature's
  markup only for a shell that has it. An older shell (the TestFlight 1.0.0 build advertises only `social-sign-in`)
  keeps exactly what it had: the slim web header, the web menu, the localStorage sign-in follow-up.
- **The web stays unchanged**: every change sits behind `is_native_app()` + a component check, server-side; the
  golden tests guard the web output.
- One new file per platform per component; the only shared edit is its registration line. The route decision handlers
  and the fragment destinations are lists that a registration REPLACES (`Hotwire.registerRouteDecisionHandlers`,
  `registerFragmentDestinations`): another feature adds its entry to the same call in `AppDelegate.swift` /
  `MspApplication.kt`, never a second call.
- `/native/` holds the apps' plumbing only - never a content page (the More page is a list of links of the app).
  The production edge lets the apps' `/native/` requests through (live since 2026-12-02); a ticket URL opened by a
  browser with no site cookie reaches the page.

**What reaches the installed 1.0.0 build** (the TestFlight build advertises only `social-sign-in`) with the deploy,
because it is not gated on a component:

| What | Effect on 1.0.0 | Walked on 1.0.0 |
|---|---|---|
| `html.native-app` from the server + `_native-app.scss` | tap feedback, no selection on chrome (bottom-sheet modals: `_window.scss`) | no (on the new build only) |
| the 15-minute reload (`pwa_lifecycle_controller.js`) | a page hidden 15+ min reloads - never with a touched form or a running clock | no |
| the Mercure reconnect (`mercure_hub_controller.js`) | a closed stream reopens when the page is shown | no |
| `turbo-cache-control: no-cache` on the live entry layout | no snapshot of that page | no |
| path properties `open_externally`, `form_result`, `add_form` | ignored by the old shell (it pushes the recap over the form as before) | - |

## Contract (frozen from 1.0 - V1-PLAN §5.3)

Pinned by `tests/Controller/Native/NativeContractTest.php` (each pinned item must still exist; other streams add
beside them). A breaking change gets a new name, never a changed meaning.

### Bridge components

Every message the web sends carries `metadata.url` (the bridge library adds it).

| Component | Web controller | Event (web → native) | Data | Reply (native → web) |
|---|---|---|---|---|
| `auth-state` | `native_auth_state_controller.js` (in `base.html.twig`) | `connect` | `{signedIn: bool, account: string}` (`account` = the player's id, empty for a guest; since the polish stream) | none |
| `button` | `native_nav_buttons_controller.js` (`native/_nav_buttons.html.twig`, every page) | `connect` | `{layout: standard\|search\|large-title, title, searchPlaceholder, buttons: [{id, title, side: left\|center\|right, style: icon\|avatar\|search-field, iosImage: SF Symbol\|null, androidImage: name\|null, imageUrl: the avatar's picture\|null, initials, tab, badge: unread count (0 = none)\|null, badgeLabel: spoken label with `%count%`\|null}]}` (an empty list clears the bar); `badges` → `{badges: [{id, badge}]}` (live counts, shells advertising `nav-badges`) | `connect` → `{id}` of the tapped button |
| `page-name` | `native_page_name_controller.js` (`native/_page_name.html.twig`, inner pages only) | `state` | `{name: string, gone: bool}`, always whole: the heading's words, and whether the heading has gone under the bar | none |
| `nav-badges` | none (a name: `native_bridge_component('nav-badges')` in `_nav_buttons.html.twig`) | - | - | - |
| `system-browser` | none (its presence is the signal) | - | - | - |
| `share` | `native_bridge.js` `sendToNative()` (share_link / share_image / result_share controllers) | `share` | `{url?, title?, imageUrl?}` - `imageUrl` a path of this site | none |
| `image-actions` | `result_share_controller.js` (a result's share sheet; the buttons only when advertised) | `copy`; `save` | `{imageUrl, title}` - `imageUrl` a path of this site | the same event → `{result: copied\|saved\|denied\|unsupported\|failed, confirmed?: true}` ("Image actions" below) |
| `picture-share` | `assets/native_pictures.js` (picture editor, month recap; both only when advertised) | `connect`; `picture`; `share`; `save`; `story` | pictures as base64 parts, then one order for the batch | every message by its own id - [share-studio.md](share-studio.md) "Messages" |
| `haptic` | `assets/haptics.js` `haptic(kind)` | `feedback` | `{kind: success\|warning\|error\|light\|selection}` | none |
| `app-settings` | `barcode_scanner_controller.js` `openAppSettings` (the button only when advertised) | `open` | none | none - the shell opens the app's own page in the system settings ([rc-fixes.md](rc-fixes.md)) |
| `review-prompt` | `native_review_prompt_controller.js` (the recap of a saved result) | `ask` | none | none - the store decides whether its rating window shows and never tells ([review-prompt.md](review-prompt.md)) |
| `tab-links` | none (a name: `native_bridge_component('tab-links')` in `native/welcome.html.twig`) | - | - | - (a link to another tab's start URL `/native/tab/<name>` selects that tab - "Open RC issues #8, #9, #11" below) |
| `shown-again` (Android only) | none (a name: `hasNativeBridgeComponent('shown-again')` in `native_page_refresh.js`) | - | - | the shell dispatches the DOM event `msp:shown-again` on the page of the tab selected / in front when the app comes back ("Fresh when shown again" below) |
| `top-bar-lift` (Android only) | none (a name: `native_bridge_component('top-bar-lift')` in `base.html.twig` → `html.native-top-bar-lift`) | - | - | - ("Glass top bar" below: a docked strip takes the lifted bar's grey) |
| `photo-camera` (Android only) | none (a name: `native_bridge_component('photo-camera')` in `result_photos/_form_row.html.twig` → the add form's "Take photo" tile; `photo_field_attributes()` → `accept="image/*"` on the fields that take one photo) | - | - | - (`PhotoCamera.kt`: the file picker asks for CAMERA before offering the camera, `capture` opens the camera at once - [result-photos.md](../result-photos.md) "Camera on Android") |
| `overlay` (Android only) | `native_overlay_controller.js` (in `base.html.twig`) | `change` | `{open: bool}` - search bar, modal, offcanvas, dropdown or `<dialog>` open over the page | `change` (the last one) on system Back → the page closes its topmost overlay ([rc-fixes.md](rc-fixes.md)) |
| `leave-guard` | `native_leave_guard_controller.js` (one in `base.html.twig` for what is open; one on the element of a page that can hold Back; only when advertised) | `change`; `asked`; `leave` | `change` → `{held: bool, covered: bool}` (`covered` = something lies over the page, iPhone only) - something is open over the page or typed and not saved; `asked` (at once after Back), `leave` (the player leaves) → none | `change` (the last one) on Back → the page closes what is on top ("Back closes what is open" below) or asks ("Back over unsaved text") |
| `search` | `native_search_controller.js` (`/native/{locale}/search`, [site-search.md](../site-search.md)) | `connect`; `fill` | `connect` → `{placeholder, scanTitle, scanLocked, query}`; `fill` → `{query}` (a recent search or a scanned code for the native field) | `connect` → `{action: query\|submit\|scan, query?}` - the native field's text, Search, the scan button |
| `action-list` | `native_action_list.js` (called by `action_list.js` on a phone) | `open` | `{title, note, row, picture, button: {x, y, width, height} in the page, lines: [{label, note, spare, end, members, icon (PNG data URL, shape only), group, heading, chosen, danger, off}]}` | `open` → `{line}`: the number of the tapped one, null = closed ([action-lists.md](../../design-system/action-lists.md#in-the-apps)) |
| `action-list-wide` (the iPad's app only, from 1.6.0) | none (a name: `action_list.js` gives the app its lists in a wide window too, not only under 576 px) | - | - | - ([ipad.md](ipad.md) "What the shell needs for it") |
| `link-menu` | iOS: none (a name: `native_bridge_component('link-menu')` in `base.html.twig` → `html.native-link-menu`); Android: `native_link_menu_controller.js` (in `base.html.twig`) | Android: `show` | `{url, title}` - a long-pressed link the page counts as a navigation | `show` → `{action: open}` - Open in the sheet: the page clicks the link ("Link menu" below) |

### Path-configuration properties

`context` (`default` / `modal`), `presentation` (`replace_root`; Android also on `/native/signed-in`, the sign-in link's
landing - "Open RC issues #8, #9, #11"), `pull_to_refresh_enabled`, Android
`uri`, `open_externally` (`true`: the shell opens the URL in the system browser - WP13), `form_result` and `add_form`
(`true`: the add flow, WP13), iOS `animated` (`false` on the sign-out landing - "QA fixes" below), iOS
`view_controller` (`search`: the native search screen) and Android `fallback_uri` (`hotwire://fragment/web` for a shell
without `hotwire://fragment/search`) - [site-search.md](../site-search.md). `link_menu` (`false`: a link to this URL gets no long-press menu - "Link menu" below).
`query_string_presentation` (`replace`, read by Hotwire itself: the address is compared by its path only - "Back after a form that leads on" below).

### Endpoints

`/native/tab/{home,puzzles,add,community,profile}`, `/native/path-configuration/{ios,android}_v1.json`,
`/native/{locale}/more`, `POST /native/visit-error`, `POST /native/browser-ticket` (+ `X-MSP-Native: 1`),
`/native/browser/t/{ticket}`, `/native/browser/open?to=`.

Android icon names the `button` component knows (`NavButtons.icons`): `search`, `notifications`,
`notifications_unread`, `scan`, `messages`, `messages_unread`, `share`, `more`, `account` - any other name shows the
title.

## WP14 - Tab reset, freshness, old versions

**After a sign-in or sign-out every other tab starts over** (Jan 2026-12-02). Each tab keeps its own WebView, so
before this the other tabs kept the old account's pages after a sign-out. Now:

1. `base.html.twig` renders `<div hidden data-controller="native-auth-state" data-native-auth-state-signed-in-value>`
   for a shell that advertises `auth-state`; on every page that knows it (not on an address no route knows, `viewer_is_known()`) it sends `connect {signedIn, account}`.
2. The shell keeps the last value in memory for the process (iOS `AuthStateComponent.record`, Android
   `AuthStateTracker`). The first report after launch is only the baseline. When the value changes - or the account
   does while signed in (both reports name one; the e-mailed link of another address swaps accounts) - every tab
   **except the one whose page reported** starts over from its start URL `/native/tab/<name>` - the server redirects
   it to the right page for the new state (guest gate / welcome, or the real page). Until 2026-12-05 it was "except the
   one in front" - see "Auth state: the reporting tab" below. iOS: a `replace_root` proposal of the tab's
   start URL on each started navigator (`SceneController.startOtherTabsOver`; `clearAll()` would re-visit the old
   signed-in URL); Android: `Navigator.reset()` on each ready navigator host (`MainActivity.startOtherTabsOver`).
   Tabs never opened (lazy) have nothing to reset. **Android after an activity recreation** (the app ended in the
   background and opened again, a font size / language / density change): every tab opened before comes back with its
   pages, but Hotwire builds a tab's graph only when it is first selected, so its navigator is not ready and the reset
   used to skip it - selecting it later restored the old back stack (Jan's phone 2026-12-03: after signing out, the
   Profile tab showed the previous account's profile). Such a tab now gets its graph built while hidden
   (`setCurrentNavigator` to it and back) and is reset as soon as it is ready (`TabStartOver`, `TabStartOverTest`):
   never the tab in front (since #594 such a tab starts over where it is - "Auth state: the reporting tab"), put off until the activity is started
   again when its state is saved, one wait per tab; a sign-out on another tab selects Home only after Home started over.
   iOS has no state restoration (an ended app starts cold), so it never had this case.
3. The tab that reported is already right: sign-out lands on `native_signed_out` (`replace_root`), a sign-in closes
   the modal and refreshes the screen under it. A sign-in flow that goes on inside the modal (set a password after the
   e-mailed code) is not interrupted - the start-over waits until the sheet is gone (iOS).
4. The reset tabs load and report the same state: no second reset (tested on Android: `AuthStateTrackerTest`).

Old shells keep the earlier mechanism (the `msp-native-auth` meta + localStorage + `native-auth-gate` on guest
pages), which follows a sign-in only.

**Repeated redirects (Hotwire iOS 1.3.1 #274)**: done in the main branch (`StateChangingGetRoutesTest`: actions are
POSTs). **Snapshot cache (#276)**: off everywhere until 2026-12-05; since then class A and B pages keep a copy for Back in
the current shells with the #276 workarounds ("Page cache, stage A" / "stage B" below). `NativeSnapshotCacheTest` - every layout the apps
can visit carries the `turbo-cache-control` meta (the live entry layout `no-cache` for the apps), the others are listed
with the reason no app WebView visits them.

**Fresh after the background**: a page shown again more than 5 s after it was fetched is brought up to date in place
("Fresh when shown again" below); on top, `pwa_lifecycle_controller.js` reloads a page hidden for 15+ minutes in the apps too
(as a Turbo `replace` visit), never when a clock runs (stopwatch, round stopwatch, compete, live entry) and never on a
page with a form the player touched: any `input` / `change` inside a form counts, and so does a picked file (the add
form's photos), a ticked box or radio, a changed select or a hidden value a script changed (a photo uploaded in the
background) - the add form must never lose what was entered. `mercure_hub_controller.js` reopens its EventSource when the app comes back and the stream was closed
(apps only), so the bell and the chat stay live.

**Old versions**: `NativeAppMinimumVersionSubscriber` - env `NATIVE_APP_MIN_VERSION_IOS` / `_ANDROID` (empty = off,
the default; `docs/features/feature_flags.md`). An app below the version gets `native/update_required.html.twig` (a
200 page with the store link) instead of every GET page except the path configuration, the JSON the shells and the
widgets fetch (`native_widget_community`, `native_widget_open`, `native_unread_counts`,
`native_store_apple_intro_eligibility` - a widget would freeze on an HTML answer), legal pages, support and sign-out.
POSTs always pass (push register, store purchases, the beacons). **Minimum build** (architecture review R3-4,
2026-12-04): `NATIVE_APP_MIN_BUILD_IOS` / `_ANDROID` (empty = off) - nothing enforces a version bump, so a hotfix can ship
as the same "1.0.0"; the build token (`; build/1116;`) below the minimum build gets the same page, compared as integers,
and a binary without the token counts as older only while a minimum build is set. The widgets' user agent has no build
token - their routes are exempt. Still to do: walk the update page once on both RC builds against the sandbox
(`NATIVE_APP_MIN_VERSION_*=9.9.9` there, tap the store button, clear it).

**Sentry**: events from app requests carry the tags `app.platform`, `app.version` and, from builds that send it,
`app.build` (`NativeAppSentryTagger`, read from the event's own request headers - never kept between requests). The
minimum version compares `app.version` only; the minimum build compares the build.

## WP12 - Native basics and crash hardening

- **Error screen** instead of Hotwire's English "Error loading page / Turbo Not Present": a friendly, localized
  message per kind (no connection, too slow, page not found, not available, server problem, other) with "Try again".
  iOS `ErrorScreen.swift` (`Hotwire.config.makeCustomErrorView`), Android `ErrorScreen.kt` in our own web fragments
  `MspWebFragment` / `MspWebBottomSheetFragment` (registered for the two URIs the path configuration serves). Texts in
  the 6 locales: iOS `Localizable.strings`, Android `strings_native_chrome.xml` (the block between the markers and the
  files are generated by the stream's script - edit them by hand like any other strings now).
- **Visit-error beacon** (no crash SDK in v1, V1-PLAN §7 #8): when the error screen shows (not for offline), the shell
  posts `{url, kind, status}` with its user agent to `POST /native/visit-error` (`NativeVisitErrorController`: apps
  only, 2 KB cap, 60 per 15 min per IP, the path without the query string). One info line on the `native_app` channel
  - its own prod handler, counted in Loki, never a Sentry issue (a 500 behind it is one already). Kinds `no_answer` and
  `slow_server` come from the page ("No endless loading").
- **JS error beacon** (architecture review R3-3, 2026-12-04; no browser Sentry, so app-only web code - the paywall,
  push, the bridge controllers - failing was invisible): an inline ES5 listener at the end of `base.html.twig`, rendered
  only under `is_native_app()` (inside the `{%~` block - the web's output stays byte-identical), reports `error` and
  `unhandledrejection` to `POST /native/js-error` (`NativeJsErrorController`) with `sendBeacon` (fetch `keepalive` as
  the fallback): `{kind, message, file, line, column, path}` - the message (300 chars), the script's file name (no path,
  no query), `location.pathname`. At most 5 per page, each error once per page (Turbo re-runs the script on every visit:
  one listener per WebView, the budget reset); "Script error." and ResizeObserver loop notices are skipped. Server: apps
  only (404), 4 KB cap, `native_js_error_ip` 30 per 15 min, always 204, no CSRF token (like visit-error - it changes
  nothing). `NativeJsError` cleans what is kept: the message without queries, e-mails, UUIDs, token-like strings or
  4+ digit numbers, 200 chars (a few characters of page data a browser quotes - a JSON parse error's "Unexpected token"
  - can remain); the file name only when it is a `.js` / `.mjs` (an inline script's error names the page's own URL,
  whose last segment can be a token); the path only to find the **route name** (paths carry tokens - never logged);
  platform, version and build from the user agent. Log level: the **first report of an error (message + file without
  the build hash) an hour is a warning** (`native_js_error_sentry`, fixed window) **within 30 warnings an hour in all**
  (`native_js_error_sentry_budget` - the DSN takes 1,000 events an hour for everything) → a Sentry issue grouped by that
  fingerprint (`NativeJsErrorSentryGrouping` in `before_send`, which also withholds the beacon's raw body); the rest, and
  the phone's network failures ("Load failed", "Failed to fetch", aborts), are info on `native_app` - Loki has the volume,
  Sentry only "it happens". Loki: `{…} |= "JavaScript error in the app"` by `route` / `app_build`. Tests:
  `NativeJsErrorTest` (controller + value), `NativeJsErrorSentryGroupingTest`, `NativeJsErrorScriptTest` (runs the
  rendered listener under node, `tests/native-js-error-harness.js`).
  **Chunk loads cut off by leaving the page** (2026-12-04): the first catches (WEB-HJ/HK/HM, `ChunkLoadError: Loading
  chunk N failed` on `native_welcome`) came from Google Play's pre-launch robot (OnePlus8Pro, Chrome WebView 90, Google
  IPs) - Traefik showed the failing chunks never requested or arriving 40 s later: the robot left the page mid-load. So
  the listener is quiet while the page is being left or the app is in the background (`pagehide`, `visibilitychange`
  to hidden - until `pageshow`, visible again or the next visit; `beforeunload` for 10 s, as a download fires it without
  leaving), and skips a chunk load failing while the document is not visible. A ChunkLoadError that is reported anyway
  (also a real page left open across a deploy) is **info** (`NativeJsError::isChunkLoadFailure()` - Loki only, it takes
  nothing of the hourly budget). The cleaned message drops build hashes and chunk numbers (`/build/123.7d864b41.js` →
  `/build/<n>.js`, `runtime.<hash>.js` → `runtime.js`, `Loading chunk <n> failed`) - one kind of error is one issue.
- **Alerts**: `alert()` / `confirm()` / `data-turbo-confirm` are native alerts with localized buttons - iOS
  `UIController.swift` (a `WKUIController` subclass set on every tab's navigator), Android overrides Hotwire's
  `hotwire_dialog_ok/cancel` (and the file chooser titles) in every locale.
- **Camera**: iOS grants WebKit's own per-site camera prompt for our host (`requestMediaCapturePermissionFor`), so the
  scanner asks once (the system prompt). **Permission strings** in 6 locales (`InfoPlist.strings`), including
  `NSMicrophoneUsageDescription`: the site's photo fields have no `accept`, so iOS offers video, which records sound -
  without the string that crashed the app. The add-result form itself is unchanged.
- **Portrait only** (Jan 2026-12-04, "yes portrait only including android"; reverses V1-PLAN §8 row 9; an iPad turns from 1.6.0 on,
  [ipad.md](ipad.md)): iOS answers
  `.portrait` from `AppDelegate.application(_:supportedInterfaceOrientationsFor:)` (`AppOrientation`) - `Info.plist`
  keeps all four orientations, because App Store upload validation refused a portrait-only list (84a54e098); the
  running app's answer replaces the list (`AppOrientationTests`). Android `screenOrientation="portrait"` on
  `MainActivity` (the only activity of ours); Android 16+ ignores the lock on large screens (sw600dp), so those still
  turn - `configChanges` keeps `orientation` and the landscape keyboard handling (keyboard.md) stays. The camera pages
  (scanner, online competition page and studio) capture in portrait as before. Open: the online competition's set-up
  asks for the phone "on a stand, sideways" (`compete.checklist.setup_stand`, `compete.scss` landscape layout) - in the
  apps that page now stays portrait (the browser still turns).
- **Light only**: iOS `UIUserInterfaceStyle = Light`, Android `Theme.Material3.Light` with the brand red (and the
  bottom bar white with a tinted tile behind the selected item since the tab bar stream - "Tab bar" below); a
  dark-mode phone gets light bars. Android no
  longer recreates the activity on a dark-mode switch (`uiMode` in `configChanges`).
- **iOS** link previews off (`allowsLinkPreview`), brand tint on bar buttons and the selected tab,
  `PrivacyInfo.xcprivacy` (no tracking, no required-reason API - Hotwire 1.3.1 uses none either).
- **App-only CSS** (`assets/styles/_native-app.scss`, under `html.native-app`, which the server now renders for app
  user agents): no tap flash, `:active` feedback, no selection / callout on buttons, tabs and menus (never on
  content), Bootstrap modals as bottom sheets on a phone.

## WP11 - Native bar buttons and the More page

- **No web header** for a shell that advertises `button` (`base.html.twig`: `native_chrome`); `--header-height` is 0
  there. A shell without it (TestFlight 1.0.0) keeps the slim web header and its menu (`native/_menu_items.html.twig`).
- **Bar buttons** per tab root (Jan's decision, V1-PLAN §7 #11; `templates/native/_nav_buttons.html.twig`): Home (hub,
  guest welcome, signed-out page) = search (opens the site's search bar) + notifications (signed in; `bell.badge` /
  `notifications_unread` when unread); Puzzles = scan (Multiscan); Community = messages (signed in; filled when unread);
  Profile (own profile) = share profile; the guest Profile gate = More. Every tab root also has the player's avatar
  (see "Top bar"). The server decides the buttons and their
  icons, so they change without a release. Each button clicks the page's own element (`native_nav_buttons_controller.js`).
  iOS `NavButtonComponent.swift` (bar button items, Back kept, the modal's Done kept), Android `NavButtonComponent.kt`
  (toolbar actions, all on the right, bundled icons).
- **More page** `/native/{locale}/more` (`NativeMoreController`, `native/more.html.twig`): the same page as the ☰ menu
  sheet (see "Menu sheet" below - since 2026-12-04 both render Variant 1): your account, moderation queues
  (moderators) and every admin tool (admins - the web's key menu, since 2026-12-06), explore, pages to read, language,
  help and legal (support, feedback, privacy, terms, data deletion, **delete account** - two taps from any tab, Apple 5.1.1(v), Instagram, GitHub), log
  out, app version (with the build number, "1.0.0 (1123)", from builds that send it). `NativeMorePageTest` fails when
  a link of the web header, footer or the old app menu is neither on it nor listed with a reason. No purchase path (D5).

## Top bar (Jan 2026-12-02)

**Jan's decision ("v4", evening 2026-12-02) - for shells advertising `top-bar` (`TopBarCapability`, iOS + Android):**

- No title text in the bar while the page's own `<h1>` can be seen: it is the title. Once it has gone under the bar, apps
  with `page-name` show its name there ("The page's name in the bar" below, Jan 2026-12-28; until then the bar never had
  one). `<title>` stays for VoiceOver / TalkBack
  (iOS: the empty middle's accessibility label; Android: the screen's pane title; Hotwire's own title writing is off
  for full-screen pages - `MspWebFragment.shouldObserveTitleChanges`). Layout name `no-title`.
- The five tab roots (incl. the Add tab's blank form and the guests' sign-in gates) - since v5 every page: `[logo] … [search][messages]
  [notifications][☰]` signed in, `[logo] … [search][Sign in][☰]` for a guest. The logo (`style: logo`, the bundled
  mark `BarLogo` / `bar_logo` from `public/img/speedpuzzling-logo.png`) switches to the Home tab natively (`tab:
  home` - a button naming a tab is handled by the shell). Unread marks on messages and the bell. Fits a 360 dp Android
  and an iPhone SE.
- ☰ opens the menu sheet: the More page at its own URL `/native/{locale}/menu` (`native_menu`, modal in the path
  configuration by its exact path - `/more` stays pushed for older builds; half height on iOS). Its layout since
  2026-12-04: "Menu sheet" below.
- The Community page's scope sheet is the second half-height native modal: `/native/{locale}/community/scope`
  (`players_scope`, `NativePathConfiguration::SCOPE_SHEET_ROUTES`, exact path; iOS `modal_style: medium`, Android a
  modal that system Back closes). Opened by the button beside the page's title
  (home-feed/phase-1-community.md "Per platform").
- The Profile tab's icon is the player's picture (`ProfileTabAvatar`, iOS `TopBar.swift` / Android `TopBar.kt`): the
  initial until it loads, the person icon for a guest; it comes with `auth-state` (`avatar`, `initials`) and never
  resets tabs.
- **v5 (Jan, later on 2026-12-02): the right side is the same on every page** - the actions above, tab root or
  pushed. Only the left slot changes: the logo on a tab's first screen, Back on a pushed one. The server sends the
  logo for the tab-root pages; both shells show it only on the first screen of a tab's stack (iOS
  `NavButtonComponent.swift`, Android `isAtStartDestination`), so a tab-root page pushed elsewhere (the Puzzles list
  from Home, the blank Add form from another tab) keeps Back. Sheets (`ALL_MODAL_ROUTES`) keep their own close and no
  actions; iOS closes sheets with ✕ (`MspWebViewController`, not Hotwire's Done).
- Signing out from the menu sheet on another tab lands at Home (welcome page as Home's root); that tab starts over.
- **Unread badges (2026-12-03, Jan on TestFlight 1120: a new message showed no mark - the filled icon / `bell.badge`
  tinted like the rest was invisible, and an open page never updated).** Shells advertising `nav-badges` (iOS
  `NavBadges.swift`, Android `NavBadges.kt`) get plain icons and a count badge on Messages and Notifications:
  - `badge` = the web header's counts, one query each for both: **Messages** = accepted conversations with an unread
    message + message requests waiting for the player's answer (Jan 2026-12-03; `GetConversations::countUnreadForPlayer`
    - neither from a player the viewer blocked, `BlocklistCanaryTest`; a declined request leaves at once, an accepted
    one when its conversation is opened - the redirect after accepting); **Notifications** =
    `GetNotifications::bellForPlayer()`'s number - news about the player only since 2026-12-17, new finishes are not
    counted (notifications.md "The bell's count"; the notifications page says 0). Guests: no badges.
  - `badgeLabel` = the spoken label `native_chrome.buttons.messages_unread` ("Messages, unread: %count%") /
    `accessibility.notifications_about_you` ("Notifications, new for you: %count%"), plural-free, 6 locales; VoiceOver / TalkBack read it.
  - **The bell's dot** (app 1.3.0, 2026-12-19 - a tester: "the red dot stopped appearing" after the 12-17 bell change):
    Notifications also sends `dot` (new finishes of followed puzzlers only, `BellCount::finishes`; the badge target's
    `data-dot`, the live bell's stream and `/native/unread-counts` `newFinishes`) and `dotLabel`
    (`accessibility.notifications_finishes`, "Notifications, new finishes"). The number wins; with 0 and the dot on, the
    shell draws a small coral dot without a number - iOS 26+ `UIBarButtonItem.Badge.indicator()`, iOS 17-18 a 10 pt circle
    in `BadgedBarButton`, Android Material's `BadgeDrawable` without text (its "without text" offsets). A report without
    `dot` (Messages, a page of an older server) keeps the dot the store has (`NavBadgeStore`). Older shells ignore both
    fields and keep drawing the number alone. JVM / XCTest: `NavBadgesTest`, `NavBadgesTests`.
  - Look: 1-9, then 9+; 0 = no badge. **Brand coral #FE696A with a bold white number** (Jan 2026-12-03, chosen over
    the darker #C22B2F): the contrast is 2.8:1, below WCAG AA for small text - accepted for the brand look; the count is
    also in the spoken label. No outline. In the dark #D23C40, 4.7:1. iOS 26+: the system badge (`UIBarButtonItem.badge`, drawn by Liquid Glass,
    12 pt bold); iOS 17-18: a custom view with a coral capsule (`BadgedBarButton`, not seen - no 17/18 runtime).
    Android: Material `BadgeDrawable` (`MspBadgeText`, bold) on the action's view, attached only once that view exists
    and every attach / detach in order on the toolbar's queue (`ToolbarBadge`), released before the actions are
    rebuilt. **Moved in by Material's toolbar offset** (2026-12-12, device walk: the bell's badge was cut in half by the
    screen's right edge): attaching to the view directly skips what Material's toolbar helper adds
    (`BadgeUtils.setToolbarOffset`, 12 dp each way from the 48 dp action's corner to the 24 dp icon's), so the badge sat
    on the corner of the last action, flush with the screen's edge. `ToolbarBadge` adds the same 12 dp
    (`msp_badge_toolbar_offset`, `NavButtons.toolbarBadgeOffset`, `NavBadgesTest`). **Never touching the edge**
    (2026-12-12, Android tester "the bell's badge is cut off", emulator walk, Pixel 1080 px: 1 / 9 / 9+ on Home, 9 on
    Add, 9+ on Puzzles, Community, Me and an inner page with ← + ☰; 1 / 9 / 9+ again at Display size "Large" + font
    130 %; the older shells' avatar bar not walked): at the default display size the offset above is enough, but with Display
    size "Large" + font 130 % the "9+" grew past the icon's corner and Material's last resort
    (`setAutoAdjustToWithinGrandparentBounds`) pinned it flush to the screen's edge - its round end cut off, and on a
    phone with curved edges or rounded corners partly hidden. `ToolbarBadge.place()` now reads the badge's real bounds
    after every placement (attach, re-layout, a new text) and moves it inwards by exactly what comes closer than
    `msp_badge_edge_margin` (4 dp, the M3 top app bar's end padding) to either end of the toolbar
    (`NavButtons.badgeInwardShift`, `NavBadgesTest` - both sides, so RTL too); the auto-adjust is off. Before this
    change the default size was already clean (#787). iOS checked in code (no change): iOS 26 draws the system badge; iOS 17-18's
    `BadgedBarButton` (36 pt button, capsule from its centre + 10 pt) leaves "9+" ~3 pt over the button inside the bar's
    margin - nothing clips it. Ships with the next app build.
  - **Live**: the counts sit in hidden targets (`native/_nav_badge.html.twig`); the existing Mercure topic
    `/unread-count/{player}` (a new message, a new request for its recipient, a read conversation) also replaces the
    messages one (`messaging/_unread_badge_stream.html.twig`, a number only - it is rendered in the sender's request),
    and `native_nav_buttons_controller.js` sends **only that badge** as `badges` (never the page's older notifications
    count - the store is shared by all tabs). Back in the foreground the page asks `GET /native/unread-counts`
    (`NativeUnreadCountsController`, JSON, 204 for a guest) and sends both fresh counts - at most every 15 s across all
    the app's pages (`localStorage` `msp-unread-counts-at`). The notifications count is live too since 2026-12-11: the
    player's `/notifications-count/{player}` topic (`notifications/_unread_count_stream.html.twig`) replaces
    `#native-nav-badge-notifications` the same way, and only that badge goes to the shell
    (docs/features/notifications.md "Live badge").
  - Both shells keep the last counts in one store (`NavBadgeStore`), so every tab's bar follows the newest report.
    Shells without `nav-badges` keep the unread icons (`bell.badge`, `messages_unread`).
- Older shells (no `top-bar`) keep the layouts below.

**Before the decision** (still what older shells get): the bar uses its whole width. Three layouts, one env switch `NATIVE_TOP_BAR_VARIANT` (Twig global
`native_top_bar_variant`, default `1`) - the shells draw whichever the page sends, so switching needs no release:

1. `standard` (default, Jan's pick): the player's avatar on the far left (a guest: a person icon that opens sign-in),
   the title in the middle, the tab's actions on the right.
2. `search`: the avatar left, a search field filling the middle (opens the site's search), the other actions right.
3. `large-title`: a large title left, every action on the right with the avatar last.

The avatar opens the More page. Its picture comes from the page (`imageUrl`, only from the site's own or image host),
cached per URL for the process, with the initial on the brand colour until then or without a picture. Only tab roots
get the avatar; a pushed page keeps Back on the left. iOS: `NavButtonComponent.swift` (`AvatarButton`,
`SearchFieldButton`, large titles per page); Android: `NavButtonComponent.kt` (the avatar as the navigation icon or the
last action, the search field in the toolbar, the title centred for `standard`).

## Menu sheet (Jan's pick 2026-12-04, Variant 1)

Its follower, a menu that lies under the page: `side-menu.md` (off until the apps with it are out).

**Android with `nav-drawer` (2026-12-11):** the same page opens as a navigation drawer from the start edge with ☰ on
the left - "Navigation drawer and screen transitions" below. iOS and older Android builds keep this sheet.

Jan, 2026-12-04: "the nav is a disaster and needs rework; the links must be smaller, closer to each other, 2 columns,
better layout; the profile nav (what is related to me)". Two variants were mocked up on real templates (draft PR #572,
closed); Jan picked **Variant 1 - profile header in ☰**: the logo stays top left (top bar v5 unchanged), everything
about the player opens the sheet. Server only - no binary, the web unchanged.

**Since 2026-12-05 the ☰ sheet of a top-bar shell is slimmer** (Jan's pick "Variant C", "You page" below): the player
row, "Your account", its two chips and Log out moved to the Profile tab's "You" page - the sheet is about the site, the
Profile tab about the player. In that sheet items 1-2 and 8 below are left out for a signed-in player (a guest keeps the
sign-in card), the chips of 5 are the written-out ones only, and the first heading moves up (`.native-menu-slim`).
`/more` (older builds, whose Profile tab is still the profile) keeps everything. No small player row stays in the
sheet: the Profile tab's icon already is the player's picture, always in sight, and a second door to the same place
would make the sheet mixed again.

`native/more.html.twig` (both `/menu` and `/more`), styles `.native-menu*` in `assets/styles/_native-app.scss`, top to
bottom:

1. **The player row** (`native-more-player`): picture (`_player_avatar`), name, `#CODE`, the profile header's "Member"
   pill (`player_header.member`) for an active membership; the whole row opens the own profile. **A guest** gets a
   sign-in card instead (`native-more-guest`: the welcome page's title and line, Sign in + Create an account with the
   apps' `return=/native/after-sign-in`).
2. **Your account** (`native-more-account`): two columns of compact tiles (icon + label of up to two lines) - the web
   avatar dropdown's own items, then Membership (app-only: a member's status page, or the store paywall when the binary
   sells - D5).
3. **Explore** (`native-more-explore`): events, leaderboards, marketplace, stopwatch, scanning, compare, partner finder,
   latest times, What next? (guests - a player has it in Your account), all achievements, artists, brands, improve
   puzzles, WJPC.
4. **Moderation** (moderators and admins, `native-more-moderation`; after Explore since 2026-12-12 - Jan: the site's own pages first) and **Admin** (admins, `native-more-admin`): the
   web header's key menu as tiles - Moderation = what a moderator has there (the guide, change / merge requests,
   approvals, artists, time verification, passed to the team), Admin = every admin-only tool (box-text mismatches,
   vouchers, referrals, competition approvals, artist claims, e-mail audit, moderation, OAuth2 requests, community
   moderators, free trial, store subscriptions, API usage, duplicate results, claim blocks). The web's English labels,
   each queue with the web's count badge (same `queue-count-*` test id, number and colour). See "One list for the key
   menu and the sheet" below.
5. **Learn and take part** (`native-more-learn`): pages to read as chips - Getting started and How progress works (for a
   player from the dropdown's list, for a guest written out, plus the import guide), guides, FAQ, difficulty and
   rating, feature requests, for organizers / artists / developers.
6. **Language**: one row of six (flag + code, the endonym as the accessible name), a button each that saves the
   choice ("Choosing the language" below).
7. **Help and legal** (`native-more-about`): small text links - Help and support, Send feedback, Privacy policy, Terms of
   service, Data deletion, Delete account (`native-more-delete-account`, route `settings_delete_account`), Instagram, GitHub.
   The store-review pages stay one tap from the sheet.
8. **Log out** (`native-more-sign-out`) and the app version line.

On iOS the sheet opens at half height (`modal_style: medium`) and grows: the first view shows the player row and the
first rows of tiles.

**One list for the web dropdown and the sheet.** `_account_menu_items.html.twig` is the list; each item is one call of
`_account_menu_macros.html.twig` `item(account_menu_mode, {...})`: `dropdown` (the default - base.html.twig) draws the
web's markup, `tiles` the sheet's tiles (an item's `short` label when it has one; the `learn` group left out), `chips`
only the `learn` items (How progress works, Getting started). The web-only items (My profile, referrals, Log out)
stay literal markup behind `is_web()` / `account_menu_logout`. The computer's own menu "Me" is a second list on purpose
(`desk_bar/_me.html.twig`, `docs/design-system/top-bar.md`); `DeskBarTest` holds the two together. The "You" page draws the same list in its `me-…` modes (four shortcuts, then lines in groups: "You page" below). **The web's HTML is byte-identical** to the old partial:
the control-flow lines are untouched and the macro reproduces each item's old bytes (`nested`, `spacer`, `rel` /
`rel_first`, `testid` are only about that markup) - checked on 218 header renders (guest, player, member, moderator,
admin, a player with both opt-outs and unlisted puzzles; web and an old-shell app UA; 4 locales; every page that
marks an item active). Keep the control-flow lines and each call's column as they are. `NativeAccountMenuParityTest`:
every dropdown item (minus web-only) is on the "You" page (top-bar shells) and on `/more` (older shells) exactly once -
tiles + `data-account-menu-item` chips - in the dropdown's order (so the tiles follow the dropdown's order, not the
mockup's), and none is in a top-bar shell's ☰ sheet.

**One list for the key menu and the sheet** (Jan 2026-12-06: admins did not see every item the website shows them -
the sheet had only the queues, "admin tools stay on the website"). `_admin_menu_items.html.twig` is the moderators' and
admins' menu; each item is one call of `_admin_menu_macros.html.twig` `item(admin_menu_mode, {...})` - route, icon,
label, active-route rule, `queue` + `count` (the badge), `group` (`admin` for what sits inside `ADMIN_ACCESS`):
`dropdown` (default, base.html.twig) draws the web's markup, `moderation` / `admin` the sheet's two tile sections. The
permission checks (`PUZZLE_MODERATION_ACCESS` around both, `REVIEW_SUSPICIOUS_TIMES`, `ADMIN_ACCESS`) are the list's own
control-flow lines, so web and app cannot disagree; the counts are `queue_counts` of the including template - one
`admin_queue_counts()` (GetAdminQueueCounts) statement per page, only inside `PUZZLE_MODERATION_ACCESS`. **The web's
HTML is byte-identical**: the control-flow and comment lines are untouched, the macro reproduces each item's old bytes
(a queue's line closes the link on the same line; a count not counted for the viewer leaves a whitespace-only line), and
`</ul>` sits on the include's line in base.html.twig (the list ends with the `{% endif %}` line's indentation) - checked
on 152 header renders before/after (guest, player, moderator, admin; web and an old-shell app UA; en/cs/ja/de; every
menu page and the detail pages that mark an item active) plus the round results goldens, which pin the admin's
dropdown. Keep the control-flow lines and each call's column as they are. `NativeAdminMenuParityTest`: per role (admin,
moderator, player, guest; a time reviewer is no role of its own - REVIEW_SUSPICIOUS_TIMES goes to the same people) the
web's key menu and the sheet / `/more` hold the same routes, each section in the web's order, an admin's Moderation =
a moderator's menu, the same count badges; every tile opens in the apps (200, app layout - none is
`#[NotInNativeApp]`). `NativeMorePageTest` reads the list as part of the web header.

**Sizes and text size.** Compact to the eye, 44 pt to the thumb: tiles, language buttons and text links are at least
2.75rem tall; chips are 2.25rem with a hit area reaching 4 px into the row gap. The pages follow the system text size as
text only (iOS `PageTextSize` = `-webkit-text-size-adjust` up to 200 %, Android `textZoom`). **iOS** scales `em` with it:
tile columns are `minmax(min(100%, max(9.5em, 50% - gap/2)), 1fr)` - never more than two, one at the larger sizes; the
guest buttons and the language row (`max(3.25em, a sixth)`) wrap the same way. **Android's** `textZoom` does not touch
`em` (Blink resolves it from the specified size - measured: the grid stayed two columns at 2.0 and labels broke
mid-word), but the computed font size shows it (the root's 16 px reads 32 px). `native_menu_controller.js` therefore
adds `is-large-text` (one column) when the text scale is 1.25 or more (a sheet not laid out yet - width 0 - is measured
again on the next animation frame, at most 10 times, and keeps two columns meanwhile). **A long word never makes one
column (2026-12-28):** it is hyphenated ("Veranstal-tungen", at least four letters on each side), and a label has as many
lines as it needs, none is cut; below 360 px 8 px instead of 12 at a tile's sides, so "Einstellungen" is whole at 320
(Japanese `line-break: strict`, `word-break: auto-phrase`). Short labels where the page's own name is long:
`native_app.menu.short.*` (latest times, brands, improve puzzles, WJPC, guides, import; activity calendar, favourite
puzzlers and artists are short only in Japanese - カレンダー, お気に入り, アーティスト - where the katakana words broke
mid-word; German "Kalender", since "Aktivitätskalender" did not fit a 360 dp tile), heading `native_app.menu.learn`.
Checked in all 6 locales on iOS and in de / ja on Android.

### Large letters: one place that knows them (2026-12-28)

Measured in both real apps at 200 % (iPhone, iOS 26; Pixel, Android's `font_scale` 2.0):

| | iPhone app | Android app | Browser, larger basic size |
|---|---|---|---|
| words, and every line height (px, rem or without a unit) | grow | grow | grow (a line height in px stays) |
| `rem`, media and container queries in rem | stay | stay | grow |
| `em`, container queries in `em` | grow | stay | grow |
| computed font size of a 16 px element | 32 px | 32 px | 32 px |
| a letter of `font-size: 100px; line-height: 1` | 200 px high | 200 px high | 100 px |
| the size changed while the page is open | arrives at once | the page came up anew | - |

So in the apps no style can see large letters by itself. `templates/_letter_size.html.twig` (apps only, first in the `<body>`, before
anything is drawn) measures such a letter and tells `<html>`: `data-letters` = the step that holds the size (`115`, `130`, `165`,
`200`; nothing at normal letters) and `--letters` = the exact size (`1.24`). `--line-letters` is what a line height with a unit has to be
multiplied by: `1` on the two phones, where it grows with the words, the size on an iPad. **An iPad is no large iPhone here** (measured
2027-01-01, iPad mini, iOS 26): only a line height without a unit, in `%` or in `em` grows there. One in px or rem stays, also through
`var()`, `max()` or `calc()`: the numbers of medals stood above the middle and lines of Records were cut. Turbo runs it for each new page, an observer hears a
change. The styles ask with one mixin for both worlds, `large-letters($limit)` in `_mixins.scss`: the container query in rem for the
browser, and the same limit that many times wider for each step. So a narrow phone changes earlier than a wide one, there as here.
A height in rem that has to hold words is `calc(… * var(--letters, 1))`, never one in `em`: Android's words outgrow it (the line under a
seller's name on an offer was cut). The day in a date field was cut the same way by Bootstrap's `1.5em`: there `calc()` is
for Android only, the iPhone's `em` has grown already (`_date-picker.scss`). A letter that is only a drawing in a dot of fixed size divides by it: the dot stays, so does the letter. Its
line height has no unit, or is multiplied by `--line-letters` and divided by `--letters`.
**Chrome is no stand-in for the iPad**: its own `text-size-adjust` enlarges line heights in px too, as the phones do, and WebKit on
a Mac ignores the percentage. Multiply the font sizes in px and rem in the styles and leave the line heights: that is the iPad's picture. `LetterSizeScriptTest`.
A drawing beside words is sized and placed in `ex`, not `em`: Android's `em` stays while the line around it grows (`_own-icons.scss`).
What it asks has to be a container: `large-letters-container($name)` makes it one only while letters are large, because in older
browsers a container frames the fixed menus inside it.
What holds at every large size and needs no width (a word that may wrap) is `any-large-letters`.
Written once for every place: `button-of-two-lines` (the icon beside the first word) and `numbers-as-lines` (three numbers under each other).

Also measured: `vh` is the whole screen in the iPhone app, the bars included (852 of 656 px seen); `dvh` and a height in per cent of
something `fixed` are right.

## You page (Jan's pick 2026-12-05, "Variant C")

Jan, 2026-12-05, after mockups of three ways to take the player's own items out of the ☰ (a "You" sheet from a bar
button on the profile, the tiles on the profile page, and this): **tapping the Profile tab opens a "You" page** - his
own idea, the crossroads of everything about the player. Server only, for the shells in the stores (1159/1167) by a
deploy.

- **Who gets it**: shells advertising `top-bar` (`NativeTabController::startsOnTheYouPage()`). The Profile tab's start URL
  `/native/tab/profile` sends a signed-in player to `/native/{locale}/you` (`native_you`, `NativeYouController`,
  `#[OnlyInNativeApp]` - 404 on the web), and so does the Profile tab's sign-in gate once the player signed in (else
  the profile became the tab's root until the next reset). Older shells (no `top-bar`) keep the profile as the tab's
  root and the full `/more`: their avatar opens it, so each item stays in one place for every shell. A guest at
  `/you` is sent to the gate; a guest's Profile tab is the gate as before.
- **The page** (`native/you.html.twig`; since 2026-12-30 Jan's pick "Shortcuts and a list", the same as the website's
  Me - docs/design-system/phone-bar.md "Me"): the player's card (picture with the level ring, name, `#CODE`, the Member pill, three
  numbers) - it opens `player_profile` itself (no `my_profile` redirect), pushed on the Profile tab, Back returns; four
  shortcuts; the other items as lines in groups, Membership among them (D5 rules as in the sheet); Log out last
  (`native-you-sign-out`, the sign-out landing `native_signed_out` as from anywhere). It comes from the server, no app version needed.
  Moderation stays in the ☰ sheet; Delete account stays in its legal links (the store reviewers' spot).
- **Jan's F15 tweaks** (2026-12-05): Log out has the danger outline. A player without a name shows the `#CODE` once (the title,
  `PlayerDisplayName`) - the line below carries only the Member pill, and none at all for a non-member (the same in the
  older shells' More page). A short page no longer scrolls into white on iOS 26 (F15b): body's `min-height: 100vh` is
  the web view's full height while the page's viewport ends above the glass tab bar - in the apps body takes `100dvh`
  (`_native-app.scss`).
- **A tab root**: an ordinary page (never a modal - a tab's first screen cannot be one; no path-configuration rule,
  pull-to-refresh on), in the tab-root list of `_nav_buttons.html.twig` (the logo left, the same actions as every
  page - no extra button), `<title>` = the tab's name `native_app.titles.profile` (`NativeTitlesTest` checks it through
  a top-bar shell), a hidden `<h1>`.
- **Unchanged**: links to the own profile elsewhere (the feed, rankings, comments) open the profile where they are;
  app links (`NativeAppLinks`) keep their tabs; re-tapping the tab from a pushed page pops to the You page (a re-tap
  on the You page itself opens the own profile since F9 - "Tab re-tap" below); the Profile tab's icon (`auth-state` avatar), the tab start-over after a sign-in /
  sign-out / account switch (the tab reloads its start URL, so it lands on the You page or the gate).
- **Edit profile** (`settings/edit_profile.html.twig`): in the apps its form saves with `data-turbo-action="replace"`.
  Saving comes back to the same page (since 2026-12-17, docs/features/settings.md), so the saved form takes the place of the
  edited one and Back leads to where the player came from - Settings or the profile - never to a stale form.
- **A sent form does not come back** (2026-12-28): the same on a new feature request, a new organization, "Edit" and "Change
  time" of a hidden result and "Bring your file" of the import (both forms, and the script's upload with
  `Turbo.visit(…, {action: 'replace'})`); `SentFormStaysAwayTest`, `ImportUploadScriptTest`. A new form that leads to
  another page does the same - never one that can be a tab's first page (Android goes blank there); Add has its own way.
- **Tile columns**: `native_menu_controller.js` measures again when the menu's width changes (`ResizeObserver`): on iOS
  a tab's first page is laid out narrower before the tab takes its full width, and the You page kept one column for
  good (simulator walk 2026-12-05, 3 of 3 cold launches; two columns after a pull-to-refresh).
- **Later** (docs/TODO.md): slim the ☰ further after Jan's feedback round - puzzle items to the Puzzles tab, Events /
  Leaderboards / Latest times to Community.
- Mockups of the three variants, link counts and the reasons: draft branch `menu-split-mockups` (not merged).

## Tab re-tap and the "Me" tab (Jan's F9 + F11, 2026-12-05)

Jan: "Instead of 'Profile' rename it to 'Me' / 'Já' etc - doubletap (tap when i am in the nav with options, takes me
always to my profile)" (F9) and "tapping 'Přidat' when on the page blinks (transition) instead of scroll to top … I
would keep the scrolling" (F11).

- **The label** (the shells' `tab.profile` / `tab_profile`, the You page's title `native_app.titles.profile` - the same
  word, `NativeTitlesTest::testTabTitlesAreTheShellsTabLabels`): en **Me**, cs **Já**, de **Ich**, es **Yo**, fr
  **Moi**, ja **マイページ**. The first-person pronoun is Jan's pick ("Me / Já") carried into each language - short, and
  it says "my corner" rather than "my public page" (the You page is more than the profile). Some apps use the second
  person for the same tab (Strava "You", LinkedIn's German app "Du"); we keep Jan's first person. Japanese apps name
  the player's own area マイページ (Mercari's bottom tab of that name until it moved to the top bar, Rakuten, many
  shops) - 自分 alone reads odd as a tab label, and 5 kana are narrower than コミュニティ. The keys keep their names; the guest
  gate's "Your puzzling profile" texts and the public profile page are not renamed. Installed builds keep "Profile"
  (the label is in the binary) until the next store release; only the You page's title changes for them.
- **Since 2026-12-13 "Me" always shows the You page** (Jan: "remove the double tap - clicking on profile will always open
  the profile menu", both platforms): the player row lost `data-native-tab-retap`, so a re-tap on the You page scrolls
  to the top like on every tab and the profile is one tap on the row. Server side only - installed builds too. The
  shells still know the attribute; no page carries it (`NativeContractTest::testNoPageTurnsATabReTapIntoALink`). Below
  where it says "re-tap link" is how it was from 2026-12-05 to then.
- **What a tap on the tab in front does** - one pure decision per shell (iOS `TabRetap.decide`, AddFlow.swift; Android
  `AddFlow.reselect`; the same table in `TabRetapTests` / `AddFlowTest`):

  | | a pushed page in front | the tab's first screen |
  |---|---|---|
  | Add | back to the root form, loaded fresh (iOS `clearAll`, Android `clearAll` + restore visit) | **scrolls to the top** (F11 - was a reload: the blink; typed input stays); a root that is not the form (a guest's gate) loads again |
  | any other tab | back to the first screen (UIKit / `clearAll`) | the page's `a[data-native-tab-retap]` is tapped as the player would (Turbo pushes it on the tab), else scrolls to the top |

  Only the You page has a re-tap link: its player row (`player_profile`, no redirect - Hotwire iOS reloads redirect
  chains, #274). So "Me" on the You page → the own profile pushed, Back → You; "Me" on the profile → back to You. A
  guest's gate has none (scrolls). The server decides the target by the attribute; no path-configuration property,
  so the bundled configs are unchanged. Old builds ignore the attribute. The shells follow only a link to the site's
  own origin; (until 2026-12-13 the You page alone carried the attribute).
- **After a save on Add** the stack is [root form, recap] on both shells (AddFlow pushes the recap over the tab's root
  form); a re-tap pops and the root form loads fresh (iOS reloads it in `clearAll`; Android's restore visit fetches it,
  class C - no page cache), Back from the recap too. The root itself is never the recap, so "scroll" never strands a
  submitted form. Add's root is recognised by the WebView's URL (`add_form` path property) - after the start redirect.
  Walked: save → Back shows the root form empty (iOS and Android), so a re-tap there only scrolls. The fresh root form
  after a save - by a re-tap or Back - opens at the top (2026-12-06; before: at its old offset at Save, the restore
  visit kept it): `assets/native_add_form_scroll.js` (apps only) marks a time form's successful submission
  (`turbo:submit-end`, `success`) in the WebView's sessionStorage, and the first time form loaded after it scrolls to the
  top in `turbo:load` - the same task in which Turbo restored the old position, so nothing is drawn in between. Only
  that one load and only the add page's form (its wrapper carries `data-native-add-form` in the apps - the edit page,
  the edit modal and My data's row form share the time form and are left alone): any other Back keeps its place;
  without storage nothing changes (`NativeAddFormScrollScriptTest`).
  Server side only - reaches the shipped binaries. Walked on the Android emulator (Back from the recap and a re-tap after
  a second save: the form at the top, #621's walk); not walked on iOS, where Back and the re-tap's reload end in the same
  `turbo:load`.
- **A guest's quick action shows one gate** (2026-12-06; before: Add / Stopwatch pushed the quick action's gate over the
  Add tab's own gate, Back showed the second). iOS `QuickActionGateRouteDecisionHandler`: a `/native/shortcut/…` routed
  into the Add tab while it shows only a root that is not the add form (a guest's gate) replaces that root - the one gate
  keeps the quick action's words and destination (`for`). Signed in from it, the tab's root becomes the stopwatch: a
  re-tap of Add on a root that is not the form now starts the tab over from its start URL (`replace_root` of
  `/native/tab/add`, the add form for a signed-in player) instead of reloading the root's own URL. Walked on 26.1
  (`QuickActionGateTests`, cold start and with the app running): before, a back button to the second gate; after, one
  gate. Android: its own PR.
- Interplay: Android's programmatic tab selections never re-select the tab in front (`IncomingRouting.needsTabSelection`),
  so a link, the logo or a start-over never fires this (the sign-out landing at Home too since #599 -
  `IncomingRoutingTest` checks every `selectTab` in `MainActivity`); Android tab preload, `TabStartOver`, the auth-state reporting
  tab, iOS `NavBarPrefill` and the page cache (You page and profile are class C) are untouched - the push is an
  ordinary link visit.

## Me always opens the menu (Jan 2026-12-16)

Jan: "it is for me confusing that when i click to profile, it takes me back where i have been, i would like to ALWAYS end
up in the profile menu tapping on the profile". Me is a menu to pick from, not a place to return to. **Only Me**: the other
four tabs keep their place, as tabs do on both platforms. iOS 1.1.1, Android's next build; nothing changes on the web.

- **iOS** (`MeTab.swift`): at the tap on Me from another tab (`MspTabBarController`, the delegate's "should select") its
  pages over the menu are popped without animation, before the tab is shown. The menu comes as after Back: its picture at
  once, its page fresh. A push, a link or a widget selects the tab itself and never gets there: the page it asks for opens.
- **Android** (`MeTab.kt`, `MainActivity.backToTheMenuOnceLeft`): the bottom bar tells of a tap only once the tab is shown,
  where a pop would slide. So the pages go when the player has **left** Me, hidden (as `TabStartOver` clears hidden tabs), and
  the menu has loaded by the time Me is tapped.
- **Not over work that is not saved**: the shells ask the page in front `window.mspHasUnsavedWork()`
  (`assets/native_unsaved_work.js`) as the tab is left - at the tap there is no time for an answer. Yes: the player changed
  a field, a file is chosen, the last save was refused, or the page's own `beforeunload` guard would ask (a running upload,
  unsent results, the competitor's round). No: a search, a filter, a form only scrolled (also when a script guessed a value
  in it), a closed window. Then Me shows that page again and a second tap goes to the menu. A new page that must not be lost
  gets a `beforeunload` guard, a script that saves a form itself, or guesses a value in it, fires
  `msp:settled` on it.
- The question is a `beforeunload` event of our own (`mspAskedOnly`): a listener that takes it as "the page is going" has to
  skip it (`data_import_reload_guard.js`, the error beacon in base.html.twig).
- Android never lets two pops of one hidden tab overlap (`MainActivity.emptyTab`): Hotwire checks for the first screen
  before it waits for the WebView, so the second one would take the first screen too.
- Tests: `MeTabTests` / `MeTabTest` (one table), `NativeUnsavedWorkScriptTest` (the page's answer), `MeTabWalkTests` (a
  walk, skipped on CI).

## Back over unsaved text (2026-12-17, from 1.2.1)

Edit profile asks "Leave without saving?" for a link and the browser's Back; the apps' own Back left at once. From 1.2.1 it
asks too, with the page's own window - one question everywhere, no texts in the shells.

- **The page decides** (`leave-guard`, `native_leave_guard_controller.js`): its own controller sets `held` while something is
  not saved, on Edit profile from `isUnsaved()` (`profile_form_controller.js`). Not `mspHasUnsavedWork()`: that guess is good
  enough to keep a tab where it is, a wrong yes here would hold Back on every form. Another page joins by putting the
  controller on its element, setting `data-native-leave-guard-held-value` and answering `native-leave-guard:back`. The edit
  forms do since 2026-12-28 (`leave_question_controller.js`, `docs/design-system/windows.md` "Leaving with something not saved").
- **The organisers' forms** (event wizard, event, league and club pages) do since 2026-12-31, without an element of their own:
  `organizer_leave_guard.js` sets `held` on the one with `windows` from `base.html.twig` and hears its `native-leave-guard:back`. So no page
  can forget it, an open window still closes first, and a page without that element (online events, the website) does nothing. It asks
  with the box and the words of the page's own links, `window.confirm`. Needs no new app: every one with `leave-guard` does it.
- **The shell holds Back only while `held`**, so an untouched page keeps the system's swipe and predictive Back.
  - iOS (`LeaveGuardComponent.swift`): `backAction` on the bar's Back; the stack's swipes are off and a swipe from the edge
    asks instead; the long press of Back has no menu of the screens below (choosing one popped past `backAction`).
  - Android (`LeaveGuardComponent.kt`): system Back (`HeldBack`, shared with `overlay`) and the toolbar's ←, which Hotwire
    pops past system Back. What is open over the page closes first.
- **A sheet and a full-screen page ask too** (iPhone and iPad, from 1.6.0): their first page has no Back, only the ✕, which closed
  it without asking. While `held`, the ✕ asks the same question, and a sheet pulled down springs back and asks. With a card open
  over the page both close that card first, as Back does. Android asked there already: its ← and system Back go the same way.
  **So no more pages that can lose something become a sheet or open over the whole screen on the iPhone for an app without this**
  (1.5.0 and older, #2525): there they stay ordinary pages, where Back asks. The server has one list for every iPhone app
  (`/native/path-configuration/ios_v1.json`), and it counts over the list an app brings along: a rule for 1.6.0 and newer needs a
  way of its own to them, never a line in that list while older ones are in use.
- **Never a dead Back**: the page says `asked` at once. Without it the shell leaves after a second (the page's process ended,
  it hangs); a new visit or an error screen releases Back on Android at once. A question nobody answered never stays
  waiting (`giveUp`), else it would swallow every later Back.
- **Leaving a page that held Back** (2026-12-28, web only): after "Discard" the swipe back was dead on the next page of the
  iPhone, a second swipe too (the arrow worked). "Back is free" and "open the next page" left the page in one moment;
  `LeaveGuardComponent.swift` handles the first in a `Task`, so the new screen could come first, and a swipe given back in the
  middle of the change of screens stays dead. So the guard says "Back is free" before the visit (`turbo:before-visit`) and
  `native_way_out.js` holds the visit back until the app has answered a question asked in between (`image-actions` `copy`
  without a picture: `failed`, nothing is copied; in every iPhone app since 1.1.0, the hold only since 1.2.1). The app takes
  both in turn, so its answer says that Back is free. No answer within a second: the visit goes anyway. A page needs nothing
  for it: end the hold, then visit. The website and Android leave at once, as before; so do the pages of online events until
  March 2027 (`body.links-as-before`).
- **The question is gone before the page is left** (2026-12-28, web only): the apps keep a picture of the page they leave and
  show it on the way back until the page is there again. "Discard" left at once, so the question stood in that picture. Now the
  visit waits until the question is closed (`question_gone.js`, about a third of a second). Not in it: the grey behind the
  iPhone's bars, which clears a moment later, may still be in the picture.
- **So is the list behind ⋯** (2026-12-29, web only, both apps): the page a line opens is asked for once the list is
  off the screen (`visitsWaitUntilDrawn()` in `native_way_out.js`), else the list was seen again for a moment on the way
  back. How the page knows: two frames in a row that came in time, at most 40 ms after the one before (right after the
  app's start they come late, and two of any length were not enough). On Android that alone still showed the list in 2 of
  18 tries, so there the browser's own report of the tap is waited for too (Event Timing, it comes once the frame after the
  tap was shown). In WebKit two frames are a good guess and no promise. The wait ends after 300 ms, on the iPhone after
  150 (there the list was seen in 1 of 20 tries without any wait, on Android in all 20). It and the wait for "Back is free"
  are one wait, the later one counts. What stood before the app's own visit
  (`native_kept_answer.js` on Android) is put back afterwards.
- A second tap on Me still goes to the menu (above) - no question there.
- **The host on air** (2026-12-22, web only): the stage page holds Back the same way
  while the host is seen or heard ("You are live." - `on_air_guard.js`, venue-parts.md §3 "As built: the host stays on
  air"). A visit the shell starts itself (a tab, a push tap) is not asked; the stage keeps the host for 25 s and offers
  "Go live again".
- Tests: `LeaveGuardTests` / `LeaveGuardTest` (one table), `HeldBackTest`, `SettingsPagesScriptTest` (the page's side),
  `LeaveGuardWalkTests` (a walk with real touches, skipped on CI).

## Back closes what is open (2026-12-28, web only, works from 1.2.1)

With a window, a card, a filter, a list or a photo open, the iPhone's Back and its swipe left the whole page, and so did the
arrow in Android's bar; only Android's own Back closed it first (`overlay`, rc-fixes.md). Now all of them close what lies on
top, the next Back leaves.

- `base.html.twig` renders one more `native-leave-guard` with `windows` for a shell that advertises `leave-guard`. It holds
  Back while something is open and closes the topmost on Back. `assets/open_overlays.js` knows what can be open and in which
  order it closes; the Android `overlay` uses the same list. **A new kind of window goes in there**, not into a controller.
  A view that took a list's place inside an Android sheet counts too (`[data-sheet-step-back]`): Back leads to the list first.
  New in it: the organisers' ⋯ menu and the scan tray's sheets (the server closes those: a second Back waits for it).
- **One voice**: the shell keeps one `held` per screen and answers the last `change`. So the page's guards tell together:
  what is open first, then the page's own unsaved text. A window closed over typed text leaves Back held for the text.
- **The place in the list stays** (1.5.0): a tap on the iPhone's top bar or clock scrolls the page to its top, also under an open
  card, and the place was lost. The page says `covered` with `change` (iPhone only; older versions ignore it), and as long as it
  is true the web view does not listen (`keepPlace`, `scrollsToTop`). Typed words alone are not `covered`.
- It closes a window the way its × does, so a window that asks before typed words are lost asks here too.
- **Never a dead Back**: `asked` goes out first; nothing to close, or an error while closing → `leave`.
- **One Back, asked twice** (2026-12-28): Android asks `overlay` first, for the arrow too. Without an answer within 400 ms it passes
  Back on, to the leave guard, which waits another second. A page busy for that long hears both when it is free again: the first
  closed the photo, the second found nothing open and left the page. Now a question right after `overlay` closed something
  (250 ms) does no second step (`isSameBack()`). A page silent for longer than both, 1.4 s, is left by the app itself.
- **Leaving with a window open** (2026-12-28): a name tapped in a player's card or a result led to a page where the iPhone's
  swipe back was dead (6 of 8 tries on the simulator, iOS 27.2; the arrow in the bar worked). `LeaveGuardComponent.swift`
  gives the swipe back in `onViewWillDisappear`, with the next screen already coming in, and that does not always hold. So
  the page says `change {held: false}` before the visit (`turbo:before-visit`, only when nobody stopped it; for a visit the
  app begins itself, the bell, at `turbo:visit`), and the visit waits for the app ("Leaving a page that held Back" above). From then on **nothing of the page holds Back until it is surely in front
  again, however slow the answer is**: the shell takes what the page says for the screen that is coming, and the swipe was
  dead there (3 of 3 with a page that held again after a second). In front again = a finished touch, a click, a moved focus
  or the app coming back, and half a second later no visit has begun (a link that opens elsewhere) or the last one led back
  to its own address (Back before the next page came). Without such a sign the next Back leaves, the window still open.
  Typed words wait for no sign: held again as soon as no visit has begun.
- **Not on the pages of online events until March 2027** (`links_as_before`): their panels hold Back themselves, each for
  itself as before.
- Tests: `NativeBackScriptTest`, `ViewerLockScriptTest` (`overlay`).

## Choosing the language

Jan, 2026-12-15 (iOS): a language picked in the ☰ changed only the menu; a refresh or a restart brought the old one back.
**Cause**: `UserLocaleListener` saved the locale of *every* request as the player's language. The menu saved the new one,
then the page under it or another tab - each has its own WebView with old-language URLs - asked for anything and saved the
old one again. A guest's choice was stored only in localStorage, which no start URL can read. Web only, no new binary:

- **Choosing is an action**: `POST /native/{locale}/language` (`NativeLanguageController`) saves it on the player and in the
  `msp_locale` cookie, then answers `/refresh_historical_location`: the sheet closes and the page under it loads again.
  The pushed `/more` page and the old shells' header menu send `return` instead.
- **Opening a page never chooses** in the apps: `UserLocaleListener` only fills in a player without a language - with the
  one chosen before signing in (the cookie), else the page's. The web is as before - there the URL is the language.
- **Not every request of an app says it is the app**: when a page's load is interrupted, Hotwire Android asks for its
  address again with OkHttp (`okhttp/5…`, the player's cookies, no app user agent). It was taken for the web and saved the
  old address's language - seen after a sign-in, when the tabs start over
  (not every time: it depends on the timing). `PlatformDetector::isAppHttpClient()` knows
  these requests (iOS' too, not seen doing it); the language, the daily activity, the one-time announcement modals and the read marks of
  messages and notifications (`PrefetchRequest`) skip them. Still open: a flash message can be used up by one (docs/TODO.md).
- **One language per app**: `NativeLanguageRedirectSubscriber` redirects a whole page asked for in another language than
  the chosen one (`NativeLanguage::chosen()`: profile, then cookie) to the same page in the chosen one - stale tabs, Back,
  pull-to-refresh, links from elsewhere. Frames, Live Components and scripts' requests are answered as asked. A guest who
  never chose is never redirected.
- **The other tabs** load their page again when shown (`assets/native_language.js`, `<meta name="msp-language">` against
  localStorage). Not through `auth-state`: it skips the tab that reported and knows no guests.
- **Nothing typed is lost**: a page with a touched field, one of the pages without pull-to-refresh, a clock
  or a live page (`native_keeps_page()`), is not reloaded; the sheet then only closes (`keep` → `/resume_historical_location`) and that
  page keeps its old language until the player leaves it.

**The app's own texts follow too** (Jan, 2026-12-15: "everything should follow the app settings, not the phone"). Bridge
component `app-language` (`native_app_language_controller.js`): every page reports the chosen language, the menu's page the
moment it is saved. A page of a hidden tab does not count, as for `auth-state`; "never chosen" changes nothing, so a phone
where nobody ever chose follows the phone. The website renders it only for a shell that advertises the component.

- **iOS** (`ios/Shared/AppLanguage.swift`): kept in UserDefaults, read before the tabs are built. iOS cannot change a running
  app's language, so **every native text goes through `AppLanguage.text("key")`**, which reads the chosen `.lproj` - never
  `NSLocalizedString`, and never into a `static let`. Tab titles change in place (`refreshTitles`; safe in the bar, unlike
  images - iOS 26.1 and 27.2), each with its accessibility label: without it VoiceOver kept the old name from the second
  change on. Quick actions are set by the app (`QuickActions`), not in Info.plist: none before the first
  start. The widgets get the language through the shared Keychain group (`WidgetLanguage`) as their `\.locale`.
- **Android** (`AppLanguage.kt`): the system's per-app language (`AppCompatDelegate.setApplicationLocales`). MainActivity is
  not recreated for it (`configChanges` has `locale`): `onConfigurationChanged` gives the tabs, quick actions, notification
  channels and widgets the new texts. Before Android 13 only the activity follows by itself - anything else reads its texts
  through `AppLanguage.context()` (what AppCompat holds in memory first: it writes the stored language later), and a
  later configuration change (dark mode, folding) writes the phone's language over the choice: `AppLanguage.keep()` puts it back.
  Widgets are
  keyed by the language in their state: a running Glance session skips the texts otherwise. The bundle keeps every language on the phone (`language { enableSplit = false }`): Play
  installs only the phone's own otherwise, and a build on a desk never shows it.
- **Still the phone's**: iOS's own texts (Back, Cancel, the edit menu) until the app's next start (`AppleLanguages`). Not
  checked: the permission prompts, and the widget gallery on every iOS version.

Tests: `NativeLanguageTest`, `NativeLanguageScriptTest`, `AppLanguageTests` (iOS), `AppLanguageTest` (Android). Walked 2026-12-15 on iOS 26.1 and 27.2
(simulator): switch, all tabs, relaunch, quick actions, four switches in one run; signed in and a placed Community widget on
26.1. iOS 17.5 and 18.6 (simulators on GitHub's Mac, guest): tabs through
repeated switches, killed about a second after a choice and started again. Walked 2026-12-16 on Android 16 and 12 (emulator, guest): switch, all tabs, the same
activity, restart, quick actions, the offline screen, dark mode switched in front and behind and the language changed after it, the search screen, a placed "Puzzlers I follow" through repeated switches, Quick add on
Android 16. Android 14: signed in, a guest's choice kept through the sign-in. The bundle of build 1473, installed with
bundletool on an English Android 16: tabs and all notification channels in Japanese. Not walked: a download from Google Play itself.

## Back after a deploy (the frozen Me tab, 2026-12-13)

Jan's iPhone (build 1323): the Me tab stuck - no tap, no scroll, the top bar's buttons and a re-tap dead, the other tabs
fine, a tile grey as if pressed. What stood there was **Hotwire's screenshot of the page**, without a web view under it.

**Cause** (Hotwire iOS 1.3.1, upstream #218, fix open in PR #270): Back starts the revealed page's visit while the page
being left is still Hotwire's "topmost" one (until the transition ends). When Turbo gives that visit up before, Hotwire
reloads the topmost page - the one just left, into a screen that is going away. The revealed page keeps its screenshot for
good: a tab switch does not ask again, and the stuck-screen watchdog had ended with the page's first render. Turbo gives a
visit up when
- the answer names other `data-turbo-track="reload"` files than the document: **the first Back after any deploy that
  changed the build** (every page without a kept copy), or Back from a page with files of its own (online
  competition pages, live results) - no deploy needed;
- the site cannot be reached (offline, a dropped connection): Hotwire asks once more and reloads the same wrong page.

On production: the deploy of 01:50 UTC, then `/native/en/you` (Back from Import) followed by a cold load of `/en/import`
at 01:51:00; the same again with the profile at 02:09:44 after the deploy of 02:00. **Android is not affected**: its
`Session.pageInvalidated()` reloads the visit that runs.

**Fix, two layers** (`ios/MySpeedPuzzling/RevealedPage.swift`, no fork; iOS builds from 2026-12-13 on):
1. `TurboMessageHandler` sits between Turbo's messages and Hotwire (the content controller of FrameGuard.swift): an
   invalidated page during a transition loads the **revealed** page; a failed request is handed on once the transition is
   over, when Hotwire's own retry and error screen hit the right page. Outside a transition nothing changes.
2. `LostPage`, the safety net for any cause: a web screen in front without the web view for 1.5 s loads its page again
   (at most 3 times) and sends the Sentry warning `Screen lost its page` - such a report means a cause layer 1 does not
   know. It asks only after a screen appeared or lost the web view.

**A page under the one iOS ended** (from 1.6.0; 12 of 18 such reports of 1.4.0): iOS ends a tab's web process while the
app is away, and on the return Hotwire makes a new session for the tab (`Navigator.recreateWebView`) but gives it only the top
page. The pages below kept the old session: shown by Back, or by Me going back to its menu, they started no visit and stood
as a picture until layer 2 loaded them 1.5 s later. Now such a page gets its tab's (or sheet's) live session before Hotwire hears that it
appears (`RevealedPage.reattach`), and Hotwire loads it as for any Back. Two cases need a word more:
- the top page was loaded again in a hidden tab and went before anybody saw it (a tap on Me from another tab): the new session
  has shown no page yet and Hotwire starts no visit, so the app starts it;
- a pop to the first page leaves Hotwire's "shown by its tab" on it (`appearReason`), with which it tells the session nothing:
  such a page now counts as shown by Back.

Only a page that lost its session and has no web view: one that is there is never loaded over, it may hold typed words. Words typed on a
page below before iOS ended the process are gone with it, as before, unless the page keeps a draft. The page loaded anew says itself whether
Back has to ask (`leave-guard`). Tested through Hotwire's own session (`RevealedPageTests`) and walked on a
simulator (2027-01-01): Back, the swipe (also let go half way), two pages deep, Me hidden and in front, a sheet, typed words. Android was
not looked at for this.

**To see the fault on a simulator** (two walks before had not): a page that ends while the app is suspended is not enough, WebKit tells it just
before the return and Hotwire only reloads. The session is replaced when the page of a *hidden* tab ends while the app is in use
(`WebProcessWatch` `whenShown` tells Hotwire nothing) and the app then leaves and comes back - likely the everyday case - or when the page ends
just as the app comes back. Log category `LostPage`, no Xcode and no UI test attached.

The stuck-screen watchdog now also counts a page's later loads (crash-reporting.md). **Upgrading Hotwire**: with #270
released, layer 1 can go (`RevealedPageTests` fails when the messages are renamed); #278's `dismiss` change needs its own
pop-to-root fix, in the same PR.

Walked on iOS 27.2 (`BackAfterDeployTests` through `ios/ci/deploy_probe_proxy.py`, which fakes a deploy and an outage): Back
button, swipe back, a cancelled swipe, the tab re-tapped, the site down, a page with its own files. Before: the Back
button, the swipe and the outage froze (page with its own files: with both layers off). After: 6 of 6, and the same with
layer 2 alone.

## No endless loading (2026-12-15)

A connection that is there but never answers left the loading logo on screen: over 3 minutes for a page opened from a
link on both platforms and for Android's start, 60-75 s for the start on iOS (measured with a proxy that takes every request
and answers none). Now it ends in the error screen with Try again.

- **A page opened inside the apps** (a Turbo visit; Turbo's fetches have no time limit): `assets/native_visit_limit.js`,
  website code, so it works in every installed version. 12 s without the first byte of an answer, 40 s for the whole page
  once the server answers, only time with the page visible. Then the request is cancelled (a late answer changes nothing)
  and the visit fails: as Turbo's timeout (-1), or as a slow server (599, next entry). Only a visit's own GET: never a form or a
  frame, and never a refresh of the page on screen (the app back after 15 minutes, a saved edit): that one hangs unseen, a failure would put
  the error screen over a good page with what was typed into it. The same page at another address (a filter or
  tab that is a link or a `Turbo.visit`, not a submitted form) has the limit: the shells open it as a new screen, so the
  old page is off the screen with the tap.
  **Why 12 s**: 7 days of "Navigation timing" in December 2026, ~14,800 visits: 99.9 % had their page within 3.8 s, one took
  longer than 12 s (loads that never end are not in that data).
- **A slow server is said at once** (2027-01-02). -1 makes both shells ask for the same page again before they show anything:
  Hotwire Android looks for a redirect with a whole GET (up to 30 s, its answer is thrown away), iOS asks too (8 s) and then
  loads the page once more (15 s). Right when the web view's connection is dead; with a server that is only slow it was half a
  minute of the logo more and two or three heavy requests more per tap. So a visit without an answer for 8 s (plus a random
  0-1.5 s, not everybody at once) asks our smallest address once (`/-/health-check/liveness`: no database, never cached, no
  cookies, 3 s at most). If that answers and the page's headers are still missing at 12 s, the visit fails with **599**:
  Hotwire passes any status above 0 straight on (`visitRequestFailedWithStatusCode` in both `turbo.js`, Android 1.4.1, iOS
  1.3.1), and every installed shell shows its server error ("Something went wrong") with Try again - no second request, no
  check for the site's protection (only 401, 403 and a page without Turbo), nothing of "offline". No answer, an error or a
  page of the edge's: -1 as before.
  - The price in versions before 1.6.0: their server error does not load the page by itself later, the player taps Try again.
  - **Forms**: a save is never cut off, however long it takes. The browser follows its redirect inside the same request and the
    page comes along with the visit. When Android lost that text ("The answer stays in the page") the page is asked for with a
    GET: a page opened within 10 s after a form was sent, in any web view of the app, fails with -1 as before, because "our
    server had a problem" right after a save makes people save twice. A script that saves by itself and then opens a page says so
    with `rememberSave()` (puzzle chess, a store purchase, event photos). Try again is always a plain load of the page's address.
  - **Something readable on screen** keeps -1 too, because iOS puts its error screen over it: a preview of Turbo's (our app pages
    allow none: `no-preview`, `no-cache`) and Back without a kept copy, where the apps show their picture of the page. Back to
    a kept copy asks for nothing.
  - Once the headers are there only the 40 s count, whatever the question said; a body that stops is a broken line (-1).
- **A web view's first page on iOS** (the start, a tab, a sheet, a reload): `LoadLimit.silence`, 15 s without any data
  (WebKit's own is 60 s), set in `MspWebView.load`. It starts again with every piece of data, so it is no limit for a slow page.
- **iOS after a failed visit** (-1): Hotwire asks for the page itself (`LoadLimit.check`, 8 s instead of 30 s) and loads it once
  more. Kept on purpose: when only the web view's connection is dead, the page comes by itself (not one that needs sign-in:
  the check has no session, is redirected, and the error screen shows at once).
- **Measured**: iOS 26.1 simulator the start ~21 s, a page from a link 36-38 s; iOS 27.2 up to ~40 s and 40-54 s: iOS sends
  an unanswered request again (up to three in all), and on 27 each one starts the 15 s again.
- **The app's own limit** (1.1.1, `AnswerClock`): 16 s without an answer to a first page, however often iOS asks, then the
  load fails as timed out. Only seconds with the app open; a redirect starts them again, the first byte of the page ends them.
  With it 16 s and 36-38 s on both. The request's own limit stays for a page that stops coming in.
- **Android after a failed visit** (-1; Hotwire 1.4.1, read from its code): it checks for a redirect first (up to 30 s), so the
  error screen comes after about 42 s.
- **The first page on Android** (`FirstPageLimit.kt`, 1.1.0): its WebView has no limit of its own. 16 s without an answer, or
  40 s without progress once the page comes in, end the load as Hotwire ends a failed one. Every load from the start has
  it, Try again included; only time with the app open counts. A web view that never showed a page has no address and
  Hotwire's `refresh` does nothing without one, so Try again was dead: `MspWebView` answers about:blank. Walked on the
  emulator: start, Try again, pulling down, other tabs, the app left meanwhile, a server answering after 12 s.
- **Counted**: `POST /native/visit-error` with kind `no_answer` (Loki, channel `native_app`) for each visit given up, also
  when iOS then loads the page by itself; `slow_server` for one given up while our server answered the question - the shell's
  own line follows it (kind `server`, status 599). Android's first page: kind `timeout`.
- **Tests**: `NativeVisitLimitScriptTest` (real Turbo, virtual clock), `LoadLimitTests`; walks `NoEndlessLoadingTests`
  through `ios/ci/deploy_probe_proxy.py` (CI has no site and skips them): the start, a link, a late answer, Back, a form sent
  once.

## The reason on the error screen (2026-12-16)

Jan: "transparency and honesty" - the player learns what is wrong and what helps, in kind words, never blamed, and the app
never claims more than it knows. Only for failures without an answer (`ErrorKind` offline / timeout); a 404, a refusal, a
5xx and "Blocked by the site's protection" keep their screens. `LoadReason.swift`, texts `error.reason.*` in 6 languages.

The screen asks three things at once, at most 10 s each, no cookies, nothing about the player: our health address
(`/-/health-check/liveness`: no database, `no-store`), Cloudflare's own answer for our pictures' address
(`/cdn-cgi/trace`; any other path there is passed on to our server) and Apple's test page (`captive.apple.com`, counted
only when it says "Success").

| Our server | Cloudflare | Apple | Reason |
|---|---|---|---|
| nothing | nothing | nothing | offline (iOS sees no network) or connection (it sees one) |
| nothing | answers | - | server: "most likely on our side" |
| nothing | nothing | answers | unclear: our server, or a network that keeps us out |
| an error (5xx) | - | - | trouble: on our side |
| answers | - | - | page: Try again + Contact support |

Once our server answers, the page loads by itself: at once the first time, again after a minute when the
server was away meanwhile (else after two), at most 3 times in 10 minutes per address (`LoadAutoRetry`) - never a visible
loop. Not counted: the tries when the phone is online again or the tab or app is opened again ("Back online"). A page
under a sheet waits until the sheet is gone.

- **A slow server** (1.6.0, `ErrorKind` slow): the website gives a visit up with status 599 when our server answered a tiny question and
  not the page ("No endless loading"). The reason is known, so nothing is asked: the "page" screen at once, with Try again and
  Contact support. It never loads by itself, not when the phone is online again either: the server is slow as it is. The page
  has reported it (`slow_server`), the shell sends no line of its own. Versions before show their server error. Walk:
  `testAPageFromALinkOurServerIsSlowWith` (the proxy's `stuck`).
  **Try again while the server is still slow** loads the page from the start, where the website's script does not run, so the 12 s do not
  hold: 16 s and one request, then "This page didn't load" again. 1.5.0 takes 32 s and two requests (measured on the iPhone),
  because the app finds our server answering and loads the page once more by itself. That repeat rescues a web view whose
  connection is dead; after a 599 the web view has just had an answer of ours, so there the person's own try counts as it
  (`LoadAutoRetry.triedByHand`). Every other error screen keeps the repeat.
- **"page" names no culprit on purpose**: a network that lets only small answers through (the HTTP/3 fault of 2026-12-15)
  looks exactly like a fault of the page or the app.
- A Wi-Fi's sign-in page cannot answer for Cloudflare or Apple over https, so it is never "our side".
- Checks while the screen is shown and the app active: after 15, 30, then every 60 s, each ±20 % so that phones do not ask
  all at once; offline every 5 s. Try again is always there, offline too: iOS can be wrong about the network.
- Under the loading logo after 8 s: "This is taking longer than usual" (`LoadingState.slowHintDelay`, `PageLoading.SLOW_HINT_DELAY_MS`).
- Tests: `LoadReasonTests`; walks `NoEndlessLoadingTests.testTheReasonIs…` (the proxy's `hang` / `stuck`; `MSPProbeNoInternet`
  / `MSPProbeNoCloudflare` / `MSPProbeOffline` cut the simulator off, debug builds only). Not walked: a page that fails under a
  sheet (the menu does not open while a page loads, so a walk cannot make one).
- **Android** (`LoadReason.kt`, the same texts, pinned by `LoadReasonTest`): instead of Apple's page it asks the address
  Android itself uses (`connectivitycheck.gstatic.com/generate_204`, over https). It checks only in the open app with the
  page's tab in front. Hotwire leaves the error screen up while a try runs, so "Try again" looked dead for up to 17 s: a try
  now shows the loading logo (`ErrorScreen.showLoading`), for every kind of error and whoever started it (pulled down, the
  system's spinner says it). A try nothing ends (`LostTry`, 60 s seen) gives the error screen back. Walked on the emulator: the five reasons
  server, trouble, page, connection (a broken private DNS) and offline, loading by itself, Try again, double text size. Not
  walked: unclear, a sheet, the search screen.

## A page iOS ended (the blank white tabs, 2026-12-15)

A player opened Me and got a white page, then the same on every tab but Home; leaving the app and coming back brought them
all. Not the connection: iOS had ended the web content processes of the three tabs loaded in the background (Tab preload),
and Hotwire iOS 1.3.1 loads an ended page again through its session's `topmostVisitable`, which only a screen that
appeared once has. A preloaded tab nobody opened has none - `Session.reload()` and the check on return to the foreground
both skip it. Opening it starts no visit (the tab has its page), so the web view stayed dead; having appeared, it was
found on the next return from outside the app. 1.0.0 and the first 1.1.0 build (1366) have it.

- **The fix** (`EndedPage` in WebProcessWatch.swift): the web view remembers that its process ended until anything loads in
  it (`MspWebView.hasEnded`); a screen that appears with such a web view loads its page from the start
  (`MspWebViewController.loadEndedPage`), with the normal loading state, error screen and watchdog. Not over an error
  screen (it loads by itself). One load per appearance, nothing while the tab is hidden: iOS has just asked for the memory.
- **Checked** (simulator, iOS 26.1): tabs never opened, ended in the background or in front, came back white without the
  fix and show their page with it; tabs opened before load again by Hotwire itself. The ☰ sheet opened again after its
  process ended shows its page too (walked with the fix only). `EndedTabsWalkTests` with `ios/ci/end_web_processes.sh`; `EndedPageTests` pins
  the gap in `Session.reload()`. CI has no site and skips the walk: run it after a change here or a Hotwire update.
- **A tap on the top bar meanwhile** (1.1.1): the bar's buttons stay while the ended page loads again, but there is no page
  to answer them - a tap on ☰ was lost. `NavButtonComponent` keeps the last one (`WaitingTap`) and makes it when the next
  page connects: within 30 s and only with the page still in front, also when
  the first try ended in the error screen and the page then came by itself. Not for a reload of a living page, which answers itself.
- **Android** has no such hole (emulator, the same three cases): Hotwire replaces every tab's session when the renderer is
  gone, opened or not.
- **Not covered**: a process that ends while a hidden tab's cold load still runs (after the launch, a tab starting over) -
  Hotwire's `ColdBootVisit` does not hear it and WebKit is left to load the page again. The watchdog reports such a tab 30 s after it was opened.

### A page that keeps ending (iOS, 2026-12-17)

The Puzzled story on iPhones with 4 GB (docs/features/puzzled-2026.md "The intro's background"): all web views of the app draw
through one WebKit graphics process. When it dies three times within 30 s, WebKit ends **every** page of the app. Hotwire
iOS 1.3.1 then loaded all of them again at once, without a limit - the story died again, and so on every second or two. Safari
gives up at the second time; now the app does too (`EndedPage.recovery`, asked by `MspWebView` before Hotwire hears of it):

| The ended page | Who brings it back |
|---|---|
| In front, the first time | Hotwire, at once (as before) |
| In front, the same address again within 30 s (`EndedPageLoop`) | The error screen `error.ended.*`; Try again loads it and allows one load by itself again. Visit-error beacon kind `ended` |
| Hidden: another tab, under a full-screen modal, a closed sheet | Nobody until its screen is shown, then `loadEndedPage` (above) |
| Under a sheet (still in the window) | Hotwire, at once: nothing tells the page when the sheet is gone |
| The app in the background | Hotwire, on the return (as before) |

Walked in the simulator (iOS 27.2) by ending the graphics process three times, twice over, with a story without its own guard; and
`EndedTabsWalkTests` (the page in front twice in a row; hidden tabs opened before and never opened). With the story's own guard
both show, one after the other: calm story, this error screen, Try again, the story's plain page, its Try again, calm story. Android is unchanged: no such loop was seen there.

## The card (step 1 of the menu "the page slides aside", 2026-12-28)

Everything of the app - top bar, page, tab bar - lies on one view, the **card**, so that a menu can come under it and the whole
app moves aside as one piece. Today nothing lies under it and nothing moves: a player sees no difference.

- **iPhone:** the window's root is `RootController`, the tab bar controller is its child. Two views lie between them: `card` is
  moved and carries the shadow, `clip` cuts the corners (one view cannot do both). At rest neither does anything. The content is
  moved, never resized: its insets and the page's height stay. Tried in a throwaway build on iOS 26.1 and 27.2: the glass of
  both bars survives the movement with corners and shadow.
- **What asks the window for the screen in front has to look through the container**, and gets no error if it does not:
  `MspWebViewController.isInFront` (stuck pages, ended pages, waiting taps on bar buttons) and `PurchaseIntentRouter`, which gets the
  tab bar controller from the scene like `PushNotifications` and `RevealedPage`. New code never takes the window's
  `rootViewController` for the tab bar. A sheet is presented by the container now; `tabBarController.presentedViewController` still
  names it (UIKit answers for the ancestors too). Pinned by `RootControllerTests`.

## Tab bar (Jan's pick 2026-12-03, proposal C)

Jan: "i like coral disc and i like own user avatar". Research and mockups (outside the repo): the tab bar research
page (proposals A/B/C, contrast table, locale check). Both bars stay the platforms' own components; only images,
colours and the Android item background change. Five labelled tabs as before; behaviour (re-tap resets, the Add
tab's fresh form, predictive back, tab reset after sign-in/out) is untouched.

- **Icons**: Phosphor (`@phosphor-icons/core` 2.1.1, MIT) - house, users, user-circle (a guest's Profile); outline
  (regular) when idle, fill when selected. **Puzzles** (Jan 2026-12-06, F22b - replaced Phosphor's puzzle-piece; he
  compared 14 candidates): **iOS = Apple's SF Symbol `puzzlepiece` / `puzzlepiece.fill`** (card B - the system's own
  piece, the native look on iPhone), **Android and the website = Lucide's `puzzle`** (card E, lucide-static 1.88.0,
  ISC). The split is forced: Apple's SF Symbols licence allows the symbols only in apps for Apple platforms, so
  Android and the web cannot use them; Lucide is the closest freely licensed piece, and the website and Android share
  it so the piece looks the same everywhere outside iOS. Lucide draws lines of 2 in its 24 box; ours are 1.5 (Android
  vectors, the website's `templates/_puzzle_icon.html.twig`) - Phosphor regular's and Bootstrap Icons' weight, so the
  piece is not heavier than its neighbours; selected on Android = the same path filled and stroked in the selected
  coral. iOS draws the symbol in code (`TabBar.swift` `TabSymbol`: 19 pt, medium - chosen on the simulator next to
  house/users), on the glyphs' 26.25 pt canvas with its visible bottom on the bottom edge (measured from the drawn
  pixels, so a different symbol revision still ends on the line) and widened when the piece is wider - a flattened
  bitmap like the profile picture, so the Large Content Viewer scales it (not vector). No `TabPuzzles*` image sets any
  more. The iOS widget's pieces stat keeps `puzzlepiece.fill` / `puzzlepiece.extension.fill` (SF Symbols, Apple-only
  anyway). **Add** = a brand-coral disc
  (#FE696A) with a white bold plus, an untinted image, still a normal tab with its label (VoiceOver / TalkBack, the
  lozenge / tile, re-tap to reset keep working). **Profile** of a signed-in player = their picture (the initial on
  coral until it loads), with a coral ring on its rim (1.5 line + 1 gap) when selected. Only the glyphs used are in the
  repo: `tools/store-assets/tabs/phosphor/` (seven) + `tools/store-assets/tabs/lucide/` (puzzle) + `build_tab_icons.py`,
  which writes the iOS image sets (`Assets.xcassets/Tab*`, SVG, vector data kept for the Large Content Viewer; none
  for Puzzles) and the Android vectors (`res/drawable/ic_tab_*`) - rerun it after changing a glyph, size or colour,
  never edit the outputs. The notices ship in the apps (iOS `LICENSE-phosphor.txt` in the bundle, Android
  `assets/licences/` - Phosphor MIT + Lucide ISC); the apps have no licences screen and need none for MIT/ISC. The
  website's copy of the Lucide notice: `assets/icons/lucide/`.
- **Colours**: idle #4B566B (the site's $gray-700, 7.4:1 on white), selected glyph #E5484D (3.2:1 on the iOS lozenge
  and the Android tile - graphics ≥ 3:1; brand coral would be 2.3:1), Android selected label #2B3445 on the tile
  #FFE1E1 (10.2:1), hairline #E3E9EF. **iOS selected label #C22B2F** (4.6:1 on the lozenge, AA for its 10 pt text -
  Jan 2026-12-03: darker than the icon, which stays #E5484D); with Increase Contrast the icon takes #C22B2F too. In the dark
  all of it is purple: [dark-mode.md](dark-mode.md#the-main-colour-is-purple-in-the-dark).
- **iOS** (`TabBar.swift`, `MspTabBarController.tabs` override in `AddFlow.swift`, `ProfileTabAvatar` in `TopBar.swift`):
  the system UITabBar - Liquid Glass on iOS 26+, the classic bar on 17.4-18. **Every icon ends on one line** (Jan
  2026-12-03: one icon → label gap on all five tabs, 4 pt): the bar centres each image, so each image ends exactly at
  its shape - the glyph images are 26.25 pt (Phosphor's box at 30 pt), cut so each glyph's visible bottom is the
  image's bottom edge (the Puzzles symbol is drawn the same way - `TabSymbol`); the disc (30 pt, 16 pt plus) gets empty space under it on
  a taller image, so it ends on the same line and the bigger disc rises above the glyphs instead of reaching down to
  "Add"; the picture (26 pt, its ring on the rim since 2026-12-27) fills an image as tall as the glyphs' and has the same
  size in both states - no jump. Per iOS generation (`TabIcons.Strategy`, unit-tested in `TabBarTests`):
  - 26.1+: `UITab.selectedImage` (set by name - the iOS 26.5 SDK of CI's Xcode 26.6 does not declare it) - the outline drawn grey into the image (the glass bar ignores
    `unselectedItemTintColor` and `UITabBarAppearance` item colours - seen on 26.1 and 27.2), the fill drawn in the icon
    coral #E5484D; the bar's tint is the label's #C22B2F (it colours the selected label);
  - 18.0-26.0: UITab has no selected image there - the outline in both states, tinted by the bar (the label's #C22B2F when selected; the
    classic bar of iOS 18 should grey idle icons and labels by `unselectedItemTintColor` - not seen: no iOS 17/18
    runtime on the Mac, CI's simulator is the newest);
  - 17: `UITabBarItem.selectedImage` (Hotwire passes it) - the outline tinted, the fill in the icon coral (not seen
    either).
  A picture whose download failed is tried again by a later auth-state report (every page sends one) after 1 minute,
  then 2, 4 … 16 (`ProfileTabAvatar.nextRetryDelay`). Images go into Hotwire's tabs **before** they reach the bar (`MspTabBarController.tabs` setter, called by Hotwire's
  `load()`): setting `image` / `selectedImage` of all five tabs after load pushed every label down and cut it to
  "Puz…" on the iOS 26.1 glass bar (simulator; 27.2 coped). A later picture change (`refreshProfileImage`) goes
  through the Profile tab's `UITabBarItem` on 26.1+ (shown without that, also after a cold start signed in) and
  through `UITab.image` on 18.0-26.0, as before this change. Replacing the UITabs with new ones (`setTabs`) crashed
  at launch (an assertion in `-[UITab viewController]`; the reason was not read out).
  - **Idle labels stay the system's** near-black on the glass bar (no API changes them); the mockup's grey labels
    exist only on iOS 17-18.
  - **`prominentTabIdentifier` (iOS 27) was tried and not used**: it takes Add out of the bar into its own glass
    circle at the right edge, without its label - not the mockup.
  - The tab bar does not grow with Dynamic Type (checked at the largest accessibility size); long press shows the
    Large Content Viewer (vector assets; the Puzzles symbol is a bitmap since F22b - not walked).
- **Android** (`TabBarStyle.kt`, `TabTileDrawable.kt`, `activity_main.xml`, `res/values/tab_bar.xml`, `res/drawable/tab_*`, `res/color/tab_label.xml`):
  BottomNavigationView, **64 dp** (Material 3 Expressive's short bar; 80 dp until 2026-12-09, when a tester - 80 % Android
  for 20 years - found it taller than NYT Games, Spotify and others, and Jan asked for the industry's compact size), white with a 1 dp hairline (no Material You lilac, no elevation). Material's active
  indicator (a pill around the icon only) is off; the items' background (`TabTileDrawable`, set in code) = a ripple
  around a tile with 20 dp corners in #FFE1E1 behind icon and label when checked: 71 x 52 dp, centred, but never wider
  than its item minus half a dp each side (a phone under ~355 dp has items under 72 dp; at 320 dp the tile is 63 dp - walked; there "Communauté" is cut to
  "Communa…" by Material, the only label that does not fit). Labels 11 sp medium in both states (no bold jump), dark on the tile. Icons in a 28 dp slot
  (`itemIconSize`; 34 dp until 2026-12-09) and **every icon ends on its bottom edge** (Jan 2026-12-03, as on iOS): the disc fills it (28 dp,
  16 dp plus), the glyphs (24 dp box, unchanged) are drawn so their visible bottom is the slot's bottom, the picture (22 dp, ring
  28 dp) has its ring end there; colours are baked into the drawables
  (`ic_tab_<tab>.xml` = a selector checked → fill, else outline; `itemIconTintList = null`), so the picture needs no
  per-item tint hack any more. `android:minHeight` 64 dp (Material's style says 80), `itemPaddingTop` 8 dp / `itemPaddingBottom` 15 dp (10 / 23 in the
  80 dp bar) leave the same small gap from every icon to its
  label (before: 19 dp under the glyphs, 9.5 under the disc, 12 under the ring - measured on the emulator), the disc
  2 dp inside the tile's top when Add is selected. Hotwire's controller, the menu ids and the reselect listener are untouched.
- **Light only**, as the whole app (WP12): no `values-night` (it would resolve on a dark-mode phone and paint a dark
  bar around the light page). A dark-mode phone shows the same light bar (walked on both). The dark look is planned
  for 1.4.0: [dark-mode.md](dark-mode.md).
- **Locales and narrow phones**: all 6 locales' labels fit an iPhone SE / 17 and a 360 dp Android
  ("Communauté", "Hinzufügen", "コミュニティ", "プロフィール" are the longest - edge to edge on the 360 dp tile). At 200 % font
  size the Android labels keep their size (Material 1.12's bar does not scale them - unchanged by this work; the
  page text does grow), so they still fit; iOS's bar does not grow either (Large Content Viewer instead).

## Tab bar look (Jan's picks 2026-12-15 "2A" and 2026-12-27 "b")

**Why there are two looks.** A player wrote that the bar and its active-tab marker are hard to see for people with impaired
sight. Measured: the glass bar's grey marker has 1.1-1.2:1 against the bar (graphics need 3:1); over a busy picture the
selected label fell to 3.1:1 (text needs 4.5:1). Since 1.1.0 everybody had a white plate at 85 % behind the glass and a hard
coral border. On 2026-12-27 Jan found that too much was given up for it (the grey, hardly any glass left), and iOS knows
who needs it. So `TabBarLook` (in `TabBarContrast.swift`) has:

| | Plate behind the glass | Marker | Line | Who |
|---|---|---|---|---|
| `soft` | white 65 % | #FFEDED, the site's `$primary-tint` | 1 pt #F2A19E | everybody |
| `strong` | white 85 % | the system's grey | 2 pt #C22B2F | Increase Contrast or Reduce Transparency is on |

A change of either setting reaches the running app at once (`darkerSystemColorsStatusDidChangeNotification`,
`reduceTransparencyStatusDidChangeNotification`). In both looks the picture on Me has its coral ring: it has no filled form,
so without the ring only colour would say that Me is selected.

Lowest contrast over a white list, a colourful picture, a dark photo and black, on 26.1 and 27.2, read from simulator
pictures (the system draws the label a little darker than its #C22B2F):

| | Needed | `soft` | Everybody's look 1.1.0-1.3.0 | The system's glass without a plate |
|---|---|---|---|---|
| Selected label | 4.5 | 5.2 | 4.6 | 1.7 |
| Selected icon | 3 | 3.5 | 2.3 | 1.2 |
| Idle icon | 3 | 3.3 | 5.4 | 2.0 |
| Line against the bar, over the colourful picture | - | 1.7 | 5.3 | - |

With Increase Contrast on, the strong look's label has 6.4:1 and its icon 3.3:1 at least. The soft marker is opaque: what
lies under the bar changes neither the label nor the icon on it. **65 % is the lowest plate**: at 60 % the idle icons have 2.9:1
over black on 26.1. The soft marker itself has 1.0-1.1:1 against a light bar and its line 1.7-2.0:1, so the selected tab is also told by
the filled icon or the ring (3.5:1), never by the marker alone.

How it is made, iOS 26+ (the classic bar of iOS 17-18 is solid and has no marker - unchanged):
- Our own views, because the glass bar ignores `UITabBarAppearance`'s background, `selectionIndicatorTintColor`,
  `selectionIndicatorImage` and `isTranslucent` (26.1 and 27.2; `isTranslucent = false` only ends the page above the bar).
- They find their place by what the bar shows - its buttons (`UIControl`) and the view that covers the selected one - never
  by a private class's name. A bar built differently gets neither: the system's look. `TabBarTests` checks it on a real
  `UITabBarController`, so a new iOS on CI shows it.
- **One place**: `TabBarContrast` needs a `UITabBar` and the selected index, nothing of the controller around it, so the
  bar can move into another container. `MspTabBarController` only calls `update` after its layout.
- **The line is a subview of the system's marker**: it fades, travels and returns with the glass on a tap and under a
  sliding finger, no animation of ours (filmed on both).
- **The marker's colour lies inside the marker's glass**, under the icon and the label the glass shows. Beside the glass it
  is lost: iOS 27.2 puts a new grey view directly under the glass after every tap, on top of ours - right in a still
  picture, grey after the first tap (filmed). A view over the glass covers icon and label.
- **The plate lies behind the glass, at the bar's bottom.** Inside the glass view the marker looks past the plate and turns
  black over dark content (tried). The price: under a pressing finger the glass grows a few points past the plate.
- **Buttons and marker are kept light** (`overrideUserInterfaceStyle`): iOS 26.1 turns the bar's inside dark over dark
  content whatever lies between - white labels on the white plate. Setting it on the bar itself does not reach them.
- **Known on 26.1, not on 27.2**: in the first one to three frames of a tap (60 a second) the marker's sides run to a slight point, in the
  strong look as in the soft one (there since 1.1.0; a dark line shows it more). Tried without success: UIKit's capsule corner
  (`cornerConfiguration`) and giving the corner the spring of the marker's size.
- **Known on 26.1 with Reduce Motion, not on 27.2**: when the page under the bar jumps from dark to white while the marker
  travels, the marker is clear for up to four frames before its coral is back. Without Reduce Motion the page fades over and the
  coral stays; over pages that stay white too. A second fill behind the marker's glass did not help (filmed).
- **The picture on Me ends on the glyphs' line** ("Tab bar" above): its ring is drawn on its rim, not around it, so the image is
  as tall as the glyphs' and needs no room kept free (before, the idle picture ended 3 pt higher than the other icons).

Seen on 26.1 and 27.2 simulators: both looks over four pages, both settings switched on and off while the app runs, taps, a
press and a sliding finger filmed; signed in through all five tabs, with a sheet, the keyboard over a page and over a form, the
search and back, the largest text, Reduce Motion, Increase Contrast. `TabBarContrastWalkTests` reads the line from screenshots
against a running site. Not seen: a real iPhone, VoiceOver's own voice.

Android's tile behind the selected tab is as faint (1.2:1, but a white bar and a dark label): docs/TODO.md, on its own. Jan
likes it as it is (2026-12-27).

## WP13 - No dead taps

- **System browser** for what a WebView cannot show: `NativePathConfiguration::EXTERNAL_ROUTES` (displays, embeds,
  print sheets, the analytics studio, asset recovery), `DOWNLOAD_ROUTES` (exports, CSVs, result and XP card images),
  `DOWNLOAD_QUERIES` (`online_accuracy?format=csv`) get `open_externally: true`; the shells' route decision handler
  (iOS `SystemBrowser.swift`, Android `SystemBrowser.kt`, registered first, then Hotwire's three) opens them in Safari /
  the default browser (Android with the browser selector, so a later App Link never sends it back into the app).
  `NativeNoDeadTapsTest` fails when a controller answers a file or renders a Turbo-less layout and is not listed.
- **One-time ticket** for a signed-in player (V1-PLAN §7 #7): the shell first posts the URL with the WebView's cookies
  to `POST /native/browser-ticket` (`NativeBrowserTicketController`; app user agent + `X-MSP-Native: 1`; keeps the
  player's language; 60 per 15 min per account); a player gets `/native/browser/t/<ticket>` (`NativeBrowserTicketStore`:
  cache, sha256 key, single use, 60 seconds, bound to that URL), a guest - and anyone for a public page
  (`NativeBrowserTargets::SESSIONLESS_ROUTES`: displays, embeds, asset recovery, the result and XP images) - the URL
  itself, so its address stays usable. The browser redeems it on the stateless firewall `native_browser`
  (`NativeBrowserTicketOpenController`, a real GET only - a HEAD would burn it): it acts as the ticket's player for one
  sub-request; the browser is never signed in. A used ticket answers 410 with a short page in the browser's language.
  Pages that need more requests after loading (the analytics studio) ask for a sign-in in the browser. A listed route
  protects itself (`#[IsGranted]`, voters - the sub-request skips `access_control`) and must not stream its body.
- **`system-browser` component**: no messages - its presence tells the site that the shell has the handler. The live
  entry page then offers "Open in the browser for offline use" (E S8): `/native/browser/open?to=<page>`
  (`NativeBrowserOpenController`, a `ReturnUrl`-validated redirect, opened outside the app) - the referee signs in in the browser once and gets the
  service worker's offline copy there.
- **Share**: `share` component - a link (share profile, the profile button) or the result image (downloaded from a path
  of this site only) in the native share sheet; Android's WebView has no `navigator.share`, so the result-image button
  was hidden there. `share_link_controller.js` / `share_image_controller.js` use it when the shell has it, else the web.
  Every link share of the site goes through `_share_link_button.html.twig` (profile, result, puzzle, event / series,
  the players' list pages, galleries - [sharing.md](../sharing.md)); in the Android app its icon is Android's own share
  glyph (`bi-share`), elsewhere the box with an arrow.
- **The add flow** (Jan 2026-12-02: re-tapping the Add tab ALWAYS gives a fresh form, its root - since F11 a re-tap
  on the root form scrolls instead, "Tab re-tap"; the recap never becomes the tab's root nor stacks). Path properties `form_result` (`added_time_recap`, `added_tracking_recap`) and
  `add_form` (`puzzle_add`), handled by `AddFlow.swift` / `AddFlow.kt` (route decision handler after the system
  browser's):
  - a result page replaces a pushed form (Back from it → the puzzle page, never the emptied form); over the tab's
    root form (the Add tab) it is pushed, so the root stays a form;
  - the form opened inside the Add tab (the recap's "Add new time") goes back to the tab's root form, loaded fresh (a
    form for one puzzle goes on top of it) - no form → result → form stack; elsewhere a form opened from a result page
    replaces the result;
  - re-tapping the Add tab goes back to its root form and loads it fresh (iOS `MspTabBarController`: `clearAll`;
    Android the reselect listener in `MainActivity`); on the root form itself it scrolls to the top since F11 ("Tab
    re-tap"); other tabs pop to their root as before. Never a replace of the visible tab's root and never `Navigator.reset()` there: in Hotwire Android 1.4.1
    both leave the visible tab blank (seen on the emulator).
  The add form and its handlers are unchanged. Shells without the properties (1.0.0) push the recap over the form, as
  before.
  - **iOS: `add_form` is on the blank form only** (`blankPatternsFor`, 2026-12-16; Android has it on the form of one puzzle too). For
    a form of one puzzle (`/en/puzzle-add/{id}`: search → puzzle → Add time inside the Add tab, or a result page's "the
    same puzzle") `AddFlow.swift` called `clearAll` (which loads the root) and routed the form in the same moment. The
    two loads collided, and that puzzle's form stayed as the tab's first screen: no Back, and a re-tap only scrolled,
    because the URL counted as the root form - until the app was closed. Now the form is pushed like any page (Back leads
    to where it was opened), and a first screen that is not the blank form starts the tab over on a re-tap. Served by the
    website, so installed builds get it at their next start. The price: result → same puzzle → result stacks in the Add
    tab. A proper sequence in the shell (push once the root has loaded) needs a new property name.
  - **Android: not on a form that only its query fills in** (`?competition=`, `?series=`, `?team=`, `?box_with=`, `?mode=collection`;
    2027-01-01). `AddFlow.kt` empties the Add tab and then puts back only a form of one puzzle (`isForOnePuzzle`), so these opened as the
    blank form: "Add the next puzzle" after a box, "Add puzzle" of a collection, "Add my time" of an event. Now they are pushed like
    any page, as on the iPhone. Served by the website, so installed builds get it at their next start. The same price: Back from the
    second result leads to the first one.

## WP17 - Haptics

`haptic` component (iOS `HapticComponent.swift`: notification / impact / selection generators; Android
`HapticComponent.kt`: the view's haptic feedback, CONFIRM / REJECT from Android 11, no VIBRATE permission). Web:
`assets/haptics.js` `haptic(kind)` - only for a shell with the component, the web is untouched. Used on the recap
after a saved time (`native_haptic_controller.js`, rendered for such a shell only - the add form is unchanged), the
scanner's read / duplicate / unknown / invalid (instead of `navigator.vibrate`, which iOS lacks), and the stopwatch's
start, pause and resume.

## Path configuration file (2026-12-15)

`/native/path-configuration/{ios,android}_v1.json` and `/.well-known/apple-app-site-association` are built from the
router (`NativePathConfiguration`, `NativeAppLinks`). On production they took 207-322 ms at the median. Two costs, measured
locally in production mode (FrankenPHP workers, no debug, 2026-12-15):

- the first `getRouteCollection()` of every PHP worker: ~340-380 ms (it parses the attributes of every controller, 3,387
  routes; the compiled routes a request normally uses do not hold it) and 14 MB kept in that worker. Workers start
  again after 500 requests, so a few hundred calls a day probably mostly met one that had not loaded it yet (inferred: the
  production medians are close to this cold cost);
- matching every route against every rule: ~65-75 ms per path configuration on each request, also in a warm worker.

`NativeConfigurationCache` keeps all three answers in one PHP file, `native_configuration.php`, in the build directory next
to the router's compiled routes. `cache:clear` writes it while the image is built (an optional cache warmer); without it
the first request does.

| local, time to first byte | before | after |
|---|---|---|
| path configuration, worker's first request | 395-435 ms | 14-16 ms the first time in a container (the file is compiled), then ~2 ms |
| path configuration, warm worker | 58-89 ms | ~2 ms |
| association file, first / warm | 317 ms / 3.5-5 ms | 4 ms / ~2 ms |

- **Never stale across deploys**: the file is part of the image and `var/` is no volume, so old and new containers running
  side by side each read their own. No shared cache, no key, no lifetime. A new release = a new image = a new file.
- **Only the platform changes the answer**: both classes read the routes and constants, nothing of the request, the player,
  a setting or the clock (Symfony refuses environment variables in routes). Keep it so: anything else in there would freeze
  at image build time.
- **Dev and tests** (debug on) keep nothing: every request builds afresh, a changed route shows at once.
- HTTP headers and the JSON are unchanged, byte for byte. Tests: `NativeConfigurationCacheTest`.

## Night 2026-12-04 - Android native feel and robustness

From the night reviews R2 (Android native feel) and R3 (architecture). Android shell only, no server change. Tested:
JVM unit tests per decision, the emulator (API 36) against a local server, before/after screenshots pixel-sampled.

| Item | What changed | Where |
|---|---|---|
| R2-1 white surfaces | `MspTheme` sets `colorBackground`, `windowBackground`, `colorSurface*` (Bright, ContainerLowest..Highest) to white and `elevationOverlayEnabled=false` - Material 3's lilac `#FEF7FF` was on the status bar, top bar, blank and error screens, sheets and dialogs, and its coral surface tint made the sign-in sheet pink. A 1 dp hairline (`msp_tab_hairline`, as on the tab bar) under the top bar, drawn as the `AppBarLayout`'s foreground. The splash ground (generated by `build_splash.py`) stayed `#F6F1FB` then; white `#FFFFFF` on iOS and Android since Jan's call of 2026-12-04 (`LIGHT_GROUND`) | `themes.xml`, `top_bar_hairline.xml`, `MspWebFragment.onViewCreated` (the hairline gave way to the Material 3 lift - "Glass top bar", F14) |
| R2-11 channels | Importance per category (`PushNotifications.importance`), descriptions = the settings page's help texts (6 locales), coral accent (`setColor` + manifest `default_notification_color`). **Ids unchanged**: the server names the channel per push (`channel_id`) and FCM puts an unknown id into the manifest's default channel. Android lowers an existing channel's importance on `createNotificationChannels` itself as long as the player has not changed that channel - verified on the emulator: the 1.0 build's all-high channels became 3/3/2 after installing this build over it. A channel a tester changed by hand keeps the tester's choice | `PushNotifications.kt`, `MspMessagingService.kt` |
| R2-3 splash | On a launch the system splash stays until any tab's first page loaded its HTML (`onColdBootPageCompleted` - Turbo reports the render itself only after two `requestAnimationFrame`s, which a held splash may starve), rendered, completed or failed (its error screen is the answer), never longer than 2.5 s (`FirstPaint`); not on a recreation (no splash shows then). Before, an empty screen with a bare top bar followed it. Seen on the emulator: released by an error page and by the cap; release by a page load not observed (the local servers answered slower than the cap) | `FirstPaint.kt`, `MainActivity.onCreate` |
| R2-2 top-bar actions | A new full-screen view starts with its tab's last actions (`NavBarPrefill`; the logo too on a tab's first screen), so Search / Messages / Bell / ☰ and badges no longer vanish and pop in on every push, Back and modal close. The page's `connect` keeps the items when its actions are the same (counts aside - the badges redraw from `NavBadgeStore`), else replaces them; a tap made before `connect` is replayed then (a `tab` button works at once). An error screen or a page that sends no `connect` within 1.5 s of its visit drops them; a sign-in/out forgets every tab's list. Never sheets, never older layouts (avatar, search field) | `NavBarPrefill.kt`, `NavButtonComponent.show` |
| R3-6 push intents | The `OPEN_PUSH` filter moved from the exported `MainActivity` to the non-exported alias `.PushOpen`; `openPush` reads `path`/`tab` only from an intent whose component is that alias and never opens `logout`, `app-logout`, `login-link` or `native` (decoded, `..` resolved). FCM's tap intent (action + our package, sent as this app) and our foreground notification reach the alias; `am start` from the shell (= another app) gets "Permission Denial", an explicit intent to MainActivity with a `path` is ignored. Verified on the emulator: a warm and a cold (process killed) tap of an FCM-style notification and a warm tap of the foreground one opened their page. App Links untouched | `AndroidManifest.xml`, `PushNotifications.openablePath` |
| R3-2 scheme fallback | `start` may carry `schemeFallback` (the server's `begin` answer, forwarded by the page). Only an explicit `false` changes anything: a cancelled https sign-in then stays a cancel (the next tap tries https again), and a failed Auth Tab verification answers `provider_error` instead of retrying into the server's "update the app" page (a deliberate difference from R3's "keep the instant-failure latch in both modes": with the fallback off that retry can only end on the refusal page). Missing / `true` = as before (the custom scheme for the rest of the run). **Contract**: `begin` answers `schemeFallback` (boolean) and `native_social_sign_in_controller.js` passes it on in `start` only when it is a boolean - the server side of the same night (branch `night-server-robustness`); until that is deployed Android behaves as before | `SocialSignInUrls.latchesScheme`, `NativeSignIn`, `SocialSignInComponent` |
| R2-6 tab re-tap | Re-tapping the tab in front at its root scrolls the page to the top (smooth); a pushed page still pops to the root; the Add tab keeps its rule (its root form starts over) - since F11 Add's root form scrolls too ("Tab re-tap"). No reload at the top - a typed search survives | `AddFlow.reselect`, `Navigator.reselect` |
| R2-10 no heads-up for the open chat | A `messages` push about the conversation on screen is not shown while the app is resumed: matched by the conversation id of the push's thread (`conversation-<id>`), else by the same path; only the selected tab's page (`FrontPage`: updated on a completed visit, a screen's resume - Back - a tab switch and the activity's resume, cleared on pause). Unit-tested; not walked on the emulator (needs a real FCM message) | `PushNotifications.isOnScreen`, `FrontPage.kt` |
| R2-14 sheet handle | Material's `BottomSheetDragHandleView` over the middle of the sheet's top bar (the sheet keeps its height; it steps aside with the bar in landscape with the keyboard up) | `msp_fragment_web_bottom_sheet.xml` |

**Skipped**:
- R2-7 page transitions: Hotwire 1.4.1 sets view `anim` resources in its NavOptions and swaps the outgoing page for a
  screenshot (`hotwire_screenshot`) during a visit. Replacing them with Animator/Transition-based ones (needed for
  predictive back) touches that hand-off, replace visits and modals; not something to change without a device pass.
- R2-9 system photo picker: the shell would have to override Hotwire's `FileChooserDelegate` (a custom
  `WebChromeClient`), and the add form's photo fields accept `*/*` (no `accept`), so the picker would change what can
  be chosen there. The add form must never break, so this needs its own change with a full add-flow walk on both
  phones (or the server-side `accept="image/*"` variant, R2-9 option A).

**Check on a real phone**: a real FCM push tapped from the tray (background and killed); a chat message arriving while
that conversation is open (no notification) and while another one is open (notification); the splash on a cold start
over mobile data (ends with the page, not after 2.5 s); the channels of a phone that had 1.0 installed (Settings →
Notifications: marketplace / events no pop-up, catalogue silent); signed in, the pre-filled Messages / Bell badges on a
pushed screen and their hand-over to the page (walked as a guest only); a Material dialog (e.g. the WebView update
prompt) on white.

## Night 2026-12-04 - iOS native feel and robustness

From the night reviews R1 (iOS native feel) and R3 (architecture); binary only, nothing changes for the web or for
older shells. Owner decisions untouched (tab bar C, top bar v5, coral badge, light only).

- **Cold start (R1-6)** - `LaunchCover.swift`: a copy of the launch screen (LaunchBackground - white `#FFFFFF` since 2026-12-04, as
  the Android splash - + LaunchMark, centred on
  the whole screen as `UILaunchScreen` draws it) stays over the window until the first page renders
  (`MspWebViewController.visitableDidRender` posts `didRender`), then fades out in 0.2 s (none under Reduce Motion).
  It goes at once on an error screen (`visitableDidFailRequest`) and after 2.5 s at the latest. The loading spinner
  waits (0.35 s then; the A-sweep logo after 0.8 s since "Loading state and instant scroll" below, F13), so a fast page
  never flashes it. **Tab preload** (`TabPreload`): 1 s after that first render, Puzzles,
  Community and Profile start in the background, 0.6 s apart (Hotwire's own non-lazy mode, later). Their first tap shows
  a page, not a blank screen with a spinner. The Add tab stays lazy on purpose: its form should be fresh when opened, and
  the add form is never loaded behind the player's back. The cost is 3 more page loads per cold start, which server-side
  activity analytics count as views of those tab roots. `openIncoming` also waits for a tab that is still on its
  `/native/tab/*` start URL, as it did for an empty one. With tabs always loaded, a sign-in from the sheet restarted them at
  once, and Hotwire's `replace_root` (`dismiss` on the tab's navigation controller) closed the sheet with it - the
  "Set a fresh password?" page vanished. `startOtherTabsOver` now waits until no sheet is presented.
- **Glass tab bar (R1-2)** - `GlassTabBar` / `MspWebView` (TabBar.swift), `MspWebViewController`: on iOS 26+ the web
  view runs under the floating tab bar (`edgesForExtendedLayout = .bottom`), so the glass shows the page scrolling
  through it. WebKit gives a web view no inset for the bar by itself (seen: the page's last 83 pt stayed behind it, and
  `position: fixed; bottom: 0` sat under the bar), so the bar's strip (measured from the tab bar's frame) becomes the
  web view's `obscuredContentInsets.bottom` (iOS 26 API: the layout viewport ends above the bar, so fixed elements stay
  above it) and its scroll view's `contentInset.bottom` (the last row scrolls up above the bar). iOS 26.1's WebKit
  still counted the strip in `env(safe-area-inset-bottom)` (83 px on top; 27.2 does not), so `MspWebView` reports its
  safe area net of the obscured inset. Measured with a probe on both runtimes: `innerHeight` 675 and `env()` 0 at the
  top, in the middle and at the end of a long page - the same viewport the page had when it ended above the bar.
  With the keyboard up, the chat composer sits right on it (26.1 and 27.2).
  Sheets have no bar and are unchanged. iOS 17-18 keep `[]` (no runtime to check locally - real device). The top
  stays `[]`.
  Gotcha (Jan's report 2026-12-05): WebKit fills the strip under the bar with the colour of a fixed element that
  reaches the bottom of the viewport, and keeps that colour when the element only turns transparent (`opacity: 0`, with
  or without a transition; scrolling does not clear it). The search backdrop `.global-search-overlay` stays in the page,
  so closing the search left the strip grey. A full-height fixed layer that fades out also gets `visibility: hidden`
  once faded (app.scss, `html.native-app`); Bootstrap's modal backdrops are removed from the page and never stuck
  (26.1 and 27.2; Android has no strip). The strip does not follow a fade either (Jan's F12, 2026-12-05): WebKit
  takes the colour when the layer appears or hides, not from `opacity`, and a `background-color` transition is
  sampled once at its start (the strip stayed light while the page dimmed). So the search backdrop has no fade in the
  apps: it shows and hides in one step, the strip switches in the same frame on open and starts in the same frame on
  close, finishing with iOS's own short colour animation (about 0.1 s, then a soft settle). With the old 0.3 s fade
  the strip stayed dark 0.3 s after the page had cleared, then vanished at once.
  Windows from the bottom (2026-12-24): the strip was grey under a white window. WebKit (`LocalFrameView::fixedContainerEdges`)
  takes the topmost element 4 px above the bottom edge, in the middle, and walks up to the first fixed or sticky box at least
  90 % as wide as the page. A dimmed page (backdrop) and a box 90 % as high as the page (`.modal`, a tall window) **keep the
  colour that was there before**; only a smaller one gives its own. It looks only when a fixed or sticky box comes or goes.
  So a box of its own says the colour: `.bottom-edge` (base.html.twig, not in the Android app; `_window.scss`), 6 px inside the page,
  shown while a window is open: white for one from the bottom or full screen (all of them are white), the dimmed grey for a
  question, alone or over the window it dims. Pages that are a native sheet have no menu under them and no such box. Black for the photo viewer
  (`html.lg-on`), otherwise the strip stays white under a photo opened from a window. A `<dialog>` lies above the box and is
  not reached: the full-size photo of a copy has a black one of its own inside, the stage's "Leave?" question a dimmed one. What does not work (walked on 26.1 and 27.2,
  some of it white only now and then): a `::before` (WebKit takes its parent), a box of 10 px and less, `position: sticky` on
  a tall window, a shorter backdrop. While a dim comes and goes the colour follows it since 2026-12-27: "The strips and the dim".
  **Safari on the iPhone** (iOS 26 and later) fills the strip behind its bar the same way: a dark blue block stood there under a
  white window, and in the dark look under every window. So the website prints the box too, and only WebKit on the iPhone and the
  iPad shows it (`@supports`, the property `-webkit-touch-callout`). The frame-by-frame colour is the app's alone; Bootstrap dims
  the page before it shows the window, so in Safari the box is there from the dim's first moment. The site's question (`_question.html.twig`)
  has one inside: over a window the strip would stay white under the dim. A ⋯ list is a popover and lies above the page's box too, so
  `action_list.js` puts a copy into it while it is open (seen in the dark look only: under a white list Safari chose white by itself); the filters lie higher than any window, there the box is lifted above them (`_filters.scss`). The pages of online events, the Results desk and the
  participants sheet do not have it in a browser until after 28 February 2027 (`has_bottom_edge`, `BottomEdgeTest`).
- **In-chat push (R1-9)** - `PushPresentation` (PushNotifications.swift): a push of category `messages` whose path is
  the conversation on screen (`/{locale}/messages/{id}`, compared by id, any locale; the top screen of the tab in front,
  no sheet over it, the app active) shows nothing: no banner, no sound, not kept in the Notification Center (`[]`). It
  arrives in the page live. Everything else shows the banner as before.
- **Social sign-in latch (R3-2)** - `SocialSignInComponent`: `begin`'s new `schemeFallback` (passed on by
  `native_social_sign_in_controller.js` only when the server sends it) decides the run's latch. Absent or `true`: a
  cancelled https sheet switches the run to the custom scheme, as before. `false`: a cancel stays a cancel, and every
  start tries https again even after an earlier latch (the scheme would only meet the "update the app" refusal). The
  instant-failure retry (association missing) is unchanged. `NATIVE_AUTH_SCHEME_FALLBACK_IOS` can go off only once a
  build with this is the minimum iOS version.
- **Bridge messages only from the page (R3-8)** - `FrameGuard.swift`: every web view gets a
  `FrameGuardedUserContentController` (set in `makeCustomWebView`, before Hotwire's `Bridge.initialize` adds its
  handler). It wraps the `bridge` handler and drops a message from a sub-frame or from another origin than the site's
  own (scheme, host, port). `FrameGuardTests` pins that Hotwire 1.3.1 still adds `bridge` through it. Turbo's own
  `turbo` handler is not wrapped.
- **Push installation id (R3-9)** - `InstallationId.swift`: kept in the Keychain as
  `kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly` (never restored to another iPhone). The UserDefaults value is moved
  once and then deleted. Only `errSecItemNotFound` counts as absent: an unreadable Keychain (not unlocked since boot)
  never mints and stores a new id. Phones already cloned from a backup before this build keep sharing the moved id.
- **Re-tap scrolls to the top (R1-14)** - `MspTabBarController`: a tap on the tab in front, on its first screen,
  scrolls the page to the top (deeper in, UIKit pops to the first screen as before; Add starts over from a pushed page - its root form scrolls since F11, "Tab re-tap"). The logo on
  Home's own first screen does the same.
- **VoiceOver / Large Content Viewer (R1-12, R1-15)** - the unread count is already in the badged buttons' label (#555,
  `NavBadge.accessibilityLabel`). The bar's custom views (the logo, the player's picture, the badged buttons before
  iOS 26) now show the Large Content Viewer on a long press at the accessibility text sizes (`LargeContent`).
- **Destructive confirmations (R1-13)** - `ConfirmHints` (FrameGuard.swift) + `UIController`: an element with
  `data-turbo-confirm` can add `data-native-confirm-style="destructive"` and `data-native-confirm-button="<verb in
  the page's language>"`. A small main-frame script posts them on the tap, and the alert then shows that verb in red
  instead of "OK". The hint counts only for the same question within 3 s. Without the attributes the alert stays
  Cancel / OK, localized in 6 languages as before. No page sets the attributes yet (a server change, no binary needed
  then).
- **The verb on Android's questions** (from 1.4.0) - `QuestionButton.kt`, bridge component `question-button`, event `asks`
  {question, button}: a question of the page has its verb on the button ("Remove") instead of "OK", from the same attributes as
  on the iPhone. The page stands still while the box is open, so `assets/question.js` sends the word first: on the tap, or in
  `ask()`. It counts only for the same question within 3 s, else the button says OK. Colours as on the website: the verb in
  red in both looks (`mspDanger`, 5.1:1 and more), Cancel in the quiet grey. Hotwire's dialog had both in the brand's coral, 2.8:1.
- **Sheets (R1-5b)** - `MspWebViewController`: a presented sheet shows the grabber where it can be swiped away (not
  when `modal_dismiss_gesture_enabled` is false). Half height for the menu sheet (and the Community scope sheet) needs only `modal_style: medium` in
  the path configuration: Hotwire 1.3.1 applies `[.medium(), .large()]` itself.

## iOS top bar: no empty bar, no grey band, one surface on sheets (Jan's F3 + F4, 2026-12-05)

Jan on TestFlight 1.0.0 (1159): "such blinking feels like a quirky bug". iOS binary only, no server change; Android
already had both (R2-2 `NavBarPrefill.kt`, R2-1 white surfaces).

- **F3-1: the buttons vanished on a push and blinked on Back.** The page's `connect` (`button` component) fills a view
  controller's bar, and a freshly pushed one has none until its page has loaded - the bar showed only Back for as long
  as the page took. On Back the earlier screen's page connects again (a restore visit, `turbo-cache-control: no-cache`)
  and `show` threw every item away and built new ones (the logo and the glass faded in again). **Fix**:
  `NavBarPrefill.swift`, the iOS twin of Android's - a new screen of a tab's stack starts with the stack's last
  full-screen buttons (`MspWebViewController.viewWillAppear`, before the push animates; the logo only on a tab's first
  screen; never on sheets, never the older avatar / search layouts, not on a screen whose page connected while it loaded
  in the background). `connect` keeps the items when its buttons are the same (`sameBar`: counts and title aside - the
  badges redraw from `NavBadgeStore`), else replaces them, so a wrong pre-fill never sticks; the same keeps Back
  from rebuilding the bar. A tap before `connect` is replayed then (a `tab` button - the logo - works at once). An error
  screen, or no `connect` within 1.5 s of the render, drops the pre-fill; a sign-in/out forgets it (`AuthStateComponent`
  `onChange`). The items are built in one place, `NavBarItems` (NavBarPrefill.swift), for both paths.
- **F3-2 and F4: a grey band over the bar during transitions; a glass strip at the top of every sheet.** The screens
  start below the bar (`edgesForExtendedLayout` without `.top`) and the bar drew no background of its own (only
  `scrollEdgeAppearance = .init()`), so its strip showed the layer behind it - found with a colour probe (each container
  painted a loud colour): the stack's navigation controller view. A push or Back swipe dims that container: a grey
  band (rgb 207-216 on Jan's recording) over the whole bar until the transition ends. A sheet's container is the sheet's
  own glass: the page behind it blurred into the strip (F4's pink smear). **Fix**: `TopBarAppearance` (TopBar.swift):
  - **Tab stacks**: one appearance for standard, scroll-edge, compact and compact scroll-edge on every bar - a 1 px
    white image as the background, no shadow. Not `backgroundColor`: the iOS 26 bar draws any colour, even
    `.systemBackground`, a shade darker (rgb 245 next to the page's 255). A white container alone was not enough
    either - the transition dims it grey again.
  - **Sheets** (every screen of a presented stack, `MspWebViewController.viewWillAppear` / `viewDidLayoutSubviews`):
    a transparent bar in all four states, a white navigation-controller view, and a white backdrop
    (`SheetBarBackdrop`) from the sheet's top edge down to where the screen's view begins - inserted above the stack's
    transition view and below the bar, so a push inside the sheet (sign-in → Forgot password → Back) never dims it.
    Not the opaque bar: an iOS 26 sheet's bar is 16 pt taller than the layout counts (the grabber's room - measured:
    bar background 70 pt, the screen's view starts 54 pt below the sheet's top, safe-area top 16), so the page starts
    under the bar's lower part, and the opaque bar hid that strip - the menu's player card lost its top border (green
    probe, 26.1). A white container alone went grey again on the push inside the sheet (27.2).
  - The Liquid Glass buttons, the close (✕) and the system's soft edge over the page's top stay as they were - that soft
    edge tints the first ~15 pt under the bar by 1 % (rgb 252) at rest, on the main screens and sheets alike, before and
    after this change.
- **The page itself**: a push shows a blank white page (the A-sweep loading logo after 0.8 s, "Loading state" below) until the new page renders - a
  new URL has no snapshot; Back shows Hotwire's screenshot of the earlier page and then fetches it again
  (`turbo-cache-control: no-cache`, kept while Hotwire iOS is pinned to 1.3.1 - #276). Neither changed here.
- **Walked** in the simulator (iOS 26.1 and 27.2, signed in with an unread message): Puzzles → puzzle detail → Back
  (tap) → detail → Back (edge swipe): the four buttons and the badge never leave, the bar never goes grey (every frame
  of the top-left corner rgb 253 at 10 fps). A hanging page (server paused): the buttons and badge on the blank page,
  ☰ tapped meanwhile opened the menu once the page connected. Search and Messages on a pushed screen work. Signed out:
  Home → "Browse puzzles" pushes the list with Back, Search, Sign in, ☰ (no logo, no stale Messages / Bell); signed in
  again, the next push has the member's buttons. Sheets (opened from Home and Puzzles): the ☰ sheet at medium and
  large and scrolled (26.1 and 27.2), at the largest text size (27.2), and the sign-in sheet with a push to "Forgot
  password?" and Back inside it (27.2, every frame of the bar rgb 255): white from the grabber down, the page's top edge
  as before. Not walked: the error-screen and 1.5 s drops, iOS 17-18 (no runtime; the classic bar loses its hairline
  there) - docs/TODO.md. Pinned: `NavBarPrefillTests` (the pre-fill decision, `sameBar`, the items on real view
  controllers, both appearances, the sheet backdrop).

## The page's name in the bar (Jan 2026-12-28)

On an inner page the bar says where you are once the page's heading has gone under it, and is empty again when the heading is
back. This replaces "no title text anywhere in the bar" of 2 December: Jan picked `barname` a on 28 December, so that people
know where they are after a long scroll. Bridge component `page-name`, both apps; without the
name in the user agent nothing is rendered, so installed apps and the web stay as they are.

- **One event, `state`, always whole**: `{"name": "Ravensburger 1000", "gone": true}`. Sent once when the page is there and at
  every change, never answered. It is no part of `button`: a changed field there draws all buttons anew.
- **The line is the page's own upper edge**: in both apps the page begins at the bar's lower edge (iPhone: the obscured inset
  of "Glass top bar"), so an `IntersectionObserver` needs no height of the bar, and nothing listens to scrolling. Its area
  reaches far below the screen, so a heading that a jump leaves behind is noticed too.
- **Back is right at once**: the observer's first answer is the first message. It comes after Turbo has put the page to its
  place; measuring in `connect()` would say "in sight" and correct itself a moment later.
- **The name is read from the heading and from nowhere else** (`assets/page_name.js`): the first `<h1>` that can be seen, on one
  line, not cut (the app cuts it). So a private player stays masked as on the page. Labels beside the name ("Pairs", "In
  progress"), a picture's letter and words only for screen readers are left out.
- **A heading too long for the bar gets a short name** (`{% set bar_name = … %}` beside the page's blocks, mostly the words of its
  tab or menu line): "Your puzzling, explained" says "Insights". An ordinary Android phone has room for about 195 dp of
  `TitleLarge`, some 17 letters. The heading still decides when. `native_title` never reaches the bar's label. Never on a page
  whose heading is a player's name.
- **It follows a live page**: other words, a replaced heading, one that comes later. A heading that is taken away says
  `gone: false`, so no name stays behind.
- **Pages that send nothing**: a tab's first page (logo and ☰ stand there), sheets, the search screen, pages without a heading
  one can see (the result picture's editor), and until March 2027 the online events' own pages.
- **A page with a strip of its own that shows the name sends nothing either** (the puzzle page's `.compact-bar`): the strip docks
  right under the bar and has room for the whole name, and the same name twice, one above the other, helps nobody. A new strip
  like it puts its page on the list in `native/_page_name.html.twig`. Where the heading itself stays in sight (the player pages'
  small header, a chat, the participants sheet) no exception is needed: it is never gone.
- The app clears the name when a new page starts: a page that sends nothing sends no empty message either.
- The app must not let VoiceOver or TalkBack read the name twice: they have the page's `<title>` already.
- **In the apps, from 1.4.0** (`PageName.swift`, `PageName.kt`): the app keeps the address of the page that sent the name and
  drops it as soon as another page renders in the same screen. One line, cut with "…", faded in 180 ms. iPhone: in the empty
  middle of the bar (`BarMiddle`), 17 pt semibold, at once with Reduce Motion. Android: after Back, `TitleLarge`, placed again
  after the buttons whenever they are drawn. The name is kept beside the buttons, never in them, so `NavBarPrefill` draws none of
  them anew. The visible label is hidden from VoiceOver and TalkBack.
- Tests: `NativePageNameScriptTest`, `NativeChromeTest::testThePagesNameForShellsThatAdvertiseIt`.

## Glass top bar (Jan's F14, 2026-12-05)

Jan: *"What I find nice is this 'transparent' (glass effect?) header ... My concern is sticky non-glass glued to glass
effect to not look weird."* Built from the mockups' recommendation (branch `glass-header-mockups`, never merged) and
Jan's goal: *"native and natural, nice clean UI + UX the user is familiar with"* - each platform's own bar behaviour,
no custom styling where the platform has a default. **No kill switch** (Jan: "make it default, so I either say it is good
or not"): a revert is the way back, and the code keeps it small (below). Needs new app builds; the web part reaches only
an Android build that advertises `top-bar-lift`.

**iOS 26+ - the system's Liquid Glass bar over the page** (`GlassTopBar.swift`):
- A tab's screens extend under the bar (`edgesForExtendedLayout` gets `.top`, decided in the `defaultViewController`
  factory from the path configuration: `context: modal` = a sheet, no `.top`), and those screens get the system's own
  bar on their navigation item (`GlassTopBar.apply`: `configureWithDefaultBackground` in all four states - transparent,
  the soft scroll edge effect, the glass capsules). Every other bar keeps today's look: `TopBarAppearance`'s white bar
  (F3) stays the appearance proxy - iOS 17-18, the full-screen search (`SearchScreen`; with the system's default there
  its bar showed the black behind the modal) - and sheets keep `applySheet` (F4) on every iOS: pixel-identical to main
  (menu sheet diff: 0 pixels).
- `MspWebViewController.insetUnderGlassTopBar` tells WebKit about the bar, the top twin of the tab bar's inset: the
  obscured top inset (`obscuredContentInsets.top` = the screen's top safe area, 116 pt on an iPhone 17 - the layout
  viewport begins at the bar's lower edge, so `position: fixed` / `sticky` with `top: 0` docks right under the bar) and
  the scroll inset (the page's top sits below the bar at rest, content scrolls on under it). `MspWebView` reports
  `env(safe-area-inset-top)` net of the obscured part: measured with a probe, 0 on 26.1 and 27.2 (26.1 counted the bar
  in it, as with the bottom inset), so `compete.scss` / `online_watch.scss` / the live results toast get no double gap.
- One web view serves a stack: every screen sets the insets when it gets the web view (0 where it does not run under
  the bar), and only when the overlap changes - the obscured inset is the remembered value, never re-derived on a
  layout pass (a refreshing pull-to-refresh changes the adjusted inset) - and never while it is unknown (a screen not
  laid out yet keeps what the web view has, so a push never flips the insets 116 → 0 → 116 under the earlier page).
  Two traps found in the walk, both fixed and commented: reading `view` before the screen is loaded ran a sheet's
  `viewDidLoad` before it was presented, so the ☰ menu lost its ✕ (`isViewLoaded` guard - the mockup's lost ✕ had the
  same cause; pinned by `GlassTopBarTests.testTheWebViewArrivingNeverLoadsAScreensView`); a tab loaded in the
  background (TabPreload) has no safe area until shown, so its page loaded without the inset and sat under the bar - a
  page still at its top is kept at its top when the inset arrives (`GlassTopBar.isAtTop`).
- **Sticky strips: no web change.** WebKit colour-extends a solid `fixed` / `sticky` strip docked at the top edge into
  the area under the glass (the iOS 26 scroll pocket, as in Safari 26): the compact bar of the player and puzzle pages
  and the events page's toolbar (back on a scroll up) read as one white block with the bar. Pages without a strip (the
  Hub, lists, ladders) show their content blurred under the glass.
- **Beside tabs at the top of an iPad's window the edge is Apple's firm one** (apps 1.6.0, `GlassTopBar.settleEdge`): the page is
  only a pale, blurred trace between the buttons and the tabs. Everywhere else, and on every iPhone, the soft one stays - [ipad.md](ipad.md)
- **A modal's or sheet's backdrop never turns the bar's area black** (2026-12-06): the same extension took Bootstrap's
  `.modal-backdrop` / `.offcanvas-backdrop` (a fixed box docked at the top edge, opaque black dimmed by `opacity`) and
  filled the area under the glass with black at full strength - also with a translucent `rgba` colour (walked). In the
  apps the backdrop starts 2 px below the edge, its shadow covers those 2 px, and its dimming is a translucent colour at
  full opacity (`_native-app.scss`): WebKit then shows the page under the bar dimmed like the rest. Walked on the 26.1
  simulator: a guest's members-only modal on a puzzle page (`ModalUnderGlassBarWalkTests` reads the pixels under the bar),
  before black, after dimmed. The multiscan tray's backdrop (`.multiscan-sheet-backdrop`) gets the same 2 px - not walked
  (members only); `.offcanvas-backdrop` waits for the filters sheet (#619); iOS 27.2 not walked. With a bar docked at the top
  the strip stayed white over the dimmed page until 2026-12-27: "The strips and the dim".
- **One look per stack.** A native screen pushed onto a tab's stack must call `GlassTopBar.apply` on its item too
  (and run under the bar), or Back brings F3's grey band back (the mockup's variant 3: bar patch 218). None is pushed
  today: the search screen is a full-screen modal.
- Revert: `GlassTopBar.isAvailable` returning `false` is the whole switch (the solid bar everywhere, no insets).

**Android - Material 3's top app bar lift** (`TopBarLift.kt`): white with no line at rest (the R2-1 hairline is gone from the web screens; the search screen keeps it as Material's search-view divider),
the site's `$gray-200` #F3F5F9 once the page scrolls - the status bar strip with it (the `AppBarLayout` draws behind
it) - animated over 150 ms. Material's own `liftOnScroll` never fires for a WebView, so the WebView's scroll position
drives it: the screen that has the shared WebView listens (`attach` / `detach` in `MspWebFragment`). A screen's bar
starts white whenever its view is created - a new page and Back alike (Hotwire recreates the earlier screen's view) -
and the restored scroll position lifts it again at once: its scroll event, or `sync` once the visit completed (which
also keeps a page back at its top from a lifted bar). Only under a sheet does a bar keep its state. A docked strip takes the same grey with no shadow
(`html.native-top-bar-lift`, `_native-app.scss`: the compact bar, since 2026-12-27 the small player header while stuck, the events toolbar while stuck, and since
2026-12-06 the events page's month header docked under the bar or the toolbar - `is-docked` from
`events_page_controller.js` `markDockedMonthHeader()`, the last header whose top reached its sticky place, bleeding
over the 1rem gutter like the toolbar; no script runs for it on the web or older builds), served only to a
shell advertising `top-bar-lift` - an older build keeps its white bar with the hairline and white strips. Measured: bar
and compact bar both rgb 243/245/249 down to the strip's own bottom edge, one edge, no line at the joint. Sheets keep
their bar. Revert: the four `TopBarLift` calls (`rest`, `attach`, `detach`, `sync`) out of `MspWebFragment` and the hairline
back.

**Walked** (fixture database, signed in as Sarah Williams; images in the session's `feedback/F14/build/`):
- iOS 26.1 and 27.2 (iPhone 17): Hub, John Doe's profile, Puzzle 3, the Puzzles list, the You page (Me tab), the ☰
  sheet, the sign-in sheet, events, ladders, Messages and a chat (keyboard up), the Add form, the stopwatch, an online
  event, the search screen (#609, white bar as before) - at rest / a little / far / back up. The ☰ and sign-in sheets
  keep their ✕ and are pixel-identical to main (the ☰ sheet 0 pixels, the sign-in sheet as a guest 0.35 % - the clock). Every page starts below the bar at rest and the compact bar docks under
  it as one white block.
- Transitions at 60 fps (median frame 16.7 ms), push / Back tap / push / Back edge swipe from the Hub: the bar patch
  dips to 233 (26.1) / 230 (27.2) for a few frames - only the leaving page dims under the glass, as in Apple's apps; the
  arriving page is white. No band over the whole bar (F3's band measured 207-218). With the compact bar docked (27.2:
  a push from a docked puzzle page, Back swipes to docked pages): 237-238, the arriving page's strip and bar dim
  together as one block. Tab switches: a cross-fade, no jump.
- Back to a page-cache restored, scrolled profile (#605): no movement after it appears. It landed 32 pt off from
  where it was left - main did exactly the same, not from this change; found and fixed in stage B's anchoring ("Back
  landed 32 pt off", F16, under "Page cache, stage B").
- Pull-to-refresh: the spinner shows below the bar. Loading (server paused): the A-sweep logo centred between the bars.
  Largest text (AX5): the bar unchanged, the page below it. Reduce Transparency: the system makes the bar's edge and the
  capsules opaque. Glyphs over busy pictures: Back over the puzzle picture 14.1:1 against the darker quartile of its
  capsule, over the avatar 14.0:1, the ☰ capsule over content 17.5:1.
- Android (Pixel emulator): Hub, profile, puzzle, Puzzles list, events, Messages, a chat, pull-to-refresh, Back to a
  lifted Hub (grey again within 4 frames, a cross-fade, no white blink), from a scrolled Hub: Search opened and closed,
  ☰ opened and closed (grey kept - the page is still scrolled), the tab re-tapped (white at the top), the largest font.
- Not walked: the compete page itself (it pads with the netted `env(safe-area-inset-top)`, measured 0), the profile's
  sub-tab pages (Statistics, Calendar, Library - the same compact bar as the profile), the largest text on a page with a
  docked strip.
- Not walked: iOS 17-18 (no runtime here; the code path is today's), a real device.
- Left as they are: the events page's month headers stay white under the lifted Android bar (a list subheader, content
  rather than chrome; telling a docked one from the others needs script); the chat has its own scroll container, so the
  Android bar never lifts there (the chat header is white, one block with the bar). Loose ends: docs/TODO.md.

## The strips and the dim (Jan, 2026-12-27, iPhone app, web part only)

A window opened, and the page went dark in three pieces: the middle in a fade, the strip behind the menu at once, the strip
behind the top bar later, at once or never. WebKit gives a strip the colour of the topmost fixed or sticky box at that edge (at
least 90 % as wide as the page, 4 px inside it), and it looks **only when a fixed box comes or goes**, never while one fades.

- **What we do** (`assets/native_window_strips.js`, `.window-strips` in `_window.scss`): as long as a dim moves, a box of ours at
  each edge is replaced in every frame by a new one with the colour the page has in that frame. The colour is read from the
  real dim (its colour and `opacity`), so a window needs no line of its own: a new kind of sheet from the bottom
  goes into `SHEET_DIMS`. Dims and windows are laid in the order they lie on the screen: a window over a card dims the card there too.
- **In the dark look** the script reads what the dims lie on: the ground of `<body>`, and at the lower edge that of what stands there
  (`.modal-content`, the sheet beside its dim: `SHEETS`). A new kind of sheet needs its line there too, else the strip behind the
  menu keeps the dimmed page's colour. In the light look both count as white, also on a grey page (Settings): as it was. When the
  phone turns dark or light with a window open the strips turn with it.
- **The box:** 14 px high, 8 px of it outside the page, in a popover of its own, shown after the last `<dialog>` or ⋯ list that
  opened, so it lies above everything. An opaque colour, hidden from people by a `mask`. No taps, `aria-hidden`. While the boxes are
  there `.bottom-edge` is hidden the same way: 6 px of it lie inside the page, a white line above the strip as long as the window
  fades or a card under it is dimmed.
- **On an iPad the app paints the strip at the top** (apps 1.6.0, `TopStrip.swift`). There WebKit looks at the upper edge only until a
  finger touches or scrolls the page (`Page::canSampleTopFixedContainerEdge()`; its setting is on for the iPhone alone), so with any
  window opened by a tap the strip stayed white over the dimmed page. A script's click does not show it: look at it with a finger. The
  script gives every colour of its upper box to the message handler `mspTopStrip` too, and an empty word when the box goes; only an
  iPad's app has the handler. The lower edge is looked at always.
- **The puzzle page's own small bar on an iPad** (2027-01-01): docked under the app's bar it had the scrolled page in the strip above it,
  for the same reason. `compact_bar_controller.js` says `msp:page-bar-changed`, and the same script tells the app the bar's colour
  while it stands there: also after a window closes and when the look turns, an empty word under a question. Only what
  `DOCKED_BAR` names and only an opaque one; the events page's toolbar stays as it is.
  A player's header does the same in both its forms (`slim_header_controller.js`, 2027-01-02), and so does Home's row of chips
  (`watchDockedRow`): narrower than the page, it counts only because its ground is the page's own.
- **A photo at full size on an iPad** (2027-01-02): the app hears its colour over the page's in every frame while the viewer fades or a
  finger pulls it away (`COVER`, `fade`): black at once stood above a page still light, and white above a viewer still black. The
  copy's photo (a `<dialog>`) has no fade. What does not reach the upper edge (a question) has an empty word as before.
  The **lower** strip stays as it is on the iPhone and the iPad: black in one step a moment before the page is, white again after it.
  CSS cannot fade it (WebKit looks only when a fixed box comes or goes), only a box for every frame as for a dim.
- **After closing** on iOS 26 the one at the top stays half a second in the page's own colour: iOS follows a strip's colour with
  the tint of its bar, and without the box the strip went grey once more. On iOS 27 both go at once: it has no such tint, and the
  page's content under the bars would come back late (told apart by `overflow-anchor`; between 26.1 and 27.2 nothing was seen).
- **Only** in the iPhone app on iOS 26 and later (found by a feature of WebKit 26, the user agent says 18), only on a page under
  the bars. Nothing runs once the dim stands still; the last two boxes stay as long as the window is open, or WebKit would choose
  another colour. Gone before Turbo keeps or changes the page and when a window closes before it was open; in the background it
  waits. A photo in full size over a window has an edge of its own colour: the boxes are away as long as it is open. An error takes the boxes away, and the strips are as before.
- **The cost** is iOS colouring its bars for every new box; reading the colours costs nothing. Measured on a simulator with 24 ms
  of other work in every frame: about 31 ms a frame instead of 28; with 8 ms of it no difference. A step only every 60 or 100 ms
  on such a phone saved next to nothing, and the strips came 100 ms late.
- **Known limit: a page that changes in one step** (reduced motion, a player's card that closes on iOS 26.1). The strip gets its new
  colour in the same step, but in the recordings it goes over to it in even steps, about 0.1 s (it looks like iOS's own colour animation, not proved). Only a colour, nothing moves; accepted 2026-12-27.
  When a dim fades the strip is one or two frames behind the page on 27.2, up to three on 26.1.
- **Tried, and why not:** a transparent colour, `opacity` or `clip-path` on the box (iOS 27.2 looks through it); a box under a
  full-screen `.modal` or inside the shade of a ⋯ list (not found); a dim larger than the page (as before); a dim made of a shadow (the strips stay white);
  a dim that scrolls with the page (iOS turns the title white); a filter on the page (breaks every fixed box in it); no fade
  at all (one frame, but the page jumps); a new child of `<body>` per frame instead of the shadow tree (the browser goes through
  every `:has()` rule of the page each time: 0.3 ms instead of 0.02).
- **Seen on** simulators only, 26.1 and 27.2. `NativeWindowStripsScriptTest` checks the colours frame by frame and that no box
  stays; whether WebKit follows needs a recording.

**One dim** (`--window-dim`, `_native-app.scss`): the dark blue of windows.md for every window in the apps, before it a black
of 50 % for most of them. It is never laid twice: of a window over a window, a list over a
window or a window over a player's card, one dim is seen. What
keeps the black until 28 February 2027 is one list, `assets/native_window_dim.js`.

## QA fixes (release QA, night 2026-12-04)

**Sign-out from the menu sheet on another tab left Home blank (iOS)** - Puzzles (or Add, Profile, ...) → ☰ → Log out:
the app switched to Home with the guest bar over an empty white page until the next tab switch.
- **Not #566's half-height sheet, not the new binary**: the same iOS Debug build (main) against a local server at
  `42b0a5773` (before #566: the menu sheet at full height, fresh app install so the 5-minute HTTP cache of the path
  configuration did not serve main's copy) blanked Home the same way as against main (simulator iOS 26.1). The QA run
  also saw it with the pre-#563 shell. So it is older shell behaviour in `SceneController` that the night's runs on 26.1
  hit; the walk that passed earlier was on 27.2.
- **Root cause** (shell logs on 26.1): three root swaps of Home's navigation controller within ~0.4 s - the auth-state
  restart (Puzzles' web view rendered the signed-out page first and reported the guest state, so Home started over
  on the welcome page, not animated), then the `replace_root` landing at Home **routed twice**, both **animated**
  (Hotwire's `replace_root` = `setViewControllers(_, animated: true)` unless the path says otherwise). The second
  animated swap overlapped the first: the navigation controller listed the signed-out page as its root, but that page's
  view was never put into the window (frame zero, `window == nil`) - its web view loaded the page, `visibilityState`
  hidden. Why the landing is proposed twice was not traced further (it stays doubled after the fix, harmlessly).
- **Fix, server only (reaches the shipped binaries)**: the iOS path configuration gives the sign-out landing
  (`REPLACE_ROOT_ROUTES`) `animated: false` - every root swap is then immediate and a later one simply replaces the
  earlier one. Walked on iOS 26.1 against the fix: log out from the sheet on Puzzles (twice), Add and Home itself →
  the welcome page on Home at once, the Puzzles tab started over as a guest. Android's JSON is unchanged (its shell has
  no `animated`). `modal_style: medium` stays. Pinned: `NativeEndpointsTest`, `NativeContractTest` (`animated`).
- Side check: signing in from the ☰ sheet (on Home and on Puzzles) left Home on the signed-in hub - not reproduced.

**A page loaded again kept the old scroll position (Android Add re-tap)** - a re-tap of the Add tab on its root form
opened the fresh, empty form scrolled down at Save. Not tonight's work: the re-tap is Hotwire's `refresh()`, a cold
boot that loads the same URL again in the same WebView, and Turbo hands `history.scrollRestoration` back to `auto` when
a page unloads (`pageWillUnload`) - so the WebView restored the old offset like a browser reload. **Fix, server only**:
`assets/native_scroll_restoration.js` (apps only, from `app.js`) sets it back to `manual` on `beforeunload` / `pagehide`,
after Turbo's listener: such a load starts at the top. **Also changed by it**: the page under a sign-in sheet reloads
at the top after signing in (`/refresh_historical_location` is the same in-place reload on both shells), and so do
pull to refresh (at the top anyway), Try again and an Android activity recreation. Back is a Turbo restore visit and
keeps its own scroll position (not walked again). Walked on the API 36 emulator: before - the re-tapped form at Save;
after - at the top. Not walked on iOS. The web is untouched.

**The recap after Save opening mid-page (iOS)** - repaired 2026-12-29, "A new page starts at its top". What was seen before: on main, iOS 26.1 simulator, saves from the
Add tab (the recap pushed over the root form): both saves without a probe opened mid-page. The one save with a probe in
the shell (`visitableDidRender` logging the scroll view's offset and `window.scrollY` through `evaluateJavaScript`)
landed at the top: it rendered with the form's offset (509 px, both agree) and was at 0 by 0.3 s - what moved it was not
traced, and the probe may have changed the timing. `html { scroll-behavior: smooth }` is not it: with
`scroll-behavior: auto` for the apps the recap still opened mid-page. Regression status undetermined: it is
intermittent, so the earlier 27.2 walk with the recap at the top proves nothing, and the bisect against `42b0a5773`
was not run. Next: several saves per side of the bisect, then the offset after the push transition ends.
**Re-checked 2026-12-07 on main (after #584's instant scroll and #626's add form at the top): not reproduced with
script-driven saves** - 5 of 5 saves from the Add tab's root form (the form filled and scrolled to Save by script, 950 px,
Save clicked by script - no finger, no keyboard) opened the recap at the top (`scrollY` 0 read two and four seconds after
the push through the WebKit inspector, no shell probe; screenshots at the top), iOS 26.1 simulator, Back between the
saves. The original sighting was touch-driven.

**Android: Messages without its count on tabs restarted by a sign-in** - after sign-out and sign-in from another
tab's top bar, Home showed the Messages icon without its count (each page's `#native-nav-badge-messages` had it; a
cold start was fine). Shell-side, older than tonight: a tab that starts over in the background builds its toolbar
actions while hidden, and Material's `BadgeDrawable` takes its anchor's bounds once, when attached - on a view without a
size, or one the toolbar replaced, the badge never showed, and nothing placed it again until the count changed. **Fix
(Android binary)**: `ToolbarBadge` places the badge again on every layout of its toolbar (showing the tab lays it out).
Walked on the emulator: Home, Community and Profile show the count after sign-out → sign-in on Puzzles.

## Blocked by the site's protection (2026-12-04)

Jan's option (b) of the 2026-12-04 investigation (lily.srv D115): the edge keeps every block - **never a bypass for the
app user agent** (it is public and spoofable) - and the shells say what happened instead of a dead end. Before, a
CrowdSec ban (403) or a bot-protection refusal showed "Not available" with no way out, and the CrowdSec check page - an
HTTP 200 page with a Turnstile widget and no Turbo, the realistic block (blocklisted VPN / carrier addresses, a venue's
Wi-Fi) - showed "The page could not be loaded" and every Try again landed on it again. Binary only (iOS + Android); the
shipped RC builds keep the old screens.

**Detection - one extra request, only after a candidate failure** (`BlockCheck.swift|kt`). Hotwire hands the shell only
a status code, so after a **401/403** or a page that loaded **without Turbo** (`.load(.notPresent | .notReady)` /
`LoadError.NotPresent | NotReady`) the error screen shows a spinner and the shell sends ONE GET for the same page (`BlockProbe`):
our host only, the path without its query (a link's token is never sent twice; another host → the site's root),
redirects not followed (a redirect is the site's own answer), 8 s at most, the WebView's cookies for the site, an HTML
`Accept`, the device's languages and the app's own user agent `Hotwire.config.userAgent` - the same identity as the
visit-error beacon (checked against the bot protection: the extra request is judged like the WebView's page load). Its
`Set-Cookie` answers are dropped: remember-me is signature-based (re-issued, the old cookie stays valid) and the session
cookie only slides, so the WebView loses nothing; a page that answers it counts as one more page view in the activity
analytics.
One per page at a time - tabs failing on the same page share it, and a block is reused for 5 s for that page only (a
real 403 on another tab keeps "Not available"; Try again and Verify start afresh). 8 s per request and a 10 s deadline
in all on the main thread: a check that does not answer is no block, and the plain error screen follows. A
**429** is a limit by itself: no extra request (it would only add to the count). Every other failure (offline, 404, 5xx)
keeps its screen without a request. What answered (`BlockClassifier.classify`, positive signals first):

| What answered | Signal | Kind | Screen |
|---|---|---|---|
| CrowdSec, proposed header (D115) | `X-MSP-Remediation: ban` / `captcha` | banned / captcha | as below |
| the site's bot protection | `X-Blocked-Reason` (any value - passed on to support verbatim, never interpreted) + a Turnstile widget | challenge | Verify |
| the same, no widget / 429 | `X-Blocked-Reason` | blocked / limited | Try again |
| any 429 (also Traefik's rate limit) | status | limited | Try again |
| the site's own page (a real 403, a page whose script failed) | `<meta name="turbo-cache-control">` (every layout the apps visit, `NativeSnapshotCacheTest`) | - | the old screen |
| CrowdSec check page today | 200 + `cf-turnstile` + not a site page | captcha | Verify |
| CrowdSec ban page today | 403 HTML, neither a site page nor `X-Blocked-Reason` (by elimination - the header makes it positive) | banned | Try again |

**The screen** (`ErrorScreen` on both, 6 locales, the error screen's look with a shield): "Your network is temporarily
limited" + a neutral line per kind (nobody did anything wrong: a check a person passes once / a VPN or shared network,
another network usually helps / too many requests, wait a minute); **Verify** (checks only), **Try again**, **Contact
support** = mailto `support@myspeedpuzzling.com` (`Value\SupportContact::EMAIL`) with a localized subject and first line
and plain-English details: app platform + version (build), kind, status, the bot protection's reason, the public address
when the block page prints one (the ban page and the bot protection's page do, the check page does not - no outside
service is ever asked), the page's path - redacted like the server's `OnlineTokenRedactor` (every segment after
`compete` / `soutezit` / `claim` / `display` and any token-like segment of 20+ `[A-Za-z0-9_-]` becomes "…"; the extra
request and Verify keep the real path) - and the time (UTC). No mail app: the address + details go to the clipboard and an
alert says so. The visit-error beacon is unchanged (sent before the check; a CrowdSec block stops it anyway).

**Verify** (`VerifyScreen.swift`, `VerifyDialog.kt`): the failed page (same URL as the extra request) in a **plain
in-app web view** - not a Hotwire screen (it would fail on the missing Turbo again), not Safari / a Custom Tab (another
cookie jar; Safari may leave through another network path). The plain view uses the app's cookie store (iOS
`WKWebsiteDataStore.default()`, Android's one `CookieManager`, third-party cookies on for Turnstile's frame) and its
user agent, so both kinds of pass reach the Hotwire web views at once: CrowdSec's is bound to the network's address
(the bouncer remembers a solved address for hours - read in the plugin source), the bot protection's is a cookie. It loads
only the URL the shell built, keeps the main frame on our scheme + host + port (mailto and other https links open
outside, the check's own frames load), and closes itself on the first page that carries the site's meta; Close / swipe
/ Back close it too. Either way the page is tried again. On Android the dialog belongs to the error view that opened
it: when that view leaves its window (a configuration change) the dialog closes without a retry - no leaked window.

**iOS: a page without Turbo fails at once** (`TurboLessPage`): Hotwire iOS 1.3.1's `turbo.js` waits
`TURBO_LOAD_TIMEOUT` = 30 s for Turbo before it reports "not present" - half a minute of spinner before the screen
(Android: ~5 s). A user script (main frame, document end) calls the same `turboNative.pageLoadFailed()` 1 s after
`load` when the page has no Turbo and no site meta; a site page is never touched (the meta is in its head).
`BlockCheckTests` pins that Hotwire's script still has the function. Hotwire's own timer still reports the page again
30 s later (and reports it twice, not ready + not present - both start the check): `SceneController` shows **one
error screen per page without Turbo** - such a report on a visitable that already shows an error screen is dropped (its
Try again still retries the visit), and so is its visit-error beacon: Loki counts a Turbo-less page on iOS once, not
twice as before. Any other failure replaces the screen shown (before, a second error screen stacked over the first).

**Infra (lily.srv D115, live since 2026-12-04 15:28 UTC)**: `remediationHeadersCustomName: X-MSP-Remediation` on
`crowdsec-msp` and `crowdsec-msp-api` - the plugin's own option, per instance, outside the decision cache. With it the
ban and the check page are positive signals; the shape fallbacks above stay for safety (and for a rollback of D115).
Not yet seen on a live block response (no test decision was made).

**Tests**: `BlockCheckTests` (iOS) / `BlockCheckTest` (Android) - the table above with pages shaped like each layer's
(made-up reasons; the shells know no rule names), the address from the visible text only, the request URL, cookies,
`Accept-Language`, the mailto encoding (`%20`, never `+`), Verify's host rule. **Walked 2026-12-04** (iOS 26.1
simulator, Android API 36 emulator, Debug builds) against a local stand-in for the edge in front of the dev site (a
small proxy answering like the ban page, the check page with Cloudflare's interactive test key, a cookie challenge, a
refusal and both 429s): every kind's screen; Verify end to end on both - the check solved in the plain view, the view
closed by itself, the app loaded Home, and the background tabs loaded too (iOS). The cookie challenge passed only with
the cookie, so the plain view's cookie reached the Hotwire web views on both. The mail intent opens the mail app
(Android) / the clipboard fallback (simulator). **Not proven**: production's real Turnstile (managed mode) inside the
plain views - Cloudflare documents WebViews as supported with JavaScript, DOM storage and cookies on - and the same
public address for the check and the app on a phone with both IPv4 and IPv6 (both are the app's own web views on the
same network path, so they should leave alike). First real case after launch: check the beacon / support mail.

## Loading state and instant scroll (Jan's F6/F7, 2026-12-05)

Jan's recording (iOS 1.0.0 (1159)): a puzzle page scrolled down to the leaderboard → a player → Back; and the Add tab
"blip blink". Reproduced on the iOS 27.2 simulator and the API 36 emulator against a local server (before/after
recordings outside the repo).

**1. Pages slid into place (server side, works with the current builds 1159 / 1167).** The site scrolls smoothly
(`html { scroll-behavior: smooth }` under `prefers-reduced-motion: no-preference`, `app.scss`; Bootstrap's own
`$enable-smooth-scroll` is off), and Turbo puts a page in place with a plain `window.scrollTo`. Hotwire Native keeps
one web view per tab, so a pushed page started where the previous one was scrolled and slid up to its top; Back is a
Turbo restore visit (no snapshot cache, so a fresh request) that rendered at the top and slid down to the saved
position. Both shells, the same. **Fix:** `html.native-app { scroll-behavior: auto }` (`_native-app.scss`; the class is
server-rendered in `base.html.twig`). Turbo scrolls right after it swaps the body and before it reports the render, and
both shells keep the blank screen / the screenshot up until that report, so the page shows at its final place: the
top (or its `#anchor`) for a new page, the row the player left on Back - checked frame by frame (30 fps) on both, with
the old shells. Kept smooth on purpose: scrolls a controller asks for with `behavior: 'smooth'` (the chat, seating,
the moderation queue, the medal) and the shells' re-tap of a tab (iOS `setContentOffset(animated:)`, Android
`AddFlow.SCROLL_TO_TOP`). **Links to a place on the same page** (`href="#…"`: "my row" in `PuzzleTimes`, an event's
`#registration`, the moderator guide's contents) now jump instead of gliding. Keeping them smooth was tried and dropped:
in the iOS app such a tap (seen with `PuzzleTimes`' `data-turbo="false"` "Your best" box) does not stay on the page -
Hotwire's link policy turns it into a visit that loads the page again (blank, then the page) and only then goes to the
anchor, so a smooth glide only added a scroll from the top after the reload. The reload comes from the shell's link
handling, not from this change (seen on the iOS simulator only; not investigated further).
**The web had the same slide on a forward Turbo visit** - gone since 2026-12-24 (`html:where(:not([aria-busy]))` in
`app.scss`). Its links to a place on the same page glide without asking for the page again
(`jump_link_controller.js` `glide`, rendered on the web only: here such a tap stays the shell's).
**In a form that visit costs what was typed** (2026-12-30: "Go there" at the end of a refused form, a window even closed): such a
link has `jump-link#jump`, at the end of a form `jump-link#field`; a tap a script takes is no visit. `SamePageLinksInTheAppsTest`
keeps the list of templates whose links may stay plain, with the reason.

**2. A white screen slid in on a push (shells, new build).** Both shells push the new screen at once and keep it
blank until the page renders: Hotwire iOS covers the new screen with an empty "screenshot" over the hidden web view,
Android shows its progress view. iOS 1.0.0 added Hotwire's small grey spinner after 0.35 s, centred on the whole
screen; Android Hotwire's own spinner at once. A page under ~0.35 s was a white slide and then a hard pop.
**Fix (`LoadingState.swift`, `PageLoading.kt`, the spec agreed with Jan):**
- the page's own white, nothing else - the top bar keeps its buttons (NavBarPrefill, the other stream);
- the loading logo **A-sweep** (Jan's pick: the exact logo with its minute hand sweeping one lap a second, a seamless
  loop), 52 pt/dp, centred in the content area (iOS: the safe area, between the bars), only after **0.4 s** (since F13:
  0.8 s, fading in, with a minimum time on screen - point 4 below) - iOS plays
  `LoadingSweep.apng` (24 frames, 192 px = 3x of 64) in a `UIImageView` decoded once with ImageIO, Android
  `res/raw/loading_sweep.webp` through `AnimatedImageDrawable`; both animate only while the loading screen is on
  screen, and show the still logo (`LoadingSweepStatic.png` / `loading_sweep_static.png`) under Reduce Motion / with
  animations off. Our own logo + code-made motion, no attribution needed; source files (also a Lottie JSON and the
  frames) in Jan's msp-instagram project, `content/labs/SP1/A-sweep/`. No new dependency;
- the page **fades in over 0.15 s** when it arrives on that blank screen. iOS: the screen has no screenshot of a page
  under it (Hotwire's screenshot holds a page once the web view left a rendered screen) and no pull to refresh;
  Android: Hotwire's progress view is still up when the render is reported. So no fade on Back (the screenshot), a
  loaded tab, a pull to refresh; none under Reduce Motion / with animations off;
- sheets get the same (Android: the logo 150 dp from the top, as Hotwire's sheet progress).

**3. The Add tab blinked (F7).** Reproduced on iOS: the Add tab is lazy on purpose (kept out of `TabPreload` - a fresh
form, never loaded behind the player's back; Android loads every tab lazily), so its first tap in a launch is a cold
boot of its web view - white (1.4 s against the local server, with a grey dot of a spinner), then a hard pop. Switching
away and back keeps the loaded form (instant). **Re-tapping Add** (a fresh form, by design - until F11, which scrolls the root form instead, "Tab re-tap") reloaded the root form in
place under an empty screenshot: ~0.3 s white, then a hard pop - the "blip blink". Both now get the loading state:
white, the logo only after a delay (0.8 s since F13), the form fading in. Left as they are (seen after the change):
- iOS, re-tap of Add while the recap is on top: Hotwire shows its screenshot of the form as it was left (filled, at
  "Saving…") for the reload, the logo over it after 0.4 s (no logo over a screenshot since F13), then the fresh form
  without a fade. Clearing that screenshot
  on the re-tap would be a shell change.
- Android, Add's first tap: the whole tab (top bar too) stays white for ~1.3 s on the emulator while Hotwire builds the
  lazy tab and its WebView; the loading screen only attaches after that, so the logo shows briefly before the fade.
  Fixed by "Android tab preload" below: the white was the empty top bar of a tab never shown (no pre-fill yet).
  Android's re-tap keeps the form visible under the pull-to-refresh spinner (no white, no fade).
Preloading Add as well would make its first tap instant on both, at one more page load per cold start and the form
loaded behind the player's back - Jan's call. Reduce Motion / "Remove animations" were not walked (code + unit tests).

**4. The logo "blipped" (Jan's F13, iOS 1.0.0 (1176)).** His words: "clicking and going back often blips for just like
100 ms ... 'what did just blip there?'". His recording (iOS, puzzle → player → Back, repeated), frame by frame at 60 fps:
every push showed ~0.2 s of white, then the full logo for **1 to 4 frames** (17-67 ms), one white frame, then the page
fading in - the pages took ~0.45 s, just past the 0.4 s delay, and the logo appeared and vanished at full strength. One
Back showed the logo for **2 frames over Hotwire's screenshot of the page** (that restore visit took > 0.4 s, and the
logo had no rule against a screenshot - only the fade had).

What the apps measure (navigation timing beacon, Loki `native_timing`, 2026-12-05 from the deploy in the morning to
~13:00, hidden < 0.5 s; visit start → page drawn, i.e. how long the loading screen is up; testers only, small samples):

| Slice (advance visits) | n | p50 | p75 | p90 | p95 | under 0.8 s |
|---|---:|---:|---:|---:|---:|---:|
| iOS (all Europe, mostly Jan) | 20 | 272 ms | 314 ms | 353 ms | 381 ms | 100 % |
| Android, Europe | 51 | 348 ms | 521 ms | 983 ms | 1,162 ms | 86 % |
| Android, North America | 13 | 617 ms | 729 ms | 1,008 ms | 1,157 ms | 84 % |
| Android, all (incl. emulators, guests; 68 of 211 are `login`) | 211 | 485 ms | 761 ms | 1,070 ms | 1,442 ms | 79 % |
| Back (restore), iOS | 17 | 375 ms | 428 ms | 446 ms | 456 ms | - (41 % over 0.4 s) |

Guidance read (2026-12-05): NN/g "Response times" - between 0.1 and 1 s "no special feedback is necessary"; NN/g
"Progress indicators" - "For anything that takes less than 1 second to load, it is distracting to use a looped
animation, because users cannot keep up with what happened and might feel anxious about whatever flashed on the
screen" (Jan's "what did just blip there?" almost word for word); Atlassian and Fluent 2 spinners: only for waits over
a second; `spin-delay` (the delay-then-minimum pattern): defaults 500 ms delay, 200 ms minimum; React's old concurrent
patterns: a pending indicator revealed by a CSS transition `opacity 0.3s 0.2s` ("reveal the spinner gradually and delay
it"), and React 18+ throttles revealing content after a fallback to 300 ms steps (`FALLBACK_THROTTLE_MS`). Material
and Apple's HIG pages could not be read (script-rendered) - no number taken from them.

**Fix (`LoadingState.swift`, `PageLoading.kt`, the same numbers, pure decisions unit-tested in `LoadingStateTests` /
`PageLoadingTest`):**
- **The logo only over a blank screen.** Never over Hotwire's screenshot of a page - Back without a page-cache copy, a
  reload in place of a page left once - and not under pull to refresh: the screenshot already is the loading state, the
  fresh page replaces it at once (no fade either). Android: Hotwire Android never adds its progress view over a
  screenshot (`HotwireView.addProgressView`), so Back there had neither; iOS now checks the same itself
  (`showsLogo`).
- **Delay 0.8 s** (was 0.4 s) before the logo starts: every measured iOS push and ~4 in 5 Android pushes never start
  it; where it starts, the wait is near NN/g's 1 s, where the guidance says an indicator begins to help.
- **The logo fades in over 0.25 s** on an ease-in curve (cubic-bezier(0.42, 0, 1, 1), iOS `UICubicTimingParameters`,
  Android `PathInterpolator`) - it creeps in instead of popping.
- **Unseen until 60 ms into its fade-in** (the curve is at ~8.5 % opacity there): a page arriving before that takes
  the logo away at once, nothing to see. **From then on it stays at least 0.4 s** (`logoMinVisible`): a page
  arriving meanwhile waits under it (at most 0.4 s longer than it would have), then the logo and the page cross-fade
  (0.15 s). So a logo, once seen, is on screen ~0.5 s with its fades, ≥ ~0.2 s of it at full strength (spin-delay's
  minimum is 200 ms, React reveals in 300 ms steps) - never a blink. 0.3 s was tried first: walked, the logo was at
  full strength for only ~0.15 s, which still read as a pulse. Cost by the measured waits: ~10 % of Android pushes
  (none of iOS's) land in that window and wait ~0.27 s longer on average.
- **A fast page still fades in (0.15 s)** on the blank screen, decided on purpose: the hard pop from white was F7's
  "blip blink", and a 0.15 s ease-out fade starts with most of the page on its first frame - it reads as the page
  arriving, not as something extra. No fade on Back / over a screenshot (nothing white to soften), on pull to refresh,
  under Reduce Motion / with animations off. iOS also never fades a render that has no load of its own (a refresh of
  the page on screen, a page-cache copy on Back; stage B's morphing refreshes).
- **The page's white is the loading screen's white**: measured in the recordings, both rgb 254 on iOS (the
  screenshot cover and `VisitableView` take the page's background) - no white-to-white flash to fix.
- **Reduce Motion / animations off**: the still logo appears at 0.8 s, stays 0.4 s, the page replaces it - no fades.
- Android: the page "fades in" as the loading screen (white + logo) fading out over it - Hotwire takes its progress
  view down right after `onVisitRendered`, so `PageLoading.reveal` moves it out of Hotwire's progress container first
  (taking the taps while it waits) and removes it itself; a web view leaving the screen removes it at once.
- **Holding the push until the page has drawn** stays out (below); **Back** gets faster through the page cache instead.

**Binary only - needs new builds** (both shells); nothing changes on the server.

**Walked** (2026-12-05) on the iOS 27.2 simulator and the API 36 emulator against an own server behind a proxy that
holds every HTML answer to a set time (iOS: 150 ms, 400 ms, 600 ms, 850 ms, 900 ms, 2 s, plus 820 / 880 ms with the
first 0.3 s minimum; Android: 150 ms - 900 ms three times each, 2 s one push and one Back), puzzle detail → player →
Back, recorded at 60 fps and measured frame by frame (the logo's opacity in its box on a blank screen, its colour over
a page):
- **iOS**: no recording shows a partial logo. Loads that end before the delay show none; one load that ended inside the
  first 60 ms of the fade-in showed it at 4 % for one frame (unseen); every other logo rose smoothly to full strength,
  stayed ≥ ~0.26 s at full and cross-faded out - visible ~0.46-0.49 s in all for loads just past the delay, ~1.3-1.7 s
  for 2 s loads.
- **Back never showed the logo** on either, also at 2 s: Hotwire's screenshot stays until the fresh page replaces it in
  one frame (the tapped row's highlight drops then - the screenshot was taken with it).
- **Android (emulator)**: no logo on the loads that finished before the delay (three), none on Back, and no logo that
  went before it had reached full strength. The emulator draws pages ~0.5 s slower than the server answers, and its
  recordings show the logo's fade-in in coarse steps (held at ~0.5 and ~0.6 for 100-250 ms) and ~0.1-0.3 s at full
  before the cross-fade - not attributed (the emulator's drawing or its recorder); timing and smoothness are verified
  on iOS only. A device walk and Reduce Motion / animations off: open (`docs/TODO.md`).
- Android decides "blank" through Hotwire itself: its progress view (our loading screen) is up only on a blank screen,
  so `reveal` runs only then; iOS has no such view and keeps its own state (`arrivesOnBlank`, `showsLogo`).

Considered and not done:
- **Prefetch**: off three times over - the site's `turbo-prefetch` meta is `false`, both Hotwire Native adapters
  return false from `linkPrefetchingIsEnabledForLocation`, and Turbo 8.0.23 prefetches on `mouseenter` only (touch
  handlers were removed), which a touch fires right before `click` anyway. A GET of the Notifications page, the
  notifications dropdown and a conversation (also on the two "write a message" pages) marks things read - except on a prefetch or prerender
  (`Value\PrefetchRequest`: `Sec-Purpose`, Turbo's `X-Sec-Purpose` or `Purpose` carrying `prefetch`, old Safari's `X-Purpose: preview`; pinned by
  `NotificationsControllerTest`, `ConversationDetailControllerTest` and `StartMarketplaceConversationControllerTest`). A prefetched or prerendered page can still be
  shown later without a second request - Chrome already prerenders some URLs typed into its address bar - so such a
  visit marks nothing until the next one; switching any prefetch of ours on needs its own mark-read trigger for those
  pages (a POST once the page is shown, `document.prerendering` / `prerenderingchange`), and the activity
  analytics would count the prefetches. The snapshot cache:
  "Page cache, stage A" below.
- **Holding the push until the page has drawn**: Hotwire Native moves the tab's one web view to the new screen when
  the visit starts and pushes at once (iOS `Navigator.route`, Android the navigation component); holding the push would
  mean rewriting that hand-over in both shells, and the tap would show nothing at all for the request's length.
- **Skeleton screens**: later (Jan).

**A filter changed on a page (iOS, 1.1.1).** Turbo marks a visit that replaces the same path with another query as a page
refresh, and Hotwire iOS 1.3.1 starts no loading state for one (`Session.visitDidStart`). The app has opened a new screen for
it, though, so it stayed plain white until the list came or failed. `LoadingState.screenAppeared` starts the usual loading
state, the logo after 0.8 s, when a screen appears that never had a page and nothing loads on it yet. Walk:
`NoEndlessLoadingTests.testAFilterOnThePage`.

## A new page starts at its top (iPhone app, web part only, 2026-12-29)

A result saved from the end of the form came up 300 to 500 px too low, now and then (open since 2026-12-04, "QA fixes").

- **What happens** (iOS 27.2, the app's scroll view and the page logged side by side): Turbo scrolls the new page to its top,
  and 16 to 84 ms after it was put in place the page hears of a scroll to where the old one stood - or, where the new page is
  shorter, to its end. No script asked for it and no finger. The page takes it for a finger's scroll and asks the app for that place.
- **What is known:** the app moves its scroll view while the pages change - the room of the tab bar goes away for some 30 ms, and
  a page that got shorter pulls it up - and iOS tells the page. **What is not:** which of these words comes too late, and why
  only now and then. It was seen only after a
  save, never after an ordinary link; Safari was not looked at.
- **Repair, server only** (every installed build gets it with the deploy): `assets/native_new_page_at_top.js`, installed from
  `app.js`; outside the iPhone app it does not start. For half a second after the new page came, a scroll to exactly the old page's place is
  undone in its own event, before a frame is drawn: in the app's log its scroll view goes to the top and nowhere else.
- **Never a scroll somebody wanted.** A script that moves the page (`scrollTo`, `scrollBy`, `scrollIntoView`, `scrollTop`, a
  `focus()` that scrolls, any glide), a finger, a wheel or a key end the watch at once: a result opened at its comments stays
  there. The browser's own calls are watched only for that half second and given back in every case (a new visit, a call that
  fails, the app in the background); whoever put a call over them meanwhile keeps it. VoiceOver's scroll with three fingers sends
  the page no event: only the half second and the exact place keep it.
- **One script does not end it:** a form that leads to a place on the page (`anchor_after_form.js`, `goWatched()`) moves the page
  there, and the late word is undone to that place instead of the top. Its second visit, the way back, is a restore visit and not watched.
- **At most two in one visit:** one was seen each time; the app moves its scroll view for two reasons, so a second is undone too.
- **Left alone:** Back, a refresh in place, an address with a `#`, a page opened from the top of another, and the online events'
  pages (`links-as-before`).
- **Tried and dropped:** keeping the old page's height until the new one stands at its top. It takes away one of the two reasons
  only, and room at the end of a page must never be left behind. A timer that scrolls again is seen as a jump.
- **When it can go:** once iOS no longer tells a page an old place after the page's own scroll, or the app and Hotwire no longer
  move the scroll view while the pages change (`insetUnderGlassTabBar()` in ModalClose.swift is one of the two). To check, take the call
  out of `app.js` and save at least 20 results with a finger from the end of the form, on the oldest and the newest iOS: without
  the repair 7 of 19 came up too low.
- Test: `NativeNewPageAtTopScriptTest` (jsdom, with the recorded cases event by event).
- **Tried** on the iOS 27.2 simulator, app 1.4.0, taps from the end of the form: without it 7 of 19 results too low (286 to 504 px),
  with it 0 of 11, in 7 of them the late word came and was undone. Ten links from far down at the top, with and without; a result opened
  at its comments and a conversation at its newest message, five times each; Back in its place 20 of 20. Not tried: a phone, an older iOS, VoiceOver.

## Android tab preload (no blip step 5, 2026-12-05)

Android had `lazyLoadTabs = true` and no preload, so every tab's first tap was a cold page load (white, the logo after
0.4 s, the page fading in; 0.8 s since F13). Now as iOS `TabPreload` ("Night 2026-12-04 - iOS" above), binary only:

- **What and when** (`TabPreload.kt`, plan JVM-tested in `TabPreloadTest`): the first page **rendered** in the tab in
  front (`MspWebFragment.onVisitRendered`, not an error screen, not a hidden tab's page) starts a timer; 1 s later
  Puzzles, then Community, then Profile, 0.6 s apart, load in the background. A tab loads by having its navigation
  graph built while it stays hidden - `setCurrentNavigator` to it and straight back to the tab in front, the same move
  `TabStartOver` makes for a restored tab - so it loads its own start location (`/native/tab/<name>`, whatever page the
  server answers there: the Profile tab's coming "You" page needs no app change). No URL is hard-coded.
- **Skipped / waits**: a tab in front or already started (opened by the player, a link, a push or the widget) is skipped and never loaded later. While the activity is stopped or
  its state saved (background) or the page in front shows an error screen, the plan waits and goes on from the next
  page rendered in front / the next `onStart`. Each tab loads at most once per activity; the timer dies with the
  activity (`onStop` / `onDestroy`). Like iOS: no rule for metered or slow connections and none for guests (their
  tabs answer with the sign-in prompts).
- **Add stays lazy** (a fresh form - today's date, the latest puzzles - and never loaded behind the player's back).
  Its first tap was white top bar included: Hotwire's toolbar was there, but empty - `NavBarPrefill` had no buttons for
  a tab never shown. A tab without its own last bar now starts with the last tab root's bar of any tab (the actions are
  the same on every page, v5; only the logo is a tab root's), so the first tap shows the logo, Search, Messages / Bell
  or Sign in and ☰ at once over the usual loading state (blank, the logo after 0.8 s, the form fading in). Building
  the Add tab's fragment early without loading its URL is not possible through Hotwire's API (building the graph loads
  the start location), and all five WebViews exist from launch anyway (`NavigatorHost.onCreate` creates its
  `Navigator`, whose `Session` makes the WebView), so there was no WebView to warm.
- **Auth state**: a page the app loaded in a hidden tab by itself does not speak (`AuthStateTracker.counts`,
  JVM-tested): a tab is marked when the app starts its load hidden (`preloadTab`, a start-over's reset) and unmarked
  when a visit starts there in front (`MspWebFragment` / `MspWebBottomSheetFragment` `onVisitStarted` /
  `onColdBootPageStarted` → `MainActivity.visitStarted`); a report counts when its tab is in front or not marked. So a
  preloaded or restarted tab's page - maybe requested before a sign-in or sign-out finished (a cold start by a sign-in
  link signs in while the tabs load as a guest) - can't flip the state back, start the tabs over again (with a jump to
  Home on a "signed out") or reset the Profile tab's picture; every other page counts wherever it connects - a
  sign-out from the ☰ sheet or a sign-in from the sheet followed by a quick tap on another tab (review of #593: a
  first version counted only the tab in front when the report arrived, and such a sign-out left every tab on the old account).
  A hidden tab restored after a recreation is loaded by the app too, so it is marked the same way (since 1.4.0). The same rule keeps such a page's bar out of the cross-tab pre-fill
  (`NavBarPrefill.remember(shared = false)`) and its counts out of `NavBadgeStore`. A tab the preload started but whose
  page is not attached yet starts over once ready (`TabStartOver.step(preloading = true)` → build-then-reset). The
  "late hidden guest report" itself was not reproduced: in both sign-in-by-link runs the hidden guest page reported
  first. iOS has the same rule since #594 ("Auth state: the reporting tab" below).
- **Reopened after Android ended it** (or recreated for a font size, language or density change; 1.4.0): the activity comes back
  with every tab's pages, and all of them loaded at once - up to five full page loads, the one the player looks at among them.
  Now the hidden tabs wait: `MainActivity.holdHiddenTabs` keeps their navigator hosts at most `CREATED`, so they have no view and
  start no visit. The page in front loads alone; once it has rendered, this plan lets Home, Puzzles, Community and Me go one by one
  (`TabPreload.afterRestore`), with the pages they had. Add waits for its first tap: a form. A tapped tab goes at
  once, never by its turn, and a tab that has to start over (signed out) is let go first, so its old pages cannot come back.
  `HotwireActivityDelegate.findNavigatorHost()` answers null for a held tab: its host registers only with its view. The
  limit is saved with the host, so every restore sets it anew for all five.
- **A failed preload** (offline at that moment): the tab's first selection reloads it at once, as "Try again" would,
  instead of showing the old error screen (walked: server stopped during the preload, started, Puzzles tapped).
- **Cost**: 3 more page loads per cold start (also counted by activity analytics as views of those tab roots), the
  same pages a player who opens every tab loads today. Memory on the emulator (`msp_pixel`, API 36, `dumpsys meminfo`
  app + its WebView renderer PSS): cold start with Home only 265 MB, after the preload 312 MB (+~47 MB - all tabs share
  one renderer process, the WebView objects existed before), every tab opened by hand before the change 330 MB. Five
  WebViews and one activity at every step: after sign-in / sign-out cycles, after a process death + restore (334 MB,
  331 MB) - nothing piles up across tab restarts (`Navigator.reset` reuses the tab's WebView; a recreated activity's
  hosts destroy theirs). On a low-memory phone Android may end the renderer of an app in the background: Hotwire
  replaces a WebView whose render process is gone (`replaceSessionIfRenderProcessGone`) and the tab loads again.
- **Walked** on the emulator against a local server (recordings in the scratchpad `feedback/F7/android/`): cold start
  then Puzzles / Community / Profile instant (Profile one blank frame while its WebView draws for the first time);
  Add's first tap with the full top bar; sign-in from the sheet and sign-out from the menu sheet (after a process
  death + restore) - every other tab started over to the right page, the Profile icon followed; a cold start by a
  push into Community (not preloaded again, the others were) and a push into a preloaded tab (routed at once); a
  sign-in by link ~1.3 s after the first render, while the preload ran (the tab still loading was reset once ready);
  a full save in the Add tab.

## Auth state: the reporting tab (2026-12-05, #594)

Two gaps after a sign-in, sign-out or account switch, both "a tab keeps the previous account's (or a guest's) page":

1. **iOS counted every `auth-state` report** (#594, found in the review of the Android preload). The tab preload and a
   tab starting over load pages in hidden tabs; such a page may be requested before a sign-in or sign-out finished and
   report the old state after the page in front reported the new one - the state flipped back, every tab started over
   again and the Profile tab's picture went back. Now as Android: a report counts when its tab is in front, or the app
   did not start that tab's current load while it was hidden (`TabStartOver.counts`, `TabStartOverTests`). A tab is
   marked in `TabPreload.start` (`willLoad`) and in `SceneController.startOver` when that tab is hidden, and unmarked
   when a visit starts there in front (`handle(proposal:from:)` from the active navigator - our own routes included). A
   page's tab = the navigator whose stack or sheet stack (`modalRootViewController`) holds it: **a sheet belongs to its
   tab**, a page in no tab (detached) has no say. The rule covers the state, the avatar (`onAvatar`) and the badge
   counts (`NavButtonComponent` → `NavBadgeStore`); the iOS bar pre-fill is per tab stack, so nothing crosses tabs there.
2. **Both platforms skipped the tab in front, not the tab that reported.** Signed in, out or as someone else on tab A,
   then a quick tap on tab B before A's page reported: the report still counts (A's visit started in front), but B was
   in front and left out, while A - already right - started over for nothing. B kept the old page until its next visit
   (visible with Home - no landing there on a sign-in -, on a sign-in and on an account switch). Now the component
   passes its own tab and **every tab except the reporter starts over, the tab in front included**:
   - **iOS** (`TabStartOver.tabsToStartOver`): the same `replace_root` of the start URL, also on the active navigator
     (the page loads where the player looks - the usual loading state, then the right page; a push or pop running in
     front is waited for first, as `landAtHome` does - a root swap during one can leave the new root out of the
     window, "QA fixes" above). A report that arrives
     while a sheet is up keeps its reporter until the sheet is gone. A sign-out's landing at Home stays the
     `replace_root` proposal's (`handle`), unchanged.
   - **Android** (`TabStartOver.plan`, JVM-tested): hidden tabs reset as before. The tab in front cannot be reset
     (`Navigator.reset()` there stays blank in Hotwire Android 1.4.1): `MainActivity.startOverInFront` goes back to its
     first screen (`clearAll()`) and replaces that with the start URL (`route(startLocation, REPLACE)`). A replace
     routed while a visit runs there leaves the tab blank (walked: the restore visit `clearAll()` starts on the first
     screen), so it waits (`TabStartOver.frontPoll`, JVM-tested, every 100 ms). **Hard** conditions - on the first
     screen, no page visit or cold boot of its own running (per page: `pageVisitStarted` / `visitSettled`, a page
     destroyed mid-load drops out), not still the start URL before its redirect - are waited for up to 20 s (a slow
     phone network; review of #595: a 2 s cap replaced a longer restore visit mid-load and blanked the tab), then it
     goes anyway; **soft** ones - the session ready, the WebView's progress at 100 - only 2 s. A player who leaves the
     tab meanwhile gets a hidden reset instead. A sign-out reported by another tab than Home still lands at Home (its page is the
     welcome page, Home's place): Home starts over hidden and is selected, then the tab in front before starts over,
     and the reporter too. With Home tapped meanwhile, Home starts over where it is. A tab that comes to the front
     while its hidden restart waits for its navigator starts over in front (`TabStartOver.Poll.IN_FRONT`) instead of
     being dropped. A start-over put off while the activity cannot navigate keeps its reporter.

**Walked** (2026-12-05, own server behind a delaying proxy that held the page after the change for 3-4 s):
- iOS 27.2 simulator: signed in from the Profile gate, Puzzles tapped before Profile's page reported - Puzzles started
  over signed in, avatar right; logged out from the You page with a quick tab tap - landed at Home's welcome page,
  every tab a guest page; cold start with Puzzles' preload held 15 s and a sign-in on Home meanwhile - every tab right
  (the start-over cancelled the held guest visit, so the late report itself was not produced); a full add-result save.
- Android emulator (API 36): sign-in from the Profile gate then Puzzles tapped - at its first screen and with a puzzle
  page pushed (blank before the settle wait, right after it); account switch by an e-mailed link of another address
  then Home tapped - Home started over as the new account (its highlighted rows, Compare count, avatar); log out with
  Community tapped - landed at Home; log out with Home tapped - Home started over where it was, to the welcome page; a
  full add-result save. After the review of #595: a pushed page in front with its first screen's restore visit held
  5 s - the replace waited for it (not blank); iOS sign-in, Puzzles tapped, then a puzzle link tapped around the
  report - Puzzles started over signed in, the link's page on top of the fresh root, Back showed it.
- Holding the whole sign-out round trip (every page and `/native/unread-counts` 3 s) signed the player in again on iOS
  - the badge poll still carried the remember-me cookie (the race `SceneController.handle` describes for a sign-out), not
  this change.

**Leftovers fixed on iOS (2026-12-06)**:
- **A sign-out loads Home once.** Logged out on another tab (the You page on Me): the landing (`replace_root` of
  `native_signed_out`) is proposed by that tab and re-routed to Home (`handle` rejects it there and routes it on Home -
  the "routed twice" of the QA notes: one rejected, one routed; a running transition defers it once more,
  `RedirectAfterTransition`), and the signed-out report restarted every tab but the reporter - Home too, to
  `/native/tab/home`, i.e. the same welcome page. Walked on 26.1: Home got both, ~20 ms apart, in either order (the
  report came first when the landing waited for the push of `/logout`). Now whichever comes second leaves Home alone
  when the other went there within 5 s (`TabStartOver.SignOutHome`, `TabStartOverTests`) - each recorded only when it
  really goes to Home, so a landing that never ran cannot keep the report from restarting it; the landing waits for a
  running transition and runs on the next turn when the coordinator cannot queue it (`afterTransition`, review of #626).
  A sign-out with no landing (the session ended elsewhere) still restarts Home.
- **The hidden-load mark goes on any load in front**, not only on a proposal routed there: `MspWebViewController`
  `showVisitableActivityIndicator` (Hotwire calls it when a visit starts - a tap, pull to refresh, the error screen's
  Try again, a reload; never for a tab merely shown or a restore from a copy) → `TabStartOver.visitStarted` → the mark
  goes when that page's tab is in front. Walked: preloaded Puzzles, tapped (mark kept), pulled to refresh (mark gone,
  the page's report counts).
- **An account switch drops the previous account's pages from the reporting tab** (the e-mailed link of another
  address; `AuthStateComponent.change` = `.account`): the reporting page's stack keeps its first screen (the tab's
  account-free page - the You page - fetched again on Back, class C) and the reporting page with what is above it
  (`TabStartOver.keptAfterAccountSwitch`). Reported from a sheet (a legacy account's "Set a fresh password?" after the
  link): the drop waits until the sheet is gone and then works on the tab's own stack, its top standing for the
  reporter. Android: its own PR (#621).

## One screen for one list (2026-12-15)

A link that shows the **same list** longer, filtered or sorted replaces the screen in the apps
(`data-turbo-action="replace"`, the web unchanged). Pushed, every tap is a new screen that keeps a picture of the one
before: on "All puzzlers" a player tapped Show more about 20 times on release day, had 20 screens to go Back through, and
iOS took the memory of the other tabs (Sentry `IOS-3`). Back now leaves the list. Done: "All puzzlers" and the country
pages (Show more, period, Solo/All, filters, clear). Works in every installed build. Walked on production before the
change (iPhone 17 simulator): three taps on Show more = four Backs to leave. Pin: `PlayersDirectoryControllerTest`.

Since 2026-12-24 the shared filters do it wherever they are the page's address (`filters/_pill`, `_bar`, `_sheet`): All puzzlers,
Records, Level, "What should I solve next?", puzzles needing improvement and My data. An order's links pass it themselves.
Since 2026-12-28 also the period of Level and Karma, a vote in the list of requests (on the web too: the list's filters change the address without
telling Turbo) and Block in a player's ⋯, whose page is gone afterwards.
None of these pages is a tab's first screen (`NativeTabController`): a tab that starts on a list with such filters must not
replace it, Android goes blank ("The add flow"). The puzzle database and the own profile filter without a visit.

## A message after a form (2026-12-28)

"Saved" was lost in both apps wherever a form leads back to the screen it was opened from (seen on editing a hidden result
from the puzzle's page). Turbo follows the redirect itself, so the answer is rendered - and takes the flash message out of
the session - before the shell decides where it goes. Its address is the screen before: the shell goes back, throws the
answer away and loads the page again. The change is there, the message is not. Android starts one visit, the way back. iOS
starts two at once (`NavigationHierarchyController.navigate`): one with the answer, for a screen that never appears, then
the pop's restore visit without it.

`assets/native_handed_message.js`, in the iPhone app and for every form (Android: "The answer stays in the page" below): the answer of a redirected form is kept for the
next visit. A visit that brings no answer of its own, to exactly that address and begun within 5 s, is that second load: the
page gets the answer's messages (the floating ones and the notices above the content, with their Undo), when it was rendered
for the same viewer (`data-msp-viewer`: signed out or another account in between, nothing is said). A visit with the answer
says them itself; only one that begins at most 1 s after its load still gets them (iOS). Any other visit forgets them, so
nothing is said on another page or twice. Going back asks for a list with the search and filters it was left with, the form
leads to it without them: for a visit back the same path is enough. On the server nothing changed: it cannot know which answer a shell shows.
Pin: `NativePageCacheScriptTest::testAMessageAfterAFormReachesThePageThatComesBack` and `…ReachesASearchedList`, on the real Turbo.
Not covered: a form with `data-turbo="false"` (the app loads its answer itself).

## Back after a form that leads on (2026-12-29)

A form that leads back to the page under it is no problem: both libraries go back by themselves. A form that leads to **another**
page laid that page over itself, and Back showed the form again, empty, as if nothing had been saved. Three repairs, all from the
server, so every installed version has them after its next start. The website leads where it always did.

- **"Don't show this result yet" and "Puzzle to collection"** (`PuzzleAddController`, `NativePathConfiguration::AFTER_FORM`): in the apps
  these saves lead to the profile and to the collection with `?added=1`. Only that address is a `form_result`, so it takes the form's
  place (over the Add tab's root form it is pushed, as after a result). Not the pages themselves: opening a collection from the library
  would then replace the library. Not `replace` on the form: it is also the Add tab's first page, and Android goes blank there. The
  profile is named directly, "my profile" would lose the mark on its way. **Nothing on the server reads the mark**: loading the page
  again does nothing, and neither the canonical address nor a shared link carries it.
- **`query_string_presentation: replace`** (Hotwire's own property) stands on the marked address *and* on the plain one of the same
  pages (`FORM_LEADS_TO_ROUTES`). Both libraries compare addresses by the property of the one that is asked for, and then by the path
  only. On the marked address: "Add puzzle" on a collection's page, saved into the same collection, still goes back to it. On the plain
  one: a form on the marked page (edit the collection) leads to the plain address and stays on the page, it does not lay the same page
  over itself. The buttons of "Hidden for now" go back to the marked address itself (`HiddenResultReturn`): the change of address was
  a change of screens, white for 0.3 to 0.5 s after "Show now". The price: a plain link to a collection that lies directly below with a search goes back to
  it as it was left. An address with another query is a page of its own, as before.
- **Which apps read it:** every version of ours, 1.0.0 included: they were all built with Hotwire iOS 1.3.1 (`URL+Compare.swift`, from
  1.2.1 on) and Hotwire Android 1.4.1 (`NavigatorRule.locationsAreSame`). `form_result` needs our own add flow (WP13). An app that
  starts without a connection has the rules it was built with, and one that was running during the deploy those of its start. There the
  marked page lies over the form as before - also when the form was opened from that collection, where the app used to go back by itself.
- **A save never shows the old page**: a sent form empties the kept copies, so the page an app goes back to is loaded again. "As it was
  left" is its address, not its picture.
- **"Finish your profile"**: Save and "Later" lead to `/recede_historical_location`, back to the page the form was opened from. It
  led to Home, a second one over the first. The empty answer in between does not use up the message
  (`NativeHistoricalLocationController`), the page that is loaded then says it. After signing up the page before is the one with the
  choices, so there Home comes, in place of the form (`?from=welcome`, `data-turbo-action="replace"`).
- **The first message to somebody**: its address leads to the conversation from then on, so Back opened the same conversation
  again. In the apps the conversation takes the form's place (`data-turbo-action="replace"`), from a player's page and from an offer.
- **Known price**: "Add puzzle" on a marked page takes that page's place, so leaving a half-filled form goes one page further back. On
  Android for every add form, on the iPhone for the blank one only (the own profile without a result).
- Pins: `PageAfterFormTest` (its table has every address of the three pages in six languages with all its properties);
  `NativePageCacheScriptTest` (message and fresh page after the marked address); `NativeContractTest` keeps the property. Left: `docs/TODO.md` "Back after a form that leads on".

## The answer stays in the page (Android, 2026-12-29)

A player with more than 1,500 puzzles in one collection got "isn't responding" each time a puzzle was added to it, then the
app ended. The form leads to the collection. Turbo follows that redirect itself and holds the new page as text when it asks
the app to open it (`visitProposedToLocation(location, { response: { responseHTML } })`). Hotwire Android 1.4.1 takes the text
over its message channel as JSON inside JSON, turns it into objects, writes it as JSON twice more and hands it back to the page
in `evaluateJavascript` - all on the main thread. **It never reads it.** With 1,600 puzzles the page is 21 MB of text, and the
copies are more than the 192 to 256 MB an app may use. Reproduced on the emulator with 1.3.1 and 1.4.0
(`OutOfMemoryError` in Gson, and "Input dispatching timed out" before it).

`assets/native_kept_answer.js`, in the Android app only, for every proposal that brings an answer (a form, a redirect Turbo
follows, a Turbo frame that becomes a page): the app is asked without the text, and the one visit it starts for that address
gets the status and the text back in `navigator.startVisit`. **What crosses is the same few words whatever the page's size.**
It wraps the adapter, not `navigator.proposeVisit`, because a redirect on an ordinary visit goes to the adapter directly.

- **The text is held once and let go at once**: when the page it belongs to is shown, by any other visit or proposal, or 10 s
  after the proposal. The 10 s count only while the page can be seen: whoever saves and leaves the app finds the page on the
  return. A page longer than 5 million characters is not held at all, the app's visit loads it again.
- **It falls back to loading the page**, never to sending the form again: too late, too long, another address, another
  person's page loaded in between (`msp-page-cache-viewer`), an app started anew.
- **The message of the form is said once**: by the text itself, or on the page loaded instead. Its words (never the page) wait
  up to a minute in `localStorage` (`msp-form-message`), which every web view of the app shares, for the page of that address
  and the person of that answer. So it survives a screen the app shows first, and a page that opens in another tab than the
  form's (a result saved in Add while somebody already looks at Home: `AddFlow.kt` opens it in the tab in front). They are read
  from both ends of the text: the list between them may be megabytes. On the way back to the screen before (see "A message after
  a form") this script does it on Android, so no second copy of the text is made for it.
- One web view per tab on Android, its sheets included (`Navigator` makes the only `Session`); the ☰ menu has its own.
- **Not on the iPhone**: Hotwire iOS 1.3.1 carries the text too, but reads it (a cold boot shows it with `loadHTMLString`, and
  `redirected` decides whether a sheet closes), so the same script would break something there.
- An app version does not matter: the repair is in the page.
- **The app does it too, from 1.5.0 on**, so it does not hang on a script of the website: `AnswerStaysInPage.kt`
  puts `assets/js/answer_stays_in_page.js` into Hotwire's own `turbo.js` when Hotwire runs that in a page
  (`MspWebView.evaluateJavascript`), between the adapter and its registration. It changes the adapter's class, so the website's
  wrapper lies around it and takes the text first; alone it gives the page back the same way, without the care for messages.
- **Before an update to Hotwire 1.5.0** (2026-12-22, read, not used yet): it does not cure this, the text still goes through the
  app, and it now uses it there: a form that leads to the screen before shows the answer instead of loading the page again (its
  #242). With the text taken off, the page is loaded again and the message said by our script, as today: to be walked then. The
  JVM test `AnswerStaysInPageTest` reads the packed library and fails when the lines we rely on are gone.
- Pins: `NativePageCacheScriptTest::testThePageAFormLeadsToDoesNotGoThroughTheApp`, `…testWithoutTheKeptPageTheVisitLoadsIt`
  `…testTheMessageWaitsForItsPageInAnyWebView`,
  `…testTheAppKeepsThePageWithoutTheWebsitesScript`, `…testTheAppsScriptTakesNothingFromTheWebsites`
  and `…testAMessageReachesThePageAndroidGoesBackTo`.
- Not cured by it: how long a very long page takes to draw. Lists have to stay bounded on the server.

## Navigation timing (2026-12-05)

Step 2 of the no-blip proposal (research outside the repo, 2026-12-05): until now every number about how long an app
user waits after a tap was a model (server time + published network times + an assumed ~100 ms render). This measures
it in the apps' pages, server side + page JS only - no app build.

**What is measured** (inline ES5 script `<script data-native-nav-timing>` at the end of `base.html.twig`, apps only,
`{%~` so the web stays byte-identical; one set of listeners for the web view's life - Turbo runs the script again on
every visit):

- **Turbo visits inside a web view** (`kind=visit`), from `turbo:load`'s own `detail.timing` (Turbo 8: `visitStart`,
  `requestStart`, `requestEnd`, `visitEnd` - `visitEnd` is recorded right after the render is reported to the shell,
  i.e. the moment both shells lift their blank cover / screenshot). Fields: `action` (`advance` / `replace` / `restore`
  = Back), `source` (`tap` - a `turbo:click` up to 5 s before the visit, the link's proposal to the shell and its push
  included; `form` - a `turbo:submit-end` up to 2 s before it, timed from `turbo:submit-start`, the POST included;
  `other` - the shell, Back, a script), `tap_ms` (source → visit start = the shell's proposal round trip),
  `fetch_ms` (request), `render_ms` (response → drawn), `total_ms` (source, or the visit start, → drawn), `preview_ms`
  (→ a snapshot preview drawn; only once the snapshot cache is on). A redirect Turbo follows is one wait from the first
  visit (no `fetch_ms` / `render_ms` then). Back never takes a tap's time.
- **Cold loads** (`kind=cold`): the web view's first page (a tab's first screen, a modal's first page, a reload) from
  `PerformanceNavigationTiming` - `response_ms` (first byte, redirects included), `dom_ms` (DOMContentLoaded end),
  `fcp_ms` (first contentful paint - taken after the load, waiting up to 5 s for the paint entry; left out when
  the WebView reports none), `navigation_type`. Times from the navigation's start
  inside the WebView: the shell's own work before it (building the tab, the web view) is not in it.
- **`hidden_ms`** on every sample: how long the document was hidden while it was measured - the app in the background
  mid-visit, a tab iOS loaded in the background (`TabPreload`), or a shell hiding the web view for a moment while it
  moves it to the pushed screen (both shells move one web view per tab; whether that flips `visibilityState` was not
  checked on a device). Kept and flagged rather than dropped, so a wrong guess shows in the data: read the count by
  `hidden_ms` first, then filter (e.g. `context_hidden_ms < 500`).
- **Not measured**: a document first loaded at another page (the script came with a later visit), Turbo frames and Live
  Components (only their page's visit), the Android shell's own tab build before its WebView loads.

**Limits**: samples go in batches of at most 10 with `navigator.sendBeacon` (fetch `keepalive` as the fallback) when the
page is left (`pagehide`), 3 s after it went hidden (cancelled when it is shown again before - a shell moving the web
view must not cost a report per visit), or 2 s after 10 have gathered; at most 100 per web view's life.
`POST /native/nav-timing` (`NativeNavTimingController`): app user agents only (404 to the web), 4 KB, 10 samples per
report, `native_nav_timing_ip` 60 reports / 15 min per IP (over it: dropped, still 204), no CSRF (it changes nothing).
`NativeNavTiming` cleans each sample: known kinds / actions / sources only, whole milliseconds in 0-60 s (else the field,
or for `total_ms` / `response_ms` the sample, is dropped), parts longer than the whole drop the sample, a cold load's
milestones only after its first byte, `hidden_ms` capped at 60 s. The JS error beacon's Sentry scrubber
(`NativeJsErrorSentryGrouping::WITHHELD_BODY_PATHS`) withholds this beacon's raw body (the pages' paths) from any Sentry
event raised while it answers.

**Labels, and what is never kept**: the **route name** (`NativeRouteName` from the path - the path itself is never
logged; `unknown` when it is no page of ours), the platform, the app version and build (user agent), and a **region**
(`NetworkRegion`: `europe`, `north_america`, `latin_america`, `oceania`, `asia`, `middle_east_africa`, `unknown`) from the
signed-in player's profile country, else the country of their profile time zone; guests are `unknown`. No GeoIP
database exists, none was added. Never the IP (only the rate limiter's key, hashed in the cache for 15 min), the player
id, an e-mail, the path or a query. North America is one bucket - the profile country cannot tell the coasts apart
(US East ~96 ms vs West ~142 ms RTT).

**Where it lands**: one **info** line per sample, message `App navigation timing`, on the log channel `native_timing` -
its own prod stream handler (outside fingers_crossed, so every line arrives) and excluded from the Sentry issue handlers
and breadcrumbs (`SentryMonologHandlersTest`). Loki keeps 30 days. No table, no migration.

**Reading it** (Loki on lily, `docker inspect loki`, port 3100; `/loki/api/v1/query` with `time` = now). Fields after
`| json` are `context_<name>`:

```logql
# first: how much was measured while hidden (a shell flipping visibility on every push would show here)
sum by (context_platform, context_kind) (count_over_time(
  {app="myspeedpuzzling"} |= "\"channel\":\"native_timing\"" | json | __error__="" | context_hidden_ms > 0 [7d]
))

# p50 / p90 tap → drawn content of visits, per page type × platform × region, over the last 7 days
quantile_over_time(0.5,
  {app="myspeedpuzzling"} |= "\"channel\":\"native_timing\"" | json | __error__="" | context_kind="visit"
  | context_hidden_ms < 500 | unwrap context_total_ms [7d]
) by (context_route, context_platform, context_region)
# the same with 0.9; add context_action to see Back (restore) apart; context_source="tap" for taps only

# how many samples stand behind each row (read the quantiles only where this is not tiny)
sum by (context_route, context_platform, context_region) (count_over_time(
  {app="myspeedpuzzling"} |= "\"channel\":\"native_timing\"" | json | __error__="" | context_kind="visit" [7d]
))

# cold loads: first contentful paint (or context_response_ms / context_dom_ms)
quantile_over_time(0.9,
  {app="myspeedpuzzling"} |= "\"channel\":\"native_timing\"" | json | __error__="" | context_kind="cold"
  | context_hidden_ms < 500 | unwrap context_fcp_ms [7d]
) by (context_route, context_platform, context_region)

# where the time goes: the server + network part vs drawing
quantile_over_time(0.9, {app="myspeedpuzzling"} |= "\"channel\":\"native_timing\"" | json | __error__=""
  | context_kind="visit" | context_hidden_ms < 500 | unwrap context_fetch_ms [7d]) by (context_route, context_platform, context_region)
```

A field that was not measured is left out of the line, so `unwrap` of it skips that line (no zeros). Tests:
`NativeNavTimingTest` (controller - app accepted, web refused, garbage, the 10-sample cap, the rate limit, region,
nothing personal logged; and the value), `NetworkRegionTest`, `NativeNavTimingScriptTest` (runs the rendered script
under node, `tests/native-nav-timing-harness.js`: tap / Back / form / frame form then tap / redirect / a short hide /
background / preview / batches / cap / background tab / late or no first paint), `SentryMonologHandlersTest`,
`NativeJsErrorSentryGroupingTest`. The LogQL above was not run against production yet (no app traffic before the
deploy).

## Page cache, stage A (Jan 2026-12-05)

Step 3 of the no-blip proposal (research outside the repo, 2026-12-05), staged: this is stage A. Back to a page the
player has just left shows that page at once - no request, at the place it was left, with what they opened (an FAQ
answer) still open - instead of Hotwire's frozen screenshot followed by a fresh copy ~1 round trip later. Server + page
JS only: it works with the installed shells (iOS 1159, Android 1167). It reverses V1-PLAN's "no snapshot cache while iOS
is on Hotwire 1.3.1" with Jan's OK ("do what you can, staged and tested").

**Freshness classes** (Jan): **A** instant from the copy, no refresh; **B** instant, then refreshed in place by a
morphing refresh ("Page cache, stage B" below); **C** always fresh, the
default for anything not listed. One list on the server, `NativeSnapshotPolicy` (beside `NativePathConfiguration`):
`base.html.twig` renders `turbo-cache-control` from it - `no-preview` for an A page in a shell that advertises
`top-bar` and `nav-badges` (the top bar draws count badges only with both), `no-cache` for everything else, the web and older shells (byte-identical web output). `no-preview` means
Turbo uses the copy for a **restore** visit only, never as the preview of a forward (advance) visit. Which taps are a
restore is the shells' call:
- Back (both shells), and Hotwire's "the previous page" - a link or the ☰ sheet to the page right under the current one
  pops to it (both shells) - show the copy;
- a link in the page to an A page further down the stack: a fresh load as before (walked on both);
- **iOS only**: a page opened from the ☰ sheet starts as a restore visit of the new screen (Hotwire iOS's sheet hand-off),
  so an A page seen in this tab in the last 10 minutes appears from its copy - at the top, what was opened still open.
  Android loads it fresh. Within A's promise (minutes old is fine), and it is the way most A pages are reached on iOS.

Previews stay off because they blink on iOS with the installed shells: `LoadingState.pageRendered` fades in every render
on a screen without a page screenshot, so the preview fades in during the push and the fresh page then flashes white and
fades in again (walked with `content="cache"` on the iOS simulator; a shell change). The meta's *name* stays on every page
(the shells' `BlockCheck` recognises our pages by it).

**Class A** (`NativeSnapshotPolicy::INSTANT_ROUTES`, the reason per route there): `faq`, `guides` and the six guides
(their numbers come from the solve-time distribution cached for 6 hours), `data_deletion`, `contact`, `for_developers`
(only signed in or not differs; a change of viewer drops every copy). Considered and left out on purpose:
- `puzzle_detail`, `player_profile`, `brand_puzzles` / `brand_pieces_puzzles` (solved-N-times counters, the leaderboard
  Live Component, the viewer's own times and collection badges, the live activity feed and charts on a profile) - B;
- `puzzle_brands` (brand and puzzle counts grow with catalogue approvals) - B;
- `brand_easiest_puzzles` / `brand_hardest_puzzles` (members see a different scope; an in-app purchase is a fetch, not a
  form) - later;
- `terms_of_service`, `privacy_policy` - they open in the sign-up sheet (`MODAL_READING_ROUTES`), and sheets stay C;
- the More page / menu sheet (the player row, the account's links; another stream is reworking them) - C.

`NativeSnapshotPolicyTest` keeps every form, clock, live page, sheet, download, redirect of the apps and every GET with a
side effect (`NEVER_INSTANT_ROUTES`: notifications, the notifications dropdown, the chat thread, Messages, Home, Recent
activity, membership, the add form, the stopwatch, live standings ...) out of A; `NativeSnapshotCacheTest` renders the
A pages with both current shells (`no-preview`), the web, TestFlight 1.0.0 and a top-bar shell without `nav-badges`
(`no-cache`), and C pages in the apps (`no-cache`).

**The rules that keep the copies honest** (`assets/native_page_cache.js`, apps only, installed by `app.js`):
- **Hotwire iOS #276** (open upstream, fix PR #268 unmerged): a visit that already carries a response - a GET form's
  answer, the target of a redirect Turbo follows - renders a cached copy of its URL instead of the response and never
  completes (`loadCachedSnapshot` cancels the response's render). Both shells' adapters start every visit, Back
  included, through `Turbo.navigator.startVisit`; the module wraps it, and a visit with a response never meets a copy.
  A redirected fetch answer drops the copies at once, and the page left during that visit is not kept (a redirect back to
  the page just left: Android's navigator pops to the previous screen and restores it, which must load fresh - seen on
  the emulator). With `no-preview` a forward visit never uses a copy anyway; the guard is there for stage B.
- **Every WebView drops its copies** (each tab and the sheet have their own): on any Turbo form submission
  (`turbo:submit-start`, any method - except a GET form answered with a Turbo Stream into the page, the full Times
  boards' reveals: `answeredInPlace()`, "Times boards as B"), any Live Component action (`request:started` with actions; a re-render without an
  action does not count), and any change of the viewer (the `data-msp-viewer` of the apps' `msp-native-auth` meta:
  player id + `:member`). A generation in localStorage (`msp-page-cache-generation`) is read at every visit's start, on
  the `storage` event and when the page is shown; each fresh page is stamped on `<body>` with the device clock, the
  generation and the viewer (`data-msp-fetched-at`, `data-msp-generation`, `data-msp-viewer`), and a copy of another
  generation or viewer is never stored or used - whatever order Turbo stores the page left and fires the next page's
  events in. Sign-in and sign-out also restart the other tabs (auth-state), as before. Plain `fetch()` POSTs of a
  Stimulus controller do not drop copies: no A page depends on one.
- **Fail closed**: a localStorage write that fails (full, switched off) - the other WebViews cannot be told any more, so
  from then on nothing is kept and every visit drops this WebView's copies; a Turbo without `navigator.startVisit` or
  the snapshot cache object the rules read (an upgrade) - every page loaded calls `Turbo.cache.exemptPageFromCache()`.
  An exception in the visit hook never stops the visit.
- **Age cap**: a copy older than 10 minutes (from the device clock when the page arrived fresh; a restored copy keeps its
  age) is dropped before any visit starts - lines up with the 15-minute reload of `pwa_lifecycle_controller.js`.
- **The copy is cleaned, never the live page** - the shells also ask Turbo for a copy when a screen merely disappears
  (a tab switch; iOS `visitableViewDidDisappear`, Android `onDestroyView`), and the player comes back to the same live
  page, so nothing is closed or torn down on `turbo:before-cache`. The copy gets: open dropdowns closed (Popper's styles
  off), tooltips / popovers removed, flash messages and toasts removed, a scroll lock on `<body>` that no open overlay owns
  taken off (`stale_scroll_lock.js` - it came back with every Back: crash-reporting.md "Page does not scroll", round two),
  `data-msp-snapshot` on `<body>`. A page is **not
  kept at all** (Back loads it fresh) with the search open, a Bootstrap modal (`#modal-frame`), an offcanvas or a
  `<dialog>` open, a busy Live Component (`aria-busy`, `data-live-is-loading`), a flatpickr that shows the day in a
  second input, or a field the player changed (a select counts as changed only when its selection differs from the
  browser's own default). TomSelect pickers and flatpickr calendars are taken back to the plain field in the copy
  (stage B: the `.ts-wrapper` / `.ts-dropdown` / `.flatpickr-calendar` removed, `tomselected` and its `tabindex="-1"`
  off) - their controllers build them again on the restored copy, as on any render. Charts, countdowns and Live
  Components reconnect on the restored copy like on any render (a cloned `<canvas>` is blank and redrawn).
- **Badges**: a restored page never reports the counts it was rendered with. The shells keep every report in one store
  shared by all tabs (`NavBadgeStore`) and a button sent without a number is drawn without a badge (both 1159 and 1167),
  so `native_nav_buttons_controller.js` mirrors every count it sends in localStorage (`msp-nav-badge-counts`); a page
  with `data-msp-snapshot` sends those, then asks `GET /native/unread-counts` (at most every 15 s across the app).

**Loading state and timing**: Back with a copy skips the shells' loading state by Hotwire's own rule (`hasCachedSnapshot`
- no spinner, no logo); the copy renders under the screenshot with Turbo's restored scroll position, and iOS does not
fade it in (the screen left had a page). The navigation timing beacon records such a Back as `action: restore` without
`fetch_ms` (e.g. 36-46 ms against 450-500 ms for a fetched visit at 350 ms latency, local walk); `preview_ms` stays empty
in stage A (no previews). A link from the ☰ sheet to the page right under the current one is Hotwire's "previous page" -
both shells pop to it, which now restores the copy.

**Walked 2026-12-05** (iOS 26.1 simulator + Android API 36 emulator, Debug builds of main's shells against a local
server behind a 350 ms proxy; before = the same server with the policy switched off; recordings outside the repo; the
iOS GET-form, redirect, Add, badge, search, modal and sign-out cases ran before "the page left during a redirect is not
kept" was added - its harness case and the Android redirect walk ran after):
- Back to the FAQ (answer opened, scrolled) from a guide: before - the frozen screenshot ~0.4 s, then the refetched page
  with the answer closed; after - the FAQ at once, at the same place, the answer open, no request (both platforms). On
  the restored copy: another answer opens, the search Live Component finds puzzles.
- Forward to a page with a copy: an in-page link - fetched fresh, the usual loading state (both); from the ☰ sheet - the
  copy (iOS), fetched fresh (Android). Experiment with previews on (`content="cache"`, iOS): the preview fades in, then
  the fresh page flashes white and fades in again.
- A Live Component action on the device (Home's "Last month" of the most active players): the generation changed.
- #276: a GET form to the URL of a page with a copy (iOS) and a link redirecting (301) to the page just left (iOS, Android)
  - the answer rendered, the page complete; Android's pop to the previous screen loaded it fresh.
- A result saved in the Add tab (real form, full save, recap) - the Home tab's FAQ copy from before was not used, Back
  fetched it (both).
- Sign-out from the ☰ sheet: every copy dropped; sign-in again (both).
- Messages / a conversation / Notifications stay fresh; the badge after Back: a copy rendered with 2 unread showed the
  current 1 (iOS, after reading) and a copy rendered with 1 showed the current 2 (Android, after a new message).
- Leaving with the search open, or with the feedback modal open (Help and support): not kept, Back loaded the page fresh
  with nothing open.

## Page cache, stage B (2026-12-05)

Jan: "start with page memory stage 2". Class **B** = shown at once from the copy on Back (like A), then brought up to
date **in place** one round trip later, without a blink. Server + page JS only, no shell change, works with the
installed shells (same `no-preview` copies as A, same #276 workarounds, same 10-minute age cap).

**Which pages** (`NativeSnapshotPolicy::REFRESH_ROUTES`, the reason per route there). A B page renders
`turbo-cache-control: no-preview` + `<meta name="msp-page-cache" content="refresh">` in shells advertising `top-bar` and
`nav-badges` (the meta comes from the `native_snapshot_refresh_meta()` expression on the same line - the web's bytes do
not change, not even a newline):
- `hub` (Home) and `recent_activity`: the feed and Home's lists are Live Components, re-rendered at once on Back;
- `puzzle_detail`: counters, the leaderboard (PuzzleTimes, re-rendered with the filters the player left), the viewer's
  own times and badges;
- `player_profile`: numbers, charts and lists (Live Components), the player's activity;
- `brand_puzzles`, `brand_puzzles_page`, `brand_pieces_puzzles`, `puzzle_brands`: lists with counts and the viewer's badges;
- `players` (Puzzlers): precomputed every 15 minutes + the viewer's suggestions.

Left out on purpose (C, as before): ~~the puzzle list~~ - B since 2026-12-06 ("The puzzle list as B" below). ~~Ladders~~ - the overview is B since 2026-12-06, the full boards since 2026-12-07 ("Times boards as B" below).
**Messages** - B since 2026-12-06 ("Page cache, after stage B" below); notifications, the chat, every form, clock and
live page stay C (`NEVER_KEPT_ROUTES`, `NativeSnapshotPolicyTest`). The "You" page and the profile's sub-tabs stay C.

**How the refresh runs** (`assets/native_page_refresh.js`, apps only, installed by `app.js` next to `native_page_cache.js`):
- Trigger: `turbo:load` of a page rendered from a copy (`data-msp-snapshot` on `<body>`) whose head carries the meta.
  Turbo sends no request for a restore with a copy, so the module fetches the same URL itself - a plain `GET`
  (`Accept: text/html`, `cache: no-store`), **outside Turbo's visit machinery**. Chosen over `Turbo.session.refresh()` /
  a same-URL `replace` visit: such a visit reaches the shells (`visitStarted` with `isPageRefresh`, `visitRendered`), and
  iOS `LoadingState.pageRendered` fades every render on a screen first shown from a copy - the iOS ☰ hand-off restore of a
  new screen would blink twice; a failed refresh would put the native error screen over a good copy; and it would be a
  navigation sample for the timing beacon. The plain GET is invisible to the shells, the beacon and the history.
- Live Components re-render **after the GET** (a re-render, no action - it changes nothing on the server and drops no
  copy), every loaded one except the site search: when the fresh page has the component with the **same props** and not
  as a lazy placeholder, it re-renders from that markup (its request is answered locally - **no second render on the
  server**, the same request count as a fresh page load) - only when the component has nothing unsent (no model change
  waiting for its debounce, no queued action: a filter typed during the GET goes to the server); otherwise (props the
  player changed - a filter, "show more" - or a lazy / deferred component) it asks the server with the props it has. A lazy one not loaded yet loads by itself when it
  appears. Its error is not shown (a background refresh); a 400 (a stale checksum after a deploy) reloads the page with
  Turbo's replace visit; a failed request (offline) becomes a 503 answer, so the library leaves the component free
  (it has no path for a rejected fetch - the component would stay busy). It is sent without `X-Live-Url`: the library
  answers with the page's URL and puts it into the history when the answer comes - after a tap started the next visit
  that would be the previous page's URL over the next page (iOS WebKit has no Navigation API to tell). The refresh itself
  reads Turbo's own location, never `window.location`.
- **The component is found by its id.** The library makes it from the template's file and line, so one component on two
  lines of an `{% if %}` has two ids. The puzzle database had that (deferred with a filter in the address): opened without
  a filter, filtered, Back - and the list was swapped for an empty placeholder, its place lost (iPhone, 30 December 2026).
  Now one tag with its own id, `puzzle-search` (`PuzzlesPopularViewTest`, `NativePageRefreshScriptTest`). A copy with
  another id, as from before a deploy, gets the fresh component, which loads itself.
- **States inside a Live Component**: the library keeps only the client changes it saw after its own connect - on a
  restored copy it takes the open / shown / expanded states as server HTML and a re-render closes them. So for every
  component of a restored copy, the open states (`show`, `active`, `collapsed`, `is-expanded`, `is-visible`, `open`
  classes; `open`, `aria-expanded`, `aria-selected`) of its elements are saved before each re-render that changes no prop
  (ours, the feed's own 60 s refresh) and laid back after it - only where they differ, so the library sees them as the
  player's changes from then on. A render with an action or a model change keeps the server's word. A static "show
  more" list (most active / most solved) also marks its element `is-expanded`; `live_refresh.scss` then shows the rows
  and hides the button whatever a re-render brings back.
- The answer is morphed into `<main>` only, with Turbo's own `morphElements` (Idiomorph, `ignoreActiveValue`): changed
  rows change, the rest stays the same node. Outside `<main>` - the native top bar's element and its badge counts, the
  modal frame, toasts, layers controllers hang on `<body>` - nothing is touched (since F17 the comparison launcher
  follows the fresh page - "Fresh when shown again" below). `<title>` and the head metas
  (`msp-rendered-at`...) follow the fresh page.
- Kept as the player left them, on every element the morph keeps (outside Live Components): the scroll position (a
  visible element at 30 % of the screen keeps its place, also when rows arrive above it - WebKit has no scroll
  anchoring; hidden elements are no anchor; laid back at the next frame, not after another scroll -
  "Back landed 32 pt off" below); `open` (`<details>`), Bootstrap's `show` / `active` / `collapsed`,
  `aria-expanded` / `aria-selected`; on an element with `data-controller` its `class`, `hidden`, `inert`, `style` and
  `tabindex` (compact-bar's `is-visible` + `inert`, the scope chip, spotlight `is-expanded`...); on tabs, tab panels and
  controller targets `hidden`, `inert`, `tabindex` (the Puzzlers tabs); a form with a field the player touched or the
  field in focus; TomSelect / flatpickr widgets; a loaded `<turbo-frame src>` and a `data-live-ignore` part while the
  fresh page still has them (the MSP rating card keeps the copy's content, at most 10 minutes old; it goes when the
  fresh page has no card - a profile turned private). Every list row of a B page carries a stable id ("Page cache,
  after stage B" below) - a row without one would be morphed by position.
- **Live Components are never morphed from outside**: their own morph would then keep the foreign nodes as "external"
  changes (rows doubled at the next 60 s refresh). A component the fresh page no longer has goes; a new one comes fresh.
- Fallback to Turbo's own same-URL `replace` visit (the shells treat it as a refresh of the page, no new screen; the
  beacon records it as a `replace`): a 401 / 403 / 404 / 410, a redirect, another viewer, other tracked assets (a deploy -
  Turbo then reloads), the page no longer B, `<main>` missing, an exception in the morph. **The copy stays** (at most 10
  minutes old) offline (nothing is requested while `navigator.onLine` is false), on a network error, a 429, a 5xx or any
  other status - never the native error or "network limited" screen over a good copy. An answer that comes after the
  player went on is dropped (`turbo:visit` aborts it).
- After the morph the page is a fresh page: `data-msp-snapshot` goes and `native_page_cache.js` stamps it again
  (`msp:page-refreshed`), so a later copy starts its 10 minutes from then.

**The copy of a B page** (`native_page_cache.js`, also for A): TomSelect pickers and flatpickr calendars are taken back
to the plain field in the copy (their controllers build them again on the restored copy); fields inside a Live
Component or inside such a widget do not count as "touched" on a B page - the component re-renders from its props at
once (on an A page they still keep the copy away). A field the player changed outside a component still does.

**Design questions** (the brief):
1. *Trigger*: `turbo:load` with the restored flag → own GET + morph of `<main>` (above); not a background
   `Turbo.visit(location, {action: 'replace'})`. Scroll, open `<details>` / sections / tabs, focus and typed text are
   kept (above); nothing is marked read - no B page marks anything read on GET (`NEVER_KEPT_ROUTES`); analytics:
   `PlayerActivitySubscriber` records one row per player, day and platform (a Redis marker), so the extra GET counts
   nothing twice - the same GET Back sent before the page cache; the timing beacon sees no visit (a Back from a copy is
   one `restore` sample, the refresh none; a fallback is a `replace` sample).
2. *Controllers per B page* (audited on the rendered pages): Hub - live feed (`live-refresh` 60 s: a restored copy
   starts its own 60 s, the re-render resets it), most active / most solved / statistics (lazy), `tabs`,
   `show-more-recent-activity`, `relative-time`, `row-link`, `share-image`; recent activity - the feed; puzzle detail -
   PuzzleTimes (country TomSelect, chart), `compact-bar`, `row-link`, `share-link` (stateless - a click sends
   the link; the label's "Link copied" timer belongs to the page it ran on); profile - PlayerHeader, chart Live Component with a
   brand TomSelect, PlayerSolvedPuzzles (flatpickr on its date fields), PlayerRatingProfile, RecentActivity, `tabs`,
   `scroll-tabs`, `compact-bar`, `datepicker`, `share-link`, `dismiss-hint`, the lazy MSP rating frame; brand pages and
   the directory - static lists; Puzzlers - Players:Search (Live), the scope TomSelect (`country-typeahead`),
   `players-card` (on `<body>` of every page since 2026-12-23, its layer leaves the copy), `players-scope-guess`, `players-spotlight-more`, `players-tabs` (`hidden` on its
   panels). Charts: a cloned `<canvas>` is blank and redrawn by its controller on the restored copy, a chart inside a Live
   Component is refreshed by the re-render. Inside Live Components the library would close on the first re-render what
   the player opened before the copy was taken (the review of PR #605, reproduced with the real library) - see "States
   inside a Live Component" above.
3. *Forward revisits*: restore only (`no-preview`), as stage A - previews double-fade with the iOS `LoadingState`
   (a shell change). No safe preview path without a shell change was found; the iOS ☰ hand-off already shows a copy
   (now refreshed).
4. *TODO items*: the flash cleanup removes only `main > .container > .alert-dismissible[role=alert]`; on the B pages
   that is only the flashes of `base.html.twig` and `comparison_entry/_added_flash.html.twig` (both one-time) - no B
   page has its own. Plain `fetch()` POSTs (`dismiss-hint`) and Live Component model-only writes (filters) do not drop
   copies: on B pages the refresh corrects the copy within one round trip (a dismissed hint, a remembered chart choice);
   a real write goes through a form or a Live Component action, which drop every copy. The untouched-select rule now
   ignores fields inside Live Components and widgets on B pages (above).
5. *Staleness*: the 10-minute age cap stays for B - the refresh makes the page fresh within one round trip anyway, a
   shorter cap would only send more Backs to the white loading state; the cap still bounds an offline Back.
6. *Load*: a component with the same props as in the fresh page re-renders from that page's markup, so a Back costs
   the requests of a fresh page load (the page + its lazy components), not one render more per component (Home,
   profile, the heavy PuzzleTimes). Tempo after the deploy: `/_components/*` per page view should not rise.

**Walked 2026-12-05** (iOS 26.1 simulator + Android API 36 emulator, Debug builds of main's shell code - no shell change -
against a local server behind a proxy adding 350 ms to every request; fixture data, new results inserted while away;
recordings outside the repo):
- **Home**, Back from a puzzle (scrolled): the copy at once at the same place, no blank frame, no loading logo; the feed,
  most active and most solved re-rendered; a result added meanwhile appeared at the top of the feed ~0.8 s after the tap
  (iOS). Android: the rows in view stay put; a feed limited to 4 rows drops its last row when a new one arrives above, so
  what is under the list moves up by one row - the content changing, not the scroll. Before (the same Back with the copy
  switched off on the page): the frozen screenshot ~0.6 s, then the refetched page with the lists back to skeletons.
- **Puzzle detail**: the leaderboard reordered in place (a faster time added meanwhile went to #1), "All my times" and
  Details stayed open, the compact bar stayed; Android probe: copy rendered, refreshed 0.5 s later.
- **Player profile**: the "Personal info" tab stayed selected, the four Live Components re-rendered side by side with
  the GET. The "anchored 560 → 592 px for content that grew above" noted here was no content: it was the 32 px offset of
  "Back landed 32 pt off" below.
- **Puzzlers**: the scope TomSelect came back once (one picker) and opens.
- A Live Component action on a restored Home (most active "Last month"): works, every copy dropped (generation).
- **Add a result** from a puzzle page (full save, recap) then Back: the puzzle page fetched fresh with the new time (the
  form dropped every copy). **Sign-out**: Home started over as a guest.
- Badges: every Back to a copy asked `/native/unread-counts`; the morph never touches the top bar's element. The
  refreshes requested only the page itself and `/_components/*` - nothing that marks something read.
- iOS ☰ → Latest times (a copy restored on a new screen): one fade-in of the screen, the refresh adds none.
- Found and fixed on the way: (1) the untouched-field rule refused every profile copy (TomSelect's added empty option, a
  Live Component's radio, flatpickr's calendar fields) → on B pages fields in Live Components and widgets do not count;
  (2) a Live Component answer arriving after a tap started the next visit put the previous page's URL over the new page
  (`X-Live-Url`, no Navigation API on iOS) → our re-renders send no `X-Live-Url` and the refresh takes Turbo's own
  location; (3) the re-renders run beside the GET instead of after it (one round trip less).
- A page left while one of its Live Components is still loading is not kept (busy) - Back loads it fresh, as before.

**Back landed 32 pt off (F16, 2026-12-05)** - found in the glass top bar walks (#610) and on main before it: scroll a
player profile far, push a puzzle, Back - the profile came back 30-35 pt further down than it was left (iOS every time,
Android now and then). Measured with a probe in the page (scroll position, `scrollTo` / `scrollBy` calls with their
stack, the layout of `<main>` at leaving, at the restore and every few hundred ms after; iOS 26.1 simulator and the
API 36 emulator, Debug builds of main's shells, fixtures data):
- Turbo's restore is exact (left at 1287, `scrollTo(0, 1287)`) and the copy's layout is the live page's to the pixel
  (no element of `<main>` differs in top or height): pictures reserve their space (`lazy_puzzle_image` renders
  `width` / `height` and a sized wrapper), the cloned chart canvas keeps its size. The copy is not it.
- The refresh is: the chart Live Component (`Chart:PlayerAverageTimeChart`) re-renders and the library puts its brand
  picker back as the server's plain `<select>`; ux-autocomplete's own MutationObserver builds the TomSelect again a
  microtask later. At `render:finished` the filter row wraps for that moment - `<main>` 2304.5 px instead of 2272.5,
  back to 2272.5 by the microtask. `keepAnchor` measured right there, took the 32 px for content that grew above and
  scrolled by them (`scrollBy(0, 32)`), and the layout went back - the page stayed 32 px off. Android: Chromium's own
  scroll anchoring moves too, so the two either cancel out (0) or not (32 px).
- Fix (`native_page_refresh.js`, no app build): each change (the morph, every component's re-render) takes its anchor
  when it starts and lays it back at the next animation frame (the layout has settled, nothing painted yet) instead of
  inside the morph / `render:finished`. Whatever scrolled the page in between wins and nothing is laid back: the
  player's fling (it goes on with no touch event), Chromium's own scroll anchoring, or an earlier change laid back in
  the same frame (it already moved the page for everything above - two components side by side would otherwise move it
  back); so does the player's touch, wheel or key, and the next visit. (A first version held one anchor through the
  whole refresh; with the scroll check no harness case needed it, and its release could end a newer page's hold - the
  review of #611 - so it went.)
- **Pictures turned into grey placeholders** on the same Back: a component's re-render takes the `loaded` class off its
  lazy pictures (the copy already had it when the component connected, so the library keeps the server's class
  attribute), and a picture already loaded never fires `onload` again - it stayed at `opacity: 0` over the wrapper's
  grey. The module now gives `loaded` back, in the same task, to every picture that had it when the render started and
  kept its `src` (no fade).
- Measured after (left → settled, the elements on screen at leaving vs after Back; before → after): profile iOS -32 → 0
  pt, Android -32 → 0 px; puzzle detail and Home 0 → 0 on both (their re-renders have no such picker on fixtures data).
  Pinned by `NativePageRefreshScriptTest::testBackLandsWhereThePlayerLeft` (a picker rebuilt a microtask after the
  re-render: no scroll; a row that came above: the page follows it by its height).
- Left as it was: a row that comes above the anchor *inside* a list whose rows have no id (the profile's results, a
  new fastest time while away) - the morph matches rows by position, so the anchor row keeps its place and its content
  changes; the rows the player saw move down by one row. Fixed 2026-12-06: the profile's results carry ids now
  ("Page cache, after stage B" below).

**Walked again after the review of PR #605** (both platforms, the same setup): the feed opened with "Show more", then
Back - still expanded after the refresh, the new row on top, the feed re-rendered from the fresh page's markup (no
component request); "All my times" opened on a puzzle, then Back - still open, the toggle expanded, the same scroll
position (420 px), the leaderboard from the fresh page; the Puzzlers "Most puzzlers" tab, then Back - still selected,
its panel shown, the fresh numbers in place; a 500 from the server on Back and the server unreachable on Back - the
copy stays, no error screen, no component left busy.

## Back to a list with filters or more rows (2026-12-28)

Two gaps on Back, both in the apps only (the web has no copies and knows the address):

- **"Show 50 more" and Back brought 50 rows.** That tap is a Live Component action, and every action drops the kept copies, so
  Back loads the page - without saying how many rows were shown. `assets/kept_rows.js` runs in the apps too now: the
  request of Back carries the number, the server gives them only to the same list with the same filters (`KeptRows`).
- **Filters change the address without telling Turbo or the shell.** Android asks Back for the address the screen was opened
  with: after "Show 50 more" and a search the search was gone. Turbo files its copy under that old address too: the same list
  opened twice, searched the second time, came back searched both times. `assets/native_back_address.js` remembers for each
  history entry the address its page was left with, opens that one on Back and files the copy under it.

A link to the page before (Android goes back to it instead of opening a second one) shows it as it was left too: with its
search and filters.

Only wraps `Turbo.navigator.startVisit`; no history entry is added, so Back needs as many presses as before. The pages of online
events are left out until after 28 February 2027. Pins: `BackOnTheWebTest`,
`NativePageCacheScriptTest::testBackOpensAListAtTheAddressItWasLeftWith` (real Turbo, reproduces the fault).

## Page cache, after stage B (2026-12-06)

The open items of docs/TODO.md "Apps: page cache, after stage B". Server + page JS only, no app build.

**Rows keyed by id.** Idiomorph - Turbo's outside a Live Component, the library's own inside one (the vendored
`live_controller.js` uses Idiomorph too) - matches elements by id, else by position: a row that arrives above rewrites
every row below it, the node the player looked at gets the next row's content, and an anchor inside the list follows
the wrong row. `NativePageRefreshScriptTest::testRowsWithIdsKeepTheirNodesWhenARowArrivesAbove` pins both (outside and
inside a component, with the real library): with ids the old node keeps its row, without them it is rewritten. Already
keyed before: the feed (`activity-{all|favorites|player}-{id}`), the leaderboard (`leaderboard-row-{timeId}`), the brand
and catalogue lists (`puzzle-list-item-{puzzleId}`). Keyed now (ids only, on the existing line - the web's HTML gains
the attribute and nothing else; no golden file covers these lists):
- the profile's results `_player_solvings.html.twig` - `solved-{category}-{puzzleId}` for solo, `-{teamId ?? timeId}`
  added for pairs and teams (the grouping key of `PuzzlesSorter`, never the best attempt's time: a new fastest time
  keeps its row);
- the Hub's Most active / Most solved - `most-active-{playerId}` (a private player masked for the viewer - "Hidden
  Puzzler" - gets `most-active-hidden-{rank}`: a row id never carries a hidden player's id;
  `PrivateProfileCanaryTest::testHerIdIsNowhereForStrangers` checks the Hub, its Most active board, the Puzzlers page,
  the feed and her pair partner's results for a guest and strangers), `most-solved-{puzzleId}`;
- the Puzzlers page: spotlight lists `spotlight-{active|followed|newest}-{playerId}`, This week `this-week-{playerId}`,
  suggestions `suggestion-{playerId}`, country tiles `country-tile-{order}-{code}`, the countries table
  `country-row-{code}`, the Country Cup `cup-{period}-{measure}-{code}`;
- Messages `conversation-{conversationId}`, the Requests / Ignored tabs' cards `request-{id}` / `ignored-{id}`.
`RefreshedPageRowIdsTest` renders the Hub (with its lazy components), a profile, a puzzle page, the Puzzlers page (after
the community recalculation) and Messages in an app and checks that every result row carries an id and no row id is used
twice on a page. (Form controls repeated by several components of the profile - `only-first-attempt` - are another,
older matter: each component morphs only itself.)

**Rows that arrive above during a fling stay unanchored - kept on purpose, walked.** Correcting net of the scroll in
between (`top now - (top then - (scrollY - at))`) was built and walked on the iOS 26.1 simulator: Home scrolled, the
address's state changed out of band (the banner comes or goes above the anchor, 140 pt), back to Home and a fling at
once, the Hub's answer held back by a local proxy so that the refresh lands during the momentum; `scrollY` logged every
frame from the page. Twice the same: the `scrollBy` lands a frame later (one frame without movement), then the momentum
**stops dead** - 513 → 373 and no frame after it moved (the fling was still at ~13 pt per frame); the other way
146 → 100 → 239, then still. WebKit ends the momentum on a programmatic scroll. Without the correction the content moves
by the banner's height under the finger and the fling goes on - the lesser evil (expected: nothing scrolls the page
then; only the corrected runs were measured). So the anchor is still laid back only
when nothing scrolled since the change started (`anchorKeeper`, the reason in its comment; the harness case `fling` keeps
`[0, 800]`). Android (Chromium) has its own scroll anchoring (`overflow-anchor`); iOS has none (`CSS.supports` false on
the simulator).

**Messages as B** (proposal section 6). `conversations_list` moves from `NEVER_KEPT_ROUTES` to `REFRESH_ROUTES` (and
`NEVER_INSTANT_ROUTES`: never A) - a change of the "pages Jan named" pin in `NativeSnapshotPolicyTest`, made openly:
- the list's GET marks nothing read (opening a thread does, and pushes the new count by Mercure);
- **the optimistic read on tap**: in the apps the row's link carries `data-action="conversation-list#readOnTap"` and the
  row's unread marks carry `data-unread` (classes to take away) / `data-read` / `data-unread-badge` (apps only - the web
  gets only the row id) - **only for an accepted conversation**: opening a pending or ignored one marks nothing read on
  the server (`ConversationDetailController`), it keeps its marks. Offline nothing is marked; a visit whose request fails
  (`turbo:fetch-request-error` before the next `turbo:load`) gives the row its marks back; and when the connection comes
  back (`online`) any page shown is brought up to date like a page shown again. The action runs on the link before Turbo's visit starts (Turbo starts it from the document's
  bubbling listener), so the copy Turbo keeps for Back and the shell's screenshot already show the conversation read;
  `ConversationListReadScriptTest` (the real Stimulus in jsdom) pins that the row is read when a document listener sees
  the click;
- Back shows the copy at once, the refresh brings the server's word (another conversation's message, a pending request)
  a round trip later, the list's own Mercure refresh (`conversation_list_controller.js`) goes on; the badges in the top
  bar never come from a copy (stage A rule);
- the request cards' Accept / Ignore forms hold hidden fields only (not "touched"); `conversations_list_tab` (the
  fragment the list's Mercure refresh fetches) stays never kept.

**Ladders - not yet.** PR #624 (open) changes how the boards' "Show more" and gap rows add rows (only the new rows are
sent). A B refresh re-renders every loaded `LadderTable` from its props; whether the rows a player revealed survive that
depends on #624's mechanism - decided after it merges (docs/TODO.md).

**The puzzle list as B** (`puzzles`, the Puzzles tab root; after PR #619's filter sheet):
- **Back to the copy**: with pages appended by "Show more" the copy holds them, at the place the player left.
  `puzzle_load_more_controller.js` puts a hidden mark with their number into the grid (`<span hidden
  data-msp-refresh-hold="N">`, apps only); on connect a grid with the mark is a copy - its pages are there, nothing is
  loaded again (`this.pages` from the mark, Turbo laid the scroll position back); without it the remembered pages are
  loaded as before (a page fetched fresh: the copy was not kept). The mark is a child of the grid, never an attribute of
  it: the library lays attributes a script set back over its re-renders, but replaces the grid's content as a whole - a
  filter or sort change takes the mark away with the pages (pinned with the real library).
- **Never re-rendered over appended pages**: the refresh skips every Live Component holding a `[data-msp-refresh-hold]`
  (`REFRESH_HOLD` in `native_page_refresh.js`) - on Back and when shown again; the rest of `<main>` is morphed as usual.
  The list with appended pages stays as it was: the page keeps its stamp (`data-msp-fetched-at` is not renewed by a
  refresh that held a component), so the copies' 10-minute cap counts from the list's own fetch - Back after that loads
  it fresh (and the remembered pages again); dropping the pages under the player would be the worse jump. Cost: every
  Back and every showing again (5 s apart) of a held list still sends the page's GET for the rest of `<main>` - one
  `/en/puzzle` render (watch it with the Tempo line of docs/TODO.md). The hold is asked for again after the GET, right
  before each re-render and for the stamps: "Show more" tapped while the GET ran holds the list as well.
- **"Show more" mid-load and during a render**: while a page loads the button is `aria-busy="true"` (inside the
  footer: the controller mutates only inside its `data-skip-morph` containers) - a page in that state is never kept for
  Back (`native_page_cache.js` `BUSY`); a copy kept anyway (an older shell, a race) shows the button ready again at
  `connect()` (disabled / spinner / label reset). A tap while PuzzleSearch re-renders (the library's `aria-busy` on its
  root, or the refresh's `data-msp-quiet-render` set just before) waits for that render - it puts page one's grid and
  button in place - and then loads from the button it left (at most 10 s), so no page is appended under a render that
  drops it.
- **Page one only**: PuzzleSearch is re-rendered from the fresh page. Its grid carries `data-skip-morph` (the library
  replaces it as a whole - the appended items must go on a filter change), so its pictures come as new nodes: the refresh
  gives `loaded` back to every new picture of a `src` that was shown, in the same task, before anything is painted - no
  fade-in of every picture (`showPicturesAgain`). On a restored copy the filter selects (TomSelect rebuilt) leave model
  changes behind ("" vs null), so the re-render asks the server instead of answering from the fresh markup (one
  `_components` request).
- **No loading state for a background re-render**: the library shows "Searching…" / spinners / a dimmed list during any
  re-render - `native_page_refresh.js` sets `data-msp-quiet-render` on **the root of the component it re-renders** (never
  on `<html>`: a component the player works with meanwhile shows its own spinner) and `_native-app.scss` keeps those
  loading states hidden inside it only (`data-loading="show"`, `removeClass(d-none|invisible)`, `addClass(opacity-50)`,
  a button disabled by `addAttribute(disabled)` keeps its look there and nowhere else); all B pages profit (PuzzleTimes,
  the profile's results also showed theirs when their props differed). Not for a render that carries the player's own
  change (an action, or a search typed while the GET ran, waiting for its debounce): that one shows its loading state
  and keeps `X-Live-Url` (the URL of their search is theirs); only our own renders drop it. What a restored copy's
  rebuilt pickers leave (`""` over `null` - the puzzle list's filters on every Back) is not the player's change
  (`sameValue`: null, `""` and `[]` are one "nothing chosen"): that render asks the server (the change is unsent) but
  stays quiet and without the URL. The mark goes after
  `quietCapMs` (10 s) at the latest - a hung render gives the loading state back - and with the next Turbo visit (a
  re-render whose answer never comes must not leave the next page quiet).
- Pins: `NativePageRefreshScriptTest` (a held component is not re-rendered on Back nor when shown again and the page
  keeps its stamp; a hold that came during the GET stops the re-render; a library re-render takes the mark away; the
  grid's pictures stay shown; quiet only the component and only during the re-render, never on the next page, never past
  the cap; a render with the player's change is not quiet and keeps its URL), `PuzzleLoadMoreScriptTest` (a copy loads
  nothing again and continues after its pages; a copy taken mid-load shows the button ready, the footer is busy while a
  page loads; a tap during a background render waits for it; a fresh page loads the remembered pages; a filter change
  drops the mark; the web never marks).
- Walked on iOS (26.1 simulator): "Show more" twice (46 items, mark 2), scrolled to 2600, a puzzle opened, Back - the
  copy at 2600 with 46 items, one `puzzles` GET, no `puzzle_search_items`, no component request; page one only - Back,
  recorded at 30 fps: the cards and pictures stay, no fade, no "Searching…" (it showed before the quiet render).
- Walked again after the review fixes (iOS 26.1 simulator, 2026-12-06): "Show more" (40 items, mark 1), scrolled to 2600, a
  puzzle, Back - the copy at 2600 with 40 items, one `puzzles` GET, no component request; page one only, Back - one
  `puzzles` GET + one `_components` request (the pickers' `""` over `null`), PuzzleSearch's root alone carried
  `data-msp-quiet-render` for its ~60 ms render (`aria-busy` on it), no loading state visible, `<html>` never marked.

**Tempo** (`/_components/*` per app page view on B pages must not rise) can only be read with real traffic after a
release - left open in docs/TODO.md.

## Fresh when shown again (Jan's F17, 2026-12-06)

Jan (iOS build 1191, a new account with an unverified address): the "Send the link again" button on the warm banner
had no background; and after he verified the address in Safari, the banner stayed on every tab of the app - Home, the
Me tab, Puzzles - until a pull-to-refresh. His rule: "never display stale data - after serving from cache check the
data freshness in the background and update the data".

**The button** (web too, Jan asked; since 2026-12-24 the banner is a notice with its white button and `btn-on-alert` is gone):
`btn-on-alert` (`components/_alert.scss`) - white on the alert's tint, the dark
outline kept, a light grey under the finger with the text staying dark (Bootstrap's outline-dark turned it dark with
white text). Only the class changes in the web's HTML.

**Why the banner stayed** (measured with a probe in the page on the iOS 26.1 simulator and the API 36 emulator, Debug
builds of main against a local server):
- The banner is inside `<main>` (so a stage B morph would have taken it away), but **nothing asked the server**: a tab
  switch is no visit (each tab keeps its own WebView and its page), coming back from Safari neither; stage B runs only on
  `turbo:load` of a restored copy (Back), and `pwa-lifecycle` reloads only after 15 minutes hidden. The only freshness
  check on foreground was the badge counts (`native_unread_counts`).
- The Me tab's root (`native_you`) and the Puzzles tab's root (`puzzles`) are class C: never refreshed in place at all.
- **iOS** fires `visibilitychange` on every tab switch (the tab left `hidden`, the tab shown `visible`), on background and
  foreground (the tab in front only), and a preloaded tab loads `hidden`. **Android did not**: Hotwire hides only the
  tab's container, which a WebView does not see - every tab's page stayed `visible` (also the preloaded ones), a tab
  switch fired nothing, and on foreground all four tabs turned `visible` together.

**What changed**:
- `native_page_refresh.js` (apps only): a page that becomes visible again (`visibilitychange`) - and a kept class A copy
  restored on Back - fetched longer ago than `SHOWN_AGAIN_AFTER_MS` (5 s) is brought up to date in the background, with
  no Turbo visit (no loading state, no screenshot, no timing sample, no scroll jump - the stage B anchor keeper):
  - a page carrying the refresh meta - class B, and the C pages of `NativeSnapshotPolicy::REVISIT_ROUTES` (`native_you`:
    no Back copy, but refreshed when shown again; static tiles, a sign-out form with hidden fields only) - by the stage B
    refresh (GET + morph of `<main>`, components re-rendered, busy forms kept, falls back / keeps the page as stage B);
  - **any other page only by its account notices**: the e-mail banners sit in `<div id="msp-account-notices">` in the
    apps (`_account_notices.html.twig`, the region only for `is_native_app()`, the web's bytes unchanged - checked by
    diffing the rendered hub and FAQ), and `GET /native/{locale}/account-notices?return=<page>`
    (`NativeAccountNoticesController`, `#[OnlyInNativeApp]`, `no-store`) answers that region alone, morphed in. The page
    itself is never fetched again for this: no second GET of a page that marks something read, of a form, a clock or the
    puzzle list (its appended pages), no flash message used up. `return` (validated by `ReturnUrl`) is the page the
    banner's "Send the link again" comes back to.
  - Never while something is open over the page (a modal, offcanvas, dialog, the search) or a Live Component is busy;
    never two at once per page (a stalled one holds the next back 20 s at most); at most one per 5 s per page (the time
    of the last one asked counts, also when it failed - an offline phone does not retry on every switch); never while a
    Turbo visit is on its way (a tapped link, Back, pwa-lifecycle's 15-minute reload proposed on the same event - the
    visit brings the page; one the shell never starts here holds nothing back after 3 s); never for a page hidden less
    than `MIN_HIDDEN_MS` (1 s) - a screen pushed or popped in the same tab moves the WebView, which may hide it for a
    moment, and that is no "shown again"; nothing while `navigator.onLine` is false.
  - Flash messages still on the live page stay through the morph (an id of their own for the morph, so Idiomorph does not
    morph them into the next anonymous container); a copy has none anyway.
  - Outside `<main>` the fresh page also brings the **comparison launcher** (`.comparison-launcher` + its spacer, the
    body's `has-comparison-launcher`) - replaced only when it differs (its faces' `loaded` and `is-new` ignored); it was
    the one server-rendered part out there that a player's action in another tab changes. The top bar, its badges (own
    path), the modal frame, toasts, the bridge elements and the members modal (a membership change is a viewer change:
    the stage B fallback visit) stay untouched.
- **Why 5 s**: a tab switched away and straight back cannot have missed anything worth a request - rapid switching sends
  none - while anything a person does elsewhere (verify an e-mail, save a result in another tab, look at a message in
  another app) takes longer. The threshold counts from the page's own fetch (`data-msp-fetched-at`, stamped again after
  a refresh), so a refreshed page is not fetched again on the next switch. A preloaded tab first opened more than 5 s
  after its hidden load is refreshed once - the page waited in the background, the rule is the same.
- **Android shell** (`ShownAgain.kt`, bridge component `shown-again` - a name only): on a tab selected
  (`setOnTabSelectedListener`, with the tab the bar reports) and on the app back in front (`onStart`) the page of the
  tab in front gets `document.dispatchEvent(new Event('msp:shown-again'))` (`evaluateJavascript`); a page in a shell
  advertising `shown-again` takes only that event as "shown again" and ignores `visibilitychange` (its WebView reports
  `visible` while its tab is hidden, and every tab's turns visible together on foreground). No minimum hidden time for
  the event: the shell sends it only for a real switch or foreground. The WebViews are never paused: a first version paused
  the hidden tabs' WebViews (`WebView.onPause()`) so that `visibilitychange` would fire, but the review of #618 found that a
  paused WebView commits no frame - Hotwire 1.4.1 reports `visitRendered` through `postVisualStateCallback`, so a hidden
  preload or a hidden start-over after a sign-in would keep the loading layer and the first tap would fade in (the blip
  the preload removes), and the effect on media / camera was unknown. Unit test `ShownAgainTest`, pinned as an Android
  component in `NativeContractTest`. **Needs an Android build**; installed Android builds keep the foreground refresh of
  every tab (each tab's page turns visible on foreground - one request per tab older than 5 s), not the tab-switch one.
  iOS needs no build.
- **Review of #618**: a live page shown again is never reloaded by Turbo - where a copy after Back falls back to Turbo's
  replace visit (a deploy's new assets, 401/403/404/410, a redirect, another viewer, a morph that failed) and where a
  component's stale checksum reloads the copy, a page shown again gets only its account notices (a deploy's reload is
  pwa-lifecycle's, guarded against touched forms); an open menu / popover / tooltip (`.dropdown-menu.show`...) skips the
  refresh like a modal (the morph would take Popper's inline style away); a stalled refresh ending late no longer clears
  the mark of a newer one (a token per run).

**Walked** (iOS 26.1 simulator, API 36 emulator; Debug builds of this branch against a local server with fixtures; a
player whose address is unverified; the address verified in the database while the app runs; recordings outside the
repo): before (the page JS of main) - the banner stayed on the Me tab, Home, Puzzles and after background + foreground;
after - switched to each tab 6+ s later, the banner was gone 1.5 s after the switch on Home (`hub` GET + morph), Puzzles
(`native_account_notices` only) and Me (`native_you` GET + morph), on both platforms; foreground after 6 s: only the
tab in front asked (iOS, and Android with the first, WebView-pausing build), the banner came back when the address was made
unverified again. A frame-by-frame recording of the iOS switch (20 fps) shows the tab's page at once, then the banner
coming in ~0.4 s later - no white frame, no loading logo. In-tab navigation on iOS (a feed row pushed from Home 6+ s
after its load, then Back): no `visibilitychange` at all on push or pop, one `puzzle_detail` GET for the push and one
`hub` GET for Back (stage B) - no request of this feature; `MIN_HIDDEN_MS` and the pending-visit check guard the case
where a shell's WebView move does hide the page for a moment. **Android, the `shown-again` build after the review** (API 36 emulator, same setup): sign-in from Home - every tab
started over signed in; a cold start, 4 s, then Puzzles and Me tapped (recorded at 30 fps) - each page whole at once, no
loading logo, no fade (a few white frames while a preloaded tab's WebView draws for the first time, as before); the
address verified meanwhile - Puzzles (`native_account_notices`), Me (`native_you`), Home (`hub`) each lost the banner
1.5 s after the switch; background, un-verified, foreground 6 s later - only Home asked (`hub`), the hidden tabs did not
(the event came on the activity's start before the WebView was visible: it counts once the page is - found on this walk);
Back within a tab (a feed row from Home, then Back) - one `puzzle_detail`, then one `hub` (stage B), nothing else; a
running stopwatch in the Puzzles tab, 20 s on Home, back - still running (+26 s), not reloaded, only the notices came
(the banner went). Not walked: a camera page in a hidden tab (nothing is paused any more). Pins: `NativePageRefreshScriptTest` (shown again: morph,
notices only, threshold, rapid switching, overlay, an open menu, Turbo's visit proposed, typed text kept, the launcher,
a flash kept, a class A copy's notices, the Android event - also before the WebView is visible -, no Turbo reload of a
live page), `ShownAgainTest`, `NativeAccountNoticesTest`, `NativeSnapshotPolicyTest` (`REVISIT_ROUTES`).

## Native leftovers, Android (2026-12-06)

- **Tab labels at 320 dp** (F23): an item is 64 dp wide there (a small phone, or a 360 dp phone with Display size
  "Large") and "Communauté" / "コミュニティ" need ~66-68 dp at 11 sp - cut to "Communa…". `MspTabLabel` takes
  `@dimen/msp_tab_label_size`: 10 sp below 340 dp (`values/dimens.xml`), 11 sp from 340 dp up (`values-w340dp`). The bar
  ignores the font scale, so the system text size changes nothing here (re-checked at 360 dp, fr + ja, `font_scale`
  1.3: the bar is pixel-identical to 1.0, the page text grows). No shorter word was needed (ja fits at 10 sp).
- **One start-over of the tab in front** (`TabStartOver.FrontChains`): two counted reports in a row (a state change,
  then an account change) each started a `frontPoll` chain and REPLACEd the tab twice. A request while a chain waits
  joins it - its one REPLACE comes after both reports; the chain ends when the REPLACE is routed, the tab goes hidden or
  the start-over is put off, and a later report starts a new one (its page may already be the next account's).
- **Account switch** (`AuthStateTracker.recordChange` → `SWITCHED_ACCOUNT`, `TabStartOver.previousAccount`,
  `MainActivity.dropPreviousAccountPages`): the e-mailed link of another address left the previous account's pages under
  the landing in the reporting tab (Back reached them). Now, in front, once no visit runs there: `clearAll()` (the first
  screen's restore visit loads it as the new account - it stays the tab's start page) and, once that settled, the
  reporting page's URL pushed again (a plain GET; the sign-in link's own check page is never asked again - then the
  first screen only). Hidden (the player switched tabs before the report): it starts over like the others. Review of
  #621: the drop is never lost and never closes a sheet (`TabStartOver.accountDropWait`) - the player leaving the tab or
  the app before the reporting page settled keeps it for that tab (run when it is in front again: tab selected, activity
  started); a sheet up over the tab (an Auth0-legacy account's "Set a fresh password?" reports the switch) is waited
  out, and what to push again is decided on the page in front once it is gone (never the sheet's URL).
- **One gate for a guest's quick action** (`AddFlow.incomingMove`, `MainActivity.routeIncoming`): Add / Stopwatch from
  the home screen pushed the gate with the quick action's words (`for=stopwatch`) over the Add tab's own gate - Back
  showed the second. A quick action routed into the settled Add tab whose only screen is not the add form now REPLACEs
  it (no visit runs there - the moment a REPLACE of a visible first screen does not blank). Signed in from that gate,
  the tab's first screen is the stopwatch, so a re-tap of an Add root that is not the form starts the tab over from its
  start URL (`startOverInFront`, waits for a running visit) instead of reloading its own URL.
- **Walked** on the API 36 emulator against a local server (slow under load): the bar at 640x1440 @320 (320 dp) in fr /
  ja / de / en and at 360 dp in fr / ja; Stopwatch quick action as a guest from a cold start and with the app running -
  one gate, Back leaves the app (before: a Back arrow and the generic gate under it); signed in from that gate → the
  stopwatch, re-tap Add → the add form; player1 with You → profile → Edit profile, then player3's sign-in link and
  "Sign in as … instead" → player3's profile, Back → the You page as player3, Back → out of the app; save on the Add
  tab → Back and re-tap → the form at the top (`native_add_form_scroll.js`). The joined front start-over is JVM-tested
  only (two reports in a row were not produced on the emulator). With a first page slower than 20 s, a quick action is
  routed before the tab's start redirect and the redirect still replaces it (the generic gate) - older than this change.

## A screen reader is on (Android 1.6.0, 2027-01-02)

- `window.mspScreenReader` is `'on'` or `'off'` before any script of our page runs (`ScreenReader.kt`: a document-start script in every web
  view of ours, the main frame of our own origin only). When it changes, every page, on screen or not, gets the new value and then
  `msp:screen-reader` on `document`. Missing = not known: a browser, iOS, older versions, an old Android System WebView.
- **Not an attribute in the HTML**: the server would have to be told, and it says something about a person's health. So it never goes
  into a request, the user agent, a log, a breadcrumb or a beacon, by the app or by our scripts. The HTML would also be wrong after a change.
- **Only living web views are told** (`ToldPages`): Hotwire destroys a tab's web view with its activity and when the page's process died,
  and one webkit call more on a destroyed one closes the app (found on the emulator before the merge: "Don't keep activities", TalkBack
  switched while the app was away). `MspWebView.destroy` and the end of the activity let it go.
- A switch adds a script and removes none: start scripts run in the order they were added, so the newest wins. Should webkit refuse,
  the older ones are taken back, because 'not known' is better than an old `'off'`, and a breadcrumb says only that a page could not be told.

## Open RC issues #8, #9, #11 (2026-12-07, branch `apps-open-issues`)

The last open low-severity rows of STATUS.md "Known issues (RC)", each checked again on main first (own walk server on
fixtures, the shared API 36 emulator, an own iOS 26.1 simulator).

**Sign-in link lands at the Me tab's root (Android, Known issue #8)**. Still open on main, but not where the row said:
a password in the gate's sheet landed on the root every time (6 walks read from screenshots: the gate's Sign in ×4,
the top bar's Sign in ×2; more cold-start and fast-tap runs were scored by a detector that could not tell Back from the
logo, so they do not count; the six-digit code was not walked). The **e-mailed link** did not (2 of 2): it opens as a
page pushed on the Me tab (over the guest gate), and on Android its plain POST (links-and-quick-actions.md "Where the
link lands in the apps") is redirected to the profile, which Hotwire Android routes as one more pushed page - the tab
held gate → link page → profile: Back showed the link page (whose check ran again and showed the profile once more),
then the gate. iOS submits the link through Turbo with `replace`, so the link page goes; its profile stays pushed over
the gate (one Back, the 12-03 walk's "Back → profile as tab root").
- **Fix, server only (reaches build 1221)**: in the Android app a link without a booked page lands on
  `/native/signed-in` (`LoginLinkSuccessHandler`) - the Profile tab's start under its own name (`NativeTabController`,
  route `native_signed_in`: the gate for a guest, the You page / profile for a player, one redirect) - and Android's
  path configuration gives that path `presentation: replace_root` (`NativePathConfiguration::ANDROID_REPLACE_ROOT_ROUTES`,
  Android only: iOS takes any `replace_root` but a tab's start URL for the sign-out landing and moves it to Home). The
  WebView's POST redirect is proposed with that URL (`shouldOverrideUrlLoading`), so the link page and the gate go and the
  Me tab's root is the You page - where a sign-in in the sheet lands too. A departure from #542's "the link lands on the
  profile" for Android only; a booked page (`?return=` of a link asked for on the web) stays the target, iOS and the web
  are unchanged. Pinned: `SignInLinkInTheAppsTest`, `NativeEndpointsTest::testTheAndroidSignInLinkLandingStartsTheMeTabOver`.
- Walked (accounts with a password): link asked for in the gate's sheet with the sheet still open when the link came (3 runs - 2 on the unchanged
  1.4.1 debug shell, 1 on this branch's), link from outside after the app was ended ("Sign in to the app?" + tap, a cold
  start; this branch's shell) - the You page as the root, no Back, every other tab started over once; the password from
  the gate still at the root.
- Not walked: an **account switch** by the link (signed in as A, B's link, "Sign in as … instead") - the local mail
  server stopped answering during the walk. By the code it now ends with the whole Me stack replaced by B's You page
  (the replace_root comes before the report, so `dropPreviousAccountPages` finds the reporter at the first screen and
  has nothing to drop); #621 walked it ending on B's profile with the You page under it - docs/TODO.md.
- An installed Android app that has not fetched the new path configuration yet (it caches the server's copy) pushes
  `/native/signed-in` instead of making it the root: as deep as before (the You page over the link page), no loop.
- **Not covered: an Auth0-legacy account** (no password of its own - the fixture accounts are all legacy; the walks
  used two with a password set). Its link goes to the "Set a fresh password?" sheet first (`LoginLinkSuccessHandler`
  returns that before the Android landing), and the sheet ends on `my_profile` (`SetPasswordAfterSignInLinkController`,
  a Turbo form submission - its proposal is the redirect's final URL, so a server landing cannot catch it): by the code
  the profile still lands pushed over the link page and the gate. Not walked - docs/TODO.md.
- **Still pushed over the gate, both platforms**: a password reset saved in the sheet over the gate (its 303 to
  `my_profile` leaves the sheet and pushes the profile; Back → the gate, which reloads as the You page). A Turbo form
  submission proposes the redirect's final URL, so `/native/signed-in` cannot catch it server-side - docs/TODO.md.

**Back online (Known issue #9)**. Still open on main on both shells: no code retried an error screen; Android walked
(cold start offline → Home and Me on "No connection"; back online - both stayed until "Try again"). Now
(`ConnectionReturn.kt` / `.swift`, needs the new builds):
- **When**: the page in front tries again once the phone is online again (Android `ConnectivityManager` default-network
  callback: internet + validated, registered while the activity is started; iOS `NWPathMonitor` satisfied), after
  0.6 s of staying online; a tab whose page shows the error tries again when it is shown (tab selected) and the page in
  front when the app comes back to the foreground - both only while the phone is online. A hidden tab never loads by
  itself (its report would count as an app-loaded hidden page, and nobody looks at it).
- **What**: exactly the error screen's "Try again" (Android `refresh(displayProgress = true)`, iOS Hotwire's retry
  handler + the error view removed), with the usual loading state. Only for "No connection" and "This is taking too
  long" - a missing or refused page, a server error, the site's protection (blocked screen) and anything else stay until
  the player acts. Once per occasion: a try that is running is never started again, a try that fails shows the screen
  again and waits for the next occasion - no loop, no storm (one request per page in front per occasion).
- **Android: a tap while offline is "No connection" now** (`ErrorKind.of`: Turbo's status 0, which Hotwire Android
  1.4.1 passes on as -1) - before, it was "The page could not be loaded" (and a visit-error beacon that could not
  arrive); iOS already showed it as offline (error code 0).
- Walked: Android (airplane mode for the callback + the walk server's `adb reverse` removed, as `adb reverse` ignores
  airplane mode): cold start offline → back online with the app in front: Home loaded by itself; Me shown → loaded; a
  tap offline → "No connection"; the app to the background, online again, back to the front → loaded. iOS simulator
  (the Mac's network cannot go away, so the walk server was stopped instead): a tap → "No connection", server back,
  Puzzles shown again → loaded ("too slow" too); a tap → "No connection", the app to the background (Settings), server
  back, the app to the front → loaded. Tab smoke on the final APK (every tab selection now asks the page in front, the
  lazy Add tab's first tap too): a cold start, all five tabs as a guest and signed in - each loaded. Needs a phone: the reconnect itself on iOS (NWPathMonitor), Android on
  real mobile data / Wi-Fi switches.

**Links to a tab (Known issue #11)**. Still open on main: iOS (walked) and Android (walked) both pushed the puzzle list
inside Home for the guest welcome page's "Browse puzzles without an account". Now a page links a tab by its start URL
(`/native/tab/<name>`) and a shell advertising `tab-links` switches to that tab instead of opening it in the tab the link
was on (`TabLinksRouteDecisionHandler`, iOS + Android: a plain link - advance, default context - to exactly another tab's
start URL on our site, no query; the tab's own start URL, a start-over's replace and everything else are ordinary
visits). The tab shows its first screen, as the top bar's logo does for Home (`selectTab(named:)` /
`selectTabNamed`). The welcome page gives `/native/tab/puzzles` only to such shells (`native_bridge_component('tab-links')`);
older shells keep `/en/puzzle` and push it as before (a tab start URL pushed in an old shell would keep `/native/tab/`
as the page's location, which `IncomingRouting` / `TabStartOver.frontPoll` wait on). Pinned: `NativeContractTest`
(`tab-links`), `NativeEndpointsTest::testBrowsingPuzzlesFromTheWelcomePageGoesToThePuzzlesTab`, `TabLinksTest` /
`TabLinksTests`. Walked on both: the Puzzles tab in front on its list (the logo, no Back), Home still on the welcome page.

## Times boards as B (2026-12-06)

After PR #624 (the full boards' "Show more" and gap row are GET forms answered by `LadderRowsController` with Turbo
Streams - the rows are appended next to the ones on screen, outside the board's Live renders).

- **The overview is B** (`ladder`, `ladder_country`): six Top 10 boards (`LadderTable`, two rendered at once, four lazy),
  no reveal on them - their "Show more" is a link to the full board. The refresh re-renders each loaded board with its
  props: the two eager ones from the fresh page's markup, the four lazy ones from the server (the fresh page has their
  placeholders) - the same requests as a fresh load of the page (the page + four boards). Walked on the iOS 26.1
  simulator and the API 36 emulator: the overview scrolled to its lazy boards, a profile, Back - the copy at once at the
  same place (1416 / 1396 px), one `ladder` GET + four `LadderTable` renders, nothing moved.
  The country overview (`ladder_country`) is members-only - the same template and boards for the chosen country, pinned
  for a member by `NativeSnapshotCacheTest` (not walked: the walk account has no membership); a membership that ended
  meanwhile answers the refresh with the redirect to the overview, so the refresh falls back to Turbo's replace visit.
- **The full boards are B** (2026-12-07, the 12 `ladder_{solo,pairs,groups}_{500,1000}_pieces[_country]` routes - one
  reason for all in `NativeSnapshotPolicy`). Before, they stayed C: the rows "Show more" and the gap row bring are the
  script's (a Turbo Stream), not the board's Live render, so a refresh's re-render lost them on Back (the copy's rows are
  the library's own, the fresh markup holds the first window) and put the gap row back between them on a live page shown
  again. Four parts make them B:
  - **The puzzle list's hold** - `times_board_controller.js` (apps only) puts `<span hidden data-msp-refresh-hold="1">`
    into the board's Live root (a child of the root `div`, outside the table and every part a stream replaces) when a
    reveal is **sent**, not when its rows arrive: a refresh whose GET is running asks for the hold again right before its
    re-render and skips the board. A held board is never re-rendered, on Back nor when shown again; the rest of `<main>`
    is morphed; the page keeps its stamps (the copies' 10-minute cap counts from the board's own fetch, as for the puzzle
    list). A first reveal that brought no rows takes the mark away again: only an answer that succeeded counts - a 204,
    a failed request and a reveal cut off by leaving the page (Turbo cancels it; its `turbo:submit-end` carries neither
    `success` nor an answer - found in review: the copy kept the mark over the first window and stayed stale after
    Back) do not. A board with nothing revealed is re-rendered like the overview's (from the fresh page's markup, same
    props).
  - **A tap during the board's re-render waits** for it (`data-msp-quiet-render` or the library's `aria-busy` on the
    root; it waits once, at most 10 s), then is sent from the form it was made on (`requestSubmit`) - the render would put the gap row
    back over the rows it brings. The controller sets its buttons ready at `connect()` (a copy with buttons left
    disabled).
  - **The reveal drops no copy**: `native_page_cache.js` dropped every WebView's copies on any Turbo form submission - the
    reveal's GET form too, which also left the board's own page of an older generation, so it was never kept for Back.
    A GET form (or button) with `data-turbo-stream` changes nothing on the server (no state change on GET -
    `StateChangingGetRoutesTest`): `answeredInPlace()` lets it pass. A plain GET form (a visit) and every other method
    still drop.
  - **The announcer is said once**: `_window_announcer.html.twig` (the stream's `update` of the announcer) focuses the
    first new row with scroll and fills the live region when it connects - a copy would run it again on Back and jump to
    that row. `prepareSnapshot()` takes `[data-controller~="leaderboard-window"]` and `#leaderboard-window-live` out of
    the copy (never the live page), like flash messages and toasts.
  Pins: `NativePageRefreshScriptTest` (the real Turbo, live library and both controllers in jsdom, a real stream answer:
  Back and shown again keep rows 3-8 with "Show more"'s new window, the board not re-rendered, the page around it
  refreshed, nothing focused again; a tap during the refresh's GET; nothing revealed, a 204, no connection or a reveal
  cut off by a link = refreshed; a tap during the refresh's or the library's own re-render (a real morph) waits; the web
  holds nothing), `NativePageCacheScriptTest` (stream GET keeps, plain GET / POST drop; the
  announcer out of the copy), `NativeSnapshotPolicyTest`, `NativeSnapshotCacheTest` (web, old shells: `no-cache`, no meta),
  `RefreshedPageRowIdsTest` (rows keyed by the time, unique with every revealed row), `PrivateProfileCanaryTest` (30 seeded
  pairs push the private player's masked pair below the first window: her id nowhere on the apps' pairs board nor in the
  stream answer that reveals her pair - the friend she allowed sees her name only there). The web's HTML is byte-identical (no Twig
  changed; the board diffed before / after for a web user agent - the PR). No app build needed.

## Link menu (2026-12-08, needs new builds)

Jan asked for "more native functions to the mobile apps (like tap and hold on links)". A long press on a link to a page
now opens the shell's own menu - **Open, Copy link, Share** - the way apps do it, never the browser's sheet (Safari's
"Open / Add to Reading List / Copy / Share" or a page preview) and never Android's drag shadow; both stay off as decided
in the night of 2026-12-04 (polish.md "Long press"). Bridge component `link-menu`; builds without it (the testers'
1.0.0 builds, the web) get nothing new - their HTML, CSS classes and path configuration behaviour are unchanged.

| | iOS | Android |
|---|---|---|
| Looks like | The system context menu: the link (or its picture) lifts, Open (`arrow.up.right.square`), Copy Link (`doc.on.doc`), Share… (`square.and.arrow.up`) - the order and words of Apple's own link menus, no page preview | A Material 3 bottom sheet with a drag handle: the link's text and its address (no scheme, middle-ellipsized), a divider, Open (`arrow_forward`; `open_in_new` for another site), Copy link, Share as 56 dp list rows - what Chrome and Gmail show for a long-pressed link |
| Haptic | The context menu's own | `LONG_PRESS` on the web view when the sheet opens |
| Open | `Navigator.route(url)` - the route decisions of a tap: a page of the site pushed, another site in the in-app browser; a tap on the lifted link opens it too | The sheet replies to the page, which clicks the link - the very Turbo visit (or Custom Tab) of a tap; a player's link, whose tap opens their card, is visited |
| Copy | `UIPasteboard.general.url` | The clipboard; Android 13+ shows its own confirmation, older ones a "Link copied" toast |
| Share | `UIActivityViewController` with the URL | The system chooser (`shareLink()`, ShareComponent's) |
| Code | `LinkMenu.swift` (`LinkMenuCapability`, decisions), `UIController` (WKUIDelegate `contextMenuConfigurationForElement` / `willCommitWithAnimator`), `allowsLinkPreview = true` in `AppDelegate` | `LinkMenuComponent.kt` (`LinkMenuUrls`), `msp_link_menu.xml`, `MspLinkMenuRow` style |

**Which links - two halves, both on the server (tunable without a binary):**

1. **The page decides what is a navigation** (`_native-app.scss`, under `html.native-link-menu`, rendered only for a
   shell advertising `link-menu`): `a[href]` except `.btn`, `.nav-link`, `.dropdown-item`, `.page-link`,
   `[role=button]`, `[download]`, `[data-turbo-method]`, `[data-turbo-stream]`, `[data-turbo-confirm]`,
   `[data-bs-toggle]`, `[data-action]` (a Stimulus action), `[data-turbo-frame]` other than `_top` (a frame or modal
   loader), `#…`, `javascript:`, `mailto:`, `tel:`, and anything carrying or inside `data-native-link-menu="off"` (the
   opt-out for a page). Those links get `-webkit-touch-callout: default` (WebKit asks the shell only where the callout
   is on - every other link keeps it off, so iOS shows nothing there) and `--native-link-menu: 1` (Android's
   `native_link_menu_controller.js` reads it on the WebView's `contextmenu` event and only then keeps the event and
   sends `show`). Pictures inside such links get `pointer-events: none`: on iOS 26.1 WebKit asked the shell for a
   picture inside a link and then never showed the menu - pressed through to the link, the picture lifts as it should.
2. **The server decides which URLs** (path configuration `link_menu: false`, `NativePathConfiguration::linkMenuOffPatterns()`,
   checked by both shells for links to the app's own site): the sign-in funnel (`MODAL_ROUTES`), `logout`,
   `sign_in_link_check`, everything under `/native/`, the system-browser pages and downloads (`EXTERNAL_ROUTES`,
   `DOWNLOAD_ROUTES`, `BROWSER_HANDOFF_ROUTES`, `DOWNLOAD_QUERIES`), every GET route with a secret in its path (a
   variable matching `token|ticket|secret|signature|hash` - claim links, competitor pages, password reset, account
   deletion, e-mail preferences, newsletter links - found from the router, `routesWithSecretInPath()`), and any URL with
   `token`, `ticket`, `signature`, `code`, `_hash` or `_expiration` in its query (signed unsubscribe links). The shells
   also refuse anything but http(s).

Why this split: whether a link is a navigation is only known in the DOM (`data-turbo-method`, a button's class) - the
shell sees a URL; whether a URL is safe to share is a property of the URL, and per-URL behaviour already lives in the
path configuration, which the shells read natively (a stale or broken page cannot switch the check off). A URL rule
inlined into every page would cost ~8 KB per page; the path configuration is fetched once per launch.

Shared and copied addresses drop the app's flow parameters `return` and `return_title` (links of the site only).

**A link's own actions (2026-12-08, Jan: "add the long press" for the puzzle rows):** a link may carry
`data-native-link-menu-actions` - JSON `[{title, url, icon}]`, rendered by the server only for a shell advertising
`link-menu`, titles from the site's translations (no new native strings). Today only a popular row of `/puzzle`
(`puzzle/_popular_row.html.twig`, its name link stretched over the row): **Add solving** and **Stopwatch**, the
first two of its ⋯ menu (which stays - it holds the collection actions, and older builds have nothing else).

| | iOS | Android |
|---|---|---|
| Where the actions come from | WebKit gives the shell only the address: `UIController` asks the page (`callAsyncJavaScript`, `LinkMenu.pageActionsScript`, the first link with that address and the attribute) before it answers WebKit; no answer or a failed script = no actions | `native_link_menu_controller.js` sends them with `show` as `actions` (absolute URLs of the page's site, at most 3) |
| Looks like | A group of their own between Open and Copy Link / Share… (`plus.circle`, `stopwatch`) | Rows under Open (`add_circle_outline`, `timer`), as Open, Copy link, Share |
| Picked | `Navigator.route(url)`, as Open | `navigator.route(url)` - the same route decisions as a visit |

Both shells check them again (`LinkMenu.pageActions()` / `LinkMenuUrls.pageActions()`): a non-empty title of at most
60 characters, an http(s) address of the app's own site, at most three; icons only from the shell's own set (`add`,
`stopwatch`), anything else gets none. A build with `link-menu` but without this code shows the plain three items.
Tests: `NativeLinkMenuTest::testAPopularRowGivesTheShellItsActions`, iOS `LinkMenuTests`, Android `LinkMenuUrlsTest`,
iOS walk `LinkMenuWalkTests::testAPopularRowOffersItsActions`.

**Unchanged on purpose:** a long press on a button, a tab, a menu row or a link the page excludes does what it did
before (on iOS WebKit treats a long press without a menu as a tap when the finger lifts - the same with the old build,
compared on the simulator). One difference: on iOS a long press on a link the *path configuration* refuses (a plain
link to the sign-in) shows nothing and no longer opens the link when the finger lifts - WebKit started its menu and the
shell answered with an empty one; text outside links stays selectable (Copy / Look Up / Translate); a picture outside a link is left to
WebKit as before (the shell answers nil - the puzzle page's picture: nothing in either build, compared); a scroll that starts on a link scrolls; Android's tab bar keeps its tooltip.

Tests: `NativeLinkMenuTest` (URLs on and off in both path configurations, the secret routes found by themselves, the
class and the Android controller only for a shell with the component), `NativeContractTest` (`link-menu`,
`link_menu`), iOS `LinkMenuTests` (decisions + the bundled path configuration), Android `LinkMenuUrlsTest`, iOS UI walk
`LinkMenuWalkTests` (needs the site: `MSP_SITE_TESTS=1`).

Walked 2026-12-08 against a local server with the fixtures: **iOS** simulator iPhone 16e, iOS 26.1 - a puzzle row's
title and its picture, a player's name, Instagram in the menu sheet → the menu; Copy Link put the canonical URL on the
pasteboard (`simctl pbpaste`); Share… → the share sheet; Open → the player's page pushed, Instagram in the in-app
browser; the "What next?" button, the Home tab, a scroll starting on a row, Log out on the You page → no menu; the
"Sign in" link of the events page's follow note (a URL the path configuration refuses) → no menu, nothing lifted, no
press tint left; a tap on a puzzle's cover → its page; text in the stats box → the selection menu. Pictures inside menu
links checked on 12 pages in the Android WebView (137 pictures): `elementFromPoint` at each centre is its link. **Android** emulator Pixel 8, Android 16 - a puzzle row, a player's name, an
external link → the sheet; Copy link → the system's clipboard preview; Share → the chooser; Open → the puzzle page
pushed / the Custom Tab; links to `/logout` and `/en/claim/…` (path configuration), a `.btn` link and a
`data-turbo-method` link → nothing; a paragraph → text selection; a scroll starting on a row → no `contextmenu` at all;
a long press on a tab → its tooltip. Not checked: haptics (no simulator has them), Android 12 and older (the toast),
iPad (portrait phone app).

## Image menu (2026-12-11, Android, needs a new build)

**Why:** an Android tester copies her result card (the recap's square picture) into her own notes; in Chrome a long
press on a picture offers Copy / Save / Share, in the app nothing happened. Android's WebView has no menu of its own
for a picture; iOS keeps WebKit's (Copy, Save to Photos, Share - `UIController` answers `nil` for a picture outside a
link, so WebKit shows its own).

- **Bridge component `image-menu`** (Android only - `NativeContractTest::ANDROID_BRIDGE_COMPONENTS`): the page's half is
  `native_image_menu_controller.js`, rendered at the end of `base.html.twig` only for an Android shell advertising it
  (`NativeLinkMenuTest`). It hears `contextmenu` (the WebView fires it on a long press) on a loaded `<img>` of this
  site outside a link (a link's long press is the link menu's) and outside `[data-native-image-menu="off"]`, keeps
  the event from the WebView and sends `show` {imageUrl: the picture's path + query, title: its `alt`, else the page's
  title}; a picture of another host goes as its https URL. The shell downloads only from the site's paths and from the
  images host (`BuildConfig.IMAGES_URL`, img.myspeedpuzzling.com - `SiteImages.sourceOf()`, `SiteImagesTest`) and shows
  nothing for anything else (what the WebView would have shown). So a puzzle's picture is saved from the gallery's
  full-size view (tap the picture, then long press; on the page itself it is a link → the link menu) - an Android
  tester asked to save puzzle pictures for her sale listings (2026-12-10). Pinned by `NativeImageMenuScriptTest` (jsdom).
- **Shell** `ImageMenuComponent.kt`: a Material 3 bottom sheet like the link menu's (drag handle, the title, a divider,
  56 dp rows) - **Share image** (the system sheet, as `share`), **Save image** (MediaStore `Pictures/MySpeedPuzzling`,
  named after the title + time; Android 10+ only - 9 would ask for storage, so the row is hidden there), **Copy image**
  (a FileProvider content URI on the clipboard, as Chrome's "Copy image"; Android 13+ confirms it itself, older ones get
  a toast). Downloads go through `SiteImages.kt` (shared with `ShareComponent`, `cache/shared`, the copied picture in a
  file of its own so a later share does not change it). The long-press haptic tick, one sheet at a time.
- Walked on the emulator (Android 16, 2026-12-11): a real long press (`adb shell input swipe` held 0.9 s) fires `contextmenu` on the picture, no drag shadow; the sheet, Copy (the system's clipboard preview shows the picture),
  Save (the file is in `Pictures/MySpeedPuzzling`), Share (the system sheet with the picture); a puzzle picture's
  full-size view in the gallery: the menu, Save from the images host (debug: `adb reverse tcp:19100 tcp:19100`).

**The same day, `share` with a full URL (server-side, live on deploy):** both shells take an image only as a path of
the site (`ShareUrls.isSitePath`, iOS `downloadImage(path:)`), but the story card and the Puzzled card are built as
absolute URLs (signed, fetched outside the page too) - their Share did nothing in both apps, without a word.
`sendToNative()` (`assets/native_bridge.js`) now turns an `imageUrl` of this site into its path + query
(`sitePathOf()`, `NativeBridgeShareScriptTest`); every installed build works with it. Confirmed on the emulator: the
same message with the full URL shows nothing, with the path the share sheet - with a real signed story card (200 without a session).

## Image actions (2026-12-11, both shells, needs new builds)

**Why:** Jan's decisions on a result's share sheet (`research/J-share-options.md`, end; the sheet itself:
[phase-3-reactions-share.md "The share sheet"](../home-feed/phase-3-reactions-share.md#the-share-sheet)): the apps get
**Copy image** and **Save image** beside Share - a tester copies her card into her notes, others keep it in Photos.

- **Bridge component `image-actions`** (both shells, `NativeContractTest::BRIDGE_COMPONENTS` +
  `testTheImageActionsMessages`): the page sends `copy` or `save` `{imageUrl: a site path (sitePathOf), title}` and the
  shell answers **the same event** (`sendToNative(…, onReply)` passes Hotwire Native's message callback through)
  with `{result}`: `copied`, `saved`, `denied` (iOS: Photos access refused), `unsupported` (Android 9: saving would ask
  for storage - the page hides Save), `failed`; Android 13+ adds `confirmed: true` to a copy (the system shows its own
  clipboard preview, the page shows no toast). Every other answer becomes the page's own toast in the player's language
  (`share_card.image_copied` / `image_saved` / `save_denied` / `action_failed`).
- **The server renders the buttons per shell** (`native_bridge_component('image-actions')`): an older build shows only
  Share (today's `share` bridge) + Copy link - nothing pops in, nothing dead.
- **Android** `ImageActionsComponent.kt`: reuses `SiteImages.kt` (`sourceOf()` = the site's paths + the images host,
  nothing else downloads; `download`, `copy` = a FileProvider content URI on the clipboard, `save` = MediaStore
  `Pictures/MySpeedPuzzling`); the decisions in `object ImageActions` (`ImageActionsTest`).
- **iOS** `ImageActionsComponent.swift`: downloads through `SiteImageDownload.swift` (only a path of the app's own
  site - `siteURL(path:baseURL:)`, shared with `ShareComponent`), copy = `UIPasteboard` with the picture's bytes and
  type, save = Photos **add-only** access (`NSPhotoLibraryAddUsageDescription`, already in Info.plist and the 6
  `InfoPlist.strings`) + `PHAssetCreationRequest`; limited access still saves (`ImageActionsTests`).

## Sign in to continue (tester report 2026-12-09)

A guest in the Android app tapped the scanner, Add event, Edit on "Puzzles needing improvement" or Compare and got an
empty sheet with only a close button. Each is an ordinary link to a page that needs an account; `LoginEntryPoint`
answered with a redirect to `/login`, a modal route of the path configuration, and Hotwire Android opened the page
reached by that redirect as an empty modal. A direct tap on "Sign in" always worked.

- `LoginEntryPoint` sends a **page visit from an app** (GET, not XHR, no `Turbo-Frame`, not a Live Component request)
  to `native_sign_in_required` (`/native/{locale}/sign-in-required?return=…`, the request's locale when it is one of
  the six, else `en`) instead of `/login`. Frames, Live Components and the web keep `/login?return=…`.
- The page (`NativeSignInRequiredController`, `native/sign_in_required.html.twig`) looks like the tabs' guest gate:
  one line on why, Sign in (the sign-in sheet), Create an account, both with `return=/native/after-sign-in`; it carries
  `native-auth-gate`. After the sign-in the sheet closes, the page reloads, and a signed-in player is redirected once to
  `?return=` (validated by `ReturnUrl`) or the Home tab. Private, `no-store`, `noindex`, never kept as a snapshot
  (`NativeSnapshotPolicy::NEVER_KEPT_ROUTES`). iOS gets the same page (it showed the sheet, but one page for both apps
  is simpler than a redirect only one shell handles).
- Tests: `LoginEntryPointTest` (both apps, frames and Live Components), `NativeEndpointsTest`
  (`testTheSignInToContinuePage*`).

## Navigation drawer and screen transitions (Jan 2026-12-11, Android, needs a new build)

**Why:** Jan's decisions of 2026-12-11 (`research/I-native-menu-and-motion.md` "Jan's decisions"): on Android the menu
is a Material navigation drawer from the start edge with ☰ on the left, and screens move with Material's shared axis
instead of Hotwire's 500 ms tweens. iOS keeps its half-height sheet ("Menu sheet") and its own pushes; the web is
unchanged. Everything is behind the shell's new bridge-component name `nav-drawer`, so the server can never send a
leading ☰ or the drawer to a build that would draw it wrong.

**Shell** (`android/`):

- **Capability `nav-drawer`** (`TopBar.kt` `NavDrawerCapability`, no messages - a name in the user agent; pinned in
  `NativeContractTest::ANDROID_BRIDGE_COMPONENTS`).
- **The drawer** = Hotwire destination `MspWebSideSheetFragment` at `hotwire://fragment/web/modal/drawer`
  (`MspWebFragments.kt`): a Material `SideSheetDialog` on `Gravity.START` (the right edge in RTL), scrim, closed by Back
  (predictive: the sheet shrinks with the finger - Material's own `MaterialBackOrchestrator`), a tap on the scrim or a
  drag; no ✕ and no toolbar (`msp_fragment_web_side_sheet.xml`). Width = screen − 56 dp, at most 360 dp
  (`NavDrawerWidth`, M3's modal drawer; 304 dp on a 360 dp phone). It runs top to bottom under the status and
  navigation bars (the sheet's frames stop fitting system windows, the page gets the bars as padding, dark status icons).
  For TalkBack it carries the page's title (pane title + dialog title - set in code, not yet heard with TalkBack). It is a `MspWebBottomSheetFragment` underneath,
  so the error screen and the tap-a-link-closes-the-sheet behaviour are the bottom sheet's. No custom edge swipe to open
  it (Jan, point 2 - the edge is the system's Back).
- **Leading ☰** (`NavButtons.leading()`, `LeadingBar.kt`): a `button` with `style: "drawer"` on the left is never an
  action on the right. On a tab's first screen it is the toolbar's navigation icon and the logo (`style: "logo"`, still
  → Home) follows as a 48 dp button; on a pushed screen Back keeps the navigation icon and ☰ follows it. Each target is
  48 dp with the toolbar's ripple; label = the button's `title` ("Open navigation menu"). `NavBarPrefill` pre-fills the
  same leading pieces on a new screen, so ← + ☰ are there before the page answers.
- **Screen transitions** (`ScreenMotion.kt`, wired through `customNavigationOptions` of `MspWebFragment`,
  `MspSearchFragment` and - only to announce - the sheets): `NavOptions` without Hotwire's tween animations, and
  `MaterialSharedAxis` set on the leaving and the arriving fragment (X for a push and its pop, Y for a full-screen modal -
  the search screen, Puzzled's story; the screen's view is one transition group). Durations are Material's and follow
  the system's animation scale, so "Remove animations" cuts them. Plan per visit (`ScreenMotion.plan`, unit-tested):
  pop / clear_all / refresh / none → the leaving screen's own pop transition only; replace / replace_root → no motion (a
  sub-tab switch, a sign-out - and a visit to the current URL: Hotwire 1.4.1 has no in-place refresh there, it turns it
  into REPLACE = pop + a new fragment, so the old screen's return transition is cleared or it would slide out backwards); a sheet or the drawer → the dialog's own window animation; leaving a full-screen modal →
  X; else X, or Y into a full-screen modal. `clearAll` (tab re-tap, `TabStartOver`, `AddFlow`) does not pass through
  `customNavigationOptions` at all - unchanged. A pushed screen has no predictive-back preview (the system's chevron,
  then the pop runs on release): Hotwire's activity Back callback (`HotwireActivityDelegate`) only calls
  `navigator.pop()` and takes no progress - a preview needs a Hotwire change.
  **Never read `navigator` in a web screen's `onCreate`**: a screen Android restores after it ended the app in the
  background is created inside Hotwire's `NavigatorHost.onCreate`, before the host sets its navigator. Builds 1377 and
  1396 read the navigator's name there for the entry motion and crashed on every such return (Sentry ANDROID-9,
  2026-12-12, reproduced on the emulator by killing the backgrounded debug app with `run-as … kill -9` and opening it
  again); `ScreenMotion.arriving` now takes the name as a function asked only for a screen created fresh
  (`ScreenMotionTest`).
- The drawer's own motion: opening, a scrim tap and closing on a link (Hotwire pops the dialog entry → `dismiss()`) use
  the window's animations (`Animation.Material3.SideSheetDialog.Left`), scaled by the system. Back is the exception:
  Material 1.12 slides the sheet out with ViewDragHelper's scroller (`SideSheetBehavior.setState(STATE_HIDDEN)` - API 33,
  and a Back without a gesture on 34+), which no animation scale reaches. `MspSideSheetDialog` therefore registers a
  Back callback above the sheet's (`PRIORITY_OVERLAY`) when animators are off and cancels the dialog at once
  (`DrawerBack.closesAtOnce`, unit-tested). Dragging the sheet closed follows the finger and stays.
- **Scrolling the drawer never closes it** (Jan 2026-12-12: a scroll that drifted towards the edge folded the menu;
  "as long as it starts right to left it prevents scrolling"). Material 1.12's `SideSheetBehavior` captures the sheet as
  soon as the finger has moved a touch slop sideways, however far it moved down (`ViewDragHelper.checkTouchSlop` tests
  only dx for a sheet without a vertical range), and the WebView never asks its parents to keep out.
  `MspSideSheetDialog.dispatchTouchEvent` sees the window's touches before the behavior: once the finger has moved a
  slop (never later than the behavior could capture) `DrawerDrag.intent` decides - CLOSE only within ~30° of the
  horizontal (|dx| > 1.75 × |dy|, either direction for RTL), else SCROLL, which turns `behavior.isDraggable` off until
  the finger lifts (on again before the lift reaches the behavior, so it clears its ignore flag). Unit-tested in
  `NavDrawerTest`; walked on the emulator (Android 16, 2026-12-12): a swipe 23° off vertical scrolls the menu, a
  sideways swipe closes it.

**Server:**

- Path configuration (`NativePathConfiguration`, Android only): `native_menu` gets
  `uri: hotwire://fragment/web/modal/drawer` + `fallback_uri: hotwire://fragment/web/modal/sheet` - an installed build
  without the destination opens the bottom sheet as before (Hotwire uses `fallback_uri` for an unknown uri). `/more`,
  scope and the sign-in funnel keep the sheet; iOS is unchanged (`NativeEndpointsTest::testTheMenuOpensAsADrawerOnAndroid`;
  bundled copy regenerated).
- `native/_nav_buttons.html.twig`: with `top-bar` + `nav-drawer` on Android the menu button is `data-side="left"
  data-style="drawer"` with the title `native_chrome.buttons.open_menu` (6 locales) on every page with a bar; every
  other shell gets the right ☰ "More" as before (`NativeChromeTest::testTheNavigationDrawerOfShellsThatAdvertiseIt`).
- `native/more.html.twig` on `/menu` for such a shell: `.native-menu-drawer` (M3-styled tiles, two columns, a press
  ripple, section headings in title-small; since 2026-12-12 - Jan: "the items feel pretty big" - compact: icon beside
  the label, 48 dp high, 13 px label on up to two lines, a word too long for its line hyphenated by `hyphens: auto` in
  the page's language - English fits a 304 dp drawer whole, "Veranstaltungen" breaks at 304 dp) and
  `data-native-menu-current-value` = the page under the drawer from the visit's `Referer` - only a path of this host,
  in the menu's language through the router (`/en/events` → `/eventy` in Czech); a page of the menu itself or an unknown
  path marks nothing (`NativeMoreController::pageUnderTheMenu()`). A language switch inside the drawer is a replace
  visit whose `Referer` is the menu, so the drawer's language links carry the page on as `?under=` (same checks); `native_menu_controller.js` marks that tile or chip `aria-current="page"`
  (exact path, else the longest prefix). A long word is hyphenated, a text scale ≥ 1.25 gives one column. Slim content as the sheet (Variant C): the account
  block on top is the guest's sign-in card; a signed-in player's things stay on the Me tab.
- Web, iOS and Android without `nav-drawer` render byte for byte as before (checked by rendering hub, FAQ, puzzle,
  Puzzlers, events, a profile, `/menu`, `/more`, welcome for web, iOS, iOS 1.0.0, Android with and without `top-bar`,
  as guest, player and admin, before and after the change).

**Checked on the emulator** (Android 16, 2026-12-11, debug build, the drawer rule from the bundled path configuration
because the dev server ran main; the leading ☰ and the drawer CSS injected over DevTools): the drawer opens from the
start edge with the page visible beside it (the screenshot under the scrim, not white); closes with Back (gesture with
the predictive shrink, and a tap on the 3-button bar's Back), a scrim tap; a tile opens the page with the shared axis X; the leading ☰
on a tab root (☰ then logo) and on a pushed screen (← then ☰), 48 dp, TalkBack labels; "Remove animations" = instant
cuts; tab re-tap back to the root without a blank frame; search and the sign-in sheet open and close cleanly; tiles in
de / fr / es / cs / ja at 304 dp - two columns, nothing cut, at most two lines; the shell's visits to `/menu` carry the
page under it as `Referer` (dev server profiler: `/native/en/welcome`, `/en/events`); **an installed build without the
destination** (main's shell with the new path configuration bundled, remote off) opens the bottom sheet through
`fallback_uri` - every shipped build is Hotwire Native Android 1.4.1. Fast Search → Back → Back: the search fades out
on Y and Home comes back clean (main's crossfade shows the search page ghosted over Home for a moment). Second walk
after the review (same setup): with animations on and with "Remove animations", on the Welcome tab root and on pushed
Events - the predictive Back gesture, the Back key (no progress, the 3-button path) and a scrim tap close the drawer
first and leave the screen under it in place; with animations removed none of them slides (frame by frame); a drawer
link slides the drawer out while the page pushes; no crash from the layout without `toolbar` / `app_bar` (Hotwire's
`HotwireBottomSheetFragment` only looks them up nullably). Signed in was not walkable there: every signed-in page of
the dev server failed on three pending migrations of main (`puzzle_qa_entry`, `result_comment_read`) - covered by
`NativeChromeTest` / `NativeMorePageTest` as a player only. Not checked on the emulator: RTL (the
forced-RTL developer setting did not take without a reboot - the drawer uses `Gravity.START` and the toolbar mirrors
itself), sign-in / sign-out start-over and profile sub-tab replaces (need an account on the dev server; covered by
`ScreenMotionTest` - replace and replace_root have no motion, clear_all is untouched). A stale-tile glitch on the Events
list after leaving a sheet shows on main's build too (emulator WebView raster), not caused by this change.

## Page does not scroll (tester reports 2026-12-09/10, Android, web fix + a new build for the signal)

Two Samsung testers: a page that no longer moved under the finger, its buttons still working, until the app was
closed. Cause: a picture viewer (lightGallery of a page's `.gallery`, e.g. the puzzle's picture on its page) left open
when the page went (top bar ←, a tapped push, the drawer, a tab starting over) kept `html.lg-on` (overflow hidden) on
the tab's document - Turbo replaces `<body>`, never `<html>`. Fixed in the web code (iOS has the same paths by reading; the web practically never - a browser Back loads in full):
`gallery_controller.js` closes its viewers when its page goes and answers `msp:close-viewer` (Android Back did nothing
while the puzzle's picture was open - now it closes it, as it does the result photos' viewer; the event is cancelable
and a viewer nobody answers for releases Back), `assets/viewer_lock.js` takes off a lock no shown viewer
owns on every render, and the `overlay` component no longer holds Back for such a lock. The Android shell reports the
next lock of any kind as `Page does not scroll` (`DeadScroll.kt`). Evidence, trigger matrix and the signal's rules:
[crash-reporting.md](crash-reporting.md) "Page does not scroll".

## Verified

**iOS simulator** (iPhone 17, iOS 26.1, Debug build against a local server on fixtures data, 2026-12-02; screenshots
outside the repo):

- dark-mode simulator → light bars; Home (guest) with the native search button, no web header; search opens the
  site's search bar; Puzzles with the scan button; Profile gate with More; the More page (guest)
- sign-in from the Profile gate → Profile with share + More; **Home, a guest page before, started over signed in**
  (hub with the bell) - the tab reset; sign-out from More → the signed-out page, **Home started over as a guest**
- server unreachable, `cs` → "Bez připojení" + "Zkusit znovu"; server back, Try again → the page loads
- share profile → a share sheet (whether through the `share` component or WKWebView's own `navigator.share` was
  not told apart); More → Export data → CSV → **Safari opens with the download of the signed-in player's export**
  (one-time ticket)
- a real save from the form pushed off a puzzle page → the recap **replaces the form**, Back → the puzzle page (with
  the new time)
- Send feedback (signed in) → the bottom-sheet modal; the textarea focused stays above the keyboard
- after the review: something typed into the Add tab's root form, then a re-tap of Add → the form loads fresh; the top
  bar variants 1, 2 and 3 on Home, Puzzles and Profile. **Not walked on iOS** after the review's add-flow change: a save
  from the Add tab's root form, its "Add new time", a re-tap of Add while the recap shows (Android only; the same rules
  in `AddFlow.swift`)

**Android emulator** (Pixel, API 36, Debug build against the same server, 2026-12-02):

- dark-mode emulator → light bars with dark status-bar icons (after a fix: `enableEdgeToEdge` with light system bar
  styles), the brand pill on the selected tab; Home search, Puzzles scan, Profile More, the More page, no web header
- sign-in in the bottom sheet → Profile with share + More; **Home started over signed in** (search + bell); sign-out from
  More → **Home started over as a guest**
- share profile → the system share sheet ("Sharing link")
- Export data → Download CSV → **Chrome opens the one-time ticket URL and downloads**
- the server unreachable at a cold start → "No connection" + "Try again"; back online, Try again loads the page
- the add flow (after the review, Jan's call): a save from a form pushed off a puzzle page → the recap replaces the
  form, Back → the puzzle page; a save from the Add tab's root form → the recap is pushed (the root stays the form);
  its "Add new time" → the root form again, Brand, Puzzle and Time empty, no Back; a second save → recap, then a
  re-tap of Add → the root form, empty, and Back leaves the app (no recap underneath); something typed into the root
  form, then a re-tap of Add → the form loads fresh, the typed text gone (all on the build rebased on the links stream)
- the top bar: variants 1, 2 and 3 on Home and Puzzles

Not verified on a device yet: a real iPhone / Android phone; the `confirm()` texts in `ja`; one camera prompt for the
scanner and the video option of a photo field (iOS); the live entry page's open-in-browser button (PHP-tested);
haptics (simulators have none); the 15-minute reload and the Mercure reconnect; the visit-error beacon from a 500;
the "please update" page in an app; the result-image share. A link or quick action into the tab already in front:
since the polish stream Android no longer re-selects it (the reselect listener's pop raced the link into a blank page -
[polish.md](polish.md)); the link goes on top, as on iOS.

**Walked again 2026-12-02 (polish stream, [polish.md](polish.md))**: on iOS the add flow after the review - a save
from the Add tab's root form (recap pushed), its "Add new time" (the form as root, no Back), a second save, a re-tap
of Add while the recap shows (the root form, no Back); the push permission card; the More page; a 404 error screen on
both.

## The menu under the card (1.4.0)

The ☰ on the left of a tab's first page slides the whole app aside; the menu's page lies under it. On the iPhone a finger moving right
opens it too. On Android only the ☰ does: a finger from the edge is the system's Back there.
In every build from 1.4.0; `MSP_SIDE_MENU = NO` (iPhone) / `-Pmsp.sideMenu=false` (Android) builds without it, which then does not name
`side-menu` to the site, and the menu stays the sheet of before.

**Who decides what.** The app names `side-menu`; the site then sends the ☰ as a `button` of the style `side-menu`. The app shows it
only on a tab's first page and never in Add (its form holds typed words), and opens the menu itself: no tap goes to the page. A page
without that button cannot be moved aside.

**The menu's page** is `/native/side-menu`, in a web view of its own, exactly as wide as the menu: 80 % of the screen, 340 points at
most. It loads in the background 4 s after the first ☰, after the tabs' own pages. It is loaded again after a sign-in, a sign-out or
a change of language, when the menu was not seen for about 10 minutes, and at the next opening after the phone ran short of memory
and it was let go.

**Told that it is shown.** The menu's page stays loaded and visible to itself, so the app tells it: `msp:menu-opened` on `document`, the
moment the menu starts to show, by a tap or a finger. The page brings what can have changed meanwhile up to date (the word on the line
Appearance). Not `msp:shown-again`: that one also refreshes and reconnects a page.

**A tapped line.** A page of ours opens under the card on the tab in front, at once and without its own animation, while the card
slides back over it. A sheet and the browser wait for the closed card, as they would come over the page.

**The finger** (`SideMenuMotion`, pure and tested on both phones; opening and what slides sideways are the iPhone's part):

- A movement counts as sideways when it is 1.4 times flatter than high. An open card takes only a finger to the left, a closed one
  (iPhone) only to the right.
- What slides sideways by itself keeps its finger: a row of pills, a wide table, a slider, a text field, the tab bar.
- Let go: above 350 points (dp) a second the card goes where it was thrown, else to the nearer end.

**Closing:** a tap on the strip of the page still seen, a finger to the left, VoiceOver's escape, Android's Back, a tapped tab, and anything that
opens from outside (a push, a link, a quick action).

`side-menu` joins the pinned names (`NativeContractTest`) once the website sends the button: that test wants a name on both sides.
