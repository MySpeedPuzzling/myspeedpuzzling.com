# Pair and team predictions - shown

Show a predicted time for a **pair or team** (the exact set of people, `docs/features/pairs-and-teams/README.md`)
everywhere a solo prediction shows today, built in public: no feature flag, small PRs, each live when merged.

- Research, charts and mock-ups (production read-only, 2026-12-11): https://claude.ai/artifact/T9uKHyPkue7fHK3LCfYSrQ
- Progress and evidence: [`STATUS.md`](./STATUS.md)
- The hidden model this starts from (v1, never shown): `docs/features/puzzle-intelligence/README.md` "Pair and team
  predictions", `prediction-history.md` "Pair and team predictions", `docs/features/insights/computation.md` §5

## Decisions (Jan, 2026-12-11, asked one at a time)

| # | Question | Decided |
|---|---|---|
| D1 | Model quality | **Model v2 before anything is shown**: "full featured and measured improvements first, the best quality since day 0, learn from lessons learned in the solo predictions". A shown prediction is frozen forever (decision 2026-12-09), so the first one must be the best we can prove. |
| D2 | Default line-up | **The co-puzzler picker's order** (`GetCoPuzzlers`: last 30 days latest first, then how often). The rules tie on accuracy (pairs: picker 76.4 %, last 76.0 %, most frequent 75.3 %; teams ~31 %), so consistency with the add form decides. "Fastest" is a label in the chooser, never the default. |
| D3 | Tab the puzzle-page card opens on | **Recent habit**: Solo, unless most of the viewer's last 30 days were pairs/teams - then that tab with the default line-up. |
| D4 | Lists (collections, wishlist, unsolved, marketplace, Picker) | **One "Estimates for" setting** (the Display menu, stored on the player) **and** a tap on a list line opens the sheet listing Solo and each line-up with its own ≈ time to choose from (choosing switches "Estimates for"). The line stays one line at 320 px, +1 statement per page. The Picker gets "Who's solving?". |
| D5 | Teams and new line-ups | **Always shown**, clearly labelled a rough, low-confidence estimate ("not enough data together yet"), with windows widened until they really hold 50 / 80 %; improve the formula as far as the data allows. |
| D6 | Result page (recap after adding a pair/team result) | **The frozen prediction + "Your next try together"** for the same line-up, no chooser. Every member of the line-up sees the full card; anyone else the window + neutral headline; private / ranking-opted-out: nothing. "Why?" facts only from what the line-up shares. |
| D7 | A private partner | Existing line-ups always (their results are already shared); in "Choose people…" only where `PrivateProfileAccess` lets the viewer see them; blocked either way: never. |
| D8 | A partner who switched predictions off | The viewer still sees the line-up's number (the switch is about what that partner sees). No fact about one partner alone is ever shown. |

Also settled by the research: only line-ups the viewer belongs to, or builds from visible co-puzzlers (a pair number
reveals the partner's pace); guests only inside an existing line-up (no pace of their own); viewer must be a member
(as solo); Insights "Pairs & teams" keeps its baseline = the rule part c × D ÷ R ("your solo speeds combined") and
shows the model's learned line-up effect as the synergy - never actual ÷ the full prediction (that would make every
pair "as expected").

## Research facts (production, read-only, 2026-12-11)

- 65 % of active players (90 days) had a pair/team result in 12 months; pairs/teams = 13 % of results in 90 days
  (13,957 of 104,207), pairs 74 % of them.
- Pace-normalised (every member registered with a pace as of the solve, first tries): time ÷ the fastest member alone
  = pair 0.64, team of 3 0.51, team of 4 0.42 (repeats 0.58 / 0.48 / 0.38); coordination cost (time ÷ rates added)
  +18 / +34 / +42 % (repeats +8 / +25 / +31 %). Equal partners 0.61, a partner 2× slower 0.77.
- Per-pair chemistry (622 pairs, 8+ results): p10-p90 0.92-1.08 of the rule.
- v1 live accuracy (5,233 live rows since 2026-10-27; error = mean |ln(actual ÷ predicted)|):
  pair first try with history 0.121 (47.8 / 77.7 % in the 50 / 80 % windows), new line-up 0.205 (42.6 / 70.7),
  pair repeat with history 0.103, own repeat 0.095 (44.3 / 74.5), team first try 0.170-0.237, teams +4-5 % late.
  Solo shown, same period: first tries 0.087 (48.4 / 78.6), repeats 0.081.

## Model v2 - hypotheses, each with a kill criterion

v1: **ln t̂ = ln c(size 2/3/4+, first/repeat, unknown 0/1/2+) + ln D + ln 1/Σ(1/(paceᵢ e^driftᵢ)) + s + o**.
What held (keep): rates add minus a coordination cost (after s no residual bias by the members' speed gap, every
bucket within ±2 %), new line-ups unbiased (-1 % … +0.4 %), the as-of discipline and the time-split method.

| Part | Evidence (prod 2026-12-11) | Change |
|---|---|---|
| H1 per-size c | residual by actual size: 5 → +0.112, 6 → +0.172 (live +0.117 / +0.170); size groups lump 4+ | c per actual size 2, 3, 4, 5, 6+ (or ln c = a + b ln n), unknown buckets kept |
| H2 who knows the puzzle | pair results, not own repeats: "repeat" with 0 / 1 / 2 members who solved the puzzle before (any way) +0.045 / +0.019 / −0.020; "first try" with 1 knower −0.043 | bucket by the share of members who know the puzzle (none / some / all) instead of the first-try flag |
| H3 "splits well" puzzle offset | non-event split-half of per-puzzle group residuals 0.55 (1,220 puzzles, 8+ results), sd 0.07, corr with the solo residual only 0.24; at events 0.88 / sd 0.13 | per-puzzle offset from earlier non-event group residuals, fading, shrunk toward 0 (κ fitted like the synergy's) |
| H4 base = members' shown solo predictions | "Alone ≈" (shown solo model) next to "Together ≈" (pace × median D) can contradict; v7's gains (size curve, taste, personal repeats) are not in the group base | R = Σ 1/T̂ᵢ with T̂ᵢ the member's solo prediction as of the solve; **time-boxed** - see the kill criterion |
| H5 honest windows | new line-up first tries 70.7 % in the 80 % window, own repeats 74.5 %; raking multiplies 5 one-factor scales, no interaction | add the interaction kind × experience (and size 5+), then a daily recalibration of the scale per gate slice on the live residuals |

**Pass criteria, fixed before running** (`myspeedpuzzling:evaluate-group-predictions --fit-before=`):
- three splits: 2026-04-01, 2026-06-01 and 2026-10-27 (the third is compared also with v1's stored live rows);
- a part is kept only if, tested **jointly** (the full v2 with that part `--off`), first-try error improves on all
  three splits and no slice (size, experience, unknown members, kind, difficulty source) gets worse by more than 1.5 %
  relative (the solo review's bar);
- windows: every slice with n ≥ 200 holds 47-53 % / 77-83 % on every split (D5: shown always, so honest windows are
  the requirement, not a gate to hide them);
- H4 kill: not better on all splits, or the daily fit exceeds 2× v1's time / 1 GB peak - then "Alone" and "Together"
  stay consistent by computing the solo line from the same members' paces the group base uses (decided with Jan before
  shipping).
- the evaluator stays read-only and in memory; run it on the dev copy, never on the fixture test database.

## Architecture (planned)

1. **Model v2** (`GroupPredictionModel::MODEL_VERSION` 2, pure, `replay()` and a shared forward calculator).
2. **Forward path** - "this line-up, these puzzles, now": the daily fit stores **sums**, not finished effects (fading
   depends on now; a member's other line-ups move the prior): per line-up (weights, weighted residual sum, last solve,
   results, unknown count), per member (counts and residual sums, all / all-known), per puzzle ("splits well" sums),
   the fit's parameters. One SQL statement per page for a list (+ the line-up's own last time on each puzzle and who
   knows each puzzle). Fails closed without a v2 fit. Parity: forward(now) for a result added now == the row the next
   daily run stores.
3. **Write on add** - a pair/team result solved today/yesterday stores its shown prediction before `persist()` in a
   savepoint (like `SolvingTimePredictor`), frozen; back-dated adds get no verdict; an edit changing line-up, puzzle,
   day, first try or unboxed replaces it. Every reader of the shown prediction columns filters by kind (time
   verification, calibration, evaluation, backfill, profile sort, API, `GetPredictionBasis`).
4. **Surfaces** - puzzle page card (Solo · Pair · Team, D3), chooser (iOS sheet, Android modal bottom sheet, web
   popover / bottom sheet), the estimate sheet (D4), lists + Picker + marketplace ("Estimates for"), recap card (D6),
   Insights synergy, methodology, membership benefits, API v1 POST (additive).
