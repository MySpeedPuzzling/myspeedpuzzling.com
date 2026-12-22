---
paths:
  - "src/**/*Registration*"
  - "templates/**/*registration*round*"
  - "templates/**/*_event_registration*"
  - "templates/**/*competition_registration*"
  - "templates/round_registrations.html.twig"
  - "templates/registrations_by_round.html.twig"
  - "assets/participants_sheet/registration_actions.js"
  - "assets/controllers/round_choice_controller.js"
  - "assets/controllers/round_places_controller.js"
  - "assets/styles/_registration-rounds.scss"
  - "docs/features/competitions-management/registration.md"
---

# Registration of an event

Design and as-built: `docs/features/competitions-management/registration.md`. Opt-in per event; MySpeedPuzzling never
processes payments. Every write runs under `CompetitionParticipantsLock` (`SerializedByLockMessagesTest`).

## "People choose their rounds" (`competition.registration_by_round`, off by default)

- **A place in a round is a `competition_participant_round` row, a wait for one never is**: it lives in
  `competition_round_registration`. Everything that reads entries (results, referees, displays, standings, leagues, public
  lists) therefore never sees somebody waiting. Never write an entry for a waiting person, never read the waits outside the
  registration's own pages.
- Who has a place and who waits: `RoundRegistrationState` (PHP and SQL), read through `GetRegistrationRounds` (rounds, counts)
  and `GetRoundRegistrations` (people). The entry decides; a status without an entry is a wait or history.
- All changes go through `RoundRegistrations`: `plan()` checks everything and changes nothing, `apply()` / `enter()` write.
  Refusals are `RoundRegistrationRefused` with a `RoundRegistrationRefusal`.
- Places count people, also in pairs and teams. A free place belongs to those waiting (`taken + waiting >= places` = full for
  the next one); only the organiser gives it, also above the limit.
- The event-level messages (promote, check in, undo) refuse such an event; paid at the event's level means every round held.
- A submission is an add list and a give-back list, never "the whole list".
- New code that puts people into rounds through it sends `SignalOnlineEventPeopleChanged` (`OnlineRoundEntrantsSignalTest`).
- **Code that makes a round entry calls `RoundRegistrations::entriesMade()`** right after (`RoundEntryMakersTest`): it ends the
  wait, makes the person going, brings their division and an earlier payment along.
- A noted payment is never lost silently: switching the choice on/off carries it (`takeOverFromEvent()` / `handBackToEvent()`),
  deleting a round names whose payment goes, "their own paid registration" is `GetOwnPaidRegistration` everywhere.
