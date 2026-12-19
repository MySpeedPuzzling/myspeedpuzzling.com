# One barcode on several puzzles - the add form

**Status: prototype, not merged (2026-12-19).** English texts only, no kill switch yet.

Brands reuse EANs: production has 978 of 31,167 codes on more than one puzzle (Ravensburger 317 of 5,382). The
catalogue allows it and so does the server (`AddPuzzle` checks only that a code is valid); the add form's script did not:
a scan always replaced what was typed with the puzzle the code finds.

## Behaviour (`time_form_autocomplete_controller.js`, value `sharedCodeTexts`; absent = as before)

1. **One puzzle found, nothing typed:** chosen at once as before, with "Not this one?" under it. That link and the
   cross on the puzzle do the same: the brand stays, the code goes to the EAN field, the picker opens for the name on
   the box. "Add as a new puzzle" stays the last row, so a search comes before a new puzzle.
2. **Several found:** a card asks which one (five rows, the rest behind "Show all"), "None of these" leads to 1's search.
   A puzzle chosen before the scan is cleared, so it is not saved under an open question.
3. **A new puzzle already typed:** its name is never replaced. The code fills the EAN field and the card asks whether the
   found puzzle is the one; "This one" takes it and offers the typed name back.

In every state the player can say "the code is right, the puzzle is not" and pick another puzzle or add a new one with the
same code (Jan, 2026-12-19). That way out is always there but small and grey, so nobody takes it by accident.

A tap chooses at once (`pickFound()`), never after the brand's list; a list that comes later neither brings a turned-down
puzzle back nor drops the chosen one (`_fitListToSharedCode()`). The code kept is `correctedEan` when the server repaired a
misread.

Tests: `AddFormSharedCodeScriptTest`, `PuzzleAddControllerTest::testANewPuzzleMayCarryACodeOfAnotherPuzzle`.

## Before it can be merged

- Kill switch + `feature_flags.md`, texts in cs, de, es, fr, ja
- An existing puzzle picked after "Not this one?" does not get the code: propose it for review as multiscan does
  (`LinkEanToPuzzle`, `alsoOnOtherPuzzles: true`)
- Approval page: "Same EAN - very likely the same puzzle" is wrong for a reused code (`PuzzleDuplicateCandidate`)
- A code whose puzzles have several brands (72 codes): the brand on each row, and a browser walk of "Choose the brand on
  your box first"; "Show all" was tested in the script harness only
- A refused save: the open question returns, and "puzzle is required" points at the card asking which one
- The picker with the keyboard up in the iOS and Android apps; the other forms on this controller (add to round, wizards)
