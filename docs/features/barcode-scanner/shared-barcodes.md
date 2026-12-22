# One barcode on several puzzles - the add form

**Status: built 2026-12-19** (Jan's decisions of that day). No kill switch (Jan, the same day).

Brands reuse EANs: production has 978 of 31,167 codes on more than one puzzle (Ravensburger 317 of 5,382). The
catalogue allows it and so does the server (`AddPuzzle` checks only that a code is valid); the add form's script did not:
a scan always replaced what was typed with the puzzle the code finds.

## Behaviour (`time_form_autocomplete_controller.js`, value `sharedCodeTexts`; absent = as before)

1. **One puzzle found, nothing typed:** chosen at once as before, with "Not this one?" under it. That link and the
   cross on the puzzle do the same: the brand stays, the code goes to the EAN field, the picker opens for the name on
   the box. "Add as a new puzzle" stays the last row, so a search comes before a new puzzle.
2. **Several found:** a list right in the form's card (lines between the puzzles, no card of its own - Jan, 2026-12-22) asks which one (five rows, the rest behind "Show all"), "None of these" leads to 1's search.
   A puzzle chosen before the scan is cleared, so it is not saved under an open question.
3. **A new puzzle already typed:** its name is never replaced. The code fills the EAN field and the same list asks whether the
   found puzzle is the one; "This one" takes it and offers the typed name back.

In every state the player can say "the code is right, the puzzle is not" and pick another puzzle or add a new one with the
same code (Jan, 2026-12-19). That way out is always there but small and grey, so nobody takes it by accident.

A tap chooses at once (`pickFound()`), never after the brand's list; a list that comes later neither brings a turned-down
puzzle back nor drops the chosen one (`_fitListToSharedCode()`). The code kept is `correctedEan` when the server repaired a
misread.

A name typed into the search and never added counts as typed too: leaving the field makes it the new puzzle
(`createOnBlur`), so the scan finds it there.

**Another existing puzzle picked instead:** the code is proposed for it, beside the save and never blocking it
(`link_suggested_puzzle_ean` with `alsoOnOtherPuzzles`): only for a code another puzzle carries, always a pending change
request a moderator decides (`LinkEanToPuzzle`).

**Saving without an answer** to "Is this the one you have?" saves the typed puzzle as new: the name is an answer already,
and moderators see every new puzzle.

**Moderators:** the same barcode under a name that shares next to nothing (trigram similarity < 0.3) reads "Same barcode,
different name - compare the pictures", not "very likely the same puzzle" (`PuzzleDuplicateCandidate::sameEanOtherName()`).

Known limit: the proposal goes out with the submit, as the missed-scan link does - a save refused after that ("check the
time") leaves it with the moderators all the same; sending again adds no second one.

Known limit: after a refused save (422) the notice is gone; a typed name and its code stay, a found existing puzzle has to
be scanned again to be turned down. The edit form, add to round and the event wizards do not have this (no texts = as before).

Tests: `AddFormSharedCodeScriptTest`, `ScanSuggestionsControllerTest`, `GetPuzzleApprovalsTest`,
`PuzzleAddControllerTest::testANewPuzzleMayCarryACodeOfAnotherPuzzle`.
