<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the organiser asks at a registration (docs/features/competitions-management/registration.md "Who gets my data?"),
 * through the real bus: the handlers ask too, only of who registers now, and nothing stays behind.
 */
final class RegistrationAnswersTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;

    public function testNobodyRegistersWithoutTheTick(): void
    {
        $this->settings(tick: true);
        $this->assertMissing(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        $this->assertMissing($this->request());

        $this->settings(tick: true, byRound: true);
        $this->assertMissing(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::ROUND]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM guest_registration WHERE competition_id = ?'));
    }

    public function testATextWithoutATickAsksAndKeepsNothing(): void
    {
        $this->settings(tick: false);
        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: new RegistrationAnswers(privacyTicked: true)));
        self::assertSame(0, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?'));
    }

    public function testWhoAskedBeforeTheQuestionIsStillConfirmed(): void
    {
        $this->settings(tick: false);
        $this->dispatch($this->request());
        $this->settings(tick: true);
        $this->dispatch(new ConfirmGuestRegistration(self::EVENT, $this->guestId()));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?'));
        self::assertSame(0, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));
    }

    public function testTheMomentGoesWhenTheRegistrationIsCancelled(): void
    {
        $this->settings(tick: true);
        $ticked = new RegistrationAnswers(privacyTicked: true);
        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: $ticked));
        $this->dispatch($this->request($ticked));
        $id = $this->guestId();
        $this->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
        self::assertSame(2, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));

        $this->dispatch(new LeaveCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        self::assertSame(1, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));

        $this->dispatch(new CancelGuestRegistration(self::EVENT, $id));
        self::assertSame(0, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?'), 'The rows stay as removed ones');
    }

    public function testTheMomentGoesWithTheAccount(): void
    {
        $this->settings(tick: true);
        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES, answers: new RegistrationAnswers(privacyTicked: true)));
        self::assertSame(1, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));

        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?'));
        self::assertSame(0, $this->number('SELECT COUNT(privacy_ticked_at) FROM competition_participant WHERE competition_id = ?'));
    }

    public function testAPhoneNumberIsKeptOnlyWhereItIsAskedAndGoesWithTheRegistration(): void
    {
        $answers = new RegistrationAnswers(phone: ' 012  345 678 ');
        $phones = fn (): array => self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT phone FROM competition_participant WHERE competition_id = ? AND phone IS NOT NULL', [self::EVENT]);

        $this->settings(tick: false);
        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: $answers));
        self::assertSame([], $phones(), 'Nobody asked');
        $this->dispatch(new LeaveCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));

        $this->settings(tick: false, phone: RegistrationPhoneQuestion::Required);
        $this->assertMissing(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN), RegistrationAnswerRefusal::PhoneMissing);
        $this->assertMissing($this->request(new RegistrationAnswers(phone: 'call me')), RegistrationAnswerRefusal::PhoneInvalid);
        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: $answers));
        self::assertSame(['012 345 678'], $phones());
        $this->dispatch(new LeaveCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        self::assertSame([], $phones());

        // Without an account it waits with the request and goes along when that is confirmed
        $this->dispatch($this->request($answers));
        $id = $this->guestId();
        self::assertSame(1, $this->number('SELECT COUNT(phone) FROM guest_registration WHERE competition_id = ?'));
        $this->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
        self::assertSame(0, $this->number('SELECT COUNT(phone) FROM guest_registration WHERE competition_id = ?'));
        self::assertSame(['012 345 678'], $phones());
        $this->dispatch(new CancelGuestRegistration(self::EVENT, $id));
        self::assertSame([], $phones());
    }

    public function testAPhoneNumberGoesWithTheAccountAndSixtyDaysAfterTheEvent(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $phones = fn (): int => $this->number('SELECT COUNT(phone) FROM competition_participant WHERE competition_id = ?');
        $day = static fn (string $dateFrom): int|string => $database->executeStatement("UPDATE competition SET date_from = $dateFrom, date_to = NULL WHERE id = ?", [self::EVENT]);
        $registered = static fn (string $ago): int|string => $database->executeStatement('UPDATE competition_participant SET registered_at = ' . TestClock::SQL_NOW . " - INTERVAL '$ago' WHERE competition_id = ?", [self::EVENT]);
        $this->settings(tick: false, phone: RegistrationPhoneQuestion::Optional);
        $answers = new RegistrationAnswers(phone: '012 345 678');
        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN, answers: $answers));
        // Somebody at an event of this week: nothing here is about them
        $elsewhere = static fn (): mixed => $database->fetchOne('SELECT phone FROM competition_participant WHERE id = ?', [OfficialResultsFixture::PARTICIPANT_IVAN]);
        $database->executeStatement("UPDATE competition_participant SET phone = '999 888 777' WHERE id = ?", [OfficialResultsFixture::PARTICIPANT_IVAN]);
        $database->executeStatement('UPDATE competition SET date_from = ' . TestClock::SQL_TODAY . ', date_to = NULL WHERE id = ?', [OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        $day(TestClock::SQL_TODAY . ' - 59');
        $this->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $phones());
        $day(TestClock::SQL_TODAY . ' - 62');
        $this->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $phones(), 'With an account too, and without any e-mail address');

        // The event lost its date: a year after the registration, never before its last round is long over
        $database->executeStatement("UPDATE competition_participant SET phone = '012 345 678' WHERE competition_id = ? AND deleted_at IS NULL", [self::EVENT]);
        $day('NULL');
        $registered('13 months');
        $this->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $phones(), 'Its round is still to come');
        $database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '70 days' WHERE competition_id = ?", [self::EVENT]);
        $registered('11 months');
        $this->dispatch(new EraseParticipantEmails());
        self::assertSame(1, $phones());
        $registered('13 months');
        $this->dispatch(new EraseParticipantEmails());
        self::assertSame(0, $phones());
        self::assertSame('999 888 777', $elsewhere());

        $this->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES));
        $database->executeStatement("UPDATE competition_participant SET phone = '012 345 678' WHERE competition_id = ?", [self::EVENT]);
        $rows = $this->number('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?');
        self::assertGreaterThan(1, $rows);
        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_ADMIN));
        self::assertSame($rows - 1, $this->number('SELECT COUNT(phone) FROM competition_participant WHERE competition_id = ?'), 'Only the number of the deleted account');
        self::assertSame('999 888 777', $elsewhere());
    }

    private function settings(bool $tick, bool $byRound = false, RegistrationPhoneQuestion $phone = RegistrationPhoneQuestion::Off): void
    {
        $this->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings($byRound, places: []),
            withoutAccount: true,
            questions: new RegistrationQuestions('We keep a list.', $tick, $phone),
        ));
    }

    private function guestId(): string
    {
        $id = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM guest_registration WHERE competition_id = ?', [self::EVENT]);
        self::assertIsString($id);

        return $id;
    }

    private function request(RegistrationAnswers $answers = new RegistrationAnswers()): RequestGuestRegistration
    {
        self::getContainer()->get('limiter.guest_registration_email')->create('answers@example.com')->reset();

        return new RequestGuestRegistration(self::EVENT, 'Robin Reed', null, 'answers@example.com', 'en', [], answers: $answers);
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function assertMissing(object $message, RegistrationAnswerRefusal $refusal = RegistrationAnswerRefusal::PrivacyNotTicked): void
    {
        try {
            $this->dispatch($message);
        } catch (RegistrationAnswersMissing $missing) {
            self::assertSame([$refusal], $missing->refusals);

            return;
        }

        self::fail('Must be refused: ' . $message::class);
    }

    private function number(string $sql): int
    {
        $number = self::getContainer()->get(Connection::class)->fetchOne($sql, [self::EVENT]);
        self::assertIsInt($number);

        return $number;
    }
}
