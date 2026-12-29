# Typing a barcode in the add form

**Status: built 2026-12-22** (Jan's decisions of that day). For everybody since then; its
switch `TYPED_BARCODE` was removed 2026-12-24.

A player's library puts stickers over the bars while the number under them stays readable. The form could only scan.

## Jan's decisions (2026-12-22)

1. **Typing starts beside the scan button** ("Type it") and inside the barcode reader ("Type the number instead"). The
   scan button reads "Scan barcode", so both fit in one row.
2. **The lookup starts by itself at 13 correct digits**, otherwise with Find: at 8 or 12 digits the player may still be
   typing, and about one number in ten fits by chance. The iPhone's number keypad has no Return key.
3. **An unknown code and an existing puzzle picked by name: always a change request**, never written at once - for scans
   too. In the 15 days before, about 16 scanned codes a day were dropped this way.
4. **No picture upload** for now: a sticker hides the bars in a picture too.

And: no card in a card in a card. The question about a shared barcode is a plain list inside the form's own card.

## The field (`typed_barcode_controller.js`, `assets/typed_barcode.js`)

- `form=""` takes the input out of the form: it is never sent, and Enter in it can never save. Its events stay inside
  (`first-try-check` and `unfinished-result` listen to every `input`/`change` of the form).
- `checkTypedBarcode()` accepts 13, 12 or 8 digits with a right check digit and nothing the form would refuse later
  (`EanList::isAcceptedNewCode()`); it may be stricter, never looser. `TypedBarcodeCheckTest` runs one list through both.
- A wrong digit is said at once and nothing is looked up. Only digits leave the field.
- The lookup is the scan's own `_searchPuzzleByEan()`, so every answer works as after a scan. The miss is recorded with
  `input = typed` (`scan-misses.md`).
- After the lookup the row itself gets the focus, never a button: a USB barcode reader sends Enter after the digits.

## A code no puzzle has (`_missedCode` in `time_form_autocomplete_controller.js`, texts `missedCodeTexts`)

- **Nothing chosen yet:** as before (brand by prefix, the new puzzle's fields, the code in the EAN field), and the code is
  remembered. An existing puzzle picked by name then gets it as a change request, said under the puzzle.
- **A puzzle already chosen or a new name typed:** it stays, brand included. An existing one gets the code proposed.
- **A puzzle the last code put there does not stay** (found, or tapped in "Is it this one?"): a second, unknown code is on
  another box, so the puzzle goes, "no puzzle has it" shows, and nothing is proposed for the first one.
- "Don't suggest it" under the notice turns the proposal down, also for whatever puzzle is picked next.
- A code that waits for a moderator already is not sent to the queue again, another one is (approving two keeps both codes);
  at most five suggestions of one player wait for a puzzle (`TooManyWaitingSuggestions`, puzzle-approvals.md "Several
  proposals at once").
- A suggested puzzle ("Is it this one?") keeps its own way: the server itself matched it, so its code is linked as before.
- The code is not proposed when the player changed or emptied the EAN field after the lookup.
- Sent beside the save, never blocking it: `link_suggested_puzzle_ean` with `proposeOnly` (`LinkEanToPuzzle`). A save
  refused after that leaves the proposal with the moderators, as with every link of this form.

Tests: `AddFormTypedBarcodeScriptTest`, `TypedBarcodeCheckTest`, `ScanSuggestionsControllerTest`,
`LinkEanToPuzzleHandlerTest`, `AddFormTypedBarcodeTest` (the page, six languages),
`RecordScannedBarcodeControllerTest`.
