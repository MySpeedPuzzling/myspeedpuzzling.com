<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The lounge's chat read (`GET /api/compete/{token}/lounge`, venue-parts.md §4 "Who gets in"): only for whom may be in
 * the lounge now - somebody still solving reads nothing of what the finishers say about the puzzle, nor does anybody
 * once a host closed the lounge.
 */
final class ApiLoungeControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->connection = self::getContainer()->get(Connection::class);
        // The round began half an hour ago (TestClock 12:00 UTC), its clock not running: the lounge is open
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        // Arthur finished and talks about the puzzle
        $this->connection->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, text, received_at, scope, scope_seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'lounge', 'text', :participant, 'The sky was the hardest part', " . TestClock::SQL_NOW . ', :scope, 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'scope' => LiveVideoScope::hall($round)->value],
        );
    }

    public function testASolverReadsNothingOfTheLounge(): void
    {
        self::assertStringContainsString('The sky was the hardest part', $this->read()['text'], 'The line is not read while the lounge is open - no test.');

        // Olivia's round runs and she has no finish yet: still solving
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $read = $this->read();
        self::assertStringNotContainsString('The sky was the hardest part', $read['text']);
        self::assertSame('still_solving', $read['refused']);

        // The clock stops: she reads it
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertStringContainsString('The sky was the hardest part', $this->read()['text']);

        // A host closes the lounge: nobody reads
        $this->connection->executeStatement(
            "INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at, kept_open)
             SELECT gen_uuid_v7(), :competition, scope, 'open', false, " . TestClock::SQL_NOW . ', false FROM online_message WHERE participant_id = :participant',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        $read = $this->read();
        self::assertStringNotContainsString('The sky was the hardest part', $read['text']);
        self::assertSame('closed', $read['refused']);
    }

    /**
     * @return array{text: string, refused: mixed}
     */
    private function read(): array
    {
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge');
        self::assertResponseIsSuccessful();
        $text = (string) $this->browser->getResponse()->getContent();
        $json = json_decode($text, true);
        self::assertIsArray($json);

        return ['text' => $text, 'refused' => $json['refused'] ?? null];
    }
}
