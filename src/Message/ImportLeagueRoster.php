<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\Roster\RosterTable;

/**
 * The organiser confirmed a league roster's preview (docs/features/leagues/roster-import.md "Confirm"): the handler
 * plans again under the league's lock and every venue event's participants lock, writes nothing unless the plan is still
 * the one the preview showed, then imports each venue's participants and upserts the league's teams - one transaction.
 */
readonly final class ImportLeagueRoster implements SerializedByLocks
{
    /**
     * @param array<mixed> $choices the organiser's choices as stashed
     * @param list<string> $competitionIds the venue events the preview imported into - their locks are taken
     */
    public function __construct(
        public string $leagueId,
        public RosterTable $roster,
        public array $choices,
        public array $competitionIds,
        public string $expectedFingerprint,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }

    public function moreLockKeys(): array
    {
        return array_values(array_map(CompetitionParticipantsLock::key(...), $this->competitionIds));
    }
}
