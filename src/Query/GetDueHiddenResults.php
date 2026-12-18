<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\RoundDay;

/**
 * The safety net's list (docs/features/hidden-results.md §5): every waiting hidden result whose moment has come - the
 * round's start as stored now when it waits for a round, else its own time. `:now` comes from the clock, never SQL.
 */
readonly final class GetDueHiddenResults
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string>
     */
    public function ids(DateTimeImmutable $now): array
    {
        // A round whose day became unknown later releases at the last day of its week (RoundDay)
        $roundStart = RoundDay::sqlLatestStart('round');
        $query = <<<SQL
SELECT hidden.id
FROM hidden_result hidden
LEFT JOIN competition_round round ON round.id = hidden.release_round_id
WHERE hidden.status = 'waiting'
    AND COALESCE({$roundStart}, hidden.release_at) <= :now
ORDER BY COALESCE({$roundStart}, hidden.release_at), hidden.id
SQL;

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery($query, [
            'now' => HiddenUntil::utcSeconds($now)->format('Y-m-d H:i:s'),
        ])->fetchFirstColumn();

        return $ids;
    }
}
