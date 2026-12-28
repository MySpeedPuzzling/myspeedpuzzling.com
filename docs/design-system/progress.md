# Progress: how far something is

Your level, the next medal, how much of a box you have solved. One partial (`templates/_progress.html.twig`), one style file
(`assets/styles/_progress.scss`), the same bar on every page. Jan's pick of 2026-12-23: one thicker bar, the number always
beside it.

## The rule

- The name on the left, the number on the right, the bar under them, at most one small line below ("180 XP to level 15").
- Name and number share one line as long as both fit; a long name takes the line for itself and the number stands under it.
- **The number is always there as text.** A bar alone is only a guess.
- **Coral is about you, grey is not.** Another player's profile or medal, how many puzzlers a puzzle has: grey.
- Never green, orange, red or blue. "Full" and "done" are words; a bar that is reached is simply full.
- 10 px high; `small` (6 px) only in a cell or in a row of a list, where the number stands under it or beside it.
- A page that already says the number right there passes only `percent`: a number is never printed twice.
- A small grey `icon` before the name only where the same thing has it elsewhere too. Today: a puzzle's five traits.
- `words` say what the number means ("Skill matters somewhat"): a line of their own under the name on every width, the number
  quietly at its end.

## For screen readers

The bar is hidden from them, because the number is read as text. Only a bar whose number is nowhere in words (a file on its
way) gets a `label`: then it is a `progressbar` with a name and a value. Never both.

## On its way: uploads and imports

The name says what happens ("Uploading…"), the number how far ("60 %", "412 of 680"), a small line that the page may be left.
While nobody knows how far it is (a file is checked, a photo is saved) the script adds `progress-line--moving` and takes the
number away: a part of the bar runs, the words say what happens. With less motion asked for it stands still; only over a photo,
which has no words, it goes on. The import's two bars are moved by `data_import_upload_controller.js` and
`data_import_adding_controller.js`. A photo's bar is built by the script itself: `progressLine()` of `assets/progress_line.js`
(the add form, the result's photos, the feedback's pictures; `progress-line--photo` puts it over a small photo on white) and
`copy_photos_controller.js`, whose tiles also carry the number.

## Steps

Steps that can be opened are circles with numbers (`templates/_steps.html.twig`, 34 px in a 44 px target), under them the name
of the step and "Step 3 of 5":

| Step | Look | Said without colour |
|---|---|---|
| done | grey, the line after it coral | a tick |
| where you are | filled coral | `aria-current="step"`, the name below |
| something waits for you | coral edge | "2 waiting" under it |
| later, can be opened | grey edge | its number |
| can not be opened yet | light edge, grey number | no link |

When several steps wait, or more than 999 answers, the words stand in one line below as links ("Check: 2 waiting"): under the
circles they would run into each other. The step you are on never says how much waits, its page does.

Both wizards (`event_wizard/_steps.html.twig`) use the row on a phone, without links because leaving a step does not save it
(`closed` says which steps are still ahead), and the same marks under each other with links on a computer. With
six or seven steps at 320 px the targets get up to 2 px narrower, the circles stay.

A list that explains the same steps in words ("Where you are" of an import) has the same marks small and without the number
(`step-row__mark--small`): grey with a tick, coral edge where something waits, light edge for later.

## On the organisers' pages

Grey as well: results entered, nights published, places taken (`organizer/_progress.html.twig`, the results overview, the
registrations by round), the weeks of a league. A round without a free place says "Full". The Results desk still draws its own.

## A script that moves the bar

It finds the filled part by its own attribute, given in `fill`, and sets `style.width` (the stopwatch's goal, the closest next
steps that fill when they are seen).

The level bar on the page after a result is this bar too (`class: 'recap-bar'`): it runs from where the level was to where it
is, and marks what this result added. Both places stand as `--from` and `--to` (0 to 1) on the row around it (`_xp-recap.scss`,
`_result-page.scss`).

## Not this part

Bars that compare or measure instead of saying how far something is: what we predict (`insights/estimate/_range_bar`), a rank's
share (`_rank_share`, though coral is about you there too), the charts of statistics and Insights, the levels of difficulty and skill in their own colours, the country cup. (A puzzle's
traits - Memorability, Predictability - are this bar, in grey: no trait is good or bad.) The
level ring and the medals keep their colours.
