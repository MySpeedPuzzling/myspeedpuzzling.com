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

**Words**: `Services\RemovalWords`, `removal.*`. A message cuts a puzzle's name after 60 letters. A puzzle is named only when it was on the list: whoever sends the id of a secret puzzle
learns nothing.

**Several ticked puzzles** (`GetSelectedItemContents`, one statement): "3 of 12 have your comments, photos or
copies. These go too." Only the kinds that there are.

**Undo** brings the very same item back: its id (an import's own Undo remembers it), day, setting and since when it waits
(`PutWishBack`, `PutCollectionItemBack`). It is not an add: no wish goes, no waiting list finishes.

| Case | What happens |
|---|---|
| Undo twice, or added again elsewhere since | Nothing more is written; what is there stays as it is |
| The puzzle was merged away or is secret by now | Refused; "That could not be undone." |
| Somebody else signed in on another tab | Refused (409): the form names the player it was made for (`UndoOffer::isFor()`) |
| Two removals one after the other | The second message takes the place of the first, whose Undo is gone with it. Each form names its own item |
| The collection is gone | Said so |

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
4. Its test goes beside `AskOnlyWhenLostTest`; the script's: `CollectionFilterScriptTest`, `FloatingMessageTest`.
