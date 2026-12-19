<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Lounge;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * A viewer's venue read costs the same whatever the number of lounge cameras (venue-parts.md §4 "As built: F2", 150
 * people on one day): the shared answer reads the camera rows once and keeps what the viewers' filters need (stopped
 * cameras, video ids), and the presence of the cameras' pages is asked once per round, never once per camera.
 */
final class LoungeVenueQueryCountTest extends WebTestCase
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
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
    }

    public function testAVenueReadCostsTheSameWithOneCameraAndWithTwenty(): void
    {
        // Her own camera is on (her `me.cameraViewers` is worked out too)
        $this->camera(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $this->camera(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        [$one, $presenceOfOne, $cameraReadsOfOne] = $this->costOfAVenueRead();
        self::assertLessThanOrEqual(20, $one, 'a venue read stays small');
        self::assertSame(1, $cameraReadsOfOne, 'the camera rows: one statement for the shared answer - stopped ids and video ids come with it');
        self::assertSame(1, $presenceOfOne, 'the cameras\' pages: one presence read (one round)');

        for ($index = 0; $index < 19; $index++) {
            $id = sprintf('018d0050-0000-0000-0000-0000000a%04d', $index);
            $this->connection->executeStatement(
                "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, :name, 'cz', :competition, 'imported')",
                ['id' => $id, 'name' => 'Guest ' . $index, 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP],
            );
            $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => $id, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
            $this->camera($id, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        }

        $answer = null;
        [$twenty, $presenceOfTwenty, $cameraReadsOfTwenty] = $this->costOfAVenueRead($answer);
        self::assertIsArray($answer);
        self::assertIsArray($answer['lounge'] ?? null);
        self::assertIsArray($answer['lounge']['cameras'] ?? null);
        self::assertCount(21, $answer['lounge']['cameras'], 'every camera is there - no test otherwise');
        self::assertSame($one, $twenty, 'twenty cameras cost no statement more than one');
        self::assertSame($presenceOfOne, $presenceOfTwenty, 'nor a presence read more - one per round, never one per camera');
        self::assertSame(1, $cameraReadsOfTwenty);

        // The next viewer of the day reads the shared answer: not one statement on the cameras (`me.camera`'s stopped ids,
        // the viewer's filters and `me.cameraViewers` all come from it)
        [, , $cameraReadsWarm] = $this->costOfAVenueRead(cold: false);
        self::assertSame(0, $cameraReadsWarm, 'a viewer of a warm day reads the camera rows again');
    }

    /**
     * The presence of the cameras' pages: one read per round, whatever the number of cameras
     */
    public function testThePagesOfManyCamerasAreAskedForOncePerRound(): void
    {
        $presence = new class implements OnlinePresence {
            public int $single = 0;
            public int $many = 0;

            public function beat(string $roundId, string $participantId, array $data, int $nowMs, bool $holdsEntry = true): void
            {
            }

            public function forRound(string $roundId): array
            {
                return [];
            }

            public function lastSeenOfDevices(string $roundId, string $participantId): array
            {
                $this->single++;

                return [];
            }

            public function lastSeenOfDevicesOfMany(string $roundId, array $participantIds): array
            {
                $this->many++;

                return ['alive' => ['device' => RoundClock::milliseconds(new \DateTimeImmutable('2026-10-14 12:00:00'))]];
            }
        };
        $clock = self::getContainer()->get(ClockInterface::class);
        $voices = new LiveVideoVoices(self::getContainer()->get(LiveVideoVoiceRepository::class), $presence, $clock);
        $long = new \DateTimeImmutable('2026-10-14 11:00:00');
        $holders = [];

        for ($index = 0; $index < 20; $index++) {
            $holders[] = ['round' => $index < 15 ? 'round-a' : 'round-b', 'key' => 'gone-' . $index, 'since' => $long];
        }

        $holders[] = ['round' => 'round-a', 'key' => 'alive', 'since' => $long];
        $holders[] = ['round' => null, 'key' => null, 'since' => $long];
        $gone = $voices->pagesAreGone($holders, RoundClock::milliseconds($clock->now()));

        self::assertSame(2, $presence->many, 'one read per round');
        self::assertSame(0, $presence->single);
        self::assertSame(array_fill(0, 20, true), array_slice($gone, 0, 20));
        self::assertFalse($gone[20], 'its page beats');
        self::assertFalse($gone[21], 'no presence: never gone');
    }

    private function camera(string $participantId, string $roundId): void
    {
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get($roundId);
        // Shown a minute ago: its page's presence is asked (LiveVideoVoices::GONE_AFTER_MS)
        $this->connection->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_round_id, presence_key)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, '2026-10-14 11:59:00', :round, :participant)",
            [
                'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
                'scope' => LiveVideoScope::hall($round)->value,
                'participant' => $participantId,
                'identity' => 'p:' . $participantId,
                'round' => $roundId,
            ],
        );
        // Their pages beat a moment ago
        self::getContainer()->get(OnlinePresence::class)->beat($roundId, $participantId, ['deviceId' => 'device'], RoundClock::milliseconds(new \DateTimeImmutable('2026-10-14 12:00:00')));
    }

    /**
     * The statements, the presence reads and the statements on the camera rows of one venue read - with a cold shared
     * answer, or a warm one (another viewer of the same day a moment later)
     *
     * @param-out mixed $answer
     * @return array{int, int, int}
     */
    private function costOfAVenueRead(mixed &$answer = null, bool $cold = true): array
    {
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        if ($cold) {
            // Everything cached is computed again: the shared answer
            self::getContainer()->get(LoungeVenue::class)->forget(LiveVideoScope::hall($round)->value);
        }

        // The directory and the light access are computed again either way
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);
        $presence->deviceReads = 0;

        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/venue');
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $queries = $holder->getData()['default'] ?? [];
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);

        $cameraReads = 0;

        foreach ($queries as $query) {
            if (is_string($query['sql'] ?? null) && str_contains($query['sql'], 'online_lounge_camera')) {
                $cameraReads++;
            }
        }

        return [count($queries), $presence->deviceReads, $cameraReads];
    }
}
