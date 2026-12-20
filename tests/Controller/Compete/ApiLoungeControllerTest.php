<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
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
        // Cached for 2 s outside the database: the board of the test before, with Olivia finished on it
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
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
     * One rule for the person's own Microphone and a host's Let speak (LiveVideoKeys::hallIdentityOf()): the round of
     * their personal link that day decides - here the 11:30 round (their next), not the later one they are entered in
     * too, whichever of the two films with video
     */
    public function testOwnMicrophoneAndLetSpeakDecideByTheRoundOfTheLink(): void
    {
        $later = '018d0050-0000-0000-0000-0000000009a1';
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Encore', 30, starts_at + INTERVAL '2 hours', 'encore', category FROM competition_round WHERE id = :round",
            ['id' => $later, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, " . TestClock::SQL_NOW . ", 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $later],
        );
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => $later]);
        $host = function (): string {
            $this->browser->request('POST', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation/act', [
                '_token' => 'csrf-token',
                'act' => 'let_speak',
                'day' => $this->scope(),
                'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            ], server: ['HTTP_ACCEPT' => 'application/json']);
            $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
            self::assertIsArray($answer);

            return $this->browser->getResponse()->getStatusCode() . ' ' . (is_string($answer['level'] ?? null) ? $answer['level'] : '');
        };
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation');
        self::assertResponseIsSuccessful();

        // The link's round (no video) decides, not the later one with video: neither may open a voice
        self::assertFalse($this->venueMe()['video'] ?? null);
        self::assertSame('not_in_room', $this->voice('open')['refused'] ?? null);
        self::assertSame('422 warning', $host());
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM live_video_voice'));

        // The other way round: video in the link's round only - both may
        $this->connection->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = (round_id = :round)", ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertSame('200 success', $host(), 'a host lets them speak');
        self::assertSame(['p:' . OnlineRoundsFixture::PARTICIPANT_CONNECTED], $this->connection->fetchFirstColumn('SELECT custom_participant_id FROM live_video_voice'));
        self::assertSame(
            [OnlineRoundsFixture::ROUND_ONLINE_SOLO],
            $this->connection->fetchFirstColumn('SELECT presence_round_id FROM live_video_voice'),
            'their heartbeat is the link\'s round',
        );
        $this->connection->executeStatement('DELETE FROM live_video_voice');
        self::assertTrue($this->voice('open')['done'] ?? null, 'and they themselves');
    }

    private function scope(): string
    {
        return LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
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
