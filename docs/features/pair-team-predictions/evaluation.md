# Pair and team predictions - model v2 evaluation (2026-12-11)

What step 1 of [`STATUS.md`](./STATUS.md) measured: model v2's parts H1-H5 ([`README.md`](./README.md) "Model v2 -
hypotheses") against the pass criteria fixed before running, on three time splits. Nothing here is shown to players.
The code: `GroupPredictionModel` (`MODEL_VERSION` 2, `KILLED_PARTS`), `GroupModelParameters::V2_PARTS`,
`myspeedpuzzling:evaluate-group-predictions`. As built: `docs/features/puzzle-intelligence/README.md` "Model v2".

## Model v3 (2026-12-13) - v2 corrected by explicit terms, side by side

[`README.md`](./README.md) "Model v3" has the design. Measured on the local copy of production (times to 2026-12-12)
with `evaluate-group-predictions --fit-before=2026-09-01,2026-10-01 --variant=shipped --variant=v3 --json` (and
`--v3-ablation` for the parts): fitted before the cut, every result from the cut on predicted as of its moment. **Typical
miss** = e^(mean |ln actual ÷ predicted|) − 1; hits = share inside the 50 % / 80 % windows. "v2" = the shipped v2
(`KILLED_PARTS` off), "v3" = v2 + the kept parts (puzzle, situation, team, guests, interactions, brand × size; v2's
windows moved with the centre; `V3_KILLED_PARTS` off).

| slice | n (09-01) | v2 → v3, cut 2026-09-01 | hits v2 → v3 | n (10-01) | v2 → v3, cut 2026-10-01 | hits v2 → v3 |
|---|---:|---|---|---:|---|---|
| all | 11,233 | 13.17 % → 12.90 % (**−2.1 %**) | 48.9/78.5 → 49.6/78.9 | 7,916 | 13.56 % → 13.31 % (**−1.8 %**) | 49.0/78.4 → 49.8/78.6 |
| first tries | 6,294 | 14.67 % → 14.34 % (−2.3 %) | 47.8/77.7 → 48.9/78.1 | 4,478 | 15.11 % → 14.77 % (−2.2 %) | 48.6/77.8 → 49.7/78.0 |
| repeats | 4,939 | 11.27 % → 11.09 % (−1.6 %) | 50.4/79.5 → 50.4/80.0 | 3,438 | 11.59 % → 11.44 % (−1.3 %) | 49.5/79.1 → 49.9/79.5 |
| unknown members 0 | 5,633 | 11.24 % → 10.96 % (−2.5 %) | 48.4/77.8 → 48.8/78.4 | 3,845 | 11.46 % → 11.23 % (−2.0 %) | 49.0/78.2 → 49.4/78.4 |
| unknown members 1 | 4,324 | 13.68 % → 13.47 % (−1.5 %) | 49.2/79.5 → 50.1/79.7 | 3,084 | 14.11 % → 13.91 % (−1.5 %) | 48.4/78.4 → 49.6/78.5 |
| unknown members 2+ | 1,276 | 20.17 % → 19.81 % (−1.8 %) | 50.2/78.1 → 50.9/78.9 | 987 | 20.35 % → 19.87 % (−2.4 %) | 50.9/79.1 → 51.6/79.8 |
| with a guest | 3,760 | 15.95 % → 15.67 % (−1.7 %) | 49.3/79.1 → 50.1/79.3 | 2,739 | 16.36 % → 16.01 % (−2.1 %) | 49.1/78.8 → 50.2/79.1 |
| size 2 | 8,535 | 11.82 % → 11.63 % (−1.6 %) | 49.2/78.9 → 49.7/79.2 | 5,979 | 12.04 % → 11.87 % (−1.4 %) | 49.1/78.6 → 49.7/78.8 |
| size 3 | 410 | 19.35 % → 19.21 % (−0.7 %) | 45.6/73.9 → 46.3/73.9 | 296 | 19.20 % → 19.11 % (−0.4 %) | 46.6/75.7 → 47.0/76.3 |
| size 4+ | 2,288 | 17.19 % → 16.66 % (−3.1 %) | 48.4/78.0 → 49.7/78.7 | 1,641 | 18.25 % → 17.66 % (−3.2 %) | 49.0/77.9 → 50.7/78.4 |
| repeat after own earlier time | 910 | 9.86 % → 9.86 % (v2's) | 46.5/77.5 → same | 619 | 10.00 % → 10.00 % (v2's) | 43.9/76.6 → same |

The lab's −1.9 % (stored production rows, test from 2026-10-15) holds on honest cuts: −2.1 % / −1.8 %.

**Every slice with n ≥ 200** (the evaluator's ~50 slices per cut, unrounded) - worse than v2: repeats where every member
had solved the puzzle before 9.52 → 9.57 % / 9.55 → 9.61 % (+0.6 % / +0.7 %, n 1,604 / 1,083 - the own-time repeats in
it are unchanged, so the others lose ~1 %), repeats with 2+ unknown members +0.7 % / +1.1 % (n 310 / 259), repeats of
teams of 4 +0.0 % / +0.7 % (n 515 / 365). Under the v2 evaluation's 1.5 % bar, but consistent on both cuts for "knowers
all". Hits moving more than 2 points: repeats on a shrunk difficulty 50 % 55.1 → 58.7 / 55.4 → 58.5 (n 332 / 258,
further from 50), repeats nobody had solved 50 % +1.8 / +3.1 (n 809 / 585), first tries on a picture-only difficulty
43.0 → 45.6 (10-01, n 528, toward 50), first tries at experience 3-9 48.9 → 51.0 (10-01). First tries on a puzzle
without any difficulty stay broken (36.9 → 36.4 % / 37.5 → 36.6 % in the 50 % window; v2's known gap).

**Ablation** (the full v3 - every part on, incl. volume and re-fitted windows - without one part, all results; a part is
kept only with a gain on both cuts; with volume and windows now killed, `--v3-ablation` reproduces these rows only
approximately):

| part | v3 without it, 09-01 | 10-01 | verdict |
|---|---|---|---|
| (every part, incl. volume) | 12.90 % (−2.1 %) | 13.30 % (−1.9 %) | |
| `corr_puzzle` | 12.98 % (−1.5 %) | 13.37 % (−1.4 %) | kept - the largest (picture × size 4+, ln D × size 4+) |
| `corr_team` | 12.94 % (−1.7 %) | 13.35 % (−1.6 %) | kept - despite the overlap with v2's synergy |
| `corr_situation` | 12.94 % (−1.7 %) | 13.34 % (−1.7 %) | kept |
| `corr_interactions` | 12.92 % (−1.9 %) | 13.33 % (−1.8 %) | kept |
| `corr_brand` | 12.92 % (−1.9 %) | 13.31 % (−1.8 %) | kept (κ 100, ~125 offsets) |
| `corr_guests` | 12.91 % (−2.0 %) | 13.31 % (−1.8 %) | kept - gain on both cuts, but tiny (mean |log error| 0.1213 → 0.1214 / 0.1249 → 0.1250 without it): within noise |
| `corr_volume` | 12.90 % (−2.1 %) | 13.31 % (−1.8 %) | **killed** - no gain on 09-01 (0.1213 either way), 0.0001 on 10-01: within noise |
| `corr_history` | no change (12.92 % / 13.33 % with and without, first run) | | **killed** |
| `corr_unrated` (k = 0) | no change (12.92 % / 13.33 %, first run) | | **killed** |
| `corr_windows` (re-fitted windows) | same centre; hits 48.6/78.2 · 48.6/78.1 re-fitted vs 49.6/78.9 · 49.9/78.6 with v2's scale moved; first-try 50 % width 19.5 vs 20.2 % | | **killed** - the re-fit is narrower but fitted on the rows the correction learned from, so it under-covers out of period; v2's scaled windows hold (task: "v2's scaled windows if those hold") and save a replay a day |
| correcting repeats after the own earlier time | +2.0 % / +2.0 % on that slice (n 910 / 619, first run) | | **left out** - those stay v2's (`GroupPredictionModel::corrects()`) |

Fitted coefficients of the final v3 (cut 2026-10-01): intercept −0.009, picture +0.18, ln D −0.033, picture × [4+]
+0.36, ln D × [4+] −0.28, ln D × [3] +0.035, team residual +0.14, repeat +0.016, guests +0.013, guests × first try
−0.009, first try × [4+] +0.015, event −0.006, brand × size offsets with κ 100. Big teams lean on the picture estimate
far more than v2's ln D assumes. On all data (the local daily job) the team residual's coefficient is +0.24.

**Flip rule (proposed, not decided)** - v3 beats v2 on both cuts: **yes** (−2.1 % / −1.8 %, every printed slice
better or equal); no slice worse beyond noise: **yes by the v2 evaluation's 1.5 % bar** (worst +1.1 % on n 259; "knowers
all" repeats +0.6 / +0.7 % on both cuts is the one to watch live); 50 % / 80 % hits within ±2 points: **overall yes**
(+0.7 / +0.8 points, closer to 50 / 80), **not on every slice** (repeats on a shrunk difficulty +3.6 / +3.1 away from 50,
repeats nobody had solved +3.1 at 10-01). So: accuracy passes, windows pass overall and fail the strict per-slice
reading on two small repeat slices. Next evidence is live: two weeks of v3 `group` rows next to v2's on production
(`evaluate-prediction-candidate --candidate=group:3 --reference=group:2`), then Jan decides.

**Cost** (local copy, Docker VM shared with other worktrees - wall times are noisy, compare within a row):

| daily `fit-group-prediction-model --rows` (`memory_limit=1G`, `APP_DEBUG=0`, warm cache) | wall inside the command | load | v3's part | resident peak | PHP peak |
|---|---:|---:|---:|---:|---:|
| main (v1 + v2), nothing to write - two runs back to back | 34.7 / 38.2 s | 16.1 / 17.4 s | - | 385 / 368 MB | 316 MB |
| this branch with the re-fitted windows still on, v3's first fill (84,083 times written, reconstructed) | 68.9 s | 21.7 s | 16.3 s | 419 MB | 338 MB |
| the same, next day (nothing to write) | 56.5 s | 20.2 s | 15.1 s | 389 MB | 330 MB |
| **final v3** (re-fitted windows killed), next days (nothing to write) - two runs | 47.8 / 57.2 s | 20.0 / 22.0 s | 7.9 / 10.2 s | 387 / 378 MB | 330 MB |
| evaluation, 2 cuts × 10 variants (`--v3-ablation`, `memory_limit=2G`) | load 11.9 s + 222 s | | | 365 MB | 309 MB |

So the final v3 adds ~3-5 s to the load (the brand column + `GetGroupMemberSoloCounts`, ~80k rows held until the set is
built) and ~8-10 s of fitting (v2's windowless replay, the correction's inputs, Huber with 3 backfit rounds - 34
iterations over 63k rows and 14 terms - plus v3's replay with yesterday's fit in step 1), and +14 MB PHP peak; the
re-fitted windows cost another ~6 s. Production ran 28 s / 365 MB on 2026-12-12; expect ~40 s and ~380-400 MB there -
inside the 1 GB limit. The solo-count statement still runs while `corr_volume` is killed (one constant to switch it back
on; ~1 s).

## Verdict

| Part | Verdict | First-try error with the part (joint test: full v2 against full v2 without it), 04-01 / 06-01 / 10-27 | Why |
|---|---|---|---|
| H1 per-size coordination | **kept** | −0.96 % / −1.43 % / −4.61 % (against the shipped set: −1.16 % / −1.29 % / −4.30 %) | better on all three splits, no first-try slice worse by more than 1.5 %. Size 6+ first tries: bias +0.209 / +0.181 / +0.194 (v1) → +0.130 / +0.096 / +0.016, 50 % hits 25-29 % → 51 % |
| H2 who knows the puzzle | **killed** | as pre-registered (H2a): +0.00 % / +0.00 % / −0.14 %; redesigned (H2b): +0.24 % / −0.08 % / +0.00 % | first-try error not better on all splits. H2a also made "first: knowers some" 5.9 % / 7.5 % worse (n 173 / 122). It does help repeats: −1.1 % / −1.9 % / −1.2 % in the full v2, −2.1 % / −2.2 % / −1.6 % on top of the shipped set (0.1056 → 0.1034, 0.1058 → 0.1035, 0.1105 → 0.1087) - not the bar |
| H3 "splits well" puzzle offset | **killed by the bar as written - Jan's call** | −3.67 % / −4.23 % / −2.74 % | "first: size 5" at 10-27 (n = 70) 0.1886 → 0.1922 (+1.9 %); the bar has no n floor, so it fails. At 10-27 it also makes repeats worse: 0.1087 → 0.1098 overall, "experience 10+" (n 1,125) +2.3 %, "unknown members 0" (n 1,063) +1.7 % (repeats are not in the bar as read here). The largest first-try gain of all parts; one constant (`KILLED_PARTS`) to keep it - see "Decisions for Jan" |
| H4 base = shown solo predictions | **killed on cost** (accuracy not measured) | - | the only as-of path to a member's v7 prediction at a group solve (`PredictionReconstructor::reconstructUnsaved()`) costs 300 ms per member and result: ~95 s a day for the new results alone (317 a day), ~13 h for the 156,157 existing ones - the limit is 2 × v1 ≈ 18 s. Its fit is also today's, not before the cut |
| H5 window levels (kind × experience, size 5+, tails per scale band) | **kept** | no effect on error (windows only) | slices n ≥ 200 outside the window bar, shipped set without → with: 10 → 5, 9 → 6, 13 → 8; mean miss 4.28 → 3.40, 4.29 → 3.30, 5.31 → 4.27 points (judging a window-only part by the window bar is this evaluation's reading) |
| H5 daily recalibration | **killed** | no effect on error | it made windows worse on all three splits - in the full v2 (outside the bar 8 → 11, 7 → 13, 13 → 19; mean miss 3.33 → 4.08, 3.43 → 4.63, 5.49 → 5.88) and on top of the shipped set (5 → 13, 6 → 14, 8 → 13; 3.40 → 5.19, 3.30 → 4.59, 4.27 → 4.75). Its factors are ±5-10 % noise: last quarter's miss does not predict the next one's |
| **Window bar** (every slice n ≥ 200 within 47-53 % / 77-83 % on every split) | **not met** by any variant | - | shipped v2 misses it on 5 / 6 / 8 slices (v1: 8 / 12 / 14) - listed below with their intervals. The worst by far: first tries of a puzzle without any difficulty (35-39 % / 61-64 %) |

**Shipped v2 = v1 + H1 + H5's window levels** (`KILLED_PARTS` = knowers, puzzle, calibration). First-try error
0.1295 → 0.1280, 0.1318 → 0.1301, 0.1488 → 0.1424; against v1's stored live rows (Nov-Dec, daily refits) 0.1498 →
0.1416 on the same 2,670 first tries.

### Decisions for Jan

1. **H3** (puzzle offset): the bar kills it on one slice of 70 first tries by 1.9 % (0.0036 of error) while it improves
   all first tries by 2.7-4.2 % on every split - the single largest gain. The cost on the other side: on the newest
   split it makes repeats 1.0 % worse (experienced pairs' repeats +2.3 %, n 1,125) - the offset learned from first
   tries and repeats alike over-corrects puzzles a line-up already knows. Keeping it means removing `PART_PUZZLE` from
   `KILLED_PARTS` (then first-try error 0.1231 / 0.1246 / 0.1385 - the "shipped + puzzle" column; windows outside the
   bar 6 / 6 / 13, mean miss 3.30 / 3.31 / 5.37). I did not keep it: adding an n floor after seeing the result is loosening the bar.
2. **H4**: killed on cost by the pre-registered limit, so "Alone" comes from the members' paces, as decided. A later
   retry would need a batch as-of path inside `CandidateModelFitter` (see "H4").
3. **Puzzles without any difficulty** (16 % of the recent first tries): no window design here fixes them; the fix is
   upstream - a picture estimate for a new puzzle soon after it is added (see "The window bar").

## Shipped v2 against v1 and the full v2

| split | variant | first tries n | error | bias | 50 · 80 % | width 50 / 80 | repeats n | error | bias | 50 · 80 % | slices n ≥ 200 outside the bar | mean miss (points) |
|---|---|---:|---:|---:|---|---|---:|---:|---:|---|---:|---:|
| 2026-04-01 | v1 | 14693 | 0.1295 | -0.003 | 49.3 · 79.6 | 0.20 / 0.44 | 11703 | 0.1057 | +0.017 | 50.9 · 80.3 | 8 / 41 | 5.02 |
| 2026-04-01 | v2 | 14693 | 0.1234 | -0.004 | 49.3 · 79.4 | 0.19 / 0.40 | 11703 | 0.1031 | +0.012 | 49.6 · 78.0 | 11 / 41 | 4.08 |
| 2026-04-01 | shipped | 14693 | 0.1280 | -0.003 | 50.3 · 80.2 | 0.20 / 0.44 | 11703 | 0.1056 | +0.017 | 50.8 · 80.3 | 5 / 41 | 3.40 |
| 2026-06-01 | v1 | 10914 | 0.1318 | -0.000 | 48.6 · 78.5 | 0.20 / 0.43 | 8771 | 0.1057 | +0.020 | 50.7 · 80.3 | 12 / 40 | 5.25 |
| 2026-06-01 | v2 | 10914 | 0.1245 | -0.003 | 47.1 · 78.0 | 0.18 / 0.40 | 8771 | 0.1023 | +0.016 | 49.5 · 79.1 | 13 / 40 | 4.63 |
| 2026-06-01 | shipped | 10914 | 0.1301 | -0.002 | 49.4 · 79.2 | 0.20 / 0.43 | 8771 | 0.1058 | +0.020 | 50.5 · 80.4 | 6 / 40 | 3.30 |
| 2026-10-27 | v1 | 2741 | 0.1488 | +0.013 | 46.3 · 75.3 | 0.21 / 0.45 | 2059 | 0.1102 | +0.019 | 49.4 · 79.2 | 14 / 33 | 6.37 |
| 2026-10-27 | v2 | 2741 | 0.1385 | +0.009 | 48.3 · 75.8 | 0.20 / 0.43 | 2059 | 0.1098 | +0.017 | 49.5 · 78.0 | 19 / 33 | 5.88 |
| 2026-10-27 | shipped | 2741 | 0.1424 | +0.006 | 48.5 · 77.3 | 0.21 / 0.45 | 2059 | 0.1105 | +0.019 | 49.2 · 79.7 | 8 / 33 | 4.27 |

"Mean miss" = the mean over slices with n ≥ 200 of |50 % hits − 50| + |80 % hits − 80| (points). The full v2 has the
best error but the worst windows: its puzzle offset and knowers buckets narrow the windows more than they earn.

## The window bar - slices still outside it

The bar: every slice with n ≥ 200 within 47-53 % (50 % window) and 77-83 % (80 % window) on every split. At n = 200
the sampling interval alone is about ±7 points for the 50 % window, so a slice near the edge can miss by chance; the
95 % (Wilson) intervals are next to each.

**shipped**

| split | slice | n | 50 % hits (95 % interval) | 80 % hits (95 % interval) | bias |
|---|---|---:|---|---|---:|
| 2026-04-01 | first: difficulty image | 2281 | 45.2 (43.1-47.2) | 76.5 (74.8-78.2) | +0.002 |
| 2026-04-01 | first: difficulty none | 517 | 35.0 (31.0-39.2) | 61.1 (56.9-65.2) | +0.056 |
| 2026-04-01 | repeats: knowers none | 1923 | 48.8 (46.6-51.1) | 76.7 (74.8-78.5) | +0.048 |
| 2026-04-01 | repeats: difficulty image | 218 | 42.2 (35.8-48.8) | 76.6 (70.6-81.7) | +0.040 |
| 2026-04-01 | repeats: event yes | 557 | 54.0 (49.9-58.1) | 82.6 (79.2-85.5) | -0.002 |
| 2026-06-01 | first: size 3 | 403 | 47.4 (42.6-52.3) | 76.9 (72.6-80.8) | -0.006 |
| 2026-06-01 | first: difficulty image | 1613 | 43.2 (40.8-45.6) | 74.8 (72.6-76.8) | +0.003 |
| 2026-06-01 | first: difficulty none | 513 | 36.8 (32.8-41.1) | 62.6 (58.3-66.6) | +0.047 |
| 2026-06-01 | first: event yes | 2554 | 46.3 (44.4-48.2) | 76.9 (75.2-78.5) | -0.017 |
| 2026-06-01 | repeats: difficulty shrunk | 600 | 53.5 (49.5-57.5) | 80.7 (77.3-83.6) | +0.025 |
| 2026-06-01 | repeats: event yes | 391 | 54.5 (49.5-59.3) | 82.1 (78.0-85.6) | +0.006 |
| 2026-10-27 | first: size 4 | 521 | 48.0 (43.7-52.3) | 75.4 (71.6-78.9) | +0.027 |
| 2026-10-27 | first: experience 0 | 532 | 47.4 (43.2-51.6) | 75.2 (71.3-78.7) | +0.016 |
| 2026-10-27 | first: experience 1-2 | 399 | 46.9 (42.0-51.8) | 77.4 (73.1-81.3) | +0.025 |
| 2026-10-27 | first: unknown members 2+ | 428 | 48.8 (44.1-53.6) | 76.2 (71.9-80.0) | +0.020 |
| 2026-10-27 | first: difficulty none | 452 | 38.9 (34.6-43.5) | 64.4 (59.9-68.7) | +0.052 |
| 2026-10-27 | first: event yes | 828 | 47.9 (44.6-51.4) | 76.2 (73.2-79.0) | -0.016 |
| 2026-10-27 | repeats: knowers none | 364 | 49.7 (44.6-54.8) | 72.8 (68.0-77.1) | +0.044 |
| 2026-10-27 | repeats: own earlier time yes | 369 | 44.4 (39.5-49.5) | 75.3 (70.7-79.5) | +0.015 |

**v1**

| split | slice | n | 50 % hits (95 % interval) | 80 % hits (95 % interval) | bias |
|---|---|---:|---|---|---:|
| 2026-04-01 | first: size 6+ | 287 | 25.4 (20.7-30.8) | 50.9 (45.1-56.6) | +0.209 |
| 2026-04-01 | first: experience 3-9 | 3023 | 46.1 (44.3-47.8) | 77.1 (75.5-78.5) | +0.001 |
| 2026-04-01 | first: difficulty image | 2281 | 44.7 (42.7-46.8) | 75.8 (74.0-77.5) | +0.003 |
| 2026-04-01 | first: difficulty none | 517 | 31.5 (27.7-35.7) | 56.5 (52.2-60.7) | +0.069 |
| 2026-04-01 | first: event yes | 3417 | 44.8 (43.1-46.4) | 75.9 (74.4-77.3) | -0.014 |
| 2026-04-01 | repeats: knowers none | 1923 | 48.8 (46.6-51.1) | 76.5 (74.6-78.4) | +0.049 |
| 2026-04-01 | repeats: difficulty image | 218 | 44.5 (38.1-51.1) | 77.1 (71.0-82.1) | +0.039 |
| 2026-04-01 | repeats: own earlier time yes | 2015 | 48.2 (46.0-50.4) | 77.0 (75.1-78.8) | +0.003 |
| 2026-06-01 | first: size 3 | 403 | 48.1 (43.3-53.0) | 76.9 (72.6-80.8) | -0.004 |
| 2026-06-01 | first: size 6+ | 272 | 29.0 (24.0-34.7) | 54.8 (48.8-60.6) | +0.181 |
| 2026-06-01 | first: experience 0 | 1902 | 46.6 (44.4-48.9) | 77.5 (75.6-79.3) | +0.005 |
| 2026-06-01 | first: experience 3-9 | 2251 | 46.6 (44.5-48.7) | 77.3 (75.6-79.0) | +0.003 |
| 2026-06-01 | first: unknown members 2+ | 1487 | 46.3 (43.8-48.9) | 76.5 (74.3-78.6) | +0.010 |
| 2026-06-01 | first: difficulty image | 1613 | 42.7 (40.3-45.1) | 74.3 (72.1-76.4) | +0.004 |
| 2026-06-01 | first: difficulty none | 513 | 33.5 (29.6-37.7) | 56.9 (52.6-61.1) | +0.059 |
| 2026-06-01 | first: event yes | 2554 | 43.4 (41.5-45.3) | 74.0 (72.3-75.7) | -0.010 |
| 2026-06-01 | repeats: size 3 | 329 | 46.8 (41.5-52.2) | 79.3 (74.6-83.4) | +0.032 |
| 2026-06-01 | repeats: size 4 | 780 | 51.4 (47.9-54.9) | 84.1 (81.4-86.5) | -0.000 |
| 2026-06-01 | repeats: experience 1-2 | 1061 | 53.1 (50.1-56.0) | 80.8 (78.3-83.0) | +0.022 |
| 2026-06-01 | repeats: own earlier time yes | 1525 | 46.6 (44.1-49.1) | 76.7 (74.5-78.7) | +0.010 |
| 2026-10-27 | all | 4800 | 47.6 (46.2-49.1) | 77.0 (75.8-78.1) | +0.016 |
| 2026-10-27 | first tries | 2741 | 46.3 (44.4-48.2) | 75.3 (73.7-76.9) | +0.013 |
| 2026-10-27 | first: size 4 | 521 | 48.6 (44.3-52.8) | 75.4 (71.6-78.9) | +0.021 |
| 2026-10-27 | first: experience 0 | 532 | 45.1 (40.9-49.4) | 72.4 (68.4-76.0) | +0.034 |
| 2026-10-27 | first: experience 1-2 | 399 | 43.4 (38.6-48.3) | 72.2 (67.6-76.3) | +0.029 |
| 2026-10-27 | first: experience 3-9 | 594 | 44.4 (40.5-48.5) | 74.8 (71.1-78.1) | +0.024 |
| 2026-10-27 | first: unknown members 0 | 1227 | 46.3 (43.5-49.1) | 75.0 (72.5-77.3) | +0.013 |
| 2026-10-27 | first: unknown members 2+ | 428 | 43.9 (39.3-48.7) | 71.0 (66.6-75.1) | +0.039 |
| 2026-10-27 | first: knowers none | 2726 | 46.3 (44.4-48.2) | 75.3 (73.6-76.9) | +0.014 |
| 2026-10-27 | first: difficulty none | 452 | 33.2 (29.0-37.7) | 58.2 (53.6-62.6) | +0.066 |
| 2026-10-27 | first: event yes | 828 | 41.9 (38.6-45.3) | 70.8 (67.6-73.8) | +0.013 |
| 2026-10-27 | repeats: experience 3-9 | 385 | 50.4 (45.4-55.4) | 76.4 (71.9-80.3) | +0.008 |
| 2026-10-27 | repeats: knowers none | 364 | 48.6 (43.5-53.8) | 72.8 (68.0-77.1) | +0.045 |
| 2026-10-27 | repeats: own earlier time yes | 369 | 44.2 (39.2-49.3) | 73.7 (69.0-77.9) | +0.015 |

What stands out:
- **First tries of a puzzle without any difficulty** (no solves, no picture estimate yet): 35-39 % / 61-64 % on every
  split, bias +5 %, error 0.23-0.24 (v1 live on production: 33.1 % / 59.1 % on 492 first tries - real, not an artifact
  of the copy). 452 of the 517 since April are after 2026-10-27: new puzzles waiting for their picture estimate. A level
  of their own in the window scale was tried and made it worse (31-37 %): the fit only sees the old puzzles that never
  got an estimate, which are not like the new ones. Fix upstream (estimate a new puzzle's picture soon after it is
  added) or show these as rough (they are: expected error above 0.15).
- **At events** first tries were too narrow before (v1 44.8 / 43.4 / 41.9 %); now 46.3-47.9 %.
- **Own repeats** at 10-27: 44.4 % / 75.3 % - as v1 (44.2 % / 73.7 %).
- **Repeats nobody in the line-up had solved**: bias +4.4-4.8 % on every split - the evidence H2 was about; the
  bucket that fixes it was killed on the first-try bar.

### The "rough" flag (contract field `LineUpEstimate::rough`)

Proposed: rough = the prediction's expected error (mean |scaled residual| of its kind and scale band × its window scale)
above **0.15**. Shipped set:

| split | first tries rough: n, error, expected | not rough | repeats rough | not rough |
|---|---|---|---|---|
| 04-01 | 3,046 · 0.196 · 0.188 (48.1 · 78.8) | 11,647 · 0.110 · 0.111 (50.9 · 80.5) | 1,112 · 0.184 · 0.175 (45.5 · 77.4) | 10,591 · 0.097 · 0.100 (51.3 · 80.6) |
| 06-01 | 2,372 · 0.195 · 0.187 (47.2 · 78.0) | 8,542 · 0.112 · 0.110 (50.1 · 79.5) | 831 · 0.182 · 0.176 (46.3 · 78.2) | 7,940 · 0.098 · 0.100 (51.0 · 80.6) |
| 10-27 | 758 · 0.209 · 0.187 (46.2 · 74.5) | 1,983 · 0.117 · 0.110 (49.4 · 78.3) | 246 · 0.186 · 0.174 (45.9 · 74.8) | 1,813 · 0.100 · 0.101 (49.7 · 80.4) |

It separates well (error 0.19-0.21 against 0.10-0.12) and the expected error tracks the actual one; rough windows are
still a little narrow (45-48 % / 74-79 %). 21-28 % of first tries and 9-12 % of repeats are rough.

## Against v1's stored live rows (fit before 2026-10-27)

v1's live rows were made on production each day with the previous day's fit (12,526 rows, 2026-10-28 to 2026-12-09,
copied to the scratch database before anything ran). The replays use one frozen fit from 2026-10-27, so they are the
harder test. Each cell: error (bias) 50 · 80 % hits, 50 % width.

| slice | n | v1 live (daily refits) | v1 replay | v2 full replay | shipped v2 replay |
|---|---:|---:|---:|---:|---:|
| all | 4696 | 0.1335 (+0.015) 48.2 · 77.3 w 0.19 | 0.1316 (+0.017) 47.8 · 77.0 w 0.19 | 0.1256 (+0.014) 48.9 · 76.8 w 0.18 | 0.1281 (+0.014) 48.9 · 78.3 w 0.19 |
| first tries | 2670 | 0.1498 (+0.009) 46.7 · 75.8 w 0.21 | 0.1479 (+0.014) 46.3 · 75.4 w 0.21 | 0.1377 (+0.009) 48.2 · 76.0 w 0.20 | 0.1416 (+0.006) 48.6 · 77.3 w 0.21 |
| first: size 2 | 1853 | 0.1287 (-0.004) 47.8 · 77.2 w 0.19 | 0.1248 (-0.001) 47.4 · 77.5 w 0.19 | 0.1208 (-0.001) 48.9 · 77.3 w 0.18 | 0.1235 (-0.001) 48.2 · 77.7 w 0.19 |
| first: size 3 | 96 | 0.2045 (+0.005) 47.9 · 77.1 w 0.29 | 0.1982 (+0.006) 46.9 · 76.0 w 0.29 | 0.1914 (+0.017) 47.9 · 76.0 w 0.32 | 0.1989 (+0.007) 45.8 · 78.1 w 0.29 |
| first: size 4 | 496 | 0.1730 (+0.014) 49.0 · 77.6 w 0.28 | 0.1730 (+0.021) 49.0 · 75.2 w 0.27 | 0.1631 (+0.042) 50.2 · 73.6 w 0.24 | 0.1736 (+0.028) 48.4 · 74.8 w 0.27 |
| first: size 5 | 68 | 0.2081 (+0.127) 36.8 · 70.6 w 0.29 | 0.2254 (+0.139) 36.8 · 69.1 w 0.29 | 0.1903 (+0.066) 38.2 · 76.5 w 0.29 | 0.1860 (+0.044) 57.4 · 82.3 w 0.37 |
| first: size 6+ | 157 | 0.2676 (+0.171) 31.2 · 56.0 w 0.29 | 0.2773 (+0.194) 28.7 · 52.9 w 0.30 | 0.2022 (+0.051) 38.2 · 68.2 w 0.28 | 0.1993 (+0.016) 51.0 · 77.7 w 0.39 |
| first: experience 0 | 508 | 0.2270 (+0.027) 44.7 · 73.2 w 0.32 | 0.2204 (+0.035) 45.1 · 72.6 w 0.31 | 0.1988 (+0.023) 50.2 · 74.2 w 0.32 | 0.2064 (+0.017) 47.2 · 75.0 w 0.33 |
| first: experience 1-2 | 381 | 0.1720 (+0.028) 44.9 · 73.0 w 0.21 | 0.1679 (+0.030) 44.1 · 72.4 w 0.21 | 0.1528 (+0.025) 41.7 · 73.0 w 0.21 | 0.1541 (+0.025) 47.8 · 78.0 w 0.21 |
| first: experience 10+ | 1203 | 0.1140 (-0.001) 48.9 · 78.2 w 0.18 | 0.1137 (-0.001) 48.6 · 77.7 w 0.18 | 0.1093 (-0.004) 49.3 · 77.6 w 0.18 | 0.1129 (-0.003) 49.0 · 77.6 w 0.18 |
| first: experience 3-9 | 578 | 0.1419 (+0.022) 45.3 · 75.1 w 0.20 | 0.1423 (+0.028) 44.1 · 74.9 w 0.20 | 0.1334 (+0.021) 48.6 · 76.3 w 0.20 | 0.1360 (+0.015) 49.5 · 78.4 w 0.21 |
| first: unknown members 0 | 1212 | 0.1259 (+0.007) 47.2 · 75.7 w 0.18 | 0.1266 (+0.013) 46.4 · 75.1 w 0.17 | 0.1163 (+0.008) 48.4 · 75.8 w 0.18 | 0.1198 (+0.004) 49.0 · 77.1 w 0.17 |
| first: unknown members 1 | 1053 | 0.1470 (+0.000) 47.2 · 77.5 w 0.21 | 0.1422 (+0.003) 47.1 · 77.6 w 0.21 | 0.1370 (+0.004) 48.7 · 77.1 w 0.20 | 0.1398 (+0.002) 47.8 · 78.2 w 0.21 |
| first: unknown members 2+ | 405 | 0.2287 (+0.047) 44.2 · 72.1 w 0.32 | 0.2265 (+0.046) 44.2 · 70.6 w 0.31 | 0.2037 (+0.047) 46.4 · 73.8 w 0.31 | 0.2112 (+0.023) 49.4 · 75.6 w 0.36 |
| first: knowers all | 1 | 0.0351 (-0.035) 100.0 · 100.0 w 0.16 | 0.0574 (-0.057) 100.0 · 100.0 w 0.15 | 0.0176 (-0.018) 100.0 · 100.0 w 0.16 | 0.0535 (-0.053) 100.0 · 100.0 w 0.15 |
| first: knowers none | 2655 | 0.1496 (+0.010) 46.7 · 75.9 w 0.21 | 0.1479 (+0.015) 46.3 · 75.4 w 0.21 | 0.1378 (+0.009) 48.3 · 76.0 w 0.20 | 0.1416 (+0.007) 48.6 · 77.3 w 0.21 |
| first: knowers some | 14 | 0.2026 (-0.076) 42.9 · 71.4 w 0.20 | 0.1487 (-0.068) 42.9 · 78.6 w 0.19 | 0.1379 (-0.002) 35.7 · 71.4 w 0.19 | 0.1456 (-0.068) 42.9 · 78.6 w 0.20 |
| first: difficulty image | 160 | 0.2139 (-0.011) 43.1 · 68.8 w 0.27 | 0.2091 (-0.023) 41.9 · 69.4 w 0.27 | 0.1940 (-0.011) 41.2 · 71.2 w 0.28 | 0.2090 (-0.023) 40.6 · 70.6 w 0.27 |
| first: difficulty none | 437 | 0.2413 (+0.039) 34.3 · 60.0 w 0.27 | 0.2443 (+0.067) 33.6 · 58.6 w 0.27 | 0.2177 (+0.067) 35.9 · 60.4 w 0.24 | 0.2252 (+0.052) 39.4 · 64.5 w 0.27 |
| first: difficulty shrunk | 556 | 0.1526 (+0.024) 48.2 · 79.9 w 0.24 | 0.1513 (+0.021) 49.3 · 80.0 w 0.23 | 0.1400 (+0.020) 48.7 · 80.6 w 0.21 | 0.1443 (-0.000) 52.7 · 82.0 w 0.25 |
| first: difficulty solves | 1517 | 0.1157 (+0.003) 50.2 · 79.7 w 0.18 | 0.1124 (+0.003) 49.4 · 79.2 w 0.18 | 0.1079 (+0.001) 52.3 · 79.4 w 0.18 | 0.1094 (+0.003) 50.6 · 80.0 w 0.18 |
| first: event no | 1869 | 0.1395 (+0.013) 48.3 · 77.5 w 0.20 | 0.1370 (+0.015) 48.1 · 77.2 w 0.20 | 0.1330 (+0.008) 49.4 · 76.3 w 0.19 | 0.1358 (+0.015) 48.7 · 77.7 w 0.19 |
| first: event yes | 801 | 0.1739 (-0.003) 43.1 · 72.0 w 0.23 | 0.1734 (+0.013) 42.2 · 71.2 w 0.23 | 0.1487 (+0.010) 45.6 · 75.3 w 0.22 | 0.1551 (-0.016) 48.3 · 76.4 w 0.24 |
| repeats | 2026 | 0.1119 (+0.019) 50.1 · 79.2 w 0.17 | 0.1101 (+0.019) 49.6 · 79.1 w 0.17 | 0.1096 (+0.018) 49.7 · 77.9 w 0.16 | 0.1104 (+0.019) 49.4 · 79.6 w 0.17 |
| repeats: size 2 | 1714 | 0.1060 (+0.018) 49.6 · 79.4 w 0.16 | 0.1036 (+0.018) 49.3 · 79.0 w 0.16 | 0.1028 (+0.016) 50.1 · 78.0 w 0.16 | 0.1036 (+0.018) 49.5 · 79.7 w 0.17 |
| repeats: size 3 | 84 | 0.1565 (+0.033) 54.8 · 78.6 w 0.25 | 0.1558 (+0.038) 54.8 · 81.0 w 0.25 | 0.1565 (+0.030) 46.4 · 82.1 w 0.25 | 0.1569 (+0.046) 52.4 · 81.0 w 0.25 |
| repeats: size 4 | 203 | 0.1289 (+0.016) 52.2 · 79.3 w 0.22 | 0.1287 (+0.020) 51.7 · 80.3 w 0.22 | 0.1276 (+0.039) 48.3 · 77.8 w 0.18 | 0.1304 (+0.017) 48.3 · 80.3 w 0.20 |
| repeats: size 5 | 18 | 0.1738 (+0.039) 61.1 · 83.3 w 0.21 | 0.1929 (+0.074) 50.0 · 77.8 w 0.21 | 0.2199 (+0.088) 55.6 · 66.7 w 0.21 | 0.2170 (+0.090) 50.0 · 77.8 w 0.28 |
| repeats: size 6+ | 7 | 0.3625 (+0.276) 14.3 · 28.6 w 0.16 | 0.3810 (+0.292) 14.3 · 28.6 w 0.16 | 0.4003 (+0.492) 28.6 · 28.6 w 0.17 | 0.3761 (+0.428) 28.6 · 28.6 w 0.21 |
| repeats: experience 0 | 267 | 0.1728 (+0.030) 50.6 · 77.1 w 0.28 | 0.1630 (+0.031) 50.9 · 78.6 w 0.28 | 0.1589 (+0.043) 48.3 · 81.3 w 0.27 | 0.1654 (+0.037) 49.1 · 78.6 w 0.28 |
| repeats: experience 1-2 | 269 | 0.1186 (+0.040) 51.7 · 80.3 w 0.20 | 0.1212 (+0.047) 51.7 · 79.9 w 0.20 | 0.1210 (+0.042) 46.1 · 75.5 w 0.18 | 0.1218 (+0.048) 49.4 · 79.5 w 0.20 |
| repeats: experience 10+ | 1112 | 0.0947 (+0.015) 49.0 · 80.1 w 0.15 | 0.0941 (+0.015) 48.5 · 80.0 w 0.15 | 0.0946 (+0.010) 50.3 · 78.1 w 0.15 | 0.0937 (+0.015) 48.6 · 80.6 w 0.15 |
| repeats: experience 3-9 | 378 | 0.1145 (+0.011) 51.8 · 77.2 w 0.19 | 0.1117 (+0.013) 50.8 · 76.2 w 0.19 | 0.1108 (+0.021) 51.6 · 76.7 w 0.17 | 0.1128 (+0.013) 52.1 · 77.5 w 0.19 |
| repeats: unknown members 0 | 1057 | 0.0950 (+0.018) 50.9 · 79.8 w 0.15 | 0.0950 (+0.019) 50.0 · 79.7 w 0.15 | 0.0934 (+0.016) 51.1 · 79.3 w 0.15 | 0.0948 (+0.019) 50.3 · 80.9 w 0.15 |
| repeats: unknown members 1 | 826 | 0.1249 (+0.020) 48.7 · 78.3 w 0.19 | 0.1206 (+0.021) 48.5 · 77.8 w 0.19 | 0.1211 (+0.023) 48.3 · 75.8 w 0.18 | 0.1212 (+0.021) 47.9 · 77.8 w 0.19 |
| repeats: unknown members 2+ | 143 | 0.1618 (+0.016) 52.4 · 79.7 w 0.29 | 0.1606 (+0.013) 53.1 · 81.8 w 0.29 | 0.1625 (+0.022) 47.5 · 79.7 w 0.26 | 0.1642 (+0.014) 51.0 · 80.4 w 0.29 |
| repeats: knowers all | 599 | 0.0893 (-0.012) 50.2 · 78.6 w 0.15 | 0.0892 (-0.013) 49.8 · 78.8 w 0.15 | 0.0911 (+0.018) 51.4 · 79.8 w 0.15 | 0.0894 (-0.013) 48.8 · 79.3 w 0.15 |
| repeats: knowers none | 353 | 0.1539 (+0.043) 49.3 · 72.8 w 0.20 | 0.1473 (+0.046) 49.0 · 72.2 w 0.19 | 0.1456 (+0.004) 45.9 · 70.2 w 0.18 | 0.1476 (+0.048) 49.9 · 72.2 w 0.19 |
| repeats: knowers some | 1074 | 0.1107 (+0.028) 50.3 · 81.7 w 0.18 | 0.1095 (+0.029) 49.8 · 81.5 w 0.18 | 0.1081 (+0.022) 50.0 · 79.3 w 0.17 | 0.1100 (+0.030) 49.6 · 82.2 w 0.17 |
| repeats: difficulty image | 36 | 0.1556 (+0.032) 44.4 · 75.0 w 0.26 | 0.1648 (+0.030) 47.2 · 66.7 w 0.25 | 0.1608 (+0.007) 41.7 · 69.4 w 0.26 | 0.1710 (+0.031) 44.4 · 63.9 w 0.25 |
| repeats: difficulty none | 37 | 0.2739 (+0.110) 35.1 · 62.2 w 0.31 | 0.2823 (+0.158) 29.7 · 64.9 w 0.29 | 0.2679 (+0.143) 27.0 · 59.5 w 0.26 | 0.2756 (+0.159) 32.4 · 62.2 w 0.30 |
| repeats: difficulty shrunk | 147 | 0.1371 (+0.030) 56.5 · 78.2 w 0.23 | 0.1389 (+0.045) 54.4 · 77.5 w 0.23 | 0.1383 (+0.040) 50.3 · 76.9 w 0.20 | 0.1407 (+0.044) 55.1 · 77.5 w 0.23 |
| repeats: difficulty solves | 1806 | 0.1056 (+0.017) 50.0 · 79.7 w 0.16 | 0.1031 (+0.017) 49.7 · 79.7 w 0.16 | 0.1030 (+0.017) 50.3 · 78.5 w 0.16 | 0.1034 (+0.017) 49.4 · 80.5 w 0.17 |
| repeats: event no | 1906 | 0.1104 (+0.019) 50.4 · 79.4 w 0.17 | 0.1082 (+0.019) 49.9 · 79.3 w 0.17 | 0.1075 (+0.017) 49.9 · 78.3 w 0.16 | 0.1086 (+0.019) 49.6 · 79.8 w 0.17 |
| repeats: event yes | 120 | 0.1356 (+0.011) 45.0 · 76.7 w 0.17 | 0.1399 (+0.027) 45.8 · 75.0 w 0.17 | 0.1426 (+0.029) 46.7 · 70.8 w 0.17 | 0.1403 (+0.026) 45.8 · 75.8 w 0.17 |
| repeats: own earlier time no | 1662 | 0.1155 (+0.020) 51.3 · 80.3 w 0.18 | 0.1132 (+0.021) 50.8 · 80.3 w 0.18 | 0.1126 (+0.020) 49.9 · 78.3 w 0.17 | 0.1137 (+0.021) 50.4 · 80.6 w 0.17 |
| repeats: own earlier time yes | 364 | 0.0953 (+0.014) 44.5 · 74.2 w 0.14 | 0.0956 (+0.014) 44.5 · 73.4 w 0.14 | 0.0956 (+0.014) 48.9 · 75.8 w 0.15 | 0.0956 (+0.014) 44.8 · 75.3 w 0.14 |

## H4 - killed on cost

The base would be R = Σ 1/T̂ᵢ with T̂ᵢ the member's **shown** solo prediction (production `PREDICTION_SHOWN_MODEL` =
v7, the candidate model) as of the group solve. v7's as-of state exists only inside `CandidateModelFitter` while it
fits (`unboxedInputs()`, `withPaceInputs()`, the adjusted pace and taste replays) as a batch. The one call that gives "player
P's prediction for puzzle X at moment t" is `PredictionReconstructor::reconstructUnsaved()` (the back-dated add's path:
P's stored solves with one unsaved solve put in their place; `withCandidate` = the candidate, v7 on production). It
reads P's history and the puzzle's first attempts each time. Measured on the copy with a throw-away probe (300 random
registered member × pair/team result pairs, prod settings): **300 ms per call**, every call with a candidate
prediction, 188 MB peak. With 156,157 such pairs (317 new a day over the last 30 days) that is ~13 h for a fill and
~95 s a day for the new results alone, if each were stored once - against the limit of 2 × v1 ≈ 18 s. And the fit it
uses is today's (it has seen the results after any cut), so an honest time split would also need the candidate model
refitted before each cut. Faking it with today's predictions was ruled out. So: **killed on cost**, accuracy not
measured.

Cost, measured on the same copy (`APP_DEBUG=0`, `memory_limit=1G`, `SENTRY_DSN=`, after `ANALYZE`):

| job | wall (inside the command) | resident peak |
|---|---|---|
| v1 daily `fit-group-prediction-model --rows` (main's code, nothing to write) | 8.5-8.9 s | 364-514 MB |
| `fit-candidate-prediction-model` (v7's daily fit) | 70.2 s | 374 MB |
| `refresh-candidate-prediction-evidence` (v7's replay of every solve) | 5.7 s | 335 MB |

The kill limit is 2 × v1 ≈ 17-18 s and 1 GB. The candidate fit already runs daily for the solo predictions (lily
cron `44 4 * * *`), so a batch path could share its replay: at least ≈ 5.7 s (the evidence replay) on top of v1's
8.7 s plus the predictions themselves - possibly under the limit, but it does not exist. "Alone" stays consistent by
computing it from the same members' paces the group base uses (the decision recorded in the README). A retry = a step
of its own: an as-of batch query in `CandidateModelFitter` ("prediction of P for X at t", sharing its replay), a
candidate refit per cut for the evaluation, then H4 measured.

## Method

- **Data**: a copy of the dev database (`sp_ptpv2_eval`, 626,841 times, 84,083 pair/team results of which 68,090
  predictable) without the rows of `puzzle_image_analysis`, `player_rating_snapshot`, `xp_entry`,
  `finished_photo_analysis`, `email_audit_log`, `auth_audit_log` (none is read by the group model; the picture
  estimates it reads are `puzzle_difficulty_estimate`, copied). `ANALYZE` after the restore. Dropped afterwards.
- **Command**: `evaluate-group-predictions --fit-before=2026-04-01,2026-06-01,2026-10-27 --ablation --live --json`
  (one load, every split × variant) and `--variant=v1 --variant=shipped --variant=shipped-sizes
  --variant=shipped-window_levels --variant=v2-knowers-calibration --live --json`. Fit on everything before the cut,
  score everything after it, one frozen fit per split.
- **v1** in the new code reproduces main's v1 bit for bit (every parameter, first-try and repeat metrics on all three
  splits): v2 with every part off is v1.
- **Slices** are made from the result only (size, the line-up's experience, unknown members, who knew the puzzle,
  difficulty source, at an event, own earlier time, rough), so every variant is scored on the same rows. "rough" is
  the variant's own flag - its n differs between variants and it is left out of the window-bar counts.
- **The bar, as read here**: "first-try error improves on all three splits" = the first-try error of the joint test;
  "no slice gets worse by more than 1.5 %" = the first-try slices by size, experience, unknown members, kind (who knew
  the puzzle) and difficulty source, with no n floor (how the solo review used it - its bar was on first tries). With
  repeat slices included H1 would fail too ("repeats: size 5", n 18-47, +5.7 % / +12.5 %; "repeats: unknown members
  2+" at 10-27, n 153, +2.1 %); listed so the reading is visible. Window-only parts (window levels, calibration) cannot
  change the error: judged by the number of slices outside the window bar and the mean miss, on every split.
- **Changed after seeing results** (the same three splits - read the kept parts' margins with that in mind):
  - H2: the pre-registered form (H2a - none / some / all replacing the first-try flag) was neutral on first tries;
    the redesign (H2b - first tries split by "nobody / somebody knew it", repeats by none / some / all, after the
    README's "first try with 1 knower −0.043") was too. Both killed.
  - H3: the κ grid for the puzzle offset went down from 2 to 0.25 (it chose 2.0, the edge); it then chose 1.0 / 2.0 /
    1.0.
  - H5 window levels, three designs: (1) a level of its own for "no difficulty" → those first tries got narrower
    windows, 31-37 % (rejected); (2) size 6+ as its own level → 37 % / 63 % for 6+ while it had too few results before
    2026-10 (rejected, 5+ together); (3) the tails (quantiles) per tercile of the window scale (kept). The rejected
    build (1)+(2) with (3): outside the bar 7 / 8 / 11, mean miss 4.45 / 4.55 / 4.90; the kept one 5 / 6 / 8, 3.40 /
    3.30 / 4.27.
  - H5 calibration had a defect, found on synthetic data before the verdict: the earlier fit (91 days before the cut)
    lacked levels the later fit has (experience grows: "10+" had too few results then), its windows for those were at
    the overall scale, and the calibration learned to shrink them - 38 % hits where the uncalibrated windows held
    49 %. Fixed (only results the earlier fit scaled with the same levels are used); the verdict above is after the fix.
- **The split at 2026-10-27 is under-covered for every model**, v1's daily live rows included (46.7 % / 75.8 % first
  tries): the period itself is harder (more events, new puzzles without a difficulty), not the frozen fit.

## Cost of v2

| | wall (inside) | resident peak |
|---|---|---|
| evaluation, 3 splits × 7 variants, one load | load 10.1 s + 118.3 s | 523 MB |
| daily job, v1 only (main) | 8.5-8.9 s | 364-514 MB |
| daily job, v1 + v2, first run (writes 84,083 v2 rows, reconstructed), warm cache | 28.1-46.3 s | 397 MB |
| daily job, v1 + v2, next days (nothing changed) | 18.9-19.0 s | 394 MB |

Resident peaks are with a warm Symfony cache (production's image ships it warm); a run that compiles the cache first
peaks ~150 MB higher (514 MB for v1 alone, 567 MB for the v2 first fill). The cron runs in `messenger-consumer`
(`mem_limit: 512m` on lily): v2 leaves ~115 MB of it (v1 alone ~150 MB).

The load got 5 s slower (6 → 11 s): it reads every member's earliest solve of each puzzle (H2's knowers) although the
daily fit no longer uses them - a follow-up can skip it while `knowers` is killed. The second and third run wrote
nothing; v1's stored rows (6,263 live, 77,820 reconstructed) were byte-identical before and after, and a second
first fill (v2's rows and fit deleted) wrote byte-identical v2 rows.

## Raw tables

Every slice, every variant. Variants: `v1`; `v2` = all five parts; `v2 − X` = all but X (the joint test); `shipped`
= v2 without the killed parts (sizes + window levels); `shipped − X`; `shipped + puzzle` = shipped with H3 ("v2 − knowers −
calibration").

### Fit before 2026-04-01 - error (bias)

Mean absolute log error of each slice and its median residual (actual − predicted, log; + = slower than predicted).

| slice | n | v1 | v2 | v2 − sizes | v2 − knowers | v2 − puzzle | v2 − window_levels | v2 − calibration | shipped | shipped − sizes | shipped − window_levels | shipped + puzzle |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| all | 26396 | 0.1190 (+0.007) | 0.1144 (+0.003) | 0.1151 (+0.004) | 0.1147 (+0.007) | 0.1171 (+0.004) | 0.1144 (+0.003) | 0.1144 (+0.003) | 0.1181 (+0.006) | 0.1190 (+0.007) | 0.1181 (+0.006) | 0.1147 (+0.007) |
| first tries | 14693 | 0.1295 (-0.003) | 0.1234 (-0.004) | 0.1246 (-0.004) | 0.1231 (-0.005) | 0.1281 (-0.004) | 0.1234 (-0.004) | 0.1234 (-0.004) | 0.1280 (-0.003) | 0.1295 (-0.003) | 0.1280 (-0.003) | 0.1231 (-0.005) |
| first: size 2 | 10575 | 0.1157 (-0.005) | 0.1124 (-0.009) | 0.1125 (-0.009) | 0.1120 (-0.009) | 0.1156 (-0.007) | 0.1124 (-0.009) | 0.1124 (-0.009) | 0.1156 (-0.005) | 0.1157 (-0.005) | 0.1156 (-0.005) | 0.1120 (-0.009) |
| first: size 3 | 558 | 0.1808 (-0.010) | 0.1788 (-0.002) | 0.1786 (-0.004) | 0.1765 (-0.006) | 0.1819 (-0.009) | 0.1788 (-0.002) | 0.1788 (-0.002) | 0.1811 (-0.010) | 0.1808 (-0.010) | 0.1811 (-0.010) | 0.1765 (-0.006) |
| first: size 4 | 3094 | 0.1462 (-0.011) | 0.1358 (+0.003) | 0.1353 (-0.000) | 0.1362 (-0.000) | 0.1460 (-0.007) | 0.1358 (+0.003) | 0.1358 (+0.003) | 0.1459 (-0.008) | 0.1462 (-0.011) | 0.1459 (-0.008) | 0.1362 (-0.000) |
| first: size 5 | 179 | 0.2349 (+0.143) | 0.2135 (+0.116) | 0.2349 (+0.163) | 0.2128 (+0.115) | 0.2141 (+0.111) | 0.2135 (+0.116) | 0.2135 (+0.116) | 0.2130 (+0.110) | 0.2349 (+0.143) | 0.2130 (+0.110) | 0.2128 (+0.115) |
| first: size 6+ | 287 | 0.2936 (+0.209) | 0.2306 (+0.129) | 0.2838 (+0.210) | 0.2300 (+0.135) | 0.2339 (+0.125) | 0.2306 (+0.129) | 0.2306 (+0.129) | 0.2340 (+0.130) | 0.2936 (+0.209) | 0.2340 (+0.130) | 0.2300 (+0.135) |
| first: experience 0 | 2607 | 0.1903 (+0.005) | 0.1802 (+0.006) | 0.1847 (+0.008) | 0.1803 (+0.007) | 0.1856 (+0.007) | 0.1802 (+0.006) | 0.1802 (+0.006) | 0.1858 (+0.005) | 0.1903 (+0.005) | 0.1858 (+0.005) | 0.1803 (+0.007) |
| first: experience 1-2 | 2168 | 0.1405 (-0.002) | 0.1333 (+0.004) | 0.1355 (+0.006) | 0.1329 (-0.002) | 0.1378 (-0.002) | 0.1333 (+0.004) | 0.1333 (+0.004) | 0.1375 (-0.004) | 0.1405 (-0.002) | 0.1375 (-0.004) | 0.1329 (-0.002) |
| first: experience 10+ | 6895 | 0.1043 (-0.006) | 0.1004 (-0.012) | 0.1005 (-0.013) | 0.1000 (-0.009) | 0.1043 (-0.011) | 0.1004 (-0.012) | 0.1004 (-0.012) | 0.1042 (-0.006) | 0.1043 (-0.006) | 0.1042 (-0.006) | 0.1000 (-0.009) |
| first: experience 3-9 | 3023 | 0.1268 (+0.001) | 0.1198 (+0.004) | 0.1200 (+0.003) | 0.1194 (-0.001) | 0.1255 (+0.002) | 0.1198 (+0.004) | 0.1198 (+0.004) | 0.1256 (+0.000) | 0.1268 (+0.001) | 0.1256 (+0.000) | 0.1194 (-0.001) |
| first: unknown members 0 | 7062 | 0.1089 (-0.002) | 0.1032 (-0.005) | 0.1037 (-0.005) | 0.1030 (-0.005) | 0.1077 (-0.003) | 0.1032 (-0.005) | 0.1032 (-0.005) | 0.1078 (-0.002) | 0.1089 (-0.002) | 0.1078 (-0.002) | 0.1030 (-0.005) |
| first: unknown members 1 | 5667 | 0.1338 (-0.005) | 0.1297 (-0.006) | 0.1298 (-0.007) | 0.1292 (-0.005) | 0.1339 (-0.006) | 0.1297 (-0.006) | 0.1297 (-0.006) | 0.1338 (-0.005) | 0.1338 (-0.005) | 0.1338 (-0.005) | 0.1292 (-0.005) |
| first: unknown members 2+ | 1964 | 0.1914 (+0.001) | 0.1779 (+0.002) | 0.1849 (+0.007) | 0.1775 (-0.001) | 0.1843 (-0.006) | 0.1779 (+0.002) | 0.1779 (+0.002) | 0.1842 (-0.005) | 0.1914 (+0.001) | 0.1842 (-0.005) | 0.1775 (-0.001) |
| first: knowers all | 7 | 0.1294 (-0.055) | 0.1469 (-0.013) | 0.1486 (-0.013) | 0.1423 (-0.065) | 0.1272 (+0.003) | 0.1469 (-0.013) | 0.1469 (-0.013) | 0.1292 (-0.055) | 0.1294 (-0.055) | 0.1292 (-0.055) | 0.1423 (-0.065) |
| first: knowers none | 14513 | 0.1298 (-0.003) | 0.1237 (-0.005) | 0.1249 (-0.005) | 0.1233 (-0.004) | 0.1283 (-0.005) | 0.1237 (-0.005) | 0.1237 (-0.005) | 0.1283 (-0.003) | 0.1298 (-0.003) | 0.1283 (-0.003) | 0.1233 (-0.004) |
| first: knowers some | 173 | 0.1048 (-0.025) | 0.1015 (+0.018) | 0.1009 (+0.019) | 0.1020 (-0.026) | 0.1052 (+0.026) | 0.1015 (+0.018) | 0.1015 (+0.018) | 0.1054 (-0.025) | 0.1048 (-0.025) | 0.1054 (-0.025) | 0.1020 (-0.026) |
| first: difficulty image | 2281 | 0.1738 (+0.003) | 0.1590 (+0.008) | 0.1609 (+0.008) | 0.1608 (+0.006) | 0.1712 (+0.002) | 0.1590 (+0.008) | 0.1590 (+0.008) | 0.1715 (+0.002) | 0.1738 (+0.003) | 0.1715 (+0.002) | 0.1608 (+0.006) |
| first: difficulty none | 517 | 0.2512 (+0.069) | 0.2321 (+0.065) | 0.2400 (+0.070) | 0.2336 (+0.063) | 0.2408 (+0.057) | 0.2321 (+0.065) | 0.2321 (+0.065) | 0.2410 (+0.056) | 0.2512 (+0.069) | 0.2410 (+0.056) | 0.2336 (+0.063) |
| first: difficulty shrunk | 2834 | 0.1447 (-0.010) | 0.1326 (-0.001) | 0.1347 (+0.001) | 0.1323 (-0.004) | 0.1424 (-0.011) | 0.1326 (-0.001) | 0.1326 (-0.001) | 0.1423 (-0.011) | 0.1447 (-0.010) | 0.1423 (-0.011) | 0.1323 (-0.004) |
| first: difficulty solves | 9061 | 0.1067 (-0.004) | 0.1054 (-0.010) | 0.1058 (-0.010) | 0.1044 (-0.008) | 0.1063 (-0.005) | 0.1054 (-0.010) | 0.1054 (-0.010) | 0.1061 (-0.004) | 0.1067 (-0.004) | 0.1061 (-0.004) | 0.1044 (-0.008) |
| first: event no | 11276 | 0.1241 (-0.000) | 0.1214 (-0.005) | 0.1219 (-0.005) | 0.1207 (-0.004) | 0.1236 (-0.002) | 0.1214 (-0.005) | 0.1214 (-0.005) | 0.1235 (-0.000) | 0.1241 (-0.000) | 0.1235 (-0.000) | 0.1207 (-0.004) |
| first: event yes | 3417 | 0.1474 (-0.014) | 0.1299 (-0.001) | 0.1338 (+0.001) | 0.1311 (-0.006) | 0.1427 (-0.016) | 0.1299 (-0.001) | 0.1299 (-0.001) | 0.1428 (-0.016) | 0.1474 (-0.014) | 0.1428 (-0.016) | 0.1311 (-0.006) |
| repeats | 11703 | 0.1057 (+0.017) | 0.1031 (+0.012) | 0.1031 (+0.012) | 0.1042 (+0.018) | 0.1034 (+0.013) | 0.1031 (+0.012) | 0.1031 (+0.012) | 0.1056 (+0.017) | 0.1057 (+0.017) | 0.1056 (+0.017) | 0.1042 (+0.018) |
| repeats: size 2 | 10118 | 0.1010 (+0.018) | 0.0987 (+0.011) | 0.0986 (+0.011) | 0.1002 (+0.019) | 0.0986 (+0.013) | 0.0987 (+0.011) | 0.0987 (+0.011) | 0.1011 (+0.019) | 0.1010 (+0.018) | 0.1011 (+0.019) | 0.1002 (+0.019) |
| repeats: size 3 | 455 | 0.1544 (+0.021) | 0.1537 (+0.033) | 0.1540 (+0.033) | 0.1511 (+0.014) | 0.1546 (+0.029) | 0.1537 (+0.033) | 0.1537 (+0.033) | 0.1545 (+0.022) | 0.1544 (+0.021) | 0.1545 (+0.022) | 0.1511 (+0.014) |
| repeats: size 4 | 1061 | 0.1201 (+0.001) | 0.1152 (+0.015) | 0.1145 (+0.014) | 0.1148 (+0.012) | 0.1197 (+0.000) | 0.1152 (+0.015) | 0.1152 (+0.015) | 0.1200 (+0.003) | 0.1201 (+0.001) | 0.1200 (+0.003) | 0.1148 (+0.012) |
| repeats: size 5 | 51 | 0.2204 (+0.078) | 0.2022 (+0.076) | 0.2132 (+0.081) | 0.2073 (-0.035) | 0.2031 (+0.055) | 0.2022 (+0.076) | 0.2022 (+0.076) | 0.2130 (-0.020) | 0.2204 (+0.078) | 0.2130 (-0.020) | 0.2073 (-0.035) |
| repeats: size 6+ | 18 | 0.3511 (+0.303) | 0.2767 (+0.247) | 0.3367 (+0.284) | 0.2859 (+0.241) | 0.2747 (+0.233) | 0.2767 (+0.247) | 0.2767 (+0.247) | 0.2852 (+0.218) | 0.3511 (+0.303) | 0.2852 (+0.218) | 0.2859 (+0.241) |
| repeats: experience 0 | 1408 | 0.1591 (+0.036) | 0.1562 (+0.039) | 0.1570 (+0.039) | 0.1569 (+0.047) | 0.1575 (+0.031) | 0.1562 (+0.039) | 0.1562 (+0.039) | 0.1587 (+0.035) | 0.1591 (+0.036) | 0.1587 (+0.035) | 0.1569 (+0.047) |
| repeats: experience 1-2 | 1442 | 0.1163 (+0.024) | 0.1111 (+0.019) | 0.1111 (+0.019) | 0.1120 (+0.022) | 0.1140 (+0.018) | 0.1111 (+0.019) | 0.1111 (+0.019) | 0.1162 (+0.022) | 0.1163 (+0.024) | 0.1162 (+0.022) | 0.1120 (+0.022) |
| repeats: experience 10+ | 6727 | 0.0922 (+0.015) | 0.0910 (+0.008) | 0.0909 (+0.008) | 0.0919 (+0.014) | 0.0901 (+0.011) | 0.0910 (+0.008) | 0.0910 (+0.008) | 0.0922 (+0.015) | 0.0922 (+0.015) | 0.0922 (+0.015) | 0.0919 (+0.014) |
| repeats: experience 3-9 | 2126 | 0.1060 (+0.016) | 0.1007 (+0.011) | 0.1003 (+0.010) | 0.1031 (+0.020) | 0.1026 (+0.010) | 0.1007 (+0.011) | 0.1007 (+0.011) | 0.1058 (+0.016) | 0.1060 (+0.016) | 0.1058 (+0.016) | 0.1031 (+0.020) |
| repeats: unknown members 0 | 6536 | 0.0929 (+0.015) | 0.0892 (+0.007) | 0.0892 (+0.008) | 0.0907 (+0.015) | 0.0898 (+0.009) | 0.0892 (+0.007) | 0.0892 (+0.007) | 0.0927 (+0.015) | 0.0929 (+0.015) | 0.0927 (+0.015) | 0.0907 (+0.015) |
| repeats: unknown members 1 | 4509 | 0.1152 (+0.022) | 0.1144 (+0.018) | 0.1144 (+0.018) | 0.1153 (+0.024) | 0.1138 (+0.018) | 0.1144 (+0.018) | 0.1144 (+0.018) | 0.1153 (+0.022) | 0.1152 (+0.022) | 0.1153 (+0.022) | 0.1153 (+0.024) |
| repeats: unknown members 2+ | 658 | 0.1683 (+0.017) | 0.1625 (+0.032) | 0.1634 (+0.030) | 0.1629 (+0.016) | 0.1678 (+0.026) | 0.1625 (+0.032) | 0.1625 (+0.032) | 0.1683 (+0.014) | 0.1683 (+0.017) | 0.1683 (+0.014) | 0.1629 (+0.016) |
| repeats: knowers all | 3680 | 0.0899 (-0.011) | 0.0902 (+0.017) | 0.0900 (+0.017) | 0.0880 (-0.009) | 0.0909 (+0.017) | 0.0902 (+0.017) | 0.0902 (+0.017) | 0.0899 (-0.011) | 0.0899 (-0.011) | 0.0899 (-0.011) | 0.0880 (-0.009) |
| repeats: knowers none | 1923 | 0.1349 (+0.049) | 0.1255 (+0.003) | 0.1259 (+0.002) | 0.1300 (+0.044) | 0.1273 (+0.006) | 0.1255 (+0.003) | 0.1255 (+0.003) | 0.1343 (+0.048) | 0.1349 (+0.049) | 0.1343 (+0.048) | 0.1300 (+0.044) |
| repeats: knowers some | 6100 | 0.1061 (+0.027) | 0.1037 (+0.011) | 0.1038 (+0.011) | 0.1059 (+0.029) | 0.1034 (+0.012) | 0.1037 (+0.011) | 0.1037 (+0.011) | 0.1061 (+0.027) | 0.1061 (+0.027) | 0.1061 (+0.027) | 0.1059 (+0.029) |
| repeats: difficulty image | 218 | 0.1738 (+0.039) | 0.1599 (+0.025) | 0.1614 (+0.025) | 0.1662 (+0.037) | 0.1687 (+0.029) | 0.1599 (+0.025) | 0.1599 (+0.025) | 0.1737 (+0.040) | 0.1738 (+0.039) | 0.1737 (+0.040) | 0.1662 (+0.037) |
| repeats: difficulty none | 47 | 0.2599 (+0.140) | 0.2449 (+0.117) | 0.2489 (+0.122) | 0.2445 (+0.077) | 0.2507 (+0.117) | 0.2449 (+0.117) | 0.2449 (+0.117) | 0.2492 (+0.077) | 0.2599 (+0.140) | 0.2492 (+0.077) | 0.2445 (+0.077) |
| repeats: difficulty shrunk | 778 | 0.1368 (+0.022) | 0.1343 (+0.013) | 0.1348 (+0.013) | 0.1344 (+0.018) | 0.1335 (+0.009) | 0.1343 (+0.013) | 0.1343 (+0.013) | 0.1359 (+0.020) | 0.1368 (+0.022) | 0.1359 (+0.020) | 0.1344 (+0.018) |
| repeats: difficulty solves | 10660 | 0.1014 (+0.017) | 0.0990 (+0.012) | 0.0989 (+0.012) | 0.1001 (+0.018) | 0.0992 (+0.013) | 0.0990 (+0.012) | 0.0990 (+0.012) | 0.1014 (+0.017) | 0.1014 (+0.017) | 0.1014 (+0.017) | 0.1001 (+0.018) |
| repeats: event no | 11146 | 0.1057 (+0.018) | 0.1032 (+0.013) | 0.1031 (+0.013) | 0.1044 (+0.019) | 0.1034 (+0.014) | 0.1032 (+0.013) | 0.1032 (+0.013) | 0.1057 (+0.018) | 0.1057 (+0.018) | 0.1057 (+0.018) | 0.1044 (+0.019) |
| repeats: event yes | 557 | 0.1066 (-0.001) | 0.1003 (-0.010) | 0.1017 (-0.010) | 0.1002 (+0.000) | 0.1034 (-0.011) | 0.1003 (-0.010) | 0.1003 (-0.010) | 0.1045 (-0.002) | 0.1066 (-0.001) | 0.1045 (-0.002) | 0.1002 (+0.000) |
| repeats: own earlier time no | 9688 | 0.1091 (+0.021) | 0.1058 (+0.015) | 0.1058 (+0.014) | 0.1072 (+0.022) | 0.1063 (+0.015) | 0.1058 (+0.015) | 0.1058 (+0.015) | 0.1089 (+0.021) | 0.1091 (+0.021) | 0.1089 (+0.021) | 0.1072 (+0.022) |
| repeats: own earlier time yes | 2015 | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) | 0.0897 (+0.003) |

### Fit before 2026-04-01 - windows

Share inside the 50 % · 80 % window (%), and the windows' mean widths (log, 50 % / 80 %). **Bold** = n ≥ 200 outside 47-53 % / 77-83 %.

| slice | n | v1 | v2 | v2 − window_levels | v2 − calibration | shipped | shipped − window_levels | shipped + puzzle |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| all | 26396 | 50.0 · 79.9 (0.19 / 0.40) | 49.4 · 78.8 (0.17 / 0.37) | 49.3 · 78.8 (0.18 / 0.37) | 50.3 · 80.1 (0.18 / 0.38) | 50.5 · 80.2 (0.19 / 0.41) | 50.2 · 79.9 (0.19 / 0.40) | 50.3 · 80.3 (0.18 / 0.40) |
| first tries | 14693 | 49.3 · 79.6 (0.20 / 0.44) | 49.3 · 79.4 (0.19 / 0.40) | 49.3 · 79.2 (0.19 / 0.40) | 50.1 · 80.2 (0.19 / 0.41) | 50.3 · 80.2 (0.20 / 0.44) | 49.8 · 79.7 (0.20 / 0.44) | 50.3 · 80.1 (0.19 / 0.42) |
| first: size 2 | 10575 | 50.6 · 80.7 (0.19 / 0.40) | 49.7 · 79.8 (0.18 / 0.38) | 50.3 · 80.1 (0.18 / 0.38) | 50.7 · 80.7 (0.19 / 0.40) | 51.0 · 80.7 (0.19 / 0.41) | 50.7 · 80.6 (0.19 / 0.40) | 51.0 · 80.8 (0.18 / 0.40) |
| first: size 3 | 558 | 48.6 · 78.0 (0.29 / 0.65) | **42.8 · 73.1 (0.23 / 0.54)** | **42.8 · 74.0 (0.24 / 0.54)** | **44.1 · 74.6 (0.24 / 0.56)** | 47.9 · 77.1 (0.28 / 0.64) | 48.6 · 77.1 (0.29 / 0.65) | **45.7 · 75.6 (0.25 / 0.57)** |
| first: size 4 | 3094 | 48.4 · 79.6 (0.25 / 0.56) | 48.9 · 79.4 (0.21 / 0.49) | 49.5 · 80.2 (0.22 / 0.50) | 49.1 · 79.6 (0.21 / 0.49) | 48.3 · 78.7 (0.24 / 0.54) | 49.2 · 79.4 (0.25 / 0.56) | 48.7 · 79.0 (0.21 / 0.47) |
| first: size 5 | 179 | 31.3 · 64.2 (0.28 / 0.62) | 52.0 · 83.2 (0.44 / 1.10) | 33.5 · 63.7 (0.24 / 0.56) | 50.8 · 84.9 (0.44 / 1.12) | 53.1 · 84.4 (0.47 / 1.16) | 36.3 · 68.2 (0.28 / 0.62) | 49.7 · 83.8 (0.44 / 1.11) |
| first: size 6+ | 287 | **25.4 · 50.9 (0.28 / 0.62)** | **48.4 · 76.7 (0.44 / 1.06)** | **33.1 · 57.5 (0.24 / 0.55)** | 49.1 · 77.3 (0.44 / 1.12) | 50.9 · 78.8 (0.47 / 1.16) | **36.2 · 61.0 (0.28 / 0.62)** | **49.1 · 76.0 (0.44 / 1.11)** |
| first: experience 0 | 2607 | 48.9 · 79.1 (0.31 / 0.72) | 50.0 · 78.2 (0.28 / 0.65) | 49.9 · 78.1 (0.29 / 0.65) | 49.7 · 79.7 (0.29 / 0.69) | 50.1 · 79.8 (0.30 / 0.70) | 50.1 · 79.9 (0.32 / 0.73) | 49.9 · 79.8 (0.29 / 0.67) |
| first: experience 1-2 | 2168 | 47.8 · 80.0 (0.22 / 0.47) | **46.9 · 78.9 (0.20 / 0.44)** | **46.3 · 78.8 (0.20 / 0.45)** | 47.6 · 79.1 (0.21 / 0.45) | 48.9 · 81.1 (0.22 / 0.48) | 48.7 · 80.3 (0.22 / 0.47) | 47.3 · 78.9 (0.20 / 0.45) |
| first: experience 10+ | 6895 | 51.4 · 80.8 (0.19 / 0.40) | 50.4 · 80.1 (0.17 / 0.37) | 51.1 · 80.3 (0.17 / 0.37) | 51.7 · 81.0 (0.18 / 0.40) | 52.0 · 80.8 (0.19 / 0.41) | 51.5 · 80.7 (0.19 / 0.40) | 52.1 · 81.1 (0.18 / 0.40) |
| first: experience 3-9 | 3023 | **46.1 · 77.1 (0.19 / 0.41)** | 47.7 · 79.4 (0.19 / 0.40) | **46.9 · 78.0 (0.19 / 0.40)** | 48.5 · 79.8 (0.19 / 0.41) | 47.7 · 78.4 (0.19 / 0.42) | **46.5 · 76.8 (0.19 / 0.41)** | 48.6 · 79.1 (0.19 / 0.42) |
| first: unknown members 0 | 7062 | 50.4 · 79.5 (0.16 / 0.34) | 49.7 · 80.4 (0.16 / 0.35) | 49.8 · 79.8 (0.16 / 0.34) | 50.3 · 80.2 (0.16 / 0.34) | 51.3 · 80.1 (0.17 / 0.35) | 50.7 · 79.5 (0.16 / 0.34) | 50.8 · 80.2 (0.16 / 0.34) |
| first: unknown members 1 | 5667 | 48.8 · 80.2 (0.22 / 0.47) | 48.4 · 78.7 (0.20 / 0.44) | 49.2 · 79.0 (0.20 / 0.45) | 50.0 · 80.7 (0.21 / 0.45) | 49.0 · 80.2 (0.21 / 0.47) | 48.9 · 80.1 (0.22 / 0.47) | 49.7 · 80.4 (0.20 / 0.45) |
| first: unknown members 2+ | 1964 | 47.0 · 78.0 (0.31 / 0.72) | 50.1 · 78.4 (0.30 / 0.65) | 48.1 · 77.6 (0.27 / 0.67) | 49.3 · 79.1 (0.29 / 0.69) | 50.5 · 80.4 (0.30 / 0.70) | 49.0 · 79.2 (0.31 / 0.72) | 50.0 · 79.1 (0.29 / 0.67) |
| first: knowers all | 7 | 42.9 · 42.9 (0.16 / 0.34) | 42.9 · 71.4 (0.19 / 0.43) | 14.3 · 57.1 (0.16 / 0.34) | 28.6 · 57.1 (0.19 / 0.43) | 42.9 · 42.9 (0.16 / 0.34) | 42.9 · 42.9 (0.16 / 0.34) | 42.9 · 57.1 (0.16 / 0.33) |
| first: knowers none | 14513 | 49.3 · 79.6 (0.20 / 0.44) | 49.2 · 79.4 (0.19 / 0.40) | 49.3 · 79.2 (0.19 / 0.40) | 50.1 · 80.2 (0.19 / 0.41) | 50.3 · 80.2 (0.20 / 0.44) | 49.8 · 79.7 (0.20 / 0.44) | 50.3 · 80.1 (0.19 / 0.42) |
| first: knowers some | 173 | 53.8 · 82.7 (0.19 / 0.40) | 53.2 · 81.5 (0.19 / 0.43) | 52.6 · 83.8 (0.17 / 0.38) | 53.2 · 82.1 (0.19 / 0.43) | 55.5 · 82.1 (0.19 / 0.41) | 54.3 · 82.7 (0.19 / 0.40) | 53.2 · 83.2 (0.18 / 0.39) |
| first: difficulty image | 2281 | **44.7 · 75.8 (0.25 / 0.56)** | 49.1 · 80.5 (0.24 / 0.57) | 48.2 · 79.8 (0.24 / 0.57) | **47.0 · 76.8 (0.23 / 0.53)** | **45.2 · 76.5 (0.24 / 0.54)** | **45.2 · 75.8 (0.25 / 0.55)** | **46.2 · 77.1 (0.23 / 0.53)** |
| first: difficulty none | 517 | **31.5 · 56.5 (0.25 / 0.57)** | **33.9 · 59.4 (0.24 / 0.55)** | **31.3 · 54.7 (0.23 / 0.50)** | **33.7 · 61.1 (0.24 / 0.55)** | **35.0 · 61.1 (0.27 / 0.60)** | **33.1 · 57.5 (0.25 / 0.56)** | **35.6 · 59.8 (0.24 / 0.56)** |
| first: difficulty shrunk | 2834 | 49.4 · 79.6 (0.24 / 0.53) | 49.9 · 79.7 (0.20 / 0.47) | 50.0 · 79.2 (0.21 / 0.46) | 52.1 · 81.5 (0.22 / 0.51) | 51.1 · 80.8 (0.23 / 0.52) | 50.3 · 79.9 (0.24 / 0.53) | 52.2 · 81.3 (0.22 / 0.50) |
| first: difficulty solves | 9061 | 51.5 · 81.9 (0.19 / 0.40) | 50.0 · 80.2 (0.17 / 0.37) | 50.4 · 80.5 (0.18 / 0.38) | 51.2 · 81.8 (0.19 / 0.40) | 52.3 · 82.0 (0.19 / 0.41) | 51.7 · 81.9 (0.19 / 0.40) | 51.6 · 81.7 (0.18 / 0.40) |
| first: event no | 11276 | 50.7 · 80.7 (0.19 / 0.41) | 49.2 · 79.3 (0.18 / 0.39) | 49.6 · 79.6 (0.18 / 0.40) | 49.8 · 79.9 (0.19 / 0.40) | 51.3 · 80.8 (0.19 / 0.42) | 50.9 · 80.7 (0.19 / 0.41) | 50.3 · 80.0 (0.19 / 0.41) |
| first: event yes | 3417 | **44.8 · 75.9 (0.21 / 0.47)** | 49.6 · 80.0 (0.19 / 0.44) | 48.5 · 78.1 (0.19 / 0.43) | 51.1 · 81.4 (0.20 / 0.43) | 47.1 · 78.3 (0.21 / 0.47) | **46.0 · 76.4 (0.21 / 0.47)** | 50.1 · 80.6 (0.20 / 0.44) |
| repeats | 11703 | 50.9 · 80.3 (0.16 / 0.34) | 49.6 · 78.0 (0.16 / 0.33) | 49.3 · 78.2 (0.16 / 0.33) | 50.5 · 79.9 (0.17 / 0.36) | 50.8 · 80.3 (0.16 / 0.35) | 50.8 · 80.2 (0.16 / 0.34) | 50.2 · 80.4 (0.17 / 0.35) |
| repeats: size 2 | 10118 | 51.2 · 80.3 (0.16 / 0.34) | 50.0 · 78.2 (0.15 / 0.32) | 49.9 · 78.4 (0.16 / 0.33) | 50.5 · 80.0 (0.17 / 0.36) | 51.0 · 80.3 (0.16 / 0.34) | 51.1 · 80.3 (0.16 / 0.34) | 50.3 · 80.5 (0.16 / 0.34) |
| repeats: size 3 | 455 | 49.7 · 79.3 (0.25 / 0.56) | **40.4 · 72.3 (0.21 / 0.46)** | **40.7 · 74.1 (0.20 / 0.46)** | **44.8 · 76.0 (0.23 / 0.52)** | 50.1 · 78.5 (0.25 / 0.57) | 49.5 · 78.7 (0.25 / 0.56) | 48.1 · 79.1 (0.25 / 0.56) |
| repeats: size 4 | 1061 | 49.8 · 81.9 (0.21 / 0.46) | 49.2 · 78.3 (0.17 / 0.38) | 48.4 · 79.1 (0.18 / 0.40) | 51.7 · 81.2 (0.18 / 0.40) | 48.8 · 81.2 (0.20 / 0.44) | 49.6 · 81.5 (0.20 / 0.45) | 51.0 · 80.7 (0.19 / 0.41) |
| repeats: size 5 | 51 | 43.1 · 70.6 (0.29 / 0.66) | 74.5 · 84.3 (0.46 / 1.04) | 45.1 · 74.5 (0.24 / 0.57) | 74.5 · 84.3 (0.51 / 1.26) | 49.0 · 88.2 (0.50 / 1.26) | 41.2 · 70.6 (0.29 / 0.65) | 56.9 · 80.4 (0.46 / 1.16) |
| repeats: size 6+ | 18 | 22.2 · 38.9 (0.27 / 0.60) | 33.3 · 61.1 (0.44 / 1.10) | 33.3 · 38.9 (0.23 / 0.54) | 38.9 · 66.7 (0.50 / 1.20) | 33.3 · 66.7 (0.47 / 1.15) | 33.3 · 38.9 (0.27 / 0.60) | 33.3 · 61.1 (0.43 / 1.08) |
| repeats: experience 0 | 1408 | 51.3 · 80.8 (0.28 / 0.64) | 47.2 · 78.8 (0.25 / 0.60) | **46.1 · 78.5 (0.24 / 0.57)** | 51.6 · 81.0 (0.28 / 0.63) | 50.6 · 81.1 (0.28 / 0.64) | 50.9 · 80.7 (0.28 / 0.65) | 51.1 · 81.5 (0.28 / 0.65) |
| repeats: experience 1-2 | 1442 | 51.7 · 80.6 (0.21 / 0.47) | **51.9 · 76.7 (0.20 / 0.38)** | **48.9 · 77.0 (0.19 / 0.38)** | **53.5 · 80.5 (0.21 / 0.47)** | 51.7 · 80.4 (0.21 / 0.47) | 51.7 · 80.4 (0.21 / 0.47) | 53.0 · 82.0 (0.22 / 0.49) |
| repeats: experience 10+ | 6727 | 51.4 · 80.6 (0.15 / 0.33) | 50.0 · 78.8 (0.15 / 0.32) | 50.2 · 78.8 (0.15 / 0.31) | 49.9 · 80.0 (0.14 / 0.30) | 51.3 · 80.7 (0.15 / 0.33) | 51.3 · 80.6 (0.15 / 0.33) | 50.0 · 80.4 (0.15 / 0.32) |
| repeats: experience 3-9 | 2126 | 48.5 · 78.6 (0.17 / 0.37) | **48.3 · 76.0 (0.15 / 0.32)** | **48.9 · 77.0 (0.15 / 0.32)** | 49.7 · 78.5 (0.17 / 0.36) | 48.7 · 78.5 (0.17 / 0.37) | 48.4 · 78.5 (0.17 / 0.36) | 48.5 · 78.7 (0.16 / 0.34) |
| repeats: unknown members 0 | 6536 | 51.3 · 80.0 (0.15 / 0.33) | 50.3 · 78.9 (0.15 / 0.30) | 50.0 · 79.3 (0.15 / 0.30) | 50.4 · 80.1 (0.14 / 0.30) | 51.4 · 80.2 (0.15 / 0.33) | 51.3 · 80.0 (0.15 / 0.33) | 50.3 · 80.7 (0.15 / 0.32) |
| repeats: unknown members 1 | 4509 | 50.4 · 80.8 (0.19 / 0.41) | 48.9 · 77.0 (0.17 / 0.37) | **48.7 · 76.9 (0.18 / 0.36)** | 50.8 · 79.9 (0.17 / 0.38) | 50.1 · 80.7 (0.19 / 0.41) | 50.3 · 80.8 (0.19 / 0.41) | 50.5 · 80.3 (0.18 / 0.40) |
| repeats: unknown members 2+ | 658 | 50.6 · 79.3 (0.28 / 0.63) | **47.6 · 75.8 (0.26 / 0.55)** | **46.2 · 76.6 (0.24 / 0.54)** | 49.7 · 78.6 (0.27 / 0.59) | 48.8 · 79.0 (0.29 / 0.67) | 49.4 · 78.6 (0.28 / 0.63) | 48.0 · 78.7 (0.27 / 0.63) |
| repeats: knowers all | 3680 | 50.2 · 78.5 (0.15 / 0.33) | 49.3 · 78.3 (0.14 / 0.30) | 49.4 · 79.5 (0.15 / 0.31) | 49.8 · 79.1 (0.14 / 0.30) | 50.0 · 78.8 (0.15 / 0.33) | 50.2 · 78.6 (0.15 / 0.33) | 49.5 · 79.3 (0.15 / 0.32) |
| repeats: knowers none | 1923 | **48.8 · 76.5 (0.19 / 0.41)** | **51.1 · 76.7 (0.19 / 0.40)** | **49.4 · 76.8 (0.20 / 0.41)** | **53.2 · 80.3 (0.19 / 0.42)** | **48.8 · 76.7 (0.19 / 0.41)** | **48.6 · 76.5 (0.19 / 0.41)** | 50.0 · 78.1 (0.18 / 0.40) |
| repeats: knowers some | 6100 | 52.1 · 82.5 (0.18 / 0.40) | 49.4 · 78.2 (0.17 / 0.33) | 49.2 · 77.9 (0.17 / 0.33) | 50.1 · 80.3 (0.17 / 0.37) | 51.8 · 82.3 (0.18 / 0.39) | 51.9 · 82.4 (0.18 / 0.40) | 50.8 · 81.8 (0.17 / 0.38) |
| repeats: difficulty image | 218 | **44.5 · 77.1 (0.24 / 0.55)** | **46.8 · 78.4 (0.25 / 0.56)** | **46.3 · 80.3 (0.24 / 0.57)** | **45.4 · 77.5 (0.25 / 0.54)** | **42.2 · 76.6 (0.25 / 0.55)** | **42.7 · 77.1 (0.24 / 0.54)** | **42.2 · 76.1 (0.23 / 0.53)** |
| repeats: difficulty none | 47 | 31.9 · 68.1 (0.28 / 0.64) | 29.8 · 63.8 (0.26 / 0.55) | 27.7 · 63.8 (0.25 / 0.53) | 31.9 · 66.0 (0.28 / 0.62) | 34.0 · 68.1 (0.30 / 0.69) | 34.0 · 68.1 (0.28 / 0.64) | 34.0 · 66.0 (0.28 / 0.65) |
| repeats: difficulty shrunk | 778 | 53.0 · 79.6 (0.23 / 0.52) | **46.7 · 75.4 (0.20 / 0.42)** | **46.5 · 75.4 (0.20 / 0.43)** | 49.4 · 77.6 (0.21 / 0.47) | 52.6 · 79.8 (0.23 / 0.52) | **53.2 · 79.6 (0.23 / 0.52)** | 50.0 · 78.1 (0.22 / 0.49) |
| repeats: difficulty solves | 10660 | 51.0 · 80.4 (0.16 / 0.34) | 50.0 · 78.2 (0.15 / 0.32) | 49.7 · 78.4 (0.16 / 0.33) | 50.8 · 80.2 (0.17 / 0.36) | 50.9 · 80.5 (0.16 / 0.34) | 50.9 · 80.4 (0.16 / 0.34) | 50.5 · 80.7 (0.16 / 0.34) |
| repeats: event no | 11146 | 50.9 · 80.2 (0.16 / 0.34) | 49.5 · 77.9 (0.16 / 0.33) | 49.3 · 78.0 (0.16 / 0.33) | 50.3 · 79.7 (0.17 / 0.36) | 50.6 · 80.2 (0.16 / 0.35) | 50.7 · 80.2 (0.16 / 0.34) | 50.1 · 80.3 (0.17 / 0.35) |
| repeats: event yes | 557 | 52.6 · 81.5 (0.16 / 0.35) | 51.7 · 80.6 (0.15 / 0.31) | 49.9 · 81.5 (0.15 / 0.31) | **54.4 · 84.7 (0.17 / 0.36)** | **54.0 · 82.6 (0.16 / 0.35)** | **53.1 · 81.7 (0.16 / 0.35)** | **53.3 · 83.7 (0.16 / 0.34)** |
| repeats: own earlier time no | 9688 | 51.5 · 81.0 (0.18 / 0.40) | 50.0 · 77.5 (0.17 / 0.33) | 49.5 · 77.8 (0.17 / 0.33) | 50.9 · 80.4 (0.17 / 0.37) | 51.2 · 80.8 (0.18 / 0.39) | 51.3 · 80.9 (0.18 / 0.40) | 50.6 · 81.0 (0.17 / 0.38) |
| repeats: own earlier time yes | 2015 | **48.2 · 77.0 (0.13 / 0.27)** | 47.8 · 80.5 (0.14 / 0.32) | 48.6 · 80.5 (0.14 / 0.31) | 48.7 · 77.7 (0.14 / 0.29) | 48.4 · 77.7 (0.14 / 0.29) | **48.2 · 77.0 (0.13 / 0.27)** | 48.7 · 77.6 (0.14 / 0.29) |

### Fit before 2026-06-01 - error (bias)

Mean absolute log error of each slice and its median residual (actual − predicted, log; + = slower than predicted).

| slice | n | v1 | v2 | v2 − sizes | v2 − knowers | v2 − puzzle | v2 − window_levels | v2 − calibration | shipped | shipped − sizes | shipped − window_levels | shipped + puzzle |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| all | 19685 | 0.1202 (+0.009) | 0.1146 (+0.006) | 0.1155 (+0.006) | 0.1155 (+0.009) | 0.1182 (+0.006) | 0.1146 (+0.006) | 0.1146 (+0.006) | 0.1193 (+0.009) | 0.1202 (+0.009) | 0.1193 (+0.009) | 0.1155 (+0.009) |
| first tries | 10914 | 0.1318 (-0.000) | 0.1245 (-0.003) | 0.1263 (-0.002) | 0.1246 (-0.002) | 0.1300 (-0.003) | 0.1245 (-0.003) | 0.1245 (-0.003) | 0.1301 (-0.002) | 0.1318 (-0.000) | 0.1301 (-0.002) | 0.1246 (-0.002) |
| first: size 2 | 7800 | 0.1179 (-0.003) | 0.1136 (-0.007) | 0.1137 (-0.007) | 0.1138 (-0.005) | 0.1178 (-0.005) | 0.1136 (-0.007) | 0.1136 (-0.007) | 0.1179 (-0.003) | 0.1179 (-0.003) | 0.1179 (-0.003) | 0.1138 (-0.005) |
| first: size 3 | 403 | 0.1704 (-0.004) | 0.1678 (+0.003) | 0.1681 (+0.002) | 0.1667 (+0.001) | 0.1711 (-0.002) | 0.1678 (+0.003) | 0.1678 (+0.003) | 0.1703 (-0.006) | 0.1704 (-0.004) | 0.1703 (-0.006) | 0.1667 (+0.001) |
| first: size 4 | 2276 | 0.1499 (-0.009) | 0.1388 (+0.004) | 0.1384 (+0.002) | 0.1388 (+0.004) | 0.1496 (-0.005) | 0.1388 (+0.004) | 0.1388 (+0.004) | 0.1496 (-0.006) | 0.1499 (-0.009) | 0.1496 (-0.006) | 0.1388 (+0.004) |
| first: size 5 | 163 | 0.2298 (+0.129) | 0.1834 (+0.026) | 0.2318 (+0.141) | 0.1835 (+0.030) | 0.1867 (+0.016) | 0.1834 (+0.026) | 0.1834 (+0.026) | 0.1865 (+0.023) | 0.2298 (+0.129) | 0.1865 (+0.023) | 0.1835 (+0.030) |
| first: size 6+ | 272 | 0.2620 (+0.181) | 0.2186 (+0.098) | 0.2597 (+0.188) | 0.2175 (+0.096) | 0.2219 (+0.098) | 0.2186 (+0.098) | 0.2186 (+0.098) | 0.2212 (+0.096) | 0.2620 (+0.181) | 0.2212 (+0.096) | 0.2175 (+0.096) |
| first: experience 0 | 1902 | 0.1953 (+0.005) | 0.1829 (+0.006) | 0.1891 (+0.011) | 0.1830 (+0.004) | 0.1892 (+0.004) | 0.1829 (+0.006) | 0.1829 (+0.006) | 0.1894 (-0.000) | 0.1953 (+0.005) | 0.1894 (-0.000) | 0.1830 (+0.004) |
| first: experience 1-2 | 1626 | 0.1409 (+0.002) | 0.1337 (+0.004) | 0.1356 (+0.009) | 0.1333 (+0.001) | 0.1391 (+0.002) | 0.1337 (+0.004) | 0.1337 (+0.004) | 0.1385 (-0.001) | 0.1409 (+0.002) | 0.1385 (-0.001) | 0.1333 (+0.001) |
| first: experience 10+ | 5135 | 0.1073 (-0.003) | 0.1022 (-0.009) | 0.1024 (-0.009) | 0.1024 (-0.005) | 0.1071 (-0.008) | 0.1022 (-0.009) | 0.1022 (-0.009) | 0.1072 (-0.003) | 0.1073 (-0.003) | 0.1072 (-0.003) | 0.1024 (-0.005) |
| first: experience 3-9 | 2251 | 0.1273 (+0.003) | 0.1195 (+0.005) | 0.1208 (+0.006) | 0.1194 (+0.001) | 0.1259 (+0.003) | 0.1195 (+0.005) | 0.1195 (+0.005) | 0.1261 (+0.001) | 0.1273 (+0.003) | 0.1261 (+0.001) | 0.1194 (+0.001) |
| first: unknown members 0 | 5259 | 0.1127 (+0.001) | 0.1049 (-0.002) | 0.1065 (-0.002) | 0.1053 (-0.001) | 0.1107 (-0.002) | 0.1049 (-0.002) | 0.1049 (-0.002) | 0.1110 (+0.000) | 0.1127 (+0.001) | 0.1110 (+0.000) | 0.1053 (-0.001) |
| first: unknown members 1 | 4168 | 0.1347 (-0.004) | 0.1306 (-0.004) | 0.1307 (-0.004) | 0.1303 (-0.004) | 0.1350 (-0.004) | 0.1306 (-0.004) | 0.1306 (-0.004) | 0.1348 (-0.004) | 0.1347 (-0.004) | 0.1348 (-0.004) | 0.1303 (-0.004) |
| first: unknown members 2+ | 1487 | 0.1912 (+0.010) | 0.1770 (+0.001) | 0.1837 (+0.017) | 0.1768 (+0.001) | 0.1844 (-0.005) | 0.1770 (+0.001) | 0.1770 (+0.001) | 0.1842 (-0.005) | 0.1912 (+0.010) | 0.1842 (-0.005) | 0.1768 (+0.001) |
| first: knowers all | 6 | 0.1420 (-0.106) | 0.1376 (-0.055) | 0.1389 (-0.058) | 0.1518 (-0.106) | 0.1300 (-0.055) | 0.1376 (-0.055) | 0.1376 (-0.055) | 0.1409 (-0.104) | 0.1420 (-0.106) | 0.1409 (-0.104) | 0.1518 (-0.106) |
| first: knowers none | 10786 | 0.1320 (+0.000) | 0.1247 (-0.003) | 0.1264 (-0.002) | 0.1247 (-0.002) | 0.1302 (-0.003) | 0.1247 (-0.003) | 0.1247 (-0.003) | 0.1303 (-0.001) | 0.1320 (+0.000) | 0.1303 (-0.001) | 0.1247 (-0.002) |
| first: knowers some | 122 | 0.1101 (-0.015) | 0.1107 (+0.023) | 0.1098 (+0.020) | 0.1098 (-0.017) | 0.1138 (+0.029) | 0.1107 (+0.023) | 0.1107 (+0.023) | 0.1109 (-0.014) | 0.1101 (-0.015) | 0.1109 (-0.014) | 0.1098 (-0.017) |
| first: difficulty image | 1613 | 0.1761 (+0.004) | 0.1603 (+0.008) | 0.1624 (+0.008) | 0.1607 (+0.009) | 0.1735 (+0.002) | 0.1603 (+0.008) | 0.1603 (+0.008) | 0.1739 (+0.003) | 0.1761 (+0.004) | 0.1739 (+0.003) | 0.1607 (+0.009) |
| first: difficulty none | 513 | 0.2455 (+0.059) | 0.2264 (+0.051) | 0.2380 (+0.059) | 0.2265 (+0.053) | 0.2336 (+0.049) | 0.2264 (+0.051) | 0.2264 (+0.051) | 0.2336 (+0.047) | 0.2455 (+0.059) | 0.2336 (+0.047) | 0.2265 (+0.053) |
| first: difficulty shrunk | 2175 | 0.1465 (-0.006) | 0.1340 (+0.000) | 0.1363 (+0.004) | 0.1341 (+0.001) | 0.1442 (-0.008) | 0.1340 (+0.000) | 0.1340 (+0.000) | 0.1444 (-0.011) | 0.1465 (-0.006) | 0.1444 (-0.011) | 0.1341 (+0.001) |
| first: difficulty solves | 6613 | 0.1073 (-0.002) | 0.1048 (-0.007) | 0.1055 (-0.007) | 0.1047 (-0.006) | 0.1067 (-0.004) | 0.1048 (-0.007) | 0.1048 (-0.007) | 0.1066 (-0.003) | 0.1073 (-0.002) | 0.1066 (-0.003) | 0.1047 (-0.006) |
| first: event no | 8360 | 0.1251 (+0.001) | 0.1217 (-0.003) | 0.1221 (-0.003) | 0.1216 (-0.002) | 0.1247 (-0.000) | 0.1217 (-0.003) | 0.1217 (-0.003) | 0.1247 (+0.001) | 0.1251 (+0.001) | 0.1247 (+0.001) | 0.1216 (-0.002) |
| first: event yes | 2554 | 0.1536 (-0.010) | 0.1338 (-0.003) | 0.1400 (+0.004) | 0.1341 (-0.003) | 0.1475 (-0.015) | 0.1338 (-0.003) | 0.1338 (-0.003) | 0.1477 (-0.017) | 0.1536 (-0.010) | 0.1477 (-0.017) | 0.1341 (-0.003) |
| repeats | 8771 | 0.1057 (+0.020) | 0.1023 (+0.016) | 0.1022 (+0.015) | 0.1043 (+0.022) | 0.1035 (+0.015) | 0.1023 (+0.016) | 0.1023 (+0.016) | 0.1058 (+0.020) | 0.1057 (+0.020) | 0.1058 (+0.020) | 0.1043 (+0.022) |
| repeats: size 2 | 7600 | 0.1013 (+0.021) | 0.0982 (+0.014) | 0.0980 (+0.014) | 0.1005 (+0.022) | 0.0989 (+0.015) | 0.0982 (+0.014) | 0.0982 (+0.014) | 0.1014 (+0.021) | 0.1013 (+0.021) | 0.1014 (+0.021) | 0.1005 (+0.022) |
| repeats: size 3 | 329 | 0.1530 (+0.032) | 0.1501 (+0.045) | 0.1497 (+0.044) | 0.1495 (+0.034) | 0.1528 (+0.045) | 0.1501 (+0.045) | 0.1501 (+0.045) | 0.1535 (+0.041) | 0.1530 (+0.032) | 0.1535 (+0.041) | 0.1495 (+0.034) |
| repeats: size 4 | 780 | 0.1194 (-0.000) | 0.1148 (+0.016) | 0.1141 (+0.015) | 0.1145 (+0.018) | 0.1203 (+0.000) | 0.1148 (+0.016) | 0.1148 (+0.016) | 0.1198 (+0.006) | 0.1194 (-0.000) | 0.1198 (+0.006) | 0.1145 (+0.018) |
| repeats: size 5 | 47 | 0.1901 (+0.054) | 0.1824 (+0.083) | 0.1845 (+0.065) | 0.1955 (-0.016) | 0.1811 (+0.063) | 0.1824 (+0.083) | 0.1824 (+0.083) | 0.2010 (-0.034) | 0.1901 (+0.054) | 0.2010 (-0.034) | 0.1955 (-0.016) |
| repeats: size 6+ | 15 | 0.3106 (+0.280) | 0.2366 (+0.142) | 0.3017 (+0.250) | 0.2436 (+0.175) | 0.2354 (+0.142) | 0.2366 (+0.142) | 0.2366 (+0.142) | 0.2446 (+0.175) | 0.3106 (+0.280) | 0.2446 (+0.175) | 0.2436 (+0.175) |
| repeats: experience 0 | 1049 | 0.1591 (+0.034) | 0.1554 (+0.039) | 0.1560 (+0.038) | 0.1569 (+0.044) | 0.1580 (+0.032) | 0.1554 (+0.039) | 0.1554 (+0.039) | 0.1593 (+0.032) | 0.1591 (+0.034) | 0.1593 (+0.032) | 0.1569 (+0.044) |
| repeats: experience 1-2 | 1061 | 0.1149 (+0.022) | 0.1099 (+0.019) | 0.1085 (+0.014) | 0.1117 (+0.024) | 0.1134 (+0.020) | 0.1099 (+0.019) | 0.1099 (+0.019) | 0.1158 (+0.024) | 0.1149 (+0.022) | 0.1158 (+0.024) | 0.1117 (+0.024) |
| repeats: experience 10+ | 5063 | 0.0929 (+0.019) | 0.0907 (+0.012) | 0.0907 (+0.012) | 0.0924 (+0.019) | 0.0906 (+0.014) | 0.0907 (+0.012) | 0.0907 (+0.012) | 0.0929 (+0.019) | 0.0929 (+0.019) | 0.0929 (+0.019) | 0.0924 (+0.019) |
| repeats: experience 3-9 | 1598 | 0.1049 (+0.016) | 0.0991 (+0.019) | 0.0991 (+0.015) | 0.1026 (+0.024) | 0.1018 (+0.010) | 0.0991 (+0.019) | 0.0991 (+0.019) | 0.1050 (+0.019) | 0.1049 (+0.016) | 0.1050 (+0.019) | 0.1026 (+0.024) |
| repeats: unknown members 0 | 4934 | 0.0932 (+0.018) | 0.0885 (+0.011) | 0.0885 (+0.010) | 0.0906 (+0.019) | 0.0902 (+0.011) | 0.0885 (+0.011) | 0.0885 (+0.011) | 0.0930 (+0.018) | 0.0932 (+0.018) | 0.0930 (+0.018) | 0.0906 (+0.019) |
| repeats: unknown members 1 | 3343 | 0.1156 (+0.023) | 0.1144 (+0.021) | 0.1139 (+0.019) | 0.1164 (+0.027) | 0.1143 (+0.019) | 0.1144 (+0.021) | 0.1144 (+0.021) | 0.1160 (+0.023) | 0.1156 (+0.023) | 0.1160 (+0.023) | 0.1164 (+0.027) |
| repeats: unknown members 2+ | 494 | 0.1632 (+0.030) | 0.1583 (+0.041) | 0.1588 (+0.037) | 0.1594 (+0.024) | 0.1632 (+0.040) | 0.1583 (+0.041) | 0.1583 (+0.041) | 0.1645 (+0.023) | 0.1632 (+0.030) | 0.1645 (+0.023) | 0.1594 (+0.024) |
| repeats: knowers all | 2806 | 0.0907 (-0.009) | 0.0906 (+0.019) | 0.0903 (+0.018) | 0.0886 (-0.006) | 0.0918 (+0.018) | 0.0906 (+0.019) | 0.0906 (+0.019) | 0.0907 (-0.008) | 0.0907 (-0.009) | 0.0907 (-0.008) | 0.0886 (-0.006) |
| repeats: knowers none | 1441 | 0.1325 (+0.048) | 0.1237 (+0.003) | 0.1240 (+0.005) | 0.1283 (+0.045) | 0.1263 (+0.009) | 0.1237 (+0.003) | 0.1237 (+0.003) | 0.1326 (+0.048) | 0.1325 (+0.048) | 0.1326 (+0.048) | 0.1283 (+0.045) |
| repeats: knowers some | 4524 | 0.1064 (+0.029) | 0.1028 (+0.018) | 0.1026 (+0.016) | 0.1064 (+0.034) | 0.1035 (+0.015) | 0.1028 (+0.018) | 0.1028 (+0.018) | 0.1066 (+0.030) | 0.1064 (+0.029) | 0.1066 (+0.030) | 0.1064 (+0.034) |
| repeats: difficulty image | 160 | 0.1563 (+0.051) | 0.1435 (+0.044) | 0.1452 (+0.040) | 0.1495 (+0.051) | 0.1519 (+0.040) | 0.1435 (+0.044) | 0.1435 (+0.044) | 0.1581 (+0.053) | 0.1563 (+0.051) | 0.1581 (+0.053) | 0.1495 (+0.051) |
| repeats: difficulty none | 45 | 0.2646 (+0.132) | 0.2510 (+0.114) | 0.2542 (+0.124) | 0.2507 (+0.079) | 0.2559 (+0.114) | 0.2510 (+0.114) | 0.2510 (+0.114) | 0.2555 (+0.079) | 0.2646 (+0.132) | 0.2555 (+0.079) | 0.2507 (+0.079) |
| repeats: difficulty shrunk | 600 | 0.1338 (+0.026) | 0.1308 (+0.009) | 0.1312 (+0.010) | 0.1322 (+0.023) | 0.1320 (+0.012) | 0.1308 (+0.009) | 0.1308 (+0.009) | 0.1339 (+0.025) | 0.1338 (+0.026) | 0.1339 (+0.025) | 0.1322 (+0.023) |
| repeats: difficulty solves | 7966 | 0.1016 (+0.019) | 0.0985 (+0.016) | 0.0983 (+0.015) | 0.1005 (+0.021) | 0.0995 (+0.015) | 0.0985 (+0.016) | 0.0985 (+0.016) | 0.1018 (+0.019) | 0.1016 (+0.019) | 0.1018 (+0.019) | 0.1005 (+0.021) |
| repeats: event no | 8380 | 0.1054 (+0.020) | 0.1022 (+0.016) | 0.1020 (+0.015) | 0.1042 (+0.023) | 0.1032 (+0.016) | 0.1022 (+0.016) | 0.1022 (+0.016) | 0.1056 (+0.021) | 0.1054 (+0.020) | 0.1056 (+0.021) | 0.1042 (+0.023) |
| repeats: event yes | 391 | 0.1119 (+0.003) | 0.1051 (-0.003) | 0.1060 (-0.001) | 0.1067 (+0.015) | 0.1085 (-0.006) | 0.1051 (-0.003) | 0.1051 (-0.003) | 0.1104 (+0.006) | 0.1119 (+0.003) | 0.1104 (+0.006) | 0.1067 (+0.015) |
| repeats: own earlier time no | 7246 | 0.1087 (+0.022) | 0.1046 (+0.017) | 0.1045 (+0.016) | 0.1070 (+0.025) | 0.1060 (+0.016) | 0.1046 (+0.017) | 0.1046 (+0.017) | 0.1089 (+0.023) | 0.1087 (+0.022) | 0.1089 (+0.023) | 0.1070 (+0.025) |
| repeats: own earlier time yes | 1525 | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) | 0.0913 (+0.010) |

### Fit before 2026-06-01 - windows

Share inside the 50 % · 80 % window (%), and the windows' mean widths (log, 50 % / 80 %). **Bold** = n ≥ 200 outside 47-53 % / 77-83 %.

| slice | n | v1 | v2 | v2 − window_levels | v2 − calibration | shipped | shipped − window_levels | shipped + puzzle |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| all | 19685 | 49.5 · 79.3 (0.18 / 0.40) | 48.2 · 78.5 (0.17 / 0.36) | 47.9 · 78.0 (0.17 / 0.36) | 49.5 · 79.7 (0.18 / 0.38) | 49.9 · 79.7 (0.19 / 0.40) | 49.6 · 79.4 (0.18 / 0.40) | 49.8 · 80.0 (0.18 / 0.39) |
| first tries | 10914 | 48.6 · 78.5 (0.20 / 0.43) | 47.1 · 78.0 (0.18 / 0.40) | **46.6 · 77.4 (0.18 / 0.40)** | 48.8 · 79.3 (0.19 / 0.41) | 49.4 · 79.2 (0.20 / 0.43) | 48.8 · 78.8 (0.20 / 0.43) | 49.2 · 79.6 (0.19 / 0.41) |
| first: size 2 | 7800 | 49.8 · 79.6 (0.19 / 0.42) | **46.7 · 77.9 (0.17 / 0.36)** | 47.0 · 78.0 (0.17 / 0.36) | 49.1 · 79.9 (0.18 / 0.39) | 49.9 · 79.5 (0.19 / 0.42) | 49.5 · 79.5 (0.19 / 0.42) | 49.7 · 80.1 (0.18 / 0.40) |
| first: size 3 | 403 | **48.1 · 76.9 (0.28 / 0.64)** | **45.2 · 74.9 (0.25 / 0.56)** | **46.7 · 76.4 (0.26 / 0.57)** | **45.7 · 74.4 (0.25 / 0.58)** | **47.4 · 76.9 (0.28 / 0.63)** | 48.4 · 77.2 (0.28 / 0.63) | **45.7 · 74.9 (0.25 / 0.58)** |
| first: size 4 | 2276 | 48.1 · 78.7 (0.25 / 0.57) | 48.1 · 78.1 (0.22 / 0.50) | 47.9 · 77.9 (0.22 / 0.48) | 47.8 · 78.0 (0.21 / 0.49) | 47.1 · 77.7 (0.24 / 0.54) | 48.3 · 78.9 (0.25 / 0.55) | 47.9 · 78.3 (0.21 / 0.47) |
| first: size 5 | 163 | 33.1 · 65.0 (0.28 / 0.63) | 55.2 · 87.1 (0.40 / 1.02) | 35.6 · 74.9 (0.24 / 0.56) | 55.2 · 86.5 (0.40 / 1.01) | 62.0 · 90.8 (0.45 / 1.10) | 39.9 · 74.9 (0.28 / 0.62) | 56.4 · 86.5 (0.40 / 1.00) |
| first: size 6+ | 272 | **29.0 · 54.8 (0.28 / 0.63)** | **48.5 · 76.8 (0.40 / 1.02)** | **30.9 · 59.6 (0.24 / 0.56)** | 48.9 · 78.3 (0.41 / 1.04) | 51.1 · 78.7 (0.45 / 1.11) | **37.1 · 64.0 (0.28 / 0.63)** | 48.2 · 77.6 (0.41 / 1.03) |
| first: experience 0 | 1902 | **46.6 · 77.5 (0.31 / 0.71)** | **46.1 · 76.5 (0.28 / 0.64)** | **45.7 · 76.0 (0.27 / 0.63)** | 47.2 · 78.3 (0.28 / 0.67) | 47.7 · 78.5 (0.30 / 0.69) | 47.9 · 78.6 (0.31 / 0.71) | 47.8 · 78.8 (0.28 / 0.67) |
| first: experience 1-2 | 1626 | 47.7 · 79.0 (0.21 / 0.47) | 47.2 · 78.3 (0.20 / 0.43) | **46.2 · 77.4 (0.20 / 0.43)** | 47.2 · 79.3 (0.20 / 0.46) | 48.5 · 79.6 (0.21 / 0.47) | 47.9 · 79.1 (0.21 / 0.47) | 47.4 · 78.9 (0.20 / 0.45) |
| first: experience 10+ | 5135 | 50.5 · 79.2 (0.18 / 0.40) | **46.7 · 77.5 (0.16 / 0.35)** | 47.1 · 77.7 (0.16 / 0.36) | 50.1 · 79.7 (0.18 / 0.39) | 51.0 · 79.3 (0.19 / 0.40) | 50.3 · 79.3 (0.18 / 0.40) | 50.9 · 80.3 (0.18 / 0.39) |
| first: experience 3-9 | 2251 | **46.6 · 77.3 (0.19 / 0.42)** | 48.8 · 79.9 (0.19 / 0.40) | **46.6 · 78.1 (0.19 / 0.40)** | 48.4 · 79.4 (0.19 / 0.41) | 48.0 · 79.1 (0.19 / 0.42) | **46.7 · 77.8 (0.19 / 0.42)** | 47.9 · 79.3 (0.19 / 0.41) |
| first: unknown members 0 | 5259 | 49.1 · 77.9 (0.16 / 0.35) | **46.0 · 77.7 (0.16 / 0.34)** | **46.2 · 77.3 (0.15 / 0.34)** | 48.7 · 79.0 (0.16 / 0.34) | 50.0 · 78.6 (0.17 / 0.35) | 49.3 · 78.3 (0.16 / 0.34) | 49.5 · 79.4 (0.16 / 0.34) |
| first: unknown members 1 | 4168 | 48.9 · 79.9 (0.21 / 0.47) | 47.2 · 77.9 (0.20 / 0.43) | **47.0 · 77.6 (0.20 / 0.43)** | 48.6 · 79.9 (0.20 / 0.46) | 48.5 · 79.6 (0.21 / 0.47) | 48.3 · 79.6 (0.21 / 0.47) | 48.6 · 79.9 (0.20 / 0.45) |
| first: unknown members 2+ | 1487 | **46.3 · 76.5 (0.31 / 0.71)** | 50.8 · 79.0 (0.28 / 0.68) | 47.0 · 77.5 (0.28 / 0.67) | 49.7 · 79.0 (0.28 / 0.67) | 50.2 · 80.0 (0.30 / 0.69) | 48.2 · 78.5 (0.31 / 0.71) | 49.9 · 79.4 (0.28 / 0.67) |
| first: knowers all | 6 | 33.3 · 33.3 (0.16 / 0.33) | 16.7 · 50.0 (0.16 / 0.38) | 16.7 · 50.0 (0.14 / 0.32) | 33.3 · 50.0 (0.17 / 0.39) | 33.3 · 33.3 (0.16 / 0.33) | 33.3 · 33.3 (0.15 / 0.33) | 33.3 · 50.0 (0.16 / 0.33) |
| first: knowers none | 10786 | 48.6 · 78.5 (0.20 / 0.43) | 47.1 · 78.0 (0.18 / 0.40) | **46.6 · 77.4 (0.18 / 0.40)** | 48.8 · 79.4 (0.19 / 0.41) | 49.4 · 79.2 (0.20 / 0.43) | 48.8 · 78.9 (0.20 / 0.43) | 49.2 · 79.6 (0.19 / 0.41) |
| first: knowers some | 122 | 50.0 · 79.5 (0.18 / 0.40) | 45.9 · 77.9 (0.16 / 0.38) | 45.1 · 79.5 (0.17 / 0.37) | 47.5 · 78.7 (0.17 / 0.39) | 50.0 · 77.9 (0.19 / 0.40) | 49.2 · 80.3 (0.18 / 0.40) | 51.6 · 78.7 (0.18 / 0.39) |
| first: difficulty image | 1613 | **42.7 · 74.3 (0.25 / 0.55)** | **45.3 · 77.7 (0.22 / 0.53)** | **43.7 · 77.0 (0.22 / 0.53)** | **44.6 · 75.9 (0.23 / 0.53)** | **43.2 · 74.8 (0.24 / 0.55)** | **43.0 · 74.2 (0.25 / 0.55)** | **44.8 · 76.8 (0.23 / 0.53)** |
| first: difficulty none | 513 | **33.5 · 56.9 (0.26 / 0.58)** | **34.1 · 58.9 (0.24 / 0.55)** | **31.2 · 55.6 (0.23 / 0.51)** | **36.3 · 60.6 (0.24 / 0.57)** | **36.8 · 62.6 (0.28 / 0.64)** | **33.9 · 60.8 (0.26 / 0.58)** | **36.6 · 61.0 (0.25 / 0.58)** |
| first: difficulty shrunk | 2175 | 49.2 · 78.8 (0.24 / 0.52) | 49.7 · 79.1 (0.20 / 0.45) | 48.3 · 78.2 (0.20 / 0.45) | 50.8 · 80.7 (0.22 / 0.50) | 50.2 · 80.3 (0.23 / 0.52) | 49.8 · 79.2 (0.24 / 0.52) | 51.2 · 80.6 (0.22 / 0.50) |
| first: difficulty solves | 6613 | 51.0 · 81.0 (0.18 / 0.40) | 47.7 · 79.1 (0.17 / 0.36) | 47.9 · 79.0 (0.17 / 0.36) | 50.2 · 81.2 (0.18 / 0.39) | 51.7 · 81.2 (0.19 / 0.40) | 51.0 · 81.3 (0.18 / 0.40) | 50.7 · 81.4 (0.18 / 0.39) |
| first: event no | 8360 | 50.2 · 79.8 (0.19 / 0.42) | 47.3 · 77.7 (0.17 / 0.38) | 47.3 · 77.8 (0.18 / 0.38) | 48.9 · 79.1 (0.18 / 0.39) | 50.4 · 79.9 (0.19 / 0.42) | 50.1 · 79.9 (0.19 / 0.42) | 49.3 · 79.3 (0.18 / 0.40) |
| first: event yes | 2554 | **43.4 · 74.0 (0.21 / 0.47)** | **46.4 · 78.6 (0.19 / 0.42)** | **44.3 · 76.3 (0.19 / 0.42)** | 48.7 · 80.3 (0.20 / 0.44) | **46.3 · 76.9 (0.22 / 0.47)** | **44.4 · 75.3 (0.21 / 0.47)** | 48.9 · 80.5 (0.20 / 0.45) |
| repeats | 8771 | 50.7 · 80.3 (0.16 / 0.34) | 49.5 · 79.1 (0.15 / 0.33) | 49.5 · 78.8 (0.16 / 0.35) | 50.3 · 80.1 (0.17 / 0.35) | 50.5 · 80.4 (0.16 / 0.35) | 50.5 · 80.0 (0.16 / 0.34) | 50.4 · 80.4 (0.17 / 0.36) |
| repeats: size 2 | 7600 | 50.9 · 80.1 (0.16 / 0.34) | 49.1 · 79.0 (0.15 / 0.31) | 49.4 · 78.6 (0.15 / 0.33) | 50.2 · 80.1 (0.16 / 0.35) | 50.6 · 80.3 (0.16 / 0.35) | 50.6 · 80.0 (0.16 / 0.34) | 50.2 · 80.4 (0.16 / 0.34) |
| repeats: size 3 | 329 | **46.8 · 79.3 (0.25 / 0.55)** | **47.1 · 75.1 (0.25 / 0.55)** | **45.9 · 76.3 (0.25 / 0.55)** | **45.6 · 75.1 (0.24 / 0.55)** | 47.7 · 78.7 (0.25 / 0.57) | 48.3 · 78.1 (0.25 / 0.57) | 48.3 · 78.4 (0.25 / 0.57) |
| repeats: size 4 | 780 | **51.4 · 84.1 (0.22 / 0.48)** | **53.3 · 82.2 (0.19 / 0.42)** | 51.9 · 81.9 (0.20 / 0.44) | 52.3 · 81.5 (0.18 / 0.40) | 50.9 · 82.4 (0.21 / 0.46) | 51.1 · 82.8 (0.21 / 0.47) | **53.3 · 81.9 (0.19 / 0.41)** |
| repeats: size 5 | 47 | 48.9 · 78.7 (0.28 / 0.63) | 74.5 · 87.2 (0.41 / 1.16) | 51.1 · 80.8 (0.25 / 0.61) | 70.2 · 87.2 (0.45 / 1.08) | 53.2 · 87.2 (0.46 / 1.14) | 44.7 · 68.1 (0.28 / 0.63) | 59.6 · 83.0 (0.44 / 1.09) |
| repeats: size 6+ | 15 | 26.7 · 46.7 (0.26 / 0.58) | 40.0 · 66.7 (0.42 / 0.98) | 40.0 · 53.3 (0.24 / 0.54) | 40.0 · 73.3 (0.40 / 0.96) | 40.0 · 66.7 (0.42 / 1.03) | 40.0 · 46.7 (0.25 / 0.57) | 40.0 · 66.7 (0.41 / 0.99) |
| repeats: experience 0 | 1049 | 50.8 · 80.9 (0.28 / 0.64) | 52.1 · 81.7 (0.28 / 0.62) | 50.4 · 80.8 (0.27 / 0.62) | 50.7 · 81.5 (0.27 / 0.62) | 50.8 · 81.3 (0.28 / 0.65) | 50.3 · 80.4 (0.28 / 0.64) | 51.9 · 82.0 (0.28 / 0.65) |
| repeats: experience 1-2 | 1061 | **53.1 · 80.8 (0.21 / 0.46)** | 52.8 · 79.3 (0.21 / 0.43) | 52.0 · 79.3 (0.20 / 0.43) | **53.8 · 81.0 (0.21 / 0.47)** | 52.2 · 80.9 (0.21 / 0.48) | 52.8 · 80.3 (0.21 / 0.47) | **53.6 · 82.3 (0.22 / 0.49)** |
| repeats: experience 10+ | 5063 | 50.1 · 80.3 (0.15 / 0.33) | 48.4 · 78.8 (0.15 / 0.31) | 48.2 · 78.3 (0.15 / 0.30) | 49.4 · 80.0 (0.14 / 0.30) | 50.4 · 80.6 (0.15 / 0.33) | 50.0 · 80.2 (0.15 / 0.33) | 49.8 · 80.3 (0.15 / 0.32) |
| repeats: experience 3-9 | 1598 | 50.9 · 79.8 (0.17 / 0.38) | 49.1 · 78.5 (0.15 / 0.35) | 51.0 · 78.7 (0.16 / 0.35) | 50.6 · 78.7 (0.17 / 0.35) | 49.9 · 78.8 (0.17 / 0.38) | 50.6 · 79.2 (0.17 / 0.37) | 49.3 · 78.7 (0.16 / 0.35) |
| repeats: unknown members 0 | 4934 | 50.5 · 80.0 (0.15 / 0.33) | 48.5 · 79.1 (0.14 / 0.31) | 49.0 · 78.9 (0.14 / 0.30) | 49.8 · 80.3 (0.14 / 0.30) | 50.7 · 80.4 (0.15 / 0.33) | 50.5 · 79.8 (0.15 / 0.33) | 50.6 · 80.8 (0.15 / 0.32) |
| repeats: unknown members 1 | 3343 | 51.1 · 80.9 (0.19 / 0.41) | 50.6 · 78.9 (0.17 / 0.38) | 49.9 · 78.4 (0.18 / 0.36) | 51.1 · 79.8 (0.17 / 0.38) | 50.4 · 80.5 (0.19 / 0.41) | 50.6 · 80.6 (0.19 / 0.41) | 50.2 · 80.0 (0.18 / 0.39) |
| repeats: unknown members 2+ | 494 | 49.6 · 80.0 (0.29 / 0.65) | 52.8 · 81.0 (0.29 / 0.65) | 50.4 · 80.4 (0.27 / 0.62) | 49.8 · 79.8 (0.28 / 0.61) | 49.6 · 79.5 (0.29 / 0.68) | 49.8 · 78.5 (0.29 / 0.66) | 50.0 · 80.4 (0.28 / 0.64) |
| repeats: knowers all | 2806 | 49.3 · 78.3 (0.15 / 0.33) | **46.0 · 78.0 (0.13 / 0.31)** | **46.5 · 78.1 (0.13 / 0.30)** | 48.3 · 78.9 (0.14 / 0.29) | 49.4 · 78.9 (0.15 / 0.33) | 49.1 · 78.4 (0.15 / 0.33) | 49.0 · 79.2 (0.15 / 0.32) |
| repeats: knowers none | 1441 | 49.8 · 77.8 (0.19 / 0.41) | 50.1 · 77.9 (0.16 / 0.39) | **48.9 · 76.9 (0.18 / 0.42)** | **53.1 · 80.1 (0.18 / 0.40)** | 49.8 · 77.5 (0.19 / 0.41) | **49.6 · 76.9 (0.19 / 0.41)** | 51.3 · 78.3 (0.18 / 0.39) |
| repeats: knowers some | 4524 | 51.9 · 82.4 (0.18 / 0.39) | 51.5 · 80.2 (0.17 / 0.35) | 51.4 · 79.8 (0.17 / 0.35) | 50.7 · 80.8 (0.17 / 0.36) | 51.5 · 82.2 (0.18 / 0.38) | 51.6 · 82.0 (0.18 / 0.40) | 51.0 · 81.9 (0.17 / 0.37) |
| repeats: difficulty image | 160 | 47.5 · 81.9 (0.24 / 0.55) | 51.9 · 80.6 (0.25 / 0.55) | 50.0 · 81.2 (0.23 / 0.54) | 50.6 · 80.0 (0.26 / 0.56) | 43.1 · 79.4 (0.25 / 0.55) | 44.4 · 80.6 (0.24 / 0.55) | 47.5 · 81.2 (0.24 / 0.54) |
| repeats: difficulty none | 45 | 28.9 · 64.4 (0.28 / 0.65) | 31.1 · 60.0 (0.27 / 0.65) | 28.9 · 57.8 (0.25 / 0.59) | 33.3 · 64.4 (0.29 / 0.65) | 31.1 · 66.7 (0.30 / 0.70) | 31.1 · 66.7 (0.28 / 0.65) | 31.1 · 64.4 (0.29 / 0.66) |
| repeats: difficulty shrunk | 600 | 52.5 · 81.3 (0.23 / 0.52) | 49.7 · 78.8 (0.22 / 0.45) | 48.7 · 78.8 (0.20 / 0.44) | 50.3 · 78.7 (0.21 / 0.47) | **53.5 · 80.7 (0.23 / 0.51)** | **54.2 · 80.3 (0.23 / 0.52)** | 50.8 · 79.3 (0.22 / 0.50) |
| repeats: difficulty solves | 7966 | 50.7 · 80.3 (0.16 / 0.34) | 49.6 · 79.2 (0.15 / 0.31) | 49.6 · 78.9 (0.15 / 0.32) | 50.4 · 80.2 (0.16 / 0.35) | 50.6 · 80.5 (0.16 / 0.35) | 50.4 · 80.1 (0.16 / 0.34) | 50.6 · 80.6 (0.16 / 0.34) |
| repeats: event no | 8380 | 50.6 · 80.3 (0.16 / 0.34) | 49.5 · 79.0 (0.15 / 0.34) | 49.5 · 78.7 (0.16 / 0.35) | 50.1 · 79.9 (0.17 / 0.35) | 50.4 · 80.3 (0.16 / 0.35) | 50.3 · 80.0 (0.16 / 0.34) | 50.2 · 80.3 (0.17 / 0.36) |
| repeats: event yes | 391 | 52.9 · 81.8 (0.17 / 0.38) | 50.9 · 81.6 (0.15 / 0.33) | 48.9 · 80.3 (0.15 / 0.33) | **54.2 · 84.1 (0.17 / 0.35)** | **54.5 · 82.1 (0.17 / 0.38)** | **53.7 · 80.8 (0.17 / 0.37)** | **54.2 · 83.9 (0.17 / 0.36)** |
| repeats: own earlier time no | 7246 | 51.6 · 81.1 (0.18 / 0.39) | 50.1 · 79.0 (0.16 / 0.35) | 50.0 · 78.7 (0.17 / 0.35) | 50.9 · 80.6 (0.17 / 0.36) | 51.3 · 81.1 (0.18 / 0.38) | 51.4 · 80.8 (0.18 / 0.40) | 51.1 · 81.0 (0.17 / 0.37) |
| repeats: own earlier time yes | 1525 | **46.6 · 76.7 (0.13 / 0.27)** | **46.8 · 79.7 (0.13 / 0.31)** | **46.9 · 79.3 (0.13 / 0.30)** | 47.6 · 77.6 (0.14 / 0.29) | 47.0 · 77.3 (0.14 / 0.29) | **46.4 · 76.7 (0.13 / 0.27)** | 47.3 · 77.6 (0.14 / 0.29) |

### Fit before 2026-10-27 - error (bias)

Mean absolute log error of each slice and its median residual (actual − predicted, log; + = slower than predicted).

| slice | n | v1 | v2 | v2 − sizes | v2 − knowers | v2 − puzzle | v2 − window_levels | v2 − calibration | shipped | shipped − sizes | shipped − window_levels | shipped + puzzle |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| all | 4800 | 0.1322 (+0.016) | 0.1262 (+0.014) | 0.1298 (+0.015) | 0.1267 (+0.017) | 0.1279 (+0.010) | 0.1262 (+0.014) | 0.1262 (+0.014) | 0.1288 (+0.013) | 0.1322 (+0.016) | 0.1288 (+0.013) | 0.1267 (+0.017) |
| first tries | 2741 | 0.1488 (+0.013) | 0.1385 (+0.009) | 0.1452 (+0.014) | 0.1385 (+0.010) | 0.1424 (+0.005) | 0.1385 (+0.009) | 0.1385 (+0.009) | 0.1424 (+0.006) | 0.1488 (+0.013) | 0.1424 (+0.006) | 0.1385 (+0.010) |
| first: size 2 | 1894 | 0.1259 (-0.001) | 0.1220 (-0.001) | 0.1236 (-0.002) | 0.1222 (-0.001) | 0.1245 (-0.005) | 0.1220 (-0.001) | 0.1220 (-0.001) | 0.1247 (-0.001) | 0.1259 (-0.001) | 0.1247 (-0.001) | 0.1222 (-0.001) |
| first: size 3 | 99 | 0.1974 (+0.003) | 0.1912 (+0.017) | 0.1907 (+0.007) | 0.1928 (+0.017) | 0.1963 (+0.010) | 0.1912 (+0.017) | 0.1912 (+0.017) | 0.1980 (+0.005) | 0.1974 (+0.003) | 0.1980 (+0.005) | 0.1928 (+0.017) |
| first: size 4 | 521 | 0.1726 (+0.021) | 0.1621 (+0.041) | 0.1602 (+0.032) | 0.1613 (+0.041) | 0.1736 (+0.027) | 0.1621 (+0.041) | 0.1621 (+0.041) | 0.1732 (+0.027) | 0.1726 (+0.021) | 0.1732 (+0.027) | 0.1613 (+0.041) |
| first: size 5 | 70 | 0.2335 (+0.140) | 0.1922 (+0.066) | 0.2444 (+0.179) | 0.1912 (+0.053) | 0.1886 (+0.041) | 0.1922 (+0.066) | 0.1922 (+0.066) | 0.1877 (+0.044) | 0.2335 (+0.140) | 0.1877 (+0.044) | 0.1912 (+0.053) |
| first: size 6+ | 157 | 0.2773 (+0.194) | 0.2022 (+0.051) | 0.2838 (+0.221) | 0.2020 (+0.049) | 0.1996 (+0.020) | 0.2022 (+0.051) | 0.2022 (+0.051) | 0.1993 (+0.016) | 0.2773 (+0.194) | 0.1993 (+0.016) | 0.2020 (+0.049) |
| first: experience 0 | 532 | 0.2205 (+0.034) | 0.1981 (+0.023) | 0.2137 (+0.041) | 0.1977 (+0.020) | 0.2062 (+0.017) | 0.1981 (+0.023) | 0.1981 (+0.023) | 0.2061 (+0.016) | 0.2205 (+0.034) | 0.2061 (+0.016) | 0.1977 (+0.020) |
| first: experience 1-2 | 399 | 0.1700 (+0.029) | 0.1551 (+0.021) | 0.1671 (+0.030) | 0.1553 (+0.019) | 0.1571 (+0.026) | 0.1551 (+0.021) | 0.1551 (+0.021) | 0.1570 (+0.025) | 0.1700 (+0.029) | 0.1570 (+0.025) | 0.1553 (+0.019) |
| first: experience 10+ | 1216 | 0.1137 (-0.001) | 0.1094 (-0.004) | 0.1106 (-0.005) | 0.1097 (-0.000) | 0.1127 (-0.008) | 0.1094 (-0.004) | 0.1094 (-0.004) | 0.1129 (-0.003) | 0.1137 (-0.001) | 0.1129 (-0.003) | 0.1097 (-0.000) |
| first: experience 3-9 | 594 | 0.1422 (+0.024) | 0.1335 (+0.021) | 0.1401 (+0.031) | 0.1332 (+0.019) | 0.1361 (+0.015) | 0.1335 (+0.021) | 0.1335 (+0.021) | 0.1361 (+0.013) | 0.1422 (+0.024) | 0.1361 (+0.013) | 0.1332 (+0.019) |
| first: unknown members 0 | 1227 | 0.1276 (+0.013) | 0.1170 (+0.008) | 0.1246 (+0.013) | 0.1174 (+0.008) | 0.1201 (+0.003) | 0.1170 (+0.008) | 0.1170 (+0.008) | 0.1205 (+0.004) | 0.1276 (+0.013) | 0.1205 (+0.004) | 0.1174 (+0.008) |
| first: unknown members 1 | 1086 | 0.1433 (+0.003) | 0.1383 (+0.004) | 0.1409 (+0.004) | 0.1379 (+0.004) | 0.1412 (-0.001) | 0.1383 (+0.004) | 0.1383 (+0.004) | 0.1411 (+0.003) | 0.1433 (+0.003) | 0.1411 (+0.003) | 0.1379 (+0.004) |
| first: unknown members 2+ | 428 | 0.2236 (+0.039) | 0.2006 (+0.042) | 0.2153 (+0.055) | 0.2006 (+0.045) | 0.2090 (+0.019) | 0.2006 (+0.042) | 0.2006 (+0.042) | 0.2090 (+0.020) | 0.2236 (+0.039) | 0.2090 (+0.020) | 0.2006 (+0.045) |
| first: knowers all | 1 | 0.0574 (-0.057) | 0.0176 (-0.018) | 0.0184 (-0.018) | 0.0681 (-0.068) | 0.0004 (-0.000) | 0.0176 (-0.018) | 0.0176 (-0.018) | 0.0535 (-0.053) | 0.0574 (-0.057) | 0.0535 (-0.053) | 0.0681 (-0.068) |
| first: knowers none | 2726 | 0.1488 (+0.014) | 0.1385 (+0.009) | 0.1453 (+0.014) | 0.1385 (+0.011) | 0.1424 (+0.005) | 0.1385 (+0.009) | 0.1385 (+0.009) | 0.1425 (+0.006) | 0.1488 (+0.014) | 0.1425 (+0.006) | 0.1385 (+0.011) |
| first: knowers some | 14 | 0.1487 (-0.068) | 0.1379 (-0.002) | 0.1403 (-0.005) | 0.1453 (-0.047) | 0.1489 (-0.017) | 0.1379 (-0.002) | 0.1379 (-0.002) | 0.1456 (-0.068) | 0.1487 (-0.068) | 0.1456 (-0.068) | 0.1453 (-0.047) |
| first: difficulty image | 167 | 0.2080 (-0.014) | 0.1930 (+0.001) | 0.1929 (-0.001) | 0.1939 (-0.001) | 0.2070 (-0.013) | 0.1930 (+0.001) | 0.1930 (+0.001) | 0.2080 (-0.016) | 0.2080 (-0.014) | 0.2080 (-0.016) | 0.1939 (-0.001) |
| first: difficulty none | 452 | 0.2459 (+0.066) | 0.2191 (+0.065) | 0.2380 (+0.080) | 0.2190 (+0.063) | 0.2263 (+0.057) | 0.2191 (+0.065) | 0.2191 (+0.065) | 0.2264 (+0.052) | 0.2459 (+0.066) | 0.2264 (+0.052) | 0.2190 (+0.063) |
| first: difficulty shrunk | 564 | 0.1518 (+0.021) | 0.1403 (+0.017) | 0.1480 (+0.033) | 0.1407 (+0.020) | 0.1445 (-0.002) | 0.1403 (+0.017) | 0.1403 (+0.017) | 0.1449 (-0.002) | 0.1518 (+0.021) | 0.1449 (-0.002) | 0.1407 (+0.020) |
| first: difficulty solves | 1558 | 0.1132 (+0.002) | 0.1086 (+0.001) | 0.1122 (-0.001) | 0.1084 (+0.001) | 0.1103 (-0.002) | 0.1086 (+0.001) | 0.1086 (+0.001) | 0.1102 (+0.003) | 0.1132 (+0.002) | 0.1102 (+0.003) | 0.1084 (+0.001) |
| first: event no | 1913 | 0.1373 (+0.014) | 0.1332 (+0.008) | 0.1344 (+0.007) | 0.1333 (+0.012) | 0.1362 (+0.012) | 0.1332 (+0.008) | 0.1332 (+0.008) | 0.1362 (+0.015) | 0.1373 (+0.014) | 0.1362 (+0.015) | 0.1333 (+0.012) |
| first: event yes | 828 | 0.1752 (+0.013) | 0.1506 (+0.010) | 0.1702 (+0.028) | 0.1504 (+0.007) | 0.1566 (-0.014) | 0.1506 (+0.010) | 0.1506 (+0.010) | 0.1569 (-0.016) | 0.1752 (+0.013) | 0.1569 (-0.016) | 0.1504 (+0.007) |
| repeats | 2059 | 0.1102 (+0.019) | 0.1098 (+0.017) | 0.1093 (+0.017) | 0.1111 (+0.024) | 0.1087 (+0.015) | 0.1098 (+0.017) | 0.1098 (+0.017) | 0.1105 (+0.019) | 0.1102 (+0.019) | 0.1105 (+0.019) | 0.1111 (+0.024) |
| repeats: size 2 | 1737 | 0.1036 (+0.018) | 0.1028 (+0.016) | 0.1030 (+0.015) | 0.1044 (+0.023) | 0.1016 (+0.012) | 0.1028 (+0.016) | 0.1028 (+0.016) | 0.1035 (+0.018) | 0.1036 (+0.018) | 0.1035 (+0.018) | 0.1044 (+0.023) |
| repeats: size 3 | 84 | 0.1558 (+0.038) | 0.1565 (+0.030) | 0.1570 (+0.028) | 0.1629 (+0.040) | 0.1514 (+0.042) | 0.1565 (+0.030) | 0.1565 (+0.030) | 0.1569 (+0.046) | 0.1558 (+0.038) | 0.1569 (+0.046) | 0.1629 (+0.040) |
| repeats: size 4 | 213 | 0.1303 (+0.013) | 0.1292 (+0.034) | 0.1264 (+0.030) | 0.1270 (+0.036) | 0.1321 (+0.016) | 0.1292 (+0.034) | 0.1292 (+0.034) | 0.1318 (+0.015) | 0.1303 (+0.013) | 0.1318 (+0.015) | 0.1270 (+0.036) |
| repeats: size 5 | 18 | 0.1929 (+0.074) | 0.2199 (+0.088) | 0.1839 (+0.058) | 0.2212 (+0.085) | 0.2145 (+0.105) | 0.2199 (+0.088) | 0.2199 (+0.088) | 0.2170 (+0.090) | 0.1929 (+0.074) | 0.2170 (+0.090) | 0.2212 (+0.085) |
| repeats: size 6+ | 7 | 0.3810 (+0.292) | 0.4003 (+0.492) | 0.3976 (+0.335) | 0.3909 (+0.463) | 0.3744 (+0.454) | 0.4003 (+0.492) | 0.4003 (+0.492) | 0.3761 (+0.428) | 0.3810 (+0.292) | 0.3761 (+0.428) | 0.3909 (+0.463) |
| repeats: experience 0 | 275 | 0.1628 (+0.032) | 0.1590 (+0.043) | 0.1580 (+0.038) | 0.1628 (+0.056) | 0.1614 (+0.040) | 0.1590 (+0.043) | 0.1590 (+0.043) | 0.1652 (+0.037) | 0.1628 (+0.032) | 0.1652 (+0.037) | 0.1628 (+0.056) |
| repeats: experience 1-2 | 274 | 0.1216 (+0.046) | 0.1214 (+0.041) | 0.1201 (+0.039) | 0.1205 (+0.055) | 0.1220 (+0.039) | 0.1214 (+0.041) | 0.1214 (+0.041) | 0.1221 (+0.047) | 0.1216 (+0.046) | 0.1221 (+0.047) | 0.1205 (+0.055) |
| repeats: experience 10+ | 1125 | 0.0939 (+0.016) | 0.0944 (+0.010) | 0.0949 (+0.011) | 0.0951 (+0.017) | 0.0923 (+0.008) | 0.0944 (+0.010) | 0.0944 (+0.010) | 0.0936 (+0.015) | 0.0939 (+0.016) | 0.0936 (+0.015) | 0.0951 (+0.017) |
| repeats: experience 3-9 | 385 | 0.1119 (+0.008) | 0.1111 (+0.019) | 0.1090 (+0.018) | 0.1144 (+0.026) | 0.1096 (+0.004) | 0.1111 (+0.019) | 0.1111 (+0.019) | 0.1129 (+0.007) | 0.1119 (+0.008) | 0.1129 (+0.007) | 0.1144 (+0.026) |
| repeats: unknown members 0 | 1063 | 0.0949 (+0.020) | 0.0934 (+0.016) | 0.0934 (+0.016) | 0.0950 (+0.025) | 0.0918 (+0.012) | 0.0934 (+0.016) | 0.0934 (+0.016) | 0.0947 (+0.020) | 0.0949 (+0.020) | 0.0947 (+0.020) | 0.0950 (+0.025) |
| repeats: unknown members 1 | 843 | 0.1203 (+0.019) | 0.1208 (+0.022) | 0.1201 (+0.020) | 0.1218 (+0.024) | 0.1202 (+0.017) | 0.1208 (+0.022) | 0.1208 (+0.022) | 0.1209 (+0.021) | 0.1203 (+0.019) | 0.1209 (+0.021) | 0.1218 (+0.024) |
| repeats: unknown members 2+ | 153 | 0.1607 (+0.008) | 0.1624 (+0.016) | 0.1601 (+0.018) | 0.1637 (+0.011) | 0.1631 (+0.015) | 0.1624 (+0.016) | 0.1624 (+0.016) | 0.1640 (+0.013) | 0.1607 (+0.008) | 0.1640 (+0.013) | 0.1637 (+0.011) |
| repeats: knowers all | 606 | 0.0894 (-0.013) | 0.0913 (+0.018) | 0.0908 (+0.019) | 0.0884 (-0.004) | 0.0905 (+0.016) | 0.0913 (+0.018) | 0.0913 (+0.018) | 0.0895 (-0.012) | 0.0894 (-0.013) | 0.0895 (-0.012) | 0.0884 (-0.004) |
| repeats: knowers none | 364 | 0.1463 (+0.045) | 0.1447 (+0.002) | 0.1447 (+0.001) | 0.1476 (+0.042) | 0.1427 (+0.001) | 0.1447 (+0.002) | 0.1447 (+0.002) | 0.1466 (+0.044) | 0.1463 (+0.045) | 0.1466 (+0.044) | 0.1476 (+0.042) |
| repeats: knowers some | 1089 | 0.1097 (+0.029) | 0.1083 (+0.022) | 0.1078 (+0.021) | 0.1115 (+0.038) | 0.1075 (+0.016) | 0.1083 (+0.022) | 0.1083 (+0.022) | 0.1102 (+0.030) | 0.1097 (+0.029) | 0.1102 (+0.030) | 0.1115 (+0.038) |
| repeats: difficulty image | 36 | 0.1648 (+0.030) | 0.1608 (+0.007) | 0.1593 (-0.002) | 0.1625 (+0.015) | 0.1700 (+0.025) | 0.1608 (+0.007) | 0.1608 (+0.007) | 0.1710 (+0.031) | 0.1648 (+0.030) | 0.1710 (+0.031) | 0.1625 (+0.015) |
| repeats: difficulty none | 41 | 0.2658 (+0.137) | 0.2530 (+0.139) | 0.2530 (+0.137) | 0.2542 (+0.110) | 0.2577 (+0.139) | 0.2530 (+0.139) | 0.2530 (+0.139) | 0.2597 (+0.110) | 0.2658 (+0.137) | 0.2597 (+0.110) | 0.2542 (+0.110) |
| repeats: difficulty shrunk | 150 | 0.1385 (+0.039) | 0.1382 (+0.038) | 0.1371 (+0.030) | 0.1418 (+0.040) | 0.1363 (+0.031) | 0.1382 (+0.038) | 0.1382 (+0.038) | 0.1402 (+0.042) | 0.1385 (+0.039) | 0.1402 (+0.042) | 0.1418 (+0.040) |
| repeats: difficulty solves | 1832 | 0.1033 (+0.017) | 0.1032 (+0.017) | 0.1028 (+0.016) | 0.1044 (+0.024) | 0.1019 (+0.013) | 0.1032 (+0.017) | 0.1032 (+0.017) | 0.1036 (+0.017) | 0.1033 (+0.017) | 0.1036 (+0.017) | 0.1044 (+0.024) |
| repeats: event no | 1936 | 0.1084 (+0.019) | 0.1077 (+0.017) | 0.1076 (+0.018) | 0.1093 (+0.024) | 0.1069 (+0.014) | 0.1077 (+0.017) | 0.1077 (+0.017) | 0.1087 (+0.019) | 0.1084 (+0.019) | 0.1087 (+0.019) | 0.1093 (+0.024) |
| repeats: event yes | 123 | 0.1389 (+0.032) | 0.1421 (+0.027) | 0.1360 (+0.009) | 0.1396 (+0.043) | 0.1379 (+0.026) | 0.1421 (+0.027) | 0.1421 (+0.027) | 0.1394 (+0.032) | 0.1389 (+0.032) | 0.1394 (+0.032) | 0.1396 (+0.043) |
| repeats: own earlier time no | 1690 | 0.1133 (+0.021) | 0.1128 (+0.019) | 0.1122 (+0.018) | 0.1144 (+0.029) | 0.1115 (+0.015) | 0.1128 (+0.019) | 0.1128 (+0.019) | 0.1137 (+0.021) | 0.1133 (+0.021) | 0.1137 (+0.021) | 0.1144 (+0.029) |
| repeats: own earlier time yes | 369 | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) | 0.0959 (+0.015) |

### Fit before 2026-10-27 - windows

Share inside the 50 % · 80 % window (%), and the windows' mean widths (log, 50 % / 80 %). **Bold** = n ≥ 200 outside 47-53 % / 77-83 %.

| slice | n | v1 | v2 | v2 − window_levels | v2 − calibration | shipped | shipped − window_levels | shipped + puzzle |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| all | 4800 | **47.6 · 77.0 (0.19 / 0.41)** | **48.8 · 76.7 (0.18 / 0.38)** | **48.8 · 76.4 (0.18 / 0.38)** | 48.3 · 77.1 (0.18 / 0.39) | 48.8 · 78.3 (0.19 / 0.41) | 48.1 · 77.6 (0.19 / 0.41) | 48.4 · 77.3 (0.18 / 0.40) |
| first tries | 2741 | **46.3 · 75.3 (0.21 / 0.45)** | **48.3 · 75.8 (0.20 / 0.43)** | **48.8 · 75.9 (0.20 / 0.42)** | **47.8 · 76.1 (0.19 / 0.42)** | 48.5 · 77.3 (0.21 / 0.45) | **47.4 · 76.5 (0.21 / 0.45)** | **47.9 · 76.0 (0.19 / 0.42)** |
| first: size 2 | 1894 | 47.5 · 77.4 (0.19 / 0.41) | 48.9 · 77.1 (0.18 / 0.38) | 49.1 · 77.2 (0.18 / 0.39) | 48.2 · 77.2 (0.18 / 0.39) | 48.3 · 77.6 (0.19 / 0.41) | 48.3 · 77.6 (0.19 / 0.42) | 48.5 · 77.2 (0.18 / 0.40) |
| first: size 3 | 99 | 47.5 · 75.8 (0.29 / 0.65) | 48.5 · 75.8 (0.32 / 0.66) | 48.5 · 75.8 (0.32 / 0.63) | 46.5 · 72.7 (0.27 / 0.65) | 46.5 · 77.8 (0.28 / 0.65) | 46.5 · 75.8 (0.29 / 0.65) | 46.5 · 71.7 (0.26 / 0.62) |
| first: size 4 | 521 | **48.6 · 75.4 (0.27 / 0.61)** | **50.5 · 73.5 (0.24 / 0.54)** | **51.2 · 73.3 (0.25 / 0.54)** | **48.4 · 73.3 (0.23 / 0.54)** | **48.0 · 75.4 (0.27 / 0.60)** | **48.0 · 75.6 (0.27 / 0.61)** | **48.2 · 72.9 (0.23 / 0.54)** |
| first: size 5 | 70 | 35.7 · 67.1 (0.29 / 0.65) | 38.6 · 75.7 (0.30 / 0.69) | 40.0 · 75.7 (0.30 / 0.68) | 47.1 · 78.6 (0.33 / 0.79) | 57.1 · 81.4 (0.37 / 0.87) | 42.9 · 75.7 (0.28 / 0.63) | 44.3 · 78.6 (0.31 / 0.75) |
| first: size 6+ | 157 | 28.7 · 52.9 (0.30 / 0.67) | 38.2 · 68.2 (0.28 / 0.69) | 41.4 · 68.8 (0.29 / 0.69) | 42.7 · 73.9 (0.35 / 0.84) | 51.0 · 77.7 (0.39 / 0.93) | 37.6 · 67.5 (0.29 / 0.66) | 42.0 · 72.0 (0.33 / 0.79) |
| first: experience 0 | 532 | **45.1 · 72.4 (0.31 / 0.71)** | **50.6 · 73.9 (0.32 / 0.71)** | **51.1 · 72.7 (0.32 / 0.68)** | **48.1 · 73.3 (0.29 / 0.68)** | **47.4 · 75.2 (0.33 / 0.76)** | **46.4 · 74.2 (0.31 / 0.70)** | **48.5 · 73.3 (0.28 / 0.67)** |
| first: experience 1-2 | 399 | **43.4 · 72.2 (0.21 / 0.46)** | **41.9 · 72.7 (0.21 / 0.43)** | **41.9 · 72.4 (0.21 / 0.43)** | **41.6 · 72.9 (0.20 / 0.45)** | **46.9 · 77.4 (0.21 / 0.46)** | **44.6 · 75.7 (0.21 / 0.45)** | **41.3 · 72.9 (0.20 / 0.45)** |
| first: experience 10+ | 1216 | 48.7 · 77.9 (0.18 / 0.39) | 49.3 · 77.6 (0.18 / 0.38) | 49.5 · 78.0 (0.18 / 0.38) | 49.3 · 77.4 (0.18 / 0.39) | 49.0 · 77.7 (0.18 / 0.39) | 49.2 · 78.0 (0.18 / 0.39) | 49.8 · 77.5 (0.18 / 0.40) |
| first: experience 3-9 | 594 | **44.4 · 74.8 (0.20 / 0.42)** | **48.8 · 75.9 (0.20 / 0.41)** | **50.0 · 76.8 (0.20 / 0.42)** | 48.8 · 78.3 (0.19 / 0.42) | 49.7 · 78.1 (0.21 / 0.44) | **46.5 · 76.3 (0.20 / 0.42)** | 48.0 · 77.1 (0.19 / 0.42) |
| first: unknown members 0 | 1227 | **46.3 · 75.0 (0.18 / 0.38)** | **48.4 · 75.7 (0.18 / 0.34)** | **48.2 · 75.6 (0.18 / 0.35)** | **46.9 · 75.0 (0.16 / 0.34)** | 49.0 · 77.0 (0.18 / 0.37) | **47.7 · 76.8 (0.18 / 0.38)** | **47.4 · 75.0 (0.17 / 0.35)** |
| first: unknown members 1 | 1086 | 47.2 · 77.3 (0.21 / 0.45) | **48.8 · 76.8 (0.20 / 0.43)** | **49.6 · 77.0 (0.20 / 0.43)** | 48.7 · 77.8 (0.20 / 0.45) | 47.9 · 78.0 (0.21 / 0.45) | 47.9 · 77.5 (0.21 / 0.45) | 48.2 · 77.4 (0.20 / 0.45) |
| first: unknown members 2+ | 428 | **43.9 · 71.0 (0.31 / 0.71)** | **47.0 · 73.6 (0.30 / 0.69)** | **48.4 · 73.8 (0.31 / 0.69)** | **48.4 · 75.2 (0.33 / 0.79)** | **48.8 · 76.2 (0.36 / 0.84)** | **45.3 · 73.4 (0.31 / 0.70)** | **48.4 · 75.0 (0.32 / 0.77)** |
| first: knowers all | 1 | 100.0 · 100.0 (0.15 / 0.33) | 100.0 · 100.0 (0.16 / 0.34) | 100.0 · 100.0 (0.15 / 0.33) | 100.0 · 100.0 (0.16 / 0.36) | 100.0 · 100.0 (0.15 / 0.32) | 100.0 · 100.0 (0.15 / 0.33) | 100.0 · 100.0 (0.16 / 0.33) |
| first: knowers none | 2726 | **46.3 · 75.3 (0.21 / 0.45)** | **48.4 · 75.8 (0.20 / 0.43)** | **48.9 · 75.9 (0.20 / 0.42)** | **47.9 · 76.2 (0.19 / 0.42)** | 48.5 · 77.3 (0.21 / 0.45) | **47.4 · 76.5 (0.21 / 0.45)** | **47.9 · 76.0 (0.19 / 0.42)** |
| first: knowers some | 14 | 42.9 · 78.6 (0.19 / 0.42) | 35.7 · 71.4 (0.19 / 0.41) | 35.7 · 64.3 (0.19 / 0.42) | 35.7 · 71.4 (0.19 / 0.41) | 42.9 · 78.6 (0.20 / 0.42) | 42.9 · 78.6 (0.19 / 0.42) | 42.9 · 71.4 (0.19 / 0.41) |
| first: difficulty image | 167 | 41.9 · 70.1 (0.27 / 0.60) | 41.9 · 71.3 (0.28 / 0.59) | 43.7 · 71.3 (0.29 / 0.60) | 38.9 · 67.1 (0.24 / 0.56) | 40.7 · 71.3 (0.27 / 0.61) | 39.5 · 70.1 (0.27 / 0.61) | 39.5 · 66.5 (0.25 / 0.57) |
| first: difficulty none | 452 | **33.2 · 58.2 (0.27 / 0.60)** | **35.6 · 60.0 (0.24 / 0.53)** | **37.2 · 59.7 (0.25 / 0.53)** | **35.2 · 60.6 (0.24 / 0.55)** | **38.9 · 64.4 (0.27 / 0.62)** | **37.0 · 61.7 (0.27 / 0.60)** | **35.8 · 60.8 (0.24 / 0.55)** |
| first: difficulty shrunk | 564 | 49.1 · 80.1 (0.23 / 0.52) | 48.9 · 80.5 (0.21 / 0.51) | 50.2 · 80.1 (0.21 / 0.49) | 50.7 · 80.3 (0.22 / 0.51) | 52.5 · 82.1 (0.25 / 0.56) | 49.3 · 81.0 (0.24 / 0.52) | 50.3 · 79.8 (0.21 / 0.49) |
| first: difficulty solves | 1558 | 49.5 · 79.1 (0.18 / 0.39) | 52.5 · 79.2 (0.18 / 0.38) | 52.2 · 79.5 (0.18 / 0.38) | 51.4 · 80.1 (0.18 / 0.39) | 50.7 · 79.9 (0.18 / 0.39) | 50.6 · 79.9 (0.18 / 0.39) | 51.4 · 80.0 (0.18 / 0.40) |
| first: event no | 1913 | 48.2 · 77.3 (0.20 / 0.42) | **49.6 · 76.3 (0.20 / 0.40)** | **49.4 · 76.3 (0.20 / 0.41)** | **48.4 · 75.9 (0.19 / 0.41)** | 48.8 · 77.7 (0.19 / 0.41) | 48.7 · 77.4 (0.20 / 0.42) | **48.5 · 75.7 (0.19 / 0.41)** |
| first: event yes | 828 | **41.9 · 70.8 (0.23 / 0.50)** | **45.4 · 74.6 (0.22 / 0.48)** | **47.6 · 75.0 (0.23 / 0.47)** | **46.5 · 76.7 (0.22 / 0.51)** | **47.9 · 76.2 (0.24 / 0.55)** | **44.3 · 74.5 (0.22 / 0.49)** | **46.5 · 76.6 (0.22 / 0.50)** |
| repeats | 2059 | 49.4 · 79.2 (0.17 / 0.38) | 49.5 · 78.0 (0.16 / 0.35) | 48.8 · 77.0 (0.16 / 0.36) | 48.9 · 78.5 (0.17 / 0.36) | 49.2 · 79.7 (0.17 / 0.37) | 49.1 · 79.1 (0.17 / 0.37) | 49.0 · 79.1 (0.17 / 0.36) |
| repeats: size 2 | 1737 | 49.2 · 79.2 (0.16 / 0.34) | 49.9 · 78.2 (0.16 / 0.34) | 48.8 · 77.4 (0.16 / 0.36) | 49.0 · 78.6 (0.17 / 0.35) | 49.4 · 79.8 (0.17 / 0.36) | 49.2 · 79.2 (0.16 / 0.34) | 49.2 · 79.3 (0.17 / 0.36) |
| repeats: size 3 | 84 | 54.8 · 81.0 (0.25 / 0.56) | 46.4 · 82.1 (0.25 / 0.55) | 48.8 · 81.0 (0.24 / 0.55) | 47.6 · 81.0 (0.25 / 0.56) | 52.4 · 81.0 (0.25 / 0.57) | 53.6 · 81.0 (0.25 / 0.56) | 41.7 · 78.6 (0.25 / 0.56) |
| repeats: size 4 | 213 | 50.7 · 80.3 (0.22 / 0.49) | **47.4 · 76.5 (0.18 / 0.42)** | **48.8 · 75.1 (0.19 / 0.43)** | 47.4 · 78.9 (0.19 / 0.43) | 47.4 · 79.8 (0.20 / 0.45) | 47.9 · 80.3 (0.21 / 0.47) | 50.7 · 79.8 (0.19 / 0.41) |
| repeats: size 5 | 18 | 50.0 · 77.8 (0.21 / 0.46) | 55.6 · 66.7 (0.21 / 0.49) | 55.6 · 66.7 (0.21 / 0.50) | 66.7 · 66.7 (0.26 / 0.56) | 50.0 · 77.8 (0.28 / 0.62) | 44.4 · 66.7 (0.20 / 0.45) | 50.0 · 72.2 (0.24 / 0.54) |
| repeats: size 6+ | 7 | 14.3 · 28.6 (0.16 / 0.35) | 28.6 · 28.6 (0.17 / 0.35) | 28.6 · 28.6 (0.18 / 0.35) | 28.6 · 28.6 (0.22 / 0.46) | 28.6 · 28.6 (0.21 / 0.45) | 28.6 · 28.6 (0.16 / 0.34) | 28.6 · 28.6 (0.18 / 0.41) |
| repeats: experience 0 | 275 | 50.5 · 78.5 (0.28 / 0.63) | 48.0 · 81.1 (0.27 / 0.62) | 49.1 · 79.6 (0.26 / 0.62) | 50.5 · 82.5 (0.28 / 0.63) | 48.7 · 78.5 (0.28 / 0.63) | 49.1 · 78.2 (0.28 / 0.63) | 49.1 · 82.2 (0.29 / 0.65) |
| repeats: experience 1-2 | 274 | 51.1 · 80.3 (0.20 / 0.45) | **45.6 · 75.2 (0.18 / 0.40)** | **46.7 · 73.7 (0.17 / 0.41)** | 48.9 · 78.8 (0.21 / 0.47) | 48.9 · 79.9 (0.20 / 0.45) | 49.3 · 80.7 (0.20 / 0.45) | 50.7 · 80.7 (0.21 / 0.48) |
| repeats: experience 10+ | 1125 | 48.4 · 80.1 (0.15 / 0.33) | 50.3 · 78.3 (0.15 / 0.32) | 48.4 · 77.5 (0.15 / 0.31) | 48.3 · 78.2 (0.14 / 0.31) | 48.6 · 80.7 (0.15 / 0.33) | 48.5 · 79.7 (0.15 / 0.32) | 48.5 · 79.2 (0.15 / 0.32) |
| repeats: experience 3-9 | 385 | **50.4 · 76.4 (0.19 / 0.41)** | **50.9 · 76.6 (0.17 / 0.38)** | **51.2 · 76.1 (0.17 / 0.37)** | **49.6 · 76.1 (0.17 / 0.38)** | 51.7 · 77.4 (0.19 / 0.41) | **50.9 · 76.9 (0.19 / 0.41)** | **49.1 · 75.6 (0.17 / 0.38)** |
| repeats: unknown members 0 | 1063 | 50.0 · 79.8 (0.15 / 0.33) | 51.1 · 79.4 (0.15 / 0.32) | 50.0 · 78.4 (0.15 / 0.31) | 48.7 · 78.5 (0.14 / 0.31) | 50.3 · 81.0 (0.15 / 0.33) | 49.8 · 79.9 (0.15 / 0.32) | 50.6 · 80.6 (0.15 / 0.32) |
| repeats: unknown members 1 | 843 | 48.3 · 78.0 (0.19 / 0.41) | **48.0 · 76.2 (0.18 / 0.38)** | **47.3 · 75.4 (0.17 / 0.37)** | 49.1 · 78.0 (0.17 / 0.38) | 47.8 · 78.0 (0.19 / 0.41) | 47.9 · 77.9 (0.19 / 0.41) | 47.7 · 77.3 (0.18 / 0.40) |
| repeats: unknown members 2+ | 153 | 51.6 · 81.7 (0.29 / 0.66) | 46.4 · 77.8 (0.26 / 0.58) | 48.4 · 76.5 (0.26 / 0.59) | 49.0 · 81.0 (0.28 / 0.60) | 49.7 · 79.7 (0.29 / 0.66) | 51.6 · 80.4 (0.29 / 0.66) | 45.1 · 78.4 (0.27 / 0.60) |
| repeats: knowers all | 606 | 49.5 · 79.0 (0.15 / 0.33) | 51.3 · 79.9 (0.15 / 0.32) | 49.5 · 78.5 (0.15 / 0.31) | 48.2 · 79.0 (0.14 / 0.30) | 48.5 · 79.4 (0.15 / 0.33) | 48.5 · 78.5 (0.15 / 0.32) | 51.0 · 79.5 (0.15 / 0.32) |
| repeats: knowers none | 364 | **48.6 · 72.8 (0.20 / 0.43)** | **45.9 · 70.6 (0.18 / 0.41)** | **45.1 · 70.6 (0.19 / 0.44)** | **48.4 · 74.5 (0.19 / 0.41)** | **49.7 · 72.8 (0.19 / 0.42)** | **48.9 · 72.5 (0.19 / 0.43)** | **48.4 · 72.5 (0.18 / 0.40)** |
| repeats: knowers some | 1089 | 49.7 · 81.5 (0.18 / 0.39) | 49.7 · 79.3 (0.17 / 0.35) | 49.7 · 78.3 (0.16 / 0.36) | 49.5 · 79.5 (0.17 / 0.36) | 49.5 · 82.2 (0.17 / 0.37) | 49.6 · 81.6 (0.18 / 0.39) | 48.1 · 81.1 (0.17 / 0.38) |
| repeats: difficulty image | 36 | 47.2 · 66.7 (0.25 / 0.56) | 41.7 · 69.4 (0.26 / 0.55) | 38.9 · 69.4 (0.25 / 0.57) | 38.9 · 66.7 (0.25 / 0.56) | 44.4 · 63.9 (0.25 / 0.56) | 44.4 · 63.9 (0.25 / 0.57) | 38.9 · 66.7 (0.24 / 0.54) |
| repeats: difficulty none | 41 | 31.7 · 68.3 (0.29 / 0.66) | 29.3 · 61.0 (0.26 / 0.59) | 31.7 · 61.0 (0.26 / 0.63) | 36.6 · 65.8 (0.30 / 0.64) | 34.2 · 65.8 (0.30 / 0.68) | 34.2 · 68.3 (0.29 / 0.66) | 34.2 · 65.8 (0.28 / 0.64) |
| repeats: difficulty shrunk | 150 | 54.0 · 78.0 (0.23 / 0.51) | 50.0 · 77.3 (0.21 / 0.50) | 50.0 · 75.3 (0.20 / 0.48) | 50.0 · 78.0 (0.22 / 0.49) | 54.7 · 78.0 (0.24 / 0.53) | 54.7 · 76.7 (0.23 / 0.52) | 50.0 · 76.7 (0.22 / 0.50) |
| repeats: difficulty solves | 1832 | 49.5 · 79.8 (0.16 / 0.34) | 50.0 · 78.5 (0.16 / 0.34) | 49.3 · 77.7 (0.16 / 0.36) | 49.3 · 79.0 (0.17 / 0.35) | 49.2 · 80.5 (0.17 / 0.36) | 49.1 · 79.9 (0.16 / 0.34) | 49.5 · 79.9 (0.17 / 0.36) |
| repeats: event no | 1936 | 49.6 · 79.4 (0.17 / 0.38) | 49.6 · 78.4 (0.16 / 0.35) | 48.9 · 77.4 (0.16 / 0.36) | 49.0 · 78.7 (0.17 / 0.36) | 49.4 · 79.9 (0.17 / 0.37) | 49.4 · 79.4 (0.17 / 0.37) | 49.3 · 79.1 (0.17 / 0.36) |
| repeats: event yes | 123 | 46.3 · 75.6 (0.18 / 0.38) | 47.1 · 70.7 (0.17 / 0.35) | 47.1 · 70.7 (0.17 / 0.35) | 48.0 · 75.6 (0.17 / 0.37) | 46.3 · 76.4 (0.17 / 0.37) | 45.5 · 74.8 (0.17 / 0.38) | 44.7 · 78.9 (0.17 / 0.38) |
| repeats: own earlier time no | 1690 | 50.6 · 80.4 (0.18 / 0.39) | 49.7 · 78.4 (0.17 / 0.35) | 48.8 · 77.1 (0.16 / 0.36) | 49.9 · 79.2 (0.17 / 0.36) | 50.3 · 80.7 (0.17 / 0.37) | 50.3 · 80.3 (0.18 / 0.39) | 50.1 · 80.0 (0.17 / 0.38) |
| repeats: own earlier time yes | 369 | **44.2 · 73.7 (0.14 / 0.29)** | **48.5 · 75.9 (0.15 / 0.32)** | **48.8 · 76.7 (0.15 / 0.31)** | **44.2 · 75.1 (0.14 / 0.30)** | **44.4 · 75.3 (0.14 / 0.30)** | **43.9 · 73.7 (0.14 / 0.29)** | **43.9 · 75.1 (0.14 / 0.30)** |

