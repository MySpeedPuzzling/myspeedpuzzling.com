---
paths:
  - "templates/_numbers.html.twig"
  - "assets/styles/_numbers.scss"
  - "docs/design-system/numbers.md"
  - "templates/my_activity.html.twig"
  - "templates/_result_pill.html.twig"
  - "templates/_leaderboard_time_badges.html.twig"
  - "templates/_time_date_line.html.twig"
  - "templates/_rank_chip.html.twig"
  - "templates/home_feed/_facts.html.twig"
  - "assets/styles/_result-pills.scss"
  - "docs/features/result-badges.md"
  - "templates/_label.html.twig"
  - "assets/styles/_labels.scss"
  - "docs/design-system/labels.md"
---

# Result badges (pills + facts)

Loaded automatically when you read or edit the shared result pill, the ranking rows' badges or the feed's fact line.
Design of record: `docs/features/result-badges.md` (Jan, 2026-12-09, variant D).

- **A result's attributes are pills, its facts are text.** Attributes (`_result_pill.html.twig` + `_result-pills.scss`,
  one look on every surface) come **first, in this order**: 1st try, Unboxed, Relax/relay, Solved N×, team, photos,
  needs verification (in a list's row on phones that one stands first, `docs/features/result-row.md`). Facts (rank, personal best, record, milestones, prediction) follow as **icon + grey text**
  (`.result-fact`, regular weight; `.result-fact-win` = a coral `$primary` icon on a record, personal best, top-3 rank)
  - never a pill. A new surface showing any of these uses the partial, never its own `badge bg-*`.
- **1st try** = `$info` outline + 10 % tint + ink `#0f65bd`, `own_icon('first')`, the target, words `first_attempt` everywhere (the feed
  too); **Unboxed** = `$warning` outline + tint + ink `#aa4d0e`, `own_icon('unboxed')`, the crossed picture
  (never a crossed eye = hidden, never a box = "your copy"). The theme colours fail as text (≤ 2.82:1) - the inks pass AA
  on white, the tint, the striped and the own row (≥ 4.79:1); no other new colours ("stick to primary").
- **Needs verification** = grey, dashed, `bi-hourglass-split` - never the orange of Unboxed, never "suspicious".
- **Ranking rows** (`_leaderboard_time_badges.html.twig`: puzzle page, times boards, recent activity, profile results,
  result detail): 1st try is the row's first pill, no longer under the date (`_time_date_line` = the date only). The
  profile's rank (`_rank_chip.html.twig` with `as_fact: true`) and prediction go in through `facts` - a `{% set %}`
  block, printed as is (never `|trim` it: that turns it into escaped text).
- Team names on event results and standings are the same grey pill (`result-pill-neutral result-pill-wraps`);
  `standing_embed.scss` imports `_result-pills.scss`.

## Labels: every other small word (for sale, waiting, private, New ...)

Design of record: `docs/design-system/labels.md`. `_label.html.twig` + `_labels.scss`, always
`include(…, with_context = false)` with a `kind`, never a new `badge bg-*` on a page for players. Grey line = a fact, coral
line = about you, solid coral = new for you; no other colour. The icon comes from the kind: `private` is the crossed eye
(`hidden`), never the lock (members only). `class` is for a margin or a place only. Problems that need somebody to act,
`mng-pill`, admin pages and colours that carry data (round colours, difficulty) are not labels.

## Numbers at a glance

A few numbers before a list = `_numbers.html.twig` + `_numbers.scss`, always `include(…, with_context = false)`; design of
record `docs/design-system/numbers.md` (Jan, 2026-12-23). One white card, your own number (`own`) first on pale coral, 2 to 4
others. Never a new tile look on a page.

- `change` = green for more, red for less (Jan wants the colours kept), always with the arrow, the hidden "Up"/"Down" and what
  it is compared with. Only on amounts, never on a solving time. Members-only: leave `change` out for everybody else.
- `icon` comes from the partial's own list; puzzles solved = `puzzle`, never `solved` (that one is "I solved it", not a count).
- The card follows its own width (container query), not the screen's.
