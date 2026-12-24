<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineStage;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * "Watch the stage" for the tests and canaries (venue-parts.md §3 "As built: S"): the Online Test Cup's Stage of
 * 2026-10-14 (OnlineStageScene: a host on air), its round with live video and the event's "Allow spectators" on - the
 * public page, its state, people and token are open for anybody (a draft: for its editors).
 */
final class StageWatchScene
{
    use LiveVideoTesting;

    public const string COMPETITION = OnlineStageScene::COMPETITION;
    public const string DAY = 'hall:' . self::COMPETITION . ':2026-10-14';
    public const string STAGE_ROOM = 'stage:' . self::COMPETITION . ':2026-10-14';
    public const string PAGE = '/en/online-competitions/' . self::COMPETITION . '/stage/watch';
    public const string STATE = self::PAGE . '/state';
    public const string PEOPLE = self::PAGE . '/people';
    public const string TOKEN = self::PAGE . '/token';
    // The host's video number of the day's hall - the same in the public stage meeting (LiveVideoKeys::stageHost())
    public const string HOST_VIDEO = 'h:a1b2c3d4e5f60718';

    /**
     * The Stage with `$host` on air (their hall video number HOST_VIDEO), live video on, spectators allowed (`$allowed`) -
     * a published event unless `$publish` is false
     */
    public static function open(ContainerInterface $container, string $host, bool $publish = true, bool $allowed = true): void
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $connection = $container->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO live_video_host (id, competition_id, player_id, public_id, created_at) VALUES (:id, :competition, :player, :public, :at)',
            ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION, 'player' => $host, 'public' => substr(self::HOST_VIDEO, 2), 'at' => TestClock::now()->format('Y-m-d H:i:s')],
        );
        OnlineStageScene::seed($container, $host, $publish);
        self::turnRoundVideoOn($connection);
        self::allow($container, $allowed);
    }

    /** The event's "Allow spectators", as the Online timing card stores it */
    public static function allow(ContainerInterface $container, bool $allowed): void
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $connection = $container->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO online_stage_settings (id, competition_id, spectators_allowed, broadcast_enabled, stage_screen_share, changed_at)
             VALUES (:id, :competition, :allowed, false, false, :at)
             ON CONFLICT (competition_id) DO UPDATE SET spectators_allowed = EXCLUDED.spectators_allowed',
            ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION, 'allowed' => $allowed ? 'true' : 'false', 'at' => TestClock::now()->format('Y-m-d H:i:s')],
        );
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $container->get(EntityManagerInterface::class)->clear();
        OnlineStageScene::forget($container);
    }

    /** The day's public stage meeting, as the first publisher's key makes it */
    public static function openTheMeeting(Connection $connection): void
    {
        $connection->insert('live_video_room', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => self::COMPETITION,
            'scope' => self::STAGE_ROOM,
            'kind' => 'stage',
            'provider_meeting_id' => 'stage-meeting',
            'provider_app_id' => 'test-app',
            'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
        ]);
    }
}
