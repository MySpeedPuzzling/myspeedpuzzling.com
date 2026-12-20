<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Results\ParticipantOnlineMedia;
use SpeedPuzzling\Web\Results\ParticipantOnlineMediaRound;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaStore;

/**
 * A participant's online-competition evidence (docs/features/online-competitions/media-consent-withdrawal.md): what
 * is stored of one competition entry - read before it is deleted on a withdrawal of the consent, and by the deletion
 * itself. Removed participants count too (their photos are kept like anybody's).
 */
readonly final class GetParticipantOnlineMedia
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param bool $withAdvance also the pictures of a solve recorded in advance that is not official yet (venue-parts.md
     *                          §7) - for deleting them; what is shown or answered to anybody says nothing of it
     *
     * @throws CompetitionParticipantNotFound
     */
    public function summary(string $participantId, bool $withAdvance = false): ParticipantOnlineMedia
    {
        if (!Uuid::isValid($participantId)) {
            throw new CompetitionParticipantNotFound();
        }

        /** @var false|array{id: string, name: string, player_id: null|string, competition_id: string, competition_name: string, deleted_at: null|string, withdrawn_at: null|string} $participant */
        $participant = $this->database->fetchAssociative(
            <<<'SQL'
SELECT cp.id, cp.name, cp.player_id, cp.competition_id, c.name AS competition_name, cp.deleted_at,
    cp.online_media_consent_withdrawn_at AS withdrawn_at
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
WHERE cp.id = :id
SQL,
            ['id' => strtolower($participantId)],
        );

        if ($participant === false) {
            throw new CompetitionParticipantNotFound();
        }

        $live = LiveOnlineEntry::condition('oe');
        $official = 'SELECT 1 FROM online_advance_run official WHERE official.released_at IS NOT NULL AND official.';
        $ofPictures = $withAdvance ? '' : "AND (m.advance_run_id IS NULL OR EXISTS ({$official}id = m.advance_run_id))";
        $ofEntries = $withAdvance ? '' : "AND ({$live} OR EXISTS ({$official}online_entry_id = oe.id))";

        /** @var list<array{round_id: string, round_name: string, kind: null|string, media: int|string, bytes: int|string, oldest: null|string, newest: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT r.id AS round_id, r.name AS round_name, m.kind, COUNT(m.id) AS media,
    COALESCE(SUM(COALESCE(m.verified_bytes, m.declared_bytes)), 0) AS bytes,
    MIN(m.created_at) AS oldest, MAX(m.created_at) AS newest
FROM competition_participant_round cpr
INNER JOIN competition_round r ON r.id = cpr.round_id
INNER JOIN online_entry oe ON oe.entry_id = cpr.id
LEFT JOIN online_entry_media m ON m.online_entry_id = oe.id {$ofPictures}
WHERE cpr.participant_id = :id {$ofEntries}
GROUP BY r.id, r.name, r.starts_at, m.kind
ORDER BY r.starts_at, r.id, m.kind
SQL,
            ['id' => $participant['id']],
        );

        /** @var array<string, array{name: string, media: int, bytes: int, byKind: array<string, int>, oldest: null|string, newest: null|string}> $rounds */
        $rounds = [];

        foreach ($rows as $row) {
            $round = $rounds[$row['round_id']] ?? ['name' => $row['round_name'], 'media' => 0, 'bytes' => 0, 'byKind' => [], 'oldest' => null, 'newest' => null];
            $count = (int) $row['media'];

            if ($row['kind'] !== null && $count > 0) {
                $round['media'] += $count;
                $round['bytes'] += (int) $row['bytes'];
                $round['byKind'][$row['kind']] = $count;
                $round['oldest'] = $round['oldest'] === null || ($row['oldest'] !== null && $row['oldest'] < $round['oldest']) ? $row['oldest'] : $round['oldest'];
                $round['newest'] = $round['newest'] === null || ($row['newest'] !== null && $row['newest'] > $round['newest']) ? $row['newest'] : $round['newest'];
            }

            $rounds[$row['round_id']] = $round;
        }

        $roundResults = [];

        foreach ($rounds as $roundId => $round) {
            $roundResults[] = new ParticipantOnlineMediaRound(
                roundId: $roundId,
                roundName: $round['name'],
                media: $round['media'],
                bytes: $round['bytes'],
                byKind: $round['byKind'],
                oldestAt: $round['oldest'] === null ? null : new DateTimeImmutable($round['oldest']),
                newestAt: $round['newest'] === null ? null : new DateTimeImmutable($round['newest']),
            );
        }

        return new ParticipantOnlineMedia(
            participantId: $participant['id'],
            participantName: $participant['name'],
            playerId: $participant['player_id'],
            competitionId: $participant['competition_id'],
            competitionName: $participant['competition_name'],
            removed: $participant['deleted_at'] !== null,
            consentWithdrawnAt: $participant['withdrawn_at'] === null ? null : new DateTimeImmutable($participant['withdrawn_at']),
            rounds: $roundResults,
        );
    }

    /**
     * Every evidence row of the participant's online entries (time-lapse chunks included), with where its object is -
     * only the time-lapse chunks with `$timelapseOnly` (venue.md §5): never those of a solve recorded in advance, which are
     * the hosts' evidence and not the person's own time-lapse (venue-parts.md §7) - unless `$withAdvance` (the account goes)
     *
     * @return list<array{id: string, store: OnlineMediaStore, objectKey: string}>
     */
    public function objects(string $participantId, bool $timelapseOnly = false, bool $withAdvance = false): array
    {
        if (!Uuid::isValid($participantId)) {
            return [];
        }

        // The time-lapse: its pictures and its video (venue.md §5)
        $onlyTimelapse = $timelapseOnly ? ($withAdvance ? 'AND (m.kind IN (:timelapse) OR m.advance_run_id IS NOT NULL)' : 'AND m.kind IN (:timelapse) AND m.advance_run_id IS NULL') : '';

        /** @var list<array{id: string, store: string, object_key: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT m.id, m.store, m.object_key
FROM online_entry_media m
INNER JOIN online_entry oe ON oe.id = m.online_entry_id
INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
WHERE cpr.participant_id = :id
    {$onlyTimelapse}
ORDER BY m.created_at, m.id
SQL,
            ['id' => strtolower($participantId), ...($timelapseOnly ? ['timelapse' => OnlineMediaKind::timelapseValues()] : [])],
            $timelapseOnly ? ['timelapse' => ArrayParameterType::STRING] : [],
        );

        return array_map(
            static fn (array $row): array => ['id' => $row['id'], 'store' => OnlineMediaStore::from($row['store']), 'objectKey' => $row['object_key']],
            $rows,
        );
    }

    /**
     * The key prefixes the participant's evidence objects live under - one per round of an online entry
     * (`online/<competition>/<round>/<participant>/`, RegisterOnlineMediaHandler)
     *
     * @return list<string>
     */
    public function objectKeyPrefixes(string $participantId): array
    {
        if (!Uuid::isValid($participantId)) {
            return [];
        }

        /** @var list<array{competition_id: string, round_id: string, participant_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<'SQL'
SELECT cp.competition_id, cpr.round_id, cp.id AS participant_id
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
INNER JOIN online_entry oe ON oe.entry_id = cpr.id
WHERE cpr.participant_id = :id
ORDER BY cpr.round_id
SQL,
            ['id' => strtolower($participantId)],
        );

        return array_map(
            static fn (array $row): string => sprintf('online/%s/%s/%s/', $row['competition_id'], $row['round_id'], $row['participant_id']),
            $rows,
        );
    }

    /**
     * Every competition entry of a player - removed ones too (a person who left an event may have competed before)
     *
     * @return list<string>
     */
    public function participantIdsOfPlayer(string $playerId): array
    {
        if (!Uuid::isValid($playerId)) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT id FROM competition_participant WHERE player_id = :player ORDER BY competition_id, id',
            ['player' => strtolower($playerId)],
        );

        return $ids;
    }
}
