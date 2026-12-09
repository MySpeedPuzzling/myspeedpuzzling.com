<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CommunityFacts;
use SpeedPuzzling\Web\Results\CommunityPeriodFacts;
use SpeedPuzzling\Web\Value\CommunityScope;

/**
 * The Community page's fact cards (docs/features/home-feed/phase-1-community.md): one statement over the precomputed
 * community_period_stats - the scope's four periods and the world's (a country's share and rank are set against the
 * world). Aggregates without player identity: no blocklist or private-profile filtering applies; the privacy floor of
 * a tiny country is CommunityPeriodFacts::isBelowPrivacyFloor().
 */
readonly final class GetCommunityFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function forScope(CommunityScope $scope): CommunityFacts
    {
        $rows = $this->database
            ->executeQuery(
                'SELECT scope, period, period_start, period_end, puzzles, pieces, seconds, puzzlers, countries, new_puzzlers,
                    busiest_day, busiest_weekday, busiest_puzzles, favourite_pieces, favourite_pieces_puzzles, country_rank,
                    prev_puzzles, prev_pieces, prev_seconds, prev_puzzlers, prev_countries, prev_new_puzzlers
                 FROM community_period_stats
                 WHERE scope IN (:scope, :world)',
                ['scope' => $scope->key(), 'world' => CommunityScope::WORLD],
            )
            ->fetchAllAssociative();

        $world = [];
        $own = [];

        foreach ($rows as $row) {
            /**
             * @var array{
             *     period: string,
             *     scope: string,
             *     period_start: null|string,
             *     period_end: string,
             *     puzzles: int|string,
             *     pieces: int|string,
             *     seconds: int|string,
             *     puzzlers: int|string,
             *     countries: null|int|string,
             *     new_puzzlers: int|string,
             *     busiest_day: null|string,
             *     busiest_weekday: null|int|string,
             *     busiest_puzzles: null|float|string,
             *     favourite_pieces: null|int|string,
             *     favourite_pieces_puzzles: null|int|string,
             *     country_rank: null|int|string,
             *     prev_puzzles: null|int|string,
             *     prev_pieces: null|int|string,
             *     prev_seconds: null|int|string,
             *     prev_puzzlers: null|int|string,
             *     prev_countries: null|int|string,
             *     prev_new_puzzlers: null|int|string,
             * } $row
             */
            if ($row['scope'] === CommunityScope::WORLD) {
                $world[$row['period']] = $row;
            }

            if ($row['scope'] === $scope->key()) {
                $own[$row['period']] = $row;
            }
        }

        // A country nobody lives in has no rows of its own: once the world is computed it is a country with nobody
        // active - below the privacy floor in every period, in the world's windows
        if ($scope->country !== null) {
            foreach ($world as $period => $worldRow) {
                $own[$period] ??= [
                    'period' => $worldRow['period'],
                    'scope' => $scope->key(),
                    'period_start' => $period === 'all_time' ? null : $worldRow['period_start'],
                    'period_end' => $worldRow['period_end'],
                    'puzzles' => 0,
                    'pieces' => 0,
                    'seconds' => 0,
                    'puzzlers' => 0,
                    'countries' => null,
                    'new_puzzlers' => 0,
                    'busiest_day' => null,
                    'busiest_weekday' => null,
                    'busiest_puzzles' => null,
                    'favourite_pieces' => null,
                    'favourite_pieces_puzzles' => null,
                    'country_rank' => null,
                    'prev_puzzles' => null,
                    'prev_pieces' => null,
                    'prev_seconds' => null,
                    'prev_puzzlers' => null,
                    'prev_countries' => null,
                    'prev_new_puzzlers' => null,
                ];
            }
        }

        $periods = [];

        foreach ($own as $period => $row) {
            $worldRow = $world[$period] ?? null;
            $periods[$period] = CommunityPeriodFacts::fromDatabaseRow(
                $row,
                worldPuzzles: $worldRow === null ? 0 : (int) $worldRow['puzzles'],
                worldCountries: $worldRow === null ? 0 : (int) ($worldRow['countries'] ?? 0),
            );
        }

        return new CommunityFacts($scope, $periods);
    }
}
