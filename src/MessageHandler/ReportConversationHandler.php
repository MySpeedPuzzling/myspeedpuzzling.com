<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\ConversationReport;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\Repository\ConversationReportRepository;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReportStatus;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Report conversation" in a chat (docs/features/content-reports.md): stores the report and e-mails the moderation
 * address the same way as a report of a profile, result or listing (ReportContentHandler). The e-mail carries the
 * reporter's own words and who / what the chat is about - never the messages: they stay on the admin conversation log.
 * Every report is stored; the e-mail goes only for the first pending report of a reporter + chat and within the daily
 * limit of ReportContentHandler.
 */
#[AsMessageHandler]
readonly final class ReportConversationHandler
{
    public function __construct(
        private ConversationRepository $conversationRepository,
        private PlayerRepository $playerRepository,
        private ConversationReportRepository $conversationReportRepository,
        private ClockInterface $clock,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws ConversationNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(ReportConversation $message): void
    {
        $conversation = $this->conversationRepository->get($message->conversationId);
        $reporter = $this->playerRepository->get($message->reporterId);

        // Verify reporter is a participant
        $isInitiator = $conversation->initiator?->id->toString() === $message->reporterId;
        $isParticipant = $isInitiator
            || $conversation->recipient?->id->toString() === $message->reporterId;

        if (!$isParticipant) {
            throw new ConversationNotFound();
        }

        $now = $this->clock->now();

        // Read before this report is stored: it must not count itself
        $alreadyWaiting = $this->conversationReportRepository->hasPendingFrom($message->reporterId, $message->conversationId);
        $overDailyLimit = $this->conversationReportRepository->countFromSince($message->reporterId, $now->modify('-1 day'))
            >= ReportContentHandler::MAX_REPORTS_PER_DAY;

        // Every report is stored and listed for the admins, as before
        $report = new ConversationReport(
            id: Uuid::uuid7(),
            conversation: $conversation,
            reporter: $reporter,
            reason: $message->reason,
            status: ReportStatus::Pending,
            reportedAt: $now,
        );

        $this->conversationReportRepository->save($report);

        // ...but the team gets one e-mail per chat while a report from this player waits, and none past the daily
        // limit of the other reports - re-reporting must not flood the support inbox
        if ($alreadyWaiting) {
            return;
        }

        if ($overDailyLimit) {
            $this->logger->info('Chat report over the daily e-mail limit stored without an e-mail', [
                'reporter_id' => $message->reporterId,
                'conversation_id' => $message->conversationId,
            ]);

            return;
        }

        $reportedPlayer = $isInitiator ? $conversation->recipient : $conversation->initiator;
        $reportedName = $reportedPlayer !== null
            ? PlayerDisplayName::of($reportedPlayer->name, $reportedPlayer->code)
            : (($isInitiator ? $conversation->recipientName : $conversation->initiatorName) ?? '(deleted account)');

        // The reporter's free text goes into the body only (escaped there), never into the subject
        $email = (new TemplatedEmail())
            ->to(SupportContact::EMAIL)
            ->subject('MySpeedPuzzling report: chat')
            ->htmlTemplate('emails/content_report.html.twig')
            ->context([
                'type' => 'chat',
                'reason' => null,
                'details' => $message->reason,
                'snapshot' => self::context($conversation, $reportedPlayer, $reportedName),
                'reporterName' => PlayerDisplayName::of($reporter->name, $reporter->code),
                'reporterCode' => $reporter->code,
                'reportedName' => $reportedName,
                'adminUrl' => $this->urlGenerator->generate(
                    'admin_report_detail',
                    ['reportId' => $report->id->toString()],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                ),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }

    /**
     * Who and what the chat is about - no message text (the admin report page links to the conversation log)
     */
    private static function context(Conversation $conversation, null|Player $reportedPlayer, string $reportedName): string
    {
        $lines = [
            'Chat with: ' . ($reportedPlayer !== null
                ? sprintf('%s (#%s, %s)', $reportedPlayer->name ?? '-', $reportedPlayer->code, $reportedPlayer->id->toString())
                : $reportedName),
            'Conversation: ' . $conversation->id->toString(),
            'Started: ' . $conversation->createdAt->format('Y-m-d'),
        ];

        if ($conversation->puzzle !== null) {
            $lines[] = sprintf('About the puzzle: %s (%d pieces)', $conversation->puzzle->name, $conversation->puzzle->piecesCount);
        }

        if ($conversation->sellSwapListItem !== null) {
            $lines[] = 'Marketplace listing: ' . $conversation->sellSwapListItem->id->toString();
        }

        return implode("\n", $lines);
    }
}
