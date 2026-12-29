# Pictures beside a puzzle's main one

A puzzle has one **main picture** (`puzzle.image`): the artwork, shown everywhere. Beside it a puzzle can have a photo of
its **box**, because the box tells two editions apart: brand, number, pieces. The table `puzzle_picture` holds it.

| Step | What | State |
|---|---|---|
| 1 | The table, moderators add / replace / remove the box picture, "Use as the box picture" on the history, the puzzle page shows it | built 2026-12-29 |
| 2 | Moderators keep both pictures when a proposal brings the other kind, or a merge joins two | open |
| 3 | Players send a photo of the box with a new puzzle or a suggestion, "This picture is wrong" | open |

## What there is (step 1)

- **`PuzzlePicture`**: puzzle, kind (`box`, `other`), stored file, ratio, position, who added it and when. One box per puzzle
  (`custom_puzzle_picture_one_box`), up to four `other` ones (the back or a side of the box, another edition's box). `other`
  comes only from a merge so far and no page shows it yet.
- **The main picture stays where it was** and nothing that reads it changed.
- **File names are random** (`PuzzlePictureStorage`), so a puzzle that becomes secret later has nothing to rename.
- **Who added it** is for moderators only, and empty once that account is deleted.

### Where it shows

Only on the puzzle's page: small, on the corner of the main picture, with the word "Box". A tap opens it in the same viewer.
It is a CSS background: the page keeps one `<img>` of the puzzle, the one search engines take, and `og:image` and the
structured data name the main picture. It costs no statement (`GetPuzzleSummary` reads it with
`GetPuzzlePictures::sqlBoxPicture()`). Lists, the puzzle card, event pages, rounds, displays, overlays and the API do not
have it.

**A puzzle sold with others in one box** ([multi-box](multi-box/README.md)) shows the picture of that box while it has no box
picture of its own - when it is in exactly one box (`SharedBoxPicture`). It is never copied: it is changed on the box.

### Never while something is hidden

A box says the name, the brand and the number of a secret puzzle. While `hide_until` or `hide_image_until` is in the future:

- `GetPuzzlePictures`, the one place that reads the table for a page, gives nothing - to organisers and admins too;
- none can be added; one can still be taken away;
- "Edit puzzle" and the history do not offer it.

`PuzzlePicturesReadInOnePlaceTest` lists every file that may name the table. `PuzzlePageBoxPictureTest` and
`UnboxedRoundTest` look at the pages.

### Moderators

**Edit puzzle → "Box picture"**: keep, remove or drop a photo. It is saved with the rest of the record (`EditPuzzle` →
`PuzzleRecordUpdater` → `PuzzleBoxPicture`) and is in the history as "Box picture" (`before.boxImage` / `after.boxImage`, only
in a save that changes it).

- A puzzle **without a main picture** gets the photo as its main one, "Box" never stands alone. The form says so.
- **Somebody else changed it meanwhile** (`BoxPictureChangedMeanwhile`): nothing is saved, everything typed and the photo stay
  in the form, which now shows the new one. The box picture is not in `PuzzleRecordVersion`, so an edit that does not
  touch it is never refused because of it.
- A picture that comes from a box with several puzzles is shown with a link to that box.

**History → "Use as the box picture"**: under an earlier main picture, or a box picture that was replaced or removed. One tap
(`UseEarlierPictureAsBoxPicture`), copied under a new name; the puzzle's main picture stays. Never in bulk: many old main
pictures are not photos of a box.

### Merges

`MergedPuzzlePictures`: the puzzle that stays keeps its box picture; the box of a merged one becomes a further picture, or the
box when there was none. With four further ones already, the row goes and its file stays. The audit holds every row as it was
(`migrated.puzzlePictures`), and the revert gives them back, except a picture replaced or removed since
(`notRestored.puzzlePictures`).

### Files

A replaced picture stays in the storage as long as the history or a merge names it
(`GetStoredFileReferences::neededByHistoryAmong()`, [puzzle-approvals.md](puzzle-approvals.md) "Restoring a picture").

**Doctrine writes new rows before it deletes old ones**, so a replaced box picture keeps its row
(`PuzzlePicture::replaceWith()`); a delete and an insert in one flush would break the one-box index.
