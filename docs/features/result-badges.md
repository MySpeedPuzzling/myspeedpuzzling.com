# Result badges: one pill for a result's attributes, plain text for its facts

Jan, 2026-12-09: "the unboxed and first try should be more noticeable … do it as outline with this color … it should be
unified to match it everywhere", and "always put the unboxed/first try and other badges like this to the left - it is
more important/useful info than this → it steals the attention". He picked variant D of the proposal (pills for the
result, text for the facts).

## The rule

A row about a result shows two kinds of things:

- **Attributes** - what the result *is*: 1st try, Unboxed, Relax / relay, Solved N×, the pair/team, photos, needs
  verification. They are **pills** (`templates/_result_pill.html.twig`, styles `assets/styles/_result-pills.scss`), and
  they come **first**, always in this order. One exception: on phones a row of a list of results
  (`result-row.md`) starts with "needs verification", because its end may not fit.
- **Facts** - what the result *achieved*: rank on the puzzle, personal best, puzzle record, milestones, brand count, a
  prediction. They are **icon + grey text** (`.result-fact`, regular weight) **after** the pills; a win (record,
  personal best, a top-3 rank) gets a small coral (`$primary`) icon - the only colour a fact has. Never a pill.

Only the attributes have a shape, so they are what the eye lands on; the facts read like a caption. On a narrow screen
the row wraps: the pills come first and never break inside (a team's name may wrap inside its pill), a long fact wraps
as text. The event of a result stays a line of its own under the row (`_competition_badge.html.twig`).

## The pill

| Kind | Look | Icon | Words |
|---|---|---|---|
| 1st try | 1.5 px `$info` outline, 10 % `$info` tint, ink #0f65bd | `own_icon('first')`, the target | `first_attempt` ("1st try", "1. pokus" …) - everywhere, also the feed |
| Unboxed | 1.5 px `$warning` outline, 10 % `$warning` tint, ink #aa4d0e | `own_icon('unboxed')`, the crossed picture | `unboxed` |
| Relax, relay, Solved N×, team, photos | 1.5 px `$gray-400` outline, white, `$gray-700` | `own_icon('relax')`, `bi-arrow-repeat` (a relay only), `own_icon('times')`, `own_icon('pair')` for two people and `own_icon('team')` for more (the partial's `pair`), `own_icon('photo')` | `badge.relax`, `relay_result.badge`, `puzzle_times.leaderboard.attempts`, the team's name, the count |
| Needs verification | dashed 1.5 px `$gray-600` outline, white, `$gray-700` | `bi-hourglass-split` | `badge.suspicious` ("Verification needed"; My activity keeps "Awaiting verification") - never the orange of Unboxed, never "suspicious" |

11 px in ranking rows (the rows' 14 / 12 / 11 px scale), a size up in the feed.

**Why the inks:** the theme colours fail as text - white on `$warning` (today's filled Unboxed) is 1.94:1, white on
`$info` 2.22:1, `$warning` / `$info` / `$primary` as text on white 1.94 / 2.22 / 2.82:1. The inks keep each hue and are
darkened (HSL lightness 70 % → 36 % for Unboxed, 70 % → 40 % for 1st try) until they pass WCAG AA (4.5:1) on every
surface they meet:

| Ink | white | own tint | striped row #f9fafb | own row #f0ecfb |
|---|---|---|---|---|
| Unboxed #aa4d0e | 5.56 | 5.21 | 5.32 | 4.79 |
| 1st try #0f65bd | 5.81 | 5.38 | 5.56 | 5.00 |
| grey `$gray-700` #4b566b | 7.39 | - | 7.07 | 6.37 |

The outline stays the bright theme colour: it is decoration, the word carries the meaning.

**Icons:** Unboxed is the crossed picture of our own set (`docs/design-system/icons.md`): solved without the picture on the box.
A crossed eye means hidden; a box (`own_icon('box')`) means "your copy" (owned puzzle) and reads as "with the box" - never for Unboxed;
The 1st try is the target of the same set. The gap to the fastest time in the leaderboard's time cell is the crown, a personal
best the lightning.

## Where

- The lists of times, a puzzle's and Records (`times/_pills`, `times/_facts`, `list-of-times.md`): only 1st try and Unboxed keep their pill, the
  other facts have no frame, attempts are "5×".
- Compare's table (`player-comparison.md` "The table"): the 1st try is its target alone, explained once above the table; in words
  only where nothing follows it in the line.
- `_leaderboard_time_badges.html.twig` - recent activity, profile results (`_player_solvings`), the result detail. 1st try
  is the first pill of the row - no longer under the date in the time column. The profile's rank (`_rank_chip.html.twig`) and prediction go in through `facts`, after
  the pills.
- Relax / relay in the time slot of recent activity, profile results and the pair/team page; Relax's ×N and the camera
  in "Solved in relax mode".
- The feed's fact line (`home_feed/_facts.html.twig`): pills first (1st try, Unboxed), then the facts as text; its Relax
  in place of the time (`home_feed/_time.html.twig`).
- The switches of the forms that ask for them (`form/_choice.html.twig`, `docs/design-system/forms.md`): add and edit a result, a
  hidden result, the first try of a My data row. The pill stands before the words, at the feed's size.
- Notifications, "Review your results" (`review_results/_set`, the first-try conflicts `first_try/_conflicts`), My activity, Compare (`comparison/_cell_meta`), the
  pair/team page.
- A team's name on event results and standings (`round_results/*`, `standing/*`, `event_parts/_results_preview`) is the
  same grey pill (`result-pill result-pill-neutral result-pill-wraps`), also in the standings embed (`standing_embed.scss`
  imports `_result-pills.scss`).

Not pills: the round setting "Unboxed" (a competition rule, not a result's attribute), the admin case cards, e-mails,
the activity calendar's ★.
