# Wishlist availability and "Ask to borrow"

Feature request [019d3e41](https://myspeedpuzzling.com/en/feature-requests/019d3e41-513b-7018-a8df-6bfd4f487b0c),
issue #287. Decisions by Jan, 2026-10-26.

The wishlist shows where each puzzle can be had: offered on the marketplace, or owned by one of your favorite
puzzlers - and you can ask several of them at once to lend you puzzles. Asking only asks: a collection can be out of
date, so the owner confirms first, and the box changing hands is recorded afterwards by the existing lend/borrow flow.

## A. Offers on the wishlist

- Every wishlist card: "N offers" (→ `marketplace_puzzle`, with `?return=` back) and "Ships to you" / "Not shipped to
  you". Everybody looking at a wishlist sees the counts (gift buying); a viewer without a profile country gets no
  shipping line.
- An offer counts like a row of the marketplace list - published, the viewer's own blocks hidden (the list's own rule,
  `HiddenPlayers`), never a secret puzzle - and also **not reserved** and **not the viewer's own listing** (so the
  marketplace can show one more row than the chip in that rare case). "Ships to you" = the seller's
  `shipping_countries` contain the viewer's profile country, the marketplace's "Ships to my country" rule.
- One statement for the page: `GetWishlistMarketplaceAvailability::forPuzzles()`.
- The owner's line above the list (`wishlist/_offers_line.html.twig`): "150 are on the marketplace, 40 ship to you. See them" →
  `marketplace?onMyWishlist=1` (+ `shipToMyCountry=1` when some ship to them). None ships: "…, none ships to you"; no country in the
  profile: the first half alone; no offer: no line. Quiet, so it stays beside a notice such as "Confirm your e-mail".
- Client-side filters, a yes-or-no pill each (`filters/_list.html.twig`, `availability` target): On the marketplace, Ships to
  me, A favorite has it (owner only) - each only while some of the puzzles, not all, have it. Cards carry `data-offers` / `data-ships-to-me` / `data-favorites`.

- Under that line, once: "We can tell you when a puzzle from your wishlist is offered" (`quiet-notices.md`), until the owner says yes or no. Two quiet lines at most above the search.

**On a collection of the type Wishlist** (`collections/types-and-look.md` "The Wishlist type") its owner sees the same: offers,
favorites, asks, line, chips and "Ask to borrow". Whoever else may see that collection sees the puzzles alone.

## B. "On my wishlist" on the marketplace

"On the wishlist" here and in C means `Value\WishedPuzzle`: the built-in wishlist or an open item of a Wishlist collection.

- A pill and a switch in the filters' sheet for the signed-in, Live prop `onMyWishlist` (URL), `WishedPuzzle::condition()` in the shared
  `GetMarketplaceListings::filters()` - the count and the list never disagree. A guest's value is ignored.
- Cards of puzzles on the viewer's wishlist carry a heart named "On your wishlist" (`MarketplaceListingItem::$onViewerWishlist`,
  computed on the page's rows only, with or without an event).

## C. Ask to borrow

**Who can be asked** - one rule, `GetBorrowCandidates` (UI and handler alike, takes the asker's id, never a token):

- the asker's favorites (`candidate_owners` CTE - the one place to widen later, e.g. anybody with a public collection;
  nothing else assumes the favorite relation)
- the puzzle is in a collection anybody may see: the system collection while `puzzle_collection_visibility` is public,
  a custom collection while it is public
- a private owner only with the asker on their allow list; never with a block between the two, either way
- on the wishlist only puzzles the asker wishes for (`WishedPuzzle`, `forPuzzles()`); on a favorite's own collection page seeing the puzzle there is enough (`fromOwners()`, also what the handler checks again); never a secret puzzle; a puzzle the owner has lent out right now is shown ("lent out right now") but never asked for
- on the wishlist page, puzzles already in the asker's own collection (or borrowed by them) are not offered

**From a favorite's collection** (since 2026-12-22) - no wish needed: every card of a favorite's collection the viewer
may see has "Borrow" (`ask_owner_to_lend`, modal with an optional note, `AskOwnerToLendController`), which sends the same
borrow request for that one puzzle. After sending, the card says "Asked · waiting" (a yes: "You can borrow it") and links
to the request; a stream, so the page keeps its place and filters. `ResolveBorrowableFromOwner`: two statements on a
favorite's page, none on anybody else's; not on lists of puzzles the owner does not have, nor on an organization's
collection (it has its own ask). Whatever keeps the viewer from asking gets one and the same answer.

**Before the owner sells it**: the "add to sell/swap" and the "mark as sold" form (modal and page) name whoever has an open ask for that puzzle
("Anna would like to borrow this puzzle", link to the request) - `GetBorrowRequests::openAsksOfPuzzle()`, whoever the owner
blocks left out. It is a notice only; nothing stops the sale.

**Kept secret after it was asked for**: a request follows the reveal like the other lists. While a round hides the puzzle,
its row reads "Secret puzzle" for whoever may not see it, the lender too - no name, brand, pieces, picture or link
(`GetBorrowRequests` asks `SecretPuzzleAccess::hiddenFromPlayerAmong()` once for all puzzles of the page) - and the request is
answered and withdrawn as always; lending waits for the reveal. The same in an e-mail sent late and in the first message of
the chat; what a chat already says stays. Whoever may see the puzzle (its organisers, admins, who added it) reads all of it.

**Flow**

1. The owner of the list ticks puzzles (the collection pages' selection bar - for free players too, with "Ask to
   borrow" as the only action) or taps "Ask the fewest people for the most puzzles" (`BorrowPlanBuilder`, a greedy
   cover: whoever can lend the most, then whoever adds the most of the rest; ties to whoever owns more, then by name).
2. "Ask to borrow" opens the sheet (`borrow_ask_sheet`, modal): one group per person, puzzles as chips (✕ leaves one
   out, "Ask … instead" moves it to another owner - `borrow_ask_sheet_controller.js`), an optional note ≤ 200.
   What no person can lend goes to an organization the asker follows that has it, in a group after the people
   (`organization-collections.md` O31).
3. Send (`borrow_ask_send`) dispatches `AskToBorrowPuzzles`: one `borrow_request` per owner with a
   `borrow_request_item` per puzzle. Everything is checked again; skipped puzzles get a reason - every failure of the
   candidate rule is "unavailable", so a block can never be told apart from a puzzle that left the collection. A
   puzzle goes to one owner only. Idempotent per send id; ≤ 10 people and ≤ 30 puzzles per send; rate limiter
   `borrow_request` 10 sends per hour; one waiting ask per asker, owner and puzzle (`custom_borrow_item_one_waiting`).
4. The owner gets a bell notification (`BorrowRequested`) and an e-mail (`SendBorrowRequestEmail`, async; switch
   `player.borrow_request_emails`, signed one-click unsubscribe `borrow_request_emails_unsubscribe`).
5. The owner answers on `borrow_request_detail` (GET only shows - mail scanners): per puzzle **Yes** / **I don't have it
   any more** (pre-ticked "also take it out of my collection" → the existing `RemovePuzzlesFromAllCollections`) /
   **Not this time**. Only waiting puzzles change. The asker is told (`BorrowRequestAnswered`) - between two players not
   when a block came between them; an organization's answer always (organization-collections.md O25).
6. A yes - or "Reply in chat" - opens a chat from the owner's side, accepted from the start even when the asker has
   direct messages off (`StartConversation::$borrowRequestId`, checked in the handler like `partnerRequestId`).
7. The hand-over is recorded with the existing lend/borrow forms, pre-filled from the request ("Lend to …" /
   "I've got it" - `?borrower=` / `?owner=`), still members-only like lending today. `CloseBorrowRequestWhenLent`
   (on `LendingTransfersCompleted`) closes the asker's open ask for that puzzle at that owner as `lent` - also one
   still waiting.
8. The asker can withdraw a request or one puzzle (quiet). Requests close their open puzzles after 30 days
   (`myspeedpuzzling:expire-borrow-requests`, daily; the asker is told - `BorrowRequestExpired`).

**Statuses** (`BorrowRequestItemStatus`): waiting, yes, not_owned, declined, withdrawn, expired, lent. Open = waiting
or yes. A puzzle handed over reads "Lent" to whoever was asked - a player or an organization's team - and "Borrowed" to
the asker (`_status_badge.html.twig`, 2026-12-30): one word for both told the lender the opposite, German most of all.
"Doesn't have it any more" has its lender's word too (`not_owned_lender`). The hint about a yes goes once nothing is open.

**Pages**: the wishlist and the owner's Wishlist collections (chips, the line of the offers, "Ask to borrow" as the first button while a favorite could lend something: it ticks the suggested plan, its title says what its number is, and the window it leads to says in sight that people you follow could lend these puzzles and that the fewest are asked; "My borrow requests" is behind ⋯ then, and Edit too when the list is public; sheet), `borrow_requests` (`/en/borrow-requests`, Asked by me / Asked of me),
`borrow_request_detail`. Who asks is named to the owner even when private (asking was consent); a private owner the
asker can no longer see is shown by code; the viewer's own blocks hide the other side (`GetBorrowRequests`).

**Free for everybody** - wishlists are free, so asking and answering are too; recording the hand-over keeps today's
members-only lend/borrow rule.

**Merges**: `ApprovePuzzleMergeRequestHandler` moves items to the survivor (`BorrowRequestItem::puzzleMergedInto()`),
dropping one already in the same request or waiting at the same owner.

## D. An organization you follow has it

2026-12-30, `collections/organization-collections.md` O29. Under a puzzle on the owner's own wishlist (and their Wishlist
collections): "In the collection of <organization> · Ask to borrow", for an organization they follow whose team switched it on for
that collection (`collection.shown_to_followers`). `GetBorrowCandidates::fromFollowedOrganizations()` is
`fromOrganizations()` - the rule the handler asks - with these two conditions more, so the wishlist never names what could
not be asked for. The line names the first of the organization's collections in the order of its page, and the request keeps that one.

- At home before lent out; two organizations have a line each, from three on the others wait behind "and 2 more".
- With an open ask for the puzzle only "Asked … · waiting" stands there.
- Filter "To borrow from an organization": what could be borrowed right now, so not a puzzle whose line says "Lent out right
  now". The number in the page is counted over the whole list; a row carries `data-organizations`, and `data.json` a fourth
  number in `wishes` - both left out for anybody but the owner.
- "Ask to borrow" opens the window of the collection's own page (`organization_collection_ask`) with `?return=`. After sending the
  wishlist under it stays at the row, its filters too (`_refresh_in_place_stream.html.twig`); what was not asked for is said in the
  window, and after too many requests in an hour what was typed stays there. With `?return=` whatever can no longer be asked for (`mayBeAsked()`) answers one sentence instead of a 404.

- Refused as a whole (too many requests in an hour, too many people or puzzles at once), every window that asks stays open with what
  was typed and chosen and says why at its top (`docs/design-system/windows.md`): one owner, the sheet, an organization.

## Cost

Wishlist page: +1 statement for everybody (offers), +4 for its owner (offers, candidates, own open asks, organizations they follow). Marketplace:
none (the filter is a condition, the label a column of the page's rows). Ask sheet: 3 (wishes, candidates, open asks), a fourth for the puzzles no person can lend.
A Wishlist collection: +4 for its owner, none for anybody else, and the same for each part of its rows fetched later.
