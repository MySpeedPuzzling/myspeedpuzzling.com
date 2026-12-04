<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamsOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The teams page reads the league once (LeagueReader::organiserView(), its identity reused - never read again) and adds
 * a flat number of statements, whatever the league's size: links, the people of the organiser's events, the overrides.
 */
final class LeagueTeamsPageBudgetTest extends KernelTestCase
{
    public function testTheTeamsPageStatementBudget(): void
    {
        $reader = self::getContainer()->get(LeagueReader::class);
        $overview = self::getContainer()->get(LeagueTeamsOverview::class);
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');

        // Reader: structure, identity, permissions (2), entries; the overview: GetLeagueTeamLinks,
        // GetLeagueLinkParticipants, GetLeagueEntryOverrides - the masking reuses the cached permissions
        $debugData->reset();
        $page = $overview->of($reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE), PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotSame([], $page->storedLinks);
        self::assertSame(8, self::statements($debugData));
    }

    private static function statements(DebugDataHolder $debugData): int
    {
        $count = 0;

        foreach ($debugData->getData() as $queries) {
            $count += is_array($queries) ? count($queries) : 0;
        }

        return $count;
    }
}
