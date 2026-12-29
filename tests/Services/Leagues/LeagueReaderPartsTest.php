<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\LeagueParts;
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

    /**
     * Points by the place in the whole round (moving-divisions.md Part 7) are the ones a table of everybody scored like the
     * league gives, whoever looks: the same places, the same weeks counted, the same teams waiting
     */
    public function testPointsOfTheWholeRoundAreThoseOfATableOfEverybody(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE league SET rules = rules || '{\"scoring\": {\"key\": \"points_table\", \"params\": {\"table\": [40, 36, 33, 30, 28, 26, 24, 22, 20], \"participationPoints\": 0}}, \"pointsFrom\": \"whole_round\", \"everybody\": {\"key\": \"league_scoring\", \"params\": {}}}' WHERE id = :league",
            ['league' => LeagueFixture::LEAGUE_PAIRS],
        );
        // Week 4: Relaxed at venue B is not published; week 5: nothing of Competitive at venue B is recorded yet
        $connection->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => LeagueFixture::round('b', 'relaxed', 4)]);
        $connection->executeStatement('UPDATE competition_participant_round SET result_entered_at = NULL WHERE round_id = :id', ['id' => LeagueFixture::round('b', 'competitive', 5)]);
        $connection->executeStatement('UPDATE competition_team SET result_entered_at = NULL WHERE round_id = :id', ['id' => LeagueFixture::round('b', 'competitive', 5)]);
        $reader = self::getContainer()->get(LeagueReader::class);
        $views = [
            3 => fn (string $part): LeagueView => $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: $part),
            5 => fn (string $part): LeagueView => $reader->organiserView(LeagueFixture::LEAGUE_PAIRS, null, part: $part),
        ];

        foreach ($views as $counted => $view) {
            $everybody = $view('everybody')->result->tables[0];
            $divisions = $view('divisions')->result->tables;
            self::assertCount(2, $divisions);
            self::assertSame($counted, $everybody->weeksCounted);
            $ofEverybody = [];

            foreach ($everybody->rows as $row) {
                $ofEverybody[$row->entrantId] = $row;
            }

            $rows = 0;

            foreach ($divisions as $table) {
                self::assertSame($everybody->countedWeekIds, $table->countedWeekIds, 'a week waits for every division');

                foreach ($table->rows as $row) {
                    $rows++;
                    $cells = static fn (LeagueRow $of): array => array_map(static fn (LeagueWeekCell $cell): array => [$cell->status, $cell->value], $of->cells);
                    self::assertSame($cells($ofEverybody[$row->entrantId]), $cells($row));
                    self::assertSame($ofEverybody[$row->entrantId]->total, $row->total);
                }
            }

            self::assertCount($rows, $ofEverybody);
        }

        // The night that is waited for is named once
        self::assertSame([LeagueFixture::round('b', 'competitive', 5)], array_column(array_filter($views[5]('divisions')->result->warnings, static fn (LeagueWarning $warning): bool => $warning->kind === LeagueWarningKind::WaitingForNight), 'roundId'));

        // Each side on its own: the whole round is that town's round - its first place gets the first points
        self::sidesByVenue($connection);

        foreach (['north', 'south'] as $side) {
            $values = [];

            foreach ($reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: $side)->result->tables as $table) {
                foreach ($table->rows as $row) {
                    $values[] = $row->cells[LeagueFixture::week(1)]->value;
                }
            }

            rsort($values);
            self::assertSame([40, 36, 33], array_slice($values, 0, 3), $side);
        }
    }

    public function testSidesThatAreNotComparedHaveNoTableAgainstEachOther(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $connection->executeStatement("UPDATE league SET rules = jsonb_set(rules, '{sides}', '{\"key\": \"none\"}') WHERE id = :league", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $view = self::getContainer()->get(LeagueReader::class)->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'everybody');

        self::assertSame([], $view->result->groupTables);
        self::assertSame(LeagueFixture::LEAGUE_GROUP_NORTH, $view->teams[LeagueFixture::ENTRANT_CORNER_CREW]->groupId, 'every team still says where it is from');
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

    public function testAWeekOnlyTheOtherSidePlaysIsNoWeekOfThisSidesSeason(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $connection->executeStatement(
            'DELETE FROM league_week_round lwr USING competition_round r WHERE r.id = lwr.round_id AND lwr.week_id = :week AND r.competition_id = :venueA',
            ['week' => LeagueFixture::week(2), 'venueA' => LeagueFixture::VENUE_A],
        );
        $reader = self::getContainer()->get(LeagueReader::class);

        self::assertNotContains(LeagueFixture::week(2), $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'north')->result->tables[0]->seasonWeekIds);
        self::assertContains(LeagueFixture::week(2), $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'south')->result->tables[0]->seasonWeekIds);
    }

    /**
     * A side's table is of who plays there: a guest from another side is ranked with the people it sat with, and its own
     * side's table does not get that night.
     */
    public function testATeamOfAnotherSideIsRankedWhereItPlayed(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $connection->executeStatement('UPDATE league_entrant SET group_id = :south WHERE id = :team', ['south' => LeagueFixture::LEAGUE_GROUP_SOUTH, 'team' => LeagueFixture::ENTRANT_CORNER_CREW]);
        $reader = self::getContainer()->get(LeagueReader::class);

        self::assertContains(LeagueFixture::ENTRANT_CORNER_CREW, self::rankedIn($reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'north')->result->tables[0]));
        self::assertNotContains(LeagueFixture::ENTRANT_CORNER_CREW, self::rankedIn($reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, part: 'south')->result->tables[0]));
    }

    public function testADateLeavesOutANightWithASubstituteThatDoesNotCount(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        $reader = self::getContainer()->get(LeagueReader::class);
        $before = $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, week: 1)->weekRanking;
        self::assertNotNull($before);
        $winner = $before->rows[0]->entrantId;
        $connection->executeStatement(
            "UPDATE league SET rules = jsonb_set(rules, '{count}', '{\"key\": \"best_n\", \"params\": {\"n\": 4, \"substituteNights\": \"not_counted\"}}') WHERE id = :league",
            ['league' => LeagueFixture::LEAGUE_PAIRS],
        );
        self::assertSame(1, $connection->executeStatement(
            "UPDATE competition_team SET result_line_up = 'substitute' WHERE id IN (SELECT pr.team_id FROM competition_participant_round pr JOIN league_entrant_link k ON k.participant_id = pr.participant_id JOIN league_week_round lwr ON lwr.round_id = pr.round_id WHERE k.entrant_id = :winner AND lwr.week_id = :week)",
            ['winner' => $winner, 'week' => LeagueFixture::week(1)],
        ));

        $after = $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, week: 1)->weekRanking;
        self::assertNotNull($after);
        self::assertNotContains($winner, array_map(static fn (LeagueWeekRankingRow $row): string => $row->entrantId, $after->rows));
        self::assertSame($before->rows[1]->entrantId, $after->rows[0]->entrantId);
        self::assertSame([1, 100], [$after->rows[0]->rank, $after->rows[0]->value], 'the next one is first, with the first place\'s points');
    }

    public function testWithDifferentPuzzlesAPlaceIsTheOneThePointsAreFor(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::sidesByVenue($connection);
        self::puzzleOfVenue($connection, LeagueFixture::VENUE_A, PuzzleFixture::PUZZLE_500_01, 1);
        self::puzzleOfVenue($connection, LeagueFixture::VENUE_B, PuzzleFixture::PUZZLE_500_02, 1);
        $week = self::getContainer()->get(LeagueReader::class)->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true, week: 1)->weekRanking;

        self::assertNotNull($week);
        self::assertTrue($week->placedByPuzzle);
        self::assertCount(2, array_filter($week->rows, static fn (LeagueWeekRankingRow $row): bool => $row->rank === 1), 'a first place for each puzzle');

        foreach ($week->rows as $row) {
            self::assertSame([100, 90, 80, 70, 60, 50][$row->rank - 1] ?? 0, $row->value);
        }
    }

    public function testSidesTogetherAreTheDivisionsOrTheLeaguesOneTable(): void
    {
        $rules = LeagueRules::fromArray(['v' => 1, 'everybody' => ['key' => 'own_points', 'params' => ['table' => [3, 2, 1]]]]);
        $resolved = self::getContainer()->get(LeagueRulesResolver::class)->resolve($rules, []);
        $sides = [['id' => LeagueFixture::LEAGUE_GROUP_NORTH, 'name' => 'League'], ['id' => LeagueFixture::LEAGUE_GROUP_SOUTH, 'name' => 'South']];
        $keys = static fn (LeagueRules $rules, int $divisions): array => array_map(static fn (LeaguePart $part): string => $part->key, LeagueParts::of($rules, $resolved, $sides, $divisions));

        self::assertEqualsCanonicalizing(['everybody', 'divisions'], $keys($rules, 2));
        self::assertEqualsCanonicalizing(['everybody', 'league'], $keys($rules, 0));
        self::assertEqualsCanonicalizing(['everybody', 'league-1', 'south'], $keys($rules->withSideTables(LeagueSideTables::Own), 2), 'a side never takes a key of ours');
    }

    /**
     * Venue A's nights are North's and venue B's South's, every side with tables of its own, everybody with own points.
     */
    public static function sidesByVenue(Connection $connection): void
    {
        foreach (self::sidesByVenueStatements() as $statement) {
            $connection->executeStatement($statement);
        }
    }

    /**
     * @return list<string>
     */
    public static function sidesByVenueStatements(): array
    {
        return [
            sprintf(
                "UPDATE league_week_round lwr SET league_group_id = CASE WHEN r.competition_id = '%s' THEN CAST('%s' AS uuid) ELSE CAST('%s' AS uuid) END FROM competition_round r, league_week w WHERE r.id = lwr.round_id AND w.id = lwr.week_id AND w.league_id = '%s'",
                LeagueFixture::VENUE_A,
                LeagueFixture::LEAGUE_GROUP_NORTH,
                LeagueFixture::LEAGUE_GROUP_SOUTH,
                LeagueFixture::LEAGUE_PAIRS,
            ),
            sprintf("UPDATE league SET rules = rules || jsonb_build_object('sideTables', 'own', 'everybody', CAST('%s' AS jsonb)) WHERE id = '%s'", self::POINTS, LeagueFixture::LEAGUE_PAIRS),
        ];
    }

    /**
     * The one puzzle of a venue's league nights (of one week, or of all), open to everybody.
     */
    public static function puzzleOfVenue(Connection $connection, string $venue, string $puzzleId, null|int $week = null): void
    {
        $connection->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) SELECT gen_uuid_v7(), n.round_id, :puzzle, false FROM (SELECT DISTINCT lwr.round_id FROM league_week_round lwr JOIN league_week w ON w.id = lwr.week_id JOIN competition_round r ON r.id = lwr.round_id WHERE w.league_id = :league AND r.competition_id = :venue AND w.position = COALESCE(CAST(:week AS int), w.position)) n',
            ['week' => $week, 'puzzle' => $puzzleId, 'league' => LeagueFixture::LEAGUE_PAIRS, 'venue' => $venue],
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
