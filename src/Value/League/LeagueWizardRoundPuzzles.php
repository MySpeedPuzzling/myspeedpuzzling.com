<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Message\EditCompetitionRound;

/**
 * One night's puzzles in the league wizard's "Which puzzle each night?" (SetUpLeagueWizardPuzzles): the catalogue
 * puzzles and the new ones (keys of the message's `newPuzzles`) the round holds afterwards, and the round's format when
 * it changes (EditCompetitionRound with every other field kept - pick 1 of the pool, or one result for one puzzle).
 */
final readonly class LeagueWizardRoundPuzzles
{
    /**
     * @param list<string> $catalogueIds lower case
     * @param list<string> $newPuzzleKeys
     */
    public function __construct(
        public string $roundId,
        public string $competitionId,
        public array $catalogueIds,
        public array $newPuzzleKeys = [],
        public null|EditCompetitionRound $format = null,
    ) {
        if ($format !== null && ($format->roundId !== $roundId || $format->competitionId !== $competitionId || $format->puzzleFormat === null)) {
            throw new \InvalidArgumentException('The format is the round\'s own.');
        }
    }
}
