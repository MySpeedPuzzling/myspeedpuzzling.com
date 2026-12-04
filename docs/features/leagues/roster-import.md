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
| questionnaire (`TeamQuestionnaireFormat`) | order #, first, last name + a team question ("name of your team", any case) | order #, names, e-mail, the team question, an optional partner column / question |

**Only these columns are read** (`RosterField` is the whitelist). Phone numbers, addresses, payments, check-in status
and every other column are dropped when the sheet is read and never reach the stash, the plan, a flash, a log or the
database. Another tool's export = one more format class + a test.

## The join (`RosterJoin`, pure)

1-3 files, at most one of each kind (the questionnaire plus one export, or both exports). Per order number: as many
teams as tickets or answers (whichever is more); tickets sorted by title and answers by team are paired by position,
then numbered `order`, `order-2`, … after sorting by (title, team) - a re-sorted export keeps every team's number.
Captain = the questionnaire's name, else the orders export's, else the buyer; team = the team answer (else the
captain's name). Notes for the preview: an order in one file only, tickets ≠ answers, several tickets in one order, a
captain on several tickets (only one can carry the order number).

## Storage

`ParticipantImportStash::keepRoster()` keeps the joined table only (CSV + `roster.json`) - under
`tmp-imports/<eventId>/` for an event, `tmp-imports/league-<leagueId>/` for a league - and the organiser's choices in
`<token>.choices.json` (the URL would be too long for hundreds of teams). Pruned with every other upload after 24 h.

## Into an event

The participants sheet's import takes the files; the existing preview maps the joined table (the captain carries the
ticket and e-mail; a ticket type may mean several rounds and a division) - see
`docs/features/competitions-management/participant-import-preview.md` "As built: ticketing roster".

## Into a league

`league_roster_import` (`/{_locale}/manage-league/{leagueId}/roster`, `LEAGUE_EDIT`): upload →
`league_roster_preview` → `league_roster_choices` (POST, 303) → `league_roster_confirm` (POST, 303), `league_roster_discard`.

**Preview** (`LeagueRosterPlanner` over `GetLeagueRosterTargets`): each team gets a division, a venue event and a side -
the organiser's choice for the team (a select per team, or "Set for the selected"), else for its ticket type, else what
the league knows (a known team keeps its division and side; a ticket entered at a venue stays there), else a guess
from the title (a division's name in it; a weekday only one venue plays on; one division or one venue = that one). Its
nights = the venue's rounds of the division in the league's weeks (make-ups are added by hand), on the title's weekday
when it names one. A team without a venue, division (when the league has divisions) or nights is left out and asked.

The league side mirrors `UpsertLeagueEntrants` read-only: a known ticket = an update (its name follows the file), a
ticket of a removed team is skipped (nowhere entered) and listed, anything else is a new team. Each venue is planned by
the event's own participant import planner (update only) - so a re-import duplicates nothing and a partner column
fills a captain-only pair.

**Confirm**: `ImportLeagueRoster` (`SerializedByLocks`: the league's key + every venue's participants lock) plans again
and goes on only when the whole fingerprint (teams and tickets of the league, every venue's plan fingerprint, the
teams to upsert) is the previewed one and every venue is one it holds the lock of; then it dispatches one
`ApplyParticipantImport` per venue and `UpsertLeagueEntrants` - one transaction, any refusal writes nothing. Every venue
must be the organiser's to edit (`COMPETITION_EDIT`). `LeagueLiveUpdates::changed()` after the commit.

Linking the imported participants to the league's teams is by ticket (the captain's external id = the team's ticket):
no link rows are written by the import.

## Tests

`RosterJoinTest` (both shapes + questionnaire, CSV and a wide xlsx, header variants, partner, refusals; phone, address
and payment values appear nowhere), `RosterStashTest`, `ColumnMappingRosterTest`, `ParticipantImportRowsFingerprintTest`,
`RosterEventImportTest` + `RosterEventImportFlowTest` (event), `LeagueRosterImportTest` (two venues; the orders shape
asks; re-import adds one late team, skips a removed one, duplicates nothing; a stale preview writes nothing; preview =
handler) + `LeagueRosterFlowTest` (pages), `SerializedByLockMessagesTest` (the locks).
