# The most precise prediction model: what all our data can add (research, 2026-12-12)

Jan: "brainstorm and research what we could do together with all the data we have - images, taste, history,
difficulty, times, everything - how to put it together to achieve the most precise prediction model". Builds on
[07-prediction-v9.md](07-prediction-v9.md) (where v8 loses precision, who does what). This file adds: what the
literature says works for this kind of problem, two experiments on our own data, and one architecture that puts the
pieces together, ranked by evidence.

## The short answer

Our model is already the textbook one: a lognormal response-time model with item features and drift (in
psychometric terms a hierarchical van der Linden model with an LLTM+ε difficulty: a feature-based prior plus a
per-puzzle posterior). The literature and our own data agree that the remaining precision is in five places, in this
order:

1. **Time dynamics of skill** - by far the biggest structure left in the errors (experiment 1: drift alone is 17 % of
   a simple model's error). v8 models it forward; smoothing it backward too and an exponential learning curve per
   player are the proven next steps.
2. **Cold start** - new puzzles (error 0.142 vs 0.080), teams most (27 % of team results on puzzles with < 5 earlier
   solves). A richer picture model with complexity / repeated-texture features.
3. **Teams** - the sum-of-rates core is the "additive task" ideal; real teams lose some of it with size and with how
   different the members are. An explicit process-loss term.
4. **Variance, not only the centre** - a per-puzzle and per-player spread (how predictable this puzzle / this player
   is) plus group-conditional conformal calibration. Sharper, honest windows; small effect on the centre.
5. **A learned correction on top** - gradient boosting on v8's residuals with every feature the equation does not
   use, accepted only where it beats v8 on the time split; its findings become explicit terms.

And what **not** to expect much from (measured): liking signals (owning or wishing for a puzzle before solving has
no effect on speed), rust and warm-up (≤ 1.5 %), weekday (~1 %), and a free player × puzzle interaction (≈ 2 %
on a simple model, partly already covered by v7's taste term).

## Experiments on our data (2026-12-12, snapshot of the day, run on lily, aggregates only)

Setup: solo first tries with a time (≥ 60 s), fitted on everything before 2026-06-01 (192,765), tested on the
60,639 later ones whose player and puzzle were both seen before. Deliberately simple static models - they are far
from v8 (no drift, no as-of updates, MAE ≈ 0.21 vs v8's 0.080 on its own evaluation), so read the **differences**,
not the levels.

**Experiment 1 - how much do interaction terms add on top of "player + puzzle"?**

| Model | MAE (ln time), later warm results | First month only |
|---|---|---|
| A: player speed + puzzle difficulty | 0.2114 | 0.1859 |
| A2: + a per-player piece-count slope | 0.2083 (−1.5 %) | 0.1830 |
| B: A2 + learned player × puzzle factors (rank 4-8) | 0.2038 (−2.2 %) | 0.1774 |
| B with stronger regularisation / rank 16 | no gain | - |

The mean error drifts every month after the cut (−0.086 in June → −0.148 in November → −0.215 in December): players
keep getting faster. A running per-player correction alone takes the error from 0.208 to 0.173 (**−17 %**) - the
largest single effect we found.

**Experiment 2 - what is left after drift?** (residuals with the running correction)

| Signal | Effect on time |
|---|---|
| Days since the player's previous solve: 1 / 2-6 / 7-29 / 30-89 / 90+ | −0.6 / −0.5 / −0.9 / −1.2 / **+1.5 %** |
| Solves in the previous 7 days: 0 / 1-2 / 3-6 / 7-13 / 14+ | −1.3 / −1.0 / −0.6 / +0.3 / +1.4 % |
| Weekday (Mon … Sun) | within ~1.3 % |
| Owned the puzzle before solving (4,008 results) | no difference (−0.118 vs −0.121) |
| Unboxed | −4 % vs prediction, but v7 already has its own unboxed term - not comparable here |

Also learned: stored solve moments carry the **date only**, so time of day and the order of several solves on the
same day are not available. The stopwatch-to-result link (B3 / AI-91) would bring real start times.

## What the literature says (sources in the research notes below)

| Area | Evidence | What it means for us |
|---|---|---|
| Response-time psychometrics (van der Linden lognormal RT; hierarchical speed models; LLTM+ε) | lognormal fits clearly better; each item has its own **time discrimination** (residual spread); person covariates explain speed | we are this model; add per-puzzle and per-player spread → windows |
| Collaborative filtering with time (Koren timeSVD++, factorization machines, LightFM) | time-drifting biases gave the largest steps on Netflix (~1-2.5 % RMSE); hybrid item = sum of feature embeddings matches content models cold and MF warm; a well-tuned simple MF beats newer methods | keep the bilinear taste term, tune and regularise it; make biases time-aware; item side features for cold start |
| Skill over time (TrueSkill Through Time, half-life regression, learning curves) | smoothing skill backward over the whole history predicts significantly better; feature-based forgetting halved error at Duolingo; individual learning curves are exponential (power law is an averaging artefact) | backward smoothing of pace for the difficulty indices; exponential per-player improvement; forgetting as a learned function of features |
| Race-time prediction (Riegel scaling vs personal models) | a runner's own earlier races cut squared error ~40 % vs the fixed Riegel exponent | a **per-player size exponent** (how a player scales from 500 to 1000 pieces) - our experiment: −1.5 % on a simple model; larger where players switch sizes |
| Team performance (Steiner's task types, social loafing, TrueSkill teams) | output = potential − process loss; loss grows with group size; plain sums are biased across team sizes | blend sum-of-rates (additive) with the fastest member (disjunctive), loss by size and pace spread |
| Residual learning (grey-box + boosting; trees vs deep nets on tabular data) | boosting on a structural model's residuals beats the structural model and keeps it interpretable; trees beat deep nets on medium tabular data | the residual lab (07, O1) with gradient boosting, not a neural replacement |
| Prediction intervals (conformalized quantile regression, Mondrian conformal) | finite-sample coverage, adaptive width, exact coverage per group | calibrate windows per slice (first try / repeat / new puzzle / pair / team / experience) |
| Picture difficulty (jigsaw texture + repeated elements; visual-search difficulty from CNN features; image complexity IC9600 / ICNet) | jigsaw difficulty links to texture and repeated elements; deep features predict visual difficulty; complexity is learnable (r ≈ 0.95) | add complexity and repeated-texture features next to SigLIP / DINOv2 in the cold-start estimate |

## One architecture that puts it together

```
ln time = size curve(pieces) · player's own size exponent            ← Riegel-style, per player
        + player pace(t)        smoothed forward AND backward         ← TrueSkill-through-time; drift as today
        + puzzle difficulty      posterior over solvers' indices
              prior = picture model (embeddings + segmentation + colour + complexity + brand/size/artist)
        + taste-for-speed        b_i + u_i · W · [picture factors, co-ownership factors]   (tuned, regularised)
        + context                event, unboxed (+ long-break term if it survives the time split)
        + repeat part            exponential improvement + learned forgetting (gap and features)
        + learned residual       gradient boosting, only terms that win out of time
spread  = per-puzzle spread × per-player consistency × slice → conformal windows per slice

team:   ln time = c(size) + difficulty − ln[ (1−w)·Σ rates + w·fastest member's rate ] + process loss(size, pace spread)
        + synergy (as v2) + "splits well" prior from the picture (segmentation regions)
```

Every line exists in v8 or is one `CandidateFeatures` switch away; nothing replaces the interpretable core, and each
addition is fitted in `CandidateModelFitter`, mirrored in `PredictionReconstructor`, proven with `--ablation` on both
time splits.

## Where it runs: lily vs the Mac (Jan: compare; never more than half of lily)

| Work | Needs | lily (16 threads, CPU only, capped at 8 threads / 24 GB) | M3 Max (GPU + Apple Vision) | Goes to |
|---|---|---|---|---|
| Tabular models: snapshot, baselines, taste ALS, residual lab (gradient boosting), conformal windows | CPU, a few GB | measured: baselines 14 s, taste 23 s, 33 MB; a residual GBM on ~1 M rows is minutes | possible, but the data would leave the server | **lily** (the data stays on the internal network) |
| Picture analysis with vision-language models (`artwork`, `describe`) | GPU | not practical (a 9B 4-bit model gives 4-8 tokens/s on this CPU) | `describe` 10.75 s / picture, `artwork` ~2 s | **Mac** |
| Apple Vision (OCR, labels, feature print) | Neural Engine | not available | 0.13 s / picture (never next to a GPU job) | **Mac** |
| New picture features for the estimate (complexity, repeated texture, segmentation stats) | GPU for models, CPU for statistics | statistics only | whole catalogue in hours | **Mac**, results through the intake as today |
| Training a picture difficulty model (estimate 1.4) | small: gradient boosting / MLP on stored vectors | fine on CPU in minutes | fine | either; **lily** if it is tabular |
| A new puzzle's picture estimate within the hour (07, O7) | one SigLIP image encode per picture | measured 2.2 s at 4 threads (fp32) × ~117 new puzzles a day (last 90 days) ≈ 4-5 CPU-minutes a day - whole-image vector only (the artwork crop needs the Mac's model) | nightly run covers a day's ~117 pictures in well under an hour | provisional on **lily**, final from the **Mac** at night |

**The half-of-lily rule is enforced by the kernel, not by good intentions:** every msp-ai container runs in
`mspai.slice` (`CPUQuota=800%` of 1600 %, `MemoryMax=24G`, low `CPUWeight`), measured: a 16-thread burn inside it got
exactly 800 %. The deploy refuses to run if the slice is missing or has another quota, the jobs container is capped
again at 4 CPUs / 16 GB, jobs run one after another (07:20 snapshot, 07:35 baselines, 07:40 taste - never together),
and nothing heavy runs in the backup window (00:00-04:00 UTC). GPU work and language models never run on lily.

## Ranked plan (evidence × size of the slice)

| # | What | Evidence | Expected | Where |
|---|---|---|---|---|
| 1 | Residual lab on stored predictions (07 O1) - measure everything below against v8 itself | method | decides the rest | AI repo (export in review) |
| 2 | Stronger picture difficulty estimate incl. complexity / repeated texture / segmentation; predicted spread | literature + 07 | biggest on new puzzles and teams | AI repo → estimate 1.4 → gate |
| 3 | Team process loss + picture prior for "splits well" + picture difficulty in the group model | literature + 07 | pairs/teams 0.13-0.14 → lower; windows | PHP (group model) + AI prior |
| 4 | Backward-smoothed pace for the difficulty indices; exponential learning curve per player | literature + experiment 1 (drift = 17 %) | first tries and players who change fast | PHP |
| 5 | Per-player size exponent | literature + experiment 1 (−1.5 %) | players switching sizes; the −4.9 % bias on unseen sizes | PHP |
| 6 | Per-puzzle and per-player spread + conformal windows per slice | literature | the window misses listed in 07 | AI repo table → PHP |
| 7 | Taste term with co-ownership factors, tuned | experiment 1 (≈ 2 % ceiling) | small | PHP + AI factors |
| 8 | Long-break term (90+ days since any solve) | experiment 2 (+1.5 %, small group) | tiny, cheap | residual lab first |
| - | Liking signals, weekday, warm-up | experiment 2: no or ~1 % effect | skip | - |
| - | Data we lack: real start times (stopwatch link, B3), why someone was slow (break, help) | - | later | MSP capture |

## Research notes (sources)

- van der Linden, lognormal model for response times: https://research.utwente.nl/en/publications/a-lognormal-model-for-response-times-on-test-items/ ; review https://pmc.ncbi.nlm.nih.gov/articles/PMC8381695
- Klein Entink, Fox, van der Linden - hierarchical speed models with covariates: https://pmc.ncbi.nlm.nih.gov/articles/PMC2792348
- LLTM / LLTM+ε (explanatory IRT): https://fac.ppw.kuleuven.be/okp/_pdf/DeBoeck2008RIIM.pdf
- Koren, timeSVD++ (temporal dynamics): https://faculty.cc.gatech.edu/~zha/CSE8801/CF/kdd-fp074-koren.pdf
- Rendle, factorization machines: https://jame-zhang.github.io/assets/algo/Factorization-Machines-Rendle2010.pdf
- LightFM (hybrid item features, cold start): https://arxiv.org/abs/1507.08439 ; tuned MF baselines: https://arxiv.org/abs/1905.01395
- TrueSkill Through Time: https://proceedings.neurips.cc/paper/2007/hash/9f53d83ec0691550f7d2507d57f4f5a2-Abstract.html
- Half-life regression (Duolingo): https://aclanthology.org/P16-1174/
- Exponential vs power-law learning curves: https://link.springer.com/article/10.3758/BF03196105
- Riegel vs personal race-time models: https://link.springer.com/article/10.1186/s13102-016-0052-y
- Steiner's task types / process loss: https://en.wikipedia.org/wiki/Steiner%27s_Taxonomy_of_Tasks ; TrueSkill teams: https://papers.nips.cc/paper_files/paper/2006/file/f44ee263952e65b3610b8ba51229d1f9-Paper.pdf
- Trees vs deep learning on tabular data: https://arxiv.org/abs/2207.08815 ; grey-box residual models: https://arxiv.org/pdf/2003.04919
- Conformalized quantile regression: https://arxiv.org/abs/1905.03222 ; Mondrian conformal: https://arxiv.org/pdf/2305.12616
- Jigsaw difficulty from texture / repeated elements: https://link.springer.com/article/10.1007/s00371-024-03387-2 ; visual-search difficulty from CNN features: https://openaccess.thecvf.com/content_cvpr_2016/html/Ionescu_How_Hard_Can_CVPR_2016_paper.html ; image complexity IC9600: https://github.com/tinglyfeng/IC9600
- Multi-task (MMoE) for loosely related tasks: https://research.google/pubs/modeling-task-relationships-in-multi-task-learning-with-multi-gate-mixture-of-experts/

Some figures come from abstracts or secondary reviews (the Netflix RMSE steps, the Duolingo error cut); treat them
as orders of magnitude.
