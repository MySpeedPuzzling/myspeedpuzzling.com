# Nothing here, one thing to say, for members only

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The Nothing Here Rule", "The One Thing Page Rule", "The Glass Rule". Why:
[decisions](decisions/messages-and-states.md#when-there-is-nothing-or-not-yet).

In all of them: one button, and at most one quiet underlined way beside it ("The One Button Rule").

## An empty list

`_nothing_here.html.twig`: a faint drawing of its rows that fades out, over its end one sentence and one coral button that helps.

- Dashed frames that stand still, never filled shapes: those say "still loading".
- The words invite ("Which puzzle would you love to have?"), they never say "empty".
- Somebody else's list says one sentence, no button.
- Where other lists follow on the same page the drawing is one row (`short`).

## A filter or a search that leaves nothing

`_nothing_found.html.twig`: one row only, so the button stays above the keyboard. "Nobody fits all 3 filters" with "Clear all" (the filters, never
the typed words or the order), "Nothing found for “…”" with one hint and the way back. Both at once: "Clear all", and "Clear the search"
underlined.

## The open list of a picker

One plain line where the rows were (`.no-results`): "Nothing found for “…”", no drawing, no hint, no button. A picker that takes a new name
has "Add as a new …" there instead. Nothing is said while the list is still coming or after it failed: then it is not known.
A picker on a text input gets it from the input's `data-list-nothing-found` (`assets/tom_select_nothing_found.js`).

## A small part of a page

Comments, photos, a day of the calendar, the bell: one quiet line with its icon, no drawing, no box (`_status_line.html.twig`). A link in it only
when the way on is not already beside it. A later page whose entries are all gone says it the same way: "Nothing more here."

## A page that says one thing

`_one_thing.html.twig`: a private list, a dead link, a used voucher, an error (with its drawing instead of the icon). A big thin icon, what
happened, one sentence what it means for you, one coral button that helps.

- In the middle, no card, no notice box, 460px wide on a computer.
- A tick is green, a warning orange; a fact worth keeping (how long a link works) is one small line.
- The words blame nobody and give nothing away. No way back: the apps have theirs.

## For members only

`members_only/_glass.html.twig`, which takes no data (`MembersOnlyCanaryTest`): made-up shapes, blurred, the words and one button below.

- Never real data behind it, never numbers one could read.
- One lock per section. In small places a lock and "Members".
- A person's own true count in plain words may invite.
