<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;
use SpeedPuzzling\Web\Value\OtherLineUpsRequest;

/**
 * Far too fast pair/team results that are in good company (docs/features/suspicious-time-review.md, "Pairs and teams"):
 * enough other pairs - for a team other teams - took at most AS_FAST_MAX_RATIO × the time on the same puzzle. Some
 * puzzles are raced for records and far easier than their piece count says; the time is then no mistake. An imported
 * event result nobody has claimed counts too, a time awaiting verification never does. Each line-up once, however often
 * it solved the puzzle.
 *
 * Only keeps the scan quiet: nobody is ever raised because of other people's times, and nothing about them is shown.
 */
readonly final class GetOtherLineUpsAsFast
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<OtherLineUpsRequest> $requests
     * @return list<string> the keys of those with enough others as fast
     */
    public function among(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $query = <<<SQL
SELECT request.key
FROM unnest(
    CAST(:keys AS text[]),
    CAST(:puzzleIds AS uuid[]),
    CAST(:types AS text[]),
    CAST(:teamIds AS uuid[]),
    CAST(:seconds AS int[]),
    CAST(:excludeTimeIds AS uuid[])
) AS request(key, puzzle_id, puzzling_type, team_id, seconds, exclude_time_id)
INNER JOIN puzzle_solving_time other
    ON other.puzzle_id = request.puzzle_id
    AND other.puzzling_type = request.puzzling_type
    AND other.puzzling_team_id IS DISTINCT FROM request.team_id
    AND other.id IS DISTINCT FROM request.exclude_time_id
    AND other.suspicious = false
    AND other.seconds_to_solve > 0
    AND other.seconds_to_solve <= request.seconds * CAST(:maxRatio AS double precision)
GROUP BY request.key
HAVING COUNT(DISTINCT other.puzzling_team_id) >= :minLineUps
SQL;

        /** @var list<string> $keys */
        $keys = $this->database->fetchFirstColumn($query, [
            'keys' => self::arrayLiteral(array_map(static fn (OtherLineUpsRequest $request): string => $request->key, $requests)),
            'puzzleIds' => self::arrayLiteral(array_map(static fn (OtherLineUpsRequest $request): string => $request->puzzleId, $requests)),
            'types' => self::arrayLiteral(array_map(static fn (OtherLineUpsRequest $request): string => $request->puzzlingType->value, $requests)),
            'teamIds' => self::arrayLiteral(array_map(static fn (OtherLineUpsRequest $request): string => $request->puzzlingTeamId ?? 'NULL', $requests)),
            'seconds' => self::arrayLiteral(array_map(static fn (OtherLineUpsRequest $request): string => (string) $request->seconds, $requests)),
            'excludeTimeIds' => self::arrayLiteral(array_map(static fn (OtherLineUpsRequest $request): string => $request->excludeTimeId ?? 'NULL', $requests)),
            'maxRatio' => SuspiciousTimeClassifier::AS_FAST_MAX_RATIO,
            'minLineUps' => SuspiciousTimeClassifier::AS_FAST_MIN_OTHER_LINE_UPS,
        ]);

        return $keys;
    }

    /**
     * Uuids, enum values and numbers only - nothing that needs quoting inside a Postgres array literal.
     *
     * @param array<string> $values
     */
    private static function arrayLiteral(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }
}
