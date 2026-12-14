<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\EventRefusedBySeries;
use SpeedPuzzling\Web\Exceptions\RejectedEventNotMovable;
use SpeedPuzzling\Web\Message\MoveEventsToSeries;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * "Add existing events": several events move into a series together or not at all
 */
final class MoveEventsToSeriesHandlerTest extends KernelTestCase
{
    private const array EVENTS = [OrganizationFixture::COMPETITION_RIVERBEND_OPEN, OrganizationFixture::COMPETITION_DRAFT_NIGHT];

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheyMoveTogetherAndATakenAddressGetsANumber(): void
    {
        $this->database->executeStatement(
            'UPDATE competition SET slug = :slug WHERE id = :id',
            ['slug' => 'spring-open', 'id' => OrganizationFixture::EDITION_LANTERN_1],
        );
        $this->database->executeStatement(
            'UPDATE competition SET slug = NULL, name = :name WHERE id = :id',
            ['name' => 'Spring Open', 'id' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN],
        );

        $this->move();

        self::assertSame([OrganizationFixture::SERIES_LANTERN_NIGHTS], $this->seriesOfAll());
        self::assertSame('spring-open-2', $this->database->fetchOne('SELECT slug FROM competition WHERE id = :id', ['id' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN]));

        // Sent again (a double click): nothing left to do, nothing fails
        $this->move();
        self::assertSame([OrganizationFixture::SERIES_LANTERN_NIGHTS], $this->seriesOfAll());
    }

    public function testOneRefusedEventMovesNoneAndIsNamed(): void
    {
        $this->database->executeStatement(
            'UPDATE competition SET approved_at = NULL, rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OrganizationFixture::COMPETITION_DRAFT_NIGHT],
        );

        try {
            $this->move();
            self::fail('A rejected event must be refused');
        } catch (Throwable $failure) {
            $refused = EventWizardRefusal::find($failure, EventRefusedBySeries::class);
            self::assertNotNull($refused, (string) $failure);
            self::assertSame(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $refused->eventName);
            self::assertNotNull(EventWizardRefusal::find($refused->reason, RejectedEventNotMovable::class));
        }

        self::assertSame([null], $this->seriesOfAll());
    }

    private function move(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new MoveEventsToSeries(
            competitionIds: self::EVENTS,
            targetSeriesId: OrganizationFixture::SERIES_LANTERN_NIGHTS,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
        ));
    }

    /**
     * @return list<mixed> each series the events are in, once
     */
    private function seriesOfAll(): array
    {
        return $this->database->fetchFirstColumn(
            'SELECT DISTINCT series_id::text FROM competition WHERE id IN (:first, :second)',
            ['first' => self::EVENTS[0], 'second' => self::EVENTS[1]],
        );
    }
}
