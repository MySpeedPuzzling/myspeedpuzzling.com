<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleChoice;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The organiser's choices of which puzzles each division shows under "Puzzles this season" (the league's puzzles page,
 * the internal API `PUT /internal-api/leagues/{id}/puzzles`): every pair listed is set (`shown` true / false) or back to
 * automatic (null); pairs not listed keep their choice. `showTopTimes` null = unchanged. Only the league's divisions and
 * puzzles of the league's nights - all checked before anything changes.
 */
readonly final class SetLeagueDivisionPuzzles implements SerializedByLock
{
    /**
     * @param list<LeagueDivisionPuzzleChoice> $choices
     */
    public function __construct(
        public string $leagueId,
        public array $choices,
        public null|bool $showTopTimes = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
