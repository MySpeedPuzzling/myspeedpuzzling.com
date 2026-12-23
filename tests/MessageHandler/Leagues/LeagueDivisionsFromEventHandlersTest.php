<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\CompetitionDivision;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueDivisionSettings;
use SpeedPuzzling\Web\Message\SetLeagueEventDivisions;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionLinks;
use SpeedPuzzling\Web\Services\Leagues\LeagueEventDivisionMapping;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeagueNamedItem;

/**
 * Divisions from the event (docs/features/leagues/moving-divisions.md Part 1): switching the setting on (refused while a
 * person plays for teams of two divisions), the events' divisions mapped by name, the mapping set by hand, short marks.
 * The Brookfield pairs league has Competitive and Relaxed; Sam is linked to Sky Pieces (Competitive) and Tea & Tiles
 * (Relaxed).
 */
final class LeagueDivisionsFromEventHandlersTest extends LeagueHandlerTestCase
{
    public function testSwitchingOnIsRefusedWhileSomebodyPlaysForTeamsOfTwoDivisions(): void
    {
        try {
            $this->messageBus->dispatch(new SetLeagueDivisionSettings(LeagueFixture::LEAGUE_PAIRS, LeagueDivisionsFrom::Event));
            self::fail('A person with teams in two divisions must be refused');
        } catch (LeagueLinkRefused $refused) {
            self::assertSame(LeagueLinkRefused::TEAMS_IN_SEVERAL_DIVISIONS, $refused->reason);
            self::assertSame([LeagueFixture::PARTICIPANT_A_SUB_SAM], $refused->participantIds);
            self::assertSame(409, $refused->getStatusCode());
        }

        $this->clear();
        self::assertFalse(self::getContainer()->get(LeagueRepository::class)->get(LeagueFixture::LEAGUE_PAIRS)->divisionsFromEvent());

        // The settings form saves the rules too: the same check
        try {
            $league = self::getContainer()->get(LeagueRepository::class)->get(LeagueFixture::LEAGUE_PAIRS);
            $this->messageBus->dispatch(new EditLeague(
                leagueId: LeagueFixture::LEAGUE_PAIRS,
                name: $league->name,
                description: $league->description,
                category: $league->category,
                rules: $league->rules()->withDivisionSettings(LeagueDivisionsFrom::Event, LeagueDivisionTables::PlayedHere),
            ));
            self::fail('EditLeague must refuse it as well');
        } catch (LeagueLinkRefused $refused) {
            self::assertSame(LeagueLinkRefused::TEAMS_IN_SEVERAL_DIVISIONS, $refused->reason);
        }
    }

    /**
     * Not only an explicit link: Sam (linked to Tea & Tiles, Relaxed) is Sky Pieces (Competitive) through its ticket, or
     * through the same MSP player as Ava, whose ticket is Sky Pieces' - then Ava is Tea & Tiles too, both named. A
     * substitute link counts (as for explicit links): Sam standing in for Sky Pieces with Tea & Tiles' ticket.
     *
     * @param list<string> $named
     */
    #[DataProvider('throughTicketOrPlayer')]
    public function testSwitchingOnIsRefusedForSomebodyResolvingToTeamsOfTwoDivisions(string $how, array $named): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $sam = $entityManager->find(CompetitionParticipant::class, LeagueFixture::PARTICIPANT_A_SUB_SAM);
        self::assertNotNull($sam);
        $dropped = $entityManager->find(LeagueEntrantLink::class, $how === 'substitute' ? LeagueFixture::LINK_SAM_TEA : LeagueFixture::LINK_SUB_SAM);
        self::assertNotNull($dropped);
        $entityManager->remove($dropped);

        if ($how === 'substitute') {
            $sam->updateExternalId(LeagueFixture::TICKET_TEA_AND_TILES);
        } elseif ($how === 'ticket') {
            $sam->updateExternalId(LeagueFixture::TICKET_SKY_PIECES);
        } else {
            $ava = $entityManager->find(CompetitionParticipant::class, LeagueFixture::PARTICIPANT_A_SKY_1);
            $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
            self::assertNotNull($ava);
            self::assertNotNull($player);
            $ava->connect($player, new DateTimeImmutable('2026-01-01'));
            $sam->connect($player, new DateTimeImmutable('2026-01-01'));
        }

        $entityManager->flush();
        // Only the explicit links: nobody has teams of two divisions
        self::assertSame([], self::getContainer()->get(LeagueDivisionLinks::class)->teamsInSeveralDivisions(self::getContainer()->get(LeagueRepository::class)->get(LeagueFixture::LEAGUE_PAIRS)));

        try {
            $this->messageBus->dispatch(new SetLeagueDivisionSettings(LeagueFixture::LEAGUE_PAIRS, LeagueDivisionsFrom::Event));
            self::fail('A person who is a team of two divisions must be refused');
        } catch (LeagueLinkRefused $refused) {
            self::assertSame(LeagueLinkRefused::TEAMS_IN_SEVERAL_DIVISIONS, $refused->reason);
            self::assertSame($named, $refused->participantIds);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function throughTicketOrPlayer(): iterable
    {
        yield 'the ticket' => ['ticket', [LeagueFixture::PARTICIPANT_A_SUB_SAM]];
        yield 'the same MSP player' => ['player', [LeagueFixture::PARTICIPANT_A_SKY_1, LeagueFixture::PARTICIPANT_A_SUB_SAM]];
        yield 'a substitute link and the ticket' => ['substitute', [LeagueFixture::PARTICIPANT_A_SUB_SAM]];
    }

    public function testSwitchingOnMapsTheEventsDivisionsByNameOrShortLabel(): void
    {
        $this->forgetSamsTeaLink();
        [$competitive, $relaxed, $juniors] = $this->eventDivisions(['COMPETITIVE  ' => 'Comp', 'Open' => 'relaxed', 'Juniors' => null]);

        $this->messageBus->dispatch(new SetLeagueDivisionSettings(LeagueFixture::LEAGUE_PAIRS, LeagueDivisionsFrom::Event, LeagueDivisionTables::NowAll));
        $this->clear();

        $league = self::getContainer()->get(LeagueRepository::class)->get(LeagueFixture::LEAGUE_PAIRS);
        self::assertTrue($league->divisionsFromEvent());
        self::assertSame(['divisionsFrom' => 'event', 'divisionTables' => 'now_all'], array_intersect_key($league->rules, array_flip(['divisionsFrom', 'divisionTables'])));
        // The name ignoring case and spaces, the short label against the name; nothing for Juniors
        self::assertSame([
            $competitive => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE,
            $relaxed => LeagueFixture::LEAGUE_DIVISION_RELAXED,
        ], $this->mapping());
        self::assertNotContains($juniors, array_keys($this->mapping()));
        // A league division without a short mark takes the event division's
        self::assertSame('Comp', $this->connection->fetchOne('SELECT short_name FROM league_division WHERE id = :id', ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]));

        // By hand: Juniors plays in Relaxed, Open in none
        $this->messageBus->dispatch(new SetLeagueEventDivisions(LeagueFixture::LEAGUE_PAIRS, [$juniors => LeagueFixture::LEAGUE_DIVISION_RELAXED, $relaxed => null]));
        self::assertSame([
            $competitive => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE,
            $juniors => LeagueFixture::LEAGUE_DIVISION_RELAXED,
        ], $this->mapping());

        // A person is one team for the whole league now: linking to a team of another division moves the link
        $this->messageBus->dispatch(new LinkLeagueParticipant(LeagueFixture::LEAGUE_PAIRS, LeagueFixture::PARTICIPANT_A_SUB_SAM, LeagueFixture::ENTRANT_TEA_AND_TILES));
        self::assertSame(
            [LeagueFixture::ENTRANT_TEA_AND_TILES],
            $this->connection->fetchFirstColumn("SELECT entrant_id FROM league_entrant_link WHERE league_id = :league AND participant_id = :sam AND kind = 'linked'", ['league' => LeagueFixture::LEAGUE_PAIRS, 'sam' => LeagueFixture::PARTICIPANT_A_SUB_SAM]),
        );

        // Switching back is always allowed and keeps the mapping for later
        $this->messageBus->dispatch(new SetLeagueDivisionSettings(LeagueFixture::LEAGUE_PAIRS, LeagueDivisionsFrom::Team));
        $this->clear();
        self::assertFalse(self::getContainer()->get(LeagueRepository::class)->get(LeagueFixture::LEAGUE_PAIRS)->divisionsFromEvent());
        self::assertCount(2, $this->mapping());
    }

    public function testASettingsSaveRefusedForAnotherReasonMapsNothing(): void
    {
        $this->forgetSamsTeaLink();
        $this->eventDivisions(['Competitive' => 'Comp', 'Relaxed' => null]);
        $league = self::getContainer()->get(LeagueRepository::class)->get(LeagueFixture::LEAGUE_PAIRS);

        try {
            $this->messageBus->dispatch(new EditLeague(
                leagueId: LeagueFixture::LEAGUE_PAIRS,
                name: $league->name,
                description: $league->description,
                category: $league->category,
                rules: $league->rules()->withDivisionSettings(LeagueDivisionsFrom::Event, LeagueDivisionTables::PlayedHere),
                slug: LeagueFixture::LEAGUE_RIVERBEND_SLUG,
            ));
            self::fail('A taken address must refuse the save');
        } catch (LeagueSlugTaken) {
        }

        // A later write of the same request flushes whatever the refused handler left in the unit of work
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame([], $this->mapping(), 'the mapping is filled only once nothing else can refuse');
        self::assertNull($this->connection->fetchOne('SELECT short_name FROM league_division WHERE id = :id', ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]));
    }

    public function testAnEventDivisionOfAnEventWithoutNightsOfTheLeagueIsRefused(): void
    {
        $this->expectException(LeagueInputRefused::class);
        $this->messageBus->dispatch(new SetLeagueEventDivisions(LeagueFixture::LEAGUE_PAIRS, [Uuid::uuid7()->toString() => LeagueFixture::LEAGUE_DIVISION_RELAXED]));
    }

    public function testShortMarksAreSavedWithTheDivisionsAndAMatchingNewDivisionTakesItsEventDivisions(): void
    {
        [, , $juniors] = $this->eventDivisions(['Competitive' => null, 'Relaxed' => null, 'Juniors' => 'JR']);

        $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'Competitive', '  Comp  '),
            // Left out = kept
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_RELAXED, 'Relaxed'),
            new LeagueNamedItem(null, 'Juniors'),
        ], actingPlayerId: null));
        $this->clear();

        self::assertSame('Comp', $this->connection->fetchOne('SELECT short_name FROM league_division WHERE id = :id', ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]));
        self::assertNull($this->connection->fetchOne('SELECT short_name FROM league_division WHERE id = :id', ['id' => LeagueFixture::LEAGUE_DIVISION_RELAXED]));
        $juniorsDivision = $this->connection->fetchAssociative("SELECT id, short_name FROM league_division WHERE league_id = :league AND name = 'Juniors'", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsArray($juniorsDivision);
        // A plain (team mode) league: the mapping is made ready, no division of the league takes the event's mark
        self::assertNull($juniorsDivision['short_name']);
        self::assertSame($juniorsDivision['id'], $this->mapping()[$juniors] ?? null);
        self::assertCount(3, $this->mapping());

        // Switching on copies the marks over the mappings made before; one the organiser typed stays
        $this->forgetSamsTeaLink();
        $this->messageBus->dispatch(new SetLeagueDivisionSettings(LeagueFixture::LEAGUE_PAIRS, LeagueDivisionsFrom::Event));
        $this->clear();
        self::assertSame('JR', $this->connection->fetchOne('SELECT short_name FROM league_division WHERE id = :id', ['id' => $juniorsDivision['id']]));
        self::assertSame('Comp', $this->connection->fetchOne('SELECT short_name FROM league_division WHERE id = :id', ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]));

        // In event mode a division added later takes its event division's mark with the mapping
        [$seniors] = $this->eventDivisions(['Seniors' => 'SR']);
        $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'Competitive'),
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_RELAXED, 'Relaxed'),
            new LeagueNamedItem($juniorsDivision['id'], 'Juniors'),
            new LeagueNamedItem(null, 'Seniors'),
        ], actingPlayerId: null));
        $this->clear();
        $seniorsDivision = $this->connection->fetchAssociative("SELECT id, short_name FROM league_division WHERE league_id = :league AND name = 'Seniors'", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsArray($seniorsDivision);
        self::assertSame('SR', $seniorsDivision['short_name']);
        self::assertSame($seniorsDivision['id'], $this->mapping()[$seniors] ?? null);
    }

    public function testRemovingADivisionAndAddingOneOfTheSameNameMapsItsEventDivisionToTheNewOne(): void
    {
        [, , $juniors] = $this->eventDivisions(['Competitive' => null, 'Relaxed' => null, 'Juniors' => null]);
        $divisions = [
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'Competitive'),
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_RELAXED, 'Relaxed'),
        ];
        $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [...$divisions, new LeagueNamedItem(null, 'Juniors')], actingPlayerId: null));
        $this->clear();
        $old = $this->mapping()[$juniors] ?? null;
        self::assertIsString($old);

        // One save: the old Juniors left out (removed), a new Juniors added
        $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [...$divisions, new LeagueNamedItem(null, 'Juniors')], actingPlayerId: null));
        $this->clear();

        $new = $this->connection->fetchOne("SELECT id FROM league_division WHERE league_id = :league AND name = 'Juniors'", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsString($new);
        self::assertNotSame($old, $new);
        self::assertSame($new, $this->mapping()[$juniors] ?? null);
        self::assertCount(3, $this->mapping());
    }

    public function testMatchingIsByOneDivisionOnly(): void
    {
        $divisions = [
            ['id' => 'a', 'name' => 'Gold', 'shortName' => 'G'],
            ['id' => 'b', 'name' => 'Silver', 'shortName' => 'S'],
            ['id' => 'c', 'name' => 'G', 'shortName' => null],
        ];

        self::assertSame('b', LeagueEventDivisionMapping::match($divisions, ' silver ', null));
        self::assertSame('b', LeagueEventDivisionMapping::match($divisions, 'Second tier', 'S'));
        self::assertNull(LeagueEventDivisionMapping::match($divisions, 'G', null), 'Gold by its mark and the division called G: not sure');
        self::assertNull(LeagueEventDivisionMapping::match($divisions, 'Bronze', 'B'));
    }

    /**
     * Event divisions of the Maplewood event (Venue A, which holds the league's nights), in order.
     *
     * @param array<string, null|string> $names name => short label
     *
     * @return list<string> their ids
     */
    private function eventDivisions(array $names): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = self::getContainer()->get(CompetitionRepository::class)->get(LeagueFixture::VENUE_A);
        $ids = [];
        $position = 0;

        foreach ($names as $name => $shortName) {
            $division = new CompetitionDivision(Uuid::uuid7(), $competition, $name, new DateTimeImmutable('2026-01-01'), $shortName, ++$position);
            $entityManager->persist($division);
            $ids[] = $division->id->toString();
        }

        $entityManager->flush();

        return $ids;
    }

    /**
     * @return array<string, string> event division id => league division id
     */
    private function mapping(): array
    {
        /** @var array<string, string> $mapping */
        $mapping = $this->connection->fetchAllKeyValue('SELECT competition_division_id, league_division_id FROM league_division_event_division WHERE league_id = :league ORDER BY competition_division_id', ['league' => LeagueFixture::LEAGUE_PAIRS]);

        return $mapping;
    }

    private function forgetSamsTeaLink(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $link = $entityManager->find(LeagueEntrantLink::class, LeagueFixture::LINK_SAM_TEA);
        self::assertNotNull($link);
        $entityManager->remove($link);
        $entityManager->flush();
    }
}
