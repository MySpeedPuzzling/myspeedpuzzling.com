# Numbers at a glance: a few numbers before a list

"How many, how fast?" answered before you read anything: the statistics' four numbers, your week. One partial
(`templates/_numbers.html.twig`), one style file (`assets/styles/_numbers.scss`), the same look on every page. Jan's pick of
2026-12-23: one white card, your own number first.

## The rule

- One white card with the soft shadow, thin lines between the numbers. Never a box per number, never a grey tile.
- Inside a white card (a section of Insights) `bare: true`: the thin lines only, no card in a card.
- A number has its label with an icon above it and at most two lines under it: a note and the change.
- **Your own number comes first**, pale coral with a coral edge: on a line of its own over the others on a phone and in a side
  card, first in the row where there is room for all (up to three others). It may lead to its place in the list below: a tap
  anywhere on it, the word is underlined under a mouse.
- A number about one thing may show its `picture`, left of the number and its line, with the label above both
  (Records on the Statistics page: the puzzle solved most). The link around the name takes a tap anywhere on it.
- Two to four numbers. Five or more, or a number with a list of its own, is a table or another part.
- On a phone two by two (three stay side by side), on a wide page all in one row. Four with a long one among them
  (a range of times) stay two by two at every width: `by_two: true`. Three with long labels or
  very large numbers take it too: two and one on a phone, one row where there is room. It follows its own width, so it also fits
  a side card.

## The change against another time

Green `#17714a` (`$success-ink`) for more, red `#a8393b` for less (Jan, 2026-12-23), grey for the same. Never by the colour alone: an arrow
stands before it, a screen reader hears "Up" or "Down", and the words say what it is compared with. Only on amounts (puzzles,
pieces, hours, days). A solving time gets no colour: more is not better there.

A number that is a change itself ("↑ 5 %", Insights' form against a year ago) has the same green or red on the number:
`direction: 'up'` for better, `'down'` for worse. Its arrow and the words "faster" / "slower" stay.

Where the change is for members only, a page leaves `change` out for everybody else - it never sends the number to hide it.

## The icons

One meaning, one icon ([icons.md](icons.md)); `_numbers.html.twig` has the list.

| `icon` | For |
|---|---|
| `puzzle` | puzzles solved. Not `solved`: that one says "**I** solved it" and is never a count |
| `pieces` | pieces |
| `time` | hours of puzzling |
| `cal` | days |
| `streak` | a streak |
| `best` | your best time, on your own line |
| `place` | the fastest time; the place on the MSP Rating ladder (the profile's card) |
| `stat-med`, `stat-avg` | median and average: the statistics' own signs (`public/stat-icons-sprite.svg`), used for them everywhere |
| `team` | puzzlers: how many people |

A page that needs another one adds it to that list and to this table. Numbers without a drawing of their own (supporters and
money on the referral page) go without: all of a card have an icon, or none.

## Not this part

The one big answer of the "How long does it take" guides (`guides/_scoreboard.html.twig`; the numbers under it are this part), the rows of facts on a result, the numbers of an organiser's page.

The Players page's facts (`components/Players/Facts`): up to nine numbers in a strip that slides on a phone, each on the shared
grey tile, the first one larger. Their change is the one above (`.numbers-change`). No coral there: pale coral is your own number.
