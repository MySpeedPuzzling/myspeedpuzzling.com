# Out of the box: vectors of improvement and other ways to predict (research, 2026-12-12)

Jan: "maybe we could even calculate something like vector of likely improveness? … whether the vector or any totally
different approach or technology could be helpful … the most precise puzzle prediction model based on data we have
available - personalized and in general". Follows [08-precise-prediction-research.md](08-precise-prediction-research.md).

## 1. The "vector of likely improvement" - tested

The literal version: every player carries a small vector - **level** (how fast now) and **trend** (how fast they are
getting faster) - and the prediction projects the trend forward over the days since the last solve (a Kalman / Holt
"local linear trend", the same idea as TrueSkill 2's experience terms or Glicko-2's volatility).

**Experiment** (same setup as 08: 57,938 later first tries, simple base model, a running per-player correction):

| Running correction | MAE (ln time) |
|---|---|
| level only (exponential smoothing 0.3) | **0.1728** |
| level + own trend (3 settings) | 0.1729-0.1740 |

**Projecting a player's own trend does not help the next solve** - it adds noise. Between two solves (usually days)
players change little; following the level is enough, and that is what v8's drift already does. The literature agrees:
TrueSkill 2's large gain came from covariates (experience, mode), not from a vector state.

Where an improvement vector **is** worth having - not for the next prediction's precision but:

- **Long horizons and newcomers:** a per-player learning curve - start, rate, plateau - shrunk toward similar players
  (exponential, not power law: individual curves are exponential, speedcubers too). It answers "where will I be in
  6 months" and makes the first 10-20 solves of a new player less noisy. Worth testing on the newcomer slice only.
- **A product feature:** "your headroom" (plateau − level) and "your pace of improvement" on Insights - honest numbers
  from a fitted curve, the model computes, the words describe.

## 2. A personalised vector per puzzle from its picture (most promising)

Today a new puzzle gets one number from its picture (difficulty). But puzzles differ in **for whom** they are hard:
the taste term learns, from solves, a small vector per puzzle (which kind of player is fast on it). A new puzzle has
none, so its prediction is the same for everybody until people solve it.

Cold-start research (CB2CF, DropoutNet, Heater) trains a mapping **from content to the behaviour-learned vector**:
picture features → the puzzle's difficulty *and* its taste vector, trained on puzzles that have solves, with inputs
randomly dropped so it works for brand-new ones. They report clear gains on cold items and parity on warm ones. For
us: a new puzzle would get a **personalised** estimate from day one (fast for you because you are fast on dense
floral pictures), not just a general one. Trains in minutes on the Mac or on lily (an MLP or boosting on stored
vectors); delivered through the existing estimate intake.

## 3. A new picture measure nobody has published: piece ambiguity

Why a puzzle is hard is mostly **how many pieces look alike** - sky, sea, one-colour backgrounds, repeated patterns.
Computer jigsaw solvers measure exactly that: how compatible two pieces' edges are (Gallagher's gradient
compatibility, Pomeranz's "best buddies" - pairs that prefer each other). Visual-search research measures "clutter"
(Rosenholtz: feature congestion, subband entropy), which predicts how long people search. **No published study
tests patch similarity against human jigsaw times** - we have 700k timed solves and the pictures, so we can.

The measure: cut the picture into the real piece grid (the piece count gives the grid), describe each cell (colour,
texture, edges), and count for each cell how many other cells it could be confused with; also the share of
"best buddy" cells and the clutter scores. Output per puzzle: an ambiguity curve (how many pieces have 0, 1-5, 6+
look-alikes). Computed on the Mac in hours for 50k pictures, statistics only (no model), stored like `traits`; tested
as an input to the picture difficulty estimate on the time split.

## 4. Other approaches, judged

| Approach | Evidence | Verdict for us (~700k solves) |
|---|---|---|
| Deep sequence models over a player's history (knowledge tracing: DKT, DKVMN, SAINT+) | logistic / IRT models with the right features match or beat them on data of our size; they lead only on very large data or where precise timing matters | **marginal** - take their features (lag time, recency, counts), not the network |
| Transformers / sequence recommenders (SASRec, BERT4Rec) | fragile, often beaten by simple tuned baselines | **not worth it** |
| Tabular foundation models (TabPFN) | best up to ~10k rows; unproven at 700k | **not worth it** on all data; maybe for small slices (new puzzles) |
| Graph neural networks (GC-MC, IGMC) | competitive, not better than tuned factorisation; no true cold start | **not worth it** |
| Multidimensional Elo (mElo) | built for rock-paper-scissors cycles; a puzzle is not an opponent | **not worth it** |
| Distributional prediction (NGBoost, quantile forests) | calibrated full distributions | **promising for windows** - a spread per solve instead of per bucket |
| Lap times (80k stopwatch laps) | split-based models beat constant-pace extrapolation in marathons | **promising for a live estimate during a solve** ("at this pace you'll finish around 2:14"), marginal before the start |
| Gradient boosting on v8's residuals with lag/recency/count features | engineered features beat deep models at our size | **promising** - the residual lab (07 O1); the `predictions` export is merged (MSP #800) |

## 4b. Measured: can a small learned model beat v8? (residual lab, 2026-12-12)

The honest test of "own small model learning": LightGBM (Huber loss) trained on **v8's own residuals** - every
stored prediction of the current model (v8 where it exists, else v7 = what v8 shows), 481,323 solo times from the
`predictions` export (MSP #800) - with 25 facts known at prediction time: the prediction's own fields (difficulty and
its source, k, pace source, window, prior, image estimate kind), the player's history before the solve (counts, days
since the last solve, solves in the last 7 / 30 days, earlier attempts on this puzzle and when, group solves), the
puzzle (pieces, brand, approval, EAN, artists), owning / wishing before, unboxed, weekday. Fitted before
2026-09-01 (355,210; early-stopped on the 45 days before), measured on the 90,187 after.

| Slice | v8 (MAE ln time) | v8 + learned correction |
|---|---|---|
| All | 0.0831 | 0.0816 (−1.8 %) |
| First tries | 0.0876 | 0.0881 (no gain) |
| Repeats | 0.0776 | **0.0737 (−5.0 %)** |

What it means:

- **First tries are at the limit of the information we have.** A flexible model with 355k examples and every
  as-of fact we store cannot correct v8's first tries. What is left there is mostly day-to-day human variation -
  only **new information** can move it: what the picture is made of (piece ambiguity, §3), a personalised picture
  vector for new puzzles (§2), real start times and lap times (stopwatch).
- **Repeats still have ~5 % to win.** The correction leans on v8's window bucket, brand, earlier attempts on the
  puzzle, days since the last attempt, the player's overall and group history - the repeat model (fitted per attempt
  group with a gap term) does not use all of these yet. Concrete candidate terms for v9 repeats.
- **Brand is the second strongest feature** - a brand-level offset (cut style, piece shape) beyond the puzzle's own
  difficulty is worth testing as an explicit term.
- Liking (owned / wished before) is last in importance again.

Report: `msp-ai residual-lab` (`reports/<snapshot>/residual-lab.json` on lily), 109 s, 34 MB.

## 4c. First tries, measured hard (2026-12-12)

Jan: "the first tries are the most sensitive about the image and image difficulty and how others performed on it
compared to your skill … go and try to deliver the most precise model". Everything below on production data, as of
the solve (nothing from after it), on time splits:

**Walk-forward** (the correction model trained up to the cut, tested on everything after - three cuts):

| Cut | Repeats | First tries |
|---|---|---|
| 2026-09-01 (90k test) | −5.0 % | +0.2 % |
| 2026-10-01 (65k test) | −5.4 % | +0.2 % |
| 2026-11-01 (37k test) | **−6.1 %** | +0.3 % |

**What each idea adds to v8's first tries** (correction trained on the last 150 days before the cut):

| Added information | First tries | Puzzles nobody solved (k = 0) |
|---|---|---|
| player history, puzzle facts, prediction fields (trained on the recent 150 days only) | **−0.8 / −1.0 %** | −1.0 / −0.6 % |
| + how earlier solvers did on this puzzle vs their own predictions, as of the solve | no change | - |
| + "players like you": low-rank factors of the residuals (who runs slow on what) | no change | - |
| + 49 piece-level picture measures (look-alike pieces, uniform share, colour piles, segmentation, regularity …) | −0.1…−0.3 % more | −0.6…−1.2 % more, unstable |

**The picture estimate alone, against real difficulty** (puzzles with ≥ 5 / ≥ 15 solves, the stored estimate is
out of fold, 5-fold cross-validation): estimate 1.3.0 MAE 0.0830 / 0.0715, rank correlation 0.79 / 0.81. A model
adding brand, size, the 16 picture factors and the 49 piece-level measures: 0.0834 / 0.0731 - **no better**.

What it means:

- **"How others did compared to your skill" is already in v8** - that is exactly what the difficulty posterior and
  the taste term compute; learning it again from the residuals finds nothing left.
- **The picture estimate already extracts what our picture data holds.** The piece-level ambiguity measures exist
  (the pipeline computes them at the real piece grid) and do not add to it. The cold-start gap (k = 0 first tries
  0.18-0.20 vs 0.074 at k ≥ 5) is the uncertainty of a puzzle nobody has solved, not a missing feature.
- **Fitting on recent data helps first tries ~1 %**: the error pattern drifts. For the PHP fit that means
  time-decayed weights (recent solves count more) rather than a flat 12-month window - a cheap ablation.
- **The rest of the first-try error is the human day** - the same player on a similar puzzle varies by about this
  much. Only information we do not store can move it: real start times, lap times during the solve, why a solve
  was slow (a break, help, a bad day).

**Realistic v9 gains from all our data:** repeats −5 to −6 % (terms: earlier attempts and days since, player and
group volume, brand), first tries ~−1 % (recency weighting, a brand offset), overall about −2 to −3 %. Measured
ceiling, not a guess: a flexible model with every as-of fact we store gets no further.

## 5. Ranked: what to build, in order

1. **Residual lab** on the `predictions` export (merged): measures every idea below against v8 itself.
2. **Piece ambiguity** measure from the pictures (Mac, statistics) → into the picture difficulty estimate.
3. **Picture → personalised puzzle vector** (difficulty + taste vector) for new puzzles.
4. **A spread per prediction** (distributional output) → honest windows per slice.
5. **Learning curve per player** (start, rate, plateau, shrunk to similar players) - for newcomers' first solves and as
   an Insights feature ("headroom"), not for the next-solve centre.
6. **Live estimate during a solve** from lap times - a product feature on the stopwatch.

Not proposed: projecting each player's own trend into the next prediction (measured: no gain), and replacing the
interpretable model with a neural network (no evidence it wins at our size).

## Sources

TrueSkill 2: https://www.microsoft.com/en-us/research/publication/trueskill-2-improved-bayesian-skill-rating-system/ ·
Elo/Glicko/TrueSkill as Kalman filters: https://arxiv.org/abs/2104.14012 · mElo: https://arxiv.org/abs/1806.02643 ·
When deep knowledge tracing wins (Gervet et al.): https://jedm.educationaldatamining.org/index.php/JEDM/article/view/451 ·
How deep is knowledge tracing: https://arxiv.org/abs/1604.02416 · SAINT+: https://arxiv.org/abs/2010.12042 ·
Speedcubing progress curves (preprint): https://arxiv.org/abs/2511.18609 · Individual learning curves:
https://www.psychologicalscience.org/journals/current-directions/09637214211057841/ · Sequence recommender
reproducibility: https://arxiv.org/abs/2207.07483 , https://arxiv.org/abs/1907.06902 · TabPFN:
https://pubmed.ncbi.nlm.nih.gov/39780007/ , TabArena https://arxiv.org/abs/2506.16791 · GC-MC:
https://arxiv.org/abs/1706.02263 , IGMC https://arxiv.org/abs/1904.12058 · Dot product vs MLP:
https://arxiv.org/abs/2005.09683 · NGBoost: https://proceedings.mlr.press/v119/duan20a.html · Quantile forests:
https://www.jmlr.org/papers/v7/meinshausen06a.html · Jigsaw human solver: https://link.springer.com/article/10.1007/s40747-024-01440-0
· Gallagher / Pomeranz compatibility: https://faculty.cc.gatech.edu/~hays/papers/puzzle_eccv14.pdf ,
https://www.cs.bgu.ac.il/~ben-shahar/Publications/2011-Pomeranz_Shemesh_and_Ben_Shahar-A_Fully_Automated_Greedy_Square_Jigsaw_Puzzle_Solver.pdf
· Visual clutter (Rosenholtz): https://pubmed.ncbi.nlm.nih.gov/18217832 · Marathon split prediction:
https://research.chalmers.se/publication/532660/file/532660_Fulltext.pdf · CB2CF: https://arxiv.org/abs/1611.00384 ·
DropoutNet: https://proceedings.neurips.cc/paper/2017/file/dbd22ba3bd0df8f385bdac3e9f8be207-Paper.pdf · Heater:
https://par.nsf.gov/servlets/purl/10180431

Many figures were read from abstracts; treat them as direction, and our own time-split measurements as the verdict.
