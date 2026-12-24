# Filters above a list: each one a pill

Jan's pick of 2026-12-23. The same row on every page: the search first, on its own (`filters/_search.html.twig`), then the filters,
each a pill (`filters/_bar.html.twig`, `_pill.html.twig`, `Value\FilterPill`, `assets/styles/_filters.scss`). The sort is no filter
and stands apart. Pages move to it one by one; first the participants of an event (2026-12-24).

## The rule

- A filter that is on is pale coral with its icon solid and a ×, and stands before the others. The word stays the same.
- A yes/no filter is the whole pill: one button with `aria-pressed`, the × is only drawn. Never a button in a button.
- A phone shows one line that slides sideways, a computer wraps it. 36 px high, 44 px to the finger; in the Android app
  8 px corners and 48 px.
- No loading sign in the row: a pill shows its new state, the list below says that it is loading.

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
of this kind and keep their look.
