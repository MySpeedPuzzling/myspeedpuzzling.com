# Roster import: ticketing exports into an event or a league

Organisers sell league and event tickets through a ticketing tool. Its exports are uploaded as they are - no editing in
a spreadsheet first - and joined on the order number. Package ROSTER of the leagues delivery (J9, J18).

## The exports (a registry)

`src/Services/ParticipantImport/Roster/Format/`: one class per export shape, a header signature and a field mapping
(`RosterExportFormat`, autoconfigured and collected by `RosterExportFormats`). Headers are compared after
`RosterHeaders::normalise()` (case, spaces, `#` spacing, trailing punctuation ignored - `Order #` = `Order#`).

| Shape | Recognised by | Read |
|---|---|---|
| tickets export (`TicketsExportFormat`) | order #, title, buyer name | order #, title (night + division), buyer name |
| orders export (`OrdersExportFormat`) | order #, order status, payment status, first name, last name | order #, first and last name - no title |
| questionnaire (`TeamQuestionnaireFormat`) | order #, first, last name + a team question (the whole header: "… name of your team", "your team's name", any case - "… team captain" is not) | order #, names, e-mail, the team question, an optional partner column / question |
| participant list (`ParticipantListFormat`) - a registration site's "Exported Data" sheet: `Name, League, First Name, Last Name, Email, City, State, Cell Phone, Team Name`, one row per team (its captain), no order number | league, first, last name, team name - no order # | league (= the ticket type / title), first and last name (the captain), e-mail, team name - never city, state, phone |

**A single file** goes the roster way only when it is a tickets or orders export or a registration site's participant
list beyond doubt - `RosterExportFormat::recognisedAlone()`: columns no ordinary participant list has (tickets:
`Ticket/Add-on` + `Buyer Name`; orders: `Order Place By` + `Order Status`) or the list's own set (`Name` + `League` +
`First Name` + `Last Name` + `Team Name`) - in a league's roster upload and in an event's participants import alike.
Every other single file - a list with `Order #`, `Title` or `Team` included
- keeps the participant import's own path exactly (`RosterEventImportFlowTest`). Recognition reads only the first rows
of each sheet; the recognised sheet is read in full once. `RosterExportFormatsTest` checks that every known export is
claimed by exactly one registered format. A new file **role** is a change of `RosterJoin`, not only a format.

**Only these columns are read** (`RosterField` is the whitelist). Phone numbers, addresses, payments, check-in status
and every other column are dropped when the sheet is read and never reach the stash, the plan, a flash, a log or the
database. Another tool's export = one more format class + a test.

## The join (`RosterJoin`, pure)

1-3 files, at most one of each kind (the questionnaire plus one export, or both exports). Per order number: as many
teams as tickets or answers (whichever is more); tickets sorted by title and answers by team are paired by position,
then numbered `order`, `order-2`, … after sorting by (title, team) - a re-sorted export keeps every team's number.
Captain = the questionnaire's name, else the orders export's, else the buyer; team = the team answer (else the
captain's name). An answer beyond the order's tickets gets no title (nothing guessed - the organiser chooses) and is numbered after
the ticketed teams. A captain
on two tickets of one order: the first team is entered, the others are marked `captainRepeated` and left out (one
person can't play in two teams of a night). Notes for the preview: an order in one file only, tickets ≠ answers,
several tickets in one order, a captain on several tickets.

**A participant list** (`RosterFileRole::ParticipantList`) is a whole roster in one file and is joined with nothing
(with another file: `list_alone`). Each row is its own ticket and answer at once, the teams in the file's order; its ticket (`RosterJoin::listTicket()`)
is `list-` + 12 hex of a hash of the captain's e-mail (case ignored) + the League value - without an e-mail the captain's
name (`ParticipantNameKey`), else the team name, + the League value. Chosen so that a re-export (other order, a renamed
team, a changed phone) keeps every ticket and a re-import updates instead of duplicating; with the League value in it
one captain's teams of two nights are two teams (an e-mail alone would make them one order and drop the second as
`captainRepeated`); hashed so no address is a ticket (tickets are shown as the order and stored as the participant's
external id). The cost: a changed e-mail or a renamed ticket type makes a new team (the old one stays - removed by
hand). The planner reads a plural weekday ("Tuesdays - Team of 2 …") as the night.

## Storage

`ParticipantImportStash::keepRoster()` keeps the joined table only (CSV + `roster.json`) - under
`tmp-imports/<eventId>/` for an event, `tmp-imports/league-<leagueId>/` for a league - and the organiser's choices in
`<token>.choices.json` (the URL would be too long for hundreds of teams). Pruned with every other upload after 24 h.

## Into an event

The participants sheet's import takes the files; the existing preview maps the joined table (the captain carries the
ticket and e-mail; a ticket type may mean several rounds and a division) - see
`docs/features/competitions-management/participant-import-preview.md` "As built: ticketing roster".

## Into a league

`league_roster_import` (`/en/manage-league/{leagueId}/roster`, cs `/sprava-ligy/{leagueId}/soupiska`, `LEAGUE_EDIT`): upload →
`league_roster_preview` → `league_roster_choices` (POST, 303) → `league_roster_confirm` (POST, 303), `league_roster_discard`.

**Preview** (`LeagueRosterPlanner` over `GetLeagueRosterTargets`): each team gets a division, a venue event and a side -
the organiser's choice for the team (a select per team, or "Set for the selected"), else for its ticket type, else what
the league knows (a known team keeps its division and side; a ticket entered at a venue stays there), else a guess
from the title (a division's name in it; a weekday only one venue plays on; one division or one venue = that one). Its
nights = the venue's rounds of the division in the league's weeks (make-ups are added by hand), on the title's weekday
when it names one. A team without a venue, division (when the league has divisions) or nights is left out and asked.
**Places (J16):** when one event holds several places (its league nights carry `league_week_round.place`, set by the
league wizard or on the weeks page), each place is a venue of its own (`LeagueRosterTargets::venues()`, a choice
`"<event id>|<place>"`): a team gets only its place's nights, never another place's on the same weekday; the guess also
takes a place named in the ticket title (the longest name when one holds another: "Harbour Hall Annex" over "Harbour
Hall"); a re-import keeps the place of the regular nights the ticket is entered in, over any choice or title (entered at
several places - asked, never moved); a team without a side of its own gets the place's side (the side of its nights),
a team with one keeps it. The event alone is no venue then - asked. Places come from regular nights only: a make-up or a
regular night without a place makes no venue (the organiser page warns "a night without a place"). Places compare
through `LeaguePlaceName` (spaces trimmed and collapsed, case ignored in any script) and never hold `|` or control
characters (`invalid_characters`). On the weeks page a night picks one of its event's places; "Places" renames a place
for all its nights at once, so a rename never splits one place into two venues.

**Late sign-ups.** A first import (the league has no team yet) enters every night, past ones included - backfilling a
season is a main use. Once the league has teams, no team is added to a night that is over: a night is over when a
result is recorded in its round or its start has passed (the clock). A new team (a late sign-up) joins only the
nights still to come and its row says "Joins from Week N"; a known team keeps the nights its ticket's participant is
already entered in (`LeagueRosterTargets::$roundsOfTicket`) and is added only to nights not over. A team with no such
night left is still added to the league, entered at no night: its row says "Joins no night yet - add nights on the
weeks page" (`LeagueRosterTeamPlan::$joinsNoNight`, `joinsNoNight` in the internal API) - the league entrant and its
ticket are written, no participant at the venue; a re-import after nights are added enters it there. Preview and confirm both read the clock, so a night that starts
in between makes the preview stale.

The league side mirrors `UpsertLeagueEntrants` read-only: a known ticket = an update (its name follows the file), a
ticket of a removed team is skipped (nowhere entered) and listed, anything else is a new team. Each venue is planned by
the event's own participant import planner (update only) - so a re-import duplicates nothing and a partner column
fills a captain-only pair.

Left out before Confirm, the reason on the team's row (status `refused`, `league_roster.refused.*`): no name, a name
over 255 or a ticket over 100 characters, more teams than `League::MAX_ENTRANTS`, a repeated captain. The venue
plan's row messages are shown on the team they are about (row = its ticket), and a participant the ticket matches
whose name the file changes is said plainly there: "the name from the file replaces <old>" (`name_from_file`) - the
existing import rule renames them, a linked player included. An order of several tickets whose known
team changed its name since the last upload (the numbering by title and team may have swapped) waits: its teams are
shown side by side (old → new name) and are left out until "These teams are right" (choice `orders[<order>]`).
A venue the user can't `COMPETITION_EDIT` shows its name only, none of its people's messages.

**What the titles said** (ticket types on the preview): "From the title: Competitive" where a title names a division or a venue
(`LeagueRosterPlanner::readFromTitle()`), "Choose a division" marked and first in the list where its teams wait for one. Both
confirm buttons wait while a choice is unsaved. After the import the organiser is on the league's Teams page.

**Confirm**: `ImportLeagueRoster` (`SerializedByLocks`: the league's key first, then every venue's participants lock,
sorted - the one lock order, league → events, `LeagueLock`; no handler holding an event's lock dispatches a league
message, `SerializedByLockMessagesTest`) plans again
and goes on only when the whole fingerprint (teams and tickets of the league, every venue's plan fingerprint, the
teams to upsert) is the previewed one and every venue is one it holds the lock of; then it dispatches one
`ApplyParticipantImport` per venue and `UpsertLeagueEntrants` - one transaction, any refusal writes nothing. Every venue
must be the organiser's to edit (`COMPETITION_EDIT`, else a flash and back to the preview). `LeagueLiveUpdates::changed()` after the commit.

Linking the imported participants to the league's teams is by ticket (the captain's external id = the team's ticket):
no link rows are written by the import.

## Tests

`RosterJoinTest` (both shapes + questionnaire, CSV and a wide xlsx, header variants, partner, refusals; phone, address
and payment values appear nowhere; the participant list alone in CSV and an "Exported Data" workbook, `RosterUpload`
taking it alone, its tickets stable across a re-export, never joined with another file), `RosterStashTest`, `ColumnMappingRosterTest`, `ParticipantImportRowsFingerprintTest`,
`RosterEventImportTest` + `RosterEventImportFlowTest` (event), `LeagueRosterImportTest` (two venues; the orders shape
asks; re-import adds one late team (mid-season: only the nights not over, either rule alone ends a night; after the
last night refused; a first import backfills every night), skips a removed one, duplicates nothing; a rename from the
file is said; a stale preview writes nothing; venue B failing rolls back venue A; refusals and a renamed order wait;
preview = handler; two places of one event on the same weekday keep their own nights and sides; a participant list's
choices per League value, its re-import updating, city/state/phone stored nowhere) + `LeagueRosterFlowTest`
(pages), `SerializedByLockMessagesTest` (the locks).
