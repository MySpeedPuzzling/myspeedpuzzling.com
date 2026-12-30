<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\PromoteParticipantFromWaitlist;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * "You have a spot at …" (docs/features/competitions-management/registration.md "A spot from the waitlist")
 */
final class SpotGivenNotificationsTest extends RoundRegistrationTestCase
{
    private const string EVENT_NAME = 'Czech National Championship 2024';

    public function testASpotAtTheEventIsToldOnce(): void
    {
        $this->waitForTheEvent();
        $promote = new PromoteParticipantFromWaitlist(self::EVENT, $this->rowOf(self::ADMIN));

        $this->messageBus->dispatch($promote);
        // A second click, another device
        $this->messageBus->dispatch($promote);

        $line = $this->lineOf(self::ADMIN);
        self::assertSame('You have a spot at ' . self::EVENT_NAME . '. You were on the waitlist.', $this->said($line));
        self::assertSame([], $this->linesOf(self::REGULAR));

        $push = self::getContainer()->get(PushComposer::class)->forNotification($line, '018d0000-0000-7000-8000-0000000000aa', 'en');
        self::assertNotNull($push);
        self::assertSame('You have a spot!', $push->title);
        self::assertSame('You have a spot at ' . self::EVENT_NAME . '. You were on the waitlist.', $push->body);
        self::assertSame(PushCategory::Waitlist, $push->category);
    }

    public function testGivenTakenBackAndGivenAgainIsOneLine(): void
    {
        $this->waitForTheEvent();
        $participantId = $this->rowOf(self::ADMIN);
        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $participantId));
        $this->database->executeStatement('UPDATE notification SET read_at = ' . TestClock::SQL_NOW . ' WHERE type = ?', [NotificationType::SpotGiven->value]);
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = ?", [$participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $participantId));

        self::assertNull($this->lineOf(self::ADMIN)->readAt, 'new again');
    }

    public function testNoPushOnceTheSpotIsGoneAgain(): void
    {
        $this->waitForTheEvent();
        $participantId = $this->rowOf(self::ADMIN);
        $this->messageBus->dispatch(new RegisterPushDevice(self::ADMIN, 'install-spot', PushPlatform::Android, 'waitlist-token', PushEnvironment::Production, '1.4.0'));
        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $participantId));
        $id = $this->database->fetchOne('SELECT id FROM notification WHERE type = ?', [NotificationType::SpotGiven->value]);
        self::assertIsString($id);
        $created = new NotificationCreated(Uuid::fromString($id), Uuid::fromString(self::ADMIN), NotificationType::SpotGiven);
        $push = self::getContainer()->get(PushOnNotificationCreated::class);
        $sent = fn (): mixed => $this->database->fetchOne('SELECT COUNT(*) FROM sent_push WHERE player_id = ?', [self::ADMIN]);

        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [$participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $before = $sent();
        $push($created);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame($before, $sent());

        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = NULL WHERE id = ?', [$participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $push($created);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertNotSame($before, $sent());
    }

    public function testAnOrganiserWhoGivesThemselvesASpotIsNotTold(): void
    {
        $this->waitForTheEvent();
        TestingViewer::signIn(self::getContainer(), self::ADMIN);

        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $this->rowOf(self::ADMIN)));

        self::assertSame('reserved', $this->eventStatusOf(self::ADMIN));
        self::assertSame([], $this->linesOf(self::ADMIN));
    }

    public function testASpotGivenWithThePaymentIsToldToo(): void
    {
        $this->waitForTheEvent();

        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $this->rowOf(self::ADMIN), promoteFromWaitlist: true));
        self::assertCount(1, $this->linesOf(self::ADMIN));

        // Their spot already: only the payment is new
        $this->messageBus->dispatch(new MarkParticipantPaid(self::EVENT, $this->rowOf(self::REGULAR)));
        self::assertSame([], $this->linesOf(self::REGULAR));
    }

    public function testTheWaitlistOfAnEventThatStopsManagingRegistrationIsTold(): void
    {
        $this->waitForTheEvent();

        $this->settings(managed: false);

        self::assertCount(1, $this->linesOf(self::ADMIN));
        self::assertSame([], $this->linesOf(self::REGULAR));
    }

    public function testARoundIsNamedWhenItIsOne(): void
    {
        $this->waitForRounds();

        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlace, self::SECOND);
        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlace, self::SECOND);

        self::assertSame('You have a spot in Second round at ' . self::EVENT_NAME . '. You were on the waitlist.', $this->said($this->lineOf(self::ADMIN)));
    }

    public function testSeveralRoundsAreOneLine(): void
    {
        $this->waitForRounds();

        $this->manage(self::ADMIN, RoundRegistrationAction::GivePlaceAndMarkPaid);

        self::assertSame('You have a spot at ' . self::EVENT_NAME . '. You were on the waitlist.', $this->said($this->lineOf(self::ADMIN)));
    }

    public function testNothingForADraftOrAnEventThatIsOver(): void
    {
        $this->waitForTheEvent();

        foreach (['is_draft = true', "is_draft = false, date_from = '2024-01-01', date_to = '2024-01-02'"] as $state) {
            $this->database->executeStatement("UPDATE competition SET {$state} WHERE id = ?", [self::EVENT]);
            $this->database->executeStatement("UPDATE competition_round SET starts_at = '2024-01-01 10:00:00' WHERE competition_id = ? AND ? LIKE '%date_to%'", [self::EVENT, $state]);
            $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = ?", [$this->rowOf(self::ADMIN)]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();

            $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $this->rowOf(self::ADMIN)));

            self::assertSame('reserved', $this->eventStatusOf(self::ADMIN));
            self::assertSame([], $this->linesOf(self::ADMIN), $state);
        }
    }

    public function testNoLineWhileTheEventIsNotPublic(): void
    {
        $this->waitForTheEvent();
        $this->messageBus->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, $this->rowOf(self::ADMIN)));
        $bell = fn (): int => self::getContainer()->get(GetNotifications::class)->bellForReader(self::ADMIN)->aboutYou;
        $before = $bell();

        // The event page is not found then
        foreach ([['is_draft = true', 'is_draft = false'], ['rejected_at = ' . TestClock::SQL_NOW, 'rejected_at = NULL']] as [$hidden, $public]) {
            $this->database->executeStatement("UPDATE competition SET {$hidden} WHERE id = ?", [self::EVENT]);
            self::assertSame([], $this->linesOf(self::ADMIN), $hidden);
            self::assertSame($before - 1, $bell(), $hidden);
            $this->database->executeStatement("UPDATE competition SET {$public} WHERE id = ?", [self::EVENT]);
            $this->lineOf(self::ADMIN);
        }
    }

    /**
     * Whoever switched the other news of events off still hears of a spot, and the other way round
     */
    public function testItHasASwitchOfItsOwn(): void
    {
        $targets = self::getContainer()->get(GetPushTargets::class);
        self::assertTrue($targets->settingsOf(self::ADMIN)[PushCategory::Waitlist->value]);

        $this->messageBus->dispatch(new EditPushSettings(self::ADMIN, [PushCategory::Events->value => false]));
        self::assertTrue($targets->settingsOf(self::ADMIN)[PushCategory::Waitlist->value]);

        $this->messageBus->dispatch(new EditPushSettings(self::ADMIN, [PushCategory::Events->value => true, PushCategory::Waitlist->value => false]));
        self::assertTrue($targets->settingsOf(self::ADMIN)[PushCategory::Events->value]);
        self::assertFalse($targets->settingsOf(self::ADMIN)[PushCategory::Waitlist->value]);
    }

    /**
     * One spot, taken: the next one waits
     */
    private function waitForTheEvent(): void
    {
        $this->settings(managed: true);
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::REGULAR));
        $this->messageBus->dispatch(new JoinCompetition(self::EVENT, self::ADMIN));
        self::assertSame('waitlisted', $this->eventStatusOf(self::ADMIN));
    }

    private function waitForRounds(): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, 1, false), new RoundPlaces(self::SECOND, 1, false)]);
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->choose(self::ADMIN, [self::FIRST, self::SECOND]);
        self::assertSame('waitlisted', $this->eventStatusOf(self::ADMIN));
    }

    private function settings(bool $managed): void
    {
        $this->messageBus->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: $managed,
            capacity: 1,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
        ));
    }

    private function lineOf(string $playerId): PlayerNotification
    {
        $lines = $this->linesOf($playerId);
        self::assertCount(1, $lines);

        return $lines[0];
    }

    /**
     * @return list<PlayerNotification>
     */
    private function linesOf(string $playerId): array
    {
        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($playerId, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::SpotGiven,
        ));
    }

    /**
     * The sentence of the bell
     */
    private function said(PlayerNotification $line): string
    {
        // "2 hours ago" is written in the language of the request
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));
        $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));
        self::assertStringStartsWith('/en/events/', (string) $row->filter('.ntf-sentence')->attr('href'));

        return $row->filter('.ntf-sentence')->text();
    }
}
