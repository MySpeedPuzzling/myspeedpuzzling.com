<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Message\SetEventSubdivision;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The backfill's write (docs/features/us-states.md "Backfill"): sets a missing state of a US event or series, never
 * overwrites one, never sets one outside the US.
 */
final class SetEventSubdivisionHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testSetsAMissingStateOnly(): void
    {
        $this->connection->executeStatement("UPDATE competition SET location_country_code = 'us' WHERE id = :id", ['id' => CompetitionFixture::COMPETITION_UNAPPROVED]);

        $this->messageBus->dispatch(new SetEventSubdivision('competition', CompetitionFixture::COMPETITION_UNAPPROVED, 'US-WI'));
        self::assertSame('US-WI', $this->stored('competition', CompetitionFixture::COMPETITION_UNAPPROVED));

        $this->messageBus->dispatch(new SetEventSubdivision('competition', CompetitionFixture::COMPETITION_UNAPPROVED, 'US-CO'));
        self::assertSame('US-WI', $this->stored('competition', CompetitionFixture::COMPETITION_UNAPPROVED), 'never overwritten');
    }

    public function testASeriesInTheUsAndNothingElsewhere(): void
    {
        $this->messageBus->dispatch(new SetEventSubdivision('series', CompetitionSeriesFixture::SERIES_EJJ, 'US-WI'));
        self::assertNull($this->stored('competition_series', CompetitionSeriesFixture::SERIES_EJJ), 'not in the US');

        $this->connection->executeStatement("UPDATE competition_series SET location_country_code = 'us' WHERE id = :id", ['id' => CompetitionSeriesFixture::SERIES_EJJ]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new SetEventSubdivision('series', CompetitionSeriesFixture::SERIES_EJJ, 'US-WI'));
        self::assertSame('US-WI', $this->stored('competition_series', CompetitionSeriesFixture::SERIES_EJJ));
    }

    private function stored(string $table, string $id): null|string
    {
        $value = $this->connection->fetchOne("SELECT location_subdivision_code FROM {$table} WHERE id = :id", ['id' => $id]);

        return is_string($value) ? $value : null;
    }
}
