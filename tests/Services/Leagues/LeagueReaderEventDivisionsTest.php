<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use SpeedPuzzling\Web\Tests\TestClock;

/**
 * LeagueReader with divisions from the event (docs/features/leagues/moving-divisions.md Part 1) on LeagueFixture's pairs
 * league: week 2's Competitive night at venue A becomes a night of both divisions, the event gets the divisions "Comp"
 * and "Easy" (mapped to Competitive and Relaxed). Corner Crew plays it in Easy, Sky Pieces without a division. Every
 * other night belongs to one division and falls back to it.
 */
final class LeagueReaderEventDivisionsTest extends KernelTestCase
{
    private const string COMPETITIVE = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
    private const string RELAXED = LeagueFixture::LEAGUE_DIVISION_RELAXED;

    public function testANightCountsInTheDivisionOfTheEntrysEventDivision(): void
    {
        self::divisionsFromTheEventScene(self::getContainer()->get(Connection::class));
        $view = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS, null);

        // Corner Crew's week 2 (3420) counts in Relaxed; in Competitive the week is played elsewhere - no value
        $relaxedCorner = self::row($view, self::RELAXED, LeagueFixture::ENTRANT_CORNER_CREW);
        self::assertSame(LeagueCellStatus::Scored, $relaxedCorner->cells[LeagueFixture::week(2)]->status);
        self::assertSame(3420, $relaxedCorner->cells[LeagueFixture::week(2)]->value);
        $competitiveCorner = self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW);
        self::assertSame(LeagueCellStatus::PlayedElsewhere, $competitiveCorner->cells[LeagueFixture::week(2)]->status);
        self::assertNull($competitiveCorner->cells[LeagueFixture::week(2)]->value);
        self::assertSame(self::RELAXED, $competitiveCorner->cells[LeagueFixture::week(2)]->divisionId);

        // Nights of one division fall back to it: Tea & Tiles keeps weeks 1, 2, 4 and 5. Week 3 was played with Sam, who
        // is one team for the whole league now (Sky Pieces): the pair is two teams' people - a conflict, left out, so
        // 5200 + 5100 + 4950 + 4900 = 20150 (team mode: 19950, Sam linked to Tea & Tiles in Relaxed)
        $tea = self::row($view, self::RELAXED, LeagueFixture::ENTRANT_TEA_AND_TILES);
        self::assertSame(1, $tea->rank);
        self::assertSame(20150, $tea->total);
        self::assertNotSame(LeagueCellStatus::Scored, $tea->cells[LeagueFixture::week(3)]->status);
        self::assertContains(LeagueFixture::round('a', 'relaxed', 3), array_map(static fn (LeagueWarning $warning): null|string => $warning->roundId, self::warnings($view, LeagueWarningKind::Conflict)));

        // Sky Pieces' entry on the shared night has no division: left out, one warning counting it, linking its night
        $without = self::warnings($view, LeagueWarningKind::ResultWithoutDivision);
        self::assertCount(1, $without);
        self::assertSame(LeagueFixture::round('a', 'competitive', 2), $without[0]->roundId);
        self::assertSame(1, $without[0]->count);
        self::assertNotSame(LeagueCellStatus::Scored, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_SKY_PIECES)->cells[LeagueFixture::week(2)]->status);
        self::assertSame([], self::warnings($view, LeagueWarningKind::EventDivisionNotMapped));
    }

    public function testAnEventDivisionNotMappedIsCounted(): void
    {
        self::divisionsFromTheEventScene(self::getContainer()->get(Connection::class), mapEasy: false);
        $view = self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS, null);

        $notMapped = self::warnings($view, LeagueWarningKind::EventDivisionNotMapped);
        self::assertCount(1, $notMapped);
        self::assertSame(1, $notMapped[0]->count);
        // Left out of both tables until the organiser maps "Easy"
        self::assertNotSame(LeagueCellStatus::Scored, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->cells[LeagueFixture::week(2)]->status);
    }

    public function testTheStatementBudgetStaysTheSame(): void
    {
        self::divisionsFromTheEventScene(self::getContainer()->get(Connection::class));
        $reader = self::getContainer()->get(LeagueReader::class);
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');

        // As LeagueReaderTest: public 3, organiser who edits both venues 5
        $debugData->reset();
        $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);
        self::assertSame(3, self::statements($debugData));

        $debugData->reset();
        $reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(5, self::statements($debugData));
    }

    /**
     * The scene of this class as SQL - also LeagueMovingDivisionsPagesTest's: divisions from the event, week 2's
     * Competitive night at venue A shared by both divisions, Corner Crew in "Easy" there.
     */
    public static function divisionsFromTheEventScene(Connection $connection, bool $mapEasy = true): void
    {
        $round = LeagueFixture::round('a', 'competitive', 2);
        [$comp, $easy] = [Uuid::uuid7()->toString(), Uuid::uuid7()->toString()];

        // One team per person in the league: Sam keeps Sky Pieces only
        $connection->executeStatement('DELETE FROM league_entrant_link WHERE id = :id', ['id' => LeagueFixture::LINK_SAM_TEA]);
        $connection->executeStatement(<<<'SQL'
UPDATE league SET rules = rules || '{"divisionsFrom": "event"}'::jsonb WHERE id = :league
SQL, ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $connection->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (:id, :week, :round, :division, false)',
            ['id' => Uuid::uuid7()->toString(), 'week' => LeagueFixture::week(2), 'round' => $round, 'division' => self::RELAXED],
        );

        foreach ([[$comp, 'Comp', 1, self::COMPETITIVE], [$easy, 'Easy', 2, $mapEasy ? self::RELAXED : null]] as [$id, $name, $position, $leagueDivision]) {
            $connection->executeStatement(
                'INSERT INTO competition_division (id, name, created_at, short_name, position, competition_id) VALUES (:id, :name, ' . TestClock::SQL_NOW . ', NULL, :position, :competition)',
                ['id' => $id, 'name' => $name, 'position' => $position, 'competition' => LeagueFixture::VENUE_A],
            );
            $connection->executeStatement(
                'INSERT INTO competition_round_division (id, round_id, division_id) VALUES (:id, :round, :division)',
                ['id' => Uuid::uuid7()->toString(), 'round' => $round, 'division' => $id],
            );

            if ($leagueDivision !== null) {
                $connection->executeStatement(
                    'INSERT INTO league_division_event_division (id, created_at, league_id, league_division_id, competition_division_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :league, :leagueDivision, :division)',
                    ['id' => Uuid::uuid7()->toString(), 'league' => LeagueFixture::LEAGUE_PAIRS, 'leagueDivision' => $leagueDivision, 'division' => $id],
                );
            }
        }

        // Corner Crew's pair plays the night in Easy; Sky Pieces' entry has no division
        $connection->executeStatement(<<<'SQL'
UPDATE competition_team ct SET division_id = :easy
WHERE ct.round_id = :round AND EXISTS (
    SELECT 1 FROM competition_participant_round m WHERE m.team_id = ct.id AND m.participant_id = :corner
)
SQL, ['easy' => $easy, 'round' => $round, 'corner' => LeagueFixture::PARTICIPANT_A_CORNER_1]);
    }

    private static function table(LeagueView $view, string $divisionId): LeagueTable
    {
        foreach ($view->result->tables as $table) {
            if ($table->divisionId === $divisionId) {
                return $table;
            }
        }

        self::fail('No table of ' . $divisionId);
    }

    private static function row(LeagueView $view, string $divisionId, string $entrantId): LeagueRow
    {
        foreach (self::table($view, $divisionId)->rows as $row) {
            if ($row->entrantId === $entrantId) {
                return $row;
            }
        }

        self::fail('No row of ' . $entrantId . ' in ' . $divisionId);
    }

    /**
     * @return list<LeagueWarning>
     */
    private static function warnings(LeagueView $view, LeagueWarningKind $kind): array
    {
        return array_values(array_filter($view->result->warnings, static fn (LeagueWarning $warning): bool => $warning->kind === $kind));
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
