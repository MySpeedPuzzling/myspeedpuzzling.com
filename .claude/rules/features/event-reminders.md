---
paths:
  - "src/**/*EventReminder*"
  - "src/**/*EventChange*"
  - "src/**/*EventAsTold*"
  - "src/**/*EventAsKnown*"
  - "src/**/*RoundAsKnown*"
  - "src/**/*OfPeopleNow*"
  - "src/**/*OfPersonNow*"
  - "src/**/SendReminders*"
  - "docs/features/event-reminders.md"
  - "docs/features/event-changed.md"
---

# Reminders of events, and "something changed"

Docs: `docs/features/event-reminders.md`, `docs/features/event-changed.md` - read before changing what is told.

- Same people for both: going (`CompetitionParticipantGoing`), publicly visible, online events not before
  `GetDueEventReminders::ONLINE_EVENTS_FROM`. A table only where players see it on the site (`PersonsTableSql`, the one rule).
- Words are made when the line is shown (`EventReminderWords`, `EventChangeWords`); never the puzzle, never a name.
- **"Something changed" compares** the event as people read it (`GetEventsOfPeopleNow`) with what each was last told (`event_as_told`): a new
  way to edit needs nothing for it. Something new to tell about = a field of `EventAsKnown` / `RoundAsKnown`, a rule in
  `EventChangesToTell`, words, and its columns in `OwnEventChanges::FIELDS` (whoever changes it is not told).
- `known` NULL = what is there at the next look is known; the first look at anything tells nobody.
- One bell row per person and event, reopened by the next change; a new notification type of a participant goes into
  the type lists of `GetNotifications` (find `EventTomorrow` there) and into `PushOnNotificationCreated`.
