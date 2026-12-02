<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PushSettings;

readonly final class PushSettingsRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $playerId): null|PushSettings
    {
        return $this->entityManager->find(PushSettings::class, $playerId);
    }

    public function save(PushSettings $settings): void
    {
        $this->entityManager->persist($settings);
    }
}
