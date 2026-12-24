<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzle;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * For a test: an OnlineAccessLight whose own entries (a round's hashes, the links found known or unknown) live in a cache
 * of the test's own - in memory, on the container's frozen clock, so nothing it keeps expires while a test runs.
 *
 * The test environment's `cache.app` is on disk (config/packages/test/cache.php), and the filesystem adapter counts
 * expiry in whole seconds of the real time: a round's hashes, kept ROUND_HASH_TTL_SECONDS (2), are stored for 1 s when
 * their statements took over 0.1 s after `expiresAfter()`, and then end at the next full second - a moment later, now
 * and then. A test that read them right after storing them found nothing (CI, 2026-12-24), and a heartbeat that should
 * cost no statement read the round again. The link lookups stay in the container's SharedAnswers (60 s, on disk).
 */
trait OnlineAccessLightOnItsOwnCache
{
    private static function lightCache(ContainerInterface $container): ArrayAdapter
    {
        return new ArrayAdapter(clock: $container->get(ClockInterface::class));
    }

    private static function lightOn(ContainerInterface $container, ArrayAdapter $cache): OnlineAccessLight
    {
        return new OnlineAccessLight(
            $cache,
            $container->get(SharedAnswers::class),
            $container->get(EntityManagerInterface::class),
            $container->get(OnlineAccess::class),
            $container->get(OnlineEntryRepository::class),
            $container->get(CompetitionRoundRepository::class),
            $container->get(OnlineRoundRepository::class),
            $container->get(ClockInterface::class),
            $container->get(OnlineRoundPuzzle::class),
            $container->get(OnlineStageSettingsRepository::class),
        );
    }
}
