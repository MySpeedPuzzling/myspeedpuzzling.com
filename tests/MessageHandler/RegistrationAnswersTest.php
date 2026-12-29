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
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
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

    private function settings(bool $tick, bool $byRound = false): void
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
            questions: new RegistrationQuestions('We keep a list.', $tick),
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

    private function assertMissing(object $message): void
    {
        try {
            $this->dispatch($message);
        } catch (RegistrationAnswersMissing $missing) {
            self::assertSame([RegistrationAnswerRefusal::PrivacyNotTicked], $missing->refusals);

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
