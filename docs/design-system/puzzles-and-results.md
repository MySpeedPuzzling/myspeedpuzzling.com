# Puzzles, results and the people in them

Part of the design system: the rule is in [`DESIGN.md`](../../DESIGN.md#components), this page has the sizes, the states and the exceptions.
Why: [decisions](decisions/puzzles-and-results.md).

## A big moment in the feed

"The Big Moment Rule". A fastest time (from `FeedWeight::MIN_SOLVERS_RECORD` puzzlers on) and every personal best (`pb_previous`: their fastest
solo time at that piece count) get the big picture in its own light ([glow](cards-and-shadows.md#glow)); other finishes stay one compact row.

- A finish with photos shows its photos, without the glow.
- The order stays newest first. The viewer's own time is on the card.
- One puzzle finished three times or more in one go is one row too: "×3" after its name, the fastest time as on every row, the others
  smaller and grey under it, nothing to open. Up to five times stand there, of more the four fastest and "+N".

## A puzzle in a list

"The Puzzle Line Rule", "The Offer Rule". Picture, name, pieces and brand, then one line of facts with icons (time, solves).

- Difficulty sits on the picture's lower corner, solved or the wishlist heart on the upper one. No difficulty for people without a membership.
- A long name stops after three lines; the puzzle's own page says it whole.
- The rest of what the puzzle is to you (in a collection, for sale, lent) is a [label](labels.md) under its facts.
- **An offer** is the same line with its price, the seller's words, and the seller below: face, name, rating, Message.

## What a puzzle is to you

"The Tap To Change Rule". On the puzzle page four round toggles under its facts: solved, wishlist, collection, sell or lend.

- Wishlist and collection change at once, with Undo; what Undo could not bring back (notes, photos, an offer) asks first and is named in
  the question - on the puzzle page and in the lists ([undo.md](../features/undo.md)).
- A label says only what the toggles do not (ordered, lent, borrowed, a list of your own).

## One result

"The Result Line Rule". The picture left in its own proportions (56-64 px), the name, one `meta` line of facts, the time right in `ink`.

- Pills stand under the name ([result-badges.md](../features/result-badges.md)).
- The whole line opens; other actions wait behind one grey ⋯.
- Rankings put the place first and the player's face where the picture is.

## A list of times

"The List Of Times Rule". `templates/times/`; the whole look: [list-of-times.md](../features/list-of-times.md). In short:

- Two lines on a phone, columns on a computer, whose names stay under the menu.
- The crown = behind the fastest, the arrow up = behind the one above.
- The date is in every row, on a phone the first thing under the name. What does not fit the line goes on the next one, nothing is left out.
- Applause and comments have one place in every row (`.social-fixed`), the hands and the bubble each at one x.
- Your row is pale coral with "You".
- Places 1 to 3 are gold, silver and bronze on the leaderboards and in a round's results; the cup is for the winner of a round's
  official results.
- In a list of times a name may end in "…" in two cases only: it is alone on its line and still longer than that, or it stands in a
  computer's one-line row and is longer than its column (22 letters fit).

## The people of one result

"The People Of A Result Rule": their names outside of a list (`lb-people`).

- Face and name are one link, `ink`, medium weight, side by side where whole names fit, else under each other; a long one goes on on the
  next line.
- Their lines are 36 px high (40 in the Android app) without a gap, so they read as one team. That is less than the 44 (48) of everything
  else that is tapped, and only for these names and the quiet "Team page" right under them: not for buttons, switches, choices or
  rows that are tapped as a whole.

## Two puzzles to compare

`puzzle/_two_puzzles.html.twig`, in "The same puzzle twice" after a scanned barcode ("On this page", "Has this barcode") and in "Is it
the same picture?" of "Report duplicate" ("This puzzle", "The one you picked"): which one it is, the whole picture, the whole name,
"500 pieces · Brand". Pictures (144 to 200 px high), names and facts stand at the same height, so a difference is easy to see.

- Two columns while each has room for 7 rem of text, so also in a card at 320 px: pictures are compared side by side. With large letters
  one stands under the other, and the words over the pictures stay true.
- No picture, or one still kept secret: our puzzle icon and "No picture yet", never the colourful placeholder.
- Nothing is cut or turned: a long name wraps, a picture on its side is shown as it is.

## The player card

"The Player Card Rule". What a tap on a player shows: what you share ("23 puzzles you've both solved") and shortcuts, never best times side by
side. The name links to the profile. The rating page shows the rating and its history in it.

## Predictions and charts

- "The Prediction Rule": one Solo / Pair / Team switch drives the prediction and the times. The difficulty is said once.
- The small info sign in the prediction's corner says that a tap opens what it rests on. It stands only where one does, and is part of that button.
- **Charts** keep the look they have (`PuzzleTimesChart`): you in red with the word "You", first tries blue, repeats light coral, the
  median a dashed line. What all charts have in common: [charts.md](charts.md).

## A round of an event

A dot of the round's colour, then its name in dark words. The colour is never a ground for words
(`tests/RoundColourGuardTest.php` names every file that paints with it).

- `event_parts/_round_name.html.twig`: the name is a heading (the rounds of an event, its latest results, a round's page).
- `event_parts/_round_dot.html.twig`: one line among others (a menu, a filter, the people of an event).
- `event_manage/_round_name.html.twig`: the organisers' pages, the same dot, the name as big as the row or heading it stands in.
  Only the pages of online events and the Results desk keep a small square until March 2027 (`.mng-round-name`).

Why: [decisions](decisions/puzzles-and-results.md#a-rounds-colour-a-dot-never-a-box-rpl-filters-and-lists-25-december-live-the-name-30-december-being-built).

## Places to go on to

A brand, a number of pieces: a plain list in columns with thin lines (`_place_links.html.twig`). Never pills: those tell something or filter.

- Names two on a phone and up to four on a computer, the number of puzzles in grey at the right, on a phone under the name in words;
  numbers of pieces three and up to eight.
- A brand has its logo in a small white circle in front, or its initial on a grey one (`puzzle/_brand_logo.html.twig`).
