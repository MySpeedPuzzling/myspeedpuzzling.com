<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineStageSettings;
use SpeedPuzzling\Web\Value\StageSwitches;

readonly final class OnlineStageSettingsRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function ofCompetition(string $competitionId): null|OnlineStageSettings
    {
        $settings = $this->entityManager->getRepository(OnlineStageSettings::class)->findOneBy(['competition' => strtolower($competitionId)]);

        return $settings instanceof OnlineStageSettings ? $settings : null;
    }

    /**
     * Which of the events have settings of their own, in one query
     *
     * @param list<string> $competitionIds
     * @return array<string, true> event id => true
     */
    public function existingAmong(array $competitionIds): array
    {
        $competitionIds = array_values(array_filter($competitionIds, Uuid::isValid(...)));

        if ($competitionIds === []) {
            return [];
        }

        $existing = [];

        foreach ($this->entityManager->getRepository(OnlineStageSettings::class)->findBy(['competition' => array_map(strtolower(...), $competitionIds)]) as $settings) {
            $existing[$settings->competition->id->toString()] = true;
        }

        return $existing;
    }

    /**
     * The event's switches - all off without a row
     */
    public function switchesOf(string $competitionId): StageSwitches
    {
        return $this->ofCompetition($competitionId)?->switches() ?? StageSwitches::allOff();
    }

    /**
     * The settings whose program link this is (the hash of its token) - only while the Broadcast is on
     */
    public function ofProgramTokenHash(string $hash): null|OnlineStageSettings
    {
        $settings = $this->entityManager->getRepository(OnlineStageSettings::class)->findOneBy(['programTokenHash' => $hash, 'broadcastEnabled' => true]);

        return $settings instanceof OnlineStageSettings ? $settings : null;
    }

    public function save(OnlineStageSettings $settings): void
    {
        $this->entityManager->persist($settings);
    }
}
