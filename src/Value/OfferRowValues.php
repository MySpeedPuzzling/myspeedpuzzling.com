<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PuzzleListInsight;
use SpeedPuzzling\Web\Results\SellSwapListItemOverview;

/**
 * What a row of a seller's list is filtered and ordered by in the browser (assets/list_rows.js). A whole box has the values of
 * every puzzle it shows, so it stays when one of them fits the filter. Nothing here is of a hidden puzzle (OfferedBox).
 *
 * Two filters at once can be answered by two puzzles of the box: the marketplace asks for one that passes both, here a box
 * whose puzzles differ in brand and in pieces stays once more than it should.
 */
readonly final class OfferRowValues
{
    /**
     * @param list<int> $pieces
     * @param list<string> $brands
     * @param list<int> $difficulties 0 = not rated yet
     */
    private function __construct(
        public array $pieces,
        public array $brands,
        public PuzzleArtists $artists,
        public array $difficulties,
        // Of a box its easiest puzzle and its hardest, of those with a rating
        public null|float $easiest,
        public null|float $hardest,
    ) {
    }

    /**
     * @param array<string, PuzzleListInsight> $insights by puzzle
     */
    public static function of(SellSwapListItemOverview $item, array $insights): self
    {
        $puzzleIds = self::puzzleIds($item);
        $artists = [];
        $difficulties = [];
        $scores = [];

        foreach ($puzzleIds as $puzzleId) {
            $insight = $insights[$puzzleId] ?? null;
            $difficulties[$insight->difficultyTier->value ?? 0] = true;

            if ($insight?->difficultyScore !== null) {
                $scores[] = $insight->difficultyScore;
            }

            foreach ($insight->artists->artists ?? [] as $artist) {
                $artists[$artist['id']] = $artist;
            }
        }

        ksort($difficulties);

        return new self(
            pieces: $item->box === null ? [$item->piecesCount] : $item->box->pieces(),
            brands: $item->box === null
                ? ($item->manufacturerName === null || $item->manufacturerName === '' ? [] : [$item->manufacturerName])
                : $item->box->brands(),
            artists: new PuzzleArtists(array_values($artists)),
            difficulties: array_keys($difficulties),
            easiest: $scores === [] ? null : min($scores),
            hardest: $scores === [] ? null : max($scores),
        );
    }

    /**
     * The puzzles a page asks the insights of
     *
     * @return list<string>
     */
    public static function puzzleIds(SellSwapListItemOverview $item): array
    {
        return $item->box === null ? [$item->puzzleId] : $item->box->puzzleIds();
    }
}
