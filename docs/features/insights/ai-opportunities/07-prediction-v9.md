# Prediction model v9: what the AI side can add (2026-12-12)

Jan: "identify opportunities to make the prediction model v9 as precise as possible if we can use anything from the AI
- precise predictions for anything and as well pairs and teams". Starting point: v8 shown on production since
2026-12-12 (first tries = candidate v7, repeats = v8 repeat model; pairs/teams = group model v2). Model details:
`docs/features/puzzle-intelligence/README.md`, `.claude/rules/features/insights.md`.

The PHP model stays the one source of predictions (frozen when stored, measured with `evaluate-predictions
--candidate --ablation` on both time splits). The AI repository (`myspeedpuzzling/ai`, lily, internal API only) adds
**inputs and evidence**: better per-puzzle numbers, a residual lab that says which new term is worth adding, window
calibration. Nothing here changes what players see until a candidate beats v8 on the time splits and Jan flips it.

## Where v8 loses precision (from the docs + production, 2026-12-12)

| Slice | v8 error (MAE of ln time) | Share of traffic (last 90 days, timed) |
|---|---|---|
| All first tries | 0.080 | - |
| First tries on a puzzle nobody solved (k = 0) | 0.142 | solo 5.3 %, pairs 4.6 %, **teams 8.0 %** |
| Puzzles with 1-4 earlier solves | between | solo 8.5 %, pairs 8.2 %, **teams 18.7 %** |
| Repeats | 0.067 (weakest: no earlier pace 0.087) | - |
| Pairs/teams, first tries | 0.130-0.142 (live 0.142) | 13 % of timed results |
| Pairs/teams on puzzles with no difficulty yet | windows hit 35-39 / 61-64 %, +5 % slow | mostly new puzzles waiting for their picture |

Cold start is the biggest lever, and **it matters twice as much for teams** (27 % of team results are on puzzles with
fewer than 5 earlier solves - competition puzzles are new).

Measured and set aside: borrowing a solved edition of the same picture. Only 14 of 2,000 sampled puzzles added in
the last 12 months have a near-identical picture (SigLIP cosine ≥ 0.97) with ≥ 10 solves - 0.7 %. Too rare to matter.

## Opportunities, in the recommended order

### O1 - Residual lab: a `predictions` export (enabler, invisible, AI repo)
Export every stored prediction with its outcome: model version, centre, window, k, attempt/gap, pieces, kind
(solo/pair/team), and the actual time - ids only, like the other exports. In the AI repo, a gradient-boosted model on
v8's residuals with every feature we have and the PHP model does not use (picture features, segmentation and colour
statistics, co-ownership factors, catalogue facts, event vs home, time of day/weekday, photo-verified, unboxed, team
size × members' history). Its feature importances and partial dependences say **which new term is worth building**;
each finding becomes a `CandidateFeatures` switch in PHP and is proven there with `--ablation`. Cheap, no risk,
answers "where is the rest of the error" with numbers instead of guesses.

### O2 - A stronger picture difficulty estimate (cold start, solo and teams)
Today: ridge + kernel ridge on SigLIP 2 / DINOv2 + brand × size (estimate 1.2.x/1.3.0), the v7 prior at every k and
the whole prediction at k = 0. The pipeline stores far more than it uses: SigLIP full image and crop, DINOv2,
panoptic segmentation (sky, water, uniform regions), colour palettes (OKLab, vivid/muted), captions and tags, box
text, `cropTrust` and `pixelsPerPiece` (stored, unused). Train a non-linear model (gradient boosting or a small MLP)
on all of them plus brand, size and artist, target = the puzzle's posterior difficulty, on the same time splits.
Also predict each puzzle's **dispersion** (how much players disagree) from the picture: today look-alike traits add
one k = 0 variance term; a per-puzzle predicted dispersion would size the windows. Delivered as estimate generation
1.4 through the existing intake; `ImageEstimateGate` v3 decides per size group whether it may be shown.

### O3 - Pairs and teams
- **Give the group model the picture prior.** It uses the v3 shown difficulty only, so a puzzle without solo solves
  has no difficulty: those results miss their windows (35-39 / 61-64 %) and run 5 % slow. Using v7's posterior D (the
  picture estimate at k = 0) is the direct fix; O2 makes it better still.
- **"Splits well" from the picture.** H3 (a per-puzzle offset for how well a puzzle splits between people) gained
  2.7-4.2 % on first tries but was killed because per-puzzle team data is thin. A picture prior fills exactly that
  gap: puzzles with many distinct regions (segmentation count, colour-region separation) should split better than
  one big sky. Fit the prior in the AI repo on the puzzles that do have team history, then let H3 shrink toward it.
- **H4 offline.** Members' own first-try predictions as the team base were too expensive in PHP (300 ms per member
  per result). The AI repo can compute them in batch from the exports and measure the gain first; build a cheap
  version in PHP only if it pays.
- The open TODO stays on the PHP side: carry v8's skill/forgetting term into the group own-repeat.

### O4 - Learned windows (calibration)
Known misses: 1-2 year repeats hit their 50 % window only 44-45 %, 2 y+ windows are too wide, 150 and 250 pieces
run under target, pair/team puzzles without difficulty miss badly. A quantile model of |residual| (gap, consistency,
size, k, picture dispersion from O2, team size) with conformal calibration per segment, fitted on the time split,
delivered as a per-segment scale table the PHP window reads. Measured by window hits per slice, not MAE.

### O5 - Taste: co-ownership factors next to picture factors
The taste term uses 16 SigLIP PCA factors. The new taste model v0 (AI repo, shadow) learns item factors from who owns,
wishes, solves and borrows what - it beats popularity by 40 % at predicting what players take up next. Test those
factors as extra `x_j` columns in the taste term ("players who are fast on these puzzles are fast on that one").

### O6 - Catalogue hygiene
A wrong piece count shifts the size curve for everybody on that puzzle. Piece-count changes are the least-approved
kind of change request (82 %), and the picture analysis flagged 206 piece mismatches (AI-01). First measure v8's
residuals on the flagged puzzles; if they are off, file them as change proposals (never direct writes).

### O7 - Pictures for new puzzles sooner
New puzzles wait for the nightly Mac run, so the first solvers get the brand prior instead of the picture estimate.
Encoding one picture on lily (SigLIP image tower, CPU, inside `mspai.slice`) is a fraction of a second; a small
lily job could estimate a new puzzle within minutes of its picture. Benchmark the image tower on lily first
(04-servers-and-benchmarks.md measured the text tower: 0.2-0.25 s).

## Not proposed
- A language model computing or adjusting times - the rule: a language model never computes facts.
- A neural model replacing the PHP equation: the current model is interpretable, frozen per prediction and
  already strong (0.080); the AI side feeds it inputs and evidence instead.

## Who does what
- **AI repository (invisible, can run on its own):** O1 export + residual lab, O2 estimate training, the O3
  "splits well" prior and H4 measurement, O4 window table, O5 factors, O6 residual check, O7 benchmark.
- **Prediction model (PHP, the prediction session):** each accepted input becomes a `CandidateFeatures` switch,
  fitted in `CandidateModelFitter`, mirrored in `PredictionReconstructor` / `CandidateCentreSql`, proven with
  `--candidate-off` / `--ablation` on both splits; Jan flips what is shown.
