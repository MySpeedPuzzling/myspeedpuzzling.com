<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Results\RoundStopwatchState;

/**
 * A round's stopwatch as stored now (RoundStopwatchState, with an online round's extra time) - one statement, read from the database rather than from the
 * entity manager: after a write it is what was committed, after a newer write by another device it is that one (its
 * `asOfMs` is taken right before the row is read, so the newest read wins on every client).
 */
readonly final class GetRoundStopwatchState
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionRoundNotFound
     */
    public function forRound(string $roundId): RoundStopwatchState
    {
        if (Uuid::isValid($roundId) === false) {
            throw new CompetitionRoundNotFound();
        }

        $asOf = $this->clock->now();

        $row = $this->database->fetchAssociative(
            'SELECT cr.id, cr.stopwatch_status, cr.stopwatch_started_at, cr.stopwatch_stopped_at, COALESCE(cr.minutes_limit, 0) AS minutes_limit, o.extra_minutes'
            . ' FROM competition_round cr LEFT JOIN online_round o ON o.round_id = cr.id WHERE cr.id = :roundId',
            ['roundId' => $roundId],
        );

        if ($row === false) {
            throw new CompetitionRoundNotFound();
        }

        /** @var array{id: string, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, minutes_limit: int, extra_minutes: null|int|string} $row */

        return new RoundStopwatchState(
            roundId: strtolower($row['id']),
            storedStatus: $row['stopwatch_status'],
            startedAt: $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
            stoppedAt: $row['stopwatch_stopped_at'] !== null ? new DateTimeImmutable($row['stopwatch_stopped_at']) : null,
            minutesLimit: $row['minutes_limit'],
            asOf: $asOf,
            // An online round's extra time after the limit (docs/features/online-competitions/extra-time.md)
            extraMinutes: $row['extra_minutes'] !== null ? (int) $row['extra_minutes'] : null,
        );
    }
}
