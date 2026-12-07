<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ConversationReport;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\Message\ResolveReport;
use SpeedPuzzling\Web\MessageHandler\ReportContentHandler;
use SpeedPuzzling\Web\MessageHandler\ReportConversationHandler;
use SpeedPuzzling\Web\Query\GetReports;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\ReportOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ReportStatus;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class ReportConversationHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private GetReports $getReports;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->getReports = $container->get(GetReports::class);
    }

    /**
     * The team hears about a chat report the same way as about a reported profile, result or listing - one e-mail to
     * the moderation address with the reporter's words and a link to the report; the chat's messages stay out of it
     */
    public function testAReportIsStoredAndEmailedToTheModeratorsWithoutTheMessages(): void
    {
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, "He keeps <b>insulting</b> me\nevery day");

        $reports = $this->pendingWithReason("He keeps <b>insulting</b> me\nevery day");
        self::assertCount(1, $reports);
        $report = $reports[0];
        self::assertSame(ReportStatus::Pending, $report->status);
        self::assertSame(ConversationFixture::CONVERSATION_MARKETPLACE, $report->conversationId);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $report->reportedPlayerId);

        self::assertQueuedEmailCount(1);
        $messages = self::getMailerMessages();
        self::assertCount(1, $messages, 'only the moderators get an e-mail - nothing goes to the reporter');
        $email = $messages[0];
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(
            [SupportContact::EMAIL],
            array_map(static fn (Address $address): string => $address->getAddress(), $email->getTo()),
        );
        self::assertSame('MySpeedPuzzling report: chat', $email->getSubject());

        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('He keeps &lt;b&gt;insulting&lt;/b&gt; me<br />', $html, 'the reporter\'s words, escaped');
        self::assertStringNotContainsString('<b>insulting</b>', $html);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' (#player4)', $html);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $html, 'who the chat is with');
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES, $html);
        self::assertStringContainsString('About the puzzle:', $html);
        self::assertStringContainsString('The chat (no messages', $html);
        self::assertStringNotContainsString('copy taken when it was sent', $html);
        self::assertStringContainsString('/admin/moderation/report/' . $report->reportId, $html);
        self::assertStringContainsString('Open the report', $html);

        // The fixture chat's messages (ChatMessageFixture) - private, read on the admin conversation log, never mailed
        self::assertStringNotContainsString('is this puzzle still available', $html);
        self::assertStringNotContainsString('buying or swapping', $html);
    }

    public function testAPlayerWithoutANameIsNamedByTheirCodeOnce(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET name = NULL WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'Nameless reporter');

        $html = $this->onlyEmailHtml();
        self::assertStringContainsString('<b>Reported by:</b> #PLAYER4', $html);
        self::assertStringNotContainsString('(#player4)', $html);
    }

    public function testReportingAgainWhileTheFirstReportWaitsIsStoredWithoutAnotherEmail(): void
    {
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'Spam again');
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'Spam again');

        self::assertCount(2, $this->pendingWithReason('Spam again'), 'every report is stored and listed, as before');
        self::assertQueuedEmailCount(1);
    }

    public function testAReportOfAChatWithAReportStillWaitingFromTheFixturesSendsNoEmail(): void
    {
        // ConversationReportFixture::REPORT_PENDING (2 hours old) - PLAYER_REGULAR already reported this chat
        $this->report(PlayerFixture::PLAYER_REGULAR, ConversationFixture::CONVERSATION_ACCEPTED, 'Test report reason');

        $reports = $this->pendingWithReason('Test report reason');
        self::assertCount(1, $reports);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $reports[0]->reportedPlayerId);
        self::assertQueuedEmailCount(0);
    }

    /**
     * Report, report again, the team resolves the first from the e-mail's link: the second (same player, same chat)
     * closes with it - a later report reaches the team again
     */
    public function testResolvingAReportClosesTheSameCaseAndALaterReportIsEmailedAgain(): void
    {
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'First report');
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'Second report');
        self::assertQueuedEmailCount(1);

        $first = $this->pendingWithReason('First report')[0];
        $this->messageBus->dispatch(new ResolveReport(
            reportId: $first->reportId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            status: ReportStatus::Resolved,
            adminNote: 'Warned',
        ));

        self::assertSame([], $this->pendingWithReason('First report'));
        self::assertSame([], $this->pendingWithReason('Second report'), 'the same case closed with it');
        $second = array_values(array_filter(
            $this->getReports->all(),
            static fn (ReportOverview $row): bool => $row->reason === 'Second report',
        ));
        self::assertCount(1, $second);
        self::assertSame(ReportStatus::Resolved, $second[0]->status);

        // Another player's pending report of another chat is not part of the case
        self::assertSame(ReportStatus::Pending, $this->getReports->byId(ConversationReportFixture::REPORT_PENDING)->status);

        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'It started again');
        self::assertQueuedEmailCount(2);
    }

    public function testAReportWaitingForMoreThanADayDoesNotHoldTheEmailBack(): void
    {
        $now = self::getContainer()->get(ClockInterface::class)->now();
        $this->storePendingReports(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 1, $now->modify('-2 days'));

        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'Still going on');

        self::assertQueuedEmailCount(1);
    }

    public function testOverTheDailyLimitTheReportIsStoredWithoutAnEmail(): void
    {
        $now = self::getContainer()->get(ClockInterface::class)->now();
        // The limit is reached on another chat - the one reported next has nothing waiting from this player
        $this->storePendingReports(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_PENDING, ReportContentHandler::MAX_REPORTS_PER_DAY, $now->modify('-1 hour'));

        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'One too many');

        self::assertCount(1, $this->pendingWithReason('One too many'));
        self::assertQueuedEmailCount(0);
    }

    public function testALongReasonIsCut(): void
    {
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, '  ' . str_repeat('ž', 600) . '  ');

        $reports = $this->pendingWithReason(str_repeat('ž', ReportConversationHandler::MAX_REASON_LENGTH));
        self::assertCount(1, $reports, 'trimmed and cut to the length the form allows (characters, not bytes)');
    }

    public function testOnlyParticipantCanReport(): void
    {
        try {
            // PLAYER_WITH_FAVORITES is not a participant of CONVERSATION_ACCEPTED
            $this->report(PlayerFixture::PLAYER_WITH_FAVORITES, ConversationFixture::CONVERSATION_ACCEPTED, 'Should not work');
            self::fail('A player outside the chat cannot report it');
        } catch (ConversationNotFound) {
        }

        self::assertQueuedEmailCount(0);
    }

    public function testAChatWithADeletedAccountIsReportedWithTheStoredName(): void
    {
        // CONVERSATION_PENDING: PLAYER_WITH_STRIPE (initiator) -> PLAYER_REGULAR (recipient)
        $this->messageBus->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_PENDING, 'They left after this');

        $html = $this->onlyEmailHtml();
        self::assertStringContainsString('chat of ' . PlayerFixture::PLAYER_REGULAR_NAME . ' (deleted account)', $html);
    }

    /**
     * Deleting an account keeps the chat and its reports (DeletePlayerHandler) - both stay on the admin pages: the
     * report about the deleted player with the name stored on the conversation, the deleted player's own report
     * without a reporter but with the right reported player
     */
    public function testReportsStayListedWhenEitherSideOfTheChatDeletedTheAccount(): void
    {
        // CONVERSATION_PENDING: PLAYER_WITH_STRIPE (initiator) -> PLAYER_REGULAR (recipient)
        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_PENDING, 'About a deleted account');

        $this->messageBus->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $about = $this->pendingWithReason('About a deleted account');
        self::assertCount(1, $about);
        self::assertNull($about[0]->reportedPlayerId);
        self::assertNull($about[0]->reportedPlayerCode);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $about[0]->reportedPlayerName, 'the name stored on the conversation');
        self::assertNotNull($about[0]->reporterCode);

        $detail = $this->getReports->byId($about[0]->reportId);
        self::assertNull($detail->reportedPlayerId);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $detail->reportedPlayerName);

        // REPORT_PENDING was written by PLAYER_REGULAR about PLAYER_ADMIN
        $own = $this->getReports->byId(ConversationReportFixture::REPORT_PENDING);
        self::assertNull($own->reporterId);
        self::assertNull($own->reporterCode);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $own->reportedPlayerId);
        self::assertContains(
            ConversationReportFixture::REPORT_PENDING,
            array_map(static fn (ReportOverview $row): string => $row->reportId, $this->getReports->pending()),
        );
    }

    private function report(string $reporterId, string $conversationId, string $reason): void
    {
        $this->messageBus->dispatch(new ReportConversation(
            reporterId: $reporterId,
            conversationId: $conversationId,
            reason: $reason,
        ));
    }

    private function storePendingReports(string $reporterId, string $conversationId, int $count, DateTimeImmutable $reportedAt): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $reporter = $container->get(PlayerRepository::class)->get($reporterId);
        $conversation = $container->get(ConversationRepository::class)->get($conversationId);

        for ($i = 0; $i < $count; $i++) {
            $entityManager->persist(new ConversationReport(
                id: Uuid::uuid7(),
                conversation: $conversation,
                reporter: $reporter,
                reason: 'Earlier report ' . $i,
                status: ReportStatus::Pending,
                reportedAt: $reportedAt,
            ));
        }
        $entityManager->flush();
    }

    private function onlyEmailHtml(): string
    {
        $emails = array_values(array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof Email && $message->getSubject() === 'MySpeedPuzzling report: chat',
        ));
        self::assertCount(1, $emails);

        return (string) $emails[0]->getHtmlBody();
    }

    /**
     * @return list<ReportOverview>
     */
    private function pendingWithReason(string $reason): array
    {
        return array_values(array_filter(
            $this->getReports->pending(),
            static fn (ReportOverview $report): bool => $report->reason === $reason,
        ));
    }
}
