<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\DeleteCompetition;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A deleted event's photos (docs/features/galleries.md §4.6): their rows cascade, their objects are queued for after the
 * commit - read before the rows go
 */
final class DeleteCompetitionEventPhotosTest extends KernelTestCase
{
    use EventPhotoCleanUpScenario;

    public function testTheObjectsOfADeletedEventsPhotosAreQueued(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $event = CompetitionFixture::COMPETITION_WJPC_2024;
        $official = self::eventPhoto($database, $event, 'official', PlayerFixture::PLAYER_ADMIN);
        $community = self::eventPhoto($database, $event, 'community', PlayerFixture::PLAYER_REGULAR);
        $otherEvent = self::eventPhoto($database, CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'community', PlayerFixture::PLAYER_REGULAR);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteCompetition(competitionId: $event));

        $queued = self::queued(DeleteEventPhotoFiles::class);
        self::assertCount(1, $queued);
        self::assertEqualsCanonicalizing([$official, $community], $queued[0]->paths);
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM event_photo WHERE competition_id = :id', ['id' => $event]));
        self::assertSame($otherEvent, $database->fetchOne('SELECT path FROM event_photo'));
    }

    public function testAnEventWithoutPhotosQueuesNothing(): void
    {
        self::bootKernel();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteCompetition(competitionId: CompetitionFixture::COMPETITION_UNAPPROVED));

        self::assertSame([], self::queued(DeleteEventPhotoFiles::class));
    }
}
