<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * LeagueReader on LeagueFixture's pairs league (best 4 of 5, total time, at the end) - every number computed by hand
 * in the comments. Organiser: weeks 1-5 recorded; public: week 5 is unpublished, so weeks 1-4 count and all 4 are kept.
 */
final class LeagueReaderTest extends KernelTestCase
{
    private const string COMPETITIVE = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
    private const string RELAXED = LeagueFixture::LEAGUE_DIVISION_RELAXED;

    public function testTheOrganiserTablesOfTheWholeSeason(): void
    {
        $view = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, null);

        // Corner Crew 3500, 3420, make-up 3450, 3380, 3300 (venue B, same MSP player) → drop 3500 = 13550; Quick Corners
        // 3400, 3450, 3380, 3420, 3360 → 13560; Sky Pieces 3600, 3900 (with Sam), 3550, 3700, 3480 → 14330; Piece Keepers
        // → 14740; Blue Border 3650, 3610, no-show, conflict, 3590 = 3 weeks of 4 → unranked
        self::assertSame([
            LeagueFixture::ENTRANT_CORNER_CREW => [1, 13550],
            LeagueFixture::ENTRANT_QUICK_CORNERS => [2, 13560],
            LeagueFixture::ENTRANT_SKY_PIECES => [3, 14330],
            LeagueFixture::ENTRANT_PIECE_KEEPERS => [4, 14740],
            LeagueFixture::ENTRANT_BLUE_BORDER => [null, 10850],
        ], self::ranks(self::table($view, self::COMPETITIVE)));
        // Tea & Tiles 5200, 5100, 5000 (with Sam - linked to it, no substitute), 4950, 4900 → 19950; Night Owls → 20700
        // (week 4 with Kim, a substitute by the entry override, dropped); Lazy Edges week 5 at both venues → the better
        // 5050, played twice → 5500 + 5450 + 5380 + 5050 = 21380
        self::assertSame([
            LeagueFixture::ENTRANT_TEA_AND_TILES => [1, 19950],
            LeagueFixture::ENTRANT_NIGHT_OWLS => [2, 20700],
            LeagueFixture::ENTRANT_LAZY_EDGES => [3, 21380],
        ], self::ranks(self::table($view, self::RELAXED)));

        $sky = self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_SKY_PIECES);
        self::assertTrue($sky->cells[LeagueFixture::week(2)]->withSubstitute);
        self::assertTrue($sky->cells[LeagueFixture::week(2)]->dropped);
        self::assertTrue(self::row($view, self::RELAXED, LeagueFixture::ENTRANT_NIGHT_OWLS)->cells[LeagueFixture::week(4)]->withSubstitute);
        self::assertFalse(self::row($view, self::RELAXED, LeagueFixture::ENTRANT_TEA_AND_TILES)->cells[LeagueFixture::week(3)]->withSubstitute);
        self::assertSame(LeagueFixture::week(3), self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->cells[LeagueFixture::week(3)]->makeUpForWeekId);
        self::assertTrue(self::row($view, self::RELAXED, LeagueFixture::ENTRANT_LAZY_EDGES)->cells[LeagueFixture::week(5)]->playedTwice);
        // The rotation week: the cell names the chosen puzzle of the pick round
        self::assertNotNull(self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_QUICK_CORNERS)->cells[LeagueFixture::week(5)]->puzzleId);

        // Sides (sum_top_equal): North ranks 2 (Blue Border unranked), South 2 → K = 2: South 13560 + 14330 = 27890,
        // North 13550 + 14740 = 28290
        self::assertSame(
            [[LeagueFixture::LEAGUE_GROUP_SOUTH, 1, 27890], [LeagueFixture::LEAGUE_GROUP_NORTH, 2, 28290]],
            array_map(static fn (LeagueGroupRow $row): array => [$row->groupId, $row->rank, $row->total], $view->result->groupTables[0]->rows),
        );

        // The walk-in pair belongs to no team - "Not in the league yet"
        self::assertCount(1, $view->unlinked);
        self::assertSame(['Ella Walker', 'Jack Walker'], $view->unlinked[0]->names);
        self::assertSame('team:' . LeagueFixture::TEAM_A_WALK_IN_1, $view->unlinked[0]->entryRef);

        // People = the members of the kept cells: Night Owls without Kim (her week is dropped)
        self::assertSame(['Eli Vale', 'Nora Vale'], self::names($view, LeagueFixture::ENTRANT_NIGHT_OWLS));
        self::assertSame(['Ava Linden', 'Liam Linden'], self::names($view, LeagueFixture::ENTRANT_SKY_PIECES));
    }

    public function testThePublicTablesCountOnlyPublishedWeeks(): void
    {
        $view = self::reader()->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);

        // Weeks 1-4 count, all four are kept: Quick 13650, Corner 13750, Sky 14750, Keepers 14850, Blue Border 2 weeks
        self::assertSame([
            LeagueFixture::ENTRANT_QUICK_CORNERS => [1, 13650],
            LeagueFixture::ENTRANT_CORNER_CREW => [2, 13750],
            LeagueFixture::ENTRANT_SKY_PIECES => [3, 14750],
            LeagueFixture::ENTRANT_PIECE_KEEPERS => [4, 14850],
            LeagueFixture::ENTRANT_BLUE_BORDER => [null, 7260],
        ], self::ranks(self::table($view, self::COMPETITIVE)));
        self::assertSame([
            LeagueFixture::ENTRANT_TEA_AND_TILES => [1, 20250],
            LeagueFixture::ENTRANT_NIGHT_OWLS => [2, 21050],
            LeagueFixture::ENTRANT_LAZY_EDGES => [3, 21930],
        ], self::ranks(self::table($view, self::RELAXED)));
        self::assertTrue(self::table($view, self::COMPETITIVE)->provisional);
        self::assertSame(4, self::table($view, self::COMPETITIVE)->weeksCounted);
        self::assertSame([], $view->result->warnings);
        self::assertSame([], $view->unlinked);

        foreach ($view->result->tables as $table) {
            foreach ($table->rows as $row) {
                foreach ($row->cells as $cell) {
                    self::assertNull($cell->puzzleId, 'no puzzle in the public view');
                }
            }
        }

        // The private first member of Tea & Tiles is the organiser's name only - no profile
        $ivy = array_values(array_filter($view->teams[LeagueFixture::ENTRANT_TEA_AND_TILES]->people, static fn ($person): bool => $person->name === 'Ivy Brook'));
        self::assertCount(1, $ivy);
        self::assertFalse($ivy[0]->linkProfile);
        self::assertNull($ivy[0]->playerCode);
    }

    public function testAHiddenTeamIsRankedThenDropped(): void
    {
        // PLAYER_REGULAR blocks the first member of Tea & Tiles: its row goes, the others keep their places
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $view = self::reader()->publicView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_REGULAR);

        self::assertSame([
            LeagueFixture::ENTRANT_NIGHT_OWLS => [2, 21050],
            LeagueFixture::ENTRANT_LAZY_EDGES => [3, 21930],
        ], self::ranks(self::table($view, self::RELAXED)));
        self::assertArrayNotHasKey(LeagueFixture::ENTRANT_TEA_AND_TILES, $view->teams);
    }

    public function testOrganiserAndPublicAgreeOnceEverythingIsPublished(): void
    {
        self::connection()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);

        $organiser = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, null);
        $public = self::reader()->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);

        foreach ([self::COMPETITIVE, self::RELAXED] as $division) {
            self::assertSame(self::ranks(self::table($organiser, $division)), self::ranks(self::table($public, $division)));
            self::assertSame(
                array_map(static fn (LeagueRow $row): array => array_map(static fn ($cell): array => [$cell->status, $cell->value, $cell->dropped], $row->cells), self::table($organiser, $division)->rows),
                array_map(static fn (LeagueRow $row): array => array_map(static fn ($cell): array => [$cell->status, $cell->value, $cell->dropped], $row->cells), self::table($public, $division)->rows),
            );
        }

        self::assertEquals($organiser->result->groupTables, $public->result->groupTables);
        self::assertFalse(self::table($public, self::COMPETITIVE)->provisional);
    }

    public function testAnUnpublishedNightHoldsTheWeekPublicly(): void
    {
        // Week 4 Competitive at venue B is not published: week 4 waits in Competitive only
        self::connection()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => LeagueFixture::round('b', 'competitive', 4)]);

        $view = self::reader()->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);

        self::assertSame(3, self::table($view, self::COMPETITIVE)->weeksCounted);
        self::assertSame(4, self::table($view, self::RELAXED)->weeksCounted);
        // Corner Crew: 3500 + 3420 + 3450 (weeks 1-3; all kept while counting)
        self::assertSame(10370, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->total);
    }

    public function testAPublishedNightWithoutResultsHoldsTheWeekInBothViews(): void
    {
        // Week 4 Relaxed at venue B is published but has nothing recorded (it did not take place, or was published by
        // mistake): publicly the week waits for it - never a week every team of the night missed
        $round = LeagueFixture::round('b', 'relaxed', 4);
        self::connection()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);
        self::connection()->executeStatement('UPDATE competition_participant_round SET result_entered_at = NULL WHERE round_id = :id', ['id' => $round]);
        self::connection()->executeStatement('UPDATE competition_team SET result_entered_at = NULL WHERE round_id = :id', ['id' => $round]);

        $public = self::reader()->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);
        self::assertSame(4, self::table($public, self::RELAXED)->weeksCounted, 'week 4 waits in Relaxed');
        self::assertSame(5, self::table($public, self::COMPETITIVE)->weeksCounted);

        foreach (self::table($public, self::RELAXED)->rows as $row) {
            self::assertSame(LeagueCellStatus::NotCounted, $row->cells[LeagueFixture::week(4)]->status, 'no team missed week 4');
        }

        // The organiser (edits both venues) sees the week counted with venue A's night and venue B's night waiting
        $organiser = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertEquals([new LeagueWarning(LeagueWarningKind::WaitingForNight, weekId: LeagueFixture::week(4), roundId: $round)], self::warnings($organiser, LeagueWarningKind::WaitingForNight));
        self::assertSame(LeagueCellStatus::Waiting, self::row($organiser, self::RELAXED, LeagueFixture::ENTRANT_NIGHT_OWLS)->cells[LeagueFixture::week(4)]->status);
        self::assertNotContains(LeagueCellStatus::Missed, array_map(static fn (LeagueRow $row) => $row->cells[LeagueFixture::week(4)]->status, self::table($organiser, self::RELAXED)->rows));
    }

    public function testADraftEventsRoundsAreNotShownAndHoldTheirWeeks(): void
    {
        self::connection()->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);

        $public = self::reader()->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);

        foreach ($public->weeks as $week) {
            foreach ($week->rounds as $round) {
                self::assertSame(LeagueFixture::VENUE_A, $round->competitionId);
            }
        }

        // Every week holds a venue B round → nothing counts publicly yet
        self::assertSame(0, self::table($public, self::COMPETITIVE)->weeksCounted);
        self::assertSame([null], array_unique(array_map(static fn (LeagueRow $row): null|int => $row->rank, self::table($public, self::COMPETITIVE)->rows)));

        // The organiser still sees it all, with a note per round of the draft event
        $organiser = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, null);
        self::assertSame(13550, self::row($organiser, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->total);
        self::assertCount(10, self::warnings($organiser, LeagueWarningKind::RoundNotPublic));
    }

    public function testARoundOfAnEventTheViewerDoesNotEditIsReadAsPublished(): void
    {
        // PLAYER_REGULAR edits neither venue: week 5 (unpublished) is not read, so weeks 1-4 count as publicly
        $view = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_REGULAR);

        self::assertSame(13750, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->total);
        self::assertSame(4, self::table($view, self::COMPETITIVE)->weeksCounted);
    }

    public function testAnOrganiserWhoDoesNotEditAnEventSeesItThroughThePublicGate(): void
    {
        // Venue B is a draft: PLAYER_REGULAR (a league organiser here, editing neither venue) sees no round of it, and
        // its rounds hold every week - exactly the public view; its blocklist hides Tea & Tiles' first member
        self::connection()->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);

        $view = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_REGULAR);

        foreach ($view->weeks as $week) {
            foreach ($week->rounds as $round) {
                self::assertSame(LeagueFixture::VENUE_A, $round->competitionId);
                self::assertFalse($round->readAsOrganiser);
            }
        }

        self::assertSame(0, self::table($view, self::COMPETITIVE)->weeksCounted);
        // One unnamed note per week holding a draft round, never its round id
        self::assertCount(5, self::warnings($view, LeagueWarningKind::RoundNotPublic));
        self::assertSame([null], array_values(array_unique(array_map(static fn (LeagueWarning $warning): null|string => $warning->roundId, self::warnings($view, LeagueWarningKind::RoundNotPublic)))));

        // The blocked member's name is nowhere - not in the teams' people, not among the entries not in the league
        $names = [];

        foreach ($view->teams as $team) {
            foreach ($team->people as $person) {
                $names[] = $person->name;
            }
        }

        foreach ($view->unlinked as $entry) {
            $names = [...$names, ...$entry->names];
        }

        self::assertNotContains('Ivy Brook', $names);
        self::assertStringNotContainsString('Ivy Brook', (string) json_encode($view));
    }

    public function testANightNotRecordedYetIsWaitingForTheOrganiser(): void
    {
        // Week 5 Competitive at venue B has nothing recorded yet; venue A's night is: the week counts, venue B's teams wait
        $round = LeagueFixture::round('b', 'competitive', 5);
        self::connection()->executeStatement('UPDATE competition_participant_round SET result_entered_at = NULL WHERE round_id = :id', ['id' => $round]);
        self::connection()->executeStatement('UPDATE competition_team SET result_entered_at = NULL WHERE round_id = :id', ['id' => $round]);

        $view = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, null);

        self::assertEquals([new LeagueWarning(LeagueWarningKind::WaitingForNight, weekId: LeagueFixture::week(5), roundId: $round)], self::warnings($view, LeagueWarningKind::WaitingForNight));
        self::assertSame(LeagueCellStatus::Waiting, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->cells[LeagueFixture::week(5)]->status);
        $shown = array_values(array_filter($view->weeks[4]->rounds, static fn ($shownRound): bool => $shownRound->roundId === $round));
        self::assertCount(1, $shown);
        self::assertFalse($shown[0]->recorded);
        // Relaxed is all recorded - nothing waits there
        self::assertNotContains(LeagueCellStatus::Waiting, array_map(static fn (LeagueRow $row) => $row->cells[LeagueFixture::week(5)]->status, self::table($view, self::RELAXED)->rows));
    }

    public function testRefusedLinksDeletedParticipantsAndRemovedTeams(): void
    {
        $connection = self::connection();

        // A refusal vetoes the derived link of Corner Crew's first member at venue B (same MSP player as the ticket
        // holder at venue A): the team still plays through its linked second member, the first is "not linked yet"
        $connection->executeStatement(
            "INSERT INTO league_entrant_link (id, kind, via, created_at, substitute, league_id, entrant_id, participant_id) VALUES (gen_uuid_v7(), 'refused', 'organiser', " . TestClock::SQL_NOW . ", false, :league, :team, :participant)",
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'team' => LeagueFixture::ENTRANT_CORNER_CREW, 'participant' => LeagueFixture::PARTICIPANT_B_CORNER_1],
        );
        // Quick Corners is removed: its entries are left out with a note
        $connection->executeStatement('UPDATE league_entrant SET removed_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => LeagueFixture::ENTRANT_QUICK_CORNERS]);
        // Piece Keepers' ticket holder is deleted from the event and the second member's link is gone: no week resolves
        $connection->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => LeagueFixture::PARTICIPANT_B_KEEPERS_1]);
        $connection->executeStatement('DELETE FROM league_entrant_link WHERE participant_id = :id', ['id' => LeagueFixture::PARTICIPANT_B_KEEPERS_2]);

        $view = self::reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, null);

        self::assertSame(13550, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_CORNER_CREW)->total);
        self::assertContainsEquals(
            new LeagueWarning(LeagueWarningKind::PartnerNotLinked, weekId: LeagueFixture::week(5), entrantId: LeagueFixture::ENTRANT_CORNER_CREW, roundId: LeagueFixture::round('b', 'competitive', 5), participantIds: [LeagueFixture::PARTICIPANT_B_CORNER_1]),
            $view->result->warnings,
        );
        self::assertCount(5, array_filter(self::warnings($view, LeagueWarningKind::RemovedTeam), static fn (LeagueWarning $warning): bool => $warning->entrantId === LeagueFixture::ENTRANT_QUICK_CORNERS));
        self::assertNotContains(LeagueFixture::ENTRANT_QUICK_CORNERS, array_map(static fn (LeagueRow $row): string => $row->entrantId, self::table($view, self::COMPETITIVE)->rows));
        self::assertSame(0, self::row($view, self::COMPETITIVE, LeagueFixture::ENTRANT_PIECE_KEEPERS)->played);
    }

    public function testALeagueWhoseHomeIsNotPublicHasNoPublicView(): void
    {
        // Quiet Pines is published, but its home series is a draft
        self::assertSame(LeagueFixture::LEAGUE_QUIET_PINES, self::reader()->organiserView(LeagueFixture::LEAGUE_QUIET_PINES, null)->leagueId);

        $this->expectException(LeagueNotFound::class);
        self::reader()->publicView(LeagueFixture::LEAGUE_QUIET_PINES, null, asGuest: true);
    }

    public function testTheStatementBudget(): void
    {
        $reader = self::reader();
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');

        // Public: structure + identity + OfficialEntrantsView (1 for pairs rounds)
        $debugData->reset();
        $reader->publicView(LeagueFixture::LEAGUE_PAIRS, null, asGuest: true);
        self::assertSame(3, self::statements($debugData));

        // Organiser who edits both venues: structure, identity, the permission check (2), every recorded round's entries
        // in one statement - flat, whatever the season's size
        $debugData->reset();
        $reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(5, self::statements($debugData));

        // Again in the same request: the permissions are cached - structure, identity, entries
        $debugData->reset();
        $reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(3, self::statements($debugData));

        // A 6th week mapping 2 more rounds × 2 divisions (the fixture grows to 6 weeks × 2 venues × 2 divisions + the
        // make-up) - the same 3 statements
        $connection = self::connection();
        $sixth = '01900000-0000-7000-8000-000000000606';
        $connection->executeStatement('INSERT INTO league_week (id, league_id, position, name, starts_on, counts) VALUES (:id, :league, 6, NULL, NULL, true)', ['id' => $sixth, 'league' => LeagueFixture::LEAGUE_PAIRS]);

        foreach (['a', 'b'] as $venue) {
            foreach ([self::COMPETITIVE => 'competitive', self::RELAXED => 'relaxed'] as $division => $name) {
                $connection->executeStatement('INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (gen_uuid_v7(), :week, :round, :division, false)', ['week' => $sixth, 'round' => LeagueFixture::round($venue, $name, 4), 'division' => $division]);
            }
        }

        $debugData->reset();
        $view = $reader->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(6, $view->weeks);
        self::assertSame(3, self::statements($debugData));
    }

    private static function reader(): LeagueReader
    {
        return self::getContainer()->get(LeagueReader::class);
    }

    private static function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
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

        self::fail('No row of ' . $entrantId);
    }

    /**
     * @return array<string, array{null|int, null|int}>
     */
    private static function ranks(LeagueTable $table): array
    {
        $ranks = [];

        foreach ($table->rows as $row) {
            $ranks[$row->entrantId] = [$row->rank, $row->total];
        }

        return $ranks;
    }

    /**
     * @return list<string>
     */
    private static function names(LeagueView $view, string $entrantId): array
    {
        $names = array_map(static fn ($person): string => $person->name, $view->teams[$entrantId]->people);
        sort($names);

        return $names;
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
