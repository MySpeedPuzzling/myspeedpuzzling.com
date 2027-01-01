# The result page (after a saved time)

Design approved by Jan on 2026-12-16. Route `added_time_recap`, `templates/added_time_recap.html.twig` +
`templates/result_page/`. It is the page most often photographed and shared, so its first phone screen works as a
screenshot: picture, time, warm words, puzzle, "Share your result" (`docs/features/result-picture.md`).

## Rules

1. **The first answer is the whole result.** Picture address, time, words and buttons need no script and no
   further request. Anything that may take long or fail is a frame loaded after the page.
2. **A failing part goes away, the page stays.** A picture that fails leaves a soft colour (`result_hero_controller.js`),
   the board waits with grey shapes and says when it did not load (DESIGN.md "The Loading Rule"), the month tile
   hides itself when it fails (`optional_frame_controller.js`).
3. **Never a word that calls a time slow or a place low.** A place in the lower half is told as the puzzlers who took
   longer; the last place as "on the board with N others".
4. **The add form and its handlers know nothing of this page.** If it breaks, the result is already saved.

## The first screen (`RecapHeroBuilder`)

- **Picture**: the result's photo for whoever may edit it, else the photo only where it is shown to others, else the
  box (`ResultCardPhoto::pathFor()`). No picture = a soft colour. It is always seen **whole**, never cut or covered (Jan
  2026-12-16), as a print lying on its own colours: the same file blurred behind the whole first screen (`.rp-glow`) under
  a white veil that keeps the words readable. The pills stand under it, never on it.
- **Time**: `|plainTime` (2:28:50). On phones about four fifths of the width at its longest (Jan: "slightly reduce").
- **Words** (`result_page.say.<say>`), the first that is true: unfinished, somebody else's, no time, pair / team, personal
  best, alone on the board, faster than last time, solved again, first try, done.
- **Pace** stands in the puzzle's line ("6.8 PPM"), per person in a pair or team; an unfinished result's pace is
  `UnfinishedPace` (within the limit).
- No row of facts (Jan 2026-12-16, after a day with one: "duplicate info"): the prediction, the tries and the place each
  have their own picture below - see "Every fact once".
- Own words for the first result ever, a board of two and the one that took longest ("The cat waited patiently").
- Share ends on the first phone screen (390 x 664): `--rp-height` gives the picture what the rest leaves. From 992 px a wide
  box (`puzzleImageRatio` over 1.15) has Share under it. 576-991 px: one column of 620 px.
- From lg up, one or two small **prints** of what Share makes stand beside it (`_print.html.twig`, plain HTML); on phones and
  tablets none (Jan 2026-12-16): the same picture and time stand large right above, and the print left an empty strip under the
  buttons. Not while the puzzle's picture is a secret.
- A personal best beats every other time of the player on the puzzle, also one with a later date.
- Of a player hidden from the viewer, or out of the rankings, a stranger sees neither the day nor the pills.
- A time that still needs verification is compared with nothing.
- Just saved from a stopwatch for several people (`stopwatch.md` "Together"): under the people, for whom else it counts. Only
  those with an account, named as right above.
- `SolvedPuzzleDetail::$players` are the **others** of a pair or team, never whoever saved the result: people = 1 + count.

## Loaded after the page

| Frame | Route | Who |
|---|---|---|
| `result-board` | `result_page_board` | whoever took part in a time (solo, pair, team), not opted out of rankings |
| `result-month` | `result_page_month` | everybody who took part |

Anybody else gets a 404, `private, no-store`, `noindex`. The board (`RecapBoardBuilder`) is fed by `GetPuzzleSolvers`
(blocked players and times to verify are already out) and follows GetRanking's pool. It names only the player and people
they follow; a private player is never named, not even by an id. The month (`GetPlayerMonthSoFar`) counts by Puzzled's
rule (`YearRecapPersonResults`) and leaves out held back pictures.

## Free players and members

Everybody: picture, time, words, place, pace, personal best and by how much, the board, the month, the level. How much faster than last
time is for everybody too. Members also: the prediction, all tries side by side, MSP Rating and skill tier. No lock on the first screen. The tries are only
for the player and an admin (until 2026-12-16 any member opening somebody's result saw it as "Your history").

Left out on purpose (2026-12-16): the drawn square (now in the share sheet), and the place row of the progress card. When
this solve is not the player's best, the place is on the board only, which a stranger does not get.

## Below the first screen (the approved drawing, built 2026-12-16 after Jan missed it on the live page)

### Every fact once (Jan 2026-12-16)

What a puzzler wants to know after a solve, in this order: **our prediction**, **their own earlier tries**, **the others**.
Each is said once, in the place that has its picture:

| Fact | Where | Nowhere else |
|---|---|---|
| Our prediction and this time on it | the prediction card | not on the first screen |
| What it rested on | one short line in the card, the whole sentence in "Why?" | no "attempt 21" above |
| Faster than last time | the green pill under the picture | not in the tries' heading, not among the card's good news (`RecapGoodNews::isToldBelow()`) |
| Faster than the first try | the tries' heading, from three tries on | the same |
| The place | the board's heading | not on the first screen, no "top 17.6 %" beside it |
| The way to all results | the link in the board | a button in "What next" only where there is no board |

Every section has the same shape: a heading, at most one line under it, a box with the picture. The prediction's one line is the
first of: made afterwards, a long break, a good fact the page shows nowhere else, a kind word.

Two equal columns from 992 px, the same as the first screen's. What next is one row above both; first column the prediction
and the tries, second the board, achievements, level + month, where you stand, the one lock. Without the tries' bars the
board stands in their place in the first column. A phone shows the prediction, the tries (or the board), what next, the rest.
What next (`result_page/_next.html.twig`) is also what the page after a relax offers (`added_tracking_recap.html.twig`), without
"Edit this result". That page is only for the people of the result (whoever saved it and every registered partner,
`SolvedPuzzleDetail::isOwnedBy()`; 404 for everybody else, admins too) and names the others as the first screen here does.
Cards are the site's white card (`@include white-card`): its hairline and shadow keep white on white from fading away.

- **Tries as bars** (`RecapTriesBuilder`, members), newest first: each bar is part of the longest one, the hatched green end is what it
  saved on the one before. Never more than **four** (the first, the fastest, the one before, this one), the rest behind
  "Show 21 more" - Jan's first note was that the buttons waited below 25 of them.
- **Everybody as dots** (`RecapFieldBuilder`, `_field.html.twig`, in the board's frame): the player's time is the coral
  finish line. The slowest 4.5 % are only a number ("18 later") unless the player is among them. One dot is one puzzler
  until a stack would pass 16, then the chart says how many. Dots are one SVG path of round dashes, so the biggest board
  (1,939 players, 2026-12) is as light as a small one. Below five players a row of dots and free places (`_seats`).
- **Pairs and teams** stand among pairs and teams (`RecapBoardBuilder::buildForGroup()`): one best time per saved team, nobody
  named.
- **Level and month** are two tiles. The level is still the Live component (`XpRecapCelebration`): its boxes have
  `display: contents`, so the polling, the receipt and the milestone sheet are untouched; the stronger part of the bar is
  what this result added. "5th puzzle" and the ring only when this result is the month's newest.
- **Where you stand**: MSP Rating on a scale and the skill tier with its icon (the leaderboards' one) and as seven stairs, 500 pieces only, members only. "Top 24 %" is
  said in the upper half only.
- **Large letters**: what to do next stands under each other, all words from one edge; so do the rating and the skill tier. The dots
  have "18 later" in a line above the time (how many they are, says the heading or the link below) and every second mark of the axis.
- **One lock**, not three: without membership one teaser names the prediction, the tries and the rating
  (the members-only lock, membership-page.md "How a lock looks").
- **Unfinished**: how many pieces were left, every square a piece (`_squares.html.twig`, above 1,000 pieces a square is more of them).

- **"The barcode is missing. Got the box? Scan it"** under "What next", in a row of its own on a wide screen: the puzzle page's line,
  only for whoever saved the result and only for two days (`puzzles-needing-improvement.md` "After a saved result"). Not on the
  first screen, not beside Share, no button: the result comes first. It is gone after the scan and leaves no room behind.

Not taken from the drawing, on purpose: the name badge on the picture and the picture cut to the width (Jan 2026-12-16), a
larger time on phones (Jan), "+50 XP" on the first screen (XP is counted a moment after the save: the level tile shows it), faces standing in the chart (the list under it names the same people), the place in the round of an unfinished
result (the round's page has it, one tap away).

## "Add your photo" without leaving the page (Jan 2026-12-16)

The button opens the phone's own picker right there (`result_photo_controller.js`): several photos at once, made smaller in
the browser, sent one by one through the picture editor's upload (`result_picture_photo`, `AddPhotoToResult`: same checks,
at most five, a photo sent twice is stored once). The first one takes the place of the box on top at once, the message says
who sees it. With photos already there the button says "Add more photos"; at five it goes. Taking photos away, their order and
who sees them stay in the edit form - which the button still opens where the script does not run. On Android Chrome's
picker has no camera, so a second button takes a photo.

## Motion

The big time counts up from zero (00:00, 0:00:00 from an hour on) to the true one in 2.5 s, then settles - for everybody who
opens the page, once per result until the page is loaded again, so Back never counts
(`templates/result_page/_count_up.html.twig`, in the page so that it starts before the first paint). In the apps it
waits at zero for `turbo:load` (2 s at most): until then their loading screen hides it. It keeps the number of
digits, so nothing moves. The true time is the server's markup and always comes back: no script, reduced motion, a tab in the
background, a page Turbo keeps. Pieces of an unfinished puzzle and a result without a time do not count.

Right after a save the last piece drops into the box picture: once per result (local storage), only when the picture is
there within 1.2 s, never over the player's own photo, never with reduced motion.

## Tests

`ResultPageTest`, `RecapHeroBuilderTest`, `RecapBoardBuilderTest`, `RecapFieldBuilderTest`, `RecapTriesBuilderTest`,
`GetPlayerMonthSoFarTest`, `ResultPageScriptTest`, `ResultBarcodeLineTest`,
`AddedTimeRecapControllerTest`, `RecapProgressCardTest`.

## The button

"Share your result" opens the picture editor (Jan 2026-12-16: players did not understand "Create your picture"); in the
apps, and while a puzzle's picture is a secret, the share sheet.
