# Organization collections: a club's puzzles

Design of record. Decisions by Jan 2026-12-18 (final). Part of the collections family (`types-and-look.md`, "Adding
together"); the organization side is `../organizations/README.md`.

**This repository is public**: the club below is described, never named. Fixtures and tests use made-up names.

## Why

A puzzle club owns 300+ puzzles and lends them to its members. In October we promised it "collections on organization
pages, with someone from the team managing them, lending included". Until now the club's two collections live on one
member's account as ordinary public custom collections (299 and 23 puzzles, both "My puzzles"), with 14 of the puzzles
lent out from that member's account. Everything counts as that member's own puzzles (Unsolved, Insights, "You own
this"), and nobody else of the club can add, lend or record a return.

## Jan's decisions (2026-12-18)

1. **A normal collection is attached to an organization.** `collection.organization_id` (nullable). One team member's
   account still holds the row (`Collection.player` stays required) - the **holder** - and the holder can be handed over
   to another team member. The collection shows on the organization page, and **the whole team** (creator +
   `organization_maintainer`, i.e. whoever has `ORGANIZATION_EDIT`) manages it: add, remove, edit the collection,
   select/move, scan in, lend and record returns. The team acts as "manage" through the one rule `CollectionAccess`.
2. **Attached puzzles are not the holder's own puzzles**: not in the owned count, Unsolved, Insights / Puzzle Picker "my
   puzzles", "You own this"… The rule stays in one place, `Value\OwnedCollectionItem`.
3. **Free**: no membership is needed to hold, attach or manage an organization collection.
4. **Lending = ask the club.** Anyone who can see the collection can "Ask to borrow" (the borrow-request flow of
   `../wishlist-availability.md`). The request goes to the club: any team member answers, every team member is notified.
   Loans show as "from <organization>" to borrowers and on public surfaces; any team member records a loan and its
   return. The holder's personal "Lent out" list does not mix in the club's loans.
5. **Who sees it**: the collection's own visibility (public / only the team / chosen people) stays in force, the team
   always sees it, and an organization that is a draft or not public hides its collections from everybody but the team.
   Organization pages have no public team list, so **nothing public names a team member** - no "managed by", no "Added
   by"; inside the team "Added by" shows as in adding together.
6. **Attach / detach / hand over** are in-app actions with messages of their own. Attach: the holder, who is on the
   organization's team. Detach: the team. Hand over: the team, to another team member.

## Decided while designing (2026-12-18)

| # | Decision | Why |
|---|---|---|
| O1 | Only a custom collection of the type **My puzzles** can be attached; its type is fixed while it is attached (the form does not offer it). The main collection never. | The club's puzzles are puzzles on a shelf: lending and asking need them to be at hand. Wishlists, To do and the other lists of a club are a later step. |
| O2 | **Two meanings of "owned" are kept apart.** `OwnedCollectionItem` (and `CollectionItem::countsAsOwned()`, `UserPuzzleStatuses`) = *the holder's own puzzles*: an attached collection is never that (`organization_id IS NULL` is part of the rule). *Puzzles at hand that the club lends* = a collection of the organization of the type My puzzles; only the club's lending and asking ask it (`Query\GetOrganizationCollectionLoans::onShelf()`, `GetBorrowCandidates::fromOrganizations()`). No value object of its own - two readers. | Decision 2 and decision 4 at the same time: every "my puzzles" reader follows the one rule by itself, while lending is asked explicitly. |
| O3 | The holder's personal tools are **off on an attached collection for everybody, the holder included**: sell/swap, "Your copy" (copies stepper, own fields, copy photos), shelf labels, "Mark as solved…", "Set a field…", "Copy to…", "Add to event…", default collection, Done. What an item already holds (own fields, photos, comment, copies) **is kept** and is back when the collection is detached. | The puzzles are the club's; the holder's private data must never show to the team or the public. Same as switching a collection to a type that does not count as owned. |
| O4 | The team = creator + maintainers, read from the same rows as `GetCompetitionPermissions` (pages: `organizationIds()` of the memoised statement, only asked when a collection has an organization; handlers: one statement asked afresh). Admins are **not** the team here. | One rule, nothing for normal pages, a right taken away while a page was open is refused. |
| O5 | What the team does: add (the adding page: search or scan, one tap) and remove one (the adding-together messages at level Manage), edit the collection (name, description, look, visibility, chosen people), **Lend** and record a **return**. As built these are one puzzle at a time from its card; selecting several (Move to… / Remove / Lend to…) is the next step (`docs/TODO.md`). Deleting an attached collection is refused: detach first. Comments stay the holder's (the card shows them, only the holder edits). | Jan's list. Deleting 300 puzzles of a club is one tap too many for any team member. |
| O6 | "Added by <team member>" shows to the team (and to the chosen people while the collection is shared, as in adding together), never to anybody else. An item added by the holder has no "Added by" (null = the holder). | Decision 5. |
| O7 | A club loan is a `lent_puzzle` row with **`owner_player_id` NULL and `organization_id` set** (unique per organization + puzzle), its transfers carry the organization too. The holder's own lists, counts and exports (`owner_player_id = holder`) never see it. | Decision 4: the holder's "Lent out" stays theirs; a hand-over of the holder changes nothing of the loans. |
| O8 | **Attaching moves the holder's open loans** of the collection's puzzles to the club, unless the holder also has that puzzle among their own puzzles (main collection or another own collection) - then it stays the holder's loan (we can not tell which box went out). **Detaching moves the club's open loans** lent from this collection back to the holder (a loan from before 2026-12-23 that does not say: of puzzles in this collection and in no other of the organization); refused (with a message) while such a puzzle is also lent out by the holder personally. A puzzle the holder borrowed from the club (O20) ends as returned - nobody lends to themselves (`endingOnDetach()`). The attach page says how many loans move. | Today's 14 loans are the club's puzzles; a loan is keyed on the puzzle, not on the item. |
| O9 | Sell/swap listings are **left alone** by attaching (they are the holder's, a listing is not tied to a collection). The attach page tells the holder how many of the collection's puzzles are on their sell/swap list. A sale removes a puzzle only from own collections (`OwnedCollectionItem`), so it never takes a puzzle off the club's collection. | Nothing is deleted behind anybody's back. |
| O10 | An attached collection is **never a default collection**: attaching forgets it as the holder's default; `Player::changeDefaultCollection()` refuses it. | `CollectionPreselection` stays safe. |
| O11 | **Free** (decision 3): nothing on an attached collection asks for a membership - the team's adding, removing, selecting, lending, the chosen people's levels (`CollectionAccess::sqlLevel()` counts them without the holder's membership), editing the look and the people. Creating a custom collection still needs one; a club whose members have none can not start a collection yet (open question below). | Decision 3. |
| O12 | **Visibility for anybody outside the team**: the organization must be publicly visible (`IsOrganizationPubliclyVisible`: approved, not rejected, not a draft), then the collection's own visibility rule applies. Inside the team: always. | Decision 5. |
| O13 | **The holder is never shown outside the team.** The collection page names the organization (logo, name, link), never the holder; "Solved by <owner>" is off; the holder's library, profile and API v1 list attached collections **only to the holder** (with the organization's name). | Showing it on the holder's profile would tell who is on the team. |
| O14 | **Borrow requests to the club**: `borrow_request.owner_id` and `borrow_request_item.owner_id` become nullable, a club request has `organization_id` instead (FK cascade with the organization - never with an account). The candidate rule gains an organization leg in `GetBorrowCandidates` (any puzzle of a collection of the organization the asker may see, not lent out by the club, never secret - not limited to the asker's favorites or wishes: the club offers its shelf). "Ask to borrow" is the selection bar's only action for a signed-in visitor of a club collection. Every team member gets the existing `BorrowRequested` notification and e-mail (their own e-mail switch); any team member answers; the asker learns "<organization> answered". "I don't have it any more" offers no removal (that would take the puzzle out of the holder's own collections). | Decision 4. The chat opened by a yes is with the team member who answered: by answering they choose to talk to the asker - the only place a team member is named to somebody outside the team. |
| O15 | **Holder leaves the team** (removed in the organization's form, through `RemoveOrganizationMaintainer` or the internal API): each of the organization's collections they hold is handed over to the first one left on the team - the creator, else the maintainer with the lowest id (`OrganizationCollectionHolders::afterTeamChange()`). **Account deletion of the holder**: handed over the same way before the account's collections are deleted (`beforeAccountDeleted()`, first thing in `DeletePlayerHandler`); deleted with the account only when nobody else is on the team (the club's loans stay, they belong to the organization). | Decision 6: the collection stays the club's. |
| O16 | **Hand-over** moves the collection, every item (`collection_item.player_id`), the chosen people (`collection_viewer.owner_id`) and resets the library position. Items the new holder added become theirs ("Added by" gone), items of the former holder become "Added by <former holder>". **The former holder's private data on those items is deleted**: own field values and copy photos (objects removed after commit). The hand-over page says so before it happens. | The private data must never reach the new holder; keeping it hidden for ever would be data nobody can see or delete. |
| O17 | An organization with collections or club loans can not be deleted (it is not empty, P4 of the organizations README): detach and record the returns first. | Nothing goes missing by accident. |
| O18 | Loans of the club send **no notifications** in this step (lent to you, returned…): the hand-over happens in person; the borrower sees the loan in Borrowed as "from <organization>". | Every lending notification names a player as the owner; a club variant is a step of its own. |
| O19 | API v1: attached collections are left out of every other player's lists; the holder's own reads follow the same visibility rule (O12). An `organization` field (`{id, name, slug}`) for the holder is left for a later step - no client asks for it yet. | Consistent with O13, nothing new to keep stable. |
| O20 | **A team member may borrow a club puzzle themselves** (2026-12-22): "Borrow it myself" beside "Lend", until somebody is picked. Only a club's loan: `LendBorrowParticipantParser::parseAnybody()`; every personal lend, borrow and pass keeps `parse()`, which refuses oneself. It never takes a puzzle from whoever has it: out already = refused with who has it (`lent_out_already`, also a typed own #code, checked in the handler), the window does not offer it. "Pass on" of a puzzle that is out hands it to the next one, and the window says so first (`whoHas()`, the same name as the "Lent to …" badge). | The lender is the club, so whoever records the loan can be the borrower. |
| O21 | **No player's words on a club's collection** (2026-12-22): never "My puzzles - I have them at home". Its page, form and the holder's library row say "Collection of <organization>" / the organization's name in place of the type; "Only me" reads "Only the team", "Only people I choose" reads "The team and people we choose". | The type is fixed and says nothing there (O1); "me" would be the holder. |
| O22 | "Our puzzles" stands **right under the organization's description**, before its events (2026-12-22); outside the team a collection without puzzles is left out, and with none the section is not there. | The shelf is what members come for; an empty one offers nothing. |
| O23 | **Librarians** (2026-12-22, optional): the team may choose people who look after **one collection** - add and remove puzzles, lend (also to themselves), take back, edit name, description, icon and colour. **Not theirs**: who can see it and the people chosen for it, choosing librarians, hand-over, detach, answering borrow requests (those go to the organization, unless the team says otherwise: O30), its events, its other collections. Nobody chosen = the team alone, as before; the team always keeps its rights and can not be a librarian of its own. They see the collection whatever its visibility, also of a draft organization, and read "Added by" like the team - never who holds it (O13, also not in a refused removal or in the API's `solves`). **Of the club's loans they act on, and read the borrower of, only those of their collections**; of any other puzzle that is out they read "Lent out - the team records the return", without who, since when or the note. A borrower private to them, or with a block between the two, stays unnamed, and so does the loan's note (it may name them); the return works all the same. "Lent to before" offers them only people whom their collection has lent to. Only the team sees who the librarians are. They may stop themselves. Rows stay with a hand-over and go with a detach or the account, when the person joins the team (else the rights would be back the day they leave it), and a collection being attached starts with none. Nobody is notified (like O18 and chosen people). | A club wants more hands on the shelf without handing out the organization. Visibility stays with the team: it decides what the club publishes. |
| O24 | **A club evening on a phone** (2026-12-22, UX review): one hand holds the puzzles. A card's last row holds what to do with it (Lend / Returned / "Pass on" / Ask to borrow, 44 px on phones) and, for whoever lends, "Lent to <name> · 3 Dec" and the loan's note - **never for a member or a guest**. A loan or a return changes only that row: the page keeps its place, search and filters, and says "<puzzle> is lent to <name>." "Who borrows it?" offers the people the club has lent to before (`GetOrganizationBorrowers`: blocked ones left out, private ones by code), then favourites; a typed name stands below the real players. A #code nobody has is said in the open window. "All / Free now / Lent out" is for everybody signed in. Handing over and taking out ask first, and say what happens to the librarians. | A reload to the top after every loan lost the place and named nobody. |
| O25 | **One team, one answer** (2026-12-30): an ask keeps **who on the team answered** and when, and the request's page says it to the team alone ("Answered by Eva · 3 Jan"; no name for a deleted account, a private person or a block with the reader, nor for answers from before). The asker goes on reading the organization's name only, **and is told even when a block stands between them and whoever answered** - only the chat stays shut. Whoever answers second reads that nothing was saved, and how it stands. A yes has its own "Lend to …" with the asker filled in, from the collection the ask came from. The bell offers "Answer" only while a puzzle waits. | Several people get the same ask: they answered twice, thanked for nothing, and had to find the puzzle and type the name again. A silent block told the asker nothing at all, for a reason that was not the organization's. |
| O26 | **One place for what people ask** (2026-12-30): the page "Lending" of an organization (`/organizations/{slug}/lending`), for its team alone. In the order of a club evening: **To answer** (a row per request, the longest waiting first), **To hand over** (a row per puzzle somebody was told yes for, the longest waiting first here too, "Lend to …" with the asker filled in), **Answered lately** (30 days, five and "Show 3 older"). A part with nothing in it has no heading. A puzzle that is out reads "Lent out right now" and has no "Lend", here and on the request's page; two people who want the same one are told as "2 people asked for this". Names of people are plain words, "Open the request" and the rows of the last part lead to the request. The number waiting stands beside the links on the collection's page and at "Our puzzles", not in the ⋯ menu. Librarians get in with the loans (O23: requests go to the organization). Nobody marks an ask as "mine": whoever answers second is told (O25). | The asks of a club lay in every team member's own "Asked of me", between their private ones, and a yes nobody recorded was seen by nobody. |
| O27 | **What is out, in one list** (2026-12-30): the tab "Lent out" of the page "Lending", over all the organization's collections, the longest out first. A row: the puzzle, who has it since when ("26 days", never red: the club sets no term), the note, **Returned**; "Pass on" and "Open the puzzle" behind ⋯. Search over puzzle, brand, borrower and note; the order and, from two collections on, one of them. **"Returned" asks nothing here**: the row stays until the page is left and has an Undo that brings the very same loan back (`../undo.md`). A card on the collection's page keeps its question. A librarian has this tab alone, with the loans of their collections and private borrowers unnamed (O23). | After a club evening somebody goes through a pile of boxes: one place, one tap each, and a wrong tap must not cost the note. |
| O28 | **Who had it, and when** (2026-12-30): the tab "History", the latest first, 60 a page, over all collections or one of them; and "Lent 5 times" on a card opens the same for its puzzle (not while it is out for the first time: the card says who has it). "Times" = how often it was given to somebody, passing on counts. No end in time. **What is not known is said, never guessed**: "3 Dec, return not recorded" (the collection left while it was out), "until 3 Jan, start not recorded" (lent before the organization had it). A deleted account reads "A former borrower", the days and the count stay. The team can take a **typed** name off the whole history on that person's wish, once nothing is lent to it (until then the line is grey: "Record the return first"): no way back, so it asks first. Notes are not in it, a return deletes them. A librarian reads what was lent from their collections, private borrowers unnamed (O23); what was lent before the hand-overs kept their collection is the team's alone. | "Who had this one, a piece is missing" is asked months later. Somebody without an account can not delete it, so the team does it for them. |
| O29 | **On the wishlists of followers** (2026-12-30): a switch per collection on its "Manage" page, off, for the team alone. On: whoever follows the organization reads "In the collection of <organization>" with "Ask to borrow" under a puzzle on **their own** wishlist, and can filter by it. Only what they may ask for by O14 (a private collection stays the team's, a shared one its chosen people's), nothing they own, have borrowed or have asked for already; lent out is said, never to whom. **A visitor of a public wishlist is told nothing**, not even a number: it would tell whom its owner follows. Following and the switch decide what is named, not who may ask: a request from a page opened before still goes through. What can no longer be asked for gets one sentence, the same for every reason and for an id that never was, in the window. Sent from the window, the list under it stays at the row with its filters. Handing over keeps the switch, taking the collection out turns it off. | People wish for a puzzle that stands on a shelf they could borrow from, and nobody walks through a list of hundreds to find out. Off until a team wants the requests. |
| O30 | **Librarians answer requests** (2026-12-30): a switch per collection on "Manage", under "Librarians", off, for the team alone. On: the collection's librarians read and answer what is asked for from it, beside the team. **What the asker was told decides**: the ask window says "The team and the librarians of this collection read your request" (also while nobody is chosen yet) and each puzzle of the request keeps whether it said so - turned on later, nothing asked before opens; turned off, everything is the team's alone at once, open requests too. A librarian reads **their puzzles of the request and nothing that says there are more**: its page, the tab "Requests" with its number, the bell, the push, the e-mail. The note is one for the whole request and is read. A block in either direction hides the request from a librarian and sends nothing, stricter than for the team; librarians never stand in for a team nobody of which can read it. They answer **in the name of the organization**: the asker is told no person, the librarian reads the organization's name where somebody else answered, the team reads who it was. **Their yes opens no chat** - a volunteer decides themselves whether to show their name: "Write to Anna" is the main button then, with "Anna then sees your name" under it, and the asker reads "… will get in touch with you about the hand-over" until there is a chat; "Lending" says "Nobody has written to them yet" as long as that is so. "Lend" only from a collection they look after. Taken off as a librarian, the row in the bell stays and leads to the same 404 as for somebody who never was one. |
| O31 | **Several puzzles at once, of organizations too** (2026-12-30): "Ask to borrow" for ticked puzzles of the wishlist gives a puzzle that no person can lend to an organization the asker follows that has it (O29's switch and rules), the fewest of them. **People first**: a puzzle somebody they follow can lend is never offered an organization on the sheet, so the sheet of everybody else is to the byte what it was. An organization has a group after the people: who reads the request (O30), the puzzles, one note; a puzzle moves to another organization that has it, never between a person and an organization. One request each, as before. |

## Open questions (for Jan)

- A club without a member with a membership can not create its first collection (custom collections need one). Attach a
  free player's main collection? Or let the organization create a collection directly?
- Club loans send no notifications yet (O18).
- Moving between a club collection and the holder's own collections, and between club collections of different holders,
  is not offered (O5) - remove and add instead.

## As built (2026-12-18; words, lending, page place and librarians 2026-12-22)

**Librarians (O23).** `collection_librarian` (collection, player, unique pair, both CASCADE; `CollectionLibrarian::MAX_PER_COLLECTION`).
The rule is `CollectionAccess`: `isTeam()` | `isLibrarian()` = `looksAfter()` on pages, asked by controllers through
`CollectionVoter` (`LOOK_AFTER` = team or librarian of this very collection, `GOVERN` = team); `levelNow()` and
`isLibrarianNow()` in handlers. `isLibrarian()` costs no statement: it reads the viewer's permissions
(`GetCompetitionPermissions`, kind `collection`) that `isTeam()` has loaded. `LendOrganizationPuzzles` carries the collection lent from: a librarian lends only what is in
it. **Whose loan it is**: a loan keeps the
collection it was lent from (`lent_puzzle.collection_id`, SET NULL; set by every lend from a collection's page and by
attaching, changed when it is handed on from another collection, cleared by detaching) and is that collection's - also
once the puzzle is taken off it. One that does not say (lent before 2026-12-23) is a librarian's when, at the moment it
began (`collection_item.added_at` ≤ `lent_at`), the puzzle was in a collection of theirs and in no other of the
organization, else the team's. `GetOrganizationCollectionLoans::sqlIsLoanOfLibrarian()` is the rule;
`open(…, $librarianId)` / `whoHas(…, $librarianId)` / the lend and return handlers ask it. The people a librarian is
offered (`GetOrganizationBorrowers::before(…, $librarianOf)`): those a hand-over **recorded**
as going out of this collection (`lent_puzzle_transfer.collection_id`, written by every lend, pass and return of a club's
loan, SET NULL: the history outlives the collection). Nothing is guessed from today's shelves - a loan lent from A and passed
on from B's page told B's librarian A's borrower - and a hand-over from before that names no collection and is the team's
alone. A merge of puzzles moves the row and keeps its collection. A puzzle taken off the collection while it is out has no
card: `takenOffWhileOut()` lists it below the list, with "Returned", for the team and the librarians. The team also finds there,
on every collection of the organization, the loans that name no collection and whose puzzle is on none of its shelves: nothing
else shows them (an organization without any collection has no page for them). A puzzle a competition keeps secret since it was
lent stands there as "Secret puzzle" for everybody but its organisers, without its id, and its return is answered with the whole
page and without its name (`SecretPuzzleAccess`); a card in the list itself names it, like every collection does. Lending locks the
collection (`IdLock`) before the loan and reads it again, so nothing is lent from one just taken out of the organization;
a return draws that place again (`_off_the_list_changed_stream`). Everybody who adds somebody to an organization's team calls `CollectionLibrarians::teamChanged()`.
`EditCollectionHandler` saves only name, description and look for them. Messages `AddCollectionLibrarian` / `RemoveCollectionLibrarian` (by the
id of the entry, so a masked librarian's row carries no player id) / `StopLookingAfterCollection` (themselves); the team chooses on
the collection's "Manage" page (`organization_collection`, section "Librarians", linked from the quiet line "Looked after
by the team …" on the collection page). A librarian finds the collection under "Collections you look after" on their own
library (`GetCollectionLibrarians::lookedAfterBy()`, one statement). `CollectionLibrariansTest` tries every write route as a
librarian of another collection, as a former one and (the control) as the team - a new write route goes in there.

**Data.** `collection.organization_id`, `lent_puzzle.organization_id` (unique with `puzzle_id`), `lent_puzzle_transfer.organization_id`
(SET NULL), `borrow_request.organization_id` + `borrow_request_item.organization_id` (CASCADE with the organization),
`owner_id` of both nullable; `borrow_request` unique per send + organization, `custom_borrow_item_one_waiting_club` = one
waiting ask per asker + organization + puzzle. The new foreign keys are nearly always NULL: partial `custom_*_fk_organization`
indexes instead of Doctrine's (`docs/database-indexes.md`). Migration `Version20261218082820`.
The librarians, `lent_puzzle.collection_id` and `lent_puzzle_transfer.collection_id`: `Version20261223025238`.
`borrow_request_item.answered_by_id` and `.collection_id` (both SET NULL, NULL on every ask of a player, partial
`custom_borrow_item_fk_*` indexes): `Version20261229222833`.

**The rules.** `Value\OwnedCollectionItem` adds `organization_id IS NULL` (SQL) and `in(type, ofOrganization)` (PHP) -
`OwnedCollectionItemTest` keeps both equal. `Services\CollectionAccess` gained the team leg: `isTeam()` (pages,
memoised `GetCompetitionPermissions`), `isTeamNow()` / `managesNow()` (handlers, read afresh), `levelNow()` = Manage for
the team, `canView()` / `canAdd()` / `canRemove()` / `seesWhoAdded()` take the organization **as required arguments**
(a caller that forgot it would show a draft organization's collection), `sqlLevel()` counts chosen people of an
attached collection without the holder's membership.

**Writes** (each its own message): `AttachCollectionToOrganization` (holder on the team, type My puzzles, moves the
holder's open loans of puzzles only in this collection, forgets the default), `DetachCollectionFromOrganization` (team;
moves the club's loans back, refused while the holder lent the same puzzle personally), `HandOverOrganizationCollection`
(team → team member; `Services\OrganizationCollections\OrganizationCollectionHolders::handOver()` moves items and chosen
people, deletes the former holder's own field values and copy photos on them, "Added by" follows),
`LendOrganizationPuzzles` (team, only puzzles on the shelf - `GetOrganizationCollectionLoans::onShelf()`), return =
`ReturnLentPuzzle` (the team may return a club loan). Adding and removing = the adding-together messages
(`AddPuzzleToSharedCollection` / `RemovePuzzleFromSharedCollection`, `IdLock`), editing = `EditCollection`
(`managesNow()`, type fixed, no default). `DeleteCollection` is refused while attached (`still_attached`),
`DeleteOrganization` while the organization has collections or club loans. `EditOrganization` /
`RemoveOrganizationMaintainer` call `afterTeamChange()`, `DeletePlayerHandler` calls `beforeAccountDeleted()`. Puzzle
merges key club loans on organization + puzzle and club asks on asker + organization + puzzle.

**Asking the club.** `GetBorrowCandidates::fromOrganizations()` (public organization, asker not on its team, a collection
the asker may see, never a secret puzzle, lent out flagged); `AskToBorrowPuzzles::$puzzlesByOrganization` → one
`BorrowRequest::ofOrganization()` per organization; every team member except the asker and anybody with a block either
way gets `BorrowRequested` + the e-mail (`SendBorrowRequestEmail::$recipientId`, `club_*` texts); any team member
answers (`AnswerBorrowRequestHandler::replier()`), the asker's "answered" and "expired" notifications carry no actor and
read the organization's name (`GetNotifications`), "I don't have it any more" removes nothing, a yes links to the
organization's collections to lend from there. `CloseBorrowRequestWhenLent` closes club asks on a club loan. Borrow
requests list `organizationName` (`BorrowRequestOverview::counterpartDisplayName()`). The team's words name the
organization: the bell row and push say "… would like to borrow a puzzle from <organization>"
(`borrow_request.notification.requested_club`, `GetNotifications` column `borrow_organization_name`), the answer page
says "The organization's collection has these puzzles" (`organization_collection.ask.team_items`, `not_owned`,
`team_hint`) and the chat a yes opens says "… from the collection of <organization>" (`borrow_request.chat.yes_club`).
A puzzle the club has lent out shows "Lent out right now" instead of "Ask to borrow" to anybody who may ask
(`GetOrganizationCollectionLoans::lentOut()`, never to whom), and the team's return button reads "Returned"
("Back in the collection of <organization>").

**Librarians answer (O30).** `collection.librarians_answer_requests` (`LetLibrariansAnswerRequests`; a hand-over keeps it, `Collection::detach()`
turns it off) and `borrow_request_item.librarians_read`, what the asker was told: the window sends back what it said, and the
handler keeps it only while the switch is on (`AskToBorrowPuzzles::$librariansReadFrom`). **One rule in SQL**,
`ClubsAskSql::isForLibrarian()` - both flags, asked from the very collection, still the organization's, a librarian of it now, no
block either way, not their own ask; it says nothing about the team, so whoever reads asks `sqlOnTeam()` first. Pages embed it
(`GetBorrowRequests`, `GetOrganizationAsks`, `GetNotifications`), handlers ask `GetLibrariansAsks`: `toldAbout()` for the ask, `itemIds()`
for the answer, the chat and the e-mail. An answer to another puzzle of the request is ignored without a word.
`GetOrganizationAsks::waitingFor()` is null for a librarian who answers none: no tab, no page. Canary: `LibrariansAnswerRequestsTest`.

**On the ask sheet (O31).** `BorrowAskSheetBuilder` asks `fromFollowedOrganizations()` for the puzzles its plan left over, and only then: no
statement more where people can lend all of it. `BorrowPlanBuilder::planOrganizations()` picks the fewest. The form sends
`organizationAssignments`, `organizationNotes`, per puzzle `collections` (the collection it is asked from) and `librariansReadFrom` (what
the group's sentence said). Test: `OrganizationsOnAskSheetTest`, its `golden/` file is the sheet without organizations.

**Lending (O26).** `OrganizationLendingController` (the team, or a librarian who answers: O30, else the 404 of an organization that is not there;
admins are not the team) reads `GetOrganizationAsks::shownOn()`, one statement split into the three parts by `OrganizationAsks::of()`; `waitingFor()`
is the number, over the same condition (`shownTo()`: whoever the reader blocks and the reader's own asks are left out). What both
this page and the request's page say of an answer - who is not named to the reader, when, where to lend from - is `ClubsAskSql`. A
puzzle a competition keeps secret by now has no name, id or picture there and comes last in its request. An ask lasts 30 days (`ExpireBorrowRequestsHandler` closes a
yes too), so nothing piles up in "To hand over".

**Lent out (O27).** `OrganizationLentOutController` reads `GetOrganizationCollectionLoans::everyOpen()`: `lent_puzzle` alone, never the
hand-overs, so it says the same as the cards. `LoansDeskAccess` says who opens it and with which collections (the team: all; a
librarian: theirs; anybody else the 404). Every row is in the page and `collection_filter_controller.js` searches, sorts ("Latest" =
`latest`) and shows 50 at a time; to that script a row is its **loan** (`data-puzzle-id` holds the loan's id), so a secret puzzle leaves
no id in the page. "Returned" and Undo (`organization_loan_returned`, `organization_loan_put_back`) answer through `LentOutAnswer`: the
row and the tabs' numbers are drawn again. "Pass on" is the lend window with `?lent_out_row=<loan>`, which then draws that row.

**History (O28).** `GetOrganizationLoanHistory` reads `lent_puzzle_transfer` (a return deletes the loan): one entry per person who had a
puzzle. The next step of the same organization and puzzle ends it when it is a pass or a return **from that very person** - also
when it names another collection of the organization, a puzzle in two of them may be handed on from either. Open loans without a
step here (lent before the collection was attached) come from `lent_puzzle`. Whose entry a librarian reads is the collection of
its own step. `times()` = the entries per puzzle, one statement for a whole list, so a card says what its window lists
(`ResolveCollectionRows`, the card's stream). `RemoveBorrowerFromHistory` empties the typed name on both steps
(`LentPuzzleTransfer::borrowerNameRemoved()`), which is what a deleted account leaves; the row is shared with a player who
passed the puzzle to that person, whose own history then names nobody there either. No table, no migration.

**Who answered (O25).** `BorrowRequestItem::answer()` keeps `answeredBy` for an organization's ask only; a loan recorded
while the ask still waits is its answer (`markLent()` from `CloseBorrowRequestWhenLent` - whoever recorded it for the club,
not a borrower passing the box on). `GetBorrowRequests::forViewer()` selects it on the request's page and **only in the
answering role** (`clubsColumns()`, `ClubsBorrowAnswer`, `_answered_by.html.twig`), masked like "Added by"; lists and the
asker's own page never select it. `AnswerBorrowRequestHandler` returns a `BorrowAnswerOutcome`: `tooLate` = somebody was
faster or the asker took it back, said in place of the thanks. The ask carries the collection it was made in
(`AskToBorrowPuzzles::$collections`, kept only when `fromOrganizations()` lists it for this asker); "Lend to …" opens
`organization_collection_lend?request=<id>` from it while it still holds the puzzle, else from the organization's first that
does, else the page links to the collections as before. The window takes the asker from the request (`forViewer()` decides who may
read it) and afterwards the request's page is loaded again in place. Bell: `GetNotifications` column `borrow_is_settled`.
Measured on production 2026-12-29: the notifications list's borrow branch 0.38 ms before, 0.30 ms after (its reader had no
club ask, so the new `EXISTS` did not run there); the collection to lend from 0.09 ms (`custom_collection_fk_organization`).

**Pages.** Collection page (`collection_detail`): the organization instead of the player header (`_belongs_to`), no
holder named outside the team, holder's tools off (`own_collection_page` is false for an attached one), the page's
buttons Edit and Manage for the team, `_how_to_borrow` for everybody else (a guest: "Sign in to ask for a puzzle."), a card's last row `_card_loan` (team: who has it
since when, the note, Lend / Returned / Pass on; signed-in outsider: Ask to borrow), the club's loans
`GetOrganizationCollectionLoans::open()` - read only for whoever lends, `club_lent` (ids alone) for whoever asks. Not visible = the same
"collection not found" redirect as any other (no private page naming the holder). `organization_collection`
(`/en/collection/{id}/organization`): attach (what it does, loans moving, listings), manage (who keeps it - team only,
hand over, take out). `organization_collection_lend`, `organization_collection_return`, `organization_collection_ask`
(modals). **A loan and a return answer with `_loan_changed_stream`** when Turbo asks (the lend form: `Turbo-Frame:
modal-frame`; the return form sits on the card): only `#organization-loan-<puzzle>` is replaced, so nothing else of the
card is computed again; `organization_loan_controller.js` sets the card's `data-lent`, runs the filters, gives the focus
back once the window has gone and writes the message into `#organization-collection-status` (`role="status"`). Without
JavaScript both redirect with a flash. A refused form is the window again with 422, everything typed kept. **A window open
while the loan changed** (lent, returned, passed on by somebody else) is refused with `lent_out_already` and drawn again as things
are: it carries `drawn_with`, the loan's latest hand-over (`ClubLoanHolder::$state` - an id that names nobody), which
`LendOrganizationPuzzles::$seen` hands to the handler; one changed puzzle refuses the whole save. **One writer at a time**
(`ClubLoanLock`): lending, passing on, returning, attaching and detaching lock per organization + puzzle and read the loan again
under it; the order of locks is always the collection (`IdLock`), then the loans, sorted. Players' own loans take no lock. **Who borrows
it?** in the lend modal is multiscan's person
picker (`multiscan_picker_controller.js`, mode `person`): people the club has lent to before and the team member's favourites at once, players while typing
(`player_search_autocomplete`), anything else typed is a #code or the name of somebody without an account; "Borrow it
myself" is a second submit button (`borrow_myself`), for which the controller puts the team member in the picker's place. Edit form: "Belongs to an organization…" link. Organization
page: section "Our puzzles" (`organization/_collections.html.twig`, in `.ev-org-intro` with About) - the collections ride on the `bySlug()` statement
as JSON (`OrganizationCollectionLink`), filtered by `canView()` in PHP: **no statement more** for a guest or a page
without collections. A full box shown as one card (`collections/_box_card.html.twig`) counts the club's loans for whoever lends, and the
count follows a loan.

**API v1.** Attached collections are left out of every other player's lists (`GetPlayerCollections*` exclude them for
non-holders); the holder's own reads pass the organization to `CollectionAccess`. No `organization` field in the
answer yet (left for a later step, O19).

**Tests.** `OrganizationCollectionHandlersTest` (attach, team adds/removes free, lend + return by another team member,
loans moving both ways, hand-over, holder leaving, delete refusals, asking + answering), `OrganizationBorrowAnswersTest` (O25), `OrganizationCollectionCanaryTest`
(guest / stranger / team on the organization page, collection page, holder's library, API v1; draft organization;
team-only collection; a chosen person's "Shared with you", which names the organization and never the holder),
`OrganizationCollectionLendTest` (picker, typed code and name, borrowing it oneself, the streams against the page's own row, a refused code), `CollectionFilterScriptTest` (focus, count and words after a loan), `LendBorrowParticipantParserTest`, guard tests `OwnedCollectionItemTest`, `CollectionItemReadersAreClassifiedTest`,
`PuzzlesOnAListAreNotOwnedTest`.
