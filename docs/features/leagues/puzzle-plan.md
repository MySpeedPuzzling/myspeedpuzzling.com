# League puzzle plan

Who works on which puzzle on which night - made in one click, adjusted with a tap, printed for the evening and already
chosen when the results are entered. Asked for by an organiser with 6 puzzles, 3 copies of each and 6 weeks: every team
works on a different puzzle each week, never more than 3 teams on one puzzle the same evening.

Organiser tab "Puzzle plan" of a league (`league_puzzle_plan`, next to "Puzzles"). Organisers only, until they open it to the
teams ("Who sees the plan"). Not a rule of the league: nothing is scored, published or refused because of it.
[README.md](README.md) is the league's design.

## Sets

- A set = the puzzles with a number of copies each, in letter order. One set for the whole league **or** one per
  division, never both (divisions often play with other sizes). `league_puzzle_set_item` (league, division or null,
  puzzle, copies 1-99, position); at most 40 puzzles per set. There is no "set" table: the rows are the set.
- Before anything is saved the page proposes the puzzles already on the nights (per division those of its nights,
  without the ones set to "Not shown" on the "Puzzles" tab) with 3 copies each. "0" takes a puzzle out. Only puzzles of the league's nights can be chosen - one that is
  missing is added to any night first.
- **Copies count per night, not per week**: the same boxes are used again on the next evening, another town has its own.
  Counted per "tables" = event + place + start moment (`LeaguePuzzlePlanNight::$tablesKey`): two divisions with a round
  each in one room share the boxes when they share a set; with a set per division each counts its own.

## A team's night

One place (cell) per team and week, from the league's regular nights. Which night of the week is the team's: the one it
is entered in (one with a result first), else its side's, else the only one, else the one at the place it plays at; else
"not known which night" - said above the plan, no guess. A team entered in two nights of one week (the roster import does
that when the nights of a division have no place) is planned for the first; the other nights are named (`second_night`).
Teams without a division in a league that has divisions are in no row and counted (`no_division`). Make-up nights have no place of their own: a result from one
fills the missed place of its week.

A week that never counts and has no regular night (the wizard's awards night) is left out; a practice week that never counts
but is played is planned like any other.

| State | When | Puzzle |
|---|---|---|
| `upcoming` | the night has not started | planned, changeable |
| `waiting` | started, no results of the night yet | planned, changeable; Shuffle leaves it |
| `played` | the team has a result | the recorded one - a fact, whatever was planned |
| `missed` | did not start, or no result on a night with results | keeps its planned puzzle for a make-up; uses no copy |

## The algorithm

`Services\Leagues\PuzzlePlan\LeaguePuzzlePlanner` - pure, the same plan for the same seed, bounded by counted steps (no
clock). Input `LeaguePuzzlePlanTask`: open places, copies per night, copies taken, puzzles each team had.

An edge colouring of the graph team - night with the puzzles as colours. A place takes a free puzzle, else a chain of
swaps frees one (Kempe chains over two puzzles, then over two nights). With teams ≤ copies, nights ≤ puzzles and nothing
fixed this always ends in a full plan (König's theorem). With played nights or uneven copies the chains are followed by a
bounded search that keeps the fullest plan seen. First with no more copies per puzzle than an even night needs, so a
third copy stays in its box while two are enough. Places that stay empty are shared out: no team gets two while another
has none.

**The planner never makes a conflict**: what does not fit stays empty and is said in words. Only an organiser's own pick
can repeat a puzzle or use a copy too many - saved, marked on the places and listed on top.

- **Fill** ("Make the plan", "Fill N empty places") changes empty places only - a late team comes in without changing
  anybody. The button counts only the places it can fill
  (`LeaguePuzzlePlanOpenPlaces`, night after night the most that fit at once) and is not there at 0; a place it can fill is
  no problem line.
- **Shuffle** plans the nights that have not started anew, around the places picked by hand (a tick includes them).

`LeaguePuzzlePlannerTest`: hundreds of drawn leagues checked by a counter of its own, small impossible ones against trying
everything, 60 teams × 12 weeks.

## The page

`LeaguePuzzlePlanPages` (access, token, 303 / 422), `templates/league_manage/puzzle_plan/`, `league_puzzle_plan_controller.js`,
`_league-puzzle-plan.scss`. Everything that changes is inside one Turbo frame. Top card: what does not fit
(`LeaguePuzzlePlanProblemKind`; the same gap on several nights is one line) or "everything fits". Then the nights that lack
puzzles, the set (puzzles it does not use folded under "N puzzles not used"; on a phone the number alone, without − and +), the plan: a block per division and evening, weeks as columns, a chip with picture and letter, "3/3" per
puzzle and night below. Phones: one week at a time with the puzzles' names. A tap opens the picker (a bottom sheet on
phones) which says where the team has a puzzle already and how many copies are in use.

**Print** (`league_puzzle_plan_print`, `?week=`, `?all=1`, `?part=season`): a sheet per night - the boxes to bring, then
team → puzzle - or the season on one page. The browser prints; the button is not shown in the apps (no print there).

**Cards for the boxes** (`?part=cards`, 2026-12, asked for by an organiser who puts a name-tag-sized card on each box on
site): one card per team and night, 8 to a sheet (2 × 4, dashed cut lines; US Letter 3.7 × 2.45 in, A4 94 × 68 mm, so
a page's 8 always fit inside its margins and `@page` sets the paper). On each: the team's name large (smaller for long
names, at most 3 lines, hyphenated by the page's language), the puzzle's letter (20pt bold), a small picture and its
name (16pt; a secret one is "B · still secret" in grey italics, never its name; none yet = a "Puzzle: ____" line to
write in), and the night's date in words with its weekday, no year ("Mon, 19 Oct" in English, "po 19. 10." in Czech)
with the division, and the place (else the event's name) only when the league plays at more than one. On a phone the
page's choices are segmented rows of 44px buttons, one per group (nights, paper, order); a desktop keeps the links. Night by night, then by puzzle
(letter, then team - the default) or by team (`?order=team`; "By pair" / "By player" by the league's category). Paper
`?paper=letter|a4`, proposed by the language (`PrintLeaguePuzzlePlanController::paperOf()`: US Letter in English, A4
otherwise) with a switch on the page; the nights chosen as for the sheets (to come / all / `?week=`). A night's date on
paper is written in one place, `puzzle_plan/_night_day.html.twig` (`long` on a sheet, `short` on a card).
`LeaguePuzzlePlanPagesTest` (count, 8 to a page, paper, order, the English and Czech dates, the place only with more
than one, secret = letter).

## The nights

A planned puzzle must be among its round's puzzles, and the round "pick 1", to be used on the evening. Nights to come that
lack one are counted on top with "Add the puzzles to the nights" (`AddLeaguePlanPuzzlesToNights`, never silently): the
whole set is added to what the night holds, the round becomes "each team solves 1", in the plan's letter order - through
the existing `SetCompetitionRoundPuzzles`, `EditCompetitionRound`, `ArrangeRoundPuzzles`; all nights or none. Only nights
the organiser may edit; never one with results or one where a team picks more than one. A secret puzzle is refused - hidden
on the whole site, or by another night of the event, its series or its league on its own pages only
(`GetPuzzlesKeptByRelatedRounds`): adding it to another night would need a reveal of its own, and that one could come
first. The page says which night keeps it and until when, the puzzle by its letter; who may not edit that night's event reads
only that one of the puzzles is still secret, nothing of another night - it may be somebody's draft
(`SecretPuzzleKeptMessage`).

## One night's puzzles on others

"Copy these puzzles to other nights" stands below the list on a league night's Puzzles page and leads to a page of its own
(`CopyRoundPuzzlesController`, `copy_round_puzzles`); no plan and no set is needed. `CopyRoundPuzzlesToNights`, all nights
or none.

- **Which nights** (`PuzzleCopyNights`, one rule for the button, the list and the handler under its locks): nights of the
  same league - of each, for a night of two - whose start is still ahead (later today counts, two places often play on one
  evening), with no result, no stopwatch and no countdown, never published, not online, of events the organiser edits.
  Without such a night there is no button.
- **What goes along** (`RoundPuzzleSet`): the puzzles, their order, their labels and how they are solved. Unboxed stays as
  each night has it - a ticked night would change without a word; from an unboxed night the page says that the others show
  the box pictures.
- **Ticked at first**: only nights without puzzles in the same week - in every league both nights are in: week 2 together in
  one league but weeks 4 and 5 in the other is not ticked. "Tick all empty nights" takes the other weeks and never a night
  whose puzzles would go. A night with exactly the same set is only counted.
- **No way back** in one step, so it is said before the button once such a night is ticked.
- **Refused as a whole** (`PuzzleCopyRefused`): what the page showed goes along with the form (`RoundPuzzleSet::signature()`
  of the night copied from and of every ticked one), so a night changed, started or with a result since then refuses all. A
  puzzle still secret on this night, on a ticked night that would lose it, on the whole site, or on another night nearby
  (`GetPuzzlesKeptByRelatedRounds`) refuses too.
- **Said on opening** instead of the list: a puzzle still secret on this night (by name) or hidden on the whole site (without
  whose secret it is) - what the Puzzles page tells as well. A puzzle that only another night's own pages keep back has no
  line there, so it is refused on saving.
- The internal API has no such call: it sets each round's puzzles itself.

## On the night

The three places results are entered start from the planned puzzle when nothing is recorded: the live entry (chosen, "A
(planned)" in the question), the results desk (chosen, the time field focused) and the participants sheet (muted
"planned", recorded with the first result typed). `PlannedRoundPuzzles` → `plannedPuzzles` {entry ref → round puzzle id} in
the round state and per round in the sheet's state - "pick 1" rounds of a league only, absent otherwise;
`assets/planned_puzzles.js`.

- Only a start: saved record > draft > the competitor's proposal > planned. Nothing is saved without a result, "did not
  start" records none, a planned puzzle never counts as replaced (live-results.md "Replacing a saved result").
- The write path is unchanged. Another puzzle than planned is fine: the plan then shows the recorded one.
- **On a make-up night** each team starts from the puzzle it missed (`MissedNightPuzzles`): the one planned for its regular
  night of the week the make-up is for - the week set by hand for the entry, else the night's week for the team's division.
  Decided per team: one night may make up for several weeks, or be a regular night of another division. "Did not start"
  is missed. Never a guess - nothing is chosen when the team has a result of that week (a regular night, or another
  make-up), nothing was planned, two planned puzzles are possible, or the puzzle is not on the make-up night. A plan row left
  on a night that is only a make-up now is ignored, as on the plan's page.
- A round of no league costs the one statement it always did; a make-up night reads the league's nights once more.

## Who sees the plan

`league.plan_visibility` (`LeaguePlanVisibility`), one row "Who sees the plan" on the plan's page, shown once there is a set
(`SetLeaguePlanVisibility`). The default, also for every league from before the setting: only organisers.

| Choice | What a team's own player sees on the league's page |
|---|---|
| `organisers` | nothing |
| `night_start` | the puzzle of the last night that began, until the team has its result |
| `before_night` | that night while its day lasts, then the team's next night - one night, never the season |

- **Who**: a signed-in player who is one of the team's people (`LeagueIdentity::confirmedTeamsOfPlayer()`: a link or a ticket,
  the first member and mates alike). Not a substitute, not a removed team. A player with a team in two divisions sees both.
- **Not who only picked their name from the event's list** (`connected_via` = `claim`, or NULL = from before it was recorded;
  `ParticipantLinkMethod::isConfirmed()`): by default an event links such a pick at once, so anybody could pick a rival's
  unlinked name and read that team's puzzle. Counted are the organiser's link, an import, an approved claim, a personal
  link and the player's own row. The organiser confirms such a player in one tap (below).
- **When a night starts**: its start; or the moment its stopwatch was first started, when that was earlier (a start set for
  later or a reset one is none). A round with a day only never starts at its stored noon: at the stopwatch, else when the
  day is over at the venue - anywhere on Earth when nobody said where it is.
- **A make-up night** the team is entered in stands for that week's regular night, with the puzzle it missed
  (`MissedNightPuzzles`) - nothing when that is not certain.
- **Stays secret whatever is chosen**: a puzzle any night of the league still hides or the site keeps back
  (`puzzle.hide_until`), a night of an event that is not public, a league or home that is not public. While a picture is kept
  back the block shows the name without picture and link.
- The block names the team, no people. When the viewer has blocked one of the team's people it names no team either.
- `TeamPuzzlesNow` is the one rule, behind the block (`LeagueTeamPuzzles`) and the line under the organiser's choice ("Right
  now 1 of 2 teams sees its puzzle": teams with a linked player and a puzzle to show). A second line says why the others see
  none (`gaps()`, `LeaguePlanGap`), the first reason that holds: no linked player, a player to confirm, the night not begun,
  no puzzle planned, the puzzle still secret, no night left.
- A player of several teams reads them by the night's start.
- **Never in anything shared**: guests' table part is one cached render per league and language (`LeagueSnapshots`, also what
  the `league_table` fragment gives them; embed and JSON have their own), so the block is rendered beside it, by the page,
  for the signed-in viewer, and the answer is `private, no-store`. Fragment, JSON, embed and API v1 say neither the puzzle nor
  that there is a plan; saving the choice sends no live signal. An open page therefore shows the puzzle on its next load.
- Cost: 0 statements while it is closed or for a guest, 1 for a player of no team, 4 for a team's player.

### Confirming a picked name

While the teams may see something, the same card lists the teams **without one confirmed player** whose linked players only
picked their own names, or were linked before it was recorded how (`LeagueIdentity::participantsToConfirm()` →
`LeagueNamesToConfirm`; one statement, none without such a team). Folded: "3 teams have a player who picked their own name -
Check them".

- A row: the team, the name on the event's list, the account (as the participants sheet names it: a private profile or a
  blocked player is withheld, its id is nowhere on the page), the events. One person on the lists of several events is one row.
- A withheld profile cannot be judged from the list: the row says "You cannot see whose profile this is. Ask … before you
  confirm", and Confirm asks whether they said it is theirs - the Teams page too. The same words for a private and a blocked
  one, so the page never tells which it is.
- **Confirm** (`league_confirm_players` → `ConfirmParticipantLinks`, participant-linking.md "Confirming a picked name");
  **Not this person** = the participants sheet's own unlink, a refused pair; **Confirm all N** leaves out a withheld profile
  and a name another player asked for too.
- Only people of events the organiser may edit; the others are counted ("1 is of another organiser's event"), a request that
  names one is refused as a whole.
- The form names the link the organiser saw (participant + a key of its player). Linked to another player, unlinked or
  confirmed by then: nothing changes there and the page says so.
- The Teams page offers the same "Confirm" beside a linked player ("picked their own name"), whatever the plan's setting.

Tests: `ConfirmLeaguePlayersTest`, `ConfirmParticipantLinksHandlerTest`, `LeagueTeamPuzzlesTest` (the rule), `LeagueYourPuzzleTest` (pages, shared answers, statements), the blocklist,
private-profile, draft and secret-puzzle canaries (`LeagueFixture::yourPuzzle()`).

## Secrecy

The whole plan is for the league's organisers, and per round for those who may enter its results; "Who sees the plan" opens
one puzzle at a time to its own team and nothing else: no JSON, embed, API v1 or competitor page.
A puzzle the site still keeps secret (`RoundPuzzlesVisibleNow`, its hide dates) is told by its letter alone - on the page, in print and in the internal API; `LeaguePuzzlePlanPuzzle::$key` is then
the id of its place on a night, never the puzzle's. Tests: `LeaguePuzzlePlanHandlersTest`, `PlannedPuzzlesInEntryTest`,
`LeaguePuzzlePlanInternalApiTest`.

## Storage and writes

- `league_planned_puzzle` (league, entrant, round, puzzle, `by_hand`; unique entrant + round), `league_puzzle_set_item`;
  every foreign key `ON DELETE CASCADE`. Rows are plans only - a recorded puzzle is never copied here.
- `SetLeaguePuzzleSets` (the whole list), `PlanLeaguePuzzles` (seed, shuffle, also by hand), `SetLeaguePlannedPuzzles`
  (places by hand, null = empty) under `LeagueLock`; `AddLeaguePlanPuzzlesToNights` takes the league, then the events.
- Merged teams: the kept team's nights win, the others come along. Merged puzzles: both tables follow the survivor
  (a set holding both keeps one row) and a revert moves them back.
- Read: `GetLeaguePuzzlePlanRows` + `LeaguePuzzlePlanReader` → `LeaguePuzzlePlan`, then `LeaguePuzzlePlanChecks` (copies
  in use, conflicts, what does not fit, nights to prepare). The public league pages read none of it but "Your puzzle".
- Internal API: `GET …/leagues/{id}/puzzle-plan`, `PUT …/sets`, `POST …/make`, `PUT …/places`, `POST …/nights`
  (`docs/features/internal-api.md` "Leagues"); it does not read or set who sees the plan.
