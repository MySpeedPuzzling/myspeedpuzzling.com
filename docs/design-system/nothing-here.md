# Nothing here, one thing to say, for members only

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
The rules: "The Nothing Here Rule", "The One Thing Page Rule", "The Glass Rule". Why:
[decisions](decisions/messages-and-states.md#when-there-is-nothing-or-not-yet).

In all of them: one button, and at most one quiet underlined way beside it ("The One Button Rule").

## An empty list

`_nothing_here.html.twig`: a small icon in two colours, one sentence and one coral button that helps, in the middle, right under the top of
the page. No card, no frame.

- Never drawn rows, frames or bars, also not faint ones: grey shapes mean only "still loading" ([loading.md](loading.md)).
- One icon per page, the same one when the list is empty and when a filter or a search leaves nothing. A page with an icon of its own in the
  menu hands that one over (the heart on the wishlist, the star on the people you follow, the bell on notifications), the others take
  `puzzle`, `time`, `team`, `event`, `offer` or `photo`. It has a filling: `unsolved`, `unlisted` and `insights` are plain lines, their pages take
  `puzzle` and `time`.
- The icon is 44px, the sentence 18px. In a window or as one of several parts of a page (`small`): 32px and 16px.
- While the keyboard is open in the iPhone app the icon steps aside: under a search field it leaves about 100px above the keyboard. On Android
  it stays: the button is in view with it, and the page's height is no sign there, it changes twice while the keyboard comes.
- The words invite ("Which puzzle would you love to have?"), they never say "empty".
- Somebody else's list says one sentence, no button.
- Everywhere the same part, also where a page has only one sentence to say (`NothingHereGuardTest`): never a grey line or a card of the page's own.

## A filter or a search that leaves nothing

`_nothing_found.html.twig`: the same look. "Nobody fits all 3 filters" with "Clear all" (the filters, never
the typed words or the order), "Nothing found for “…”" with one hint and the way back. Both at once: "Clear all", and "Clear the search"
underlined.

**A search in an own list that finds nothing** is read above a phone's keyboard: what stands between the count and the rows and is about the
rows alone (the links of a collection, "Display", "Estimates for": `data-collection-filter-target="aboveRows"`) steps back while something is
typed and nothing is found, and is back with the first row that fits or the emptied field. Everywhere, never by the keyboard, so nothing
moves when that comes or goes; the field, the pills and the count keep their places. With filters alone they stay. A new line there gets the target.
In the iPhone app the sentence is in sight then; its button may lie under the phone's bar, and the × in the field does the same.

## The open list of a picker

One plain line where the rows were (`.no-results`): "Nothing found for “…”", no drawing, no hint, no button. A picker that takes a new name
has "Add as a new …" there instead. Nothing is said while the list is still coming or after it failed: then it is not known.
A picker on a text input gets it from the input's `data-list-nothing-found` (`assets/tom_select_nothing_found.js`).

## A small part of a page

Comments, photos, a day of the calendar, the bell: one quiet line with its icon, nothing in the middle, no box (`_status_line.html.twig`). A link in it only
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
