# Names in public results (participant names privacy)

An organiser chooses how an event's public pages show the names of its participants: in full (the default, as before),
or shortened to "Anna S." after the event, or always. The names stay stored in full. Organiser pages, exports and name
tags always show them in full. Only public pages shorten them.

Asked for by a state jigsaw association (2026-12-08): full names are needed while preparing and running the event, but
the results that stay online afterwards should show only "First L.".

## Jan's decisions (2026-12-08)

| Question | Decision |
|---|---|
| Who is shortened | Everyone, once the organiser switches it on. A participant linked to a MySpeedPuzzling profile also shows the profile's name next to the shortened one (unless the profile is private to the viewer). |
| Format | Always "Anna S." (first name(s) + last initial + dot), also for events whose list is written "Last First". |
| Two people would look alike | Add letters of the last name until they differ ("Jessica Sm." / "Jessica Sc."). |
| Where | Public pages only. Organiser surfaces (participants sheet, results desk, exports, name tags, check-in, referee pages) keep the full names. Names are stored in full; masking happens at display time. |
| When | The organiser picks: Full names (default) / Shorten after the event / Always shorten. |
| Name order | The organiser says how the list is written: "First Last" (default) or "Last First". A name with a comma is read as "Last, First" whatever the setting. |

## Settings

- `competition.participant_names` (`ParticipantNamesShown`, nullable): NULL = full names, `after_event`, `always`.
- `competition.participant_name_order` (`ParticipantNameOrder`, nullable): NULL = `first_last`, `last_first`.
- Written only through `Competition::changeParticipantNames()` (message `ChangeParticipantNames`, its handler refuses
  "after the event" on an undated event - `ParticipantNamesNeedEventDate`). `DuplicateCompetition` copies both.
- Page `participant_names_settings` (`/en/names-in-results/{competitionId}`, `COMPETITION_EDIT`): radios + a preview of
  the event's own names in both orders (`ParticipantNamesPreview`; the column of the order not chosen is hidden by CSS
  `:has()`, no script). Linked from the edit page's button row and the toolkit's "Participants & profiles" card.
  After a save the controller calls `PublicStandingSnapshots::changed()` (the league snapshots key on it too).

## When

`ParticipantNamesSetting::shortensAt($now)`: `always` = from now on; `after_event` = from the end of the event's last day
in its time zone (`Competition::endsAt()`, the same rule as registration: `RegistrationAvailability::eventEndsAt()` over
`RoundTimezone::resolve()`). An event without a date never ends, so "after the event" is refused for it on the form.

## The shortened name

`ShortenedNames` (pure) is built over every non-deleted participant name of the event, so a name is shortened the same
way on every page:

- last name = the last word ("First Last") or the first word ("Last First"); a comma means "Last, First";
- output = given name(s) + the first letter of the last name in capitals + "."; one-word names stay as they are;
- people with the same given name and last initial get the fewest letters of their last name that tell them apart
  (compared folded: case and accents ignored, `SearchText::fold()`); at most all letters but one are shown, so a last
  name is never written out whole ("Smith" next to "Smithson" → "Smit.");
- two people typed with the same full name stay alike.

`PublicNames` wraps it for readers: `name()`, `isShortened()`, and `teamName()`, which shortens only the
import-generated "Team of <name>". A team name the organiser typed is the organiser's own words and stays.

## Readers (public surfaces)

No extra SQL statement while the setting is off: each public reader selects `competition.participant_names` in a
statement it already runs and calls `GetPublicParticipantNames::forEvent($competitionId, $shown)`. NULL costs nothing.
A set value costs one memoized statement per event and request (`ResetInterface`): the setting, the dates and zone, and
every participant name. Statement budgets and goldens stay unchanged.

| Surface | Reader |
|---|---|
| Round results (official), standings (sum + stages), bracket, league rosters + tables | `OfficialEntrantsView::entrant()` (`PublishedRoundEntrant::$playerName` = shown name, `$recordedName` = stored, `$profileName` = MSP name when shortened and visible) |
| Competitor list + competitor page ("This is me" names too) | `GetCompetitorList`, `GetCompetitorPage` |
| Who's going on the event page, the join picker | `GetCompetitionParticipants` (matching the viewer's name still compares stored names) |
| Displays (timer screens, overlays) | `GetCompetitionDisplayState::people()` / `teams()` |
| Analytics studio | `GetAnalyticsStudioEntrants` (round row carries `participantNames`) |
| League "team's people from day one" | `GetLeagueParticipantEntrants` (per person) |

Matching never uses the shown name: "Add to my profile" (`OfficialEntryTimePrefill`) and "your name is on the list"
(`GetPublishedRoundResults::hasViewersName`) compare `recordedName`.

The profile name next to a shortened name: `templates/_leaderboard_player.html.twig` and the competitor list render
`profileName` as "Hugo S. (John Doe)". JSON surfaces carry the shortened name only.

Caches: standing and league snapshots live 60 s, studio answers key on the entrants' (shortened) names, displays poll.
At the end of the event the flip heals within a minute.

## Not covered (docs/TODO.md "Names in public results")

- Imported sheet results (`event_imported_result.name`, the event results import) keep the sheet's names.
- League team names typed by organisers (often built from members' names) are shown as typed.
- Live video (LiveKit) participant names.
- The event page's who's-going list shows linked players by their profile name, private ones included (only their
  numbers are masked). Older than this feature; see the TODO.

## Guards

- `tests/Value/ParticipantNames/ShortenedNamesTest.php` - the rule, `PublicNames`, `ParticipantNamesSetting`, the preview.
- `tests/ParticipantNamesCanaryTest.php` - every public surface after the event: short names present, no full name;
  before the end full names; "always" before the event; organiser sheet keeps full names; linked public profile adds its
  name, the private one only for her allowed friend; the public league. **Add every new public surface listing an
  event's participants there.**
- `tests/Controller/ParticipantNamesSettingsControllerTest.php` - access, saving, undated refusal, preview, links.
