# Activity Analytics

Status: **implemented** (2026-07-31). Daily player-presence tracking for internal analytics and marketing decisions (DAU/WAU/MAU, retention, growth by locale). Deliberately coarse: presence per UTC day, no IP, no user agent, no page paths — the detail level was a conscious privacy decision, not a starting point. Since 2026-12 each day also records **on which platform** the player was seen (web, iOS app, Android app — see "Platform split" below): three flags derived from the user agent; the user agent itself is still never stored.

Storage decision (Jan, 2026-07-31): **plain Postgres, same DB** — no time-series store. At ~10k users the specialized part is the schema shape (daily-grain facts + immortal aggregates), not the engine; a separate store would cost ops burden and lose joinability against `player`/`membership`/referral data, which is where the marketing questions actually live.

## Tables

| Table | Grain | Retention | Purpose |
|---|---|---|---|
| `player_activity_day` | one row per player per UTC day | 24 months (prune cron) | raw presence fact; everything derives from it |
| `activity_daily_summary` | one row per day × locale | forever | aggregates charts/decisions read; no personal data, survives GDPR deletions and pruning |

`player_activity_day`: `player_id` FK `ON DELETE CASCADE` (GDPR — deleting a player takes their trail), `day` date, `first_seen_at`, `seen_web` / `seen_ios` / `seen_android` booleans, unique `(player_id, day)`, index on `(day)`.

`activity_daily_summary`: `day`, `locale` (`'unknown'` when the player has none — never NULL so the unique `(day, locale)` constraint bites), `active_players`, `active_members`, `active_trials`, `active_web`, `active_ios`, `active_android`, `new_registrations`, `computed_at`. Totals = SUM over locales. New segment dimensions can be added later and backfilled from the raw table while it still holds the window.

## Write path

`PlayerActivitySubscriber` on **`kernel.terminate`** — response already flushed, so zero request latency and no interaction with response cache headers (PR #164 machinery). Only authenticated requests on the **`main` firewall** count (API PAT/OAuth2 traffic is a different population and already tracks `last_used_at`). Legacy Auth0 sessions counted too until Auth0 was removed (2026-09-18) — the handler resolves the player by `userId`, which works for both identity types.

Cost per request is one cache read: a marker in the `player_activity_cache` Redis pool (`sha1(userId)-Ymd-<platform>`, TTL 26 h) short-circuits everything after the first request of the day **from that platform**. Underneath, `RecordPlayerActivity(userId, platform)` (sync, unrouted message) → handler → `INSERT … ON CONFLICT (player_id, day) DO UPDATE SET seen_<platform> = true WHERE seen_<platform> = false` — one row per player and day, a later platform only turns its flag on, an already-set flag writes nothing; correct even when Redis lost the marker. The whole subscriber body is try/caught: activity tracking must never break or slow a request.

Day boundaries are **UTC** (deterministic; chart tooling can shift display timezone if ever needed).

## Platform split (2026-12, mobile apps)

The apps (`docs/features/mobile-apps/`) are Hotwire Native shells and run no Google Analytics, so this table is how we know how many players use them. `PlayerActivitySubscriber` takes the platform from the terminating request's user agent (`PlatformDetector::fromRequest()` — the same markers the templates use: `MySpeedPuzzling iOS/<version>;` / `Hotwire Native iOS` and the Android equivalents; anything else is web). The request is passed explicitly because the request stack may already be empty at `kernel.terminate`.

- A player may use several platforms in one day: the Redis marker is per platform, so the first app visit after a web visit still reaches the upsert and sets its flag.
- **Requests an app makes beside its web view are no web visit** (2026-12-13): the shells' own HTTP client fetches the path configuration at every launch, on Android with the web view's session cookie but without our user agent, so `seen_web` was set for nearly every Android app player (12 Dec: 32 of 33). The subscriber now skips `/native/*` and `okhttp` / `CFNetwork` / `Dalvik` requests that carry no app marker. **App-only days between 2026-12-02 and the fix cannot be told apart** (a flag is only ever turned on): count "app only" and "switched from web" from the day after the fix.
- The snapshot counts `active_web` / `active_ios` / `active_android` per locale (`COUNT(*) FILTER (WHERE seen_…)`). **They overlap**: a player seen on web and in the app counts in both, so their sum can exceed `active_players`, which stays the distinct total. Members/trials are not split by platform.
- **History**: raw rows written before the split got the column defaults `seen_web = true`, `seen_ios = seen_android = false` — correct, the apps had not shipped. Summary rows snapshotted before the split hold `0` in all three platform columns: read them as "not split, all web" (`active_web = active_players`). Do not re-snapshot old days to fill them in — the snapshot evaluates memberships at "now" and would rewrite the historic `active_members`.

Daily app users, straight from the raw table (24-month window):

```sql
SELECT day,
       COUNT(*)                                    AS active_players,
       COUNT(*) FILTER (WHERE seen_web)            AS web,
       COUNT(*) FILTER (WHERE seen_ios)            AS ios,
       COUNT(*) FILTER (WHERE seen_android)        AS android,
       COUNT(*) FILTER (WHERE seen_ios OR seen_android) AS any_app
FROM player_activity_day
WHERE day >= CURRENT_DATE - 30
GROUP BY day ORDER BY day;
```

Or from the immortal aggregates: `SELECT day, SUM(active_players), SUM(active_web), SUM(active_ios), SUM(active_android) FROM activity_daily_summary GROUP BY day ORDER BY day`.

## Apps and web devices (2026-12-13)

What the platform split alone could not answer: who moves from the web to an app, who signs up where, whether the apps add results or only move them, and who pays through a store. `ClientDevice` (`ios_app`, `android_app`, `web_ios`, `web_android`, `web_computer`) is read from the user agent, which is never stored with it; most iPads on the web say they are a Mac and count as computers.

| Where | What | Kept |
|---|---|---|
| `player_activity_day.seen_web_ios` / `_android` / `_computer` | what the website was open on that day (with `seen_web`; all three false on a web day before 2026-12-13 = not known) | 24 months |
| `player_app` (`PlayerApp`) | one row per player and app: first and last day, first and last version, `started_as` = who they were on the first day (`new` = account under 24 hours old, else `free` / `trial` / `paid` / `granted`) | with the account |
| `player.registered_from` | device of the sign-up; older accounts filled from the sign-in log by the one-off `myspeedpuzzling:backfill-registration-devices`. Empty = signed up on the web before the apps were public (Jan 2026-12-14), only the device is not known | with the account |
| `result_entry` (`ResultEntry`) | one row per result saved through the add form (hidden ones too, under the id they will have) and its device; nothing for the API and imports | with the account |
| `membership_day.billed_by` | who billed a paid day: `stripe` / `app_store` / `google_play`; null = not paid, a store's test purchase, or a day before 2026-12-13 | with the account |

- **The stores never say who installed the app.** "App users per type" is the first day a player is seen signed in there (`player_app`), not a download.
- `player_app` is written by `RecordPlayerActivityHandler`, once per player, app and day. Players already in an app before the table existed (the testers) keep their true first day from `player_activity_day`, with `started_as` null.
- **The add form knows nothing of `result_entry`**: `PuzzleAddController` leaves a note on the request (`ResultEntrySubscriber::noteSavedResult()`), the row is written at `kernel.terminate`, a failure is logged and the result is untouched.
- Testers, review accounts and store robots: everything before launch day is a test period - count adopters from the launch on.

## Daily counts (`app_metric_day`)

Plain numbers a day for what no other table holds (`AppMetric`), no person in them, kept for good:

| Metric | Split by | Counted |
|---|---|---|
| `guest_open` | app | the guest Home (`native_welcome`) opened in an app; opens, not people - no device id on purpose |
| `membership_page` | device, `member` (a free trial too) / `not_member` | players on the membership page, each once a day per device (Redis marker); in the apps it is the paywall or the status page |
| `get_app_click` | device, where the link stands | `/get-app` followed, see below |
| `store_*` | app | the stores' own numbers, see "Store numbers" |

A controller calls `AppMetricSubscriber::note($request, …)`, the subscriber counts at `kernel.terminate` (`CountAppMetric`, an atomic upsert): a page never waits for it nor fails because of it. Robots and prefetches are left out where they say so. Something that can be computed from existing rows gets a query, not a metric here.

## Links to the apps (`/get-app`)

One address for "the app" everywhere outside the stores: an iPhone goes to the App Store, an Android phone to Google Play, a computer to the Puzzle Tracker App page. `?from=` says where the link stands - a case of `AppLinkSource` (`menu` = More in the computer's top bar), never free text - and reaches the store as the campaign (Apple `pt` + `ct`, Google `referrer` with `utm_campaign`), so the stores report **installs** per place. Our own clicks include unmarked robots: trust the stores' numbers. `?store=ios|android` names the store.

**Official store badges** (`_store_badges.html.twig`, 2026-12-18): Apple's and Google's unmodified badge artwork per locale in `public/img/store-badges/`, web only, each badge only while its app is public. The footer links them straight to the store pages without a campaign (`StoreLinks::appStorePage()` / `googlePlayPage()`, Twig `app_store_page()` / `google_play_page()`) - followed links, so Google ties the listings to the site; the same two addresses are in the Organization JSON-LD `sameAs` and in the Puzzle Tracker App page's `MobileApplication` entries. The app page's badges go through `/get-app?from=app_page&store=` and keep the campaign. Footer clicks are therefore not counted per campaign. Safari on iPhone and iPad also gets Apple's Smart App Banner (`<meta name="apple-itunes-app">` in `base.html.twig`, Twig `app_store_app_id()`), web only, while the iPhone app is public. The web manifest (`public/site.webmanifest`) names both store apps in `related_applications` with `prefer_related_applications: true` (2026-12-19): Chrome on Android then offers the Google Play app instead of installing the website as a second app (a player had both icons). Websites installed earlier stay installed.

- Newsletter: `https://myspeedpuzzling.com/get-app?from=newsletter`; Instagram, Facebook, Discord, `event`, `qr`, `email` likewise.
- **Off until the app is public, each store on its own**: `APP_PUBLIC_SINCE_IOS`, `APP_PUBLIC_SINCE_ANDROID` (`docs/features/feature_flags.md`). An app that is not out yet leads to the page (once the other one is out the click counts: who waits for it); before both, it leads everybody there uncounted, and the footer link and the two buttons on the Puzzle Tracker App page (web only) are hidden.
- Apple ignores `ct` without the provider token: App Store Connect → App Analytics → Campaigns, once the app has data → `APP_STORE_PROVIDER_TOKEN`.

## Store numbers (`ImportStoreStatistics`)

What only the stores know - who downloaded the app without signing in - read daily into `app_metric_day` by `myspeedpuzzling:import-store-statistics` (`--days=10`). Aggregates, no person. Each store is read once its credentials are set; without them the command says `not configured` and asks nobody.

| Metric | App Store (Analytics Reports API) | Google Play (CSV files in the reports bucket) |
|---|---|---|
| `store_installs` | Downloads Standard, First-time download | installs, Daily User Installs |
| `store_redownloads` | Downloads Standard, Redownload | - |
| `store_uninstalls` | Installation and Deletion Standard, Delete (only people who share analytics) | installs, Daily User Uninstalls |
| `store_page_views` | Discovery and Engagement Standard, Page view | store performance, Store listing visitors |
| `store_campaign_installs` (segment = `AppLinkSource`) | Downloads Detailed, Campaign (small numbers withheld) | store performance, UTM campaign |
| `store_rating` (x 100) | - | ratings, Total Average Rating |

- The stores finish a day 2-7 days later and correct it: each run **replaces** the days it read (`AppMetricDayRepository::replace()`), never adds. Of two Apple reports about a day the one processed later is right.
- Columns are found by name, never by position. A missing Google file (404) is a young month; a missing Apple downloads report is a warning, not zero.
- One store's trouble is logged as a warning and never costs the other's numbers; the next run reads the missed days again. Apple keeps reports 35 days: after a longer outage `--days=35`.

**Setting it up (once; done 2026-12-14 except the comparison in step 4):**

1. **Apple, order the reports** (Apple writes none before): workflow *store listings*, `store` app-store, `apple_scope` analytics-reports, `mode` upload. It uses the Admin key the workflow already has; dry-run only says whether they are ordered. The first reports come after 1-2 days.
2. **Apple, a key for the server:** App Store Connect → Users and Access → Integrations → App Store Connect API → new team key with the role **Sales and Reports** (never the Admin key). On lily `APP_STORE_CONNECT_KEY_ID`, `APP_STORE_CONNECT_ISSUER_ID` and, from Infisical, `APP_STORE_CONNECT_PRIVATE_KEY`.
3. **Google:** Play Console → Users and permissions → the `play-api` service account → account permission "View app information and download bulk reports (read-only)". The bucket: Download reports → Statistics → Copy Cloud Storage URI, the part `pubsite_prod_…` (older accounts: `pubsite_prod_rev_…`) → `GOOGLE_PLAY_REPORTS_BUCKET` on lily. Access may take a day to work.
4. Run the command once by hand and compare one day with the consoles: the parsers were written from the stores' documentation, not from a real file.

## The page (`/admin/apps`)

Admins only, aggregates only (`GetAppStatistics`), English only, 30 / 90 / 365 UTC days. Every card carries its source: **Our logs** (what the site records when a signed-in player opens a page) or **Store** (App Store Connect / Google Play reports, 2 to 7 days late).

- **On top, one line per app** (`AppPlatformSummary`): app users (distinct players signed in to the app in the period), active on the last whole day, new in the apps (first signed-in day in any app, with the new accounts among them) and store installs with the last day the store has reported. **Each app counts from its own launch day** (`AppLaunch::publicSince()`), so Android's testers of the days between the two launches stay out of the tiles and of "Who the new app players were".
- Below: signed-in players per day (chart: web / iOS app / Android app) with web only / both / app only and how many paid, who the new app players were, store reports, clicks on `/get-app?from=` links (one row per source, a column per device), sign-ups by device, paid memberships + membership page opens, retention + before/after, results by device, notifications and guest opens.
- Never from before the first app's launch day once it has come: the testers are no app users. In the daily chart, "Used in the period", retention and memberships the Android testers of the days before Android's own launch still count. The stores' review accounts (`app-review%@myspeedpuzzling.com`, `play-review@`) never count.
- **Retention** = of the players whose first app day is at least N days ago, those seen in that app N or more days after it.
- **Before and after the app** compares the same players (28 days each way). App players against web players would only show that keen players take the app.
- Membership starts and ends are runs of paid `membership_day` rows; a gap up to 7 days is one run, so an end shows up a week later. The table begins on 2026-12-11.
- `activity_daily_summary` keeps the active players per web device (`active_web_ios` / `_android` / `_computer`) beyond the 24 months of the raw rows.

## Cron (on the box, daily)

```
# shortly after UTC midnight — roll yesterday into the summary
30 0 * * * docker compose exec web php bin/console myspeedpuzzling:snapshot-activity-summary
# raw-row retention (24 months)
45 0 * * * docker compose exec web php bin/console myspeedpuzzling:prune-player-activity
```

The snapshot is idempotent (replaces the day's rows wholesale) and takes an optional `Y-m-d` argument for backfills/re-runs. The "active membership" condition mirrors `GetPlayerProfile`.

## Consciously out of scope

- **Event-level product analytics** (funnels, page flows, campaign attribution per click) — that is a consent-and-scope question, not a storage question; self-hosting e.g. PostHog means running ClickHouse. Revisit only if questions genuinely outgrow SQL.
- **Charts/dashboard UI** — the tables are the deliverable; a small admin Chart.js page or Metabase-over-Postgres can be added when wanted.
- Complementary signals already owned: registrations (`player.registered_at`), solving times (`tracked_at`), memberships, referrals, newsletter — join, don't duplicate.
