<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\StopwatchToJoin;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * A stopwatch for somebody who is not its owner (docs/features/stopwatch.md "Joining"). Null says nothing about why: no such
 * stopwatch or code, too late, already started, a block between the two in either direction, or taken out by the owner.
 * JoinStopwatchHandler asks the same again.
 *
 * The owner is named also when their profile is private: they show the code, or put this very person on the list. Nobody else is
 */
readonly final class GetStopwatchToJoin
{
    // The same as StopwatchKind::canBeJoined()
    private const string CAN_BE_JOINED = "(stopwatch.kind = :each AND (stopwatch.status = :notStarted OR (stopwatch.laps->0->>'start')::timestamp > :startedAfter))";

    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    public function byCode(string $codeHash, string $viewerId): null|StopwatchToJoin
    {
        return $this->find(
            'stopwatch.join_token_hash = :codeHash AND stopwatch.join_token_expires_at > :now AND viewer.removed_by_owner IS NOT TRUE AND ' . self::CAN_BE_JOINED,
            ['codeHash' => $codeHash, 'now' => $this->now()],
            $viewerId,
        );
    }

    /**
     * Only for who is on its list. Who has their own clock in it finds that one for as long as the stopwatch is there
     */
    public function byId(string $stopwatchId, string $viewerId): null|StopwatchToJoin
    {
        if (Uuid::isValid($stopwatchId) === false) {
            return null;
        }

        return $this->find(
            'stopwatch.id = :stopwatchId AND viewer.id IS NOT NULL AND viewer.gone_at IS NULL AND (' . self::CAN_BE_JOINED . ' OR (viewer.joined_at IS NOT NULL AND viewer.own_stopwatch_id IS NOT NULL))',
            ['stopwatchId' => $stopwatchId],
            $viewerId,
        );
    }

    /**
     * For somebody signed out, who is told nothing else about it
     */
    public function isCodeValid(string $codeHash): bool
    {
        return $this->database->fetchOne(
            'SELECT 1 FROM stopwatch WHERE join_token_hash = :codeHash AND join_token_expires_at > :now AND ' . self::CAN_BE_JOINED,
            ['codeHash' => $codeHash, 'now' => $this->now(), ...$this->canBeJoined()],
        ) !== false;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function find(string $condition, array $parameters, string $viewerId): null|StopwatchToJoin
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('owner');

        // A block an admin made (source) is told to nobody, also not here
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    stopwatch.id AS stopwatch_id,
    stopwatch.puzzle_id,
    stopwatch.laps->0->>'start' AS started_at,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE owner.country END AS owner_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE owner.avatar END AS owner_avatar,
    COALESCE({$isPrivate}, false) AS owner_private,
    viewer.id IS NOT NULL AND viewer.gone_at IS NULL AS is_on_list,
    viewer.joined_at IS NOT NULL AND viewer.gone_at IS NULL AS is_joined,
    CASE WHEN viewer.gone_at IS NULL THEN viewer.id END AS person_id,
    CASE WHEN viewer.joined_at IS NOT NULL AND viewer.gone_at IS NULL THEN viewer.own_stopwatch_id END AS own_stopwatch_id,
    (SELECT COUNT(*) FROM stopwatch_person person WHERE person.stopwatch_id = stopwatch.id AND person.gone_at IS NULL) AS on_list,
    EXISTS (
        SELECT 1
        FROM stopwatch_person person
        INNER JOIN user_block ON user_block.blocked_id = person.player_id AND user_block.blocker_id = :viewerId AND user_block.source = 'self'
        WHERE person.stopwatch_id = stopwatch.id AND person.gone_at IS NULL
    ) AS has_blocked
FROM stopwatch
INNER JOIN player owner ON owner.id = stopwatch.player_id
LEFT JOIN stopwatch_person viewer ON viewer.stopwatch_id = stopwatch.id AND viewer.player_id = :viewerId
WHERE {$condition}
    AND NOT EXISTS (
        SELECT 1
        FROM user_block
        WHERE (user_block.blocker_id = :viewerId AND user_block.blocked_id = stopwatch.player_id)
            OR (user_block.blocked_id = :viewerId AND user_block.blocker_id = stopwatch.player_id)
    )
SQL,
            [...$parameters, 'viewerId' => $viewerId, ...$this->canBeJoined()],
        );

        if ($row === false) {
            return null;
        }

        /** @var array{stopwatch_id: string, puzzle_id: null|string, owner_id: string, owner_name: null|string, owner_code: string, owner_country: null|string, owner_avatar: null|string, owner_private: bool, is_on_list: bool, is_joined: bool, on_list: int, has_blocked: bool, person_id: null|string, own_stopwatch_id: null|string, started_at: null|string} $row */
        return new StopwatchToJoin(
            stopwatchId: $row['stopwatch_id'],
            isOwner: $row['owner_id'] === strtolower($viewerId),
            ownerId: $row['owner_id'],
            ownerName: PlayerDisplayName::of($row['owner_name'], $row['owner_code']),
            ownerCountry: $row['owner_country'],
            ownerAvatar: $row['owner_avatar'],
            isOwnerPrivate: $row['owner_private'],
            puzzleId: $row['puzzle_id'],
            peopleCount: $row['on_list'] + 1,
            isOnList: $row['is_on_list'],
            isJoined: $row['is_joined'],
            isFull: $row['is_on_list'] === false && $row['on_list'] >= PuzzlersGrouping::MOST_CO_PUZZLERS,
            hasSomebodyTheyBlocked: $row['has_blocked'],
            personId: $row['person_id'],
            ownStopwatchId: $row['own_stopwatch_id'],
            startsAt: $row['started_at'] === null ? null : new DateTimeImmutable($row['started_at'], new DateTimeZone('UTC')),
        );
    }

    /**
     * @return array<string, string>
     */
    private function canBeJoined(): array
    {
        return [
            'each' => StopwatchKind::Each->value,
            'notStarted' => StopwatchStatus::NotStarted->value,
            'startedAfter' => $this->clock->now()->modify('-' . StopwatchKind::HOURS_TO_JOIN . ' hours')->format('Y-m-d H:i:s.v'),
        ];
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
