# Pair and team predictions - status

Design and decisions: [`README.md`](./README.md). One PR per step; nothing is visible to players until step 3.

| Step | What | State | PR | Evidence |
|---|---|---|---|---|
| 0 | Decisions + design doc | done 2026-12-11 | direct to main | - |
| 1 | Model v2 + its proof (H1-H5, three time splits) | in review: v2 = v1 + H1 + H5 window levels; H2, H3, H5 recalibration killed, H4 killed on cost | #759 (draft) | [evaluation.md](./evaluation.md) |
| 2 | Forward path (state sums, one-statement list query, parity) - no caller | in review: `GroupLineUpEstimateSource` + `estimatesForLineUps()`, one calculator (`predictRow()`), state written by the daily job | #765 (draft) | puzzle-intelligence README "the forward path": 3,826 probes on a dev copy, \|Δ ln\| median 0 / p95 6.6e-11 / max 5.5e-3 (2 above 1e-6, both the stored puzzle difficulty differing from the replay's timeline), rough never differs, the same with H3 on (2,493 probes with a puzzle offset); 50 puzzles 3.7 ms, 8 line-ups × 1 puzzle 4.4 ms median |
| 3 | Write on add (frozen) + recap card "next try together" - first visible | waiting for 2 | - | - |
| 4 | Puzzle page card, chooser (web / iOS / Android), estimate sheet | in progress (built against the contract, merges after 2) | - | - |
| 5 | Lists "Estimates for", Picker "Who's solving?", marketplace | in progress with 4 (same PR) | - | - |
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
