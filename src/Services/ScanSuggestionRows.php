<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\MissedScanSuggestion;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Twig\PuzzleImageTwigExtension;

/**
 * The puzzles a missed scan suggests (docs/features/barcode-scanner/missed-scan-suggestions.md) as the add form's
 * scanner reads them: the shape of a found puzzle (SearchPuzzleByEanController), the picker option, a thumbnail URL
 * and why it is suggested - `player` (another player picked it for the code), `brand_code` (the code carries its brand
 * code) or `icecat` (what Open Icecat says it is).
 */
readonly final class ScanSuggestionRows
{
    public const string REASON_BRAND_CODE = 'brand_code';
    public const string REASON_PLAYER = 'player';
    public const string REASON_ICECAT = 'icecat';

    public function __construct(
        private PuzzleChoicesBuilder $puzzleChoicesBuilder,
        private PuzzleImageTwigExtension $puzzleImage,
    ) {
    }

    /**
     * @param list<MissedScanSuggestion> $suggestions
     *
     * @return list<array<string, mixed>>
     */
    public function ofOurCatalogue(array $suggestions, string $locale): array
    {
        $puzzles = static fn (bool $picked): array => array_values(array_map(
            static fn (MissedScanSuggestion $suggestion): PuzzleOverview => $suggestion->puzzle,
            array_filter($suggestions, static fn (MissedScanSuggestion $suggestion): bool => $suggestion->pickedByAnotherPlayer === $picked),
        ));

        return [
            ...$this->rows($puzzles(true), $locale, self::REASON_PLAYER),
            ...$this->rows($puzzles(false), $locale, self::REASON_BRAND_CODE),
        ];
    }

    /**
     * @param list<PuzzleOverview> $puzzles
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $puzzles, string $locale, string $reason): array
    {
        if ($puzzles === []) {
            return [];
        }

        $options = $this->puzzleChoicesBuilder->build($puzzles, $locale);
        $rows = [];

        foreach ($puzzles as $index => $puzzle) {
            $rows[] = [
                'id' => $puzzle->puzzleId,
                'name' => $puzzle->puzzleName,
                'piecesCount' => $puzzle->piecesCount,
                'image' => $puzzle->puzzleImage,
                'imageUrl' => $this->puzzleImage->getPuzzleImage($puzzle->puzzleImage, 'puzzle_small'),
                'ean' => $puzzle->puzzleEan,
                'brandCode' => $puzzle->puzzleIdentificationNumber,
                'brandId' => $puzzle->manufacturerId,
                'brandName' => $puzzle->manufacturerName,
                'option' => $options[$index],
                'reason' => $reason,
            ];
        }

        return $rows;
    }
}
