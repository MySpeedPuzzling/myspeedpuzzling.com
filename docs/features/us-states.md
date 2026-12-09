# US states on profiles and events

GitHub issue #714. Organisers in the US (a Wisconsin vs Colorado league, events across a big country) want to see and
filter by state, not just country. v1 is US only, built so other countries' subdivisions can follow.

## Data model

- ISO 3166-2 subdivision code, stored upper case with the country prefix: `US-WI`. One nullable `varchar(6)` column:
  - `player.subdivision_code`
  - `competition.location_subdivision_code`
  - `competition_series.location_subdivision_code`
- "Region" already means something else in the code (`CountryRegion`, `NetworkRegion`), hence *subdivision*. People
  read **State** everywhere.
- `Value\UsState` (enum, 50 states + DC, backed by the ISO code): `label()` (English name), `shortCode()` (`WI`),
  `fromCode()` (accepts `US-WI`, `us-wi`, `WI`, `wi`), `forCountry($country, $code)` (the state only when the country
  is `us`), `choices()`. State names stay English in every locale (proper nouns; open question below).
- **Invariant, kept by the entities**: a state exists only while the country is `us`. `Player::changeProfile()` and
  `changeCountry()`, and `Competition` / `CompetitionSeries` (constructor, `edit()`, `moveToSeries()`, the
  `changeLocationSubdivision()` setter) drop the state whenever the country is not the US. Other countries later = one
  more enum + `forCountry()` learning their code; the columns and the scope keys already carry the country prefix.

## Where it is asked

| Form | When |
|---|---|
| Edit profile (`EditProfileFormType`) | the "State" select under Country, shown while Country = United States. Not in onboarding `finish_profile` (option `state: false`, Jan 2026-12-09: a nice-to-have for Edit profile) |
| Event wizard basics, past event, series basics; edit event; edit series | the "State" select under Country, shown while Country = United States |
| Internal API create/update competition and series | optional `locationState` (`"WI"` or `"US-WI"`, answered as `"US-WI"`); an update without the key keeps the stored state |

The select is a plain `<select>` (native picker on iOS and Android, no TomSelect for 51 short options). A small Stimulus
controller (`us_state_field_controller.js`) shows it while the country select says `us`; the server renders it visible
or hidden for the saved country and ignores a state sent with another country, so nothing depends on JavaScript.
Messages carry `null|string $subdivisionCode`; on the edit messages it is required (no default), so no caller can
forget it and wipe a stored state.

## Where it shows

- **Player header** (every player page): `#CODE · WI` on the meta line, `title="Wisconsin, United States"` - the flag
  is the avatar's corner, so the code stands next to the code line. Only when the profile is not hidden from the viewer.
- **Players directory**: on the United States country page the state's name under the player's name; in the
  directory of every country (`/en/puzzlers`) `United States · WI`.
- **API v1**: `state` (`"US-WI"`) next to `country` in the player profile (null when private) and the current user;
  `state` next to `countryCode` in the competition detail and list items.
- Events: no new display - an event's place line already says "Madison, WI". The state is for filtering.

## Filters

- **Events page**: the scope key of a US event with a state is `us-wi` (country, dash, state); a country scope
  matches its own key and every key that starts with `<country>-` (`scopeMatches()` in `assets/events_index.js`,
  `EventsScope::matches()` / `matchesKey()` in PHP - the same rule). URL: `?country=us-wi` - like every query string
  of the events page it is `noindex, follow` with the bare canonical (`events/_robots.html.twig`), no SEO page per state. In the US view a row of state chips
  (states with upcoming dates, by count, plus "All states") appears under the country chips; the server renders it,
  the controller shows it in the US scopes only. Online events are never in a state (as they are never in a country).
  An edition without a state of its own takes its series' (the index's inheritance).
- **Players page**: the directory on the United States country page gets a "State" select (`?state=wi`,
  `PlayersDirectoryCriteria::$state`). The directory is public profiles only, so a filter never reveals a private
  player's state. The precomputed Community facts, Most active, People and the Country Cup stay per country (their
  privacy floor of 5 people would need its own rule per state).

## Privacy

The state is masked exactly like the country: `GetPlayerProfile::byId()` carries it (its `isPrivate` is true for the
owner too, so masking in SQL would hide it from the owner's own header), the player header shows it only while
`PlayerHeader::$isHidden` is false, API v1's `PlayerProfileResponse::masked()` nulls it. Lists that filter by state show public profiles
only. `PrivateProfileCanaryTest` pins it: the private fixture player (US) lives in a state whose name appears nowhere
else in the fixtures; strangers never see it on her profile, the friend on her allow list does.

## Backfill of existing US events

`myspeedpuzzling:backfill-us-event-states` - dry run by default (lists what it would set and what it skips),
`--apply` dispatches one `SetEventSubdivision` message per match (the handler sets the state only while it is still
empty and the country is still `us`). A match is strict: country `us`, no state yet, and the location text ends with
`, WI` or `, Wisconsin` (after dropping a trailing `, USA` / `, United States` and a ZIP code). Everything else is
listed as skipped for a person to fill in. Never run against production data without Jan.

## Platforms

- **Web**: the State select sits under Country in the forms; the state chips are a second chip row in the US view.
- **iOS / Android apps**: the same pages in the shells. A plain `<select>` opens the system picker (iOS wheel / sheet,
  Android dialog), which is the native way to pick one of 51 values; the state chip row scrolls sideways like the
  country chips (no wrapping on phones). Nothing appears or jumps after load: the server renders the field and the
  chip row in their final state.

## Left out of v1

- **Leaderboards / ladders by state** (the issue named them): see below - the Players directory got the filter.
- API v1 series list and player connections carry no `state` (profile, `/me`, competition detail and list do).
- The browser half of the events page (state row toggle, `aria-current`, `ensureScopeChip`) and
  `us_state_field_controller.js` (TomSelect's `change`, `data-country-code` on its option) are covered by server
  renders and `scopeMatches()` under node only - not yet walked in a real browser or the apps.

- Leaderboards / ladders by state: their windows and snapshots are keyed by country (`GetFastestPlayers::window()`,
  cached per country); a state needs its own snapshot key and route - a v2 if organisers ask.
- Community facts, Most active, People, Country Cup per state (precomputed, privacy floor).
- The state on every avatar of every list (dozens of queries); header + US directory only.
- Other countries' subdivisions; translated state names.
- Leagues: WI vs CO keeps using sides (by venue) - nothing changes there.

## Open questions for Jan

- State names in English in all six locales (proper nouns), or translated (cs "Kalifornie")?
- Ask the state in onboarding (`finish_profile`) too? Decided 2026-12-09: no, Edit profile only. State names stay English.
