<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\CatalogueDecisionToPush;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * What a player's next push about their decided suggestions tells (docs/features/mobile-apps/push-notifications.md
 * "Decisions come together").
 */
readonly final class GetCatalogueDecisionsToPush
{
    // What waited longer is old news - the bell has it
    private const int MAX_AGE_HOURS = 24;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Was anything decided for the player after this one? Then that one's push is still to come and tells of both.
     */
    public function isAnyNewerThan(string $playerId, string $notificationId): bool
    {
        // UUID v7: a later row has a greater id
        return $this->database->executeQuery(
            'SELECT 1 FROM notification WHERE player_id = :playerId AND type IN (:types) AND id > :notificationId LIMIT 1',
            ['playerId' => $playerId, 'types' => self::types(), 'notificationId' => $notificationId],
            ['types' => ArrayParameterType::STRING],
        )->fetchOne() !== false;
    }

    /**
     * The unread ones since the player's last push about decisions, oldest first.
     *
     * @return list<CatalogueDecisionToPush>
     */
    public function forPlayer(string $playerId): array
    {
        $query = <<<SQL
SELECT notification.id, notification.type
FROM notification
WHERE notification.player_id = :playerId
    AND notification.type IN (:types)
    AND notification.read_at IS NULL
    AND notification.notified_at >= :since::timestamp
    AND notification.notified_at >= COALESCE(
        (SELECT MAX(sent_push.sent_at) FROM sent_push WHERE sent_push.player_id = :playerId AND sent_push.notification_type IN (:types)),
        :since::timestamp
    )
ORDER BY notification.id
SQL;

        /** @var list<array{id: string, type: string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => $playerId,
            'types' => self::types(),
            'since' => $this->clock->now()->modify('-' . self::MAX_AGE_HOURS . ' hours')->format('Y-m-d H:i:s'),
        ], [
            'types' => ArrayParameterType::STRING,
        ])->fetchAllAssociative();

        return array_map(
            static fn (array $row): CatalogueDecisionToPush => new CatalogueDecisionToPush($row['id'], NotificationType::from($row['type'])),
            $rows,
        );
    }

    /**
     * @return list<string>
     */
    private static function types(): array
    {
        return array_values(array_map(
            static fn (NotificationType $type): string => $type->value,
            array_filter(NotificationType::cases(), static fn (NotificationType $type): bool => $type->isCatalogueDecision()),
        ));
    }
}
