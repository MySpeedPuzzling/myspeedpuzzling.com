# Puzzle Insights System

## Overview

The Puzzle Insights System answers two core questions:

1. **How difficult is this puzzle?** — A normalized 6-tier difficulty score based on how players perform relative to their own pace at the time of the solve.
2. **How skilled is this player?** — A difficulty-adjusted 7-tier skill rating that accounts for which puzzles a player solves.

Additionally, the system provides:
- **MSP-ELO Ladder** — Competitive ranking (monthly + all-time)
- **Time Prediction** — Personalized estimated solving time per puzzle
- **Puzzle Personality** — Derived metrics: memorability, skill sensitivity, predictability, box dependence
- **Skill Improvement Charts** — Historical baseline tracking

## Data Filtering Rules

All calculations use the following filters:

| Rule | Details |
|------|---------|
| Solo only | `puzzling_type = 'solo'` — duo/team excluded |
| Non-suspicious | `suspicious = false` |
| Completed | `seconds_to_solve IS NOT NULL` |
| Same piece count | Comparisons only within exact piece count matches |
| Outlier ceiling | Difficulty index > 5.0 excluded from calculations |

One exception, the puzzle difficulty alone: an unfinished competition result is a **censored first try** (see
"Unfinished results" under Step 3) - no time, but "at least the round's time limit".

### First Attempt Resolution

A "first attempt" for a player-puzzle pair is determined as:
1. If any solve has `first_attempt = true`, use the **earliest** one marked true
2. Otherwise, use the **oldest** solve as proxy first attempt
3. Only one first attempt per player-puzzle pair ever counts

"Earliest" / "oldest" is the insights order: the solve moment `COALESCE(finished_at, tracked_at)`, then `tracked_at`
(`finished_at` is a date, so same-day solves are ordered by when they were logged), then the id for an exact tie.
The rule lives in one place, `PlayerBaselineCalculator::qualifyingFirstAttemptsQuery()` - solo, with a time, not
suspicious, not unboxed, one per player and puzzle - used by the baselines, the pace history and the difficulty
indices alike. (Before 2026-10 the batch ordered by the solve moment only, so two same-day solves of one puzzle were
picked in no defined order.)

---

## Core Algorithm

The computation is sequential and non-circular:

```
Step 1: Player Baselines       (independent — no puzzle data needed)
        + Pace history          (the baseline after every qualifying first attempt — same rule)
Step 2: Difficulty Indices      (time ÷ the solver's pace-history row just before the solve)
Step 3: Puzzle Difficulty       (depends on Step 2)
Step 4: Derived Metrics         (depends on Step 3)
Step 5: Player Skill            (depends on Steps 1 + 3)
Step 6: MSP-ELO                 (independent ranking system)
Step 7: Improvement Ratios      (independent — uses raw solve times)
Step 8: Time Prediction         (uses Steps 1, 3, 7 at query time)
Step 9: Skill History           (snapshot of current state)
```

---

## Step 1: Player Baseline

The player baseline is the **weighted median** of their first-attempt solo times for a given piece count. Recent solves are weighted more heavily using exponential decay.

### Formula

```
effective_age = max(0, age_in_months - 3)
weight(solve) = exp(-effective_age / 13.5)

Decay curve (3-month plateau):
  Age  0-3 months: weight 1.00  (plateau)
  Age  6 months:   weight 0.80
  Age 12 months:   weight 0.51
  Age 18 months:   weight 0.33
  Age 24 months:   weight 0.21
```

### Weighted Median Calculation

1. Collect all first-attempt solo solves for the player + piece count
2. Assign each solve a weight based on its age
3. Sort solves by time (ascending)
4. Accumulate weights from the fastest solve upward
5. The weighted median is the solve where cumulative weight crosses 50% of total weight

### Minimum Threshold

At least **5 distinct puzzles** must have qualifying first-attempt solo solves. The weighting only affects the median computation, not the eligibility check.

If fewer than 5 qualifying solves exist, no baseline is computed.

### Example

Player has 7 first-attempt 500pc solves:

| Puzzle | Time | Age (months) | Effective Age | Weight |
|--------|------|-------------|--------------|--------|
| A | 45:00 | 2 | 0 | 1.000 |
| B | 48:30 | 4 | 1 | 0.929 |
| C | 50:15 | 6 | 3 | 0.801 |
| D | 52:00 | 8 | 5 | 0.690 |
| E | 47:20 | 10 | 7 | 0.595 |
| F | 55:00 | 14 | 11 | 0.442 |
| G | 62:00 | 20 | 17 | 0.283 |

Total weight: 4.740 — baseline computed (5 qualifying solves required, 7 present).

---

## Pace history (`player_pace_history`)

The baseline above is the player's pace **today**. Dividing a three-year-old time by today's (faster) pace makes
the puzzle look harder than it was: the difficulty indices were inflated by +1.8 % (solves < 6 months old) up to
+24 % (3+ years), and statistical first-try predictions ran 9.9 % slow (`docs/features/insights/prediction-research.md`
§2 Q1, §4). The pace history keeps the pace **as it was** after every solve that moved it.

### Rows

One row per player × piece count × **qualifying first attempt, from the 5th on** (the first one with a direct
baseline). No collapsing per day: a row per solve keeps the lookup exact for same-day solves (`finished_at` is a
date), costs ~20 % more rows than one per day (production copy: 232k rows vs ~179k), and ties every row to the solve
that moved it.

| Column | Meaning |
|---|---|
| `player_id`, `pieces_count` | the pair |
| `valid_from`, `valid_from_tracked_at` | the solve moment `COALESCE(finished_at, tracked_at)` and its `tracked_at` - the row holds from this solve on |
| `time_id` | the solve that moved the pace (FK, `ON DELETE CASCADE`, see below) |
| `qualifying_count` | the solve's position among the pair's qualifying first attempts (5 = first row); unique per pair |
| `baseline_seconds` | `PlayerBaselineCalculator::weightedBaselineSeconds()` over solves 1..k, **ages measured to the k-th solve** - the one baseline rule, never re-implemented |
| `step` | `ln(baseline_k / baseline_{k-1})`, rounded to 6 decimals; NULL on the pair's first row and when either baseline is 0 (0-second times). Log, so steps add up and ±3 % reads the same both ways ("your biggest jumps") |
| `drift` | the improvement drift as of this row (prediction model v3): the mean residual `ln(actual / predicted without drift)` of the pair's last 10 qualifying first attempts up to and including this row - each against its own pace row before it and the puzzle's difficulty as of it (the model's: median, shrunk or prior, below) - divided by (n + 5), so few solves shrink it toward 0, each residual clipped at ±0.5 like the spread's (one typo time moves the next first tries by ~3 %, not ~14 %); a 0-second time is no residual (no log - it leaves the drift as it was, like the pace history and the difficulty skip it) (`TimePredictionCalculator::drift()`). 0.0 on the first row. Written by the batch's prediction-model step on every run (only rows whose value changed); NULL on a row written since the last run |
| `spread` | the player's consistency at this piece count as of this row: the root mean square of the last 20 residuals around the drift-corrected prediction, each clipped at ±0.5, shrunk toward the global 0.13 with 5 pseudo-residuals (`TimePredictionCalculator::playerSpread()`) - what the window width rests on. Written with the drift |
| `inputs_checksum` | running sum of the hashes of the pair's qualifying solves up to this one (below) |

Indexes: `(player_id, pieces_count, valid_from, valid_from_tracked_at)` for the as-of lookup (the plan's
`(player_id, pieces_count, valid_from)` plus the tie-break, so "the row just before (solved, tracked)" is one index
step), unique `(player_id, pieces_count, qualifying_count)` (the writer's key; two writers can never interleave
silently), `time_id` for the cascade.

**Only direct baselines are stored** - no interpolated/extrapolated rows. A change at 500 pieces would otherwise need
a row for every other piece count the player ever solved (2,900 players have ~3.5 gap sizes each), and those rows would
still be stale between events. The lookup derives them exactly from the direct rows instead (below), with the same
`gapBaseline()` rule as the baselines' second pass. (The research prototype stored direct baselines only, too.)

Between two rows of a pair only time decay changes the weighted median; the row keeps the value as of its own solve
(ages measured to `valid_from`) - the research's "ignorable" option. Live and reconstructed use the same rows, so
they agree.

### The as-of lookup (`PaceTimeline::paceAt()`)

The pace of a solver at a solve `(solved, tracked)` of piece count S:

1. the row of S valid **strictly before** the solve: the last row with `(valid_from, valid_from_tracked_at) < (solved, tracked)`
   (two rows of the very same moment - solves logged in the same second: the later `qualifying_count`). The row a solve
   wrote itself is never its own pace;
2. else interpolated/extrapolated from the solver's rows valid strictly before the solve at their other piece counts
   (`gapBaseline()` with the batch's scaling exponent) - e.g. a 1000-piece solve of a 500-piece regular;
3. else - the solve came **before the solver had any pace at all** (one of their very first first attempts) - their
   **first pace**: 1 and 2 at the moment of their earliest row, provided that row is known at the moment the
   difficulty is computed for (the batch: always; the reconstructor: only rows before the predicted solve);
4. else no index.

Step 3 is a deliberate choice against simply dropping those indices (the research prototype dropped them): measured on
the production copy, 36k of 261k direct-baseline indices (13.8 %) are among their solver's first five solves at that
piece count, and dropping them would leave only ~5,500 of today's ~6,300 rated puzzles rated - mostly the lightly
solved ones that newcomers solve. The first pace is the solver's pace closest in time to those solves (formed within
their next few solves), so it carries no age bias; today's code divided them by today's pace, the most biased choice.

`PaceTimelineLoader` builds the timeline: every row (the batch: 232k rows, ~10 MB in packed arrays, one query), every
row of some players (`PredictionReconstructor`: the solvers of the puzzles it predicts statistically), or just what a
few lookups need (one puzzle - `RecalculateIncrementalPuzzleIntelligenceOnSolvingTimeChange` on every added time:
`forPuzzleFirstAttempts()`, **one statement** with the puzzle's qualifying first attempts, the marker below, one index
step per solver at the puzzle's piece count and, aggregated, every row only of solvers without such a row - as many
statements as the old baseline join, so the add path's query budgets are unchanged).

### Writing it: the 15-minute batch, change detection

`PlayerPaceHistoryWriter::sync()` runs as a step of `recalculate-puzzle-intelligence` (right after the baselines). The
watermark is the data itself, not a timestamp - a time watermark misses deletions, back-dated adds, edits and
suspicious flags set by SQL:

- every row stores `inputs_checksum` = the sum of `md5`-based 48-bit hashes of the pair's qualifying solves up to it
  (`PlayerPaceHistoryCalculator::solveHash()`: id, seconds, solve moment, tracked_at, the rule `VERSION`);
- one aggregate statement sums the same hash in SQL (`sqlSolveHash()`, pinned equal to the PHP one by a test) over
  every pair's qualifying solves as they are now; a pair whose count and sum equal its last stored row is unchanged
  and is neither loaded nor written;
- a changed pair is loaded; the first position whose running checksum differs from the stored row is the first
  changed solve - rows from there on are deleted and written anew; a pair below five qualifying solves (or with none
  left) loses its rows.

So an incremental run ends exactly as a rebuild from scratch, and a run over unchanged data writes nothing (both
pinned by `PlayerPaceHistoryTest`). Covered: new and back-dated adds, edits of seconds or dates, deletions,
suspicious/unboxed flags (also set by SQL), a changed `first_attempt` flag, a puzzle's piece count, merges and moved
owners. Bump `PlayerPaceHistoryCalculator::VERSION` whenever what a row holds changes for the same inputs - every pair
is rewritten by the next run (~25 s once).

**Deleted times:** the `time_id` FK cascades - the row goes with its time at once, and the next run rewrites the pair
from that position (the checksums no longer match). Nothing ever points at a missing time. A merged puzzle's times keep
their ids (moved to the survivor), so nothing cascades; a deleted player takes their rows with them.

Between two runs a new solve has no row yet; the lookup for it does not need one (its pace is the row *before* it).
Only a solve back-dated before other solves logged in the same 15 minutes is briefly looked up against one row too few.

Batch and backfill take turns on an advisory lock (`PlayerPaceHistoryWriter::LOCK_KEY`).

### Backfill

`myspeedpuzzling:backfill-pace-history [--player=<uuid>]` dispatches `BackfillPaceHistory`; the handler walks every
player with a qualifying solve or stored rows in keyset batches of 300 (uuid order) through the same `sync()` - one
transaction, holding the writer's lock until commit. Idempotent: run again, nothing is written. Measured on the
production copy (523k times): 232,119 rows over 7,191 pairs in 22 s, 63 MB peak; a second run 2.1 s, nothing written;
the table is 73 MB with its indexes (33 MB heap).

**Run it right after the deploy** (`docker compose exec -T web php bin/console myspeedpuzzling:backfill-pace-history`):
the migration creates the table empty, and until the first complete sync - this backfill or the next full batch run,
whichever finishes first - the as-of difficulty is switched off, so the sooner it runs the shorter that window.

### Before the history is built (the rollout guard)

The difficulty must never be computed from an empty or half-built history: a puzzle would get no indices, the stored
difficulty would become NULL and the next add of the puzzle would be stored as "not predictable" - for good. So
`PaceHistoryReadiness` keeps a marker row (`pace_history_build`), written at the end of a complete sync (a full batch
run's `sync()` or the backfill's walk over every player) and never removed. Until it exists:

- `RecalculateIncrementalPuzzleIntelligenceOnSolvingTimeChange` (sync on every added/edited time) updates the
  baseline and the ratios as before but **keeps the stored difficulty** - so live predictions keep using it;
- a `--player` batch run skips the difficulty step (a full run builds the history first, in the same run, so it never
  has to);
- `PredictionReconstructor` leaves statistical targets **pending** (NULL, not `false`): the self-healing prediction
  backfill cron picks them up once the history is there.

Pinned by `PaceHistoryRolloutTest` (mutation-checked). The marker also holds the baselines' scaling exponent of the
last full sync, which the incremental path and the reconstructor interpolate with (the batch's own value, not
recomputed). On the add path the marker costs nothing extra: it is read in the same statement as the puzzle's solves.

## Step 2: Difficulty Index (Per Solve)

For each qualifying first attempt of a puzzle:

```
difficulty_index = seconds_to_solve / solver's pace at the solve (PaceTimeline::paceAt(), above)
```

- Index < 1.0: puzzle was easier than average for this player
- Index = 1.0: exactly average
- Index > 1.0: puzzle was harder than average

**Qualification criteria:**
- The solve is a first attempt (per the resolution rules above)
- The solve is solo, non-suspicious, not unboxed, with `seconds_to_solve IS NOT NULL`
- The solver has a pace for it (rules 1-3 of the lookup)
- The resulting difficulty_index is <= 5.0 (outlier ceiling) and above 0 (a 0-second time measures nothing)

Until 2026-10 the index divided by the solver's **current** `player_baseline`. Expected effect of the switch
(research on the production copy): rated scores drop ~8 % at the median, ~46 % of well-rated puzzles move one tier
easier (Jan: fine), the rank order barely changes (Spearman 0.97); the public hardest/easiest lists change
accordingly, and statistical predictions lose their ~10 % slow bias. Measured on the copy of the production data
after the switch: puzzles with ≥ 10 indices -7.2 % at the median, 42.8 % one tier (or more) easier, 0.3 % harder;
6,284 puzzles rated instead of 6,285 (the first-pace rule keeps the newcomers' solves); tiers 1-6 went from
71 / 892 / 3,032 / 1,281 / 652 / 357 to 238 / 1,763 / 2,832 / 861 / 371 / 219.

The other per-solve indices of the batch - skill sensitivity, predictability, box dependence (`DerivedMetricsCalculator`) -
divide by the same as-of pace since prediction model v3 (Insights stream 3b): every solo solve (repeats and unboxed ones
too, as before) by its solver's pace at that solve (`PaceTimeline::paceAt()`, the batch hands in the timeline it loaded
for the difficulty; the incremental path loads the puzzle's solvers' rows). They measure how a puzzle spreads players
of a given pace apart, the same purpose as the difficulty index, so today's pace inflated them for old solves the same
way. Before the pace history is built they fall back to today's baseline (the rollout guard below).

---

## Step 3: Puzzle Difficulty

```
puzzle_difficulty = median(all qualifying difficulty indices for that puzzle)
```

Stored next to it for a shrunk difficulty on read (prediction model v2): `sample_size` = k, the number of indices, and
`sum_log_indices` = the sum of their natural logs (sorted before summing, so the same indices always give the same
number; 0.0 for k = 0, NULL until the batch has written the row with as-of indices). Both are stored for every puzzle
with a solve, also with fewer than 5 indices. (The plan named the count `index_count`; it is `sample_size`, which has
always been exactly that count - one column, not two that could drift.)

### Minimum Threshold

At least **5 qualifying difficulty indices** from different players are needed. Below this, no difficulty score is assigned.

### Difficulty Tiers

Six tiers (`DifficultyTier::fromScore()`):

| Tier | Score Range | Label |
|------|------------|-------|
| 1 | < 0.75 | Very easy |
| 2 | 0.75 - 0.90 | Easy |
| 3 | 0.90 - 1.10 | Average |
| 4 | 1.10 - 1.25 | Challenging |
| 5 | 1.25 - 1.45 | Hard |
| 6 | ≥ 1.45 | Very hard |

### Confidence Levels

Based on the number of qualifying indices (sample size):

| Sample Size | Confidence |
|-------------|-----------|
| 0-4 | Insufficient (not displayed) |
| 5-9 | Low |
| 10-19 | Medium |
| 20+ | High |

### Example

Puzzle X (500pc) has 6 qualifying indices: 0.87, 0.92, 1.05, 1.12, 1.18, 1.25

Median of [0.87, 0.92, 1.05, 1.12, 1.18, 1.25] = (1.05 + 1.12) / 2 = 1.085

Difficulty score: **1.085** — Tier 3 (Average), Confidence: Low (6 indices)

### Unfinished results (censored first tries, #506)

Jan, 2026-11-30: a player who did not finish a competition puzzle within the round's time limit tells us something
about its difficulty - when only the finishers count, a hard competition puzzle looks easier than it is. So:

- **Who:** an unfinished result (`pieces_placed`, no time), solo, somebody's, not suspicious, not unboxed, **linked to a
  round whose time limit is the one on the result** (`time_limit_seconds`, #507) - a limit without a round, or one its
  round does not have (typed by a player and kept on that one result), is unverified and never a bound; a typed limit a
  round took is the round's limit and counts. Of a player with **no timed solve of that puzzle** (their timed first
  attempt is their index already); one per player and puzzle, chosen like a first attempt. One shared SQL fragment
  (`PlayerBaselineCalculator::censoredAttemptsJoinAndWhere()`) for `censoredFirstAttemptsQuery()`, the reconstructor
  and the batch's puzzle list.
- **What:** a censored index `bound = time limit ÷ the solver's pace at the try` (`PaceTimeline::paceAt()`, the same
  as-of pace) - the real index is at least this. Capped at the 5.0 ceiling (never dropped like a timed index above it:
  "above the ceiling" is still an observation, and the score can never pass what a finished solve could reach). A later
  total (`finished_later_seconds`) is ignored - interrupted, often after a break.
- **The score:** bounds only **refine a score 5 timed indices earn** - with fewer timed indices there is no score, however
  many bounds (never a difficulty from "at least …" values alone). A bound below the smallest index cannot move the
  curve and is left out (it changes nothing, also not the quartiles). With no bound left it is the plain median above,
  byte for byte. With bounds: the **Kaplan–Meier** median and
  quartiles (a bound equal to an index is still at risk at it; exactly half left after an index = the middle of it and
  the next one, the even-count convention). When more than half of the solvers stopped above every finished index the
  curve never reaches a half: the score is then the median of the indices and the bounds taken as values - a lower bound
  of the real median, flagged `is_lower_bound` (the same for a quartile the curve never reaches).
- **Counts:** the minimum, the confidence, `sample_size` and `sum_log_indices` are the timed indices' (so "has a score ⇒
  confidence is not insufficient" holds as before, and every gate on the confidence behaves as before); `censored_count`
  stores how many bounds were given. The shrunk difficulty on read and the prediction model's priors and fit see only
  timed attempts, and predictions use the score only from 5 timed indices (`TimePredictionCalculator::logDifficulty()`).
- **Where it flows:** the stored `difficulty_score` is read by the predictions (from 5 timed indices), the MSP rating's
  difficulty weight, player skill's difficulty blend (`PlayerSkillCalculator::DIFFICULTY_BLEND`), the time verification
  and every difficulty display - that is the intended effect. Player baselines and pace history never read an
  unfinished result, and skill and rating only through that score. Measured on the production copy of 2026-11-30 in
  the description of PR #509: one puzzle moved 0.8217 → 0.8228 (tier kept), 37 ratings by ≤ 0.003 %, 2 skill scores by
  0.06 % (4 percentiles swapped places with them), every other puzzle byte for byte.
- **Wiring:** adding, editing and deleting an unfinished result through its handlers records the domain event
  (`PuzzleSolved` / `PuzzleSolvingTimeModified` / `PuzzleSolvingTimeDeleted`) the incremental handler recomputes the
  puzzle's difficulty on (`UnfinishedResultDifficultyWiringTest`).
- **One path:** the batch (preloaded, `PuzzleDifficultyCalculator::preloadAllData()`), the incremental handler
  (`PaceTimelineLoader::forPuzzleFirstAttempts()` brings the censored tries in the same statement) and
  `PredictionReconstructor` (a solver without a timed first attempt before the predicted solve, with an unfinished one
  before it) - pinned by `PuzzleDifficultyCensoredTest` and `PredictionReconstructorTest`.

---

## Step 4: Derived Metrics (Puzzle Personality)

These provide richer context about what makes a puzzle difficult. Each metric requires its own minimum data threshold.

### Memorability

How much easier does a puzzle get on repeat solves?

```
memorability = median(first_try_difficulty_indices) / median(repeat_difficulty_indices)
```

- Requires >= 5 players with repeat solves
- High value (1.5+): Puzzle rewards familiarity — much easier the second time
- Low value (~1.0): Puzzle is equally challenging every time
- **User explanation:** "How much easier does this puzzle get once you've solved it before?"

### Skill Sensitivity

How much does player skill matter for this puzzle?

```
skill_sensitivity = percentile_75_difficulty_index / percentile_25_difficulty_index
```

- Requires >= 10 qualifying indices
- High value (2.0+): Big gap between fast and slow solvers — technique matters
- Low value (~1.2): Most people finish in similar time — an equalizer puzzle
- **User explanation:** "Does skill make a big difference on this puzzle?"

### Predictability

How consistent is the puzzle's difficulty across different players?

```
predictability = 1 / coefficient_of_variation(difficulty_indices)
coefficient_of_variation = standard_deviation / mean
```

- Requires >= 10 qualifying indices
- High value: People's experience is very consistent
- Low value: Wildly different experiences for different players
- **User explanation:** "How predictable is this puzzle's difficulty?"

### Box Dependence

How much harder is the puzzle without the box image?

```
box_dependence = median(unboxed_difficulty_indices) / median(boxed_difficulty_indices)
```

- Requires >= 5 unboxed solvers with baselines
- High value (1.5+): Box image is very helpful
- Low value (~1.0): Having the box makes almost no difference
- **User explanation:** "How much harder is this puzzle without seeing the box?"

---

## Step 5: Player Skill

Player skill measures how well a player performs **relative to other solvers on each puzzle**, weighted by difficulty and recency. This prevents gaming by solving only easy puzzles.

### Formula

For each puzzle the player solved (first-attempt, solo):

```
percentile = (slower_count + tied_count / 2) / (total_solvers - 1)
  0.0 = slowest, 1.0 = fastest

confidence = min(1.0, sample_size / 50)
blend = 0.5 × confidence
difficulty_weight = (1 - blend) + blend × puzzle_difficulty

weighted_percentile = percentile × difficulty_weight
```

### Time Decay (Weighted Median)

Skill uses a **weighted median** where recent solves have more influence. The time decay has a 6-month plateau (full weight) followed by gentle exponential decline:

```
effective_age = max(0, age_in_months - 6)
age_weight = exp(-effective_age / 24)

Decay curve:
  0-6 months:  1.00  (plateau)
  12 months:   0.78
  18 months:   0.61
  24 months:   0.47
  36 months:   0.29

skill_score = weighted_median(weighted_percentiles, age_weights)
```

### Minimum Threshold

Player needs >= **10 qualifying puzzles** (puzzles that have a difficulty score and at least 20 first-attempt solvers) for a skill tier to be computed.

### Skill Tiers

Based on percentile rank among all players with valid skill scores for the same piece count:

| Tier | Percentile | Label |
|------|-----------|-------|
| 1 | Bottom 25% | Enthusiast |
| 2 | Top 75% | Apprentice |
| 3 | Top 50% | Proficient |
| 4 | Top 30% | Advanced |
| 5 | Top 15% | Expert |
| 6 | Top 5% | Master |
| 7 | Top 1% | Legend |

### Separate Skill Contexts

Skills are computed independently for each piece count where enough data exists. A player can have different tiers for different piece counts:

```
500pc:  Expert (Top 12%)
1000pc: Advanced (Top 28%)
1500pc: Not enough data (3/5 baseline solves needed)
```

---

## Step 6: MSP-ELO Ladder

A competitive portfolio-based ranking system separate from skill tiers. "MSP-ELO" = MySpeedPuzzling ELO.

### Entry Requirements (Per Piece Count)

- At least **20 first-attempt solves** within 24-month window
- At least **50 total qualifying puzzle results** within 24-month window
- Public profile (private players excluded)

### Algorithm

Portfolio-based snapshot calculation combining first-attempt and best-time performance with difficulty weighting and time decay:

1. Collect all puzzles solved within 24-month window (20+ public solvers each)
2. Compute first-attempt percentile and best-time percentile for each puzzle
3. Apply difficulty weight (confidence-scaled) and time decay
4. Build two portfolios (top 100 entries each), compute means
5. Blend: 75% first-attempt + 25% best-time

### Time Decay

Portfolio entries are gently decayed by age with a 3-month plateau:

```
effective_age = max(0, age_in_months - 3)
decay = exp(-effective_age / 30)

Decay curve:
  0-3 months:  1.00  (plateau)
  6 months:    0.90
  12 months:   0.74
  18 months:   0.61
  24 months:   0.50  → hard cutoff

decayed_points = percentile × difficulty_weight × decay
```

First-attempt entries decay by the first-attempt date. Best-time entries decay by the most recent solve date on that puzzle.

### Rating Formula

```
rating = 0.75 × mean(top 100 FA_decayed_points) + 0.25 × mean(top 100 BT_decayed_points)
Display: rating × 1000 (e.g., 0.85 → 850)
```

---

## Step 7: Improvement Ratios (Pre-computed)

Data-driven improvement ratios capture how much faster players get between consecutive attempts.

### Global Ratios

Computed per `(pieces_count, from_attempt, gap_bucket)`:

```
ratio(N→N+1) = median(time_attempt_N+1 / time_attempt_N)
```

- Transitions capped at 4 (4 = "4+")
- Gap buckets: lt30d, 1_3m, 3_12m, gt12m, all
- Outlier filter: ratios between 0.1 and 5.0
- Stored in `global_improvement_ratio` table

### Player Ratios

Computed per `(player_id, from_attempt)` — cross-piece-count for data density:

- Minimum 3 puzzles with that transition
- Stored in `player_improvement_ratio` table
- No gap bucketing (too sparse per player)

### Gap Correction

Player ratios are adjusted at prediction time using global gap data:

```
gap_correction = global_ratio[transition][actual_gap_bucket] / global_ratio[transition][all]
effective_ratio = player_ratio × gap_correction
```

---

## Step 8: Time Prediction

Personalized estimate for how long a puzzle will take a specific player, with **calibrated windows**: the range is the
50 % "likely" window (half of solves land inside it), next to it the 80 % range. Model version 3 (Insights stream 3b,
`TimePredictionCalculator::MODEL_VERSION`) is the statistical base; production shows v13, built on it ("The shown model
switch", "Candidate v12" below). The research behind every number: `docs/features/insights/prediction-research.md`
(§2 Q1/Q2, piece-count groups, §12 windows).

Storing the prediction on every solving time (history, backfill, the side-by-side table): [`prediction-history.md`](prediction-history.md).

### The shown model switch (`PREDICTION_SHOWN_MODEL`, v3 → v7, 2026-10-31)

**Decision (Jan, 2026-10-31):** the prediction players see switches from this model (v3, everything in Step 8 up to
"The candidate model") to **candidate v7** ("The candidate model" … "Candidate v7" below): on 3,254 results predicted
live before they happened (first tries and repeats, paired) its error is 0.0923 → 0.0852 (−7.7 %, CI ±0.0019), first
tries −11 %, k = 1-4 −20 %, 1000 pieces −17 %, the windows as honest or more (49.2 / 79.2 % vs 48.9 / 78.7 %); no group
significantly worse (k = 0 +1 % within noise - and k = 0 is not shown). Insights itself stays hidden (`INSIGHTS_PUBLIC`).

**One switch, an instant rollback.** Env `PREDICTION_SHOWN_MODEL` = `v3` (default) | `v7` … `v12` (each a step on
the one before - "Candidate v8" to "Candidate v12" below; production: `v12` since 2026-12-15) (`Value\ShownPredictionModel`,
docs/features/feature_flags.md). Both models are computed side by side whatever it says (the side-by-side rows of
`solving_time_prediction`, the fits, the evidence), so flipping it back makes every number read live v3's again at once,
with no data migration. With `v7`:

| Surface | What shows the candidate's numbers |
|---|---|
| API v1 `me/predicted-time`, the recap's "Your next try" | `GetPlayerPrediction::forPuzzle()`: a first try = `GetCandidatePrediction`'s one-puzzle statement + `firstTryOf()` (in place of the statistical statement - 2 statements as before), a repeat = the statistical centre with `repeatOf()` (the candidate's fit rides on the ratio statement - 4 as before) |
| API v1 puzzles, the Insights rating and radar, the analytics studio | `GetPlayerPredictions`: the same two calculations, the player's candidate columns once on the ratio statement, the puzzles' candidate columns on the puzzles' statement |
| The Picker's filters and gap order (pre-LIMIT) | `CandidateCentreSql` - the candidate's centre in SQL with the calculator's operations (README of the Picker §6.4); the pace table by piece count from PHP (`GetPlayerPredictions::candidatePaces()`, one statement more on such a draw); the pictures' taste projections stored by the candidate's jobs (`candidate_picture_projection`, read only while current) |
| Personal estimates (puzzle page, list lines, the Picker's cards; public since 2026-12-10) | `GetPersonalEstimates` - the same rule, the candidate's numbers (estimates.md "Which number") |
| Stored shown prediction of an added time | `SolvingTimePredictor`: the candidate's live prediction (`forDisplay()`), `prediction_model_version` 7; its candidate row is written whatever `PREDICTION_CANDIDATE_ROWS` says |
| Reconstructed shown predictions | `BackfillSolvingTimePredictionsHandler` (and a back-dated add in its request): the candidate's reconstruction for a pending / re-evaluated time; once stored it is frozen - since 2026-12-09 `--recompute-reconstructed` replaces side rows only (prediction-history.md "A shown prediction is frozen") |
| Calibration report | `GetPredictionCalibration`: the candidate's live rows (model 7; repeats are its `w|` buckets) |

Kept as they are: **k = 0 prior-only predictions stay unshown** (a candidate first try without any index - its k - is
null on every surface; the personal estimates show the picture's k = 0 prediction only where its gate passed, as before),
the members-only gates, opted-out players, the tiers (the puzzle's own, from the statistical model's indices). Before the
candidate's first fit the statistical model stands in (and its rows say version 3).

**What the time verification reads.** Nothing of it follows the switch: the form check asks `forPuzzle(model: V3)`, the
scan reads, for a time whose shown prediction is a candidate one, the statistical side row written next to it
(`ShownPredictionModel::statisticalVersionSql()`). Likewise every reader of a stored repeat's centre as a model input -
the repeats' residuals (the windows' spread), `RepeatHistory` (both fits), `PredictionReconstructor` - reads the
statistical model's centre through `RepeatResiduals::storedPersonalSql()`: on a row with a statistical shown prediction
the column itself (their SQL results unchanged), on a v7 one the statistical side row - so the inputs of both models do
not depend on what was shown, and a rollback is exact.

The proof: `ShownModelV7Test` (every surface = the candidate's side-by-side calculation, the Picker's SQL = its cards to
the second, mutation-checked; the verification and the residuals on the statistical model; the backfill and the
recompute in both directions; the statement counts), `ShownModelParityTest` and every other test at the default `v3`
(the v3 path unchanged); on a copy of production "Measured (the switch)" below.

#### Measured (the switch, 2026-10-31)

On a local copy of production (times of 2026-10-26; `puzzle_difficulty`, the estimates 1.3.0, the shown columns and
the statistical v3 / candidate v7 side rows copied read-only from production on 2026-10-31; the candidate refitted on
the copy - 90.6 s, peak 314 MB resident, 43,352 picture projections written; the 15-minute refresh after it 7.7 s,
273 MB, 0 projections rewritten; PostgreSQL with `jit = off` like production):

**What players would see change** (400 random players × their solved puzzles + 150 random unsolved ones each, the bulk
reader `GetPlayerPredictions` v3 vs v7 on the same rows; change = v7 ÷ v3):

| group | shown by both | only v3 | only v7 | mean change | median abs | p90 abs | > 10 % | 50 % window width v3 / v7 |
|---|---|---|---|---|---|---|---|---|
| all | 39,278 | 54 | 8,905 | +1.7 % | 1.2 % | 15.7 % | 19.4 % | 16.9 / 17.0 % |
| repeats | 17,710 | 0 | 0 | +0.7 % | 0.5 % | 1.1 % | 0.0 % | 12.1 / 15.1 % |
| first tries | 21,568 | 54 | 8,905 | +2.6 % | 7.0 % | 20.7 % | 35.4 % | 22.8 / 20.4 % |
| first tries k 1-4 / 5-19 / 20+ | 16,676 / 3,405 / 1,487 | | | +3.2 / +0.2 / +0.5 % | 7.8 / 5.4 / 3.8 % | | 39 / 25 / 13 % | 23.7→21.4 / 17.9→16.9 / 15.6→14.4 % |
| first tries 1000 pieces | 4,622 | 35 | 787 | +3.7 % | 8.2 % | 22.5 % | 41.8 % | 28.6 / 21.6 % |
| first tries, v3 pace 500-scaled | 12,035 | 54 | 0 | +2.0 % | 8.0 % | 22.4 % | 40.5 % | 24.6 / 22.3 % |

v7 shows a first try where v3 had none for 8,905 pairs (the size curve paces a size from the player's other sizes and
their 1-4 first tries there: 7,814 of them `pooled_few`); 54 the other way (v3 500-scaled at 1000 pieces where the
candidate's evidence on the copy is older than the copied `puzzle_difficulty` - an artefact of the mixed copy). Repeats
move by the gap offset only, their windows widen where the gap is long (the candidate's gap-aware window); first-try
windows get narrower, most at 1000 pieces. The accuracy behind it is the live paired comparison above and the time
splits of "Candidate v7".

**Cost** (laptop, warm, second runs):

| reader | v3 | v7 |
|---|---|---|
| puzzle page (`forPuzzle()`, a repeat + a first try, 600 calls) | 1.3-1.7 ms | 2.7-3.6 ms a call (same statement count) |
| bulk, ~195 puzzles a player (400 players) | 5.7 ms | 18.9 ms |
| a 1,350-puzzle list: bulk predictions / personal estimates | 51 / 84 ms | 166 / 157 ms |
| Picker "any puzzle, fits in 60 min", the 10 players with most solo times | 97-162 ms | 188-310 ms |

The Picker's centre: the per-puzzle part once for the catalogue in a materialised CTE (hash joins; a join per candidate
in the order-keeping plan cost 530-940 ms), the taste projections stored (with them computed in SQL each request:
+~60 ms more), the pace table 37-46 ms of it. The bulk statement over 200 puzzles: 23 ms (v3 4 ms) after reading the
own first tries in one CTE and the estimate by its key (73 ms as a subquery per puzzle and a hash over every estimate).

**Time verification** (`var`-script on the same copy, the scan's input of every result it lists - its checks deleted in
a rolled-back transaction - with production's shown columns, then with every **reconstructed** shown prediction replaced
by its candidate v7 row as `--recompute-reconstructed` will): 547,123 results, 345,646 with a prediction the scan reads;
449,710 shown predictions replaced (401,800 with another number than v3's) - **the scan's input differs for 4 results**:
production's 5 reconstructed shown predictions that already differ from their own statistical side row (2026-10-19
rows; the scan reads the side row after the switch), at 0.79-0.99× of their prediction, nowhere near a rule (fast from
2×, slow from 3×) - **no case opens or closes**. Replacing the live shown predictions too (which the switch never does)
would change 9,797 inputs: live v1/v2 predictions from before the side rows existed, whose side rows are later
reconstructions - left as they are. The classifier reads nothing else of a prediction, so the switch changes nobody's
marks; `SuspiciousTimeClassifier::VERSION` stays.

### Prediction Hierarchy

| Prior Solves (N) | Method |
|---|---|
| 0 | Statistical: `pace × difficulty × drift` (below) |
| 1 | Ratio-based: `last_time × ratio(1→2, gap)` |
| 2-5 | Blend: ratio + Holt's (Holt's weight = (N-1)/5) |
| 6+ | Pure Holt's damped trend |

### Ratio Sources (priority order)

1. Player-specific ratio for transition N→N+1
2. Global ratio for transition N→N+1 with gap bucket
3. Default: 0.90

### Blending Formula

```
ratio_prediction = last_time × improvement_ratio
holts_prediction = Holt's damped trend (α=0.5, β=0.4, φ=0.8)

holts_weight = min(1.0, (N - 1) / 5)
predicted = holts_weight × holts + (1 - holts_weight) × ratio_prediction
```

Floor: `best_time × 0.70` (max 30% improvement over personal best).

### Statistical Prediction (N=0, a first try)

```
centre = pace × exp(log_difficulty + drift)
```

- **Pace** - the player's baseline at the piece count (`player_baseline`: direct from 5+ first attempts, else
  interpolated/extrapolated), or, for a **thin size**, their direct 500-piece pace × (pieces / 500)^α of the size group,
  while their own direct baseline rests on fewer first attempts than the group's fitted threshold (no own baseline at
  all counts as 0). Groups (`PiecesGroup`): ≤300 / 500 / 1000 / 1500+ / odd sizes. The daily fit decides per group:
  α from the players with direct paces at both sizes, the threshold from {1, 10, 20, 50, always} by the error on the
  last 12 months' first attempts, and **no rule where the 500-scaled pace never beats the own baseline**. Measured on
  the copy of production (fit on the year before 2026-04-11): 1000 pc always (0.136 vs 0.148), ≤300 below 20 own first
  attempts (0.106 vs 0.114), odd sizes and 1500+ no rule. What the pace was is recorded with the prediction
  (`TimePredictionResult::$paceSource`, `solving_time_prediction.pace_source`: `own` / `interpolated` /
  `scaled_500`) - the time verification leaves the 500-scaled one out.
- **Difficulty** - `log_difficulty` by the puzzle's index count k (`TimePredictionCalculator::logDifficulty()`):
  - k ≥ 5: ln(difficulty score), the median shown as the tier - source `solves`;
  - k = 1..4: **shrunk** `(Σ ln index + τ × prior) / (k + τ)` (`puzzle_difficulty.sum_log_indices`, `sample_size`),
    toward the prior, toward the average puzzle (0) without one - source `shrunk`. The tier shown stays "not rated yet"
    below 5 indices: only predictions use it;
  - k = 0: the prior alone, only where it is asked for (`allowPriorOnly`: the live and reconstructed side-by-side rows),
    never on a surface (`SolvingTimePrediction::forDisplay()`, `GetPlayerPrediction` default) - the personal estimates
    of Insights Phase 6c show the *image* prediction at k = 0 only where its gate passed, never the prior-only
    statistical one (`docs/features/insights/estimates.md`).
  τ is fitted daily from {0.25, 0.5, 0.75, 1, 1.5, 2, 3} on the last 12 months' attempts at puzzles with 1-4 indices
  (the copy of production: 0.5 on everything, 0.75 when fitted before 2026-04-11 or 2026-07-01).
- **Prior** - behind the interface `Prior\DifficultyPrior`, a chain (`Prior\DifficultyPriors`, tagged services by
  priority: the first that knows the puzzle answers): `ImageEstimatePrior` (priority 10) in front of `BrandPiecesPrior`
  (0).
  - `BrandPiecesPrior`: the mean log index of the puzzle's brand at its piece count, shrunk toward 0 with 20
    pseudo-indices, **the puzzle's own indices left out** (the group's sums in `difficulty_prior_group`, every puzzle's
    share in them in `difficulty_prior_puzzle`, both fitted daily; fewer than 5 other indices = no prior; no brand = no
    prior).
  - `ImageEstimatePrior` (Insights 5d): the estimate of the puzzle's **current picture** (`puzzle_difficulty_estimate`,
    the image pipeline's ridge model - its fingerprint must match) as the log difficulty, else it falls through to
    brand × pieces. It answers only when the `PriorContext` carries an estimate, and **only the side-by-side `image` /
    `blend` predictors' contexts do** (`PriorContext::withImageEstimate()`): the statistical predictor (v3) keeps
    shrinking toward brand × pieces; the shown candidate has the picture estimate as its own prior ("The candidate
    model" below; the gates: `docs/features/insights/image-estimate-gates.md`). It fades like any prior: weight τ ÷ (k + τ), with τ ≈ 0.5 about
    14 % at k = 3, nothing from 5 indices on (the median). A prediction resting on it alone (k = 0) has the difficulty
    source `image` and its own window (`TimePredictionCalculator::imageWindow()`, since 2026-10-27): each end at
    centre × exp(± √((z × σ_player)² + s × e²)) - the player's part at the normal quantile z (spread and size terms of
    the first-try model, no puzzle term), the picture's part at the estimate's own asymmetric quantile offset e (p10 / p90
    for the 80 % ends, p25 / p75 for the 50 % ends - `ImagePriorInput::quantileOffsets()`), no brand-prior quantile
    table. The scales s, one per window (`imageWindowScales` = [s50, s80]), are fitted daily (`PredictionModelFitter`
    step 6) on the first tries of the window at puzzles with 0-4 indices, recency-weighted (half-life 45 days), so the
    picture-only windows hold 50 / 80 % - per size group × image kind × k = 0 / 1-4 and coarser keys from 600
    effective first tries (`imageWindowKeys()`). The interval is built against well measured puzzles, a first try at a
    new one scatters more - the first gate record (2026-10-23) had 42 / 71 % with the interval as is. Measurements:
    `docs/features/insights/image-estimate-gates.md`, "The picture-only window". (Before it, and for a stored fit
    without `image_window_scales`: s × σ_img² as the symmetric puzzle term, σ_img² = ((p90 − p10) ÷ 2.563)², inside the
    k = 0 quantile table - `ImagePriorInput::variance()`, `imageVarianceScale(s)`.)
  - The fit stores every puzzle's finished priors as the chain gives them then: `difficulty_prior_puzzle.prior_log` =
    the statistical predictor's (no estimate in the context: brand × pieces) and `blend_prior_log` = the blend
    predictor's (with the estimate of the current picture, any - in-sample too, like a live prediction; equal to
    `prior_log` without one) - a row for every puzzle with a share or a prior, 0 indices included, written in the same
    transaction as the sums (38k rows, ~0.35 s of the fit; ~0.6 s with an estimate for every pictured puzzle) - and a
    copy of both on the puzzle's difficulty row (`puzzle_difficulty.prior_log` / `blend_prior_log`,
    `PredictionModelRecalculator::syncDifficultyPriors()`: in the fit's transaction and after the batch's difficulty
    step, ~20 ms when nothing changed; the incremental handler fills them on insert). The Puzzle Picker reads
    `prior_log` from the copy - the difficulty row it joins anyway, no lookup of its own - while the other
    current-state readers and `PredictionReconstructor` build the prior from the sums and the estimate
    (`PriorContext`); equal to the last bit (`BrandPiecesPrior::fromSums()` on the same doubles, the estimate's own
    double), pinned by the Picker's parity test, `PredictionModelRecalculatorTest` and
    `ImagePredictionsSideBySideTest`. `blend_prior_log` has no reader yet: it is there for the Picker and the bulk
    readers once estimates are shown (Insights Phase 6), at no extra cost.
  - **Secret puzzles** (`hide_until` / `hide_image_until` in the future) have no prior of either kind, no estimate
    reaches them, and they are no training row of a brand prior (`StatisticalInputsSql::NOT_SECRET`, also in
    `imageEstimateJoins()`; `ImageEstimateSecretPuzzleCanaryTest`).
- **Drift** - the `drift` of the pace-history row the pace came from (own pair, or the 500-piece pair for a thin size;
  an interpolated/extrapolated baseline has none): the player's recent first tries ran this much faster or slower than
  their pace says. Research: the error of later solves 0.160 → 0.137.

### Windows (both kinds)

```
first try: sigma² = a × spread² + b / (k + 1) + size_term(group)
repeat:    sigma² = a_r × repeat_spread² + b_r
bounds     = centre × exp(q × sigma)      q = quantiles 10 / 25 / 75 / 90 % of the bucket
```

- `spread` = the pair's `spread` (first tries; none = the global 0.13), `repeat_spread` = the same formula over the
  residuals `ln(actual / predicted)` of the player's last 20 repeats with a stored personal prediction before the solve
  (`RepeatResiduals`; a repeat's centre - Holt - is the same in every model version, so all stored ones count).
- The bucket (`WindowBucket`): first try / repeat × consistency quartile of the spread × k bucket (0, 1-4, 5-19, 20+;
  first tries) × size group; a bucket with fewer than 200 samples falls back to the less specific ones (without the
  size group, the k bucket, the kind alone).
- a, b, the size terms, a_r, b_r (least squares on the clipped squared residuals, never negative), the quartile edges
  and the quantile table are fitted daily on the last 12 months; `PredictionModelParameters::defaults()` (the
  research's numbers) stand in before the first fit and for any part with too few samples - a size group's own term
  needs 200 first tries (`PredictionModelFitter::MINIMUM_SIZE_TERM_SAMPLES`, like a calibration bucket: a variance
  from n residuals is off by ~√(2/n) of itself, 10 % at 200), below that it keeps the default term and its samples
  count for a and b with that term taken off. 0-second times are no sample of any part. sigma ≥ 0.045.
- Asymmetric: the slow tail is longer (q90 ≈ +1.2 vs q10 ≈ −1.2, but q25 ≈ −0.6 vs q75 ≈ +0.6 around a centre that
  already carries the drift). The inner window is never wider than the outer one; bounds ≥ 1 s.
- Stored: `predicted_range_low/high_seconds` = the 50 % window, `predicted_range80_low/high_seconds` = the 80 % range.
  Rounding and wording are the display's (Insights stream 3c, "How windows are shown" below), never outward.

### The model's batch step and its daily fit (`PredictionModelRecalculator`)

The batch step runs in `recalculate-puzzle-intelligence` right after the difficulty, full runs only (not `--player` /
`--puzzle`); the fit is its own daily command, kept out of the 15-minute batch. Both replay the statistical model over every qualifying first attempt **as of its own moment** (`Model\PredictionEngine`
over `Model\FirstAttemptSet`, the in-memory first attempts the difficulty step loads anyway): the puzzle's difficulty
from the indices known strictly before the attempt (an index is known from its solve on; a solver's "first pace"
index only from that pace's row), the pace rows before it, the drift and spread of the attempts before it.

- Every batch run: drift and spread of every pace-history row with the stored fit (defaults and no priors before the
  first fit); only changed rows are written (`UPDATE ... FROM unnest`), compared with the values loaded with the pace
  timeline (`PaceTimelineLoader::all(withStoredStates: true)` - no second read of the table). The writes take the pace
  history writer's lock (`PlayerPaceHistoryWriter::underLock()`; the daily fit holds it until its commit), so the batch
  and the fit never UPDATE the same rows in two orders.
- Daily, `myspeedpuzzling:fit-prediction-model` (`FitPredictionModel`): the prior groups and shares (one transaction),
  then `Model\PredictionModelFitter` - τ, drift with that τ, the thin-size rules, the first-try and repeat windows -
  into `prediction_model_fit` (one JSON row per model version), then the drift and spread with the new fit. Read on
  the site through `PredictionModelParametersProvider::SQL` as a scalar subquery of a statement that runs anyway:
  **the upgrade costs no query** on any page. Run it once right after the deploy (until then: defaults).

Measured on a copy of the dev data (523k times, laptop, no debug, 512 MB container, steady state, two runs each,
2026-10-19): the step takes ~0.9 s; the whole batch 14.8 / 14.7 s against 13.5 / 13.4 s for main on the same copy
(+1.3 s: this step, the as-of pace of the derived metrics +0.4 s, the difficulty step +0.2 s with the prior copy's
sync), peak memory 362 MB (the run frees the allocator's caches between steps, `gc_mem_caches()`). The first run after
the deploy writes every row (~6.6 s). The daily fit takes ~4.4 s within 512 MB (~7-10 s the first time, when it
rewrites every row).

#### Memory of the daily fit (2026-10-27)

On production the fit runs as `docker compose run --rm --no-deps messenger-consumer php -d memory_limit=1G bin/console
myspeedpuzzling:fit-prediction-model` in a container killed at 512 MB resident, and the data grows every day. What it
holds is cut without changing a single output (the levers of the candidate's fit, below):

- every large statement through a server-side cursor (`CursorRows`, 5,000 rows a fetch): the pace history
  (`PaceTimelineLoader::all()`), the qualifying first attempts (`PlayerBaselineCalculator::streamQualifyingFirstAttemptsInPaceOrder()`,
  the batch's difficulty step too), the repeats (`RepeatHistory::load()`), the picture estimates - pdo_pgsql otherwise
  holds a whole result in the client library next to what is built from it; 20,000 rows a fetch left ~20 MB more
  resident (the freed rows fragment PHP's allocator);
- the attempts' ids as 16 bytes each in one string (`FirstAttemptSet::idAt()`, ~31 → ~5 MB), the stored drift and
  spread as packed records per pair (`PaceTimeline::storedStates()`, ~30 → ~7 MB);
- released once written or read: the finished priors after their write, the repeats after their window step (fitted
  first - it reads nothing else, PredictionModelFitter step 5), the priors and estimates before the drift's write;
  `gc_mem_caches()` after the attempts' load and the priors' write;
- each window calibration's errors kept once with their bucket (`Model\SampleBuckets`) instead of once per fallback
  key (four lists per first try).

PHP lists keep their power-of-two slack, but the slack is never written, so it is not resident: fixed-size arrays
(`SplFixedArray`) for the set's and the engine's columns took PHP's own peak from 290 to 217 MB and left the resident
peak where it was (265 vs 264 MB) - not done.

Peak resident memory on the production copy (2026-10-26, 306,796 qualifying first attempts, 249,322 pace rows),
`APP_ENV=prod`, `APP_DEBUG=0`, `memory_limit=1G`, no swap (`--memory-swap` = `--memory`), the same frozen clock;
VmHWM and the peak of RssAnon sampled every 50 ms (the part a cgroup cannot reclaim):

| job | before: VmHWM / RssAnon | after: VmHWM / RssAnon | time |
|---|---|---|---|
| daily fit, first run (29,969 drift rows written) | 348 / 314 MB | 267 / 232 MB | 15.4 / 15.6 s |
| daily fit, steady state (2 runs each, interleaved) | 386 / 351-352 MB | 265-268 / 231 MB | ~11 s both |
| batch: difficulty + prediction_model steps (VmHWM after them, 3 runs each) | 290-307 MB | 228-234 MB | 4.6-6.0 / 5.1-5.5 s (steady state) |

Times are a laptop shared with other work - within its noise; the large statements read through the cursor as fast as
buffered (qualifying first attempts 1.31-1.32 s vs 1.36-2.26 s, pace history 1.08-1.17 s vs 1.04-1.33 s).

Every output is the same to the bit: on the production copy (with 10 % of the stored drift moved and some prior rows
dropped / added first, so the fit writes) `prediction_model_fit`, `difficulty_prior_group`, `difficulty_prior_puzzle`,
`player_pace_history` and the batch's `puzzle_difficulty` compared by md5 of their full dumps between main and this
code; in the suite `ShownModelParityTest` (synthetic players, puzzles, estimates and repeats with every fitted part
fitted: the batch, the fit, the batch with that fit, and five players' predictions of every puzzle, against what main
recorded - `ShownModelParity.json`).

#### Memory of the 15-minute batch (2026-10-27)

`recalculate-puzzle-intelligence` runs every 15 minutes the same way (`docker compose run --rm --no-deps
messenger-consumer ...`, killed at 512 MB resident). Five of its steps held a whole large statement twice - in the
client library (pdo_pgsql buffers every result) and as one PHP array per row: the improvement ratios, derived metrics
and skills peaked at 407-429 MB, the ratings at ~350, the baselines at ~310 - far above the prediction model's ~230 MB,
and 80-100 MB from the kill. Cut without changing a single output, with the same levers as the daily fit's:

- every large statement through a server-side cursor (`CursorRows`): the baselines' qualifying first attempts, the
  improvement ratios' solves, the derived metrics' solves, the skills' two first-attempt statements, the ratings'
  first-attempt, best-time and per-player statements;
- computed while the rows stream by instead of kept: the derived metrics of a puzzle once its solves are complete
  (`DerivedMetricsCalculator` holds one puzzle's solves, then its five numbers), a player's improvement ratios once
  the stream is past the player and the global ratios' groups directly (`ImprovementRatioCalculator`, no transition
  arrays), the ratings' first-attempt pool deduplicated by the row order (no map per player);
- packed what is kept for a later loop: a player's qualifying first attempts per size (`PlayerBaselineCalculator`, 23
  bytes an attempt), a player's first attempts on the skill's comparison puzzles only (`PlayerSkillCalculator`, 28
  bytes), a player's 24-month solves of the rating (`MspRatingCalculator`, 83 bytes) - unpacked per player, in the
  same order;
- where the order is part of the result (a weighted median sums its weights in the given order), the statement says
  the order it always had: the window of the baselines' and the skills' first attempts sorts by player and puzzle,
  `ORDER BY player_id, puzzle_id` now pins it.

Each step's own resident peak is printed with `-v` (`PeakMemory::resetResidentPeak()` before each step: "5" to
`/proc/self/clear_refs` starts VmHWM over, the step's peak is VmHWM after it).

Each step's peak resident memory on the production copy (2026-10-26: 565,741 times, 6,662 puzzles with a difficulty,
314,879 rating entries; the copy has no player rows, so 12,048 were added with production's `is_private` /
`ranking_opted_out`), `APP_ENV=prod`, `APP_DEBUG=0`, `memory_limit=1G`, a 512 MB container without swap, the same
frozen clock; VmRSS sampled every 50 ms between step markers, four runs each (the first run writing everything, one
after the same moved / dropped rows and 300 new solves, two steady), old and new interleaved:

| step | before (main) | after |
|---|---|---|
| baselines | 297-321 MB | 99-101 MB |
| pace history | 94-95 MB | 92 MB |
| improvement ratios | 407-429 MB | 95-98 MB |
| difficulty | 231-232 MB | 228-229 MB |
| prediction model | 222-224 MB | 220-223 MB |
| derived metrics | 416-424 MB | 142 MB |
| skills | 417-423 MB | 134-137 MB |
| ratings | 343-352 MB | 145-155 MB |
| **whole batch (VmHWM)** | **428-429 MB** (RssAnon 391-399) | **228-229 MB** (RssAnon 198-199) |
| time (first / after moves / steady) | 30.2 / 22.7 / 19.7-20.7 s | 28.1 / 23.1 / 20.8-21.3 s |

The batch's peak is now the difficulty step's (the pace timeline and the first attempts, "Memory of the daily fit");
the in-process `-v` column (the true per-step VmHWM) is 0-6 MB above the 50 ms sampling. Times are within the
laptop's noise; the ratings
step reads its three statements through the cursor ~0.5 s slower in a steady run (4.5-5.6 vs 3.6-4.8 s).

Every output is the same to the bit: on two copies of the production copy (main's code on one, this code on the
other) every table the batch writes - `player_baseline`, `player_pace_history`, both improvement ratio tables,
`puzzle_difficulty` with its derived metrics, `player_skill`, `player_elo`, `player_rating_entry`,
`puzzle_rating_times`, `player_skill_history`, `player_rating_snapshot`, the prior tables, `prediction_model_fit` and
the insights generation - compared by md5 of its full dump (without the generated ids) after each of the four runs;
in the suite `InsightsBatchParityTest` (synthetic data with many solvers per puzzle, so every derived metric, skill and
rating is computed: two runs, the second after moved and dropped rows, against what main recorded -
`InsightsBatchParity.json`).

### Shared by every read path

`StatisticalInputsSql` is the one place of the live tables' inputs (`COLUMNS` + `JOINS`, hydrated into
`StatisticalPredictionInputs`): `GetPlayerPrediction` (one puzzle, latest pace rows by LATERAL), `GetPlayerPredictions`
(many, one DISTINCT ON relation) and the Puzzle Picker, whose pre-LIMIT filter mirrors the calculator's centre in SQL
(`centreSql()` - the same IEEE operations; pinned equal by `GetPuzzlePickerSuggestionsTest`, thin sizes and shrunk
difficulty included). `PredictionReconstructor` builds the same inputs as of the solve. The time verification
(`SingleTimeSuspicionCheck`, the scan) keeps using only predictions v2 would have made - on a rated puzzle and the
player's own pace (or a personal one): a shrunk, prior-only or 500-scaled first-try prediction is no expectation
there (`suspicious-time-review.md`).

### Accuracy (measured, the acceptance of Insights plan §3.6)

`myspeedpuzzling:evaluate-predictions --fit-before=YYYY-MM-DD [--until=] [--json]` fits everything on what was solved
before the date and measures every first attempt and repeat after it (read only, a few seconds and ~1 GB on the copy
of production). On the copy (fit before 2026-04-11, 83,981 first attempts and 47,985 repeats after it):

| | n | coverage | error (MAE ln) | median bias | 50 % hit / width | 80 % hit / width |
|---|---|---|---|---|---|---|
| first tries shown (k ≥ 1) | 70,900 | 84.4 % (v2 rule: 73 %) | 0.087 | −0.2 % | 50.8 % / 13.8 % | 80.2 % / 26.9 % |
| rated puzzles (k ≥ 5) | 62,445 | 74.4 % | 0.082 | −0.2 % | 51.0 % / 13.1 % | 80.3 % / 25.2 % |
| puzzles with 1-4 indices | 8,455 | 10.1 % | 0.123 | +0.1 % | 49.9 % / 19.0 % | 79.8 % / 38.0 % |
| prior only (k = 0, not shown) | 4,141 | 4.9 % | 0.186 | +1.5 % | 49.8 % / 30.9 % | 79.7 % / 62.1 % |
| repeats | 47,985 | - | 0.077 | +0.4 % | 50.2 % / 11.9 % | 79.7 % / 23.1 % |

Per consistency quartile (first tries shown) the 50 % window holds 50.8 / 51.1 / 50.9 / 50.6 % at a median width of
10.5 / 12.5 / 15.1 / 16.8 %. A later cut (fit before 2026-07-01, 36,522 first tries shown, 25,304 repeats): MAE 0.087,
bias −0.1 %, 50 % window 50.5 % / 13.7 % (quartiles 51.4 / 49.7 / 50.5 / 50.0 %), 80 % window 80.0 % / 26.9 %;
repeats 50.5 % / 11.8 %. Measured 2026-10-19 with the drift clipped at ±0.5. Thin sizes: 1000
pieces from the 500 pace always (α ≈ 1.43), ≤ 300 below 20 own first attempts (α ≈ 1.34); thin groups stay the
weakest (1000: MAE 0.129, bias −3 %; 1500+: 29 attempts). Before (v1/v2 as stored): first tries 29 % inside a 16 % range, repeats 76 % inside 30 %.

### Calibration monitor

`myspeedpuzzling:report-prediction-calibration [--days=90] [--min-samples=200]` (daily cron): per bucket of the stored
**live** side-by-side rows of the current model (`GetPredictionCalibration`: solo, not suspicious, not unboxed), how
often the actual time landed inside the 50 % and 80 % windows; a bucket (or the first-try / repeat total) with enough
samples more than 3 points from its target is a **warning** (Sentry): the nightly fit no longer matches what players do.

### Image and blend predictions (side by side, Insights 5d)

Every first try also gets two predictions from the puzzle's picture estimate, stored next to the statistical one and
never shown themselves (`solving_time_prediction`, `PredictorKind`; `TimePredictionCalculator::sideBySide()`):

| Predictor | Centre | Window |
|---|---|---|
| `statistical` (v3, shown until 2026-10-31) | pace × drift × difficulty shrunk toward brand × pieces | as above |
| `image` | pace × drift × exp(estimate) - the picture and the pieces alone, whatever the solves say | k = 0 bucket, puzzle term = the estimate's interval |
| `blend` | pace × drift × difficulty shrunk toward the estimate (`ImageEstimatePrior` first): the estimate alone at k = 0, fading with k, the solves' median from 5 indices on | like `statistical`; at k = 0 like `image` |

Only for a first try on a puzzle with an estimate of its current picture (repeats are personal predictions, which do
not use the difficulty); live from any current estimate, reconstructed **from out-of-fold estimates only**. Storage,
backfill and the as-of rule: [prediction-history.md](prediction-history.md) "Image and blend predictions". They feed
the estimates' evaluation and gates (`myspeedpuzzling:evaluate-image-estimates`, `ImageEstimateGate` -
[`docs/features/insights/image-estimate-gates.md`](../insights/image-estimate-gates.md)); Insights Phase 6 shows
estimates only where a gate passes.

Measured on a copy of the dev data (523k times, laptop, no debug, 2026-10-19) with a synthetic estimate for every
pictured puzzle (41,266): the daily fit 5.6 → 6.0 s (the estimates' read and the blend prior per puzzle), the 15-minute
batch unchanged (18.6 s - only the copy's sync compares one more column). The add-time path costs no statement: the
estimate rides on the statistical read (two LEFT JOINs) and the three side rows go in one INSERT.

### The candidate model (v4, v5 with the taste factor, v6, v7) - v7 shown since 2026-10-31

**As built in October, before the switch; since 2026-10-31 everything shown is built on v7** ("The shown model switch").

A second model computed next to the shown one (v3), to be launched as one `MODEL_VERSION` bump once Jan decides
(prediction model review 2026-10-26, proposals P1-P8 and data-mining F6/F8). **Nothing a player sees changes**: the
columns on `puzzle_solving_time`, `GetPlayerPrediction(s)`, the Picker, the recap and API v1 stay on v3;
`CandidateModelTest::testTheShownModelIgnoresEveryCandidateInput` and
`CandidatePredictionsSideBySideTest::testTheShownPredictionsAreTheSameWithAndWithoutTheCandidate` guard it. Its rows
are the `candidate` predictor of `solving_time_prediction`, model version `CandidatePredictionCalculator::MODEL_VERSION`
(7 since "Candidate v7", 6 since "Candidate v6", 5 with the taste factor, 4 before - "The taste factor (v5)") - first tries and repeats; storage and backfill: [prediction-history.md](prediction-history.md) "The candidate
model (v4)".

**First try** (`Model\CandidatePredictionCalculator::firstTry()`): the shown model's pace × e^drift (same
`baselineFor()`, same thin-size rules) × e^(posterior log difficulty) × e^(centre offset) [× e^(unboxed offset)]:

- **Index (P6).** Every difficulty index once more: ln(time ÷ pace) minus the solver's drift before the solve, clipped
  at ±1, with its own noise variance s² = a·spread² + c ÷ q + e₀ (+ a term for a pace that was not the solver's own
  direct one) - `Model\CandidateEngine`, fitted daily by non-negative least squares of each index's squared deviation
  from the mean of the puzzle's other indices (puzzles with 10+ indices). Prod copy 2026-10-27: a 0.43, c 0.087,
  e₀ 0.0013, indirect +0.020 (a 5-10-first-try solver's index is ~1.8× as noisy as a 50+ one's).
- **One posterior for every k (P6, P1).** (Σ w l + m ÷ v) ÷ (Σ w + 1 ÷ v), w = 1 ÷ s², variance 1 ÷ (Σ w + 1 ÷ v) -
  no switch to the median at 5 indices; the prior keeps its weight. Prior m: the image estimate
  (`ImageEstimatePrior`'s estimate), else the **puzzle-weighted brand × pieces prior (P8)** (`PuzzleWeightedBrandPrior`
  - every puzzle of the group counts once, fitted pseudo-count of puzzles; the shown one averages indices, so popular
  easy puzzles dominate it), else the average puzzle. Each prior type its own variance v (grid on first tries at puzzles
  with 0-9 indices; prod copy: image 0.015 ≈ τ 1-1.5 in index units, brand / none stay at their defaults - nearly
  every puzzle has an estimate).
- **Centre offsets (P3).** The median residual per size group × pace source × k bucket (× prior type at k = 0),
  **less the fit window's overall median** (a level shared by the whole window is a period effect: a plain median offset
  left +0.8 % bias out of period), shrunk (n ÷ (n + 200)); then the same per player experience (first tries before:
  < 10 / < 30 / < 100 / more) - new players come 4-5 % slower than predicted in both models.
- **Window.** sigma² = w₁·spread² + w₂·posterior variance + size term + pace-source term (interpolated, 500-scaled - P3)
  + experience term (< 10, < 30) + w₃·dispersion (F8: the puzzle's excess disagreement - the plain variance of its
  indices less their own noise, shrunk with (k - 1) ÷ (k - 1 + 10)), × a context scale (competition, unboxed - F6),
  then standardised-residual quantiles per consistency × k bucket × size group.
- **Unboxed first tries (F6).** Left out of indices and paces like before (the qualifying rule); predicted with a fitted
  offset (+11 %) and window scale (1.75), fitted on the unboxed first tries of the window (`Model\UnboxedFirstTries`).

#### The candidate's pace: the size curve (review "Size curve", 2026-10-27)

The shown model paces a first try from the player's own baseline at the piece count, an interpolation between their
direct baselines (with the between-player exponent), or - under a thin-size rule - their 500 pace × (s ÷ 500)^α. The
candidate replaces all three with one rule (`SizeCurve::pace()`, `CandidatePredictionCalculator::pace()`; switch
`size_curve`):

- **The curve.** Log time vs 500 as a piecewise-linear function of ln pieces through the knots 48 / 100 / 150 / 200 /
  300 / **500 = 0** / 750 / 1000 / 1500 / 2000 / 3000 / 5000, plus β × (ln pace500 - ln 4200 s) × min(ln(s ÷ 500), 0) (slow
  players are relatively quicker at small puzzles). Fitted daily (`Model\SizeCurveFitter`): every first try of the window
  paired with every direct pace row of the solver at another size before it, y = ln t - log difficulty - ln baseline -
  drift, robust (Huber 0.25, IRLS) with a ridge on the knot values' second differences. Prod copy: 100 pc -2.16, 300
  -0.67, 1000 +0.98, 1500 +1.64, β 0.10 (274k pairs).
- **Pooled level.** Every direct row r at another size gives θ_r = ln baseline_r + drift_r - F(s_r) with variance
  1.57 × spread_r² ÷ min(q_r, 50) + τ² × ln(s_r ÷ 500)² + 1e-4; precision-pooled, + F(s) = the prior for the target size
  with variance V_θ + τ² × ln(s ÷ 500)² (personal deviations grow with the distance and do not carry across 500).
- **Own evidence** at the size updates it by precision: the own direct row (variance 1.57 × spread² ÷ min(q, 50)), else
  the player's 1-4 first tries there (mean of ln t - the puzzle's log difficulty, variance σ₁² ÷ n). Each source keeps
  its own drift. τ², σ₁² by grid **on held-out players**: one fold in five (`SizeCurveFitter::foldOf()`, by player id)
  is left out of a first regression and the grid is scored on it with that curve; the curve itself is then fitted on
  everybody (τ², σ₁² do not enter the regression). Prod copy: 0.005 / 0.03 on both splits (the in-sample grid had
  picked 0.003 / 0.015 - over-confident; held-out error 0.0914 June, 0.0941 April).
- **When the window cannot identify a curve** (fewer than 2,000 pairs, or a singular system - a knot or the speed term
  without pairs the ridge cannot carry: `NotIdentifiable`, never a silent zero coefficient) the fit keeps the curve the
  candidate has (its last fit's; the review's on a first fit) and says so in the summary (`size_curve_kept`).
- **What it rests on** (`pace_source`): `pooled` (other sizes only), `pooled_few` (+ own 1-4), `pooled_own` (+ own
  row), `own` (an own row and no other size - today's own pace). The window gets the pace's posterior variance
  (weight fitted with the other terms) and quantile keys per pooled kind × distance band from 500.
- **The own first tries' difficulty** is the puzzle's candidate difficulty **as of the fit's / evaluation's cut-off**
  (honest), live and in reconstructions the current one (known at prediction time; a documented approximation for
  reconstructions, like the priors' sums - the size-curve review measured as-of and current alike).

Measured (`--candidate` vs `--candidate-off=size_curve`, same rows; fit < 2026-06-01 / < 2026-04-01; τ², σ₁² on
held-out players):

| group | n (June) | shown v3 | candidate without the curve | **with the curve** |
|---|---|---|---|---|
| all first tries | 68,240 | 0.0928 | 0.0884 (−4.8 %) | **0.0872 (−6.0 %)**; April: 0.0927 → 0.0885 → **0.0871 (−6.0 %)** |
| shown pace interpolated | 564 | 0.1708 (hits 39/67) | 0.1677 | **0.1380 (−19.2 %)**, 40.6/72.2; April −22.1 % |
| shown pace 500-scaled | 11,888 | 0.1259 | 0.1179 | **0.1131 (−10.1 %)** |
| 1-2 own first tries at the size | 2,676 | 0.1330 | 0.1300 | **0.1210 (−9.0 %)** |
| 3-4 own first tries at the size | 1,898 | 0.1250 | 0.1190 | **0.1071 (−14.3 %)** |
| never solved the size | 1,788 | 0.1428 (46.5/77.9) | 0.1386 | **0.1363 (−4.6 %)**, 53.0/83.7 |
| 50+ own first tries | 36,605 | 0.0765 | 0.0728 | 0.0728 (unchanged) |
| 1000 pieces | 3,410 | 0.1429 | 0.1236 | **0.1191 (−16.7 %)** |
| 1500+ pieces | 68 | 0.2192 | 0.2003 | **0.1582 (−27.8 %)** |
| odd sizes | 390 | 0.1405 | 0.1362 | **0.1116 (−20.6 %)** |
| ≤ 300 pieces | 11,342 | 0.1160 | 0.1118 | **0.1071 (−7.7 %)** |
| k = 1-2 | 4,758 | 0.1328 | 0.1212 | **0.1166 (−12.2 %)** |

The held-out grid cost 0.0001 overall against the in-sample one it replaced (0.0871 → 0.0872 June, April unchanged)
and up to 1.4 points in the interpolated group - the price of a variance not fitted on the rows it is scored on.

Known losses (both splits): a never-solved size at |ln(s ÷ 500)| 0.75-1.2 (402 / 573 rows) +3.6 % / +3.1 % against the
candidate without the curve (still better than v3; biased −4.9 %); players new to 500 with 1-4 first tries there (214 /
296 rows) hit 35 / 67 (36 / 67) instead of 43 / 72; players with < 10 first tries hit 48 / 77 instead of 52 / 82.

Cost: the candidate fit with the curve takes 42 s on the copy (the curve ~10 s, pacing the samples with it ~3 s) at
**~360 MB resident** (358-363 over runs; without the curve 334 MB). The curve step reads the attempt set and the drift
states only: the puzzles' priors for its own first tries come from two small maps taken while sampling, so the prior
lookup and the image estimates are released before it; its pairs are three fixed-size columns, and the samples are
re-paced in place. Live, the curve's two columns ride on the candidate's own statement; the own-first-tries subquery
runs only for a player without a pace row at the puzzle's size (the only case the curve reads it) and reads at most 5.

**Repeat** (`repeatWindow()`): the shown centre (Holt / ratio) × e^(gap offset), the window with a variance term and
quantiles per gap bucket since the last solve (P4: < 30 d, 1-3 m, 3-12 m, > 12 m).

**Measured** (`evaluate-predictions --fit-before=2026-06-01 --candidate` on a read-only copy of production taken
2026-10-27; everything fitted before the cut, every first try after it predicted as of its moment, the same 68,240
rows for all three; error = mean |ln(actual ÷ predicted)|, "blend" = v3 shrunk toward the out-of-fold image estimate):

| group | n | shown v3 | blend v3 | candidate | 50 / 80 % hits shown → candidate |
|---|---|---|---|---|---|
| all first tries | 68,240 | 0.0928 | 0.0903 (−2.6 %) | **0.0884 (−4.8 %)** | 50.6 / 80.1 → 50.3 / 79.9 |
| k = 0 (not shown today) | 3,737 | 0.1845 | 0.1508 | 0.1497 (−18.9 %) | 50.4 / 80.5 → 51.9 / 83.2 |
| k = 1-2 | 4,758 | 0.1328 | 0.1259 | 0.1212 (−8.7 %) | 50.8 / 80.3 → 50.3 / 79.8 |
| k = 3-4 | 2,954 | 0.1079 | 0.1048 | 0.1017 (−5.8 %) | 48.8 / 79.5 → 48.0 / 77.7 |
| k = 5-9 | 4,874 | 0.0990 | 0.0990 | 0.0940 (−5.1 %) | 51.6 / 79.9 → 50.0 / 80.2 |
| k = 10-19 | 5,940 | 0.0890 | 0.0890 | 0.0862 (−3.1 %) | 51.0 / 79.1 → 49.3 / 78.1 |
| k = 20+ | 45,977 | 0.0801 | 0.0801 | 0.0788 (−1.6 %) | 50.5 / 80.2 → 50.4 / 79.9 |
| 1000 pieces | 3,410 | 0.1429 (bias −2.3 %) | 0.1317 | 0.1236 (−13.5 %, bias +0.9 %) | 52.0 / 81.9 → 52.1 / 80.8 |
| pace interpolated | 564 | 0.1708 | 0.1643 | 0.1677 (−1.8 %) | 39.2 / 66.8 → 47.3 / 75.9 |
| pace 500-scaled | 11,888 | 0.1259 | 0.1208 | 0.1179 (−6.4 %) | 48.7 / 78.4 → 50.0 / 80.5 |
| players with 0-9 first tries | 2,304 | 0.1395 (bias +4.8 %) | 0.1386 | 0.1317 (−5.6 %, bias +0.9 %) | 38.5 / 65.4 → 52.2 / 82.2 |
| players with 300+ first tries | 11,278 | 0.0828 | 0.0801 | 0.0774 (−6.5 %) | 54.3 / 83.6 → 52.9 / 82.3 |
| competition | 3,721 | 0.0760 | 0.0755 | 0.0723 (−4.9 %) | 53.5 / 82.6 → 51.0 / 78.7 |
| dispersion ≥ 0.02 (k ≥ 5) | 419 | 0.1412 | 0.1412 | 0.1452 (**+2.9 %**) | 34.6 / 59.3 → 53.7 / 82.1 |
| unboxed first tries | 1,401 | 0.1582 (bias +10.5 %) | - | 0.1307 (−17.4 %, bias −0.4 %) | 31.7 / 58.0 → 49.1 / 77.2 |
| repeats > 12 months | 3,370 | 0.0996 | - | 0.0995 | 39.0 / 67.8 → 49.9 / 77.8 |
| repeats 3-12 months | 9,748 | 0.0812 | - | 0.0808 | 47.1 / 76.9 → 50.7 / 80.5 |
| all repeats | 42,728 | 0.0771 | - | 0.0768 (−0.3 %) | 50.1 / 79.8 → 50.2 / 79.9 |

A second split (fit before 2026-04-01, 97,101 first tries) agrees: 0.0927 → 0.0885 (−4.6 %), k = 0 −18.1 %, 1-2 −8.2 %,
3-4 −5.3 %, 5-9 −5.0 %, 10-19 −3.4 %, 20+ −1.6 %, unboxed −21 %. The one loss: puzzles players disagree about most
(dispersion ≥ 0.02, 0.6 % of first tries) - the weighted mean follows their slow outliers where the shown median does
not; their windows go from 35 / 59 to 54 / 82.

**Each part kept only if the time split confirmed it** (`--ablation`: the candidate refitted without one part at a time,
the same rows; MAE fit < 2026-06-01 / < 2026-04-01, all parts 0.0883 / 0.0885):

| part (review) | without it | kept |
|---|---|---|
| drift-adjusted index (P6) | 0.0889 / 0.0890 | yes |
| precision weights (P6) | 0.0889 / 0.0891 | yes |
| one posterior for every k (P6) | 0.0894 / 0.0895 | yes (k = 5-9: 0.0987 → 0.0939) |
| image estimate as the prior (P1) | 0.0905 / 0.0906 | yes |
| a variance per prior type (P1) | 0.0884 / 0.0885 | yes (nearly every puzzle has an estimate - little to separate) |
| relative centre offsets + experience (P3) | 0.0888 / 0.0889 | yes |
| puzzle-weighted brand prior (P8) | k = 0: 0.1499 / 0.1528 vs 0.1496 / 0.1525 | yes |
| first-try hygiene as index weights (P5) | 0.0884 / 0.0885 | **no** - no gain on either split |
| comment as an index outlier weight (F6) | 0.0884 / 0.0885 | **no** - no gain on either split |
| prior type in the window keys (F4) | k = 0 image hits 51.7 / 82.9 vs 51.5 / 82.8 | **no** - no change |
| pace-source window terms (P3) | interpolated 42.2 / 69.0, 500-scaled 48.4 / 78.6 | yes (→ 47.3 / 75.9, 50.0 / 80.5) |
| dispersion term (F8) | top bucket 34.4 / 58.9, 0.008-0.02 41.1 / 68.8 | yes (→ 53.7 / 82.1, 51.5 / 80.6) |
| competition window scale (F6) | 52.9 / 80.6 | yes (→ 51.0 / 78.7, ~8 % narrower) |
| unboxed offset + scale (F6) | 29.6 / 54.5, MAE 0.1605 | yes (→ 49.1 / 77.2, 0.1307) |
| repeat gap (P4) | > 12 m 39.0 / 67.8 | yes (→ 49.9 / 77.8) |

`CandidateFeatures::NOT_KEPT` lists the parts left off; `--candidate-off=…` and `--ablation` still measure them. Not
built (measured elsewhere or left for later): the k = 0 dispersion from the picture's look-alike numbers (F8 - traits
are not on the prediction's statements). The taste factor (P7) and the per-player event offset (data-mining F7) came
with v5 - "The taste factor (v5)" below.

**Isolation and cost.** Nothing of the candidate runs inside the shown model's jobs: `fit-prediction-model` and the
15-minute batch are exactly main's. The candidate has two commands of its own (`CandidateModelRecalculator`), each its
own process and transaction - `myspeedpuzzling:fit-candidate-prediction-model` (daily, after the shown fit: reads its
committed drift and tau) and `myspeedpuzzling:refresh-candidate-prediction-evidence` (every 15 minutes, after the
batch) - so a failing or killed candidate costs only the candidate's own rows. The add-time row is its own statement in
its own savepoint, after the shown predictions, and only while `PREDICTION_CANDIDATE_ROWS=1` (prediction-history.md).

Peak resident memory (VmHWM) on the production copy (306,796 qualifying first attempts), production settings
(`APP_ENV=prod`, `memory_limit=1G`; the container's limit is 512 MB):

| job | peak resident | time |
|---|---|---|
| shown fit alone (`fit-prediction-model`) | 434 MB; since 2026-10-27 265-268 MB (`APP_DEBUG=0`, "Memory of the daily fit") | 18 s; ~11-16 s |
| candidate fit (`fit-candidate-prediction-model`) | 334 MB | 32 s |
| candidate fit with the size curve (below) | ~360 MB | 42 s |
| candidate fit v5 with the taste factor (below, `APP_DEBUG=0`) | 273-333 MB (at the size curve) | + 36-83 s (loaded laptop) |
| candidate evidence refresh (every 15 min) | 312 MB | 14 s |
| 15-minute batch | +0 (the candidate is not in it) | - |

The candidate fit got there (from 437 MB when it ran inside the shown fit) by releasing what no later step reads
(`CandidateModelFitter::begin()` / `sample()` / `fitNoise()` / `addEvidence()` / `finish()`; the recalculator drops
the shown as-of difficulty, the priors and the image estimates after the samples - `PredictionEngine::releaseAsOfDifficulty()`
- and the attempt set and engines after the evidence; the window, unboxed and repeat steps run on the samples alone at
~120 MB), by reading the two 300k-row statements through a cursor (`CursorRows`: pdo_pgsql otherwise holds the whole
result in the client library next to the arrays built from it) with the attempt flags merged positionally (no id
map), and by fixed-size columns for the samples and the evidence (`SplFixedArray`). The fitted parameters, the evidence
and the brand priors are identical to the single-process version (compared on the copy). The fit's summary records
`memory_*` and `resident_peak_*` per step. (The candidate's numbers above were measured before the shown fit's memory work, which the candidate shares: its
attempt ids are packed, `CursorRows` fetches 5,000 rows instead of 20,000.)

#### The taste factor (v5, 2026-10-27)

Every puzzle is different and every player's taste is different (Jan): some players are relatively quicker at photos,
others at cartoons or at 1000 pieces than their pace and the puzzle's difficulty say. The candidate's model version 5
(`CandidatePredictionCalculator::MODEL_VERSION`) is v4 plus a term per player × puzzle on the log centre (switch
`taste`; prediction model review P7, time-model report §4):

    ln t += b_i + u_i · W x_j   (+ c_i at an event, switch competition_player)

- **x_j** (`TasteModel::features()`): the puzzle's 16 picture factors (`puzzle_difficulty_estimate.picture_factors`, a
  frozen PCA of the current picture's SigLIP 2 crop vector - unsupervised, no solve went into them; zeros without them
  or from another basis version than W was fitted on), its kind (box, assembled) and its size group (≤ 300, 1000, other
  than 500). It exists for a brand-new puzzle.
- **W** (rank 4 × 21): fitted once a day in the candidate's fit (`Model\TasteFitter`, after the centre offsets) on every
  player's residual against the candidate's centre without the taste (clipped at ±1) - by alternating ridge regressions
  over per-player sufficient statistics (so an iteration costs per player, not per first try; ridge 10 on W). The
  players' data never leaves the server.
- **[b_i, u_i]** = A⁻¹ g, closed form (`Value\TasteState`): A = diag(λ_b, λ_u, …) + Σ v vᵀ, g = Σ v r over the
  player's own first tries **before** the predicted one, v = [1, W x]; λ_b = 30 (the intercept), λ_u from {30, 100, 300}
  by a held-out time split inside the fit window (W on its oldest 75 %, each λ scored on the newest 25 % as of every
  first try - how it is served; prod copy: 100 on both splits). Nothing known = every term 0; a few first tries move it
  little.
- **c_i** (data-mining F7, reliability 0.51): the player's residuals at events less their taste term, shrunk:
  Σ ÷ (n + 10).
- **Window**: + w × vᵀ A⁻¹ v (the term's own uncertainty; w fitted with the other variance terms, prod copy 0.045). The
  window's calibration reads every first try's term from a W fitted **without that player** (two folds by player): with
  the W that saw the row, the window came out ~1 point too narrow after the cut (50 % hits 48.8 → 49.4 with the
  cross-fitted terms, v4 49.7).

**As of, stored** (`candidate_player_taste`, entity `CandidatePlayerTaste`): the daily fit writes every player's state
(A, g, the event sums - jsonb) after each of their first tries of the fit window, keyed by player + the first try's
moment (solve, then tracking - the models' as-of order); the table is rewritten with every fit (W changes daily). Live
(`GetCandidatePrediction`, the candidate's own statement - `StatisticalInputsSql::CANDIDATE_TASTE_COLUMNS`): the
player's latest state (one primary-key index step) and the picture's factors - **no extra statement**, and nothing on
any shown statement (`CandidateModelTest::testTheShownModelIgnoresEveryCandidateInput` pins it). Reconstructed
(`PredictionReconstructor`, in the candidate's own try/catch pass): the latest state valid strictly before the solve -
one statement for the player's states, one for the target puzzles' factors
(`CandidatePredictionsSideBySideTest::testTheTasteMovesLiveAndReconstructedPredictionsAlike`). A first try added after
the last fit joins the player's state with the next daily fit (live lags ≤ 1 day; as-of honest). Serving cost: one
5 × 5 Cholesky and a dot product - microseconds.

**Measured** (`evaluate-predictions --fit-before=… --candidate`, the same rows; v4 = `--candidate-off=taste,competition_player`
on the same code; the evaluation moves every player's state on with each first try after the cut in time order, as the
daily fits would; read-only production copy of 2026-10-27, picture factors of 43,378 pictures):

| group | n (June) | v3 shown | v4 candidate | **v5 candidate** | v4 → v5 | 50 / 80 % hits v4 → v5 |
|---|---|---|---|---|---|---|
| all first tries | 68,240 | 0.0928 | 0.0872 | **0.0846** | **−3.0 %** | 49.7 / 79.4 → 49.4 / 79.3 |
| players with 0-9 first tries | 2,304 | 0.1395 | 0.1323 | 0.1306 | −1.3 % | 45.5 / 73.6 → 46.1 / 76.3 |
| 10-29 | 9,418 | 0.1161 | 0.1084 | 0.1063 | −1.9 % | 49.9 / 79.8 → 50.4 / 80.4 |
| 30-99 | 20,971 | 0.0952 | 0.0902 | 0.0875 | −3.0 % | 47.6 / 77.4 → 48.4 / 78.1 |
| 100-299 | 24,269 | 0.0819 | 0.0770 | 0.0743 | −3.5 % | 50.5 / 80.3 → 49.5 / 79.6 |
| 300+ | 11,278 | 0.0828 | 0.0766 | 0.0736 | −3.9 % | 52.7 / 81.9 → 50.8 / 80.4 |
| k = 0 (picture only) | 3,737 | 0.1845 | 0.1441 | 0.1420 | −1.5 % | 52.8 / 83.3 → 52.6 / 84.1 |
| k = 1-2 | 4,758 | 0.1328 | 0.1166 | 0.1143 | −2.0 % | 50.5 / 81.3 → 51.1 / 81.3 |
| k = 3-4 | 2,954 | 0.1079 | 0.0976 | 0.0966 | −1.0 % | 49.0 / 78.7 → 47.6 / 78.3 |
| k = 5-9 | 4,874 | 0.0990 | 0.0921 | 0.0905 | −1.7 % | 49.2 / 79.2 → 49.0 / 79.1 |
| k = 10-19 | 5,940 | 0.0890 | 0.0852 | 0.0823 | −3.4 % | 49.7 / 78.0 → 49.2 / 78.0 |
| k = 20+ | 45,977 | 0.0801 | 0.0786 | 0.0757 | −3.7 % | 49.4 / 79.1 → 49.1 / 78.9 |
| 500 pieces | 53,030 | 0.0841 | 0.0806 | 0.0777 | −3.6 % | 49.8 / 79.3 → 49.5 / 79.2 |
| 1000 pieces | 3,410 | 0.1429 | 0.1191 | 0.1158 | −2.8 % | 51.3 / 81.6 → 51.9 / 82.1 |
| ≤ 300 pieces | 11,342 | 0.1160 | 0.1071 | 0.1062 | −0.8 % | 48.5 / 79.1 → 47.9 / 78.8 |
| at an event | 4,111 | 0.0759 | 0.0719 | 0.0673 | −6.4 % | 50.0 / 78.5 → 51.3 / 79.6 |

The second split (fit before 2026-04-01, 97,101 first tries) agrees: 0.0871 → 0.0845 (**−3.0 %**), 0-9 first tries
−1.1 %, 10-29 −2.3 %, 30-99 −2.8 %, 100-299 −3.8 %, 300+ −3.3 %, k = 0 −1.6 %, at an event −5.2 %; hits 49.8 / 79.3 →
49.5 / 79.5. **No experience bucket, k bucket or size group got worse on either split** (the review's bar: ≥ 1.5 %
overall, ≥ 3 % for 100+ first tries). Unboxed first tries: MAE unchanged, hits 50.2 / 77.9 → 51.4 / 79.5 (June),
49.5 / 78.3 → 48.1 / 75.9 (April - their state is read from the served W, not cross-fitted; 2,628 rows).

What the gain is made of (an offline prototype on the same as-of residuals of v4, June split): the player's intercept
alone −1.0 %, the picture factors alone −2.1 %, both in one rank-4 factor −2.5 %, with the kind and size and a separate
intercept (λ_b 30) −2.6 %, the ridge λ_u = 100 instead of 30 −3.2 % (April the same: −3.2 %); rank 8 or a weaker
ridge over-fitted (−1.2 to −1.9 %), λ_u 300 or 1000 shrank the gain away.
The event offset (switch `competition_player`, `--candidate-off=competition_player`): at events 0.0693 → 0.0673
(−2.9 %) June, 0.0697 → 0.0680 (−2.4 %) April, overall −0.1 / −0.2 %, no group worse by more than 0.0001 - kept.

Cost: the taste step of the daily fit took 36-83 s on the copy (3 grid fits on the inner split, the full window warm
started, 2 cross-fit folds; 160k first tries of 4,650 players; measured on a laptop shared with other jobs, load 15-40 -
the whole fit 197 s there, v4's was 42 s on a quiet machine) and **does not raise the fit's peak** - production settings
(`APP_DEBUG=0`, `memory_limit=1G`): peak resident 273 / 333 MB in two runs, both reached at the size curve; after the
taste step 155 MB in use (+25 MB: the pictures' factors, the rows, the fit). `candidate_player_taste` holds one row per first try of the fit window
(~160k rows, ~25 MB), rewritten in chunks of 5,000 in the fit's transaction. The 15-minute evidence refresh and the
batch are untouched. (Measured with `APP_DEBUG=1` the step looked 180 MB heavier - the debug query logger keeps the
inserts' parameters; production runs without debug.)

#### Candidate v6 (2026-10-27)

Model version 6 (`CandidatePredictionCalculator::MODEL_VERSION`) = v5 + three parts, each a switch of
`CandidateFeatures` and kept only because both time splits confirmed it; one proposal measured and left out.

- **The image prior's own variance** (switch `image_interval`, time-model review F1 re-tested on the 1.2.1 estimates):
  v = v_image × (the estimate's variance from its 80 % interval ÷ the window's median one)^0.5
  (`CandidateModelParameters::imagePriorVariance()`, v_image by the existing grid, the reference stored with the fit as
  `image_interval_reference`). An estimate the pipeline is less sure about gives way to the puzzle's first indices
  sooner and widens its k = 0 window. The exponent is fixed at 0.5 (`CandidateModelFitter::IMAGE_INTERVAL_EXPONENT`):
  the one the window picks (0.75 June, 1.0 April) made 1500+ pieces 0.5-1.1 % worse on June, 0.5 improved every k, size
  and experience group on both splits. The 50 % interval (p25/p75) measured the same as the 80 % one.
- **The k = 0 picture term** (switch `picture_dispersion`, data-mining F8): how alike the picture's pieces look -
  `Value\PictureLookalikes`: `traits` pieceLevel.real pieceLookalikeShare / pieceDistinctiveness, log colorRegions,
  `piece_scale` real nnShareBelow006 / logCandidates006 of the current picture - predicts where players will disagree
  before anybody solved the puzzle. `Value\PictureDispersionModel`: a ridge regression (standardised numbers, ridge 100)
  of the window's squared error less its other fitted terms over first tries at puzzles with 0-9 indices, centred on
  the median puzzle, then its weight with the other terms (`CandidateModelFitter::fitPictureDispersion()`); a signed
  variance term of a first try at k = 0 only (from the first index the puzzle's own dispersion speaks). Offline the
  numbers rank the measured disagreement weakly (Spearman 0.17), the `traits` numbers alone gave ~90 % of the k = 0 gain of
  the five together, `piece_scale` alone ~80 %; only k = 0 (with (1 - λ_k) for k = 1-4 the k = 1-4 windows got worse). The centre never moves.
- **The unboxed window as a variance of its own** (switch `unboxed_variance`): σ² + u instead of σ² × a scale (v4/v5:
  1.5-1.75), u by a grid against the window's unboxed first tries predicted by the real path. The unboxed noise does not
  grow with the boxed window: v5 covered 93 / 88 % of the k = 0 unboxed first tries in the 80 % window and 76 / 72 % at
  k = 20+ (June / April).

Measured (`evaluate-predictions --fit-before=… --candidate` on the read-only production copy of 2026-10-27 with the
production estimates 1.2.1 and the `traits` / `piece_scale` analyses of every current picture; every first try the
candidate predicts after the cut - 74,079 June, 105,724 April -, each row v5 and v6 on the same code; IS80 = the 80 %
window's interval score (width + 10 × the miss outside it, lower = better - a sharper window at the same coverage):

| group | n (June) | MAE v5 → v6 June | April | IS80 v5 → v6 June | April |
|---|---|---|---|---|---|
| all first tries | 74,079 | 0.08951 → 0.08940 (−0.12 %) | −0.11 % | 0.4192 → 0.4170 (−0.55 %) | −0.48 % |
| k = 0 (picture only) | 5,511 | 0.15500 → 0.15501 (centre unchanged) | 0.00 % | 0.7526 → 0.7346 (**−2.4 %**) | **−2.2 %** |
| k = 1-2 | 5,148 | 0.11615 → 0.11533 (**−0.71 %**) | −0.59 % | −1.2 % | −0.9 % |
| k = 3-4 | 3,179 | −0.17 % | −0.29 % | −0.6 % | −0.6 % |
| k = 5-9 | 5,206 | −0.36 % | −0.28 % | −0.6 % | −0.6 % |
| k = 10-19 / 20+ | 6,235 / 48,800 | −0.12 / −0.02 % | −0.10 / −0.02 % | −0.1 / −0.05 % | −0.2 / −0.05 % |
| players with 0-9 / 10-29 / 30-99 / 100-299 / 300+ first tries | | −0.02 / −0.14 / −0.13 / −0.15 / −0.11 % | −0.03 / −0.13 / −0.12 / −0.13 / −0.11 % | −0.3 / −0.5 / −0.6 / −0.6 / −0.7 % | −0.3 / −0.5 / −0.5 / −0.5 / −0.6 % |
| ≤ 300 / 500 / 1000 pieces | | −0.19 / −0.04 / −0.04 % | −0.16 / −0.04 / −0.10 % | −0.8 / −0.2 / −1.4 % | −0.7 / −0.2 / −1.2 % |
| odd sizes | 989 | −2.27 % | −1.61 % | −5.4 % | −3.8 % |
| 1500+ pieces | 173 | −0.17 % | −0.67 % | **+1.4 %** | −0.2 % |
| k = 0 box / assembled / flat pictures | | | | −2.6 / −3.0 / −2.0 % | −2.3 / −2.3 / −2.1 % |

No k, size or experience group got a worse MAE on either split; the one worse window is 1500+ pieces on June (173 rows,
its windows wider - 78.0 → 82.1 % in the 80 % window). Hits stay at 49.4 / 79.3 % overall on both splits. The parts
alone (v6 without the part → v6): the image interval MAE −0.12 / −0.11 %, k = 1-2 −0.71 / −0.59 %, IS80 −0.31 /
−0.28 % (k = 0 −0.8 %); the picture term MAE ±0 (window only), IS80 −0.18 / −0.17 %, k = 0 −1.2 / −1.1 %, every group's
IS80 better on both splits. The evaluator's own table (the 68,240 / 97,101 first tries all three models predict):
0.0840 → 0.0839 June, 0.0841 → 0.0840 April.

Unboxed first tries (1,401 June / 2,628 April after the cut): MAE 0.1263 → 0.1260 / 0.1206 → 0.1204, 80 % hits
80.0 → 79.7 / 75.6 → 75.9; the mean miss of the 80 % window over the k buckets 4.6 → 2.8 / 7.6 → 5.6 points (50 %:
6.0 → 3.0 / 5.7 → 3.9) - k = 0 93.1 → 89.6 / 87.8 → 85.2, k = 20+ 76.2 → 78.5 / 71.9 → 74.2. The April split's
75.6 % (the v5 TODO) is **not** the served W: calibrating the unboxed window on cross-fitted taste states (a W fitted
without the player, like the window's first tries) picked the same grid value on both splits and changed nothing - so
it was left out. In the April window the unboxed first tries hit 80.1 % in-sample; after the cut 75.9 % - the unboxed
first tries after April 2026 (twice as many as the window's 1,320) scatter more than the window's did.

**Measured and left out - robust index weights** (the v4 known loss: puzzles players disagree about most, 0.6 % of
first tries, the weighted mean 2.9 % worse than the shown median). A Huber weight (c = 2.5 noise s.d.) on each index's
distance from the as-of posterior, iterated: overall −0.06 / −0.04 %, the high-dispersion group −2.4 / −2.1 % - but
odd sizes +0.24 % on June, and it needs a re-weighting over all the puzzle's indices at every as-of moment (O(k²) in
the fit, not a sum the stored evidence can carry). The causal variant that can be stored (each index weighed once
against the posterior before it) did worse: at best −0.03 % overall (c = 3), odd sizes +0.6-1.7 % for c = 2-3.

Cost: no statement more anywhere. Live, the look-alike numbers ride on the candidate's own statement (two unique-index
steps on `puzzle_image_analysis`, `PictureLookalikes::JOINS`); reconstructed, on the targets' picture lookup the taste
factor already makes (`PictureFactorsLookup`); the shown statements carry none of it (the guard test). The daily fit
(production settings, `APP_DEBUG=0`, `memory_limit=1G`, on main's packed attempt set - "Memory of the daily fit"):
**peak resident 307-314 MB** (337 before the packed set; v5: 273-333), reached at the taste step, 73-76 s on the copy - the
fitted v6 parameters identical with and without the packed set; the picture term ~0.1 s of the window step, the unboxed grid 1.6 s.

#### Candidate v7 (2026-10-27): the difficulty-adjusted pace and the player's difficulty slope

Model version 7 (`CandidatePredictionCalculator::MODEL_VERSION`) = v6 + two parts, each a switch of `CandidateFeatures`
and kept because both time splits confirmed it (prediction model review F7 / P9 and data-mining F7).

**Why.** The pace is the decay-weighted median of a player's **raw** seconds (Step 1), so it carries the difficulty of
the puzzles they picked: a player who picks harder puzzles gets a slower pace and, multiplied by the puzzle's
difficulty, a prediction that is too slow - and the puzzles such players solve look easier than they are (their
indices are divided by an inflated pace). On v6 the players' bias still ran from +2.8 % (the tenth who pick the easiest
puzzles: slower than predicted) to -1.5 / -1.8 % (the tenth who pick the hardest). The shown drift had taken part of it
already: its residuals against the raw pace carry the selection, shrunk by n ÷ (n + 5) - so a pace corrected for the
selection must not keep that drift, or the selection is taken back twice.

- **The adjusted pace** (switch `adjusted_pace`, `Model\AdjustedPace`): per pace row (a pair's first try from the 5th
  on, like `player_pace_history`) the weighted median of ln seconds - the puzzle's log difficulty over the pair's first
  tries so far, with the baseline's weights (3-month plateau, 13.5-month half-life, ages to that first try), and the
  drift once more against it (`TimePredictionCalculator::drift()` over the residuals ln t - adjusted pace before -
  difficulty). One number per row, the **offset** = (ln adjusted pace + its drift) - (ln raw median + the shown drift)
  (the raw median with the same weights, so their rounding cancels), which the candidate adds wherever it reads a
  solver's pace and drift: the size curve's pace rows (`CandidateEngine::paceRowsAt()`) and every difficulty index
  (`CandidateEngine::solverInputs()` - an index from a pace of the solver's other sizes or their first pace takes the
  mean offset of their rows at the moment the index is known from).
- **Jointly with the puzzles' difficulty** (`CandidateModelFitter::adjustPace()`): every puzzle's candidate posterior as
  known at the end of the window (`difficultyWithoutOwnIndex()`: its indices known before that moment **less the
  player's own index** - a player's own time must not move their own pace twice - and its prior), the paces from it,
  the indices again with the offsets: `ADJUSTED_PACE_ITERATIONS` = 2 rounds of this alternating fixed point; then the
  window's evidence once more from the adjusted indices. The puzzle side of the fixed point measured nothing on its own
  (1 / 2 / 3 rounds -3.92 / -3.93 / -3.81 % June; 2 the best on April, -3.74 vs -3.64 %) - the gain is the players' side.
- **The player's difficulty slope** (switch `player_slope`, `TasteState::slopeTerm()`): γ (d - the player's mean d),
  γ = Σ (d - mean) s ÷ (Σ (d - mean)² + λ), s = the player's residual after their taste term, d = the puzzle's posterior
  log difficulty; λ = 2 (`TasteModel::SLOPE_LAMBDA`, in Σ (d - mean)² units - ~90 first tries of an average spread),
  from 5 first tries with a difficulty. Five more sums on the taste state (as of every first try, stored with it in
  `candidate_player_taste`; absent = 0 for states written before v7); the window's calibration reads the term with the
  taste's (cross-fitted by player). Split-half reliability of a player's slope on the v7 residuals 0.32 / 0.34 (players
  with 40+ first tries after the cut; data-mining F7: 0.22 on v3); the common slope is ~0 (+0.02), so it is personal.
  λ from a causal probe on both splits (each first try's slope from the player's earlier ones): 1 / 2 / 4 / 8 gave
  -0.26 / -0.29 / -0.24 / -0.17 % June, the same order on April.
- **Measured and left out**: centring the offsets on 0 (their mean is +0.035; the centre offsets absorb the level):
  -3.97 / -3.78 % instead of -3.93 / -3.74 %, but 1000 pieces 0.2-0.3 points worse. The offset without the drift
  recomputed (the shown drift kept): -1.90 % June (it takes the selection back twice); the drift recomputed against the
  raw pace alone (no selection): -0.25 %; the mean difficulty instead of the adjusted median: -0.98 %. Indices from
  other sizes' paces without an offset: -3.53 % instead of -3.93 %.

**Storage and serving** (no statement more anywhere; the shown model reads none of it -
`CandidatePredictionsSideBySideTest::testTheShownPredictionsAreTheSameWithAndWithoutTheCandidate` stores an offset and a
slope state and compares): the daily fit writes every pace row's offset to `candidate_pace_offset` (entity
`CandidatePaceOffset`, rewritten, a row only where the pair's offset moved: offsets are rounded to 4 decimals and kept
while they move less than `AdjustedPace::STEP` = 0.001 - **the fit computes with exactly the stored values**, so the
15-minute refresh right after it writes nothing, `testTheEvidenceRefreshRewritesWhatIsMissing`). Live: the latest
offset of each of the player's piece counts rides on their pace row on the candidate's own statement (one primary-key
step per row, `StatisticalInputsSql::candidatePaceColumns()`); a pace row written since the fit carries the pair's last
stored offset. The 15-minute refresh reads every stored offset (`CandidatePaceOffsets`) for the indices of the evidence
it writes. Reconstructed (`PredictionReconstructor`): one statement for the offsets of the player and of every solver
of the targets' puzzles, the rows valid strictly before each solve - live == reconstructed as of now
(`testTheAdjustedPaceMovesLiveAndReconstructedPredictionsAlike`). Like the priors' sums and the taste states,
reconstructions read offsets computed with today's knowledge of the puzzles (in-sample; the time split is the proof).

**Measured** (`evaluate-predictions --fit-before=… --candidate` vs `--candidate-off=adjusted_pace,player_slope` = v6 on
the same code; the read-only production copy of 2026-10-27 with the 1.2.1 estimates; the same 68,240 June / 97,101
April first tries, each v6 and v7 on the same row; error = mean |ln(actual ÷ predicted)|, IS80 = the 80 % window's
interval score; in brackets a 90 % player-cluster bootstrap interval of the June change):

| group | n (June) | v6 → v7 June | April | IS80 June / April |
|---|---|---|---|---|
| all first tries | 68,240 | 0.08394 → 0.08032 (**-4.32 %** [-4.62, -4.01]) | 0.08399 → 0.08054 (**-4.10 %**) | -3.75 / -3.67 % |
| k = 0 | 3,737 | -1.07 % [-1.86, -0.28] | -2.03 % | -0.81 / -1.47 % |
| k = 1-4 | 7,712 | -4.39 % | -4.35 % | -3.64 / -3.87 % |
| k = 5+ | 56,791 | -4.69 % | -4.30 % | -4.12 / -3.90 % |
| ≤ 300 pieces | 11,342 | -3.31 % | -3.96 % | -2.59 / -2.95 % |
| 500 pieces | 53,030 | -4.51 % | -3.99 % | -3.98 / -3.71 % |
| 1000 pieces | 3,410 | **-5.47 %** (bias +1.2 → +0.2 %) | -5.93 % | -4.85 / -5.59 % |
| 1000 · k = 0 / 1-4 / 5+ | 868 / 1,157 / 1,385 | -1.26 / -7.01 / -7.86 % | -2.16 / -6.80 / -8.70 % | |
| 1500+ pieces | 68 | -2.76 % [-9.4, +5.6] | -2.79 % (94) | +1.9 / -1.6 % |
| 1500+ · k = 0 / 1-4 / 5+ | 37 / 24 / 7 | +2.56 / -6.60 / -15.5 % | -2.43 / -1.29 / -9.8 % (54 / 30 / 10) | |
| odd sizes | 390 | -3.74 % | -2.91 % | -6.56 / -3.72 % |
| players with 0-9 first tries | 2,304 | **-14.6 %** (bias +2.8 → -0.4 %) | -15.6 % | -12.0 / -13.8 % |
| 10-29 / 30-99 | 9,418 / 20,971 | -7.54 / -3.69 % | -7.54 / -3.25 % | |
| 100-299 / 300+ | 24,269 / 11,278 | -2.29 / -2.50 % | -1.88 / -2.02 % | |
| own first tries at the size 0 / 1-4 | 1,788 / 4,574 | -4.85 / -3.87 % | -4.81 / -4.21 % | |
| 5-19 / 20-49 / 50+ | 12,905 / 12,368 / 36,605 | -8.35 / -4.48 / -2.13 % | -8.83 / -4.21 / -1.33 % | |
| selection decile 1 (easiest picks) | 6,188 | **-9.84 %**, bias +2.85 → +0.70 % | -10.15 %, +2.84 → +0.57 % | -8.65 / -9.91 % |
| deciles 2-9 | 6,188 each | -2.07 … -4.43 % | -1.42 … -3.93 % | |
| decile 10 (hardest picks) | 6,188 | **-5.78 %**, bias -1.48 → -0.45 % | -6.96 %, -1.82 → -0.57 % | -4.55 / -6.00 % |
| no pace at the size yet | 6,362 | -4.18 % | -4.40 % | |

The selection deciles: what the player picked at the size before the predicted first try (the decay-weighted mean log
difficulty of their puzzles, from the raw indices - the same deciles for v6 and v7; the evaluator's `selection decile`
groups). Hits stay at 49.3 / 79.1 % (June; v6 49.4 / 79.3) and 49.0 / 78.9 % (April; 49.5 / 79.3). The shown model's
predictions are identical in both runs.

**Every k, size, experience, own-count and selection group is better on both splits.** Not better: two cells under
200 rows whose intervals hold 0 - 1500+ pieces at k = 0 (+2.6 % June on 37 rows, -2.4 % April on 54; its bias moved
from -2.7 % to +2.2 %: the k = 0 centre offset of so few first tries falls back to the size group's) and odd sizes at
k = 0 (+1.5 / +1.0 %, 133 / 173 rows). Where it comes from: the slope alone -0.46 / -0.36 %, the adjusted pace alone
-3.93 / -3.74 %; the gain is largest where the pace rests on few first tries (players with 0-9: -15 %, own 5-19 at the
size: -8.5 %) - a median of raw seconds over a handful of first tries carries their puzzles' difficulty as noise, the
adjusted median does not.

Cost (production settings, `APP_DEBUG=0`, `memory_limit=1G`, a copy of the production copy, a laptop at load 45-60):
the daily fit's **peak resident 309-310 MB** (v6: 307-314), reached at the adjusted pace step (28 s, + 16 s for the
evidence once more); 222,963 offset rows written (31 MB with the index); the 15-minute refresh 272 MB, 25 s, 0 rows
right after the fit. No statement more on the live, the reconstructed or any shown path.

#### Candidate v8 (2026-12-12): repeats with the skill change and forgetting since the last solve

**Why.** A repeat's centre is the statistical model's (Holt: the earlier time × the player's ratio for their nth
attempt, smoothed) and v7 only adds a gap offset (`repeatGapOffsets`, 4 buckets). Two effects pull a repeat in opposite
directions and the gap-only offset averages them away: at an unchanged pace a repeat is **slower** than predicted, more
so the longer the gap (forgetting); a player who got much faster since is **faster** than predicted (the earlier time is a
stale anchor). On production (shown v7 solo repeats since 2026-03-01, 74,187): < 30 days unbiased (MAE 0.073), 3-12
months MAE 0.081, 1-2 years faster > 15 % median -5.1 % / same pace +4.1 % (MAE 0.096), 2 years+ -7.0 % (MAE 0.131).
Allison's report (MSP #632): "Days to Remember" 500 pieces, earlier 6,260 s (2024-07), predicted 5,250, solved 3,766 -
her 500 pace went 5,520 → 3,424 meanwhile.

**The model** (`Value\RepeatSkillModel`, fitted inside the candidate's daily fit, `CandidateModelFitter::fitRepeatSkill()`):

    ln centre = ln Holt + c0 + c1·g + clamp(b0 + b1·g, 0, 1) · clip(ln FT − ln Holt, ±0.7),   g = ln(1 + gap days ÷ 30)

FT = the candidate's first-try prediction of the same puzzle for the player as of the repeat **without the taste
factor** (`CandidatePredictionCalculator::firstTryView()` - the taste would count the player's own earlier solve of
the puzzle twice): what the player's pace now says the puzzle takes. The weight on it grows with the gap; c0 + c1·g is
what is left of forgetting. Coefficients per attempt group (first repeat = 1 earlier solve, later = 2+), a Huber fit
(δ 0.15) of the window's clipped residuals, ≥ 500 samples a group. Window: σ² = w·spread² + constant + a term per gap
bucket (< 30 d, 1-3 m, 3-12 m, 1-2 y, 2 y+; non-negative least squares) and the standardised errors' quantiles per
consistency quartile × size group × gap bucket (`x|c…|…|g…`, ≥ 200 a key, else the research quantiles). A repeat
without a first-try view (no pace and no index) keeps v7's repeat.

**Candidates measured** (research dumps of every repeat in the 12-month window with both centres and the first-try
view, fitted on the window's older 75 %, measured on its newest 25 %; then the real evaluator below):

| Repeats after 2026-06-01 (fit before) | n | v7 | (a) Δpace per gap | (b) blend, weight per gap bucket | (b) smooth weight | **(b) smooth, per attempt group (shipped)** | (a) + (b) |
|---|---|---|---|---|---|---|---|
| all | 55,828 | 0.0770 / +0.2 % | 0.0753 / +0.4 % | 0.0700 / +0.6 % | 0.0692 / +0.6 % | **0.0669 / +0.7 %** | 0.0696 / +0.6 % |
| < 30 days | 30,663 | 0.0716 / +0.1 % | 0.0713 / +0.2 % | 0.0701 / +0.4 % | 0.0686 / +0.4 % | **0.0656 / +0.5 %** | 0.0698 / +0.4 % |
| 1-3 months | 8,205 | 0.0777 / +0.5 % | 0.0774 / +0.7 % | 0.0703 / +0.8 % | 0.0706 / +1.3 % | **0.0692 / +1.5 %** | 0.0702 / +0.8 % |
| 3-12 months | 12,516 | 0.0814 / +0.3 % | 0.0787 / +0.3 % | 0.0687 / +0.8 % | 0.0689 / +0.8 % | **0.0676 / +1.0 %** | 0.0681 / +0.8 % |
| 1-2 years | 3,938 | 0.0970 / +0.8 % | 0.0876 / +1.0 % | 0.0715 / +0.9 % | 0.0712 / +0.7 % | **0.0695 / +0.4 %** | 0.0705 / +0.9 % |
| 2 years+ | 506 | 0.1221 / -3.4 % | 0.1107 / +3.5 % | 0.0768 / +2.5 % | 0.0739 / +0.1 % | **0.0752 / -0.9 %** | 0.0761 / +2.5 % |
| > 12 months, pace faster > 15 % | 1,306 | 0.1097 / -5.7 % | 0.0913 / -0.5 % | 0.0701 / -0.7 % | 0.0689 / -0.9 % | **0.0685 / -1.3 %** | 0.0692 / -0.2 % |
| > 12 months, same pace | 719 | 0.0949 / +5.4 % | 0.0847 / +2.2 % | 0.0735 / +3.0 % | 0.0732 / +2.4 % | **0.0710 / +2.0 %** | 0.0715 / +2.0 % |
| 3-12 months, pace faster > 15 % | 1,158 | 0.1064 / -5.5 % | 0.0929 / -2.0 % | 0.0737 / -2.3 % | 0.0718 / -2.2 % | **0.0699 / -1.5 %** | 0.0706 / -1.0 % |

MAE of ln seconds / median bias (+ = slower than predicted). On the window's own newest quarter (fitted on its older
three quarters, 19,294 repeats) the order is the same: v7 0.0784, (a) 0.0767, (b) per bucket 0.0712, smooth 0.0701,
**per attempt group 0.0676**, (a) + (b) 0.0708; 2 years+ (114) v7 0.1323 / -5.3 % → 0.0764 / -2.9 %.

(a) the Δpace term per gap bucket (pace now ÷ pace at the earlier solve, split 1-2 y / 2 y+) recovers little: the pace
change is noisy (drift, few solves at the size) and the first-try view already holds it with the puzzle's difficulty.
(b) the blend toward the first-try view takes most of the error; per attempt group (S|n) it is best everywhere, (a) on
top of (b) adds nothing. Shipped: S|n.

**Measured** (`evaluate-predictions --candidate`, the candidate fitted on the solves before the cut, every repeat after
it; v7 = the shown model, v8 = this; MAE of ln, median bias, 50 / 80 % hits):

On the scratch copy of production (times to 2026-12-12), two cuts: June = fitted before 2026-06-01, every repeat
after it; April = fitted before 2026-04-01, the repeats of April-September. MAE of ln seconds / median bias
(+ = slower than predicted), the change of v8's MAE against v7, 50 / 80 % window hits. First tries are identical (v8's
first try is v7's computation).

| repeats | n June / April | v7 June | **v8 June** | v7 April | **v8 April** | hits 50 / 80 v7 → v8 (June; April) |
|---|---|---|---|---|---|---|
| all repeats | 55,892 / 53,888 | 0.0772 / 0.2 % | **0.0672 / 0.7 %** (-13 %) | 0.0773 / 0.1 % | **0.0672 / 0.5 %** (-13 %) | 50.3 / 79.8 → 49.6 / 79.5; 50.3 / 79.9 → 49.9 / 79.6 |
| < 30 days | 30,727 / 30,020 | 0.0722 / 0.1 % | **0.0661 / 0.5 %** (-8 %) | 0.0729 / 0.1 % | **0.0667 / 0.3 %** (-9 %) | 50.5 / 80 → 50.3 / 79.6; 50.4 / 80 → 50.3 / 79.4 |
| 1-3 months | 8,205 / 7,856 | 0.0777 / 0.5 % | **0.0692 / 1.5 %** (-11 %) | 0.0770 / 0.2 % | **0.0684 / 1.4 %** (-11 %) | 49.1 / 79.4 → 49.6 / 79.4; 49.4 / 79 → 49.9 / 79.8 |
| 3-12 months | 12,516 / 11,915 | 0.0814 / 0.3 % | **0.0676 / 1 %** (-17 %) | 0.0807 / -0.2 % | **0.0664 / 0.5 %** (-18 %) | 50.7 / 80.1 → 49.2 / 79.8; 50.8 / 80.7 → 50.4 / 80.6 |
| 1-2 years | 3,938 / 3,733 | 0.0970 / 0.8 % | **0.0695 / 0.4 %** (-28 %) | 0.0977 / 0.5 % | **0.0698 / 0.1 %** (-29 %) | 50.7 / 78.5 → 45.4 / 77.4; 51 / 78.3 → 43.9 / 76.7 |
| 2 years+ | 506 / 364 | 0.1221 / -3.4 % | **0.0752 / -0.9 %** (-38 %) | 0.1297 / -4.9 % | **0.0816 / -1.3 %** (-37 %) | 46 / 72.9 → 49.8 / 83; 46.7 / 71.2 → 60.4 / 87.9 |
| pace faster > 15 % | 2,760 / 2,669 | 0.1025 / -4.3 % | **0.0684 / -1 %** (-33 %) | 0.1050 / -4.5 % | **0.0698 / -1.1 %** (-33 %) | 45.9 / 74.5 → 49.2 / 79.4; 45.2 / 74.9 → 50.3 / 79.5 |
| pace faster 5-15 % | 9,719 / 9,438 | 0.0744 / 0.7 % | **0.0633 / 1.5 %** (-15 %) | 0.0748 / 0.4 % | **0.0633 / 1.3 %** (-15 %) | 52.1 / 81.7 → 49.6 / 81; 51.9 / 81.3 → 50.1 / 80.8 |
| same pace (± 5 %) | 31,039 / 29,736 | 0.0678 / 0.5 % | **0.0615 / 0.8 %** (-9 %) | 0.0682 / 0.4 % | **0.0614 / 0.7 %** (-10 %) | 51.7 / 81.3 → 50.9 / 80.5; 51.6 / 81.3 → 51.2 / 80.8 |
| pace slower > 5 % | 2,135 / 1,919 | 0.0844 / 1 % | **0.0737 / 1.1 %** (-13 %) | 0.0862 / 0.7 % | **0.0750 / 0.5 %** (-13 %) | 47.7 / 77 → 47.8 / 76; 48.9 / 77.2 → 47.7 / 76.8 |
| no earlier pace | 10,239 / 10,126 | 0.1003 / -0.7 % | **0.0866 / -0.2 %** (-14 %) | 0.0977 / -0.8 % | **0.0855 / -0.8 %** (-12 %) | 46 / 75.5 → 46.2 / 75.8; 46.8 / 76.1 → 46.2 / 75.5 |
| 1-2 y · faster > 15 % | 1,023 / 977 | 0.1047 / -5 % | **0.0670 / -0.9 %** (-36 %) | 0.1109 / -4.9 % | **0.0690 / -1 %** (-38 %) | 50.2 / 78.6 → 48.4 / 79.6; 48.7 / 77.3 → 47 / 78.7 |
| 1-2 y · same pace | 591 / 616 | 0.0954 / 6.3 % | **0.0689 / 2.2 %** (-28 %) | 0.0921 / 5.2 % | **0.0681 / 1.8 %** (-26 %) | 46.9 / 75.1 → 42.5 / 76.5; 52.1 / 76 → 42.4 / 75.6 |
| 3-12 m · faster > 15 % | 1,169 / 1,157 | 0.1056 / -5.3 % | **0.0701 / -1.5 %** (-34 %) | 0.1042 / -6.2 % | **0.0682 / -1.9 %** (-35 %) | 41.1 / 69.4 → 48.3 / 78; 40.6 / 72.1 → 50.8 / 79.8 |
| 2 y+ · faster > 15 % | 188 / 117 | 0.1164 / -6.8 % | **0.0639 / -0.7 %** (-45 %) | 0.1232 / -7.5 % | **0.0666 / -1 %** (-46 %) | 47.9 / 76.6 → 53.2 / 88.3; 52.1 / 76.1 → 69.2 / 91.5 |
| first repeat | 29,794 / 28,619 | 0.0805 / 0.5 % | **0.0682 / 1.1 %** (-15 %) | 0.0803 / 0.4 % | **0.0678 / 0.9 %** (-16 %) | 48.4 / 78.6 → 49.3 / 79.3; 48.6 / 78.7 → 49.7 / 79.5 |
| later repeats | 26,098 / 25,269 | 0.0735 / -0.1 % | **0.0661 / 0.3 %** (-10 %) | 0.0740 / -0.3 % | **0.0665 / 0 %** (-10 %) | 52.4 / 81.2 → 50 / 79.7; 52.4 / 81.2 → 50.2 / 79.8 |

The fitted coefficients agree between the cuts (first repeat c0 / c1 / b0 / b1 = -0.052 / 0.007 / 0.41 / 0.10 both
times, later -0.053 / 0.001 / 0.16 / 0.16 and -0.054 / 0.001 / 0.16 / 0.15): the weight on the first-try view is 0.41
at a gap of a day, 0.68 at a year and 0.79 at three years for a first repeat, 0.16 / 0.56 / 0.72 for later ones (their
earlier times already carry more of the current pace).

**Allison's two repeats** (reconstructed as of each solve on the copy): "Days to Remember" 500 pieces, solved in 3,766 s -
v7 5,248 → **v8 4,251** (window 3,837-4,404; the error +39 % → +13 %); "Tinker Bell" 300 pieces, 1,511 s - v7 2,096 →
**v8 1,757** (+39 % → +16 %). Her second Tinker Bell the same day (1,385 s) stays 1,266 → 1,259.

**Pass bar** (set before measuring): bias at 3-12 m / 1-2 y / 2 y+ toward 0 with a lower MAE there; < 30 d and all
repeats not worse beyond noise; first tries untouched (identical: v8's first try is v7's); windows calibrated per
bucket; a second split agrees. 

**Not every item holds - read before the flip:**

- Holds: MAE lower in every gap bucket on both cuts (-8 % at < 30 days … -38 % at 2 years+); the pace slices v7 got
  wrong move to about -1 % (faster > 15 %: -4.3 / -4.5 % → -1.0 / -1.1 %; 1-2 years at the same pace: +6.3 / +5.2 % →
  +2.2 / +1.8 %); first tries untouched; the 2 years+ bias -3.4 / -4.9 % → -0.9 / -1.3 %; both cuts agree; all repeats'
  windows 49.6 / 79.5 and 49.9 / 79.6 %.
- **Misses: the 1-2 year window is too narrow** - its 50 % window holds 45.4 / 43.9 % (80 %: 77.4 / 76.7 %; v7 50.7 / 51.0
  and 78.5 / 78.3 %), and the 2 years+ one too wide (83.0 / 87.9 % at 80 %). In the window's own repeats it is
  calibrated (49 / 79 %); after the cut the 1-2 year repeats are ~5 % harder (MAE 0.0663 → 0.0695). Coarser window keys,
  more samples per key and a window from forward residuals (coefficients on the window's older 75 %, errors on its newest
  quarter) did not fix it without hurting 1-3 and 3-12 months (research script, 46-47 % at best).
- **Misses: the median bias moves up by ~0.5 points** - all repeats +0.2 / +0.1 % → +0.7 / +0.5 %, 3-12 months +0.3 / -0.2 % →
  +1.0 / +0.5 %, 1-3 months +0.5 / +0.2 % → +1.5 / +1.4 %. In the window itself v8's median error is +0.2 %; after the cut
  the whole period runs +0.5 % slower than the fit, more than for v7 (the first-try view carries the period's drift too).
  v7's bucket bias was near 0 only because its two errors cancel (the pace slices above).

**Versions and the shown switch.** v8 = `PREDICTION_SHOWN_MODEL=v8`: first tries are v7's (stored and labelled 7),
repeats labelled 8 (`ShownPredictionModel::versionOf()`, `CandidatePredictionCalculator::REPEAT_SKILL_VERSION`). Not a
bump of `MODEL_VERSION`: the candidate has one fit row keyed by it, the frozen v7 predictions and v7's serving would
move with it, and every first try would get an identical second row. The v8 model rides in v7's fit (`repeat_skill`);
without it `v8` shows v7's repeats (`effective()`). One calculation everywhere - `GetCandidatePrediction::skillRepeatOf()`
in `GetPlayerPrediction` (+1 statement, the one-puzzle candidate statement), `GetPlayerPredictions` (+1 statement: the
candidate's bulk statement over the solved puzzles asked for - a page of puzzles reads only its own, `forAllSolvedPuzzles()`
all of them), `GetPersonalEstimates`, `SolvingTimePredictor` (live) and
`PredictionReconstructor` (as of the solve) - pinned by `ShownModelV8Test` (every v7 test again under v8, plus the
v8 rows live / reconstructed / backfilled and the fallback without the model). The Picker's SQL centre is first tries
only (repeats come from the bulk reader), so it needs no mirror. Model inputs never follow the switch: the residuals,
`RepeatHistory`, the reconstruction and the time verification read the statistical side row of a 7- or 8-labelled
time (`ShownPredictionModel::candidateShownSql()`).

**Two candidate rows per repeat.** Every repeat gets a `candidate` row of version 7 and one of version 8; every reader of
`candidate` rows names its version (calibration via `shownRowsSql()`, the paired evaluation, the image-estimate
evaluation, `GetPredictionBasis` by the time's own label, the backfill's work lists). The add computes v8 in a
savepoint of its own (`SolvingTimePredictor::skillRepeatPrediction()`): with v7 shown a failing v8 costs only its row;
with v8 shown the time stays pending like a failed candidate. A repeat whose v8 is null shows v7's (live and
`PredictionsSideBySide::shown()` alike); the calibration then counts its v7 row (no predictable v8 row). A time listed
for a missing v8 row that no longer reconstructs as a repeat gets a reconstructed "not predictable" v8 row, so the
backfill ends.

**Cost.** The daily candidate fit builds a first-try view for each of the window's repeats (97,574 on the copy, 14
without a view) together with the first tries' samples and updates them in the evidence, adjusted-pace and size-curve
steps; the fit itself (`repeat_skill`, Huber + NNLS + quantiles) takes 5.7 s. On the copy with `memory_limit=1G`,
`APP_DEBUG=0`, a loaded laptop: **200 s and 587 MB resident (PHP peak 418 MB)** against 164 s and 362 MB (190 MB) for
the same code without the views - the views' inputs (+29 s, the puzzle's difficulty as of each repeat) and their
evidence (a running sum per puzzle, `evidenceOfViews()`: +8 s; `evidenceAt()` per view took 590 s) hold ~225 MB until
the repeats' step. Same coefficients either way. Serving: the puzzle page's repeat +1 statement (the candidate's one-puzzle statement, 4 → 5 -
`ShownModelV8Test`); the bulk reader +1 statement over the solved puzzles asked for (`forPuzzles()` reads only the page's,
`forAllSolvedPuzzles()` - the Picker's member filters, the radar - all of them: warm on the copy 37 ms for 112 solved
puzzles, 110-120 ms for ~445 (p99 of players), 0.15-0.28 s for ~1,090, 0.87 s for the top player's 2,333; median player 8
solved puzzles); the live add +1 statement inside the candidate's savepoint; the reconstruction a few statements more per player
pass with a repeat to predict (its puzzles' first attempts, unfinished results, their solvers' paces, priors).

Production steps: prediction-history.md "Candidate v8".

#### Candidate v9 (2026-12-12): v8's repeats corrected by explicit terms - shown 2026-12-12 to 2026-12-15

**Why.** The residual lab (`docs/features/insights/ai-opportunities/09-out-of-the-box.md` §4b-4c) trained a flexible
correction (LightGBM, Huber) on v8's own residuals - 481k solo times on production, every fact known before the solve,
walk-forward time splits. It cuts v8's **repeat** error by 5-6 % (−5.0 % / −5.4 % / −6.1 % at the cuts 09-01 / 10-01 /
11-01) and first tries by nothing (+0.2 %). Explicit, explainable terms captured **−2.4 … −2.7 % of the repeats'
error**, stable over the three cuts, and only −0.2 … −0.3 % on first tries. So v9 = v8 with a repeat correction; first
tries stay v7's.

**The model** (`Value\RepeatCorrectionModel`, fitted inside the candidate's daily fit, `CandidateModelFitter::fitRepeatCorrection()`):

    ln centre(v9) = ln centre(v8) + a + β_attempts·ln(1 + n) + β_days·ln(1 + gap days)
                    + β_solo·ln(1 + solo solves) + β_group·ln(1 + pair/team results) + bucket(x|c|size|g) + brand

| Term | Input, as of the solve | Switch |
|---|---|---|
| offset per v8 window bucket | v8's most specific window key `x\|c<consistency>\|<size>\|g<gap>` (`RepeatSkillModel::keys()[0]`), shrunk toward 0, ≥ 50 repeats a bucket | `v9_bucket` |
| ln(1 + n) | the player's earlier solves of the puzzle (the personal prediction's rule: solo, not suspicious, not unboxed, with seconds) | `v9_attempts` |
| ln(1 + gap days) | days since the last of them - on top of v8's `g = ln(1 + gap ÷ 30)` (collinear-ish with it: the ablation decides) | `v9_days` |
| ln(1 + solo), ln(1 + group) | the player's solo solves of any puzzle before (same rule) and the pair / team results they were a member of before (adder or puzzler, not suspicious, with seconds) | `v9_volume` |
| offset per brand | the puzzle's brand, none for a puzzle secret now (`NOT_SECRET`); shrunk toward 0, ≥ 20 repeats a brand | `v9_brand` |
| recency weights | 2^(−age ÷ 120 days) before the window's end (`RECENCY_HALF_LIFE_DAYS`); off = flat | `v9_recency` |

**The fit.** On the window's repeats v8 moved (their v8 log shift is handed on from `fitRepeatSkill()` - nothing of v8's
first-try views is built again): the targets are the residuals of v8's centre, clipped at ±1 like v8's. A Huber fit
(δ 0.15, the tiny ridge) of the continuous terms with the recency weights, backfitted 3 rounds with the two offset sets
(Σ w·h·r ÷ (Σ w·h + κ), h = the Huber weight); each κ is chosen once on the window's newest quarter (fitted on the
older three quarters, the least weighted Huber loss of 3 / 10 / 30 / 100 / 300 / 1,000 / 3,000). The correction is
pooled over the attempt groups (v8 already has an intercept per group; in the first-repeat group ln(1 + n) would be a
constant). Then the window around v9's centre like v8's: σ² by non-negative least squares on [spread², 1, a term per gap
bucket], the standardised errors' quantiles by v8's keys (≥ 200 a key). Stored as `repeat_correction` in v7's fit JSON
(no fit row of its own); the summary carries `repeat_correction_terms`, the κs, the counts and the step's time and memory
(`seconds_repeat_correction`, `memory_*_repeat_correction_mb`). v8's `repeat_skill` is untouched by it (the v9 step runs
after it, on its results; `RepeatCorrectionModelTest`).

**Inputs - one definition, three sources.** The daily fit: `RepeatHistory::load(withVolumes: true)` (the solo count a
window function of the query it already runs, the pair / team moments one more cursor binary-searched per repeat, the
brand an int index). Live: `StatisticalInputsSql::repeatVolumeColumns()` - two counts and the masked brand on statements
that already run (below). The reconstruction: the player's solo solves it already reads, one statement of the player's
pair / team moments per pass (only with the fit's v9 correction and a repeat to predict), the masked brand on the prior
statement it already runs for v8's repeats. Pinned by `ShownModelV9Test` ("as of now == live", "the fit counts what the
live statement counts").

**Versions and the shown switch.** `PREDICTION_SHOWN_MODEL=v9` shows it; shown on production 2026-12-12 to 2026-12-15 (the `.env` default is `v3`). First tries are v7's
(labelled 7), v9 repeats are labelled 9 (`ShownPredictionModel::CORRECTED_REPEAT_VERSION` =
`CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION`, in `CANDIDATE_VERSIONS`). Every repeat gets a v9 `candidate`
row next to v8's and v7's - live on the add (computed on v8's result in a savepoint of its own: a failing v9 costs only
its row, `SolvingTimePredictor::correctedRepeatPrediction()`), reconstructed by the backfill and a back-dated add; the
backfill lists a repeat with a personal v7 row and no v9 row only once the fit has `repeat_correction`, and closes one
that no longer reconstructs as a repeat with a "not predictable" v9 row. `effective()`: v9 without the correction = v8,
without v8's model = v7. `shownRowsSql()` at v9: the v9 row, else v8's where no predictable v9, else v7's. A stored
shown prediction is never rewritten (`testSwitchingToV9RewritesNoStoredV8Repeat`). One calculation:
`GetCandidatePrediction::correctedRepeatOf()` in `GetPlayerPrediction`, `GetPlayerPredictions`, `GetPersonalEstimates`
and the live add; `CandidatePredictionCalculator::correctedRepeat()` there, in `PredictionReconstructor` and the
evaluation. The Picker's SQL centre is first tries only - no mirror.

**Serving cost.** With `v8` shown the pages run exactly the statements of before: v9's columns are only
added when the shown model is `v9`. Then the puzzle page's repeat reads them on the candidate's one-puzzle statement v8
already runs (5 statements, as at v8), a list page on the ratio statement of the bulk reader / the estimates statement's
player row (once per page, not per puzzle). The add of a repeat: **one small statement more** (the two counts and the
masked brand), only once the fit carries v9's correction, inside v9's own savepoint - a deliberate trade: on v7's or
v8's statements a failure there would cost their rows, and with v8 shown its shown prediction. The two counts on the dev copy (627k times), warm: 3-6 ms for the players with the most solo times (2,501)
and the most pair / team results (1,458 + 802 as a puzzler) - both arms on their indexes (`custom_pst_qualifying_first_attempt`,
`idx_fe83a93c99e6f5df` + `custom_pst_team_puzzlers_gin` in a BitmapOr). The fit: the v9 step took 7.7 / 5.3 s, its peak
462 MB stayed under v8's step's 626 MB (the evaluator's fit, overall peak 551 / 507 MB); the pair / team moments' cursor
~1 s for 156k member rows. Not measured: the daily command itself, which loads the history during `sample()` while the
engine and the priors are still held (the pair / team map ~10 MB, the four new scalar lists a few MB more) - check its
`memory_peak_mb` / `resident_peak_*` in the first production fit's summary.

**Measured on the dev copy** (not production - Jan's production fit and evaluation decide; `evaluate-predictions
--candidate`, every repeat after the cut; MAE of ln seconds, the change against v8, 50 / 80 % hits):

| Repeats | n 09-01 / 10-01 | v8 09-01 | **v9 09-01** | v8 10-01 | **v9 10-01** |
|---|---|---|---|---|---|
| all repeats | 30,217 / 20,777 | 0.0674 · 49.2 / 79.5 | **0.0664 (−1.5 %)** · 49.2 / 79.6 | 0.0677 · 49.3 / 79.7 | **0.0669 (−1.2 %)** · 49.3 / 79.8 |
| < 30 days | 16,625 / 11,774 | 0.0663 | **0.0651 (−1.8 %)** | 0.0668 | **0.0658 (−1.5 %)** |
| 1-3 months | 4,259 / 2,895 | 0.0687 | **0.0669 (−2.5 %)** | 0.0694 | **0.0681 (−1.8 %)** |
| 3-12 months | 6,791 / 4,393 | 0.0688 | **0.0683 (−0.8 %)** | 0.0690 | **0.0686 (−0.6 %)** |
| 1-2 years | 2,206 / 1,459 | 0.0686 · 47.9 / 77.0 | 0.0686 (+0.1 %) · 49.0 / 77.6 | 0.0676 · 49.8 / 78.4 | 0.0674 (−0.3 %) · 51.0 / 79.5 |
| 2 years+ | 336 / 256 | 0.0723 | 0.0728 (+0.7 %) | 0.0673 | 0.0694 (+3.2 %) |
| 4+ earlier attempts | 4,883 / 3,344 | 0.0669 | **0.0642 (−4.1 %)** | 0.0672 | **0.0649 (−3.4 %)** |

Fitted terms agree between the cuts (09-01 / 10-01): intercept −0.0114 / −0.0116, attempts −0.0144 / −0.0141, days
+0.0020 / +0.0017, solo +0.0039 / +0.0040, group +0.0006 / +0.0006; 44 buckets, 97 brands; κ bucket 30 / 300, brand 10 / 10.
The ablation (09-01, all repeats −1.5 %): without `v9_attempts` −0.9 %, without `v9_bucket` / `v9_days` / `v9_volume`
−1.3 %, without `v9_brand` −1.4 %, flat weights (`v9_recency` off) −1.5 % - every part helps a little, the recency weights
neither help nor hurt (no evidence for the decay); all kept - on one cut of dev data only, the differences 0.1-0.2
points. The gain is smaller than the lab's −2.4 … −2.7 % and the 2 years+ bucket (a few hundred
repeats) is slightly worse on both cuts - the production evaluation decides.

**Long gaps fade to v8 (2026-12-12, after the first measurement).** The "dev data" above was the copy of production
(times to 2026-12-12). The 2 years+ loss came from the continuous terms extrapolating (days and volume at their
largest, few repeats) on a bucket where v8 is already slightly slow (players back 1.2 % faster). Three fixes, both cuts,
the same rows (typical miss = e^MAE − 1; hits of 100 in the 50 / 80 % windows):

| repeats, v9 against v8 | as first built (09-01 / 10-01) | days term capped at a year | **correction fades 1 → 0 between 1 and 2 years (shipped)** | both |
|---|---|---|---|---|
| all | −1.5 % / −1.2 % | −1.5 % / −1.2 % | **−1.5 % / −1.4 %** | −1.5 % / −1.4 % |
| 1-2 years | 0.0 % / −0.3 % | 0.0 % / −0.5 % | **−0.2 % / −0.5 %** | −0.2 % / −0.5 % |
| 2 years+ (336 / 256) | +0.7 % / +3.2 % | +0.6 % / +2.9 % | **±0 / ±0 (= v8)** | ±0 / ±0 |
| hits 50 / 80, all | 49 / 80 | 49 / 80 | **49 / 80** | 49 / 80 |

`RepeatCorrectionModel::fadeFor()` (FADE_FROM_DAYS 365, FADE_TO_DAYS 730) multiplies the whole correction; the fit is
unchanged. The ablation at 10-01 agrees with 09-01: without `v9_attempts` −0.7 %, `v9_bucket` / `v9_days` −1.0 %,
`v9_volume` / `v9_brand` −1.1 %, flat weights −1.2 % (= with them).

**How to evaluate** (on a copy, never on production itself):

    bin/console myspeedpuzzling:evaluate-predictions --fit-before=2026-09-01 --candidate        # "Repeats: v9 against v8"
    bin/console myspeedpuzzling:evaluate-predictions --fit-before=2026-09-01 --ablation=v9_bucket,v9_attempts,v9_days,v9_volume,v9_brand,v9_recency

`--candidate` prints v9 next to the shown model, v7 and v8 and then v9 against v8 on the same repeats (MAE, median
bias, 50 / 80 % hits per gap bucket, pace slice, attempt group, earlier attempts, size). `--ablation` with v9's switches
fits the candidate once and refits only v9's correction without each part (`v9_recency` off = flat weights) - every
variant against v8 on the same repeats (`PredictionEvaluator::repeatAblation()`); v9's switches never change a first try,
so the first tries' ablation skips them.

**The flip rule** (set before measuring): `PREDICTION_SHOWN_MODEL=v9` only if v9 beats v8 on the repeats' MAE on **both**
time splits (two cuts, e.g. 2026-09-01 and 2026-10-01) with no gap bucket worse beyond noise, and its windows hold -
proposed reading of "hold" (not decided yet): 50 / 80 % hits per gap bucket within ±2 points of 50 / 80, or no further
from them than v8's. A term whose ablation shows no gain on both
cuts goes to `CandidateFeatures::NOT_KEPT` (off in the daily fit) before the flip - `v9_days` first in line (collinear
with v8's gap term).

Production steps: prediction-history.md "Candidate v9"; the open steps: `docs/TODO.md` "Solo repeats v9".

#### Candidate v10 (2026-12-15): each player's own bias and after-break miss - shown 2026-12-15 until v11 the same afternoon

A player wrote that a puzzle takes longer again after months away (MSP #648): v8/v9 count the break, but not how much
*this* player's times drift after one. v10 = v8's repeat moved by a **second** `RepeatCorrectionModel`, fitted exactly
like v9's (same Huber fit, offsets, κs, window, fade between 365 and 730 days) with two more terms
(`CandidateFeatures::PLAYER_TERMS`, switches `v10_bias`, `v10_long`):

- **bias** (`RepeatCorrectionModel::BIAS`): the shrunk mean, Σ ÷ (n + 5), of the player's last 20 repeat residuals
  (ln(time ÷ stored statistical centre), clipped at ±1) - the same 20 rows as the repeat spread (`RepeatResiduals`);
- **long** (`RepeatCorrectionModel::LONG`): the shrunk mean of the clipped residuals of **all** the player's earlier
  repeats that came 60+ days after their previous solve of that puzzle, × ln(1 + gap ÷ 30).

Every input is as of the solve, strictly before it in (solved, tracked) - solves of the same moment do not see each
other. **One definition in three places**: `PlayerRepeatTerms` (the accumulator of the fit's `RepeatHistory` and the
reconstruction's one pass, and the statics of the live readers), live = the reader's own `RepeatResiduals` list (bias) +
`StatisticalInputsSql::repeatLongMissColumn()` (the gap by LAG over every qualifying solo solve first, then the stored
centre only for the long ones; `repeat_long_pairs` = [seconds, centre] pairs, the mean computed in PHP so fit, live and
reconstruction agree bit for bit - `ShownModelV10Test::testTheFitTheLiveStatementsAndTheReconstructionReadTheSameTerms`).

- **Fit:** right after v9's in the daily candidate fit (`fitRepeatCorrection(playerTerms: true)`), stored as
  `repeat_correction_v10` in v7's fit JSON (`CandidateModelParameters::$repeatCorrectionV10`); summary keys
  `repeat_correction_v10_*`, timing `seconds_repeat_correction_v10`. v9's own fit never sees the two terms.
- **Rows:** repeats labelled 10 (`PLAYER_CORRECTED_REPEAT_VERSION`, in `CANDIDATE_VERSIONS` and
  `BREAK_COUNTING_VERSIONS`), a `candidate` row next to v9's / v8's / v7's - live in a savepoint of its own after v9's
  (one small statement: the volumes + `repeat_long_pairs`), reconstructed, backfill listed only with the fit's
  `repeat_correction_v10`, closed by a "not predictable" row like v9's.
- **Shown** (`PREDICTION_SHOWN_MODEL=v10`): `effective()` V10 → V9 → V8 → V7 by what the fit carries; a reader asks for
  `repeat_long_pairs` only at v10 (`firstTryRow(withLongMiss:)`, `candidatePlayerColumns(withLongMiss:)`), so v9's
  readers read nothing more. Every statement that tells a candidate's shown prediction from the statistical one
  (`ShownPredictionModel::candidateShownSql()`: `RepeatResiduals::sql()`, `GetSuspiciousTimeCandidates`,
  `GetPredictionBasis`, `GetAiExportRows`) now says `IN (7, 8, 9, 10)` - the same results while no row has version 10.
  The live add's v10 reuses v9's inputs row and reads only `repeat_long_pairs` in its own savepoint. `shownRowsSql()` 10 → 9 → 8 → 7.
- Tests: `ShownModelV10Test` (every v7, v8 and v9 test again), `PlayerRepeatTermsTest`, `RepeatCorrectionModelTest`.

**Measured** (dev copy of production to 2026-12-12; typical miss against v9 on the same repeats, `--ablation`, E9 in
`docs/features/insights/ai-opportunities/10-gap-experiments.md`): bias + long ≈ **−0.55 %** on all repeats, about
**−1.6 %** after 3-12 months and **−1.3 %** after 1-2 years, nothing under 30 days, 0 past 2 years (the fade); 50 / 80 %
hits within about a point of v9's. With both kept, the dropped experiment terms add almost nothing (r3, cuts 09-01 /
10-01):

| variant (against v9 + bias + long) | all repeats |
|---|---|
| + the player's forgetting (long − short miss) + practice before the break | −0.04 % / −0.04 % |
| without bias | +0.14 % / +0.10 % |
| without long | +0.23 % / +0.21 % |

Through the real code path (`evaluate-predictions --candidate`, "Repeats: v9 and v10 against v8"): cut 2026-09-01,
typical miss (MAE of ln) and the 50 / 80 % hits:

| repeats | n | v8 | v9 | v10 | v10 against v9 | hits 50 / 80 v9 → v10 |
|---|---|---|---|---|---|---|
| all | 30,217 | 0.0674 | 0.0664 | 0.0660 | **−0.56 %** | 49.2 / 79.6 → 49.3 / 79.7 |
| under 30 days | 16,625 | 0.0663 | 0.0651 | 0.0651 | ±0 | 49.8 / 80.1 → 50.0 / 80.1 |
| 1-3 months | 4,259 | 0.0687 | 0.0669 | 0.0667 | −0.4 % | 49.1 / 80.3 → 49.3 / 79.7 |
| 3-12 months | 6,791 | 0.0688 | 0.0683 | 0.0672 | **−1.7 %** | 48.2 / 78.7 → 47.8 / 79.3 |
| 1-2 years | 2,206 | 0.0686 | 0.0685 | 0.0675 | **−1.5 %** | 48.9 / 77.2 → 48.6 / 78.2 |
| 2 years+ | 336 | 0.0723 | 0.0723 | 0.0723 | 0 (the fade) | 47.0 / 79.5 → 47.0 / 79.8 |

The same as the ablation said: about 2-3 seconds closer on a 50-minute puzzle after a break of 3 months to 2 years.

How to evaluate: `--candidate` prints v10 next to v9; `--ablation=v10_bias,v10_long` refits only v10's correction
without each (rows `v10 (daily parts)`, `v10 without …`). The flip rule is v9's. Production steps: prediction-history.md
"Production run for v10"; the open steps: `docs/TODO.md` "Solo repeats v10".

#### Candidate v11 (2026-12-15): v10's repeat moved by terms per gap group - shown 2026-12-15, v12's base since

v10 uses one set of coefficients for every gap, while over half of the repeats come within 30 days. v11 = v10's finished
repeat × e^(shift) (`RepeatRefinementModel`), with its own coefficients for gaps under 30 / 30-59 / 60+ days: an
intercept, ln(1 + days) and four terms (switches `v11_recent` - both recent terms -, `v11_pace`, `v11_close`):

- **recent**: the mean ln of the player's last (up to) three times on the puzzle − ln(v10's centre), clipped at ±0.4;
- **recent_fast**: min(0, recent − 0.08) - steeper unless the recent times are clearly slower than the centre;
- **pace**: ln(statistical centre ÷ pieces) − 1.9;
- **close**: ln(15 ÷ (1 + days between the last two solves)), 0 from two weeks on or with one earlier solve. After 60+ days
  both recent terms are multiplied by 1 − close ÷ ln 15: several solves in a few days say little about the player months later.

Strictly before the solve in (solved, tracked); unboxed, suspicious and untimed solves do not count. **One definition**:
`RecentPuzzleTimes` (the mean, the gap, the moment) for the fit (`RepeatHistory`, window `own_puzzle`), the live readers
and the reconstruction. One known difference: two solves of the same puzzle at the very same moment do not see each other
live and in the reconstruction, the fit's window orders them by id (2 such groups on the dev copy). A repeat with no
earlier solve left has no v11 and stays v10's.

- **Fit:** right after v10's (`fitRepeatRefinement()`: Huber on v10's residuals, half-life 120 days, its own window),
  stored as `repeat_refinement` in v7's fit JSON; summary `repeat_refinement_*`, `seconds_repeat_refinement`.
- **Rows:** repeats labelled 11 (`REFINED_REPEAT_VERSION`, in `CANDIDATE_VERSIONS` and `BREAK_COUNTING_VERSIONS`), next to
  v10's: live in a savepoint of its own after v10's, reconstructed with its own try / catch, backfill listed only with the
  fit's `repeat_refinement`, closed by a "not predictable" row when the time has no v11. A failing v11 costs only its row.
- **Failures (v10 and v11):** "failed" is not "none". A failed reconstruction writes no row, so the next backfill run tries
  it again (a run takes each player once; one warning per model and pass), and while the failing model is the shown one the
  time stays pending, like a failed live add (`PredictionsSideBySide::$refinedRepeatFailed`). In the daily fit v9's, v10's and
  v11's steps are each caught (`fitRepeatModels()`): one that throws or gives NAN / INF is left out of that day's fit with a
  warning, and `effective()` shows the model before it.
- **Shown** (`PREDICTION_SHOWN_MODEL=v11`, production 2026-12-15 15:44 to 18:23, now the rollback): `effective()` V11 → V10 → V9 → V8 → V7, `shownRowsSql()` the
  same; v11 needs v10's correction in the fit too.
- **Serving:** the add of a repeat runs one query more (the last three times on the puzzle) between a SAVEPOINT and its
  RELEASE - three round trips. The query: 0.1-1.6 ms on the dev copy, the most being a player with 229 solves of one puzzle. The puzzle page and the lists use the times they already
  read; `GetPersonalEstimates` adds one column, only at v11.
- Tests: `ShownModelV11Test` (every v7-v10 test again), `RepeatRefinementModelTest`.

**Measured** (dev copy of production to 2026-12-12, `evaluate-predictions --candidate`, the typical miss = MAE of ln; cuts
2026-09-01 / 2026-10-01, which share their test rows from October on):

| repeats | n | v10 | v11 | v11 against v10 | hits 50 / 80, v10 → v11 (09-01) | (10-01) |
|---|---|---|---|---|---|---|
| all | 30,217 / 20,777 | 0.0660 / 0.0665 | 0.0632 / 0.0635 | **−4.2 % / −4.6 %** | 49.3 / 79.7 → 49.2 / 79.7 | 49.2 / 79.8 → 49.4 / 80.0 |
| under 30 days | 16,625 / 11,774 | 0.0651 / 0.0658 | 0.0611 / 0.0616 | **−6.1 % / −6.4 %** | 50.0 / 80.1 → 49.9 / 80.1 | 49.8 / 80.3 → 49.8 / 80.3 |
| 1-3 months | 4,259 / 2,895 | 0.0667 / 0.0678 | 0.0649 / 0.0657 | −2.7 % / −3.1 % | 49.3 / 79.7 → 49.3 / 79.8 | 48.6 / 78.9 → 49.2 / 79.8 |
| 3-12 months | 6,791 / 4,393 | 0.0672 / 0.0675 | 0.0663 / 0.0667 | −1.3 % / −1.2 % | 47.8 / 79.3 → 47.5 / 78.9 | 47.8 / 79.0 → 47.9 / 78.8 |
| 1-2 years | 2,206 / 1,459 | 0.0675 / 0.0664 | 0.0659 / 0.0646 | −2.4 % / −2.7 % | 48.6 / 78.2 → 49.2 / 78.2 | 49.7 / 79.1 → 50.7 / 80.0 |
| 2 years+ | 336 / 256 | 0.0723 / 0.0673 | 0.0699 / 0.0629 | −3.3 % / −6.5 % | 47.0 / 79.8 → 49.7 / 81.8 | 50.8 / 86.3 → 53.5 / 87.1 |

Second solves gain −2.0 % / −2.4 % (hits 48.3 / 78.5 and 48.9 / 79.1, slightly low), later ones −6.9 % / −7.2 %. On a
50-minute puzzle that is about 8 seconds closer on a typical repeat and 3 after a break of 3-12 months.

**These rows also chose the model.** The terms, their constants and the weighting after a break were picked on the repeats
after 2026-09-01, so the table above is somewhat flattering. **Holdout:** the same frozen design (commit 1ac75d0c3, nothing
changed afterwards) on earlier months, fitted before 2026-03-01 and tested on March-May / fitted before 2026-06-01 and tested on
June-August (`--fit-before=… --until=… --candidate`):

| repeats | n | v11 against v10 | hits 50 / 80, v10 → v11 (March-May) | (June-August) |
|---|---|---|---|---|
| all | 26,952 / 25,675 | **−3.9 % / −4.1 %** | 50.5 / 80.0 → 50.0 / 79.9 | 50.9 / 80.2 → 50.8 / 80.5 |
| under 30 days | 15,178 / 14,102 | −5.0 % / −5.5 % | 49.9 / 79.5 → 49.6 / 79.4 | 51.3 / 80.2 → 51.1 / 80.9 |
| 1-3 months | 3,651 / 3,946 | −2.2 % / −3.2 % | 50.6 / 80.6 → 50.0 / 80.4 | 50.2 / 79.0 → 50.1 / 79.3 |
| 3-12 months | 6,082 / 5,725 | −2.1 % / −2.1 % | 51.9 / 81.0 → 51.3 / 80.7 | 51.8 / 81.2 → 51.7 / 80.8 |
| 1-2 years | 1,885 / 1,732 | −2.4 % / −1.6 % | 49.0 / 79.8 → 48.4 / 79.6 | 45.8 / 79.2 → 46.7 / 78.6 |
| 2 years+ | 156 / 170 | −6.8 % / −3.3 % | 64.1 / 86.5 → 57.1 / 86.5 | 51.8 / 85.3 → 49.4 / 85.3 |
| 3+ solves within 60 days, then 3-12 months off | 332 / 279 | −4.3 % / −1.6 % | 44.3 / 75.6 → 46.7 / 76.2 | 48.0 / 78.5 → 49.8 / 77.1 |

Not a perfect holdout: these months were never the test rows of a choice, but they were inside the fit window of the
experiments that made it, and the weighting was also compared on that slice inside the window.

**3+ solves within 60 days, then 3-12 months off**, on the rows after 2026-09-01 (434 / 254 repeats): v11 +0.4 % / −0.1 % against v10 - no better, no
worse; the wide range holds 74.7 / 74.4 % there (v10 76.7 / 76.8 %). Without `close` it is +2.3 % / +1.7 % worse, so `close`
stays. Why the `puzzle` term (other players' repeats) was left out and how the weighting was chosen: E11 in
`docs/features/insights/ai-opportunities/10-gap-experiments.md`.

**The daily fit's cost** (the real command on the dev copy, `memory_limit=1G`, rolled back): v11's step 2.4 s of 102-115 s.
The highest PHP peak of any step was 571 MB with v11 and 615 MB without it (`samples_with_curve`, before the repeats);
two runs of the same code differ by about 40 MB, so v11 makes no measurable difference. Resident peak 612-759 MB, 739 MB
without. The stored fit 25.7 kB (23.7 kB without). **`memory_peak_mb` is not the run's peak** (334-372 in these runs): every
`lap()` resets the counter, so it covers only what follows the last step - read the highest `memory_real_peak_*_mb`.

How to evaluate: `--candidate` prints v11 next to v10; `--ablation=v11_recent,v11_pace,v11_close` refits v11 without each.
Production steps: prediction-history.md "Production run for v11"; the open steps: `docs/TODO.md` "Solo repeats v11".

#### Candidate v12 (2026-12-15): the player's own record - shown 2026-12-15, v13's base since

**On production** since 2026-12-15 18:23 (lily 45760bb). On the times added from 2026-11-01 on (rows reconstructed after the
solve, so not a live test): repeats' typical miss 4.82 % against v11's 4.88 % (n 13,477), their 80 % range holds 80.3 %
against 80.0 %; first tries (n 26,804) keep their centre, 79.4 % against 78.6 %.

A player told us that we keep predicting them too slow: the model should learn from its own misses. v12 takes the finished
prediction - **v7's first try or v11's repeat** - and moves it by what the player's earlier predictions and their breaks from
puzzling say. It is a pure function of stored rows (`OwnRecordModel`, one `OwnRecordPart` per kind):

- **Centre, repeats only:** ln centre = ln v11 + a + β × own + β_away × away. **own** = the mean of the player's signed misses
  of v11, newest first with a half-life of 10 results, shrunk by κ 5; its weight is fitted apart for gaps under and from 60
  days. A first try's centre never moves.
- **Ranges, both kinds:** each end's distance from the centre × e^(θ · record, size record, away, returning), within
  0.6-1.8, then one calibration constant per end (f × the constant stays within 0.6-1.8 too). **record** = how large the player's misses were against the stated ranges
  (all sizes / the same size group). **The guard comes last:** a first try on an unusual puzzle (under 5 solvers, or
  difficulty from 1.25) never gets a narrower range than v7's.
- **The break from everything** is an input of its own, never merged with the days since *this puzzle*: **away** = ln(1 +
  (days since the player last **solved or recorded** anything - 7) ÷ 30), any kind of result, solo or not (old solves logged
  later are far apart on the calendar, not breaks: 28 % of the breaks on repeats and 17 % on first tries were none when only the days of the
  solves were read. Counting them out changes nothing overall (±0.00 % on the three cuts below); on those 316 repeats the ranges are
  a little better (−1.7 % [−3.4, +0.2]) and hold less often, 54 / 80 → 45 / 74 (v11's: 46 / 71)); **returning** = the same of the last
  30+ day break that is over, halved by every 3 results since (after 3 results about 60 % is left, after 5 40 %, after 8 20 %).
- **No cap at the earlier time:** v11 already predicts a second try slower than the first in only 0.5 % of cases.

**What is known when ("known then").** A result counts when it lies strictly before this one in (solved, tracked) **and** was
recorded no later than this one. Anything without a predictable base row or without a range is left out, never a miss of 0.

| | |
|---|---|
| Own misses | read from the stored `candidate` rows: 7 (not personal) for first tries, 11 for repeats - never from the shown columns, so which model was on the page changes nothing (`OwnRecordSql`) |
| A missing, pending or "not predictable" row | left out. When it is filled in later, later solves see it; a stored live row is not computed again. A time edited to a pair/team or left without seconds gets no 12, whatever old rows it still has |
| A row made in hindsight by a later fit | counts like a live one. It was made with today's coefficients, but only from what was known at its solve. Checked on the histories no fit had seen (30+ earlier repeats, all after the cut): the gain is there too, −1.9 % [−2.8, −0.9] on the holdout, so it does not rest on hindsight. How it compares with the other players says nothing - these are the most active ones |
| `--recompute-reconstructed` | replaces v7's / v11's reconstructed rows after a new fit, and v12's with them in the same run: their bases are the rows as they are once the run is over |
| Live, backfill, fit | one definition: `OwnRecord` (`known()`, `knownDays()`, `inputs()`); `ShownModelV12Test::testTheLivePredictionTheReconstructionAndTheFitAgree()`, and one pass from nothing = v11 first, then v12 |

- **Fit:** `OwnRecordRecalculator`, every base row of the last 12 months (half-life 180 days), in **its own message and
  transaction after the candidate's fit** (`FitOwnRecordModel`, same daily command), stored in **its own
  `prediction_model_fit` row, version 12**. A failure is a warning: the candidate's fit is committed already and the last
  v12 stays. So is a fit that cannot be right (`OwnRecordPart::problem()`: the width did not come to rest, or a calibration
  constant outside 0.8-1.25; every one measured was 0.95-1.05). Only solves recorded before the end of the window are fitted. While under 95 % of the repeats
  with a v7 row have their v11 one (the fill is not done: the players' histories would be nearly empty) or with under 500 rows of a
  kind nothing is written - so nothing lists a v12 row either. v12 counts as fitted only while v7's
  fit has `repeat_skill`, `repeat_correction_v10` and `repeat_refinement` (`PredictionModelParametersProvider::OWN_RECORD_SQL`).
- **Rows and labels:** version 12 for **both** kinds, a row of its own next to the 7 or 11 it is built on (`method` tells the
  kinds apart). **A 7 stays what it always was, v7's own numbers:** frozen shown 7s keep their meaning, and v12 can read v7's
  rows as inputs for ever. Relabelling the changed range as 7 would have made v12 learn from its own widened ranges and two
  different numbers share a label. 12 is in `CANDIDATE_VERSIONS`, so the time verification and the repeats' residuals still
  read the statistical model's side row for such a time. An unboxed solve gets no 12 and shows v7's / v11's.
- **Failures:** live in a savepoint of its own (`Savepoint::run()`), v7-v11 untouched; "failed" is not "none" (nor is a stored
  fit that cannot be read): no closing row, the next backfill tries again, and while v12 is the shown one the time stays pending.
- **Shown** (`PREDICTION_SHOWN_MODEL=v12`, production 2026-12-15 18:23 to 22:39, the rollback of v13; `.env` stays `v3`): `effective()` V12 → V11 → … → V7, `shownRowsSql()` = a time's
  row 12, else v11's whole rule.
- **Serving:** one statement (`GetPlayerOwnRecord`) for the player whatever the number of puzzles: the fit, the last 200
  results per kind, the last 40 days. An add runs it once. The puzzle page, the lists, the estimates and the Picker's cards run
  it only at v12, once per player. An add costs a SAVEPOINT, the statement and a RELEASE:
  9.5 ms (median; worst 17) for the player with the most solo times (2,808), 4.3 ms for the one with the most pair and team
  results, on the dev copy. The whole daily fit with v12 takes 2 minutes there; PHP memory peaks at
  570-620 MB (in the candidate's own steps, not in v12's), resident memory at 630-750 MB (606 MB without v12's fit). The Picker's SQL twin does not change (first tries keep their centre).
- **The card:** `PuzzlingBreak` - 30+ days without any sign of the player - is a value of its own next to `SolveBreak` (2+ months
  since this puzzle), said only for `AWAY_COUNTING_VERSIONS` (12), never to another member, never on a back-dated solve, and
  only when the break alone made this range 5 % wider or more and the range is no narrower than the one it was built on
  (`RecapPredictionCards::awayDaysThatCounted()`, prediction-feel.md 11b). Both apply: the break from puzzling is said.

**Measured** (dev copy of production to 2026-12-12; the PHP fit before each cut, the solves after it; against v11 / v7; 95 %
intervals over players). 03-01 is the **holdout**: the finished PHP version ran on it once, after every choice, and once more after the review
(the numbers below: a break without recorded results in it, only solves recorded before the cut fitted - the latter moves nothing by
more than 0.01 %). Not a perfect one: the lab (E12) had opened it once before, also after its choices, and v11's own terms were checked on it:

| | 2026-09-01 | 2026-06-01 | **2026-03-01 (holdout)** |
|---|---|---|---|
| repeats: typical miss | −1.6 % [−1.9, −1.4] | −1.3 % [−1.7, −1.0] | **−1.2 %** [−1.6, −0.9] |
| repeats: quality of the ranges (pinball) | −1.8 % | −1.7 % | **−1.4 %** [−1.8, −1.1] |
| … 60+ days since the puzzle, puzzling meanwhile | −3.0 % | −2.5 % | **−2.1 %** [−2.9, −1.5] |
| … away from everything 30+ days | −2.2 % (n 320) | −2.7 % (n 272) | −2.3 % [−5.9, +1.5] (n 229) |
| … their ranges hold 50 / 80 | 42 / 69 → 49 / 78 | 47 / 78 → 58 / 86 | **48 / 69 → 57 / 79** |
| … the first results after a break hold | 44 / 75 → 49 / 81 | 45 / 77 → 50 / 80 | **47 / 78 → 54 / 81** |
| first tries: quality of the ranges | −0.17 % | −0.23 % | **−0.18 %** [−0.24, −0.13] |
| … away 30+ days hold | 49 / 74 → 50 / 76 | 48 / 78 → 49 / 79 | **46 / 76 → 48 / 79** |
| players (20+ solves) whose 80 % range holds under 65 %: first tries | 4.1 → 2.3 % | 6.1 → 3.3 % | **4.3 → 3.1 %** |
| … repeats | 2.9 → 1.1 % | 4.4 → 2.2 % | **3.0 → 2.1 %** |

On a 50-minute puzzle the repeats' gain is a few seconds for a typical player, and minutes for the few we always miss the same
way. The centre's break term is small but has the same sign on every cut (away 30+ days −1.6 % [−3.2, −0.05] on the three together, n 821;
−1.4 % [−3.2, +0.5] on the two choosing ones), so it stays; without the break's width the ranges after a break hold 7 points less.

How to evaluate: `evaluate-predictions --own-record --fit-before=…` (stored rows; each part left out in turn). It does not
repeat the table: only v12 is fitted before the cut there, the stored v7 / v11 rows under it are today's fit's, while the table
fitted everything before the cut. On the dev copy with 2026-09-01 it prints −1.33 % (miss) and −1.61 % (ranges) for repeats and
−0.22 % (ranges) for first tries - expect about that on production. Production
steps: prediction-history.md "Production run for v12"; the open steps: `docs/TODO.md` "v12 - the player's own record". The
lab: E12 in `docs/features/insights/ai-opportunities/10-gap-experiments.md`.

#### Candidate v13 (2026-12-15): how a player's times usually change - shown since 2026-12-15

v13 takes **v12's finished repeat** and moves it (centre and ranges together) by three small things it knows about the player. A first try is
v12's: no row 13, shown as 12. No new table, no migration.

ln v13 = ln v12 + a + β · terms, one set of coefficients per gap group (under 30 days, 30-59, 60+ on a later try, 60+ on a second try), the
shift within ±25 %. A *change* = ln(time ÷ the last time on the puzzle); the *usual* one is everybody's mean for the kind of repeat: the gap (under 30, 30-59, 60+) × the
second try, a later one, one after 10 or more solves (with under 50 of those in the window: the later tries' mean).

| Term | What it says |
|---|---|
| `unknown`, `faster`, `slower` | the player's usual change (their last 60 repeats of the same length of gap, half-life 15, shrunk by 5 toward everybody's) minus the change v12 expects. Split: the part that does not rest on their own repeats yet, and the part that does, toward a faster and toward a slower time |
| `own_slope` | when v12 expected a smaller (or larger) change than usual, how did its misses go with that **for this player**? A shrunk slope per player. v11's first-try view pulls a repeat up on a hard puzzle; for a player who is never slowed by it the slope takes the pull back |
| `v12_to_v7` | how far v8 - v12 together moved the prediction away from v7's, which starts from the last time alone: they go a little too far |

**There is no cap:** v13 can still say "slower than last time". It does so less often than v12 on later tries (12.5 → 10.4 % of them on the three cuts below), but not on second
tries (0.95 → 1.08 %).

- **Known then** = v12's rule: strictly before in (solved, tracked) **and** recorded no later. One walk over the player's solves (`UsualChangeHistory`) and one
  definition (`UsualChange`) for the fit (`UsualChangeRecalculator`), live (`GetPlayerUsualChange`) and the backfill (`UsualChangeReconstructor`);
  `ShownModelV13Test::testTheLivePredictionTheReconstructionAndTheFitAgree()`, and one pass from nothing = v12 first, then v13.
  A page has no such moment: everything stored counts, also a solve dated after now (midnight of a day that has not begun in UTC), 0 days ago.
  On real rows too: 1,195 stored repeats of the dev copy, 95 of them solved in the same second as another result and 400 after 10+ solves, computed again as an add = the same second, every one.
- **Inputs:** the stored `candidate` rows 12 and 7 of the player's repeats (`UsualChangeSql`), never the shown columns. A repeat without one of them is no past
  repeat, but it is the puzzle's last solve.
- **Fit:** `FitUsualChangeModel`, in its own message and transaction after v12's (same daily command), solves of the last 540 days (half-life 180), Huber; its own
  `prediction_model_fit` row, version 13. Nothing is written while under 95 % of the repeats have their row 12 or a gap group has under 500 rows; a fit that cannot be
  right is refused (`UsualChangeModel::problem()`: a coefficient beyond ±2 or an intercept beyond ±0.03; measured: −0.1 to 1.1 and within 0.005). Both are a
  warning at most, the last fit stays. v13 counts as fitted only while v12 does.
- **Failures:** live in a savepoint of its own after v12's, which keeps every row up to 12; "failed" (v12 failing under it, or an unreadable fit too) is not "none": no
  closing row, the next backfill tries again, pending while v13 is the shown one. A page shows v12 while the fit cannot be read.
- **Switch:** `PREDICTION_SHOWN_MODEL=v13`, production since 2026-12-15 22:39 (`.env` stays `v3`): `effective()` V13 → V12 → …, `shownRowsSql()` = a time's row 13, else v12's whole rule.
- **Cost:** one statement per player. An add reads only the puzzles solved more than once: with its SAVEPOINT and RELEASE 3.6 ms (median; the first, cold one
  29) for the player with the most solo times (2,807) on the dev copy, 1-3 ms for the others tried. The puzzle page, the lists and the estimates run it only at v13, whole history:
  12 ms for that player. The daily fit with v13 took 3 minutes there (v13's own step 15 s), 328 MB PHP, 608 MB resident.

**Measured.** The form was chosen on the months 2025-09 - 2026-02 and frozen with its pass rule; then each month 2026-03 - 2026-11 was predicted by a fit on what was
solved and recorded before it (v12 = the stored rows, 80,261 repeats). Not a perfect holdout: the first of the three terms had been looked at on the cuts 06-01 and 09-01 and
on December in E13, and the mean of its own after ten solves was added after a review had found v13 too fast there on these same nine months. Typical miss against v12,
95 % intervals over players:

| | all repeats | second tries | later tries | after 10+ solves |
|---|---|---|---|---|
| nine months | **−1.47 % [−1.64, −1.30]** | −0.35 % [−0.53, −0.18] | −2.84 % [−3.17, −2.54] | −1.60 % [−2.88, −0.56] (n 2,718) |
| December (n 3,572) | −1.31 % [−2.13, −0.46] | −0.42 % [−1.40, +0.49] | −2.42 % [−3.81, −1.05] | −3.00 % [−7.24, +0.97] (n 136) |

Better in 9 of 9 months (−0.9 to −1.7 %). Each part is needed (measured before the tenth-solve mean): without `v12_to_v7` the gain is 0.9 points smaller, without the deviation
0.8, without the slope 0.24.

**After many solves** the times hardly fall any more. With one usual change for all later tries v13 pulled them toward a faster time: for 10+ earlier solves real times were 0.3 % over
v12's prediction, 1.9 % over v13's. With a mean of their own 0.6 %, and the miss went from −0.8 to −1.6 %. After 6-9 solves v13 still says a little too fast (v12 −0.4 %, v13 +1.0 %),
with a miss 3.3 % smaller than v12's.

Those v7 and v12 rows come from later fits, so it was repeated in PHP with **everything, v7 to v13, fitted before the cut** (`tools/e14`):

| against v12, the 3 months after the cut | 2026-09-01 | 2026-06-01 | 2026-03-01 |
|---|---|---|---|
| all repeats | −1.51 % [−1.75, −1.27] (n 28,114) | −1.58 % [−1.88, −1.29] (n 25,419) | −1.51 % [−1.80, −1.23] (n 26,619) |
| … under 30 / 30-59 days | −1.75 / −1.30 % | −1.82 / −0.87 % | −1.68 / −1.69 % |
| … later tries 60+ / second tries 60+ | −2.04 / −0.61 % | −2.51 / −0.64 % | −2.22 / −0.41 % [−0.92, +0.07] |
| … after 10+ solves | −2.05 % [−3.74, −0.46] | −0.75 % [−2.46, +0.87] | −0.93 % [−2.72, +0.35] |
| quality of the ranges (pinball) | −1.38 % | −1.34 % | −1.23 % |
| ranges hold 50 / 80 | 49.6/80.0 → 50.3/80.6 | 50.8/80.8 → 51.6/81.5 | 49.9/80.0 → 50.8/80.5 |
| … the tenth it moves most | 45.6/75.7 → 50.3/78.6 | 45.3/76.5 → 50.8/80.3 | 44.6/75.7 → 49.9/79.7 |

On a 50-minute puzzle this is a few seconds for a typical player and minutes for the few v12 always expects too little of.

How to evaluate: `evaluate-predictions --usual-change --fit-before=…`. Only v13 is fitted before the cut there, the stored v7 / v12 rows under it are today's fit's: 2026-09-01 on the dev copy
prints −1.33 % (miss) and −1.29 % (ranges), production the same day −1.37 % and −1.32 % (31,802 repeats, every gap group better). Production steps: prediction-history.md "Production run for v13";
what was tried and left out: E14 in `docs/features/insights/ai-opportunities/10-gap-experiments.md`.

### Pair and team predictions - v1 side by side (2026-10-27), v2 shown since 2026-12-12

The solo columns of a pair/team result stay empty (`predictable` NULL); its shown prediction is the `group_shown` row of
model v2 (../pair-team-predictions/README.md "As built (step 3)"). Version 1 below was never shown itself: predictors `group` and `group_baseline` of `solving_time_prediction` (storage, the daily command, the switch:
[prediction-history.md](prediction-history.md) "Pair and team predictions"; the pair/team = the exact set of people,
[pairs-and-teams/README.md](../pairs-and-teams/README.md)). `Group\GroupPredictionModel` (pure), version 1:

**ln t̂ = ln c(size, first try / repeat, unknown members) + ln D + ln 1/R + s + o**

- **R - the members' paces as of the solve.** Σ 1 / (paceᵢ × e^driftᵢ) of every registered member with a pace at the
  piece count **before** the solve (`PaceTimeline::paceBefore()` - rules 1 and 2; never the first pace that a player's
  later rows give, which GroupExpectation's `paceAt()` uses) with the drift of their own row (an interpolated pace has
  none). **Unknown members** - guests, and players without a pace there - count with the known members' mean rate
  (R × members ÷ known); the coordination constant has a bucket per unknown count (0 / 1 / 2+) and the synergy carries
  the rest (their pace is a constant of the pair/team). A result with nobody known, unboxed, or on a secret puzzle is
  not predicted (~15 % of pair/team results: 11.4k of 74k on the copy have no member with a pace).
- **D - the shown difficulty as of the solve** (`Group\GroupDifficultyTimeline`, pinned equal to
  `PredictionEngine::difficultyAt()`): the median index from 5 indices on, 1-4 indices shrunk toward the picture estimate
  with the shown fit's τ, none: the estimate alone (`image`), else the average puzzle (`none`). *Why not the candidate
  v4's difficulty:* v4 gains ~0.003-0.005 of error on solo first tries at k ≥ 5, while a pair's/team's own error is
  ~0.11-0.18 (synergy, unknown members); the v4 posterior needs the whole first-attempt set, the noise model and its
  evidence in memory (334-360 MB) - the shown rule as of any moment costs ~10 MB (the puzzles with a pair/team result
  only, streamed a puzzle at a time). Worth revisiting when v4 is shown.
- **c** = the median of t ÷ (D ÷ R) per size (2 / 3 / 4+) × first try / repeat × unknown members on the fit window
  (GroupExpectation's rule; ≥ 30 results, else the bucket without unknown members, else the seed). Copy, fit < 2026-06:
  pairs 1.185 first / 1.074 repeat, with one guest 1.361 / 1.243; teams of 4+ 1.390 / 1.324, with 2+ unknown 1.641.
- **s - the pair's/team's synergy, as of the result:** its earlier residuals (ln t - the rule), fading with a half-life
  of 180 days, shrunk toward its **members' offsets** with a pseudo-count κ: (Σ fade·r + κ·m) ÷ (Σ fade + κ). m = the mean
  over its registered members of their residual sums ÷ (count + 5) - like with like: over their other all-known
  pairs/teams for an all-known one, over all their pairs/teams for one with an unknown member (the guests they bring are
  part of it). κ by a grid on the fit window's last 91 days of first tries, one for all-known pairs/teams and one for
  those with an unknown member: copy 12 / 1 (fit < 2026-06), 50 / 1 (fit < 2026-04) - for all-known ones the members'
  pooled offset (which includes this pair's own results, shrunk with 5) is the stronger evidence, so the pair-specific
  part is shrunk hard; with an unknown member it is the pair/team itself that has to learn the guest's pace.
- **o - centre offsets** (median residual after s, shrunk n ÷ (n + 200)): per the pair's/team's experience (earlier
  results 0 / 1-2 / 3-9 / 10+: a new pair/team +1.9 %), the difficulty's source (image +1.3 %, shrunk +1.1 %) and whether
  it was at an event (-2.5 %).
- **A repeat after the same pair's/team's own earlier time on the puzzle** = that time × 0.90 (fitted, 3.4k samples).
- **Windows:** the residual's scale per factor level, fitted by raking (kind, difficulty source - no difficulty at all
  counts as picture-only -, unknown members, experience, size: a new pair/team ×1.36, 2+ unknown ×1.24, rated puzzle
  ×0.93), the 10/25/75/90 % quantiles of
  the scaled residual per kind (first try / repeat / own earlier time) - all on the fit window's sequential, as-of
  residuals.

The reference `group_baseline` is **the existing global-constant rule** (GroupExpectation: c(size, first / repeat) ×
difficulty ÷ Σ 1/pace, no drift) as of the solve - paces before it, constants fitted on the fit window - only where it
can predict (every member registered with a pace, a rated puzzle: 33 % of first tries); its window = quantiles of its
residual per size.

**Measured - `myspeedpuzzling:evaluate-group-predictions --fit-before=` on a read-only copy of production (2026-10-27):**
fitted on everything solved before the cut, every result after it predicted as of its moment. Error = mean |ln(actual ÷
predicted)|; "rule" = the model's own coordination rule alone (c × D ÷ R with its buckets - no synergy, no offsets);
"existing rule" = the reference on the results it can predict, with the model's error on the same results.

| group (fit < 2026-06-01) | n | rule | **model** | 50 / 80 % hits | 50 % width | existing rule vs model (n) |
|---|---|---|---|---|---|---|
| first tries | 7,951 | 0.1523 | **0.1275 (−16.3 %)** | 49.8 / 79.4 | 20 % | 0.1037 vs **0.0885** (2,597) |
| pairs | 5,781 | 0.1396 | 0.1181 | 50.1 / 79.9 | 18 % | 0.1015 vs 0.0866 |
| teams of 3 | 302 | 0.1890 | 0.1646 | 49.3 / 77.1 | 27 % | 0.1200 vs 0.0976 (41) |
| teams of 4+ | 1,868 | 0.1857 | 0.1505 | 48.8 / 78.3 | 25 % | 0.1242 vs 0.1063 |
| experience 0 (a new pair/team) | 1,307 | 0.1979 | 0.1882 (−4.9 %) | 49.3 / 79.1 | 31 % | 0.1141 vs 0.1040 |
| experience 1-2 | 1,188 | 0.1815 | 0.1395 (−23 %) | 47.9 / 79.8 | 22 % | 0.1143 vs 0.1038 |
| experience 3-9 | 1,591 | 0.1583 | 0.1214 (−23 %) | 48.4 / 79.3 | 19 % | 0.1080 vs 0.0901 |
| experience 10+ | 3,865 | 0.1255 | 0.1057 (−16 %) | 51.0 / 79.5 | 18 % | 0.1006 vs 0.0849 |
| every member known | 3,973 | 0.1151 | 0.1080 | 50.0 / 79.2 | 16 % | 0.1037 vs 0.0885 |
| one unknown member | 2,974 | 0.1763 | 0.1356 (−23 %) | 49.8 / 80.0 | 21 % | - |
| 2+ unknown members | 1,004 | 0.2286 | 0.1805 (−21 %) | 48.4 / 78.8 | 31 % | - |
| difficulty from 5+ solves | 4,953 | 0.1318 | 0.1081 | 51.5 / 81.3 | 18 % | |
| 1-4 solves (shrunk) | 1,548 | 0.1710 | 0.1425 | 50.5 / 78.5 | 24 % | |
| the picture alone | 1,327 | 0.1970 | 0.1735 (bias +2.1 %) | 44.2 / 74.7 | 26 % | |
| no difficulty at all | 123 | 0.2629 | 0.2220 | 31.7 / 65.8 | 30 % | |
| at an event | 1,585 | 0.1610 | 0.1366 | 47.8 / 77.2 | 22 % | 0.0966 vs 0.0860 |
| repeats | 6,602 | 0.1361 | **0.1056 (−22 %)** | 50.8 / 80.5 | 16 % | 0.1118 vs 0.0920 (3,608) |
| after the pair's/team's own time | 1,143 | 0.1481 | 0.0901 | 47.2 / 77.5 | 13 % | 0.1358 vs 0.0890 |

A second split (fit < 2026-04-01, 11,726 first tries, 9,518 repeats) agrees: first tries rule 0.1500 → **0.1261
(−15.9 %)**, hits 50.3 / 80.2; existing rule 0.1018 → 0.0871 on its 3,830; new pairs/teams 0.1944 → 0.1849; one
unknown member 0.1737 → 0.1342; events 48.9 / 78.8; repeats 0.1350 → 0.1056, hits 51.2 / 80.2. Known misses (both
splits): the picture alone is biased (+2 %) and a bit narrow (44-46 / 75-76), no difficulty at all 31-32 / 64-66
(123-128 results, scaled like picture-only puzzles - too few for a level of their own).

**Every part kept only if both splits confirmed it** (`--off=<part>`, first tries; the model 0.1275 / 0.1261):

| part | without it | kept |
|---|---|---|
| synergy | 0.1516 / 0.1493 | yes - the whole gain |
| members' drift on their paces | 0.1282 / 0.1268 | yes |
| members' offsets as the synergy's prior | 0.1286 / 0.1272; new pairs/teams 0.1955 / 0.1920 (vs 0.1882 / 0.1849) | yes |
| fading (half-life 180 days) | 0.1285 / 0.1274 | yes |
| centre offsets (experience, difficulty source) | 0.1280 / 0.1266 | yes |
| event offset | 0.1280 / 0.1266; events 0.1390 / 0.1353 (bias −3.2 % → −0.7 %) | yes |
| event window scale | events' 80 % hits 76.8 → 74.1 / 78.1 → 75.4 (narrower where it was narrow already) | **no** |
| a repeat from the own earlier time | repeats 0.1108 / 0.1107 (vs 0.1056 / 0.1056) | yes |

(Before the "like with like" member prior the offsets came from every result alike: overall the same, all-known
pairs/teams 0.1094 / 0.1066 vs 0.1080 / 0.1052; members' offsets from all-known results only: new pairs/teams 0.1915.)

**The synergy, as of each solve** (F7 of the data-mining review measured it against current baselines: split-half 0.84,
SD of pair means 0.14): split-half correlation of each pair's/team's odd vs even results' mean residual against the as-of
rule, pairs/teams with 8+ results, whole history:

| results | pairs/teams | split-half | Spearman-Brown | SD of the means |
|---|---|---|---|---|
| pairs, 500 pieces, first tries, every member known (F7's subset) | 325 | 0.69 | 0.82 | 0.066 |
| every member known | 743 | 0.78 | 0.87 | 0.082 |
| with unknown members | 880 | 0.89 | 0.94 | 0.169 |
| all | 1,547 | 0.87 | 0.93 | 0.134 |

So with as-of paces the pair effect of all-known pairs is about half F7's spread (0.066 vs 0.14 - a stale member pace
inflated it) and still reliable (0.82); where a guest is in, the synergy also holds the guest's pace - twice the spread.

**Isolation and cost.** Nothing of it runs in the shown model's jobs or on the add-time / edit path: an added pair/team
time costs no statement whatever the switch says. One command of its own, `myspeedpuzzling:fit-group-prediction-model`
(daily, its own process and transaction): loads every pair/team result (`Group\GroupResultSetLoader` - the pace
history with its rows' drift through a cursor, the qualifying first attempts of the puzzles with a pair/team result a
puzzle at a time, ~74k results as plain columns), predicts what has no row yet with yesterday's fit, refits, writes its
own tables. Reads the shown fit's τ; writes nothing the shown model reads (`GroupPredictionRowsTest` snapshots the
shown predictions, every other predictor's rows, the coordination constants, the fits, the difficulty and the pace
history before and after). Peak resident (prod settings, production copy): the evaluation (one fit, three replays)
251-296 MB, 37 s loading + 10 s fitting; the daily job's first fill 293 MB, 68 s (74,354 times, both predictors) -
under the ~350 MB the 512 MB container leaves.

#### Model v2 (2026-12-11) - the shown pair/team model since 2026-12-12

Design, hypotheses and the pass criteria fixed before running: [pair-team-predictions/README.md](../pair-team-predictions/README.md);
every number: [pair-team-predictions/evaluation.md](../pair-team-predictions/evaluation.md).
`GroupPredictionModel::MODEL_VERSION` 2 = v1 + five parts, each switchable (`GroupModelParameters::V2_PARTS`; a v1 fit
has none of them, so v1 = v2 with every part off - reproduced bit for bit). Parts the evaluation did not keep are in
`GroupPredictionModel::KILLED_PARTS` and off in the daily v2 fit; the evaluator can still switch them on.

- **sizes (H1, kept):** c per actual size 2 / 3 / 4 / 5 / 6+ (× first try / repeat × unknown members), a bucket with
  fewer than 30 results from **ln c = a + b ln size** fitted per first try / repeat × unknown members (weighted least
  squares over the buckets), then the bucket without unknown members, then the seed. Size 6+ first tries were +19-21 %
  slow in v1 (50 % hits 25-29 %); now +2 % at 10-27, 51 % hits.
- **window levels (H5, kept):** the window scale gets size 2 / 3 / 4 / 5+ (v1: 2 / 3 / 4+) and kind × experience as
  raking levels; the tails (10 / 25 / 75 / 90 % quantiles of the scaled residual) per kind **and tercile of the scale**
  (`scaleBands`), so an uncertain prediction gets the tails of uncertain ones. A puzzle without any difficulty stays
  scaled like a picture-only one (a level of its own fitted narrower: the fit only sees old puzzles that never got an
  estimate).
- **rough:** every v2 prediction carries its expected error (mean |scaled residual| of its kind and band × its scale,
  `meanAbsoluteZ`); rough = above 0.15 (21-28 % of first tries, error 0.19-0.21 against 0.11-0.12) - the forward
  contract's `LineUpEstimate::rough`. In the window bucket as a sixth part (`kind|eX|uN|source|size|rough|firm`).
- **knowers (H2, killed):** members who had solved the puzzle before the solve, any way (`GroupResultSetLoader::knowers()`
  - strictly before by (solved, tracked), never the solve itself), as kinds none / some / all (and "first try somebody
  knew"). Neutral on first tries; helps repeats 1-2 %.
- **puzzle (H3, killed by the bar - Jan's call):** a per-puzzle "splits well" offset from earlier non-event pair/team
  residuals after synergy and offsets, strictly earlier by (solved, tracked), fading with the synergy's half-life, shrunk
  with κp fitted on the validation window. −2.7 … −4.2 % on first tries, but one slice of 70 results +1.9 % (and
  repeats +1.0 % at 10-27).
- **calibration (H5, killed):** the scale's out-of-period factor per slice level from the same model fitted 91 days
  earlier - noise, worse windows on every split.
- **H4** (base from the members' shown v7 predictions as of the solve) **killed on cost**: the only as-of path,
  `PredictionReconstructor::reconstructUnsaved()`, costs 300 ms per member and result (~95 s a day, the limit 18 s).

Measured (fit before 2026-04-01 / 06-01 / 10-27, first tries): v1 0.1295 / 0.1318 / 0.1488 → v2 **0.1280 / 0.1301 /
0.1424**; windows: slices with n ≥ 200 outside 47-53 % / 77-83 %: v1 8 / 12 / 14 → v2 5 / 6 / 8 (the bar - none - is
not met; worst: first tries of a puzzle without any difficulty, 35-39 % / 61-64 %). Against v1's stored live rows
(Nov-Dec): first tries 0.1498 → 0.1416, 46.7 / 75.8 → 48.6 / 77.3 %.

**Both versions side by side.** The daily job reads the stored state once, then per version (`GroupPredictionModel::VERSIONS`):
writes what changed with that version's previous fit, refits (`GroupModelRecalculator::partsOff()`), and on a version's
first fit writes all its rows as reconstructed. One `group_prediction_fit` row per version; one
`group_prediction_input` row per time (the fingerprint carries `FINGERPRINT_FORMAT`, not the model version, so v1's
stored fingerprints stay valid); live or reconstructed per version is read from that version's own rows
(`GetGroupPredictionInputs`). Cost (prod settings, a dev copy, warm cache): the daily job 8.5-8.9 s / 364 MB (v1
alone) → 19 s / 394 MB (both; the first run 28-46 s / 397 MB with 84,083 v2 rows) - in `messenger-consumer`'s 512 MB.

`evaluate-group-predictions`: `--fit-before` takes several dates (one load), `--variant` (`v1`, `v2`, `shipped`, each
with `-part` suffixes), `--ablation` (v1, v2 and v2 without each v2 part), `--live` (the same times' stored v1 live
rows next to the replay), `--json`.

#### The forward path (step 2, 2026-12-11) - "this line-up, these puzzles, now", read by the puzzle page, lists and the Picker

Contract and decisions: [pair-team-predictions/README.md](../pair-team-predictions/README.md) "Contract between the
forward path (step 2) and the UI (steps 4-5)". `Services\Insights\GroupLineUpEstimateSource` implements
`LineUpEstimateSource`: `estimatesFor(viewer, lineUp, puzzleIds)` and `estimatesForLineUps(viewer, lineUps, puzzleId)` -
**one statement** per call whatever the number of line-ups and puzzles (`Query\GetLineUpEstimateInputs`, built by
`Group\GroupForwardInputs`).

- **One calculator.** `GroupPredictionModel::predictRow(parameters, GroupRowInputs)` is the per-result prediction - the
  replay calls it for every result, the forward path once per line-up × puzzle; SQL only fetches inputs. The fit's
  `off` list is honoured there, so H3 is still one constant (`KILLED_PARTS`). Refactoring the replay onto it kept every
  replay column bit for bit (v1, shipped v2, every part, shipped + H3 on a varied synthetic set).
- **State the daily job stores** with the v2 fit (`GroupForwardStateWriter`, same transaction as the fit, DELETE +
  multi-row INSERT of the version - a bulk write): `group_prediction_team_state` (per pair/team: results, faded weight
  and residual sums **as of its last result**, that moment - the reader fades them to now with the fit's half-life,
  exact), `group_prediction_member_state` (per member: residual sums and counts over all their pairs/teams and over the
  all-known ones - the synergy prior, shrunk at read time), `group_prediction_puzzle_state` (H3's per-puzzle sums, only
  while the part is on). Sums, never finished effects: `GroupPredictionModel::forwardState()` = the replay's own loop
  after the last result (`GroupForwardStateParityTest`: a result appended now gets the same centre, window, kind and
  rough from the replay and from `predictRow()` on the stored state, bit for bit, every kind and size, H3 off and on).
- **Read live** (as of the call): the members' rates (their latest `player_pace_history` rows per piece count, drift
  included, through `PaceTimeline` + `GroupResultSetLoader::rates()` - the loader's own code: rules 1 and 2,
  interpolation across counts, unknown members = guests and players without a pace counted at the known members' mean
  rate); the puzzle's shown difficulty (`puzzle_difficulty`: k, Σ ln index, score) and picture estimate; first try =
  **no registered member has any result of the puzzle** (any way: solo, pair/team, with or without seconds, suspicious
  or not - GetGroupPredictionResults' member rule), else repeat; own = the line-up's latest earlier result the model
  could predict (boxed, timed, not suspicious, some member with a pace before it) → its time × the repeat ratio; event
  offset = "elsewhere" (a forward estimate is never at an event). Secret puzzle → missing; no member with a pace →
  missing; no v2 fit → nothing (never v1); a window the fit cannot give → missing.
- **`rough`** = expected error (mean |scaled residual| of the kind and scale band × the scale) > `ROUGH_ERROR` 0.15, or
  no expected error. **`basis`** = `own_time` for an own repeat, `together` when the line-up has results in the stored
  state, else `members`. **`resultsTogether`** = the line-up's printed count, handed in by the caller
  (pair-team-predictions README, "One "together" count").
- **Privacy.** The caller passes only line-ups the viewer may see (`ViewerLineUps`); the statement answers nothing for
  a line-up without the viewer or with a block either way between the viewer and a member (the second lock). Only one
  number per line-up × puzzle leaves the source - never a member's pace or offset.

**What lags, and by how long.** Live at every call: paces (as fresh as `player_pace_history`, i.e. the 15-minute batch
after a solo solve), the puzzle's difficulty and picture estimate (same batch), first try / repeat and the own earlier
time (the moment a result is saved), secret, blocks. Nightly (the daily job, `56 4 * * *` on lily): the fit, every
pair's/team's synergy sums and results count (`resultsTogether`, `basis` together vs members), the members' offset sums
and H3's puzzle sums. So a pair's result saved at 10:00 moves its own-time estimate at once, its synergy and
"N results together" at the next 04:56 run (up to ~19 h; a result back-dated into the past joins the sums the same way).
Against the replay (what the next run would store for a result saved now) the only other differences are D (the replay
reads `GroupDifficultyTimeline` - the plain median of the indices known before; the forward path the stored
`puzzle_difficulty` score, which a censored first try can move, `README "Unfinished results"`) and the float order of
member sums (sorted ids vs member order, ≤ 1e-15).

Parity on a copy of the dev database (`myspeedpuzzling:check-group-forward-parity`, read only; 2026-12-12): 400
line-ups with a result in the last 60 days, each probed on its own puzzles (own), its members' solo puzzles (repeat)
and three recent puzzles of other line-ups (first try or repeat by the rule above) - the forward path (statement +
stored state) against what the replay would feed a result added now (the loader's pace and difficulty timelines, the
replay's own end state). |Δ ln| of the centre and of every window edge:

| kind | size 2 | 3 | 4 | 5 | 6+ | median / p95 / max | above 1e-6 |
|---|---|---|---|---|---|---|---|
| first try | 731 | 102 | 250 | 20 | 32 | 0 / 1.8e-10 / 3.2e-10 | 0 |
| repeat | 691 | 156 | 433 | 58 | 77 | 0 / 0 / 5.5e-3 | 2 (the stored `puzzle_difficulty` ≠ the replay's timeline: k, Σ ln or score) |
| own earlier time | 960 | 51 | 175 | 25 | 65 | 0 / 0 / 0 | 0 |

Rough never differs; nothing is missing on one side. With H3 on (a v2 fit without `puzzle` in the off list, its
10,690 puzzle sums stored; 2,493 of the probes carry a puzzle offset) the table is the same. The ≤ 3e-10 is float noise (the scaling exponent and member sums
read back from SQL).

Forward population (the 20 most active pairs of the last year × up to 200 unsolved puzzles of their members'
collections and wishlists - 647 estimates, all first tries): every one shown, none rough, 2.8 % without any difficulty
(the average puzzle), 16.7 % from the picture alone; nothing missing (no secret puzzle among them). The statement
(EXPLAIN ANALYZE, planning + execution, a dev copy, warm; median of 12 pairs): 1 puzzle 2.1 ms, 50 puzzles 3.7 ms
(max 7.2), 200 puzzles 9.1 ms; the chooser's call (one viewer's 8 most recent line-ups × 1 puzzle, 12 players) 4.4 ms
(max 5.6). On the same copy under a host load of 15-19 an earlier run measured 13 / 18.5 / 44 ms - the members' pace
rows, their known puzzles and the line-up's own earlier results are read by player / team, so the cost grows slowly
with the puzzles and the line-ups. A fit without its stored state (the deploy, before the job's first run) answers
nothing.

Cost: the daily job with the state write (prod settings, the copy): the state write 0.8-1.8 s (10,913 teams, 3,696
members, with H3 10,690 puzzles), resident peak 370-416 MB over four runs (394 MB before) - in `messenger-consumer`'s
512 MB with ~100 MB to spare. The wall times on that host (load 10-19, three other sessions) were 114-214 s and say
nothing; in one process on the same set the refactored fit costs +3-12 % and the replay ×1.3-2 against main's code
(the replay builds one `GroupRowInputs` per result) - about +1-2 s on the 19 s measured before.

### Requirements

- Personal: At least 1 prior solo solve on the same puzzle
- Statistical: a pace for the piece count (own, interpolated, or the 500-scaled one of a thin-size rule) and at least
  one difficulty index (or a prior, side by side only)

### Example (Personal, N=1)

- Player's 1st attempt: 65 minutes
- Player's personal 1→2 ratio: 0.87 (13% improvement)
- Gap: 2 weeks (bucket: lt30d)

```
Predicted time: 65 × 0.87 = 56.55 → ~57 minutes
Likely window (50 %): 57 × exp(q25 σ) … 57 × exp(q75 σ), σ from the player's repeat spread
Display: the white box "Our prediction 54–61 min" on the zones (docs/features/insights/prediction-feel.md)
```

### How windows are shown

Never raw: `Value\PredictionWindow` rounds the ends (nearest minute when the window is under 20 min wide, else the
nearest 5 min under 1 h / 10 min from 1 h on; ties inward, at least one step, never outward), `PredictionWindowFormatter`
writes "57–64 min", its `compact()` the short form for the box and the lists ("53–58 min", "1:50–2:02 h"). The range is
the prediction, on friendly zones before and after the solve, without odds
([prediction-feel.md](../insights/prediction-feel.md), decision 15). The full rule, examples and every surface: [prediction-history.md](prediction-history.md) "How windows are shown".

---

## Skill Improvement Chart

Monthly snapshots of player baseline and tier for historical tracking.

### Computation

For each month in the player's history:
1. Compute the weighted median using data up to that month's end
2. Record baseline, tier, and percentile

### Display

Line chart showing baseline over time, with tier boundary lines overlaid. Enables users to see their progression:

```
Jan 2025: 68 min (Intermediate)
Jul 2025: 58 min (Expert)
Mar 2026: 52 min (Expert)
```

---

## Minimum Thresholds Summary

| Feature | Requirement |
|---------|------------|
| Player baseline | 5 distinct first-attempt solo solves per piece count |
| Puzzle difficulty | 5 qualifying indices from different players |
| Player skill tier | 10 qualifying puzzles with 20+ first-attempt solvers each |
| MSP-ELO entry | 20 first attempts + 50 total solves within 24-month window |
| Memorability | 8 players with 3+ attempts |
| Skill sensitivity | 20 qualifying indices |
| Predictability | 20 qualifying indices |
| Box dependence | 10 unboxed + 5 boxed solvers |
| Player improvement ratio | 3 puzzles with that transition (cross-piece-count) |
| Personal prediction | 1 prior solo solve on the same puzzle |
| Statistical prediction | a pace for the piece count + 1 difficulty index (shrunk below 5; a prior alone side by side only) |
| Brand × pieces prior | 5 indices of other puzzles of the brand at the piece count |
| Window bucket of its own | 200 samples in the fit window (else a less specific bucket) |
| Improvement ceiling | 20 solvers |

---

## Configuration Constants

### Player Baseline
| Constant | Value |
|----------|-------|
| Min solves | 5 |
| Decay plateau | 3 months |
| Decay rate | 13.5 |

### Player Skill
| Constant | Value |
|----------|-------|
| Min qualifying puzzles | 10 |
| Min solvers per puzzle | 20 |
| Difficulty blend | 0.5 |
| Diff confidence threshold | 50 |
| Decay plateau | 6 months |
| Decay rate | 24 |

### MSP-ELO
| Constant | Value |
|----------|-------|
| Portfolio cap | 100 |
| Window | 24 months |
| Decay plateau | 3 months |
| Decay rate | 30 |
| Min first attempts | 20 |
| Min total solves | 50 |
| Min solvers per puzzle | 20 |
| First-attempt weight | 0.75 |
| Difficulty blend | 0.5 |
| Diff confidence threshold | 50 |

### Improvement Ratios
| Constant | Value |
|----------|-------|
| Max transition | 4 (4 = "4+") |
| Player min samples | 3 |
| Ratio outlier bounds | 0.1–5.0 |
| Gap buckets | lt30d, 1_3m, 3_12m, gt12m, all |
| Default ratio | 0.90 |

### Time Prediction
| Constant | Value |
|----------|-------|
| Safety floor | best_time × 0.70 |
| Holt's blend cutoff | N ≥ 6 (pure Holt's) |
| Drift | last 10 residuals, each clipped at ±0.5, ÷ (n + 5) |
| Spread | last 20 residuals clipped at ±0.5, + 5 × 0.13² pseudo-residuals |
| Prior pseudo-count | 20 indices (BrandPiecesPrior), τ fitted daily (default 1.0) |
| Minimum sigma | 0.045 |
| Fit | daily (`fit-prediction-model`), on the last 12 months |
| Model version | 3 = the statistical model; shown on production: 12 (`ShownPredictionModel`) |

---

## Visibility Rules

| Data | Public | Members Only |
|------|--------|-------------|
| Median time | Yes | -- |
| Solver count | Yes | -- |
| MSP-ELO ladder | Yes | -- |
| Methodology page | Yes | -- |
| Difficulty tier + score | -- | Yes |
| Puzzle personality metrics | -- | Yes |
| Time prediction | -- | Yes |
| Player skill tier + percentile | -- | Yes |
| Bell curve position chart | -- | Yes |
| Improvement chart | -- | Yes |
| Solve analysis recap | -- | Yes |
| Difficulty filter on puzzle list | -- | Yes |
| Hardest / easiest lists: the first 25 names | Yes | -- |
| Hardest / easiest lists: difficulty per puzzle, ranking up to 100 | -- | Yes |

Non-members see a blurred/locked CTA overlay triggering the membership modal (`#membersExclusiveModal`).

### Public hardest / easiest lists

`/en/puzzle/{pieces}-pieces/hardest|easiest` (hub piece counts with ≥ 50 rated puzzles) and
`/en/puzzle/brand/{slug}/hardest|easiest` (approved brands with ≥ 40), all 6 locales, else 404.
Rated = approved, not hidden, difficulty score of **medium or high** confidence; ordered by score,
then sample size, then name. Everybody sees the ranked names (image, brand on a piece-count list /
piece count on a brand list, solo solves, raw median solo time) with a locked difficulty button per
row; members get the tier badge + "x% harder than average" and up to 100 puzzles. The public HTML
never carries a score or tier name, not even hidden: the service hands non-members entries with
difficulty stripped (`DifficultyRanking::forPublic()`). Usability first (Jan, 2026-09-30): a
one-sentence lead, then the list; the explanation, the members call to action and the other lists
come after it (a sidebar on wide screens).
Code: `PuzzleDifficultyRankings` (1 h cache in the `difficulty_rankings_cache` pool), `GetDifficultyRankings`,
`PiecesDifficultyRankingController`, `BrandDifficultyRankingController`, `sitemap-difficulty.xml`.

---

## Batch Computation

All metrics are computed via a console command, not in real-time:

```
php bin/console myspeedpuzzling:recalculate-puzzle-intelligence
```

### Schedule

Cron (every 15 minutes):
```
*/15 * * * * docker compose exec web php bin/console myspeedpuzzling:recalculate-puzzle-intelligence
```

Daily (Insights: coordination constants + profile cards, ~2.5 s):
```
40 4 * * * docker compose exec web php bin/console myspeedpuzzling:recalculate-insights-daily
```

### Execution Order

1. Recompute all player baselines
2. Bring the pace history up to date (only the pairs whose solves changed)
3. Recompute improvement ratios (global + player)
4. Recompute all puzzle difficulty scores (as-of indices)
5. Prediction model (full runs): drift + spread on the pace history (the fit: daily `fit-prediction-model`)
6. Recompute derived metrics (as-of indices)
7. Recompute all player skill scores + percentiles
8. Recompute MSP-ELO ratings - and store, for Insights, every entry behind them (`player_rating_entry`) and the
   sorted times of every rated and nearly rated puzzle (`puzzle_rating_times`)
9. Record skill history and rating snapshots
10. Move the insights generation on (`insights_generation`; caches of batch data key on it)

Steps 8 (the Insights part) and 10 and the daily `myspeedpuzzling:recalculate-insights-daily` (pair/team coordination
constants, the puzzler profile cards): [`../insights/computation.md`](../insights/computation.md).

With `-v` the command prints the seconds of every step. Measured 2026-10-18 on a copy of the production data (solves
to 2026-10-11) on a laptop, where a steady-state run takes ~13 s (production ~11 s): pace history 0.7 s when nothing
changed (one aggregate statement + one read of the pairs' last rows), the difficulty preload 1.25 s instead of 0.5 s
(the solves plus the whole pace history and 290k lookups in PHP instead of one join) - about +1.5 s for the as-of
indices in all; peak memory of the run ~390 MB.

### Options

- `--player=UUID` — Recompute only for specific player (pace history: only that player's pairs)
- `--puzzle=UUID` — Recompute only for specific puzzle

### First-Time Setup

After initial migration, run the command to populate all data:
```
docker compose exec web php bin/console myspeedpuzzling:recalculate-puzzle-intelligence
```

### Writes: only what changed (2026-09-30)

Every run still recomputes everything, but writes only the rows whose values differ from what is stored. Until
2026-09-30 every run rewrote every row: ~105k row versions and ~175-270 MB of WAL per run, ~13 GB a day, 43 % of the
database's WAL - disk wear, not page latency.

- **Upserts** (`PuzzleIntelligenceRecalculator::writeChangedRows()`, the derived-metrics update, the history and
  snapshot statements) join the stored row in the `SELECT` and pass on only new rows and rows where a value
  `IS DISTINCT FROM` the stored one. An unchanged row never reaches `ON CONFLICT`: not written, not even locked
  (`ON CONFLICT ... DO UPDATE ... WHERE` would still lock, and so log, every row). The fresh values are cast to the
  column types before the comparison, so "equal" means a rewrite would have stored exactly the same value.
- **`computed_at`** is the moment the row's values last changed, no longer the last run. On `puzzle_difficulty` it
  moves with the difficulty columns only - the derived metrics never set it (neither before). Nothing reads it but
  the cleanups below; checked 2026-09-30: queries, templates, API, the incremental handler and the tests (one test
  uses it as a "was this row touched" marker). Should a "last recalculated" time ever be needed, it belongs in one
  place, not in every row.
- **Stale rows** are deleted by key: a row this run did not produce, unless its `computed_at` is not older than the
  run's start. Exactly what `computed_at < :now` removed while every produced row was rewritten with `:now`; a row
  written after the start (the incremental handler stamps its own clock) stays, as it always did. The cleanups of
  piece counts without skills/ratings and of private players' ratings are unchanged; `puzzle_difficulty`, the skill
  history and the snapshots are never deleted. `--player` produces one player's rows only, so - as before - it
  removes every other player's baselines, skills, ratings and improvement ratios until the next full run.
- **History and snapshots** keep one row per player, piece count and month (`player_skill_history`) or day
  (`player_rating_snapshot`), holding the latest values of that period. The first run of the period inserts the rows,
  later runs update the changed ones: the same rows with the same values as before. A snapshot's `computed_at` is when
  its values were last written, not the last run of the day. The snapshots are read by the weekly digest
  (`PlayerPeriodActivityReader`: rank and tier before and in the period) and stay as they are - Jan, 2026-10-18: they
  become the "your rating over time" chart of Insights. The history's only reader (`GetPlayerSkillHistory`) is not
  wired into any page at the moment.
- **Concurrency** is as before: every statement commits on its own at the same point of the run, readers see the same
  values meanwhile (a rewrite with equal values was invisible to them), and far fewer rows are locked. The one
  difference is a millisecond race: when the incremental handler updates a row between a batch statement's snapshot
  and its write, and the batch's value equals the one it saw, the handler's newer value now stays until the next run
  instead of being overwritten.

Measured 2026-09-30 on the production copy (data to 2026-09-25 16:29), old and new code on identical copies with the
same frozen clock, Postgres 16 with production's WAL settings (lz4 compression, full-page writes) and a checkpoint
before every run, as production checkpoints every 5 minutes and the cron runs every 15:

| Run | Old: WAL / rows written | New: WAL / rows written |
|-----|------|------|
| Any run of the old code (19 measured) | 173-185 MB / ~104,600 | |
| Next cron slot after the copy's last production run (13 minutes of production changes) | 185 MB / 104,623 | 81 MB / 14,901 |
| Nothing changed since the previous run | 175 MB / 104,623 | 0 MB / 0 |
| 13 replayed 15-minute windows of real solves (2026-09-25 13:00-16:15) | 174-176 MB / ~104,620 each | 27-56 MB / 5,500-13,100 each |
| First run of a day 7 hours after the previous run (inserts the day's 17,479 snapshots) / of a month (+ 17,479 history rows) | 173 / 174 MB | 151 / 161 MB |
| A replayed day: 96 runs over the copy's last 24 hours of solves | ~16.4 GB / ~10 M (96 x 175 MB, every run is alike) | 2.2 GB / 0.82 M (median run 21 MB, largest 82 MB: 00:02, the day's first) |

Run time is unchanged, ~11 s in the steady state: history 0.25 s -> 0.02 s, snapshots 2.4 s -> 1.7 s, the difficulty
upsert 1.2 s -> 1.6 s (the join with the stored rows). Table contents after every compared run were identical, byte
for byte, apart from `id` and `computed_at` - with parallel query off, because `ImprovementRatioCalculator` orders
solves of one player and puzzle with equal timestamps as they come, so with parallel plans a few "4+" ratios differ
between any two runs, old code against old code too (`docs/TODO.md`). What still costs WAL are real changes: ratings
decay a little whenever a solve in a portfolio passes its time of day and move with every new solve on a popular
puzzle, skill percentiles shift with them, and every changed snapshot is an update into four indexes of a 2.7M-row
table - most of the remaining WAL.
