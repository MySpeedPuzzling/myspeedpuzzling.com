# The list of times

One calm table for "who, how fast, how far behind" (Jan's pick, 2026-12-24). So far a puzzle's times (`PuzzleTimes`),
Records (`LadderTable`), the results of an event's round and, with a number instead of a time, the MSP Rating and the progress boards.
Not the host's pages, displays, embeds and prints: they keep `lb-table`.

Code: `templates/times/`, `assets/styles/_times.scss`. What the puzzle page shows and in which order (top 100, one's own row
with its neighbours, "139 more"): `puzzle-leaderboard-chart.md`.

## The look

- One list, three looks by **the width of the list itself** (container queries), not of the screen: beside the puzzle's own
  column a list is 575 px wide on a screen of 992 px.

  | Width of the list | Look |
  |---|---|
  | under 560 px | two lines: name and time, then the date, the facts, the two gaps, applause and comments. One line above explains the two signs of the gaps |
  | from 560 px | the time right after the name, then the two gaps, in columns; the facts under the name, the date under the time, applause and comments under the gaps |
  | from 720 px | the same, applause and comments in a column of their own at the end |
  | from 835 px | everything in its column, one line per person (the facts of pairs and teams under their names, which have that column's room: `times-table-teams`): name, time, gaps, date, facts, applause and comments; the names of the columns stay under the menu while you scroll |

- **The time stands beside its name**, not at the far edge of a wide list: an eye that has to cross up to 800 empty pixels lands in the
  wrong row. The lists of an event (`times-list-event`) still have the time last, until after 28 February 2027 (`docs/TODO.md`).

- **Large letters on a phone** (from 165 % at 390 px, 130 % at 360 px, 115 % at 320 px) make two storeys of a row, as in a player's
  results: the place, the puzzle's picture and the time on top; under them the names, each on lines of its own and whole, the puzzle, the
  date, facts and gaps; applause and comments always at the end on the right. The boards of players: place and number on top, the name
  under them. The rows of a round too: place and time on top, the names, the facts and gaps, the puzzles, the button (a list without
  places begins with the names), already from 130 % at 390 px and 115 % at 360 px, because their gaps
  stand beside the name. The rows of online events wait until after 28 February 2027 (`online-event-rounds` on the `<body>`),
  with "You" under one's own name at every width too. The public standings follow the same limits (`standing-two-storeys` in
  `_event-rounds.scss`): place and result on top, the names whole under them, then the team and the line of rounds.
- **Large letters on a tablet or a computer** take a list back to the look before, down to the phone's, before a name is cut: the widths
  above are asked in `rem` too (`times-wide`, `times-narrow` in `_times.scss`). An event's lists go by their width alone.
  **In the apps `rem` stays and only the words grow**, so the widths say nothing there and "behind the fastest" was printed over the
  time on an iPad: from 165 % a puzzle's times and Records have the phone's look at every width (the container is called `times-large`
  then), at 130 % also a puzzle's times beside its own column (992 to 1099 px). At 115 and 130 % the columns stay and are as much
  wider as the words (`--times-letters`): "12:34:56", a gap of eleven hours, the head's two lines with their sign and "120" beside the bubble fit. Only the widest look
  (from 835 px) is not used for a puzzle's times there, the date goes under the time: with eight columns "Wolfensberger" broke before its last letter and the date ran under the pill. In Records applause and comments go under the
  gaps at 130 % below 992 px.
- **Long numbers of applause and comments with large letters** (the apps, wherever the two signs stand in the gaps' line: a phone, a split window, `times-large`): the row says how many
  digits each of the two has (`--times-applause-digits`, `--times-comments-digits`) and only a row that needs more than the usual room gets it; its gaps move to the left, the numbers end
  inside the card. They are counted apart, because the hands keep the room of three usual digits also beside one: at 132 % "5" with "12" needs 90 px, "12" with "5" 78. A row without
  room for everything puts its facts on the next line. An applause given while the page is open does not change the room before the next load.
- **With large letters a long name takes a second line** instead of "…", on the leaderboards too. The pairs and teams of Records
  (`times-list-together`) stand on two storeys in the apps from 115 % on a phone of 390 px: beside a picture and a time each of their
  names would take two lines. One person's rows keep the picture beside the name, that is shorter. In a browser the lines grow with the
  letters (`--times-line-name`, `--times-line-facts`: 22 and 20 px at normal ones), or the lower edge of a name is cut off. On the
  iPad they are multiplied by `--line-letters` (`native-chrome.md`): there a line height with a unit stays, the line with
  puzzle and brand was cut and the names stood above the middle. A medal grows with its number, which is centred without a line height
  (`times-medal-grows`). An event's lists have neither yet (docs/TODO.md).
  The tier sign stays right behind the last word of a name (`tier_after` of `_leaderboard_player.html.twig`, `.lb-name-tier`).
- **"My row"** stands on a phone in the line that explains the two gaps. With large letters it has a line of its own above it, in German
  ("Meine Zeile") from 360 to 389 px with normal ones too.
- On a phone it runs from edge to edge (`list-edge-room`); on a wider screen it is a white card. In our iPhone app the lines
  between the rows start at the face.
- **Behind**: the crown = behind the fastest, the arrow up = behind the one above, on every list the same
  (`times/_gap_sign.html.twig`). The sign stands beside the number in every row, in columns too: in a long list the head is out of
  sight. Second place is behind the one above, who is the
  fastest: a phone says the number once.
  In the head of the widest look (from 835 px) the sign stands before the first word, never alone on a line, and the words take two lines at most: German, Spanish and French
  ones are longer than the numbers under them and begin in the space before the column, never in the date's.
- **Facts**: 1st try and Unboxed are pills, they always stay. The rest is icons with a word, the most telling first: attempts,
  the pair or team, photos, the event. **Nothing is left out**: what does not fit the line goes on the next one, only in the rows
  that need it (only a team's or an event's name gets "…").
- **The date is in every row, on a phone the first thing under the name**, so the eye finds it going down the list. In numbers, each
  language in its own order ("28.9.2024", "2024/9/28", `result_date()` style `digits`): a phone has no room for the month's name.
  English keeps it ("28 Sept 2024"), 3/10 is another day in London than in New York. The date may reach a few pixels over the empty edge before the gaps, the
  facts keep 8 px. `TimesListDateGuardTest` refuses a style that could hide it.
- **Applause and comments stand at one place in every row** (`.social-fixed`, `_result-social.scss`): the hands always at the same
  x, the bubble too, whatever number stands beside the hands. At the end of the line on a phone, under the gaps from 560 px, a
  column of their own from 720 px. There is room for three digits. "2 new" is a dot on the bubble, its label and title say the words. The
  same part stands in the results of a player, Recent activity (`result-row.md`) and the feed's group rows.
- **Names** (DESIGN.md "The Full Name Rule"): a name is cut only when it is alone on its line and still too long. About 22 letters
  fit beside every column; in the one line of 839 px they are cut after about 19. "You" stands beside one's own name and goes under
  it by itself where the line has no room for both (`lb-player-you`): no letters are counted, because the room depends on the
  letters, the column, the tier sign and the word in each language. The row is one line higher then. Records on a phone say it
  before the facts. A team stands two to a line only where both names fit whole, else each has a line of its own. So the two gap
  columns are as narrow as their numbers; the words of the first one begin above the
  column before it.
- **Room for the date**: a day with its year ("28 Sept 2024", "2024/10/28") and a gap over ten hours ("12:15:05") stand side by
  side in every language; the facts give the room, never the names.
- **Applause and comments under a finger**: 33 px high and 44 px wide, never over the name above them, because a tap on applause sends
  somebody a notification. They reach 13 px under their line, 6 of them into the empty edge of the next row, and any link beside them
  lies on top (the event, the puzzle's picture).
- **A change of these widths is measured** in all six languages, solo and pairs, at 320, 360, 390, 560, 720, 835, 839 (the puzzle page on a computer), 957 and
  1100 px, **signed in** (a visitor has no comment button): at least 8 px between a text and the next one, no text out of its row,
  the pill, the date, the applause with a count of three digits and the comments all there, the hands and the bubble at one x, a name of 22 letters whole.
- **One's own row**: pale coral, a coral edge, "You". From place 11 down "#143 of 1,891 · top 7.6 %" stands above the list with
  "My row", which goes there.
- **Places 1 to 3**: the leaderboards (Records, and the MSP Rating, Level, Achievements and Karma) keep their gold, silver and
  bronze ground behind the number (`.lb-rank-podium`). A puzzle's list never had it. The cup is for the winner of a round's official results.
- Zeros at the start of a time stay, a gap has none: `puzzlingTime` for a time, `plainTime` for a gap or a difference, also in
  the goal on Records, "All my times", Compare and Insights.
- **The skill tier after a name is for members.** Nobody else sees a sign in its place, the player's card (a tap on the name)
  offers it once. Nor does a member beside a player who opted out of rankings. Rounds of online events keep the lock
  (`lock_tier`, `docs/TODO.md`).
- Without a place: an unfinished result says its pieces where the time stands (under their own line at the end), a relax solve
  its day (`times-list-days`; the list is as white as the others, the cup and the title say what it is).

- **Nothing in it**: "Nobody has a time yet. Be the first." (a quiet line, `_status_line.html.twig`; somebody whose
  own time waits to be shown reads "Nobody else has a time yet." - it stands right above); with a filter on "Nobody fits
  this filter" and "Clear all" (`_nothing_found.html.twig`); with relax solves only it says so and they follow.

## A list of many puzzles (Records)

- Each row says which puzzle it was: its picture in a box 52 px wide, the same in every row, with the difficulty on its corner for
  members, then the name and the brand (`times/_puzzle.html.twig`, a cell of its own). The dot between name and brand never stands
  at the end of a line: a brand that does not fit goes on the next one without it.
- The puzzle stands under the name at every width, never in a column between the name and the time. What a wider list has more goes
  between the numbers, not before the time.
- **The time stands right after the name only from a list width of 640 px** (`$times-puzzles`). Under it the time stays at the end: the
  picture takes 52 px more there, so the time and the gaps after the names cut "Bartholomew Winterburn" in a team and made the rows
  much higher, and name and time were never far apart in so narrow a list. A puzzle's own list has no picture and turns at 560 px.
- From 720 px place, picture, gaps, applause and comments stand in the middle of the row, the time with its date under it as one block.
- From 835 px the pills and facts run on right after the brand and go to the next line together with it (`.times-puzzle-facts`, printed a
  second time in the puzzle's cell; their own cell is empty then).
- A phone up to 345 px wide gives the name a line of its own, the time stands beside the puzzle, applause and comments a line under
  the gaps.
- On a phone "You" always stands in front of the facts.
- A team has one name on each line; people nobody has claimed yet are "+2" (`_anonymous_puzzlers.html.twig`).
- The names of the columns stay under the leaderboards' tabs (`--times-tabs`), and so does the row "Jump to me" goes to.
- `leaderboards/_position_line.html.twig` says one's place as above a puzzle's times. Up to 345 px "Jump to me" stands under it:
  beside it German broke into six lines.

## Boards of players (MSP Rating, Level, Achievement Points, Karma)

The same card, lines and own row with three cells: place, name, number (`.times-list-board`, `.board-table`, `.board-row`).

- **From a tablet on the list ends at 480 px** (the mixin `name-and-number-list`), with the line above it and "Show more" under it: a
  name and a number are all a row has. "My months" and the lists of puzzles in Insights end there too.
- **The second fact** (the rating's change, "Lv 34", "12 achievements") stands under the number (`leaderboards/_value.html.twig`).
- **The place's movement** (▲ 3, ▼ 2, New) is on the MSP Rating only (`.board-table-moves`): a line of its own under the place. Its column fits the longest "New" of the languages (French). The other boards' places are as wide as their digits.
- **"You" goes under one's own name by itself** where the line has no room for both, as in the lists of times (the mixin
  `you-goes-under`). So do the public standings, those of online events after 28 February 2027.
- A lost place or a falling rating is `$text-soft`: grey, never red, and readable on the coral row too.
- **The unit** ("XP", "AP", "karma") stands with every number on a phone, where the names of the columns are for screen readers only.
  From a screen of 576 px the head of the column says it and the row keeps it for screen readers.

## Results of a round

The round page, an event page's results and "Latest results": `round_results/_list_row.html.twig` (one row),
`_official_row.html.twig` (published official results), `_player_times.html.twig` (the organiser's sheet, relays, times puzzlers
logged), `_challenge_table.html.twig`, `_unofficial.html.twig`; the list is `.times-list-event`.

- **Nothing is cut or left out**: a row here opens no window that would say the rest. Long names and facts go on on the next
  line, a row grows. Buttons ("Add to my profile", "This was my team") have a line of their own on a phone, in a row without
  facts the gaps' line when both fit, and stand beside the facts from a list width of 835 px; a pick round's puzzles stand under the name, on a phone a line for each.
- **The cup** stands for place 1 of an official ranking: the published results (each division, all together) and the organiser's
  sheet; two who share the place both get it. Never in the ranking of one puzzle of a pick round (the gold 1), in unofficial results
  or times puzzlers logged - those have no places at all (`times-list-unranked`). Screen readers hear "1".
- **Gaps** (`TimeGap`): only between times finished within the limit. None for pieces placed, none in the extra time
  (`extra-time.md`), none from one group to the next. They are counted from the rows the viewer sees: somebody they blocked leaves
  no trace, whoever comes next is "behind nobody" (`BlocklistCanaryTest`). The ranking of one puzzle counts by that puzzle's own time.
- **The date** stands only in an online event's rows. Where the page says the round's day above the list (`round_day_above`), only a time
  of another day has it, so that the odd one stands out (`EditionRoundDetail::saysDayOf()`): on the round's page, and on the page of an
  event that lasts one day with its round on it. A day earlier or later has none: that is the same day in another time zone. Known only to
  the month or year, or a round whose day is not known: the date stays. On the page of an event of several days and in "Latest
  results" every row keeps its date, because nothing above the list says which day the round was.
- **A row of one line** (a winner has no gap; no date, no fact) is 44 px high in a list under 560 px, its line in the middle: a finger
  has to hit it.
- **Who is not in the organiser's results** (their own time for the same round, `RoundResult::$addedBesideOrganizer`) stands after all
  of them, also after "Over the time limit", under "Added by puzzlers, not in the organiser's results": a faster one would stand
  above the winner without a place. No place and no gaps, among themselves in the usual order (finished by time, unfinished, over the
  limit) without lines of their own. "Latest results" (the top 3) leaves them out, also when the organiser has fewer than three. A
  round without the organiser's results has no such line.
- The order is the query's, never sorted again in a template.
- **The two signs are explained once** on a phone, above the first list with a gap. On a computer every division has its head, in
  "Latest results" only the first (`follows`).
- From place 11 "#17 of 23" and "My row" stand above the list - of everybody the ranking counts, whoever the viewer may see.
- Names have one weight, with a profile here or without: only the colour and the link differ. The flag stands level with the name.
- Pieces placed stand where the time would, what is missing, the estimate and the PPM are facts, in this order. A list under 560 px says
  "850 / 1000" (the words stay for screen readers); the PPM stands there too. Only the lists of online events leave it out until
  28 February 2027 (`is-not-narrow`).
- Not here: the organiser's preview of an import, standings, displays, embeds and prints.

## Participants of an event

"Connected participants" and "Participants" on the event page (`components/CompetitionParticipants.html.twig`, `.times-list-people`),
the same rows as a round's results.

- **The time is no result of the event.** It is the average of somebody's solo times on 500 pieces in the last 3 months, so a sentence
  under the heading says so, the column is called "Average" on a phone too, and the first three have plain numbers, no medals
  (`_place.html.twig` with `medals: false`).
- Nobody without such a time gets a place or a dash: their right side is empty. A private player looks exactly like that.
- The name used at the event stands among the facts, only where it differs from the profile's.
- A round is a dot of its colour and dark words (`event_parts/_round_dot.html.twig`); with one round only it is left out.
- Above the list the rounds are filter pills with the same dot, everybody's; first tries are for members (`docs/design-system/filters.md`).
- "This is me" stands where a time would, beside the name and the rounds.
- A chosen round with nobody in it keeps the heading and the row of rounds, "Clear all" brings everybody back
  (`CompetitionParticipantsFilterTest`).

## Rules for the code

- `times/_row.html.twig` is one markup for all looks. The cells give up their table boxes, so **every row, cell and head carries
  its `role`** and each row has a cell for every head, empty ones too: hide one with `visually-hidden`, never `display: none`, or a
  screen reader reads the number under the wrong head (`testEveryRowKeepsACellForEveryColumnHead`).
- A row is one tap target (`row-link`); the name and the pair's or team's page keep links of their own.
- "This was my team" has a line of its own on a phone, it is never left out.
- A masked player: `_leaderboard_player.html.twig` prints neither the name nor the id, and nothing here adds one.
