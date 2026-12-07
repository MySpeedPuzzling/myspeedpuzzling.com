<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\Query\GetReports;
use SpeedPuzzling\Web\Results\ReportOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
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

    public function testCreatingReport(): void
    {
        $this->messageBus->dispatch(
            new ReportConversation(
                reporterId: PlayerFixture::PLAYER_REGULAR,
                conversationId: ConversationFixture::CONVERSATION_ACCEPTED,
                reason: 'Test report reason',
            ),
        );

        $report = $this->only('Test report reason');
        self::assertSame(ReportStatus::Pending, $report->status);
        self::assertSame(ConversationFixture::CONVERSATION_ACCEPTED, $report->conversationId);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $report->reportedPlayerId);
    }

    /**
     * The team hears about a chat report the same way as about a reported profile, result or listing - one e-mail to
     * the moderation address with the reporter's words and a link to the report; the chat's messages stay out of it
     */
    public function testEveryReportIsEmailedToTheModeratorsWithoutTheMessages(): void
    {
        $this->messageBus->dispatch(
            new ReportConversation(
                reporterId: PlayerFixture::PLAYER_REGULAR,
                conversationId: ConversationFixture::CONVERSATION_ACCEPTED,
                reason: "He keeps <b>insulting</b> me\nevery day",
            ),
        );

        $report = $this->only("He keeps <b>insulting</b> me\nevery day");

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
        self::assertStringContainsString('chat', $html);
        self::assertStringContainsString('He keeps &lt;b&gt;insulting&lt;/b&gt; me<br />', $html, 'the reporter\'s words, escaped');
        self::assertStringNotContainsString('<b>insulting</b>', $html);
        self::assertStringContainsString(PlayerFixture::PLAYER_ADMIN, $html, 'who the chat is with');
        self::assertStringContainsString('/admin/moderation/report/' . $report->reportId, $html);

        // The fixture chat's messages (ChatMessageFixture) - private, read on the admin conversation log, never mailed
        self::assertStringNotContainsString('puzzle solving techniques', $html);
        self::assertStringNotContainsString('edge-first strategies', $html);
    }

    public function testOnlyParticipantCanReport(): void
    {
        try {
            // PLAYER_WITH_FAVORITES is not a participant of CONVERSATION_ACCEPTED
            $this->messageBus->dispatch(
                new ReportConversation(
                    reporterId: PlayerFixture::PLAYER_WITH_FAVORITES,
                    conversationId: ConversationFixture::CONVERSATION_ACCEPTED,
                    reason: 'Should not work',
                ),
            );
            self::fail('A player outside the chat cannot report it');
        } catch (ConversationNotFound) {
        }

        self::assertQueuedEmailCount(0);
    }

    private function only(string $reason): ReportOverview
    {
        $reports = array_values(array_filter(
            $this->getReports->pending(),
            static fn (ReportOverview $report): bool => $report->reason === $reason,
        ));
        self::assertCount(1, $reports);

        return $reports[0];
    }
}
