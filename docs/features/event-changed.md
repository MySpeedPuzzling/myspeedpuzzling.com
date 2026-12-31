# "Something changed" at an event

Somebody who is going to an event and was told (or saw at their registration) when and where it is hears of it when that changes:
one line in the bell and a push, with the switch "Your event is tomorrow, or something changed" (`PushCategory::EventTomorrow`,
Android's channel of `events`). The other half of [event-reminders.md](event-reminders.md): the same people, the same table rule, the
same visibility and the same first day for online events.

> Puzzle Cup: Round 1 now starts at 10:30. New place: Sports hall, Olomouc

`NotificationType::EventChanged`, sent by `TellEventChanges` in `myspeedpuzzling:send-reminders` (every five minutes, lily), after
the reminders and as the last one there.

## How a change is noticed

**By comparing what is there with what the person was last told** (`event_as_told`, one row per person and event), not by events of
the entities. The start, the zone, the place and the date are plain public properties; some writes are SQL; and what a person reads as
"their table" comes out of six columns of four tables (their number, the team's, the names of the tables, the two switches), changed by the
management pages, the API v1, the internal API, the sheet and the seating. An event per edit path would miss the next path somebody adds.
The comparison reads what the person reads (`GetEventsOfPeopleNow`), so it cannot: the clock on the wall, the table's name.

It also gives the rest for free: many edits are one difference, and a change taken back is none.

What the comparison cannot know is **who** changed it. `OwnEventChanges` (a Doctrine listener) sees the signed-in person of a flush and
has them take the event as it is now for known. A change it does not see is told to everybody: too much, never too little.

## What is news (`EventChangesToTell`)

| | told | not told, taken as known at once |
|---|---|---|
| Start of one of their rounds | another day, or another time by 5 minutes or more | not known before, not known any more, already over, the round's stopwatch is set (the clock in the hall says it) |
| The event's day | for somebody in no round | for everybody else: their rounds say it |
| Place | another one | the same written more or less exactly ("Hall 3, Brno" for "Brno"), none any more; online events |
| Their table | from 36 hours before the round on, where players see it on the site | earlier; their first table (the reminders say it) |

- **30 days** (`NEAR`): by then people have arranged travel, a day off and somebody for the children; earlier, organisers still draft and
  the reminder of the day before is enough. Either end counts: an event put off by months, or brought from summer to next week, is told.
- **A table 36 hours**: nobody learns it weeks ahead and organisers seat people anew until the day. From the reminder of the day before
  on, which named it, a new one is news.
- What is not known any more keeps the old value: numbers that go and come again while seating are compared at the end.
- The clock on the wall is compared, not the instant: a corrected time zone that leaves "10:00" is no news. An online event, whose people
  sit in many zones, is compared in UTC and told without a clock ("Round 1 has a new time").
- Another round for somebody (added, given back, moved to another heat) is no change of a round. **Cancelled**: the site has no such state
  of an event; one taken back into a draft or rejected disappears with its lines, and nothing is told.
- Whatever changes while the event is not public tells nobody, also after it is public again.

## When

- Once it has been **quiet for 15 minutes**; 5 when what changed is within three hours; at once within 20 minutes. Every further change
  begins the wait anew.
- Not between 21:00 and 8:00 by the clock of the event, unless it is about the next twelve hours.
- A round a reminder has just named (its time and table) is not told again.

## When something is wrong

- It comes last in `myspeedpuzzling:send-reminders`: whatever happens here keeps neither the reminders nor "Still running" back.
- Data of one person or one event that cannot be read or compared leaves out only them, as they were; one warning with the exception
  names the events, each at most once a day.
- A failure while **writing** stops the run as a whole and nothing of it stays: PostgreSQL refuses everything after a failed statement, and
  what is half written would be told twice or never. The next run does it again.

## What it says (`EventChangeWords`)

- Stored is only **that** the start, the place or the table changed. What it is now is read when the line is shown, so an unopened line
  never says a time that is not true any more. A round that is gone since: "Something changed. The event's page says how it is now".
- One line per person and event: the next change moves it up, new again, with a push of its own. A line nobody opened goes on saying what
  it said before, too.
- At most three sentences, so that it fits a lock screen; the third is then "There is more new on the event's page".
- Never the puzzle, never a name. A tap opens the event's page.
- An unopened line stops being news a day after the event.

Tests: `EventChangedTest`.
