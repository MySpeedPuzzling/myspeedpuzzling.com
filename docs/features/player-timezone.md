# The player's time zone

`player.timezone` - the player's IANA time zone (`Europe/Prague`), null while not known. Built 2026-10-18 as a
prerequisite: solve dates are stored without a time and `tracked_at` is UTC, so a personal "Insights" page (logging time
of day), digest e-mails, streak days and event times need the player's zone to speak local time.

## Rules

- **Only listed zones are stored**: `Value\TimezoneIdentifier` is the one rule - an identifier in
  `\DateTimeZone::listIdentifiers()` **that ICU knows too** (below). A browser's old name (Chrome reports the CLDR `Asia/Calcutta`, `Europe/Kiev`) is
  stored as the listed zone it links to (`Asia/Kolkata`, `Europe/Kyiv`, through ICU's equivalent ids); anything else is
  ignored, never stored. `Player::changeTimezone()` refuses an unlisted value.
- **Written only by handlers**: `RegisterUser` / `RegisterWithOauthIdentity` (sign-up), `EditProfile` (the settings -
  null clears it, an unknown value leaves it as it was; the message has no default for it, so every form sending
  `EditProfile` must carry the field) and `DetectPlayerTimezone`.
- **Detection never overwrites a choice**: `DetectPlayerTimezone` → `Player::fillDetectedTimezone()` fills an empty
  value only.
- **No writes on GET**: a signed-in player without a zone is never set silently on a page view. The settings field and
  the profile panel ask instead.
- **Private**: only `GetPlayerProfile::byUserId()` (the signed-in player's own row) puts it into a profile. `byId()` reads it for
  `GetPlayerTimezone` alone, so that a page counts by its player's clock without a statement more, and takes it out again: public pages
  never see it. The puzzle-library export lists it in `about` (own data), and API v1 returns it only to the owner:
  `GET /api/v1/me` → `timezone` (since 2026-11-22, read from the token's `Player`; display only - a result's
  `finished_at` is a calendar day and is never converted with it). No other API answer carries it.

## PHP and ICU

PHP and ICU each carry a tz database, and PHP's is usually newer. An `IntlDateFormatter` (so also Twig's
`format_datetime`) **throws** for a zone only PHP knows: Home answered 500 for players from Chile without a time zone,
because the first of Chile's zones by name, `America/Coyhaique` (2025), is unknown to ICU 72 (2026-12-26, WEB-K5).

- `TimezoneIdentifier` is the only reader of PHP's list (`TimezoneIdentifierTest`): `isListed()`, `all()`, `ofCountry()`
  hold only what both know, worked out once per worker. `RoundTimezone`, `LeagueWizardTimezones`, `MonthRecapCalendar`,
  `HomeFeedReader::zoneOf()` and Symfony's `TimezoneType` (`KnownTimezonesExtension`) take their zones through it.
- **A zone younger than ICU is replaced by one with the same clock** (`SAME_CLOCK`: Coyhaique → Punta Arenas, Ciudad
  Juárez → Denver, the only listed clock like it - no other Mexican zone follows the daylight saving of the USA). Only
  while ICU does not know the name: after an ICU update the real name is stored and shown by itself. A new young zone
  without an entry fails `TimezoneIdentifierTest` (a newer PHP image brings it): add it with an older one of its clock. `ofCountry()` lists the lent zone among
  the country's own, so an organiser in Ciudad Juárez can choose their clock in the event and league wizards.
- **Reading a stored one**: `known()` (rounds, registration - the zone itself or the one of the same clock, never the
  country's default, which could be another time) and `normalize()` (players - old names too). `PlayerProfile::$timezone`
  is already normalized.
- **The settings keep it**: the field shows a stored young zone as its same-clock one, a zone nothing is known of by its
  bare name; saving another field leaves the stored value as it is (`EditProfileHandler`).
- **The country guess** knows the young names with their own country (`mx`, `cl`). A player in Ciudad Juárez whose zone was
  detected at sign-up has `America/Denver` stored, so with no country saved the guess is the USA - a preselected guess they
  change, never saved by itself.

## Where it is detected

The browser's `Intl.DateTimeFormat().resolvedOptions().timeZone` (`assets/browser_timezone.js`), filled into a hidden
field by `timezone_detect_controller.js` (lazy):

| Path | Field |
|---|---|
| Native registration (`/register`) | `registration_form[timezone]` (`RegistrationFormType`, `HiddenType`) |
| Social sign-up (Google, Microsoft, Apple, Facebook) - the rule-4 confirmation `/register/social`, both its normal and its Apple "Hide My Email" form | `timezone` (`_timezone_detect_input.html.twig`) |
| Safety net: the welcome screen `/welcome` (every sign-up lands there), rendered only while the account has no zone | `POST /detect-timezone` (`DetectTimezoneController`) → `DetectPlayerTimezone` |

Social sign-up never creates an account straight from the OAuth callback (it always passes the confirmation), so the
two forms cover every sign-up path. The legacy `RegisterUserToPlay` (a pre-2026 account without a player) is left out.

## Settings

"Time zone" on the edit-profile form (`EditProfileFormType`, shared with `finish_profile`, where it is asked up front
next to the country since 2026-11-13 - it used to sit folded under "Add more", where the detected zone was never
preselected): a select grouped by region, names from ICU in the page's language
(`Services\TimezoneChoices`: `Timezones::getName()`, UTC through `IntlTimeZone`), sorted by the city in brackets,
searchable through TomSelect (`timezone_select_controller.js`, lazy, partial `_timezone_field.html.twig`).

- **Anchor**: the select's id is `timezone` (`EditProfileFormType::TIMEZONE_ANCHOR`) - link to
  `path('edit_profile') ~ '#timezone'`. The page lands below the sticky header (`scroll-margin-top` on the field) and
  the controller scrolls to it again and focuses it once TomSelect has replaced the select. The list stays shut there
  (`focusWithListShut()`); it opens at the player's own tap or key, with the chosen zone marked and in view (`assets/long_list.js`,
  the same for Nationality).
- **Detected, not saved**: while nothing is saved, the controller preselects the browser's zone and shows "Detected from
  your browser - it is saved once you save your profile." Nothing is stored until the player presses Save.

## The country guess

The country field next to it (`_country_field.html.twig`, `profile_country_controller.js`: TomSelect with flags,
names in the page's language, the English name searchable) preselects a guess while no country is saved - "We think
you're from Czechia - change it if not", stored only on Save like the zone. The guess is the country of the time zone
(the saved one, else the browser's; `TimezoneIdentifier::countryCodes()` = zone.tab, aliases included, rendered into the
page only while there is something to guess), else the browser's language (`assets/country_guess.js`). The zone first:
it is the device's own setting, while the language is often a default (`en-US` in Prague). No IP geolocation: the site
is not behind a proxy that tells the country, an external lookup would send the visitor's IP to a third party, and a
GeoIP database is upkeep for a guess the zone already gives; a VPN would mislead it too. An expat's zone names the
country they live in - they correct it once.

With nothing chosen the field says "Choose your country" in grey. The hint, or the chosen country, steps aside while
something is typed and is back once the input is empty. "Choose your country" is still an entry of the list, the one that
clears the country, so what the form sends does not depend on it (`ProfileCountryScriptTest`).

## "Add your time zone" notice

A tip on the player's **own** profile (`_notice.html.twig`), with a button to its field (`edit_profile#timezone`). Closed
for good with `HintType::ProfileCompletion` (`dismiss-hint`).

`WhatStandsAboveTheContent::onOwnProfile()` decides when: the profile has one notice at a time (home-feed/phase-2-feed.md
"The own profile"), and the time zone comes after what waits for the player and after "Add your country"
(`Players:CountryNudge`, with its own inline form). Never while getting started is left: it asks for both. Cost: no query
while nothing is missing (the owner's row is already loaded), one (`IsHintDismissed::dismissedAmong()`) otherwise.

## The day a new result starts with

A result's date is the player's own calendar day, stored at midnight UTC as written and never converted (Jan,
`time-and-clock/STATUS.md`, answer 6). Until December 2026 the add form started with the server's (UTC) day. In an
American evening that was tomorrow: the calendar allows no later day than the device's today, so the field looked empty
and still sent tomorrow. In a New Zealand morning it was yesterday, and nothing showed it.

1. **The server starts with today in the stored zone** (`SolveDate::dayOf()`, no zone: UTC). The day is right at once, no
   date changes before the eye.
2. **The device has the last word** (`startOnOwnDay()` in `assets/datepicker_locale.js`, before the calendar or the
   device's own date input takes the field): it knows where a traveller is, and the zone of a player who has none stored.

The device corrects **only a day nobody chose**. `PuzzleAddController` marks the field of a fresh form
(`data-starts-today` = the day it put in); a refused form, an official result's day (`?official_entry=`) and the edit form
carry no mark. The first change - typed, picked, "When was it?" - takes the mark away for good. If the two days are more
than one apart, no time zone explains it: the device's clock is wrong, the server's day stays and the calendar allows it.
Any fault in the script leaves the server's day. Nothing is written to the profile.

- **The edit form is left alone:** it shows the stored day, and an empty one is an answer ("I do not remember the date").
- **The server refuses no future day** here, it never did; only the calendar does.
- **Right after midnight** the form offers the new day, also for a puzzle finished at 23:50.
- **Readers that compare with "today"** must expect a day ahead of it: `ActivityCalendarStreakCalculator` counts a streak
  that reached it as running.
- Days saved before stay as they are.
- The stopwatch saves through the same form.
- **Another program (API v1)** that sends no day gets today in the stored zone too (`SolveDate::dayOf()`, no zone: UTC - there is
  no device to ask), and the answer names it. A result with an event stays without a day: it may be of long ago.

Tests: `DatePickerScriptTest` (calendar and touch, five zones, clock change, wrong clock, a fault), `SolveDateTest`,
`PuzzleAddControllerTest`, `ActivityCalendarStreakCalculatorTest`.

## "Mark as solved", scanning many boxes, the activity calendar

- **The latest day "Mark as solved" and scanning many boxes take** is today in the stored zone (`SolveDate::latestDayOf()`).
  With no zone stored it is the latest day of the country's zones, without a country too the latest day that has begun anywhere
  (UTC+14). A far-east morning's own day used to be refused as "in the future". The year they offer first follows the same day.
- **The marked day of the activity calendar and its last month are the viewer's**, also on somebody else's calendar:
  `HomeFeedReader::zoneOf()` (the stored zone, else the main zone of the country, else UTC). A link to a month still ahead shows
  the viewer's own last month.
- **The hours of "Tracking rhythm" and the running streak are of the player the calendar is about**, whoever looks (2027-01-01): `GetPlayerTimezone`,
  their stored zone, else their country's main one. The hours and the month they are in come from `tracked_at`; until then they were UTC's.
  With neither known there is **no chart** (an hour in UTC says nothing to anybody) and the streak compares with UTC's day. The
  zone stays private: the page counts with it and never prints it.
- **The grid, the weekdays and the lists stay as stored**: `finished_at` is a day, never converted. Solved at 23:30 on 31 December in Toronto is
  31 December, a day of that year.

Tests: `SolveDateTest`, `MarkSelectedPuzzlesSolvedControllerTest`, `MultiscanTrayTest`, `ActivityCalendarControllerTest`,
`GetPlayerActivityCalendarTest`, `ActivityCalendarStreakCalculatorTest`.

## A clock time on a page, the month on the statistics

- **A clock time is of whoever reads it** (2027-01-01): the messages of a conversation with their days and "Today", "you saved it today at 14:05"
  on the result form, when a copy was saved in the review of duplicates. `ReadersClock`, in Twig `|date('H:i', readers_zone())`: the
  stored zone, else the country's main one, else `Europe/Prague`, what Twig prints without it. Until then it was Prague's for everybody.
- **A message that arrives live is rendered where its reader is not signed in** (a worker, or the other one's request): `MercureNotifier`
  hands the template the zone of the one who gets it (`reader_zone`).
- **The running month is of the player the page is about**, whoever looks: `PlayersToday` closes the statistics page (its opening month, the
  last one of the picker, "All time", "so far") and "My months". On the 1st Auckland's month had to wait for UTC's until 13:00.
  The result is a day written in UTC, to compare with `finished_at`, never with a moment.

Tests: `ReadersClockTest`, `GetPlayerMonthsTest`.

## How to use it in a feature

`tracked_at` and every other stored timestamp are UTC. Convert with the player's zone:

```php
$zone = new \DateTimeZone($profile->timezone ?? $countryMainZone ?? 'UTC');
$local = $trackedAt->setTimezone($zone);
```

Fall back to the main zone of the player's country (`TimezoneIdentifier::mainOf()`, as Home, the notifications and the
wizards do: New York for the USA; never the first of `ofCountry()`, which is `America/Adak`), then to UTC. Not
`CountryCode::defaultTimezone()` alone: it answers Prague for a country it does not name. Never guess from the request (the
server sees no zone), and never store a converted time. In SQL, `tracked_at AT TIME ZONE 'UTC' AT TIME ZONE :zone`
(the column is `timestamp without time zone` holding UTC);
for an hour of the day `TimezoneIdentifier::clockOf()`, null while nothing is known.

Translations: `player_timezone.*` in all 6 locales.
