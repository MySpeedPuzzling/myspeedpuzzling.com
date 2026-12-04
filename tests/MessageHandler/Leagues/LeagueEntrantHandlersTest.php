<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueEntrantUpsert;

/**
 * AddLeagueEntrant, EditLeagueEntrant, RemoveLeagueEntrant, UpsertLeagueEntrants (docs/features/leagues/README.md
 * "Write model").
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

        $this->messageBus->dispatch(new AddLeagueEntrant($id, LeagueFixture::LEAGUE_PAIRS, ' Late Team ', LeagueFixture::LEAGUE_DIVISION_RELAXED, LeagueFixture::LEAGUE_GROUP_NORTH, ' T-3001 '));

        self::assertSame(
            ['name' => 'Late Team', 'division_id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'group_id' => LeagueFixture::LEAGUE_GROUP_NORTH, 'external_id' => 'T-3001', 'source' => 'manual'],
            $this->connection->fetchAssociative('SELECT name, division_id, group_id, external_id, source FROM league_entrant WHERE id = :id', ['id' => $id->toString()]),
        );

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

    public function testATicketIsUniquePerLeagueCaseAndSpacesIgnored(): void
    {
        try {
            $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_PAIRS, 'Copy', LeagueFixture::LEAGUE_DIVISION_RELAXED, externalId: ' t-1001'));
            self::fail('LeagueExternalIdTaken expected');
        } catch (LeagueExternalIdTaken $exception) {
            self::assertSame('t-1001', $exception->externalId);
        }

        // In another league it is free; the team's own ticket is free for it
        $this->messageBus->dispatch(new AddLeagueEntrant(Uuid::uuid7(), LeagueFixture::LEAGUE_RIVERBEND, 'Solo', externalId: 'T-1001'));
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS, 'Corner Crew', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, null, 'T-1001'));
        self::assertNull($this->connection->fetchOne('SELECT group_id FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));

        $this->expectException(LeagueExternalIdTaken::class);
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS, 'Corner Crew', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, null, 'T-1002'));
    }

    public function testATeamOfAnotherLeagueIsNotFound(): void
    {
        $this->expectException(LeagueEntrantNotFound::class);

        $this->messageBus->dispatch(new RemoveLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_RIVERBEND));
    }

    public function testRemovingATeamTakesItsLinksAndNoResult(): void
    {
        $entries = $this->count('SELECT COUNT(*) FROM competition_participant_round');
        self::assertSame(2, $this->count('SELECT COUNT(*) FROM league_entrant_link WHERE entrant_id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));

        $this->messageBus->dispatch(new RemoveLeagueEntrant(LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_PAIRS));

        self::assertSame(0, $this->count('SELECT COUNT(*) FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));
        self::assertSame(0, $this->count('SELECT COUNT(*) FROM league_entrant_link WHERE entrant_id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));
        self::assertSame($entries, $this->count('SELECT COUNT(*) FROM competition_participant_round'));
    }

    public function testAnUpsertCreatesLateSignUpsRenamesAndNeverClearsTheOrganisersChoice(): void
    {
        // The organiser moved Night Owls to Competitive and took them off their side
        $this->messageBus->dispatch(new EditLeagueEntrant(LeagueFixture::ENTRANT_NIGHT_OWLS, LeagueFixture::LEAGUE_PAIRS, 'Night Owls', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, null, LeagueFixture::TICKET_NIGHT_OWLS));

        $this->messageBus->dispatch(new UpsertLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueEntrantUpsert('t-2002 ', 'The Night Owls', LeagueFixture::LEAGUE_DIVISION_RELAXED, LeagueFixture::LEAGUE_GROUP_NORTH),
            new LeagueEntrantUpsert(LeagueFixture::TICKET_LAZY_EDGES, 'Lazy Edges', LeagueFixture::LEAGUE_DIVISION_RELAXED),
            new LeagueEntrantUpsert('T-3002', 'Late Sign-up', LeagueFixture::LEAGUE_DIVISION_RELAXED, LeagueFixture::LEAGUE_GROUP_SOUTH),
        ]));

        self::assertSame(
            ['name' => 'The Night Owls', 'division_id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'group_id' => LeagueFixture::LEAGUE_GROUP_NORTH, 'external_id' => LeagueFixture::TICKET_NIGHT_OWLS],
            $this->connection->fetchAssociative('SELECT name, division_id, group_id, external_id FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_NIGHT_OWLS]),
            'renamed; its division kept, its empty side filled, its ticket as it was',
        );
        self::assertSame(7, $this->count('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame('import', $this->connection->fetchOne('SELECT source FROM league_entrant WHERE external_id = :ticket', ['ticket' => 'T-3002']));

        // A re-import duplicates nothing
        $this->messageBus->dispatch(new UpsertLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, [new LeagueEntrantUpsert('T-3002', 'Late Sign-up', LeagueFixture::LEAGUE_DIVISION_RELAXED)], LeagueEntrantSource::Api));
        self::assertSame(7, $this->count('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testARefusedUpsertChangesNothing(): void
    {
        $this->clear();

        try {
            $this->messageBus->dispatch(new UpsertLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, [
                new LeagueEntrantUpsert(LeagueFixture::TICKET_CORNER_CREW, 'Renamed Crew'),
                new LeagueEntrantUpsert('T-3003', 'No division'),
            ]));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::DIVISION_REQUIRED, $exception->reason);
        }

        self::assertSame('Corner Crew', $this->connection->fetchOne('SELECT name FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_CORNER_CREW]));

        $this->expectException(LeagueInputRefused::class);
        $this->messageBus->dispatch(new UpsertLeagueEntrants(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueEntrantUpsert('T-3004', 'One', LeagueFixture::LEAGUE_DIVISION_RELAXED),
            new LeagueEntrantUpsert('t-3004', 'Two', LeagueFixture::LEAGUE_DIVISION_RELAXED),
        ]));
    }
}
