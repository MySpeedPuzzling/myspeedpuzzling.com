<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventResultsSheet;
use SpeedPuzzling\Web\Entity\EventResultsSheetTab;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;

/**
 * Makes a fixture event one the results import created (one sheet tab = one event) - for tests of what an imported
 * event's sheet decides by itself (its rounds and their time limits: unfinished-results-plan.md "Typed time limit").
 */
final class ImportedEventSeeding
{
    public static function markImported(EntityManagerInterface $entityManager, string $competitionId): void
    {
        $organization = $entityManager->find(Organization::class, OrganizationFixture::ORGANIZATION_RIVERBEND);
        $actingPlayer = $entityManager->find(Player::class, PlayerFixture::PLAYER_WITH_STRIPE);
        assert($organization !== null && $actingPlayer !== null);

        $sheet = new EventResultsSheet(
            id: Uuid::uuid7(),
            spreadsheetId: 'seeded-imported-event-' . Uuid::uuid7()->toString(),
            organization: $organization,
            actingPlayer: $actingPlayer,
            timezone: 'Europe/Prague',
            countryCode: 'cz',
            addedAt: TestClock::now(),
        );
        $entityManager->persist($sheet);

        $tabId = Uuid::uuid7();
        $entityManager->persist(new EventResultsSheetTab($tabId, $sheet, 'seeded-imported', 'Seeded imported event'));
        $entityManager->flush();

        $entityManager->getConnection()->executeStatement(
            'UPDATE event_results_sheet_tab SET competition_id = :competitionId WHERE id = :id',
            ['competitionId' => $competitionId, 'id' => $tabId->toString()],
        );
        $entityManager->clear();
    }
}
