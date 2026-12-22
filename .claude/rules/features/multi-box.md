---
paths:
  - "src/**/*PuzzleBox*"
  - "src/Services/PuzzleBoxes/**"
  - "templates/puzzle/_box_strip.html.twig"
  - "assets/styles/_puzzle-box.scss"
  - "tests/**/*PuzzleBox*"
  - "docs/features/multi-box/**"
---

# Multi-box: one box, several puzzles

Design of record, Jan's six decisions and "As built": `docs/features/multi-box/README.md`.

- A box is **confirmed by a moderator, never inferred from a shared barcode**; "separate boxes" is an answer about a group of
  puzzles (`puzzle_box_separation`), not about the code. A box confirmed later wins over it.
- Change boxes only through the messages (`CreatePuzzleBox`, `EditPuzzleBox`, `SplitPuzzleBox`, `DeletePuzzleBox`,
  `ConfirmSeparatePuzzleBoxes`) - they lock and log. Rules in `PuzzleBoxContents`.
- **Anything that shows a box shows only puzzles that are not secret and are approved, and counts only those** - a total that
  includes a hidden one tells that it exists. A puzzle with a hidden picture shows no box and is in no box shown. `GetPuzzleBoxes` is the pattern.
- `whole_as_one` ("all of them as one picture") is never counted among the puzzles inside.
- Two labels in one box = two puzzles, never a duplicate. A merge of two puzzles of one box keeps the given-up place in the
  audit for the revert.
- Players read "box", never "multi-box". A small box shows pictures, 7 and more numbers.
- Tests make boxes with `PuzzleBoxSeeding`, never in the shared fixtures (their puzzles carry budgets and canaries).
