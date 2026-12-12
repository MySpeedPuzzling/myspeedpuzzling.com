<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\DataFixtures;

use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\SearchQueryLog;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\SearchSurface;

/**
 * A few logged searches (docs/features/search-query-log.md) - the `searches` AI export reads them. No player name in
 * them: the export canary checks the fixture players' names never leave.
 */
final class SearchQueryLogFixture extends Fixture
{
    public const string SEARCH_01 = '019b0000-5e00-7000-8000-000000000001';
    public const string SEARCH_02 = '019b0000-5e00-7000-8000-000000000002';
    public const string SEARCH_03 = '019b0000-5e00-7000-8000-000000000003';

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $now = $this->clock->now();

        $manager->persist(new SearchQueryLog(Uuid::fromString(self::SEARCH_01), $now->modify('-3 days'), 'wasgij christmas', 'en', SearchSurface::SiteSearch, 4, false, Platform::Web));
        $manager->persist(new SearchQueryLog(Uuid::fromString(self::SEARCH_02), $now->modify('-2 days'), 'kočka v okně', 'cs', SearchSurface::PuzzleSearch, 0, true, Platform::Ios));
        $manager->persist(new SearchQueryLog(Uuid::fromString(self::SEARCH_03), $now->modify('-1 day'), 'ravensburger 1000', 'de', SearchSurface::SiteSearch, 12, true, Platform::Android));
        $manager->flush();
    }
}
