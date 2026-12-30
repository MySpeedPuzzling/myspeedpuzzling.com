# Reminders of rounds and events

Two lines in the bell, each with a push and a switch of its own (on by default):

| | when | says |
|---|---|---|
| `RoundStartsSoon` | 12-17 minutes before the reader's round | "Puzzle Cup: Round 1 starts at 10:00. Your table: A 14" |
| `EventTomorrow` | the day before their first round, 15:00-21:00 by the clock of the event | "Get ready for Puzzle Cup: Saturday 24 October at 10:00. Your table: A 14" |

## Who and when

- Players linked to a participant who **is going** (`CompetitionParticipantGoing`: not removed, not on the waitlist) at a
  **publicly visible** event; for a round, entered in it.
- A round's start is its stopwatch's when one is counting down, else the schedule - only when its day **and** time are known.
- The event's day is the day of the person's own first round; of the first round of the event, or its date, when they are in
  no round. Entered only in rounds whose day is not known: nothing.
- `myspeedpuzzling:send-event-reminders` runs every five minutes (lily). It looks for a **window**, so a run that did not happen
  is made good by the next one, and nobody is told twice (`GetDueEventReminders`). A round moved to later is told again.
- Somebody who joins later than the window hears nothing: they have just read when it starts.

## What it says

- Day, time and table are read **when the line is shown** (`GetEventReminderFacts`), so a round that moved is told right.
- The clock is the one of the event. An **online** event is told without a time: its people sit in many zones.
- No table when the round's table numbers are switched off. Never the puzzle, never a partner's name.
- A tap opens the event's page. Never the personal link of an online round: a push is seen by others.

## Afterwards

An unopened reminder is marked read two hours (round) or a day and a half (event) after it was written, so that it does not
count as news. A push waits for a phone without a signal 15 minutes (round) or six hours (event), not the usual hour.

Tests: `EventRemindersTest`.
