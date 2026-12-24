<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\LiveVideoMeeting;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitKeys;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitSettings;

/**
 * The meetings at RealtimeKit whose people have to go (docs/features/online-competitions/venue.md §2.8) - only
 * those of the app we are configured with: we cannot reach another one's. A day's public stage meeting
 * (`stage:{competitionId}:{day}`, LiveVideoScope::stage()) is an event's room like its halls: it carries the event's id,
 * so it goes with the event's end, its deletion and its series - only a studio is a round's and is followed when moved.
 */
readonly final class GetLiveVideoMeetings
{
    private const string NOT_ANOTHER_EVENTS_STUDIO = <<<SQL
NOT EXISTS (
    SELECT 1 FROM competition_round moved
    WHERE live_video_room.scope = 'studio:' || moved.id AND moved.competition_id <> live_video_room.competition_id
)
SQL;

    public function __construct(
        private Connection $database,
        private RealtimeKitSettings $settings,
    ) {
    }

    /**
     * The rooms of the events that ended before the moment, the oldest first. Where the event stands **now** decides,
     * never the day in the room's name: an event that goes on, or was moved, is not here.
     *
     * - The event's last day and the planned end of its last round are both over; a studio also waits for its own round,
     *   which may have moved to another event.
     * - A room made later (a host opened the control room of an old event) gets a day, so nobody's fresh key is taken.
     * - An event without a round and without a date: counted from the day the room was made.
     *
     * @return list<LiveVideoMeeting>
     */
    public function ofEventsEndedBefore(DateTimeImmutable $before, DateTimeImmutable $now): array
    {
        $query = <<<SQL
WITH room AS (
    SELECT
        live_video_room.id,
        live_video_room.provider_meeting_id,
        live_video_room.created_at,
        COALESCE(competition.date_to, competition.date_from) + INTERVAL '1 day' AS last_day_ends_at,
        (
            SELECT MAX(competition_round.starts_at + make_interval(mins => COALESCE(competition_round.minutes_limit, :minutesWithoutLimit)))
            FROM competition_round
            WHERE competition_round.competition_id = live_video_room.competition_id
                OR live_video_room.scope = 'studio:' || competition_round.id
        ) AS last_round_ends_at
    FROM live_video_room
    INNER JOIN competition ON competition.id = live_video_room.competition_id
    WHERE live_video_room.provider_app_id = :appId
)
SELECT id, provider_meeting_id
FROM room
WHERE created_at <= :madeBefore
    -- GREATEST leaves NULLs out: the room's own day counts only when the event has neither a round nor a date
    AND COALESCE(GREATEST(last_day_ends_at, last_round_ends_at), created_at) <= :before
ORDER BY created_at, id
SQL;

        return $this->meetings($query, [
            'appId' => $this->settings->appId(),
            'before' => $before,
            'madeBefore' => $now->modify('-1 day'),
            'minutesWithoutLimit' => intdiv(RealtimeKitKeys::ROUND_WITHOUT_LIMIT_SECONDS, 60),
        ], [
            'before' => Types::DATETIME_IMMUTABLE,
            'madeBefore' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    /**
     * Read before the event goes: its rooms go with it. Without an app there is nobody to ask, so nothing is read. A
     * studio whose round belongs to another event now is not among them: that event's people may be in it
     * (MoveRoundToCompetitionHandler moves the studio too - unless the room was being made at that moment).
     *
     * @return list<LiveVideoMeeting>
     */
    public function ofCompetition(string $competitionId): array
    {
        if ($this->settings->isAvailable() === false || Uuid::isValid($competitionId) === false) {
            return [];
        }

        return $this->meetings(
            'SELECT id, provider_meeting_id FROM live_video_room WHERE competition_id = :id AND provider_app_id = :appId AND ' . self::NOT_ANOTHER_EVENTS_STUDIO,
            ['id' => $competitionId, 'appId' => $this->settings->appId()],
        );
    }

    /**
     * @return list<LiveVideoMeeting>
     */
    public function ofSeries(string $seriesId): array
    {
        if ($this->settings->isAvailable() === false || Uuid::isValid($seriesId) === false) {
            return [];
        }

        return $this->meetings(
            'SELECT live_video_room.id, live_video_room.provider_meeting_id
             FROM live_video_room
             INNER JOIN competition ON competition.id = live_video_room.competition_id
             WHERE competition.series_id = :id AND live_video_room.provider_app_id = :appId AND ' . self::NOT_ANOTHER_EVENTS_STUDIO,
            ['id' => $seriesId, 'appId' => $this->settings->appId()],
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $types
     * @return list<LiveVideoMeeting>
     */
    private function meetings(string $query, array $params, array $types = []): array
    {
        /** @var list<array{id: string, provider_meeting_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, $params, $types);

        return array_map(static fn (array $row): LiveVideoMeeting => new LiveVideoMeeting($row['id'], $row['provider_meeting_id']), $rows);
    }
}
