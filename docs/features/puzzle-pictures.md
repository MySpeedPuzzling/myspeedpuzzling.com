# Pictures beside a puzzle's main one

A puzzle has one **main picture** (`puzzle.image`): the artwork, shown everywhere. Beside it a puzzle can have a photo of
its **box**, because the box tells two editions apart: brand, number, pieces. The table `puzzle_picture` holds it.

| Step | What | State |
|---|---|---|
| 1 | The table, moderators add / replace / remove the box picture, "Use as the box picture" on the history, the puzzle page shows it | built 2026-12-29 |
| 2a | The four answers: moderators keep both pictures when a suggestion brings the other kind, "Put both pictures back" | built 2026-12-29 |
| 2b | A merge keeps another main picture as the box picture | built 2026-12-29 |
| 3 | Players send a photo of the box with a new puzzle or a suggestion, "This picture is wrong" | open |

## What there is (step 1)

- **`PuzzlePicture`**: puzzle, kind (`box`, `other`), stored file, ratio, position, who added it and when. One box per puzzle
  (`custom_puzzle_picture_one_box`), up to four `other` ones (the back or a side of the box, another edition's box). `other`
  comes only from a merge so far and no page shows it yet.
- **The main picture stays where it was** and nothing that reads it changed.
- **File names are random** (`PuzzlePictureStorage`), so a puzzle that becomes secret later has nothing to rename.
- **Who added it** is for moderators only, and empty once that account is deleted.

### Where it shows

On the puzzle's page: small, on the corner of the main picture, with the word "Box". A tap opens it in the same viewer.
It is a CSS background: the page keeps one `<img>` of the puzzle, the one search engines take, and `og:image` and the
structured data name the main picture. It costs no statement (`GetPuzzleSummary` reads it with
`GetPuzzlePictures::sqlBoxPicture()`).

On the puzzle's card only in the large picture, as the second one; the card itself shows the main one (`GetPuzzleCard`, the same
column). The box of several puzzles below costs the card one statement, asked only with a main picture and no box picture of its own.

Lists, event pages, rounds, displays, overlays and the API do not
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

### The four answers

A suggested picture is answered on its card in "Picture proposals" and on the request's own page, always in this order
(`PictureAnswer`, picked by Jan 2026-12-29):

| Key | Answer | Main picture | Box picture |
|---|---|---|---|
| 1 (A) | New main picture | the suggested one | stays |
| 2 | New main picture, the old one becomes the box picture | the suggested one | a copy of the old main one |
| 3 | Box picture, the main one stays | stays | a copy of the suggested one |
| 4 (R) | Keep as it is | stays | stays |

- **The number is the key**, so an answer that is left out leaves its number out too, and the order never follows what the
  image pipeline thinks of the picture: whoever decides a hundred cards decides by habit. None of them is coloured, which
  one is right differs from picture to picture.
- **Before the tap** each answer shows the result, and says when a picture goes to the history. The page sends the box
  picture it showed: another one by now refuses the answer (`BoxPictureChangedMeanwhile`), else the sentence would not be true.
- **Without a main picture** there are 1 and 4; 2 and 3 sent anyway give the main picture. **While the puzzle or its picture
  is hidden** too, and there the server refuses 2 and 3 (`PuzzleBoxPicture::assertApplicable()`), also from an admin, who may
  give a secret puzzle a new main picture.
- **The first three approve the request.** For 3 the player reads that their picture is the picture of the box
  (`NotificationType::PuzzleChangeRequestPictureIsBox`). On a card, 4 rejects it with a kind sentence.
- **The decision log keeps the old words** for the main picture (`details.image` = `proposed` / `keep` / `upload`): the image
  pipeline measures itself by them and stops at one it does not know. A crop taken as the box picture is therefore `keep`,
  and `details.boxPicture` (`from_main` / `from_proposal`) says the rest.
- The internal API's approval always means answer 1.

**"Put both pictures back"** stands under a history line that changed both pictures at once, as long as the puzzle still has
the two it left (`PuzzleHistoryEntry::leftBothPictures()`, `PutBothPicturesBack`): the same two pictures again, or no box
picture where there was none. It writes one new line, which has the button too. The box picture stays its uploader's: the line that replaced it keeps
their id (`details.before.boxImageAddedById`), "Use as the box picture" reads it too.

### Merges

`MergedPuzzlePictures`: the puzzle that stays keeps its box picture; the box of a merged one becomes a further picture, or the
box when there was none. With four further ones already, the row goes and its file stays. The audit holds every row as it was
(`migrated.puzzlePictures`), and the revert gives them back, except a picture replaced or removed since
(`notRestored.puzzlePictures`).

**"Keep the other one as the box picture"** stands at the end of the review's picture card (`admin/_merge_box_picture.html.twig`,
`merge_review_controller.js`), never ticked by itself. The merge then puts a copy of that main picture in the box's place
(`ApprovePuzzleMergeRequest::$keptAsBoxPuzzleId`), whoever approves is the one who added it.

- One row for every main picture that is not picked, each with the result as a small picture, at most one ticked. With two
  pictures the tick means "the other one" and stays when the main picture is switched; with more it belongs to one picture and
  goes when that one becomes the main picture. Beside a new photo every old one is offered.
- **It comes first**: the box picture of the puzzle that stays goes to the history, the box of a merged one becomes a further
  picture. "Box picture now" is the one the merged puzzle would have without the tick (`MergeBoxPictures`), and the line under
  the words says which of the two happens to it.
- **The server refuses** the main picture itself, a puzzle outside the merge, any hidden picture, and a box picture that is
  another one than the page showed (`BoxPictureChangedMeanwhile`) - before anything changes.
- **History**: the merge's line shows the box picture too (`details.before` / `details.after`), with "Use as the box picture"
  for the one it replaced, and "Put both pictures back" when it changed the main picture as well.
- **Revert**: that box picture goes, the one it replaced comes back with its uploader and date. Changed since, it stays
  (`notRestored.puzzlePictures`).
- The internal API and "merge" in the approval queue keep none: nobody looked at the two pictures there.

### Files

A replaced picture stays in the storage as long as the history or a merge names it
(`GetStoredFileReferences::neededByHistoryAmong()`, [puzzle-approvals.md](puzzle-approvals.md) "Restoring a picture").

**Doctrine writes new rows before it deletes old ones**, so a replaced box picture keeps its row
(`PuzzlePicture::replaceWith()`); a delete and an insert in one flush would break the one-box index.
