<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\FeedSettings;
use SpeedPuzzling\Web\Entity\Player;

readonly final class FeedSettingsRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The player's row, created on the first change. Two first writes can come at once (the seen beacon on leaving Home
     * and a Customize autosave or a card action): a persisted new entity would make both INSERT the same primary key
     * and one answer 500. So the first one creates the row with ON CONFLICT DO NOTHING - the other waits for it and
     * does nothing - and both load it. Native SQL because Doctrine has no upsert; it runs once per player.
     */
    /**
     * The player's row if they ever changed something - null = every default. Never creates one (the notification
     * writers only read).
     */
    public function find(string $playerId): null|FeedSettings
    {
        return $this->entityManager->find(FeedSettings::class, $playerId);
    }

    public function forPlayer(Player $player): FeedSettings
    {
        $settings = $this->entityManager->find(FeedSettings::class, $player->id);

        if ($settings !== null) {
            return $settings;
        }

        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, piece_buckets, hidden_player_ids, dismissed_beaten, seen_until_at, settings_version)
            VALUES (:playerId, :now, 'everyone', '[]', NULL, '[]', '[]', NULL, 0)
            ON CONFLICT (player_id) DO NOTHING",
            ['playerId' => $player->id->toString(), 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        $settings = $this->entityManager->find(FeedSettings::class, $player->id);
        assert($settings !== null);

        return $settings;
    }
}
