# League managers

A league is managed by the team of its home (its series or organization). It can also have **people of its own**: a league
manager looks after ONE league without being on that team. No managers = everything works as before.

## Who may what

| | Home's team | League manager |
|---|---|---|
| Rules, name, description, weeks, divisions, teams, puzzles and the plan, publishing the league | yes | yes |
| Enter, publish and take back the results of the league's nights | yes | yes, of nights at the home's own events; an online night only once it is over and its hosts decided every result |
| Add an entry to a night: somebody of the league's other nights, or a new name typed in | yes | yes, like a referee (part of entering results, kept on purpose) |
| Confirm or refuse a competitor's time proposal on a night | yes | yes, like a referee (kept on purpose) |
| Take a night out of the league: one by one, with its week or its division, or by adding the first division | yes | no (only a night they could put back: of an event they edit) |
| Say which team a person plays for | anybody of the event | people entered in the league's nights |
| Table numbers, who advances, seating, exports, the Results desk | yes | no |
| Add a night to the league | an event they edit | no (only an event they edit anyway) |
| A night's day, start time, name; the event, its page, team and participants | yes | no |
| Upload teams (it writes the events' participants), the league wizard (it creates events) | yes | no |
| Where the league belongs, its logo, its managers | yes | no |
| Delete the league | the home's owner | no |

Admins may do everything. A ranking over time has no managers (nothing there is a night).

## Data and rights

- `LeagueManager` (`league_manager`: league, player, added by, added at; unique per league and player; goes with either).
  Written by `AddLeagueManager` / `RemoveLeagueManager` (the home's team only, at most 50, under `LeagueLock`). Somebody of the
  home's team is not added: they can do it all already.
- `GetCompetitionPermissions` has the kind `league` → `CompetitionPermissions::managesLeague()`. It gives nothing about an
  event, a series or an organization.
- `LeagueEditVoter::LEAGUE_MANAGE` = `LEAGUE_EDIT` or a manager. **`LEAGUE_EDIT` stays the home's team**: a new league route
  uses it unless a manager is meant to get in.
- **Results of a night:** `RoundResultsEntryVoter::ROUND_RESULTS_ENTRY` (subject = the `CompetitionRound`) = the event's
  organisers and referees (`COMPETITION_RESULTS_ENTRY`) or a manager of a league that holds the round **now**
  (`GetLeagueManagerRounds`, read on every request). Out of the league, or the person removed = refused from the
  next request on. Only a live page that is still open goes on getting the night's updates until its Mercure token ends - at
  most an hour, as for a removed referee; it loads and saves nothing any more.
  In a league's own reads `LeagueRoundRights` answers the same for THIS league: unpublished results, "Enter times", publish.
- **Only nights of events under the league's home.** Whoever adds the manager edits those events themselves. A night at
  somebody else's event came with that organiser's own yes to the league, not to a stranger entering its results.
- **No night leaves the league by a manager who could not put it back** (`LeagueRounds::assertMayLeave()` in `SetLeagueWeeks` and
  `SetLeagueDivisions` → `nights_not_yours`, 422): their right to its results would go with it. The pages show who can instead
  of the button. A night another division plays too stays in the league, so that division may go. The home's team, an editor
  of the event and the internal API take nights out as before.
- **An online night** is published by its hosts at any time; a manager waits for `OnlineRoundDecided`: the clock ended, the
  5 minutes of the time-up questions passed and nothing waits for a host. No 30-minute last chance as for the round itself.
- **The league moves to another home:** its managers stay in it and work with its nights at the NEW home's events. That
  home's team sees them in Settings and removes them, and only somebody on both teams can move a league - who could have added
  them there anyway. The page says so before the move. Nights at the old home's events are not theirs any more, at once.
- **Results sent late:** a phone that was offline while the manager was removed keeps what it holds, says "this account may
  not enter results of this event (any more)" and offers retry or discard - never sent again by itself, never dropped (the outbox's
  `forbidden`, as for a referee).
- **No way in by adding a round:** `LeagueRounds::weekRound()` asks `COMPETITION_EDIT` for every round the league does not
  hold yet, and `LeagueCandidateRounds` offers only rounds of events the player edits (the home's drafts are not told).
- A manager enters results like a referee: the server refuses table numbers and qualification, and the round's state lists
  only the rounds of their league, "Add somebody" only people entered in them (`official_results_event_people`).
- A name of a draft event elsewhere is not told (the weeks page: "An event that is not public", with its day, as the puzzle
  plan does). A puzzle still secret is secret to a manager as to everybody; the plan names the others also while the home's event is a draft.
- Not opened: the API and the internal API (no manager endpoints), the participants sheet, the referees page, online review,
  name-tag scans, rankings.

## Routes

`LeagueManagerRightsMatrixTest` holds the lists and tries them as every role. A route in none of them fails the test.

| Routes | Who |
|---|---|
| `league_manage`, `league_settings`, `league_publish`, `league_weeks`, `league_divisions_groups`, `league_puzzles`, `league_puzzle_plan*`, `league_teams*`, `league_team_*`, `league_link_participant`, `league_link_partners`, `league_entry_link`, `league_unlink`, `league_night_results` | home's team, managers |
| `league_add_rounds`, `league_confirm_players` | the same, and `COMPETITION_EDIT` of the event (of each person's event) |
| `league_managers_add`, `league_manager_remove`, `league_roster_*`, `league_wizard_*` | home's team |
| `league_delete` | the home's owner |
| `live_results`, `official_results_round_state`, `official_results_record`, `official_results_event_people` | the event's organisers and referees, managers of a league with the round |
| everything else with an event, a round or a league in its address | unchanged: the test compares a manager's answer with the same player's without the league |

## Pages

- **Settings → "Who manages this league"** (`#managed-by`): the teams, then each manager with "Remove", and "Add managers of
  this league" (the same picker as an event's team). A manager reads the list and what they may do; "Belongs to" and the
  logo are locked rows. A manager with a private profile is named to whom they allowed (else `#CODE`), as in the picker; a
  blocked one stays in the list, so their rights can be seen and taken away.
- **"Your leagues and rankings"** and the menu's link to it: the leagues a player manages are listed.
- **Weeks and overview:** a manager's night has "Enter times" and "Publish results" / "Unpublish"
  (`league_night_results`, a confirm that says how many results are missing) instead of the Results desk. No day or time
  fields, no "Add a night"; one line says who adds nights.
- **Teams:** the people linked to a team and those entered in the league's nights are named, never an event's whole list.
- **Live entry:** a manager's back link leads to the league they came from. A scanned tag of somebody who is not in the round offers
  no "Open their round" (`viewer.leagueOnly`).

An added manager is not notified (nobody added to a team is).

## Tests

`LeagueManagerRightsMatrixTest` (role x route - no 5xx, the only 404 listed -, the rest of the router, rights ending) and `LeagueManagersTest` (adding and
removing, every link of a manager's pages opens, home and logo stay, results and publishing, an online night, adding, moving and taking out a night, people, draft events, secret puzzles, a new home).
