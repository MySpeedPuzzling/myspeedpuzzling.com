# Labels: a small word that says what a thing is

"For sale", "Waiting", "Reserved", "Private", "New". One partial (`templates/_label.html.twig`), one style file
(`assets/styles/_labels.scss`), the same look on every page. Jan's pick of 2026-12-23: a thin grey line, coral only for
you.

## The rule

| Look | Means | `kind` |
|---|---|---|
| a thin grey line on white | a fact about the thing | every other kind, or none |
| a thin coral line, darker coral words | about **you** ("This phone", "Last used" on the sign-in page, "Reserved for you"), or what comes next ("Next" on a series page) | `you` |
| solid coral, white words | **new for you** | `new` |
| a grey number | how many | `count` |
| a white number on coral | how many wait for you | `unread` |

No green, orange, blue or red: the word says whether something is good or bad, its icon helps. So nothing is told by the
colour alone, and a page full of offers stays calm.

## The kinds

The icon and, where the meaning has only one name, the words come from the partial.

| `kind` | Icon | Words |
|---|---|---|
| `sell`, `swap`, `both`, `free` (a listing's type) | `price`, `swap`, `swap`, none | `marketplace.listing_type.*` |
| `condition` | `condition` | given |
| `waiting` (nobody answered yet, not final yet) | `wait` | given |
| `draft` (only its team sees it yet) | `edit` | `events_page.tag.draft` |
| `done` (agreed, final, sold) | tick | given |
| `closed` (declined, withdrawn, expired, gone) | cross | given |
| `reserved` (for somebody else; for the one who looks `you` with `icon: 'saved'`) | `saved` | `marketplace.reserved_label` |
| `solved`, `unsolved`, `collection`, `wishlist`, `ordered`, `offer` (a puzzle and you) | `solved`, `puzzle`, `list`, `wish`, `ship`, `offer` | `status.*` |
| `lent`, `borrowed` | arrow out, arrow in | `status.*`; given where it says to whom |
| `owned` (you have a copy) | `box` | given |
| `ships` (ships to you) | `ship` | given |
| `private` (only you, not shared, hidden until ...) | `hidden` - never the lock, that is "members only" | given |
| `partner` (looking for a partner, a group that needs more) | `pplus` | given |
| `event` (belongs to an event, somebody goes there) | `event` | given |
| `extra_time` (a result in an online round's extra time after the limit) | `time` | `extra_time.tag` |
| `offline` (a result recorded with a camera before the round and checked by a host) | none | `solved_offline.label` |
| `live` (it is happening now) | the pulsing red dot | `events_page.when.live` |
| `new` | none | `new_badge` |
| none | none, or `icon` with a Bootstrap glyph | given |

"Free" has no icon: the present of our set means referrals ([icons.md](icons.md)). The tick, the cross and the arrows are
Bootstrap glyphs, our set has no drawing for them.

A list of the player's own (`puzzle/_badges.html.twig`) keeps the icon and the colour they gave it: `icon` + `icon_color`,
the only colour a label takes from outside. It is their choice, not a meaning.

`puzzle/_badges.html.twig` and `puzzle/_status_pills.html.twig` are the statuses of a puzzle for the player who looks. Each
pill of the first carries `data-status`; inside a `.puzzle-row` the solved and the wishlist pill are hidden, the picture has
the tick or the heart there (`_puzzle-row.scss`). Styles and tests find a status by it, never by a colour.

## A state that needs somebody

An import that could not be read, a sign-in that failed, "EAN missing": the same grey line, with the icon that says it
(`icon: 'bi-exclamation-triangle'`, `'help'` for a question that waits for an answer, `'bi-upc'`); "Check first" needs none, and never an open eye, that means
"everybody sees it". The word asks for help, not a colour. Inside a form it is a notice, not a label: `_notice.html.twig` with `inside` (a result that needs verification).

## Where a fact is no label

A fact that belongs to a page's name stands on the quiet line under it (`_page_head.html.twig`, `facts`: "500 pieces · Last 24
months"; a guide's "Updated ..."), a player's code on the line under the name, both without a pill. In a list of people a label says what they do (goes to
events, swaps - "Quiet in the last 30 days" beside them is plain grey words, it says the opposite) or how they compare with you ("Similar to you" is coral, "Faster" and "Slower" are grey).

## A label that leads somewhere

`url` puts a link around the label: an arrow after the words, a line under them on hover, 44px high to hit ("On
marketplace", "asked", "For sale here" on a puzzle people bring to an event). `attributes` and `class` are then the link's. Links under each other
need enough distance for their 44px (`wishlist/_availability_chips.html.twig`).

## An event

`event_parts/_row_tags.html.twig` (agenda, series, organization) and `_archive_line.html.twig` (past events). "Going" is about
you: coral with a tick. "Draft", "Waiting for approval" and "looking for a partner" have the kinds above, "Registration
open" a tick, "Live now" is `live`; everything else (Registration, Full, Recurring, who can enter, Solo / Pairs / Teams) is a
plain fact. The `ev-tag-<type>` class around a label is only a name for tests and scripts, it has no look. "48 results" of a
past event is no label: the cup and the number at the end of its line (`event_parts/_line_results.html.twig`), a link on a
series or organization page. On a card of "Your events" (`events/_your_event_mark.html.twig`) "Following" is
grey, only "Going" is coral.

## The pages where organisers manage

The same labels, and coral means **it waits for you**: "2 people waiting", "Rejected" (with a cross), "Entered, not published",
"No puzzles yet", "Not saved", "No division", a row of an import that needs a choice. Everything else is grey, also what waits for
us ("Waiting for approval", the hourglass), what is a choice of theirs ("Does not count") and what is done ("Published", "Paid",
the tick). "Today" has the calendar (`icon: 'cal'`), "Not offered", "Hidden" and a secret puzzle the crossed eye (`private`), "New"
and "Removed" of an import a plus and a minus.
A summary of counts ("1 new · 2 updated") is a line of facts in normal size (`.facts-line`), not labels. The head of a page (`organizer/_header.html.twig`) takes the label's inputs as `pill`.

## On a photo and in small places

A label may lie on a photo (the cover, "Hidden from the event"): it is white inside, so no dark or coral ground is needed.
The page's class only says where (`gallery-cover-mark`, `ep-team-mark`, `result-photos-cover`).
A small photo gets a short word ("Not shown yet"); the whole sentence is there for a screen reader
(`event_photos/_labels.html.twig`), and the page says it once in full above the photos.

The example photos under a photo field (`puzzle/_photo_help.html.twig`) say "Wrong" with a cross, "OK" and "Perfect" with a tick: the word and
its sign tell them apart, not a red, blue and green ground. There the label stands under the photo: on one 77 px wide "Incorrecto" broke in two.

"New" has two looks, by whom it is about: coral where something is new for the one who looks (their own achievement, a brand
they solved for the first time), grey where it is a fact for everybody (an achievement of the newest drop, a puzzler's first
result). "Qualified" in a table is a short "Q" with the whole word for screen readers, the legend below explains it.

PHP that builds a row (the list of events, `CompetitionChoicesBuilder`) renders `_label.html.twig` itself; `LabelGuardTest` finds
a pill written there by hand.

A script that builds a row itself (`comparison_add_controller.js`, `result_photos_controller.js`) writes the same markup:
`<span class="label-pill"><span>words</span></span>`. Where the label has an icon the page holds it in a `<template>` and the
script copies it (`my_data_edit_controller.js`).

## On which ground

A label is white inside on every ground, so its words read the same on a white card, on the grey page and in the pale
coral row that is yours: grey 7.4 : 1, coral 5.2 : 1. A grey number has no ground of its own and still has 5.4 : 1 on the
grey page and 5.3 : 1 on the coral row. The dark theme of an embedded standing turns the label dark (`standing_embed.scss`).

The room of a font's glyph (the tick) is a least width, never a fixed one: the app's large letters draw it larger and it stood on the word.

A long text wraps inside its label. "New" never does, and neither does a label that stands alone in a table's cell.

A page may only place a label (a margin, a corner). One exception: the "New" on the compare icon of a player's header is a
size smaller, a whole one would cover the icon.

## Not a label

`tests/LabelGuardTest.php` holds the whole list, every place with its reason; a new pill of a page's own fails there.

- A result's 1st try, Unboxed, Relax and so on: `_result_pill.html.twig` ([result-badges.md](../features/result-badges.md)).
- The mark of a members-only part: `members_only/_tag.html.twig`.
- A colour that carries data: a difficulty, a calendar's legend.
- Achievement Points (amber, `ap-chip`) and the level (indigo, `xp-level-chip`): each has its colour so nobody mixes them up; the
  facts on a medal's own sheet (`medal-chip`, its rarity has a colour) belong to the medals. The highlight on the reveal card of the
  last piece (`xpl-highlight`) is part of that celebration, in its indigo.
- Brands and numbers of pieces are places to go on to, a list with thin lines (`_place_links.html.twig`). Events that lead to a list
  of puzzles are not drawn yet, they keep their look.
- "New" beside ▲ and ▼ (a place on the ladder, a popular puzzle): the third value of a movement, plain words in its place.
- The admin pages, and the pages of an online event with the Results desk (`mng-pill`, `docs/TODO.md`): they keep their look for now.
- A puzzle on the sheet that asks to borrow it: it has buttons of its own, to move it or take it out.
