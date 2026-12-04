<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The contract the lanes build on (docs/features/leagues/README.md "Contract") and the fixtures behind it: the reader
 * serves a league with its structure and one table per division; the live hook is callable.
 */
final class LeagueContractTest extends KernelTestCase
{
    public function testTheOrganiserViewHoldsTheStructureAndATablePerDivision(): void
    {
        self::bootKernel();
        $view = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS);

        self::assertSame(LeagueFixture::LEAGUE_PAIRS_NAME, $view->name);
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_SLUG, $view->slug);
        self::assertSame(RoundCategory::Duo, $view->category);
        self::assertSame(LeagueFixture::SERIES_BROOKFIELD, $view->seriesId);
        self::assertNull($view->organizationId);
        self::assertTrue($view->published);
        self::assertSame(4, $view->rules->countBest);
        self::assertSame([LeagueFixture::week(1), LeagueFixture::week(2), LeagueFixture::week(3), LeagueFixture::week(4), LeagueFixture::week(5)], array_map(static fn ($week): string => $week->id, $view->weeks));
        self::assertSame([LeagueFixture::DIVISION_COMPETITIVE_NAME, LeagueFixture::DIVISION_RELAXED_NAME], array_map(static fn ($division): string => $division->name, $view->divisions));
        self::assertSame([LeagueFixture::LEAGUE_GROUP_NORTH_NAME, LeagueFixture::LEAGUE_GROUP_SOUTH_NAME], array_map(static fn ($group): string => $group->name, $view->groups));
        self::assertCount(6, $view->entrants);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $view->entrants[LeagueFixture::ENTRANT_CORNER_CREW]->divisionId);
        self::assertSame(
            [LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, LeagueFixture::LEAGUE_DIVISION_RELAXED],
            array_map(static fn (LeagueTable $table): null|string => $table->divisionId, $view->result->tables),
        );
        self::assertSame(5, $view->result->tables[0]->weeksCounting);

        // A league without divisions has one table
        $riverbend = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_RIVERBEND);
        self::assertCount(1, $riverbend->result->tables);
        self::assertNull($riverbend->result->tables[0]->divisionId);

        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
    }

    public function testAnUnpublishedLeagueHasNoPublicView(): void
    {
        self::bootKernel();
        $reader = self::getContainer()->get(LeagueReader::class);

        self::assertSame(LeagueFixture::LEAGUE_PAIRS, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true)->leagueId);

        $this->expectException(LeagueNotFound::class);
        $reader->publicView(LeagueFixture::LEAGUE_RIVERBEND, null);
    }

    public function testTheFixturesShapes(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $count = static fn (string $sql): int => (int) $connection->fetchOne($sql);

        self::assertSame(3, $count('SELECT COUNT(*) FROM league'));
        self::assertSame(21, $count('SELECT COUNT(*) FROM league_week_round'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM league_week_round WHERE make_up'));
        self::assertSame(6, $count('SELECT COUNT(*) FROM league_entrant'));
        self::assertSame(9, $count('SELECT COUNT(*) FROM league_entrant_link'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM league_entrant_link WHERE substitute'));
        self::assertSame(21, $count("SELECT COUNT(*) FROM competition_round WHERE category = 'duo' AND competition_id IN ('" . LeagueFixture::VENUE_A . "', '" . LeagueFixture::VENUE_B . "')"));
        self::assertSame(4, $count("SELECT COUNT(*) FROM competition_round WHERE results_published_at IS NULL AND competition_id IN ('" . LeagueFixture::VENUE_A . "', '" . LeagueFixture::VENUE_B . "')"), 'week 5 is recorded only');
    }
}
