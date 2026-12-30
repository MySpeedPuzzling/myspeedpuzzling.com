# Whom a loan names, and to whom

"Lent to Anna", "From Anna" stand on the rows of a player's lists and on their lending list. The player themselves reads every name.
For anybody else (a guest, a player, a member, a person a collection is shared with) one rule holds, `Services\LoanNames`:

1. **The lending list decides.** A row on another list (a collection, "Solved puzzles", "Unsolved puzzles") names people only
   while this viewer may open the owner's lending list (`PlayerProfile::showsLendBorrowListTo()`, the check of its page). The
   list is private until its owner opens it, and until then the row says "Lent" / "Borrowed".
2. **Only people the viewer may see.** A player private to the viewer (`PrivateProfileAccess`) or blocked by them
   (`HiddenPlayers`, one direction as everywhere: `../player-blocklist.md`) is not named: no name, id or picture.
3. **A name typed by hand is the owner's alone**, also on a public lending list: that person has no account and was never asked.
4. **A club** that lent the puzzle is named while it is public (`IsOrganizationPubliclyVisible`). The loans of a club's own
   collection have their own rules (`organization-collections.md`).

Whoever is not named leaves the row a borrower who deleted their account leaves ("Lent", "Borrowed"; in the API `player_id: null`,
`name: ""`), whatever the reason. So a row never tells of a private profile or a block.

## The search

Whom a row names to a viewer, their search finds, on a collection, the solved and the unsolved puzzles: `data-people` of the row and `people`
of the list's data, both `PeopleOnRow::of()` over the statuses of `ofOwnerFor()`. **Why:** a long list has only some of its rows in the
page, so the browser's own search no longer finds them. A list whose loans name nobody to the viewer has neither, whatever the reason.

## The note of a loan

It stands on the lending list and in its API answer. The player whose list it is reads every note, the other side of a loan the note of
that loan (`LoanNames::sqlNote()`), anybody else none (`notes: null`), also on a public list: the form says nothing of who reads it.

## Where

- `GetUserPuzzleStatuses::byPlayerId()` = one's own statuses. A page of somebody's list asks `ofOwnerFor($owner, $viewerId)`:
  `ResolveCollectionRows` (page and rows asked for later), `ResolveSolvedRows`, `ResolveUnsolvedRows`, the lending list, the
  sell/swap list.
- `GetLentPuzzles::byOwnerId()` and `GetBorrowedPuzzles::byHolderId()` take who reads (null = a guest) and name everybody only to the
  player whose list it is: the lending list and `/api/v1/{me,players/{id}}/lend-borrow`.
- The person is left out in the `ON` of the join that would bring them, so nothing of them reaches PHP. The owner's own statement is
  the same as without the rule, and there is no further one.

Tests: `LoanNamesTest` (who looks x lending list private or public, on the rows and in the data; the notes), `PrivateProfileCanaryTest`, `BlocklistCanaryTest`,
`LendBorrowEndpointTest`.
