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

## As built (2026-12-17)

**Data** - `event_collection` (one for a `competition` **or** one for a `series`, unique each; `enabled`, `who_can_add`,
`who_can_see`), `event_collection_person` (chosen people, at most 200, one list for both questions),
`event_collection_entry` (puzzle + player + added date, unique together, at most 100 per person). The row exists once an
organiser turned it on; off keeps everything. Nothing of it is a player's `collection`: no library page, no "owned" count,
no feed event, no notification, no API.

**One rule** - `EventCollectionView::canSee()` / `canAdd()` / `canAddOnceGoing()`, handed out only by
`Services\EventCollection\EventCollectionAccess` (`get()` for a page, `getForAdding()` for a write, `onEvent()` /
`onSeries()` for a page's section, `addableBy()` for "Add to event…", `assertManages()` for the settings). It always takes
the viewer's id, so a handler asks the same question as a page. Turned off, not for this viewer, a draft's and not there at
all are the same 404. A page that showed a list only some people may see answers `private, no-store`
(`EventCollectionCacheSubscriber`).

**Which one a page shows** - an event or date its own when that is on, else its series'. `hasEventCollection` rides on the
statement the page already reads; a page without one pays nothing, one with a list exactly two statements, signed in or
not: the collection with everything that decides about the viewer (also whether they manage the event -
`GetCompetitionPermissions::SQL` joined in), and its puzzles. However many entries there are, every page of it runs the
same number of statements (`DetailPagesQueryBudgetTest`), and `EventCollectionAccess` asks once per request.

**What each viewer gets** - `GetEventCollectionPuzzles` (the SQL rules in `EventCollectionSql`):
- one card per puzzle, the last added first, with everybody who brings it; 6 on the event's page, 60 per
  step on the list ("Show more" is a Turbo Frame that sends the next 60 alone; the step's puzzles are chosen first, offers and
  names are read for these only);
- a block in either direction hides the entry; the event's team still sees it (they look after the list), without a name;
- a private profile stands by name only when it is going to a public date - the list of participants names it there anyway -
  else "Hidden Puzzler", with no id, code or country in the markup. The adding page and the "Add to event…" window say
  which one it will be before anything is added;
- somebody who was going and is not any more brings nothing: their puzzles are hidden from everybody else until they are
  going again, they see a line about it and can take them off;
- a puzzle under `puzzle.hide_until` is on no list, not even its adder's, in no count, in no picker draw, not found by the
  adding page's search and refused word for word like a puzzle that does not exist - for the event's organisers too. A
  puzzle only a round keeps secret (`hides_everywhere` off) stays a normal puzzle here: it is public everywhere else, and
  refusing it at this one event would give it away.

**When it closes** - 36 hours after its last day began in UTC (the later of the event's last day and its last round), so
the day is over everywhere. Without a date it stays open. A series' list closes when all its dates are over and opens again
with the next one. After that the list stays; people can still take off their own.

**Pages** - the section `event_parts/_event_collection.html.twig` on the event, date and series page (an empty one only for
somebody who can fill it); `/en/event-puzzles/{id}` the whole list (never indexed); `…/add` type or scan, one tap adds (a
Turbo Stream replaces the one row), with an empty field the player's own puzzles there. Where attendees add, somebody who is
not going gets "I'm going" first. "For sale here" = the same person marked their published listing of the puzzle as brought
to this event (`sell_swap_list_item_event`) - it links to the offer and is never shown for a masked person.

**"Add to event…"** - the selection bar of the player's own collection pages. Free: without a membership it is the bar's
only action, and the checkboxes are there only while some event takes the player's puzzles (going, chosen, an organiser, or
with a puzzle of theirs already there; `?event_collection=` from the adding page offers that one too).
Its cost: one statement on the owner's own collection page (`GetEventCollection::around()`, from the player's own rows -
participations, chosen, entries, the events they edit - to the collections, each by its index), measured on a copy of
production with 967 lists at 3 to 8 ms.

**Speed** (measured 2026-12-17 on a production-size copy, 3,000 entries of 30 people, warm cache): the list's first 60 or
its last step 12-20 ms, the event page's six 12-15 ms, 30 people bringing the same 100 puzzles 21 ms, "Pick one for us"
from the list 12-40 ms; the existing Puzzle Picker sources run the same SQL text and pick the same puzzles as before.

**Organisers** - More → "Puzzles people bring" of an event, ⋯ of a series: `manage_event_collection` /
`manage_series_collection`. The switch, then both questions with nothing preselected; saving without an answer is a 422 with
the error at the question. Turning it on **again** asks again. The people are chosen below once an answer says so.

**"Pick one for us"** - `/en/what-to-solve-next?event_collection={id}`: the Puzzle Picker draws from exactly the puzzles the
list shows this viewer, whatever is on their own shelf, with every other filter working, and the card says who brings the
puzzle. For whoever sees the list, guests included (they get the tool, not the landing page); anybody else gets a 404.

**Around it** - reports (`event_puzzle`, docs/features/content-reports.md), a puzzle merge moves entries and its revert moves
them back, `IsPuzzleInUse`, account deletion, the data download (`event_puzzles`, docs/features/data-export.md). An event
that becomes a series itself hands its list to the series; as a date of a new series it keeps its own. Duplicating an event
does not copy the list.

**Tests** - `EventCollectionHandlersTest`, `GetEventCollectionPuzzlesTest`, `EventCollectionPagesTest`,
`EventCollectionPluralsTest`, and the surfaces in `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`,
`SecretPuzzleRoutesTest`. Seeding: `tests/EventCollectionSeeding.php`.

## Status

| What | State |
|---|---|
| Model, access, organiser's switch, event page, adding, picker source | built 2026-12-17 |
