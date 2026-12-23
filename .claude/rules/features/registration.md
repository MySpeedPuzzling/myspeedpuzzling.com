---
paths:
  - "src/**/*Registration*"
  - "templates/**/*registration*round*"
  - "templates/**/*_event_registration*"
  - "templates/**/*competition_registration*"
  - "templates/round_registrations.html.twig"
  - "templates/guest_registration/**"
  - "templates/emails/guest_registration*"
  - "src/**/EventSpot*.php"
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
- **Code that makes a round entry calls `RoundRegistrations::entriesMade()`** right after, all of a person's at once
  (`RoundEntryMakersTest`): it ends the wait, makes the person going, brings their division and an earlier payment along. The
  sheet, which also removes entries, calls `entriesChanged()`.
- **What always holds** (doc section of that name, `RoundRegistrationSequencesTest` plays random orders of the real messages -
  add a new way in or out to its steps): one person never has two places or a place and a wait for one round, on however many
  rows; a "paid" goes only by an explicit yes or an organiser's action on exactly it; a wait never disappears without the person
  or a named action; nobody new passes the people waiting; a refused step changes nothing.
- **One rule for payments: a payment belongs to a round; while there is none it waits at the event (participant Paid) and goes
  to the next round.** So "has paid" always asks both: `GetOwnPaidRegistration`, `EventRegistration::hasPaid()`. A switch only
  ever adds (`takeOverFromEvent()` / `handBackToEvent()`), deleting a round names whose payment goes.
- Somebody who goes on with another row takes their own choices along (`moveOwnChoices()`) or gives them back
  (`releaseOwnChoices()`) in the same handler.
- The page's rules live in `round_choice_controller.js` (`RoundChoiceScriptTest`): the place filter never hides a ticked round
  or one being given back, the bar says what the button does and holds the question about a paid round. Words on these pages:
  "places", never "spots".

## "Allow registration without an account" (`competition.registration_without_account`, off by default)

- A request lives in `guest_registration`, outside `competition_participant`: nothing of the event reads it before the e-mailed
  link is confirmed (24 hours). `ConfirmGuestRegistration` makes a `self_joined` participant without a player.
- **The answer to the form is the same for every address** - new, registered, over a limit of people, suppressed. Never add a
  text, a status or a flash that depends on what the address has here; it is said only by e-mail to that address.
- Before the confirmation an e-mail never repeats what was typed (`GuestRegistrationMailer`). The site writes to
  `guest_registration.email` only, never to `competition_participant.email` (the organiser may change that one).
- Opening the link changes nothing; its page is private like a claim link (headers, `PrivateAddress`, `OnlineTokenRedactor`).
- Connecting to an account: only the claim link, or the organiser. A verified account address is an offer, a name is a request.
- Offered only at an event with a date: `erase-participant-emails` deletes the addresses 60 days after its last day.
- `myspeedpuzzling:prune-guest-registrations` (hourly) deletes what nobody confirmed; the switch is not for use without it.
