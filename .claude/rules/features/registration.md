---
paths:
  - "src/**/*Registration*"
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
  - "templates/**/*registration*round*"
  - "templates/**/*_event_registration*"
  - "templates/**/*competition_registration*"
  - "templates/round_registrations.html.twig"
  - "templates/guest_registration/**"
  - "templates/registration_questions/**"
  - "templates/emails/guest_registration*"
  - "src/**/EventSpot*.php"
  - "templates/registrations_by_round.html.twig"
  - "assets/participants_sheet/registration_actions.js"
  - "assets/participants_sheet/registration_answers.js"
  - "assets/participants_sheet/round/put_together*.js"
  - "assets/controllers/round_choice_controller.js"
  - "assets/controllers/round_places_controller.js"
  - "assets/styles/_registration-rounds.scss"
  - "docs/features/competitions-management/registration.md"
  - "src/Services/Calendar/**"
  - "src/**/*OwnEventCalendar*"
  - "src/**/*OwnEventToPlan*"
  - "templates/event_parts/_add_to_calendar.html.twig"
  - "docs/features/event-calendar.md"
  - "src/**/*RoundCard*"
  - "src/**/RoundStopwatchChanged.php"
  - "src/**/*WholeTeam*"
  - "src/**/*TeamPlace*"
  - "templates/whole_team/**"
  - "templates/_whole_team_fields.html.twig"
  - "assets/controllers/whole_team_end_controller.js"
  - "assets/participants_sheet/whole_team*.js"
  - "templates/event_manage/_round_teams.html.twig"
  - "templates/event_manage/_check_in_team.html.twig"
---

# Registration of an event

Design and as-built: `docs/features/competitions-management/registration.md`. Opt-in per event; MySpeedPuzzling never
processes payments. Every write runs under `CompetitionParticipantsLock` (`SerializedByLockMessagesTest`).

## Reminders of events, and "something changed"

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

## The card of a round on the apps' lock screen

Docs: `docs/features/mobile-apps/lock-screen.md` "A round" (what it says), `push-notifications.md` "The card of a round" (how it gets there).

- **It names nobody and no puzzle.** `GetRoundCard::people()` is the one gate, asked again for every delivery; a new rule goes there. All words:
  `Services\LiveCard\RoundCards`, the page's card and the pushes' alike.
- The organiser's request queues one `LookAtRoundCard`, whatever the size of the hall. Never a message per person in a handler of a round. A change
  of the round's stopwatch goes through `CompetitionRound`'s methods, which record `RoundStopwatchChanged`; anything else is found within a minute.
- "Your round starts soon" is one alert: an iPhone that can start cards gets it with the card, the ordinary push only when that failed.
- Off until `LIVE_CARD_PUSHES=1`. `RoundCardsTest`, `RoundCardClockTest`, `RoundCardPageTest`.

## "People choose their rounds" (`competition.registration_by_round`, off by default)

- **A place in a round is a `competition_participant_round` row, a wait for one never is**: it lives in
  `competition_round_registration`. Everything that reads entries (results, referees, displays, standings, leagues, public
  lists) therefore never sees somebody waiting. Never write an entry for a waiting person, never read the waits outside the
  registration's own pages.
- Who has a place, who waits and who owes what is read through `GetRegistrationRounds` (rounds, counts) and
  `GetRoundRegistrations` (people, as `PersonsRounds`) - never from the table yourself. The entry decides about the place; the
  row keeps independent facts (`registered_at`, `waiting_since`, `paid_at`, `checked_in_at`), none overwrites another. A wait
  rests under a place got another way than by "Give a spot".
- All changes go through `RoundRegistrations`: `plan()` checks everything and changes nothing, `apply()` / `enter()` write.
  Refusals are `RoundRegistrationRefused` with a `RoundRegistrationRefusal`.
- Places count people, also in pairs and teams. A free place belongs to those waiting (`taken + waiting >= places` = full for
  the next one); only the organiser gives it, also above the limit.
- The event-level messages (promote, check in, undo) refuse such an event; paid at the event's level means every round held.
- A submission is an add list and a give-back list, never "the whole list".
- New code that puts people into rounds through it sends `SignalOnlineEventPeopleChanged` (`OnlineRoundEntrantsSignalTest`).
- **Code that makes a round entry calls `RoundRegistrations::entriesMade()`, code that removes one `entriesRemoved()`**, once
  with everything the change makes or removes (`RoundEntryMakersTest`); both at once: `entriesChanged()`.
- **What always holds** (doc section of that name, `RoundRegistrationSequencesTest` plays random orders of the real messages -
  add a new way in or out to its steps): one person never has two places or a place and a wait for one round, on however many
  rows; a payment goes only by an explicit yes that names it or an organiser's action on exactly it; a wait never disappears without the person
  or a named action; nobody new passes the people waiting; a refused step changes nothing.
- **Payments** (doc section of that name): `paid_at` stays on the round it was noted for whatever happens to the place, and is
  never moved nor said of the event (participant `paid`) while the choice is on. Which place a payment pays for is worked out
  only in `RoundPayments`. A yes is to payment ids (`releasedPayments`), never a bare flag. "Has paid" while the choice may be on
  or off: `GetOwnPaidRegistration`. The switch moves no payment (`takeOverFromEvent()` / `handBackToEvent()`); a deleted round's
  payments stay with `round_id` NULL.
- Somebody who goes on with another row takes their own choices along (`moveOwnChoices()`) or gives them back
  (`releaseOwnChoices()`) in the same handler.
- The page's rules live in `round_choice_controller.js` (`RoundChoiceScriptTest`): the place filter never hides a ticked round
  or one being given back, the bar says what the button does ("Not saved yet: …" once registered) and holds the question about a paid round; leaving after a tick of their own asks (`_leave_question.html.twig`), ticks from an e-mail's link are no change, a first choice asks nothing. Words on these pages:
  "places", never "spots".

## One person registers the whole pair or team (`competition_round.registers_whole_teams`, off by default)

- Doc section of that name. The round's limit then counts teams, the event's limit people with the seats nobody sits on yet: take
  every count from `CompetitionRegistrationCounts` / `RegistrationRound` / `TeamPlaces`, never `COUNT(*)` of entries.
- `TeamRegistrations` alone writes `competition_team_registration`, called only by `RoundRegistrations`. **Whoever deletes a
  `CompetitionTeam` tells `RoundRegistrations` first** (`WholeTeamDeletersTest`), else the team's payment goes with it.
- The names of a waiting team are on its registration only, shown to nobody but the organisers and the captain.
- A payment of a team is `RoundPayment::$isOfTeam`; everybody in it "has paid". The setting changes only through `WholeTeamRounds`.
- A new way in or out joins the steps of `WholeTeamSequencesTest` too.
- **Whose link a captain sees**: only of a person with a `competition_team_place` row of this registration, and only until an account took the
  place (`GetOwnWholeTeams::linkOf()`, `WholeTeams::writtenDown()`). Never by name, never on the card itself - one link, in its own window.
- Every step of the people asks `WholeTeams` first and is a window of `WholeTeamWindow` (`WholeTeamStep`). The opened link changes nothing by GET.
- **The organiser's pages branch once** on `registersWholeTeams` into partials of their own; no other event gets a word, a key or a
  pixel of it. A number of places never becomes "no limit" by itself (`WholeTeamPlaces`). Lines of teams: `WholeTeamLine`.
- The sheet asks before a change touches a registered team (`whole_teams.js`), by the server's own rules: change `findCaptain()` and
  `nextCaptain()` together (`WholeTeamOrganiserControllerTest`).
- Teammates read who pays, never how or how much. A picked name says "Asked in their bell" whether they were told or not.

## "Allow registration without an account" (`competition.registration_without_account`, off by default)

- A request lives in `guest_registration`, outside `competition_participant`: nothing of the event reads it before the e-mailed
  link is confirmed (24 hours) - **an unconfirmed one holds no place and no wait**. `ConfirmGuestRegistration` makes a
  `self_joined` participant without a player; from then on every rule of a person's own row holds (`RoundRegistrations`,
  payments named in `releasedPayments`, the guests of `RoundRegistrationSequencesTest`). Removed by the organiser they may
  register anew; the removed row, with its payment, stays the organiser's record - as with a player.
- **The answer to the form is the same for every address** - new, registered, over the limit of people or of e-mails a day, suppressed. The
  limit per address is therefore counted in the handler, after what was typed is checked, and silent. Never add a text, a status or a flash that depends on what the address has here; it is said only by e-mail to that address.
- Before the confirmation an e-mail never repeats what was typed (`GuestRegistrationMailer`). The site writes to
  `guest_registration.email` only, never to `competition_participant.email` (the organiser may change that one).
- "Check your e-mail" lives in a cache pool for 24 hours (`GuestRegistrationMemo`: per event, gone once confirmed, started anew or signed in) - **never
  put what a guest typed into the session**, it holds only a random key;
  "Send it again" skips only the bot check, never a limit. All mistakes of the form are said at once (`GuestRegistrationChecks::mistakes()`).
- The link changes rounds (`ChangeGuestRegistration`) and name + country (`RenameGuestRegistration`) by two messages - never
  validate the name on a change of rounds, the organiser may have written it; a rename changes only what differs from what the page showed. The last round given back ends the registration
  only with `mayEnd`.
- Opening the link changes nothing; its page is private like a claim link (headers, `PrivateAddress`, `OnlineTokenRedactor`).
  The database holds only the hash of its token: `GuestRegistrationLinks` makes the link again for every e-mail, and the copies
  of e-mails in `email_audit_log` (90 days, address included) have the tokens of all personal links masked. **Never promise an
  address is deleted everywhere**: texts say "from the registration", the privacy policy names the 90 days.
- Whoever ends the registration themselves - by the link, or later by the account - leaves no address behind
  (`GuestRegistrationAddress::forget()`); removed by the organiser it stays for the link's page until the address clean-up.
- Connecting to an account: only the claim link, or the organiser. A verified account address is an offer, a name is a request -
  at the venue's door too (`VenueAccountMatches`: a guest's row is a host's decision). The competition page (`/compete/<token>`, handed
  out by name at the door) never connects a guest's row and never shows the claim or registration link (`holdsForAGuest()`). Unlinked by the organiser, the row gets a new claim token.
- Offered only at an event with a date: `erase-participant-emails` deletes the addresses 60 days after its last day; an event that lost
  its date keeps them 12 months from the confirmation, or 60 days after its last round if that is later (`GetGuestRegistrationsWithoutEventDate`).
- `myspeedpuzzling:prune-guest-registrations` (hourly) deletes what nobody confirmed, 15 minutes after the link died; the switch is not for use without it.

## "Who gets my data?" (`registration_privacy_text`, `registration_privacy_tick`)

- `_registration_privacy.html.twig` says who gets the data and for how long: always without an account, with one only where the organiser
  has a text. **Its sentences and section 21 of the privacy policy must stay true** - a new field, reader or period changes both
  (and `PrivacyPolicyController::UPDATED_ON`). Nothing legal is promised in our own words.
- What the organiser asks (`RegistrationQuestions`) is answered at a new registration only (`EventRegistration::isFirstTime()`), checked on the page
  and in the handler (`RegistrationAnswersMissing`), and forgotten by `CompetitionParticipant::forgetRegistrationAnswers()`: put a new
  answer there too.
- **Phone number** (`registration_phone_question`, off for every event): only the person and the organisers' sheet and export may show it.
  A new reader goes into `RegistrationPhoneCoverageTest` with its reason; a place that keeps copies of changes must not keep the number
  (`SheetChange::forReceipt()`). The sheet and its state stay exactly as they were at an event that neither asks nor has one.
- **"Your registration"** (`my_registration`; doc "Own questions"): the card, "Your events" and the e-mails lead there at every event that manages
  registration - one condition, `RegistrationPageIsLinked` (an online event without own questions not before March 2027). What somebody can do with their
  registration is one template for the card and the page (`_registration_actions.html.twig`); the page closes what has begun and says so. Cancelling gives back only what is ahead: a round that
  began and the registration stay (`RoundRegistrations::keepWhatBegan()`, a guest's link too). One's own
  pair or team is shown whole, also with somebody they blocked (`GetPersonsTeams`), by the event's public names; the personal link shows it too.
  Whoever gives their own place in a pair or team back is told of in the others' bell (`TeammateLeftNotifications`, asked before the entries go; across a block "Somebody"): a new way to leave calls it.
- **Own questions** (doc "Own questions"; `registration_has_own_questions`; the organiser's pages, `Controller/RegistrationQuestions`; "Pair or team" has its own page, a question per round): all limits are constants
  of `RegistrationQuestion` and hold on the server; `RegistrationOwnQuestions` says who is asked and keeps the answers. "No answer" is no row, a row without
  content is "not known yet" (`RegistrationOwnAnswer`: `isEmpty()` = no row, `isOpen()` = either of the two): a reader tells the three states apart.
  "Pair or team" never has to be answered, a question whose rounds are gone asks nobody. Only the person and the organisers may see an answer:
  a new reader goes into `RegistrationAnswersCoverageTest` with its reason. A named person's account is never kept across a block, and the page never says so: the suggestions still offer them, leaving them out would tell (the doc). A new way to change a person's row takes them along
  (`CompetitionParticipant::takeOwnAnswersOf()`). Names people gave stay with the writer and the organisers (`NamedPuzzlersCanaryTest`); only
  whoever is picked for a pair or team reads one line in the bell and "This is not me" on "Your registration" (doc "Named as a teammate"). A new way to a place needs nothing for it: `RegistrationPlacesChanged` is recorded by
  the rows - a bulk SQL write of places or answers would have to dispatch it. In a pair or team already = nothing is asked; its name is
  changed on the team itself, by anybody in it, until the round begins or it has a result (`renameTeam()`).
  **Whom they want on a free place** (`CompetitionTeamWish`, doc "Asked for on a free place") is a wish the organisers answer in the sheet. Its name is for whoever asked and the organisers: a refusal
  that depends on somebody else's wish must be the same for every name. Whether it still waits is worked out when it is read (`TeammateWishWaits`), never stored.
  **"Put 4 pairs together"** (`round/put_together.js`, doc "Put together") is the sheet's own changes after a window that lists them: it only ever adds, and nothing is chosen for the organiser where one side alone said it.
  A named person is matched to a row on the server, never a private or hidden player's. Whoever is in a pair or team is not asked any more: `answerNow()` in the browser and `inTeams()` on the server say the same.
  **"3 changed answers"** (doc "Changed since you last looked") says that somebody changed an answer, never what it said: a new way for the person to change one calls
  `CompetitionParticipant::hasChangedAnswerTo()`. Each organiser's look is a visit of its own (`RegistrationLookTimes`), so looking never empties the list while it is read.
  **"Ask 6 people by e-mail"** (doc "Asking by e-mail"): who still owes an answer and may be written to is decided by `AnswerReminders` alone, for the window, the button and the queue. The organisers never
  learn why somebody cannot be asked: no reason in the sheet's JSON, and an address that takes no mail counts as asked. A new state of an answer decides in `openOf()` whether it is open.
  Every form shows them by `RegistrationQuestionForm` + `_registration_questions.html.twig` and catches `RegistrationAnswersMissing` with
  `messages()` (its `refusals` alone leave the own questions out). A field always sends `own[<id>][asked]`. A refused form, an expired token
  too, answers 422 with everything typed. What the page and the handler ask is one rule, `RegistrationQuestion::isAsked()`.
  The organisers read them through `RegistrationAnswersForOrganisers` only (sheet, export): four cases, the three states and "not about this person"
  (`RegistrationAnswersOfEvent::of()`). What it adds to the sheet's state or version stays away at an event without questions.
  They correct them by the sheet's change `answer` (`SheetAnswerValue` and its twin `answer_values.js`: change both): `RegistrationQuestion::read()` decides
  as on the person's page, a new kind of question says how it is edited in `ParticipantsSheetQuestion`, and no receipt, log or message keeps the answer.
- **Taking over another name of the event** (`participant-linking.md` "Rounds when somebody takes over another name"): rounds ahead are given
  back, the place in a begun round goes along as the same entry (`RoundsGoingAlong`), a recorded result never moves. Which round is which says
  only `GetRoundsUnderAnotherName`; a new way to take over a name shows `Component\RoundsGivenBack` in its form and passes `ToldRounds` on.
- A new form that registers somebody: its path into `RegistrationSentryScrubber`, its message into `GenericObjectSerializer`.

## "Add to my calendar"

Doc: `docs/features/event-calendar.md`.

- `OwnEventCalendars` decides what stands there (rounds not over, else the whole event); `CalendarFile` writes it, `GoogleCalendarLink`
  is the same for Google. Something new goes into `CalendarEntry::$lines`, so both have it.
- Never the puzzle, a team's name or a partner; the table by `PersonsTableSql`. Not at online events, whose pages do not change.
- Every value goes through `CalendarFile::text()`. The answer is whole (`Response`), private and `no-store`: the apps open it by a ticket.
