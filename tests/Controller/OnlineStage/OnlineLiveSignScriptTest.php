<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineStage;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The hosts' one live sign (docs/features/online-competitions/venue-parts.md §3 "As built: one live sign"): the Stage page
 * as the server renders it, with its real script under node (tests/online-live-sign-harness.mjs) - what the sign says after
 * a reload, live, muted and without a connection, Space, "Still live?" -, the one Stage tab and the control room's sign.
 */
final class OnlineLiveSignScriptTest extends WebTestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage');
        self::assertResponseIsSuccessful();

        $process = new Process([$node, __DIR__ . '/../../online-live-sign-harness.mjs']);
        $process->setInput((string) $browser->getResponse()->getContent());
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(19, count($results));

        self::assertSame([], array_filter($results, static fn (string $result): bool => $result !== 'ok'));
    }
}
