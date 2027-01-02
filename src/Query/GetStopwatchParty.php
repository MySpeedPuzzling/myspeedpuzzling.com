<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SharedStopwatchState;
use SpeedPuzzling\Web\Results\StopwatchParty;
use SpeedPuzzling\Web\Results\StopwatchPartyGoingOn;
use SpeedPuzzling\Web\Results\StopwatchPartyMember;
use SpeedPuzzling\Web\Results\StopwatchPartyState;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchPartyPace;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * Everybody in a stopwatch where each has their own time (StopwatchKind::Each), for its owner and who joined it. For anybody else
 * it is not there
 */
readonly final class GetStopwatchParty
{
    /** After that nobody waits for them any more */
    public const int HOURS_TO_FINISH = 24;

    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Asked every few seconds by every phone that waits, so it is one statement by keys and builds no names. The mark is a hash over what
     * the list shows; that somebody saved their time is not in it
     *
     * @param string $userId of the signed-in account: no profile has to be read for it
     * @param null|string $personId who joined asks with their place on the list (StopwatchToJoin::$personId). It goes along when "Back to
     *     0:00" goes on with a new stopwatch, and the phone may have missed the message that says so. Somebody else's place
     *     finds nothing: the account says who asks
     */
    public function state(string $stopwatchId, string $userId, null|string $personId = null): null|StopwatchPartyState
    {
        if (Uuid::isValid($stopwatchId) === false || ($personId !== null && Uuid::isValid($personId) === false)) {
            return null;
        }

        $isBlocked = self::isBlockedWithOwner('viewer.id');
        $isIt = $personId === null
            ? 'shared.id = :id'
            : 'shared.id = (SELECT person.stopwatch_id FROM stopwatch_person person WHERE person.id = :id AND person.gone_at IS NULL) AND me.id = :id';

        /** @var false|array{stopwatch_id: string, started_at: null|string, own_stopwatch_id: null|string, mark: string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    shared.id AS stopwatch_id,
    shared.laps->0->>'start' AS started_at,
    CASE WHEN shared.player_id = viewer.id THEN shared.id ELSE me.own_stopwatch_id END AS own_stopwatch_id,
    md5(concat_ws('|', shared.puzzle_id, shared.laps, (
        SELECT string_agg(concat_ws('/', person.id, person.joined_at IS NOT NULL, person.done_after_milliseconds, clock.laps), ',' ORDER BY person.position, person.id)
        FROM stopwatch_person person
        LEFT JOIN stopwatch clock ON clock.id = person.own_stopwatch_id
        WHERE person.stopwatch_id = shared.id AND person.gone_at IS NULL
    ))) AS mark
FROM stopwatch shared
INNER JOIN player viewer ON viewer.user_id = :userId
LEFT JOIN stopwatch_person me ON me.stopwatch_id = shared.id AND me.player_id = viewer.id AND me.joined_at IS NOT NULL AND me.gone_at IS NULL
WHERE {$isIt}
    AND shared.kind = :each
    AND (shared.player_id = viewer.id OR me.id IS NOT NULL)
    AND NOT {$isBlocked}
SQL,
            ['id' => $personId ?? $stopwatchId, 'userId' => $userId, 'each' => StopwatchKind::Each->value],
        );

        if ($row === false) {
            return null;
        }

        return new StopwatchPartyState(
            stopwatchId: $row['stopwatch_id'],
            startsAtMs: $row['started_at'] === null ? null : (int) self::moment($row['started_at'])->format('Uv'),
            ownStopwatchId: $row['own_stopwatch_id'],
            mark: $row['mark'],
        );
    }

    /**
     * Both together, for the list under somebody's clock. The mark is read first: a change in between is drawn once more, never missed
     */
    public function ofPlayer(string $stopwatchId, string $playerId, string $userId): null|StopwatchParty
    {
        $state = $this->state($stopwatchId, $userId);
        $members = $state === null ? [] : $this->members($stopwatchId, $playerId);

        if ($state === null || $members === []) {
            return null;
        }

        return new StopwatchParty(
            stopwatchId: $state->stopwatchId,
            mark: $state->mark,
            startsAtMs: $state->startsAtMs,
            nowMs: (int) $this->clock->now()->format('Uv'),
            members: $members,
        );
    }

    /**
     * Who is done first, the fastest on top, then who still puzzles in the order of the list. With one clock on several phones the
     * owner first, then that order: there nobody has a time of their own, and only who they are counts
     *
     * @return list<StopwatchPartyMember> nobody when the viewer is not in it
     */
    public function members(string $stopwatchId, string $viewerId, StopwatchKind $kind = StopwatchKind::Each): array
    {
        if (Uuid::isValid($stopwatchId) === false || Uuid::isValid($viewerId) === false) {
            return [];
        }

        $viewerId = strtolower($viewerId);
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $isBlocked = self::isBlockedWithOwner(':viewerId');

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH party AS (
    SELECT -1 AS position, NULL::uuid AS person_id, shared.player_id, NULL AS guest_name, true AS has_joined, NULL::int AS done_after, shared.laps, shared.status
    FROM stopwatch shared
    WHERE shared.id = :stopwatchId AND shared.kind = :kind AND NOT {$isBlocked}
    UNION ALL
    SELECT person.position, person.id, person.player_id, person.guest_name, person.joined_at IS NOT NULL, person.done_after_milliseconds, clock.laps, clock.status
    FROM stopwatch_person person
    INNER JOIN stopwatch shared ON shared.id = person.stopwatch_id AND shared.kind = :kind
    LEFT JOIN stopwatch clock ON clock.id = person.own_stopwatch_id AND person.joined_at IS NOT NULL
    WHERE person.stopwatch_id = :stopwatchId AND person.gone_at IS NULL
)
SELECT
    party.position,
    party.person_id,
    party.player_id,
    party.guest_name,
    party.has_joined,
    party.done_after,
    party.status,
    party.laps->0->>'start' AS started_at,
    (
        SELECT SUM(EXTRACT(EPOCH FROM (lap->>'end')::timestamp - (lap->>'start')::timestamp))
        FROM jsonb_array_elements(party.laps::jsonb) lap
    ) AS total_seconds,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    player.avatar AS player_avatar,
    COALESCE({$isPrivate}, false) AS is_private
FROM party
LEFT JOIN player ON player.id = party.player_id
WHERE EXISTS (SELECT 1 FROM party viewer WHERE viewer.player_id = :viewerId AND viewer.has_joined)
    AND EXISTS (SELECT 1 FROM party owner WHERE owner.position = -1)
ORDER BY party.position, party.person_id
SQL,
            ['stopwatchId' => $stopwatchId, 'viewerId' => $viewerId, 'kind' => $kind->value],
        );

        $members = [];
        $startedAt = null;
        $isViewerOwner = false;

        foreach ($rows as $row) {
            /** @var array{position: int, person_id: null|string, player_id: null|string, guest_name: null|string, has_joined: bool, done_after: null|int, status: null|string, started_at: null|string, total_seconds: null|int|float|string, player_name: null|string, player_code: null|string, player_country: null|string, player_avatar: null|string, is_private: bool} $row */
            $isOwner = $row['person_id'] === null;
            $isViewer = $row['player_id'] === $viewerId;

            if ($isOwner) {
                $startedAt = $row['started_at'] === null ? null : self::moment($row['started_at']);
                $isViewerOwner = $isViewer;
            }

            $milliseconds = match (true) {
                $row['has_joined'] === false => $row['done_after'],
                in_array($row['status'], [StopwatchStatus::Paused->value, StopwatchStatus::Finished->value], true) => (int) round((float) $row['total_seconds'] * 1000),
                default => null,
            };
            // Showing the code is the owner's choice to be named, and the owner knows whom they added. Without a face and a way to the
            // profile both (GetStopwatchToJoin, GetStopwatchPeople)
            $isPrivate = $row['is_private'] && $isViewer === false;
            $isNameless = $isViewer === false && ($this->hiddenPlayers->isHidden($row['player_id']) || ($isPrivate && $isOwner === false && $isViewerOwner === false));
            $isFaceless = $isPrivate || $isNameless;

            $members[] = new StopwatchPartyMember(
                key: $row['person_id'] ?? SharedStopwatchState::OWNER,
                name: match (true) {
                    $isNameless => null,
                    $row['player_code'] === null => $row['guest_name'] ?? '',
                    default => PlayerDisplayName::of($isPrivate && $isOwner === false ? null : $row['player_name'], $row['player_code']),
                },
                playerId: $isFaceless ? null : $row['player_id'],
                countryCode: $isFaceless ? null : $row['player_country'],
                avatar: $isFaceless ? null : $row['player_avatar'],
                isGuest: $row['player_code'] === null,
                isHidden: $isFaceless,
                isOwner: $isOwner,
                isViewer: $isViewer,
                hasJoined: $row['has_joined'],
                pace: $this->pace($startedAt, $milliseconds),
                milliseconds: $milliseconds,
                personId: $isViewerOwner && $row['has_joined'] === false ? $row['person_id'] : null,
            );
        }

        // Stable: who still puzzles stays in the order of the list
        usort($members, static fn (StopwatchPartyMember $one, StopwatchPartyMember $other): int => ($one->milliseconds ?? PHP_INT_MAX) <=> ($other->milliseconds ?? PHP_INT_MAX));

        return $members;
    }

    /**
     * Those whose own part is saved while others still puzzle: nothing else on the stopwatch page would lead back to the list. At most a
     * day after the start, as long as anybody waits for anybody
     *
     * @return list<StopwatchPartyGoingOn>
     */
    public function goingOnWithout(string $playerId): array
    {
        $isBlocked = self::isBlockedWithOwner(':playerId');

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    own.id AS stopwatch_id,
    own.name,
    own.puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until > :now THEN NULL ELSE puzzle.image END AS puzzle_image,
    1 + others.everybody AS everybody,
    CASE WHEN shared.status IN (:stopped) THEN 1 ELSE 0 END + others.done AS done
FROM stopwatch own
LEFT JOIN stopwatch_person me ON me.own_stopwatch_id = own.id AND me.joined_at IS NOT NULL AND me.gone_at IS NULL
INNER JOIN stopwatch shared ON shared.id = CASE WHEN own.kind = :each THEN own.id ELSE me.stopwatch_id END
LEFT JOIN puzzle ON puzzle.id = own.puzzle_id
CROSS JOIN LATERAL (
    SELECT
        COUNT(*) AS everybody,
        COUNT(*) FILTER (WHERE CASE WHEN person.joined_at IS NULL THEN person.done_after_milliseconds IS NOT NULL ELSE clock.status IN (:stopped) END) AS done
    FROM stopwatch_person person
    LEFT JOIN stopwatch clock ON clock.id = person.own_stopwatch_id
    WHERE person.stopwatch_id = shared.id AND person.gone_at IS NULL
) others
WHERE own.player_id = :playerId
    AND own.status = :finished
    AND own.countdown_seconds > 0
    AND (own.laps->0->>'start')::timestamp > :startedAfter
    AND NOT {$isBlocked}
ORDER BY own.id DESC
SQL,
            [
                'playerId' => $playerId,
                'each' => StopwatchKind::Each->value,
                'finished' => StopwatchStatus::Finished->value,
                'stopped' => [StopwatchStatus::Paused->value, StopwatchStatus::Finished->value],
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'startedAfter' => $this->clock->now()->modify('-' . self::HOURS_TO_FINISH . ' hours')->format('Y-m-d H:i:s.v'),
            ],
            ['stopped' => ArrayParameterType::STRING],
        );

        $goingOn = [];

        foreach ($rows as $row) {
            /** @var array{stopwatch_id: string, name: null|string, puzzle_id: null|string, puzzle_name: null|string, puzzle_image: null|string, everybody: int, done: int} $row */
            if ($row['done'] < $row['everybody']) {
                $goingOn[] = new StopwatchPartyGoingOn(
                    stopwatchId: $row['stopwatch_id'],
                    name: $row['name'],
                    puzzleId: $row['puzzle_id'],
                    puzzleName: $row['puzzle_name'],
                    puzzleImage: $row['puzzle_image'],
                    done: $row['done'],
                    everybody: $row['everybody'],
                );
            }
        }

        return $goingOn;
    }

    private function pace(null|DateTimeImmutable $startedAt, null|int $milliseconds): StopwatchPartyPace
    {
        return match (true) {
            $startedAt === null => StopwatchPartyPace::Waiting,
            $milliseconds !== null => StopwatchPartyPace::Done,
            $this->clock->now() >= $startedAt->modify('+' . self::HOURS_TO_FINISH . ' hours') => StopwatchPartyPace::NoTime,
            default => StopwatchPartyPace::Puzzling,
        };
    }

    /**
     * In either direction, as in GetStopwatchToJoin: for who waits it is then one that never was. A block between two of the others
     * hides only names
     */
    private static function isBlockedWithOwner(string $viewerId): string
    {
        return <<<SQL
EXISTS (
        SELECT 1
        FROM user_block
        WHERE (user_block.blocker_id = {$viewerId} AND user_block.blocked_id = shared.player_id)
            OR (user_block.blocked_id = {$viewerId} AND user_block.blocker_id = shared.player_id)
    )
SQL;
    }

    private static function moment(string $lapTime): DateTimeImmutable
    {
        return new DateTimeImmutable($lapTime, new DateTimeZone('UTC'));
    }
}
