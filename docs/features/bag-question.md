# "What did you solve?" - a result on one bag of a big puzzle

A puzzle of many thousand pieces often comes in bags, each a picture of its own. People solve one bag in an evening and used to
save it on the whole puzzle. The result form asks: the whole puzzle, or one bag. **A bag is an ordinary puzzle** in the box of
the whole (`docs/features/multi-box/`), so its times, XP, statistics and pages work like those of any other.

On for everybody; the switch `BAG_QUESTION` (`feature_flags.md`) is the way back.

## Who is asked

- Only for a puzzle from 6,000 pieces (`BagQuestions::MIN_PIECES_OF_WHOLE`) that stands for the whole in its box, or has no box
  yet. A box whose puzzles are no bags (a calendar) is not asked about. Every other puzzle sees no change in the form.
- On the add form, on the add form once a puzzle is picked from the list (`/bag-question/{puzzleId}`, 204 = nothing to ask), in
  Edit time.
- Nothing is chosen beforehand, except for somebody who solved some of the bags and not all, or comes from "Add the next bag":
  "One bag". In Edit time never: an edited result stays what it is.

## Rules

- **No answer = the whole**, as it always was. **"One bag" is never saved as the whole**: without a letter the form comes back
  with "Tap your bag.", also when the switch went off in the meantime.
- A new bag needs what is printed on it (or one word for its picture), its pieces and a photo. The photo becomes its picture, which
  everybody sees: one line under the photo says so, only while a new bag is chosen (`data-bag-photo`), the same on both forms.
- A mark that exists already picks that bag, in the browser and on the server: no second C.
- **How many bags there are is known only when the pieces of the known ones add up to the whole** (`BagQuestion::inside()`).
  Until then: "3 bags solved", no bar, no "All bags solved!", and "Not here? Add this bag" is offered.

## How it works

- `AddFormBags` changes the request before the Symfony form reads it: the puzzle in it becomes the bag. Every check, message and
  handler after that sees a result on an ordinary puzzle; the form's handlers know nothing of bags.
- Edit time takes existing puzzles only, so the controller dispatches the same `AddPuzzle` first and then the edit. A time
  nobody can solve is refused before both, like in the add form (`docs/features/duplicate-results.md`). The form
  carries the id of the new bag (`bag_puzzle_id`): sent twice, it is added once and the result only moves. An id that
  belongs to another puzzle is not used, the bag gets a fresh one (`IsIdFreeForNewBag`).
- The form has two places for the question: under the card of the chosen puzzle, and under the list. "Change" puts the list in the
  card's place, and the question moves there with its answers, so only one is ever sent.
- **The question is seen once** (`assets/bring_into_sight.js`): flicking through the list moves the page too, and the question came
  300 px above what was visible. After a choice, once the page stands still, the puzzle and its question go under the header - only
  when the question or one of its two answers is out of sight, never while somebody types, and not when the list merely arrives
  (`chosen` in `ppm:piecesCountUpdated`). Whoever has touched or scrolled the page since the choice is left alone, also while the
  question is still on its way (`watchHands()`). An open answer still saves the whole.
- **Never together with "Who can see this puzzle?"**: that one is about a new puzzle, this one about a puzzle of the database. A new
  bag is everybody's, an "Only me" left from a name typed before is dropped.
- A refused form shows the whole again with the answer under it (`PuzzleAddFormType::showWholeOfBag()`).
- `assets/picked_bag.js` tells the other scripts of the form which puzzle and how many pieces they judge (pace, first try).
- The name of a bag in the catalogue is "Whole, Bag C" (`PuzzleBagName`).
- After a saved bag the result page has one card with the next step (`_after_bag.html.twig`) in place of "Add another solve".

Tests: `BagQuestionTest`, `BagQuestionScriptTest`, `PuzzleBagNameTest`.
