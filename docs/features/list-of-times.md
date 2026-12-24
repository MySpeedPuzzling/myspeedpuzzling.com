# The list of times

One calm table for "who, how fast, how far behind" (Jan's pick, 2026-12-24). So far a puzzle's times (`PuzzleTimes`); the MSP
Rating, the progress boards, Records and an event's results follow. Not the host's pages, displays, embeds and prints: they
keep `lb-table`.

Code: `templates/times/`, `assets/styles/_times.scss`. What the puzzle page shows and in which order (top 100, one's own row
with its neighbours, "139 more"): `puzzle-leaderboard-chart.md`.

## The look

- One list, three looks by **the width of the list itself** (container queries), not of the screen: beside the puzzle's own
  column a list is 575 px wide on a screen of 992 px.

  | Width of the list | Look |
  |---|---|
  | under 560 px | two lines: name and time, then the facts and the two gaps. One line above explains the two signs |
  | from 560 px | gaps and time in columns, the facts under the name, the date under the time |
  | from 835 px | everything in its column, one line per person; the names of the columns stay under the menu while you scroll |

- On a phone it runs from edge to edge (`list-edge-room`); on a wider screen it is a white card. In our iPhone app the lines
  between the rows start at the face.
- **Behind**: the crown = behind the fastest, the arrow up = behind the one above, on every list the same
  (`times/_gap_sign.html.twig`). In columns the signs stand in the head only. Second place is behind the one above, who is the
  fastest: a phone says the number once.
- **Facts**: 1st try and Unboxed are pills, they always stay. The rest is icons with a word, the most telling first: attempts,
  the pair or team, photos, the event, applause and comments, the date last. What does not fit the line is left out whole,
  never cut (only a team's or an event's name gets "…"); a tap on the row opens the result with everything.
- **Names** (DESIGN.md "The Full Name Rule"): a name is cut only when it is alone on its line and still too long. About 22 letters
  fit beside every column, with "You" too. A team stands two to a line only where both names fit whole, else each has a line of
  its own. So the two gap columns are as narrow as their numbers; the words of the first one begin above the column before it.
- **Room for the date**: a day with its year ("28. Sept. 2024", "2024年10月28日") and a gap over ten hours ("12:15:05") stand side by
  side in every language; the facts give the room, never the names.
- **In columns "1st try" never costs the applause and the comments**: what does not fit beside the pill stands under it (German,
  Spanish and French with a count, "1st try" + "Unboxed" everywhere).
- **A change of these widths is measured** in all six languages, solo and pairs, at 835, 839 (the puzzle page on a computer), 957 and
  1100 px, **signed in** (a visitor has no comment button): at least 8 px between a text and the next one, no text out of its row,
  the pill, the applause with a count of two digits and the comments all there, a name of 22 letters whole.
- **One's own row**: pale coral, a coral edge, "You". From place 11 down "#143 of 1,891 · top 7.6 %" stands above the list with
  "My row", which goes there.
- No medals. Zeros at the start of a time stay, a gap has none.
- Without a place: an unfinished result says its pieces where the time stands (under their own line at the end), a relax solve
  its day (on the relaxed ground, `times-list-plain`).

- **Nothing in it**: "Nobody has a time yet. Be the first." (a quiet line, `_status_line.html.twig`); with a filter on "Nobody fits
  this filter" and "Clear all" (`_nothing_found.html.twig`); with relax solves only it says so and they follow.

## Rules for the code

- `times/_row.html.twig` is one markup for all looks. The cells give up their table boxes, so **every row, cell and head carries
  its `role`** and each row has a cell for every head, empty ones too: hide one with `visually-hidden`, never `display: none`, or a
  screen reader reads the number under the wrong head (`testEveryRowKeepsACellForEveryColumnHead`).
- A row is one tap target (`row-link`); the name and the pair's or team's page keep links of their own.
- "This was my team" has a line of its own on a phone, it is never left out.
- A masked player: `_leaderboard_player.html.twig` prints neither the name nor the id, and nothing here adds one.
