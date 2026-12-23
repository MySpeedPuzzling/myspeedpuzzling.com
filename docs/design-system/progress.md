# Progress: how far something is

Your level, the next medal, how much of a box you have solved. One partial (`templates/_progress.html.twig`), one style file
(`assets/styles/_progress.scss`), the same bar on every page. Jan's pick of 2026-12-23: one thicker bar, the number always
beside it.

## The rule

- The name on the left, the number on the right, the bar under them, at most one small line below ("180 XP to level 15").
- **The number is always there as text.** A bar alone is only a guess.
- **Coral is about you, grey is not.** Another player's profile or medal, how many puzzlers a puzzle has: grey.
- Never green, orange, red or blue. "Full" and "done" are words; a bar that is reached is simply full.
- 10 px high; `small` (6 px) only in a cell or in a row of a list, where the number stands under it or beside it.
- A page that already says the number right there passes only `percent`: a number is never printed twice.

## For screen readers

The bar is hidden from them, because the number is read as text. Only a bar whose number is nowhere in words (a file on its
way) gets a `label`: then it is a `progressbar` with a name and a value. Never both.

## A script that moves the bar

It finds the filled part by its own attribute, given in `fill`, and sets `style.width` (the stopwatch's goal, the closest next
steps that fill when they are seen).

The level bar on the page after a result (`.recap-bar`, `_xp-recap.scss`) has the same look but its own element: it runs from
where the level was to where it is, and marks what this result added.

## Not this part

Bars that compare or measure instead of saying how far something is: what we predict (`insights/estimate/_range_bar`), a rank's
share (`_rank_share`), the charts of statistics and Insights, difficulty and skill in their own colours, the country cup. The
level ring and the medals keep their colours.
