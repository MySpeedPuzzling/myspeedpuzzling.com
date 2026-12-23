---
paths:
  - "src/Entity/LeagueManager.php"
  - "src/Repository/LeagueManagerRepository.php"
  - "src/Message/*LeagueManager.php"
  - "src/MessageHandler/*LeagueManagerHandler.php"
  - "src/Security/LeagueEditVoter.php"
  - "src/Security/RoundResultsEntryVoter.php"
  - "src/Query/GetLeagueManagerRounds.php"
  - "src/Query/GetCompetitionPermissions.php"
  - "src/Query/GetLeagueHomeTeams.php"
  - "src/Services/Leagues/LeagueRoundRights.php"
  - "src/Services/Leagues/LeagueCandidateRounds.php"
  - "src/Services/Leagues/LeagueKindGuard.php"
  - "src/Controller/Leagues/**"
  - "src/Controller/OfficialResults/**"
  - "templates/league_manage/**"
  - "tests/Controller/Leagues/LeagueManager*Test.php"
  - "docs/features/leagues/managers.md"
---

# League managers

Design, rights table and route list: `docs/features/leagues/managers.md`. A manager (`LeagueManager`) looks after ONE league
without being one of its home's organisers, and enters and publishes the results of its nights. Nothing else of the event.

- **`LEAGUE_EDIT` = the home's organisers, `LEAGUE_MANAGE` = that or a manager.** A new league route starts with `LEAGUE_EDIT`;
  `LEAGUE_MANAGE` only when a manager is meant to get in, and never for who manages it, its home, its deletion or anything
  that writes an event's people or rounds (upload, wizard).
- **A new league or results route is put into a list of `LeagueManagerRightsMatrixTest`** - it fails until it is.
- **A round's results:** `ROUND_RESULTS_ENTRY` with the `CompetitionRound` (never the event's id), or
  `LeagueRoundRights::mayWorkWithResults()` inside a league's reads. Read from the league as it is now, only for events
  under its home. `LeagueNight::$mayEdit` = the event, `$mayEnterResults` = its results: a link into the event asks the
  first, "Enter times" and publishing the second.
- **A round the league does not hold needs `COMPETITION_EDIT`**, to add it and to be told about it
  (`LeagueRounds::weekRound()`, `LeagueCandidateRounds`).
- **A change that takes nights out of the league** asks `LeagueRounds::assertMayLeave()`: a manager could not put them back.
- **People, names, puzzles:** a manager is told - and may enter (`RecordRoundResults::$onlyPeopleOfRoundIds`) - only people
  entered in the league's nights (`isOnlyManagerFor()`), never the
  name of a draft event elsewhere, and a secret puzzle no sooner than everybody. An online night they publish only once
  its hosts decided it, or its day is over when its clock never ran (`OnlineRoundDecided`).
- **A night's name in a question, a message or an aria text** is `league_night_title()` / `LeagueNightTitle` (plain text), never an
  `include()` put into another text: that escapes it twice.
- In a template of `league_manage/`: a link to the home, the wizard, the upload or an event stands behind
  `on_home_team` or `COMPETITION_EDIT` (`testNoPageOfTheLeagueLeadsAManagerIntoARefusal` follows every link).
- The list of managers and teams is for organiser pages only.
- **Words:** the people of the home are its "organisers", never its "team" (a league's team plays). Where a manager misses
  something, the page says who does it. A way that is refused is not offered: `LeagueNight::$waitsForHosts`.
