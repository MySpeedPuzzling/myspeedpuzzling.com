# One result in a list

Jan, 2026-12-23, "Like the puzzle list": a result in a list looks like a puzzle in a list - the picture in its own shape, the
name, the time on the right, and a quiet ⋯ instead of the coral menu on the picture. On phones it runs from edge to edge
(DESIGN.md "The Edge to Edge Rule").

`templates/result/_row.html.twig` is the row, `assets/styles/_result-row.scss` its look, `.result-rows` the class on the
list around it.

## Two looks, one markup

- **Phones (below 576 px): the new row.** The table's cells give up their boxes (`display: contents`) and their content
  joins one grid.
- **From 576 px: the table's row as before**, until its new look is picked. That will be a change of the styles only: nothing in
  the template depends on the width.
- What only one look shows carries `result-row-phone` or `result-row-wide`: the date beside the brand and PPM as the last
  thing of the row (phones), the date and PPM under the time (table). The camera with the number of photos (phones) opens the
  same photos as the small cover under the picture (table).

## What stands where on a phone - four lines as a rule

1. The name and, on the right, the time. Relax and relay are a pill in the place of the time; an unfinished result shows
   "412 / 500 pcs" there.
2. "500 pieces · Brand · 2 Sep". Only the brand is ever cut. A result known to its month or year shows that
   (`data-import/date-precision.md`).
3. The people of a pair or team: two, then "+2".
4. Pills and facts, on one or two lines: needs verification, 1st try, Unboxed, Solved N×, the team, the camera, the
   place, the event, applause and comments, PPM and the estimated finish time.

What keeps it short:

- A long name takes two lines, then "…"; the whole one is in `title` and in the result's window.
- **PPM and the estimate are shown only where the last line has room for them**, each as a whole (`.result-row-spare`: a
  box one line high; what does not fit wraps below it and is not seen). Nothing one can tap ever stands in there.
- "Needs verification" stands first, before the other pills, so it is seen at once (`result-badges.md`). The row is not yellow.
- The share next to the place ("top 7.6 %") and "finished later in …" are in the result's window.
- A row gets a fifth line when it has a two-line name, when a pair or team has more pills than one line holds, and at 320 px with
  many pills. Everything left there can be tapped or is a pill, so none of it is hidden.
- Under a prediction sort "4 % faster" takes the place of the rank.

⋯ is there for whoever may change the result, in a 44 px target (48 in the Android app) at the end of the row.

## Where

- The profile's results, solo, pairs and teams (`_player_solvings.html.twig`).

Tests: `ResultRowTest`, and the profile's own (`PlayerSolvedPuzzles*Test`, `ProfileSocialTest`, `PlayerProfileRenderCharacterizationTest`).
