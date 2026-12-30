<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Query\GetGuestRegistration;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\SheetChange;

/**
 * People without an account where people choose their rounds: what they paid, what the organiser does to them, and what is
 * left when they end it (docs/features/competitions-management/registration.md "Without an account"). Their steps in any
 * order: RoundRegistrationSequencesTest.
 */
final class GuestRegistrationRoundsTest extends RoundRegistrationTestCase
{
    private const string EMAIL = 'gia@example.com';

    public function testAYesIsOnlyToThePaymentsThePageToldOf(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST, self::SECOND]);
        $this->organiser($row, RoundRegistrationAction::MarkPaid, self::FIRST);
        $told = $this->paymentsTold($row);

        // Another one is noted while the page is open
        $this->organiser($row, RoundRegistrationAction::MarkPaid, self::SECOND);
        $id = $this->registrationOf($row);
        $this->assertRefused(RoundRegistrationRefusal::Paid, new CancelGuestRegistration(self::EVENT, $id, $told));
        $this->assertRefused(RoundRegistrationRefusal::Paid, new ChangeGuestRegistration(self::EVENT, $id, [], [self::FIRST, self::SECOND], releasedPayments: $told, mayEnd: true));
        self::assertSame([self::FIRST => 'paid', self::SECOND => 'paid'], $this->roundsOfRow($row));

        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $id, $this->paymentsTold($row)));

        self::assertSame(['deleted' => true, 'email' => null, 'paid' => true], $this->database->fetchAssociative('SELECT deleted_at IS NOT NULL AS deleted, email, paid_at IS NOT NULL AS paid FROM competition_participant WHERE id = ?', [$row]), 'The organiser keeps when they paid, the address goes');
        self::assertSame(0, $this->guestRegistrations());
        self::assertSame([], $this->entrantsOf(self::FIRST));
    }

    public function testARoundThatBeganStaysWithARegistrationWithoutAnAccountToo(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST, self::SECOND]);
        $this->startsAt(self::FIRST, '-1 hour');

        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $this->registrationOf($row)));

        self::assertSame([self::FIRST => 'reserved'], $this->roundsOfRow($row));
        self::assertSame($row, $this->database->fetchOne('SELECT participant_id FROM guest_registration WHERE participant_id = ?', [$row]), 'Their link still opens it');
    }

    public function testWhatTheyPaidForADeletedRoundPaysForTheNextOneAndNobodyAsksForMoneyAgain(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        self::assertStringContainsString('Bank 123/0100', (string) $this->lastMail()->getHtmlBody());
        $this->organiser($row, RoundRegistrationAction::MarkPaid, self::FIRST);
        self::assertSame(self::EMAIL, $this->lastMail()->getTo()[0]->getAddress());

        $this->messageBus->dispatch(new DeleteCompetitionRound(self::FIRST, self::EVENT));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertCount(1, $this->paymentsTold($row));

        $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $this->registrationOf($row), [self::SECOND]));

        self::assertSame([self::SECOND => 'paid'], $this->roundsOfRow($row));
        self::assertStringNotContainsString('Bank 123/0100', (string) $this->lastMail()->getHtmlBody());
    }

    public function testAnotherRoundAddedByTheLinkKeepsTheFirstPaidAndTheEmailSaysSo(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        self::assertStringContainsString('This is what you have at', (string) $this->lastMail()->getHtmlBody());
        $this->organiser($row, RoundRegistrationAction::MarkPaid, self::FIRST);

        $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $this->registrationOf($row), [self::SECOND]));

        self::assertSame([self::FIRST => 'paid', self::SECOND => 'reserved'], $this->roundsOfRow($row));
        $html = (string) $this->lastMail()->getHtmlBody();
        self::assertStringContainsString('You added to your registration for', $html);
        self::assertStringNotContainsString('This is what you have at', $html);
        self::assertStringContainsString('Bank 123/0100', $html, 'The new round is still to be paid');
    }

    /**
     * Registering again adds nothing by itself: the e-mail names what is not theirs yet and its button ticks it
     */
    public function testAskingAgainForAnotherRoundIsAnsweredByALinkThatTicksIt(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        $again = function (array $rounds): string {
            $this->forgetMailsTo(self::EMAIL);
            $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, 'gia GREEN', null, self::EMAIL, 'en', $rounds));

            return html_entity_decode((string) $this->lastMail()->getHtmlBody());
        };

        $html = $again([self::FIRST, self::SECOND]);
        self::assertStringContainsString('?ticked=' . self::SECOND . '#change-rounds"', $html);
        self::assertStringContainsString('Not added yet', $html);
        self::assertStringNotContainsStringIgnoringCase('gia green', $html);
        self::assertSame([self::FIRST => 'reserved'], $this->roundsOfRow($row));

        // Nothing new
        self::assertStringNotContainsString('?ticked=', $again([self::FIRST]));

        // The organiser manages it now: the link could not add it
        $this->database->executeStatement("UPDATE competition_participant SET source = 'manual' WHERE id = ?", [$row]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertStringNotContainsString('?ticked=', $again([self::SECOND]));
    }

    /**
     * As a player: the removed row is the organiser's record, and only they put it back
     */
    public function testRemovedByTheOrganiserTheyRegisterAnewAndTheRemovedRowKeepsItsPayment(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        $this->organiser($row, RoundRegistrationAction::MarkPaid, self::FIRST);
        $this->sheet(SheetChange::remove($row));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(1, $this->guestRegistrations(), 'Their link says that the organiser removed them');

        $this->forgetMailsTo(self::EMAIL);
        $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, 'gia GREEN', 'ca', self::EMAIL, 'en', [self::SECOND]));
        $new = $this->confirmTheLast();

        self::assertSame([$new], $this->database->fetchFirstColumn('SELECT id FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL', [self::EVENT]));
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOfRow($new));
        self::assertSame(1, $this->paymentsOf($row), 'Theirs again when the organiser restores them');
    }

    public function testWhoeverOnlyWaitedForADeletedRoundReadsItOnTheirLink(): void
    {
        $this->byRound([new RoundPlaces(self::SECOND, 1, false)], withoutAccount: true);
        $this->choose(self::REGULAR, [self::SECOND]);
        $row = $this->guest([self::SECOND]);
        self::assertSame([self::SECOND => 'waitlisted #1'], $this->roundsOfRow($row));

        $this->messageBus->dispatch(new DeleteCompetitionRound(self::SECOND, self::EVENT));

        self::assertSame('removed', self::getContainer()->get(GetGuestRegistration::class)->byToken($this->linkToken())?->state($this->now()));
    }

    public function testSwitchedOffWhoeverIsRegisteredKeepsTheirRegistrationAndTheirLink(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        $this->byRound();

        $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $this->registrationOf($row), [self::SECOND], [self::FIRST]));
        self::assertSame([self::SECOND => 'reserved'], $this->roundsOfRow($row));

        try {
            $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, 'Hal Hill', null, 'hal@example.com', 'en', [self::FIRST]));
            self::fail('Nobody new');
        } catch (GuestRegistrationRefused $refused) {
            self::assertSame(GuestRegistrationRefusal::NotOffered, $refused->refusal);
        }

        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $this->registrationOf($row)));
        self::assertSame([], $this->entrantsOf(self::SECOND));
    }

    /**
     * Two registrations of one person become one: the paid places of both rows, and one payment for each
     */
    public function testAnAccountThatTakesItOverHasThePlacesAndPaymentsAndLeavesNoAddressBehind(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        $this->organiser($row, RoundRegistrationAction::MarkPaid, self::FIRST);
        $link = $this->linkToken();
        // The event page puts connecting first - whoever registers anyway is there twice until they connect
        $this->choose(self::REGULAR, [self::SECOND]);
        self::assertNotSame($row, $this->rowOf(self::REGULAR));
        $this->messageBus->dispatch(new ClaimParticipantByToken(self::EVENT, $this->claimTokenOf($row), self::REGULAR, switch: true, releasesOwnRegistration: true));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame($row, $this->rowOf(self::REGULAR));
        self::assertSame('paid', $this->roundsOfRow($row)[self::FIRST]);
        self::assertSame('connected', self::getContainer()->get(GetGuestRegistration::class)->byToken($link)?->state($this->now()));

        // The account cancels it: a registration they ended, however they did
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR, releasedPayments: $this->paymentIdsOf(self::REGULAR)));
        self::assertSame(0, $this->guestRegistrations());
        self::assertNull($this->database->fetchOne('SELECT email FROM competition_participant WHERE id = ?', [$row]));
    }

    /**
     * The organiser says the account is not them: the link they connect with was spent, so they get a new one - on their own
     * page and beside their account's verified address
     */
    public function testUnlinkedByTheOrganiserTheyConnectAgainByANewLink(): void
    {
        $this->byRound(withoutAccount: true);
        $row = $this->guest([self::FIRST]);
        $spent = $this->claimTokenOf($row);
        $this->messageBus->dispatch(new ClaimParticipantByToken(self::EVENT, $spent, self::REGULAR));
        self::assertSame($row, $this->rowOf(self::REGULAR));

        $this->sheet(SheetChange::player($row, self::REGULAR, null));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertNotSame($spent, $this->claimTokenOf($row));
        self::assertSame($this->claimTokenOf($row), self::getContainer()->get(GetGuestRegistration::class)->byToken($this->linkToken())?->claimToken);

        // Anybody else's link is spent for good, as before
        $this->messageBus->dispatch(new ClaimParticipantByToken(self::EVENT, $this->claimTokenOf($row), self::REGULAR));
        $this->database->executeStatement('DELETE FROM guest_registration');
        $this->sheet(SheetChange::player($row, self::REGULAR, null));
        self::assertNull($this->database->fetchOne('SELECT claim_token FROM competition_participant WHERE id = ?', [$row]));
    }

    /**
     * Registered twice under two names: the account keeps the one it takes last, and nothing of the other stays
     */
    public function testAnAccountThatGoesOnToAnotherRegistrationLeavesNoAddressAtTheFirst(): void
    {
        $this->byRound(withoutAccount: true);
        $first = $this->guest([self::FIRST]);
        $second = $this->guest([self::SECOND], 'Gia G.');

        foreach ([$first, $second] as $row) {
            $this->messageBus->dispatch(new ClaimParticipantByToken(self::EVENT, $this->claimTokenOf($row), self::REGULAR, switch: true, releasesOwnRegistration: true));
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        self::assertSame($second, $this->rowOf(self::REGULAR));
        self::assertSame([$first], $this->database->fetchFirstColumn('SELECT id FROM competition_participant WHERE competition_id = ? AND deleted_at IS NOT NULL AND email IS NULL', [self::EVENT]));
        self::assertSame([$second], $this->database->fetchFirstColumn('SELECT participant_id FROM guest_registration'));
    }

    /**
     * @param list<string> $rounds
     *
     * @return string their row on the event
     */
    private function guest(array $rounds, string $name = 'Gia Green'): string
    {
        $this->forgetMailsTo(self::EMAIL);
        $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, $name, null, self::EMAIL, 'en', $rounds));

        return $this->confirmTheLast();
    }

    private function confirmTheLast(): string
    {
        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE participant_id IS NULL');
        self::assertIsString($id);
        $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
        $row = $this->database->fetchOne('SELECT participant_id FROM guest_registration WHERE id = ?', [$id]);
        self::assertIsString($row);

        return $row;
    }

    private function claimTokenOf(string $row): string
    {
        $token = $this->database->fetchOne('SELECT claim_token FROM competition_participant WHERE id = ?', [$row]);
        self::assertIsString($token);

        return $token;
    }

    private function registrationOf(string $row): string
    {
        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE participant_id = ?', [$row]);
        self::assertIsString($id);

        return $id;
    }

    private function organiser(string $row, RoundRegistrationAction $action, string $roundId): void
    {
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $row, $action, $roundId));
    }

    /**
     * @return list<string> what their page names before it is given up (RoundPayment::$id)
     */
    private function paymentsTold(string $row): array
    {
        return array_map(static fn (RoundPayment $payment): string => $payment->id, self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $row)->payments());
    }

    private function linkToken(): string
    {
        self::assertSame(1, preg_match('~/en/registration/(\w+)~', (string) $this->lastMail()->getHtmlBody(), $link));

        return $link[1];
    }

    private function guestRegistrations(): mixed
    {
        return $this->database->fetchOne('SELECT COUNT(*) FROM guest_registration');
    }
}
