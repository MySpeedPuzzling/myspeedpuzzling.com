# Event collections: the puzzles people bring

Design of record. Decisions by Jan 2026-12-17. Part of `types-and-look.md` (step 3), built separately.

## Why

A player asked (2026-09-20): at a meetup everybody brings a few puzzles and the group wants to choose what to solve from
exactly those. Until now this needed one member's temporary collection. 26 upcoming in-person events on 2026-12-17, 12 of
them with five or more attendees linked to a profile.

## Decisions

1. **Off until an organiser turns it on.** Turning it on asks two questions with **nothing preselected**; both must be
   answered:
   - Who can add puzzles? Organisers only / Chosen people / Attendees / Everybody signed in
   - Who can see it? Everybody who sees the event / Attendees only / Chosen people only
2. **Free for everybody**: turning on, adding, choosing.
3. **One event or a whole series.** A series' collection shows on every date; a date can have its own instead.
4. It is its own model, not a player's `collection`: that belongs to one person, needs a membership and goes with the
   account. An entry never counts as anybody's owned puzzle, and adding changes nothing in the player's collections.

## Rules

- **Who may what - one service, asked by every page, write and query.** Organisers = `CompetitionEditVoter::COMPETITION_EDIT`
  (and its series twin); attendees = `CompetitionParticipantGoing`; chosen people = one list for both questions. Whoever can
  add can also see. Nobody sees it on an event they can not see (drafts, unapproved).
- **Adding:** search, scan, or ticked puzzles of an own collection ("Add to event…"). Somebody who is not going yet is
  offered "I'm going" first where attendees add. Several people can bring the same puzzle: one card, all their names.
  At most 100 puzzles per person and event collection.
- **Removing:** own entries always, organisers any. Everybody signed in can report an entry (as event photos).
- **After the event:** adding closes when the event is over, the list stays. A series' list closes with the series.
- **Turning off** hides it and keeps the entries; turning on again brings them back.
- **Secret puzzles** (`SecretPuzzleAccess`): never offered or accepted from somebody who may not know them, never shown
  before the reveal; the refusal gives nothing away.
- **Privacy:** blocked players do not see each other's entries; private players are shown as in the event's participant
  list and the form says so before they add; masked rows carry no player id anywhere in the markup.
- **Marketplace at events stays the only "bringing to sell" concept** (`../marketplace/11-events.md`). When the same person
  marked their listing of this puzzle as brought, the card says "For sale here" and links to it. Nothing is stored twice.
- **Puzzle Picker:** "Pick one for us" opens the picker with this list as its source, for whoever can see it, free.
- Puzzle merge moves the entries (and the revert moves them back), account deletion removes the person's entries, the data
  download contains them, `IsPuzzleInUse` knows them.
- Wording: "Puzzles people bring" at in-person events; an online event's list is "Puzzles", nobody brings anything there.

## Status

| What | State |
|---|---|
| Model, access, organiser's switch, event page, adding, picker source | |
