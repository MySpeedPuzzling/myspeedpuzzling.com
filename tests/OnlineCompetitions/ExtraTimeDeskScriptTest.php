<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The results desk's "Extra time" after a result (docs/features/online-competitions/extra-time.md "As built: PR 4"): the
 * row is drawn by the script, the label by the server - the shared one (templates/_label.html.twig, kind `extra_time`),
 * the page and its real script together (tests/results-desk-page-harness.mjs)
 */
final class ExtraTimeDeskScriptTest extends WebTestCase
{
    public function testAResultInTheExtraTimeCarriesTheSharedLabel(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE online_round SET extra_minutes = 10 WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement(
            'UPDATE competition_participant_round SET result_seconds = 3720, result_in_extra_time = true WHERE id = :entry',
            ['entry' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $connection->executeStatement(
            'UPDATE competition_participant_round SET result_seconds = 3540, result_in_extra_time = false WHERE id = :entry',
            ['entry' => OnlineRoundsFixture::ENTRY_ANONYMOUS],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $page = $browser->request('GET', '/en/manage-round-results/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('.results-desk-extra-time'), 'no look of its own any more');

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../results-desk-page-harness.mjs'], input: (string) $browser->getResponse()->getContent());
        $process->mustRun();
        /** @var array{errors: list<string>, extraTime: list<array{look: string, text: string, icon: bool}>} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $facts['errors']);
        self::assertSame([['look' => 'label-pill', 'text' => 'Extra time', 'icon' => true]], $facts['extraTime'], 'one row, the shared label');
    }
}
