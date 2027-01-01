# Tables of facts and numbers

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
Why: [decisions](decisions/puzzles-and-results.md#marketplace-lending-and-events). Who solved it and how fast is the
[list of times](../features/list-of-times.md).

Facts and numbers stand in the **small table** (`assets/styles/_small-table.scss`), in a `small-table-card` or inside a card:

- A quiet grey line of column names (12 px), thin lines between the rows, the first column the strongest. No stripes, no
  colour under the mouse, no coloured head (`SmallTableGuardTest`).
- `small-table-numbers`: everything after the first column on the right, digits of one width.
- `small-table-folds`: more columns than a phone has room for. In a narrow card the first two stay, the others follow under
  them as "Half of all solves 2h 36min – 4h 14min", the name from the cell's `data-label` (empty: that cell is left out there). It
  stays one table, so a screen reader hears every cell once: `role` on the table, its row groups, rows, heads and cells, because
  the folded ones give up their table boxes. Four short columns still fit a 320 px phone without it.
- `small-table-short`: a name and one number. From a tablet on it ends at 480 px, so the number stands next to its name
  (the example of XP). Rows with sentences, as the rules of karma, stay as wide as their card.
- `small-table-tight` for many short lines, `small-table-lit` on the row the page is about.
- A table that ranks: the number it is ranked by is the strongest one, `small-table-ranked-by` on each of its cells (the wins in
  Compare's league table). The column's name stays as quiet as the others.
- On a phone at most three columns stand side by side, four when they are short.
- With large letters the numbers leave no room for the name ("C..", "Vereini…" for two countries). Its rows then stand on two storeys: place,
  flag and the whole name on the first line, the numbers under it, in columns with their names over them where there are several (Compare's
  league table in `_comparison.scss`, the Country Cup in `players/_cup.scss`, a league's table of one date in `_league-calm.scss`, all
  with the mixin `large-letters`). `role` on the table and
  its parts, as in a table that folds (`SmallTableGuardTest`). Compare's wide table: the picture over the puzzle's name, no "…".
- Nothing scrolls sideways. On a phone the card runs from edge to edge.
- **What happened** (what a player lent and sold) is no comparison: below 992 px rows that say it as a sentence ("Lent to Noah",
  the day at the right), from there the small table, people in the shared person line (`_history_row`, `_history_person`,
  `_history_puzzle`, `_history_when`; `assets/styles/_history.scss`).
- A sample of a spreadsheet (import guide, results import) slides sideways inside its card: it shows how the file looks.
- The other exception is My data on a computer: one's own data in many columns slides sideways inside its card. The row of column
  names stays at the top; the first column slides away with the others.

- **Rows for what happened, without a picture** (a sign-in, a decision): `happened-rows` in a `small-table-card` where the table has
  no room - what and when on the first line, the rest in quiet lines under it (`assets/styles/_happened-rows.scss`, Recent
  account activity). The table takes over from the width at which its columns fit.
- **Tables that keep a look of their own, on purpose:**
  - What stands on other people's sites: the embeds of a standing and of a league. The same templates take `calm: true` from our own
    pages (`standing/_public_table`, `league/_tables`, `assets/styles/_league-calm.scss`); without it nothing changes there.
  - Tables one works in: the results desk's entry table, the league's puzzle plan. They are forms with fixed heads and keys.
  - Compare: its own matrix with a pinned column, the same person in the same colour everywhere.
  - Online timing's accuracy page: it belongs to the pages of the online studio.
  - Print pages: paper has no hover and no phone.
  - A chart's table for screen readers: nobody sees it.
