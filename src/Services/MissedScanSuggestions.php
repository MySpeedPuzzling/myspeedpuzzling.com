<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\FindPuzzlesByBrandCodeInEan;
use SpeedPuzzling\Web\Query\FindPuzzlesByWaitingEan;
use SpeedPuzzling\Web\Results\MissedScanSuggestion;

/**
 * What our catalogue knows about a code no puzzle has (docs/features/barcode-scanner/missed-scan-suggestions.md): first
 * the puzzles other players with the same box picked, then those whose brand code the code carries. One place for the
 * add form, multiscan and the link that checks what was suggested.
 */
readonly final class MissedScanSuggestions
{
    private const int LIMIT = 5;

    public function __construct(
        private FindPuzzlesByWaitingEan $findPuzzlesByWaitingEan,
        private FindPuzzlesByBrandCodeInEan $findPuzzlesByBrandCodeInEan,
    ) {
    }

    /**
     * @param null|string $playerId who scanned, null = a guest
     *
     * @return list<MissedScanSuggestion> each puzzle once
     */
    public function forCode(string $code, null|string $playerId): array
    {
        $suggestions = [];

        foreach ($this->findPuzzlesByWaitingEan->byScannedCode($code, $playerId) as $puzzle) {
            $suggestions[$puzzle->puzzleId] = new MissedScanSuggestion($puzzle, pickedByAnotherPlayer: true);
        }

        foreach ($this->findPuzzlesByBrandCodeInEan->byScannedCode($code) as $puzzle) {
            $suggestions[$puzzle->puzzleId] ??= new MissedScanSuggestion($puzzle, pickedByAnotherPlayer: false);
        }

        return array_slice(array_values($suggestions), 0, self::LIMIT);
    }
}
