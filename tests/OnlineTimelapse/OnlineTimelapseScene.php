<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineTimelapse;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A time-lapse video of the Online Test Cup (OnlineRoundsFixture): Olivia Online's (PARTICIPANT_CONNECTED, the proven
 * link of PLAYER_REGULAR), ready in the own bucket. By default the event is published (the fixture's is a draft), the
 * round's results are published and the owner lets others watch it - every rule of "Watching" (venue.md §5) can then
 * be turned off one at a time. Used by OnlineTimelapseWatchTest and the Draft / Blocklist / PrivateProfile canaries.
 */
final class OnlineTimelapseScene
{
    // Each video its own run (one video per entry and run)
    private static int $runs = 0;

    public const string RESULTS_PAGE = '/en/events/online-test-cup/results/online-round';
    public const string OWNER_NAME = 'Olivia Online';
    public const string CLAIM_TOKEN = '0123456789abcdef';

    /**
     * The time-lapse offered: ONLINE_TIMELAPSE on and the own bucket configured in full (OnlineTimelapseSettings)
     *
     * @return array<string, string>
     */
    public static function env(): array
    {
        return [
            'ONLINE_TIMELAPSE' => '1',
            'ONLINE_MEDIA_PRIMARY_ENDPOINT' => 'https://0123abcd.eu.r2.cloudflarestorage.com',
            'ONLINE_MEDIA_PRIMARY_BUCKET' => 'venue-media',
            'ONLINE_MEDIA_PRIMARY_ACCESS_KEY' => 'r2-key',
            'ONLINE_MEDIA_PRIMARY_SECRET_KEY' => 'r2-secret',
        ];
    }

    public static function watchPage(string $videoId): string
    {
        return '/en/time-lapse/' . $videoId;
    }

    /**
     * @return string the video's id (= its media id)
     */
    public static function seed(ContainerInterface $container, bool $shared = true, bool $published = true, bool $draft = false, int $daysAgo = 0): string
    {
        // The tests' container (self::getContainer()) hands out private services
        $database = $container->get(Connection::class); // @phpstan-ignore symfonyContainer.privateService
        $videoId = Uuid::uuid7()->toString();
        $run = TestClock::now()->modify('-1 day')->getTimestamp() * 1000 + 60_000 * ++self::$runs;
        $key = sprintf('online/%s/%s/%s/%s-%s.mp4', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $videoId, self::CLAIM_TOKEN);
        $madeAt = "(" . TestClock::SQL_NOW . " - INTERVAL '{$daysAgo} days')";

        $database->executeStatement('UPDATE competition SET is_draft = :draft WHERE id = :id', ['draft' => $draft ? 'true' : 'false', 'id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . ($published ? TestClock::SQL_NOW : 'NULL') . ' WHERE id = :id',
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $database->executeStatement(
            "INSERT INTO online_entry_media (id, online_entry_id, kind, taken_ms, store, object_key, content_type, declared_bytes, created_at, run_started_at_ms, uploaded_at_ms, verified_bytes)
             VALUES (:id, :entry, 'timelapse_video', :run, :store, :key, 'video/mp4', 5, {$madeAt}, :run, :run, 5)",
            ['id' => $videoId, 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run, 'store' => OnlineMediaStore::Dedicated->value, 'key' => $key],
        );
        $database->executeStatement(
            "INSERT INTO online_timelapse_video (id, online_entry_id, run_started_at_ms, status, attempts, claimed_at, claim_token, finished_at, media_id, frames, duration_ms, shared_at)
             VALUES (:id, :entry, :run, 'ready', 1, {$madeAt}, :token, {$madeAt}, :id, 40, 4334, " . ($shared ? TestClock::SQL_NOW : 'NULL') . ')',
            ['id' => $videoId, 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'run' => $run, 'token' => self::CLAIM_TOKEN],
        );

        $container->get(FakeOnlineMediaStorage::class)->putContent(OnlineMediaStore::Dedicated, $key, 'VIDEO', 'video/mp4');

        return $videoId;
    }
}
