# Links and names

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#colors), this page has the sizes, the states and the exceptions.
The rule: "The Link Rule". Why: [decisions](decisions/icons-colours-words.md#colours).

- **Leads further:** `coral-ink`, darker under the mouse (`$link-color`, never typed again). In running text it has a line under it, by
  itself (`_links.scss`); alone on its line it has none and gets `text-decoration-none`. Words outside a paragraph that stand in a sentence
  give theirs `link-underline`.
- **The quiet link:** dark with a line: a side way beside facts or beside a red link, in a page head, a notice or a hint ("Puzzle
  page" in a round, "Used at", "Report gallery"). Never in running text. The part it stands in does it, or `.link-button--quiet`.
- **A name is neither:** people, and puzzles in a row, are `ink` without a line (the flag or face beside it says it is a person), in a
  sentence and in a page's head medium (500), so it is seen among grey words. `player_card()` does it, a name without a card gets
  `name-link`.
- **Leaves the site or the app:** the line or button ends with `bi-box-arrow-up-right`; › means it goes on inside.
- A tag, a button, a tab, the breadcrumb, the footer and "Show all ›" keep their own look.
- A word that does something is a `.link-button` ([buttons.md](buttons.md)). `LinkColourGuardTest` finds a link with a colour of its own.
