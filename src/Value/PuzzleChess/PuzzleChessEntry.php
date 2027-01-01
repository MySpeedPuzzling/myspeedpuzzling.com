<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

/**
 * One tap of a game. Only what its type needs is kept: whatever else a phone sends is left out, so no text gets into the record
 */
readonly final class PuzzleChessEntry
{
    private function __construct(
        public PuzzleChessEntryType $type,
        public int $atMs,
        public null|int $by,
        public null|int $side,
        public null|int $tookMs,
        public null|int $of,
    ) {
    }

    /**
     * @return null|self null for anything that is no entry at this place of the list
     */
    public static function fromMixed(mixed $entry, int $step): null|self
    {
        if (is_array($entry) === false || ($entry['step'] ?? null) !== $step || is_string($entry['type'] ?? null) === false) {
            return null;
        }

        $type = PuzzleChessEntryType::tryFrom($entry['type']);
        $atMs = $entry['atMs'] ?? null;
        $by = $entry['by'] ?? null;

        if ($type === null || is_int($atMs) === false || $atMs < 0 || in_array($by, [null, 0, 1], true) === false) {
            return null;
        }

        $side = in_array($type, [PuzzleChessEntryType::Start, PuzzleChessEntryType::Turn], true) ? $entry['side'] ?? null : null;
        $tookMs = $type->endsAStretch() ? $entry['tookMs'] ?? null : null;
        $of = $type === PuzzleChessEntryType::Back ? $entry['of'] ?? null : null;

        if (($side !== null && is_int($side) === false) || ($tookMs !== null && is_int($tookMs) === false) || ($of !== null && is_int($of) === false)) {
            return null;
        }

        return new self($type, $atMs, $by, $side, $tookMs, $of);
    }

    /**
     * @return array{step: int, by: null|int, atMs: int, type: string, side?: int, tookMs?: int, of?: int}
     */
    public function toArray(int $step): array
    {
        $entry = ['step' => $step, 'by' => $this->by, 'atMs' => $this->atMs, 'type' => $this->type->value];

        if ($this->side !== null) {
            $entry['side'] = $this->side;
        }

        if ($this->tookMs !== null) {
            $entry['tookMs'] = $this->tookMs;
        }

        if ($this->of !== null) {
            $entry['of'] = $this->of;
        }

        return $entry;
    }
}
