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
  2026-12-16): a blurred copy of the same file fills the sides, and only that copy fades into the page under the time.
- **Time**: `|plainTime` (2:28:50). On phones about four fifths of the width at its longest (Jan: "slightly reduce").
- **Words** (`result_page.say.<say>`), the first that is true: unfinished, somebody else's, no time, pair / team, personal
  best, alone on the board, faster than last time, solved again, first try, done.
- **Facts**, at most three: our prediction (members) or how much faster than the first try; the place; pieces a minute per
  person. The place is the player's *best* time on the puzzle, so it stands here only when this solve is that best.
- A personal best beats every other time of the player on the puzzle, also one with a later date. Players with the same
  time are never counted as slower. An unfinished result's pace is `UnfinishedPace` (within the limit).
- Of a player hidden from the viewer, or out of the rankings, a stranger sees neither the day nor the pills.
- A time that still needs verification is compared with nothing.
- `SolvedPuzzleDetail::$players` are the **others** of a pair or team, never whoever saved the result: people = 1 + count.

## Loaded after the page

| Frame | Route | Who |
|---|---|---|
| `result-board` | `result_page_board` | the player of a solo time, not opted out of rankings |
| `result-month` | `result_page_month` | everybody who took part |

Anybody else gets a 404, `private, no-store`, `noindex`. The board (`RecapBoardBuilder`) is fed by `GetPuzzleSolvers`
(blocked players and times to verify are already out) and follows GetRanking's pool. It names only the player and people
they follow; a private player is never named, not even by an id. The month (`GetPlayerMonthSoFar`) counts by Puzzled's
rule (`YearRecapPersonResults`) and leaves out held back pictures.

## Free players and members

Everybody: picture, time, words, place, pace, personal best and by how much, the board, the month, the level. Members also:
the prediction, all tries side by side, MSP Rating and skill tier. No lock on the first screen. The list of tries is only
for the player and an admin (until 2026-12-16 any member opening somebody's result saw it as "Your history").

Left out on purpose (2026-12-16): the drawn square (now in the share sheet), and the place row of the progress card. When
this solve is not the player's best, the place is on the board only, which a stranger does not get. The share ("top
14.7 %") moved to the board.

## The list of tries (Jan 2026-12-16: the buttons and the rating waited below 25 tries)

Last on a phone, after what to do next, the rating and the month; on a wide screen under the first column. The chart of all
tries stands first, then at most three lines: this try, the one before it and the fastest. More than four tries: the others
come with "Show all 25 tries" (Bootstrap collapse, all of them are in the page).

## "Add your photo" without leaving the page (Jan 2026-12-16)

The button opens the phone's own picker right there (`result_photo_controller.js`): several photos at once, made smaller in
the browser, sent one by one through the picture editor's upload (`result_picture_photo`, `AddPhotoToResult`: same checks,
at most five, a photo sent twice is stored once). The first one takes the place of the box on top at once, the message says
who sees it. With photos already there the button says "Add more photos"; at five it goes. Taking photos away, their order and
who sees them stay in the edit form - which the button still opens where the script does not run. On Android Chrome's
picker has no camera, so a second button takes a photo.

## Motion

Right after a save the last piece drops into the box picture: once per result (local storage), only when the picture is
there within 1.2 s, never over the player's own photo, never with reduced motion.

## Tests

`ResultPageTest`, `RecapHeroBuilderTest`, `RecapBoardBuilderTest`, `GetPlayerMonthSoFarTest`, `ResultPageScriptTest`,
`AddedTimeRecapControllerTest`, `RecapProgressCardTest`.

## The button

"Share your result" opens the picture editor (Jan 2026-12-16: players did not understand "Create your picture"); in the
apps, and while a puzzle's picture is a secret, the share sheet.
