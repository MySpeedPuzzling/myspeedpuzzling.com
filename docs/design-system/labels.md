# Labels: a small word that says what a thing is

"For sale", "Waiting", "Reserved", "Private", "New". One partial (`templates/_label.html.twig`), one style file
(`assets/styles/_labels.scss`), the same look on every page. Jan's pick of 2026-12-23: a thin grey line, coral only for
you.

## The rule

| Look | Means | `kind` |
|---|---|---|
| a thin grey line on white | a fact about the thing | every other kind, or none |
| a thin coral line, darker coral words | about **you** ("This phone") | `you` |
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
| `done` (agreed, final, sold) | tick | given |
| `closed` (declined, withdrawn, expired, gone) | cross | given |
| `lent`, `borrowed` | arrow out, arrow in | given |
| `private` (only you, not shared, hidden until ...) | `hidden` - never the lock, that is "members only" | given |
| `new` | none | `new_badge` |
| none | none, or `icon` with a Bootstrap glyph | given |

"Free" has no icon: the present of our set means referrals ([icons.md](icons.md)). The tick, the cross and the arrows are
Bootstrap glyphs, our set has no drawing for them.

## On which ground

A label is white inside on every ground, so its words read the same on a white card, on the grey page and in the pale
coral row that is yours: grey 7.4 : 1, coral 5.2 : 1. A grey number has no ground of its own and still has 5.4 : 1 on the
grey page and 5.3 : 1 on the coral row. The dark theme of an embedded standing turns the label dark (`standing_embed.scss`).

A long text wraps inside its label. "New" never does, and neither does a label that stands alone in a table's cell.

A page may only place a label (a margin, a corner). One exception: the "New" on the compare icon of a player's header is a
size smaller, a whole one would cover the icon.

## Not a label

- A result's 1st try, Unboxed, Relax and so on: `_result_pill.html.twig` ([result-badges.md](../features/result-badges.md)).
- The mark of a members-only part: `members_only/_tag.html.twig`.
- A problem that needs somebody to act (an import that failed, a sign-in that was not you): it keeps its warning colour.
- A colour that carries data: a round's colour picked by the organiser, a difficulty, a calendar's legend.
- The organiser's own state pills (`mng-pill`) and the admin pages.
