<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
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
use SpeedPuzzling\Web\Message\RenameGuestRegistration;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Query\GetGuestRegistration;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\RoundPayment;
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
        $token = $this->tokenIn($mail);
        $query = self::getContainer()->get(GetGuestRegistration::class);
        self::assertSame('Robin Reed', $query->byToken($token)?->name);
        self::assertStringNotContainsString('Robin', (string) $mail->getHtmlBody() . $mail->getSubject(), 'A name somebody typed is not delivered to an address nobody proved');

        $this->confirm('Sam Stone');
        $this->confirm('Robin Reed');
        // The button pressed twice
        $this->confirm('Sam Stone');

        self::assertSame(['Robin Reed' => 'waitlisted', 'Sam Stone' => 'reserved'], $this->statuses());

        $confirmed = $this->mails()[2];
        self::assertSame('sam@example.com', $confirmed->getTo()[0]->getAddress());
        self::assertStringContainsString('Bank 123/0100', (string) $confirmed->getHtmlBody());
        self::assertSame($this->tokenIn($this->mails()[1]), $this->tokenIn($confirmed), 'Every later e-mail has the same link');
        self::assertCount(4, $this->mails());

        // What the organiser does later reaches the guest too - at the address they confirmed, not the one in the sheet
        $this->database->executeStatement('UPDATE competition_participant SET email = ? WHERE name = ?', ['typed@example.com', 'Robin Reed']);
        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $this->participantOf('Robin Reed')));
        self::assertSame(self::EMAIL, array_last($this->mails())->getTo()[0]->getAddress());
        self::assertGreaterThan(4, count($this->mails()));
        self::assertSame($token, $this->tokenIn(array_last($this->mails())));

        // Who reads a copy of the database opens nobody's registration: it holds no link
        $row = json_encode($this->database->fetchAllAssociative('SELECT * FROM guest_registration'), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($token, $row);
        self::assertNull($query->byToken(substr($this->text('SELECT token_hash FROM guest_registration WHERE name = ?', 'Robin Reed'), 0, 22)));

        // ... and the organiser's sheet knows it, so it says how many e-mails "Mark paid" sends
        $person = self::getContainer()->get(GetParticipantsSheetState::class)->person(self::EVENT, $this->participantOf('Robin Reed'), null);
        self::assertSame(self::EMAIL, $person->guestEmail, 'Where the site writes, not what the organiser typed');
    }

    public function testRoundsAreGivenByTheConfirmationAndChangedByTheLink(): void
    {
        $this->settings(byRound: new RoundChoiceSettings(true, RegistrationDivisionQuestion::Off, [new RoundPlaces(self::ROUND, 1, false)]));

        $this->assertRefused(RoundRegistrationRefusal::NoRound, fn () => $this->request('Robin Reed', self::EMAIL));

        $this->request('Robin Reed', self::EMAIL, [self::ROUND]);
        $this->request('Sam Stone', 'sam@example.com', [self::ROUND]);
        $this->confirm('Robin Reed');
        $this->confirm('Sam Stone');

        self::assertSame(['Robin Reed' => 'reserved', 'Sam Stone' => 'waitlisted'], $this->statuses());
        self::assertSame(['Robin Reed'], $this->database->fetchFirstColumn('SELECT cp.name FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.round_id = ?', [self::ROUND]), 'Whoever waits is no entrant');

        // A paid round goes only on an explicit yes; the last round given back cancels the registration
        $this->messageBus->dispatch(new ManageRoundRegistration(self::EVENT, $this->participantOf('Robin Reed'), RoundRegistrationAction::MarkPaid, self::ROUND));
        $registrationId = $this->idOf('Robin Reed');
        $payments = $this->paymentsOf('Robin Reed');
        self::assertCount(1, $payments);
        $this->assertRefused(RoundRegistrationRefusal::Paid, fn () => $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $registrationId, [], [self::ROUND], mayEnd: true)));
        $this->assertRefused(RoundRegistrationRefusal::Paid, fn () => $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $registrationId)));
        $participantId = $this->participantOf('Robin Reed');
        // ... and only once they were told that it ends the registration
        $this->assertRefused(GuestRegistrationRefusal::EndsRegistration, fn () => $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $registrationId, [], [self::ROUND], releasedPayments: $payments)));
        $this->messageBus->dispatch(new ChangeGuestRegistration(self::EVENT, $registrationId, [], [self::ROUND], releasedPayments: $payments, mayEnd: true));

        self::assertSame(['Sam Stone' => 'waitlisted'], $this->statuses(), 'The place is not given to the next person by itself');
        self::assertSame(0, $this->rowsIn('guest_registration', "email = 'robin@example.com'"));
        self::assertNotNull($this->database->fetchOne('SELECT paid_at FROM competition_participant WHERE id = ?', [$participantId]), 'The organiser still reads that they had paid');

        $rounds = self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->participantOf('Sam Stone'))->rounds;
        self::assertSame(1, $rounds[self::ROUND]->waitlistPosition);
    }

    /**
     * The caller hears nothing about the address - every one of these returns without a word
     */
    public function testWhatTheAddressHasAlreadyIsSaidOnlyInItsOwnMailbox(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $token = $this->tokenIn($this->mails()[0]);

        // Asked again before the confirmation: the same link
        $this->request('robin  REED', self::EMAIL);
        self::assertSame(1, $this->rowsIn('guest_registration'));
        self::assertSame($token, $this->tokenIn($this->mails()[1]));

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

    /**
     * Five e-mails a day to one address over the whole site - and whoever asks hears the same: a refusal would tell that
     * somebody asked for the address before
     */
    public function testTheSixthMailOfADayIsLeftOutWithoutAWord(): void
    {
        $this->settings();

        for ($try = 1; $try <= 7; $try++) {
            $this->request('Robin Reed', self::EMAIL, isAnotherDay: $try === 1);
        }

        self::assertCount(5, $this->mails());
        $this->assertRefused(GuestRegistrationRefusal::NameInvalid, fn () => $this->request('www.example.com', self::EMAIL, isAnotherDay: false));

        // Another address is another mailbox
        $this->request('Sam Stone', 'sam@example.com');
        self::assertCount(6, $this->mails());
    }

    public function testOnlyWhereTheOrganiserAllowsItAndRegistrationIsOpen(): void
    {
        $this->settings(withoutAccount: false);
        $this->assertRefused(GuestRegistrationRefusal::NotOffered, fn () => $this->request('Robin Reed', self::EMAIL));

        $this->settings();
        $this->assertRefused(GuestRegistrationRefusal::NameInvalid, fn () => $this->request('win at www.example.com', self::EMAIL));
        $this->assertRefused(GuestRegistrationRefusal::NameInvalid, fn () => $this->request('=HYPERLINK("x")', self::EMAIL));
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
        // Removed by the organiser: theirs to put back - no clean-up touches somebody who confirmed
        $this->request('Kim Kelp', 'kim@example.com');
        $this->confirm('Kim Kelp');
        $this->database->executeStatement("UPDATE competition_participant SET deleted_at = " . TestClock::SQL_NOW . " WHERE name = 'Kim Kelp'");
        $this->database->executeStatement("UPDATE guest_registration SET requested_at = requested_at - INTERVAL '24 hours'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->assertRefused(GuestRegistrationRefusal::Expired, fn () => $this->confirm('Robin Reed'));

        // A confirmation of the last second may still be at work: the row goes a quarter of an hour after its link
        $prunes = fn (): mixed => $this->messageBus->dispatch(new PruneGuestRegistrations())->last(HandledStamp::class)?->getResult();
        $this->database->executeStatement("UPDATE guest_registration SET requested_at = requested_at - INTERVAL '14 minutes'");
        self::assertSame(0, $prunes());
        $this->database->executeStatement("UPDATE guest_registration SET requested_at = requested_at - INTERVAL '1 minute'");
        self::assertSame(1, $prunes());
        self::assertSame(['Kim Kelp', 'Sam Stone'], $this->database->fetchFirstColumn('SELECT name FROM guest_registration ORDER BY name'));
    }

    /**
     * Sent again (or confirmed) by its person while the clean-up runs, a request must stay: what makes a row deletable is
     * asked by the statement that deletes it. Two connections are not to be had here, so this pins the one thing it stands
     * on - the clean-up loads no request first.
     */
    public function testTheCleanUpDeletesWithoutReadingTheRequestsFirst(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->database->executeStatement("UPDATE guest_registration SET requested_at = requested_at - INTERVAL '25 hours'");
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reads = new class () {
            public bool $happened = false;

            public function postLoad(): void
            {
                $this->happened = true;
            }
        };
        $entityManager->getEventManager()->addEventListener(Events::postLoad, $reads);

        $deleted = $this->messageBus->dispatch(new PruneGuestRegistrations())->last(HandledStamp::class)?->getResult();

        self::assertFalse($reads->happened, 'Read first and deleted by its id, a renewed request goes with the old ones');
        self::assertSame(1, $deleted);
    }

    public function testTheNameIsChangedAndTheRegistrationCancelledByTheLink(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $this->messageBus->dispatch(new RenameGuestRegistration(self::EVENT, $this->idOf('Robin Reed'), 'Robin Reedman', 'ca', 'Robin Reed', null));
        self::assertSame(['Robin Reedman' => 'reserved'], $this->statuses());
        self::assertSame('ca', $this->database->fetchOne("SELECT country FROM competition_participant WHERE name = 'Robin Reedman'"));

        // Paid: the organiser keeps the record of the payment, the address goes
        $participantId = $this->participantOf('Robin Reedman');
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $participantId));
        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $this->idOf('Robin Reedman')));
        self::assertSame([], $this->statuses());
        self::assertSame(0, $this->rowsIn('guest_registration'));
        $row = $this->database->fetchAssociative('SELECT email, paid_at IS NOT NULL AS paid, deleted_at IS NOT NULL AS deleted FROM competition_participant WHERE id = ?', [$participantId]);
        self::assertSame(['email' => null, 'paid' => true, 'deleted' => true], $row);
    }

    /**
     * The page is open while the organiser corrects the row: saved, it changes only what the person changed on it
     */
    public function testARenameChangesOnlyWhatThePersonChanged(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $id = $this->idOf('Robin Reed');
        $participantId = $this->participantOf('Robin Reed');
        $rename = function (string $name, null|string $country, string $shownName, null|string $shownCountry) use ($id, $participantId): array {
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->messageBus->dispatch(new RenameGuestRegistration(self::EVENT, $id, $name, $country, $shownName, $shownCountry));

            return $this->database->fetchNumeric('SELECT name, country FROM competition_participant WHERE id = ?', [$participantId]) ?: [];
        };

        // A country only - the name typed no visitor could have stays, shown on the page or not
        $this->database->executeStatement("UPDATE competition_participant SET name = 'Robin @ Club' WHERE id = ?", [$participantId]);
        self::assertSame(['Robin @ Club', 'ca'], $rename('Robin Reed', 'ca', 'Robin Reed', ''));
        self::assertSame(['Robin @ Club', 'us'], $rename('Robin @ Club', 'us', 'Robin @ Club', 'ca'));

        // The name only, the country corrected meanwhile
        $this->database->executeStatement("UPDATE competition_participant SET country = 'de' WHERE id = ?", [$participantId]);
        self::assertSame(['Robin Reedman', 'de'], $rename('Robin Reedman', 'us', 'Robin @ Club', 'us'));
        self::assertSame(['Robin Reedman', null], $rename('Robin Reedman', '', 'Robin Reedman', 'de'));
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
        $this->assertRefused(GuestRegistrationRefusal::NotYours, fn () => $this->messageBus->dispatch(new RenameGuestRegistration(self::EVENT, $id, 'Robin', null, 'Robin Reed', null)));

        // Removed by the organiser, they may ask again - nothing of the old registration changes before they confirm
        $this->request('Robin Reed', self::EMAIL);
        self::assertSame(1, $this->rowsIn('guest_registration', 'participant_id IS NULL'));
        self::assertSame(1, $this->rowsIn('guest_registration', 'participant_id IS NOT NULL'));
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

    /**
     * The event lost its date after somebody registered - postponed, or never coming back
     */
    public function testAnEventThatLostItsDateKeepsTheAddressesForAWhileAndNotForEver(): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $this->database->executeStatement("INSERT INTO competition_participant (id, name, country, competition_id, source, email) VALUES (?, 'Lee Listed', NULL, ?, 'manual', 'lee@example.com')", [Uuid::uuid7()->toString(), self::EVENT]);
        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $addresses = fn (): array => $this->database->fetchFirstColumn('SELECT email FROM competition_participant WHERE competition_id = ? AND email IS NOT NULL ORDER BY email', [self::EVENT]);

        // Without a round: a year from their own confirmation, however long the event has no date
        $confirmed = fn (string $ago): int|string => $this->database->executeStatement('UPDATE guest_registration SET confirmed_at = ' . TestClock::SQL_NOW . " - INTERVAL '$ago'");
        $this->database->executeStatement('UPDATE competition_round SET competition_id = ? WHERE competition_id = ?', [CompetitionFixture::COMPETITION_WJPC_2024, self::EVENT]);
        $confirmed('11 months');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(['lee@example.com', self::EMAIL], $addresses());
        self::assertSame(1, $this->rowsIn('guest_registration'));
        $confirmed('12 months 1 day');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $this->rowsIn('guest_registration'));
        // What the organiser wrote themselves has nothing to count from (participant-linking.md D15)
        self::assertSame(['lee@example.com'], $addresses());
        self::assertSame(['Lee Listed' => null, 'Robin Reed' => 'reserved'], $this->statuses());
    }

    /**
     * Postponed, its rounds still on their old days: nobody loses their link for that - the later of the two days counts
     */
    #[DataProvider('eventsWithoutADate')]
    public function testAnEventThatLostItsDateKeepsTheAddressesUntilTheLaterOfTwoDays(string $confirmed, string $lastRound, bool $isDayKnown, bool $stays): void
    {
        $this->settings();
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $this->database->executeStatement('UPDATE guest_registration SET confirmed_at = ' . TestClock::SQL_NOW . " - INTERVAL '$confirmed'");
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '$lastRound', day_known = ? WHERE competition_id = ?", [$isDayKnown, self::EVENT], [ParameterType::BOOLEAN]);

        $this->messageBus->dispatch(new EraseParticipantEmails());

        self::assertSame($stays ? 1 : 0, $this->rowsIn('guest_registration'));
        self::assertSame($stays ? 1 : 0, $this->rowsIn('competition_participant', 'email IS NOT NULL'));
    }

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function eventsWithoutADate(): iterable
    {
        yield 'a round long ago, confirmed not a year ago' => ['11 months', '300 days', true, true];
        yield 'confirmed long ago, a round not long ago' => ['13 months', '59 days', true, true];
        yield 'both long ago' => ['13 months', '62 days', true, false];
        yield 'a round of a week, over only at its end' => ['13 months', '62 days', false, true];
        yield 'a round of a week, long over' => ['13 months', '68 days', false, false];
    }

    /**
     * An organiser may give only the last day: it is a date like any other
     */
    public function testAnEventWithOnlyItsLastDayTakesGuestsAndTheirAddressesGoSixtyDaysAfterIt(): void
    {
        $this->settings();
        $lastDay = function (string $day): void {
            $this->database->executeStatement('UPDATE competition SET date_from = NULL, date_to = ' . TestClock::SQL_TODAY . " $day WHERE id = ?", [self::EVENT]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        };
        $lastDay('+ 60');
        $this->request('Robin Reed', self::EMAIL);
        $this->confirm('Robin Reed');
        // Neither the round nor the confirmation counts then
        $this->database->executeStatement('UPDATE guest_registration SET confirmed_at = ' . TestClock::SQL_NOW . " - INTERVAL '13 months'");
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '300 days' WHERE competition_id = ?", [self::EVENT]);

        $lastDay('- 59');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $this->rowsIn('guest_registration'));
        $lastDay('- 62');
        $this->messageBus->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $this->rowsIn('guest_registration'));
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
    private function request(string $name, string $email, array $rounds = [], bool $isAnotherDay = true): void
    {
        if ($isAnotherDay) {
            self::getContainer()->get('limiter.guest_registration_email')->create($email)->reset();
        }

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

    /** The database has only its hash */
    private function tokenIn(TemplatedEmail $mail): string
    {
        self::assertSame(1, preg_match('~/en/registration/(\w+)~', (string) $mail->getHtmlBody(), $link));

        return $link[1];
    }

    /**
     * @return list<string> what the registration's page names before it is given up (RoundPayment::$id)
     */
    private function paymentsOf(string $name): array
    {
        return array_map(static fn (RoundPayment $payment): string => $payment->id, self::getContainer()->get(GetRoundRegistrations::class)->ofParticipant(self::EVENT, $this->participantOf($name))->payments());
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
