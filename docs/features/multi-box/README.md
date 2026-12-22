# Multi-box: one box, several puzzles

Status: approved by Jan 2026-12-22 (design page: https://claude.ai/artifact/7khYfHLN5ZaTEAWfDFrVi4, private).
Built in five parts; "As built" below says which exist.

A box in a shop can hold several puzzles: Ravensburger "Happy Days No6" is 4 x 500 pieces under one barcode, an advent
calendar 24 small ones. **A box of a few is the usual case, the calendar the rare one** - design for the small box first.
Each puzzle is solved and timed on its own, so each is a catalogue entry of its own; the box says they belong together.
Background and the merge that started it: `docs/features/wasgij-and-multipacks.md`. Wasgij is a separate topic.

## Decided (Jan, 2026-12-22)

1. The picture of the box lives on the box, never on its puzzles.
2. A moderator makes a box official, one tap per group. Players suggest.
3. One Multiscan scan adds the whole box; the player unticks what is missing.
4. A collection shows a complete box as one card with all its pictures.
5. The add form mentions a box only when something points to one.
6. Players read "box": "4 puzzles in this box", never "multi-box".

## Rules

- **A box is confirmed, never inferred from a barcode.** Production, 2026-12-22: 988 barcodes sit on more than one puzzle,
  and one brand prints a single code on 44 separate boxes.
- **"Separate boxes, same barcode" is an answer about a group of puzzles, not about the barcode** - another puzzle with
  the code is still undecided. A box confirmed later wins over the older answer; undoing the box brings the answer back.
- Two puzzles of one box with **different labels** ("Day 7", "Day 8") are never a duplicate; the **same label** twice
  probably is one.
- A puzzle can be in several boxes. A puzzle sold alone has no row anywhere, and the `puzzle` table has no new column.
- "All of them as one picture" (`whole_as_one`) is an entry of its own: never counted, never added together with the box.
- A collection holds puzzles, never a box.
- Undoing a box deletes the box only.

## Data

| Table | What |
|---|---|
| `puzzle_box` | name, `ean` (`EanList`, only codes printed on the box), `puzzles_count` (how many are inside, may be more than we know), who confirmed it and when |
| `puzzle_box_item` | box, puzzle, position, `label`, `whole_as_one`; one row per box and puzzle |
| `puzzle_box_separation` + `_item` | the answer "separate boxes" and the puzzles it is about |

The brand and brand code are not on the box - they are its puzzles', and a merged brand would leave a copy stale.
Every change goes into `puzzle_moderation_decision` with the whole box in `details` (`box_confirmed`, `box_edited`,
`box_split`, `box_deleted`, `boxes_separate`; no karma).

## As built: part 1, boxes exist (2026-12-22)

- **Messages** `CreatePuzzleBox`, `EditPuzzleBox`, `SplitPuzzleBox`, `DeletePuzzleBox`, `ConfirmSeparatePuzzleBoxes`, all under
  one lock (`PuzzleBoxLock`) with the puzzles' rows locked against a merge (`PuzzleBoxContents::lockedPuzzles()`). The rules of
  a box are in `PuzzleBoxContents`; a refusal is `InvalidPuzzleBox` with the reason for the moderator. Without codes given,
  a new box takes those at least two of its puzzles share. Nothing in the UI sends them yet.
- **Merges**: a place moves to the surviving puzzle. When both puzzles are in the same box, the merged one's place is given up
  and written whole into the audit (`migrated.puzzleBoxItems.givenUp`), so "Revert merge" brings it back with its label and
  position (and its row id, so two merges in a row revert cleanly). The same for the "separate boxes" answers.
- **On the puzzle page**: `GetPuzzleBoxes::ofPuzzle()` (one statement for every puzzle, 0.01 ms without a box on 60,000
  puzzles) → `puzzle/_box_strip.html.twig` under the action buttons, `_puzzle-box.scss`.
  - Up to 6 puzzles are pictures, more are numbers (from the label, else the place in the box). A green tick (number:
    green tile) = you solved it. A box of numbers says "23 puzzles", not "5 of 23" - a day nobody added yet shifts the
    count against the labels.
  - **Secret and unapproved puzzles are not shown and not counted** - "1 of 2" even when four are inside. A puzzle whose
    picture is still hidden is out as well, and shows no box itself: the box would tell what it is.
  - A tap replaces the page (`data-turbo-action="replace"`), so Back leads to where the player came from. The pictures are
    CSS backgrounds: the page's own picture stays the only one for search engines.
- Tests: `PuzzleBoxHandlersTest`, `PuzzleBoxStripTest`, `RevertPuzzleMergeRequestHandlerTest`, `PuzzleDetailQueryBudgetTest`.
  `PuzzleBoxSeeding` makes boxes for tests - never put one into the shared fixtures.
