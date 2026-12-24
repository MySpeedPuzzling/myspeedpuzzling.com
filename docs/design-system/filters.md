# Filters above a list: each one a pill

Jan's pick of 2026-12-23. The same row on every page: the search first, on its own (`filters/_search.html.twig`), then the filters,
each a pill (`filters/_bar.html.twig`, `_pill.html.twig`, `Value\FilterPill`, `assets/styles/_filters.scss`). The sort is no filter
and stands apart. Pages move to it one by one; first the participants of an event, then the puzzle database, the marketplace
and "What should I solve next?" (2026-12-24), then the leaderboards and a puzzle's times.

## The rule

- A filter that is on is pale coral with its icon solid and a ×, and stands before the others. The word stays the same.
- A yes/no filter is the whole pill: one button with `aria-pressed`, the × is only drawn. Where the filters are the page's address it is a link with `aria-current="true"` while on - no `role="button"`, a link does not react to the space bar. Never a button in a button.
- A phone shows one line that slides sideways, a computer wraps it. 36 px high, 44 px to the finger; in the Android app
  8 px corners and 48 px.
- A filter with a choice in it (`FilterPill::opens()`) is a button while nothing is chosen. Chosen
  (`FilterPill::chosen()`) it is two buttons side by side in one frame: the words open it again, the × takes the choice away.
- Nothing to filter, no filters: a list or a chart with nothing in it shows none, unless one that is on took it all away.
- In a card the place gets `filter-place--card`: the row slides to the card's edges, not past them.
- No loading sign in the row: a pill shows its new state, the list below says that it is loading.

## "Filters": every filter once

`filters/_sheet.html.twig` holds every filter of the list as a part (`_part.html.twig`), so a Live model is bound once.
"Filters" opens all of them, a pill only its own part. `filter_sheet_controller.js` drives both; the row and the sheet stand
together in one `<div data-controller="filter-sheet" class="filter-place">`.

- **A phone, and the apps at every width:** a sheet from the bottom, "Clear all" and "Show 25 puzzles" at its foot. ×, Escape,
  the page behind it, a pull down and Android's Back close it. No keyboard comes up by itself.
- **A computer (from 992 px):** a small panel under the pill. It stays where it opened while the chosen pill moves to the
  front. The cursor stands in the field of a single opened filter. Escape or a click beside it closes it. So does a click on
  another pill, a × or "Clear all"; a pill with choices of its own moves it there. Escape closes an open list of names first.
- A short filter lies open, a long one (`line: true`) is a line with what is chosen; a tap opens its field under it.
- One of a few choices (`_choices.html.twig`) lies open like the numbers of pieces; "Any" takes it away.
- A yes/no filter is a line with a switch (`switch: {id, model, on}`, in a form
  `{id, name, on}`), the same one that is a whole pill in the row.
- **Filters that are the page's address without a Live component** ("What should I solve next?"): the sheet is a GET form
  (`form`), its button sends it and stays in sight in the panel on a computer too, because nothing counts before that. A chosen
  pill's × (`FilterPill::chosen(removeUrl:)`) and "Clear all" (`clear_url`) are links with `rel="nofollow"`,
  and so is a whole yes/no pill (`FilterPill::link()`). On a board (Records, Level) one tap is enough: `at_once` sends a choice
  made under one pill, only the sheet with all of them has "Show". Own dates always wait (`data-filter-waits`).
- A chosen country has its flag instead of the icon (`FilterPill::chosen(flag:)`).
- A filter for members (`locked: true`) is a line with the small padlock that opens the members-only window. Its options and
  values are not in the page.
- "Clear all" empties the filters, never the typed search and never the sort. On a phone it stands beside the count, on a
  computer at the end of the row. While nothing is found it stands only in the empty place (`_nothing_found.html.twig`), so
  there are never two in view.

The count of the list and its sort (`_sort.html.twig`) share the line under the row. The sort's button shows the order's name
and says "Sort by: ..." to a screen reader. The search can have the barcode scanner (`scanner`).

## Back brings them again, a fresh visit starts empty

A filter is in the address (`url:` on the Live property, a short name in `UrlMapping`), so Back shows the list as it was left. It
is never kept anywhere else.

- **An address can be typed or sent.** A filter for members is dropped in the component before the query, never only hidden in
  the template, and an id that the page does not have is dropped too (`CompetitionParticipants::populate()`,
  `CompetitionParticipantsFilterTest`).
- Never in the address: what is private (own fields, somebody's collections).

## Members only

Where every filter of a list is for members (an event's participants), everybody else sees one "Filters" pill with the padlock
(`locked: true`). It opens the members-only window. Colours that mean something else, like the rounds of an event, are not pills
of this kind and keep their look. A yes/no filter that everybody has stands beside the locked pill (`free`: "My pairs only" on a
puzzle's times).
