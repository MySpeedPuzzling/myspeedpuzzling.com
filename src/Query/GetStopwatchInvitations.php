<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\StopwatchInvitation;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\StopwatchJoinRules;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * The stopwatches somebody else invited a player to (docs/features/stopwatch.md "The invitation"). Never the player's own: none of
 * them is their running stopwatch (GetStopwatch::allForPlayer())
 */
readonly final class GetStopwatchInvitations
{
    /**
     * A prepared stopwatch may never be started, and nothing clears it away: somebody else's forgotten plan does not stand on a person's
     * page for ever. Its page and the line in the bell stay, so nothing ends in "no longer there"
     */
    private const int DAYS_ON_THE_SHELF = 14;

    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private StopwatchSameClock $stopwatchSameClock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Those not answered yet, of the last two weeks
     *
     * @return list<StopwatchInvitation> the newest first
     */
    public function ofPlayer(string $playerId): array
    {
        return $this->find(
            'FROM stopwatch_person person INNER JOIN stopwatch ON stopwatch.id = person.stopwatch_id AND person.gone_at IS NULL',
            'person.player_id = :playerId AND person.invited_at > :invitedAfter AND person.joined_at IS NULL',
            $playerId,
            ['invitedAfter' => $this->clock->now()->modify('-' . self::DAYS_ON_THE_SHELF . ' days')->format('Y-m-d H:i:s')],
        );
    }

    /**
     * The one a line in the bell is about. Null: the page it would open is not there for them any more
     */
    public function ofNotification(string $notificationId, string $playerId): null|StopwatchInvitation
    {
        return $this->find(
            'FROM notification INNER JOIN stopwatch ON stopwatch.id = notification.target_stopwatch_id INNER JOIN stopwatch_person person ON person.stopwatch_id = stopwatch.id AND person.player_id = notification.player_id AND person.gone_at IS NULL',
            'notification.id = :notificationId AND notification.player_id = :playerId',
            $playerId,
            ['notificationId' => $notificationId],
        )[0] ?? null;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<StopwatchInvitation>
     */
    private function find(string $from, string $condition, string $playerId, array $parameters = []): array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('owner');
        $isThere = StopwatchJoinRules::sqlIsThereFor('person', 'stopwatch', ':startedAfter', $this->stopwatchSameClock->sqlIsOnFor('stopwatch'));
        $noBlock = StopwatchJoinRules::sqlNoBlock('stopwatch', ':playerId');

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    stopwatch.id AS stopwatch_id,
    stopwatch.status,
    person.joined_at IS NOT NULL AS is_joined,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE owner.avatar END AS owner_avatar,
    CASE WHEN {$isPrivate} THEN NULL ELSE owner.country END AS owner_country,
    COALESCE({$isPrivate}, false) AS owner_private,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    CASE WHEN puzzle.hide_image_until > :now THEN NULL ELSE puzzle.image END AS puzzle_image
{$from}
INNER JOIN player owner ON owner.id = stopwatch.player_id
LEFT JOIN puzzle ON puzzle.id = stopwatch.puzzle_id
WHERE {$condition}
    AND {$isThere}
    AND {$noBlock}
ORDER BY person.invited_at DESC NULLS LAST, person.id DESC
SQL,
            [
                ...$parameters,
                'playerId' => $playerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'startedAfter' => $this->clock->now()->modify('-' . StopwatchKind::HOURS_TO_JOIN . ' hours')->format('Y-m-d H:i:s.v'),
            ],
        );

        /** @var list<array{stopwatch_id: string, status: string, is_joined: bool, owner_id: string, owner_name: null|string, owner_code: string, owner_avatar: null|string, owner_country: null|string, owner_private: bool, puzzle_id: null|string, puzzle_name: null|string, pieces_count: null|int, puzzle_image: null|string}> $rows */
        $puzzleIds = array_values(array_unique(array_filter(array_column($rows, 'puzzle_id'))));
        // By the reader's id: the worker that writes the push has no viewer
        $secret = $puzzleIds === [] ? [] : $this->secretPuzzleAccess->hiddenFromPlayerAmong($puzzleIds, $playerId);

        return array_map(static function (array $row) use ($secret): StopwatchInvitation {
            $isPuzzleShown = $row['puzzle_id'] !== null && isset($secret[$row['puzzle_id']]) === false;

            return new StopwatchInvitation(
                stopwatchId: $row['stopwatch_id'],
                ownerId: $row['owner_id'],
                ownerName: PlayerDisplayName::of($row['owner_name'], $row['owner_code']),
                ownerAvatar: $row['owner_avatar'],
                ownerCountry: CountryCode::fromCode($row['owner_country']),
                isOwnerPrivate: $row['owner_private'],
                puzzleName: $isPuzzleShown ? $row['puzzle_name'] : null,
                piecesCount: $isPuzzleShown ? $row['pieces_count'] : null,
                puzzleImage: $isPuzzleShown ? $row['puzzle_image'] : null,
                isStarted: $row['status'] !== StopwatchStatus::NotStarted->value,
                isRunning: $row['status'] === StopwatchStatus::Running->value,
                isJoined: $row['is_joined'],
            );
        }, $rows);
    }
}
