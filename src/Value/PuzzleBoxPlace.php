<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a moderator says about one puzzle of a box, in the order of the box (docs/features/multi-box/README.md).
 */
readonly final class PuzzleBoxPlace
{
    public null|string $label;

    public function __construct(
        public string $puzzleId,
        null|string $label = null,
        public bool $wholeAsOne = false,
    ) {
        $label = trim($label ?? '');
        $this->label = $label === '' ? null : $label;
    }

    /**
     * "Day 3" before "Day 12", all as one last - left as they are when one of them has no number.
     *
     * @param list<self> $places
     * @return list<self>
     */
    public static function inNumberOrder(array $places): array
    {
        $numbers = [];

        foreach ($places as $place) {
            if ($place->wholeAsOne) {
                $numbers[$place->puzzleId] = PHP_INT_MAX;
            } elseif (preg_match('/\d+/', $place->label ?? '', $match) === 1) {
                $numbers[$place->puzzleId] = (int) $match[0];
            } else {
                return $places;
            }
        }

        usort($places, static fn (self $a, self $b): int => $numbers[$a->puzzleId] <=> $numbers[$b->puzzleId]);

        return $places;
    }
}
