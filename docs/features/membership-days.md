# Membership days

`membership` keeps only a membership's current dates (`ends_at`, `billing_period_ends_at`, `granted_until`, the
trial's start and end). A renewal or a new grant overwrites them, so nobody could say afterwards who was a member
during a past period - and the leaderboards' seasons (and any perk earned "as a member during …") need exactly that.

## What is stored

`membership_day`: one row per player per **UTC day** on which they were a member at some moment, written the day after
by the daily cron `myspeedpuzzling:record-membership-days` (`RecordMembershipDays` → `RecordMembershipDaysHandler`).

| Column | Meaning |
|---|---|
| `player_id`, `day` | unique together; deleting the player deletes their rows |
| `paid` | a subscription ran (Stripe or an app store: `COALESCE(ends_at, billing_period_ends_at)` reached into the day) |
| `trial` | the free trial ran (`trial_started_at` … `trial_ends_at` overlaps the day) |
| `granted` | `granted_until` beyond the trial reached into the day (gift voucher, referral reward, admin grant) |
| `billed_by` | who billed a paid day: `stripe`, `app_store`, `google_play` (2026-12-13); null = not paid, a store's test purchase (sandbox), or an older day |
| `recorded_at` | when the row was written |

Raw facts only, never a decision like "counts for the season": those rules are not settled (Leaderboards redesign,
2026-12-10 - "When is a rank yours?") and features may read the same days differently (e.g. trial days not counting).

## Why yesterday only

The handler reads today's `membership` columns. They only move an end forward or end a membership, so for yesterday
they still tell whether it reached into the day. For older days they may not: a subscription that lapsed and was
renewed has forgotten the gap. `--day=Y-m-d` exists for a missed run (a day or two back is fine); there is no backfill
of the time before the table existed.

A run is idempotent: players already recorded for the day are skipped.

## Operations

- Cron on lily (`apps/myspeedpuzzling/cron.d`): daily at 02:20 Europe/Prague - after midnight UTC all year (01:20 UTC in winter, 00:20 in summer).
- Rows are never pruned - about 1,500 a day.
