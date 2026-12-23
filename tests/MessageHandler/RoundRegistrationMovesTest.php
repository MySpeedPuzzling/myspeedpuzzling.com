<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What people paid and where they wait, when they get a place another way, move or let go of a name - one case each of
 * docs/features/competitions-management/registration.md "What always holds" (RoundRegistrationSequencesTest: any order).
 */
final class RoundRegistrationMovesTest extends RoundRegistrationTestCase
{
    public function testAPlaceGivenToSomebodyWhoPaidForTheEventIsPaid(): void
    {
        $this->paidForTheEventAndWaitsForTheFirst();

        $this->manage(self::REGULAR, RoundRegistrationAction::GivePlace, self::FIRST);

        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertStringNotContainsString('Bank 123/0100', (string) $this->lastMail()->getHtmlBody(), 'Nobody asks for the money again');
    }

    public function testGivingBackTheOnlyWaitOfSomebodyWhoPaidForTheEventAsksFirst(): void
    {
        $this->paidForTheEventAndWaitsForTheFirst();

        // One wait of two: they stay paid for the event
        $this->choose(self::REGULAR, [self::SECOND]);
        self::assertSame([self::FIRST => 'waitlisted #1', self::SECOND => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
        $this->choose(self::REGULAR, [], [self::SECOND]);
        self::assertSame('paid', $this->eventStatusOf(self::REGULAR));

        $this->assertRefused(RoundRegistrationRefusal::Paid, new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::FIRST]));
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(self::REGULAR));

        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::FIRST], releasePaid: true));
        self::assertNotNull($this->database->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = ?', [$this->rowOf(self::REGULAR)]));
    }

    public function testTheOrganiserTakesBackWhatWasPaidForTheEvent(): void
    {
        $this->paidForTheEventAndWaitsForTheFirst();

        $this->manage(self::REGULAR, RoundRegistrationAction::UnmarkPaid);

        self::assertSame('waitlisted', $this->eventStatusOf(self::REGULAR));
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
    }

    /**
     * What they chose on the name goes with it, the organiser's rounds of the name stay
     */
    public function testNotOnTheListGivesBackWhatTheyChoseOnTheName(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false), new RoundPlaces(self::SECOND, 1, false)]);
        $this->listed('Robin Reed', player: self::REGULAR);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->choose(self::ADMIN, [self::SECOND]);
        $this->choose(self::REGULAR, [self::SECOND]);
        self::getContainer()->get(ClockInterface::class)->sleep(60);
        $this->choose(self::FAVORITES, [self::FIRST, self::SECOND]);

        // The same rounds again: their place and their turn, not a second one
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [self::FIRST, self::SECOND], notOnTheList: true));

        self::assertNotSame(self::LISTED, $this->rowOf(self::REGULAR));
        self::assertSame([], $this->roundsOfRow(self::LISTED));
        self::assertSame([self::FIRST => 'reserved', self::SECOND => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
        self::assertSame([self::FIRST => 'waitlisted #1', self::SECOND => 'waitlisted #2'], $this->roundsOf(self::FAVORITES));
    }

    public function testAPaidRoundOnANameOfTheListIsNotLetGoOfWithoutAYes(): void
    {
        $this->byRound();
        $this->listed('Robin Reed', player: self::REGULAR);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid);

        $this->assertRefused(RoundRegistrationRefusal::Paid, new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [self::SECOND], notOnTheList: true));
        self::assertSame([self::FIRST => 'paid'], $this->roundsOfRow(self::LISTED));

        // "Not me": nothing asks there, so a paid one stays with the name for the organiser to sort out
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->database->executeStatement("UPDATE competition_participant SET connected_via = 'organiser' WHERE id = ?", [self::LISTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR, self::LISTED));
        self::assertSame([self::FIRST => 'paid'], $this->roundsOfRow(self::LISTED));
    }

    public function testAnInvitationTakesTheirRoundsAlongAndEndsTheWaitForItsRound(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);
        $this->listed('Robin Reed', self::FIRST);
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::SECOND);
        self::assertSame([self::FIRST => 'waitlisted #1', self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
        $invite = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_join_invite (id, participant_round_id, invited_player_id, created_at) SELECT ?, id, ?, ? FROM competition_participant_round WHERE participant_id = ?', [$invite, self::REGULAR, $this->now()->format('Y-m-d H:i:s'), self::LISTED]);

        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::EVENT, $invite, self::REGULAR, accept: true));

        self::assertSame(self::LISTED, $this->rowOf(self::REGULAR));
        self::assertSame([self::FIRST => 'reserved', self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertSame(0, $this->rounds()[self::FIRST]->waiting);
    }

    public function testWhoWasPutIntoARoundForLaterWaitsForItOnceTheChoiceIsOn(): void
    {
        $this->byRound(capacity: 1, on: false);

        foreach ([self::FAVORITES, self::ADMIN, self::REGULAR] as $playerId) {
            $this->messageBus->dispatch(new JoinCompetition(self::EVENT, $playerId));
            $this->database->executeStatement("UPDATE competition_participant SET registered_at = registered_at + INTERVAL '1 minute' * ? WHERE id = ?", [$playerId === self::ADMIN ? 2 : 1, $this->rowOf($playerId)]);
        }

        foreach ([self::ADMIN, self::REGULAR] as $playerId) {
            $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $this->rowOf($playerId), 'round_id' => self::FIRST]);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->byRound(capacity: 1);

        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(self::REGULAR), 'In the order of the event\'s waitlist');
        self::assertSame([self::FIRST => 'waitlisted #2'], $this->roundsOf(self::ADMIN));
        self::assertSame([], $this->entrantsOf(self::FIRST));
        self::assertSame('waitlisted', $this->eventStatusOf(self::REGULAR));
    }

    public function testSwitchingNeverTakesBackACheckInOrAPayment(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        // Here at the venue of an online event, while the choice is on
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ? WHERE id = ?', [$this->now()->format('Y-m-d H:i:s'), $this->rowOf(self::REGULAR)]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->byRound(on: false);
        self::assertNotNull($this->sheetRow($this->rowOf(self::REGULAR))->checkedInAt);
        // The unpaid round goes, and the paid one is not forgotten
        $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::SECOND, 'in', 'out'));
        $this->byRound();

        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
    }

    public function testAPaymentFollowsThePersonToTheRoundTheyAreMovedTo(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid);
        $row = $this->rowOf(self::REGULAR);

        $this->sheet(SheetChange::place($row, self::FIRST, 'in', 'out'), SheetChange::place($row, self::SECOND, 'out', 'in'));
        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));

        // Out of their only round: paid for the event, and for the next round they get
        $this->sheet(SheetChange::place($row, self::SECOND, 'in', 'out'));
        self::assertSame('paid', $this->sheetRow($row)->status->value);
        $this->sheet(SheetChange::place($row, self::FIRST, 'out', 'in'));
        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
    }

    public function testAWrongTickInTheSheetTakenBackLeavesThemWhereTheyWaited(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false)]);

        foreach ([self::FAVORITES, self::REGULAR, self::ADMIN] as $playerId) {
            $this->choose($playerId, [self::FIRST]);
        }

        $applied = $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::FIRST, 'out', 'in'));
        self::assertStringContainsString('"waiting_gets_place"', (string) json_encode($applied));
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(self::ADMIN));

        $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::FIRST, 'in', 'out'));
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
        self::assertSame('waitlisted', $this->eventStatusOf(self::REGULAR));
        self::assertSame([self::FIRST => 'waitlisted #2'], $this->roundsOf(self::ADMIN));
    }

    /**
     * Registered and paid while there were no rounds to choose, and the round they chose first is full
     */
    private function paidForTheEventAndWaitsForTheFirst(): void
    {
        $this->byRound(on: false);
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::REGULAR));
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $this->rowOf(self::REGULAR)));
        $this->byRound([new RoundPlaces(self::FIRST, 1, false), new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::ADMIN, [self::FIRST, self::SECOND]);
        $this->choose(self::REGULAR, [self::FIRST]);
        self::assertSame([self::FIRST => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
        self::assertSame('paid', $this->eventStatusOf(self::REGULAR));
    }

    private function sheet(SheetChange $change, null|SheetChange $another = null): mixed
    {
        return $this->messageBus->dispatch(new ApplyParticipantSheetChanges(self::EVENT, self::ADMIN, Uuid::uuid7()->toString(), [
            new SheetChangeGroup('g1', $another !== null ? [$change, $another] : [$change]),
        ]))->last(HandledStamp::class)?->getResult();
    }
}
