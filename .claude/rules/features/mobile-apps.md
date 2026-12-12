---
paths:
  - "src/Controller/Native/**"
  - "templates/messaging/_unread_badge_stream.html.twig"
  - "templates/notifications/_unread_count_stream.html.twig"
  - "src/Services/Native/**"
  - "src/Services/PlatformDetector.php"
  - "src/Value/NativeAuthHandoff.php"
  - "assets/controllers/native_social_sign_in_controller.js"
  - "src/Twig/PlatformTwigExtension.php"
  - "src/Value/SupportContact.php"
  - "src/Value/NativeAuthPendingConfirmation.php"
  - "src/Value/NativeAuthCallback.php"
  - "src/Controller/SignInLinkCheckController.php"
  - "templates/contact.html.twig"
  - "templates/_legal_links.html.twig"
  - "src/Attribute/NotInNativeApp.php"
  - "src/EventSubscriber/NativeAppPurchaseGuardSubscriber.php"
  - "templates/native/**"
  - "templates/membership/native.html.twig"
  - "assets/native_bridge.js"
  - "assets/native_page_cache.js"
  - "assets/native_page_refresh.js"
  - "src/Twig/NativeSnapshotTwigExtension.php"
  - "tests/native-page-cache-harness.mjs"
  - "tests/native-page-refresh-harness.mjs"
  - "assets/controllers/native_auth_gate_controller.js"
  - "src/EventSubscriber/NativeSignOutSubscriber.php"
  - "tests/NativeAppPurchaseCanaryTest.php"
  - "tests/Controller/Native/**"
  - "docs/features/mobile-apps/**"
  - "assets/controllers/native_*"
  - "assets/styles/_native-app.scss"
  - "assets/styles/_native-flows.scss"
  - "src/EventSubscriber/NativeAppMinimumVersionSubscriber.php"
  - "src/Services/Sentry/NativeAppSentryTagger.php"
  - "src/Services/Push/**"
  - "src/Value/Push*"
  - "src/**/*PushDevice*"
  - "src/**/*PushSettings*"
  - "src/**/*DeliverPush*"
  - "src/**/PushOn*"
  - "src/**/PushFollowedPlayerTime*"
  - "src/Query/GetPushTargets.php"
  - "src/Twig/PushTwigExtension.php"
  - "src/Services/Sentry/PushTokenSentryScrubber.php"
  - "src/Controller/RemovePushDeviceController.php"
  - "src/**/RemoveOwnPushDevice*"
  - "src/Controller/PushNotificationSettingsController.php"
  - "templates/push/**"
  - "tests/**/PushNotifications*"
  - "tests/Services/Push/**"
  - "src/Query/GetCommunityPulse.php"
  - "src/**/*ReviewAccount*"
  - "src/Attribute/OnlyInNativeApp.php"
  - "src/Services/StoreBilling/**"
  - "src/Controller/StoreBilling/**"
  - "tests/StoreBilling/**"
  - "config/store-billing/**"
  - "templates/membership/native_store.html.twig"
  - "templates/membership/_store_*.html.twig"
  - "assets/controllers/store_subscription_controller.js"
  - "tests/Controller/InAppMembershipTest.php"
  - "src/Controller/Admin/StoreBilling/**"
  - "templates/admin/store_subscriptions/**"
  - "src/MessageHandler/*StoreSubscription*"
  - "src/Query/*StoreSubscription*"
  - "tools/store-metadata/**"
  - "ios/fastlane/**"
  - "android/fastlane/**"
  - ".github/workflows/store-listings.yml"
---

# Native apps (iOS + Android, Hotwire Native)

Loaded when you touch the apps' server side. Design of record: `docs/features/mobile-apps/README.md` (decisions D1-D10),
progress: `STATUS.md` there.

- **Detection**: `PlatformDetector` (+ Twig `is_web()` / `is_native_app()` / `is_ios()` / `is_android()`, functions, never a
  global - worker mode) matches `Hotwire Native iOS|Android`, `Turbo Native iOS|Android` and our `MySpeedPuzzling iOS|Android`
  prefix (`MySpeedPuzzling iOS/1.0.0; build/1116;` - `appVersion()` / `appBuild()`, the build token null for older
  builds, compared only by the minimum build gate; shells build it in `AppUserAgent.swift|kt`); `assets/app.js` (`window.isNativeApp`, `html.native-app`), `assets/live_entry.js` and `live_results_controller.js`
  test the same markers - change them together. App HTML is never marked shared-cacheable.
- **No purchase in the apps (D5, permanent, never a flag)**: a controller that sells, unlocks or rewards membership carries
  `#[NotInNativeApp]` → `NativeAppPurchaseGuardSubscriber` answers 404 to app user agents before security runs; live
  components that only serve purchases go into `GUARDED_LIVE_COMPONENTS`. In templates a plain link to `membership`
  from a members lock sits behind `sells_membership()` (web, or a binary with `store-subscription` → its paywall);
  every voucher / web trial / referral / portal / price piece behind `is_web()`. The apps get `membership/native.html.twig`
  (status) or, with the component, the paywall (next entry). `NativeAppPurchaseCanaryTest` finds new purchase controllers by
  their imports and new template links by `path('membership'…)` - guard them or give a reason in its lists. Showing the
  apps a new business or members-only behaviour needs a new binary + Notes for Review (D7).
- **Endpoints** (all under `/native/`, robots.txt disallows it, `noindex`): path configuration
  `/native/path-configuration/{ios,android}_v1.json` (`NativePathConfiguration`, regexes built from the router, modal =
  sign-in funnel `MODAL_ROUTES`), tab start URLs `/native/tab/{home,puzzles,add,community,profile}` (one 302 to the final
  page; locale profile → Accept-Language → en), guest Home `native_welcome` (guest-home.md). A locale-free route sets
  `UserLocaleListener::KEEPS_PLAYER_LOCALE`, or its fallback `en` overwrites the signed-in player's language.
- **Native features only through bridge components** advertised by the shell (`assets/native_bridge.js`, server side
  `PlatformDetector::hasBridgeComponent()` / Twig `native_bridge_component()` from the user agent's
  `bridge-components: [...]`): the barcode scanner uses the web scanner unless the shell advertises `barcode-scanner`.
- **Social sign-in in the apps** (`docs/features/mobile-apps/social-sign-in.md`, D8): buttons only when the shell
  advertises `social-sign-in` (else none - old binaries). `POST /native/auth/{provider}/begin` (WebView: HttpOnly
  SameSite=Strict verifier cookie, `__Host-` on https) → shell opens `/native/auth/{provider}/start?challenge=…` in
  ASWebAuthenticationSession / Auth Tab → the shared web callback branches on intent `NativeHandoff`
  (`NativeSocialSignInCallback`: rules 1-4, never signs the browser in, failures audited, Google with
  `prompt=select_account`) → **our confirmation page** `/native/auth/{provider}/confirm` (`NativeAuthConfirmController`:
  pending sign-in in the cache by a SameSite=Lax cookie of the system browser + form nonce, single-use, standalone page
  without Turbo; only the Continue POST mints the token - never mint it in the callback, RFC 8252 §8.6) → 303
  `com.myspeedpuzzling.app:/native-auth?token=…|error=<SocialLoginFailureReason>` → `POST /native/auth/complete`
  (`NativeAuthHandoffStore`, 2 min, single-use, needs the matching verifier cookie; `Security::login` with the
  provider's authenticator). Never accept a hand-off without the cookie binding, never let a shell open a URL the page
  hands it. Tests: `NativeSocialSignInTest`.
- **Verified https callback + links + quick actions** (`docs/features/mobile-apps/links-and-quick-actions.md`,
  social-sign-in.md "Verified https callback" / "Callback policy"): `NativeAuthCallbackPolicy` - `begin` answers
  `callback: https|scheme` (https only to shells advertising `social-sign-in-https`, per platform
  `NATIVE_AUTH_HTTPS_CALLBACK_IOS|ANDROID`, default off) and `schemeFallback` (bool, the app's platform's scheme switch,
  forwarded in the bridge `start` message only when sent - shells latch to the scheme after a cancel only when it is not
  false; pinned by `NativeContractTest`), `start` refuses the custom scheme where
  `NATIVE_AUTH_SCHEME_FALLBACK_IOS|ANDROID` is off (the system browser's platform). The shell adds `callback=https` to the
  start URL → mode kept by the OAuth state (`NativeAuthHandoffStore::rememberMode`, never in `OauthFlowState`) →
  pending confirmation → **every exit through `NativeAuthAppRedirect`**
  (never `NativeAuthBinding::callbackUrl()` directly) → `https://<site>/native/auth/callback` (`native_auth_callback`, a
  "go back to the app" page only, never forwards). A token's mode comes from the stored pending sign-in, never the URL.
  Links: `NativeAppLinks::ROUTES` (route → tab, exact UUID/token shapes, incl. the account mails' links -
  `EmailedAccountLinksTest`) feeds `/.well-known/apple-app-site-association` and the AndroidManifest App Links filter
  (pinned by `NativeAppLinksTest`, never a `#[NotInNativeApp]` route); `/.well-known/assetlinks.json` fingerprints from
  `ANDROID_APP_CERT_SHA256` (+ the Play App Signing key). The e-mailed sign-in link asks before signing in when the
  visitor is signed in to another account (web too; the reset and deletion links too - `PasswordResetController`,
  `ConfirmAccountDeletionController`) or, in the apps, when this WebView did not ask for it (`SignInLinkCheckController`). Log channel `native_auth`
  counts hand-offs. Quick actions `/native/shortcut/{add,stopwatch,scan,search}` (`NativeShortcutController`); the tab for
  a link or quick action = path configuration property `tab` (regenerate the bundled copies).
- **Native chrome** (`docs/features/mobile-apps/native-chrome.md` - WP11-WP14; contract pinned by
  `NativeContractTest`, never rename a pinned name): components `auth-state` (a sign-in/out or a switch of account - `account` = the player's id - starts every tab
  except the one whose page REPORTED over from its start URL, the tab in front included (the player may switch tabs before the report; #594 -
  iOS `TabStartOver.tabsToStartOver`, Android `TabStartOver.plan`: a sign-out reported by another tab than Home still lands at Home and
  restarts the reporter too; Android restarts the tab in front with `clearAll` + a REPLACE of its start URL once no visit runs there -
  `TabStartOver.frontPoll`, hard wait 20 s, soft 2 s - never `Navigator.reset()`, blank in front; iOS waits for a running push/pop first); on Android also a tab restored after an activity recreation; on both a page the app loaded in a
  hidden tab by itself - preload, start-over, until a visit starts there in front - does not report, not the avatar, not the badges: iOS
  `TabStartOver.counts`, Android `AuthStateTracker.counts`), tab preload (Puzzles, Community, Profile load hidden 1 s after the first render, 0.6 s apart - iOS `TabPreload`, Android `TabPreload.kt`; Add stays lazy), `button` (native bar buttons per tab root from `native/_nav_buttons.html.twig`; a shell with
  it gets **no web header**, `/native/{locale}/more` holds every menu/footer link - `NativeMorePageTest`),
  `system-browser` + path property `open_externally` (files, print sheets, Turbo-less pages open in the system browser;
  a signed-in one via `POST /native/browser-ticket` → `/native/browser/t/{ticket}`, single use, 60 s, stateless
  firewall `native_browser` - a new download or Turbo-less layout must go into `NativePathConfiguration::EXTERNAL_ROUTES`
  / `DOWNLOAD_ROUTES`, `NativeNoDeadTapsTest`), `share` (`native_bridge.js` `sendToNative()`), `link-menu` (long press on a link: Open / Copy / Share + page actions; links = `html.native-link-menu` in `_native-app.scss`, URLs = path property `link_menu: false`); Android `image-menu` (long press on a picture); `image-actions` (share sheet Copy/Save). `share`: a site path only. `app-settings` (the app's page in the system settings - the scanner's "camera not allowed"
  message) and, Android only, `overlay` (system Back closes the page's open search bar / modal / dropdown first; the
  shell's callback is enabled only while one is open, so predictive back stays) - docs/features/mobile-apps/rc-fixes.md. `search`
  (native search screen: iOS `SearchScreen`, Android `MspSearchFragment`, page `native_search` - docs/features/site-search.md). The apps' bridge
  elements sit at the END of `base.html.twig` with `{%~` (the web output and the live components' line-based ids stay
  byte-identical - golden tests). Native error screen + `POST /native/visit-error` beacon (`native_app` log channel),
  localized alerts, light only. **Blocked by the site's protection** (native-chrome.md): after a 401/403 or a page
  without Turbo the shells send one GET of the page (`BlockCheck.swift|kt`) and, when the edge answered (CrowdSec
  ban/check page, `X-Blocked-Reason`, 429), show "Your network is temporarily limited" with Verify (a plain in-app web
  view), Try again, Contact support - never a bypass for the app user agent; the site's own pages are recognised by
  their `turbo-cache-control` meta, so a new app layout keeps it (`NativeSnapshotCacheTest`). **JS error beacon** (native-chrome.md): inline ES5 listener at the end of
  `base.html.twig` (apps only) → `POST /native/js-error` (`NativeJsErrorController`, max 5 per page, cleaned by
  `NativeJsError` - never a query, token, path or page text, the route name only); first report of an error an hour =
  warning → Sentry (`NativeJsErrorSentryGrouping`, 30/h), the rest info (Loki).
  Quiet while the page is left or hidden; a ChunkLoadError is always info; build hashes and chunk numbers are cut from the message. **Navigation timing** (native-chrome.md): the
  next inline ES5 script → `POST /native/nav-timing` (`NativeNavTimingController`, cleaned by `NativeNavTiming`):
  Turbo visits from `turbo:load`'s timing + cold loads (PerformanceNavigationTiming), each with `hidden_ms` (flagged,
  never dropped), batches of 10 (pagehide, 3 s hidden, or 10 gathered);
  one info line per sample on channel `native_timing` (own handler, excluded from Sentry) - labels only: route name,
  platform, version/build, `NetworkRegion` continent from the profile; never IP, player, path. **Portrait only** (iOS in `AppDelegate`, the
  plist keeps all four for upload validation; Android `screenOrientation`, large screens still turn).
  `NATIVE_APP_MIN_VERSION_IOS/_ANDROID` + `NATIVE_APP_MIN_BUILD_IOS/_ANDROID` = the "please update" page (off; GET pages
  only, the shells' and widgets' JSON exempt - `ALWAYS_ALLOWED_ROUTES`). Sentry tags
  `app.platform` / `app.version` / `app.build`. Every layout the apps visit has the `turbo-cache-control` meta
  (`NativeSnapshotCacheTest`).
- **Page cache, stage A** (native-chrome.md "Page cache"): class A routes
  (`NativeSnapshotPolicy::INSTANT_ROUTES` - FAQ, guides, data deletion, help, API docs: nothing live, no form
  or mark-read) get `turbo-cache-control: no-preview` (restore visits only - Back, "previous page", the ☰ hand-off; a preview blinks on iOS) in shells advertising
  `top-bar` + `nav-badges`; everything else, the web (byte-identical) and older shells `no-cache` - forgetting a page makes it fresh.
  A new A route needs a reason there and must stay out of `NEVER_INSTANT_ROUTES` and every form / sheet / live list
  (`NativeSnapshotPolicyTest`).
  `assets/native_page_cache.js` (apps): wraps `Turbo.navigator.startVisit` (Hotwire iOS #276: a visit carrying a
  response never meets a copy), drops every WebView's copies on any form submit, Live
  Component action or viewer change (`data-msp-viewer` on the `msp-native-auth` meta; generation in localStorage + body
  stamps), not kept after a redirect / with a modal, the search, a busy component, a flatpickr second input or a changed field
  open (TomSelect / flatpickr widgets are taken back to the plain field in the copy; a `<body>` scroll lock no open overlay owns is
  taken off the copy and, as a safety net, off the live page on render / stream / refresh / shown again - `stale_scroll_lock.js`,
  `StaleScrollLockScriptTest`; crash-reporting.md "Page does not scroll" round two),
  10-minute age cap, fails closed, cleans the copy, never the live page. A restored page
  (`data-msp-snapshot`) sends the counts mirrored in localStorage, never its own (`native_nav_buttons_controller.js`).
  Pins: `NativePageCacheScriptTest` (real Turbo 8.0.23, reproduces #276; an upgrade re-reads the hooks).
- **Page cache, stage B** (native-chrome.md "Page cache, stage B"): class B routes
  (`NativeSnapshotPolicy::REFRESH_ROUTES` - Home, recent activity, puzzle detail, player profile, brand pages + directory,
  Puzzlers, Messages - read on tap, puzzle list, pages held: `data-msp-refresh-hold`, Times boards; reason per route) are kept like A and carry `<meta name="msp-page-cache" content="refresh">` (apps only,
  `native_snapshot_refresh_meta()` - never an `{% if %}` on that line: Twig eats the newline). `assets/native_page_refresh.js`: after Back shows the copy a plain GET
  (no Turbo visit) is morphed into `<main>` only; Live Component roots, widgets, loaded frames, busy forms are never
  morphed; open states, a controller element's class/hidden/inert/style/tabindex, targets' hidden are kept; components
  re-render from the fresh markup (same props) or the server, keeping open states and lazy pictures' `loaded`; scroll anchor kept (F16);
  401/403/404/410/redirect/viewer → replace visit, 429/5xx/offline → copy stays. A new B route needs its controllers audited and must stay out of `NEVER_KEPT_ROUTES` and
  every form / sheet / live list (`NativeSnapshotPolicyTest`). Pins: `NativePageRefreshScriptTest`. Full Times boards: hold from the 1st reveal.
  Background re-renders show no loading state (`data-msp-quiet-render`). List rows keep stable ids (`RefreshedPageRowIdsTest`). **Shown again** (F17, native-chrome.md): a page visible
  again (tab switch, foreground, Back to a copy) fetched > 5 s ago refreshes in the background - B + `REVISIT_ROUTES`
  (`native_you`, no Back copy) by this morph (+ launcher), any other page only
  `#msp-account-notices` from `native_account_notices` (no page GET, no Turbo reload); the Android shell sends `msp:shown-again` (`ShownAgain.kt`, never pauses WebViews).
- **Native feel on the server** (polish.md "Night 2026-12-04"): pull-to-refresh off for clocks, the chat and every
  form page the apps visit = `NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES` (whole-path patterns - a new
  typed-form page goes there; iOS 1.3.1 reads only this list) + Android's `data-native-prevent-pull-to-refresh`, set on
  `<body>` by `native_feel_controller.js` once a POST form is touched and on drag handles, `native_horizontal_scroll.js` on a touched sideways scroller; the same controller does the
  opt-in haptics (`data-native-haptic` on a link/button/form, switches, 422, chat send) - rendered at the end of
  `base.html.twig`, never on `TIME_FORM_ROUTES` (add-result form pages), and it ignores events inside `#modal-frame` and the time form. Long press / press states / hidden web "← Back" links live in
  `_native-app.scss`; its custom properties are the theme's `--cz-*` - prefer SCSS
  variables. `native_menu`, `players_scope`: half height on iOS (native-chrome.md). Profile sub-tabs replace each
  other in the apps (`data-turbo-action="replace"` on sub-tab pages only, never from the profile - a replaced tab root
  blanks on Android). Pages are put in place at once (`html.native-app { scroll-behavior: auto }`); the shells'
  loading state = white, the logo only over a blank screen, never over Back's screenshot (timings: native-chrome.md
  "Loading state and instant scroll", point 4 F13).
- **Slimmed web header** (only shells without `button`; README "Web chrome in the apps"): no
  topbar (its links end `native/_menu_items`; moderators keep it), no logo / sign-in / register / add / guest bell / My
  profile / Hub-Puzzles-Players items; no header on modal pages (`NativePathConfiguration::ALL_MODAL_ROUTES`); no footer.
  Web output must stay unchanged - every change behind `is_native_app()` / `is_web()`, server-side (never the JS
  `html.native-app` class, it flashes).
- **Top bar**: shells advertising `top-bar` get no title text (`no-title`, the `<h1>` is the title),
  the same actions on every non-sheet page (v5), the logo → Home (`data-tab`) only on a tab's first screen (the shells
  decide by the stack), Search, Messages, Notifications / Sign in, ☰ = the menu sheet
  `native_menu` (Variant 1, native-chrome.md "Menu sheet"; `.native-menu*` in `_native-app.scss`; Android `nav-drawer`: ☰ left, drawer - "Navigation drawer") - **about the site only** since 2026-12-05: the
  player's own things are on the Me tab's **"You" page** (`native_you`, native-chrome.md "You page" - the tab's
  start URL and its gate send top-bar shells there, `NativeTabController::startsOnTheYouPage()`; an ordinary page,
  never a modal; older shells keep the profile + full `/more`). The tab is labelled **"Me"** since F9 (Já, Ich, Yo,
  Moi, マイページ - shell labels = `native_app.titles.*`, `NativeTitlesTest`); a re-tap on a tab's first screen taps the
  page's `a[data-native-tab-retap]` (You page → own profile) else scrolls up, Add's form too (F11; native-chrome.md "Tab re-tap"). "Your account" + two chips come
  from `_account_menu_items.html.twig`, the web dropdown's own list (`_account_menu_macros.html.twig` `item()`, modes
  dropdown / tiles / chips - **the dropdown's bytes must not change**: keep its control-flow lines and call columns;
  `NativeAccountMenuParityTest`; the sheet's Moderation + Admin = the key menu's `_admin_menu_items.html.twig`,
  `NativeAdminMenuParityTest`), the player's picture as the Me tab icon (auth-state `avatar`/`initials`);
  older shells keep `native_top_bar_variant` (native-chrome.md "Top bar"). Unread **count badges** for shells
  advertising `nav-badges`: `button` fields `badge` / `badgeLabel` from the web header's own count queries (Messages
  includes pending requests to the player), live via
  the Mercure `/unread-count/` stream (it also replaces `#native-nav-badge-messages`, a number only) + event `badges`,
  and `GET /native/unread-counts` on foreground - never new counting logic (`BlocklistCanaryTest`). Both shells
  pre-fill a new screen's bar from the stack's last buttons and keep the items when `connect` sends the same ones
  (`NavBarPrefill.kt` / `.swift`). iOS 26+ tab pages run under the system's glass bar (`GlassTopBar`, insets set by
  every screen; sheets + iOS 17-18 keep the white `TopBarAppearance`); Android's bar lifts to `$gray-200` on scroll
  (`TopBarLift`, docked strips via `html.native-top-bar-lift`) - native-chrome.md "Glass top bar".
- **Native titles**: `<title>` in the apps = `native_title` block (default: `title` before the first " – "); tab roots
  and any title wider than a small phone's bar override it (`native_app.titles.*` = the tab bar's words) -
  `NativeTitlesTest` (tab roots + More page links, 6 locales, max 22 columns).
- **Auth in the tabs**: a tab root must be an ordinary page, never a modal - guest Add / Profile start on
  `native_sign_in_gate`. Sign-in / sign-up started there or on the welcome page carries `return=/native/after-sign-in`
  (`NativeHistoricalLocationController`), which sends the apps to `/refresh_historical_location` (modal closes, tab
  reloads; the gate redirects a signed-in player once) - only at the end of a Turbo form submission (`Accept` has
  `text/vnd.turbo-stream.html`); loaded as a page it redirects to `/native/tab/profile` (else a loop on Android). The
  e-mailed link never lands on it (`LoginLinkSuccessHandler::linkReturnUrl()`,
  the code does) and submits through Turbo on iOS, legacy accounts excepted (links-and-quick-actions.md "Where the link
  lands in the apps").
  A guest's page visit needing sign-in → `native_sign_in_required` (`LoginEntryPoint`; /login = empty sheet on Android). Never put `*_historical_location` itself into a link or query string - both shells match path rules against path +
  query. Guest-only pages carry `data-controller="native-auth-gate"`
  (revalidates on the `msp-native-auth` storage event / visibility); sign-out in the apps → `native_signed_out`
  (`NativeSignOutSubscriber`, `replace_root`). Tests: `NativeEndpointsTest`, `NativeWebChromeTest`.
- **No state change on GET**: Hotwire Native iOS 1.3.1 (#274) re-requests a tapped link with a fast redirect up to
  three times - actions are POSTs (form, `data-turbo-method="post"` link, fetch). `StateChangingGetRoutesTest` lists
  the reviewed exceptions (idempotent mark-read, callbacks).
- **Store review pieces on the website** (2026-12-02): the Help and support page `contact` (`/en/contact` = the
  stores' support URL, the one public address `Value\SupportContact::EMAIL` = support@myspeedpuzzling.com, used by
  every page, e-mail, legal text and store listing - never a personal address in public, `ContactControllerTest` guards it); `_legal_links.html.twig` (support, privacy, terms, data
  deletion) at the end of the app menu (`native/_menu_items.html.twig`) and in Edit profile (apps only) - the footer
  is hidden in the apps; **no Google Analytics in the apps** (`load_analytics … and is_web()` in `base.html.twig`;
  server-side activity analytics stay, split web/iOS/Android - `docs/features/activity-analytics.md`); the Terms' Stripe membership part only on the web
  (`terms_of_service.membership_v2`; the in-app subscription section `terms_of_service.store_membership_v2` and
  privacy §6 naming Apple and Google exist only in the drafts); minimum
  age (Jan 2026-12-03: GDPR Art. 8 age - 15 CZ, 13-16 elsewhere in the EU/EEA - else 13; texts only, no age gate); the
  drafts (`*_v2` keys) render only with `LEGAL_TEXTS_V2` (off until Jan approves - `docs/features/feature_flags.md`),
  the web keeps the texts in force;
  "Report" on profiles, result comments and listings (`docs/features/content-reports.md`). `ContactControllerTest`
  pins them with both app user agents.
- **Push notifications** (`docs/features/mobile-apps/push-notifications.md`, WP20): every bell `Notification`
  (`NotificationCreated` event, recorded by the entity) and every chat message of an accepted conversation, plus the
  followed players' times (bulk SQL → `PushFollowedPlayerTime` from `NotifyWhenPuzzleSolved`, off by default). Texts =
  the bell row's keys via `GetNotifications::oneForPlayer()` + `PushComposer` (exhaustive `match`: a new
  `NotificationType` needs a text/path and a category in `PushCategory::ofNotificationType()`); a chat push =
  sender name (else `#CODE`, as the chat shows) + text; a push never names a player blocked either way. Device lookup first, then category (`PushSettings`, page
  `push_notification_settings`), then the burst limit `push_per_player` (`PushFanOut`), one async `DeliverPush` per
  device (`HandledOutsideTransaction`, APNs ES256 JWT / FCM v1 service-account token, HttpClient, no SDK; retried by the transport, dropped after an hour; dead token → `RemovePushDevice`). **Never a
  token in a log or Sentry**: the clients use `push.http_client` (no framework logger - the APNs URL ends in the
  token), scrub exception messages, `GenericObjectSerializer` redacts the messages' `token`,
  `PushTokenSentryScrubber` (`before_send` + `before_breadcrumb`) - guarded by `PushTokensNeverLoggedTest`. A new
  password removes all the player's phones (`PushDeviceRevocation`); the Push notifications page lists them with Remove. Devices: `POST /native/push/register` (bridge component `push`,
  stateless CSRF `push_device`, HttpOnly `msp_push_installation` cookie) - sign-out removes that installation
  (`PushDeviceSignOutSubscriber`), account deletion by FK. Secrets `APNS_PRIVATE_KEY`, `FCM_SERVICE_ACCOUNT_JSON`
  (empty = no push). Only an error naming the token removes a device. The page re-registers unless the server knows this installation
  (`push_device_registered()`). Tests: `PushNotificationsTest`, `PushNotificationsHandlersTest` (`PushHttpMock`),
  `PushComposerTest` (every type × 6 locales). **Soft ask** (push-notifications.md "Asking for permission"):
  `push/_soft_ask.html.twig` (`native-push` mode `ask`) after a sent chat message, in a conversation with replies, on a
  fresh `added_time_recap` of a player with favorites (never in the add form) - only while `status` is `undetermined`,
  30 days after it was shown (localStorage, `assets/push_soft_ask.js`); its Allow after a saved time also switches on (never over a stored off)
  `followed` (`SwitchOnPushCategory`). One `native-push` sender per page: the shells reply by event name. **Opens**: `PushFanOut` writes `sent_push` + `?pushed=<id>`;
  `PushOpenedSubscriber` → `RecordPushOpened` (once, owner); export `pushes`.
- **Home-screen widget** (`docs/features/mobile-apps/widget.md`): `GET /native/widget/community_v1.json`
  (one 10-minute snapshot for everybody, ETag without `generatedAt`) names only public players
  nobody blocked, solo, not imported, not suspicious; the fastest only when plausible, else `mostSolved`. Version 1 =
  native contract (only additions). **Android personal modes** (widget.md "Personal widget", per widget: My
  stats, Puzzlers I follow): read-only `NativeWidgetToken` via bridge component `widget`, accepted only by
  `me_v1.json` (firewall `native_widget`, `NativeWidgetUser` = `ApiUser`: blocks + allow list apply; 30 days, ends on
  a new password, on sign-out best effort). iOS `ios/MySpeedPuzzlingWidget` (WidgetKit, no App Group: community only), Android
  `app/.../widget/` (Glance + WorkManager). Tap → `/native/widget/open?show=me|following`.
- **Store review demo accounts** (releasing.md "Store review demo accounts"): `myspeedpuzzling:review-account:create`
  reads JSON from stdin (password as an argon2id hash only - never typed into a form, never printed) →
  `CreateReviewAccount`: verified account + player, private + `ranking_opted_out`, every switchable e-mail off, refuses a
  registered e-mail or taken code; membership via nested `GrantMembership` - `"lifetime"` (2199, never 2099), a past date
  = ended (no trial, the page offers the subscription; `NotifyWhenMembershipStarted` skips an already-ended grant), null =
  none. Push stays at its defaults (no `PushSettings` row; a phone must opt in anyway). Four accounts; credentials only in Jan's `~/Documents/myspeedpuzzling/`
- **In-app store billing - server** (H spec, `STATUS.md` "In-app billing - server"; the shells' `store-subscription`
  component and the paywall are WP4-WP6): `POST /webhooks/app-store` (Apple JWS, `AppStoreSignedDataVerifier` pins
  `config/store-billing/AppleRootCA-G3.cer`) and `POST /webhooks/google-play` (Pub/Sub OIDC, `GooglePlayPushVerifier`)
  on the `stateless` firewall - they only verify and dispatch `HandleStoreNotification`; 503 = the store retries.
  App-only routes carry `#[OnlyInNativeApp(bridgeComponent: 'store-subscription')]` (404 to the web and to binaries
  without the component): `POST /native/store/{apple,google}/purchases` (attach / restore, CSRF `store_purchase`,
  answer `{"result": …}`), `GET /native/store/apple/intro-eligibility`. The canary pins that every
  `Controller\StoreBilling` route is a webhook or app-only. Store product ids (`AppStoreProducts`, `GooglePlayProducts`)
  are part of the frozen native contract. Tests fake the stores with `FakeStoreBillingGateway` /
  `StoreBillingHttpMock` and sign with `tests/StoreBilling/Apple/AppStoreTestPki` - never weaken production verification.
  App Store-initiated purchases (iOS `PurchaseIntent`) are never bought by the shell: it opens `/native/membership/open?plan=`
  (`NativeMembershipOpenController`, `#[OnlyInNativeApp]` without the component so it works with the switch off) →
  `membership?plan=` (paywall preselects) or, for a guest, the Profile gate with `next=membership` (store-billing-bridge.md).
- **In-app store billing - web** (WP4, `STATUS.md` "In-app billing - web" = the bridge contract as built): paywall
  `membership/native_store.html.twig` only when the UA advertises `store-subscription` and `InAppPaywall::offersTo()`
  (nothing paid alive, Stripe asked fail-closed); prices only the store's `displayPrice`; Terms, Privacy, Restore;
  trial box (the web's look, buys the monthly plan with the trial) and trial lines only when `StoreTrialEligibility`
  (switch `STORE_BILLING_OFFER_TRIAL`) and the component's `introOffer` agree; the price after the trial as prominent as
  the trial's title (STATUS "Stream: paywall-layout"). Status page by billing source (Manage only for this app's own store). **iOS pages never name Google Play**
  (2.3.10: notices, Terms section, deletion notice say "outside this app"). Web page / e-mails / deletion notice of a
  store subscriber point to the store, never Stripe. Tests: `InAppMembershipTest`, canary `SELLING_APP_USER_AGENTS`.
- **In-app store billing - operations** (`docs/features/mobile-apps/billing-runbook.md` = console checklist, env vars,
  runbook): reconcile `myspeedpuzzling:store:reconcile [--store=google_play|app_store]` (repeatable, default both; one
  store's rows, warnings and - only with the App Store - Apple's history) → `ReconcileStoreSubscriptions` (re-reads through
  `SyncStoreSubscription` what `GetStoreSubscriptionsToReconcile` names - expiry ±3 days, pending / grace / retry,
  unacknowledged Google, failed notifications - plus Apple's notification history; never fails on an outage, one summed
  warning; 48 h warnings). `/admin/store-subscriptions` (+ detail, POST re-sync). Trial = 1-week intro offer,
  `StoreTrialEligibility` (no membership row ever, no account age), `STORE_BILLING_OFFER_TRIAL` off until the
  products exist. A reversed refund gives access back (the live state decides). Account deletion also revokes the
  Sign in with Apple refresh token (`OauthIdentity::$appleRefreshToken`, stored at every Apple sign-in,
  `RevokeAppleSignInTokens` after the commit, best effort). **Selling is switched per platform**
  (`STORE_BILLING_ENABLED_IOS` / `_ANDROID`, default off): `PlatformDetector::sellsInApp()` = component + switch is the
  one check for the paywall and `sells_membership()`; the guard 404s the store purchase routes while off; nothing sells
  while `LEGAL_TEXTS_V2` is off. A ledger row moves to another living player whose account token the store's fresh
  answer carries (Apple chains live for ever) - `owner_history`, admin "Assign to player". `SyncStoreSubscription` holds
  the subscription's lock around the store read. `StorePurchaseGone` = final, never a retry. Vouchers touch Stripe only
  for a Stripe-managed row (`isManagedByStripe()`).
- **Store listings** (`docs/features/mobile-apps/store/updating-listings.md` = the runbook): texts in
  `ios/fastlane/metadata` + `android/fastlane/metadata/android` (all locales in one change, `check.py` limits and banned
  words), numbers = rounded-down floors of the homepage counters kept by `tools/store-metadata/refresh_numbers.py`
  (monthly + before a release; `--verify` = same numbers in every locale; never type a number by hand in another
  format). Upload only through `.github/workflows/store-listings.yml` (dry-run first; App Store between versions =
  promotional text only, everything else with a version; never submits, never creates a version; Play inert until
  `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON`).
- **Camera + microphone in the web view** (2026-12-03, STATUS "Stream: legal-code"): the online competition's page and
  studio run inside the app and use getUserMedia. iOS: `UIController` grants capture to our host, permission texts in
  6 locales name online competitions + the live studio, `allowsInlineMediaPlayback` on (`AppDelegate.swift`). Android:
  Hotwire's `WebViewPermissionDelegate` grants our registered origins after the runtime prompt **only for permissions
  the manifest declares** (`CAMERA`, `RECORD_AUDIO`, `MODIFY_AUDIO_SETTINGS`) - a new capture type needs its manifest
  line. Store privacy answers: `store/privacy-answers.md`
