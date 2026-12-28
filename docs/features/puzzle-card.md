# The puzzle's card

A puzzle in one small card: the name, what the puzzle is to the viewer, everybody's numbers and what they may want to do with it.
The brother of the player's card (`players-page/README.md`), built from its parts and from the puzzle page's switches
(`puzzle-page.md`).

**State:** the card and its address are built. Nothing on the site opens it yet; the tap on a puzzle in a list, the big
picture and the other people's libraries come later, each with pictures for Jan first.

## The address

`puzzle_card` (`/en/puzzle-card/{puzzleId}`, six languages), `PuzzleCardController`:

- with `Turbo-Frame: puzzle-card` the frame only, else a small page: `noindex, follow`, the puzzle's page as canonical, in
  `robots.txt`. Both say `Vary: Turbo-Frame`;
- a merged puzzle leads to the card of the one that stayed (301);
- a puzzle that is gone and one a competition keeps secret give the same 404 with the same words, so it never tells which.
  The organisers see the card without anything personal: nothing can be saved on it before the reveal;
- a picture that is still secret: a grey place, its address nowhere, for nobody.

## What stands on it

| | Guest | Signed in | Member |
|---|---|---|---|
| Picture, name, pieces, brand | yes | yes | yes |
| Difficulty | no | no | yes; its line is there also when the puzzle is not rated |
| Your box | no | yes | yes, with the estimate |
| Fastest, median, solved | yes | yes | yes |
| Wishlist, collection, stopwatch, offers | no | yes | yes |
| "Add a time" | no | yes | yes |
| "Open the puzzle" | yes | yes | yes |

**The numbers** are one statement (`GetPuzzleCard`). No median where it is the fastest time. Without a solo time the fastest pair, else
the fastest team; without any time the number of solves; nobody at all: a sentence. A time that waits for verification is in none.

**The offers** are counted like on the puzzle's page and behind its link: without the sellers the viewer blocked.

## Your box

`PuzzleCardBox::decide()` says what stands in it, `PuzzleCardBoxTest` holds every case. In this order:

| The viewer has | First line | Second line |
|---|---|---|
| a solo time | their best, place, how many times solved | the next try: its range, "the bar is high", or that it is for members |
| a solo time only without the picture | the same | - |
| no solo time, one as a pair or a team | that best, with whom | a solo time that waits for verification |
| only times that wait | the time and that it waits | - |
| no time | the likely time; the usual one of everybody, called so; or that it is for members | - |

- The pair comes before the team, also when the team was faster.
- The next try needs a time an estimate can rest on: alone, with the picture.
- Predictions switched off: no estimate, no lock, one line.
- The puzzle's picture still secret: the same, for everybody. Nobody has a prediction until it is shown, and a lock may only stand
  where a member really gets something.
- Nobody has solved the puzzle: a box only when it has something more to say, an estimate or a solve of the viewer's own. "Not
  solved yet" over "Nobody has a time yet" is the same thing twice. A free player gets no lock there either: only some of these
  puzzles have a prediction for members (from their picture), and a lock would promise it for all of them.
- A private partner has neither a name nor an id here. People of an imported event result nobody has claimed yet have no name:
  "with Anna +2", and nothing where nobody else is known.

**Two lines or one.** The box is 3.875 or 5.875 rem high (62 and 94 px on a phone) whatever stands in it; only with large
letters do its words wrap, and it grows. `PuzzleCardLines` is the one rule, for the card and for the list:
`UserPuzzleStatuses::puzzleCardHasTwoLines()` answers from the statuses a list has loaded anyway (the same statement knows the few
secret pictures). It does not know that a box is left out. A list that opens the card
hands it over, and nothing moves when the content comes.

## The switches

`puzzle/_card_switches.html.twig`: the heart changes at one tap with the forms of the puzzle's page, the collection opens its
dialog. Every change of either answers with `puzzle/_status_toggles_stream.html.twig`, which draws `.puzzle-card-switches-<id>`
anew from the statuses, so it costs no statement where no card is open.

## Statements

`PuzzleCardControllerTest::testTheStatementBudgets()` holds them for a guest, a free player and a member.

## Guards

`PrivateProfileCanaryTest`, `BlocklistCanaryTest`, `TrackerlessTimeCanaryTest`,
`PuzzleCardBoxTest`, `PuzzleCardControllerTest` (who sees what, the 404s, the secret picture, the height, the offers, the
budgets), `SecretPuzzleRoutesTest`, `RobotsTxtTest`, `WishlistReadersAreClassifiedTest`.
