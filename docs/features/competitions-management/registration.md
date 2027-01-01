# Managed Registration

> **Status: implemented** (port of PR #136, 2026-10). The source of truth is the code; this document says why it is the
> way it is.

Without it, registration is external: `Competition.registrationLink` is a button and "I'm going" is an unlimited,
informal RSVP. Managed registration lets an organiser cap the participants, track who paid, run a waitlist and check
people in on the day - for a standalone event or one edition of a series (an edition is a `Competition`, settings are
per edition).

**Opt-in, per event.** Nothing changes for an event until its organiser switches management on: same page, same
"I'm going", same statements (pinned by `CompetitionRegistrationControllerTest`). **MySpeedPuzzling never processes
payments** - permanently: no Stripe for events, no payouts, no refunds. It only records the organiser's "paid".

## Settings - their own page and message

`manage_competition_registration` (`/en/manage-event-registration/{id}`, maintainers only via `CompetitionEditVoter`,
`noindex`), linked from the event edit page (button row) and from the participants spreadsheet's Tools menu while managed. Message
`ChangeCompetitionRegistrationSettings` - deliberately **not** part of `EditCompetition`: the edit form, the edition form,
convert-to-series and the internal API PATCH (`UpdateCompetitionController`) dispatch `EditCompetition` and must never
switch management off or wipe the settings.

| Field (`competition`) | Notes |
|---|---|
| `registration_managed` | the switch; `false` = everything as before |
| `capacity` | null = no limit; 1-100 000 |
| `registration_opens_at`, `registration_closes_at` | instants (UTC), both optional, closes after opens. **Without a closing time registration closes at the end of the event's last day** (`date_to`, else `date_from`) in the zone below (`RegistrationAvailability::eventEndsAt()`, `Competition::endsAt()`) - a past event never offers "Register" and never sends payment instructions; an event without dates stays open until the organiser closes it |
| `registration_timezone` | the zone the window was typed in - typed like a round's start (`RoundTimezone::toInstant()`, a time skipped or repeated by daylight saving is refused), pre-selected from the event's rounds, else its/its series' country; the page shows the window again as typed, the event page with `zoned_datetime()`. Unset (made managed some other way): the event's, else its series' country zone - the card, the export and `Competition::registrationZone()` read it alike |
| `entry_fee_text` | free text, public, ≤ 255 |
| `payment_instructions` | free text, ≤ 2000, shown only to registered players and in their e-mail |
| `registration_privacy_text`, `registration_privacy_tick` | the organiser's own words about the data or a link to them (≤ 5000), and whether people tick that they have read them ("Who gets my data?" below) |
| `registration_phone_question` | `off` (default) / `optional` / `required`: whether a registration asks for a phone number ("Phone number" below) |

The page says before saving: how many people already said "I'm going" (they hold a spot when management goes on), and
how many are on the waitlist (they become going when it goes off - see below). The external `registrationLink` is
**never changed**: while managed, the read models hide it (`CompetitionEvent`, series edition cards - event page button,
JSON-LD `offers`, events list, API v1), switching off brings it back.

## Participant rows

`competition_participant` gains `registration_status` (`reserved`/`paid`/`waitlisted`, NULL = none), `registered_at`,
`paid_at`, `checked_in_at`, `organizer_note` (≤ 255, maintainers only). Cancelling is not a status - it is the existing
soft delete (self-joined rows) or disconnect (the organiser's rows), exactly as "Leave" works today.

**A row without a status holds a spot** (it reads as reserved): rows of the organiser's list, imports, and every
"I'm going" made before management went on. No backfill is written.

## One "is going" rule

`CompetitionParticipantGoing::sql($alias)` = not deleted **and not waitlisted**. Every reader of "who is going" embeds it:
`GetEventAttendance`, `GetCompetitionParticipants` (public list - the waitlist is not listed, its size is on the card),
`GetMarketplaceEvents::sqlPlayerGoing()` (marketplace F1/F2, "bringing"), `GetEventsWithSellersGoing`,
`GetCompetitionSeries` (edition counts), `GetPlayersDirectory`, `GetSuggestedPlayers`, `CountCompetitionRegistrations`.
Events without management have no status on any row, so for them the rule is "not deleted" - as before. Switching
management **off** promotes the waitlist (`ChangeCompetitionRegistrationSettingsHandler`) - the removed rows of people who
left the waitlist too (`waitlistOf(includeDeleted: true)`), since joining again restores a removed row - and e-mails the
people still waiting the "a spot opened up" e-mail the waitlist e-mail promised (without payment details: the event no
longer manages registration). So a waitlisted row never outlives management and nobody is left invisible. Belt and
braces: a waitlisted row that comes back on an event without management (joining again, the organiser's restore) is made
going (`CompetitionParticipant::leaveWaitlistOfUnmanagedEvent()`). Statuses, payments and check-ins stay on the rows.

Organiser tooling (`GetCompetitionParticipantsForManagement`, `GetRoundTeams`), the import fingerprint and the
connections of the join flow (`getPlayerConnections`, `isPlayerSelfJoined`) read every row on purpose.

## Registering

`JoinCompetition` (one message for "I'm going" and registration, `SerializedByLock` - see Concurrency):

- **Picking your name from the organiser's list** (`participantId`) is not a new spot: always allowed (window,
  capacity and visibility do not apply - the organiser holds that spot), the row keeps its status, no e-mail. So people
  on the list can connect - and later add their official results to their profile - long after registration closed.
  **Trade-off (review 2, A-F10, deliberately unchanged):** this is main's join rule, so on a full or closed managed event
  anybody signed in can pick any unconnected name of the list and is connected to that row - including its reserved or
  paid spot; the real person then gets "this name is connected to another account". It stays because organisers' lists
  (imports, invitations) must stay connectable after registration closed, and the name auto-match only pre-selects. The
  organiser corrects a wrong pick in the participants spreadsheet: unlink the MSP profile in the person's row (or link
  the right one) - the impostor is disconnected (their own registration, if any, was cancelled by the pick and stays cancelled),
  and the right person can pick the name again. Follow-up ideas (notify maintainers, require the profile name to match on
  managed events) are in docs/TODO.md.
- **A new spot** (joining yourself, again after cancelling, "not on the list"): only while the event is publicly
  visible (`IsCompetitionPubliclyVisible` - an unapproved event never collects registrations or sends MSP-branded
  payment instructions) and the window is open (`RegistrationNotOpen` with `RegistrationAvailability`
  `not_yet_open`/`closed`/`not_public`). Reserved under the capacity, **waitlisted** when full; a registration made again
  after cancelling starts fresh (restored row, not paid, not checked in, end of the queue) - but keeps `paid_at`: the
  organiser's record of a payment they hold is never wiped by the player; the participants spreadsheet shows the payment
  on such a row, and "Mark paid" confirms it again.
- Everything is decided **before** anything changes (main's rolled-back-handler rule): the window, the visibility and
  the count come before "not on the list" lets go of the organiser's row.

Join page (`JoinCompetitionController`): an event without management runs main's flow untouched (name auto-match and
direct join on GET, `afterJoin()` F1/F2). A managed event **never registers on a GET** - not even for a name found on the
list (it is only pre-selected). The page shows the organiser's fee (labelled as theirs, "MySpeedPuzzling does not
process payments"), what happens (reserved, or the waitlist with the position) and the window; the registration is the
confirmation form's POST with a CSRF token per event (`competition-register-<id>`); the name picker of a managed event
carries the same token. An expired token is said ("The form expired - please confirm again"), never silently ignored.
"Change" from the player's own registration to a listed name lets go of it: the page says so, and a **paid**
self-registration - and paid rounds they chose themselves on another name of the organiser's list - is let go of only with the
explicit `release_paid` checkbox (refused with a message otherwise; asked exactly where `GetOwnPaidRegistration` says so). After it: reserved = main's
`afterJoin()` (marketplace picker or flash); waitlisted = a flash with the position, back to the event page, no
marketplace step (not going). Every way out goes through `CompetitionDetailUrl`.
The marketplace card of a managed event (`_event_offers.html.twig`) never says "Click “I'm going”" - there is no such
button: with a free spot it says "Register first, then choose what you'll bring" ("Going too? Register …" for a
seller), else (full, waitlisted, not open) "Once you have a spot at this event, …" (`EventOffersCardTest`).

## Public card

`GetEventAttendance::forEvent()` - for a managed event **one statement** (for visitors too): spots taken, waitlist size,
the viewer's row (status, waitlist position FIFO by `registered_at, id`, self-joined or the organiser's), names left on
the list. Non-managed: main's statement for a signed-in player, none for a visitor. `_event_attendance.html.twig` renders
`_event_registration_card.html.twig` instead of the buttons when `attendance.registration` is set - the event and
edition templates are untouched. States: Register / Join the waitlist / opens {zoned date} / closed / opens once
approved (+ "Find your name" while the list has free names); registered: reserved (+ payment instructions), paid,
waitlisted #n; Change (main's rule), Cancel registration (own row) / Leave the waitlist / Leave (organiser's row - only
disconnects, as today). **Cancelling is a step of its own** (a `<details>` under the button, review 2 A-F4): it says what
happens - the spot is released; for a paid spot that MySpeedPuzzling does not process payments and the organiser keeps the
record of the payment (ask them about a refund); re-registering starts over - and posts with a per-event CSRF token
(`LeaveCompetitionController::CSRF_PREFIX`). `leave_competition` refuses a managed event's POST without it (flash, nothing
changes); events without management keep main's plain button and route.
The page's header (`event_parts/_going_action.html.twig`) leads down to the card: "Registration" is coral like the card's
"Register" / "Choose your rounds", because both are the same step - and white, with the same word, while nobody can
register: not open yet, closed, no round on offer (`EventRegistration::canRegister()`; the series page knows only open or not).
A full event says so in words and the card's button is white. Once
in, the header's button is white: "✓ Registered", or "On the waitlist" with the hourglass. Where people choose their rounds
there is no tick before the first round, open or closed (`EventRegistration::step()`). The series page's next date has the same
button (`event_parts/_registration_button.html.twig`), its step read in `GetEventsViewerData`. Why:
`docs/design-system/decisions/controls-and-forms.md`, "Registration on an event page".

## Organiser tools

The People tab of the participants spreadsheet ([participants-spreadsheet.md](participants-spreadsheet.md) - it
replaced the participants page), **only while managed** (from the sheet's state, `competition.registrationManaged` /
`capacity` and each person's `registration`): the Registration status, Paid and Checked in columns, counters (spots
taken / capacity, waitlist), filters, the first-in-line hint, and separate row actions - Mark paid, Take back "paid",
Give a spot, Give a spot and mark paid, Check in, Undo check-in - through `POST
/{_locale}/participants-sheet-api/{competitionId}/registration` (`ParticipantsSheetRegistrationController`), which
dispatches the messages below unchanged. The organiser's private note is a sheet column for every event (`field: note`
of `ApplyParticipantSheetChanges`). Every action looks the participant up in the event first (404
`participant_not_found`), the endpoint re-checks the maintainer on every request, the handler checks the event again
(409 `registration_not_managed`).

Status rules (handlers, under the lock): mark paid twice = one e-mail; a waitlisted row is marked paid only together
with an explicit promotion (`MarkParticipantPaid::$promoteFromWaitlist`); promote only from the waitlist (again = no
change, no e-mail); take back "paid" only from paid; check-in only for rows holding a spot; every action refuses another
event's participant (404) and an event without management (409). Promotion is always manual - above the capacity too,
like adding someone by hand. Organiser-added participants are reserved even above the capacity.

Check-in (`/en/event-check-in/{id}`): maintainers only, 404 unless managed, `noindex` + `Cache-Control: private,
no-store`; everybody holding a spot (no waitlist): a 44 px ring per person, "3 of 42 here", a search, the filter "Not here yet"
(whoever was ticked last stays, with Undo), Mark paid - "Not paid" is said when the event has an entry fee - and "Add
someone" (the participants sheet). The participants spreadsheet's Tools menu links it only for in-person events - nobody walks in to an online one.

## Per round: "People choose their rounds"

A season can be one event with 50 rounds in five cities. With the switch on (`competition.registration_by_round`, only
while registration is managed, **off by default** - then no page or e-mail differs from before), whoever registers ticks the
rounds they want. Of an event without the choice, six rare changes read `competition_round_registration` once more, because it
may have had the choice before: taking back "paid", undoing a check-in, a paid registration that ends, registering again,
deleting a round and deleting an account.

### Data model

| Where | What |
|---|---|
| `competition.registration_by_round` | the switch |
| `competition.registration_division_question` | `off` (default) / `optional` / `required` - asked once per submission, only when a ticked round uses divisions |
| `competition_round.registration_capacity` | the round's own number of places, null = no limit besides the event's |
| `competition_round.registration_left_out` | the organiser fills this round themselves (a final) - never offered |
| `competition_round_registration` (`CompetitionRoundRegistration`) | what is noted of a person in one round, **each a fact of its own**: `registered_at` (they asked for it themselves; NULL = the organiser put them there), `waiting_since` (they wait for a place), `paid_at` (the organiser noted a payment), `checked_in_at`, `division_id` (the one they asked for). None overwrites another. Unique participant + round; `round_id` NULL = a payment that is of no round (the round was deleted, or it was paid before they had one) |

**A place in a round is a `competition_participant_round` row, a wait for one never is.** About 150 classes read that table
as "who plays the round" (results, referees, displays, standings, leagues, public lists), so the waitlist lives outside it
and none of them needs to know it exists. The entry alone decides who has a place:

- an entry = the person holds a place, whoever made it (the organiser's sheet, an import, a join link, somebody advanced);
- no entry and `waiting_since` = waiting, in that order, then by id. An entry got another way than by "Give a spot" - a tick in
  the sheet, a recorded result - does not end the wait, it **rests**: taken out of the round again they wait where they waited;
- no entry and no wait = not in the round.

**Every maker of an entry - the sheet and imports, the join link, a recorded result, advancing, a check-in or a substitute at the
venue, an accepted pair/team request - tells `RoundRegistrations::entriesMade()`, and everybody who removes one
`entriesRemoved()`** (`RoundEntryMakersTest`), all of one change at once: with a place the person is going, a solo entry gets the
division they asked for and a wait on another row of the same player ends; with only waits left they are on the event's waitlist.
Silently - "Give a spot" on the registrations page is the one that sends the e-mail.

### Payments

1. **A payment is `paid_at` on the person's registration of the round it was noted for.** It is never moved because a place came
   or went, and never turned into a payment for the event.
2. **One payment pays for one place, and which one is worked out where it is read** (`RoundPayments`, one pure class): a payment
   pays for its own round when they have a place there; the others - the round's place is gone, or the round - pay for the places
   nothing pays for yet, the first payment for the place they got first. What is left over is **paid ahead**, for the next round
   they get.
3. **Everybody asks that one answer**: `GetRoundRegistrations` gives a person as `PersonsRounds` (places with what pays for them,
   waits, paid ahead, `owes()`, `isPaid()`) to the sheet, the card, the check-in, the export, the settings and the e-mails. "Paid"
   is never said of the event itself (`registration_status`) while people choose their rounds.
4. **A payment goes only by a yes that names it.** The pages post the ids of the payments they show (`releasedPayments`); one
   noted since is none of these and is asked about first. Giving back the last round of an own registration ends every payment,
   so it names them all. The organiser takes back one round's payment, all of a person's, or only what is paid ahead
   (`onlyPaidAhead`). The claim flows (join page, claim link) keep their one bare yes for "my own registration, and what I paid".
5. **The switch moves nothing.** Off: whoever owes nothing is paid for the event; the payments stay on the rounds. On: they are
   where they were. Only a "paid" the organiser noted for the event in between becomes payments - one for each place nothing pays
   for, or one ahead - and one taken back in between is taken back in the rounds (`takeBackPaymentOf()`).

Two rows of the same person (an invitation, the venue's host, "Not on the list?"): `moveOwnChoices()` takes what they paid along;
paid for one round on both rows = two payments, the second without a round. A registration the person ended keeps its date as
the organiser's record ("Paid on …, before the registration was cancelled"). Somebody the organiser removed has their payments
when they come back; so has whoever left with an event-level "paid" before the choice was switched on, as the removed row still
says it. After a substitution at the venue the payment stays with the person who paid (rule 1): the substitute owes their own.
A claim the organiser approves in the sheet ends what the claimant said yes to losing (`givesUpPaid`), as picking the name
themselves does; an organiser's own unlink or removal ends no payment.

### What always holds

`RoundRegistrationSequencesTest` plays the real messages in fixed-seed random orders and checks these after every step; a new
way into or out of a round must keep them (and joins the test's steps):

1. **One person never has two places, nor a place and a wait, for one round** - on however many rows. Whoever goes on with
   another name (picks it, opens a claim link, answers an invitation, "Not on the list?") takes their own choices along
   (`moveOwnChoices()`) or gives them back (`releaseOwnChoices()`) in the same step. The place in a round that has begun goes along with
   its payment (`movePlacesOfBegunRounds()`, participant-linking.md "Rounds when somebody takes over another name").
2. **A payment disappears only by an explicit yes that names it, or by an organiser's action on exactly it**, one payment pays
   for one round, the organiser sees every one and can take it back, and no e-mail asks for money somebody does not owe. The test
   counts the payments of **each person** before and after every step.
3. **A wait never disappears without the person or a named action** (a place given, the choice switched off, the round deleted,
   the row removed or somebody else's).
4. **Going means something**: a place, a payment, the organiser's list, the venue's host who let them in (until they take
   it back), or nothing left at all - never only a wait, which is the event's waitlist (`settleTheSpot()`).
5. **Nobody new passes the people waiting**, nor takes a place that is not there. Only the organiser may give one above the
   limit.
6. A refused step changes nothing.

"Their own paid registration" (`GetOwnPaidRegistration`) = paid for the event **or** for any round. Every page and message that
could end one asks through it; the card's "Cancel registration" says that it is a paid one.

### Rules (`RoundRegistrations`, under the event's lock)

- **Places are people**, in a pair or team round too - the settings say so. Partners each register; the organiser puts them
  together in the sheet as today. Only a round with "One person registers the whole pair or team" counts teams (below).
- **The event's limit counts people, a round's limit counts places in it.** Both apply. Somebody new at a full event waits in
  every round they ticked; somebody already going only needs a place in the round. Here the event is full for somebody new
  when `going + waiting >= limit`, as a round is - nobody registers, or joins by the online link, past the people waiting
  (`CompetitionRegistrationCounts::hasRoomPastTheWaitlist()`; an event without the choice counts only who is going, as ever).
- **First come, first served:** a round is full for the next person when `taken + waiting >= places` - a place that got free
  belongs to the people waiting, nobody registers past them. Giving it out stays the organiser's click, as for the event.
- **Going = at least one place.** With every ticked round full the person is on the event's waitlist
  (`registration_status = waitlisted`), so they are in no list of who is going. The first place given makes them going.
  Somebody on the organiser's list is going because the organiser says so: giving back their last place never puts them on
  the waitlist.
- **Offered:** not left out, not started or over (`CompetitionRound::takesRegistrationsAt()`; a round whose time is not known
  until the end of its day, one whose day is not known until the end of its week). Checked again in the handler.
- **A submission says what to add and what to cancel**, never "this is the whole list": a round the organiser added while the
  page was open is not cancelled by it. Everything is checked before the first change; one submission = one e-mail.
- **Cancelling** one round keeps the others and works after registration closed, until the round starts. Not possible for a
  round with a recorded result or an online record, for one the person is in a pair/team for, and - on a row of the
  organiser's list - for a round the organiser put them in (whoever picks a name must not be able to empty its rounds). The
  page says to ask the organiser. Cancelling the last round of an own registration cancels the registration.
- **Registering again after cancelling everything** starts fresh: the places the removed row still had are not taken back,
  also one in a pair or team (the others stay in it). Only an entry with a result or an online record stays - the organiser's
  record - and registering for that round again uses it.
- **"Not on the list?"** on the join page registers the player themselves (`not_on_list`, `ChooseRegistrationRounds::
  $notOnTheList`): the name they were connected to is let go of and keeps the organiser's rounds. What the player had chosen
  on it comes pre-ticked. Chosen again it goes on with them: its place or turn, and what they paid for it; at a full event the
  place becomes the turn they got it with. Not chosen it is given back, a paid one after the yes. Leaving the name on the card or
  with "Not me" gives back their unpaid rounds; paid ones stay with the name, for the organiser to sort out - so does what is
  noted on it when the organiser unlinks them in the sheet or an import, or their account is deleted. A place the same save
  puts into a pair or gives a division is the organiser's and stays too.
- **Paid and checked in are per round** (`ManageRoundRegistration`). "Mark paid" of a person in the sheet means every round
  they hold. Whatever acts on one round
  only (a place, a check-in, one payment) is refused at the event's level with `RoundRegistrationRefused` (409, its reason is
  the enum `RoundRegistrationRefusal`).
- **A switch takes nothing back and sends no e-mail.** Payments: above. On (`takeOverFromEvent()`): here at the event becomes
  here in every round the person is in. Somebody on the **event's waitlist** whom the organiser had put into a round already waits
  for that round, in the event's order (a result or an online record there = they are going). Off (`handBackToEvent()`): here =
  checked in for any, or at the event already (the online venue); the rounds keep their own record for the next time.
- **Switching the choice off** ends the waits for rounds (nobody is in a round they did not get); whoever had no round at all
  stays on the event's waitlist. Switching registration off makes them going without a round - without the "a spot opened up"
  e-mail, which would be wrong. The settings page says each of these beside the switch, once it is turned.
- **Deleting a round people chose** asks first (`confirm_delete_round_registrations`): how many have a place and wait, who
  paid. Whoever waited only for it, and paid nothing, is taken off the event. The payments stay (without a round) and count for
  another round of theirs.
  The yes is for exactly what was shown (`RoundRemovalRegistrations::hash()`), compared again under the event's lock. The event wizard and the internal API refuse
  such a round (`CompetitionRoundHasRegistrations`, 409).
- The online join link of a full round is refused (`OnlineJoinRefusal::RoundFull`), also when it is the event that is full.
- A round somebody waits for or paid for is not moved to another event (nor is one with places); what is noted of people taken
  out of it does not move along. A copy of an event takes the choice, the division question and the
  places along, never people.

### Pages

- **Settings** (Registration page, card "Rounds"): the switch "People choose their rounds", "Can be chosen" and "places" per
  round, "Set for all 24 rounds" (inactive while its number is empty), the months of a long season folded (the first two
  open), the division question when a round uses divisions. Turning a switch shows what it does to the people there already in
  a box beside it (`round_places_controller.js`), with their numbers; nothing is said while it stays as it was. Not shown for an
  event without rounds, unless it is on - then it can be switched off. Sent as
  `RoundChoiceSettings` inside `ChangeCompetitionRegistrationSettings`.
- **`choose_registration_rounds`** (`/en/choose-rounds/{competitionId}`): upcoming rounds by month, the first two open, but one with more than 20 rounds
  (`RoundChoice::MOST_UNFOLDED`) folded - its header has the number of rounds and of ticked ones, and a month with something
  ticked is always open; with large letters on a phone the numbers go under the month, at the largest a round's words under its
  tick and day, not at online events (`--roomy`) -, a pill per
  place when the rounds have more than one (the place of a published league's night, `league_week_round.place`). A form that
  comes back refused still shows the place chosen before (kept in the tab's `sessionStorage`, nothing more is sent). The place
  filter never hides a round that is ticked or being given back, and never changes the months' numbers. A round given back
  is crossed out ("Giving up"). Two **ticked** rounds with the same start say so quietly, only when both times are known. The
  only round there is comes ticked. The bar at the bottom says what the button will do ("1 place · 2 waitlists", "You give up:
  Evening 2") and holds the question about a paid round (`release_paid`); when registration closes stands above, at the entry fee. Under
  360px its button goes below the words, over the whole width. The form sends `rounds[]` (ticked) and `had[]` (what
  the page showed as theirs); the difference is the add and the give-back list. Once registered, the bar
  says "Not saved yet:" before that, and leaving after a changed tick asks "Leave without saving?" (`_leave_question.html.twig`);
  ticks set by an e-mail's link are no change. What is said of a round ("You have a spot",
  "Waitlist #2", "Full - waitlist") and "3 ticked" are the site's labels (`_label.html.twig`). Under the bar while it sticks
  the page's colour covers the gap to the edge (`.rr-bar-ground`, right before every `.rr-bar`). The message afterwards says where they stand
  ("Saved. You have a spot in 3 rounds and wait for 2."). Works without JavaScript (every month open to a click, no places).
- **The event's card**: "24 rounds to choose from" + "Choose your rounds"; once registered, "Your rounds" with each state,
  "To pay: …" above the payment instructions, past rounds folded into "5 earlier rounds", "Add or change rounds" ("Change rounds" while there is none to add: `RoundChoice::canAdd()`). Somebody without a
  round (registered before the switch) reads "You are in no round yet. Choose the ones you want to play."
- **`registrations_by_round`** (organiser, linked from the settings, the sheet's Tools and Participants): places taken, paid and
  waiting per round; one round = its waitlist in order with "Give a spot" (asks first when the round is full, when the event is
  and they have no place at it yet, or when somebody else is first in line: `RoundPlacesToGive`) and its people with "Mark paid" (`ManageRoundRegistration`, POST `manage_round_registration`).
- **Check-in** (`?round=`, kept on the way back): a round select, today's or the next round first; without any round it says to
  add one. Searching for somebody who is not in the round says why: they wait for it (#2, with "Give a spot", which asks what the registrations page asks) or which rounds
  they are in (`NotInRound`).
- **Participants sheet**: each person's `registration.rounds`; the round select has "Waiting for …"; with a round selected the
  registration column, its filters, its summary ("Opening night: 4 / 4 spots · 3 waiting · 2 paid") and its actions are of that
  round, and a person's number in its queue stands in the round's own cell. Without one only "Mark paid" for all rounds and "Take
  back "paid"" of all of them are offered, and the menu and the question before several people say that it counts for every round; the person's editor says how many payments no round uses and takes back only those.
- Which rounds somebody asked for is never public: the public lists show the entries only, and a wait is not an entry.

## One person registers the whole pair or team

A setting of a pair or team round (`competition_round.registers_whole_teams`, **off by default**; with it off nothing differs
from "Everybody registers for themselves"). Set at the round in the registration settings; the Extras step of the wizard and the
organiser guide say where. Online events are not offered it.

### Rules

1. **The captain registers the pair or team and gets all its places at once**, or it waits as a whole. A team may come with fewer
   people than its size: it takes all its places all the same (`places`), so somebody can join later without asking.
2. **The round's limit counts pairs and teams, the event's limit counts people.** A team needs one place in the round and all its
   seats at the event; seats nobody sits on yet are taken too (`CompetitionRegistrationCounts::placesTaken()`). Somebody in the
   round without a pair or team - put there by hand - counts as one team, as nobody else can have that place
   (`TeamPlaces::sqlTakenIn()`). Whoever leaves a team leaves their seat to it, so somebody who sat in two teams, or stays on the
   organiser's list without a round, can put the event over its limit by one; nobody new comes in meanwhile.
3. **A waiting team keeps the order of registering**, and nobody passes it, a smaller one neither. "Give a spot" gives it to the
   whole team.
4. **Everybody written down is a person of the event** once the team has its places: a row of the list, source
   `team_registration`, in the team. **A typed name is never taken for somebody who is on the list already**, whatever it is: a
   second person is made and the organisers see "Same name twice". The one exception is a name the same captain wrote down for
   their pair and their team at this event, as long as nobody took the first of the two places: a row with an account is a
   person's own. While the team waits the names are only written on its registration, no person is made and
   no public page, list or API shows them. They go with the turn: given back, the registration cancelled, the account
   deleted, or 60 days after the event with the other private data (`EraseParticipantEmailsHandler`; without a date by the rule
   for those events).
5. **One payment pays for the whole team** (`paid_at` of its registration). It never disappears without a word: a team that goes on
   keeps it, and with the last person or a dissolved team it becomes a payment of the captain's own, of the round it was noted
   for - or of whoever is first of those still on the list, when the captain is not. That person then reads "Paid" for a place the
   captain may have paid for: it is the organisers' record of the money, not of whose it was. It ends only by the yes that names
   it, or by the organiser taking it back.
6. **The captain can be anybody of the team.** When they leave, are removed or delete their account, whoever took their place first
   looks after the team; with nobody like that the organisers do (`captain_id` NULL). Whoever waits with a team of their own in
   that round is passed over.
7. **A captain who waits and is put into the round by hand gets a place of their own only.** The team's turn and its names rest
   under it, as a person's wait does: nobody else is put on the list because of a click that named one person.
8. **A team nobody is in any more only rests** when its last person was removed from the list, as "Restore" brings them back: it takes no
   place meanwhile, and the payment stays with it.
9. **The setting, the kind of round and the size of its teams change only while nobody has a place in the round or waits for one**
   (`WholeTeamRounds`). It needs a known size and an event in person that lets people choose their rounds; the choice cannot be switched off
   while such a round has people, and the event cannot become an online one (`WholeTeamsRegistered` says which rounds). **A number is never
   lost with the setting** (`WholeTeamPlaces`): 40 people with teams of four become 10 teams, rounded down and at least one, and
   10 teams become 40 people, whoever changes it - the tick (the page says so at once, the server works it out without JavaScript),
   the kind of round or the size, an online event. An empty number, no limit, stays empty.
10. A copy of the event takes the setting, never a team. A round with teams, waits or payments cannot move to another event; an
    empty one takes the setting along, except to an online event.

### Its people

- **The form** (`_whole_team_fields.html.twig`, with and without an account) shows "Your team" once its round is ticked: who plays with
  you, the name of the team, both optional. "Only write down people who know about it": the names are on the public list. Somebody
  whose team is registered by another person is told to ask for their link. Without an account the team waits on
  `guest_registration.teams` until the e-mail is confirmed and is emptied then.
- **"Your registration"** and the page of a personal link have a card for each such team (`whole_team/_card.html.twig`): who looks after
  it, who took their place, whose link is not used yet, the free places. Every change is a window (`WholeTeamWindow`, a page
  without JavaScript); its answer replaces the card alone, so nothing typed elsewhere on the page is lost.
- **Whom a captain may do something about is kept in `competition_team_place`**: a row for each person this registration wrote
  down. Only of them the captain sees the personal link, changes the name, answers questions or takes them off, and **only until
  somebody took the place with an account**. Never of anybody the organisers have on their list, even under the same name. The
  row belongs to the registration, not to who wrote it: a new captain sees the links nobody used yet.
  - Place taken: the row stays, the link is not shown, the answers are that person's own.
  - Removed by the organisers, or moved to another team: the row stays and gives nothing until they are back.
  - Taken off by the captain, or "I'm not playing": the row goes and the old link is dead.
  - Taken by somebody who then goes on as another person of the list ("Switch to …", the sheet's yes): the place in the team goes
    with them, this row never does. It stays with whom it wrote down, so nobody the organisers had on their list gets a
    captain who sees their link.
  - The organisers corrected the name (the sheet, an import): it is theirs from then on (`name_corrected_at`). The captain reads that
    in the window and changes it no more. A picked name is never changed.
  - The account that was picked, or that took the place, is deleted: its name goes like a self-joined row's, and the place is the
    team's, free. Also in a team that still waits. A place with an official result stays, as everywhere. The captain reads it in the
    bell **without the name**, "Somebody isn't playing. The place in your team is free.", and whoever goes on with the team of a deleted
    captain reads that they look after it now; neither once the round began, nor for a team that waits. **Not found that
    way:** somebody picked whom we did not ask (a block, a private profile). No account is noted with such a name, as the note itself
    would tell of the block; the name stays until the admins' "Delete a person's name" takes it, or the captain or the
    organisers do.
  - 60 days after the event the rows are deleted with the other private data.
- **The opened link** (`participant_claim`) says who registered them, for which team and with whom. "Take my place" needs an account.
  **"I'm not playing" needs none**: it asks once, naming the event and the person, and only its POST changes something, as mail
  programs open links by themselves. It gives back only the places a captain wrote them down for; other rounds stay. It cannot take off
  somebody who took the place. "This is not me" changes nothing. The question says that the captain will see it and who sends a new link: the captain named
  above it, else the organisers. A link that is dead cannot be told from an organiser's: its page says to ask the person who gave it to
  them.
- **Somebody picked from the suggestions is asked in the bell** too. Whether they really were (a block, a private profile, an earlier
  "This is not me") the captain is never told: the page says "Asked in their bell" either way, and so does what is said after adding them. The bell leads to `team_place_asked`,
  which finds the link; the bell itself never holds it.
- **Leaving:** a teammate gives back their own place and the team keeps it. A captain says what becomes of the team: somebody who took their
  place looks after it, or all of it is cancelled. The same question stands in the form when the round's tick is taken off, and an
  answer from an older page is never guessed (`WholeTeamRefusal::Unanswered`). With "Cancel registration" of several rounds
  whoever took their place first goes on with the team, else the organisers.
  Whom they chose may have left since the page was opened: then nothing is changed and they choose again - the team is never cancelled
  instead. In the form the other rounds are saved first; should the team change in that very moment, the page says that the rounds are
  saved and the team stayed (`WholeTeamsGivenBack::handOver()`).
- **The payment**: only the captain reads how to pay and what is owed. Teammates read who looks after it, never an amount.
- **In the bell, nowhere else**: "Kim isn't playing" and "left your team" to the captain, "cancelled your team" to everybody who took
  their place, "you look after your team now" to the new captain. Across a block the line stays and the name goes.
- Changes are possible until the last day for changed answers, leaving and handing over until the round begins or has a result.

### The organiser's side

- **The setting** (`event_manage/_registration_rounds.html.twig`, `RoundPlacesFormData`, `round_places_controller.js`): `round_unit[…]` says what the
  typed number counts. "Same number for every round" fills only rounds counted in people. Somebody in or waiting: the tick is locked with
  its reason.
- **The round's page and the check-in** read `WholeTeamLine`: a pair or team is one line with one payment, somebody without one counts as
  one ("Put into a pair / team", `PutIntoWholeTeamController`). `WholeTeamByHand` writes a name on a free place through the sheet's own changes.
  A team nobody looks after is marked paid without an e-mail. At the check-in a waiting team is found by the name of each of its people.
- **The sheet** (`assets/participants_sheet/whole_teams.js`, pure) shows who looks after a team and its free places, and asks **before** a
  change that ends a paid team, leaves one without its captain, or gives a waiting captain a place: "Give the whole team its places" first, "Only
  Kim" second. Undo and redo are not asked. It says who looks after the team next by the rule of `TeamRegistrations::findCaptain()`; a test
  compares the two. Whoever is removed from the event's list can come back, so their team only rests (rule 8) and the question says so.
- **The payment "stays noted for Kim, for another round"** only where the event has a round people pay one by one, else "stays noted for Kim".
- "Changed since you last looked" has changed names of teams and of people written down too (`GetChangedRegistrationAnswers`).
- The "Pair or team" question is not asked in such a round (`RegistrationQuestion::roundsThatCount()`).
- The export has a column `registered team: <round>`, known to the import and never read back.
- **Every other event gets no new word and no new key**: the words of the sheet, its columns and the new lines of a page exist only with such a round.

### Data: `competition_team_registration`

`round_id` and `captain_id` (unique together), `team_id` (NULL = the team waits), `places` (0 = the organisers put the team together,
it holds no seats beyond its people), `registered_at`, `team_name` and `teammates` (only while it waits), `paid_at`. The people of
a team with places are the entries of its `competition_team`, as for every other team: results, displays and public lists need to
know nothing of this.

The row goes with its team in the database, so **whoever deletes a pair or team tells `RoundRegistrations` first**
(`teamIsDissolved()`, `entriesRemoved()`, `roundIsGoing()`; `WholeTeamDeletersTest`). `TeamRegistrations` writes these rows and is
called by `RoundRegistrations` alone. `WholeTeamSequencesTest` plays random orders of the real messages with such teams and checks
"What always holds" for them, `WholeTeamRegistrationTest` the rules above one by one,
`WholeTeamPeopleTest` and `WholeTeamControllerTest` what its people do, `WholeTeamOrganiserControllerTest` the organiser's side.

## Without an account: "Allow registration without an account"

Switch `competition.registration_without_account`, **off by default**, only while registration is managed and the event has a
date (`Competition::takesGuestRegistrations()`: the addresses are deleted by the event's last day; the settings page says so). Off = no
statement, page or e-mail differs from before. A guest gives a **name and an e-mail** (country optional) and, where the organiser
asks for it, a tick ("Who gets my data?" below); nothing else is asked or kept (no IP address either).

### The way in

1. The event's card shows visitors "Register without an account" under the normal button. The form (`guest_registration`)
   offers signing in first, then name, e-mail, country and - where people choose rounds - the rounds and the division. It
   says: the place counts only once the link in the e-mail is confirmed, the link lasts 24 hours, the name is on the event's
   list of participants, the e-mail is seen by the organisers only. Everything to correct (name, e-mail, rounds, division) is
   said **at once** (`GuestRegistrationChecks::mistakes()`), before the bot check is used up: a summary on top that takes the
   focus, with a link to each field. The fields are the site's (`templates/form/`), as is the end of the form without rounds. Where people choose rounds, the bar of "Your rounds" stands under them: what is asked for
   and "Send me the link", in sight along the whole list, never over the name and the address. The bot check, "You are not
   registered yet…" and "Who gets my data?" stay above it; a button asleep for four seconds gets a link to the check.
2. `RequestGuestRegistration` writes a `guest_registration` row - **outside `competition_participant`**, so an unconfirmed
   stranger is in no list, no count and no waitlist - and mails the link. The answer is always the same page: "Check your
   e-mail". It **survives a reload** (a phone loads the tab again after the visit to the mail app): `GuestRegistrationMemo` keeps
   what was sent, per event, for the 24 hours of the link - in the cache pool `guest_registration_memo_cache` with that expiry,
   under a random key that is all the session holds (a session lives 30 days and goes on with whoever signs in). Signing in
   forgets it, and an entry the cache lost is the empty form. "Send it again" posts the same once more - all three
   limits count it, the bot check does not run again (this browser passed it) - and answers the same for everybody; "Use another
   address" opens the form with everything but the address, once. Asked for when nothing is
   remembered any more, both lead to the form. Confirmed or cancelled in the same browser, it is forgotten,
   and these pages are `no-store`: the next one at a shared computer finds an empty form.
3. The link (`guest_registration_link`, `/registration/{token}`) opens the registration's own page. Opening it changes nothing
   (mail scanners open links); the button "Confirm my registration" does (`ConfirmGuestRegistration`, under the event's
   lock): only now a participant row is made and the place or the waitlist decided - first come, first served by the moment of
   the confirmation. The page says "You are not registered yet", and when everything asked for is full, that confirming means
   the waitlist. Rounds that started or left the offer meanwhile are left out; none left = "Choose again", which opens the form
   with what they gave (the address is asked once more; the old request dies by itself).
4. The same link later shows, changes and cancels the registration. What can be changed are the site's folds (`_fold.html.twig`), what is said is its notice
   (`_notice.html.twig`). Rounds (`ChangeGuestRegistration`) and name + country
   (`RenameGuestRegistration`) are two messages: a name the organiser wrote ("Robin @ Club") would not pass the form's
   rule and must never stand in the way of a round. The second one changes only what the person changed on the page (it is
   sent with the name and country the page showed), so a new country never brings back a name the organiser corrected. **The last round given back ends the registration** and with it the
   address and the link - only with a yes (`mayEnd`, the field `ends`): the bar and the red button say it, without JavaScript
   a box is ticked; the handler refuses without it.
5. The switch off again: whoever is registered keeps the registration and the link. A request still waiting for its confirmation
   is not taken - its link says so instead of offering the button - and can be confirmed if the switch is on again in time.

### Data model: `guest_registration`

`id`, `competition_id` (cascade), `participant_id` (null until confirmed, unique, cascade), `name`, `country`, `email`
(canonical), `locale`, `token_hash` (SHA-256, unique), `round_ids` (jsonb) and `division_id` (what was asked for, cleared at
the confirmation), `requested_at` (when they last asked - the 24 hours count from it), `confirmed_at`. Not confirmed after 24 hours = the link is dead whether or not the row still
exists; the cron deletes it.

**The link's token is not stored.** Every e-mail about the registration carries the link, the last ones weeks after the first,
so a random token would have to be kept readable. `GuestRegistrationLinks` makes it from the row's id and the site's secret
(HMAC, 128 bits) and the database holds only its hash: a copy of the database opens nobody's registration. Confirming works
once and for 24 hours; afterwards the same link manages the registration until it is cancelled or the addresses of the event
are deleted. After a change of `APP_SECRET` the links sent before still open until the next e-mail about that registration.

The confirmed participant is `self_joined`, without a player: every existing rule for a person's own row fits it. The address
is also put on `competition_participant.email` (the organiser's column, erased with the others); **the site itself writes only
to `guest_registration.email`** - what the organiser types in the sheet never receives the personal link nor proves an account.

### Nobody learns whether an address is registered

- The form answers the same for a new, a waiting and a registered address, with one e-mail each time - and without one the same
  again: over the limits below, or after a complaint. A refusal there would tell that somebody asked for the address before. The same address **and
  name** registered at this event already gets "You are registered already" with their own link instead of a second row; another
  name on the same address is another person of the family. Rounds they ticked that are not theirs yet are named in that e-mail as not added, and its button opens the
  registration with "Add or change rounds" open and those rounds ticked (`?ticked=<id>.<id>#change-rounds`). **Nothing is added
  before they press Save there**: whoever knows the name and the address can cause such a mail, never a change. A round that is
  not on offer any more, theirs already, or asked for after the registration closed is not ticked; a registration the organiser
  manages or an account took over gets the plain mail. The division is asked on that page again. The bar there says "Not saved yet:"
  before what the button will do (`round_registration.page.not_saved`), so ticks that came with the link are not taken for a registration.
- The form says to everybody, whatever the address has: "Registered here before? Add or change rounds by the button in our e-mail…".
- "Send it again" on "Check your e-mail" says the same whether a mail went or not ("If another e-mail can go to this address today…").
- The e-mail before the confirmation never repeats the typed name (a stranger's address must not become a way to deliver
  somebody's text): only the event, the rounds, and "if this was not you, ignore it - we delete it within a day".
- Confirming needs the mailbox. One address holds at most 8 people at one event.

### Bots and floods

In this order: honeypot (answered like a success), CSRF, the fields (a name with a web address in it or one that begins like a
spreadsheet formula is refused, a mistyped or mail-less domain is pointed out), Turnstile (`guest_registration` action, off
without its keys), the limits of 30 per IP and 600 per event in 10 minutes, and in the handler, once the rounds are checked too,
5 e-mails per address in 24 hours over the whole site - silent, and said on the page to everybody. Requests with one address at
one event are handled one after another (`SerializedByLock`): a form sent twice makes one. The page of the link has the claim page's
limits.

Known and left as it is:
- The five e-mails of a day can be used up by somebody else who types the address - the owner waits a day or registers with an
  account. The alternative, no limit per address, is a flood into a stranger's mailbox.
- `name+1@example.com` and `name@example.com` are two addresses here, as everywhere on the site.
- Whoever knows the name **and** the address of a request still waiting can have its link sent again - to that mailbox only.
- An account that took over a guest's row wrongly (the link was forwarded) and leaves the event ends that registration. The
  organiser can restore the row; the guest's link is gone with its address.

### Connecting it to an account

Never by itself and never by name:
- the registration's page offers "Connect it to my profile": the existing claim link page (`participant_claim`) with the
  participant's `claim_token`, made at the confirmation - its rules, its switch, its dispute;
- a signed-in player whose **verified** account e-mail is the confirmed address sees on the event page "You registered here
  as …" with the same link.
- A name picked from the list ("Is this you?", "This is me") that belongs to a guest is always a request to the organiser,
  whatever the event's claim policy: a stranger must not take over a place somebody confirmed.
- **At the venue's door a name opens the place, never the registration.** Signed in, a name matching a guest's row is never
  one tap away - a host decides (`VenueAccountMatches`). Signed out, whoever types the name walks in and competes there, as at
  every place without an account - and signing in on that competition page afterwards connects nobody:
  `OnlineConnectRules` and `ConnectCompetitionParticipantHandler` refuse a row held by a guest
  (`GuestRegistrationRepository::holdsForAGuest()`), also an organiser's "This is me". The page says that the link in the
  registration e-mail connects it, and shows neither that link nor the claim link: the visitor may be anybody.
- The event's card shows "You registered here…" **before** its register button, which steps back to an outline under "Was that
  for somebody else?". Whoever registers anyway has two rows - the account's and the guest's, each with its place - until they
  connect: then what the account chose moves to the guest's row and one is left.
- Once connected the account manages it; the guest's link only says so. Unlinked by the organiser, the link works as before and the row
  gets a new claim token (the old one is spent), so "Connect" works again (`ParticipantLinks::unlink()`). Payments,
  places and waits come along by the rules of every claim ("What always holds").
- A player who registered at the event already keeps one registration: what they chose on their own row moves to the one they
  connect ("What always holds"; the guests' steps are in `RoundRegistrationSequencesTest`).

### Deleting

`myspeedpuzzling:prune-guest-registrations` (hourly): not confirmed for 24 hours → deleted, 15 minutes later than the link dies: a
confirmation of the last second is still at work then. `erase-participant-emails` (daily, exists) also
deletes the guest registrations of events that ended more than 60 days ago; the participant's name stays with the results as everybody's.
**An event that lost its date** (postponed) has no last day: its guests' addresses go 12 months after the person confirmed, or
60 days after its last round's day if that is later - postponed, its rounds often keep their old days (`GetGuestRegistrationsWithoutEventDate` - both columns; an address the
organiser typed there stays as before, participant-linking.md D15). The hourly deletion asks its condition in the statement
that deletes, so a request confirmed or sent again meanwhile stays.

**Copies of the e-mails** are in `email_audit_log` for 90 days in every case, with the address (bounces and complaints need
them); the privacy policy and the short texts say so: "We remove your e-mail address from the registration", never "everywhere".
Stored bodies have the tokens of personal links masked (`EmailAuditSubscriber` through `OnlineTokenRedactor`) - the mail that is
sent is untouched -, so a copy of the database opens no registration from there either. After a spam complaint about the link's
e-mail the address stays on the suppression list.

Whoever ends the registration - by the link, or by the account they connected it to - has the row and the address deleted at once
(`GuestRegistrationAddress`); the participant row is soft-deleted like any own registration: the organiser still sees the name
and when a payment was made. **Removed by the organiser** (or left with nothing when a round was deleted) the address stays until
the event's addresses go, so the link can say what happened. They may register anew; the removed row stays the
organiser's record with what was paid, as with a player (participants sheet, D10) - restoring it is theirs. The hourly clean-up deletes only requests nobody confirmed: they have no
participant, so no place, payment, wait or result can be among them. Account deletion deletes the guest registrations of the account's rows.

## "Who gets my data?" (decision `regpv` a, 2026-12-29)

A fold above the button (`templates/_registration_privacy.html.twig`): what the organisers get, what everybody can see, what
MySpeedPuzzling keeps and for how long, whom to write to - and the organiser's own text at its end.

- **Without an account** it stands in the form of every event, online ones too. **With an account** (the join page, the first
  choice of rounds) only where the organiser has a text of their own; otherwise these pages are as they were.
- What everybody sees is said as the event's public pages show names: in full, shortened after the event or always shortened
  (`participant-names-privacy.md`; `registration_privacy.who.everybody…`).
- The organiser's text is plain text. Every http(s) address in it is a link in a new tab (`chat_links(new_tab: true)`: nobody loses what
  they typed), a text that is nothing but an address is shown without its scheme (`RegistrationQuestions::privacyUrl()`). It also stands in the e-mail that says somebody is registered or waits, never in the one
  that asks to confirm the address.
- **The tick is off by default** and counts only with a text (`asksForPrivacyTick()`; the settings refuse one without). Right under it stands
  the way to the text: the address when there is exactly one in it (`only_link`), else a jump that opens the fold. It is asked at a **new** registration only, on the pages and in the handlers
  (`RegistrationAnswersMissing`): never of whoever is registered already, whom the organiser adds, who picks a name from the
  list, comes by the online join link or checks in at the venue. A request sent before the organiser switched it on can still be confirmed.
- Kept is only **when** they ticked it (`competition_participant.privacy_ticked_at`, before the confirmation
  `guest_registration.privacy_ticked_at`), not which version of the text. It goes with the registration
  (`GuestRegistrationAddress::forget()`), when the account is disconnected and with the account's deletion.
- Our sentences say what the site does and promise nothing legal. All of them are texts (`registration_privacy.*`), so they change without a
  migration. They must stay true: another period or another reader of the data changes them and section 21 of the privacy policy.
- A copied event keeps the text and the tick; the copy page asks to read the text again. The event wizard does not ask
  (`ChangeCompetitionRegistrationSettings::$questions` null = left as it is).
- Nothing typed into the registration forms goes to Sentry (`RegistrationSentryScrubber`, `GenericObjectSerializer`).

## Phone number (decision `regph` a, 2026-12-29)

The organiser chooses in the settings ("What you ask for"): "Do not ask" (every event, old or new, starts so), "may be left empty" or "has to
be filled in". `RegistrationPhoneQuestion`, `Competition::$registrationPhoneQuestion`.

- **Asked** at a new registration only, like the tick: on the form without an account, on the join page and at the first choice of rounds
  (`_registration_phone.html.twig`), on the page and in the handlers. **An event without a date does not ask** (`asksForPhone()`): there would be no day
  to count the deleting from; the settings say so.
- **Kept as written** (`RegistrationPhone`): people write numbers in many ways and organisers only call them. Refused is only what cannot be one:
  letters, fewer than 6 or more than 18 digits, over 32 characters. The sheet's script reads it the same way (`cleanPhone()`, `looksLikePhone()`).
- **Who sees it:** the person, on their own page, and the event's organisers in the participants sheet and its export. Nobody else: no public page,
  API, e-mail, log or error report. `RegistrationPhoneCoverageTest` lists every file that reads it with its reason.
- **Changed by the person:** without an account by their link (with the name and country), with one under "Your rounds", in a form of its own
  (`ChangeRegistrationPhone`). Left as the page showed it, an organiser's correction stays. Switched off later, a number that is there can still be
  removed. An account at an event **without** rounds has no page for it: the fold tells them to write to the organisers (docs/TODO.md).
- **The sheet** has the column "Phone" and the field in the person's panel only while the event asks or somebody has a number; the state of every other
  event has no `phone` key at all, and its version is what it was. The receipts of the sheet's changes (90 days) say that a number changed, never the number
  (`SheetChange::forReceipt()`). The export has the column `phone` last, under the same condition; the import reads nothing from it.
- **Deleted** with the registration (cancelled, disconnected), with the account, and by `erase-participant-emails` 60 days after the event, whoever gave
  or typed it. The event lost its date: 12 months after the person registered, or 60 days after its last round if that is later.
- Somebody who picks their name from the organiser's list after registering takes the number (and the moment of the tick) along
  (`CompetitionParticipant::takeRegistrationAnswersOf()`); an approval in the sheet does the same for the number.

## Own questions

An organiser adds questions of their own to the registration: a T-shirt size, a pair's or team's name, who comes along.

- **Kinds** (`RegistrationQuestionKind`): short text, long text, number, one of a list, several of a list, yes or no, people (names, up to
  the number the organiser says) and "Pair or team" (name of the pair or team and / or the names of the others). A preset (`RegistrationQuestionPreset`,
  the shirt size) brings its words in every language; the organiser's own words win.
- **The organiser's pages:** "Your own questions" in the registration settings (`templates/registration_questions/`, controllers in
  `Controller/RegistrationQuestions`) lists them in their order, each with its counts (below).
  A question has a page of its own, new and to change: the words, an explanation, the kind (`RegistrationQuestionFormData::KINDS`: what the page
  offers; "Pair or team" has its own, below) with its list, its highest number or how many people can be named, who is asked where people choose their rounds and there are at least two (with one everybody is in it; a question that is about it already shows the choice), whether it has to be answered and "I don't know yet".
  Everything there is saved at once and leads back to the list; a refused form answers 422 with what was typed. A question is deleted only when it is put aside:
  "No longer asked" stands under the list, its buttons send the one form below the settings (`own-question-order`), each to its own address.
- **The list people choose from** (`_options.html.twig`, `option_list_controller.js`): a line for each option; "Change the order" swaps the × of every line for an
  arrow up and down (no dragging: arrows work with a finger, a keyboard and in the apps). The server takes the lines in the order they stand, empty ones do
  not count. Without JavaScript the names can be changed and emptied, not moved.
- **Renaming an option changes it for everybody who chose it**, so "M" is not made "L" by mistake: when somebody registered now chose it, the
  page asks in its line whether the new name means the same or is a new option, with neither chosen beforehand (`RegistrationQuestionProblem::ChosenOptionRenamed`, checked in the
  handler; the yes holds only for the name it was said of). A new option leaves the old one with whoever chose it, put aside. Other capitals or
  spaces ask nothing. The name of an option put aside, added again, is that option again with everybody who chose it.
- **A number** is a whole one from 0 to 999,999, or to the highest number the organiser sets (`max_number`; none = any). Lowered below what somebody
  said already, their answer stays - also one that still waits for the confirmation - and the organiser sees how many are above.
- **The counts under a question** (`RegistrationAnswersForOrganisers::numbersAt()`, `RegistrationQuestionCounts`, `_numbers.html.twig`): how many people chose
  each option, "Yes" and "No", the sum of a number, how many wrote a text. "Not known yet" and "Not answered yet" are lines of their own: whoever orders shirts
  sees how many are still missing, and no answer is not "No". The people on the waitlist stand apart, once one of them said something; nobody who cancelled counts. Nothing while nobody is
  registered, and nobody is waited for once the answers are deleted.
- **Ready-made questions** (`RegistrationQuestionIdea`): "Add a question" opens a list of what many events ask. One tap fills in the words, the kind and the list, in the language the
  organiser uses; everything can be changed before it is saved, and nothing but the question itself is kept. Never one about health, allergies, ID numbers
  or birth dates, also not hidden in a choice (lunch is a menu, never what somebody cannot eat). "T-shirt size" alone keeps no words: it asks everybody in their own language
  (`RegistrationQuestionPreset`), so only its sizes can be changed. 
- **"Pair or team"** stands first in that list where people choose their rounds and one of them is for pairs or teams
  (`AddPairOrTeamQuestionsController`): two ticks (who they puzzle with, the name), and the rounds. Each ticked round gets a question of its own
  (`AddPairOrTeamQuestions`, all or none), a round never a second one - also while the first is no longer asked. Later the ticks change, never the round.
  Everywhere else "Name of your team or partner" stands in the list, a plain text; never both.
- **A named person may be a player's account** (`RegistrationNamedPerson`): picked from the suggestions, or only typed; without an account always typed.
  The words are the answer, and nothing on the person's page says whether the account was kept (`RegistrationOwnQuestions::withAccounts()`: only when the search shows
  that player by these very words, `SearchPlayers::namesToPick()`). **The account is never kept across a block, whoever made it, but the suggestions still offer somebody who blocked
  the person, as every search here does: a block works one way, and leaving them out in this one field - or saying that the account was not kept - would tell of it.** Do not "repair" that.
- **Somebody in a pair or team already** (`GetPersonsTeams`, `PersonsRegistrationQuestions::teamOf()`) is asked nothing any more: "Your registration" and the personal link show who is in it,
  each free place ("Teammate 2: not known yet") with "Add" ("Asked for on a free place" below). Where the
  organiser asks for a name, **anybody in it changes the name** of the pair or team itself, not an answer of their own (`RegistrationOwnQuestions::renameTeam()`). It is written into
  the answers of the others in it who wrote one too, so the sheet's column shows the newest. Nobody is told. Refused once when somebody else changed it meanwhile (the page says the name that is there now, a second save is on purpose), and for good once the round has
  begun or the pair or team has a result (`PersonsTeam::$isNameOpen`): then it stands on boards. The last day for changes holds too. The name is public on the event's pages, and the field says so - also before they are put together, where "Only the organisers see your answers" stands above it. Whom they named before stays as it was.
- **The names somebody gave** are shown to whoever wrote them and to the organisers only: on no public page, in no e-mail, not in the API (`NamedPuzzlersCanaryTest`).
  One person hears of it, of their own name alone: whoever is picked for a pair or team ("Named as a teammate" below). The field says so where there are suggestions to pick from.
- **Asked for on a free place** ("Add"; `CompetitionTeamWish`, `AskForTeammate`, `TeammateWindow`): whoever is in a pair or team that is not full writes down whom they want there - from the
  suggestions with an account, a typed name on the personal link. **It is a wish and gives nobody a place: the organisers decide.** Free places are the size of the round without those who are in it and those who
  are asked for. A window over the page, a page of its own without it; what is not saved in the answers stays.
  - **Who sees the name:** whoever asked and the organisers. The others in the pair or team read "Somebody is asked for this place. The organisers decide." - not whom, not by whom. The person asked for hears nothing
    before they are in, and nothing on their own pages says that anybody asked or was refused; they can still register alone.
  - **A refusal tells nothing either:** only one's own wishes count as "asked for already" or "the organisers did not add them". With somebody else's the answer is the same whatever name is written, by the page and
    by the personal link (`RegistrationTeammateControllerTest`). Two in one team may therefore ask for the same person; one yes answers both.
  - **Asked for twice by the same one is one wish:** the same account, or the same name with an account at most once (typed first and picked later, it gets the account). Two accounts of one name are two people.
    **Who was picked decides the answer, not whether the account may be kept:** for somebody who blocked whoever asks, went private or said "This is not me" it is the same answer and the same page as for anybody (`AskForTeammateTest`); a typed name is never compared with the accounts.
    **Accepted limit:** "This is not me" takes the account off every wish of whoever asked, those the organisers refused included. Picked once more after that, the person is asked for again instead of being refused. A person's own word weighs more than the same answer in a case that needs the refusal, the button and another try together.
  - **Taken back** by whoever asked, while it waits. After a no the place is free at once for anybody else; the same person again is refused with the sentence that says so. A name without an account that is only similar is not guessed at.
  - **It waits only while** (`TeammateWishWaits`) the round is ahead, whoever asked is still in that pair or team, and the person is not in it. So it ends by itself, and waits again when the organisers take the person out by an undo.
  - An account is kept by the same rule as in an answer (`namesToPick()`, never across a block, never said). "This is not me" takes it off; the name stays.
  - **The organisers answer in the sheet** (change `teamWish`, participants-spreadsheet.md): "Asked for" above the round's pairs or teams, the number on the round's tab and, where they come in, on the
    event's Overview ("2 teammates asked for"). No bell and no e-mail to them yet.
  - Two askers for the last place, or a yes when it was filled meanwhile, are decided under the event's participants lock, each with a sentence that says what happened.
  - Deleted with the answers 60 days after the event, with the account of whoever is asked for, with the row or the account of whoever asked, and **with the pair or team: one that is deleted in the sheet and brought back by the
    undo has no wishes any more**, whoever is in it asks again.
- **"See the form as people see it"** shows the questions with the template of the registration forms, every round ticked, without a form around them.
- **The last day for changes** ("People can change their answers until") is a field of the settings, there once the event has a question. A settings page opened
  before that does not send it, and then the day stays as it is.
- **Limits** are constants of `RegistrationQuestion`, all checked on the server, also against a request no form of ours sends: 10 questions
  asked, 30 kept with those put aside, 2 to 20 options (60 kept), 10 people, the lengths. Option ids are made on the server; an unknown one that
  is sent becomes a new option (organiser) or is refused (person).
- **"Pair or team" never has to be answered**: whoever still looks for a partner could not register. It belongs to exactly one round, of pairs or
  teams: whoever plays in two has two partners to name, and a question has one answer. A round made a solo one since asks nobody. Naming somebody registers nobody.
- **Whom it asks:** everybody, or the people of chosen rounds (`only_chosen_rounds`, a flag: with its last round deleted or moved to another event
  a question asks nobody, never everybody). Where people do not choose rounds everybody meets such a question and nobody has to answer it.
- **When:** at a new registration; with a round added later only what comes with that round, never what is
  answered already. Picking one's name from the organiser's list asks nothing; registering on one's own instead of that name is a new
  registration and asks everything. **An event without a
  date asks nothing**, as with the phone: there would be no day to count the deleting from.
- **"No answer" is no row** in `competition_registration_answer`, so an optional answer can be taken back. "No" and "0" are answers.
- **"I don't know yet"** is offered below a question that has to be answered, unless the organiser needs it at once (`may_stay_open`): people register
  before they have a partner or know their time. It is a row without any content, so three states stay apart: no row = not answered, a row without
  content = not known yet, content = answered. For the person it stays open (counted on the card, first on their page), a new round does not ask it
  again. What was written wins over the tick; the script lets only one of the two stand (`registration_question_controller.js`).
- **Changed by the person** (`ChangeRegistrationAnswers`) to the end of `registration_answers_until`, at the latest until the event begins. Only
  what they changed on their page is written: an organiser's correction stays. A question that has to be answered since they registered
  locks nobody out. An answer about a round given up later stays on the row until the registration ends.
- **The organiser changes a question:** a renamed option keeps its id, so the answers follow (asked before, see above); one left out is put aside when somebody chose it, else
  gone. A question is put aside (not asked, answers stay) before it can be deleted (answers go too). The kind never changes.
- **Without an account** the answers wait in `guest_registration.own_answers`. The confirmation refuses nothing, whatever the organiser
  changed meanwhile: answers to what is gone are dropped.
- **Who sees them:** the person and the event's organisers. `RegistrationAnswersCoverageTest` lists every file that touches one with its reason;
  Sentry gets none (`GenericObjectSerializer`).
- **Deleted** with the registration (cancelled, disconnected), with the account (also the account's name where others picked it; a typed name stays), and
  by `erase-participant-emails` 60 days after the event, or by the phone's rule at an event that lost its date.
- **Along with the person:** picking their name from the organiser's list, or an approval in the sheet, moves the answers to the row that stays; what is
  answered there wins.
- **A copy of the event** takes the questions that are asked, their offered options and rounds along, and no answer.
- **The forms:** "Questions from the organisers" is one card (`_registration_questions.html.twig`, a field = `_registration_question.html.twig`,
  its model `RegistrationQuestionForm`) in all four ways to register: with an account, at the choice of rounds, without an account, and with a
  round added later, also by the personal link. Below the rounds a question comes and goes with its round (`round_choice_controller.js`);
  without JavaScript all of them are there and each says its rounds. The page and the handler ask by the same rule (`RegistrationQuestion::isAsked()`,
  `GetRegistrationQuestionsTest`).
- **A refused form keeps every answer** and says everything at once, each mistake with its question's name. A form sent after the session
  ended and "keep me signed in" brought the person back answers 422 with all of it: one more tap sends it. Somebody signed out for good lands on the
  sign-in page and what they typed is gone: it is not kept in the session, because the names of others may be in it.
- **Marks that are all off send nothing**, so every field sends `own[<question>][asked]`: a missing one was not asked, an empty one is taken back.
- **"Your registration"** (`my_registration`, `/en/my-registration/<event>`, `MyRegistrationController`): the page of somebody registered with their account
  at an event that manages registration: their spot, wait or rounds with the payment (the same parts as the registration card), the way to change the rounds, their
  answers, until when these can be changed and whom to write to (`OrganisersContactUrl`: the organisation's page, also of the series, else the event's or the series' own address, else the event's page here). Always there, also after the
  last day. Without an account the personal link is that page, the answers a fold on it that stands open while something is not answered. The registration card, "Your events" and the e-mails lead
  there (`RegistrationPageIsLinked`; an online event without questions of its own stays as before until the end of February 2027). Until the event begins it offers what the
  card offers (`_registration_actions.html.twig`: the rounds, the name, cancelling), where people choose their rounds as long as one is ahead, and says until when
  (`RegistrationChangeWindow`); afterwards it is there to read, in the past ("You had a spot"). A
  round that began is closed and what is closed says so. Cancelling then gives back only what is ahead (`RoundRegistrations::keepWhatBegan()`, on the server for every way
  to cancel): the round that began and the registration stay. It
  names the pair or team they are in (`GetPersonsTeams`: the event's public names; one's own pair or team is whole, also with somebody they blocked), and so does the page of the personal link. Never cached.
  Typed answers are never lost without a word: leaving asks "Leave without saving?", and on the personal link, where every part has a Save of its own,
  saving one part asks before it loses what is typed in another (`docs/design-system/windows.md` "Leaving with something not saved").
- **Somebody leaves a pair or team** (`TeammateLeftNotifications`, kind `TeammateLeft`): whoever gives their own place back - cancelling, also by the personal link, or
  taking another name of the event - is told of in the bell of everybody with an account who stays: "Kim is no longer in your pair for Pairs at …", and
  one line "Kim is no longer in your pair or team for several rounds at …" for several rounds at once. It opens "Your registration". No push, no e-mail, nothing to the organisers, and nothing about what an
  organiser changes. Only rounds still ahead, never a draft or hidden event, and not yet the online events `RegistrationPageIsLinked` leaves out. The name is the one the event's pages
  show; across a block, either way, it is "Somebody".
- **Named as a teammate** (`GetNamedTeammates`, `TellNamedTeammates`, kind `NamedAsTeammate`): whoever is picked from the suggestions in the question for a
  pair or team reads one line in the bell, "Kim named you as a teammate", with the event and the round below. One per event and asker, ever, however often the answer changes; no push, no
  e-mail. Only when all of it is true: the event is public, the asker has a place in that round (who waits is said nowhere; without a choice of rounds a place at the event), the round
  is still ahead, no block between the two either way, they are not in one pair or team already, and the asker's is not complete without them. Otherwise nothing is sent and nobody is told why.
  "Names of other puzzlers" tells nobody: such a question may ask anything. The name is the one the event's pages show, built when the line is read.
  - **When:** the rows themselves say that something changed (`RegistrationPlacesChanged`, recorded by the participant, their entry in a round, the answer and the name), so no
    way to a place is forgotten; the worker looks at the event once, under the participants lock. An event without own questions records nothing.
  - **Taken back** while it is unread and the name is gone: another answer, the asker left, "This is not me". A block made later takes the line off the list and out of the count, whoever made it; so does an event that is
    a draft again or rejected, as long as it is. When the page has nothing to say about it any more (the round began, the asker waits again) the line leads on to the event.
  - Answers from before it went live stay silent until they are changed (`namedTeammatesToldSince`).
  - **"This is not me"** (`DeclineBeingNamed`) stands in one notice on "Your registration", which opens for whoever is named and not registered too, with the way to register. For
    anybody else it leads to the event as ever, so nobody can test whether they were named. It takes the account off every answer of that asker at the event; the name stays as it was
    written, for the organisers and the asker, who is told nothing. Kept by event and both accounts (`competition_registration_name_declined`), so it holds on another row of
    the asker and when they pick the same person again. Pressed late on an older page (the round began, the pair is complete) it works all the same, and at an event
    that is hidden meanwhile the same sentence stands on the events page.
  - The lines and the "not me" are deleted with the answers, 60 days after the event, and with either account.
- **Put together** (`round/put_together.js`, `round/put_together_window.js`): on the tab of a round for pairs or teams that a question asks about, one button makes the pairs and teams people wished for.
  Coral above the people without a pair on a computer, white among them on a phone, where "New pair" is coral already. "Put 4 pairs together", with nothing agreed "Check 2 pairs", else no button.
  - **The window lists everything, nothing happens before it is confirmed.** "They named each other" (or gave the same name, and it fits the size): ticked. "Only one of them named the other", different names for the pair,
    two who want the same person: not ticked, the organiser decides. More people than places stand there too, without a box: the organiser chooses and adds them by hand (with nothing else left the window only closes). "Wait for now", with the reason: not registered,
    not in the round, on the waitlist, with somebody else, a full team, several people of that name.
  - **A word that says there is no name yet is no name** (`givenName()`: "TBD", "?", "nevím", "未定"…, or nothing with a letter or number): two strangers who both wrote it have agreed on nothing, and no pair is called so.
  - **Who is meant:** the row of the account that was picked, else the only one with that name. A private or hidden player's account is not matched, only the name: a match would tell the organiser whose account it is.
  - **Only ever adds:** whoever is in a pair or team of the round stays there. Somebody can come into a team that has room. Nobody is put in twice: the later line says so and is left out.
    Where people do not choose their rounds, whoever answered is put into the round, too, and the window says it. Different names = the pair or team starts without one. A team with fewer people than places is ticked all the same: the line says "2 of 4 people so far".
  - Confirmed it is the sheet's own changes (`newTeam`, `place`), a group for each pair, checked by the dry run first, taken back by one undo. A pair or team somebody has changed since stays (another name, other people, a table, a result), and the message says which one, or how many. Who was also asked for on a free place there is answered by the same step (`teamWish`).
  - A team without a name is called after the first one in it ("Kim's team") in the sheet, only where a question asks about teams. It is a label: nothing is written.
- **The answers on it:** what is still open first, then what they answered. The page sends along what it showed (`had_own`), and only what differs is
  written. A question still open holds nothing back. After the last day the same as plain lines, always what is kept; nothing once they are deleted. The card
  counts what is open while it can be answered.
- **The participants sheet** (`RegistrationAnswersForOrganisers`, `registration_answers.js`) has a column per question on the People tab, those
  put aside switched off at first; a select that filters by "Answered", "Not known yet" and "Not answered yet" with counts, together with every
  other filter; and all of a person's answers in their panel. On a phone the cards say the answer the list is filtered by. A question that is not about
  somebody (none of its rounds) leaves the cell empty and counts them nowhere, as on their own page; nobody is waited for once the answers are deleted.
  The column of a pair or team speaks to the organiser ("“Pairs”: wants to puzzle with", `RegistrationQuestionLabels::forOrganisers()`, the export too), not to the person ("Your pair in “Pairs”").
  **The organiser corrects an answer there** (change `answer`, `SheetAnswerValue`, `answer_values.js`): typed or chosen in the cell, several lines and several
  options in the person's panel, everywhere also by a paste. The rules of the person's own page, with two differences: the last day for changes does
  not bind the organiser, and a question that has to be answered may be left empty. "Not known yet" can be set and taken away where the question offers it.
  An option put aside stays with whoever chose it, is called "M (no longer offered)" in the lists and cannot be chosen. What the person changed meanwhile is the sheet's usual conflict. Names of people and
  "Pair or team" are only read. The change trail of 90 days keeps that an answer changed, never the answer (as for the phone number).
  Names of others are text: whose account they belong to is not in the page's data. For "Put together" the state says at most which row of the event is meant, and never of a private or hidden player.
  **Whoever is in a pair or team** in every round of that question they are in is not asked any more, whatever they answered: the column has the name the pair or team has now, nothing while it has none,
  the filter and the counts in the settings say "In a pair or team already", the export "(in a pair or team)" (`answerNow()`, `RegistrationAnswersForOrganisers::inTeams()`). "Your registration" keeps what they wrote. **An event without questions has the state, the version and the
  export it always had** (`RegistrationAnswersForOrganisersTest`).
- **Changed since you last looked** (`CompetitionRegistrationChange`, `CompetitionRegistrationLook`, `GetChangedRegistrationAnswers`, `changed_answers.js`): "3 changed
  answers" on the People tab opens a window with who changed which answer, what it says now ("No answer any more" for one taken back), and when; a line opens the person at that question.
  For the event's organisers only: on no public page, in no log, in no push.
  - Written down is **that** somebody changed an answer themselves, never the old or the new words: answered later, otherwise, taken back, or another name for their pair or team. Not the
    registration itself, nor what an organiser corrects. Several changes of one answer are one line with the newest time, so an answer that was changed and changed back stands there too.
  - **Each organiser has their own last look.** The first one sets the start, so nothing from before is new to them, also when they become an organiser later: the sheet sends it by itself
    when it is opened (`hasStart: false`). After that a look is the window being opened (`participants_sheet_changed_answers`).
  - **Looking never empties the list while it is read** (`RegistrationLookTimes`): a look keeps two times, when they looked and since when changes are shown. Looks less than an hour apart are one
    visit and go on showing what changed since the visit before it, so a reload, a second tab and the window opened again show the same. The next visit starts at the last look of this one.
  - Where they are is in the sheet's state, never in its version: a look is nothing the other open sheets have to fetch.
  - A row that ends when its person goes on with another one takes its changes with it; the answers move, that they were once changed does not.
  - Deleted with the answers: 60 days after the event, with the registration and with the account; a look also with the organiser's account, and at an event that lost its date after 12 months.
    An event made into a series without keeping it loses both with its registration; a copy of an event starts without any.
- **Asking by e-mail** (`AnswerReminders`, `AskForMissingAnswers`, `SendAnswerReminder`, `ask_for_answers.js`): "Ask 6 people by e-mail" on the People tab opens
  a window with who gets the e-mail and what they are asked, who does not, and the e-mail itself behind "See the e-mail". One button for the whole event; it is there
  only while people can still answer: the event is public, its registration is ours, and the last day for changes has not passed. The window and the e-mail name that day.
  - **Asked for are** "I don't know yet" (always), a question that needs an answer and has none, and a question added after the person registered (where rounds are chosen: after
    they took the round). An optional question left empty is an answer, and the window says so. Of somebody the organisers wrote down themselves no such time is known: with an
    account an empty optional question counts as open, without one it does not. Whoever only waits for a place, and whoever is in a pair or team already, is not asked. A wish for a teammate is no question to anybody.
  - **Whom we write to**: the address of the account once it is confirmed (`email_verified_at`, again after a change), or the one a registration without an account confirmed. An address nobody confirmed may be a stranger's, and one the organisers typed is not known to be that person's: "Please ask them yourself".
  - **Once in 7 days, three times altogether** per person and event (`answers_reminded_at`, `answer_reminders`), whichever organiser presses. Kept on a removed row too and
    found again by the account, or by the name where there is none, since a registration given back leaves no address: rather one e-mail too few than one too many.
  - **"No more reminders from this event"** in the e-mail (`answer_reminders_refused_at`) counts for everybody with that address at the event. A spam complaint
    (`email_suppression.answer_reminders_complained_at`) stops these e-mails of every event and nothing else, not the claim invitations either, and theirs not these.
  - **The organisers never learn why** somebody is under "Please ask them yourself": not in the window and not in its JSON. An address that takes no mail from us is recorded and shown as asked like every other.
  - The e-mail goes through the queue, and everything is decided again when its turn comes: they may have answered, left, said no or moved to another address. It speaks their language, says that answers go to
    the page and not into a reply, and leads to "Your registration" or to the personal link.
  - When somebody was asked goes with the answers (60 days after the event) and with the account.
- **The export** has a column `question: <the question>` for each, after all others, as text. `(not known yet)`, `(not answered yet)`, `(in a pair or team)`, and an empty cell where
  it was not asked. The import knows the columns by the word before the colon and reads nothing from them.
- **The e-mails** of a registration hold a link to that page, also after the last day, never an answer. The one that asks for missing answers holds the questions.
- **"Who gets my data?"** lists the questions, also with an account.
- `competition.registration_has_own_questions` is true while the event has any question, put aside or not: without it registering and leaving
  run no statement for them (tested).

| Table | Holds |
| --- | --- |
| `competition_registration_question` | the question; its options as JSON (id, label, aside) |
| `competition_registration_question_round` | the rounds it is about |
| `competition_registration_answer` | one person's answer: text, option ids; one row per question and person |
| `competition_registration_named_puzzler` | somebody named in an answer: the name, and the account when picked from one |
| `competition_team_wish` | whom somebody wants on a free place of their pair or team: the name, the account when picked, who asked, the organisers' no, or whom they put in |
| `competition_registration_name_declined` | "This is not me": at which event, who named them, who they are |

## Import / export

The export of a **managed** event appends `registration_status`, `paid_at`, `checked_in_at` (event's zone) after
`participant_id`; every other export is byte-for-byte as before. The import knows the three columns and reads nothing
from them (no warning; "Not imported" on the preview) - statuses change on the site, never through a file, so an
exported sheet imported back changes nothing and never wipes a payment or a check-in. Where people choose their rounds
`paid` = nothing is owed; payments and check-ins of single rounds are not in the export. The statuses are columns of the
spreadsheet's People tab (participants-spreadsheet.md D10, Organiser tools above).

## Concurrency

`CompetitionParticipantsLock::key($competitionId)` - the participant import's key - is taken by **every write to an
event's participants, round entries and pairs/teams, and every round change that can delete or invalidate official
results**: the registration messages (`JoinCompetition`, `LeaveCompetition`,
`MarkParticipantPaid`, `UnmarkParticipantPaid`, `PromoteParticipantFromWaitlist`, `CheckInParticipant`,
`UndoParticipantCheckIn`, `ChangeCompetitionRegistrationSettings`, `ChooseRegistrationRounds`, `ManageRoundRegistration`), the imports (`ApplyParticipantImport`, the console's
`ImportCompetitionParticipants`), the participants spreadsheet (`ApplyParticipantSheetChanges` - every participant,
round entry and pair/team change it makes), `ConnectCompetitionParticipant`, the round changes
(`EditCompetitionRound` - category guard, `DeleteCompetitionRound` - incl. the web confirmation's hash check,
`DeleteCompetition`) and the official results writes (`RecordRoundResults`, `AdvanceQualified`, `AssignTableNumbers`).
The lock is held until commit (`LockUntilCommittedMiddleware`), so two registrations for the last spot never both get
it, and a guard's "no official result" check never races a result being recorded (the guards read the database under
the lock, never an entity a controller loaded before it).

A series in person that becomes an online one takes the lock of each of its editions (`EditCompetitionSeries`, `GetSeriesEditionIds`):
nobody registers a whole pair or team there while it looks for them. An ordinary edit of a series takes none.

The `competitionId` of these messages comes from the entity the caller was authorised on (the round's, the team's, the
participant's event) - never from the client - and every handler refuses an entity of another event (404).

**Guard:** `SerializedByLockMessagesTest::testEveryMessageTouchingAnEventsParticipantsTakesTheEventsLock` reads every
handler under `src/MessageHandler`: one that names `CompetitionParticipant`, `CompetitionParticipantRound`,
`CompetitionTeam` or `CompetitionRound` (entity or repository), writes one of their tables in SQL, or uses a service that
does, must have a message implementing `SerializedByLock` with exactly this key (checked on an instance with only
`competitionId` set) - or be listed in the test's `NOT_LOCKED` with the reason (players' own times and their round
links, round puzzles, stopwatches, table layout, publish, backfills, account deletion, a whole series' delete, the WJPF id
sync that waits on a remote call). Stale entries fail too.

## E-mails

`CompetitionRegistrationMailer`: reserved, waitlisted (with the position), paid, promoted - to the player connected to
the row, in the player's language, address via `PlayerAccountEmail`, button to `CompetitionDetailUrl::absoluteOf()` in
that language (an edition's own page). Main's conventions (`email_document`, preheader, generated text part,
`X-Transport: transactional`). Everything the organiser typed is escaped (`competitionName|e` before the translation's
markup, fee and instructions autoescaped / `nl2br`), payment instructions are labelled as the organiser's with the
"does not process payments" line. Where people choose rounds one e-mail lists all rounds of a submission with their state
(`competition_registration_rounds*.html.twig`), and one is sent per place given or payment marked. A round added to a
registration is said as an addition ("Your other rounds did not change"), never as everything they have
(`RoundChoicePlan::$keepsOthers`). Texts: `competition_registration.*` in `emails.*.yml`.

### A spot from the waitlist: the bell and the phone (2026-12-30)

Beside the "A spot opened up" e-mail somebody with an account gets a line in the bell and a push: "You have a spot at …. You were
on the waitlist." (`NotificationType::SpotGiven`, `SpotGivenNotifications`). Where people choose their rounds, a single round is
named, several are one line without them. It leads to the event page, like the e-mail.

- Told wherever the e-mail is sent, and when the organiser marks somebody on the waitlist as paid with "give a spot" (that e-mail
  speaks of the payment). Not told: a host who lets somebody in at an online event's door - they are there already.
- Nothing for a draft (its page answers 404; an event that is hidden later takes the line off the list and out of the count until it is public again), nothing once the event is over, and nothing for an organiser who gives a spot to
  themselves. No push when the spot is gone again before it is sent.
- Given, taken back and given again is one line, on top once more (`Notification::happenedAgain()`).
- **Its own switch** on Notification settings, "A spot from the waitlist" (`PushCategory::Waitlist`, on): a spot is easily lost when
  nobody reads the e-mail, so switching the other event news off does not silence it. On Android it arrives in the channel
  "Events and results" (`PushCategory::androidChannel()`): the apps in use have no channel for it.
- Tests: `SpotGivenNotificationsTest`.

## Edge cases

- Management **on**: rows already going hold a spot (reserved), possibly above the capacity - the counter shows it.
- Management **off**: the waitlist becomes going (removed waitlist rows too) and the people waiting are e-mailed;
  statuses stay for the next time.
- The event is over and no closing time was set: registration is closed; a picked name still connects.
- Capacity lowered below the spots taken: nothing changes; new registrations wait.
- Account deletion: the participant rows behave as today.

## Follow-ups (docs/TODO.md)

Statuses in the spreadsheet People tab, maintainer notifications (new registration, a paid registration cancelled, a
listed name picked on a managed event), a payment deadline / automatic release, verified e-mail before registering
(capacity abuse), offline-tolerant check-in, JSON-LD `offers` with availability, an internal "Register" button on series
edition cards, an additive API v1 hint that registration is managed on MySpeedPuzzling.
