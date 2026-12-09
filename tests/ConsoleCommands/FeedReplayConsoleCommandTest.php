<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\ConsoleCommands;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The read-only replay and timing of Home's ranking (docs/features/home-feed/ranking.md) runs on a seeded log
 */
final class FeedReplayConsoleCommandTest extends KernelTestCase
{
    use HomeFeedSeeding;

    public function testReplayAndTiming(): void
    {
        $kernel = self::bootKernel();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        $command = (new Application($kernel))->find('myspeedpuzzling:feed:replay');

        $tester = new CommandTester($command);
        $tester->execute(['--days' => '2']);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('cards by kind', $tester->getDisplay());

        $tester->execute(['--viewer' => PlayerFixture::PLAYER_REGULAR, '--time' => '2']);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('beat your time', $tester->getDisplay());
    }
}
