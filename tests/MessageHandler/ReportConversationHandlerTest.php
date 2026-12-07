<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ConversationReport;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\MessageHandler\ReportContentHandler;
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
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES, $html, 'who the chat is with');
        self::assertStringContainsString('About the puzzle:', $html);
        self::assertStringContainsString('/admin/moderation/report/' . $report->reportId, $html);

        // The fixture chat's messages (ChatMessageFixture) - private, read on the admin conversation log, never mailed
        self::assertStringNotContainsString('is this puzzle still available', $html);
        self::assertStringNotContainsString('buying or swapping', $html);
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
        // ConversationReportFixture::REPORT_PENDING - PLAYER_REGULAR already reported this chat
        $this->report(PlayerFixture::PLAYER_REGULAR, ConversationFixture::CONVERSATION_ACCEPTED, 'Test report reason');

        $reports = $this->pendingWithReason('Test report reason');
        self::assertCount(1, $reports);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $reports[0]->reportedPlayerId);
        self::assertQueuedEmailCount(0);
    }

    public function testOverTheDailyLimitTheReportIsStoredWithoutAnEmail(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $now = self::getContainer()->get(ClockInterface::class)->now();
        $reporter = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_WITH_STRIPE);
        $otherChat = self::getContainer()->get(ConversationRepository::class)->get(ConversationFixture::CONVERSATION_PENDING);

        // The limit is reached on another chat - the one reported next has nothing waiting from this player
        for ($i = 0; $i < ReportContentHandler::MAX_REPORTS_PER_DAY; $i++) {
            $entityManager->persist(new ConversationReport(
                id: Uuid::uuid7(),
                conversation: $otherChat,
                reporter: $reporter,
                reason: 'Earlier report ' . $i,
                status: ReportStatus::Pending,
                reportedAt: $now->modify('-1 hour'),
            ));
        }
        $entityManager->flush();

        $this->report(PlayerFixture::PLAYER_WITH_STRIPE, ConversationFixture::CONVERSATION_MARKETPLACE, 'One too many');

        self::assertCount(1, $this->pendingWithReason('One too many'));
        self::assertQueuedEmailCount(0);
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
