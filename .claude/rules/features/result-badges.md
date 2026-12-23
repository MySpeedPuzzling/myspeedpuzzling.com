---
paths:
  - "templates/_result_pill.html.twig"
  - "templates/_leaderboard_time_badges.html.twig"
  - "templates/_time_date_line.html.twig"
  - "templates/_rank_chip.html.twig"
  - "templates/home_feed/_facts.html.twig"
  - "assets/styles/_result-pills.scss"
  - "docs/features/result-badges.md"
---

# Result badges (pills + facts)

Loaded automatically when you read or edit the shared result pill, the ranking rows' badges or the feed's fact line.
Design of record: `docs/features/result-badges.md` (Jan, 2026-12-09, variant D).

- **A result's attributes are pills, its facts are text.** Attributes (`_result_pill.html.twig` + `_result-pills.scss`,
  one look on every surface) come **first, in this order**: 1st try, Unboxed, Relax/relay, Solved N×, team, photos,
  needs verification. Facts (rank, personal best, record, milestones, prediction) follow as **icon + grey text**
  (`.result-fact`, regular weight; `.result-fact-win` = a coral `$primary` icon on a record, personal best, top-3 rank)
  - never a pill. A new surface showing any of these uses the partial, never its own `badge bg-*`.
- **1st try** = `$info` outline + 10 % tint + ink `#0f65bd`, `bi-bullseye`, words `first_attempt` everywhere (the feed
  too); **Unboxed** = `$warning` outline + tint + ink `#aa4d0e`, `own_icon('unboxed')`, the crossed picture
  (never a crossed eye = hidden, never a box = "your copy"; never `bi-1-circle` for 1st try = "gap to the leader"). The theme colours fail as text (≤ 2.82:1) - the inks pass AA
  on white, the tint, the striped and the own row (≥ 4.79:1); no other new colours ("stick to primary").
- **Needs verification** = grey, dashed, `bi-hourglass-split` - never the orange of Unboxed, never "suspicious".
- **Ranking rows** (`_leaderboard_time_badges.html.twig`: puzzle page, times boards, recent activity, profile results,
  result detail): 1st try is the row's first pill, no longer under the date (`_time_date_line` = the date only). The
  profile's rank (`_rank_chip.html.twig` with `as_fact: true`) and prediction go in through `facts` - a `{% set %}`
  block, printed as is (never `|trim` it: that turns it into escaped text).
- Team names on event results and standings are the same grey pill (`result-pill-neutral result-pill-wraps`);
  `standing_embed.scss` imports `_result-pills.scss`.
