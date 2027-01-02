---
paths:
  - "templates/_progress.html.twig"
  - "assets/styles/_progress.scss"
  - "docs/design-system/progress.md"
  - "templates/_numbers.html.twig"
  - "assets/styles/_numbers.scss"
  - "docs/design-system/numbers.md"
  - "templates/my_activity.html.twig"
  - "templates/_result_pill.html.twig"
  - "templates/_leaderboard_time_badges.html.twig"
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
- **The pill is always included `with_context = false`**: it takes `label`, `title`, `href` …, and the page's own `label`
  (Compare's cards: the player's name) must never become its words (`ResultPillTemplateTest`).
- **1st try** = `$info` outline + 10 % tint + ink `#0f65bd`, `own_icon('first')`, the target, words `first_attempt` everywhere (the feed
  too); **Unboxed** = `$warning` outline + tint + ink `#aa4d0e`, `own_icon('unboxed')`, the crossed picture
  (never a crossed eye = hidden, never a box = "your copy"). The theme colours fail as text (≤ 2.82:1) - the inks pass AA
  on white, the tint, the striped and the own row (≥ 4.79:1); no other new colours ("stick to primary").
- **Needs verification** = grey, dashed, `bi-hourglass-split` - never the orange of Unboxed, never "suspicious".
- **Didn't finish in time** = `own_icon('timeup')`, the stopwatch with a cross, with the round's limit beside it ("90 min", from two
  whole hours on "2 h": filter `timeLimit`). Alone it is the pill "90 min · 412 / 500 pcs" (`_unfinished_result_badge.html.twig`
  with `time_limit`); in a row, where the pieces stand plainly in the place of the time, the limit is a fact
  (`_unfinished_result_limit.html.twig`), order: limit, estimate (or "finished in …"), PPM - a narrow line wraps. Always
  `timeLimitSeconds`, never `placedInSeconds` (it can be the time solved into the extra time). No limit known, or "N pieces
  missing" = `own_icon('missing')`. The hourglass only waits.
- **Ranking rows** (`_leaderboard_time_badges.html.twig`: puzzle page, times boards, recent activity, profile results,
  result detail): 1st try is the row's first pill, no longer under the date. The
  profile's rank (`_rank_chip.html.twig`) and prediction go in through `facts` - a `{% set %}`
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

## Progress: how far something is

`_progress.html.twig` + `_progress.scss`, always `include(…, with_context = false)`; design of record
`docs/design-system/progress.md` (Jan, 2026-12-23). Never Bootstrap's `.progress` or a new bar on a page.

- `you: true` = coral = the reader's own progress; everything else, also another player's, stays grey. No green, no red.
- The number is text: `name` + `number` over the bar, or already on the page right beside it (then only `percent`).
- The bar is `aria-hidden` unless it gets a `label` - only where its number is nowhere in words. Never both.
- A script's target goes in through `fill` and moves `style.width`.
- Predictions, rank share, charts, difficulty / skill colours, the level ring and medals are not progress bars.
