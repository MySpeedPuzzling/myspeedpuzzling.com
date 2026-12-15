# 10 - Where predictions miss most, and what each fix measured (2026-12-12)

Jan: "run experiments in different areas - where are the biggest gaps … one by one propose improvements", "numbers must
be human readable". Every number here:
- **typical miss** = e^MAE(ln seconds) − 1: how far off a prediction usually is (7 % ≈ 3 min on a 45-min solve);
- **hits** = out of 100 results, how many landed inside the likely range (target 50) and the wide range (target 80).
  More than 50 / 80 is not better (the range would just be too wide); the goal is a smaller miss with the hits staying
  near 50 / 80.

Data: the copy of production (times to 2026-12-12) for `evaluate-predictions --fit-before=` (fit on the year before the
cut, every result after it), production read-only for the live rows. About 7 % is a known player's day-to-day noise on
a well-known puzzle.

## The gap map (cut 2026-10-01, candidate = what players see today)

| # | where | results | typical miss | reference |
|---|---|---|---|---|
| 1 | pairs and teams (group v2) | 7,916 | 13.6 % (first tries 15.1 %) | solo 8.7 % / repeats 7.0 % |
| 1a | … with members who have no solo times | 2,450 | 15-21 % | 12.9 % all known |
| 1b | … teams of 4+ | 1,250 | 18-25 % | pairs 13.1 % |
| 2 | first tries on a puzzle nobody solved yet, **live** (30 days, production) | 2,204 | 23.6 % without the picture estimate (1,659), 16.8 % with it (545) | |
| 3 | players with thin history (< 30 first tries, no pace at the size) | ~6,000 | 10.5-13.3 % | 7.1-7.8 % |
| 4 | puzzles with 1-4 results | 4,620 | 11.0 % | 7.5 % at 20+ |
| 5 | unboxed first tries | 1,453 | 14.3 % | |
| 6 | repeats where the player had no pace at the earlier solve | 4,093 | 9.1 % | 6.3 % |
| 7 | solo repeats (v9) | 20,777 | 6.9 % | near the noise |

## Experiments

### E1 - describe (Qwen's picture description) in the picture estimate - **no**
7,333 puzzles with 5+ results: can describe's numbers (areas sky / water / buildings / foliage / plain background,
counts of people / animals / objects, text lines, style, scene, themes, moods, subjects) predict the picture estimate's
out-of-fold miss? LightGBM, 5 folds and newer-from-older.

| | picture estimate alone | + describe |
|---|---|---|
| 5 folds | off by 8.2 % | 8.3 % |
| trained on puzzles before 2026-03-01 / 07-01 | 8.3 % / 7.9 % | +0.9 % / +1.9 % worse |

The embeddings already carry it (the model leaned on object count, plain area, foliage - and gained nothing).

### E2 - describe as a personal term (taste-like) - **no**
~97k / 55k later first tries (cuts 06-01 / 09-01), per player (20+ first tries) a shrunk regression of the miss on
describe's numbers: 8.81 % → 8.91-9.05 % and 9.08 % → 9.15-9.27 % - worse. Even a plain personal offset is worse
(+0.5-0.7 %): the model already has the player's level, taste the picture side.

### E3 - repeats more than 2 years after the last attempt (v9) - **shipped** (#824)
v9's correction extrapolated there. Faded to v8 between 1 and 2 years: 2 years+ from +0.7 % / +3.2 % worse to = v8,
every repeat −1.5 % / −1.4 % against v8, hits 49 / 80 (README "Candidate v9", "Long gaps fade to v8").

### E4 - how much is learnable in pairs and teams - **headroom ~5 %, plain terms ~1.5 %** (parked as "team v3")
68k stored group v2 predictions; LightGBM on everything known as of the result (difficulty, picture estimate, brand,
size, guests, members without solo times, members' and owner's solo volume, the team's earlier results and their
decayed miss, days since, event, unboxed, the range width), trained before 2026-09-15, tested from 2026-10-15 (6,556).

| slice | today | flexible model | explicit terms (+ brand offset) |
|---|---|---|---|
| all | 13.1 % | 12.5 % (−5.1 %) | 12.9 % (−1.5 %) |
| first tries | 14.3 % | 13.5 % | 14.0 % |
| with a guest | 15.9 % | 15.0 % | 15.7 % |
| teams 4+ | 16.9 % | 16.0 % | |
| hits today | 50 / 79 | | |

Strongest inputs: picture estimate, brand, the predicted time, difficulty, the team's earlier miss. Composition of
"unknown members" (90 days): 1 unknown 3,904 results, 2,413 of them with a guest (no account - no solo pace possible).

### E5 - picture estimate latency: lily can embed, but most of the gap is the creator's own result - **decision for Jan**
- Lily (4 cores in `mspai.slice`): SigLIP 2 whole-picture vector **2.5 s per picture**, identical to the Mac's (cosine ≥
  0.9996 on 12, one HEIC - needs pillow-heif); ~130 new puzzles a day ≈ 6 CPU-minutes.
- What lily can run alone: the fallback `ridge-siglip2-full` (picture difficulty off by ~10 %, ranking 0.66) vs the
  brand × size guess (~15 %) vs the main model (~8 %, 0.79; needs the Mac's crop, DINOv2, Apple Vision).
- The 1,659 live predictions without a picture estimate (30 days): **1,236 were added together with the brand-new
  puzzle** (25 % miss), 158 later the same day, 132 within a week, 132 later. A faster pipeline helps ~420 a month;
  the 1,236 need the prediction to wait ~1 minute for lily's picture (visible: the recap card appears a moment later).
- Picture changes (admin edit, change request, merge, revert) already re-run every analyzer: a new picture always gets a
  new file name → new fingerprint → every analysis stale (`PuzzleImageFingerprint`).
- **Built (Jan 2026-12-12: in the background, players never wait)**: lily embeds new / changed pictures every 10
  minutes (`tools/puzzle-vision` profile `lily`, lily.srv `apps/msp-vision`) and pushes the fallback model's estimate
  of every puzzle without one of its current picture (`derive --quick-fallback`: the nightly fit and push guards,
  only-if-missing - never replaces the model of record's; runbook `image-pipeline.md` §7a). It reaches the ~420 a month
  added after the puzzle; the 1,236 added together with it keep the brand guess (the add flow does not wait). Picture-
  only display stays behind `ImageEstimateGate` (the fallback generation is not measured yet).

### E6 - first tries: learnable headroom per slice, with new signals - **at the limit**
257k first tries with a stored candidate v7 prediction; LightGBM trained before 2026-09-15, tested from 2026-10-15 (29,895).
New signals beyond what the model knows: the early solvers' strength (a puzzle's earlier first-try solvers' own speed,
as of then) and their gap to the player, days since joining, pair/team volume, the player's own speed on other sizes.

| slice | today | flexible, known inputs | + new signals | hits |
|---|---|---|---|---|
| all first tries | 9.7 % | 9.8 % | 9.8 % | 50 / 79 |
| puzzle with 1-4 results | 11.2 % | 11.0 % (−1.7 %) | 10.9 % (−2.5 %) | 49 / 79 |
| puzzle with 20+ results | 7.6 % | 7.5 % | 7.5 % | 50 / 80 |
| player with < 10 first tries | 14.4 % | 13.8 % (−4.5 %) | 13.8 % | 47 / 77 |
| never solved this size | 19.0 % | 18.4 % (−3.3 %) | 18.6 % | 49 / 79 |
| unboxed | 16.9 % | worse | worse | 49 / 80 |

Not even the flexible model beats first tries overall; early solvers' strength gives < 1 point on 1-4 results. Left:
brand-new players (~1,000 first tries a month) and unknown sizes - small.

### E7 - pairs/teams: interactions - **−1.9 % with explicit terms → team v3 candidate being built**
Interactions (difficulty × size 3 / 4+, picture × 4+, guests × first try, pieces × 4+, event × 4+, results together,
a long pause) + a brand × size offset: 13.1 % → 12.9 % (−1.9 %); first 14.3 → 14.0, guest 15.9 → 15.6, 4+ 16.9 → 16.4.
Built 2026-12-13 as the side-by-side pair/team model v3 (`docs/features/pair-team-predictions/README.md` "Model v3"):
on honest cuts −2.1 % (2026-09-01) / −1.8 % (2026-10-01), hits as v2's (its windows move with the centre); results together, a long pause, k = 0 and
the members' solo volume were killed by the ablation; repeats after the own earlier time stay v2's.

### E8 - guests: precise once the line-up has history; say why when it has not (90 days, group v2)

| line-up | results together before | marked rough | typical miss |
|---|---|---|---|
| with a guest | none | 96 % | 22.4 % |
| with a guest | 1-2 / 3-9 | 30 % / 17 % | 14.9 % / 14.2 % |
| with a guest | 10+ | 2 % | 10.8 % |
| no guest | 10+ | 0 % | 10.5 % |

Jan 2026-12-12: a rough estimate with a guest says why ("… is a guest, so we have no solo times for them yet. It gets
sharper with every result you add together") - being built.

### E9 - breaks: the time since the last solve is in, how much *you* forget is not - **built as candidate v10, side by side** (2026-12-14 / 15)
A player wrote: several solves within 1-2 months bring great times, months later the same puzzle takes longer again - could
the prediction count the time since the last solve? It does since v8 (`RepeatSkillModel`, v9's days term). Checked on
174,220 solo repeats with a stored v9 prediction (production, read-only; the rows before 2026-12-12 are reconstructed).
The table holds the 98,835 of the last 365 days:

| days since the last solve (last 365 days) | repeats | typical bias | typical miss | faster / Your pace / slower than it, of 100 |
|---|---|---|---|---|
| under a week | 40,070 | −0.3 % | 6.7 % | 26 / 51 / 23 |
| 1-4 weeks | 14,823 | +1.4 % | 7.1 % | 21 / 48 / 31 |
| 1-3 months | 13,833 | +0.1 % | 6.9 % | 25 / 50 / 25 |
| 3-6 months | 10,914 | +0.6 % | 6.9 % | 23 / 50 / 27 |
| 6-12 months | 11,876 | −0.7 % | 6.8 % | 27 / 50 / 23 |
| over a year | 7,319 | about −0.5 % | 7.1 % | 26 / 50 / 25 |

So on average a long break is priced right; the largest bias is after 1-4 weeks (+1.4 %). Two things are not in the model:
- **The player's own forgetting.** The miss after a 60+ day break, beyond the player's usual miss, stays with the player: before
  and after 2026-07-01 it correlates 0.40 (325 players with 8+ of both kinds in both periods); the quarter that kept the
  most took 2.6 % less than predicted later on, the quarter that kept the least 1.6 % more.
- **Solves close together, then a break** (3+ earlier solves within 60 days, then 3-12 months; 1,292 repeats): hardly biased
  (+0.9 %), but the range is too narrow - 46 of 100 in Your pace, 17 past the wider range (10 promised).

Honest test (trained before the cut, tested after it; LightGBM = the headroom, "terms" = a plain linear correction of
the practice pattern and the player's own earlier misses, each × the gap):

| repeats | v9 | flexible model | terms |
|---|---|---|---|
| after 60+ days, cut 08-01 (15,367) / 10-01 (7,869) | 6.9 % / 7.0 % | 6.5 % / 6.7 % (−5 %) | 6.7 % / 6.8 % (−3 %) |
| close together, then a break (582 / 280) | 8.1 % / 8.9 % | 7.5 % / 8.2 % (−7 to −8 %) | 7.5 % / 8.1 % (−7 to −9 %) |
| all repeats (41,307 / 22,304) | 6.8 % / 6.9 % | 6.4 % / 6.4 % (−7 %) | 6.7 % / 6.8 % (−2 %) |

With the plain terms a 50-minute puzzle is about 6 seconds closer after a long break and about 20 for the close-together
pattern (the flexible model: 11 and 20): small, and one solve varies by far more. For comparison, v9 gained 1.5 % over v8.
The flexible model gains as much on all repeats as after breaks, so repeats have some headroom left beyond breaks (gap map
#7); with 280 results the difference between the two models in the second row is noise. **Proposed v10 terms:** the player's own after-break miss and their own usual
repeat miss (both shrunk, as of the solve), solves in the 60 days before the last one, how much the times came down since
the first try; a wider range for the close-together pattern. Side by side first, like v9.

**Measured in the repo (2026-12-15, dev copy of production to 2026-12-12, `evaluate-predictions --ablation=v10_forgetting,v10_practice`).**
Two terms in v9's correction, both behind switches that the daily fit leaves off (`CandidateFeatures::NOT_KEPT`): the
player's own forgetting (their shrunk, clipped miss of the statistical centre after 60+ day breaks minus after shorter
ones, κ 5, × ln(1 + gap ÷ 30)) and practice (ln(1 + their solves of the puzzle in the 60 days before the last one) ×
the same). Typical miss against v9 on the same repeats, cuts 09-01 / 10-01:

| repeats | n | both terms | forgetting only | practice only |
|---|---|---|---|---|
| all | 30,217 / 20,777 | −0.23 % / −0.28 % | −0.19 % / −0.22 % | −0.04 % / −0.07 % |
| 3-12 months since the last | 6,791 / 4,393 | **−0.92 % / −1.01 %** | −0.75 % / −0.82 % | −0.16 % / −0.09 % |
| 1-2 years | 2,206 / 1,459 | −0.56 % / −0.86 % | −0.55 % / −0.71 % | +0.01 % / −0.05 % |
| 1-3 months | 4,259 / 2,895 | −0.07 % / −0.09 % | | |
| under 30 days | 16,625 / 11,774 | +0.07 % / +0.03 % | | |
| 2 years+ | 336 / 256 | 0 (v9's fade) | | |

The 50 / 80 % hits stay within a point of v9's in every gap bucket. So it passes the flip rule, but it is a quarter of the
lab's −3 %: about 2 seconds closer on a 50-minute puzzle after a 3-12 month break. Forgetting carries it; practice adds
next to nothing alone. Not built live (that is a v10 version with its own live statement, reconstruction and backfill,
like v9) - Jan decides whether 2 seconds are worth it, or whether the next step is a better forgetting term first
(the flexible model still found −5 % after breaks).

**Final (2026-12-15): two better terms, built as candidate v10.** Two more player terms, measured the same way: **bias** =
the player's shrunk mean miss over their last 20 repeats (the spread's rows), **long** = their shrunk mean miss after 60+
day breaks alone, × ln(1 + gap ÷ 30). Against v9, cuts 09-01 / 10-01:

| variant | all repeats | 3-12 months | 1-2 years | under 30 days |
|---|---|---|---|---|
| all four (forgetting, practice, bias, long) | −0.60 % / −0.56 % | −1.80 % / −1.74 % | −1.48 % / −1.35 % | ±0 |
| forgetting alone | −0.19 % / −0.22 % | | | |
| bias alone | −0.34 % / −0.31 % | | | |
| long alone | −0.42 % / −0.42 % | −1.38 % / −1.41 % | −1.28 % / −1.33 % | |

r3 (base = v9 + bias + long): adding forgetting and practice −0.04 % / −0.04 % more; without bias +0.14 % / +0.10 %;
without long +0.23 % / +0.21 %. So **bias + long ≈ −0.55 %** on all repeats, about −1.6 % after 3-12 months, −1.3 % after
1-2 years; 50 / 80 % hits within about a point of v9's; 2 years+ = 0 (v9's fade). Forgetting and practice were dropped,
bias and long built as candidate v10 (README "Candidate v10", draft PR #873). Headroom left: the flexible model's −5 %
after breaks.

### E10 - what is left after v10: the 5 % holds, and most of it is in fresh repeats - **built as v11, see E11** (2026-12-15)
Measured on the dev copy (times to 2026-12-12), fitted before the cut, tested after it on exactly the rows of the v10
table (`evaluate-predictions --fit-before=… --repeats-csv=…` writes them with v8 / v9 / v10 and their inputs; lab scripts in
`tools/e10/`). Every input is strictly before the solve in (solved, tracked). Change of the typical miss against **v10**:

| repeats | n 09-01 / 10-01 | flexible model (LightGBM, 50 inputs) | four terms |
|---|---|---|---|
| all | 30,217 / 20,777 | −7.5 % / −7.6 % | **−4.8 % / −5.1 %** |
| under 30 days | 16,625 / 11,774 | −9.2 % / −9.4 % | −6.8 % / −7.1 % |
| 1-3 months | 4,259 / 2,895 | −5.8 % / −5.8 % | −3.0 % / −3.2 % |
| 3-12 months | 6,791 / 4,393 | −5.1 % / −5.0 % | −1.8 % / −1.6 % |
| 1-2 years | 2,206 / 1,459 | −5.7 % / −4.9 % | −2.7 % / −2.9 % |
| 2 years+ | 336 / 256 | −6.2 % / −9.4 % | −4.0 % / −7.2 % |
| after 60+ days | 11,008 / 7,267 | **−5.2 % / −5.1 %** | −2.1 % / −2.2 % |

The four terms' 95 % ranges (players resampled) exclude 0 in every row they were computed for: all −5.2 to −4.3 % / −5.6 to −4.5 %,
3-12 months −2.5 to −0.9 % / −2.6 to −0.7 %, 1-2 years −4.0 to −1.4 % / −4.5 to −1.2 %, 2 years+ −7.2 to −1.1 % / −10.2 to −3.7 %.
The two cuts share their test rows from 10-01 on, so they are not two independent tests.

**Real, not a leak:** a shuffled target gives ±0.2 %; only results added within 2 days with nothing back-filled later give
the same (four terms −4.7 % / −5.0 %); the puzzle term counted only from results recorded by then gives the same; every
month from September to December is −4 to −6 %; 8 of 10 players with 20+ test repeats get closer.

**Where it comes from.** v10's own inputs, used more flexibly, give −2.7 % after 60+ days; this puzzle's own history takes it
to −4.1 %; own misses, recent form, activity during the break and other players' repeats add 0.3-0.5 points each.
Recent form on other puzzles and activity during the break add little on top of the rest (0.1 and 0.3 points). Trained on after-break repeats alone,
a model with no interactions at all still finds −4.2 %, so it is mostly curves, not interactions. v10 misses them because
one set of coefficients serves every gap, and over half the repeats are under 30 days.

**The four terms**, each with its own coefficients per gap group (under 30 / 30-59 / 60+ days), a Huber fit on v10's residuals:

| term | what it says | alone, all | alone, after 60+ days |
|---|---|---|---|
| recent | mean of the last (up to) 3 times against the centre, steeper when the centre is slower than they were | −2.5 % / −2.8 % | −1.0 % / −1.2 % |
| puzzle | how other players' repeats of this puzzle came out against their prediction (shrunk, κ 10) | −1.1 % / −1.2 % | −0.4 % / −0.6 % |
| pace | seconds per piece | −1.3 % / −1.4 % | 0 % / −0.2 % |
| close | the last two solves within two weeks of each other | −1.0 % / −1.3 % | 0 % / −0.3 % |

"Alone" also includes the new per-gap-group intercept and days slope. Recent + puzzle + pace give −4.6 % / −4.8 %; close adds
0.2-0.3 points. A fifth, the player's own miss after breaks of a similar length, adds 0.4 points more (−0.7 after 60+ days).

**Still open.** Solves close together, then a break (3+ solves within 60 days, then 3-12 months): 436 / 256 repeats, the four terms
are 2 % *worse* there (within noise: +0.0018 ± 0.0012), the flexible model 3 % better.

**The ranges after breaks are about right - leave the width.** v10's 50 / 80 % hits: 3-12 months 47.8 / 79.3 and
47.8 / 79.0, 1-2 years 48.6 / 78.2 and 49.7 / 79.1 - within about 2 points. The misses lean to one side (3-12 months: 12 of 100
slower than the wide range, 9 faster; 10 promised), which is a centre slightly too fast, not a narrow range. Refitted
around the four terms the hits stay 48-50 / 78-80 up to 2 years, and the wide range gets 4 % narrower overall (6 % under 30 days).

**Recommendation: build v11 = v10 + these four terms**, side by side first. On a 50-minute puzzle about 10 seconds closer on a
typical repeat and 4 after a break: nine times v10's own step over v9, but still small next to one solve's variation.
Not yet measured: the terms were fitted on top of v10's finished correction in the lab, not jointly inside
`RepeatCorrectionModel`; the PHP ablation has to confirm them. The rest of the after-break headroom (about 3 points) needs
many small curves - not worth chasing by hand.

### E11 - the four terms inside the real fit - **built as candidate v11 with three of them, side by side** (2026-12-15)
A stage on v10's finished repeat (`RepeatRefinementModel`), refitted in PHP at both cuts (`--ablation`). All repeats against
v10, cuts 09-01 / 10-01: **−4.2 % / −4.6 %** (the lab said −4.8 % / −5.1 % with the puzzle term). Table per gap: README "Candidate v11".

| left out of v11 | all repeats | 3+ solves within 60 days, then 3-12 months (n 434 / 254) |
|---|---|---|
| nothing | −4.23 % / −4.58 % | +0.39 % / −0.08 % |
| recent | −1.53 % / −1.75 % | −3.04 % / −3.08 % |
| pace | −3.00 % / −3.41 % | |
| close | −4.06 % / −4.37 % | +2.31 % / +1.75 % |

- **What hurt that slice was `recent`, not `close`.** In the first version it was 2.5 % / 2.1 % worse than v10. Weighting the
  recent times down after 60+ days when the last two solves were close together makes it neutral. That weighting was picked
  among about 11 variants on this small slice, whose noise is about ±1.5 points, so "neutral" is all it shows.
- **`puzzle` was left out.** It is worth about 0.5 points. Its live statement reads every repeat of the puzzle: on the three
  most repeated ones (2,799-3,565 repeats) 69-193 ms the first time and 18-72 ms the second on the dev copy. Lists would
  need it for every puzzle; a stored value per puzzle needs a migration, is a day old and still has to leave out the
  player's own repeats.
- **Holdout:** frozen and measured on March-May / June-August 2026, which were no test rows of any choice: −3.9 % / −4.1 % on
  all repeats, the slice −4.3 % / −1.6 % (n 332 / 279). The figures above come from rows also used to choose the terms. Table:
  README "Candidate v11".
- **A bug the PHP version showed:** a repeat whose earlier solves were deleted read "no recent time" as 0, a full −0.4 clip.
  Such repeats now keep v10's prediction.

## Next, in order
1. E5: Jan 2026-12-12 - the picture pipeline on lily in the background, players never wait (no change to the add flow) - built (see E5); measure the quick estimates' misses after a month.
2. Team v3 (E7) - built side by side, evaluated on two cuts, then Jan decides.
3. E9: built as candidate v10 (README "Candidate v10"); shown since 2026-12-15; what is left is in E10; candidate v11 is built side by side (E11), Jan decides about showing it.
4. E6 left only small first-try gaps: brand-new players' starting pace (−4.5 % on ~1,000 a month) and unknown sizes (−3 %).
