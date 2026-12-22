<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\League\LeaguePart;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekRankingRow;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A league shown in parts (docs/features/leagues/side-tables.md) on LeagueFixture's pairs league: venue A's nights are
 * North's, venue B's South's; each side ranked on its own and everybody together with points of their own.
 */
final class LeagueReaderPartsTest extends KernelTestCase
{
    private const string POINTS = '{"key": "own_points", "params": {"name": "All towns", "table": [100, 90, 80, 70, 60, 50]}}';

    public function testALeagueThatSetsNothingIsOneWhole(): void
    {
        $reader = self::getContainer()->get(LeagueReader::class);
        $view = $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);

        self::assertSame([], $view->parts);
        self::assertNull($view->part);
        // A key in the address of such a league changes nothing
        self::assertEquals($view, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'north', week: 1));
    }

    public function testEverySideIsRankedOnItsOwn(): void
    {
        self::sidesByVenue(self::getContainer()->get(Connection::class));
        $reader = self::getContainer()->get(LeagueReader::class);
        $whole = $reader->organiserView(LeagueFixture::LEAGUE_PAIRS, null);
        $north = $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'north');
        $south = $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'south');

        self::assertSame(['everybody', 'north', 'south'], array_map(static fn (LeaguePart $part): string => $part->key, $north->parts));
        self::assertSame(['All towns', 'North', 'South'], array_map(static fn (LeaguePart $part): null|string => $part->name, $north->parts));
        self::assertSame('North', $north->part?->name);

        // Both sides have the league's divisions, each with a first place of its own; nobody of the other side
        self::assertCount(2, $north->result->tables);
        self::assertCount(2, $south->result->tables);
        $northTeams = self::rankedIn($north->result->tables[0]);
        $southTeams = self::rankedIn($south->result->tables[0]);
        self::assertContains(LeagueFixture::ENTRANT_CORNER_CREW, $northTeams);
        self::assertNotSame([], $southTeams);
        self::assertSame([], array_intersect($northTeams, $southTeams));
        self::assertSame(1, $north->result->tables[0]->rows[0]->rank);
        self::assertSame(1, $south->result->tables[0]->rows[0]->rank);
        self::assertSame([], $north->result->groupTables, 'one side has nobody to compete with as a side');

        // The whole league ranks both sides' teams in one field - what the organiser's other pages read is unchanged
        self::assertNull($whole->part);
        $together = self::rankedIn($whole->result->tables[0]);
        self::assertSame([], array_diff([...$northTeams, ...$southTeams], $together));
    }

    public function testEverybodyIsRankedTogetherWithPointsOfTheirOwn(): void
    {
        self::sidesByVenue(self::getContainer()->get(Connection::class));
        $view = self::getContainer()->get(LeagueReader::class)->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, week: 1);

        // Nothing asked for = the first part
        self::assertSame('everybody', $view->part?->key);
        self::assertCount(1, $view->result->tables);
        $table = $view->result->tables[0];
        self::assertNull($table->divisionId);
        // Teams of both sides and both divisions in one table
        $ranked = self::rankedIn($table);
        self::assertContains(LeagueFixture::ENTRANT_CORNER_CREW, $ranked);
        self::assertContains(LeagueFixture::ENTRANT_BLUE_BORDER, $ranked);
        self::assertContains(LeagueFixture::ENTRANT_TEA_AND_TILES, $ranked);

        // Week 1 by place among everybody, worth the table's own points
        $week = $view->weekRanking;
        self::assertNotNull($week);
        self::assertSame(LeagueFixture::week(1), $week->weekId);
        self::assertSame(1, $week->rows[0]->rank);
        self::assertSame(100, $week->rows[0]->value);

        foreach ($week->rows as $row) {
            self::assertSame([100, 90, 80, 70, 60, 50][$row->rank - 1] ?? 0, $row->value);
        }

        $seconds = array_filter(array_map(static fn (LeagueWeekRankingRow $row): null|int => $row->result?->seconds, $week->rows));
        $sorted = $seconds;
        sort($sorted);
        self::assertSame($sorted, array_values($seconds));
        self::assertGreaterThan(2, count($week->rows));

        // Every team stands with its side, and the sides are compared by this table
        self::assertSame(LeagueFixture::LEAGUE_GROUP_NORTH, $view->teams[LeagueFixture::ENTRANT_CORNER_CREW]->groupId);
        self::assertCount(1, $view->result->groupTables);
    }

    public function testATeamWithoutASideStandsWhereItPlayed(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $connection->executeStatement('UPDATE league_entrant SET group_id = NULL');
        $reader = self::getContainer()->get(LeagueReader::class);

        self::assertSame(LeagueFixture::LEAGUE_GROUP_NORTH, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true)->teams[LeagueFixture::ENTRANT_CORNER_CREW]->groupId);
        self::assertArrayHasKey(LeagueFixture::ENTRANT_CORNER_CREW, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'north')->teams);
        self::assertArrayNotHasKey(LeagueFixture::ENTRANT_CORNER_CREW, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'south')->teams);
    }

    public function testOneSideDoesNotWaitForTheOther(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $connection->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :round', ['round' => LeagueFixture::round('b', 'competitive', 4)]);
        $reader = self::getContainer()->get(LeagueReader::class);
        $week = LeagueFixture::week(4);

        self::assertContains($week, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'north')->result->tables[0]->countedWeekIds);
        self::assertNotContains($week, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'south')->result->tables[0]->countedWeekIds);
        // Everybody's date counts once every town is in
        self::assertNotContains($week, $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'everybody')->result->tables[0]->countedWeekIds);
    }

    public function testTheOrganiserIsToldOfANightWithoutASide(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $connection->executeStatement('UPDATE league_week_round SET league_group_id = NULL WHERE round_id = :round', ['round' => LeagueFixture::round('b', 'relaxed', 1)]);

        $view = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS, null);
        $warnings = array_values(array_filter($view->result->warnings, static fn (LeagueWarning $warning): bool => $warning->kind === LeagueWarningKind::NightWithoutSide));

        self::assertCount(1, $warnings);
        self::assertSame(LeagueFixture::round('b', 'relaxed', 1), $warnings[0]->roundId);
    }

    public function testAPartCostsNoStatementMore(): void
    {
        self::sidesByVenue(self::getContainer()->get(Connection::class));
        $reader = self::getContainer()->get(LeagueReader::class);
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');

        foreach (['everybody', 'north'] as $part) {
            $debugData->reset();
            $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: $part, week: 1);
            $statements = 0;

            foreach ($debugData->getData() as $queries) {
                $statements += is_array($queries) ? count($queries) : 0;
            }

            self::assertSame(3, $statements);
        }
    }

    /**
     * Venue A's nights are North's and venue B's South's, every side with tables of its own, everybody with own points.
     */
    public static function sidesByVenue(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
UPDATE league_week_round lwr
SET league_group_id = CASE WHEN r.competition_id = :venueA THEN CAST(:north AS uuid) ELSE CAST(:south AS uuid) END
FROM competition_round r, league_week w
WHERE r.id = lwr.round_id AND w.id = lwr.week_id AND w.league_id = :league
SQL, ['venueA' => LeagueFixture::VENUE_A, 'north' => LeagueFixture::LEAGUE_GROUP_NORTH, 'south' => LeagueFixture::LEAGUE_GROUP_SOUTH, 'league' => LeagueFixture::LEAGUE_PAIRS]);
        $connection->executeStatement(
            "UPDATE league SET rules = rules || jsonb_build_object('sideTables', 'own', 'everybody', CAST(:everybody AS jsonb)) WHERE id = :league",
            ['everybody' => self::POINTS, 'league' => LeagueFixture::LEAGUE_PAIRS],
        );
    }

    /**
     * @return list<string>
     */
    private static function rankedIn(LeagueTable $table): array
    {
        $ranked = [];

        foreach ($table->rows as $row) {
            if ($row->rank !== null) {
                $ranked[] = $row->entrantId;
            }
        }

        return $ranked;
    }
}
