<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ParticipantImport\Roster;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ImportLeagueRoster;
use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterImported;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTeamPlan;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantImportOperations;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\LeagueRosterPlanner;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\Roster\RosterFile;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A league roster (docs/features/leagues/roster-import.md "Into a league") on the made-up Brookfield league: two venues,
 * two divisions. The orders shape has no title, so a new team's division and venue are asked; a known ticket keeps its
 * team and venue, a removed team's ticket is skipped; a re-import duplicates nothing; a stale preview writes nothing;
 * the preview's counts are what the confirm does.
 */
final class LeagueRosterImportTest extends KernelTestCase
{
    private const string LEAGUE = LeagueFixture::LEAGUE_PAIRS;

    private LeagueRosterPlanner $planner;
    private GetLeagueRosterTargets $targets;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->planner = self::getContainer()->get(LeagueRosterPlanner::class);
        $this->targets = self::getContainer()->get(GetLeagueRosterTargets::class);
        $this->database = self::getContainer()->get(Connection::class);
        // Mid-season: weeks 1-3 are over, weeks 4 and 5 still to come - a late team joins those two
        LeagueFixture::reopenWeeks($this->database, 4, 5);
    }

    public function testWithoutATitleANewTeamsDivisionAndVenueAreAsked(): void
    {
        $plan = $this->plan(self::roster());

        self::assertSame(LeagueRosterTeamPlan::KNOWN, $plan->teams[0]->status);
        self::assertSame(LeagueFixture::VENUE_A, $plan->teams[0]->eventId, 'A known ticket stays at its venue');
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $plan->teams[0]->divisionId);
        self::assertSame(LeagueRosterTeamPlan::REMOVED, $plan->teams[1]->status);
        self::assertSame(LeagueRosterTeamPlan::NEEDS_CHOICE, $plan->teams[2]->status);
        self::assertSame(['Paper Moons'], [$plan->teams[1]->knownName]);

        $plan = $this->plan(self::roster(), self::lateTeamAtVenueB());

        self::assertSame(LeagueRosterTeamPlan::NEW, $plan->teams[2]->status);
        self::assertSame([LeagueFixture::round('b', 'relaxed', 4), LeagueFixture::round('b', 'relaxed', 5)], $plan->teams[2]->rounds, 'A late team: the weeks of the venue in the division still to come');
        self::assertSame(4, $plan->teams[2]->joinsFromWeek);
        self::assertNull($plan->teams[0]->joinsFromWeek, 'A known team is no late sign-up');
        self::assertCount(2, $plan->upserts);
        self::assertSame(['T-1004'], $plan->skippedRemoved());
    }

    public function testATitleNamingTheDivisionAndTheVenuesWeekdayNeedsNoChoice(): void
    {
        $targets = $this->targets->byId(self::LEAGUE);
        $venueB = $targets->event(LeagueFixture::VENUE_B);
        self::assertNotNull($venueB);
        $weekday = $venueB->rounds[0]->weekday;
        self::assertNotNull($weekday);
        $dayName = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'][$weekday];

        $plan = $this->plan(new RosterTable(teams: [new RosterTeam(2, 'T-3001', 'T-3001', 'Rory Sample', 'Edge Lords', title: $dayName . ' Night - Competitive')], hasTitle: true));

        self::assertSame(LeagueRosterTeamPlan::NEW, $plan->teams[0]->status);
        self::assertSame([LeagueFixture::VENUE_B, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE], [$plan->teams[0]->eventId, $plan->teams[0]->divisionId]);
    }

    public function testTheConfirmDoesWhatThePreviewSaidAndAReImportDuplicatesNothing(): void
    {
        $roster = self::roster();
        $choices = self::lateTeamAtVenueB();
        $plan = $this->plan($roster, $choices);
        $teamsBefore = $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]);

        $imported = $this->confirm($roster, $choices, $plan);

        // The preview mirrors UpsertLeagueEntrants
        self::assertSame([$plan->count(LeagueRosterTeamPlan::NEW), $plan->count(LeagueRosterTeamPlan::KNOWN), ['T-1004']], [$imported->created, $imported->updated, $imported->skippedRemoved]);
        self::assertSame($teamsBefore + 1, $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]));
        self::assertSame(
            [LeagueFixture::LEAGUE_DIVISION_RELAXED, 'Late Bloomers'],
            array_values((array) $this->database->fetchAssociative("SELECT e.division_id, e.name FROM league_entrant e INNER JOIN league_entrant_ticket t ON t.entrant_id = e.id WHERE t.external_id = 't-3001'")),
        );
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM competition_team WHERE name = 'Late Bloomers' AND round_id IN (SELECT id FROM competition_round WHERE competition_id = ?)", [LeagueFixture::VENUE_B]));
        self::assertSame('T-3001', $this->database->fetchOne("SELECT external_id FROM competition_participant WHERE competition_id = ? AND name = 'Rory Sample'", [LeagueFixture::VENUE_B]));
        // The removed team stays removed and is entered nowhere
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM competition_participant WHERE name = 'Paper Moon Captain'"));

        $again = $this->plan($roster, $choices);
        self::assertSame(LeagueRosterTeamPlan::KNOWN, $again->teams[2]->status);
        self::assertSame(LeagueFixture::VENUE_B, $again->teams[2]->eventId, 'Found at its venue without the choice');

        foreach ($again->events as $event) {
            self::assertInstanceOf(ParticipantImportOperations::class, $event->plan->operations);
            self::assertTrue($event->plan->operations->isEmpty(), $event->event->name);
        }

        $this->confirm($roster, $choices, $again);
        self::assertSame($teamsBefore + 1, $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM competition_participant WHERE name = 'Rory Sample'"));
    }

    public function testALatePartnerFillsTheCaptainOnlyPair(): void
    {
        $choices = self::lateTeamAtVenueB();
        $captainOnly = self::roster();
        $first = $this->plan($captainOnly, $choices);
        self::assertSame(1, $first->captainOnly(), 'Late Bloomers only');
        $this->confirm($captainOnly, $choices, $first);

        $withPartner = self::roster(partner: 'Sky Demo');
        $plan = $this->plan($withPartner, $choices);
        self::assertSame(0, $plan->captainOnly());
        $this->confirm($withPartner, $choices, $plan);

        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id INNER JOIN competition_team ct ON ct.id = cpr.team_id WHERE cp.name = 'Sky Demo' AND ct.name = 'Late Bloomers'"));
    }

    public function testAStalePreviewWritesNothing(): void
    {
        $roster = self::roster();
        $choices = self::lateTeamAtVenueB();
        $plan = $this->plan($roster, $choices);
        $teamsBefore = $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]);

        // Meanwhile the organiser renamed a team
        $this->database->executeStatement('UPDATE league_entrant SET name = ? WHERE id = ?', ['Corner Crew Deluxe', LeagueFixture::ENTRANT_CORNER_CREW]);

        try {
            $this->confirm($roster, $choices, $plan);
            self::fail('A stale preview must be refused');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(ParticipantImportPreviewStale::class, $e->getPrevious());
        } catch (ParticipantImportPreviewStale) {
        }

        self::ensureKernelShutdown();
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        self::assertSame($teamsBefore, self::number($database->fetchOne('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE])));
        self::assertSame(0, self::number($database->fetchOne("SELECT COUNT(*) FROM competition_participant WHERE name = 'Rory Sample'")));
    }

    /**
     * Review 3: what the league would refuse is said on the team's row before Confirm, and only that team is left out.
     */
    public function testATeamTheLeagueWouldRefuseIsLeftOutWithItsReason(): void
    {
        $plan = $this->plan(new RosterTable(teams: [
            ...self::roster()->teams,
            new RosterTeam(5, 'T-3002', 'T-3002', '', ''),
            new RosterTeam(6, 'T-3003', 'T-3003', 'Ivy Sample', str_repeat('x', 256)),
        ], hasPartner: true), self::lateTeamAtVenueB());

        self::assertSame([LeagueRosterTeamPlan::REFUSED, LeagueRosterTeamPlan::REFUSED], [$plan->teams[3]->status, $plan->teams[4]->status]);
        self::assertSame([LeagueRosterTeamPlan::NO_NAME, LeagueRosterTeamPlan::NAME_TOO_LONG], [$plan->teams[3]->refusal, $plan->teams[4]->refusal]);
        self::assertCount(2, $plan->upserts, 'Corner Crew and Late Bloomers only');
        self::assertTrue($plan->canBeApplied());
    }

    /**
     * Review 9: an order of several tickets whose known team changed its name waits for the organiser's confirmation.
     */
    public function testAnOrderWhoseTeamsSwappedNamesIsConfirmedFirst(): void
    {
        $order = LeagueFixture::TICKET_CORNER_CREW;
        $roster = new RosterTable(teams: [
            new RosterTeam(2, $order, $order, 'Mia Hollow', 'Edge Lords', partner: 'Noah Hollow'),
            new RosterTeam(3, $order . '-2', $order, 'Rory Sample', 'Corner Crew'),
        ], hasPartner: true);
        $choices = ['teams' => [strtolower($order) . '-2' => ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'event' => LeagueFixture::VENUE_B]]];

        $plan = $this->plan($roster, $choices);
        self::assertSame([LeagueRosterTeamPlan::NEEDS_CHOICE, LeagueRosterTeamPlan::NEEDS_CHOICE], [$plan->teams[0]->status, $plan->teams[1]->status]);
        self::assertSame([$order], $plan->ordersToConfirm());
        self::assertSame([], $plan->upserts);

        $plan = $this->plan($roster, [...$choices, 'orders' => [strtolower($order) => 'confirmed']]);
        self::assertSame([LeagueRosterTeamPlan::KNOWN, LeagueRosterTeamPlan::NEW], [$plan->teams[0]->status, $plan->teams[1]->status]);
        self::assertSame([], $plan->ordersToConfirm());
    }

    /**
     * One transaction (review 5): a venue that fails after another venue was written leaves both untouched.
     */
    public function testAVenueFailingRollsBackTheVenueWrittenBeforeIt(): void
    {
        $roster = new RosterTable(teams: [
            ...self::roster()->teams,
            new RosterTeam(5, 'T-3002', 'T-3002', 'Ivy Sample', 'Night Owls'),
        ], hasPartner: true);
        $choices = ['teams' => [
            't-3001' => ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'event' => LeagueFixture::VENUE_B],
            't-3002' => ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'event' => LeagueFixture::VENUE_A],
        ]];
        $plan = $this->plan($roster, $choices);
        self::assertSame([LeagueFixture::VENUE_A, LeagueFixture::VENUE_B], array_map(static fn ($event): string => $event->event->id, $plan->events), 'Venue A is written first');
        $teamsBefore = $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]);

        // Venue B refuses its new participant - after venue A has written Ivy Sample
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getEventManager()->addEventListener(Events::prePersist, new class {
            public function prePersist(PrePersistEventArgs $event): void
            {
                $entity = $event->getObject();

                if ($entity instanceof CompetitionParticipant && $entity->competition->id->toString() === LeagueFixture::VENUE_B) {
                    throw new \RuntimeException('venue B fails');
                }
            }
        });

        try {
            $this->confirm($roster, $choices, $plan);
            self::fail('Venue B must fail');
        } catch (HandlerFailedException $e) {
            self::assertStringContainsString('venue B fails', $e->getMessage());
        } catch (\RuntimeException $e) {
            self::assertSame('venue B fails', $e->getMessage());
        }

        self::ensureKernelShutdown();
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        self::assertSame(0, self::number($database->fetchOne("SELECT COUNT(*) FROM competition_participant WHERE name = 'Ivy Sample'")), 'Venue A rolled back');
        self::assertSame($teamsBefore, self::number($database->fetchOne('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE])));
    }

    /**
     * J16: one event holding two places on the same weekday (the nights carry their place and side) - a team is entered
     * only into its own place's nights, and plays for that place's side
     */
    public function testTwoPlacesOfOneEventOnTheSameWeekdayKeepTheirOwnNights(): void
    {
        $this->placeVenueA();
        $targets = $this->targets->byId(self::LEAGUE);
        $venueA = $targets->event(LeagueFixture::VENUE_A);
        self::assertNotNull($venueA);
        self::assertSame(['Taproom Front', 'Taproom Back'], $venueA->places());
        self::assertCount(1, array_unique(array_map(static fn ($round): null|int => $round->weekday, array_filter($venueA->rounds, static fn ($round): bool => $round->makeUp === false))), 'Both places play on the same weekday');
        self::assertSame([LeagueFixture::VENUE_A . '|taproom front', LeagueFixture::VENUE_A . '|taproom back', LeagueFixture::VENUE_B], array_column($targets->venues(), 'id'));

        $plan = $this->plan(new RosterTable(teams: [
            new RosterTeam(2, 'T-4001', 'T-4001', 'Ada Sample', 'Front Runners', title: 'Taproom Front - Competitive'),
            new RosterTeam(3, 'T-4002', 'T-4002', 'Bo Sample', 'Back Benchers', title: 'Taproom Back - Relaxed'),
            // A team chosen at the event alone, without its place: asked, never entered into both places' nights
            new RosterTeam(4, 'T-4003', 'T-4003', 'Cy Sample', 'Undecided', title: 'Relaxed'),
        ], hasTitle: true), ['teams' => ['t-4003' => ['event' => LeagueFixture::VENUE_A]]]);

        $front = $plan->teams[0];
        self::assertSame([LeagueRosterTeamPlan::NEW, LeagueFixture::VENUE_A, 'Taproom Front', LeagueFixture::LEAGUE_GROUP_NORTH], [$front->status, $front->eventId, $front->place, $front->sideId]);
        self::assertSame($this->nightsAt('Taproom Front'), $front->rounds);
        $back = $plan->teams[1];
        self::assertSame([LeagueRosterTeamPlan::NEW, LeagueFixture::VENUE_A, 'Taproom Back', LeagueFixture::LEAGUE_GROUP_SOUTH], [$back->status, $back->eventId, $back->place, $back->sideId]);
        self::assertSame($this->nightsAt('Taproom Back'), $back->rounds);
        self::assertCount(2, $back->rounds, 'A late team: weeks 4 and 5, still to come');
        self::assertSame([], array_intersect($front->rounds, $back->rounds));
        self::assertSame(LeagueRosterTeamPlan::NEEDS_CHOICE, $plan->teams[2]->status);
        self::assertSame([], $plan->teams[2]->rounds);

        // The place chosen for it: its place's nights only
        $plan = $this->plan(new RosterTable(teams: [new RosterTeam(4, 'T-4003', 'T-4003', 'Cy Sample', 'Undecided', title: 'Relaxed')], hasTitle: true), ['teams' => ['t-4003' => ['event' => LeagueFixture::VENUE_A . '|taproom back']]]);
        self::assertSame([LeagueRosterTeamPlan::NEW, 'Taproom Back', LeagueFixture::LEAGUE_GROUP_SOUTH], [$plan->teams[0]->status, $plan->teams[0]->place, $plan->teams[0]->sideId]);
        self::assertSame($this->nightsAt('Taproom Back'), $plan->teams[0]->rounds);
    }

    /**
     * A night without a place (or a make-up) in an event holding places is no venue of its own; a re-import keeps a team at
     * the place of the nights it is entered in - also against a title naming another place; a known team keeps its own
     * side at a place of another side
     */
    public function testPlacesSurviveAReImportAndNightsWithoutAPlaceAreNoVenue(): void
    {
        $this->placeVenueA();
        // One regular night of Taproom Front loses its place (a night added on the weeks page without one)
        $unplaced = LeagueFixture::round('a', 'competitive', 5);
        $this->database->executeStatement('UPDATE league_week_round SET place = NULL WHERE round_id = :round', ['round' => $unplaced]);
        $targets = $this->targets->byId(self::LEAGUE);
        self::assertSame([LeagueFixture::VENUE_A . '|taproom front', LeagueFixture::VENUE_A . '|taproom back', LeagueFixture::VENUE_B], array_column($targets->venues(), 'id'), 'No venue of the event alone');

        $roster = new RosterTable(teams: [new RosterTeam(2, 'T-4002', 'T-4002', 'Bo Sample', 'Back Benchers', title: 'Taproom Back - Relaxed')], hasTitle: true);
        $plan = $this->plan($roster);
        self::assertSame('Taproom Back', $plan->teams[0]->place);
        $this->confirm($roster, [], $plan);

        // Re-imported with a title naming the other place: it stays at the place it is entered at
        $again = $this->plan(new RosterTable(teams: [new RosterTeam(2, 'T-4002', 'T-4002', 'Bo Sample', 'Back Benchers', title: 'Taproom Front - Relaxed')], hasTitle: true));
        self::assertSame([LeagueRosterTeamPlan::KNOWN, LeagueFixture::VENUE_A, 'Taproom Back', LeagueFixture::LEAGUE_GROUP_SOUTH], [$again->teams[0]->status, $again->teams[0]->eventId, $again->teams[0]->place, $again->teams[0]->sideId]);
        self::assertSame($this->nightsAt('Taproom Back'), $again->teams[0]->rounds);
        // ... and so against a stale choice of the other place
        $front = LeagueFixture::VENUE_A . '|taproom front';
        $chosen = $this->plan(new RosterTable(teams: [new RosterTeam(2, 'T-4002', 'T-4002', 'Bo Sample', 'Back Benchers', title: 'Taproom Back - Relaxed')], hasTitle: true), ['teams' => ['t-4002' => ['event' => $front]]]);
        self::assertSame('Taproom Back', $chosen->teams[0]->place);

        // A known team with a side of its own keeps it at a place of the other side
        $this->database->executeStatement("UPDATE league_entrant SET group_id = :north WHERE id = (SELECT entrant_id FROM league_entrant_ticket WHERE external_id = 't-4002')", ['north' => LeagueFixture::LEAGUE_GROUP_NORTH]);
        $own = $this->plan($roster);
        self::assertSame(['Taproom Back', LeagueFixture::LEAGUE_GROUP_NORTH], [$own->teams[0]->place, $own->teams[0]->sideId]);
    }

    public function testTheLongestPlaceNamedInTheTitleWins(): void
    {
        $this->database->executeStatement(
            "UPDATE league_week_round lwr SET place = CASE WHEN lwr.league_division_id = :competitive THEN 'Harbour Hall' ELSE 'HARBOUR  hall annex' END
             FROM competition_round cr WHERE cr.id = lwr.round_id AND cr.competition_id = :venue",
            ['competitive' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'venue' => LeagueFixture::VENUE_A],
        );
        $plan = $this->plan(new RosterTable(teams: [new RosterTeam(2, 'T-4005', 'T-4005', 'Di Sample', 'Annex Ants', title: 'Harbour Hall Annex - Relaxed')], hasTitle: true));
        self::assertSame([LeagueRosterTeamPlan::NEW, 'HARBOUR  hall annex'], [$plan->teams[0]->status, $plan->teams[0]->place]);
    }

    /**
     * A registration site's participant list uploaded alone (one row per captain, League = the ticket type, no order
     * number): the choices per League value give its teams their division and venue, a League naming a venue's weekday
     * ("Tuesdays") and a division needs none; a re-import of the same file updates, never duplicates; city, state and
     * phone reach nothing stored.
     */
    public function testAParticipantListPreviewsPerLeagueValueAndAReImportDuplicatesNothing(): void
    {
        $targets = $this->targets->byId(self::LEAGUE);
        $venueB = $targets->event(LeagueFixture::VENUE_B);
        self::assertNotNull($venueB);
        $weekday = $venueB->rounds[0]->weekday;
        self::assertNotNull($weekday);
        $day = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'][$weekday];
        $atVenueB = $day . 's - Team of 2-Competitive Division';
        $undecided = 'Team of 2 - Open Division';

        $roster = RosterJoinTest::join()->join([new RosterFile('Exported Data.xlsx', new ParticipantSheet(
            ['Name', 'League', 'First Name', 'Last Name', 'Email', 'City', 'State', 'Cell Phone', 'Team Name'],
            [
                2 => ['Quinn Sample', $atVenueB, 'Quinn', 'Sample', 'quinn@example.com', 'Springfield', 'Illinois', '555-0301', 'Quick Quokkas'],
                3 => ['Reese Demo', $undecided, 'Reese', 'Demo', 'reese@example.com', 'Shelbyville', 'Wisconsin', '555-0302', 'Rapid Ravens'],
                4 => ['Sky Example', $undecided, 'Sky', 'Example', '', 'Ogdenville', 'Minnesota', '555-0303', 'Swift Swans'],
            ],
        ))]);
        self::assertSame([], $roster->errors);

        // The teams come sorted by their tickets: found by captain
        $of = static function (LeagueRosterPlan $plan, string $captain): LeagueRosterTeamPlan {
            foreach ($plan->teams as $team) {
                if ($team->team->captain === $captain) {
                    return $team;
                }
            }

            self::fail($captain);
        };

        $plan = $this->plan($roster);
        $quinn = $of($plan, 'Quinn Sample');
        self::assertSame([LeagueRosterTeamPlan::NEW, LeagueFixture::VENUE_B, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE], [$quinn->status, $quinn->eventId, $quinn->divisionId], 'The weekday and the division read from the League');
        self::assertSame([LeagueRosterTeamPlan::NEEDS_CHOICE, LeagueRosterTeamPlan::NEEDS_CHOICE], [$of($plan, 'Reese Demo')->status, $of($plan, 'Sky Example')->status]);

        // One choice for the League value: both of its teams
        $choices = ['tickets' => [ColumnMapping::ticketKey($undecided) => ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'event' => LeagueFixture::VENUE_A]]];
        $plan = $this->plan($roster, $choices);
        foreach (['Reese Demo', 'Sky Example'] as $captain) {
            $team = $of($plan, $captain);
            self::assertSame([LeagueRosterTeamPlan::NEW, LeagueFixture::VENUE_A, LeagueFixture::LEAGUE_DIVISION_RELAXED], [$team->status, $team->eventId, $team->divisionId], $captain);
        }

        $teamsBefore = $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]);
        $imported = $this->confirm($roster, $choices, $plan);
        self::assertSame([3, 0], [$imported->created, $imported->updated]);
        self::assertSame($teamsBefore + 3, $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]));
        self::assertSame('Quinn Sample', $this->database->fetchOne('SELECT name FROM competition_participant WHERE competition_id = ? AND external_id = ?', [LeagueFixture::VENUE_B, $quinn->team->externalId]));

        // The same file again (another export of it): every team known, nothing written twice
        $again = $this->plan($roster, $choices);
        self::assertSame([LeagueRosterTeamPlan::KNOWN, LeagueRosterTeamPlan::KNOWN, LeagueRosterTeamPlan::KNOWN], array_map(static fn (LeagueRosterTeamPlan $team): string => $team->status, $again->teams));
        $imported = $this->confirm($roster, $choices, $again);
        self::assertSame([0, 3], [$imported->created, $imported->updated]);
        self::assertSame($teamsBefore + 3, $this->rowCount('SELECT COUNT(*) FROM league_entrant WHERE league_id = ?', [self::LEAGUE]));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM competition_participant WHERE name = 'Reese Demo'"));

        // City, state and phone: nowhere stored
        foreach (['competition_participant', 'league_entrant', 'league_entrant_ticket', 'competition_team'] as $table) {
            self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM {$table} t WHERE t::text ~ '555-030|Springfield|Shelbyville|Ogdenville|Illinois|Wisconsin|Minnesota'"), $table);
        }
    }

    private function placeVenueA(): void
    {
        $this->database->executeStatement(
            "UPDATE league_week_round lwr SET place = CASE WHEN lwr.league_division_id = :competitive THEN 'Taproom Front' ELSE 'Taproom Back' END,
                league_group_id = CASE WHEN lwr.league_division_id = :competitive THEN CAST(:north AS uuid) ELSE CAST(:south AS uuid) END
             FROM competition_round cr WHERE cr.id = lwr.round_id AND cr.competition_id = :venue",
            ['competitive' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'north' => LeagueFixture::LEAGUE_GROUP_NORTH, 'south' => LeagueFixture::LEAGUE_GROUP_SOUTH, 'venue' => LeagueFixture::VENUE_A],
        );
    }

    /**
     * The place's nights still to come (setUp reopens weeks 4 and 5) - what a late team joins
     *
     * @return list<string>
     */
    private function nightsAt(string $place): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT lwr.round_id::text FROM league_week_round lwr INNER JOIN league_week lw ON lw.id = lwr.week_id INNER JOIN competition_round cr ON cr.id = lwr.round_id
             WHERE lw.league_id = :league AND lwr.place = :place AND lwr.make_up = false AND cr.starts_at >= CAST(:now AS timestamp) ORDER BY cr.starts_at, cr.id',
            ['league' => self::LEAGUE, 'place' => $place, 'now' => TestClock::sqlParameter()],
        );

        return $ids;
    }

    private static function roster(string $partner = ''): RosterTable
    {
        return new RosterTable(teams: [
            new RosterTeam(2, LeagueFixture::TICKET_CORNER_CREW, LeagueFixture::TICKET_CORNER_CREW, 'Mia Hollow', 'Corner Crew', partner: 'Noah Hollow'),
            new RosterTeam(3, LeagueFixture::TICKET_PAPER_MOONS, LeagueFixture::TICKET_PAPER_MOONS, 'Paper Moon Captain', 'Paper Moons'),
            new RosterTeam(4, 'T-3001', 'T-3001', 'Rory Sample', 'Late Bloomers', partner: $partner),
        ], hasPartner: true);
    }

    /**
     * @return array<mixed>
     */
    private static function lateTeamAtVenueB(): array
    {
        return ['teams' => ['t-3001' => ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'event' => LeagueFixture::VENUE_B]]];
    }

    /**
     * A late sign-up joins only the nights not over yet: a night is over when a result is recorded in it or its start
     * has passed - either alone is enough. Its preview says from which week.
     */
    public function testALateSignUpJoinsOnlyTheNightsNotOverYet(): void
    {
        // Week 3: nothing recorded, but its start has passed. Week 4: still to come, but a result is already recorded.
        $this->database->executeStatement('UPDATE competition_team SET result_entered_at = NULL WHERE round_id = ?', [LeagueFixture::round('b', 'relaxed', 3)]);
        $this->database->executeStatement('UPDATE competition_participant_round SET result_entered_at = NULL WHERE round_id = ?', [LeagueFixture::round('b', 'relaxed', 3)]);
        $this->database->executeStatement('UPDATE competition_team SET result_entered_at = starts_at FROM competition_round cr WHERE cr.id = competition_team.round_id AND cr.id = ?', [LeagueFixture::round('b', 'relaxed', 4)]);

        $plan = $this->plan(self::roster(), self::lateTeamAtVenueB());
        self::assertSame(LeagueRosterTeamPlan::NEW, $plan->teams[2]->status);
        self::assertSame([LeagueFixture::round('b', 'relaxed', 5)], $plan->teams[2]->rounds);
        self::assertSame(5, $plan->teams[2]->joinsFromWeek);
        // A captain-only team's row says "partner later" - not "only 1 of 2 people" for each night
        self::assertSame([], array_values(array_filter($plan->messagesOf($plan->teams[2]), static fn ($message): bool => str_ends_with($message->getMessage(), '.too_few_members'))));

        // The clock after the last night: no night left - the late team is still offered, entered at no night
        $after = new LeagueRosterPlanner(self::getContainer()->get(ParticipantImportPlanner::class), new MockClock(TestClock::now()->modify('+60 days')));
        $plan = $after->plan(self::roster(), $this->targets->byId(self::LEAGUE), self::lateTeamAtVenueB());
        self::assertSame(LeagueRosterTeamPlan::NEW, $plan->teams[2]->status);
        self::assertSame([], $plan->teams[2]->rounds);
        self::assertTrue($plan->teams[2]->joinsNoNight);
        self::assertNull($plan->teams[2]->joinsFromWeek);
        self::assertSame(LeagueFixture::VENUE_B, $plan->teams[2]->eventId, 'Its venue still shown');
        self::assertSame(LeagueRosterTeamPlan::KNOWN, $plan->teams[0]->status);
        self::assertFalse($plan->teams[0]->joinsNoNight);
        self::assertCount(2, $plan->upserts);
    }

    /**
     * Every night at the venue over: the confirm adds the late team to the league and enters it at no night - the
     * organiser adds nights on the weeks page, never types the team by hand.
     */
    public function testALateSignUpWithNoNightLeftIsAddedToTheLeagueAtNoNight(): void
    {
        $this->database->executeStatement(
            "UPDATE competition_round SET starts_at = starts_at - INTERVAL '60 days' WHERE id IN (?, ?)",
            [LeagueFixture::round('b', 'relaxed', 4), LeagueFixture::round('b', 'relaxed', 5)],
        );

        $plan = $this->plan(self::roster(), self::lateTeamAtVenueB());
        self::assertTrue($plan->teams[2]->joinsNoNight);
        self::assertSame([], $plan->teams[2]->rounds);

        $this->confirm(self::roster(), self::lateTeamAtVenueB(), $plan);

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM league_entrant_ticket t JOIN league_entrant e ON e.id = t.entrant_id WHERE e.league_id = ? AND lower(t.external_id) = ?', [self::LEAGUE, 't-3001']));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND lower(external_id) = ?', [LeagueFixture::VENUE_B, 't-3001']));
    }

    /**
     * A ticket that matches a participant renames them from the file - the preview says so on the team's row.
     */
    public function testARenameFromTheFileIsSaidOnTheTeamsRow(): void
    {
        $roster = new RosterTable(teams: [
            new RosterTeam(2, LeagueFixture::TICKET_CORNER_CREW, LeagueFixture::TICKET_CORNER_CREW, 'Mia Hollowell', 'Corner Crew', partner: 'Noah Hollow'),
        ], hasPartner: true);

        $plan = $this->plan($roster);
        $messages = array_map(static fn ($message): string => $message->getMessage(), $plan->messagesOf($plan->teams[0]));
        self::assertContains('league_roster.preview.name_from_file', $messages);

        foreach ($plan->messagesOf($plan->teams[0]) as $message) {
            if ($message->getMessage() === 'league_roster.preview.name_from_file') {
                self::assertSame(['%old%' => 'Mia Hollow', '%new%' => 'Mia Hollowell'], $message->getParameters());
            }
        }
    }

    /**
     * A first import - the league has no team yet - backfills: every night, past and recorded ones included.
     */
    public function testAFirstImportEntersEveryNight(): void
    {
        $this->database->executeStatement('DELETE FROM league_entrant WHERE league_id = ?', [self::LEAGUE]);

        $plan = $this->plan(self::roster(), self::lateTeamAtVenueB());
        self::assertSame(LeagueRosterTeamPlan::NEW, $plan->teams[2]->status);
        self::assertCount(5, $plan->teams[2]->rounds);
        self::assertContains(LeagueFixture::round('b', 'relaxed', 1), $plan->teams[2]->rounds);
        self::assertNull($plan->teams[2]->joinsFromWeek);
    }

    /**
     * @param array<mixed> $choices
     */
    private function plan(RosterTable $roster, array $choices = []): LeagueRosterPlan
    {
        return $this->planner->plan($roster, $this->targets->byId(self::LEAGUE), $choices);
    }

    /**
     * @param array<mixed> $choices
     */
    private function confirm(RosterTable $roster, array $choices, LeagueRosterPlan $plan): LeagueRosterImported
    {
        $competitionIds = array_map(static fn ($event): string => $event->event->id, $plan->events);
        $result = self::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new ImportLeagueRoster(self::LEAGUE, $roster, $choices, $competitionIds, $plan->fingerprint))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(LeagueRosterImported::class, $result);

        return $result;
    }

    /**
     * @param list<string> $parameters
     */
    private function rowCount(string $sql, array $parameters = []): int
    {
        return self::number($this->database->fetchOne($sql, $parameters));
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : -1;
    }
}
