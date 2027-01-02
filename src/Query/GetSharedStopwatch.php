<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\LapsArrayDoctrineType;
use SpeedPuzzling\Web\Results\SharedStopwatchSavedResult;
use SpeedPuzzling\Web\Results\SharedStopwatchState;
use SpeedPuzzling\Web\Services\StopwatchJoinRules;
use SpeedPuzzling\Web\Value\Lap;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * One clock on several phones (StopwatchKind::Together), for its owner and who joined it. For anybody else it is not there
 */
readonly final class GetSharedStopwatch
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Asked after every tap and every few seconds by phones without the live connection, so it is one statement by keys
     *
     * @param string $userId of the signed-in account: no profile has to be read for it
     * @param null|string $personId as in GetStopwatchParty::state(): who joined is led on after a "Back to 0:00" their phone did not hear of
     */
    public function state(string $stopwatchId, string $userId, null|string $personId = null): null|SharedStopwatchState
    {
        if (Uuid::isValid($stopwatchId) === false || ($personId !== null && Uuid::isValid($personId) === false)) {
            return null;
        }

        $noBlock = StopwatchJoinRules::sqlNoBlock('shared', 'viewer.id');
        $tappedBy = self::rowOf('shared.tapped_by_id');
        $savedBy = self::rowOf('shared.saved_by_id');
        $isIt = $personId === null
            ? 'shared.id = :id'
            : 'shared.id = (SELECT person.stopwatch_id FROM stopwatch_person person WHERE person.id = :id AND person.gone_at IS NULL) AND me.id = :id';

        /** @var false|array{stopwatch_id: string, status: string, laps: string, tap_id: null|string, tapped_at_ms: null|int, tap_late_ms: null|int, tapped_by: null|string, saved_by: null|string, mark: string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    shared.id AS stopwatch_id,
    shared.status,
    shared.laps,
    shared.tap_id,
    shared.tapped_at_ms,
    shared.tap_late_ms,
    {$tappedBy} AS tapped_by,
    {$savedBy} AS saved_by,
    md5(jsonb_build_array(shared.name, shared.puzzle_id, (
        SELECT string_agg(person.id || CASE WHEN person.joined_at IS NULL THEN '' ELSE '+' END, ',' ORDER BY person.position, person.id)
        FROM stopwatch_person person
        WHERE person.stopwatch_id = shared.id AND person.gone_at IS NULL
    ))::text) AS mark
FROM stopwatch shared
INNER JOIN player viewer ON viewer.user_id = :userId
LEFT JOIN stopwatch_person me ON me.stopwatch_id = shared.id AND me.player_id = viewer.id AND me.joined_at IS NOT NULL AND me.gone_at IS NULL
WHERE {$isIt}
    AND shared.kind = :together
    AND (shared.player_id = viewer.id OR me.id IS NOT NULL)
    AND {$noBlock}
SQL,
            ['id' => $personId ?? $stopwatchId, 'userId' => $userId, 'together' => StopwatchKind::Together->value],
        );

        if ($row === false) {
            return null;
        }

        /** @var list<Lap> $laps */
        $laps = Type::getType(LapsArrayDoctrineType::NAME)->convertToPHPValue($row['laps'], $this->database->getDatabasePlatform());
        $last = $laps === [] ? null : $laps[count($laps) - 1];
        $before = $laps[count($laps) - 2] ?? null;

        return new SharedStopwatchState(
            stopwatchId: $row['stopwatch_id'],
            status: StopwatchStatus::from($row['status']),
            laps: count($laps),
            totalMs: array_sum(array_map(static fn (Lap $lap): int => $lap->durationMilliseconds() ?? 0, $laps)),
            lastStartAtMs: $last === null || $last->end !== null ? null : (int) $last->start->format('Uv'),
            keepsGoing: $last !== null && $last->end === null && $before?->end?->format('Uv') === $last->start->format('Uv'),
            tapId: $row['tap_id'],
            tappedBy: $row['tapped_by'],
            tappedAtMs: $row['tapped_at_ms'],
            tapLateMs: $row['tap_late_ms'],
            savedBy: $row['saved_by'],
            mark: $row['mark'],
        );
    }

    /**
     * For who is in it: where its result is. A hidden one is only said to be there: its owner chose when it is shown, and everybody who
     * puzzled along knows of it (docs/features/hidden-results.md). Null: deleted since
     */
    public function savedResult(string $stopwatchId): null|SharedStopwatchSavedResult
    {
        /** @var false|array{time_id: string, is_shown: bool, is_hidden: bool} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    stopwatch.saved_time_id AS time_id,
    EXISTS (SELECT 1 FROM puzzle_solving_time WHERE puzzle_solving_time.id = stopwatch.saved_time_id) AS is_shown,
    EXISTS (SELECT 1 FROM hidden_result WHERE hidden_result.id = stopwatch.saved_time_id) AS is_hidden
FROM stopwatch
WHERE stopwatch.id = :stopwatchId AND stopwatch.saved_time_id IS NOT NULL
SQL,
            ['stopwatchId' => $stopwatchId],
        );

        return $row === false || ($row['is_shown'] === false && $row['is_hidden'] === false)
            ? null
            : new SharedStopwatchSavedResult(timeId: $row['is_shown'] ? $row['time_id'] : null);
    }

    /**
     * Is it the player's own, and nobody has joined it yet. Its page waits for the first one and asks until then
     */
    public function isStillOfOnePhone(string $stopwatchId, string $userId): bool
    {
        return Uuid::isValid($stopwatchId) && $this->database->fetchOne(
            'SELECT 1 FROM stopwatch INNER JOIN player ON player.id = stopwatch.player_id WHERE stopwatch.id = :stopwatchId AND player.user_id = :userId AND stopwatch.kind = :own',
            ['stopwatchId' => $stopwatchId, 'userId' => $userId, 'own' => StopwatchKind::Own->value],
        ) !== false;
    }

    private static function rowOf(string $playerId): string
    {
        $owner = SharedStopwatchState::OWNER;

        return <<<SQL
CASE WHEN {$playerId} = shared.player_id THEN '{$owner}' ELSE (
        SELECT person.id::text
        FROM stopwatch_person person
        WHERE person.stopwatch_id = shared.id AND person.player_id = {$playerId} AND person.gone_at IS NULL
    ) END
SQL;
    }
}
