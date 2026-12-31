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
- `myspeedpuzzling:send-reminders` runs every five minutes (lily). It looks for a **window**, so a run that did not happen
  is made good by the next one, and nobody is told twice (`GetDueEventReminders`). A round moved to later is told again.
- One reminder per player and event, also when the list holds them twice.
- **Online events not before 1 March 2027** (`GetDueEventReminders::ONLINE_EVENTS_FROM`): the phone of their people is their
  camera, and nothing new may reach it during the events of January and February.
- Somebody who joins later than the window hears nothing: they have just read when it starts.

## What it says

- Day, time and table are read **when the line is shown** (`GetEventReminderFacts`), so a round that moved is told right.
- The clock is the one of the event. An **online** event is told without a time: its people sit in many zones.
- A table only where players see it on the site too: the event's competitor pages are on, and the round's table numbers are not
  switched off. Else the numbers are the organiser's own plan. Never the puzzle, never a partner's name.
- A tap opens the event's page. Never the personal link of an online round: a push is seen by others.

## Afterwards

An unopened reminder is marked read two hours (round) or a day and a half (event) after it was written, so that it does not
count as news. A push waits for a phone without a signal 15 minutes (round) or six hours (event), not the usual hour.

What changes after they were told: [event-changed.md](event-changed.md).

Tests: `EventRemindersTest`.

**With the card on the lock screen** (apps 1.6.0, `mobile-apps/push-notifications.md` "The card of a round"): "Your round starts soon" reaches an
iPhone that can start cards with the card, in the same words (`EventReminderWords::ofRound()`), and not a second time as a push. The line in the bell is the same.
