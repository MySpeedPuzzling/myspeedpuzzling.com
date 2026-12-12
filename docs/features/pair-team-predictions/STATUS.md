# Pair and team predictions - status

Design and decisions: [`README.md`](./README.md). One PR per step; nothing is visible to players until step 3.

| Step | What | State | PR | Evidence |
|---|---|---|---|---|
| 0 | Decisions + design doc | done 2026-12-11 | direct to main | - |
| 1 | Model v2 + its proof (H1-H5, three time splits) | **merged 2026-12-11** (side-by-side rows only): v2 = v1 + H1 + H5 window levels; H2, H3, H5 recalibration killed, H4 killed on cost | #759 | [evaluation.md](./evaluation.md) |
| 2 | Forward path (state sums, one-statement list query, parity) - no caller | in review: `GroupLineUpEstimateSource` + `estimatesForLineUps()`, one calculator (`predictRow()`), state written by the daily job | #765 (draft) | puzzle-intelligence README "the forward path": 3,826 probes on a dev copy, \|Δ ln\| median 0 / p95 6.6e-11 / max 5.5e-3 (2 above 1e-6, both the stored puzzle difficulty differing from the replay's timeline), rough never differs, the same with H3 on (2,493 probes with a puzzle offset); 50 puzzles 3.7 ms, 8 line-ups × 1 puzzle 4.4 ms median |
| 3 | Write on add (frozen) + recap card "next try together" - first visible | waiting for 2 | - | - |
| 4 | Puzzle page card, chooser (web / iOS / Android), estimate sheet | built against the contract, merges after 2 | #760 (draft) | README "As built: steps 4-5" |
| 5 | Lists "Estimates for", Picker "Who's solving?", marketplace | with 4 (same PR) | #760 (draft) | same |
| 6 | Insights synergy (baseline = rule part, synergy = s), methodology, membership benefits, docs, rule file | waiting for 3 | - | - |
| 7 | Production: v2 fit + rows by hand (1G, `SENTRY_DSN=`), lily cron, forward vs next-day live check | after 2 / 3 | - | - |

## Before step 3 (blocking)

- [x] Readers audited 2026-12-11: every reader already keeps group rows out; the solo columns' model versions would be
      misread → the shown group prediction gets its own frozen predictor `group_shown` (README "Storage…").
- [ ] Every reader of `puzzle_solving_time.predictable` / `predicted_*` / `prediction_model_version` filters solo or
      handles pairs/teams (time verification queue, calibration + evaluation commands, backfill cron, edit
      invalidation, profile prediction sort, API, `GetPredictionBasis`); group model versions must not collide with
      solo ones.
- [ ] The add path: the pair/team prediction in its own savepoint, never able to lose a time; statement-count tests
      updated; a pair add tried in a real browser (photo, 422, resend) before merging.
- [x] Production cron state on lily for `fit-group-prediction-model` checked (docs/TODO.md still lists it as pending,
      production has 84,207 `group` rows).

## Gate verdict after step 1 (2026-12-11)

- **Error bar: passed** for the shipped v2 (first-try error better on all three splits; 0.1498 → 0.1416 on the same
  2,670 first tries as v1's stored live rows). v2 rows run side by side from the deploy of #759.
- **Window bar: not met** (5 / 6 / 8 slices outside it, v1 8 / 12 / 14). Merged anyway because nothing is shown; it
  **blocks showing** (steps 3-4) until:
  - the worst slice - first tries of a puzzle **without any difficulty** (35-39 % / 61-64 % inside) - is shown as
    rough with no "likely" range (or a range widened for that slice), never as a normal window; **done in #760**:
    `GroupRowPrediction::shownAsRough()` = the model's flag or a puzzle without any difficulty (unless the own earlier
    time carries it) - the forward path and the frozen shown prediction (step 3) read it, the replay rows keep the
    model's flag;
  - v2's live rows (not chosen on the three splits) confirm the windows before any hit rate is quoted on the
    methodology page.
- **H3 (puzzle offset) default: stays killed** as the pre-registered bar says. Its gain (first tries −2.7 to −4.2 %)
  is re-tested honestly as a forward candidate (H3' = the offset on first tries only, repeats untouched, slices with
  n ≥ 200), judged on live rows after launch - Jan may overrule (one constant, `KILLED_PARTS`).

## Production log

- 2026-12-11 22:55 (Prague): #759 deployed; `fit-group-prediction-model` run by hand (same command as the cron,
  `SENTRY_DSN=`): v2 fit + first fill - 84,271 v2 rows (68,242 predictable), v1 rows untouched (6,419 live, 77,852
  reconstructed). 35 s, resident peak 393 MB (container limit 512 MB). v2 live rows start with the 04:56 run of
  2026-12-12 (results added after this fit).
