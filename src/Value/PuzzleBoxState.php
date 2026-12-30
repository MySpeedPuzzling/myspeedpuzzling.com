<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;

/**
 * A box as it is, or as a moderator is about to leave it - what a suggested change is compared with (PuzzleBoxProposal).
 */
readonly final class PuzzleBoxState
{
    /**
     * @param array<string, PuzzleBoxPlace> $places By lower-case puzzle id
     */
    private function __construct(
        public PuzzleBoxNames $names,
        // Null = not to be compared with (withoutNumber())
        public null|int $puzzlesCount,
        public array $places,
    ) {
    }

    /**
     * @param list<PuzzleBoxItem> $items
     * @param array<string, string> $mergedNow Puzzle id => the puzzle it is merged into by the merge running right now
     */
    public static function of(PuzzleBox $box, array $items, array $mergedNow = []): self
    {
        $places = [];

        foreach ($items as $item) {
            $puzzleId = strtolower($item->puzzle->id->toString());
            $places[strtolower($mergedNow[$puzzleId] ?? $puzzleId)] = $item->place();
        }

        return new self(PuzzleBoxNames::of($box), $box->puzzlesCount, $places);
    }

    /**
     * For an answer to a player while a puzzle inside is secret: "the box says 5 already" would tell them there is one more.
     */
    public function withoutNumber(): self
    {
        return new self($this->names, null, $this->places);
    }

    /**
     * As EditPuzzleBoxHandler will save it.
     */
    public function changedTo(PuzzleBoxContent $content): self
    {
        $places = [];

        foreach ($content->places as $place) {
            $places[strtolower($place->puzzleId)] = $place;
        }

        return new self(
            new PuzzleBoxNames(
                $content->name,
                $content->alternativeNames !== null ? $content->nameLanguage : $this->names->language,
                ($content->alternativeNames ?? $this->names->others)->cleanedFor($content->name),
            ),
            $content->puzzlesCount,
            $places,
        );
    }
}
