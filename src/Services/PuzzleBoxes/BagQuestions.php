<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use SpeedPuzzling\Web\Query\GetFirstSolves;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetWholeOfBag;
use SpeedPuzzling\Web\Results\BagQuestion;
use SpeedPuzzling\Web\Results\PuzzleBag;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\BagQuestionFeature;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PuzzleBagName;

/**
 * Which puzzle is asked about, its bags and how far the player is with them (docs/features/bag-question.md). Anything else -
 * a smaller puzzle, a box of several puzzles that are no bags - costs no statement or gets no question.
 */
readonly final class BagQuestions
{
    /** Brands put the pieces of a puzzle into numbered bags from here on */
    public const int MIN_PIECES_OF_WHOLE = 6000;

    public function __construct(
        private BagQuestionFeature $bagQuestionFeature,
        private GetPuzzleBoxes $getPuzzleBoxes,
        private GetPuzzleBoxSuggestions $getPuzzleBoxSuggestions,
        private GetPuzzleOverview $getPuzzleOverview,
        private GetFirstSolves $getFirstSolves,
        private GetWholeOfBag $getWholeOfBag,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * As the form opens with it. In the add form "One bag" is chosen for whoever has some of the bags already, or comes from
     * "Add the next bag"; an edited result stays what it is until the player says otherwise.
     */
    public function forForm(PuzzleOverview $puzzle, string $playerId, bool $editing = false, bool $nextBag = false): null|BagQuestion
    {
        $question = $this->bagQuestionFeature->isOn() ? $this->about($puzzle, $playerId, knowsWhole: $editing === false) : null;

        if ($question === null || $editing) {
            return $question;
        }

        $isUnderway = $nextBag || $question->solved() > 0;

        return $isUnderway && $question->allSolved() === false ? $question->answered(BagQuestion::BAG) : $question;
    }

    /**
     * How far the player is after a result on this puzzle, null = it is no bag
     */
    public function afterResultOn(string $puzzleId, string $playerId): null|BagQuestion
    {
        $wholeId = $this->bagQuestionFeature->isOn() ? $this->getWholeOfBag->of($puzzleId) : null;

        if ($wholeId === null || $wholeId === $puzzleId || $this->secretPuzzleAccess->isHiddenFromViewer($wholeId)) {
            return null;
        }

        $question = $this->about($this->getPuzzleOverview->byId($wholeId), $playerId);

        return $question?->bag($puzzleId) === null ? null : $question;
    }

    /**
     * @param bool $knowsWhole false = a result on the whole is not said ("Edit time": it is the very one that is open)
     */
    public function about(PuzzleOverview $whole, string $playerId, bool $knowsWhole = true): null|BagQuestion
    {
        if ($whole->piecesCount < self::MIN_PIECES_OF_WHOLE) {
            return null;
        }

        $marks = $this->marksOfBags($whole, $playerId);

        if ($marks === null) {
            return null;
        }

        $bags = [];

        foreach ($this->getPuzzleOverview->byIds(array_keys($marks)) as $puzzle) {
            if ($puzzle->piecesCount < $whole->piecesCount) {
                $bags[] = new PuzzleBag($puzzle->puzzleId, $marks[$puzzle->puzzleId], $puzzle->piecesCount, $puzzle->puzzleImage, $puzzle->manufacturerId);
            }
        }

        usort($bags, static fn (PuzzleBag $a, PuzzleBag $b): int => PuzzleBagName::compare($a->mark, $b->mark));
        $bagIds = array_map(static fn (PuzzleBag $bag): string => $bag->puzzleId, $bags);
        $solves = $this->getFirstSolves->ofPlayer($playerId, [$whole->puzzleId, ...$bagIds]);
        $seconds = array_intersect_key($solves, array_flip($bagIds));

        return new BagQuestion(
            wholeId: $whole->puzzleId,
            wholeName: $whole->puzzleName,
            wholePieces: $whole->piecesCount,
            bags: $bags,
            solvedIds: array_keys($seconds),
            wholeSolved: $knowsWhole && array_key_exists($whole->puzzleId, $solves),
            // Only where every bag has a time
            secondsTogether: $seconds !== [] && count($seconds) === count($bags) && in_array(null, $seconds, true) === false ? array_sum($seconds) : null,
        );
    }

    /**
     * @return null|array<string, string> The mark by the id of each bag, null = this puzzle is not asked about
     */
    private function marksOfBags(PuzzleOverview $whole, string $playerId): null|array
    {
        $marks = [];

        foreach ($this->getPuzzleBoxes->ofPuzzle($whole->puzzleId) as $box) {
            $ofBox = $places = [];

            foreach ($box->puzzles as $puzzle) {
                // One of several puzzles in a box
                if ($puzzle->puzzleId === $whole->puzzleId) {
                    return null;
                }

                $places[$puzzle->puzzleId] = $puzzle->label ?? (string) $puzzle->number;
                $ofBox[$puzzle->puzzleId] = PuzzleBagName::markOf($puzzle->label, $puzzle->puzzleName, $whole->puzzleName);
            }

            // A calendar: its doors together are one picture, but nobody calls them bags
            if (array_filter($ofBox, is_string(...)) === []) {
                return null;
            }

            foreach ($ofBox as $puzzleId => $mark) {
                $marks[$puzzleId] = $mark ?? $places[$puzzleId];
            }
        }

        $waiting = array_values(array_diff($this->getPuzzleBoxSuggestions->waitingWith($whole->puzzleId, $playerId)->puzzleIds ?? [], [$whole->puzzleId, ...array_keys($marks)]));

        if ($waiting === []) {
            return $marks;
        }

        $hidden = $this->secretPuzzleAccess->hiddenFromViewerAmong($waiting);

        foreach ($this->getPuzzleOverview->byIds($waiting) as $puzzle) {
            $mark = isset($hidden[$puzzle->puzzleId]) ? null : PuzzleBagName::markOf(null, $puzzle->puzzleName, $whole->puzzleName);

            if ($mark !== null) {
                $marks[$puzzle->puzzleId] = $mark;
            }
        }

        return $marks;
    }
}
