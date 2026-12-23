<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use PhpOffice\PhpSpreadsheet\IOFactory;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\TakeEntryOutOfRound;
use SpeedPuzzling\Web\Services\CompetitionParticipantExporter;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\SheetChange;

/**
 * A payment is a fact of its own (docs/features/competitions-management/registration.md "Payments"): it stays where it was
 * noted whatever happens to the place, pays for exactly one round, and goes only by a yes that names it.
 */
final class RoundPaymentsTest extends RoundRegistrationTestCase
{
    public function testAPaymentWithoutItsPlacePaysForTheOtherRoundAndIsNotLostWithIt(): void
    {
        $row = $this->paidForTheFirstAndTakenOutOfIt();
        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));

        // Nobody asked about the money yet
        $this->assertRefused(RoundRegistrationRefusal::Paid, new ChooseRegistrationRounds(self::EVENT, self::REGULAR, [], [self::SECOND]));
        self::assertSame(1, $this->paymentsOf($row));
    }

    public function testTwoPaymentsStayTwoWhenBothRoundsGoAtOnce(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid);
        $row = $this->rowOf(self::REGULAR);

        $this->sheet(SheetChange::place($row, self::FIRST, 'in', 'out'), SheetChange::place($row, self::SECOND, 'in', 'out'));
        self::assertSame(2, $this->paymentsOf($row));

        $this->sheet(SheetChange::place($row, self::FIRST, 'out', 'in'));
        self::assertSame([self::FIRST => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertSame(2, $this->paymentsOf($row));
        $this->sheet(SheetChange::place($row, self::SECOND, 'out', 'in'));
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
    }

    public function testAnInvitationMeetsAWaitForTheSameRoundAndAPayment(): void
    {
        $this->byRound(on: false);
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::REGULAR));
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $this->rowOf(self::REGULAR)));
        $this->listed('Robin Reed');
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::ADMIN, [self::SECOND]);
        $this->choose(self::REGULAR, [self::SECOND]);
        // In the round without a word of the registration about it
        $this->database->insert('competition_participant_round', ['id' => '018d0005-0000-0000-0000-0000000000f1', 'participant_id' => self::LISTED, 'round_id' => self::SECOND]);

        $this->acceptInvitation(self::LISTED, self::REGULAR);

        self::assertSame(self::LISTED, $this->rowOf(self::REGULAR));
        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertSame(1, $this->paymentsOf(self::LISTED));
    }

    public function testOnePaymentPaysForOneRound(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid);
        $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::FIRST, 'in', 'out'));

        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);

        self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOf(self::REGULAR));
        self::assertStringContainsString('Bank 123/0100', (string) $this->lastMail()->getHtmlBody(), 'One of the two is to be paid');
    }

    public function testSwitchingOffAndOnGivesBackTheSamePayments(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid);
        $row = $this->rowOf(self::REGULAR);

        $this->byRound(on: false);
        self::assertSame('paid', $this->eventStatusOf(self::REGULAR));
        $this->sheet(SheetChange::place($row, self::FIRST, 'in', 'out'), SheetChange::place($row, self::SECOND, 'out', 'in'));
        $this->byRound();

        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertSame(1, $this->paymentsOf($row));
    }

    public function testNobodyIsAskedForMoneyTheyPaidForAnotherRound(): void
    {
        $row = $this->paidForTheFirstAndTakenOutOfIt();
        $this->sheet(SheetChange::place($row, self::SECOND, 'in', 'out'));

        $this->choose(self::REGULAR, [self::SECOND]);

        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
        self::assertStringNotContainsString('Bank 123/0100', (string) $this->lastMail()->getHtmlBody());
    }

    public function testTheOrganiserSeesAPaymentNoRoundUsesAndTakesBackOnlyThat(): void
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid);
        $row = $this->rowOf(self::REGULAR);
        $this->sheet(SheetChange::place($row, self::FIRST, 'in', 'out'));

        $registration = $this->sheetRow($row);
        self::assertSame('paid', $registration->status->value);
        self::assertCount(1, $registration->rounds->paidAhead ?? []);
        self::assertSame('paid', $this->exported('registration_status'));
        self::assertNotNull($this->exported('paid_at'));

        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $row, RoundRegistrationAction::UnmarkPaid, onlyPaidAhead: true));
        self::assertSame(1, $this->paymentsOf($row));
        self::assertSame([self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
    }

    public function testBothPaymentsOfOnePersonOnTwoRowsForOneRoundStay(): void
    {
        $this->byRound();
        $this->listed('Robin Reed', self::SECOND);
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, self::LISTED, RoundRegistrationAction::MarkPaid));
        // Not entered in the round itself (that is refused), but it was paid for
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::SECOND);
        $this->sheet(SheetChange::place($this->rowOf(self::REGULAR), self::SECOND, 'in', 'out'));

        $this->acceptInvitation(self::LISTED, self::REGULAR);

        self::assertSame(2, $this->paymentsOf(self::LISTED));
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'paid'], $this->roundsOf(self::REGULAR));
    }

    public function testTakenOutFromTheRoundsPageWhoOnlyWaitsNowIsNotGoing(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::ADMIN, [self::SECOND]);
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $entry = $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::REGULAR)]);
        self::assertIsString($entry);

        $this->messageBus->dispatch(new TakeEntryOutOfRound(self::EVENT, self::FIRST, 'participant_round:' . $entry));

        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOf(self::REGULAR));
        self::assertSame('waitlisted', $this->eventStatusOf(self::REGULAR));
    }

    /**
     * @return mixed what the export says of the first person
     */
    private function exported(string $column): mixed
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'export');
        file_put_contents($file, self::getContainer()->get(CompetitionParticipantExporter::class)->export(self::EVENT));
        [$headers, $person] = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);

        $index = array_search($column, $headers, true);
        self::assertIsInt($index);

        return $person[$index];
    }

    /**
     * @return string their row: in the second round, unpaid as far as the round says
     */
    private function paidForTheFirstAndTakenOutOfIt(): string
    {
        $this->byRound();
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->manage(self::REGULAR, RoundRegistrationAction::MarkPaid, self::FIRST);
        $row = $this->rowOf(self::REGULAR);
        $this->sheet(SheetChange::place($row, self::FIRST, 'in', 'out'));

        return $row;
    }
}
