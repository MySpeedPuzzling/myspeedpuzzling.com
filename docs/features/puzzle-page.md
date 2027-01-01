# The puzzle page's top

How `/puzzle/{id}` starts: the picture first, then what the puzzle is, what you can do and what there is to see. Jan chose
"Picture first" on 2026-12-23. Below it stand one Solo · Pair · Team switch, the card about the viewer ("My card first" below)
and everybody's times (`puzzle-leaderboard-chart.md`).

## The head

One centred column on every width, `templates/puzzle_detail.html.twig` + `assets/styles/_puzzle-page-head.scss`:

1. **The box**, whole and in its own proportions, at most 250 x 148 px, from 992 px at most 340 px each way. With the ratio
   known (`puzzle_image_ratio`) its place is kept before the picture comes. Behind it its own blurred copy, a CSS
   background of the small preset (the compact bar loads it anyway): the box stays the page's one `<img>` for search
   engines. No picture, no light.
   On its corner the photo of the real box, small, with the word "Box" ([puzzle-pictures.md](puzzle-pictures.md)).
2. **Share** in the corner, beside the name from 992 px. Nothing for a secret puzzle (`sharing.md`).
3. **The name**, whole however long it is: smaller letters over 32 and over 60 characters. Then "500 pieces · Brand" and
   the artists.
4. **One line of facts**: the difficulty (members only), what a solve earns ("50 XP", for a repeat "3 XP, repeat"; the whole sentence is the
   link's title), the offers.
5. **The pills** the switches do not say (`puzzle/_status_pills`: Ordered, own lists by name, borrowed, lent), for moderators
   "Pending proposal". Turbo streams put the whole content of `.puzzle-pills-<id>` anew: nothing else may stand in it.
6. **The four switches**, see below.
7. **The buttons in one row**: Add a solve, the stopwatch (its icon alone on a phone, always with its name for screen readers;
   its word from 576 px, in the 340 px column only beside a label of up to 16 letters, never in Japanese), the menu. The main button
   keeps its plus in every language; French takes two lines at 320 px. 44 px high, 48 px in the Android app. Large letters: the main
   button takes two lines or three, its plus right before the first word (below 360 px it has the whole width, the two round ones
   stand under it); the stopwatch stays the circle it is. The three times of everybody then stand under each other.
8. **The chips**: Insights, "9 photos", the tips and questions, Details. A chip opens its panel right below or leads to a
   page. One line that scrolls sideways on a phone (the edge that hides more fades), wrapping from 768 px. The words of the Q&A chip:
   `home-feed/phase-5-puzzle-qa.md` "The chip".

From 992 px the same column stands left of the rankings and the tips and questions are always open, last in it (`order`).

**The Insights panel** (`puzzle/_difficulty_section`, values for members only): the difficulty in its own colour with its words
beside it, or under it where the line is too short; how sure we are as one quiet line. Then the five traits, each the shared bar
(`_progress`, the macro `puzzle_trait`): small grey icon, name, its words with the figure at the end of their line, a grey bar, the
explanation. The figures stay: the explanations speak about them ("Score from 0 to 1").

**The Details**: other names, codes, "Used at" lines (`events-page/high-frequency-series.md` "Puzzle page 'Used at'"), for players
"Pending proposal" as the last line. The chip is there only when one of them is. The days of "Used at" are short there (`compact`:
"7 Oct", the year only when it is another one); a guest reads them in full in "About this puzzle".

Every link on the page is dark and underlined, never coral. The parts below ("More … puzzles", "About this puzzle") and the tips
and questions are named by `_part_head`; on a phone the last one's name is only for screen readers, its chip says it.

## My card first

Jan chose it on 2026-12-26: what is likely for me, my best and all my times in one card, right under the switch. The levels:

| | Member | Without a membership, solved | Without a membership, not solved | Guest |
|---|---|---|---|---|
| First screen of a phone | the prediction, my best with my place | my best with my place, all my times | Fastest, Median, Average | Fastest, Median, Average |
| Short scroll | all my times; Insights, tips, Details; everybody's times | the locked prediction; the same | the locked prediction; the same | "Sign in to add your own time …"; Insights, Details; everybody's times |
| One tap | each of my times with its day and pencil, my chart; what the prediction rests on; the filters | each of my times; the membership | the membership | a result |

**What is free stands before a lock.** Where nothing of the viewer's is there to show, everybody's numbers lead (`.puzzle-first`)
and do not stand again with the list; with a few times the list itself leads (`.puzzle-everybody--leads`), then the line about
signing in or the lock, then the chips.

**The switch** is there for members always, as they have a prediction for each kind. For everybody else only where a pair or a team
has a result (`hasSwitch()`): with Solo only, or nobody, it would switch nothing. Where only pairs or only teams have a time their list
comes up (Pair first), at the page's own render only: later the kind is the viewer's choice.

**The card** (`.puzzle-me`, `components/PuzzleTimes.html.twig`, `_puzzle-me.scss`) has three parts, always in this order in the
page: my best, the prediction (`#puzzle-estimate`, `data-live-ignore`), my times. **How they follow each other is CSS only**, by the
card's classes: the prediction first; my best first where no better time is expected (`--own-leads`, the green box); the locked
prediction last (`--locked`). The card is one `#puzzle-me` in every render; "Solved 3×" jumps to `#my-times` inside it. An id
that comes and goes with the viewer's results makes the re-render take it for another card. Moving the parts in the markup instead would make a re-render lose the prediction. From 992 px my
best and my times stand left, the prediction right (`--two`).

- **My place is counted among everybody** (`$myPlace` of `$everybodyCount`), over the same people as the list and before its
  filters: a filter never moves it. While one is on, the line above the list says the place in what is shown.
- One time is "My time" and stands once; two or more are "All my times (3) · latest 01:08:25, 12 Dec" and open; when the latest is the best, only its day ("latest 12 Dec"). The way to the
  next goal ("2:42 from the top 50") stands on that closed line, in sight without a tap (the fold's block `under`).
- The prediction has no title: the bar says "Likely for you" (beside the green box "Our prediction"). What it rests on, and the
  sentence about the collection, are in the window a tap opens - the one of the lists. The small info sign in the corner says that
  it opens. It is drawn inside the one button over the prediction, and only there: not on the lock, not where there is nothing to
  predict from, not on Pair and Team.
- Relax and unfinished results only: the line "Your result …" with its pencil in place of my best. A hidden result has its own
  row above them.
- A time of the viewer's own that waits for verification is a line of its own under their best, as on the puzzle's card (what counts
  leads), one for each, alone and together, on every tab (a tab without results may be closed), with its kind where that is not the
  open tab's: "Your time", the pill "Verification needed", the time; a tap opens the result's window
  (`puzzle/_my_waiting_time`, `GetMyWaitingTimes`). It has no place and no difference and is in no number. To everybody else the page is
  the same to the letter (`PuzzleTimesWaitingTimeTest`). Their statuses, read anyway, say that there is one, so only they pay the statement.
- Where there is nothing to predict from, the viewer's results come first and "Not enough data …" stands under them
  (Solo, `--own-first`; on Pair and Team the line-up's name leads).
- Nothing in Solo, but a time with others: "Your result: In a pair · 38:20" (the best pair, else the best team, `$myBestWithOthers`)
  stands there on the Solo tab. It is a button of the switch's own form, so the prediction goes along. It counts as a result of
  one's own: the card then goes before everybody's times also without a membership.
- Predictions switched off: no part for them, one quiet line at the end of the Insights panel. Nothing of the viewer's either: no card.

**The order on a phone and a tablet** (`_puzzle-page-head.scss`, below 992 px): head, switch, my card (a guest: the numbers and the
line about signing in), the box `.puzzle-more` (the chips, what they open, the line about what the puzzle
misses, the moderators' row), everybody's times, in the apps the tips and questions. The two columns give up their boxes there (`display: contents`)
and `order` sorts their parts; the markup is the same on every width. The line about what is missing: `puzzles-needing-improvement.md` "Puzzle page hint".

**Known, left as it is (2026-12-26): the keyboard and screen readers follow the markup**, so on a phone they meet the chips (two or
three stops) before the switch and my card. In my card they meet my best before the prediction shown above it, because the parts
keep one order (above). What was looked at, on a small model of the page:

- *Moving the chips in the markup.* The phone wants head, switch, my card, chips, everybody; the computer wants head, chips, then
  the right column. One markup cannot be both. The best grid for the phone's order also drops the chips on a computer as soon as my
  card is taller than the left column. The chips would have to stand in `PuzzleTimes` as `data-live-ignore`, which the apps'
  refresh in place leaves alone: photo count and questions could go stale.
- *A script that moves the box below 992 px.* Not tried: a re-render, the apps' refresh and Turbo's cached copy could each lose or
  double it.
- *CSS `reading-flow`.* Not in WebKit (27.2), so nothing on an iPhone. In Chromium it puts the parts of my card right, but does not
  carry the chips past the switch, because the two columns give up their boxes.

What would change it: `reading-flow` in WebKit. My card is then one line of CSS; the chips need it to work across
`display: contents` too.

**A few times**: with one to four of them (`PuzzleTimes::MANY_TIMES` = 5, counted before the filters) there is only the list - no
median, average, filters or chart. A filter that leaves so few does the same (`hasNumbers()`), but it keeps its pills, so there is
always a way out.

**Everybody's times** start with "126 times", one "Filters" that opens them all, the ones that are on, and "2× relax mode". A
guest gets no filters. Without a membership the chart is a low locked card. The filters are in the address (`first_try`, `unboxed`,
`favorites`, `mine`, `country`; docs/design-system/filters.md), so Back brings them again. "Favorites" there names nobody: somebody
who gets the address sees their own favorites, and without a membership everybody.

**Members can have the times of every puzzle open the way they left them** ("Remember my filters", 30 December 2026): one switch for all puzzles, last in
the sheet. Tab and shown rows are not part of it, and a few times are always all there (docs/design-system/filters.md).

## The four switches

`PuzzleStatusToggles` (component + template): solved, wishlist, collection, sell or lend. A circle over its word, off grey, on
white with a coral edge. Signed-in people only (a guest's page is shared), not on a secret puzzle (every tap would be
refused). As soon as a word would break ("Wunschliste": at 165 % on a phone of 390 px, 130 % at 360 px, 115 % at 320 px) the four
stand under each other, the word beside its circle, as on the puzzle's card.

- **Solved** is a link: "Solved 3×" jumps to the own times (`#my-times`, else the times), "Not solved" opens the add form.
  The number is the XP one (`countPlayerSolvesOfPuzzle()`), read once for both; a result that waits for its check says
  "Solved" without a number.
- **Wishlist** and **Collection** change at one tap, with "Undo" in the message for 10 seconds. A form each, sent as it is;
  `puzzle_toggles_controller.js` draws the new state at once, ignores a second tap on the way and turns back with a message
  when it failed.
- **Sell or lend** opens a menu with the items of the ⋯ menu; without a membership the members' dialog.

**What one tap may do** (the server decides again, the page can be an hour old):

| | |
|---|---|
| Add | into the default collection, or the main one when the default holds puzzles that are not (surely) the player's (`OwnedCollectionItem`). The message names it |
| Take out | only when nothing is lost: one open item, no comment, one copy, no own values, no photo, added by the player, neither for sale nor lent - `BareCollectionItem`, one rule for SQL and PHP. Anything else opens the menu; the server answers "There is more to it here" |
| A puzzle from a box | adding opens today's dialog, "Just this / the whole box" stays a question |
| Owned or borrowed, not wished for | the heart says so and adds nothing |
| Wished for only on a list of one's own | the heart opens the collections' items |

**Undo gives back what the change did on its own.** An add also removes the wish and finishes Ordered / To do lists that
waited; both are read *before* the add and carried by the Undo form (`UndoPuzzleAddedToCollection`). A removed item comes back
with its id and date and without the "added" event (`PutCollectionItemBack`), a removed wish with its id, its date and its
"remove when I add it" (`PutWishBack`). The Undo of an add takes back only what that add made, by its id: a puzzle wished for
again since keeps its new wish and the message says "That could not be undone."; a tap that added nothing offers no Undo. Every value of an Undo comes from the page: the handlers check that each id is the
player's own and of this puzzle, and the form names the player it was made for. The same rule in the ⋯ list and in the lists
of puzzles: `undo.md`.

The other ways to change something (⋯, dialogs) draw the switches and pills anew too: `puzzle/_status_toggles_stream` in the four
`_stream` templates, aimed at the classes `.puzzle-toggles-<id>` / `.puzzle-pills-<id>` that only this page has.

## Guards

`PuzzleTogglesTest` (every tap, Undo and refusal), `PuzzleTimesLeaderboardLimitTest` (the place and the filters, a few times, the
guest), `PersonalEstimatesDisplayTest` (whose best leads), `MembersOnlyCanaryTest` (no value behind a lock),
`BlocklistCanaryTest` and `PrivateProfileCanaryTest` (who counts in the viewer's place), `SecretPuzzleRoutesTest`,
`PuzzleDetailControllerTest`, `PuzzleDetailQueryBudgetTest` (the page's statements), `SharingButtonsTest`, `PuzzleQaTest`,
`ResultPhotosGridTest`, `ProgressionPagesTest` (the XP). A guest's page is the same for every guest: the shared cache
keeps it.
