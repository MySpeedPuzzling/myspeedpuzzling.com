# Pictures beside a puzzle's main one

A puzzle has one **main picture** (`puzzle.image`): the artwork, shown everywhere. Beside it a puzzle can have a photo of
its **box**, because the box tells two editions apart: brand, number, pieces. The table `puzzle_picture` holds it.

| Step | What | State |
|---|---|---|
| 1 | The table, moderators add / replace / remove the box picture, "Use as the box picture" on the history, the puzzle page shows it | built 2026-12-29 |
| 2a | The four answers: moderators keep both pictures when a suggestion brings the other kind, "Put both pictures back" | built 2026-12-29 |
| 2b | A merge keeps another main picture as the box picture | built 2026-12-29 |
| 3a | Players send a picture of the box with "Suggest a change" | built 2026-12-29 |
| 3b | "This picture is wrong" under the box picture of today | built 2026-12-29 |
| 3c | The puzzle card's large picture swipes to the box | open |

"Add a puzzle" asks for no picture of the box: its form stays as short as it is.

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
- The internal API's approval gives no answer: a picture goes where it was suggested for, 1 or 3 ("What players do").

**"Put both pictures back"** stands under a history line that changed both pictures at once, as long as the puzzle still has
the two it left (`PuzzleHistoryEntry::leftBothPictures()`, `PutBothPicturesBack`): the same two pictures again, or no box
picture where there was none. It writes one new line, which has the button too. The box picture stays its uploader's: the line that replaced it keeps
their id (`details.before.boxImageAddedById`), "Use as the box picture" reads it too.

### What players do

"Suggest a change" has a second field, **"Picture of the box"**, under "Picture of the puzzle"
(`ProposePuzzleChangesFormData::$boxPhoto`). It shows the box picture of today, says when that one belongs to a box with
several puzzles (it is never changed from here: a new one is this puzzle's own), or asks for one. The tips for a good photo
stand at the first field only, they say "not the entire box". The words "Picture of the puzzle" replaced "New Photo", so that
the two fields say what each is for.

- **Which picture is meant is a column**, `puzzle_change_request.proposed_image_place` (`ProposedPicturePlace`): `box`, else
  the main one, as in every row from before.
- **One suggestion holds one picture.** The picture of the box is always a suggestion of its own, also when it is sent
  together with other changes: the form says so once a photo is chosen and "Your 2 suggestions wait for review" after it. So both
  pictures at once are **two cards** for the moderator, each with its four answers, two answers in the bell, two lines "waits
  for review" - each under its field, each taken back alone - and two of the five waiting places.
- **Room for one only**: nothing is half sent. The form comes back (422) with the reason at the field, everything typed and
  both photos kept. Sent without the picture of the box, the rest goes.
- **While the puzzle or its picture is hidden** there is no field and no hint that there could be one, and the server refuses
  the photo (`PuzzleIsStillSecret`), also from an admin (`BoxPictureToSuggest`, `PuzzleBoxPicture::assertPuzzleShown()`).

**"This picture is wrong"** is a tick under the box picture of today (another puzzle, another box, or hard to read). It is a
suggestion of its own too, without a photo: `puzzle_change_request.wrong_box_picture` holds the path of the picture meant.

- **The form names the picture by its fingerprint** (`BoxPictureNow::fingerprint()`), the server compares it with the one the
  puzzle has. Another one by now: nothing is sent, the form comes back with the new picture and no tick.
- **No tick** without a box picture, under the picture of a box with several puzzles (it belongs to the box), and while the
  puzzle is hidden. With a new photo chosen too only the photo is sent: it takes the place of the wrong one, and
  the tick gives way to a sentence that says so.
- **Not asked twice**: while the same suggestion of this player waits, its line (`suggest-box-said`) hides the tick. Taken back
  in place, the line goes and the tick is there again.
- **It closes by itself** (`AlreadyApplied`) once the puzzle's box picture is another one or gone, whoever changed it and
  however (`OutdatedPuzzleRequests::isApplied()`); a merge that takes the picture along keeps it open.
- **Two answers** on the card: "Keep as it is" (4) and **"Take the box picture away" (5)**, a key of its own, so that no key
  changes its meaning. It goes to the history like every removed one, which puts it back with its uploader.
- **Approved means taken away**, whoever approves: from the card, from the request's own page, and from the internal API only
  with the field `boxImageWrong` (else 422). A picture that is not the one meant is never taken away.
- The path in the request is only compared: no page, address or answer of an API names it. The removal's line in the history
  holds the path as every removal does.

**The add and the edit form of a result ask for the box too** while the puzzle has no picture of it: the same suggestion, sent
after the result is saved ([result-photos.md](result-photos.md) "The photo of the box").

**The moderator** reads the label "Player's suggestion" at the answer the player meant (1 or 3; never on a crop of the image
pipeline). Order and keys stay, nothing is chosen on a card by itself. The request's own page starts with that answer.

- **No main picture yet**: the photo of the box becomes the main one, as everywhere, and the label stands at 1.
- **Hidden since it was sent**: it cannot go where it belongs, and "Keep as it is" would throw a good photo away. So it is in no
  list and no count (the team's "Not sure" included), for admins too, until the puzzle is shown, and is back then by itself
  (`GetPuzzleChangeRequests::sqlDecidableNow()`). Its own page says so, offers 1 and 4 without the label and starts with 4.
- **The internal API** never puts a photo of the box in the main picture's place: `selectedFields` `image`, which is all an
  older caller knows, and `boxImage` both put it in the box's place. A hidden puzzle answers 409, `boxImage` alone on a
  suggestion of a main picture 422; both together, as a caller selecting every field sends them, are fine.
- The player reads the usual "approved": the picture went where they sent it.

**Who reads a suggested picture**, and what a picture of the box means there:

| Place | A picture of the box | A box picture called wrong |
|---|---|---|
| `PuzzleProposalChanges` | the field `boxImage`, never `image`; two photos never count as the same | the field `boxImageWrong`; the same one said twice waits already |
| `GetPendingPuzzleProposals` | waits under its own field; "Box picture" in the moderators' summary; does not lock `image` for the pipeline | the same: under the box field, no lock |
| `WaitingSuggestionWords` | "a picture of the box" | "the picture of the box is wrong" |
| `GetPuzzleChangeRequests`, picture queue and its count | a card like any other | a card with two answers |
| `OtherProposal` | shown beside the other ones, "as the box picture" when the places differ | no picture, so not shown there |
| `PuzzleChangeRequestOverview` | "Box picture"; another main picture since then does not make it outdated | "Box picture is wrong" |
| `PuzzleChangeRequestOutcome` | the line "Box picture", or that it became the main one | the line "Box picture", what was asked and what happened |
| `GetPuzzleHistory` | "A picture of the box" | "The box picture is wrong" |
| `GetPuzzlesNeedingImprovement` | does not count as a new main picture: the need stays | the same |
| "Puzzles needing improvement", the row after sending | its badge changes for a main picture only | the same |
| `GetChangeRequestsForInternalApi` | `proposedImagePlace`, `decision.boxPicture` | `boxImageWrong` |
| `GetAiExportRows` | the changed field is `boxImage`, so the crops' numbers stay clean | the changed field is `boxImageWrong` |
| Reject, take back | the file is deleted, as for any picture | it has no file, the puzzle's one stays |
| `GetStoredFileReferences`, `PuzzleChangeRequestRepository`, `PuzzleImageStorage` | the file is one of the request's, whichever picture it is | not a file of the request: the puzzle's row or the history names it |
| `tools/puzzle-vision` | reads the pipeline's own requests only, they are always main pictures | never sees one |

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
