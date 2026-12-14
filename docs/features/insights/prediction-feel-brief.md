Rethink how MySpeedPuzzling shows time predictions to players, so that they are about the player and motivating, while
the model underneath stays as precise as it is. Show me everything as claude.ai artifacts for approval. Don't build
anything until I approve a direction.

## The problem (Jan, product owner)
We predict very precisely (prediction model v9, calibrated 50 % and 80 % ranges). But players are unhappy when they
land "behind", and a data engineer's honest range reads like a verdict. A player should be happy after any finished
puzzle, even a slow one. The prediction should show where they will likely land and what would count as a great time,
and never discourage. Ideas to evaluate, not decided:
- zones on the prediction bar with friendly names, for example "Wow, you were superfast", "Nice, a great time",
  "Right on your pace", and soft wording for the slower side;
- a wider outer range (85 % or 90 % instead of 80 %) so the bar "feels ok" more often;
- framing like "land here and you beat the prediction", so the bar is a target to beat, not a grade;
- different handling for rough estimates (pairs, teams, guests, new puzzles).

## Facts (production, measured 2026-12-13)
- Live solo predictions, last 30 days, 23,354 results, where the finish landed against the ranges shown: faster than the
  80 % range 10.0 %; between the 80 % and 50 % range on the fast side 14.5 %; inside the 50 % range 48.6 %; between them
  on the slow side 15.3 %; slower than the 80 % range 11.5 %. **51 % finish slower than the centre number.** So about
  1 in 4 results gets "Just past your window" or "A tougher one this time", around 6,200 a month.
- The model is calibrated on purpose: the 50 % range holds about 50 of 100 finishes and the 80 % range about 80. Typical
  miss: solo first try ~9.7 %, repeats ~6.9 %, pairs/teams ~13 %. A rough pair/team estimate (expected miss > 15 %)
  shows no 50 % range and says why (a guest: "… is a guest, so we have no solo times for them yet …").
- **Stored shown predictions are frozen** (Jan's decision 2026-12-09): never rewritten. Each stores its centre, the 50 %
  and 80 % ranges, method, attempt, source live/reconstructed and model version (`puzzle_solving_time.predicted_*`,
  `solving_time_prediction`). Any new zone boundary must either come from what is already stored (for example quantiles
  derived from the stored 50 % / 80 % ranges, which works because the windows come from fitted lognormal-like quantiles;
  check that in the model docs before relying on it) or apply only to new predictions, with older ones rendered the old
  way. Never recompute or "re-grade" an old result.
- Where predictions appear:
  - the add-result recap card: `RecapPredictionCards` → `RecapPredictionCardBuilder` (pure: outcome, bar positions,
    basis, facts) → `templates/added_time_recap/_prediction_card.html.twig`; the pair/team card
    `_group_prediction_card.html.twig`; texts `recap_prediction.*` in `translations/messages.*.yml`;
  - "Why?" = `<details>` on the web, a native sheet in the apps (`added_time_recap_prediction`);
  - the puzzle page estimate card and list lines (`templates/insights/estimate/_card.html.twig`, `_line.html.twig`,
    "8 in 10 solves: 15–85 min");
  - the line-up card, sheet and chooser (`templates/insights/line_up/*`);
  - the Insights page and the methodology page.
  - The full card (basis, facts, "Your next try") shows only to the player or an admin; another member sees the range,
    the bar and a neutral headline; a private or ranking-opted-out player shows nothing.
- Current recap wording (en): inside "Right on your pace" / "%time% landed in your %range% window."; ahead "%margin%
  ahead of your window" / "Nice progress."; past "Just past your window" / "%margin% over %end%. Every time you add
  makes the next prediction sharper."; far past "A tougher one this time"; back-dated "Your window back then" (no
  verdict). Rough: "%margin% over our rough estimate".
- Rules already set: always encouraging, never red; only what stored data supports; no hit rate or "1 in 2" claims for
  pairs/teams until live rows confirm them; never "suspicious", never "rival"; neutral wording (`.claude/rules/`
  translations.md, `features/insights.md`, `docs/features/insights/README.md` §3 "Prediction windows").

## What I want from this session
1. **Research, briefly and with sources:** how products that predict personal performance frame it without
   discouraging. Fitness apps (Strava's relative effort and PR framing, Garmin race predictor, Apple Fitness rings),
   language learning (Duolingo), running-pace predictors, game difficulty and grading UX. Also self-determination theory
   / goal-gradient effects, and how asymmetric framing (celebrate the fast side, normalise the slow side) affects
   motivation. Keep only what applies to us.
2. **Read the data yourself** (production is read-only; the `internal-api` skill or `ssh` as in the memory notes):
   - the landing distribution above, split by first try / repeat, experience (< 30 first tries vs more), size, rough or
     not, and pairs/teams;
   - what share of slow finishes still have a positive true fact available, for example a personal best at the size, a
     faster time than the player's own earlier solve, faster than X % of other players' first tries on this puzzle, or a
     streak. That decides whether "always find something good" is possible.
3. **Three distinct directions**, each as a claude.ai artifact with clickable mock-ups for the **web, iOS and Android**
   (the apps follow their platform: iOS sheets and HIG, Android Material 3; see CLAUDE.md "Three platforms"). Show for
   each direction:
   - the recap card in at least five outcomes: far faster / faster / on pace / slower / far slower; plus rough,
     back-dated, a pair with a guest, another member's view, and a dark-mode check if the site has one;
   - the puzzle page estimate before solving (the "beat this" framing, if the direction has one);
   - the bar: zones, their names, colours (never red), what the marker and labels say;
   - the exact copy in English and Czech (Czech is the second-biggest audience), with notes on the other 4 locales;
   - how the zone boundaries map onto the stored numbers (which quantiles, 85 / 90 % or not, how old frozen predictions
     render), and an honest note on what each direction does to precision perception;
   - what each direction changes for players who land slow, with the counts from step 2.
   Directions might range from "same honest ranges, kinder words" to "zones / tiers with celebration" to
   "beat-the-prediction challenge with personal milestones". Propose your own.
4. **Decisions with me, one at a time,** each with a recommendation and its reason (my preference: interactive
   decisions with reasons): which direction, zone names, whether the outer range widens, the slow-side wording, rough
   handling, whether the puzzle page gets a target.
5. After approval, write an implementation plan: files, tests, translations in all 6 locales, the frozen-prediction
   rule, canaries for privacy, and a short measurement plan (for example share of recaps whose headline is positive,
   and any feedback signal we can count). **Build only after I approve the plan.**

Publish everything as claude.ai artifacts (call the claude-artifacts `guide` first) and give me the links. Keep the
research and decisions in `docs/features/insights/prediction-feel.md` (new) and link it from `docs/features/insights/README.md`.
