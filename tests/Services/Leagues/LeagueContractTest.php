<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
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
        $view = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame(LeagueFixture::LEAGUE_PAIRS_NAME, $view->name);
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_SLUG, $view->slug);
        self::assertSame(RoundCategory::Duo, $view->category);
        self::assertEquals(new LeagueHome(LeagueHome::SERIES, LeagueFixture::SERIES_BROOKFIELD, LeagueFixture::SERIES_BROOKFIELD_NAME, LeagueFixture::SERIES_BROOKFIELD_SLUG), $view->home);
        self::assertTrue($view->published);
        self::assertSame(4, $view->rules->count->params['n']);
        self::assertSame([LeagueFixture::week(1), LeagueFixture::week(2), LeagueFixture::week(3), LeagueFixture::week(4), LeagueFixture::week(5)], array_map(static fn ($week): string => $week->id, $view->weeks));
        // Week 3: both venues' rounds of both divisions + the make-up, by start
        self::assertCount(5, $view->weeks[2]->rounds);
        self::assertSame([false, false, false, false, true], array_map(static fn ($round): bool => $round->makeUp, $view->weeks[2]->rounds));
        self::assertSame(LeagueFixture::VENUE_A_NAME, $view->weeks[2]->rounds[0]->competitionName);
        self::assertFalse($view->weeks[2]->rounds[0]->outsideHome);
        self::assertTrue($view->weeks[2]->rounds[0]->published);
        self::assertTrue($view->weeks[2]->rounds[0]->readAsOrganiser, 'the series organiser edits its events');
        self::assertFalse($view->weeks[4]->rounds[0]->published, 'week 5 is recorded only');
        self::assertSame([LeagueFixture::DIVISION_COMPETITIVE_NAME, LeagueFixture::DIVISION_RELAXED_NAME], array_map(static fn ($division): string => $division->name, $view->divisions));
        self::assertSame([LeagueFixture::LEAGUE_GROUP_NORTH_NAME, LeagueFixture::LEAGUE_GROUP_SOUTH_NAME], array_map(static fn ($group): string => $group->name, $view->groups));
        self::assertCount(9, $view->teams);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $view->teams[LeagueFixture::ENTRANT_CORNER_CREW]->divisionId);
        self::assertTrue($view->teams[LeagueFixture::ENTRANT_PAPER_MOONS]->removed);
        self::assertSame([LeagueFixture::ENTRANT_PAPER_MOONS], $view->removedTeams);
        self::assertSame(['t-2003', 't-2004'], $view->tickets[LeagueFixture::ENTRANT_LAZY_EDGES]);
        // The fixture's two organiser notes (CORE): Lazy Edges played twice in week 5, Blue Border's week-4 pair is a conflict
        self::assertSame(
            [[LeagueWarningKind::PlayedTwice, LeagueFixture::week(5), LeagueFixture::ENTRANT_LAZY_EDGES], [LeagueWarningKind::Conflict, LeagueFixture::week(4), null]],
            array_map(static fn ($warning): array => [$warning->kind, $warning->weekId, $warning->entrantId], $view->result->warnings),
        );
        self::assertSame(
            [LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, LeagueFixture::LEAGUE_DIVISION_RELAXED],
            array_map(static fn (LeagueTable $table): null|string => $table->divisionId, $view->result->tables),
        );
        self::assertSame(5, $view->result->tables[0]->weeksCounting);
        self::assertSame(LeagueValueFormat::Seconds, $view->result->tables[0]->format);

        // A league without divisions has one table
        $riverbend = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_RIVERBEND, null);
        self::assertCount(1, $riverbend->result->tables);
        self::assertNull($riverbend->result->tables[0]->divisionId);

        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
    }

    public function testARoundIsReadAsOrganiserOnlyByWhoEditsItsEvent(): void
    {
        self::bootKernel();
        $reader = self::getContainer()->get(LeagueReader::class);
        $readAsOrganiser = static fn (LeagueView $view): array => array_values(array_unique(array_merge(...array_map(
            static fn ($week): array => array_map(static fn ($round): bool => $round->readAsOrganiser, $week->rounds),
            $view->weeks,
        ))));

        // Another series team member without the events' edit rights (plan §3.4): every round read as public
        self::assertSame([false], $readAsOrganiser($reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_REGULAR)));
        // The internal API and admins are trusted
        self::assertSame([true], $readAsOrganiser($reader->organiserView(LeagueFixture::LEAGUE_PAIRS, null)));
        self::assertSame([true], $readAsOrganiser($reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_ADMIN)));
        self::assertSame([false], $readAsOrganiser($reader->publicView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE)));
    }

    public function testAnUnpublishedLeagueHasNoPublicView(): void
    {
        self::bootKernel();
        $reader = self::getContainer()->get(LeagueReader::class);

        $public = $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);
        self::assertSame(LeagueFixture::LEAGUE_PAIRS, $public->leagueId);
        // The organiser-only parts are empty, removed teams left out
        self::assertCount(8, $public->teams);
        self::assertSame([], $public->removedTeams);
        self::assertSame([], $public->tickets);
        self::assertSame([], $public->unlinked);

        $this->expectException(LeagueNotFound::class);
        $reader->publicView(LeagueFixture::LEAGUE_RIVERBEND, null);
    }

    public function testTheFixturesShapes(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $count = static function (string $sql) use ($connection): int {
            $value = $connection->fetchOne($sql);

            return is_numeric($value) ? (int) $value : -1;
        };

        self::assertSame(3, $count('SELECT COUNT(*) FROM league'));
        self::assertSame(21, $count('SELECT COUNT(*) FROM league_week_round'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM league_week_round WHERE make_up'));
        self::assertSame(9, $count('SELECT COUNT(*) FROM league_entrant'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM league_entrant WHERE removed_at IS NOT NULL'));
        self::assertSame(10, $count('SELECT COUNT(*) FROM league_entrant_ticket'));
        self::assertSame(12, $count('SELECT COUNT(*) FROM league_entrant_link'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM league_entrant_link WHERE substitute'));
        self::assertSame(1, $count('SELECT COUNT(*) FROM league_entry_link WHERE substitute AND team_id IS NOT NULL'));
        self::assertSame(2, $count("SELECT COUNT(*) FROM competition_round WHERE puzzle_format = 'pick' AND competition_id IN ('" . LeagueFixture::VENUE_A . "', '" . LeagueFixture::VENUE_B . "')"), 'the rotation week');
        self::assertSame(8, $count("SELECT COUNT(*) FROM competition_round_puzzle rp JOIN competition_round r ON r.id = rp.round_id WHERE r.competition_id IN ('" . LeagueFixture::VENUE_A . "', '" . LeagueFixture::VENUE_B . "')"));
        self::assertSame(21, $count("SELECT COUNT(*) FROM competition_round WHERE category = 'duo' AND competition_id IN ('" . LeagueFixture::VENUE_A . "', '" . LeagueFixture::VENUE_B . "')"));
        self::assertSame(4, $count("SELECT COUNT(*) FROM competition_round WHERE results_published_at IS NULL AND competition_id IN ('" . LeagueFixture::VENUE_A . "', '" . LeagueFixture::VENUE_B . "')"), 'week 5 is recorded only');
    }
}
