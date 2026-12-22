<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\PromoteParticipantFromWaitlist;
use SpeedPuzzling\Web\Message\PruneGuestRegistrations;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Query\GetGuestRegistration;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ClaimOutcome;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Registering without an account (docs/features/competitions-management/registration.md "Without an account"), through the
 * real bus. Czech Nationals 2024: one fixture round in 60 days, nobody listed.
 */
final class GuestRegistrationTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string EMAIL = 'robin@example.com';

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testAPlaceCountsOnlyOnceTheLinkIsConfirmedAndTheFirstToConfirmGetsIt(): void
    {
        $this->settings(capacity: 1);

        $this->request('Robin Reed', self::EMAIL);
        $this->request('Sam Stone', 'sam@example.com');
        self::assertSame(0, $this->rowsIn('competition_participant'), 'Nobody of the event knows about an unconfirmed request');

        $mail = $this->mails()[0];
        self::assertSame(self::EMAIL, $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('/en/registration/' . $this->tokenOf('Robin Reed'), (string) $mail->getHtmlBody());
        self::assertStringNotContainsString('Robin', (string) $mail->getHtmlBody() . $mail->getSubject(), 'A name somebody typed is not delivered to an address nobody proved');

        $this->confirm('Sam Stone');
        $this->confirm('Robin Reed');
        // The button pressed twice
        $this->confirm('Sam Stone');

        self::assertSame(['Robin Reed' => 'waitlisted', 'Sam Stone' => 'reserved'], $this->statuses());

        $confirmed = $this->mails()[2];
        self::assertSame('sam@example.com', $confirmed->getTo()[0]->getAddress());
        self::assertStringContainsString('Bank 123/0100', (string) $confirmed->getHtmlBody());
        self::assertStringContainsString('/en/registration/' . $this->tokenOf('Sam Stone'), (string) $confirmed->getHtmlBody());
        self::assertCount(4, $this->mails());

        // What the organiser does later reaches the guest too - at the address they confirmed, not the one in the sheet
        $this->database->executeStatement('UPDATE competition_participant SET email = ? WHERE name = ?', ['typed@example.com', 'Robin Reed']);
        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $this->participantOf('Robin Reed')));
        self::assertSame(self::EMAIL, array_last($this->mails())->getTo()[0]->getAddress());
        self::assertGreaterThan(4, count($this->mails()));

        // ... and the organiser's sheet knows it, so it says how many e-mails "Mark paid" sends
        $person = self::getContainer()->get(GetParticipantsSheetState::class)->person(self::EVENT, $this->participantOf('Robin Reed'), null);
        self::assertTrue($person->isGuest);
    }

    public function testRoundsAreGivenByTheConfirmationAndChangedByTheLink(): void
    {
        $this->settings(byRound: new RoundChoiceSettings(true, RegistrationDivisionQuestion::Off, [new RoundPlaces(self::ROUND, 1, false)]));

        $this->assertRefused(RoundRegistrationRefusal::NoRound, fn () => $this->request('Robin Reed', self::EMAIL));

        $this->request('Robin Reed', self::EMAIL, [self::ROUND]);
        $this->request('Sam Stone', 'sam@example.com', [self::ROUND]);
        self::assertStringContainsString('/en/registration/', (string) $this->mails()[0]->getHtmlBody());
        $this->confirm('Robin Reed');
        $this->confirm('Sam Stone');

        self::assertSame(['Robin Reed' => 'reserved', 'Sam Stone' => 'waitlisted'], $this->statuses());
        self::assertSame(['Robin Reed'], $this->database->fetchFirstColumn('SELECT cp.name FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.round_id = ?', [self::ROUND]), 'Whoever waits is no entrant');

        // A paid round goes only on an explicit yes; the last round given back cancels the registration
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $this->participantOf('Robin Reed'), RoundRegistrationAction::MarkPaid, self::ROUND));
        $registrationId = $this->idOf('Robin Reed');
        $this->assertRefused(RoundRegistrationRefusal::Paid, fn () => $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $registrationId, 'Robin Reed', null, [], [self::ROUND])));
        $this->assertRefused(GuestRegistrationRefusal::Paid, fn () => $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $registrationId)));
        $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $registrationId, 'Robin Reed', null, [], [self::ROUND], releasePaid: true));

        self::assertSame(['Sam Stone' => 'waitlisted'], $this->statuses(), 'The place is not given to the next person by itself');
        self::assertSame(0, $this->rowsIn('guest_registration', "email = 'robin@example.com'"));

        $rounds = self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->participantOf('Sam Stone'));
        self::assertSame(1, $rounds[self::ROUND]->waitlistPosition);
    }

    /**
     * The caller hears nothing about the address - every one of these returns without a word
     */
    public function testWhatTheAddressHasAlreadyIsSaidOnlyInItsOwnMailbox(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $token = $this->tokenOf('Robin Reed');

        // Asked again before the confirmation: the same link
        $this->request('robin  REED', self::EMAIL);
        self::assertSame(1, $this->rowsIn('guest_registration'));
        self::assertStringContainsString($token, (string) $this->mails()[1]->getHtmlBody());

        // Registered already: told by e-mail, nothing changes
        $this->confirm('robin REED');
        $this->request('Robin Reed', self::EMAIL);
        self::assertSame(1, $this->rowsIn('guest_registration'));
        self::assertStringStartsWith('You are registered for', (string) $this->mails()[3]->getSubject());

        // Another person of the family gets their own; the ninth on one address nothing at all
        for ($person = 2; $person <= GuestRegistration::MAX_PEOPLE_PER_ADDRESS + 1; $person++) {
            $this->request('Person ' . str_repeat('x', $person), self::EMAIL);
        }

        self::assertSame(GuestRegistration::MAX_PEOPLE_PER_ADDRESS, $this->rowsIn('guest_registration'));
        self::assertCount(4 + GuestRegistration::MAX_PEOPLE_PER_ADDRESS - 1, $this->mails());

        // The mailbox marked such a mail as spam once: no other one goes there
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(EmailSuppression::invitationComplaint(Uuid::uuid7(), 'sam@example.com', TestClock::now()));
        $entityManager->flush();
        $this->request('Sam Stone', 'sam@example.com');
        self::assertSame(0, $this->rowsIn('guest_registration', "email = 'sam@example.com'"));
    }

    public function testOnlyWhereTheOrganiserAllowsItAndRegistrationIsOpen(): void
    {
        $this->settings(withoutAccount: false);
        $this->assertRefused(GuestRegistrationRefusal::NotOffered, fn () => $this->request('Robin Reed', self::EMAIL));

        $this->settings();
        $this->assertRefused(GuestRegistrationRefusal::NameInvalid, fn () => $this->request('win at www.example.com', self::EMAIL));
        $this->assertRefused(GuestRegistrationRefusal::EmailInvalid, fn () => $this->request('Robin Reed', 'robin'));
        $this->request('Robin Reed', self::EMAIL);

        $this->settings(closesAt: TestClock::now()->modify('-1 hour'));

        try {
            $this->confirm('Robin Reed');
            self::fail('Registration closed before the confirmation');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(RegistrationNotOpen::class, $failed->getPrevious());
        }

        $this->settings(withoutAccount: false);
        $this->assertRefused(GuestRegistrationRefusal::NotOffered, fn () => $this->confirm('Robin Reed'));
        self::assertSame(0, $this->rowsIn('competition_participant'));
    }

    public function testAnUnconfirmedRequestDiesAfterADayAndIsDeleted(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->request('Sam Stone', 'sam@example.com');
        $this->confirm('Sam Stone');
        $this->database->executeStatement("UPDATE guest_registration SET requested_at = requested_at - INTERVAL '24 hours'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->assertRefused(GuestRegistrationRefusal::Expired, fn () => $this->confirm('Robin Reed'));

        self::assertSame(1, $this->messageBus->dispatch(new PruneGuestRegistrations())->last(HandledStamp::class)?->getResult());
        self::assertSame(['Sam Stone'], $this->database->fetchFirstColumn('SELECT name FROM guest_registration'));
    }

    public function testTheNameIsChangedAndTheRegistrationCancelledByTheLink(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $this->idOf('Robin Reed'), 'Robin Reedman', 'ca'));
        self::assertSame(['Robin Reedman' => 'reserved'], $this->statuses());
        self::assertSame('ca', $this->database->fetchOne("SELECT country FROM competition_participant WHERE name = 'Robin Reedman'"));

        // Paid: the organiser keeps the record of the payment, the address goes
        $participantId = $this->participantOf('Robin Reedman');
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $participantId));
        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $this->idOf('Robin Reedman'), releasePaid: true));
        self::assertSame([], $this->statuses());
        self::assertSame(0, $this->rowsIn('guest_registration'));
        $row = $this->database->fetchAssociative('SELECT email, paid_at IS NOT NULL AS paid, deleted_at IS NOT NULL AS deleted FROM competition_participant WHERE id = ?', [$participantId]);
        self::assertSame(['email' => null, 'paid' => true, 'deleted' => true], $row);
    }

    public function testARowTheOrganiserTookOverIsNoLongerChangedByTheLink(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $id = $this->idOf('Robin Reed');

        $this->database->executeStatement("UPDATE competition_participant SET source = 'imported' WHERE id = ?", [$this->participantOf('Robin Reed')]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->assertRefused(GuestRegistrationRefusal::AskOrganiser, fn () => $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $id)));

        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [$this->participantOf('Robin Reed')]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->assertRefused(GuestRegistrationRefusal::NotYours, fn () => $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $id, 'Robin', null)));

        // Removed by the organiser, they may ask again
        $this->request('Robin Reed', self::EMAIL);
        self::assertSame(1, $this->rowsIn('guest_registration', 'participant_id IS NULL'));
    }

    /**
     * Never by a name alone: the event links names at once (`open`), a confirmed registration still asks the organiser. The
     * verified address of an account is only an offer to connect.
     */
    public function testAnAccountTakesItOverOnlyByTheLinkOrTheOrganiser(): void
    {
        $this->settings();
        $email = $this->database->fetchOne('SELECT ua.email FROM user_account ua INNER JOIN player p ON p.user_id = ua.user_id WHERE p.id = ?', [PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($email);
        $this->database->executeStatement('UPDATE user_account SET email_verified_at = ' . TestClock::SQL_NOW . ' WHERE email = ?', [$email]);
        $this->database->executeStatement("UPDATE competition SET participant_claims = 'open' WHERE id = ?", [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->request('Robin Reed', $email);
        $this->confirm('Robin Reed');
        $participantId = $this->participantOf('Robin Reed');

        $outcome = $this->messageBus->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, $participantId))->last(HandledStamp::class)?->getResult();
        self::assertSame(ClaimOutcome::Requested, $outcome);
        self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [$participantId]));

        $query = self::getContainer()->get(GetGuestRegistration::class);
        self::assertSame(['Robin Reed'], array_column($query->ofAccount(self::EVENT, PlayerFixture::PLAYER_REGULAR), 'name'));
        self::assertSame([], $query->ofAccount(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        $this->database->executeStatement('UPDATE user_account SET email_verified_at = NULL WHERE email = ?', [$email]);
        self::assertSame([], $query->ofAccount(self::EVENT, PlayerFixture::PLAYER_REGULAR), 'An address nobody proved is no offer');

        // Connected, then the account deleted: the address goes with it
        $this->database->executeStatement('UPDATE competition_participant SET player_id = ?, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [PlayerFixture::PLAYER_REGULAR, $participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $this->rowsIn('guest_registration'));
    }

    public function testAnEventWithoutADateTakesNoGuestsAsTheirAddressWouldStayForever(): void
    {
        $this->settings();
        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->assertRefused(GuestRegistrationRefusal::NotOffered, fn () => $this->request('Robin Reed', self::EMAIL));
        self::assertSame(0, $this->rowsIn('guest_registration'));
    }

    public function testTheAddressGoesSixtyDaysAfterTheEvent(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $this->database->executeStatement("UPDATE competition SET date_from = " . TestClock::SQL_NOW . " - INTERVAL '70 days', date_to = " . TestClock::SQL_NOW . " - INTERVAL '70 days' WHERE id = ?", [self::EVENT]);
        $this->database->executeStatement('UPDATE competition_participant SET email = NULL');

        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $this->rowsIn('guest_registration'), 'Also when the organiser cleared their own column');
        self::assertSame(['Robin Reed' => 'reserved'], $this->statuses());
    }

    private function settings(
        null|int $capacity = null,
        bool $withoutAccount = true,
        null|RoundChoiceSettings $byRound = null,
        null|\DateTimeImmutable $closesAt = null,
    ): void {
        $this->messageBus->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: $capacity,
            registrationOpensAt: null,
            registrationClosesAt: $closesAt,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: 'Bank 123/0100',
            roundChoice: $byRound,
            withoutAccount: $withoutAccount,
        ));
    }

    /**
     * @param list<string> $rounds
     */
    private function request(string $name, string $email, array $rounds = []): void
    {
        $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, $name, null, $email, 'en', $rounds));
    }

    private function confirm(string $name): void
    {
        $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $this->idOf($name)));
    }

    private function assertRefused(RoundRegistrationRefusal|GuestRegistrationRefusal $refusal, \Closure $action): void
    {
        try {
            $action();
        } catch (\Throwable $refused) {
            self::assertTrue($refused instanceof GuestRegistrationRefused || $refused instanceof RoundRegistrationRefused, $refused::class . ' ' . $refused->getMessage());
            self::assertSame($refusal, $refused->refusal);

            return;
        }

        self::fail('Must be refused: ' . $refusal->value);
    }

    private function idOf(string $name): string
    {
        return $this->text('SELECT id FROM guest_registration WHERE name = ?', $name);
    }

    private function tokenOf(string $name): string
    {
        return $this->text('SELECT token FROM guest_registration WHERE name = ?', $name);
    }

    private function participantOf(string $name): string
    {
        return $this->text("SELECT id FROM competition_participant WHERE name = ? AND competition_id = '" . self::EVENT . "'", $name);
    }

    private function text(string $sql, string $name): string
    {
        $value = $this->database->fetchOne($sql, [$name]);
        self::assertIsString($value);

        return $value;
    }

    private function rowsIn(string $table, string $where = 'TRUE'): int
    {
        $count = $this->database->fetchOne("SELECT COUNT(*) FROM $table WHERE competition_id = ? AND $where", [self::EVENT]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return array<mixed> name => status of everybody on the event
     */
    private function statuses(): array
    {
        return $this->database->fetchAllKeyValue('SELECT name, registration_status FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL ORDER BY name', [self::EVENT]);
    }

    /**
     * @return list<TemplatedEmail>
     */
    private function mails(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn (object $mail): bool => $mail instanceof TemplatedEmail));
    }
}
