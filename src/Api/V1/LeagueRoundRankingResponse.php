<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * Everybody of one week in one ranking (leagues/side-tables.md, `?table=everybody&round=<week position>`).
 */
final readonly class LeagueRoundRankingResponse
{
    /** @var array<LeagueRoundRankingRowResponse> */
    public array $rows;

    /**
     * @param array<LeagueRoundRankingRowResponse> $rows
     */
    public function __construct(
        public int $week,
        public string $format,
        array $rows,
        /** not everybody solved the same puzzle that week: a rank is one among who solved the same */
        public bool $rankedByPuzzle = false,
    ) {
        $this->rows = $rows;
    }
}
