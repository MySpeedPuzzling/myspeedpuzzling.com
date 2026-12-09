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
     * The player's row, created (and persisted) on the first change
     */
    public function forPlayer(Player $player): FeedSettings
    {
        $settings = $this->entityManager->find(FeedSettings::class, $player->id);

        if ($settings === null) {
            $settings = new FeedSettings($player, $this->clock->now());
            $this->entityManager->persist($settings);
        }

        return $settings;
    }
}
