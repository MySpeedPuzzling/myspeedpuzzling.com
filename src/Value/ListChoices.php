<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\PuzzleListInsight;
use SpeedPuzzling\Web\Results\SellSwapListItemOverview;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Results\WishListItemOverview;

/**
 * What a list of the library can be filtered by (templates/filters/_list.html.twig): a filter that every puzzle passes, or
 * that has one choice only, is not offered.
 */
readonly final class ListChoices
{
    private function __construct(
        public bool $pieces,
        public bool $brand,
        public bool $artist,
        public bool $difficulty,
    ) {
    }

    /**
     * @param iterable<CollectionItemOverview|WishListItemOverview|UnsolvedPuzzleItem|SellSwapListItemOverview> $items
     * @param array<string, PuzzleListInsight> $insights by puzzle
     */
    public static function of(iterable $items, array $insights, bool $withDifficulty): self
    {
        $pieces = [];
        $brands = [];
        $artists = [];
        $levels = [];
        $puzzles = 0;

        foreach ($items as $item) {
            $puzzles++;

            // A whole box counts once for each choice it has
            if ($item instanceof SellSwapListItemOverview && $item->box !== null) {
                $values = OfferRowValues::of($item, $insights);
                $pieces += array_fill_keys($values->pieces, true);
                $brands += array_fill_keys($values->brands, true);
                $levels += array_fill_keys($values->difficulties, true);

                foreach ($values->artists->ids() as $artistId) {
                    $artists[$artistId] = ($artists[$artistId] ?? 0) + 1;
                }

                continue;
            }

            $insight = $insights[$item->puzzleId] ?? null;

            $pieces[$item->piecesCount] = true;
            $levels[$insight->difficultyTier->value ?? 0] = true;

            if ($item->manufacturerName !== null && $item->manufacturerName !== '') {
                $brands[$item->manufacturerName] = true;
            }

            foreach ($insight?->artists->ids() ?? [] as $artistId) {
                $artists[$artistId] = ($artists[$artistId] ?? 0) + 1;
            }
        }

        return new self(
            pieces: count($pieces) > 1,
            brand: count($brands) > 1,
            // One artist is a choice too while other puzzles name nobody or somebody else
            artist: $artists !== [] && min($artists) < $puzzles,
            difficulty: $withDifficulty && count($levels) > 1,
        );
    }
}
