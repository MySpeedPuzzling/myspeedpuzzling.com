---
paths:
  - "src/**/*OrganizationCollection*"
  - "src/**/OrganizationCollection/**"
  - "src/**/OrganizationCollections/**"
  - "src/**/OrganizationLending/**"
  - "src/**/*OrganizationL*"
  - "src/**/*OrganizationPuzzle*"
  - "src/**/*OrganizationBorrow*"
  - "src/**/*OrganizationAsks*"
  - "src/**/*Librarian*"
  - "src/**/*Club*"
  - "src/**/*BorrowerFromHistory*"
  - "src/Entity/LentPuzzle*.php"
  - "src/Services/LoansReturning.php"
  - "templates/organization_collection/**"
  - "templates/organization_lending/**"
  - "templates/organization/_collections.html.twig"
  - "assets/controllers/organization_loan_controller.js"
  - "assets/styles/_lent-out.scss"
  - "docs/features/collections/organization-collections.md"
  - "tests/**/*OrganizationL*"
  - "tests/**/*OrganizationCollection*"
  - "tests/**/*CollectionLibrarians*"
---

# Organization collections: a club's shelf, its loans and "Lending"

Loaded automatically when you read or edit files of this area. A player's own collections, lending and borrow requests:
`.claude/rules/features/marketplace.md`. Everything in here with its reasons: `docs/features/collections/organization-collections.md` (decisions O1-O31 + as built).

- A My puzzles collection attached to an organization (`collection.organization_id`; holder = `collection.player`). **Never the holder's own**: `OwnedCollectionItem` holds `organization_id IS NULL` (SQL) / `in(type, ofOrganization)` (PHP).
- **The team (creator + maintainers, not admins) manages through `CollectionAccess`** (`isTeam()` pages, `isTeamNow()` / `managesNow()` handlers, level Manage, free); `canView()` etc. take the organization as required arguments; outside the team a draft / non-public organization hides it and **nothing names the holder or who added** (`OrganizationCollectionCanaryTest`).
- Own messages: Attach (holder on the team; moves the holder's loans of puzzles only in it), Detach (team; loans back), HandOver (team → team member; deletes the former holder's own fields + copy photos on the items), `LendOrganizationPuzzles`; holder leaving / account deletion → `OrganizationCollectionHolders`.
- Club loans = `lent_puzzle.organization_id` with `owner_player_id` NULL (never in the holder's Lent out), no lending notifications (O18). **Who has a puzzle, since when and the note are for whoever lends alone** (`GetOrganizationCollectionLoans::open()`); a loan or return replaces only the card's last row (`_card_loan`, `_loan_changed_stream`, O24).
- Asking the club = borrow requests with `organization_id` (`owner_id` NULL): `GetBorrowCandidates::fromOrganizations()`, every team member told (blocks skipped), any answers, the asker reads the organization's name and is told despite a block; who answered (`answeredBy`) is for the team alone (O25).
- Page "Lending" (`organization_lending`, the team and librarians who answer, O26, O30): list and waiting number share `GetOrganizationAsks::shownTo()`, masks = `ClubsAskSql`. Tab "Lent out" (O27, team + librarians): `everyOpen()`, "Returned" with Undo (`PutClubLoanBack`). Tab "History" (O28, the same people): `GetOrganizationLoanHistory`, from
  `lent_puzzle_transfer`, one entry per person who had a puzzle; the next step ends it only when it is from that very person, else the page says
  "not recorded" - never guess an end. `times()` = "Lent 5 times" on a card, the same entries. `RemoveBorrowerFromHistory` takes a
  typed name off both steps, for the team, while nothing is lent to it.
- Deleting an attached collection or a non-empty organization is refused.
- A team member may borrow from the club too (`parseAnybody()`, club loans only); never "My puzzles" / "Only me" on a club's collection (O20-O22).
- **Librarians (O23)**: people the team gives ONE collection (`collection_librarian`) - pages ask `CollectionVoter::LOOK_AFTER` (team or its librarian) / `GOVERN` (team: visibility, librarians, hand-over, detach), handlers `levelNow()` / `isLibrarianNow()`; the club's loans only of their collections and with private borrowers masked (`GetOrganizationCollectionLoans::open(…, $librarianId)`, `isLoanOfLibrarian()`); a handler adding to a team calls `CollectionLibrarians::teamChanged()`; a new write route goes into `CollectionLibrariansTest::tryEverything()`.
- On followers' wishlists (O29): `collection.shown_to_followers`, off, the team's switch on "Manage" (`ShowCollectionToFollowers`; detaching turns it off). `GetBorrowCandidates::fromFollowedOrganizations()` = `fromOrganizations()` + switch + follow, so it never names what may not be asked for. **Only the list's owner**: for a visitor no statement, no `data-organizations`, no fourth number in `data.json` (`OrganizationsOnWishlistTest`). The ask with `?return=` answers one sentence for whatever is no longer possible.
- Librarians answer requests (O30): `collection.librarians_answer_requests`, off, the team's switch; `borrow_request_item.librarians_read` = what the asker was told. **Whatever shows, counts or answers a club's ask reads it for the team or by `ClubsAskSql::isForLibrarian()`** (handlers: `GetLibrariansAsks`): a librarian sees their puzzles of a request and no sign of others. Their yes opens no chat, the asker is told no person. A new reader goes into the canary `LibrariansAnswerRequestsTest`.
- Several puzzles at once (O31): the wishlist's ask sheet gives to a followed organization only what **no person** can lend (`BorrowAskSheetBuilder`); without one the sheet must stay to the byte what it was (`OrganizationsOnAskSheetTest`, golden file).
