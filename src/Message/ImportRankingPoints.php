<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;

/**
 * A checked file of points into a ranking (docs/features/leagues/ranking.md "Import"). `importId` = the import it makes, or
 * with `$replaces` the one whose own lines it replaces - never any others. `$namesMayBeShown` = the organiser says that
 * the names of this list may be public. `$seenLists` = LeagueRankingImport::keyOf() of the lists the organiser decided by;
 * others by then = refused (RankingListsChanged). null = not asked.
 */
readonly final class ImportRankingPoints implements SerializedByLock
{
    /**
     * @param list<RankingImportedLine> $lines
     */
    public function __construct(
        public string $leagueId,
        public string $importId,
        public bool $replaces,
        public string $fileName,
        public array $lines,
        public bool $namesMayBeShown,
        public null|string $actingPlayerId,
        public null|string $seenLists = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
