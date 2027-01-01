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
- It has **no App Group**; its one entitlement is the Keychain group it shares with the app, used only by "My puzzling"
  (below, "My puzzling on iOS"). The community widget fetches the public JSON itself (`CommunitySnapshotLoader`,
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

**Since 1.1.0 nothing is asked any more**: each choice is a widget of its own in the picker ("The picker" below). This
section holds what stays true: the token, the payload, and the old choices of widgets that are already placed.

A tester asked to choose what the widget shows. Until 1.1.0 Android placed one widget and asked
**"What should the widget show?"**. Each widget keeps its own choice (`WidgetMode` in its Glance
state, key `mode`), so two widgets can show two things. A widget placed before this, or holding an unknown value, shows
the community.

| Mode | Shows | Tap opens |
|---|---|---|
| Community today (`community`) | the snapshot above, unchanged | Community tab → live feed (`/native/widget/open`) |
| My stats (`me`) | this month's solves, level + progress to the next, MSP Rating (500 pieces) + rank | Me tab → own statistics page (`?show=me`) |
| Puzzlers I follow (`following`) | the newest results of the followed puzzlers (small: the newest one; wide: as many rows as fit, up to 5, sharing the height - `FollowingLayout`); the large My stats widget adds 1, from 340 dp tall 2 | Home tab → the catch-up feed on its Following chip (`?show=following` → `/hub?chip=following&tap=<ms>`, since 2026-12-19, until the player picks another chip; before: the chip Home was left on) |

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
total}` (`GetPlayerRatingRanking::allForPlayer()`, null when opted out of rankings or unrated), `stats` (2026-12-15, "My
puzzling" below), `following[]` (≤ 5 from
`GetRecentActivity::ofPlayerFavorites()`: never suspicious, blocked players left out; a private player the viewer may
not see, an imported result, a relay leg and a secret puzzle (`GetSecretPuzzles` - the feed itself hides only a
secret puzzle's picture; Home's feed leaves it out, so does the widget) are **left out**, not masked; a pair/team names only its visible members,
`groupSize` counts all; the feed's LIMIT runs before these filters - and before its own private-player filter - so
15 candidates first and, when fewer than 5 rows are left, one more read of 60). Members-only: the days, months and
streak of `stats`, `null` for everybody else. Hidden-until results are no results yet, so they cannot appear.

**Android**: `WidgetComponent` → `WidgetAuthStore` (app-private SharedPreferences: token, account, last payload;
`WidgetTokenChange` decides keep / refresh / drop). `CommunityWidgetWorker` counts the personal widgets on each run,
fetches `me_v1.json` only while one exists and a token is there (30 min to 6 h by `refreshAfterSeconds`), writes the
payload + "signed in" into every widget's state; `refreshPersonal()` runs at once when a token arrives or goes. A fetch
takes seconds, so its answer is stored - and its 401 forgets - only while its token is still the stored one
(`savePersonalIfToken` / `forgetIfToken`, compare-and-set under one lock with the bridge's `accept`): a late answer for
account A never lands after a switch to B, a 401 on an old token never wipes a fresh one (`WidgetAuthStoreTest`).
The same worker serves "My puzzling" and "Puzzlers I follow" ("My puzzling" → "Android, as built"). Compositions in
`PersonalWidgetContent.kt` (Responsive sizes small 120×120, medium 250×120, large 250×280 and tall
250×340 dp - Glance draws the layout of the largest size that fits, so a layout must fit its size's minimum: the large My
stats = month + level/rating cards + 1 followed result, tall + 2; the community widget treats tall as large).
`FollowingWidget` is `SizeMode.Exact` since 1.3.1: `FollowingLayout` counts the rows that fit the real height (a larger
phone font = fewer rows, never cut ones) and shares the room between them; fewer results than fit stay cards of 64 dp, as
on the iPhone. A community widget still in that mode has extra heights for it (`FOLLOWING_HEIGHTS`). Strings in
the 6 `widget_strings.xml`. JVM tests: `PersonalSnapshotTest`, `WidgetModeTest`, `WidgetTokenChangeTest`,
`WidgetScheduleTest`. Server tests: `NativeWidgetPersonalTest` (incl. a pair with a private member and a team with a
blocked one), canary methods in `BlocklistCanaryTest` / `PrivateProfileCanaryTest` / `TrackerlessTimeCanaryTest` (a
claimed imported result stays out) / `HiddenResultCanaryTest` (a follower's widget, before and after the release),
`NativeContractTest`.

Walked on the emulator (Pixel AVD, debug build with an injected token + payload, 2026-12-12): placement asks the
question, Back cancels the placement (no widget), Done saves the mode; Reconfigure preselects the current mode, Back
keeps it (the question is gone since 1.1.0); My stats small / medium / large (1 followed row) / tall (2) and Puzzlers I follow drawn; a tap on a Puzzlers I
follow widget, app not running, opened `/native/widget/open?show=following` in the Home tab. Not walked: a real token
from a signed-in page (the dev server ran main), the My stats tap into the Me tab and the server's `?show=` redirect on a
device (redirect: `NativeWidgetPersonalTest`), two widgets in different modes at once, a sign-out clearing the widget
(unit-tested: `WidgetTokenChangeTest`), dark mode.

**iOS**: the player's own numbers are a widget of their own, "My puzzling" (next section), and so are the followed
puzzlers' results, "Puzzlers I follow" (1.3.0, "Puzzlers I follow on iOS" below).

### My puzzling on iOS (1.1.0, 2026-12-15)

The numbers, the contract (`stats` in `me_v1.json`) and Jan's decisions are the same on both platforms; this is how the
iPhone does it. Kind `MyPuzzlingWidget` (permanent), `MySpeedPuzzlingWidget/MyPuzzlingWidget.swift`; what both targets
compile is in `ios/Shared/`.

| Size | Member | Everybody else |
|---|---|---|
| small | solved, streak and pieces (without a running streak pieces and time) | solved, pieces, time |
| medium | + time, and a card: the streak over the month's active days or the year's bars | solved, the other period's solved, a card with pieces and time |
| large | + the longest streak, dates / numbers in the calendar / bars, the other period's solved | a card per period: pieces and time; solved, pieces and time of the other one |
| lock screen, circular | the streak, else solved | solved |
| lock screen, rectangular | period, solved, streak (else pieces) | period, solved, pieces |

- **No streak, no lock, no upsell**: what is `null` is simply not drawn. An ended streak is not mentioned either; the large
  widget keeps "Longest: 12 days". Nothing puzzled yet = "A fresh month / Which puzzle comes first?" with the year's numbers;
  only unfinished puzzles (pieces and time, no solve) = the pieces lead instead of "0 solved".
- **One choice**, Edit Widget → Show: This month / This year (`AppIntentConfiguration`, `MyPuzzlingIntent.period`; its raw
  values `month` / `year` are saved in placed widgets - never rename).
- **The token is in a shared Keychain group, not in an App Group.** `$(AppIdentifierPrefix)com.myspeedpuzzling.app.shared`
  in both entitlements files; the code reads the name from Info.plist `MSPKeychainGroup`. An App Group must be registered
  in Apple's developer portal and added to both App IDs; a Keychain group needs only the entitlement, every profile of the
  team already allows `XBVR8YE2W6.*`. The app's **own group stays first** in its list: the first one is where an item saved
  without a group goes, so `InstallationId` stays where it was (checked: an id stored by the build before this one is
  read by this one, same group).
- The item is readable after the first unlock, on this device only, and never logged. **Only the app writes it**
  (`WidgetComponent` → `WidgetAuth.accept`: keep, refresh, other account, signed out - as on Android; the page in front
  reports, not a hidden tab), **the widget only reads it**. Its `UserDefaults` hold the last numbers stamped with the account's
  id - another account's are never drawn - and the hash of a refused token, so a 401 is not asked again.
- **Late answers**: the widget reads the Keychain again after each fetch. If the player signed out or switched meanwhile,
  the answer - or the 401 - of the old token is dropped (`PuzzlingStatsLoader`).
- **Refresh**: at once when a token arrives, changes or goes and when the app goes to the background (a time just saved shows
  on the home screen), else by `refreshAfterSeconds` (15 min to 6 h), 15 minutes after a failure.
- **Days** (`PuzzlingMoment`): the timeline has an entry for now and the next two midnights, so a phone without a connection
  ends a streak and starts a new month by itself. The server's `today` is the anchor, the phone's midnights carry it on. An
  earlier month is shown as a fresh one, never under the new name.
- **Tap**: `com.myspeedpuzzling.app:/widget/stats/{month|year}` → `WidgetLink.statsURL` → `/native/widget/open?show=me&period=…`
  in the Me tab, cold and warm; `…/stats/sign-in` (signed out) only opens the Me tab. Any other name does nothing.
- **Privacy**: every number is `privacySensitive`: where the system hides private content, the calendar shows no days and the
  bars are flat. The gallery's example has made-up numbers.
- A server without `stats`: "Your numbers are on their way".

XCTest: `MyPuzzlingWidgetTests` (token, account switch, late answers, payload, days, links). The two tests with the real
Keychain are skipped in a build without signing (CI). **The first TestFlight build is the real check of the signing**; on
its archive: `codesign -d --entitlements - MySpeedPuzzling.app`, the same for `PlugIns/MySpeedPuzzlingWidget.appex` - both
must list the shared group. The TestFlight job checks exactly that before the upload (`ios/check-keychain-group.sh`).

Walked 2026-12-15 (iPhone 18 Pro simulator, iOS 27.2, Debug build, local server): the token from a really signed-in page;
small, medium and large placed, both lock-screen sizes placed and the rectangular one tapped; light, dark, tinted; month to
year in Edit Widget; member, non-member, sign-out, another account, an answer 25 s late that arrived after the sign-out
(not shown), an error and no answer (numbers stay), a server without `stats`, the server's real `stats`; taps cold and warm,
signed out too. All 6 languages, the smallest sizes, very large numbers and the hidden numbers were checked as drawn views,
not placed. Not walked: a real iPhone, StandBy, VoiceOver read aloud, a real midnight (unit-tested).

### Puzzlers I follow on iOS (1.3.0, 2026-12-19)

The same rows as Android's `FollowingWidget`: `following[]` of `me_v1.json` (≤ 5, newest first; the server already leaves
out private players the viewer may not see, blocks, imported results, relay legs, secret puzzles and hidden results).
Kind `FollowingWidget` (permanent), `MySpeedPuzzlingWidget/FollowingWidget.swift`, gallery name "People you follow" (the
website's words, on Android too, since 1.5.0; "Puzzlers I follow" stays its name in the code and in these notes).

| Size | Shows |
|---|---|
| small | the newest result: its time large, who (flag + names), the puzzle, pieces and when |
| medium | 2 rows: who, puzzle · pieces; the time and when on the right |
| large | 5 rows (all the server sends), sharing the height; they fit the smallest large widget (iPhone SE) |
| lock screen, rectangular | "Following", the newest time + who, the puzzle; a message in up to 3 lines |

- **Names as Android**: "Anna & Ben", a pair or team with members the player may not see "Anna & Ben +2"
  (`FollowedResult.names`). An unfinished result shows "640/1 000", a relax solve no time. **When**: the clock time today,
  else the day ("7. 12."); the timeline has an entry at the next midnight for that.
- **One answer for both personal widgets**: `PuzzlingStatsLoader` (Shared) fetches `me_v1.json` and saves the whole answer
  with its account; this widget reads `following` from it (`FollowingContent.of`). Every rule of My puzzling holds: no
  token = "sign in", a 401 = signed out, another account's rows are never shown, a late answer after a sign-out or a switch
  is dropped, offline = the last rows of the same account. My puzzling and this one are reloaded together (`WidgetKinds.personal`:
  a new token, the app going to the background): while one request with the same token runs in the extension's process,
  the other widget waits for its answer (`PuzzlingStatsRequests`); asked one after the other they ask twice. A finished
  answer is never used again instead of asking - a 60 s window did that at first and kept somebody just unfollowed or
  blocked on the phone for half an hour. A row the widget cannot read is left out, never the whole answer (`Lossy`), so My puzzling's
  numbers never depend on it.
- **States**: signed out ("Open the app and sign in…"), waiting (nothing came yet), nobody followed has a new result
  ("No new results from the puzzlers you follow yet.") - the texts of Android's widget where it has them.
- **Tap**: `com.myspeedpuzzling.app:/widget/following/feed` → `/native/widget/open?show=following` in the Home tab, which
  the server sends to Home's Following chip (`/hub?chip=following&tap=<ms>`, both apps); signed out `…/following/sign-in` → the Me tab. Any other name does nothing (`WidgetLink.following`).
  **Home starts over with it** (`replace_root` for exactly this address, `NativePathConfiguration::FOLLOWING_WIDGET_TAP_PATTERN`,
  both shells): pushed, it was a second Home with a Back button - already before the chip, since the address itself is not
  Home's. A guest (a widget of before the sign-out, Android) gets a guest's Home for the same reason, not the live feed.
- **The tap's chip** (`WidgetTapChip`, both apps, server only): the address a tap opened stays Home's own, and the shells load
  it again on every pull to refresh - with a plain `?chip=following` a player who had then picked All was thrown back to
  Following. So the address says when the tap was (`tap`, ms), saving a chip notes its time in the session, and the later
  one wins: no pick since the tap = Following, else the remembered chip. No load uses anything up (the apps may load the
  page twice). The tap never changes the remembered chip (`last_chip`): Home started anew opens on that one. A `?chip=`
  without `tap` (the site's links) works as before. `NativeWidgetPersonalTest::testTheChipPickedAfterAWidgetTapWinsOnRefresh`.
- **Look**: the brand ground of the other widgets, white cards per row, the time in the coral → indigo gradient on the small
  one; `widgetAccentable` + the desaturated logo on a tinted home screen; names and puzzles are `privacySensitive`.
- XCTest: `FollowingWidgetTests` (rows as the server sends them, an odd row, no rows, offline, another account, 401, two
  widgets asking at the same time, a load right after another, the server's time offset, a server without `stats`, the tap).

Walked 2026-12-19 (iPhone 18 Pro simulator, iOS 27.2, Debug build, a local server with this change, dev accounts signed in
with the e-mailed code in the app): small, medium, large and the lock screen with real rows, following nobody (home-screen
sizes) and signed out; light, dark and tinted; signing in as somebody else swapped the rows. The tap with Home on All, from a
pushed page, from the Community tab, with the app closed and from the lock screen: each time Home on Following, no Back.
iPhone SE (iOS 26.1): the gallery's large one holds five rows. Android (emulator, an older debug app with the server's path
configuration, the widget's intent sent by adb): warm, from a pushed page, from another tab and cold - the same, Back leaves
the app. Both phones, for "The tap's chip": tap with Home already open → Following, pull to refresh → Following, All, pull to
refresh → All, tap again (Home on All) → Following. Not walked: a real phone, iOS 17 (no runtime here; the server's "+00:00" is covered by a unit test on iOS 27.2), the
waiting text, and the lock screen's German and Japanese texts (measured: three lines on the narrowest iPhone). The text
sizes are fixed as in the other widgets, so a larger Dynamic Type does not change them.

## Quick-add widget (both apps, 2026-12-15)

A tester (MSP #654, F312): "I would like if the widget had a version for shortcutting to adding new puzzles as opposed
to different views of stats". A second, separate widget next to "Community today": small, one tap to **Add time**, and
when there is room **Stopwatch** and **Scan** as well. It is not a fourth `WidgetMode` of the stats widget on purpose:
that one is 2×2 at least, and the point is a widget that takes little room.

**No network, no sign-in, no state.** Every tap is the app's own quick action (the icon's long press,
[links-and-quick-actions.md](links-and-quick-actions.md)): the shell opens `/native/shortcut/{add,stopwatch,scan}`
(`NativeShortcutController`) in the tab the path configuration names - signed out, the Add tab's sign-in gate, exactly
as from the quick action. The widget only names one of three actions; neither shell opens a URL from it.

| | Shows | Tap |
|---|---|---|
| Android 1×1 | the Add time disc over "Add time" (on a very small grid the disc alone) | Add time |
| Android 2×1 | disc and "Add time" side by side | Add time |
| Android 3×1 and wider (≥ 200 dp) | three tiles: Add time · Stopwatch · Scan (low cells: the three discs, named for TalkBack) | each tile its own |
| iOS small | the Add time disc top left, the logo mark top right, "Add time" bottom left | the whole widget (`widgetURL`) |
| iOS medium | a quiet "Quick add" header and three cards: Add time · Stopwatch · Scan | each card its own `Link` |
| iOS lock screen (circular) | a plus and "Add" | Add time (`widgetURL`) |

From 1.6.0 the button says "Add a solve", as on the website (cs "Přidat složení", de "Ergebnis eintragen", es "Añadir resolución", fr "Ajouter
une résolution", ja "記録を追加"); in 1.5.0 "Add a time". Where that is too long the verb stands alone: the iPhone's medium cards
(`quickadd.add_card`) in de, es and fr, Android (`shortcut_add_short`) in cs, de, es and fr. VoiceOver reads the full name on the cards. On Android a widget of one action
says the verb alone (`quick_add_widget_add_alone`) under letters above 115 % where the full name has no room, TalkBack still the full name;
the picker's picture shrinks its text instead ("Add a solve" stood there as "Add a").

**Look**: the community widget's ground (the Prism pastel gradient of the app icon in light mode, deep navy in dark mode)
and its logo mark; Add time is a filled coral → indigo disc with a white plus, Stopwatch and Scan a soft coral disc with a
coral icon (the quick actions' symbols: `plus`, `stopwatch`, `barcode.viewfinder` on iOS, the shortcut icons on
Android). The tiles / cards are white with the soft card shadow in light mode (a navy layer under the tile on Android - a
widget cannot draw an elevation) and a light veil on navy at night. Words: Android reuses the quick actions' short labels
(`res/values*/shortcuts.xml`) and adds only the widget's name and picker description (`quick_add_widget_*` in the 6
`widget_strings.xml`); iOS keeps its own `quickadd.*` keys in the widget's 6 `Localizable.strings` (the same words as the
app's quick action titles in `InfoPlist.strings`, an extension cannot read the app's).

Platform choices:
- **iOS** (HIG, Widgets): a small widget is a single tap target, so it uses `widgetURL` and looks like a Shortcuts tile
  (symbol top left, name bottom left); `Link` only from medium up, where WidgetKit allows several targets; the lock-screen
  accessory is monochrome on `AccessoryWidgetBackground` with `widgetAccentable()` on the symbol, also for the tinted /
  accented home screen. One timeline entry, `.never` - nothing ever changes.
- **Android** (Material 3, app widgets): 1×1 by default and freely resizable; the layout follows the real cell size
  (`SizeMode.Exact`, `QuickAddLayout.of(width, height)`), so a row of the home screen gets all three actions. A widget
  picker preview of its own (`android:previewLayout`, Android 12+: the 1×1 look in RemoteViews; Android 9-11 show the
  logo mark) and a description. No configuration step: nothing to choose. A label that would not fit gets smaller, never
  an ellipsis (`QuickAddLayout.labelSize`, the phone's font size counted; "ストップウォッチ" in a 4×1 row) - one size
  for all three tiles; when even 10 sp would cut one, the row shows the three discs (named for TalkBack).

**Android** (`widget/QuickAddWidget.kt`, `QuickAddWidgetReceiver.kt`, `res/xml/quick_add_widget_info.xml`,
`res/layout/quick_add_widget_preview.xml`, drawables `widget_quick_*`, `widget_ic_add`): a `GlanceAppWidget` of its own
with its own receiver; no worker, no Glance state (`CommunityWidgetWorker` never asks for its ids).
A tap = `QuickAddActions.intent()`: the explicit `MainActivity` intent with `AppShortcuts.ACTION` + `EXTRA_NAME` that
`AppShortcuts.publish` gives the launcher, so `MainActivity.openIncoming` → `IncomingLinks.shortcutUrl` (whitelist)
routes it unchanged, cold (`onCreate`) and warm (`onNewIntent`). Glance gives each tap its own `glance-action:` data, so
the three tiles stay three different pending intents. JVM test: `QuickAddWidgetTest` (the three names are app quick
actions, Add time first, the layout per size, the label size).

**iOS** (`MySpeedPuzzlingWidget/QuickAddWidget.swift`, kind `QuickAddWidget` - permanent, placed widgets are found by
it): a second widget in the bundle (`MySpeedPuzzlingWidgets`), `StaticConfiguration`, families `systemSmall`,
`systemMedium`, `accessoryCircular`. A tap opens `com.myspeedpuzzling.app:/widget/shortcut/<name>`;
`WidgetLink.shortcutURL(for:baseURL:)` accepts exactly that shape (the scheme, no host, three path parts) with a name in
`WidgetLink.shortcuts` (add, stopwatch, scan) and builds the page through `IncomingLinks.shortcutURL` - the quick
actions' own whitelist - then `openIncoming`, like `windowScene(_:performActionFor:)`. Both existing call sites cover it:
`scene(_:willConnectTo:)` (cold start, `connectionOptions.urlContexts`) and `scene(_:openURLContexts:)` (warm). XCTest:
`LinksAndSignInTests.testTheQuickAddWidgetOpensOnlyItsThreeQuickActions` (the three names; search, an unknown name,
extra parts, the `://` host form, another scheme and an https link refused; the community widget's tab link unchanged).

Rollout: a new binary on both platforms (1.1.0); the server needs nothing new - `/native/shortcut/*` is live since 1.0.

Walked 2026-12-15 against a local server, signed out:
- **Android** (Pixel AVD, API 36, debug build): placed from the picker (its preview and description shown), 1×1, 2×1 and
  4×1, light and dark, the 4×1 row also in Japanese and Spanish. Taps: 1×1 Add time from a cold start → the Add tab's
  sign-in gate; the row's Stopwatch, Scan and Add time with the app running → `/native/shortcut/stopwatch`, `…/scan`,
  `…/add` each in the Add tab.
- **iOS** (iPhone 18 Pro simulator, iOS 27.2, Debug build): small and medium placed from the widget gallery, light and
  dark. Taps: small from a cold start → "Add your puzzle times"; medium Stopwatch → "Time your puzzles", Scan → "Scan
  your puzzle boxes", Add time → the Add time gate, with the app running.
- iOS lock screen: the circular "Add" placed from the lock screen's gallery (Customize); not tapped from there.
- Android 3×1 in English (three labelled tiles) and Japanese (no room for "ストップウォッチ" even at 10 sp: the row
  falls back to the three discs instead of an ellipsis - `QuickAddLayout.labelFits`).
- Not walked: a tap on the lock-screen widget, the tinted / accented home screen (only the discs' fill is
  `widgetAccentable`, the symbol keeps its own style), StandBy, a signed-in tap (the pages behind are the quick actions'), Android
  9-11 (no previewLayout: the logo mark in the picker), a launcher with very small cells (the disc-only and the three
  discs layouts are unit-tested sizes only), a real phone.

## My puzzling: the personal statistics widget (both apps, 1.1.0)

The player's running **month or year** (chosen per widget, "This month" / "This year", changeable later): puzzles
solved, pieces, time - and for members their streak and active days / months. The size decides how much is shown.
Jan's decisions (2026-12-15): the **streak is for members only** (a free trial counts); everybody else sees solved,
pieces and time with no streak, no lock and no upsell on the widget; one option (month / year); Android's picker lists
the widgets one by one (Quick add, My puzzling, Puzzlers I follow, Community).

### The contract: `stats` in `GET /native/widget/me_v1.json`

```json
"stats": {
  "today": "2026-12-15",
  "month": {"key": "2026-12", "solved": 14, "pieces": 7500, "seconds": 61234, "activeDays": [1, 2, 5]},
  "year": {"key": "2026", "solved": 188, "pieces": 94000, "seconds": 812345, "perMonth": [12, 9, 20, 11, 15, 18, 14, 16, 22, 19, 18, 14]},
  "streak": {"current": 5, "longest": 12, "lastDay": "2026-12-14"}
}
```

Added to version 1 like any field (only ever additions); an app reads a payload without it (an old cached one) as "not
here yet". Built by `NativeWidgetStats`, no counting rule of its own:

- **`today`**: the player's own day (`player.timezone`, UTC while unknown); `month.key` and `year.key` are the month and
  year of that day. A widget names the period from `key`, never from the phone's clock: a payload from last month is
  last month's.
- **`solved`, `pieces`, `seconds`** = the tiles of the player's own Statistics page for the period, scope All
  (`PlayerStatisticsReportBuilder::totalsWithin()`: the year is loaded once, the month counted inside it): solo + pair +
  team, never suspicious; an unfinished result gives its pieces placed and time, no solve; a result known only to its
  month or year counts on its first day without its time, one without a date nowhere; a hidden-until result is no result
  yet.
- **`month.activeDays`** (day numbers, ascending) = the activity calendar's days, the same rule (solo + pair + team, day
  precision only, an unfinished solve is an active day). **`year.perMonth`** (12 numbers, January first; months to come
  are 0) = the Statistics page's activity chart; a result known only to its year is in no month, so they may add up to
  less than `year.solved`. Both `null` for a player without a membership (or trial), as behind the lock on the site.
- **`streak`**: the running streak over **all** active days - not cut at the start of the month as the calendar's is.
  `current` > 0 when the last active day is today or yesterday (not solved yet today = still running), `longest` = the
  longest ever, `lastDay` = the last active day (`null` without any). `null` for a player without a membership and for one who hid
  their streak (`streak_opted_out`, [opt-out.md](../opt-out.md)); a member who hid it keeps `activeDays` and `perMonth`.
  **A phone that was offline over midnight ends the streak itself**: no streak once `lastDay` is before yesterday.
- A result's day is stored as entered, never converted, and the form offers UTC's day: west of Greenwich tonight's result
  may be on "tomorrow", so `lastDay` may be one day after `today` (the streak runs). Far east of it a morning's result is
  on yesterday - the streak runs on, but a second one in the evening is the first on today. Known, not worth a rule.

Cost per fetch: the year's solo and group rows (two statements), for a member one more for all active days (3 ms warm
for 666 days on a production-sized copy).

### The tap

`/native/widget/open?show=me&period=month` or `…&period=year`, in the Me tab, the same on both platforms: one redirect to
the player's Statistics page in that period (`?year=&month=` / `?year=`, "now" in the player's time zone; for the hours
in which the player is already in a month UTC has not reached, the page opens the one that is ending). `period` is read only with
`show=me`; anything else or none = the page without a period, as "My stats" opens it. The widget never sends a URL.

### Android, as built

`StatsWidget` + `StatsWidgetReceiver` (`res/xml/stats_widget_info.xml`), the shared worker, token and store of the
personal widget above; the widget draws what is stored and never fetches.

**The picker** lists four widgets: Quick add, My puzzling, Puzzlers I follow (`FollowingWidget`,
`FollowingWidgetReceiver`), Community today. Only My puzzling asks something. `CommunityWidgetReceiver` keeps its class
name and lost `android:configure`: a widget placed before 1.1.0 keeps its `WidgetMode` and shows what it showed (My stats
and Puzzlers I follow too), it just cannot be switched to another mode - the new widget is placed instead. **Never rename
a receiver class**: a launcher finds placed widgets by it. Glance keys a widget's id by the `GlanceAppWidget` class name,
so the release build keeps those names (`proguard-rules.pro`).

**The choice**: `StatsWidgetConfigActivity`, "This month" / "This year", when placed (Back = not placed) and from the
widget's pencil on Android 12+ (Back = keeps its period). Android 9-11 have no Reconfigure: remove it and place it again.

| Size (the widget's real dp, `StatsLayout`) | Shows |
|---|---|
| one row, 2×1 to 4×1 (under 110 dp high) | the period, solved, the streak in the corner; from 250 dp wide pieces and time too |
| 2×2 | the period, solved, a card with the streak and the longest one (without a membership: pieces and time) |
| 2×3, 2×4 | the same, the pieces and time under it, the calendar or bars once there is the height (without a membership three cards) |
| 4×2 | solved + streak line, a card with pieces and time, members: a strip of the month's days or the year's bars |
| 4×3, 4×4 | the same with the whole calendar (weeks from the phone's first day) or labelled bars, the streak line; without a membership larger cards |

- **No membership** = `activeDays` / `perMonth` / `streak` are `null`: nothing of them is drawn, no lock, no word about it.
- **An ended streak is never mentioned**: between two streaks the card shows the longest one ("🏅 Longest: 12 days").
- **Nothing in the period**: "A fresh month. Which puzzle goes first?". Signed out: the sign-in line of the other widgets.
- **Text**: every number is measured and gets smaller until it fits its room, never an ellipsis (Glance has no auto-size;
  `StatsTextSize`). The phone's large font enlarges up to 1.15×, then the widget's height is the limit - walked at 200 %.
- **Calendar and bars are bitmaps** (`StatsActivityImage`: two alpha masks tinted with the day / night colours, so dark
  mode needs no new drawing); TalkBack reads the widget as one sentence with all its numbers.
- **Midnight** (`WidgetMidnightWorker`): early in the phone's new day the widget is drawn again without a network, so a
  streak ends and "today" moves. Asked for at 00:01, but Android decides when: it collects such jobs (on the idle emulator it had
  not run 17 minutes later; run by hand it ended the streak and asked for the next night). No exact alarm on purpose:
  that needs a permission, and nobody looks at midnight. Scheduled only while a My puzzling widget is placed.
- `CommunityWidgetWorker` fetches the community snapshot only while a community-mode widget is placed, `me_v1.json` only
  while a personal one is, at once when the stored payload has no `stats` yet; the last widget removed ends the work.

Walked on the emulator 2026-12-15 (API 36, debug build, a mock of the two JSON endpoints, an injected token): the picker
with its previews; every size above (2×1 and 2×3 only as a month), as a member, without a membership, with the streak hidden,
nothing solved, an ended streak, very large numbers, signed out, a 401, an answer without `stats`; light and dark; English,
Czech, French, Japanese, German at 200 % font; Reconfigure, Back, a cancelled placement; the taps (My puzzling and the old
modes also with the app not running); the upgrade from the build before with a widget in each old mode; all widgets removed
= no work of ours left. Not walked: a real phone, a token from a real page, other launchers and
grids, Android 9-11, the release build.

Tests: `StatsViewTest` (JVM: payload, streak over midnight, layouts, calendar, text size, the tap), `WidgetModeTest`.

### Tests of the server

`NativeWidgetPersonalTest` (the numbers against the page's report with every kind of result, the streak across a
month border, a gap, opted out, an ended membership, a trial, nothing solved, the zone around midnight, the tap),
`ActivityCalendarStreakCalculatorTest`, `HiddenResultCanaryTest` (the owner's own widget), `NativeContractTest`.

## Lines in shared files (merged with #521, #522, #525, #526 on 2026-12-02)

The branch was rebased onto main after the push, native-chrome, links and free-trial PRs. Later merges must keep these:

- `config/packages/security.php`: `/native/widget/community_v1\\.json$` at the start of the `stateless` firewall's
  alternation, plus its comment. If it is lost, signed-in visitors get a session cookie on the shared answer, and
  `NativeWidgetCommunityTest::testEverybodyGetsTheSameSnapshot` fails. `/native/widget/open` stays on the main
  firewall: it needs the player's language.
- `ios/project.yml`: the app target's dependency `- target: MySpeedPuzzlingWidget` and the `MySpeedPuzzlingWidget`
  target after `MySpeedPuzzlingTests`. The app target keeps `CODE_SIGN_ENTITLEMENTS` and `MSP_APS_ENVIRONMENT`
  (Debug/Release); the widget has its own (the shared Keychain group) and both targets compile `Shared`.
- `ios/MySpeedPuzzling/SceneController.swift`: `WidgetLink.open(connectionOptions.urlContexts, …)` at the end of
  `willConnectTo`, and `scene(_:openURLContexts:)` calling `WidgetLink.open(URLContexts, …)`.
- `android/.../MainActivity.kt`: `openWidget(intent)` next to `openPush` / `openIncoming` in `onCreate` and in
  `onNewIntent` (after `if (nativeSignIn.handleCallbackIntent(intent)) return`), and the `openWidget` function.
- `android/.../AndroidManifest.xml`: the `CommunityWidgetReceiver` receiver (after the push service's meta-data).
- `android/build.gradle.kts` + `app/build.gradle.kts`: the Compose plugin, `buildFeatures.compose`, the Glance and
  WorkManager dependencies, and the `kotlin-stdlib-common` exclusion.
- `tests/Controller/Native/NativeContractTest.php`: `testTheWidgetEndpointsStillAnswer`.
- My puzzling (2026-12-15): `StatsWidgetReceiver`, `FollowingWidgetReceiver`, `StatsWidgetConfigActivity` in the
  manifest; `takePeriod` in `MainActivity.openWidget`.
- Quick-add widget (2026-12-15): the `QuickAddWidgetReceiver` receiver after the community one in the manifest;
  `QuickAddWidget()` in `MySpeedPuzzlingWidgets`; the `shortcut` branch of `WidgetLink.open` before the tab branch.

## Not in 1.0

- A personal variant: Android "Personal widget", iOS "My puzzling on iOS" (1.1.0), both above.
- Lock-screen accessories were built (iOS rectangular + inline) but checked only in the build. They were not placed on
  a simulator lock screen.
