# "Add to my calendar"

Somebody going to an event puts their rounds into their own calendar. A quiet button in "Taking part" of the event's and the edition's
page and on "Your registration". Not at an online event, not in a draft, not once their rounds are over, not on the waitlist.

## What they get

- **One file with their rounds** that are not over (`/en/my-calendar/{competitionId}.ics`, `OwnEventCalendarController`): name of the event
  and the round, start, end after the round's time limit, place, the page of the event, and in the text the time by the clock of the place
  with its zone, and their table where players see it on the site (`PersonsTableSql`, the reminders' rule).
- In no round, or no day of a round known: the event itself, as whole days that do not make them busy.
- What is not known is not made up: no start time = the whole day and "The time is not known yet"; no time limit = no end.
- Never the round's puzzle, a team's name or whom they play with. `GetOwnEventToPlan` does not read them.
- The names of rounds are the organiser's own words, also the ones we made (`docs/design-system/decisions/icons-colours-words.md` `rnme`).

## The button

| Where | What it does |
|---|---|
| iPhone, iPad saying so, the iPhone app | one tap opens the file, the phone offers to add it |
| Android, its app, computers (an iPad mostly says it is a Mac) | a list: Google Calendar for each round, and the file for every other calendar |

- **Google by link, one a round** (`GoogleCalendarLink`): Google takes no file in a browser without its import page, and knows no link for two
  entries. The link holds only what the file holds, and only a tap sends it.
- **In the apps** a WebView shows such a file as text. The route is in `NativePathConfiguration::DOWNLOAD_ROUTES`, so the installed versions
  open it in the phone's browser with a one-time ticket, without a new version. So the controller answers whole, never streamed.
- `inline`, not `attachment`: iPhones refuse some attached calendar files; a browser that cannot show one downloads it either way.

## The file (`CalendarFile`, RFC 5545)

- Times are UTC instants: right in every calendar without a description of the time zone, also when somebody lives in another one.
- **UID** is made of the round and the person: added again it is the same entry; two people of one household have one each. `SEQUENCE` is
  the minutes since 2026, so a file made later is the newer one. Whether a calendar then changes the entry it has is up to the calendar.
- Everything typed is escaped, line breaks in names and places too, so nobody can add an entry or an alarm of their own
  (`CalendarFileTest::testNastyInput()`). Lines are folded at 75 octets, never inside a letter.
- `no-store, private`, `noindex`; only for whoever is signed in, only their own.
- Without an alarm: the calendars have their own, and the site reminds them ([event-reminders.md](event-reminders.md)).

## Not built: an address to subscribe to

A calendar that keeps itself up to date needs an address that works without signing in. That is a secret: a row per person to renew and
revoke, a page to do it on, a place in what the logs leave out, and an answer to what happens when somebody sends it to a friend. Calendars
also look again when they like, Google about once a day, so it would not bring a change of this morning. The entry says where to look.

Cost: one statement, only for somebody going to an event that is not online and not over.

Tests: `CalendarFileTest`, `OwnEventCalendarControllerTest`.
