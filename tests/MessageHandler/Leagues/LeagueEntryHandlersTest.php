<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\AddLeagueEntrantsFromEntries;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\LeagueEntrantFromEntry;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * LinkLeagueEntry and AddLeagueEntrantsFromEntries (docs/features/leagues/README.md "Who is which team").
 */
final class LeagueEntryHandlersTest extends LeagueHandlerTestCase
{
    public function testAnEntryOverrideIsSetChangedAndCleared(): void
    {
        $entry = RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1);

        $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, $entry, LeagueFixture::ENTRANT_TEA_AND_TILES, substitute: true, actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(
            ['entrant_id' => LeagueFixture::ENTRANT_TEA_AND_TILES, 'substitute' => true, 'week_id' => null, 'participant_round_id' => null, 'created_by_player_id' => PlayerFixture::PLAYER_WITH_STRIPE],
            $this->override(LeagueFixture::TEAM_A_WALK_IN_1),
        );

        // "Not in this league": no team, never a substitute
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, $entry, null, substitute: true));
        self::assertSame(['entrant_id' => null, 'substitute' => false, 'week_id' => null, 'participant_round_id' => null, 'created_by_player_id' => null], $this->override(LeagueFixture::TEAM_A_WALK_IN_1));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_entry_link'), 'one per entry');

        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, $entry, null, clear: true));
        self::assertFalse($this->override(LeagueFixture::TEAM_A_WALK_IN_1));
    }

    public function testAnEntryOverrideIsRefusedOutsideTheLeagueForARemovedTeamOrAnUnknownWeek(): void
    {
        $entry = RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1);

        foreach (
            [
            LeagueLinkRefused::NOT_IN_LEAGUE => new LinkLeagueEntry(LeagueFixture::LEAGUE_RIVERBEND, $entry, null),
            LeagueLinkRefused::TEAM_REMOVED => new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, $entry, LeagueFixture::ENTRANT_PAPER_MOONS),
            LeagueInputRefused::UNKNOWN => new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, $entry, LeagueFixture::ENTRANT_TEA_AND_TILES, weekId: Uuid::uuid7()->toString()),
            ] as $reason => $message
        ) {
            try {
                $this->messageBus->dispatch($message);
                self::fail('Refused expected: ' . $reason);
            } catch (LeagueLinkRefused | LeagueInputRefused $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }

        try {
            $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, RoundEntryRef::participantRound(Uuid::uuid7()->toString()), null));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::UNKNOWN, $exception->reason);
        }

        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league_entry_link'));
    }

    public function testOnlyAMakeUpEntryCountsForAnotherWeek(): void
    {
        // A regular night always counts for its own week
        try {
            $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1), LeagueFixture::ENTRANT_TEA_AND_TILES, weekId: LeagueFixture::week(2)));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::NOT_A_MAKE_UP, $exception->reason);
            self::assertSame(422, $exception->getStatusCode());
        }

        self::assertFalse($this->override(LeagueFixture::TEAM_A_WALK_IN_1));

        // Corner Crew's make-up (week 3's make-up night) counted for week 2 instead
        $makeUp = $this->connection->fetchOne('SELECT id FROM competition_team WHERE round_id = :round', ['round' => LeagueFixture::ROUND_A_MAKE_UP_3]);
        self::assertIsString($makeUp);
        $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, RoundEntryRef::team($makeUp), LeagueFixture::ENTRANT_CORNER_CREW, weekId: LeagueFixture::week(2)));
        self::assertSame(
            ['entrant_id' => LeagueFixture::ENTRANT_CORNER_CREW, 'substitute' => false, 'week_id' => LeagueFixture::week(2), 'participant_round_id' => null, 'created_by_player_id' => null],
            $this->override($makeUp),
        );
    }

    public function testAMakeUpCountsOnlyForAnEarlierWeekAndItsOwnDivision(): void
    {
        $makeUp = $this->connection->fetchOne('SELECT id FROM competition_team WHERE round_id = :round', ['round' => LeagueFixture::ROUND_A_MAKE_UP_3]);
        self::assertIsString($makeUp);

        // Week 3's make-up night never counts for its own week or a later one (J15)
        foreach ([3, 4] as $week) {
            try {
                $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, RoundEntryRef::team($makeUp), LeagueFixture::ENTRANT_CORNER_CREW, weekId: LeagueFixture::week($week)));
                self::fail('LeagueLinkRefused expected');
            } catch (LeagueLinkRefused $exception) {
                self::assertSame(LeagueLinkRefused::NOT_AN_EARLIER_WEEK, $exception->reason);
                self::assertSame(422, $exception->getStatusCode());
            }
        }

        // It is a make-up for Competitive only: for a Relaxed team it is no make-up at all
        try {
            $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, RoundEntryRef::team($makeUp), LeagueFixture::ENTRANT_TEA_AND_TILES, weekId: LeagueFixture::week(1)));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::NOT_A_MAKE_UP, $exception->reason);
        }

        self::assertFalse($this->override($makeUp));
    }

    public function testGroupedEntriesMakeOneTeamAndSendingThemAgainAddsNothing(): void
    {
        // The walk-in pair plays another Relaxed night, and a team row without people carries their name at venue B
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $secondNight = Uuid::uuid7();
        $round = $entityManager->find(CompetitionRound::class, LeagueFixture::round('a', 'relaxed', 2));
        $otherVenue = $entityManager->find(CompetitionRound::class, LeagueFixture::round('b', 'relaxed', 3));
        $walkIn1 = $entityManager->find(CompetitionParticipant::class, LeagueFixture::PARTICIPANT_A_WALK_IN_1);
        $walkIn2 = $entityManager->find(CompetitionParticipant::class, LeagueFixture::PARTICIPANT_A_WALK_IN_2);
        self::assertNotNull($round);
        self::assertNotNull($otherVenue);
        self::assertNotNull($walkIn1);
        self::assertNotNull($walkIn2);
        $team = new CompetitionTeam($secondNight, $round);
        $entityManager->persist($team);
        $entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $walkIn1, $round, $team));
        $entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $walkIn2, $round, $team));
        $nameOnly = Uuid::uuid7();
        $entityManager->persist(new CompetitionTeam($nameOnly, $otherVenue, 'Ella & Jack Walker'));
        $entityManager->flush();
        $this->clear();

        $before = $this->rows('SELECT COUNT(*) FROM league_entrant');
        $message = static fn (): AddLeagueEntrantsFromEntries => new AddLeagueEntrantsFromEntries(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueEntrantFromEntry(Uuid::uuid7(), RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1), 'The Walkers', LeagueFixture::LEAGUE_DIVISION_RELAXED, alsoEntries: [
                RoundEntryRef::team($secondNight->toString()),
                RoundEntryRef::team($nameOnly->toString()),
            ]),
        ]);
        $this->messageBus->dispatch($message());

        self::assertSame($before + 1, $this->rows('SELECT COUNT(*) FROM league_entrant'));
        $id = $this->connection->fetchOne("SELECT id FROM league_entrant WHERE name = 'The Walkers'");
        self::assertIsString($id);
        self::assertSame(2, $this->rows("SELECT COUNT(*) FROM league_entrant_link WHERE entrant_id = :id AND kind = 'linked'", ['id' => $id]));
        self::assertSame($id, $this->override($nameOnly->toString())['entrant_id'] ?? null, 'the name-only row counts for the same team');

        // A double click, a reloaded form: nothing new, never a second team
        $this->messageBus->dispatch($message());
        self::assertSame($before + 1, $this->rows('SELECT COUNT(*) FROM league_entrant'));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_entry_link'));
    }

    public function testANewTeamFromAnEntryLinksItsPeople(): void
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new AddLeagueEntrantsFromEntries(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueEntrantFromEntry($id, RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1), ' The Walkers ', LeagueFixture::LEAGUE_DIVISION_RELAXED),
        ], PlayerFixture::PLAYER_WITH_STRIPE));

        self::assertSame(['name' => 'The Walkers', 'division_id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'source' => 'manual'], $this->connection->fetchAssociative('SELECT name, division_id, source FROM league_entrant WHERE id = :id', ['id' => $id->toString()]));
        self::assertEquals(
            [LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::PARTICIPANT_A_WALK_IN_2],
            $this->connection->fetchFirstColumn("SELECT participant_id FROM league_entrant_link WHERE entrant_id = :id AND kind = 'linked' ORDER BY participant_id", ['id' => $id->toString()]),
        );
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league_entry_link'), 'people are linked, no override');
    }

    public function testATeamRowWithoutPeopleCountsThroughAnOverride(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $teamId = Uuid::uuid7();
        $round = $entityManager->find(CompetitionRound::class, LeagueFixture::round('b', 'relaxed', 3));
        self::assertNotNull($round);
        $entityManager->persist(new CompetitionTeam($teamId, $round, 'Late Pair'));
        $entityManager->flush();
        $this->clear();

        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new AddLeagueEntrantsFromEntries(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueEntrantFromEntry($id, RoundEntryRef::team($teamId->toString()), 'Late Pair', LeagueFixture::LEAGUE_DIVISION_RELAXED),
        ]));

        self::assertSame(['entrant_id' => $id->toString(), 'substitute' => false, 'week_id' => null, 'participant_round_id' => null, 'created_by_player_id' => null], $this->override($teamId->toString()));
    }

    public function testNewTeamsAreRefusedWholeWhenAPersonHasATeamOfTheDivision(): void
    {
        $before = $this->rows('SELECT COUNT(*) FROM league_entrant');

        try {
            $this->messageBus->dispatch(new AddLeagueEntrantsFromEntries(LeagueFixture::LEAGUE_PAIRS, [
                new LeagueEntrantFromEntry(Uuid::uuid7(), RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1), 'The Walkers', LeagueFixture::LEAGUE_DIVISION_RELAXED),
                // Sky Pieces' second member is linked to Sky Pieces (Competitive) already
                new LeagueEntrantFromEntry(Uuid::uuid7(), RoundEntryRef::team(LeagueFixture::TEAM_A_SKY_5), 'Sky Again', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
            ]));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::TWO_TEAMS_IN_DIVISION, $exception->reason);
            self::assertSame([LeagueFixture::PARTICIPANT_A_SKY_2], $exception->participantIds);
        }

        self::assertSame($before, $this->rows('SELECT COUNT(*) FROM league_entrant'));

        $this->expectException(LeagueInputRefused::class);
        $this->messageBus->dispatch(new AddLeagueEntrantsFromEntries(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueEntrantFromEntry(Uuid::uuid7(), RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1), 'One', LeagueFixture::LEAGUE_DIVISION_RELAXED),
            new LeagueEntrantFromEntry(Uuid::uuid7(), RoundEntryRef::team(LeagueFixture::TEAM_A_WALK_IN_1), 'Two', LeagueFixture::LEAGUE_DIVISION_RELAXED),
        ]));
    }

    /**
     * @return array<string, mixed>|false
     */
    private function override(string $teamId): array|false
    {
        return $this->connection->fetchAssociative('SELECT entrant_id, substitute, week_id, participant_round_id, created_by_player_id FROM league_entry_link WHERE team_id = :id', ['id' => $teamId]);
    }
}
