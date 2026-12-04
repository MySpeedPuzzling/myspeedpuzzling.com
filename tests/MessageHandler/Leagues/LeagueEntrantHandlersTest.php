<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\MergeLeagueEntrants;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Message\RestoreLeagueEntrant;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Results\League\LeagueEntrantsUpserted;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueEntrantUpsert;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * AddLeagueEntrant, EditLeagueEntrant, RemoveLeagueEntrant, RestoreLeagueEntrant, MergeLeagueEntrants,
 * UpsertLeagueEntrants (docs/features/leagues/README.md "Write model").
 */
final class LeagueEntrantHandlersTest extends LeagueHandlerTestCase
{
    public function testATeamNeedsADivisionOnceTheLeagueHasDivisions(): void
    {
        $id = Uuid::uuid7();

        try {
            $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_PAIRS, 'Late Team'));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::DIVISION_REQUIRED, $exception->reason);
        }

        $this->messageBus->dispatch(new AddLeagueEntrant($id, LeagueFixture::LEAGUE_PAIRS, ' Late Team ', LeagueFixture::LEAGUE_DIVISION_RELAXED, LeagueFixture::LEAGUE_GROUP_NORTH, [' T-3001 ', 'Order#77', '', 't-3001']));

        self::assertSame(
            ['name' => 'Late Team', 'division_id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'group_id' => LeagueFixture::LEAGUE_GROUP_NORTH, 'source' => 'manual', 'removed_at' => null],
            $this->connection->fetchAssociative('SELECT name, division_id, group_id, source, removed_at FROM league_entrant WHERE id = :id', ['id' => $id->toString()]),
        );
        self::assertSame(['order#77', 't-3001'], $this->tickets($id->toString()), 'stored trimmed and lower-cased, once');

        // A league without divisions refuses one
        try {
            $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_RIVERBEND, 'Solo', LeagueFixture::LEAGUE_DIVISION_RELAXED));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::DIVISION_NOT_ALLOWED, $exception->reason);
        }

        // Another league's side is unknown here
        try {
            $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_RIVERBEND, 'Solo', null, LeagueFixture::LEAGUE_GROUP_NORTH));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::UNKNOWN, $exception->reason);
        }
    }

    public function testATicketIsUniquePerLeagueCaseAndSpacesIgnoredAndTheTeamFormHoldsTheWholeList(): void
    {
        try {
            $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_PAIRS, 'Copy', LeagueFixture::LEAGUE_DIVISION_RELAXED, externalIds: [' t-1001']));
            self::fail('LeagueExternalIdTaken expected');
        } catch (LeagueExternalIdTaken $exception) {
            self::assertSame('t-1001', $exception->externalId);
        }

        // A removed team's ticket stays taken
        try {
            $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_PAIRS, 'Copy', LeagueFixture::LEAGUE_DIVISION_RELAXED, externalIds: [LeagueFixture::TICKET_PAPER_MOONS]));
            self::fail('LeagueExternalIdTaken expected');
        } catch (LeagueExternalIdTaken) {
        }

        // In another league it is free
        $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_RIVERBEND, 'Solo', externalIds: ['T-1001']));

        // The team's own tickets are free for it; the list is the whole list - left out = deleted
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_LAZY_EDGES, LeagueFixture::LEAGUE_PAIRS, 'Lazy Edges', LeagueFixture::LEAGUE_DIVISION_RELAXED, null, ['T-2003', 'T-2005']));
        self::assertSame(['t-2003', 't-2005'], $this->tickets(LeagueFixture::ENTRANT_LAZY_EDGES));

        $this->expectException(LeagueExternalIdTaken::class);
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS, 'Corner Crew', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, null, ['T-1001', 'T-1002']));
    }

    public function testATeamOfAnotherLeagueIsNotFound(): void
    {
        $this->expectException(LeagueEntrantNotFound::class);

        $this->messageBus->dispatch(new RemoveLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_RIVERBEND));
    }

    public function testATeamWithATicketIsRemovedAsATombstoneAndRestored(): void
    {
        $entries = $this->rows('SELECT COUNT(*) FROM competition_participant_round');

        $this->messageBus->dispatch(new RemoveLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS));

        self::assertNotNull($this->connection->fetchOne('SELECT removed_at FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_entrant_link WHERE entrant_id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]), 'links kept');
        self::assertSame(['t-1001'], $this->tickets(LeagueFixture::ENTRANT_CORNER_CREW), 'ticket kept');
        self::assertSame($entries, $this->rows('SELECT COUNT(*) FROM competition_participant_round'));

        $this->clear();
        $this->messageBus->dispatch(new RestoreLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS));
        self::assertNull($this->connection->fetchOne('SELECT removed_at FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));
    }

    public function testATeamWithoutATicketIsDeletedWithItsLinks(): void
    {
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS, 'Corner Crew', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, LeagueFixture::LEAGUE_GROUP_NORTH, []));
        $this->clear();
        $this->messageBus->dispatch(new RemoveLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS));

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entrant_link WHERE entrant_id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));
    }

    public function testARestoreIsRefusedWhenAPersonHasAnotherTeamOfTheDivisionSince(): void
    {
        // Paper Moons (removed, Competitive) gets the walk-in back; meanwhile the walk-in joins Corner Crew
        $this->messageBus->dispatch(new RestoreLeagueEntrant(LeagueFixture::ENTRANT_PAPER_MOONS, LeagueFixture::LEAGUE_PAIRS));
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_PAPER_MOONS));
        $this->clear();
        $this->messageBus->dispatch(new RemoveLeagueEntrant(LeagueFixture::ENTRANT_PAPER_MOONS, LeagueFixture::LEAGUE_PAIRS));
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_CORNER_CREW));
        $this->clear();

        try {
            $this->messageBus->dispatch(new RestoreLeagueEntrant(LeagueFixture::ENTRANT_PAPER_MOONS, LeagueFixture::LEAGUE_PAIRS));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::TWO_TEAMS_IN_DIVISION, $exception->reason);
            self::assertSame([LeagueFixture::PARTICIPANT_A_WALK_IN_1], $exception->participantIds);
            self::assertSame(409, $exception->getStatusCode());
        }

        self::assertNotNull($this->connection->fetchOne('SELECT removed_at FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_PAPER_MOONS]));
    }

    public function testADivisionChangeNeverGivesAPersonTwoTeamsOfADivision(): void
    {
        // Sam plays for Sky Pieces (Competitive) and Tea & Tiles (Relaxed) - Tea & Tiles cannot move to Competitive
        try {
            $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_TEA_AND_TILES, LeagueFixture::LEAGUE_PAIRS, 'Tea & Tiles', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, null, [LeagueFixture::TICKET_TEA_AND_TILES]));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::TWO_TEAMS_IN_DIVISION, $exception->reason);
            self::assertSame([LeagueFixture::PARTICIPANT_A_SUB_SAM], $exception->participantIds);
        }

        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $this->connection->fetchOne('SELECT division_id FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_TEA_AND_TILES]));
    }

    public function testAMergeMovesLinksEntryOverridesAndTicketsAndDeletesTheOther(): void
    {
        // Night Owls into Lazy Edges (both Relaxed)
        $this->messageBus->dispatch(new MergeLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::ENTRANT_NIGHT_OWLS, LeagueFixture::ENTRANT_LAZY_EDGES));

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_NIGHT_OWLS]));
        self::assertSame(['t-2002', 't-2003', 't-2004'], $this->tickets(LeagueFixture::ENTRANT_LAZY_EDGES));
        self::assertSame(LeagueFixture::ENTRANT_LAZY_EDGES, $this->connection->fetchOne('SELECT entrant_id FROM league_entrant_link WHERE participant_id = :id', ['id' => LeagueFixture::PARTICIPANT_B_OWLS_2]));
        self::assertSame(LeagueFixture::ENTRANT_LAZY_EDGES, $this->connection->fetchOne('SELECT entrant_id FROM league_entry_link WHERE id = :id', ['id' => LeagueFixture::ENTRY_LINK_OWLS_KIM]));

        // Into itself, into a removed team: refused
        try {
            $this->messageBus->dispatch(new MergeLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::ENTRANT_LAZY_EDGES, LeagueFixture::ENTRANT_LAZY_EDGES));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::DUPLICATE, $exception->reason);
        }

        try {
            $this->messageBus->dispatch(new MergeLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::ENTRANT_LAZY_EDGES, LeagueFixture::ENTRANT_PAPER_MOONS));
            self::fail('LeagueLinkRefused expected');
        } catch (LeagueLinkRefused $exception) {
            self::assertSame(LeagueLinkRefused::TEAM_REMOVED, $exception->reason);
        }
    }

    public function testAMergeOverAnEarlierRefusalKeepsTheLink(): void
    {
        // Owls' second player once said "Not Lazy Edges"; then the two teams turn out to be one
        $this->messageBus->dispatch(new UnlinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_B_OWLS_2, LeagueFixture::ENTRANT_LAZY_EDGES));
        $this->clear();
        $this->messageBus->dispatch(new MergeLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::ENTRANT_NIGHT_OWLS, LeagueFixture::ENTRANT_LAZY_EDGES));

        self::assertSame(
            [[LeagueFixture::ENTRANT_LAZY_EDGES, 'linked']],
            array_map(static fn (array $row): array => array_values($row), $this->connection->fetchAllAssociative('SELECT entrant_id, kind FROM league_entrant_link WHERE participant_id = :id', ['id' => LeagueFixture::PARTICIPANT_B_OWLS_2])),
        );
    }

    public function testAMergeAcrossDivisionsIsRefusedWhenAPersonWouldHaveTwoTeams(): void
    {
        // Tea & Tiles into Sky Pieces: Sam is linked to both - his own link to Sky Pieces stays, nothing conflicts
        $this->messageBus->dispatch(new MergeLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::ENTRANT_TEA_AND_TILES, LeagueFixture::ENTRANT_SKY_PIECES));
        self::assertSame([LeagueFixture::ENTRANT_SKY_PIECES], $this->connection->fetchFirstColumn('SELECT entrant_id FROM league_entrant_link WHERE participant_id = :id', ['id' => LeagueFixture::PARTICIPANT_A_SUB_SAM]));

        // The walk-in on Lazy Edges (Relaxed) and Corner Crew (Competitive): merging Lazy Edges into Blue Border would
        // give the walk-in two Competitive teams
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_LAZY_EDGES));
        $this->clear();
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::ENTRANT_CORNER_CREW));
        $this->clear();

        $this->expectException(LeagueLinkRefused::class);
        $this->messageBus->dispatch(new MergeLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::ENTRANT_LAZY_EDGES, LeagueFixture::ENTRANT_BLUE_BORDER));
    }

    public function testAnUpsertCreatesLateSignUpsRenamesAndNeverClearsTheOrganisersChoice(): void
    {
        // The organiser moved Night Owls to Competitive and left them without a side
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_NIGHT_OWLS, LeagueFixture::LEAGUE_PAIRS, 'Night Owls', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, null, [LeagueFixture::TICKET_NIGHT_OWLS]));

        $result = $this->upsert([
            new LeagueEntrantUpsert(['t-2002 ', 'T-2009'], 'The Night Owls', LeagueFixture::LEAGUE_DIVISION_RELAXED, LeagueFixture::LEAGUE_GROUP_NORTH),
            new LeagueEntrantUpsert([LeagueFixture::TICKET_LAZY_EDGES], 'Lazy Edges', LeagueFixture::LEAGUE_DIVISION_RELAXED),
            new LeagueEntrantUpsert(['T-3002'], 'Late Sign-up', LeagueFixture::LEAGUE_DIVISION_RELAXED, LeagueFixture::LEAGUE_GROUP_SOUTH),
            // A removed team's ticket: skipped and reported
            new LeagueEntrantUpsert([LeagueFixture::TICKET_PAPER_MOONS], 'Paper Moons', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
            // Tickets of two teams: skipped and reported
            new LeagueEntrantUpsert([LeagueFixture::TICKET_CORNER_CREW, LeagueFixture::TICKET_SKY_PIECES], 'Corner Sky', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
        ]);

        self::assertEquals(new LeagueEntrantsUpserted(1, 2, [LeagueFixture::TICKET_PAPER_MOONS], [LeagueFixture::TICKET_CORNER_CREW]), $result);
        self::assertSame(
            ['name' => 'The Night Owls', 'division_id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'group_id' => LeagueFixture::LEAGUE_GROUP_NORTH],
            $this->connection->fetchAssociative('SELECT name, division_id, group_id FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_NIGHT_OWLS]),
            'renamed; its division kept, its empty side filled',
        );
        self::assertSame(['t-2002', 't-2009'], $this->tickets(LeagueFixture::ENTRANT_NIGHT_OWLS), 'its new ticket added');
        self::assertSame(10, $this->rows('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame('Paper Moons', $this->connection->fetchOne('SELECT name FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_PAPER_MOONS]));
        self::assertNotNull($this->connection->fetchOne('SELECT removed_at FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_PAPER_MOONS]), 'never brought back');

        // A re-import duplicates nothing
        $this->clear();
        $this->upsert([new LeagueEntrantUpsert(['T-3002'], 'Late Sign-up', LeagueFixture::LEAGUE_DIVISION_RELAXED)], LeagueEntrantSource::Api);
        self::assertSame(10, $this->rows('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testARefusedUpsertChangesNothing(): void
    {
        $this->clear();

        try {
            $this->upsert([
                new LeagueEntrantUpsert([LeagueFixture::TICKET_CORNER_CREW], 'Renamed Crew'),
                new LeagueEntrantUpsert(['T-3003'], 'No division'),
            ]);
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::DIVISION_REQUIRED, $exception->reason);
        }

        self::assertSame('Corner Crew', $this->connection->fetchOne('SELECT name FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));

        foreach ([[['T-3004'], ['t-3004']], [[' '], ['T-3005']]] as [$first, $second]) {
            try {
                $this->upsert([
                    new LeagueEntrantUpsert($first, 'One', LeagueFixture::LEAGUE_DIVISION_RELAXED),
                    new LeagueEntrantUpsert($second, 'Two', LeagueFixture::LEAGUE_DIVISION_RELAXED),
                ]);
                self::fail('LeagueInputRefused expected');
            } catch (LeagueInputRefused $exception) {
                self::assertContains($exception->reason, [LeagueInputRefused::DUPLICATE, LeagueInputRefused::EMPTY]);
            }
        }
    }

    /**
     * @param list<LeagueEntrantUpsert> $rows
     */
    private function upsert(array $rows, LeagueEntrantSource $source = LeagueEntrantSource::Import): LeagueEntrantsUpserted
    {
        $result = $this->messageBus->dispatch(new UpsertLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, $rows, $source))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(LeagueEntrantsUpserted::class, $result);

        return $result;
    }

    /**
     * @return list<string>
     */
    private function tickets(string $entrantId): array
    {
        /** @var list<string> $tickets */
        $tickets = $this->connection->fetchFirstColumn('SELECT external_id FROM league_entrant_ticket WHERE entrant_id = :id ORDER BY external_id', ['id' => $entrantId]);

        return $tickets;
    }
}
