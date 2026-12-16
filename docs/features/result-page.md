# The result page (after a saved time)

Design approved by Jan on 2026-12-16. Route `added_time_recap`, `templates/added_time_recap.html.twig` +
`templates/result_page/`. It is the page most often photographed and shared, so its first phone screen works as a
screenshot: picture, time, warm words, puzzle, up to three facts, "Share your result" (`docs/features/result-picture.md`).

## Rules

1. **The first answer is the whole result.** Picture address, time, words, facts and buttons need no script and no
   further request. Anything that may take long or fail is a frame loaded after the page.
2. **A failing part goes away, the page stays.** A picture that fails leaves a soft colour (`result_hero_controller.js`),
   a frame that fails hides itself (`optional_frame_controller.js`).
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
- **Facts**, at most three: our prediction (members) or how much faster than the first try; the place; pieces a minute per
  person. The place is the player's *best* time on the puzzle, so it stands here only when this solve is that best.
- Every fact has a **small picture** over it (`_fact_picture.html.twig`), drawn from numbers the page has anyway: the
  prediction's zones with the dot, the first try against this one, everybody in fourteen columns
  (`PlayerRanking::$boardTimes`, read with the place), single people on a board below five, the pieces of a minute.
- Fewer than three facts (a pair, a relax, "once more"): the player's **month** fills the row ("5th puzzle" for its newest
  result, "5 puzzles" for another, its pieces). When it cannot be read, the row stays shorter.
- Own words for the first result ever, a board of two and the one that took longest ("The cat waited patiently").
- Somebody else never reads a verdict: our prediction is its range only, as on the card below.
- Share ends on the first phone screen (390 x 664): `--rp-height` gives the picture what the rest leaves. From 992 px a wide
  box (`puzzleImageRatio` over 1.15) has Share under it. 576-991 px: one column of 620 px.
- Beside Share stand one or two small **prints** of what it makes (`_print.html.twig`, plain HTML). Not in the apps (they
  open the share sheet until their editor is on) and not while the puzzle's picture is a secret.
- A personal best beats every other time of the player on the puzzle, also one with a later date. Players with the same
  time are never counted as slower. An unfinished result's pace is `UnfinishedPace` (within the limit).
- Of a player hidden from the viewer, or out of the rankings, a stranger sees neither the day nor the pills.
- A time that still needs verification is compared with nothing.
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

Everybody: picture, time, words, place, pace, personal best and by how much, the board, the month, the level. Members also:
the prediction, all tries side by side, MSP Rating and skill tier. No lock on the first screen. The tries are only
for the player and an admin (until 2026-12-16 any member opening somebody's result saw it as "Your history").

Left out on purpose (2026-12-16): the drawn square (now in the share sheet), and the place row of the progress card. When
this solve is not the player's best, the place is on the board only, which a stranger does not get. The share ("top
14.7 %") moved to the board.

## Below the first screen (the approved drawing, built 2026-12-16 after Jan missed it on the live page)

Order: first column the tries, the board, the prediction (without earlier tries: the prediction, the board); second column
what next, achievements, level + month, where you stand, the one lock. Empty first column (a relax): what next | tiles. A phone shows the first column, then the second. Everything lies on the same card (`.rp-box`, radius 20 px).

- **Tries as bars** (`RecapTriesBuilder`, members), newest first: each bar is part of the longest one, the hatched green end is what it
  saved on the one before. Never more than **four** (the first, the fastest, the one before, this one), the rest behind
  "Show all 25 tries" - Jan's first note was that the buttons waited below 25 of them.
- **Everybody as dots** (`RecapFieldBuilder`, `_field.html.twig`, in the board's frame): the player's time is the coral
  finish line. The slowest 4.5 % are only a number ("18 later") unless the player is among them. One dot is one puzzler
  until a stack would pass 16, then the chart says how many. Dots are one SVG path of round dashes, so the biggest board
  (1,939 players, 2026-12) is as light as a small one. Below five players a row of dots and free places (`_seats`).
- **Pairs and teams** stand among pairs and teams (`RecapBoardBuilder::buildForGroup()`): one best time per saved team, nobody
  named.
- **Level and month** are two tiles. The level is still the Live component (`XpRecapCelebration`): its boxes have
  `display: contents`, so the polling, the receipt and the milestone sheet are untouched; the stronger part of the bar is
  what this result added. "5th puzzle" and the ring only when this result is the month's newest.
- **Where you stand**: MSP Rating on a scale and the skill tier as seven stairs, 500 pieces only, members only.
- **One lock**, not three: without membership one teaser names the prediction, the tries and the rating.
- **Unfinished**: every square a piece (`_squares.html.twig`, above 1,000 pieces a square is more of them).

Not taken from the drawing, on purpose: the name badge on the picture and the picture cut to the width (Jan 2026-12-16), a
larger time on phones (Jan), "+50 XP" among the facts (XP is counted a moment after the save: the level tile shows it), "First team"
among the facts (the board says it), faces standing in the chart (the list under it names the same people), the place in the round of an unfinished
result (the round's page has it, one tap away).

## "Add your photo" without leaving the page (Jan 2026-12-16)

The button opens the phone's own picker right there (`result_photo_controller.js`): several photos at once, made smaller in
the browser, sent one by one through the picture editor's upload (`result_picture_photo`, `AddPhotoToResult`: same checks,
at most five, a photo sent twice is stored once). The first one takes the place of the box on top at once, the message says
who sees it. With photos already there the button says "Add more photos"; at five it goes. Taking photos away, their order and
who sees them stay in the edit form - which the button still opens where the script does not run. On Android Chrome's
picker has no camera, so a second button takes a photo.

## Motion

Right after a save the clock's colons blink while the last piece is on its way and the time settles when it is in; after a
personal best the beaten time fades away. The digits are true from the first frame. The last piece drops into the box picture: once per result (local storage), only when the picture is
there within 1.2 s, never over the player's own photo, never with reduced motion.

## Tests

`ResultPageTest`, `RecapHeroBuilderTest`, `RecapBoardBuilderTest`, `RecapFieldBuilderTest`, `RecapTriesBuilderTest`,
`GetPlayerMonthSoFarTest`, `ResultPageScriptTest`,
`AddedTimeRecapControllerTest`, `RecapProgressCardTest`.

## The button

"Share your result" opens the picture editor (Jan 2026-12-16: players did not understand "Create your picture"); in the
apps, and while a puzzle's picture is a secret, the share sheet.
