---
paths:
  - "src/**/*UsState*"
  - "src/**/*Subdivision*"
  - "src/**/*UsEvent*"
  - "templates/**/*us_state*"
  - "assets/**/*us_state*"
  - "tests/**/*UsState*"
  - "tests/**/*Subdivision*"
  - "docs/features/us-states.md"
---

# US states (issue #714)

Loaded when you touch the US state code. Design of record: `docs/features/us-states.md` - update it when behaviour
changes.

- **Data**: ISO 3166-2 upper case (`US-WI`) in `player.subdivision_code`, `competition.location_subdivision_code`,
  `competition_series.location_subdivision_code`. `Value\UsState` (50 states + DC; `fromCode()` takes `US-WI`/`wi`,
  `forCountry()` = the state only with country `us`, `shortCode()` `WI`, `urlCode()` `wi`, `label()` English name).
  **Invariant in the entities**: every country change drops the state (`Player::changeProfile()`/`changeCountry()`,
  `Competition`/`CompetitionSeries::edit()`, `moveToSeries()`); `changeLocationSubdivision()` is the setter,
  `locationState()` the reader. Editions (`AddEdition(s)`), copies (`DuplicateCompetition`) and
  `ConvertCompetitionToSeries` take the state along.
- **Messages**: `EditProfile::$subdivisionCode`, `EditCompetition(Series)::$subdivisionCode` are required (no default:
  a caller that forgets it would clear the state); `AddCompetition(Series)` default null.
- **Forms**: `EditProfileFormType` (edit profile only - `finish_profile` passes `state: false`; `_country_field.html.twig` with `state_field`),
  `CompetitionFormType` (wizard basics, series basics, edit event, edit series) and `PastEventFormType`
  (`_us_state_row.html.twig`): a plain `<select>` shown while the country is the US (`us_state_field_controller.js`
  on the wrapper; event forms' country options are indexes, each carries `data-country-code`). The server renders it
  shown/hidden for the saved country.
- **Shown**: player header meta line `· [flag] WY` (title = name), only `not this.isHidden` - `GetPlayerProfile::byId()`
  carries it unmasked like the country (its `isPrivate` is true for the owner too); US directory cards. Pinned by
  `PrivateProfileCanaryTest` (her state `US-WY`, needle "Wyoming" - in no other fixture).
- **Events page**: scope key `us-wi` (`EventsScope::keyOf()/matches()/matchesKey()`, `scopeMatches()` in
  `assets/events_index.js` - a country scope takes its states' keys, a state only itself), URL `?country=us-wi`;
  `EventOccurrence::$state` (own, else the series' when the country is inherited - one column in the one statement),
  `EventSeriesRow::$state`; state chip row `[data-ev-states-of="us"]` (`EventsPage::$stateChips`, upcoming in-person
  public dates) shown in the US view and its states. Tests: `EventsPageUsStatesTest`, `EventsIndexScriptTest`.
- **Players**: `PlayersDirectoryCriteria::$state` (`?state=wi`, US scope only), `GetPlayersDirectory` (public only).
  Community facts / Most active / People / Country Cup / ladders stay per country (left out of v1).
- **APIs**: v1 `state` in player profile (null when masked), `/me`, competition detail and list; internal API
  `locationState` in and out of competitions and series (`CompetitionInput`, `SeriesInput`, `AdminCompetition`).
- **Backfill**: `myspeedpuzzling:backfill-us-event-states` (dry run; `--apply`), `UsStateFromLocation::parse()` (strict
  end of the text), `GetUsEventsWithoutState`, `SetEventSubdivision` (never overwrites).
