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
| D4 | Lists (collections, wishlist, unsolved, marketplace, Picker) | **One "Estimates for" setting** (the Display menu, stored on the player) **and** a tap on a list line opens the sheet listing Solo and each line-up with its own ≈ time to choose from (choosing switches "Estimates for"). Since 2027-01-01 also people who have never solved together ("Choose people…"). The line stays one line at 320 px, +1 statement per page. The Picker gets "Who's solving?". |
| D5 | Teams and new line-ups | **Always shown**, clearly labelled a rough, low-confidence estimate ("not enough data together yet"), with windows widened until they really hold 50 / 80 %; improve the formula as far as the data allows. |
| D6 | Result page (recap after adding a pair/team result) | **The frozen prediction + "Your next try together"** for the same line-up, no chooser. Every member of the line-up sees the full card; anyone else the window + neutral headline; private / ranking-opted-out: nothing. "Why?" facts only from what the line-up shares. |
| D7 | A private partner | Existing line-ups always (their results are already shared - so one put together ahead, without a result, is not one of them: it follows the rule of "Choose people…"); in "Choose people…" only where `PrivateProfileAccess` lets the viewer see them; blocked either way: never. |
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

| Part | Evidence (prod 2026-12-11) | Change | Verdict ([evaluation.md](./evaluation.md), 2026-12-11) |
|---|---|---|---|
| H1 per-size c | residual by actual size: 5 → +0.112, 6 → +0.172 (live +0.117 / +0.170); size groups lump 4+ | c per actual size 2, 3, 4, 5, 6+ (or ln c = a + b ln n), unknown buckets kept | **kept** - first tries −0.96 / −1.43 / −4.61 %; size 6+ bias +0.19 → +0.02 (10-27) |
| H2 who knows the puzzle | pair results, not own repeats: "repeat" with 0 / 1 / 2 members who solved the puzzle before (any way) +0.045 / +0.019 / −0.020; "first try" with 1 knower −0.043 | bucket by the share of members who know the puzzle (none / some / all) instead of the first-try flag | **killed** - first tries +0.00 / +0.00 / −0.14 % (redesigned: +0.24 / −0.08 / 0.00 %); repeats −1.1 … −1.9 % |
| H3 "splits well" puzzle offset | non-event split-half of per-puzzle group residuals 0.55 (1,220 puzzles, 8+ results), sd 0.07, corr with the solo residual only 0.24; at events 0.88 / sd 0.13 | per-puzzle offset from earlier non-event group residuals, fading, shrunk toward 0 (κ fitted like the synergy's) | **killed by the bar** - first tries −3.67 / −4.23 / −2.74 %, but "first: size 5" (n 70) +1.9 % at 10-27; Jan's call |
| H4 base = members' shown solo predictions | "Alone ≈" (shown solo model) next to "Together ≈" (pace × median D) can contradict; v7's gains (size curve, taste, personal repeats) are not in the group base | R = Σ 1/T̂ᵢ with T̂ᵢ the member's solo prediction as of the solve; **time-boxed** - see the kill criterion | **killed on cost** - the only as-of path (`reconstructUnsaved()`) 300 ms per member × result: ~95 s a day vs the 18 s limit; accuracy not measured |
| H5 honest windows | new line-up first tries 70.7 % in the 80 % window, own repeats 74.5 %; raking multiplies 5 one-factor scales, no interaction | add the interaction kind × experience (and size 5+), then a daily recalibration of the scale per gate slice on the live residuals | levels **kept** (outside the bar 10 → 5, 9 → 6, 13 → 8); recalibration **killed** (worse on every split, in the full v2 and on the shipped set); the window bar is **not met** (5 / 6 / 8 slices, worst: puzzles without any difficulty) |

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

## Model v3 - v2 corrected by explicit terms (side by side, never shown, 2026-12-13)

**Why.** A residual lab on production's stored v2 predictions (2026-12-12; 68k rows, trained before 2026-09-15, tested
on 6,556 results from 2026-10-15) put v2's typical miss (e^MAE − 1) at 13.1 % (first tries 14.3 %, repeats 11.9 %,
with a guest 15.9 %, teams 4+ 16.9 %), windows calibrated (50 / 79). A LightGBM on everything known as of the result
reached 12.5 % (−5.1 %); explicit terms with interactions and a brand × size offset 12.9 % (−1.9 %). v3 is those
explicit terms - the pattern of the solo candidate's v9 (`RepeatCorrectionModel`).

**The model.** ln t̂₃ = ln t̂₂ + a + Σ βⱼ xⱼ + the shrunk offset of the puzzle's brand × size class (2, 3, 4+)
(`Value\GroupCorrection`, inputs `GroupCorrectionInputs`), every input as of the result (only data strictly before it by
`(COALESCE(finished_at, tracked_at), tracked_at)`):

| Part (switch) | Terms | Verdict (evaluation.md "Model v3") |
|---|---|---|
| `corr_puzzle` | the picture estimate (0 without one), ln D v2 used, ln pieces | kept |
| `corr_volume` | ln(1 + the fewest solo results of a registered member before), ln(1 + the most), members with none | **killed** (no gain on 09-01) |
| `corr_situation` | at an event; a repeat (the lab's "no index" flag was exactly this: stored rows carry `k` only for first tries) | kept |
| `corr_team` | the pair's/team's earlier v2 residuals, faded (half-life 180 d), Σ w r ÷ (Σ w + 2) - overlaps v2's synergy `s` | kept |
| `corr_guests` | guests in the pair/team (members without an account - not "unknown", which also counts players without a pace) | kept (small) |
| `corr_history` | min(earlier results together, 20) ÷ 20; more than 180 days since the previous one | **killed** |
| `corr_interactions` | ln D × [4+], ln D × [3], picture × [4+], guests × first try, ln pieces × [4+], first try × [4+], event × [4+] | kept |
| `corr_unrated` | the puzzle had no difficulty index before (k = 0) - not in the lab's design | **killed** |
| `corr_brand` | the shrunk offset per brand × size class (κ from 3 … 1000 on the window's newest quarter; the lab used 50) | kept (κ 100) |
| `corr_windows` | windows re-fitted around the corrected centre (v2's raking + quantiles); off = v2's scale and quantiles moved with the centre | **killed** - v2's scaled windows hold better (re-fit under-covers) |

The lab's `unboxed` term is left out: unboxed results are not predictable (`NOT_PREDICTABLE_UNBOXED`), so it is 0 on
every predicted row. **A repeat after the pair's/team's own earlier time stays v2's** (`GroupPredictionModel::corrects()`;
neither fitted on nor corrected): it starts from that time, and the correction made it 2 % worse on both cuts.

**Result** (cuts 2026-09-01 / 2026-10-01): typical miss 13.17 → 12.90 % (−2.1 %) / 13.56 → 13.31 % (−1.8 %), first
tries −2.3 / −2.2 %, repeats −1.6 / −1.3 %, teams 4+ −3.1 / −3.2 %, with a guest −1.7 / −2.1 %; hits 48.9/78.5 →
49.6/78.9 and 49.0/78.4 → 49.8/78.6 (v2's windows moved with the centre). Slightly worse: repeats everybody had solved
before (+0.6 / +0.7 %). Every slice in `evaluation.md` "Model v3".

**Fit.** In the daily group job (`GroupModelRecalculator`, VERSIONS `[1, 2, 3]`): on top of the run's v2 fit
(`GroupPredictionModel::correctFrom()` - v2 is not fitted twice), the v2 replay without windows gives v2's sequential
centres; `correctionInputs()` walks them in solve order (the team residual from v2's own residuals before each result);
`GroupCorrectionFitter` fits the terms by Huber (δ 0.15, residuals clipped at ±1, IRLS with early stop) backfitted 3 times
with the brand × size offsets (≥ 20 results each). The windows: v2's scale and quantiles moved with the centre (the
re-fit, `corr_windows`, is killed). Stored in the v3 fit's JSON (`group_prediction_fit` row 3,
`correction`) - no migration. `replay()` applies it after `predictRow()`: v3 has a centre exactly where v2 has one.

**Inputs.** `GetGroupPredictionResults` gained the puzzle's brand; `GetGroupMemberSoloCounts` (one more statement of
the loader, ~1 s) gives per result the registered members' solo results strictly before it (fewest, most, how many had
none) - one window count over each member's solo and pair/team results, a pair/team result first on the same tuple. Its
own statement on purpose: joined into the results cursor, the planner picked a nested loop over two CTEs (minutes). `GroupResultSet::$brand` / `$soloMin` / `$soloMax` / `$soloNone` are
optional: a set without them replays v2 bit for bit (`GroupCorrectionTest`).

**Never shown.** `MODEL_VERSION` stays 2: `predictRow()`, the forward path (`GroupLineUpEstimateSource`,
`GroupForwardInputs` - every fit reader pins `MODEL_VERSION`), the frozen `group_shown` rows and Insights read v2 only.
v3 exists only as the daily job's `group` rows of model_version 3 (no `group_baseline` copy - the reference is the same
for every version). No request-time cost.

**Evaluation and verdict:** [`evaluation.md`](./evaluation.md) "Model v3". `evaluate-group-predictions` variants `v3`,
`v3-<part>`, `--v3-ablation` (shipped v2, v3, v3 without each part - one v2 fit per cut shared), `--compare` (the
typical miss per slice side by side). `V3_KILLED_PARTS` = the parts the ablation killed.

**Flip rule (proposed, not decided):** v3 beats v2 on both cuts (2026-09-01, 2026-10-01), no slice worse beyond noise,
50 % / 80 % hits within ±2 points of v2's. Then live v3 rows for two weeks before anything shown changes. Measured:
accuracy passes; the windows pass overall but two small repeat slices move 3 points (evaluation.md "Model v3").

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

## Storage of the shown pair/team prediction (decided 2026-12-11, from the readers audit)

The shown prediction of a pair/team result is **not** written into the time's solo columns (`predictable`,
`predicted_*`, `prediction_model_version`): those carry solo model versions (1-3, 7) that readers interpret without
the result type (`GetSolvingTimePrediction` "calibrated from version 3", `GetPredictionBasis` joining `statistical` at
the time's version, `RecapPredictionCardBuilder` "v7 = tuned"), so a group version 1/2 there would be misread. Group
times keep those columns NULL ("not evaluated"), as today.

Instead: a `solving_time_prediction` row with its own predictor **`group_shown`** (`PredictorKind`), one per time,
written on add before `persist()` in its own savepoint (a failure never loses the time), **frozen** - never rewritten by
a fit, a model bump or `--recompute`; only a change of what it was made for removes it: line-up, puzzle, day, first-try
flag, unboxed, secret (the `group_prediction_input` fingerprint - it also catches the raw line-up rewrites of
`PuzzlingTeamMemberConversion`), checked in the edit handlers and by the daily run. Back-dated adds get none (no
verdict, D6). The daily `group` / `group_baseline` rows stay the evaluation's side-by-side rows.

### As built (step 3, 2026-12-12)

- **Write on add** - `Group\GroupShownPredictor::predictAddedTime()` in `AddPuzzleSolvingTimeHandler` right after the solo
  predictor, before `persist()` (the web form and API POST share the handler): a pair/team with seconds, boxed, solved
  today or yesterday (`SolvingTimePredictor::isSolvedRecently()` - the solo freeze's rule; back-dated = none). The line-up
  is the time's own pair/team (`puzzling_team_id`, every registered member + guests); the viewer of the forward statement
  is the tracker. The estimate is **exactly what the puzzle page showed right before** - `GroupForwardInputs::build()` +
  `predictRow()`, mapped by the one shared `GroupLineUpEstimateSource::estimateOf()` (first try / repeat by "no member has
  a result", like the page) - with one change: a result at an event (`isAtEvent()`) gets the model's event offset
  (`GroupRowInputs::atEvent()`, as the replay and the solo freeze's `SolveConditions::competition` do). Model v2 only (a
  missing v2 fit or its state = nothing, never v1).
- **Never breaks the add**: the statement runs in a named savepoint; any throwable rolls it back, logs a `warning` with
  the exception and saves the time without a prediction. Nothing-to-predict (no fit, no member with a pace, secret
  puzzle, a block between the members) is silent. The row is plain values in `LivePredictionRowsWriter`'s one post-flush
  INSERT (window bucket cut to the column length, ints clamped). Cost: savepoint + 1 statement (+ 1 for the line-up's
  "N together" when there is a prediction to store, since 2026-12-12) + release (+ the INSERT when a row is written).
- **The row** (`solving_time_prediction`, predictor `group_shown`, model version 2, source `live`): centre, 50 % / 80 %
  windows, `method` personal = after the line-up's own earlier time, difficulty used / source / k (first tries) / picture
  estimate, the v2 window bucket (with the model's rough|firm), and four columns only this predictor fills: `rough` (as
  shown - the gate applied; the model's own verdict stays in the bucket), `basis` (together / members / own_time),
  `results_together` (rows from 2026-12-12 on: the line-up's printed "N together" right before this result - one
  `GetViewerLineUps::resultsTogetherOf()` statement inside the savepoint, only when there is a prediction to store; earlier
  rows keep the model's count they were written with, frozen like the rest), `fingerprint`
  (`GroupShownPredictor::fingerprintOf()` = `GroupPredictionModel::fingerprint()` of the time's team, puzzle, pieces,
  `COALESCE(finished_at, tracked_at)` epoch, first-try flag, unboxed, secret = false - the loader's own formula).
- **The gate** (`GroupRowPrediction::shownAsRough()`, #760 - the same rule the forward estimates of steps 4-5 use): rough =
  the model's flag, or a first try / repeat of a puzzle without any difficulty (the step 1 gate verdict: those landed only
  35-39 % inside the 50 % window). Stored as shown in `rough` and read back as stored - never re-derived on read. A rough
  prediction shows no "likely" window anywhere (recap, API); no hit rate is quoted until live v2 rows confirm the windows.
- **Removed, never recomputed**: `GroupShownPredictions::forgetIfChanged()` in `EditPuzzleSolvingTimeHandler` (fingerprint
  before vs after the edit - zero statements when nothing it was made for changed; the API PATCH goes through the same
  handler) and `sweep()` at the start of the daily `fit-group-prediction-model` (one statement over every `group_shown`
  row + bulk DELETE of the stale ones: line-up rewrites, merges, a first try moved, a puzzle made secret, a time made
  solo). It compares fingerprints, never "still in the model's result set" - a time marked for verification keeps its row.
- **Read**: `GetGroupShownPrediction::ofTime()` (one statement on `solving_time_prediction` alone) → a `LineUpEstimate`.
  - Recap (`AddedTimeRecapController` → `RecapGroupPredictionCards` → `RecapGroupPredictionCardBuilder` →
    `templates/added_time_recap/_group_prediction_card.html.twig`, texts `recap_prediction.group.*`): members of MSP only
    (others: the locked teaser); a member of the line-up (`isOwnedBy()`) or an admin: the full card - the outcome against
    the shown window (rough: against the estimate, within a minute = on it, the wider range in a
    dashed box + the rough note, no bar), the basis line from what the line-up shares, and "Your next try together" (the forward
    path now, 1 statement; rough = the wider range in a dashed chip; on the zones bar when it is the only range of the card,
    Jan 2026-12-16); anybody else: the prediction with a neutral headline
    (`recap_prediction.other.*` / `group.rough_other.*`), nothing at all when a member is private to the viewer
    (`PrivateProfileAccess` in `GetPlayerSolvedPuzzles::byTimeId()`) or out of the rankings. The viewer's own
    "predictions off" switch decides (D8), never a partner's. No "Why?" sheet. Plain HTML/CSS - the same in the web and
    both apps. The result detail (`puzzle_result_detail`) shows no prediction, solo or pair/team (as before).
  - API v1 POST (`CreateSolvingTimeProcessor::predictionBefore()`): a pair/team time returns its frozen prediction in the
    same `prediction` object (`TimePredictionResponse::fromLineUpEstimate()`: `is_personalized` = own earlier time, no
    solve count / attempt / last time, a rough one has every range null); nothing stored = every field null.
  - `GetSolvingTimePrediction::resultForTime()`'s fallback reads solo times only - never a solo number for a pair.

## Contract between the forward path (step 2) and the UI (steps 4-5)

Built against these names so both can be developed in parallel (`src/Results`, `src/Value`, `src/Services/Insights`):

- `LineUp` (value): `teamId` (null = a line-up built in "Choose people…" that never solved together), `playerIds`
  (sorted, the viewer included), `guestCount`, `size`, `name` (team name or null), `members` (display rows, already
  masked by `PrivateProfileAccess`, never a player id for a masked row), `resultsTogether`, `lastTogetherAt`.
- `ViewerLineUps::forViewer(PlayerProfile $viewer)` → `ViewerLineUpChoices { list<LineUp> lineUps (picker order: last
  30 days latest first, then how often - D2), ?LineUp defaultPair, ?LineUp defaultTeam, string defaultTab
  ('solo'|'pair'|'team' - D3: the kind of most of the viewer's last 30 days' results, solo on a tie / no results) }`.
  Excludes line-ups with a blocked member (either way); `GetCoPuzzlers` is the source of the order.
- `ResolveLineUpEstimates::forViewer(?PlayerProfile $viewer, LineUp $lineUp, list<string> $puzzleIds)` → null for a
  guest, `LineUpEstimates::locked()` / `optedOut()` (the VIEWER's membership / opt-out - D8: partners' opt-out does not
  matter), else `LineUpEstimates` with `of(puzzleId): ?LineUpEstimate` - **one statement** per call.
- `LineUpEstimate`: `puzzleId`, `predictedSeconds`, `range50Low/High`, `range80Low/High`, `rough` (bool - D5 low
  confidence: new line-up, guests, teams until their slice proves itself), `basis` (`LineUpEstimateBasis`:
  `together` = from N results together, `members` = a new line-up from the members' own speeds, `own_time` = your
  earlier time together on this puzzle), `resultsTogether` (= the line-up's own, see "One 'together' count").
- Player setting **"Estimates for"**: `player.estimates_line_up_team_id` or `player.estimates_line_up_people` (neither = Solo),
  changed by message `ChangeEstimatesLineUp`; read with the page's existing player row.
- `LineUpEstimateSource` (step 2, `GroupLineUpEstimateSource`): `estimatesFor(viewer, lineUp, puzzleIds)` → by puzzle
  id, and `estimatesForLineUps(viewer, list<LineUp>, puzzleId)` → by the line-up's index (the chooser's rows) - each
  **one statement** however many line-ups or puzzles; a line-up × puzzle without an estimate is missing. It answers
  nothing for a line-up without the viewer or with a block either way (the caller's `ViewerLineUps` already leaves
  those out) and returns only the aggregate estimate. `rough` = the prediction's expected error > 0.15 (or none);
  `basis` = `own_time` / `together` (results in the last daily fit) / `members`; `resultsTogether` = the line-up's own
  printed count (`LineUp::$resultsTogether`, handed in by the caller) - the model's count at the last daily fit decides
  the basis (and with it measured vs rough) and is never printed.

## As built: steps 4-5 (UI, PR #760, on top of the forward path #765)

- **The source**: `LineUpEstimateSource` = the forward path `GroupLineUpEstimateSource` (alias in
  `config/services.php`; `NullLineUpEstimateSource` there would switch pair/team estimates off), read through
  `ResolveLineUpEstimates` (guest / locked / opted out first): `forViewer()` = one line-up × the page's puzzles,
  `forLineUps()` = the chooser's and "Estimates for"'s rows × one puzzle - each ONE statement; a line-up × puzzle
  without an estimate is missing and its row / card says so calmly. The tests run on
  `tests/TestDouble/FakeLineUpEstimateSource` (realistic numbers, one marker statement per call; `real = true` hands
  every call to the forward path - `testWithTheForwardPathEachSurfaceRunsOneEstimateStatement`).
  `LineUpEstimates` also carries its `lineUp` (the lists name it); `LineUp` / `LineUpMember` / `LineUpKind` live in
  `src/Value`.
- **Line-ups** (`ViewerLineUps::forViewer()`, memoised per request, `ResetInterface`; one statement
  `GetViewerLineUps`): the viewer's pairs and teams from `puzzling_team_member`, D2 order (latest of the last 30 days
  first, then how often, then latest), D3 default tab, a team with a member who blocked the viewer or whom the viewer
  blocked left out, a private member shown as `#CODE` without a player id (friends on the allow list see the name -
  the `GetCoPuzzlers` precedent), guests counted. A pair/team **without any result and with a member private to the viewer is
  no line-up** (2027-01-01, D7): a time for it would tell a stranger roughly how fast that person is. The same rule reads the
  stored "Estimates for" (`PlayerProfile::estimatesLineUpFromJson()`, Solo then); a tab left without a line-up asks "Who are you
  puzzling with?" as after a block. Asked only when `PlayerProfile::$hasLineUps` (a column of the
  profile's own row) - a player without line-ups pays nothing.
- **"Estimates for"**: `player.estimates_line_up_team_id` (FK `ON DELETE SET NULL`, `Version20261211195023`), message
  `ChangeEstimatesLineUp` (null = Solo, else a team the viewer is in - `NotAMemberOfPuzzlingTeam` /
  `PuzzlingTeamNotFound`), POST `change_estimates_line_up` (`/{_locale}/estimates-for`, CSRF `estimates_line_up`;
  the apps' sheet → 303 `/refresh_historical_location`, a web frame → a morph refresh stream, else 303 to `return`).
  Read with the profile's row (`PlayerProfile::$estimatesLineUp`, JSON column) - +0 statements.
  The control on the lists and the Picker's "Who's solving?" look like the filters beside them (`.filter-pill` in `.filter-pills`;
  a long team name goes on in the next line). The rows of both lists are one partial, `insights/line_up/_choice_row.html.twig`.
  **More than 8 (2027-01-01):** the last row is "Show all your pairs and teams (N)" - `?all=1` swaps every one of them into the
  same frame (in the apps too: the page's content is in the `estimates-for` frame, the forms aim at `_top`), with Back and
  "Find a person or team", which leaves the ones with that person or name. Exactly 9: the ninth instead of that row. The chosen
  one from further down stands right under "Just me". No times there, also when it was opened from a puzzle's row: a range
  for hundreds of them was never measured. The stored line-up **follows a merge** of two teams
  (`PuzzlingTeamMemberConversion::mergeInto()`) as the comparison does. While somebody is looked for, a team with its own name
  says who is in it ("Petr, Anna · 3 together").
- **"Choose people…" in "Estimates for"** (2027-01-01; until then a built line-up was shown on a puzzle, never stored): second,
  after "Just me". `?people=1` swaps **one tick list** into the same frame - one person makes a pair, more make a team, so nobody
  has to say first which of the two it will be. The people are those of the puzzle page (`ViewerLineUps::peopleToChoose()`).
  - **Stored** in `player.estimates_line_up_people` = `{player_ids, team_key}` (`Value\EstimatesLineUpPeople`), never together
    with a team: people who are already a pair or team of the viewer's are stored as that team. `team_key` is the key such a team
    would get (`TeamComposition`), so once they have a result together the choice **is** that team, with its history.
  - **Read with the profile's row**, +0 statements, and checked on every read: somebody blocked (either way), turned private to
    the viewer or gone = "Just me", without a reason. A deleted account is taken out of the column (`DeletePlayerHandler`).
    Only the viewer's own pages change; nobody is told that they were chosen.
  - In the sheet the group is one more row right under "Just me" with its tick, not counted in "(N)"; the puzzle's card, its
    chooser and the Picker's "Who's solving?" know it too.
  - **Back** brings the row that was tapped into sight again (`?from=`). On Android the system's Back presses the sheet's "Back"
    first and closes the sheet next (`assets/open_overlays.js` `SHEET_STEP`) - both choosers, no new app needed.
  - On a collection the control stands beside "Display" while it is not "You"; otherwise it stays inside "Display".
  - Somebody in no pair or team at all (`PlayerProfile::$hasLineUps`) does not see "Estimates for", so they cannot choose people for
    their lists either; the puzzle page's "Choose people…" is there for every member, for that puzzle.
- **Puzzle page card** (`EstimateCardBuilder`, `templates/insights/estimate/_card.html.twig` in
  `<turbo-frame id="estimate-card">`): Solo · Pair · Team (the page's one switch above the card, a form into the frame,
  `puzzle_estimate_card`, `no-store` - `../insights/estimates.md` "One switch"), the line-up chip opens the chooser, "N together · measured" (N = the line-up's own count, as in the
  chooser) or the D5 rough state (the
  rough note, never "measured"), "Alone 53–58 min" under a line-up's range, an empty tab says how to
  get one - "No pair yet" only to somebody in no pair; when theirs are left out (archived, a block) it asks "Who are you puzzling
  with?" and never says why (`EstimateCard::emptyText()`, `ViewerLineUpChoices::$kinds`, same statement). **A rough estimate shows only the wider (80 %) range in a dashed box ("Our rough guess") and the rough
  note - no friendly zones** (STATUS.md "Gate verdict": v2's 50 % window misses badly on the rough slices); the list
  sheet follows the same rule; a measured one has the friendly zones (`../insights/prediction-feel.md`). **Which tab opens**: an explicit choice
  beats the habit - see "Which tab opens" below. Budget: +1 statement for the line-ups (only with line-ups), +1 for a
  shown line-up's estimate.
- **Which tab opens** (Jan 2026-12-11: an explicit choice beats the habit; reworked 2026-12-19 after a player's report -
  with mostly pair results in 30 days every puzzle opened on Pair, also from a solo result, and a reload undid a switch
  to Solo, which was stored nowhere). The first that applies:
  1. what the address asks for - the apps' chooser (`estimates…`), then the kind of the result the viewer came from
     (`estimates_result`, Twig `puzzle_path_from_result()`: the result detail, the feed's finishes, recent activity, a
     profile's results, My activity, the calendar, the Times boards, the page after a result - a new list of results uses it
     too; only for a member with line-ups, the plain address for everybody else);
  2. the tab last chosen on the card, on any puzzle (`player.estimate_card_tab`, message `ChangeEstimateCardTab`; the
     switch above the card is a POST form into its frame, `ChangeEstimateCardTabController`, stateless CSRF);
  3. the kind of the stored "Estimates for" line-up (one that is no longer a choice - blocked, archived - counts as unset);
  4. D3, the habit of the last 30 days - only while nothing was chosen.

  A result's kind or a remembered tab without a line-up of that kind is passed over, and an empty tab is not remembered.
  Changing "Estimates for" is the later choice and wins: Solo there = the Solo tab, a line-up = its tab. **A reload never
  undoes a tap**: the address stays the page's own and the apps load it again on every pull to refresh, so it carries the
  last choice it knew about (`estimates_at`, seconds - not the render's time, a page must stay the same between two loads)
  and gives way to a tab chosen after that (`EstimateCardRequest::isOver()`, as `WidgetTapChip`) - server only, no app release. Tests: `LineUpEstimatesDisplayTest`.
- **Chooser** (`puzzle_line_up_chooser`): the apps open it as a native sheet (`NativePathConfiguration::
  PREDICTION_SHEET_ROUTES`: iOS medium detent, Android modal bottom sheet; bundled JSONs regenerated); the web shows
  `#line-up-sheet` (`line_up_sheet_controller.js`) as a popover anchored to the chip (a line of a menu: to the menu's button once the tablet is turned) from 576 px and a bottom sheet
  below (the sheet is in the layout for a member with line-ups, and on the puzzle page for every member - its empty
  Pair / Team tab offers "Choose people…"; everybody else's pages stay byte-identical). Rows: avatars, names, "N together · when", its range, "fastest" (only when 2+ rows have a time), a tick on the
  current one; up to 8 rows, all in one estimate statement. A line-up built here is shown for
  this puzzle, not stored; "Estimates for" is where people are chosen for every list.
- **"Choose people…" (reworked after Jan's iOS walk, 2026-12-12)**: people you puzzled with or follow who have a pace
  (`ViewerLineUps::peopleToChoose()`).
  - **First row of the chooser**, so it is in sight at the apps' medium detent (it was last, under 8 pairs).
  - **Swaps the sheet's content in place**: the web loads it into the sheet's `line-up-chooser` frame; the apps' sheet
    page wraps its content in the same frame (`chooser.html.twig`), so "Choose people…" and Back are frame navigations,
    never a screen pushed inside the sheet. A frame request from the apps gets the full page (Turbo takes the frame
    out of it) and app links (`_top` + `replace` visits of the puzzle page); only the web gets `_chooser_frame`.
    Opened as a page of its own, "Choose people…" has no Back in the apps (`web-back`): only the step inside the sheet does.
  - **Pair tab = each person is a pair** (Jan: ticking several people under "Pair" meant comparing pairs, never one
    team): every person as a row with its own range (`ViewerLineUps::pairsWith()` - an existing pair keeps its
    history, a new one travels as `with=CODE`), one tap shows it; all of them in one estimate statement (59 pairs of
    the busiest co-puzzler: 35 ms on production, read-only `EXPLAIN ANALYZE` 2026-12-12).
  - **Team tab = the ticked people are one team**: chips "You + Anna + Tom", the button pinned to the bottom of the
    sheet (`position: sticky`) saying "Show for your team (3)", on from 2 people; the codes travel as one
    comma-separated value (`with` / `estimates_with`, `EstimateCardRequest::fromQuery()` reads both forms).
  - A filter field from 8 people (accents ignored, `line_up_people_controller.js`).
  - **The chooser follows a built line-up**: the card's chip link carries its codes (`with`), the chooser lists it
    first and ticks it (before: the default pair stayed ticked while the card showed someone else). Archived teams are not line-ups: never offered, a default or a stored
    choice; only their people picked in "Choose people…" bring the team back with its history (`ViewerLineUpChoices::$archived`), nobody blocked
    either way. A private partner is `#CODE` as in the co-puzzler picker (both
  accepted).
- **Lists**: `ResolveListEstimates::forViewer()` - the setting's line-up replaces the solo statement (+0 statements;
  Solo when null) on collections, wishlist, unsolved, marketplace, the shelf and the Picker; the line shows a
  two-people icon and fits one line at 320 px; the estimate sheet lists the line-ups to switch
  (`estimate-sheet-choices` frame). The control: an item of the collection's Display menu, a pill on wishlist /
  unsolved / marketplace, the Picker's "Who's solving?" (`PuzzlePickerCriteria::$solving`, +1 statement for
  `ViewerLineUps`). **The Picker's time budget stays solo** (a note under the control says so): the estimate is PHP
  (`predictRow()`), so a line-up budget needs a two-phase pick - `docs/TODO.md`, hook
  `GetPuzzlePickerSuggestions::budgetPredictionSql()`.
- **Texts**: `insights.line_up.*`, `puzzle_picker.solving.*` in all 6 locales; the membership benefit
  `membership.benefits.items.predictions.text` now says "alone or with your pair or team".
- **Tests**: `LineUpEstimatesDisplayTest` (card states, chooser web + apps, lists, budgets), `ViewerLineUpsTest`,
  `ChangeEstimatesLineUpHandlerTest`, `BlocklistCanaryTest` + `PrivateProfileCanaryTest` (the line-up surfaces),
  `SecretPuzzleRoutesTest` (three routes), `DatePrecisionCoverageTest` (`GetViewerLineUps` and the profile's "last
  together" read the solve day as first / last).

## One "together" count (2026-12-12)

A browser test showed one pair as "411 together · measured" on one puzzle (the model's count at its last fit, timed
results only) and "435 together" / "434× together" on another puzzle's rough card and in the add form (every result of
the team). **The rule: one pair or team prints one number everywhere** - `Query\ResultsTogether::condition()`: its
results that are **completed** (`CountsAsSolve` - an unfinished competition result is no solve) and **not waiting for
verification** (`suspicious = false` - the read side never counts a suspicious result). That was already the Insights
definition and the team page's related teams' (`GetPuzzlingTeamDetail`); the picker's `COUNT(*)` counted suspicious
and unfinished results too, so the picker side changed.

- **Printed only**: `GetViewerLineUps` and `GetCoPuzzlers` keep `times_count` (every result) for the order, who is
  offered ("regulars", the 30-day rule), "has results" (the Pairs & teams card's archive/delete buttons, the guests
  list) - an unfinished round is still puzzling together (decision 4 of the unfinished results plan). Next to it,
  `results_together` (`COUNT(*) FILTER (WHERE …)`, same statement, +0) is what is printed: `LineUp::$resultsTogether`
  (chooser, "Estimates for", the card), the profile's stored line-up (`GetPlayerProfile`, the lists' sheet), the add
  form's picker (`MyCoPuzzlersController` JSON `together` / `pairTogether` beside `count` / `pairCount`;
  `copuzzler_picker_controller.js` prints them, falling back to the old keys) and the Pairs & teams card.
- **The estimate**: `GroupLineUpEstimateSource::estimateOf()` takes the count from the caller (the line-up's), so
  `LineUpEstimate::$resultsTogether` can no longer carry the model's experience; the templates print
  `line_up.resultsTogether` (`_card_line_up`, `_sheet_values`). The model's experience still decides `basis` (D5:
  measured vs rough); a `together` basis whose line-up prints 0 (every result under review) says "From each of you"
  rather than "0 together · measured". `_row_facts` says "0 together · when" (not "Not puzzled together yet") for a
  line-up whose only results are unfinished or under review.
- **Insights** "How you do together" was already this number (`GetLineUpSynergyInputs`, now through the shared
  fragment) - no cache format bump.
- **Frozen rows**: from now on `results_together` = the line-up's count right before the add (see step 3 "the row").
  Existing rows are never rewritten; a recap of an older pair result may still print the model's count of that day.
- **Left alone on purpose**: per-person sums (the picker's Team-mode `together` over every team with that person, the
  Pairs & teams guests, `GetComparisonPeople`) are not one line-up's number; the comparison team search
  (`SearchComparisonTeams`) counts timed results it can compare.
- **Statements**: unchanged on every page (the count rides in the existing line-up statements); the add of a pair/team
  result that gets a frozen prediction +1 (`resultsTogetherOf()`, inside the savepoint - a failure is a warning and no
  prediction, never a lost add).
- **Tests**: `LineUpEstimatesDisplayTest::testOnePairOrTeamShowsTheSameTogetherCountEverywhere` (real forward path; model
  12 / every result 16 / printed 14 - card state + basis, chooser, list sheet, Pairs & teams card, Insights row, a
  rough card), `GroupShownPredictionTest::testTheFrozenRowStoresTheLineUpsTogetherCountNotTheModels`,
  `GroupLineUpEstimateSourceTest` (the line-up's count, never the model's), `CoPuzzlerPickerTest` (JSON `together`).

## Why it is rough: one reason, never "this or that" (2026-12-16)

A pair's card said "too few results together or on this puzzle so far", then "Puzzle number 212 together!", then "Based on your
211 results together". Production: of 17 rough predictions of line-ups with 10+ results together, 16 were on a puzzle without a
difficulty - and the difficulty is learned from **solo** first tries only, so neither many solo repeats nor pair results count.
`RoughEstimateNote::of()` now names one reason: **puzzle** (`LineUpEstimate::$roughByPuzzle`, read from the window bucket that the
frozen row stores too: no difficulty, and the model alone was sure or the line-up has 10+ results), else the **guest** (below),
else **together** (fewer than 10 results together), else no reason at all. The card shows the line-up's count once: with "Puzzle
number N together!" the basis line "Based on your N results together" is left out, as is "each person's own pace - few results
together" under a note that says so. The section below is the guest's part; its "generic sentence" is gone.

## Why it is rough: a guest says so (2026-12-12)

Production, 90 days, model v2: a line-up with a guest (no account, so no solo times) and **no** result together before -
962 results, **96 % rough**, typical miss 22.4 %; with 1-2 results together 30 % rough (14.9 %), 3-9 17 % (14.2 %), 10+
2 % (10.8 %, as good as line-ups without guests). The model learns the guest from the results together, so the rough
sentence says that instead of the generic one:

- **The rule** (`Value\RoughEstimateNote::of()`): an estimate that is rough (its own flag - the reason never decides
  rough) **and** whose line-up has a guest names them: one guest by name ("A rough estimate · Anna is a guest, so we have
  no solo times for them yet. It gets sharper with every result you add together."), two or more by their count ("your
  team has 3 guests" - a pair has at most one guest; no list joining across six locales). No gendered pronoun in any
  locale: en "for them", cs "%name% je host, takže sólové časy zatím nemáme", es / fr "participa sin cuenta" /
  "participe sans compte" (invitado/a and invité(e) are gendered). Every other rough case keeps the generic sentence
  ("not enough data on this line-up or puzzle yet": a new line-up of registered players, a puzzle without a difficulty,
  a big team). A blank guest name does not count. (The recap reads the guests from the result's people; an imported
  result with unclaimed people never has a frozen row - only the add handler writes one.)
- **Guests only**: a registered member without a solo pace is not known at the render points (`LineUp` carries no pace;
  the forward path's `GroupRowInputs::$unknown` is a count that by design never leaves the class; the frozen row stores
  no such fact), and naming one would be a fact about one member (D6).
- **Where**: the puzzle page card's rough note (`_card_line_up`, `LineUp::roughNote()` from `LineUp::guestNames()` -
  the guest members' labels, which `ViewerLineUps` already reads) and the list line's sheet basis row (`_sheet_values`) -
  +0 statements; the recap (`RecapGroupPredictionCard::$roughNote`, built by `RecapGroupPredictionCardBuilder` from the
  stored `rough` and the result's own line-up - `RecapGroupPredictionCards::guestNamesOf()` over the solve's people,
  +0: the frozen row is dropped whenever that line-up changes, so the result's people are the stored line-up). The
  line-up's member card / full recap says "… you add together" (`insights.line_up.rough_guest.*`,
  `recap_prediction.group.rough_guest.*`), another member's neutral recap "… added together"
  (`recap_prediction.group.rough_guest_other.*`). The chooser / "Estimates for" rows and the list line print only
  the wider range with "?" - no sentence, unchanged (a one-line row). `data-rough-reason="guest|generic"` marks the sentence for tests.
- **Known edge**: a guest line-up with 10+ results together that is rough for another reason (a puzzle without a
  difficulty) also gets the guest sentence; `resultsTogether` is at hand for a cutoff if wanted.
- **Tests**: `RecapGroupPredictionCardBuilderTest::testARoughPredictionSaysWhyWhenTheLineUpHasAGuest` (one / many /
  blank / registered / firm), `AddedTimeRecapGroupPredictionTest::testARoughPredictionNamesTheGuestOfTheLineUp`
  (stored rough row, member + other member, registered pair generic), `LineUpEstimatesDisplayTest` (the Grandma team's
  card + wishlist sheet = guest; a new line-up of registered players and the pair rough by the puzzle = generic).

## As built (step 6, 2026-12-12): Insights "How you do together" + methodology

- **Where**: the existing Insights section 13 "Pairs & teams" (lazy frame `insights_pairs`), not a second section -
  two different "x % faster together" numbers on one page would contradict. Its per-pair number and verdict now come
  from the pair/team model; the period-filtered parts stay (`PairsTeamsSynergy`: the counts for the free lock, "Together
  vs. you alone", the best results together against the rule - per-result comparisons inside the filters). **One c in
  the whole section**: the best results' expected time = the model's c (`GroupPredictionModel::coordination()`: a first
  try = nobody knew the puzzle, a repeat = every member had seen it, read by `GetGroupModelParameters` in place of the
  old `group_coordination_constant` statement - still 4 statements) × the Insights difficulty ÷ the as-of paces; the
  seeds without a fit. The note's "pairs +18 %" is the c a best result's "x % faster" is measured against.
- **Read**: `Services\Insights\LineUpSynergies::forViewer()` = ONE statement (`Query\GetLineUpSynergyInputs`) for every
  pair/team of the viewer with a result together (not waiting for verification), none with a member blocked **either
  way** (D7), members masked by `PrivateProfileAccess` (a hidden one = "Hidden Puzzler", no id). It reads the stored
  model state with the forward path's own SQL fragments (`GetLineUpEstimateInputs::fitAndBuildSql()` / `membersSql()`)
  and parser (`GroupForwardInputs::membersOf()`), then `GroupPredictionModel::predictRow()` on an average puzzle (k 0,
  no score, no picture → ln D = 0), a first try, never at an event:
  - the **rule part** = `exp(base)` = c(size, first try) × D ÷ R, R = Σ 1 / (paceᵢ × e^driftᵢ) now at the piece count
    the line-up solves most (`mode()`, the larger one on a tie) - "Your paces combined: ≈ 21:48 for an average
    500-piece puzzle"; c per size listed in the note from `GroupPredictionModel::firstTryCoordination()` ("pairs +18 %");
  - the **synergy** = `predictRow()->synergy` = the stored residual sums faded to now (half-life 180 days), shrunk toward
    the members' offsets with the fit's κ - shown as e^s − 1 ("6 % faster"). Pinned equal to the synergy inside the
    forward path's estimate of the same line-up (`LineUpSynergiesTest`). Never actual ÷ the full prediction.
- **Honesty** (`LineUpSynergies::MIN_RESULTS` 5, `AS_EXPECTED` 3 %): below 5 results the model compared no number at all
  ("Too few to compare", the count) - s would be mostly the members' offsets with other people (D8); from 5 the number, with
  "early read" while the line-up's own faded weight is below κ (`kappa_known`, 12 on production 2026-12-12) and a note
  that it still leans on the other pairs/teams; ±3 % = "As expected", beyond = "Great match" (green) / "Better apart"
  (calm ink, never red). A guest or a member without a pace: "No solo pace", no rule part, no synergy (s would absorb the
  unknown pace). No v2 fit or no stored state: no list (a calm "shows here after the next nightly update"), never v1.
- **Not filtered**: the list is all results together (recent ones count most) whatever the page's period / pieces
  filters; the note says so. The rest of the section keeps following the filters.
- **Members only**, like the section: a free player's frame is built without the statement (the lock keeps its real
  counts from `PairsTeamsSynergy`), no number or name reaches their HTML. Benefits list unchanged (the Insights item
  covers it; #760 already says "alone or with your pair or team").
- **Time predictions switched off**: the synergy stays (it is about results), the paces' ≈ time is left out (an
  expected time).
- **Blocks either way in the whole section**: `GetInsightsGroupResults` marks a member who blocked the player as
  `blocked` too (one EXISTS per member in the same statement), and the Insights cache fingerprint
  (`GetInsightsFingerprint`) includes which teammates blocked the player (through their teams - the unique index), so such a block is never served from the cache.
- **Cost**: the frame on a cache miss = key 1 + `PairsTeamsSynergy` ≤ 4 + 1 (members) = ≤ 6 / ≤ 5 free
  (`InsightsFramesBudgetTest`); `InsightsCacheKey::FORMAT` 3 (`InsightsPairsFrame`, `GroupSynergy` without the
  ShrunkEffect / verdict).
- **Platforms**: plain HTML/CSS text rows (`.ins-row--together`, no picture column; the verdict wraps under the percent
  at 320 px), the same on the web and in both apps; a row links to the pair's/team's page. What the paces predict is
  printed like the estimate cards (`|estimate_time`: EstimateTime's rounding, "≈ 25min"), never as a stopwatch time.
- **Methodology** (`templates/methodology/index.html.twig`, section 5, anchor `#pair-team-estimates`, texts
  `puzzle_intelligence.methodology.prediction_group_*`): the paces combined, a coordination factor per size (fitted
  nightly, first try and repeat), the history together fading over 180 days (leaning on the other pairs/teams when
  thin), the own earlier time for repeats, rough estimates without a likely window, the freeze. **No hit rate and no
  "1 in 2" claim** (STATUS.md "Gate verdict") - it says the share inside the windows will be shown once enough real
  results are in (`MethodologyControllerTest` pins the absence of any percentage there).
- **Texts**: `insights.pairs.synergy.*`, `insights.pairs.takeaway.none_stands_out_yet` in all 6 locales (the strips'
  `insights.pairs.axis.*` and `takeaway.none_stands_out` removed); the results plural covers 0 and 1
  (`OnlinePluralMessagesTest`).
- **Tests**: `LineUpSynergiesTest` (parity with the forward path, rule part, thresholds, guest, blocks either way, private
  partner, fails closed, one statement), `InsightsFramesControllerTest` (member rows, free HTML without them, predictions
  off), `InsightsFramesBudgetTest`, `InsightsCacheTest` (a block by somebody else), `PairsTeamsSynergyTest` (reverse
  block), `BlocklistCanaryTest` + `PrivateProfileCanaryTest` (the list, both block directions), `MethodologyControllerTest`.

## As built (step 7, 2026-12-22): Insights "Pairs and teams" opens on who you puzzle with

A player with 70+ line-ups got one endless list of "Not sure yet", and percentages few people look for. Now:

- **The list**: `LineUpSynergies` orders by the last time together (`LineUpSynergy::$lastTogetherAt`), the line-ups the
  viewer archived (`puzzling_team_archive`) last. 5 pairs and 5 teams show, "Show 10 more" opens the next ones - every row
  is in the page, so search needs no request. The takeaway names who they puzzle with most often (`mostOften()`).
- **The comparison is a switch**, "Compare with your solo paces", off by default and remembered on the device
  (`localStorage`, `insights_pairs_controller.js`). It is one class (`.ins-pairs.is-comparing`): `[data-compare]` shows
  with it (percentages, the paces' time, "Together vs. you alone", best results, notes, the best-match takeaway),
  `[data-plain]` without it. A new number in this section gets `data-compare`.
- **"Find someone or set up a team"** is folded. The search looks through the names of every pair/team and everybody in it
  the viewer may see (`searchText()`: a hidden partner never), accents ignored. Under it `InsightsLineUpPeopleController`
  (`/{_locale}/insights/pairs-and-teams/people`, members only) lists `ViewerLineUps::peopleToChoose()`; ticking people
  shows what they did together and `LineUpSynergies::combinedPace()` for 500 pieces - the same rule part as the rows'
  (pinned by `LineUpSynergiesTest`). Codes travel, never player ids.
- A pair/team with a name also says who is in it. A puzzle opened from this section or from a pair's/team's page opens its
  estimates on that kind's tab (`puzzle_path_from_result()`).
- **The pair's/team's own page** shows the same number to its members with a membership (`LineUpSynergies::forTeam()`, one
  statement; nothing below 5 compared results), and "Pick a puzzle" opens the Puzzle Picker with `solving` = that team. The
  finder's result has the link too, for a pair/team that exists (the picker knows only those).
- **Cache**: `InsightsCacheKey::FORMAT` 4; the fingerprint has the viewer's archived teams.
- **Platforms**: Bootstrap's `form-switch` and `details`, as the apps' other pages use them; no bar button, no app release.
- **Tests**: `LineUpSynergiesTest` (order, archived last, combined pace), `InsightsFramesControllerTest` (default off, the
  people frames), `BlocklistCanaryTest` + `PrivateProfileCanaryTest` (the people frame).
