<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OnlineTimelapseVideoView;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;

/**
 * Time-lapse videos to watch (docs/features/online-competitions/venue.md §5 "Watching"):
 * - the owner's own (`ofEntry()`, `ofPlayerInRound()`, `get()` + the owner check in OnlineTimelapseViewer) - any state;
 * - somebody else's (`watchableByOthers()`, `sharedOfRound()`): ready, its owner allows it (`shared_at`), the round's
 *   results published, the event public (no draft - IsCompetitionPubliclyVisible), the owner neither hidden from the
 *   viewer nor blocking them (a block either way - HiddenPlayers), not a private profile the viewer may not see
 *   (PrivateProfileAccess) - and gone with the video after 30 days (the row goes with its media, prune).
 */
readonly final class GetOnlineTimelapseVideos
{
    private const string SELECT = <<<'SQL'
SELECT v.id AS video_id, v.status, v.duration_ms, v.shared_at, v.finished_at,
       m.store, m.object_key,
       cp.id AS participant_id, cp.name AS participant_name, cp.name_hidden_at IS NOT NULL AS name_hidden, c.participant_names, cp.player_id AS owner_player_id,
       r.id AS round_id, r.name AS round_name, c.id AS competition_id, c.name AS competition_name
FROM online_timelapse_video v
INNER JOIN online_entry oe ON oe.id = v.online_entry_id
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
INNER JOIN competition_round r ON r.id = cpr.round_id
INNER JOIN competition c ON c.id = r.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN online_entry_media m ON m.id = v.media_id
LEFT JOIN player p ON p.id = cp.player_id
SQL;

    /**
     * The video of a solve recorded in advance (venue-parts.md §7) is no video of the round before the run became an
     * official result - its person downloads it on the page of the run, the hosts see it on theirs
     */
    private const string NOT_HELD = '(v.advance_run_id IS NULL OR EXISTS (SELECT 1 FROM online_advance_run held WHERE held.id = v.advance_run_id AND held.released_at IS NOT NULL))';

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private GetPublicParticipantNames $getPublicParticipantNames,
    ) {
    }

    /**
     * Any video, for the owner check (OnlineTimelapseViewer) - never shown to anybody else as it is
     */
    public function get(string $videoId): null|OnlineTimelapseVideoView
    {
        if (!Uuid::isValid($videoId)) {
            return null;
        }

        $row = $this->database->fetchAssociative(self::SELECT . ' WHERE v.id = :id', ['id' => strtolower($videoId)]);

        return is_array($row) ? $this->view($row, owner: true) : null;
    }

    /**
     * The newest video of a round entry (the compete page: the person's own, through their personal link)
     */
    public function ofEntry(string $entryId): null|OnlineTimelapseVideoView
    {
        if (!Uuid::isValid($entryId)) {
            return null;
        }

        $row = $this->database->fetchAssociative(
            self::SELECT . ' WHERE oe.entry_id = :entry AND ' . self::NOT_HELD . ' ORDER BY v.run_started_at_ms DESC LIMIT 1',
            ['entry' => strtolower($entryId)],
        );

        return is_array($row) ? $this->view($row, owner: true) : null;
    }

    /**
     * The signed-in player's newest ready video of a round (the bell's link) - their own rows only
     */
    public function ofPlayerInRound(string $playerId, string $roundId): null|OnlineTimelapseVideoView
    {
        if (!Uuid::isValid($playerId) || !Uuid::isValid($roundId)) {
            return null;
        }

        $row = $this->database->fetchAssociative(
            self::SELECT . ' WHERE cp.player_id = :player AND r.id = :round AND v.status = :ready AND m.id IS NOT NULL AND ' . self::NOT_HELD . '
             ORDER BY v.run_started_at_ms DESC LIMIT 1',
            ['player' => strtolower($playerId), 'round' => strtolower($roundId), 'ready' => OnlineTimelapseVideoStatus::Ready->value],
        );

        return is_array($row) ? $this->view($row, owner: true) : null;
    }

    /**
     * Somebody else's video, if this viewer may watch it now
     */
    public function watchableByOthers(string $videoId, null|string $viewerPlayerId): null|OnlineTimelapseVideoView
    {
        if (!Uuid::isValid($videoId)) {
            return null;
        }

        $row = $this->database->fetchAssociative(
            self::SELECT . ' WHERE v.id = :id AND ' . $this->othersMayWatch($viewerPlayerId),
            ['id' => strtolower($videoId), 'ready' => OnlineTimelapseVideoStatus::Ready->value, ...self::viewerParameter($viewerPlayerId)],
        );

        return is_array($row) ? $this->view($row, owner: false) : null;
    }

    /**
     * The videos of a round others may watch now (the round's results page), in the order of the names
     *
     * @return list<OnlineTimelapseVideoView>
     */
    public function sharedOfRound(string $roundId, null|string $viewerPlayerId): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            self::SELECT . ' WHERE r.id = :round AND ' . $this->othersMayWatch($viewerPlayerId) . ' ORDER BY ' . GetPublicParticipantNames::sqlOrder('cp') . ', v.id',
            ['round' => strtolower($roundId), 'ready' => OnlineTimelapseVideoStatus::Ready->value, ...self::viewerParameter($viewerPlayerId)],
        );

        return array_map(fn (array $row): OnlineTimelapseVideoView => $this->view($row, owner: false), $rows);
    }

    private function othersMayWatch(null|string $viewerPlayerId): string
    {
        $blockedByOwner = $viewerPlayerId === null
            ? ''
            : ' AND NOT EXISTS (SELECT 1 FROM user_block owner_block WHERE owner_block.blocker_id = cp.player_id AND owner_block.blocked_id = :viewer)';

        return 'v.status = :ready AND m.id IS NOT NULL AND v.shared_at IS NOT NULL'
            . ' AND ' . self::NOT_HELD
            . ' AND r.results_published_at IS NOT NULL'
            . ' AND ' . IsCompetitionPubliclyVisible::SQL_CONDITION
            . ' AND (p.id IS NULL OR ' . $this->privateProfileAccess->sqlIsPrivate('p') . ' = false'
            . ($viewerPlayerId === null ? '' : ' OR p.id = :viewer') . ')'
            . $this->hiddenPlayers->sqlExclude('cp.player_id')
            . $blockedByOwner;
    }

    /**
     * @return array<string, string>
     */
    private static function viewerParameter(null|string $viewerPlayerId): array
    {
        return $viewerPlayerId === null || !Uuid::isValid($viewerPlayerId) ? [] : ['viewer' => strtolower($viewerPlayerId)];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function view(array $row, bool $owner): OnlineTimelapseVideoView
    {
        return new OnlineTimelapseVideoView(
            videoId: self::string($row['video_id']),
            status: OnlineTimelapseVideoStatus::from(self::string($row['status'])),
            store: is_string($row['store']) ? OnlineMediaStore::tryFrom($row['store']) : null,
            objectKey: is_string($row['object_key']) ? $row['object_key'] : null,
            durationMs: is_numeric($row['duration_ms']) ? (int) $row['duration_ms'] : null,
            sharedAt: is_string($row['shared_at']) ? new DateTimeImmutable($row['shared_at']) : null,
            readyAt: is_string($row['finished_at']) && $row['status'] === OnlineTimelapseVideoStatus::Ready->value ? new DateTimeImmutable($row['finished_at']) : null,
            participantId: self::string($row['participant_id']),
            // The owner's own video says their own name, somebody else's what the event's public pages say
            participantName: $owner ? self::string($row['participant_name']) : $this->getPublicParticipantNames
                ->forEvent(self::string($row['competition_id']), is_string($row['participant_names']) ? $row['participant_names'] : null)
                ->name(self::string($row['participant_name']), $row['name_hidden'] === true),
            roundId: self::string($row['round_id']),
            roundName: self::string($row['round_name']),
            competitionId: self::string($row['competition_id']),
            competitionName: self::string($row['competition_name']),
            ownerPlayerId: $owner && is_string($row['owner_player_id']) ? $row['owner_player_id'] : null,
        );
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
