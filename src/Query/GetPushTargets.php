<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\PushCategory;

/**
 * Who gets a push, on which devices (docs/features/mobile-apps/push-notifications.md). The first question of every
 * push is "has the player a device at all" - nearly every notification belongs to a player without the app, so that
 * index lookup is all the work most of them cost.
 */
readonly final class GetPushTargets
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The player's devices when the category is on for them, else none.
     *
     * @return list<string> push_device ids
     */
    public function devicesFor(string $playerId, PushCategory $category): array
    {
        /** @var list<array{id: string, categories: null|string}> $rows */
        $rows = $this->database
            ->executeQuery(
                <<<SQL
SELECT push_device.id, push_settings.categories::text AS categories
FROM push_device
LEFT JOIN push_settings ON push_settings.player_id = push_device.player_id
WHERE push_device.player_id = :playerId
ORDER BY push_device.created_at
SQL,
                ['playerId' => $playerId],
            )
            ->fetchAllAssociative();

        if ($rows === [] || self::isEnabled($rows[0]['categories'], $category) === false) {
            return [];
        }

        return array_map(static fn (array $row): string => $row['id'], $rows);
    }

    /**
     * Of the given players: those with a device and the category on.
     *
     * @param list<string> $playerIds
     * @return list<string>
     */
    public function playersWithCategoryOn(array $playerIds, PushCategory $category): array
    {
        if ($playerIds === []) {
            return [];
        }

        /** @var list<array{player_id: string, categories: null|string}> $rows */
        $rows = $this->database
            ->executeQuery(
                <<<SQL
SELECT DISTINCT push_device.player_id, push_settings.categories::text AS categories
FROM push_device
LEFT JOIN push_settings ON push_settings.player_id = push_device.player_id
WHERE push_device.player_id IN (:playerIds)
SQL,
                ['playerIds' => $playerIds],
                ['playerIds' => ArrayParameterType::STRING],
            )
            ->fetchAllAssociative();

        $players = [];

        foreach ($rows as $row) {
            if (self::isEnabled($row['categories'], $category)) {
                $players[] = $row['player_id'];
            }
        }

        return $players;
    }

    /**
     * @return array<string, bool> PushCategory value => on, every category
     */
    public function settingsOf(string $playerId): array
    {
        $categories = $this->database
            ->executeQuery('SELECT categories FROM push_settings WHERE player_id = :playerId', ['playerId' => $playerId])
            ->fetchOne();

        $settings = [];

        foreach (PushCategory::cases() as $category) {
            $settings[$category->value] = self::isEnabled(is_string($categories) ? $categories : null, $category);
        }

        return $settings;
    }

    /**
     * The player's phones for the Push notifications page, newest registration first.
     *
     * @return list<array{id: string, installation_id: string, platform: string, app_version: string, created_at: string, last_seen_at: string}>
     */
    public function phonesOf(string $playerId): array
    {
        /** @var list<array{id: string, installation_id: string, platform: string, app_version: string, created_at: string, last_seen_at: string}> */
        return $this->database
            ->executeQuery(
                'SELECT id, installation_id, platform, app_version, created_at, last_seen_at FROM push_device WHERE player_id = :playerId ORDER BY last_seen_at DESC',
                ['playerId' => $playerId],
            )
            ->fetchAllAssociative();
    }

    public function isInstallationOf(string $installationId, string $playerId): bool
    {
        return $this->database
            ->executeQuery(
                'SELECT 1 FROM push_device WHERE installation_id = :installationId AND player_id = :playerId',
                ['installationId' => $installationId, 'playerId' => $playerId],
            )
            ->fetchOne() !== false;
    }

    public function hasDevice(string $playerId): bool
    {
        return $this->database
            ->executeQuery('SELECT 1 FROM push_device WHERE player_id = :playerId LIMIT 1', ['playerId' => $playerId])
            ->fetchOne() !== false;
    }

    private static function isEnabled(null|string $categoriesJson, PushCategory $category): bool
    {
        if ($categoriesJson === null) {
            return $category->enabledByDefault();
        }

        $categories = json_decode($categoriesJson, true);

        if (is_array($categories) && is_bool($categories[$category->value] ?? null)) {
            return $categories[$category->value];
        }

        return $category->enabledByDefault();
    }
}
