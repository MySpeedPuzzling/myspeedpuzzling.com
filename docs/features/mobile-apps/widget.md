# Home-screen widget: the community's last 24 hours

Jan's idea (2026-12-02): a home-screen widget that shows what the whole community did in the last 24 hours. It shows
nothing personal and gives people a reason to open the app. Status: built on branch `mobile-widget`. It ships in 1.0
if it is verified on real phones in time (V1-PLAN.md), otherwise in 1.1.

## What it shows

| Size | Content |
|---|---|
| iOS small, Android 2×2 | "Last 24 hours": puzzles solved (large), puzzlers, the fastest 500-piece time (or the pieces when there is none) |
| iOS medium, Android 4×2 | the same numbers, plus a card for the fastest plausible 500-piece solo solve: time, puzzle, flag + player, pieces · brand. With no fastest solve it shows the most solved puzzle of the day ("14× solved", puzzle, pieces · brand), else the latest solve, and with no solve at all a "quiet so far" line |
| iOS large, Android 4×4 | the medium content, plus "Just solved" (the 3 newest named solves: player, puzzle, pieces, time, clock time) and the all-time total |
| iOS lock screen | rectangular (solved, fastest) and inline ("🧩 1,284 puzzles solved") |

A tap opens the app's **Community** tab and, in it, the live activity feed (the page behind "Just solved"). The
locale-free `/native/widget/open` (`NativeWidgetOpenController`) redirects once to `recent_activity` in the player's
language, so the destination can change without a release. Back leads to the Players page, the tab's root. Both shells
route it the same way as links and pushes, and wait for a tab that was never opened:
- iOS: `widgetURL` `com.myspeedpuzzling.app:/widget/tab/community` → `WidgetLink` → `openIncoming(_:fallbackTab:)`
  (`IncomingLinks.swift`). A cold start reads the URL from `connectionOptions.urlContexts`.
- Android: an explicit intent with the extra `msp_tab=community` → `MainActivity.openWidget` → `routeWhenTabSettled`.
  It runs in `onCreate` (not when restored, not from Recents) and in `onNewIntent` after the sign-in callback's early
  return, and the extra is used up once read.

The widget only names a tab; neither shell opens a URL from the payload.

Look: the Prism tint of the app icon as a pastel gradient in light mode and deep navy in dark mode. The solved number
uses a coral → indigo gradient and the fastest time is set large. The logo mark is in the header. Words come from the
apps in all 6 locales (iOS `MySpeedPuzzlingWidget/<lang>.lproj/Localizable.strings`, Android
`res/values*/strings.xml`, keys `widget_*`). The payload carries numbers and names only.

## Server: `GET /native/widget/community_v1.json`

`NativeWidgetCommunityController` → `NativeWidgetCommunity` (payload, pool `native_widget_cache`, 10 minutes) →
`GetCommunityPulse` (4 statements on the `tracked_at` index, about 40 ms cold on a production-sized copy) +
`HomepageStatistics::all()` (the homepage's all-time numbers, already cached for 60 s).

- Public, no sign-in, on the `stateless` firewall (`config/packages/security.php`): no session, so it never refreshes a
  signed-in visitor's cookie. `Cache-Control: public, max-age=600, s-maxage=600`, `X-Robots-Tag: noindex`, no
  cookies. robots.txt already disallows `/native/`.
- **ETag** = a hash of the payload **without `generatedAt`** (`NativeWidgetCommunity::etag()`): widgets ask 30 minutes
  apart, so a hash of the body would always be from an older snapshot; this way a widget gets 304 whenever the numbers
  and names it shows are unchanged. A local check through Caddy's gzip (which adds `-gzip` to the ETag) answered 304;
  production's edge is not checked.
- **Bot-blocker / edge:** covered by the `/native/*` exemption that is live on production (D113). Nothing about the
  edge belongs in this repo.
- **Native contract (V1-PLAN.md §5.3):** version 1 only ever gains fields. Never rename, retype or reuse a field. A
  breaking change gets the new name `community_v2.json`. `NativeWidgetCommunityTest` pins the keys.
- `refreshAfterSeconds` (1800) is the server's lever: the apps wait at least this long before they ask again. iOS clamps
  it to 15 min - 6 h and Android to 30 min - 6 h. Raising it slows every installed widget without a release (it can
  only narrow, D7).

```json
{"version":1,"generatedAt":"2026-12-02T09:31:05+00:00","refreshAfterSeconds":1800,
 "last24h":{"solved":812,"puzzlers":344,"pieces":512340},
 "fastest":{"seconds":1700,"pieces":500,"puzzle":"…","brand":"…","player":"…","country":"cz","at":"…"},
 "latest":[{"seconds":1837,"pieces":500,"puzzle":"…","brand":"…","player":"…","country":"cz","at":"…"}],
 "mostSolved":{"puzzle":"…","brand":"…","pieces":500,"solves":14},
 "allTime":{"solved":523496,"puzzlers":11320,"pieces":263226251,"hours":609464}}
```

### Who and what is counted, who is named (`GetCommunityPulse`)

- **The window:** results tracked in the last 24 hours (rolling, UTC). Not suspicious. Not imported (`created_via`
  `event_import` / `spreadsheet_import`, nor `bulk` - a backlog marked as solved in one go - which are history and not
  today's puzzling). Not finished more than 48 hours
  earlier (a backfill typed in today; `finished_at` may carry only a day, hence the second day). Not dated to a month or
  a year only (`finished_at_precision`).
- **Numbers:** solves = `CountsAsSolve` (an unfinished result is not a solve), pieces = `piecesPuzzled()`, puzzlers =
  distinct people (the solo tracker, plus the registered members of a pair or team). These are aggregates without
  identity, so private players count here.
- **Named rows** (fastest and latest) are solo results with a tracker, from a **public** player (`is_private = false`,
  the raw column) **whom nobody blocked** (`user_block.blocked_id`, self and admin blocks alike), on a puzzle that is
  not secret (`hide_until`). The fastest is a 500-piece solo time (`FASTEST_PIECES`) and leaves out players who opted
  out of rankings (`docs/features/opt-out.md`): it is a ranking of the day.
- **The fastest must be plausible.** It names a player on every home screen, and nothing is marked suspicious when it
  is saved (the time verification scan runs at 04:19 and 16:19). So a typo ("3:20" typed for 3 h 20 min) or a made-up
  time would otherwise be exactly the day's fastest. `GetCommunityPulse` takes the 10 fastest candidates and shows the
  first one that passes all of these:
  - added at least 30 minutes ago (`FASTEST_SETTLED_MINUTES`), so the player's own edit or delete comes first;
  - not under 15 minutes (`FASTEST_FLOOR_SECONDS` = 900). The fastest 500-piece solo times on record were 16:30 and
    above in December 2026, so this leaves room for a new record and none for a typo;
  - no open time verification case (`suspicious_time_case` pending or marked);
  - on a puzzle with at least 10 other solo times (`FASTEST_PUZZLE_MIN_TIMES`), not faster than 0.75× the fastest of
    them (`FASTEST_PUZZLE_RATIO`). Beating a well-solved puzzle's record by more than a quarter is not believed.

  If none passes, `fastest` is null and the widget shows **`mostSolved`**: the puzzle solved most often in the window,
  with at least 2 solves. Every kind of result counts, nobody is named, and a secret puzzle is never shown. Tests:
  `NativeWidgetCommunityTest::testTheFastestIsOnlyAPlausibleTime` and
  `testWithoutAPlausibleFastestTheMostSolvedPuzzleIsTheHighlight`. "Fastest today" stays the label for the rolling 24
  hours (Jan, 2026-12-02).
- **Why there are no per-viewer rules:** the snapshot is one shared answer, cached by us and by anything in between,
  and the widget sends no cookies. A viewer's allow list or blocks must never reach it. So the strictest rule applies
  to everybody: private players are never named, and a player anybody blocked is named for nobody. This is kept
  deliberately as the safe default (2026-12-02, Jan informed). It has two known costs. First, anyone can take any
  player out of every widget by blocking them, and the fastest then quietly becomes the second fastest. Second, a
  blocked player who watches the public JSON at a quiet hour could notice they never appear. Guards: `BlocklistCanaryTest` and
  `PrivateProfileCanaryTest` (`testTheWidget…`), the entries in the blocklist, private-profile and trackerless coverage
  tests, and `NativeWidgetCommunityTest` (the same bytes for a guest, a blocker and the private player's friend).

## iOS: `ios/MySpeedPuzzlingWidget` (WidgetKit extension)

- Target `MySpeedPuzzlingWidget` in `project.yml`, bundle id `com.myspeedpuzzling.app.widget`, embedded in the app. It
  has its own hand-kept Info.plist, preprocessed like the app's: the versions and `MSP_BASE_URL` come from the same
  build settings, so the TestFlight job's overrides reach it, and `NSAllowsLocalNetworking` is in Debug only.
- It has **no App Group and no entitlements**: the widget fetches the public JSON itself (`CommunitySnapshotLoader`,
  `URLSession` with protocol caching, so the ETag and max-age work) and keeps the last good payload in its own
  `UserDefaults`. Without a connection it shows the last numbers, or a "no connection" line before it ever had any.
- Timeline: one entry, next refresh after `refreshAfterSeconds` (clamped). After a failure it retries in 15 minutes.
  User agent: `MySpeedPuzzling iOS/<version>; widget`.
- Privacy manifest `MySpeedPuzzlingWidget/PrivacyInfo.xcprivacy`: no tracking, nothing collected, `UserDefaults`
  with reason CA92.1 (the widget's own cache). Checked locally with a Release build and the TestFlight overrides
  (`CURRENT_PROJECT_VERSION`, `MSP_BASE_URL`, `MSP_DISPLAY_NAME`): both plists carry them, and neither has
  `NSAllowsLocalNetworking`.
- Signing: automatic signing with the App Store Connect key (`-allowProvisioningUpdates`) registers the extension's
  App ID and makes its profile. Nothing has to be done in the developer portal by hand. The first TestFlight run after
  the merge is the check (see STATUS).

## Android: Jetpack Glance (`android/app/src/main/kotlin/com/myspeedpuzzling/app/widget/`)

- `CommunityWidget` (GlanceAppWidget, `SizeMode.Responsive` small / medium / large) and `CommunityWidgetReceiver`
  (in the manifest, `res/xml/community_widget_info.xml`, 2×2 by default, resizable, preview layout).
- `CommunityWidgetWorker`: WorkManager, unique periodic work (30 min, `KEEP`, network required), enqueued in the
  receiver's `onEnabled` / `onUpdate` and cancelled in `onDisabled`. Never enqueued from `provideGlance`, because
  scheduling work there re-triggers updates in a loop. It fetches the JSON (`HttpURLConnection`, ETag → 304, user
  agent `MySpeedPuzzling Android/<version>; widget`), stores the raw JSON in SharedPreferences, writes it into every
  widget's Glance state (`PreferencesGlanceStateDefinition`) and calls `update()`. The composition reads the state:
  a running Glance session recomposes on `update()` but does not call `provideGlance` again, so a payload read in
  `provideGlance` would stay stale (seen on the emulator). A widget placed fresh falls back to the stored JSON.
  When the server asks for a longer pause than 30 min, it skips fetches until then.
- `CommunitySnapshot.parse()` (org.json) has JVM tests in `CommunitySnapshotTest`.

## Personal widget (Android, 2026-12-12)

A tester asked to choose what the widget shows. Android places one widget and asks **"What should the widget show?"**
(`CommunityWidgetConfigActivity`, `android:configure` + `widgetFeatures="reconfigurable"`: asked when it is placed, again
from the widget's long-press "Reconfigure" on Android 12+). Each widget keeps its own choice (`WidgetMode` in its Glance
state, key `mode`), so two widgets can show two things. A widget placed before this, or holding an unknown value, shows
the community.

| Mode | Shows | Tap opens |
|---|---|---|
| Community today (`community`) | the snapshot above, unchanged | Community tab → live feed (`/native/widget/open`) |
| My stats (`me`) | this month's solves, level + progress to the next, MSP Rating (500 pieces) + rank | Me tab → own statistics page (`?show=me`) |
| Puzzlers I follow (`following`) | the newest results of the followed puzzlers (1 / 2 / 4 rows by size); the large My stats widget adds 1, from 340 dp tall 2 | Home tab → the catch-up feed (`?show=following`) |

**Auth: a read-only widget token, never a session or a PAT.** The widget runs without the WebView's cookies, so the
signed-in page hands the shell a token through the new bridge component `widget` (`native_widget_controller.js`, the
element at the end of `base.html.twig`, only for a shell advertising `widget`; a guest page sends none and the shell
forgets its token and the numbers at once - also on another account). A Turbo preview or a page restored from the
apps' page cache sends nothing (`html[data-turbo-preview]`, `body[data-msp-snapshot]`): a copy is no proof of who is
signed in now; every page loaded from the server reports, so nothing is lost.
- `NativeWidgetToken`: `mspw1.<b64url user id>.<expires>.<signature>`, a bearer credential: Symfony's
  `SignatureHasher` over the account's `email` + `rememberMeSignatureSecret` with its own secret (kernel secret +
  purpose) - no table. A new password or a new e-mail always ends every widget token of the account. A sign-out ends
  them only through the remember-me generation, and that is **best effort**: a cross-site `/logout` does not bump it
  (`RevokeRememberMeOnSignOutSubscriber`), and the bump gives up after a 3 s lock timeout (`RevokeRememberMeCookiesHandler`,
  fail-open so the sign-out still happens) - then a token stays valid until it expires. A sign-out in the app makes the
  shell forget its token at once either way. **30 days**, short on purpose: every app page hands over a fresh one, so
  only a player who has not opened the app for a month opens it once again; expiry rounded to the UTC day so a day's
  pages hand over the same token. Never in Sentry: `AuthorizationHeaderSentryScrubber` withholds the `Authorization`
  header (also a personal access / OAuth2 token) in events, transactions and breadcrumbs.
- Accepted only by `GET /native/widget/me_v1.json` on its own stateless firewall `native_widget`
  (`NativeWidgetTokenAuthenticator`, `Authorization: Bearer …`) → `NativeWidgetUser`, an **`ApiUser`**: `HiddenPlayers`
  and `PrivateProfileAccess` read the player's own blocks and allow list through `ApiViewerRelations`, exactly as on
  their own pages. Not a PAT on purpose: no write power, nothing in the player's token list to explain.
- 401 (wrong / old / revoked) → the widget drops the token and asks to sign in to the app. The shell never logs it
  (`ShellTrail.bridge` = event names; the worker logs the path only).

**`me_v1.json`** (`NativeWidgetPersonal`, `private, no-store`, no cookie, `noindex`, version 1 = native contract like
`community_v1.json`): `version`, `generatedAt`, `refreshAfterSeconds` (1800), `player {name, country}`, `month {month,
solved}` (Statistics page counts: `GetPlayerSolvedPuzzles::countSolvesPerMonth()` - solo + pair/team, never suspicious
or unfinished; a result counts in the month of its own finish date, "this month" = now in the player's time zone; no
previous month - the Statistics page's month-over-month delta is members-only), `progress {level, xp, xpToNextLevel, levelProgress}`
(null unless XP is shown to the player - `XpFeatureGate` - and they did not opt out), `rating {pieces, rating, rank,
total}` (`GetPlayerRatingRanking::allForPlayer()`, null when opted out of rankings or unrated), `following[]` (≤ 5 from
`GetRecentActivity::ofPlayerFavorites()`: never suspicious, blocked players left out; a private player the viewer may
not see, an imported result, a relay leg and a secret puzzle (`GetSecretPuzzles` - the feed itself hides only a
secret puzzle's picture; Home's feed leaves it out, so does the widget) are **left out**, not masked; a pair/team names only its visible members,
`groupSize` counts all; the feed's LIMIT runs before these filters - and before its own private-player filter - so
15 candidates first and, when fewer than 5 rows are left, one more read of 60). Nothing members-only. Hidden-until results are no results yet, so they cannot appear.

**Android**: `WidgetComponent` → `WidgetAuthStore` (app-private SharedPreferences: token, account, last payload;
`WidgetTokenChange` decides keep / refresh / drop). `CommunityWidgetWorker` counts the personal widgets on each run,
fetches `me_v1.json` only while one exists and a token is there (30 min to 6 h by `refreshAfterSeconds`), writes the
payload + "signed in" into every widget's state; `refreshPersonal()` runs at once when a token arrives or goes. A fetch
takes seconds, so its answer is stored - and its 401 forgets - only while its token is still the stored one
(`savePersonalIfToken` / `forgetIfToken`, compare-and-set under one lock with the bridge's `accept`): a late answer for
account A never lands after a switch to B, a 401 on an old token never wipes a fresh one (`WidgetAuthStoreTest`).
Compositions in `PersonalWidgetContent.kt` (Responsive sizes small 120×120, medium 250×120, large 250×280 and tall
250×340 dp - Glance draws the layout of the largest size that fits, so a layout must fit its size's minimum: the large My
stats = month + level/rating cards + 1 followed result, tall + 2; the community widget treats tall as large); strings in
the 6 `widget_strings.xml`. JVM tests: `PersonalSnapshotTest`, `WidgetModeTest`, `WidgetTokenChangeTest`,
`WidgetScheduleTest`. Server tests: `NativeWidgetPersonalTest` (incl. a pair with a private member and a team with a
blocked one), canary methods in `BlocklistCanaryTest` / `PrivateProfileCanaryTest` / `TrackerlessTimeCanaryTest` (a
claimed imported result stays out) / `HiddenResultCanaryTest` (a follower's widget, before and after the release),
`NativeContractTest`.

Walked on the emulator (Pixel AVD, debug build with an injected token + payload, 2026-12-12): placement asks the
question, Back cancels the placement (no widget), Done saves the mode; Reconfigure preselects the current mode, Back
keeps it; My stats small / medium / large (1 followed row) / tall (2) and Puzzlers I follow drawn; a tap on a Puzzlers I
follow widget, app not running, opened `/native/widget/open?show=following` in the Home tab. Not walked: a real token
from a signed-in page (the dev server ran main), the My stats tap into the Me tab and the server's `?show=` redirect on a
device (redirect: `NativeWidgetPersonalTest`), two widgets in different modes at once, a sign-out clearing the widget
(unit-tested: `WidgetTokenChangeTest`), dark mode. Android 9-11 have no Reconfigure: the mode is chosen
when the widget is placed (remove + place again to change it).

**iOS: not yet.** The WidgetKit extension has no App Group, so it cannot read a token the app stores. Personal modes
there need an App Group (+ Keychain sharing) and an `AppIntentConfiguration` with the same three choices - one release
of the iOS app; the server side is ready (`docs/TODO.md`).

## Lines in shared files (merged with #521, #522, #525, #526 on 2026-12-02)

The branch was rebased onto main after the push, native-chrome, links and free-trial PRs. Later merges must keep these:

- `config/packages/security.php`: `/native/widget/community_v1\\.json$` at the start of the `stateless` firewall's
  alternation, plus its comment. If it is lost, signed-in visitors get a session cookie on the shared answer, and
  `NativeWidgetCommunityTest::testEverybodyGetsTheSameSnapshot` fails. `/native/widget/open` stays on the main
  firewall: it needs the player's language.
- `ios/project.yml`: the app target's dependency `- target: MySpeedPuzzlingWidget` and the `MySpeedPuzzlingWidget`
  target after `MySpeedPuzzlingTests`. The app target keeps `CODE_SIGN_ENTITLEMENTS` and `MSP_APS_ENVIRONMENT`
  (Debug/Release); the widget needs no entitlements.
- `ios/MySpeedPuzzling/SceneController.swift`: `WidgetLink.open(connectionOptions.urlContexts, …)` at the end of
  `willConnectTo`, and `scene(_:openURLContexts:)` calling `WidgetLink.open(URLContexts, …)`.
- `android/.../MainActivity.kt`: `openWidget(intent)` next to `openPush` / `openIncoming` in `onCreate` and in
  `onNewIntent` (after `if (nativeSignIn.handleCallbackIntent(intent)) return`), and the `openWidget` function.
- `android/.../AndroidManifest.xml`: the `CommunityWidgetReceiver` receiver (after the push service's meta-data).
- `android/build.gradle.kts` + `app/build.gradle.kts`: the Compose plugin, `buildFeatures.compose`, the Glance and
  WorkManager dependencies, and the `kotlin-stdlib-common` exclusion.
- `tests/Controller/Native/NativeContractTest.php`: `testTheWidgetEndpointsStillAnswer`.

## Not in 1.0

- A personal variant on iOS: built on Android (above, "Personal widget"); iOS needs an App Group + Keychain sharing.
- Lock-screen accessories were built (iOS rectangular + inline) but checked only in the build. They were not placed on
  a simulator lock screen.
