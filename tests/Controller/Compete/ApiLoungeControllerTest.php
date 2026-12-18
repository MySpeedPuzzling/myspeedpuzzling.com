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
     * A simple-timer round has no video: nobody could hear a microphone, so the lounge is chat only for its people - the
     * venue says so (`me.video: false`) and the server refuses a voice (`not_in_room`), whatever the provider
     */
    public function testWithoutVideoTheLoungeIsChatOnly(): void
    {
        self::assertFalse($this->venueMe()['video'] ?? null, 'the fixture round has no video');
        $answer = $this->voice('open');
        self::assertFalse($answer['done'] ?? null);
        self::assertSame('not_in_room', $answer['refused'] ?? null);
        self::assertSame('not_in_room', $this->voice('hand')['refused'] ?? null, 'no hand either');
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM live_video_voice'));

        // The round films with video: the same person may speak
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertTrue($this->venueMe()['video'] ?? null);
        self::assertTrue($this->voice('open')['done'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private function venueMe(): array
    {
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/venue');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertIsArray($json['me'] ?? null);

        return $json['me'];
    }

    /**
     * @return array<mixed>
     */
    private function voice(string $action): array
    {
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge/voice', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['action' => $action], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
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
