# The puzzle's card

A puzzle in one small card: the name, what the puzzle is to the viewer, everybody's numbers and what they may want to do with it.
The brother of the player's card (`players-page/README.md`), built from its parts and from the puzzle page's switches
(`puzzle-page.md`).

**State:** the card is built, and a tap on a puzzle opens it in other people's libraries, in the lists of results (profile, Results,
Recent activity), on Home and on the pages under "Where it opens". `PuzzleLinksOpenTheCardTest` holds every place that still opens the
page, with its reason.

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
| "Add a solve" | no | yes | yes |
| "Open the puzzle" | yes | yes | yes |

**The numbers** are one statement (`GetPuzzleCard`). No median where it is the fastest time. Without a solo time the fastest pair, else
the fastest team; without any time the number of solves; nobody at all: a sentence, "Nobody else …" to a viewer whose own time
waits for verification or is not shown yet (`GetHiddenResults::ofPuzzleFor()`, asked only where their profile says that one waits). The
puzzle's page says it of the open tab's kind (`PuzzleTimes::$onlyOwnTimeWaits`) and shows a time that waits for verification above it. Nobody else is told of either: both are in no number.

**The offers** are counted like on the puzzle's page and behind its link: without the sellers the viewer blocked.

## Your box

`PuzzleCardBox::decide()` says what stands in it, `PuzzleCardBoxTest` holds every case. In this order:

| The viewer has | First line | Second line |
|---|---|---|
| a solo time, also one that is only unboxed | their best, place, how many times solved | "Your next try" and the range; "You set the bar high!" where their best is as fast as the prediction or faster |
| no solo time, one as a pair or a team | that best, with whom (of a team the first one and how many more) | "Likely for you solo" and the range |
| the same and a solo time that waits for verification | the same | the solo time that waits: two lines are the most |
| only times that wait | the time and that it waits | "Likely for you" and the range ("solo" where the time is one together) |
| no time | the likely time; the usual one of everybody, called so; or that it is for members | - |

- **The range is the one the row shows** (`ResolvePersonalEstimates`), whatever stands above it. The predictions leave unboxed times
  out, so after an unboxed solve alone it is the one for a puzzle not solved yet.
- Without a membership the lock stands in the place of the range. Without any pace of their own it is "Typically ≈ 50 min", never
  called theirs; where nobody can say anything yet, "Not enough data yet", so the box keeps the height the list said.
- The pair comes before the team, also when the team was faster.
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
`UserPuzzleStatuses::$puzzleCardLines` comes with the statuses a list has loaded anyway (the same statement knows the few
secret pictures), `PuzzleCardLines::byPuzzle()` takes results the page has loaded.

## The tap

`<a href="…"{{ puzzle_card(id, name, pieces, brand, …) }}>` on a row's picture and name: a tap opens the card, a sheet from below on
a phone and a popover beside the name from 576 px. It is the player's card's script, layer, pull and handle
(`players_card_controller.js`, `assets/sheet_pull.js`), one card at a time, of a person or a puzzle.

- The link stays the link to the puzzle's page: Ctrl, Cmd, Shift and the middle button open that, so does a page without
  JavaScript. The ways to the page on the card take the row's address, which may name a tab of it (Pair, Team).
- **One's own library opens the pages as before**: there the puzzle is known, and the row has its own menu.
- The page includes `puzzle/_card_waiting_template.html.twig` once, what stands in the card until it is there. Without it the
  tap follows the link.
- **Not on the pages of online events** until March 2027: `puzzle_card()` prints nothing there, the script asks `links-as-before`
  too, for what a stream or a component brings.
- The same row again, ×, Escape, a tap outside or a pull closes it; the focus goes back to what was tapped.

### One tap, one meaning

**A line that is a result opens the result's window, a puzzle that is only mentioned opens its card, a person opens theirs.** On every
page the same, so nobody has to learn a list.

A line that is one result has both, and always the same split: **the picture and the name open the puzzle's card, the rest of the line with
the time opens the result.** In the shared compact row that is `result_id` (`puzzle/_row_compact.html.twig`), in a row of its own
`row-link` around it and `data-row-link-target` on the time (`result/_row.html.twig`).

- A line that sums several results up (a rating, a shelf, "nearly a better place") is about the puzzle: the whole line opens the card.
- Inside a window a link leads on as before: a card never opens over a window. So "Similar speed" in Compare's add window leads to
  the profile.
- HTML that several people get as it is (the guests' tables of a league, the site's line in a chat) says `forEverybody: true`: no word
  about the box of the one it is drawn for. Their card waits with one line.

### Where it opens

| Page | What opens the card | What stays as it was |
|---|---|---|
| Libraries of others, profile, Results, Recent activity | picture and name | the rest of the row: the result |
| My activity's times; Insights where a line is one result: faster and slower than expected, far off the median, the solves behind a skill, the biggest jumps, best as a pair or team | picture and name | the rest: the result |
| Insights where it is not: close calls, repeating, what to re-solve, rating, shelf; "What counts" on the profile | the whole row | a puzzle kept secret opens nothing |
| My activity, the most solved puzzle | its name | |
| Statistics, best times | picture and name | the rest: the result |
| Statistics, most solved | the name | the small picture is no link |
| Calendar | picture and name | the rest: the result |
| A pair's or team's page, the results with a guest | picture and name; the ways to the page keep the tab Pair or Team | the rest: the result |
| A pair's or team's fastest times | the name | |
| Compare: cards, two side by side, table | picture and name, in the table its one link | a time: the result |
| Times boards, also the rows of "Show more" | picture and name | a person: their card; the rest: the result |
| XP and karma history | the name | |
| Home's feed ("On Home" below) | picture and name, a busy player's covers | the rest: the result, the question; an offer stays an offer |
| "Today in the community" | the whole row | |
| An event's page: the puzzles of a round without results, "More puzzles of this event" | the whole row; there picture and name | a round with results leads to them and has the link "Puzzle page"; a picture still secret opens nothing |
| A round's results | picture and name of the puzzle on top | a picture still secret opens nothing |
| The puzzles people bring to an event | the whole row | who brings it, the offer, ⋯ |
| The World Championship's puzzles | the whole row | |
| A league: "Puzzles this season", "Your puzzle" | picture and name; the whole row | a picture still secret opens nothing |
| Messages: the head of a chat, requests, the site's own line; what is offered in return for a listing | the whole row | a whole box, a secret puzzle; over a message being written it is no link |
| Photos: a player's, a shared gallery, the photo wall | the name under the photo | the photo opens the photo |

**The page, as before:** one's own library, lists and records, the MSP Rating's card and every other window (a card never opens a card),
"Your questions and tips" (a row there is about the question and leads to it), notifications, the places where one looks for a puzzle
(the database, a brand, search, the scanner, the marketplace, what to solve next), tools, embeds and a competitor's page (until March,
`docs/TODO.md`). "Your official times" too: a time there may not be on the profile yet, and the list does not know the result's id.

**A result opens its window** also from My data ("View result") and after an import ("See result").

**The picture opens as large as the screen** (`photo_viewer_controller.js`). With a picture of the box
([puzzle-pictures.md](puzzle-pictures.md)) one swipes there between "Picture" and "Box", "1 / 2"; the card itself looks the same and only
the words of the link say that there are two. Down closes the viewer, not the card. Closing it leads back to the card: the tap and the
Escape that close the viewer never reach the card under it.

**With large letters** the card is asked for its own width (the mixin `large-letters`, in the apps too). The picture and × stand above
the name, the three numbers are three lines (word left, number right), the names of the people have lines of their own, and the time
goes under the words it does not fit beside. The round buttons are a list, icon left and word right, a line each of at least 56 px, an
arrow only where another page opens; that comes earlier than the rest, where "Wunschliste" no longer fits under its circle. The
player's card has the same shape for its numbers and its four buttons. Everywhere else × is level with the first line of the name.

**The words and signs of the four round buttons are `$ink`**, as on the player's card (the puzzle page's own four are `$text` until they
are on). On = ring, red sign, medium weight; "0 offers" stays `$text-soft`.

**On a computer the card is 360 px wide**, the player's card too (one window, `.players-card-dialog`). A longer name of a partner is cut
there, "+2 • solved 1×" stays whole.

**The two buttons** stand in one row, one under the other only where the words do not fit. On a computer the row whose card is open has
a pale grey ground. **No ring after a tap or a click** (`giveFocus()`): the focus goes back to what opened the card or the picture, but
the ring is only for the keyboard. That ground is for rows of a list (`.puzzle-row`, `.result-row`, `.times-row`, `.hf-compact`,
`.community-today-solve`; one's own row of a Times board keeps its colour), not for a card of the feed, a cell, a photo or a line of text.

## What a list says

`puzzle/_card_waiting.html.twig` has the card's parts at their heights. The tapped row gives it the name, the facts and the picture,
both buttons work from the first moment (the row's address, the puzzle's id), and it says where the viewer's box stands (`PuzzleCardShape`, `data-card-box`): `two` or `one` line above the numbers, one line `under`
them (what is for members), or `none`. `PuzzleCardShape::expected()` is what the list knows, `of()` the card itself;
`PuzzleCardBoxTest::testTheListSaysTheShapeOfTheCard()` holds them together in every mix,
`PuzzleCardControllerTest::testEveryPageSaysTheShapeOfTheCards()` and `PuzzleCardOnListsTest` on every page that opens the card. Measured at 320, 340 and 390 px in
four languages: every part stands within 1 px of its place. With letters of 200 % the words of the box wrap as they come, so there
the card still grows by a line or two.

What a list cannot know, where something moves when the card arrives:

| Case | The list says | The card has |
|---|---|---|
| no own time, the picture still secret, a free player | under | above the numbers |
| nobody has solved it, a member's estimate from the picture, a list without estimates | none | one line |

A list of somebody else's results asks one statement for all its puzzles, "My time" beside theirs and the shape of the box
(`GetTimesOnListedPuzzles`, about 1 ms for 100 rows): Recent activity, which refreshes itself every minute, pays nothing more for it.

**Where a new list takes the viewer's lines from**, the first that fits:

1. it has the statuses or the viewer's own results loaded: `puzzleCardLines`, `PuzzleCardLines::byPuzzle()`;
2. the list says it itself: Insights lists puzzles the player has solved alone (`TwoWithPredictions`) or never (`null`);
3. a page whose statements are counted: a column in the statement that lists the puzzles, `PuzzleCardLines::sqlListed()` and `ofListed()`
   (My activity, a pair's page, photos). It reads the viewer's times once for the whole statement, under 10 ms for
   somebody with thousands. Keep it that way: asked per row, every puzzle of the list reads all of a player's pair and team
   times again, and 200 popular puzzles took over a third of a second;
4. `{% set card_lines = puzzle_card_lines(rows|map(row => row.puzzleId)) %}` once for the whole list, never in the row: one statement,
   none for a guest (Statistics, Compare, the calendar, the Times boards, XP, karma, "What counts", the results with a guest).

The waiting card's picture is the one in the tapped link, else the row's (`pictureBeside()`). A name in a line of text has none, and under
a photo there is none either: the photo is the player's, not the box.

## On Home

`home_feed/_opens_card.html.twig` on the link of a puzzle's picture and name, on every card of the feed:

| On the card | A tap on the puzzle's picture or name | A tap on the rest |
|---|---|---|
| A finish (a row, a big moment, with photos), one puzzle finished again and again | the puzzle's card | the result; each time of several its own |
| A row of an opened group | the puzzle's card | the time: the result |
| A puzzle's group ("5 finishes of …") | the puzzle's card | "Show all": the rows |
| A busy player's covers | the puzzle's card; "+N" opens the rows | "Show all": the rows with their times |
| "Was faster than you on …" | the puzzle's card | the result |
| A question | the puzzle's card | the question |
| **An offer** | **the offers of the puzzle** | the offers |

- **The whole offer stays an offer**, the one exception: the card is about something to buy, everything on it leads there, and a guest
  has no button to the offers on the puzzle's card.
- A person's name opens their card, ⋯ has "Open the puzzle", the page in one tap.
- A row without a picture has a puzzle sign in its place, and the sign opens the card too (also while the picture waits for its reveal:
  the name is no secret then, and the card shows no picture either). A secret puzzle has no row.
- The name in a sentence is a link without a line (`name-link`, `docs/design-system/links.md`).
- **The viewer's lines** come with the statement that knows "You: 41:12" (`GetFeedViewerSets`, `FeedPage::$cardLines`): not one more on
  Home. Measured: under 10 ms for the heaviest accounts. The rows of a group of four and more come in a request of their own, which
  asks once for them (`puzzle_card_lines()`, signed in only).
- The script takes the nearest row (`ROW`): a card of the feed holds several puzzles. Beside a cover the card stands at the cover.
- On a computer only the rows of a group get the grey ground, a whole card in grey would be loud.

**"Today in the community"** (the homepage and the apps' Home before signing in): the whole row opens the puzzle's card. Its data, the
same for everybody, know neither the player nor the result by id. Somebody signed in sees it on the homepage only: one statement
for the three puzzles.

## The switches

`puzzle/_card_switches.html.twig`: the heart changes at one tap with the forms of the puzzle's page, the collection opens its
dialog. Every change of either answers with `puzzle/_status_toggles_stream.html.twig`, which draws `.puzzle-card-switches-<id>`
anew from the statuses, so it costs no statement where no card is open.

## Statements

`PuzzleCardControllerTest::testTheStatementBudgets()` holds them for a guest, a free player and a member.

## Guards

`PrivateProfileCanaryTest`, `BlocklistCanaryTest`, `TrackerlessTimeCanaryTest`,
`HomeFeedPuzzleCardTest` (every card of the feed),
`PuzzleCardBoxTest`, `PuzzleCardControllerTest` (who sees what, the 404s, the secret picture, the height, the offers, the
budgets, the big picture, what waits), `PuzzleCardTwigExtensionTest`, `SheetPullScriptTest` (the tap, the viewer, what follows the link),
`PuzzleCardOnListsTest`, `LibraryRowsTest`, `SecretPuzzleRoutesTest`, `RobotsTxtTest`, `WishlistReadersAreClassifiedTest`.
