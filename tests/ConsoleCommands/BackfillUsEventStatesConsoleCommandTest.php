<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\ConsoleCommands;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * docs/features/us-states.md "Backfill" - a dry run changes nothing, --apply sets the unambiguous ones only
 */
final class BackfillUsEventStatesConsoleCommandTest extends KernelTestCase
{
    public function testDryRunListsAndApplySets(): void
    {
        $kernel = self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE competition SET location_country_code = 'us', location = 'Madison, WI 53703' WHERE id = :id", ['id' => CompetitionFixture::COMPETITION_UNAPPROVED]);
        $connection->executeStatement("UPDATE competition SET location_country_code = 'us', location = 'Lakeside' WHERE id = :id", ['id' => CompetitionFixture::COMPETITION_WJPC_2024]);

        $tester = new CommandTester(new Application($kernel)->find('myspeedpuzzling:backfill-us-event-states'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('US-WI', $tester->getDisplay());
        self::assertStringContainsString('Lakeside', $tester->getDisplay());
        self::assertNull($this->stored($connection, CompetitionFixture::COMPETITION_UNAPPROVED), 'a dry run writes nothing');

        $tester->execute(['--apply' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertSame('US-WI', $this->stored($connection, CompetitionFixture::COMPETITION_UNAPPROVED));
        self::assertNull($this->stored($connection, CompetitionFixture::COMPETITION_WJPC_2024), 'ambiguous: skipped');
    }

    private function stored(Connection $connection, string $id): null|string
    {
        $value = $connection->fetchOne('SELECT location_subdivision_code FROM competition WHERE id = :id', ['id' => $id]);

        return is_string($value) ? $value : null;
    }
}
