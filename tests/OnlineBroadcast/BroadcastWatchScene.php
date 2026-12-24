<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineBroadcast;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * "Watch the broadcast" for the tests and canaries (venue-parts.md §3 "As built: B"): the Online Test Cup's day of
 * StageWatchScene with spectators NOT allowed, the event's Broadcast on and the organiser's YouTube link - the public
 * page and its state are open for anybody (a draft: for its editors).
 */
final class BroadcastWatchScene
{
    public const string COMPETITION = StageWatchScene::COMPETITION;
    public const string DAY = StageWatchScene::DAY;
    public const string VIDEO = 'dQw4w9WgXcQ';
    public const string LINK = 'https://www.youtube.com/watch?v=' . self::VIDEO;
    public const string PAGE = '/en/online-competitions/' . self::COMPETITION . '/broadcast/watch';
    public const string STATE = self::PAGE . '/state';
    public const string YOUTUBE = '/en/online-competitions/' . self::COMPETITION . '/broadcast/youtube';

    public static function open(ContainerInterface $container, string $host, bool $publish = true, null|string $link = self::LINK): void
    {
        StageWatchScene::open($container, $host, $publish, allowed: false);
        self::stream($container, true, $link);
    }

    /** The event's Broadcast switch and its YouTube link, as the director's card stores them */
    public static function stream(ContainerInterface $container, bool $broadcast, null|string $link): void
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $connection = $container->get(Connection::class);
        $connection->executeStatement(
            'UPDATE online_stage_settings SET broadcast_enabled = :broadcast, youtube_url = :link WHERE competition_id = :competition',
            ['broadcast' => $broadcast ? 'true' : 'false', 'link' => $link, 'competition' => self::COMPETITION],
        );
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $container->get(EntityManagerInterface::class)->clear();
        OnlineStageScene::forget($container);
    }
}
