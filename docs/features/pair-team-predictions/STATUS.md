# Pair and team predictions - status

Design and decisions: [`README.md`](./README.md). One PR per step; nothing is visible to players until step 3.

| Step | What | State | PR | Evidence |
|---|---|---|---|---|
| 0 | Decisions + design doc | done 2026-12-11 | direct to main | - |
| 1 | Model v2 + its proof (H1-H5, three time splits) | **merged 2026-12-11** (side-by-side rows only): v2 = v1 + H1 + H5 window levels; H2, H3, H5 recalibration killed, H4 killed on cost | #759 | [evaluation.md](./evaluation.md) |
| 2 | Forward path (state sums, one-statement list query, parity) | **merged + deployed 2026-12-12** (#765): `GroupLineUpEstimateSource` + `estimatesForLineUps()`, one calculator (`predictRow()`), state written by the daily job | #765 | puzzle-intelligence README "the forward path"; production parity 2026-12-12 05:10 (`check-group-forward-parity --days=60 --line-ups=400`): 3,789 probes, \|Δ ln\| median 0 / p95 1.1e-10 / max 2.1e-4, 35 above 1e-6 (all member/synergy sums of results added after the 04:56 run), rough never differs |
| 3 | Write on add (frozen) + recap card "next try together" - first visible | **merged + deployed 2026-12-12** (#780, browser-tested on an isolated copy: pair add with a photo, 422 + resend, recap "Right on your pace together" + "Your next try together", rough card): `group_shown` row on add (savepoint, never fails the add), removed on a changed fingerprint (edit + daily sweep), recap card (D6) + API POST | #780 | README "As built (step 3)"; `GroupShownPredictionTest` (frozen = the page's estimate, survives the daily run byte for byte, every fingerprint input, failure / no fit / back-dated), `AddedTimeRecapGroupPredictionTest` |
| 4 | Puzzle page card, chooser (web / iOS / Android), estimate sheet | **merged + deployed 2026-12-12** (#760) - visible to everybody (no flag); rough = `GroupRowPrediction::shownAsRough()` | #760 | README "As built: steps 4-5" |
| 5 | Lists "Estimates for", Picker "Who's solving?", marketplace | **merged + deployed 2026-12-12** with 4 | #760 | same |
| 6 | Insights synergy (baseline = rule part, synergy = s), methodology, membership benefits, docs, rule file | **merged + deployed 2026-12-12** (#791): section 13 "How you do together" from the stored v2 state (one statement, members only, no number below 5 compared results, "early read" below κ), methodology section without hit rates; benefits unchanged (#760 covers it) | see README | README "As built (step 6)"; `LineUpSynergiesTest` (synergy = the forward path's, float for float), canaries |
| 7 | Production: v2 fit + rows by hand, lily cron, forward vs next-day live check | v2 fit + first fill by hand 2026-12-11; cron 04:56 with forward state from 2026-12-12; messenger-consumer `mem_limit` 1g (lily 4f99f8b); forward vs next-day live rows: pending | - | Production log |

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
- 2026-12-12 04:56 (cron, first run with the forward state): 28 s, load 12.9 s, v1 fit 20.2 s, v2 fit 26.1 s, forward
  state 0.3 s (10,936 teams / 3,705 members / 0 puzzles - H3 off), resident peak 365 MB (limit now 1 GB),
  validation_error 0.13307, 86 times written (the first v2 live rows: 31 live + 12 reconstructed per predictor).
- 2026-12-12 ~05:05: #760 deployed - pair/team estimates visible on the puzzle page, the chooser, the lists, the Picker
  and the marketplace. No new Sentry issue in the hour after.
- 2026-12-12 06:24 (Prague): #780 deployed (migration Version20261212023216: rough / basis / results_together /
  fingerprint on `solving_time_prediction`) - pair/team adds solved today/yesterday store a frozen `group_shown` row and
  the recap shows its card. Rough note reworded in the same PR ("not enough data on this line-up or puzzle yet" - a
  puzzle without difficulty is rough too). No new Sentry issue after the deploy.
- 2026-12-12 (Prague, afternoon): #791 deployed - Insights "How you do together" (members) + methodology card
  `#pair-team-estimates` (no hit rates). No new Sentry issue after the deploy.
