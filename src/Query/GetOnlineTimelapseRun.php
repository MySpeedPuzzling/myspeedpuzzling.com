<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;

/**
 * What the time-lapse worker needs to know of one run of an online entry (venue.md §5 "As built: G, pull request 2"):
 * its chunks (PR 1's seam: `timelapse_chunk` of the run, verified, not abandoned, in `taken_ms` order, each with its
 * manifest), whether some are still on their way, how the run ended on the phone (its latest Done / undo / "Keep
 * puzzling" / pieces at time-up) and its video's state. Reads only - the async planner and the claim decide.
 */
readonly final class GetOnlineTimelapseRun
{
    private const array FINISH_TYPES = [
        OnlineEventType::FinishButton,
        OnlineEventType::FinishButtonUndone,
        OnlineEventType::FinishButtonContinued,
        OnlineEventType::TimeUpPieces,
    ];

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{verified: int, waiting: int, lastFinish: null|OnlineEventType, lastFinishMs: null|int, video: null|OnlineTimelapseVideoStatus}
     *         waiting = chunks of the run presigned but not verified (yet) nor abandoned
     */
    public function facts(string $onlineEntryId, int $runStartedAtMs): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return ['verified' => 0, 'waiting' => 0, 'lastFinish' => null, 'lastFinishMs' => null, 'video' => null];
        }

        $chunks = $this->database->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE verified_bytes IS NOT NULL AND abandoned_at IS NULL AND manifest IS NOT NULL) AS verified,
                    COUNT(*) FILTER (WHERE verified_bytes IS NULL AND abandoned_at IS NULL) AS waiting
             FROM online_entry_media
             WHERE online_entry_id = :entry AND kind = :chunk AND run_started_at_ms = :run',
            ['entry' => strtolower($onlineEntryId), 'chunk' => OnlineMediaKind::TimelapseChunk->value, 'run' => $runStartedAtMs],
        );

        $finish = $this->lastFinish($onlineEntryId, $runStartedAtMs);

        $video = $this->database->fetchOne(
            'SELECT status FROM online_timelapse_video WHERE online_entry_id = :entry AND run_started_at_ms = :run',
            ['entry' => strtolower($onlineEntryId), 'run' => $runStartedAtMs],
        );

        return [
            'verified' => is_array($chunks) && is_numeric($chunks['verified']) ? (int) $chunks['verified'] : 0,
            'waiting' => is_array($chunks) && is_numeric($chunks['waiting']) ? (int) $chunks['waiting'] : 0,
            'lastFinish' => $finish === null ? null : $finish['type'],
            'lastFinishMs' => $finish === null ? null : $finish['clientMs'],
            'video' => is_string($video) ? OnlineTimelapseVideoStatus::tryFrom($video) : null,
        ];
    }

    /**
     * The run's latest Done, undo, "Keep puzzling" or pieces at time-up, on the phone's clock - null when there is none
     *
     * @return null|array{type: OnlineEventType, clientMs: int}
     */
    public function lastFinish(string $onlineEntryId, int $runStartedAtMs): null|array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return null;
        }

        $row = $this->database->fetchAssociative(
            'SELECT type, client_ms
             FROM online_entry_event
             WHERE online_entry_id = :entry AND type IN (:types) AND client_ms >= :run
             ORDER BY client_ms DESC, received_at_ms DESC
             LIMIT 1',
            [
                'entry' => strtolower($onlineEntryId),
                'types' => array_map(static fn (OnlineEventType $type): string => $type->value, self::FINISH_TYPES),
                'run' => $runStartedAtMs,
            ],
            ['types' => ArrayParameterType::STRING],
        );

        if (!is_array($row) || !is_string($row['type']) || !is_numeric($row['client_ms'])) {
            return null;
        }

        $type = OnlineEventType::tryFrom($row['type']);

        return $type === null ? null : ['type' => $type, 'clientMs' => (int) $row['client_ms']];
    }

    /**
     * The run's chunks for the video, in the order they were taken
     *
     * @return list<array{store: OnlineMediaStore, key: string, manifest: list<array{offset: int, length: int, captureMs: int|float}>}>
     */
    public function chunks(string $onlineEntryId, int $runStartedAtMs): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return [];
        }

        /** @var list<array{store: string, object_key: string, manifest: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT store, object_key, manifest
             FROM online_entry_media
             WHERE online_entry_id = :entry
                 AND kind = :chunk
                 AND run_started_at_ms = :run
                 AND verified_bytes IS NOT NULL
                 AND abandoned_at IS NULL
                 AND manifest IS NOT NULL
             ORDER BY taken_ms, id',
            ['entry' => strtolower($onlineEntryId), 'chunk' => OnlineMediaKind::TimelapseChunk->value, 'run' => $runStartedAtMs],
        );

        $chunks = [];

        foreach ($rows as $row) {
            $store = OnlineMediaStore::tryFrom($row['store']);
            $manifest = json_decode($row['manifest'], true);

            if ($store === null || !is_array($manifest)) {
                continue;
            }

            $frames = [];

            foreach ($manifest as $frame) {
                if (is_array($frame) && is_int($frame['offset'] ?? null) && is_int($frame['length'] ?? null) && is_numeric($frame['captureMs'] ?? null)) {
                    $frames[] = ['offset' => $frame['offset'], 'length' => $frame['length'], 'captureMs' => 0 + $frame['captureMs']];
                }
            }

            if ($frames !== []) {
                $chunks[] = ['store' => $store, 'key' => $row['object_key'], 'manifest' => $frames];
            }
        }

        return $chunks;
    }

    /**
     * The online entries of a round with chunks of the run and no video made or being made - the round's end asks for
     * each (PlanOnlineTimelapsesOfRound)
     *
     * @return list<string>
     */
    public function entriesWithoutVideo(string $roundId, int $runStartedAtMs): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT DISTINCT m.online_entry_id
             FROM online_entry_media m
             INNER JOIN online_entry oe ON oe.id = m.online_entry_id
             INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
             WHERE cpr.round_id = :round
                 AND m.kind = :chunk
                 AND m.run_started_at_ms = :run
                 AND m.advance_run_id IS NULL
                 AND m.verified_bytes IS NOT NULL
                 AND NOT EXISTS (
                     SELECT 1 FROM online_timelapse_video v
                     WHERE v.online_entry_id = m.online_entry_id AND v.run_started_at_ms = :run AND v.status <> :failed
                 )',
            [
                'round' => strtolower($roundId),
                'chunk' => OnlineMediaKind::TimelapseChunk->value,
                'run' => $runStartedAtMs,
                'failed' => OnlineTimelapseVideoStatus::Failed->value,
            ],
        );

        return array_map(strval(...), $ids);
    }
}
