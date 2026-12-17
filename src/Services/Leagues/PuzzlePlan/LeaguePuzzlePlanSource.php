<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Query\GetLeaguePuzzlePlanRows;
use SpeedPuzzling\Web\Query\GetLeagueStructure;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What a league's puzzle plan is made of, as read (LeaguePuzzlePlanReader::source()) - everything, whoever asks: what a
 * viewer may see of it is decided by whoever builds something from it.
 *
 * @phpstan-import-type LeagueStructure from GetLeagueStructure
 * @phpstan-import-type LeaguePlanEntry from GetLeaguePuzzlePlanRows
 */
#[Exclude]
final readonly class LeaguePuzzlePlanSource
{
    /**
     * @param LeagueStructure $structure
     * @param array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}> $teams
     * @param array{
     *     set: list<array{divisionId: null|string, puzzleId: string, copies: int}>,
     *     planned: array<string, array{puzzleId: string, byHand: bool}>,
     *     puzzles: array<string, array{name: string, pieces: int, brand: null|string, image: null|string, hidden: bool}>,
     * } $stored GetLeaguePuzzlePlanRows::stored()
     * @param array<string, list<LeaguePlanEntry>> $entries by round id
     */
    public function __construct(
        public array $structure,
        public LeagueIdentity $identity,
        public array $teams,
        public array $stored,
        public array $entries,
    ) {
    }
}
