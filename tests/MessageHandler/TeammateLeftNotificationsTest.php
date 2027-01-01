<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ClaimParticipant;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * "Kim is no longer in your pair" (docs/features/competitions-management/registration.md "Somebody leaves a pair or team")
 */
final class TeammateLeftNotificationsTest extends RoundRegistrationTestCase
{
    private const string TEAM = '018d0005-0000-0000-0000-0000000000e1';
    private const string OTHER_TEAM = '018d0005-0000-0000-0000-0000000000e2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = ?", [self::SECOND]);
        $this->database->executeStatement("UPDATE competition_round SET category = 'team' WHERE id = ?", [self::FIRST]);
        $this->byRound(withoutAccount: true);
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->choose(self::ADMIN, [self::FIRST, self::SECOND]);
        $this->database->executeStatement("UPDATE competition_participant SET name = 'Kim Novak' WHERE id = ?", [$this->rowOf(self::REGULAR)]);
    }

    public function testWhoStaysReadsItOnceAndWhoLeavesDoesNot(): void
    {
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));

        $this->leave();

        $line = $this->lineOf(self::ADMIN);
        self::assertSame('pair', $line->teammateLeftWords());
        self::assertSame('Kim Novak', $line->participantLinkParticipantName);
        self::assertSame('Kim Novak is no longer in your pair for Second round at Czech National Championship 2024', $this->said($line));
        self::assertSame([], $this->linesOf(self::REGULAR));

        // Again: there is nothing left to give back
        $this->leave();
        self::assertCount(1, $this->linesOf(self::ADMIN));
    }

    public function testSeveralRoundsAreOneLine(): void
    {
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));
        $this->team(self::OTHER_TEAM, self::FIRST, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));

        $this->leave();

        self::assertSame('Kim Novak is no longer in your pair or team for several rounds at Czech National Championship 2024', $this->said($this->lineOf(self::ADMIN)));
    }

    public function testARoundThatBeganIsStillPlayedTogether(): void
    {
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));
        $this->team(self::OTHER_TEAM, self::FIRST, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));
        $this->startsAt(self::FIRST, '-1 hour');

        $this->leave();

        self::assertSame('Second round', $this->lineOf(self::ADMIN)->roundName);
    }

    public function testNobodyIsNamedAcrossABlockEitherWay(): void
    {
        $this->team(self::TEAM, self::FIRST, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));
        $this->leave();
        self::assertSame('Kim Novak', $this->lineOf(self::ADMIN)->participantLinkParticipantName);

        foreach ([[self::ADMIN, self::REGULAR], [self::REGULAR, self::ADMIN]] as [$blocker, $blocked]) {
            $this->database->executeStatement('DELETE FROM user_block');
            $this->database->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, ?, 'self')",
                [Uuid::uuid7()->toString(), $blocker, $blocked, $this->now()->format('Y-m-d H:i:s')],
            );

            self::assertSame('Somebody is no longer in your team for Final Round at Czech National Championship 2024', $this->said($this->lineOf(self::ADMIN)));
        }
    }

    public function testNoLineWhileTheEventIsNotPublic(): void
    {
        $this->team(self::TEAM, self::FIRST, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));
        $this->leave();

        // "Your registration" is not found then
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = ?', [self::EVENT]);
        self::assertSame([], $this->linesOf(self::ADMIN));
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = ?', [self::EVENT]);
        $this->lineOf(self::ADMIN);
    }

    public function testTheNameIsTheOneTheEventShows(): void
    {
        $this->database->executeStatement("UPDATE competition SET participant_names = 'always', date_from = '2027-02-01', date_to = NULL WHERE id = ?", [self::EVENT]);
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));

        $this->leave();

        self::assertSame('Kim N.', $this->lineOf(self::ADMIN)->participantLinkParticipantName);
    }

    public function testANameTheOrganisersHidIsNotInTheLine(): void
    {
        $this->database->executeStatement("UPDATE competition SET date_from = '2027-02-01', date_to = NULL WHERE id = ?", [self::EVENT]);
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));
        $this->database->executeStatement('UPDATE competition_participant SET name_hidden_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [$this->rowOf(self::REGULAR)]);

        $this->leave();

        $line = $this->said($this->lineOf(self::ADMIN));
        self::assertStringNotContainsString('Kim', $line);
        self::assertStringNotContainsString('John', $line);
    }

    public function testSomebodyWithoutAnAccountLeavesAndIsNotToldThemselves(): void
    {
        $guest = Uuid::uuid7()->toString();
        $registration = Uuid::uuid7()->toString();
        $now = $this->now()->format('Y-m-d H:i:s');
        $this->database->insert('competition_participant', ['id' => $guest, 'competition_id' => self::EVENT, 'name' => 'Gia Green', 'source' => 'self_joined', 'registration_status' => 'reserved', 'registered_at' => $now]);
        $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $guest, 'round_id' => self::SECOND]);
        $this->database->insert('guest_registration', ['id' => $registration, 'competition_id' => self::EVENT, 'participant_id' => $guest, 'name' => 'Gia Green', 'email' => 'gia@example.com', 'locale' => 'en', 'round_ids' => '[]', 'requested_at' => $now, 'confirmed_at' => $now]);
        $this->team(self::TEAM, self::SECOND, $guest, $this->rowOf(self::ADMIN));

        $this->messageBus->dispatch(new CancelGuestRegistration(self::EVENT, $registration));

        self::assertSame('Gia Green', $this->lineOf(self::ADMIN)->participantLinkParticipantName);
    }

    /**
     * Another name of the event: the rounds still ahead are given back, so whom they played with hears of it
     */
    public function testTakingAnotherNameIsLeavingToo(): void
    {
        $this->listed('Kimberly Novak');
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));

        $this->messageBus->dispatch(new ClaimParticipant(self::EVENT, self::REGULAR, self::LISTED));

        self::assertSame('Kim Novak', $this->lineOf(self::ADMIN)->participantLinkParticipantName);
    }

    public function testNothingForADraftARoundThatIsOverOrAnOnlineEventWithoutQuestions(): void
    {
        $this->team(self::TEAM, self::SECOND, $this->rowOf(self::REGULAR), $this->rowOf(self::ADMIN));

        foreach (['is_draft = true', 'is_draft = false, is_online = true'] as $state) {
            $this->database->executeStatement("UPDATE competition SET {$state} WHERE id = ?", [self::EVENT]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->leave();
            $this->database->executeStatement('UPDATE competition_participant SET deleted_at = NULL WHERE competition_id = ?', [self::EVENT]);
        }

        $this->database->executeStatement('UPDATE competition SET is_online = false WHERE id = ?', [self::EVENT]);
        $this->startsAt(self::SECOND, '-1 day');
        $this->startsAt(self::FIRST, '-1 day');
        $this->leave();

        self::assertSame([], $this->linesOf(self::ADMIN));
    }

    private function leave(): void
    {
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::REGULAR));
    }

    private function team(string $id, string $roundId, string ...$participantIds): void
    {
        $this->database->insert('competition_team', ['id' => $id, 'round_id' => $roundId, 'name' => null]);

        foreach ($participantIds as $participantId) {
            self::assertSame(1, $this->database->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE participant_id = ? AND round_id = ?', [$id, $participantId, $roundId]));
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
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
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::TeammateLeft,
        ));
    }

    /**
     * The sentence of the bell
     */
    private function said(PlayerNotification $line): string
    {
        // "2 hours ago" is written in the language of the request
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));
        $html = self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]);
        $row = new Crawler($html);
        self::assertSame('/en/my-registration/' . self::EVENT, $row->filter('.ntf-sentence')->attr('href'));

        return $row->filter('.ntf-sentence')->text();
    }
}
