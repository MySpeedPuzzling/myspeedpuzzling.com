# Titles: the name of a page and of a part

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The Page Title Rule", "The Plain Heading Rule". Why: [decisions](decisions/controls-and-forms.md#windows-and-the-page-around-them).

## A page's name

`templates/_page_head.html.twig` builds the name and everything beside it; its inputs are in its head comment, the sizes are
`$title-size`, `$title-size-wide` and `$heading-size` in `_variables.scss`.

- **Its buttons:** on phones a row of their own below it, on a computer beside it. Icon + word, quiet, at most three, the most used
  first, the rest behind ⋯. Where the words do not fit, the last button becomes round.
- **A computer has room for a fourth** (`on_computer`): something used often that a phone keeps behind ⋯ - "Pick from this collection",
  the history of loans and sales. It gives way before the others, and its line behind ⋯ is there below 992 px only.
- **One more button** may stand in the title's own line on a phone (`beside`), when it leads to the reader's own things and a row of its
  own would only push the list down: "Manage my offers" on the marketplace.
- **What else belongs to the name** is small: a state (BETA, New, Default) right after it (`state`), facts (whose, how many, Only me /
  Everybody) on one line under it (`facts`, `.facts-line`); where it wraps, no dot is left alone.
- **A sentence or two under it** is `class="page-intro"`: the size of normal words, never Bootstrap's `.lead`, at most about 65 characters
  in a line.

## The name of a part

`templates/_part_head.html.twig`: `heading`, sentence case, at most one quiet thing on its right ("Show all"). The heading and the choices of a
section stand on the page, only its content is in the card. Headings go down one level at a time.

The link stays beside the name, also when the name takes two lines. Only where the name's longest word has no room beside it (very large
letters on a phone) the link goes under the name: a word never breaks in two to make room for a link.
