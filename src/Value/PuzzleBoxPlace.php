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
     * Places kept as `[{puzzleId, label}]` - "all as one" is a moderator's word and never among them.
     *
     * @return list<self>
     */
    public static function fromStored(mixed $rows): array
    {
        $places = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row['puzzleId'] ?? null)) {
                $label = $row['label'] ?? null;
                $places[] = new self($row['puzzleId'], is_string($label) ? $label : null);
            }
        }

        return $places;
    }

    /**
     * The letter a brand marks a bag with: "Bag C" and "C" are both C. A puzzle of ten bags ends with J.
     */
    public static function letterIn(null|string $label): null|string
    {
        return preg_match('/(?:^|\s)([A-J])$/u', $label ?? '', $match) === 1 ? $match[1] : null;
    }

    public static function numberOfLetter(string $letter): int
    {
        return ord($letter) - ord('A') + 1;
    }

    /**
     * How many puzzles these are in the box - "Day 4" twice is one day the catalogue has twice, all as one is none.
     *
     * @param list<self> $places
     */
    public static function countInside(array $places): int
    {
        $inside = [];

        foreach ($places as $place) {
            if ($place->wholeAsOne === false) {
                $number = preg_match('/\d+/', $place->label ?? '', $match) === 1 ? (int) $match[0] : null;
                $inside[$number ?? $place->label ?? $place->puzzleId] = true;
            }
        }

        return count($inside);
    }

    /**
     * "Day 3" before "Day 12", "Bag A" before "Bag B", all as one last - left as they are when one of them has neither
     * number nor letter.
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
            } elseif (($letter = self::letterIn($place->label)) !== null) {
                $numbers[$place->puzzleId] = self::numberOfLetter($letter);
            } else {
                return $places;
            }
        }

        usort($places, static fn (self $a, self $b): int => $numbers[$a->puzzleId] <=> $numbers[$b->puzzleId]);

        return $places;
    }
}
