<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\OnlineMediaKind;

/**
 * How much one online entry holds already - the per-entry caps of a personal link (OnlineEntryQuota): its events, its
 * media rows, the bytes they declared and the uploads presigned lately that the phone has not reported done yet. An
 * upload the phone reported (`media.uploaded`) no longer counts as pending while the async VerifyOnlineMedia has not
 * checked it - a slow verifier never holds a phone up - nor does one marked abandoned (the phone gave its URL up: during
 * a store outage every retry is a new row).
 */
readonly final class GetOnlineEntryUsage
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function eventCount(string $onlineEntryId): int
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return 0;
        }

        $count = $this->database->fetchOne('SELECT COUNT(*) FROM online_entry_event WHERE online_entry_id = :id', ['id' => $onlineEntryId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The evidence's usage, or the time-lapse's (`$timelapse`) - each has its own limits (OnlineEntryQuota)
     *
     * The time-lapse counts no abandoned chunk in `media` and `bytes` - a chunk the phone gave up and sent again under a
     * new id is one chunk, and a bad uplink's retries never end the time-lapse by the byte cap; `abandoned` counts them for
     * their own cap (OnlineEntryQuota::MAX_TIMELAPSE_RETRIES_PER_ENTRY). The evidence counts every row, as always.
     *
     * A solve recorded in advance (`$advanceRunId`, venue-parts.md §7) has the same limits of its own per run - it never uses
     * up the live round's.
     *
     * @return array{media: int, bytes: int, pending: int, abandoned: int} pending = not reported uploaded, not abandoned, made after $pendingSince
     */
    public function media(string $onlineEntryId, DateTimeImmutable $pendingSince, bool $timelapse = false, null|string $advanceRunId = null): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return ['media' => 0, 'bytes' => 0, 'pending' => 0, 'abandoned' => 0];
        }

        $row = $this->database->fetchAssociative(
            sprintf(
                'SELECT COUNT(*)%1$s AS media,
                        COALESCE(SUM(declared_bytes)%1$s, 0) AS bytes,
                        COUNT(*) FILTER (WHERE uploaded_at_ms IS NULL AND abandoned_at IS NULL AND created_at > :since) AS pending,
                        COUNT(*) FILTER (WHERE abandoned_at IS NOT NULL) AS abandoned
                 FROM online_entry_media
                 WHERE online_entry_id = :id AND %2$s AND %3$s',
                $timelapse ? ' FILTER (WHERE abandoned_at IS NULL)' : '',
                // The chunks' own limits; the evidence counts neither the chunks nor the rendered video
                $timelapse ? 'kind = :chunk' : 'kind NOT IN (:chunk, :video)',
                $advanceRunId === null ? 'advance_run_id IS NULL' : 'advance_run_id = :run',
            ),
            [...($advanceRunId === null ? [] : ['run' => $advanceRunId]), 'id' => $onlineEntryId, 'since' => $pendingSince->format('Y-m-d H:i:s'), 'chunk' => OnlineMediaKind::TimelapseChunk->value, ...($timelapse ? [] : ['video' => OnlineMediaKind::TimelapseVideo->value])],
        );

        return [
            'media' => is_array($row) && is_numeric($row['media']) ? (int) $row['media'] : 0,
            'bytes' => is_array($row) && is_numeric($row['bytes']) ? (int) $row['bytes'] : 0,
            'pending' => is_array($row) && is_numeric($row['pending']) ? (int) $row['pending'] : 0,
            'abandoned' => is_array($row) && is_numeric($row['abandoned']) ? (int) $row['abandoned'] : 0,
        ];
    }
}
