# Ask only when something is lost

Jan's pick `undo` a (2026-12-26): "Quick where it can't hurt, careful where it can. The question says exactly what goes. One
rule for the puzzle page and the lists." One of three things happens when somebody removes something of their own:

| What is lost | What happens |
|---|---|
| Nothing | It goes at one tap; the message names it and has **Undo** for 10 seconds |
| Something of theirs goes too | The question names exactly that: "Remove Camp Sight? Your comment and 3 photos of your copy go with it. You can't take it back." |
| It is gone for good | The question, as before |

A gallery, a league and an account always ask. Several ticked puzzles always ask once.

Why not "Undo for everything": photos, notes and offers are deleted with their item, and to keep them for ten seconds would need a
second place for private things. Why not a question for everything: people stop reading it.

## Built: wishlist and collections

**What decides.** A wish holds nothing (its day and "remove it when I add the puzzle" come back with Undo). A collection item goes at
once while it is bare (`Value\BareCollectionItem`) - and, in a collection of puzzles the player has, neither for sale nor lent.
A club's collection and the Done section always ask. The page asks `UserPuzzleStatuses::leavesAtOnce()` for each line; a missing answer
means "ask". What the question names is `Value\ItemContents`, read in the statement of `GetUserPuzzleStatuses` (no statement
more on any page; the largest collection: 1 ms more). The handler (`RemoveCollectionItemAtOnce`) decides again: something was added
since = it stays, the card is drawn again and asks now.

**Words**: `Services\RemovalWords`, `removal.*`. A message and a question cut a puzzle's name after 60 letters. A puzzle is named only when it was on the list: whoever sends the id of a secret puzzle
learns nothing.

**Several ticked puzzles** (`GetSelectedItemContents`, one statement): "3 of 12 have your comments, photos or
copies. These go too." Only the kinds that there are.

**Undo** brings the very same item back: its id (an import's own Undo remembers it), day, setting and since when it waits
(`PutWishBack`, `PutCollectionItemBack`). It is not an add: no wish goes, no waiting list finishes.

| Case | What happens |
|---|---|
| Undo twice, or added again elsewhere since | Nothing more is written; what is there stays as it is |
| A tap added a wish; it was taken out and wished for again since | Refused; "That could not be undone." The new wish stays: the Undo of an add names the very item it made. A tap that added nothing (an older page) offers none |
| The puzzle was merged away or is secret by now | Refused; "That could not be undone." |
| Somebody else signed in on another tab | Refused (409): the form names the player it was made for (`UndoOffer::isFor()`) |
| Two removals one after the other | The second message takes the place of the first, whose Undo is gone with it. Each form names its own item |
| The collection is gone | Said so |

## Built: people

A favourite, somebody in the comparison (or all of a line-up), and who may see a private profile, a collection or an album:
taken off at once, the message names them, Undo brings them back with the day, for a collection with what they might do there, in the
comparison with their place (it is sorted by day and id).

**Undo passes every gate that adding passes** (`Services\PeopleWhoComeBack`, asked before Undo is offered and again by the handler;
limits and owner are the handler's). Where it would be refused there is no Undo in the message.

| Changed since | Undo |
|---|---|
| The membership ended | Private profile and custom collections: refused. The main collection and albums are everybody's |
| The player blocked the person | Refused |
| The person blocked the player, or an admin keeps them apart | **Not refused**: a refusal would give it away. The row means nothing, as with an add (`ShareGalleryWithHandler`) |
| The list is full (200; the line-up 2 or 10), or gone | Refused |
| Somebody of the line-up is not visible any more | Refused, all or none |

**Words** (`Services\PeopleWords`, `removal.person.*`): the name as the row says it, a hidden person as "Hidden puzzler #ABC123"
(`person_on_list()` in Twig is the same helper). Who was not on the list, or is hidden from the player, is not named; neither is a pair or a team without a name of its own. A refused Undo
is an empty 409: the page says "That could not be undone." and names nobody.

**"Who can see …"**: `PeopleListResponder` answers with `take_off` / `put_back` for the row and the new number. The favourites offered
above the list are left alone (a line more there would move the list); the next visit offers the person again. A full list is
opened again instead, it has no form to add anybody.

**Compare**: the component sends the message itself (`toast:show` with the drawn markup, `_undo_message.html.twig`); Undo answers with
`render_again`, so filters and view stay. "Clear" asks as before when somebody could not come back (`Comparison::isClearAsking()`); a page
drawn before that clears nothing and says so.

**After a redirect** (favourites, "Remove from comparison" on a profile, any of these without scripts): the flash `UndoOffer::FLASH`.
The small player card says it without Undo: its message is a line inside the card.

Unblock and Block keep asking. The follow star and applause never did.

## Built: requests, pairs and listings

Gone at once, and the message after the redirect has Undo. None of these tells anybody, so nothing has to be taken back.

| What | Undo | Refused when |
|---|---|---|
| A sell/swap or borrow request nobody answered yet (one puzzle or all) | The same items wait again, until the same day | the request is over, the listing is gone, the puzzle was asked for again, the player blocked the other one |
| "Remove" and "Found my partner" on the own partner listing | The very same listing is open again | the player is not going any more, has another open listing there, or a person named in it may not be named now |
| A pair or team without results | The same id, name, day, people and archives | somebody's account is gone. The same people put together again = it is there already |

- **An answer that came meanwhile**: a page that shows no yes sends no `answered`; the handler then takes nothing and the page says there
  is an answer (`RequestAnsweredMeanwhile`). Never a yes thrown away by somebody who did not see it.
- "Found my partner" with a name picked, or a group counting down, has no Undo: the partner was told.
- The deleted team waits in the session (`PutPuzzlingTeamBackController::SESSION_KEY`), one at a time: its people's ids and the names
  of guests are not in the page.

## Built: the questions that stay

- **An offer** (one or several): price, condition and photos go, open requests close, whoever asked or wrote is told
  (`sell_swap_list.remove.confirm`, `puzzle_selection.sell_swap.remove.message`).
- **A result**, in its row's list: "Delete 1:23:45 on Camp Sight? This can't be undone." A result without a time is "this result". The
  edit window and page know which one it is; they say how many XP go.
- **The return of a loan** deletes the loan with its note, so it asks only when there is one (`UserPuzzleStatuses::$loansWithNote`,
  `loansWithNoteAmong()`; no statement more). The borrower's list ("Return Camp Sight to its
  owner?") and the lender's ("Returned to me", "Mark 1 puzzle as returned?": they are the owner), several ticked at once (their question counts the
  notes), "Return all 3 from the box" (`LoansTogether::$withNote`), a club's card (`ClubLoan::$note`; a librarian to whom the borrower is private is not told of the note, so nothing asks) and the
  camera's "Mark 3 returned" (`MultiscanTray::returnQuestion()`; the button that asks has another id, so that the redraw brings a new one).
  Afterwards both sides read "1 puzzle returned."
  Words: `RemovalWords::returnQuestion()`, `loanNotes()`, `returnedTogether()`.

- **On the organization's list "Lent out"** the return asks nothing, it has an Undo: the next section.

- **Withdrawing a request somebody said yes to**, one puzzle or all of it: what is reserved for the asker becomes free, and nobody can say
  yes for the other one again. Without a yes it goes at once, see below.
- **Disconnecting a sign-in**: in the apps the question says it can be connected again only on the website.
- **Removing a phone** from the notifications: it comes back only when the app is opened on it.
- **"Not me" and Leave at an event**: the question carries the button's verb and says what goes with it (the profile's event; an open
  partner listing only to somebody who has one, `has_partner_listing`) and that joining again is possible. Online events do not ask (`asks_before_leaving` of `_event_attendance.html.twig`); an event that manages
  registration has its own card.

"Mark as sold", a reservation, "Previously owned", photos and comments stay as they were.

## Built: the return of a club's loan

On the tab "Lent out" of an organization's page "Lending" (`collections/organization-collections.md` O27). The row stays, reads "Returned"
and keeps its Undo until the page is left, so several can be taken back, each on its own.

Undo makes the very same loan again: its id, start, note, collection and hand-overs; the return leaves the history
(`PutClubLoanBackHandler`). What the loan was waits in the session of whoever recorded it (`Value\ClubLoanAsItWas`,
`ReturnedClubLoans`, the last 50) and never in the page: a librarian is not told the name of a private borrower, nor the note.

| Changed since | Undo |
|---|---|
| The puzzle was lent to somebody | Refused: "Nothing was changed: Camp Sight is lent to Anna now." The row shows that loan |
| It was lent and came back once more | Refused: the first return is a part of the history |
| Undo twice | Nothing more is written |
| The collection left the organization, the borrower's account or the puzzle is gone | Refused |
| The player is not on the team any more and no librarian of the collection | Refused |
| A competition keeps the puzzle secret by now | Not refused: the row named nothing before and names nothing after |
| Somebody else signed in on this browser | Refused |

## The card comes back where it was

`assets/taken_off.js`, two Turbo Stream actions: `take_off` keeps the very card in the page, `put_back` puts it back - with its place among
the others, the steps opened with "Show more", the filters and the sort. No new page, so nothing jumps and nothing is white. The
focus goes to the next card, after Undo to the name of the card that is back. Streams: `wishlist/_list_stream`,
`collections/_removal_stream` (each page of cards), chosen by the form's `context`.

A card the page does not have any more is no reason to refuse: the server puts the item back and the message says so.

## A new "Remove"

1. Can Undo bring back everything, with its id and day? Else it asks, and the question names what goes.
2. `UndoOffer` with everything the handler needs. The handler trusts none of it.
3. The answer to a refused Undo is any status from 400: the message says it, the page stays (`toast_controller.js`).
4. Its test goes beside `AskOnlyWhenLostTest` (puzzles), `PeopleUndoTest` + `PutPeopleBackHandlersTest` (people) or `RequestsUndoTest`; the script's: `CollectionFilterScriptTest`, `FloatingMessageTest`.
