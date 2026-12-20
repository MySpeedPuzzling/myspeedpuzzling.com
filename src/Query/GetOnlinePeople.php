<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * Who takes part in an event with online timing, as the `people` reads need it (docs/features/online-competitions/
 * venue-parts.md §1 "The card's data") - raw: private, blocked and shortened names are decided for each viewer by
 * OnlinePeople, the only caller (directory() through its short cache, OnlinePeopleDirectory).
 *
 * - directory(): who is going (CompetitionParticipantGoing: nobody of the waitlist, not for the hosts either - a waitlisted
 *   person has no personal link and no entry, so no camera; one statement) and the hosts who ever entered one of its video rooms (a
 *   second one), each with the number they carry in a RealtimeKit room (`p:{random}` per event day, `h:{random}`).
 *   Never sent: `advance` (the rounds they solved in advance, or began to), `filmingUntilMs` (they are recording such a
 *   solve now, in whichever event - venue-parts.md §7) and `loungeCamera` (theirs is on in a lounge) - for LoungeAccess.
 * - relationsOf(): whom a player blocks and which private players let them see their profile - of the player a personal
 *   link belongs to, never of the request's session, so neither HiddenPlayers nor PrivateProfileAccess itself.
 *
 * @phpstan-type OnlinePersonRow array{id: string, name: string, country: null|string, playerId: null|string, playerCode: null|string, playerName: null|string, playerCountry: null|string, playerAvatar: null|string, isPrivate: bool, numbers: array<array-key, string>, teams: array<array-key, string>, rounds: list<string>, advance: list<string>, filmingUntilMs: null|int, loungeCamera: bool}
 * @phpstan-type OnlineHostRow array{publicId: string, playerId: string, playerCode: string, playerName: null|string, isPrivate: bool}
 * @phpstan-type OnlineDirectory array{people: list<OnlinePersonRow>, hosts: list<OnlineHostRow>}
 */
readonly final class GetOnlinePeople
{
    // A key lasts at most 12 hours (RealtimeKitKeys::KEY_MAX_SECONDS), the hall opens hours before the round
    private const string AROUND_NOW = '24 hours';

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return OnlineDirectory
     */
    public function directory(string $competitionId): array
    {
        $isPublic = PrivateProfileAccess::sqlPublicByOwnSetting('player');
        $going = CompetitionParticipantGoing::sql('cp');
        // Of the event - and whoever is recording now, for the same account in another event
        $solvers = OnlineAdvanceSolvers::sql("run.started_at_ms IS NOT NULL AND run.status <> 'dropped' AND (run.status = 'running' OR person.competition_id = :competitionId)");

        /** @var list<array{id: string, name: string, country: null|string, player_id: null|string, player_code: null|string, player_name: null|string, player_country: null|string, player_avatar: null|string, is_public: null|bool, numbers: null|string, teams: null|string, rounds: null|string, advance: null|string, filming_until_ms: null|int, lounge_camera: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH solver AS MATERIALIZED ({$solvers})
SELECT
    cp.id,
    cp.name,
    cp.country,
    player.id AS player_id,
    player.code AS player_code,
    player.name AS player_name,
    player.country AS player_country,
    player.avatar AS player_avatar,
    {$isPublic} AS is_public,
    (
        SELECT json_object_agg(numbered.day, numbered.custom_participant_id)
        FROM (
            SELECT DISTINCT ON (member.day) member.day, member.custom_participant_id
            FROM live_video_member member
            WHERE member.participant_id = cp.id AND member.day IS NOT NULL
            ORDER BY member.day, member.created_at
        ) numbered
    ) AS numbers,
    (
        SELECT json_object_agg(entry.round_id, entry.team_id)
        FROM competition_participant_round entry
        WHERE entry.participant_id = cp.id AND entry.team_id IS NOT NULL
    ) AS teams,
    (
        SELECT json_agg(entry.round_id ORDER BY entry.round_id)
        FROM competition_participant_round entry
        WHERE entry.participant_id = cp.id
    ) AS rounds,
    (SELECT json_agg(DISTINCT solver.round_id::text) FROM solver WHERE solver.participant_id = cp.id) AS advance,
    (SELECT MAX(solver.filming_until_ms) FROM solver WHERE solver.participant_id = cp.id OR solver.player_id = cp.player_id) AS filming_until_ms,
    EXISTS (
        SELECT 1 FROM online_lounge_camera camera
        WHERE camera.participant_id = cp.id AND camera.turned_off_at IS NULL AND camera.stopped_at IS NULL
    ) AS lounge_camera
FROM competition_participant cp
LEFT JOIN player ON player.id = cp.player_id
WHERE cp.competition_id = :competitionId AND {$going}
ORDER BY cp.id
SQL,
            ['competitionId' => $competitionId],
        );

        /** @var list<array{public_id: string, player_id: string, player_code: string, player_name: null|string, is_public: bool}> $hosts */
        $hosts = $this->database->fetchAllAssociative(
            <<<SQL
SELECT host.public_id, player.id AS player_id, player.code AS player_code, player.name AS player_name, {$isPublic} AS is_public
FROM live_video_host host
INNER JOIN player ON player.id = host.player_id
WHERE host.competition_id = :competitionId
ORDER BY host.public_id
SQL,
            ['competitionId' => $competitionId],
        );

        return [
            'people' => array_map(static fn (array $row): array => [
                'id' => strtolower($row['id']),
                'name' => $row['name'],
                'country' => $row['country'],
                'playerId' => $row['player_id'] === null ? null : strtolower($row['player_id']),
                'playerCode' => $row['player_code'],
                'playerName' => $row['player_name'],
                'playerCountry' => $row['player_country'],
                'playerAvatar' => $row['player_avatar'],
                'isPrivate' => $row['player_id'] !== null && $row['is_public'] !== true,
                'numbers' => self::map($row['numbers']),
                'teams' => self::map($row['teams']),
                'rounds' => array_values(self::map($row['rounds'])),
                'advance' => array_values(self::map($row['advance'])),
                'filmingUntilMs' => $row['filming_until_ms'],
                'loungeCamera' => $row['lounge_camera'],
            ], $rows),
            'hosts' => array_map(static fn (array $row): array => [
                'publicId' => $row['public_id'],
                'playerId' => strtolower($row['player_id']),
                'playerCode' => $row['player_code'],
                'playerName' => $row['player_name'],
                'isPrivate' => $row['is_public'] !== true,
            ], $hosts),
        ];
    }

    /**
     * Whom the player blocks (the blocker never sees the blocked - docs/features/player-blocklist.md, one direction) and
     * the private players whose allow list has them (PrivateProfileAccess::sqlRevealedIdsOf(): a block either way wins),
     * and the players they follow (`player.favorite_players` - the heart on a name, venue-parts.md §1)
     *
     * @return array{blocked: list<string>, revealed: list<string>, following: list<string>}
     */
    public function relationsOf(string $playerId): array
    {
        $revealed = PrivateProfileAccess::sqlRevealedIdsOf('viewer');

        /** @var false|array{blocked: null|string, revealed: null|string, following: null|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    (SELECT json_agg(user_block.blocked_id) FROM user_block WHERE user_block.blocker_id = viewer.id) AS blocked,
    {$revealed} AS revealed,
    viewer.favorite_players::text AS following
FROM player viewer
WHERE viewer.id = :playerId
SQL,
            ['playerId' => $playerId],
        );

        if ($row === false) {
            return ['blocked' => [], 'revealed' => [], 'following' => []];
        }

        return [
            'blocked' => array_values(self::map($row['blocked'])),
            'revealed' => array_values(self::map($row['revealed'])),
            'following' => array_values(self::map($row['following'])),
        ];
    }

    /**
     * The players who blocked this one (the other direction of relationsOf()'s `blocked`) - whom a lounge camera of theirs
     * must not reach (LoungeCameraViewers)
     *
     * @return list<string>
     */
    public function blockersOf(string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT blocker_id FROM user_block WHERE blocked_id = :playerId',
            ['playerId' => $playerId],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * The rounds with online timing around now in whose event the player takes part or hosts
     *
     * @return array<string, string> round id => event id
     */
    public function roundsNowOf(string $playerId, DateTimeImmutable $now): array
    {
        $going = CompetitionParticipantGoing::sql('cp');

        /** @var array<string, string> $rounds */
        $rounds = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT round.id, round.competition_id
FROM online_round
INNER JOIN competition_round round ON round.id = online_round.round_id
WHERE round.starts_at BETWEEN :from AND :to
    AND (
        EXISTS (
            SELECT 1 FROM competition_participant cp
            WHERE cp.competition_id = round.competition_id AND cp.player_id = :playerId AND {$going}
        )
        OR EXISTS (
            SELECT 1 FROM live_video_host host
            WHERE host.competition_id = round.competition_id AND host.player_id = :playerId
        )
    )
ORDER BY round.starts_at, round.id
SQL,
            [
                'playerId' => $playerId,
                'from' => $now->modify('-' . self::AROUND_NOW),
                'to' => $now->modify('+' . self::AROUND_NOW),
            ],
            ['from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE],
        );

        return $rounds;
    }

    /**
     * The event's rounds with online timing around now
     *
     * @return list<string>
     */
    public function roundsNowOfEvent(string $competitionId, DateTimeImmutable $now): array
    {
        /** @var list<string> $rounds */
        $rounds = $this->database->fetchFirstColumn(
            <<<SQL
SELECT round.id
FROM online_round
INNER JOIN competition_round round ON round.id = online_round.round_id
WHERE round.competition_id = :competitionId AND round.starts_at BETWEEN :from AND :to
ORDER BY round.starts_at, round.id
SQL,
            [
                'competitionId' => $competitionId,
                'from' => $now->modify('-' . self::AROUND_NOW),
                'to' => $now->modify('+' . self::AROUND_NOW),
            ],
            ['from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE],
        );

        return $rounds;
    }

    /**
     * The participants ever invited to the round's studio - the only ones its public watch page may meet
     *
     * @return list<string>
     */
    public function guestsOfStudio(string $roundId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT DISTINCT participant_id FROM studio_invite WHERE round_id = :roundId',
            ['roundId' => $roundId],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * The participants who went on air in the round's studio (joined, also when it ended since) - shown to the round's
     * participants whatever else they may see
     *
     * @return list<string>
     */
    public function guestsOnAirOf(string $roundId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT DISTINCT participant_id FROM studio_invite WHERE round_id = :roundId AND status IN ('joined', 'ended')",
            ['roundId' => $roundId],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * @return array<array-key, string>
     */
    private static function map(null|string $json): array
    {
        /** @var array<array-key, string> $values */
        $values = $json === null ? [] : json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);

        return array_map(strtolower(...), $values);
    }
}
