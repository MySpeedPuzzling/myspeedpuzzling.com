# Folds: what opens on a tap

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rule: "The Fold Rule". Why: [decisions](decisions/controls-and-forms.md#windows-and-the-page-around-them).

`templates/_fold.html.twig` builds every line that opens; its inputs are in its head comment. A line is at least 48px high, 500,
with the arrow at its end. The whole line opens it, an open one stays open. No link or button in the title. A page writes no
`<details>` of its own. Several in a row stand in a `.fold-list`: lines between them, edge to edge on a phone, never a card each.

- **How wide:** a page of questions is one column of 720 px in the middle, its name on one line and the button below it
  (`.fold-page`). Questions on a wide page are 720 px under their title (`.fold-list--column`), beside a side column they fill their
  own. Rows and cards inside a fold take the whole width (`wide`)
- **What stands in the line:** how much is in it, quiet before the arrow (`count`); labels before the count (block `state`), on a phone
  both on a line under the title
- **A whole card that folds** (`card`) opens by its first line; what it sums up is seen while closed, quiet words (`note`) or a
  bar (block `under`)
- **A part of a page that folds** is the same line, in a `.fold-list` of its own. Inside a card it is "tell me more"
- **"Tell me more"** inside a text (`more`; `less` = "Less" while it is open) is as large as the text it belongs to: `fs-sm` on it in small
  text
- A menu, a form and "Show 7 more" are not folds. They stand in `FoldGuardTest` with a reason
- **Beside the line:** the way out of a card that folds stands beside its line, never in it
- **The text around questions** ends where they end
- **The light grey head** of an open line: only in a list of folds that each hold rows of their own (weeks, teams), so it stands
  out from them
- **The words of "Tell me more"** have the arrow right behind them, are 44px high and never coral. "More" becomes "Less" while it is open, a
  question keeps its words
