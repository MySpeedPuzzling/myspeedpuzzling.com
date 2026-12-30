<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * One row the player ticked on "Your official times": the entry (and the puzzle of a `pick` round's), with the puzzle and
 * the result they saw. A result the organiser corrected meanwhile is another choice, so it is never saved unseen.
 */
readonly final class OfficialTimeChoice
{
    public function __construct(
        public string $entryRef,
        public null|string $roundPuzzleId,
        public string $puzzleId,
        public null|int $seconds,
        public null|int $piecesPlaced,
    ) {
    }

    public static function tryFrom(mixed $value): null|self
    {
        $parts = is_string($value) ? explode('|', $value) : [];

        if (count($parts) !== 4) {
            return null;
        }

        [$entry, $roundPuzzleId, $puzzleId, $result] = $parts;
        $ref = RoundEntryRef::tryFromString($entry);

        if (
            $ref === null
            || ($roundPuzzleId !== '' && Uuid::isValid($roundPuzzleId) === false)
            || Uuid::isValid($puzzleId) === false
            || preg_match('/^([sp])(\d{1,7})$/D', $result, $matches) !== 1
        ) {
            return null;
        }

        return new self(
            entryRef: $ref->toString(),
            roundPuzzleId: $roundPuzzleId !== '' ? strtolower($roundPuzzleId) : null,
            puzzleId: strtolower($puzzleId),
            seconds: $matches[1] === 's' ? (int) $matches[2] : null,
            piecesPlaced: $matches[1] === 'p' ? (int) $matches[2] : null,
        );
    }

    /**
     * What the form sends for a ticked row
     */
    public function toString(): string
    {
        return $this->key() . '|' . $this->puzzleId . '|' . ($this->seconds !== null ? 's' . $this->seconds : 'p' . (int) $this->piecesPlaced);
    }

    /**
     * The row, whatever its result says
     */
    public function key(): string
    {
        return $this->entryRef . '|' . $this->roundPuzzleId;
    }
}
