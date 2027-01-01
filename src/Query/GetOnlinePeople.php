<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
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
 *   Never sent: `ahead` (the rounds they solve or solved in advance, the same account's in other events too, with the
 *   rounds' clocks), `filmingUntilMs` (they are recording such a solve now) and `recordedRoundStartedAt` (when the last
 *   round started that they had recorded, its result official or not), `recordedRounds` (which rounds those are) and
 *   `filmedFromMs` (when they last began to record one) - for AdvanceCamera and LoungeAccess (venue-parts.md §7).
 *   `calls` (round id => their answer about being seen while they puzzle, OnlineCallsAnswers) is never sent either, but for
 *   the viewer's own.
 * - relationsOf(): whom a player blocks and which private players let them see their profile - of the player a personal
 *   link belongs to, never of the request's session, so neither HiddenPlayers nor PrivateProfileAccess itself.
 *
 * @phpstan-type OnlineAheadRow array{round: string, name: string, event: null|string, status: string, started: bool, code_made_at: int, planned_at: null|int, stopwatch: null|string, stopwatch_started_at: null|int, stopwatch_stopped_at: null|int, minutes: null|int}
 * @phpstan-type OnlinePersonRow array{id: string, name: string, nameHidden: bool, country: null|string, playerId: null|string, playerCode: null|string, playerName: null|string, playerCountry: null|string, playerAvatar: null|string, isPrivate: bool, numbers: array<array-key, string>, teams: array<array-key, string>, rounds: list<string>, ahead: list<OnlineAheadRow>, filmingUntilMs: null|int, recordedRoundStartedAt: null|int, recordedRounds: list<string>, filmedFromMs: null|int, calls: array<array-key, string>}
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
    public function directory(string $competitionId, DateTimeImmutable $now): array
    {
        $isPublic = PrivateProfileAccess::sqlPublicByOwnSetting('player');
        $going = CompetitionParticipantGoing::sql('cp');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');
        $solvers = OnlineAdvanceSolvers::sql("run.status <> 'dropped' AND (person.competition_id = :competitionId OR person.player_id IN (SELECT player_id FROM competition_participant WHERE competition_id = :competitionId))");
        $ahead = self::aheadSql('cp');
        $calls = OnlineCallsAnswers::sql();

        /** @var list<array{id: string, name: string, name_hidden: bool, country: null|string, player_id: null|string, player_code: null|string, player_name: null|string, player_country: null|string, player_avatar: null|string, is_public: null|bool, numbers: null|string, teams: null|string, rounds: null|string, ahead: null|string, filming_until_ms: null|int, recorded_round_started_at: null|int, recorded_rounds: null|string, filmed_from_ms: null|int, calls: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH solver AS MATERIALIZED ({$solvers}), calls AS MATERIALIZED ({$calls})
SELECT
    cp.id,
    cp.name,
    {$nameHidden} AS name_hidden,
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
            WHERE member.participant_id = cp.id AND member.day IS NOT NULL AND member.role = 'puzzler'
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
    {$ahead} AS ahead,
    (SELECT MAX(solver.filming_until_ms) FROM solver WHERE solver.participant_id = cp.id OR solver.player_id = cp.player_id) AS filming_until_ms,
    (
        SELECT MAX(EXTRACT(EPOCH FROM recorded_round.stopwatch_started_at)::bigint)
        FROM solver
        INNER JOIN competition_round recorded_round ON recorded_round.id = solver.round_id
        WHERE solver.started AND (solver.participant_id = cp.id OR solver.player_id = cp.player_id)
    ) AS recorded_round_started_at,
    (
        SELECT json_agg(DISTINCT solver.round_id)
        FROM solver
        WHERE solver.started AND (solver.participant_id = cp.id OR solver.player_id = cp.player_id)
    ) AS recorded_rounds,
    (SELECT MAX(solver.started_at_ms) FROM solver WHERE solver.participant_id = cp.id OR solver.player_id = cp.player_id) AS filmed_from_ms,
    (SELECT json_object_agg(calls.round_id, calls.answer ORDER BY calls.answer DESC) FROM calls WHERE calls.participant_id = cp.id) AS calls
FROM competition_participant cp
LEFT JOIN player ON player.id = cp.player_id
WHERE cp.competition_id = :competitionId AND {$going}
ORDER BY cp.id
SQL,
            ['competitionId' => $competitionId, 'now' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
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
                'nameHidden' => $row['name_hidden'],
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
                'ahead' => self::ahead($row['ahead']),
                'filmingUntilMs' => $row['filming_until_ms'],
                'recordedRoundStartedAt' => $row['recorded_round_started_at'],
                'recordedRounds' => array_values(self::map($row['recorded_rounds'])),
                'filmedFromMs' => $row['filmed_from_ms'],
                'calls' => self::map($row['calls']),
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
     * The `ahead` of one participant as the database has it now - for a write (directory() is read through a cache)
     *
     * @return list<OnlineAheadRow>
     */
    public function aheadOf(string $participantId): array
    {
        $solvers = OnlineAdvanceSolvers::sql("run.status <> 'dropped' AND (person.id = :participantId OR person.player_id = (SELECT player_id FROM competition_participant WHERE id = :participantId))");
        $ahead = self::aheadSql('cp');
        $json = $this->database->fetchOne(
            <<<SQL
WITH solver AS MATERIALIZED ({$solvers})
SELECT {$ahead} FROM competition_participant cp WHERE cp.id = :participantId
SQL,
            ['participantId' => $participantId],
        );

        return self::ahead(is_string($json) ? $json : null);
    }

    /**
     * The runs that may still say something: of the solvers' (none dropped), those not made official yet. A round of another event is named with its event; `planned_at` and the clock in seconds, UTC
     */
    private static function aheadSql(string $participant): string
    {
        return <<<SQL
(
    SELECT json_agg(json_build_object(
        'round', ahead_round.id,
        'name', ahead_round.name,
        'event', CASE WHEN solver.competition_id <> {$participant}.competition_id THEN ahead_event.name END,
        'status', solver.status,
        'started', solver.started,
        'code_made_at', EXTRACT(EPOCH FROM solver.code_made_at)::bigint,
        'planned_at', EXTRACT(EPOCH FROM ahead_round.starts_at)::bigint,
        'stopwatch', ahead_round.stopwatch_status,
        'stopwatch_started_at', EXTRACT(EPOCH FROM ahead_round.stopwatch_started_at)::bigint,
        'stopwatch_stopped_at', EXTRACT(EPOCH FROM ahead_round.stopwatch_stopped_at)::bigint,
        'minutes', ahead_round.minutes_limit
    ) ORDER BY ahead_round.starts_at, ahead_round.id)
    FROM solver
    INNER JOIN competition_round ahead_round ON ahead_round.id = solver.round_id
    INNER JOIN competition ahead_event ON ahead_event.id = ahead_round.competition_id
    WHERE NOT solver.released AND (solver.participant_id = {$participant}.id OR solver.player_id = {$participant}.player_id)
)
SQL;
    }

    /**
     * Whom the player blocks (the blocker never sees the blocked - docs/features/player-blocklist.md, one direction) and
     * the private players whose allow list has them (PrivateProfileAccess::sqlRevealedIdsOf(): a block either way wins),
     * and the players they follow (`player.favorite_players` - the heart on a name, venue-parts.md §1), and - the other
     * direction, for what counts both ways (a lounge table, F3) - the players who blocked them (`blockers`)
     *
     * @return array{blocked: list<string>, revealed: list<string>, following: list<string>, blockers: list<string>}
     */
    public function relationsOf(string $playerId): array
    {
        $revealed = PrivateProfileAccess::sqlRevealedIdsOf('viewer');

        /** @var false|array{blocked: null|string, revealed: null|string, following: null|string, blockers: null|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    (SELECT json_agg(user_block.blocked_id) FROM user_block WHERE user_block.blocker_id = viewer.id) AS blocked,
    {$revealed} AS revealed,
    viewer.favorite_players::text AS following,
    (SELECT json_agg(user_block.blocker_id) FROM user_block WHERE user_block.blocked_id = viewer.id) AS blockers
FROM player viewer
WHERE viewer.id = :playerId
SQL,
            ['playerId' => $playerId],
        );

        if ($row === false) {
            return ['blocked' => [], 'revealed' => [], 'following' => [], 'blockers' => []];
        }

        return [
            'blocked' => array_values(self::map($row['blocked'])),
            'revealed' => array_values(self::map($row['revealed'])),
            'following' => array_values(self::map($row['following'])),
            'blockers' => array_values(self::map($row['blockers'])),
        ];
    }

    /**
     * The players who blocked this one (the other direction of relationsOf()'s `blocked`) - who must not see a
     * lounge camera of theirs (LoungeVenue::forViewer())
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
            "SELECT DISTINCT participant_id FROM studio_invite WHERE round_id = :roundId AND place = 'studio'",
            ['roundId' => $roundId],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * The participants who went on air in the round's studio (joined, also when it ended since) - shown to the round's
     * participants whatever else they may see. Never a stage guest (`place = stage`, venue-parts.md §3 "As built: E2"):
     * that invitation is not the studio's, and the stage shows a guest only by its own read rule - to nobody still solving
     *
     * @return list<string>
     */
    public function guestsOnAirOf(string $roundId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT DISTINCT participant_id FROM studio_invite WHERE round_id = :roundId AND place = 'studio' AND status IN ('joined', 'ended')",
            ['roundId' => $roundId],
        );

        return array_map(strtolower(...), $ids);
    }

    /**
     * @return list<OnlineAheadRow>
     */
    private static function ahead(null|string $json): array
    {
        /** @var list<OnlineAheadRow> $rows */
        $rows = $json === null ? [] : json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);

        return $rows;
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
