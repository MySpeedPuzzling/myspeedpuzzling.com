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
